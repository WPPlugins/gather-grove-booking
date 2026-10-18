<?php
/**
 * LoginDefaults — the settings LoginRenderer renders with when nothing overrides
 * them: the LoginWidget control defaults, captured from Elementor so a shortcode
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

final class LoginDefaults {

	/**
	 * @return array<string, mixed>
	 */
	public static function get(): array {
		return [
			'display_mode'                 => 'inline',
			'logged_out_style'             => 'button',
			'modal_vertical_position'      => null,
			'gg_palette'                   => 'inherit',
			'signin_method'                => 'password',
			'show_heading'                 => 'yes',
			'heading_text'                 => esc_html__( 'Welcome back', 'gather-grove-booking' ),
			'show_intro'                   => '',
			'intro_text'                   => null,
			'email_label'                  => esc_html__( 'Username or Email', 'gather-grove-booking' ),
			'email_placeholder'            => esc_html__( 'you@example.com or your username', 'gather-grove-booking' ),
			'password_label'               => esc_html__( 'Password', 'gather-grove-booking' ),
			'show_remember'                => 'yes',
			'remember_label'               => esc_html__( 'Keep me signed in', 'gather-grove-booking' ),
			'submit_text'                  => esc_html__( 'Sign In', 'gather-grove-booking' ),
			'button_text'                  => null,
			'magic_heading_text'           => null,
			'magic_intro_text'             => null,
			'magic_email_label'            => null,
			'magic_submit_text'            => null,
			'magic_success_text'           => null,
			'magic_switch_text'            => null,
			'password_switch_text'         => null,
			'show_forgot_link'             => 'yes',
			'forgot_link_text'             => esc_html__( 'Forgot password?', 'gather-grove-booking' ),
			'forgot_link_url'              => [
				'url'               => '',
				'is_external'       => '',
				'nofollow'          => '',
				'custom_attributes' => '',
			],
			'show_signup_link'             => '',
			'signup_link_text'             => null,
			'signup_link_url'              => null,
			'default_view'                 => null,
			'register_heading_text'        => null,
			'name_label'                   => null,
			'name_placeholder'             => null,
			'register_submit_text'         => null,
			'login_switch_text'            => null,
			'logged_in_behaviour'          => 'panel',
			'greeting_template'            => esc_html__( 'Welcome back, {first_name}.', 'gather-grove-booking' ),
			'dashboard_cta_label'          => esc_html__( 'My Dashboard', 'gather-grove-booking' ),
			'show_avatar'                  => 'yes',
			'show_logout'                  => 'yes',
			'logout_label'                 => esc_html__( 'Sign out', 'gather-grove-booking' ),
			'account_menu_show_name'       => null,
			'account_menu_show_unread'     => null,
			'account_menu_items'           => null,
			'account_icon'                 => [
				'value'   => '',
				'library' => '',
			],
			'account_icon_position'        => null,
			'account_icon_only'            => null,
			'gg_editor_preview_state'      => 'form',
			'gg_editor_show_hint'          => '',
			'gg_preview_interactive_state' => '',
		];
	}
}
