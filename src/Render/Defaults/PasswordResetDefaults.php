<?php
/**
 * PasswordResetDefaults — the settings PasswordResetRenderer renders with when nothing overrides
 * them: the PasswordResetWidget control defaults, captured from Elementor so a shortcode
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

final class PasswordResetDefaults {

	/**
	 * @return array<string, mixed>
	 */
	public static function get(): array {
		return [
			'request_heading_text'         => esc_html__( 'Reset your password', 'gather-grove-booking' ),
			'request_intro_text'           => esc_html__( 'Enter your email address and we\'ll send you a link to choose a new password.', 'gather-grove-booking' ),
			'request_email_label'          => esc_html__( 'Email', 'gather-grove-booking' ),
			'request_submit_text'          => esc_html__( 'Send Reset Link', 'gather-grove-booking' ),
			'request_success_text'         => esc_html__( 'If an account exists for that email, a reset link has been sent. Check your inbox (and your spam folder) for further instructions.', 'gather-grove-booking' ),
			'request_back_link_text'       => esc_html__( '← Back to login', 'gather-grove-booking' ),
			'gg_palette'                   => 'inherit',
			'reset_heading_text'           => esc_html__( 'Choose a new password', 'gather-grove-booking' ),
			'reset_intro_text'             => esc_html__( 'Pick a strong password you don\'t use elsewhere. Minimum 8 characters.', 'gather-grove-booking' ),
			'reset_password_label'         => esc_html__( 'New password', 'gather-grove-booking' ),
			'reset_confirm_label'          => esc_html__( 'Confirm new password', 'gather-grove-booking' ),
			'reset_submit_text'            => esc_html__( 'Save New Password', 'gather-grove-booking' ),
			'reset_success_text'           => esc_html__( 'Your password has been reset. You can now sign in with your new password.', 'gather-grove-booking' ),
			'reset_login_cta_text'         => esc_html__( 'Sign In', 'gather-grove-booking' ),
			'gg_editor_preview_state'      => 'request',
			'gg_editor_show_hint'          => '',
			'gg_preview_interactive_state' => '',
		];
	}
}
