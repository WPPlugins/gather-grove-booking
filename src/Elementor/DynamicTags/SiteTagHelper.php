<?php
/**
 * Shared helper for site-wide page-URL dynamic tags. Resolves the canonical
 * functional pages the Starter Page importer writes to settings, so template
 * + custom-page CTA buttons link to /book, /memberships, /schedule, etc.
 * without hardcoding fragile URLs.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

use GatherGrove\Booking\Admin\Settings\SettingsManager;

defined( 'ABSPATH' ) || exit;

final class SiteTagHelper {

	/**
	 * Resolves a configured page URL. Prefers the stored `*_page_url` string
	 * (what the importer writes); falls back to the permalink of a stored
	 * page-ID setting when present. Returns '' when nothing is configured.
	 */
	public static function resolve_page_url( string $url_setting, string $id_setting = '' ): string {
		$url = (string) SettingsManager::get( $url_setting, '' );
		if ( '' !== trim( $url ) ) {
			return $url;
		}

		if ( '' !== $id_setting ) {
			$page_id = (int) SettingsManager::get( $id_setting, 0 );
			if ( $page_id > 0 ) {
				$permalink = get_permalink( $page_id );
				if ( is_string( $permalink ) ) {
					return $permalink;
				}
			}
		}

		return '';
	}
}
