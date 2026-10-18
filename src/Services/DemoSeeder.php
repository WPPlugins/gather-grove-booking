<?php
/**
 * In-plugin demo studio seeder (Demo Mode).
 *
 * Builds a believable, FULL-BREADTH sample studio from the shared
 * {@see \GatherGrove\Booking\Services\Demo\DemoContent} catalog — 2 locations,
 * 4 rooms, 6 instructors, 10 drop-in/workshop classes (multi-block schedules,
 * rooms, per-block substitute) + an 8-week enrollment course, 3 packages, and
 * 4 appointment services with weekly availability — plus one live example of
 * each headline feature (category colors, a private class, an approval-required
 * class, membership lifecycle, account balances, a comp booking, a substitute
 * instructor, cancelled sessions) and a ready-to-use demo login account.
 *
 * The breadth matches the CLI demo-site seeder (`bin/seed-demo-content.php`),
 * but the VOLUME is bounded — 16 clients and a ~6-week session window — so the
 * whole thing seeds synchronously from an admin button or the reset cron in a
 * few seconds, well within a web-request timeout. (The CLI seeder generates the
 * full ~4-month / ~4k-booking showroom for gathergrove.io.) Both read the same
 * DemoContent catalog so the demo copy can never drift between them.
 *
 * **Every record is flagged `is_demo`** (table rows) or `gg_is_demo` (CPTs +
 * terms + attachments), so {@see DemoDataService::purge()} is the single,
 * complete reset path — the "Seed sample studio" button, the on-toggle-off
 * purge, and the nightly reset all use it. `gg_availability` rows carry no flag
 * of their own; purge removes them by demo service id. Rows are inserted
 * directly (mirrors the Migration writers + the bin/ CLI seeder) so no
 * confirmation emails, capacity races, or notification side-effects fire during
 * seeding. State is derived from the data itself — {@see is_seeded()} checks for
 * demo classes — so there is no option flag to keep in sync with purge.
 *
 * @package GatherGrove\Booking
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

use GatherGrove\Booking\Cron\DemoResetJob;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\Demo\DemoContent;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\Logger;
use GatherGrove\Booking\Utilities\Uuid;

defined( 'ABSPATH' ) || exit;

final class DemoSeeder {

	/** Login + password for the seeded demo client account (public sandbox). */
	public const LOGIN_USER = 'demo';
	public const LOGIN_PASS = 'demo';

	/**
	 * Login for the seeded demo Front Desk account (spec §6.4). Its password
	 * is random: the studio sets one if it wants to share the demo desk. The
	 * account carries DemoMode::SEED_USER_META, so DeskDemoGuard keeps it to
	 * the sample studio's records while Demo Mode is on.
	 */
	public const DESK_LOGIN = 'ggdemo_frontdesk';

	/** Email domain for all seeded accounts. */
	private const EMAIL_DOMAIN = 'demo.gathergrove.test';

	/** Curated palette (mirrors ClassColorHelper::palette()). */
	private const PALETTE = [ '#5c7a5c', '#6b8fa6', '#9b7eb8', '#d4891a', '#a0785a', '#5c7a6b', '#8eb18c', '#c4a484' ];

	/** byday code => PHP weekday name, for schedule projection. */
	private const BYDAY_NAMES = [ 'SU' => 'Sunday', 'MO' => 'Monday', 'TU' => 'Tuesday', 'WE' => 'Wednesday', 'TH' => 'Thursday', 'FR' => 'Friday', 'SA' => 'Saturday' ];

	/**
	 * True when a demo sample studio is already present (demo classes exist).
	 * Derived from data, not an option flag, so a purge automatically resets it.
	 */
	public static function is_seeded(): bool {
		return DemoDataService::summary()['classes'] > 0;
	}

	/** Registers the nightly-reset reseed listener (Phase 4d's DemoResetJob). */
	public function register_hooks(): void {
		add_action( DemoResetJob::RESEED_ACTION, [ self::class, 'on_reseed' ] );
	}

	/** Nightly-reset hook: DemoResetJob purges first, then fires this to refill. */
	public static function on_reseed(): void {
		self::seed( true );
	}

	/** Purge then seed — backs the "Reseed" path on the settings button. */
	public static function reseed( bool $with_media = true ): array {
		DemoDataService::purge();
		return self::seed( true, $with_media );
	}

	/**
	 * Builds the sample studio. No-op (returns ['skipped'=>true]) when already
	 * seeded unless $force is set. Returns a count summary on success.
	 *
	 * @param bool $force      Seed even if a demo studio already exists.
	 * @param bool $with_media Generate placeholder images (default true).
	 * @return array<string,mixed>
	 */
	public static function seed( bool $force = false, bool $with_media = true ): array {
		if ( ! $force && self::is_seeded() ) {
			return [ 'skipped' => true ];
		}

		global $wpdb;
		if ( ! function_exists( 'wp_insert_user' ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
		}

		$tz      = DateTimeHelper::get_site_timezone();
		$tzo     = new \DateTimeZone( $tz );
		$utc     = new \DateTimeZone( 'UTC' );
		$now     = new \DateTimeImmutable( 'now', $utc );
		$now_str = $now->format( 'Y-m-d H:i:s' );

		// Bounded session window: ~2 weeks back, ~4 weeks forward.
		$win_start = $now->sub( new \DateInterval( 'P14D' ) );
		$win_end   = $now->add( new \DateInterval( 'P28D' ) );

		$counts = [ 'classes' => 0, 'instructors' => 0, 'clients' => 0, 'sessions' => 0, 'bookings' => 0, 'transactions' => 0, 'services' => 0 ];

		// --- Local helpers --------------------------------------------------------
		$mk_post = static function ( string $type, string $title, string $content = '' ): int {
			$id = wp_insert_post(
				[ 'post_type' => $type, 'post_status' => 'publish', 'post_title' => $title, 'post_content' => $content ]
			);
			if ( $id && ! is_wp_error( $id ) ) {
				update_post_meta( (int) $id, 'gg_is_demo', '1' );
				return (int) $id;
			}
			return 0;
		};

		$mk_term = static function ( string $tax, string $name ): int {
			$existing = get_term_by( 'name', $name, $tax );
			if ( $existing instanceof \WP_Term ) {
				return (int) $existing->term_id;
			}
			$res = wp_insert_term( $name, $tax );
			if ( is_wp_error( $res ) ) {
				return 0;
			}
			$tid = (int) $res['term_id'];
			update_term_meta( $tid, 'gg_is_demo', '1' );
			return $tid;
		};

		$txn = static function ( array $row ) use ( $wpdb ): int {
			$row = array_merge(
				[ 'uuid' => Uuid::generate(), 'type' => 'booking_payment', 'client_id' => 0, 'booking_id' => null, 'package_id' => null, 'client_package_id' => null, 'amount' => 0.0, 'currency' => 'USD', 'status' => 'completed', 'payment_method' => 'card', 'description' => '', 'meta' => null, 'is_demo' => 1, 'created_at' => gmdate( 'Y-m-d H:i:s' ) ],
				$row
			);
			$fmts = [ 'uuid' => '%s', 'type' => '%s', 'client_id' => '%d', 'booking_id' => '%d', 'package_id' => '%d', 'client_package_id' => '%d', 'amount' => '%f', 'currency' => '%s', 'status' => '%s', 'payment_method' => '%s', 'description' => '%s', 'meta' => '%s', 'is_demo' => '%d', 'created_at' => '%s' ];
			$data = $f = [];
			foreach ( $fmts as $k => $fmt ) {
				if ( null === $row[ $k ] ) {
					continue;
				}
				$data[ $k ] = $row[ $k ];
				$f[]        = $fmt;
			}
			$wpdb->insert( DbTables::transactions(), $data, $f );
			return (int) $wpdb->insert_id;
		};

		$book = static function ( int $session_id, int $client_id, array $a ) use ( $wpdb ): int {
			$a = array_merge(
				[ 'booking_type' => 'dropin', 'client_package_id' => null, 'group_size' => 1, 'amount_paid' => 0.0, 'payment_status' => 'paid', 'payment_method' => 'card', 'transaction_id' => 'demo', 'status' => 'confirmed', 'created_at' => gmdate( 'Y-m-d H:i:s' ) ],
				$a
			);
			$wpdb->insert(
				DbTables::bookings(),
				[ 'uuid' => Uuid::generate(), 'session_id' => $session_id, 'client_id' => $client_id, 'booking_type' => $a['booking_type'], 'client_package_id' => $a['client_package_id'], 'group_size' => $a['group_size'], 'amount_paid' => $a['amount_paid'], 'currency' => 'USD', 'payment_status' => $a['payment_status'], 'payment_method' => $a['payment_method'], 'transaction_id' => $a['transaction_id'], 'status' => $a['status'], 'tnc_accepted' => 1, 'is_demo' => 1, 'created_at' => $a['created_at'], 'updated_at' => $a['created_at'] ],
				[ '%s', '%d', '%d', '%s', $a['client_package_id'] ? '%d' : '%s', '%d', '%f', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s' ]
			);
			return (int) $wpdb->insert_id;
		};

		$bump = static function ( int $session_id, int $n ) use ( $wpdb ): void {
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET seats_taken = seats_taken + %d WHERE id = %d', DbTables::sessions(), $n, $session_id ) );
		};

		// --- Locations + rooms (from the shared DemoContent catalog) --------------
		$location_ids = [];
		foreach ( DemoContent::locations() as $loc_key => $loc ) {
			$lid = $mk_post( 'ggrove_location', $loc['title'] );
			update_post_meta( $lid, 'gg_location_description', $loc['description'] );
			update_post_meta( $lid, 'gg_location_city', $loc['city'] );
			update_post_meta( $lid, 'gg_location_timezone', $tz );
			$location_ids[ $loc_key ] = $lid;
		}
		$location_id = (int) ( $location_ids['grove'] ?? (int) array_values( $location_ids )[0] );

		$rooms = [];
		foreach ( DemoContent::rooms() as $room_name => $room_spec ) {
			$room_loc = (int) ( $location_ids[ $room_spec['location'] ] ?? $location_id );
			$rid      = $mk_post( 'ggrove_room', $room_name );
			update_post_meta( $rid, 'gg_room_location_id', $room_loc );
			update_post_meta( $rid, 'gg_room_description', $room_spec['description'] );
			$rooms[ $room_name ] = [ 'id' => $rid, 'loc' => $room_loc ];
		}

		// --- Instructors (from the catalog) ---------------------------------------
		$instructors = [];
		$pi          = 0;
		foreach ( DemoContent::instructors() as $name => $bio ) {
			$pid = $mk_post( 'ggrove_instructor', $name, $bio );
			update_post_meta( $pid, 'gg_instructor_bio', $bio );
			$slug = sanitize_title( $name );
			$uid  = self::make_user( 'ggdemo_' . $slug, $slug . '@' . self::EMAIL_DOMAIN, $name, 'gg_instructor', wp_generate_password( 20 ) );
			if ( $uid > 0 ) {
				update_post_meta( $pid, 'gg_instructor_user_id', $uid );
			}
			if ( $with_media ) {
				$initials = '';
				foreach ( explode( ' ', $name ) as $part ) {
					$initials .= mb_substr( $part, 0, 1 );
				}
				$att = self::make_image( strtoupper( $initials ), $name, self::PALETTE[ $pi % count( self::PALETTE ) ], 600, 600, $name );
				if ( $att ) {
					set_post_thumbnail( $pid, $att );
					update_post_meta( $pid, 'gg_instructor_photo_id', $att );
				}
			}
			$instructors[ $name ] = $pid;
			++$pi;
			++$counts['instructors'];
		}

		// --- Categories (distinct colors, derived from the catalog) ---------------
		$category_colors = [];
		foreach ( DemoContent::classes() as $__c ) {
			if ( ! isset( $category_colors[ $__c['category'] ] ) ) {
				$category_colors[ $__c['category'] ] = self::PALETTE[ count( $category_colors ) % count( self::PALETTE ) ];
			}
		}
		$course_cat = DemoContent::course()['category'];
		if ( ! isset( $category_colors[ $course_cat ] ) ) {
			$category_colors[ $course_cat ] = self::PALETTE[ count( $category_colors ) % count( self::PALETTE ) ];
		}
		foreach ( $category_colors as $cat => $hex ) {
			$tid = $mk_term( 'ggrove_class_category', $cat );
			if ( $tid ) {
				update_term_meta( $tid, 'gg_category_color', $hex );
			}
		}

		// --- Classes (full catalog) + sessions over the bounded window ------------
		$classes      = [];
		$approval_cid = 0;
		$ci           = 0;
		foreach ( DemoContent::classes() as $d ) {
			$cid = $mk_post( 'ggrove_class', $d['title'], $d['desc'] );
			update_post_meta( $cid, 'gg_class_description', $d['desc'] );
			wp_set_post_terms( $cid, [ $mk_term( 'ggrove_class_category', $d['category'] ) ], 'ggrove_class_category' );
			wp_set_post_terms( $cid, [ $mk_term( 'ggrove_class_type', $d['type'] ) ], 'ggrove_class_type' );
			wp_set_post_terms( $cid, [ $mk_term( 'ggrove_class_level', $d['level'] ) ], 'ggrove_class_level' );

			$instr_id = (int) ( $instructors[ $d['instructor'] ] ?? (int) array_values( $instructors )[0] );
			$room     = $rooms[ $d['room'] ] ?? null;
			$room_id  = (int) ( $room['id'] ?? 0 );
			$loc_id   = (int) ( $room['loc'] ?? $location_id ); // room determines the location

			update_post_meta( $cid, 'gg_class_status', 'active' );
			update_post_meta( $cid, 'gg_class_mode', 'dropin' );
			update_post_meta( $cid, 'gg_class_duration_minutes', (int) $d['duration'] );
			update_post_meta( $cid, 'gg_class_capacity', (int) $d['capacity'] );
			update_post_meta( $cid, 'gg_class_price_dropin', number_format( (float) $d['price'], 2, '.', '' ) );
			update_post_meta( $cid, 'gg_class_instructor_id', $instr_id );
			update_post_meta( $cid, 'gg_class_location_id', $loc_id );
			update_post_meta( $cid, 'gg_class_room_id', $room_id );
			if ( ! empty( $d['group'] ) ) {
				update_post_meta( $cid, 'gg_class_allow_group_booking', '1' );
				update_post_meta( $cid, 'gg_class_max_group_size', 3 );
			}
			if ( ! empty( $d['pwyw'] ) ) {
				update_post_meta( $cid, 'gg_class_pwyw_enabled', '1' );
				update_post_meta( $cid, 'gg_class_pwyw_min', number_format( (float) $d['pwyw'][0], 2, '.', '' ) );
				update_post_meta( $cid, 'gg_class_pwyw_max', number_format( (float) $d['pwyw'][1], 2, '.', '' ) );
			}
			// Feature examples (the catalog carries no private/approval flags —
			// those are applied here, like the CLI seeder's richness pass).
			if ( 'Sunbarrow Restorative' === $d['title'] ) {
				update_post_meta( $cid, 'gg_class_is_private', '1' );
			}
			if ( 'Wildwater Breathwork' === $d['title'] ) {
				update_post_meta( $cid, 'gg_class_requires_approval', '1' );
				$approval_cid = $cid;
			}

			// Schedule blocks + sessions. Each catalog block is
			// [ [byday...], hour, minute, ?per_block_instructor, ?freq ].
			$blocks_meta = [];
			$sessions    = [];
			foreach ( $d['blocks'] as $bi => $blk ) {
				$days      = $blk[0];
				$hr        = (int) $blk[1];
				$mn        = (int) ( $blk[2] ?? 0 );
				$sub_name  = $blk[3] ?? null;
				$freq      = $blk[4] ?? 'WEEKLY';
				$blk_instr = $sub_name ? (int) ( $instructors[ $sub_name ] ?? $instr_id ) : $instr_id;
				$blk_id    = 0 === $bi ? 'primary' : 'block-' . ( $bi + 1 );
				$step_days = 'MONTHLY' === $freq ? 28 : 7;

				$blocks_meta[] = [
					'id'            => $blk_id,
					'label'         => $d['title'],
					'rrule'         => [ 'freq' => $freq, 'byhour' => [ $hr ], 'byminute' => [ $mn ], 'duration_minutes' => (int) $d['duration'], 'until' => null, 'byday' => $days ],
					'instructor_id' => $sub_name ? $blk_instr : null,
					'location_id'   => null,
					'room_id'       => null,
					'capacity'      => null,
					'start_date'    => $win_start->format( 'Y-m-d' ),
				];

				foreach ( $days as $byday ) {
					$wname  = self::BYDAY_NAMES[ $byday ] ?? 'Monday';
					$cursor = new \DateTime( $win_start->format( 'Y-m-d' ) . ' 00:00:00', $tzo );
					$cursor->modify( 'this ' . $wname );
					$end_local = new \DateTime( $win_end->format( 'Y-m-d' ) . ' 23:59:59', $tzo );
					while ( $cursor <= $end_local ) {
						$local = ( clone $cursor )->setTime( $hr, $mn );
						$occ   = ( clone $local )->setTimezone( $utc );
						$sstr  = $occ->format( 'Y-m-d H:i:s' );
						$estr  = ( clone $occ )->modify( '+' . (int) $d['duration'] . ' minutes' )->format( 'Y-m-d H:i:s' );
						$past  = $sstr < $now_str;
						$sid   = self::insert_session( $wpdb, [ 'class_id' => $cid, 'instructor_id' => $blk_instr, 'location_id' => $loc_id, 'room_id' => $room_id, 'start' => $sstr, 'end' => $estr, 'capacity' => (int) $d['capacity'], 'status' => $past ? 'completed' : 'scheduled', 'block_id' => $blk_id, 'created_at' => $win_start->format( 'Y-m-d H:i:s' ) ] );
						$sessions[] = [ 'id' => $sid, 'past' => $past, 'start' => $sstr ];
						++$counts['sessions'];
						$cursor->modify( '+' . $step_days . ' days' );
					}
				}
			}
			update_post_meta( $cid, 'gg_class_schedule_blocks', wp_json_encode( $blocks_meta, JSON_UNESCAPED_UNICODE ) );

			// Team Teaching: seed co-instructors when the catalog lists them.
			// The seeder inserts sessions directly (not via SessionGenerator),
			// so stamp the class meta + each session's junction explicitly.
			if ( ! empty( $d['co_instructors'] ) ) {
				$co_ids = [];
				foreach ( (array) $d['co_instructors'] as $co_name ) {
					$co_pid = (int) ( $instructors[ $co_name ] ?? 0 );
					if ( $co_pid > 0 && $co_pid !== $instr_id ) {
						$co_ids[] = $co_pid;
					}
				}
				if ( ! empty( $co_ids ) ) {
					update_post_meta( $cid, 'gg_class_co_instructor_ids', wp_json_encode( $co_ids, JSON_UNESCAPED_UNICODE ) );
					foreach ( $sessions as $__s ) {
						\GatherGrove\Booking\Services\SessionInstructors::set_session_team( (int) $__s['id'], $co_ids );
					}
				}
			}

			if ( $with_media ) {
				$flyer = self::make_image( strtoupper( substr( $d['title'], 0, 2 ) ), $d['title'], $category_colors[ $d['category'] ] ?? self::PALETTE[ $ci % count( self::PALETTE ) ], 1200, 630, $d['title'] . ' Flyer' );
				if ( $flyer ) {
					set_post_thumbnail( $cid, $flyer );
					update_post_meta( $cid, 'gg_class_flyer_id', $flyer );
				}
			}

			$classes[] = [ 'id' => $cid, 'def' => $d, 'sessions' => $sessions ];
			++$ci;
			++$counts['classes'];
		}

		// --- Packages (from the catalog) ------------------------------------------
		$pkg_defs  = DemoContent::packages();
		$pk        = $pkg_defs['class_pack'];
		$pack_id   = $mk_post( 'ggrove_package', $pk['title'], $pk['description'] );
		update_post_meta( $pack_id, 'gg_package_description', $pk['description'] );
		update_post_meta( $pack_id, 'gg_package_type', $pk['type'] );
		update_post_meta( $pack_id, 'gg_package_price', $pk['price'] );
		update_post_meta( $pack_id, 'gg_package_sessions', $pk['sessions'] );
		update_post_meta( $pack_id, 'gg_package_validity_days', $pk['validity_days'] );

		$pk        = $pkg_defs['membership'];
		$member_id = $mk_post( 'ggrove_package', $pk['title'], $pk['description'] );
		update_post_meta( $member_id, 'gg_package_description', $pk['description'] );
		update_post_meta( $member_id, 'gg_package_type', $pk['type'] );
		update_post_meta( $member_id, 'gg_package_price', $pk['price'] );
		update_post_meta( $member_id, 'gg_package_billing_interval', $pk['billing_interval'] );
		update_post_meta( $member_id, 'gg_package_membership_sessions', $pk['membership_sessions'] );

		$pk       = $pkg_defs['trial'];
		$trial_id = $mk_post( 'ggrove_package', $pk['title'], $pk['description'] );
		update_post_meta( $trial_id, 'gg_package_description', $pk['description'] );
		update_post_meta( $trial_id, 'gg_package_type', $pk['type'] );
		update_post_meta( $trial_id, 'gg_package_price', $pk['price'] );
		update_post_meta( $trial_id, 'gg_package_sessions', $pk['sessions'] );
		update_post_meta( $trial_id, 'gg_package_validity_days', $pk['validity_days'] );

		// --- Clients (incl. the demo login account at index 0) --------------------
		$first = [ 'Maya', 'Theo', 'Ash', 'Nina', 'Rowan', 'Lila', 'Sam', 'Iris', 'Kai', 'Vera', 'Jonah', 'Elise', 'Marco', 'Priya', 'Owen', 'Tess' ];
		$last  = [ 'Brook', 'Vance', 'Okafor', 'Reyes', 'Lindqvist', 'Hart', 'Nakamura', 'Bauer', 'Cruz', 'Adeyemi', 'Stone', 'Park', 'Voss', 'Mercer', 'Hollis', 'Ferro' ];
		$clients = [];
		for ( $i = 0; $i < 16; $i++ ) {
			$is_login = ( 0 === $i );
			$name     = $is_login ? 'Demo Visitor' : ( $first[ $i ] . ' ' . $last[ ( $i * 5 ) % count( $last ) ] );
			$login    = $is_login ? self::LOGIN_USER : 'ggdemo_client_' . $i;
			$pass     = $is_login ? self::demo_login_password() : wp_generate_password( 20 );
			$email    = $is_login ? self::LOGIN_USER . '@' . self::EMAIL_DOMAIN : sanitize_title( $name ) . '-' . $i . '@' . self::EMAIL_DOMAIN;
			$join     = $now->sub( new \DateInterval( 'P' . wp_rand( 5, 150 ) . 'D' ) );

			$uid = self::make_user( $login, $email, $name, 'gg_client', $pass, $join->format( 'Y-m-d H:i:s' ) );
			if ( $uid <= 0 ) {
				continue;
			}
			$client_id = ClientService::get_or_create( $uid, false, 'import' );
			if ( $client_id <= 0 ) {
				continue;
			}
			$wpdb->update(
				DbTables::clients(),
				[ 'is_demo' => 1, 'created_at' => $join->format( 'Y-m-d H:i:s' ), 'email_verified' => 1, 'email_verified_at' => $join->format( 'Y-m-d H:i:s' ), 'phone' => sprintf( '555-%04d', wp_rand( 0, 9999 ) ) ],
				[ 'id' => $client_id ],
				[ '%d', '%s', '%d', '%s', '%s' ],
				[ '%d' ]
			);
			$clients[] = [ 'client_id' => $client_id, 'user_id' => (int) $uid, 'join' => $join ];
			++$counts['clients'];
		}

		// --- Grants: memberships (active / cancelled / expired) + a pack ----------
		$client_packages = [];
		foreach ( $clients as $idx => $c ) {
			if ( $idx < 5 ) {
				// Memberships — vary the lifecycle across the first five.
				$status = [ 'active', 'active', 'active', 'cancelled', 'expired' ][ $idx ];
				$bought = $c['join']->add( new \DateInterval( 'P' . wp_rand( 0, 10 ) . 'D' ) );
				$extra  = [];
				if ( 'cancelled' === $status ) {
					$extra = [ 'cancelled_at' => $now->sub( new \DateInterval( 'P' . wp_rand( 3, 20 ) . 'D' ) )->format( 'Y-m-d H:i:s' ), 'cancellation_reason' => 'Client requested cancellation' ];
				} elseif ( 'expired' === $status ) {
					$extra = [ 'expires_at' => $now->sub( new \DateInterval( 'P' . wp_rand( 2, 15 ) . 'D' ) )->format( 'Y-m-d H:i:s' ) ];
				}
				$cp_id = self::insert_package( $wpdb, $c['client_id'], $member_id, [ 'sessions_total' => null, 'sessions_remaining' => null, 'purchase_price' => 130.00, 'status' => $status, 'billing_interval' => 'month', 'purchased_at' => $bought->format( 'Y-m-d H:i:s' ) ] + $extra );
				$txn( [ 'type' => 'membership', 'client_id' => $c['client_id'], 'package_id' => $member_id, 'client_package_id' => $cp_id, 'amount' => 130.00, 'description' => 'Unlimited Monthly', 'created_at' => $bought->format( 'Y-m-d H:i:s' ) ] );
				if ( 'active' === $status ) {
					$client_packages[ $c['client_id'] ] = [ 'cp_id' => $cp_id, 'type' => 'member' ];
				}
			} elseif ( $idx < 9 ) {
				// 8-class pass.
				$bought = $c['join']->add( new \DateInterval( 'P' . wp_rand( 0, 20 ) . 'D' ) );
				$remain = wp_rand( 2, 8 );
				$cp_id  = self::insert_package( $wpdb, $c['client_id'], $pack_id, [ 'sessions_total' => 8, 'sessions_remaining' => $remain, 'sessions_used' => 8 - $remain, 'purchase_price' => 160.00, 'status' => 'active', 'purchased_at' => $bought->format( 'Y-m-d H:i:s' ), 'expires_at' => $bought->add( new \DateInterval( 'P90D' ) )->format( 'Y-m-d H:i:s' ) ] );
				$txn( [ 'type' => 'purchase', 'client_id' => $c['client_id'], 'package_id' => $pack_id, 'client_package_id' => $cp_id, 'amount' => 160.00, 'description' => '8-Class Pass', 'created_at' => $bought->format( 'Y-m-d H:i:s' ) ] );
				$client_packages[ $c['client_id'] ] = [ 'cp_id' => $cp_id, 'type' => 'pack' ];
			} elseif ( 9 === $idx ) {
				// One intro trial, so the trial package has a purchase on file.
				$bought = $c['join']->add( new \DateInterval( 'P' . wp_rand( 0, 10 ) . 'D' ) );
				$cp_id  = self::insert_package( $wpdb, $c['client_id'], $trial_id, [ 'sessions_total' => 3, 'sessions_remaining' => wp_rand( 1, 3 ), 'sessions_used' => 1, 'purchase_price' => 40.00, 'status' => 'active', 'purchased_at' => $bought->format( 'Y-m-d H:i:s' ), 'expires_at' => $bought->add( new \DateInterval( 'P30D' ) )->format( 'Y-m-d H:i:s' ) ] );
				$txn( [ 'type' => 'purchase', 'client_id' => $c['client_id'], 'package_id' => $trial_id, 'client_package_id' => $cp_id, 'amount' => 40.00, 'description' => 'Intro Trial — 3 Classes', 'created_at' => $bought->format( 'Y-m-d H:i:s' ) ] );
				$client_packages[ $c['client_id'] ] = [ 'cp_id' => $cp_id, 'type' => 'pack' ];
			}
		}

		// --- Bookings: a realistic slice of each session --------------------------
		foreach ( $classes as $cls ) {
			$d       = $cls['def'];
			$free    = ! empty( $d['free'] );
			$pwyw    = $d['pwyw'] ?? null;
			$cap     = (int) $d['capacity'];
			$fill    = (float) ( $d['fill'] ?? 0.6 );
			$ns_rate = (int) round( (float) ( $d['no_show'] ?? 0.06 ) * 100 );
			foreach ( $cls['sessions'] as $s ) {
				if ( $free ) {
					$target = wp_rand( 6, min( 12, max( 6, count( $clients ) ) ) );
				} else {
					$target = (int) round( max( 1, $cap ) * $fill * ( $s['past'] ? 1.0 : 0.6 ) );
				}
				$target = max( 1, min( $target, count( $clients ) ) );
				$pool   = $clients;
				shuffle( $pool );
				$seats = 0;
				foreach ( array_slice( $pool, 0, $target ) as $c ) {
					if ( $c['join']->format( 'Y-m-d H:i:s' ) > $s['start'] ) {
						continue;
					}
					$use_pack = isset( $client_packages[ $c['client_id'] ] ) && ! $free && wp_rand( 1, 100 ) <= 55;
					if ( $s['past'] ) {
						$status = wp_rand( 1, 100 ) <= $ns_rate ? 'no_show' : 'attended';
					} else {
						$status = 'confirmed';
					}
					if ( $free ) {
						$amt = 0.0; $pm = 'free'; $ps = 'free'; $bt = 'dropin'; $tt = null; $cp = null;
					} elseif ( $use_pack ) {
						$amt = 0.0; $pm = 'package'; $ps = 'paid'; $bt = 'package'; $tt = null; $cp = (int) $client_packages[ $c['client_id'] ]['cp_id'];
					} else {
						$unit = $pwyw ? (float) wp_rand( (int) $pwyw[0], (int) $pwyw[1] ) : (float) $d['price'];
						$amt  = $unit; $pm = 'card'; $ps = 'paid'; $bt = 'dropin'; $tt = 'booking_payment'; $cp = null;
					}
					$bid = $book( $s['id'], $c['client_id'], [ 'booking_type' => $bt, 'client_package_id' => $cp, 'amount_paid' => $amt, 'payment_method' => $pm, 'payment_status' => $ps, 'status' => $status, 'created_at' => $s['start'] ] );
					++$counts['bookings'];
					$seats++;
					if ( $s['past'] && in_array( $status, [ 'attended', 'no_show' ], true ) ) {
						$wpdb->insert( DbTables::attendance(), [ 'session_id' => $s['id'], 'booking_id' => $bid, 'client_id' => $c['client_id'], 'status' => $status, 'checked_in_at' => 'attended' === $status ? $s['start'] : null, 'created_at' => $s['start'], 'updated_at' => $s['start'] ], [ '%d', '%d', '%d', '%s', '%s', '%s', '%s' ] );
					}
					if ( null !== $tt && $amt > 0 ) {
						$txn( [ 'type' => $tt, 'client_id' => $c['client_id'], 'booking_id' => $bid, 'amount' => $amt, 'description' => $d['title'], 'created_at' => $s['start'] ] );
						++$counts['transactions'];
					}
				}
				$wpdb->update( DbTables::sessions(), [ 'seats_taken' => $seats ], [ 'id' => $s['id'] ], [ '%d' ], [ '%d' ] );
			}
		}

		// --- Pending-approval bookings on the approval class ----------------------
		if ( $approval_cid ) {
			$fut = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE class_id = %d AND status = %s AND start_datetime > %s ORDER BY start_datetime ASC LIMIT 2', DbTables::sessions(), $approval_cid, 'scheduled', $now_str ) );
			foreach ( $fut as $sid ) {
				$bids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE session_id = %d AND status = %s LIMIT 2', DbTables::bookings(), (int) $sid, 'confirmed' ) );
				foreach ( $bids as $bid ) {
					$wpdb->update( DbTables::bookings(), [ 'status' => 'pending_approval' ], [ 'id' => (int) $bid ], [ '%s' ], [ '%d' ] );
				}
			}
		}

		// --- Substitute instructor + a cancelled session --------------------------
		$sub = (int) ( $instructors['Oakley Driftbloom'] ?? 0 );
		if ( $sub ) {
			$ssid = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE instructor_id <> %d AND is_demo = 1 ORDER BY start_datetime DESC LIMIT 1', DbTables::sessions(), $sub ) );
			if ( $ssid ) {
				$wpdb->update( DbTables::sessions(), [ 'is_substitute' => 1, 'sub_instructor_id' => $sub ], [ 'id' => $ssid ], [ '%d', '%d' ], [ '%d' ] );
			}
		}
		$cxl = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE is_demo = 1 AND status = %s AND start_datetime > %s AND class_id <> %d ORDER BY start_datetime ASC LIMIT 1', DbTables::sessions(), 'scheduled', $now_str, $approval_cid ) );
		if ( $cxl ) {
			$wpdb->update( DbTables::sessions(), [ 'status' => 'cancelled' ], [ 'id' => $cxl ], [ '%s' ], [ '%d' ] );
		}

		// --- Enrollment course + enrolled students --------------------------------
		self::seed_enrollment_course( $wpdb, $mk_post, $mk_term, $book, $bump, $txn, $instructors, $rooms, $location_id, $clients, $now, $tzo, $utc, $now_str, $counts );

		// --- Appointment services + weekly availability ---------------------------
		self::seed_services( $wpdb, $mk_post, $instructors, $tz, $counts );

		// --- Account balances + one comp booking ----------------------------------
		foreach ( array_slice( $clients, 10, 4 ) as $bc ) {
			$amt = (float) wp_rand( 10, 80 );
			$wpdb->update( DbTables::clients(), [ 'studio_credit_balance' => $amt ], [ 'id' => $bc['client_id'] ], [ '%f' ], [ '%d' ] );
			$txn( [ 'type' => 'balance_credit', 'client_id' => $bc['client_id'], 'amount' => $amt, 'payment_method' => 'manual', 'description' => 'Studio credit added', 'meta' => wp_json_encode( [ 'balance_before' => 0, 'balance_after' => $amt ] ) ] );
		}
		$comp_sid = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE is_demo = 1 AND status = %s AND start_datetime > %s ORDER BY start_datetime ASC LIMIT 1', DbTables::sessions(), 'scheduled', $now_str ) );
		if ( $comp_sid && ! empty( $clients ) ) {
			$cc  = $clients[ count( $clients ) - 1 ];
			$bid = $book( $comp_sid, $cc['client_id'], [ 'payment_method' => 'comp', 'payment_status' => 'comp', 'amount_paid' => 0.0, 'transaction_id' => 'comp', 'status' => 'confirmed' ] );
			$bump( $comp_sid, 1 );
			$txn( [ 'type' => 'comp', 'client_id' => $cc['client_id'], 'booking_id' => $bid, 'amount' => 0.0, 'payment_method' => 'comp', 'description' => 'Complimentary booking' ] );
		}

		// --- A demo Front Desk account (spec §6.4) -------------------------------
		$desk_uid = self::make_user( self::DESK_LOGIN, 'frontdesk@' . self::EMAIL_DOMAIN, 'Demo Front Desk', 'gg_front_desk', wp_generate_password( 20 ) );
		if ( $desk_uid > 0 ) {
			update_user_meta( $desk_uid, DemoMode::SEED_USER_META, '1' );
		}

		Logger::info( 'Demo sample studio seeded', $counts );

		return $counts + [ 'login_user' => self::LOGIN_USER, 'login_pass' => self::$login_pass ];
	}

	/**
	 * The demo client login's password: the public `demo` while Demo Mode is
	 * on (the sandbox is meant to be shared), a random one otherwise — a
	 * studio that seeds sample data on its live site must not be left with a
	 * working demo/demo member login that can see the directory and message
	 * real members (rule 210). The seed result and the AJAX message carry it.
	 */
	private static function demo_login_password(): string {
		self::$login_pass = DemoMode::is_active() ? self::LOGIN_PASS : wp_generate_password( 16, false );
		return self::$login_pass;
	}

	/** @var string The demo login's password from the last seed(). */
	private static string $login_pass = self::LOGIN_PASS;

	/**
	 * Creates a WP user, or reuses one THIS seeder made before (a prior run or
	 * a coexisting CLI seed). Returns the user id, or 0 when it cannot.
	 *
	 * Rule 210: an existing account with the same login is reused only when it
	 * is ours — it carries DemoMode::SEED_USER_META, or (seeds before 1.247.1)
	 * it holds only Gather Grove roles and its client row is a demo row on the
	 * demo email domain. Anyone else's account is left exactly as it is and the
	 * slot is skipped: before, a real user who happened to be called `demo` was
	 * re-roled with set_role() (administrator included), their client row
	 * flagged as demo, and "Purge demo data" then deleted them.
	 */
	private static function make_user( string $login, string $email, string $display, string $role, string $pass, string $registered = '' ): int {
		$existing = (int) username_exists( $login );
		if ( $existing > 0 ) {
			if ( ! self::is_seed_account( $existing ) ) {
				Logger::warning( 'Demo seed: a login is taken by a real account — left alone, slot skipped', [ 'login' => $login, 'user_id' => $existing ] );
				return 0;
			}
			$user = new \WP_User( $existing );
			if ( ! in_array( $role, (array) $user->roles, true ) ) {
				$user->set_role( $role );
			}
			wp_set_password( $pass, $existing );
			update_user_meta( $existing, DemoMode::SEED_USER_META, '1' );
			return $existing;
		}
		$args = [ 'user_login' => $login, 'user_pass' => $pass, 'user_email' => $email, 'display_name' => $display, 'first_name' => strtok( $display, ' ' ), 'role' => $role ];
		if ( '' !== $registered ) {
			$args['user_registered'] = $registered;
		}
		$uid = wp_insert_user( $args );
		if ( is_wp_error( $uid ) ) {
			return 0;
		}
		update_user_meta( (int) $uid, DemoMode::SEED_USER_META, '1' );
		return (int) $uid;
	}

	/**
	 * Was this account made by the demo seeder? See make_user().
	 */
	private static function is_seed_account( int $user_id ): bool {
		global $wpdb;

		if ( '' !== (string) get_user_meta( $user_id, DemoMode::SEED_USER_META, true ) ) {
			return true;
		}
		$user = get_userdata( $user_id );
		if ( ! $user instanceof \WP_User || ! PluginAccounts::is_plugin_managed( $user )
			|| ! str_ends_with( strtolower( (string) $user->user_email ), '@' . self::EMAIL_DOMAIN ) ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$demo_row = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d AND is_demo = 1', DbTables::clients(), $user_id ) );
		// Instructor and desk seeds have no client row; their domain and
		// plugin-only roles are the mark.
		return $demo_row > 0 || ! in_array( 'gg_client', (array) $user->roles, true );
	}

	/**
	 * Inserts a gg_client_packages row (demo). Returns the new id.
	 *
	 * @param \wpdb               $wpdb
	 * @param int                 $client_id
	 * @param int                 $package_id
	 * @param array<string,mixed> $args
	 */
	private static function insert_package( \wpdb $wpdb, int $client_id, int $package_id, array $args ): int {
		$a = array_merge(
			[ 'sessions_total' => null, 'sessions_remaining' => null, 'sessions_used' => 0, 'purchase_price' => 0.0, 'currency' => 'USD', 'payment_status' => 'paid', 'transaction_id' => 'demo', 'status' => 'active', 'billing_interval' => null, 'purchased_at' => gmdate( 'Y-m-d H:i:s' ), 'activated_at' => gmdate( 'Y-m-d H:i:s' ), 'expires_at' => null, 'cancelled_at' => null, 'cancellation_reason' => null, 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ],
			$args
		);
		$fmts = [ 'sessions_total' => '%d', 'sessions_remaining' => '%d', 'sessions_used' => '%d', 'purchase_price' => '%f', 'currency' => '%s', 'payment_status' => '%s', 'transaction_id' => '%s', 'status' => '%s', 'billing_interval' => '%s', 'purchased_at' => '%s', 'activated_at' => '%s', 'expires_at' => '%s', 'cancelled_at' => '%s', 'cancellation_reason' => '%s', 'created_at' => '%s', 'updated_at' => '%s' ];
		$data = [ 'uuid' => Uuid::generate(), 'client_id' => $client_id, 'package_id' => $package_id ];
		$f    = [ '%s', '%d', '%d' ];
		foreach ( $fmts as $k => $fmt ) {
			if ( null === $a[ $k ] ) {
				continue;
			}
			$data[ $k ] = $a[ $k ];
			$f[]        = $fmt;
		}
		$wpdb->insert( DbTables::client_packages(), $data, $f );
		return (int) $wpdb->insert_id;
	}

	/** Inserts a gg_sessions row (demo). Returns the new id. */
	private static function insert_session( \wpdb $wpdb, array $d ): int {
		$room_id = (int) ( $d['room_id'] ?? 0 );
		$wpdb->insert(
			DbTables::sessions(),
			[ 'uuid' => Uuid::generate(), 'class_id' => $d['class_id'], 'instructor_id' => $d['instructor_id'], 'location_id' => $d['location_id'], 'room_id' => $room_id > 0 ? $room_id : null, 'start_datetime' => $d['start'], 'end_datetime' => $d['end'], 'capacity' => $d['capacity'], 'seats_taken' => 0, 'status' => $d['status'], 'schedule_block_id' => $d['block_id'] ?? 'primary', 'is_demo' => 1, 'created_at' => $d['created_at'], 'updated_at' => $d['created_at'] ],
			[ '%s', '%d', '%d', '%d', $room_id > 0 ? '%d' : '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%d', '%s', '%s' ]
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Seeds the enrollment course + enrolled students from the catalog. Extracted
	 * to keep seed() readable. All rows is_demo-flagged via the passed closures.
	 *
	 * @param array<string,int>             $instructors
	 * @param array<string,array{id:int,loc:int}> $rooms
	 * @param array<int,array>              $clients
	 * @param array<string,int>             $counts (by reference)
	 */
	private static function seed_enrollment_course( \wpdb $wpdb, callable $mk_post, callable $mk_term, callable $book, callable $bump, callable $txn, array $instructors, array $rooms, int $location_id, array $clients, \DateTimeImmutable $now, \DateTimeZone $tzo, \DateTimeZone $utc, string $now_str, array &$counts ): void {
		$course = DemoContent::course();
		$total  = (int) $course['total_sessions'];
		$price  = (float) $course['price'];
		$dur    = (int) $course['duration'];
		$hour   = (int) $course['hour'];
		$cid    = $mk_post( 'ggrove_class', $course['title'], $course['description'] );
		update_post_meta( $cid, 'gg_class_description', $course['description'] );
		wp_set_post_terms( $cid, [ $mk_term( 'ggrove_class_category', $course['category'] ) ], 'ggrove_class_category' );
		wp_set_post_terms( $cid, [ $mk_term( 'ggrove_class_type', $course['type'] ) ], 'ggrove_class_type' );
		wp_set_post_terms( $cid, [ $mk_term( 'ggrove_class_level', $course['level'] ) ], 'ggrove_class_level' );
		$instr   = (int) ( $instructors[ $course['instructor'] ] ?? (int) array_values( $instructors )[0] );
		$room    = $rooms[ $course['room'] ] ?? null;
		$room_id = (int) ( $room['id'] ?? 0 );
		$loc_id  = (int) ( $room['loc'] ?? $location_id );
		$start   = $now->sub( new \DateInterval( 'P14D' ) );
		update_post_meta( $cid, 'gg_class_status', 'active' );
		update_post_meta( $cid, 'gg_class_mode', 'enrollment' );
		update_post_meta( $cid, 'gg_class_duration_minutes', $dur );
		update_post_meta( $cid, 'gg_class_capacity', (int) $course['capacity'] );
		update_post_meta( $cid, 'gg_class_course_total_sessions', $total );
		update_post_meta( $cid, 'gg_class_total_sessions', $total );
		update_post_meta( $cid, 'gg_class_course_price', number_format( $price, 2, '.', '' ) );
		update_post_meta( $cid, 'gg_class_course_start_date', $start->format( 'Y-m-d' ) );
		update_post_meta( $cid, 'gg_class_course_recurrence', $course['recurrence'] );
		update_post_meta( $cid, 'gg_class_is_open_enrollment', '1' );
		update_post_meta( $cid, 'gg_class_instructor_id', $instr );
		update_post_meta( $cid, 'gg_class_location_id', $loc_id );
		update_post_meta( $cid, 'gg_class_room_id', $room_id );
		++$counts['classes'];

		$sessions = [];
		for ( $k = 0; $k < $total; $k++ ) {
			$local = new \DateTime( $start->format( 'Y-m-d' ) . sprintf( ' %02d:00:00', $hour ), $tzo );
			$local->modify( '+' . ( $k * 7 ) . ' days' );
			$occ  = $local->setTimezone( $utc );
			$sstr = $occ->format( 'Y-m-d H:i:s' );
			$estr = ( clone $occ )->modify( '+' . $dur . ' minutes' )->format( 'Y-m-d H:i:s' );
			$past = $sstr < $now_str;
			$sid  = self::insert_session( $wpdb, [ 'class_id' => $cid, 'instructor_id' => $instr, 'location_id' => $loc_id, 'room_id' => $room_id, 'start' => $sstr, 'end' => $estr, 'capacity' => (int) $course['capacity'], 'status' => $past ? 'completed' : 'scheduled', 'block_id' => 'course', 'created_at' => $start->format( 'Y-m-d H:i:s' ) ] );
			$sessions[] = [ 'id' => $sid, 'past' => $past, 'start' => $sstr ];
			++$counts['sessions'];
		}

		foreach ( array_slice( $clients, 0, 5 ) as $ec ) {
			$at = $start->sub( new \DateInterval( 'P' . wp_rand( 1, 10 ) . 'D' ) )->format( 'Y-m-d H:i:s' );
			$wpdb->insert(
				DbTables::enrollments(),
				[ 'client_id' => $ec['client_id'], 'class_id' => $cid, 'status' => 'active', 'enrolled_at' => $at, 'total_sessions' => $total, 'purchase_price' => $price, 'currency' => 'USD', 'payment_status' => 'paid', 'transaction_id' => 'demo', 'is_open_enrollment' => 1, 'created_at' => $at, 'updated_at' => $at ],
				[ '%d', '%d', '%s', '%s', '%d', '%f', '%s', '%s', '%s', '%d', '%s', '%s' ]
			);
			$eid = (int) $wpdb->insert_id;
			$txn( [ 'type' => 'enrollment_purchase', 'client_id' => $ec['client_id'], 'amount' => $price, 'description' => $course['title'], 'created_at' => $at, 'meta' => wp_json_encode( [ 'object_type' => 'enrollment', 'enrollment_id' => $eid ] ) ] );
			++$counts['transactions'];
			foreach ( $sessions as $s ) {
				$bid = $book( $s['id'], $ec['client_id'], [ 'booking_type' => 'enrollment', 'payment_method' => 'enrollment', 'amount_paid' => 0.0, 'status' => 'confirmed', 'transaction_id' => 'enrollment:' . $eid, 'created_at' => $at ] );
				$bump( $s['id'], 1 );
				++$counts['bookings'];
				if ( $s['past'] ) {
					$wpdb->insert( DbTables::attendance(), [ 'session_id' => $s['id'], 'booking_id' => $bid, 'client_id' => $ec['client_id'], 'status' => 'attended', 'checked_in_at' => $s['start'], 'created_at' => $s['start'], 'updated_at' => $s['start'] ], [ '%d', '%d', '%d', '%s', '%s', '%s', '%s' ] );
				}
			}
		}
	}

	/**
	 * Seeds the appointment services + weekly availability from the catalog.
	 * Service posts are gg_is_demo-flagged via $mk_post; gg_availability rows
	 * carry no flag (purge removes them by demo service id).
	 *
	 * @param array<string,int> $instructors
	 * @param array<string,int> $counts (by reference)
	 */
	private static function seed_services( \wpdb $wpdb, callable $mk_post, array $instructors, string $tz, array &$counts ): void {
		$now_sql   = gmdate( 'Y-m-d H:i:s' );
		$svc_instr = (int) ( array_values( $instructors )[0] ?? 0 );
		foreach ( DemoContent::services() as $d ) {
			$pid = $mk_post( 'ggrove_service', $d['title'], $d['desc'] );
			if ( ! $pid ) {
				continue;
			}
			update_post_meta( $pid, 'gg_service_description', $d['desc'] );
			update_post_meta( $pid, 'gg_service_price', number_format( (float) $d['price'], 2, '.', '' ) );
			update_post_meta( $pid, 'gg_service_duration_min', (int) $d['duration'] );
			update_post_meta( $pid, 'gg_service_capacity', (int) $d['capacity'] );
			update_post_meta( $pid, 'gg_service_interval_min', (int) $d['slot'][1] );
			update_post_meta( $pid, 'gg_service_buffer_before_min', 0 );
			update_post_meta( $pid, 'gg_service_buffer_after_min', 0 );
			update_post_meta( $pid, 'gg_service_guest_allowed', $d['guest'] );
			update_post_meta( $pid, 'gg_service_deposit_type', $d['deposit_type'] );
			update_post_meta( $pid, 'gg_service_deposit_value', number_format( (float) $d['deposit_value'], 2, '.', '' ) );
			update_post_meta( $pid, 'gg_service_requires_approval', '0' );
			update_post_meta( $pid, 'gg_service_allow_balance_overdraft', '0' );
			if ( '' !== $d['policy'] ) {
				update_post_meta( $pid, 'gg_service_cancellation_policy', $d['policy'] );
			}
			if ( $svc_instr > 0 ) {
				update_post_meta( $pid, 'gg_service_instructor_id', $svc_instr );
			}
			foreach ( $d['days'] as $dow ) {
				$wpdb->insert(
					DbTables::availability(),
					[ 'service_id' => $pid, 'day_of_week' => (int) $dow, 'start_time' => $d['window'][0], 'end_time' => $d['window'][1], 'slot_duration_min' => (int) $d['slot'][0], 'slot_interval_min' => (int) $d['slot'][1], 'capacity' => (int) $d['capacity'], 'timezone' => $tz, 'created_at' => $now_sql, 'updated_at' => $now_sql ],
					[ '%d', '%d', '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%s' ]
				);
			}
			++$counts['services'];
		}
	}

	/**
	 * Generates an on-brand placeholder image and imports it as a demo-flagged
	 * attachment (so DemoDataService::purge removes it). Returns 0 on failure.
	 */
	private static function make_image( string $initials, string $caption, string $bg_hex, int $w, int $h, string $title ): int {
		if ( ! function_exists( 'imagecreatetruecolor' ) ) {
			return 0;
		}
		$img = imagecreatetruecolor( $w, $h );
		$hex = ltrim( $bg_hex, '#' );
		if ( 6 !== strlen( $hex ) || ! ctype_xdigit( $hex ) ) {
			$hex = '5c7a5c';
		}
		$r     = (int) hexdec( substr( $hex, 0, 2 ) );
		$g     = (int) hexdec( substr( $hex, 2, 2 ) );
		$b     = (int) hexdec( substr( $hex, 4, 2 ) );
		$bg    = imagecolorallocate( $img, $r, $g, $b );
		$white = imagecolorallocate( $img, 255, 255, 255 );
		$tint  = imagecolorallocate( $img, min( 255, $r + 38 ), min( 255, $g + 38 ), min( 255, $b + 38 ) );
		imagefilledrectangle( $img, 0, 0, $w, $h, $bg );
		$rad = (int) round( min( $w, $h ) * 0.55 );
		imagefilledellipse( $img, (int) round( $w * 0.78 ), (int) round( $h * 0.24 ), $rad, $rad, $tint );

		$small = imagecreatetruecolor( 60, 24 );
		$sbg   = imagecolorallocate( $small, $r, $g, $b );
		$sfg   = imagecolorallocate( $small, 255, 255, 255 );
		imagefilledrectangle( $small, 0, 0, 60, 24, $sbg );
		$gx = (int) round( ( 60 - imagefontwidth( 5 ) * strlen( $initials ) ) / 2 );
		imagestring( $small, 5, max( 0, $gx ), 4, $initials, $sfg );
		$dim = (int) round( min( $w, $h ) * 0.45 );
		imagecopyresampled( $img, $small, (int) round( ( $w - $dim ) / 2 ), (int) round( ( $h - $dim ) / 2 ), 0, 0, $dim, $dim, 60, 24 );
		imagedestroy( $small );
		$cx = (int) round( ( $w - imagefontwidth( 3 ) * strlen( $caption ) ) / 2 );
		imagestring( $img, 3, max( 0, $cx ), (int) round( $h - $h * 0.12 ), $caption, $white );

		$upload = wp_upload_dir();
		if ( ! empty( $upload['error'] ) ) {
			imagedestroy( $img );
			return 0;
		}
		$filename = 'gg-demo-' . sanitize_title( $title ) . '-' . wp_rand( 1000, 9999 ) . '.png';
		$path     = trailingslashit( $upload['path'] ) . $filename;
		imagepng( $img, $path );
		imagedestroy( $img );

		$filetype  = wp_check_filetype( $filename, null );
		$attach_id = wp_insert_attachment( [ 'post_mime_type' => $filetype['type'], 'post_title' => $title, 'post_status' => 'inherit' ], $path );
		if ( is_wp_error( $attach_id ) || ! $attach_id ) {
			return 0;
		}
		if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}
		wp_update_attachment_metadata( (int) $attach_id, wp_generate_attachment_metadata( (int) $attach_id, $path ) );
		update_post_meta( (int) $attach_id, '_wp_attachment_image_alt', $title );
		update_post_meta( (int) $attach_id, 'gg_is_demo', '1' );

		return (int) $attach_id;
	}
}
