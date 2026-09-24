<?php
/**
 * Studio credit + card checkout — the shared split-payment rail.
 *
 * Every checkout that can spend studio credit (rule 126) settles the same
 * way: work out how much credit covers, charge the card for the rest, then
 * debit the credit. This class holds the three pieces every rail needs, so
 * the booking form, class packs and course enrollments cannot drift apart
 * (docs/gift-cards-everywhere-spec.md §3.3):
 *
 *   - portions()   the split math, including Stripe's $0.50 floor (rule 23).
 *   - charge_card() a manual-confirmation PaymentIntent for the card portion,
 *                  captured BEFORE anything is fulfilled; the 3DS resubmit
 *                  verifies the already-confirmed intent instead.
 *   - refund_card() the rule 85 unwind when fulfilment fails after the charge.
 *
 * The card portion is always charged first and fulfilled synchronously, so
 * the webhook treats these intents as deliberate no-ops (see the
 * `split_*` object types in WebhookController).
 *
 * @package GatherGrove\Booking\Payments
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Payments;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Services\BalanceService;
use GatherGrove\Booking\Services\TransactionService;
use GatherGrove\Booking\Utilities\Logger;

final class BalanceCheckout {

	/**
	 * PaymentIntent object types this rail creates. The webhook skips them:
	 * the synchronous request already fulfilled, and the intent carries only
	 * the card portion's amount.
	 */
	public const OBJECT_TYPES = [ 'split_booking', 'split_package', 'split_enrollment' ];

	/**
	 * Test seam: replaces the Stripe PaymentIntent create call. Receives the
	 * create params, returns an intent-shaped object (id, status, amount,
	 * client_secret) or throws. Null = the real Stripe client.
	 *
	 * @var callable|null
	 */
	private static $intent_creator = null;

	/**
	 * Installs (or clears, with null) the create override. Test-only.
	 */
	public static function set_intent_creator_for_testing( ?callable $creator ): void {
		self::$intent_creator = $creator;
	}

	/**
	 * Splits an amount between available studio credit and a card charge.
	 *
	 * @param float $amount            The full price to settle (after promo / group / PWYW).
	 * @param float $available_balance The debit target's current studio credit.
	 *
	 * @return array{mode:string,balance:float,card:float} mode is:
	 *   - 'balance' — credit covers the whole price (card = 0).
	 *   - 'card'    — no usable credit (balance = 0; caller decides what to do).
	 *   - 'split'   — credit covers part, the card covers the rest. A sub-50¢
	 *                 remainder rounds up to 50¢ on the card, pulling a few
	 *                 cents less from credit (the total is unchanged).
	 */
	public static function portions( float $amount, float $available_balance ): array {
		$amount = round( $amount, 2 );

		if ( $amount <= 0 ) {
			return [ 'mode' => 'card', 'balance' => 0.00, 'card' => 0.00 ];
		}
		if ( $available_balance >= $amount ) {
			return [ 'mode' => 'balance', 'balance' => $amount, 'card' => 0.00 ];
		}
		if ( $available_balance <= 0 ) {
			return [ 'mode' => 'card', 'balance' => 0.00, 'card' => $amount ];
		}

		$balance = round( min( $available_balance, $amount ), 2 );
		$card    = round( $amount - $balance, 2 );
		if ( $card > 0 && $card < 0.50 ) {
			$shift   = round( 0.50 - $card, 2 );
			$card    = 0.50;
			$balance = round( $balance - $shift, 2 );
		}

		// Degenerate sub-dollar prices: if flooring the card at 50¢ leaves no
		// credit to apply, it isn't a split — it's a plain card charge.
		if ( $balance <= 0 ) {
			return [ 'mode' => 'card', 'balance' => 0.00, 'card' => $amount ];
		}

		return [ 'mode' => 'split', 'balance' => $balance, 'card' => $card ];
	}

	/**
	 * Plans how a purchase is paid. Card-only unless the buyer opted in and
	 * actually holds credit. The balance read is display-grade (no lock) —
	 * the debit that follows is the authoritative, locked check.
	 *
	 * @return array{mode:string,balance:float,card:float}
	 */
	public static function plan( int $client_id, float $amount, bool $use_balance ): array {
		$amount = round( max( 0.0, $amount ), 2 );
		if ( ! $use_balance || $client_id <= 0 || $amount <= 0 ) {
			return [ 'mode' => 'card', 'balance' => 0.00, 'card' => $amount ];
		}
		return self::portions( $amount, BalanceService::get_balance( $client_id ) );
	}

	/**
	 * Charges the card portion of a split checkout, synchronously.
	 *
	 * @param float  $card_amount       The card portion.
	 * @param string $currency          ISO currency.
	 * @param string $payment_method_id Tokenised card (first submit).
	 * @param string $existing_pi_id    Already-confirmed intent (3DS resubmit).
	 * @param string $object_type       One of self::OBJECT_TYPES.
	 * @param array  $metadata          Extra intent metadata; string values. The
	 *                                  resubmit is verified against these too, so
	 *                                  an intent minted for another object fails.
	 *
	 * @return array{result:string,payment_intent_id?:string,client_secret?:string,card_amount?:float,wp_error?:\WP_Error}
	 *         result is 'succeeded' | 'requires_action' | 'error'.
	 */
	public static function charge_card(
		float $card_amount,
		string $currency,
		string $payment_method_id,
		string $existing_pi_id,
		string $object_type,
		array $metadata = []
	): array {
		$metadata = array_map( 'strval', array_merge( $metadata, [ 'gg_object_type' => $object_type ] ) );

		try {
			// 3DS resubmit: verify the already-confirmed intent rather than
			// re-charge. The id is client-supplied, so it goes through the
			// shared verifier (audit B9): succeeded, for at least the card
			// portion, in the site's currency, tagged for THIS object — and
			// never one already settling another purchase.
			if ( '' !== $existing_pi_id ) {
				// A manual-confirmation intent comes back from the browser's
				// handleNextAction() as `requires_confirmation`: the bank check
				// passed, and the final confirm is the server's job. Only an
				// intent this rail minted for THIS object is confirmed here.
				self::confirm_if_needed( $existing_pi_id, $metadata );

				$verdict = PaymentIntentVerifier::verify( $existing_pi_id, $card_amount, $currency, $metadata );
				if ( ! $verdict['ok'] ) {
					return [
						'result'   => 'error',
						'wp_error' => new \WP_Error(
							'gg_split_card_unconfirmed',
							__( 'Card payment was not completed. Please try again.', 'gather-grove-booking' ),
							[ 'status' => 402, 'reason' => $verdict['error'] ]
						),
					];
				}
				if ( PaymentIntentVerifier::already_consumed( $existing_pi_id ) ) {
					return [
						'result'   => 'error',
						'wp_error' => new \WP_Error(
							'gg_split_card_replayed',
							__( 'That card payment has already been used for another purchase.', 'gather-grove-booking' ),
							[ 'status' => 402 ]
						),
					];
				}
				return [
					'result'            => 'succeeded',
					'payment_intent_id' => $existing_pi_id,
					'card_amount'       => (float) $verdict['amount_received'],
				];
			}

			if ( '' === $payment_method_id || 'free' === $payment_method_id ) {
				return [
					'result'   => 'error',
					'wp_error' => new \WP_Error(
						'gg_split_card_required',
						__( 'Card details are required to cover the rest of the total.', 'gather-grove-booking' ),
						[ 'status' => 400 ]
					),
				];
			}

			$params = [
				'amount'              => (int) round( $card_amount * 100 ),
				'currency'            => strtolower( $currency ),
				'payment_method'      => $payment_method_id,
				'confirmation_method' => 'manual',
				'confirm'             => true,
				'return_url'          => home_url(),
				'metadata'            => array_merge( $metadata, [ 'plugin' => 'gather-grove-booking' ] ),
			];

			if ( null !== self::$intent_creator ) {
				$intent = ( self::$intent_creator )( $params );
			} else {
				$stripe = new \Stripe\StripeClient( (string) SettingsManager::get( 'payments.stripe_secret_key' ) );
				$intent = $stripe->paymentIntents->create( $params );
			}

			if ( 'requires_action' === $intent->status ) {
				return [
					'result'            => 'requires_action',
					'client_secret'     => (string) $intent->client_secret,
					'payment_intent_id' => (string) $intent->id,
				];
			}
			if ( 'succeeded' === $intent->status ) {
				return [
					'result'            => 'succeeded',
					'payment_intent_id' => (string) $intent->id,
					'card_amount'       => round( (float) $intent->amount / 100, 2 ),
				];
			}

			return [
				'result'   => 'error',
				'wp_error' => new \WP_Error(
					'gg_split_card_failed',
					__( 'Card payment could not be completed.', 'gather-grove-booking' ),
					[ 'status' => 402 ]
				),
			];
		} catch ( \Stripe\Exception\CardException $e ) {
			return [
				'result'   => 'error',
				'wp_error' => new \WP_Error( 'gg_card_error', $e->getMessage(), [ 'status' => 402 ] ),
			];
		} catch ( \Throwable $e ) {
			Logger::error( 'Split-payment card charge failed', [
				'object_type' => $object_type,
				'metadata'    => $metadata,
				'error'       => $e->getMessage(),
			] );
			return [
				'result'   => 'error',
				'wp_error' => new \WP_Error(
					'gg_server_error',
					__( 'Something went wrong processing your card. Please try again.', 'gather-grove-booking' ),
					[ 'status' => 500 ]
				),
			];
		}
	}

	/**
	 * Confirms a manual-confirmation intent left in `requires_confirmation`
	 * after the buyer's 3DS step. Metadata must match (the id is
	 * client-supplied). Any failure is left for verify() to report.
	 *
	 * @param array<string,string> $metadata Expected intent metadata.
	 */
	private static function confirm_if_needed( string $pi_id, array $metadata ): void {
		$intent = PaymentIntentVerifier::retrieve( $pi_id );
		if ( null === $intent || 'requires_confirmation' !== (string) ( $intent->status ?? '' ) ) {
			return;
		}
		$meta = (array) ( $intent->metadata ?? [] );
		foreach ( $metadata as $key => $value ) {
			if ( (string) ( $meta[ $key ] ?? '' ) !== (string) $value ) {
				return;
			}
		}
		try {
			$secret = (string) SettingsManager::get( 'payments.stripe_secret_key' );
			if ( '' !== $secret ) {
				( new \Stripe\StripeClient( $secret ) )->paymentIntents->confirm( $pi_id, [ 'return_url' => home_url() ] );
			}
		} catch ( \Throwable $e ) {
			Logger::warning( 'Split-payment confirm after 3DS failed', [
				'payment_intent_id' => $pi_id,
				'error'             => $e->getMessage(),
			] );
		}
	}

	/**
	 * Refunds a captured card portion when fulfilment fails after the charge
	 * (rule 85). Logs a 'refund' audit row; a refund-API failure is logged at
	 * ERROR level for manual follow-up — never swallowed.
	 *
	 * @return bool True when the refund went through.
	 */
	public static function refund_card( string $pi_id, float $card_amount, int $client_id, string $reason ): bool {
		$gateway = PaymentManager::get_active();
		if ( null === $gateway ) {
			Logger::error( 'SPLIT-CARD AUTO-REFUND FAILED — no active payment gateway; manual refund required.', [
				'payment_intent_id' => $pi_id,
				'amount'            => $card_amount,
			] );
			return false;
		}
		$refund = $gateway->refund_payment( $pi_id, 0.00 );

		if ( $refund['success'] ) {
			TransactionService::log(
				'refund',
				$client_id,
				-$card_amount,
				[
					'stripe_id'      => $refund['refund_id'],
					'payment_method' => 'stripe',
					'description'    => sprintf(
						/* translators: %s: why the purchase failed */
						__( 'Auto-refund (credit + card purchase failed): %s', 'gather-grove-booking' ),
						$reason
					),
				]
			);
			Logger::info( 'Split-payment card auto-refunded after fulfilment failure', [
				'payment_intent_id' => $pi_id,
				'amount'            => $card_amount,
			] );
			return true;
		}

		Logger::error( 'Split-payment AUTO-REFUND FAILED — manual intervention required.', [
			'payment_intent_id' => $pi_id,
			'amount'            => $card_amount,
			'refund_error'      => $refund['error'],
		] );
		return false;
	}

	/**
	 * Settles a credit-funded purchase end to end: charge the card portion (if
	 * any), debit the credit, run the fulfilment callback; unwind on failure.
	 *
	 * The one orchestration every non-booking rail shares (packs, enrollments).
	 * Bookings keep their own path because their debit runs INSIDE the booking
	 * transaction (BookingService step 7b).
	 *
	 * @param array    $plan              From plan(); mode 'balance' or 'split'.
	 * @param int      $client_id         Whose credit is debited (the payer).
	 * @param string   $currency          ISO currency.
	 * @param string   $payment_method_id Card token (split, first submit).
	 * @param string   $existing_pi_id    Confirmed intent (split, 3DS resubmit).
	 * @param string   $object_type       split_package | split_enrollment.
	 * @param array    $metadata          Intent metadata (object ids).
	 * @param string   $reason            Ledger text for the credit debit.
	 * @param callable $fulfil            fn( string $payment_ref, float $card_amount ): mixed —
	 *                                    $payment_ref is the PI id, or 'balance' when
	 *                                    no card was charged. Throw to fail; the
	 *                                    return value is passed back as 'fulfilled'.
	 *
	 * @return array{status:string,fulfilled?:mixed,payment_ref?:string,card_amount?:float,balance_amount?:float,client_secret?:string,payment_intent_id?:string,wp_error?:\WP_Error}
	 *         status is 'fulfilled' | 'requires_action' | 'error'.
	 */
	public static function settle(
		array $plan,
		int $client_id,
		string $currency,
		string $payment_method_id,
		string $existing_pi_id,
		string $object_type,
		array $metadata,
		string $reason,
		callable $fulfil
	): array {
		$card_amount    = 0.00;
		$balance_amount = (float) $plan['balance'];
		$payment_ref    = 'balance';

		if ( 'split' === $plan['mode'] ) {
			$charge = self::charge_card( (float) $plan['card'], $currency, $payment_method_id, $existing_pi_id, $object_type, $metadata );
			if ( 'requires_action' === $charge['result'] ) {
				return [
					'status'            => 'requires_action',
					'client_secret'     => $charge['client_secret'],
					'payment_intent_id' => $charge['payment_intent_id'],
				];
			}
			if ( 'succeeded' !== $charge['result'] ) {
				return [ 'status' => 'error', 'wp_error' => $charge['wp_error'] ];
			}
			$payment_ref = (string) $charge['payment_intent_id'];
			$card_amount = (float) $charge['card_amount'];
			// The captured amount is authoritative: credit covers the rest.
			$balance_amount = round( ( (float) $plan['balance'] + (float) $plan['card'] ) - $card_amount, 2 );
		}

		$debit = $balance_amount > 0
			? BalanceService::debit( $client_id, $balance_amount, $reason, array_merge( $metadata, [ 'object_type' => $object_type ] ) )
			: [ 'status' => 'ok' ];

		if ( 'ok' !== ( $debit['status'] ?? '' ) ) {
			// Credit was spent elsewhere between page load and now.
			if ( 'balance' !== $payment_ref ) {
				self::refund_card( $payment_ref, $card_amount, $client_id, 'studio credit no longer available' );
			}
			return [
				'status'   => 'error',
				'wp_error' => new \WP_Error(
					'gg_balance_insufficient',
					'balance' !== $payment_ref
						? __( 'Your studio credit changed while you were checking out, so nothing was charged. Please try again.', 'gather-grove-booking' )
						: __( 'Your studio credit changed while you were checking out. Please try again.', 'gather-grove-booking' ),
					[ 'status' => 409 ]
				),
			];
		}

		try {
			$fulfilled = $fulfil( $payment_ref, $card_amount );
		} catch ( \Throwable $e ) {
			if ( $balance_amount > 0 ) {
				BalanceService::credit(
					$client_id,
					$balance_amount,
					__( 'Credit returned (purchase could not be completed)', 'gather-grove-booking' ),
					array_merge( $metadata, [ 'object_type' => $object_type ] )
				);
			}
			$refunded = 'balance' === $payment_ref
				|| self::refund_card( $payment_ref, $card_amount, $client_id, $e->getMessage() );
			Logger::error( 'Credit-funded purchase failed after payment; unwound', [
				'object_type' => $object_type,
				'client_id'   => $client_id,
				'error'       => $e->getMessage(),
				'refunded'    => $refunded,
			] );
			return [
				'status'   => 'error',
				'wp_error' => new \WP_Error(
					$refunded ? 'gg_fulfillment_failed' : 'gg_fulfillment_refund_failed',
					$refunded
						? __( 'We could not complete your purchase, so nothing was charged and your credit was returned.', 'gather-grove-booking' )
						: __( 'We could not complete your purchase and the automatic refund failed. The studio has been alerted and will refund you.', 'gather-grove-booking' ),
					[ 'status' => $refunded ? 409 : 500 ]
				),
			];
		}

		return [
			'status'         => 'fulfilled',
			'fulfilled'      => $fulfilled,
			'payment_ref'    => $payment_ref,
			'card_amount'    => $card_amount,
			'balance_amount' => $balance_amount,
		];
	}
}
