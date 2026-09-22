<?php
/**
 * Elementor dynamic tag — outputs the class's mode (Drop-in vs
 * Enrollment) as a human label or raw slug. Pair with Elementor's
 * conditional visibility to swap CTAs between "Book a Session" and
 * "Enroll in Course" without code.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class ClassModeTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_class_mode';
	}

	public function get_title(): string {
		return esc_html__( 'Class: Mode', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return esc_html__( 'Drop-in', 'gather-grove-booking' );
	}

	protected function register_controls(): void {
		$this->add_control(
			'output_format',
			[
				'label'   => esc_html__( 'Output Format', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::SELECT,
				'default' => 'label',
				'options' => [
					'label' => esc_html__( 'Human Label (Drop-in / Enrollment)', 'gather-grove-booking' ),
					'slug'  => esc_html__( 'Raw Slug (dropin / enrollment)', 'gather-grove-booking' ),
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

		$mode = (string) get_post_meta( $post_id, 'gg_class_mode', true );
		$mode = 'enrollment' === $mode ? 'enrollment' : 'dropin';

		if ( 'slug' === (string) $this->get_settings( 'output_format' ) ) {
			echo esc_html( $mode );
			return;
		}

		$labels = [
			'dropin'     => __( 'Drop-in', 'gather-grove-booking' ),
			'enrollment' => __( 'Enrollment', 'gather-grove-booking' ),
		];
		echo esc_html( (string) $labels[ $mode ] );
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
