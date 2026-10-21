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
use GatherGrove\Booking\Utilities\CurrencyHelper;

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

		// Migrate's CSV import asks which packages already exist (to link an
		// imported pack instead of creating a duplicate) and what currency the
		// studio sells in. Both answered here, only when Migrate is present.
		add_filter( 'gather_grove/migrate/existing_entities', array( self::class, 'existing_entities' ), 10, 2 );
		add_filter( 'gather_grove/migrate/default_currency', array( self::class, 'default_currency' ) );

		// Wire the silencing + state-gate lifecycle.
		$this->container->get( NotificationSilencer::class )->register_hooks();
		$this->container->get( MigrationStateGate::class )->register_hooks();
	}

	/**
	 * Booking packages an imported pack can be linked to: id → label.
	 *
	 * @param mixed  $entities    What earlier listeners answered.
	 * @param string $entity_type Entity type Migrate asks about.
	 * @return array<int, string>
	 */
	public static function existing_entities( $entities, string $entity_type ): array {
		$entities = is_array( $entities ) ? $entities : array();
		if ( 'package' !== $entity_type ) {
			return $entities;
		}

		$posts = get_posts(
			array(
				'post_type'      => 'ggrove_package',
				'post_status'    => array( 'publish', 'private', 'draft' ),
				'posts_per_page' => 200,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);
		foreach ( $posts as $post ) {
			$sessions = (int) get_post_meta( $post->ID, 'gg_package_sessions', true );
			$type     = (string) get_post_meta( $post->ID, 'gg_package_type', true );
			$title    = html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' );
			$detail   = 'membership' === $type
				? __( 'membership', 'gather-grove-booking' )
				: sprintf(
					/* translators: %d: number of classes in the pack. */
					_n( '%d class', '%d classes', $sessions, 'gather-grove-booking' ),
					$sessions
				);
			$entities[ (int) $post->ID ] = sprintf( '%1$s (%2$s)', $title, $detail );
		}
		return $entities;
	}

	/**
	 * The studio's currency, so an import is priced in it.
	 *
	 * @param mixed $currency What earlier listeners answered.
	 */
	public static function default_currency( $currency ): string {
		unset( $currency );
		return CurrencyHelper::site_currency();
	}
}
