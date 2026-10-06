<?php
/**
 * Plugin Name: Gather Grove Booking
 * Plugin URI:  https://gathergrove.io/docs/booking
 * Description: Class scheduling and booking for studios, wellness centers, and community programs.
 * Version:     1.235.0
 * Author:      Rob Hewitt / Gather Grove
 * Author URI:  https://gathergrove.io
 * Text Domain: gather-grove-booking
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Domain Path: /languages
 * Requires PHP: 8.2
 * Requires at least: 6.9
 * Requires Plugins: elementor
 * Elementor tested up to: 4.3.2
 * Elementor Pro tested up to: 4.3.0
 *
 */

defined( 'ABSPATH' ) || exit;

define( 'GATHER_GROVE_VERSION',          '1.235.0' );
// Bump this whenever any CPT/taxonomy/rewrite registration changes — every
// install will flush its rule cache on next admin page load. Existing studios
// hit a "page not found" on /classes/{slug}/ when WP's rule cache was built
// before the CPT registration finalised; the auto-flush is the cure.
define( 'GATHER_GROVE_REWRITE_VERSION',  '11' );
define( 'GATHER_GROVE_PLUGIN_FILE',      __FILE__ );
define( 'GATHER_GROVE_PLUGIN_DIR',       plugin_dir_path( __FILE__ ) );
define( 'GATHER_GROVE_PLUGIN_URL',       plugin_dir_url( __FILE__ ) );
define( 'GATHER_GROVE_PLUGIN_BASENAME',  plugin_basename( __FILE__ ) );

require_once GATHER_GROVE_PLUGIN_DIR . 'vendor/autoload.php';

/**
 * gather-grove-core — offer this plugin's vendored copy to the shared loader.
 *
 * Every Gather Grove plugin ships its own file-copy of core (vendored, like
 * tokens.css). GG_Core_Loader arbitrates at plugins_loaded:0 so the highest
 * Core::VERSION offered across all active GG plugins boots — see ADR 0001. The
 * Admin Shell host (Menu / Dashboard / Integrations / Settings) comes up from
 * that winning copy; Booking self-registers as a consumer module at
 * plugins_loaded:20 (see Admin\BookingModule). Must run at file-load time,
 * before plugins_loaded fires.
 */
require_once GATHER_GROVE_PLUGIN_DIR . 'vendor/gather-grove-core/gg-core-loader.php';

// The offered version is a literal, not \GatherGrove\Core\Core::VERSION (ADR
// 0001): core is deliberately NOT Composer-autoloaded (so newest-copy-wins
// holds), so the class isn't loadable here — and a class constant would read
// whichever copy loaded first, collapsing arbitration. Must equal
// vendor/gather-grove-core/src/Core.php::VERSION; bin/vendor-core.sh prints the
// version it syncs, and CI version-coherence guards the bump.
GG_Core_Loader::offer(
	'0.75.0',
	GATHER_GROVE_PLUGIN_DIR . 'vendor/gather-grove-core/bootstrap.php'
);

// Activation-window guard: on a first-ever activation (no other GG plugin
// already active), this file loads *after* plugins_loaded has fired, so the
// loader's plugins_loaded:0 boot hook never runs — leaving core classes (e.g.
// GatherGrove\Core\Support\Logger, used by Installer::activate() via Logger)
// unloaded and fatalling activation. Boot the winning copy now in that window.
// boot() is idempotent: a no-op on normal requests where the hook already ran.
if ( did_action( 'plugins_loaded' ) ) {
	GG_Core_Loader::boot();
}

// Deprecation bridge: alias the old GatherGrove\Booking\Admin\Shell\* names to
// their gather-grove-core homes once core announces (plugins_loaded:0). Remove
// at the next major. See the file header + ADR 0001 Phase 2.
require_once GATHER_GROVE_PLUGIN_DIR . 'src/compat/admin-shell-aliases.php';


// interface to its gather-grove-core home (the contract extracted per
// ecosystem-conventions §10/§10.1; the impl + feature map stay in Booking).

/**
 * Opt-in data wipe on plugin uninstall.
 *
 * Data deletion is OPT-IN: by default, removing Gather Grove leaves all
 * studio data intact so reinstalling restores the previous state. Only
 * wipe when the studio enabled:
 *
 *     Gather Grove → Settings → General → Danger Zone
 *     "Delete all data when this plugin is uninstalled"
 *
 * Delegates to FactoryResetService so uninstall and the in-app Factory
 * Reset stay in sync as the schema evolves.
 */
if ( ! function_exists( 'gather_grove_booking_after_uninstall' ) ) {
	function gather_grove_booking_after_uninstall(): void {
		$general = get_option( 'gather_grove_general', array() );
		$general = is_array( $general ) ? $general : array();

		if ( empty( $general['delete_data_on_uninstall'] ) ) {
			// Default behaviour: leave everything in place so reinstall = restore.
			return;
		}

		if ( ! class_exists( '\GatherGrove\Booking\Services\FactoryResetService' ) ) {
			return;
		}

		\GatherGrove\Booking\Services\FactoryResetService::wipe_all();
	}
}

add_action( 'plugins_loaded', function () {
	GatherGrove\Booking\Plugin::instance()->boot();
} );

register_activation_hook(   __FILE__, [ 'GatherGrove\Booking\Installer', 'activate' ] );
register_deactivation_hook( __FILE__, [ 'GatherGrove\Booking\Installer', 'deactivate' ] );
