<?php
/**
 * Daily sweep entry point for date-window automations.
 *
 * Some automations cannot be scheduled at event time because their trigger
 * is a calendar fact, not an event. Each per-type handler is an independent
 * method on this class, wrapped in its own try/catch so a single bad query
 * cannot block the rest of the sweep.
 *
 * Phase 1.4 handlers:
 *   - sweep_pre_class_roster       (instructor-bound, one row per teaching
 *                                   instructor, scheduled at start - delay)
 *   - sweep_class_under_enrolled  (staff-bound low sign-ups alert, rule 179:
 *                                   immediate once inside the lead time and
 *                                   below the class minimum)
 *
 * Phase 1.5 handlers:
 *   - backfill_first_booking_at    (one-time per client; idempotent)
 *   - sweep_birthday_greetings     (birthday today, or this month in month mode)
 *   - sweep_booking_anniversaries  (clients whose first_booking_at = today minus N years)
 *
 * Phase 1.6 handler:
 *   - sweep_waitlist_expiry_reminder (still-waiting waitlist rows on
 *     sessions starting within the configured window)
 *
 * Hook: gather_grove_automation_daily_sweep (CronManager).
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Cron;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Automations\AutomationConfig;
use GatherGrove\Booking\Automations\AutomationScheduler;
use GatherGrove\Booking\Automations\AutomationType;
use GatherGrove\Booking\Services\BirthdayMonth;
use GatherGrove\Booking\Services\LowSignups;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\Logger;

final class AutomationDailySweepJob {

	public const HOOK = 'gather_grove_automation_daily_sweep';

	public function run(): void {
		Logger::info( 'AutomationDailySweepJob: started.' );

		try {
			$this->sweep_pre_class_roster();
		} catch ( \Throwable $e ) {
			Logger::error( 'AutomationDailySweepJob: pre_class_roster threw', [ 'error' => $e->getMessage() ] );
		}

		try {
			$this->sweep_class_under_enrolled();
		} catch ( \Throwable $e ) {
			Logger::error( 'AutomationDailySweepJob: class_under_enrolled threw', [ 'error' => $e->getMessage() ] );
		}

		// Backfill must run before the anniversary sweep so newly-populated
		// first_booking_at values are visible to that handler in the same
		// tick — otherwise we'd miss the anniversary on day 1 of the
		// feature being enabled.
		try {
			$this->backfill_first_booking_at();
		} catch ( \Throwable $e ) {
			Logger::error( 'AutomationDailySweepJob: backfill_first_booking_at threw', [ 'error' => $e->getMessage() ] );
		}

		try {
			$this->sweep_birthday_greetings();
		} catch ( \Throwable $e ) {
			Logger::error( 'AutomationDailySweepJob: birthday_greetings threw', [ 'error' => $e->getMessage() ] );
		}

		// In-app birthday rows (member + their current instructors). Rides the
		// same daily tick as the greeting email but is deliberately NOT behind
		// AutomationConfig — disabling the email doesn't silence the inbox.
		try {
			( new \GatherGrove\Booking\Services\BirthdayInAppNotifier() )->sweep();
		} catch ( \Throwable $e ) {
			Logger::error( 'AutomationDailySweepJob: birthday_inapp threw', [ 'error' => $e->getMessage() ] );
		}

		try {
			$this->sweep_booking_anniversaries();
		} catch ( \Throwable $e ) {
			Logger::error( 'AutomationDailySweepJob: booking_anniversaries threw', [ 'error' => $e->getMessage() ] );
		}

		try {
			$this->sweep_waitlist_expiry_reminder();
		} catch ( \Throwable $e ) {
			Logger::error( 'AutomationDailySweepJob: waitlist_expiry_reminder threw', [ 'error' => $e->getMessage() ] );
		}

		// Rate check-ins belong to memberships; without them there is nothing
		// to sweep, even if old membership rows are still in the database.
		

		Logger::info( 'AutomationDailySweepJob: finished.' );
	}

	/**
	 * Schedules pre_class_roster rows for each upcoming session in the
	 * next 26 hours that does not already have one — one row per person
	 * actively teaching it (lead or active sub, plus every co-instructor).
	 *
	 * 26h window (rather than 24h) gives the daily sweep a small overlap
	 * cushion — sessions added shortly before the next daily run still
	 * get covered, and DST transitions don't open a gap.
	 */
	private function sweep_pre_class_roster(): void {
		global $wpdb;

		$type = AutomationType::PRE_CLASS_ROSTER;
		if ( ! AutomationConfig::is_enabled( $type ) ) {
			return;
		}

		$default_minutes = AutomationConfig::delay( $type );
		if ( null === $default_minutes || $default_minutes < 0 ) {
			$default_minutes = 60;
		}

		// Sessions starting between now and now+26h that are still
		// scheduled. We deliberately do not filter on bookings — the
		// instructor wants the roster even when it's empty, so they
		// know to expect an empty room.
		// class_id > 0: appointment sessions (rule 127, class_id = 0) are one
		// person's slot, not a roster to prepare for.
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, class_id, start_datetime
			 FROM %i
			 WHERE status = 'scheduled'
			   AND class_id > 0
			   AND start_datetime > UTC_TIMESTAMP()
			   AND start_datetime < DATE_ADD( UTC_TIMESTAMP(), INTERVAL 26 HOUR )
			 ORDER BY start_datetime ASC", DbTables::sessions() ));

		if ( empty( $rows ) ) {
			return;
		}

		$queued = 0;

		foreach ( $rows as $row ) {
			$session_id = (int) ( $row->id ?? 0 );
			$class_id   = (int) ( $row->class_id ?? 0 );
			if ( $session_id <= 0 ) {
				continue;
			}

			// Per-class override: a class can opt out even when global is on.
			if ( ! AutomationConfig::is_enabled( $type, $class_id ?: null ) ) {
				continue;
			}

			$minutes = AutomationConfig::delay( $type, $class_id ?: null );
			if ( null === $minutes || $minutes < 0 ) {
				$minutes = $default_minutes;
			}

			try {
				$start = new \DateTimeImmutable( (string) $row->start_datetime, new \DateTimeZone( 'UTC' ) );
				$when  = $start->modify( '-' . $minutes . ' minutes' );
			} catch ( \Throwable ) {
				continue;
			}

			// If the window already passed (e.g. session starts in 15 min
			// and delay is 60 min), schedule for "now" so the instructor
			// at least gets the roster before class.
			$now = new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
			if ( $when < $now ) {
				$when = $now;
			}

			// Team Teaching: one row per person actually teaching the session
			// — [active-lead, …co]. A subbed-out lead is not in the set, so
			// they don't get a roster for a class they handed over. Separate
			// rows (rather than one row with several recipients) keep the
			// queue's per-recipient status, retry and skip-reason intact: a
			// co-instructor with no address on file skips on their own row
			// without taking the lead's roster down with it.
			$team = \GatherGrove\Booking\Services\SessionInstructors::for_session( $session_id );

			// No resolvable team (e.g. instructor_id 0) still queues the one
			// legacy row, so the failure surfaces as a visible 'skipped' row
			// at dispatch instead of this sweep silently producing nothing.
			foreach ( ( $team ?: [ 0 ] ) as $i => $instructor_id ) {
				$instructor_id = (int) $instructor_id;

				// The active lead keeps the original per-session key so rows
				// queued before this change are not duplicated; co-instructors
				// get their own. Both carry the target in the payload.
				$key = 0 === $i
					? $type . ':session_' . $session_id
					: $type . ':session_' . $session_id . ':instructor_' . $instructor_id;

				$id = AutomationScheduler::schedule(
					$type,
					$when,
					[
						'related_id'      => $session_id,
						'related_type'    => 'session',
						'idempotency_key' => $key,
						'payload'         => $instructor_id > 0 ? [ 'instructor_id' => $instructor_id ] : null,
					]
				);

				if ( $id > 0 ) {
					++$queued;
				}
			}
		}

		if ( $queued > 0 ) {
			Logger::info( 'AutomationDailySweepJob: queued pre_class_roster rows', [ 'count' => $queued ] );
		}
	}

	/**
	 * Queues one low sign-ups alert (class_under_enrolled_alert, rule 179)
	 * for each upcoming class session that starts within the lead time and
	 * has fewer seats taken than its minimum. Sent "now" — the sweep is the
	 * clock — to the teaching team and the admin (see the sender).
	 *
	 * - Window: now → now + `lead_days` (default 7) on the studio's calendar
	 *   ({@see LowSignups::window_end_utc()}, wp_timezone(), DST-safe).
	 * - Minimum: the class's own Minimum Enrollment; a class without one is
	 *   skipped unless "Only classes with a minimum set" is off, then it uses
	 *   min_bookings ({@see LowSignups::minimum_for_class()}).
	 * - Seats: `gg_sessions.seats_taken` — the capacity counter (group size,
	 *   guests included; cancels give seats back), not a row COUNT.
	 * - A course alerts on its FIRST date only.
	 * - One alert per session, ever: the idempotency key is the session
	 *   (unchanged from before 1.209.0, so rows queued by an older version
	 *   are never repeated).
	 * - Per-class On/Off overrides count, as they do at dispatch: with the
	 *   global switch off, a class switched On still gets its alert.
	 */
	private function sweep_class_under_enrolled(): void {
		global $wpdb;

		$type     = AutomationType::CLASS_UNDER_ENROLLED_ALERT;
		$resolved = AutomationConfig::resolve( $type );
		if ( ! empty( $resolved['covered'] ) ) {
			return;
		}
		if ( ! $resolved['enabled'] && ! $this->any_class_switched_on( $type ) ) {
			return;
		}

		// One query: upcoming class sessions inside the window. class_id > 0
		// keeps appointments out — a 1:1 slot with capacity 1 would read as
		// "under-enrolled" every day. The upper bound is a real datetime
		// string computed in PHP (MySQL 8: never an empty-string bound).
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT s.id, s.class_id, s.start_datetime, s.seats_taken
				 FROM %i s
				 WHERE s.status = 'scheduled'
				   AND s.class_id > 0
				   AND s.start_datetime > UTC_TIMESTAMP()
				   AND s.start_datetime <= %s
				 ORDER BY s.start_datetime ASC",
				DbTables::sessions(),
				LowSignups::window_end_utc()
			)
		);

		if ( empty( $rows ) ) {
			return;
		}

		$queued   = 0;
		$enabled  = [];
		$minimums = [];
		foreach ( $rows as $row ) {
			$session_id = (int) ( $row->id ?? 0 );
			$class_id   = (int) ( $row->class_id ?? 0 );
			if ( $session_id <= 0 || $class_id <= 0 ) {
				continue;
			}

			$enabled[ $class_id ] ??= AutomationConfig::is_enabled( $type, $class_id );
			if ( ! $enabled[ $class_id ] ) {
				continue;
			}

			$minimums[ $class_id ] ??= LowSignups::minimum_for_class( $class_id ) ?? 0;
			$minimum = $minimums[ $class_id ];
			if ( ! LowSignups::is_below( (int) ( $row->seats_taken ?? 0 ), $minimum > 0 ? $minimum : null ) ) {
				continue;
			}

			if ( LowSignups::is_later_course_session( $class_id, (string) $row->start_datetime ) ) {
				continue;
			}

			$id = AutomationScheduler::schedule(
				$type,
				'now',
				[
					'related_id'      => $session_id,
					'related_type'    => 'session',
					'idempotency_key' => $type . ':session_' . $session_id,
					'payload'         => [ 'min_bookings' => $minimum ],
				]
			);

			if ( $id > 0 ) {
				++$queued;
			}
		}

		if ( $queued > 0 ) {
			Logger::info( 'AutomationDailySweepJob: queued class_under_enrolled rows', [ 'count' => $queued ] );
		}
	}

	/**
	 * Whether any class has this automation switched On in its own editor
	 * (per-class override, `gg_class_notif_{type}_enabled` = '1').
	 */
	private function any_class_switched_on( string $type ): bool {
		$ids = get_posts( [
			'post_type'        => 'ggrove_class',
			'post_status'      => 'any',
			'fields'           => 'ids',
			'numberposts'      => 1,
			'no_found_rows'    => true,
			// suppress_filters: get_posts() defaults to true — internal ID lookup.
			'meta_key'         => 'gg_class_notif_' . $type . '_enabled', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- daily cron, LIMIT 1.
			'meta_value'       => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- daily cron, LIMIT 1.
		] );

		return [] !== $ids;
	}

	/**
	 * Lazy-populates gg_clients.first_booking_at from the earliest
	 * confirmed/attended booking on file. Touches only NULL rows so
	 * subsequent runs are O(0) once every existing client has been
	 * populated. Bookings created after this column was added get
	 * populated by AttendanceListener at attendance-marked-attended
	 * time — this sweep is purely the historical backfill.
	 */
	private function backfill_first_booking_at(): void {
		global $wpdb;

		$wpdb->query( $wpdb->prepare(
			"UPDATE %i c
			 SET c.first_booking_at = (
			     SELECT MIN(b.created_at)
			     FROM %i b
			     WHERE b.client_id = c.id
			       AND b.status IN ('confirmed', 'attended')
			 )
			 WHERE c.first_booking_at IS NULL", DbTables::clients(), DbTables::bookings() ));
	}

	/**
	 * Schedules a birthday_greeting row for each client whose birthday is
	 * today (day mode) or falls in the current month (month mode, 1.178.0 —
	 * docs/birthday-month-spec.md). Both modes share one idempotency key per
	 * client per YEAR, so a client is greeted once a year whichever mode
	 * queued it, and switching modes mid-year never double-sends. Month mode
	 * re-checks every day, which is how a client who adds their month on the
	 * 14th is still greeted that month.
	 */
	private function sweep_birthday_greetings(): void {
		global $wpdb;

		$type = AutomationType::BIRTHDAY_GREETING;
		if ( ! AutomationConfig::is_enabled( $type ) ) {
			return;
		}

		// "Today" / "this month" are the STUDIO's, bound from PHP — MySQL's
		// CURDATE() runs in the server zone (usually UTC), which for a studio
		// in the Americas is already tomorrow every evening.
		if ( BirthdayMonth::is_month_mode() ) {
			// Effective month = BirthdayMonth::EFFECTIVE_MONTH_SQL, spelled out
			// so the query stays one literal (a parity test pins the two).
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id
					 FROM %i
					 WHERE COALESCE( birth_month, MONTH( COALESCE( birthday, date_of_birth ) ) ) = %d",
					DbTables::clients(),
					BirthdayMonth::current_month()
				)
			);
		} else {
			// COALESCE both date columns: `birthday` is what the client
			// dashboard / admin profile / REST write, `date_of_birth` is the
			// base column populated by household dependents and migrations.
			// Matching only date_of_birth (the pre-1.68.0 behaviour) silently
			// skipped every client who typed their own birthday into their
			// profile. DATE_FORMAT's %m / %d are %%-escaped for prepare().
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id
					 FROM %i
					 WHERE COALESCE( birthday, date_of_birth ) IS NOT NULL
					   AND DATE_FORMAT( COALESCE( birthday, date_of_birth ), '%%m-%%d' ) = %s",
					DbTables::clients(),
					DateTimeHelper::site_local_date( 'm-d' )
				)
			);
		}

		if ( empty( $rows ) ) {
			return;
		}

		$year   = (int) DateTimeHelper::site_local_date( 'Y' );
		$queued = 0;

		foreach ( $rows as $row ) {
			$client_id = (int) ( $row->id ?? 0 );
			if ( $client_id <= 0 ) {
				continue;
			}

			$id = AutomationScheduler::schedule(
				$type,
				'now',
				[
					'client_id'       => $client_id,
					'related_id'      => $client_id,
					'related_type'    => 'client',
					'idempotency_key' => $type . ':client_' . $client_id . ':' . $year,
				]
			);
			if ( $id > 0 ) {
				++$queued;
			}
		}

		if ( $queued > 0 ) {
			Logger::info( 'AutomationDailySweepJob: queued birthday_greeting rows', [ 'count' => $queued ] );
		}
	}

	/**
	 * Schedules a booking_anniversary row for each client whose
	 * first_booking_at lands exactly N whole years before today.
	 * Default N=1 — studios typically only want the 1-year mark.
	 *
	 * Idempotency key uses the anniversary year so a client gets one
	 * greeting per year-mark, never two.
	 */
	private function sweep_booking_anniversaries(): void {
		global $wpdb;

		$type = AutomationType::BOOKING_ANNIVERSARY;
		if ( ! AutomationConfig::is_enabled( $type ) ) {
			return;
		}

		// Default: 1-year anniversary. Studios can override via setting.
		$years = (int) \GatherGrove\Booking\Admin\Settings\SettingsManager::get(
			'automations.booking_anniversary.delay',
			1
		);
		if ( $years <= 0 ) {
			$years = 1;
		}

		// Site-local today, bound as a string — see sweep_birthday_greetings.
		$today = DateTimeHelper::site_local_date( 'Y-m-d' );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id
				 FROM %i
				 WHERE first_booking_at IS NOT NULL
				   AND DATE( first_booking_at ) = DATE_SUB( %s, INTERVAL %d YEAR )",
				DbTables::clients(),
				$today,
				$years
			)
		);

		if ( empty( $rows ) ) {
			return;
		}

		$current_year = (int) DateTimeHelper::site_local_date( 'Y' );
		$queued       = 0;

		foreach ( $rows as $row ) {
			$client_id = (int) ( $row->id ?? 0 );
			if ( $client_id <= 0 ) {
				continue;
			}

			$id = AutomationScheduler::schedule(
				$type,
				'now',
				[
					'client_id'       => $client_id,
					'related_id'      => $client_id,
					'related_type'    => 'client',
					'idempotency_key' => $type . ':client_' . $client_id . ':' . $current_year,
					'payload'         => [ 'years' => $years ],
				]
			);
			if ( $id > 0 ) {
				++$queued;
			}
		}

		if ( $queued > 0 ) {
			Logger::info( 'AutomationDailySweepJob: queued booking_anniversary rows', [ 'count' => $queued ] );
		}
	}

	/**
	 * Whether the reminder should wait a day so it does not land with the
	 * notice (one email per payer per day, decided 2026-09-28): the notice is
	 * on, today is inside its window, and it has not been queued yet — so it
	 * is about to be, this same morning. Pure.
	 */
	public static function due_soon_waits( bool $notice_enabled, bool $notice_window_open, bool $notice_queued ): bool {
		return $notice_enabled && $notice_window_open && ! $notice_queued;
	}

	/**
	 * Schedules waitlist_expiry_reminder rows for waitlist entries still
	 * `status='waiting'` (never promoted) on a session starting within
	 * the configured window (default 48h). Idempotency key is per-row
	 * so the same waitlist entry only ever gets one nudge.
	 */
	private function sweep_waitlist_expiry_reminder(): void {
		global $wpdb;

		$type = AutomationType::WAITLIST_EXPIRY_REMINDER;
		if ( ! AutomationConfig::is_enabled( $type ) ) {
			return;
		}

		$resolved = AutomationConfig::resolve( $type );
		$hours    = is_int( $resolved['delay'] ?? null ) && $resolved['delay'] > 0
			? (int) $resolved['delay']
			: 48;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT w.id, w.client_id
				 FROM %i w
				 JOIN %i s ON s.id = w.session_id
				 WHERE w.status = 'waiting'
				   AND s.status = 'scheduled'
				   AND s.start_datetime > UTC_TIMESTAMP()
				   AND s.start_datetime < DATE_ADD( UTC_TIMESTAMP(), INTERVAL %d HOUR )",
				DbTables::waitlist(),
				DbTables::sessions(),
				$hours
			)
		);

		if ( empty( $rows ) ) {
			return;
		}

		$queued = 0;

		foreach ( $rows as $row ) {
			$waitlist_id = (int) ( $row->id ?? 0 );
			if ( $waitlist_id <= 0 ) {
				continue;
			}

			$id = AutomationScheduler::schedule(
				$type,
				'now',
				[
					'client_id'       => ! empty( $row->client_id ) ? (int) $row->client_id : null,
					'related_id'      => $waitlist_id,
					'related_type'    => 'waitlist',
					'idempotency_key' => $type . ':waitlist_' . $waitlist_id,
				]
			);

			if ( $id > 0 ) {
				++$queued;
			}
		}

		if ( $queued > 0 ) {
			Logger::info( 'AutomationDailySweepJob: queued waitlist_expiry_reminder rows', [ 'count' => $queued ] );
		}
	}
}
