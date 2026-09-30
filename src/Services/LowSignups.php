<?php
/**
 * Low sign-ups — the one place that knows when a class counts as short of
 * people, how far ahead staff are told, and who is told (rule 179).
 *
 * Read by the daily sweep (AutomationDailySweepJob::sweep_class_under_enrolled)
 * when it queues an alert AND by the sender when it dispatches one, so the two
 * never disagree about a threshold or a recipient.
 *
 * Settings (all under `automations.class_under_enrolled_alert.*`, saved by the
 * Automated emails row):
 *   lead_days          days before the session (default 7). Counted on the
 *                      studio's calendar (wp_timezone()), so a DST change in
 *                      the window does not move it an hour.
 *   delay              LEGACY, hours (the pre-1.209.0 setting, default 24).
 *                      Read only while lead_days has never been saved: a
 *                      customised value converts to whole days, rounded up
 *                      (36 h → 2 days, 12 h → 1 day). The old default 24 —
 *                      which every site that ever saved the form has stored —
 *                      reads as "not customised" and gets the new 7 days.
 *   notify_instructors 1/0, default 1 — email the session's teaching team.
 *   only_with_minimum  1/0, default 1 — only classes with a Minimum
 *                      Enrollment set. Off: classes without one use
 *                      min_bookings.
 *   min_bookings       fallback minimum (default 3), used only when
 *                      only_with_minimum is off.
 *
 * Seats are `gg_sessions.seats_taken` — the counter every capacity check in
 * Booking reads (group bookings add their group size, named guests included;
 * cancels give seats back). Not a COUNT of booking rows: one booking for a
 * parent and two guests is three people in the room.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Automations\AutomationConfig;
use GatherGrove\Booking\Automations\AutomationType;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Notifications\InstructorBookingEmail;
use GatherGrove\Booking\Utilities\DateTimeHelper;

final class LowSignups {

	public const TYPE = AutomationType::CLASS_UNDER_ENROLLED_ALERT;

	public const DEFAULT_LEAD_DAYS = 7;

	/** The pre-1.209.0 default lead time, in hours — "not customised". */
	public const LEGACY_DEFAULT_HOURS = 24;

	public const DEFAULT_MIN_BOOKINGS = 3;

	/** Upper bound on the lead time — the form clamps to this too. */
	public const MAX_LEAD_DAYS = 60;

	private static function key( string $setting ): string {
		return 'automations.' . self::TYPE . '.' . $setting;
	}

	// ---------------------------------------------------------------------
	// Timing
	// ---------------------------------------------------------------------

	/**
	 * Days before a session the alert goes out.
	 */
	public static function lead_days(): int {
		$days = SettingsManager::get( self::key( 'lead_days' ), null );
		if ( null !== $days && '' !== $days && is_numeric( $days ) ) {
			return self::clamp_days( (int) $days );
		}

		$converted = self::days_from_legacy_hours( SettingsManager::get( self::key( 'delay' ), null ) );
		return null !== $converted ? $converted : self::DEFAULT_LEAD_DAYS;
	}

	/**
	 * The legacy hours setting as days, or null when it says nothing the
	 * studio chose (unset, blank, zero, or the old default of 24).
	 */
	public static function days_from_legacy_hours( mixed $hours ): ?int {
		if ( null === $hours || '' === $hours || ! is_numeric( $hours ) ) {
			return null;
		}
		$hours = (int) $hours;
		if ( $hours <= 0 || self::LEGACY_DEFAULT_HOURS === $hours ) {
			return null;
		}
		return self::clamp_days( (int) ceil( $hours / 24 ) );
	}

	private static function clamp_days( int $days ): int {
		return max( 1, min( self::MAX_LEAD_DAYS, $days ) );
	}

	/**
	 * The latest start (UTC, 'Y-m-d H:i:s') a session may have and still be
	 * inside the alert window: now + N days on the studio's own calendar.
	 *
	 * 🔑 The days are added to LOCAL time and only then turned into UTC. Adding
	 * N×24 h to UTC would put the window edge an hour off across a DST change.
	 */
	public static function window_end_utc( ?\DateTimeImmutable $now = null, ?int $days = null ): string {
		$tz   = self::site_timezone();
		$now  = ( $now ?? new \DateTimeImmutable( 'now', $tz ) )->setTimezone( $tz );
		$days = $days ?? self::lead_days();

		return $now->modify( '+' . $days . ' days' )
			->setTimezone( new \DateTimeZone( 'UTC' ) )
			->format( 'Y-m-d H:i:s' );
	}

	private static function site_timezone(): \DateTimeZone {
		if ( function_exists( 'wp_timezone' ) ) {
			return wp_timezone();
		}
		try {
			return new \DateTimeZone( DateTimeHelper::get_site_timezone() );
		} catch ( \Throwable ) {
			return new \DateTimeZone( 'UTC' );
		}
	}

	// ---------------------------------------------------------------------
	// Threshold
	// ---------------------------------------------------------------------

	public static function notify_instructors(): bool {
		return self::flag( 'notify_instructors', true );
	}

	public static function only_with_minimum(): bool {
		return self::flag( 'only_with_minimum', true );
	}

	/**
	 * The studio-wide fallback minimum (min_bookings), used for classes with
	 * no minimum of their own when "Only classes with a minimum set" is off.
	 */
	public static function fallback_minimum(): int {
		$resolved = AutomationConfig::resolve( self::TYPE );
		$min      = (int) ( $resolved['extras']['min_bookings'] ?? self::DEFAULT_MIN_BOOKINGS );
		return $min > 0 ? $min : self::DEFAULT_MIN_BOOKINGS;
	}

	/**
	 * The minimum a class must reach, or null when the class is not watched
	 * (no minimum set and only-with-minimum is on).
	 */
	public static function minimum_for_class( int $class_id ): ?int {
		$own = $class_id > 0 ? (int) get_post_meta( $class_id, 'gg_class_min_enrollment', true ) : 0;
		return self::minimum( $own, self::only_with_minimum(), self::fallback_minimum() );
	}

	/**
	 * Pure form of {@see minimum_for_class()}.
	 */
	public static function minimum( int $class_minimum, bool $only_with_minimum, int $fallback ): ?int {
		if ( $class_minimum > 0 ) {
			return $class_minimum;
		}
		if ( $only_with_minimum ) {
			return null;
		}
		return $fallback > 0 ? $fallback : self::DEFAULT_MIN_BOOKINGS;
	}

	/**
	 * True when this seat count is short of the minimum.
	 */
	public static function is_below( int $seats, ?int $minimum ): bool {
		return null !== $minimum && $seats < $minimum;
	}

	/**
	 * A course (enrollment-mode class) is one sign-up for all its dates, and
	 * its seat count is the same on every one of them. Only the FIRST date is
	 * worth an alert — alerting on week 3 of a course that is already running
	 * tells nobody anything. True for any later session of such a class.
	 */
	public static function is_later_course_session( int $class_id, string $start_utc ): bool {
		global $wpdb;

		if ( $class_id <= 0 || 'enrollment' !== (string) get_post_meta( $class_id, 'gg_class_mode', true ) ) {
			return false;
		}

		$earlier = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				 WHERE class_id = %d
				   AND status <> 'cancelled'
				   AND start_datetime < %s",
				DbTables::sessions(),
				$class_id,
				$start_utc
			)
		);

		return $earlier > 0;
	}

	// ---------------------------------------------------------------------
	// Recipients
	// ---------------------------------------------------------------------

	/**
	 * Everyone the alert goes to: the session's teaching team (when the
	 * studio has that on) and then the admin-alert recipients, de-duplicated
	 * case-insensitively, first spelling kept. An instructor with no usable
	 * address is simply left out.
	 *
	 * @param string[] $admin_recipients Already-validated admin addresses.
	 * @return string[]
	 */
	public static function recipients( int $session_id, array $admin_recipients ): array {
		$emails = [];

		if ( self::notify_instructors() ) {
			foreach ( SessionInstructors::for_session( $session_id ) as $instructor_id ) {
				$emails[] = InstructorBookingEmail::resolve_recipient_email( (int) $instructor_id );
			}
		}

		return self::dedupe( array_merge( $emails, $admin_recipients ) );
	}

	/**
	 * @param array<int, mixed> $emails
	 * @return string[]
	 */
	public static function dedupe( array $emails ): array {
		$out = [];
		foreach ( $emails as $email ) {
			$email = trim( (string) $email );
			if ( '' === $email || ! is_email( $email ) ) {
				continue;
			}
			$key = strtolower( $email );
			if ( ! isset( $out[ $key ] ) ) {
				$out[ $key ] = $email;
			}
		}
		return array_values( $out );
	}

	// ---------------------------------------------------------------------

	private static function flag( string $setting, bool $default ): bool {
		$value = SettingsManager::get( self::key( $setting ), null );
		if ( null === $value || '' === $value ) {
			return $default;
		}
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_numeric( $value ) ) {
			return (int) $value > 0;
		}
		return in_array( strtolower( trim( (string) $value ) ), [ '1', 'true', 'yes', 'on' ], true );
	}
}
