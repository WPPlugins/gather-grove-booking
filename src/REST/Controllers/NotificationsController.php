<?php
declare( strict_types=1 );

namespace GatherGrove\Booking\REST\Controllers;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Services\NotificationInboxService;

/**
 * The portal Inbox endpoints. Strictly first-person: every route acts on the
 * CURRENT user's rows only — the id in the dismiss route is resolved inside a
 * WHERE clause that also names the viewer, so someone else's id updates
 * nothing and answers exactly like a missing row (no existence oracle).
 *
 * Permission floor is "logged in": the inbox is a personal surface with no
 * capability semantics — a subscriber parent and an administrator get the
 * same three verbs over their own rows. REST nonce is automatic (rule 13).
 */
final class NotificationsController {

	public function register_routes(): void {
		// First-person routes: ownership lives in each callback's WHERE clause,
		// keyed off the session, so a logged-in check is the whole gate. Spelled
		// out at each site rather than hoisted so it is visible per route.

		register_rest_route(
			'gather-grove/v1',
			'/notifications',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'list_mine' ],
				'permission_callback' => static function (): bool {
					return is_user_logged_in();
				},
				'args'                => [
					'limit' => [
						'type'    => 'integer',
						'default' => NotificationInboxService::DEFAULT_LIMIT,
					],
				],
			]
		);

		register_rest_route(
			'gather-grove/v1',
			'/notifications/(?P<id>\d+)/dismiss',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'dismiss' ],
				'permission_callback' => static function (): bool {
					return is_user_logged_in();
				},
			]
		);

		// The per-row counterpart to read-all. `mark_read( $user, $id )` has
		// existed on the service since 1.105.0 with no route in front of it, so
		// the only thing a person could do to one notification was throw it
		// away: "I have read this" and "I never want to see this again" were
		// the same button. Ownership is in the WHERE exactly as dismiss, and a
		// row belonging to someone else stamps nothing.
		register_rest_route(
			'gather-grove/v1',
			'/notifications/(?P<id>\d+)/read',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'read' ],
				'permission_callback' => static function (): bool {
					return is_user_logged_in();
				},
			]
		);

		register_rest_route(
			'gather-grove/v1',
			'/notifications/read-all',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'read_all' ],
				'permission_callback' => static function (): bool {
					return is_user_logged_in();
				},
			]
		);
	}

	public function list_mine( \WP_REST_Request $request ): \WP_REST_Response {
		$service = new NotificationInboxService();
		$user_id = get_current_user_id();

		$rows = array_map(
			static fn( object $row ): array => [
				'id'         => (int) $row->id,
				'kind'       => (string) $row->kind,
				'title'      => (string) $row->title,
				'body'       => (string) ( $row->body ?? '' ),
				'url'        => (string) ( $row->url ?? '' ),
				'created_at' => (string) $row->created_at,
				'unread'     => null === $row->read_at,
			],
			$service->list_for( $user_id, (int) $request->get_param( 'limit' ) )
		);

		return new \WP_REST_Response(
			[
				'notifications' => $rows,
				'unread_count'  => $service->unread_count( $user_id ),
			],
			200
		);
	}

	public function dismiss( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$dismissed = ( new NotificationInboxService() )->dismiss(
			get_current_user_id(),
			(int) $request['id']
		);

		if ( ! $dismissed ) {
			return new \WP_Error(
				'gg_notification_not_found',
				__( 'Notification not found.', 'gather-grove-booking' ),
				[ 'status' => 404 ]
			);
		}

		return new \WP_REST_Response( [ 'dismissed' => true ], 200 );
	}

	/**
	 * Stamp one row read.
	 *
	 * Deliberately NOT a 404 when nothing was stamped. A row that is already
	 * read, a row that was just dismissed, and a row belonging to somebody else
	 * all stamp zero rows, and the caller wants the same answer for all three:
	 * the notification is read now. Erroring on the already-read case would also
	 * make this unusable from a click handler that fires alongside following a
	 * link, where a double-fire is ordinary.
	 *
	 * @param \WP_REST_Request $request Carries the row id in the route.
	 */
	public function read( \WP_REST_Request $request ): \WP_REST_Response {
		$service = new NotificationInboxService();
		$user_id = get_current_user_id();

		$service->mark_read( $user_id, (int) $request['id'] );

		return new \WP_REST_Response(
			[
				'read'         => true,
				'unread_count' => $service->unread_count( $user_id ),
			],
			200
		);
	}

	public function read_all(): \WP_REST_Response {
		$service = new NotificationInboxService();
		$service->mark_all_read( get_current_user_id() );

		return new \WP_REST_Response( [ 'unread_count' => 0 ], 200 );
	}
}
