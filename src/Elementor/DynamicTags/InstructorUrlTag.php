<?php
/**
 * Elementor dynamic tag — outputs the current instructor permalink.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class InstructorUrlTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_instructor_url';
	}

	public function get_title(): string {
		return esc_html__( 'Instructor: URL', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::URL_CATEGORY ];
	}

	public function get_placeholder(): string {
		return home_url( '/instructors/sample-instructor/' );
	}

	protected function render(): void {
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			echo esc_url( $this->get_placeholder() );
			return;
		}

		$post_id = get_the_ID();

		if ( get_post_type( $post_id ) !== 'ggrove_instructor' ) {
			$queried = get_queried_object();
			if ( $queried instanceof \WP_Post && 'ggrove_instructor' === $queried->post_type ) {
				$post_id = $queried->ID;
			} else {
				return;
			}
		}

		$url = get_permalink( $post_id );
		if ( $url ) {
			echo esc_url( $url );
		}
	}
}
