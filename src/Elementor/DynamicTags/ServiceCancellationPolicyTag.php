<?php
/**
 * Elementor dynamic tag — outputs the cancellation policy for the current
 * ggrove_service (gg_service_cancellation_policy, rule 127 Stage 3.F).
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class ServiceCancellationPolicyTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_service_cancellation_policy';
	}

	public function get_title(): string {
		return esc_html__( 'Service: Cancellation Policy', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return esc_html__( 'Cancel at least 24 hours before your appointment for a full refund.', 'gather-grove-booking' );
	}

	protected function render(): void {
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			echo wp_kses_post( $this->get_placeholder() );
			return;
		}

		$post_id = ServiceTagHelper::resolve_post_id();
		if ( 0 === $post_id ) {
			return;
		}

		$policy = (string) get_post_meta( $post_id, 'gg_service_cancellation_policy', true );
		if ( '' === trim( $policy ) ) {
			return;
		}

		echo wp_kses_post( wpautop( $policy ) );
	}
}
