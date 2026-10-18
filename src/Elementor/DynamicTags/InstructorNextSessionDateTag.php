<?php
/**
 * Elementor dynamic tag — outputs the date/time of the instructor's
 * next scheduled session, formatted with a configurable PHP date string.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\DateTimeHelper;

defined( 'ABSPATH' ) || exit;

final class InstructorNextSessionDateTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_instructor_next_session_date';
	}

	public function get_title(): string {
		return esc_html__( 'Instructor: Next Session Date', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [
			\Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY,
			\Elementor\Modules\DynamicTags\Module::DATETIME_CATEGORY,
		];
	}

	public function get_placeholder(): string {
		return esc_html__( 'Tuesday, May 6 at 9:00 AM', 'gather-grove-booking' );
	}

	protected function register_controls(): void {
		$this->add_control(
			'date_format',
			[
				'label'       => esc_html__( 'Date Format', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::TEXT,
				'default'     => 'l, F j \a\t g:i A',
				'description' => esc_html__( 'PHP date format string. Default: Tuesday, May 6 at 9:00 AM', 'gather-grove-booking' ),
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

		global $wpdb;
		$now = DateTimeHelper::now_utc();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT start_datetime FROM %i
				 WHERE instructor_id = %d
				   AND status = 'scheduled'
				   AND start_datetime > %s
				 ORDER BY start_datetime ASC
				 LIMIT 1",
				DbTables::sessions(),
				$post_id,
				DateTimeHelper::format_for_db( $now )
			)
		);

		if ( ! $row ) {
			return;
		}

		$timezone = DateTimeHelper::get_site_timezone();
		try {
			$dt = DateTimeHelper::to_local(
				DateTimeHelper::from_db( $row->start_datetime ),
				$timezone
			);
		} catch ( \Throwable $e ) {
			return;
		}

		$format = sanitize_text_field( $this->get_settings( 'date_format' ) ) ?: 'l, F j \a\t g:i A';

		echo esc_html( DateTimeHelper::wp_format( $dt, $format ) );
	}
}
