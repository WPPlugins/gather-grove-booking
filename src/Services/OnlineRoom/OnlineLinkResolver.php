<?php
/**
 * Decides which online meeting link a class session carries.
 *
 * A facilitator who keeps ONE standing room (a Zoom Personal Meeting Room,
 * a recurring no-fixed-time meeting, a Google Meet link, …) wants that link
 * on every live session they teach, not a fresh Zoom meeting per session.
 * This class is the single place that knows how the candidate links rank.
 *
 * Resolution order for a class session at a virtual location:
 *
 *   1. Session link set by an admin in Edit Session  (source 'manual')
 *   2. The class's "Use this link:" setting          (source 'class')
 *   3. The facilitator's "My regular meeting room"   (source 'facilitator')
 *      — skipped when the class says "Create a new Zoom meeting for each
 *      session".
 *   4. The location's Default Virtual Meeting URL    (source 'location')
 *   5. An automatic Zoom meeting, when Settings → Integrations → Zoom is on
 *      (source 'zoom'). Unchanged from before this feature: the location
 *      default is the placeholder that the auto-created meeting replaces
 *      on the first paid booking, so 4 and 5 behave exactly as they always
 *      have for a studio that sets nothing new.
 *
 * Levels 1–3 are FIXED links: ZoomMeetingService never auto-creates a
 * meeting over one. Only class sessions are covered — appointments keep
 * their per-booking link (a 1:1 call on a shared standing room risks one
 * client walking into the previous client's call).
 *
 * `gg_sessions.virtual_url_source` records which level produced the stored
 * link. Rows written before the column existed carry NULL and are read with
 * the same heuristic ZoomMeetingService always used: a plugin meeting id
 * means 'zoom', the location default means 'location', and any other
 * non-empty link was put there deliberately — 'manual'.
 *
 * @package GatherGrove\Booking\Services\OnlineRoom
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services\OnlineRoom;

defined( 'ABSPATH' ) || exit;

final class OnlineLinkResolver {

	/** Instructor post meta: the facilitator's standing room URL. */
	public const INSTRUCTOR_ROOM_META = 'gg_instructor_regular_room_url';

	/** Class post meta: '' (facilitator's room) | 'zoom' | 'custom'. */
	public const CLASS_MODE_META = 'gg_class_online_link_mode';

	/** Class post meta: the class's fixed link when the mode is 'custom'. */
	public const CLASS_URL_META = 'gg_class_online_link_url';

	public const MODE_FACILITATOR = '';
	public const MODE_ZOOM        = 'zoom';
	public const MODE_CUSTOM      = 'custom';

	public const SOURCE_MANUAL      = 'manual';
	public const SOURCE_CLASS       = 'class';
	public const SOURCE_FACILITATOR = 'facilitator';
	public const SOURCE_LOCATION    = 'location';
	public const SOURCE_ZOOM        = 'zoom';

	/**
	 * Sources that pin a link: never replaced by an automatic Zoom meeting.
	 */
	private const FIXED_SOURCES = [ self::SOURCE_MANUAL, self::SOURCE_CLASS, self::SOURCE_FACILITATOR ];

	/**
	 * The link a NEW class session gets when it is generated.
	 *
	 * Non-virtual locations keep the old behaviour byte for byte (the
	 * location's URL meta is snapshotted, whatever it holds) so an
	 * in-person class never inherits a facilitator's online room.
	 *
	 * @return array{url: string, source: ?string}
	 */
	public static function for_new_class_session( int $class_id, int $instructor_id, int $location_id ): array {
		if ( self::is_virtual_location( $location_id ) ) {
			$fixed = self::fixed_link( $class_id, $instructor_id );
			if ( null !== $fixed ) {
				return $fixed;
			}
		}

		return self::location_link( $location_id );
	}

	/**
	 * The class-level or facilitator-level fixed link, or null when neither
	 * applies (the session falls through to the location default / Zoom).
	 *
	 * @return array{url: string, source: string}|null
	 */
	public static function fixed_link( int $class_id, int $instructor_id ): ?array {
		$mode = self::class_mode( $class_id );

		if ( self::MODE_CUSTOM === $mode ) {
			$url = self::class_url( $class_id );
			if ( '' !== $url ) {
				return [ 'url' => $url, 'source' => self::SOURCE_CLASS ];
			}
			// "Use this link" with no link saved behaves like the default.
		}

		if ( self::MODE_ZOOM === $mode ) {
			return null;
		}

		$room = self::instructor_room( $instructor_id );
		if ( '' !== $room ) {
			return [ 'url' => $room, 'source' => self::SOURCE_FACILITATOR ];
		}

		return null;
	}

	/**
	 * What an EXISTING session should carry now, or null to leave it alone.
	 *
	 * Null for: anything not scheduled, appointments, in-person sessions,
	 * admin-set session links, and sessions that already match. With no
	 * fixed link in play, a session still carrying an old class/facilitator
	 * link goes back to the location default (Zoom may then create a
	 * meeting for it); location/Zoom sessions are left exactly as they are.
	 *
	 * @param object $session gg_sessions row (needs class_id, instructor_id,
	 *                        is_substitute, sub_instructor_id, location_id,
	 *                        status, virtual_url, zoom_meeting_id and —
	 *                        when present — virtual_url_source).
	 *
	 * @return array{url: string, source: ?string}|null
	 */
	public static function target_for_session( object $session ): ?array {
		if ( 'scheduled' !== (string) ( $session->status ?? '' ) ) {
			return null;
		}

		$class_id    = (int) ( $session->class_id ?? 0 );
		$location_id = (int) ( $session->location_id ?? 0 );

		if ( $class_id <= 0 || ! self::is_virtual_location( $location_id ) ) {
			return null;
		}

		$source = self::effective_source( $session );
		if ( self::SOURCE_MANUAL === $source ) {
			return null;
		}

		$fixed = self::fixed_link( $class_id, self::active_instructor_id( $session ) );

		if ( null !== $fixed ) {
			$target = $fixed;
		} elseif ( self::SOURCE_CLASS === $source || self::SOURCE_FACILITATOR === $source ) {
			$target = self::location_link( $location_id );
		} else {
			return null;
		}

		$has_meeting = self::has_meeting( $session );
		$current     = (string) ( $session->virtual_url ?? '' );

		if ( ! $has_meeting && $current === $target['url'] && $source === (string) $target['source'] ) {
			return null;
		}

		return $target;
	}

	/**
	 * Which level produced the session's stored link ('' = no link).
	 *
	 * @param object $session gg_sessions row.
	 */
	public static function effective_source( object $session ): string {
		$stored = (string) ( $session->virtual_url_source ?? '' );
		if ( '' !== $stored ) {
			return $stored;
		}

		if ( self::has_meeting( $session ) ) {
			return self::SOURCE_ZOOM;
		}

		$url = (string) ( $session->virtual_url ?? '' );
		if ( '' === $url ) {
			return '';
		}

		$location_default = (string) get_post_meta( (int) ( $session->location_id ?? 0 ), 'gg_location_virtual_url', true );

		return $url === $location_default ? self::SOURCE_LOCATION : self::SOURCE_MANUAL;
	}

	/**
	 * Whether a source pins the link (manual / class / facilitator).
	 */
	public static function is_fixed_source( ?string $source ): bool {
		return in_array( (string) $source, self::FIXED_SOURCES, true );
	}

	/**
	 * Whether the session carries a facilitator's or class's standing room —
	 * the instructor dashboard's host button then opens that link directly.
	 *
	 * @param object|array $session gg_sessions row.
	 */
	public static function is_standing_room( object|array $session ): bool {
		$session = (object) $session;
		$source  = (string) ( $session->virtual_url_source ?? '' );

		return ! self::has_meeting( $session )
			&& '' !== (string) ( $session->virtual_url ?? '' )
			&& ( self::SOURCE_FACILITATOR === $source || self::SOURCE_CLASS === $source );
	}

	/**
	 * The facilitator's saved regular room ('' when none / not a URL).
	 */
	public static function instructor_room( int $instructor_id ): string {
		if ( $instructor_id <= 0 ) {
			return '';
		}

		return self::sanitize_url( (string) get_post_meta( $instructor_id, self::INSTRUCTOR_ROOM_META, true ) );
	}

	/**
	 * The class's online-link mode ('' / 'zoom' / 'custom').
	 */
	public static function class_mode( int $class_id ): string {
		if ( $class_id <= 0 ) {
			return self::MODE_FACILITATOR;
		}

		$mode = (string) get_post_meta( $class_id, self::CLASS_MODE_META, true );

		return in_array( $mode, [ self::MODE_ZOOM, self::MODE_CUSTOM ], true ) ? $mode : self::MODE_FACILITATOR;
	}

	/**
	 * The class's own fixed link ('' when none / not a URL).
	 */
	public static function class_url( int $class_id ): string {
		if ( $class_id <= 0 ) {
			return '';
		}

		return self::sanitize_url( (string) get_post_meta( $class_id, self::CLASS_URL_META, true ) );
	}

	/**
	 * The instructor actually teaching the session (rule 51: the substitute
	 * while is_substitute = 1) — the person whose room it should be.
	 *
	 * @param object $session gg_sessions row.
	 */
	public static function active_instructor_id( object $session ): int {
		if ( ! empty( $session->is_substitute ) && ! empty( $session->sub_instructor_id ) ) {
			return (int) $session->sub_instructor_id;
		}

		return (int) ( $session->instructor_id ?? 0 );
	}

	/**
	 * Whether the location is flagged as online.
	 */
	public static function is_virtual_location( int $location_id ): bool {
		return $location_id > 0 && (bool) get_post_meta( $location_id, 'gg_location_is_virtual', true );
	}

	/**
	 * The location default as a resolver result.
	 *
	 * @return array{url: string, source: ?string}
	 */
	private static function location_link( int $location_id ): array {
		$url = $location_id > 0 ? (string) get_post_meta( $location_id, 'gg_location_virtual_url', true ) : '';

		return [
			'url'    => $url,
			'source' => '' !== $url ? self::SOURCE_LOCATION : null,
		];
	}

	/**
	 * @param object $session gg_sessions row.
	 */
	private static function has_meeting( object $session ): bool {
		$id = $session->zoom_meeting_id ?? null;

		return null !== $id && '' !== (string) $id && '0' !== (string) $id;
	}

	/**
	 * Trimmed http(s) URL, or ''. Also what the admin forms save through.
	 */
	public static function sanitize_url( string $url ): string {
		$url = trim( $url );

		if ( '' === $url || false === filter_var( $url, FILTER_VALIDATE_URL ) ) {
			return '';
		}

		return 1 === preg_match( '#^https?://#i', $url ) ? $url : '';
	}

}
