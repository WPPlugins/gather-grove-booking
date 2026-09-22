<?php
/**
 * Elementor dynamic tag — outputs the permalink of the parent location for
 * the current ggrove_room, so a room page can link back to its location.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class RoomLocationUrlTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_room_location_url';
	}

	public function get_title(): string {
		return esc_html__( 'Room: Location URL', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [
			\Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY,
			\Elementor\Modules\DynamicTags\Module::URL_CATEGORY,
		];
	}

	public function get_placeholder(): string {
		return home_url( '/locations/downtown-studio' );
	}

	protected function render(): void {
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			echo esc_url( $this->get_placeholder() );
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

		$permalink = get_permalink( $location_id );
		if ( ! is_string( $permalink ) ) {
			return;
		}

		echo esc_url( $permalink );
	}
}
