<?php
/**
 * Elementor dynamic tag — outputs the default duration of the current
 * ggrove_service post in minutes (e.g. "30 minutes").
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class ServiceDurationTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_service_duration';
	}

	public function get_title(): string {
		return esc_html__( 'Service: Duration', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return esc_html__( '30 minutes', 'gather-grove-booking' );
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

		$minutes = (int) get_post_meta( $post_id, 'gg_service_duration_min', true );
		if ( $minutes <= 0 ) {
			return;
		}

		echo esc_html( sprintf(
			/* translators: %d: minutes */
			_n( '%d minute', '%d minutes', $minutes, 'gather-grove-booking' ),
			$minutes
		) );
	}
}
