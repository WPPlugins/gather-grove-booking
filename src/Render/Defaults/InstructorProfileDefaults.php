<?php
/**
 * InstructorProfileDefaults — the settings InstructorProfileRenderer renders with when nothing overrides
 * them: the InstructorProfileWidget control defaults, captured from Elementor so a shortcode
 * placement looks exactly like a freshly dropped widget (works without
 * Elementor, 1.252.0).
 *
 * Generated — do not hand-edit values; regenerate with bin/gen-render-defaults.py
 * (from bin/elementor-parity-snapshot.php's defaults.json) when a widget
 * control default changes.
 * Translatable defaults stay translatable (wrapped in __() here).
 *
 * @package GatherGrove\Booking\Render\Defaults
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Render\Defaults;

defined( 'ABSPATH' ) || exit;

final class InstructorProfileDefaults {

	/**
	 * @return array<string, mixed>
	 */
	public static function get(): array {
		return [
			'instructor_source'            => 'manual',
			'instructor_id'                => '0',
			'show_name'                    => 'yes',
			'show_specialties'             => 'yes',
			'show_photo'                   => 'yes',
			'show_bio'                     => 'yes',
			'show_video'                   => 'yes',
			'show_links'                   => 'yes',
			'show_upcoming_classes'        => 'yes',
			'upcoming_classes_limit'       => 3,
			'show_button'                  => 'yes',
			'view_schedule_text'           => esc_html__( 'View Full Schedule', 'gather-grove-booking' ),
			'gg_palette'                   => 'inherit',
			'use_custom_schedule_url'      => '',
			'schedule_page_url'            => null,
			'gg_editor_preview_source'     => 'sample',
			'gg_editor_preview_state'      => 'profile',
			'gg_preview_interactive_state' => '',
		];
	}
}
