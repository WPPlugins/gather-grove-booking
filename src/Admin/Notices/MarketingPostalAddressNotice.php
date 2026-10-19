<?php
/**
 * Admin notice: marketing email is on, but the studio has not set the postal
 * address every marketing email must carry (CAN-SPAM; rule 227, audit CS-6).
 *
 * Booking refuses each marketing send without it (skip reason
 * `no_postal_address`), so this says so once, plainly, with a link to core's
 * Email delivery page where the address is set. Shown on Gather Grove admin
 * screens to people who manage settings, only while at least one marketing
 * automation is switched on and no address is set. Dismissible per user for
 * 7 days, like the other Booking setup notices (StripeNotConfiguredNotice,
 * EmailDeliverabilityNotice); it comes back while the condition holds.
 *
 * @package GatherGrove\Booking\Admin\Notices
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Notices;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Notifications\MarketingMail;

final class MarketingPostalAddressNotice {

	private const DISMISS_TRANSIENT_PREFIX = 'gather_grove_postal_notice_dismissed_';
	private const DISMISS_DURATION         = WEEK_IN_SECONDS;
	private const NONCE_ACTION             = 'gather_grove_dismiss_postal_notice';
	private const QUERY_ARG                = 'gather_grove_dismiss_postal_notice';

	/**
	 * Registers hooks. Called from Admin::init().
	 */
	public function init(): void {
		add_action( 'admin_notices', [ $this, 'maybe_render' ] );
		add_action( 'admin_init', [ $this, 'handle_dismiss' ] );
	}

	/**
	 * Whether the notice applies (any screen check aside).
	 */
	public static function applies(): bool {
		return MarketingMail::marketing_automation_enabled() && ! MarketingMail::postal_address_ready();
	}

	/**
	 * Renders the notice if conditions are met.
	 */
	public function maybe_render(): void {
		if ( ! $this->is_gg_screen() || ! current_user_can( 'gg_manage_settings' ) ) {
			return;
		}
		if ( get_transient( self::DISMISS_TRANSIENT_PREFIX . get_current_user_id() ) ) {
			return;
		}
		if ( ! self::applies() ) {
			return;
		}

		$dismiss_url = wp_nonce_url( add_query_arg( self::QUERY_ARG, '1' ), self::NONCE_ACTION );
		?>
		<div class="notice notice-warning gg-booking-notice gg-booking-postal-notice">
			<p>
				<strong><?php esc_html_e( 'Your marketing emails are not being sent', 'gather-grove-booking' ); ?></strong>
				<?php esc_html_e( 'The law requires a postal address in every marketing email, and your studio\'s isn\'t set yet. Until you add it, news, offers, birthday and win-back emails are held back. Booking confirmations, reminders and receipts still go out as normal.', 'gather-grove-booking' ); ?>
				&nbsp;
				<a href="<?php echo esc_url( MarketingMail::address_settings_url() ); ?>" class="button button-small button-primary" style="margin-left:8px;">
					<?php esc_html_e( 'Add your postal address', 'gather-grove-booking' ); ?>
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
		if ( empty( $_GET[ self::QUERY_ARG ] ) ) {
			return;
		}

		check_admin_referer( self::NONCE_ACTION );

		$user_id = get_current_user_id();
		if ( $user_id > 0 ) {
			set_transient( self::DISMISS_TRANSIENT_PREFIX . $user_id, '1', self::DISMISS_DURATION );
		}

		wp_safe_redirect( remove_query_arg( [ self::QUERY_ARG, '_wpnonce' ] ) );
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
