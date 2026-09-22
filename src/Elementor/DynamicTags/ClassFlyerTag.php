<?php
/**
 * Elementor dynamic tag — exposes the ggrove_class flyer image directly,
 * with no source control. Convenience tag for layouts that always want
 * the flyer regardless of widget-level source preference. Returns
 * nothing when the class has no flyer set. Registered in IMAGE_CATEGORY.
 *
 * For switchable Featured/Flyer/Auto behaviour, use `gg_class_image`
 * (ClassImageTag) instead.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

use GatherGrove\Booking\Utilities\ClassMedia;

defined( 'ABSPATH' ) || exit;

final class ClassFlyerTag extends \Elementor\Core\DynamicTags\Data_Tag {

	public function get_name(): string {
		return 'gg_class_flyer';
	}

	public function get_title(): string {
		return esc_html__( 'Class: Flyer', 'gather-grove-booking' );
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

		$image_id = ClassMedia::resolve_image_id( $post_id, ClassMedia::SOURCE_FLYER );
		if ( $image_id <= 0 ) {
			return [];
		}

		return [
			'id'  => $image_id,
			'url' => wp_get_attachment_image_url( $image_id, 'full' ) ?: '',
		];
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
