<?php
/**
 * Elementor dynamic tag — outputs the course start date for enrollment-
 * mode classes (gg_class_mode = 'enrollment'). Returns empty for drop-in
 * classes since the field has no meaning there.
 *
 * Date is stored as Y-m-d at save time (no time component) so we
 * format from PHP DateTime directly rather than DateTimeHelper.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class ClassCourseStartTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_class_course_start';
	}

	public function get_title(): string {
		return esc_html__( 'Class: Course Start Date', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return esc_html__( 'Monday, June 1', 'gather-grove-booking' );
	}

	protected function register_controls(): void {
		$this->add_control(
			'date_format',
			[
				'label'       => esc_html__( 'Date Format', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::TEXT,
				'default'     => 'l, F j',
				'description' => esc_html__( 'PHP date format. Default: Monday, June 1', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'empty_text',
			[
				'label'       => esc_html__( 'Empty Text', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::TEXT,
				'default'     => '',
				'description' => esc_html__( 'Shown for drop-in classes or when no start date is set.', 'gather-grove-booking' ),
			]
		);
	}

	protected function render(): void {
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			echo esc_html( $this->get_placeholder() );
			return;
		}

		$post_id = $this->resolve_post_id();
		if ( 0 === $post_id ) {
			return;
		}

		if ( 'enrollment' !== (string) get_post_meta( $post_id, 'gg_class_mode', true ) ) {
			echo esc_html( (string) $this->get_settings( 'empty_text' ) );
			return;
		}

		$raw = (string) get_post_meta( $post_id, 'gg_class_course_start_date', true );
		if ( '' === $raw ) {
			echo esc_html( (string) $this->get_settings( 'empty_text' ) );
			return;
		}

		$dt = \DateTime::createFromFormat( 'Y-m-d', $raw );
		if ( ! ( $dt instanceof \DateTime ) ) {
			echo esc_html( (string) $this->get_settings( 'empty_text' ) );
			return;
		}

		$format = (string) ( $this->get_settings( 'date_format' ) ?: 'l, F j' );
		echo esc_html( \GatherGrove\Booking\Utilities\DateTimeHelper::wp_format( $dt, $format ) );
	}

	private function resolve_post_id(): int {
		$post_id = (int) get_the_ID();
		if ( $post_id && 'ggrove_class' === get_post_type( $post_id ) ) {
			return $post_id;
		}

		$queried = get_queried_object();
		if ( $queried instanceof \WP_Post && 'ggrove_class' === $queried->post_type ) {
			return (int) $queried->ID;
		}

		return 0;
	}
}
