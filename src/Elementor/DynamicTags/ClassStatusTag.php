<?php
/**
 * Elementor dynamic tag — outputs the current class's status as a
 * human-readable label (Active / Paused / Archived). Raw slug is
 * exposed via the 'output_format' control for studios that need
 * a machine-readable value (e.g. CSS class names, attribute values).
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class ClassStatusTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_class_status';
	}

	public function get_title(): string {
		return esc_html__( 'Class: Status', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return esc_html__( 'Active', 'gather-grove-booking' );
	}

	protected function register_controls(): void {
		$this->add_control(
			'output_format',
			[
				'label'   => esc_html__( 'Output Format', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::SELECT,
				'default' => 'label',
				'options' => [
					'label' => esc_html__( 'Human Label (Active / Paused / Archived)', 'gather-grove-booking' ),
					'slug'  => esc_html__( 'Raw Slug (active / paused / archived)', 'gather-grove-booking' ),
				],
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

		$status = (string) get_post_meta( $post_id, 'gg_class_status', true ) ?: 'active';
		if ( ! in_array( $status, [ 'active', 'paused', 'archived' ], true ) ) {
			$status = 'active';
		}

		if ( 'slug' === (string) $this->get_settings( 'output_format' ) ) {
			echo esc_html( $status );
			return;
		}

		$labels = [
			'active'   => __( 'Active', 'gather-grove-booking' ),
			'paused'   => __( 'Paused', 'gather-grove-booking' ),
			'archived' => __( 'Archived', 'gather-grove-booking' ),
		];
		echo esc_html( (string) $labels[ $status ] );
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
