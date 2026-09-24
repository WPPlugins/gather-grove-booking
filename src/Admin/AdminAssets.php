<?php
/**
 * Core's shared admin component sheets, as registered handles.
 *
 * @package GatherGrove\Booking\Admin
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Registers one `gg-component-*` style handle per sheet in the vendored
 * core's `assets/css/components/` directory, so `gather-grove-admin.css`
 * can name them as dependencies instead of `@import`ing its own copies.
 *
 * ## 🔑 Why handles and not `@import`
 *
 * Booking carried a hand-copied `assets/admin/css/components/` and reached
 * it with five relative `@import`s. By 1.158.4 that copy of
 * `admin-chrome.css` had drifted behind core's — it lacked the whole
 * `--gg-admin-*` token layer — and nothing said so, because an `@import`
 * of a stale file is not an error. A handle resolves through
 * `Core::asset_url()` to whichever copy of core won arbitration, the
 * browser fetches the sheets in parallel instead of in sequence, and a
 * missing sheet is a 404 in the network panel rather than a silently
 * absent import. `AdminComponentParityTest` asserts {@see COMPONENTS}
 * against the directory listing, so a component core adds fails the
 * build until Booking loads it. Same shape as Pulse 0.35.0.
 *
 * @since 1.159.0
 */
final class AdminAssets {

	/** The tokens sheet core's shell enqueues on the screens it owns. */
	public const TOKENS = 'gg-tokens';

	/**
	 * Handle => file under core's `assets/css/components/`.
	 *
	 * @var array<string, string>
	 */
	public const COMPONENTS = array(
		'gg-component-admin-chrome' => 'admin-chrome.css',
		'gg-component-badges'       => 'badges.css',
		'gg-component-banners'      => 'banners.css',
		'gg-component-cards'        => 'cards.css',
		'gg-component-empty-state'  => 'empty-state.css',
		'gg-component-swatches'     => 'swatches.css',
	);

	/**
	 * Registers the tokens sheet and every component sheet. Idempotent —
	 * a handle already registered (by the shell, or by a sibling plugin
	 * that vendors the same core) is left alone.
	 */
	public static function register(): void {
		if ( ! class_exists( '\\GatherGrove\\Core\\Core' ) ) {
			return;
		}

		$version = \GatherGrove\Core\Core::VERSION;

		// ⚠ Registered defensively: the shell enqueues `gg-tokens` on the
		// screens it owns, but Booking's CPT edit screens are not among
		// them. Naming it here makes the order certain either way, and
		// wp_register_style() on a handle that already exists is a no-op.
		if ( ! wp_style_is( self::TOKENS, 'registered' ) ) {
			wp_register_style(
				self::TOKENS,
				\GatherGrove\Core\Core::asset_url( 'tokens/tokens.css' ),
				array(),
				$version
			);
		}

		foreach ( self::COMPONENTS as $handle => $file ) {
			if ( wp_style_is( $handle, 'registered' ) ) {
				continue;
			}

			// 🔑 The shell already serves admin-chrome.css under its own
			// handle on this screen. An alias (no src, one dependency)
			// keeps the component list complete without the browser
			// fetching the same file twice.
			if ( 'admin-chrome.css' === $file && wp_style_is( 'gg-admin-chrome', 'registered' ) ) {
				wp_register_style( $handle, false, array( 'gg-admin-chrome' ), $version );

				continue;
			}

			wp_register_style(
				$handle,
				\GatherGrove\Core\Core::asset_url( 'assets/css/components/' . $file ),
				array( self::TOKENS ),
				$version
			);
		}
	}

	/**
	 * The handles a stylesheet built on the components should depend on —
	 * only those actually registered, so a site without core still loads
	 * Booking's own sheet.
	 *
	 * @return array<int, string>
	 */
	public static function dependencies(): array {
		return array_values(
			array_filter(
				array_merge( array( self::TOKENS ), array_keys( self::COMPONENTS ) ),
				static fn( string $handle ): bool => wp_style_is( $handle, 'registered' )
			)
		);
	}
}
