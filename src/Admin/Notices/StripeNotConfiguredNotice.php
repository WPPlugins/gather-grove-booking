<?php
/**
 * Admin notice shown when Stripe is not configured.
 *
 * Displays on all Gather Grove admin pages when no valid Stripe keys are
 * saved. Dismissible per-user via a transient. Automatically re-appears
 * after 7 days in case the user dismissed without configuring.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Notices;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Payments\Gateways\StripeGateway;

final class StripeNotConfiguredNotice {

	private const DISMISS_TRANSIENT_PREFIX = 'gather_grove_stripe_notice_dismissed_';
	private const DISMISS_DURATION         = WEEK_IN_SECONDS;
	private const NONCE_ACTION             = 'gather_grove_dismiss_stripe_notice';

	/**
	 * Registers hooks. Called from Admin::init().
	 */
	public function init(): void {
		add_action( 'admin_notices', [ $this, 'maybe_render' ] );
		add_action( 'admin_init',   [ $this, 'handle_dismiss' ] );
	}

	/**
	 * Renders the notice if conditions are met.
	 */
	public function maybe_render(): void {
		// Only show on Gather Grove admin screens.
		if ( ! $this->is_gg_screen() ) {
			return;
		}

		// Stripe is configured — no notice needed.
		if ( ( new StripeGateway() )->is_available() ) {
			return;
		}

		// User dismissed recently.
		$user_id = get_current_user_id();
		if ( get_transient( self::DISMISS_TRANSIENT_PREFIX . $user_id ) ) {
			return;
		}

		$settings_url = admin_url( 'admin.php?page=gg-booking-settings&tab=payments' );
		$dismiss_url  = wp_nonce_url(
			add_query_arg( 'gather_grove_dismiss_stripe_notice', '1' ),
			self::NONCE_ACTION
		);

		?>
		<div class="notice notice-warning gg-booking-notice">
			<p>
				<strong><?php esc_html_e( 'Gather Grove — Stripe not configured', 'gather-grove-booking' ); ?></strong>
				<?php esc_html_e( 'Booking payments are disabled. Add your Stripe API keys to start accepting payments.', 'gather-grove-booking' ); ?>
				&nbsp;
				<a href="<?php echo esc_url( $settings_url ); ?>" class="button button-small button-primary" style="margin-left:8px;">
					<?php esc_html_e( 'Configure Stripe', 'gather-grove-booking' ); ?>
				</a>
				<a href="<?php echo esc_url( $dismiss_url ); ?>" style="margin-left:12px;font-size:12px;color:#6b7280;text-decoration:none;">
					<?php esc_html_e( 'Dismiss for 7 days', 'gather-grove-booking' ); ?>
				</a>
			</p>
		</div>
		<?php
	}

	/**
	 * Handles the dismiss action — sets a per-user transient.
	 */
	public function handle_dismiss(): void {
		if ( empty( $_GET['gather_grove_dismiss_stripe_notice'] ) ) {
			return;
		}

		check_admin_referer( self::NONCE_ACTION );

		$user_id = get_current_user_id();
		if ( $user_id > 0 ) {
			set_transient(
				self::DISMISS_TRANSIENT_PREFIX . $user_id,
				'1',
				self::DISMISS_DURATION
			);
		}

		// Redirect back to the same page without the query arg.
		$redirect = remove_query_arg( [ 'gather_grove_dismiss_stripe_notice', '_wpnonce' ] );
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Returns true when the current screen belongs to Gather Grove.
	 */
	private function is_gg_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return false;
		}

		$screen_id  = (string) ( $screen->id ?? '' );
		$post_type  = (string) ( $screen->post_type ?? '' );
		$gg_screens = [ 'gg-booking-dashboard', 'gg-booking-sessions', 'gg-booking-bookings', 'gg-booking-clients', 'gg-booking-settings', 'gg-booking-attendance', 'gg-booking-reports', 'gg-booking-invoices', 'gg-booking-promo-codes' ];

		if ( false !== strpos( $screen_id, 'gather-grove-booking' ) ) {
			return true;
		}

		foreach ( $gg_screens as $slug ) {
			if ( false !== strpos( $screen_id, $slug ) ) {
				return true;
			}
		}

		return in_array( $post_type, [ 'ggrove_class', 'ggrove_instructor', 'ggrove_location', 'ggrove_package', 'ggrove_waiver' ], true );
	}
}
