<?php
/**
 * Elementor dynamic tag — outputs the next upcoming session datetime for
 * the current ggrove_class post, formatted in the site's timezone.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;

final class ClassNextSessionTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_class_next_session';
	}

	public function get_title(): string {
		return esc_html__( 'Class: Next Session (Date & Time)', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	protected function register_controls(): void {
		$this->add_control(
			'date_format',
			[
				'label'       => esc_html__( 'Date Format', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::TEXT,
				'default'     => 'l, F j \a\t g:i A',
				'description' => esc_html__( 'PHP date format string. Default: Tuesday, April 15 at 9:00 AM', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'empty_text',
			[
				'label'   => esc_html__( 'No Sessions Text', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::TEXT,
				'default' => esc_html__( 'No upcoming sessions', 'gather-grove-booking' ),
			]
		);
	}

	public function get_placeholder(): string {
		return esc_html__( 'Tuesday, April 15 at 9:00 AM', 'gather-grove-booking' );
	}

	protected function render(): void {
		// Show placeholder in editor.
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			echo wp_kses_post( $this->get_placeholder() );
			return;
		}

		global $wpdb;

		$post_id = get_the_ID();
		if ( ! $post_id ) {
			return;
		}

		$session = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT start_datetime
				 FROM %i
				 WHERE class_id = %d
				 AND status = %s
				 AND start_datetime > UTC_TIMESTAMP()
				 ORDER BY start_datetime ASC
				 LIMIT 1",
				DbTables::sessions(),
				$post_id,
				'scheduled'
			)
		);

		if ( ! $session ) {
			echo esc_html( (string) $this->get_settings( 'empty_text' ) );
			return;
		}

		$format   = $this->get_settings( 'date_format' ) ?: 'l, F j \a\t g:i A';
		$timezone = get_option( 'timezone_string' ) ?: 'UTC';

		try {
			$dt = new \DateTimeImmutable( $session->start_datetime, new \DateTimeZone( 'UTC' ) );
			$dt = $dt->setTimezone( new \DateTimeZone( $timezone ) );
			echo esc_html( \GatherGrove\Booking\Utilities\DateTimeHelper::wp_format( $dt, $format ) );
		} catch ( \Exception $e ) {
			echo esc_html( (string) $this->get_settings( 'empty_text' ) );
		}
	}
}
