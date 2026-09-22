<?php
/**
 * Data-access model for the gg_sessions table.
 *
 * No business logic lives here — that belongs in SessionService / BookingService.
 * All queries use $wpdb->prepare() and return raw row objects or arrays thereof.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Models;

use GatherGrove\Booking\Utilities\Uuid;

defined( 'ABSPATH' ) || exit;

final class Session {

	// ---------------------------------------------------------------------------
	// Lookups
	// ---------------------------------------------------------------------------

	/**
	 * Resolves a public handle (int id OR uuid string) into the int row id.
	 *
	 * Centralizes URL-parameter resolution per the Session D alignment
	 * work — controllers, widgets, and email-link emitters all route
	 * `?session_id=` and REST path params through this helper so a uuid
	 * and the legacy auto-increment id are interchangeable for the
	 * length of the backcompat window.
	 *
	 * The int-id branch is a passthrough — does NOT verify the row
	 * exists. Existence checks happen one layer up via `Session::find()`,
	 * and the duplication would just slow the hot path.
	 *
	 * @param mixed $handle Either an int (or numeric string) row id, or
	 *                      a 36-char uuid v4 string. Anything else
	 *                      returns 0.
	 *
	 * @return int Row id, or 0 if the uuid didn't match / int wasn't > 0.
	 */
	public static function resolve_handle( $handle ): int {
		if ( Uuid::looks_like( $handle ) ) {
			global $wpdb;

			$table = DbTables::sessions();
			$id    = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM %i WHERE uuid = %s LIMIT 1",
					$table,
					$handle
				)
			);

			return (int) $id;
		}

		return absint( $handle );
	}

	/**
	 * Returns a single session row by primary key, or null if not found.
	 *
	 * @param int $id  Row ID in gg_sessions.
	 *
	 * @return object|null
	 */
	public static function find( int $id ): ?object {
		global $wpdb;

		if ( $id <= 0 ) {
			return null;
		}

		$table = DbTables::sessions();
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE id = %d",
				$table,
				$id
			)
		);

		return $row ?: null;
	}

	/**
	 * Returns upcoming scheduled sessions with optional filters.
	 *
	 * Always filters for status = 'scheduled' and start_datetime > UTC_TIMESTAMP().
	 * Results are ordered by start_datetime ASC.
	 *
	 * @param int $class_id      Filter by class post ID (0 = any).
	 * @param int $location_id   Filter by location post ID (0 = any).
	 * @param int $instructor_id Filter by instructor post ID (0 = any).
	 * @param int $limit         Maximum rows to return (1–500).
	 * @param int $offset        Row offset for pagination.
	 *
	 * @return object[]
	 */
	public static function find_upcoming(
		int $class_id = 0,
		int $location_id = 0,
		int $instructor_id = 0,
		int $limit = 20,
		int $offset = 0
	): array {
		global $wpdb;

		$limit  = max( 1, min( $limit, 500 ) );
		$offset = max( 0, $offset );

		// One literal statement: each optional filter switches itself off at 0.
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i
				 WHERE status = 'scheduled'
				   AND start_datetime > UTC_TIMESTAMP()
				   AND ( %d = 0 OR class_id = %d )
				   AND ( %d = 0 OR location_id = %d )
				   AND ( %d = 0 OR instructor_id = %d )
				 ORDER BY start_datetime ASC
				 LIMIT %d OFFSET %d",
				DbTables::sessions(),
				$class_id,
				$class_id,
				$location_id,
				$location_id,
				$instructor_id,
				$instructor_id,
				$limit,
				$offset
			)
		);

		return $results ?: [];
	}

	/**
	 * Returns all sessions for a given class, optionally filtered to upcoming only.
	 *
	 * @param int  $class_id      ggrove_class post ID.
	 * @param bool $upcoming_only When true, limits to scheduled sessions in the future.
	 *
	 * @return object[]
	 */
	public static function find_by_class( int $class_id, bool $upcoming_only = true ): array {
		global $wpdb;

		if ( $class_id <= 0 ) {
			return [];
		}

		// The upcoming-only filter is a bound flag: 0 switches it off, so the
		// statement is one literal (wp.org Round 12).
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i
				 WHERE class_id = %d
				   AND ( %d = 0 OR ( status = 'scheduled' AND start_datetime > UTC_TIMESTAMP() ) )
				 ORDER BY start_datetime ASC",
				DbTables::sessions(),
				$class_id,
				(int) $upcoming_only
			)
		);

		return $results ?: [];
	}

	// ---------------------------------------------------------------------------
	// Mutations
	// ---------------------------------------------------------------------------

	/**
	 * Updates columns on a session row.
	 *
	 * @param int                  $id   Row primary key.
	 * @param array<string, mixed> $data Column => value pairs to update.
	 *
	 * @return bool  True on success or no-op, false on DB error.
	 */
	public static function update( int $id, array $data ): bool {
		global $wpdb;

		if ( $id <= 0 || empty( $data ) ) {
			return false;
		}

		$result = $wpdb->update(
			DbTables::sessions(),
			$data,
			[ 'id' => $id ]
		);

		return false !== $result;
	}
}
