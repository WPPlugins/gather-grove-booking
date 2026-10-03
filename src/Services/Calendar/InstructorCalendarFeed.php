<?php
/**
 * Per-instructor ICS subscribe feed.
 *
 * A public, tokenized .ics endpoint an instructor pastes into Google
 * Calendar ("Other calendars → From URL") to see their upcoming Gather
 * Grove schedule — group sessions where they're on the teaching team
 * (lead, active substitute, or co-instructor — the shared "assigned"
 * predicate, inlined in build_feed()) AND appointment sessions
 * carrying their instructor id (appointments snapshot
 * gg_service_instructor_id onto gg_sessions.instructor_id at
 * session-creation time, so the same clause covers both).
 *
 * Auth model: the 128-bit random token IS the credential (same posture as
 * the signed invoice / waitlist-offer links). It lives in instructor post
 * meta, is generated on demand, and can be regenerated to revoke a leaked
 * URL. Only a published ggrove_instructor's token resolves.
 *
 * Feed shape: rolling window (past 7 days → +90 days), demo sessions and
 * cancelled/archived sessions excluded (rule 14 status whitelist),
 * METHOD:PUBLISH with X-WR-CALNAME "{Instructor} — {Studio}". Output is
 * cached in a 15-minute transient since Google (and any other subscriber)
 * polls on its own schedule.
 *
 * @package GatherGrove\Booking\Services\Calendar
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services\Calendar;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\SessionInstructors;
use GatherGrove\Booking\Utilities\LocationAddress;

final class InstructorCalendarFeed {

	/** Instructor post meta key holding the feed token (32 lowercase hex chars). */
	public const TOKEN_META = 'gg_instructor_calendar_token';

	/** Transient prefix for the rendered feed (per instructor). */
	private const CACHE_PREFIX = 'gather_grove_calendar_feed_';

	/** Feed cache lifetime — short, because subscribers poll. */
	private const CACHE_TTL = 15 * MINUTE_IN_SECONDS;

	/** Rolling window bounds around "now". */
	private const WINDOW_PAST_DAYS   = 7;
	private const WINDOW_FUTURE_DAYS = 90;

	/**
	 * Returns the instructor's feed token, generating (and persisting) one
	 * on first use. Empty string for an invalid instructor id.
	 */
	public static function token_for( int $instructor_id ): string {
		if ( $instructor_id <= 0 ) {
			return '';
		}

		$token = (string) get_post_meta( $instructor_id, self::TOKEN_META, true );
		if ( 1 !== preg_match( '/^[a-f0-9]{32}$/', $token ) ) {
			$token = self::generate_token();
			update_post_meta( $instructor_id, self::TOKEN_META, $token );
		}

		return $token;
	}

	/**
	 * Rebuilds a provider's feed as soon as an appointment is booked or
	 * cancelled, rather than up to 15 minutes later.
	 */
	public static function register_hooks(): void {
		add_action( 'gather_grove_booking_payment_confirmed', [ self::class, 'flush_for_booking' ], 20, 1 );
		add_action( 'gather_grove_booking_cancelled', [ self::class, 'flush_for_booking' ], 20, 1 );
	}

	/**
	 * Flushes the feed of everyone teaching the booking's session.
	 *
	 * @param int|string $booking_id
	 */
	public static function flush_for_booking( $booking_id ): void {
		global $wpdb;

		$session_id = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT session_id FROM %i WHERE id = %d', DbTables::bookings(), (int) $booking_id )
		);
		self::flush_for_session( $session_id );
	}

	/**
	 * Flushes the feed of everyone teaching a session.
	 */
	public static function flush_for_session( int $session_id ): void {
		global $wpdb;

		$session = $session_id > 0
			? $wpdb->get_row( $wpdb->prepare( 'SELECT id, instructor_id, sub_instructor_id FROM %i WHERE id = %d', DbTables::sessions(), $session_id ) )
			: null;
		if ( ! $session ) {
			return;
		}

		$teachers   = SessionInstructors::for_session( (int) $session->id );
		$teachers[] = (int) $session->instructor_id;
		$teachers[] = (int) ( $session->sub_instructor_id ?? 0 );
		foreach ( array_unique( $teachers ) as $instructor_id ) {
			self::flush( (int) $instructor_id );
		}
	}

	/**
	 * Drops the cached feed so the next fetch rebuilds it — for changes a
	 * subscriber should see before the 15-minute cache runs out (e.g. an
	 * online link moved onto a facilitator's regular room).
	 */
	public static function flush( int $instructor_id ): void {
		if ( $instructor_id > 0 ) {
			delete_transient( self::CACHE_PREFIX . $instructor_id );
		}
	}

	/**
	 * Replaces the instructor's token with a fresh one — the old subscribe
	 * URL stops resolving immediately (revocation) — and drops the cached
	 * feed.
	 *
	 * @return string The new token ('' for an invalid id).
	 */
	public static function regenerate( int $instructor_id ): string {
		if ( $instructor_id <= 0 ) {
			return '';
		}

		$token = self::generate_token();
		update_post_meta( $instructor_id, self::TOKEN_META, $token );
		delete_transient( self::CACHE_PREFIX . $instructor_id );

		return $token;
	}

	/**
	 * The public subscribe URL for an instructor
	 * (…/gather-grove-booking/calendar/{token}.ics).
	 */
	public static function feed_url( int $instructor_id ): string {
		$token = self::token_for( $instructor_id );
		if ( '' === $token ) {
			return '';
		}

		return home_url( '/gather-grove-booking/calendar/' . $token . '.ics' );
	}

	/**
	 * Resolves a feed token to a PUBLISHED ggrove_instructor post id, or 0.
	 *
	 * Malformed tokens short-circuit without touching the database; an
	 * unpublished (drafted/trashed) instructor's token stops resolving.
	 */
	public static function find_instructor_by_token( string $token ): int {
		if ( 1 !== preg_match( '/^[a-f0-9]{32}$/', $token ) ) {
			return 0;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$post_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT pm.post_id
				 FROM {$wpdb->postmeta} pm
				 JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				 WHERE pm.meta_key = %s
				   AND pm.meta_value = %s
				   AND p.post_type = 'ggrove_instructor'
				   AND p.post_status = 'publish'
				 LIMIT 1",
				self::TOKEN_META,
				$token
			)
		);

		return $post_id > 0 ? $post_id : 0;
	}

	/**
	 * Returns the rendered .ics feed for an instructor, from a 15-minute
	 * transient when warm.
	 */
	public static function feed_for( int $instructor_id ): string {
		$cache_key = self::CACHE_PREFIX . $instructor_id;

		$cached = get_transient( $cache_key );
		if ( is_string( $cached ) && '' !== $cached ) {
			return $cached;
		}

		$ics = self::build_feed( $instructor_id );
		set_transient( $cache_key, $ics, self::CACHE_TTL );

		return $ics;
	}

	// -------------------------------------------------------------------------
	// Private
	// -------------------------------------------------------------------------

	/**
	 * Builds the feed fresh: one VEVENT per session the instructor is
	 * actively assigned to inside the rolling window.
	 */
	private static function build_feed( int $instructor_id ): string {
		global $wpdb;

		// The WHERE below is the literal form of the shared "assigned"
		// predicate — lead-of-record (when not subbed out) OR active
		// substitute OR junction co-instructor — which appointments satisfy
		// via the snapshotted instructor_id. Written identically in
		// InstructorDashboardWidget, InstructorDigestDispatcher and
		// InstructorClassesTab; the id is bound once per branch.
		//
		// Demo sessions are excluded per-row (is_demo = 0); the status
		// whitelist mirrors rule 14 (archived + cancelled never surface).
		// An appointment row stays `scheduled` after its only booking is
		// cancelled (AppointmentConflicts), so an appointment shows only while
		// somebody holds a seat in it — otherwise it was a ghost event.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT s.id, s.start_datetime, s.end_datetime, s.virtual_url,
				        s.seats_taken, s.capacity, s.service_id, s.location_id,
				        cp.post_title AS class_name,
				        sp.post_title AS service_name,
				        lp.post_title AS location_name
				 FROM %i s
				 LEFT JOIN {$wpdb->posts} cp ON cp.ID = s.class_id
				 LEFT JOIN {$wpdb->posts} sp ON sp.ID = s.service_id
				 LEFT JOIN {$wpdb->posts} lp ON lp.ID = s.location_id
				 WHERE ( ( s.is_substitute = 0 AND s.instructor_id = %d )
				   OR ( s.is_substitute = 1 AND s.sub_instructor_id = %d )
				   OR EXISTS ( SELECT 1 FROM %i si WHERE si.session_id = s.id AND si.instructor_id = %d ) )
				   AND s.is_demo = 0
				   AND s.status IN ('scheduled','completed','postponed')
				   AND ( COALESCE( s.service_id, 0 ) = 0 OR s.seats_taken > 0 )
				   AND s.start_datetime >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d DAY)
				   AND s.start_datetime <= DATE_ADD(UTC_TIMESTAMP(), INTERVAL %d DAY)
				 ORDER BY s.start_datetime ASC",
				DbTables::sessions(),
				$instructor_id,
				$instructor_id,
				DbTables::session_instructors(),
				$instructor_id,
				self::WINDOW_PAST_DAYS,
				self::WINDOW_FUTURE_DAYS
			)
		);

		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		if ( '' === $host ) {
			$host = 'gather-grove-booking';
		}

		$events = [];
		foreach ( (array) $rows as $row ) {
			$is_appointment = (int) ( $row->service_id ?? 0 ) > 0;
			$summary        = $is_appointment
				? (string) ( $row->service_name ?? '' )
				: (string) ( $row->class_name ?? '' );

			$virtual_url = (string) ( $row->virtual_url ?? '' );

			if ( $is_appointment ) {
				$description = __( 'Appointment', 'gather-grove-booking' );
			} else {
				$description = sprintf(
					/* translators: 1: seats booked  2: session capacity */
					__( 'Booked: %1$d of %2$d', 'gather-grove-booking' ),
					(int) ( $row->seats_taken ?? 0 ),
					(int) ( $row->capacity ?? 0 )
				);
			}
			if ( '' !== $virtual_url ) {
				$description .= "\n" . sprintf(
					/* translators: %s: online meeting URL */
					__( 'Join online: %s', 'gather-grove-booking' ),
					$virtual_url
				);
			}

			// A calendar entry's LOCATION is what the instructor's phone hands
			// to a maps lookup on the way to class — a brand name geocodes to
			// nothing, which bites hardest on the substitute covering a room
			// they have never taught in.
			$location = LocationAddress::for_calendar(
				(int) ( $row->location_id ?? 0 ),
				(string) ( $row->location_name ?? '' ),
				$virtual_url
			);

			$events[] = [
				'uid'         => 'session-' . (int) $row->id . '@' . $host,
				'start'       => (string) $row->start_datetime,
				'end'         => (string) $row->end_datetime,
				'summary'     => $summary,
				'location'    => $location,
				'description' => $description,
				'url'         => $virtual_url,
			];
		}

		$instructor_name = trim( (string) get_the_title( $instructor_id ) );
		$studio_name     = (string) SettingsManager::get( 'branding.studio_name', (string) get_bloginfo( 'name' ) );
		$calname         = '' !== $instructor_name
			? $instructor_name . ' — ' . $studio_name
			: $studio_name;

		return IcsBuilder::build(
			$events,
			[
				'method'  => 'PUBLISH',
				'calname' => $calname,
			]
		);
	}

	/** 128 bits of CSPRNG entropy as 32 lowercase hex chars. */
	private static function generate_token(): string {
		return bin2hex( random_bytes( 16 ) );
	}
}
