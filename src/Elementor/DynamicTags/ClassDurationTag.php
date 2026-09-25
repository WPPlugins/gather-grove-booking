<?php
/**
 * Elementor dynamic tag — outputs the duration of the current ggrove_class
 * post in a configurable format.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

use GatherGrove\Booking\Utilities\DurationFormatter;

defined( 'ABSPATH' ) || exit;

final class ClassDurationTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_class_duration';
	}

	public function get_title(): string {
		return esc_html__( 'Class: Duration', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	protected function register_controls(): void {
		$this->add_control(
			'format',
			[
				'label'   => esc_html__( 'Format', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::SELECT,
				'options' => [
					'site'    => esc_html__( 'Site setting (Settings → General → Duration Display)', 'gather-grove-booking' ),
					'minutes' => esc_html__( '60 mins', 'gather-grove-booking' ),
					'hours'   => esc_html__( '1 hour', 'gather-grove-booking' ),
					'full'    => esc_html__( '1 hour 30 mins', 'gather-grove-booking' ),
				],
				// Site setting by default, so the hero chip on the starter Class
				// template follows the studio's Duration Display ("7 hr", not
				// "420 mins"). An explicit Format chosen here still wins.
				'default' => 'site',
			]
		);
	}

	public function get_placeholder(): string {
		return esc_html__( '60 mins', 'gather-grove-booking' );
	}

	protected function render(): void {
		// Show placeholder in editor.
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			echo wp_kses_post( $this->get_placeholder() );
			return;
		}

		$post_id = get_the_ID();
		if ( ! $post_id ) {
			return;
		}

		$duration = absint( get_post_meta( $post_id, 'gg_class_duration_minutes', true ) );
		if ( ! $duration ) {
			return;
		}

		$format = $this->get_settings( 'format' );

		if ( '' === (string) $format || 'site' === $format ) {
			echo esc_html( DurationFormatter::format( $duration ) );
			return;
		}

		switch ( $format ) {
			case 'hours':
				$hours = round( $duration / 60, 1 );
				printf(
					/* translators: %s: number of hours */
					esc_html( _n( '%s hour', '%s hours', (int) $hours, 'gather-grove-booking' ) ),
					esc_html( (string) $hours )
				);
				break;

			case 'full':
				$h = intdiv( $duration, 60 );
				$m = $duration % 60;
				if ( $h > 0 && $m > 0 ) {
					printf(
						/* translators: 1: hours, 2: minutes */
						esc_html__( '%1$s hr %2$s mins', 'gather-grove-booking' ),
						esc_html( (string) $h ),
						esc_html( (string) $m )
					);
				} elseif ( $h > 0 ) {
					printf(
						/* translators: %s: number of hours */
						esc_html( _n( '%s hour', '%s hours', $h, 'gather-grove-booking' ) ),
						esc_html( (string) $h )
					);
				} else {
					printf(
						/* translators: %s: minutes */
						esc_html__( '%s mins', 'gather-grove-booking' ),
						esc_html( (string) $m )
					);
				}
				break;

			default: // 'minutes'
				printf(
					/* translators: %s: minutes */
					esc_html__( '%s mins', 'gather-grove-booking' ),
					esc_html( (string) $duration )
				);
		}
	}
}
