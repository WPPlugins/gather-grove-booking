<?php
/**
 * ServiceProviders — who can be booked for a service (appointments A3).
 *
 * The list lives in gg_service_providers, one row per provider, lowest
 * priority first. A service with no rows (one created before the A3
 * migration ran, or whose list was never edited) falls back to its single
 * `gg_service_instructor_id` meta, so the two can never disagree about a
 * one-provider service. `primary()` — the first provider — is what every
 * caller that knows only one provider (emails, tags, the dashboard) reads.
 *
 * Release A3.1 only writes and reads the list; the slot engine starts using
 * it in A3.2.
 *
 * @package GatherGrove\Booking\Services\Slots
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services\Slots;

use GatherGrove\Booking\Models\DbTables;

defined( 'ABSPATH' ) || exit;

final class ServiceProviders {

	private static bool $syncing = false;

	/**
	 * Keeps a one-provider list in step with the single-provider meta,
	 * whoever writes it (the service screen, REST, an import). A list of
	 * several providers is the list's own business and is left alone.
	 */
	public static function register_hooks(): void {
		foreach ( [ 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ] as $hook ) {
			add_action( $hook, [ self::class, 'on_meta_change' ], 10, 4 );
		}
	}

	/**
	 * @param mixed $meta_ids
	 * @param mixed $value
	 */
	public static function on_meta_change( $meta_ids, $object_id, $meta_key, $value = null ): void {
		if ( 'gg_service_instructor_id' !== $meta_key || self::$syncing || 'ggrove_service' !== get_post_type( (int) $object_id ) ) {
			return;
		}
		global $wpdb;
		$rows = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE service_id = %d', DbTables::service_providers(), (int) $object_id ) );
		if ( $rows > 1 ) {
			return;
		}
		// Mirror the field as written: the list follows it, it never rewrites it.
		$id = (int) get_post_meta( (int) $object_id, 'gg_service_instructor_id', true );
		self::replace_rows( (int) $object_id, $id > 0 ? [ $id ] : [] );
	}

	/**
	 * Active provider ids, in priority order.
	 *
	 * @return list<int>
	 */
	public static function for_service( int $service_id ): array {
		global $wpdb;
		if ( $service_id <= 0 ) {
			return [];
		}

		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT instructor_id FROM %i WHERE service_id = %d AND active = 1 ORDER BY priority ASC, id ASC',
				DbTables::service_providers(),
				$service_id
			)
		);
		$ids = array_values( array_filter( array_map( 'intval', (array) $ids ) ) );
		if ( [] !== $ids ) {
			return $ids;
		}

		$meta = (int) get_post_meta( $service_id, 'gg_service_instructor_id', true );
		return $meta > 0 ? [ $meta ] : [];
	}

	/** The first provider, or 0 for a service nobody is assigned to. */
	public static function primary( int $service_id ): int {
		return self::for_service( $service_id )[0] ?? 0;
	}

	/**
	 * Replaces a service's list (in the given order) and keeps the legacy
	 * single-provider meta pointing at the first one.
	 *
	 * @param list<int> $instructor_ids
	 */
	public static function save( int $service_id, array $instructor_ids ): void {
		global $wpdb;
		if ( $service_id <= 0 ) {
			return;
		}

		$ids = [];
		foreach ( $instructor_ids as $id ) {
			$id = (int) $id;
			if ( $id > 0 && ! in_array( $id, $ids, true ) && 'ggrove_instructor' === get_post_type( $id ) ) {
				$ids[] = $id;
			}
		}

		self::replace_rows( $service_id, $ids );

		self::$syncing = true;
		try {
			update_post_meta( $service_id, 'gg_service_instructor_id', $ids[0] ?? 0 );
		} finally {
			self::$syncing = false;
		}
	}

	/**
	 * The service's rows become exactly these ids, in this order.
	 *
	 * @param list<int> $ids
	 */
	private static function replace_rows( int $service_id, array $ids ): void {
		global $wpdb;
		$table = DbTables::service_providers();
		$wpdb->delete( $table, [ 'service_id' => $service_id ], [ '%d' ] );
		foreach ( array_values( $ids ) as $priority => $id ) {
			$wpdb->insert(
				$table,
				[ 'service_id' => $service_id, 'instructor_id' => (int) $id, 'priority' => $priority, 'active' => 1, 'created_at' => gmdate( 'Y-m-d H:i:s' ) ],
				[ '%d', '%d', '%d', '%d', '%s' ]
			);
		}
	}
}
