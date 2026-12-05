<?php
/**
 * SessionInstructors — the single source of truth for a session's teaching team.
 *
 * Team Teaching arc, Phase 0 (foundation). A class or session can be taught by
 * more than one instructor: a LEAD (instructor of record) plus zero or more
 * CO-instructors. The lead lives on `gg_sessions.instructor_id` (resolving the
 * rule-51 substitute) and is NEVER touched by this arc — every existing read
 * (reporting, conflict-detection, payouts, portal ownership) keeps working
 * unchanged. Co-instructors are purely additive, stored in the
 * `gg_session_instructors` junction table (per session) and the
 * `gg_class_co_instructor_ids` JSON meta (the class-level default team).
 *
 * Every display + access site MUST route through this helper rather than
 * unioning `instructor_id` reads by hand (design principle: one resolver,
 * not fifteen ad-hoc reads).
 *
 * Identifiers: `instructor_id` here is a `ggrove_instructor` POST id, NOT a WP
 * user id (consistent with `gg_sessions.instructor_id`).
 *
 * See docs/team-teaching-spec.md and docs/booking-contract.md §6.
 *
 * @package GatherGrove\Booking\Services
 * @since 1.15.0
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

use GatherGrove\Booking\Models\DbTables;

defined( 'ABSPATH' ) || exit;

final class SessionInstructors {

	/** The only junction role in Phase 0 (leaves room for 'assistant' etc.). */
	public const ROLE_CO = 'co';

	// ---------------------------------------------------------------------
	// Reads
	// ---------------------------------------------------------------------

	/**
	 * Who actually teaches a session: the substitute when one is set
	 * (rule 51), else the instructor of record.
	 */
	public static function effective_id( int $instructor_id, int $is_substitute, ?int $sub_instructor_id ): int {
		return 1 === $is_substitute && (int) $sub_instructor_id > 0 ? (int) $sub_instructor_id : $instructor_id;
	}

	/**
	 * The three instructor columns a session should hold after Edit Session.
	 *
	 * 🚨 **An edit that does not change the instructor changes nothing here**
	 * (audit 2026-11 round two, R2-H1 / R2-M12). The form submits the person
	 * teaching. When that is who already teaches, the stored columns are
	 * returned as they are — so editing a note on a session with a substitute
	 * no longer removes the substitute, and a session whose schedule block
	 * has its own instructor is not turned into a "substitute" booking.
	 *
	 * Otherwise rule 51: someone other than the class's instructor is a
	 * substitute, and `instructor_id` stays pinned to the class's instructor.
	 *
	 * @param int      $submitted           The instructor chosen in the form.
	 * @param int      $class_instructor_id The class's own instructor (0 = none).
	 * @param int      $current_id          Stored instructor of record.
	 * @param int      $current_is_sub      Stored is_substitute.
	 * @param int|null $current_sub_id      Stored sub_instructor_id.
	 * @return array{instructor_id:int,is_substitute:int,sub_instructor_id:int|null}
	 */
	public static function columns_after_edit( int $submitted, int $class_instructor_id, int $current_id, int $current_is_sub, ?int $current_sub_id ): array {
		if ( $submitted === self::effective_id( $current_id, $current_is_sub, $current_sub_id ) ) {
			$keeps_sub = 1 === $current_is_sub && (int) $current_sub_id > 0;

			return [
				'instructor_id'     => $current_id,
				'is_substitute'     => $keeps_sub ? 1 : 0,
				'sub_instructor_id' => $keeps_sub ? (int) $current_sub_id : null,
			];
		}

		$is_substitute = $submitted !== $class_instructor_id && $class_instructor_id > 0;

		return [
			'instructor_id'     => $is_substitute ? $class_instructor_id : $submitted,
			'is_substitute'     => $is_substitute ? 1 : 0,
			'sub_instructor_id' => $is_substitute ? $submitted : null,
		];
	}

	/**
	 * Ordered teaching team for a session: [lead, …co].
	 *
	 * The lead slot resolves the active substitute (rule 51). Co-instructors
	 * follow in display order. Deduped; empty entries dropped. This is the one
	 * source of truth for display.
	 *
	 * @return int[] ggrove_instructor post IDs.
	 */
	public static function for_session( int $session_id ): array {
		$lead = self::resolved_lead( $session_id );
		$team = array_merge( $lead > 0 ? [ $lead ] : [], self::co_for_session( $session_id ) );

		return array_values( array_unique( array_filter( array_map( 'intval', $team ) ) ) );
	}

	/**
	 * Co-instructor post IDs for a session, ordered by display position.
	 *
	 * @return int[]
	 */
	public static function co_for_session( int $session_id ): array {
		if ( $session_id <= 0 ) {
			return [];
		}

		global $wpdb;
		$table = DbTables::session_instructors();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT instructor_id FROM %i
				 WHERE session_id = %d AND role = %s
				 ORDER BY position ASC, id ASC",
				$table,
				$session_id,
				self::ROLE_CO
			)
		);

		return array_map( 'intval', (array) $rows );
	}

	/**
	 * True when the instructor is the lead of record, the active substitute, or
	 * a co-instructor on this session. The one source of truth for access.
	 *
	 * Mirrors the existing InstructorController permission (rule 51): the
	 * of-record `instructor_id` AND the active substitute both retain access —
	 * a substituted-out lead is still granted access — plus every co-instructor.
	 */
	public static function teaches( int $instructor_id, int $session_id ): bool {
		if ( $instructor_id <= 0 || $session_id <= 0 ) {
			return false;
		}

		$row = self::session_row( $session_id );
		if ( null !== $row ) {
			if ( $instructor_id === (int) $row->instructor_id ) {
				return true; // Lead of record (retains access even when subbed).
			}
			if ( 1 === (int) $row->is_substitute && $instructor_id === (int) $row->sub_instructor_id ) {
				return true; // Active substitute.
			}
		}

		return in_array( $instructor_id, self::co_for_session( $session_id ), true );
	}

	/**
	 * Class-level default team: [lead, …co] from class meta.
	 *
	 * Used by the metabox + class-level dynamic tags. The lead is the raw
	 * `gg_class_instructor_id` (no substitute concept at the class level).
	 *
	 * @return int[]
	 */
	public static function for_class( int $class_id ): array {
		$lead = (int) get_post_meta( $class_id, 'gg_class_instructor_id', true );
		$team = array_merge( $lead > 0 ? [ $lead ] : [], self::class_co_ids( $class_id ) );

		return array_values( array_unique( array_filter( array_map( 'intval', $team ) ) ) );
	}

	/**
	 * Co-instructor post IDs configured at the class level (the default team).
	 *
	 * @return int[]
	 */
	public static function class_co_ids( int $class_id ): array {
		$raw = get_post_meta( $class_id, 'gg_class_co_instructor_ids', true );

		$decoded = is_array( $raw ) ? $raw : json_decode( (string) $raw, true );
		if ( ! is_array( $decoded ) ) {
			return [];
		}

		return array_values( array_unique( array_filter( array_map( 'intval', $decoded ) ) ) );
	}

	// ---------------------------------------------------------------------
	// Display helpers (Phase 1)
	// ---------------------------------------------------------------------

	/**
	 * Display rows for a session's co-instructors, in order.
	 *
	 * @return array<int, array{id:int, name:string, url:string}>
	 */
	public static function co_for_session_named( int $session_id ): array {
		return self::named( self::co_for_session( $session_id ) );
	}

	/**
	 * Display rows for a class's default co-instructors, in order.
	 *
	 * @return array<int, array{id:int, name:string, url:string}>
	 */
	public static function co_for_class_named( int $class_id ): array {
		return self::named( self::class_co_ids( $class_id ) );
	}

	/**
	 * Display rows for a class's whole team `[lead, …co]`, in order.
	 *
	 * @return array<int, array{id:int, name:string, url:string}>
	 */
	public static function for_class_named( int $class_id ): array {
		return self::named( self::for_class( $class_id ) );
	}

	/**
	 * Public: maps an arbitrary ordered list of instructor post IDs (e.g. the
	 * result of `for_session()`) → `{id, name, url}` display rows.
	 *
	 * @param int[] $ids
	 * @return array<int, array{id:int, name:string, url:string}>
	 */
	public static function names_from_ids( array $ids ): array {
		return self::named( $ids );
	}

	/**
	 * Maps instructor post IDs → `{id, name, url}`, dropping any that no longer
	 * resolve to a titled post (deleted / draft instructors silently vanish).
	 *
	 * @param int[] $ids
	 * @return array<int, array{id:int, name:string, url:string}>
	 */
	private static function named( array $ids ): array {
		$out = [];
		foreach ( $ids as $id ) {
			$id    = (int) $id;
			$title = (string) get_the_title( $id );
			if ( '' === $title ) {
				continue;
			}
			$out[] = [
				'id'   => $id,
				'name' => $title,
				'url'  => (string) get_permalink( $id ),
			];
		}

		return $out;
	}

	/**
	 * Joins names with an Oxford-style ampersand tail:
	 * `[A]` → "A", `[A,B]` → "A & B", `[A,B,C]` → "A, B & C". Plain text.
	 *
	 * @param string[] $names
	 */
	public static function join_names( array $names ): string {
		$names = array_values( array_filter( array_map( 'trim', $names ) ) );
		$count = count( $names );
		if ( 0 === $count ) {
			return '';
		}
		if ( 1 === $count ) {
			return $names[0];
		}
		$last = array_pop( $names );

		return implode( ', ', $names ) . ' & ' . $last;
	}

	/**
	 * The "with Sam & Jordan" co-instructor clause for a set of names.
	 * Empty when there are no co-instructors. Plain text — caller escapes.
	 *
	 * @param string[] $co_names
	 */
	public static function with_clause( array $co_names ): string {
		$joined = self::join_names( $co_names );
		if ( '' === $joined ) {
			return '';
		}

		/* translators: %s is a list of co-instructor names, e.g. "Sam & Jordan". */
		return sprintf( __( 'with %s', 'gather-grove-booking' ), $joined );
	}

	// ---------------------------------------------------------------------
	// Writes
	// ---------------------------------------------------------------------

	/**
	 * Replaces a session's co-instructor team.
	 *
	 * Dedups the session's own lead (raw `instructor_id`) out of the co list so
	 * the instructor of record can never double as a co-instructor. Fires
	 * `gather_grove_session_team_changed` post-write only when the set actually
	 * changes (rule 7).
	 *
	 * @param int[] $co_ids Desired co-instructor post IDs, in display order.
	 */
	public static function set_session_team( int $session_id, array $co_ids ): void {
		if ( $session_id <= 0 ) {
			return;
		}

		global $wpdb;
		$table = DbTables::session_instructors();

		$lead = self::raw_lead( $session_id );

		// Dedup + drop the lead + drop empties, preserving the first occurrence
		// order of each id.
		$clean = [];
		foreach ( $co_ids as $iid ) {
			$iid = (int) $iid;
			if ( $iid <= 0 || $iid === $lead ) {
				continue;
			}
			$clean[ $iid ] = true;
		}
		$clean = array_keys( $clean );

		$old = self::co_for_session( $session_id );
		if ( $old === $clean ) {
			return; // No change — skip the write + the action.
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $table, [ 'session_id' => $session_id ], [ '%d' ] );

		$position = 0;
		foreach ( $clean as $iid ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->insert(
				$table,
				[
					'session_id'    => $session_id,
					'instructor_id' => $iid,
					'role'          => self::ROLE_CO,
					'position'      => $position++,
					'created_at'    => current_time( 'mysql', true ),
				],
				[ '%d', '%d', '%s', '%d', '%s' ]
			);
		}

		/**
		 * Fires after a session's co-instructor team changes.
		 *
		 * @param int   $session_id The session whose team changed.
		 * @param int[] $old_ids    Previous co-instructor post IDs.
		 * @param int[] $new_ids    New co-instructor post IDs.
		 */
		do_action( 'gather_grove_session_team_changed', $session_id, $old, $clean );
	}

	/**
	 * Listener for `gather_grove_session_generated` — seeds the class default
	 * co-team onto a freshly generated session.
	 *
	 * Wired in Plugin::register_hooks(). Reading post meta per session is cheap
	 * (object-cached). No team configured → leave the junction empty.
	 */
	public static function on_session_generated( int $session_id, int $class_id ): void {
		$co = self::class_co_ids( $class_id );
		if ( empty( $co ) ) {
			return;
		}

		self::set_session_team( $session_id, $co );
	}

	/**
	 * Pushes the class default co-team onto existing future scheduled sessions.
	 *
	 * Mirrors the apply-scope behaviour the lead instructor already has. In
	 * Phase 0 there are no per-session co overrides, so 'non_overridden' and
	 * 'all' are equivalent — both replace each future session's co-team.
	 *
	 * @return int Number of future sessions visited.
	 */
	public static function apply_class_team_to_future_sessions( int $class_id ): int {
		if ( $class_id <= 0 ) {
			return 0;
		}

		global $wpdb;
		$sessions_t = DbTables::sessions();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM %i
				 WHERE class_id = %d
				   AND status = 'scheduled'
				   AND start_datetime > UTC_TIMESTAMP()",
				$sessions_t,
				$class_id
			)
		);

		$co    = self::class_co_ids( $class_id );
		$count = 0;
		foreach ( $ids as $sid ) {
			self::set_session_team( (int) $sid, $co );
			++$count;
		}

		return $count;
	}

	/**
	 * Cleans up every reference to a deleted instructor (rule 97 sibling).
	 *
	 * The junction keys on ggrove_instructor POST ids, so the orphaning event is
	 * deletion of the ggrove_instructor CPT post — NOT WP-user deletion (which
	 * leaves the instructor post intact). Removes the instructor's junction
	 * rows and strips its id from every class's co-instructor meta.
	 */
	public static function purge_instructor( int $instructor_id ): void {
		if ( $instructor_id <= 0 ) {
			return;
		}

		global $wpdb;
		$table = DbTables::session_instructors();

		// Sessions whose co-team will change, captured before the delete so the
		// post-delete action carries the resulting (shrunk) team.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$affected = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT session_id FROM %i WHERE instructor_id = %d",
				$table,
				$instructor_id
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $table, [ 'instructor_id' => $instructor_id ], [ '%d' ] );

		// Strip the id from every class-level co-instructor meta that names it.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$meta_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s",
				'gg_class_co_instructor_ids'
			)
		);

		foreach ( (array) $meta_rows as $row ) {
			$ids = json_decode( (string) $row->meta_value, true );
			if ( ! is_array( $ids ) ) {
				continue;
			}
			$filtered = array_values(
				array_filter(
					array_map( 'intval', $ids ),
					static fn( int $i ): bool => $i !== $instructor_id
				)
			);
			if ( count( $filtered ) !== count( $ids ) ) {
				update_post_meta( (int) $row->post_id, 'gg_class_co_instructor_ids', wp_json_encode( $filtered, JSON_UNESCAPED_UNICODE ) );
			}
		}

		foreach ( (array) $affected as $sid ) {
			do_action( 'gather_grove_session_team_changed', (int) $sid, [], self::co_for_session( (int) $sid ) );
		}
	}

	// ---------------------------------------------------------------------
	// Internal
	// ---------------------------------------------------------------------

	/**
	 * The session's lead instructor, resolving the active substitute (rule 51).
	 */
	private static function resolved_lead( int $session_id ): int {
		$row = self::session_row( $session_id );
		if ( null === $row ) {
			return 0;
		}

		if ( 1 === (int) $row->is_substitute && (int) $row->sub_instructor_id > 0 ) {
			return (int) $row->sub_instructor_id;
		}

		return (int) $row->instructor_id;
	}

	/**
	 * The session's instructor of record (raw `instructor_id`, substitute
	 * ignored) — used to dedup the lead out of the co list at write time.
	 */
	private static function raw_lead( int $session_id ): int {
		$row = self::session_row( $session_id );

		return null === $row ? 0 : (int) $row->instructor_id;
	}

	private static function session_row( int $session_id ): ?object {
		if ( $session_id <= 0 ) {
			return null;
		}

		global $wpdb;
		$sessions_t = DbTables::sessions();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT instructor_id, sub_instructor_id, is_substitute
				 FROM %i WHERE id = %d",
				$sessions_t,
				$session_id
			)
		);

		return $row ?: null;
	}
}
