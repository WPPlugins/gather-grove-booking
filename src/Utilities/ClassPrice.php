<?php
/**
 * Canonical reader for a class's *display* price.
 *
 * Resolves the price shown on cards, lists, the schedule, and the
 * `gg_class_price` dynamic tag, honoring:
 *   - Class mode (rule 109): enrollment-mode classes price from
 *     `gg_class_course_price` (the whole-course charge); every other class
 *     from `gg_class_price_dropin`.
 *   - Pay-What-You-Want (rule 135 — covering enrollment since v1.0.11): a
 *     "From {floor}" presentation where floor is the configured minimum, or
 *     the suggested (base) price when no minimum is set.
 *
 * Every widget / dynamic tag that displays a class price MUST resolve it
 * here rather than reading `gg_class_price_dropin` directly. That single-meta
 * assumption rendered "$0.00" on every enrollment class (the v1.0.11/v1.0.12
 * bug that motivated this helper).
 *
 * Display formatting goes through CurrencyHelper so it stays consistent with
 * the widgets that already use it. The dynamic tag keeps its own currency-
 * symbol formatting and consumes the structured `amount()` / `is_pwyw()` /
 * `pwyw_floor()` reads instead of `display()`.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Utilities;

use GatherGrove\Booking\Admin\Settings\SettingsManager;

defined( 'ABSPATH' ) || exit;

final class ClassPrice {

	/**
	 * Base price for the class, by mode. Enrollment → course price;
	 * everything else → drop-in price. Returns 0.0 when unset.
	 */
	public static function amount( int $class_id ): float {
		$mode = (string) get_post_meta( $class_id, 'gg_class_mode', true );
		$key  = 'enrollment' === $mode ? 'gg_class_course_price' : 'gg_class_price_dropin';

		return (float) get_post_meta( $class_id, $key, true );
	}

	/**
	 * Whether a price is actually configured for the class's active mode.
	 *
	 * Mirrors the dynamic tag's original "render nothing when unset"
	 * behaviour: a never-set meta returns false, a stored '0' / '0.00'
	 * returns true (a deliberate free price).
	 */
	public static function is_configured( int $class_id ): bool {
		$mode = (string) get_post_meta( $class_id, 'gg_class_mode', true );
		$key  = 'enrollment' === $mode ? 'gg_class_course_price' : 'gg_class_price_dropin';
		$raw  = get_post_meta( $class_id, $key, true );

		return '' !== $raw && false !== $raw;
	}

	/**
	 * Whether Pay-What-You-Want is enabled for the class (rule 135).
	 */
	public static function is_pwyw( int $class_id ): bool {
		return '1' === (string) get_post_meta( $class_id, 'gg_class_pwyw_enabled', true );
	}

	/**
	 * Whether this class accepts a genuine $0 — a free / donation-based
	 * offering (rule 135).
	 *
	 * 🔑 **An explicit opt-in, deliberately NOT `pwyw_min <= 0`.** ClassMetaBox
	 * writes `gg_class_pwyw_min` through `number_format()` on every save, so a
	 * studio that simply left the minimum blank already stores `"0.00"` —
	 * inferring consent from that value would turn free bookings on for every
	 * PWYW class on every site that ever saved one.
	 *
	 * Only meaningful alongside {@see self::is_pwyw()}; a fixed-price class
	 * needs no permission to be free, it just costs nothing.
	 *
	 * @param int $class_id The ggrove_class post id.
	 */
	public static function allows_free( int $class_id ): bool {
		return self::is_pwyw( $class_id )
			&& '1' === (string) get_post_meta( $class_id, 'gg_class_pwyw_allow_free', true );
	}

	/**
	 * The "From" value shown for a PWYW class: the configured minimum when
	 * set, otherwise the suggested (base) price. Only meaningful when
	 * is_pwyw() is true.
	 *
	 * ⚠ **`0.0` is a real answer once the class allows free**, so the
	 * "unset falls back to the base price" shortcut cannot be applied there —
	 * it would advertise a floor of the suggested price on the one kind of
	 * class whose whole point is that it has none.
	 */
	public static function pwyw_floor( int $class_id ): float {
		if ( self::allows_free( $class_id ) ) {
			return 0.0;
		}

		$min = (float) get_post_meta( $class_id, 'gg_class_pwyw_min', true );

		return $min > 0 ? $min : self::amount( $class_id );
	}

	/**
	 * Whether an enrollment course also sells single sessions (rule 155).
	 *
	 * False for every non-enrollment class: the meta is only meaningful
	 * alongside `gg_class_mode='enrollment'`, and a stale '1' left on a class
	 * that was switched back to drop-in mode must not change its pricing.
	 */
	public static function allows_dropin_alongside( int $class_id ): bool {
		if ( 'enrollment' !== (string) get_post_meta( $class_id, 'gg_class_mode', true ) ) {
			return false;
		}

		return (bool) get_post_meta( $class_id, 'gg_class_allow_dropin_alongside_enrollment', true );
	}

	/**
	 * Whether the class is gated to holders of specific memberships (rule 58).
	 *
	 * Read here rather than in each widget so the "what does this cost me?"
	 * answer stays in one place. Mirrors the tolerant meta decoding the gates
	 * use — the value is normally a plain array of ggrove_package ids, but a
	 * JSON-encoded or serialised string survives from older saves.
	 */
	public static function requires_membership( int $class_id ): bool {
		$raw = get_post_meta( $class_id, 'gg_class_membership_required', true );

		if ( is_string( $raw ) && '' !== $raw ) {
			$decoded = json_decode( $raw, true );
			$raw     = is_array( $decoded ) ? $decoded : maybe_unserialize( $raw );
		}

		if ( ! is_array( $raw ) ) {
			return false;
		}

		return [] !== array_values( array_filter( array_map( 'absint', $raw ) ) );
	}

	/**
	 * Fully-formatted display string for widget surfaces (cards, lists,
	 * schedule). PWYW classes render "From {floor}". Uses CurrencyHelper so
	 * the format matches every other widget price.
	 *
	 * Returns an EMPTY STRING when no price is configured for the class's
	 * active mode — the behaviour `is_configured()` was written for and which
	 * this method previously ignored, formatting the 0.0 fallback into a
	 * literal "$0.00". On a membership-gated class that read as *free* on
	 * every card, list, schedule cell and calendar tooltip, on a class that
	 * cannot be booked without a membership at all. A deliberate '0' / '0.00'
	 * still renders as free, because `is_configured()` treats a stored zero as
	 * configured — and since 1.253.0 a zero price reads "Free" (translated),
	 * not a formatted "$0.00" / "0,00 €".
	 *
	 * A gated class with no price of its own says "Members only" instead:
	 * blank would leave the studio's own gate unexplained, and the price slot
	 * is exactly where a visitor looks to learn what access costs.
	 *
	 * Callers MUST skip their wrapper element when this returns '' — an empty
	 * `<div class="…__price">` still occupies layout.
	 */
	public static function display( int $class_id, ?string $currency = null ): string {
		if ( ! self::is_configured( $class_id ) ) {
			return self::requires_membership( $class_id )
				? __( 'Members only', 'gather-grove-booking' )
				: '';
		}

		$currency = null !== $currency
			? $currency
			: (string) SettingsManager::get( 'general.currency', 'USD' );

		if ( self::is_pwyw( $class_id ) ) {
			return sprintf(
				/* translators: %s: formatted minimum / suggested price */
				__( 'From %s', 'gather-grove-booking' ),
				CurrencyHelper::format( self::pwyw_floor( $class_id ), $currency )
			);
		}

		// Enrollment course that also sells single sessions (rule 155): show
		// both numbers. Every surface calling this renders one row PER SESSION,
		// so the series price on its own reads as the cost of that one night —
		// the exact misread this feature exists to fix. PWYW returns above, so
		// there is no "From X / Y drop-in" ambiguity to resolve here.
		if ( self::allows_dropin_alongside( $class_id ) ) {
			$dropin = (float) get_post_meta( $class_id, 'gg_class_price_dropin', true );
			if ( $dropin > 0 ) {
				// Series closed, drop-ins open (rule 230): the series price is
				// no longer for sale, so advertising it would quote a price
				
				
				// strips the call with it.
				$series_closed = false;
				
				if ( $series_closed ) {
					return sprintf(
						/* translators: %s: formatted single-session price */
						__( '%s drop-in', 'gather-grove-booking' ),
						CurrencyHelper::format( $dropin, $currency )
					);
				}

				return sprintf(
					/* translators: 1: formatted full-course price  2: formatted single-session price */
					__( '%1$s series · %2$s drop-in', 'gather-grove-booking' ),
					CurrencyHelper::format( self::amount( $class_id ), $currency ),
					CurrencyHelper::format( $dropin, $currency )
				);
			}
		}

		$amount = self::amount( $class_id );
		if ( $amount <= 0.0 ) {
			return __( 'Free', 'gather-grove-booking' );
		}

		return CurrencyHelper::format( $amount, $currency );
	}

	/**
	 * What one drop-in seat on a session costs before any member price or
	 * promo — the class's `gg_class_price_dropin` through the
	 * `gather_grove_booking_price` filter. The ONE reader the booking form's
	 * charge (BookingsController) and an added seat (rule 182) share, so a
	 * studio's price filter prices both.
	 *
	 * @param int $class_id   The ggrove_class post id.
	 * @param int $session_id The session (passed to the filter).
	 * @param int $user_id    The WP user buying (passed to the filter).
	 */
	public static function dropin_for_session( int $class_id, int $session_id, int $user_id ): float {
		$price = $class_id > 0 ? (float) get_post_meta( $class_id, 'gg_class_price_dropin', true ) : 0.0;

		/** Filter the resolved session price before payment intent creation. */
		return (float) apply_filters( 'gather_grove_booking_price', $price, $session_id, $user_id );
	}

	/**
	 * Why a Pay-What-You-Want amount is refused for this class, or null when
	 * it is fine (rule 135). The bounds the booking form enforces: $0 only
	 * when the class allows free ({@see self::allows_free()}); otherwise at
	 * least max( Stripe's $0.50, the class minimum ); never above a set
	 * maximum.
	 *
	 * @return array{code:string, message:string}|null
	 */
	public static function pwyw_refusal( int $class_id, float $chosen ): ?array {
		$chosen = round( $chosen, 2 );
		$min    = (float) get_post_meta( $class_id, 'gg_class_pwyw_min', true );
		$max    = (float) get_post_meta( $class_id, 'gg_class_pwyw_max', true );

		if ( ! ( $chosen <= 0.0 && self::allows_free( $class_id ) ) ) {
			$effective_min = max( 0.50, $min );
			if ( $chosen < $effective_min ) {
				return [
					'code'    => 'gg_pwyw_below_min',
					'message' => sprintf(
						/* translators: %s: minimum amount with currency, e.g. "$0.50" */
						__( 'Minimum amount is %s. Please increase the amount.', 'gather-grove-booking' ),
						CurrencyHelper::site( (float) $effective_min )
					),
				];
			}
		}
		if ( $max > 0 && $chosen > $max ) {
			return [
				'code'    => 'gg_pwyw_above_max',
				'message' => sprintf(
					/* translators: %s: maximum amount with currency, e.g. "$100.00" */
					__( 'Maximum amount is %s. Please reduce the amount.', 'gather-grove-booking' ),
					CurrencyHelper::site( (float) $max )
				),
			];
		}

		return null;
	}
}
