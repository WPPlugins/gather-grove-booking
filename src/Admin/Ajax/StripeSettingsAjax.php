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

		$secret_key = SettingsManager::get( 'payments.stripe_secret_key', '' );

		if ( empty( $secret_key ) ) {
			wp_send_json_error( [ 'message' => __( 'Stripe secret key is not configured.', 'gather-grove-booking' ) ], 400 );
		}

		// A client per call, never the process-global key (audit B25).
		$stripe = new \Stripe\StripeClient( (string) $secret_key );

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

		$required_events = self::REQUIRED_EVENTS;

		try {
			// Check for an existing endpoint with the same URL.
			$endpoints = $stripe->webhookEndpoints->all( [ 'limit' => 100 ] );
			$existing  = null;

			foreach ( $endpoints->data as $ep ) {
				if ( $ep->url === $webhook_url && 'enabled' === $ep->status ) {
					$existing = $ep;
					break;
				}
			}

			if ( null !== $existing ) {
				// Bring an endpoint created by an OLDER version up to the
				// current event list. Without this, a site that connected
				// once keeps whatever list shipped that day forever — and
				// the only advertised remedy (delete it and re-click) throws
				// away a working signing secret to fix a missing event.
				// Updating enabled_events does NOT rotate the secret, so the
				// existing configuration keeps working untouched.
				$missing = array_values( array_diff( $required_events, (array) $existing->enabled_events ) );

				if ( $missing ) {
					$stripe->webhookEndpoints->update(
						$existing->id,
						[ 'enabled_events' => $required_events ]
					);
					update_option( self::SYNCED_EVENTS_OPTION, $required_events, false );

					Logger::info( 'Stripe webhook auto-connect: synced events on existing endpoint', [
						'url'         => $webhook_url,
						'endpoint_id' => $existing->id,
						'added'       => $missing,
					] );

					wp_send_json_success( [
						'already_exists' => true,
						'synced_events'  => $missing,
						'message'        => sprintf(
							/* translators: %d: number of Stripe event types added to the existing endpoint. */
							_n(
								'A webhook endpoint for this URL already existed. Added %d missing event type to it — its signing secret is unchanged and still valid.',
								'A webhook endpoint for this URL already existed. Added %d missing event types to it — its signing secret is unchanged and still valid.',
								count( $missing ),
								'gather-grove-booking'
							),
							count( $missing )
						),
					] );
				}

				update_option( self::SYNCED_EVENTS_OPTION, $required_events, false );

				Logger::info( 'Stripe webhook auto-connect: endpoint already exists and is current', [
					'url' => $webhook_url,
				] );

				wp_send_json_success( [
					'already_exists' => true,
					'message'        => __( 'A webhook endpoint for this URL already exists in Stripe and is subscribed to every event Gather Grove needs. If payments are not being recorded, delete it in your Stripe Dashboard and click this button again to re-save the signing secret.', 'gather-grove-booking' ),
				] );
			}

			// Create new endpoint.
			$endpoint = $stripe->webhookEndpoints->create( [
				'url'            => $webhook_url,
				'enabled_events' => $required_events,
				'description'    => 'Gather Grove — auto-configured',
			] );

			update_option( self::SYNCED_EVENTS_OPTION, $required_events, false );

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
