<?php
/**
 * Elementor dynamic tag — outputs a Google Maps embed URL for the
 * current ggrove_location's address. Plug into an iframe src or any
 * Elementor map widget that accepts a URL-driven embed.
 *
 * URL form: https://www.google.com/maps?q=<encoded address>&output=embed
 *
 * No API key required for this lightweight form. Studios who want the
 * fully-featured Embed API can layer their own widget on top using the
 * `gg_location_directions_url` text + their key.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class LocationMapEmbedUrlTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_location_map_embed_url';
	}

	public function get_title(): string {
		return esc_html__( 'Location: Map Embed URL', 'gather-grove-booking' );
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
		return 'https://www.google.com/maps?q=...&output=embed';
	}

	protected function render(): void {
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			echo esc_url( $this->get_placeholder() );
			return;
		}

		$post_id = $this->resolve_post_id();
		if ( 0 === $post_id ) {
			return;
		}

		$address = $this->build_address( $post_id );
		if ( '' === $address ) {
			return;
		}

		$url = 'https://www.google.com/maps?q=' . rawurlencode( $address ) . '&output=embed';
		echo esc_url( $url );
	}

	private function resolve_post_id(): int {
		$post_id = (int) get_the_ID();
		if ( $post_id && 'ggrove_location' === get_post_type( $post_id ) ) {
			return $post_id;
		}

		$queried = get_queried_object();
		if ( $queried instanceof \WP_Post && 'ggrove_location' === $queried->post_type ) {
			return (int) $queried->ID;
		}

		return 0;
	}

	private function build_address( int $post_id ): string {
		$parts = array_filter(
			[
				(string) get_post_meta( $post_id, 'gg_location_address_1', true ),
				(string) get_post_meta( $post_id, 'gg_location_address_2', true ),
				(string) get_post_meta( $post_id, 'gg_location_city', true ),
				(string) get_post_meta( $post_id, 'gg_location_state', true ),
				(string) get_post_meta( $post_id, 'gg_location_zip', true ),
				(string) get_post_meta( $post_id, 'gg_location_country', true ),
			],
			static fn( string $part ): bool => '' !== trim( $part )
		);

		return implode( ', ', $parts );
	}
}
