<?php
/**
 * "Find me a sub" — the request/claim layer above substitute assignment.
 *
 * This service deliberately owns only the *negotiation*: an instructor asks for
 * cover, the teaching team is told, and the first taker wins. The moment a
 * claim succeeds it hands off to the substitute assignment that has existed all
 * along (`sessions.is_substitute` + `sessions.sub_instructor_id`), which is what
 * already makes dashboards, rosters, calendars and the client-facing
 * "your teacher changed" email do the right thing.
 *
 * Keeping the handoff one-directional is the whole design: the request table is
 * a log of what was asked, never a second answer to "who is teaching this".
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\Logger;
use GatherGrove\Booking\Utilities\Uuid;

defined( 'ABSPATH' ) || exit;

final class SubRequestService {

	public const STATUS_OPEN      = 'open';
	public const STATUS_CLAIMED   = 'claimed';
	public const STATUS_CANCELLED = 'cancelled';
	public const STATUS_EXPIRED   = 'expired';

	/**
	 * Hours before session start at which an unclaimed request escalates.
	 *
	 * Descending so the scheduler can walk them in order. Only the steps still
	 * in the future when the request is raised are scheduled at all — a teacher
	 * calling in sick four hours beforehand should still reach everyone, just
	 * with fewer rungs left on the ladder.
	 *
	 * There is deliberately no auto-cancel rung. The point of this feature is
	 * that a class does NOT have to be cancelled when a teacher can't make it,
	 * so the last rung hands a human the decision rather than taking it.
	 */
	public const ESCALATION_HOURS = [ 120, 72, 24, 4 ];

	/**
	 * Raises a sub request for a session.
	 *
	 * @param int    $session_id    Session needing cover.
	 * @param int    $instructor_id ggrove_instructor post ID making the request.
	 * @param string $reason        Optional short note shown to the team.
	 * @return int|\WP_Error  New request ID.
	 */
	public static function request( int $session_id, int $instructor_id, string $reason = '' ): int|\WP_Error {
		global $wpdb;

		if ( $session_id <= 0 || $instructor_id <= 0 ) {
			return new \WP_Error( 'gg_sub_invalid', __( 'A session and an instructor are required.', 'gather-grove-booking' ) );
		}

		$session = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, class_id, start_datetime, status FROM %i WHERE id = %d',
				DbTables::sessions(),
				$session_id
			)
		);

		if ( null === $session ) {
			return new \WP_Error( 'gg_sub_no_session', __( 'That class could not be found.', 'gather-grove-booking' ) );
		}

		if ( 'scheduled' !== (string) $session->status ) {
			return new \WP_Error( 'gg_sub_not_scheduled', __( 'That class is not scheduled, so it does not need a sub.', 'gather-grove-booking' ) );
		}

		if ( strtotime( (string) $session->start_datetime . ' UTC' ) <= time() ) {
			return new \WP_Error( 'gg_sub_past', __( 'That class has already started.', 'gather-grove-booking' ) );
		}

		// Only whoever is actually down to teach it may hand it off.
		if ( ! SessionInstructors::teaches( $instructor_id, $session_id ) ) {
			return new \WP_Error( 'gg_sub_not_yours', __( 'You are not scheduled to teach that class.', 'gather-grove-booking' ) );
		}

		$now = gmdate( 'Y-m-d H:i:s' );

		// open_key carries session_id while open and NULL once closed, so the
		// UNIQUE index rejects a second open request without forbidding a
		// second request outright (a cancelled one may legitimately be re-raised).
		$ok = $wpdb->insert(
			DbTables::sub_requests(),
			[
				'uuid'         => Uuid::generate(),
				'session_id'   => $session_id,
				'open_key'     => $session_id,
				'requested_by' => $instructor_id,
				'reason'       => mb_substr( sanitize_text_field( $reason ), 0, 255 ),
				'status'       => self::STATUS_OPEN,
				'created_at'   => $now,
				'updated_at'   => $now,
			],
			[ '%s', '%d', '%d', '%d', '%s', '%s', '%s', '%s' ]
		);

		if ( ! $ok ) {
			// The unique index is the arbiter, not a prior SELECT — two
			// simultaneous requests cannot both get through it.
			$open = self::open_for_session( $session_id );
			if ( null !== $open ) {
				return new \WP_Error( 'gg_sub_already_open', __( 'A sub has already been requested for this class.', 'gather-grove-booking' ) );
			}
			Logger::error( 'SubRequestService: insert failed', [
				'session_id' => $session_id,
				'db_error'   => $wpdb->last_error,
			] );
			return new \WP_Error( 'gg_sub_insert_failed', __( 'Could not raise the request.', 'gather-grove-booking' ) );
		}

		$request_id = (int) $wpdb->insert_id;

		Logger::info( 'Sub requested', [
			'request_id'    => $request_id,
			'session_id'    => $session_id,
			'instructor_id' => $instructor_id,
		] );

		/**
		 * A sub has been asked for. Listeners broadcast to the teaching team
		 * (email + in-app + the Facilitators Room post) and schedule the
		 * escalation ladder.
		 */
		do_action( 'gather_grove_sub_requested', $request_id, $session_id, $instructor_id );

		return $request_id;
	}

	/**
	 * Claims an open request — first accepted claim wins.
	 *
	 * The winner is decided by a single conditional UPDATE, not by a read
	 * followed by a write. Two instructors tapping Accept at the same instant
	 * is the ordinary case here, not the exotic one: they are both reading the
	 * same broadcast email. A check-then-act would hand the class to both and
	 * leave the loser believing they are covering it.
	 *
	 * @param int $request_id    Request being claimed.
	 * @param int $instructor_id ggrove_instructor post ID of the volunteer.
	 * @return true|\WP_Error
	 */
	public static function claim( int $request_id, int $instructor_id ): true|\WP_Error {
		global $wpdb;

		if ( $request_id <= 0 || $instructor_id <= 0 ) {
			return new \WP_Error( 'gg_sub_invalid', __( 'A request and an instructor are required.', 'gather-grove-booking' ) );
		}

		$row = self::find( $request_id );
		if ( null === $row ) {
			return new \WP_Error( 'gg_sub_not_found', __( 'That request no longer exists.', 'gather-grove-booking' ) );
		}

		if ( self::STATUS_OPEN !== (string) $row->status ) {
			return new \WP_Error( 'gg_sub_taken', __( 'Someone has already picked this one up.', 'gather-grove-booking' ) );
		}

		if ( (int) $row->requested_by === $instructor_id ) {
			return new \WP_Error( 'gg_sub_self', __( 'You raised this request — you cannot also cover it.', 'gather-grove-booking' ) );
		}

		$session_id = (int) $row->session_id;

		// Double-booking an instructor is the obvious own-goal here, and the
		// checker already exists for the admin path — it matches on both
		// instructor_id and an active sub_instructor_id, so a volunteer who is
		// already subbing something else at that hour is caught too. The
		// session excludes itself, or it would flag the very class being covered.
		$window = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT start_datetime, end_datetime, instructor_id FROM %i WHERE id = %d',
				DbTables::sessions(),
				$session_id
			)
		);

		if ( null !== $window && InstructorConflictChecker::has_conflict(
			$instructor_id,
			(string) $window->start_datetime,
			(string) $window->end_datetime,
			$session_id
		) ) {
			return new \WP_Error(
				'gg_sub_conflict',
				__( 'You are already teaching something else at that time.', 'gather-grove-booking' )
			);
		}

		$now = gmdate( 'Y-m-d H:i:s' );

		// The race is resolved here and nowhere else: `status = 'open'` in the
		// WHERE clause means exactly one caller can transition the row.
		$claimed = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i' . "
				 SET status = %s, claimed_by = %d, claimed_at = %s, open_key = NULL, updated_at = %s
				 WHERE id = %d AND status = %s",
				DbTables::sub_requests(),
				self::STATUS_CLAIMED,
				$instructor_id,
				$now,
				$now,
				$request_id,
				self::STATUS_OPEN
			)
		);

		if ( 1 !== (int) $claimed ) {
			return new \WP_Error( 'gg_sub_taken', __( 'Someone has already picked this one up.', 'gather-grove-booking' ) );
		}

		// Only now does the teaching assignment change — and it goes through
		// the existing column pair, so every surface that already understands
		// substitutes picks it up with no further work.
		$assigned = $wpdb->update(
			DbTables::sessions(),
			[
				'is_substitute'     => 1,
				'sub_instructor_id' => $instructor_id,
				'updated_at'        => $now,
			],
			[ 'id' => $session_id ],
			[ '%d', '%d', '%s' ],
			[ '%d' ]
		);

		if ( false === $assigned ) {
			// The claim stands but the assignment did not land. Loud, because
			// the roster and the request now disagree and only a human can say
			// which is true.
			Logger::error( 'Sub claimed but the session assignment FAILED — roster and request disagree', [
				'request_id'    => $request_id,
				'session_id'    => $session_id,
				'instructor_id' => $instructor_id,
				'db_error'      => $wpdb->last_error,
			] );
		}

		Logger::info( 'Sub request claimed', [
			'request_id'    => $request_id,
			'session_id'    => $session_id,
			'instructor_id' => $instructor_id,
		] );

		/** Claimed — notifies the requester and the admins (SubRequestNotifier). */
		do_action( 'gather_grove_sub_claimed', $request_id, $session_id, $instructor_id, (int) $row->requested_by );

		// 🔑 The claim IS a substitute assignment, so it announces itself the
		// same way the Edit Session path does (rule 51). That hook is what
		// emails the booked clients ("your teacher changed"), tells the sub
		// what they are covering, and reaches the automations and HookBridge.
		// Before this, a claim changed who was teaching and nobody booked on
		// the class heard about it (#250). Only when the assignment landed —
		// a failed write already logged above must not tell clients otherwise.
		if ( false !== $assigned ) {
			$original = (int) ( $window->instructor_id ?? 0 );
			do_action(
				'gather_grove_substitute_assigned',
				$session_id,
				$instructor_id,
				$original > 0 ? $original : (int) $row->requested_by
			);
		}

		return true;
	}

	/**
	 * Withdraws an open request (the teacher sorted their own cover, or no
	 * longer needs off). Only the instructor who raised it, or an admin.
	 *
	 * @param int $request_id    Request to withdraw.
	 * @param int $instructor_id Instructor withdrawing it; 0 for an admin.
	 * @return true|\WP_Error
	 */
	public static function cancel( int $request_id, int $instructor_id = 0 ): true|\WP_Error {
		global $wpdb;

		$row = self::find( $request_id );
		if ( null === $row ) {
			return new \WP_Error( 'gg_sub_not_found', __( 'That request no longer exists.', 'gather-grove-booking' ) );
		}

		if ( self::STATUS_OPEN !== (string) $row->status ) {
			return new \WP_Error( 'gg_sub_not_open', __( 'That request is no longer open.', 'gather-grove-booking' ) );
		}

		if ( $instructor_id > 0 && (int) $row->requested_by !== $instructor_id ) {
			return new \WP_Error( 'gg_sub_not_yours', __( 'Only the instructor who asked for a sub can withdraw the request.', 'gather-grove-booking' ) );
		}

		$now = gmdate( 'Y-m-d H:i:s' );

		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i' . "
				 SET status = %s, cancelled_at = %s, open_key = NULL, updated_at = %s
				 WHERE id = %d AND status = %s",
				DbTables::sub_requests(),
				self::STATUS_CANCELLED,
				$now,
				$now,
				$request_id,
				self::STATUS_OPEN
			)
		);

		do_action( 'gather_grove_sub_request_cancelled', $request_id, (int) $row->session_id );

		return true;
	}

	/**
	 * Withdraws the open request on a session the studio cancelled (1.201.0,
	 * rule 172). There is no class left to cover, so the request must leave
	 * the bell / staff room; the escalation job already skips non-scheduled
	 * sessions, and a withdrawn request is never escalated again. Fires
	 * `gather_grove_sub_request_cancelled` like any withdrawal.
	 *
	 * @return int[] Request IDs withdrawn (0 or 1 — one open request per session).
	 */
	public static function close_for_session( int $session_id ): array {
		$open = self::open_for_session( $session_id );
		if ( null === $open ) {
			return [];
		}

		$result = self::cancel( (int) $open->id, 0 );

		return true === $result ? [ (int) $open->id ] : [];
	}

	/**
	 * The open request for a session, if there is one.
	 */
	public static function open_for_session( int $session_id ): ?object {
		global $wpdb;

		if ( $session_id <= 0 ) {
			return null;
		}

		return $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE session_id = %d AND status = %s',
				DbTables::sub_requests(),
				$session_id,
				self::STATUS_OPEN
			)
		);
	}

	/**
	 * Open requests somebody OTHER than this instructor could take — the
	 * dashboard's "classes needing a sub" list.
	 *
	 * Upcoming, still-scheduled sessions only: a request left open on a class
	 * that has already run is history, not an offer. The asker's own requests
	 * are excluded because `claim()` refuses them anyway (`gg_sub_self`).
	 *
	 * @param int $instructor_id ggrove_instructor post ID of the viewer.
	 * @return object[] Request rows plus `start_datetime` and `class_id`.
	 */
	public static function open_for_others( int $instructor_id ): array {
		global $wpdb;

		if ( $instructor_id <= 0 ) {
			return [];
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT r.*, s.start_datetime, s.class_id
				   FROM %i r
				   JOIN %i' . " s ON s.id = r.session_id
				  WHERE r.status = %s
				    AND r.requested_by <> %d
				    AND s.status = 'scheduled'
				    AND s.start_datetime > UTC_TIMESTAMP()
				  ORDER BY s.start_datetime ASC",
				DbTables::sub_requests(),
				DbTables::sessions(),
				self::STATUS_OPEN,
				$instructor_id
			)
		);

		return is_array( $rows ) ? $rows : [];
	}

	public static function find( int $request_id ): ?object {
		global $wpdb;

		if ( $request_id <= 0 ) {
			return null;
		}

		return $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', DbTables::sub_requests(), $request_id )
		);
	}

	/**
	 * Open requests whose session is near enough to warrant another shout.
	 *
	 * Returns rows the escalation job should act on: still open, session still
	 * in the future, and inside the next rung of the ladder without having
	 * already been escalated for it.
	 *
	 * @return object[]
	 */
	public static function due_for_escalation(): array {
		global $wpdb;

		$widest = max( self::ESCALATION_HOURS );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT r.*, s.start_datetime
				   FROM %i r
				   JOIN %i' . " s ON s.id = r.session_id
				  WHERE r.status = %s
				    AND s.status = 'scheduled'
				    AND s.start_datetime > UTC_TIMESTAMP()
				    AND s.start_datetime <= DATE_ADD( UTC_TIMESTAMP(), INTERVAL %d HOUR )
				  ORDER BY s.start_datetime ASC",
				DbTables::sub_requests(),
				DbTables::sessions(),
				self::STATUS_OPEN,
				$widest
			)
		);

		return is_array( $rows ) ? $rows : [];
	}
}
