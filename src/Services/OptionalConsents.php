<?php
/**
 * Optional consents (rule 247) — the one reader and writer.
 *
 * A studio asks permission for something that is not a condition of
 * attending: photos and video of a child, a first name in the newsletter.
 * Each person answers Authorize or Do not authorize, or skips it, at
 * membership purchase and at class booking. A parent answers for their
 * children (one answer per child).
 *
 * 🚨 Three things this must never do:
 *  - gate anything. Every caller records answers AFTER its own work has
 *    been accepted, and a bad answer is dropped, never refused;
 *  - read silence as yes. No row (or a row for an older version) is
 *    `unanswered`, and only an explicit `authorized` row is a yes;
 *  - be satisfied by anything else. Signing a waiver or submitting a form
 *    records nothing here.
 *
 * Storage is append-only (`gg_opt_consent_answers`): the newest row per
 * (client, consent) is the current answer, every earlier row is the
 * who-and-when history.
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\PostTypes\OptionalConsentPostType;
use GatherGrove\Booking\Utilities\Logger;

defined( 'ABSPATH' ) || exit;

final class OptionalConsents {

	public const AUTHORIZED = 'authorized';
	public const DECLINED   = 'declined';
	/** Reserved for the My Account follow-up: a yes taken back. */
	public const WITHDRAWN = 'withdrawn';
	/** A status only — never stored. */
	public const UNANSWERED = 'unanswered';

	public const SOURCE_MEMBERSHIP = 'membership';
	public const SOURCE_BOOKING    = 'booking';
	public const SOURCE_STAFF      = 'staff';
	public const SOURCE_ACCOUNT    = 'account';

	/** Fired after each recorded answer: ( client_id, consent_id, answer, source ). */
	public const ACTION_ANSWERED = 'gather_grove_booking_opt_consent_answered';

	/** Answers a checkout may record. */
	private const CHECKOUT_ANSWERS = [ self::AUTHORIZED, self::DECLINED ];

	/** Answers My Account and staff may record: a yes can also be taken back. */
	private const CHANGE_ANSWERS = [ self::AUTHORIZED, self::DECLINED, self::WITHDRAWN ];

	/**
	 * Per-request cache of active() — it is read once per form render.
	 *
	 * @var list<array{id:int, title:string, content:string, version:string}>|null
	 */
	private static ?array $active_cache = null;

	/**
	 * Published, active permissions, oldest first (the order a studio
	 * created them in).
	 *
	 * @return list<array{id:int, title:string, content:string, version:string}>
	 */
	public static function active(): array {
		if ( null !== self::$active_cache ) {
			return self::$active_cache;
		}

		$posts = get_posts(
			[
				'post_type'        => OptionalConsentPostType::POST_TYPE,
				'post_status'      => 'publish',
				'numberposts'      => 50,
				'orderby'          => 'date',
				'order'            => 'ASC',
				'suppress_filters' => false,
			]
		);

		$out = [];
		foreach ( $posts as $post ) {
			if ( ! self::is_active( (int) $post->ID ) ) {
				continue;
			}
			$out[] = self::for_display( $post );
		}

		self::$active_cache = $out;

		return $out;
	}

	/** Clears the per-request cache (tests, and after a permission is saved). */
	public static function flush_cache(): void {
		self::$active_cache = null;
	}

	public static function is_active( int $consent_id ): bool {
		if ( $consent_id <= 0 || OptionalConsentPostType::POST_TYPE !== get_post_type( $consent_id ) || 'publish' !== get_post_status( $consent_id ) ) {
			return false;
		}

		return '0' !== (string) get_post_meta( $consent_id, OptionalConsentPostType::META_ACTIVE, true );
	}

	public static function version( int $consent_id ): string {
		return (string) get_post_meta( $consent_id, OptionalConsentPostType::META_VERSION, true );
	}

	/**
	 * @return array{id:int, title:string, content:string, version:string}
	 */
	private static function for_display( \WP_Post $post ): array {
		return [
			'id'      => (int) $post->ID,
			'title'   => get_the_title( $post ),
			'content' => wp_kses_post( wpautop( (string) $post->post_content ) ),
			'version' => self::version( (int) $post->ID ),
		];
	}

	/**
	 * The newest stored row per consent for one person.
	 *
	 * @return array<int, object> consent_id => row (answer, version, answered_by_user_id, source, created_at)
	 */
	public static function latest_rows( int $client_id ): array {
		global $wpdb;

		if ( $client_id <= 0 ) {
			return [];
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT a.* FROM %i a
				 INNER JOIN (
				 	SELECT consent_id, MAX( id ) AS max_id FROM %i WHERE client_id = %d GROUP BY consent_id
				 ) m ON m.max_id = a.id',
				DbTables::opt_consent_answers(),
				DbTables::opt_consent_answers(),
				$client_id
			)
		);

		$out = [];
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row->consent_id ] = $row;
		}

		return $out;
	}

	/**
	 * The status a stored row means for a permission at its current version.
	 * An answer to an older version is `unanswered`: the wording changed.
	 */
	public static function status_of( ?object $row, string $current_version ): string {
		if ( null === $row || (string) $row->version !== $current_version ) {
			return self::UNANSWERED;
		}

		return in_array( (string) $row->answer, [ self::AUTHORIZED, self::DECLINED, self::WITHDRAWN ], true )
			? (string) $row->answer
			: self::UNANSWERED;
	}

	/**
	 * Every active permission with this person's status, for staff screens.
	 *
	 * @return list<array{id:int, title:string, version:string, status:string, answered_at:string, answered_by:string, source:string}>
	 */
	public static function statuses_for( int $client_id ): array {
		$latest = self::latest_rows( $client_id );
		$out    = [];

		foreach ( self::active() as $consent ) {
			$row    = $latest[ $consent['id'] ] ?? null;
			$status = self::status_of( $row, $consent['version'] );
			$out[]  = [
				'id'          => $consent['id'],
				'title'       => $consent['title'],
				'version'     => $consent['version'],
				'status'      => $status,
				'answered_at' => self::UNANSWERED === $status ? '' : (string) $row->created_at,
				'answered_by' => self::UNANSWERED === $status ? '' : self::actor_name( (int) $row->answered_by_user_id ),
				'source'      => self::UNANSWERED === $status ? '' : (string) $row->source,
			];
		}

		return $out;
	}

	/**
	 * The active permissions this person has not answered (at the current
	 * version) — what a checkout should ask. A guest (no client) is asked
	 * every active one.
	 *
	 * @return list<array{id:int, title:string, content:string, version:string}>
	 */
	public static function to_ask( int $client_id ): array {
		$active = self::active();
		if ( [] === $active || $client_id <= 0 ) {
			return $active;
		}

		$latest = self::latest_rows( $client_id );

		return array_values(
			array_filter(
				$active,
				static fn( array $c ): bool => self::UNANSWERED === self::status_of( $latest[ $c['id'] ] ?? null, $c['version'] )
			)
		);
	}

	/**
	 * Normalises a request's `consent_answers` into clean items. Anything
	 * malformed is dropped — this never refuses a request.
	 *
	 * Accepts a list of `{consent_id, version, answer}` (or a JSON string of
	 * one). `answer` must be `authorized` or `declined` (plus `withdrawn`
	 * when `$allow_withdraw`, for My Account and staff); skipping a
	 * permission simply sends nothing for it.
	 *
	 * @param mixed $raw
	 * @return list<array{consent_id:int, version:string, answer:string}>
	 */
	public static function sanitize_answers( $raw, bool $allow_withdraw = false ): array {
		$allowed = $allow_withdraw ? self::CHANGE_ANSWERS : self::CHECKOUT_ANSWERS;
		if ( is_string( $raw ) && '' !== $raw ) {
			$raw = json_decode( $raw, true );
		}
		if ( ! is_array( $raw ) ) {
			return [];
		}

		$out = [];
		foreach ( array_slice( $raw, 0, 50 ) as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$consent_id = isset( $item['consent_id'] ) ? absint( $item['consent_id'] ) : 0;
			$answer     = isset( $item['answer'] ) ? sanitize_key( (string) $item['answer'] ) : '';
			$version    = isset( $item['version'] ) ? substr( sanitize_text_field( (string) $item['version'] ), 0, 50 ) : '';
			if ( $consent_id <= 0 || ! in_array( $answer, $allowed, true ) ) {
				continue;
			}
			// Last answer for a permission wins within one request.
			$out[ $consent_id ] = [
				'consent_id' => $consent_id,
				'version'    => $version,
				'answer'     => $answer,
			];
		}

		return array_values( $out );
	}

	/**
	 * Records answers for ONE person. Each item is kept only when the
	 * permission is active and the version the person was shown is still the
	 * current one (a revision mid-checkout means they read other words); an
	 * answer identical to the person's current one is not written again.
	 *
	 * The caller has already decided that `$actor_user_id` may answer for
	 * `$client_id` (themselves, or someone they manage).
	 *
	 * `$only_unanswered` is for a request nobody signed in to make (a guest
	 * checkout resolves the person from a typed email): it may give a FIRST
	 * answer but never change one already on file, so typing someone else's
	 * address can never turn their "no" into a "yes".
	 *
	 * @param mixed $raw_answers Request value or sanitised list.
	 * @return int How many answers were written.
	 */
	public static function record( int $client_id, $raw_answers, string $source, int $actor_user_id, bool $only_unanswered = false ): int {
		global $wpdb;

		if ( $client_id <= 0 ) {
			return 0;
		}

		$source  = in_array( $source, [ self::SOURCE_MEMBERSHIP, self::SOURCE_BOOKING, self::SOURCE_STAFF, self::SOURCE_ACCOUNT ], true ) ? $source : self::SOURCE_BOOKING;
		// Only a deliberate change (My Account, staff) can withdraw.
		$answers = self::sanitize_answers( $raw_answers, in_array( $source, [ self::SOURCE_STAFF, self::SOURCE_ACCOUNT ], true ) );
		if ( [] === $answers ) {
			return 0;
		}

		$latest  = self::latest_rows( $client_id );
		$written = 0;

		foreach ( $answers as $item ) {
			$consent_id = $item['consent_id'];
			if ( ! self::is_active( $consent_id ) ) {
				continue;
			}
			$current_version = self::version( $consent_id );
			if ( $item['version'] !== $current_version ) {
				continue;
			}
			$status_now = self::status_of( $latest[ $consent_id ] ?? null, $current_version );
			if ( $status_now === $item['answer'] ) {
				continue;
			}
			if ( $only_unanswered && self::UNANSWERED !== $status_now ) {
				continue;
			}
			// Withdrawing takes back a yes; there is nothing to withdraw otherwise.
			if ( self::WITHDRAWN === $item['answer'] && self::AUTHORIZED !== $status_now ) {
				continue;
			}

			$ok = $wpdb->insert(
				DbTables::opt_consent_answers(),
				[
					'client_id'           => $client_id,
					'consent_id'          => $consent_id,
					'version'             => $current_version,
					'answer'              => $item['answer'],
					'answered_by_user_id' => max( 0, $actor_user_id ),
					'source'              => $source,
					'created_at'          => current_time( 'mysql', true ),
				],
				[ '%d', '%d', '%s', '%s', '%d', '%s', '%s' ]
			);
			if ( false === $ok ) {
				continue;
			}
			++$written;
			do_action( self::ACTION_ANSWERED, $client_id, $consent_id, $item['answer'], $source );
		}

		return $written;
	}

	/**
	 * Records a checkout's answers for its subject without ever letting a
	 * failure reach the checkout. The rails call this after their own work
	 * was accepted.
	 *
	 * @param mixed $raw_answers
	 */
	public static function record_quietly( int $client_id, $raw_answers, string $source, int $actor_user_id, bool $only_unanswered = false ): void {
		if ( $client_id <= 0 || null === $raw_answers || '' === $raw_answers || [] === $raw_answers ) {
			return;
		}
		try {
			self::record( $client_id, $raw_answers, $source, $actor_user_id, $only_unanswered );
		} catch ( \Throwable $e ) {
			Logger::warning(
				'Optional consent answers not recorded',
				[
					'client_id' => $client_id,
					'error'     => $e->getMessage(),
				]
			);
		}
	}

	/**
	 * For a rail that books through `BookingService::create_booking()` with
	 * many return paths (purchase-and-book, subscribe-and-book): records the
	 * answers for whoever the NEXT booking in this request is for, once the
	 * booking exists (`gather_grove_booking_confirmed`, post-commit). If no
	 * booking is made, nothing is recorded.
	 *
	 * @param mixed $raw_answers
	 */
	public static function record_on_next_booking( $raw_answers, string $source = self::SOURCE_BOOKING ): void {
		if ( [] === self::sanitize_answers( $raw_answers ) ) {
			return;
		}

		$actor    = get_current_user_id();
		$listener = null;
		$listener = static function ( $booking_id, $session_id, $client_id ) use ( &$listener, $raw_answers, $source, $actor ): void {
			remove_action( 'gather_grove_booking_confirmed', $listener, 20 );
			self::record_quietly( (int) $client_id, $raw_answers, $source, $actor, $actor <= 0 );
		};
		add_action( 'gather_grove_booking_confirmed', $listener, 20, 3 );
	}

	/**
	 * Statuses for many people at once, for rosters and the Front Desk: one
	 * query, current version only.
	 *
	 * @param int[] $client_ids
	 * @return array<int, array<int, string>> client_id => [ consent_id => status ] (active permissions only)
	 */
	public static function statuses_for_clients( array $client_ids ): array {
		global $wpdb;

		$ids    = array_values( array_unique( array_filter( array_map( 'intval', $client_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		$active = self::active();
		if ( [] === $ids || [] === $active ) {
			return [];
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT a.client_id, a.consent_id, a.version, a.answer FROM %i a
				 INNER JOIN (
				 	SELECT client_id, consent_id, MAX( id ) AS max_id FROM %i
				 	WHERE FIND_IN_SET( client_id, %s ) GROUP BY client_id, consent_id
				 ) m ON m.max_id = a.id',
				DbTables::opt_consent_answers(),
				DbTables::opt_consent_answers(),
				implode( ',', $ids )
			)
		);

		$latest = [];
		foreach ( (array) $rows as $row ) {
			$latest[ (int) $row->client_id ][ (int) $row->consent_id ] = $row;
		}

		$out = [];
		foreach ( $ids as $id ) {
			foreach ( $active as $consent ) {
				$out[ $id ][ $consent['id'] ] = self::status_of( $latest[ $id ][ $consent['id'] ] ?? null, $consent['version'] );
			}
		}

		return $out;
	}

	/**
	 * The short lines a roster / desk card shows for one person: every active
	 * permission that is NOT an explicit yes ("Photos and video: not
	 * authorized"). Empty when every permission is authorized.
	 *
	 * @param array<int, string> $statuses consent_id => status (one entry of statuses_for_clients())
	 * @return list<array{consent_id:int, title:string, status:string, label:string}>
	 */
	public static function not_yes_lines( array $statuses ): array {
		$out = [];
		foreach ( $statuses as $consent_id => $status ) {
			if ( self::AUTHORIZED === $status ) {
				continue;
			}
			$title = get_the_title( (int) $consent_id );
			$out[] = [
				'consent_id' => (int) $consent_id,
				'title'      => $title,
				'status'     => $status,
				/* translators: 1: permission title, e.g. "Photos and video"; 2: status, e.g. "not authorized" */
				'label'      => sprintf( __( '%1$s: %2$s', 'gather-grove-booking' ), $title, self::status_label( $status ) ),
			];
		}

		return $out;
	}

	/**
	 * Every answer ever given for one person, newest first — the history
	 * staff (and later the person) can read.
	 *
	 * @return list<array{consent_id:int, title:string, version:string, answer:string, answered_by:string, source:string, created_at:string}>
	 */
	public static function history( int $client_id, int $limit = 100 ): array {
		global $wpdb;

		if ( $client_id <= 0 ) {
			return [];
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE client_id = %d ORDER BY id DESC LIMIT %d',
				DbTables::opt_consent_answers(),
				$client_id,
				max( 1, min( 500, $limit ) )
			)
		);

		$out = [];
		foreach ( (array) $rows as $row ) {
			$out[] = [
				'consent_id'  => (int) $row->consent_id,
				'title'       => get_the_title( (int) $row->consent_id ),
				'version'     => (string) $row->version,
				'answer'      => (string) $row->answer,
				'answered_by' => self::actor_name( (int) $row->answered_by_user_id ),
				'source'      => (string) $row->source,
				'created_at'  => (string) $row->created_at,
			];
		}

		return $out;
	}

	/** Translated label for a status. */
	public static function status_label( string $status ): string {
		switch ( $status ) {
			case self::AUTHORIZED:
				return __( 'Authorized', 'gather-grove-booking' );
			case self::DECLINED:
				return __( 'Not authorized', 'gather-grove-booking' );
			case self::WITHDRAWN:
				return __( 'Withdrawn', 'gather-grove-booking' );
			default:
				return __( 'Not answered', 'gather-grove-booking' );
		}
	}

	/** Translated label for where an answer came from. */
	public static function source_label( string $source ): string {
		switch ( $source ) {
			case self::SOURCE_MEMBERSHIP:
				return __( 'Membership purchase', 'gather-grove-booking' );
			case self::SOURCE_STAFF:
				return __( 'Staff', 'gather-grove-booking' );
			case self::SOURCE_ACCOUNT:
				return __( 'My Account', 'gather-grove-booking' );
			default:
				return __( 'Class booking', 'gather-grove-booking' );
		}
	}

	private static function actor_name( int $user_id ): string {
		if ( $user_id <= 0 ) {
			return '';
		}
		$user = get_userdata( $user_id );

		return $user ? (string) $user->display_name : '';
	}
}
