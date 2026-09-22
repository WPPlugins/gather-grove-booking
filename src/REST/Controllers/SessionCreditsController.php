<?php
/**
 * REST controller for the session-credits read endpoint.
 *
 * Route: GET gather-grove/v1/session-credits?client_id=&class_type_id=
 *        (also reachable at the canonical gather-grove/booking/v1/session-credits
 *        via RestNamespaceBridge, rule 137).
 *
 * Read-only. Returns the current session-credit balance (sum of valid,
 * non-expired lots) for a client + class type. Read by Courses for the
 * "Includes N sessions" lesson-nav label (spec §7). Staff-facing data —
 * gated on gg_manage_bookings, server-enforced. Distinct from the POST
 * /grants unlock endpoint, which stays separate.
 *
 * @see docs/session-credits-ledger-spec.md §7
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\REST\Controllers;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Services\SessionCreditService;

final class SessionCreditsController {

	/**
	 * Registers REST routes via register_rest_route().
	 */
	public function register_routes(): void {
		$namespace = 'gather-grove/v1';

		register_rest_route(
			$namespace,
			'/session-credits',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_balance' ],
				'permission_callback' => [ $this, 'check_permission' ],
				'args'                => [
					'client_id'     => [
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
						'validate_callback' => static function ( $value ): bool {
							return (int) $value > 0;
						},
					],
					'class_type_id' => [
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
						'validate_callback' => static function ( $value ): bool {
							return (int) $value > 0;
						},
					],
				],
			]
		);
	}

	/**
	 * Capability gate — staff-facing read (spec §7). Server-enforced.
	 */
	public function check_permission(): bool {
		return current_user_can( 'gg_manage_bookings' );
	}

	/**
	 * GET handler — returns the session-credit balance for client + class type.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return \WP_REST_Response
	 */
	public function get_balance( \WP_REST_Request $request ): \WP_REST_Response {
		$client_id     = (int) $request->get_param( 'client_id' );
		$class_type_id = (int) $request->get_param( 'class_type_id' );

		$balance = SessionCreditService::balance_for( $client_id, $class_type_id );

		return rest_ensure_response(
			[
				'client_id'     => $client_id,
				'class_type_id' => $class_type_id,
				'balance'       => $balance,
			]
		);
	}
}
