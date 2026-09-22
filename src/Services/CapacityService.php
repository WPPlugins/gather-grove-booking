<?php
/**
 * Session capacity queries — display use only.
 *
 * All methods here perform non-locking reads and MUST NOT be used to gate
 * booking decisions.  The authoritative seat check happens inside
 * BookingService::create_booking() via SELECT … FOR UPDATE within a DB
 * transaction.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

use GatherGrove\Booking\Models\DbTables;

defined( 'ABSPATH' ) || exit;

final class CapacityService {

	// ---------------------------------------------------------------------------
	// Public API
	// ---------------------------------------------------------------------------

	/**
	 * True when $capacity means "unlimited seats".
	 *
	 * A capacity of 0 is the documented "unlimited" sentinel (ClassService
	 * meta contract: `capacity int (>= 0; 0 = unlimited)`). This is the single
	 * source of truth for that convention — every seat gate and render surface
	 * must route through here (or {@see self::is_full()}) rather than comparing
	 * seats_taken against capacity directly, which silently turns unlimited
	 * sessions into permanently-full ones.
	 *
	 * @param int $capacity  Session/class capacity value.
	 *
	 * @return bool
	 */
	public static function is_unlimited( int $capacity ): bool {
		return $capacity <= 0;
	}

	/**
	 * Shared fullness predicate — unlimited sessions are never full.
	 *
	 * @param int $capacity     Session capacity (0 = unlimited).
	 * @param int $seats_taken  Seats currently taken.
	 *
	 * @return bool
	 */
	public static function is_full( int $capacity, int $seats_taken ): bool {
		return ! self::is_unlimited( $capacity ) && $seats_taken >= $capacity;
	}

	/**
	 * Returns the number of seats still available for display purposes.
	 *
	 * Returns 0 if the session does not exist or its status is not 'scheduled'.
	 * Returns PHP_INT_MAX for unlimited (capacity 0) sessions — callers that
	 * display seat counts should check {@see self::is_unlimited()} first.
	 * Non-locking read — do NOT use this to gate booking logic.
	 *
	 * @param int $session_id  Row ID in gg_sessions.
	 *
	 * @return int
	 */
	public static function get_available_seats( int $session_id ): int {
		$session = self::fetch_session( $session_id );

		if ( null === $session || 'scheduled' !== $session->status ) {
			return 0;
		}

		if ( self::is_unlimited( (int) $session->capacity ) ) {
			return PHP_INT_MAX;
		}

		$available = (int) $session->capacity - (int) $session->seats_taken;

		return max( 0, $available );
	}

	/**
	 * Returns true if the session exists, is scheduled, starts in the future,
	 * and still has at least one seat available.
	 *
	 * Non-locking read — for pre-booking UI checks only.
	 *
	 * @param int $session_id  Row ID in gg_sessions.
	 *
	 * @return bool
	 */
	public static function is_session_bookable( int $session_id ): bool {
		$session = self::fetch_session( $session_id );

		if ( null === $session ) {
			return false;
		}

		if ( 'scheduled' !== $session->status ) {
			return false;
		}

		// All datetimes stored as UTC — compare against current UTC time.
		if ( strtotime( $session->start_datetime ) <= time() ) {
			return false;
		}

		return ! self::is_full( (int) $session->capacity, (int) $session->seats_taken );
	}

	/**
	 * Returns a status snapshot for a session — useful for API responses and
	 * front-end availability displays.
	 *
	 * Returns an array of zeros/false/empty string if the session is not found.
	 *
	 * @param int $session_id  Row ID in gg_sessions.
	 *
	 * @return array{
	 *   session_id: int,
	 *   capacity: int,
	 *   seats_taken: int,
	 *   seats_available: int,
	 *   is_unlimited: bool,
	 *   is_bookable: bool,
	 *   status: string,
	 * }
	 */
	public static function get_session_status( int $session_id ): array {
		$empty = [
			'session_id'      => $session_id,
			'capacity'        => 0,
			'seats_taken'     => 0,
			'seats_available' => 0,
			'is_unlimited'    => false,
			'is_bookable'     => false,
			'status'          => '',
		];

		$session = self::fetch_session( $session_id );

		if ( null === $session ) {
			return $empty;
		}

		$capacity        = (int) $session->capacity;
		$seats_taken     = (int) $session->seats_taken;
		$is_unlimited    = self::is_unlimited( $capacity );
		$seats_available = $is_unlimited ? PHP_INT_MAX : max( 0, $capacity - $seats_taken );
		$is_bookable     = (
			'scheduled' === $session->status
			&& strtotime( $session->start_datetime ) > time()
			&& ! self::is_full( $capacity, $seats_taken )
		);

		return [
			'session_id'      => (int) $session->id,
			'capacity'        => $capacity,
			'seats_taken'     => $seats_taken,
			'seats_available' => $seats_available,
			'is_unlimited'    => $is_unlimited,
			'is_bookable'     => $is_bookable,
			'status'          => $session->status,
		];
	}

	// ---------------------------------------------------------------------------
	// Private helpers
	// ---------------------------------------------------------------------------

	/**
	 * Fetches a session row without a lock.
	 *
	 * @param int $session_id  Row ID in gg_sessions.
	 *
	 * @return object|null
	 */
	private static function fetch_session( int $session_id ): ?object {
		global $wpdb;

		if ( $session_id <= 0 ) {
			return null;
		}

		$table = DbTables::sessions();
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, status, capacity, seats_taken, start_datetime
				 FROM %i
				 WHERE id = %d",
				$table,
				$session_id
			)
		);

		return $row ?: null;
	}
}
