<?php
/**
 * Elementor dynamic tag — outputs the count of future scheduled sessions
 * remaining for an enrollment-mode class. Useful for "2 weeks left to
 * join" style copy. Returns empty for drop-in classes.
 *
 * "Remaining" = sessions where status='scheduled' AND start_datetime is
 * in the future. Past + cancelled + archived sessions are excluded.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;

final class ClassCourseSessionsRemainingTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_class_course_sessions_remaining';
	}

	public function get_title(): string {
		return esc_html__( 'Class: Course Sessions Remaining', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return '5';
	}

	protected function register_controls(): void {
		$this->add_control(
			'empty_text',
			[
				'label'       => esc_html__( 'Empty Text', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::TEXT,
				'default'     => '',
				'description' => esc_html__( 'Shown for drop-in classes or when no future sessions remain.', 'gather-grove-booking' ),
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

		global $wpdb;
		$remaining = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				 WHERE class_id = %d
				   AND status = 'scheduled'
				   AND start_datetime > UTC_TIMESTAMP()",
				DbTables::sessions(),
				$post_id
			)
		);

		if ( $remaining <= 0 ) {
			echo esc_html( (string) $this->get_settings( 'empty_text' ) );
			return;
		}

		echo esc_html( (string) $remaining );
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
