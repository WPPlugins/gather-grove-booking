<?php
/**
 * Elementor dynamic tag — outputs the class's assigned Room name (from
 * gg_class_room_id meta). Empty when no room is assigned (the canonical
 * "no room" state per rule 122).
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class ClassRoomNameTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_class_room_name';
	}

	public function get_title(): string {
		return esc_html__( 'Class: Room Name', 'gather-grove-booking' );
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

	protected function register_controls(): void {
		$this->add_control(
			'empty_text',
			[
				'label'       => esc_html__( 'Empty Text', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::TEXT,
				'default'     => '',
				'description' => esc_html__( 'Shown when the class has no Room assigned.', 'gather-grove-booking' ),
			]
		);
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
			echo esc_html( (string) $this->get_settings( 'empty_text' ) );
			return;
		}

		echo esc_html( (string) get_the_title( $room_id ) );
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
