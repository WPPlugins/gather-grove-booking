<?php
/**
 * "What happens to the money?" when STAFF mark a late cancel (rule 156 + 187).
 *
 * Rob, 2026-10-05: staff "Late Cancel" can move money. Before this a late
 * cancel marked on a roster never returned anything, whatever the refund
 * terms said — only a client's own late cancel got its (100 − fee)% back.
 * Now every staff surface that marks a late cancel (admin Attendance rows,
 * the booking detail "Update Attendance", the instructor dashboard roster)
 * offers one small step:
 *
 *   - **Per refund terms** (default): what the client would get cancelling
 *     late themselves — a late-cancel fee keeps that share and the rest comes
 *     back; with no fee, nothing comes back (as before). Pack sessions and
 *     class credits are used.
 *   - **No refund**: nothing comes back, whatever the terms say.
 *   - **Full refund** (a goodwill override): everything comes back exactly as
 *     an on-time cancel — card / invoice money, studio credit, the pack
 *     session, the class credit; an unpaid invoice is voided.
 *
 * Money goes through CancellationRefund (rule 162) to the terms'
 * destination; under "client's choice" terms staff default to studio
 * credit unless they pick the card. Choosing is for `gg_manage_bookings`
 * only — anyone else (an instructor without front-desk rights) always gets
 * "per refund terms". Who chose what is written to the refund's ledger meta
 * and to the booking's notes.
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\Booking;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\CurrencyHelper;

final class LateCancelMoney {

	public const TERMS = 'terms';
	public const NONE  = 'none';
	public const FULL  = 'full';

	/** Who may pick anything but "per refund terms". */
	public const CAP = 'gg_manage_bookings';

	private function __construct() {
	}

	/**
	 * The prompt's words (written with textContent — plain __()).
	 *
	 * @return array<string, string>
	 */
	public static function i18n(): array {
		return array(
			'title'   => __( 'Late cancel — what happens to the money?', 'gather-grove-booking' ),
			'method'  => __( 'Send it to', 'gather-grove-booking' ),
			'credit'  => __( 'Studio credit', 'gather-grove-booking' ),
			'card'    => __( 'The card that paid', 'gather-grove-booking' ),
			'confirm' => __( 'Mark late cancel', 'gather-grove-booking' ),
			'back'    => __( 'Go back', 'gather-grove-booking' ),
			'terms'   => __( 'Per refund terms', 'gather-grove-booking' ),
			'none'    => __( 'No refund', 'gather-grove-booking' ),
			'full'    => __( 'Full refund (goodwill)', 'gather-grove-booking' ),
		);
	}

	/** A choice from a request; anything unknown is "per refund terms". */
	public static function sanitize( string $raw ): string {
		$raw = sanitize_key( $raw );
		return in_array( $raw, array( self::TERMS, self::NONE, self::FULL ), true ) ? $raw : self::TERMS;
	}

	/** A refund method from a request: 'credit' | 'card' | null (= the terms'). */
	public static function sanitize_refund_to( string $raw ): ?string {
		$raw = sanitize_key( $raw );
		return in_array( $raw, array( CancellationRefund::TO_CREDIT, CancellationRefund::TO_CARD ), true ) ? $raw : null;
	}

	/** Can the current user choose what happens to the money? */
	public static function can_choose(): bool {
		return current_user_can( self::CAP );
	}

	/**
	 * The late_cancel_booking() options for a staff mark. A user who cannot
	 * choose always gets "per refund terms" with the terms' method.
	 *
	 * @return array{staff_money:string, staff_refund_to:?string, by_staff:bool}
	 */
	public static function staff_opts( string $money, ?string $refund_to ): array {
		if ( ! self::can_choose() ) {
			$money     = self::TERMS;
			$refund_to = null;
		}
		return array(
			'staff_money'     => self::sanitize( $money ),
			'staff_refund_to' => null !== $refund_to ? self::sanitize_refund_to( $refund_to ) : null,
			'by_staff'        => true,
		);
	}

	/**
	 * What each choice would do to this booking, in plain words, for the
	 * staff prompt: {options: {terms, none, full}, destination, refundable,
	 * method_choice, pack}. Labels only — nothing is moved.
	 *
	 * @return array<string, mixed>
	 */
	public static function preview( int $booking_id ): array {
		global $wpdb;

		$booking = Booking::find( $booking_id );
		if ( null === $booking ) {
			return array();
		}
		$start               = (string) $wpdb->get_var(
			$wpdb->prepare( 'SELECT start_datetime FROM %i WHERE id = %d', DbTables::sessions(), (int) $booking->session_id )
		);
		$row                 = clone $booking;
		$row->start_datetime = $start;

		$terms    = RefundTerms::for_booking( $row );
		$card     = CancellationRefund::refundable_amount( $row );
		$credit   = round( array_sum( BalanceService::spent_on_booking( $booking_id ) ), 2 );
		$total    = round( $card + $credit, 2 );
		$fraction = RefundTerms::fraction( $terms, true );
		$fee      = (int) ( $terms['late_fee_percent'] ?? 0 );
		$pack     = 'package' === (string) ( $booking->payment_method ?? '' ) && (int) ( $booking->client_package_id ?? 0 ) > 0;
		$scredit  = (int) ( $booking->session_credit_id ?? 0 ) > 0;
		$dest     = RefundTerms::destination( $terms );
		$currency = (string) \GatherGrove\Booking\Admin\Settings\SettingsManager::get( 'general.currency', 'USD' );

		$used = $pack
			? __( 'the class-pack session is used', 'gather-grove-booking' )
			: ( $scredit ? __( 'the class credit is used', 'gather-grove-booking' ) : '' );

		if ( $total > 0 && $fraction > 0 ) {
			$terms_label = sprintf(
				/* translators: 1: late-cancel fee percent, 2: amount that comes back */
				__( 'Per refund terms — the %1$d%% late-cancel fee is kept and %2$s comes back', 'gather-grove-booking' ),
				$fee,
				CurrencyHelper::format( round( $total * $fraction, 2 ), $currency )
			);
		} else {
			$terms_label = __( 'Per refund terms — nothing comes back', 'gather-grove-booking' );
		}
		if ( '' !== $used ) {
			$terms_label .= '; ' . $used;
		}

		$full_parts = array();
		if ( $total > 0 ) {
			$full_parts[] = CurrencyHelper::format( $total, $currency );
		}
		if ( $pack ) {
			$full_parts[] = __( 'the class-pack session', 'gather-grove-booking' );
		} elseif ( $scredit ) {
			$full_parts[] = __( 'the class credit', 'gather-grove-booking' );
		}
		$full_label = array() !== $full_parts
			? sprintf(
				/* translators: %s: what comes back, e.g. "$20.00 and the class-pack session" */
				__( 'Full refund — %s comes back (a goodwill override)', 'gather-grove-booking' ),
				implode( ' + ', $full_parts )
			)
			: __( 'Full refund — nothing was paid, so nothing moves', 'gather-grove-booking' );

		return array(
			'options'       => array(
				self::TERMS => $terms_label,
				self::NONE  => __( 'No refund — nothing comes back', 'gather-grove-booking' ),
				self::FULL  => $full_label,
			),
			'destination'   => $dest,
			'refundable'    => $total,
			// Card money can go to the card or to credit; credit-only can't.
			'method_choice' => $card > 0,
			'pack'          => $pack,
		);
	}

	/**
	 * The line written to the booking's notes: who chose what, and what moved.
	 *
	 * @param array<string, mixed> $outcome BookingService::late_outcome().
	 */
	public static function note( string $money, int $actor_id, array $outcome ): string {
		$user  = $actor_id > 0 ? get_userdata( $actor_id ) : false;
		$who   = $user instanceof \WP_User ? (string) $user->display_name : __( 'Staff', 'gather-grove-booking' );
		$label = array(
			self::TERMS => __( 'Per refund terms', 'gather-grove-booking' ),
			self::NONE  => __( 'No refund', 'gather-grove-booking' ),
			self::FULL  => __( 'Full refund', 'gather-grove-booking' ),
		)[ $money ] ?? $money;

		$moved = array();
		if ( (float) ( $outcome['card_amount'] ?? 0 ) > 0 ) {
			$moved[] = sprintf(
				/* translators: %s: amount */
				__( '%s to the card', 'gather-grove-booking' ),
				CurrencyHelper::format( (float) $outcome['card_amount'] )
			);
		}
		if ( (float) ( $outcome['credit_amount'] ?? 0 ) > 0 ) {
			$moved[] = sprintf(
				/* translators: %s: amount */
				__( '%s to studio credit', 'gather-grove-booking' ),
				CurrencyHelper::format( (float) $outcome['credit_amount'] )
			);
		}
		if ( ! empty( $outcome['pack_returned'] ) ) {
			$moved[] = __( 'pack session returned', 'gather-grove-booking' );
		}
		if ( ! empty( $outcome['session_credit_returned'] ) ) {
			$moved[] = __( 'class credit returned', 'gather-grove-booking' );
		}
		if ( ! empty( $outcome['refund_failed'] ) ) {
			$moved[] = __( 'card refund FAILED — refund by hand', 'gather-grove-booking' );
		}

		return sprintf(
			/* translators: 1: UTC date and time, 2: staff name, 3: the choice, 4: what moved */
			__( '[%1$s UTC] Late cancel by %2$s — money: %3$s (%4$s).', 'gather-grove-booking' ),
			gmdate( 'Y-m-d H:i' ),
			$who,
			$label,
			array() !== $moved ? implode( ', ', $moved ) : __( 'nothing moved', 'gather-grove-booking' )
		);
	}

	/**
	 * What a staff late cancel just did with the money, for the screen
	 * (rule 187): "Late cancel — $16.00 returned to studio credit." '' when
	 * the booking was not late-cancelled by this request.
	 */
	public static function result_message( int $booking_id ): string {
		$o = BookingService::late_outcome( $booking_id );
		if ( array() === $o ) {
			return '';
		}
		$parts = array();
		if ( (float) $o['card_amount'] > 0 ) {
			$parts[] = sprintf(
				/* translators: %s: amount */
				__( '%s refunded to the card', 'gather-grove-booking' ),
				CurrencyHelper::format( (float) $o['card_amount'] )
			);
		}
		if ( (float) $o['credit_amount'] > 0 ) {
			$parts[] = sprintf(
				/* translators: %s: amount */
				__( '%s returned to studio credit', 'gather-grove-booking' ),
				CurrencyHelper::format( (float) $o['credit_amount'] )
			);
		}
		if ( ! empty( $o['pack_returned'] ) ) {
			$parts[] = __( 'the pack session went back', 'gather-grove-booking' );
		}
		if ( ! empty( $o['refund_failed'] ) ) {
			return __( 'Marked late cancel, but the card refund FAILED — refund it by hand from the Bookings page.', 'gather-grove-booking' );
		}
		return array() !== $parts
			? sprintf(
				/* translators: %s: what moved, e.g. "$16.00 returned to studio credit" */
				__( 'Marked late cancel — %s.', 'gather-grove-booking' ),
				implode( ', ', $parts )
			)
			: __( 'Marked late cancel — nothing was refunded.', 'gather-grove-booking' );
	}
}
