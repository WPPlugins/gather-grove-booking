<?php
/**
 * Elementor dynamic tag — exposes the ggrove_location featured image as an image
 * source. Registered in IMAGE_CATEGORY so it can be selected from any
 * Elementor image control.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class LocationImageUrlTag extends \Elementor\Core\DynamicTags\Data_Tag {

	public function get_name(): string {
		return 'gg_location_image_url';
	}

	public function get_title(): string {
		return esc_html__( 'Location: Image', 'gather-grove-booking' );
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
	 * Returns the image data array Elementor's image controls expect.
	 *
	 * @param array<string, mixed> $options
	 *
	 * @return array{id: int, url: string}
	 */
	public function get_value( array $options = [] ): array {
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			return [
				'id'  => 0,
				'url' => \Elementor\Utils::get_placeholder_image_src(),
			];
		}

		$post_id = $this->resolve_post_id();
		if ( 0 === $post_id ) {
			return [];
		}

		$image_id = get_post_thumbnail_id( $post_id );
		if ( ! $image_id ) {
			return [];
		}

		return [
			'id'  => $image_id,
			'url' => wp_get_attachment_image_url( $image_id, 'full' ) ?: '',
		];
	}

	protected function get_post_type(): string {
		return 'ggrove_location';
	}

	private function resolve_post_id(): int {
		$post_id = (int) get_the_ID();

		if ( $post_id && $this->get_post_type() === get_post_type( $post_id ) ) {
			return $post_id;
		}

		$queried = get_queried_object();
		if ( $queried instanceof \WP_Post && $this->get_post_type() === $queried->post_type ) {
			return (int) $queried->ID;
		}

		return 0;
	}
}
