<?php
/**
 * ShortcodeAttributes — one attribute schema per shortcode, read three ways.
 *
 * Every Booking shortcode declares a static `attributes()` schema: an ordered
 * map of attribute name => {
 *     type:        'text' | 'textarea' | 'select' | 'bool' | 'int' | 'ids' | 'url'
 *                  | 'id' (a post or term, by id or slug — see `source`)
 *     default:     the value the shortcode behaves as when the attribute is
 *                  left out (the matching Elementor widget's default)
 *     label:       studio wording for the attribute (translated)
 *     description: optional one-line help (translated)
 *     options:     select only — value => translated label
 *     setting:     the renderer setting key the value lands on (defaults to
 *                  the attribute name)
 *     source:      optional — for an id attribute, the post type or taxonomy
 *                  its ids come from (lets a builder offer a dropdown)
 *     group:       optional — the panel a builder files it under
 * }
 *
 * The same schema (1) parses and sanitises what a studio typed, (2) maps it
 * onto the renderer's settings, and (3) is enumerable as-is by
 * {@see \GatherGrove\Booking\Frontend\Shortcodes::schema()} — the input a page
 * builder mapping layer (e.g. a WPBakery vc_map() generator) or the docs page
 * can be built from without re-describing anything.
 *
 * Only CONTENT options are exposed (what shows, which classes, which words) —
 * never style controls; a shortcode follows the studio's Brand settings.
 *
 * @package GatherGrove\Booking\Frontend\Shortcodes
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Frontend\Shortcodes;

defined( 'ABSPATH' ) || exit;

final class ShortcodeAttributes {

	/** Prefix of a shortcode instance id (an Elementor widget id never starts with it). */
	public const ID_PREFIX = 'gs';

	/**
	 * The attribute values a studio typed, sanitised against the schema and
	 * limited to the attributes it actually gave (so everything left out
	 * falls through to the renderer's defaults, unchanged).
	 *
	 * @param array<string, array<string, mixed>> $schema
	 * @param array<string, mixed>|string         $atts   Raw shortcode atts.
	 * @return array<string, mixed>                       attribute => value
	 */
	public static function parse( array $schema, $atts, string $tag = '' ): array {
		$atts = is_array( $atts ) ? $atts : [];
		// shortcode_atts() still runs so `shortcode_atts_{$tag}` filters apply.
		$defaults = [];
		foreach ( $schema as $name => $def ) {
			$defaults[ $name ] = null;
		}
		$given = function_exists( 'shortcode_atts' ) ? shortcode_atts( $defaults, $atts, $tag ) : array_merge( $defaults, array_intersect_key( $atts, $defaults ) );

		$out = [];
		foreach ( $schema as $name => $def ) {
			if ( ! isset( $given[ $name ] ) ) {
				continue;
			}
			$out[ $name ] = self::sanitize( $def, $given[ $name ] );
		}
		return $out;
	}

	/**
	 * Maps parsed attribute values onto renderer settings: switchers become
	 * Elementor's 'yes' / '' and every value lands on its `setting` key.
	 *
	 * @param array<string, array<string, mixed>> $schema
	 * @param array<string, mixed>                $values From {@see parse()}.
	 * @return array<string, mixed>
	 */
	public static function to_settings( array $schema, array $values ): array {
		$settings = [];
		foreach ( $values as $name => $value ) {
			$def = $schema[ $name ] ?? null;
			if ( null === $def ) {
				continue;
			}
			$key  = (string) ( $def['setting'] ?? $name );
			$type = (string) ( $def['type'] ?? 'text' );
			if ( 'bool' === $type ) {
				$value = $value ? 'yes' : '';
			}
			if ( 'url' === $type ) {
				// Elementor's URL control shape; `enable` names the switcher
				// that turns a custom URL on (e.g. use_custom_booking_url).
				if ( ! empty( $def['enable'] ) ) {
					$settings[ (string) $def['enable'] ] = '' !== $value ? 'yes' : '';
				}
				$value = [
					'url'         => (string) $value,
					'is_external' => '',
					'nofollow'    => '',
				];
			}
			$settings[ $key ] = $value;
		}
		return $settings;
	}

	/**
	 * One sanitised value.
	 *
	 * @param array<string, mixed> $def
	 * @param mixed                $raw
	 * @return mixed
	 */
	public static function sanitize( array $def, $raw ) {
		$type = (string) ( $def['type'] ?? 'text' );
		$raw  = is_scalar( $raw ) ? (string) $raw : '';
		switch ( $type ) {
			case 'bool':
				return in_array( strtolower( trim( $raw ) ), [ '1', 'yes', 'true', 'on' ], true );
			case 'int':
				return (int) $raw;
			case 'ids':
				$ids = array_filter( array_map( 'absint', preg_split( '/[\s,]+/', $raw ) ?: [] ) );
				return array_values( array_unique( $ids ) );
			case 'select':
				// Option values keep their case ('listWeek'); match exactly,
				// then case-insensitively, else fall back to the default.
				$value = trim( $raw );
				foreach ( array_keys( (array) ( $def['options'] ?? [] ) ) as $option ) {
					if ( (string) $option === $value || 0 === strcasecmp( (string) $option, $value ) ) {
						return (string) $option;
					}
				}
				return (string) ( $def['default'] ?? '' );
			case 'url':
				return esc_url_raw( trim( $raw ) );
			case 'id':
				return self::resolve_id( $raw, (string) ( $def['source'] ?? '' ) );
			case 'textarea':
				return sanitize_textarea_field( $raw );
			default:
				return sanitize_text_field( $raw );
		}
	}

	/**
	 * A post or term id from an id or a slug. `$source` is a taxonomy or a
	 * post type; 0 when nothing matches.
	 */
	public static function resolve_id( string $raw, string $source ): int {
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return 0;
		}
		if ( ctype_digit( $raw ) ) {
			return (int) $raw;
		}
		if ( '' !== $source && taxonomy_exists( $source ) ) {
			$term = get_term_by( 'slug', sanitize_title( $raw ), $source );
			return $term instanceof \WP_Term ? (int) $term->term_id : 0;
		}
		if ( '' !== $source && post_type_exists( $source ) ) {
			$post = get_page_by_path( sanitize_title( $raw ), OBJECT, $source );
			return $post instanceof \WP_Post ? (int) $post->ID : 0;
		}
		return 0;
	}

	/**
	 * A stable id for one placed shortcode — the same tag with the same
	 * attributes always gets the same id, so a REST fragment can find the
	 * placement again in the page's content (the shortcode counterpart of an
	 * Elementor widget id).
	 *
	 * @param array<string, mixed>|string $atts Raw shortcode atts.
	 */
	public static function instance_id( string $tag, $atts ): string {
		$atts = is_array( $atts ) ? $atts : [];
		ksort( $atts );
		return self::ID_PREFIX . substr( md5( $tag . '|' . (string) wp_json_encode( $atts ) ), 0, 8 );
	}

	/**
	 * Whether an element id names a shortcode placement.
	 */
	public static function is_instance_id( string $id ): bool {
		return 1 === preg_match( '/^' . self::ID_PREFIX . '[0-9a-f]{8}$/', $id );
	}

	/**
	 * Finds a placed shortcode by instance id in a published post's content.
	 *
	 * @param list<string> $tags Shortcode tags to look for.
	 * @return array{tag: string, atts: array<string, mixed>}|null
	 */
	public static function find_in_post( int $post_id, string $instance_id, array $tags ): ?array {
		if ( $post_id <= 0 || ! self::is_instance_id( $instance_id ) || 'publish' !== get_post_status( $post_id ) ) {
			return null;
		}
		$content = (string) get_post_field( 'post_content', $post_id );
		if ( '' === $content || false === strpos( $content, '[gather_grove_' ) ) {
			return null;
		}
		preg_match_all( '/' . get_shortcode_regex( $tags ) . '/s', $content, $matches, PREG_SET_ORDER );
		foreach ( $matches as $m ) {
			$tag  = (string) $m[2];
			$atts = shortcode_parse_atts( (string) $m[3] );
			$atts = is_array( $atts ) ? $atts : [];
			if ( self::instance_id( $tag, $atts ) === $instance_id ) {
				return [
					'tag'  => $tag,
					'atts' => $atts,
				];
			}
		}
		return null;
	}

	/**
	 * A yes/no attribute whose default is the renderer's own.
	 *
	 * @param array<string, mixed> $defaults The renderer defaults().
	 * @return array<string, mixed>
	 */
	public static function flag( string $setting, string $label, array $defaults, string $group = '' ): array {
		return [
			'type'    => 'bool',
			'default' => 'yes' === ( $defaults[ $setting ] ?? '' ),
			'label'   => $label,
			'setting' => $setting,
			'group'   => $group,
		];
	}

	/**
	 * A wording attribute (text or textarea) whose default is the renderer's own.
	 *
	 * @param array<string, mixed> $defaults The renderer defaults().
	 * @return array<string, mixed>
	 */
	public static function words( string $setting, string $label, array $defaults, string $group = '', string $type = 'text' ): array {
		$default = $defaults[ $setting ] ?? '';
		return [
			'type'    => $type,
			'default' => is_scalar( $default ) ? html_entity_decode( (string) $default, ENT_QUOTES, 'UTF-8' ) : '',
			'label'   => $label,
			'setting' => $setting,
			'group'   => $group,
		];
	}

	/**
	 * Common attributes every widget-backed shortcode takes: colours + width.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function palette_attribute(): array {
		return [
			'palette' => [
				'type'        => 'select',
				'default'     => class_exists( '\\GatherGrove\\Core\\Brand\\Palettes' ) ? (string) \GatherGrove\Core\Brand\Palettes::INHERIT : '',
				'label'       => __( 'Colors', 'gather-grove-booking' ),
				'description' => __( 'Leave empty to follow your Brand settings.', 'gather-grove-booking' ),
				'options'     => self::palette_options(),
				'setting'     => 'gg_palette',
			],
			'align'   => [
				'type'        => 'select',
				'default'     => '',
				'label'       => __( 'Width', 'gather-grove-booking' ),
				'description' => __( 'Wide and full use your theme’s wide / full-width alignment.', 'gather-grove-booking' ),
				'options'     => [
					''     => __( 'Content width', 'gather-grove-booking' ),
					'wide' => __( 'Wide', 'gather-grove-booking' ),
					'full' => __( 'Full width', 'gather-grove-booking' ),
				],
				'setting'     => 'gg_shortcode_align',
			],
		];
	}

	/**
	 * The palette choices the widgets offer, read from core.
	 *
	 * @return array<string, string>
	 */
	private static function palette_options(): array {
		$palettes = '\GatherGrove\Core\Brand\Palettes';
		if ( ! class_exists( $palettes ) ) {
			return [ '' => __( 'Follow Brand settings', 'gather-grove-booking' ) ];
		}
		$options = [
			(string) $palettes::INHERIT    => __( 'Follow Brand settings', 'gather-grove-booking' ),
			(string) $palettes::GG_DEFAULT => __( 'Gather Grove default', 'gather-grove-booking' ),
		];
		foreach ( (array) $palettes::catalog() as $preset ) {
			$options[ (string) $preset['key'] ] = (string) $preset['label'];
		}
		return $options;
	}
}
