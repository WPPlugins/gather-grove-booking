<?php
/**
 * Data-access model for the gg_bookings table.
 *
 * No business logic lives here — that belongs in BookingService.
 * All queries use $wpdb->prepare() and sanitize all inputs before use.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Models;

use GatherGrove\Booking\Utilities\Uuid;

defined( 'ABSPATH' ) || exit;

final class Booking {

	/**
	 * Resolves a public handle (int id OR uuid string) into the int row id.
	 *
	 * See `Session::resolve_handle()` for the contract; this is the
	 * gg_bookings sibling.
	 *
	 * @param mixed $handle Either an int (or numeric string) row id, or
	 *                      a 36-char uuid v4 string.
	 *
	 * @return int Row id, or 0 if not found / not a valid handle.
	 */
	public static function resolve_handle( $handle ): int {
		if ( Uuid::looks_like( $handle ) ) {
			global $wpdb;

			$table = DbTables::bookings();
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
	 * Allowed values for the status column.
	 *
	 * @var string[]
	 */
	private const VALID_STATUSES = [
		'confirmed',
		'cancelled',
		'waitlisted',
		'attended',
		'no_show',
		'late_cancel',
	];

	// ---------------------------------------------------------------------------
	// Lookups
	// ---------------------------------------------------------------------------

	/**
	 * Returns a single booking row by primary key, or null if not found.
	 *
	 * @param int $id  Row ID in gg_bookings.
	 *
	 * @return object|null
	 */
	public static function find( int $id ): ?object {
		global $wpdb;

		if ( $id <= 0 ) {
			return null;
		}

		$table = DbTables::bookings();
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
	 * Returns booking rows for a session, optionally filtered by status.
	 *
	 * @param int    $session_id  Row ID in gg_sessions.
	 * @param string $status      Optional status filter; must be a known value.
	 *
	 * @return object[]
	 */
	public static function find_by_session( int $session_id, string $status = '' ): array {
		global $wpdb;

		if ( $session_id <= 0 ) {
			return [];
		}

		if ( '' !== $status && ! in_array( $status, self::VALID_STATUSES, true ) ) {
			return [];
		}

		// The status filter switches itself off when empty, so this is one literal.
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE session_id = %d AND ( %s = '' OR status = %s ) ORDER BY created_at ASC",
				DbTables::bookings(),
				$session_id,
				$status,
				$status
			)
		);

		return $results ?: [];
	}

	/**
	 * Returns booking rows for a client, optionally filtered by status.
	 *
	 * @param int    $client_id  WP user ID.
	 * @param string $status     Optional status filter; must be a known value.
	 *
	 * @return object[]
	 */
	public static function find_by_client( int $client_id, string $status = '' ): array {
		global $wpdb;

		if ( $client_id <= 0 ) {
			return [];
		}

		if ( '' !== $status && ! in_array( $status, self::VALID_STATUSES, true ) ) {
			return [];
		}

		// The optional status filter is a bound flag: '' switches it off, so the
		// statement is one literal (wp.org Round 12).
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i
				 WHERE client_id = %d
				   AND ( %s = '' OR status = %s )
				 ORDER BY created_at DESC",
				DbTables::bookings(),
				$client_id,
				$status,
				$status
			)
		);

		return $results ?: [];
	}

	/**
	 * Returns all bookings associated with a guest email address.
	 *
	 * @param string $email  Guest email to look up.
	 *
	 * @return object[]
	 */
	public static function find_by_guest_email( string $email ): array {
		global $wpdb;

		$email = sanitize_email( $email );

		if ( '' === $email ) {
			return [];
		}

		$table   = DbTables::bookings();
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE guest_email = %s ORDER BY created_at DESC",
				$table,
				$email
			)
		);

		return $results ?: [];
	}

	// ---------------------------------------------------------------------------
	// Mutations
	// ---------------------------------------------------------------------------

	/**
	 * Inserts a new booking row and returns the inserted row ID.
	 *
	 * @param array<string, mixed> $data  Column => value pairs.
	 *
	 * @return int  New row ID, or 0 on failure.
	 */
	public static function create( array $data ): int {
		global $wpdb;

		if ( empty( $data ) ) {
			return 0;
		}

		if ( empty( $data['uuid'] ) ) {
			$data['uuid'] = Uuid::generate();
		}

		$result = $wpdb->insert( DbTables::bookings(), $data );

		return ( false !== $result ) ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Updates columns on a booking row.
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
			DbTables::bookings(),
			$data,
			[ 'id' => $id ]
		);

		return false !== $result;
	}

	// ---------------------------------------------------------------------------
	// Existence checks (non-locking — for duplicate-booking guard only)
	// ---------------------------------------------------------------------------

	/**
	 * Returns true if the client already has a confirmed booking for this session.
	 *
	 * @param int $session_id  Row ID in gg_sessions.
	 * @param int $client_id   WP user ID.
	 *
	 * @return bool
	 */
	public static function exists_for_session_and_client( int $session_id, int $client_id ): bool {
		global $wpdb;

		if ( $session_id <= 0 || $client_id <= 0 ) {
			return false;
		}

		// Exclude bookings with pending payment — these are stuck from a failed
		// payment attempt and should not block a retry booking.
		$table = DbTables::bookings();
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				 WHERE session_id = %d
				   AND client_id = %d
				   AND status = 'confirmed'
				   AND payment_status != 'pending'",
				$table,
				$session_id,
				$client_id
			)
		);

		return $count > 0;
	}

	/**
	 * Returns true if the guest email already has a confirmed booking for this session.
	 *
	 * @param int    $session_id  Row ID in gg_sessions.
	 * @param string $email       Guest email address.
	 *
	 * @return bool
	 */
	public static function exists_for_session_and_email( int $session_id, string $email ): bool {
		global $wpdb;

		$email = sanitize_email( $email );

		if ( $session_id <= 0 || '' === $email ) {
			return false;
		}

		$table = DbTables::bookings();
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				 WHERE session_id = %d AND guest_email = %s AND status = 'confirmed'",
				$table,
				$session_id,
				$email
			)
		);

		return $count > 0;
	}
}
