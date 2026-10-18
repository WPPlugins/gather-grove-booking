<?php
/**
 * Money back on a pack purchase or a membership charge — the one path behind
 * the Clients screen's Refund buttons and an approved Front Desk refund
 * (rule 199, docs/front-desk-spec.md §5.4).
 *
 * WHY THIS EXISTS: both admin AJAX handlers held this logic inline, and Front
 * Desk needs exactly the same rail. Two copies of a money rail drift (rule
 * 198 was that bug). The handlers are now thin wrappers that check their own
 * nonce and capability, then hand the request here.
 *
 * A FULL refund behaves exactly as the admin buttons always did. A PART
 * (Front Desk: "refund $20 of this $100 pack") refunds that amount to the
 * card that paid — or records it handed back by the desk method that took it
 * — carves it off the purchase row so revenue drops by exactly what went
 * back, and leaves the pack or membership itself running.
 *
 * Every refund CLAIMS its money before anything moves: a whole refund flips
 * the purchase row completed → refunded with a conditional UPDATE, a part
 * takes its amount off the row (CancellationRefund::reserve_part()). The
 * Clients screen's button and an approved desk refund racing on the same
 * pack — or a double click — can then never both refund it. A card would be
 * protected by Stripe anyway; cash handed back at the desk is not. A refund
 * that fails gives the claim back.
 *
 * What happens AFTER the money moves — the refund ledger row, full vs part,
 * credit back, ending access, `payment.refunded` — is RefundRecorder's (rule
 * 213, access & money spec §3.1): one writer for every refund, the Stripe
 * Dashboard's included. A full refund of a pack ends its access here, at once
 * — card or not ($-16); the `charge.refunded` webhook that follows finds the
 * refund already recorded and does nothing more. A part refund ends access
 * only when staff ask (`end_access`, the desk's "End their access too"). A
 * membership charge refund never ends the membership (spec Q2).
 *
 * Returns a result array instead of sending JSON:
 *   ok => true:  message, amount, card (amount back to a card), credit
 *   ok => false: message
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Payments\Gateways\StripeGateway;
use GatherGrove\Booking\Utilities\CurrencyHelper;
use GatherGrove\Booking\Utilities\Logger;

final class PurchaseRefund {

	/**
	 * The completed purchase row of a pack (its first purchase / free / comp
	 * row), or null.
	 */
	public static function package_purchase_row( int $client_package_id ): ?object {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i
				 WHERE client_package_id = %d
				   AND type IN ('purchase', 'free', 'comp')
				   AND status = 'completed'
				 ORDER BY created_at ASC
				 LIMIT 1",
				DbTables::transactions(),
				$client_package_id
			)
		);

		return $row ?: null;
	}

	/**
	 * A membership charge that can still be refunded: completed, positive,
	 * paid by card.
	 */
	public static function membership_charge_row( int $transaction_id ): ?object {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i
				 WHERE id = %d
				   AND type IN ('membership', 'membership_renewal')
				   AND status = 'completed'
				   AND amount > 0
				   AND stripe_id IS NOT NULL
				   AND stripe_id <> ''",
				DbTables::transactions(),
				$transaction_id
			)
		);

		return $row ?: null;
	}

	/**
	 * The most recent refundable charge on a membership (the admin button's
	 * target), or null.
	 */
	public static function latest_membership_charge( int $client_package_id ): ?object {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i
				 WHERE client_package_id = %d
				   AND type IN ('membership', 'membership_renewal')
				   AND status = 'completed'
				   AND amount > 0
				   AND stripe_id IS NOT NULL
				 ORDER BY created_at DESC
				 LIMIT 1",
				DbTables::transactions(),
				$client_package_id
			)
		);

		return $row ?: null;
	}

	/**
	 * Refunds a pack purchase.
	 *
	 * @param float|null           $amount Null (or the whole purchase) = the full refund
	 *                                     the admin button has always made; less = a part.
	 * @param array<string, mixed> $meta   Extra ledger meta on the refund row
	 *                                     (a desk refund's refund_request_id / approved_by).
	 * @param array<string, mixed> $opts   source (admin|desk|portal, default admin);
	 *                                     end_access (bool, a part refund only: staff's
	 *                                     "End their access too"; a full refund always ends it).
	 *
	 * @return array<string, mixed>
	 */
	public static function refund_package( int $client_package_id, ?float $amount = null, array $meta = [], array $opts = [] ): array {
		global $wpdb;

		if ( $client_package_id <= 0 ) {
			return self::error( __( 'Invalid package.', 'gather-grove-booking' ) );
		}

		$cp = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', DbTables::client_packages(), $client_package_id )
		);
		if ( ! $cp ) {
			return self::error( __( 'Package not found.', 'gather-grove-booking' ) );
		}
		if ( 'refunded' === ( $cp->status ?? '' ) ) {
			// A full refund whose second card failed (audit $-17) left that
			// card's row completed: Refund again returns just that money.
			if ( null === $amount && [] !== self::balance_rows( $client_package_id, 0 ) ) {
				return self::finish_balance_refund( $cp, $meta, $opts );
			}
			return self::error( __( 'Package already refunded.', 'gather-grove-booking' ) );
		}

		$transaction = self::package_purchase_row( $client_package_id );
		if ( ! $transaction ) {
			return self::error( __( 'No refundable transaction found for this package.', 'gather-grove-booking' ) );
		}

		$name = html_entity_decode( (string) get_the_title( (int) $cp->package_id ), ENT_QUOTES );

		if ( null !== $amount && round( $amount, 2 ) > round( (float) $transaction->amount, 2 ) ) {
			return self::too_much( (float) $transaction->amount );
		}

		if ( null !== $amount && round( $amount, 2 ) < round( (float) $transaction->amount, 2 ) ) {
			return self::refund_part( $transaction, round( $amount, 2 ), (int) $cp->client_id, $name, [
				'client_package_id' => $client_package_id,
				'package_id'        => (int) $cp->package_id,
			], $meta, $opts );
		}

		// The claim: whoever flips the purchase row refunds it.
		if ( ! self::claim_row( (int) $transaction->id ) ) {
			return self::error( __( 'Package already refunded.', 'gather-grove-booking' ) );
		}

		$refund_amount = (float) $transaction->amount;
		$refund_id     = '';
		$refund_pi     = '';

		if ( $refund_amount > 0 && ! empty( $transaction->stripe_id ) ) {
			$result = ( new StripeGateway() )->refund( (string) $transaction->stripe_id, null, 'requested_by_customer' );
			if ( ! $result['success'] ) {
				self::release_row( (int) $transaction->id );
				return self::error( (string) $result['error'] );
			}
			$refund_id = (string) $result['refund_id'];
			$refund_pi = (string) ( $result['payment_intent'] ?? '' );
		}

		// A course whose balance was paid by a second card (CourseBalanceDue)
		// has that charge on its own ledger row: refund it too.
		$balance      = self::refund_balance_rows( self::balance_rows( $client_package_id, (int) $transaction->id ) );
		$balance_rows = $balance['refunded'];

		// A pack sold at the desk for cash has no card: its refund is on the
		// ledger with the method that took the money (rule 198).
		$method = '' !== $refund_id || empty( $transaction->payment_method )
			? 'stripe'
			: (string) $transaction->payment_method;

		if ( null !== $balance['failed'] ) {
			$meta['second_card_refund_failed'] = round( (float) $balance['failed']->amount, 2 );
		}

		// Whatever happened to the second card, the first card's money has
		// moved: the books say so, the pack is refunded and its access ends
		// now (audit $-17, $-16). Only a failed second card's row stays
		// completed — the money is still the studio's — and Refund again
		// returns it (the guard at the top). One ledger row per refund.
		$recorded = RefundRecorder::record( [
			'client_package_id'   => $client_package_id,
			'amount'              => $refund_amount,
			'stripe_refund_id'    => $refund_id,
			'payment_intent_id'   => $refund_pi,
			'method'              => $method,
			'source'              => self::source( $opts ),
			'full'                => true,
			'paid_transaction_id' => (int) $transaction->id,
			'description'         => sprintf(
				/* translators: %s: package name */
				__( 'Refund: %s', 'gather-grove-booking' ),
				get_the_title( (int) $cp->package_id )
			),
			'meta'                => $meta,
		] );
		self::record_balance_refunds( $cp, $balance, $meta, $opts );

		$refund_amount += $balance['amount'];
		$credit_refund  = $recorded->credit;

		Logger::info( 'Package purchase refunded', [
			'client_package_id' => $client_package_id,
			'amount'            => $refund_amount,
		] );

		$card = '' !== $refund_id || [] !== $balance_rows ? $refund_amount : 0.0;

		// Rule 187: one refund email — card and credit parts together. When the
		// second card failed, it says what actually came back; the retry sends
		// its own for the rest.
		AccountNotice::refund_issued(
			(int) $cp->client_id,
			[
				'for'          => $name,
				'card'         => $card,
				'credit'       => $credit_refund,
				'related_type' => 'client_package',
				'related_id'   => $client_package_id,
			]
		);

		if ( null !== $balance['failed'] ) {
			return self::second_card_failed( $refund_amount, $balance['failed'], $balance['error'] );
		}

		return [
			'ok'      => true,
			'amount'  => round( $refund_amount + $credit_refund, 2 ),
			'card'    => $card,
			'credit'  => $credit_refund,
			'message' => $credit_refund > 0
				? sprintf(
					/* translators: 1: amount refunded to the card, 2: amount returned to studio credit */
					__( 'Refund processed: %1$s to the card, %2$s back to studio credit.', 'gather-grove-booking' ),
					CurrencyHelper::format( $refund_amount, 'USD' ),
					CurrencyHelper::format( $credit_refund, 'USD' )
				)
				: sprintf(
					/* translators: %s: refund amount */
					__( 'Refund of %s processed successfully.', 'gather-grove-booking' ),
					CurrencyHelper::format( $refund_amount, 'USD' )
				),
		];
	}

	/**
	 * The second-card rows of a pack still holding money: completed balance
	 * payments (CourseBalanceDue) other than the purchase row itself.
	 *
	 * @return list<object>
	 */
	private static function balance_rows( int $client_package_id, int $except_txn_id ): array {
		global $wpdb;

		return array_values( (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i
				 WHERE client_package_id = %d
				   AND id <> %d
				   AND type = 'purchase'
				   AND status = 'completed'
				   AND stripe_id <> ''
				   AND meta LIKE %s",
				DbTables::transactions(),
				$client_package_id,
				$except_txn_id,
				'%' . $wpdb->esc_like( '"balance_due_for"' ) . '%'
			)
		) );
	}

	/**
	 * Refunds second-card rows one by one, each claimed first. Stops at the
	 * first failure: that row is given back (still completed), the rest are
	 * not tried.
	 *
	 * @param list<object> $rows
	 *
	 * @return array{refunded: list<object>, amount: float, refund_ids: list<string>, failed: ?object, error: string}
	 */
	private static function refund_balance_rows( array $rows ): array {
		$out = [ 'refunded' => [], 'amount' => 0.0, 'refund_ids' => [], 'failed' => null, 'error' => '' ];

		foreach ( $rows as $row ) {
			if ( ! self::claim_row( (int) $row->id ) ) {
				continue; // Another refund took this one.
			}
			$result = ( new StripeGateway() )->refund( (string) $row->stripe_id, null, 'requested_by_customer' );
			if ( ! $result['success'] ) {
				self::release_row( (int) $row->id );
				$out['failed'] = $row;
				$out['error']  = (string) $result['error'];
				Logger::error( 'Second-card refund failed after the first card was refunded', [
					'transaction_id'    => (int) $row->id,
					'client_package_id' => (int) $row->client_package_id,
					'amount'            => (float) $row->amount,
					'error'             => $out['error'],
				] );
				break;
			}
			$out['refunded'][]   = $row;
			$out['refund_ids'][] = (string) $result['refund_id'];
			$out['amount']      += (float) $row->amount;
		}

		return $out;
	}

	/**
	 * Refund again on a pack whose full refund stopped at the second card
	 * (audit $-17): returns only what is still on those rows. Credit and the
	 * access hook were settled by the first run.
	 *
	 * @param array<string, mixed> $meta Extra ledger meta on the refund row.
	 *
	 * @return array<string, mixed>
	 */
	private static function finish_balance_refund( object $cp, array $meta, array $opts = [] ): array {
		$client_package_id = (int) $cp->id;
		$balance           = self::refund_balance_rows( self::balance_rows( $client_package_id, 0 ) );

		if ( $balance['amount'] > 0 ) {
			self::record_balance_refunds( $cp, $balance, $meta, $opts );

			AccountNotice::refund_issued(
				(int) $cp->client_id,
				[
					'for'          => html_entity_decode( (string) get_the_title( (int) $cp->package_id ), ENT_QUOTES ),
					'card'         => $balance['amount'],
					'related_type' => 'client_package',
					'related_id'   => $client_package_id,
				]
			);
		}

		if ( null !== $balance['failed'] ) {
			return self::second_card_failed( $balance['amount'], $balance['failed'], $balance['error'] );
		}

		return [
			'ok'      => true,
			'amount'  => $balance['amount'],
			'card'    => $balance['amount'],
			'credit'  => 0.0,
			'message' => sprintf(
				/* translators: %s: refund amount */
				__( 'Refund of %s processed successfully.', 'gather-grove-booking' ),
				CurrencyHelper::format( $balance['amount'], 'USD' )
			),
		];
	}

	/**
	 * One ledger row per second-card refund that went through, each through
	 * RefundRecorder (rule 213). Part of a full refund: the purchase is
	 * already refunded in full, so these never end access a second time.
	 *
	 * @param array{refunded: list<object>, refund_ids: list<string>} $balance refund_balance_rows() result.
	 * @param array<string, mixed>                                      $meta    Extra ledger meta.
	 * @param array<string, mixed>                                      $opts    refund_package() options.
	 */
	private static function record_balance_refunds( object $cp, array $balance, array $meta, array $opts ): void {
		foreach ( $balance['refunded'] as $i => $row ) {
			$stripe_id = (string) $row->stripe_id;
			RefundRecorder::record( [
				'client_package_id'   => (int) $cp->id,
				'amount'              => (float) $row->amount,
				'stripe_refund_id'    => (string) ( $balance['refund_ids'][ $i ] ?? '' ),
				'payment_intent_id'   => str_starts_with( $stripe_id, 'pi_' ) ? $stripe_id : '',
				'method'              => 'stripe',
				'source'              => self::source( $opts ),
				'full'                => true,
				'paid_transaction_id' => (int) $row->id,
				'description'         => sprintf(
					/* translators: %s: package name */
					__( 'Refund (second card): %s', 'gather-grove-booking' ),
					get_the_title( (int) $cp->package_id )
				),
				'meta'                => array_diff_key( $meta, [ 'second_card_refund_failed' => true ] ),
			] );
		}
	}

	/** Where the refund was pressed (RefundRecorder::SOURCES). */
	private static function source( array $opts ): string {
		$source = (string) ( $opts['source'] ?? 'admin' );

		return in_array( $source, RefundRecorder::SOURCES, true ) ? $source : 'admin';
	}

	/**
	 * Staff's error when a second card would not refund: what came back, what
	 * is still to go, and how to finish.
	 *
	 * @return array{ok: false, message: string, amount: float, card: float, credit: float, outstanding: float}
	 */
	private static function second_card_failed( float $moved, object $failed, string $error ): array {
		$left = round( (float) $failed->amount, 2 );

		return [
			'ok'          => false,
			'amount'      => round( $moved, 2 ),
			'card'        => round( $moved, 2 ),
			'credit'      => 0.0,
			'outstanding' => $left,
			'message'     => sprintf(
				/* translators: 1: amount already refunded, 2: amount on the second card still to refund, 3: Stripe's error message */
				__( 'Refunded %1$s, but the %2$s paid by the second card could not be refunded: %3$s The pack is marked refunded. Click Refund again to retry the %2$s, or refund it in the Stripe Dashboard.', 'gather-grove-booking' ),
				CurrencyHelper::format( $moved, 'USD' ),
				CurrencyHelper::format( $left, 'USD' ),
				rtrim( $error, '. ' ) . '.'
			),
		];
	}

	/**
	 * Refunds one membership charge.
	 *
	 * Refunding a payment is not a cancellation: the membership keeps running
	 * however much of the charge goes back (spec Q2). Staff cancel separately.
	 *
	 * @param float|null           $amount Null (or the whole charge) = a full refund; less = a part.
	 * @param array<string, mixed> $meta   Extra ledger meta on the refund row.
	 * @param array<string, mixed> $opts   source (admin|desk|portal, default admin).
	 *
	 * @return array<string, mixed>
	 */
	public static function refund_membership_charge( int $transaction_id, ?float $amount = null, array $meta = [], array $opts = [] ): array {
		global $wpdb;

		$transaction = $transaction_id > 0 ? self::membership_charge_row( $transaction_id ) : null;
		if ( ! $transaction ) {
			return self::error( __( 'No refundable membership charge found.', 'gather-grove-booking' ) );
		}

		$client_package_id = (int) $transaction->client_package_id;
		$membership_pkg    = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT package_id FROM %i WHERE id = %d', DbTables::client_packages(), $client_package_id )
		);
		$for = $membership_pkg > 0
			? sprintf(
				/* translators: %s: membership name */
				__( 'your %s membership payment', 'gather-grove-booking' ),
				html_entity_decode( (string) get_the_title( $membership_pkg ), ENT_QUOTES )
			)
			: __( 'your membership payment', 'gather-grove-booking' );

		if ( null !== $amount && round( $amount, 2 ) > round( (float) $transaction->amount, 2 ) ) {
			return self::too_much( (float) $transaction->amount );
		}

		if ( null !== $amount && round( $amount, 2 ) < round( (float) $transaction->amount, 2 ) ) {
			return self::refund_part( $transaction, round( $amount, 2 ), (int) $transaction->client_id, $for, [
				'client_package_id' => $client_package_id,
			], $meta, array_merge( $opts, [ 'end_access' => false ] ) );
		}

		if ( ! self::claim_row( (int) $transaction->id ) ) {
			return self::error( __( 'This membership charge has already been refunded.', 'gather-grove-booking' ) );
		}

		$refund_amount = (float) $transaction->amount;
		$result        = ( new StripeGateway() )->refund( self::stripe_ref( $transaction ), null, 'requested_by_customer' );
		if ( ! $result['success'] ) {
			self::release_row( (int) $transaction->id );
			return self::error( (string) $result['error'] );
		}

		RefundRecorder::remember_payment_intent( (int) $transaction->id, (string) ( $result['payment_intent'] ?? '' ) );
		RefundRecorder::record( [
			'transaction_id'    => (int) $transaction->id,
			'amount'            => $refund_amount,
			'stripe_refund_id'  => (string) $result['refund_id'],
			'payment_intent_id' => (string) ( $result['payment_intent'] ?? '' ),
			'method'            => 'stripe',
			'source'            => self::source( $opts ),
			'description'       => __( 'Membership charge refunded', 'gather-grove-booking' ),
			'meta'              => $meta,
		] );

		Logger::info( 'Membership charge refunded', [
			'client_package_id' => $client_package_id,
			'amount'            => $refund_amount,
		] );

		// Rule 187: the client is told (one email).
		AccountNotice::refund_issued(
			(int) $transaction->client_id,
			[
				'for'          => $for,
				'card'         => $refund_amount,
				'related_type' => 'client_package',
				'related_id'   => $client_package_id,
			]
		);

		return [
			'ok'      => true,
			'amount'  => $refund_amount,
			'card'    => $refund_amount,
			'credit'  => 0.0,
			'message' => sprintf(
				/* translators: %s: refund amount */
				__( 'Refund of %s processed.', 'gather-grove-booking' ),
				CurrencyHelper::format( $refund_amount, 'USD' )
			),
		];
	}

	/**
	 * A part of a purchase back: to the card that paid it, or — sold at the
	 * desk — recorded as handed back by the method that took it. The purchase
	 * row gives up exactly that part (carve), and the pack or membership keeps
	 * running.
	 *
	 * @param array<string, int>   $link client_package_id / package_id for the refund row.
	 * @param array<string, mixed> $meta Extra ledger meta on the refund row.
	 * @param array<string, mixed> $opts source; end_access (a pack only).
	 *
	 * @return array<string, mixed>
	 */
	private static function refund_part( object $transaction, float $amount, int $client_id, string $for, array $link, array $meta = [], array $opts = [] ): array {
		if ( $amount <= 0 ) {
			return self::error( __( 'Enter an amount to refund.', 'gather-grove-booking' ) );
		}

		// The claim: the part comes off the row before any money moves; a
		// row someone else already refunded (or that has less left) refuses.
		if ( ! CancellationRefund::reserve_part( (int) $transaction->id, $amount ) ) {
			return self::error( __( 'This has already been refunded, or less than that is left on it.', 'gather-grove-booking' ) );
		}

		$stripe_id = (string) ( $transaction->stripe_id ?? '' );
		$refund_id = '';
		$refund_pi = '';
		if ( '' !== $stripe_id ) {
			$result = ( new StripeGateway() )->refund( self::stripe_ref( $transaction ), $amount, 'requested_by_customer' );
			if ( ! $result['success'] ) {
				CancellationRefund::release_part( (int) $transaction->id, $amount );
				return self::error( (string) $result['error'] );
			}
			$refund_id = (string) $result['refund_id'];
			$refund_pi = (string) ( $result['payment_intent'] ?? '' );
		}

		CancellationRefund::log_carved_part( $transaction, $amount );

		$is_charge = in_array( (string) $transaction->type, [ 'membership', 'membership_renewal' ], true );
		if ( $is_charge ) {
			RefundRecorder::remember_payment_intent( (int) $transaction->id, $refund_pi );
		}

		// The ledger row, and — only if staff asked — the end of the pack's
		// access (spec Q1). A part refund never ends a membership (Q2).
		RefundRecorder::record( [
			'client_package_id'   => (int) ( $link['client_package_id'] ?? 0 ),
			'transaction_id'      => $is_charge ? (int) $transaction->id : 0,
			'client_id'           => $client_id,
			'amount'              => $amount,
			'stripe_refund_id'    => $refund_id,
			'payment_intent_id'   => $refund_pi,
			'method'              => '' !== $refund_id ? 'stripe' : ( (string) ( $transaction->payment_method ?? '' ) ?: 'other' ),
			'source'              => self::source( $opts ),
			'end_access'          => ! $is_charge && ! empty( $opts['end_access'] ),
			'paid_transaction_id' => (int) $transaction->id,
			'description'         => sprintf(
				/* translators: %s: what was refunded */
				__( 'Part refund: %s', 'gather-grove-booking' ),
				wp_strip_all_tags( $for )
			),
			'meta'                => $meta,
		] );

		Logger::info( 'Purchase part-refunded', [
			'transaction_id' => (int) $transaction->id,
			'amount'         => $amount,
			'to_card'        => '' !== $refund_id,
		] );

		// The card part is emailed (rule 187); money handed back at the desk
		// is not — the client is standing there (offline payments are never
		// emailed).
		if ( '' !== $refund_id ) {
			AccountNotice::refund_issued(
				$client_id,
				[
					'for'          => $for,
					'card'         => $amount,
					'related_type' => 'client_package',
					'related_id'   => (int) ( $link['client_package_id'] ?? 0 ),
				]
			);
		}

		return [
			'ok'      => true,
			'amount'  => $amount,
			'card'    => '' !== $refund_id ? $amount : 0.0,
			'credit'  => 0.0,
			'message' => '' !== $refund_id
				? sprintf(
					/* translators: %s: amount refunded to the card */
					__( '%s refunded to the card.', 'gather-grove-booking' ),
					CurrencyHelper::format( $amount )
				)
				: sprintf(
					/* translators: %s: amount handed back */
					__( '%s recorded as handed back.', 'gather-grove-booking' ),
					CurrencyHelper::format( $amount )
				),
		];
	}

	/**
	 * What to hand Stripe to refund a row: the PaymentIntent stored on a
	 * membership charge (1.249.0) when there is one — no lookup — else the
	 * row's own reference (StripeGateway resolves `sub_…` / `in_…`).
	 */
	private static function stripe_ref( object $transaction ): string {
		$pi = (string) ( $transaction->stripe_payment_intent_id ?? '' );

		return str_starts_with( $pi, 'pi_' ) ? $pi : (string) ( $transaction->stripe_id ?? '' );
	}

	/**
	 * More than is left on the purchase — never quietly the whole rest.
	 *
	 * @return array{ok: false, message: string}
	 */
	private static function too_much( float $left ): array {
		return self::error( sprintf(
			/* translators: %s: amount still refundable */
			__( 'Only %s is left to refund on this.', 'gather-grove-booking' ),
			CurrencyHelper::format( $left )
		) );
	}

	/** Completed → refunded, only if still completed. True = this call owns the refund. */
	private static function claim_row( int $txn_id ): bool {
		global $wpdb;

		return 1 === (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = 'refunded' WHERE id = %d AND status = 'completed'",
				DbTables::transactions(),
				$txn_id
			)
		);
	}

	/** Gives a claim back when the refund it was for failed. */
	private static function release_row( int $txn_id ): void {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = 'completed' WHERE id = %d AND status = 'refunded'",
				DbTables::transactions(),
				$txn_id
			)
		);
	}

	/**
	 * @return array{ok: false, message: string}
	 */
	private static function error( string $message ): array {
		return [ 'ok' => false, 'message' => $message ];
	}
}
