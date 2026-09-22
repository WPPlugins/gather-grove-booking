<?php
/**
 * Elementor dynamic tag — outputs the configured Book a Class page URL.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class SiteBookUrlTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_site_book_url';
	}

	public function get_title(): string {
		return esc_html__( 'Site: Book URL', 'gather-grove-booking' );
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
		return home_url( '/book' );
	}

	protected function render(): void {
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			echo esc_url( $this->get_placeholder() );
			return;
		}

		$url = SiteTagHelper::resolve_page_url( 'general.booking_page_url', 'booking.booking_page_id' );
		if ( '' === $url ) {
			return;
		}

		echo esc_url( $url );
	}
}
