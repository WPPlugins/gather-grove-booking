<?php
/**
 * Elementor dynamic tag — outputs the TIME of the next bookable appointment
 * slot for the current ggrove_service. See ServiceNextAvailableSlotTag.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

use GatherGrove\Booking\Utilities\DateTimeHelper;

defined( 'ABSPATH' ) || exit;

final class ServiceNextAvailableSlotTimeTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_service_next_available_slot_time';
	}

	public function get_title(): string {
		return esc_html__( 'Service: Next Available Slot Time', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return '3:00 PM';
	}

	protected function register_controls(): void {
		$this->add_control(
			'time_format',
			[
				'label'       => esc_html__( 'Time Format', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::TEXT,
				'default'     => 'g:i A',
				'description' => esc_html__( 'PHP time format. Default: 3:00 PM', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'empty_text',
			[
				'label'   => esc_html__( 'No Availability Text', 'gather-grove-booking' ),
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

		$post_id = ServiceTagHelper::resolve_post_id();
		if ( 0 === $post_id ) {
			return;
		}

		$start_utc = ServiceTagHelper::next_available_slot_utc( $post_id );
		if ( null === $start_utc ) {
			echo esc_html( (string) $this->get_settings( 'empty_text' ) );
			return;
		}

		$format = (string) ( $this->get_settings( 'time_format' ) ?: 'g:i A' );
		$local  = DateTimeHelper::utc_to_local( $start_utc, DateTimeHelper::get_site_timezone() );
		echo esc_html( DateTimeHelper::wp_format( $local, $format ) );
	}
}
