<?php
/**
 * Instructor double-booking detection — finds existing scheduled
 * sessions that would overlap a candidate session for the same
 * instructor. Mirror of RoomConflictChecker's shape and contract.
 *
 * Contract (rule 123 — same semantics, different axis):
 *   - An instructor_id of 0 or negative never participates in
 *     conflicts (caller hasn't resolved an instructor yet).
 *   - Only sessions with status='scheduled' count as conflicts.
 *     Cancelled, archived, and completed sessions are historical
 *     records and must not block new edits (rule 11).
 *   - Time-range overlap uses the half-open `[start, end)` interval:
 *     two sessions overlap iff `a.start < b.end AND b.start < a.end`.
 *     Back-to-back sessions (a.end == b.start) do NOT conflict.
 *   - Substitute-aware: when a session has `is_substitute=1`, the
 *     person physically present at the time is `sub_instructor_id`,
 *     not the class-level `instructor_id` (rule 51). The query
 *     matches against BOTH columns so an instructor's calendar
 *     reflects every slot they're actually working.
 *
 * Caller responsibility:
 *   - Soft-warn pattern: callers return a 409 with the conflict list
 *     unless `gg_override_conflict=1` is set in the POST payload.
 *     Studio judgement wins. Mirrors the RoomConflictChecker flow at
 *     SessionsPage::ajax_edit_session line 1950+.
 *
 * NOT scoped here:
 *   - Room conflicts (RoomConflictChecker).
 *   - Client conflicts (ClientConflictChecker).
 *   - Capacity / seat conflicts (BookingService under SELECT…FOR UPDATE).
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

use GatherGrove\Booking\Models\DbTables;

defined( 'ABSPATH' ) || exit;

final class InstructorConflictChecker {

	/**
	 * Returns scheduled-session rows that would overlap the given
	 * instructor+window. Empty array means no conflict.
	 *
	 * Each row carries the fields needed for an admin-facing dialog:
	 *   - id              (int)    Session ID
	 *   - class_id        (int)    Parent class ID
	 *   - class_name      (string) Class title
	 *   - start_datetime  (string) UTC, Y-m-d H:i:s
	 *   - end_datetime    (string) UTC, Y-m-d H:i:s
	 *   - role            (string) 'instructor' when the candidate matches
	 *                              the row's instructor_id;
	 *                              'sub_instructor' when it matches the
	 *                              row's sub_instructor_id (active sub
	 *                              for that session per rule 51).
	 *
	 * @param int      $instructor_id      Candidate session's effective instructor.
	 * @param string   $start_utc          Candidate window start (UTC).
	 * @param string   $end_utc            Candidate window end (UTC).
	 * @param int|null $exclude_session_id When editing an existing session,
	 *                                     pass its ID so it doesn't flag itself.
	 *
	 * @return array<int, object>
	 */
	public static function check_conflict(
		int $instructor_id,
		string $start_utc,
		string $end_utc,
		?int $exclude_session_id = null
	): array {
		if ( $instructor_id <= 0 ) {
			return [];
		}

		if ( '' === $start_utc || '' === $end_utc ) {
			return [];
		}

		global $wpdb;

		// Half-open overlap test. Matches against either instructor_id
		// (primary instructor) OR sub_instructor_id (active substitute
		// when is_substitute=1). The CASE produces a `role` column so
		// the dialog can label the conflict accurately ("subbing for
		// Class X" vs "teaching Class X").
		// The optional exclusion is a bound flag: 0 switches it off, so the
		// statement is one literal (wp.org Round 12).
		$exclude = ( null !== $exclude_session_id && $exclude_session_id > 0 ) ? $exclude_session_id : 0;

		// Placeholder order: the CASE's %d comes before the FROM table's %i.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT
					s.id,
					s.class_id,
					s.start_datetime,
					s.end_datetime,
					p_class.post_title AS class_name,
					CASE
						WHEN s.is_substitute = 1 AND s.sub_instructor_id = %d THEN 'sub_instructor'
						ELSE 'instructor'
					END AS role
				 FROM %i s
				 LEFT JOIN {$wpdb->posts} p_class ON p_class.ID = s.class_id
				 WHERE s.status = 'scheduled'
				   AND s.start_datetime < %s
				   AND s.end_datetime   > %s
				   AND (
				         s.instructor_id = %d
				         OR ( s.is_substitute = 1 AND s.sub_instructor_id = %d )
				       )
				   AND ( %d = 0 OR s.id <> %d )
				 ORDER BY s.start_datetime ASC",
				$instructor_id,
				DbTables::sessions(),
				$end_utc,
				$start_utc,
				$instructor_id,
				$instructor_id,
				$exclude,
				$exclude
			)
		);
		return is_array( $rows ) ? $rows : [];
	}

	/**
	 * Convenience: true when at least one conflict exists.
	 */
	public static function has_conflict(
		int $instructor_id,
		string $start_utc,
		string $end_utc,
		?int $exclude_session_id = null
	): bool {
		return ! empty( self::check_conflict( $instructor_id, $start_utc, $end_utc, $exclude_session_id ) );
	}
}
