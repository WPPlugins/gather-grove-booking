<?php
/**
 * AJAX handler for the Stripe auto-connect webhook button.
 *
 * Action: gather_grove_stripe_connect_webhook
 * Capability: manage_options
 *
 * Calls Stripe\WebhookEndpoint::create() with the plugin's webhook URL
 * and required event list. If an endpoint already exists for this URL,
 * returns it rather than creating a duplicate. Saves the signing secret
 * to the gather_grove_payments option automatically.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Ajax;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Utilities\Logger;

final class StripeSettingsAjax {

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

		$secret_key = SettingsManager::get( 'payments.stripe_secret_key', '' );

		if ( empty( $secret_key ) ) {
			wp_send_json_error( [ 'message' => __( 'Stripe secret key is not configured.', 'gather-grove-booking' ) ], 400 );
		}

		\Stripe\Stripe::setApiKey( $secret_key );

		$webhook_url = rest_url( 'gather-grove/booking/v1/webhooks/stripe' );

		// Detect live mode vs test mode from the key prefix.
		$is_live_mode = str_starts_with( (string) $secret_key, 'sk_live_' );

		// Live mode requires HTTPS. Catch this before hitting Stripe's API
		// so we can return a clear, actionable message instead of a raw
		// Stripe validation error.
		if ( $is_live_mode && ! str_starts_with( $webhook_url, 'https://' ) ) {
			Logger::warning( 'StripeSettingsAjax: live mode webhook URL is not HTTPS', [
				'webhook_url' => $webhook_url,
			] );

			wp_send_json_error( [
				'message' => sprintf(
					/* translators: %s: the webhook URL */
					__(
						'Your site is not yet serving over HTTPS, but your Stripe keys are in live mode. Stripe requires a publicly accessible HTTPS URL for live mode webhooks. Your current webhook URL is: %s — switch to HTTPS or use test mode keys to auto-connect.',
						'gather-grove-booking'
					),
					$webhook_url
				),
				'code' => 'requires_https',
			], 400 );
		}

		// Test mode allows HTTP but the URL still must be publicly reachable
		// (i.e. not a .local or localhost address). Warn but don't block —
		// test mode webhooks to local URLs will simply never receive events,
		// which is expected in local development.
		if ( ! $is_live_mode ) {
			$is_local = (
				str_contains( $webhook_url, '.local' )
				|| str_contains( $webhook_url, 'localhost' )
				|| str_contains( $webhook_url, '127.0.0.1' )
			);

			if ( $is_local ) {
				Logger::info( 'StripeSettingsAjax: test mode webhook URL is local — events will not be delivered', [
					'webhook_url' => $webhook_url,
				] );
				// Proceed with creation — Stripe allows HTTP for test mode.
				// The signing secret will be saved even though events won't
				// arrive (developer can use Stripe CLI to forward locally).
			}
		}

		$required_events = [
			'payment_intent.succeeded',
			'payment_intent.payment_failed',
			'charge.refunded',
			'checkout.session.completed',
			'invoice.payment_succeeded',
			'invoice.payment_failed',
			'customer.subscription.deleted',
			'customer.subscription.updated',
		];

		try {
			// Check for an existing endpoint with the same URL.
			$endpoints      = \Stripe\WebhookEndpoint::all( [ 'limit' => 100 ] );
			$already_exists = false;

			foreach ( $endpoints->data as $ep ) {
				if ( $ep->url === $webhook_url && 'enabled' === $ep->status ) {
					$already_exists = true;
					break;
				}
			}

			if ( $already_exists ) {
				Logger::info( 'Stripe webhook auto-connect: endpoint already exists', [
					'url' => $webhook_url,
				] );

				wp_send_json_success( [
					'already_exists' => true,
					'message'        => __( 'A webhook endpoint for this URL already exists in Stripe. To auto-save the signing secret, delete the existing endpoint in your Stripe Dashboard and click this button again.', 'gather-grove-booking' ),
				] );
			}

			// Create new endpoint.
			$endpoint = \Stripe\WebhookEndpoint::create( [
				'url'            => $webhook_url,
				'enabled_events' => $required_events,
				'description'    => 'Gather Grove — auto-configured',
			] );

			// Save the signing secret.
			$options                          = get_option( 'gather_grove_payments', [] );
			$options['stripe_webhook_secret'] = $endpoint->secret;
			update_option( 'gather_grove_payments', $options );

			// Invalidate PaymentManager cache.
			\GatherGrove\Booking\Payments\PaymentManager::init();

			Logger::info( 'Stripe webhook auto-connect: endpoint created successfully', [
				'url'         => $webhook_url,
				'endpoint_id' => $endpoint->id,
			] );

			wp_send_json_success( [
				'message' => __( 'Webhook configured successfully. Signing secret saved automatically.', 'gather-grove-booking' ),
			] );

		} catch ( \Stripe\Exception\ApiErrorException $e ) {
			Logger::error( 'Stripe webhook auto-connect failed', [
				'error' => $e->getMessage(),
			] );

			wp_send_json_error( [ 'message' => $e->getMessage() ], 500 );
		}
	}
}
