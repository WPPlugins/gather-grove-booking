<?php
/**
 * Pre-generates sessions up to the configured horizon (default: 180 days).
 *
 * Runs daily via WP-Cron (gather_grove_generate_sessions) and also on a
 * twice-daily horizon-extension hook (gather_grove_extend_session_horizon).
 *
 * For each active ggrove_class the generator:
 *  1. Reads the class's recurrence rule, capacity, instructor, and location.
 *  2. Finds the furthest-future existing session for that class.
 *  3. Generates new gg_sessions rows from that point out to NOW + HORIZON_DAYS.
 *  4. Fires gather_grove_session_generated after each INSERT.
 *
 * All datetimes are stored as UTC via DateTimeHelper.
 * All SQL uses $wpdb->prepare() — no raw string interpolation.
 *
 * See CLAUDE.md § Session Generation for the authoritative algorithm spec.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Cron;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\DemoMode;
use GatherGrove\Booking\Services\OnlineRoom\OnlineLinkResolver;
use GatherGrove\Booking\Services\RoomConflictChecker;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\Logger;
use GatherGrove\Booking\Utilities\ScheduleBlock;
use GatherGrove\Booking\Utilities\ScheduleBlocks;
use GatherGrove\Booking\Utilities\Uuid;

final class SessionGenerator {

	/**
	 * True while generate() / extend_horizon() are walking their class batch,
	 * so the once-per-run announcement below is held until the batch ends
	 * rather than firing per class.
	 */
	private bool $in_batch = false;

	/**
	 * Number of days ahead to generate sessions.
	 * Matches CLAUDE.md default; can be overridden per class via meta.
	 */
	public const HORIZON_DAYS = 180;

	/**
	 * Maximum number of active classes to process in a single cron run.
	 * Prevents timeouts on large installations.
	 */
	public const BATCH_SIZE = 50;

	// -------------------------------------------------------------------------
	// Public entry points
	// -------------------------------------------------------------------------

	/**
	 * Main entry point called by the daily cron hook gather_grove_generate_sessions.
	 *
	 * Processes up to BATCH_SIZE active classes per run.  If more classes exist
	 * than BATCH_SIZE, the next daily run will pick up the remainder because
	 * we order by the least-recently-updated first.
	 *
	 * @return void
	 */
	public function generate(): void {
		Logger::info( 'SessionGenerator::generate() started.' );

		$total_inserted = 0;
		$classes        = $this->get_active_classes( self::BATCH_SIZE );

		if ( empty( $classes ) ) {
			Logger::info( 'SessionGenerator: no active classes found, nothing to generate.' );
			return;
		}

		$this->in_batch = true;
		foreach ( $classes as $class_id ) {
			$inserted        = $this->generate_for_class( $class_id );
			$total_inserted += $inserted;
		}
		$this->in_batch = false;
		$this->announce_generated( $total_inserted );

		Logger::info(
			'SessionGenerator::generate() completed.',
			[
				'classes_processed' => count( $classes ),
				'sessions_created'  => $total_inserted,
			]
		);
	}

	/**
	 * Generates sessions for a single class up to its configured horizon.
	 *
	 * This is the core generation unit.  Called both from generate() and
	 * extend_horizon(), and also publicly accessible for admin "generate now"
	 * actions.
	 *
	 * @param int $class_id   The ggrove_class post ID.
	 * @param int $extra_days Additional days to add to the horizon window.
	 *                        Used by extend_horizon() to provide breathing room
	 *                        so classes with tight horizons never miss their next
	 *                        occurrence between cron runs.
	 *
	 * @return int Number of new sessions inserted.
	 */
	public function generate_for_class( int $class_id, int $extra_days = 0 ): int {
		// ------------------------------------------------------------------
		// Step a: Load class-level meta. Each block falls back to these
		// defaults whenever its corresponding override is null.
		// ------------------------------------------------------------------
		$status                 = get_post_meta( $class_id, 'gg_class_status', true );
		$default_capacity       = absint( get_post_meta( $class_id, 'gg_class_capacity', true ) );
		$default_instructor_id  = absint( get_post_meta( $class_id, 'gg_class_instructor_id', true ) );
		$default_location_id    = absint( get_post_meta( $class_id, 'gg_class_location_id', true ) );
		// Room: optional at every level (rule 122). 0 here flows through to
		// `room_id = NULL` at INSERT for every block that doesn't override.
		$default_room_id        = absint( get_post_meta( $class_id, 'gg_class_room_id', true ) );
		$horizon_override       = absint( get_post_meta( $class_id, 'gg_class_session_horizon', true ) );
		$horizon_days           = max( 30, $horizon_override > 0 ? $horizon_override : self::HORIZON_DAYS );
		$default_start_date     = (string) get_post_meta( $class_id, 'gg_class_start_date', true );

		// ------------------------------------------------------------------
		// Step b: Guard — skip paused / archived classes.
		// ------------------------------------------------------------------
		if ( 'active' !== $status ) {
			Logger::debug(
				'SessionGenerator: skipping class — not active.',
				[ 'class_id' => $class_id, 'status' => $status ]
			);
			return 0;
		}

		// ------------------------------------------------------------------
		// Step b-1: Branch on class mode. Enrollment classes generate exactly
		// total_sessions occurrences from a single course recurrence (no
		// schedule blocks); drop-in classes use the block loop below.
		// ------------------------------------------------------------------
		$class_mode = (string) get_post_meta( $class_id, 'gg_class_mode', true );
		if ( 'enrollment' === $class_mode ) {
			$inserted = $this->generate_for_enrollment_class(
				$class_id,
				$default_instructor_id,
				$default_location_id,
				$default_room_id,
				$default_capacity
			);
			$this->announce_generated( $inserted );

			return $inserted;
		}

		// ------------------------------------------------------------------
		// Step c: Load schedule blocks. Bad JSON → log and skip the whole
		// class. Empty → no recurrence configured yet.
		// ------------------------------------------------------------------
		try {
			$blocks = ScheduleBlocks::from_post( $class_id );
		} catch ( \InvalidArgumentException $e ) {
			Logger::error(
				'SessionGenerator: invalid schedule blocks, skipping class.',
				[
					'class_id' => $class_id,
					'error'    => $e->getMessage(),
				]
			);
			return 0;
		}

		if ( empty( $blocks ) ) {
			Logger::debug(
				'SessionGenerator: skipping class — no schedule blocks.',
				[ 'class_id' => $class_id ]
			);
			return 0;
		}

		// ------------------------------------------------------------------
		// Step d: Iterate blocks. Each block resolves its own instructor /
		// location / capacity (with class-level fallback) and gets its own
		// MAX(start_datetime) anchor so the per-block horizon is independent.
		// ------------------------------------------------------------------
		$total_inserted = 0;

		foreach ( $blocks as $block ) {
			$total_inserted += $this->generate_for_block(
				$class_id,
				$block,
				$default_instructor_id,
				$default_location_id,
				$default_room_id,
				$default_capacity,
				$default_start_date,
				$horizon_days,
				$extra_days
			);
		}

		Logger::info(
			'SessionGenerator: generate_for_class() completed.',
			[
				'class_id'        => $class_id,
				'blocks_processed' => count( $blocks ),
				'sessions_created' => $total_inserted,
			]
		);

		$this->announce_generated( $total_inserted );

		return $total_inserted;
	}

	/**
	 * Fires `gather_grove_sessions_generated` ONCE per generation run.
	 *
	 * The per-row `gather_grove_session_generated` action still fires for
	 * every INSERT and must — the co-instructor seeding and the ecosystem
	 * bridge are genuinely per session. What this collapses is the work that
	 * is per RUN: the schedule transient flush (four range-DELETEs on
	 * wp_options) used to hang off the per-row action, so a nightly run that
	 * created 400 sessions issued 1,600 deletes to empty a cache that was
	 * already empty after the first one.
	 *
	 * Held while a batch (generate / extend_horizon) is in flight and fired
	 * by the batch when it ends; fired directly for a single-class call
	 * (admin "generate now", class save).
	 *
	 * @param int $sessions_created Rows inserted by the run; 0 fires nothing.
	 */
	private function announce_generated( int $sessions_created ): void {
		if ( $this->in_batch || $sessions_created <= 0 ) {
			return;
		}

		/**
		 * Fires once after a generation run has inserted its sessions.
		 *
		 * @param int $sessions_created Number of sessions inserted by the run.
		 */
		do_action( 'gather_grove_sessions_generated', $sessions_created );
	}

	/**
	 * Per-block generation engine.
	 *
	 * The MAX(start_datetime) anchor is scoped to (class_id, schedule_block_id)
	 * so each block's horizon advances independently — adding a new block to
	 * an existing class never disturbs the older block's session stream.
	 *
	 * @return int Number of new sessions inserted for this block.
	 */
	private function generate_for_block(
		int $class_id,
		ScheduleBlock $block,
		int $default_instructor_id,
		int $default_location_id,
		int $default_room_id,
		int $default_capacity,
		string $default_start_date,
		int $horizon_days,
		int $extra_days
	): int {
		global $wpdb;

		$instructor_id = $block->resolved_instructor_id( $default_instructor_id );
		$location_id   = $block->resolved_location_id( $default_location_id );
		// Resolved room may be 0 — that's a valid "no room assigned" state
		// per rule 122 and is converted to SQL NULL at INSERT below.
		$room_id       = $block->resolved_room_id( $default_room_id );
		$capacity      = $block->resolved_capacity( $default_capacity );
		$start_date    = $block->resolved_start_date( $default_start_date );
		$rule          = $block->get_rule();
		$block_id      = $block->get_id();

		// Skip if the resolved instructor or location is unset. Class-level
		// guard rails: a fresh block with no override needs the class to have
		// configured defaults.
		if ( 0 === $instructor_id || 0 === $location_id ) {
			Logger::error(
				'SessionGenerator: skipping block — unresolved instructor_id or location_id.',
				[
					'class_id'      => $class_id,
					'block_id'      => $block_id,
					'instructor_id' => $instructor_id,
					'location_id'   => $location_id,
				]
			);
			return 0;
		}

		// Per-block MAX anchor (rules 14 + 172). 'cancelled' COUNTS: a
		// cancelled last date used to drop out of the anchor, so the next run
		// started from the date before it and re-inserted it as scheduled —
		// the class the studio had just cancelled came back. 'archived' stays
		// out: trashed-and-restored sessions must not anchor regeneration.
		$max_start = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT MAX(start_datetime) FROM %i
				 WHERE class_id = %d
				   AND schedule_block_id = %s
				   AND status IN ( 'scheduled', 'completed', 'postponed', 'cancelled' )",
				DbTables::sessions(),
				$class_id,
				$block_id
			)
		);

		$now = DateTimeHelper::now_utc();

		// byhour/byminute AND the start date are read in the resolved
		// location's timezone.
		$tz_string = self::location_timezone( $location_id );

		// The on-week anchor of an every-other-week block (audit 2026-11 H3):
		// its own last session, so a later pass carries on from the dates the
		// block already has; a block with no sessions yet starts the week of
		// its start date.
		$biweekly_anchor = ! empty( $max_start )
			? self::local_date( (string) $max_start, $tz_string )
			: $start_date;

		if ( ! empty( $max_start ) ) {
			try {
				$from = DateTimeHelper::add_days(
					DateTimeHelper::from_db( $max_start ),
					1
				)->setTime( 0, 0, 0 );
			} catch ( \RuntimeException $e ) {
				Logger::error(
					'SessionGenerator: could not parse max start_datetime; regenerating from now.',
					[
						'class_id'  => $class_id,
						'block_id'  => $block_id,
						'max_start' => $max_start,
						'error'     => $e->getMessage(),
					]
				);
				$from = $now->setTime( 0, 0, 0 );
			}
		} elseif ( '' !== $start_date ) {
			// LOCAL midnight of the start date (audit 2026-11 H2). It was UTC
			// midnight, which in a zone ahead of UTC is mid-morning: a class
			// earlier in the day than the offset (9:00 in Sydney) fell before
			// the window, so a one-off workshop was never generated and a
			// recurring block silently lost its first date.
			$from = self::local_midnight( $start_date, $tz_string ) ?? $now->setTime( 0, 0, 0 );
		} else {
			$from = $now->setTime( 0, 0, 0 );
		}

		// Warn if horizon is shorter than the recurrence interval.
		$min_sensible_map = [
			'DAILY'         => 7,
			'WEEKLY'        => 14,
			'BIWEEKLY'      => 21,
			'MONTHLY'       => 45,
			'MONTHLY_BYDAY' => 45,
		];

		$freq = $rule->get_freq();

		if ( isset( $min_sensible_map[ $freq ] ) && $horizon_days < $min_sensible_map[ $freq ] ) {
			Logger::warning(
				'SessionGenerator: horizon may be too short for recurrence frequency.',
				[
					'class_id'     => $class_id,
					'block_id'     => $block_id,
					'freq'         => $freq,
					'horizon_days' => $horizon_days,
					'recommended'  => $min_sensible_map[ $freq ],
				]
			);
		}

		// ONCE events get a 2-year cap so a workshop scheduled months out
		// generates without bumping the per-class horizon.
		if ( 'ONCE' === $freq ) {
			$until = DateTimeHelper::add_days( $now, 730 )->setTime( 23, 59, 59 );
		} else {
			$until = DateTimeHelper::add_days( $now, $horizon_days + $extra_days )->setTime( 23, 59, 59 );
		}

		if ( $from >= $until ) {
			Logger::debug(
				'SessionGenerator: block already generated to horizon, skipping.',
				[
					'class_id' => $class_id,
					'block_id' => $block_id,
					'from'     => DateTimeHelper::format_for_db( $from ),
				]
			);
			return 0;
		}

		$occurrences = $rule->get_occurrences( $from, $until, $start_date, $tz_string, $biweekly_anchor );

		if ( empty( $occurrences ) ) {
			Logger::debug(
				'SessionGenerator: recurrence rule produced zero occurrences.',
				[
					'class_id' => $class_id,
					'block_id' => $block_id,
					'from'     => DateTimeHelper::format_for_db( $from ),
					'until'    => DateTimeHelper::format_for_db( $until ),
				]
			);
			return 0;
		}

		// Rule 172: never re-create a slot this class already has (in ANY
		// status but archived — a cancelled date stays cancelled, even when
		// another block or a re-saved block produced it), and never create
		// one that has already started (a past ONCE / start-date block used
		// to re-insert its date on every run).
		$occurrences = self::fresh_occurrences(
			$occurrences,
			$this->taken_starts( $class_id, DateTimeHelper::format_for_db( $from ) ),
			$now
		);

		// Insert each occurrence. Rows with is_overridden = 1 are never
		// touched by the generator. Because this method only INSERTs new rows
		// and never UPDATEs existing ones, overrides are preserved across all
		// generation passes.
		$inserted             = 0;
		$now_for_db           = DateTimeHelper::format_for_db( $now );
		// Same demo flag for every row of this pass (rule 195).
		$is_demo = self::demo_flag_for_class( $class_id );
		// Online link for every row of this pass: class link > facilitator's
		// regular room > location default (OnlineLinkResolver). Same value
		// for the whole pass — class, instructor and location are fixed here.
		$online_link = OnlineLinkResolver::for_new_class_session( $class_id, $instructor_id, $location_id );

		foreach ( $occurrences as $start_dt ) {
			$end_dt = DateTimeHelper::add_minutes( $start_dt, $rule->get_duration_minutes() );

			// Room-conflict pre-check (Stage 4 of Phase 3 Rooms). Per rule
			// 123 the generator LOGS conflicts but still INSERTs the row —
			// silent skipping would leave gaps in the schedule that studios
			// can't explain. NULL room_ids never conflict (rule 122) so
			// $room_id <= 0 short-circuits inside the checker.
			if ( $room_id > 0 ) {
				$conflicts = RoomConflictChecker::check_conflict(
					$room_id,
					DateTimeHelper::format_for_db( $start_dt ),
					DateTimeHelper::format_for_db( $end_dt )
				);
				if ( ! empty( $conflicts ) ) {
					Logger::warning(
						'SessionGenerator: room conflict detected at INSERT.',
						[
							'class_id'      => $class_id,
							'block_id'      => $block_id,
							'room_id'       => $room_id,
							'start_dt'      => DateTimeHelper::format_for_db( $start_dt ),
							'end_dt'        => DateTimeHelper::format_for_db( $end_dt ),
							'conflict_ids'  => array_map(
								static fn( $r ): int => (int) $r->id,
								$conflicts
							),
						]
					);
				}
			}

			// $wpdb->insert() with room_id => null writes SQL NULL when the
			// format slot is %d AND the value is literal PHP null. We pass
			// 0 → null here so a class with no room configured produces the
			// canonical NULL state (rule 122).
			$result = $wpdb->insert(
				DbTables::sessions(),
				[
					'uuid'               => Uuid::generate(),
					'class_id'           => $class_id,
					'instructor_id'      => $instructor_id,
					'location_id'        => $location_id,
					'room_id'            => $room_id > 0 ? $room_id : null,
					'start_datetime'     => DateTimeHelper::format_for_db( $start_dt ),
					'end_datetime'       => DateTimeHelper::format_for_db( $end_dt ),
					'capacity'           => $capacity,
					'seats_taken'        => 0,
					'status'             => 'scheduled',
					'is_substitute'      => 0,
					'is_demo'            => $is_demo,
					'virtual_url'        => $online_link['url'],
					'virtual_url_source' => $online_link['source'],
					'schedule_block_id'  => $block_id,
					'created_at'         => $now_for_db,
					'updated_at'         => $now_for_db,
				],
				[ '%s', '%d', '%d', '%d', '%d', '%s', '%s', '%d', '%d', '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%s' ]
			);

			if ( false === $result ) {
				Logger::error(
					'SessionGenerator: failed to insert session.',
					[
						'class_id'       => $class_id,
						'block_id'       => $block_id,
						'start_datetime' => DateTimeHelper::format_for_db( $start_dt ),
						'db_error'       => $wpdb->last_error,
					]
				);
				continue;
			}

			$session_id = (int) $wpdb->insert_id;
			++$inserted;

			/**
			 * Fires after a new session row is successfully inserted.
			 *
			 * @param int $session_id The newly created session ID.
			 * @param int $class_id   The parent class ID.
			 */
			do_action( 'gather_grove_session_generated', $session_id, $class_id );
		}

		return $inserted;
	}

	/**
	 * Enrollment-class generation engine.
	 *
	 * Generates exactly `gg_class_total_sessions` rows starting from
	 * `gg_class_course_start_date`, advancing through the
	 * `gg_class_course_recurrence` rule until N sessions exist. Idempotent:
	 * re-runs that find the count already at N return zero.
	 *
	 * Sessions are tagged with schedule_block_id='course' so the existing
	 * block-aware apply-scope SQL and SessionsPage filter work uniformly
	 * across drop-in and enrollment classes.
	 *
	 * @return int Number of new sessions inserted.
	 */
	private function generate_for_enrollment_class(
		int $class_id,
		int $instructor_id,
		int $location_id,
		int $room_id,
		int $capacity
	): int {
		global $wpdb;

		// ------------------------------------------------------------------
		// Branch on schedule style. 'custom' courses skip the rrule path
		// entirely and walk an explicit per-session date list (rule 109
		// custom-dates extension).
		// ------------------------------------------------------------------
		$schedule_style = (string) get_post_meta( $class_id, 'gg_class_course_schedule_style', true );
		if ( 'custom' === $schedule_style ) {
			return $this->generate_for_enrollment_custom_dates(
				$class_id,
				$instructor_id,
				$location_id,
				$room_id,
				$capacity
			);
		}

		// ------------------------------------------------------------------
		// Course meta.
		// ------------------------------------------------------------------
		$total_sessions   = absint( get_post_meta( $class_id, 'gg_class_total_sessions', true ) );
		$course_start_raw = (string) get_post_meta( $class_id, 'gg_class_course_start_date', true );
		$rule_json        = (string) get_post_meta( $class_id, 'gg_class_course_recurrence', true );

		if ( $total_sessions < 1 || '' === $course_start_raw || '' === $rule_json ) {
			Logger::debug(
				'SessionGenerator: enrollment class missing required meta — skipping.',
				[ 'class_id' => $class_id, 'total' => $total_sessions, 'start' => $course_start_raw ]
			);
			return 0;
		}

		if ( 0 === $instructor_id || 0 === $location_id ) {
			Logger::error(
				'SessionGenerator: enrollment class missing instructor or location.',
				[ 'class_id' => $class_id, 'instructor' => $instructor_id, 'location' => $location_id ]
			);
			return 0;
		}

		try {
			$rule = \GatherGrove\Booking\Utilities\RecurrenceRule::from_json( $rule_json );
		} catch ( \InvalidArgumentException $e ) {
			Logger::error(
				'SessionGenerator: invalid course recurrence — skipping.',
				[ 'class_id' => $class_id, 'error' => $e->getMessage() ]
			);
			return 0;
		}

		// ------------------------------------------------------------------
		// Idempotency: skip when N sessions already exist. A cancelled date
		// COUNTS (rule 172) — it is one of the course's N, not a gap to
		// refill; counting only live rows made the next run append a make-up
		// date nobody was booked into (or, for the last date, re-create the
		// cancelled one).
		// ------------------------------------------------------------------
		$existing = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				 WHERE class_id = %d
				   AND schedule_block_id = %s
				   AND status IN ( 'scheduled', 'completed', 'postponed', 'cancelled' )",
				DbTables::sessions(),
				$class_id,
				'course'
			)
		);

		$needed = $total_sessions - $existing;
		if ( $needed <= 0 ) {
			Logger::debug(
				'SessionGenerator: enrollment class already at total_sessions, nothing to do.',
				[ 'class_id' => $class_id, 'total' => $total_sessions, 'existing' => $existing ]
			);
			return 0;
		}

		// ------------------------------------------------------------------
		// Generation window (rule 172). The course's dates are the FIRST N
		// occurrences of its rule from course_start_date — a fixed list, so a
		// re-run can only fill a canonical date that is missing, never walk
		// past the end. Each candidate is kept only when it is later than
		// the latest session on file in ANY status but archived (so a date
		// moved earlier by hand is not re-created), is not already taken, and
		// has not started yet.
		// ------------------------------------------------------------------
		$utc       = new \DateTimeZone( 'UTC' );
		$max_start = (string) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT MAX(start_datetime) FROM %i
				 WHERE class_id = %d
				   AND schedule_block_id = %s
				   AND status IN ( 'scheduled', 'completed', 'postponed', 'cancelled' )",
				DbTables::sessions(),
				$class_id,
				'course'
			)
		);

		$tz_string = self::location_timezone( $location_id );

		// LOCAL midnight of the course start date (audit 2026-11 H2): from UTC
		// midnight a morning course in a zone ahead of UTC lost its first date
		// and ran a week late.
		$from  = self::local_midnight( $course_start_raw, $tz_string )
			?? ( new \DateTimeImmutable( $course_start_raw, $utc ) )->setTime( 0, 0, 0 );
		// Walk forward up to ~3 years. Caps the search window so a
		// misconfigured rule (e.g. WEEKLY with no byday) cannot loop forever.
		$until = DateTimeHelper::add_days( $from, 3 * 365 )->setTime( 23, 59, 59 );

		// An every-other-week course counts its fortnights from its LAST
		// session on file (audit 2026-11 H3), so a course generated before the
		// fix keeps the weeks it is on; a new one starts the week of its start
		// date.
		$biweekly_anchor = '' !== $max_start
			? self::local_date( $max_start, $tz_string )
			: $course_start_raw;

		$occurrences = $rule->get_occurrences( $from, $until, $course_start_raw, $tz_string, $biweekly_anchor );
		if ( empty( $occurrences ) ) {
			Logger::debug(
				'SessionGenerator: enrollment class produced zero occurrences in window.',
				[ 'class_id' => $class_id ]
			);
			return 0;
		}

		// The canonical N dates, then only those after the anchor.
		$occurrences = array_slice( $occurrences, 0, $total_sessions );
		if ( '' !== $max_start ) {
			$occurrences = array_values( array_filter(
				$occurrences,
				static fn( \DateTimeImmutable $o ): bool => DateTimeHelper::format_for_db( $o ) > $max_start
			) );
		}
		$occurrences = self::fresh_occurrences(
			$occurrences,
			$this->taken_starts( $class_id, DateTimeHelper::format_for_db( $from ) ),
			DateTimeHelper::now_utc()
		);
		$occurrences = array_slice( $occurrences, 0, $needed );

		// ------------------------------------------------------------------
		// Insert rows.
		// ------------------------------------------------------------------
		$inserted             = 0;
		$now                  = DateTimeHelper::now_utc();
		$now_for_db           = DateTimeHelper::format_for_db( $now );
		// Same demo flag for every row of this pass (rule 195).
		$is_demo = self::demo_flag_for_class( $class_id );
		// Online link for every row of this pass: class link > facilitator's
		// regular room > location default (OnlineLinkResolver). Same value
		// for the whole pass — class, instructor and location are fixed here.
		$online_link = OnlineLinkResolver::for_new_class_session( $class_id, $instructor_id, $location_id );

		foreach ( $occurrences as $start_dt ) {
			$end_dt = DateTimeHelper::add_minutes( $start_dt, $rule->get_duration_minutes() );

			// Same room-conflict pre-check as the drop-in block path (rule
			// 123). Enrollment courses inherit a single room from the class
			// default so the whole series is checked uniformly.
			if ( $room_id > 0 ) {
				$conflicts = RoomConflictChecker::check_conflict(
					$room_id,
					DateTimeHelper::format_for_db( $start_dt ),
					DateTimeHelper::format_for_db( $end_dt )
				);
				if ( ! empty( $conflicts ) ) {
					Logger::warning(
						'SessionGenerator: room conflict detected at enrollment INSERT.',
						[
							'class_id'     => $class_id,
							'room_id'      => $room_id,
							'start_dt'     => DateTimeHelper::format_for_db( $start_dt ),
							'end_dt'       => DateTimeHelper::format_for_db( $end_dt ),
							'conflict_ids' => array_map(
								static fn( $r ): int => (int) $r->id,
								$conflicts
							),
						]
					);
				}
			}

			$result = $wpdb->insert(
				DbTables::sessions(),
				[
					'uuid'               => Uuid::generate(),
					'class_id'           => $class_id,
					'instructor_id'      => $instructor_id,
					'location_id'        => $location_id,
					'room_id'            => $room_id > 0 ? $room_id : null,
					'start_datetime'     => DateTimeHelper::format_for_db( $start_dt ),
					'end_datetime'       => DateTimeHelper::format_for_db( $end_dt ),
					'capacity'           => $capacity,
					'seats_taken'        => 0,
					'status'             => 'scheduled',
					'is_substitute'      => 0,
					'is_demo'            => $is_demo,
					'virtual_url'        => $online_link['url'],
					'virtual_url_source' => $online_link['source'],
					'schedule_block_id'  => 'course',
					'created_at'         => $now_for_db,
					'updated_at'         => $now_for_db,
				],
				[ '%s', '%d', '%d', '%d', '%d', '%s', '%s', '%d', '%d', '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%s' ]
			);

			if ( false === $result ) {
				Logger::error(
					'SessionGenerator: failed to insert enrollment session.',
					[ 'class_id' => $class_id, 'db_error' => $wpdb->last_error ]
				);
				continue;
			}

			$session_id = (int) $wpdb->insert_id;
			++$inserted;

			do_action( 'gather_grove_session_generated', $session_id, $class_id );
		}

		Logger::info(
			'SessionGenerator: generate_for_enrollment_class() completed.',
			[
				'class_id'         => $class_id,
				'total_sessions'   => $total_sessions,
				'existing'         => $existing,
				'sessions_created' => $inserted,
			]
		);

		return $inserted;
	}

	/**
	 * Enrollment-class generation engine — Custom Dates branch.
	 *
	 * Walks the explicit `gg_class_course_custom_dates` JSON list and
	 * inserts one session per row, resolving per-row override fields
	 * against the passed-in class-level defaults. Rule 109 custom-dates
	 * extension.
	 *
	 * Per-row override semantics (matches schedule blocks, rule 106):
	 *   instructor_id / location_id / room_id of 0 → inherit class default.
	 *   Anything > 0 → use the row's override verbatim.
	 *
	 * Idempotency: each insert is gated by a SELECT for the exact
	 * (class_id, schedule_block_id='course', start_datetime) tuple, so
	 * re-runs after partial generation skip rows that already exist.
	 * Adding a new custom date to an existing course doesn't disturb the
	 * sessions already on file.
	 *
	 * Sessions are tagged with schedule_block_id='course' (same as the
	 * rrule branch) so apply-scope SQL and SessionsPage filters work
	 * uniformly across all enrollment generation paths.
	 *
	 * @return int Number of new sessions inserted.
	 */
	private function generate_for_enrollment_custom_dates(
		int $class_id,
		int $default_instructor_id,
		int $default_location_id,
		int $default_room_id,
		int $capacity
	): int {
		global $wpdb;

		$rows_json = (string) get_post_meta( $class_id, 'gg_class_course_custom_dates', true );
		$rows      = json_decode( $rows_json, true );
		if ( ! is_array( $rows ) || empty( $rows ) ) {
			Logger::debug(
				'SessionGenerator: enrollment custom-dates list empty or missing — skipping.',
				[ 'class_id' => $class_id ]
			);
			return 0;
		}

		$sessions   = DbTables::sessions();
		$utc        = new \DateTimeZone( 'UTC' );
		$inserted   = 0;
		$now        = DateTimeHelper::now_utc();
		$now_for_db = DateTimeHelper::format_for_db( $now );
		// Same demo flag for every row of this pass (rule 195).
		$is_demo = self::demo_flag_for_class( $class_id );

		// Pre-resolve site TZ as the universal fallback. Per-row TZ is
		// re-derived if the row overrides location and that override has
		// its own gg_location_timezone meta.
		$site_tz_string    = DateTimeHelper::get_site_timezone();
		$default_loc_tz    = $site_tz_string;
		if ( $default_location_id > 0 ) {
			$tz = (string) get_post_meta( $default_location_id, 'gg_location_timezone', true );
			if ( '' !== $tz ) {
				$default_loc_tz = $tz;
			}
		}

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$date       = (string) ( $row['date']       ?? '' );
			$start_time = (string) ( $row['start_time'] ?? '' );
			$end_time   = (string) ( $row['end_time']   ?? '' );
			if ( '' === $date || '' === $start_time || '' === $end_time ) {
				continue;
			}

			$instructor_id = (int) ( $row['instructor_id'] ?? 0 ) > 0
				? (int) $row['instructor_id']
				: $default_instructor_id;
			$location_id = (int) ( $row['location_id'] ?? 0 ) > 0
				? (int) $row['location_id']
				: $default_location_id;
			$room_id = (int) ( $row['room_id'] ?? 0 ) > 0
				? (int) $row['room_id']
				: $default_room_id;

			if ( 0 === $instructor_id || 0 === $location_id ) {
				Logger::error(
					'SessionGenerator: custom-date row missing instructor or location after resolution.',
					[
						'class_id'   => $class_id,
						'row_date'   => $date,
						'instructor' => $instructor_id,
						'location'   => $location_id,
					]
				);
				continue;
			}

			// Per-row TZ — use the resolved location's TZ. Falls back to
			// site TZ when the location has no explicit timezone meta.
			$tz_string = ( $location_id !== $default_location_id )
				? (string) get_post_meta( $location_id, 'gg_location_timezone', true )
				: $default_loc_tz;
			if ( '' === $tz_string ) {
				$tz_string = $site_tz_string;
			}

			try {
				$tz_obj  = new \DateTimeZone( $tz_string );
				$start_l = new \DateTimeImmutable( $date . ' ' . $start_time, $tz_obj );
				$end_l   = new \DateTimeImmutable( $date . ' ' . $end_time, $tz_obj );
				$start_u = $start_l->setTimezone( $utc )->format( 'Y-m-d H:i:s' );
				$end_u   = $end_l->setTimezone( $utc )->format( 'Y-m-d H:i:s' );
			} catch ( \Exception $e ) {
				Logger::error(
					'SessionGenerator: custom-date row TZ conversion failed.',
					[
						'class_id' => $class_id,
						'row_date' => $date,
						'tz'       => $tz_string,
						'error'    => $e->getMessage(),
					]
				);
				continue;
			}

			// Rule 172: never create a date that has already started — a
			// past custom date used to come back whenever its row was gone.
			if ( $start_u < $now_for_db ) {
				continue;
			}

			// Idempotency: skip if this class already has a session at this
			// exact start, in ANY status (a cancelled date stays cancelled)
			// and under any block id. Studios who edit a saved class to add
			// a new date won't double-insert existing sessions.
			$existing_id = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM %i
					 WHERE class_id = %d
					   AND start_datetime = %s
					 LIMIT 1",
					$sessions,
					$class_id,
					$start_u
				)
			);
			if ( $existing_id > 0 ) {
				continue;
			}

			// Room-conflict pre-check (rule 123). Matches the rrule branch
			// behaviour — logs the conflict but does NOT block the INSERT.
			// Save-time conflict detection (ClassMetaBox::detect_custom_date_conflicts)
			// is the studio-facing block; the generator is best-effort
			// from there. The override flag in ClassMetaBox is what
			// allowed knowingly-conflicting rows to land in the meta in
			// the first place, so re-blocking here would defeat the
			// override.
			if ( $room_id > 0 ) {
				$conflicts = RoomConflictChecker::check_conflict(
					$room_id,
					$start_u,
					$end_u
				);
				if ( ! empty( $conflicts ) ) {
					Logger::warning(
						'SessionGenerator: room conflict detected at custom-date INSERT.',
						[
							'class_id'     => $class_id,
							'room_id'      => $room_id,
							'start_u'      => $start_u,
							'end_u'        => $end_u,
							'conflict_ids' => array_map(
								static fn( $r ): int => (int) $r->id,
								$conflicts
							),
						]
					);
				}
			}

			// Online link: class link > facilitator's regular room > location
			// default (OnlineLinkResolver).
			$online_link = OnlineLinkResolver::for_new_class_session( $class_id, $instructor_id, $location_id );

			$result = $wpdb->insert(
				$sessions,
				[
					'uuid'               => Uuid::generate(),
					'class_id'           => $class_id,
					'instructor_id'      => $instructor_id,
					'location_id'        => $location_id,
					'room_id'            => $room_id > 0 ? $room_id : null,
					'start_datetime'     => $start_u,
					'end_datetime'       => $end_u,
					'capacity'           => $capacity,
					'seats_taken'        => 0,
					'status'             => 'scheduled',
					'is_substitute'      => 0,
					'is_demo'            => $is_demo,
					'virtual_url'        => $online_link['url'],
					'virtual_url_source' => $online_link['source'],
					'schedule_block_id'  => 'course',
					'created_at'         => $now_for_db,
					'updated_at'         => $now_for_db,
				],
				[ '%s', '%d', '%d', '%d', '%d', '%s', '%s', '%d', '%d', '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%s' ]
			);

			if ( false === $result ) {
				Logger::error(
					'SessionGenerator: failed to insert custom-date session.',
					[ 'class_id' => $class_id, 'row_date' => $date, 'db_error' => $wpdb->last_error ]
				);
				continue;
			}

			$session_id = (int) $wpdb->insert_id;
			++$inserted;

			do_action( 'gather_grove_session_generated', $session_id, $class_id );
		}

		Logger::info(
			'SessionGenerator: generate_for_enrollment_custom_dates() completed.',
			[
				'class_id'         => $class_id,
				'rows_in_meta'     => count( $rows ),
				'sessions_created' => $inserted,
			]
		);

		return $inserted;
	}

	/**
	 * The timezone a location's class times and dates are read in: its own,
	 * else the site's.
	 */
	public static function location_timezone( int $location_id ): string {
		$tz_string = $location_id > 0 ? (string) get_post_meta( $location_id, 'gg_location_timezone', true ) : '';
		return '' !== $tz_string ? $tz_string : DateTimeHelper::get_site_timezone();
	}

	/**
	 * Midnight at the start of a Y-m-d date in $tz_string, or null when the
	 * date or the zone cannot be read.
	 */
	private static function local_midnight( string $date, string $tz_string ): ?\DateTimeImmutable {
		try {
			$parsed = \DateTimeImmutable::createFromFormat( '!Y-m-d', substr( trim( $date ), 0, 10 ), new \DateTimeZone( $tz_string ) );
		} catch ( \Exception $e ) {
			return null;
		}
		return false === $parsed ? null : $parsed;
	}

	/**
	 * The local Y-m-d date of a stored UTC datetime in $tz_string ('' when it
	 * cannot be read).
	 */
	private static function local_date( string $utc_datetime, string $tz_string ): string {
		try {
			return DateTimeHelper::to_local( DateTimeHelper::from_db( $utc_datetime ), $tz_string )->format( 'Y-m-d' );
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/**
	 * The `is_demo` value for sessions this class gets next (rule 195).
	 *
	 * A generated session is the same kind of row as the class's sessions
	 * already on file. Until 1.242.1 every insert here left the column at
	 * its default 0, so a seeded demo class rolled forward into "real"
	 * sessions: its first months flagged 1, everything after 0. Anything
	 * reading `sessions.is_demo` then disagreed with itself about one class
	 * — and on gathergrove.io a site mu-plugin filling "real" sessions of the
	 * flagship demo class seated real sign-ups in it.
	 *
	 * In order:
	 * - **Live-flagged class → 0.** {@see DemoMode::is_live_offering()} is
	 *   the opt-out for real classes on a Demo Mode site; nothing here may
	 *   override it.
	 * - **Demo Mode's sample studio (`gg_is_demo`) → 1.** Those classes are
	 *   purged whole, so their sessions must be swept with them.
	 * - **Otherwise, the class's latest session.** This keeps whatever the
	 *   seeder chose. The showroom seed may stamp 0 deliberately so a
	 *   nightly "purge" keeps it ({@see DemoMode::nightly_cleanup_mode()});
	 *   a class with no sessions yet, or only real ones, stays 0. It never
	 *   derives "demo" from provenance alone, so no real class can become
	 *   demo by this rule.
	 */
	private static function demo_flag_for_class( int $class_id ): int {
		if ( $class_id <= 0 || DemoMode::is_live_offering( $class_id ) ) {
			return 0;
		}

		if ( '1' === (string) get_post_meta( $class_id, DemoMode::SANDBOX_POST_META, true ) ) {
			return 1;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- once per generation pass.
		$latest = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT is_demo FROM %i WHERE class_id = %d ORDER BY id DESC LIMIT 1',
				DbTables::sessions(),
				$class_id
			)
		);

		return 1 === (int) $latest ? 1 : 0;
	}

	/**
	 * Start times (UTC, 'Y-m-d H:i:s') this class already has on or after
	 * $from_utc, in any status except archived (rule 172). One query per
	 * block/course pass rather than one per occurrence.
	 *
	 * @return array<string, true> Set keyed by start_datetime.
	 */
	private function taken_starts( int $class_id, string $from_utc ): array {
		global $wpdb;

		$starts = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT start_datetime FROM %i
				 WHERE class_id = %d
				   AND start_datetime >= %s
				   AND status <> 'archived'",
				DbTables::sessions(),
				$class_id,
				$from_utc
			)
		);

		$set = [];
		foreach ( (array) $starts as $start ) {
			$set[ (string) $start ] = true;
		}
		return $set;
	}

	/**
	 * The occurrences the generator may insert (rule 172): drops any whose
	 * start is already taken for the class and any that has already started.
	 * Pure — the unit tests drive it directly.
	 *
	 * @param \DateTimeImmutable[] $occurrences UTC occurrences from the rule.
	 * @param array<string, true>  $taken       taken_starts() set.
	 * @param \DateTimeImmutable   $now         Current time, UTC.
	 *
	 * @return \DateTimeImmutable[]
	 */
	public static function fresh_occurrences( array $occurrences, array $taken, \DateTimeImmutable $now ): array {
		$now_db = DateTimeHelper::format_for_db( $now );
		$out    = [];
		foreach ( $occurrences as $occurrence ) {
			$start = DateTimeHelper::format_for_db( $occurrence );
			if ( $start < $now_db || isset( $taken[ $start ] ) ) {
				continue;
			}
			$taken[ $start ] = true; // Two blocks producing one slot → one row.
			$out[]           = $occurrence;
		}
		return $out;
	}

	/**
	 * Ensures every active class has sessions pre-generated to the horizon.
	 *
	 * Unlike generate(), which processes only BATCH_SIZE classes per run,
	 * extend_horizon() walks all active classes.  It is designed for the
	 * twice-daily gather_grove_twice_daily event and exits quickly for classes that
	 * are already sufficiently ahead.
	 *
	 * @return void
	 */
	public function extend_horizon(): void {
		Logger::info( 'SessionGenerator::extend_horizon() started.' );

		// Retrieve all active classes without a batch cap.
		$classes = $this->get_active_classes( 0 );

		if ( empty( $classes ) ) {
			Logger::info( 'SessionGenerator::extend_horizon(): no active classes.' );
			return;
		}

		$total_inserted = 0;

		$this->in_batch = true;
		foreach ( $classes as $class_id ) {
			$total_inserted += $this->generate_for_class( $class_id, 2 );
		}
		$this->in_batch = false;
		$this->announce_generated( $total_inserted );

		Logger::info(
			'SessionGenerator::extend_horizon() completed.',
			[
				'classes_checked'  => count( $classes ),
				'sessions_created' => $total_inserted,
			]
		);
	}

	// -------------------------------------------------------------------------
	// Private helpers
	// -------------------------------------------------------------------------

	/**
	 * Returns an array of active ggrove_class post IDs.
	 *
	 * Uses a direct $wpdb query rather than WP_Query so we can avoid
	 * post-type overhead and keep the query tight.
	 *
	 * @param int $limit Maximum number of IDs to return. 0 = no limit.
	 *
	 * @return int[]
	 */
	private function get_active_classes( int $limit ): array {
		global $wpdb;

		// Find all ggrove_class posts whose gg_class_status meta = 'active'.
		// We join wp_postmeta rather than calling get_posts() to avoid
		// loading full post objects — we only need the IDs.
		// 0 = no limit: MySQL's documented "all rows" LIMIT is the unsigned max.
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID
				 FROM {$wpdb->posts} p
				 INNER JOIN {$wpdb->postmeta} pm
					ON p.ID = pm.post_id
					AND pm.meta_key = 'gg_class_status'
					AND pm.meta_value = 'active'
				 WHERE p.post_type   = 'ggrove_class'
				   AND p.post_status = 'publish'
				 ORDER BY p.ID ASC
				 LIMIT %d",
				$limit > 0 ? $limit : PHP_INT_MAX
			)
		);

		return array_map( 'absint', $rows );
	}
}
