<?php
/**
 * Elementor dynamic tag — outputs a formatted, comma-separated address for
 * the current ggrove_location post.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class LocationAddressTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_location_address';
	}

	public function get_title(): string {
		return esc_html__( 'Location: Address', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return esc_html__( '123 Main Street, Portland, OR 97201', 'gather-grove-booking' );
	}

	protected function render(): void {
		// Show placeholder in editor.
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			echo wp_kses_post( $this->get_placeholder() );
			return;
		}

		$post_id = get_the_ID();

		if ( 'ggrove_location' !== get_post_type( $post_id ) ) {
			$queried = get_queried_object();
			if ( $queried instanceof \WP_Post && 'ggrove_location' === $queried->post_type ) {
				$post_id = $queried->ID;
			} else {
				return;
			}
		}

		$parts = array_filter(
			[
				(string) get_post_meta( $post_id, 'gg_location_address_1', true ),
				(string) get_post_meta( $post_id, 'gg_location_address_2', true ),
				(string) get_post_meta( $post_id, 'gg_location_city', true ),
				(string) get_post_meta( $post_id, 'gg_location_state', true ),
				(string) get_post_meta( $post_id, 'gg_location_zip', true ),
			],
			static fn( string $part ): bool => '' !== trim( $part )
		);

		if ( empty( $parts ) ) {
			return;
		}

		echo esc_html( implode( ', ', $parts ) );
	}
}
