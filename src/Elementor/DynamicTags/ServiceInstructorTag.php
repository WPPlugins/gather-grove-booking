<?php
/**
 * Elementor dynamic tag — outputs the name of the ggrove_instructor assigned
 * to the current ggrove_service post.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class ServiceInstructorTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_service_instructor';
	}

	public function get_title(): string {
		return esc_html__( 'Service: Provider', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return esc_html__( 'Jamie Rivers', 'gather-grove-booking' );
	}

	protected function render(): void {
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			echo esc_html( $this->get_placeholder() );
			return;
		}

		$post_id = ServiceTagHelper::resolve_post_id();
		if ( 0 === $post_id ) {
			return;
		}

		$instructor_id = (int) get_post_meta( $post_id, 'gg_service_instructor_id', true );
		if ( $instructor_id <= 0 ) {
			return;
		}

		echo esc_html( (string) get_the_title( $instructor_id ) );
	}
}
