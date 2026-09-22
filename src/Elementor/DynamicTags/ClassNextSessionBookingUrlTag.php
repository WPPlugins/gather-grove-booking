<?php
/**
 * Elementor dynamic tag — outputs a deep-link to the booking page
 * pre-targeted at the next upcoming scheduled session of the current class.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Admin\Settings\SettingsManager;

defined( 'ABSPATH' ) || exit;

final class ClassNextSessionBookingUrlTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_class_next_session_booking_url';
	}

	public function get_title(): string {
		return esc_html__( 'Class: Next Session Booking URL', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::URL_CATEGORY ];
	}

	public function get_placeholder(): string {
		return home_url( '/book?session_id=42' );
	}

	protected function render(): void {
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			echo esc_url( $this->get_placeholder() );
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

		$booking_page_url = (string) SettingsManager::get( 'general.booking_page_url', '' );
		if ( '' === $booking_page_url ) {
			return;
		}

		global $wpdb;
		$session_row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, uuid FROM %i
				 WHERE class_id = %d AND status = 'scheduled'
				   AND start_datetime > UTC_TIMESTAMP()
				 ORDER BY start_datetime ASC LIMIT 1",
				DbTables::sessions(),
				$post_id
			)
		);

		if ( ! $session_row instanceof \stdClass ) {
			return;
		}

		// Prefer uuid (Session D alignment); fall back to int id for pre-backfill rows.
		$handle = ! empty( $session_row->uuid ) ? (string) $session_row->uuid : (int) $session_row->id;

		echo esc_url( add_query_arg( 'session_id', $handle, $booking_page_url ) );
	}
}
