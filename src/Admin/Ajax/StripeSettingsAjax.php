<?php
/**
 * AJAX handler for the Stripe auto-connect webhook button.
 *
 * Action: gather_grove_stripe_connect_webhook
 * Capability: manage_options
 *
 * Asks Payments\StripeWebhookConnector to make sure Stripe has an endpoint
 * for the plugin's webhook URL with the required event list (an existing
 * one is reused and brought up to date, never duplicated), which saves the
 * signing secret to the gather_grove_payments option automatically.
 *
 * @package GatherGrove\Booking\Admin\Ajax
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Ajax;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Payments\StripeWebhookConnector;

final class StripeSettingsAjax {

	// Must stay in lockstep with the `case` arms of
	// WebhookController::process_webhook_event() (WebhookEventsLockstepTest). An event the handler
	// dispatches but this list omits is silently never delivered — the
	// endpoint is created exactly as asked, so nothing anywhere looks
	// broken. That is how the two async_payment events below went missing
	// on every install that ever clicked Connect Webhooks.
	public const REQUIRED_EVENTS = [
		'payment_intent.succeeded',
		'payment_intent.payment_failed',
		'charge.refunded',
		'checkout.session.completed',
		// Delayed-notification methods (ACH, SEPA, Bacs, some redirects)
		// return checkout.session.completed with payment_status='unpaid';
		// settlement lands later on these two. Without them a bank-debit
		// booking would wait forever for a confirmation that never comes.
		'checkout.session.async_payment_succeeded',
		'checkout.session.async_payment_failed',
		'invoice.payment_succeeded',
		'invoice.payment_failed',
		// Tuition billing (1.236.0): `payment.invoiced` on the bus.
		'invoice.finalized',
		// Each draft membership invoice gets its own current payment terms
		// as its footer (rule 228, 1.256.0).
		'invoice.created',
		// Promo holds: an invoiced membership's first invoice voided or
		// written off hands back the promo code held on it.
		'invoice.voided',
		'invoice.marked_uncollectible',
		'customer.subscription.deleted',
		'customer.subscription.updated',
		// Chargebacks (access & money spec §3.5, rule 214, 1.250.0):
		// staff hear the moment a dispute opens, the ledger follows the
		// money, a lost dispute ends access.
		'charge.dispute.created',
		'charge.dispute.updated',
		'charge.dispute.closed',
		'charge.dispute.funds_withdrawn',
		'charge.dispute.funds_reinstated',
	];

	/**
	 * The event list this site's endpoint was last brought up to (set on a
	 * successful Connect Webhook Automatically). The reconnect notice reads it.
	 */
	public const SYNCED_EVENTS_OPTION = 'gather_grove_stripe_webhook_events';

	/**
	 * Registers the AJAX hook for webhook auto-connect.
	 */
	public function register_ajax_hooks(): void {
		add_action( 'wp_ajax_gather_grove_stripe_connect_webhook', [ $this, 'ajax_connect_webhook' ] );
	}

	/**
	 * AJAX callback: creates a Stripe webhook endpoint for this site and
	 * saves the signing secret automatically.
	 */
	public function ajax_connect_webhook(): void {
		if ( ! check_ajax_referer( 'gather_grove_stripe_connect_webhook', 'nonce', false ) ) {
			wp_send_json_error( [ 'message' => __( 'Security check failed.', 'gather-grove-booking' ) ], 403 );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ], 403 );
		}

		// The work lives in StripeWebhookConnector (1.255.0) so the site-move
		// repair does exactly what this button does; this handler only turns
		// its result into the JSON the settings screen has always received.
		$connector = new StripeWebhookConnector( (string) SettingsManager::get( 'payments.stripe_secret_key', '' ) );
		$result    = $connector->connect( StripeWebhookConnector::webhook_url() );

		if ( ! $result['ok'] ) {
			$data = [ 'message' => $result['message'] ];
			if ( StripeWebhookConnector::REQUIRES_HTTPS === $result['code'] ) {
				$data['code'] = 'requires_https';
			}
			wp_send_json_error( $data, $result['http_status'] );
		}

		if ( StripeWebhookConnector::SYNCED === $result['code'] ) {
			wp_send_json_success( [
				'already_exists' => true,
				'synced_events'  => $result['synced_events'],
				'message'        => $result['message'],
			] );
		}

		if ( StripeWebhookConnector::CURRENT === $result['code'] ) {
			wp_send_json_success( [
				'already_exists' => true,
				'message'        => $result['message'],
			] );
		}

		wp_send_json_success( [
			'message' => $result['message'],
		] );
	}
}
