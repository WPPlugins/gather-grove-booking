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
	 * A local time for a client email, with its zone: "12:00 PM MDT".
	 *
	 * Client emails used to say "12:00 PM" alone, which is ambiguous for a
	 * virtual class with people in other zones (Open Grove Call no-show,
	 * 2026-10-15). The zone is the session's own, so it reads correctly
	 * wherever the client is. A zone with no abbreviation prints its offset
	 * ("+05").
	 *
	 * @param \DateTimeInterface $dt     Already in the session's local zone.
	 * @param string             $format The time format, e.g. 'g:i A'.
	 */
	public static function with_zone( \DateTimeInterface $dt, string $format = 'g:i A' ): string {
		return self::i18n_format( $dt, $format ) . ' ' . $dt->format( 'T' );
	}

	/**
	 * Formats a date for a person to read, in the site's language: month and
	 * weekday names, am/pm, through `wp_date()` — "martedì 20 ottobre" on an
	 * Italian site where `DateTimeInterface::format()` always says "Tuesday
	 * October 20". The format is used AS GIVEN: pass a studio's own setting
	 * (`general.date_format`, WordPress's `date_format`) here.
	 *
	 * The moment is shown in the object's own timezone, exactly as format()
	 * would. Outside WordPress (unit tests) it is plain format().
	 *
	 * @param \DateTimeInterface $dt     The moment, already in the zone to show.
	 * @param string             $format PHP date format.
	 */
	public static function wp_format( \DateTimeInterface $dt, string $format ): string {
		if ( ! function_exists( 'wp_date' ) ) {
			return $dt->format( $format );
		}
		$out = wp_date( $format, $dt->getTimestamp(), $dt->getTimezone() );
		return is_string( $out ) ? $out : $dt->format( $format );
	}

	/**
	 * Formats a date with one of Booking's BUILT-IN formats ("F j", "l, F j,
	 * Y", "g:i A" …), first swapping in the site language's word order —
	 * "j F" for Italian — then localising the names ({@see wp_format()}).
	 * For a format the studio chose, use wp_format() so their choice stands.
	 *
	 * @param \DateTimeInterface $dt             The moment, already in the zone to show.
	 * @param string             $english_format A built-in (English) PHP date format.
	 */
	public static function i18n_format( \DateTimeInterface $dt, string $english_format ): string {
		return self::wp_format( $dt, self::localized_format( $english_format ) );
	}

	/**
	 * The site language's version of one of Booking's built-in display
	 * formats. Each is a translatable string, so a translator decides the word
	 * order ("F j" → "j F") and the clock ("g:i A" → "H:i"); a format not in
	 * the list comes back unchanged. English sites get exactly the source.
	 *
	 * @param string $format A PHP date format Booking uses for display.
	 */
	public static function localized_format( string $format ): string {
		if ( ! function_exists( '_x' ) ) {
			return $format;
		}
		switch ( $format ) {
			case 'l':
				return _x( 'l', 'PHP date format: weekday, e.g. "Tuesday"', 'gather-grove-booking' );
			case 'D':
				return _x( 'D', 'PHP date format: short weekday, e.g. "Tue"', 'gather-grove-booking' );
			case 'F j':
				return _x( 'F j', 'PHP date format: month and day, e.g. "October 20"', 'gather-grove-booking' );
			case 'M j':
				return _x( 'M j', 'PHP date format: short month and day, e.g. "Oct 20"', 'gather-grove-booking' );
			case 'M j, Y':
				return _x( 'M j, Y', 'PHP date format: short month, day and year, e.g. "Oct 20, 2026"', 'gather-grove-booking' );
			case 'F j, Y':
				return _x( 'F j, Y', 'PHP date format: month, day and year, e.g. "October 20, 2026"', 'gather-grove-booking' );
			case 'F Y':
				return _x( 'F Y', 'PHP date format: month and year, e.g. "October 2026"', 'gather-grove-booking' );
			case 'D M j':
				return _x( 'D M j', 'PHP date format: short weekday, month and day, e.g. "Tue Oct 20"', 'gather-grove-booking' );
			case 'D, M j':
				return _x( 'D, M j', 'PHP date format: short weekday, month and day, e.g. "Tue, Oct 20"', 'gather-grove-booking' );
			case 'D, F j':
				return _x( 'D, F j', 'PHP date format: short weekday, month and day, e.g. "Tue, October 20"', 'gather-grove-booking' );
			case 'l, F j':
				return _x( 'l, F j', 'PHP date format: weekday, month and day, e.g. "Tuesday, October 20"', 'gather-grove-booking' );
			case 'l, F j, Y':
				return _x( 'l, F j, Y', 'PHP date format: weekday, month, day and year, e.g. "Tuesday, October 20, 2026"', 'gather-grove-booking' );
			case 'g:i A':
				return _x( 'g:i A', 'PHP time format, e.g. "7:00 PM"', 'gather-grove-booking' );
			case 'g:i a':
				return _x( 'g:i a', 'PHP time format, e.g. "7:00 pm"', 'gather-grove-booking' );
			case 'g:ia':
				return _x( 'g:ia', 'PHP time format, e.g. "7:00pm"', 'gather-grove-booking' );
			case 'M j, g:i a':
				return _x( 'M j, g:i a', 'PHP date format: short month, day and time, e.g. "Oct 20, 7:00 pm"', 'gather-grove-booking' );
			case 'D M j, g:ia':
				return _x( 'D M j, g:ia', 'PHP date format: short weekday, month, day and time, e.g. "Tue Oct 20, 7:00pm"', 'gather-grove-booking' );
			case 'D, F j · g:i a':
				return _x( 'D, F j · g:i a', 'PHP date format: short weekday, month, day · time, e.g. "Tue, October 20 · 7:00 pm"', 'gather-grove-booking' );
			case 'l, F j, g:i A':
				return _x( 'l, F j, g:i A', 'PHP date format: weekday, month, day and time, e.g. "Tuesday, October 20, 7:00 PM"', 'gather-grove-booking' );
			case 'l, F j \\a\\t g:i A':
				return _x( 'l, F j \\a\\t g:i A', 'PHP date format: weekday, month and day "at" time, e.g. "Tuesday, October 20 at 7:00 PM" (escape each letter of the word with a backslash)', 'gather-grove-booking' );
			case 'l, F j, Y \\a\\t g:i A':
				return _x( 'l, F j, Y \\a\\t g:i A', 'PHP date format: weekday, month, day, year "at" time, e.g. "Tuesday, October 20, 2026 at 7:00 PM" (escape each letter of the word with a backslash)', 'gather-grove-booking' );
		}
		return $format;
	}

	/**
	 * The date format Booking shows dates in: the studio's own (Settings →
	 * General) when it set one, else WordPress's (Settings → General →
	 * Date Format), else "F j, Y". {@see SettingsManager::get()} resolves
	 * the fallback; this is the one-call reader.
	 */
	public static function date_format(): string {
		$format = (string) \GatherGrove\Booking\Admin\Settings\SettingsManager::get( 'general.date_format', '' );
		return '' !== $format ? $format : 'F j, Y';
	}

	/**
	 * The time format Booking shows times in (studio's, else WordPress's,
	 * else "g:i a"). See {@see date_format()}.
	 */
	public static function time_format(): string {
		$format = (string) \GatherGrove\Booking\Admin\Settings\SettingsManager::get( 'general.time_format', '' );
		return '' !== $format ? $format : 'g:i a';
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
	 * The lowest and highest DATETIME MySQL will store.
	 *
	 * An unset date bound binds one of these, never ''. MySQL 8 refuses
	 * to compare a DATETIME column with '' ("Incorrect DATETIME value")
	 * and it refuses BEFORE evaluating the row — so the
	 * `( %s = '' OR col >= %s )` flag form that works for text and
	 * integer columns kills the whole statement for date columns, even
	 * when the flag is true. (1.157.0 shipped exactly that; on MySQL 8.4
	 * the admin Sessions and Bookings lists returned nothing.) Bind a
	 * real datetime at each end instead and compare directly.
	 */
	public const DB_DATETIME_MIN = '1000-01-01 00:00:00';
	public const DB_DATETIME_MAX = '9999-12-31 23:59:59';

	/**
	 * A lower bound safe to bind against a DATETIME column: the value
	 * itself, or the minimum datetime when the bound is unset.
	 *
	 * @param string $from 'Y-m-d H:i:s' (UTC) or '' for "no lower bound".
	 */
	public static function db_lower_bound( string $from ): string {
		return '' === $from ? self::DB_DATETIME_MIN : $from;
	}

	/**
	 * An upper bound safe to bind against a DATETIME column: the value
	 * itself, or the maximum datetime when the bound is unset.
	 *
	 * @param string $to 'Y-m-d H:i:s' (UTC) or '' for "no upper bound".
	 */
	public static function db_upper_bound( string $to ): string {
		return '' === $to ? self::DB_DATETIME_MAX : $to;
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
	 * A session's own length in whole minutes, from its stored start and end.
	 *
	 * Session rows are the authority on how long a session actually runs: a
	 * one-off is routinely scheduled shorter or longer than its class default
	 * (a 90-minute class run at 120 for a fair, a 90 trimmed to 75). Reading
	 * `gg_class_duration_minutes` instead books the right slot but shows the
	 * member the wrong number, which is invisible until someone compares the
	 * site against a printed schedule.
	 *
	 * $class_default is used only when the row carries no usable end.
	 *
	 * @param string|null $start_datetime Session start, DB format.
	 * @param string|null $end_datetime   Session end, DB format.
	 * @param int         $class_default  Fallback, the class's duration meta.
	 *
	 * @return int Duration in minutes, never negative.
	 */
	public static function session_duration_minutes(
		?string $start_datetime,
		?string $end_datetime,
		int $class_default = 0
	): int {
		if ( null !== $start_datetime && null !== $end_datetime && '' !== $end_datetime ) {
			try {
				$start   = self::from_db( $start_datetime );
				$end     = self::from_db( $end_datetime );
				$minutes = (int) round( ( $end->getTimestamp() - $start->getTimestamp() ) / 60 );
				if ( $minutes > 0 ) {
					return $minutes;
				}
			} catch ( \Throwable $e ) {
				// Unparseable row — the class default is all we have left.
				return max( 0, $class_default );
			}
		}

		return max( 0, $class_default );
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
	 * Today's date (or any date format) in the SITE's timezone.
	 *
	 * For anything that asks "is it this client's birthday / anniversary
	 * today", the studio's calendar day is the one that matters — not
	 * UTC's, and not the database server's. Bind the result into SQL as a
	 * string instead of reaching for CURDATE().
	 *
	 * @param string                  $format PHP date format, default 'Y-m-d'.
	 * @param \DateTimeImmutable|null $now    The instant to render; defaults to now.
	 */
	public static function site_local_date( string $format = 'Y-m-d', ?\DateTimeImmutable $now = null ): string {
		$now = $now ?? self::now_utc();
		return self::to_local( $now, self::get_site_timezone() )->format( $format );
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
