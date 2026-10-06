<?php
/**
 * Keeps the attendance roster and the booking lifecycle in agreement.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

use GatherGrove\Booking\Models\Booking;
use GatherGrove\Booking\Models\DbTables;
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
	 * A late cancel marked by staff can move money (rule 187): `$money` is
	 * the staff prompt's answer — `money` ('terms' default | 'none' | 'full')
	 * and `refund_to` ('credit' | 'card' | absent = the terms' method).
	 * LateCancelMoney::staff_opts() turns anything a user without
	 * `gg_manage_bookings` sends into "per refund terms".
	 *
	 * @param int                  $booking_id  Booking whose attendance was just marked.
	 * @param string               $status      The attendance status now recorded.
	 * @param int                  $actor_id    WP user ID of the staff member, or 0.
	 * @param array<string, mixed> $money       {money?:string, refund_to?:string} — late cancels only.
	 *
	 * @return bool  True when the booking is in agreement with the roster.
	 */
	public static function sync_booking_lifecycle( int $booking_id, string $status, int $actor_id = 0, array $money = [] ): bool {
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
				$actor_id,
				true,
				LateCancelMoney::staff_opts(
					(string) ( $money['money'] ?? LateCancelMoney::TERMS ),
					isset( $money['refund_to'] ) ? (string) $money['refund_to'] : null
				)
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

	/**
	 * Mark Complete's roster write: every confirmed booking on the session with
	 * no attendance mark yet becomes `attended`.
	 *
	 * 🚨 "No mark yet" means no attendance row, or a row still on the column
	 * default `registered`. A row a human already marked — no_show, excused,
	 * attended — is left exactly as it is. Before this the button stamped
	 * every confirmed booking `attended`, so a no-show marked on the roster
	 * in class turned into an attendance the moment the session was closed
	 * (#253), and the no-show follow-up and reports never saw it.
	 *
	 * Late cancels need no guard here: marking one retires the booking out
	 * of `confirmed` (sync_booking_lifecycle above), so it is never selected.
	 *
	 * @param int $session_id Session being completed.
	 * @return int Bookings marked attended by this call.
	 */
	public static function mark_unmarked_attended( int $session_id ): int {
		global $wpdb;

		if ( $session_id <= 0 ) {
			return 0;
		}

		$attendance_t = DbTables::attendance();

		$confirmed = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT b.id, b.client_id, a.id AS attendance_id, a.status AS attendance_status
				 FROM %i b
				 LEFT JOIN %i a ON a.booking_id = b.id
				 WHERE b.session_id = %d AND b.status = %s',
				DbTables::bookings(),
				$attendance_t,
				$session_id,
				'confirmed'
			)
		);

		$now    = current_time( 'mysql', true );
		$marked = 0;

		foreach ( (array) $confirmed as $booking ) {
			$existing = absint( $booking->attendance_id ?? 0 );
			$status   = (string) ( $booking->attendance_status ?? '' );

			if ( $existing > 0 && '' !== $status && 'registered' !== $status ) {
				continue;
			}

			if ( $existing > 0 ) {
				$wpdb->update(
					$attendance_t,
					[
						'status'        => 'attended',
						'checked_in_at' => $now,
					],
					[ 'id' => $existing ],
					[ '%s', '%s' ],
					[ '%d' ]
				);
			} else {
				$wpdb->insert(
					$attendance_t,
					[
						'session_id'    => $session_id,
						'booking_id'    => absint( $booking->id ),
						'client_id'     => $booking->client_id ? absint( $booking->client_id ) : null,
						'status'        => 'attended',
						'checked_in_at' => $now,
					],
					[ '%d', '%d', '%d', '%s', '%s' ]
				);
			}

			++$marked;
		}

		return $marked;
	}
}
