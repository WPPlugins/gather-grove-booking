<?php
/**
 * RecordingEligibility — Booking's answer to Courses' recording-policy seam
 * (courses-spec §3.2; issue #234).
 *
 * A Courses lesson carries a `recording_policy`: `always_show`,
 * `requires_attendance` or `cohort_only`. Courses resolves `always_show` off
 * its own course read and, for the other two, asks
 * `gather_grove/courses/recording_eligible` — the read-time seam it left for
 * "the attendance/cohort owner" so it never couples to Booking's attendance
 * data. Nothing implemented the filter, so both policies denied everyone: the
 * recording and its "Mark as watched" button stayed hidden for every member,
 * including the ones who attended.
 *
 * Booking owns attendance, so the filter lives here:
 *
 *   - `requires_attendance` — the member has an attendance row for that Session
 *     with status `attended` (a front-desk / instructor check-in, or the nightly
 *     seed in {@see \GatherGrove\Booking\Cron\SessionCompletionJob}). Member →
 *     client resolves through `gg_clients.user_id`, the same identity the
 *     nightly job uses to fire `attendance_recorded` (ADR 0003 §1).
 *   - `cohort_only` — the Session names a cohort (`sessions.cohort_id`, set by
 *     "Link to Course") and the member holds an active enrollment in that cohort
 *     — a guarded read of the Courses-owned `gg_courses_enrollments` table
 *     (data-model §6.1); with the table absent the answer is no.
 *
 * Any other policy, or an incoming `true`, passes through untouched — this
 * filter only ever widens what Courses already decided.
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;

final class RecordingEligibility {

	/** Courses' read-time seam (RecordingResolver::ELIGIBILITY_FILTER). */
	public const FILTER = 'gather_grove/courses/recording_eligible';

	public const POLICY_REQUIRES_ATTENDANCE = 'requires_attendance';
	public const POLICY_COHORT_ONLY         = 'cohort_only';

	public function register_hooks(): void {
		add_filter( self::FILTER, array( $this, 'filter_eligible' ), 10, 4 );
	}

	/**
	 * Filter callback. Signature mirrors the Courses seam exactly:
	 * ( bool $eligible, int $member_id, int $session_id, string $recording_policy ).
	 *
	 * @param mixed $eligible         Courses' answer so far (true only for always_show).
	 * @param mixed $member_id        WP user id of the viewing member.
	 * @param mixed $session_id       The Session holding the recording.
	 * @param mixed $recording_policy The lesson's recording policy.
	 * @return mixed The incoming value, or true when Booking can grant it.
	 */
	public function filter_eligible( mixed $eligible, mixed $member_id, mixed $session_id, mixed $recording_policy ): mixed {
		if ( true === $eligible ) {
			return $eligible;
		}

		$member_id  = absint( $member_id );
		$session_id = absint( $session_id );
		$policy     = (string) $recording_policy;

		if ( $member_id <= 0 || $session_id <= 0 ) {
			return $eligible;
		}

		if ( self::POLICY_REQUIRES_ATTENDANCE === $policy ) {
			return self::member_attended( $member_id, $session_id ) ? true : $eligible;
		}

		if ( self::POLICY_COHORT_ONLY === $policy ) {
			return self::member_in_session_cohort( $member_id, $session_id ) ? true : $eligible;
		}

		return $eligible;
	}

	/**
	 * Did this member attend the Session? True on an `attended` attendance row
	 * whose client links to the member's WP user.
	 */
	public static function member_attended( int $member_id, int $session_id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- attendance read; both tables Booking-owned, bound as identifiers.
		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT a.id
				 FROM %i a
				 INNER JOIN %i c ON c.id = a.client_id
				 WHERE a.session_id = %d
				   AND a.status = 'attended'
				   AND c.user_id = %d
				 LIMIT 1",
				DbTables::attendance(),
				DbTables::clients(),
				$session_id,
				$member_id
			)
		);

		return null !== $found && '' !== (string) $found;
	}

	/**
	 * Is this member an active enrollee of the Session's cohort? False when the
	 * Session names no cohort, or when Courses' enrollments table is absent.
	 */
	public static function member_in_session_cohort( int $member_id, int $session_id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Booking-owned sessions read.
		$cohort_id = absint( $wpdb->get_var( $wpdb->prepare( 'SELECT cohort_id FROM %i WHERE id = %d LIMIT 1', DbTables::sessions(), $session_id ) ) );
		if ( $cohort_id <= 0 ) {
			return false;
		}

		$enrollments = $wpdb->prefix . 'gg_courses_enrollments';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- cross-plugin table existence probe.
		if ( $enrollments !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $enrollments ) ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Courses-owned table read (data-model §6.1).
		$found = $wpdb->get_var(
			$wpdb->prepare( // %i-parity: dynamic (Courses-owned table built from the prefix)
				"SELECT id FROM %i WHERE member_id = %d AND cohort_id = %d AND status = 'active' LIMIT 1",
				$enrollments,
				$member_id,
				$cohort_id
			)
		);

		return null !== $found && '' !== (string) $found;
	}
}
