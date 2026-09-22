<?php
/**
 * Keeps WP user lifecycle events in sync with the Gather Grove data layer.
 *
 * Two hooks:
 *   - `deleted_user`   — cleans up `gg_instructor_user_id` post_meta and nulls
 *                        `gg_clients.user_id` (the row itself is preserved per
 *                        rule 11 — booking / transaction history stays valid).
 *                        Reclamation on next purchase is handled by
 *                        ClientService::get_or_create().
 *   - `profile_update` — mirrors edited `user_email` / `display_name` from
 *                        wp_users into gg_clients so the admin Clients table,
 *                        transactional emails, and reports don't drift.
 *
 * Extracted from Plugin::boot_user_deletion_cleanup() and
 * Plugin::boot_wp_user_sync() so the bootstrap stays orchestration-only.
 * Behavior preserved one-to-one.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

use GatherGrove\Booking\Models\DbTables;

defined( 'ABSPATH' ) || exit;

final class UserSyncService {

	/**
	 * Wires both lifecycle hooks.
	 */
	public function register_hooks(): void {
		add_action( 'deleted_user',   [ $this, 'on_user_deleted' ], 10, 1 );
		add_action( 'profile_update', [ $this, 'on_profile_update' ], 10, 2 );
	}

	/**
	 * Cleans up Gather Grove links to a WP user when that user is deleted.
	 *
	 * Two cleanups in one hook:
	 *  1. `gg_instructor_user_id` post meta on ggrove_instructor CPTs — deleted so
	 *     the metabox's "Create Login Account" button reappears. Pairs with
	 *     the render-time self-heal in InstructorMetaBox::render() as belt-
	 *     and-suspenders for cases where this hook didn't run (e.g., direct
	 *     DB deletion).
	 *  2. `gg_clients.user_id` — set to NULL (row preserved so booking /
	 *     transaction history keyed on client_id stays intact; never delete
	 *     gg_clients rows per rule 11). Reclamation on next purchase is
	 *     handled by ClientService::get_or_create(), which matches orphan
	 *     rows by email.
	 *
	 * @param int $user_id The WP user ID being deleted.
	 */
	public function on_user_deleted( int $user_id ): void {
		global $wpdb;

		$user_id = (int) $user_id;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s",
				'gg_instructor_user_id',
				(string) $user_id
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			DbTables::clients(),
			[ 'user_id' => null ],
			[ 'user_id' => $user_id ],
			[ '%d' ],
			[ '%d' ]
		);
	}

	/**
	 * Syncs editable WP user fields (email, display_name) into gg_clients.
	 *
	 * WordPress is the source of truth for the login identity, but the plugin
	 * reads `gg_clients.email` and `gg_clients.name` in many places
	 * (admin Clients table, transactional emails, reports) — so a studio owner
	 * editing a user via WP Users → Edit would otherwise leave the two stores
	 * drifted. The hook is a no-op when neither field changed, keeping it
	 * cheap on every profile save.
	 *
	 * @param int             $user_id  The WP user ID being updated.
	 * @param \stdClass|object $old_data Pre-update user data shape from WP core.
	 */
	public function on_profile_update( $user_id, $old_data ): void {
		$user = get_userdata( (int) $user_id );
		if ( ! $user ) {
			return;
		}

		$email_changed = isset( $old_data->user_email ) && $old_data->user_email !== $user->user_email;
		$name_changed  = isset( $old_data->display_name ) && $old_data->display_name !== $user->display_name;

		if ( ! $email_changed && ! $name_changed ) {
			return;
		}

		$fields  = [];
		$formats = [];
		if ( $email_changed ) {
			$fields['email'] = $user->user_email;
			$formats[]       = '%s';
		}
		if ( $name_changed ) {
			$fields['name'] = $user->display_name;
			$formats[]      = '%s';
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			DbTables::clients(),
			$fields,
			[ 'user_id' => (int) $user_id ],
			$formats,
			[ '%d' ]
		);
	}
}
