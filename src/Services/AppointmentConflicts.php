<?php
/**
 * AppointmentConflicts — keeps an appointment slot off the calendar when the
 * provider or the room is already taken (#256).
 *
 * Before this, a slot was checked only against sessions of the SAME service
 * at the SAME start time, so a provider teaching a class — or booked on a
 * second service — still showed as free, the Buffer Time fields were stored
 * and never read, and the Room field's "blocked from overlapping" promise was
 * not kept by anything.
 *
 * A slot is busy when a `scheduled` session overlaps the slot widened by the
 * service's buffers, `[start - before, end + after)`, and that session:
 *
 *   - is taught by the provider: the lead of record (`instructor_id`) unless a
 *     substitute is covering it (rule 51 — a subbed-out lead is free), the
 *     active substitute (`sub_instructor_id`), or a co-instructor
 *     (`gg_session_instructors`, team teaching); or
 *   - is in the service's room, when the service has one (rule 122: room 0
 *     never conflicts).
 *
 * Two exceptions keep the calendar from blocking itself:
 *
 *   - The session this slot would join (same service, same start) is never a
 *     conflict — a multi-seat service fills that one row seat by seat, and
 *     AvailabilityService::filter_against_sessions() handles its capacity.
 *   - An appointment session with no seats taken blocks nothing. Appointment
 *     rows are created on the first booking and stay behind, `scheduled`, when
 *     that booking is cancelled; an empty one is not a busy provider.
 *
 * Class sessions block whether or not anyone booked: the provider is teaching.
 *
 * Buffers are the service's own (`gg_service_buffer_before_min` /
 * `_after_min`), applied around the slot being offered. Back-to-back with no
 * buffer is allowed — the overlap test is half-open, as in
 * InstructorConflictChecker and RoomConflictChecker.
 *
 * One query per listing (the whole range, widened by the buffers) and one per
 * booking attempt; the per-slot test is pure PHP.
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

use GatherGrove\Booking\Models\DbTables;

defined( 'ABSPATH' ) || exit;

final class AppointmentConflicts {

	/**
	 * The service's provider, room and buffers.
	 *
	 * @return array{instructor_id:int, room_id:int, before:int, after:int}
	 */
	public static function service_resources( int $service_id ): array {
		return [
			'instructor_id' => max( 0, (int) get_post_meta( $service_id, 'gg_service_instructor_id', true ) ),
			'room_id'       => max( 0, (int) get_post_meta( $service_id, 'gg_service_room_id', true ) ),
			'before'        => max( 0, (int) get_post_meta( $service_id, 'gg_service_buffer_before_min', true ) ),
			'after'         => max( 0, (int) get_post_meta( $service_id, 'gg_service_buffer_after_min', true ) ),
		];
	}

	/**
	 * Sessions that could block a slot of this service between two UTC times.
	 * The caller passes the range already widened by the buffers.
	 *
	 * Each row: id, service_id, start_datetime, end_datetime, reason
	 * ('provider' or 'room').
	 *
	 * @param array{instructor_id:int, room_id:int} $resources From service_resources().
	 *
	 * @return array<int, object>
	 */
	public static function busy_sessions( array $resources, string $from_utc, string $to_utc ): array {
		$instructor_id = (int) ( $resources['instructor_id'] ?? 0 );
		$room_id       = (int) ( $resources['room_id'] ?? 0 );

		if ( ( $instructor_id <= 0 && $room_id <= 0 ) || '' === $from_utc || '' === $to_utc ) {
			return [];
		}

		global $wpdb;

		// Class sessions carry service_id NULL (appointment rows carry the
		// service), hence the COALESCE: an empty CLASS still blocks.
		// A 0 id matches nothing: sessions store 0 for "none", and the
		// `%d > 0` guards stop 0 = 0 from matching every unassigned row.
		// One literal statement with bound flags (wp.org Round 12).
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT s.id, s.service_id, s.start_datetime, s.end_datetime,
					CASE
						WHEN %d > 0 AND (
							( s.is_substitute = 0 AND s.instructor_id = %d )
							OR ( s.is_substitute = 1 AND s.sub_instructor_id = %d )
							OR EXISTS ( SELECT 1 FROM %i si WHERE si.session_id = s.id AND si.instructor_id = %d )
						) THEN 'provider'
						ELSE 'room'
					END AS reason
				 FROM %i s
				 WHERE s.status = 'scheduled'
				   AND s.start_datetime < %s
				   AND s.end_datetime   > %s
				   AND ( COALESCE( s.service_id, 0 ) = 0 OR s.seats_taken > 0 )
				   AND (
				         ( %d > 0 AND (
				             ( s.is_substitute = 0 AND s.instructor_id = %d )
				             OR ( s.is_substitute = 1 AND s.sub_instructor_id = %d )
				             OR EXISTS ( SELECT 1 FROM %i si2 WHERE si2.session_id = s.id AND si2.instructor_id = %d )
				         ) )
				      OR ( %d > 0 AND s.room_id = %d )
				       )
				 ORDER BY s.start_datetime ASC",
				$instructor_id,
				$instructor_id,
				$instructor_id,
				DbTables::session_instructors(),
				$instructor_id,
				DbTables::sessions(),
				$to_utc,
				$from_utc,
				$instructor_id,
				$instructor_id,
				$instructor_id,
				DbTables::session_instructors(),
				$instructor_id,
				$room_id,
				$room_id
			)
		);

		return is_array( $rows ) ? $rows : [];
	}

	/**
	 * The first busy session that blocks a slot, or null when the slot is free.
	 * Pure: no database, so the rules above are unit-testable.
	 *
	 * @param array<int, object> $busy       From busy_sessions().
	 * @param int                $service_id The slot's service (its own row at the same start never blocks).
	 * @param int                $before     Buffer before, minutes.
	 * @param int                $after      Buffer after, minutes.
	 */
	public static function blocking_session(
		array $busy,
		int $service_id,
		string $slot_start_utc,
		string $slot_end_utc,
		int $before,
		int $after
	): ?object {
		$start = strtotime( $slot_start_utc . ' UTC' );
		$end   = strtotime( $slot_end_utc . ' UTC' );
		if ( false === $start || false === $end ) {
			return null;
		}

		$from = $start - ( max( 0, $before ) * 60 );
		$to   = $end + ( max( 0, $after ) * 60 );

		foreach ( $busy as $row ) {
			if ( (int) $row->service_id === $service_id && (string) $row->start_datetime === $slot_start_utc ) {
				continue;
			}

			$b_start = strtotime( (string) $row->start_datetime . ' UTC' );
			$b_end   = strtotime( (string) $row->end_datetime . ' UTC' );
			if ( false === $b_start || false === $b_end ) {
				continue;
			}

			if ( $b_start < $to && $b_end > $from ) {
				return $row;
			}
		}

		return null;
	}

	/**
	 * Drops every slot the provider or room can't take. Slots keep their shape.
	 *
	 * @param array<int, array<string, mixed>> $slots Sorted by start_utc, as generate_slots() returns them.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function filter_slots( array $slots, int $service_id ): array {
		if ( empty( $slots ) || $service_id <= 0 ) {
			return $slots;
		}

		$res = self::service_resources( $service_id );
		if ( $res['instructor_id'] <= 0 && $res['room_id'] <= 0 ) {
			return $slots;
		}

		$first = strtotime( (string) $slots[0]['start_utc'] . ' UTC' );
		$last  = 0;
		foreach ( $slots as $slot ) {
			$last = max( $last, (int) strtotime( (string) $slot['end_utc'] . ' UTC' ) );
		}
		if ( false === $first || $last <= 0 ) {
			return $slots;
		}

		$busy = self::busy_sessions(
			$res,
			gmdate( 'Y-m-d H:i:s', $first - ( $res['before'] * 60 ) ),
			gmdate( 'Y-m-d H:i:s', $last + ( $res['after'] * 60 ) )
		);
		if ( empty( $busy ) ) {
			return $slots;
		}

		return array_values( array_filter(
			$slots,
			static fn( array $slot ): bool => null === self::blocking_session(
				$busy,
				$service_id,
				(string) $slot['start_utc'],
				(string) $slot['end_utc'],
				$res['before'],
				$res['after']
			)
		) );
	}

	/**
	 * Server-side check for one slot at booking time. Returns an error message
	 * the client can read, or '' when the slot is free.
	 */
	public static function conflict_message( int $service_id, string $slot_start_utc, string $slot_end_utc ): string {
		$res = self::service_resources( $service_id );
		if ( $res['instructor_id'] <= 0 && $res['room_id'] <= 0 ) {
			return '';
		}

		$start = strtotime( $slot_start_utc . ' UTC' );
		$end   = strtotime( $slot_end_utc . ' UTC' );
		if ( false === $start || false === $end ) {
			return '';
		}

		$busy = self::busy_sessions(
			$res,
			gmdate( 'Y-m-d H:i:s', $start - ( $res['before'] * 60 ) ),
			gmdate( 'Y-m-d H:i:s', $end + ( $res['after'] * 60 ) )
		);

		$row = self::blocking_session( $busy, $service_id, $slot_start_utc, $slot_end_utc, $res['before'], $res['after'] );
		if ( null === $row ) {
			return '';
		}

		return 'room' === (string) ( $row->reason ?? '' )
			? __( 'That time is no longer available: the room is booked. Please choose another time.', 'gather-grove-booking' )
			: __( 'That time is no longer available: your provider is booked then. Please choose another time.', 'gather-grove-booking' );
	}
}
