<?php
/**
 * Elementor dynamic tag — outputs the instructor's specialties as a single
 * inline list separated by middle dots.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class InstructorSpecialtiesTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_instructor_specialties';
	}

	public function get_title(): string {
		return esc_html__( 'Instructor: Specialties', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return esc_html__( 'Vinyasa · Yin · Breathwork', 'gather-grove-booking' );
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

		$raw = get_post_meta( $post_id, 'gg_instructor_specialties', true );

		// Specialties are stored as a JSON string by InstructorMetaBox::save(),
		// but legacy data may still be PHP-serialized — handle both safely.
		$specialties = [];
		if ( is_array( $raw ) ) {
			$specialties = $raw;
		} elseif ( is_string( $raw ) && '' !== $raw ) {
			$decoded = json_decode( $raw, true );
			if ( is_array( $decoded ) ) {
				$specialties = $decoded;
			} else {
				$maybe = maybe_unserialize( $raw );
				if ( is_array( $maybe ) ) {
					$specialties = $maybe;
				}
			}
		}

		$specialties = array_filter(
			array_map( 'strval', $specialties ),
			static fn( string $value ): bool => '' !== trim( $value )
		);

		if ( empty( $specialties ) ) {
			return;
		}

		echo esc_html( implode( ' · ', $specialties ) );
	}
}
