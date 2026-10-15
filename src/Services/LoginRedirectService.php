<?php
/**
 * Role-aware login redirect routing.
 *
 * Hooks `login_redirect` so that after authentication:
 *   1. An explicit frontend `redirect_to` (e.g. the Log In button on the
 *      Instructor Dashboard widget's guest view) is always honored.
 *   2. Instructors land on the configured Instructor Dashboard page.
 *   3. Members land on the My Account page — `gg_client` users, anyone with
 *      an active Courses enrollment (soft check; Courses is never required),
 *      and anyone a plugin opts in via `gather_grove/booking/login_redirect_to_account`.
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
	 *   2. Front Desk staff (gg_work_front_desk without gg_manage_bookings)
	 *      → general.front_desk_page_url, when set.
	 *   3. Instructors → general.instructor_dashboard_page_url →
	 *      general.my_account_page_url → home.
	 *   4. Members → general.my_account_page_url → home. A member is a
	 *      `gg_client`, OR a user with an active Courses enrollment (a
	 *      course-only student never gets `gg_client`), OR anyone the
	 *      `gather_grove/booking/login_redirect_to_account` filter opts in.
	 *   5. Anyone else → home.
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

		// Front Desk (rule 199): the desk staff's place to work. Checked by
		// capability, and only for people without the wp-admin Booking screens
		// (managers keep their current landing). Ahead of the instructor branch
		// so an instructor who also works the desk starts at the desk.
		if ( user_can( $user, \GatherGrove\Booking\Capabilities::WORK_FRONT_DESK ) && ! user_can( $user, 'gg_manage_bookings' ) ) {
			$url = (string) SettingsManager::get( 'general.front_desk_page_url', '' );
			if ( '' !== $url ) {
				return $url;
			}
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

		if ( self::is_account_member( $user ) ) {
			$url = (string) SettingsManager::get( 'general.my_account_page_url', '' );
			if ( '' !== $url ) {
				return $url;
			}
			return home_url( '/' );
		}

		return home_url( '/' );
	}

	/**
	 * Does this user belong on the member account page after login?
	 *
	 * Default: a `gg_client`, or a user holding an active Courses enrollment.
	 * The filter lets any plugin (Courses, Communities, a site mu-plugin) opt
	 * users in — or out — without Booking knowing about them.
	 */
	public static function is_account_member( WP_User $user ): bool {
		$is_member = in_array( 'gg_client', (array) $user->roles, true )
			|| self::has_active_course_enrollment( (int) $user->ID );

		/**
		 * Filter whether a (non-admin, non-instructor) user is sent to the My
		 * Account page after login and by the Login widget's Dashboard link.
		 *
		 * @param bool    $is_member Default: gg_client role or an active Courses enrollment.
		 * @param int     $user_id   The WP user id.
		 * @param WP_User $user      The user.
		 */
		return (bool) apply_filters( 'gather_grove/booking/login_redirect_to_account', $is_member, (int) $user->ID, $user );
	}

	/**
	 * Soft check for an active enrollment in Gather Grove Courses — a guarded
	 * read of the Courses-owned `gg_courses_enrollments` table (the same probe
	 * RecordingEligibility uses). No table (Courses not installed) → false.
	 * The member id resolves through Courses' own
	 * `gather_grove/courses/resolve_member_id` seam (identity by default).
	 */
	public static function has_active_course_enrollment( int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}

		global $wpdb;
		$enrollments = $wpdb->prefix . 'gg_courses_enrollments';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- cross-plugin table existence probe.
		if ( $enrollments !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $enrollments ) ) ) {
			return false;
		}

		$member_id = (int) apply_filters( 'gather_grove/courses/resolve_member_id', $user_id, $user_id );
		if ( $member_id <= 0 ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Courses-owned table read, once per login.
		$found = $wpdb->get_var(
			$wpdb->prepare( // %i-parity: dynamic (Courses-owned table built from the prefix)
				"SELECT id FROM %i WHERE member_id = %d AND status = 'active' LIMIT 1",
				$enrollments,
				$member_id
			)
		);

		return null !== $found && '' !== (string) $found;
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
