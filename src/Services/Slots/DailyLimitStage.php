<?php
/**
 * DailyLimitStage — "No more than N appointments a day" (§4.2), per service.
 *
 * Counts the service's booked appointments (sessions with a seat taken) on
 * each studio date. Once a date reaches the limit its remaining start times
 * go — except a group slot that already has people in it and seats left:
 * joining it adds no appointment.
 *
 * Stored as `gg_service_daily_limit` (0 / absent = no limit).
 *
 * @package GatherGrove\Booking\Services\Slots
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services\Slots;

use GatherGrove\Booking\Models\DbTables;

defined( 'ABSPATH' ) || exit;

final class DailyLimitStage implements SlotStage {

	public function key(): string {
		return 'daily_limit';
	}

	public function reason(): string {
		return __( 'Daily limit reached', 'gather-grove-booking' );
	}

	public static function limit( int $service_id ): int {
		return max( 0, (int) get_post_meta( $service_id, 'gg_service_daily_limit', true ) );
	}

	public function apply( array $slots, SlotContext $ctx ): array {
		$limit = self::limit( $ctx->service_id );
		if ( $limit <= 0 || empty( $slots ) ) {
			return $slots;
		}

		$booked = self::booked_starts(
			$ctx->service_id,
			(string) $slots[0]['start_utc'],
			(string) $slots[ count( $slots ) - 1 ]['start_utc']
		);

		return self::filter_with( $slots, $booked, $limit );
	}

	public function refusal( SlotContext $ctx, string $start_utc, string $end_utc ): string {
		$limit = self::limit( $ctx->service_id );
		if ( $limit <= 0 ) {
			return '';
		}

		$kept = self::filter_with(
			[ [ 'start_utc' => $start_utc, 'end_utc' => $end_utc ] ],
			self::booked_starts( $ctx->service_id, $start_utc, $start_utc ),
			$limit
		);

		return [] === $kept
			? __( 'That day is fully booked. Please choose another day.', 'gather-grove-booking' )
			: '';
	}

	/**
	 * The pure part: drop slots on dates at the limit, unless they join a
	 * session that is already booked.
	 *
	 * @param list<array<string, mixed>> $slots
	 * @param list<string>               $booked_starts UTC starts of booked sessions.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function filter_with( array $slots, array $booked_starts, int $limit ): array {
		$per_day = [];
		foreach ( $booked_starts as $start ) {
			$day             = self::studio_date( $start );
			$per_day[ $day ] = ( $per_day[ $day ] ?? 0 ) + 1;
		}
		$is_booked = array_fill_keys( $booked_starts, true );

		return array_values( array_filter(
			$slots,
			static function ( array $slot ) use ( $per_day, $is_booked, $limit ): bool {
				$start = (string) $slot['start_utc'];
				return isset( $is_booked[ $start ] ) || ( $per_day[ self::studio_date( $start ) ] ?? 0 ) < $limit;
			}
		) );
	}

	/**
	 * UTC starts of this service's booked sessions on the studio dates the
	 * two starts fall on (and everything between).
	 *
	 * @return list<string>
	 */
	private static function booked_starts( int $service_id, string $first_start_utc, string $last_start_utc ): array {
		global $wpdb;

		$tz   = wp_timezone();
		$from = ( new \DateTimeImmutable( wp_date( 'Y-m-d', (int) strtotime( $first_start_utc . ' UTC' ) ) . ' 00:00:00', $tz ) )
			->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		$to   = ( new \DateTimeImmutable( wp_date( 'Y-m-d', (int) strtotime( $last_start_utc . ' UTC' ) ) . ' 00:00:00', $tz ) )
			->modify( '+1 day' )->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );

		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT start_datetime FROM %i
				 WHERE service_id = %d
				   AND status = 'scheduled'
				   AND seats_taken > 0
				   AND start_datetime >= %s
				   AND start_datetime < %s",
				DbTables::sessions(),
				$service_id,
				$from,
				$to
			)
		);

		return array_map( 'strval', (array) $rows );
	}

	private static function studio_date( string $start_utc ): string {
		return (string) wp_date( 'Y-m-d', (int) strtotime( $start_utc . ' UTC' ) );
	}
}
