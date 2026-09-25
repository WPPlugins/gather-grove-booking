<?php
declare( strict_types=1 );

namespace GatherGrove\Booking\Models;

use GatherGrove\Booking\Utilities\Uuid;

defined( 'ABSPATH' ) || exit;

final class WaiverSignature {

	/**
	 * Find the most recent signature for a client+waiver pair.
	 */
	/**
	 * Latest signature per client for one waiver, for a SET of clients, in one
	 * query — keyed by client_id; clients with no signature are absent.
	 *
	 * The batch form of {@see find_latest()}: same "newest signed_at wins"
	 * rule (ascending order, last write per client wins), so a roster or a
	 * page of attendees costs one statement instead of one per person.
	 *
	 * @param int[] $client_ids
	 * @return array<int, \stdClass>
	 */
	public static function find_latest_many( array $client_ids, int $waiver_id ): array {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $client_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( [] === $ids || $waiver_id <= 0 ) {
			return [];
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i
				 WHERE waiver_id = %d AND FIND_IN_SET( client_id, %s )
				 ORDER BY signed_at ASC",
				DbTables::waiver_signatures(),
				$waiver_id,
				implode( ',', $ids )
			)
		);

		$map = [];
		foreach ( (array) $rows as $row ) {
			$map[ (int) $row->client_id ] = $row;
		}

		return $map;
	}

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
	 * @param string $entry_uuid The Gather Grove Forms submission this signature
	 *                           was recorded from, when the waiver delegates its
	 *                           content to a form (Form-as-Waiver). Empty for an
	 *                           ordinary content+signature waiver, and stored as
	 *                           SQL NULL — "not signed through a form" is a real
	 *                           state, and '' would blur it with a lost pointer.
	 * @return int Inserted row ID, or 0 on failure.
	 */
	public static function create( int $client_id, int $waiver_id, string $version, string $ip, string $method = 'online', string $entry_uuid = '' ): int {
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
				'entry_uuid'     => '' !== $entry_uuid ? $entry_uuid : null,
			],
			[ '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%s' ]
		);

		$row_id = (int) $wpdb->insert_id;

		if ( $row_id > 0 ) {
			/**
			 * A waiver signature was recorded — by ANY route: the booking gate,
			 * the portal, the sign-ahead page, a reminder link, a guest-seat
			 * link, a completed form, or staff recording a paper copy.
			 *
			 * This is the one choke point every signature passes through, so
			 * listeners (the "⚠ Waiver pending" note clean-up, 1.188.0) need no
			 * per-surface wiring and cannot miss a route added later.
			 *
			 * @param int    $client_id gg_clients.id the signature is for.
			 * @param int    $waiver_id Waiver post id.
			 * @param string $version   Version signed.
			 * @param int    $row_id    New gg_waiver_signatures row id.
			 * @param string $method    'online' | 'manual'.
			 */
			do_action( 'gather_grove_booking_waiver_signed', $client_id, $waiver_id, $version, $row_id, $method );
		}

		return $row_id;
	}

	/**
	 * The signature recorded from a given Forms submission, or null.
	 *
	 * The bridge's idempotency guard: `entry_created` is an action, and an action
	 * that fires twice for one entry must not produce two signatures. Asking
	 * whether THIS entry already wrote one is exact, where a
	 * has_valid_signature() check alone is not — a member may legitimately hold
	 * an earlier valid signature for the same waiver.
	 */
	public static function find_by_entry_uuid( string $entry_uuid ): ?\stdClass {
		if ( '' === $entry_uuid ) {
			return null;
		}

		global $wpdb;
		$table = DbTables::waiver_signatures();
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE entry_uuid = %s LIMIT 1",
				$table,
				$entry_uuid
			)
		);

		return $row ?: null;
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
