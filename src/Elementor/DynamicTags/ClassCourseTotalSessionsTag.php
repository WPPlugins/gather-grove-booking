<?php
/**
 * Elementor dynamic tag — outputs the total session count for an
 * enrollment-mode class (gg_class_total_sessions). Returns empty for
 * drop-in classes.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class ClassCourseTotalSessionsTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_class_course_total_sessions';
	}

	public function get_title(): string {
		return esc_html__( 'Class: Course Total Sessions', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return '8';
	}

	protected function register_controls(): void {
		$this->add_control(
			'empty_text',
			[
				'label'       => esc_html__( 'Empty Text', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::TEXT,
				'default'     => '',
				'description' => esc_html__( 'Shown for drop-in classes or when total sessions is 0.', 'gather-grove-booking' ),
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

		if ( 'enrollment' !== (string) get_post_meta( $post_id, 'gg_class_mode', true ) ) {
			echo esc_html( (string) $this->get_settings( 'empty_text' ) );
			return;
		}

		$total = (int) get_post_meta( $post_id, 'gg_class_total_sessions', true );
		if ( $total <= 0 ) {
			echo esc_html( (string) $this->get_settings( 'empty_text' ) );
			return;
		}

		echo esc_html( (string) $total );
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
