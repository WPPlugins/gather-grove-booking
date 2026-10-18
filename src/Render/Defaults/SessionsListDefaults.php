<?php
/**
 * SessionsListDefaults — the settings SessionsListRenderer renders with when nothing overrides
 * them: the SessionsListWidget control defaults, captured from Elementor so a shortcode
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

final class SessionsListDefaults {

	/**
	 * @return array<string, mixed>
	 */
	public static function get(): array {
		return [
			'filter_by'                    => 'auto',
			'filter_class_id'              => null,
			'filter_type_id'               => null,
			'filter_category_id'           => null,
			'filter_level_id'              => null,
			'filter_instructor_id'         => null,
			'filter_location_id'           => null,
			'gg_palette'                   => 'inherit',
			'view_mode'                    => 'list',
			'sessions_limit'               => 10,
			'date_range'                   => 'upcoming',
			'custom_start_date'            => null,
			'show_class_image'             => '',
			'class_image_source'           => null,
			'show_badges'                  => 'yes',
			'show_class_name'              => 'yes',
			'show_date'                    => 'yes',
			'show_time'                    => 'yes',
			'show_duration'                => 'yes',
			'show_instructor'              => 'yes',
			'show_instructor_image'        => '',
			'show_location'                => 'yes',
			'show_room'                    => '',
			'show_price'                   => 'yes',
			'show_capacity'                => 'yes',
			'show_description'             => '',
			'show_cancelled'               => '',
			'book_button_behavior'         => 'modal',
			'use_custom_booking_url'       => '',
			'booking_page_url'             => null,
			'book_button_text'             => esc_html__( 'Book Now', 'gather-grove-booking' ),
			'full_button_text'             => esc_html__( 'Join Waitlist', 'gather-grove-booking' ),
			'no_sessions_text'             => esc_html__( 'No upcoming sessions.', 'gather-grove-booking' ),
			'gg_editor_preview_source'     => 'sample',
			'gg_editor_preview_state'      => 'default',
			'gg_preview_interactive_state' => '',
		];
	}
}
