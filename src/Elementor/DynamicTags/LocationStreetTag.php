<?php
/**
 * Elementor dynamic tag — outputs the street address (line 1 + optional
 * line 2) of the current ggrove_location, for custom layouts that want the
 * street separate from city/state/zip.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class LocationStreetTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_location_street';
	}

	public function get_title(): string {
		return esc_html__( 'Location: Street', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return esc_html__( '123 Main Street, Suite 200', 'gather-grove-booking' );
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

		$parts = array_filter(
			[
				(string) get_post_meta( $post_id, 'gg_location_address_1', true ),
				(string) get_post_meta( $post_id, 'gg_location_address_2', true ),
			],
			static fn( string $part ): bool => '' !== trim( $part )
		);

		if ( empty( $parts ) ) {
			return;
		}

		echo esc_html( implode( ', ', $parts ) );
	}
}
