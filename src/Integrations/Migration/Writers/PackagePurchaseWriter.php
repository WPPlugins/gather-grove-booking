<?php
/**
 * PackagePurchaseWriter — handles `package_purchase` records.
 *
 * Writes directly to `gg_client_packages`. Each successful commit also logs a
 * zero-amount `'migration'`-type transaction for audit trail; this does NOT
 * contribute to revenue reports (TransactionService::get_revenue() type
 * whitelist excludes 'migration').
 *
 * @package GatherGrove\Booking\Integrations\Migration\Writers
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Integrations\Migration\Writers;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\TransactionService;
use GatherGrove\Booking\Utilities\Uuid;
use GatherGrove\Core\Migration\MigrationContext;
use GatherGrove\Core\Migration\MigrationRecord;
use GatherGrove\Migrate\Pipeline\TargetPlan;
use GatherGrove\Migrate\Pipeline\TargetResult;

defined( 'ABSPATH' ) || exit;

/**
 * Writes `package_purchase` records into Booking's gg_client_packages table.
 *
 * Normalized record schema (migration-contract.md §3.8):
 *   source_id, client_source_id, package_source_id, purchased_at, expires_at?,
 *   credits_remaining, status, paid_amount_cents
 *
 * Cross-record dependencies: `client_source_id` AND `package_source_id` must
 * already be migrated.
 *
 * Status mapping: the normalized schema's `'refunded'` value has no direct
 * equivalent in Booking's gg_client_packages.status enum (which is
 * active|expired|cancelled|paused|incomplete). Mapped to `'cancelled'` with
 * a warning surfaced in plan(). Flagged in the Step 10 addendum as a
 * mismatch the contract should address.
 */
final class PackagePurchaseWriter {

	private const TARGET_ID   = 'booking';
	private const ENTITY_TYPE = 'package_purchase';

	private const STATUS_MAP = array(
		'active'   => 'active',
		'expired'  => 'expired',
		// 'refunded' has no direct equivalent — map to 'cancelled' + warn.
		'refunded' => 'cancelled',
	);

	public function plan( MigrationRecord $record, MigrationContext $context ): TargetPlan {
		$existing_id = $this->already_migrated_id( $record, $context );
		if ( null !== $existing_id ) {
			return new TargetPlan(
				self::TARGET_ID,
				self::ENTITY_TYPE,
				TargetPlan::ACTION_SKIP,
				array(),
				sprintf( 'Already migrated as gg_client_packages #%d', $existing_id ),
				$existing_id
			);
		}

		$missing = $this->missing_prerequisites( $record, $context );
		if ( array() !== $missing ) {
			return new TargetPlan(
				self::TARGET_ID,
				self::ENTITY_TYPE,
				TargetPlan::ACTION_SKIP,
				array(),
				sprintf( 'Prerequisite records not yet migrated: %s', implode( ', ', $missing ) )
			);
		}

		$source_status = (string) ( $record->data['status'] ?? 'active' );
		$warnings      = array();
		if ( 'refunded' === $source_status ) {
			$warnings[] = 'Source status="refunded" mapped to gg_client_packages.status="cancelled" (no direct equivalent in Booking schema).';
		}

		return new TargetPlan(
			self::TARGET_ID,
			self::ENTITY_TYPE,
			TargetPlan::ACTION_CREATE,
			array(
				'mapped_status'      => self::STATUS_MAP[ $source_status ] ?? 'active',
				'credits_remaining'  => (int) ( $record->data['credits_remaining'] ?? 0 ),
				'paid_amount_cents'  => (int) ( $record->data['paid_amount_cents'] ?? 0 ),
				'warnings'           => $warnings,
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

		$missing = $this->missing_prerequisites( $record, $context );
		if ( array() !== $missing ) {
			return new TargetResult(
				self::TARGET_ID,
				self::ENTITY_TYPE,
				TargetResult::STATUS_SKIPPED,
				null,
				sprintf( 'Prerequisite records not yet migrated: %s', implode( ', ', $missing ) )
			);
		}

		$client_id  = $this->resolve_id( $record, $context, 'client', (string) $record->data['client_source_id'] );
		$package_id = $this->resolve_id( $record, $context, 'package', (string) $record->data['package_source_id'] );

		$source_status   = (string) ( $record->data['status'] ?? 'active' );
		$mapped_status   = self::STATUS_MAP[ $source_status ] ?? 'active';
		$credits         = isset( $record->data['credits_remaining'] ) ? (int) $record->data['credits_remaining'] : null;
		$paid_dollars    = round( (int) ( $record->data['paid_amount_cents'] ?? 0 ) / 100, 2 );

		global $wpdb;

		// Build insert dynamically so optional expires_at can be left NULL.
		$row = array(
			'uuid'              => Uuid::generate(),
			'client_id'         => $client_id,
			'package_id'        => $package_id,
			'sessions_remaining' => $credits,
			'purchase_price'    => $paid_dollars,
			'currency'          => sanitize_text_field( (string) ( $record->data['currency'] ?? 'USD' ) ),
			'payment_status'    => 'paid',
			'transaction_id'    => 'migrated',
			'purchased_at'      => sanitize_text_field( (string) ( $record->data['purchased_at'] ?? current_time( 'mysql', true ) ) ),
			'status'            => $mapped_status,
			'created_at'        => current_time( 'mysql', true ),
			'updated_at'        => current_time( 'mysql', true ),
		);
		$formats = array( '%s', '%d', '%d', $credits === null ? '%s' : '%d', '%f', '%s', '%s', '%s', '%s', '%s', '%s', '%s' );

		if ( ! empty( $record->data['expires_at'] ) ) {
			$row['expires_at'] = sanitize_text_field( (string) $record->data['expires_at'] );
			$formats[]         = '%s';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$inserted = $wpdb->insert( DbTables::client_packages(), $row, $formats );

		if ( false === $inserted ) {
			return new TargetResult(
				self::TARGET_ID,
				self::ENTITY_TYPE,
				TargetResult::STATUS_FAILED,
				null,
				'$wpdb->insert returned false on gg_client_packages'
			);
		}

		$client_package_id = (int) $wpdb->insert_id;

		// Audit-trail transaction (per the locked product decision).
		TransactionService::log(
			'migration',
			$client_id,
			0.0,
			array(
				'client_package_id' => $client_package_id,
				'package_id'        => $package_id,
				'currency'          => (string) ( $record->data['currency'] ?? 'USD' ),
				'status'            => 'completed',
				'description'       => sprintf( 'Migrated package purchase from %s (source_id=%s)', $record->source_platform, $record->source_id ),
				'meta'              => array(
					'source_platform'       => $record->source_platform,
					'source_id'             => $record->source_id,
					'entity_type'           => 'package_purchase',
					'original_paid_cents'   => (int) ( $record->data['paid_amount_cents'] ?? 0 ),
					'original_status'       => $source_status,
				),
			)
		);

		$context->record_commit( self::TARGET_ID, self::ENTITY_TYPE, $record, $client_package_id );

		return new TargetResult(
			self::TARGET_ID,
			self::ENTITY_TYPE,
			TargetResult::STATUS_COMMITTED,
			$client_package_id
		);
	}

	/**
	 * @return string[]
	 */
	private function missing_prerequisites( MigrationRecord $record, MigrationContext $context ): array {
		$missing = array();

		$client_source_id = (string) ( $record->data['client_source_id'] ?? '' );
		if ( '' === $client_source_id
			|| null === $this->resolve_id( $record, $context, 'client', $client_source_id )
		) {
			$missing[] = sprintf( 'client %s', $client_source_id ?: '?' );
		}

		$package_source_id = (string) ( $record->data['package_source_id'] ?? '' );
		if ( '' === $package_source_id
			|| null === $this->resolve_id( $record, $context, 'package', $package_source_id )
		) {
			$missing[] = sprintf( 'package %s', $package_source_id ?: '?' );
		}

		return $missing;
	}

	private function resolve_id( MigrationRecord $record, MigrationContext $context, string $record_type, string $source_id ): ?int {
		$resolved = $context->log->previously_migrated( $record->source_platform, $record_type, $source_id );
		return isset( $resolved[ self::TARGET_ID ] ) ? (int) $resolved[ self::TARGET_ID ] : null;
	}

	private function already_migrated_id( MigrationRecord $record, MigrationContext $context ): ?int {
		$existing = $context->previously_migrated( $record );
		return isset( $existing[ self::TARGET_ID ] ) ? (int) $existing[ self::TARGET_ID ] : null;
	}
}
