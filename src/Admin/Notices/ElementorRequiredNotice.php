<?php
/**
 * Admin notices about Elementor — which Booking RECOMMENDS for visual editing
 * but no longer requires (works without Elementor, 1.252.0).
 *
 * Every client-facing surface (schedule, booking form / checkout, member
 * portal, login, package shop, Front Desk…) renders from a shortcode on any
 * theme or builder — WPBakery, Gutenberg, Divi, a classic theme — and from the
 * matching Elementor widget when Elementor is active. So:
 *
 * - Elementor absent: a one-time, dismissible tip on Booking's dashboard
 *   pointing at the shortcodes ("Using Gather Grove without Elementor"). Not
 *   on the Plugins screen — nothing is wrong.
 * - Elementor active but below {@see ElementorManager::MIN_ELEMENTOR_VERSION}:
 *   the widgets' register hooks do not exist there, so the integration does not
 *   boot; this warning explains why the widgets are missing from the editor
 *   (the shortcodes keep working).
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Notices;

use GatherGrove\Booking\Elementor\ElementorManager;

defined( 'ABSPATH' ) || exit;

final class ElementorRequiredNotice {

	/** User-meta flag set when an admin dismisses the "no Elementor" tip. */
	public const DISMISS_META = 'gg_booking_dismissed_elementor_tip';

	/** Query arg (nonce-checked) that dismisses the tip. */
	private const DISMISS_ARG = 'gg_booking_dismiss_elementor_tip';

	/**
	 * Registers hooks. Called from Admin::init().
	 */
	public function init(): void {
		add_action( 'admin_notices', [ $this, 'maybe_render' ] );
		add_action( 'admin_init', [ $this, 'maybe_dismiss' ] );
	}

	/**
	 * Records the dismissal of the "no Elementor" tip for the current user.
	 */
	public function maybe_dismiss(): void {
		if ( ! isset( $_GET[ self::DISMISS_ARG ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified just below.
			return;
		}
		if ( ! check_admin_referer( self::DISMISS_ARG ) ) {
			return;
		}
		update_user_meta( get_current_user_id(), self::DISMISS_META, 1 );
		wp_safe_redirect( remove_query_arg( [ self::DISMISS_ARG, '_wpnonce' ] ) );
		exit;
	}

	/**
	 * Renders the too-old warning (Plugins + Booking screens), or the
	 * shortcode tip (Booking dashboard only) when Elementor is not active.
	 */
	public function maybe_render(): void {
		$loaded = (bool) did_action( 'elementor/loaded' );

		// Elementor is active and new enough — nothing to say.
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

		if ( $loaded ) {
			// 'gg-booking-', not 'gg-'/'gather-grove': the broad matches also
			// hit sibling GG plugins' screens.
			$is_relevant = ( 'plugins' === $screen->id )
				|| ( false !== strpos( $screen->id, 'gg-booking-' ) )
				|| ( false !== strpos( $screen->id, 'gather-grove-booking' ) );
			if ( $is_relevant ) {
				$this->render_too_old();
			}
			return;
		}

		// Elementor absent: a tip, on Booking's own dashboard only, once.
		if ( false === strpos( $screen->id, 'gather-grove-booking' ) && false === strpos( $screen->id, 'gg-booking-dashboard' ) ) {
			return;
		}
		if ( get_user_meta( get_current_user_id(), self::DISMISS_META, true ) ) {
			return;
		}

		$dismiss_url = wp_nonce_url( add_query_arg( self::DISMISS_ARG, '1' ), self::DISMISS_ARG );
		$docs_url    = 'https://gathergrove.io/docs/booking/without-elementor/';

		?>
		<div class="notice notice-info">
			<p>
				<strong><?php esc_html_e( 'Gather Grove Booking', 'gather-grove-booking' ); ?></strong>
				&mdash;
				<?php esc_html_e( 'Your schedule, booking form, member account, login and shop work on any theme or page builder: add them to a page with a shortcode such as [gather_grove_schedule] or [gather_grove_booking_form]. Elementor is optional — install it if you want to design these pages visually.', 'gather-grove-booking' ); ?>
				<a href="<?php echo esc_url( $docs_url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'See every shortcode', 'gather-grove-booking' ); ?></a>
				&middot;
				<a href="<?php echo esc_url( $dismiss_url ); ?>"><?php esc_html_e( 'Dismiss', 'gather-grove-booking' ); ?></a>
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
					esc_html__( 'Your Elementor is version %1$s; the booking widgets need Elementor %2$s or newer and are switched off until it is updated. The booking shortcodes, the admin area and the booking engine keep working.', 'gather-grove-booking' ),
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
