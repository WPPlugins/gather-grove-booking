<?php
/**
 * Elementor dynamic tag — outputs the class title of the next upcoming
 * scheduled session anywhere in the studio. Useful for site-wide hero
 * sections ("Next class: Sunrise Vinyasa").
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;

final class SiteNextUpcomingSessionTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_site_next_upcoming_session';
	}

	public function get_title(): string {
		return esc_html__( 'Site: Next Upcoming Session', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return esc_html__( 'Sunrise Vinyasa', 'gather-grove-booking' );
	}

	protected function register_controls(): void {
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
		$class_id = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT class_id FROM %i
			 WHERE status = 'scheduled'
			   AND start_datetime > UTC_TIMESTAMP()
			 ORDER BY start_datetime ASC LIMIT 1", DbTables::sessions() ));

		if ( $class_id <= 0 ) {
			echo esc_html( (string) $this->get_settings( 'empty_text' ) );
			return;
		}

		$title = get_the_title( $class_id );
		if ( $title ) {
			echo esc_html( $title );
		}
	}
}
