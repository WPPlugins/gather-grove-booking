<?php
/**
 * PackageWriter — handles `package` records.
 *
 * Writes to the `ggrove_package` CPT.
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
 * Writes `package` records from any Source into Booking's ggrove_package CPT.
 *
 * Normalized record schema (migration-contract.md §3.7):
 *   source_id, name, description?, price_cents, currency, credits,
 *   validity_days?, class_type_source_ids?, status
 *
 * Mapping rules (per booking-contract.md §9.4.1):
 *   - credits = 0  → type='membership' + membership_sessions='unlimited'
 *   - credits > 0 with no validity → type='class_pack'
 *   - credits > 0 with validity → type='class_pack' (validity_days enforced)
 *
 * Recurring-membership detection from the normalized schema is not currently
 * possible (no billing_interval field). Sources that need to import recurring
 * memberships should extend the schema — flagged in the Step 10 addendum.
 */
final class PackageWriter {

	private const TARGET_ID   = 'booking';
	private const ENTITY_TYPE = 'package';

	public function plan( MigrationRecord $record, MigrationContext $context ): TargetPlan {
		$existing_id = $this->already_migrated_id( $record, $context );
		if ( null !== $existing_id ) {
			return new TargetPlan(
				self::TARGET_ID,
				self::ENTITY_TYPE,
				TargetPlan::ACTION_SKIP,
				array(),
				sprintf( 'Already migrated as ggrove_package #%d', $existing_id ),
				$existing_id
			);
		}

		$linked = $this->linked_package_id( $record );
		if ( null !== $linked ) {
			return new TargetPlan(
				self::TARGET_ID,
				self::ENTITY_TYPE,
				TargetPlan::ACTION_UPDATE,
				array(
					'title'     => (string) ( $record->data['name'] ?? '' ),
					'linked_to' => $linked,
				),
				'',
				$linked
			);
		}

		$credits = (int) ( $record->data['credits'] ?? 0 );

		return new TargetPlan(
			self::TARGET_ID,
			self::ENTITY_TYPE,
			TargetPlan::ACTION_CREATE,
			array(
				'title'         => (string) ( $record->data['name'] ?? '' ),
				'price'         => round( (int) ( $record->data['price_cents'] ?? 0 ) / 100, 2 ),
				'currency'      => (string) ( $record->data['currency'] ?? 'USD' ),
				'credits'       => $credits,
				'type'          => 0 === $credits ? 'membership' : 'class_pack',
				'validity_days' => isset( $record->data['validity_days'] ) ? (int) $record->data['validity_days'] : null,
				'status'        => (string) ( $record->data['status'] ?? 'active' ),
				'restricted_count' => is_array( $record->data['class_type_source_ids'] ?? null )
					? count( $record->data['class_type_source_ids'] )
					: 0,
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

		// The studio already set this package up in Booking and linked the
		// imported pack to it: record the link and create nothing, so the
		// clients' remaining classes land on the real package.
		$linked = $this->linked_package_id( $record );
		if ( null !== $linked ) {
			$context->record_commit( self::TARGET_ID, self::ENTITY_TYPE, $record, $linked );
			return new TargetResult(
				self::TARGET_ID,
				self::ENTITY_TYPE,
				TargetResult::STATUS_COMMITTED,
				$linked,
				sprintf( 'Linked to existing ggrove_package #%d', $linked )
			);
		}

		$credits = (int) ( $record->data['credits'] ?? 0 );
		$status  = (string) ( $record->data['status'] ?? 'active' );

		$post_id = wp_insert_post(
			array(
				'post_type'     => 'ggrove_package',
				'post_title'    => (string) ( $record->data['name'] ?? '' ),
				'post_content'  => (string) ( $record->data['description'] ?? '' ),
				'post_status'   => 'active' === $status ? 'publish' : 'draft',
				'post_date'     => current_time( 'mysql', false ),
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

		// Convert cents → dollars; gg_package_price meta is decimal string.
		$price_dollars = number_format( (int) ( $record->data['price_cents'] ?? 0 ) / 100, 2, '.', '' );
		update_post_meta( $post_id, 'gg_package_price', $price_dollars );

		// Type derivation. Per booking-contract.md §9.4.1, credits = 0 means
		// unlimited (membership only). Otherwise treat as a class-pack —
		// recurring-membership semantics need additional schema fields the
		// normalized record doesn't currently carry.
		if ( 0 === $credits ) {
			update_post_meta( $post_id, 'gg_package_type', 'membership' );
			update_post_meta( $post_id, 'gg_package_membership_sessions', 'unlimited' );
		} else {
			update_post_meta( $post_id, 'gg_package_type', 'class_pack' );
			update_post_meta( $post_id, 'gg_package_sessions', $credits );
		}

		if ( ! empty( $record->data['validity_days'] ) ) {
			update_post_meta( $post_id, 'gg_package_validity_days', (int) $record->data['validity_days'] );
		}

		// Class restrictions. Maps to gg_class_membership_required for
		// memberships (per CLAUDE.md meta keys reference). For class-packs,
		// Booking doesn't currently have a class-restriction meta — store on
		// a deferred key for future Source consumption.
		if ( ! empty( $record->data['class_type_source_ids'] ) && is_array( $record->data['class_type_source_ids'] ) ) {
			$class_post_ids = array();
			foreach ( $record->data['class_type_source_ids'] as $source_class_id ) {
				$resolved = $context->log->previously_migrated(
					$record->source_platform,
					'class_type',
					(string) $source_class_id
				);
				if ( isset( $resolved[ self::TARGET_ID ] ) ) {
					$class_post_ids[] = (int) $resolved[ self::TARGET_ID ];
				}
			}
			if ( ! empty( $class_post_ids ) ) {
				update_post_meta( $post_id, 'gg_class_membership_required', $class_post_ids );
			}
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
	 * The existing package a record asks to be linked to, when it is a real
	 * Booking package (`existing_id`, set by Migrate's CSV source when the
	 * studio picks "Use …" for an imported pack). Anything else is ignored and
	 * the package is created as before.
	 */
	private function linked_package_id( MigrationRecord $record ): ?int {
		$id = (int) ( $record->data['existing_id'] ?? 0 );
		if ( $id <= 0 || 'ggrove_package' !== get_post_type( $id ) ) {
			return null;
		}
		return $id;
	}

	private function already_migrated_id( MigrationRecord $record, MigrationContext $context ): ?int {
		$existing = $context->previously_migrated( $record );
		return isset( $existing[ self::TARGET_ID ] ) ? (int) $existing[ self::TARGET_ID ] : null;
	}
}
