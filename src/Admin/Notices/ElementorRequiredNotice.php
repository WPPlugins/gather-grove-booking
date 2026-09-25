<?php
/**
 * Admin notice shown when Elementor (free) is not active — or is older than
 * the version this integration needs.
 *
 * The client-facing booking, schedule, package-shop, and dashboard surfaces
 * are Elementor widgets, so Elementor must be installed and active to display
 * them. The `Requires Plugins: elementor` header enforces this on WordPress
 * 6.5+; this notice covers WordPress 6.4 (where that header is ignored) and
 * makes the dependency obvious on the Plugins and Gather Grove screens.
 *
 * The second case is an Elementor below {@see ElementorManager::MIN_ELEMENTOR_VERSION}:
 * the widgets' register hooks do not exist there, so the integration does not
 * boot and, without this notice, the widgets would simply be missing from the
 * editor with no explanation.
 *
 * Not dismissible — it reflects a genuine functional requirement, not a tip.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Notices;

use GatherGrove\Booking\Elementor\ElementorManager;

defined( 'ABSPATH' ) || exit;

final class ElementorRequiredNotice {

	/**
	 * Registers hooks. Called from Admin::init().
	 */
	public function init(): void {
		add_action( 'admin_notices', [ $this, 'maybe_render' ] );
	}

	/**
	 * Renders the notice when Elementor is not loaded, or is below the floor,
	 * on relevant screens.
	 */
	public function maybe_render(): void {
		$loaded = (bool) did_action( 'elementor/loaded' );

		// Elementor is active and new enough — nothing to warn about.
		if ( $loaded && ElementorManager::installed_version_is_supported() ) {
			return;
		}

		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		$screen = get_current_screen();
		if ( ! $screen instanceof \WP_Screen ) {
			return;
		}

		// Show on the Plugins screen and on Booking's own admin pages.
		// 'gg-booking-', not 'gg-'/'gather-grove': the broad matches also hit
		// sibling GG plugins' screens (gg-forms-*, gather-grove-courses-*, …)
		// and stamped Booking's Elementor notice onto pages that don't need
		// Elementor at all.
		$is_relevant = ( 'plugins' === $screen->id )
			|| ( false !== strpos( $screen->id, 'gg-booking-' ) )
			|| ( false !== strpos( $screen->id, 'gather-grove-booking' ) );

		if ( ! $is_relevant ) {
			return;
		}

		if ( $loaded ) {
			$this->render_too_old();
			return;
		}

		$install_url = '';
		if ( current_user_can( 'install_plugins' ) ) {
			$install_url = wp_nonce_url(
				self_admin_url( 'update.php?action=install-plugin&plugin=elementor' ),
				'install-plugin_elementor'
			);
		}

		?>
		<div class="notice notice-warning">
			<p>
				<strong><?php esc_html_e( 'Gather Grove Booking', 'gather-grove-booking' ); ?></strong>
				&mdash;
				<?php esc_html_e( 'The booking form, schedule, and other client-facing pages are built with Elementor. Install and activate the free Elementor plugin to display them on your site. The admin area and booking engine work without it.', 'gather-grove-booking' ); ?>
				<?php if ( '' !== $install_url ) : ?>
					<a href="<?php echo esc_url( $install_url ); ?>"><?php esc_html_e( 'Install Elementor', 'gather-grove-booking' ); ?></a>
				<?php endif; ?>
			</p>
		</div>
		<?php
	}

	/**
	 * Elementor is active but older than the floor: say so, with the version
	 * numbers and an update link, so "my widgets are missing" has an answer.
	 */
	private function render_too_old(): void {
		$update_url = '';
		if ( current_user_can( 'update_plugins' ) ) {
			$update_url = wp_nonce_url(
				self_admin_url( 'update.php?action=upgrade-plugin&plugin=elementor%2Felementor.php' ),
				'upgrade-plugin_elementor/elementor.php'
			);
		}

		?>
		<div class="notice notice-warning">
			<p>
				<strong><?php esc_html_e( 'Gather Grove Booking', 'gather-grove-booking' ); ?></strong>
				&mdash;
				<?php
				printf(
					/* translators: 1: installed Elementor version, 2: minimum Elementor version. */
					esc_html__( 'Your Elementor is version %1$s; the booking widgets need Elementor %2$s or newer and are switched off until it is updated. The admin area and booking engine keep working.', 'gather-grove-booking' ),
					esc_html( ElementorManager::installed_version() ?? '?' ),
					esc_html( ElementorManager::MIN_ELEMENTOR_VERSION )
				);
				?>
				<?php if ( '' !== $update_url ) : ?>
					<a href="<?php echo esc_url( $update_url ); ?>"><?php esc_html_e( 'Update Elementor', 'gather-grove-booking' ); ?></a>
				<?php endif; ?>
			</p>
		</div>
		<?php
	}
}
