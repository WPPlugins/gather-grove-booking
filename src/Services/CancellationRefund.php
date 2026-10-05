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
 *     the card payment comes back as the studio's chosen destination:
 *     `booking.cancel_refund_to` = 'credit' (default) or 'card'.
 *   - Inside the window it is a LATE cancel (rule 156): nothing comes back.
 *
 * Only the CARD part is handled here. Studio-credit parts, pack sessions and
 * session credits are returned by BookingService::restore_entitlements().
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

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Payments\PaymentManager;
use GatherGrove\Booking\Utilities\CurrencyHelper;
use GatherGrove\Booking\Utilities\Logger;

final class CancellationRefund {

	public const TO_CARD   = 'card';
	public const TO_CREDIT = 'credit';

	/**
	 * Result of the most recent refund() in this request — read by the
	 * client cancel endpoint to tell the client where their money went.
	 *
	 * @var array{status:string, amount:float, destination:string, message:string}|null
	 */
	public static ?array $last = null;

	/** Where a client's on-time cancel sends a card payment. */
	public static function client_cancel_destination(): string {
		$to = (string) SettingsManager::get( 'booking.cancel_refund_to', self::TO_CREDIT );
		return self::TO_CARD === $to ? self::TO_CARD : self::TO_CREDIT;
	}

	/** The studio's cancellation window in hours (0 = cancel any time). */
	public static function window_hours(): int {
		return absint( SettingsManager::get( 'booking.cancellation_window_hours', 24 ) );
	}

	/**
	 * Whether cancelling this booking now is a LATE cancel — the session starts
	 * within the cancellation window. A window of 0 never makes one late.
	 *
	 * @param string $start_datetime_utc Session start, 'Y-m-d H:i:s' UTC.
	 */
	public static function is_inside_window( string $start_datetime_utc, ?int $now = null ): bool {
		$hours = self::window_hours();
		if ( $hours <= 0 || '' === $start_datetime_utc ) {
			return false;
		}
		$start = strtotime( $start_datetime_utc . ' UTC' );
		if ( false === $start ) {
			return false;
		}
		$now = $now ?? time();
		return ( $start - $now ) < $hours * HOUR_IN_SECONDS;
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
			|| ! in_array( $status, [ 'completed', 'paid' ], true )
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

		$stripe_id = (string) ( $txn->stripe_id ?? '' );
		if ( '' === $stripe_id ) {
			$stripe_id = (string) ( $booking->transaction_id ?? '' );
		}
		$txn->refund_stripe_id = str_starts_with( $stripe_id, 'pi_' ) || str_starts_with( $stripe_id, 'ch_' ) ? $stripe_id : '';

		return $txn;
	}

	/**
	 * Sends a cancelled booking's card payment back — to the card or to
	 * studio credit. Call AFTER the booking is retired (post-commit, rule 7).
	 *
	 * @param object $booking     Booking row (as read before the status flip is fine).
	 * @param string $destination self::TO_CARD | self::TO_CREDIT.
	 * @param string $reason      Ledger / audit text.
	 *
	 * @return array{status:string, amount:float, destination:string, message:string}
	 *         status: 'refunded' | 'credited' | 'none' | 'error'.
	 */
	public static function refund( object $booking, string $destination, string $reason ): array {
		global $wpdb;

		$booking_id = (int) ( $booking->id ?? 0 );
		$none       = [ 'status' => 'none', 'amount' => 0.0, 'destination' => $destination, 'message' => '' ];
		self::$last = $none;
		if ( $booking_id <= 0 ) {
			return $none;
		}

		// Re-read the live payment status: another path (the admin Refund
		// button, a second cancel) may have refunded since the row was read.
		$live = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, payment_method, payment_status, transaction_id, client_id FROM %i WHERE id = %d',
				DbTables::bookings(),
				$booking_id
			)
		);
		if ( ! $live ) {
			return $none;
		}

		$txn = self::card_payment( $live );
		if ( null === $txn ) {
			return $none;
		}

		$amount   = round( (float) $txn->amount, 2 );
		$payer_id = (int) ( $txn->client_id ?: $live->client_id );

		// Claim the refund first (conditional flip) so two paths racing to
		// refund the same booking cannot both move money.
		$claimed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET payment_status = 'refunded', updated_at = UTC_TIMESTAMP()
				 WHERE id = %d AND payment_status IN ( 'completed', 'paid' )",
				DbTables::bookings(),
				$booking_id
			)
		);
		if ( 1 !== (int) $claimed ) {
			return $none;
		}

		if ( self::TO_CREDIT === $destination && $payer_id > 0 ) {
			$credited = BalanceService::credit(
				$payer_id,
				$amount,
				$reason,
				[ 'booking_id' => $booking_id, 'source' => 'cancel_refund' ]
			);
			if ( 'ok' !== ( $credited['status'] ?? '' ) ) {
				self::unclaim( $booking_id, (string) $live->payment_status );
				Logger::error( 'CancellationRefund: credit failed — payment left in place', [ 'booking_id' => $booking_id, 'message' => $credited['message'] ?? '' ] );
				return [ 'status' => 'error', 'amount' => 0.0, 'destination' => $destination, 'message' => (string) ( $credited['message'] ?? '' ) ];
			}
			PromoCodeService::release_for_booking( $booking_id );
			return self::$last = [
				'status'      => 'credited',
				'amount'      => $amount,
				'destination' => self::TO_CREDIT,
				'message'     => sprintf(
					/* translators: %s: amount returned as studio credit */
					__( '%s returned to your studio credit.', 'gather-grove-booking' ),
					CurrencyHelper::format( $amount )
				),
			];
		}

		// To the card.
		$gateway = PaymentManager::get_active();
		if ( '' === $txn->refund_stripe_id || null === $gateway ) {
			self::unclaim( $booking_id, (string) $live->payment_status );
			Logger::error( 'CancellationRefund: no card payment to refund — needs a manual refund', [ 'booking_id' => $booking_id ] );
			return [ 'status' => 'error', 'amount' => 0.0, 'destination' => self::TO_CARD, 'message' => '' ];
		}

		$result = $gateway->refund_payment( $txn->refund_stripe_id, $amount );
		if ( empty( $result['success'] ) ) {
			self::unclaim( $booking_id, (string) $live->payment_status );
			Logger::error( 'CancellationRefund: card refund FAILED — manual refund required', [
				'booking_id' => $booking_id,
				'amount'     => $amount,
				'error'      => $result['error'] ?? '',
			] );
			return [ 'status' => 'error', 'amount' => 0.0, 'destination' => self::TO_CARD, 'message' => (string) ( $result['error'] ?? '' ) ];
		}

		// Mirror the admin Refund button: the sale leaves revenue, and the
		// refund is on the ledger with the ORIGINAL payment method.
		$wpdb->update( DbTables::transactions(), [ 'status' => 'refunded' ], [ 'id' => (int) $txn->id ], [ '%s' ], [ '%d' ] );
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
			]
		);
		PromoCodeService::release_for_booking( $booking_id );

		return self::$last = [
			'status'      => 'refunded',
			'amount'      => $amount,
			'destination' => self::TO_CARD,
			'message'     => sprintf(
				/* translators: %s: amount refunded to the card */
				__( '%s refunded to your card (it can take 5–10 business days to appear).', 'gather-grove-booking' ),
				CurrencyHelper::format( $amount )
			),
		];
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
		$card   = 0.0;
		$credit = 0.0;
		$error  = null;
		foreach ( $results as $r ) {
			$status = (string) ( $r['status'] ?? 'none' );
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
			'destination' => $card > 0 ? self::TO_CARD : self::TO_CREDIT,
			'message'     => implode( ' ', $parts ),
		];
	}

	/**
	 * What a client sees before they cancel — the confirm prompt on My
	 * Account. Says honestly whether this is a late cancel and where their
	 * money or session goes.
	 *
	 * @param object $booking Row with payment_method, payment_status, id, and
	 *                        start_datetime (UTC) of its session.
	 */
	public static function confirm_message( object $booking ): string {
		if ( self::is_inside_window( (string) ( $booking->start_datetime ?? '' ) ) ) {
			return sprintf(
				/* translators: %d: cancellation window in hours */
				__( 'This class starts within %d hours, so cancelling now is a late cancel: nothing is refunded and a class-pack session is still used. Cancel anyway?', 'gather-grove-booking' ),
				self::window_hours()
			);
		}

		$txn    = self::card_payment( $booking );
		$amount = ( null !== $txn ? (float) $txn->amount : 0.0 ) + self::added_seats_card_total( (int) ( $booking->id ?? 0 ) );
		if ( $amount > 0 ) {
			return self::TO_CARD === self::client_cancel_destination()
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
	 * Card money still sitting on the seats added to a booking (rule 182) —
	 * each carries its own share of the card charge. 0 when none.
	 */
	public static function added_seats_card_total( int $booking_id ): float {
		global $wpdb;

		if ( $booking_id <= 0 ) {
			return 0.0;
		}

		return round( (float) $wpdb->get_var(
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
