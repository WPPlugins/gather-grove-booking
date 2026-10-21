<?php
/**
 * The band of a sliding scale — the pure arithmetic and wording shared by
 * class sliding scales (rule 135, FREE) and package / membership sliding
 *
 * Takes plain numbers, never a post id, so it reads no meta and knows
 * nothing about classes or packages. That is what lets both sides share it:
 * the wp.org build, so the free class code could never call it — and before
 * 1.258.0 the two sides each carried their own copy of the band label and
 * the floor check, which had already drifted ("From $15" on a class card,
 * "$15.00 – $30.00" on a package card for the same band).
 *
 * free build; `bin/check-dangling.php` fails `bin/build-zip.sh --org` if it
 * ever names a stripped class.
 *
 * Vocabulary: the member-facing name is **sliding scale**, never "pay what
 * you want" (docs/pwyw-memberships-spec.md). Internal keys keep `pwyw`.
 *
 * @package GatherGrove\Booking\Utilities
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Utilities;

use GatherGrove\Booking\Admin\Settings\SettingsManager;

defined( 'ABSPATH' ) || exit;

final class SlidingBand {

	/**
	 * Stripe will not process a charge below 50 cents, so a band whose floor
	 * is lower still cannot take $0.25 (rule 135). A true $0 is a different
	 * thing — no payment at all — and is only allowed on an explicit opt-in.
	 */
	public const STRIPE_MINIMUM = 0.50;

	/**
	 * The lowest amount anyone can actually pay: 0 when the band allows free,
	 * otherwise the studio's minimum lifted to Stripe's floor.
	 *
	 * @param float $min         The studio's minimum (0 = none set).
	 * @param bool  $allows_free Whether a genuine $0 is allowed.
	 */
	public static function floor( float $min, bool $allows_free ): float {
		if ( $allows_free ) {
			return 0.0;
		}

		return max( self::STRIPE_MINIMUM, $min );
	}

	/**
	 * The band as display text:
	 *
	 *   "$10.00 – $30.00"                       both ends set
	 *   "$10.00+"                               no ceiling
	 *   "Up to $30.00"                          no floor, $0 not allowed
	 *   "Free, or pay what you can up to $30.00" no floor, $0 allowed
	 *   "Free, or pay what you can"             no floor, no ceiling, $0 allowed
	 *   "Pay what you can"                      no floor, no ceiling
	 *
	 * A floor set below Stripe's minimum is shown lifted to it — the band a
	 * payer can actually use. A scale that starts at nothing reads as a
	 * ceiling ("Up to"), never as "$0.50 – …": that technicality belongs at
	 * the point of payment, not on the card.
	 *
	 * @param float       $min         Studio minimum; 0 = none.
	 * @param float       $max         Studio maximum; 0 = no ceiling.
	 * @param bool        $allows_free Whether a genuine $0 is allowed.
	 * @param string|null $currency    ISO code; null = the studio's currency.
	 */
	public static function label( float $min, float $max, bool $allows_free, ?string $currency = null ): string {
		$no_floor = $min <= 0.0;
		$no_cap   = $max <= 0.0;

		// A scale with no floor AND no ceiling is not a range at all.
		if ( $no_floor && $no_cap && ! $allows_free ) {
			return __( 'Pay what you can', 'gather-grove-booking' );
		}

		// Once the band genuinely accepts $0, say so — "Free" is the part a
		// payer in that position needs to read.
		if ( $no_floor && $allows_free ) {
			return $no_cap
				? __( 'Free, or pay what you can', 'gather-grove-booking' )
				: sprintf(
					/* translators: %s: formatted maximum amount, e.g. $1,000.00 */
					__( 'Free, or pay what you can up to %s', 'gather-grove-booking' ),
					self::money( $max, $currency )
				);
		}

		if ( $no_floor ) {
			return sprintf(
				/* translators: %s: formatted maximum amount, e.g. $1,000.00 */
				__( 'Up to %s', 'gather-grove-booking' ),
				self::money( $max, $currency )
			);
		}

		$low = self::money( max( self::STRIPE_MINIMUM, $min ), $currency );

		if ( $no_cap ) {
			/* translators: %s: formatted minimum amount, e.g. $500.00 */
			return sprintf( __( '%s+', 'gather-grove-booking' ), $low );
		}

		return sprintf(
			/* translators: 1: formatted minimum amount, 2: formatted maximum amount */
			__( '%1$s – %2$s', 'gather-grove-booking' ),
			$low,
			self::money( $max, $currency )
		);
	}

	/**
	 * The band as a bare range, for price slots (1.260.1):
	 *
	 *   "$10 – $30"          both ends set
	 *   "$0 – $1,000"        no floor, $0 allowed, a ceiling
	 *   "$10+"               no ceiling
	 *   "Up to $30"          no floor, $0 not allowed
	 *   "Pay what you can"   no floor, no ceiling
	 *
	 * Whole amounts drop their cents ({@see CurrencyHelper::format_short()});
	 * "$12.50" keeps them. The sentence form ({@see self::label()}) — "Free,
	 * or pay what you can up to $1,000.00" — ran straight off a package
	 * card in the 28px price style (1.258.0 regression). The card already
	 * names the scale and carries the note, so the slot only needs numbers;
	 * the sentence stays for help text and option labels.
	 *
	 * @param float       $min         Studio minimum; 0 = none.
	 * @param float       $max         Studio maximum; 0 = no ceiling.
	 * @param bool        $allows_free Whether a genuine $0 is allowed.
	 * @param string|null $currency    ISO code; null = the studio's currency.
	 */
	public static function compact( float $min, float $max, bool $allows_free, ?string $currency = null ): string {
		$no_floor = $min <= 0.0;
		$no_cap   = $max <= 0.0;

		if ( $no_floor && $no_cap ) {
			return __( 'Pay what you can', 'gather-grove-booking' );
		}

		if ( $no_floor && ! $allows_free ) {
			return sprintf(
				/* translators: %s: formatted maximum amount, e.g. $30 */
				__( 'Up to %s', 'gather-grove-booking' ),
				self::money_short( $max, $currency )
			);
		}

		$low = self::money_short( $no_floor ? 0.0 : max( self::STRIPE_MINIMUM, $min ), $currency );

		if ( $no_cap ) {
			/* translators: %s: formatted minimum amount, e.g. $500.00 */
			return sprintf( __( '%s+', 'gather-grove-booking' ), $low );
		}

		return sprintf(
			/* translators: 1: formatted minimum amount, 2: formatted maximum amount */
			__( '%1$s – %2$s', 'gather-grove-booking' ),
			$low,
			self::money_short( $max, $currency )
		);
	}

	/**
	 * The band with its name in front — "Sliding scale · $10.00 – $30.00".
	 * For surfaces with room to say what the numbers are (class cards, the
	 * class page); compact cells show {@see self::label()} alone. Pass
	 * `$compact = true` for the bare-range form ({@see self::compact()}):
	 * "Sliding scale · $0 – $30".
	 *
	 * @param float       $min         Studio minimum; 0 = none.
	 * @param float       $max         Studio maximum; 0 = no ceiling.
	 * @param bool        $allows_free Whether a genuine $0 is allowed.
	 * @param string|null $currency    ISO code; null = the studio's currency.
	 */
	public static function labelled( float $min, float $max, bool $allows_free, ?string $currency = null, bool $compact = false ): string {
		return sprintf(
			/* translators: %s: the sliding-scale band, e.g. "$10.00 – $30.00" or "Up to $30.00" */
			__( 'Sliding scale · %s', 'gather-grove-booking' ),
			$compact
				? self::compact( $min, $max, $allows_free, $currency )
				: self::label( $min, $max, $allows_free, $currency )
		);
	}

	/**
	 * Why an amount is refused by the band, or null when it is fine.
	 *
	 * Codes are the ones every sliding-scale surface has always returned —
	 * `gg_pwyw_below_min` / `gg_pwyw_above_max` — so the frontend treats a
	 * class and a package refusal the same. `limit` is the bound that was
	 * crossed, for callers that word their own message (packages do);
	 * `message` is the class wording.
	 *
	 * $0 passes only when the band allows free; any other amount must clear
	 * max( Stripe's $0.50, the minimum ) and stay at or under a set maximum.
	 * A negative amount is below the floor, never "free".
	 *
	 * @param float $amount      The amount offered, per seat.
	 * @param float $min         Studio minimum; 0 = none.
	 * @param float $max         Studio maximum; 0 = no ceiling.
	 * @param bool  $allows_free Whether a genuine $0 is allowed.
	 * @return array{code:string, limit:float, message:string}|null
	 */
	public static function validate( float $amount, float $min, float $max, bool $allows_free ): ?array {
		$amount = round( $amount, 2 );

		if ( ! ( $allows_free && 0.0 === $amount ) ) {
			$floor = max( self::STRIPE_MINIMUM, $min );
			if ( $amount < $floor ) {
				return [
					'code'    => 'gg_pwyw_below_min',
					'limit'   => (float) $floor,
					'message' => sprintf(
						/* translators: %s: minimum amount with currency, e.g. "$0.50" */
						__( 'Minimum amount is %s. Please increase the amount.', 'gather-grove-booking' ),
						CurrencyHelper::site( (float) $floor )
					),
				];
			}
		}

		if ( $max > 0.0 && $amount > $max ) {
			return [
				'code'    => 'gg_pwyw_above_max',
				'limit'   => $max,
				'message' => sprintf(
					/* translators: %s: maximum amount with currency, e.g. "$100.00" */
					__( 'Maximum amount is %s. Please reduce the amount.', 'gather-grove-booking' ),
					CurrencyHelper::site( $max )
				),
			];
		}

		return null;
	}

	/**
	 * The nearest amount the band accepts — so a suggested amount, a pre-fill
	 * or a fallback can never be one {@see self::validate()} would refuse
	 * (1.259.0). $0 stays $0 when the band allows free; anything else is
	 * lifted to max( Stripe's $0.50, the minimum ) and capped at a set
	 * maximum. A negative amount reads as $0 (free band) or the floor.
	 *
	 * @param float $amount      The amount to fit.
	 * @param float $min         Studio minimum; 0 = none.
	 * @param float $max         Studio maximum; 0 = no ceiling.
	 * @param bool  $allows_free Whether a genuine $0 is allowed.
	 */
	public static function clamp( float $amount, float $min, float $max, bool $allows_free ): float {
		$amount = round( $amount, 2 );

		if ( $allows_free && $amount <= 0.0 ) {
			return 0.0;
		}

		$amount = max( max( self::STRIPE_MINIMUM, $min ), $amount );

		if ( $max > 0.0 && $amount > $max ) {
			$amount = $max;
		}

		return round( $amount, 2 );
	}

	/**
	 * The explanation shown beside a band, with `{min}`, `{max}` and
	 * `{suggested}` filled in. A blank `$stored` falls back to shipped copy:
	 * a band with no explanation makes people guess, low out of uncertainty
	 * or high out of guilt.
	 *
	 * @param string      $stored    The studio's own note ('' = default copy).
	 * @param float       $min       Studio minimum; 0 = none.
	 * @param float       $max       Studio maximum; 0 = no ceiling.
	 * @param float       $suggested The suggested amount.
	 * @param string|null $currency  ISO code; null = the studio's currency.
	 */
	public static function note_text( string $stored, float $min, float $max, float $suggested, ?string $currency = null ): string {
		$stored = trim( $stored );

		$note = '' !== $stored
			? $stored
			: __( 'This is a sliding scale. Everyone pays what they can within this range, and the range is set so the program covers its costs when it averages out. Choosing the lower end does not take anything from anyone; choosing the higher end helps hold a place open for someone who cannot. We will never ask you to explain your number.', 'gather-grove-booking' );

		return strtr(
			$note,
			[
				'{min}'       => self::money( max( self::STRIPE_MINIMUM, $min ), $currency ),
				'{max}'       => $max > 0.0 ? self::money( $max, $currency ) : '',
				'{suggested}' => self::money( $suggested, $currency ),
			]
		);
	}

	/**
	 * {@see self::money()} with whole amounts shown without cents.
	 */
	private static function money_short( float $amount, ?string $currency ): string {
		return CurrencyHelper::format_short(
			$amount,
			null !== $currency ? $currency : (string) SettingsManager::get( 'general.currency', 'USD' )
		);
	}

	/**
	 * Formats an amount in the given currency, or the studio's when null.
	 */
	private static function money( float $amount, ?string $currency ): string {
		return CurrencyHelper::format(
			$amount,
			null !== $currency ? $currency : (string) SettingsManager::get( 'general.currency', 'USD' )
		);
	}
}
