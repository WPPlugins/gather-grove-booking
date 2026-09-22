<?php
/**
 * Elementor dynamic tag — exposes a ggrove_class image (Featured, Flyer, or
 * Auto-fallback) as an image source. Studios pick the source from a
 * SELECT control inside the dynamic-tag picker, so a single tag can
 * drive any Elementor image control to whichever image makes sense
 * for the surrounding design. Registered in IMAGE_CATEGORY.
 *
 * Source resolution is delegated to ClassMedia (rule 119) so the
 * widget side and tag side stay in lock-step.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

use GatherGrove\Booking\Utilities\ClassMedia;

defined( 'ABSPATH' ) || exit;

final class ClassImageTag extends \Elementor\Core\DynamicTags\Data_Tag {

	public function get_name(): string {
		return 'gg_class_image';
	}

	public function get_title(): string {
		return esc_html__( 'Class: Image', 'gather-grove-booking' );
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

	protected function register_controls(): void {
		$this->add_control(
			'source',
			[
				'label'   => esc_html__( 'Image Source', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::SELECT,
				'default' => ClassMedia::SOURCE_FEATURED,
				'options' => ClassMedia::source_options(),
			]
		);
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

		$source   = (string) ( $this->get_settings( 'source' ) ?: ClassMedia::SOURCE_FEATURED );
		$image_id = ClassMedia::resolve_image_id( $post_id, $source );
		if ( $image_id <= 0 ) {
			return [];
		}

		return [
			'id'  => $image_id,
			'url' => wp_get_attachment_image_url( $image_id, 'full' ) ?: '',
		];
	}

	protected function get_post_type(): string {
		return 'ggrove_class';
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
