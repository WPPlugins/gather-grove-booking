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
