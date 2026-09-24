<?php
/**
 * The host's "Start meeting" link for a session with a plugin-created Zoom
 * meeting.
 *
 * Zoom's `start_url` carries a short-lived host token (ZAK) — it must NOT be
 * stored on the session row or printed into a page that may sit open for
 * hours. So the surfaces render a stable admin-post URL instead, and the
 * click resolves the fresh `start_url` via `GET /meetings/{id}` and 302s to
 * it. If Zoom is unreachable the click still lands somewhere useful:
 * `https://zoom.us/s/{meeting_id}`, Zoom's own host-start URL, which asks
 * the host to sign in.
 *
 * Who may start: anyone with `gg_manage_sessions` (the admin Sessions page
 * gate) or an instructor who teaches the session per
 * {@see SessionInstructors::teaches()} — lead of record, active substitute,
 * or co-instructor.
 *
 * @package GatherGrove\Booking\Services\Zoom
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services\Zoom;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\REST\Controllers\InstructorController;
use GatherGrove\Booking\Services\SessionInstructors;
use GatherGrove\Booking\Utilities\Logger;

final class ZoomHostStartLink {

	public const ACTION = 'gather_grove_zoom_start';

	private const NONCE_ACTION = 'gather_grove_zoom_start_';

	private ?ZoomClientInterface $client;

	/**
	 * @param ZoomClientInterface|null $client Injectable for tests; null = real ZoomClient.
	 */
	public function __construct( ?ZoomClientInterface $client = null ) {
		$this->client = $client;
	}

	/**
	 * Registers the admin-post handler. Called from Plugin::register_hooks().
	 */
	public function init(): void {
		add_action( 'admin_post_' . self::ACTION, [ $this, 'handle' ] );
	}

	/**
	 * Whether a session row has a plugin-created meeting to start.
	 *
	 * @param object|array $session gg_sessions row (object or assoc array).
	 */
	public static function has_meeting( object|array $session ): bool {
		$id = is_array( $session ) ? ( $session['zoom_meeting_id'] ?? null ) : ( $session->zoom_meeting_id ?? null );

		return null !== $id && '' !== (string) $id && '0' !== (string) $id;
	}

	/**
	 * The nonce-carrying URL a host clicks to start the session's meeting.
	 * Stable per session + user; safe to print into a page.
	 *
	 * @param int $session_id gg_sessions.id.
	 */
	public static function url( int $session_id ): string {
		return add_query_arg(
			[
				'action'     => self::ACTION,
				'session_id' => $session_id,
				'_wpnonce'   => wp_create_nonce( self::NONCE_ACTION . $session_id ),
			],
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * admin-post handler: verify → authorize → resolve start_url → redirect.
	 */
	public function handle(): void {
		$session_id = isset( $_GET['session_id'] ) ? absint( wp_unslash( $_GET['session_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified just below.
		$nonce      = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';

		if ( $session_id <= 0 || ! wp_verify_nonce( $nonce, self::NONCE_ACTION . $session_id ) ) {
			wp_die( esc_html__( 'Invalid request.', 'gather-grove-booking' ), '', [ 'response' => 403 ] );
		}

		if ( ! is_user_logged_in() ) {
			auth_redirect();
		}

		$session = $this->get_session( $session_id );

		if ( null === $session ) {
			wp_die( esc_html__( 'Session not found.', 'gather-grove-booking' ), '', [ 'response' => 404 ] );
		}

		if ( ! $this->user_may_start( $session_id ) ) {
			wp_die( esc_html__( 'You are not a host of this session.', 'gather-grove-booking' ), '', [ 'response' => 403 ] );
		}

		if ( ! self::has_meeting( $session ) ) {
			wp_die( esc_html__( 'This session has no Zoom meeting to start.', 'gather-grove-booking' ), '', [ 'response' => 404 ] );
		}

		$target = $this->resolve_start_url( (string) $session->zoom_meeting_id, $session_id );

		// Deliberately wp_redirect(), not wp_safe_redirect(): the target host
		// is zoom.us, never this site.
		wp_redirect( esc_url_raw( $target ), 302, 'Gather Grove Booking' ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- External Zoom host URL by design.
		exit;
	}

	/**
	 * Fresh `start_url` from Zoom, or the generic sign-in-to-start URL when
	 * the lookup fails (unconfigured client, transport error, deleted
	 * meeting).
	 */
	public function resolve_start_url( string $meeting_id, int $session_id = 0 ): string {
		$fallback = 'https://zoom.us/s/' . rawurlencode( $meeting_id );

		if ( ! $this->client()->is_configured() ) {
			return $fallback;
		}

		$meeting = $this->client()->get_meeting( $meeting_id );

		$start_url = is_array( $meeting ) ? (string) ( $meeting['start_url'] ?? '' ) : '';

		if ( '' === $start_url || false === filter_var( $start_url, FILTER_VALIDATE_URL ) ) {
			Logger::warning( 'ZoomHostStartLink — start_url unavailable; falling back to zoom.us/s', [
				'session_id' => $session_id,
				'meeting_id' => $meeting_id,
				'error'      => is_wp_error( $meeting ) ? $meeting->get_error_code() : 'missing_start_url',
			] );

			return $fallback;
		}

		return $start_url;
	}

	/**
	 * Session managers always; otherwise the current user's instructor post
	 * must teach the session.
	 */
	private function user_may_start( int $session_id ): bool {
		if ( current_user_can( 'gg_manage_sessions' ) ) {
			return true;
		}

		$instructor_id = InstructorController::resolve_instructor_post_id();

		return $instructor_id > 0 && SessionInstructors::teaches( $instructor_id, $session_id );
	}

	private function get_session( int $session_id ): ?object {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT id, zoom_meeting_id, virtual_url FROM %i WHERE id = %d",
			DbTables::sessions(),
			$session_id
		) );

		return $row ?: null;
	}

	private function client(): ZoomClientInterface {
		if ( null === $this->client ) {
			$this->client = new ZoomClient();
		}

		return $this->client;
	}
}
