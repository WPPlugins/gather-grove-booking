<?php
/**
 * Role-aware login redirect routing.
 *
 * Hooks `login_redirect` so that after authentication:
 *   1. An explicit frontend `redirect_to` (e.g. the Log In button on the
 *      Instructor Dashboard widget's guest view) is always honored.
 *   2. Instructors land on the configured Instructor Dashboard page.
 *   3. Clients land on the My Account page.
 *   4. Admins and any other roles keep WordPress's default (wp-admin).
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use WP_Error;
use WP_User;

final class LoginRedirectService {

	/**
	 * Filter callback for `login_redirect`.
	 *
	 * @param string          $redirect_to           URL to redirect to.
	 * @param string          $requested_redirect_to Redirect destination URL requested by the login form.
	 * @param WP_User|WP_Error $user                 WP_User on success, WP_Error on failure.
	 */
	public static function filter_login_redirect( $redirect_to, $requested_redirect_to, $user ): string {
		// Failed login — don't interfere.
		if ( ! ( $user instanceof WP_User ) ) {
			return (string) $redirect_to;
		}

		// Explicit frontend redirect_to always wins. We only honor URLs on
		// this site's frontend — not wp-admin paths — so that a stray
		// `?redirect_to=/wp-admin/` on a frontend login form doesn't
		// override role-based routing.
		$requested = (string) $requested_redirect_to;
		if ( '' !== $requested && self::is_frontend_url( $requested ) ) {
			return $requested;
		}

		// Admins: keep default (wp-admin). Checked first so a studio owner
		// who is ALSO linked as an instructor doesn't get bounced away from
		// wp-admin when they log in. The helper below would also return
		// admin_url() for them — but using $redirect_to here preserves any
		// upstream filter's customisation of the WP default.
		if ( user_can( $user, 'manage_options' ) ) {
			return (string) $redirect_to;
		}

		return self::resolve_for_user( (int) $user->ID );
	}

	/**
	 * Returns the right frontend URL for a given user, by role.
	 *
	 * Used by:
	 *   - filter_login_redirect() above (after the redirect_to + admin
	 *     checks have run).
	 *   - The Login Widget's logged-in "Dashboard" CTA, which needs the
	 *     same destination the user would have landed on at login time.
	 *   - The AuthController REST login endpoint, which returns the URL
	 *     to the frontend JS so it can navigate after a successful AJAX
	 *     login.
	 *
	 * Precedence (matches login_redirect filter):
	 *   1. Admins (manage_options) → wp-admin URL.
	 *   2. Instructors → general.instructor_dashboard_page_url →
	 *      general.my_account_page_url → home.
	 *   3. Clients → general.my_account_page_url → home.
	 *   4. Anyone else → home.
	 *
	 * Returns home_url('/') for an invalid / non-existent user ID so
	 * callers never get an empty string back.
	 */
	public static function resolve_for_user( int $user_id ): string {
		$user = get_userdata( $user_id );
		if ( ! ( $user instanceof WP_User ) ) {
			return home_url( '/' );
		}

		// Admins → wp-admin. Differs from filter_login_redirect's behavior
		// only in that we don't have a $redirect_to to defer to here — so
		// we return admin_url() directly. The "logged-in panel Dashboard"
		// CTA on a frontend Login Widget is a reasonable place to send
		// admins back to wp-admin since they got there via login_redirect
		// in the first place.
		if ( user_can( $user, 'manage_options' ) ) {
			return admin_url();
		}

		if ( in_array( 'gg_instructor', (array) $user->roles, true ) ) {
			$url = (string) SettingsManager::get( 'general.instructor_dashboard_page_url', '' );
			if ( '' !== $url ) {
				return $url;
			}
			$url = (string) SettingsManager::get( 'general.my_account_page_url', '' );
			if ( '' !== $url ) {
				return $url;
			}
			return home_url( '/' );
		}

		if ( in_array( 'gg_client', (array) $user->roles, true ) ) {
			$url = (string) SettingsManager::get( 'general.my_account_page_url', '' );
			if ( '' !== $url ) {
				return $url;
			}
			return home_url( '/' );
		}

		return home_url( '/' );
	}

	/**
	 * Where a frontend (REST) login or sign-up lands: the page the visitor was
	 * sent to sign in FOR, when there is one — otherwise the role page.
	 *
	 * 🚨 **The REST login used to call resolve_for_user() alone**, so rule 1 at
	 * the top of this class held only on wp-login.php. A site whose login page
	 * is the Login widget (wp-login.php redirects to /sign-in/) dropped every
	 * `redirect_to`: a Communities invitee with an existing account was seated
	 * in the room, sent to `/sign-in/?redirect_to=<room>`, signed in, and landed
	 * on My Account with no way to find the room.
	 *
	 * 🔑 Same guard as filter_login_redirect() — this site's frontend only,
	 * never wp-admin, wp-login.php or another host — plus
	 * `wp_validate_redirect()`, because this value reaches
	 * `window.location.href`: a path-only check alone would pass
	 * `javascript:…`, which has no host. An open redirect straight after a
	 * login is a phishing primitive.
	 */
	public static function resolve_for_request( int $user_id, string $requested ): string {
		$requested = trim( $requested );

		if ( '' !== $requested ) {
			$safe = wp_validate_redirect( wp_sanitize_redirect( $requested ), '' );

			if ( '' !== $safe && self::is_frontend_url( $safe ) ) {
				return $safe;
			}
		}

		return self::resolve_for_user( $user_id );
	}

	/**
	 * True when $url is on this site's frontend (same host, not under wp-admin).
	 */
	private static function is_frontend_url( string $url ): bool {
		$parsed = wp_parse_url( $url );
		if ( ! is_array( $parsed ) || empty( $parsed['path'] ) ) {
			// Path-only relative URLs (e.g. "/my-account/") — wp_parse_url
			// returns path without host. Treat as frontend as long as it
			// doesn't hit wp-admin.
			return '' !== $url && false === stripos( $url, '/wp-admin' ) && false === stripos( $url, '/wp-login.php' );
		}

		// If host is present, require it to match the site host.
		if ( ! empty( $parsed['host'] ) ) {
			$site_host = wp_parse_url( home_url(), PHP_URL_HOST );
			if ( strtolower( (string) $parsed['host'] ) !== strtolower( (string) $site_host ) ) {
				return false;
			}
		}

		$path = (string) $parsed['path'];
		if ( false !== stripos( $path, '/wp-admin' ) ) {
			return false;
		}
		if ( false !== stripos( $path, '/wp-login.php' ) ) {
			return false;
		}

		return true;
	}
}
