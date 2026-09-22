<?php
/**
 * Bridge a Gather Grove plugin's UI to the studio's brand palette.
 *
 * @package GatherGrove\Core
 */

declare(strict_types=1);

namespace GatherGrove\Core\Brand;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the studio's brand overrides from the `gather_grove_style` WP
 * option (set in Booking → Settings → Brand) and emits them as inline
 * `:root { --gg-color-*: <value> }` CSS so every Gather Grove plugin
 * on the page feels like a sibling product.
 *
 * This is the canonical implementation (ADR 0001 payload 3). It replaces the
 * three former per-plugin copies in Forms, Notion Sync, and Companion — each
 * consumer now vendors this class and reads it as `GatherGrove\Core\Brand\StyleBridge`.
 *
 * Resolution cascade (highest priority first; canonical 4-tier per
 * `docs/ecosystem-conventions.md` §7):
 *
 *   1. **Booking's `gather_grove_style` option** — this class. Emits
 *      ONLY keys the studio has actually set, so unset values fall
 *      through to the lower tiers cleanly instead of clobbering them.
 *   2. **Elementor global** — `--e-global-color-*` referenced in
 *      `tokens.css`'s `var()` cascade. Picked up automatically when
 *      Elementor is active.
 *   3. **Plugin-shipped GG default** — the hardcoded earth-tones in
 *      each consumer's `tokens.css`.
 *   4. **Inline `var()` fallback** — defense-in-depth; rare.
 */
final class StyleBridge {

	/**
	 * WP option key written by Booking → Settings → Brand. The studio
	 * sets brand colors there; every plugin reads from this same key.
	 */
	private const BOOKING_OPTION = 'gather_grove_style';

	/**
	 * Maps Booking-side option keys to our canonical categorized token
	 * names. Booking historically uses flat names (`primary`, `text_light`,
	 * etc.); we emit the categorized form (`color-primary`,
	 * `color-text-muted`) that our tokens.css defines.
	 *
	 * Only keys present in this map get emitted. New brand fields added
	 * in Booking land here as well.
	 *
	 * Note: Booking's `primary_dark` key is the SECONDARY brand color (its
	 * Brand-tab label is "Secondary"; it maps to the gg-brand-secondary
	 * Variable + drives the named palettes' secondary tone) — NOT a darker
	 * primary. So it maps to `color-secondary`. The darker `color-primary-strong`
	 * (used by admin chrome hover/active/dark accents) has no Booking field;
	 * {@see inline_css()} derives it from `primary` so it follows the brand
	 * palette instead of reverting to the hardcoded default.
	 *
	 * @var array<string, string>
	 */
	private const KEY_MAP = array(
		'primary'      => 'color-primary',
		'primary_dark' => 'color-secondary',
		'accent'       => 'color-accent',
		'background'   => 'color-background',
		'text'         => 'color-text',
		'text_light'   => 'color-text-muted',
		'border'       => 'color-border',
		'success'      => 'color-success',
		'error'        => 'color-error',
		'warning'      => 'color-warning',
	);

	/**
	 * The studio's explicit overrides only. Empty/missing keys are
	 * omitted on purpose — the cascade in tokens.css then falls through
	 * to Elementor globals or the GG default naturally.
	 *
	 * @return array<string, string> Booking key => hex value
	 */
	public function resolve_palette(): array {
		$stored = get_option( self::BOOKING_OPTION, array() );
		if ( ! is_array( $stored ) ) {
			return array();
		}

		$palette = array();
		foreach ( self::KEY_MAP as $booking_key => $_canonical ) {
			$value = isset( $stored[ $booking_key ] ) ? trim( (string) $stored[ $booking_key ] ) : '';
			if ( '' === $value ) {
				continue;
			}
			$palette[ $booking_key ] = $value;
		}
		return $palette;
	}

	/**
	 * The studio's `--gg-color-*` custom-property declarations WITHOUT a
	 * selector wrapper, e.g. `--gg-color-primary: #6e3f2e; --gg-color-secondary: …`.
	 * Returns `''` when the studio hasn't set anything.
	 *
	 * Use this when the declarations need to land somewhere other than a
	 * `:root` rule — e.g. an inline `style="…"` attribute on a Shadow-DOM host
	 * element, where inline custom properties override the shadow tree's own
	 * `:host` token defaults (so a bubble follows the studio palette).
	 * {@see inline_css()} wraps this in `:root { … }` for `wp_add_inline_style()`.
	 */
	public function inline_vars(): string {
		$palette = $this->resolve_palette();
		if ( array() === $palette ) {
			return '';
		}

		$rules = array();
		foreach ( $palette as $booking_key => $value ) {
			$canonical = self::KEY_MAP[ $booking_key ] ?? null;
			if ( null === $canonical ) {
				continue;
			}
			// Both the studio-set value and the canonical name are
			// trusted (one is admin-only, one is our constant); still
			// run the value through wp_strip_all_tags to be safe.
			$rules[] = sprintf(
				'--gg-%s: %s;',
				$canonical,
				wp_strip_all_tags( $value )
			);
		}

		// Derive a darker "primary-strong" from the studio's primary so the
		// components that use --gg-color-primary-strong (admin chrome hover /
		// active / dark accents) follow the chosen brand palette. Booking has no
		// dedicated primary-strong field, and tokens.css hardcodes it (no var
		// cascade), so without this the dark accents would stay the default
		// deep-forest green on a Stone / River / Hearth theme.
		if ( isset( $palette['primary'] ) ) {
			$strong = $this->darken( $palette['primary'] );
			if ( '' !== $strong ) {
				$rules[] = sprintf( '--gg-color-primary-strong: %s;', $strong );
			}
		}

		return implode( ' ', $rules );
	}

	/**
	 * Inline `<style>` block ready for `wp_add_inline_style()`. Returns
	 * `''` when the studio hasn't set anything — caller can skip the
	 * add_inline_style call without checking.
	 */
	public function inline_css(): string {
		$vars = $this->inline_vars();
		if ( '' === $vars ) {
			return '';
		}
		return ':root { ' . $vars . ' }';
	}

	/**
	 * Returns a darker shade of a hex color (each RGB channel scaled by
	 * $factor). Used to derive --gg-color-primary-strong from the studio's
	 * primary. Returns '' if the input isn't a usable 3- or 6-digit hex (the
	 * value is admin-set + sanitized upstream, so this is defence in depth).
	 */
	private function darken( string $hex, float $factor = 0.72 ): string {
		$hex = ltrim( trim( $hex ), '#' );

		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}

		if ( 6 !== strlen( $hex ) || ! ctype_xdigit( $hex ) ) {
			return '';
		}

		$r = (int) round( hexdec( substr( $hex, 0, 2 ) ) * $factor );
		$g = (int) round( hexdec( substr( $hex, 2, 2 ) ) * $factor );
		$b = (int) round( hexdec( substr( $hex, 4, 2 ) ) * $factor );

		return sprintf( '#%02x%02x%02x', min( 255, $r ), min( 255, $g ), min( 255, $b ) );
	}
}
