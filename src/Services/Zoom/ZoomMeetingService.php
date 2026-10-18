<?php
/**
 * Orchestrates automatic Zoom meetings for virtual bookings (Zoom v1).
 *
 * @package GatherGrove\Booking\Services\Zoom
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services\Zoom;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\DemoMode;
use GatherGrove\Booking\Services\OnlineRoom\OnlineLinkResolver;
use GatherGrove\Booking\Utilities\Logger;

/**
 * Orchestrates automatic Zoom meetings for virtual bookings (Zoom v1).
 *
 * Listens on the booking/session lifecycle hooks and keeps
 * `gg_sessions.virtual_url` + `gg_sessions.zoom_meeting_id` in sync with a
 * real Zoom meeting created in the studio's own account:
 *
 * - `gather_grove_booking_payment_confirmed` @ priority 5 — EARLIER than
 *   NotificationService's email listeners at priority 10, so the join link
 *   is already on the session row when the confirmation email renders its
 *   {virtual_url} token. Creates the meeting when the session's location is
 *   virtual, Zoom is enabled + configured, and the booking is real (never
 *   for demo bookings).
 * - `gather_grove_session_cancelled` — deletes the meeting (when we created
 *   it) and clears both columns.
 * - `gather_grove_booking_cancelled` — deletes only when the session has NO
 *   remaining live bookings — confirmed or pending approval, matching the
 *   capacity gate's own status list (multi-capacity guard).
 * - `gather_grove_session_edited` — PATCHes start_time/duration when the
 *   session's times changed (group sessions).
 * - `gather_grove_booking_rescheduled` — an appointment moved to another
 *   session (AppointmentReschedule): the old session's meeting is deleted
 *   once nobody is left on it, and the new session gets its own meeting
 *   before the "rescheduled" email renders (rule 208).
 *
 * FIXED LINKS WIN: a facilitator's regular meeting room, a class's own link
 * or an admin's per-session link is never replaced by an automatic meeting
 * — see {@see OnlineLinkResolver} for the full order.
 *
 * ONE MEETING PER SESSION, not per booking: `virtual_url` is a session
 * column, and appointment slots can have capacity > 1 — so every attendee
 * on a slot shares the meeting. For capacity-1 Discovery Calls that is
 * exactly a private per-client link; distinct per-attendee links would need
 * a booking-level column and are deferred until something needs them.
 *
 * Failure posture: meeting creation runs synchronously (short timeout) so
 * the confirmation email usually carries the link; on transport/API failure
 * an Action Scheduler single retry is scheduled (+2 min, up to 2 retries)
 * so reminder emails and the dashboard still pick the link up later. A Zoom
 * failure NEVER fails the booking — everything here is log-and-continue.
 *
 * Host resolution: per-instructor `gg_instructor_zoom_email` post meta →
 * `integrations.zoom_default_host_email` setting. S2S account-level tokens
 * cannot use `me`, so with neither present creation is skipped (logged).
 */
final class ZoomMeetingService {

	/**
	 * Action Scheduler hook for deferred create retries.
	 */
	public const RETRY_HOOK = 'gather_grove_zoom_create_retry';

	/**
	 * Action Scheduler group tag.
	 */
	private const AS_GROUP = 'gather-grove-booking';

	/**
	 * Total create attempts (1 synchronous + retries).
	 */
	private const MAX_CREATE_ATTEMPTS = 3;

	/**
	 * Delay between create retries, in seconds.
	 */
	private const RETRY_DELAY = 120;

	/**
	 * API client. Lazy — only constructed when a hook actually needs Zoom.
	 */
	private ?ZoomClientInterface $client;

	/**
	 * Resolved integration settings, or null until first read / injected
	 * for tests (keys: enabled, default_host_email — credential presence is
	 * asked of the client itself).
	 *
	 * @var array{enabled: bool, default_host_email: string}|null
	 */
	private ?array $settings;

	/**
	 * @param ZoomClientInterface|null $client   Injectable for tests; null = real ZoomClient.
	 * @param array|null               $settings Injectable settings override for tests.
	 */
	public function __construct( ?ZoomClientInterface $client = null, ?array $settings = null ) {
		$this->client   = $client;
		$this->settings = $settings;
	}

	/**
	 * Registers all lifecycle hooks.
	 *
	 * Called by Plugin::register_hooks() during plugins_loaded.
	 */
	public function init(): void {
		// Priority 5 — NotificationService renders the confirmation email at
		// priority 10 on this same hook (rule 83); the join link must be on
		// the session row before {virtual_url} resolves.
		add_action( 'gather_grove_booking_payment_confirmed', [ $this, 'on_booking_payment_confirmed' ], 5, 2 );
		add_action( 'gather_grove_booking_cancelled', [ $this, 'on_booking_cancelled' ], 10, 1 );
		// A seat coming back — a late cancel undone on the roster (rule 156),
		// or a course date restored when a closure reopens its session
		// (1.211.0) — never passes through payment, but the cancel that
		// retired it may have deleted the meeting.
		add_action( 'gather_grove_booking_reinstated', [ $this, 'on_booking_reinstated' ], 10, 1 );
		add_action( 'gather_grove_session_cancelled', [ $this, 'on_session_cancelled' ], 10, 1 );
		add_action( 'gather_grove_session_edited', [ $this, 'on_session_edited' ], 10, 3 );
		// Priority 5 — NotificationService sends the "rescheduled" email at 10
		// and reads the new session's virtual_url.
		add_action( 'gather_grove_booking_rescheduled', [ $this, 'on_booking_rescheduled' ], 5, 3 );
		add_action( self::RETRY_HOOK, [ $this, 'retry_create' ], 10, 3 );
	}

	// ---------------------------------------------------------------------------
	// Hook handlers
	// ---------------------------------------------------------------------------

	/**
	 * Creates the session's Zoom meeting when a booking's payment settles.
	 *
	 * @param int $booking_id gg_bookings.id.
	 * @param int $session_id gg_sessions.id.
	 */
	public function on_booking_payment_confirmed( int $booking_id, int $session_id ): void {
		$this->maybe_create_meeting( $session_id, $booking_id, 1 );
	}

	/**
	 * Recreates the session's Zoom meeting when a retired seat comes back and
	 * the session has none (the cancel that retired it deleted it). A no-op
	 * whenever maybe_create_meeting() would be — not virtual, a pinned link,
	 * a meeting already there, a demo booking.
	 *
	 * @param int $booking_id gg_bookings.id.
	 */
	public function on_booking_reinstated( $booking_id ): void {
		global $wpdb;

		$booking_id = (int) $booking_id;
		if ( $booking_id <= 0 ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$session_id = (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT session_id FROM %i WHERE id = %d',
			DbTables::bookings(),
			$booking_id
		) );

		if ( $session_id > 0 ) {
			$this->maybe_create_meeting( $session_id, $booking_id, 1 );
		}
	}

	/**
	 * Action Scheduler retry entry point.
	 *
	 * @param int $session_id gg_sessions.id.
	 * @param int $booking_id gg_bookings.id (for the payload filter + demo guard).
	 * @param int $attempt    1-based attempt number for THIS run.
	 */
	public function retry_create( int $session_id, int $booking_id, int $attempt ): void {
		$this->maybe_create_meeting( $session_id, $booking_id, $attempt );
	}

	/**
	 * Deletes the plugin-created meeting when its session is cancelled.
	 *
	 * @param int $session_id gg_sessions.id.
	 */
	public function on_session_cancelled( int $session_id ): void {
		$session = $this->get_session( $session_id );

		if ( null === $session || '' === $this->meeting_id_of( $session ) ) {
			return;
		}

		$this->delete_meeting_and_clear( $session );
	}

	/**
	 * Deletes the plugin-created meeting when the LAST active booking on the
	 * session is cancelled.
	 *
	 * Multi-capacity guard: the meeting is shared by every booking on the
	 * slot, so one attendee bailing must not kill everyone else's link. The
	 * cancelled booking's row is already status='cancelled' when this hook
	 * fires, but it is excluded explicitly anyway in case a caller fires the
	 * action before its own status write.
	 *
	 * "Remaining" uses BookingService's live-seat definition — 'confirmed'
	 * OR 'pending_approval' (the capacity gate's own status list): a
	 * pending request still becomes an attendee on approval, so its
	 * presence must keep the meeting alive rather than force a
	 * delete-then-recreate (new join URL, dead link in the instructor's
	 * earlier notification).
	 *
	 * @param int $booking_id gg_bookings.id.
	 */
	public function on_booking_cancelled( int $booking_id ): void {
		global $wpdb;

		if ( $booking_id <= 0 ) {
			return;
		}

		$bookings_t = DbTables::bookings();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$session_id = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT session_id FROM %i WHERE id = %d",
			$bookings_t,
			$booking_id
		) );

		if ( $session_id <= 0 ) {
			return;
		}

		$session = $this->get_session( $session_id );

		if ( null === $session || '' === $this->meeting_id_of( $session ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$remaining = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM %i
			 WHERE session_id = %d
			   AND status IN ( 'confirmed', 'pending_approval' )
			   AND id != %d",
			$bookings_t,
			$session_id,
			$booking_id
		) );

		if ( $remaining > 0 ) {
			return;
		}

		$this->delete_meeting_and_clear( $session );
	}

	/**
	 * An appointment moved to another session (rule 208). Before 1.247.1
	 * nothing listened: the old meeting stayed in the host's Zoom account at
	 * the old time, and the moved appointment kept only the location's
	 * default link (or none).
	 *
	 * The old session's meeting is deleted when no live booking is left on
	 * it (the moved booking already points at the new session); the new
	 * session gets a meeting through the normal create path — every guard
	 * applies, and a reused session that already has one keeps it. A booking
	 * still pending approval gets its meeting when it is approved and paid,
	 * as on the first booking.
	 *
	 * @param int $booking_id     gg_bookings.id.
	 * @param int $old_session_id gg_sessions.id it moved from.
	 * @param int $new_session_id gg_sessions.id it moved to.
	 */
	public function on_booking_rescheduled( $booking_id, $old_session_id, $new_session_id ): void {
		global $wpdb;

		$booking_id = (int) $booking_id;
		$old        = $this->get_session( (int) $old_session_id );

		if ( null !== $old && '' !== $this->meeting_id_of( $old ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$remaining = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				 WHERE session_id = %d
				   AND status IN ( 'confirmed', 'pending_approval' )",
				DbTables::bookings(),
				(int) $old_session_id
			) );

			if ( 0 === $remaining ) {
				$this->delete_meeting_and_clear( $old );
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$status = (string) $wpdb->get_var( $wpdb->prepare(
			'SELECT status FROM %i WHERE id = %d',
			DbTables::bookings(),
			$booking_id
		) );

		if ( 'confirmed' === $status ) {
			$this->maybe_create_meeting( (int) $new_session_id, $booking_id, 1 );
		}
	}

	/**
	 * PATCHes the meeting time when a session with a plugin-created meeting
	 * is rescheduled (group sessions only — see class docblock).
	 *
	 * @param int   $session_id gg_sessions.id.
	 * @param array $old        Normalised pre-edit values (start_datetime, end_datetime, …).
	 * @param array $new        Normalised post-edit values (same keys).
	 */
	public function on_session_edited( int $session_id, array $old, array $new ): void {
		$old_start = (string) ( $old['start_datetime'] ?? '' );
		$old_end   = (string) ( $old['end_datetime'] ?? '' );
		$new_start = (string) ( $new['start_datetime'] ?? '' );
		$new_end   = (string) ( $new['end_datetime'] ?? '' );

		if ( ( $old_start === $new_start && $old_end === $new_end ) || '' === $new_start ) {
			return;
		}

		$session = $this->get_session( $session_id );

		if ( null === $session ) {
			return;
		}

		$meeting_id = $this->meeting_id_of( $session );
		if ( '' === $meeting_id || ! $this->client()->is_configured() ) {
			return;
		}

		$result = $this->client()->update_meeting( $meeting_id, [
			'start_time' => $this->format_start_time( $new_start ),
			'duration'   => $this->duration_minutes( $new_start, $new_end ),
			'timezone'   => 'UTC',
		] );

		if ( is_wp_error( $result ) ) {
			Logger::warning( 'ZoomMeetingService — reschedule PATCH failed', [
				'session_id' => $session_id,
				'meeting_id' => $meeting_id,
				'error'      => $result->get_error_code(),
			] );
		}
	}

	/**
	 * Gives a session that already has people booked its automatic meeting
	 * — used when an admin moves upcoming sessions OFF a regular room and
	 * back onto the location default (see OnlineRoomService). Normally a
	 * meeting is created by the first paid booking; those bookings have
	 * already happened here, so nothing else would create it.
	 *
	 * Every guard of the normal create path still applies (Zoom on, not a
	 * demo booking, virtual location, no pinned link).
	 *
	 * @param int $session_id gg_sessions.id.
	 */
	public function ensure_meeting_for_session( int $session_id ): void {
		global $wpdb;

		if ( $session_id <= 0 || ! $this->is_enabled() ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$booking_id = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM %i WHERE session_id = %d AND status = 'confirmed' ORDER BY id ASC LIMIT 1",
			DbTables::bookings(),
			$session_id
		) );

		if ( $booking_id > 0 ) {
			$this->maybe_create_meeting( $session_id, $booking_id, 1 );
		}
	}

	// ---------------------------------------------------------------------------
	// Create path
	// ---------------------------------------------------------------------------

	/**
	 * Creates the session's meeting when every guard passes. All guards run
	 * BEFORE any HTTP so the settled-booking hot path stays cheap when Zoom
	 * is off (the overwhelmingly common case).
	 *
	 * Idempotency (also what makes the AS retry safe to replay):
	 * - zoom_meeting_id already set        → done, nothing to do.
	 * - the session's link is pinned (virtual_url_source manual / class /
	 *   facilitator, or a pre-column row whose link differs from the
	 *   location default) → respect it, do nothing.
	 * - virtual_url empty or still the snapshotted location default, but a
	 *   class link or the facilitator's regular room applies now → write
	 *   that link instead; NEVER create a meeting over a fixed link.
	 * - otherwise → create the meeting and overwrite.
	 *
	 * Full resolution order: {@see OnlineLinkResolver}.
	 *
	 * @param int $session_id gg_sessions.id.
	 * @param int $booking_id gg_bookings.id.
	 * @param int $attempt    1-based attempt count (1 = synchronous).
	 */
	private function maybe_create_meeting( int $session_id, int $booking_id, int $attempt ): void {
		if ( ! $this->is_enabled() || ! $this->client()->is_configured() ) {
			return;
		}

		// NEVER create meetings for demo bookings. Phase 2.5 drops the global
		// half of this guard: a live-flagged offering produces real bookings on
		// a demo site, and those DO need a real Zoom meeting — that is the whole
		// point of the Discovery Call. The per-record check is authoritative and
		// treats an unverifiable booking as demo, so nothing is created for a row
		// we cannot confirm.
		if ( DemoMode::is_demo_booking( $booking_id ) ) {
			return;
		}

		$session = $this->get_session( $session_id );

		if ( null === $session || 'cancelled' === (string) ( $session->status ?? '' ) ) {
			return;
		}

		if ( '' !== $this->meeting_id_of( $session ) ) {
			return;
		}

		$location_id = (int) ( $session->location_id ?? 0 );

		if ( ! get_post_meta( $location_id, 'gg_location_is_virtual', true ) ) {
			return;
		}

		$source = OnlineLinkResolver::effective_source( $session );

		if ( '' !== $source && OnlineLinkResolver::SOURCE_LOCATION !== $source ) {
			// A pinned link — the admin's own session link, the class's fixed
			// link or the facilitator's regular room (or, on rows from before
			// virtual_url_source, any link that isn't the location default).
			// Respect it.
			return;
		}

		// The session still carries only the location placeholder. If a
		// fixed link applies now (the facilitator set a regular room, or the
		// class got its own link, after this session was generated), put
		// THAT on the session instead of creating a meeting.
		$fixed = (int) ( $session->class_id ?? 0 ) > 0
			? OnlineLinkResolver::fixed_link( (int) $session->class_id, OnlineLinkResolver::active_instructor_id( $session ) )
			: null;

		if ( null !== $fixed ) {
			global $wpdb;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->update(
				DbTables::sessions(),
				[
					'virtual_url'        => $fixed['url'],
					'virtual_url_source' => $fixed['source'],
				],
				[ 'id' => $session_id ],
				[ '%s', '%s' ],
				[ '%d' ]
			);

			Logger::info( 'ZoomMeetingService — fixed link applies; no meeting created', [
				'session_id' => $session_id,
				'source'     => $fixed['source'],
			] );
			return;
		}

		$host_email = $this->resolve_host_email( $session );

		if ( '' === $host_email ) {
			Logger::warning( 'ZoomMeetingService — no host email resolvable; set a Default Host Email in Settings → Integrations', [
				'session_id' => $session_id,
			] );
			return;
		}

		$payload = $this->build_payload( $session );

		/**
		 * Filters the Zoom meeting-create payload before it is sent.
		 *
		 * @param array $payload    Zoom /users/{email}/meetings request body.
		 * @param int   $session_id gg_sessions.id the meeting is for.
		 * @param int   $booking_id gg_bookings.id that triggered creation.
		 */
		$payload = apply_filters( 'gather_grove_zoom_meeting_payload', $payload, $session_id, $booking_id );

		$result = $this->client()->create_meeting( $host_email, $payload );

		$join_url   = is_array( $result ) ? (string) ( $result['join_url'] ?? '' ) : '';
		$meeting_id = is_array( $result ) ? (string) ( $result['id'] ?? '' ) : '';

		if ( is_wp_error( $result ) || '' === $join_url || '' === $meeting_id
			|| false === filter_var( $join_url, FILTER_VALIDATE_URL )
		) {
			$this->schedule_retry( $session_id, $booking_id, $attempt );
			return;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update(
			DbTables::sessions(),
			[
				'virtual_url'        => $join_url,
				'zoom_meeting_id'    => (int) $meeting_id,
				'virtual_url_source' => OnlineLinkResolver::SOURCE_ZOOM,
			],
			[ 'id' => $session_id ],
			[ '%s', '%d', '%s' ],
			[ '%d' ]
		);

		ZoomJoinDetails::remember( $meeting_id, (string) ( $result['password'] ?? '' ) );

		Logger::info( 'ZoomMeetingService — meeting created', [
			'session_id' => $session_id,
			'meeting_id' => $meeting_id,
		] );
	}

	/**
	 * Schedules an Action Scheduler single-run retry, up to
	 * MAX_CREATE_ATTEMPTS total attempts.
	 *
	 * @param int $session_id gg_sessions.id.
	 * @param int $booking_id gg_bookings.id.
	 * @param int $attempt    The attempt that just failed.
	 */
	private function schedule_retry( int $session_id, int $booking_id, int $attempt ): void {
		if ( $attempt >= self::MAX_CREATE_ATTEMPTS || ! function_exists( 'as_schedule_single_action' ) ) {
			Logger::error( 'ZoomMeetingService — meeting creation failed; giving up', [
				'session_id' => $session_id,
				'attempt'    => $attempt,
			] );
			return;
		}

		as_schedule_single_action(
			time() + self::RETRY_DELAY,
			self::RETRY_HOOK,
			[ $session_id, $booking_id, $attempt + 1 ],
			self::AS_GROUP
		);

		Logger::warning( 'ZoomMeetingService — meeting creation failed; retry scheduled', [
			'session_id' => $session_id,
			'attempt'    => $attempt,
		] );
	}

	// ---------------------------------------------------------------------------
	// Teardown
	// ---------------------------------------------------------------------------

	/**
	 * Deletes the session's meeting and clears virtual_url + zoom_meeting_id.
	 *
	 * Columns are cleared only when the API delete succeeds (404 counts as
	 * success), so a transient failure leaves the pointer intact for manual
	 * cleanup instead of silently orphaning a live meeting in Zoom.
	 *
	 * @param object $session gg_sessions row.
	 */
	private function delete_meeting_and_clear( object $session ): void {
		if ( ! $this->client()->is_configured() ) {
			return;
		}

		$meeting_id = $this->meeting_id_of( $session );
		$result     = $this->client()->delete_meeting( $meeting_id );

		if ( is_wp_error( $result ) ) {
			Logger::error( 'ZoomMeetingService — meeting delete failed', [
				'session_id' => (int) $session->id,
				'meeting_id' => $meeting_id,
				'error'      => $result->get_error_code(),
			] );
			return;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update(
			DbTables::sessions(),
			[
				'virtual_url'        => null,
				'zoom_meeting_id'    => null,
				'virtual_url_source' => null,
			],
			[ 'id' => (int) $session->id ],
			[ '%s', '%d', '%s' ],
			[ '%d' ]
		);
	}

	// ---------------------------------------------------------------------------
	// Payload + host resolution
	// ---------------------------------------------------------------------------

	/**
	 * Builds the meeting-create payload. Topic is the class/service title +
	 * date — deliberately NO client PII (Zoom topics surface in the host's
	 * calendar, invite emails, and account-level reports).
	 *
	 * @param object $session gg_sessions row.
	 *
	 * @return array<string, mixed>
	 */
	private function build_payload( object $session ): array {
		$start = (string) ( $session->start_datetime ?? '' );
		$end   = (string) ( $session->end_datetime ?? '' );

		$class_id   = (int) ( $session->class_id ?? 0 );
		$service_id = (int) ( $session->service_id ?? 0 );
		$title      = get_the_title( $class_id > 0 ? $class_id : $service_id );

		if ( '' === $title ) {
			$title = __( 'Session', 'gather-grove-booking' );
		}

		$start_ts = (int) strtotime( $start . ' UTC' );
		$topic    = $title . ' — ' . gmdate( 'M j, Y', $start_ts );

		// Zoom caps topics at 200 chars.
		if ( strlen( $topic ) > 200 ) {
			$topic = substr( $topic, 0, 200 );
		}

		return [
			'topic'      => $topic,
			'type'       => 2, // Scheduled meeting.
			'start_time' => $this->format_start_time( $start ),
			'duration'   => $this->duration_minutes( $start, $end ),
			'timezone'   => 'UTC',
			'settings'   => [
				'waiting_room'     => true,
				'join_before_host' => false,
			],
		];
	}

	/**
	 * Resolves the meeting host: the active instructor's Zoom email meta,
	 * falling back to the site-wide default host setting. Both validated as
	 * email-shaped; empty string when neither resolves.
	 *
	 * @param object $session gg_sessions row.
	 */
	private function resolve_host_email( object $session ): string {
		// Substitutes host their own sessions (rule 51 — sub_instructor_id is
		// the active instructor while is_substitute = 1).
		$instructor_id = ! empty( $session->is_substitute ) && ! empty( $session->sub_instructor_id )
			? (int) $session->sub_instructor_id
			: (int) ( $session->instructor_id ?? 0 );

		$candidates = [
			(string) get_post_meta( $instructor_id, 'gg_instructor_zoom_email', true ),
			(string) ( $this->settings()['default_host_email'] ?? '' ),
		];

		foreach ( $candidates as $email ) {
			if ( '' !== $email && false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
				return $email;
			}
		}

		return '';
	}

	// ---------------------------------------------------------------------------
	// Small helpers
	// ---------------------------------------------------------------------------

	/**
	 * Mysql-UTC datetime → Zoom's UTC start_time shape (Y-m-d\TH:i:s\Z).
	 * Sessions store UTC everywhere (rule 5), so this is a pure reformat.
	 */
	private function format_start_time( string $mysql_utc ): string {
		return gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $mysql_utc . ' UTC' ) );
	}

	/**
	 * Whole-minute duration from the session's start/end; 60 when the pair
	 * doesn't produce a positive length.
	 */
	private function duration_minutes( string $start, string $end ): int {
		$mins = (int) round( ( strtotime( $end . ' UTC' ) - strtotime( $start . ' UTC' ) ) / 60 );

		return $mins > 0 ? $mins : 60;
	}

	/**
	 * Fetches a gg_sessions row.
	 */
	private function get_session( int $session_id ): ?object {
		global $wpdb;

		if ( $session_id <= 0 ) {
			return null;
		}

		$table = DbTables::sessions();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM %i WHERE id = %d",
			$table,
			$session_id
		) );

		return $row ?: null;
	}

	/**
	 * The session's zoom_meeting_id as a string ('' = none / pre-migration
	 * row without the column).
	 */
	private function meeting_id_of( object $session ): string {
		$id = $session->zoom_meeting_id ?? null;

		return ( null === $id || '' === (string) $id || '0' === (string) $id ) ? '' : (string) $id;
	}

	/**
	 * True when the studio switched the integration on AND the client has
	 * credentials to act with.
	 */
	private function is_enabled(): bool {
		return ! empty( $this->settings()['enabled'] );
	}

	/**
	 * Lazily resolves integration settings via SettingsManager (rule 3).
	 *
	 * @return array{enabled: bool, default_host_email: string}
	 */
	private function settings(): array {
		if ( null === $this->settings ) {
			$this->settings = [
				'enabled'            => (bool) SettingsManager::get( 'integrations.zoom_enabled', false ),
				'default_host_email' => (string) SettingsManager::get( 'integrations.zoom_default_host_email', '' ),
			];
		}

		return $this->settings;
	}

	/**
	 * Lazily constructs the real client when none was injected.
	 */
	private function client(): ZoomClientInterface {
		if ( null === $this->client ) {
			$this->client = new ZoomClient();
		}

		return $this->client;
	}
}
