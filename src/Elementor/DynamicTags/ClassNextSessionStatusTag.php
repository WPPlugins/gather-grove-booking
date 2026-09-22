<?php
/**
 * Elementor dynamic tag — outputs the human-readable status label of the
 * next upcoming session for the current class. Filtering matches the other
 * "next session" tags (status='scheduled'), so this tag is primarily useful
 * as a verification badge ("Confirmed", "Scheduled", etc.) — designers can
 * customize the label text per status via the controls.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;

final class ClassNextSessionStatusTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_class_next_session_status';
	}

	public function get_title(): string {
		return esc_html__( 'Class: Next Session Status', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return esc_html__( 'Scheduled', 'gather-grove-booking' );
	}

	protected function register_controls(): void {
		$this->add_control(
			'label_scheduled',
			[
				'label'   => esc_html__( 'Scheduled Label', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::TEXT,
				'default' => esc_html__( 'Scheduled', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'label_postponed',
			[
				'label'   => esc_html__( 'Postponed Label', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::TEXT,
				'default' => esc_html__( 'Postponed', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'label_cancelled',
			[
				'label'   => esc_html__( 'Cancelled Label', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::TEXT,
				'default' => esc_html__( 'Cancelled', 'gather-grove-booking' ),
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
		// Includes 'postponed' so the tag can surface a notice when the next
		// session has been postponed but not yet rescheduled.
		$status = (string) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT status FROM %i
				 WHERE class_id = %d
				   AND status IN ( 'scheduled', 'postponed' )
				   AND start_datetime > UTC_TIMESTAMP()
				 ORDER BY start_datetime ASC LIMIT 1",
				DbTables::sessions(),
				$post_id
			)
		);

		if ( '' === $status ) {
			return;
		}

		$labels = [
			'scheduled' => (string) $this->get_settings( 'label_scheduled' ),
			'postponed' => (string) $this->get_settings( 'label_postponed' ),
			'cancelled' => (string) $this->get_settings( 'label_cancelled' ),
		];

		echo esc_html( $labels[ $status ] ?? ucfirst( $status ) );
	}
}
