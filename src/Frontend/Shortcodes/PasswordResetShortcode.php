<?php
/**
 * [gather_grove_password_reset] — "forgot password" request + choose a new
 * password, on any page, without Elementor. Same body as the Password Reset
 * widget (Render\PasswordResetRenderer). Point the Password Reset page setting
 * at the page that holds it.
 *
 * @package GatherGrove\Booking\Frontend\Shortcodes
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Frontend\Shortcodes;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Render\PasswordResetRenderer;

final class PasswordResetShortcode {

	use RendersWidgetShortcode;

	public const TAG = 'gather_grove_password_reset';

	/**
	 * @return array<string, array<string, mixed>>
	 */
	public static function attributes(): array {
		$d       = PasswordResetRenderer::defaults();
		$request = __( 'Ask for a link', 'gather-grove-booking' );
		$reset   = __( 'Choose a new password', 'gather-grove-booking' );

		return [
			'request_heading' => ShortcodeAttributes::words( 'request_heading_text', __( 'Heading', 'gather-grove-booking' ), $d, $request ),
			'request_intro'   => ShortcodeAttributes::words( 'request_intro_text', __( 'Intro', 'gather-grove-booking' ), $d, $request, 'textarea' ),
			'email_label'     => ShortcodeAttributes::words( 'request_email_label', __( 'Email label', 'gather-grove-booking' ), $d, $request ),
			'request_button'  => ShortcodeAttributes::words( 'request_submit_text', __( 'Button', 'gather-grove-booking' ), $d, $request ),
			'request_success' => ShortcodeAttributes::words( 'request_success_text', __( 'After sending', 'gather-grove-booking' ), $d, $request, 'textarea' ),
			'back_link'       => ShortcodeAttributes::words( 'request_back_link_text', __( 'Back-to-login link', 'gather-grove-booking' ), $d, $request ),
			'reset_heading'   => ShortcodeAttributes::words( 'reset_heading_text', __( 'Heading', 'gather-grove-booking' ), $d, $reset ),
			'reset_intro'     => ShortcodeAttributes::words( 'reset_intro_text', __( 'Intro', 'gather-grove-booking' ), $d, $reset, 'textarea' ),
			'password_label'  => ShortcodeAttributes::words( 'reset_password_label', __( 'Password label', 'gather-grove-booking' ), $d, $reset ),
			'confirm_label'   => ShortcodeAttributes::words( 'reset_confirm_label', __( 'Confirm label', 'gather-grove-booking' ), $d, $reset ),
			'reset_button'    => ShortcodeAttributes::words( 'reset_submit_text', __( 'Button', 'gather-grove-booking' ), $d, $reset ),
			'reset_success'   => ShortcodeAttributes::words( 'reset_success_text', __( 'After saving', 'gather-grove-booking' ), $d, $reset, 'textarea' ),
			'sign_in_text'    => ShortcodeAttributes::words( 'reset_login_cta_text', __( 'Sign-in button', 'gather-grove-booking' ), $d, $reset ),
		] + ShortcodeAttributes::palette_attribute();
	}

	/** @return class-string */
	private static function renderer(): string {
		return PasswordResetRenderer::class;
	}

	/** @return list<string> */
	private static function scripts(): array {
		return [ 'gather-grove-booking-core', 'gather-grove-reset' ];
	}

	/** @return list<string> */
	private static function styles(): array {
		return [ 'gather-grove-booking' ];
	}
}
