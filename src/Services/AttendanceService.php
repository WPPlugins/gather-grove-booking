<?php
/**
 * Keeps the attendance roster and the booking lifecycle in agreement.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

use GatherGrove\Booking\Models\Booking;
use GatherGrove\Booking\Utilities\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Rule 156 — the single place that decides what marking attendance does to the
 * booking underneath it.
 *
 * Historically each attendance surface (instructor roster REST, the admin
 * Attendance screen, the Bookings bulk action) hand-rolled its own upsert and
 * they did not agree: the bulk action synced `bookings.status`, the other two
 * did not. "Mark Late Cancel" therefore wrote a roster row and nothing else —
 * the booking stayed `confirmed` and kept holding its seat, so the roster said
 * one thing and the bookings table another.
 *
 * The upsert itself stays where it is; what every surface MUST route through is
 * this class, so the lifecycle consequence of an attendance mark is decided
 * once.
 */
final class AttendanceService {

	/**
	 * Attendance statuses that assert the client did NOT free their seat in
	 * time. Marking one retires the booking as a late cancel.
	 */
	private const RETIRING_STATUSES = [ 'late_cancel' ];

	/**
	 * Attendance statuses that assert the client is present / still expected.
	 * Marking one undoes a previous late cancel.
	 */
	private const PRESENT_STATUSES = [ 'attended', 'no_show', 'registered', 'excused' ];

	/**
	 * Applies the booking-lifecycle consequence of an attendance mark.
	 *
	 * Safe to call for every status on every surface — statuses with no
	 * lifecycle meaning are a no-op, and both branches are idempotent (the
	 * underlying service methods bail unless the booking is in the state that
	 * makes the transition meaningful).
	 *
	 * Deliberately does NOT set `bookings.status` to 'attended' / 'no_show'.
	 * Those are reporting states owned by other paths; widening this fix into
	 * them would change behaviour well beyond the seam it closes.
	 *
	 * @param int    $booking_id  Booking whose attendance was just marked.
	 * @param string $status      The attendance status now recorded.
	 * @param int    $actor_id    WP user ID of the staff member, or 0.
	 *
	 * @return bool  True when the booking is in agreement with the roster.
	 */
	public static function sync_booking_lifecycle( int $booking_id, string $status, int $actor_id = 0 ): bool {
		if ( $booking_id <= 0 ) {
			return false;
		}

		$service = new BookingService();

		if ( in_array( $status, self::RETIRING_STATUSES, true ) ) {
			$booking = Booking::find( $booking_id );

			// Only a live booking can be late-cancelled. Anything already
			// retired is left alone — re-marking must not double-release a seat.
			if ( null === $booking || 'confirmed' !== $booking->status ) {
				return true;
			}

			$ok = $service->late_cancel_booking(
				$booking_id,
				__( 'Marked as a late cancel from the attendance roster.', 'gather-grove-booking' ),
				$actor_id
			);

			if ( ! $ok ) {
				Logger::error( 'sync_booking_lifecycle: late cancel failed — roster and booking now disagree', [
					'booking_id' => $booking_id,
					'status'     => $status,
				] );
			}

			return $ok;
		}

		if ( in_array( $status, self::PRESENT_STATUSES, true ) ) {
			// No-op unless the booking is sitting in late_cancel.
			return $service->reinstate_booking( $booking_id, $actor_id );
		}

		return true;
	}
}
