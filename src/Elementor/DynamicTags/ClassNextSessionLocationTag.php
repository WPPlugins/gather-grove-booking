<?php
/**
 * Elementor dynamic tag — outputs the location name for the next upcoming
 * scheduled session of the current class. Reads from the session row, so
 * per-session location overrides are reflected.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;

final class ClassNextSessionLocationTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_class_next_session_location';
	}

	public function get_title(): string {
		return esc_html__( 'Class: Next Session Location', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return esc_html__( 'Studio A', 'gather-grove-booking' );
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
		$location_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT location_id FROM %i
				 WHERE class_id = %d AND status = 'scheduled'
				   AND start_datetime > UTC_TIMESTAMP()
				 ORDER BY start_datetime ASC LIMIT 1",
				DbTables::sessions(),
				$post_id
			)
		);

		if ( $location_id <= 0 ) {
			return;
		}

		$title = get_the_title( $location_id );
		if ( $title ) {
			echo esc_html( $title );
		}
	}
}
