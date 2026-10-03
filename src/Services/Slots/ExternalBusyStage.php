<?php
/**
 * ExternalBusyStage — busy time from outside Booking: a provider's own
 * calendar (Google, iCal import — appointments-parity spec §5) or anything a
 * third party knows about.
 *
 * Booking ships no source. A listener on
 * `gather_grove/booking/appointment_busy_intervals` answers
 *
 *     ( array $intervals, int $provider_id, string $from_utc, string $to_utc, int $service_id ): array
 *
 * with a list of `[ start_utc, end_utc ]` pairs ('Y-m-d H:i:s', UTC). A slot
 * is busy when it overlaps one, widened by the service's buffers. With no
 * listener the stage costs nothing and changes nothing.
 *
 * @package GatherGrove\Booking\Services\Slots
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services\Slots;

defined( 'ABSPATH' ) || exit;

final class ExternalBusyStage implements SlotStage {

	public const FILTER = 'gather_grove/booking/appointment_busy_intervals';

	public function key(): string {
		return 'calendar_busy';
	}

	public function reason(): string {
		return __( 'Busy on the provider’s calendar', 'gather-grove-booking' );
	}

	public function apply( array $slots, SlotContext $ctx ): array {
		if ( empty( $slots ) || ! has_filter( self::FILTER ) ) {
			return $slots;
		}

		$before = $ctx->resources['before'] * 60;
		$after  = $ctx->resources['after'] * 60;
		$first  = (int) strtotime( (string) $slots[0]['start_utc'] . ' UTC' ) - $before;
		$last   = 0;
		foreach ( $slots as $slot ) {
			$last = max( $last, (int) strtotime( (string) $slot['end_utc'] . ' UTC' ) );
		}

		$busy = $this->intervals( $ctx, gmdate( 'Y-m-d H:i:s', $first ), gmdate( 'Y-m-d H:i:s', $last + $after ) );
		if ( empty( $busy ) ) {
			return $slots;
		}

		return array_values( array_filter(
			$slots,
			static fn( array $slot ): bool => ! self::overlaps( $busy, (string) $slot['start_utc'], (string) $slot['end_utc'], $before, $after )
		) );
	}

	public function refusal( SlotContext $ctx, string $start_utc, string $end_utc ): string {
		if ( ! has_filter( self::FILTER ) ) {
			return '';
		}

		$before = $ctx->resources['before'] * 60;
		$after  = $ctx->resources['after'] * 60;
		$busy   = $this->intervals(
			$ctx,
			gmdate( 'Y-m-d H:i:s', (int) strtotime( $start_utc . ' UTC' ) - $before ),
			gmdate( 'Y-m-d H:i:s', (int) strtotime( $end_utc . ' UTC' ) + $after )
		);

		return self::overlaps( $busy, $start_utc, $end_utc, $before, $after )
			? __( 'That time is no longer available: your provider is busy then. Please choose another time.', 'gather-grove-booking' )
			: '';
	}

	/**
	 * Whether a slot widened by the buffers (seconds) overlaps any interval.
	 * Half-open, so back to back is free.
	 *
	 * @param list<array{0:string, 1:string}> $busy
	 */
	public static function overlaps( array $busy, string $start_utc, string $end_utc, int $before_s, int $after_s ): bool {
		$from = (int) strtotime( $start_utc . ' UTC' ) - $before_s;
		$to   = (int) strtotime( $end_utc . ' UTC' ) + $after_s;

		foreach ( $busy as $interval ) {
			$b_start = strtotime( (string) $interval[0] . ' UTC' );
			$b_end   = strtotime( (string) $interval[1] . ' UTC' );
			if ( false !== $b_start && false !== $b_end && $b_start < $to && $b_end > $from ) {
				return true;
			}
		}

		return false;
	}

	/** @return list<array{0:string, 1:string}> */
	private function intervals( SlotContext $ctx, string $from_utc, string $to_utc ): array {
		$raw = apply_filters( self::FILTER, [], (int) $ctx->resources['instructor_id'], $from_utc, $to_utc, $ctx->service_id );

		$out = [];
		foreach ( is_array( $raw ) ? $raw : [] as $interval ) {
			if ( is_array( $interval ) && isset( $interval[0], $interval[1] ) ) {
				$out[] = [ (string) $interval[0], (string) $interval[1] ];
			}
		}
		return $out;
	}
}
