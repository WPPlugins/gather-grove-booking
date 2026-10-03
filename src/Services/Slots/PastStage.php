<?php
/**
 * PastStage — a slot that has already started is never offered. At booking
 * time BookingService refuses a started session itself.
 *
 * @package GatherGrove\Booking\Services\Slots
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services\Slots;

defined( 'ABSPATH' ) || exit;

final class PastStage implements SlotStage {

	public function key(): string {
		return 'past';
	}

	public function reason(): string {
		return __( 'Already started', 'gather-grove-booking' );
	}

	public function apply( array $slots, SlotContext $ctx ): array {
		return array_values( array_filter(
			$slots,
			static fn( array $slot ): bool => strcmp( (string) $slot['start_utc'], $ctx->now_utc ) >= 0
		) );
	}

	public function refusal( SlotContext $ctx, string $start_utc, string $end_utc ): string {
		return '';
	}
}
