<?php
/**
 * [gather_grove_login] — sign in / sign up (password or emailed link), and the
 * signed-in greeting or account menu, on any page, without Elementor. Same
 * body as the Login widget (Render\LoginRenderer).
 *
 *     [gather_grove_login]                       (the login page)
 *     [gather_grove_login mode="button" signed_in="account_menu"]   (a header)
 *
 * @package GatherGrove\Booking\Frontend\Shortcodes
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Frontend\Shortcodes;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Render\LoginRenderer;

final class LoginShortcode {

	use RendersWidgetShortcode;

	public const TAG = 'gather_grove_login';

	/**
	 * @return array<string, array<string, mixed>>
	 */
	public static function attributes(): array {
		$d        = LoginRenderer::defaults();
		$layout   = __( 'Layout', 'gather-grove-booking' );
		$form     = __( 'Sign-in form', 'gather-grove-booking' );
		$register = __( 'Sign-up form', 'gather-grove-booking' );
		$signed   = __( 'When signed in', 'gather-grove-booking' );

		return [
			'mode'              => [
				'type'    => 'select',
				'default' => 'inline',
				'label'   => __( 'Show as', 'gather-grove-booking' ),
				'options' => [
					'inline' => __( 'The form on the page', 'gather-grove-booking' ),
					'button' => __( 'A button that opens it', 'gather-grove-booking' ),
					'auto'   => __( 'Form on the Login page, button elsewhere', 'gather-grove-booking' ),
				],
				'setting' => 'display_mode',
				'group'   => $layout,
			],
			'button_style'      => [
				'type'    => 'select',
				'default' => 'button',
				'label'   => __( 'Button or link', 'gather-grove-booking' ),
				'options' => [
					'button' => __( 'Button', 'gather-grove-booking' ),
					'link'   => __( 'Text link', 'gather-grove-booking' ),
				],
				'setting' => 'logged_out_style',
				'group'   => $layout,
			],
			'button_text'       => ShortcodeAttributes::words( 'button_text', __( 'Button text', 'gather-grove-booking' ), $d, $layout ),
			'method'            => [
				'type'    => 'select',
				'default' => 'password',
				'label'   => __( 'Sign in with', 'gather-grove-booking' ),
				'options' => [
					'password' => __( 'Password', 'gather-grove-booking' ),
					'magic'    => __( 'An emailed sign-in link', 'gather-grove-booking' ),
					'both'     => __( 'Both — emailed link first', 'gather-grove-booking' ),
				],
				'setting' => 'signin_method',
				'group'   => $form,
			],
			'start_on'          => [
				'type'    => 'select',
				'default' => 'login',
				'label'   => __( 'Open on', 'gather-grove-booking' ),
				'options' => [
					'login'    => __( 'Sign in', 'gather-grove-booking' ),
					'register' => __( 'Sign up', 'gather-grove-booking' ),
				],
				'setting' => 'default_view',
				'group'   => $form,
			],
			'show_heading'      => ShortcodeAttributes::flag( 'show_heading', __( 'Heading', 'gather-grove-booking' ), $d, $form ),
			'heading'           => ShortcodeAttributes::words( 'heading_text', __( 'Heading text', 'gather-grove-booking' ), $d, $form ),
			'show_intro'        => ShortcodeAttributes::flag( 'show_intro', __( 'Intro', 'gather-grove-booking' ), $d, $form ),
			'intro'             => ShortcodeAttributes::words( 'intro_text', __( 'Intro text', 'gather-grove-booking' ), $d, $form, 'textarea' ),
			'email_label'       => ShortcodeAttributes::words( 'email_label', __( 'Email label', 'gather-grove-booking' ), $d, $form ),
			'password_label'    => ShortcodeAttributes::words( 'password_label', __( 'Password label', 'gather-grove-booking' ), $d, $form ),
			'show_remember'     => ShortcodeAttributes::flag( 'show_remember', __( '“Keep me signed in”', 'gather-grove-booking' ), $d, $form ),
			'submit_text'       => ShortcodeAttributes::words( 'submit_text', __( 'Sign-in button', 'gather-grove-booking' ), $d, $form ),
			'show_forgot'       => ShortcodeAttributes::flag( 'show_forgot_link', __( '“Forgot password?” link', 'gather-grove-booking' ), $d, $form ),
			'forgot_text'       => ShortcodeAttributes::words( 'forgot_link_text', __( 'Forgot-password text', 'gather-grove-booking' ), $d, $form ),
			'forgot_url'        => [
				'type'        => 'url',
				'default'     => '',
				'label'       => __( 'Forgot-password page', 'gather-grove-booking' ),
				'description' => __( 'Leave empty to use the Password Reset page from Settings.', 'gather-grove-booking' ),
				'setting'     => 'forgot_link_url',
				'group'       => $form,
			],
			'show_signup'       => ShortcodeAttributes::flag( 'show_signup_link', __( 'Sign-up link', 'gather-grove-booking' ), $d, $register ),
			'signup_text'       => ShortcodeAttributes::words( 'signup_link_text', __( 'Sign-up link text', 'gather-grove-booking' ), $d, $register ),
			'register_heading'  => ShortcodeAttributes::words( 'register_heading_text', __( 'Sign-up heading', 'gather-grove-booking' ), $d, $register ),
			'register_button'   => ShortcodeAttributes::words( 'register_submit_text', __( 'Sign-up button', 'gather-grove-booking' ), $d, $register ),
			'signed_in'         => [
				'type'    => 'select',
				'default' => 'panel',
				'label'   => __( 'When someone is signed in, show', 'gather-grove-booking' ),
				'options' => [
					'panel'            => __( 'A greeting with account and sign-out buttons', 'gather-grove-booking' ),
					'dashboard_button' => __( 'An account button', 'gather-grove-booking' ),
					'account_menu'     => __( 'An account menu (photo + dropdown)', 'gather-grove-booking' ),
					'hide'             => __( 'Nothing', 'gather-grove-booking' ),
				],
				'setting' => 'logged_in_behaviour',
				'group'   => $signed,
			],
			'greeting'          => ShortcodeAttributes::words( 'greeting_template', __( 'Greeting ({first_name} is replaced)', 'gather-grove-booking' ), $d, $signed ),
			'account_text'      => ShortcodeAttributes::words( 'dashboard_cta_label', __( 'Account button', 'gather-grove-booking' ), $d, $signed ),
			'show_avatar'       => ShortcodeAttributes::flag( 'show_avatar', __( 'Photo', 'gather-grove-booking' ), $d, $signed ),
			'show_logout'       => ShortcodeAttributes::flag( 'show_logout', __( 'Sign-out button', 'gather-grove-booking' ), $d, $signed ),
			'logout_text'       => ShortcodeAttributes::words( 'logout_label', __( 'Sign-out text', 'gather-grove-booking' ), $d, $signed ),
		] + ShortcodeAttributes::palette_attribute();
	}

	/** @return class-string */
	private static function renderer(): string {
		return LoginRenderer::class;
	}

	/** @return list<string> */
	private static function scripts(): array {
		return [ 'gather-grove-booking-core', 'gather-grove-login' ];
	}

	/** @return list<string> */
	private static function styles(): array {
		return [ 'gather-grove-booking' ];
	}
}
