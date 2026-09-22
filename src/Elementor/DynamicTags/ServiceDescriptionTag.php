<?php
/**
 * Elementor dynamic tag — outputs the description of the current ggrove_service
 * post (post content or excerpt). Optionally truncated to a word limit.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class ServiceDescriptionTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_service_description';
	}

	public function get_title(): string {
		return esc_html__( 'Service: Description', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	protected function register_controls(): void {
		$this->add_control( 'word_limit', [
			'label'       => esc_html__( 'Word Limit', 'gather-grove-booking' ),
			'type'        => \Elementor\Controls_Manager::NUMBER,
			'default'     => 0,
			'min'         => 0,
			'description' => esc_html__( '0 = no limit', 'gather-grove-booking' ),
		] );

		$this->add_control( 'source', [
			'label'   => esc_html__( 'Source', 'gather-grove-booking' ),
			'type'    => \Elementor\Controls_Manager::SELECT,
			'options' => [
				'meta'    => esc_html__( 'Service Description (meta field)', 'gather-grove-booking' ),
				'content' => esc_html__( 'Post Content', 'gather-grove-booking' ),
				'excerpt' => esc_html__( 'Post Excerpt', 'gather-grove-booking' ),
			],
			'default' => 'meta',
		] );
	}

	public function get_placeholder(): string {
		return esc_html__(
			'A relaxing one-hour session focused on rejuvenation and recovery. Suitable for first-timers and regulars alike.',
			'gather-grove-booking'
		);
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

		$post = get_post( $post_id );
		if ( ! $post ) {
			return;
		}

		$source = (string) $this->get_settings( 'source' );

		switch ( $source ) {
			case 'excerpt':
				$text = (string) ( $post->post_excerpt ?? '' );
				break;

			case 'content':
				$text = wp_strip_all_tags( (string) ( $post->post_content ?? '' ) );
				break;

			default: // 'meta'
				// May be rich HTML now; this tag truncates by word + escapes, so
				// strip to plain text (rich rendering lives on the service page).
				$text = wp_strip_all_tags( (string) get_post_meta( $post_id, 'gg_service_description', true ) );
				if ( '' === $text ) {
					$text = wp_strip_all_tags( (string) ( $post->post_content ?? '' ) );
				}
				break;
		}

		if ( '' === $text ) {
			return;
		}

		$limit = absint( $this->get_settings( 'word_limit' ) );
		if ( $limit > 0 ) {
			$words = preg_split( '/\s+/', trim( $text ) ) ?: [];
			if ( count( $words ) > $limit ) {
				$text = implode( ' ', array_slice( $words, 0, $limit ) ) . '…';
			}
		}

		echo esc_html( $text );
	}
}
