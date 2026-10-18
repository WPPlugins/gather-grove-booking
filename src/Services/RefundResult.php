<?php
/**
 * What RefundRecorder::record() did with one refund (access & money spec
 * §3.1, rule 213).
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

final class RefundResult {

	/**
	 * @param bool   $recorded       True when this call wrote the refund row; false when
	 *                               it was already on the books (a webhook replay, or the
	 *                               webhook that follows Booking's own button).
	 * @param int    $transaction_id The `refund` ledger row (this call's, or the one found).
	 * @param bool   $is_full        The purchase (or membership charge) is now refunded in full.
	 * @param bool   $access_ended   This call ended the purchase's access.
	 * @param float  $credit         Studio credit given back with a full refund.
	 * @param float  $amount         This refund.
	 * @param float  $refunded_total Everything refunded on the purchase / charge so far.
	 * @param string $error          Non-empty when nothing could be recorded.
	 */
	public function __construct(
		public readonly bool $recorded,
		public readonly int $transaction_id,
		public readonly bool $is_full,
		public readonly bool $access_ended,
		public readonly float $credit,
		public readonly float $amount,
		public readonly float $refunded_total,
		public readonly string $error = '',
		// A gift card refund (rule 215): what GiftCardRefunds::take_back() did —
		// action voided|reduced|clawed_back|none, taken, shortfall. [] otherwise.
		public readonly array $gift_card = []
	) {}

	/** Nothing to record against. */
	public static function failed( string $error ): self {
		return new self( false, 0, false, false, 0.0, 0.0, 0.0, $error );
	}
}
