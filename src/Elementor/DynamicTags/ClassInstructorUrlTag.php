<?php
/**
 * Elementor dynamic tag — outputs the profile permalink of the instructor
 * assigned to the current ggrove_class post. Lets an instructor mini-card on a
 * class surface link through to the instructor's single-profile page. The
 * class only stores the instructor's ID; this tag resolves across to the
 * linked ggrove_instructor post for its permalink.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class ClassInstructorUrlTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_class_instructor_url';
	}

	public function get_title(): string {
		return esc_html__( 'Class: Instructor URL', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::URL_CATEGORY ];
	}

	public function get_placeholder(): string {
		return esc_url( home_url( '/instructors/jane-smith/' ) );
	}

	protected function render(): void {
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			echo esc_url( $this->get_placeholder() );
			return;
		}

		$post_id = (int) get_the_ID();

		if ( 'ggrove_class' !== get_post_type( $post_id ) ) {
			$queried = get_queried_object();
			if ( $queried instanceof \WP_Post && 'ggrove_class' === $queried->post_type ) {
				$post_id = (int) $queried->ID;
			} else {
				return;
			}
		}

		$instructor_id = absint( get_post_meta( $post_id, 'gg_class_instructor_id', true ) );
		if ( ! $instructor_id ) {
			return;
		}

		$url = get_permalink( $instructor_id );
		if ( $url ) {
			echo esc_url( $url );
		}
	}
}
