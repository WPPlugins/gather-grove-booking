<?php
/**
 * Demo-data inventory + purge (Demo Mode, Phase 4b).
 *
 * Counts and removes everything flagged `is_demo = 1` — the synthetic records
 * created while Demo Mode is active (runtime bookings) or by the demo-scope
 * seeder (Phase 4c). This is the customer-facing "Purge Demo Data" engine and
 * the future nightly-reset cron's worker.
 *
 * **Why hard-delete is allowed here (vs Absolute Rule 11).** Rule 11 protects
 * real financial history. Demo rows are synthetic: comp bookings, no real
 * money, no emails sent, explicitly created to be thrown away (the whole Demo
 * Mode design is "experiment, then purge"). Every query in `purge()` is scoped
 * to `is_demo = 1` or to ids derived from `is_demo = 1` rows — it can NEVER
 * touch a real (`is_demo = 0`) record. That invariant is the safety contract.
 *
 * Addresses two findings from the Phase 4a dev-site verification:
 *   1. Demo bookings increment the (real) session's `seats_taken`; purge
 *      decrements it back before deleting the booking.
 *   2. A demo flow can leave flagged `gg_clients` rows + guest WP users +
 *      waitlist entries behind, not just bookings; purge sweeps all of them.
 *
 * @package GatherGrove\Booking
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\Logger;

defined( 'ABSPATH' ) || exit;

final class DemoDataService {

	/** CPTs that carry a `gg_is_demo` post-meta flag (seeder-created). */
	private const DEMO_POST_TYPES = array( 'ggrove_class', 'ggrove_instructor', 'ggrove_location', 'ggrove_room', 'ggrove_package', 'ggrove_service', 'attachment' );

	/** Taxonomies whose demo-flagged terms (gg_is_demo term meta) purge removes. */
	private const DEMO_TAXONOMIES = array( 'ggrove_class_category', 'ggrove_class_type', 'ggrove_class_level' );

	/** Maps a demo post type to its key in the purge result array. */
	private const POST_TYPE_KEYS = array(
		'ggrove_class'      => 'classes',
		'ggrove_instructor' => 'instructors',
		'ggrove_location'   => 'locations',
		'ggrove_room'       => 'rooms',
		'ggrove_package'    => 'package_posts',
		'ggrove_service'    => 'services',
		'attachment'    => 'media',
	);

	/**
	 * Count of demo-flagged records by type, for the "what will be purged"
	 * preview on the Demo card. Cheap COUNT(*) queries + the suppressed-mail
	 * tally.
	 *
	 * @return array<string,int>
	 */
	public static function summary(): array {
		global $wpdb;

		$count = static function ( string $table ): int {
			global $wpdb;
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE is_demo = %d', $table, 1 ) ); // %i-parity: dynamic ($table is the closure's DbTables argument)
		};

		return array(
			'bookings'        => $count( DbTables::bookings() ),
			'clients'         => $count( DbTables::clients() ),
			'sessions'        => $count( DbTables::sessions() ),
			'transactions'    => $count( DbTables::transactions() ),
			'classes'         => self::count_demo_posts( 'ggrove_class' ),
			'instructors'     => self::count_demo_posts( 'ggrove_instructor' ),
			'services'        => self::count_demo_posts( 'ggrove_service' ),
			'suppressed_mail' => DemoMode::get_suppressed_mail()['count'],
		);
	}

	/** True when there is any demo data (rows or CPTs) to purge. */
	public static function has_demo_data(): bool {
		foreach ( self::summary() as $key => $n ) {
			if ( 'suppressed_mail' === $key ) {
				continue; // The mail log alone isn't "data" worth a purge prompt.
			}
			if ( $n > 0 ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Deletes every demo-flagged record. Returns the count actually removed by
	 * type. Idempotent — a second call finds nothing and deletes nothing.
	 *
	 * @return array<string,int>
	 */
	public static function purge(): array {
		global $wpdb;

		$deleted = array(
			'bookings'      => 0,
			'clients'       => 0,
			'sessions'      => 0,
			'transactions'  => 0,
			'attendance'    => 0,
			'waitlist'      => 0,
			'enrollments'   => 0,
			'packages'      => 0,
			'users'         => 0,
			'classes'       => 0,
			'instructors'   => 0,
			'locations'     => 0,
			'rooms'         => 0,
			'package_posts' => 0,
			'services'      => 0,
			'availability'  => 0,
			'media'         => 0,
			'terms'         => 0,
		);

		// --- Demo bookings: give the (real) sessions their seats back, then
		// remove dependent rows, then the bookings themselves. -----------------
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$demo_bookings = $wpdb->get_results(
			$wpdb->prepare( 'SELECT id, session_id, group_size FROM %i WHERE is_demo = %d', DbTables::bookings(), 1 )
		);
		foreach ( (array) $demo_bookings as $b ) {
			$wpdb->query(
				$wpdb->prepare(
					'UPDATE %i
					 SET seats_taken = CASE WHEN seats_taken > %d THEN seats_taken - %d ELSE 0 END, updated_at = UTC_TIMESTAMP()
					 WHERE id = %d',
					DbTables::sessions(),
					max( 1, (int) $b->group_size ),
					max( 1, (int) $b->group_size ),
					(int) $b->session_id
				)
			);
		}
		$booking_ids = array_map( static fn( $b ): int => (int) $b->id, (array) $demo_bookings );
		if ( ! empty( $booking_ids ) ) {
			$list = implode( ',', $booking_ids );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$deleted['attendance'] += (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE FIND_IN_SET( booking_id, %s )', DbTables::attendance(), $list ) );
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$deleted['bookings']     += (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE is_demo = %d', DbTables::bookings(), 1 ) );
		$deleted['transactions'] += (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE is_demo = %d', DbTables::transactions(), 1 ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		// --- Demo clients: dependent rows, the guest WP user, then the row. ----
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$demo_clients = $wpdb->get_results(
			$wpdb->prepare( 'SELECT id, user_id FROM %i WHERE is_demo = %d', DbTables::clients(), 1 )
		);
		$client_ids = array_map( static fn( $c ): int => (int) $c->id, (array) $demo_clients );
		if ( ! empty( $client_ids ) ) {
			$list = implode( ',', $client_ids );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery
			$deleted['packages'] += (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE FIND_IN_SET( client_id, %s )', DbTables::client_packages(), $list ) );
			$deleted['waitlist'] += (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE FIND_IN_SET( client_id, %s )', DbTables::waitlist(), $list ) );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery
		}
		// Delete the guest WP accounts the demo created — and only those: the
		// row is demo-flagged AND every role on the account is a plugin role.
		// An account that also holds a WordPress role is never ours to delete
		// (wp.org Round 12).
		if ( ! function_exists( 'wp_delete_user' ) && defined( 'ABSPATH' ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
		}
		foreach ( (array) $demo_clients as $c ) {
			$uid  = (int) $c->user_id;
			$user = $uid > 0 ? get_userdata( $uid ) : false;
			if ( $user instanceof \WP_User && PluginAccounts::is_plugin_managed( $user ) ) {
				if ( wp_delete_user( $uid, get_current_user_id() ) ) {
					$deleted['users']++;
				}
			}
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$deleted['clients'] += (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE is_demo = %d', DbTables::clients(), 1 ) );

		// The seeded demo Front Desk login (DemoSeeder::DESK_LOGIN) has no
		// client row, so the sweep above never reaches it. It goes with the
		// sandbox: only our login, carrying the seed marker, plugin-managed.
		$desk_uid = (int) username_exists( DemoSeeder::DESK_LOGIN );
		$desk     = $desk_uid > 0 ? get_userdata( $desk_uid ) : false;
		if ( $desk instanceof \WP_User
			&& '' !== (string) get_user_meta( $desk_uid, DemoMode::SEED_USER_META, true )
			&& PluginAccounts::is_plugin_managed( $desk )
			&& wp_delete_user( $desk_uid, get_current_user_id() ) ) {
			$deleted['users']++;
		}

		// --- Demo sessions (seeder-created): sweep any dependents defensively,
		// then the sessions. ---------------------------------------------------
		$demo_session_ids = array_map(
			'intval',
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			(array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE is_demo = %d', DbTables::sessions(), 1 ) )
		);
		if ( ! empty( $demo_session_ids ) ) {
			$list = implode( ',', $demo_session_ids );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery
			$deleted['attendance'] += (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE FIND_IN_SET( session_id, %s )', DbTables::attendance(), $list ) );
			$deleted['waitlist']   += (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE FIND_IN_SET( session_id, %s )', DbTables::waitlist(), $list ) );
			$deleted['bookings']   += (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE FIND_IN_SET( session_id, %s )', DbTables::bookings(), $list ) );
			// Team Teaching: co-instructor junction rows for demo sessions
			// (keyed on session_id; no is_demo flag of their own).
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE FIND_IN_SET( session_id, %s )', DbTables::session_instructors(), $list ) );
			$deleted['sessions']   += (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE FIND_IN_SET( id, %s )', DbTables::sessions(), $list ) );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery
		}

		// --- Enrollment parent rows for demo classes. Capture the demo class ids
		// BEFORE the CPT delete loop removes the posts (child bookings + sessions
		// are already gone via the is_demo sweeps above). -----------------------
		$demo_class_ids = self::demo_post_ids( 'ggrove_class' );
		if ( ! empty( $demo_class_ids ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$deleted['enrollments'] += (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE FIND_IN_SET( class_id, %s )', DbTables::enrollments(), implode( ',', $demo_class_ids ) ) );
		}

		// --- gg_availability rows for demo services. Captured BEFORE the CPT
		// delete loop removes the service posts (availability carries no is_demo
		// flag of its own — it is pinned to the demo service id). ---------------
		$demo_service_ids = self::demo_post_ids( 'ggrove_service' );
		if ( ! empty( $demo_service_ids ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$deleted['availability'] += (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE FIND_IN_SET( service_id, %s )', DbTables::availability(), implode( ',', $demo_service_ids ) ) );
		}

		// --- Demo CPTs (seeder-created): classes, instructors, locations, rooms,
		// packages, and generated media attachments. ---------------------------
		foreach ( self::DEMO_POST_TYPES as $post_type ) {
			$key = self::POST_TYPE_KEYS[ $post_type ] ?? $post_type;
			foreach ( self::demo_post_ids( $post_type ) as $post_id ) {
				if ( wp_delete_post( $post_id, true ) ) {
					$deleted[ $key ]++;
				}
			}
		}

		// --- Demo-flagged taxonomy terms (gg_is_demo term meta). Only remove a
		// term that has NO remaining posts — so a category a real class adopted
		// after the demo seed is never deleted out from under it. The demo CPTs
		// were deleted just above, so a purely-demo term now counts 0. ----------
		foreach ( self::DEMO_TAXONOMIES as $taxonomy ) {
			clean_term_cache( [], $taxonomy );
			$terms = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => false,
					'meta_key'   => 'gg_is_demo', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value' => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				)
			);
			if ( is_array( $terms ) ) {
				foreach ( $terms as $term ) {
					if ( (int) $term->count > 0 ) {
						continue; // A real (or surviving) post still uses it — keep.
					}
					if ( ! is_wp_error( wp_delete_term( (int) $term->term_id, $taxonomy ) ) ) {
						$deleted['terms']++;
					}
				}
			}
		}

		DemoMode::clear_suppressed_mail();

		Logger::info( 'Demo data purged', $deleted );

		return $deleted;
	}

	/**
	 * IDs of demo-flagged posts of a type (gg_is_demo = '1'), any status.
	 *
	 * @return int[]
	 */
	private static function demo_post_ids( string $post_type ): array {
		$query = new \WP_Query(
			array(
				'post_type'      => $post_type,
				'post_status'    => 'any',
				'meta_key'       => 'gg_is_demo',
				'meta_value'     => '1',
				'fields'         => 'ids',
				'posts_per_page' => -1,
				'no_found_rows'  => true,
			)
		);
		return array_map( 'intval', $query->posts );
	}

	/** Count of demo-flagged posts of a type. */
	private static function count_demo_posts( string $post_type ): int {
		return count( self::demo_post_ids( $post_type ) );
	}
}
