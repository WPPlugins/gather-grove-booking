<?php
/**
 * DateOverrides — date-specific hours (appointments-parity spec §4.2):
 * "Closed on the 24th", "Open 10–2 on Saturday the 14th".
 *
 * A date with an entry REPLACES that weekday's weekly hours: either closed
 * all day, or its own list of windows (several windows = several rows with
 * the same date in the editor). Dates are studio dates (wp_timezone()).
 *
 * Stored as JSON in `gg_service_date_overrides`:
 *   { "2026-12-24": { "closed": true, "windows": [] },
 *     "2026-11-14": { "closed": false, "windows": [ ["10:00","14:00"] ] } }
 *
 * Meta rather than a table: a service has a handful of these, they are read
 * with the service, and the shape extends to per-provider dates (A3) by key.
 *
 * @package GatherGrove\Booking\Services\Slots
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services\Slots;

defined( 'ABSPATH' ) || exit;

final class DateOverrides {

	public const META = 'gg_service_date_overrides';

	/** Dates further back than this are dropped on save. */
	private const KEEP_PAST_DAYS = 7;

	/**
	 * @return array<string, array{closed:bool, windows:list<array{0:string, 1:string}>}> Keyed by Y-m-d, sorted.
	 */
	public static function for_service( int $service_id ): array {
		$raw = json_decode( (string) get_post_meta( $service_id, self::META, true ), true );
		return self::normalise( is_array( $raw ) ? $raw : [] );
	}

	/**
	 * Cleans a stored or posted map. Bad dates and times are dropped, windows
	 * are sorted, and a date with neither "closed" nor a window disappears.
	 *
	 * @param array<mixed> $raw
	 *
	 * @return array<string, array{closed:bool, windows:list<array{0:string, 1:string}>}>
	 */
	public static function normalise( array $raw ): array {
		$out = [];
		foreach ( $raw as $date => $entry ) {
			$date = (string) $date;
			if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) || ! is_array( $entry ) ) {
				continue;
			}
			$closed  = ! empty( $entry['closed'] );
			$windows = [];
			foreach ( (array) ( $entry['windows'] ?? [] ) as $w ) {
				if ( ! is_array( $w ) || ! isset( $w[0], $w[1] ) ) {
					continue;
				}
				$start = self::time( (string) $w[0] );
				$end   = self::time( (string) $w[1] );
				if ( '' !== $start && '' !== $end && $start < $end ) {
					$windows[] = [ $start, $end ];
				}
			}
			sort( $windows );
			if ( $closed ) {
				$windows = [];
			}
			if ( $closed || [] !== $windows ) {
				$out[ $date ] = [ 'closed' => $closed, 'windows' => $windows ];
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Builds the stored map from the editor's flat rows
	 * (`[ {date, closed, start, end}, … ]`), dropping dates long past.
	 *
	 * @param array<mixed> $rows
	 *
	 * @return array<string, array{closed:bool, windows:list<array{0:string, 1:string}>}>
	 */
	public static function from_rows( array $rows, string $today ): array {
		$map    = [];
		$cutoff = gmdate( 'Y-m-d', (int) strtotime( $today . ' -' . self::KEEP_PAST_DAYS . ' days UTC' ) );
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$date = (string) ( $row['date'] ?? '' );
			if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) || $date < $cutoff ) {
				continue;
			}
			$map[ $date ] = $map[ $date ] ?? [ 'closed' => false, 'windows' => [] ];
			if ( ! empty( $row['closed'] ) ) {
				$map[ $date ]['closed'] = true;
			} else {
				$map[ $date ]['windows'][] = [ (string) ( $row['start'] ?? '' ), (string) ( $row['end'] ?? '' ) ];
			}
		}
		return self::normalise( $map );
	}

	/**
	 * Availability-row-shaped objects for one override date, so the slot
	 * generator and the booking-time validator treat it like any weekly row.
	 *
	 * @param array{closed:bool, windows:list<array{0:string, 1:string}>} $entry
	 *
	 * @return list<object>
	 */
	public static function rows_for( int $service_id, string $date, array $entry, string $timezone ): array {
		if ( $entry['closed'] ) {
			return [];
		}
		$duration = max( 5, (int) get_post_meta( $service_id, 'gg_service_duration_min', true ) ?: 30 );
		$interval = max( 5, (int) get_post_meta( $service_id, 'gg_service_interval_min', true ) ?: $duration );
		$capacity = max( 1, (int) get_post_meta( $service_id, 'gg_service_capacity', true ) ?: 1 );
		$weekday  = (int) gmdate( 'w', (int) strtotime( $date . ' UTC' ) );

		$rows = [];
		foreach ( $entry['windows'] as $w ) {
			$rows[] = (object) [
				'id'                => 0,
				'service_id'        => $service_id,
				'day_of_week'       => $weekday,
				'start_time'        => $w[0] . ':00',
				'end_time'          => $w[1] . ':00',
				'slot_duration_min' => $duration,
				'slot_interval_min' => $interval,
				'capacity'          => $capacity,
				'valid_from'        => $date,
				'valid_until'       => $date,
				'timezone'          => $timezone,
			];
		}
		return $rows;
	}

	private static function time( string $value ): string {
		return 1 === preg_match( '/^([01]\d|2[0-3]):[0-5]\d/', $value ) ? substr( $value, 0, 5 ) : '';
	}
}
