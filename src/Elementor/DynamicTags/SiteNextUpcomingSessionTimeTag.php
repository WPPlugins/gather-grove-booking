<?php
/**
 * Elementor dynamic tag — outputs the time of the next upcoming scheduled
 * session anywhere in the studio. Site-wide complement to the per-class
 * Next Session Time tag.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\DateTimeHelper;

defined( 'ABSPATH' ) || exit;

final class SiteNextUpcomingSessionTimeTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_site_next_upcoming_session_time';
	}

	public function get_title(): string {
		return esc_html__( 'Site: Next Upcoming Session Time', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return esc_html__( '9:00 AM', 'gather-grove-booking' );
	}

	protected function register_controls(): void {
		$this->add_control(
			'time_format',
			[
				'label'       => esc_html__( 'Time Format', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::TEXT,
				'default'     => 'g:i A',
				'description' => esc_html__( 'PHP time format. Default: 9:00 AM', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'empty_text',
			[
				'label'   => esc_html__( 'No Sessions Text', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::TEXT,
				'default' => '',
			]
		);
	}

	protected function render(): void {
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			echo esc_html( $this->get_placeholder() );
			return;
		}

		global $wpdb;
		$start_utc = $wpdb->get_var( $wpdb->prepare(
			"SELECT start_datetime FROM %i
			 WHERE status = 'scheduled'
			   AND start_datetime > UTC_TIMESTAMP()
			 ORDER BY start_datetime ASC LIMIT 1", DbTables::sessions() ));

		if ( ! $start_utc ) {
			echo esc_html( (string) $this->get_settings( 'empty_text' ) );
			return;
		}

		$format = (string) ( $this->get_settings( 'time_format' ) ?: 'g:i A' );
		$local  = DateTimeHelper::utc_to_local( (string) $start_utc, DateTimeHelper::get_site_timezone() );
		echo esc_html( DateTimeHelper::wp_format( $local, $format ) );
	}
}
