<?php
/**
 * Client double-booking detection — finds existing scheduled bookings
 * for a client whose underlying session would overlap a candidate
 * session window. Companion to RoomConflictChecker (rule 123) and
 * InstructorConflictChecker.
 *
 * Contract (rule 123 — same overlap semantics, different axis):
 *   - A client_id of 0 or negative never participates in conflicts.
 *   - Only sessions with status='scheduled' count. Cancelled / archived
 *     / completed sessions are historical (rule 11).
 *   - Only confirmed bookings count. Bookings with
 *     status IN ('cancelled') are excluded because the client is no
 *     longer attending; pending_approval bookings DO count because
 *     they're still holding intent and would collide if approved.
 *   - Time-range overlap uses the half-open `[start, end)` interval:
 *     two sessions overlap iff `a.start < b.end AND b.start < a.end`.
 *   - `client_id` is always gg_clients.id (rule 35). Callers that have a
 *     WP user_id MUST resolve via ClientService::get_or_create() first.
 *
 * Caller responsibility:
 *   - Soft-warn pattern: callers return a 409 with the conflict list
 *     unless `gg_override_conflict=1` is set. Studio judgement wins.
 *     Same pattern as InstructorConflictChecker + RoomConflictChecker.
 *
 * NOT scoped here:
 *   - Room / instructor conflicts (dedicated checkers).
 *   - Duplicate-booking guard (Booking::exists_for_session_and_client
 *     already rejects same-session re-bookings — this checker is for
 *     OVERLAPPING sessions on different classes).
 *   - Capacity (BookingService under SELECT…FOR UPDATE).
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

use GatherGrove\Booking\Models\DbTables;

defined( 'ABSPATH' ) || exit;

final class ClientConflictChecker {

	/**
	 * Returns scheduled bookings for the client whose underlying session
	 * overlaps the given window. Empty array means no conflict.
	 *
	 * Each row carries the fields needed for an admin-facing dialog:
	 *   - booking_id      (int)    Booking row ID
	 *   - session_id      (int)    Session row ID
	 *   - class_id        (int)    Parent class ID
	 *   - class_name      (string) Class title
	 *   - start_datetime  (string) UTC, Y-m-d H:i:s
	 *   - end_datetime    (string) UTC, Y-m-d H:i:s
	 *
	 * @param int      $client_id          gg_clients.id (NOT a WP user_id).
	 * @param string   $start_utc          Candidate window start (UTC).
	 * @param string   $end_utc            Candidate window end (UTC).
	 * @param int|null $exclude_session_id Exclude this session from the
	 *                                     overlap search — used when an
	 *                                     existing booking is being edited
	 *                                     in-place.
	 *
	 * @return array<int, object>
	 */
	public static function check_conflict(
		int $client_id,
		string $start_utc,
		string $end_utc,
		?int $exclude_session_id = null
	): array {
		if ( $client_id <= 0 ) {
			return [];
		}

		if ( '' === $start_utc || '' === $end_utc ) {
			return [];
		}

		global $wpdb;

		// Half-open overlap test against the candidate window. Booking
		// statuses 'confirmed' and 'pending_approval' both count —
		// 'pending_approval' still represents intent that the client
		// is holding for that slot (rule 125). 'cancelled' bookings
		// are excluded because the client is no longer attending.
		// The optional exclusion is a bound flag: 0 switches it off, so the
		// statement is one literal (wp.org Round 12).
		$exclude = ( null !== $exclude_session_id && $exclude_session_id > 0 ) ? $exclude_session_id : 0;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT
					b.id              AS booking_id,
					s.id              AS session_id,
					s.class_id,
					s.start_datetime,
					s.end_datetime,
					p_class.post_title AS class_name
				 FROM %i b
				 INNER JOIN %i s ON s.id = b.session_id
				 LEFT JOIN {$wpdb->posts} p_class ON p_class.ID = s.class_id
				 WHERE b.client_id = %d
				   AND b.status IN ( 'confirmed', 'pending_approval' )
				   AND s.status = 'scheduled'
				   AND s.start_datetime < %s
				   AND s.end_datetime   > %s
				   AND ( %d = 0 OR s.id <> %d )
				 ORDER BY s.start_datetime ASC",
				DbTables::bookings(),
				DbTables::sessions(),
				$client_id,
				$end_utc,
				$start_utc,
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
		int $client_id,
		string $start_utc,
		string $end_utc,
		?int $exclude_session_id = null
	): bool {
		return ! empty( self::check_conflict( $client_id, $start_utc, $end_utc, $exclude_session_id ) );
	}
}
