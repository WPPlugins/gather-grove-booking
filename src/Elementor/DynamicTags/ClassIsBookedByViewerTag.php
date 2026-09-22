<?php
/**
 * Elementor dynamic tag — outputs configurable text when the current
 * logged-in viewer has a confirmed booking on any session of the
 * current class, empty (or "not-booked" text) otherwise. Pair with
 * Elementor visibility conditions to swap CTAs ("Book Now" → "View
 * Your Bookings") without code.
 *
 * Viewer-aware tags short-circuit on !is_user_logged_in() per
 * Absolute Rule 120 — no DB query runs for guests.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;

final class ClassIsBookedByViewerTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_class_is_booked_by_viewer';
	}

	public function get_title(): string {
		return esc_html__( 'Class: Is Booked (Current Viewer)', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return esc_html__( 'Booked', 'gather-grove-booking' );
	}

	protected function register_controls(): void {
		$this->add_control(
			'booked_text',
			[
				'label'   => esc_html__( 'Booked Text', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::TEXT,
				'default' => esc_html__( 'Booked', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'not_booked_text',
			[
				'label'       => esc_html__( 'Not Booked Text', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::TEXT,
				'default'     => '',
				'description' => esc_html__( 'Leave blank to output nothing when the viewer is not booked.', 'gather-grove-booking' ),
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
			echo esc_html( (string) $this->get_settings( 'not_booked_text' ) );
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
			echo esc_html( (string) $this->get_settings( 'not_booked_text' ) );
			return;
		}

		$has_booking = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT b.id FROM %i b
				 INNER JOIN %i s ON s.id = b.session_id
				 WHERE b.client_id = %d
				   AND b.status = 'confirmed'
				   AND s.class_id = %d
				 LIMIT 1",
				DbTables::bookings(),
				DbTables::sessions(),
				$client_id,
				$post_id
			)
		);

		$key = $has_booking > 0 ? 'booked_text' : 'not_booked_text';
		echo esc_html( (string) $this->get_settings( $key ) );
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
