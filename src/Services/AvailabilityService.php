<?php
/**
 * AvailabilityService — slot generation for service-bound appointments.
 *
 * Pure computation: given a service_id + a UTC date range, projects the
 * service's gg_availability rows onto each matching day-of-week within
 * the range and emits a list of bookable slot tuples {start_utc, end_utc,
 * capacity}.
 *
 * Does NOT touch gg_sessions on read — slots are computed on-demand.
 * filter_against_sessions() then removes full slots of this service and,
 * through AppointmentConflicts, any slot the provider or room can't take
 * (their classes, their other services, the service's buffers).
 *
 * See Appointments arc Stage 3.A.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\Logger;

defined( 'ABSPATH' ) || exit;

final class AvailabilityService {

	/**
	 * Returns the raw availability rows for a service, ordered by
	 * day_of_week + start_time. Returns [] when no rows exist.
	 *
	 * @return array<int, object>
	 */
	public static function get_availability_rows( int $service_id ): array {
		global $wpdb;

		if ( $service_id <= 0 ) {
			return [];
		}

		$table = DbTables::availability();

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SELECT * FROM %i WHERE service_id = %d ORDER BY day_of_week ASC, start_time ASC",
				$table,
				$service_id
			)
		);

		return is_array( $rows ) ? $rows : [];
	}

	/**
	 * Generates available slot tuples for a service across a UTC date range.
	 *
	 * Steps:
	 *   1. Load availability rows for the service.
	 *   2. For each row, walk each calendar date in the range that matches
	 *      `day_of_week` (0=Sun..6=Sat per ISO weekday → PHP `w` format).
	 *   3. On each matching date, generate slots inside the row's
	 *      [start_time, end_time) window using `slot_interval_min` as the
	 *      stride and `slot_duration_min` as each slot's length.
	 *   4. Convert each slot's local datetime to UTC using the row's
	 *      `timezone`.
	 *   5. Honour `valid_from` / `valid_until` if set (date-level inclusive).
	 *
	 * Returns an array of associative arrays:
	 *   [
	 *     'start_utc'   => 'Y-m-d H:i:s',
	 *     'end_utc'     => 'Y-m-d H:i:s',
	 *     'capacity'    => int,
	 *     'service_id'  => int,
	 *     'source_row'  => int,   // gg_availability.id
	 *   ]
	 *
	 * The output is NOT deduplicated against existing bookings — callers
	 * compose this list with a query against gg_sessions to remove slots
	 * that are already taken / cancelled / blocked.
	 *
	 * @param int    $service_id    Required.
	 * @param string $range_start_utc 'Y-m-d' or 'Y-m-d H:i:s' (UTC).
	 * @param string $range_end_utc   'Y-m-d' or 'Y-m-d H:i:s' (UTC).
	 *
	 * @return array<int, array{start_utc:string,end_utc:string,capacity:int,service_id:int,source_row:int}>
	 */
	public static function generate_slots(
		int $service_id,
		string $range_start_utc,
		string $range_end_utc
	): array {
		if ( $service_id <= 0 ) {
			return [];
		}

		$rows = self::get_availability_rows( $service_id );
		if ( empty( $rows ) ) {
			return [];
		}

		try {
			$range_start = new \DateTimeImmutable( $range_start_utc, new \DateTimeZone( 'UTC' ) );
			$range_end   = new \DateTimeImmutable( $range_end_utc, new \DateTimeZone( 'UTC' ) );
		} catch ( \Throwable $e ) {
			Logger::error( 'AvailabilityService::generate_slots — bad date input', [
				'start' => $range_start_utc,
				'end'   => $range_end_utc,
				'error' => $e->getMessage(),
			] );
			return [];
		}

		if ( $range_end <= $range_start ) {
			return [];
		}

		$slots = [];

		foreach ( $rows as $row ) {
			$slots = array_merge(
				$slots,
				self::expand_row_to_slots( $row, $range_start, $range_end, $service_id )
			);
		}

		// Sort by start time so callers don't have to.
		usort( $slots, static function ( array $a, array $b ): int {
			return strcmp( $a['start_utc'], $b['start_utc'] );
		} );

		return $slots;
	}

	/**
	 * Removes slots that collide with existing service-bound gg_sessions
	 * rows (status='scheduled' only — cancelled/completed sessions don't
	 * block). Returns a new array with the same tuple shape.
	 *
	 * For multi-capacity services (e.g., kayak tour with 4 seats), a slot
	 * is "available" until seats_taken reaches the slot's capacity. Slots
	 * with partial booking are returned with their remaining capacity in
	 * the `capacity` field so the UI can render "2 of 4 seats left".
	 *
	 * @param array<int, array{start_utc:string,end_utc:string,capacity:int,service_id:int,source_row:int}> $slots
	 *
	 * @return array<int, array{start_utc:string,end_utc:string,capacity:int,service_id:int,source_row:int,seats_taken:int,session_id:?int}>
	 */
	public static function filter_against_sessions( array $slots, int $service_id ): array {
		global $wpdb;

		if ( empty( $slots ) || $service_id <= 0 ) {
			return $slots;
		}

		$table = DbTables::sessions();

		$first_start = $slots[0]['start_utc'];
		$last_end    = $slots[ count( $slots ) - 1 ]['end_utc'];

		$sessions = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SELECT id, start_datetime, end_datetime, seats_taken, capacity, status
				FROM %i
				WHERE service_id = %d
				AND status = 'scheduled'
				AND start_datetime >= %s
				AND start_datetime < %s",
				$table,
				$service_id,
				$first_start,
				$last_end
			)
		);

		// Build a lookup keyed by start_datetime for O(1) match per slot.
		$by_start = [];
		foreach ( (array) $sessions as $sess ) {
			$by_start[ $sess->start_datetime ] = $sess;
		}

		$out = [];
		foreach ( $slots as $slot ) {
			$sess = $by_start[ $slot['start_utc'] ] ?? null;

			if ( null === $sess ) {
				// No existing session at this slot — full capacity available.
				$slot['seats_taken'] = 0;
				$slot['session_id']  = null;
				$out[] = $slot;
				continue;
			}

			$seats_taken = (int) $sess->seats_taken;
			$capacity    = (int) $sess->capacity;
			$remaining   = max( 0, $capacity - $seats_taken );

			if ( $remaining <= 0 ) {
				// Fully booked — drop the slot.
				continue;
			}

			$slot['capacity']    = $remaining;
			$slot['seats_taken'] = $seats_taken;
			$slot['session_id']  = (int) $sess->id;
			$out[] = $slot;
		}

		// Studio closures that close appointments, then the provider's other
		// sessions (classes, other services) and the room, widened by the
		// service's buffers (#256).
		$out = AppointmentClosures::filter_slots( $out, $service_id );
		return AppointmentConflicts::filter_slots( $out, $service_id );
	}

	// -------------------------------------------------------------------
	// Internals
	// -------------------------------------------------------------------

	/**
	 * Expands a single availability row into a list of slot tuples within
	 * the requested UTC range.
	 *
	 * @return array<int, array{start_utc:string,end_utc:string,capacity:int,service_id:int,source_row:int}>
	 */
	private static function expand_row_to_slots(
		object $row,
		\DateTimeImmutable $range_start_utc,
		\DateTimeImmutable $range_end_utc,
		int $service_id
	): array {
		$tz_string = (string) ( $row->timezone ?? 'UTC' );

		try {
			$tz = new \DateTimeZone( $tz_string );
		} catch ( \Throwable $e ) {
			Logger::warning( 'AvailabilityService — invalid row timezone, falling back to UTC', [
				'row_id'   => (int) $row->id,
				'tz'       => $tz_string,
			] );
			$tz = new \DateTimeZone( 'UTC' );
		}

		$slot_duration = (int) $row->slot_duration_min;
		$slot_interval = (int) $row->slot_interval_min;
		if ( $slot_duration <= 0 || $slot_interval <= 0 ) {
			return [];
		}

		$capacity   = max( 1, (int) $row->capacity );
		$day_of_week = (int) $row->day_of_week;
		$source_row = (int) $row->id;

		$valid_from  = ! empty( $row->valid_from )
			? new \DateTimeImmutable( $row->valid_from . ' 00:00:00', $tz )
			: null;
		$valid_until = ! empty( $row->valid_until )
			? new \DateTimeImmutable( $row->valid_until . ' 23:59:59', $tz )
			: null;

		$slots = [];

		// Walk each calendar date in the range in the row's timezone so DST
		// crossings produce the expected local slot times. Convert the UTC
		// range bounds into the row's local timezone for iteration.
		$cursor_local = $range_start_utc->setTimezone( $tz )->setTime( 0, 0, 0 );
		$end_local    = $range_end_utc->setTimezone( $tz );

		while ( $cursor_local <= $end_local ) {
			if ( (int) $cursor_local->format( 'w' ) === $day_of_week
				&& ( null === $valid_from || $cursor_local >= $valid_from )
				&& ( null === $valid_until || $cursor_local <= $valid_until )
			) {
				$slots = array_merge(
					$slots,
					self::generate_day_slots(
						$cursor_local,
						$row,
						$tz,
						$range_start_utc,
						$range_end_utc,
						$service_id,
						$source_row,
						$capacity,
						$slot_duration,
						$slot_interval
					)
				);
			}

			$cursor_local = $cursor_local->modify( '+1 day' );
		}

		return $slots;
	}

	/**
	 * Generates slot tuples for a single calendar date in the row's local
	 * timezone, respecting the row's start_time / end_time window.
	 *
	 * @return array<int, array{start_utc:string,end_utc:string,capacity:int,service_id:int,source_row:int}>
	 */
	private static function generate_day_slots(
		\DateTimeImmutable $day_local,
		object $row,
		\DateTimeZone $tz,
		\DateTimeImmutable $range_start_utc,
		\DateTimeImmutable $range_end_utc,
		int $service_id,
		int $source_row,
		int $capacity,
		int $slot_duration,
		int $slot_interval
	): array {
		// Compose absolute local datetimes for window boundaries.
		[ $start_h, $start_m ]   = self::split_time_string( (string) $row->start_time );
		[ $end_h,   $end_m   ]   = self::split_time_string( (string) $row->end_time );

		$window_start_local = $day_local->setTime( $start_h, $start_m, 0 );
		$window_end_local   = $day_local->setTime( $end_h,   $end_m,   0 );

		if ( $window_end_local <= $window_start_local ) {
			return [];
		}

		$slots  = [];
		$cursor = $window_start_local;

		while ( true ) {
			$slot_end_local = $cursor->modify( '+' . $slot_duration . ' minutes' );

			// Slot must fit entirely within the window.
			if ( $slot_end_local > $window_end_local ) {
				break;
			}

			$slot_start_utc = $cursor->setTimezone( new \DateTimeZone( 'UTC' ) );
			$slot_end_utc   = $slot_end_local->setTimezone( new \DateTimeZone( 'UTC' ) );

			// Trim slots that fall outside the caller's range.
			if ( $slot_start_utc >= $range_start_utc && $slot_start_utc < $range_end_utc ) {
				$slots[] = [
					'start_utc'  => $slot_start_utc->format( 'Y-m-d H:i:s' ),
					'end_utc'    => $slot_end_utc->format( 'Y-m-d H:i:s' ),
					'capacity'   => $capacity,
					'service_id' => $service_id,
					'source_row' => $source_row,
				];
			}

			$cursor = $cursor->modify( '+' . $slot_interval . ' minutes' );
		}

		return $slots;
	}

	/**
	 * Splits 'HH:MM:SS' or 'HH:MM' into [hour, minute] ints. Returns [0,0]
	 * on malformed input rather than throwing — generation continues with
	 * a degenerate window.
	 *
	 * @return array{0:int,1:int}
	 */
	private static function split_time_string( string $time ): array {
		$parts = explode( ':', $time );
		$h = isset( $parts[0] ) ? (int) $parts[0] : 0;
		$m = isset( $parts[1] ) ? (int) $parts[1] : 0;
		return [ max( 0, min( 23, $h ) ), max( 0, min( 59, $m ) ) ];
	}
}
