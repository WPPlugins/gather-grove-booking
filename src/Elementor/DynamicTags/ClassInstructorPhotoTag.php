<?php
/**
 * Elementor dynamic tag — outputs the photo of the instructor assigned to
 * the current ggrove_class post. The class only stores the instructor's ID
 * (gg_class_instructor_id); this tag resolves across to the linked
 * ggrove_instructor post and returns its photo so an instructor mini-card can
 * be composed on a class surface (where the queried post is the class, not
 * the instructor — so the instructor-context gg_instructor_photo_url tag
 * would resolve empty).
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class ClassInstructorPhotoTag extends \Elementor\Core\DynamicTags\Data_Tag {

	public function get_name(): string {
		return 'gg_class_instructor_photo';
	}

	public function get_title(): string {
		return esc_html__( 'Class: Instructor Photo', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::IMAGE_CATEGORY ];
	}

	/**
	 * @param array<string,mixed> $options
	 * @return array{id:int,url:string}|array{}
	 */
	public function get_value( array $options = [] ): array {
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			return [
				'id'  => 0,
				'url' => \Elementor\Utils::get_placeholder_image_src(),
			];
		}

		$instructor_id = $this->resolve_instructor_id();
		if ( 0 === $instructor_id ) {
			return [];
		}

		$image_id = absint( get_post_meta( $instructor_id, 'gg_instructor_photo_id', true ) );
		if ( ! $image_id ) {
			return [];
		}

		return [
			'id'  => $image_id,
			'url' => wp_get_attachment_image_url( $image_id, 'full' ) ?: '',
		];
	}

	/**
	 * Resolves the ggrove_instructor post ID linked to the current class, or 0.
	 */
	private function resolve_instructor_id(): int {
		$post_id = (int) get_the_ID();

		if ( 'ggrove_class' !== get_post_type( $post_id ) ) {
			$queried = get_queried_object();
			if ( $queried instanceof \WP_Post && 'ggrove_class' === $queried->post_type ) {
				$post_id = (int) $queried->ID;
			} else {
				return 0;
			}
		}

		$instructor_id = absint( get_post_meta( $post_id, 'gg_class_instructor_id', true ) );
		if ( ! $instructor_id || ! get_post( $instructor_id ) ) {
			return 0;
		}

		return $instructor_id;
	}
}
