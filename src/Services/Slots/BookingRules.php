<?php
/**
 * BookingRules — a service's "when can people book" settings
 * (appointments-parity spec §4.2): minimum notice and the booking window.
 *
 * Stored per service:
 *   gg_service_min_notice_min   int minutes; 0 / absent = no minimum
 *   gg_service_min_notice_unit  'minutes' | 'hours' | 'days' (display only)
 *   gg_service_window_mode      '' (no limit) | 'rolling' | 'open_days' | 'fixed'
 *   gg_service_window_days      int, for rolling / open_days
 *   gg_service_window_from      Y-m-d, for fixed (studio dates)
 *   gg_service_window_until     Y-m-d, for fixed
 *
 * Absent meta means no rule, so a service that predates these settings keeps
 * booking exactly as it did. New services start from DEFAULT_* (the edit
 * screen pre-fills them) — Beautiful by Default.
 *
 * Window modes, in studio dates (wp_timezone()):
 *   rolling    today through today + N days
 *   open_days  the next N dates that have opening hours, counting today when
 *              it has them (GHL's "count available days only")
 *   fixed      from..until, inclusive
 *
 * @package GatherGrove\Booking\Services\Slots
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services\Slots;

use GatherGrove\Booking\Services\AvailabilityService;

defined( 'ABSPATH' ) || exit;

final class BookingRules {

	public const DEFAULT_NOTICE_MIN  = 240;
	public const DEFAULT_NOTICE_UNIT = 'hours';
	public const DEFAULT_WINDOW_MODE = 'rolling';
	public const DEFAULT_WINDOW_DAYS = 30;

	public const WINDOW_MODES = [ '', 'rolling', 'open_days', 'fixed' ];
	public const NOTICE_UNITS = [ 'minutes' => 1, 'hours' => 60, 'days' => 1440 ];

	/** How far an open_days count may look ahead before giving up. */
	private const MAX_LOOKAHEAD_DAYS = 731;

	/** Minimum notice in minutes (0 = none). */
	public static function notice_minutes( int $service_id ): int {
		return max( 0, (int) get_post_meta( $service_id, 'gg_service_min_notice_min', true ) );
	}

	/**
	 * @return array{mode:string, days:int, from:string, until:string}
	 */
	public static function window( int $service_id ): array {
		$mode = (string) get_post_meta( $service_id, 'gg_service_window_mode', true );
		return [
			'mode'  => in_array( $mode, self::WINDOW_MODES, true ) ? $mode : '',
			'days'  => max( 0, (int) get_post_meta( $service_id, 'gg_service_window_days', true ) ),
			'from'  => self::date_or_empty( (string) get_post_meta( $service_id, 'gg_service_window_from', true ) ),
			'until' => self::date_or_empty( (string) get_post_meta( $service_id, 'gg_service_window_until', true ) ),
		];
	}

	/**
	 * The first and last bookable studio dates ('Y-m-d'), or null for an open
	 * end. Pure given the rows, so the widget and the stage agree.
	 *
	 * @param array{mode:string, days:int, from:string, until:string} $window
	 * @param array<int, object>                                     $rows Availability rows (open_days only).
	 *
	 * @return array{first:?string, last:?string}
	 */
	public static function bounds( array $window, string $today, array $rows = [], array $overrides = [] ): array {
		switch ( $window['mode'] ) {
			case 'rolling':
				return [
					'first' => null,
					'last'  => gmdate( 'Y-m-d', (int) strtotime( $today . ' +' . max( 0, $window['days'] ) . ' days UTC' ) ),
				];

			case 'open_days':
				$wanted = max( 1, $window['days'] );
				$found  = 0;
				$last   = $today;
				for ( $i = 0; $i < self::MAX_LOOKAHEAD_DAYS; $i++ ) {
					$date = gmdate( 'Y-m-d', (int) strtotime( $today . ' +' . $i . ' days UTC' ) );
					if ( self::offers_date( $rows, $date, $overrides ) ) {
						$last = $date;
						if ( ++$found >= $wanted ) {
							break;
						}
					}
				}
				return [ 'first' => null, 'last' => $last ];

			case 'fixed':
				return [
					'first' => '' !== $window['from'] ? $window['from'] : null,
					'last'  => '' !== $window['until'] ? $window['until'] : null,
				];
		}

		return [ 'first' => null, 'last' => null ];
	}

	/** The bounds for a service, from today in the studio's timezone. */
	public static function service_bounds( int $service_id, ?string $today = null ): array {
		$window = self::window( $service_id );
		if ( '' === $window['mode'] ) {
			return [ 'first' => null, 'last' => null ];
		}

		$today = $today ?? wp_date( 'Y-m-d' );
		$open_days = 'open_days' === $window['mode'];
		$rows      = $open_days ? AvailabilityService::get_availability_rows( $service_id ) : [];
		$overrides = $open_days ? DateOverrides::for_service( $service_id ) : [];

		return self::bounds( $window, (string) $today, $rows, $overrides );
	}

	/**
	 * Whether a studio date has opening hours: its date-specific hours when it
	 * has some (DateOverrides), else the weekly rows (day of week + valid
	 * from/until). No rows and no overrides = open every day.
	 *
	 * @param array<int, object>                                     $rows
	 * @param array<string, array{closed:bool, windows:list<mixed>}> $overrides
	 */
	public static function offers_date( array $rows, string $date, array $overrides = [] ): bool {
		if ( isset( $overrides[ $date ] ) ) {
			return ! $overrides[ $date ]['closed'] && [] !== $overrides[ $date ]['windows'];
		}
		if ( empty( $rows ) ) {
			return [] === $overrides;
		}
		$weekday = (int) gmdate( 'w', (int) strtotime( $date . ' UTC' ) );
		foreach ( $rows as $row ) {
			if ( (int) ( $row->day_of_week ?? -1 ) !== $weekday ) {
				continue;
			}
			$from  = (string) ( $row->valid_from ?? '' );
			$until = (string) ( $row->valid_until ?? '' );
			if ( '' !== $from && '0000-00-00' !== $from && $date < $from ) {
				continue;
			}
			if ( '' !== $until && '0000-00-00' !== $until && $date > $until ) {
				continue;
			}
			return true;
		}
		return false;
	}

	private static function date_or_empty( string $value ): string {
		return 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ? $value : '';
	}
}
