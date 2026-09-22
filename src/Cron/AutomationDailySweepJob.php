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
 *   - sweep_pre_class_roster       (instructor-bound, scheduled at start - delay)
 *   - sweep_class_under_enrolled  (admin-bound, immediate when below floor)
 *
 * Phase 1.5 handlers:
 *   - backfill_first_booking_at    (one-time per client; idempotent)
 *   - sweep_birthday_greetings     (clients whose date_of_birth = today)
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

		Logger::info( 'AutomationDailySweepJob: finished.' );
	}

	/**
	 * Schedules a pre_class_roster row for each upcoming session in the
	 * next 26 hours that does not already have one.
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
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, class_id, start_datetime
			 FROM %i
			 WHERE status = 'scheduled'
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

			$id = AutomationScheduler::schedule(
				$type,
				$when,
				[
					'related_id'      => $session_id,
					'related_type'    => 'session',
					'idempotency_key' => $type . ':session_' . $session_id,
				]
			);

			if ( $id > 0 ) {
				++$queued;
			}
		}

		if ( $queued > 0 ) {
			Logger::info( 'AutomationDailySweepJob: queued pre_class_roster rows', [ 'count' => $queued ] );
		}
	}

	/**
	 * Fires immediate class_under_enrolled_alert for each upcoming session
	 * within the configured window whose confirmed-booking count is below
	 * the configured floor and which does not already have an alert row.
	 *
	 * Settings:
	 *   automations.class_under_enrolled_alert.delay         (hours, default 24)
	 *   automations.class_under_enrolled_alert.min_bookings  (default 3)
	 */
	private function sweep_class_under_enrolled(): void {
		global $wpdb;

		$type = AutomationType::CLASS_UNDER_ENROLLED_ALERT;
		if ( ! AutomationConfig::is_enabled( $type ) ) {
			return;
		}

		$resolved = AutomationConfig::resolve( $type );
		$hours    = is_int( $resolved['delay'] ?? null ) && $resolved['delay'] > 0
			? (int) $resolved['delay']
			: 24;
		$threshold = (int) ( $resolved['extras']['min_bookings'] ?? 3 );
		// Allow a per-row stored override on top.
		$override = (int) \GatherGrove\Booking\Admin\Settings\SettingsManager::get(
			'automations.class_under_enrolled_alert.min_bookings',
			$threshold
		);
		if ( $override > 0 ) {
			$threshold = $override;
		}
		if ( $threshold <= 0 ) {
			$threshold = 3;
		}

		// One query: upcoming sessions within window that have fewer than
		// $threshold confirmed bookings.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT s.id,
				        ( SELECT COUNT(*)
				          FROM %i b
				          WHERE b.session_id = s.id
				            AND b.status = 'confirmed' ) AS booked
				 FROM %i s
				 WHERE s.status = 'scheduled'
				   AND s.start_datetime > UTC_TIMESTAMP()
				   AND s.start_datetime < DATE_ADD( UTC_TIMESTAMP(), INTERVAL %d HOUR )
				 HAVING booked < %d",
				DbTables::bookings(),
				DbTables::sessions(),
				$hours,
				$threshold
			)
		);

		if ( empty( $rows ) ) {
			return;
		}

		$queued = 0;
		foreach ( $rows as $row ) {
			$session_id = (int) ( $row->id ?? 0 );
			if ( $session_id <= 0 ) {
				continue;
			}

			$id = AutomationScheduler::schedule(
				$type,
				'now',
				[
					'related_id'      => $session_id,
					'related_type'    => 'session',
					'idempotency_key' => $type . ':session_' . $session_id,
					'payload'         => [ 'min_bookings' => $threshold ],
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
	 * Schedules a birthday_greeting row for each client whose
	 * date_of_birth matches today's month/day. Idempotency key includes
	 * the year so the same client can be greeted again next year but
	 * never twice in the same year.
	 */
	private function sweep_birthday_greetings(): void {
		global $wpdb;

		$type = AutomationType::BIRTHDAY_GREETING;
		if ( ! AutomationConfig::is_enabled( $type ) ) {
			return;
		}

		// COALESCE both birthday columns: `birthday` is what the client
		// dashboard / admin profile / REST write, `date_of_birth` is the base
		// column populated by household dependents and migrations. Matching
		// only date_of_birth (the pre-1.68.0 behaviour) silently skipped every
		// client who typed their own birthday into their profile.
		// DATE_FORMAT's %m / %d are literal MySQL format specifiers, %%-escaped
		// for prepare(); the only placeholder is the table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id
				 FROM %i
				 WHERE COALESCE( birthday, date_of_birth ) IS NOT NULL
				   AND DATE_FORMAT( COALESCE( birthday, date_of_birth ), '%%m-%%d' ) = DATE_FORMAT( CURDATE(), '%%m-%%d' )",
				DbTables::clients()
			)
		);

		if ( empty( $rows ) ) {
			return;
		}

		$year   = (int) gmdate( 'Y' );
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

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id
				 FROM %i
				 WHERE first_booking_at IS NOT NULL
				   AND DATE( first_booking_at ) = DATE_SUB( CURDATE(), INTERVAL %d YEAR )",
				DbTables::clients(),
				$years
			)
		);

		if ( empty( $rows ) ) {
			return;
		}

		$current_year = (int) gmdate( 'Y' );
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
