<?php
/**
 * Registrar — wires BookingTarget into the gather-grove-migrate plugin.
 *
 * Two-step registration:
 *   1. `register_hooks()` is called from Plugin::register_hooks() on
 *      plugins_loaded priority 10. It only attaches the priority-25 listener
 *      below — no other side effects.
 *   2. `register()` runs on plugins_loaded priority 25. It gates on Migrate
 *      being installed, force-loads the contract files (so class_alias()
 *      side effects register the GatherGrove\Core\Migration\* names that
 *      BookingTarget and the Writers type-hint against), instantiates
 *      BookingTarget via the container, fires the registration action, and
 *      wires the NotificationSilencer + MigrationStateGate.
 *
 * When Migrate isn't installed, this code is silently inert — `register()`
 * returns at the class_exists gate and the writers never instantiate.
 *
 * @package GatherGrove\Booking\Integrations\Migration
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Integrations\Migration;

use GatherGrove\Booking\Integrations\Migration\Support\MigrationStateGate;
use GatherGrove\Booking\Integrations\Migration\Support\NotificationSilencer;
use GatherGrove\Booking\Integrations\Migration\Writers\BookingWriter;
use GatherGrove\Booking\Integrations\Migration\Writers\ClassTypeWriter;
use GatherGrove\Booking\Integrations\Migration\Writers\ClientWriter;
use GatherGrove\Booking\Integrations\Migration\Writers\InstructorWriter;
use GatherGrove\Booking\Integrations\Migration\Writers\LocationWriter;
use GatherGrove\Booking\Integrations\Migration\Writers\PackagePurchaseWriter;
use GatherGrove\Booking\Integrations\Migration\Writers\PackageWriter;
use GatherGrove\Booking\Integrations\Migration\Writers\SessionWriter;
use GatherGrove\Booking\Plugin;

defined( 'ABSPATH' ) || exit;

final class Registrar {

	public function __construct( private readonly Plugin $container ) {}

	/**
	 * Wires the priority-25 listener. Called once from Plugin::register_hooks().
	 */
	public function register_hooks(): void {
		add_action( 'plugins_loaded', array( $this, 'register' ), 25 );
	}

	/**
	 * Performs the actual registration. Gated on Migrate being installed.
	 */
	public function register(): void {
		if ( ! class_exists( '\\GatherGrove\\Migrate\\Plugin' ) ) {
			return;
		}

		// Force-load the Migrate contract files so the class_alias() side
		// effects at the bottom of each file register the
		// `GatherGrove\Core\Migration\*` names. Without this, BookingTarget's
		// `implements TargetInterface` and the Writers' type-hints can't
		// resolve when this Target's classes are loaded.
		class_exists( '\\GatherGrove\\Migrate\\Contracts\\SourceInterface' );
		class_exists( '\\GatherGrove\\Migrate\\Contracts\\TargetInterface' );
		class_exists( '\\GatherGrove\\Migrate\\Contracts\\MigrationRecord' );
		class_exists( '\\GatherGrove\\Migrate\\Contracts\\MigrationContext' );
		class_exists( '\\GatherGrove\\Migrate\\Contracts\\FieldMap' );

		$target = new BookingTarget(
			$this->container->get( ClientWriter::class ),
			$this->container->get( InstructorWriter::class ),
			$this->container->get( ClassTypeWriter::class ),
			$this->container->get( LocationWriter::class ),
			$this->container->get( PackageWriter::class ),
			$this->container->get( SessionWriter::class ),
			$this->container->get( BookingWriter::class ),
			$this->container->get( PackagePurchaseWriter::class )
		);

		// Register the BookingTarget with Migrate. Per
		// migration-contract.md §8 + ecosystem-conventions.md §11.
		do_action( 'gather_grove/migrate/register_target', $target );

		// Wire the silencing + state-gate lifecycle.
		$this->container->get( NotificationSilencer::class )->register_hooks();
		$this->container->get( MigrationStateGate::class )->register_hooks();
	}
}
