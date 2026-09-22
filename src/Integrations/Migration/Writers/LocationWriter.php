<?php
/**
 * LocationWriter — handles `location` records.
 *
 * Writes to the `ggrove_location` CPT.
 *
 * @package GatherGrove\Booking\Integrations\Migration\Writers
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Integrations\Migration\Writers;

use GatherGrove\Core\Migration\MigrationContext;
use GatherGrove\Core\Migration\MigrationRecord;
use GatherGrove\Migrate\Pipeline\TargetPlan;
use GatherGrove\Migrate\Pipeline\TargetResult;

defined( 'ABSPATH' ) || exit;

/**
 * Writes `location` records from any Source into Booking's ggrove_location CPT.
 *
 * Normalized record schema (migration-contract.md §3.4):
 *   source_id, name, address?, capacity?, timezone?
 */
final class LocationWriter {

	private const TARGET_ID   = 'booking';
	private const ENTITY_TYPE = 'location';

	public function plan( MigrationRecord $record, MigrationContext $context ): TargetPlan {
		$existing_id = $this->already_migrated_id( $record, $context );
		if ( null !== $existing_id ) {
			return new TargetPlan(
				self::TARGET_ID,
				self::ENTITY_TYPE,
				TargetPlan::ACTION_SKIP,
				array(),
				sprintf( 'Already migrated as ggrove_location #%d', $existing_id ),
				$existing_id
			);
		}

		return new TargetPlan(
			self::TARGET_ID,
			self::ENTITY_TYPE,
			TargetPlan::ACTION_CREATE,
			array(
				'title'    => (string) ( $record->data['name'] ?? '' ),
				'timezone' => (string) ( $record->data['timezone'] ?? '' ),
				'capacity' => isset( $record->data['capacity'] ) ? (int) $record->data['capacity'] : null,
			)
		);
	}

	public function commit( MigrationRecord $record, MigrationContext $context ): TargetResult {
		$existing_id = $this->already_migrated_id( $record, $context );
		if ( null !== $existing_id ) {
			return new TargetResult(
				self::TARGET_ID,
				self::ENTITY_TYPE,
				TargetResult::STATUS_SKIPPED,
				$existing_id,
				'Already migrated'
			);
		}

		$post_id = wp_insert_post(
			array(
				'post_type'    => 'ggrove_location',
				'post_title'   => (string) ( $record->data['name'] ?? '' ),
				'post_content' => (string) ( $record->data['address'] ?? '' ),
				'post_status'  => 'publish',
				'post_date'    => current_time( 'mysql', false ),
				'post_date_gmt' => current_time( 'mysql', true ),
			),
			true
		);

		if ( is_wp_error( $post_id ) || 0 === (int) $post_id ) {
			return new TargetResult(
				self::TARGET_ID,
				self::ENTITY_TYPE,
				TargetResult::STATUS_FAILED,
				null,
				is_wp_error( $post_id ) ? $post_id->get_error_message() : 'wp_insert_post returned 0'
			);
		}

		$post_id = (int) $post_id;

		if ( ! empty( $record->data['timezone'] ) ) {
			update_post_meta( $post_id, 'gg_location_timezone', sanitize_text_field( (string) $record->data['timezone'] ) );
		}
		if ( isset( $record->data['capacity'] ) ) {
			update_post_meta( $post_id, 'gg_location_capacity', (int) $record->data['capacity'] );
		}

		$context->record_commit( self::TARGET_ID, self::ENTITY_TYPE, $record, $post_id );

		return new TargetResult(
			self::TARGET_ID,
			self::ENTITY_TYPE,
			TargetResult::STATUS_COMMITTED,
			$post_id
		);
	}

	/**
	 * Returns the ggrove_location post id if this source record has already been
	 * migrated to Booking, null otherwise.
	 */
	private function already_migrated_id( MigrationRecord $record, MigrationContext $context ): ?int {
		$existing = $context->previously_migrated( $record );
		return isset( $existing[ self::TARGET_ID ] ) ? (int) $existing[ self::TARGET_ID ] : null;
	}
}
