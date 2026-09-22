<?php
/**
 * Elementor dynamic tag — outputs the default virtual meeting URL of the
 * current ggrove_location (gg_location_virtual_url). Drive a "Join online"
 * button for virtual locations.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class LocationVirtualUrlTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_location_virtual_url';
	}

	public function get_title(): string {
		return esc_html__( 'Location: Virtual URL', 'gather-grove-booking' );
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
		return 'https://example.com/join';
	}

	protected function render(): void {
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			echo esc_url( $this->get_placeholder() );
			return;
		}

		$post_id = LocationTagHelper::resolve_post_id();
		if ( 0 === $post_id ) {
			return;
		}

		$url = (string) get_post_meta( $post_id, 'gg_location_virtual_url', true );
		if ( '' === trim( $url ) ) {
			return;
		}

		echo esc_url( $url );
	}
}
