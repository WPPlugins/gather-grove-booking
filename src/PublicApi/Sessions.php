<?php
/**
 * Cross-plugin session read/write facade — the pre-class-lobby seam.
 *
 * @package GatherGrove\Booking\PublicApi
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\PublicApi;

use GatherGrove\Booking\Models\DbTables;

defined( 'ABSPATH' ) || exit;

/**
 * The sanctioned cross-plugin surface for session reads and the
 * `pre_class_space_id` bridge column (core ADR 0012 Decision 3, payload P3) —
 * an in-process PHP facade, not REST loopback, in the `DbTables`-style
 * static shape. Booking exposes the contract without knowing Communities
 * exists; consumers guard with `class_exists`.
 *
 * Consumer today: Communities' pre-class lobby (bundle-handshakes §2.7 /
 * Communities Slice 7) — a JobRunner sweep asks for sessions starting soon
 * without a lobby, spawns a `pre_class` Space per session, records it via
 * {@see self::set_pre_class_space()}, and auto-adds the confirmed roster.
 *
 * **Id spaces (do not conflate):**
 * - Member ids returned here are **WP user ids** (data-model §2.1) — never
 *   Booking's internal `gg_clients.id`. Guest bookings and orphaned clients
 *   (no linked WP user) are skipped, matching the ActivityEmitter rule.
 * - `instructor_id` is the **`ggrove_instructor` post id** — the lead
 *   instructor of record (data-model §2.3; the team-teaching junction is
 *   deliberately not consulted cross-plugin). `instructor_user_id` is that
 *   instructor's linked WP user (`gg_instructor_user_id` meta), 0 when
 *   unlinked.
 *
 * All datetimes are MySQL `DATETIME` strings in UTC, compared against
 * `UTC_TIMESTAMP()` (the house convention across Session/cron queries).
 */
final class Sessions {

	/**
	 * Static facade — never instantiated.
	 */
	private function __construct() {
	}

	/**
	 * Sessions starting within the next `$within_minutes` that don't have a
	 * pre-class lobby yet — the §2.7 spawn-sweep read. `scheduled` sessions
	 * only (cancelled/completed/paused/archived never spawn a lobby).
	 *
	 * @param int $within_minutes Look-ahead window, clamped to 1–1440.
	 * @return list<array<string, mixed>> Session rows, soonest first — see
	 *                                    {@see self::hydrate()} for the shape.
	 */
	public static function upcoming_without_lobby( int $within_minutes = 30 ): array {
		global $wpdb;

		$within_minutes = max( 1, min( 1440, $within_minutes ) );
		$sessions_t     = DbTables::sessions();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Facade read; table via DbTables; values parameterized.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, class_id, instructor_id, start_datetime, end_datetime, status, cohort_id, pre_class_space_id, virtual_url
				 FROM %i
				 WHERE status = 'scheduled'
				   AND pre_class_space_id IS NULL
				   AND start_datetime >= UTC_TIMESTAMP()
				   AND start_datetime <= DATE_ADD( UTC_TIMESTAMP(), INTERVAL %d MINUTE )
				 ORDER BY start_datetime ASC",
				$sessions_t,
				$within_minutes
			),
			ARRAY_A
		);

		return array_map( [ self::class, 'hydrate' ], is_array( $rows ) ? $rows : [] );
	}

	/**
	 * One session by id, or null — the lobby sunset/reschedule support read
	 * (Communities re-checks `end_datetime` and `status` instead of trusting
	 * a value snapshotted at spawn time).
	 *
	 * @return array<string, mixed>|null See {@see self::hydrate()}.
	 */
	public static function find( int $session_id ): ?array {
		global $wpdb;

		if ( $session_id <= 0 ) {
			return null;
		}

		$sessions_t = DbTables::sessions();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Facade read; table via DbTables; id parameterized.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, class_id, instructor_id, start_datetime, end_datetime, status, cohort_id, pre_class_space_id, virtual_url
				 FROM %i WHERE id = %d",
				$sessions_t,
				$session_id
			),
			ARRAY_A
		);

		return is_array( $row ) ? self::hydrate( $row ) : null;
	}

	/**
	 * Record the lobby Space provisioned for a session. First write wins —
	 * the `pre_class_space_id IS NULL` guard makes sweep replays and
	 * duplicate spawns no-ops (the Courses `set_space_id` pattern). Returns
	 * true only when this call wrote the column.
	 */
	public static function set_pre_class_space( int $session_id, int $space_id ): bool {
		global $wpdb;

		if ( $session_id <= 0 || $space_id <= 0 ) {
			return false;
		}

		$sessions_t = DbTables::sessions();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Facade write; table via DbTables; values parameterized.
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET pre_class_space_id = %d WHERE id = %d AND pre_class_space_id IS NULL",
				$sessions_t,
				$space_id,
				$session_id
			)
		);

		return is_int( $updated ) && $updated > 0;
	}

	/**
	 * Clear the lobby binding (e.g. the lobby Space was purged after its
	 * retention window and the session — rescheduled — should be eligible to
	 * spawn a fresh one). Returns true when a non-null value was cleared.
	 */
	public static function clear_pre_class_space( int $session_id ): bool {
		global $wpdb;

		if ( $session_id <= 0 ) {
			return false;
		}

		$sessions_t = DbTables::sessions();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Facade write; table via DbTables; id parameterized.
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET pre_class_space_id = NULL WHERE id = %d AND pre_class_space_id IS NOT NULL",
				$sessions_t,
				$session_id
			)
		);

		return is_int( $updated ) && $updated > 0;
	}

	/**
	 * The confirmed roster for a session — who belongs in its lobby.
	 *
	 * `member_ids` are WP user ids for bookings with `status = 'confirmed'`
	 * (the house "will attend" state; `attended`/`no_show` are post-session
	 * terminals). Guest bookings (`client_id` NULL) and clients without a
	 * linked WP user resolve to nothing and are skipped — a lobby can only
	 * hold real members (ADR 0012 open decision 1: ids, not display tuples —
	 * consumers resolve display data from the WP user).
	 *
	 * @return array{member_ids: list<int>, instructor_id: int, instructor_user_id: int}
	 */
	public static function confirmed_roster( int $session_id ): array {
		global $wpdb;

		$empty = [
			'member_ids'         => [],
			'instructor_id'      => 0,
			'instructor_user_id' => 0,
		];

		if ( $session_id <= 0 ) {
			return $empty;
		}

		$session = self::find( $session_id );
		if ( null === $session ) {
			return $empty;
		}

		$bookings_t = DbTables::bookings();
		$clients_t  = DbTables::clients();

		// Hits bookings' session_status composite; clients joins on its PK.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Facade read; tables via DbTables; values parameterized.
		$user_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT c.user_id
				 FROM %i b
				 INNER JOIN %i c ON c.id = b.client_id
				 WHERE b.session_id = %d AND b.status = 'confirmed'
				   AND c.user_id IS NOT NULL AND c.user_id > 0
				 ORDER BY c.user_id ASC",
				$bookings_t,
				$clients_t,
				$session_id
			)
		);

		return [
			'member_ids'         => array_map( 'intval', is_array( $user_ids ) ? $user_ids : [] ),
			'instructor_id'      => (int) $session['instructor_id'],
			'instructor_user_id' => (int) $session['instructor_user_id'],
		];
	}

	/**
	 * Normalize a raw session row into the facade shape. `title` is the
	 * parent class's post title, best-effort ('' when the post is gone) —
	 * so a lobby can be named "Pre-class: Vinyasa Flow" without the
	 * consumer touching Booking's CPTs.
	 *
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private static function hydrate( array $row ): array {
		$instructor_id = (int) $row['instructor_id'];

		return [
			'id'                 => (int) $row['id'],
			'title'              => (string) get_the_title( (int) $row['class_id'] ),
			'start_datetime'     => (string) $row['start_datetime'],
			'end_datetime'       => (string) $row['end_datetime'],
			'status'             => (string) $row['status'],
			'instructor_id'      => $instructor_id,
			'instructor_user_id' => $instructor_id > 0 ? (int) get_post_meta( $instructor_id, 'gg_instructor_user_id', true ) : 0,
			'cohort_id'          => null === $row['cohort_id'] ? null : (int) $row['cohort_id'],
			'pre_class_space_id' => null === $row['pre_class_space_id'] ? null : (int) $row['pre_class_space_id'],
			'virtual_url'        => null === ( $row['virtual_url'] ?? null ) ? null : (string) $row['virtual_url'],
		];
	}
}
