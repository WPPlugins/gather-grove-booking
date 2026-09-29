<?php
/**
 * Registers and removes custom roles and capabilities for Gather Grove.
 *
 * Code throughout the plugin checks capabilities, never roles:
 *   current_user_can( 'gg_manage_bookings' )
 *
 * Roles determine which capabilities a user starts with; they are not
 * referenced in conditional logic.
 *
 * @package GatherGrove\Booking
 */

declare( strict_types=1 );

namespace GatherGrove\Booking;

defined( 'ABSPATH' ) || exit;

final class Capabilities {

	/**
	 * Edit the catalog: classes, appointments (services), packages,
	 * instructors, locations and rooms (1.198.0, rule 169).
	 */
	public const MANAGE_CATALOG = 'gg_manage_catalog';

	/**
	 * Edit the waiver documents (1.198.0, rule 169). The Waiver Compliance
	 * roster stays on `gg_manage_clients` — see rule 169.
	 */
	public const MANAGE_WAIVERS = 'gg_manage_waivers';

	/**
	 * Close the studio (1.202.0, rule 173): create, run and lift a closure,
	 * which cancels every session in a window and moves money for every
	 * booking on them. Studio Director, gg_admin and administrator only —
	 * never plain `gg_manager` (Rob's decision). Managers see the Closures
	 * list read-only on `gg_manage_sessions`.
	 */
	public const MANAGE_CLOSURES = 'gg_manage_closures';

	/**
	 * All custom capabilities registered by this plugin.
	 */
	public const CAPS = array(
		'gg_manage_classes',
		'gg_manage_bookings',
		'gg_manage_clients',
		'gg_manage_settings',
		'gg_view_reports',
		'gg_manage_sessions',
		'gg_checkin_attendance',
		self::MANAGE_CATALOG,
		self::MANAGE_WAIVERS,
		self::MANAGE_CLOSURES,
	);

	/**
	 * Custom role slugs and their display names.
	 *
	 * @var array<string, string>
	 */
	public const ROLES = array(
		'gg_admin'           => 'Gather Grove Admin',
		'gg_manager'         => 'Gather Grove Manager',
		'gg_studio_director' => 'Studio Director',
		'gg_instructor'      => 'Gather Grove Instructor',
		'gg_client'          => 'Gather Grove Client',
	);

	/**
	 * The front desk's Booking caps. `gg_manager` is created with exactly
	 * these (plus `read`); it deliberately holds neither catalog nor waiver
	 * editing, nor settings.
	 */
	public const MANAGER_CAPS = array(
		'gg_manage_classes',
		'gg_manage_bookings',
		'gg_manage_clients',
		'gg_view_reports',
		'gg_manage_sessions',
		'gg_checkin_attendance',
	);

	/**
	 * What a Studio Director holds on top of everything `gg_manager` holds.
	 */
	public const DIRECTOR_EXTRA_CAPS = array(
		self::MANAGE_CATALOG,
		self::MANAGE_WAIVERS,
		self::MANAGE_CLOSURES,
	);

	/**
	 * Caps the role sync never copies from `gg_manager` onto
	 * `gg_studio_director`, even when a site hand-granted them to managers.
	 * A director runs the studio, not the WordPress install or its Settings.
	 */
	public const DIRECTOR_NEVER_CAPS = array(
		'gg_manage_settings',
		'manage_options',
		'activate_plugins',
		'install_plugins',
		'update_plugins',
		'delete_plugins',
		'edit_plugins',
		'switch_themes',
		'edit_theme_options',
		'edit_themes',
		'install_themes',
		'update_core',
		'create_users',
		'edit_users',
		'delete_users',
		'promote_users',
		'list_users',
		'remove_users',
		'unfiltered_html',
		'unfiltered_upload',
		'import',
		'export',
		'edit_posts',
		'edit_others_posts',
		'edit_published_posts',
		'publish_posts',
		'delete_posts',
		'delete_others_posts',
		'edit_pages',
		'edit_others_pages',
		'publish_pages',
		'delete_pages',
	);

	/**
	 * Which Gather Grove cap owns each post type's editing (rule 169).
	 * `ggrove_invoice` is absent on purpose: invoices are edited through the
	 * Invoices page (`gg_manage_bookings`), not the CPT screens.
	 *
	 * @var array<string, string>
	 */
	public const POST_TYPE_CAPS = array(
		'ggrove_class'      => self::MANAGE_CATALOG,
		'ggrove_service'    => self::MANAGE_CATALOG,
		'ggrove_package'    => self::MANAGE_CATALOG,
		'ggrove_instructor' => self::MANAGE_CATALOG,
		'ggrove_location'   => self::MANAGE_CATALOG,
		'ggrove_room'       => self::MANAGE_CATALOG,
		'ggrove_waiver'     => self::MANAGE_WAIVERS,
	);

	/**
	 * Bump when a role's definition changes; Upgrader re-runs sync_roles()
	 * once per bump, on plugin UPDATE as well as activation (rule 169).
	 *
	 * 2 = 1.202.0: `gg_manage_closures` for administrator, gg_admin and
	 * gg_studio_director (rule 173).
	 */
	public const ROLES_VERSION = 2;

	/**
	 * Option recording the ROLES_VERSION this site was last synced to.
	 */
	public const ROLES_VERSION_OPTION = 'gather_grove_roles_version';

	/**
	 * The `capabilities` map for a Gather Grove post type (rule 169).
	 *
	 * Every primitive post cap resolves to the one GG cap that owns the post
	 * type, so the list screen, the editor, REST and row actions all ask the
	 * same question the admin menu asks. `read` stays core's `read`
	 * (published classes are public). Pair with `map_meta_cap => true` so
	 * `edit_post` / `delete_post` on a single post still resolve.
	 *
	 * @return array<string, string>
	 */
	public static function post_type_capabilities( string $post_type ): array {
		$cap = self::POST_TYPE_CAPS[ $post_type ] ?? self::MANAGE_CATALOG;

		return array(
			'edit_posts'             => $cap,
			'edit_others_posts'      => $cap,
			'edit_published_posts'   => $cap,
			'edit_private_posts'     => $cap,
			'publish_posts'          => $cap,
			'delete_posts'           => $cap,
			'delete_others_posts'    => $cap,
			'delete_published_posts' => $cap,
			'delete_private_posts'   => $cap,
			'read_private_posts'     => $cap,
			'create_posts'           => $cap,
		);
	}

	/**
	 * Creates all custom roles and grants caps to the administrator role.
	 *
	 * Safe to call on repeated activations — add_role() is a no-op if the role
	 * already exists, and sync_roles() only ever adds.
	 */
	public static function register_roles(): void {

		// All roles get 'read' so WP's admin framework (and auth_redirect
		// paths like wp-admin/profile.php) don't bounce users to wp-login.php.
		// Users who are ONLY a Gather Grove role (not also a WP administrator)
		// would otherwise hit "you are already logged in" redirect loops.

		// gg_admin — full plugin access.
		add_role(
			'gg_admin',
			'Gather Grove Admin',
			array_merge( array( 'read' => true ), array_fill_keys( self::CAPS, true ) )
		);

		// Roles list ONLY the caps they grant. WP merges role caps via
		// array_merge, so an explicit `false` here would overwrite a `true`
		// from another role (e.g. administrator) when a user holds both —
		// silently stripping admin powers. Caps not listed are simply absent,
		// which current_user_can() already treats as denied.

		// gg_manager — manage bookings, clients, sessions; cannot change
		// settings, the catalog or the waivers.
		add_role(
			'gg_manager',
			'Gather Grove Manager',
			array_merge( array( 'read' => true ), array_fill_keys( self::MANAGER_CAPS, true ) )
		);

		// gg_studio_director — created (and kept in step with gg_manager)
		// by sync_roles() below.

		// gg_instructor — view own schedule and rosters; check in attendees.
		add_role(
			'gg_instructor',
			'Gather Grove Instructor',
			array(
				'read'                  => true,
				'gg_checkin_attendance' => true,
			)
		);

		// gg_client — front-end booking, dashboard, account management only.
		add_role( 'gg_client', 'Gather Grove Client', array( 'read' => true ) );

		self::sync_roles();
		update_option( self::ROLES_VERSION_OPTION, (string) self::ROLES_VERSION );
	}

	/**
	 * Runs sync_roles() once per ROLES_VERSION bump. Called on every load
	 * from Upgrader::maybe_upgrade(), so an UPDATE reaches existing sites —
	 * register_roles() alone runs on activation only, and add_role() is a
	 * no-op on a role that already exists.
	 */
	public static function maybe_sync_roles(): void {
		if ( (int) get_option( self::ROLES_VERSION_OPTION, 0 ) >= self::ROLES_VERSION ) {
			return;
		}

		self::sync_roles();
		update_option( self::ROLES_VERSION_OPTION, (string) self::ROLES_VERSION );
	}

	/**
	 * Brings the staff roles up to their current definitions. Idempotent and
	 * additive: it never removes a cap, so anything a site granted by hand
	 * survives.
	 *
	 * - `administrator` and `gg_admin` gain every Booking cap they lack.
	 * - `gg_studio_director` is created if missing, then receives `read`,
	 *   the manager caps, every cap `gg_manager` holds on this site (so the
	 *   sibling plugins' grants — Pulse, Forms, Communities, `upload_files` —
	 *   come along whatever order the plugins update in) minus
	 *   DIRECTOR_NEVER_CAPS, and the catalog + waiver caps.
	 * - `gg_manager` is not touched.
	 */
	public static function sync_roles(): void {
		foreach ( array( 'administrator', 'gg_admin' ) as $slug ) {
			$role = get_role( $slug );
			if ( ! $role ) {
				continue;
			}
			foreach ( self::CAPS as $cap ) {
				if ( ! $role->has_cap( $cap ) ) {
					$role->add_cap( $cap );
				}
			}
		}

		$director = get_role( 'gg_studio_director' );
		if ( ! $director ) {
			add_role( 'gg_studio_director', self::ROLES['gg_studio_director'], array( 'read' => true ) );
			$director = get_role( 'gg_studio_director' );
		}
		if ( ! $director ) {
			return;
		}

		foreach ( self::director_caps() as $cap ) {
			if ( ! $director->has_cap( $cap ) ) {
				$director->add_cap( $cap );
			}
		}
	}

	/**
	 * The caps sync_roles() gives the Studio Director on this site.
	 *
	 * @return list<string>
	 */
	public static function director_caps(): array {
		$caps = array_merge( array( 'read' ), self::MANAGER_CAPS );

		$manager = get_role( 'gg_manager' );
		if ( $manager && is_array( $manager->capabilities ) ) {
			foreach ( $manager->capabilities as $cap => $granted ) {
				if ( true === $granted || 1 === $granted || '1' === $granted ) {
					$caps[] = (string) $cap;
				}
			}
		}

		$caps = array_values( array_diff( array_unique( $caps ), self::DIRECTOR_NEVER_CAPS ) );

		return array_values( array_unique( array_merge( $caps, self::DIRECTOR_EXTRA_CAPS ) ) );
	}
}
