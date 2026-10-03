<?php
/**
 * NoticeStage — "Don't let people book less than N ahead" (§4.2).
 *
 * @package GatherGrove\Booking\Services\Slots
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services\Slots;

defined( 'ABSPATH' ) || exit;

final class NoticeStage implements SlotStage {

	public function key(): string {
		return 'too_soon';
	}

	public function reason(): string {
		return __( 'Inside the minimum notice', 'gather-grove-booking' );
	}

	public function apply( array $slots, SlotContext $ctx ): array {
		$earliest = self::earliest( $ctx );
		if ( null === $earliest ) {
			return $slots;
		}
		return array_values( array_filter(
			$slots,
			static fn( array $slot ): bool => strcmp( (string) $slot['start_utc'], $earliest ) >= 0
		) );
	}

	public function refusal( SlotContext $ctx, string $start_utc, string $end_utc ): string {
		$earliest = self::earliest( $ctx );
		if ( null === $earliest || strcmp( $start_utc, $earliest ) >= 0 ) {
			return '';
		}
		return __( 'That time is too soon to book. Please choose a later time.', 'gather-grove-booking' );
	}

	/** The earliest bookable start (UTC), or null when the service has no minimum. */
	private static function earliest( SlotContext $ctx ): ?string {
		$minutes = BookingRules::notice_minutes( $ctx->service_id );
		if ( $minutes <= 0 ) {
			return null;
		}
		return gmdate( 'Y-m-d H:i:s', (int) strtotime( $ctx->now_utc . ' UTC' ) + $minutes * 60 );
	}
}
