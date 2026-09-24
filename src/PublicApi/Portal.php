<?php
/**
 * Cross-plugin portal-address facade — where a member's own screens live.
 *
 * @package GatherGrove\Booking\PublicApi
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\PublicApi;

use GatherGrove\Booking\Frontend\AccountSection;
use GatherGrove\Booking\Frontend\SectionPage;

defined( 'ABSPATH' ) || exit;

/**
 * Booking owns the member portal and the instructor dashboard: it renders both
 * widgets, and the studio's chosen pages for them are Booking settings. So when
 * a sibling needs to send somebody TO one of those screens — a notification
 * that should open where the thing it is about lives — Booking is the only
 * plugin that can answer, and siblings may not read its settings directly
 * (ADR 0012 Decision 2, the same posture as {@see Identity} and {@see Notify}).
 *
 * This is that answer, and it is deliberately small: two addresses, no viewer
 * resolution, no capability semantics. Working out WHO should be sent anywhere
 * stays with the caller, who is the one holding the reason.
 *
 * Every method returns `''` rather than a guess when the studio has not
 * configured the page. A caller must treat that as "no address" and degrade —
 * a notification with no link is a notification, while one pointing at a 404 is
 * a bug the recipient reports and nobody can reproduce.
 *
 * Consume behind a class_exists guard, exactly like the sibling facades:
 *
 *     if ( class_exists( '\GatherGrove\Booking\PublicApi\Portal' ) ) {
 *         $url = \GatherGrove\Booking\PublicApi\Portal::instructor_dashboard_url( 'my-students' );
 *     }
 *
 * **Tab anchors.** Both dashboards have read `location.hash` on arrival since
 * Booking 1.66.0, so every tab on either seam — including tabs registered by
 * other plugins through the portal-tabs filter — is linkable by its own id.
 * Pass one as `$tab` and the caller lands on that panel rather than on whatever
 * the dashboard opens with. An unknown id is harmless: the dashboard falls back
 * to its first tab, which is the same place the viewer would have started.
 */
final class Portal {

	private function __construct() {
	}

	/**
	 * The studio's instructor dashboard page, optionally anchored to one tab.
	 *
	 * @param string $tab Tab id to open, e.g. 'my-students'. Empty for the default tab.
	 */
	public static function instructor_dashboard_url( string $tab = '' ): string {
		return self::anchor( self::url( AccountSection::KEY_INSTRUCTOR_URL ), $tab );
	}

	/**
	 * The studio's member account page, optionally anchored to one tab.
	 *
	 * @param string $tab Tab id to open, e.g. 'inbox'. Empty for the default tab.
	 */
	public static function account_url( string $tab = '' ): string {
		return self::anchor( self::url( AccountSection::KEY_ACCOUNT_URL ), $tab );
	}

	/**
	 * Never throws and never fatals when the frontend layer is unavailable —
	 * a sibling asking during an early hook, or on an install where Booking is
	 * present but not booted, gets "no address" like any other absence.
	 */
	private static function url( string $setting_key ): string {
		try {
			if ( ! class_exists( SectionPage::class ) ) {
				return '';
			}

			return SectionPage::url( $setting_key );
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/**
	 * Append a tab anchor, replacing any fragment the stored URL already
	 * carries — a studio who pasted a link with a fragment on it meant the
	 * page, and the caller's tab is the more specific intent.
	 */
	private static function anchor( string $url, string $tab ): string {
		if ( '' === $url ) {
			return '';
		}

		$tab = sanitize_key( $tab );
		if ( '' === $tab ) {
			return $url;
		}

		$hash = strpos( $url, '#' );
		if ( false !== $hash ) {
			$url = substr( $url, 0, $hash );
		}

		return $url . '#' . $tab;
	}
}
