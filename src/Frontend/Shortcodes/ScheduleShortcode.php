<?php
/**
 * [gather_grove_schedule] — the class schedule (cards, list or calendar) on
 * any page, without Elementor. Same body as the Class Schedule widget
 * (Render\ScheduleRenderer).
 *
 *     [gather_grove_schedule]
 *     [gather_grove_schedule view="calendar"]
 *     [gather_grove_schedule view="list" range="week" category="yoga" per_page="20"]
 *
 * @package GatherGrove\Booking\Frontend\Shortcodes
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Frontend\Shortcodes;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Render\ScheduleRenderer;
use GatherGrove\Booking\Utilities\ClassMedia;

final class ScheduleShortcode {

	use RendersWidgetShortcode;

	public const TAG = 'gather_grove_schedule';

	/**
	 * @return array<string, array<string, mixed>>
	 */
	public static function attributes(): array {
		$yes = static fn( string $setting, string $label, bool $default, string $group ): array => [
			'type'    => 'bool',
			'default' => $default,
			'label'   => $label,
			'setting' => $setting,
			'group'   => $group,
		];
		$layout  = __( 'Layout', 'gather-grove-booking' );
		$filters = __( 'Filters', 'gather-grove-booking' );
		$show    = __( 'What each class shows', 'gather-grove-booking' );
		$words   = __( 'Wording', 'gather-grove-booking' );

		return [
			'view'               => [
				'type'    => 'select',
				'default' => 'card',
				'label'   => __( 'View', 'gather-grove-booking' ),
				'options' => [
					'card'     => __( 'Cards', 'gather-grove-booking' ),
					'list'     => __( 'List', 'gather-grove-booking' ),
					'calendar' => __( 'Calendar', 'gather-grove-booking' ),
				],
				'setting' => 'view_mode',
				'group'   => $layout,
			],
			'mobile_calendar'    => [
				'type'        => 'select',
				'default'     => 'listWeek',
				'label'       => __( 'Calendar on phones', 'gather-grove-booking' ),
				'description' => __( 'Calendar view only.', 'gather-grove-booking' ),
				'options'     => [
					'listWeek'     => __( 'List', 'gather-grove-booking' ),
					'timeGridWeek' => __( 'Week', 'gather-grove-booking' ),
					'dayGridMonth' => __( 'Month', 'gather-grove-booking' ),
				],
				'setting'     => 'mobile_calendar_view',
				'group'       => $layout,
			],
			'per_page'           => [
				'type'    => 'int',
				'default' => 10,
				'label'   => __( 'Classes per page', 'gather-grove-booking' ),
				'setting' => 'classes_per_page',
				'group'   => $layout,
			],
			'filters'            => $yes( 'show_filter_bar', __( 'Show the filter bar', 'gather-grove-booking' ), true, $filters ),
			'filter_category'    => $yes( 'filter_by_category', __( 'Filter by category', 'gather-grove-booking' ), true, $filters ),
			'filter_instructor'  => $yes( 'filter_by_instructor', __( 'Filter by instructor', 'gather-grove-booking' ), true, $filters ),
			'filter_location'    => $yes( 'filter_by_location', __( 'Filter by location', 'gather-grove-booking' ), true, $filters ),
			'filter_room'        => $yes( 'filter_by_room', __( 'Filter by room', 'gather-grove-booking' ), false, $filters ),
			'filter_type'        => $yes( 'show_type_filter', __( 'Filter by type', 'gather-grove-booking' ), false, $filters ),
			'filter_level'       => $yes( 'show_level_filter', __( 'Filter by level', 'gather-grove-booking' ), false, $filters ),
			'search'             => $yes( 'show_search_filter', __( 'Search box', 'gather-grove-booking' ), false, $filters ),
			'date_filter'        => $yes( 'show_date_filter', __( 'Date filter', 'gather-grove-booking' ), true, $filters ),
			'date_filter_style'  => [
				'type'    => 'select',
				'default' => 'buttons',
				'label'   => __( 'Date filter style', 'gather-grove-booking' ),
				'options' => [
					'buttons'    => __( 'Quick buttons (Today / Week / Month)', 'gather-grove-booking' ),
					'datepicker' => __( 'Date picker', 'gather-grove-booking' ),
					'both'       => __( 'Both', 'gather-grove-booking' ),
				],
				'group'   => $filters,
			],
			'range'              => [
				'type'    => 'select',
				'default' => 'all',
				'label'   => __( 'Show at first', 'gather-grove-booking' ),
				'options' => [
					'all'   => __( 'All upcoming', 'gather-grove-booking' ),
					'today' => __( 'Today', 'gather-grove-booking' ),
					'week'  => __( 'This week', 'gather-grove-booking' ),
					'month' => __( 'This month', 'gather-grove-booking' ),
				],
				'setting' => 'default_date_range',
				'group'   => $filters,
			],
			'category'           => [
				'type'        => 'id',
				'default'     => '',
				'label'       => __( 'Only this category', 'gather-grove-booking' ),
				'description' => __( 'A category slug or id.', 'gather-grove-booking' ),
				'source'      => 'ggrove_class_category',
				'setting'     => 'default_category_id',
				'group'       => $filters,
			],
			'type'               => [
				'type'    => 'id',
				'default' => '',
				'label'   => __( 'Only this type', 'gather-grove-booking' ),
				'source'  => 'ggrove_class_type',
				'setting' => 'default_type_id',
				'group'   => $filters,
			],
			'level'              => [
				'type'    => 'id',
				'default' => '',
				'label'   => __( 'Only this level', 'gather-grove-booking' ),
				'source'  => 'ggrove_class_level',
				'setting' => 'default_level_id',
				'group'   => $filters,
			],
			'instructor'         => [
				'type'    => 'id',
				'default' => '',
				'label'   => __( 'Only this instructor', 'gather-grove-booking' ),
				'source'  => 'ggrove_instructor',
				'setting' => 'default_instructor_id',
				'group'   => $filters,
			],
			'location'           => [
				'type'    => 'id',
				'default' => '',
				'label'   => __( 'Only this location', 'gather-grove-booking' ),
				'source'  => 'ggrove_location',
				'setting' => 'default_location_id',
				'group'   => $filters,
			],
			'show_past'          => $yes( 'show_past_sessions', __( 'Include past classes', 'gather-grove-booking' ), false, $show ),
			'show_cancelled'     => $yes( 'show_cancelled', __( 'Include cancelled classes', 'gather-grove-booking' ), false, $show ),
			'show_image'         => $yes( 'show_class_image', __( 'Image', 'gather-grove-booking' ), false, $show ),
			'image_source'       => [
				'type'    => 'select',
				'default' => ClassMedia::SOURCE_FEATURED,
				'label'   => __( 'Which image', 'gather-grove-booking' ),
				'options' => ClassMedia::source_options(),
				'setting' => 'class_image_source',
				'group'   => $show,
			],
			'show_badges'        => $yes( 'show_badges', __( 'Badges', 'gather-grove-booking' ), true, $show ),
			'show_date'          => $yes( 'show_date', __( 'Date', 'gather-grove-booking' ), true, $show ),
			'show_time'          => $yes( 'show_time', __( 'Time', 'gather-grove-booking' ), true, $show ),
			'show_duration'      => $yes( 'show_duration', __( 'Duration', 'gather-grove-booking' ), true, $show ),
			'show_instructor'    => $yes( 'show_instructor', __( 'Instructor', 'gather-grove-booking' ), true, $show ),
			'show_location'      => $yes( 'show_location', __( 'Location', 'gather-grove-booking' ), true, $show ),
			'show_room'          => $yes( 'show_room', __( 'Room', 'gather-grove-booking' ), false, $show ),
			'show_price'         => $yes( 'show_price', __( 'Price', 'gather-grove-booking' ), true, $show ),
			'show_capacity'      => $yes( 'show_capacity', __( 'Spots left', 'gather-grove-booking' ), true, $show ),
			'show_description'   => $yes( 'show_description', __( 'Description', 'gather-grove-booking' ), true, $show ),
			'collapse_courses'   => $yes( 'collapse_courses', __( 'Show a course once, not every session', 'gather-grove-booking' ), false, $show ),
			'book_text'          => [
				'type'    => 'text',
				'default' => __( 'Book Now', 'gather-grove-booking' ),
				'label'   => __( 'Book button', 'gather-grove-booking' ),
				'setting' => 'book_button_text',
				'group'   => $words,
			],
			'waitlist_text'      => [
				'type'    => 'text',
				'default' => __( 'Join Waitlist', 'gather-grove-booking' ),
				'label'   => __( 'Button when full', 'gather-grove-booking' ),
				'setting' => 'full_button_text',
				'group'   => $words,
			],
			'enroll_text'        => [
				'type'    => 'text',
				'default' => __( 'Enroll', 'gather-grove-booking' ),
				'label'   => __( 'Course button', 'gather-grove-booking' ),
				'setting' => 'enroll_button_text',
				'group'   => $words,
			],
			'empty_text'         => [
				'type'    => 'text',
				'default' => '',
				'label'   => __( 'When nothing is scheduled', 'gather-grove-booking' ),
				'setting' => 'no_classes_text',
				'group'   => $words,
			],
			'book_opens'         => [
				'type'    => 'select',
				'default' => 'modal',
				'label'   => __( 'Book button opens', 'gather-grove-booking' ),
				'options' => [
					'modal'    => __( 'The booking popup', 'gather-grove-booking' ),
					'navigate' => __( 'The booking page', 'gather-grove-booking' ),
				],
				'setting' => 'book_button_behavior',
				'group'   => $words,
			],
			'booking_page'       => [
				'type'        => 'url',
				'default'     => '',
				'label'       => __( 'Booking page', 'gather-grove-booking' ),
				'description' => __( 'Leave empty to use the Booking page from Settings.', 'gather-grove-booking' ),
				'setting'     => 'booking_page_url',
				'enable'      => 'use_custom_booking_url',
				'group'       => $words,
			],
		] + ShortcodeAttributes::palette_attribute();
	}

	/** @return class-string */
	private static function renderer(): string {
		return ScheduleRenderer::class;
	}

	/** @return list<string> */
	private static function scripts(): array {
		return [ 'gather-grove-booking-core' ];
	}

	/** @return list<string> */
	private static function styles(): array {
		return [ 'gather-grove-booking' ];
	}
}
