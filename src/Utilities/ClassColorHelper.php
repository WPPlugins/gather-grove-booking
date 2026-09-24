<?php
/**
 * Resolves the display color for a ggrove_class post.
 *
 * Resolution order:
 *   1. gg_class_color meta is set and is not the sentinel value 'inherit' → use it
 *   2. First ggrove_class_category term has gg_category_color set → use it
 *   3. Hardcoded plugin default → #5c7a5c
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Utilities;

defined( 'ABSPATH' ) || exit;

final class ClassColorHelper {

	public const DEFAULT_COLOR = '#5c7a5c';

	/**
	 * The curated palette offered in admin color pickers.
	 * Earth-toned, studio-appropriate. Used by both the category and
	 * class meta box JS palettes.
	 *
	 * @return string[]
	 */
	public static function palette(): array {
		return [
			'#5c7a5c', // Forest green (plugin default)
			'#3d5c3d', // Deep forest
			'#8EB18C', // Sage
			'#c4a484', // Warm sand
			'#a0785a', // Terracotta
			'#7a5c44', // Bark brown
			'#6b8fa6', // Slate blue
			'#4a6b7a', // Deep slate
			'#9b7eb8', // Lavender
			'#c4956a', // Amber
			'#d4891a', // Saffron
			'#5c7a6b', // Teal moss
		];
	}

	/**
	 * Resolves the final display color for a class.
	 *
	 * @param int $class_id  ggrove_class post ID.
	 * @return string  Sanitized hex color, always non-empty.
	 */
	public static function resolve( int $class_id ): string {
		// 1. Class-level override (anything except the sentinel 'inherit').
		$class_color = (string) get_post_meta( $class_id, 'gg_class_color', true );
		if ( '' !== $class_color && 'inherit' !== $class_color ) {
			$sanitized = sanitize_hex_color( $class_color );
			if ( $sanitized ) {
				return $sanitized;
			}
		}

		// 2. Category color.
		// Cache-backed read (RowCachePrimer warms it per result set) — the
		// old per-call term read was one query per row on every list surface.
		$terms = ClassTerms::get( $class_id, 'ggrove_class_category' );
		if ( ! empty( $terms ) ) {
			$cat_color = (string) get_term_meta( $terms[0]->term_id, 'gg_category_color', true );
			$sanitized = sanitize_hex_color( $cat_color );
			if ( $sanitized ) {
				return $sanitized;
			}
		}

		// 3. Plugin default.
		return self::DEFAULT_COLOR;
	}

	/**
	 * Resolves the display colour for a ggrove_class_category term.
	 *
	 * Used by the Package Shop "Valid for" pills so a category-targeted package
	 * shows the same vivid, branded pill a specific-class-targeted one does
	 * (categories auto-assign a colour on creation via ClassCategoryColorMeta).
	 * Falls back to the plugin default when the term has no colour set.
	 *
	 * @param int $term_id ggrove_class_category term ID.
	 * @return string Sanitized hex colour, always non-empty.
	 */
	public static function resolve_category( int $term_id ): string {
		$cat_color = (string) get_term_meta( $term_id, 'gg_category_color', true );
		$sanitized = sanitize_hex_color( $cat_color );
		return $sanitized ?: self::DEFAULT_COLOR;
	}

	/**
	 * Legible text colour (black or white) for a given background hex, using a
	 * perceived-luminance threshold (ITU-R BT.601). Keeps class-coloured chips
	 * readable across the full palette. Mirrors the admin badge contrast logic
	 * (rule 134) so studios get the same treatment front and back.
	 *
	 * @param string $hex Background colour (3- or 6-digit hex, with or without '#').
	 * @return string '#000000' or '#ffffff'.
	 */
	public static function contrast_text( string $hex ): string {
		$hex = ltrim( $hex, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		if ( 6 !== strlen( $hex ) || ! ctype_xdigit( $hex ) ) {
			return '#ffffff';
		}
		$r    = hexdec( substr( $hex, 0, 2 ) );
		$g    = hexdec( substr( $hex, 2, 2 ) );
		$b    = hexdec( substr( $hex, 4, 2 ) );
		$luma = ( 0.299 * $r + 0.587 * $g + 0.114 * $b );
		return $luma > 140 ? '#000000' : '#ffffff';
	}
}
