<?php
/**
 * Booking's side of core's Promotable seam (core 0.67.0, rule 177).
 *
 * Registers {@see ClassPromotable} (`booking.class`) with
 * `GatherGrove\Core\Promotable\PromotableRegistry`, and tells the registry
 * whenever a class's promotable facts move — dates, price, status, seats —
 * so the promoter (Pulse) can replan. Booking never schedules promotion email
 * itself; it answers facts, registrations, audiences and discount codes.
 *
 * 🔑 Feature-detect, never version-compare: a stale sibling can win core
 * arbitration with a copy older than 0.67.0, and then the Promotable classes
 * do not exist. Every entry point goes through {@see available()} and
 * degrades to "no provider, no Promote box, no row action".
 *
 * **Change signals** fire from the real choke points: class save / trash /
 * untrash, `SessionService::cancel_session()` (rule 172 — closures go through
 * it, rule 173), session edits and generation, bookings confirmed /
 * cancelled / reinstated, waitlist promotions, enrollments created /
 * pending / approved / rejected / cancelled. One signal per class per
 * request — the promoter replans from fresh facts later, so a second change
 * in the same request adds nothing.
 *
 * @package GatherGrove\Booking\Integrations\Promotable
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Integrations\Promotable;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;

final class Registrar {

	/** The item type Booking owns. */
	public const TYPE = 'booking.class';

	/** Core's interface, by name (never `::class` on a type that may not exist). */
	public const INTERFACE = 'GatherGrove\\Core\\Promotable\\Promotable';

	/** Core's registry, by name. */
	public const REGISTRY = 'GatherGrove\\Core\\Promotable\\PromotableRegistry';

	/**
	 * Core 0.68.0's optional interfaces, by name. {@see ClassPromotable} and
	 * {@see ClassDiscounts} implement them directly (rule 178), so loading
	 * either class needs them. Booking vendors 0.68.0 and core loads
	 * newest-wins, so they are always there — the check is a no-fatal floor.
	 */
	public const RESULTS_INTERFACES = [
		'GatherGrove\\Core\\Promotable\\PromotableResults',
		'GatherGrove\\Core\\Promotable\\PromotableDiscountUpdates',
	];

	/** The class post type. */
	private const POST_TYPE = 'ggrove_class';

	/**
	 * Tests only: force {@see available()}. Null = detect.
	 *
	 * @var bool|null
	 */
	private static ?bool $available_override = null;

	private static bool $hooked = false;

	/**
	 * Classes already signalled in this request.
	 *
	 * @var array<int, true>
	 */
	private static array $signalled = [];

	/**
	 * Wires registration + change signals. Idempotent. Called from the
	 * plugin bootstrap on every request (front end, admin, REST, cron).
	 */
	public static function register_hooks(): void {
		if ( self::$hooked ) {
			return;
		}
		self::$hooked = true;

		if ( ! self::available() ) {
			return;
		}

		$registry = self::REGISTRY;
		$hook     = $registry::HOOK_REGISTER;

		// The registry fires its hook once, lazily, on the first read. If a
		// sibling read it before Booking booted, register now (late
		// registrations still append) rather than miss the one firing.
		if ( function_exists( 'did_action' ) && did_action( $hook ) > 0 ) {
			self::register_provider();
		} else {
			add_action( $hook, [ self::class, 'register_provider' ] );
		}

		// Class lifecycle.
		add_action( 'save_post_' . self::POST_TYPE, [ self::class, 'on_class_saved' ], 99, 1 );
		add_action( 'trashed_post', [ self::class, 'on_post_changed' ], 99, 1 );
		add_action( 'untrashed_post', [ self::class, 'on_post_changed' ], 99, 1 );

		// Sessions: cancel_session() is the one cancel path (rule 172) and
		// closures run through it (rule 173); reopened dates (1.211.0), edits
		// and new dates too.
		add_action( 'gather_grove_session_cancelled', [ self::class, 'on_session_changed' ], 99, 1 );
		add_action( 'gather_grove_session_reopened', [ self::class, 'on_session_changed' ], 99, 1 );
		add_action( 'gather_grove_session_edited', [ self::class, 'on_session_changed' ], 99, 1 );
		add_action( 'gather_grove_session_generated', [ self::class, 'on_session_generated' ], 99, 2 );

		// Seats.
		add_action( 'gather_grove_booking_confirmed', [ self::class, 'on_booking_changed' ], 99, 1 );
		add_action( 'gather_grove_booking_cancelled', [ self::class, 'on_booking_changed' ], 99, 1 );
		add_action( 'gather_grove_booking_late_cancelled', [ self::class, 'on_booking_changed' ], 99, 1 );
		add_action( 'gather_grove_booking_reinstated', [ self::class, 'on_booking_changed' ], 99, 1 );
		add_action( 'gather_grove_waitlist_promoted', [ self::class, 'on_waitlist_promoted' ], 99, 1 );

		// A queue runner executes many actions in one process; each is its
		// own "request" for the dedupe (closure batch 2 must signal again).
		add_action( 'action_scheduler_after_execute', [ self::class, 'forget_signals' ], 10, 0 );

		// Enrollments: ( $enrollment_id, $client_id, $class_id, … ).
		foreach ( [ 'created', 'pending_approval', 'approved', 'rejected', 'cancelled' ] as $what ) {
			add_action( 'gather_grove_enrollment_' . $what, [ self::class, 'on_enrollment_changed' ], 99, 3 );
		}
	}

	/**
	 * Whether core's Promotable seam is loaded — 0.67.0's registry plus 0.68.0's
	 * results interfaces the provider implements (rule 178).
	 */
	public static function available(): bool {
		if ( null !== self::$available_override ) {
			return self::$available_override;
		}
		if ( ! interface_exists( self::INTERFACE ) || ! class_exists( self::REGISTRY ) ) {
			return false;
		}
		foreach ( self::RESULTS_INTERFACES as $interface ) {
			if ( ! interface_exists( $interface ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Tests only. Pass null to restore detection. Also forgets the
	 * per-request signal memo and the wiring flag.
	 */
	public static function reset_for_tests( ?bool $available = null ): void {
		self::$available_override = $available;
		self::$hooked             = false;
		self::$signalled          = [];
	}

	/**
	 * Registry hook callback: register the class provider.
	 */
	public static function register_provider(): void {
		if ( ! self::available() ) {
			return;
		}
		$registry = self::REGISTRY;
		$registry::register( new ClassPromotable() );
	}

	/**
	 * Tell the promoter a class's facts moved. Once per class per request.
	 *
	 * @param int $class_id ggrove_class post ID.
	 */
	public static function changed( int $class_id ): void {
		if ( $class_id <= 0 || isset( self::$signalled[ $class_id ] ) || ! self::available() ) {
			return;
		}
		self::$signalled[ $class_id ] = true;

		$registry = self::REGISTRY;
		$registry::changed( self::TYPE, $class_id );
	}

	/**
	 * Forget which classes were signalled (a new unit of work begins).
	 */
	public static function forget_signals(): void {
		self::$signalled = [];
	}

	/**
	 * `save_post_ggrove_class`.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function on_class_saved( $post_id ): void {
		$post_id = (int) $post_id;
		if ( function_exists( 'wp_is_post_revision' ) && ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) ) {
			return;
		}
		if ( 'auto-draft' === get_post_status( $post_id ) ) {
			return;
		}
		self::changed( $post_id );
	}

	/**
	 * `trashed_post` / `untrashed_post` — any post type; classes only.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function on_post_changed( $post_id ): void {
		$post_id = (int) $post_id;
		if ( self::POST_TYPE === get_post_type( $post_id ) ) {
			self::changed( $post_id );
		}
	}

	/**
	 * `gather_grove_session_cancelled` / `gather_grove_session_edited`.
	 *
	 * @param int $session_id Session ID.
	 */
	public static function on_session_changed( $session_id ): void {
		if ( ! self::available() ) {
			return;
		}
		self::changed( self::class_for_session( (int) $session_id ) );
	}

	/**
	 * `gather_grove_session_generated` ( $session_id, $class_id ).
	 *
	 * @param int $session_id Session ID.
	 * @param int $class_id   Class ID.
	 */
	public static function on_session_generated( $session_id, $class_id = 0 ): void {
		$class_id = (int) $class_id;
		self::changed( $class_id > 0 ? $class_id : self::class_for_session( (int) $session_id ) );
	}

	/**
	 * Booking confirmed / cancelled / late-cancelled / reinstated.
	 *
	 * @param int $booking_id Booking ID.
	 */
	public static function on_booking_changed( $booking_id ): void {
		self::changed( self::class_for_booking( (int) $booking_id ) );
	}

	/**
	 * `gather_grove_waitlist_promoted` ( $waitlist_id ).
	 *
	 * @param int $waitlist_id Waitlist row ID.
	 */
	public static function on_waitlist_promoted( $waitlist_id ): void {
		global $wpdb;
		$waitlist_id = (int) $waitlist_id;
		if ( $waitlist_id <= 0 ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$class_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT s.class_id FROM %i w INNER JOIN %i s ON s.id = w.session_id WHERE w.id = %d',
				DbTables::waitlist(),
				DbTables::sessions(),
				$waitlist_id
			)
		);
		self::changed( $class_id );
	}

	/**
	 * `gather_grove_enrollment_*` ( $enrollment_id, $client_id, $class_id ).
	 *
	 * @param int $enrollment_id Enrollment ID.
	 * @param int $client_id     Client ID.
	 * @param int $class_id      Class ID.
	 */
	public static function on_enrollment_changed( $enrollment_id, $client_id = 0, $class_id = 0 ): void {
		self::changed( (int) $class_id );
	}

	/**
	 * The class a session belongs to (0 when unknown).
	 *
	 * @param int $session_id Session ID.
	 */
	private static function class_for_session( int $session_id ): int {
		global $wpdb;
		if ( $session_id <= 0 ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT class_id FROM %i WHERE id = %d', DbTables::sessions(), $session_id )
		);
	}

	/**
	 * The class a booking's session belongs to (0 when unknown).
	 *
	 * @param int $booking_id Booking ID.
	 */
	private static function class_for_booking( int $booking_id ): int {
		global $wpdb;
		if ( $booking_id <= 0 ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT s.class_id FROM %i b INNER JOIN %i s ON s.id = b.session_id WHERE b.id = %d',
				DbTables::bookings(),
				DbTables::sessions(),
				$booking_id
			)
		);
	}
}
