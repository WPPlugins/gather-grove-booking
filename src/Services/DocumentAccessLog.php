<?php
/**
 * DocumentAccessLog — who looked at a client's documents (1.272.0, rule 240).
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;

/**
 * A medical certificate is health data, so the studio should be able to say
 * who opened it. Every view, upload, change of expiry date and deletion of a
 * client document writes one row; the client's Documents tab shows them.
 *
 * Append-only: nothing in the UI edits or removes a row. A deleted document
 * keeps its rows (`detail` holds its name); they go only with the client's
 * personal data (MemberPrivacy erase). Recording never blocks the action it
 * records: a failed insert is not a reason to refuse a download.
 */
final class DocumentAccessLog {

	public const ACTION_VIEW   = 'view';
	public const ACTION_UPLOAD = 'upload';
	public const ACTION_EXPIRY = 'expiry';
	public const ACTION_DELETE = 'delete';

	/**
	 * Records one action on a document by the current user.
	 */
	public static function record( string $action, int $document_id, int $client_id, string $detail = '' ): void {
		if ( $client_id <= 0 ) {
			return;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert(
			DbTables::document_access_log(),
			[
				'document_id' => max( 0, $document_id ),
				'client_id'   => $client_id,
				'user_id'     => get_current_user_id(),
				'action'      => substr( $action, 0, 20 ),
				'detail'      => mb_substr( $detail, 0, 255 ),
				'created_at'  => current_time( 'mysql', true ),
			],
			[ '%d', '%d', '%d', '%s', '%s', '%s' ]
		);
	}

	/**
	 * The client's most recent entries, newest first, with who did it.
	 *
	 * @return list<object>
	 */
	public static function for_client( int $client_id, int $limit = 50 ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT l.*, u.display_name AS user_name
			 FROM %i l
			 LEFT JOIN {$wpdb->users} u ON u.ID = l.user_id
			 WHERE l.client_id = %d
			 ORDER BY l.created_at DESC, l.id DESC
			 LIMIT %d",
			DbTables::document_access_log(),
			$client_id,
			max( 1, min( 500, $limit ) )
		) );
		return is_array( $rows ) ? $rows : [];
	}

	/** Removes a client's entries (personal-data erasure only). */
	public static function erase_for_clients( array $client_ids ): int {
		$client_ids = array_values( array_filter( array_map( 'intval', $client_ids ) ) );
		if ( [] === $client_ids ) {
			return 0;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders
		return (int) $wpdb->query( $wpdb->prepare(
			'DELETE FROM %i WHERE client_id IN ( ' . implode( ',', array_fill( 0, count( $client_ids ), '%d' ) ) . ' )',
			array_merge( [ DbTables::document_access_log() ], $client_ids )
		) );
	}

	/** The action as staff read it. */
	public static function label( string $action ): string {
		switch ( $action ) {
			case self::ACTION_VIEW:
				return __( 'Opened', 'gather-grove-booking' );
			case self::ACTION_UPLOAD:
				return __( 'Uploaded', 'gather-grove-booking' );
			case self::ACTION_EXPIRY:
				return __( 'Expiry date changed', 'gather-grove-booking' );
			case self::ACTION_DELETE:
				return __( 'Deleted', 'gather-grove-booking' );
			default:
				return $action;
		}
	}
}
