<?php
/**
 * ServiceLengths — the lengths a service can be booked for, each with its own
 * price (appointments-parity spec §4.2): "Massage — 30 / 60 / 90 minutes".
 *
 * The service's own Slot Length and Price (`gg_service_duration_min`,
 * `gg_service_price`) are always the FIRST length, the default the widget
 * opens on, the one tags and the showcase show, and the one a service with
 * no extra lengths has. Extra lengths are JSON in `gg_service_lengths`:
 *
 *   [ { "min": 60, "price": "100.00" }, { "min": 90, "price": "140.00" } ]
 *
 * A booking's length is its session's length (end − start), so its price is
 * read back from the session wherever the service price used to be read.
 * A session pack spends one credit whatever the length (Rob, 2026-10-01).
 *
 * @package GatherGrove\Booking\Services\Slots
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services\Slots;

defined( 'ABSPATH' ) || exit;

final class ServiceLengths {

	public const META = 'gg_service_lengths';

	/** Most extra lengths a service may carry. */
	public const MAX_EXTRA = 5;

	/**
	 * Every length, the default first, then the extras shortest first.
	 *
	 * @return list<array{min:int, price:float}>
	 */
	public static function all( int $service_id ): array {
		$base = [
			'min'   => max( 5, (int) get_post_meta( $service_id, 'gg_service_duration_min', true ) ?: 30 ),
			'price' => (float) get_post_meta( $service_id, 'gg_service_price', true ),
		];

		$extra = json_decode( (string) get_post_meta( $service_id, self::META, true ), true );
		$out   = [ $base ];
		foreach ( self::normalise( is_array( $extra ) ? $extra : [], $base['min'] ) as $row ) {
			$out[] = $row;
		}
		return $out;
	}

	/** Whether the client has a length to choose. */
	public static function has_choice( int $service_id ): bool {
		return count( self::all( $service_id ) ) > 1;
	}

	/**
	 * The length entry for a number of minutes, or null when the service
	 * isn't offered for that long. 0 / null = the default length.
	 *
	 * @return array{min:int, price:float}|null
	 */
	public static function find( int $service_id, ?int $minutes ): ?array {
		$all = self::all( $service_id );
		if ( null === $minutes || $minutes <= 0 ) {
			return $all[0];
		}
		foreach ( $all as $length ) {
			if ( $length['min'] === $minutes ) {
				return $length;
			}
		}
		return null;
	}

	/** The price of a length (the default price when the length isn't offered). */
	public static function price( int $service_id, ?int $minutes ): float {
		return ( self::find( $service_id, $minutes ) ?? self::all( $service_id )[0] )['price'];
	}

	/** The price of a booked session, from its own length. */
	public static function price_for_session( int $service_id, string $start_utc, string $end_utc ): float {
		return self::price( $service_id, self::minutes_between( $start_utc, $end_utc ) );
	}

	public static function minutes_between( string $start_utc, string $end_utc ): int {
		return (int) round( ( (int) strtotime( $end_utc . ' UTC' ) - (int) strtotime( $start_utc . ' UTC' ) ) / 60 );
	}

	/**
	 * Cleans extra lengths: whole minutes from 5 to 720, a non-negative price,
	 * no duplicate of the default or of each other, shortest first, capped.
	 *
	 * @param array<mixed> $raw
	 *
	 * @return list<array{min:int, price:float}>
	 */
	public static function normalise( array $raw, int $base_min ): array {
		$seen = [ $base_min => true ];
		$out  = [];
		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$min = (int) ( $row['min'] ?? 0 );
			if ( $min < 5 || $min > 720 || isset( $seen[ $min ] ) || '' === trim( (string) ( $row['price'] ?? '' ) ) ) {
				continue;
			}
			$seen[ $min ] = true;
			$out[]        = [ 'min' => $min, 'price' => max( 0.0, round( (float) $row['price'], 2 ) ) ];
		}
		usort( $out, static fn( array $a, array $b ): int => $a['min'] <=> $b['min'] );
		return array_slice( $out, 0, self::MAX_EXTRA );
	}

	/**
	 * The stored JSON for a set of editor rows (`[ {min, price}, … ]`).
	 *
	 * @param array<mixed> $rows
	 */
	public static function encode( array $rows, int $base_min ): string {
		$clean = array_map(
			static fn( array $r ): array => [ 'min' => $r['min'], 'price' => number_format( $r['price'], 2, '.', '' ) ],
			self::normalise( $rows, $base_min )
		);
		return (string) wp_json_encode( $clean, JSON_UNESCAPED_UNICODE );
	}
}
