<?php
/**
 * ServicesShowcaseDefaults — the settings ServicesShowcaseRenderer renders with when nothing overrides
 * them: the ServicesShowcaseWidget control defaults, captured from Elementor so a shortcode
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

final class ServicesShowcaseDefaults {

	/**
	 * @return array<string, mixed>
	 */
	public static function get(): array {
		return [
			'display_mode'                 => 'grid',
			'source'                       => 'all',
			'handpicked_ids'               => null,
			'limit'                        => 12,
			'list_image_position'          => null,
			'single_service_shortcut'      => 'yes',
			'show_image'                   => 'yes',
			'show_duration'                => 'yes',
			'show_price'                   => 'yes',
			'show_deposit'                 => 'yes',
			'show_description'             => 'yes',
			'description_length'           => 120,
			'cta_label'                    => '',
			'on_click'                     => 'modal',
			'empty_state'                  => esc_html__( 'No services available right now. Please check back soon.', 'gather-grove-booking' ),
			'gg_palette'                   => 'inherit',
			'gg_editor_preview_source'     => 'sample',
			'gg_editor_preview_state'      => 'auto',
			'gg_preview_interactive_state' => '',
		];
	}
}
