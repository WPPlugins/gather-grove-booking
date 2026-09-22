<?php
/**
 * Elementor dynamic tag — outputs the name of the parent location for the
 * current ggrove_room (gg_room_location_id → ggrove_location title).
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class RoomLocationTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_room_location';
	}

	public function get_title(): string {
		return esc_html__( 'Room: Location', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return esc_html__( 'Downtown Studio', 'gather-grove-booking' );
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

		$location_id = RoomTagHelper::resolve_location_id( $post_id );
		if ( 0 === $location_id ) {
			return;
		}

		echo esc_html( get_the_title( $location_id ) );
	}
}
