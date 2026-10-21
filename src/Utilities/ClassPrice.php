<?php
/**
 * Canonical reader for a class's *display* price.
 *
 * Resolves the price shown on cards, lists, the schedule, and the
 * `gg_class_price` dynamic tag, honoring:
 *   - Class mode (rule 109): enrollment-mode classes price from
 *     `gg_class_course_price` (the whole-course charge); every other class
 *     from `gg_class_price_dropin`.
 *   - Sliding scale (rule 135 — covering enrollment since v1.0.11; named
 *     "sliding scale", never "pay what you want", since 1.258.0): the band
 *     the booker can choose from ("$10.00 – $30.00", "Up to $30.00", …) via
 *     SlidingBand — the same wording packages use. Compact cells show the
 *     band alone; cards and the class page prefix "Sliding scale · ".
 *
 * Every widget / dynamic tag that displays a class price MUST resolve it
 * here rather than reading `gg_class_price_dropin` directly. That single-meta
 * assumption rendered "$0.00" on every enrollment class (the v1.0.11/v1.0.12
 * bug that motivated this helper).
 *
 * Display formatting goes through CurrencyHelper so it stays consistent with
 * the widgets that already use it. The `gg_class_price` dynamic tag formats
 * fixed prices itself but takes a sliding-scale class's band from here.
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
	 * Whether the class is on a sliding scale (rule 135; meta keeps the old
	 * `pwyw` name).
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
	 * The sliding-scale band as display text — "$10.00 – $30.00", "$10.00+",
	 * "Up to $30.00", "Free, or pay what you can up to $30.00" — or '' when
	 * the class is not on a sliding scale. {@see SlidingBand::label()}.
	 *
	 * Built from the band the booking form actually enforces
	 * ({@see self::pwyw_refusal()}), not from the suggested price: before
	 * 1.258.0 a class with no minimum advertised "From {drop-in price}" while
	 * accepting anything from $0.50.
	 *
	 * @param int         $class_id The ggrove_class post id.
	 * @param string|null $currency ISO code; null = the studio's currency.
	 * @param bool        $labelled True to prefix "Sliding scale · " (cards,
	 *                              the class page); false for the band alone
	 *                              (calendar / schedule / list cells).
	 * @param bool        $compact  True for the bare range in a price slot —
	 *                              "$0 – $30", not "Free, or pay what you can
	 *                              up to $30.00" ({@see SlidingBand::compact()},
	 *                              1.260.1). False keeps the sentence form for
	 *                              help text (the `sliding()` payload).
	 */
	public static function band( int $class_id, ?string $currency = null, bool $labelled = false, bool $compact = false ): string {
		if ( ! self::is_pwyw( $class_id ) ) {
			return '';
		}

		$min  = max( 0.0, (float) get_post_meta( $class_id, 'gg_class_pwyw_min', true ) );
		$max  = max( 0.0, (float) get_post_meta( $class_id, 'gg_class_pwyw_max', true ) );
		$free = self::allows_free( $class_id );

		if ( $labelled ) {
			return SlidingBand::labelled( $min, $max, $free, $currency, $compact );
		}

		return $compact
			? SlidingBand::compact( $min, $max, $free, $currency )
			: SlidingBand::label( $min, $max, $free, $currency );
	}

	/**
	 * The amount a sliding-scale class suggests — pre-filled into the amount
	 * input and charged when a booking arrives with no amount (rule 135,
	 * 1.259.0).
	 *
	 * Resolution: the studio's own `gg_class_pwyw_suggested` when set;
	 * otherwise `$base` (callers pass what they are pricing — the drop-in
	 * price through `dropin_for_session()` for a seat), defaulting to
	 * {@see self::amount()} (drop-in price, or the course price in enrollment
	 * mode). A class that allows $0 with no suggested amount of its own
	 * suggests $0 — a donation class pre-fills nothing to clear, as its form
	 * always has (1.118.0). Whatever wins is fitted into the band
	 * ({@see SlidingBand::clamp()}), so the suggestion is always an amount
	 * the class would accept. Off a sliding scale this is just the base price.
	 *
	 * No migration: a blank meta is the fallback, so every class saved before
	 * 1.259.0 suggests what it pre-filled before (lifted into the band).
	 *
	 * @param int        $class_id The ggrove_class post id.
	 * @param float|null $base     The price being replaced; null = amount().
	 */
	public static function suggested( int $class_id, ?float $base = null ): float {
		$base = null !== $base ? $base : self::amount( $class_id );

		if ( ! self::is_pwyw( $class_id ) ) {
			return $base;
		}

		$min  = max( 0.0, (float) get_post_meta( $class_id, 'gg_class_pwyw_min', true ) );
		$max  = max( 0.0, (float) get_post_meta( $class_id, 'gg_class_pwyw_max', true ) );
		$free = self::allows_free( $class_id );
		$raw  = trim( (string) get_post_meta( $class_id, 'gg_class_pwyw_suggested', true ) );

		if ( '' !== $raw && is_numeric( $raw ) ) {
			$value = (float) $raw;
		} elseif ( $free ) {
			$value = 0.0;
		} else {
			$value = $base;
		}

		return SlidingBand::clamp( $value, $min, $max, $free );
	}

	/**
	 * The explanation shown under a sliding-scale amount input — the studio's
	 * `gg_class_pwyw_note`, or SlidingBand's shipped copy when blank, with
	 * `{min}` / `{max}` / `{suggested}` filled in (1.259.0). '' when the class
	 * is not on a sliding scale.
	 *
	 * @param int         $class_id  The ggrove_class post id.
	 * @param float|null  $suggested The suggested amount shown beside it;
	 *                               null = {@see self::suggested()}.
	 * @param string|null $currency  ISO code; null = the studio's currency.
	 */
	public static function note( int $class_id, ?float $suggested = null, ?string $currency = null ): string {
		if ( ! self::is_pwyw( $class_id ) ) {
			return '';
		}

		return SlidingBand::note_text(
			(string) get_post_meta( $class_id, 'gg_class_pwyw_note', true ),
			max( 0.0, (float) get_post_meta( $class_id, 'gg_class_pwyw_min', true ) ),
			max( 0.0, (float) get_post_meta( $class_id, 'gg_class_pwyw_max', true ) ),
			null !== $suggested ? $suggested : self::suggested( $class_id ),
			$currency
		);
	}

	/**
	 * The sliding-scale band as plain numbers for an API or a staff screen —
	 * null off a sliding scale (1.259.0). `min` is the studio's minimum as
	 * stored (0 = none); `floor` is the lowest amount actually accepted
	 * ({@see SlidingBand::floor()}); `max` 0 = no ceiling.
	 *
	 * @param int $class_id The ggrove_class post id.
	 * @return array{min:float, max:float, floor:float, allows_free:bool, suggested:float, band:string, note:string}|null
	 */
	public static function sliding( int $class_id ): ?array {
		if ( ! self::is_pwyw( $class_id ) ) {
			return null;
		}

		$min       = max( 0.0, (float) get_post_meta( $class_id, 'gg_class_pwyw_min', true ) );
		$max       = max( 0.0, (float) get_post_meta( $class_id, 'gg_class_pwyw_max', true ) );
		$free      = self::allows_free( $class_id );
		$suggested = self::suggested( $class_id );

		return [
			'min'         => $min,
			'max'         => $max,
			'floor'       => SlidingBand::floor( $min, $free ),
			'allows_free' => $free,
			'suggested'   => $suggested,
			'band'        => self::band( $class_id ),
			'note'        => self::note( $class_id, $suggested ),
		];
	}

	/**
	 * Why an amount staff typed is refused on a sliding-scale class, or null
	 * when it is fine (rule 135, 1.260.0) — the front desk, Book a Client and
	 * walk-in rails. Staff may record ANY amount inside the band (up to the
	 * maximum; no ceiling when none is set), never above it, and never below
	 * the floor: taking less than the floor is what Comp and "Mark as paid"
	 * are for — the existing staff override — so the refusal says so. Null
	 * off a sliding scale (a fixed price keeps the desk's own rules).
	 *
	 * @param int   $class_id The ggrove_class post id.
	 * @param float $amount   The amount staff entered (per seat / per course).
	 * @return array{code:string, message:string}|null
	 */
	public static function staff_refusal( int $class_id, float $amount ): ?array {
		if ( ! self::is_pwyw( $class_id ) ) {
			return null;
		}

		$refusal = self::pwyw_refusal( $class_id, $amount );
		if ( null === $refusal ) {
			return null;
		}

		if ( 'gg_pwyw_below_min' === $refusal['code'] ) {
			$refusal['message'] .= ' ' . __( 'To take less on this sliding scale, book it as Comp or Mark as paid.', 'gather-grove-booking' );
		}

		return $refusal;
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
	 * schedule). A sliding-scale class renders its band ({@see self::band()})
	 * — even with no drop-in / course price set, because the band IS its
	 * price (before 1.258.0 the `is_configured()` bail hid it entirely).
	 * Pass `$labelled = true` on cards and the class page for
	 * "Sliding scale · {band}". Uses CurrencyHelper so the format matches
	 * every other widget price.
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
	public static function display( int $class_id, ?string $currency = null, bool $labelled = false ): string {
		if ( self::is_pwyw( $class_id ) ) {
			// Every display() caller is a price slot, so the bare range
			// ("$0 – $30"), never the sentence (1.260.1).
			return self::band( $class_id, $currency, $labelled, true );
		}

		if ( ! self::is_configured( $class_id ) ) {
			return self::requires_membership( $class_id )
				? __( 'Members only', 'gather-grove-booking' )
				: '';
		}

		$currency = null !== $currency
			? $currency
			: (string) SettingsManager::get( 'general.currency', 'USD' );

		// Enrollment course that also sells single sessions (rule 155): show
		// both numbers. Every surface calling this renders one row PER SESSION,
		// so the series price on its own reads as the cost of that one night —
		// the exact misread this feature exists to fix. A sliding scale returns
		// above, so there is no "band / Y drop-in" ambiguity to resolve here.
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
	 * Why a sliding-scale amount is refused for this class, or null when it
	 * is fine (rule 135) — {@see SlidingBand::validate()}. The bounds the
	 * booking form enforces: $0 only when the class allows free
	 * ({@see self::allows_free()}); otherwise at least max( Stripe's $0.50,
	 * the class minimum ); never above a set maximum. Since 1.258.0 a
	 * negative amount is refused as below the minimum even on a free-allowed
	 * class (it used to pass here and be clamped to $0 by the caller).
	 *
	 * @return array{code:string, message:string}|null
	 */
	public static function pwyw_refusal( int $class_id, float $chosen ): ?array {
		$refusal = SlidingBand::validate(
			$chosen,
			(float) get_post_meta( $class_id, 'gg_class_pwyw_min', true ),
			(float) get_post_meta( $class_id, 'gg_class_pwyw_max', true ),
			self::allows_free( $class_id )
		);

		return null === $refusal
			? null
			: [
				'code'    => $refusal['code'],
				'message' => $refusal['message'],
			];
	}
}
