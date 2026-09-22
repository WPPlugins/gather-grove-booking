<?php
/**
 * ClassTypeWriter — handles `class_type` records.
 *
 * Writes to the `ggrove_class` CPT (which is what Booking actually uses for class
 * types today; the data-model.md §2.4 `wp_gg_class_types` table is aspirational).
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
 * Writes `class_type` records from any Source into Booking's ggrove_class CPT.
 *
 * Normalized record schema (migration-contract.md §3.2):
 *   source_id, name, description?, default_duration_min, default_capacity,
 *   category_name?, instructor_source_ids?, image_url?
 *
 * `image_url` is intentionally deferred — images are not downloaded during
 * migration writes (see ClientWriter's avatar handling for the same rationale).
 */
final class ClassTypeWriter {

	private const TARGET_ID   = 'booking';
	private const ENTITY_TYPE = 'class_type';

	public function plan( MigrationRecord $record, MigrationContext $context ): TargetPlan {
		$existing_id = $this->already_migrated_id( $record, $context );
		if ( null !== $existing_id ) {
			return new TargetPlan(
				self::TARGET_ID,
				self::ENTITY_TYPE,
				TargetPlan::ACTION_SKIP,
				array(),
				sprintf( 'Already migrated as ggrove_class #%d', $existing_id ),
				$existing_id
			);
		}

		return new TargetPlan(
			self::TARGET_ID,
			self::ENTITY_TYPE,
			TargetPlan::ACTION_CREATE,
			array(
				'title'                => (string) ( $record->data['name'] ?? '' ),
				'duration_min'         => (int) ( $record->data['default_duration_min'] ?? 0 ),
				'capacity'             => (int) ( $record->data['default_capacity'] ?? 0 ),
				'category'             => (string) ( $record->data['category_name'] ?? '' ),
				'instructor_count'     => is_array( $record->data['instructor_source_ids'] ?? null )
					? count( $record->data['instructor_source_ids'] )
					: 0,
				'has_image_deferred'   => ! empty( $record->data['image_url'] ),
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
				'post_type'    => 'ggrove_class',
				'post_title'   => (string) ( $record->data['name'] ?? '' ),
				'post_content' => (string) ( $record->data['description'] ?? '' ),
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

		// Core class meta.
		if ( isset( $record->data['default_duration_min'] ) ) {
			update_post_meta( $post_id, 'gg_class_duration_min', (int) $record->data['default_duration_min'] );
		}
		if ( isset( $record->data['default_capacity'] ) ) {
			update_post_meta( $post_id, 'gg_class_capacity', (int) $record->data['default_capacity'] );
		}
		// Class type drop-in pricing is per-class in Booking; sources rarely
		// export it. Default to 0 so the field exists and downstream gating works.
		update_post_meta( $post_id, 'gg_class_price_dropin', 0 );

		// Category — create the taxonomy term if missing.
		if ( ! empty( $record->data['category_name'] ) ) {
			$category_name = sanitize_text_field( (string) $record->data['category_name'] );
			$term          = term_exists( $category_name, 'ggrove_class_category' );
			if ( ! is_array( $term ) ) {
				$term = wp_insert_term( $category_name, 'ggrove_class_category' );
			}
			if ( is_array( $term ) && isset( $term['term_id'] ) ) {
				wp_set_post_terms( $post_id, array( (int) $term['term_id'] ), 'ggrove_class_category' );
			}
		}

		// Eligible-instructor pool meta. Resolve each source instructor id via
		// the migration log.
		if ( ! empty( $record->data['instructor_source_ids'] ) && is_array( $record->data['instructor_source_ids'] ) ) {
			$instructor_post_ids = array();
			foreach ( $record->data['instructor_source_ids'] as $source_instructor_id ) {
				$resolved = $context->log->previously_migrated(
					$record->source_platform,
					'instructor',
					(string) $source_instructor_id
				);
				if ( isset( $resolved[ self::TARGET_ID ] ) ) {
					$instructor_post_ids[] = (int) $resolved[ self::TARGET_ID ];
				}
			}
			if ( ! empty( $instructor_post_ids ) ) {
				update_post_meta( $post_id, 'gg_class_instructor_ids', $instructor_post_ids );
			}
		}

		// Defer image_url — downloads are out of scope for this session.
		// Persist the URL so a follow-up image-import job can pick it up.
		if ( ! empty( $record->data['image_url'] ) ) {
			update_post_meta(
				$post_id,
				'gg_migrate_deferred_image_url',
				esc_url_raw( (string) $record->data['image_url'] )
			);
		}

		$context->record_commit( self::TARGET_ID, self::ENTITY_TYPE, $record, $post_id );

		return new TargetResult(
			self::TARGET_ID,
			self::ENTITY_TYPE,
			TargetResult::STATUS_COMMITTED,
			$post_id
		);
	}

	private function already_migrated_id( MigrationRecord $record, MigrationContext $context ): ?int {
		$existing = $context->previously_migrated( $record );
		return isset( $existing[ self::TARGET_ID ] ) ? (int) $existing[ self::TARGET_ID ] : null;
	}
}
