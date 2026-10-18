<?php
/**
 * BookingFormDefaults — the settings BookingFormRenderer renders with when nothing overrides
 * them: the BookingFormWidget control defaults, captured from Elementor so a shortcode
 * placement looks exactly like a freshly dropped widget (works without
 * Elementor, 1.252.0).
 *
 * Generated — do not hand-edit values; regenerate with bin/gen-render-defaults.py
 * (from bin/elementor-parity-snapshot.php's defaults.json) when a widget
 * control default changes.
 * Translatable defaults stay translatable (wrapped in __() here).
 *
 * @package GatherGrove\Booking\Render\Defaults
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Render\Defaults;

defined( 'ABSPATH' ) || exit;

final class BookingFormDefaults {

	/**
	 * @return array<string, mixed>
	 */
	public static function get(): array {
		return [
			'render_mode'                  => 'inline',
			'form_title'                   => esc_html__( 'Complete Your Booking', 'gather-grove-booking' ),
			'show_title'                   => 'yes',
			'show_session_summary'         => 'yes',
			'show_phone'                   => 'yes',
			'show_notes'                   => 'yes',
			'show_promo_code'              => 'yes',
			'guest_booking_allowed'        => 'yes',
			'show_household_selector'      => 'yes',
			'success_message'              => esc_html__( 'Your booking is confirmed! Check your email for details and to set up your account.', 'gather-grove-booking' ),
			'redirect_on_success'          => '',
			'success_redirect_url'         => null,
			'gg_palette'                   => 'inherit',
			'label_first_name'             => esc_html__( 'First Name', 'gather-grove-booking' ),
			'label_last_name'              => esc_html__( 'Last Name', 'gather-grove-booking' ),
			'label_email'                  => esc_html__( 'Email Address', 'gather-grove-booking' ),
			'label_phone'                  => esc_html__( 'Phone (optional)', 'gather-grove-booking' ),
			'label_notes'                  => esc_html__( 'Notes (optional)', 'gather-grove-booking' ),
			'submit_button_text'           => esc_html__( 'Confirm Booking', 'gather-grove-booking' ),
			'gg_editor_preview_state'      => 'form',
			'gg_preview_interactive_state' => '',
		];
	}
}
