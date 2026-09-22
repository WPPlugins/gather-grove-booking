<?php
/**
 * Roster-wide waiver compliance — "who still owes a signature?".
 *
 * Waiver state was only ever visible one client at a time (the signature
 * history inside the Clients drawer), so the question a studio actually
 * asks after revising a waiver — *who hasn't signed the new one* — had no
 * answer short of hand-written SQL. This service is that answer.
 *
 * It reads `gg_waiver_signatures` and NOTHING ELSE for signature state.
 * ⚠ `gg_clients.waiver_signed_at` / `gg_clients.waiver_version` are DEAD
 * COLUMNS — they survive in the schema but no code has written them since
 * the signatures table landed, so a report built on them would show a fully
 * compliant studio as having never signed anything.
 *
 * Classification delegates to `WaiverService::has_valid_signature()` for the
 * pass/fail verdict (rule 73 — version match + expiry) so this screen and
 * the booking gate can never disagree about who is compliant. The extra
 * granularity here (outdated vs expired vs never) is presentation on top of
 * that same verdict, not a second implementation of it.
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\Logger;

final class WaiverComplianceService {

	/** Compliance verdicts. Only STATUS_SIGNED clears the booking gate. */
	public const STATUS_SIGNED   = 'signed';
	public const STATUS_OUTDATED = 'outdated';
	public const STATUS_EXPIRED  = 'expired';
	public const STATUS_NEVER    = 'never';

	/**
	 * Why a row is in the state it's in. The distinction that matters
	 * operationally is *asked and lapsed* vs *never asked at all* — the first
	 * is chased with a reminder, the second means the person reached a class
	 * through a path that never presented a waiver (bulk import, walk-in,
	 * admin booking, gifted seat, membership auto-enrolment) and needs a
	 * signature collected in person or recorded from paper.
	 */
	public const REASON_CURRENT         = 'current';
	public const REASON_VERSION_CHANGED = 'version_changed';
	public const REASON_LAPSED          = 'lapsed';
	public const REASON_FLAGGED_PENDING = 'flagged_pending';
	public const REASON_NEVER_PROMPTED  = 'never_prompted';

	/**
	 * Ceiling on the roster this screen will classify in one pass.
	 *
	 * Classification happens in PHP (so it can call the canonical
	 * has_valid_signature()), which means the candidate set is materialised
	 * before it can be filtered or paginated. 20k covers any studio that
	 * isn't a franchise; past it we truncate — and say so, loudly, rather
	 * than quietly rendering a partial roster that reads as complete.
	 */
	private const MAX_ROSTER = 20000;

	/** Booking states that make somebody a person the studio actually sees. */
	private const ACTIVE_BOOKING_STATES = [ 'confirmed', 'attended', 'pending' ];

	/**
	 * Every active waiver, in title order. These are the waivers the booking
	 * gate can actually refuse on, so they're the only ones worth reporting.
	 *
	 * @return \WP_Post[]
	 */
	public static function active_waivers(): array {
		return get_posts(
			[
				'post_type'        => 'ggrove_waiver',
				'post_status'      => 'publish',
				'numberposts'      => 50,
				'orderby'          => 'title',
				'order'            => 'ASC',
				'suppress_filters' => false,
				'meta_query'       => [
					[
						'key'   => 'gg_waiver_active',
						'value' => '1',
					],
				],
			]
		);
	}

	/**
	 * Compliance rows for one waiver, newest-problem-first.
	 *
	 * @param int                  $waiver_id Waiver post to report on.
	 * @param array<string, mixed> $args      {
	 *     @type string $status Filter to one STATUS_* value, 'owing' for
	 *                          everything that isn't signed, or '' for all.
	 *     @type string $search Case-insensitive name/email substring.
	 *     @type bool   $upcoming_only Restrict to clients holding a booking on
	 *                          a session that hasn't happened yet.
	 * }
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_rows( int $waiver_id, array $args = [] ): array {
		$rows = self::build_roster( $waiver_id, ! empty( $args['upcoming_only'] ) );

		$status = (string) ( $args['status'] ?? '' );
		if ( '' !== $status ) {
			$rows = array_values( array_filter(
				$rows,
				static function ( array $row ) use ( $status ): bool {
					return 'owing' === $status
						? self::STATUS_SIGNED !== $row['status']
						: $status === $row['status'];
				}
			) );
		}

		$search = trim( (string) ( $args['search'] ?? '' ) );
		if ( '' !== $search ) {
			$needle = function_exists( 'mb_strtolower' ) ? mb_strtolower( $search ) : strtolower( $search );
			$rows   = array_values( array_filter(
				$rows,
				static function ( array $row ) use ( $needle ): bool {
					$haystack = strtolower( $row['name'] . ' ' . $row['email'] );
					return str_contains( $haystack, $needle );
				}
			) );
		}

		return $rows;
	}

	/**
	 * Headline counts for one waiver — the four verdicts plus the two numbers
	 * that decide whether a reminder email is even an option.
	 *
	 * @return array<string, int>
	 */
	public static function get_summary( int $waiver_id, bool $upcoming_only = false ): array {
		$summary = [
			self::STATUS_SIGNED   => 0,
			self::STATUS_OUTDATED => 0,
			self::STATUS_EXPIRED  => 0,
			self::STATUS_NEVER    => 0,
			'owing'               => 0,
			'owing_reachable'     => 0,
			'owing_unreachable'   => 0,
		];

		foreach ( self::build_roster( $waiver_id, $upcoming_only ) as $row ) {
			++$summary[ $row['status'] ];

			if ( self::STATUS_SIGNED === $row['status'] ) {
				continue;
			}

			++$summary['owing'];
			if ( '' !== $row['email'] ) {
				++$summary['owing_reachable'];
			} else {
				++$summary['owing_unreachable'];
			}
		}

		return $summary;
	}

	/**
	 * Every active waiver this client currently owes a signature on.
	 *
	 * Same scoping as the roster, asked per-person: the studio waiver is owed
	 * by anyone, a class- or service-bound waiver only by someone who actually
	 * holds a booking on that subject. Used by the reminder-link page so a
	 * client is never shown a waiver the booking gate would not ask them for.
	 *
	 * @return int[] Waiver post IDs.
	 */
	public static function waivers_owed_by( int $client_id ): array {
		if ( $client_id <= 0 ) {
			return [];
		}

		$owed = [];

		foreach ( self::active_waivers() as $waiver ) {
			$waiver_id = (int) $waiver->ID;

			if ( WaiverService::has_valid_signature( $client_id, $waiver_id ) ) {
				continue;
			}

			$subject_ids = self::subject_scope( $waiver_id );
			if ( is_array( $subject_ids ) && ! self::client_booked_subject( $client_id, $subject_ids ) ) {
				continue;
			}

			$owed[] = $waiver_id;
		}

		return $owed;
	}

	/**
	 * True when the client holds a live booking on any of the given class /
	 * service posts.
	 *
	 * @param int[] $subject_ids
	 */
	private static function client_booked_subject( int $client_id, array $subject_ids ): bool {
		if ( empty( $subject_ids ) ) {
			return false;
		}

		global $wpdb;

		$bookings_t = DbTables::bookings();
		$sessions_t = DbTables::sessions();
		$states     = implode( ',', self::ACTIVE_BOOKING_STATES );
		$subjects   = implode( ',', array_map( 'intval', $subject_ids ) );

		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT b.id
				 FROM %i b
				 INNER JOIN %i sess ON sess.id = b.session_id
				 WHERE b.client_id = %d
				   AND FIND_IN_SET( b.status, %s )
				   AND ( FIND_IN_SET( sess.class_id, %s ) OR FIND_IN_SET( sess.service_id, %s ) )
				 LIMIT 1",
				$bookings_t,
				$sessions_t,
				$client_id,
				$states,
				$subjects,
				$subjects
			)
		);

		return null !== $found;
	}

	/**
	 * Human-readable label for a status. Kept here rather than in the page so
	 * the CSV export and the table can never drift apart.
	 */
	public static function status_label( string $status ): string {
		switch ( $status ) {
			case self::STATUS_SIGNED:
				return __( 'Signed', 'gather-grove-booking' );
			case self::STATUS_OUTDATED:
				return __( 'Outdated version', 'gather-grove-booking' );
			case self::STATUS_EXPIRED:
				return __( 'Expired', 'gather-grove-booking' );
			case self::STATUS_NEVER:
			default:
				return __( 'Never signed', 'gather-grove-booking' );
		}
	}

	/**
	 * Human-readable explanation of how a row got into its state.
	 */
	public static function reason_label( string $reason ): string {
		switch ( $reason ) {
			case self::REASON_CURRENT:
				return __( 'Up to date', 'gather-grove-booking' );
			case self::REASON_VERSION_CHANGED:
				return __( 'Waiver was revised since they signed', 'gather-grove-booking' );
			case self::REASON_LAPSED:
				return __( 'Signature passed its expiry', 'gather-grove-booking' );
			case self::REASON_FLAGGED_PENDING:
				return __( 'Booked without signing — flagged at the time', 'gather-grove-booking' );
			case self::REASON_NEVER_PROMPTED:
			default:
				return __( 'Never presented a waiver', 'gather-grove-booking' );
		}
	}

	// -----------------------------------------------------------------------
	// Internals
	// -----------------------------------------------------------------------

	/**
	 * Builds the unfiltered roster for a waiver: one row per client who has at
	 * least one live booking, carrying their latest signature for THIS waiver
	 * and enough booking context to explain the verdict.
	 *
	 * Cached per (waiver, scope) for the life of the request — the page asks
	 * for the summary and the rows separately and they must agree.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function build_roster( int $waiver_id, bool $upcoming_only ): array {
		static $cache = [];

		$key = $waiver_id . ':' . ( $upcoming_only ? 'upcoming' : 'all' );
		if ( isset( $cache[ $key ] ) ) {
			return $cache[ $key ];
		}

		if ( $waiver_id <= 0 ) {
			return [];
		}

		// Who can even owe this waiver? The studio waiver applies to every
		// booking, so its roster is every booker. A class- or service-bound
		// waiver is owed ONLY by people who booked that subject — reporting it
		// against the whole roster would invent hundreds of violations, and
		// (worse) a bulk reminder would chase people for a waiver the booking
		// gate would never ask them for.
		$subject_ids = self::subject_scope( $waiver_id );
		if ( is_array( $subject_ids ) && empty( $subject_ids ) ) {
			$cache[ $key ] = [];
			return [];
		}

		global $wpdb;

		$clients_t  = DbTables::clients();
		$bookings_t = DbTables::bookings();
		$sessions_t = DbTables::sessions();
		$states     = implode( ',', self::ACTIVE_BOOKING_STATES );

		// The "did anybody ever tell them?" signal. A booking carrying the
		// bypass note (walk-in / admin / guest seat / gifted / auto-enrol) was
		// deliberately let through with the waiver recorded as owed; a booking
		// with no note at all on an unsigned client came from a path that
		// never ran the gate, which in practice means a bulk or scripted
		// insert. The two need different follow-up, so we count them apart.
		// One sessions join serves both the upcoming-only filter and the
		// subject scope. It is a LEFT JOIN on the session primary key with each
		// filter behind a bound flag: with both flags off nothing is filtered
		// (an orphaned booking still counts, as it did with no join at all);
		// with a flag on, a booking whose session is missing compares NULL and
		// falls out — exactly what the former conditional INNER JOIN did.
		$scope_subjects = is_array( $subject_ids ) ? implode( ',', array_map( 'intval', $subject_ids ) ) : '';

		$clients = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT c.id,
				        c.name,
				        c.user_id,
				        c.is_guest,
				        c.household_parent_id,
				        COALESCE( NULLIF( c.email, '' ), u.user_email, '' ) AS email,
				        COUNT( b.id ) AS booking_count,
				        SUM( CASE WHEN b.notes LIKE %s THEN 1 ELSE 0 END ) AS flagged_count,
				        MAX( b.created_at ) AS last_booking_at
				 FROM %i c
				 INNER JOIN %i b
				         ON b.client_id = c.id
				        AND FIND_IN_SET( b.status, %s )
				        AND b.is_demo = 0
				 LEFT JOIN %i sess ON sess.id = b.session_id
				 LEFT JOIN {$wpdb->users} u ON u.ID = c.user_id
				 WHERE c.is_demo = 0
				   AND ( %d = 0 OR sess.start_datetime >= UTC_TIMESTAMP() )
				   AND ( %d = 0 OR FIND_IN_SET( sess.class_id, %s ) OR FIND_IN_SET( sess.service_id, %s ) )
				 GROUP BY c.id, c.name, c.user_id, c.is_guest, c.household_parent_id, email
				 ORDER BY c.name ASC
				 LIMIT %d",
				'%' . $wpdb->esc_like( 'Waiver pending' ) . '%',
				$clients_t,
				$bookings_t,
				$states,
				$sessions_t,
				(int) $upcoming_only,
				(int) is_array( $subject_ids ),
				$scope_subjects,
				$scope_subjects,
				self::MAX_ROSTER + 1
			)
		);

		if ( ! is_array( $clients ) ) {
			$clients = [];
		}

		if ( count( $clients ) > self::MAX_ROSTER ) {
			$clients = array_slice( $clients, 0, self::MAX_ROSTER );
			Logger::warning(
				'Waiver compliance roster truncated — studio exceeds the reportable ceiling.',
				[ 'waiver_id' => $waiver_id, 'ceiling' => self::MAX_ROSTER ]
			);
		}

		$signatures = self::latest_signatures( $waiver_id );
		$rows       = [];

		foreach ( $clients as $client ) {
			$client_id = (int) $client->id;
			$signature = $signatures[ $client_id ] ?? null;

			// The verdict itself comes from the same method the booking gate
			// calls, so a row reading "Signed" here is exactly a row that
			// won't be stopped at checkout.
			$is_valid = WaiverService::has_valid_signature( $client_id, $waiver_id );

			[ $status, $reason ] = self::classify(
				$is_valid,
				$signature,
				$waiver_id,
				(int) $client->flagged_count
			);

			$rows[] = [
				'client_id'       => $client_id,
				'name'            => (string) ( $client->name ?? '' ),
				'email'           => (string) ( $client->email ?? '' ),
				'user_id'         => (int) ( $client->user_id ?? 0 ),
				'is_guest'        => 1 === (int) ( $client->is_guest ?? 0 ),
				'is_dependent'    => (int) ( $client->household_parent_id ?? 0 ) > 0,
				'booking_count'   => (int) $client->booking_count,
				'last_booking_at' => (string) ( $client->last_booking_at ?? '' ),
				'signed_at'       => $signature ? (string) $signature->signed_at : '',
				'signed_version'  => $signature ? (string) $signature->version_signed : '',
				'method'          => $signature ? (string) $signature->method : '',
				'status'          => $status,
				'reason'          => $reason,
			];
		}

		// Problems first — a compliance screen opens on the work, not on the
		// people who are already fine.
		usort(
			$rows,
			static function ( array $a, array $b ): int {
				$rank = [
					self::STATUS_NEVER    => 0,
					self::STATUS_EXPIRED  => 1,
					self::STATUS_OUTDATED => 2,
					self::STATUS_SIGNED   => 3,
				];
				$diff = $rank[ $a['status'] ] <=> $rank[ $b['status'] ];
				return 0 !== $diff ? $diff : strcasecmp( $a['name'], $b['name'] );
			}
		);

		$cache[ $key ] = $rows;

		return $rows;
	}

	/**
	 * Turns the pass/fail verdict plus the signature row into the finer
	 * status + reason the screen shows.
	 *
	 * @param object|null $signature Latest signature row, or null.
	 * @return array{0: string, 1: string}
	 */
	private static function classify( bool $is_valid, ?object $signature, int $waiver_id, int $flagged_count ): array {
		if ( $is_valid ) {
			return [ self::STATUS_SIGNED, self::REASON_CURRENT ];
		}

		if ( null === $signature ) {
			// Never signed. The bypass note is the only durable record that
			// anybody was ever asked, so it's what separates "we let them in
			// and flagged it" from "nothing ever presented a waiver".
			return [
				self::STATUS_NEVER,
				$flagged_count > 0 ? self::REASON_FLAGGED_PENDING : self::REASON_NEVER_PROMPTED,
			];
		}

		$current_version = (string) get_post_meta( $waiver_id, 'gg_waiver_version', true );
		if ( (string) $signature->version_signed !== $current_version ) {
			return [ self::STATUS_OUTDATED, self::REASON_VERSION_CHANGED ];
		}

		// Same version but the gate still refused it — that only leaves the
		// valid_for_days clock.
		return [ self::STATUS_EXPIRED, self::REASON_LAPSED ];
	}

	/**
	 * Which classes / services bind this waiver, or null when it applies
	 * studio-wide.
	 *
	 * Mirrors the union `WaiverService::get_required_waiver_ids_for()` builds
	 * at booking time, read backwards: that method asks "which waivers does
	 * this subject need", this one asks "which subjects need this waiver".
	 * The studio waiver short-circuits to null (everyone owes it) — including
	 * when it is ALSO named on a class, since the wider scope wins.
	 *
	 * An empty array means nothing references this waiver, so nobody can owe
	 * it. That is a meaningful answer, not a missing one — hence null vs [].
	 *
	 * @return int[]|null Subject post IDs, or null for studio-wide.
	 */
	private static function subject_scope( int $waiver_id ): ?array {
		$studio_waiver_id = (int) \GatherGrove\Booking\Admin\Settings\SettingsManager::get( 'general.studio_waiver_id', 0 );
		if ( $waiver_id === $studio_waiver_id ) {
			return null;
		}

		global $wpdb;

		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT post_id
				 FROM {$wpdb->postmeta}
				 WHERE meta_key IN ( 'gg_class_required_waiver', 'gg_service_required_waiver' )
				   AND meta_value = %s",
				(string) $waiver_id
			)
		);

		return array_values( array_unique( array_map( 'intval', (array) $ids ) ) );
	}

	/**
	 * Latest signature per client for one waiver, keyed by client_id.
	 *
	 * @return array<int, object>
	 */
	private static function latest_signatures( int $waiver_id ): array {
		global $wpdb;

		$sig_t = DbTables::waiver_signatures();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is a class constant; waiver id is bound.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT client_id, version_signed, signed_at, method
				 FROM %i
				 WHERE waiver_id = %d
				 ORDER BY signed_at ASC",
				$sig_t,
				$waiver_id
			)
		);

		$map = [];
		foreach ( (array) $rows as $row ) {
			// Ascending order means the last write per client wins, which is
			// the newest signature — matching WaiverSignature::find_latest().
			$map[ (int) $row->client_id ] = $row;
		}

		return $map;
	}
}
