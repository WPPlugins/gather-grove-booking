<?php
/**
 * Studio credit balance service (rule 126).
 *
 * Reads and mutates `gg_clients.studio_credit_balance` under a
 * SELECT … FOR UPDATE transaction so concurrent credits / debits never
 * race. Every mutation writes a paired `gg_transactions` row via
 * TransactionService::log() so the balance has a clean audit trail in
 * the same table that already records purchases, payments, refunds,
 * comps, and promos.
 *
 * Stage 2.A scope (v0.7.43):
 *   - get_balance( int $client_id ): float
 *   - credit( int $client_id, float $amount, string $reason, array $meta ): array
 *   - debit ( int $client_id, float $amount, string $reason, array $meta ): array
 *
 * Stage 2.B will surface the admin UI (Client detail page section +
 * manual credit/debit buttons). Stage 2.C wires balance into the
 * booking flow (pay-with-balance + refund-to-balance). Stage 2.D
 * extends to negative-allowed balances for the "book now, pay later"
 * pattern.
 *
 * Why `gg_clients.studio_credit_balance` and not a separate table:
 * the column has been in the schema since v0.1; ClientsPage already
 * SELECTs and displays it; the history of balance changes already
 * lives in `gg_transactions`. A parallel `gg_client_balances` table
 * would create a two-sources-of-truth problem with the existing UI
 * and complicate every JOIN. The Upgrader provides a SHOW COLUMNS
 * safety migration for installs from before the column existed.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\Logger;

final class BalanceService {

	/**
	 * Returns the current balance for a client. Reads `gg_clients` with
	 * no locking — display-only, do NOT use this to gate spend
	 * decisions (race condition with concurrent debits).
	 *
	 * Returns 0.00 when the client_id doesn't exist or is invalid.
	 */
	public static function get_balance( int $client_id ): float {
		if ( $client_id <= 0 ) {
			return 0.00;
		}

		global $wpdb;
		$balance = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT studio_credit_balance
				 FROM %i
				 WHERE id = %d",
				DbTables::clients(),
				$client_id
			)
		);

		return null === $balance ? 0.00 : (float) $balance;
	}

	/**
	 * Credits a client's balance by the given amount. Always succeeds
	 * unless the row is missing or DB errors. Writes a paired
	 * `balance_credit` transaction row after commit.
	 *
	 * @param int    $client_id gg_clients.id (NEVER a WP user_id, rule 35).
	 * @param float  $amount    Positive credit amount in the site currency.
	 * @param string $reason    Short human-readable reason — surfaced in
	 *                          the transaction `description` column +
	 *                          shown on the Reports transaction log.
	 * @param array  $meta      Optional context (booking_id, refund_id,
	 *                          notes, etc.). Stored on the
	 *                          gg_transactions.meta JSON column.
	 *
	 * @return array{status: string, balance: float, transaction_id: int, message: string}
	 */
	public static function credit(
		int    $client_id,
		float  $amount,
		string $reason = '',
		array  $meta   = []
	): array {
		return self::apply_mutation( $client_id, $amount, 'credit', $reason, $meta );
	}

	/**
	 * Debits a client's balance. Refuses the debit and returns a
	 * structured error when the resulting balance would be negative
	 * AND `$meta['allow_overdraft']` is not truthy.
	 *
	 * Stage 2.D's "book now, pay later" flow will pass
	 * `allow_overdraft => true` for class-level opted-in negative
	 * balances. Every other caller (pay-with-balance at checkout,
	 * admin manual debit) keeps the default — refusing overdrafts is
	 * the safer baseline.
	 *
	 * @param int    $client_id gg_clients.id.
	 * @param float  $amount    Positive amount to subtract.
	 * @param string $reason    Human-readable reason.
	 * @param array  $meta      Optional context. Recognised keys:
	 *                          - allow_overdraft (bool, default false)
	 *                          - booking_id, transaction_id, etc.
	 *
	 * @return array{status: string, balance: float, transaction_id: int, message: string}
	 */
	public static function debit(
		int    $client_id,
		float  $amount,
		string $reason = '',
		array  $meta   = []
	): array {
		return self::apply_mutation( $client_id, $amount, 'debit', $reason, $meta );
	}

	/**
	 * Debits a client's balance INSIDE the caller's existing DB
	 * transaction. Used by `BookingService::create_booking()` when
	 * `payment_method='balance'` so the booking insert + seat increment
	 * + balance debit all roll back together on any failure.
	 *
	 * Contract:
	 *   - Caller MUST have already issued `START TRANSACTION` on the
	 *     same `$wpdb` connection.
	 *   - Does NOT call COMMIT / ROLLBACK — that's the caller's job.
	 *   - Does NOT write the `gg_transactions` audit row — the caller
	 *     must call `BalanceService::log_balance_transaction()` AFTER
	 *     its own COMMIT (rule 7 keeps side effects out of the DB
	 *     transaction). The return shape carries everything needed
	 *     for that follow-up log call.
	 *
	 * On insufficient balance (and `allow_overdraft` not set), returns
	 * status='error' WITHOUT mutating the row — the caller still must
	 * decide whether to ROLLBACK the entire transaction.
	 *
	 * @return array{
	 *   status: string, balance_before: float, balance_after: float,
	 *   amount: float, message: string
	 * }
	 */
	public static function debit_within_tx(
		int   $client_id,
		float $amount,
		array $meta = []
	): array {
		return self::apply_mutation_core( $client_id, $amount, 'debit', $meta );
	}

	/**
	 * Mirror of debit_within_tx() for credits. Used by the refund-to-
	 * balance flow when a refund is being processed inside an existing
	 * transaction.
	 *
	 * Most credit callers don't need this — they're fine using the
	 * public credit() which manages its own transaction. Reserved for
	 * future flows that need atomic credit-alongside-other-DB-changes.
	 */
	public static function credit_within_tx(
		int   $client_id,
		float $amount,
		array $meta = []
	): array {
		return self::apply_mutation_core( $client_id, $amount, 'credit', $meta );
	}

	/**
	 * Writes the `gg_transactions` audit row for a previously-applied
	 * balance mutation. Callers that used `debit_within_tx()` /
	 * `credit_within_tx()` invoke this AFTER their own COMMIT so the
	 * log write can never roll back the balance change (rule 7).
	 *
	 * The `apply_mutation_core()` return value carries everything we
	 * need: balance_before, balance_after, amount.
	 *
	 * @param array $mutation_result Return value from
	 *                               debit_within_tx() or
	 *                               credit_within_tx().
	 * @return int New gg_transactions.id, or 0 on failure.
	 */
	public static function log_balance_transaction(
		int    $client_id,
		array  $mutation_result,
		string $direction,
		string $reason,
		array  $meta = []
	): int {
		if ( 'ok' !== ( $mutation_result['status'] ?? '' ) ) {
			return 0;
		}
		$transaction_id = TransactionService::log(
			'credit' === $direction ? 'balance_credit' : 'balance_debit',
			$client_id,
			(float) $mutation_result['amount'],
			[
				'description'    => '' !== $reason ? $reason : null,
				'booking_id'     => isset( $meta['booking_id'] ) ? (int) $meta['booking_id'] : null,
				'payment_method' => 'balance',
				'meta'           => array_merge(
					[
						'balance_after'  => (float) $mutation_result['balance_after'],
						'balance_before' => (float) $mutation_result['balance_before'],
					],
					array_diff_key( $meta, [ 'allow_overdraft' => true ] )
				),
			]
		);

		// Promo holds: credit that leaves the balance at zero or above has
		// paid whatever this client owed on "book now, pay later" bookings, so
		// a code held on those bookings becomes a real use now.
		if ( 'credit' === $direction && (float) $mutation_result['balance_after'] >= 0 ) {
			PromoCodeService::redeem_held_credit_for_payer( $client_id );
		}

		return $transaction_id;
	}

	/**
	 * Whether paying this booking from studio credit took the payer below
	 * zero — "book now, pay later" (Stage 2.D overdraft). Read from the
	 * booking's own debit row (`balance_after` in its meta), so it answers for
	 * the moment of booking, not today's balance.
	 */
	public static function booking_overdrawn( int $booking_id ): bool {
		global $wpdb;

		if ( $booking_id <= 0 ) {
			return false;
		}

		$metas = (array) $wpdb->get_col(
			$wpdb->prepare(
				"SELECT meta FROM %i WHERE booking_id = %d AND type = 'balance_debit' AND status = 'completed'",
				DbTables::transactions(),
				$booking_id
			)
		);
		foreach ( $metas as $meta ) {
			$decoded = json_decode( (string) $meta, true );
			if ( is_array( $decoded ) && isset( $decoded['balance_after'] ) && (float) $decoded['balance_after'] < 0 ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Studio credit still spent on a booking, per payer — what the ledger says
	 * was debited for it minus what has already come back (1.183.0).
	 *
	 * The ledger, not the booking row, is the source of truth: a split
	 * booking's row records the full price, a household booking may have been
	 * paid from the PARENT's credit, and a refund may already have run. Every
	 * booking-time debit carries the booking id (BookingService step 7b);
	 * every return below does too, so the figure falls to zero once returned.
	 *
	 * Card, invoice or desk money that came back AS credit (`source`
	 * cancel_refund / desk_refund) also carries the booking id, but it is not
	 * this credit being returned and is left out (audit 2026-11 R2-L7):
	 * counting it made a later cancel keep the credit the client had spent.
	 *
	 * @return array<int, float> payer gg_clients.id => amount still spent (> 0 only).
	 */
	public static function spent_on_booking( int $booking_id ): array {
		global $wpdb;

		if ( $booking_id <= 0 ) {
			return [];
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT client_id,
				        SUM( CASE WHEN type = 'balance_debit' THEN amount ELSE -amount END ) AS net
				 FROM %i
				 WHERE booking_id = %d
				   AND type IN ( 'balance_debit', 'balance_credit' )
				   AND status = 'completed'
				   AND COALESCE( JSON_UNQUOTE( JSON_EXTRACT( meta, '$.source' ) ), '' ) NOT IN ( 'cancel_refund', 'desk_refund' )
				 GROUP BY client_id",
				DbTables::transactions(),
				$booking_id
			)
		);

		$spent = [];
		foreach ( (array) $rows as $row ) {
			$net = round( (float) $row->net, 2 );
			if ( $net > 0 && (int) $row->client_id > 0 ) {
				$spent[ (int) $row->client_id ] = $net;
			}
		}
		return $spent;
	}

	/**
	 * Whether the ledger recorded a credit debit for this booking at all. False
	 * for bookings written before the audit trail, or by hand (imports, tests):
	 * for those "nothing still spent" means "never recorded", not "returned",
	 * and callers fall back to the booking row (1.183.0).
	 */
	public static function booking_has_credit_ledger( int $booking_id ): bool {
		global $wpdb;

		if ( $booking_id <= 0 ) {
			return false;
		}

		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM %i WHERE booking_id = %d AND type = 'balance_debit' LIMIT 1",
				DbTables::transactions(),
				$booking_id
			)
		);
	}

	/**
	 * Returns a booking's studio credit to whoever paid it (1.183.0). Safe to
	 * call more than once, and from any path — cancel, studio cancel, reject,
	 * admin refund: it only ever returns what spent_on_booking() still shows.
	 *
	 * @return array{amount: float, transaction_ids: int[]}
	 */
	public static function return_booking_credit( int $booking_id, string $reason ): array {
		$returned = [ 'amount' => 0.0, 'transaction_ids' => [] ];

		foreach ( self::spent_on_booking( $booking_id ) as $client_id => $amount ) {
			$result = self::credit( $client_id, $amount, $reason, [ 'booking_id' => $booking_id ] );
			if ( 'ok' === ( $result['status'] ?? '' ) ) {
				$returned['amount']           += $amount;
				$returned['transaction_ids'][] = (int) ( $result['transaction_id'] ?? 0 );
			} else {
				Logger::error( 'return_booking_credit: credit failed', [
					'booking_id' => $booking_id,
					'client_id'  => $client_id,
					'amount'     => $amount,
					'message'    => $result['message'] ?? '',
				] );
			}
		}

		$returned['amount'] = round( $returned['amount'], 2 );
		return $returned;
	}

	/**
	 * Returns a SHARE of a booking's studio credit — a late cancel under a
	 * late-cancel fee (rule 184): the studio keeps the fee, the rest goes back
	 * to whoever paid. Idempotent: per payer it returns at most
	 * share × debited − already returned.
	 *
	 * @param float $fraction 0–1, the share that comes back.
	 *
	 * @return array{amount: float, transaction_ids: int[]}
	 */
	public static function return_booking_credit_share( int $booking_id, float $fraction, string $reason ): array {
		global $wpdb;

		$returned = [ 'amount' => 0.0, 'transaction_ids' => [] ];
		$fraction = max( 0.0, min( 1.0, $fraction ) );
		if ( $booking_id <= 0 || $fraction <= 0.0 ) {
			return $returned;
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT client_id,
				        SUM( CASE WHEN type = 'balance_debit' THEN amount ELSE 0 END ) AS debited,
				        SUM( CASE WHEN type = 'balance_credit' THEN amount ELSE 0 END ) AS credited
				 FROM %i
				 WHERE booking_id = %d
				   AND type IN ( 'balance_debit', 'balance_credit' )
				   AND status = 'completed'
				   AND COALESCE( JSON_UNQUOTE( JSON_EXTRACT( meta, '$.source' ) ), '' ) NOT IN ( 'cancel_refund', 'desk_refund' )
				 GROUP BY client_id",
				DbTables::transactions(),
				$booking_id
			)
		);

		foreach ( (array) $rows as $row ) {
			$client_id = (int) $row->client_id;
			$amount    = round( round( (float) $row->debited * $fraction, 2 ) - (float) $row->credited, 2 );
			if ( $client_id <= 0 || $amount <= 0 ) {
				continue;
			}
			$result = self::credit( $client_id, $amount, $reason, [ 'booking_id' => $booking_id, 'source' => 'late_cancel_share' ] );
			if ( 'ok' === ( $result['status'] ?? '' ) ) {
				$returned['amount']           += $amount;
				$returned['transaction_ids'][] = (int) ( $result['transaction_id'] ?? 0 );
			} else {
				Logger::error( 'return_booking_credit_share: credit failed', [
					'booking_id' => $booking_id,
					'client_id'  => $client_id,
					'amount'     => $amount,
					'message'    => $result['message'] ?? '',
				] );
			}
		}

		$returned['amount'] = round( $returned['amount'], 2 );
		return $returned;
	}

	// -------------------------------------------------------------------------
	// Internals
	// -------------------------------------------------------------------------

	/**
	 * Public-facing wrapper that manages its own transaction + audit
	 * log. Calls apply_mutation_core() between START TRANSACTION and
	 * COMMIT, then logs the gg_transactions row post-commit.
	 *
	 * @param string $direction 'credit' | 'debit'.
	 */
	private static function apply_mutation(
		int    $client_id,
		float  $amount,
		string $direction,
		string $reason,
		array  $meta
	): array {
		global $wpdb;

		$wpdb->query( 'START TRANSACTION' );

		try {
			$result = self::apply_mutation_core( $client_id, $amount, $direction, $meta );

			if ( 'ok' !== $result['status'] ) {
				$wpdb->query( 'ROLLBACK' );
				return [
					'status'         => 'error',
					'balance'        => (float) $result['balance_before'],
					'transaction_id' => 0,
					'message'        => (string) $result['message'],
				];
			}

			$wpdb->query( 'COMMIT' );

		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );
			Logger::error( 'BalanceService: transaction failed', [
				'client_id' => $client_id,
				'direction' => $direction,
				'error'     => $e->getMessage(),
			] );
			return self::error_result( __( 'Unexpected error updating balance.', 'gather-grove-booking' ) );
		}

		$transaction_id = self::log_balance_transaction( $client_id, $result, $direction, $reason, $meta );

		return [
			'status'         => 'ok',
			'balance'        => (float) $result['balance_after'],
			'transaction_id' => $transaction_id,
			'message'        => 'credit' === $direction
				? __( 'Balance credited.', 'gather-grove-booking' )
				: __( 'Balance debited.', 'gather-grove-booking' ),
		];
	}

	/**
	 * Core SELECT … FOR UPDATE → UPDATE primitive. Assumes caller is
	 * already inside an open transaction. Does NOT issue COMMIT or
	 * ROLLBACK. Returns the raw before/after state — the wrapper
	 * (apply_mutation) or in-transaction caller (BookingService)
	 * handles transaction control + audit logging.
	 *
	 * @return array{
	 *   status: string, balance_before: float, balance_after: float,
	 *   amount: float, message: string
	 * }
	 */
	private static function apply_mutation_core(
		int    $client_id,
		float  $amount,
		string $direction,
		array  $meta
	): array {
		global $wpdb;

		if ( $client_id <= 0 ) {
			return self::core_error( __( 'Invalid client ID.', 'gather-grove-booking' ) );
		}
		if ( $amount <= 0 ) {
			return self::core_error( __( 'Amount must be a positive number.', 'gather-grove-booking' ) );
		}
		$amount = round( $amount, 2 );

		$allow_overdraft = ! empty( $meta['allow_overdraft'] );

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, studio_credit_balance
				 FROM %i
				 WHERE id = %d
				 FOR UPDATE",
				DbTables::clients(),
				$client_id
			)
		);

		if ( null === $row ) {
			return self::core_error( __( 'Client not found.', 'gather-grove-booking' ) );
		}

		$current = (float) $row->studio_credit_balance;
		$delta   = 'credit' === $direction ? $amount : -$amount;
		$new     = round( $current + $delta, 2 );

		if ( 'debit' === $direction && ! $allow_overdraft && $new < 0 ) {
			return [
				'status'         => 'error',
				'balance_before' => $current,
				'balance_after'  => $current,
				'amount'         => $amount,
				'message'        => __( 'Insufficient balance.', 'gather-grove-booking' ),
			];
		}

		$updated = $wpdb->update(
			DbTables::clients(),
			[
				'studio_credit_balance' => $new,
				'updated_at'            => current_time( 'mysql', true ),
			],
			[ 'id' => $client_id ],
			[ '%f', '%s' ],
			[ '%d' ]
		);

		if ( false === $updated ) {
			Logger::error( 'BalanceService: UPDATE failed', [
				'client_id' => $client_id,
				'direction' => $direction,
				'amount'    => $amount,
				'db_error'  => $wpdb->last_error,
			] );
			return self::core_error( __( 'Database error updating balance.', 'gather-grove-booking' ) );
		}

		return [
			'status'         => 'ok',
			'balance_before' => $current,
			'balance_after'  => $new,
			'amount'         => $amount,
			'message'        => '',
		];
	}

	private static function core_error( string $message ): array {
		return [
			'status'         => 'error',
			'balance_before' => 0.00,
			'balance_after'  => 0.00,
			'amount'         => 0.00,
			'message'        => $message,
		];
	}

	private static function error_result( string $message ): array {
		return [
			'status'         => 'error',
			'balance'        => 0.00,
			'transaction_id' => 0,
			'message'        => $message,
		];
	}
}
