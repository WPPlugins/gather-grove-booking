<?php
/**
 * Server-side verification for a client-supplied Stripe PaymentIntent id.
 *
 * When a checkout endpoint accepts an already-confirmed PaymentIntent id from
 * the browser (the pre-confirmed / 3DS-resubmit pattern), the server MUST
 * confirm with Stripe that the intent is real, succeeded, paid enough, in the
 * right currency, and tied to the object being booked — otherwise a crafted
 * request could mark a booking paid without any money changing hands.
 *
 * This centralises that check so every surface enforces it identically. The
 * split-card path already retrieves-and-checks inline (BookingsController::
 * charge_split_card); this is the shared, stricter version for the plain
 * booking + appointment pre-confirmed-PI branches.
 *
 * Fails CLOSED: any exception (Stripe unreachable, bad key, unknown id) returns
 * a verification failure, never a pass.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Payments;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Utilities\Logger;

final class PaymentIntentVerifier {

	/**
	 * Test seam (audit D7 Tier-2): overrides the Stripe retrieve so the
	 * verification rules can be exercised without a live Stripe client.
	 * Callable receives the PI id and returns an intent-shaped object (or
	 * throws to simulate retrieve failure). Null = use the real client.
	 *
	 * @var callable|null
	 */
	private static $retriever = null;

	/**
	 * Test seam for confirm_if_needed(): receives the PI id and stands in for
	 * Stripe's confirm call. Null = use the real client.
	 *
	 * @var callable|null
	 */
	private static $confirmer = null;

	/**
	 * Installs (or clears, with null) the retrieve override. Test-only —
	 * production code never calls this.
	 */
	public static function set_retriever_for_testing( ?callable $retriever ): void {
		self::$retriever = $retriever;
	}

	/**
	 * Installs (or clears, with null) the confirm override. Test-only.
	 */
	public static function set_confirmer_for_testing( ?callable $confirmer ): void {
		self::$confirmer = $confirmer;
	}

	/**
	 * Retrieves a PaymentIntent through the same seam verify() uses, so the
	 * cleanup sweep (audit B8) can ask Stripe what became of a pending
	 * booking's intent — and a test can answer for Stripe.
	 *
	 * @return object|null The intent, or null when it could not be retrieved.
	 */
	public static function retrieve( string $pi_id ): ?object {
		$pi_id = trim( $pi_id );
		if ( '' === $pi_id ) {
			return null;
		}
		try {
			if ( null !== self::$retriever ) {
				return ( self::$retriever )( $pi_id );
			}
			$secret = (string) SettingsManager::get( 'payments.stripe_secret_key' );
			if ( '' === $secret ) {
				return null;
			}
			return ( new \Stripe\StripeClient( $secret ) )->paymentIntents->retrieve( $pi_id );
		} catch ( \Throwable $e ) {
			Logger::warning( 'PaymentIntent retrieve failed', [
				'payment_intent_id' => $pi_id,
				'error'             => $e->getMessage(),
			] );
			return null;
		}
	}

	/**
	 * An intent's metadata as a plain array.
	 *
	 * A retrieved intent is a \Stripe\PaymentIntent whose `metadata` is a
	 * StripeObject. Casting that with (array) gives only its protected
	 * internals (no metadata keys), which made every metadata check fail and
	 * refused each 3DS resubmit (audit 2026-11 H1). Always read it here.
	 *
	 * @param object $intent PaymentIntent (Stripe object, or a test double).
	 * @return array<string,mixed>
	 */
	public static function metadata( object $intent ): array {
		$metadata = $intent->metadata ?? [];
		if ( $metadata instanceof \Stripe\StripeObject ) {
			return $metadata->toArray();
		}
		return (array) $metadata;
	}

	/**
	 * Confirms a manual-confirmation intent left in `requires_confirmation`
	 * after the buyer's 3DS step.
	 *
	 * Every rail that creates its intent with confirmation_method=manual +
	 * confirm=true gets `requires_action` back for a 3DS card. The browser's
	 * handleCardAction() / handleNextAction() runs the bank check and leaves
	 * the intent in `requires_confirmation`: no money has moved until the
	 * server confirms it again. Call this on the 3DS resubmit, before
	 * verify(). Only an intent whose metadata matches $metadata is confirmed
	 * (the id is client-supplied), and any failure is left for verify() to
	 * report — this never throws.
	 *
	 * @param string               $pi_id    PaymentIntent id from the request.
	 * @param array<string,string> $metadata Expected intent metadata.
	 */
	public static function confirm_if_needed( string $pi_id, array $metadata ): void {
		$intent = self::retrieve( $pi_id );
		if ( null === $intent || 'requires_confirmation' !== (string) ( $intent->status ?? '' ) ) {
			return;
		}
		$meta = self::metadata( $intent );
		foreach ( $metadata as $key => $value ) {
			if ( (string) ( $meta[ $key ] ?? '' ) !== (string) $value ) {
				return;
			}
		}
		try {
			if ( null !== self::$confirmer ) {
				( self::$confirmer )( $pi_id );
				return;
			}
			$secret = (string) SettingsManager::get( 'payments.stripe_secret_key' );
			if ( '' !== $secret ) {
				( new \Stripe\StripeClient( $secret ) )->paymentIntents->confirm( $pi_id, [ 'return_url' => home_url() ] );
			}
		} catch ( \Throwable $e ) {
			Logger::warning( 'PaymentIntent confirm after 3DS failed', [
				'payment_intent_id' => $pi_id,
				'error'             => $e->getMessage(),
			] );
		}
	}

	/**
	 * Verify a client-supplied PaymentIntent id against the expected charge.
	 *
	 * @param string               $pi_id             The PaymentIntent id from the request.
	 * @param float                $expected_amount   Amount the booking should have collected (major units, e.g. dollars).
	 * @param string               $currency          Expected ISO currency (any case).
	 * @param array<string,string> $required_metadata Metadata key => expected value pairs that must ALL match on the
	 *                                                 intent (e.g. [ 'session_id' => '42' ]). Prevents replaying a PI
	 *                                                 that belongs to a different session/service.
	 *
	 * @return array{ok:bool, error:string, amount_received:float}
	 */
	public static function verify( string $pi_id, float $expected_amount, string $currency, array $required_metadata = [] ): array {
		$fail = static function ( string $error ): array {
			return [ 'ok' => false, 'error' => $error, 'amount_received' => 0.0 ];
		};

		$pi_id = trim( $pi_id );
		if ( '' === $pi_id ) {
			return $fail( 'empty_payment_intent' );
		}

		try {
			if ( null !== self::$retriever ) {
				// Test seam — canned intent (or a thrown exception).
				$intent = ( self::$retriever )( $pi_id );
			} else {
				$secret = (string) SettingsManager::get( 'payments.stripe_secret_key' );
				if ( '' === $secret ) {
					return $fail( 'stripe_not_configured' );
				}
				$stripe = new \Stripe\StripeClient( $secret );
				$intent = $stripe->paymentIntents->retrieve( $pi_id );
			}
		} catch ( \Throwable $e ) {
			Logger::warning( 'PaymentIntent verification could not retrieve the intent', [
				'payment_intent_id' => $pi_id,
				'error'             => $e->getMessage(),
			] );
			return $fail( 'retrieve_failed' );
		}

		if ( 'succeeded' !== (string) ( $intent->status ?? '' ) ) {
			Logger::warning( 'PaymentIntent verification rejected: not succeeded', [
				'payment_intent_id' => $pi_id,
				'status'            => (string) ( $intent->status ?? '' ),
			] );
			return $fail( 'not_succeeded' );
		}

		// amount_received is what Stripe actually captured, in the smallest
		// currency unit. Require it to cover the expected charge (>= tolerates
		// deposits / rounding in the studio's favour; < is a hard fail).
		$expected_minor = (int) round( $expected_amount * 100 );
		$received_minor = (int) ( $intent->amount_received ?? 0 );
		if ( $received_minor < $expected_minor ) {
			Logger::warning( 'PaymentIntent verification rejected: underpaid', [
				'payment_intent_id' => $pi_id,
				'expected_minor'    => $expected_minor,
				'received_minor'    => $received_minor,
			] );
			return $fail( 'amount_mismatch' );
		}

		if ( strtolower( $currency ) !== strtolower( (string) ( $intent->currency ?? '' ) ) ) {
			Logger::warning( 'PaymentIntent verification rejected: currency mismatch', [
				'payment_intent_id' => $pi_id,
				'expected'          => strtolower( $currency ),
				'actual'            => strtolower( (string) ( $intent->currency ?? '' ) ),
			] );
			return $fail( 'currency_mismatch' );
		}

		$meta = self::metadata( $intent );
		foreach ( $required_metadata as $key => $expected_value ) {
			if ( (string) ( $meta[ $key ] ?? '' ) !== (string) $expected_value ) {
				Logger::warning( 'PaymentIntent verification rejected: metadata mismatch', [
					'payment_intent_id' => $pi_id,
					'key'               => $key,
					'expected'          => (string) $expected_value,
					'actual'            => (string) ( $meta[ $key ] ?? '' ),
				] );
				return $fail( 'metadata_mismatch' );
			}
		}

		return [ 'ok' => true, 'error' => '', 'amount_received' => round( $received_minor / 100, 2 ) ];
	}

	/**
	 * Whether this PaymentIntent id is already recorded as the settling charge
	 * on some OTHER booking row — or on any pack or enrollment row — i.e. a
	 * replay of a genuine, already-consumed PI.
	 *
	 * @param string $pi_id              PaymentIntent id.
	 * @param int    $exclude_booking_id Booking row to ignore (the one being settled now).
	 */
	public static function already_consumed( string $pi_id, int $exclude_booking_id = 0 ): bool {
		global $wpdb;

		$pi_id = trim( $pi_id );
		if ( '' === $pi_id ) {
			return false;
		}

		$table = \GatherGrove\Booking\Models\DbTables::bookings();

		$in_bookings = (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM %i
				 WHERE stripe_payment_intent_id = %s
				   AND id != %d
				 LIMIT 1",
				$table,
				$pi_id,
				$exclude_booking_id
			)
		);
		if ( $in_bookings ) {
			return true;
		}

		// Credit + card packs and enrollments (BalanceCheckout) settle on
		// their own rows: a pack stores the intent as transaction_id, an
		// enrollment as stripe_payment_intent_id. A replayed intent must not
		// fund a second one.
		$in_packs = (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM %i WHERE transaction_id = %s LIMIT 1",
				\GatherGrove\Booking\Models\DbTables::client_packages(),
				$pi_id
			)
		);
		if ( $in_packs ) {
			return true;
		}

		// A pack's open balance (rule 238) or a season registration fee
		// (rule 239) paid online settles on its own ledger row, keyed on the
		// intent.
		$in_balances = (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM %i WHERE stripe_id = %s AND type IN ( 'balance_payment', 'registration_fee' ) LIMIT 1",
				\GatherGrove\Booking\Models\DbTables::transactions(),
				$pi_id
			)
		);
		if ( $in_balances ) {
			return true;
		}

		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM %i WHERE stripe_payment_intent_id = %s LIMIT 1",
				\GatherGrove\Booking\Models\DbTables::enrollments(),
				$pi_id
			)
		);
	}
}
