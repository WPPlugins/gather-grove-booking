<?php
/**
 * Elementor dynamic tag — outputs the description of the current ggrove_location post.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class LocationDescriptionTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_location_description';
	}

	public function get_title(): string {
		return esc_html__( 'Location: Description', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return esc_html__( 'A welcoming studio space in the heart of downtown, equipped with everything you need for a great practice.', 'gather-grove-booking' );
	}

	protected function render(): void {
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

		$description = get_post_meta( $post_id, 'gg_location_description', true );

		if ( empty( $description ) ) {
			return;
		}

		echo wp_kses_post( wpautop( $description ) );
	}
}
