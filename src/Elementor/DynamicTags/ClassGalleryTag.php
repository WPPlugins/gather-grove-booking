<?php
/**
 * Elementor dynamic tag — exposes the ggrove_class alt-image gallery
 * (gg_class_gallery_ids meta) as a gallery data source. Pairs with
 * Elementor's native Basic Gallery / Image Carousel / Slideshow
 * widgets so studios can drop a multi-image presentation onto any
 * class page or theme-builder template without custom logic.
 *
 * Registered in GALLERY_CATEGORY. This is the first plugin tag in
 * that category; see Absolute Rule 121 for the return-shape contract.
 *
 * Maximum 12 images per gallery (enforced at write time by
 * ClassMetaBox per rule 118). Order matches the order saved by the
 * studio in the Class Media metabox.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class ClassGalleryTag extends \Elementor\Core\DynamicTags\Data_Tag {

	public function get_name(): string {
		return 'gg_class_gallery';
	}

	public function get_title(): string {
		return esc_html__( 'Class: Gallery', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::GALLERY_CATEGORY ];
	}

	/**
	 * Returns an ordered array of {id, url} pairs. Empty array when the
	 * class has no gallery set.
	 *
	 * @return array<int, array{id: int, url: string}>
	 */
	public function get_value( array $options = [] ): array {
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			return [];
		}

		$post_id = $this->resolve_post_id();
		if ( 0 === $post_id ) {
			return [];
		}

		$raw = get_post_meta( $post_id, 'gg_class_gallery_ids', true );
		if ( ! is_array( $raw ) || empty( $raw ) ) {
			return [];
		}

		$out = [];
		foreach ( $raw as $id ) {
			$id = (int) $id;
			if ( $id <= 0 ) {
				continue;
			}
			$url = wp_get_attachment_image_url( $id, 'full' );
			if ( ! $url ) {
				continue;
			}
			$out[] = [
				'id'  => $id,
				'url' => (string) $url,
			];
		}

		return $out;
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
