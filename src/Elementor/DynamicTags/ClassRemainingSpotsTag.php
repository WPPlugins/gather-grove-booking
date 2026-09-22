<?php
/**
 * Elementor dynamic tag — outputs the number of remaining seats on the
 * next upcoming scheduled session for the current class.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\CapacityService;

final class ClassRemainingSpotsTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_class_remaining_spots';
	}

	public function get_title(): string {
		return esc_html__( 'Class: Remaining Spots (Next Session)', 'gather-grove-booking' );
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
		return '5';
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
			echo esc_html( (string) $this->get_settings( 'empty_text' ) );
			return;
		}

		if ( CapacityService::is_unlimited( (int) $session->capacity ) ) {
			// Unlimited sessions have no meaningful count — show the empty text.
			echo esc_html( (string) $this->get_settings( 'empty_text' ) );
			return;
		}

		$remaining = max( 0, (int) $session->capacity - (int) $session->seats_taken );
		echo esc_html( (string) $remaining );
	}
}
