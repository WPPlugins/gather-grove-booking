<?php
/**
 * Elementor dynamic tag — exposes the configured studio logo
 * (branding.studio_logo_id) as an Elementor image source. Use anywhere
 * an image control accepts dynamic tags — theme-builder headers,
 * hero sections, email shells (already does this internally via
 * EmailSettings).
 *
 * Site-wide tag — no post context required.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

use GatherGrove\Booking\Admin\Settings\SettingsManager;

defined( 'ABSPATH' ) || exit;

final class SiteStudioLogoTag extends \Elementor\Core\DynamicTags\Data_Tag {

	public function get_name(): string {
		return 'gg_site_studio_logo';
	}

	public function get_title(): string {
		return esc_html__( 'Site: Studio Logo', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::IMAGE_CATEGORY ];
	}

	public function get_placeholder(): string {
		return \Elementor\Utils::get_placeholder_image_src();
	}

	/**
	 * @return array{id: int, url: string}
	 */
	public function get_value( array $options = [] ): array {
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			return [
				'id'  => 0,
				'url' => \Elementor\Utils::get_placeholder_image_src(),
			];
		}

		$logo_id = absint( SettingsManager::get( 'branding.studio_logo_id', 0 ) );
		if ( $logo_id <= 0 ) {
			return [];
		}

		return [
			'id'  => $logo_id,
			'url' => wp_get_attachment_image_url( $logo_id, 'full' ) ?: '',
		];
	}
}
