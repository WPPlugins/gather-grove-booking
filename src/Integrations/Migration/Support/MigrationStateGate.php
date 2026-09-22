<?php
/**
 * MigrationStateGate — single read-only state flag for "is a migration active?"
 *
 * Exposed for any code in Booking that needs to check whether a migration is
 * currently in flight (e.g. an instructor dashboard widget might want to skip
 * expensive queries during a backfill). Not used by NotificationSilencer
 * itself — the Silencer uses the hooks directly for precise lifecycle binding.
 *
 * @package GatherGrove\Booking\Integrations\Migration\Support
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Integrations\Migration\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Static + transient-backed flag. The static property is fast for in-request
 * checks; the transient covers cross-process detection (e.g. Action Scheduler
 * background workers spawning new PHP processes during long-running migrations).
 */
final class MigrationStateGate {

	private const TRANSIENT_KEY = 'gather_grove_migrate_run_active';
	private const TRANSIENT_TTL = 6 * HOUR_IN_SECONDS;

	private static bool $active_in_request = false;

	/**
	 * Wires lifecycle listeners. Called by Registrar::register() during the
	 * Migrate-installed branch.
	 */
	public function register_hooks(): void {
		add_action( 'gather_grove/migrate/run_started',   array( $this, 'mark_active' ),   5 );
		add_action( 'gather_grove/migrate/run_completed', array( $this, 'mark_inactive' ), 5 );
		add_action( 'gather_grove/migrate/run_failed',    array( $this, 'mark_inactive' ), 5 );
	}

	public function mark_active(): void {
		self::$active_in_request = true;
		set_transient( self::TRANSIENT_KEY, '1', self::TRANSIENT_TTL );
	}

	public function mark_inactive(): void {
		self::$active_in_request = false;
		delete_transient( self::TRANSIENT_KEY );
	}

	/**
	 * Returns true when a migration is in flight. Fast in-request check first,
	 * then transient lookup for cross-process detection.
	 */
	public static function is_migration_active(): bool {
		if ( self::$active_in_request ) {
			return true;
		}
		return (bool) get_transient( self::TRANSIENT_KEY );
	}
}
