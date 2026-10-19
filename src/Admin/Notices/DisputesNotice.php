<?php
/**
 * Chargeback notices (access & money spec §3.5, rule 214).
 *
 * Two notices, on Booking's screens and the WordPress Dashboard:
 *
 *   1. **Open chargebacks** (managers, `gg_manage_bookings`): how many are
 *      open, and each one's client, amount and respond-by date with a link
 *      to it in Stripe — the soonest first. Not dismissible: it goes when
 *      the disputes close.
 *   2. **Reconnect webhooks, once** (site owners, `manage_options`): a site
 *      whose Stripe endpoint was connected before 1.250.0 is not subscribed
 *      to the `charge.dispute.*` events, so it would never hear of a
 *      chargeback. Shown until Connect Webhook Automatically has been run
 *      since (the endpoint is updated in place, keeping its signing secret),
 *      a dispute event arrives, or the owner dismisses it. (The 1.236.0
 *      `invoice.finalized` lesson: an upgrade note alone is never read.)
 *
 * @package GatherGrove\Booking\Admin\Notices
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Notices;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Ajax\StripeSettingsAjax;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Payments\Gateways\StripeGateway;
use GatherGrove\Booking\Services\Disputes;

final class DisputesNotice {

	public const DISMISS_OPTION = 'gather_grove_dispute_webhook_notice_dismissed';

	/** Dismissed: the 1.256.0 `invoice.created` reconnect line (rule 228). */
	public const TERMS_DISMISS_OPTION = 'gather_grove_terms_webhook_notice_dismissed';
	private const TERMS_QUERY_ARG     = 'gather_grove_dismiss_terms_webhook_notice';
	private const NONCE_ACTION  = 'gather_grove_dismiss_dispute_webhook_notice';
	private const QUERY_ARG     = 'gather_grove_dismiss_dispute_webhook_notice';

	/** At most this many open disputes are listed; the rest are counted. */
	private const LIST_LIMIT = 5;

	public function init(): void {
		add_action( 'admin_notices', [ $this, 'maybe_render' ] );
		add_action( 'admin_init', [ $this, 'handle_dismiss' ] );
	}

	public function maybe_render(): void {
		if ( ! $this->is_relevant_screen() ) {
			return;
		}

		if ( current_user_can( Disputes::CAP ) ) {
			$this->render_open();
		}

		if ( current_user_can( 'manage_options' ) && self::needs_reconnect() ) {
			$this->render_reconnect();
		} elseif ( current_user_can( 'manage_options' ) && self::needs_reconnect_for_terms() ) {
			$this->render_reconnect_terms();
		}
	}

	/**
	 * True when this site's Stripe endpoint is (probably) not subscribed to
	 * the dispute events: Stripe is set up with a webhook secret, and nothing
	 * since 1.250.0 says otherwise.
	 */
	public static function needs_reconnect(): bool {
		if ( '1' === (string) get_option( self::DISMISS_OPTION, '' ) || '1' === (string) get_option( Disputes::EVENTS_SEEN_OPTION, '' ) ) {
			return false;
		}
		if ( '' === (string) SettingsManager::get( 'payments.stripe_webhook_secret', '' ) || ! ( new StripeGateway() )->is_available() ) {
			return false;
		}

		$synced = get_option( StripeSettingsAjax::SYNCED_EVENTS_OPTION, [] );
		$synced = is_array( $synced ) ? $synced : [];

		return [] !== array_diff( Disputes::EVENTS, $synced );
	}

	private function render_open(): void {
		$count = Disputes::count_open();
		if ( $count <= 0 ) {
			return;
		}

		$rows = Disputes::open( self::LIST_LIMIT );
		?>
		<div class="notice notice-error gg-booking-notice gg-booking-disputes-notice">
			<p>
				<strong>
					<?php
					echo esc_html( sprintf(
						/* translators: %d: number of open chargebacks */
						_n( '%d chargeback needs your answer', '%d chargebacks need your answer', $count, 'gather-grove-booking' ),
						$count
					) );
					?>
				</strong>
				<?php esc_html_e( 'A client disputed a payment with their bank. Send Stripe your evidence before the date shown — their access stays as it is unless the dispute is lost.', 'gather-grove-booking' ); ?>
			</p>
			<ul style="margin:0 0 10px 18px;list-style:disc;">
				<?php foreach ( $rows as $row ) : ?>
					<?php $ctx = Disputes::describe( $row ); ?>
					<li>
						<?php
						echo esc_html( '' !== $ctx['due']
							? sprintf(
								/* translators: 1: client name, 2: amount, 3: what it paid for, 4: respond-by date */
								__( '%1$s — %2$s for %3$s. Respond by %4$s.', 'gather-grove-booking' ),
								$ctx['who'],
								$ctx['amount'],
								$ctx['what'],
								$ctx['due']
							)
							: sprintf(
								/* translators: 1: client name, 2: amount, 3: what it paid for */
								__( '%1$s — %2$s for %3$s.', 'gather-grove-booking' ),
								$ctx['who'],
								$ctx['amount'],
								$ctx['what']
							) );
						?>
						<a href="<?php echo esc_url( Disputes::dashboard_url( $row ) ); ?>" target="_blank" rel="noopener noreferrer">
							<?php esc_html_e( 'Respond in Stripe', 'gather-grove-booking' ); ?>
						</a>
					</li>
				<?php endforeach; ?>
			</ul>
		</div>
		<?php
	}

	/**
	 * True when this site's endpoint (probably) does not send
	 * `invoice.created` — connected before 1.256.0 — so membership invoices
	 * can't get their own payment terms (rule 228). Same test as the
	 * chargeback line: Stripe set up, the event never seen, not dismissed.
	 */
	public static function needs_reconnect_for_terms(): bool {
		
		// InvoiceTerms read stays inside the fence: the free build strips it.
		$waiting = false;
		
		if ( ! $waiting ) {
			return false;
		}
		if ( '1' === (string) get_option( self::TERMS_DISMISS_OPTION, '' ) ) {
			return false;
		}
		if ( '' === (string) SettingsManager::get( 'payments.stripe_webhook_secret', '' ) || ! ( new StripeGateway() )->is_available() ) {
			return false;
		}

		$synced = get_option( StripeSettingsAjax::SYNCED_EVENTS_OPTION, [] );
		$synced = is_array( $synced ) ? $synced : [];

		return ! in_array( 'invoice.created', $synced, true );
	}

	private function render_reconnect_terms(): void {
		$settings_url = admin_url( 'admin.php?page=gg-booking-settings&tab=payments' );
		$dismiss_url  = wp_nonce_url( add_query_arg( self::TERMS_QUERY_ARG, '1' ), self::NONCE_ACTION );
		?>
		<div class="notice notice-warning gg-booking-notice">
			<p>
				<strong><?php esc_html_e( 'Reconnect webhooks to keep invoice terms up to date', 'gather-grove-booking' ); ?></strong>
				<?php esc_html_e( 'Each membership invoice can now show that membership\'s current due day and late fee. Your Stripe webhook was set up before this, so it does not send the event this needs yet. Click Connect Webhook Automatically once — your existing webhook is updated and keeps working.', 'gather-grove-booking' ); ?>
				&nbsp;
				<a href="<?php echo esc_url( $settings_url ); ?>" class="button button-small button-primary" style="margin-left:8px;">
					<?php esc_html_e( 'Open payment settings', 'gather-grove-booking' ); ?>
				</a>
				<a href="<?php echo esc_url( $dismiss_url ); ?>" style="margin-left:12px;font-size:12px;color:#6b7280;text-decoration:none;">
					<?php esc_html_e( 'Dismiss', 'gather-grove-booking' ); ?>
				</a>
			</p>
		</div>
		<?php
	}

	private function render_reconnect(): void {
		$settings_url = admin_url( 'admin.php?page=gg-booking-settings&tab=payments' );
		$dismiss_url  = wp_nonce_url( add_query_arg( self::QUERY_ARG, '1' ), self::NONCE_ACTION );
		?>
		<div class="notice notice-warning gg-booking-notice">
			<p>
				<strong><?php esc_html_e( 'Reconnect webhooks to receive chargeback alerts', 'gather-grove-booking' ); ?></strong>
				<?php esc_html_e( 'Booking now tells you the moment a client disputes a payment, and keeps your revenue right when Stripe takes the money back. Your Stripe webhook was set up before this, so it does not send those events yet. Click Connect Webhook Automatically once — your existing webhook is updated and keeps working.', 'gather-grove-booking' ); ?>
				&nbsp;
				<a href="<?php echo esc_url( $settings_url ); ?>" class="button button-small button-primary" style="margin-left:8px;">
					<?php esc_html_e( 'Open payment settings', 'gather-grove-booking' ); ?>
				</a>
				<a href="<?php echo esc_url( $dismiss_url ); ?>" style="margin-left:12px;font-size:12px;color:#6b7280;text-decoration:none;">
					<?php esc_html_e( 'Dismiss', 'gather-grove-booking' ); ?>
				</a>
			</p>
		</div>
		<?php
	}

	public function handle_dismiss(): void {
		$terms = ! empty( $_GET[ self::TERMS_QUERY_ARG ] );
		if ( empty( $_GET[ self::QUERY_ARG ] ) && ! $terms ) {
			return;
		}

		check_admin_referer( self::NONCE_ACTION );

		if ( current_user_can( 'manage_options' ) ) {
			update_option( $terms ? self::TERMS_DISMISS_OPTION : self::DISMISS_OPTION, '1', false );
		}

		wp_safe_redirect( remove_query_arg( [ self::QUERY_ARG, self::TERMS_QUERY_ARG, '_wpnonce' ] ) );
		exit;
	}

	/** Booking's own screens and the WordPress Dashboard. */
	private function is_relevant_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return false;
		}

		$id = (string) ( $screen->id ?? '' );

		return 'dashboard' === $id
			|| str_contains( $id, 'gg-booking' )
			|| str_contains( $id, 'gather-grove-booking' );
	}
}
