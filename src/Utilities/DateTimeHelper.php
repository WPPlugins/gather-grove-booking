<?php
/**
 * UTC / local timezone conversion helpers.
 *
 * All datetimes are stored as UTC in the database.  Conversion to/from the
 * site timezone (or a location's timezone) always goes through this class —
 * never inline.
 *
 * All methods are static; the class is never instantiated.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Utilities;

defined( 'ABSPATH' ) || exit;

final class DateTimeHelper {

	/**
	 * Returns the current time as a UTC DateTimeImmutable.
	 *
	 * This is the canonical "now" for the plugin — use it everywhere instead
	 * of `new DateTime()` or `time()` so callers always get UTC.
	 *
	 * @return \DateTimeImmutable Current moment in UTC.
	 */
	public static function now_utc(): \DateTimeImmutable {
		return new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * Converts any DateTimeImmutable to UTC, regardless of its current timezone.
	 *
	 * If the input is already UTC this is a no-op (returns a new object with
	 * the same moment).
	 *
	 * @param \DateTimeImmutable $dt Any datetime.
	 *
	 * @return \DateTimeImmutable The same moment expressed in UTC.
	 */
	public static function to_utc( \DateTimeImmutable $dt ): \DateTimeImmutable {
		return $dt->setTimezone( new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * Converts a UTC DateTimeImmutable to the given named timezone.
	 *
	 * Use this for display only — never store the result in the database.
	 *
	 * @param \DateTimeImmutable $dt       UTC datetime to convert.
	 * @param string             $timezone A valid PHP timezone identifier,
	 *                                     e.g. 'America/New_York'.
	 *
	 * @return \DateTimeImmutable The same moment expressed in the target timezone.
	 *
	 * @throws \InvalidArgumentException If $timezone is not a valid identifier.
	 */
	public static function to_local( \DateTimeImmutable $dt, string $timezone ): \DateTimeImmutable {
		// DateTimeZone throws an Exception on an invalid timezone string.
		// We catch it and convert to InvalidArgumentException for a cleaner API.
		try {
			$tz = new \DateTimeZone( $timezone );
		} catch ( \Exception ) {
			// Not chained: the caught message only repeats the identifier, and
			// a chained exception reads to the review scanner as unescaped output.
			throw new \InvalidArgumentException(
				esc_html( sprintf( 'DateTimeHelper: "%s" is not a valid timezone identifier.', $timezone ) )
			);
		}

		return $dt->setTimezone( $tz );
	}

	/**
	 * Formats a DateTimeImmutable as a MySQL DATETIME string in UTC.
	 *
	 * The returned string is ready to insert directly into a DATETIME column.
	 * Always converts to UTC first, so callers need not do so beforehand.
	 *
	 * @param \DateTimeImmutable $dt Any datetime (UTC or local).
	 *
	 * @return string 'Y-m-d H:i:s' in UTC, e.g. '2026-04-15 09:00:00'.
	 */
	public static function format_for_db( \DateTimeImmutable $dt ): string {
		return self::to_utc( $dt )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Parses a MySQL DATETIME string and returns a UTC DateTimeImmutable.
	 *
	 * Treats the input as UTC (as all DB values must be per CLAUDE.md).
	 * Accepts 'Y-m-d H:i:s' format only; other formats throw.
	 *
	 * **Nullable on purpose.** Almost every caller feeds this a column read
	 * through a LEFT JOIN — a booking's session, a transaction's package — and
	 * a LEFT JOIN yields NULL whenever the joined row is gone. Under the old
	 * `string` type that NULL raised a TypeError, and a TypeError is an \Error,
	 * NOT an \Exception, so it sailed straight through the `catch ( \Exception )`
	 * every one of those call sites already wraps the call in. The result was a
	 * white screen on the admin Dashboard from a single orphaned booking.
	 *
	 * Accepting null and throwing RuntimeException instead means the guard the
	 * callers already wrote does what they clearly intended: skip the row's
	 * date, render everything else. Missing data is a display problem, not a
	 * fatal one.
	 *
	 * @param string|null $datetime_string A DB datetime string, e.g. '2026-04-15 09:00:00'.
	 *
	 * @return \DateTimeImmutable UTC DateTimeImmutable.
	 *
	 * @throws \RuntimeException If the value is null/empty or cannot be parsed.
	 */
	public static function from_db( ?string $datetime_string ): \DateTimeImmutable {
		if ( null === $datetime_string || '' === trim( $datetime_string ) ) {
			throw new \RuntimeException(
				'DateTimeHelper: no datetime to parse (the joined row is missing).'
			);
		}

		$utc = new \DateTimeZone( 'UTC' );
		$dt  = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $datetime_string, $utc );

		if ( false === $dt ) {
			throw new \RuntimeException(
				esc_html( sprintf(
					'DateTimeHelper: could not parse "%s" as a UTC datetime (expected Y-m-d H:i:s).',
					$datetime_string
				) )
			);
		}

		return $dt;
	}

	/**
	 * Returns a new DateTimeImmutable with $minutes added.
	 *
	 * The original object is not modified (immutable).
	 *
	 * @param \DateTimeImmutable $dt      Source datetime.
	 * @param int                $minutes Number of minutes to add (may be negative).
	 *
	 * @return \DateTimeImmutable New datetime with the interval applied.
	 */
	public static function add_minutes( \DateTimeImmutable $dt, int $minutes ): \DateTimeImmutable {
		return $dt->modify( sprintf( '%+d minutes', $minutes ) );
	}

	/**
	 * Returns a new DateTimeImmutable with $days added.
	 *
	 * The original object is not modified (immutable).
	 *
	 * @param \DateTimeImmutable $dt   Source datetime.
	 * @param int                $days Number of days to add (may be negative).
	 *
	 * @return \DateTimeImmutable New datetime with the interval applied.
	 */
	public static function add_days( \DateTimeImmutable $dt, int $days ): \DateTimeImmutable {
		return $dt->modify( sprintf( '%+d days', $days ) );
	}

	/**
	 * Returns true if $dt is strictly after the current UTC moment.
	 *
	 * @param \DateTimeImmutable $dt Any datetime.
	 *
	 * @return bool
	 */
	public static function is_future( \DateTimeImmutable $dt ): bool {
		return $dt > self::now_utc();
	}

	// -------------------------------------------------------------------------
	// Legacy helpers retained for back-compat with any callers using the old API.
	// -------------------------------------------------------------------------

	/**
	 * Converts a UTC datetime string to the given timezone.
	 *
	 * @deprecated Use from_db() + to_local() instead.
	 *
	 * @param string $utc_datetime UTC datetime in 'Y-m-d H:i:s' format.
	 * @param string $timezone     A valid PHP timezone identifier.
	 *
	 * @return \DateTimeImmutable
	 */
	public static function utc_to_local( string $utc_datetime, string $timezone ): \DateTimeImmutable {
		return self::to_local( self::from_db( $utc_datetime ), $timezone );
	}

	/**
	 * Converts a local datetime string to UTC.
	 *
	 * @deprecated Use to_utc() + format_for_db() instead.
	 *
	 * @param string $local_datetime Datetime string in the given timezone.
	 * @param string $timezone       A valid PHP timezone identifier.
	 *
	 * @return \DateTimeImmutable UTC DateTimeImmutable.
	 */
	public static function local_to_utc( string $local_datetime, string $timezone ): \DateTimeImmutable {
		try {
			$tz = new \DateTimeZone( $timezone );
		} catch ( \Exception ) {
			// Not chained: the caught message only repeats the identifier, and
			// a chained exception reads to the review scanner as unescaped output.
			throw new \InvalidArgumentException(
				esc_html( sprintf( 'DateTimeHelper: "%s" is not a valid timezone identifier.', $timezone ) )
			);
		}

		$dt = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $local_datetime, $tz );

		if ( false === $dt ) {
			throw new \RuntimeException(
				esc_html( sprintf(
					'DateTimeHelper: could not parse "%s" as a datetime in timezone "%s".',
					$local_datetime,
					$timezone
				) )
			);
		}

		return self::to_utc( $dt );
	}

	/**
	 * Returns the site's configured timezone string from WP settings.
	 *
	 * Prefers the named 'timezone_string' option; falls back to a UTC offset
	 * constructed from 'gmt_offset' if only that is set.
	 *
	 * @return string A PHP-compatible timezone identifier, e.g. 'America/New_York'.
	 *                Returns 'UTC' if the site has no timezone configured.
	 */
	public static function get_site_timezone(): string {
		$timezone_string = get_option( 'timezone_string', '' );

		if ( ! empty( $timezone_string ) ) {
			return $timezone_string;
		}

		// Fall back to numeric UTC offset (e.g. WP gmt_offset = -5 → 'Etc/GMT+5').
		// Note: Etc/GMT sign convention is the opposite of ISO 8601.
		$gmt_offset = (float) get_option( 'gmt_offset', 0 );

		if ( 0.0 === $gmt_offset ) {
			return 'UTC';
		}

		// PHP's Etc/GMT zones only accept integer offsets.
		$hours  = (int) $gmt_offset;
		$sign   = $hours >= 0 ? '-' : '+'; // Reversed for Etc/GMT convention.
		$offset = sprintf( 'Etc/GMT%s%d', $sign, abs( $hours ) );

		// Validate before returning — fall back to UTC if invalid.
		try {
			new \DateTimeZone( $offset );
			return $offset;
		} catch ( \Exception $e ) {
			return 'UTC';
		}
	}
}
