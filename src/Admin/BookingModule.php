<?php
/**
 * Admin Shell — Booking's own consumer-module registration + render callbacks.
 *
 * Booking registers itself into the Gather Grove Admin Shell — now hosted by
 * gather-grove-core (ADR 0001 Phase 2) — like any sibling plugin. The shell
 * host owns the registry/menu/dashboard/settings infrastructure; this class is
 * Booking's thin consumer adapter, kept in Booking because it couples to
 * Booking-only services (SettingsManager / RestApi / DashboardStatsService /
 * CurrencyHelper). The host never registers a consumer module itself — each
 * plugin self-registers by firing gather_grove/register_module.
 *
 * Per the menu policy (contract §13 R1/R2) Booking is a `top_level` module: it
 * keeps its existing top-level WP menu (owned by Admin::register_menu_pages())
 * and the shell does NOT re-render it. What the shell DOES consume (R3):
 *
 *   - dashboard_panel  → a card on the cross-plugin Gather Grove dashboard
 *                        widget.
 *   - settings_tab     → a tab on the unified Gather Grove → Settings page
 *                        (minimal body for now).
 *
 * `menu_callback` is required by the contract for every module, but for a
 * top_level module that owns its own menu it is only a defensive fallback —
 * the shell never invokes it while Booking renders its own dashboard. It
 * redirects to that dashboard rather than dying.
 *
 * Contract reference: gather-grove-core/docs/admin-shell-contract.md §§3, 4.2,
 * 4.3, 13.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\REST\RestApi;
use GatherGrove\Booking\Services\DashboardStatsService;
use GatherGrove\Booking\Utilities\CurrencyHelper;
use GatherGrove\Booking\Utilities\LabelHelper;
use GatherGrove\Core\Admin\Shell\Contract;

defined( 'ABSPATH' ) || exit;

final class BookingModule {

	/** Stable module id (kebab-case per Registry validation). */
	public const MODULE_ID = 'booking';

	/**
	 * Wires Booking's self-registration into the shell lifecycle.
	 *
	 * Hooks register() to init@1 rather than the contract's canonical
	 * plugins_loaded@PRIORITY_SIBLINGS_REGISTER: definition() translates its
	 * label/description, and translating before init trips WP 6.7's
	 * just-in-time textdomain notice. The host's register_module listener is
	 * attached permanently at boot (plugins_loaded@10) and every registry
	 * consumer (admin_menu@9, rest_api_init@10, dashboard) runs after init,
	 * so an init-time registration is observed by all of them; nothing in
	 * the suite consumes HOOK_ADMIN_SHELL_READY. Called from
	 * Plugin::register_hooks().
	 */
	public static function register_hooks(): void {
		add_action( 'init', [ self::class, 'register' ], 1 );
	}

	/**
	 * Fires Booking's gather_grove/register_module action.
	 *
	 * Bails when no shell host is listening (standalone install without
	 * gather-grove-core): definition() translates its label/description, and
	 * doing that at plugins_loaded trips WP 6.7's just-in-time textdomain
	 * notice — for a registration nothing would consume anyway.
	 */
	public static function register(): void {
		if ( false === has_action( Contract::HOOK_REGISTER_MODULE ) ) {
			return;
		}
		do_action( Contract::HOOK_REGISTER_MODULE, self::definition() );
	}

	/**
	 * The module shape handed to the shell Registry.
	 *
	 * @return array<string, mixed>
	 */
	public static function definition(): array {
		return [
			'id'              => self::MODULE_ID,
			'label'           => __( 'Bookings', 'gather-grove-booking' ),
			'version'         => GATHER_GROVE_VERSION,
			'capability'      => 'gg_manage_bookings',
			'placement'       => Contract::PLACEMENT_TOP_LEVEL,
			'icon'            => 'dashicons-calendar-alt',
			'order'           => 10,
			'menu_callback'   => [ self::class, 'render_menu' ],
			'settings_tab'    => [ self::class, 'render_settings_tab' ],
			'dashboard_panel' => [ self::class, 'render_dashboard_panel' ],
			// Booking's sections on the core Reports hub (ADR 0018, 1.242.0).
			// Lazy: core calls it only on the hub, its REST routes and exports.
			'report_sections' => [ \GatherGrove\Booking\Reports\Sections::class, 'all' ],
			'rest_namespace'  => RestApi::NAMESPACE,
			'description'     => __( 'Class scheduling, packages, memberships, and instructor tools.', 'gather-grove-booking' ),
		];
	}

	/**
	 * Cross-plugin dashboard panel data (contract §4.3).
	 *
	 * Returns a plain data array — the shell renders it. Invoked in a REST
	 * context after the dashboard paints (lazy load), so this MUST NOT touch
	 * the WP screen object. Numbers come from the shared
	 * DashboardStatsService (5-min transient), independent of any admin page.
	 *
	 * @return array{title:string, metrics:list<array{label:string,value:int|string,href:string}>, cta:array{label:string,href:string}}
	 */
	public static function render_dashboard_panel(): array {
		$stats    = DashboardStatsService::get();
		$currency = (string) SettingsManager::get( 'general.currency', 'USD' );

		return [
			'title'   => __( 'Bookings', 'gather-grove-booking' ),
			'metrics' => [
				[
					'label' => sprintf(
						/* translators: %s: lowercase plural class label e.g. "classes" or "events" */
						__( "Today's %s", 'gather-grove-booking' ),
						mb_strtolower( LabelHelper::class_plural() )
					),
					'value' => $stats['todays_sessions'],
					'href'  => admin_url( 'admin.php?page=gg-booking-sessions' ),
				],
				[
					'label' => __( 'Bookings today', 'gather-grove-booking' ),
					'value' => $stats['todays_bookings'],
					'href'  => admin_url( 'admin.php?page=gg-booking-bookings' ),
				],
				[
					'label' => __( 'Revenue this week', 'gather-grove-booking' ),
					'value' => CurrencyHelper::format( $stats['weekly_revenue'], $currency ),
					'href'  => \GatherGrove\Booking\Reports\HubBridge::url( 'money', [ 'range' => 'week' ] ),
				],
				[
					'label' => __( 'Active clients (30d)', 'gather-grove-booking' ),
					'value' => $stats['active_clients'],
					'href'  => admin_url( 'admin.php?page=gg-booking-clients' ),
				],
			],
			'cta'     => [
				'label' => __( 'View dashboard', 'gather-grove-booking' ),
				'href'  => admin_url( 'admin.php?page=gg-booking-dashboard' ),
			],
		];
	}

	/**
	 * Unified-settings tab body (contract §4.2).
	 *
	 * Minimal first cut — the shell's Settings page invokes this; for now it
	 * points at Booking's existing full Settings screen.
	 */
	public static function render_settings_tab(): void {
		echo '<h2>' . esc_html__( 'Bookings', 'gather-grove-booking' ) . '</h2>';
		echo '<p>' . esc_html__( 'Manage class scheduling, payments, branding, and booking rules.', 'gather-grove-booking' ) . '</p>';
		printf(
			'<p><a class="button button-primary" href="%s">%s</a></p>',
			esc_url( admin_url( 'admin.php?page=gg-booking-settings' ) ),
			esc_html__( 'Open Booking settings', 'gather-grove-booking' )
		);
	}

	/**
	 * Defensive menu fallback (see class docblock). Booking owns its own
	 * top-level menu, so the shell never calls this in the current design;
	 * if it ever does, send the user to the real dashboard rather than
	 * rendering an empty page.
	 */
	public static function render_menu(): void {
		wp_safe_redirect( admin_url( 'admin.php?page=gg-booking-dashboard' ) );
		exit;
	}
}
