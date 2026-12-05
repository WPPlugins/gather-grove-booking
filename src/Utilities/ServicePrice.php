<?php
/**
 * Sliding-scale pricing for services and appointments (rule 135, 1.285.0).
 *
 * The class sliding scale (1.258.0–1.260.0) left appointments out. This is the
 * same rulebook for a service, through the same free {@see SlidingBand}, so a
 * class and a service with the same band read and behave the same: separate
 * Suggested + Note, promo codes apply to the chosen amount, staff may take any
 * amount inside the band, listings show the band.
 *
 * ## One band, scaled per length (Rob, 2026-11-19)
 *
 * A service can be booked for several lengths, each with its own price
 * ({@see Slots\ServiceLengths}: "30 min $50, 60 min $90"). The studio sets the
 * band — minimum, maximum, suggested — for the DEFAULT length (the service's
 * own Slot Length + Price). Every other length scales by its price relative to
 * the default: 60 min at $90 is 1.8 × the $50 default, so a $30–$70 band
 * becomes $54–$126 there. A suggested amount left blank is each length's own
 * listed price. With a $0 default price there is nothing to scale by, so every
 * length uses the band as set.
 *
 * Meta (on the ggrove_service, `pwyw` like the class keys): `gg_service_pwyw_enabled`,
 * `_allow_free`, `_min`, `_max`, `_suggested` (blank = the length's price),
 * `_note`.
 *
 * @package GatherGrove\Booking\Utilities
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Utilities;

use GatherGrove\Booking\Services\Slots\ServiceLengths;

defined( 'ABSPATH' ) || exit;

final class ServicePrice {

	private function __construct() {
	}

	/** Whether the service is on a sliding scale. */
	public static function is_sliding( int $service_id ): bool {
		return $service_id > 0 && '1' === (string) get_post_meta( $service_id, 'gg_service_pwyw_enabled', true );
	}

	/**
	 * Whether the service accepts a genuine $0. An explicit opt-in, never
	 * inferred from a blank minimum (the same trap ClassPrice::allows_free()
	 * documents).
	 */
	public static function allows_free( int $service_id ): bool {
		return self::is_sliding( $service_id )
			&& '1' === (string) get_post_meta( $service_id, 'gg_service_pwyw_allow_free', true );
	}

	/**
	 * How much a length's band is scaled: its price over the default length's
	 * price. 1.0 for the default length, an unknown length, or a $0 default.
	 *
	 * @param int      $service_id The ggrove_service post id.
	 * @param int|null $minutes    Length in minutes; null / 0 = the default.
	 */
	public static function factor( int $service_id, ?int $minutes = null ): float {
		$all     = ServiceLengths::all( $service_id );
		$default = (float) $all[0]['price'];
		$length  = ServiceLengths::find( $service_id, $minutes );

		if ( null === $length || $default <= 0.0 ) {
			return 1.0;
		}

		return (float) $length['price'] / $default;
	}

	/**
	 * The band for a length as numbers, or null off a sliding scale.
	 * `min` 0 = no minimum; `max` 0 = no ceiling; `floor` = the lowest amount
	 * actually accepted; `suggested` already fitted into the band.
	 *
	 * @param int      $service_id The ggrove_service post id.
	 * @param int|null $minutes    Length in minutes; null / 0 = the default.
	 * @return array{minutes:int, min:float, max:float, floor:float, allows_free:bool, suggested:float, band:string, compact:string, note:string}|null
	 */
	public static function sliding( int $service_id, ?int $minutes = null, ?string $currency = null ): ?array {
		if ( ! self::is_sliding( $service_id ) ) {
			return null;
		}

		$length = ServiceLengths::find( $service_id, $minutes ) ?? ServiceLengths::find( $service_id, null );
		$factor = self::factor( $service_id, (int) $length['min'] );
		$free   = self::allows_free( $service_id );
		$min    = round( max( 0.0, (float) get_post_meta( $service_id, 'gg_service_pwyw_min', true ) ) * $factor, 2 );
		$max    = round( max( 0.0, (float) get_post_meta( $service_id, 'gg_service_pwyw_max', true ) ) * $factor, 2 );
		$raw    = trim( (string) get_post_meta( $service_id, 'gg_service_pwyw_suggested', true ) );

		if ( '' !== $raw && is_numeric( $raw ) ) {
			$value = round( (float) $raw * $factor, 2 );
		} elseif ( $free && (float) $length['price'] <= 0.0 ) {
			$value = 0.0;
		} else {
			$value = (float) $length['price'];
		}
		$suggested = SlidingBand::clamp( $value, $min, $max, $free );

		return [
			'minutes'     => (int) $length['min'],
			'min'         => $min,
			'max'         => $max,
			'floor'       => SlidingBand::floor( $min, $free ),
			'allows_free' => $free,
			'suggested'   => $suggested,
			'band'        => SlidingBand::label( $min, $max, $free, $currency ),
			'compact'     => SlidingBand::compact( $min, $max, $free, $currency ),
			'note'        => SlidingBand::note_text( (string) get_post_meta( $service_id, 'gg_service_pwyw_note', true ), $min, $max, $suggested, $currency ),
		];
	}

	/**
	 * What a booking of this length costs: the chosen amount when given, the
	 * suggested one otherwise. Off a sliding scale this is the length's price
	 * and `$chosen` is ignored. The caller checks {@see self::refusal()} first.
	 *
	 * @param float|null $chosen The amount the client typed; null = none.
	 */
	public static function amount( int $service_id, ?int $minutes, ?float $chosen ): float {
		$band = self::sliding( $service_id, $minutes );
		if ( null === $band ) {
			return ServiceLengths::price( $service_id, $minutes );
		}

		return null !== $chosen ? round( $chosen, 2 ) : $band['suggested'];
	}

	/**
	 * Why an amount is refused for this length, or null when it's fine (or
	 * the service isn't on a sliding scale). Same codes and wording as the
	 * class rail: `gg_pwyw_below_min` / `gg_pwyw_above_max`.
	 *
	 * @return array{code:string, message:string}|null
	 */
	public static function refusal( int $service_id, ?int $minutes, float $chosen ): ?array {
		$band = self::sliding( $service_id, $minutes );
		if ( null === $band ) {
			return null;
		}

		$refusal = SlidingBand::validate( $chosen, $band['min'], $band['max'], $band['allows_free'] );

		return null === $refusal ? null : [
			'code'    => $refusal['code'],
			'message' => $refusal['message'],
		];
	}

	/**
	 * The staff version (Front Desk, Book a Client): any amount in the band;
	 * below the floor points at Comp / Mark as paid, like ClassPrice.
	 *
	 * @return array{code:string, message:string}|null
	 */
	public static function staff_refusal( int $service_id, ?int $minutes, float $amount ): ?array {
		$refusal = self::refusal( $service_id, $minutes, $amount );
		if ( null !== $refusal && 'gg_pwyw_below_min' === $refusal['code'] ) {
			$refusal['message'] .= ' ' . __( 'To take less on this sliding scale, book it as Comp or Mark as paid.', 'gather-grove-booking' );
		}

		return $refusal;
	}

	/**
	 * The price text for a service in a listing: the default length's band
	 * ("Sliding scale · $30 – $70" when labelled) on a sliding scale, '' off
	 * one (callers keep their fixed-price display).
	 */
	public static function display( int $service_id, ?string $currency = null, bool $labelled = true ): string {
		$band = self::sliding( $service_id, null, $currency );
		if ( null === $band ) {
			return '';
		}

		return $labelled
			? SlidingBand::labelled( $band['min'], $band['max'], $band['allows_free'], $currency, true )
			: $band['compact'];
	}
}
