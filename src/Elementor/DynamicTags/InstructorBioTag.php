<?php
/**
 * Elementor dynamic tag — outputs the bio of the current ggrove_instructor
 * post, optionally truncated to a configurable word limit.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class InstructorBioTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_instructor_bio';
	}

	public function get_title(): string {
		return esc_html__( 'Instructor: Bio', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	protected function register_controls(): void {
		$this->add_control(
			'word_limit',
			[
				'label'       => esc_html__( 'Word Limit', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::NUMBER,
				'default'     => 30,
				'min'         => 0,
				'description' => esc_html__( '0 = no limit', 'gather-grove-booking' ),
			]
		);
	}

	public function get_placeholder(): string {
		return esc_html__(
			'Jane has been teaching yoga and mindful movement for over 10 years. Her classes blend breathwork, alignment, and intention to help students feel at home in their bodies.',
			'gather-grove-booking'
		);
	}

	protected function render(): void {
		// Show placeholder in editor.
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			echo wp_kses_post( $this->get_placeholder() );
			return;
		}

		$post_id = get_the_ID();

		if ( 'ggrove_instructor' !== get_post_type( $post_id ) ) {
			$queried = get_queried_object();
			if ( $queried instanceof \WP_Post && 'ggrove_instructor' === $queried->post_type ) {
				$post_id = $queried->ID;
			} else {
				return;
			}
		}

		$bio = (string) get_post_meta( $post_id, 'gg_instructor_bio', true );
		if ( '' === $bio ) {
			return;
		}

		$bio   = wp_strip_all_tags( $bio );
		$limit = absint( $this->get_settings( 'word_limit' ) );

		if ( $limit > 0 ) {
			$words = preg_split( '/\s+/', trim( $bio ) ) ?: [];
			if ( count( $words ) > $limit ) {
				$bio = implode( ' ', array_slice( $words, 0, $limit ) ) . '...';
			}
		}

		echo esc_html( $bio );
	}
}
