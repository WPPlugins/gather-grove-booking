<?php
/**
 * PackageSale — a package's sale price, with optional start and end dates
 * (rule 246, 1.278.0).
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Utilities\CurrencyHelper;
use GatherGrove\Booking\Utilities\DateTimeHelper;

/**
 * A "compare-at" price for a one-time package: the regular price
 * (`gg_package_price`) shown struck through beside a lower sale price, for a
 * date window or open-ended. Chakra Breathing's holiday special on a $222
 * course was the first ask (Alana, 2026-11-06).
 *
 * 🔑 **ONE answer to "what does this cost right now".** Every surface that
 * charges or shows a one-time package's price asks {@see self::price()};
 * `gg_package_price` stays the REGULAR price (the editor, reports, the
 * strike-through). A promo code then discounts the sale price.
 *
 * NOT FOR (sale never active; `price()` = the regular price):
 *   - memberships — billed as Stripe subscriptions at the stored price;
 *   - sliding-scale packages — the band is the price (rule 135);
 *   - payment-plan amounts — a plan option's figures are their own.
 *
 * Dates are the studio's local calendar days, inclusive: starts at 00:00 on
 * the start day, ends at 23:59:59 on the end day. Blank = open on that side.
 */
final class PackageSale {

	public const META_PRICE  = 'gg_package_sale_price';
	public const META_STARTS = 'gg_package_sale_starts';
	public const META_ENDS   = 'gg_package_sale_ends';

	/** The regular price, as stored. */
	public static function regular( int $package_id ): float {
		return round( (float) get_post_meta( $package_id, 'gg_package_price', true ), 2 );
	}

	/** Can this package go on sale at all? */
	public static function supports( int $package_id ): bool {
		if ( $package_id <= 0 ) {
			return false;
		}
		if ( 'membership' === (string) get_post_meta( $package_id, 'gg_package_type', true ) ) {
			return false;
		}

		
		// check is stripped with SlidingScale from the free build.
		

		return true;
	}

	/** The configured sale price, or null when none is set (or it is not lower). */
	public static function sale_price( int $package_id ): ?float {
		$raw = get_post_meta( $package_id, self::META_PRICE, true );
		if ( '' === $raw || null === $raw || false === $raw || ! is_numeric( $raw ) ) {
			return null;
		}
		$sale = round( (float) $raw, 2 );

		return ( $sale >= 0 && $sale < self::regular( $package_id ) ) ? $sale : null;
	}

	/** Is the sale on right now (or at `$now`, a UTC timestamp)? */
	public static function is_active( int $package_id, ?int $now = null ): bool {
		if ( ! self::supports( $package_id ) || null === self::sale_price( $package_id ) ) {
			return false;
		}

		$today  = DateTimeHelper::site_local_date( 'Y-m-d', null === $now ? null : ( new \DateTimeImmutable( '@' . $now ) ) );
		$starts = (string) get_post_meta( $package_id, self::META_STARTS, true );
		$ends   = (string) get_post_meta( $package_id, self::META_ENDS, true );

		if ( '' !== $starts && $today < $starts ) {
			return false;
		}

		return '' === $ends || $today <= $ends;
	}

	/** What the package costs right now: the sale price while on, else regular. */
	public static function price( int $package_id ): float {
		return self::is_active( $package_id ) ? (float) self::sale_price( $package_id ) : self::regular( $package_id );
	}

	/**
	 * The price for display: `<del>regular</del> <ins>sale</ins>` while on
	 * sale, else the formatted price. Escaped; safe to echo.
	 */
	public static function html( int $package_id, ?string $currency = null ): string {
		$currency = $currency ?? (string) \GatherGrove\Booking\Admin\Settings\SettingsManager::get( 'general.currency', 'USD' );
		if ( ! self::is_active( $package_id ) ) {
			return '<span class="gg-booking-price">' . esc_html( CurrencyHelper::format( self::regular( $package_id ), $currency ) ) . '</span>';
		}

		return '<span class="gg-booking-price gg-booking-price--sale">'
			. '<del class="gg-booking-price__regular"><span class="screen-reader-text">' . esc_html__( 'Regular price:', 'gather-grove-booking' ) . ' </span>' . esc_html( CurrencyHelper::format( self::regular( $package_id ), $currency ) ) . '</del> '
			. '<ins class="gg-booking-price__sale"><span class="screen-reader-text">' . esc_html__( 'Sale price:', 'gather-grove-booking' ) . ' </span>' . esc_html( CurrencyHelper::format( (float) self::sale_price( $package_id ), $currency ) ) . '</ins>'
			. '</span>';
	}

	/**
	 * "Sale ends December 1" while an end date is set and the sale is on,
	 * else ''.
	 */
	public static function ends_label( int $package_id ): string {
		$ends = (string) get_post_meta( $package_id, self::META_ENDS, true );
		if ( '' === $ends || ! self::is_active( $package_id ) ) {
			return '';
		}
		$ts = strtotime( $ends . ' 12:00:00' );

		return false === $ts ? '' : sprintf(
			/* translators: %s: the sale's last day, e.g. "December 1". */
			__( 'Sale ends %s', 'gather-grove-booking' ),
			date_i18n( (string) get_option( 'date_format' ), $ts )
		);
	}

	/**
	 * Sanitize the editor's three fields. A sale price at or above the
	 * regular price, or an end before the start, is dropped.
	 *
	 * @return array{price: string, starts: string, ends: string}
	 */
	public static function sanitize( string $price, string $starts, string $ends, float $regular ): array {
		$price  = trim( $price );
		$price  = ( '' !== $price && is_numeric( $price ) && (float) $price >= 0 && round( (float) $price, 2 ) < round( $regular, 2 ) )
			? number_format( (float) $price, 2, '.', '' )
			: '';
		$starts = self::date_or_blank( $starts );
		$ends   = self::date_or_blank( $ends );
		if ( '' !== $starts && '' !== $ends && $ends < $starts ) {
			$ends = '';
		}

		return [
			'price'  => $price,
			'starts' => $starts,
			'ends'   => $ends,
		];
	}

	private static function date_or_blank( string $value ): string {
		$value = trim( $value );
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
			return '';
		}
		[ $y, $m, $d ] = array_map( 'intval', explode( '-', $value ) );

		return checkdate( $m, $d, $y ) ? $value : '';
	}
}
