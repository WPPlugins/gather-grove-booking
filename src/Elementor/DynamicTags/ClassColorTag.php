<?php
/**
 * Elementor dynamic tag — outputs the calendar color of the current
 * ggrove_class post. Registered in the COLOR_CATEGORY so Elementor color
 * pickers can consume it.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Utilities\ClassColorHelper;

final class ClassColorTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_class_color';
	}

	public function get_title(): string {
		return esc_html__( 'Class: Color', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::COLOR_CATEGORY ];
	}

	public function get_placeholder(): string {
		return '#5c7a5c';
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

		echo esc_html( ClassColorHelper::resolve( (int) $post_id ) );
	}
}
