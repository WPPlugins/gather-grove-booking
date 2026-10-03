<?php
/**
 * CapacityStage — drops slots whose session of this service is full, and
 * annotates the rest with remaining capacity, seats_taken and session_id so
 * the UI can render "2 of 4 seats left".
 *
 * Reads `scheduled` rows only: cancelled and completed sessions don't hold
 * seats. At booking time capacity is BookingService's job (SELECT … FOR
 * UPDATE on the seat count), so refusal() has nothing to add.
 *
 * @package GatherGrove\Booking\Services\Slots
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services\Slots;

use GatherGrove\Booking\Models\DbTables;

defined( 'ABSPATH' ) || exit;

final class CapacityStage implements SlotStage {

	public function key(): string {
		return 'full';
	}

	public function reason(): string {
		return __( 'Fully booked', 'gather-grove-booking' );
	}

	public function apply( array $slots, SlotContext $ctx ): array {
		global $wpdb;

		if ( empty( $slots ) || $ctx->service_id <= 0 ) {
			return $slots;
		}

		$sessions = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, start_datetime, end_datetime, seats_taken, capacity
				FROM %i
				WHERE service_id = %d
				AND instructor_id = %d
				AND status = 'scheduled'
				AND start_datetime >= %s
				AND start_datetime < %s",
				DbTables::sessions(),
				$ctx->service_id,
				(int) $ctx->resources['instructor_id'],
				$slots[0]['start_utc'],
				$slots[ count( $slots ) - 1 ]['end_utc']
			)
		);

		$by_start = [];
		foreach ( (array) $sessions as $sess ) {
			$by_start[ $sess->start_datetime ] = $sess;
		}

		return self::annotate( $slots, $by_start );
	}

	/**
	 * The pure part of apply().
	 *
	 * @param list<array<string, mixed>> $slots
	 * @param array<string, object>      $by_start Scheduled sessions keyed by start_datetime.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function annotate( array $slots, array $by_start ): array {
		$out = [];
		foreach ( $slots as $slot ) {
			$sess = $by_start[ $slot['start_utc'] ] ?? null;

			if ( null === $sess ) {
				$slot['seats_taken'] = 0;
				$slot['session_id']  = null;
				$out[]               = $slot;
				continue;
			}

			$remaining = max( 0, (int) $sess->capacity - (int) $sess->seats_taken );
			if ( $remaining <= 0 ) {
				continue;
			}
			// People booked this start for another length: the session is
			// theirs, a different length can't join it (ServiceLengths).
			if ( (int) $sess->seats_taken > 0 && isset( $sess->end_datetime ) && (string) $sess->end_datetime !== (string) $slot['end_utc'] ) {
				continue;
			}

			$slot['capacity']    = $remaining;
			$slot['seats_taken'] = (int) $sess->seats_taken;
			$slot['session_id']  = (int) $sess->id;
			$out[]               = $slot;
		}

		return $out;
	}

	public function refusal( SlotContext $ctx, string $start_utc, string $end_utc ): string {
		return '';
	}
}
