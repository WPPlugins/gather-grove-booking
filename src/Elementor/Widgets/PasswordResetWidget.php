<?php
/**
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

namespace GatherGrove\Booking\Elementor\Widgets;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Core\Elementor\Kit\ButtonControls;
use GatherGrove\Core\Elementor\Kit\LayoutControls;
use GatherGrove\Core\Elementor\Kit\EditorPreviewControls;
use GatherGrove\Booking\Elementor\Kit\EditorHintControls;
use GatherGrove\Core\Elementor\Kit\FieldControls;

final class PasswordResetWidget extends \Elementor\Widget_Base {

	use ButtonControls;
	use LayoutControls;
	use EditorPreviewControls;
	use EditorHintControls;
	use FieldControls;
	use \GatherGrove\Core\Elementor\Kit\PaletteControls;

	public function get_name(): string {
		return 'gg_password_reset';
	}

	public function get_title(): string {
		return esc_html__( 'Gather Grove Password Reset', 'gather-grove-booking' );
	}

	public function get_icon(): string {
		return 'eicon-lock-user';
	}

	public function get_categories(): array {
		return [ 'gather-grove-booking' ];
	}

	public function get_keywords(): array {
		return [ 'password', 'reset', 'forgot', 'recovery', 'gather grove' ];
	}

	public function get_script_depends(): array {
		return [ 'gather-grove-booking-core', 'gather-grove-reset' ];
	}

	/**
	 * Rule 4 — the shared stylesheet loads only when a Booking widget is on
	 * the page: declared here, enqueued by Elementor at render.
	 *
	 * @return string[]
	 */
	public function get_style_depends(): array {
		return [ 'gather-grove-booking' ];
	}

	// ---------------------------------------------------------------------------
	// Controls
	// ---------------------------------------------------------------------------

	protected function register_controls(): void {
		$this->register_content_controls();
		$this->register_style_controls();
	}

	private function register_content_controls(): void {

		// --- Request Form (no key in URL) ---------------------------------
		$this->start_controls_section(
			'section_content_request',
			[
				'label' => esc_html__( 'Request Form (Default)', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
			]
		);

		$this->add_control(
			'request_heading_text',
			[
				'label'   => esc_html__( 'Heading', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::TEXT,
				'default' => esc_html__( 'Reset your password', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'request_intro_text',
			[
				'label'   => esc_html__( 'Intro Text', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::TEXTAREA,
				'default' => esc_html__( 'Enter your email address and we\'ll send you a link to choose a new password.', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'request_email_label',
			[
				'label'   => esc_html__( 'Email Field Label', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::TEXT,
				'default' => esc_html__( 'Email', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'request_submit_text',
			[
				'label'   => esc_html__( 'Submit Button Text', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::TEXT,
				'default' => esc_html__( 'Send Reset Link', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'request_success_text',
			[
				'label'       => esc_html__( 'Success Message', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::TEXTAREA,
				'default'     => esc_html__( 'If an account exists for that email, a reset link has been sent. Check your inbox (and your spam folder) for further instructions.', 'gather-grove-booking' ),
				'description' => esc_html__( 'Shown after the form is submitted. Intentionally generic — never tells the visitor whether an account exists for that email (prevents account-existence enumeration).', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'request_back_link_text',
			[
				'label'   => esc_html__( 'Back-to-Login Link Text', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::TEXT,
				'default' => esc_html__( '← Back to login', 'gather-grove-booking' ),
			]
		);

		// Per-placement appearance (ADR 0001 payload 3c): Inherit the page brand,
		// the Gather Grove default, or a named palette scoped to this widget.
		$this->gg_register_palette_control(
			array(
				'description' => esc_html__(
					'Inherit the page brand, use the Gather Grove default, or apply a named palette to this password reset form.',
					'gather-grove-booking'
				),
			)
		);

		$this->end_controls_section();

		// --- Reset Form (?key= in URL) ------------------------------------
		$this->start_controls_section(
			'section_content_reset',
			[
				'label' => esc_html__( 'Reset Form (after clicking email link)', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
			]
		);

		$this->add_control(
			'reset_heading_text',
			[
				'label'   => esc_html__( 'Heading', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::TEXT,
				'default' => esc_html__( 'Choose a new password', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'reset_intro_text',
			[
				'label'   => esc_html__( 'Intro Text', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::TEXTAREA,
				'default' => esc_html__( 'Pick a strong password you don\'t use elsewhere. Minimum 8 characters.', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'reset_password_label',
			[
				'label'   => esc_html__( 'New Password Label', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::TEXT,
				'default' => esc_html__( 'New password', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'reset_confirm_label',
			[
				'label'   => esc_html__( 'Confirm Password Label', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::TEXT,
				'default' => esc_html__( 'Confirm new password', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'reset_submit_text',
			[
				'label'   => esc_html__( 'Submit Button Text', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::TEXT,
				'default' => esc_html__( 'Save New Password', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'reset_success_text',
			[
				'label'   => esc_html__( 'Success Message', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::TEXTAREA,
				'default' => esc_html__( 'Your password has been reset. You can now sign in with your new password.', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'reset_login_cta_text',
			[
				'label'       => esc_html__( 'Login CTA Text', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::TEXT,
				'default'     => esc_html__( 'Sign In', 'gather-grove-booking' ),
				'description' => esc_html__( 'Button shown after successful reset. Links to the Login Page from Settings → General.', 'gather-grove-booking' ),
			]
		);

		$this->end_controls_section();

		// --- Editor Preview ----------------------------------------------------
		// Sample-states-only (with_real_data=false — an auth form has no studio
		// data to render). The SELECT chooses which of the two mutually-exclusive
		// forms renders in the canvas so each is styleable on its own (rule 117),
		// replacing the old "stack both forms behind fake tabs" placeholder.
		$this->start_controls_section(
			'section_editor_preview',
			[
				'label' => esc_html__( 'Editor Preview', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
			]
		);

		$this->gg_register_editor_preview_controls(
			[
				'with_real_data' => false,
				'default_state'  => 'request',
				'states'         => [
					'request' => esc_html__( 'Request Form (default)', 'gather-grove-booking' ),
					'reset'   => esc_html__( 'Reset Form (after email link)', 'gather-grove-booking' ),
				],
			]
		);

		// "Show editor hint" — orienting caption off by default (WYSIWYG canvas).
		$this->gg_register_editor_hint();

		// Editor-only force-state preview (Hover for the submit button, Focus for
		// the inputs). The placeholder adds the returned gg-force-* class to root.
		$this->gg_register_interactive_state_control( [ 'states' => [ 'hover', 'focus' ] ] );

		$this->end_controls_section();
	}

	private function register_style_controls(): void {

		// =====================================================================
		// 1. Layout — positioning & sizing (rule 117: Layout owns positioning;
		//    Kit `LayoutControls`). Form Max Width + per-element alignment.
		//    Mirrors LoginWidget — both share the `.gg-booking-login-form`
		//    markup + the `--gg-login-form-max-width` var. Section id kept as
		//    `section_style_alignment` so saved layouts don't orphan.
		// =====================================================================
		$this->start_controls_section(
			'section_style_alignment',
			[
				'label' => esc_html__( 'Layout', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		// Frame (GG Widget Frame standard): Max Width + Alignment via the shared
		// Kit builder. Shares the login-form markup + the --gg-login-form-max-width
		// var, so the frame element is .gg-booking-login-form. Routes its existing
		// form_max_width / form_alignment keys through the Kit — same control as
		// every widget, saved values preserved. (Was two hand-rolled controls.)
		$this->gg_register_layout_controls(
			[
				'frame' => [
					'max_width' => [
						'key'        => 'form_max_width',
						'selector'   => '{{WRAPPER}} .gg-booking-login-form',
						'css'        => '--gg-login-form-max-width: {{SIZE}}{{UNIT}};',
						'size_units' => [ 'px', '%' ],
						'range'      => [
							'px' => [ 'min' => 240, 'max' => 720 ],
							'%'  => [ 'min' => 20, 'max' => 100 ],
						],
					],
					'align'     => [
						'key'         => 'form_alignment',
						'default'     => 'center',
						'description' => esc_html__( 'Positions the form card left / center / right when a Max Width is set.', 'gather-grove-booking' ),
					],
				],
				'items' => [
					[
						'key'      => 'heading_alignment',
						'label'    => esc_html__( 'Heading', 'gather-grove-booking' ),
						'selector' => '{{WRAPPER}} .gg-booking-login-form__heading',
						'mode'     => 'text',
					],
					[
						'key'      => 'intro_alignment',
						'label'    => esc_html__( 'Intro Text', 'gather-grove-booking' ),
						'selector' => '{{WRAPPER}} .gg-booking-login-form__intro',
						'mode'     => 'text',
					],
				],
			]
		);

		$this->end_controls_section();

		// =====================================================================
		// 2. Form Container
		// =====================================================================
		$this->start_controls_section(
			'section_style_form_container',
			[
				'label' => esc_html__( 'Form Container', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		$this->add_control(
			'form_background',
			[
				'label'     => esc_html__( 'Background', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-login-form' => '--gg-login-form-bg: {{VALUE}};',
				],
			]
		);

		$this->add_responsive_control(
			'form_padding',
			[
				'label'      => esc_html__( 'Padding', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', 'em' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-login-form' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);

		$this->add_responsive_control(
			'form_border_radius',
			[
				'label'      => esc_html__( 'Border Radius', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', '%' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-login-form' => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Border::get_type(),
			[
				'name'     => 'form_border',
				'selector' => '{{WRAPPER}} .gg-booking-login-form',
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Box_Shadow::get_type(),
			[
				'name'     => 'form_box_shadow',
				'selector' => '{{WRAPPER}} .gg-booking-login-form',
			]
		);

		$this->end_controls_section();

		// =====================================================================
		// 3. Heading + Intro Text
		// =====================================================================
		$this->start_controls_section(
			'section_style_typography',
			[
				'label' => esc_html__( 'Heading & Intro', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'heading_typography',
				'label'    => esc_html__( 'Heading Typography', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-login-form__heading',
			]
		);

		$this->add_control(
			'heading_color',
			[
				'label'     => esc_html__( 'Heading Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-login-form__heading' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'      => 'intro_typography',
				'label'     => esc_html__( 'Intro Typography', 'gather-grove-booking' ),
				'selector'  => '{{WRAPPER}} .gg-booking-login-form__intro',
				'separator' => 'before',
			]
		);

		$this->add_control(
			'intro_color',
			[
				'label'     => esc_html__( 'Intro Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-login-form__intro' => 'color: {{VALUE}};',
				],
			]
		);

		$this->end_controls_section();

		// =====================================================================
		// 4. Field Inputs
		// =====================================================================
		$this->start_controls_section(
			'section_style_input',
			[
				'label' => esc_html__( 'Field Inputs', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		// Field inputs — Kit FieldControls (migrated from the hand-rolled
		// Normal/Focus tabs). prefix 'input' reproduces every prior key
		// (input_typography/text_color/background/border_color + input_focus_border_color/
		// background) verbatim — zero value loss — and gains padding, border-radius,
		// focus box-shadow + transition, and the editor force-focus pairing.
		$this->gg_register_field_controls( [
			'prefix'   => 'input',
			'selector' => '{{WRAPPER}} .gg-booking-login-form__input',
		] );

		$this->end_controls_section();

		// =====================================================================
		// 5. Submit Button — Kit ButtonControls (Primary CTA; press-:active tab
		//    retired per rule 117). Keys preserved byte-for-byte: submit_typography,
		//    submit_text_color / submit_background / submit_border_color,
		//    submit_hover_* (+ transition), submit_padding, submit_border_radius.
		//    Retired (value loss): submit_active_text_color / submit_active_background.
		//    Gains an opt-in box-shadow (no default = no emitted CSS). <button> →
		//    is_anchor=false.
		// =====================================================================
		$this->start_controls_section(
			'section_style_submit',
			[
				'label' => esc_html__( 'Submit Button', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		$this->gg_register_button_controls(
			[
				'prefix'    => 'submit',
				'selector'  => '{{WRAPPER}} .gg-booking-login-form__submit',
				'is_anchor' => false,
				'primary'   => true,
			]
		);

		$this->end_controls_section();

		// =====================================================================
		// 6. Notice (success / error)
		// =====================================================================
		$this->start_controls_section(
			'section_style_notice',
			[
				'label' => esc_html__( 'Notices', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		$this->add_control(
			'error_text_color',
			[
				'label'     => esc_html__( 'Error Text', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-login-form__error' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'error_background',
			[
				'label'     => esc_html__( 'Error Background', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-login-form__error' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'success_text_color',
			[
				'label'     => esc_html__( 'Success Text', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'separator' => 'before',
				'selectors' => [
					'{{WRAPPER}} .gg-booking-login-form__success' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'success_background',
			[
				'label'     => esc_html__( 'Success Background', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-login-form__success' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->end_controls_section();
	}

	// ---------------------------------------------------------------------------
	// Render
	// ---------------------------------------------------------------------------

	protected function render(): void {
		$settings = $this->get_settings_for_display();

		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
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
}
