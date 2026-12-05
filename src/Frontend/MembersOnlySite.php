<?php
/**
 * Members-only site mode (rule 249).
 *
 * @package GatherGrove\Booking
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Frontend;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;

/**
 * Settings → General → "Who can see the site": everyone (the default), or
 * signed-in people only. A visitor who is not signed in is sent to the
 * Booking login page (or wp-login.php when none is set) and back to the page
 * they asked for once they sign in.
 *
 * From Veronica (Perform Trieste, 2026-11-23): their booking site is for
 * members only, and she had to write her own snippet to close it.
 *
 * 🚨 **It runs LATE on `template_redirect` ({@see self::PRIORITY} = 100).**
 * Every link that answers by itself runs before it and exits: unsubscribe
 * (core / Pulse), signup confirmation, reconfirm, short links, the public
 * invoice, a guest's manage-booking link, booking / enrollment invites, the
 * rental agreement, the calendar feed. A members-only site must never stop
 * somebody unsubscribing or paying an invoice. REST (magic link sign-in,
 * email verification, approval links), admin-ajax, admin-post (household
 * invites), cron and wp-login.php never reach `template_redirect` at all.
 *
 * Always open on top of that: the login, registration and password-reset
 * pages Booking is set to use, the privacy policy page, the pages the studio
 * lists, a waitlist offer link (`wl` + `t`), robots.txt and the favicon. A
 * plugin can open more through `gather_grove_booking_members_only_allows`.
 */
final class MembersOnlySite {

	public const PRIORITY = 100;

	public const EVERYONE = 'everyone';

	public const MEMBERS = 'members';

	public function register_hooks(): void {
		add_action( 'template_redirect', [ $this, 'maybe_redirect' ], self::PRIORITY );
	}

	public static function is_on(): bool {
		return self::MEMBERS === (string) SettingsManager::get( 'general.site_access', self::EVERYONE );
	}

	public function maybe_redirect(): void {
		if ( ! self::is_on() || is_user_logged_in() ) {
			return;
		}

		if ( self::request_is_open() ) {
			return;
		}

		if ( ! headers_sent() ) {
			nocache_headers();
		}
		wp_safe_redirect( self::login_url( self::current_url() ) );
		exit;
	}

	/**
	 * Whether this request stays open to a visitor who is not signed in.
	 */
	public static function request_is_open(): bool {
		if ( ( function_exists( 'is_robots' ) && is_robots() ) || ( function_exists( 'is_favicon' ) && is_favicon() ) ) {
			return true;
		}

		// A waitlist offer link (rule 91) unlocks the held seat for a guest.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence check only; the token is verified by WaitlistService where it is used.
		if ( isset( $_GET['wl'], $_GET['t'] ) ) {
			return true;
		}

		$path = self::normalise_path( self::current_url() );
		foreach ( self::open_paths() as $open ) {
			if ( $open === $path ) {
				return true;
			}
		}

		/**
		 * Filters whether a request stays open on a members-only site.
		 *
		 * @param bool   $open Whether the request is open. Default false.
		 * @param string $path The request path, e.g. "/prices/".
		 */
		return (bool) apply_filters( 'gather_grove_booking_members_only_allows', false, $path );
	}

	/**
	 * Paths a visitor may always open: Booking's own sign-in pages, the
	 * privacy policy, and the studio's list.
	 *
	 * @return array<int, string>
	 */
	public static function open_paths(): array {
		$urls = [
			(string) SettingsManager::get( 'general.login_page_url', '' ),
			(string) SettingsManager::get( 'general.register_page_url', '' ),
			(string) SettingsManager::get( 'general.password_reset_page_url', '' ),
		];

		if ( function_exists( 'get_privacy_policy_url' ) ) {
			$urls[] = (string) get_privacy_policy_url();
		}

		foreach ( self::studio_open_pages() as $line ) {
			$urls[] = $line;
		}

		$paths = [];
		foreach ( $urls as $url ) {
			if ( '' !== trim( $url ) ) {
				$paths[] = self::normalise_path( $url );
			}
		}

		return array_values( array_unique( $paths ) );
	}

	/**
	 * The studio's own list, one URL or path per line.
	 *
	 * @return array<int, string>
	 */
	public static function studio_open_pages(): array {
		$raw = (string) SettingsManager::get( 'general.site_access_open_pages', '' );

		return array_values( array_filter( array_map( 'trim', preg_split( '/\R/', $raw ) ?: [] ) ) );
	}

	/**
	 * "/prices/" for "https://studio.test/prices?x=1", "prices" or "/prices".
	 * The front page is "/".
	 */
	public static function normalise_path( string $url ): string {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$path = '/' . trim( $path, '/' );

		// A site in a sub-folder: compare from the site's own root.
		$home = '/' . trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		if ( '/' !== $home && ( $path === $home || str_starts_with( $path, $home . '/' ) ) ) {
			$path = '/' . ltrim( substr( $path, strlen( $home ) ), '/' );
		}

		return '/' === $path ? '/' : trailingslashit( $path );
	}

	/**
	 * Where a visitor is sent: the Booking login page when one is set and
	 * published, else wp-login.php — with the page they wanted.
	 */
	public static function login_url( string $back_to ): string {
		$page = (string) SettingsManager::get( 'general.login_page_url', '' );
		$id   = '' !== $page ? url_to_postid( $page ) : 0;

		if ( $id > 0 && 'publish' === get_post_status( $id ) ) {
			return add_query_arg( 'redirect_to', rawurlencode( $back_to ), $page );
		}

		return wp_login_url( $back_to );
	}

	/**
	 * The requested URL on the site's own host (never the request's Host
	 * header). REQUEST_URI already carries any sub-folder.
	 */
	private static function current_url(): string {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		$home = wp_parse_url( home_url( '/' ) );
		$base = ( $home['scheme'] ?? 'https' ) . '://' . ( $home['host'] ?? '' ) . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );

		return $base . '/' . ltrim( $uri, '/' );
	}
}
