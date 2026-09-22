<?php
/**
 * Elementor dynamic tag — outputs the instructor name assigned to the
 * current ggrove_class post.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class ClassInstructorTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_class_instructor';
	}

	public function get_title(): string {
		return esc_html__( 'Class: Instructor', 'gather-grove-booking' );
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

		if ( 'ggrove_class' !== get_post_type( $post_id ) ) {
			$queried = get_queried_object();
			if ( $queried instanceof \WP_Post && 'ggrove_class' === $queried->post_type ) {
				$post_id = $queried->ID;
			} else {
				return;
			}
		}

		$instructor_id = absint( get_post_meta( $post_id, 'gg_class_instructor_id', true ) );
		if ( ! $instructor_id ) {
			return;
		}

		$instructor = get_post( $instructor_id );
		if ( ! $instructor ) {
			return;
		}

		echo esc_html( $instructor->post_title );
	}
}
