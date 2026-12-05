<?php
/**
 * Room double-booking detection — finds existing scheduled sessions that
 * would overlap a candidate session in the same room.
 *
 * Authoritative contract (rule 122 + rule 123):
 *   - A room_id of 0 or NULL never participates in conflicts. Two
 *     sessions without a room assigned do not conflict with each other,
 *     and a session without a room never conflicts with one that has a
 *     room. This is the "Rooms are optional at every level" contract.
 *   - Only sessions with status='scheduled' count as conflicts.
 *     Cancelled, archived, and completed sessions are historical
 *     records and must not block new bookings (rule 11).
 *   - Time-range overlap uses the half-open `[start, end)` interval:
 *     two sessions overlap iff `a.start < b.end AND b.start < a.end`.
 *     Back-to-back sessions (a.end == b.start) do NOT conflict.
 *
 * Caller responsibility:
 *   - The generator logs conflicts as warnings + inserts anyway —
 *     studios resolve via the Sessions admin page. Silent skipping
 *     would leave gaps in the schedule that studios can't explain.
 *   - Manual edits (ajax_edit_session) BLOCK with a 409 confirmation
 *     dialog unless `gg_override_conflict=1`. Studio judgement wins.
 *
 * Space rentals (rule 232), where the build has them: a rental HOLDING the room (`awaiting_signature`, `approved` or
 * `confirmed` in gg_space_rentals) blocks it exactly like a scheduled
 * session. Its row comes back with `id` 0, `class_id` 0, `kind` 'rental',
 * `rental_id`, and `class_name` "Space rental: <renter>", so every caller's
 * existing message lists it without knowing rentals exist.
 *
 * NOT scoped here:
 *   - Instructor double-booking (Phase 3 follow-on; see ROADMAP).
 *   - Capacity / seat conflicts (BookingService handles those under a
 *     SELECT ... FOR UPDATE per rule 6).
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

use GatherGrove\Booking\Models\DbTables;

defined( 'ABSPATH' ) || exit;

final class RoomConflictChecker {

	/**
	 * Returns scheduled-session rows that would overlap the given
	 * room+window. Empty array means no conflict (the common case).
	 *
	 * Each row carries the fields needed for an admin-facing message:
	 *   - id              (int)    Session ID
	 *   - class_id        (int)    Parent class ID
	 *   - class_name      (string) Class title
	 *   - start_datetime  (string) UTC, Y-m-d H:i:s
	 *   - end_datetime    (string) UTC, Y-m-d H:i:s
	 *   - location_name   (string) Parent location title
	 *
	 * @param int      $room_id            Candidate session's room ID.
	 *                                     0 / negative short-circuits to [].
	 * @param string   $start_utc          Candidate window start (UTC).
	 * @param string   $end_utc            Candidate window end (UTC).
	 * @param int|null $exclude_session_id When editing an existing
	 *                                     session, pass its ID so the
	 *                                     row isn't reported as
	 *                                     conflicting with itself.
	 * @param int      $exclude_rental_id  The same, for a space rental
	 *                                     being approved (rule 232).
	 *
	 * @return array<int, object>
	 */
	public static function check_conflict(
		int $room_id,
		string $start_utc,
		string $end_utc,
		?int $exclude_session_id = null,
		int $exclude_rental_id = 0
	): array {
		// Rule 122: NULL / 0 room_id never participates in conflicts.
		if ( $room_id <= 0 ) {
			return [];
		}

		// Defensive: empty datetimes mean caller hasn't built a valid
		// window. Treat as "nothing to check" rather than failing loudly,
		// since SessionGenerator may briefly pass partial values during
		// iteration. The wpdb->prepare() would error anyway on '' %s, but
		// short-circuiting here keeps logs clean.
		if ( '' === $start_utc || '' === $end_utc ) {
			return [];
		}

		global $wpdb;

		// Half-open overlap test: a.start < b.end AND b.start < a.end.
		// Back-to-back sessions where a.end == b.start do NOT conflict,
		// so a 9:00-10:00 session can be followed by 10:00-11:00 in the
		// same room without flagging.
		// The optional exclusion is a bound flag: 0 switches it off, so the
		// statement is one literal (wp.org Round 12).
		$exclude = ( null !== $exclude_session_id && $exclude_session_id > 0 ) ? $exclude_session_id : 0;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT
					s.id,
					s.class_id,
					s.start_datetime,
					s.end_datetime,
					p_class.post_title AS class_name,
					p_loc.post_title   AS location_name
				 FROM %i s
				 LEFT JOIN {$wpdb->posts} p_class ON p_class.ID = s.class_id
				 LEFT JOIN {$wpdb->posts} p_loc   ON p_loc.ID   = s.location_id
				 WHERE s.room_id = %d
				   AND s.status = 'scheduled'
				   AND s.start_datetime < %s
				   AND s.end_datetime   > %s
				   AND ( %d = 0 OR s.id <> %d )
				 ORDER BY s.start_datetime ASC",
				DbTables::sessions(),
				$room_id,
				$end_utc,
				$start_utc,
				$exclude,
				$exclude
			)
		);
		$rows = is_array( $rows ) ? $rows : [];

		// Space rentals (rule 232). In a build without them nothing is held,
		// and the lookup is not made at all.
		$holds = [];
		
		if ( [] === $holds ) {
			return $rows;
		}

		$merged = array_merge( $rows, $holds );
		usort( $merged, static fn( $a, $b ): int => strcmp( (string) $a->start_datetime, (string) $b->start_datetime ) );

		return $merged;
	}

	/**
	 * Convenience: returns true when at least one conflict exists.
	 * Intended for SessionGenerator's per-occurrence pass where the
	 * detailed rows are only used for logging.
	 */
	public static function has_conflict(
		int $room_id,
		string $start_utc,
		string $end_utc,
		?int $exclude_session_id = null
	): bool {
		return ! empty( self::check_conflict( $room_id, $start_utc, $end_utc, $exclude_session_id ) );
	}
}
