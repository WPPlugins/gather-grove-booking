<?php
declare( strict_types=1 );

namespace GatherGrove\Booking\Models;

defined( 'ABSPATH' ) || exit;

final class ClientDocument {

	public static function get_for_client( int $client_id ): array {
		global $wpdb;
		$table = DbTables::client_documents();
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT d.*, u.display_name AS uploaded_by_name
				 FROM %i d
				 LEFT JOIN {$wpdb->users} u ON u.ID = d.uploaded_by
				 WHERE d.client_id = %d
				 ORDER BY d.uploaded_at DESC",
				$table,
				$client_id
			)
		) ?: [];
	}

	public static function find( int $id ): ?\stdClass {
		global $wpdb;
		$table = DbTables::client_documents();
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE id = %d",
				$table,
				$id
			)
		);
		return $row ?: null;
	}

	public static function create(
		int $client_id,
		string $filename,
		string $original_name,
		string $label,
		string $file_type,
		int $file_size,
		int $uploaded_by,
		?string $expires_on = null
	): int {
		global $wpdb;
		$row     = [
			'client_id'     => $client_id,
			'filename'      => $filename,
			'original_name' => $original_name,
			'label'         => $label,
			'file_type'     => $file_type,
			'file_size'     => $file_size,
			'uploaded_by'   => $uploaded_by,
			'uploaded_at'   => current_time( 'mysql', true ),
		];
		$formats = [ '%d', '%s', '%s', '%s', '%s', '%d', '%d', '%s' ];
		// Only written when set, so an install whose expires_on migration
		// hasn't run yet still stores documents.
		if ( null !== $expires_on ) {
			$row['expires_on'] = $expires_on;
			$formats[]         = '%s';
		}
		$wpdb->insert( DbTables::client_documents(), $row, $formats );
		return (int) $wpdb->insert_id;
	}

	/**
	 * Sets (or clears, with null) the date a document stops being valid
	 * (rule 240).
	 */
	public static function set_expiry( int $id, ?string $expires_on ): bool {
		global $wpdb;
		$table = DbTables::client_documents();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		// A new date clears what was already sent, so its reminders go out
		// afresh (ExpiringDocuments::due_reminders()).
		$done = null === $expires_on
			? $wpdb->query( $wpdb->prepare( 'UPDATE %i SET expires_on = NULL, expiry_notified = NULL WHERE id = %d', $table, $id ) )
			: $wpdb->query( $wpdb->prepare( 'UPDATE %i SET expires_on = %s, expiry_notified = NULL WHERE id = %d', $table, $expires_on, $id ) );
		return false !== $done;
	}

	public static function delete( int $id ): bool {
		global $wpdb;
		return (bool) $wpdb->delete(
			DbTables::client_documents(),
			[ 'id' => $id ],
			[ '%d' ]
		);
	}
}
