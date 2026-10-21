<?php
/**
 * The sliding-scale amount input on the booking form and the enrollment
 * panel (rule 135, 1.259.0).
 *
 * One renderer for both, so the pre-fill, the min/max attributes, the band
 * helper, the studio's note and — on a per-seat form — the live
 * "$15.00 × 3 seats = $45.00" line cannot drift apart. Before 1.259.0 the
 * drop-in form and the enrollment panel each carried their own copy of this
 * block.
 *
 * ⚠ The pre-fill and the `min` attribute move together (rule 135): a value
 * the browser considers invalid blocks submit on a form nobody has touched.
 * Callers pass `ClassPrice::suggested()`, which is always inside the band.
 *
 * FREE: used by the drop-in form, which ships in the wp.org build. Must not
 *
 * @package GatherGrove\Booking\Frontend
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Frontend;

use GatherGrove\Booking\Utilities\CurrencyHelper;
use GatherGrove\Booking\Utilities\SlidingBand;

defined( 'ABSPATH' ) || exit;

final class SlidingAmountField {

	/** Per-seat amount on the drop-in booking form (× seats). */
	public const SCOPE_SEAT = 'seat';

	/** Whole-course amount on the enrollment panel (one payment). */
	public const SCOPE_COURSE = 'course';

	/** Tags html() emits — for wp_kses() at the echo site. */
	public const ALLOWED_HTML = [
		'div'   => [ 'class' => true, 'id' => true ],
		'label' => [ 'class' => true, 'for' => true ],
		'input' => [
			'type'      => true,
			'id'        => true,
			'name'      => true,
			'class'     => true,
			'value'     => true,
			'step'      => true,
			'min'       => true,
			'max'       => true,
			'inputmode' => true,
		],
		'p'     => [
			'class'               => true,
			'hidden'              => true,
			'aria-live'           => true,
			'data-gg-seats-total' => true,
			'data-template'       => true,
		],
	];

	/**
	 * The field's markup.
	 *
	 * @param string $scope       self::SCOPE_SEAT or self::SCOPE_COURSE.
	 * @param float  $min         Studio minimum; 0 = none.
	 * @param float  $max         Studio maximum; 0 = no ceiling.
	 * @param bool   $allows_free Whether a genuine $0 is allowed.
	 * @param float  $suggested   Pre-fill — ClassPrice::suggested().
	 * @param string $note        The explanation under the input — ClassPrice::note(); '' = none.
	 */
	public static function html( string $scope, float $min, float $max, bool $allows_free, float $suggested, string $note = '' ): string {
		$course = self::SCOPE_COURSE === $scope;

		$min_attr  = $allows_free ? '0.00' : number_format( SlidingBand::floor( $min, false ), 2, '.', '' );
		$max_attr  = $max > 0 ? number_format( $max, 2, '.', '' ) : '';
		$value     = number_format( SlidingBand::clamp( $suggested, $min, $max, $allows_free ), 2, '.', '' );
		$symbol    = trim( CurrencyHelper::symbol( CurrencyHelper::site_currency() ) );
		$helper    = self::helper( $course, $min, $max, $allows_free );

		if ( $course ) {
			$wrapper = '<div class="gg-booking-form-row gg-booking-form__field--pwyw" id="gg-booking-enrollment-pwyw-wrapper">';
			$label   = '<label for="gg-booking-enrollment-chosen-amount">' . esc_html(
				sprintf(
					/* translators: %s: currency symbol, e.g. "$" or "€" */
					__( 'Amount (%s)', 'gather-grove-booking' ),
					$symbol
				)
			) . '</label>';
			$input_id    = 'gg-booking-enrollment-chosen-amount';
			$input_class = 'gg-booking-form__input--pwyw';
		} else {
			$wrapper = '<div class="gg-booking-booking-form__field gg-booking-form__field--pwyw" id="gg-booking-pwyw-wrapper">';
			$label   = '<label class="gg-booking-booking-form__label" for="gg-booking-chosen-amount">' . esc_html(
				sprintf(
					/* translators: %s: currency symbol, e.g. "$" or "€" */
					__( 'Amount per seat (%s)', 'gather-grove-booking' ),
					$symbol
				)
			) . '</label>';
			$input_id    = 'gg-booking-chosen-amount';
			$input_class = 'gg-booking-booking-form__input gg-booking-form__input--pwyw';
		}

		$out  = $wrapper . $label;
		$out .= '<input type="number" id="' . esc_attr( $input_id ) . '" name="chosen_amount" class="' . esc_attr( $input_class ) . '"';
		$out .= ' value="' . esc_attr( $value ) . '" step="0.01" min="' . esc_attr( $min_attr ) . '"';
		if ( '' !== $max_attr ) {
			$out .= ' max="' . esc_attr( $max_attr ) . '"';
		}
		$out .= ' inputmode="decimal" />';
		$out .= '<p class="gg-booking-form__help">' . esc_html( $helper ) . '</p>';

		if ( '' !== trim( $note ) ) {
			$out .= '<p class="gg-booking-form__help gg-booking-sliding-note">' . esc_html( $note ) . '</p>';
		}

		// Per-seat only: the booking JS fills this in whenever more than one
		// seat is booked, from the amount typed and the seats stepper — so
		// "per seat" is never a sum the booker has to do in their head.
		if ( ! $course ) {
			$out .= '<p class="gg-booking-form__help gg-booking-sliding-seats-total" data-gg-seats-total aria-live="polite" hidden'
				. ' data-template="' . esc_attr(
					/* translators: 1: amount per seat with currency (e.g. "$15.00"), 2: number of seats (always 2 or more), 3: total with currency (e.g. "$45.00") */
					__( '%1$s × %2$s seats = %3$s', 'gather-grove-booking' )
				) . '"></p>';
		}

		$out .= '</div>';

		return $out;
	}

	/**
	 * The band in a sentence, said before anyone types — a refusal after the
	 * fact (25 cents on a free band) is the worse experience.
	 */
	private static function helper( bool $course, float $min, float $max, bool $allows_free ): string {
		$floor = CurrencyHelper::site( SlidingBand::floor( $min, false ) );

		if ( $allows_free ) {
			if ( $course ) {
				return $max > 0
					? sprintf(
						/* translators: 1: maximum amount with currency (e.g. "$400.00"), 2: smallest card payment with currency (e.g. "$0.50") */
						__( 'Free, or pay what you can up to %1$s for the whole course. Any amount you do give must be at least %2$s.', 'gather-grove-booking' ),
						CurrencyHelper::site( $max ),
						CurrencyHelper::site( SlidingBand::STRIPE_MINIMUM )
					)
					: sprintf(
						/* translators: %s: smallest card payment with currency, e.g. "$0.50" */
						__( 'Free, or pay what you can for the whole course. Any amount you do give must be at least %s.', 'gather-grove-booking' ),
						CurrencyHelper::site( SlidingBand::STRIPE_MINIMUM )
					);
			}

			return $max > 0
				? sprintf(
					/* translators: 1: maximum amount with currency (e.g. "$40.00"), 2: smallest card payment with currency (e.g. "$0.50") */
					__( 'Free, or pay what you can up to %1$s per seat. Any amount you do give must be at least %2$s.', 'gather-grove-booking' ),
					CurrencyHelper::site( $max ),
					CurrencyHelper::site( SlidingBand::STRIPE_MINIMUM )
				)
				: sprintf(
					/* translators: %s: smallest card payment with currency, e.g. "$0.50" */
					__( 'Free, or pay what you can per seat. Any amount you do give must be at least %s.', 'gather-grove-booking' ),
					CurrencyHelper::site( SlidingBand::STRIPE_MINIMUM )
				);
		}

		if ( $max > 0 ) {
			return $course
				? sprintf(
					/* translators: 1: minimum amount with currency (e.g. "$100.00"), 2: maximum amount with currency */
					__( 'Pay between %1$s and %2$s for the whole course.', 'gather-grove-booking' ),
					$floor,
					CurrencyHelper::site( $max )
				)
				: sprintf(
					/* translators: 1: minimum amount with currency (e.g. "$10.00"), 2: maximum amount with currency */
					__( 'Pay between %1$s and %2$s per seat.', 'gather-grove-booking' ),
					$floor,
					CurrencyHelper::site( $max )
				);
		}

		return $course
			? sprintf(
				/* translators: %s: minimum amount with currency, e.g. "$100.00" */
				__( 'Pay %s or more for the whole course.', 'gather-grove-booking' ),
				$floor
			)
			: sprintf(
				/* translators: %s: minimum amount with currency, e.g. "$10.00" */
				__( 'Pay %s or more per seat.', 'gather-grove-booking' ),
				$floor
			);
	}
}
