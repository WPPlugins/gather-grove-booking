<?php
/**
 * ClientDashboardDefaults — the settings ClientDashboardRenderer renders with when nothing overrides
 * them: the ClientDashboardWidget control defaults, captured from Elementor so a shortcode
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

final class ClientDashboardDefaults {

	/**
	 * @return array<string, mixed>
	 */
	public static function get(): array {
		return [
			'show_upcoming'                => 'yes',
			'show_past'                    => 'yes',
			'show_packages'                => 'yes',
			'show_memberships'             => 'yes',
			'show_enrollments'             => 'yes',
			'show_waivers'                 => 'yes',
			'show_waitlist'                => 'yes',
			'show_profile'                 => 'yes',
			'show_notification_prefs'      => 'yes',
			'show_household'               => 'yes',
			'show_gift_card_redeem'        => 'yes',
			'show_client_name'             => 'yes',
			'greeting_text'                => esc_html__( 'Hi,', 'gather-grove-booking' ),
			'upcoming_limit'               => 5,
			'past_limit'                   => 10,
			'login_message'                => esc_html__( 'Please log in to view your bookings and account details.', 'gather-grove-booking' ),
			'empty_upcoming_text'          => sprintf( /* translators: 1: plural label e.g. "classes", 2: singular label e.g. "class" */ esc_html__( 'No upcoming %1$s. Book a %2$s today!', 'gather-grove-booking' ), mb_strtolower( \GatherGrove\Booking\Utilities\LabelHelper::class_plural() ), mb_strtolower( \GatherGrove\Booking\Utilities\LabelHelper::class_singular() ) ),
			'empty_past_text'              => esc_html__( 'No past bookings yet.', 'gather-grove-booking' ),
			'show_logout'                  => 'yes',
			'logout_button_text'           => esc_html__( 'Log out', 'gather-grove-booking' ),
			'logout_redirect_url'          => [
				'url'               => '',
				'is_external'       => '',
				'nofollow'          => '',
				'custom_attributes' => '',
			],
			'show_instructor_link'         => 'yes',
			'instructor_link_text'         => esc_html__( 'Instructor Portal', 'gather-grove-booking' ),
			'tab_label_bookings'           => '',
			'tab_label_profile'            => '',
			'tab_label_household'          => '',
			'tab_label_notifications'      => '',
			'tab_label_gift_card'          => '',
			'tab_label_waivers'            => '',
			'tab_label_documents'          => '',
			'tab_label_library'            => '',
			'gg_palette'                   => 'inherit',
			'gg_editor_preview_state'      => 'bookings',
			'gg_preview_interactive_state' => '',
		];
	}
}
