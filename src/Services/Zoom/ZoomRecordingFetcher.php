<?php
/**
 * Fills a finished session's recording link from Zoom's cloud recording.
 *
 * @package GatherGrove\Booking\Services\Zoom
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services\Zoom;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\OnlineRoom\OnlineLinkResolver;
use GatherGrove\Booking\Utilities\Logger;

/**
 * A live course lesson shows "Session recording" (and Mark as watched for
 * anyone who missed it) from `gg_sessions.recording_url`, which until now
 * someone had to paste in by hand (Sessions → Link to Course). When Booking
 * created the session's Zoom meeting and the host recorded to the cloud,
 * Zoom already has the link: this asks for it after the session completes
 * and writes it on the session.
 *
 * - **Off by default** (`integrations.zoom_fetch_recordings`): it needs a
 *   recording scope on the studio's Zoom app, and it makes a recording
 *   reachable from the course without anyone choosing to share it.
 * - **Only meetings Booking created** (`virtual_url_source = zoom` and a
 *   `zoom_meeting_id`). A facilitator's regular room is a meeting with many
 *   runs; its "latest recording" may be another class's.
 * - **Never overwrites.** The write is conditional on `recording_url` being
 *   empty in the same UPDATE, so a link staff typed (before or while we
 *   were asking) always wins.
 * - **Zoom is slow to process recordings,** so the first ask is a few
 *   minutes after completion and later asks back off (CHECK_DELAYS); after
 *   the last one it gives up quietly. No recording is a normal outcome.
 * - A Zoom failure never affects anything else: log and continue.
 *
 * The link is Zoom's share page with the recording passcode attached
 * (`?pwd=`, Zoom's documented form), so a member who may see the recording
 * isn't asked for a passcode. Who sees it is decided by Courses' recording
 * policy, as for a typed link.
 */
final class ZoomRecordingFetcher {

	/**
	 * Action Scheduler hook for a recording check.
	 */
	public const CHECK_HOOK = 'gather_grove_zoom_recording_check';

	/**
	 * Seconds to wait before each check (index 0 = first check after the
	 * session completes). Zoom usually finishes processing within an hour or
	 * two; long sessions take longer.
	 */
	public const CHECK_DELAYS = [ 300, 3600, 3 * HOUR_IN_SECONDS, 12 * HOUR_IN_SECONDS, DAY_IN_SECONDS ];

	/**
	 * Action Scheduler group tag.
	 */
	private const AS_GROUP = 'gather-grove-booking';

	private ?ZoomClientInterface $client;

	/**
	 * @var array{enabled: bool, fetch_recordings: bool}|null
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
	 * Registers the hooks.
	 */
	public function init(): void {
		add_action( 'gather_grove_session_completed', [ $this, 'on_session_completed' ], 20, 1 );
		add_action( self::CHECK_HOOK, [ $this, 'check' ], 10, 2 );
	}

	/**
	 * Schedules the first check for a session that just completed.
	 *
	 * @param int $session_id gg_sessions.id.
	 */
	public function on_session_completed( $session_id ): void {
		$session_id = (int) $session_id;
		if ( ! $this->is_on() || null === $this->eligible_session( $session_id ) ) {
			return;
		}

		$this->schedule( $session_id, 1 );
	}

	/**
	 * One check: ask Zoom, write the link when the recording is ready,
	 * otherwise schedule the next check (or give up after the last).
	 *
	 * @param int $session_id gg_sessions.id.
	 * @param int $attempt    1-based check number.
	 */
	public function check( $session_id, $attempt = 1 ): void {
		$session_id = (int) $session_id;
		$attempt    = max( 1, (int) $attempt );

		if ( ! $this->is_on() ) {
			return;
		}

		$session = $this->eligible_session( $session_id );
		if ( null === $session ) {
			return; // A link was added meanwhile, or the session changed.
		}

		$result = $this->client()->get_recordings( (string) $session->zoom_meeting_id );
		$url    = is_array( $result ) ? self::recording_link( $result ) : '';

		if ( '' === $url ) {
			$this->schedule( $session_id, $attempt + 1 );
			return;
		}

		global $wpdb;
		// Conditional on the column still being empty: a typed link wins.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$written = $wpdb->query( $wpdb->prepare(
			"UPDATE %i SET recording_url = %s WHERE id = %d AND ( recording_url IS NULL OR recording_url = '' )",
			DbTables::sessions(),
			$url,
			$session_id
		) );

		if ( $written ) {
			Logger::info( 'ZoomRecordingFetcher — recording link added', [ 'session_id' => $session_id ] );

			/**
			 * Fires after Booking filled a session's recording link from Zoom.
			 *
			 * @param int    $session_id gg_sessions.id.
			 * @param string $url        The recording link written.
			 */
			do_action( 'gather_grove_booking_session_recording_added', $session_id, $url );
		}
	}

	/**
	 * The member-facing link for a Zoom recording object, or '' while it
	 * isn't ready: Zoom's share page, with the play passcode as `pwd` when
	 * there is one. Needs at least one finished video file, so an
	 * audio-only or still-processing recording waits for the next check.
	 *
	 * @param array<string, mixed> $recording Decoded GET /meetings/{id}/recordings body.
	 */
	public static function recording_link( array $recording ): string {
		$share = trim( (string) ( $recording['share_url'] ?? '' ) );
		if ( '' === $share || ! str_starts_with( strtolower( $share ), 'https://' ) || false === filter_var( $share, FILTER_VALIDATE_URL ) ) {
			return '';
		}

		$ready = false;
		foreach ( (array) ( $recording['recording_files'] ?? [] ) as $file ) {
			if ( is_array( $file )
				&& 'MP4' === strtoupper( (string) ( $file['file_type'] ?? '' ) )
				&& 'completed' === strtolower( (string) ( $file['status'] ?? '' ) )
			) {
				$ready = true;
				break;
			}
		}

		if ( ! $ready ) {
			return '';
		}

		$passcode = trim( (string) ( $recording['recording_play_passcode'] ?? '' ) );
		if ( '' !== $passcode && ! str_contains( $share, 'pwd=' ) ) {
			$share .= ( str_contains( $share, '?' ) ? '&' : '?' ) . 'pwd=' . rawurlencode( $passcode );
		}

		return strlen( $share ) <= 500 ? $share : ''; // The column is VARCHAR(500).
	}

	/**
	 * The session row when it is worth asking Zoom about: Booking's own
	 * meeting, no recording link yet, not a demo session.
	 */
	private function eligible_session( int $session_id ): ?object {
		if ( $session_id <= 0 ) {
			return null;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$session = $wpdb->get_row( $wpdb->prepare(
			'SELECT * FROM %i WHERE id = %d',
			DbTables::sessions(),
			$session_id
		) );

		if ( ! $session ) {
			return null;
		}

		$meeting = (string) ( $session->zoom_meeting_id ?? '' );
		$source  = (string) ( $session->virtual_url_source ?? '' );

		if ( '' === $meeting || '0' === $meeting
			|| OnlineLinkResolver::SOURCE_ZOOM !== $source
			|| '' !== trim( (string) ( $session->recording_url ?? '' ) )
			|| ! empty( $session->is_demo )
			|| 'cancelled' === (string) ( $session->status ?? '' )
		) {
			return null;
		}

		return $session;
	}

	/**
	 * Schedules check number `$attempt`, or gives up past the last one.
	 */
	private function schedule( int $session_id, int $attempt ): void {
		$index = $attempt - 1;
		if ( ! isset( self::CHECK_DELAYS[ $index ] ) || ! function_exists( 'as_schedule_single_action' ) ) {
			Logger::info( 'ZoomRecordingFetcher — no recording found; stopped asking', [ 'session_id' => $session_id ] );
			return;
		}

		as_schedule_single_action(
			time() + self::CHECK_DELAYS[ $index ],
			self::CHECK_HOOK,
			[ $session_id, $attempt ],
			self::AS_GROUP
		);
	}

	/**
	 * Zoom switched on, the recording switch on, and credentials present.
	 */
	private function is_on(): bool {
		$settings = $this->settings();

		return $settings['enabled'] && $settings['fetch_recordings'] && $this->client()->is_configured();
	}

	/**
	 * @return array{enabled: bool, fetch_recordings: bool}
	 */
	private function settings(): array {
		if ( null === $this->settings ) {
			$this->settings = [
				'enabled'          => (bool) SettingsManager::get( 'integrations.zoom_enabled', false ),
				'fetch_recordings' => (bool) SettingsManager::get( 'integrations.zoom_fetch_recordings', false ),
			];
		}

		return $this->settings;
	}

	private function client(): ZoomClientInterface {
		if ( null === $this->client ) {
			$this->client = new ZoomClient();
		}

		return $this->client;
	}
}
