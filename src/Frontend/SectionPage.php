<?php
/**
 * Shared resolution for shell sections that point at a studio page.
 *
 * @package GatherGrove\Booking\Frontend
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Frontend;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;

/**
 * The two questions every page-backed shell section asks: *where does this go*
 * and *am I there right now*.
 *
 * Booking answers them for Schedule and for Account, and Courses answers them
 * the same way for Classroom — so the shape is a suite pattern rather than a
 * Booking detail. It lives here rather than in a base class because the
 * sections share no state and no lifecycle, only these two answers; an
 * inheritance chain for two static helpers buys nothing and costs a
 * constructor argument nobody wanted.
 *
 * 🔑 **A studio page, not a minted route.** Every URL here comes from a
 * setting the starter importer already wrote — the page holding the widget,
 * which the studio owns. That is the D3 amendment in
 * `member-portal-and-community.md`: *a section is a LINK, not an embed*, and a
 * plugin that answers "where is your schedule?" with its own URL has stopped
 * agreeing with that.
 */
final class SectionPage {

	/**
	 * Static helper — never instantiated.
	 */
	private function __construct() {
	}

	/**
	 * The configured page for a setting key, or '' when the studio has not
	 * named one.
	 *
	 * '' is the signal to render **no section at all**. A tab is a promise,
	 * and one that lands on a 404 — or on an empty page nobody has built yet —
	 * is worse than no tab.
	 */
	public static function url( string $setting_key ): string {
		if ( ! class_exists( SettingsManager::class ) ) {
			return '';
		}

		return trim( (string) SettingsManager::get( $setting_key, '' ) );
	}

	/**
	 * Whether the viewer is looking at that page right now.
	 *
	 * ⚠ **Compared on path alone, deliberately.** The stored setting and the
	 * live request legitimately differ on scheme, host casing and trailing
	 * slash — a studio pasting an `http://` URL onto an `https://` site is the
	 * common one — and the failure mode of a stricter comparison is a
	 * highlight that silently never lights, which is the kind of thing nobody
	 * reports and everybody feels.
	 */
	public static function is_current( string $url ): bool {
		$here = isset( $_SERVER['REQUEST_URI'] )
			? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) )
			: '';
		if ( '' === $here || '' === $url ) {
			return false;
		}

		$target = (string) wp_parse_url( $url, PHP_URL_PATH );
		$actual = (string) wp_parse_url( $here, PHP_URL_PATH );

		return '' !== $target && untrailingslashit( $target ) === untrailingslashit( $actual );
	}

	/**
	 * Whether a section id is already present, so a second resolution pass
	 * does not double it.
	 *
	 * @param list<array<string, mixed>> $sections
	 */
	public static function already_registered( array $sections, string $id ): bool {
		foreach ( $sections as $existing ) {
			if ( is_array( $existing ) && ( $existing['id'] ?? '' ) === $id ) {
				return true;
			}
		}

		return false;
	}
}
