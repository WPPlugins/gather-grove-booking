<?php
/**
 * Computes deposit / total / balance-due for a service booking.
 *
 * Reads `gg_service_deposit_type` ('none'|'percent'|'fixed') and
 * `gg_service_deposit_value` from the service post meta and returns
 * the resolved monetary split. Pure computation — no DB writes.
 *
 * See Appointments arc Rule 127 + Stage 3.D.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

final class DepositCalculator {

	/**
	 * Returns the deposit split for a service at the given price.
	 *
	 * Output:
	 *   - has_deposit:    bool   true when a deposit is configured AND price>0.
	 *   - deposit_amount: float  what the booker pays now (when has_deposit).
	 *                            Equals price when has_deposit=false.
	 *   - total_amount:   float  full price (always).
	 *   - balance_due:    float  remainder owed at appointment time.
	 *                            0 when has_deposit=false.
	 *   - type:           string Echo of the meta value ('none' if untouched).
	 *
	 * @return array{has_deposit:bool,deposit_amount:float,total_amount:float,balance_due:float,type:string}
	 */
	public static function for_service( int $service_id, float $price ): array {
		$type  = (string) get_post_meta( $service_id, 'gg_service_deposit_type', true );
		$value = (float)  get_post_meta( $service_id, 'gg_service_deposit_value', true );

		$type = in_array( $type, [ 'percent', 'fixed' ], true ) ? $type : 'none';

		if ( 'none' === $type || $value <= 0 || $price <= 0 ) {
			return [
				'has_deposit'    => false,
				'deposit_amount' => round( $price, 2 ),
				'total_amount'   => round( $price, 2 ),
				'balance_due'    => 0.00,
				'type'           => 'none',
			];
		}

		$deposit = 'percent' === $type
			? round( $price * ( $value / 100 ), 2 )
			: round( $value, 2 );

		// Clamp to [0, price]. If the configured deposit exceeds the price,
		// just charge the full amount — never charge MORE than the service costs.
		$deposit = max( 0.0, min( $deposit, $price ) );

		// If the resolved deposit equals the price, there is no remaining
		// balance — treat it as a no-deposit booking so we don't stamp a
		// total_amount that matches amount_paid (which would be misleading).
		if ( $deposit >= $price ) {
			return [
				'has_deposit'    => false,
				'deposit_amount' => round( $price, 2 ),
				'total_amount'   => round( $price, 2 ),
				'balance_due'    => 0.00,
				'type'           => 'none',
			];
		}

		return [
			'has_deposit'    => true,
			'deposit_amount' => round( $deposit, 2 ),
			'total_amount'   => round( $price, 2 ),
			'balance_due'    => round( $price - $deposit, 2 ),
			'type'           => $type,
		];
	}
}
