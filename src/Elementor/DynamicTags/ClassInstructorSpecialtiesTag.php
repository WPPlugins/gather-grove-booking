<?php
/**
 * Elementor dynamic tag — outputs the specialties of the instructor assigned
 * to the current ggrove_class post, joined with " · ". Class-context companion to
 * the instructor-context gg_instructor_specialties tag (which only resolves
 * on an instructor single). Lets an instructor mini-card on a class surface
 * show the instructor's specialties.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class ClassInstructorSpecialtiesTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_class_instructor_specialties';
	}

	public function get_title(): string {
		return esc_html__( 'Class: Instructor Specialties', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return esc_html__( 'Vinyasa · Breathwork · Meditation', 'gather-grove-booking' );
	}

	protected function render(): void {
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			echo esc_html( $this->get_placeholder() );
			return;
		}

		$post_id = (int) get_the_ID();

		if ( 'ggrove_class' !== get_post_type( $post_id ) ) {
			$queried = get_queried_object();
			if ( $queried instanceof \WP_Post && 'ggrove_class' === $queried->post_type ) {
				$post_id = (int) $queried->ID;
			} else {
				return;
			}
		}

		$instructor_id = absint( get_post_meta( $post_id, 'gg_class_instructor_id', true ) );
		if ( ! $instructor_id ) {
			return;
		}

		$raw = get_post_meta( $instructor_id, 'gg_instructor_specialties', true );

		// Specialties are stored as a JSON string by InstructorMetaBox::save(),
		// but legacy data may still be PHP-serialized — handle both safely
		// (mirrors InstructorSpecialtiesTag).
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
