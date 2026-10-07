<?php
/**
 * Booking's side of the core Reports hub: what the hub asks a plugin for
 * (spec §12.2 item 14) and when Booking's cached sections go stale.
 *
 *  - `gather_grove/reports/locations` — Booking's published locations.
 *  - `gather_grove/reports/currency` — the studio's currency setting.
 *  - `gather_grove/reports/include_demo` — Demo Mode's QA toggle
 *    (`?gg_demo_data=1`, {@see DemoFilter::include_demo()}).
 *  - `gather_grove/reports/person_url` — Booking's client page, for a row
 *    no earlier answer (Pulse's member record) has claimed.
 *  - The hosting page: Booking → Reports draws the hub on a Booking-only
 *    site ({@see register_host()}).
 *  - Flushing: a write to the ledger, a booking or a membership marks
 *    Booking's sections stale; one `gather_grove/reports/flush` fires at
 *    the end of the request, however many writes it made.
 *
 * Every hook is a no-op without the core Reports payload (an older core
 * copy winning arbitration), so nothing here can fatal on one.
 *
 * @package GatherGrove\Booking\Reports
 * @since   1.242.0
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Reports;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\PostTypes\LocationPostType;
use GatherGrove\Booking\Services\Reports\DemoFilter;

final class HubBridge {

	/** Booking's Reports page slug, which hosts the hub when the Gather Grove menu is absent. */
	public const PAGE = 'gg-booking-reports';

	/**
	 * Booking writes that change a report number. Each marks the sections
	 * stale; the cache's 5-minute TTL covers anything not listed.
	 */
	private const WRITE_HOOKS = [
		'gather_grove_booking_confirmed',
		'gather_grove_booking_cancelled',
		'gather_grove_booking_reinstated',
		'gather_grove_booking_payment_confirmed',
		'gather_grove_booking_refunded_via_webhook',
		'gather_grove_booking_seats_added',
		'gather_grove_session_completed',
		'gather_grove_session_auto_completed',
		'gather_grove_session_cancelled',
		'gather_grove_session_edited',
		'gather_grove_sessions_generated',
		'gather_grove_waitlist_joined',
		'gather_grove_waitlist_promoted',
		'gather_grove_package_purchased',
		'gather_grove_package_exhausted',
		'gather_grove_membership_cancelled',
		'gather_grove_membership_renewed',
		'gather_grove_membership_payment_failed',
		'gather_grove_membership_payment_cured',
		'gather_grove_membership_gifted',
		'gather_grove_membership_requested',
		'gather_grove_plan_installment_paid',
		'gather_grove_plan_completed',
		'gather_grove_plan_defaulted',
		'gather_grove_invoice_paid',
	];

	/**
	 * Whether a flush is owed at shutdown.
	 *
	 * @var bool
	 */
	private static bool $dirty = false;

	/**
	 * Whether hooks are wired.
	 *
	 * @var bool
	 */
	private static bool $hooked = false;

	private function __construct() {
	}

	/**
	 * Wire every filter and listener. Called from Plugin::register_hooks().
	 */
	public static function register_hooks(): void {
		if ( self::$hooked ) {
			return;
		}
		self::$hooked = true;

		add_filter( 'gather_grove/reports/locations', [ self::class, 'locations' ] );
		add_filter( 'gather_grove/reports/currency', [ self::class, 'currency' ] );
		add_filter( 'gather_grove/reports/include_demo', [ self::class, 'include_demo' ] );
		add_filter( 'gather_grove/reports/person_url', [ self::class, 'person_url' ], 20, 2 );

		// Before admin_enqueue_scripts, so the hub's assets load in the head
		// of Booking's page and Hub::url() points at it (spec §12.2 item 9).
		add_action( 'admin_menu', [ self::class, 'register_host' ], 5 );
		add_action( 'admin_enqueue_scripts', [ self::class, 'maybe_enqueue_refund_prompt' ] );

		foreach ( self::WRITE_HOOKS as $hook ) {
			add_action( $hook, [ self::class, 'dirty' ], 99, 0 );
		}
	}

	/**
	 * Declare Booking → Reports as a page that hosts the hub.
	 */
	public static function register_host(): void {
		if ( class_exists( '\GatherGrove\Core\Reports\Hub' ) ) {
			\GatherGrove\Core\Reports\Hub::register_host( Sections::MODULE, self::PAGE );
		}
	}

	/**
	 * The inline refund prompt behind the Transactions rows' Refund action,
	 * on the hub's pages (Gather Grove → Reports, or Booking → Reports), for
	 * a viewer who may refund.
	 *
	 * @param mixed $hook The admin page hook suffix.
	 */
	public static function maybe_enqueue_refund_prompt( $hook ): void {
		if ( self::available() && \GatherGrove\Core\Reports\Hub::is_hub_hook( (string) $hook ) && current_user_can( 'gg_manage_bookings' ) ) {
			self::enqueue_refund_prompt();
		}
	}

	/**
	 * Enqueue the refund prompt script (`assets/admin/js/refund-prompt.js`).
	 */
	public static function enqueue_refund_prompt(): void {
		wp_enqueue_script(
			'gather-grove-refund-prompt',
			GATHER_GROVE_PLUGIN_URL . 'assets/admin/js/refund-prompt.js',
			[],
			GATHER_GROVE_VERSION,
			true
		);
	}

	/**
	 * Whether core's Reports hub is here to draw Booking → Reports.
	 */
	public static function available(): bool {
		return class_exists( '\GatherGrove\Core\Reports\Hub' );
	}

	/**
	 * Where the hub lives on this site, opened at a group: Gather Grove →
	 * Reports when the suite menu renders, else Booking → Reports.
	 *
	 * @param array<string, mixed> $args Extra query args.
	 */
	public static function url( string $group = '', array $args = [] ): string {
		if ( ! self::available() ) {
			return admin_url( 'admin.php?page=' . self::PAGE );
		}

		return \GatherGrove\Core\Reports\Hub::url( $group, $args );
	}

	/**
	 * Booking's published locations, id => name.
	 *
	 * @param mixed $locations Earlier answers.
	 * @return array<int, string>
	 */
	public static function locations( $locations ): array {
		$out = is_array( $locations ) ? $locations : [];

		$posts = get_posts(
			[
				'post_type'      => LocationPostType::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 100,
				'orderby'        => 'title',
				'order'          => 'ASC',
				'fields'         => 'ids',
			]
		);
		foreach ( $posts as $id ) {
			$out[ (int) $id ] = get_the_title( (int) $id );
		}

		return $out;
	}

	/**
	 * The studio's currency (ISO code).
	 *
	 * @param mixed $currency Earlier answer.
	 */
	public static function currency( $currency ): string {
		$setting = (string) SettingsManager::get( 'general.currency', '' );

		return '' !== $setting ? strtoupper( $setting ) : ( is_string( $currency ) && '' !== $currency ? $currency : 'USD' );
	}

	/**
	 * Demo rows count only with Demo Mode's QA toggle on.
	 *
	 * @param mixed $include Earlier answer.
	 */
	public static function include_demo( $include ): bool {
		return (bool) $include || DemoFilter::include_demo();
	}

	/**
	 * A person in a report list links to Booking's client page — unless an
	 * earlier answer (Pulse's member record) already did.
	 *
	 * @param mixed $url    Earlier answer.
	 * @param mixed $person The row's person: user_id, client_id, email.
	 */
	public static function person_url( $url, $person ): string {
		if ( is_string( $url ) && '' !== $url ) {
			return $url;
		}

		$user_id = is_array( $person ) ? (int) ( $person['user_id'] ?? 0 ) : 0;
		if ( $user_id <= 0 ) {
			return '';
		}

		return add_query_arg(
			[
				'page'    => 'gg-booking-clients',
				'view'    => 'detail',
				'user_id' => $user_id,
			],
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Mark Booking's sections stale; the flush itself runs once, at shutdown.
	 */
	public static function dirty(): void {
		if ( self::$dirty ) {
			return;
		}
		self::$dirty = true;
		add_action( 'shutdown', [ self::class, 'flush' ], 0 );
	}

	/**
	 * Flush Booking's cached sections now (core bumps their generation).
	 */
	public static function flush(): void {
		self::$dirty = false;
		do_action( 'gather_grove/reports/flush', [ Sections::MODULE ] );
	}
}
