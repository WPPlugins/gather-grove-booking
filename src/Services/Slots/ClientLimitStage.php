<?php
/**
 * ClientLimitStage — "Each person can book N per day / week" (§4.2), so one
 * client can't take every opening.
 *
 * Counts the client's live bookings of this service (confirmed or waiting
 * for approval) in each studio day or week; once a period is at the limit
 * its other times go for that client. Weeks start on the site's "Week Starts
 * On" day. A booking being moved never counts against its own move.
 *
 * Needs to know who is booking: the slots endpoint passes the logged-in
 * viewer, book() the booked client. A guest's listing is not narrowed (no
 * identity yet); their booking is still counted once they have a client row.
 *
 * Stored as `gg_service_client_limit` (0 / absent = no limit) and
 * `gg_service_client_limit_period` ('day' | 'week').
 *
 * @package GatherGrove\Booking\Services\Slots
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services\Slots;

use GatherGrove\Booking\Models\DbTables;

defined( 'ABSPATH' ) || exit;

final class ClientLimitStage implements SlotStage {

	public const PERIODS = [ 'day', 'week' ];

	public function key(): string {
		return 'client_limit';
	}

	public function reason(): string {
		return __( 'Booking limit per person reached', 'gather-grove-booking' );
	}

	/** @return array{limit:int, period:string} */
	public static function rule( int $service_id ): array {
		$period = (string) get_post_meta( $service_id, 'gg_service_client_limit_period', true );
		return [
			'limit'  => max( 0, (int) get_post_meta( $service_id, 'gg_service_client_limit', true ) ),
			'period' => in_array( $period, self::PERIODS, true ) ? $period : 'day',
		];
	}

	public function apply( array $slots, SlotContext $ctx ): array {
		$rule = self::rule( $ctx->service_id );
		if ( $rule['limit'] <= 0 || $ctx->client_id <= 0 || empty( $slots ) ) {
			return $slots;
		}

		$counts = self::counts( $ctx, $rule['period'], (string) $slots[0]['start_utc'], (string) $slots[ count( $slots ) - 1 ]['start_utc'] );

		return array_values( array_filter(
			$slots,
			static fn( array $slot ): bool => ( $counts[ self::period_key( (string) $slot['start_utc'], $rule['period'] ) ] ?? 0 ) < $rule['limit']
		) );
	}

	public function refusal( SlotContext $ctx, string $start_utc, string $end_utc ): string {
		$rule = self::rule( $ctx->service_id );
		if ( $rule['limit'] <= 0 || $ctx->client_id <= 0 ) {
			return '';
		}

		$counts = self::counts( $ctx, $rule['period'], $start_utc, $start_utc );
		if ( ( $counts[ self::period_key( $start_utc, $rule['period'] ) ] ?? 0 ) < $rule['limit'] ) {
			return '';
		}

		return 'week' === $rule['period']
			? __( 'You\'ve reached the number of these you can book that week.', 'gather-grove-booking' )
			: __( 'You\'ve reached the number of these you can book that day.', 'gather-grove-booking' );
	}

	/**
	 * The studio day ('Y-m-d') or the first day of the studio week a start
	 * falls in. Weeks begin on the site's start_of_week (0 = Sunday).
	 */
	public static function period_key( string $start_utc, string $period, ?int $start_of_week = null ): string {
		$ts   = (int) strtotime( $start_utc . ' UTC' );
		$date = (string) wp_date( 'Y-m-d', $ts );
		if ( 'week' !== $period ) {
			return $date;
		}
		$start_of_week = $start_of_week ?? (int) get_option( 'start_of_week', 1 );
		$weekday       = (int) gmdate( 'w', (int) strtotime( $date . ' UTC' ) );
		$back          = ( $weekday - $start_of_week + 7 ) % 7;
		return gmdate( 'Y-m-d', (int) strtotime( $date . ' -' . $back . ' days UTC' ) );
	}

	/**
	 * The client's live bookings of this service per period, over the
	 * periods the two starts fall in (and everything between).
	 *
	 * @return array<string, int>
	 */
	private static function counts( SlotContext $ctx, string $period, string $first_start_utc, string $last_start_utc ): array {
		global $wpdb;

		$span = 'week' === $period ? 8 * DAY_IN_SECONDS : 2 * DAY_IN_SECONDS;
		$from = gmdate( 'Y-m-d H:i:s', (int) strtotime( $first_start_utc . ' UTC' ) - $span );
		$to   = gmdate( 'Y-m-d H:i:s', (int) strtotime( $last_start_utc . ' UTC' ) + $span );

		$starts = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT s.start_datetime FROM %i b JOIN %i s ON s.id = b.session_id
				 WHERE b.client_id = %d
				   AND b.id <> %d
				   AND b.status IN ( 'confirmed', 'pending_approval' )
				   AND COALESCE( b.parent_booking_id, 0 ) = 0
				   AND s.service_id = %d
				   AND s.start_datetime >= %s
				   AND s.start_datetime < %s",
				DbTables::bookings(),
				DbTables::sessions(),
				$ctx->client_id,
				$ctx->exclude_booking_id,
				$ctx->service_id,
				$from,
				$to
			)
		);

		$counts = [];
		foreach ( (array) $starts as $start ) {
			$key            = self::period_key( (string) $start, $period );
			$counts[ $key ] = ( $counts[ $key ] ?? 0 ) + 1;
		}
		return $counts;
	}
}
