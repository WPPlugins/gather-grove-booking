<?php
/**
 * Makes sure Stripe has a webhook endpoint for this site, and can turn off
 * one at an address the site no longer uses (1.255.0).
 *
 * Extracted from `StripeSettingsAjax::ajax_connect_webhook()` so the
 * "Connect Webhook Automatically" button and the site-move repair
 * (`StripeWebhookSiteMove`, on core's `gather_grove/site/url_changed`) do
 * exactly the same thing. It returns a result instead of sending JSON; the
 * AJAX handler turns that result into the same responses and messages as
 * before.
 *
 * 🔑 It only ever touches endpoints whose URL is exactly the one it was
 * given. A Stripe account is often shared — Forms' endpoint, other sites of
 * the same studio — and those are never read as "ours".
 *
 * @package GatherGrove\Booking\Payments
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Payments;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Ajax\StripeSettingsAjax;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Utilities\Logger;

final class StripeWebhookConnector {

	/** Booking's webhook route under rest_url(). */
	public const ROUTE = 'gather-grove/booking/v1/webhooks/stripe';

	/** No secret key saved. */
	public const NO_KEY = 'no_key';

	/** Live keys and a non-HTTPS URL: Stripe would refuse it. */
	public const REQUIRES_HTTPS = 'requires_https';

	/** A new endpoint was created and its signing secret saved. */
	public const CREATED = 'created';

	/** An enabled endpoint existed; missing events were added to it. */
	public const SYNCED = 'synced';

	/** An enabled endpoint existed and already had every event. */
	public const CURRENT = 'current';

	/** Stripe answered with an error. */
	public const STRIPE_ERROR = 'stripe_error';

	private string $secret_key;

	public function __construct( string $secret_key ) {
		$this->secret_key = $secret_key;
	}

	/**
	 * This site's webhook URL, as Stripe must be told it.
	 */
	public static function webhook_url(): string {
		return rest_url( self::ROUTE );
	}

	/**
	 * Whether the saved key is a live-mode key.
	 */
	public function is_live(): bool {
		return str_starts_with( $this->secret_key, 'sk_live_' );
	}

	/**
	 * Ensures an enabled endpoint exists for `$webhook_url` with every event
	 * in StripeSettingsAjax::REQUIRED_EVENTS. When it has to create one, it
	 * saves the new signing secret to the payments settings.
	 *
	 * Never throws for a Stripe error: the result says what happened.
	 *
	 * @return array{ok: bool, code: string, message: string, http_status: int, endpoint_id: string, synced_events: string[], webhook_url: string}
	 */
	public function connect( string $webhook_url ): array {
		$result = [
			'ok'            => false,
			'code'          => '',
			'message'       => '',
			'http_status'   => 200,
			'endpoint_id'   => '',
			'synced_events' => [],
			'webhook_url'   => $webhook_url,
		];

		if ( '' === $this->secret_key ) {
			return array_merge( $result, [
				'code'        => self::NO_KEY,
				'message'     => __( 'Stripe secret key is not configured.', 'gather-grove-booking' ),
				'http_status' => 400,
			] );
		}

		// Live mode requires HTTPS. Catch this before hitting Stripe's API
		// so we can return a clear, actionable message instead of a raw
		// Stripe validation error.
		if ( $this->is_live() && ! str_starts_with( $webhook_url, 'https://' ) ) {
			Logger::warning( 'StripeWebhookConnector: live mode webhook URL is not HTTPS', [
				'webhook_url' => $webhook_url,
			] );

			return array_merge( $result, [
				'code'        => self::REQUIRES_HTTPS,
				'message'     => self::requires_https_message( $webhook_url ),
				'http_status' => 400,
			] );
		}

		// Test mode allows HTTP but the URL still must be publicly reachable
		// (i.e. not a .local or localhost address). Warn but don't block —
		// test mode webhooks to local URLs will simply never receive events,
		// which is expected in local development (Stripe CLI can forward).
		if ( ! $this->is_live() && (
			str_contains( $webhook_url, '.local' )
			|| str_contains( $webhook_url, 'localhost' )
			|| str_contains( $webhook_url, '127.0.0.1' )
		) ) {
			Logger::info( 'StripeWebhookConnector: test mode webhook URL is local — events will not be delivered', [
				'webhook_url' => $webhook_url,
			] );
		}

		$required_events = StripeSettingsAjax::REQUIRED_EVENTS;

		try {
			// A client per call, never the process-global key (audit B25).
			$stripe   = new \Stripe\StripeClient( $this->secret_key );
			$existing = null;

			foreach ( $stripe->webhookEndpoints->all( [ 'limit' => 100 ] )->data as $ep ) {
				if ( $ep->url === $webhook_url && 'enabled' === $ep->status ) {
					$existing = $ep;
					break;
				}
			}

			if ( null !== $existing ) {
				// Bring an endpoint created by an OLDER version up to the
				// current event list. Updating enabled_events does NOT rotate
				// the secret, so the existing configuration keeps working.
				$missing = array_values( array_diff( $required_events, (array) $existing->enabled_events ) );

				if ( $missing ) {
					$stripe->webhookEndpoints->update(
						$existing->id,
						[ 'enabled_events' => $required_events ]
					);
					update_option( StripeSettingsAjax::SYNCED_EVENTS_OPTION, $required_events, false );

					Logger::info( 'Stripe webhook auto-connect: synced events on existing endpoint', [
						'url'         => $webhook_url,
						'endpoint_id' => $existing->id,
						'added'       => $missing,
					] );

					return array_merge( $result, [
						'ok'            => true,
						'code'          => self::SYNCED,
						'endpoint_id'   => (string) $existing->id,
						'synced_events' => $missing,
						'message'       => sprintf(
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

				update_option( StripeSettingsAjax::SYNCED_EVENTS_OPTION, $required_events, false );

				Logger::info( 'Stripe webhook auto-connect: endpoint already exists and is current', [
					'url' => $webhook_url,
				] );

				return array_merge( $result, [
					'ok'          => true,
					'code'        => self::CURRENT,
					'endpoint_id' => (string) $existing->id,
					'message'     => __( 'A webhook endpoint for this URL already exists in Stripe and is subscribed to every event Gather Grove needs. If payments are not being recorded, delete it in your Stripe Dashboard and click this button again to re-save the signing secret.', 'gather-grove-booking' ),
				] );
			}

			$endpoint = $stripe->webhookEndpoints->create( [
				'url'            => $webhook_url,
				'enabled_events' => $required_events,
				'description'    => 'Gather Grove — auto-configured',
			] );

			update_option( StripeSettingsAjax::SYNCED_EVENTS_OPTION, $required_events, false );

			// Save the signing secret (gather_grove_payments['stripe_webhook_secret'],
			// through SettingsManager so a read later in this request sees it).
			SettingsManager::set( 'payments.stripe_webhook_secret', (string) $endpoint->secret );

			// Invalidate PaymentManager cache.
			PaymentManager::init();

			Logger::info( 'Stripe webhook auto-connect: endpoint created successfully', [
				'url'         => $webhook_url,
				'endpoint_id' => $endpoint->id,
			] );

			return array_merge( $result, [
				'ok'          => true,
				'code'        => self::CREATED,
				'endpoint_id' => (string) $endpoint->id,
				'message'     => __( 'Webhook configured successfully. Signing secret saved automatically.', 'gather-grove-booking' ),
			] );
		} catch ( \Stripe\Exception\ApiErrorException $e ) {
			Logger::error( 'Stripe webhook auto-connect failed', [
				'error' => $e->getMessage(),
			] );

			return array_merge( $result, [
				'code'        => self::STRIPE_ERROR,
				'message'     => $e->getMessage(),
				'http_status' => 500,
			] );
		}
	}

	/**
	 * Turns off (never deletes) every enabled endpoint whose URL is exactly
	 * `$url`, except `$keep_id`. Endpoints at any other URL are not touched.
	 *
	 * Throws the Stripe exception on failure; the caller decides what that
	 * means.
	 *
	 * @return string[] The ids it turned off.
	 *
	 * @throws \Stripe\Exception\ApiErrorException When Stripe refuses a call.
	 */
	public function disable_at( string $url, string $keep_id = '' ): array {
		if ( '' === $this->secret_key || '' === $url ) {
			return [];
		}

		$stripe   = new \Stripe\StripeClient( $this->secret_key );
		$disabled = [];

		foreach ( $stripe->webhookEndpoints->all( [ 'limit' => 100 ] )->data as $ep ) {
			if ( 'enabled' !== $ep->status || (string) $ep->id === $keep_id || ! self::same_url( (string) $ep->url, $url ) ) {
				continue;
			}

			$stripe->webhookEndpoints->update( $ep->id, [ 'disabled' => true ] );
			$disabled[] = (string) $ep->id;
		}

		if ( $disabled ) {
			Logger::info( 'Stripe webhook: turned off endpoints at an old address', [
				'url'          => $url,
				'endpoint_ids' => $disabled,
			] );
		}

		return $disabled;
	}

	/**
	 * Same URL, ignoring the case of the scheme and host only (the path and
	 * query are compared exactly).
	 */
	public static function same_url( string $a, string $b ): bool {
		return self::fold_host( $a ) === self::fold_host( $b );
	}

	private static function fold_host( string $url ): string {
		if ( 1 === preg_match( '#^([a-z][a-z0-9+.-]*://[^/?\#]*)(.*)$#is', $url, $m ) ) {
			return strtolower( $m[1] ) . $m[2];
		}
		return $url;
	}

	/**
	 * The message for live keys on a non-HTTPS address.
	 */
	public static function requires_https_message( string $webhook_url ): string {
		return sprintf(
			/* translators: %s: the webhook URL */
			__(
				'Your site is not yet serving over HTTPS, but your Stripe keys are in live mode. Stripe requires a publicly accessible HTTPS URL for live mode webhooks. Your current webhook URL is: %s — switch to HTTPS or use test mode keys to auto-connect.',
				'gather-grove-booking'
			),
			$webhook_url
		);
	}
}
