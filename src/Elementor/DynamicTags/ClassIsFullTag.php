<?php
/**
 * Elementor dynamic tag — outputs configurable text when the next upcoming
 * scheduled session for the current class has zero remaining seats.
 * Empty otherwise. Pair with Elementor visibility conditions for a
 * "Sold Out" badge.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\CapacityService;

final class ClassIsFullTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_class_is_full';
	}

	public function get_title(): string {
		return esc_html__( 'Class: Is Full (Next Session)', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return esc_html__( 'Sold Out', 'gather-grove-booking' );
	}

	protected function register_controls(): void {
		$this->add_control(
			'full_text',
			[
				'label'   => esc_html__( 'Full Text', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::TEXT,
				'default' => esc_html__( 'Sold Out', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'not_full_text',
			[
				'label'       => esc_html__( 'Available Text', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::TEXT,
				'default'     => '',
				'description' => esc_html__( 'Leave blank to output nothing when seats are available.', 'gather-grove-booking' ),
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
		$session = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT capacity, seats_taken FROM %i
				 WHERE class_id = %d AND status = 'scheduled'
				   AND start_datetime > UTC_TIMESTAMP()
				 ORDER BY start_datetime ASC LIMIT 1",
				DbTables::sessions(),
				$post_id
			)
		);

		if ( ! $session ) {
			return;
		}

		$is_full = CapacityService::is_full( (int) $session->capacity, (int) $session->seats_taken );
		$key     = $is_full ? 'full_text' : 'not_full_text';
		echo esc_html( (string) $this->get_settings( $key ) );
	}
}
