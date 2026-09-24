<?php
/**
 * Stripe payment gateway adapter.
 *
 * Wraps the official stripe/stripe-php SDK and implements
 * PaymentGatewayInterface for use throughout the plugin.
 *
 * Secret key is read from SettingsManager — never hardcoded.
 * Card data is never stored anywhere in the plugin.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Payments\Gateways;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Payments\Contracts\PaymentGatewayInterface;
use GatherGrove\Booking\Utilities\Logger;

final class StripeGateway implements PaymentGatewayInterface {

	// ---------------------------------------------------------------------------
	// PaymentGatewayInterface — identity
	// ---------------------------------------------------------------------------

	public function get_id(): string {
		return 'stripe';
	}

	public function get_name(): string {
		return 'Stripe';
	}

	// ---------------------------------------------------------------------------
	// Constructor — initialise Stripe SDK if key is present
	// ---------------------------------------------------------------------------

	public function __construct() {
		// Nothing to initialise: every call builds its own StripeClient from
		// the configured key (audit B25). The old process-global
		// \Stripe\Stripe::setApiKey() was skipped when the key was empty, so
		// confirm_payment()/refund() ran against whatever key another plugin
		// had left set.
	}

	/**
	 * A client bound to THIS site's secret key, built per call.
	 */
	private function client(): \Stripe\StripeClient {
		return new \Stripe\StripeClient( (string) SettingsManager::get( 'payments.stripe_secret_key', '' ) );
	}

	// ---------------------------------------------------------------------------
	// PaymentGatewayInterface — availability
	// ---------------------------------------------------------------------------

	/**
	 * Returns true only when both publishable and secret keys are non-empty
	 * and carry the correct key-type prefixes.
	 */
	public function is_available(): bool {
		$pub    = (string) SettingsManager::get( 'payments.stripe_publishable_key', '' );
		$secret = (string) SettingsManager::get( 'payments.stripe_secret_key', '' );

		return (
			'' !== $pub
			&& '' !== $secret
			&& str_starts_with( $pub, 'pk_' )
			&& str_starts_with( $secret, 'sk_' )
		);
	}

	// ---------------------------------------------------------------------------
	// PaymentGatewayInterface — payment intent
	// ---------------------------------------------------------------------------

	/**
	 * Creates a Stripe PaymentIntent.
	 *
	 * Amount is converted from a decimal (e.g. 25.00) to integer cents (2500)
	 * before sending to Stripe.
	 *
	 * @param float                $amount    Decimal amount, e.g. 25.00.
	 * @param string               $currency  ISO 4217 code, e.g. 'USD'.
	 * @param array<string, mixed> $metadata  Arbitrary key/value pairs stored on the intent.
	 *
	 * @return array{success: bool, client_secret: string, payment_intent_id: string, error: string}
	 */
	public function create_payment_intent( float $amount, string $currency, array $metadata = [] ): array {
		$empty = [
			'success'           => false,
			'client_secret'     => '',
			'payment_intent_id' => '',
			'error'             => '',
		];

		if ( ! $this->is_available() ) {
			$empty['error'] = __( 'Stripe is not configured.', 'gather-grove-booking' );
			return $empty;
		}

		try {
			$intent = $this->client()->paymentIntents->create( [
				'amount'                     => (int) round( $amount * 100 ),
				'currency'                   => strtolower( $currency ),
				'metadata'                   => $metadata,
				'automatic_payment_methods'  => [ 'enabled' => true ],
			] );

			return [
				'success'           => true,
				'client_secret'     => $intent->client_secret,
				'payment_intent_id' => $intent->id,
				'error'             => '',
			];

		} catch ( \Stripe\Exception\ApiErrorException $e ) {
			Logger::error( 'StripeGateway: create_payment_intent failed', [
				'stripe_error' => $e->getMessage(),
				'stripe_code'  => $e->getStripeCode(),
			] );

			return array_merge( $empty, [
				'error' => $e->getMessage(),
			] );
		}
	}

	// ---------------------------------------------------------------------------
	// PaymentGatewayInterface — confirm payment
	// ---------------------------------------------------------------------------

	/**
	 * Retrieves a PaymentIntent from Stripe and checks its status.
	 *
	 * Status 'succeeded' maps to success = true.  All other statuses map to
	 * success = false with the raw Stripe status in the returned array.
	 *
	 * @param string $payment_intent_id  Stripe PaymentIntent ID (pi_...).
	 *
	 * @return array{success: bool, status: string, error: string}
	 */
	public function confirm_payment( string $payment_intent_id ): array {
		$empty = [
			'success' => false,
			'status'  => '',
			'error'   => '',
		];

		if ( '' === $payment_intent_id ) {
			return array_merge( $empty, [ 'error' => __( 'Payment intent ID is required.', 'gather-grove-booking' ) ] );
		}

		if ( ! $this->is_available() ) {
			return array_merge( $empty, [ 'error' => __( 'Stripe is not configured.', 'gather-grove-booking' ) ] );
		}

		try {
			$intent = $this->client()->paymentIntents->retrieve( $payment_intent_id );

			$succeeded = 'succeeded' === $intent->status;

			return [
				'success' => $succeeded,
				'status'  => $intent->status,
				'error'   => $succeeded ? '' : __( 'Payment has not been completed.', 'gather-grove-booking' ),
			];

		} catch ( \Stripe\Exception\ApiErrorException $e ) {
			Logger::error( 'StripeGateway: confirm_payment failed', [
				'payment_intent_id' => $payment_intent_id,
				'stripe_error'      => $e->getMessage(),
			] );

			return array_merge( $empty, [
				'error' => $e->getMessage(),
			] );
		}
	}

	/**
	 * Cancels an unsettled PaymentIntent so an abandoned 3DS challenge can
	 * never complete against a seat that has already been released (audit B8).
	 * Only intents that have not captured can be cancelled; 'processing' and
	 * 'succeeded' are refused by Stripe and reported as false here.
	 */
	public function cancel_intent( string $payment_intent_id ): bool {
		if ( '' === $payment_intent_id || ! $this->is_configured() ) {
			return false;
		}
		try {
			$intent = $this->client()->paymentIntents->cancel( $payment_intent_id, [ 'cancellation_reason' => 'abandoned' ] );

			return 'canceled' === (string) ( $intent->status ?? '' );
		} catch ( \Stripe\Exception\ApiErrorException $e ) {
			Logger::warning( 'StripeGateway: cancel_intent failed', [
				'payment_intent_id' => $payment_intent_id,
				'stripe_error'      => $e->getMessage(),
			] );
			return false;
		}
	}

	// ---------------------------------------------------------------------------
	// PaymentGatewayInterface — refunds
	// ---------------------------------------------------------------------------

	/**
	 * Issues a full or partial refund against a PaymentIntent.
	 *
	 * Pass $amount = 0.00 to refund the full original amount.
	 * Pass a positive $amount to issue a partial refund in the same currency.
	 *
	 * @param string $transaction_id  Stripe PaymentIntent ID used as the original charge reference.
	 * @param float  $amount          Decimal amount to refund; 0.00 = full refund.
	 *
	 * @return array{success: bool, refund_id: string, error: string}
	 */
	public function refund_payment( string $transaction_id, float $amount = 0.00 ): array {
		$empty = [
			'success'   => false,
			'refund_id' => '',
			'error'     => '',
		];

		if ( '' === $transaction_id ) {
			return array_merge( $empty, [ 'error' => __( 'Transaction ID is required.', 'gather-grove-booking' ) ] );
		}

		try {
			$params = [ 'payment_intent' => $transaction_id ];

			if ( $amount > 0.00 ) {
				$params['amount'] = (int) round( $amount * 100 );
			}

			$refund = $this->client()->refunds->create( $params );

			return [
				'success'   => true,
				'refund_id' => $refund->id,
				'error'     => '',
			];

		} catch ( \Stripe\Exception\ApiErrorException $e ) {
			Logger::error( 'StripeGateway: refund_payment failed', [
				'transaction_id' => $transaction_id,
				'amount'         => $amount,
				'stripe_error'   => $e->getMessage(),
			] );

			return array_merge( $empty, [
				'error' => $e->getMessage(),
			] );
		}
	}

	/**
	 * Issues a full or partial refund for a PaymentIntent or charge.
	 *
	 * @param string     $stripe_id  PaymentIntent ID (pi_xxx) or charge ID (ch_xxx).
	 * @param float|null $amount     Amount to refund in dollars. Null = full refund.
	 * @param string     $reason     Stripe reason: duplicate | fraudulent | requested_by_customer.
	 *
	 * @return array{success: bool, refund_id: string, amount: float, error: string}
	 */
	public function refund(
		string $stripe_id,
		?float $amount = null,
		string $reason = 'requested_by_customer'
	): array {
		$result = [
			'success'   => false,
			'refund_id' => '',
			'amount'    => 0.0,
			'error'     => '',
		];

		if ( empty( $stripe_id ) ) {
			$result['error'] = __( 'No Stripe transaction ID found.', 'gather-grove-booking' );
			return $result;
		}

		if ( ! $this->is_configured() ) {
			$result['error'] = __( 'Stripe is not configured.', 'gather-grove-booking' );
			return $result;
		}

		try {
			$params = [ 'reason' => $reason ];

			if ( str_starts_with( $stripe_id, 'pi_' ) ) {
				$intent    = $this->client()->paymentIntents->retrieve( $stripe_id );
				$charge_id = $intent->latest_charge ?? '';

				if ( empty( $charge_id ) ) {
					$result['error'] = __( 'No charge found for this payment.', 'gather-grove-booking' );
					return $result;
				}

				$params['charge'] = $charge_id;
			} else {
				$params['charge'] = $stripe_id;
			}

			if ( null !== $amount ) {
				$params['amount'] = (int) round( $amount * 100 );
			}

			$refund = $this->client()->refunds->create( $params );

			$result['success']   = true;
			$result['refund_id'] = $refund->id;
			$result['amount']    = $refund->amount / 100;

			Logger::info( 'Stripe refund issued', [
				'stripe_id' => $stripe_id,
				'refund_id' => $refund->id,
				'amount'    => $result['amount'],
			] );

		} catch ( \Stripe\Exception\ApiErrorException $e ) {
			$result['error'] = $e->getMessage();

			Logger::error( 'StripeGateway: refund failed', [
				'stripe_id' => $stripe_id,
				'error'     => $e->getMessage(),
			] );
		}

		return $result;
	}

	/**
	 * Alias of is_available() for refund-flow readability.
	 */
	private function is_configured(): bool {
		return $this->is_available();
	}

	// ---------------------------------------------------------------------------
	// PaymentGatewayInterface — webhooks
	// ---------------------------------------------------------------------------

	/**
	 * Verifies a Stripe webhook signature and returns the parsed event.
	 *
	 * Returns an error array (success = false) on signature mismatch.
	 * On success returns the event type and data object cast to an array.
	 *
	 * @param string $payload    Raw php://input content.
	 * @param string $signature  Value of the Stripe-Signature HTTP header.
	 *
	 * @return array{success: bool, event_id: string, event_type: string, data: array<string, mixed>, error: string}
	 */
	public function handle_webhook( string $payload, string $signature ): array {
		$empty = [
			'success'    => false,
			'event_id'   => '',
			'event_type' => '',
			'data'       => [],
			'error'      => '',
		];

		$webhook_secret = (string) SettingsManager::get( 'payments.stripe_webhook_secret', '' );

		if ( '' === $webhook_secret ) {
			return array_merge( $empty, [
				'error' => __( 'Stripe webhook secret is not configured.', 'gather-grove-booking' ),
			] );
		}

		try {
			$event = \Stripe\Webhook::constructEvent( $payload, $signature, $webhook_secret );

			return [
				'success'    => true,
				'event_id'   => (string) $event->id,
				'event_type' => $event->type,
				'data'       => (array) $event->data->object->toArray(),
				'error'      => '',
			];

		} catch ( \Stripe\Exception\SignatureVerificationException $e ) {
			Logger::error( 'StripeGateway: webhook signature verification failed', [
				'error' => $e->getMessage(),
			] );

			return array_merge( $empty, [
				'error' => 'Invalid signature',
			] );

		} catch ( \Stripe\Exception\ApiErrorException $e ) {
			Logger::error( 'StripeGateway: webhook constructEvent failed', [
				'error' => $e->getMessage(),
			] );

			return array_merge( $empty, [
				'error' => $e->getMessage(),
			] );
		}
	}
}
