<?php
/**
 * What a promotion's early-bird code looks like, and the one-time widening of
 * the codes made before it applied to courses (rules 177 / 178).
 *
 * A promotion's code is limited to ONE class, so it applies to the ways that
 * class is sold: a drop-in session (`dropin`) and a whole-course enrollment
 * (`courses`, 1.218.0's POST /enrollments/purchase). It never applies to
 * packs or memberships — a pack is not tied to one class. Until this release
 * the codes were made `dropin` only, so an early-bird code for an
 * enrollment-mode class was refused on the series checkout, the one place
 * that class is actually bought.
 *
 * Deliberately free of core's Promotable interfaces (unlike
 * {@see ClassDiscounts}), so the Upgrader and the Promo Codes admin screen can
 * recognise a promotion's code even when an older core is loaded and the
 * provider is not registered.
 *
 * @package GatherGrove\Booking\Integrations\Promotable
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Integrations\Promotable;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\PromoCode;
use GatherGrove\Booking\Utilities\Logger;

final class PromotionCodes {

	/** The purchase types a promotion's code applies to (rule 170 TYPES keys). */
	public const APPLIES_TO = [ 'dropin', 'courses' ];

	/** What a promotion code made before courses took codes was saved as. */
	private const LEGACY_APPLIES_TO = [ 'dropin' ];

	/**
	 * Whether a promo code row is one {@see ClassDiscounts::create()} made: the
	 * `{PREFIX}-{SLUG6}-{NNNN}` shape, `applies_to` exactly drop-in + courses
	 * (or drop-in alone — a code made before the widening), and restricted to
	 * exactly one class (and nothing else). The set is read through
	 * {@see PromoCode::applies_to_types()} (rule 170), never as a string.
	 */
	public static function is_promotion_code( object $row ): bool {
		if ( 1 !== preg_match( '/^[a-z0-9]{1,12}-[a-z0-9]{1,6}-\d{4}$/', (string) ( $row->code ?? '' ) ) ) {
			return false;
		}
		$types = PromoCode::applies_to_types( (string) ( $row->applies_to ?? '' ) );
		if ( self::APPLIES_TO !== $types && self::LEGACY_APPLIES_TO !== $types ) {
			return false;
		}
		// Empty keys an admin re-save may add (`exclude: {}`, `category_ids: []`)
		// do not change what the code covers.
		$restrictions = self::without_empties( json_decode( (string) ( $row->restrictions ?? '' ), true ) );
		if ( ! is_array( $restrictions ) || [ 'include' ] !== array_keys( $restrictions ) || [ 'class_ids' ] !== array_keys( (array) $restrictions['include'] ) ) {
			return false;
		}
		$ids = $restrictions['include']['class_ids'];
		return is_array( $ids ) && 1 === count( $ids ) && 'ggrove_class' === get_post_type( (int) reset( $ids ) );
	}

	/**
	 * One-time migration (Upgrader, `promotion_codes_courses_v1`): every
	 * promotion code still saved as drop-in only becomes drop-in + courses, so
	 * an early-bird code already in someone's inbox works on the series
	 * checkout too. Only `applies_to` changes — the class limit, amount,
	 * expiry, usage limits and on/off state stay as they were. Idempotent: a
	 * widened code no longer matches, and hand-made codes (any other shape)
	 * are never touched.
	 *
	 * @return int|null The number of codes widened, or null when a write failed
	 *                  (the caller leaves its flag unset and retries next load).
	 */
	public static function widen_existing(): ?int {
		$widened = 0;
		$failed  = false;
		foreach ( PromoCode::get_all() as $row ) {
			if ( self::LEGACY_APPLIES_TO !== PromoCode::applies_to_types( (string) ( $row->applies_to ?? '' ) )
				|| ! self::is_promotion_code( $row )
			) {
				continue;
			}
			if ( PromoCode::update( (int) $row->id, [ 'applies_to' => self::APPLIES_TO ] ) ) {
				++$widened;
			} else {
				$failed = true;
			}
		}

		if ( $widened > 0 || $failed ) {
			Logger::info(
				'PromotionCodes: promotion codes now apply to courses too',
				[
					'widened' => $widened,
					'failed'  => $failed,
				]
			);
		}
		return $failed ? null : $widened;
	}

	/**
	 * A decoded JSON value with empty arrays / strings / nulls removed, recursively.
	 *
	 * @param mixed $value Decoded JSON.
	 * @return mixed
	 */
	private static function without_empties( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$out = [];
		foreach ( $value as $key => $item ) {
			$item = self::without_empties( $item );
			if ( null === $item || '' === $item || [] === $item ) {
				continue;
			}
			$out[ $key ] = $item;
		}
		return $out;
	}
}
