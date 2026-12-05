<?php
/**
 * Wipes all Gather Grove data — used by the Factory Reset admin page and
 * the opt-in branch of uninstall.php. Single source of truth so both paths
 * stay in sync as the schema evolves.
 *
 * The service is intentionally self-contained: it does not depend on
 * SettingsManager, the Plugin singleton, or any class hooked on
 * plugins_loaded — uninstall.php runs in a stripped-down WordPress context
 * where those may not be available.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

use GatherGrove\Booking\Models\DbTables;

defined( 'ABSPATH' ) || exit;

final class FactoryResetService {

	/**
	 * Prefixes of options and cron hooks that belong to the OTHER Gather Grove
	 * plugins (rule 205). Booking's sweep never deletes these — before 1.247.1
	 * it deleted every `gather_grove_%` option, which took Forms' Stripe keys,
	 * Notion Sync's connection and every sibling's settings with it.
	 */
	public const SIBLING_PREFIXES = [
		'gather_grove_forms_',
		'gather_grove_communities_',
		'gather_grove_courses_',
		'gather_grove_companion_',
		'gather_grove_notion_sync_',
		'gather_grove_pulse_',
		'gather_grove_migrate_',
	];

	/**
	 * Options gather-grove-core owns and every plugin shares: the brand,
	 * email styles, marketing identity (CAN-SPAM address), the suite's mail
	 * connection and its credential vault. Removed only when no other Gather
	 * Grove plugin is installed (rule 205).
	 */
	public const CORE_OPTIONS = [
		'gather_grove_branding',
		'gather_grove_style',
		'gather_grove_email',
		'gather_grove_marketing',
		'gather_grove_brand_variables_initialized',
		'gather_grove_reports_cache_gen',
		'gather_grove_mail_connection',
		'gather_grove_mail_webhook_token',
		'gather_grove_messages_handback',
	];

	/** Prefixes of core-owned options (same rule as CORE_OPTIONS). */
	public const CORE_PREFIXES = [
		'gather_grove_core_',
		'gather_grove_vault_',
		'gather_grove_message_edits_',
	];

	/** @var list<string>|null Test seam: the other Gather Grove plugins "installed". */
	private static ?array $siblings_for_testing = null;

	/**
	 * Custom post types.
	 */
	public const POST_TYPES = [
		'ggrove_class',
		'ggrove_instructor',
		'ggrove_location',
		'ggrove_package',
		'ggrove_invoice',
		'ggrove_waiver',
		'ggrove_opt_consent',
	];

	/**
	 * Custom taxonomies.
	 */
	public const TAXONOMIES = [
		'ggrove_class_type',
		'ggrove_class_category',
		'ggrove_class_level',
	];

	/**
	 * Cron hook names registered by the plugin. Cleared on reset so they
	 * don't fire against a stripped DB. wipe_all() also clears every other
	 * scheduled `gather_grove_*` hook that isn't a sibling's, so a job added
	 * later is never left firing against dropped tables.
	 */
	public const CRON_HOOKS = [
		'gather_grove_generate_sessions',
		'gather_grove_extend_session_horizon',
		'gather_grove_complete_past_sessions',
		'gather_grove_expire_invoices',
		'gather_grove_cleanup_pending_bookings',
		'gather_grove_expire_waitlist_notifications',
		'gather_grove_send_reminders',
		'gather_grove_instructor_daily_digest',
		'gather_grove_instructor_weekly_digest',
	];

	/**
	 * Plugin role slugs.
	 */
	public const ROLES = [ 'gg_admin', 'gg_manager', 'gg_studio_director', 'gg_front_desk', 'gg_instructor', 'gg_client' ];

	/**
	 * Plugin capabilities granted to the administrator role.
	 */
	public const CAPS = [
		'gg_manage_classes',
		'gg_manage_bookings',
		'gg_manage_clients',
		'gg_manage_settings',
		'gg_view_reports',
		'gg_manage_sessions',
		'gg_checkin_attendance',
		'gg_manage_catalog',
		'gg_manage_waivers',
		'gg_manage_closures',
		'gg_work_front_desk',
	];

	/**
	 * Returns counts for everything a reset would destroy. Used by the
	 * confirmation page so studio owners can see exactly what they're about
	 * to lose.
	 *
	 * Numbers are best-effort — missing tables return 0 rather than
	 * throwing.
	 *
	 * @return array<string, int|string>
	 */
	public static function get_inventory(): array {
		global $wpdb;

		$inventory = [];

		// Keyed `gg_<entity>` (the page's labels); the real name comes from
		// DbTables, which knows the post-rename `wp_gg_booking_*` form.
		$table_map = DbTables::all();
		foreach ( array_keys( $table_map ) as $entity ) {
			$full   = $table_map[ $entity ] ?? ( $wpdb->prefix . 'gg_' . $entity );
			$exists = (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $full ) );
			$inventory[ 'gg_' . $entity ] = ( $exists === $full )
				? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $full ) )
				: 0;
		}

		foreach ( self::POST_TYPES as $cpt ) {
			$inventory[ $cpt ] = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s",
					$cpt
				)
			);
		}

		// Sum of revenue-positive transactions, used for the confirmation
		// banner. Excludes refunds/cancellations/promo discounts.
		$tx_table = DbTables::transactions();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$tx_exists = (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $tx_table ) );
		if ( $tx_exists === $tx_table ) {
			$total = $wpdb->get_var( $wpdb->prepare(
				"SELECT COALESCE( SUM( amount ), 0 ) FROM %i WHERE amount > 0", $tx_table ));
			$inventory['transactions_total'] = number_format( (float) $total, 2, '.', ',' );
		} else {
			$inventory['transactions_total'] = '0.00';
		}

		// Count of WP users that the opt-in user-deletion branch would
		// actually remove (matches delete_plugin_users()'s filters). Lets
		// the modal show "Also delete N WP user accounts" precisely instead
		// of a vague "users created by Gather Grove".
		$inventory['deletable_users'] = self::count_deletable_plugin_users();

		return $inventory;
	}

	/**
	 * Counts WP users eligible for opt-in deletion. Mirrors the filter
	 * logic in delete_plugin_users() so the inventory shown in the modal
	 * matches what the wipe will actually delete.
	 */
	private static function count_deletable_plugin_users(): int {
		$current_user_id = get_current_user_id();
		$plugin_roles    = self::ROLES;

		$candidates = get_users( [
			'role__in' => $plugin_roles,
			'fields'   => [ 'ID' ],
		] );

		$count = 0;
		foreach ( $candidates as $row ) {
			$user_id = (int) $row->ID;
			if ( $user_id === $current_user_id ) {
				continue;
			}
			$user = get_userdata( $user_id );
			if ( ! $user ) {
				continue;
			}
			$roles = (array) $user->roles;
			if ( in_array( 'administrator', $roles, true ) ) {
				continue;
			}
			if ( ! empty( array_diff( $roles, $plugin_roles ) ) ) {
				continue;
			}
			$count++;
		}

		return $count;
	}

	/**
	 * Performs the destructive wipe. Returns a manifest of what was
	 * actually removed so the caller can show a meaningful confirmation.
	 *
	 * Order matters: cron events first (so jobs don't fire mid-wipe),
	 * then posts/terms (their delete hooks may touch tables), then tables,
	 * then options/transients, then plugin-created users (opt-in), then
	 * roles, then the uploads dir.
	 *
	 * Plugin-user deletion is opt-in because WP user accounts may have
	 * relationships outside Gather Grove (newsletter subs, comments, posts
	 * authored, other plugins' data). When enabled, only users whose role
	 * set is a strict subset of the plugin's own roles are removed — never
	 * administrators, never the acting user, never users who hold any
	 * non-plugin role.
	 *
	 * @param bool $delete_plugin_users Opt-in: delete WP users whose only
	 *                                  roles are gg_client / gg_instructor /
	 *                                  gg_admin / gg_manager.
	 * @return array<string, int>  Manifest counts.
	 */
	public static function wipe_all( bool $delete_plugin_users = false ): array {
		global $wpdb;

		$manifest = [
			'cron_hooks_cleared' => 0,
			'posts_deleted'      => 0,
			'terms_deleted'      => 0,
			'tables_dropped'     => 0,
			'options_deleted'    => 0,
			'transients_deleted' => 0,
			'user_meta_deleted'  => 0,
			'users_deleted'      => 0,
			'uploads_removed'    => 0,
		];

		$keep_shared = [] !== self::other_gather_grove_plugins();

		// 1. Cron events --------------------------------------------------
		$hooks = self::CRON_HOOKS;
		foreach ( (array) _get_cron_array() as $events ) {
			foreach ( array_keys( (array) $events ) as $hook ) {
				if ( 0 === strpos( (string) $hook, 'gather_grove_' ) && self::is_booking_name( (string) $hook, true ) ) {
					$hooks[] = (string) $hook;
				}
			}
		}
		foreach ( array_unique( $hooks ) as $hook ) {
			wp_clear_scheduled_hook( $hook );
			$manifest['cron_hooks_cleared']++;
		}

		// 2. Custom post types -------------------------------------------
		// force_delete=true skips the trash so post meta + term
		// relationships are cleaned up by core.
		foreach ( self::POST_TYPES as $cpt ) {
			$ids = get_posts( [
				'post_type'      => $cpt,
				'post_status'    => 'any',
				'numberposts'    => -1,
				'fields'         => 'ids',
				'suppress_filters' => false,
			] );
			foreach ( $ids as $id ) {
				if ( wp_delete_post( (int) $id, true ) ) {
					$manifest['posts_deleted']++;
				}
			}
		}

		// Invoices use custom post statuses that get_posts may filter out
		// with post_status='any'. Sweep any survivors directly.
		$invoice_survivors = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = %s",
				'ggrove_invoice'
			)
		);
		foreach ( $invoice_survivors as $id ) {
			if ( wp_delete_post( (int) $id, true ) ) {
				$manifest['posts_deleted']++;
			}
		}

		// 3. Custom taxonomy terms ---------------------------------------
		foreach ( self::TAXONOMIES as $tax ) {
			$terms = get_terms( [
				'taxonomy'   => $tax,
				'hide_empty' => false,
				'fields'     => 'ids',
			] );
			if ( is_array( $terms ) ) {
				foreach ( $terms as $term_id ) {
					if ( wp_delete_term( (int) $term_id, $tax ) === true ) {
						$manifest['terms_deleted']++;
					}
				}
			}
		}

		// 4. Custom tables ------------------------------------------------
		// Every Booking table, by its current name. Before 1.247.1 this was a
		// hand list of 12 legacy `wp_gg_*` names: after the table rename
		// (`wp_gg_booking_*`) it dropped nothing at all.
		$table_map = DbTables::all();
		foreach ( array_keys( $table_map ) as $entity ) {
			$full   = $table_map[ $entity ] ?? ( $wpdb->prefix . 'gg_' . $entity );
			$result = $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $full ) );
			if ( false !== $result ) {
				$manifest['tables_dropped']++;
			}
		}

		// 5. Plugin options ----------------------------------------------
		// Explicit list of known option keys plus a LIKE sweep for
		// migration flags and any future gather_grove_* additions.
		$known_options = [
			'gather_grove_version',
			'gather_grove_db_version',
			'gather_grove_general',
			'gather_grove_booking',
			'gather_grove_notifications',
			'gather_grove_payments',
		];
		foreach ( $known_options as $opt ) {
			if ( delete_option( $opt ) ) {
				$manifest['options_deleted']++;
			}
		}

		// Sweep any other gather_grove_* / gg_migration_* options.
		$other = $wpdb->get_col(
			"SELECT option_name FROM {$wpdb->options}
			 WHERE option_name LIKE 'gather_grove\\_%'
			    OR option_name LIKE 'gg\\_migration\\_%'"
		);
		foreach ( $other as $opt ) {
			// Never another plugin's options; core's shared ones only when
			// Booking is the last Gather Grove plugin here (rule 205).
			if ( ! self::is_booking_name( (string) $opt, $keep_shared ) ) {
				continue;
			}
			if ( delete_option( $opt ) ) {
				$manifest['options_deleted']++;
			}
		}

		// 6. Plugin transients -------------------------------------------
		// Booking suppressors and any other gg_-prefixed transients.
		$transient_rows = (int) $wpdb->query(
			"DELETE FROM {$wpdb->options}
			 WHERE option_name LIKE '\\_transient\\_gg\\_%'
			    OR option_name LIKE '\\_transient\\_timeout\\_gg\\_%'"
		);
		$manifest['transients_deleted'] = max( 0, $transient_rows );

		// 7. User meta written by the plugin -----------------------------
		// _gather_grove_gift_welcome_pending is the only user-scoped meta we set.
		$user_meta_rows = (int) $wpdb->query(
			"DELETE FROM {$wpdb->usermeta}
			 WHERE meta_key = '_gather_grove_gift_welcome_pending'"
		);
		$manifest['user_meta_deleted'] = max( 0, $user_meta_rows );

		// 8. Plugin-created WP users (opt-in) ----------------------------
		// Must run BEFORE role removal so we can still query users by role.
		// Reassigns any authored content to the acting admin so deletion
		// never destroys posts/comments outside the plugin.
		if ( $delete_plugin_users ) {
			// Booking's tables are gone by now: its member-deletion
			// subscribers (rule 216) must not run against them.
			$manifest['users_deleted'] = MemberDeletionGuard::quietly( static fn(): int => self::delete_plugin_users() );
		}

		// 9. Roles + caps -------------------------------------------------
		// The gg roles carry every sibling's capabilities too (Communities,
		// Courses, Forms, Pulse grant onto them); removing them while another
		// Gather Grove plugin is installed leaves every member and staff user
		// holding a role that no longer exists (rule 205).
		if ( ! $keep_shared ) {
			foreach ( self::ROLES as $role ) {
				remove_role( $role );
			}
		}
		$administrator = get_role( 'administrator' );
		if ( $administrator ) {
			foreach ( self::CAPS as $cap ) {
				$administrator->remove_cap( $cap );
			}
		}

		// 10. Private uploads directory ---------------------------------
		// wp-content/uploads/gather-grove-booking/client-docs/{client_id}/...
		$uploads = wp_upload_dir();
		if ( ! empty( $uploads['basedir'] ) ) {
			$gg_dir = trailingslashit( $uploads['basedir'] ) . 'gather-grove-booking';
			if ( is_dir( $gg_dir ) ) {
				$manifest['uploads_removed'] = self::rrmdir( $gg_dir );
			}
		}

		// 11. Flush rewrites so invoice public-view rules disappear.
		flush_rewrite_rules( false );

		return $manifest;
	}

	/**
	 * Names (Plugin Name header) of the other Gather Grove plugins installed
	 * on this site, active or not — a deactivated sibling still owns its data
	 * and still expects the shared roles when it comes back.
	 *
	 * @return list<string>
	 */
	public static function other_gather_grove_plugins(): array {
		if ( null !== self::$siblings_for_testing ) {
			return self::$siblings_for_testing;
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$names = [];
		foreach ( get_plugins() as $data ) {
			$domain = (string) ( $data['TextDomain'] ?? '' );
			if ( 0 === strpos( $domain, 'gather-grove-' ) && 'gather-grove-booking' !== $domain ) {
				$names[] = (string) ( $data['Name'] ?? $domain );
			}
		}

		return $names;
	}

	/** @param list<string>|null $names */
	public static function set_siblings_for_testing( ?array $names ): void {
		self::$siblings_for_testing = $names;
	}

	/**
	 * Whether a `gather_grove_*` option or cron hook is Booking's to remove.
	 * Never a sibling's; a core-owned one only when $keep_shared is false.
	 */
	private static function is_booking_name( string $name, bool $keep_shared ): bool {
		foreach ( self::SIBLING_PREFIXES as $prefix ) {
			if ( 0 === strpos( $name, $prefix ) ) {
				return false;
			}
		}
		if ( ! $keep_shared ) {
			return true;
		}
		if ( in_array( $name, self::CORE_OPTIONS, true ) ) {
			return false;
		}
		foreach ( self::CORE_PREFIXES as $prefix ) {
			if ( 0 === strpos( $name, $prefix ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Deletes WP users whose role set is a strict subset of the plugin's
	 * own roles. Returns the number of users actually deleted.
	 *
	 * Skips: the acting user, anyone with `administrator`, anyone with any
	 * role outside the plugin's own four. Authored content is reassigned
	 * to the acting user (or the first available admin) so deletion can
	 * never destroy posts/comments belonging to other plugins.
	 *
	 * Runs only when wipe_all() is called with $delete_plugin_users=true,
	 * which the in-app Factory Reset modal exposes as an explicit checkbox.
	 * Never invoked from uninstall.php.
	 */
	private static function delete_plugin_users(): int {
		// wp_delete_user() lives in wp-admin/includes/user.php. The Factory
		// Reset AJAX handler runs in admin context where this is normally
		// available, but include defensively in case the call site changes.
		if ( ! function_exists( 'wp_delete_user' ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
		}

		$current_user_id = get_current_user_id();

		// Reassign destination: acting admin if they exist and aren't being
		// deleted, otherwise the oldest remaining administrator. Null only
		// if no admin exists at all (which would be a broken install).
		$reassign_to = $current_user_id ?: null;
		if ( ! $reassign_to ) {
			$admins = get_users( [
				'role'    => 'administrator',
				'number'  => 1,
				'orderby' => 'ID',
				'order'   => 'ASC',
				'fields'  => 'ID',
			] );
			$reassign_to = ! empty( $admins ) ? (int) $admins[0] : null;
		}

		$plugin_roles = self::ROLES;

		$candidates = get_users( [
			'role__in' => $plugin_roles,
			'fields'   => [ 'ID' ],
		] );

		$deleted = 0;
		foreach ( $candidates as $row ) {
			$user_id = (int) $row->ID;

			// Never delete the acting user — they need their session to
			// receive the success response and continue using wp-admin.
			if ( $user_id === $current_user_id ) {
				continue;
			}

			$user = get_userdata( $user_id );
			if ( ! $user ) {
				continue;
			}

			$roles = (array) $user->roles;

			// Belt-and-suspenders: never touch administrators, even if they
			// also hold a plugin role.
			if ( in_array( 'administrator', $roles, true ) ) {
				continue;
			}

			// Only delete when EVERY role on the user is a plugin role —
			// users with editor/author/subscriber/etc. stay put because
			// they have non-Gather Grove relationships on the site.
			$non_plugin_roles = array_diff( $roles, $plugin_roles );
			if ( ! empty( $non_plugin_roles ) ) {
				continue;
			}

			if ( wp_delete_user( $user_id, $reassign_to ) ) {
				$deleted++;
			}
		}

		return $deleted;
	}

	/**
	 * Recursively removes a directory and its contents. Returns the number
	 * of files deleted (directories are not counted).
	 *
	 * @param string $path Absolute filesystem path.
	 */
	private static function rrmdir( string $path ): int {
		$count = 0;

		if ( ! is_dir( $path ) ) {
			return 0;
		}

		$entries = @scandir( $path );
		if ( false === $entries ) {
			return 0;
		}

		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$full = $path . DIRECTORY_SEPARATOR . $entry;
			if ( is_dir( $full ) && ! is_link( $full ) ) {
				$count += self::rrmdir( $full );
			} else {
				if ( @unlink( $full ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- recursive temp dir cleanup; WP_Filesystem cannot recurse.
					$count++;
				}
			}
		}

		@rmdir( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- recursive temp dir cleanup; WP_Filesystem cannot rmdir.
		return $count;
	}
}
