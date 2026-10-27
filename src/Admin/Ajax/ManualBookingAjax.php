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
use GatherGrove\Booking\Services\ClientService;
use GatherGrove\Booking\Services\DeskBooking;
use GatherGrove\Booking\Services\InvoiceService;
use GatherGrove\Booking\Services\PackageService;
use GatherGrove\Booking\Utilities\ClassPrice;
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

		$result = DeskBooking::book(
			$gg_client_id,
			$session_id,
			[
				'payment_method'    => $payment_method,
				'client_package_id' => $client_package_id,
				'comp_package_id'   => $comp_package_id,
				'comp_quantity'     => $comp_quantity,
				'amount_paid'       => $amount_paid,
				'send_confirmation' => $send_confirmation,
				'override_conflict' => '1' === sanitize_text_field( wp_unslash( $_POST['gg_override_conflict'] ?? '' ) ),
				'source'            => 'admin',
			]
		);

		if ( empty( $result['ok'] ) ) {
			$status = (int) ( $result['status'] ?? 400 );
			unset( $result['ok'], $result['status'] );
			wp_send_json_error( $result, $status );
		}

		wp_send_json_success( [
			'booking_id' => (int) $result['booking_id'],
			'message'    => (string) $result['message'],
		] );
	}

	/**
	 * The invoice line for one booked session.
	 *
	 * @see DeskBooking::invoice_line_label() — kept here for existing callers.
	 */
	public static function invoice_line_label( int $class_id, string $start_datetime ): string {
		return DeskBooking::invoice_line_label( $class_id, $start_datetime );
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

		// Fetch drop-in prices for the class in a single query. On a sliding
		// scale (rule 135, 1.260.0) the amount staff start from is the
		// suggested amount, and the band rides along so the modal can say
		// what it accepts (DeskBooking re-checks every amount).
		$dropin_price = (float) get_post_meta( $class_id, 'gg_class_price_dropin', true );
		$dropin_price = number_format( ClassPrice::suggested( $class_id, $dropin_price ), 2, '.', '' );
		$sliding      = ClassPrice::sliding( $class_id );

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
				$label = DateTimeHelper::wp_format( $local, $date_format . ' · ' . $time_format );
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
			'sliding'                   => $sliding,
			// Prefills "Book + Send Invoice" for the whole course (1.187.0).
			'course_price'              => 'enrollment' === $class_mode
				? number_format( ClassPrice::suggested( $class_id, (float) get_post_meta( $class_id, 'gg_class_course_price', true ) ), 2, '.', '' )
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
			wp_send_json_error( [ 'message' => sprintf( /* translators: %s: minimum amount, e.g. "$0.50" */ __( 'Invoice amount must be at least %s.', 'gather-grove-booking' ), \GatherGrove\Booking\Utilities\CurrencyHelper::site( 0.50 ) ) ], 400 );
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
