<?php
/**
 * Chargebacks (access & money spec §3.5, audit $-6, rule 214).
 *
 * Stripe tells Booking about a dispute through five webhook events. The
 * WebhookController matches the disputed payment to what it paid for (a
 * booking, a pack, a membership charge, a gift card, any other ledger
 * payment — or nothing Booking knows) and hands the dispute here, which:
 *
 *   1. keeps ONE `gg_disputes` row per Stripe dispute (`du_…`), upserted by
 *      every event: amount, Stripe's reason and status, the respond-by date;
 *   2. keeps the LEDGER in step with the money Stripe moved, from the
 *      dispute's balance transactions — idempotent, whichever event carries
 *      them and in whatever order they arrive:
 *        funds withdrawn  → a `dispute` row −amount, a `dispute_fee` row −fee;
 *        funds reinstated → a `dispute` row +amount, and a `dispute_fee` row
 *                           +fee only when Stripe gave the fee back.
 *      Each row has a fixed key (`du_…:withdrawn`, `…:withdrawn_fee`,
 *      `…:reinstated`, `…:reinstated_fee`) — a dispute moves money at most
 *      once each way — so a replay, or a later event repeating the same
 *      balance transaction, finds the row and writes nothing;
 *   3. tells staff the moment a dispute opens — the bell and an email: who,
 *      what, how much, Stripe's reason, respond by, a link to the dispute in
 *      the Stripe Dashboard. Access is NOT touched (§9 Q3);
 *   4. on close, once (the `outcome` column is the claim):
 *        lost → the purchase is treated as refunded in full: a pack's access
 *               ends (reason `disputed`), a booking's payment reads
 *               `refunded`, and `payment.refunded` fires with source
 *               `dispute` — all through RefundRecorder with
 *               `money_on_ledger` = the withdrawn row, so NO refund row is
 *               written and the money comes off the books exactly once;
 *        won  → nothing changes but the reinstated rows; access never moved.
 *
 * A membership charge lost to a chargeback keeps its membership running
 * (§9 Q2 — refunding a charge is not a cancellation, and ending it here
 * would leave Stripe billing a member Booking had cut off); staff are told
 * and cancel it themselves if they mean to. A gift card loses its value as
 * for a full refund (spec B5, rule 215: GiftCardRefunds).
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Notifications\DisputeOpenedEmail;
use GatherGrove\Booking\Utilities\CurrencyHelper;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\Logger;

final class Disputes {

	/**
	 * The Stripe events this class answers. WebhookController dispatches each
	 * one and StripeSettingsAjax::REQUIRED_EVENTS subscribes to each one.
	 */
	public const EVENTS = [
		'charge.dispute.created',
		'charge.dispute.updated',
		'charge.dispute.closed',
		'charge.dispute.funds_withdrawn',
		'charge.dispute.funds_reinstated',
	];

	/** Stripe statuses that still need (or await) the studio's answer. */
	public const OPEN_STATUSES = [ 'warning_needs_response', 'warning_under_review', 'needs_response', 'under_review' ];

	/** What a dispute was for (`gg_disputes.object_type`; '' = no match). */
	public const OBJECT_TYPES = [ 'booking', 'package', 'membership_charge', 'gift_card', 'payment', '' ];

	/**
	 * Set once a dispute event has arrived — proof the site's Stripe endpoint
	 * is subscribed (the reconnect notice stops asking).
	 */
	public const EVENTS_SEEN_OPTION = 'gather_grove_dispute_events_seen';

	/** The cap whose holders hear about a chargeback (the managers who refund). */
	public const CAP = 'gg_manage_bookings';

	/**
	 * Handles one dispute event.
	 *
	 * @param string               $event_type One of self::EVENTS.
	 * @param array<string, mixed> $dispute    Stripe Dispute object.
	 * @param array<string, mixed> $match {
	 *     What the disputed payment paid for (WebhookController::match_dispute()).
	 *
	 *     @type string $object_type       self::OBJECT_TYPES.
	 *     @type int    $object_id         bookings.id / client_packages.id /
	 *                                     transactions.id / gift_cards.id.
	 *     @type int    $client_package_id The purchase, for a pack or a membership charge.
	 *     @type int    $booking_id        The booking, for a booking charge.
	 *     @type int    $client_id         gg_clients.id, 0 when unknown.
	 * }
	 * @return int The gg_disputes row id, 0 when the payload names no dispute.
	 */
	public static function handle( string $event_type, array $dispute, array $match ): int {
		$stripe_id = sanitize_text_field( (string) ( $dispute['id'] ?? '' ) );
		if ( '' === $stripe_id ) {
			return 0;
		}

		update_option( self::EVENTS_SEEN_OPTION, '1', false );

		[ $row, $is_new ] = self::upsert( $stripe_id, $dispute, $match );
		if ( null === $row ) {
			return 0;
		}

		$status = (string) $row->status;
		$closed = in_array( $status, [ 'won', 'lost' ], true );

		self::sync_ledger( $row, $dispute, $event_type );

		// The first we hear of it: tell staff — unless it is already over
		// (an endpoint subscribed late), when the close notice says it all.
		if ( $is_new && ! $closed ) {
			self::notify_opened( $row );
		}

		if ( $closed ) {
			self::close( $row, $status );
		} elseif ( 'warning_closed' === $status && null === $row->closed_at ) {
			self::touch( (int) $row->id, [ 'closed_at' => current_time( 'mysql', true ) ] );
		}

		return (int) $row->id;
	}

	// ── reads (admin) ────────────────────────────────────────────────────────

	/**
	 * Disputes still open, the soonest respond-by first.
	 *
	 * @return list<object>
	 */
	public static function open( int $limit = 50 ): array {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM %i WHERE outcome = '' AND FIND_IN_SET( status, %s )
			 ORDER BY evidence_due_by IS NULL, evidence_due_by ASC, id ASC LIMIT %d",
			DbTables::disputes(),
			implode( ',', self::OPEN_STATUSES ),
			max( 1, $limit )
		) );

		return is_array( $rows ) ? array_values( $rows ) : [];
	}

	/** How many disputes are open. 0 when the table is missing (pre-migration). */
	public static function count_open(): int {
		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );
		$count    = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM %i WHERE outcome = '' AND FIND_IN_SET( status, %s )",
			DbTables::disputes(),
			implode( ',', self::OPEN_STATUSES )
		) );
		$wpdb->suppress_errors( $suppress );

		return $count;
	}

	/**
	 * The most recent disputes, any status (the Payments settings list).
	 *
	 * @return list<object>
	 */
	public static function recent( int $limit = 20 ): array {
		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );
		$rows     = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d', DbTables::disputes(), max( 1, $limit ) ) );
		$wpdb->suppress_errors( $suppress );

		return is_array( $rows ) ? array_values( $rows ) : [];
	}

	/** The dispute in the Stripe Dashboard (test-mode aware). */
	public static function dashboard_url( object $row ): string {
		$id = rawurlencode( (string) $row->stripe_dispute_id );
		return (int) $row->livemode > 0
			? 'https://dashboard.stripe.com/disputes/' . $id
			: 'https://dashboard.stripe.com/test/disputes/' . $id;
	}

	/**
	 * The words staff read about a dispute.
	 *
	 * @return array{who: string, what: string, amount: string, reason: string, due: string}
	 */
	public static function describe( object $row ): array {
		return [
			'who'    => self::who( $row ),
			'what'   => self::what( $row ),
			'amount' => CurrencyHelper::format( (float) $row->amount, (string) $row->currency ),
			'reason' => self::reason_label( (string) $row->reason ),
			'due'    => self::local_date( (string) ( $row->evidence_due_by ?? '' ) ),
		];
	}

	/** Stripe's dispute reason in a studio's words. */
	public static function reason_label( string $reason ): string {
		$labels = [
			'fraudulent'            => __( 'They say they didn’t make this payment', 'gather-grove-booking' ),
			'unrecognized'          => __( 'They don’t recognise the charge', 'gather-grove-booking' ),
			'duplicate'             => __( 'They say they were charged twice', 'gather-grove-booking' ),
			'subscription_canceled' => __( 'They say they cancelled', 'gather-grove-booking' ),
			'product_not_received'  => __( 'They say they didn’t get what they paid for', 'gather-grove-booking' ),
			'product_unacceptable'  => __( 'They say it wasn’t as described', 'gather-grove-booking' ),
			'credit_not_processed'  => __( 'They say a refund they were promised never came', 'gather-grove-booking' ),
			'general'               => __( 'No reason given', 'gather-grove-booking' ),
		];

		return $labels[ $reason ] ?? ( '' !== $reason ? ucfirst( str_replace( '_', ' ', $reason ) ) : $labels['general'] );
	}

	// ── the record ───────────────────────────────────────────────────────────

	/**
	 * Inserts or refreshes the dispute's row. What a dispute is for is set
	 * by the first event that matched it and never changed after.
	 *
	 * @param array<string, mixed> $dispute
	 * @param array<string, mixed> $match
	 * @return array{0: ?object, 1: bool} The row, and whether this call created it.
	 */
	private static function upsert( string $stripe_id, array $dispute, array $match ): array {
		global $wpdb;

		$table   = DbTables::disputes();
		$now     = current_time( 'mysql', true );
		$due_ts  = (int) ( ( (array) ( $dispute['evidence_details'] ?? [] ) )['due_by'] ?? 0 );
		$due     = $due_ts > 0 ? gmdate( 'Y-m-d H:i:s', $due_ts ) : null;
		$fields  = [
			'charge_id'         => sanitize_text_field( (string) ( is_array( $dispute['charge'] ?? null ) ? ( $dispute['charge']['id'] ?? '' ) : ( $dispute['charge'] ?? '' ) ) ),
			'payment_intent_id' => sanitize_text_field( (string) ( is_array( $dispute['payment_intent'] ?? null ) ? ( $dispute['payment_intent']['id'] ?? '' ) : ( $dispute['payment_intent'] ?? '' ) ) ),
			'amount'            => round( (float) ( $dispute['amount'] ?? 0 ) / 100, 2 ),
			'currency'          => strtoupper( substr( sanitize_key( (string) ( $dispute['currency'] ?? '' ) ), 0, 3 ) ),
			'reason'            => substr( sanitize_key( (string) ( $dispute['reason'] ?? '' ) ), 0, 50 ),
			'status'            => substr( sanitize_key( (string) ( $dispute['status'] ?? '' ) ), 0, 40 ),
			'livemode'          => ! empty( $dispute['livemode'] ) ? 1 : 0,
			'updated_at'        => $now,
		];
		if ( '' === $fields['currency'] ) {
			$fields['currency'] = strtoupper( (string) SettingsManager::get( 'general.currency', 'USD' ) );
		}
		if ( null !== $due ) {
			$fields['evidence_due_by'] = $due;
		}

		$type = (string) ( $match['object_type'] ?? '' );
		$type = in_array( $type, self::OBJECT_TYPES, true ) ? $type : '';

		$suppress = $wpdb->suppress_errors( true );
		$inserted = $wpdb->insert( $table, array_merge( $fields, [
			'stripe_dispute_id' => $stripe_id,
			'object_type'       => $type,
			'object_id'         => (int) ( $match['object_id'] ?? 0 ),
			'client_package_id' => (int) ( $match['client_package_id'] ?? 0 ) > 0 ? (int) $match['client_package_id'] : null,
			'booking_id'        => (int) ( $match['booking_id'] ?? 0 ) > 0 ? (int) $match['booking_id'] : null,
			'client_id'         => max( 0, (int) ( $match['client_id'] ?? 0 ) ),
			'created_at'        => $now,
		] ) );
		$wpdb->suppress_errors( $suppress );

		// The UNIQUE key on stripe_dispute_id decides who created it.
		$is_new = false !== $inserted && 1 === (int) $inserted;
		if ( ! $is_new ) {
			// A trimmed payload carries no amount / status: keep what we have.
			foreach ( [ 'amount', 'charge_id', 'payment_intent_id', 'reason', 'status' ] as $keep ) {
				if ( empty( $fields[ $keep ] ) ) {
					unset( $fields[ $keep ] );
				}
			}
			$wpdb->update( $table, $fields, [ 'stripe_dispute_id' => $stripe_id ] );
		}

		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE stripe_dispute_id = %s', $table, $stripe_id ) );

		return [ $row ?: null, $is_new ];
	}

	/** @param array<string, mixed> $fields */
	private static function touch( int $id, array $fields ): void {
		global $wpdb;

		$fields['updated_at'] = current_time( 'mysql', true );
		$wpdb->update( DbTables::disputes(), $fields, [ 'id' => $id ] );
	}

	// ── the money ────────────────────────────────────────────────────────────

	/**
	 * Writes the ledger rows for the money this dispute has moved so far.
	 *
	 * The dispute's `balance_transactions` (zero, one or two: the withdrawal,
	 * then a reinstatement) say what moved and what fee Stripe kept or gave
	 * back. A trimmed payload falls back on the event itself: funds_withdrawn
	 * (or a lost close) means the disputed amount left; funds_reinstated (or
	 * a won close after a withdrawal) means it came back. A fee is written
	 * only from a balance transaction — never guessed.
	 *
	 * @param array<string, mixed> $dispute
	 */
	private static function sync_ledger( object $row, array $dispute, string $event_type ): void {
		global $wpdb;

		$withdrawal    = null;
		$reinstatement = null;
		foreach ( (array) ( $dispute['balance_transactions'] ?? [] ) as $bt ) {
			$bt  = (array) $bt;
			$amt = (int) ( $bt['amount'] ?? 0 );
			if ( $amt < 0 && null === $withdrawal ) {
				$withdrawal = $bt;
			} elseif ( $amt > 0 && null === $reinstatement ) {
				$reinstatement = $bt;
			}
		}

		$status   = (string) $row->status;
		$key      = (string) $row->stripe_dispute_id;
		$mutex    = 'gg_dispute_' . md5( $key );
		$acquired = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 5 )', $mutex ) );

		try {
			$withdrawn = self::ledger_row( $key . ':withdrawn', 'dispute' );
			if ( null === $withdrawn && ( null !== $withdrawal || 'charge.dispute.funds_withdrawn' === $event_type || 'lost' === $status ) ) {
				$withdrawn = self::write( $row, $key . ':withdrawn', 'dispute', - self::moved( $row, $withdrawal ), (string) $row->currency, $withdrawal, sprintf(
					/* translators: %s: Stripe's dispute reason, in words */
					__( 'Chargeback — %s', 'gather-grove-booking' ),
					self::reason_label( (string) $row->reason )
				) );
			}
			if ( null !== $withdrawal && (int) ( $withdrawal['fee'] ?? 0 ) !== 0 && null === self::ledger_row( $key . ':withdrawn_fee', 'dispute_fee' ) ) {
				self::write( $row, $key . ':withdrawn_fee', 'dispute_fee', - round( (int) $withdrawal['fee'] / 100, 2 ), self::bt_currency( $row, $withdrawal ), $withdrawal, __( 'Chargeback fee (Stripe)', 'gather-grove-booking' ) );
			}

			// Money comes back only after it left.
			if ( null !== $withdrawn
				&& null === self::ledger_row( $key . ':reinstated', 'dispute' )
				&& ( null !== $reinstatement || 'charge.dispute.funds_reinstated' === $event_type || 'won' === $status )
			) {
				self::write( $row, $key . ':reinstated', 'dispute', abs( (float) $withdrawn->amount ), (string) $withdrawn->currency, $reinstatement, __( 'Chargeback won — funds returned', 'gather-grove-booking' ) );
			}
			// Stripe gives the fee back on some won disputes: a negative fee
			// on the reinstatement. Otherwise the fee stays a cost.
			if ( null !== $reinstatement && (int) ( $reinstatement['fee'] ?? 0 ) < 0 && null === self::ledger_row( $key . ':reinstated_fee', 'dispute_fee' ) ) {
				self::write( $row, $key . ':reinstated_fee', 'dispute_fee', round( abs( (int) $reinstatement['fee'] ) / 100, 2 ), self::bt_currency( $row, $reinstatement ), $reinstatement, __( 'Chargeback fee returned (Stripe)', 'gather-grove-booking' ) );
			}
		} finally {
			if ( 1 === $acquired ) {
				$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $mutex ) );
			}
		}
	}

	/**
	 * The disputed amount that moved, in the dispute's currency: the balance
	 * transaction's own amount when it is in that currency, else the
	 * dispute's amount (a charge settled in another currency).
	 *
	 * @param array<string, mixed>|null $bt
	 */
	private static function moved( object $row, ?array $bt ): float {
		if ( null !== $bt && strtoupper( (string) ( $bt['currency'] ?? '' ) ) === strtoupper( (string) $row->currency ) ) {
			return round( abs( (int) ( $bt['amount'] ?? 0 ) ) / 100, 2 );
		}
		return round( (float) $row->amount, 2 );
	}

	/** @param array<string, mixed> $bt */
	private static function bt_currency( object $row, array $bt ): string {
		$currency = strtoupper( (string) ( $bt['currency'] ?? '' ) );
		return '' !== $currency ? $currency : (string) $row->currency;
	}

	private static function ledger_row( string $key, string $type ): ?object {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare(
			'SELECT * FROM %i WHERE stripe_id = %s AND type = %s ORDER BY id ASC LIMIT 1',
			DbTables::transactions(),
			$key,
			$type
		) );

		return $row ?: null;
	}

	/**
	 * One signed ledger row (TransactionService::DISPUTE_TYPES).
	 *
	 * @param array<string, mixed>|null $bt The balance transaction behind it.
	 */
	private static function write( object $row, string $key, string $type, float $amount, string $currency, ?array $bt, string $description ): ?object {
		$created = (int) ( $bt['created'] ?? 0 );
		$package = 0;
		if ( (int) ( $row->client_package_id ?? 0 ) > 0 ) {
			global $wpdb;
			$package = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT package_id FROM %i WHERE id = %d', DbTables::client_packages(), (int) $row->client_package_id ) );
		}

		$id = TransactionService::log( $type, (int) $row->client_id, $amount, [
			'status'                   => 'completed',
			'currency'                 => '' !== $currency ? $currency : (string) $row->currency,
			'booking_id'               => (int) ( $row->booking_id ?? 0 ) > 0 ? (int) $row->booking_id : null,
			'client_package_id'        => (int) ( $row->client_package_id ?? 0 ) > 0 ? (int) $row->client_package_id : null,
			'package_id'               => $package > 0 ? $package : null,
			'payment_method'           => 'stripe',
			'stripe_id'                => $key,
			'stripe_payment_intent_id' => (string) $row->payment_intent_id,
			'description'              => $description,
			'meta'                     => array_filter( [
				'dispute_id'          => (int) $row->id,
				'stripe_dispute_id'   => (string) $row->stripe_dispute_id,
				'balance_transaction' => (string) ( $bt['id'] ?? '' ),
				'object_type'         => (string) $row->object_type,
				'object_id'           => (int) $row->object_id,
			] ),
			'created_at'               => $created > 0 ? gmdate( 'Y-m-d H:i:s', $created ) : current_time( 'mysql', true ),
		] );

		Logger::info( 'Dispute ledger row written', [ 'dispute' => (string) $row->stripe_dispute_id, 'type' => $type, 'key' => $key, 'amount' => $amount ] );

		return $id > 0 ? self::ledger_row( $key, $type ) : null;
	}

	// ── the outcome ──────────────────────────────────────────────────────────

	/**
	 * Settles a closed dispute once. The conditional `outcome` write is the
	 * claim: a replayed close, or `closed` after `funds_reinstated`, finds it
	 * taken and does nothing.
	 */
	private static function close( object $row, string $status ): void {
		global $wpdb;

		$claimed = (int) $wpdb->query( $wpdb->prepare(
			"UPDATE %i SET outcome = %s, closed_at = %s, updated_at = %s WHERE id = %d AND outcome = ''",
			DbTables::disputes(),
			$status,
			current_time( 'mysql', true ),
			current_time( 'mysql', true ),
			(int) $row->id
		) );
		if ( 1 !== $claimed ) {
			return;
		}

		$ended = false;
		$gift  = [];
		if ( 'lost' === $status ) {
			[ $ended, $gift ] = self::settle_lost( $row );
			if ( $ended ) {
				self::touch( (int) $row->id, [ 'access_ended' => 1 ] );
			}
		}

		self::notify_closed( $row, $status, $ended, $gift );

		Logger::info( 'Dispute closed', [ 'dispute' => (string) $row->stripe_dispute_id, 'outcome' => $status, 'object' => (string) $row->object_type . ':' . (int) $row->object_id, 'access_ended' => $ended ] );
	}

	/**
	 * A lost dispute is a full refund of what it was for — with the money
	 * already off the books (the withdrawn row). Returns whether access ended,
	 * and — for a gift card — what GiftCardRefunds took back.
	 *
	 * @return array{0: bool, 1: array<string, mixed>}
	 */
	private static function settle_lost( object $row ): array {
		global $wpdb;

		$withdrawn = self::ledger_row( (string) $row->stripe_dispute_id . ':withdrawn', 'dispute' );
		if ( null === $withdrawn ) {
			return [ false, [] ];
		}

		$common = [
			'amount'            => abs( (float) $withdrawn->amount ),
			'stripe_refund_id'  => (string) $row->stripe_dispute_id,
			'payment_intent_id' => (string) $row->payment_intent_id,
			'method'            => 'stripe',
			'source'            => 'dispute',
			'reason'            => (string) $row->reason,
			'full'              => true,
			// The cardholder took back what the card paid; studio credit they
			// spent on it is the studio's to give back, not the bank's.
			'credit'            => false,
			'end_access'        => true,
			'money_on_ledger'   => (int) $withdrawn->id,
			'charge_id'         => (string) $row->charge_id,
			'currency'          => (string) $withdrawn->currency,
			'description'       => __( 'Chargeback lost', 'gather-grove-booking' ),
		];

		switch ( (string) $row->object_type ) {
			case 'package':
				return [ RefundRecorder::record( array_merge( $common, [ 'client_package_id' => (int) $row->object_id ] ) )->access_ended, [] ];

			case 'membership_charge':
				// payment.refunded for the charge; the membership keeps running (Q2).
				RefundRecorder::record( array_merge( $common, [ 'transaction_id' => (int) $row->object_id ] ) );
				return [ false, [] ];

			case 'gift_card':
				// The bank took the money back: the card loses its value as
				// for a full refund — voided, or, once redeemed, the credit
				// left taken back, never below zero (B5, rule 215, Q4).
				return [ false, RefundRecorder::record( array_merge( $common, [ 'gift_card_id' => (int) $row->object_id ] ) )->gift_card ];

			case 'booking':
				// The booking's payment reads as refunded, as a Dashboard refund
				// does. Its booking_payment row keeps `completed`: the dispute
				// row already took the money off.
				$wpdb->update(
					DbTables::bookings(),
					[ 'payment_status' => 'refunded', 'updated_at' => current_time( 'mysql', true ) ],
					[ 'id' => (int) $row->object_id ],
					[ '%s', '%s' ],
					[ '%d' ]
				);
				\GatherGrove\Booking\Reports\HubBridge::dirty();
				return [ false, [] ];
		}

		return [ false, [] ];
	}

	// ── telling staff ────────────────────────────────────────────────────────

	/**
	 * The managers who refund: the bell and an email each.
	 *
	 * @return array<int, string> user ID → email.
	 */
	private static function managers(): array {
		$out = [];
		foreach ( StaffRecipients::manager_emails() as $user_id => $email ) {
			if ( user_can( (int) $user_id, self::CAP ) ) {
				$out[ (int) $user_id ] = $email;
			}
		}
		return $out;
	}

	private static function notify_opened( object $row ): void {
		try {
			$ctx   = self::describe( $row );
			$url   = self::dashboard_url( $row );
			$title = sprintf(
				/* translators: 1: client name, 2: amount */
				__( 'Chargeback: %1$s disputed %2$s', 'gather-grove-booking' ),
				$ctx['who'],
				$ctx['amount']
			);
			$body = '' !== $ctx['due']
				? sprintf(
					/* translators: 1: what was paid for, 2: the dispute reason, 3: respond-by date */
					__( '%1$s — %2$s. Respond in Stripe by %3$s.', 'gather-grove-booking' ),
					$ctx['what'],
					$ctx['reason'],
					$ctx['due']
				)
				: sprintf(
					/* translators: 1: what was paid for, 2: the dispute reason */
					__( '%1$s — %2$s. Respond in Stripe.', 'gather-grove-booking' ),
					$ctx['what'],
					$ctx['reason']
				);

			$inbox = new NotificationInboxService();
			foreach ( self::managers() as $user_id => $email ) {
				$inbox->add( $user_id, 'admin.dispute_opened', $title, [
					'body'       => $body,
					'url'        => $url,
					'dedupe_key' => 'dispute_opened:' . (int) $row->id . ':' . $user_id,
				] );
				( new DisputeOpenedEmail( $email, $user_id, (int) $row->id, $ctx, $url ) )->send();
			}
		} catch ( \Throwable $e ) {
			// Telling staff must never break the webhook.
			Logger::error( 'Disputes: staff notice failed', [ 'dispute' => (string) $row->stripe_dispute_id, 'error' => $e->getMessage() ] );
		}
	}

	/** @param array<string, mixed> $gift What a lost gift card's settle took back. */
	private static function notify_closed( object $row, string $outcome, bool $ended, array $gift = [] ): void {
		try {
			$ctx = self::describe( $row );
			if ( 'won' === $outcome ) {
				$title = sprintf(
					/* translators: 1: amount, 2: client name */
					__( 'Chargeback won: %1$s from %2$s is back', 'gather-grove-booking' ),
					$ctx['amount'],
					$ctx['who']
				);
				$body = __( 'Stripe returned the money. Nothing changed for the client.', 'gather-grove-booking' );
			} else {
				$title = sprintf(
					/* translators: 1: amount, 2: client name */
					__( 'Chargeback lost: %1$s from %2$s', 'gather-grove-booking' ),
					$ctx['amount'],
					$ctx['who']
				);
				$body = match ( true ) {
					$ended                                        => __( 'Their access to it has ended, as for a full refund.', 'gather-grove-booking' ),
					'membership_charge' === (string) $row->object_type => __( 'The membership is still running. Cancel it if you mean to.', 'gather-grove-booking' ),
					'gift_card' === (string) $row->object_type   => self::gift_card_outcome( $gift ),
					default                                       => __( 'The money is off your books.', 'gather-grove-booking' ),
				};
			}

			$inbox = new NotificationInboxService();
			foreach ( array_keys( self::managers() ) as $user_id ) {
				$inbox->add( $user_id, 'admin.dispute_closed', $title, [
					'body'       => $ctx['what'] . ' — ' . $body,
					'url'        => self::dashboard_url( $row ),
					'dedupe_key' => 'dispute_closed:' . (int) $row->id . ':' . $user_id,
				] );
			}
		} catch ( \Throwable $e ) {
			Logger::error( 'Disputes: close notice failed', [ 'dispute' => (string) $row->stripe_dispute_id, 'error' => $e->getMessage() ] );
		}
	}

	/**
	 * What a lost gift card dispute did to the card, in a line.
	 *
	 * @param array<string, mixed> $gift GiftCardRefunds::take_back()'s answer.
	 */
	private static function gift_card_outcome( array $gift ): string {
		return match ( (string) ( $gift['action'] ?? '' ) ) {
			'voided'      => __( 'The gift card has been voided, as for a full refund.', 'gather-grove-booking' ),
			'reduced'     => __( 'The gift card’s balance has been reduced by the amount.', 'gather-grove-booking' ),
			'clawed_back' => (float) ( $gift['shortfall'] ?? 0 ) > 0
				? __( 'It had already been added to their credit: what was left has been taken back, and you have a separate notice about the part they had spent.', 'gather-grove-booking' )
				: __( 'It had already been added to their credit: that credit has been taken back.', 'gather-grove-booking' ),
			default       => __( 'The gift card had already been voided.', 'gather-grove-booking' ),
		};
	}

	private static function who( object $row ): string {
		global $wpdb;

		$client_id = (int) $row->client_id;
		if ( $client_id > 0 ) {
			$user_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT user_id FROM %i WHERE id = %d', DbTables::clients(), $client_id ) );
			$user    = $user_id > 0 ? get_userdata( $user_id ) : false;
			if ( $user ) {
				$name = trim( (string) $user->display_name );
				return '' !== $name ? $name : (string) $user->user_email;
			}
		}
		if ( (int) ( $row->booking_id ?? 0 ) > 0 ) {
			$guest = $wpdb->get_row( $wpdb->prepare( 'SELECT guest_name, guest_email FROM %i WHERE id = %d', DbTables::bookings(), (int) $row->booking_id ) );
			if ( $guest ) {
				$name = trim( (string) ( $guest->guest_name ?? '' ) );
				if ( '' !== $name || '' !== (string) ( $guest->guest_email ?? '' ) ) {
					return '' !== $name ? $name : (string) $guest->guest_email;
				}
			}
		}

		return $client_id > 0
			/* translators: %d: client record number */
			? sprintf( __( 'Client #%d', 'gather-grove-booking' ), $client_id )
			: __( 'Someone', 'gather-grove-booking' );
	}

	private static function what( object $row ): string {
		global $wpdb;

		$id = (int) $row->object_id;
		switch ( (string) $row->object_type ) {
			case 'booking':
				$ctx = AccountNotice::booking_context( $id );
				return null !== $ctx
					? trim( $ctx['class_name'] . ' — ' . $ctx['date'], ' —' )
					: __( 'A booking', 'gather-grove-booking' );

			case 'package':
				$package = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT package_id FROM %i WHERE id = %d', DbTables::client_packages(), $id ) );
				return $package > 0 ? html_entity_decode( (string) get_the_title( $package ), ENT_QUOTES ) : __( 'A class pack', 'gather-grove-booking' );

			case 'membership_charge':
				$package = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT package_id FROM %i WHERE id = %d', DbTables::transactions(), $id ) );
				return sprintf(
					/* translators: %s: membership name */
					__( 'A %s membership payment', 'gather-grove-booking' ),
					$package > 0 ? html_entity_decode( (string) get_the_title( $package ), ENT_QUOTES ) : __( 'membership', 'gather-grove-booking' )
				);

			case 'gift_card':
				$code = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT code FROM %i WHERE id = %d', DbTables::gift_cards(), $id ) );
				/* translators: %s: gift card code */
				return '' !== $code ? sprintf( __( 'Gift card %s', 'gather-grove-booking' ), $code ) : __( 'A gift card', 'gather-grove-booking' );

			case 'payment':
				$desc = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT description FROM %i WHERE id = %d', DbTables::transactions(), $id ) );
				return '' !== trim( $desc ) ? $desc : __( 'A payment', 'gather-grove-booking' );
		}

		return sprintf(
			/* translators: %s: Stripe charge id */
			__( 'A payment we can’t match to anything in Booking (charge %s)', 'gather-grove-booking' ),
			'' !== (string) $row->charge_id ? (string) $row->charge_id : (string) $row->payment_intent_id
		);
	}

	/** UTC DB datetime → the studio's date, '' when blank. */
	private static function local_date( string $utc ): string {
		if ( '' === trim( $utc ) ) {
			return '';
		}
		try {
			return DateTimeHelper::to_local( DateTimeHelper::from_db( $utc ), DateTimeHelper::get_site_timezone() )
				->format( (string) SettingsManager::get( 'general.date_format', 'F j, Y' ) );
		} catch ( \Throwable ) {
			return '';
		}
	}
}
