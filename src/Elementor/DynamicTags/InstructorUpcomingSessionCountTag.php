<?php
/**
 * Elementor dynamic tag — outputs the number of upcoming scheduled
 * sessions for the current instructor within a configurable window.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\DateTimeHelper;

defined( 'ABSPATH' ) || exit;

final class InstructorUpcomingSessionCountTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_instructor_upcoming_session_count';
	}

	public function get_title(): string {
		return esc_html__( 'Instructor: Upcoming Sessions', 'gather-grove-booking' );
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
		return '8';
	}

	protected function register_controls(): void {
		$this->add_control(
			'days_ahead',
			[
				'label'   => esc_html__( 'Days Ahead', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::NUMBER,
				'default' => 30,
				'min'     => 1,
				'max'     => 365,
			]
		);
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

		$days = max( 1, min( 365, (int) $this->get_settings( 'days_ahead' ) ) );

		global $wpdb;
		$now   = DateTimeHelper::now_utc();
		$end   = DateTimeHelper::add_days( $now, $days );
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				 WHERE instructor_id = %d
				   AND status = 'scheduled'
				   AND start_datetime >= %s
				   AND start_datetime <= %s",
				DbTables::sessions(),
				$post_id,
				DateTimeHelper::format_for_db( $now ),
				DateTimeHelper::format_for_db( $end )
			)
		);

		echo esc_html( (string) $count );
	}
}
