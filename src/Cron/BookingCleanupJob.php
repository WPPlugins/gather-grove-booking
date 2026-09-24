<?php
/**
 * Sweeps stale "pending" bookings whose Stripe charge never settled.
 *
 * Runs every 5 minutes via WP-Cron on the
 * gather_grove_cleanup_pending_bookings hook. Cancels any booking with
 * payment_status='pending' that is older than the grace window (15 min
 * by default) so the held seat is released.
 *
 * Backstop for the JS fire-and-forget cancel on client-side payment
 * failure — if the cancel request never reaches the server (network
 * drop, tab closed, etc.), this job eventually reclaims the seat.
 *
 * No customer email is sent on sweep. The customer sees the payment
 * failure inline in the booking form at the time of the decline, so
 * a delayed "your seat has been released" email would be noise.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Cron;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\BookingService;
use GatherGrove\Booking\Services\StalePendingReleaser;
use GatherGrove\Booking\Utilities\Logger;

final class BookingCleanupJob {

	/**
	 * The WP-Cron hook name for this job.
	 */
	public const HOOK = 'gather_grove_cleanup_pending_bookings';

	/**
	 * How long a booking is allowed to sit in payment_status='pending'
	 * before the sweeper cancels it. Covers 3DS / SCA round-trips and
	 * slow Stripe webhook delivery without being so long that it holds
	 * a seat from a legitimate buyer.
	 */
	private const GRACE_MINUTES = 15;

	/**
	 * Maximum bookings to process per cron run. The job runs every 5
	 * minutes so a backlog would resolve within a handful of runs even
	 * at this cap.
	 */
	private const BATCH_SIZE = 100;

	/**
	 * Entry point called by the cron hook.
	 */
	public function run(): void {
		global $wpdb;

		$bookings_t = DbTables::bookings();

		// Seat-holding bookings with payment_status='pending' older than the
		// grace window. 'pending_approval' holds a seat exactly as
		// 'confirmed' does (rule 125) — a failed card on a requires-approval
		// class used to sit outside this sweep and hold the seat until a
		// human rejected it. The status filter still avoids anything already
		// cancelled or waitlisted.
		// Invoice-backed bookings are excluded: payment_method='invoice'
		// means the client received an invoice (potentially with a Stripe
		// Payment Link) and may take days to pay. Sweeping those would
		// cancel legitimate walk-ins before the buyer has a chance to
		// settle. Invoice status and expiry are managed by InvoiceService
		// separately.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, stripe_payment_intent_id
				 FROM %i
				 WHERE status          IN ( 'confirmed', 'pending_approval' )
				   AND payment_status  = 'pending'
				   AND ( payment_method IS NULL OR payment_method <> 'invoice' )
				   AND created_at      < DATE_SUB( UTC_TIMESTAMP(), INTERVAL %d MINUTE )
				 ORDER BY created_at ASC
				 LIMIT %d",
				$bookings_t,
				self::GRACE_MINUTES,
				self::BATCH_SIZE
			)
		);

		if ( empty( $rows ) ) {
			return;
		}

		$service   = new BookingService();
		$cancelled = 0;
		$settled   = 0;
		$deferred  = 0;

		foreach ( $rows as $row ) {
			$booking_id = absint( $row->id );
			if ( $booking_id <= 0 ) {
				continue;
			}

			// Settle / defer / cancel is shared with the booking-time retry
			// release (BookingService Step 2a) — see StalePendingReleaser.
			$outcome = StalePendingReleaser::release(
				$booking_id,
				(string) ( $row->stripe_payment_intent_id ?? '' ),
				__( 'Payment did not complete within the grace window.', 'gather-grove-booking' )
			);
			if ( StalePendingReleaser::SETTLED === $outcome ) {
				++$settled;
			} elseif ( StalePendingReleaser::DEFERRED === $outcome ) {
				++$deferred;
			} elseif ( StalePendingReleaser::CANCELLED === $outcome ) {
				++$cancelled;
			}
		}

		Logger::info(
			'BookingCleanupJob: released stuck pending bookings.',
			[
				'examined'  => count( $rows ),
				'settled'   => $settled,
				'deferred'  => $deferred,
				'cancelled' => $cancelled,
			]
		);
	}
}
