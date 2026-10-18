<?php
/**
 * Elementor dynamic tag — outputs the date of the viewer's next confirmed
 * future booking on the current class. Useful for "Your next session is
 * Thursday" style copy. Empty when the viewer has no upcoming bookings
 * for this class, or when not logged in.
 *
 * Viewer-aware tags short-circuit on !is_user_logged_in() per
 * Absolute Rule 120.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\DateTimeHelper;

defined( 'ABSPATH' ) || exit;

final class ClassViewerNextBookingDateTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_class_viewer_next_booking_date';
	}

	public function get_title(): string {
		return esc_html__( 'Class: Viewer Next Booking Date', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return esc_html__( 'Thursday, April 17', 'gather-grove-booking' );
	}

	protected function register_controls(): void {
		$this->add_control(
			'date_format',
			[
				'label'       => esc_html__( 'Date Format', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::TEXT,
				'default'     => 'l, F j',
				'description' => esc_html__( 'PHP date format. Default: Thursday, April 17', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'empty_text',
			[
				'label'   => esc_html__( 'Empty Text', 'gather-grove-booking' ),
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

		$post_id = $this->resolve_post_id();
		if ( 0 === $post_id ) {
			return;
		}

		if ( ! is_user_logged_in() ) {
			echo esc_html( (string) $this->get_settings( 'empty_text' ) );
			return;
		}

		global $wpdb;
		$client_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE user_id = %d LIMIT 1",
				DbTables::clients(),
				get_current_user_id()
			)
		);
		if ( $client_id <= 0 ) {
			echo esc_html( (string) $this->get_settings( 'empty_text' ) );
			return;
		}

		$start_utc = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT s.start_datetime FROM %i b
				 INNER JOIN %i s ON s.id = b.session_id
				 WHERE b.client_id = %d
				   AND b.status = 'confirmed'
				   AND s.class_id = %d
				   AND s.status = 'scheduled'
				   AND s.start_datetime > UTC_TIMESTAMP()
				 ORDER BY s.start_datetime ASC
				 LIMIT 1",
				DbTables::bookings(),
				DbTables::sessions(),
				$client_id,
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

	private function resolve_post_id(): int {
		$post_id = (int) get_the_ID();
		if ( $post_id && 'ggrove_class' === get_post_type( $post_id ) ) {
			return $post_id;
		}

		$queried = get_queried_object();
		if ( $queried instanceof \WP_Post && 'ggrove_class' === $queried->post_type ) {
			return (int) $queried->ID;
		}

		return 0;
	}
}
