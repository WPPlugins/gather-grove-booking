<?php
/**
 * Cards a member has on file — read, save, replace, remove.
 *
 * Exists because until now the ONLY place a card could ever be captured was
 * inside `PackageService::purchase_membership()`. There was no SetupIntent
 * flow, no Stripe billing portal, no "payment methods" screen — so a member
 * who started on invoiced billing (1.76.0) could never move to automatic
 * payments, and a member whose card expired had no way to replace it short of
 * emailing the studio. Both are ordinary things people need to do, and
 * neither should require a human on the other end.
 *
 * Stripe's mechanism is a SetupIntent: the server creates one against the
 * customer, the browser confirms it with the card details (so the card never
 * touches our server), and Stripe attaches the resulting PaymentMethod to the
 * customer. This class owns both halves plus the default-selection and
 * removal, so no surface has to know the Stripe shapes.
 *
 * ── The removal guard, which is the part worth being careful about ──
 *
 * Removing the last card from a customer whose subscription is set to charge
 * automatically does not fail loudly. Stripe accepts it, and then every
 * future invoice quietly fails and the member drifts into dunning for a
 * reason nobody can see. So removal is refused while an automatic
 * subscription depends on it, with an explanation of what to do instead.
 * This is the same posture as `change_billing_options()` refusing to switch
 * to automatic collection when there is no card: never let someone build a
 * state that only reveals itself as broken a month later.
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\Logger;

defined( 'ABSPATH' ) || exit;

final class PaymentMethods {

	/** Stripe's own payment-method type strings; the only two we save. */
	public const TYPE_CARD = 'card';
	public const TYPE_BANK = 'us_bank_account';

	/**
	 * The Stripe customer id for a client, or '' when they have none.
	 *
	 * Deliberately read-only — it never provisions a customer, because every
	 * caller here is answering "what does this person already have?" and
	 * creating a Stripe customer as a side effect of reading would leave
	 * empty customers behind for anyone who merely opened their dashboard.
	 */
	public static function customer_id_for_client( int $client_id ): string {
		global $wpdb;

		if ( $client_id <= 0 ) {
			return '';
		}

		// The card belongs to whoever pays. On a household that is the parent,
		// not the dependent the membership is attached to, so resolve to the
		// payer exactly as the subscription does.
		$billing_user_id = PackageService::resolve_billing_user_id( $client_id );

		if ( $billing_user_id <= 0 ) {
			return '';
		}

		return (string) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT stripe_customer_id FROM %i WHERE user_id = %d AND stripe_customer_id <> %s LIMIT 1',
				DbTables::clients(),
				$billing_user_id,
				''
			)
		);
	}

	/**
	 * Every payment method on file, newest first, with the default flagged.
	 *
	 * ⚠️ **Both cards AND US bank accounts.** Filtering this to `type: card`
	 * was correct only while card was the sole method we accepted. The moment
	 * ACH is enabled, Stripe attaches the bank account to the customer after
	 * the first debit — so a card-only query reports "no method on file" for a
	 * household that has one and is actively being charged on it, and
	 * {@see self::has_any()} answers false for a payer who demonstrably can
	 * pay. Stripe has no "all types" list call, so each type is a separate
	 * request and the two are merged by `created`.
	 *
	 * @return array<int, array{id: string, type: string, brand: string, last4: string, exp_month: int, exp_year: int, is_default: bool, is_expired: bool}>
	 */
	public static function for_client( int $client_id ): array {
		$customer_id = self::customer_id_for_client( $client_id );

		if ( '' === $customer_id ) {
			return [];
		}

		try {
			$stripe = self::stripe();

			$customer = $stripe->customers->retrieve( $customer_id, [] );
			$default  = (string) ( $customer->invoice_settings->default_payment_method ?? '' );

			$methods = $stripe->paymentMethods->all( [
				'customer' => $customer_id,
				'type'     => 'card',
				'limit'    => 20,
			] );

			$banks = $stripe->paymentMethods->all( [
				'customer' => $customer_id,
				'type'     => 'us_bank_account',
				'limit'    => 20,
			] );
		} catch ( \Exception $e ) {
			Logger::error( 'PaymentMethods: could not list cards', [
				'client_id' => $client_id,
				'error'     => $e->getMessage(),
			] );
			return [];
		}

		$now  = (int) gmdate( 'Ym' );
		$out  = [];

		foreach ( $methods->data as $pm ) {
			$exp_month = (int) ( $pm->card->exp_month ?? 0 );
			$exp_year  = (int) ( $pm->card->exp_year ?? 0 );

			$out[] = [
				'id'         => (string) $pm->id,
				'type'       => 'card',
				'brand'      => ucfirst( (string) ( $pm->card->brand ?? 'card' ) ),
				'last4'      => (string) ( $pm->card->last4 ?? '' ),
				'exp_month'  => $exp_month,
				'exp_year'   => $exp_year,
				'is_default' => (string) $pm->id === $default,
				// Surfaced so a member can see the problem before a payment
				// fails, rather than after.
				'is_expired' => $exp_year > 0 && (int) sprintf( '%04d%02d', $exp_year, $exp_month ) < $now,
				'_created'   => (int) ( $pm->created ?? 0 ),
			];
		}

		foreach ( $banks->data as $pm ) {
			// A bank account has no expiry — the card-shaped fields are zeroed
			// rather than omitted so every consumer can read the same keys.
			$out[] = [
				'id'         => (string) $pm->id,
				'type'       => 'us_bank_account',
				'brand'      => (string) ( $pm->us_bank_account->bank_name ?? __( 'Bank account', 'gather-grove-booking' ) ),
				'last4'      => (string) ( $pm->us_bank_account->last4 ?? '' ),
				'exp_month'  => 0,
				'exp_year'   => 0,
				'is_default' => (string) $pm->id === $default,
				'is_expired' => false,
				'_created'   => (int) ( $pm->created ?? 0 ),
			];
		}

		// Newest first across BOTH types — each Stripe call is sorted only
		// within its own type, so concatenating them alone would interleave
		// wrongly and show an old card above a bank account added today.
		usort(
			$out,
			static function ( array $a, array $b ): int {
				return $b['_created'] <=> $a['_created'];
			}
		);

		foreach ( $out as $i => $row ) {
			unset( $out[ $i ]['_created'] );
		}

		return array_values( $out );
	}

	/** Whether this client has any payment method we could charge. */
	public static function has_any( int $client_id ): bool {
		return [] !== self::for_client( $client_id );
	}

	/**
	 * Opens a SetupIntent so the browser can save a card.
	 *
	 * Provisions the Stripe customer if there isn't one — unlike the read
	 * path, this call means the member has actively chosen to add a card, so
	 * creating the customer is exactly what they asked for.
	 *
	 * `usage: 'off_session'` is required: the whole point is charging a
	 * recurring invoice later when nobody is at the keyboard.
	 *
	 * @return array{status: string, client_secret: string, message: string}
	 */
	public static function create_setup_intent( int $client_id, string $type = self::TYPE_CARD ): array {
		$type = self::TYPE_BANK === $type ? self::TYPE_BANK : self::TYPE_CARD;

		if ( self::TYPE_BANK === $type && ! self::bank_payments_enabled() ) {
			return [
				'status'        => 'error',
				'client_secret' => '',
				'message'       => sprintf( /* translators: %s: the studio with its determiner (e.g. "this studio"), or its name alone when the studio is a name (e.g. "Alana") */ __( 'Bank payments are not switched on for %s.', 'gather-grove-booking' ), \GatherGrove\Booking\Utilities\LabelHelper::studio_ref( 'this' ) ),
			];
		}

		$billing_user_id = PackageService::resolve_billing_user_id( $client_id );

		if ( $billing_user_id <= 0 ) {
			return [
				'status'        => 'error',
				'client_secret' => '',
				'message'       => __( 'We could not work out who pays for this account.', 'gather-grove-booking' ),
			];
		}

		try {
			$customer_id = PackageService::get_or_create_stripe_customer( $billing_user_id );

			$args = [
				'customer'             => $customer_id,
				'usage'                => 'off_session',
				'payment_method_types' => [ $type ],
				'metadata'             => [
					'gg_client_id' => $client_id,
					'gg_user_id'   => $billing_user_id,
				],
			];

			if ( self::TYPE_BANK === $type ) {
				// 'automatic' lets Stripe use the instant bank-login path when
				// the member's bank supports it and fall back to micro-deposits
				// when it does not. Forcing either one would turn a slow path
				// into a dead end for some banks.
				$args['payment_method_options'] = [
					'us_bank_account' => [ 'verification_method' => 'automatic' ],
				];
			}

			$intent = self::stripe()->setupIntents->create( $args );
		} catch ( \Exception $e ) {
			Logger::error( 'PaymentMethods: SetupIntent creation failed', [
				'client_id' => $client_id,
				'type'      => $type,
				'error'     => $e->getMessage(),
			] );

			return [
				'status'        => 'error',
				'client_secret' => '',
				'message'       => self::TYPE_BANK === $type
					? __( 'We could not start adding a bank account. Please try again.', 'gather-grove-booking' )
					: __( 'We could not start adding a card. Please try again.', 'gather-grove-booking' ),
			];
		}

		// Stripe's bank-account collector asks the browser for the account
		// holder's name and email up front. We already know both, and making
		// someone retype what the studio has on file is a way to lose them
		// halfway through.
		$billing = [];

		if ( self::TYPE_BANK === $type ) {
			$user = get_userdata( $billing_user_id );

			if ( $user ) {
				$billing = [
					'name'  => (string) ( $user->display_name ?: $user->user_login ),
					'email' => (string) $user->user_email,
				];
			}
		}

		return [
			'status'          => 'ok',
			'client_secret'   => (string) $intent->client_secret,
			'type'            => $type,
			'billing_details' => $billing,
			'message'         => '',
		];
	}

	/**
	 * Whether this studio has told us its Stripe account can take ACH.
	 *
	 * Deliberately a setting rather than a probe. `payment_method_types` on a
	 * SetupIntent bypasses the dashboard's payment-method configuration
	 * entirely, so the only thing Stripe would tell us is whether the ACH
	 * capability is live — one API call, on a screen that renders on every
	 * dashboard visit, to answer a question that changes about once.
	 */
	public static function bank_payments_enabled(): bool {
		return '1' === (string) SettingsManager::get( 'payments.bank_payments_enabled', '0' );
	}

	/**
	 * Bank accounts added but not yet usable, awaiting micro-deposit checks.
	 *
	 * A member who typed their account numbers by hand has a SetupIntent
	 * sitting in `requires_action` for one to two business days while two
	 * small deposits land. The PaymentMethod exists but cannot be charged,
	 * so it does NOT appear in `for_client()` — which means without this the
	 * portal would show nothing at all and the member would reasonably
	 * conclude their bank account had not saved.
	 *
	 * @return array<int, array{id: string, last4: string, bank: string}>
	 */
	public static function pending_bank_setups( int $client_id ): array {
		if ( ! self::bank_payments_enabled() ) {
			return [];
		}

		$customer_id = self::customer_id_for_client( $client_id );

		if ( '' === $customer_id ) {
			return [];
		}

		try {
			// Expand the payment method: unexpanded it is a bare id string, so
			// the bank name and last four below would silently read as ''.
			$intents = self::stripe()->setupIntents->all( [
				'customer' => $customer_id,
				'limit'    => 20,
				'expand'   => [ 'data.payment_method' ],
			] );
		} catch ( \Exception $e ) {
			// A portal that cannot reach Stripe should still render the rest
			// of the member's account rather than fail whole.
			Logger::error( 'PaymentMethods: could not list pending bank setups', [
				'client_id' => $client_id,
				'error'     => $e->getMessage(),
			] );

			return [];
		}

		$out = [];

		foreach ( $intents->data as $intent ) {
			if ( 'requires_action' !== (string) ( $intent->status ?? '' ) ) {
				continue;
			}

			if ( 'verify_with_microdeposits' !== (string) ( $intent->next_action->type ?? '' ) ) {
				continue;
			}

			$out[] = [
				'id'    => (string) ( $intent->id ?? '' ),
				'last4' => (string) ( $intent->payment_method->us_bank_account->last4 ?? '' ),
				'bank'  => (string) ( $intent->payment_method->us_bank_account->bank_name ?? '' ),
			];
		}

		return $out;
	}

	/**
	 * Makes a card the one future invoices are charged to.
	 *
	 * Sets it on the CUSTOMER's invoice_settings rather than on one
	 * subscription, so a household with two children on two subscriptions
	 * does not have to nominate a card twice.
	 *
	 * @return array{status: string, message: string}
	 */
	public static function set_default( int $client_id, string $payment_method_id ): array {
		$customer_id = self::customer_id_for_client( $client_id );

		if ( '' === $customer_id || '' === $payment_method_id ) {
			return [
				'status'  => 'error',
				'message' => __( 'That payment method could not be found.', 'gather-grove-booking' ),
			];
		}

		$is_bank = false;
		$moved   = 0;

		try {
			$stripe = self::stripe();

			// Confirm the method really belongs to this customer before making
			// it their default — a payment-method id from the request must
			// never be able to point at someone else's card.
			$pm = $stripe->paymentMethods->retrieve( $payment_method_id, [] );

			if ( (string) ( $pm->customer ?? '' ) !== $customer_id ) {
				return [
					'status'  => 'error',
					'message' => __( 'That payment method could not be found.', 'gather-grove-booking' ),
				];
			}

			$is_bank = self::TYPE_BANK === (string) ( $pm->type ?? '' );

			$stripe->customers->update( $customer_id, [
				'invoice_settings' => [ 'default_payment_method' => $payment_method_id ],
			] );

			$moved = self::repoint_subscriptions( $customer_id, $payment_method_id );
		} catch ( \Exception $e ) {
			Logger::error( 'PaymentMethods: could not set default payment method', [
				'client_id' => $client_id,
				'error'     => $e->getMessage(),
			] );

			return [
				'status'  => 'error',
				'message' => __( 'We could not save that. Please try again.', 'gather-grove-booking' ),
			];
		}

		return [
			'status'  => 'ok',
			'moved'   => $moved,
			'message' => $is_bank
				? __( 'Saved. Future payments will come from this account.', 'gather-grove-booking' )
				: __( 'Saved. Future payments will use this card.', 'gather-grove-booking' ),
		];
	}

	/**
	 * Points existing subscriptions at a newly chosen payment method.
	 *
	 * 🚨 Without this, choosing a new default does not actually change what
	 * gets charged. `purchase_membership()` creates subscriptions with
	 * `payment_settings.save_default_payment_method = 'on_subscription'`
	 * (PackageService), so Stripe writes the method used for the first
	 * invoice onto the SUBSCRIPTION — and a subscription's own
	 * `default_payment_method` takes precedence over the customer's
	 * `invoice_settings`. Updating only the customer therefore leaves every
	 * existing membership charging the old method while the portal shows the
	 * new one as "Default": the member is told the switch worked, and it did
	 * not. That is the whole reason a member cannot self-serve a move from
	 * card to bank transfer today.
	 *
	 * Repoints explicitly rather than clearing the subscription-level pin.
	 * Clearing would work today by falling through to the customer default,
	 * but it leaves the two records disagreeing about what is being charged,
	 * and the next reader has to know this precedence rule to see that they
	 * agree.
	 *
	 * Only touches subscriptions that charge automatically — an invoiced
	 * membership has no payment method by design (1.76.0) and giving it one
	 * would quietly convert it to autopay.
	 *
	 * @return int How many subscriptions were repointed.
	 */
	private static function repoint_subscriptions( string $customer_id, string $payment_method_id ): int {
		$stripe = self::stripe();
		$moved  = 0;

		$subscriptions = $stripe->subscriptions->all( [
			'customer' => $customer_id,
			'status'   => 'all',
			'limit'    => 50,
		] );

		foreach ( $subscriptions->data as $subscription ) {
			$status = (string) ( $subscription->status ?? '' );

			// Cancelled and fully-lapsed subscriptions will never bill again;
			// rewriting them would be noise in the Stripe audit trail.
			if ( ! in_array( $status, [ 'active', 'trialing', 'past_due', 'incomplete', 'unpaid' ], true ) ) {
				continue;
			}

			if ( 'send_invoice' === (string) ( $subscription->collection_method ?? '' ) ) {
				continue;
			}

			if ( (string) ( $subscription->default_payment_method ?? '' ) === $payment_method_id ) {
				continue;
			}

			$stripe->subscriptions->update( (string) $subscription->id, [
				'default_payment_method' => $payment_method_id,
				// No items change here, so nothing would prorate today. Pinned
				// anyway so a later edit that DOES touch items cannot silently
				// inherit Stripe's default and invoice a member for switching
				// how they pay the same amount.
				'proration_behavior'     => 'none',
			] );

			++$moved;
		}

		return $moved;
	}

	/**
	 * Removes a card, unless doing so would break an automatic subscription.
	 *
	 * See the class docblock: Stripe will happily detach the last card from a
	 * customer being charged automatically, and the damage only shows up when
	 * the next invoice fails. Refusing with an explanation is the honest
	 * behaviour.
	 *
	 * @return array{status: string, message: string}
	 */
	public static function detach( int $client_id, string $payment_method_id ): array {
		global $wpdb;

		$customer_id = self::customer_id_for_client( $client_id );

		if ( '' === $customer_id || '' === $payment_method_id ) {
			return [
				'status'  => 'error',
				'message' => __( 'That payment method could not be found.', 'gather-grove-booking' ),
			];
		}

		$remaining = 0;
		$is_bank   = false;

		try {
			$stripe = self::stripe();

			$pm = $stripe->paymentMethods->retrieve( $payment_method_id, [] );
			if ( (string) ( $pm->customer ?? '' ) !== $customer_id ) {
				return [
					'status'  => 'error',
					'message' => __( 'That payment method could not be found.', 'gather-grove-booking' ),
				];
			}

			$is_bank = 'us_bank_account' === (string) ( $pm->type ?? '' );

			// Count BOTH types, as for_client() does. Counting cards alone
			// gets this wrong in both directions once ACH is on: a household
			// autopaying by bank transfer may hold no card at all (so every
			// removal looked like the last one), while a household holding two
			// cards could detach the bank account the subscription actually
			// charges — the exact silent-failure this guard exists to prevent.
			$cards = $stripe->paymentMethods->all( [
				'customer' => $customer_id,
				'type'     => 'card',
				'limit'    => 20,
			] );

			$banks = $stripe->paymentMethods->all( [
				'customer' => $customer_id,
				'type'     => 'us_bank_account',
				'limit'    => 20,
			] );

			$remaining = max( 0, count( $cards->data ) + count( $banks->data ) - 1 );
		} catch ( \Exception $e ) {
			Logger::error( 'PaymentMethods: could not inspect payment methods before removal', [
				'client_id' => $client_id,
				'error'     => $e->getMessage(),
			] );

			return [
				'status'  => 'error',
				'message' => __( 'We could not remove that payment method. Please try again.', 'gather-grove-booking' ),
			];
		}

		if ( 0 === $remaining ) {
			// Any membership in this household still set to charge
			// automatically would start failing silently.
			$billing_user_id = PackageService::resolve_billing_user_id( $client_id );

			$depends = (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*)
					   FROM %i cp
					   JOIN %i' . " c ON c.id = cp.client_id
					  WHERE cp.status IN ( 'active', 'pending', 'past_due' )
					    AND cp.stripe_subscription_id <> ''
					    AND ( cp.collection_method IS NULL OR cp.collection_method = %s )
					    AND ( c.user_id = %d OR c.household_parent_id IN (
					          SELECT id FROM %i" . ' WHERE user_id = %d ) )',
					DbTables::client_packages(),
					DbTables::clients(),
					BillingOptions::COLLECT_AUTOMATIC,
					$billing_user_id,
					DbTables::clients(),
					$billing_user_id
				)
			);

			if ( $depends > 0 ) {
				return [
					'status'  => 'in_use',
					'message' => __( 'This is the only payment method on file, and a membership is set to charge it automatically. Add another one first, or switch that membership to invoices.', 'gather-grove-booking' ),
				];
			}
		}

		try {
			self::stripe()->paymentMethods->detach( $payment_method_id, [] );
		} catch ( \Exception $e ) {
			Logger::error( 'PaymentMethods: detach failed', [
				'client_id' => $client_id,
				'error'     => $e->getMessage(),
			] );

			return [
				'status'  => 'error',
				'message' => __( 'We could not remove that payment method. Please try again.', 'gather-grove-booking' ),
			];
		}

		return [
			'status'  => 'ok',
			'message' => $is_bank
				? __( 'Bank account removed.', 'gather-grove-booking' )
				: __( 'Card removed.', 'gather-grove-booking' ),
		];
	}

	private static function stripe(): \Stripe\StripeClient {
		return new \Stripe\StripeClient(
			(string) SettingsManager::get( 'payments.stripe_secret_key' )
		);
	}
}
