<?php
/**
 * Data-access model for the gg_waitlist table.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Models;

use GatherGrove\Booking\Utilities\Uuid;

defined( 'ABSPATH' ) || exit;

final class Waitlist {

	/**
	 * Resolves a public handle (int id OR uuid string) into the int row id.
	 *
	 * See `Session::resolve_handle()` for the contract; this is the
	 * gg_waitlist sibling — used to look up waitlist offers from the
	 * `?wl={uuid}` URL parameter and from the REST `/waitlist/{id}/leave`
	 * path param.
	 *
	 * @param mixed $handle Either an int (or numeric string) row id, or
	 *                      a 36-char uuid v4 string.
	 *
	 * @return int Row id, or 0 if not found / not a valid handle.
	 */
	public static function resolve_handle( $handle ): int {
		if ( Uuid::looks_like( $handle ) ) {
			global $wpdb;

			$table = DbTables::waitlist();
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

	// TODO: Implement query methods (find_by_session, next_in_queue, etc.).
}
