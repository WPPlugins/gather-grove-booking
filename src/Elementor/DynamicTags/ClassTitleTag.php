<?php
/**
 * Elementor dynamic tag — outputs the current class title.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class ClassTitleTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_class_title';
	}

	public function get_title(): string {
		return esc_html__( 'Class: Title', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return esc_html__( 'Morning Yoga Flow', 'gather-grove-booking' );
	}

	protected function render(): void {
		// Show placeholder in editor.
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			echo wp_kses_post( $this->get_placeholder() );
			return;
		}

		$post_id = get_the_ID();
		if ( ! $post_id ) {
			return;
		}

		// Works on both direct class pages and Theme Builder loop/single templates.
		$post = get_post( $post_id );
		if ( ! $post || 'ggrove_class' !== $post->post_type ) {
			$queried = get_queried_object();
			if ( $queried instanceof \WP_Post && 'ggrove_class' === $queried->post_type ) {
				$post = $queried;
			} else {
				return;
			}
		}

		echo esc_html( $post->post_title );
	}
}
