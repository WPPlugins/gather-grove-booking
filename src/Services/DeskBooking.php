<?php
/**
 * Staff books a client into one session — the one path behind the admin
 * Book a Client modal and Front Desk (rule 199, docs/front-desk-spec.md §6.1).
 *
 * WHY THIS EXISTS: the admin modal's AJAX handler held this logic inline, and
 * Front Desk needs exactly the same rail. Two copies of a money rail drift —
 * 1.244.1 was that bug, one desk rail writing a ledger row and another not
 * (rule 198). Every caller is now a thin wrapper that checks its own nonce and
 * capability, then hands the request here; a fix lands at every desk at once.
 *
 * Returns a result array instead of sending JSON, so a REST route and an
 * admin-ajax handler can each speak their own protocol:
 *
 *   ok => true:  booking_id, message
 *   ok => false: status (HTTP code), message, and for a client double-booking
 *                conflict => true + conflicts => [...] (status 409)
 *
 * The whole-enrollment comp/invoice paths are not here: they are admin-only
 * and fan out to EnrollmentService, not to one session.
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\ClassPrice;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\Logger;

final class DeskBooking {

	/**
	 * Every way staff can cover a single-session booking.
	 */
	public const METHODS = [
		'existing_package',
		'single_comp',
		'assign_comp_package',
		'cash',
		'check',
		'card_terminal',
		'bank_transfer',
		'admin_override',
		'balance',
		'invoice',
		'saved_card',
		'typed_card',
		'buy_pack',
	];

	/**
	 * The methods that mean money changed hands at the desk (rule 198).
	 */
	public const DESK_PAYMENT_METHODS = [ 'cash', 'check', 'card_terminal', 'bank_transfer', 'admin_override' ];

	/**
	 * The methods whose amount must sit inside a sliding-scale class's band
	 * (rule 135, 1.260.0). Not admin_override / comp / packages — those are
	 * the staff override, or cover the seat — and not typed_card, whose
	 * amount DeskTypedCard checks before the card is authorised.
	 */
	public const SLIDING_METHODS = [ 'cash', 'check', 'card_terminal', 'bank_transfer', 'balance', 'saved_card', 'invoice' ];

	/**
	 * Books a client into a session on staff's say-so.
	 *
	 * @param int   $client_id  gg_clients.id (rule 35), already resolved.
	 * @param int   $session_id Session to book.
	 * @param array{
	 *     payment_method?: string,
	 *     client_package_id?: int,
	 *     comp_package_id?: int,
	 *     comp_quantity?: int,
	 *     amount_paid?: float,
	 *     send_confirmation?: bool,
	 *     override_conflict?: bool,
	 *     source?: string,
	 *     request_id?: string,
	 *     package_id?: int,
	 *     pay_with?: string,
	 *     intent_id?: string
	 * } $args `buy_pack` sells `package_id` paid by `pay_with` (amount_paid =
	 *         the pack price), then books this class from it. `source` labels the booking note and logs ('admin' | 'front_desk').
	 *         `request_id` (one per press) makes a card-on-file charge idempotent.
	 *         `intent_id` is the PaymentIntent a typed card was confirmed on
	 *         (`typed_card`, or `buy_pack` paid with `typed_card`) — vouched
	 *         for server-side by DeskTypedCard::claim(), never trusted.
	 *
	 * @return array<string, mixed>
	 */
	public static function book( int $client_id, int $session_id, array $args ): array {
		global $wpdb;

		$payment_method    = sanitize_key( (string) ( $args['payment_method'] ?? '' ) );
		$client_package_id = (int) ( $args['client_package_id'] ?? 0 );
		$comp_package_id   = (int) ( $args['comp_package_id'] ?? 0 );
		$comp_quantity     = (int) ( $args['comp_quantity'] ?? 0 ); // Variable-quantity packs (1.150.0); 0 = pack default.
		$amount_paid       = (float) ( $args['amount_paid'] ?? 0.0 );
		$send_confirmation = ! empty( $args['send_confirmation'] );
		$override_conflict = ! empty( $args['override_conflict'] );
		$from_desk         = 'front_desk' === ( $args['source'] ?? 'admin' );

		if ( $client_id <= 0 ) {
			return self::error( __( 'Invalid client.', 'gather-grove-booking' ) );
		}
		if ( $session_id <= 0 ) {
			return self::error( __( 'Invalid session.', 'gather-grove-booking' ) );
		}
		if ( ! in_array( $payment_method, self::METHODS, true ) ) {
			return self::error( __( 'Invalid payment method.', 'gather-grove-booking' ) );
		}

		// Validate session exists + bookable. Past sessions (backfill) are
		// typically status 'completed' — allowed here; cancelled sessions are
		// not. start_datetime + end_datetime feed the double-booking check.
		$session_row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, status, class_id, start_datetime, end_datetime FROM %i WHERE id = %d',
				DbTables::sessions(),
				$session_id
			)
		);
		if ( ! $session_row ) {
			return self::error( __( 'Session not found.', 'gather-grove-booking' ), 404 );
		}
		if ( ! in_array( (string) $session_row->status, [ 'scheduled', 'completed' ], true ) ) {
			return self::error( __( 'This session is not available for booking.', 'gather-grove-booking' ) );
		}
		$is_past = strtotime( (string) $session_row->start_datetime ) <= time();

		// Demo Mode (spec §6.4): Front Desk never seats a real client in a
		// demo class, or a demo client in a real one.
		if ( $from_desk ) {
			$demo_refusal = DeskDemoGuard::booking_refusal( $client_id, $session_id );
			if ( null !== $demo_refusal ) {
				return self::error( $demo_refusal, 409 );
			}
		}

		// Client double-booking pre-check (PR 5, v0.7.97). Soft-warn: when the
		// client already holds an overlapping booking, return 409 with the
		// conflict list unless staff chose to override. Same payload shape as
		// SessionsPage's edit flow.
		if ( ! $override_conflict ) {
			$client_conflicts = ClientConflictChecker::check_conflict(
				$client_id,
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
				return [
					'ok'        => false,
					'status'    => 409,
					'message'   => __( 'This client is already booked into another session at the same time.', 'gather-grove-booking' ),
					'conflict'  => true,
					'conflicts' => $payload,
				];
			}
		} else {
			Logger::info(
				'Staff booking: studio overrode a client double-booking warning.',
				[
					'session_id' => $session_id,
					'client_id'  => $client_id,
					'user_id'    => get_current_user_id(),
				]
			);
		}

		// BookingService::create_booking() expects $client_id as gg_clients.id.
		$booking_args = [
			'session_id'              => $session_id,
			'client_id'               => $client_id,
			'notes'                   => $from_desk
				? __( 'Front desk booking', 'gather-grove-booking' )
				: __( 'Admin manual booking', 'gather-grove-booking' ),
			'bypass_membership_check' => true,
			// Staff-initiated bookings are a deliberate studio action — skip
			// the requires_approval gate (rule 125's admin-bypass contract;
			// audit D1 F4).
			'bypass_approval_check'   => true,
			// Staff-created bookings never dead-end on an unsigned waiver —
			// book and flag "waiver pending" in the notes (walk-in contract)
			// so the studio collects it at the visit.
			'bypass_waiver'           => true,
			'bypass_waiver_context'   => $from_desk ? __( 'front desk booking', 'gather-grove-booking' ) : __( 'admin booking', 'gather-grove-booking' ),
			'bypass_intake'           => true,
			'bypass_intake_context'   => $from_desk ? __( 'front desk booking', 'gather-grove-booking' ) : __( 'admin booking', 'gather-grove-booking' ),
			// Audit D1 F3: a full session must surface a clear "session is
			// full" error to staff — not silently waitlist the client while
			// the screen reports a failure.
			'bypass_waitlist'         => true,
		];

		// Past-session backfill — the client attended but was never
		// registered. A confirmation email for a class that already ran makes
		// no sense, so it is forced off (an invoice email still goes).
		if ( $is_past ) {
			$booking_args['allow_completed_session']    = true;
			$booking_args['bypass_started_gate']        = true;
			$booking_args['bypass_registration_window'] = true;
			$booking_args['bypass_waiver_context']      = __( 'admin backfill', 'gather-grove-booking' );
			$booking_args['bypass_intake_context']      = __( 'admin backfill', 'gather-grove-booking' );
			$booking_args['notes']                      = __( 'Admin manual booking (past-session backfill)', 'gather-grove-booking' );
			$send_confirmation                          = false;
		}

		// Sliding scale (rule 135, 1.260.0): staff may record any amount
		// inside the class's band — the typed amount IS the price, so it is
		// also the booking's total — but not above the maximum, and not below
		// the floor except through Comp or Mark as paid (admin_override), the
		// existing staff override. A typed card's amount is checked when the
		// card form opens (DeskTypedCard::amount_for()).
		$sliding_class = ClassPrice::is_pwyw( (int) $session_row->class_id );
		if ( $sliding_class && in_array( $payment_method, self::SLIDING_METHODS, true ) ) {
			$amount_paid = round( $amount_paid, 2 );
			$refusal     = ClassPrice::staff_refusal( (int) $session_row->class_id, $amount_paid );
			if ( null !== $refusal ) {
				return self::error( $refusal['message'] );
			}
		}

		$invoice_user_id = 0;
		$charged_intent  = '';
		$typed_card      = false;
		$pack_note       = '';

		try {
			switch ( $payment_method ) {
				case 'existing_package':
					if ( $client_package_id <= 0 ) {
						return self::error( __( 'Please select a package.', 'gather-grove-booking' ) );
					}
					// Sanity: ensure the package belongs to this client.
					$owned = $wpdb->get_var(
						$wpdb->prepare(
							'SELECT id FROM %i WHERE id = %d AND client_id = %d LIMIT 1',
							DbTables::client_packages(),
							$client_package_id,
							$client_id
						)
					);
					if ( ! $owned ) {
						return self::error( __( 'Selected package does not belong to this client.', 'gather-grove-booking' ) );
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
											return self::error( __( 'Comp packages are not available on this site.', 'gather-grove-booking' ) );
					
					
					break;

				case 'cash':
				case 'check':
				case 'card_terminal':
				case 'bank_transfer':
				case 'admin_override':
					$booking_args['booking_type']   = 'dropin';
					$booking_args['payment_status'] = 'paid';
					$booking_args['payment_method'] = $payment_method;
					$booking_args['amount_paid']    = max( 0.0, $amount_paid );
					$booking_args['transaction_id'] = 'admin_' . $payment_method;
					// On a sliding scale the amount staff took is the price
					// (rule 135) — not the drop-in price it would otherwise
					// default to. Mark as paid keeps the class's own total.
					if ( $sliding_class && 'admin_override' !== $payment_method ) {
						$booking_args['total_amount'] = max( 0.0, $amount_paid );
					}
					break;

				case 'balance':
					// Studio-credit debit — runs INSIDE the booking transaction
					// (BalanceService::debit_within_tx, rule 126): insufficient
					// balance rolls the whole booking back unless the class
					// allows overdraft.
					if ( $amount_paid < 0.01 ) {
						return self::error( __( 'Enter the amount to debit from the client\'s balance.', 'gather-grove-booking' ) );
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

				case 'saved_card':
					
					// Every check above has passed, so the seat is real; a
					// booking that still fails below refunds the charge.
											return self::error( __( 'Card on file is not available on this site.', 'gather-grove-booking' ) );
					
					
					break;

				case 'typed_card':
					// A card typed into Stripe's Payment Element at the desk
					
					// intent is verified with Stripe here and captured only
					// once the booking exists below — a class that refuses the
					// booking releases the hold, it never charges and refunds.
											return self::error( __( 'Card payments at the desk are not available on this site.', 'gather-grove-booking' ) );
					
					
					break;

				case 'buy_pack':
					// Sell a pack at the desk and spend its first credit here
					
					// leaves the client the pack they paid for.
											return self::error( __( 'Packs are not available on this site.', 'gather-grove-booking' ) );
					
					
					break;

				case 'invoice':
					// Book now (payment pending) + create and email an invoice
					// with a Stripe payment link. Invoices key on a WP USER id,
					// so resolve and validate the target BEFORE the booking is
					// created; login-less dependents can't be invoiced directly.
					if ( $amount_paid < 0.50 ) {
						return self::error( sprintf( /* translators: %s: minimum amount, e.g. "$0.50" */ __( 'Invoice amount must be at least %s.', 'gather-grove-booking' ), \GatherGrove\Booking\Utilities\CurrencyHelper::site( 0.50 ) ) );
					}
					$invoice_user_id = (int) $wpdb->get_var(
						$wpdb->prepare( 'SELECT user_id FROM %i WHERE id = %d LIMIT 1', DbTables::clients(), $client_id )
					);
					if ( $invoice_user_id <= 0 ) {
						return self::error( __( 'This member has no account to invoice — invoice the household payer instead.', 'gather-grove-booking' ) );
					}
					$booking_args['booking_type']   = 'dropin';
					$booking_args['payment_method'] = 'invoice';
					$booking_args['payment_status'] = 'pending';
					$booking_args['amount_paid']    = 0.00;
					// The invoice amount is what is owed. It also exempts the
					// booking from BookingService's $0-price rule (1.187.0).
					$booking_args['total_amount']   = $amount_paid;
					break;
			}
		} catch ( \Throwable $e ) {
			Logger::error( 'Staff booking: pre-create failed', [
				'client_id'      => $client_id,
				'session_id'     => $session_id,
				'payment_method' => $payment_method,
				'error'          => $e->getMessage(),
			] );
			return self::error( __( 'Could not prepare booking. See logs.', 'gather-grove-booking' ), 500 );
		}

		// do_action( 'gather_grove_booking_confirmed' ) fires synchronously
		// inside create_booking(), before we know the booking id — so hook it
		// at priority 1 for this one call to install the suppression transient
		// NotificationService checks.
		$suppressor = null;
		if ( ! $send_confirmation ) {
			$suppressor = static function ( int $booking_id ): void {
				set_transient( 'gather_grove_suppress_confirm_' . $booking_id, 1, 30 );
			};
			add_action( 'gather_grove_booking_confirmed', $suppressor, 1, 1 );
		}

		$result = ( new BookingService() )->create_booking( $booking_args );

		if ( $suppressor ) {
			remove_action( 'gather_grove_booking_confirmed', $suppressor, 1 );
		}

		$status     = (string) ( $result['status'] ?? '' );
		$booking_id = (int) ( $result['booking_id'] ?? 0 );

		if ( 'confirmed' !== $status || $booking_id <= 0 ) {
			if ( '' !== $charged_intent ) {
				
			}
			return self::error( (string) ( $result['message'] ?? __( 'Could not create booking.', 'gather-grove-booking' ) ) );
		}

		// Typed card: the booking stands, so take the money now.
		$suffix = '' !== $pack_note ? ' ' . $pack_note : '';
		if ( $typed_card ) {
			
		}

		// Card on file: the Stripe payment row Reports counts.
		if ( '' !== $charged_intent ) {
			TransactionService::record_booking_payment(
				$booking_id,
				$client_id,
				$amount_paid,
				$charged_intent,
				$typed_card
					? __( 'Card typed in at the front desk', 'gather-grove-booking' )
					: __( 'Card on file, charged at the front desk', 'gather-grove-booking' ),
				(string) \GatherGrove\Booking\Admin\Settings\SettingsManager::get( 'general.currency', 'USD' )
			);
		}

		// Past-session backfill: the client was in the room — stamp the
		// attendance roster 'attended', same as instructor walk-ins.
		if ( $is_past ) {
			WalkInService::stamp_attendance( $session_id, $booking_id, $client_id );
		}

		// Money taken at the desk reaches the ledger, so Reports sees it (rule 198).
		if ( in_array( $payment_method, self::DESK_PAYMENT_METHODS, true ) ) {
			PayAtDoor::record_desk_payment( $booking_id, $client_id, (float) $booking_args['amount_paid'], $payment_method );
		}

		// Invoice method: the booking is confirmed (payment pending); now
		// create the invoice and email the payment link. A failure here never
		// unwinds the booking — staff are told exactly what still needs doing.
		if ( 'invoice' === $payment_method ) {
			$invoice_id = InvoiceService::create_invoice(
				$invoice_user_id,
				$amount_paid,
				self::invoice_line_label( (int) $session_row->class_id, (string) $session_row->start_datetime ),
				'booking',
				$booking_id
			);
			if ( is_wp_error( $invoice_id ) ) {
				Logger::error( 'Staff booking: invoice creation failed', [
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

		return [
			'ok'         => true,
			'booking_id' => $booking_id,
			'message'    => __( 'Booking created successfully.', 'gather-grove-booking' ) . $suffix,
		];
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
			$when = DateTimeHelper::wp_format( DateTimeHelper::to_local(
				DateTimeHelper::from_db( $start_datetime ),
				DateTimeHelper::get_site_timezone()
			), (string) get_option( 'date_format', 'M j, Y' ) );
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
	 * A failed result. 400 unless the caller says otherwise.
	 *
	 * @return array{ok: false, status: int, message: string}
	 */
	private static function error( string $message, int $status = 400 ): array {
		return [
			'ok'      => false,
			'status'  => $status,
			'message' => $message,
		];
	}
}
