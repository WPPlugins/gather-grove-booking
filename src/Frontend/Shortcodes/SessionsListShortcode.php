<?php
/**
 * [gather_grove_sessions] — a short list (or cards) of upcoming sessions for
 * one class, category, type, level, instructor or location, on any page,
 * without Elementor. Same body as the Sessions List widget
 * (Render\SessionsListRenderer). On a class, instructor or location page it
 * picks that page's sessions by itself; anywhere else it lists every session.
 *
 *     [gather_grove_sessions class="morning-flow" limit="5"]
 *     [gather_grove_sessions instructor="juno-wildriver" view="card"]
 *
 * @package GatherGrove\Booking\Frontend\Shortcodes
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Frontend\Shortcodes;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Render\SessionsListRenderer;

final class SessionsListShortcode {

	use RendersWidgetShortcode;

	public const TAG = 'gather_grove_sessions';

	/** attribute => [ setting, source, filter_by value ] */
	private const FILTERS = [
		'class'      => [ 'filter_class_id', 'ggrove_class', 'class' ],
		'type'       => [ 'filter_type_id', 'ggrove_class_type', 'type' ],
		'category'   => [ 'filter_category_id', 'ggrove_class_category', 'category' ],
		'level'      => [ 'filter_level_id', 'ggrove_class_level', 'level' ],
		'instructor' => [ 'filter_instructor_id', 'ggrove_instructor', 'instructor' ],
		'location'   => [ 'filter_location_id', 'ggrove_location', 'location' ],
	];

	/**
	 * @return array<string, array<string, mixed>>
	 */
	public static function attributes(): array {
		$d     = SessionsListRenderer::defaults();
		$which = __( 'Which sessions', 'gather-grove-booking' );
		$parts = __( 'What each session shows', 'gather-grove-booking' );
		$words = __( 'Wording', 'gather-grove-booking' );

		$attrs = [
			'view'  => [
				'type'    => 'select',
				'default' => 'list',
				'label'   => __( 'View', 'gather-grove-booking' ),
				'options' => [
					'list' => __( 'List', 'gather-grove-booking' ),
					'card' => __( 'Cards', 'gather-grove-booking' ),
				],
				'setting' => 'view_mode',
				'group'   => $which,
			],
			'limit' => [
				'type'    => 'int',
				'default' => (int) ( $d['sessions_limit'] ?? 10 ),
				'label'   => __( 'How many', 'gather-grove-booking' ),
				'setting' => 'sessions_limit',
				'group'   => $which,
			],
			'range' => [
				'type'    => 'select',
				'default' => 'upcoming',
				'label'   => __( 'When', 'gather-grove-booking' ),
				'options' => [
					'upcoming' => __( 'All upcoming', 'gather-grove-booking' ),
					'today'    => __( 'Today', 'gather-grove-booking' ),
					'week'     => __( 'This week', 'gather-grove-booking' ),
					'month'    => __( 'This month', 'gather-grove-booking' ),
				],
				'setting' => 'date_range',
				'group'   => $which,
			],
		];
		$labels = [
			'class'      => __( 'Only this class', 'gather-grove-booking' ),
			'type'       => __( 'Only this type', 'gather-grove-booking' ),
			'category'   => __( 'Only this category', 'gather-grove-booking' ),
			'level'      => __( 'Only this level', 'gather-grove-booking' ),
			'instructor' => __( 'Only this instructor', 'gather-grove-booking' ),
			'location'   => __( 'Only this location', 'gather-grove-booking' ),
		];
		foreach ( self::FILTERS as $name => [ $setting, $source ] ) {
			$attrs[ $name ] = [
				'type'        => 'id',
				'default'     => '',
				'label'       => $labels[ $name ],
				'description' => __( 'A slug or an id. Name one at most.', 'gather-grove-booking' ),
				'source'      => $source,
				'setting'     => $setting,
				'group'       => $which,
			];
		}

		return $attrs + [
			'show_image'       => ShortcodeAttributes::flag( 'show_class_image', __( 'Image', 'gather-grove-booking' ), $d, $parts ),
			'show_badges'      => ShortcodeAttributes::flag( 'show_badges', __( 'Badges', 'gather-grove-booking' ), $d, $parts ),
			'show_class_name'  => ShortcodeAttributes::flag( 'show_class_name', __( 'Class name', 'gather-grove-booking' ), $d, $parts ),
			'show_date'        => ShortcodeAttributes::flag( 'show_date', __( 'Date', 'gather-grove-booking' ), $d, $parts ),
			'show_time'        => ShortcodeAttributes::flag( 'show_time', __( 'Time', 'gather-grove-booking' ), $d, $parts ),
			'show_duration'    => ShortcodeAttributes::flag( 'show_duration', __( 'Duration', 'gather-grove-booking' ), $d, $parts ),
			'show_instructor'  => ShortcodeAttributes::flag( 'show_instructor', __( 'Instructor', 'gather-grove-booking' ), $d, $parts ),
			'show_location'    => ShortcodeAttributes::flag( 'show_location', __( 'Location', 'gather-grove-booking' ), $d, $parts ),
			'show_room'        => ShortcodeAttributes::flag( 'show_room', __( 'Room', 'gather-grove-booking' ), $d, $parts ),
			'show_price'       => ShortcodeAttributes::flag( 'show_price', __( 'Price', 'gather-grove-booking' ), $d, $parts ),
			'show_capacity'    => ShortcodeAttributes::flag( 'show_capacity', __( 'Spots left', 'gather-grove-booking' ), $d, $parts ),
			'show_description' => ShortcodeAttributes::flag( 'show_description', __( 'Description', 'gather-grove-booking' ), $d, $parts ),
			'show_cancelled'   => ShortcodeAttributes::flag( 'show_cancelled', __( 'Include cancelled sessions', 'gather-grove-booking' ), $d, $parts ),
			'book_text'        => ShortcodeAttributes::words( 'book_button_text', __( 'Book button', 'gather-grove-booking' ), $d, $words ),
			'waitlist_text'    => ShortcodeAttributes::words( 'full_button_text', __( 'Button when full', 'gather-grove-booking' ), $d, $words ),
			'empty_text'       => ShortcodeAttributes::words( 'no_sessions_text', __( 'When there are none', 'gather-grove-booking' ), $d, $words ),
			'book_opens'       => [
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
		] + ShortcodeAttributes::palette_attribute();
	}

	/**
	 * Naming a class / instructor / … picks the matching filter.
	 *
	 * @param array<string, mixed> $settings
	 * @param array<string, mixed> $atts
	 * @return array<string, mixed>
	 */
	protected static function prepare_settings( array $settings, array $atts ): array {
		foreach ( self::FILTERS as [ $setting, , $filter_by ] ) {
			if ( ! empty( $settings[ $setting ] ) ) {
				$settings['filter_by'] = $filter_by;
				return $settings;
			}
		}
		// Nothing named: follow a class / instructor / location page, and
		// list every session anywhere else (rather than the widget's
		// "pick a filter" hint).
		if ( ! is_singular( [ 'ggrove_class', 'ggrove_instructor', 'ggrove_location' ] ) ) {
			$settings['filter_by'] = 'all';
		}
		return $settings;
	}

	/** @return class-string */
	private static function renderer(): string {
		return SessionsListRenderer::class;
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
