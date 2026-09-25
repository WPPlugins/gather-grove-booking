<?php
/**
 * "How would you like to pay?" on the booking form
 * (docs/alt-payment-methods-spec.md §4).
 *
 * Card first (when Stripe is connected), then every non-card option the
 * studio turned on grouped under "Other ways to pay". Renders NOTHING when
 * no method is enabled, so a Stripe-only studio sees no change at all.
 *
 * Markup only; the booking JS shows it while the drop-in option is selected,
 * and the server re-checks every choice (BookingsController, `alt_method`).
 *
 * @package GatherGrove\Booking\Frontend
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Frontend;

use GatherGrove\Booking\Services\AltPayments;

defined( 'ABSPATH' ) || exit;

final class AltPaymentChoice {

	/** Tags html() emits — for wp_kses() at the echo site. */
	public const ALLOWED_HTML = [
		'fieldset' => [ 'class' => true, 'id' => true ],
		'legend'   => [ 'class' => true ],
		'div'      => [ 'class' => true, 'role' => true, 'aria-labelledby' => true ],
		'p'        => [ 'class' => true, 'id' => true ],
		'label'    => [ 'class' => true ],
		'input'    => [ 'type' => true, 'name' => true, 'value' => true, 'checked' => true ],
	];

	/**
	 * The fieldset, or '' when there is nothing to choose.
	 *
	 * @param float $dropin_price     Drop-in price of the session.
	 * @param bool  $pwyw_enabled     Pay-what-you-want class (price may be 0 but still owed).
	 * @param bool  $stripe_available A card gateway is connected.
	 */
	public static function html( float $dropin_price, bool $pwyw_enabled, bool $stripe_available ): string {
		$methods = AltPayments::enabled_methods();
		if ( [] === $methods || ( $dropin_price <= 0.00 && ! $pwyw_enabled ) ) {
			return '';
		}

		$html  = '<fieldset class="gg-booking-alt-pay" id="gg-booking-alt-pay">';
		$html .= '<legend class="gg-booking-alt-pay__legend">' . esc_html__( 'How would you like to pay?', 'gather-grove-booking' ) . '</legend>';

		// The default choice. With a card gateway it is Card. Without one it
		// is paying at the door — unless the studio offers Pay in person,
		// which then IS that choice (checked below) rather than a duplicate.
		$has_in_person = in_array( AltPayments::IN_PERSON, $methods, true );
		if ( $stripe_available ) {
			$html .= self::radio( '', __( 'Card', 'gather-grove-booking' ), true );
		} elseif ( ! $has_in_person ) {
			$html .= self::radio( '', __( 'Pay in person', 'gather-grove-booking' ), true );
		}

		$html .= '<div class="gg-booking-alt-pay__group" role="group" aria-labelledby="gg-booking-alt-pay-other">';
		$html .= '<p class="gg-booking-alt-pay__heading" id="gg-booking-alt-pay-other">' . esc_html__( 'Other ways to pay', 'gather-grove-booking' ) . '</p>';
		foreach ( $methods as $method ) {
			$checked = ! $stripe_available && AltPayments::IN_PERSON === $method;
			$html   .= self::radio( $method, AltPayments::label( $method ), $checked );
		}
		$html .= '</div>';

		$html .= '<p class="gg-booking-alt-pay__hint">' . esc_html__( 'Your spot is held when you book. You\'ll see how to pay right after, and in your confirmation email.', 'gather-grove-booking' ) . '</p>';
		$html .= '</fieldset>';

		return $html;
	}

	private static function radio( string $value, string $label, bool $checked ): string {
		return sprintf(
			'<label class="gg-booking-alt-pay__option"><input type="radio" name="gg_alt_method" value="%s"%s /> %s</label>',
			esc_attr( $value ),
			$checked ? ' checked' : '',
			esc_html( $label )
		);
	}
}
