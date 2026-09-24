<?php
declare( strict_types=1 );

namespace GatherGrove\Booking\PublicApi;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Services\NotificationInboxService;

/**
 * Notify — the stable in-app notification seam for sibling plugins.
 *
 * Booking owns and operates the notification store (the portal Inbox tab on
 * both dashboard seams); siblings put rows into it — and, since 1.105.0, read
 * them back out (recent() / mark_read(), for a sibling-rendered bell) —
 * through this facade and NOTHING else — never the service, never the table
 * (ADR 0012 Decision 2 posture: the facade is the one question a sibling may
 * ask).
 *
 * Consume behind a class_exists guard, exactly like Identity / Attendance /
 * Sessions:
 *
 *     if ( class_exists( '\GatherGrove\Booking\PublicApi\Notify' ) ) {
 *         \GatherGrove\Booking\PublicApi\Notify::send(
 *             $member_id,
 *             'space.mentioned',
 *             __( 'Maya mentioned you in IR Facilitators', 'my-plugin' ),
 *             [ 'url' => $post_permalink, 'dedupe_key' => 'mention:post:123:7' ]
 *         );
 *     }
 *
 * Id space: `$recipient_user_id` is always the WP USER id (the id space every
 * cross-plugin seam speaks) — never a gg_clients id, never a ggrove_instructor
 * post id.
 *
 * Kind naming follows the activity-events registry convention
 * (`<domain>.<verb_past>`, one dot); a kind here does NOT need to be a
 * registered activity kind — notifications are a recipient surface, not the
 * timeline — but sharing the vocabulary keeps the ecosystem greppable.
 *
 * Delivery contract: fire-and-forget. send() never throws, and returns 0
 * rather than erroring when the row was deduped, the input was invalid, or
 * the store is unavailable (e.g. Booking's upgrade routine has not created
 * the table yet). A sibling must never let a failed notification break the
 * domain action it rode on.
 */
final class Notify {

	private function __construct() {
	}

	/**
	 * Put a notification in someone's portal inbox.
	 *
	 * @param int    $recipient_user_id WP user id.
	 * @param string $kind              Dot-separated kind, e.g. 'space.mentioned'.
	 * @param string $title             Short plain-text line the person sees.
	 * @param array{body?:string,url?:string,dedupe_key?:string} $args Optional
	 *        plain-text body, click-through url, and idempotency key (UNIQUE —
	 *        the same key never notifies twice).
	 * @return int New notification id, or 0 when nothing was stored.
	 */
	public static function send( int $recipient_user_id, string $kind, string $title, array $args = [] ): int {
		try {
			return ( new NotificationInboxService() )->add( $recipient_user_id, $kind, $title, $args );
		} catch ( \Throwable $e ) {
			return 0;
		}
	}

	/**
	 * Unread, undismissed notification count for a user. 0 on any failure.
	 */
	public static function unread_count( int $user_id ): int {
		try {
			return ( new NotificationInboxService() )->unread_count( $user_id );
		} catch ( \Throwable $e ) {
			return 0;
		}
	}

	/**
	 * The user's notifications, newest first, dismissed rows excluded — the
	 * read side of the seam (a sibling rendering a bell, say). Since 1.105.0.
	 *
	 * Rows are plain arrays, never the store's row objects — the internal
	 * shape (nullable read_at) stays internal, exactly as the REST surface
	 * already serializes it.
	 *
	 * @return list<array{id:int, kind:string, title:string, body:string, url:string, created_at:string, unread:bool}>
	 *         Empty on any failure — same fire-and-forget posture as send().
	 */
	public static function recent( int $user_id, int $limit = 10 ): array {
		try {
			$rows = ( new NotificationInboxService() )->list_for( $user_id, $limit );
		} catch ( \Throwable $e ) {
			return [];
		}

		return array_map(
			static fn ( object $row ): array => [
				'id'         => (int) $row->id,
				'kind'       => (string) $row->kind,
				'title'      => (string) $row->title,
				'body'       => (string) $row->body,
				'url'        => (string) $row->url,
				'created_at' => (string) $row->created_at,
				'unread'     => null === $row->read_at,
			],
			$rows
		);
	}

	/**
	 * Stamp notifications read. Since 1.105.0.
	 *
	 * @param int $id A single row to stamp; 0 (the default) stamps everything
	 *                unread. Ownership is enforced in the store — someone
	 *                else's id stamps nothing.
	 * @return int Rows stamped. 0 on any failure — never throws.
	 */
	public static function mark_read( int $user_id, int $id = 0 ): int {
		try {
			return ( new NotificationInboxService() )->mark_read( $user_id, $id );
		} catch ( \Throwable $e ) {
			return 0;
		}
	}
}
