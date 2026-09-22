<?php
/**
 * Admin notice shown when the studio's email setup is at high risk of landing
 * in spam — specifically the both-bad combination of no detected
 * email-delivery (SMTP) service AND a sender domain that doesn't match the
 * site (EmailHealthService level === 'warning').
 *
 * Displays on all Gather Grove admin screens, dismissible per-user via a
 * transient, automatically re-appearing after 7 days. Mirrors
 * StripeNotConfiguredNotice. A single soft issue (only one of the two) stays
 * informational on the System Status page and does NOT raise this notice, so
 * studios with a valid-but-uncommon setup aren't nagged.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Notices;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Services\EmailHealthService;

final class EmailDeliverabilityNotice {

	private const DISMISS_TRANSIENT_PREFIX = 'gather_grove_email_health_notice_dismissed_';
	private const DISMISS_DURATION         = WEEK_IN_SECONDS;
	private const NONCE_ACTION             = 'gather_grove_dismiss_email_health_notice';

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
		if ( ! $this->is_gg_screen() ) {
			return;
		}

		// Owner-level only — deliverability is a setup/billing-adjacent concern
		// and the fix (SMTP plugin, DNS) is the site owner's to action.
		if ( ! current_user_can( 'gg_manage_settings' ) ) {
			return;
		}

		// User dismissed recently — skip the health check entirely.
		$user_id = get_current_user_id();
		if ( get_transient( self::DISMISS_TRANSIENT_PREFIX . $user_id ) ) {
			return;
		}

		// Only the high-risk both-bad combination raises the notice.
		if ( 'warning' !== EmailHealthService::check()['level'] ) {
			return;
		}

		$status_url  = admin_url( 'admin.php?page=gg-booking-settings&tab=status' );
		$dismiss_url = wp_nonce_url(
			add_query_arg( 'gather_grove_dismiss_email_health_notice', '1' ),
			self::NONCE_ACTION
		);

		?>
		<div class="notice notice-warning gg-booking-notice">
			<p>
				<strong><?php esc_html_e( 'Gather Grove — your emails may be landing in spam', 'gather-grove-booking' ); ?></strong>
				<?php esc_html_e( 'Your site is sending booking emails from the server\'s built-in mailer with a sender address that doesn\'t match your domain — a combination inboxes usually treat as spam. Connecting an email-delivery service fixes it.', 'gather-grove-booking' ); ?>
				&nbsp;
				<a href="<?php echo esc_url( $status_url ); ?>" class="button button-small button-primary" style="margin-left:8px;">
					<?php esc_html_e( 'Check email health', 'gather-grove-booking' ); ?>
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
		if ( empty( $_GET['gather_grove_dismiss_email_health_notice'] ) ) {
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

		$redirect = remove_query_arg( [ 'gather_grove_dismiss_email_health_notice', '_wpnonce' ] );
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
