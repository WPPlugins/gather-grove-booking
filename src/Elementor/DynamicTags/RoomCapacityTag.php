<?php
/**
 * Elementor dynamic tag — outputs the capacity of the current ggrove_room.
 * Renders nothing when the room inherits capacity (gg_room_capacity = 0),
 * since there is no fixed number to show (rule 122).
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class RoomCapacityTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_room_capacity';
	}

	public function get_title(): string {
		return esc_html__( 'Room: Capacity', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return '20';
	}

	protected function render(): void {
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			echo esc_html( $this->get_placeholder() );
			return;
		}

		$post_id = RoomTagHelper::resolve_post_id();
		if ( 0 === $post_id ) {
			return;
		}

		$capacity = (int) get_post_meta( $post_id, 'gg_room_capacity', true );
		if ( $capacity <= 0 ) {
			return;
		}

		echo esc_html( (string) $capacity );
	}
}
