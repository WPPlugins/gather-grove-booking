<?php
/**
 * Puts every-other-week classes back on their fortnight after New Year
 * 2026/27 (audit 2026-11 H3).
 *
 * Until 1.286.0 the generator decided an every-other-week class's "on" weeks
 * from the ISO week number. 2026 has 53 weeks, so the sessions already on file
 * read 14 Dec, 28 Dec, then 18 Jan: a three-week gap, and every date after it
 * a week late. The rule is fixed (RecurrenceRule counts fortnights), but the
 * rows exist. This class deals with them, once per site:
 *
 *   - A class whose late sessions hold no booking and no waitlist place, have
 *     not been edited by hand and would not clash with a room or instructor a
 *     week earlier: moved one week earlier without asking. Nobody holds a
 *     date, so this is the fix reaching the site. The studio is told.
 *   - Any other class: nothing moves. The studio is shown the class with how
 *     many people are booked and chooses: move the dates (everyone booked gets
 *     the "class changed" email), or keep them (a one-time three-week gap).
 *
 * It is all or nothing per class schedule: moving only some dates would leave
 * a three-week gap followed by a one-week gap. Either way the generator then
 * carries on a fortnight after the class's own last session.
 *
 * Nothing runs once the week of 11 Jan 2027 has begun: from then the late
 * dates are simply the dates.
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use GatherGrove\Booking\Automations\AutomationConfig;
use GatherGrove\Booking\Automations\AutomationType;
use GatherGrove\Booking\Cron\SessionGenerator;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\Logger;
use GatherGrove\Booking\Utilities\RecurrenceRule;
use GatherGrove\Booking\Utilities\ScheduleBlocks;

final class BiweeklyCatchUp {

	/** Stored result of the one-time pass + the studio's decisions. Not autoloaded. */
	public const OPTION = 'gather_grove_biweekly_catchup_2027';

	/** Moved without asking: nobody was booked. */
	public const STATE_MOVED_AUTO = 'moved_auto';
	/** Waiting for the studio. */
	public const STATE_NEEDS_DECISION = 'needs_decision';
	/** The studio moved it. */
	public const STATE_MOVED = 'moved';
	/** The studio kept its dates. */
	public const STATE_KEPT = 'kept';

	/** Monday of the last on week before the gap (2026-W53). */
	private const LAST_GOOD_WEEK = '2026-12-28';
	/** Monday of the week the class should have met (2027-W02). */
	private const MISSED_WEEK = '2027-01-11';
	/** Monday of the week it was put in instead (2027-W03). */
	private const LATE_WEEK = '2027-01-18';
	/** UTC moment after which nothing is moved any more. */
	private const DEADLINE_UTC = '2027-01-10 00:00:00';

	/** @var string|null A fixed "now" (UTC 'Y-m-d H:i:s') for tests; null = the clock. */
	private static ?string $now_for_testing = null;

	/** Pins "now" for a test; pass null to release it. */
	public static function set_now_for_testing( ?string $utc ): void {
		self::$now_for_testing = $utc;
	}

	private static function now(): string {
		return self::$now_for_testing ?? gmdate( 'Y-m-d H:i:s' );
	}

	public static function register_hooks(): void {
		// After every listener of gather_grove_session_edited is registered.
		add_action( 'init', [ self::class, 'maybe_run' ], 99 );
	}

	/**
	 * Runs the one-time pass. The option is claimed first (add_option fails
	 * when it exists), so two requests after an update cannot both run it.
	 */
	public static function maybe_run(): void {
		if ( false !== get_option( self::OPTION, false ) ) {
			return;
		}
		if ( ! add_option( self::OPTION, [ 'status' => 'running', 'blocks' => [] ], '', false ) ) {
			return;
		}

		$blocks = [];
		if ( ! self::past_deadline() ) {
			foreach ( self::find_affected() as $key => $block ) {
				if ( '' === $block['reason'] ) {
					$moved          = self::shift( $block['class_id'], $block['block_id'] );
					$block['state'] = $moved > 0 ? self::STATE_MOVED_AUTO : self::STATE_NEEDS_DECISION;
				} else {
					$block['state'] = self::STATE_NEEDS_DECISION;
				}
				$blocks[ $key ] = $block;
			}
		}

		update_option(
			self::OPTION,
			[
				'status'    => 'done',
				'ran_at'    => gmdate( 'Y-m-d H:i:s' ),
				'blocks'    => $blocks,
				'dismissed' => false,
			],
			false
		);

		if ( [] !== $blocks ) {
			Logger::info(
				'Every-other-week catch-up ran.',
				[
					'moved_auto'     => count( array_filter( $blocks, static fn( array $b ): bool => self::STATE_MOVED_AUTO === $b['state'] ) ),
					'needs_decision' => count( array_filter( $blocks, static fn( array $b ): bool => self::STATE_NEEDS_DECISION === $b['state'] ) ),
				]
			);
		}
	}

	/**
	 * The stored pass: [ 'status', 'ran_at', 'blocks' => [ key => block ], 'dismissed' ].
	 *
	 * @return array<string, mixed>
	 */
	public static function state(): array {
		$state = get_option( self::OPTION, [] );
		return is_array( $state ) ? $state + [ 'blocks' => [], 'dismissed' => false ] : [ 'blocks' => [], 'dismissed' => false ];
	}

	/** Whether moving a class's dates still makes sense. */
	public static function past_deadline(): bool {
		return self::now() >= self::DEADLINE_UTC;
	}

	/** Whether booked people are emailed when a session moves (the studio may have switched it off). */
	public static function emails_booked_people(): bool {
		return AutomationConfig::is_enabled( AutomationType::SESSION_CHANGED );
	}

	/**
	 * The studio's answer for one class schedule.
	 *
	 * @param string $key    Block key from state().
	 * @param string $choice 'move' or 'keep'.
	 * @return bool Whether the answer was recorded.
	 */
	public static function decide( string $key, string $choice ): bool {
		$state = self::state();
		$block = $state['blocks'][ $key ] ?? null;
		if ( ! is_array( $block ) || self::STATE_NEEDS_DECISION !== ( $block['state'] ?? '' ) ) {
			return false;
		}

		if ( 'move' === $choice ) {
			if ( self::past_deadline() ) {
				return false;
			}
			$block['moved_count'] = self::shift( (int) $block['class_id'], (string) $block['block_id'] );
			$block['state']       = self::STATE_MOVED;
		} elseif ( 'keep' === $choice ) {
			$block['state'] = self::STATE_KEPT;
		} else {
			return false;
		}

		$block['decided_by']     = get_current_user_id();
		$block['decided_at']     = gmdate( 'Y-m-d H:i:s' );
		$state['blocks'][ $key ] = $block;
		update_option( self::OPTION, $state, false );

		Logger::info(
			'Every-other-week catch-up: studio decision.',
			[ 'class_id' => $block['class_id'], 'block_id' => $block['block_id'], 'choice' => $choice ]
		);
		return true;
	}

	/** Hides the "these classes were moved" part of the notice. */
	public static function dismiss(): void {
		$state              = self::state();
		$state['dismissed'] = true;
		update_option( self::OPTION, $state, false );
	}

	// ── Detection ────────────────────────────────────────────────────────────

	/**
	 * Every every-other-week class schedule carrying the New Year gap.
	 *
	 * `reason` is '' when it can be moved without asking, else why not:
	 * 'booked' (bookings or waitlist places), 'edited' (a date changed by
	 * hand), 'conflict' (a room / instructor / own-class clash a week earlier).
	 *
	 * @return array<string, array<string, mixed>> Keyed "{class_id}:{block_id}".
	 */
	public static function find_affected(): array {
		global $wpdb;

		$class_ids = array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT class_id FROM %i
					 WHERE class_id > 0
					   AND status = 'scheduled'
					   AND start_datetime >= %s",
					DbTables::sessions(),
					'2027-01-11 00:00:00'
				)
			)
		);

		$affected = [];
		foreach ( $class_ids as $class_id ) {
			foreach ( self::biweekly_block_ids( $class_id ) as $block_id ) {
				$block = self::inspect( $class_id, $block_id );
				if ( null !== $block ) {
					$affected[ $class_id . ':' . $block_id ] = $block;
				}
			}
		}
		return $affected;
	}

	/**
	 * The ids of a class's every-other-week schedules: its BIWEEKLY blocks,
	 * or 'course' for an enrollment course on a BIWEEKLY rule.
	 *
	 * @return string[]
	 */
	private static function biweekly_block_ids( int $class_id ): array {
		if ( 'enrollment' === (string) get_post_meta( $class_id, 'gg_class_mode', true ) ) {
			if ( 'custom' === (string) get_post_meta( $class_id, 'gg_class_course_schedule_style', true ) ) {
				return [];
			}
			try {
				$rule = RecurrenceRule::from_json( (string) get_post_meta( $class_id, 'gg_class_course_recurrence', true ) );
			} catch ( \Throwable $e ) {
				return [];
			}
			return 'BIWEEKLY' === $rule->get_freq() ? [ 'course' ] : [];
		}

		try {
			$blocks = ScheduleBlocks::from_post( $class_id );
		} catch ( \Throwable $e ) {
			return [];
		}

		$ids = [];
		foreach ( $blocks as $block ) {
			if ( 'BIWEEKLY' === $block->get_rule()->get_freq() ) {
				$ids[] = $block->get_id();
			}
		}
		return $ids;
	}

	/**
	 * One class schedule's sessions from December on, each with its local
	 * week (the Monday, Y-m-d).
	 *
	 * @return array<int, object>
	 */
	private static function sessions( int $class_id, string $block_id ): array {
		global $wpdb;

		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, start_datetime, end_datetime, status, location_id, room_id,
				        instructor_id, sub_instructor_id, is_substitute, is_overridden
				 FROM %i
				 WHERE class_id = %d
				   AND schedule_block_id = %s
				   AND status IN ( 'scheduled', 'completed', 'postponed', 'cancelled' )
				   AND start_datetime >= %s
				 ORDER BY start_datetime ASC",
				DbTables::sessions(),
				$class_id,
				$block_id,
				'2026-12-07 00:00:00'
			)
		);

		foreach ( $rows as $row ) {
			$row->tz         = SessionGenerator::location_timezone( (int) $row->location_id );
			$row->local_week = RecurrenceRule::week_monday(
				DateTimeHelper::to_local( DateTimeHelper::from_db( (string) $row->start_datetime ), $row->tz )->format( 'Y-m-d' )
			);
		}
		return $rows;
	}

	/**
	 * The sessions that sit a week late: scheduled, not yet started, in the
	 * week of 18 Jan 2027 or later.
	 *
	 * @param array<int, object> $sessions From sessions().
	 * @return array<int, object>
	 */
	private static function late_sessions( array $sessions ): array {
		$now = self::now();
		return array_values( array_filter(
			$sessions,
			static fn( object $s ): bool => 'scheduled' === $s->status
				&& $s->local_week >= self::LATE_WEEK
				&& (string) $s->start_datetime > $now
		) );
	}

	/**
	 * Whether a schedule's sessions show the gap: it met in the last weeks of
	 * 2026, has nothing in the weeks of 4 and 11 Jan, and meets the week of
	 * 18 Jan.
	 *
	 * @param array<int, object> $sessions From sessions().
	 */
	private static function has_gap( array $sessions ): bool {
		$weeks = array_unique( array_map( static fn( object $s ): string => $s->local_week, $sessions ) );

		$met_before = in_array( self::LAST_GOOD_WEEK, $weeks, true ) || in_array( '2026-12-14', $weeks, true );
		return $met_before
			&& in_array( self::LATE_WEEK, $weeks, true )
			&& ! in_array( self::MISSED_WEEK, $weeks, true )
			&& ! in_array( '2027-01-04', $weeks, true );
	}

	/**
	 * Describes one class schedule, or null when it does not carry the gap.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function inspect( int $class_id, string $block_id ): ?array {
		global $wpdb;

		$sessions = self::sessions( $class_id, $block_id );
		if ( ! self::has_gap( $sessions ) ) {
			return null;
		}
		$late = self::late_sessions( $sessions );
		if ( [] === $late ) {
			return null;
		}

		$ids     = array_map( static fn( object $s ): int => (int) $s->id, $late );
		$booked  = 0;
		$waiting = 0;
		foreach ( $ids as $session_id ) {
			$booked += (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i
					 WHERE session_id = %d
					   AND status IN ( 'confirmed', 'pending_approval' )",
					DbTables::bookings(),
					$session_id
				)
			);
			$waiting += (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i
					 WHERE session_id = %d
					   AND status IN ( 'waiting', 'notified' )",
					DbTables::waitlist(),
					$session_id
				)
			);
		}

		$edited    = count( array_filter( $late, static fn( object $s ): bool => 1 === (int) $s->is_overridden ) );
		$conflicts = 0;
		foreach ( $late as $session ) {
			if ( self::clashes_a_week_earlier( $class_id, $session, $ids ) ) {
				++$conflicts;
			}
		}

		$reason = '';
		if ( $booked > 0 || $waiting > 0 ) {
			$reason = 'booked';
		} elseif ( $edited > 0 ) {
			$reason = 'edited';
		} elseif ( $conflicts > 0 ) {
			$reason = 'conflict';
		}

		$first = $late[0];
		$moved = self::a_week_earlier( $first );

		return [
			'class_id'  => $class_id,
			'block_id'  => $block_id,
			'sessions'  => count( $late ),
			'booked'    => $booked,
			'waiting'   => $waiting,
			'edited'    => $edited,
			'conflicts' => $conflicts,
			'reason'    => $reason,
			'tz'        => (string) $first->tz,
			'first_old' => (string) $first->start_datetime,
			'first_new' => $moved['start'],
			'state'     => '',
		];
	}

	/**
	 * A session's start and end one week earlier at the same LOCAL time (a
	 * plain 7 × 24 h shift would move a class by an hour across a clock change).
	 *
	 * @return array{start:string,end:string} UTC 'Y-m-d H:i:s'.
	 */
	private static function a_week_earlier( object $session ): array {
		$tz    = (string) ( $session->tz ?? SessionGenerator::location_timezone( (int) $session->location_id ) );
		$start = DateTimeHelper::to_local( DateTimeHelper::from_db( (string) $session->start_datetime ), $tz );
		$end   = DateTimeHelper::from_db( (string) $session->end_datetime );

		$new_start = $start->modify( '-7 days' );
		$length    = $end->getTimestamp() - $start->getTimestamp();

		return [
			'start' => DateTimeHelper::format_for_db( $new_start ),
			'end'   => DateTimeHelper::format_for_db( $new_start->modify( sprintf( '+%d seconds', max( 0, $length ) ) ) ),
		];
	}

	/**
	 * Whether a session moved a week earlier would land on its room, its
	 * instructor, or another date of the same class.
	 *
	 * @param int[] $moving_ids The sessions moving with it (never a clash with each other).
	 */
	private static function clashes_a_week_earlier( int $class_id, object $session, array $moving_ids ): bool {
		global $wpdb;

		$new = self::a_week_earlier( $session );

		$same_slot = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				 WHERE class_id = %d AND start_datetime = %s AND status <> 'archived' AND id <> %d",
				DbTables::sessions(),
				$class_id,
				$new['start'],
				(int) $session->id
			)
		);
		if ( $same_slot > 0 ) {
			return true;
		}

		$instructor_id = 1 === (int) $session->is_substitute && (int) $session->sub_instructor_id > 0
			? (int) $session->sub_instructor_id
			: (int) $session->instructor_id;

		$found = array_merge(
			RoomConflictChecker::check_conflict( (int) $session->room_id, $new['start'], $new['end'], (int) $session->id ),
			InstructorConflictChecker::check_conflict( $instructor_id, $new['start'], $new['end'], (int) $session->id )
		);
		foreach ( $found as $row ) {
			if ( ! in_array( (int) ( $row->id ?? 0 ), $moving_ids, true ) ) {
				return true;
			}
		}
		return false;
	}

	// ── The move ─────────────────────────────────────────────────────────────

	/**
	 * Moves a class schedule's late sessions one week earlier.
	 *
	 * Each moved session fires `gather_grove_session_edited` exactly as an
	 * edit on the Sessions screen does: booked clients get the "class changed"
	 * email (when the studio has it on), queued reminders and roster emails
	 * move with the session, and an online meeting is re-timed.
	 *
	 * @return int Sessions moved.
	 */
	public static function shift( int $class_id, string $block_id ): int {
		global $wpdb;

		$sessions = self::sessions( $class_id, $block_id );
		if ( ! self::has_gap( $sessions ) ) {
			return 0;
		}

		$moved = 0;
		foreach ( self::late_sessions( $sessions ) as $session ) {
			$new = self::a_week_earlier( $session );

			$updated = $wpdb->update(
				DbTables::sessions(),
				[
					'start_datetime' => $new['start'],
					'end_datetime'   => $new['end'],
				],
				[ 'id' => (int) $session->id, 'status' => 'scheduled' ],
				[ '%s', '%s' ],
				[ '%d', '%s' ]
			);
			if ( 1 !== $updated ) {
				continue;
			}
			++$moved;

			$session_id = (int) $session->id;
			$old        = [
				'start_datetime' => (string) $session->start_datetime,
				'end_datetime'   => (string) $session->end_datetime,
				'location_id'    => (int) $session->location_id,
				'room_id'        => (int) $session->room_id,
				'instructor_id'  => (int) $session->instructor_id,
			];
			$changed    = [
				'start_datetime' => $new['start'],
				'end_datetime'   => $new['end'],
			] + $old;

			\GatherGrove\Booking\Integrations\Promotable\Registrar::on_session_changed( $session_id );

			/** This action is documented in src/Admin/Pages/SessionsPage.php */
			do_action( 'gather_grove_session_edited', $session_id, $old, $changed );
		}

		if ( $moved > 0 ) {
			Logger::info(
				'Every-other-week catch-up: sessions moved one week earlier.',
				[ 'class_id' => $class_id, 'block_id' => $block_id, 'moved' => $moved ]
			);
		}
		return $moved;
	}
}
