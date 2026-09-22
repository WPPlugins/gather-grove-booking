<?php
declare( strict_types=1 );

namespace GatherGrove\Booking\Models;

use GatherGrove\Booking\Utilities\Uuid;

defined( 'ABSPATH' ) || exit;

final class WaiverSignature {

	/**
	 * Find the most recent signature for a client+waiver pair.
	 */
	public static function find_latest( int $client_id, int $waiver_id ): ?\stdClass {
		global $wpdb;
		$table = DbTables::waiver_signatures();
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i
				 WHERE client_id = %d AND waiver_id = %d
				 ORDER BY signed_at DESC
				 LIMIT 1",
				$table,
				$client_id,
				$waiver_id
			)
		);
		return $row ?: null;
	}

	/**
	 * Insert a new signature record.
	 *
	 * @return int Inserted row ID, or 0 on failure.
	 */
	public static function create( int $client_id, int $waiver_id, string $version, string $ip, string $method = 'online' ): int {
		global $wpdb;
		$wpdb->insert(
			DbTables::waiver_signatures(),
			[
				'uuid'           => Uuid::generate(),
				'client_id'      => $client_id,
				'waiver_id'      => $waiver_id,
				'version_signed' => $version,
				'signed_at'      => current_time( 'mysql', true ),
				'ip_address'     => $ip,
				'method'         => $method,
			],
			[ '%s', '%d', '%d', '%s', '%s', '%s', '%s' ]
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Get all signatures for a client, newest first.
	 *
	 * @return \stdClass[]
	 */
	public static function get_for_client( int $client_id ): array {
		global $wpdb;
		$table = DbTables::waiver_signatures();
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ws.*, p.post_title AS waiver_title
				 FROM %i ws
				 LEFT JOIN {$wpdb->posts} p ON p.ID = ws.waiver_id
				 WHERE ws.client_id = %d
				 ORDER BY ws.signed_at DESC",
				$table,
				$client_id
			)
		) ?: [];
	}
}
