<?php
/**
 * Admin notice: after a privacy erase, Stripe could not be told to forget an
 * erased client's name and email (rule 229). Lists the customers to clean up
 * by hand, until a site owner clicks "Done".
 *
 * @package GatherGrove\Booking\Admin\Notices
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Notices;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Services\MemberPrivacy;

final class PrivacyStripeNotice {

	private const NONCE_ACTION = 'gather_grove_privacy_stripe_done';
	private const QUERY_ARG    = 'gather_grove_privacy_stripe_done';

	public function init(): void {
		add_action( 'admin_notices', [ $this, 'maybe_render' ] );
		add_action( 'admin_init', [ $this, 'handle_done' ] );
	}

	public function maybe_render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$customers = MemberPrivacy::stripe_failures();
		if ( [] === $customers ) {
			return;
		}
		$done_url = wp_nonce_url( add_query_arg( self::QUERY_ARG, '1' ), self::NONCE_ACTION );
		?>
		<div class="notice notice-warning gg-booking-notice">
			<p>
				<strong><?php esc_html_e( 'Stripe still has an erased client\'s details', 'gather-grove-booking' ); ?></strong>
				<?php
				echo esc_html( sprintf(
					/* translators: %s: Stripe customer ids, comma separated */
					__( 'A personal data erase finished on this site, but Stripe could not be updated. Remove the name, email, phone and address from these customers in your Stripe Dashboard: %s', 'gather-grove-booking' ),
					implode( ', ', $customers )
				) );
				?>
				<a href="<?php echo esc_url( $done_url ); ?>" style="margin-left:12px;">
					<?php esc_html_e( 'Done', 'gather-grove-booking' ); ?>
				</a>
			</p>
		</div>
		<?php
	}

	public function handle_done(): void {
		if ( empty( $_GET[ self::QUERY_ARG ] ) ) {
			return;
		}
		check_admin_referer( self::NONCE_ACTION );
		if ( current_user_can( 'manage_options' ) ) {
			MemberPrivacy::clear_stripe_failures();
		}
		wp_safe_redirect( remove_query_arg( [ self::QUERY_ARG, '_wpnonce' ] ) );
		exit;
	}
}
