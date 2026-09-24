<?php
/**
 * Cross-plugin attendance read facade — the instructor-gating seam.
 *
 * @package GatherGrove\Booking\PublicApi
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\PublicApi;

use GatherGrove\Booking\Models\DbTables;

defined( 'ABSPATH' ) || exit;

/**
 * The attendance half of the P3 seam (core ADR 0012 Decision 3) — the one
 * question the instructor-channel eligibility rule needs answered
 * (communities-spec §10.2: a student may message an instructor only after
 * attending their class or sharing a cohort; Communities Slice 8).
 *
 * **Id spaces:** `$member_id` is the **WP user id** (data-model §2.1);
 * `$instructor_id` is the **`ggrove_instructor` post id** — the lead instructor
 * of record on the session (data-model §2.3: cross-plugin reads resolve the
 * lead from `sessions.instructor_id`; substitutes and the team-teaching
 * junction are deliberately not consulted).
 *
 * Query shape note: `gg_attendance` carries no client/status index, so the
 * join anchors on the session side (`sessions.instructor_id` KEY, then the
 * attendance `session_booking` unique's `session_id` prefix) rather than
 * scanning attendance by client.
 */
final class Attendance {

	/**
	 * Static facade — never instantiated.
	 */
	private function __construct() {
	}

	/**
	 * Has this member ever attended a session taught by this instructor?
	 * Attendance means a `gg_attendance` row with `status = 'attended'` —
	 * written by the check-in surfaces and the session auto-completion job
	 * alike. Guests (no client row for the user) are never attendees.
	 */
	public static function has_attended( int $member_id, int $instructor_id ): bool {
		global $wpdb;

		if ( $member_id <= 0 || $instructor_id <= 0 ) {
			return false;
		}

		$clients_t = DbTables::clients();

		// WP user -> internal client id (UNIQUE KEY user_id).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Facade read; table via DbTables; value parameterized.
		$client_id = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE user_id = %d", $clients_t, $member_id ) );
		if ( null === $client_id ) {
			return false;
		}

		$sessions_t   = DbTables::sessions();
		$attendance_t = DbTables::attendance();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Facade read; tables via DbTables; values parameterized.
		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1
				 FROM %i s
				 INNER JOIN %i a ON a.session_id = s.id
				 WHERE s.instructor_id = %d
				   AND a.client_id = %d
				   AND a.status = 'attended'
				 LIMIT 1",
				$sessions_t,
				$attendance_t,
				$instructor_id,
				(int) $client_id
			)
		);

		return null !== $found;
	}

	/**
	 * Have these two people been in the same class?
	 *
	 * Added for Communities DM slice M5: a studio wanted members able to
	 * message "people who are in their classes", and Communities cannot answer
	 * that — a class roster is Booking's fact, and a Booking session is not a
	 * Communities Space. This is the smallest question that settles it.
	 *
	 * **Both ids are WP user ids**, unlike {@see self::has_attended()} whose
	 * second argument is a `ggrove_instructor` post id. The asymmetry there is
	 * inherent (an instructor of record IS a post); here both sides are simply
	 * people, so both are users.
	 *
	 * ⚠ **Attendance, not booking.** The join is `status = 'attended'` on both
	 * sides, matching `has_attended()`. Two people who each booked a class that
	 * one of them never turned up to were not in a room together, and this must
	 * not say they were — it is about to widen who may send a private message.
	 *
	 * ⚠ Symmetric by construction, and callers rely on it: Communities Gate 2
	 * is direction-agnostic, so `share_a_session( $a, $b )` and
	 * `share_a_session( $b, $a )` must never disagree.
	 *
	 * Query shape: resolve both users to client ids first (UNIQUE KEY user_id),
	 * then self-join attendance on `session_id` — the `session_booking` unique
	 * has `session_id` as its prefix, so both sides of the join are indexed.
	 */
	public static function share_a_session( int $member_a, int $member_b ): bool {
		global $wpdb;

		if ( $member_a <= 0 || $member_b <= 0 || $member_a === $member_b ) {
			return false;
		}

		$clients_t = DbTables::clients();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Facade read; table via DbTables; values parameterized.
		$client_a = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE user_id = %d", $clients_t, $member_a ) );
		if ( null === $client_a ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Facade read; table via DbTables; values parameterized.
		$client_b = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE user_id = %d", $clients_t, $member_b ) );
		if ( null === $client_b ) {
			return false;
		}

		$attendance_t = DbTables::attendance();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Facade read; table via DbTables; values parameterized.
		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1
				 FROM %i a
				 INNER JOIN %i b ON b.session_id = a.session_id
				 WHERE a.client_id = %d
				   AND b.client_id = %d
				   AND a.status = 'attended'
				   AND b.status = 'attended'
				 LIMIT 1",
				$attendance_t,
				$attendance_t,
				(int) $client_a,
				(int) $client_b
			)
		);

		return null !== $found;
	}
}
