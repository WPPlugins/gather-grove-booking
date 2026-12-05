<?php
/**
 * The empty "Permissions" mount a checkout prints (rule 247). The JS
 * (`assets/js/gg-booking-opt-consents.js`, window.GGOptionalConsents) fills
 * it per person from `GET /opt-consents/ask`; every string it shows is
 * carried here, translated, as a data attribute.
 *
 * Prints nothing when the studio has no active permission, so a studio that
 * never uses the feature sends no extra request and no extra markup.
 *
 * @package GatherGrove\Booking\Frontend
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Frontend;

use GatherGrove\Booking\Services\OptionalConsents;

defined( 'ABSPATH' ) || exit;

final class OptionalConsentFields {

	public static function render( string $id ): void {
		if ( [] === OptionalConsents::active() ) {
			return;
		}

		$attrs = [
			'id'                   => $id,
			'class'                => 'gg-booking-form-section gg-booking-opt-consents',
			'data-gg-opt-consents' => '1',
			'data-heading'         => __( 'Permissions', 'gather-grove-booking' ),
			'data-intro'           => __( 'Optional. Your answer never affects the booking or the membership, and you can tell the studio if you change your mind.', 'gather-grove-booking' ),
			/* translators: %s: the person's name, e.g. "For Mia" */
			'data-for'             => __( 'For %s', 'gather-grove-booking' ),
			'data-authorize'       => __( 'Authorize', 'gather-grove-booking' ),
			'data-decline'         => __( 'Do not authorize', 'gather-grove-booking' ),
			'data-later'           => __( 'Decide later', 'gather-grove-booking' ),
		];

		echo '<div';
		foreach ( $attrs as $name => $value ) {
			echo ' ' . esc_attr( $name ) . '="' . esc_attr( $value ) . '"';
		}
		echo ' hidden></div>';
	}
}
