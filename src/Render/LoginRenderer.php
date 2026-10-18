<?php
/**
 * LoginRenderer — the Elementor-free body of LoginWidget (works without
 * Elementor, 1.252.0).
 *
 * Moved verbatim out of LoginWidget::render() and its helpers. It renders from
 * a plain settings array, so three callers share ONE body: the Elementor widget
 * (passing get_settings_for_display()), the shortcode (passing its attributes
 * over {@see self::defaults()}), and the REST fragment endpoints.
 *
 * Original widget notes:
 * Elementor widget — Gather Grove Login.
 *
 * Three display modes:
 *   - inline:  full login form rendered in place
 *   - button:  "Log In" trigger that opens a body-mounted modal
 *   - auto:    inline on the configured Login Page, button everywhere else
 *
 * When the visitor is already logged in:
 *   - inline mode + show_logged_in_panel=yes  → renders the logged-in panel
 *   - button mode                              → renders a "Dashboard" /
 *                                                avatar button that links
 *                                                to the role-resolved page
 *                                                (per LoginRedirectService).
 *   - inline mode + show_logged_in_panel=no    → renders nothing.
 *
 * Auth flow uses POST /gather-grove/v1/auth/login (AuthController). The JS
 * navigates to the redirect_url returned by the server — single source of
 * truth for role routing (no client-side role checks).
 *
 * Follows the v0.7.26-beta canonical-pattern (rule 117): Content tab
 * organized by state (Layout / Logged-Out / Logged-In), Style tab with
 * Element Alignment at the top followed by per-element style sections,
 * editor placeholder previews every state stacked vertically.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Render;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Services\LoginRedirectService;

final class LoginRenderer {

	use WidgetRendering;

	/**
	 * The settings a shortcode renders with when an attribute is left out —
	 * the widget's own control defaults.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return Defaults\LoginDefaults::get();
	}

	/**
	 * Resolves 'auto' to either 'inline' or 'button' based on whether the
	 * current page matches the studio's configured Login Page URL. Falls
	 * back to 'inline' when no Login Page is configured (the widget likely
	 * IS the login page in that case).
	 */
	private function resolve_display_mode( string $mode ): string {
		if ( 'auto' !== $mode ) {
			return in_array( $mode, [ 'inline', 'button' ], true ) ? $mode : 'inline';
		}

		$login_page = (string) SettingsManager::get( 'general.login_page_url', '' );
		if ( '' === $login_page ) {
			return 'inline';
		}

		// Normalise both URLs to path-only for comparison so query params and
		// trailing slashes don't trip up the match.
		$current_path = (string) wp_parse_url( home_url( add_query_arg( [] ) ), PHP_URL_PATH );
		$login_path   = (string) wp_parse_url( $login_page, PHP_URL_PATH );

		$current_path = '/' . trim( $current_path, '/' );
		$login_path   = '/' . trim( $login_path, '/' );

		return $current_path === $login_path ? 'inline' : 'button';
	}

	/**
	 * Renders the inline login form (also used as modal body content).
	 *
	 * @param array<string, mixed> $settings
	 */
	private function render_form( array $settings ): void {
		echo wp_kses( $this->build_form_html( $settings ), $this->kses_form_tags() );
	}

	/**
	 * Builds and returns the auth HTML string. Returned (rather than echoed)
	 * so it can be (a) printed inline, or (b) escaped into a data-* attribute
	 * on the button-mode trigger for the modal JS to transplant.
	 *
	 * When Enable Sign-Up is OFF this returns just the login form (identical
	 * DOM to the pre-register widget — back-compat). When ON it returns both
	 * the login and register panels wrapped in `.gg-booking-login-auth`; the
	 * non-default panel carries `hidden` and the visitor switches in place via
	 * `[data-gg-auth-switch]` (handled by gg-booking-login.js).
	 *
	 * @param array<string, mixed> $settings
	 * @param bool                 $for_editor When true, BOTH panels render
	 *                                         visible (no `hidden`) so the
	 *                                         studio can style the register
	 *                                         panel in the editor (rule 117).
	 */
	private function build_form_html( array $settings, bool $for_editor = false ): string {
		$method           = $this->resolve_signin_method( $settings );
		$register_enabled = 'yes' === ( $settings['show_signup_link'] ?? '' );

		// Magic-only mode is one panel, full stop — the register flow is
		// password-shaped, and under the 'anyone' policy the magic link IS
		// the sign-up. A studio wanting sign-up alongside magic uses 'both'.
		if ( 'magic' === $method ) {
			return $this->build_magic_form_html( $settings, false, false );
		}

		if ( 'password' === $method && ! $register_enabled ) {
			return $this->build_login_form_html( $settings, false, false );
		}

		// Editor: render EVERY panel visible (no wrapper, no `hidden`) so the
		// studio can style each one. The wrapper is omitted on purpose
		// — gg-booking-login.js runs in the editor preview iframe too, and its
		// applyInitialView() would otherwise collapse the wrapper to one panel.
		// Without the wrapper, the switch links + applyInitialView are inert
		// (their `closest('.gg-booking-login-auth')` is null), leaving all
		// panels on screen.
		if ( $for_editor ) {
			// Panel labels obey the "Show editor hint" toggle (off by default).
			$show_hint = $this->gg_show_editor_hint( $settings );
			$magic_lbl = $show_hint ? '<div class="gg-booking-editor-placeholder__preview-label">' . esc_html__( 'Magic-link panel', 'gather-grove-booking' ) . '</div>' : '';
			$login_lbl = $show_hint ? '<div class="gg-booking-editor-placeholder__preview-label' . ( 'both' === $method ? ' gg-booking-editor-placeholder__preview-label--spaced' : '' ) . '">' . esc_html__( 'Log In panel', 'gather-grove-booking' ) . '</div>' : '';
			$reg_lbl   = $show_hint ? '<div class="gg-booking-editor-placeholder__preview-label gg-booking-editor-placeholder__preview-label--spaced">' . esc_html__( 'Register panel', 'gather-grove-booking' ) . '</div>' : '';

			$html = '';
			if ( 'both' === $method ) {
				$html .= $magic_lbl . $this->build_magic_form_html( $settings, true, false );
			}
			$html .= $login_lbl . $this->build_login_form_html( $settings, $register_enabled, false );
			if ( $register_enabled ) {
				$html .= $reg_lbl . $this->build_register_form_html( $settings, false );
			}
			return $html;
		}

		// Live render shows exactly one panel (the default); the others are
		// `hidden` until the visitor switches (gg-booking-login.js). In
		// 'both' mode the magic panel leads — that's the mode's whole point.
		$default_view = 'both' === $method
			? 'magic'
			: ( 'register' === ( $settings['default_view'] ?? 'login' ) ? 'register' : 'login' );

		$html = '<div class="gg-booking-login-auth" data-gg-default-view="' . esc_attr( $default_view ) . '">';
		if ( 'both' === $method ) {
			$html .= $this->build_magic_form_html( $settings, true, 'magic' !== $default_view );
		}
		$html .= $this->build_login_form_html( $settings, $register_enabled, 'login' !== $default_view );
		if ( $register_enabled ) {
			$html .= $this->build_register_form_html( $settings, 'register' !== $default_view );
		}
		return $html . '</div>';
	}

	/**
	 * The effective sign-in method for this render. The widget control is
	 * presentation only — `general.magic_login` is server truth (ADR 0013),
	 * so when the studio turns the feature off, magic modes fall back to the
	 * password form rather than rendering a panel whose endpoint refuses.
	 */
	private function resolve_signin_method( array $settings ): string {
		$method = (string) ( $settings['signin_method'] ?? 'password' );
		if ( ! in_array( $method, [ 'password', 'magic', 'both' ], true ) ) {
			$method = 'password';
		}

		if ( 'password' !== $method ) {
			$policy = (string) SettingsManager::get( 'general.magic_login', 'members' );
			if ( ! in_array( $policy, [ 'members', 'anyone' ], true ) ) {
				return 'password';
			}
		}

		return $method;
	}

	/**
	 * Builds the login panel `<form>`.
	 *
	 * @param array<string, mixed> $settings
	 * @param bool                 $register_enabled When true the sign-up link
	 *                                               becomes an in-place switch
	 *                                               (`data-gg-auth-switch`)
	 *                                               instead of nothing.
	 * @param bool                 $hidden           Render with the `hidden`
	 *                                               attribute (non-default
	 *                                               panel on the live page).
	 */
	private function build_login_form_html( array $settings, bool $register_enabled, bool $hidden ): string {
		$show_heading     = 'yes' === ( $settings['show_heading'] ?? '' );
		$show_intro       = 'yes' === ( $settings['show_intro'] ?? '' );
		$show_remember    = 'yes' === ( $settings['show_remember'] ?? '' );
		$show_forgot_link = 'yes' === ( $settings['show_forgot_link'] ?? '' );

		$heading_text    = (string) ( $settings['heading_text']    ?? '' );
		$intro_text      = (string) ( $settings['intro_text']      ?? '' );
		$email_label     = (string) ( $settings['email_label']     ?? __( 'Username or Email', 'gather-grove-booking' ) );
		$email_ph        = (string) ( $settings['email_placeholder'] ?? '' );
		$password_label  = (string) ( $settings['password_label']  ?? __( 'Password', 'gather-grove-booking' ) );
		$remember_label  = (string) ( $settings['remember_label']  ?? __( 'Keep me signed in', 'gather-grove-booking' ) );
		$submit_text     = (string) ( $settings['submit_text']     ?? __( 'Sign In', 'gather-grove-booking' ) );
		$forgot_text     = (string) ( $settings['forgot_link_text'] ?? __( 'Forgot password?', 'gather-grove-booking' ) );
		$signup_text     = (string) ( $settings['signup_link_text'] ?? __( "Don't have an account? Sign up", 'gather-grove-booking' ) );

		$forgot_override = isset( $settings['forgot_link_url']['url'] ) ? trim( (string) $settings['forgot_link_url']['url'] ) : '';
		$forgot_url      = '' !== $forgot_override ? $forgot_override : wp_lostpassword_url();

		$signup_url      = isset( $settings['signup_link_url']['url'] ) ? trim( (string) $settings['signup_link_url']['url'] ) : '';

		// 'Both' mode: the password panel offers the way back to the leading
		// magic-link panel (in-place switch, same machinery as register).
		$magic_switch      = 'both' === $this->resolve_signin_method( $settings );
		$magic_switch_text = (string) ( $settings['password_switch_text'] ?? __( 'Use a sign-in link instead', 'gather-grove-booking' ) );

		ob_start();
		?>
		<form class="gg-booking-login-form" data-gg-auth-view="login" novalidate<?php echo $hidden ? ' hidden' : ''; ?>>
			<?php if ( $show_heading && '' !== $heading_text ) : ?>
				<h2 class="gg-booking-login-form__heading"><?php echo esc_html( $heading_text ); ?></h2>
			<?php endif; ?>

			<?php if ( $show_intro && '' !== $intro_text ) : ?>
				<p class="gg-booking-login-form__intro"><?php echo esc_html( $intro_text ); ?></p>
			<?php endif; ?>

			<div class="gg-booking-login-form__error" role="alert" aria-live="assertive"></div>

			<label class="gg-booking-login-form__field">
				<span class="gg-booking-login-form__label"><?php echo esc_html( $email_label ); ?></span>
				<input
					type="text"
					name="email"
					class="gg-booking-login-form__input"
					autocomplete="username"
					required
					<?php if ( '' !== $email_ph ) : ?>placeholder="<?php echo esc_attr( $email_ph ); ?>"<?php endif; ?>
				/>
			</label>

			<label class="gg-booking-login-form__field">
				<span class="gg-booking-login-form__label"><?php echo esc_html( $password_label ); ?></span>
				<input
					type="password"
					name="password"
					class="gg-booking-login-form__input"
					autocomplete="current-password"
					required
				/>
			</label>

			<?php if ( $show_remember ) : ?>
				<label class="gg-booking-login-form__row">
					<input type="checkbox" name="remember" value="1" class="gg-booking-login-form__checkbox" checked />
					<span><?php echo esc_html( $remember_label ); ?></span>
				</label>
			<?php endif; ?>

			<button type="submit" class="gg-booking-btn gg-booking-btn--primary gg-booking-login-form__submit">
				<?php echo esc_html( $submit_text ); ?>
			</button>

			<?php if ( $show_forgot_link || $register_enabled || $magic_switch ) : ?>
				<div class="gg-booking-login-form__links">
					<?php if ( $show_forgot_link && '' !== $forgot_url ) : ?>
						<a href="<?php echo esc_url( $forgot_url ); ?>" class="gg-booking-login-form__link">
							<?php echo esc_html( $forgot_text ); ?>
						</a>
					<?php endif; ?>
					<?php if ( $magic_switch && '' !== $magic_switch_text ) : ?>
						<a href="#" data-gg-auth-switch="magic" class="gg-booking-login-form__link">
							<?php echo esc_html( $magic_switch_text ); ?>
						</a>
					<?php endif; ?>
					<?php if ( $register_enabled ) : ?>
						<?php
						// In-place switch to the register panel (data-gg-auth-switch,
						// handled by gg-booking-login.js). The URL is an optional
						// no-JS fallback to a dedicated Register page; with JS on,
						// the click is intercepted and the panel swaps in place.
						?>
						<a href="<?php echo esc_url( '' !== $signup_url ? $signup_url : '#' ); ?>" data-gg-auth-switch="register" class="gg-booking-login-form__link">
							<?php echo esc_html( $signup_text ); ?>
						</a>
					<?php endif; ?>
				</div>
			<?php endif; ?>
		</form>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Builds the magic-link panel `<form>` (ADR 0013). Reuses the login form's
	 * element classes so every Style section applies with no extra controls.
	 * `data-gg-auth="magic"` routes gg-booking-login.js to POST
	 * /auth/magic-request; the success copy rides `data-gg-magic-success` (the
	 * PasswordResetWidget slot pattern) so JS can swap the fields for the
	 * "check your email" state. The `website` input is the honeypot — real
	 * visitors never see it.
	 *
	 * @param array<string, mixed> $settings
	 * @param bool                 $switch_enabled 'Both' mode: show the
	 *                                             "Prefer a password?" in-place
	 *                                             switch to the login panel.
	 * @param bool                 $hidden         Render with the `hidden`
	 *                                             attribute (non-default panel).
	 */
	private function build_magic_form_html( array $settings, bool $switch_enabled, bool $hidden ): string {
		$show_heading = 'yes' === ( $settings['show_heading'] ?? '' );

		$heading_text = (string) ( $settings['magic_heading_text'] ?? __( 'Sign in', 'gather-grove-booking' ) );
		$intro_text   = (string) ( $settings['magic_intro_text']   ?? __( 'Enter your email and we\'ll send you a one-click sign-in link. No password to remember.', 'gather-grove-booking' ) );
		$email_label  = (string) ( $settings['magic_email_label']  ?? __( 'Email', 'gather-grove-booking' ) );
		$submit_text  = (string) ( $settings['magic_submit_text']  ?? __( 'Email me a sign-in link', 'gather-grove-booking' ) );
		$success_text = (string) ( $settings['magic_success_text'] ?? __( 'Check your email — your link is on its way. It works once, within 24 hours.', 'gather-grove-booking' ) );
		$switch_text  = (string) ( $settings['magic_switch_text']  ?? __( 'Prefer a password?', 'gather-grove-booking' ) );

		ob_start();
		?>
		<form class="gg-booking-login-form gg-booking-login-form--magic" data-gg-auth="magic" data-gg-auth-view="magic" data-gg-magic-success="<?php echo esc_attr( $success_text ); ?>" novalidate<?php echo $hidden ? ' hidden' : ''; ?>>
			<?php if ( $show_heading && '' !== $heading_text ) : ?>
				<h2 class="gg-booking-login-form__heading"><?php echo esc_html( $heading_text ); ?></h2>
			<?php endif; ?>

			<?php if ( '' !== $intro_text ) : ?>
				<p class="gg-booking-login-form__intro"><?php echo esc_html( $intro_text ); ?></p>
			<?php endif; ?>

			<div class="gg-booking-login-form__error" role="alert" aria-live="assertive"></div>
			<div class="gg-booking-login-form__success" role="status" aria-live="polite"></div>

			<label class="gg-booking-login-form__field">
				<span class="gg-booking-login-form__label"><?php echo esc_html( $email_label ); ?></span>
				<input
					type="email"
					name="email"
					class="gg-booking-login-form__input"
					autocomplete="email"
					required
				/>
			</label>

			<input type="text" name="website" value="" class="gg-booking-login-form__hp" tabindex="-1" autocomplete="off" aria-hidden="true" hidden />

			<button type="submit" class="gg-booking-btn gg-booking-btn--primary gg-booking-login-form__submit">
				<?php echo esc_html( $submit_text ); ?>
			</button>

			<?php if ( $switch_enabled && '' !== $switch_text ) : ?>
				<div class="gg-booking-login-form__links">
					<a href="#" data-gg-auth-switch="login" class="gg-booking-login-form__link">
						<?php echo esc_html( $switch_text ); ?>
					</a>
				</div>
			<?php endif; ?>
		</form>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Builds the register panel `<form>`. Reuses the same element classes as
	 * the login form so every Style section applies to it with no extra
	 * controls. Submits to POST /auth/register (name / email / password) —
	 * `data-gg-auth="register"` tells gg-booking-login.js which endpoint.
	 *
	 * @param array<string, mixed> $settings
	 * @param bool                 $hidden Render with the `hidden` attribute.
	 */
	private function build_register_form_html( array $settings, bool $hidden ): string {
		$show_heading   = 'yes' === ( $settings['show_heading'] ?? '' );
		$heading_text   = (string) ( $settings['register_heading_text'] ?? __( 'Create your account', 'gather-grove-booking' ) );
		$name_label     = (string) ( $settings['name_label']       ?? __( 'Name', 'gather-grove-booking' ) );
		$name_ph        = (string) ( $settings['name_placeholder'] ?? '' );
		$email_label    = (string) ( $settings['email_label']      ?? __( 'Email', 'gather-grove-booking' ) );
		$email_ph       = (string) ( $settings['email_placeholder'] ?? '' );
		$password_label = (string) ( $settings['password_label']   ?? __( 'Password', 'gather-grove-booking' ) );
		$submit_text    = (string) ( $settings['register_submit_text'] ?? __( 'Create Account', 'gather-grove-booking' ) );
		$login_switch   = (string) ( $settings['login_switch_text']    ?? __( 'Already have an account? Log in', 'gather-grove-booking' ) );

		// Phone is collected (and required) at registration only when the studio
		// has booking.require_phone on (default). When off, registration stays
		// phone-free as it always was.
		$require_phone = (bool) SettingsManager::get( 'booking.require_phone', true );
		$phone_label   = (string) ( $settings['phone_label'] ?? __( 'Phone', 'gather-grove-booking' ) );

		// No-JS fallback target for the "back to log in" switch — the configured
		// Login page when set, else '#'. With JS on, the click is intercepted
		// and the panel swaps in place (gg-booking-login.js).
		$login_url    = (string) SettingsManager::get( 'general.login_page_url', '' );
		$login_switch_href = '' !== $login_url ? $login_url : '#';

		ob_start();
		?>
		<form class="gg-booking-login-form gg-booking-login-form--register" data-gg-auth="register" data-gg-auth-view="register" novalidate<?php echo $hidden ? ' hidden' : ''; ?>>
			<?php if ( $show_heading && '' !== $heading_text ) : ?>
				<h2 class="gg-booking-login-form__heading"><?php echo esc_html( $heading_text ); ?></h2>
			<?php endif; ?>

			<div class="gg-booking-login-form__error" role="alert" aria-live="assertive"></div>

			<label class="gg-booking-login-form__field">
				<span class="gg-booking-login-form__label"><?php echo esc_html( $name_label ); ?></span>
				<input
					type="text"
					name="name"
					class="gg-booking-login-form__input"
					autocomplete="name"
					<?php if ( '' !== $name_ph ) : ?>placeholder="<?php echo esc_attr( $name_ph ); ?>"<?php endif; ?>
				/>
			</label>

			<label class="gg-booking-login-form__field">
				<span class="gg-booking-login-form__label"><?php echo esc_html( $email_label ); ?></span>
				<input
					type="email"
					name="email"
					class="gg-booking-login-form__input"
					autocomplete="email"
					required
					<?php if ( '' !== $email_ph ) : ?>placeholder="<?php echo esc_attr( $email_ph ); ?>"<?php endif; ?>
				/>
			</label>

			<?php if ( $require_phone ) : ?>
				<label class="gg-booking-login-form__field">
					<span class="gg-booking-login-form__label"><?php echo esc_html( $phone_label ); ?></span>
					<input
						type="tel"
						name="phone"
						class="gg-booking-login-form__input"
						autocomplete="tel"
						required
					/>
				</label>
			<?php endif; ?>

			<label class="gg-booking-login-form__field">
				<span class="gg-booking-login-form__label"><?php echo esc_html( $password_label ); ?></span>
				<input
					type="password"
					name="password"
					class="gg-booking-login-form__input"
					autocomplete="new-password"
					required
					minlength="8"
				/>
			</label>

			<button type="submit" class="gg-booking-btn gg-booking-btn--primary gg-booking-login-form__submit">
				<?php echo esc_html( $submit_text ); ?>
			</button>

			<div class="gg-booking-login-form__links">
				<a href="<?php echo esc_url( $login_switch_href ); ?>" data-gg-auth-switch="login" class="gg-booking-login-form__link">
					<?php echo esc_html( $login_switch ); ?>
				</a>
			</div>
		</form>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Returns the account-button icon HTML (Elementor ICONS control), or '' when
	 * no icon is set. The `__icon` class lets the Icon Size / Spacing controls
	 * target it; the glyph inherits the button text colour via currentColor.
	 *
	 * @param array<string, mixed> $settings
	 */
	private function account_icon_html( array $settings ): string {
		$icon = $settings['account_icon'] ?? [];
		if ( empty( $icon['value'] ) ) {
			return '';
		}
		// Guard BEFORE the buffer opens: if Elementor is unavailable the
		// missing class would fatal inside the buffer and leak it.
		if ( ! class_exists( '\Elementor\Icons_Manager' ) ) {
			return '';
		}
		ob_start();
		try {
			\Elementor\Icons_Manager::render_icon(
				$icon,
				[ 'class' => 'gg-booking-login-button__icon', 'aria-hidden' => 'true' ]
			);
		} catch ( \Throwable $e ) {
			ob_end_clean();
			throw $e;
		}
		$html = (string) ob_get_clean();
		return $html;
	}

	/**
	 * Builds the inner HTML + an optional aria-label for an account button,
	 * honouring the icon / position / icon-only settings. Shared by the
	 * logged-out trigger, the logged-in Dashboard button, and the editor mock.
	 *
	 * @param array<string, mixed> $settings
	 * @return array{0:string,1:string} `[ inner_html, aria_attr ]` — aria_attr
	 *         is a ready-to-print ` aria-label="…"` (empty unless icon-only).
	 */
	private function account_button_content( array $settings, string $label ): array {
		$label_html = '<span class="gg-booking-login-button__label">' . esc_html( $label ) . '</span>';
		$icon_html  = $this->account_icon_html( $settings );

		if ( '' === $icon_html ) {
			return [ $label_html, '' ]; // No icon → plain label (pre-icon markup).
		}

		if ( 'yes' === ( $settings['account_icon_only'] ?? '' ) ) {
			// Icon as the sole content; the label becomes the accessible name so
			// screen readers still announce the action.
			return [ $icon_html, ' aria-label="' . esc_attr( $label ) . '"' ];
		}

		$inner = 'after' === ( $settings['account_icon_position'] ?? 'before' )
			? $label_html . $icon_html
			: $icon_html . $label_html;
		return [ $inner, '' ];
	}

	/**
	 * Button-mode trigger. The form is rendered inside a data-modal-form
	 * attribute (escaped) so the JS can transplant it into the modal body
	 * on click — no second round-trip to the server.
	 *
	 * @param array<string, mixed> $settings
	 */
	private function render_login_button( array $settings ): void {
		$btn_text     = (string) ( $settings['button_text']  ?? __( 'Log In', 'gather-grove-booking' ) );
		$modal_title  = (string) ( $settings['heading_text'] ?? __( 'Log In', 'gather-grove-booking' ) );
		if ( '' === trim( $modal_title ) ) {
			$modal_title = __( 'Log In', 'gather-grove-booking' );
		}
		$position     = 'top' === ( $settings['modal_vertical_position'] ?? 'center' ) ? 'top' : 'center';

		// Hide heading inside the modal body (the modal already has its own
		// title bar). We do this by passing a copy of $settings with the
		// heading disabled.
		$modal_settings = $settings;
		$modal_settings['show_heading'] = '';

		$form_html = $this->build_form_html( $modal_settings );

		[ $inner, $aria ] = $this->account_button_content( $settings, $btn_text );

		// Text-Link style drops the button chrome (and with it the .gg-booking-btn
		// Style controls) — it is the quiet variant for a header that already
		// carries a primary CTA. Everything else about the trigger is identical.
		$classes = 'link' === ( $settings['logged_out_style'] ?? 'button' )
			? 'gg-booking-login-button gg-booking-login-button--link'
			: 'gg-booking-btn gg-booking-btn--primary gg-booking-login-button';

		echo wp_kses( sprintf(
			'<div class="gg-booking-login-button-wrap"><a href="#" class="%1$s" data-gg-booking-login-trigger="1" data-modal-title="%2$s" data-modal-position="%3$s" data-modal-form="%4$s"%5$s>%6$s</a></div>',
			esc_attr( $classes ),
			esc_attr( $modal_title ),
			esc_attr( $position ),
			esc_attr( $form_html ),
			$aria,
			$inner
		), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
	}

	/**
	 * Renders whichever logged-in surface is configured.
	 *
	 * @param array<string, mixed> $settings
	 */
	private function render_logged_in( array $settings, string $display_mode ): void {
		$behaviour = (string) ( $settings['logged_in_behaviour'] ?? 'panel' );

		// Auto-coerce when display_mode is 'button' and the studio left the
		// default 'panel' behaviour — a button-mode widget in a header
		// would render a big inline panel which is rarely what's wanted.
		// The Logged-In Behaviour control's description nudges studios
		// to pick 'dashboard_button' for button mode but this guard
		// protects against forgotten config.
		if ( 'button' === $display_mode && 'panel' === $behaviour ) {
			$behaviour = 'dashboard_button';
		}

		if ( 'hide' === $behaviour ) {
			return;
		}

		$user_id      = get_current_user_id();
		$dashboard_url = LoginRedirectService::resolve_for_user( $user_id );

		if ( 'account_menu' === $behaviour ) {
			$this->render_account_menu( $settings );
			return;
		}

		if ( 'dashboard_button' === $behaviour ) {
			$this->render_dashboard_button( $settings, $dashboard_url );
			return;
		}

		$this->render_panel( $settings, $dashboard_url );
	}

	/**
	 * The "button-mode logged-in" surface — a single Dashboard CTA, with
	 * optional avatar prepended. Visually mirrors the logged-out button.
	 *
	 * @param array<string, mixed> $settings
	 */
	private function render_dashboard_button( array $settings, string $url ): void {
		$label       = (string) ( $settings['dashboard_cta_label'] ?? __( 'My Dashboard', 'gather-grove-booking' ) );
		$show_avatar = 'yes' === ( $settings['show_avatar'] ?? '' );
		$avatar_size = (int) ( $settings['avatar_size']['size'] ?? 32 );
		$avatar_size = max( 16, min( 120, $avatar_size ) );
		$user_id     = get_current_user_id();

		[ $inner, $aria ] = $this->account_button_content( $settings, $label );

		$avatar_html = '';
		if ( $show_avatar ) {
			$avatar_html = (string) get_avatar( $user_id, $avatar_size, '', '', [
				'class'      => 'gg-booking-login-button__avatar',
				'extra_attr' => 'aria-hidden="true"',
			] );
		}

		echo wp_kses( sprintf(
			'<div class="gg-booking-login-button-wrap"><a href="%1$s" class="gg-booking-btn gg-booking-btn--primary gg-booking-login-button gg-booking-login-button--dashboard"%2$s>%3$s%4$s</a></div>',
			esc_url( $url ),
			$aria,
			wp_kses_post( $avatar_html ),
			$inner
		), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
	}

	/**
	 * The Account Menu — an avatar pill that opens the member's own links.
	 *
	 * Built on <details>/<summary> rather than a JS dropdown, and that is a
	 * correctness decision rather than a stylistic one. Communities renders its
	 * rooms at `/spaces/{slug}`, a rewrite endpoint with no post behind it —
	 * where Elementor's `Frontend::wp_footer()` takes an early return because
	 * `_has_elementor_in_page` was never raised, so `elementorFrontendConfig`
	 * is never printed and NO widget handler runs. A scripted dropdown would be
	 * dead on exactly the pages members spend their time on. A <details> opens
	 * anyway, and brings keyboard and screen-reader behaviour with it for free.
	 *
	 * gg-booking-login.js adds only the two things <details> does not give us
	 * (close on outside click, close on Escape) — both pure enhancements.
	 *
	 * @param array<string, mixed> $settings
	 */
	private function render_account_menu( array $settings ): void {
		$user = wp_get_current_user();
		if ( ! ( $user instanceof \WP_User ) || ! $user->exists() ) {
			return;
		}

		$show_name   = 'yes' === ( $settings['account_menu_show_name']   ?? 'yes' );
		$show_unread = 'yes' === ( $settings['account_menu_show_unread'] ?? 'yes' );
		$show_logout = 'yes' === ( $settings['show_logout']              ?? 'yes' );

		$unread = $show_unread ? $this->account_unread_count() : 0;

		// A separator does not emit a row of its own — it marks the NEXT row as
		// the start of a group, which is what the rule above it actually is.
		$rows    = '';
		$pending = false;
		foreach ( $this->account_menu_items( $settings ) as $item ) {
			if ( 'separator' === $item['type'] ) {
				$pending = true;
				continue;
			}

			$rows   .= $this->account_menu_row(
				$item['url'],
				$item['label'],
				$pending,
				'inbox' === $item['type'] ? $unread : 0,
				(string) ( $item['atts'] ?? '' )
			);
			$pending = false;
		}

		if ( $show_logout ) {
			$rows .= $this->account_menu_row(
				wp_logout_url( home_url( '/' ) ),
				(string) ( $settings['logout_label'] ?? __( 'Sign out', 'gather-grove-booking' ) ),
				true,
				0
			);
		}

		// Nothing resolved and no logout — render nothing rather than an empty
		// pill that opens onto a blank card.
		if ( '' === $rows ) {
			return;
		}

		$display_name = '' !== $user->display_name ? $user->display_name : $user->user_login;
		$first        = '' !== $user->first_name ? $user->first_name : $display_name;

		$label = $unread > 0
			? sprintf(
				/* translators: 1: member name, 2: number of unread notifications. */
				_n( 'Account menu for %1$s — %2$d unread', 'Account menu for %1$s — %2$d unread', $unread, 'gather-grove-booking' ),
				$display_name,
				$unread
			)
			: sprintf(
				/* translators: %s: member name. */
				__( 'Account menu for %s', 'gather-grove-booking' ),
				$display_name
			);

		$html = sprintf(
			'<details class="gg-booking-login-account" data-gg-account-menu="1">'
				. '<summary class="gg-booking-login-account__toggle" aria-label="%1$s" title="%1$s">'
					. '<span class="gg-booking-login-account__badge-wrap">%2$s%3$s</span>'
					. '%4$s'
					. '<span class="gg-booking-login-account__caret" aria-hidden="true"></span>'
				. '</summary>'
				. '<nav class="gg-booking-login-account__panel" aria-label="%5$s"><ul>%6$s</ul></nav>'
			. '</details>',
			esc_attr( $label ),
			$this->account_badge_html( $user ),
			$this->account_unread_badge( $unread, 'gg-booking-login-account__unread--pill' ),
			$show_name
				? '<span class="gg-booking-login-account__name">' . esc_html( $first ) . '</span>'
				: '',
			esc_attr__( 'Account', 'gather-grove-booking' ),
			$rows
		);

		echo wp_kses( $html, \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
	}

	/**
	 * One row of the menu panel.
	 *
	 * $atts carries the already-escaped target/rel pair for a Custom Link that
	 * asked for one; every built-in destination is on this site and passes ''.
	 */
	private function account_menu_row( string $url, string $label, bool $starts_group, int $unread, string $atts = '' ): string {
		return sprintf(
			'<li%1$s><a href="%2$s"%3$s>%4$s%5$s</a></li>',
			$starts_group ? ' class="gg-booking-login-account__sep"' : '',
			esc_url( $url ),
			$atts,
			esc_html( $label ),
			$this->account_unread_badge( $unread, 'gg-booking-login-account__unread--row' )
		);
	}

	/**
	 * The avatar badge: a two-letter monogram with the member's photo layered
	 * over it.
	 *
	 * The monogram is the BASE layer, always rendered, and the photo is
	 * requested with `default=404` so Gravatar declines rather than serving its
	 * grey mystery-person. When the request 404s the JS drops the <img> and the
	 * monogram — already sitting underneath — shows through.
	 *
	 * Inspire Roots does this with `onerror="this.remove()"`, which cannot come
	 * with us: `wp_kses()` strips every event-handler attribute, always, and
	 * widening WidgetKses to admit one would be a hole in the escaper (and the
	 * exact shape of thing the wp.org reviewers are currently reading). The
	 * listener lives in gg-booking-login.js instead — same behaviour, no inline
	 * handler.
	 *
	 * Note the URL comes from `get_avatar_url()` rather than from
	 * `Identity::photo_attachment_id()` directly, deliberately: Communities'
	 * AvatarResolver hooks `pre_get_avatar_data` and gives a member's OWN
	 * chosen photo precedence over the studio's administrative headshot.
	 * Reaching past it would silently invert that.
	 */
	private function account_badge_html( \WP_User $user ): string {
		$avatar = (string) get_avatar_url( $user->ID, [ 'size' => 96, 'default' => '404' ] );

		$img = '' !== $avatar
			? sprintf(
				'<img class="gg-booking-login-account__avatar" src="%s" alt="" width="36" height="36" loading="lazy" data-gg-account-avatar="1" />',
				esc_url( $avatar )
			)
			: '';

		return sprintf(
			'<span class="gg-booking-login-account__badge">'
				. '<span class="gg-booking-login-account__initials" aria-hidden="true">%s</span>%s'
			. '</span>',
			esc_html( $this->account_initials( $user ) ),
			$img
		);
	}

	/**
	 * The two-letter monogram shown when a member has no photograph.
	 *
	 * A word contributes its first LETTER, not its first character. Members
	 * routinely carry a parenthesised nickname — "Annabella (Ella) Folger" —
	 * and taking the raw first character monograms them "A(". Punctuation-only
	 * words are skipped entirely rather than emitting a bracket, so that name
	 * yields "AE" and a hyphenated surname still reads from its first letter.
	 */
	private function account_initials( \WP_User $user ): string {
		$source = trim( $user->first_name . ' ' . $user->last_name );
		if ( '' === $source ) {
			$source = (string) $user->display_name;
		}

		$words = preg_split( '/\s+/', $source, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $words ) ) {
			$words = [];
		}

		$initials = '';
		foreach ( $words as $word ) {
			// Strip leading punctuation/symbols; keep the first letter or digit.
			$letter = preg_replace( '/^[^\p{L}\p{N}]+/u', '', $word );
			if ( ! is_string( $letter ) || '' === $letter ) {
				continue;
			}

			$initials .= mb_substr( $letter, 0, 1 );
			if ( mb_strlen( $initials ) >= 2 ) {
				break;
			}
		}

		return '' !== $initials ? mb_strtoupper( $initials ) : '?';
	}

	/**
	 * Unread in-app notifications for the current member, memoised per request
	 * because the pill and the Inbox row both ask.
	 */
	private function account_unread_count(): int {
		static $count = null;
		if ( null !== $count ) {
			return $count;
		}

		$count = is_user_logged_in()
			? \GatherGrove\Booking\PublicApi\Notify::unread_count( get_current_user_id() )
			: 0;

		return $count;
	}

	/**
	 * The unread pill, or '' when there is nothing waiting.
	 *
	 * The printed figure caps at 9+ so a long-dormant account cannot stretch
	 * the header; the aria-label carries the real number.
	 */
	private function account_unread_badge( int $count, string $extra_class ): string {
		if ( $count < 1 ) {
			return '';
		}

		return sprintf(
			'<span class="gg-booking-login-account__unread %s" aria-label="%s">%s</span>',
			esc_attr( $extra_class ),
			esc_attr(
				sprintf(
					/* translators: %d: number of unread notifications. */
					_n( '%d unread notification', '%d unread notifications', $count, 'gather-grove-booking' ),
					$count
				)
			),
			esc_html( $count > 9 ? '9+' : (string) $count )
		);
	}

	/**
	 * Resolve the configured repeater rows into renderable items.
	 *
	 * Every type answers its own URL and its own availability. An item that
	 * cannot resolve is DROPPED, not rendered pointing at a guessed slug — a
	 * menu row that 404s is worse than a menu row that is not there.
	 *
	 * @param array<string, mixed> $settings
	 * @return array<int, array{type:string, label:string, url:string}>
	 */
	private function account_menu_items( array $settings ): array {
		$rows = $settings['account_menu_items'] ?? [];
		if ( ! is_array( $rows ) ) {
			return [];
		}

		$out = [];
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$type = (string) ( $row['item_type'] ?? '' );

			if ( 'separator' === $type ) {
				$out[] = [ 'type' => 'separator', 'label' => '', 'url' => '' ];
				continue;
			}

			$url  = 'custom' === $type
				? (string) ( $row['item_url']['url'] ?? '' )
				: $this->account_menu_url( $type );
			$atts = 'custom' === $type ? $this->account_link_atts( $row['item_url'] ?? [] ) : '';

			if ( '' === $url ) {
				continue;
			}

			$label = trim( (string) ( $row['item_label'] ?? '' ) );
			if ( '' === $label ) {
				$label = $this->account_menu_default_label( $type );
			}
			if ( '' === $label ) {
				continue;
			}

			$out[] = [ 'type' => $type, 'label' => $label, 'url' => $url, 'atts' => $atts ];
		}

		/**
		 * Filter the resolved Account Menu items.
		 *
		 * The seam for surfaces this widget does not know about — another GG
		 * plugin, or a host site's own member page. Each item is
		 * `[ 'type' => string, 'label' => string, 'url' => string, 'atts' => string ]`
		 * (`atts` optional, pre-escaped ` target=… rel=…`); `type` 'separator'
		 * needs no label/url. An item missing a label or url is dropped. Items
		 * render in array order, before the automatic Sign out row. This shape
		 * is a cross-plugin contract (docs/booking-contract.md §4): Courses
		 * adds its "My Courses" row here (`type => 'my_courses'`, right after
		 * `my_account`, skipped when an item already points at the same URL),
		 * so Booking ships no competing default item.
		 *
		 * @param array<int, array{type:string, label:string, url:string, atts?:string}> $out
		 */
		$out = (array) apply_filters( 'gather_grove/booking/account_menu_items', $out );

		return array_values(
			array_filter(
				$out,
				static function ( $item ): bool {
					return is_array( $item )
						&& isset( $item['type'] )
						&& ( 'separator' === $item['type'] || ( ! empty( $item['label'] ) && ! empty( $item['url'] ) ) );
				}
			)
		);
	}

	/**
	 * target/rel for a Custom Link row, from Elementor's URL control.
	 *
	 * `noopener` rides along with a new tab unconditionally — a menu row is a
	 * link the member trusts, and the reverse-tabnabbing hole is not worth
	 * leaving open for the sake of one attribute.
	 *
	 * @param mixed $link The URL control value.
	 */
	private function account_link_atts( $link ): string {
		if ( ! is_array( $link ) ) {
			return '';
		}

		$atts = '';
		$rel  = [];

		if ( ! empty( $link['is_external'] ) ) {
			$atts .= ' target="_blank"';
			$rel[] = 'noopener';
		}
		if ( ! empty( $link['nofollow'] ) ) {
			$rel[] = 'nofollow';
		}

		if ( $rel ) {
			$atts .= ' rel="' . esc_attr( implode( ' ', $rel ) ) . '"';
		}

		return $atts;
	}

	/**
	 * The destination for a typed item, or '' when it is unavailable — the
	 * page is not configured, the plugin is not active, or the viewer does not
	 * hold the role.
	 */
	private function account_menu_url( string $type ): string {
		switch ( $type ) {
			case 'my_account':
				return (string) SettingsManager::get( 'general.my_account_page_url', '' );

			case 'inbox':
				// The dashboard tabs are addressable (the front-end binds
				// location.hash), so #inbox opens the tab directly rather than
				// landing on the dashboard and leaving the member to find it.
				$account = (string) SettingsManager::get( 'general.my_account_page_url', '' );
				return '' !== $account ? $account . '#inbox' : '';

			case 'dashboard':
				return LoginRedirectService::resolve_for_user( get_current_user_id() );

			case 'instructor':
				$user = wp_get_current_user();
				if ( ! ( $user instanceof \WP_User ) || ! in_array( 'gg_instructor', (array) $user->roles, true ) ) {
					return '';
				}
				return (string) SettingsManager::get( 'general.instructor_dashboard_page_url', '' );

			case 'community':
				return class_exists( '\GatherGrove\Communities\Frontend\CommunityHomeView' )
					? (string) \GatherGrove\Communities\Frontend\CommunityHomeView::url()
					: '';

			case 'memberships':
				return (string) SettingsManager::get( 'general.memberships_page_url', '' );
		}

		return '';
	}

	/**
	 * The built-in label for a typed item, used when the studio leaves the
	 * repeater's Label field blank.
	 */
	private function account_menu_default_label( string $type ): string {
		switch ( $type ) {
			case 'my_account':
				return __( 'My Account', 'gather-grove-booking' );
			case 'inbox':
				return __( 'Inbox', 'gather-grove-booking' );
			case 'dashboard':
				return __( 'My Dashboard', 'gather-grove-booking' );
			case 'instructor':
				return sprintf(
					/* translators: %s: the studio's plural class label (e.g. "Classes", "Sessions") */
					__( 'My %s', 'gather-grove-booking' ),
					\GatherGrove\Booking\Utilities\LabelHelper::class_plural()
				);
			case 'community':
				return __( 'Community', 'gather-grove-booking' );
			case 'memberships':
				return __( 'Packages & Memberships', 'gather-grove-booking' );
		}

		return '';
	}

	/**
	 * The full Logged-In Panel — greeting + dashboard CTA + (optional)
	 * logout link.
	 *
	 * @param array<string, mixed> $settings
	 */
	private function render_panel( array $settings, string $dashboard_url ): void {
		$user_id       = get_current_user_id();
		$user          = wp_get_current_user();
		$first_name    = (string) get_user_meta( $user_id, 'first_name', true );
		$display_name  = $user instanceof \WP_User ? $user->display_name : '';
		$first_or_disp = '' !== $first_name ? $first_name : $display_name;

		$template      = (string) ( $settings['greeting_template'] ?? __( 'Welcome back, {first_name}.', 'gather-grove-booking' ) );
		$greeting      = strtr(
			$template,
			[
				'{first_name}'   => $first_or_disp,
				'{display_name}' => $display_name,
			]
		);

		$cta_label     = (string) ( $settings['dashboard_cta_label'] ?? __( 'My Dashboard', 'gather-grove-booking' ) );
		$show_avatar   = 'yes' === ( $settings['show_avatar'] ?? '' );
		$avatar_size   = (int) ( $settings['avatar_size']['size'] ?? 48 );
		$avatar_size   = max( 16, min( 120, $avatar_size ) );
		$show_logout   = 'yes' === ( $settings['show_logout'] ?? '' );
		$logout_label  = (string) ( $settings['logout_label']     ?? __( 'Sign out', 'gather-grove-booking' ) );
		$logout_url    = wp_logout_url( home_url( '/' ) );

		echo '<div class="gg-booking-login-panel">';

		echo '<div class="gg-booking-login-panel__header">';
		if ( $show_avatar ) {
			$avatar = get_avatar( $user_id, $avatar_size, '', '', [
				'class'      => 'gg-booking-login-panel__avatar',
				'extra_attr' => 'aria-hidden="true"',
			] );
			echo wp_kses_post( (string) $avatar );
		}
		echo '<p class="gg-booking-login-panel__greeting">' . esc_html( $greeting ) . '</p>';
		echo '</div>';

		echo '<div class="gg-booking-login-panel__actions">';
		printf(
			'<a href="%s" class="gg-booking-btn gg-booking-btn--primary gg-booking-login-panel__cta">%s</a>',
			esc_url( $dashboard_url ),
			esc_html( $cta_label )
		);

		if ( $show_logout ) {
			printf(
				'<a href="%s" class="gg-booking-login-panel__logout">%s</a>',
				esc_url( $logout_url ),
				esc_html( $logout_label )
			);
		}
		echo '</div>';

		echo '</div>';
	}

	/**
	 * Renders ONE preview state at a time (chosen via Content → Editor Preview →
	 * Preview state) so each is styleable on its own (rule 117 / Kit
	 * EditorPreviewControls). Uses the same class names as the live render so
	 * Style controls preview accurately.
	 *
	 * @param array<string, mixed> $settings
	 */
	private function render_editor_placeholder( array $settings ): void {
		// One mutually-exclusive state at a time. The control has NO front-end
		// effect; the published page resolves the real state at request time.
		$state = $this->gg_preview_state( $settings );
		if ( ! in_array( $state, [ 'form', 'button', 'panel', 'logged_in_button', 'account_menu', 'modal' ], true ) ) {
			$state = 'form';
		}

		// Default the preview to match Display Mode so a Button + Modal (or Auto-
		// resolves-to-button) widget previews the trigger BUTTON out of the box —
		// not the inline form. Without this the canvas shows the form card (capped
		// at form_max_width, reading as "modal width") while the studio thinks
		// they're styling the button, and the Account Button / Icon Only controls
		// appear to do nothing. Only kicks in while the preview-state switcher is
		// at its 'form' default; explicitly picking any other state still wins.
		if ( 'form' === $state
			&& 'button' === $this->resolve_display_mode( (string) ( $settings['display_mode'] ?? 'inline' ) )
		) {
			$state = 'button';
		}

		$labels = [
			'form'             => esc_html__( 'Logged-Out Form (inline mode)', 'gather-grove-booking' ),
			'button'           => esc_html__( 'Logged-Out Button (button mode)', 'gather-grove-booking' ),
			'panel'            => esc_html__( 'Logged-In Panel', 'gather-grove-booking' ),
			'logged_in_button' => esc_html__( 'Logged-In Button (Dashboard)', 'gather-grove-booking' ),
			'account_menu'     => esc_html__( 'Logged-In Account Menu', 'gather-grove-booking' ),
			'modal'            => esc_html__( 'Modal (button mode active)', 'gather-grove-booking' ),
		];

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
		echo wp_kses( $this->gg_widget_wrapper_open(
			$settings,
			array(
				'base'         => 'gg-booking-widget-inner',
				'marker'       => 'gg-booking--gg',
			)
		), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
		// Force-state preview class (gg-force-hover / -focus) on the inner root so
		// descendant buttons/inputs show the state without interaction (editor only).
		$force_class = trim( 'gg-booking-login gg-booking-login--editor ' . $this->gg_interactive_state_class( $settings ) );
		echo '<div class="' . esc_attr( $force_class ) . '">';

		// Orienting caption — suppressed by default so the canvas matches live
		// (rule 117 / EditorHintControls); studios flip "Show editor hint" on.
		echo wp_kses( $this->gg_editor_hint_label( $labels[ $state ], $settings ), \GatherGrove\Booking\Utilities\WidgetKses::allowed() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- helper returns escaped markup.

		switch ( $state ) {
			case 'button':
				$btn_text         = (string) ( $settings['button_text'] ?? __( 'Log In', 'gather-grove-booking' ) );
				[ $inner, $aria ] = $this->account_button_content( $settings, $btn_text );
				echo wp_kses( '<div class="gg-booking-login-button-wrap"><a href="#" class="gg-booking-btn gg-booking-btn--primary gg-booking-login-button"' . $aria . '>' . $inner . '</a></div>', \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
				break;

			case 'logged_in_button':
				// Mirrors render_dashboard_button() with a placeholder avatar (no
				// real user in the editor). Previews the account icon in its
				// logged-in context + the dashboard button styling.
				$dash_label       = (string) ( $settings['dashboard_cta_label'] ?? __( 'My Dashboard', 'gather-grove-booking' ) );
				[ $inner, $aria ] = $this->account_button_content( $settings, $dash_label );
				$avatar_html      = '';
				if ( 'yes' === ( $settings['show_avatar'] ?? '' ) ) {
					$avatar_html = '<img class="gg-booking-login-button__avatar" src="' . esc_url( self::placeholder_image_src() ) . '" alt="" aria-hidden="true">';
				}
				echo wp_kses( '<div class="gg-booking-login-button-wrap"><a href="#" class="gg-booking-btn gg-booking-btn--primary gg-booking-login-button gg-booking-login-button--dashboard"' . $aria . '>' . $avatar_html . $inner . '</a></div>', \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
				break;

			case 'panel':
				$this->render_panel_mock( $settings );
				break;

			case 'account_menu':
				$this->render_account_menu_mock( $settings );
				break;

			case 'modal':
				$this->render_modal_mock( $settings );
				break;

			case 'form':
			default:
				// for_editor=true renders BOTH login + register panels (when
				// sign-up is enabled) so the register panel is styleable without
				// faking an in-place switch (rule 117).
				echo wp_kses( $this->build_form_html( $settings, true ), $this->kses_form_tags() );
				break;
		}

		echo '</div>';
		echo '</div>';
	}

	/**
	 * Static mock of the logged-in panel for editor preview. Uses sample
	 * user data so studios can preview without being logged in.
	 *
	 * @param array<string, mixed> $settings
	 */
	private function render_panel_mock( array $settings ): void {
		$template     = (string) ( $settings['greeting_template'] ?? __( 'Welcome back, {first_name}.', 'gather-grove-booking' ) );
		$greeting     = strtr( $template, [ '{first_name}' => __( 'Maya', 'gather-grove-booking' ), '{display_name}' => __( 'Maya R.', 'gather-grove-booking' ) ] );
		$cta_label    = (string) ( $settings['dashboard_cta_label'] ?? __( 'My Dashboard', 'gather-grove-booking' ) );
		$show_avatar  = 'yes' === ( $settings['show_avatar'] ?? '' );
		$show_logout  = 'yes' === ( $settings['show_logout'] ?? '' );
		$logout_label = (string) ( $settings['logout_label'] ?? __( 'Sign out', 'gather-grove-booking' ) );

		echo '<div class="gg-booking-login-panel">';
		echo '<div class="gg-booking-login-panel__header">';
		if ( $show_avatar ) {
			// Placeholder avatar — Elementor's stock placeholder image.
			echo '<img class="gg-booking-login-panel__avatar" src="' . esc_url( self::placeholder_image_src() ) . '" alt="" aria-hidden="true">';
		}
		echo '<p class="gg-booking-login-panel__greeting">' . esc_html( $greeting ) . '</p>';
		echo '</div>';
		echo '<div class="gg-booking-login-panel__actions">';
		echo '<a href="#" class="gg-booking-btn gg-booking-btn--primary gg-booking-login-panel__cta">' . esc_html( $cta_label ) . '</a>';
		if ( $show_logout ) {
			echo '<a href="#" class="gg-booking-login-panel__logout">' . esc_html( $logout_label ) . '</a>';
		}
		echo '</div>';
		echo '</div>';
	}

	/**
	 * Static mock of the account menu, rendered OPEN so the panel and its rows
	 * are styleable on the canvas (a closed <details> would hide half the
	 * controls' effects).
	 *
	 * Deliberately does NOT resolve real URLs or availability. On the canvas the
	 * viewer is whoever is editing, so live resolution would hide the Instructor
	 * row from a non-instructor admin and the Community row on a site without
	 * Communities — i.e. the studio would be styling a menu they cannot see.
	 * Every configured row is shown here; the published page does the real
	 * filtering.
	 *
	 * @param array<string, mixed> $settings
	 */
	private function render_account_menu_mock( array $settings ): void {
		$show_name   = 'yes' === ( $settings['account_menu_show_name']   ?? 'yes' );
		$show_unread = 'yes' === ( $settings['account_menu_show_unread'] ?? 'yes' );
		$show_logout = 'yes' === ( $settings['show_logout']              ?? 'yes' );

		$rows    = '';
		$pending = false;
		foreach ( (array) ( $settings['account_menu_items'] ?? [] ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$type = (string) ( $row['item_type'] ?? '' );
			if ( 'separator' === $type ) {
				$pending = true;
				continue;
			}

			$label = trim( (string) ( $row['item_label'] ?? '' ) );
			if ( '' === $label ) {
				$label = $this->account_menu_default_label( $type );
			}
			if ( '' === $label ) {
				continue;
			}

			$rows   .= $this->account_menu_row( '#', $label, $pending, ( $show_unread && 'inbox' === $type ) ? 3 : 0 );
			$pending = false;
		}

		if ( $show_logout ) {
			$rows .= $this->account_menu_row(
				'#',
				(string) ( $settings['logout_label'] ?? __( 'Sign out', 'gather-grove-booking' ) ),
				true,
				0
			);
		}

		$badge = '<span class="gg-booking-login-account__badge">'
			// Not translatable — it is a mock monogram for the canvas, and the
			// initials of the sample name beside it.
			. '<span class="gg-booking-login-account__initials" aria-hidden="true">MR</span>'
			. '</span>';

		echo wp_kses(
			'<details class="gg-booking-login-account" open>'
				. '<summary class="gg-booking-login-account__toggle">'
					. '<span class="gg-booking-login-account__badge-wrap">' . $badge
					. ( $show_unread ? $this->account_unread_badge( 3, 'gg-booking-login-account__unread--pill' ) : '' )
					. '</span>'
					. ( $show_name ? '<span class="gg-booking-login-account__name">' . esc_html__( 'Maya', 'gather-grove-booking' ) . '</span>' : '' )
					. '<span class="gg-booking-login-account__caret" aria-hidden="true"></span>'
				. '</summary>'
				. '<nav class="gg-booking-login-account__panel"><ul>' . $rows . '</ul></nav>'
			. '</details>',
			\GatherGrove\Booking\Utilities\WidgetKses::allowed()
		);
	}

	/**
	 * Static mock of the modal (no body-mount, no backdrop) so studios can
	 * style the modal container in the editor.
	 *
	 * @param array<string, mixed> $settings
	 */
	private function render_modal_mock( array $settings ): void {
		$modal_title = (string) ( $settings['heading_text'] ?? __( 'Welcome back', 'gather-grove-booking' ) );
		if ( '' === trim( $modal_title ) ) {
			$modal_title = __( 'Log In', 'gather-grove-booking' );
		}

		// Render the modal inline (not body-mounted, not with backdrop) so it
		// sits in the editor canvas. The `--preview` modifier (editor-only; the
		// live JS-built modal never carries it) flows the modal in place —
		// position/transform reset in CSS, NOT inline, so the Modal Container
		// style controls (max-width, radius, border, background) preview live
		// (the 0.7.7 "no inline style in the placeholder" lesson).
		// Mirror the live GGModal structure (rule 9 / 117) so the Modal Container
		// + close Style controls — now targeting `.gg-modal.gg-booking-login-modal`
		// — preview in-canvas. `--preview` flows the dialog in place (CSS resets
		// GGModal's closed-state transform; no inline style — the 0.7.7 lesson).
		echo '<div class="gg-booking-login-modal-mock">';
		echo '<div class="gg-modal gg-modal--narrow gg-booking-login-modal gg-booking-login-modal--preview" role="dialog" aria-modal="true">';
		echo '<div class="gg-modal__header">';
		echo '<h2 class="gg-modal__title">' . esc_html( $modal_title ) . '</h2>';
		echo '<button type="button" class="gg-modal__close" aria-label="' . esc_attr__( 'Close', 'gather-grove-booking' ) . '"><svg class="gg-modal__close-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M6 6 18 18M18 6 6 18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>';
		echo '</div>';
		echo '<div class="gg-modal__body">';

		$mock_settings = $settings;
		$mock_settings['show_heading'] = '';
		echo wp_kses( $this->build_form_html( $mock_settings, true ), $this->kses_form_tags() );

		echo '</div>';
		echo '</div>';
		echo '</div>';
	}

	/**
	 * Returns the wp_kses allowed-tags array for the login form HTML.
	 *
	 * @return array<string, array<string, bool>>
	 */
	private function kses_form_tags(): array {
		$tags = wp_kses_allowed_html( 'post' );

		$tags['form']   = [ 'class' => true, 'novalidate' => true, 'method' => true, 'action' => true, 'id' => true, 'hidden' => true, 'data-gg-auth' => true, 'data-gg-auth-view' => true, 'data-gg-magic-success' => true ];
		$tags['input']  = [ 'type' => true, 'name' => true, 'class' => true, 'value' => true, 'autocomplete' => true, 'required' => true, 'placeholder' => true, 'checked' => true, 'tabindex' => true, 'id' => true, 'aria-hidden' => true, 'minlength' => true, 'hidden' => true ];
		$tags['button'] = [ 'type' => true, 'class' => true, 'id' => true ];
		$tags['label']  = [ 'class' => true, 'for' => true ];

		// Preserve the 'post' defaults for <div> and <a> and add the auth-switch
		// data-* attributes (the auth wrapper's default-view + the in-place
		// switch links). Merging keeps href/rel/role/aria-* etc. intact.
		$tags['div'] = array_merge( $tags['div'] ?? [], [ 'class' => true, 'data-gg-default-view' => true ] );
		$tags['a']   = array_merge( $tags['a'] ?? [], [ 'data-gg-auth-switch' => true ] );

		return $tags;
	}

	public function render(): void {
		$settings = $this->get_settings_for_display();

		if ( self::is_edit_mode() ) {
			$this->render_editor_placeholder( $settings );
			return;
		}

		$display_mode = $this->resolve_display_mode( (string) ( $settings['display_mode'] ?? 'inline' ) );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
		echo wp_kses( $this->gg_widget_wrapper_open(
			$settings,
			array(
				'base'         => 'gg-booking-widget-inner',
				'marker'       => 'gg-booking--gg',
			)
		), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
		echo '<div class="gg-booking-login gg-booking-login--' . esc_attr( $display_mode ) . '">';

		if ( is_user_logged_in() ) {
			$this->render_logged_in( $settings, $display_mode );
		} elseif ( 'button' === $display_mode ) {
			$this->render_login_button( $settings );
		} else {
			$this->render_form( $settings );
		}

		echo '</div>'; // .gg-booking-login
		echo '</div>'; // .gg-booking-widget-inner
	}
}
