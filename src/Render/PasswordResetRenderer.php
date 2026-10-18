<?php
/**
 * PasswordResetRenderer — the Elementor-free body of PasswordResetWidget (works without
 * Elementor, 1.252.0).
 *
 * Moved verbatim out of PasswordResetWidget::render() and its helpers. It renders from
 * a plain settings array, so three callers share ONE body: the Elementor widget
 * (passing get_settings_for_display()), the shortcode (passing its attributes
 * over {@see self::defaults()}), and the REST fragment endpoints.
 *
 * Original widget notes:
 * Elementor widget — Gather Grove Password Reset.
 *
 * Auto-detects which of two forms to render based on URL query params:
 *   - `?key=…&login=…` present (the link recipient clicked from the email)
 *     → "Choose a new password" form (passes both fields to /auth/reset)
 *   - No reset params present → "Enter your email" request form
 *     (submits to /auth/reset-request)
 *
 * Studios drop a single instance on their Password Reset Page (set in
 * GG → Settings → General → Password Reset Page URL). The widget handles
 * both flows transparently.
 *
 * Follows the canonical Elementor widget model (rule 117) + the shared Widget
 * Kit: Content tab organised by state + an Editor Preview state switcher; Style
 * tab with a Kit `LayoutControls` "Layout" section at the top (Form Max Width +
 * per-element alignment) followed by per-element style sections (Submit Button
 * via Kit `ButtonControls`). The editor placeholder renders ONE form at a time
 * (chosen via the Preview-state SELECT) using the live class names. Shares the
 * `.gg-booking-login-form` markup with LoginWidget.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Render;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;

final class PasswordResetRenderer {

	use WidgetRendering;

	/**
	 * The settings a shortcode renders with when an attribute is left out —
	 * the widget's own control defaults.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return Defaults\PasswordResetDefaults::get();
	}

	/**
	 * "Enter your email" form. Submits to /auth/reset-request.
	 *
	 * @param array<string, mixed> $settings
	 */
	private function render_request_form( array $settings ): void {
		$heading   = (string) ( $settings['request_heading_text']    ?? '' );
		$intro     = (string) ( $settings['request_intro_text']      ?? '' );
		$label     = (string) ( $settings['request_email_label']     ?? __( 'Email', 'gather-grove-booking' ) );
		$submit    = (string) ( $settings['request_submit_text']     ?? __( 'Send Reset Link', 'gather-grove-booking' ) );
		$success   = (string) ( $settings['request_success_text']    ?? '' );
		$back_text = (string) ( $settings['request_back_link_text']  ?? '' );

		$login_url = (string) SettingsManager::get( 'general.login_page_url', '' );

		echo '<form class="gg-booking-login-form" data-gg-booking-reset-mode="request" data-gg-booking-success-text="' . esc_attr( $success ) . '" novalidate>';

		if ( '' !== $heading ) {
			echo '<h2 class="gg-booking-login-form__heading">' . esc_html( $heading ) . '</h2>';
		}
		if ( '' !== $intro ) {
			echo '<p class="gg-booking-login-form__intro">' . esc_html( $intro ) . '</p>';
		}

		echo '<div class="gg-booking-login-form__error" role="alert" aria-live="assertive"></div>';
		echo '<div class="gg-booking-login-form__success" role="status" aria-live="polite"></div>';

		echo '<label class="gg-booking-login-form__field">';
		echo '<span class="gg-booking-login-form__label">' . esc_html( $label ) . '</span>';
		echo '<input type="email" name="email" class="gg-booking-login-form__input" autocomplete="email" required />';
		echo '</label>';

		echo '<button type="submit" class="gg-booking-btn gg-booking-btn--primary gg-booking-login-form__submit">' . esc_html( $submit ) . '</button>';

		if ( '' !== $back_text && '' !== $login_url ) {
			echo '<div class="gg-booking-login-form__links">';
			echo '<a href="' . esc_url( $login_url ) . '" class="gg-booking-login-form__link">' . esc_html( $back_text ) . '</a>';
			echo '</div>';
		}

		echo '</form>';
	}

	/**
	 * "Choose a new password" form. Submits to /auth/reset.
	 *
	 * @param array<string, mixed> $settings
	 */
	private function render_reset_form( array $settings, string $key, string $login ): void {
		$heading       = (string) ( $settings['reset_heading_text']    ?? '' );
		$intro         = (string) ( $settings['reset_intro_text']      ?? '' );
		$pw_label      = (string) ( $settings['reset_password_label'] ?? __( 'New password', 'gather-grove-booking' ) );
		$confirm_label = (string) ( $settings['reset_confirm_label']  ?? __( 'Confirm new password', 'gather-grove-booking' ) );
		$submit        = (string) ( $settings['reset_submit_text']    ?? __( 'Save New Password', 'gather-grove-booking' ) );
		$success       = (string) ( $settings['reset_success_text']   ?? '' );
		$login_cta     = (string) ( $settings['reset_login_cta_text'] ?? '' );

		$login_url = (string) SettingsManager::get( 'general.login_page_url', '' );

		echo '<form class="gg-booking-login-form" data-gg-booking-reset-mode="reset" '
			. 'data-gg-booking-key="' . esc_attr( $key ) . '" '
			. 'data-gg-booking-login="' . esc_attr( $login ) . '" '
			. 'data-gg-booking-success-text="' . esc_attr( $success ) . '" '
			. 'data-gg-booking-login-url="' . esc_attr( $login_url ) . '" '
			. 'data-gg-booking-login-cta="' . esc_attr( $login_cta ) . '" '
			. 'novalidate>';

		if ( '' !== $heading ) {
			echo '<h2 class="gg-booking-login-form__heading">' . esc_html( $heading ) . '</h2>';
		}
		if ( '' !== $intro ) {
			echo '<p class="gg-booking-login-form__intro">' . esc_html( $intro ) . '</p>';
		}

		echo '<div class="gg-booking-login-form__error" role="alert" aria-live="assertive"></div>';
		echo '<div class="gg-booking-login-form__success" role="status" aria-live="polite"></div>';

		echo '<label class="gg-booking-login-form__field">';
		echo '<span class="gg-booking-login-form__label">' . esc_html( $pw_label ) . '</span>';
		echo '<input type="password" name="password" class="gg-booking-login-form__input" autocomplete="new-password" required minlength="8" />';
		echo '</label>';

		echo '<label class="gg-booking-login-form__field">';
		echo '<span class="gg-booking-login-form__label">' . esc_html( $confirm_label ) . '</span>';
		echo '<input type="password" name="password_confirm" class="gg-booking-login-form__input" autocomplete="new-password" required minlength="8" />';
		echo '</label>';

		echo '<button type="submit" class="gg-booking-btn gg-booking-btn--primary gg-booking-login-form__submit">' . esc_html( $submit ) . '</button>';

		echo '</form>';
	}

	/**
	 * Renders ONE preview state at a time (chosen via Content → Editor Preview →
	 * Preview state) so each form is styleable on its own (rule 117 / Kit
	 * EditorPreviewControls), replacing the old "stack both forms behind fake
	 * tabs" placeholder. Uses the same class names as the live render so Style
	 * controls preview accurately. The control has NO front-end effect — the
	 * published page resolves the real form from the URL params at request time.
	 *
	 * @param array<string, mixed> $settings
	 */
	private function render_editor_placeholder( array $settings ): void {
		$state = $this->gg_preview_state( $settings );
		if ( ! in_array( $state, [ 'request', 'reset' ], true ) ) {
			$state = 'request';
		}

		$labels = [
			'request' => esc_html__( 'Request Form (no key in URL)', 'gather-grove-booking' ),
			'reset'   => esc_html__( 'Reset Form (?key=... in URL)', 'gather-grove-booking' ),
		];

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
		echo wp_kses( $this->gg_widget_wrapper_open(
			$settings,
			array(
				'base'         => 'gg-booking-widget-inner',
				'marker'       => 'gg-booking--gg',
			)
		), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
		// Force-state preview class (gg-force-hover / -focus) on the inner root.
		$force_class = trim( 'gg-booking-login gg-booking-login--reset gg-booking-login--editor ' . $this->gg_interactive_state_class( $settings ) );
		echo '<div class="' . esc_attr( $force_class ) . '">';

		// Orienting caption — off by default so the canvas matches live.
		echo wp_kses( $this->gg_editor_hint_label( $labels[ $state ], $settings ), \GatherGrove\Booking\Utilities\WidgetKses::allowed() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- helper returns escaped markup.

		if ( 'reset' === $state ) {
			$this->render_reset_form( $settings, 'EXAMPLE-KEY', 'example_user' );
		} else {
			$this->render_request_form( $settings );
		}

		echo '</div>';
		echo '</div>';
	}

	public function render(): void {
		$settings = $this->get_settings_for_display();

		if ( self::is_edit_mode() ) {
			$this->render_editor_placeholder( $settings );
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$key   = isset( $_GET['key'] )   ? sanitize_text_field( wp_unslash( $_GET['key'] ) )   : '';
		$login = isset( $_GET['login'] ) ? sanitize_user( wp_unslash( $_GET['login'] ) )       : '';
		// phpcs:enable

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
		echo wp_kses( $this->gg_widget_wrapper_open(
			$settings,
			array(
				'base'         => 'gg-booking-widget-inner',
				'marker'       => 'gg-booking--gg',
			)
		), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
		echo '<div class="gg-booking-login gg-booking-login--reset">';

		if ( '' !== $key && '' !== $login ) {
			$this->render_reset_form( $settings, $key, $login );
		} else {
			$this->render_request_form( $settings );
		}

		echo '</div>';
		echo '</div>';
	}
}
