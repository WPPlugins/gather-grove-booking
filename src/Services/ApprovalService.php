<?php
/**
 * Approval workflow service — flips bookings between pending_approval
 * and confirmed / cancelled.
 *
 * Approval flow (rule 125):
 *   1. Client books a class with gg_class_requires_approval=1.
 *   2. BookingService::create_booking() inserts the booking with
 *      status='pending_approval'. Payment settles normally if the
 *      payment method is Stripe / package / free / comp.
 *   3. NotificationService::on_booking_pending_approval() sends an
 *      email to the class instructor + admins with signed-token URLs
 *      pointing at the approval REST endpoints.
 *   4a. Approve  → ApprovalService::approve()  → status flips to
 *       'confirmed' + payment_confirmed action fires + existing
 *       BookingConfirmedEmail goes out to the client.
 *   4b. Reject   → ApprovalService::reject()   → Stripe refund (if
 *       applicable) + status flips to 'cancelled' + seats_taken
 *       decremented + BookingRejectedEmail goes to the client.
 *
 * Rule 7: notifications fire after DB commit, never inside the
 * transaction. Rule 53's suppression transient is honoured.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\Booking;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Payments\PaymentManager;
use GatherGrove\Booking\Utilities\Logger;

final class ApprovalService {

	/**
	 * Approves a pending booking.
	 *
	 * @param int    $booking_id Booking to approve.
	 * @param int    $user_id    WP user ID acting as approver (logged at INFO
	 *                           for the audit trail). 0 when the approval
	 *                           came in via signed-token email link without
	 *                           a logged-in session.
	 *
	 * @return array{status: string, message: string}
	 */
	public static function approve( int $booking_id, int $user_id = 0 ): array {
		global $wpdb;

		if ( $booking_id <= 0 ) {
			return [ 'status' => 'error', 'message' => __( 'Invalid booking ID.', 'gather-grove-booking' ) ];
		}

		$booking = Booking::find( $booking_id );
		if ( null === $booking ) {
			return [ 'status' => 'error', 'message' => __( 'Booking not found.', 'gather-grove-booking' ) ];
		}

		if ( 'pending_approval' !== (string) $booking->status ) {
			return [
				'status'  => 'error',
				'message' => sprintf(
					/* translators: %s: current booking status */
					__( 'Booking is not pending approval (current status: %s).', 'gather-grove-booking' ),
					(string) $booking->status
				),
			];
		}

		// Enrollment children are approved as a unit via their parent —
		// flipping one child here would desync it from the parent enrollment
		// (still 'pending') and its sibling bookings.
		if ( ! empty( $booking->enrollment_id ) ) {
			return [
				'status'  => 'error',
				'message' => __( 'This booking is part of a course enrollment — approve or reject the enrollment itself (Enrollments page).', 'gather-grove-booking' ),
			];
		}

		// Guest seats (Me + Guests) ride their parent's approval — the group
		// is approved or rejected as a unit via the buyer's booking.
		if ( ! empty( $booking->parent_booking_id ) ) {
			return [
				'status'  => 'error',
				'message' => __( 'This is a guest seat on a group booking — approve or reject the group\'s primary booking instead.', 'gather-grove-booking' ),
			];
		}

		$updated = $wpdb->update(
			DbTables::bookings(),
			[
				'status'     => 'confirmed',
				'updated_at' => current_time( 'mysql', true ),
			],
			[ 'id' => $booking_id ],
			[ '%s', '%s' ],
			[ '%d' ]
		);

		if ( false === $updated ) {
			Logger::error( 'ApprovalService::approve UPDATE failed', [
				'booking_id' => $booking_id,
				'error'      => $wpdb->last_error,
			] );
			return [ 'status' => 'error', 'message' => __( 'Database error approving booking.', 'gather-grove-booking' ) ];
		}

		// Me + Guests cascade: confirm the group's guest seats alongside the
		// parent, and release their deferred "you've been added" emails —
		// they were held back while the studio could still reject the group.
		$guest_children = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, client_id, session_id FROM %i
				 WHERE parent_booking_id = %d AND status = 'pending_approval'",
				DbTables::bookings(),
				$booking_id
			)
		);
		foreach ( (array) $guest_children as $child ) {
			$wpdb->update(
				DbTables::bookings(),
				[
					'status'     => 'confirmed',
					'updated_at' => current_time( 'mysql', true ),
				],
				[ 'id' => (int) $child->id ],
				[ '%s', '%s' ],
				[ '%d' ]
			);
		}

		Logger::info( 'Booking approved', [
			'booking_id' => $booking_id,
			'user_id'    => $user_id,
		] );

		// Post-commit notifications (rule 7).
		do_action(
			'gather_grove_booking_approved',
			$booking_id,
			(int) $booking->session_id,
			(int) ( $booking->client_id ?? 0 ),
			$user_id
		);

		// Reuse the existing payment_confirmed pathway so
		// BookingConfirmedEmail goes out to the client + instructor
		// immediate-cadence notifications fire. Only fire when payment is
		// already settled — Stripe drop-in bookings stuck at 'pending'
		// still go through the webhook flow when payment_intent.succeeded
		// arrives (WebhookController now respects pending_approval).
		$payment_status = (string) $booking->payment_status;
		// A pay-at-the-door booking (#254) is final too — nothing online
		// will ever confirm it.
		if ( in_array( $payment_status, [ 'free', 'comp', 'paid', 'completed', PayAtDoor::STATUS ], true ) ) {
			do_action(
				'gather_grove_booking_payment_confirmed',
				$booking_id,
				(int) $booking->session_id,
				(int) ( $booking->client_id ?? 0 ),
				$payment_status
			);
		}

		// Deferred guest-seat announcements (see BookingService Step 10).
		foreach ( (array) $guest_children as $child ) {
			do_action(
				'gather_grove_guest_seat_created',
				(int) $child->id,
				(int) ( $child->client_id ?? 0 ),
				$booking_id,
				(int) $child->session_id
			);
		}

		return [ 'status' => 'ok', 'message' => __( 'Booking approved.', 'gather-grove-booking' ) ];
	}

	/**
	 * Rejects a pending booking. Flips status + frees the seat(s) FIRST,
	 * then issues a full Stripe refund when a settled Stripe charge is on
	 * file, then returns everything else the booking consumed (pack
	 * seats, session credit, invoice, promo, studio-credit debit) via
	 * BookingService::restore_entitlements(), and finally offers the freed
	 * seats to the waitlist.
	 *
	 * @param int    $booking_id Booking to reject.
	 * @param int    $user_id    Approver/admin acting on the decision.
	 * @param string $reason     Optional reason surfaced in the
	 *                           rejection email to the client.
	 *
	 * @return array{status: string, message: string}
	 */
	public static function reject( int $booking_id, int $user_id = 0, string $reason = '' ): array {
		global $wpdb;

		if ( $booking_id <= 0 ) {
			return [ 'status' => 'error', 'message' => __( 'Invalid booking ID.', 'gather-grove-booking' ) ];
		}

		$booking = Booking::find( $booking_id );
		if ( null === $booking ) {
			return [ 'status' => 'error', 'message' => __( 'Booking not found.', 'gather-grove-booking' ) ];
		}

		if ( 'pending_approval' !== (string) $booking->status ) {
			return [
				'status'  => 'error',
				'message' => sprintf(
					/* translators: %s: current booking status */
					__( 'Booking is not pending approval (current status: %s).', 'gather-grove-booking' ),
					(string) $booking->status
				),
			];
		}

		// Enrollment children are rejected as a unit via their parent — see
		// the matching guard in approve().
		if ( ! empty( $booking->enrollment_id ) ) {
			return [
				'status'  => 'error',
				'message' => __( 'This booking is part of a course enrollment — approve or reject the enrollment itself (Enrollments page).', 'gather-grove-booking' ),
			];
		}

		$payment_method   = (string) $booking->payment_method;
		$payment_status   = (string) $booking->payment_status;
		$transaction_id   = (string) ( $booking->transaction_id ?? '' );
		$session_id       = (int) $booking->session_id;
		$seats_freed      = max( 1, (int) ( $booking->group_size ?? 1 ) );
		$refund_attempted = false;
		$refund_ok        = true;

		// DB first, Stripe second (rule 111). The reverse order risked
		// refund-issued + DB-rolled-back: the studio without the money and the
		// client still holding a seat.
		$wpdb->query( 'START TRANSACTION' );

		try {
			$updated = $wpdb->update(
				DbTables::bookings(),
				[
					'status'              => 'cancelled',
					'cancellation_reason' => sanitize_textarea_field( $reason ),
					'cancelled_at'        => current_time( 'mysql', true ),
					'updated_at'          => current_time( 'mysql', true ),
				],
				[ 'id' => $booking_id ],
				[ '%s', '%s', '%s', '%s' ],
				[ '%d' ]
			);

			if ( false === $updated ) {
				$wpdb->query( 'ROLLBACK' );
				Logger::error( 'ApprovalService::reject UPDATE failed', [
					'booking_id' => $booking_id,
					'error'      => $wpdb->last_error,
				] );
				return [ 'status' => 'error', 'message' => __( 'Database error rejecting booking.', 'gather-grove-booking' ) ];
			}

			// Me + Guests cascade: a rejected group takes its guest seats with
			// it. Status-only — the parent's group_size decrement below
			// returns every seat, and the guests were never announced (their
			// seat emails are deferred until approval).
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE %i
					 SET status = 'cancelled',
					     cancellation_reason = %s,
					     cancelled_at = %s,
					     updated_at = %s
					 WHERE parent_booking_id = %d
					   AND status = 'pending_approval'",
					DbTables::bookings(),
					__( 'Group booking rejected', 'gather-grove-booking' ),
					current_time( 'mysql', true ),
					current_time( 'mysql', true ),
					$booking_id
				)
			);

			// Decrement seats_taken — GREATEST guards against going below 0
			// in the (rare) edge case of an orphaned counter. Restores the
			// booking's FULL seat count: a group booking held group_size
			// seats (pre-existing gap — rejection used to free only 1 of N).
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE %i
					 SET seats_taken = CASE WHEN seats_taken > %d THEN seats_taken - %d ELSE 0 END,
					     updated_at  = UTC_TIMESTAMP()
					 WHERE id = %d",
					DbTables::sessions(),
					$seats_freed,
					$seats_freed,
					$session_id
				)
			);

			$wpdb->query( 'COMMIT' );

		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );
			Logger::error( 'ApprovalService::reject transaction failed', [
				'booking_id' => $booking_id,
				'error'      => $e->getMessage(),
			] );
			return [ 'status' => 'error', 'message' => __( 'Unexpected error rejecting booking.', 'gather-grove-booking' ) ];
		}

		// The card part goes back through the cancel's own refund rail
		// (audit 2026-11 R2-M6 / R2-M7): it claims the booking, refunds the
		// card, takes the charge off the ledger and logs the refund. That
		// covers a card booking and the card part of a credit + card one. A
		// direct gateway call here left the refunded charge in revenue, and
		// skipped the card part of a split payment altogether. A failed
		// refund is logged and the rejection stands; the booking keeps its
		// paid status so staff can refund it from the Bookings page.
		$card_method = in_array( $payment_method, [ 'stripe', 'balance_and_card' ], true );
		if ( $card_method && in_array( $payment_status, [ 'paid', 'completed' ], true ) ) {
			$card_refund = CancellationRefund::refund(
				$booking,
				CancellationRefund::TO_CARD,
				sprintf(
					/* translators: %d: booking ID */
					__( 'Booking #%d rejected — refunded to the card', 'gather-grove-booking' ),
					$booking_id
				)
			);

			if ( 'refunded' === $card_refund['status'] ) {
				$refund_attempted = true;
				$refund_ok        = true;
			} elseif ( 'error' === $card_refund['status'] ) {
				$refund_attempted = true;
				$refund_ok        = false;
			} elseif ( '' !== $transaction_id ) {
				// A charge with no ledger row to carve (a booking from before
				// the ledger carried it): refund the charge itself and record it.
				$refund_attempted = true;
				$gateway          = PaymentManager::get_active();
				$refund           = null !== $gateway ? $gateway->refund_payment( $transaction_id, 0.00 ) : [ 'success' => false, 'error' => 'No active payment gateway.' ];
				$refund_ok        = ! empty( $refund['success'] );
				if ( $refund_ok ) {
					TransactionService::log(
						'refund',
						(int) ( $booking->client_id ?? 0 ),
						-1 * round( (float) ( $booking->amount_paid ?? 0 ), 2 ),
						[
							'booking_id'     => $booking_id,
							'stripe_id'      => (string) ( $refund['refund_id'] ?? '' ),
							'payment_method' => $payment_method,
							'status'         => 'completed',
							'description'    => __( 'Booking rejected — refunded to the card', 'gather-grove-booking' ),
						]
					);
				} else {
					Logger::error( 'ApprovalService::reject — card refund failed', [
						'booking_id'     => $booking_id,
						'transaction_id' => $transaction_id,
						'stripe_error'   => (string) ( $refund['error'] ?? '' ),
					] );
				}
			}
		}

		// Hand back what the booking consumed — the same restore a
		// cancellation runs (pack seats, session credit, invoice, promo) plus
		// the studio-credit debit, which a rejection returns because the
		// studio, not the member, made the call. A promo stays consumed only
		// when a Stripe refund was attempted and failed: the money has not
		// come back yet, so the admin refund path releases it later.
		$restored = ( new BookingService() )->restore_entitlements( $booking, [
			'refund_balance' => true,
			'release_promo'  => ! ( $refund_attempted && ! $refund_ok ),
			'balance_reason' => sprintf(
				/* translators: %d: booking ID */
				__( 'Booking #%d rejected — returned to balance', 'gather-grove-booking' ),
				$booking_id
			),
		] );

		// Refunded only when everything that was paid went back: a card part
		// that failed leaves the booking paid, whatever the credit part did.
		if ( ( $refund_attempted && $refund_ok ) || ( ! $refund_attempted && ! empty( $restored['balance_refunded'] ) ) ) {
			$wpdb->update(
				DbTables::bookings(),
				[
					'payment_status' => 'refunded',
					'updated_at'     => current_time( 'mysql', true ),
				],
				[ 'id' => $booking_id ],
				[ '%s', '%s' ],
				[ '%d' ]
			);
		}

		Logger::info( 'Booking rejected', [
			'booking_id'       => $booking_id,
			'user_id'          => $user_id,
			'reason'           => $reason,
			'refund_attempted' => $refund_attempted,
			'refund_ok'        => $refund_ok,
			'restored'         => $restored,
		] );

		// Suppress the generic booking-cancelled email (rule 53) so the
		// client only receives the dedicated BookingRejectedEmail
		// triggered by gather_grove_booking_rejected below.
		set_transient( 'gather_grove_suppress_cancel_' . $booking_id, true, 30 );

		// Fire cancellation action (for cache invalidation, etc.) — the
		// suppress transient short-circuits the email-sending listener.
		do_action( 'gather_grove_booking_cancelled', $booking_id, $reason );

		// Approval-specific rejection event so NotificationService can
		// dispatch BookingRejectedEmail. Payload includes the resolved
		// refund state so the email can adapt copy ("Your card was
		// refunded" vs "No charge was made") without re-querying.
		do_action(
			'gather_grove_booking_rejected',
			$booking_id,
			$session_id,
			(int) ( $booking->client_id ?? 0 ),
			$reason,
			$refund_attempted && $refund_ok
		);

		// The freed seats go to the queue, one waiter each — a rejection
		// used to free them and never advance the waitlist at all.
		( new WaitlistService() )->promote_for_freed_seats( $session_id, $seats_freed );

		return [ 'status' => 'ok', 'message' => __( 'Booking rejected.', 'gather-grove-booking' ) ];
	}

	/**
	 * Mints a signed token used in instructor approval-request emails.
	 * Binds the token to the booking ID + created_at so a status flip
	 * (or row deletion) invalidates the token automatically.
	 *
	 * Token shape: wp_hash( booking_id . '|' . created_at . '|approval' ).
	 * Verification uses hash_equals() per rule 63.
	 */
	public static function generate_token( int $booking_id, string $created_at ): string {
		return wp_hash( $booking_id . '|' . $created_at . '|approval' );
	}

	/**
	 * Verifies a token. Returns true when the supplied token matches the
	 * one generated from the booking's current state.
	 */
	public static function verify_token( int $booking_id, string $supplied_token ): bool {
		if ( $booking_id <= 0 || '' === $supplied_token ) {
			return false;
		}
		$booking = Booking::find( $booking_id );
		if ( null === $booking ) {
			return false;
		}
		$expected = self::generate_token( $booking_id, (string) $booking->created_at );
		return hash_equals( $expected, $supplied_token );
	}
}
