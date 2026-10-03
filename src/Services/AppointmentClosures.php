<?php
/**
 * AppointmentClosures — keeps appointment slots inside a studio closure off
 * the calendar, and refuses them at booking time.
 *
 * Closures release A (1.202.0) shipped ClosureService::covers() unwired: a
 * closure with "Close appointments too" cancelled the appointments already
 * booked, but the slots inside it went on being listed and could be booked
 * again the next minute. This is the appointment half of release B's wiring
 * (the class session generator is the other half).
 *
 * Scope is ClosureWindow::scope_matches() with the service as context — its
 * location, room and provider — so a closure only touches appointments when
 * it says so (`block_appointments`) and never when it names classes.
 *
 * One query per listing (Closure::confirmed_between over the whole range);
 * the per-slot test is ClosureService::closure_covers(), pure PHP.
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

use GatherGrove\Booking\Models\Closure;

defined( 'ABSPATH' ) || exit;

final class AppointmentClosures {

	/**
	 * The closure context for a service's slots.
	 *
	 * @return array{service_id:int, class_id:int, location_id:int, room_id:int, instructor_ids:array<int>}
	 */
	public static function context( int $service_id, int $provider_id = 0 ): array {
		$instructor_id = $provider_id > 0 ? $provider_id : max( 0, (int) get_post_meta( $service_id, 'gg_service_instructor_id', true ) );

		return [
			'service_id'     => $service_id,
			'class_id'       => 0,
			'location_id'    => max( 0, (int) get_post_meta( $service_id, 'gg_service_location_id', true ) ),
			'room_id'        => max( 0, (int) get_post_meta( $service_id, 'gg_service_room_id', true ) ),
			'instructor_ids' => $instructor_id > 0 ? [ $instructor_id ] : [],
		];
	}

	/**
	 * Drops every slot a confirmed closure covers. Slots keep their shape.
	 *
	 * @param array<int, array<string, mixed>> $slots Each with start_utc / end_utc.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function filter_slots( array $slots, int $service_id, int $provider_id = 0 ): array {
		if ( empty( $slots ) || $service_id <= 0 ) {
			return $slots;
		}

		$first = PHP_INT_MAX;
		$last  = 0;
		foreach ( $slots as $slot ) {
			$first = min( $first, (int) strtotime( (string) $slot['start_utc'] . ' UTC' ) );
			$last  = max( $last, (int) strtotime( (string) $slot['end_utc'] . ' UTC' ) );
		}
		if ( $last <= 0 ) {
			return $slots;
		}

		// A closure's window is read on the location's own clock, which can sit
		// up to a day off UTC: widen the query, then decide exactly per slot.
		$closures = Closure::confirmed_between(
			gmdate( 'Y-m-d H:i:s', $first - DAY_IN_SECONDS - 2 * HOUR_IN_SECONDS ),
			gmdate( 'Y-m-d H:i:s', $last + DAY_IN_SECONDS + 2 * HOUR_IN_SECONDS )
		);

		if ( empty( $closures ) ) {
			return $slots;
		}

		$ctx = self::context( $service_id, $provider_id );
		return self::filter_with( $slots, $closures, $ctx, ClosureService::location_timezone( $ctx['location_id'] ) );
	}

	/**
	 * The pure core of filter_slots(), unit-tested.
	 *
	 * @param array<int, array<string, mixed>> $slots
	 * @param array<int, object>               $closures Decoded closure rows.
	 * @param array<string, mixed>             $ctx      See context().
	 * @param string                           $timezone The location's timezone.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function filter_with( array $slots, array $closures, array $ctx, string $timezone ): array {
		return array_values( array_filter(
			$slots,
			static function ( array $slot ) use ( $closures, $ctx, $timezone ): bool {
				foreach ( $closures as $closure ) {
					if ( ClosureService::closure_covers( $closure, $ctx, (string) $slot['start_utc'], (string) $slot['end_utc'], $timezone ) ) {
						return false;
					}
				}
				return true;
			}
		) );
	}

	/**
	 * Server-side check for one slot at booking time. Returns a message the
	 * client can read, or '' when no closure covers the slot.
	 */
	public static function closed_message( int $service_id, string $slot_start_utc, string $slot_end_utc, int $provider_id = 0 ): string {
		$closure = ClosureService::covers( self::context( $service_id, $provider_id ), $slot_start_utc, $slot_end_utc );
		if ( null === $closure ) {
			return '';
		}

		return __( 'The studio is closed then. Please choose another time.', 'gather-grove-booking' );
	}
}
