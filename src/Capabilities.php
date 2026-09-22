<?php
/**
 * Registers and removes custom roles and capabilities for Gather Grove.
 *
 * Code throughout the plugin checks capabilities, never roles:
 *   current_user_can( 'gg_manage_bookings' )
 *
 * Roles determine which capabilities a user starts with; they are not
 * referenced in conditional logic.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking;

defined( 'ABSPATH' ) || exit;

final class Capabilities {

	/**
	 * All custom capabilities registered by this plugin.
	 */
	public const CAPS = [
		'gg_manage_classes',
		'gg_manage_bookings',
		'gg_manage_clients',
		'gg_manage_settings',
		'gg_view_reports',
		'gg_manage_sessions',
		'gg_checkin_attendance',
	];

	/**
	 * Custom role slugs and their display names.
	 *
	 * @var array<string, string>
	 */
	public const ROLES = [
		'gg_admin'      => 'Gather Grove Admin',
		'gg_manager'    => 'Gather Grove Manager',
		'gg_instructor' => 'Gather Grove Instructor',
		'gg_client'     => 'Gather Grove Client',
	];

	/**
	 * Creates all four custom roles and grants caps to the administrator role.
	 *
	 * Safe to call on repeated activations — add_role() is a no-op if the role
	 * already exists.
	 */
	public static function register_roles(): void {

		// All four roles get 'read' so WP's admin framework (and auth_redirect
		// paths like wp-admin/profile.php) don't bounce users to wp-login.php.
		// Users who are ONLY a Gather Grove role (not also a WP administrator)
		// would otherwise hit "you are already logged in" redirect loops.

		// gg_admin — full plugin access.
		add_role(
			'gg_admin',
			'Gather Grove Admin',
			array_merge( [ 'read' => true ], array_fill_keys( self::CAPS, true ) )
		);

		// Roles list ONLY the caps they grant. WP merges role caps via
		// array_merge, so an explicit `false` here would overwrite a `true`
		// from another role (e.g. administrator) when a user holds both —
		// silently stripping admin powers. Caps not listed are simply absent,
		// which current_user_can() already treats as denied.

		// gg_manager — manage bookings, clients, sessions; cannot change settings.
		add_role(
			'gg_manager',
			'Gather Grove Manager',
			[
				'read'                  => true,
				'gg_manage_classes'     => true,
				'gg_manage_bookings'    => true,
				'gg_manage_clients'     => true,
				'gg_view_reports'       => true,
				'gg_manage_sessions'    => true,
				'gg_checkin_attendance' => true,
			]
		);

		// gg_instructor — view own schedule and rosters; check in attendees.
		add_role(
			'gg_instructor',
			'Gather Grove Instructor',
			[
				'read'                  => true,
				'gg_checkin_attendance' => true,
			]
		);

		// gg_client — front-end booking, dashboard, account management only.
		add_role( 'gg_client', 'Gather Grove Client', [ 'read' => true ] );

		// Also grant all plugin caps to the built-in administrator role.
		$administrator = get_role( 'administrator' );
		if ( $administrator ) {
			foreach ( self::CAPS as $cap ) {
				$administrator->add_cap( $cap );
			}
		}
	}

	/**
	 * Removes all custom roles and strips plugin caps from administrator.
	 *
	 * Called from uninstall.php.
	 */
	public static function remove_roles(): void {
		foreach ( array_keys( self::ROLES ) as $role ) {
			remove_role( $role );
		}

		$administrator = get_role( 'administrator' );
		if ( $administrator ) {
			foreach ( self::CAPS as $cap ) {
				$administrator->remove_cap( $cap );
			}
		}
	}
}
