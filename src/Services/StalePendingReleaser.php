<?php
/**
 * Releases a card-pending booking that never got funded.
 *
 * The one place that decides what to do with a `status='confirmed'` +
 * `payment_status='pending'` row whose card confirmation never settled.
 * Two callers share it:
 *
 *  - BookingCleanupJob — the 15-minute sweep (the safety net).
 *  - BookingService::create_booking() — Step 2a, when the SAME booker
 *    retries the SAME session seconds later. A card confirm that fails
 *    client-side (incomplete number, decline) leaves the first attempt
 *    holding the seat; a logged-out booker cannot cancel it (the cancel
 *    route needs the uuid), so before this the retry found the slot full
 *    and was silently WAITLISTED with a success message and no payment
 *    (chakrabreathing.org booking #295, 2026-08-27).
 *
 * @package GatherGrove\Booking
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\Booking;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Payments\Gateways\StripeGateway;
use GatherGrove\Booking\Payments\PaymentIntentVerifier;
use GatherGrove\Booking\REST\Controllers\WebhookController;
use GatherGrove\Booking\Utilities\Logger;

final class StalePendingReleaser {

	public const SETTLED   = 'settled';
	public const DEFERRED  = 'deferred';
	public const CANCELLED = 'cancelled';
	public const SKIPPED   = 'skipped';

	/**
	 * A pending row with NO PaymentIntent younger than this is left alone.
	 *
	 * The controller INSERTs the booking first and mints the intent a moment
	 * later, so an empty intent id on a row seconds old is most likely a
	 * sibling submit still in flight (a double-click, two tabs) — not an
	 * abandoned attempt. Cancelling it from under that request would strand a
	 * charge with no booking. The sweep's own rows are 15 minutes old and
	 * never trip this.
	 */
	public const NO_INTENT_AGE_FLOOR_SECONDS = 60;

	/**
	 * Card-pending rows this booker holds on a session, oldest first.
	 *
	 * Mirrors the sweep's WHERE: seat-holding (confirmed OR pending_approval
	 * — a requires-approval class holds the seat the same way) + pending +
	 * not invoice-backed (an invoice may legitimately sit unpaid for days).
	 * Group children (`parent_booking_id`) are released with their parent,
	 * never alone.
	 *
	 * @return int[] booking ids
	 */
	public static function find_for_booker( int $session_id, ?int $client_id, string $guest_email ): array {
		global $wpdb;

		if ( $session_id <= 0 ) {
			return [];
		}
		$client_id = (int) $client_id;
		if ( $client_id <= 0 && '' === $guest_email ) {
			return [];
		}

		// One fixed statement: a known client matches on client_id alone;
		// otherwise (client_id = 0) the guest matches on email alone.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM %i
				 WHERE session_id = %d
				   AND ( ( %d > 0 AND client_id = %d ) OR ( %d = 0 AND guest_email = %s ) )
				   AND status IN ( 'confirmed', 'pending_approval' )
				   AND payment_status = 'pending'
				   AND ( payment_method IS NULL OR payment_method <> 'invoice' )
				   AND parent_booking_id IS NULL
				 ORDER BY created_at ASC",
				DbTables::bookings(),
				$session_id,
				$client_id,
				$client_id,
				$client_id,
				$guest_email
			)
		);

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Release one stale row. Asks Stripe first when an intent exists.
	 *
	 * - succeeded  → settle it exactly as the webhook would (SETTLED).
	 * - processing / unknown → leave it alone (DEFERRED).
	 * - otherwise  → cancel the intent, then cancel the booking with the
	 *   cancellation email suppressed — the buyer saw the decline inline
	 *   (CANCELLED). If Stripe refuses to cancel, defer: the seat and the
	 *   money must never disagree.
	 * - no intent at all → only once the row is older than
	 *   NO_INTENT_AGE_FLOOR_SECONDS; younger rows are a submit still in
	 *   flight (DEFERRED).
	 *
	 * @param bool $promote_waitlist Advance the waitlist for the freed seat.
	 *                               The sweep leaves this true; the
	 *                               booking-time retry passes false because
	 *                               the seat is the retry's own.
	 */
	public static function release( int $booking_id, ?string $pi_id, string $reason, bool $promote_waitlist = true ): string {
		if ( $booking_id <= 0 ) {
			return self::SKIPPED;
		}

		$pi_id = trim( (string) $pi_id );
		if ( '' === $pi_id ) {
			$row        = Booking::find( $booking_id );
			$created_at = null !== $row ? (string) ( $row->created_at ?? '' ) : '';
			$created_ts = '' !== $created_at ? strtotime( $created_at . ' UTC' ) : false;
			if ( false !== $created_ts && ( time() - $created_ts ) < self::NO_INTENT_AGE_FLOOR_SECONDS ) {
				return self::DEFERRED;
			}
		} else {
			$intent = PaymentIntentVerifier::retrieve( $pi_id );
			$status = null !== $intent ? (string) ( $intent->status ?? '' ) : '';

			if ( 'succeeded' === $status ) {
				( new WebhookController() )->process_webhook_event( [
					'event_type' => 'payment_intent.succeeded',
					'data'       => [
						'id'              => $pi_id,
						'amount_received' => (int) ( $intent->amount_received ?? 0 ),
						'currency'        => (string) ( $intent->currency ?? '' ),
						'metadata'        => PaymentIntentVerifier::metadata( $intent ),
					],
				] );
				return self::SETTLED;
			}

			if ( '' === $status || 'processing' === $status ) {
				return self::DEFERRED;
			}

			if ( 'canceled' !== $status && ! ( new StripeGateway() )->cancel_intent( $pi_id ) ) {
				return self::DEFERRED;
			}
		}

		set_transient( 'gather_grove_suppress_cancel_' . $booking_id, 1, 30 );

		$ok = ( new BookingService() )->cancel_booking( $booking_id, $reason, 0, $promote_waitlist );
		if ( ! $ok ) {
			delete_transient( 'gather_grove_suppress_cancel_' . $booking_id );
			Logger::warning( 'StalePendingReleaser: cancel_booking refused', [ 'booking_id' => $booking_id ] );
			return self::DEFERRED;
		}

		return self::CANCELLED;
	}
}
