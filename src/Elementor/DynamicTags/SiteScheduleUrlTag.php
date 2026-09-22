<?php
/**
 * Elementor dynamic tag — outputs the configured Schedule page URL. Drive a
 * button link or any URL control so CTAs point at the studio's schedule
 * without hardcoding the path.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class SiteScheduleUrlTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_site_schedule_url';
	}

	public function get_title(): string {
		return esc_html__( 'Site: Schedule URL', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [
			\Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY,
			\Elementor\Modules\DynamicTags\Module::URL_CATEGORY,
		];
	}

	public function get_placeholder(): string {
		return home_url( '/schedule' );
	}

	protected function render(): void {
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			echo esc_url( $this->get_placeholder() );
			return;
		}

		$url = SiteTagHelper::resolve_page_url( 'general.schedule_page_url', 'general.schedule_page_id' );
		if ( '' === $url ) {
			return;
		}

		echo esc_url( $url );
	}
}
