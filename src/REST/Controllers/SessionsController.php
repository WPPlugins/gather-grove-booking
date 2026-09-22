<?php
/**
 * REST controller for the /sessions endpoints.
 *
 * Route prefix: gather-grove/v1/sessions
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\REST\Controllers;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\REST\RestApi;

final class SessionsController {

	/**
	 * Registers REST routes via register_rest_route().
	 */
	public function register_routes(): void {
		// TODO: Implement register_rest_route() calls.
		// e.g. GET  /sessions
		//      GET  /sessions/{id}
		//      POST /sessions/{id}/cancel
	}
}
