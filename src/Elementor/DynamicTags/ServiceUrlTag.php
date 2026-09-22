<?php
/**
 * Elementor dynamic tag — outputs the permalink of the current ggrove_service.
 * Parity with Class / Instructor / Location URL tags so service cards in a
 * loop grid or showcase can link to the service detail page.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class ServiceUrlTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_service_url';
	}

	public function get_title(): string {
		return esc_html__( 'Service: URL', 'gather-grove-booking' );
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
		return home_url( '/services/private-lesson' );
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

		$permalink = get_permalink( $post_id );
		if ( ! is_string( $permalink ) ) {
			return;
		}

		echo esc_url( $permalink );
	}
}
