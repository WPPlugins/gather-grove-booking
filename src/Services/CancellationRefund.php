<?php
/**
 * Money back when a booking is cancelled in good time (1.184.0, rule 162).
 *
 * "Nobody should pay for something they did not get." Before 1.184.0 a
 * cancel never moved card money: packs, session credits and studio credit
 * came back (1.183.0), but a card-paid drop-in stayed paid until someone
 * pressed Refund by hand. Now:
 *
 *   - STUDIO cancels the session  → the card payment goes back to the card,
 *     always. The client did nothing and got nothing.
 *   - CLIENT (or staff for them) cancels before the cancellation window →
 *     the card payment comes back as the booking's refund terms say
 *     (RefundTerms, rule 184): studio credit (default), the card, or the
 *     client's pick.
 *   - Inside the window it is a LATE cancel (rule 156): nothing comes back —
 *     unless the terms keep only a late-cancel fee, when a client's own late
 *     cancel gets (100 − fee)% back (`refund( …, $fraction )`).
 *
 * A booking (or added seat) paid by a PAID invoice is money too (rule 184):
 * the same destinations, the same window. To the card = a refund of its
 * share on the PaymentIntent that paid the invoice
 * (InvoiceService::payment_intent_for()); the invoice_payment row gives up
 * exactly that share (carve()). An UNPAID invoice is voided / re-billed by
 * restore_entitlements() instead — nothing was paid, nothing comes back.
 *
 * Only the CARD / INVOICE part is handled here. Studio-credit parts, pack
 * sessions and session credits are returned by
 * BookingService::restore_entitlements().
 *
 * Bookkeeping mirrors the admin Refund button:
 *   - to the card: Stripe refund, the original booking_payment row flips to
 *     `refunded` (drops out of revenue), a negative `refund` row is logged.
 *   - to credit: the studio keeps the money as prepaid credit, so the sale
 *     stays revenue and only a `balance_credit` row is written (rule 126 —
 *     credit spent later is never revenue again).
 * Either way the booking's payment_status becomes `refunded`, which is what
 * makes every path idempotent (the admin button then says "already refunded").
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Payments\PaymentManager;
use GatherGrove\Booking\Utilities\CurrencyHelper;
use GatherGrove\Booking\Utilities\Logger;

final class CancellationRefund {

	public const TO_CARD   = 'card';
	public const TO_CREDIT = 'credit';

	/**
	 * Payment statuses that still hold money which can go back. A part
	 * refund leaves the rest refundable (audit 2026-11 R2-M9).
	 */
	public const HOLDING_STATUSES = [ 'completed', 'paid', 'partially_refunded' ];

	/**
	 * Result of the most recent refund() in this request — read by the
	 * client cancel endpoint to tell the client where their money went.
	 *
	 * @var array{status:string, amount:float, destination:string, message:string}|null
	 */
	public static ?array $last = null;

	/**
	 * Where a client's on-time cancel sends a card payment — the booking's
	 * refund terms (RefundTerms, rule 184). Under "client's choice" the
	 * client's pick wins; no pick = studio credit. No booking = the studio's
	 * terms.
	 *
	 * @param object|null $booking       Booking row (its session's class decides).
	 * @param string|null $client_choice 'credit' | 'card' | null.
	 */
	public static function client_cancel_destination( ?object $booking = null, ?string $client_choice = null ): string {
		$terms = null !== $booking ? RefundTerms::for_booking( $booking ) : RefundTerms::studio();
		return RefundTerms::destination( $terms, $client_choice );
	}

	/** The cancellation window in hours (0 = cancel any time) — the booking's terms, else the studio's. */
	public static function window_hours( ?object $booking = null ): int {
		$terms = null !== $booking ? RefundTerms::for_booking( $booking ) : RefundTerms::studio();
		return (int) $terms['window_hours'];
	}

	/**
	 * Whether cancelling this booking now is a LATE cancel — the session starts
	 * within the cancellation window. A window of 0 never makes one late.
	 *
	 * @param string $start_datetime_utc Session start, 'Y-m-d H:i:s' UTC.
	 * @param int    $class_id           The class (its own terms, rule 184); 0 = the studio's.
	 */
	public static function is_inside_window( string $start_datetime_utc, ?int $now = null, int $class_id = 0 ): bool {
		return RefundTerms::is_late( RefundTerms::for_class( $class_id ), $start_datetime_utc, $now );
	}

	/**
	 * The card payment still sitting on a booking: its completed
	 * booking_payment row (amount, Stripe id, payer). Null when there is none
	 * — packs, credit-only, comps, free, unpaid, or already refunded.
	 */
	public static function card_payment( object $booking ): ?object {
		global $wpdb;

		$method = (string) ( $booking->payment_method ?? '' );
		$status = (string) ( $booking->payment_status ?? '' );
		if ( ! in_array( $method, [ 'stripe', 'balance_and_card' ], true )
			|| ! in_array( $status, self::HOLDING_STATUSES, true )
		) {
			return null;
		}

		$txn = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i
				 WHERE booking_id = %d
				   AND type = 'booking_payment'
				   AND status = 'completed'
				 ORDER BY id DESC LIMIT 1",
				DbTables::transactions(),
				(int) $booking->id
			)
		);
		if ( ! $txn || (float) $txn->amount <= 0 ) {
			return null;
		}

		// Part of it already went back (audit 2026-11 R2-M9): what is left is
		// the row minus anything returned without the row being carved.
		if ( 'partially_refunded' === $status ) {
			$txn->amount = number_format( round( (float) $txn->amount - self::returned_off_ledger_row( (int) $booking->id, (int) $txn->id ), 2 ), 2, '.', '' );
			if ( (float) $txn->amount <= 0 ) {
				return null;
			}
		}

		$stripe_id = (string) ( $txn->stripe_id ?? '' );
		if ( '' === $stripe_id ) {
			$stripe_id = (string) ( $booking->transaction_id ?? '' );
		}
		$txn->refund_stripe_id = str_starts_with( $stripe_id, 'pi_' ) || str_starts_with( $stripe_id, 'ch_' ) ? $stripe_id : '';

		return $txn;
	}

	/**
	 * The paid INVOICE behind a booking (rule 184): an admin "Book + Send
	 * Invoice" booking, or a seat added and paid by invoice (rule 182). The
	 * booking's share is its `amount_paid` — a whole booking's invoice, or one
	 * seat's share of its add's invoice — capped by what is left of the
	 * invoice after earlier refunds, so seats on one invoice can never return
	 * more than it collected. Null when the booking was not paid by a paid
	 * invoice (unpaid invoices are voided / re-billed instead), or nothing is
	 * left.
	 *
	 * @return object|null {kind:'invoice', amount, invoice_id, client_id (payer), id (invoice_payment row, 0 = none), payment_method}
	 */
	public static function invoice_payment( object $booking ): ?object {
		$method = (string) ( $booking->payment_method ?? '' );
		$status = (string) ( $booking->payment_status ?? '' );
		$ref    = (string) ( $booking->transaction_id ?? '' );
		if ( 'invoice' !== $method || ! in_array( $status, self::HOLDING_STATUSES, true ) || ! str_starts_with( $ref, 'invoice_' ) ) {
			return null;
		}

		$invoice_id = absint( substr( $ref, 8 ) );
		$invoice    = $invoice_id > 0 ? \GatherGrove\Booking\Models\Invoice::find( $invoice_id ) : null;
		if ( null === $invoice || \GatherGrove\Booking\PostTypes\InvoicePostType::STATUS_PAID !== (string) $invoice->post_status ) {
			return null;
		}

		$amount = round( (float) ( $booking->amount_paid ?? 0 ), 2 );
		if ( 'partially_refunded' === $status ) {
			$amount = round( $amount - self::returned_on_booking( (int) $booking->id ), 2 );
		}
		$left   = round( (float) $invoice->gg_invoice_amount - self::invoice_returned( $invoice_id ), 2 );
		$amount = min( $amount, $left );
		if ( $amount <= 0 ) {
			return null;
		}

		$payer = (int) $invoice->gg_invoice_client_id > 0 ? ClientService::get_or_create( (int) $invoice->gg_invoice_client_id ) : 0;

		return (object) [
			'kind'           => 'invoice',
			'amount'         => $amount,
			'invoice_id'     => $invoice_id,
			'client_id'      => $payer > 0 ? $payer : (int) ( $booking->client_id ?? 0 ),
			'id'             => self::invoice_payment_row( $invoice_id, (string) $invoice->gg_invoice_stripe_link_id ),
			'payment_method' => 'invoice',
		];
	}

	/**
	 * What has already gone back from one invoice — card refunds and
	 * credit returns made by this class, from the ledger (meta.invoice_id).
	 */
	public static function invoice_returned( int $invoice_id ): float {
		global $wpdb;

		if ( $invoice_id <= 0 ) {
			return 0.0;
		}

		return round( (float) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE( SUM( ABS( amount ) ), 0 ) FROM %i
				 WHERE status = 'completed'
				   AND type IN ( 'refund', 'balance_credit' )
				   AND JSON_UNQUOTE( JSON_EXTRACT( meta, '$.invoice_id' ) ) = %s
				   AND JSON_UNQUOTE( JSON_EXTRACT( meta, '$.source' ) ) = 'cancel_refund'",
				DbTables::transactions(),
				(string) $invoice_id
			)
		), 2 );
	}

	/** The invoice's completed `invoice_payment` ledger row (0 when none). */
	private static function invoice_payment_row( int $invoice_id, string $link_id ): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM %i
				 WHERE type = 'invoice_payment'
				   AND status = 'completed'
				   AND amount > 0
				   AND ( JSON_UNQUOTE( JSON_EXTRACT( meta, '$.invoice_id' ) ) = %s OR ( %s <> '' AND stripe_id = %s ) )
				 ORDER BY id ASC LIMIT 1",
				DbTables::transactions(),
				(string) $invoice_id,
				$link_id,
				$link_id
			)
		);
	}

	/**
	 * Sends a cancelled booking's money back — to the card (the card that
	 * paid, or the card that paid its invoice) or to studio credit. Call
	 * AFTER the booking is retired (post-commit, rule 7).
	 *
	 * @param object $booking     Booking row (as read before the status flip is fine).
	 * @param string $destination self::TO_CARD | self::TO_CREDIT.
	 * @param string $reason      Ledger / audit text.
	 * @param float  $fraction    Share of the payment to return (rule 184): 1.0
	 *                            = all of it; a late cancel under a late-cancel
	 *                            fee returns (100 − fee) / 100 and the booking
	 *                            is marked `partially_refunded`.
	 * @param array  $meta        Extra ledger meta (rule 187: a staff late
	 *                            cancel's `late_cancel_money` + `chosen_by`).
	 *
	 * @return array{status:string, amount:float, destination:string, message:string, desk_left?:float}
	 *         status: 'refunded' | 'credited' | 'none' | 'error'. `desk_left`
	 *         (on a refund that ran) is money taken at the desk on the same
	 *         booking that did not go back with it: staff hand that back.
	 */
	public static function refund( object $booking, string $destination, string $reason, float $fraction = 1.0, array $meta = [] ): array {
		global $wpdb;

		$booking_id = (int) ( $booking->id ?? 0 );
		$none       = [ 'status' => 'none', 'amount' => 0.0, 'destination' => $destination, 'message' => '' ];
		self::$last = $none;
		$fraction   = max( 0.0, min( 1.0, $fraction ) );
		if ( $booking_id <= 0 || $fraction <= 0.0 ) {
			return $none;
		}
		$partial = $fraction < 1.0;

		// Re-read the live payment status: another path (the admin Refund
		// button, a second cancel) may have refunded since the row was read.
		$live = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, payment_method, payment_status, transaction_id, client_id, amount_paid FROM %i WHERE id = %d',
				DbTables::bookings(),
				$booking_id
			)
		);
		if ( ! $live ) {
			return $none;
		}

		$txn = self::card_payment( $live ) ?? self::invoice_payment( $live );
		if ( null === $txn ) {
			return $none;
		}
		$is_invoice = 'invoice' === ( $txn->kind ?? '' );

		$amount   = round( (float) $txn->amount * $fraction, 2 );
		$payer_id = (int) ( $txn->client_id ?: $live->client_id );
		if ( $amount <= 0 ) {
			return $none;
		}

		// Claim the refund first (conditional flip) so two paths racing to
		// refund the same booking cannot both move money.
		// Money taken at the desk on top of the card (a deposit settled in
		// cash, audit 2026-11 R2-M10) does not go back with the card: the
		// booking stays part refunded until staff hand that back.
		$desk_left = $is_invoice ? 0.0 : self::desk_money_left( $booking_id );
		$target    = $partial || $desk_left > 0 ? 'partially_refunded' : 'refunded';
		if ( ! self::claim( $booking_id, (string) $live->payment_status, $target ) ) {
			return $none;
		}

		$ledger_meta = array_merge( $meta, $is_invoice ? [ 'invoice_id' => (int) $txn->invoice_id, 'source' => 'cancel_refund' ] : [] );

		if ( self::TO_CREDIT === $destination && $payer_id > 0 ) {
			$credited = BalanceService::credit(
				$payer_id,
				$amount,
				$reason,
				array_merge( [ 'booking_id' => $booking_id, 'source' => 'cancel_refund' ], $ledger_meta )
			);
			if ( 'ok' !== ( $credited['status'] ?? '' ) ) {
				self::unclaim( $booking_id, (string) $live->payment_status );
				Logger::error( 'CancellationRefund: credit failed — payment left in place', [ 'booking_id' => $booking_id, 'message' => $credited['message'] ?? '' ] );
				return self::$last = [ 'status' => 'error', 'amount' => 0.0, 'destination' => $destination, 'message' => (string) ( $credited['message'] ?? '' ) ];
			}
			if ( ! $partial ) {
				PromoCodeService::release_for_booking( $booking_id );
			}
			if ( $is_invoice ) {
				self::note_invoice_refund( (int) $txn->invoice_id, $amount, self::TO_CREDIT );
			}
			return self::$last = [
				'status'      => 'credited',
				'amount'      => $amount,
				'destination' => self::TO_CREDIT,
				'desk_left'   => $desk_left,
				'message'     => sprintf(
					/* translators: %s: amount returned as studio credit */
					__( '%s returned to your studio credit.', 'gather-grove-booking' ),
					CurrencyHelper::format( $amount )
				),
			];
		}

		// To the card. An invoice was paid through a Stripe Payment Link: its
		// PaymentIntent is recorded when it is paid (or looked up once).
		$stripe_id = $is_invoice ? InvoiceService::payment_intent_for( (int) $txn->invoice_id ) : (string) $txn->refund_stripe_id;
		$gateway   = PaymentManager::get_active();
		if ( '' === $stripe_id || null === $gateway ) {
			self::unclaim( $booking_id, (string) $live->payment_status );
			Logger::error( 'CancellationRefund: no card payment to refund — needs a manual refund', [ 'booking_id' => $booking_id, 'invoice_id' => $is_invoice ? (int) $txn->invoice_id : 0 ] );
			return self::$last = [ 'status' => 'error', 'amount' => 0.0, 'destination' => self::TO_CARD, 'message' => '' ];
		}

		$result = $gateway->refund_payment( $stripe_id, $amount );
		if ( empty( $result['success'] ) ) {
			self::unclaim( $booking_id, (string) $live->payment_status );
			Logger::error( 'CancellationRefund: card refund FAILED — manual refund required', [
				'booking_id' => $booking_id,
				'amount'     => $amount,
				'error'      => $result['error'] ?? '',
			] );
			return self::$last = [ 'status' => 'error', 'amount' => 0.0, 'destination' => self::TO_CARD, 'message' => (string) ( $result['error'] ?? '' ) ];
		}

		// Mirror the admin Refund button: the refunded money leaves revenue,
		// and the refund is on the ledger with the ORIGINAL payment method. A
		// whole payment's row flips; a part (one seat of an invoice, a late
		// cancel's refund after its fee) is carved off the row.
		if ( (int) $txn->id > 0 ) {
			self::carve( (int) $txn->id, $amount );
		}
		TransactionService::log(
			'refund',
			$payer_id,
			-$amount,
			[
				'booking_id'     => $booking_id,
				'stripe_id'      => (string) ( $result['refund_id'] ?? '' ),
				'payment_method' => (string) $live->payment_method,
				'status'         => 'completed',
				'description'    => $reason,
				'meta'           => [] !== $ledger_meta ? $ledger_meta : null,
			]
		);
		if ( ! $partial ) {
			PromoCodeService::release_for_booking( $booking_id );
		}
		if ( $is_invoice ) {
			self::note_invoice_refund( (int) $txn->invoice_id, $amount, self::TO_CARD );
		}

		return self::$last = [
			'status'      => 'refunded',
			'amount'      => $amount,
			'destination' => self::TO_CARD,
			'desk_left'   => $desk_left,
			'message'     => sprintf(
				/* translators: %s: amount refunded to the card */
				__( '%s refunded to your card (it can take 5–10 business days to appear).', 'gather-grove-booking' ),
				CurrencyHelper::format( $amount )
			),
		];
	}

	/**
	 * Takes $amount out of an invoice's invoice_payment row (rule 184) — used
	 * by the invoiced-course cancel (EnrollmentService::cancel_enrollment()),
	 * which refunds against the invoice's PaymentIntent itself.
	 */
	public static function carve_invoice_payment( int $invoice_id, float $amount ): void {
		$row = self::invoice_payment_row( $invoice_id, (string) get_post_meta( $invoice_id, 'gg_invoice_stripe_link_id', true ) );
		if ( $row > 0 && $amount > 0 ) {
			self::carve( $row, round( $amount, 2 ) );
			self::note_invoice_refund( $invoice_id, round( $amount, 2 ), self::TO_CARD );
		}
	}

	/**
	 * Takes $amount out of one revenue row (see carve()) — for the other
	 * refund paths that return part of a payment: a part refund of a pack or
	 * membership charge (PurchaseRefund), money handed back at the desk
	 * (DeskRefund).
	 */
	public static function carve_payment( int $txn_id, float $amount ): void {
		if ( $txn_id > 0 && $amount > 0 ) {
			self::carve( $txn_id, round( $amount, 2 ) );
		}
	}

	/**
	 * Takes $amount out of a revenue row: the whole row flips to `refunded`
	 * (as the card path always did); a part is carved off — the row keeps
	 * the rest and a sibling `refunded` row of the same type, date and
	 * payment holds the part, so revenue drops by exactly what went back and
	 * the two rows still add up to what was collected.
	 */
	private static function carve( int $txn_id, float $amount ): void {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', DbTables::transactions(), $txn_id ) );
		if ( ! $row || 'completed' !== (string) $row->status ) {
			return;
		}

		if ( ! self::reserve_part( $txn_id, $amount ) ) {
			// The part is (all of) what is left — flip the row itself.
			$wpdb->update( DbTables::transactions(), [ 'status' => 'refunded' ], [ 'id' => $txn_id ], [ '%s' ], [ '%d' ] );
			return;
		}

		self::log_carved_part( $row, $amount );
	}

	/**
	 * The atomic half of a carve: takes $amount off a completed revenue row
	 * only while MORE than $amount is left on it. True = this call took it —
	 * which makes it a claim: two refunds racing for the same money cannot
	 * both take it (PurchaseRefund reserves BEFORE it calls Stripe, and gives
	 * the part back with release_part() if the refund fails).
	 */
	public static function reserve_part( int $txn_id, float $amount ): bool {
		global $wpdb;

		return 1 === (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET amount = ROUND( amount - %f, 2 ) WHERE id = %d AND status = 'completed' AND amount > %f + 0.004",
				DbTables::transactions(),
				$amount,
				$txn_id,
				$amount
			)
		);
	}

	/** Undoes reserve_part() when the refund it held the money for failed. */
	public static function release_part( int $txn_id, float $amount ): void {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET amount = ROUND( amount + %f, 2 ) WHERE id = %d',
				DbTables::transactions(),
				$amount,
				$txn_id
			)
		);
	}

	/**
	 * The other half of a carve: the sibling `refunded` row that holds the
	 * part, so the two rows still add up to what was collected.
	 *
	 * @param object $row The revenue row as it was read before the part came off.
	 */
	public static function log_carved_part( object $row, float $amount ): void {
		TransactionService::log(
			(string) $row->type,
			(int) $row->client_id,
			$amount,
			[
				'status'         => 'refunded',
				'currency'       => (string) $row->currency,
				'is_demo'        => (int) $row->is_demo,
				'booking_id'     => null !== $row->booking_id ? (int) $row->booking_id : null,
				// A pack or membership row keeps its link, so the part stays
				// with what it was paid for.
				'client_package_id' => ! empty( $row->client_package_id ) ? (int) $row->client_package_id : null,
				'payment_method' => null !== $row->payment_method ? (string) $row->payment_method : null,
				'stripe_id'      => null !== $row->stripe_id ? (string) $row->stripe_id : null,
				// The part stays findable by the payment it came from (rule 213).
				'stripe_payment_intent_id' => (string) ( $row->stripe_payment_intent_id ?? '' ),
				'description'    => sprintf(
					/* translators: %s: the original ledger description */
					__( '%s — part refunded', 'gather-grove-booking' ),
					(string) $row->description
				),
				'meta'           => [ 'carved_from' => (int) $row->id ],
				'created_at'     => (string) $row->created_at,
			]
		);
	}

	/** Records on the invoice what has gone back (the admin Invoices screen shows it). */
	private static function note_invoice_refund( int $invoice_id, float $amount, string $destination ): void {
		$total = round( (float) get_post_meta( $invoice_id, 'gg_invoice_refunded_amount', true ) + $amount, 2 );
		update_post_meta( $invoice_id, 'gg_invoice_refunded_amount', number_format( $total, 2, '.', '' ) );
		update_post_meta( $invoice_id, 'gg_invoice_refunded_to', $destination );
	}

	/**
	 * One answer for several refund() results — a booking whose added seats
	 * (rule 182) each returned their own share. Amounts add up per
	 * destination; the message names the total. A card part wins the status
	 * when both moved (the client must know a card refund is coming); an
	 * error anywhere is reported as an error.
	 *
	 * @param list<array{status:string, amount:float, destination:string, message:string}> $results
	 *
	 * @return array{status:string, amount:float, destination:string, message:string}
	 */
	public static function combine( array $results ): array {
		$card      = 0.0;
		$credit    = 0.0;
		$error     = null;
		$desk_left = 0.0;
		foreach ( $results as $r ) {
			$status     = (string) ( $r['status'] ?? 'none' );
			$desk_left += (float) ( $r['desk_left'] ?? 0 );
			if ( 'refunded' === $status ) {
				$card += (float) $r['amount'];
			} elseif ( 'credited' === $status ) {
				$credit += (float) $r['amount'];
			} elseif ( 'error' === $status ) {
				$error = $r;
			}
		}

		$parts = [];
		if ( $card > 0 ) {
			$parts[] = sprintf(
				/* translators: %s: amount refunded to the card */
				__( '%s refunded to your card (it can take 5–10 business days to appear).', 'gather-grove-booking' ),
				CurrencyHelper::format( $card )
			);
		}
		if ( $credit > 0 ) {
			$parts[] = sprintf(
				/* translators: %s: amount returned as studio credit */
				__( '%s returned to your studio credit.', 'gather-grove-booking' ),
				CurrencyHelper::format( $credit )
			);
		}

		if ( null !== $error ) {
			return [
				'status'      => 'error',
				'amount'      => round( $card + $credit, 2 ),
				'destination' => (string) ( $error['destination'] ?? self::TO_CARD ),
				'message'     => implode( ' ', $parts ),
			];
		}
		if ( [] === $parts ) {
			return [ 'status' => 'none', 'amount' => 0.0, 'destination' => self::client_cancel_destination(), 'message' => '' ];
		}

		return [
			'status'      => $card > 0 ? 'refunded' : 'credited',
			'amount'      => round( $card + $credit, 2 ),
			'desk_left'   => round( $desk_left, 2 ),
			'destination' => $card > 0 ? self::TO_CARD : self::TO_CREDIT,
			'message'     => implode( ' ', $parts ),
		];
	}

	/**
	 * The money a client cancel could return on this booking: its card or
	 * paid-invoice payment plus the card / invoice money on seats added to it
	 * (rule 182). 0 when there is none (packs, credit, comps, unpaid).
	 */
	public static function refundable_amount( object $booking ): float {
		$txn = self::card_payment( $booking ) ?? self::invoice_payment( $booking );
		return round( ( null !== $txn ? (float) $txn->amount : 0.0 ) + self::added_seats_card_total( (int) ( $booking->id ?? 0 ) ), 2 );
	}

	/**
	 * Does cancelling this booking now ask the client where their money goes
	 * (rule 184, "client's choice" terms)? Only when money would come back.
	 */
	public static function offers_choice( object $booking ): bool {
		$terms = RefundTerms::for_booking( $booking );
		if ( RefundTerms::CHOICE !== $terms['refund_to'] ) {
			return false;
		}
		if ( RefundTerms::is_late( $terms, (string) ( $booking->start_datetime ?? '' ) ) && ! RefundTerms::late_refunds( $terms ) ) {
			return false;
		}
		return self::refundable_amount( $booking ) > 0;
	}

	/**
	 * What a client sees before they cancel — the confirm prompt on My
	 * Account. Says honestly whether this is a late cancel and where their
	 * money or session goes, under the booking's own refund terms (rule 184).
	 *
	 * @param object $booking Row with payment_method, payment_status, id, and
	 *                        start_datetime (UTC) and session_id of its session.
	 */
	public static function confirm_message( object $booking ): string {
		$terms  = RefundTerms::for_booking( $booking );
		$amount = self::refundable_amount( $booking );

		if ( RefundTerms::is_late( $terms, (string) ( $booking->start_datetime ?? '' ) ) ) {
			if ( RefundTerms::late_refunds( $terms ) && $amount > 0 ) {
				return sprintf(
					/* translators: 1: cancellation window in hours, 2: late-cancel fee percent, 3: amount that comes back */
					__( 'This class starts within %1$d hours, so cancelling now is a late cancel: the studio keeps a %2$d%% late-cancel fee and %3$s comes back. A class-pack session is still used. Cancel anyway?', 'gather-grove-booking' ),
					(int) $terms['window_hours'],
					(int) $terms['late_fee_percent'],
					CurrencyHelper::format( round( $amount * RefundTerms::fraction( $terms, true ), 2 ) )
				);
			}
			return sprintf(
				/* translators: %d: cancellation window in hours */
				__( 'This class starts within %d hours, so cancelling now is a late cancel: nothing is refunded and a class-pack session is still used. Cancel anyway?', 'gather-grove-booking' ),
				(int) $terms['window_hours']
			);
		}

		if ( $amount > 0 ) {
			if ( RefundTerms::CHOICE === $terms['refund_to'] ) {
				return sprintf(
					/* translators: %s: amount */
					__( 'Cancel this booking? Your %s comes back — choose studio credit or a refund to your card.', 'gather-grove-booking' ),
					CurrencyHelper::format( $amount )
				);
			}
			return self::TO_CARD === RefundTerms::destination( $terms )
				? sprintf(
					/* translators: %s: amount */
					__( 'Cancel this booking? Your %s will be refunded to your card.', 'gather-grove-booking' ),
					CurrencyHelper::format( $amount )
				)
				: sprintf(
					/* translators: %s: amount */
					__( 'Cancel this booking? Your %s will be returned as studio credit for your next class.', 'gather-grove-booking' ),
					CurrencyHelper::format( $amount )
				);
		}

		return __( 'Cancel this booking? Any class-pack session or studio credit you used will be returned.', 'gather-grove-booking' );
	}

	/**
	 * What actually happened to a cancelled booking's money, from the records
	 * (so an email sent later from the queue still tells the truth):
	 * 'card' (a refund row), 'credit' (a cancel_refund credit), or '' (nothing
	 * moved — a late cancel, a pack or credit booking, or a manual decision).
	 *
	 * @return array{kind:string, amount:float}
	 */
	public static function outcome_for_booking( int $booking_id ): array {
		global $wpdb;

		$none = [ 'kind' => '', 'amount' => 0.0 ];
		if ( $booking_id <= 0 ) {
			return $none;
		}

		// The booking and the seats added to it later (rule 182), which carry
		// their own payments: the email about a cancelled booking states the
		// whole booking's money. Original guest seats hold none, so they add 0.
		$refund = (float) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE( SUM( amount ), 0 ) FROM %i
				 WHERE type = 'refund' AND status = 'completed'
				   AND ( booking_id = %d OR booking_id IN ( SELECT id FROM %i WHERE parent_booking_id = %d ) )",
				DbTables::transactions(),
				$booking_id,
				DbTables::bookings(),
				$booking_id
			)
		);
		if ( $refund < 0 ) {
			return [ 'kind' => self::TO_CARD, 'amount' => round( abs( $refund ), 2 ) ];
		}

		$credit = (float) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE( SUM( amount ), 0 ) FROM %i
				 WHERE type = 'balance_credit' AND status = 'completed'
				   AND ( booking_id = %d OR booking_id IN ( SELECT id FROM %i WHERE parent_booking_id = %d ) )
				   AND JSON_UNQUOTE( JSON_EXTRACT( meta, '$.source' ) ) = 'cancel_refund'",
				DbTables::transactions(),
				$booking_id,
				DbTables::bookings(),
				$booking_id
			)
		);
		if ( $credit > 0 ) {
			return [ 'kind' => self::TO_CREDIT, 'amount' => round( $credit, 2 ) ];
		}

		return $none;
	}

	/**
	 * Where a refunded booking's money went, split by destination, from the
	 * ledger (the booking and its added seats, rule 182). For the admin
	 * booking detail, which used to show "Refunded" + "Card" for money that
	 * went back as studio credit (breathingpresence.com, 2026-11-09).
	 *
	 * Credit = every completed `balance_credit` row for the booking. Card =
	 * the `refund` rows MINUS the credits that were not a cancellation's:
	 * an admin "refund to balance" (BookingsPage, rule 126) writes a `refund`
	 * row for the record AND a `balance_credit` for the money, and only the
	 * credit moved anything. A cancellation's credit (`source` cancel_refund)
	 * writes no `refund` row.
	 *
	 * @return array{card: float, credit: float}
	 */
	public static function returned_split( int $booking_id ): array {
		global $wpdb;

		if ( $booking_id <= 0 ) {
			return [ 'card' => 0.0, 'credit' => 0.0 ];
		}

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
					COALESCE( SUM( CASE WHEN type = 'refund' THEN ABS( amount ) ELSE 0 END ), 0 ) AS refunded,
					COALESCE( SUM( CASE WHEN type = 'balance_credit' THEN amount ELSE 0 END ), 0 ) AS credited,
					COALESCE( SUM( CASE WHEN type = 'balance_credit'
						AND COALESCE( JSON_UNQUOTE( JSON_EXTRACT( meta, '$.source' ) ), '' ) <> 'cancel_refund'
						THEN amount ELSE 0 END ), 0 ) AS admin_credited
				 FROM %i
				 WHERE status = 'completed'
				   AND type IN ( 'refund', 'balance_credit' )
				   AND ( booking_id = %d OR booking_id IN ( SELECT id FROM %i WHERE parent_booking_id = %d ) )",
				DbTables::transactions(),
				$booking_id,
				DbTables::bookings(),
				$booking_id
			)
		);

		$refunded       = (float) ( $row->refunded ?? 0 );
		$credited       = (float) ( $row->credited ?? 0 );
		$admin_credited = (float) ( $row->admin_credited ?? 0 );

		return [
			'card'   => round( max( 0.0, $refunded - $admin_credited ), 2 ),
			'credit' => round( max( 0.0, $credited ), 2 ),
		];
	}

	/**
	 * Card money still sitting on the seats added to a booking (rule 182) —
	 * each carries its own share of the card charge, or of a paid invoice
	 * (rule 184). 0 when none.
	 */
	public static function added_seats_card_total( int $booking_id ): float {
		global $wpdb;

		if ( $booking_id <= 0 ) {
			return 0.0;
		}

		$card = (float) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE( SUM( t.amount ), 0 )
				 FROM %i t
				 INNER JOIN %i b ON b.id = t.booking_id
				 WHERE b.parent_booking_id = %d
				   AND b.status IN ( 'confirmed', 'pending_approval' )
				   AND b.payment_method IN ( 'stripe', 'balance_and_card' )
				   AND b.payment_status IN ( 'completed', 'paid' )
				   AND t.type = 'booking_payment'
				   AND t.status = 'completed'",
				DbTables::transactions(),
				DbTables::bookings(),
				$booking_id
			)
		);

		// Seats paid by a PAID invoice (rule 184) — each its share.
		$invoiced = (float) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE( SUM( amount_paid ), 0 ) FROM %i
				 WHERE parent_booking_id = %d
				   AND status IN ( 'confirmed', 'pending_approval' )
				   AND payment_method = 'invoice'
				   AND payment_status IN ( 'completed', 'paid' )",
				DbTables::bookings(),
				$booking_id
			)
		);

		return round( $card + $invoiced, 2 );
	}

	/**
	 * Claims a refund by flipping the booking's payment status, so two paths
	 * racing to refund the same booking cannot both move money. A further
	 * part refund of a part-refunded booking does not change the status, so
	 * there is nothing to flip: the ledger carve and Stripe's own limit on
	 * the charge are the guard there.
	 */
	public static function claim( int $booking_id, string $from, string $to ): bool {
		global $wpdb;

		if ( $from === $to ) {
			return in_array( $from, self::HOLDING_STATUSES, true );
		}

		return 1 === (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET payment_status = %s, updated_at = UTC_TIMESTAMP()
				 WHERE id = %d AND payment_status = %s AND payment_status IN ( 'completed', 'paid', 'partially_refunded' )",
				DbTables::bookings(),
				$to,
				$booking_id,
				$from
			)
		);
	}

	/**
	 * Studio credit already given back for a booking's card, invoice or desk
	 * money (a cancel's or the Front Desk's "as studio credit"). Those leave
	 * the paid row whole: the studio keeps the sale and owes the credit.
	 */
	public static function credit_returned( int $booking_id ): float {
		global $wpdb;

		return round( (float) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE( SUM( amount ), 0 ) FROM %i
				 WHERE booking_id = %d AND type = 'balance_credit' AND status = 'completed'
				   AND JSON_UNQUOTE( JSON_EXTRACT( meta, '$.source' ) ) IN ( 'cancel_refund', 'desk_refund' )",
				DbTables::transactions(),
				$booking_id
			)
		), 2 );
	}

	/**
	 * What has gone back from a card payment WITHOUT coming off its ledger
	 * row: studio credit, and card refunds made in the Stripe Dashboard (the
	 * webhook records a part refund but leaves the row whole). A refund made
	 * here carves the row, so it is not counted twice.
	 */
	private static function returned_off_ledger_row( int $booking_id, int $txn_id ): float {
		global $wpdb;

		$refunded = abs( (float) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE( SUM( amount ), 0 ) FROM %i
				 WHERE booking_id = %d AND type = 'refund' AND status = 'completed'
				   AND payment_method IN ( 'stripe', 'balance_and_card' )",
				DbTables::transactions(),
				$booking_id
			)
		) );
		$carved   = (float) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE( SUM( amount ), 0 ) FROM %i
				 WHERE booking_id = %d AND status = 'refunded'
				   AND JSON_EXTRACT( meta, '$.carved_from' ) = %d",
				DbTables::transactions(),
				$booking_id,
				$txn_id
			)
		);

		return round( max( 0.0, $refunded - $carved ) + self::credit_returned( $booking_id ), 2 );
	}

	/** Everything already returned for a booking: refund rows plus credit. */
	private static function returned_on_booking( int $booking_id ): float {
		global $wpdb;

		$refunded = abs( (float) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE( SUM( amount ), 0 ) FROM %i WHERE booking_id = %d AND type = 'refund' AND status = 'completed'",
				DbTables::transactions(),
				$booking_id
			)
		) );

		return round( $refunded + self::credit_returned( $booking_id ), 2 );
	}

	/**
	 * Money taken at the desk that is still on a booking: its completed
	 * `offline_payment` rows (a deposit's balance settled in cash, a
	 * pay-at-the-door booking marked paid).
	 */
	public static function desk_money_left( int $booking_id ): float {
		global $wpdb;

		return round( (float) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE( SUM( amount ), 0 ) FROM %i
				 WHERE booking_id = %d AND type = 'offline_payment' AND status = 'completed' AND amount > 0",
				DbTables::transactions(),
				$booking_id
			)
		), 2 );
	}

	/** Puts payment_status back when a claimed refund could not complete. */
	private static function unclaim( int $booking_id, string $previous ): void {
		global $wpdb;
		$wpdb->update(
			DbTables::bookings(),
			[ 'payment_status' => '' !== $previous ? $previous : 'completed' ],
			[ 'id' => $booking_id ],
			[ '%s' ],
			[ '%d' ]
		);
	}
}
