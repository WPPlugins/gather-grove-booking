<?php
/**
 * Uninstall handler for the WordPress.org build of Gather Grove Booking.
 *
 * WordPress runs this file when the plugin is deleted from the Plugins screen.
 * Data removal is OPT-IN: by default, removing the plugin leaves every table,
 * option and post in place so that reinstalling restores the studio exactly as
 * it was. Data is wiped only when the studio enabled
 *
 *     Gather Grove → Settings → General → Danger Zone
 *     "Delete all data when this plugin is uninstalled"
 *
 * Loading the main plugin file here gives us the autoloader, the constants and
 * gather_grove_booking_after_uninstall() without booting the plugin: the
 * plugins_loaded hook has already fired by the time WordPress runs an
 * uninstall, so the add_action() in the main file registers nothing.
 *
 * @package GatherGrove\Booking
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/gather-grove-booking.php';

if ( function_exists( 'gather_grove_booking_after_uninstall' ) ) {
	gather_grove_booking_after_uninstall();
}
