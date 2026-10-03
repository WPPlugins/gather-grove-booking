<?php
/**
 * WindowStage — "People can book up to N days ahead", or between two dates
 * (§4.2). Compared in studio dates, the same calendar the client picks from.
 *
 * @package GatherGrove\Booking\Services\Slots
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services\Slots;

defined( 'ABSPATH' ) || exit;

final class WindowStage implements SlotStage {

	public function key(): string {
		return 'outside_window';
	}

	public function reason(): string {
		return __( 'Outside the booking window', 'gather-grove-booking' );
	}

	public function apply( array $slots, SlotContext $ctx ): array {
		$bounds = BookingRules::service_bounds( $ctx->service_id, self::today( $ctx ) );
		if ( null === $bounds['first'] && null === $bounds['last'] ) {
			return $slots;
		}
		return array_values( array_filter(
			$slots,
			static fn( array $slot ): bool => self::inside( $bounds, (string) $slot['start_utc'] )
		) );
	}

	public function refusal( SlotContext $ctx, string $start_utc, string $end_utc ): string {
		$bounds = BookingRules::service_bounds( $ctx->service_id, self::today( $ctx ) );
		if ( self::inside( $bounds, $start_utc ) ) {
			return '';
		}
		return __( 'That date isn’t open for booking yet. Please choose another date.', 'gather-grove-booking' );
	}

	/** @param array{first:?string, last:?string} $bounds */
	public static function inside( array $bounds, string $start_utc ): bool {
		$date = wp_date( 'Y-m-d', (int) strtotime( $start_utc . ' UTC' ) );
		if ( null !== $bounds['first'] && $date < $bounds['first'] ) {
			return false;
		}
		if ( null !== $bounds['last'] && $date > $bounds['last'] ) {
			return false;
		}
		return true;
	}

	private static function today( SlotContext $ctx ): string {
		return (string) wp_date( 'Y-m-d', (int) strtotime( $ctx->now_utc . ' UTC' ) );
	}
}
