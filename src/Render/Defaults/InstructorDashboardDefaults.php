<?php
/**
 * InstructorDashboardDefaults — the settings InstructorDashboardRenderer renders with when nothing overrides
 * them: the InstructorDashboardWidget control defaults, captured from Elementor so a shortcode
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

final class InstructorDashboardDefaults {

	/**
	 * @return array<string, mixed>
	 */
	public static function get(): array {
		return [
			'days_ahead'                   => 30,
			'show_range_filter'            => 'yes',
			'show_cancelled'               => '',
			'show_roster'                  => 'yes',
			'show_walk_in'                 => 'yes',
			'show_roster_contact'          => 'yes',
			'show_cancel_class'            => 'yes',
			'show_find_a_sub'              => '',
			'show_roster_payment'          => '',
			'show_message_class'           => 'yes',
			'show_profile_tab'             => 'yes',
			'show_location'                => 'yes',
			'show_enrolled_count'          => 'yes',
			'empty_message'                => esc_html__( 'You have no upcoming sessions.', 'gather-grove-booking' ),
			'login_message'                => esc_html__( 'Please log in to view your schedule.', 'gather-grove-booking' ),
			'login_button_text'            => esc_html__( 'Log in →', 'gather-grove-booking' ),
			'show_logout'                  => 'yes',
			'logout_button_text'           => esc_html__( 'Log out', 'gather-grove-booking' ),
			'logout_redirect_url'          => [
				'url'               => '',
				'is_external'       => '',
				'nofollow'          => '',
				'custom_attributes' => '',
			],
			'show_account_link'            => 'yes',
			'account_link_text'            => esc_html__( 'My Account', 'gather-grove-booking' ),
			'gg_palette'                   => 'inherit',
			'gg_editor_preview_state'      => 'dashboard',
			'gg_preview_interactive_state' => '',
		];
	}
}
