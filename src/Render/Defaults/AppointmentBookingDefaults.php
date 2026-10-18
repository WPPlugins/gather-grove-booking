<?php
/**
 * AppointmentBookingDefaults — the settings AppointmentBookingRenderer renders with when nothing overrides
 * them: the AppointmentBookingWidget control defaults, captured from Elementor so a shortcode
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

final class AppointmentBookingDefaults {

	/**
	 * @return array<string, mixed>
	 */
	public static function get(): array {
		return [
			'render_mode'                  => 'modal',
			'service_source'               => 'pinned',
			'service_id'                   => '',
			'picker_source'                => null,
			'picker_handpicked_ids'        => null,
			'date_view'                    => 'strip',
			'calendar_mobile_fallback'     => null,
			'calendar_layout'              => null,
			'days_ahead'                   => 14,
			'show_service_title'           => 'yes',
			'show_service_description'     => 'yes',
			'show_price'                   => 'yes',
			'show_duration'                => 'yes',
			'show_promo_code'              => 'yes',
			'offer_bundle_purchase'        => 'yes',
			'show_household_selector'      => 'yes',
			'modal_button_label'           => '',
			'book_button_label'            => '',
			'gg_palette'                   => 'inherit',
			'gg_editor_preview_source'     => 'sample',
			'gg_editor_preview_state'      => 'flow',
			'preview_date_picker'          => 'match',
			'gg_preview_interactive_state' => '',
		];
	}
}
