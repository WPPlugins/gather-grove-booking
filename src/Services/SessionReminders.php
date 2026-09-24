<?php
/**
 * "Your class starts soon" — the bell, and from there a member's phone.
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\PublicApi\Notify;
use GatherGrove\Booking\PublicApi\Portal;
use GatherGrove\Booking\PublicApi\Sessions;
use GatherGrove\Booking\Admin\Settings\SettingsManager;

defined( 'ABSPATH' ) || exit;

/**
 * The notification `pwa-tier-spec.md` §7.3 named as push's second category and
 * P4 then discovered **did not exist**: Booking's bell knew about birthdays,
 * milestones and membership billing, and nothing at all about the class
 * somebody had booked for this evening.
 *
 * ## 🔑 The dedupe key is the whole design
 *
 * `session:reminder:{session}:{member}` under the notifications table's UNIQUE
 * index. That one string means the sweep needs **no state of its own** — no
 * "reminded" column, no per-session flag, no bookkeeping to get out of step
 * with reality. It re-reads the same window every five minutes and the second
 * attempt is a silent no-op.
 *
 * Which also makes it safe on the paths that actually break these jobs: a
 * cron that fires twice, a site restored from a backup, a studio manually
 * running the hook. And because the bell only announces
 * `gather_grove/booking/notified` after a successful insert, **the phone push
 * inherits the same exactly-once property** without knowing anything about it.
 *
 * ## ⚠ What it deliberately does not do
 *
 * - **No email.** Booking already sends booking confirmations and reminders
 *   through its own notification layer; this is the bell, and a second email
 *   from a second place is how a studio's members start filtering them.
 * - **No reminder for a cancelled session or a cancelled booking** — the
 *   roster read is `confirmed` only, and the sweep asks for `scheduled`
 *   sessions.
 * - **No guest reminders.** `confirmed_roster()` returns WP user ids, and a
 *   guest booking has none. A bell notification needs somewhere to land.
 */
final class SessionReminders {

	public const HOOK_SWEEP = 'gather_grove_session_reminders';

	/** Dot-notation setting: how long before a class the nudge goes out. */
	public const SETTING_LEAD = 'booking.reminder_lead_minutes';

	/** An hour. Long enough to travel, short enough to still be today. */
	public const DEFAULT_LEAD_MINUTES = 60;

	/**
	 * Static service — never instantiated.
	 */
	private function __construct() {
	}

	/**
	 * How far ahead to look, in minutes. 0 turns reminders off entirely.
	 *
	 * ⚠ Clamped to a day: a "reminder" a week out is an announcement, and the
	 * window is also the sweep's cost — every tick reads the sessions inside it.
	 */
	public static function lead_minutes(): int {
		$lead = (int) SettingsManager::get( self::SETTING_LEAD, self::DEFAULT_LEAD_MINUTES );

		if ( $lead <= 0 ) {
			return 0;
		}

		return max( 5, min( 1440, $lead ) );
	}

	/**
	 * One pass. Returns how many notifications were actually recorded — for
	 * the CLI, and for a test that wants to prove something happened.
	 */
	public static function sweep(): int {
		$lead = self::lead_minutes();
		if ( 0 === $lead ) {
			return 0;
		}

		$sent = 0;

		foreach ( self::sessions_starting_within( $lead ) as $session ) {
			$sent += self::remind( $session );
		}

		return $sent;
	}

	/**
	 * Sessions that start inside the window and have not started yet.
	 *
	 * ⚠ `scheduled` only. A cancelled class must never send "starts in an
	 * hour", and a completed one cannot.
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function sessions_starting_within( int $minutes ): array {
		global $wpdb;

		$sessions_t = DbTables::sessions();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Service read; table via DbTables; value parameterized.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, class_id, start_datetime
				 FROM %i
				 WHERE status = 'scheduled'
				   AND start_datetime > UTC_TIMESTAMP()
				   AND start_datetime <= DATE_ADD( UTC_TIMESTAMP(), INTERVAL %d MINUTE )
				 ORDER BY start_datetime ASC",
				$sessions_t,
				$minutes
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : [];
	}

	/**
	 * @param array<string, mixed> $session
	 */
	private static function remind( array $session ): int {
		$session_id = (int) $session['id'];
		$roster     = Sessions::confirmed_roster( $session_id );

		if ( [] === $roster['member_ids'] ) {
			return 0;
		}

		$title  = (string) get_the_title( (int) $session['class_id'] );
		$starts = strtotime( (string) $session['start_datetime'] . ' UTC' );
		$url    = Portal::account_url( 'bookings' );

		$sent = 0;

		foreach ( $roster['member_ids'] as $member_id ) {
			$member_id = (int) $member_id;
			if ( $member_id <= 0 ) {
				continue;
			}

			$notified = Notify::send(
				$member_id,
				'session.reminder',
				self::line( $title, $starts ),
				[
					'url' => $url,
					// 🔑 The whole design. See the class docblock — this is
					// what makes the sweep stateless and the push
					// exactly-once.
					'dedupe_key' => 'session:reminder:' . $session_id . ':' . $member_id,
				]
			);

			if ( $notified > 0 ) {
				++$sent;
			}
		}

		return $sent;
	}

	/**
	 * "Morning Flow starts in about 1 hour".
	 *
	 * 🔑 **One translatable sentence with placeholders**, not fragments
	 * concatenated — a language that puts the time before the class name can
	 * only do so if the whole line is one string (the R6 lesson from the
	 * schedule strip).
	 *
	 * ⚠ Relative rather than a clock time, deliberately: a clock time has to
	 * be right about the member's timezone, and "in about an hour" is right
	 * everywhere. It also reads the same whether the studio set the lead to 60
	 * minutes or to a day.
	 */
	private static function line( string $title, int $starts ): string {
		$title = '' !== trim( $title ) ? $title : __( 'Your class', 'gather-grove-booking' );

		return sprintf(
			/* translators: 1: class name, 2: human-readable time difference, e.g. "1 hour". */
			__( '%1$s starts in about %2$s', 'gather-grove-booking' ),
			$title,
			human_time_diff( time(), $starts )
		);
	}
}
