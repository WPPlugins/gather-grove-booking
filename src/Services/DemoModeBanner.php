<?php
/**
 * Demo Mode banner (Demo Mode, Phase 4d).
 *
 * A persistent, unmissable signal that the site is a sandbox — shown whenever
 * DemoMode::is_active(). Two surfaces, two audiences:
 *   - a WP admin-bar node linking to the Demo Mode settings card — operator
 *     chrome, gated on `gg_manage_bookings` (same pattern as RoleSwitcher)
 *     so members/subscribers with an admin bar never see it; and
 *   - a slim fixed bar at the bottom of the public front end so EVERY visitor
 *     knows bookings aren't real and no emails are sent — deliberately NOT
 *     capability-gated; demo visitors are its audience.
 *
 * Self-checks DemoMode::is_active() at render time, so register_hooks() is
 * safe to call unconditionally — nothing renders on a normal site.
 *
 * @package GatherGrove\Booking
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

final class DemoModeBanner {

	/** Wires the admin-bar node + the front-end bar. Called from Plugin. */
	public function register_hooks(): void {
		add_action( 'admin_bar_menu', [ $this, 'add_admin_bar_node' ], 100 );
		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_admin_bar_style' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_admin_bar_style' ] );
		add_action( 'wp_footer', [ $this, 'render_frontend_banner' ] );
	}

	/**
	 * Adds the "Demo Mode" admin-bar node, linking to the settings card.
	 *
	 * Operator chrome only — gated on `gg_manage_bookings` (the RoleSwitcher
	 * pattern) so a plain subscriber or gg_client with an admin bar never
	 * sees it. Demo visitors get the ungated front-end bar instead.
	 *
	 * @param \WP_Admin_Bar $bar The admin bar instance.
	 */
	public function add_admin_bar_node( \WP_Admin_Bar $bar ): void {
		if ( ! DemoMode::is_active() || ! current_user_can( 'gg_manage_bookings' ) ) {
			return;
		}

		$bar->add_node(
			[
				'id'    => 'gg-demo-mode',
				'title' => '⚑ ' . esc_html__( 'Demo Mode', 'gather-grove-booking' ),
				'href'  => esc_url( admin_url( 'admin.php?page=gg-booking-settings&tab=general' ) ),
				'meta'  => [
					'title' => esc_attr__( 'This site is in Demo Mode — bookings are not real and no emails are sent. Click to manage.', 'gather-grove-booking' ),
				],
			]
		);
	}

	/**
	 * Amber-tints the admin-bar node so it reads as a live warning rather than
	 * blending into the rest of the bar. Attached to core's always-registered
	 * `admin-bar` style handle (enqueued in both wp-admin and the front end
	 * whenever the bar shows); cheap no-op when demo mode is off.
	 */
	public function enqueue_admin_bar_style(): void {
		if ( ! DemoMode::is_active() || ! is_admin_bar_showing() || ! current_user_can( 'gg_manage_bookings' ) ) {
			return;
		}
		wp_add_inline_style(
			'admin-bar',
			'#wpadminbar #wp-admin-bar-gg-demo-mode > .ab-item{background:#b26a00;color:#fff;font-weight:600;}#wpadminbar #wp-admin-bar-gg-demo-mode:hover > .ab-item{background:#8f5500;}'
		);
	}

	/**
	 * Renders the front-end sandbox bar. Front end only — the admin-bar node
	 * already covers wp-admin. Intentionally NOT capability-gated: this bar
	 * exists to tell demo VISITORS they're in a sandbox (bookings aren't
	 * real, no emails), so it must show to everyone.
	 */
	public function render_frontend_banner(): void {
		if ( is_admin() || ! DemoMode::is_active() ) {
			return;
		}
		?>
		<div class="gg-demo-banner" role="status" style="position:fixed;left:0;right:0;bottom:0;z-index:99999;background:#b26a00;color:#fff;text-align:center;font-size:13px;line-height:1.5;padding:8px 16px;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;box-shadow:0 -1px 6px rgba(0,0,0,0.15);">
			<strong>⚑ <?php esc_html_e( 'Demo Mode', 'gather-grove-booking' ); ?></strong>
			&nbsp;<?php esc_html_e( "You're exploring a sandbox — bookings aren't real, no cards are charged, and no emails are sent.", 'gather-grove-booking' ); ?>
		</div>
		<?php
	}
}
