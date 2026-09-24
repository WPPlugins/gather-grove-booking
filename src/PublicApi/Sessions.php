<?php
/**
 * Cross-plugin session read/write facade — the pre-class-lobby seam.
 *
 * @package GatherGrove\Booking\PublicApi
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\PublicApi;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\DemoMode;

defined( 'ABSPATH' ) || exit;

/**
 * The sanctioned cross-plugin surface for session reads and the
 * `pre_class_space_id` bridge column (core ADR 0012 Decision 3, payload P3) —
 * an in-process PHP facade, not REST loopback, in the `DbTables`-style
 * static shape. Booking exposes the contract without knowing Communities
 * exists; consumers guard with `class_exists`.
 *
 * Consumer today: Communities' pre-class lobby (bundle-handshakes §2.7 /
 * Communities Slice 7) — a JobRunner sweep asks for sessions starting soon
 * without a lobby, spawns a `pre_class` Space per session, records it via
 * {@see self::set_pre_class_space()}, and auto-adds the confirmed roster.
 *
 * **Id spaces (do not conflate):**
 * - Member ids returned here are **WP user ids** (data-model §2.1) — never
 *   Booking's internal `gg_clients.id`. Guest bookings and orphaned clients
 *   (no linked WP user) are skipped, matching the ActivityEmitter rule.
 * - `instructor_id` is the **`ggrove_instructor` post id** — the lead
 *   instructor of record (data-model §2.3; the team-teaching junction is
 *   deliberately not consulted cross-plugin). `instructor_user_id` is that
 *   instructor's linked WP user (`gg_instructor_user_id` meta), 0 when
 *   unlinked.
 *
 * All datetimes are MySQL `DATETIME` strings in UTC, compared against
 * `UTC_TIMESTAMP()` (the house convention across Session/cron queries).
 */
final class Sessions {

	/**
	 * Post meta on the parent `ggrove_class` — the studio's per-offering
	 * opt-in to pre-class lobbies (`'1'` = yes, anything else = no).
	 *
	 * **Absent means off.** A lobby is a room that appears in a member's
	 * community half an hour before class and then evaporates; a teacher who
	 * never asked for one should not get one, and before this key existed
	 * enforced here rather than by the consumer so a studio's answer is the
	 * same whoever is asking.
	 *
	 * Written by the Class metabox; read by {@see self::upcoming_without_lobby()}
	 * and reported on every hydrated row as `pre_class_lobby`.
	 */
	public const META_LOBBY_OPT_IN = 'gg_class_pre_class_lobby';

	/**
	 * Static facade — never instantiated.
	 */
	private function __construct() {
	}

	/**
	 * Sessions starting within the next `$within_minutes` that don't have a
	 * pre-class lobby yet — the §2.7 spawn-sweep read. `scheduled` sessions
	 * only (cancelled/completed/paused/archived never spawn a lobby), and
	 * only those whose class opted in via {@see self::META_LOBBY_OPT_IN} —
	 * the INNER JOIN is what makes "no lobby" the default for every offering
	 * that has never been asked.
	 *
	 * Opting an offering back out does not strand lobbies already spawned for
	 * it: this read only ever *starts* one, and sunset/purge stay ungated.
	 *
	 * ⚠ Showroom sessions are excluded by default — a lobby spawned for a demo
	 * class is a real Community room built around content nobody attends. Pass
	 * `[ 'include_demo' => true ]` from the demo journey itself.
	 *
	 * @param int                  $within_minutes Look-ahead window, clamped to 1–1440.
	 * @param array<string, mixed> $opts           `include_demo` (bool, default false).
	 * @return list<array<string, mixed>> Session rows, soonest first — see
	 *                                    {@see self::hydrate()} for the shape.
	 */
	public static function upcoming_without_lobby( int $within_minutes = 30, array $opts = [] ): array {
		global $wpdb;

		$within_minutes = max( 1, min( 1440, $within_minutes ) );
		$sessions_t     = DbTables::sessions();
		$include_demo   = ! empty( $opts['include_demo'] ) ? 1 : 0; // bound as a %d flag: `( %d = 1 OR <exclusion> )`

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Facade read; table via DbTables; values parameterized.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT s.id, s.class_id, s.service_id, s.instructor_id, s.start_datetime, s.end_datetime, s.status, s.cohort_id, s.pre_class_space_id, s.virtual_url
				 FROM %i s
				 INNER JOIN {$wpdb->postmeta} pm
				         ON pm.post_id = s.class_id
				        AND pm.meta_key = %s
				        AND pm.meta_value = '1'
				 WHERE s.status = 'scheduled'
				   AND s.pre_class_space_id IS NULL
				   AND s.start_datetime >= UTC_TIMESTAMP()
				   AND s.start_datetime <= DATE_ADD( UTC_TIMESTAMP(), INTERVAL %d MINUTE )
				   AND ( %d = 1 OR NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} dm
				                                 WHERE dm.post_id = s.class_id AND dm.meta_key = %s ) )
				 ORDER BY s.start_datetime ASC",
				$sessions_t,
				self::META_LOBBY_OPT_IN,
				$within_minutes,
				$include_demo,
				DemoMode::SEED_POST_META
			),
			ARRAY_A
		);

		return array_map( [ self::class, 'hydrate' ], is_array( $rows ) ? $rows : [] );
	}

	/**
	 * The next few sessions on the studio's calendar — the read behind
	 * Communities' A.2 schedule strip ("Where Skool puts the leaderboard, we
	 * put the schedule").
	 *
	 * Deliberately the STUDIO's upcoming classes rather than only the
	 * viewer's bookings: a member with nothing booked is exactly who the
	 * strip is for, and an empty strip would hide the schedule from the
	 * person most worth showing it to. The viewer's own bookings are marked
	 * instead of filtered, so the same rows answer both "what's on" and
	 * "what am I in".
	 *
	 * `spots_left` is null when the session is unlimited (capacity 0, the
	 * ClassService contract) — the caller renders no scarcity line for
	 * those rather than an alarming "0 spots left".
	 *
	 * One query plus one client lookup, whatever the row count.
	 *
	 * 🚨 **Showroom sessions are excluded by default.** Booking ships a seeder
	 * that plants a full studio, so on any site between seeding and teardown
	 * the next thing on the calendar is usually a demo class — and this read
	 * feeds Communities' schedule strip, where a real member saw *"Next:
	 * Moonpetal Flow, Today 9:30 am"* on their own profile. Excluding is the
	 * default rather than an opt-in because every caller wants it and the one
	 * that does not — the demo journey — is the one that should have to ask.
	 *
	 * 🚨 **Appointments are excluded by default.** A Service spawns sessions on
	 * the same table as a Class, so a 1:1 discovery call — capacity 1, nobody
	 * booked — was simply the soonest row and took the strip, announcing a
	 * private sales call to a whole community as *"Next: Discovery Call,
	 * Tomorrow 1:00 pm — 1 spot left"*. This read answers "what is the studio
	 * gathering for"; an appointment is not that. Ask with `include_services`
	 * if you genuinely want both.
	 *
	 * 🚨 **Private classes are excluded by default.** `gg_class_is_private` is
	 * already honoured by the CPT archive, the schedule widget and the session
	 * picker ({@see \GatherGrove\Booking\PostTypes\ClassPostType}); this
	 * facade was the one public surface that ignored it, so a closed workshop
	 * could surface in Communities' rail. That is a leak, not a preference,
	 * which is why the default flipped rather than being opt-in.
	 *
	 * ⚠ **This is the STUDIO's calendar, and it is clamped** — at most ten rows
	 * inside ninety days. It is NOT "this member's next booking", and you must
	 * not build that by filtering these rows: a member whose next class is the
	 * eleventh on the calendar would silently get nothing. Use
	 * {@see self::next_booked_for_viewer()}, which queries from the booking
	 * side. Pulse's AnchorRegistry documents this trap at length.
	 *
	 * @param int                  $viewer_id   WP user id; 0 for a logged-out viewer
	 *                                          (rows still return, none marked booked).
	 * @param int                  $limit       Rows, clamped to 1–10.
	 * @param int                  $within_days Look-ahead window, clamped to 1–90.
	 * @param array<string, mixed> $opts        `include_demo`, `include_services`,
	 *                                          `include_private` (all bool, default false).
	 * @return list<array{id:int,class_id:int,service_id:int,title:string,start_datetime:string,instructor_id:int,spots_left:int|null,viewer_booked:bool}>
	 *         Soonest first.
	 */
	public static function upcoming_on_the_calendar( int $viewer_id = 0, int $limit = 3, int $within_days = 14, array $opts = [] ): array {
		global $wpdb;

		$limit       = max( 1, min( 10, $limit ) );
		$within_days = max( 1, min( 90, $within_days ) );

		$sessions_t = DbTables::sessions();
		$bookings_t = DbTables::bookings();
		$clients_t  = DbTables::clients();
		// The three opt-in switches are bound as %d flags so the statement is
		// one literal: `( %d = 1 OR <exclusion> )` switches the exclusion off.
		$include_demo     = ! empty( $opts['include_demo'] ) ? 1 : 0;
		$include_services = ! empty( $opts['include_services'] ) ? 1 : 0;
		$include_private  = ! empty( $opts['include_private'] ) ? 1 : 0;

		// WP user -> internal client id (UNIQUE KEY user_id). A viewer with
		// no client row simply has no bookings to mark.
		$client_id = 0;
		if ( $viewer_id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Facade read; table via DbTables; value parameterized.
			$client_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE user_id = %d", $clients_t, $viewer_id ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Facade read; tables via DbTables; values parameterized.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT s.id, s.class_id, s.service_id, s.instructor_id, s.start_datetime, s.capacity, s.seats_taken,
				        ( SELECT COUNT(*) FROM %i b
				           WHERE b.session_id = s.id AND b.client_id = %d AND b.status = 'confirmed' ) AS viewer_booked
				 FROM %i s
				 WHERE s.status = 'scheduled'
				   AND s.start_datetime >= UTC_TIMESTAMP()
				   AND s.start_datetime <= DATE_ADD( UTC_TIMESTAMP(), INTERVAL %d DAY )
				   AND ( %d = 1 OR NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} dm
				                                 WHERE dm.post_id = s.class_id AND dm.meta_key = %s ) )
				   AND ( %d = 1 OR s.service_id IS NULL OR s.service_id = 0 )
				   AND ( %d = 1 OR NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} pm
				                                 WHERE pm.post_id = s.class_id
				                                   AND pm.meta_key = 'gg_class_is_private'
				                                   AND pm.meta_value = '1' ) )
				 ORDER BY s.start_datetime ASC
				 LIMIT %d",
				$bookings_t,
				$client_id,
				$sessions_t,
				$within_days,
				$include_demo,
				DemoMode::SEED_POST_META,
				$include_services,
				$include_private,
				$limit
			),
			ARRAY_A
		);

		$out = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$capacity = (int) $row['capacity'];

			$out[] = [
				'id'             => (int) $row['id'],
				// §3.2 — without this a caller cannot get from a session to its
				// class, so it cannot implement any class-level filter itself.
				// Reading a missing key yielded 0, every showroom class tested
				// as real, and the first attempt at this filter appeared to
				// work while doing nothing.
				'class_id'       => (int) $row['class_id'],
				// §3.2 again, for the other half of the pair. `class_id` was
				// added so a caller could filter by class; `service_id` stayed
				// selected-but-dropped, so a caller could not even tell an
				// appointment from a class — which is how a 1:1 discovery call
				// reached Communities' rail. Exposing it is what makes the
				// caller's own guard possible.
				'service_id'     => (int) ( $row['service_id'] ?? 0 ),
				'title'          => self::session_title( $row ),
				'start_datetime' => (string) $row['start_datetime'],
				'instructor_id'  => (int) $row['instructor_id'],
				'spots_left'     => $capacity <= 0 ? null : max( 0, $capacity - (int) $row['seats_taken'] ),
				'viewer_booked'  => (int) $row['viewer_booked'] > 0,
			];
		}

		return $out;
	}

	/**
	 * The viewer's OWN next confirmed booking, or null.
	 *
	 * The member-relative half of the schedule strip: "Next: Vinyasa Flow,
	 * Wed 6pm — you're booked" beats the studio's next class for the person
	 * who already has somewhere to be.
	 *
	 * ⚠ **This queries from the BOOKING side on purpose.** The obvious
	 * implementation — take {@see self::upcoming_on_the_calendar()} and keep
	 * the rows where `viewer_booked` — is wrong, and wrong silently: that read
	 * is clamped to ten rows, so a member whose next class is the eleventh
	 * thing on a busy studio's calendar would get nothing at all and never
	 * know why. Pulse's AnchorRegistry wrote that trap down before anything
	 * tripped over it. Starting from the member's bookings has no such ceiling.
	 *
	 * Nothing is excluded by offering type or privacy here, and that is the
	 * point: a private workshop or a 1:1 appointment the viewer **booked
	 * themselves** is theirs to see. The exclusions belong on the studio-wide
	 * read, where the audience is everyone. Demo rows still go, so a sandbox
	 * booking never poses as a real one.
	 *
	 * @param int                  $viewer_id   WP user id. 0 returns null.
	 * @param int                  $within_days Look-ahead window, clamped to 1–90.
	 * @param array<string, mixed> $opts        `include_demo` (bool, default false).
	 * @return array{id:int,class_id:int,service_id:int,title:string,start_datetime:string,instructor_id:int,spots_left:int|null,viewer_booked:bool}|null
	 */
	public static function next_booked_for_viewer( int $viewer_id, int $within_days = 14, array $opts = [] ): ?array {
		global $wpdb;

		if ( $viewer_id <= 0 ) {
			return null;
		}

		$within_days = max( 1, min( 90, $within_days ) );

		$sessions_t = DbTables::sessions();
		$bookings_t = DbTables::bookings();
		$clients_t  = DbTables::clients();
		$include_demo = ! empty( $opts['include_demo'] ) ? 1 : 0; // bound as a %d flag: `( %d = 1 OR <exclusion> )`

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Facade read; table via DbTables; value parameterized.
		$client_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE user_id = %d", $clients_t, $viewer_id ) );
		if ( $client_id <= 0 ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Facade read; tables via DbTables; values parameterized.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT s.id, s.class_id, s.service_id, s.instructor_id, s.start_datetime, s.capacity, s.seats_taken
				 FROM %i s
				 INNER JOIN %i b
				         ON b.session_id = s.id
				        AND b.client_id = %d
				        AND b.status = 'confirmed'
				 WHERE s.status = 'scheduled'
				   AND s.start_datetime >= UTC_TIMESTAMP()
				   AND s.start_datetime <= DATE_ADD( UTC_TIMESTAMP(), INTERVAL %d DAY )
				   AND ( %d = 1 OR NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} dm
				                                 WHERE dm.post_id = s.class_id AND dm.meta_key = %s ) )
				 ORDER BY s.start_datetime ASC
				 LIMIT 1",
				$sessions_t,
				$bookings_t,
				$client_id,
				$within_days,
				$include_demo,
				DemoMode::SEED_POST_META
			),
			ARRAY_A
		);

		if ( ! is_array( $row ) ) {
			return null;
		}

		$capacity = (int) $row['capacity'];

		return [
			'id'             => (int) $row['id'],
			'class_id'       => (int) $row['class_id'],
			'service_id'     => (int) ( $row['service_id'] ?? 0 ),
			'title'          => self::session_title( $row ),
			'start_datetime' => (string) $row['start_datetime'],
			'instructor_id'  => (int) $row['instructor_id'],
			'spots_left'     => $capacity <= 0 ? null : max( 0, $capacity - (int) $row['seats_taken'] ),
			// True by construction — the INNER JOIN is the booking.
			'viewer_booked'  => true,
		];
	}

	/**
	 * One session by id, or null — the lobby sunset/reschedule support read
	 * (Communities re-checks `end_datetime` and `status` instead of trusting
	 * a value snapshotted at spawn time).
	 *
	 * @return array<string, mixed>|null See {@see self::hydrate()}.
	 */
	public static function find( int $session_id ): ?array {
		global $wpdb;

		if ( $session_id <= 0 ) {
			return null;
		}

		$sessions_t = DbTables::sessions();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Facade read; table via DbTables; id parameterized.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, class_id, instructor_id, start_datetime, end_datetime, status, cohort_id, pre_class_space_id, virtual_url
				 FROM %i WHERE id = %d",
				$sessions_t,
				$session_id
			),
			ARRAY_A
		);

		return is_array( $row ) ? self::hydrate( $row ) : null;
	}

	/**
	 * Record the lobby Space provisioned for a session. First write wins —
	 * the `pre_class_space_id IS NULL` guard makes sweep replays and
	 * duplicate spawns no-ops (the Courses `set_space_id` pattern). Returns
	 * true only when this call wrote the column.
	 */
	public static function set_pre_class_space( int $session_id, int $space_id ): bool {
		global $wpdb;

		if ( $session_id <= 0 || $space_id <= 0 ) {
			return false;
		}

		$sessions_t = DbTables::sessions();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Facade write; table via DbTables; values parameterized.
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET pre_class_space_id = %d WHERE id = %d AND pre_class_space_id IS NULL",
				$sessions_t,
				$space_id,
				$session_id
			)
		);

		return is_int( $updated ) && $updated > 0;
	}

	/**
	 * Clear the lobby binding (e.g. the lobby Space was purged after its
	 * retention window and the session — rescheduled — should be eligible to
	 * spawn a fresh one). Returns true when a non-null value was cleared.
	 */
	public static function clear_pre_class_space( int $session_id ): bool {
		global $wpdb;

		if ( $session_id <= 0 ) {
			return false;
		}

		$sessions_t = DbTables::sessions();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Facade write; table via DbTables; id parameterized.
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET pre_class_space_id = NULL WHERE id = %d AND pre_class_space_id IS NOT NULL",
				$sessions_t,
				$session_id
			)
		);

		return is_int( $updated ) && $updated > 0;
	}

	/**
	 * The confirmed roster for a session — who belongs in its lobby.
	 *
	 * `member_ids` are WP user ids for bookings with `status = 'confirmed'`
	 * (the house "will attend" state; `attended`/`no_show` are post-session
	 * terminals). Guest bookings (`client_id` NULL) and clients without a
	 * linked WP user resolve to nothing and are skipped — a lobby can only
	 * hold real members (ADR 0012 open decision 1: ids, not display tuples —
	 * consumers resolve display data from the WP user).
	 *
	 * @return array{member_ids: list<int>, instructor_id: int, instructor_user_id: int}
	 */
	public static function confirmed_roster( int $session_id ): array {
		global $wpdb;

		$empty = [
			'member_ids'         => [],
			'instructor_id'      => 0,
			'instructor_user_id' => 0,
		];

		if ( $session_id <= 0 ) {
			return $empty;
		}

		$session = self::find( $session_id );
		if ( null === $session ) {
			return $empty;
		}

		$bookings_t = DbTables::bookings();
		$clients_t  = DbTables::clients();

		// Hits bookings' session_status composite; clients joins on its PK.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Facade read; tables via DbTables; values parameterized.
		$user_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT c.user_id
				 FROM %i b
				 INNER JOIN %i c ON c.id = b.client_id
				 WHERE b.session_id = %d AND b.status = 'confirmed'
				   AND c.user_id IS NOT NULL AND c.user_id > 0
				 ORDER BY c.user_id ASC",
				$bookings_t,
				$clients_t,
				$session_id
			)
		);

		return [
			'member_ids'         => array_map( 'intval', is_array( $user_ids ) ? $user_ids : [] ),
			'instructor_id'      => (int) $session['instructor_id'],
			'instructor_user_id' => (int) $session['instructor_user_id'],
		];
	}

	/**
	 * The post whose title names this session, and 0 when there is not one.
	 *
	 * 🚨 A session points at exactly ONE of a class or a service — appointments carry
	 * `class_id = 0` — so reading `class_id` alone and handing it to `get_the_title()`
	 * is wrong twice over for an appointment. It names the wrong thing, and it does so
	 * dangerously: **`get_the_title( 0 )` falls back to the CURRENT GLOBAL POST.** On
	 * gathergrove.io's community home that rendered a real Discovery Call appointment as
	 * *"The Best WordPress Booking Plugin for Yoga and Fitness Studios"* — a blog post,
	 * advertised to members as the next thing on the calendar, complete with "1 spot left".
	 *
	 * The failure is silent and context-dependent: with no global post it returns an empty
	 * string, so it looks fine everywhere except the one place it matters.
	 *
	 * Mirrors {@see DemoMode::is_live_session()}, which has always asked the same question
	 * the same way — whichever of the two ids is populated is the offering.
	 *
	 * @param array<string, mixed> $row
	 */
	private static function offering_id( array $row ): int {
		$service_id = (int) ( $row['service_id'] ?? 0 );

		return $service_id > 0 ? $service_id : (int) ( $row['class_id'] ?? 0 );
	}

	/**
	 * Title for a session, never falling through to the global post.
	 *
	 * @param array<string, mixed> $row
	 */
	private static function session_title( array $row ): string {
		$offering_id = self::offering_id( $row );

		return $offering_id > 0 ? (string) get_the_title( $offering_id ) : '';
	}

	/**
	 * Normalize a raw session row into the facade shape. `title` is the
	 * parent class's post title, best-effort ('' when the post is gone) —
	 * so a lobby can be named "Pre-class: Vinyasa Flow" without the
	 * consumer touching Booking's CPTs.
	 *
	 * `pre_class_lobby` reports the offering's opt-in. It is always true on
	 * rows from {@see self::upcoming_without_lobby()} (the JOIN already
	 * required it) and answers honestly on a {@see self::find()} — which is
	 * how the sunset path can tell a lobby that was asked for from one left
	 * over after the studio changed its mind.
	 *
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private static function hydrate( array $row ): array {
		$instructor_id = (int) $row['instructor_id'];
		$class_id      = (int) $row['class_id'];

		return [
			'id'                 => (int) $row['id'],
			'title'              => self::session_title( $row ),
			'pre_class_lobby'    => '1' === (string) get_post_meta( $class_id, self::META_LOBBY_OPT_IN, true ),
			'start_datetime'     => (string) $row['start_datetime'],
			'end_datetime'       => (string) $row['end_datetime'],
			'status'             => (string) $row['status'],
			'instructor_id'      => $instructor_id,
			'instructor_user_id' => $instructor_id > 0 ? (int) get_post_meta( $instructor_id, 'gg_instructor_user_id', true ) : 0,
			'cohort_id'          => null === $row['cohort_id'] ? null : (int) $row['cohort_id'],
			'pre_class_space_id' => null === $row['pre_class_space_id'] ? null : (int) $row['pre_class_space_id'],
			'virtual_url'        => null === ( $row['virtual_url'] ?? null ) ? null : (string) $row['virtual_url'],
		];
	}
}
