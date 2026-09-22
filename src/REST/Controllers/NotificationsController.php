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

	public function read_all(): \WP_REST_Response {
		$service = new NotificationInboxService();
		$service->mark_all_read( get_current_user_id() );

		return new \WP_REST_Response( [ 'unread_count' => 0 ], 200 );
	}
}
