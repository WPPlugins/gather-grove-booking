<?php
/**
 * Centralised wiring for every WP filter / action that re-routes the login
 * surface (lostpassword_url, login_url, login_init, retrieve_password_*).
 *
 * Extracted from Plugin::boot_login_redirect() so the bootstrap stays focused
 * on orchestration and these filter callbacks become testable named methods.
 * Behavior is preserved one-to-one from that extraction, plus a Login-Page
 * validity + reauth safety valve (2026-05-24): a missing / unpublished / moved
 * Login Page, or a forced re-auth, falls back to native wp-login.php so admins
 * can never be trapped behind a broken custom login (WP-CLI was previously the
 * only recovery). See configured_login_page_url().
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Notifications\PasswordResetEmail;
use WP_User;

defined( 'ABSPATH' ) || exit;

final class LoginUrlFilters {

	/**
	 * Wires every login-related URL filter + action.
	 *
	 * Keeps `login_redirect` here (delegates to LoginRedirectService) so every
	 * login-surface customisation lands in one class.
	 */
	public function register_hooks(): void {
		add_filter( 'login_redirect',             [ LoginRedirectService::class, 'filter_login_redirect' ], 10, 3 );
		add_filter( 'lostpassword_url',           [ $this, 'filter_lostpassword_url' ],           10, 2 );
		add_filter( 'login_url',                  [ $this, 'filter_login_url' ],                  10, 3 );
		add_action( 'login_init',                 [ $this, 'maybe_redirect_login_page' ],         1 );
		add_filter( 'retrieve_password_message',  [ $this, 'filter_retrieve_password_message' ],  10, 4 );
		add_filter( 'retrieve_password_title',    [ $this, 'filter_retrieve_password_title' ],    10, 3 );
		add_filter( 'retrieve_password_notification_email', [ $this, 'filter_retrieve_password_notification_email' ], 10, 4 );
	}

	/**
	 * Routes the WordPress-generated "lost password" link to the studio's
	 * configured Password Reset Page when set. Drives the Forgot Password
	 * link on the Login widget AND any plugin email that calls
	 * wp_lostpassword_url() so studios who replace the WP login UX never
	 * expose the wp-login.php reset screen.
	 */
	public function filter_lostpassword_url( string $default_url, string $redirect ): string {
		$reset_url = (string) SettingsManager::get( 'general.password_reset_page_url', '' );
		if ( '' === $reset_url ) {
			return $default_url;
		}
		if ( '' !== $redirect ) {
			$reset_url = add_query_arg( 'redirect_to', rawurlencode( $redirect ), $reset_url );
		}
		return $reset_url;
	}

	/**
	 * Re-points every WP-generated "log in" link at the studio's Login Page
	 * when configured. Pairs with maybe_redirect_login_page() which handles
	 * direct hits to /wp-login.php.
	 */
	public function filter_login_url( string $login_url, string $redirect, bool $force_reauth ): string {
		// Forced re-authentication (visiting wp-admin while logged out, or an
		// expired session) must always reach native wp-login.php so admins can
		// never be trapped behind a custom Login Page. The branded Login Page
		// serves ordinary front-end "log in" links only.
		if ( $force_reauth ) {
			return $login_url;
		}

		$page_url = $this->configured_login_page_url();
		if ( '' === $page_url ) {
			return $login_url;
		}

		$args = [];
		if ( '' !== $redirect ) {
			$args['redirect_to'] = rawurlencode( $redirect );
		}
		return ! empty( $args ) ? add_query_arg( $args, $page_url ) : $page_url;
	}

	/**
	 * The configured Login Page URL, but only when it resolves to a PUBLISHED
	 * page. A missing, unpublished, moved, or mistyped Login Page returns '' so
	 * every login-surface filter falls back to native wp-login.php instead of
	 * trapping users — especially admins — behind a broken redirect.
	 */
	private function configured_login_page_url(): string {
		$page_url = (string) SettingsManager::get( 'general.login_page_url', '' );
		if ( '' === $page_url ) {
			return '';
		}
		$page_id = url_to_postid( $page_url );
		if ( $page_id <= 0 || 'publish' !== get_post_status( $page_id ) ) {
			return '';
		}
		return $page_url;
	}

	/**
	 * Catches visitors landing directly on /wp-login.php (typed URL, bookmark,
	 * third-party redirect) and bounces them to the Login Page when configured.
	 *
	 * Preserves WP's secure key/nonce flows by allow-listing the actions that
	 * must terminate on /wp-login.php:
	 *   - logout       : nonce + redirect cleanup
	 *   - postpass     : password-protected post unlock form
	 *   - rp           : reset-password key validation step
	 *   - resetpass    : new-password entry form
	 *   - confirm_admin_email / confirmaction : admin email confirmation (WP 5.3+)
	 *
	 * "lostpassword" is intentionally NOT preserved — filter_lostpassword_url()
	 * already routes that link to the studio's Password Reset Page.
	 *
	 * POST requests pass through (login form submissions need wp-login.php's
	 * wp_signon() endpoint; the Login widget uses its own REST endpoint for AJAX).
	 *
	 * Hooked at priority 1 so we short-circuit before any WP login output starts.
	 */
	public function maybe_redirect_login_page(): void {
		$page_url = $this->configured_login_page_url();
		if ( '' === $page_url ) {
			return;
		}

		// Forced re-auth (expired session, or the wp-admin → wp-login.php bounce
		// that carries reauth=1) must render native wp-login.php so admins always
		// have a way back in.
		if ( ! empty( $_REQUEST['reauth'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		$preserved_actions = [
			'logout',
			'postpass',
			'rp',
			'resetpass',
			'confirm_admin_email',
			'confirmaction',
		];

		$action = isset( $_REQUEST['action'] )
			? sanitize_key( wp_unslash( $_REQUEST['action'] ) )
			: '';

		if ( in_array( $action, $preserved_actions, true ) ) {
			return;
		}

		if ( 'POST' === sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
			return;
		}

		$redirect_to = isset( $_REQUEST['redirect_to'] )
			? esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) )
			: '';

		$target = '' !== $redirect_to
			? add_query_arg( 'redirect_to', rawurlencode( $redirect_to ), $page_url )
			: $page_url;

		wp_safe_redirect( $target );
		exit;
	}

	/**
	 * Replaces WP's plain-text password-reset email with a branded HTML version
	 * rendered through the EmailNotification template system (rule 54). The
	 * matching Content-Type: text/html header is set separately by
	 * filter_retrieve_password_notification_email().
	 *
	 * @param string  $message    Default plain-text message.
	 * @param string  $key        Reset key.
	 * @param string  $user_login Login name.
	 * @param mixed   $user_data  WP_User on modern WP, may be lookup-needed on older versions.
	 * @return string Branded HTML body or fall-through to default.
	 */
	public function filter_retrieve_password_message( $message, $key, $user_login, $user_data ) {
		if ( ! ( $user_data instanceof WP_User ) ) {
			$user_data = get_user_by( 'login', (string) $user_login );
			if ( ! ( $user_data instanceof WP_User ) ) {
				return $message;
			}
		}

		$email = new PasswordResetEmail( $user_data, (string) $key );

		// WordPress mails this one itself, so the send seam never runs: write
		// the In-account copy here (rule 188) — "a reset was requested", never
		// the link. Always emailed; the copy follows the client's choice.
		try {
			$email->mirror_to_inbox();
		} catch ( \Throwable $e ) {
			unset( $e ); // A bell row must never break a password reset.
		}

		// Wrap in the full core email layout (studio header/footer + a real
		// <html> document) rather than returning the bare body fragment. WP's
		// retrieve_password() dispatches this itself, so it never goes through
		// EmailNotification::send() (which does the wrapping for every other
		// email). The matching Content-Type: text/html header is set on the
		// wp_mail() call by filter_retrieve_password_notification_email() below
		// — that header (not a wp_mail_content_type filter) is what mail/SMTP
		// transports actually read to decide HTML vs. plain text.
		return $email->get_wrapped_content();
	}

	/**
	 * Forces the password-reset email to ship as HTML by setting a
	 * Content-Type: text/html header on the wp_mail() call WordPress makes from
	 * retrieve_password().
	 *
	 * This is the same header-based mechanism EmailNotification::send() uses
	 * (rule 54 / build_headers()) — and the only one mail/SMTP transports
	 * reliably honour. WP core passes empty headers for the reset email, so
	 * without this the wrapped HTML body (filter_retrieve_password_message())
	 * goes out as text/plain and renders as raw markup in the inbox. A
	 * wp_mail_content_type filter is NOT enough: transports that read the
	 * Content-Type from the message headers ignore it.
	 *
	 * @param array{to:string,subject:string,message:string,headers:string|string[]} $email      Email parts.
	 * @param string                                                                  $key        Reset key.
	 * @param string                                                                  $user_login Login name.
	 * @param mixed                                                                   $user_data  WP_User or null.
	 * @return array The email array with a text/html Content-Type header.
	 */
	public function filter_retrieve_password_notification_email( $email, $key = '', $user_login = '', $user_data = null ) {
		if ( ! is_array( $email ) ) {
			return $email;
		}

		$headers = $email['headers'] ?? '';

		// Normalise to an array — core defaults to an empty string.
		if ( is_string( $headers ) ) {
			$headers = '' === trim( $headers ) ? [] : preg_split( '/\r\n|\r|\n/', $headers );
		}
		if ( ! is_array( $headers ) ) {
			$headers = [];
		}

		// Only add a Content-Type if one isn't already present (a sending
		// plugin or studio override wins).
		$has_content_type = false;
		foreach ( $headers as $header ) {
			if ( is_string( $header ) && 0 === stripos( ltrim( $header ), 'content-type:' ) ) {
				$has_content_type = true;
				break;
			}
		}
		if ( ! $has_content_type ) {
			$headers[] = 'Content-Type: text/html; charset=UTF-8';
		}

		$email['headers'] = $headers;
		return $email;
	}

	/**
	 * Branded subject line for the password-reset email.
	 *
	 * @param string $title      Default subject.
	 * @param string $user_login Login name (newer WP versions only).
	 * @param mixed  $user_data  WP_User or null.
	 * @return string Branded subject or fall-through.
	 */
	public function filter_retrieve_password_title( $title, $user_login = '', $user_data = null ) {
		if ( ! ( $user_data instanceof WP_User ) ) {
			$user_data = get_user_by( 'login', (string) $user_login );
			if ( ! ( $user_data instanceof WP_User ) ) {
				return $title;
			}
		}

		$email = new PasswordResetEmail( $user_data, '' );
		return $email->get_subject();
	}
}
