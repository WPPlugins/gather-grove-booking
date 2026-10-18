<?php
/**
 * [gather_grove_instructor] — one instructor's photo, bio, specialties and
 * next classes, on any page, without Elementor. Same body as the Instructor
 * Profile widget (Render\InstructorProfileRenderer). Leave `instructor` out on
 * an instructor's own page and it shows that instructor.
 *
 *     [gather_grove_instructor instructor="juno-wildriver"]
 *
 * @package GatherGrove\Booking\Frontend\Shortcodes
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Frontend\Shortcodes;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Render\InstructorProfileRenderer;

final class InstructorProfileShortcode {

	use RendersWidgetShortcode;

	public const TAG = 'gather_grove_instructor';

	/**
	 * @return array<string, array<string, mixed>>
	 */
	public static function attributes(): array {
		$d     = InstructorProfileRenderer::defaults();
		$parts = __( 'What it shows', 'gather-grove-booking' );

		return [
			'instructor'       => [
				'type'        => 'id',
				'default'     => '',
				'label'       => __( 'Instructor', 'gather-grove-booking' ),
				'description' => __( 'A slug or an id. Leave empty on an instructor’s own page.', 'gather-grove-booking' ),
				'source'      => 'ggrove_instructor',
				'setting'     => 'instructor_id',
				'group'       => $parts,
			],
			'show_name'        => ShortcodeAttributes::flag( 'show_name', __( 'Name', 'gather-grove-booking' ), $d, $parts ),
			'show_photo'       => ShortcodeAttributes::flag( 'show_photo', __( 'Photo', 'gather-grove-booking' ), $d, $parts ),
			'show_specialties' => ShortcodeAttributes::flag( 'show_specialties', __( 'Specialties', 'gather-grove-booking' ), $d, $parts ),
			'show_bio'         => ShortcodeAttributes::flag( 'show_bio', __( 'Bio', 'gather-grove-booking' ), $d, $parts ),
			'show_video'       => ShortcodeAttributes::flag( 'show_video', __( 'Video', 'gather-grove-booking' ), $d, $parts ),
			'show_links'       => ShortcodeAttributes::flag( 'show_links', __( 'Links', 'gather-grove-booking' ), $d, $parts ),
			'show_classes'     => ShortcodeAttributes::flag( 'show_upcoming_classes', __( 'Next classes', 'gather-grove-booking' ), $d, $parts ),
			'classes_limit'    => [
				'type'    => 'int',
				'default' => (int) ( $d['upcoming_classes_limit'] ?? 3 ),
				'label'   => __( 'How many classes', 'gather-grove-booking' ),
				'setting' => 'upcoming_classes_limit',
				'group'   => $parts,
			],
			'show_button'      => ShortcodeAttributes::flag( 'show_button', __( 'Schedule button', 'gather-grove-booking' ), $d, $parts ),
			'button_text'      => ShortcodeAttributes::words( 'view_schedule_text', __( 'Schedule button text', 'gather-grove-booking' ), $d, $parts ),
		] + ShortcodeAttributes::palette_attribute();
	}

	/**
	 * Naming an instructor picks them; otherwise the page decides.
	 *
	 * @param array<string, mixed> $settings
	 * @param array<string, mixed> $atts
	 * @return array<string, mixed>
	 */
	protected static function prepare_settings( array $settings, array $atts ): array {
		$settings['instructor_source'] = empty( $settings['instructor_id'] ) ? 'auto' : 'manual';
		return $settings;
	}

	/** @return class-string */
	private static function renderer(): string {
		return InstructorProfileRenderer::class;
	}

	/** @return list<string> */
	private static function scripts(): array {
		$handles = [ 'gather-grove-booking-core' ];
		if ( class_exists( \GatherGrove\Core\Player\Assets::class ) ) {
			\GatherGrove\Core\Player\Assets::register();
			$handles[] = \GatherGrove\Core\Player\Assets::HANDLE;
		}
		return $handles;
	}

	/** @return list<string> */
	private static function styles(): array {
		return [ 'gather-grove-booking' ];
	}
}
