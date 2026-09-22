<?php
/**
 * Elementor dynamic tag — outputs configurable text based on whether the
 * current ggrove_location is virtual (gg_location_is_virtual). Drive an "Online"
 * badge or conditional copy for hybrid / online studios.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class LocationIsVirtualTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_location_is_virtual';
	}

	public function get_title(): string {
		return esc_html__( 'Location: Is Virtual', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return esc_html__( 'Online', 'gather-grove-booking' );
	}

	protected function register_controls(): void {
		$this->add_control(
			'yes_text',
			[
				'label'   => esc_html__( 'Virtual Text', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::TEXT,
				'default' => esc_html__( 'Online', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'no_text',
			[
				'label'   => esc_html__( 'In-Person Text', 'gather-grove-booking' ),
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

		$post_id = LocationTagHelper::resolve_post_id();
		if ( 0 === $post_id ) {
			return;
		}

		$is_virtual = (bool) get_post_meta( $post_id, 'gg_location_is_virtual', true );
		echo esc_html( (string) $this->get_settings( $is_virtual ? 'yes_text' : 'no_text' ) );
	}
}
