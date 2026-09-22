<?php
/**
 * Elementor dynamic tag — outputs the ZIP/postal code of the current ggrove_location.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class LocationZipTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_location_zip';
	}

	public function get_title(): string {
		return esc_html__( 'Location: ZIP / Postal Code', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return '97201';
	}

	protected function render(): void {
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			echo esc_html( $this->get_placeholder() );
			return;
		}

		$post_id = LocationTagHelper::resolve_post_id();
		if ( 0 === $post_id ) {
			return;
		}

		$value = (string) get_post_meta( $post_id, 'gg_location_zip', true );
		if ( '' === trim( $value ) ) {
			return;
		}

		echo esc_html( $value );
	}
}
