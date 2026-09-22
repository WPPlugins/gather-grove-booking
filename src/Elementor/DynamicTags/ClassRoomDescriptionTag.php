<?php
/**
 * Elementor dynamic tag — outputs the description of the class's
 * assigned Room (from the room's gg_room_description meta). Empty when
 * no room is assigned or the room has no description.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class ClassRoomDescriptionTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_class_room_description';
	}

	public function get_title(): string {
		return esc_html__( 'Class: Room Description', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return esc_html__( 'A bright, airy studio with hardwood floors.', 'gather-grove-booking' );
	}

	protected function render(): void {
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			echo esc_html( $this->get_placeholder() );
			return;
		}

		$post_id = $this->resolve_post_id();
		if ( 0 === $post_id ) {
			return;
		}

		$room_id = (int) get_post_meta( $post_id, 'gg_class_room_id', true );
		if ( $room_id <= 0 || 'ggrove_room' !== get_post_type( $room_id ) ) {
			return;
		}

		$description = (string) get_post_meta( $room_id, 'gg_room_description', true );
		if ( '' !== $description ) {
			// Room description may be rich HTML — render it like RoomDescriptionTag.
			echo wp_kses_post( wpautop( $description ) );
		}
	}

	private function resolve_post_id(): int {
		$post_id = (int) get_the_ID();
		if ( $post_id && 'ggrove_class' === get_post_type( $post_id ) ) {
			return $post_id;
		}

		$queried = get_queried_object();
		if ( $queried instanceof \WP_Post && 'ggrove_class' === $queried->post_type ) {
			return (int) $queried->ID;
		}

		return 0;
	}
}
