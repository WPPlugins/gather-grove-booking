<?php
/**
 * Elementor dynamic tag — outputs the instructor's email address.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class InstructorEmailTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_instructor_email';
	}

	public function get_title(): string {
		return esc_html__( 'Instructor: Email', 'gather-grove-booking' );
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
		return 'hello@studiodomain.com';
	}

	protected function register_controls(): void {
		$this->add_control(
			'link_format',
			[
				'label'   => esc_html__( 'Format', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::SELECT,
				'options' => [
					'plain'  => esc_html__( 'Plain text', 'gather-grove-booking' ),
					'mailto' => esc_html__( 'mailto: link', 'gather-grove-booking' ),
				],
				'default' => 'plain',
			]
		);
	}

	protected function render(): void {
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			echo esc_html( $this->get_placeholder() );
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

		$email = sanitize_email( (string) get_post_meta( $post_id, 'gg_instructor_email', true ) );
		if ( '' === $email ) {
			return;
		}

		if ( 'mailto' === $this->get_settings( 'link_format' ) ) {
			echo esc_url( 'mailto:' . $email );
		} else {
			echo esc_html( $email );
		}
	}
}
