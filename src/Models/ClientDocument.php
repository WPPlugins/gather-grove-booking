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
		int $uploaded_by
	): int {
		global $wpdb;
		$wpdb->insert(
			DbTables::client_documents(),
			[
				'client_id'     => $client_id,
				'filename'      => $filename,
				'original_name' => $original_name,
				'label'         => $label,
				'file_type'     => $file_type,
				'file_size'     => $file_size,
				'uploaded_by'   => $uploaded_by,
				'uploaded_at'   => current_time( 'mysql', true ),
			],
			[ '%d', '%s', '%s', '%s', '%s', '%d', '%d', '%s' ]
		);
		return (int) $wpdb->insert_id;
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
