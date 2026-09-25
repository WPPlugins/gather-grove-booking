<?php
/**
 * The one way a class or service duration becomes words on a page.
 *
 * Before this, every surface printed raw minutes its own way — "420 min" in the
 * calendar popover, "420 mins" on the class hero chip, "420 minutes" on the
 * appointment booker — so a full-day workshop read as a number to divide by 60.
 * Found on The Paeony's Sewing 101 (10am–5pm), 2026-09-25.
 *
 * Driven by the site-wide **Duration display** setting
 * (`general.duration_display`):
 *
 *   - `auto` (default) — "45 min", "1 hr", "1 hr 30 min", "7 hr"
 *   - `minutes`        — the legacy "420 min", for studios who prefer it
 *
 * An explicit per-widget choice (the Class: Duration dynamic tag's own Format
 * control) still wins over the site setting; see ClassDurationTag.
 *
 * @package GatherGrove\Booking\Utilities
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Utilities;

use GatherGrove\Booking\Admin\Settings\SettingsManager;

defined( 'ABSPATH' ) || exit;

final class DurationFormatter {

	public const MODE_AUTO    = 'auto';
	public const MODE_MINUTES = 'minutes';

	public const SETTING_KEY = 'general.duration_display';

	/** @return string[] The modes the setting accepts. */
	public static function modes(): array {
		return [ self::MODE_AUTO, self::MODE_MINUTES ];
	}

	/**
	 * The site's chosen mode, normalised — anything unrecognised reads as auto.
	 */
	public static function mode(): string {
		$mode = (string) SettingsManager::get( self::SETTING_KEY, self::MODE_AUTO );

		return in_array( $mode, self::modes(), true ) ? $mode : self::MODE_AUTO;
	}

	/**
	 * A duration in words, or '' for zero / negative (nothing to show).
	 *
	 * @param int         $minutes Duration in whole minutes.
	 * @param string|null $mode    Force a mode; null reads the site setting.
	 */
	public static function format( int $minutes, ?string $mode = null ): string {
		if ( $minutes <= 0 ) {
			return '';
		}

		$mode = null === $mode ? self::mode() : $mode;

		if ( self::MODE_MINUTES === $mode || $minutes < 60 ) {
			return sprintf(
				/* translators: %d: number of minutes, e.g. "45 min". */
				_n( '%d min', '%d min', $minutes, 'gather-grove-booking' ),
				$minutes
			);
		}

		$hours = intdiv( $minutes, 60 );
		$rest  = $minutes % 60;

		if ( 0 === $rest ) {
			return sprintf(
				/* translators: %d: number of hours, e.g. "7 hr". */
				_n( '%d hr', '%d hr', $hours, 'gather-grove-booking' ),
				$hours
			);
		}

		return sprintf(
			/* translators: 1: number of hours, 2: number of minutes, e.g. "1 hr 30 min". */
			__( '%1$d hr %2$d min', 'gather-grove-booking' ),
			$hours,
			$rest
		);
	}
}
