<?php
/**
 * The one writer of refund ledger rows (access & money spec §3.1, rule 213).
 *
 * A studio refunds money in several places: the Clients screen, the front
 * desk, the Stripe Dashboard (and, from spec step B4, a lost chargeback).
 * Each used to do its own subset of the bookkeeping. Every one of them now
 * moves the money its own way and then hands the refund here, which:
 *
 *   1. writes ONE `refund` ledger row — unless that refund is already on the
 *      books. The Stripe refund id (`re_…`) is the key, and a PaymentIntent
 *      can never have more refunded than it paid, so Booking's own button
 *      and the `charge.refunded` webhook it causes count once, in either
 *      order;
 *   2. (webhook) takes the refund off the row that holds the money — the
 *      whole row flips to `refunded`, a part is carved off it — as the
 *      buttons' own claims already do before money moves;
 *   3. works out FULL vs PART from what is still unrefunded on the purchase
 *      (or, for a membership charge, on that charge);
 *   4. on a full refund of a purchase: gives back the studio credit spent on
 *      it (once), and ends its access through ProductAccess::end_access();
 *      a part refund ends access only when staff ticked "End their access
 *      too" (spec Q1). A membership charge never ends the membership (Q2);
 *   5. emits `payment.refunded` — once per refund.
 *
 * A gift card purchase (spec §3.6, B5, rule 215) is a third kind of thing
 * refunded: its `refund` row settles the card's `gift_card_purchase` row, and
 * the value comes back off the card — or off the credit it became — through
 * GiftCardRefunds::take_back(), once, only when this call wrote the row.
 *
 * Emails are the caller's: the button paths tell the client (rule 187); a
 * Dashboard refund is Stripe's own business and sends nothing, as before.
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Models\GiftCard;
use GatherGrove\Booking\Utilities\Logger;

final class RefundRecorder {

	/** Where a refund was started (spec §3.1). */
	public const SOURCES = [ 'admin', 'desk', 'portal', 'webhook', 'dispute' ];

	/** The ledger types that hold a pack's money (its purchase row, a second card's row, a free / comp grant). */
	private const PAID_TYPES = 'purchase,free,comp';

	/**
	 * Records one refund.
	 *
	 * @param array<string, mixed> $refund {
	 *     @type int       $client_package_id   The purchase (a pack). Or:
	 *     @type int       $transaction_id      A membership charge row (`membership` /
	 *                                          `membership_renewal`). Or:
	 *     @type int       $gift_card_id        A gift card purchase (spec §3.6, rule 215):
	 *                                          the card loses the value once the row is
	 *                                          written (GiftCardRefunds::take_back()).
	 *     @type float     $amount              This refund, in currency units.
	 *     @type string    $stripe_refund_id    `re_…`, a webhook's own key, or '' for
	 *                                          cash / comp / credit.
	 *     @type string    $payment_intent_id   The `pi_…` the money went back to, if any.
	 *     @type string    $method              stripe|cash|check|comp|balance|… (the
	 *                                          method that took the money, rule 198).
	 *     @type string    $source              admin|desk|portal|webhook|dispute.
	 *     @type string    $reason              Free text for the log.
	 *     @type bool|null $end_access          Staff's "End their access too" on a
	 *                                          part refund; null = the policy (Q1).
	 *     @type bool      $full                The caller is refunding the whole
	 *                                          purchase (the full-refund button).
	 *     @type bool      $settle              Take the refund off the paid row here
	 *                                          (the webhook; the buttons claimed it).
	 *     @type int       $paid_transaction_id The ledger row the money came off.
	 *     @type bool      $credit              Give spent credit back on full (default true).
	 *     @type int       $client_id           The ledger row's client (default: the row's).
	 *     @type string    $currency            ISO code.
	 *     @type string    $description         The ledger row's description.
	 *     @type array     $meta                Extra ledger meta.
	 *     @type int       $money_on_ledger     A lost chargeback (spec §3.5, rule 214):
	 *                                          the ledger row that already took this
	 *                                          money off (the dispute's `dispute` row,
	 *                                          written when Stripe withdrew the funds).
	 *                                          No `refund` row is written — the money
	 *                                          is never taken off twice — but the rest
	 *                                          runs: full/part, end of access,
	 *                                          `payment.refunded`. The caller runs it
	 *                                          once per dispute (Disputes' outcome
	 *                                          claim).
	 * }
	 */
	public static function record( array $refund ): RefundResult {
		global $wpdb;

		$amount = round( max( 0.0, (float) ( $refund['amount'] ?? 0 ) ), 2 );
		$key    = sanitize_text_field( (string) ( $refund['stripe_refund_id'] ?? '' ) );
		$pi     = sanitize_text_field( (string) ( $refund['payment_intent_id'] ?? '' ) );
		$source = in_array( (string) ( $refund['source'] ?? '' ), self::SOURCES, true ) ? (string) $refund['source'] : 'admin';
		$method = sanitize_key( (string) ( $refund['method'] ?? '' ) );
		if ( '' === $method ) {
			$method = '' !== $key ? 'stripe' : 'other';
		}

		$charge = null;
		$cp     = null;
		$card   = null;
		if ( (int) ( $refund['gift_card_id'] ?? 0 ) > 0 ) {
			$card = GiftCard::find_by_id( (int) $refund['gift_card_id'] );
			if ( null === $card ) {
				return RefundResult::failed( __( 'No gift card found for this refund.', 'gather-grove-booking' ) );
			}
			if ( '' === $pi && str_starts_with( (string) ( $card->transaction_id ?? '' ), 'pi_' ) ) {
				$pi = (string) $card->transaction_id;
			}
			$cp_id = 0;
		} elseif ( (int) ( $refund['transaction_id'] ?? 0 ) > 0 ) {
			$charge = $wpdb->get_row( $wpdb->prepare(
				"SELECT * FROM %i WHERE id = %d AND type IN ( 'membership', 'membership_renewal' )",
				DbTables::transactions(),
				(int) $refund['transaction_id']
			) );
			if ( ! $charge ) {
				return RefundResult::failed( __( 'No membership charge found for this refund.', 'gather-grove-booking' ) );
			}
			if ( '' === $pi && str_starts_with( (string) ( $charge->stripe_payment_intent_id ?? '' ), 'pi_' ) ) {
				$pi = (string) $charge->stripe_payment_intent_id;
			}
			$cp_id = (int) ( $charge->client_package_id ?? 0 );
		} else {
			$cp_id = (int) ( $refund['client_package_id'] ?? 0 );
		}
		if ( $cp_id > 0 ) {
			$cp = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', DbTables::client_packages(), $cp_id ) );
		}
		if ( null === $charge && ! $cp && null === $card ) {
			return RefundResult::failed( __( 'No purchase found for this refund.', 'gather-grove-booking' ) );
		}

		$paid_id = (int) ( $refund['paid_transaction_id'] ?? ( null !== $charge ? (int) $charge->id : 0 ) );
		if ( null !== $card && $paid_id <= 0 ) {
			$paid_id = (int) ( GiftCardRefunds::purchase_row( (int) $card->id )->id ?? 0 );
		}
		$currency = strtoupper( (string) ( $refund['currency'] ?? '' ) );
		if ( '' === $currency ) {
			$currency = strtoupper( (string) ( $charge->currency ?? ( $cp->currency ?? ( $card->currency ?? '' ) ) ) );
		}
		if ( '' === $currency ) {
			$currency = strtoupper( (string) SettingsManager::get( 'general.currency', 'USD' ) );
		}

		$txn_id   = 0;
		$recorded = false;

		// A lost chargeback: the money already left the books with the
		// dispute's own ledger row (funds_withdrawn). Nothing to write.
		$on_ledger = (int) ( $refund['money_on_ledger'] ?? 0 );
		if ( $on_ledger > 0 ) {
			$txn_id   = $on_ledger;
			$recorded = true;
		}

		// One refund, one row — across connections: the button and the
		// webhook it causes can arrive together.
		$mutex    = 'gg_refund_' . md5( '' !== $pi ? $pi : ( '' !== $key ? $key : ( null !== $card ? 'gc' . (int) $card->id : 'cp' . $cp_id . ':' . $paid_id ) ) );
		$acquired = $on_ledger > 0 ? 0 : (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 5 )', $mutex ) );

		try {
			if ( $on_ledger <= 0 && '' !== $key ) {
				$txn_id = (int) $wpdb->get_var( $wpdb->prepare(
					"SELECT id FROM %i WHERE type = 'refund' AND stripe_id = %s ORDER BY id ASC LIMIT 1",
					DbTables::transactions(),
					$key
				) );
			}
			$duplicate = $on_ledger > 0 || $txn_id > 0 || ( '' !== $pi && $amount > 0 && self::payment_fully_recorded( $pi, $amount ) );

			if ( ! $duplicate ) {
				if ( ! empty( $refund['settle'] ) && $paid_id > 0 ) {
					self::settle_paid_row( $paid_id, $amount );
				}

				$meta = is_array( $refund['meta'] ?? null ) ? $refund['meta'] : [];
				if ( $paid_id > 0 ) {
					$meta['refund_of'] = $paid_id;
				}
				$meta['source'] = $source;
				if ( null !== $card ) {
					$meta['object_type']  = 'gift_card';
					$meta['gift_card_id'] = (int) $card->id;
				}

				$txn_id = TransactionService::log(
					'refund',
					(int) ( $refund['client_id'] ?? ( null !== $card ? (int) ( $card->purchaser_client_id ?? 0 ) : ( null !== $charge ? (int) $charge->client_id : (int) $cp->client_id ) ) ),
					-$amount,
					[
						'client_package_id'        => $cp_id > 0 ? $cp_id : null,
						'package_id'               => null !== $cp ? (int) $cp->package_id : null,
						'stripe_id'                => $key,
						'stripe_payment_intent_id' => $pi,
						'payment_method'           => $method,
						'status'                   => 'completed',
						'currency'                 => $currency,
						'description'              => (string) ( $refund['description'] ?? __( 'Refund', 'gather-grove-booking' ) ),
						'meta'                     => $meta,
					]
				);
				$recorded = $txn_id > 0;
			}
		} finally {
			if ( 1 === $acquired ) {
				$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $mutex ) );
			}
		}

		// Full or part — from what is still unrefunded, whichever side wrote
		// the row (a part that reaches the total is the full refund).
		if ( null !== $card ) {
			$totals = [
				'paid'     => round( (float) $card->initial_value, 2 ),
				'refunded' => GiftCardRefunds::refunded_total( (int) $card->id ),
			];
		} elseif ( null !== $charge ) {
			$is_full = ! empty( $refund['full'] ) || 'completed' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM %i WHERE id = %d', DbTables::transactions(), (int) $charge->id ) );
			$totals  = self::charge_totals( (int) $charge->id );
		} else {
			$is_full = ! empty( $refund['full'] ) || ! self::has_unrefunded_money( $cp_id );
			$totals  = self::purchase_totals( $cp_id );
		}
		// A lost chargeback's money is held by its dispute row, not a refund.
		if ( $on_ledger > 0 && '' !== $pi ) {
			$totals['refunded'] = round( $totals['refunded'] + self::disputed_for_payment( $pi ), 2 );
		}
		// A gift card: refunded in full once what went back (refunds and a
		// chargeback's money) reaches its face value.
		$gift = [];
		if ( null !== $card ) {
			$gone = $on_ledger > 0 ? $totals['refunded'] : round( $totals['refunded'] + ( '' !== $pi ? self::disputed_for_payment( $pi ) : 0.0 ), 2 );
			$is_full = ! empty( $refund['full'] ) || ( $totals['paid'] > 0 && $gone >= $totals['paid'] - 0.004 );
			// Once per recorded refund: a replay, or the webhook echo of
			// Booking's own Void + refund, finds the row and changes nothing.
			if ( $recorded ) {
				$gift = GiftCardRefunds::take_back( (int) $card->id, $amount, $is_full, $source, '' !== $key ? $key : 'gg_txn_' . $txn_id );
			}
		}

		// Money and access are separate decisions (spec §2): a full refund of
		// a purchase ends it; a part only with staff's say-so; a membership
		// charge never ends the membership (Q2).
		$credit = 0.0;
		$ended  = false;
		if ( null === $charge && null !== $cp ) {
			if ( $is_full && false !== ( $refund['credit'] ?? true ) ) {
				$credit = self::give_credit_back( $cp );
			}
			if ( $is_full || true === ( $refund['end_access'] ?? null ) ) {
				$ended = ProductAccess::end_access( $cp, 'dispute' === $source ? 'disputed' : 'refunded', [
					'source'        => $source,
					'is_full'       => $is_full,
					'refund_amount' => round( $amount + $credit, 2 ),
					'currency'      => $currency,
					'charge_id'     => (string) ( $refund['charge_id'] ?? '' ),
				] );
				// Already ended (expired, or cancelled after a part refund):
				// a purchase refunded in full still says so.
				if ( $is_full && ! $ended ) {
					$wpdb->query( $wpdb->prepare(
						"UPDATE %i SET status = 'refunded' WHERE id = %d AND status <> 'refunded'",
						DbTables::client_packages(),
						$cp_id
					) );
				}
			}
		}

		if ( $recorded ) {
			$holder       = null !== $card ? (int) ( $card->purchaser_client_id ?? 0 ) : ( null !== $cp ? $cp : (int) $charge->client_id );
			$is_plan      = null !== $cp && '' !== (string) ( $cp->plan_status ?? '' ) && 'none' !== (string) ( $cp->plan_status ?? 'none' );
			$product_type = null !== $card ? 'gift_card' : ( null !== $charge ? ( $is_plan ? 'payment_plan' : 'membership' ) : 'package' );
			ActivityEmitter::payment_refunded(
				ActivityEmitter::membership_member_id( $holder ),
				null !== $card ? (int) $card->id : ( null !== $cp ? (int) $cp->package_id : (int) ( $charge->package_id ?? 0 ) ),
				array_merge( [
					'product_type'         => $product_type,
					'client_package_id'    => $cp_id,
					'refund_id'            => '' !== $key ? $key : 'gg_txn_' . $txn_id,
					'amount_cents'         => (int) round( $amount * 100 ),
					'refunded_total_cents' => (int) round( $totals['refunded'] * 100 ),
					'is_full'              => $is_full,
					'method'               => $method,
					'source'               => $source,
					'currency'             => $currency,
				], null !== $card ? [ 'gift_card_id' => (int) $card->id ] : [], ActivityEmitter::payer_context( $holder ) ),
				null !== $card ? 'gift_card' : 'product'
			);

			Logger::info( 'Refund recorded', [
				'transaction_id'    => $txn_id,
				'client_package_id' => $cp_id,
				'amount'            => $amount,
				'full'              => $is_full,
				'access_ended'      => $ended,
				'gift_card'         => $gift,
				'source'            => $source,
				'reason'            => (string) ( $refund['reason'] ?? '' ),
			] );
		}

		return new RefundResult( $recorded, $txn_id, $is_full, $ended, $credit, $amount, $totals['refunded'], '', $gift );
	}

	/**
	 * Stores a PaymentIntent on a ledger row and on the parts carved off it,
	 * so the next Dashboard refund of it is matched without asking Stripe.
	 */
	public static function remember_payment_intent( int $txn_id, string $payment_intent_id ): void {
		global $wpdb;

		if ( $txn_id <= 0 || ! str_starts_with( $payment_intent_id, 'pi_' ) ) {
			return;
		}

		TransactionService::set_payment_intent( $txn_id, $payment_intent_id );
		$wpdb->query( $wpdb->prepare(
			"UPDATE %i SET stripe_payment_intent_id = %s
			 WHERE ( stripe_payment_intent_id IS NULL OR stripe_payment_intent_id = '' )
			   AND meta IS NOT NULL
			   AND CAST( JSON_UNQUOTE( JSON_EXTRACT( meta, '$.carved_from' ) ) AS UNSIGNED ) = %d",
			DbTables::transactions(),
			$payment_intent_id,
			$txn_id
		) );
	}

	/**
	 * What has been refunded off one PaymentIntent, from the ledger.
	 */
	public static function refunded_for_payment( string $payment_intent_id ): float {
		global $wpdb;

		return round( abs( (float) $wpdb->get_var( $wpdb->prepare(
			"SELECT COALESCE( SUM( amount ), 0 ) FROM %i WHERE type = 'refund' AND stripe_payment_intent_id = %s",
			DbTables::transactions(),
			$payment_intent_id
		) ) ), 2 );
	}

	/**
	 * True when recording `$amount` more against a PaymentIntent would refund
	 * more than it paid — the refund is already on the books under another
	 * key (the webhook's fallback key for the button's `re_…`, or the other
	 * way round). Money a chargeback took off the payment (its net `dispute`
	 * rows, rule 214) counts as gone too, so nothing is ever taken off twice.
	 */
	private static function payment_fully_recorded( string $payment_intent_id, float $amount ): bool {
		global $wpdb;

		$paid = round( (float) $wpdb->get_var( $wpdb->prepare(
			"SELECT COALESCE( SUM( amount ), 0 ) FROM %i
			 WHERE type NOT IN ( 'refund', 'dispute', 'dispute_fee' )
			   AND status IN ( 'completed', 'refunded' )
			   AND ( stripe_id = %s OR stripe_payment_intent_id = %s )",
			DbTables::transactions(),
			$payment_intent_id,
			$payment_intent_id
		) ), 2 );

		// Nothing on the ledger says what this payment was: no ceiling to test.
		if ( $paid <= 0 ) {
			return false;
		}

		return self::refunded_for_payment( $payment_intent_id ) + self::disputed_for_payment( $payment_intent_id ) + $amount > $paid + 0.004;
	}

	/**
	 * What chargebacks hold off one PaymentIntent right now: withdrawn minus
	 * reinstated (the `dispute` rows, signed; fees aside).
	 */
	public static function disputed_for_payment( string $payment_intent_id ): float {
		global $wpdb;

		return round( max( 0.0, - (float) $wpdb->get_var( $wpdb->prepare(
			"SELECT COALESCE( SUM( amount ), 0 ) FROM %i WHERE type = 'dispute' AND status = 'completed' AND stripe_payment_intent_id = %s",
			DbTables::transactions(),
			$payment_intent_id
		) ) ), 2 );
	}

	/**
	 * Takes a refund off the row that holds the money, as the buttons' claims
	 * do before money moves: all of what is left → the row is `refunded`;
	 * less → that part is carved off (CancellationRefund's two-row carve), the
	 * row stays `completed` with the rest.
	 */
	private static function settle_paid_row( int $txn_id, float $amount ): void {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', DbTables::transactions(), $txn_id ) );
		if ( ! $row || 'completed' !== (string) $row->status ) {
			return;
		}

		if ( $amount >= round( (float) $row->amount, 2 ) - 0.004 ) {
			$wpdb->query( $wpdb->prepare(
				"UPDATE %i SET status = 'refunded' WHERE id = %d AND status = 'completed'",
				DbTables::transactions(),
				$txn_id
			) );
			return;
		}

		if ( $amount > 0 && CancellationRefund::reserve_part( $txn_id, $amount ) ) {
			CancellationRefund::log_carved_part( $row, $amount );
		}
	}

	/**
	 * Whether a pack still holds money that has not gone back: a completed,
	 * non-zero purchase / second-card row.
	 */
	private static function has_unrefunded_money( int $client_package_id ): bool {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM %i
			 WHERE client_package_id = %d
			   AND booking_id IS NULL
			   AND FIND_IN_SET( type, %s )
			   AND status = 'completed'
			   AND amount > 0.004",
			DbTables::transactions(),
			$client_package_id,
			self::PAID_TYPES
		) ) > 0;
	}

	/**
	 * Paid and refunded on a pack, from its money rows (a carve keeps the
	 * two adding up to what was collected).
	 *
	 * @return array{paid: float, refunded: float}
	 */
	private static function purchase_totals( int $client_package_id ): array {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT COALESCE( SUM( amount ), 0 ) AS paid,
			        COALESCE( SUM( CASE WHEN status = 'refunded' THEN amount ELSE 0 END ), 0 ) AS refunded
			 FROM %i
			 WHERE client_package_id = %d
			   AND booking_id IS NULL
			   AND FIND_IN_SET( type, %s )
			   AND status IN ( 'completed', 'refunded' )",
			DbTables::transactions(),
			$client_package_id,
			self::PAID_TYPES
		) );

		return [
			'paid'     => round( (float) ( $row->paid ?? 0 ), 2 ),
			'refunded' => round( (float) ( $row->refunded ?? 0 ), 2 ),
		];
	}

	/**
	 * Paid and refunded on one membership charge: the row and the parts
	 * carved off it.
	 *
	 * @return array{paid: float, refunded: float}
	 */
	private static function charge_totals( int $txn_id ): array {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT COALESCE( SUM( amount ), 0 ) AS paid,
			        COALESCE( SUM( CASE WHEN status = 'refunded' THEN amount ELSE 0 END ), 0 ) AS refunded
			 FROM %i
			 WHERE status IN ( 'completed', 'refunded' )
			   AND ( id = %d OR ( meta IS NOT NULL AND CAST( JSON_UNQUOTE( JSON_EXTRACT( meta, '$.carved_from' ) ) AS UNSIGNED ) = %d ) )",
			DbTables::transactions(),
			$txn_id,
			$txn_id
		) );

		return [
			'paid'     => round( (float) ( $row->paid ?? 0 ), 2 ),
			'refunded' => round( (float) ( $row->refunded ?? 0 ), 2 ),
		];
	}

	/**
	 * Studio credit spent on a pack (1.182.0) goes back to the credit it came
	 * from — once, however many refunds complete it (the purchase row is
	 * stamped `credit_refunded` by a conditional update before any credit
	 * moves). The ledger rows only ever held the card / cash part.
	 *
	 * @return float The credit given back by this call.
	 */
	private static function give_credit_back( object $cp ): float {
		global $wpdb;

		$purchase = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM %i
			 WHERE client_package_id = %d
			   AND booking_id IS NULL
			   AND FIND_IN_SET( type, %s )
			   AND meta IS NOT NULL
			   AND JSON_EXTRACT( meta, '$.balance_applied' ) IS NOT NULL
			   AND JSON_EXTRACT( meta, '$.carved_from' ) IS NULL
			 ORDER BY id ASC
			 LIMIT 1",
			DbTables::transactions(),
			(int) $cp->id,
			self::PAID_TYPES
		) );
		if ( ! $purchase ) {
			return 0.0;
		}

		$meta   = json_decode( (string) $purchase->meta, true );
		$credit = is_array( $meta ) ? round( (float) ( $meta['balance_applied'] ?? 0 ), 2 ) : 0.0;
		if ( $credit <= 0 ) {
			return 0.0;
		}

		$claimed = (int) $wpdb->query( $wpdb->prepare(
			"UPDATE %i SET meta = JSON_SET( meta, '$.credit_refunded', %s )
			 WHERE id = %d AND JSON_EXTRACT( meta, '$.credit_refunded' ) IS NULL",
			DbTables::transactions(),
			number_format( $credit, 2, '.', '' ),
			(int) $purchase->id
		) );
		if ( 1 !== $claimed ) {
			return 0.0;
		}

		BalanceService::credit(
			(int) ( $meta['balance_client_id'] ?? $cp->client_id ),
			$credit,
			sprintf(
				/* translators: %s: package name */
				__( 'Refund to credit: %s', 'gather-grove-booking' ),
				get_the_title( (int) $cp->package_id )
			),
			[ 'client_package_id' => (int) $cp->id ]
		);

		return $credit;
	}
}
