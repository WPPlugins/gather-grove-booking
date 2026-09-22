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
}
