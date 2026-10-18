<?php
/**
 * RendersWidgetShortcode — the one render path every widget-backed shortcode
 * shares (works without Elementor, 1.252.0).
 *
 * A shortcode class declares:
 *
 *     public const TAG = 'gather_grove_…';
 *     public static function attributes(): array   // the schema
 *     private static function renderer(): string    // the Render\…Renderer class
 *     private static function scripts(): array      // the widget's get_script_depends()
 *     private static function styles(): array      // the widget's get_style_depends()
 *
 * and this trait parses the attributes against the schema, maps them onto the
 * renderer settings, enqueues the same handles the Elementor widget declares,
 * and renders inside a `.gg-booking-<x>` root (the stable wrapper the
 * stylesheet keys on when there is no `.elementor-widget-gg_*` around it).
 *
 * @package GatherGrove\Booking\Frontend\Shortcodes
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Frontend\Shortcodes;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Frontend\Assets;

trait RendersWidgetShortcode {

	/**
	 * add_shortcode() callback.
	 *
	 * @param array<string, mixed>|string $atts
	 */
	public static function render_shortcode( $atts = [], $content = null, string $tag = '' ): string {
		$atts     = is_array( $atts ) ? $atts : [];
		$schema   = static::attributes();
		$settings = ShortcodeAttributes::to_settings( $schema, ShortcodeAttributes::parse( $schema, $atts, static::TAG ) );
		$settings = static::prepare_settings( $settings, $atts );

		Assets::enqueue( static::scripts(), static::styles() );

		$renderer = static::renderer();
		$html     = $renderer::render_to_string( $settings, ShortcodeAttributes::instance_id( static::TAG, $atts ) );

		$align = (string) ( $settings['gg_shortcode_align'] ?? '' );
		$class = static::wrapper_class() . ( in_array( $align, [ 'wide', 'full' ], true ) ? ' align' . $align : '' );

		return '<div class="' . esc_attr( $class ) . '">' . $html . static::extra_html( $atts ) . '</div>';
	}

	/**
	 * Markup a shortcode adds after its renderer's (e.g. a hidden popup host
	 * the Elementor page would hold as a second widget). Default: none.
	 *
	 * @param array<string, mixed> $atts Raw attributes.
	 */
	protected static function extra_html( array $atts ): string {
		return '';
	}

	/**
	 * The stable root class, e.g. `gg-booking-schedule-shortcode gg-booking-sc`.
	 * `.gg-booking-sc` is the class the stylesheet's widget-scoped rules also
	 * match (alongside `.elementor-widget-gg_*`).
	 */
	public static function wrapper_class(): string {
		$name = str_replace( [ 'gather_grove_', '_' ], [ '', '-' ], static::TAG );
		// Where the tag is shorter than the widget it mirrors, the root class
		// keeps the widget's name so the shared CSS rules match.
		$name = [
			'sessions'   => 'sessions-list',
			'instructor' => 'instructor-profile',
		][ $name ] ?? $name;
		return 'gg-booking-sc gg-booking-sc--' . $name;
	}

	/**
	 * Hook for a shortcode that needs to adjust its settings after mapping
	 * (resolve a slug to an id, …). Default: unchanged.
	 *
	 * @param array<string, mixed> $settings
	 * @param array<string, mixed> $atts     Raw attributes.
	 * @return array<string, mixed>
	 */
	protected static function prepare_settings( array $settings, array $atts ): array {
		return $settings;
	}
}
