<?php
/**
 * Elementor dynamic tag — outputs the date of the next upcoming scheduled
 * session for the current ggrove_class post, formatted in the site's timezone.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\DateTimeHelper;

defined( 'ABSPATH' ) || exit;

final class ClassNextSessionDateTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_class_next_session_date';
	}

	public function get_title(): string {
		return esc_html__( 'Class: Next Session Date', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return esc_html__( 'Tuesday, April 15', 'gather-grove-booking' );
	}

	protected function register_controls(): void {
		$this->add_control(
			'date_format',
			[
				'label'       => esc_html__( 'Date Format', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::TEXT,
				'default'     => 'l, F j',
				'description' => esc_html__( 'PHP date format. Default: Tuesday, April 15', 'gather-grove-booking' ),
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
		$start_utc = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT start_datetime FROM %i
				 WHERE class_id = %d AND status = 'scheduled'
				   AND start_datetime > UTC_TIMESTAMP()
				 ORDER BY start_datetime ASC LIMIT 1",
				DbTables::sessions(),
				$post_id
			)
		);

		if ( ! $start_utc ) {
			echo esc_html( (string) $this->get_settings( 'empty_text' ) );
			return;
		}

		$format = (string) ( $this->get_settings( 'date_format' ) ?: 'l, F j' );
		$local  = DateTimeHelper::utc_to_local( (string) $start_utc, DateTimeHelper::get_site_timezone() );
		echo esc_html( DateTimeHelper::wp_format( $local, $format ) );
	}
}
