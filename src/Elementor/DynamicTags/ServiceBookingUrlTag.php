<?php
/**
 * Elementor dynamic tag — outputs a deep-link that opens the appointment
 * booking modal for the current ggrove_service. Form: the configured
 * Appointments page URL + `#book-service=<slug>` (rule 147 — the showcase
 * + modal host listen for that hash on load). Falls back to the service
 * permalink when no Appointments page is configured.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class ServiceBookingUrlTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_service_booking_url';
	}

	public function get_title(): string {
		return esc_html__( 'Service: Booking URL', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [
			\Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY,
			\Elementor\Modules\DynamicTags\Module::URL_CATEGORY,
		];
	}

	public function get_placeholder(): string {
		return home_url( '/appointments#book-service=private-lesson' );
	}

	protected function render(): void {
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			echo esc_url( $this->get_placeholder() );
			return;
		}

		$post_id = ServiceTagHelper::resolve_post_id();
		if ( 0 === $post_id ) {
			return;
		}

		$slug = get_post_field( 'post_name', $post_id );
		$appointments_url = SiteTagHelper::resolve_page_url( 'general.services_page_url' );

		if ( '' !== $appointments_url && is_string( $slug ) && '' !== $slug ) {
			echo esc_url( $appointments_url . '#book-service=' . $slug );
			return;
		}

		$permalink = get_permalink( $post_id );
		if ( is_string( $permalink ) ) {
			echo esc_url( $permalink );
		}
	}
}
