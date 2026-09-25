<?php
/**
 * Releases alt-payment seats still unpaid close to class time
 * (docs/alt-payment-methods-spec.md §6).
 *
 * Off by default. When the studio sets "Release seats still unpaid N hours
 * before the class", this hourly job cancels bookings that:
 *   - were booked to be paid by Venmo / Zelle / Other (`pay_via` one of
 *     AltPayments::REMOTE_METHODS — never `in_person`),
 *   - are still owed (`payment_method = 'at_door'`, `payment_status = 'unpaid'`),
 *   - hold a seat (confirmed / pending_approval),
 *   - whose session starts within the next N hours (and hasn't started),
 *   - and that were booked BEFORE the release point (start − N hours).
 *
 * That last condition is the promise the setting makes: "pay by N hours
 * before class or lose the seat". Someone who books 10 hours before a class
 * with a 24-hour release never had a deadline to miss — without it (1.190.0)
 * the next hourly run cancelled their seat minutes after they booked.
 * Bookings made inside the window are never auto-released.
 *
 * It goes through BookingService::cancel_booking(), so the seat, the waitlist
 * promotion and the client's cancellation email behave exactly as a normal
 * cancel. Plain pay-at-the-door bookings (`pay_via` NULL) and Pay in person
 * (`pay_via = 'in_person'`) — "I'll pay when I arrive" — are never released: paying at the door IS the arrangement. Stripe
 * `pending` rows are never touched — that is BookingCleanupJob's job.
 *
 * @package GatherGrove\Booking\Cron
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Cron;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\AltPayments;
use GatherGrove\Booking\Services\BookingService;
use GatherGrove\Booking\Services\PayAtDoor;
use GatherGrove\Booking\Utilities\Logger;

final class AltPaymentReleaseJob {

	public const HOOK = 'gather_grove_release_unpaid_alt_payments';

	private const BATCH_SIZE = 100;

	/**
	 * Cancels the due unpaid alt-payment bookings. Returns how many.
	 */
	public function run(): int {
		$hours = AltPayments::release_hours();
		if ( $hours <= 0 ) {
			return 0;
		}

		$ids = self::due_booking_ids( $hours );
		if ( [] === $ids ) {
			return 0;
		}

		$service   = new BookingService();
		$cancelled = 0;
		foreach ( $ids as $booking_id ) {
			if ( $service->cancel_booking(
				$booking_id,
				__( 'Payment was not received before the class. The spot has been released.', 'gather-grove-booking' )
			) ) {
				++$cancelled;
			}
		}

		Logger::info(
			'AltPaymentReleaseJob: released unpaid alt-payment seats.',
			[
				'examined'  => count( $ids ),
				'cancelled' => $cancelled,
				'hours'     => $hours,
			]
		);

		return $cancelled;
	}

	/**
	 * Owed alt-payment bookings whose session starts within $hours and that
	 * were made before the release point. Both datetimes are UTC columns, so
	 * the comparison is pure column arithmetic — no timezone enters it.
	 *
	 * @return int[]
	 */
	public static function due_booking_ids( int $hours ): array {
		global $wpdb;

		$now    = gmdate( 'Y-m-d H:i:s' );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() + $hours * HOUR_IN_SECONDS );

		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT b.id
				 FROM %i b
				 JOIN %i s ON s.id = b.session_id
				 WHERE b.payment_method = %s
				   AND b.payment_status = %s
				   AND b.pay_via IN ( %s, %s, %s )
				   AND b.status IN ( 'confirmed', 'pending_approval' )
				   AND s.start_datetime > %s
				   AND s.start_datetime <= %s
				   AND b.created_at <= DATE_SUB( s.start_datetime, INTERVAL %d HOUR )
				 ORDER BY s.start_datetime ASC
				 LIMIT %d",
				DbTables::bookings(),
				DbTables::sessions(),
				PayAtDoor::METHOD,
				PayAtDoor::STATUS,
				AltPayments::VENMO,
				AltPayments::ZELLE,
				AltPayments::OTHER,
				$now,
				$cutoff,
				$hours,
				self::BATCH_SIZE
			)
		);

		return array_values( array_filter( array_map( 'absint', (array) $ids ) ) );
	}
}
