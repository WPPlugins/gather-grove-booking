<?php
/**
 * BookingTarget — `TargetInterface` implementation for Gather Grove Booking.
 *
 * Routes normalized `MigrationRecord` objects to the appropriate writer based
 * on `record_type`. Thin orchestrator only — every writing detail lives in
 * the per-record-type writer classes.
 *
 * @package GatherGrove\Booking\Integrations\Migration
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Integrations\Migration;

use GatherGrove\Booking\Integrations\Migration\Writers\BookingWriter;
use GatherGrove\Booking\Integrations\Migration\Writers\ClassTypeWriter;
use GatherGrove\Booking\Integrations\Migration\Writers\ClientWriter;
use GatherGrove\Booking\Integrations\Migration\Writers\InstructorWriter;
use GatherGrove\Booking\Integrations\Migration\Writers\LocationWriter;
use GatherGrove\Booking\Integrations\Migration\Writers\PackagePurchaseWriter;
use GatherGrove\Booking\Integrations\Migration\Writers\PackageWriter;
use GatherGrove\Booking\Integrations\Migration\Writers\SessionWriter;
use GatherGrove\Core\Migration\MigrationContext;
use GatherGrove\Core\Migration\MigrationRecord;
use GatherGrove\Core\Migration\TargetInterface;
use GatherGrove\Migrate\Pipeline\TargetPlan;
use GatherGrove\Migrate\Pipeline\TargetResult;

defined( 'ABSPATH' ) || exit;

final class BookingTarget implements TargetInterface {

	private const ID    = 'booking';
	private const TYPES = array(
		'client',
		'instructor',
		'class_type',
		'location',
		'package',
		'session',
		'booking',
		'package_purchase',
	);

	public function __construct(
		private readonly ClientWriter $clients,
		private readonly InstructorWriter $instructors,
		private readonly ClassTypeWriter $class_types,
		private readonly LocationWriter $locations,
		private readonly PackageWriter $packages,
		private readonly SessionWriter $sessions,
		private readonly BookingWriter $bookings,
		private readonly PackagePurchaseWriter $package_purchases
	) {}

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return __( 'Gather Grove Booking', 'gather-grove-booking' );
	}

	/**
	 * @return string[]
	 */
	public function consumed_record_types(): array {
		return self::TYPES;
	}

	public function plan( MigrationRecord $record, MigrationContext $context ): TargetPlan {
		$writer = $this->writer_for( $record->record_type );
		if ( null === $writer ) {
			return new TargetPlan(
				self::ID,
				$record->record_type,
				TargetPlan::ACTION_SKIP,
				array(),
				sprintf( 'Unsupported record_type: %s', $record->record_type )
			);
		}
		return $writer->plan( $record, $context );
	}

	public function commit( MigrationRecord $record, MigrationContext $context ): TargetResult {
		$writer = $this->writer_for( $record->record_type );
		if ( null === $writer ) {
			return new TargetResult(
				self::ID,
				$record->record_type,
				TargetResult::STATUS_SKIPPED,
				null,
				sprintf( 'Unsupported record_type: %s', $record->record_type )
			);
		}
		return $writer->commit( $record, $context );
	}

	/**
	 * Post-pass reconciliation hook for the Pipeline.
	 *
	 * Currently a no-op. The intended future behavior is to rebuild
	 * `gg_sessions.seats_taken` by counting non-cancelled bookings per session
	 * after the entire booking run lands. Without that pass, sessions
	 * imported alongside their bookings would have correct seats_taken only
	 * if the Source emits records in a specific order — fragile.
	 *
	 * @return array{committed:int,skipped:int,failed:int,details:array<int,string>}
	 *         Currently always returns zeroed counters.
	 */
	public function reconcile( MigrationContext $context ): array {
		// TODO (follow-up session): SELECT session_id, COUNT(*) FROM gg_bookings
		// WHERE status NOT IN ('cancelled') AND created_at >= $context_run_start
		// GROUP BY session_id; UPDATE gg_sessions SET seats_taken = count.
		// Guard against double-running by storing a reconciled-flag in the log.
		unset( $context );
		return array(
			'committed' => 0,
			'skipped'   => 0,
			'failed'    => 0,
			'details'   => array(),
		);
	}

	/**
	 * Returns the writer for a record type, or null when unsupported.
	 *
	 * @return ClientWriter|InstructorWriter|ClassTypeWriter|LocationWriter|PackageWriter|SessionWriter|BookingWriter|PackagePurchaseWriter|null
	 */
	private function writer_for( string $record_type ) {
		return match ( $record_type ) {
			'client'           => $this->clients,
			'instructor'       => $this->instructors,
			'class_type'       => $this->class_types,
			'location'         => $this->locations,
			'package'          => $this->packages,
			'session'          => $this->sessions,
			'booking'          => $this->bookings,
			'package_purchase' => $this->package_purchases,
			default            => null,
		};
	}
}
