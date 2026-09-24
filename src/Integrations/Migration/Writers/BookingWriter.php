<?php
/**
 * BookingWriter — handles `booking` records.
 *
 * **Bypasses `BookingService::create_booking()` deliberately.** Historical
 * bookings must skip capacity / overlap / waiver gates, the
 * `SELECT FOR UPDATE` transaction, and the action hooks that would otherwise
 * fire `gather_grove_booking_confirmed` / `gather_grove_booking_payment_confirmed`
 * — and through them, NotificationService. Direct `$wpdb->insert()` is the
 * only viable path. The NotificationSilencer provides belt-and-suspenders by
 * detaching listeners during the run, but bypassing the service in the first
 * place means even hypothetical future hooks added to BookingService never
 * fire for migrated rows.
 *
 * @package GatherGrove\Booking\Integrations\Migration\Writers
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Integrations\Migration\Writers;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\Logger;
use GatherGrove\Booking\Services\TransactionService;
use GatherGrove\Booking\Utilities\Uuid;
use GatherGrove\Core\Migration\MigrationContext;
use GatherGrove\Core\Migration\MigrationRecord;
use GatherGrove\Migrate\Pipeline\TargetPlan;
use GatherGrove\Migrate\Pipeline\TargetResult;

defined( 'ABSPATH' ) || exit;

/**
 * Writes `booking` records from any Source into Booking's gg_bookings table
 * (plus gg_attendance when status=attended).
 *
 * Normalized record schema (migration-contract.md §3.6):
 *   source_id, client_source_id, session_source_id, status, booked_at,
 *   attended_at?, payment_source?
 *
 * `amount_paid` is read from `$record->data['amount_paid_cents']` per the
 * Path-D plan: the normalized schema doesn't carry per-booking pricing today,
 * so this defaults to 0. When the schema is extended (proposed in the Step 10
 * addendum) and a Source emits the field, real amounts flow through with no
 * BookingWriter change.
 *
 * Every successful commit logs a zero-amount `'migration'`-type transaction
 * (audit trail; doesn't contribute to revenue reports — see
 * TransactionService::get_revenue() type whitelist).
 */
final class BookingWriter {

	private const TARGET_ID   = 'booking';
	private const ENTITY_TYPE = 'booking';

	private const STATUS_MAP = array(
		'booked'    => 'confirmed',
		'attended'  => 'confirmed',
		'no_show'   => 'confirmed',
		'cancelled' => 'cancelled',
		'waitlisted' => 'waitlist',
	);

	private const PAYMENT_METHOD_MAP = array(
		'package'    => 'package',
		'drop_in'    => 'dropin',
		'membership' => 'package',
	);

	public function plan( MigrationRecord $record, MigrationContext $context ): TargetPlan {
		$existing_id = $this->already_migrated_id( $record, $context );
		if ( null !== $existing_id ) {
			return new TargetPlan(
				self::TARGET_ID,
				self::ENTITY_TYPE,
				TargetPlan::ACTION_SKIP,
				array(),
				sprintf( 'Already migrated as gg_bookings #%d', $existing_id ),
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
				'status'         => self::STATUS_MAP[ (string) ( $record->data['status'] ?? 'booked' ) ] ?? 'confirmed',
				'payment_method' => self::PAYMENT_METHOD_MAP[ (string) ( $record->data['payment_source'] ?? '' ) ] ?? 'dropin',
				'amount_paid'    => round( (int) ( $record->data['amount_paid_cents'] ?? 0 ) / 100, 2 ),
				'attended'       => (string) ( $record->data['status'] ?? '' ) === 'attended',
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
		$session_id = $this->resolve_id( $record, $context, 'session', (string) $record->data['session_source_id'] );

		$source_status  = (string) ( $record->data['status'] ?? 'booked' );
		$mapped_status  = self::STATUS_MAP[ $source_status ] ?? 'confirmed';
		$payment_method = self::PAYMENT_METHOD_MAP[ (string) ( $record->data['payment_source'] ?? '' ) ] ?? 'dropin';
		$booking_type   = ( 'package' === $payment_method ) ? 'package' : 'dropin';

		// payment_status: cancelled rows get 'cancelled'; everything else
		// assumed 'paid' (historical bookings predate today's pending-payment flow).
		$payment_status = 'cancelled' === $mapped_status ? 'cancelled' : 'paid';

		// Path D: read from optional amount_paid_cents schema field; default 0.
		$amount_paid = round( (int) ( $record->data['amount_paid_cents'] ?? 0 ) / 100, 2 );

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$inserted = $wpdb->insert(
			DbTables::bookings(),
			array(
				'uuid'           => Uuid::generate(),
				'session_id'     => $session_id,
				'client_id'      => $client_id,
				'booking_type'   => $booking_type,
				'amount_paid'    => $amount_paid,
				'currency'       => sanitize_text_field( (string) ( $record->data['currency'] ?? 'USD' ) ),
				'payment_status' => $payment_status,
				'payment_method' => $payment_method,
				'transaction_id' => 'migrated',
				'status'         => $mapped_status,
				'tnc_accepted'   => 1,
				'created_at'     => sanitize_text_field( (string) ( $record->data['booked_at'] ?? current_time( 'mysql', true ) ) ),
				'updated_at'     => current_time( 'mysql', true ),
			),
			array( '%s', '%d', '%d', '%s', '%f', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s' )
		);

		if ( false === $inserted ) {
			return new TargetResult(
				self::TARGET_ID,
				self::ENTITY_TYPE,
				TargetResult::STATUS_FAILED,
				null,
				'$wpdb->insert returned false on gg_bookings'
			);
		}

		$booking_id = (int) $wpdb->insert_id;

		// Attendance row when the source recorded an attended outcome.
		if ( 'attended' === $source_status ) {
			$attended_at = (string) ( $record->data['attended_at'] ?? $record->data['booked_at'] ?? current_time( 'mysql', true ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			// gg_attendance records the check-in as `checked_in_at` — there is
			// no attended_at column, so this insert silently failed and every
			// migrated "attended" booking lost its attendance row (audit B19).
			$attendance_inserted = $wpdb->insert(
				DbTables::attendance(),
				array(
					'booking_id'    => $booking_id,
					'session_id'    => $session_id,
					'client_id'     => $client_id,
					'status'        => 'attended',
					'checked_in_at' => sanitize_text_field( $attended_at ),
				),
				array( '%d', '%d', '%d', '%s', '%s' )
			);
			if ( false === $attendance_inserted ) {
				Logger::error( 'BookingWriter: attendance row insert failed', array(
					'booking_id' => $booking_id,
					'session_id' => $session_id,
					'error'      => $wpdb->last_error,
				) );
			}
		}

		// Audit-trail transaction (zero-amount, type='migration'). Does not
		// pollute revenue reports — get_revenue() type whitelist excludes
		// 'migration' by virtue of not including it.
		TransactionService::log(
			'migration',
			$client_id,
			0.0,
			array(
				'booking_id' => $booking_id,
				'currency'   => (string) ( $record->data['currency'] ?? 'USD' ),
				'status'     => 'completed',
				'description' => sprintf( 'Migrated booking from %s (source_id=%s)', $record->source_platform, $record->source_id ),
				'meta'       => array(
					'source_platform' => $record->source_platform,
					'source_id'       => $record->source_id,
					'entity_type'     => 'booking',
				),
			)
		);

		$context->record_commit( self::TARGET_ID, self::ENTITY_TYPE, $record, $booking_id );

		return new TargetResult(
			self::TARGET_ID,
			self::ENTITY_TYPE,
			TargetResult::STATUS_COMMITTED,
			$booking_id
		);
	}

	/**
	 * @return string[] List of missing prerequisite descriptions; empty = ready.
	 */
	private function missing_prerequisites( MigrationRecord $record, MigrationContext $context ): array {
		$missing = array();

		$client_source_id = (string) ( $record->data['client_source_id'] ?? '' );
		if ( '' === $client_source_id
			|| null === $this->resolve_id( $record, $context, 'client', $client_source_id )
		) {
			$missing[] = sprintf( 'client %s', $client_source_id ?: '?' );
		}

		$session_source_id = (string) ( $record->data['session_source_id'] ?? '' );
		if ( '' === $session_source_id
			|| null === $this->resolve_id( $record, $context, 'session', $session_source_id )
		) {
			$missing[] = sprintf( 'session %s', $session_source_id ?: '?' );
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
