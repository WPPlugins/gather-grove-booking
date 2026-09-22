<?php
/**
 * Elementor dynamic tag — outputs the class name of the instructor's
 * next scheduled session.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\DateTimeHelper;

defined( 'ABSPATH' ) || exit;

final class InstructorNextSessionClassTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_instructor_next_session_class';
	}

	public function get_title(): string {
		return esc_html__( 'Instructor: Next Class Name', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return esc_html__( 'Morning Vinyasa', 'gather-grove-booking' );
	}

	protected function render(): void {
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			echo esc_html( $this->get_placeholder() );
			return;
		}

		$post_id = get_the_ID();

		if ( 'ggrove_instructor' !== get_post_type( $post_id ) ) {
			$queried = get_queried_object();
			if ( $queried instanceof \WP_Post && 'ggrove_instructor' === $queried->post_type ) {
				$post_id = $queried->ID;
			} else {
				return;
			}
		}

		global $wpdb;
		$now = DateTimeHelper::now_utc();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT p.post_title AS class_name
				 FROM %i s
				 INNER JOIN {$wpdb->posts} p ON p.ID = s.class_id AND p.post_status = 'publish'
				 WHERE s.instructor_id = %d
				   AND s.status = 'scheduled'
				   AND s.start_datetime > %s
				 ORDER BY s.start_datetime ASC
				 LIMIT 1",
				DbTables::sessions(),
				$post_id,
				DateTimeHelper::format_for_db( $now )
			)
		);

		if ( ! $row || '' === $row->class_name ) {
			return;
		}

		echo esc_html( $row->class_name );
	}
}
