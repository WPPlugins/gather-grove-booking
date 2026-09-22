<?php
/**
 * gather-grove-core bootstrap — the entry point GG_Core_Loader selects.
 *
 * The loader `require_once`s THIS file from the winning (highest-version)
 * vendored copy, exactly once. It registers an autoloader for THIS copy's
 * `src/` and announces readiness so payloads (Admin Shell, Widget Kit, Brand)
 * can attach.
 *
 * Host-side class loading deliberately does NOT go through Composer PSR-4:
 * each plugin file-copy vendors this package (like tokens.css), and ONLY the
 * winning copy's autoloader is registered here. That is precisely what makes
 * "newest vendored copy wins" hold — if every host's Composer autoloader
 * mapped GatherGrove\Core\ to its own copy, class loading would race on plugin
 * order instead. (See ADR 0001.)
 *
 * @package GatherGrove\Core
 */

// Guard: only the first (winning) copy bootstraps; later requires are inert.
if ( defined( 'GG_CORE_BOOTSTRAPPED' ) ) {
	return;
}
define( 'GG_CORE_BOOTSTRAPPED', true );

/**
 * Autoloader for THIS copy's GatherGrove\Core\ classes. Prepended so it takes
 * precedence over any stale PSR-4 mapping a host Composer autoloader carries.
 */
spl_autoload_register(
	static function ( $class ) {
		$prefix = 'GatherGrove\\Core\\';
		$length = strlen( $prefix );

		if ( 0 !== strncmp( $prefix, $class, $length ) ) {
			return;
		}

		$relative = substr( $class, $length );
		$file     = __DIR__ . '/src/' . str_replace( '\\', '/', $relative ) . '.php';

		if ( is_file( $file ) ) {
			require $file;
		}
	},
	true,  // Throw on registration failure.
	true   // Prepend so the winning copy wins over host autoloaders.
);

\GatherGrove\Core\Core::set_dir( __DIR__ );
\GatherGrove\Core\Core::boot();

/*
 * Bundled Action Scheduler — the uniform async/retry backend for the whole GG
 * ecosystem (ADR 0001 payload, Async\JobRunner). Loaded from the WINNING core
 * copy only (this bootstrap runs once). Co-exists cleanly with any AS another
 * plugin already bundles (e.g. Booking's): AS's top-of-file
 * `function_exists( 'action_scheduler_register_*' )` guard makes a duplicate of
 * the SAME version inert, and AS's own newest-copy-wins arbitration picks the
 * highest version if they differ — the very mechanism GG_Core_Loader is modelled
 * on.
 *
 * TIMING: AS self-registers via `add_action( 'plugins_loaded', …, 0 )` and
 * initialises the latest registered version at priority 1. But THIS bootstrap
 * already runs at plugins_loaded:0 (GG_Core_Loader boots here) — and a callback
 * added to the hook-priority bucket WordPress is mid-iteration over never fires
 * (PHP's foreach can't see it). So when this core copy is the first to load AS
 * (the common case — most GG plugins don't bundle AS), its registrar is skipped
 * and AS would never initialise: no Scheduled Actions admin screen, no `as_*`
 * functions, jobs silently fall back to synchronous. We therefore drive AS's
 * registration and init SYNCHRONOUSLY right here. Every step is idempotent —
 * `ActionScheduler_Versions::register()` de-dupes by version and AS's init guards
 * on `class_exists( 'ActionScheduler' )` — so when another plugin already loaded
 * AS before plugins_loaded (our require then inert), this just re-confirms it.
 */
$gg_core_action_scheduler = __DIR__ . '/lib/action-scheduler/action-scheduler.php';
if ( is_file( $gg_core_action_scheduler ) ) {
	require_once $gg_core_action_scheduler;

	if ( class_exists( 'ActionScheduler_Versions', false ) ) {
		// Run any action_scheduler_register_<version>() AS defined at require
		// time (version-agnostic), so the version is registered before AS's
		// plugins_loaded:1 initialiser runs — and before the direct init below.
		foreach ( get_defined_functions()['user'] as $gg_as_register ) {
			if ( 0 === strpos( $gg_as_register, 'action_scheduler_register_' ) ) {
				$gg_as_register();
			}
		}
		unset( $gg_as_register );

		// Init the newest registered version now, rather than waiting for AS's
		// own plugins_loaded:1 hook (which still fires, but no-ops via AS's
		// class_exists guard once we've initialised here).
		if ( ! class_exists( 'ActionScheduler', false ) ) {
			\ActionScheduler_Versions::initialize_latest_version();
		}
	}
}

/*
 * Payloads. Each extracted core capability wires itself here (ADR 0001). The
 * loader has already arbitrated, so this is the winning copy.
 *
 * Admin Shell host — boots on plugins_loaded:10 so sibling modules registering
 * at :20 arrive after the registry exists (admin-shell-contract.md §2, §7).
 */
if ( function_exists( 'add_action' ) ) {
	add_action(
		'plugins_loaded',
		array( \GatherGrove\Core\Admin\Shell\Bootstrap::class, 'boot' ),
		\GatherGrove\Core\Admin\Shell\Contract::PRIORITY_HOST_BOOT
	);

	/*
	 * REST nonce resilience (0.21.0). Wired here rather than on a later hook
	 * because `wp_enqueue_scripts` fires long after plugins_loaded and the
	 * script must be REGISTERED before any consumer names it as a dependency.
	 * Both calls only add filters — nothing runs until WordPress asks.
	 */
	\GatherGrove\Core\REST\Nonce::register_hooks();
	\GatherGrove\Core\REST\PublicRoutes::register_hooks();
}
