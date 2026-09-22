<?php
/**
 * SessionWriter — handles `session` records.
 *
 * Writes directly to the gg_sessions custom table. Migrated sessions are
 * imported as-is — the session-generation hooks (gather_grove_session_generated,
 * etc.) are NOT fired because these sessions weren't generated from a class
 * recurrence; they're historical imports.
 *
 * @package GatherGrove\Booking\Integrations\Migration\Writers
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Integrations\Migration\Writers;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\Uuid;
use GatherGrove\Core\Migration\MigrationContext;
use GatherGrove\Core\Migration\MigrationRecord;
use GatherGrove\Migrate\Pipeline\TargetPlan;
use GatherGrove\Migrate\Pipeline\TargetResult;

defined( 'ABSPATH' ) || exit;

/**
 * Writes `session` records from any Source into Booking's gg_sessions table.
 *
 * Normalized record schema (migration-contract.md §3.5):
 *   source_id, class_type_source_id, instructor_source_id, location_source_id?,
 *   starts_at (UTC), ends_at (UTC), capacity, status
 *
 * Cross-record dependencies: class_type, instructor, and location records
 * must be migrated FIRST. The Source's supported_record_types() order
 * controls this; if a prerequisite isn't in the log, the write is skipped
 * with a clear reason.
 *
 * `seats_taken` is initialized to 0; bookings increment it as they're
 * imported in the same pass. See BookingTarget::reconcile() for the post-pass
 * cleanup contract (no-op in this session — wired when Pipeline calls it).
 */
final class SessionWriter {

	private const TARGET_ID   = 'booking';
	private const ENTITY_TYPE = 'session';

	private const STATUS_MAP = array(
		'scheduled' => 'scheduled',
		'completed' => 'completed',
		'cancelled' => 'cancelled',
	);

	public function plan( MigrationRecord $record, MigrationContext $context ): TargetPlan {
		$existing_id = $this->already_migrated_id( $record, $context );
		if ( null !== $existing_id ) {
			return new TargetPlan(
				self::TARGET_ID,
				self::ENTITY_TYPE,
				TargetPlan::ACTION_SKIP,
				array(),
				sprintf( 'Already migrated as gg_sessions #%d', $existing_id ),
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

		return new TargetPlan(
			self::TARGET_ID,
			self::ENTITY_TYPE,
			TargetPlan::ACTION_CREATE,
			array(
				'starts_at' => (string) ( $record->data['starts_at'] ?? '' ),
				'ends_at'   => (string) ( $record->data['ends_at'] ?? '' ),
				'capacity'  => (int) ( $record->data['capacity'] ?? 0 ),
				'status'    => self::STATUS_MAP[ (string) ( $record->data['status'] ?? 'scheduled' ) ]
					?? 'scheduled',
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

		// All prerequisites verified by missing_prerequisites() above.
		$class_id      = $this->resolve_id( $record, $context, 'class_type', (string) $record->data['class_type_source_id'] );
		$instructor_id = $this->resolve_id( $record, $context, 'instructor', (string) $record->data['instructor_source_id'] );
		$location_id   = ! empty( $record->data['location_source_id'] )
			? $this->resolve_id( $record, $context, 'location', (string) $record->data['location_source_id'] )
			: null;

		$status = self::STATUS_MAP[ (string) ( $record->data['status'] ?? 'scheduled' ) ] ?? 'scheduled';

		global $wpdb;
		$inserted = $wpdb->insert(
			DbTables::sessions(),
			array(
				'uuid'           => Uuid::generate(),
				'class_id'       => $class_id,
				'instructor_id'  => $instructor_id,
				'location_id'    => $location_id,
				'start_datetime' => (string) ( $record->data['starts_at'] ?? '' ),
				'end_datetime'   => (string) ( $record->data['ends_at'] ?? '' ),
				'capacity'       => (int) ( $record->data['capacity'] ?? 0 ),
				'seats_taken'    => 0,
				'status'         => $status,
				'created_at'     => current_time( 'mysql', true ),
				'updated_at'     => current_time( 'mysql', true ),
			),
			array( '%s', '%d', '%d', '%d', '%s', '%s', '%d', '%d', '%s', '%s', '%s' )
		);

		if ( false === $inserted ) {
			return new TargetResult(
				self::TARGET_ID,
				self::ENTITY_TYPE,
				TargetResult::STATUS_FAILED,
				null,
				'$wpdb->insert returned false on gg_sessions'
			);
		}

		$session_id = (int) $wpdb->insert_id;

		$context->record_commit( self::TARGET_ID, self::ENTITY_TYPE, $record, $session_id );

		return new TargetResult(
			self::TARGET_ID,
			self::ENTITY_TYPE,
			TargetResult::STATUS_COMMITTED,
			$session_id
		);
	}

	/**
	 * Returns a list of human-readable prerequisite descriptions that have not
	 * yet been migrated. Empty array = ready to commit.
	 *
	 * @return string[]
	 */
	private function missing_prerequisites( MigrationRecord $record, MigrationContext $context ): array {
		$missing = array();

		if ( empty( $record->data['class_type_source_id'] )
			|| null === $this->resolve_id( $record, $context, 'class_type', (string) $record->data['class_type_source_id'] )
		) {
			$missing[] = sprintf( 'class_type %s', (string) ( $record->data['class_type_source_id'] ?? '?' ) );
		}

		if ( empty( $record->data['instructor_source_id'] )
			|| null === $this->resolve_id( $record, $context, 'instructor', (string) $record->data['instructor_source_id'] )
		) {
			$missing[] = sprintf( 'instructor %s', (string) ( $record->data['instructor_source_id'] ?? '?' ) );
		}

		// location_source_id is optional — only flag if specified but unresolvable.
		if ( ! empty( $record->data['location_source_id'] )
			&& null === $this->resolve_id( $record, $context, 'location', (string) $record->data['location_source_id'] )
		) {
			$missing[] = sprintf( 'location %s', (string) $record->data['location_source_id'] );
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
