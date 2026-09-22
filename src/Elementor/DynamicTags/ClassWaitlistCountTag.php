<?php
/**
 * Elementor dynamic tag — outputs the number of people currently on the
 * waitlist (status IN waiting, notified) for the next upcoming scheduled
 * session of the current class.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;

final class ClassWaitlistCountTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_class_waitlist_count';
	}

	public function get_title(): string {
		return esc_html__( 'Class: Waitlist Count (Next Session)', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [
			\Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY,
			\Elementor\Modules\DynamicTags\Module::NUMBER_CATEGORY,
		];
	}

	public function get_placeholder(): string {
		return '3';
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
		$session_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM %i
				 WHERE class_id = %d AND status = 'scheduled'
				   AND start_datetime > UTC_TIMESTAMP()
				 ORDER BY start_datetime ASC LIMIT 1",
				DbTables::sessions(),
				$post_id
			)
		);

		if ( $session_id <= 0 ) {
			echo '0';
			return;
		}

		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				 WHERE session_id = %d AND status IN ( 'waiting', 'notified' )",
				DbTables::waitlist(),
				$session_id
			)
		);

		echo esc_html( (string) $count );
	}
}
