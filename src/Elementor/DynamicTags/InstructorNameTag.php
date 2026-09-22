<?php
/**
 * Elementor dynamic tag — outputs the instructor's display name.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class InstructorNameTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_instructor_name';
	}

	public function get_title(): string {
		return esc_html__( 'Instructor: Name', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return esc_html__( 'Jane Smith', 'gather-grove-booking' );
	}

	protected function render(): void {
		// Show placeholder in editor.
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			echo wp_kses_post( $this->get_placeholder() );
			return;
		}

		$post_id = get_the_ID();

		if ( 'ggrove_instructor' !== get_post_type( $post_id ) ) {
			$queried = get_queried_object();
			if ( $queried instanceof \WP_Post && 'ggrove_instructor' === $queried->post_type ) {
				$post_id = $queried->ID;
			} else {
				return;
			}
		}

		$post = get_post( $post_id );
		if ( ! $post ) {
			return;
		}

		echo esc_html( $post->post_title );
	}
}
