<?php
/**
 * ScheduleDefaults — the settings ScheduleRenderer renders with when nothing overrides
 * them: the ScheduleWidget control defaults, captured from Elementor so a shortcode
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

final class ScheduleDefaults {

	/**
	 * @return array<string, mixed>
	 */
	public static function get(): array {
		return [
			'view_mode'                    => 'card',
			'mobile_calendar_view'         => null,
			'calendar_show_all_day'        => null,
			'classes_per_page'             => 10,
			'gg_palette'                   => 'inherit',
			'show_filter_bar'              => 'yes',
			'filter_by_category'           => 'yes',
			'filter_by_instructor'         => 'yes',
			'filter_by_location'           => 'yes',
			'filter_by_room'               => '',
			'show_type_filter'             => '',
			'show_level_filter'            => '',
			'show_search_filter'           => '',
			'search_placeholder'           => null,
			'preselect_category'           => '',
			'show_date_filter'             => 'yes',
			'date_filter_style'            => 'buttons',
			'default_date_range'           => 'all',
			'default_type_id'              => '',
			'default_category_id'          => '',
			'default_level_id'             => '',
			'default_instructor_id'        => '',
			'default_location_id'          => '',
			'show_past_sessions'           => '',
			'show_cancelled'               => '',
			'show_class_image'             => '',
			'class_image_source'           => null,
			'show_badges'                  => 'yes',
			'show_date'                    => 'yes',
			'show_time'                    => 'yes',
			'show_duration'                => 'yes',
			'show_instructor'              => 'yes',
			'show_location'                => 'yes',
			'show_room'                    => '',
			'show_price'                   => 'yes',
			'show_capacity'                => 'yes',
			'show_description'             => 'yes',
			'collapse_courses'             => '',
			'show_course_badge'            => 'yes',
			'course_badge_text'            => __( 'Course', 'gather-grove-booking' ),
			'show_session_count'           => 'yes',
			'enroll_button_text'           => __( 'Enroll', 'gather-grove-booking' ),
			'book_button_text'             => esc_html__( 'Book Now', 'gather-grove-booking' ),
			'full_button_text'             => esc_html__( 'Join Waitlist', 'gather-grove-booking' ),
			'book_button_behavior'         => 'modal',
			'no_classes_text'              => sprintf( /* translators: %s: plural class label */ esc_html__( 'No %s scheduled. Check back soon.', 'gather-grove-booking' ), mb_strtolower( \GatherGrove\Booking\Utilities\LabelHelper::class_plural() ) ),
			'use_custom_booking_url'       => '',
			'booking_page_url'             => null,
			'gg_editor_preview_source'     => 'sample',
			'gg_editor_preview_state'      => 'dropin',
			'gg_preview_surface'           => 'auto',
			'gg_editor_show_hint'          => '',
			'gg_preview_interactive_state' => '',
		];
	}
}
