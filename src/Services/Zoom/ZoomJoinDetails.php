<?php
/**
 * Meeting ID + passcode for a Zoom join link — the "type it in by hand"
 * backup the reminder email prints under the Join button.
 *
 * A Zoom link's `?pwd=` value is an encrypted token, not the passcode a
 * member would type, so the passcode comes from Zoom itself
 * (`GET /meetings/{id}` → `password`). It is cached per meeting ID in a
 * transient rather than on the session row: the ID is what the passcode
 * belongs to, so a session whose link is later swapped can never print the
 * old meeting's passcode. Meetings this plugin creates prime the cache from
 * the create response ({@see self::remember()}).
 *
 * Links the connected Zoom account can't look up (another account's room,
 * no Zoom credentials) still get the meeting ID — it is in the URL — just no
 * passcode; the failed lookup is cached briefly so a reminder batch makes
 * one API call per meeting, not one per member.
 *
 * @package GatherGrove\Booking\Services\Zoom
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services\Zoom;

defined( 'ABSPATH' ) || exit;

final class ZoomJoinDetails {

	private const CACHE_PREFIX = 'gather_grove_zoom_passcode_';

	/** Passcodes rarely change; a week keeps a host's edit from sticking forever. */
	private const CACHE_TTL = WEEK_IN_SECONDS;

	/** Stored for a lookup that found no passcode, so it is not retried per email. */
	private const NONE = '-';

	private const MISS_TTL = 6 * HOUR_IN_SECONDS;

	private ?ZoomClientInterface $client;

	public function __construct( ?ZoomClientInterface $client = null ) {
		$this->client = $client;
	}

	/**
	 * Meeting ID (display-formatted) and passcode ('' when unknown) for a join
	 * link, or null when the link is not a Zoom meeting.
	 *
	 * @param string $join_url   The link the member is sent.
	 * @param string $meeting_id Known meeting ID (gg_sessions.zoom_meeting_id), used
	 *                           when the URL itself carries none (e.g. a vanity link).
	 *
	 * @return array{meeting_id: string, passcode: string}|null
	 */
	public function for_link( string $join_url, string $meeting_id = '' ): ?array {
		$id = self::meeting_id_from_url( $join_url );
		if ( '' === $id && self::is_zoom_url( $join_url ) ) {
			$id = preg_replace( '/\D/', '', $meeting_id ) ?? '';
		}

		if ( '' === $id ) {
			return null;
		}

		return [
			'meeting_id' => self::format_meeting_id( $id ),
			'passcode'   => $this->passcode( $id ),
		];
	}

	/**
	 * Cache the passcode Zoom returned when the plugin created a meeting.
	 */
	public static function remember( string $meeting_id, string $passcode ): void {
		$meeting_id = preg_replace( '/\D/', '', $meeting_id ) ?? '';
		if ( '' !== $meeting_id && '' !== $passcode ) {
			set_transient( self::CACHE_PREFIX . $meeting_id, $passcode, self::CACHE_TTL );
		}
	}

	/**
	 * The numeric meeting ID in a zoom.us join link ('' when none).
	 */
	public static function meeting_id_from_url( string $url ): string {
		if ( ! self::is_zoom_url( $url ) ) {
			return '';
		}

		$path = (string) wp_parse_url( $url, PHP_URL_PATH );

		return 1 === preg_match( '#/(?:j|w|wc(?:/join)?)/(\d{9,12})(?:/|$)#', $path, $m ) ? $m[1] : '';
	}

	/**
	 * "86185846898" → "861 8584 6898", the grouping Zoom itself shows.
	 */
	public static function format_meeting_id( string $id ): string {
		switch ( strlen( $id ) ) {
			case 9:
				return substr( $id, 0, 3 ) . ' ' . substr( $id, 3, 3 ) . ' ' . substr( $id, 6 );
			case 10:
				return substr( $id, 0, 3 ) . ' ' . substr( $id, 3, 3 ) . ' ' . substr( $id, 6 );
			case 11:
				return substr( $id, 0, 3 ) . ' ' . substr( $id, 3, 4 ) . ' ' . substr( $id, 7 );
			default:
				return $id;
		}
	}

	private static function is_zoom_url( string $url ): bool {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );

		return 'zoom.us' === $host || str_ends_with( $host, '.zoom.us' );
	}

	private function passcode( string $meeting_id ): string {
		$cached = get_transient( self::CACHE_PREFIX . $meeting_id );
		if ( is_string( $cached ) && '' !== $cached ) {
			return self::NONE === $cached ? '' : $cached;
		}

		$client = $this->client ?? new ZoomClient();
		if ( ! $client->is_configured() ) {
			return '';
		}

		$meeting  = $client->get_meeting( $meeting_id );
		$passcode = is_array( $meeting ) ? (string) ( $meeting['password'] ?? '' ) : '';

		if ( '' === $passcode ) {
			set_transient( self::CACHE_PREFIX . $meeting_id, self::NONE, self::MISS_TTL );
			return '';
		}

		set_transient( self::CACHE_PREFIX . $meeting_id, $passcode, self::CACHE_TTL );

		return $passcode;
	}
}
