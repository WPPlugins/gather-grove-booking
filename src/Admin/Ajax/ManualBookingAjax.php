<?php
/**
 * Admin "Manual Booking" AJAX handlers.
 *
 * Wires three admin-ajax actions used by the Book Client modal:
 *   - gather_grove_manual_book                       Create the booking.
 *   - gather_grove_get_client_packages_for_session   Returns owned packages valid
 *                                          for the selected session.
 *   - gather_grove_get_classes_for_booking           Returns published classes for
 *                                          the client-first flow.
 *   - gather_grove_get_sessions_for_class            Returns scheduled future
 *                                          sessions for a class.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Ajax;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Plugin;
use GatherGrove\Booking\Services\BookingService;
use GatherGrove\Booking\Services\ClientConflictChecker;
use GatherGrove\Booking\Services\ClientService;
use GatherGrove\Booking\Services\InvoiceService;
use GatherGrove\Booking\Services\PackageService;
use GatherGrove\Booking\Services\PayAtDoor;
use GatherGrove\Booking\Services\WalkInService;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\Logger;

final class ManualBookingAjax {

	public function register_ajax_hooks(): void {
		add_action( 'wp_ajax_gather_grove_manual_book',                     [ $this, 'ajax_manual_book' ] );
		add_action( 'wp_ajax_gather_grove_get_client_packages_for_session', [ $this, 'ajax_get_client_packages' ] );
		add_action( 'wp_ajax_gather_grove_get_classes_for_booking',         [ $this, 'ajax_get_classes' ] );
		add_action( 'wp_ajax_gather_grove_get_sessions_for_class',          [ $this, 'ajax_get_sessions' ] );
		add_action( 'wp_ajax_gather_grove_manual_book_create_invoice',       [ $this, 'ajax_create_invoice_from_booking' ] );
		add_action( 'wp_ajax_gather_grove_search_clients_for_booking',       [ $this, 'ajax_search_clients_for_booking' ] );
	}

	// -------------------------------------------------------------------------
	// gather_grove_manual_book
	// -------------------------------------------------------------------------

	public function ajax_manual_book(): void {
		if ( ! check_ajax_referer( 'gather_grove_manual_book', 'nonce', false ) ) {
			wp_send_json_error( [ 'message' => __( 'Security check failed.', 'gather-grove-booking' ) ], 403 );
		}

		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ], 403 );
		}

		global $wpdb;

		$session_id        = absint( $_POST['session_id'] ?? 0 );
		$payment_method    = sanitize_key( wp_unslash( $_POST['payment_method'] ?? '' ) );
		$client_package_id = absint( $_POST['client_package_id'] ?? 0 );
		$comp_package_id   = absint( $_POST['comp_package_id']   ?? 0 );
		$comp_quantity     = absint( $_POST['comp_quantity']     ?? 0 ); // Variable-quantity packs (1.150.0); 0 = pack default.
		$amount_paid       = isset( $_POST['amount_paid'] ) ? (float) $_POST['amount_paid'] : 0.00;
		$send_confirmation = isset( $_POST['send_confirmation'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['send_confirmation'] ) );

		// Resolve the booking subject to a gg_clients.id (rule 35). The modal
		// sends a gg_clients.id — which includes login-less household
		// dependents — plus, for a WP user who has no client row yet, a
		// fallback user_id the resolver promotes via ClientService::get_or_create().
		$gg_client_id = $this->resolve_modal_client_id();
		if ( $gg_client_id <= 0 ) {
			wp_send_json_error( [ 'message' => __( 'Invalid client.', 'gather-grove-booking' ) ], 400 );
		}

		// Comp entire enrollment — when the selected class is an enrollment
		// course, the modal offers comping the whole course instead of a
		// single session. This routes to the enrollment fan-out (no single
		// session_id to validate), so it is handled before the single-session
		// validation + allowed-methods gate below.
		if ( 'comp_entire_enrollment' === $payment_method ) {
			
			wp_send_json_error( [ 'message' => __( 'Unknown payment method.', 'gather-grove-booking' ) ], 400 );
			return;
		}

		// Invoice entire enrollment (1.187.0) — the invoiced twin of the comp
		// above: enroll the client in every upcoming session now (payment
		// pending) and email ONE invoice linked to the enrollment, so paying
		// it settles the whole course (InvoiceService::fulfill_enrollment).
		if ( 'invoice_entire_enrollment' === $payment_method ) {
			
			wp_send_json_error( [ 'message' => __( 'Unknown payment method.', 'gather-grove-booking' ) ], 400 );
			return;
		}

		$allowed_methods = [
			'existing_package',
			'single_comp',
			'assign_comp_package',
			'cash',
			'check',
			'admin_override',
			'balance',
			'invoice',
		];

		if ( $session_id <= 0 ) {
			wp_send_json_error( [ 'message' => __( 'Invalid session.', 'gather-grove-booking' ) ], 400 );
		}

		if ( ! in_array( $payment_method, $allowed_methods, true ) ) {
			wp_send_json_error( [ 'message' => __( 'Invalid payment method.', 'gather-grove-booking' ) ], 400 );
		}

		// Validate session exists + bookable. Past sessions (the modal's
		// "show past sessions" backfill toggle) are typically status
		// 'completed' — allowed here; cancelled sessions are not.
		// start_datetime + end_datetime feed the double-booking check below.
		$session_row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, status, class_id, start_datetime, end_datetime FROM %i WHERE id = %d",
				DbTables::sessions(),
				$session_id
			)
		);
		if ( ! $session_row ) {
			wp_send_json_error( [ 'message' => __( 'Session not found.', 'gather-grove-booking' ) ], 404 );
		}
		if ( ! in_array( (string) $session_row->status, [ 'scheduled', 'completed' ], true ) ) {
			wp_send_json_error( [ 'message' => __( 'This session is not available for booking.', 'gather-grove-booking' ) ], 400 );
		}
		$is_past = strtotime( (string) $session_row->start_datetime ) <= time();

		// Client double-booking pre-check (PR 5, v0.7.97). Soft-warn
		// pattern: when the client already has a confirmed or
		// pending-approval booking on a session overlapping this
		// session's window, return 409 with the conflict list unless
		// `gg_override_conflict=1` is set. Mirrors SessionsPage's edit
		// flow exactly — same flag, same payload shape. The dialog
		// renders the conflict, admin either picks a different session
		// or ticks override and re-submits.
		$override_conflict = ( '1' === sanitize_text_field( wp_unslash( $_POST['gg_override_conflict'] ?? '' ) ) );
		if ( ! $override_conflict ) {
			$client_conflicts = ClientConflictChecker::check_conflict(
				$gg_client_id,
				(string) $session_row->start_datetime,
				(string) $session_row->end_datetime,
				$session_id
			);
			if ( ! empty( $client_conflicts ) ) {
				$payload = [];
				foreach ( $client_conflicts as $cf ) {
					$payload[] = [
						'id'         => (int) $cf->session_id,
						'class_name' => (string) ( $cf->class_name ?? '' ),
						'when'       => (string) ( $cf->start_datetime ?? '' ),
						'kind'       => 'client',
					];
				}
				wp_send_json_error(
					[
						'message'   => __( 'This client is already booked into another session at the same time.', 'gather-grove-booking' ),
						'conflict'  => true,
						'conflicts' => $payload,
					],
					409
				);
			}
		} else {
			Logger::info(
				'Manual booking: studio overrode a client double-booking warning.',
				[
					'session_id' => $session_id,
					'client_id'  => $gg_client_id,
					'user_id'    => get_current_user_id(),
				]
			);
		}

		// Assemble booking args per payment method.
		// BookingService::create_booking() expects $client_id as gg_clients.id.
		$booking_args = [
			'session_id'              => $session_id,
			'client_id'               => $gg_client_id,
			'notes'                   => __( 'Admin manual booking', 'gather-grove-booking' ),
			'bypass_membership_check' => true,
			// Admin / instructor-initiated bookings are a deliberate studio
			// action — skip the requires_approval gate (rule 125's
			// admin-bypass contract; audit D1 F4).
			'bypass_approval_check'   => true,
			// Staff-created bookings never dead-end on an unsigned waiver —
			// the client isn't at the keyboard to sign. Book and flag
			// "waiver pending" in the notes (walk-in contract) so the studio
			// collects it at the visit.
			'bypass_waiver'           => true,
			'bypass_waiver_context'   => __( 'admin booking', 'gather-grove-booking' ),
			'bypass_intake'           => true,
			'bypass_intake_context'   => __( 'admin booking', 'gather-grove-booking' ),
			// Audit D1 F3: a full session must surface a clear "session is
			// full" error to the ADMIN — not silently add the client to the
			// waitlist while the modal reports a failure (the client would
			// later get a surprise promotion email).
			'bypass_waitlist'         => true,
		];

		// Past-session backfill — the deliberate admin counterpart of the
		// same-day instructor walk-in (client attended but was never
		// registered). All bypasses are server-side decisions; a confirmation
		// email for a class that already ran makes no sense, so it is forced
		// off (the invoice email, when that method is chosen, still goes).
		if ( $is_past ) {
			$booking_args['allow_completed_session']    = true;
			$booking_args['bypass_started_gate']        = true;
			$booking_args['bypass_registration_window'] = true;
			$booking_args['bypass_waiver_context']      = __( 'admin backfill', 'gather-grove-booking' );
			$booking_args['bypass_intake_context']      = __( 'admin backfill', 'gather-grove-booking' );
			$booking_args['notes']                      = __( 'Admin manual booking (past-session backfill)', 'gather-grove-booking' );
			$send_confirmation                          = false;
		}

		$invoice_user_id = 0;

		try {
			switch ( $payment_method ) {
				case 'existing_package':
					if ( $client_package_id <= 0 ) {
						wp_send_json_error( [ 'message' => __( 'Please select a package.', 'gather-grove-booking' ) ], 400 );
					}
					// Sanity: ensure the package belongs to this client.
					$owned = $wpdb->get_var(
						$wpdb->prepare(
							"SELECT id FROM %i
							 WHERE id = %d AND client_id = %d LIMIT 1",
							DbTables::client_packages(),
							$client_package_id,
							$gg_client_id
						)
					);
					if ( ! $owned ) {
						wp_send_json_error( [ 'message' => __( 'Selected package does not belong to this client.', 'gather-grove-booking' ) ], 400 );
					}

					$booking_args['booking_type']      = 'package';
					$booking_args['payment_status']    = 'paid';
					$booking_args['payment_method']    = 'package';
					$booking_args['client_package_id'] = $client_package_id;
					$booking_args['transaction_id']    = 'admin_package';
					$booking_args['amount_paid']       = 0.00;
					break;

				case 'single_comp':
					$booking_args['booking_type']   = 'dropin';
					$booking_args['payment_status'] = 'comp';
					$booking_args['payment_method'] = 'comp';
					$booking_args['transaction_id'] = 'comp';
					$booking_args['amount_paid']    = 0.00;
					break;

				case 'assign_comp_package':
					
					// stripped from the free WordPress.org build; comp packages
					// are unavailable there. Neutral wording — this negated
					// guard IS the free-build path (wp.org Round 9).
											wp_send_json_error( [ 'message' => __( 'Comp packages are not available on this site.', 'gather-grove-booking' ) ], 400 );
					
					
					break;

				case 'cash':
				case 'check':
				case 'admin_override':
					$booking_args['booking_type']   = 'dropin';
					$booking_args['payment_status'] = 'paid';
					$booking_args['payment_method'] = $payment_method;
					$booking_args['amount_paid']    = max( 0.0, $amount_paid );
					$booking_args['transaction_id'] = 'admin_' . $payment_method;
					break;

				case 'balance':
					// Studio-credit debit — runs INSIDE the booking transaction
					// (BalanceService::debit_within_tx, rule 126): insufficient
					// balance rolls the whole booking back unless the class
					// allows overdraft. The modal prefills the class drop-in
					// price; the admin can adjust before submitting.
					if ( $amount_paid < 0.01 ) {
						wp_send_json_error( [ 'message' => __( 'Enter the amount to debit from the client\'s balance.', 'gather-grove-booking' ) ], 400 );
					}
					$booking_args['booking_type']   = 'dropin';
					$booking_args['payment_method'] = 'balance';
					$booking_args['amount_paid']    = $amount_paid;
					// The typed amount is the price: a course-priced class has
					// no drop-in price, and without it BookingService's $0 rule
					// booked the seat free and debited nothing (1.187.0).
					$booking_args['total_amount']   = $amount_paid;
					$booking_args['transaction_id'] = 'admin_balance';
					break;

				case 'invoice':
					// Book now (payment pending) + create and email an invoice
					// with a Stripe payment link — the "attended but hasn't
					// paid" path. Invoices key on a WP USER id (they email a
					// payment link), so resolve and validate the target BEFORE
					// the booking is created; login-less dependents can't be
					// invoiced directly.
					if ( $amount_paid < 0.50 ) {
						wp_send_json_error( [ 'message' => __( 'Invoice amount must be at least $0.50.', 'gather-grove-booking' ) ], 400 );
					}
					$invoice_user_id = (int) $wpdb->get_var(
						$wpdb->prepare( 'SELECT user_id FROM %i WHERE id = %d LIMIT 1', DbTables::clients(), $gg_client_id )
					);
					if ( $invoice_user_id <= 0 ) {
						wp_send_json_error( [ 'message' => __( 'This member has no account to invoice — invoice the household payer instead.', 'gather-grove-booking' ) ], 400 );
					}
					$booking_args['booking_type']   = 'dropin';
					$booking_args['payment_method'] = 'invoice';
					$booking_args['payment_status'] = 'pending';
					$booking_args['amount_paid']    = 0.00;
					// The invoice amount is what is owed. It also exempts the
					// booking from BookingService's $0-price rule, which read
					// a course-priced class (no drop-in price) as free and
					// saved the invoiced booking as free/free (1.187.0).
					$booking_args['total_amount']   = $amount_paid;
					break;
			}
		} catch ( \Throwable $e ) {
			Logger::error( 'Manual booking: pre-create failed', [
				'client_id'      => $gg_client_id,
				'session_id'     => $session_id,
				'payment_method' => $payment_method,
				'error'          => $e->getMessage(),
			] );
			wp_send_json_error( [ 'message' => __( 'Could not prepare booking. See logs.', 'gather-grove-booking' ) ], 500 );
		}

		// Pre-arm the suppression transient BEFORE create_booking() so the
		// gather_grove_booking_confirmed action fires and sees it.
		// BookingService will set a booking_id we don't know yet — so we use a
		// second transient keyed on session+user that the hook looks up as a
		// fallback. Simpler: suppress for a very short window using a session-
		// scoped key that the NotificationService checks via the booking_id.
		//
		// The cleaner approach: set transient after create_booking returns but
		// before any deferred do_action fires.  do_action is synchronous inside
		// create_booking, so that won't work.  Instead we briefly hook the
		// action at priority 1 to install the transient when this booking fires.
		$suppressor = null;
		if ( ! $send_confirmation ) {
			$suppressor = function ( int $booking_id ) {
				set_transient( 'gather_grove_suppress_confirm_' . $booking_id, 1, 30 );
			};
			add_action( 'gather_grove_booking_confirmed', $suppressor, 1, 1 );
		}

		$booking_service = new BookingService();
		$result          = $booking_service->create_booking( $booking_args );

		if ( $suppressor ) {
			remove_action( 'gather_grove_booking_confirmed', $suppressor, 1 );
		}

		$status     = (string) ( $result['status'] ?? '' );
		$booking_id = (int) ( $result['booking_id'] ?? 0 );

		if ( 'confirmed' !== $status || $booking_id <= 0 ) {
			wp_send_json_error( [
				'message' => (string) ( $result['message'] ?? __( 'Could not create booking.', 'gather-grove-booking' ) ),
			], 400 );
		}

		// Past-session backfill: the client was in the room — stamp the
		// attendance roster 'attended' so the teacher can verify them, same
		// as instructor walk-ins.
		if ( $is_past ) {
			WalkInService::stamp_attendance( $session_id, $booking_id, $gg_client_id );
		}

		// Money taken at the desk reaches the ledger, so Reports sees it.
		if ( in_array( $payment_method, [ 'cash', 'check', 'admin_override' ], true ) ) {
			PayAtDoor::record_desk_payment( $booking_id, $gg_client_id, (float) $booking_args['amount_paid'], $payment_method );
		}

		// Invoice method: booking is confirmed (payment pending); now create
		// the invoice against the resolved WP user and email the payment link.
		// A failure here never unwinds the booking — the admin is told exactly
		// what still needs doing.
		$suffix = '';
		if ( 'invoice' === $payment_method ) {
			$invoice_id = InvoiceService::create_invoice(
				$invoice_user_id,
				$amount_paid,
				self::invoice_line_label( (int) $session_row->class_id, (string) $session_row->start_datetime ),
				'booking',
				$booking_id
			);
			if ( is_wp_error( $invoice_id ) ) {
				Logger::error( 'Manual booking: invoice creation failed', [
					'booking_id' => $booking_id,
					'error'      => $invoice_id->get_error_message(),
				] );
				$suffix = ' ' . __( 'The invoice could not be created — create it from the Invoices page.', 'gather-grove-booking' );
			} else {
				$sent   = InvoiceService::send_invoice_email( (int) $invoice_id );
				$suffix = is_wp_error( $sent )
					? ' ' . __( 'Invoice created but the email failed — send it from the Invoices page.', 'gather-grove-booking' )
					: ' ' . __( 'Invoice emailed to the client.', 'gather-grove-booking' );
			}
		}

		wp_send_json_success( [
			'booking_id' => $booking_id,
			'message'    => __( 'Booking created successfully.', 'gather-grove-booking' ) . $suffix,
		] );
	}

	/**
	 * The invoice line for one booked session. A drop-in class reads
	 * "Drop-in: {class}"; a session of an enrollment course is not a drop-in,
	 * so it reads "Course session: {class} ({date})".
	 *
	 * @param int    $class_id       ggrove_class post ID.
	 * @param string $start_datetime Session start, UTC DB format.
	 */
	public static function invoice_line_label( int $class_id, string $start_datetime ): string {
		$title = html_entity_decode( (string) get_the_title( $class_id ), ENT_QUOTES );

		if ( 'enrollment' !== (string) get_post_meta( $class_id, 'gg_class_mode', true ) ) {
			return sprintf(
				/* translators: %s: class name. */
				__( 'Drop-in: %s', 'gather-grove-booking' ),
				$title
			);
		}

		try {
			$when = DateTimeHelper::to_local(
				DateTimeHelper::from_db( $start_datetime ),
				DateTimeHelper::get_site_timezone()
			)->format( (string) get_option( 'date_format', 'M j, Y' ) );
		} catch ( \Throwable $e ) {
			$when = '';
		}

		if ( '' === $when ) {
			return sprintf(
				/* translators: %s: course (class) name. */
				__( 'Course session: %s', 'gather-grove-booking' ),
				$title
			);
		}

		return sprintf(
			/* translators: 1: course (class) name, 2: session date. */
			__( 'Course session: %1$s (%2$s)', 'gather-grove-booking' ),
			$title,
			$when
		);
	}

	/**
	 * Resolves the Book-a-Client modal's selected client to a gg_clients.id.
	 *
	 * The modal sends `client_id` (a gg_clients.id — preferred; includes
	 * login-less household dependents) and, for a WP user who has no client
	 * row yet, a fallback `user_id` the resolver promotes via
	 * ClientService::get_or_create() (rule 34/35). Returns 0 when neither
	 * resolves.
	 */
	private function resolve_modal_client_id(): int {
		global $wpdb;

		// Every caller has already verified this nonce; verifying it again here
		// keeps the guard beside the request reads it protects.
		check_ajax_referer( 'gather_grove_manual_book', 'nonce' );

		$client_id = absint( $_POST['client_id'] ?? 0 ); // gg_clients.id (preferred).
		$user_id   = absint( $_POST['user_id'] ?? 0 );   // WP user id (fallback for not-yet-clients).

		if ( $client_id > 0 ) {
			$exists = (int) $wpdb->get_var(
				$wpdb->prepare( 'SELECT id FROM %i WHERE id = %d LIMIT 1', DbTables::clients(), $client_id )
			);
			if ( $exists > 0 ) {
				return $exists;
			}
		}

		if ( $user_id > 0 && get_userdata( $user_id ) ) {
			return ( new ClientService() )->get_or_create( $user_id );
		}

		return 0;
	}

	/**
	 * Client search-as-you-type for the Book-a-Client modal.
	 *
	 * Searches gg_clients directly (via ClientService::search) so login-less
	 * household dependents appear, then appends WP users who have no client
	 * row yet (so a brand-new member can still be booked). Each result carries
	 * both a client_id (0 when none yet) and a user_id (0 for dependents); the
	 * resolver promotes the user_id to a client row on submit.
	 */
	public function ajax_search_clients_for_booking(): void {
		if ( ! check_ajax_referer( 'gather_grove_manual_book', 'nonce', false ) ) {
			wp_send_json_error( [ 'message' => __( 'Security check failed.', 'gather-grove-booking' ) ], 403 );
		}
		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ], 403 );
		}

		$term = sanitize_text_field( wp_unslash( $_POST['term'] ?? '' ) );
		if ( strlen( $term ) < 2 ) {
			wp_send_json_success( [ 'results' => [] ] );
		}

		$results       = [];
		$seen_user_ids = [];

		foreach ( ClientService::search( $term, 15 ) as $match ) {
			$uid = empty( $match['user_id'] ) ? 0 : (int) $match['user_id'];
			$results[] = [
				'client_id'    => (int) $match['client_id'],
				'user_id'      => $uid,
				'name'         => (string) $match['name'],
				'email'        => (string) $match['email'],
				'is_dependent' => 0 === $uid,
			];
			if ( $uid > 0 ) {
				$seen_user_ids[ $uid ] = true;
			}
		}

		// Append WP users with no client row yet so brand-new members are still
		// bookable (resolver creates their row on submit).
		$users = get_users( [
			'search'         => '*' . $term . '*',
			'search_columns' => [ 'user_login', 'user_email', 'user_nicename', 'display_name' ],
			'number'         => 10,
			'orderby'        => 'display_name',
			'order'          => 'ASC',
		] );
		foreach ( $users as $user ) {
			if ( isset( $seen_user_ids[ (int) $user->ID ] ) ) {
				continue;
			}
			$results[] = [
				'client_id'    => 0,
				'user_id'      => (int) $user->ID,
				'name'         => (string) $user->display_name,
				'email'        => (string) $user->user_email,
				'is_dependent' => false,
			];
		}

		wp_send_json_success( [ 'results' => $results ] );
	}

	// -------------------------------------------------------------------------
	// gather_grove_get_client_packages_for_session
	// -------------------------------------------------------------------------

	public function ajax_get_client_packages(): void {
		if ( ! check_ajax_referer( 'gather_grove_manual_book', 'nonce', false ) ) {
			wp_send_json_error( [ 'message' => __( 'Security check failed.', 'gather-grove-booking' ) ], 403 );
		}

		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ], 403 );
		}

		global $wpdb;

		$session_id   = absint( $_POST['session_id'] ?? 0 );
		$gg_client_id = absint( $_POST['client_id']  ?? 0 ); // gg_clients.id from the picker.

		if ( $session_id <= 0 || $gg_client_id <= 0 ) {
			// No client row yet (brand-new WP user picked) → no owned packages.
			wp_send_json_success( [ 'packages' => [] ] );
		}

		$class_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT class_id FROM %i WHERE id = %d",
				DbTables::sessions(),
				$session_id
			)
		);
		if ( $class_id <= 0 ) {
			wp_send_json_error( [ 'message' => __( 'Session not found.', 'gather-grove-booking' ) ], 404 );
		}

		
		// WordPress.org build; return an empty list instead of calling the
		// stripped PackageService.
					wp_send_json_success( [ 'packages' => [] ] );
		

		
		// it from the free build (the negated guard above returns [] there).
		
	}

	// -------------------------------------------------------------------------
	// gather_grove_get_classes_for_booking
	// -------------------------------------------------------------------------

	public function ajax_get_classes(): void {
		if ( ! check_ajax_referer( 'gather_grove_manual_book', 'nonce', false ) ) {
			wp_send_json_error( [ 'message' => __( 'Security check failed.', 'gather-grove-booking' ) ], 403 );
		}

		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ], 403 );
		}

		$classes = get_posts( [
			'post_type'   => 'ggrove_class',
			'post_status' => 'publish',
			'numberposts' => -1,
			'orderby'     => 'title',
			'order'       => 'ASC',
		] );

		$out = [];
		foreach ( $classes as $class ) {
			$out[] = [
				'id'    => (int) $class->ID,
				'title' => html_entity_decode( get_the_title( $class->ID ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			];
		}

		wp_send_json_success( [ 'classes' => $out ] );
	}

	// -------------------------------------------------------------------------
	// gather_grove_get_sessions_for_class
	// -------------------------------------------------------------------------

	public function ajax_get_sessions(): void {
		if ( ! check_ajax_referer( 'gather_grove_manual_book', 'nonce', false ) ) {
			wp_send_json_error( [ 'message' => __( 'Security check failed.', 'gather-grove-booking' ) ], 403 );
		}

		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ], 403 );
		}

		global $wpdb;

		$class_id = absint( $_POST['class_id'] ?? 0 );
		if ( $class_id <= 0 ) {
			wp_send_json_error( [ 'message' => __( 'Invalid class.', 'gather-grove-booking' ) ], 400 );
		}

		// Past sessions (admin backfill): with the modal's "show past sessions"
		// toggle on, also offer the last 90 days — flagged is_past so the JS
		// labels them and the booking path applies the backfill bypasses.
		// Past sessions are usually status 'completed'; cancelled stays out.
		// With the toggle ON, past sessions lead (most recent first) — that's
		// what the admin opened the toggle to find, and a long-running weekly
		// class can carry a year of future sessions that would otherwise
		// crowd the past ones out of the LIMIT.
		$include_past = ! empty( $_POST['include_past'] ) && '0' !== $_POST['include_past'];

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, start_datetime, end_datetime, seats_taken, capacity,
				        ( start_datetime <= UTC_TIMESTAMP() ) AS is_past
				 FROM %i
				 WHERE class_id = %d
				   AND status IN ( 'scheduled', 'completed' )
				   AND start_datetime > ( UTC_TIMESTAMP() - INTERVAL %d DAY )
				 ORDER BY ( start_datetime <= UTC_TIMESTAMP() ) DESC,
				          ABS( TIMESTAMPDIFF( SECOND, start_datetime, UTC_TIMESTAMP() ) ) ASC
				 LIMIT 80",
				DbTables::sessions(),
				$class_id,
				$include_past ? 90 : 0 // 0 days back = upcoming only
			)
		);

		$timezone    = DateTimeHelper::get_site_timezone();
		$date_format = get_option( 'date_format', 'M j, Y' );
		$time_format = get_option( 'time_format', 'g:i a' );

		// Fetch drop-in prices for the class in a single query.
		$dropin_price = get_post_meta( $class_id, 'gg_class_price_dropin', true );
		$dropin_price = number_format( (float) $dropin_price, 2, '.', '' );

		// Class mode drives the modal's "Comp entire enrollment" option. For
		// enrollment courses, report the count of upcoming 'course'-block
		// sessions the comp would book.
		$class_mode      = (string) get_post_meta( $class_id, 'gg_class_mode', true );
		$enroll_upcoming = 0;
		if ( 'enrollment' === $class_mode ) {
			$enroll_upcoming = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i
					 WHERE class_id = %d
					   AND schedule_block_id = 'course'
					   AND status = 'scheduled'
					   AND start_datetime > UTC_TIMESTAMP()",
					DbTables::sessions(),
					$class_id
				)
			);
		}

		$out = [];
		foreach ( $rows as $row ) {
			try {
				$local = DateTimeHelper::to_local(
					DateTimeHelper::from_db( (string) $row->start_datetime ),
					$timezone
				);
				$label = $local->format( $date_format . ' · ' . $time_format );
			} catch ( \Throwable $e ) {
				$label = (string) $row->start_datetime;
			}

			$out[] = [
				'id'           => (int) $row->id,
				'label'        => $label,
				'seats_taken'  => (int) $row->seats_taken,
				'capacity'     => (int) $row->capacity,
				'dropin_price' => $dropin_price,
				'is_past'      => ! empty( $row->is_past ),
			];
		}

		wp_send_json_success( [
			'sessions'                  => $out,
			'class_mode'                => $class_mode,
			'enrollment_upcoming_count' => $enroll_upcoming,
			// Prefills "Book + Send Invoice" for the whole course (1.187.0).
			'course_price'              => 'enrollment' === $class_mode
				? number_format( (float) get_post_meta( $class_id, 'gg_class_course_price', true ), 2, '.', '' )
				: '0.00',
		] );
	}

	// -------------------------------------------------------------------------
	// gather_grove_manual_book_create_invoice
	// -------------------------------------------------------------------------

	public function ajax_create_invoice_from_booking(): void {
		if ( ! check_ajax_referer( 'gather_grove_manual_book', 'nonce', false ) ) {
			wp_send_json_error( [ 'message' => __( 'Security check failed.', 'gather-grove-booking' ) ], 403 );
		}

		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ], 403 );
		}

		global $wpdb;

		$session_id   = absint( $_POST['session_id'] ?? 0 );
		$gg_client_id = absint( $_POST['client_id'] ?? 0 ); // gg_clients.id from the picker.
		$amount       = round( floatval( wp_unslash( $_POST['amount'] ?? '0' ) ), 2 );
		$description  = sanitize_textarea_field( wp_unslash( $_POST['description'] ?? '' ) );

		if ( $session_id <= 0 ) {
			wp_send_json_error( [ 'message' => __( 'Invalid session.', 'gather-grove-booking' ) ], 400 );
		}

		if ( $gg_client_id <= 0 ) {
			wp_send_json_error( [ 'message' => __( 'Invalid client.', 'gather-grove-booking' ) ], 400 );
		}

		if ( $amount < 0.50 ) {
			wp_send_json_error( [ 'message' => __( 'Invoice amount must be at least $0.50.', 'gather-grove-booking' ) ], 400 );
		}

		// Invoices are keyed on a WP user (they email a payment link), so resolve
		// the gg_clients row's owning user. Login-less dependents can't be
		// invoiced directly — invoice the household payer instead.
		$client_user_id = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT user_id FROM %i WHERE id = %d LIMIT 1', DbTables::clients(), $gg_client_id )
		);
		if ( $client_user_id <= 0 ) {
			wp_send_json_error( [ 'message' => __( 'This member has no account to invoice. Invoice the household payer instead.', 'gather-grove-booking' ) ], 400 );
		}

		$result = InvoiceService::create_invoice(
			$client_user_id,
			$amount,
			$description,
			'session',
			$session_id,
			null
		);

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( [ 'message' => $result->get_error_message() ], 400 );
		}

		$invoice_url = add_query_arg( [
			'page'       => 'gg-booking-invoices',
			'action'     => 'edit',
			'invoice_id' => $result,
		], admin_url( 'admin.php' ) );

		wp_send_json_success( [ 'invoice_url' => $invoice_url ] );
	}
}
