<?php
declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

use GatherGrove\Booking\Capabilities;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Which WordPress accounts Gather Grove screens may delete or rename.
 *
 * Gather Grove creates accounts for studio clients and instructors so they can
 * sign in to their dashboards, always through WordPress' own pipeline
 * (wp_create_user / wp_insert_user / wp_signon). The plugin's admin screens may
 * therefore remove or rename an account ONLY when that account exists for the
 * plugin's sake: every role on it is one of the plugin's own roles. An account
 * that also holds a WordPress role (administrator, editor, author, subscriber,
 * …) has a relationship with the site that is not ours to sever — the
 * WordPress Users screen, with its own capability checks, is the only place
 * such an account can be deleted. wp.org Round 12.
 */
final class PluginAccounts {

	/**
	 * Roles this plugin registers. Mirrors FactoryResetService::ROLES, which
	 * applies the same rule to the opt-in wipe.
	 */
	public const ROLES = [ 'gg_admin', 'gg_manager', 'gg_studio_director', 'gg_front_desk', 'gg_instructor', 'gg_client' ];

	/**
	 * True when every role on the account is a Gather Grove role (and it has
	 * at least one), and the account cannot manage the site. An account with
	 * no roles at all is NOT plugin-managed: WordPress treats a role-less user
	 * as a real account too.
	 */
	public static function is_plugin_managed( WP_User $user ): bool {
		$roles = array_values( array_filter( array_map( 'strval', (array) $user->roles ) ) );
		if ( [] === $roles ) {
			return false;
		}
		if ( [] !== array_diff( $roles, self::ROLES ) ) {
			return false;
		}
		// Belt and braces: a plugin role granted manage_options by another
		// plugin is still a site manager.
		return ! user_can( $user, 'manage_options' ) && ! user_can( $user, 'delete_users' );
	}

	/**
	 * WordPress capabilities that make an account staff, on top of every
	 * Gather Grove capability ({@see Capabilities::CAPS}).
	 */
	private const STAFF_WP_CAPS = [ 'manage_options', 'edit_posts', 'list_users' ];

	/**
	 * Whether this account belongs to staff: any Gather Grove role other than
	 * Client, or any capability beyond what a client has. The one answer for
	 * the Front Desk's "leave a colleague's account alone" (DeskClientEdit)
	 * and for keeping magic-link sign-in to members (AuthController).
	 */
	public static function is_staff_account( WP_User $user ): bool {
		if ( [] !== array_intersect( (array) $user->roles, array_diff( self::ROLES, [ 'gg_client' ] ) ) ) {
			return true;
		}
		foreach ( array_merge( self::STAFF_WP_CAPS, Capabilities::CAPS ) as $cap ) {
			if ( user_can( $user, $cap ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a "you control this mailbox" proof must NOT sign this account in.
	 *
	 * Administrators, staff accounts and two-factor-protected accounts sign in
	 * with their password (and code) only: a mailbox is one factor, and for
	 * those accounts it is not enough. Used by every route that signs someone
	 * in from an emailed link: magic links (1.278.5) and the free course
	 * claim (security audit 2026-11-19, L-B1).
	 */
	public static function refuses_mailbox_sign_in( \WP_User $user ): bool {
		return user_can( $user, 'manage_options' )
			|| self::is_staff_account( $user )
			|| TwoFactorLogin::protects( $user );
	}
}
