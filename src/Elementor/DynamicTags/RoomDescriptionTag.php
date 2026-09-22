<?php
/**
 * Elementor dynamic tag — outputs the description of the current ggrove_room.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class RoomDescriptionTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_room_description';
	}

	public function get_title(): string {
		return esc_html__( 'Room: Description', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return esc_html__( 'A bright, mirrored studio with sprung flooring.', 'gather-grove-booking' );
	}

	protected function render(): void {
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			echo wp_kses_post( $this->get_placeholder() );
			return;
		}

		$post_id = RoomTagHelper::resolve_post_id();
		if ( 0 === $post_id ) {
			return;
		}

		$description = (string) get_post_meta( $post_id, 'gg_room_description', true );
		if ( '' === trim( $description ) ) {
			return;
		}

		echo wp_kses_post( wpautop( $description ) );
	}
}
