<?php
/**
 * Elementor dynamic tag — outputs the configured studio name from
 * Branding Settings (branding.studio_name). Falls back to the WP site
 * name when unset so theme-builder headers never render blank.
 *
 * Site-wide tag — no post context required.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

use GatherGrove\Booking\Admin\Settings\SettingsManager;

defined( 'ABSPATH' ) || exit;

final class SiteStudioNameTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_site_studio_name';
	}

	public function get_title(): string {
		return esc_html__( 'Site: Studio Name', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return esc_html__( 'Sunrise Yoga Studio', 'gather-grove-booking' );
	}

	protected function render(): void {
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			echo esc_html( $this->get_placeholder() );
			return;
		}

		$name = (string) SettingsManager::get( 'branding.studio_name', '' );
		if ( '' === $name ) {
			$name = (string) get_bloginfo( 'name' );
		}

		echo esc_html( $name );
	}
}
