<?php
/**
 * Elementor dynamic tag — outputs the first assigned ggrove_class_level term
 * name for the current class (e.g. Beginner, Intermediate, All Levels).
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class ClassLevelNameTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_class_level_name';
	}

	public function get_title(): string {
		return esc_html__( 'Class: Level Name', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return esc_html__( 'All Levels', 'gather-grove-booking' );
	}

	protected function register_controls(): void {
		$this->add_control(
			'empty_text',
			[
				'label'       => esc_html__( 'Empty Text', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::TEXT,
				'default'     => '',
				'description' => esc_html__( 'Shown when the class has no Level assigned.', 'gather-grove-booking' ),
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

		$terms = wp_get_post_terms( $post_id, 'ggrove_class_level' );
		if ( ! empty( $terms ) && ! is_wp_error( $terms ) ) {
			echo esc_html( (string) $terms[0]->name );
			return;
		}

		echo esc_html( (string) $this->get_settings( 'empty_text' ) );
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
