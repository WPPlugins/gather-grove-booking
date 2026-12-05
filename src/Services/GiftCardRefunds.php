<?php
/**
 * What a refunded (or lost-chargeback) gift card purchase does to the card
 * (access & money spec §3.6, $-7; §9 Q4; rule 215).
 *
 * The money side is RefundRecorder's — one `refund` row per refund, keyed on
 * the Stripe refund id, the `gift_card_purchase` row settled so revenue drops
 * once. This class is what happens to the VALUE once the recorder has written
 * a refund (or a lost dispute has taken the money): it runs once per recorded
 * refund, because the recorder calls it only when it wrote the row.
 *
 *   Not yet redeemed (pending / active / expired): the card loses the
 *   refunded amount. A full refund — or a part that leaves nothing — voids
 *   it; a part reduces its balance, never below zero.
 *
 *   Already redeemed into studio credit: the credit left on the holder's
 *   balance is taken back, up to the refund — NEVER below zero (Q4: a
 *   negative balance would block their next booking with no explanation).
 *   Whatever could not be taken back (they spent it) is a shortfall: staff
 *   get the bell and an email naming the member and the amount, and decide.
 *
 *   Already void: nothing (Booking's own Void + refund voided it first).
 *
 * Free: a downgraded studio's already-sold cards can still be refunded in
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Models\GiftCard;
use GatherGrove\Booking\Notifications\GiftCardShortfallEmail;
use GatherGrove\Booking\Utilities\CurrencyHelper;
use GatherGrove\Booking\Utilities\Logger;

final class GiftCardRefunds {

	/** The staff bell kind for a refund that could not all be taken back. */
	public const SHORTFALL_KIND = 'admin.gift_card_shortfall';

	/** Who hears about a shortfall: the managers who refund (as for a chargeback). */
	public const CAP = 'gg_manage_bookings';

	/**
	 * The gift card a refunded / disputed PaymentIntent paid for: the card
	 * whose `transaction_id` is that PaymentIntent, else the card the
	 * charge's metadata names (`gg_object_type: gift_card`, `gift_card_id`)
	 * when that card is not tied to another payment.
	 *
	 * @param array<string, mixed> $metadata The charge's metadata (Stripe copies the PI's).
	 */
	public static function card_for_payment( string $payment_intent_id, array $metadata = [] ): ?object {
		global $wpdb;

		if ( ! str_starts_with( $payment_intent_id, 'pi_' ) ) {
			return null;
		}

		$card = $wpdb->get_row( $wpdb->prepare(
			'SELECT * FROM %i WHERE transaction_id = %s ORDER BY id ASC LIMIT 1',
			DbTables::gift_cards(),
			$payment_intent_id
		) );
		if ( $card ) {
			return $card;
		}

		$card_id = absint( $metadata['gift_card_id'] ?? 0 );
		if ( $card_id <= 0 || 'gift_card' !== (string) ( $metadata['gg_object_type'] ?? '' ) ) {
			return null;
		}
		$card = GiftCard::find_by_id( $card_id );
		if ( null === $card ) {
			return null;
		}
		$tied = (string) ( $card->transaction_id ?? '' );

		return ( '' === $tied || $tied === $payment_intent_id ) ? $card : null;
	}

	/**
	 * The card's revenue row (`gift_card_purchase`, written once by
	 * GiftCardService::activate()) — the paid row a refund settles. Null for
	 * a comp card, which was never revenue.
	 */
	public static function purchase_row( int $card_id ): ?object {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM %i
			 WHERE type = 'gift_card_purchase'
			   AND meta IS NOT NULL
			   AND CAST( JSON_UNQUOTE( JSON_EXTRACT( meta, '$.gift_card_id' ) ) AS UNSIGNED ) = %d
			 ORDER BY id ASC LIMIT 1",
			DbTables::transactions(),
			$card_id
		) );

		return $row ?: null;
	}

	/** What the ledger has refunded off one card so far (its `refund` rows). */
	public static function refunded_total( int $card_id ): float {
		global $wpdb;

		return round( abs( (float) $wpdb->get_var( $wpdb->prepare(
			"SELECT COALESCE( SUM( amount ), 0 ) FROM %i
			 WHERE type = 'refund'
			   AND meta IS NOT NULL
			   AND CAST( JSON_UNQUOTE( JSON_EXTRACT( meta, '$.gift_card_id' ) ) AS UNSIGNED ) = %d",
			DbTables::transactions(),
			$card_id
		) ) ), 2 );
	}

	/**
	 * Takes a refunded amount back off a card — or, once redeemed, off the
	 * credit it became. Called by RefundRecorder once per recorded refund.
	 *
	 * Clawback math (redeemed card): taken = min( refund, max( 0, balance ) );
	 * shortfall = refund − taken. The balance never goes below zero.
	 *
	 * @param bool   $full       The purchase is now refunded in full.
	 * @param string $source     admin|webhook|dispute (for the log and the notice).
	 * @param string $refund_key The refund's key (`re_…`, `du_…`) — the notice's dedupe.
	 * @return array{action: string, taken: float, shortfall: float, client_id: int, balance: float}
	 *         action: voided|reduced|clawed_back|course_kept|none.
	 */
	public static function take_back( int $card_id, float $amount, bool $full, string $source = 'webhook', string $refund_key = '' ): array {
		global $wpdb;

		$amount = round( max( 0.0, $amount ), 2 );
		$out    = [ 'action' => 'none', 'taken' => 0.0, 'shortfall' => 0.0, 'client_id' => 0, 'balance' => 0.0 ];
		if ( $card_id <= 0 || $amount <= 0 ) {
			return $out;
		}

		// A course gift (rule 253) is the course, not an amount: any refund
		// before it is used voids it (its code stops working through the
		// voided hook); once used, the enrollment stands and nothing is taken
		// from credit the recipient never received.
		$is_course_gift = GiftCard::is_course_gift( GiftCard::find_by_id( $card_id ) );
		if ( $is_course_gift ) {
			$full = true;
		}

		// Not yet redeemed: one conditional write takes the value off the
		// card. It is atomic against redeem() (which locks the row and needs
		// it `active`): whichever lands first, the other sees its result.
		$claimed = (int) $wpdb->query( $wpdb->prepare(
			"UPDATE %i
			 SET status  = CASE WHEN %d = 1 OR balance - %f <= 0.004 THEN %s ELSE status END,
			     balance = GREATEST( 0, ROUND( balance - %f, 2 ) )
			 WHERE id = %d AND status IN ( %s, %s, %s )",
			DbTables::gift_cards(),
			$full ? 1 : 0,
			$amount,
			GiftCard::STATUS_VOID,
			$amount,
			$card_id,
			GiftCard::STATUS_PENDING,
			GiftCard::STATUS_ACTIVE,
			GiftCard::STATUS_EXPIRED
		) );

		$card = GiftCard::find_by_id( $card_id );
		if ( null === $card ) {
			return $out;
		}

		if ( 1 === $claimed ) {
			$out['action']  = GiftCard::STATUS_VOID === (string) $card->status ? 'voided' : 'reduced';
			$out['balance'] = round( (float) $card->balance, 2 );
		} elseif ( $is_course_gift && GiftCard::STATUS_REDEEMED === (string) $card->status ) {
			// The recipient is already enrolled. Their access is the studio's
			// call (end it from the client record if that is what they want).
			Logger::warning( 'Course gift refunded after it was used — enrollment kept', [
				'card_id' => $card_id,
				'amount'  => $amount,
				'source'  => $source,
			] );
			$out['action']    = 'course_kept';
			$out['client_id'] = (int) ( $card->recipient_client_id ?? 0 );
			return $out;
		} elseif ( GiftCard::STATUS_REDEEMED === (string) $card->status ) {
			// Redeemed: the value is studio credit now. Take back what is
			// left, up to the refund. debit() refuses to overdraw, so a spend
			// landing between the read and the debit can only make it retry
			// with the smaller balance — never go negative.
			$client_id        = (int) ( $card->recipient_client_id ?? 0 );
			$out['action']    = 'clawed_back';
			$out['client_id'] = $client_id;
			for ( $try = 0; $client_id > 0 && $try < 3; $try++ ) {
				$take = round( min( $amount, max( 0.0, BalanceService::get_balance( $client_id ) ) ), 2 );
				if ( $take <= 0 ) {
					break;
				}
				$debit = BalanceService::debit(
					$client_id,
					$take,
					sprintf(
						/* translators: %s: gift card code */
						__( 'Gift card refunded — credit taken back (%s)', 'gather-grove-booking' ),
						(string) $card->code
					),
					[ 'gift_card_id' => $card_id, 'source' => $source ]
				);
				if ( 'ok' === ( $debit['status'] ?? '' ) ) {
					$out['taken'] = $take;
					break;
				}
			}
			$out['shortfall'] = round( $amount - $out['taken'], 2 );
			$out['balance']   = $client_id > 0 ? BalanceService::get_balance( $client_id ) : 0.0;
		} else {
			// Already void (Booking's own Void + refund voided it first).
			return $out;
		}

		// Post-commit (rule 7): the hook, the notice.
		if ( 'voided' === $out['action'] ) {
			do_action( 'gather_grove_gift_card_voided', $card_id, 'Refunded' );
		}
		if ( $out['shortfall'] > 0 ) {
			self::notify_shortfall( $card, $out['client_id'], $amount, $out['taken'], $out['shortfall'], $refund_key );
		}

		Logger::info( 'Gift card refund applied', [
			'gift_card_id' => $card_id,
			'amount'       => $amount,
			'full'         => $full,
			'source'       => $source,
		] + $out );

		return $out;
	}

	/**
	 * Staff hear about the part of a refund that could not be taken back:
	 * who, which card, how much was refunded, taken back, and still out.
	 */
	private static function notify_shortfall( object $card, int $client_id, float $refunded, float $taken, float $shortfall, string $refund_key ): void {
		try {
			$currency = '' !== (string) ( $card->currency ?? '' ) ? (string) $card->currency : (string) SettingsManager::get( 'general.currency', 'USD' );
			$ctx      = [
				'who'       => self::who( $client_id ),
				'code'      => (string) $card->code,
				'refunded'  => CurrencyHelper::format( $refunded, $currency ),
				'taken'     => CurrencyHelper::format( $taken, $currency ),
				'shortfall' => CurrencyHelper::format( $shortfall, $currency ),
			];
			$title = sprintf(
				/* translators: 1: client name, 2: amount */
				__( 'Gift card refund: %1$s had already spent %2$s of it', 'gather-grove-booking' ),
				$ctx['who'],
				$ctx['shortfall']
			);
			$body = sprintf(
				/* translators: 1: gift card code, 2: amount refunded, 3: amount taken back */
				__( 'Gift card %1$s was refunded (%2$s) after it was added to their credit. %3$s of credit was left and has been taken back. Their balance stays at zero — decide whether to ask them for the rest.', 'gather-grove-booking' ),
				$ctx['code'],
				$ctx['refunded'],
				$ctx['taken']
			);
			$url = self::client_url( $client_id );

			$inbox = new NotificationInboxService();
			foreach ( StaffRecipients::manager_emails() as $user_id => $email ) {
				if ( ! user_can( (int) $user_id, self::CAP ) ) {
					continue;
				}
				$added = $inbox->add( (int) $user_id, self::SHORTFALL_KIND, $title, [
					'body'       => $body,
					'url'        => $url,
					'dedupe_key' => 'gift_card_shortfall:' . (int) $card->id . ':' . $refund_key . ':' . (int) $user_id,
				] );
				if ( $added > 0 ) {
					( new GiftCardShortfallEmail( (string) $email, (int) $user_id, (int) $card->id, $ctx, $url ) )->send();
				}
			}
		} catch ( \Throwable $e ) {
			// Telling staff must never break the webhook.
			Logger::error( 'GiftCardRefunds: staff notice failed', [ 'gift_card_id' => (int) $card->id, 'error' => $e->getMessage() ] );
		}
	}

	/** The client's page in admin (keyed by their login), else the Clients list. */
	private static function client_url( int $client_id ): string {
		global $wpdb;

		$user_id = $client_id > 0 ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT user_id FROM %i WHERE id = %d', DbTables::clients(), $client_id ) ) : 0;

		return add_query_arg(
			$user_id > 0 ? [ 'page' => 'gg-booking-clients', 'view' => 'detail', 'user_id' => $user_id ] : [ 'page' => 'gg-booking-clients' ],
			admin_url( 'admin.php' )
		);
	}

	private static function who( int $client_id ): string {
		global $wpdb;

		if ( $client_id > 0 ) {
			$user_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT user_id FROM %i WHERE id = %d', DbTables::clients(), $client_id ) );
			$user    = $user_id > 0 ? get_userdata( $user_id ) : false;
			if ( $user ) {
				$name = trim( (string) $user->display_name );
				return '' !== $name ? $name : (string) $user->user_email;
			}
			/* translators: %d: client record number */
			return sprintf( __( 'Client #%d', 'gather-grove-booking' ), $client_id );
		}

		return __( 'The card holder', 'gather-grove-booking' );
	}
}
