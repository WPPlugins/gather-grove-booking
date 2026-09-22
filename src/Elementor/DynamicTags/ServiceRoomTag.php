<?php
/**
 * Elementor dynamic tag — outputs the name of the ggrove_room assigned to
 * the current ggrove_service post. Empty when no room is assigned (rule 122).
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class ServiceRoomTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_service_room';
	}

	public function get_title(): string {
		return esc_html__( 'Service: Room', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return esc_html__( 'Studio A', 'gather-grove-booking' );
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

		$room_id = (int) get_post_meta( $post_id, 'gg_service_room_id', true );
		if ( $room_id <= 0 ) {
			return;
		}

		echo esc_html( (string) get_the_title( $room_id ) );
	}
}
