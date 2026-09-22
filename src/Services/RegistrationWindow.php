<?php
/**
 * Resolves when registration/enrollment closes for a class, across the
 * global-default → per-class-override cascade.
 *
 * Two dimensions compose here (see the class metabox + Bookings settings):
 *
 *   - "Open Enrollment" (per class) decides the ANCHOR the relative cutoff is
 *     measured against — it does NOT bypass the close:
 *       cohort  (open enrollment OFF) → anchor = the course start
 *       rolling (open enrollment ON) + all drop-in classes → anchor = each session
 *   - "Registration close" decides HOW FAR before that anchor registration ends:
 *       inherit  → the studio-wide default relative offset (Bookings settings)
 *       relative → a per-class offset (N minutes/hours/days before the anchor)
 *       absolute → a fixed date/time that stops registration for the whole class
 *
 * All comparisons are in UTC. Sessions store UTC datetimes; the absolute close
 * datetime is entered in the site timezone and converted here. A resolved
 * offset of 0 (and no absolute) means "open right up to the anchor" — the
 * pre-feature behaviour.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Utilities\DateTimeHelper;

final class RegistrationWindow {

	private const UNIT_MINUTES = [ 'minutes' => 1, 'hours' => 60, 'days' => 1440 ];

	/**
	 * Resolves the effective close config for a class (per-class override wins
	 * over the global default).
	 *
	 * @return array{type:string, offset_min:int, absolute_utc:?int}
	 *   type = 'relative' | 'absolute'
	 */
	public static function resolve( int $class_id ): array {
		$mode = (string) get_post_meta( $class_id, 'gg_class_registration_close_mode', true );
		$mode = in_array( $mode, [ 'relative', 'absolute' ], true ) ? $mode : 'inherit';

		if ( 'absolute' === $mode ) {
			return [
				'type'         => 'absolute',
				'offset_min'   => 0,
				'absolute_utc' => self::absolute_close_utc( $class_id ),
			];
		}

		if ( 'relative' === $mode ) {
			$value = (int) get_post_meta( $class_id, 'gg_class_registration_close_value', true );
			$unit  = (string) get_post_meta( $class_id, 'gg_class_registration_close_unit', true );
		} else {
			// inherit → studio-wide default from the Bookings settings tab.
			$value = (int) SettingsManager::get( 'booking.registration_close_value', 0 );
			$unit  = (string) SettingsManager::get( 'booking.registration_close_unit', 'hours' );
		}

		return [
			'type'         => 'relative',
			'offset_min'   => max( 0, $value ) * ( self::UNIT_MINUTES[ $unit ] ?? 60 ),
			'absolute_utc' => null,
		];
	}

	/**
	 * The UTC timestamp at which registration closes for a given anchor, or null
	 * when there is no close (relative offset 0 with no absolute) — meaning
	 * registration stays open right up to the anchor itself.
	 *
	 * @param int         $class_id
	 * @param string|null $anchor_start_utc UTC 'Y-m-d H:i:s' — the session start
	 *                                       (drop-in / rolling) or course start
	 *                                       (cohort). Ignored for absolute mode.
	 */
	public static function closes_at( int $class_id, ?string $anchor_start_utc ): ?int {
		$cfg = self::resolve( $class_id );

		if ( 'absolute' === $cfg['type'] ) {
			return $cfg['absolute_utc'];
		}

		if ( $cfg['offset_min'] <= 0 ) {
			return null;
		}

		$anchor_ts = self::to_ts( $anchor_start_utc );
		if ( null === $anchor_ts ) {
			return null;
		}

		return $anchor_ts - ( $cfg['offset_min'] * 60 );
	}

	/**
	 * True when registration is still open at $at (default: now).
	 *
	 * With no configured close, registration is open until the anchor itself
	 * (its start). Absolute closes ignore the anchor entirely.
	 *
	 * @param int         $class_id
	 * @param string|null $anchor_start_utc UTC 'Y-m-d H:i:s' (see closes_at()).
	 * @param int|null    $at               Unix ts to evaluate at; defaults to now.
	 */
	public static function is_open( int $class_id, ?string $anchor_start_utc, ?int $at = null ): bool {
		$now       = $at ?? time();
		$closes_at = self::closes_at( $class_id, $anchor_start_utc );

		if ( null !== $closes_at ) {
			return $now < $closes_at;
		}

		// No explicit close: open until the anchor's own start time. When there
		// is no anchor either (e.g. absolute mode with an unparseable date), treat
		// as open — callers apply their own "future session exists" gate.
		$anchor_ts = self::to_ts( $anchor_start_utc );
		return null === $anchor_ts ? true : $now < $anchor_ts;
	}

	/**
	 * Parses the per-class absolute close datetime (entered in the site
	 * timezone) into a UTC timestamp, or null when unset/invalid.
	 */
	private static function absolute_close_utc( int $class_id ): ?int {
		$raw = trim( (string) get_post_meta( $class_id, 'gg_class_registration_close_datetime', true ) );
		if ( '' === $raw ) {
			return null;
		}

		// Accept 'Y-m-d\TH:i' (datetime-local input) or 'Y-m-d H:i(:s)'.
		$raw = str_replace( 'T', ' ', $raw );
		try {
			$tz = new \DateTimeZone( DateTimeHelper::get_site_timezone() );
			$dt = new \DateTimeImmutable( $raw, $tz );
			return $dt->getTimestamp();
		} catch ( \Exception $e ) {
			return null;
		}
	}

	private static function to_ts( ?string $utc_datetime ): ?int {
		if ( null === $utc_datetime || '' === $utc_datetime ) {
			return null;
		}
		try {
			$dt = new \DateTimeImmutable( $utc_datetime, new \DateTimeZone( 'UTC' ) );
			return $dt->getTimestamp();
		} catch ( \Exception $e ) {
			return null;
		}
	}
}
