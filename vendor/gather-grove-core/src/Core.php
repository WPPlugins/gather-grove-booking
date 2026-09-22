<?php
/**
 * gather-grove-core package metadata and boot entry.
 *
 * @package GatherGrove\Core
 */

declare( strict_types=1 );

namespace GatherGrove\Core;

/**
 * The gather-grove-core package: its version and one-time boot announcement.
 *
 * VERSION drives GG_Core_Loader arbitration. **Bump it on every change to any
 * core payload** (the loader serves the highest version present), or a site
 * that vendors an older copy in another plugin can silently run stale code.
 */
final class Core {

	/**
	 * Semantic version of this gather-grove-core copy.
	 *
	 * 0.11.0: the Async payload (ADR 0001 pre-Courses hardening, longevity gap
	 * #3) — `Async\JobRunner` (a thin facade over a now-BUNDLED Action Scheduler,
	 * plus an opt-in retry/backoff layer) and `Async\DeadLetterLog` (the DLQ a
	 * give-up job lands in). Action Scheduler is vendored under `lib/` and loaded
	 * by bootstrap.php via AS's own newest-copy-wins arbitration, so it co-exists
	 * with any copy a sibling already bundles.
	 * 0.10.0: `Brand\ElementorGlobals` (the §7 cascade tier-2 reader: active
	 * Elementor kit globals → `--e-global-*` CSS vars) moves from notion-sync
	 * into core. Last Brand-cascade piece centralised.
	 * 0.9.0: transactional-email payload — `GatherGrove\Core\Email\{Styles,Layout}`
	 * (the `gather_grove_email` style bag + `resolve()` + the branded `email-layout`
	 * wrapper). Booking leads (owns the studio setting); Forms consumes. "StyleBridge
	 * pattern applied to email."
	 * 0.8.0: token-vocabulary convergence (ADR 0001 payload 3c follow-on b) —
	 * removed `Palettes::flat_inline_vars()` + the `include_flat` param from
	 * `PaletteControls`; the categorized `--gg-color-*` set is now the single
	 * emitted vocabulary, after Booking converged its widget CSS off the short
	 * `--gg-primary` names.
	 * 0.3.0: the Elementor Widget Kit payload (ADR 0001 payload 2) now lives in
	 * core (`src/Elementor/Kit/`) — the 10 generic control-builder traits Booking's
	 * widgets compose. The Brand payload is not extracted yet.
	 * 0.2.0: the Admin Shell payload (ADR 0001) lives in core (`src/Admin/Shell/`),
	 * booted from bootstrap.php.
	 * 0.13.0: Async\DeadLetterLog gains optional per-hook scoping on recent()/counts()/
	 * clear() so a single consumer's dead-letter UI (and its "clear" button) touches
	 * only its own jobs on a co-installed site (notion-sync RetryQueue convergence).
	 * 0.14.0: Brand\ElementorGlobals absorbs the "untouched kit" guard (skips a kit
	 * the studio never customized, so Elementor's stock palette can't override GG
	 * defaults) — Booking's front-end inject_elementor_globals() converges onto it.
	 * 0.15.0: REST\Auth + REST\Errors — prefix-bound (`Auth::for()` / `Errors::for()`)
	 * permission + canonical-WP_Error helpers (ecosystem-conventions §5). Forms led
	 * the reference impl; Forms + Migrate adopt.
	 * 0.16.0: Support\Logger grows from the warning()-only seed into the canonical
	 * leveled facade (debug/info/warning/error + per-plugin channel + optional sink
	 * seam; error/warning always emit, info/debug gate on WP_DEBUG). Booking/Forms/
	 * Migrate delegate their per-plugin Loggers here.
	 * 0.17.0: bundled Action Scheduler (lib/) updated 3.9.3 -> 4.0.0 (latest
	 * stable). AS 4.0.0 requires WordPress 6.8, so every consumer that vendors
	 * this core copy must declare "Requires at least: 6.8". Newest-copy-wins
	 * arbitration means a single ecosystem-wide AS version, so consumers should
	 * re-sync (bin/vendor-core.sh) and bump their own min-WP in lockstep.
	 * 0.18.0: Settings\SettingsManager — the last Foundation Kit piece. A
	 * prefix-bound (`SettingsManager::for( $option_prefix )`) dot-notation access
	 * layer over grouped `{prefix}_{group}` wp_options (per-group runtime cache,
	 * deep nested reads, injectable defaults). Booking led the reference impl and
	 * becomes a thin delegator (zero call-site churn); Courses consumes it natively.
	 * Sanitization stays per-plugin (WP Settings API), not in this layer.
	 * 0.19.0: Admin Shell gains an authoritative host-detection signal
	 * (`Admin\Shell\Bootstrap::is_booted()`) plus a `reset()` test seam. Now that
	 * the Registry class ships in every plugin's vendored core copy, consumers can
	 * no longer use `class_exists( Registry )` to decide whether a shell host is
	 * present (it is always true) — they detect the booted host via is_booted()
	 * instead. No behaviour change to the host lifecycle (admin-shell-contract §7).
	 * 0.21.0: REST\Nonce + REST\PublicRoutes — ecosystem-wide immunity to the
	 * stale-`wp_rest`-nonce failure a full-page cache causes. A nonce lives 24h;
	 * Varnish will serve the HTML carrying it for days, so every anonymous
	 * visitor gets "Cookie check failed" on submit (observed live: a `/register/`
	 * served at age 3.02 days took down registration, login, guest booking AND
	 * membership purchase at once). `Nonce::for_output()` emits '' when logged
	 * out, `PublicRoutes` forgives a rejected nonce from an anonymous caller on
	 * an allow-listed public route, and `assets/js/gg-rest-nonce.js` refreshes
	 * and replays once for signed-in callers whose tab outlived the nonce.
	 * ⚠️ This is the first payload with a bundled front-end ASSET — `assets/` is
	 * now part of what `bin/vendor-core.sh` copies (it was not before, which
	 * also means the Admin Shell's own CSS/JS had been 404ing from every
	 * vendored copy; re-vendoring repairs that too).
	 */
	public const VERSION = '0.21.0';

	/**
	 * Whether boot() has already announced readiness.
	 *
	 * @var bool
	 */
	private static $booted = false;

	/**
	 * Filesystem dir of the winning vendored copy (set by bootstrap.php). The
	 * anchor for resolving this copy's bundled asset URLs.
	 *
	 * @var string
	 */
	private static $dir = '';

	/**
	 * Record the winning copy's package directory. Called once by bootstrap.php
	 * with its __DIR__ before boot().
	 *
	 * @param string $dir Absolute path to the gather-grove-core package root.
	 * @return void
	 */
	public static function set_dir( string $dir ): void {
		self::$dir = rtrim( $dir, '/\\' );
	}

	/**
	 * Absolute path to the winning copy's package root.
	 *
	 * @return string
	 */
	public static function dir(): string {
		return self::$dir;
	}

	/**
	 * Public URL for a bundled core asset (e.g. 'assets/admin/css/...').
	 *
	 * Resolved from THIS copy's location under the host plugin's directory, so
	 * the winning copy's own assets load regardless of which plugin vendored it.
	 *
	 * @param string $relative Path relative to the package root.
	 * @return string
	 */
	public static function asset_url( string $relative ): string {
		return plugins_url( ltrim( $relative, '/' ), self::$dir . '/gather-grove-core.php' );
	}

	/**
	 * Announce that core is live so payloads can attach. Called once by
	 * bootstrap.php, from the winning vendored copy only. Idempotent.
	 *
	 * @return void
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		if ( function_exists( 'do_action' ) ) {
			/**
			 * Fires once, early (plugins_loaded:0), when the winning
			 * gather-grove-core copy is live. Payloads — the Admin Shell host,
			 * the Elementor Widget Kit, the Brand/StyleBridge bridge — hook
			 * here to register against the active core version.
			 *
			 * @param string $version The active core version (Core::VERSION).
			 */
			do_action( 'gather_grove/core/loaded', self::VERSION );
		}
	}

	/**
	 * The active core version.
	 *
	 * @return string
	 */
	public static function version(): string {
		return self::VERSION;
	}
}
