<?php
/**
 * Elementor dynamic tag — exposes the ggrove_room photo (gg_room_photo_id) as an
 * image source. Registered in IMAGE_CATEGORY so any Elementor image control
 * can use it. Rooms store their photo in dedicated meta, not the WP featured
 * image (rule 122).
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class RoomPhotoTag extends \Elementor\Core\DynamicTags\Data_Tag {

	public function get_name(): string {
		return 'gg_room_photo';
	}

	public function get_title(): string {
		return esc_html__( 'Room: Photo', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::IMAGE_CATEGORY ];
	}

	public function get_placeholder(): string {
		return \Elementor\Utils::get_placeholder_image_src();
	}

	/**
	 * @param array<string, mixed> $options
	 * @return array{id: int, url: string}
	 */
	public function get_value( array $options = [] ): array {
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			return [
				'id'  => 0,
				'url' => \Elementor\Utils::get_placeholder_image_src(),
			];
		}

		$post_id = RoomTagHelper::resolve_post_id();
		if ( 0 === $post_id ) {
			return [];
		}

		$image_id = (int) get_post_meta( $post_id, 'gg_room_photo_id', true );
		if ( $image_id <= 0 ) {
			return [];
		}

		return [
			'id'  => $image_id,
			'url' => wp_get_attachment_image_url( $image_id, 'full' ) ?: '',
		];
	}
}
