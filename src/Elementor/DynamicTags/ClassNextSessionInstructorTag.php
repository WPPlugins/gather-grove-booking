<?php
/**
 * Elementor dynamic tag — outputs the active instructor name for the
 * next upcoming scheduled session of the current class. Substitute-aware
 * (per CLAUDE.md rule 51): when is_substitute=1, returns the substitute
 * instructor's name; otherwise returns the class default instructor.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;

final class ClassNextSessionInstructorTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_class_next_session_instructor';
	}

	public function get_title(): string {
		return esc_html__( 'Class: Next Session Instructor', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return esc_html__( 'Maya Thompson', 'gather-grove-booking' );
	}

	protected function render(): void {
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			echo esc_html( $this->get_placeholder() );
			return;
		}

		$post_id = get_the_ID();
		if ( 'ggrove_class' !== get_post_type( $post_id ) ) {
			$queried = get_queried_object();
			if ( $queried instanceof \WP_Post && 'ggrove_class' === $queried->post_type ) {
				$post_id = $queried->ID;
			} else {
				return;
			}
		}

		global $wpdb;
		$session = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT instructor_id, sub_instructor_id, is_substitute
				 FROM %i
				 WHERE class_id = %d AND status = 'scheduled'
				   AND start_datetime > UTC_TIMESTAMP()
				 ORDER BY start_datetime ASC LIMIT 1",
				DbTables::sessions(),
				$post_id
			)
		);

		if ( ! $session ) {
			return;
		}

		$active_id = ( (int) $session->is_substitute === 1 && (int) $session->sub_instructor_id > 0 )
			? (int) $session->sub_instructor_id
			: (int) $session->instructor_id;

		if ( $active_id <= 0 ) {
			return;
		}

		$title = get_the_title( $active_id );
		if ( $title ) {
			echo esc_html( $title );
		}
	}
}
