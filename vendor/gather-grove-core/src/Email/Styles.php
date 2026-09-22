<?php
/**
 * Canonical transactional-email style bag + resolver.
 *
 * @package GatherGrove\Core
 */

declare(strict_types=1);

namespace GatherGrove\Core\Email;

defined( 'ABSPATH' ) || exit;

/**
 * The shared style contract for Gather Grove transactional emails (the
 * "StyleBridge pattern applied to email"). Booking's `EmailSettings` is the
 * studio-facing WRITER of the {@see OPTION} option; core owns the canonical
 * {@see DEFAULTS} (so every plugin's email chrome matches) and the pure
 * {@see resolve()} merge that simple consumers (e.g. Forms) use to read the
 * same option a Booking studio already styled.
 *
 * (`auto_color`/`auto_font`), Elementor globals, the runtime studio logo URL —
 * stays in Booking's `EmailSettings::get_styles()` adapter, which layers those
 * on top of this clean tier. Colours are flat hex (email clients can't resolve
 * CSS custom properties).
 */
final class Styles {

	/**
	 * The WP option Booking's Brand/Email settings write and every consumer
	 * reads. A flat `key => value` array using the {@see DEFAULTS} keys.
	 */
	public const OPTION = 'gather_grove_email';

	/**
	 * The canonical default style bag — the Gather Grove brand palette in flat
	 * hex (mirrors `tokens/palettes.md` Grove + the email-legible Verdana stack).
	 * `button_border_radius` and `base_font_size` are integers; the rest strings.
	 * A studio that has never customised their email styles renders with these.
	 *
	 * @var array<string, string|int>
	 */
	public const DEFAULTS = array(
		'header_bg_color'      => '#254032',
		'header_text_color'    => '#ffffff',
		'body_bg_color'        => '#fefaf7',
		'card_bg_color'        => '#f5ede0',
		'body_text_color'      => '#2c2a26',
		'link_color'           => '#254032',
		'button_bg_color'      => '#254032',
		'button_text_color'    => '#ffffff',
		'button_border_radius' => 6,
		'font_family'          => 'Verdana, Geneva, sans-serif',
		'base_font_size'       => 15,
		'footer_bg_color'      => '#fefaf7',
		'footer_text_color'    => '#6b675f',
		'footer_text'          => '',
	);

	/**
	 * The default style bag.
	 *
	 * @return array<string, string|int>
	 */
	public static function defaults(): array {
		return self::DEFAULTS;
	}

	/**
	 * Resolves the effective style bag for one of the {@see DEFAULTS} keys.
	 * Per-key precedence: a non-empty `$stored` value wins, else a non-empty
	 * `$brand` value (the caller's brand-inherited / "auto" value), else the
	 * default. Keys outside {@see DEFAULTS} are ignored — the bag shape is fixed
	 * so the wrapper template can rely on every key being present. Integer
	 * defaults are cast to int, the rest to string.
	 *
	 * A simple consumer (Forms) calls `resolve( get_option( Styles::OPTION, array() ) )`
	 * — `$brand` empty, so it's "stored over defaults". Booking's adapter passes
	 * its brand-inherited values as `$brand` to mirror its `override ?: auto`
	 * resolution.
	 *
	 * @param array<string, mixed> $stored The saved option values (subset OK).
	 * @param array<string, mixed> $brand  Optional brand-inherited fallbacks per key.
	 *
	 * @return array<string, string|int>
	 */
	public static function resolve( array $stored, array $brand = array() ): array {
		$out = array();
		foreach ( self::DEFAULTS as $key => $default ) {
			$value = self::pick(
				$stored[ $key ] ?? null,
				$brand[ $key ] ?? null,
				$default
			);
			$out[ $key ] = is_int( $default ) ? (int) $value : (string) $value;
		}
		return $out;
	}

	/**
	 * First of `$stored` / `$brand` that is set and non-empty-string, else
	 * `$default`. A literal `0` (e.g. a zero border-radius) is a real value, so
	 * only `null` and `''` count as "unset".
	 *
	 * @param mixed $stored
	 * @param mixed $brand
	 * @param mixed $default
	 *
	 * @return mixed
	 */
	private static function pick( $stored, $brand, $default ) {
		if ( null !== $stored && '' !== $stored ) {
			return $stored;
		}
		if ( null !== $brand && '' !== $brand ) {
			return $brand;
		}
		return $default;
	}
}
