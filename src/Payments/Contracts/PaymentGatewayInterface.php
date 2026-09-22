<?php
/**
 * Contract that every payment gateway adapter must implement.
 *
 * All gateways registered with PaymentManager must implement this interface.
 * Phase 1 covers drop-in payments and class pack purchases; no subscriptions.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Payments\Contracts;

defined( 'ABSPATH' ) || exit;

interface PaymentGatewayInterface {

	/**
	 * Returns the gateway's machine-readable identifier, e.g. 'stripe'.
	 */
	public function get_id(): string;

	/**
	 * Returns the gateway's human-readable name, e.g. 'Stripe'.
	 */
	public function get_name(): string;

	/**
	 * Returns true if the gateway is fully configured and ready to accept payments.
	 */
	public function is_available(): bool;

	/**
	 * Creates a payment intent with the gateway.
	 *
	 * @param float                $amount    Decimal amount in the given currency (e.g. 25.00).
	 * @param string               $currency  ISO 4217 code, e.g. 'USD'.
	 * @param array<string, mixed> $metadata  Arbitrary metadata stored on the intent (session_id, booking_id, etc.).
	 *
	 * @return array{
	 *   success: bool,
	 *   client_secret: string,
	 *   payment_intent_id: string,
	 *   error: string,
	 * }
	 */
	public function create_payment_intent( float $amount, string $currency, array $metadata = [] ): array;

	/**
	 * Verifies payment status with the gateway.
	 *
	 * @param string $payment_intent_id  Gateway payment intent ID.
	 *
	 * @return array{
	 *   success: bool,
	 *   status: string,
	 *   error: string,
	 * }
	 */
	public function confirm_payment( string $payment_intent_id ): array;

	/**
	 * Issues a full or partial refund.
	 *
	 * @param string $transaction_id  The original payment intent or charge ID.
	 * @param float  $amount          Amount to refund. Pass 0.00 for a full refund.
	 *
	 * @return array{
	 *   success: bool,
	 *   refund_id: string,
	 *   error: string,
	 * }
	 */
	public function refund_payment( string $transaction_id, float $amount = 0.00 ): array;

	/**
	 * Verifies and processes an incoming webhook event from the gateway.
	 *
	 * @param string $payload    Raw request body (php://input).
	 * @param string $signature  Gateway-supplied signature header for verification.
	 *
	 * @return array{
	 *   success: bool,
	 *   event_type: string,
	 *   data: array<string, mixed>,
	 *   error: string,
	 * }
	 */
	public function handle_webhook( string $payload, string $signature ): array;
}
