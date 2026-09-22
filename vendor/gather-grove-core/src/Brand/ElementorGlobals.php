<?php
/**
 * Reads the active Elementor kit's globals and emits them as CSS variables.
 *
 * @package GatherGrove\Core
 */

declare(strict_types=1);

namespace GatherGrove\Core\Brand;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the active Elementor kit's global colors and typography and emits them
 * as `--e-global-color-*` / `--e-global-typography-*` CSS variables — the §7
 * brand-cascade tier-2 source (ADR 0001). Context-agnostic: the kit lookup works
 * in admin too. Booking's former front-end-only `Frontend::inject_elementor_globals()`
 * is now a thin wrapper over this (it owns only the stylesheet handle + enqueue);
 * its "untouched kit" guard converged into {@see active_kit()} here.
 *
 * Cascade order is the CALLER's responsibility (later rules win):
 *
 *   plugin stylesheet            (defines --gg-color-* as `var(--e-global-*, hex)`)
 *     → ElementorGlobals::inline_css()  (fills in --e-global-* from the active kit)
 *       → StyleBridge::inline_css()     (fills in --gg-color-* studio overrides)
 *
 * so studio overrides beat Elementor globals, which beat the stylesheet's hex
 * fallbacks. Returns '' when Elementor isn't loaded or no kit is configured.
 */
final class ElementorGlobals {

	/**
	 * The inline `<style>` body — a `:root { … }` block of `--e-global-*`
	 * declarations for every system + custom color and typography entry on the
	 * active kit. '' when Elementor isn't loaded or no kit is configured.
	 */
	public static function inline_css(): string {
		$kit = self::active_kit();
		if ( null === $kit ) {
			return '';
		}
		$settings = method_exists( $kit, 'get_settings_for_display' )
			? (array) $kit->get_settings_for_display()
			: array();
		if ( array() === $settings ) {
			return '';
		}

		$rules = array();

		foreach ( array( 'system_colors', 'custom_colors' ) as $bucket ) {
			foreach ( (array) ( $settings[ $bucket ] ?? array() ) as $entry ) {
				if ( ! is_array( $entry ) ) {
					continue;
				}
				$id  = self::sanitize_id( (string) ( $entry['_id'] ?? '' ) );
				$hex = self::sanitize_hex( (string) ( $entry['color'] ?? '' ) );
				if ( '' === $id || '' === $hex ) {
					continue;
				}
				$rules[] = sprintf( '--e-global-color-%s: %s;', $id, $hex );
			}
		}

		foreach ( array( 'system_typography', 'custom_typography' ) as $bucket ) {
			foreach ( (array) ( $settings[ $bucket ] ?? array() ) as $entry ) {
				if ( ! is_array( $entry ) ) {
					continue;
				}
				$id     = self::sanitize_id( (string) ( $entry['_id'] ?? '' ) );
				$family = trim( (string) ( $entry['typography_font_family'] ?? '' ) );
				$weight = trim( (string) ( $entry['typography_font_weight'] ?? '' ) );
				if ( '' === $id ) {
					continue;
				}
				if ( '' !== $family ) {
					$rules[] = sprintf( '--e-global-typography-%s-font-family: %s;', $id, self::css_font_family( $family ) );
				}
				if ( '' !== $weight && ctype_digit( $weight ) ) {
					$rules[] = sprintf( '--e-global-typography-%s-font-weight: %s;', $id, $weight );
				}
			}
		}

		if ( array() === $rules ) {
			return '';
		}
		return ':root { ' . implode( ' ', $rules ) . ' }';
	}

	/**
	 * The active Elementor kit object, or null when Elementor isn't loaded /
	 * no kit is available.
	 */
	private static function active_kit(): ?object {
		if ( ! did_action( 'elementor/loaded' ) ) {
			return null;
		}
		if ( ! class_exists( '\\Elementor\\Plugin' ) ) {
			return null;
		}
		$plugin = \Elementor\Plugin::$instance ?? null;
		if ( null === $plugin || ! isset( $plugin->kits_manager ) ) {
			return null;
		}
		$manager = $plugin->kits_manager;
		if ( ! is_object( $manager ) || ! method_exists( $manager, 'get_active_kit_for_frontend' ) ) {
			return null;
		}
		$kit = $manager->get_active_kit_for_frontend();
		if ( ! is_object( $kit ) || ! method_exists( $kit, 'get_id' ) ) {
			return null;
		}

		// Skip an UNTOUCHED kit. Elementor's get_settings_for_display() returns its
		// hardcoded stock palette (#6EC1E4 primary blue, etc.) for a kit the studio
		// has never customized — that's not their intended brand and would silently
		// override GG defaults across every widget on a fresh install. The postmeta
		// `_elementor_page_settings` is written when Site Settings → Global Colors /
		// Global Fonts are saved; empty/absent = untouched. (Booking's former
		// front-end-only inject_elementor_globals() carried this guard; it converges
		// here so every consumer — Booking, notion-sync — inherits the protection.)
		$kit_id = (int) $kit->get_id();
		if ( $kit_id <= 0 ) {
			return null;
		}
		if ( function_exists( 'get_post_meta' ) && empty( get_post_meta( $kit_id, '_elementor_page_settings', true ) ) ) {
			return null;
		}

		return $kit;
	}

	/** Lower-cases + strips an Elementor global `_id` to `[a-z0-9_-]`. */
	private static function sanitize_id( string $id ): string {
		$id = strtolower( trim( $id ) );
		return (string) preg_replace( '/[^a-z0-9_-]/', '', $id );
	}

	/** Validates a hex colour (3/6/8 digit), preferring WP's sanitizer when present. */
	private static function sanitize_hex( string $hex ): string {
		$hex = trim( $hex );
		if ( '' === $hex ) {
			return '';
		}
		if ( function_exists( 'sanitize_hex_color' ) ) {
			$clean = sanitize_hex_color( $hex );
			return is_string( $clean ) ? $clean : '';
		}
		return 1 === preg_match( '/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/', $hex ) ? $hex : '';
	}

	/**
	 * Elementor stores font-family as a raw family name (e.g. `Open Sans`).
	 * Multi-word names are quoted; single-token names pass through unquoted so
	 * they merge with downstream stacks cleanly.
	 */
	private static function css_font_family( string $family ): string {
		$family = preg_replace( '/\s+/u', ' ', $family ) ?? $family;
		if ( str_contains( $family, ' ' ) ) {
			return '"' . str_replace( '"', '', $family ) . '"';
		}
		return $family;
	}
}
