<?php
/**
 * Front Desk on a demo site (docs/front-desk-spec.md §6.4): the sandbox
 * never charges a card, and demo and real records never meet at the desk.
 *
 * Three answers, one per question:
 *
 *   - card_refusal()    — may the desk charge a card here? Never for a demo
 *                         session (DemoMode::should_stamp_demo()) and, with
 *                         no session behind the charge (a gift card), never
 *                         in demo context (is_demo_context(): the demo desk
 *                         login or a sample buyer). BookingService comps a demo
 *                         booking AFTER the desk has charged — so without
 *                         this the card was really charged for a comp seat.
 *   - booking_refusal() — may this client be booked into this session from
 *                         the desk? A real client never into a demo session,
 *                         a demo client never into a real (live) one. The
 *                         keepfull incident (2026-10-08) was real members
 *                         seated in a demo class and shown on their profiles.
 *   - is_scoped_user()  — is the person at the desk a seeded demo account?
 *                         On gathergrove.io the showroom and a real studio
 *                         share one install, so a demo Front Desk login must
 *                         see demo records only: register_scope() filters the
 *                         desk routes for that user (calendar and search
 *                         trimmed, every session / booking / client id
 *                         checked, any other desk route refused).
 *
 * Reads only DemoMode, so it is safe in the free build (DeskBooking, the
 * admin Book a Client rail, asks booking_refusal() for desk bookings).
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;

final class DeskDemoGuard {

	private const DESK_PREFIX = '/gather-grove/v1/desk/';

	/** Desk routes a scoped demo user may reach, each checked by its ids. */
	private const SCOPED_ROUTES = [
		'#^/gather-grove/v1/desk/calendar$#',
		'#^/gather-grove/v1/desk/day$#',
		'#^/gather-grove/v1/desk/typed-card/release$#',
		'#^/gather-grove/v1/desk/sessions/\d+(/.*)?$#',
		'#^/gather-grove/v1/desk/bookings/\d+(/.*)?$#',
		'#^/gather-grove/v1/desk/clients$#',
		'#^/gather-grove/v1/desk/clients/\d+(/.*)?$#',
		'#^/gather-grove/v1/desk/waivers/\d+$#',
		'#^/gather-grove/v1/desk/gift-cards/(config|sell)$#',
	];

	/**
	 * Why the desk may not charge a card for this session, or null.
	 *
	 * @param int $session_id 0 when the charge has no session (a gift card).
	 * @param int $client_id  Who pays, when there is no session: a demo
	 *                        buyer is demo context (is_demo_context()).
	 */
	public static function card_refusal( int $session_id, int $client_id = 0 ): ?string {
		$demo = $session_id > 0
			? DemoMode::should_stamp_demo( $session_id ) || self::is_scoped_user()
			: self::is_demo_context( $client_id );
		if ( ! $demo ) {
			return null;
		}

		return self::demo_card_message();
	}

	/** What staff are told when a demo sale may not charge a card. */
	public static function demo_card_message(): string {
		return __( 'This is the demo studio, so no card is charged here. Record the payment with a desk method (cash, card terminal, transfer) instead — nothing real is taken.', 'gather-grove-booking' );
	}

	/**
	 * Why this client may not be booked into this session from the desk, or null.
	 */
	public static function booking_refusal( int $client_id, int $session_id ): ?string {
		if ( ! DemoMode::is_active() ) {
			return null;
		}

		$demo_session = DemoMode::should_stamp_demo( $session_id );
		$demo_client  = self::is_demo_client( $client_id );

		if ( $demo_session && ! $demo_client ) {
			return __( 'This is a demo class, and this person is a real client. Book them into a real class — demo classes are for the sample studio’s clients only.', 'gather-grove-booking' );
		}
		if ( ! $demo_session && $demo_client ) {
			return __( 'This is a real class, and this person is a sample (demo) client. Only real clients can be booked into it.', 'gather-grove-booking' );
		}

		return null;
	}

	/**
	 * Is a sale with no session behind it (a gift card) demo money?
	 *
	 * Not "is Demo Mode on": gathergrove.io runs the showroom and a real
	 * studio on one install with Demo Mode on, and a real cash gift card sold
	 * there by real staff is real revenue (rule 198). It is demo when the
	 * person at the desk is the seeded demo login, or the buyer is a sample
	 * (demo) client.
	 */
	public static function is_demo_context( int $buyer_client_id = 0 ): bool {
		if ( ! DemoMode::is_active() ) {
			return false;
		}

		return self::is_scoped_user() || ( $buyer_client_id > 0 && self::is_demo_client( $buyer_client_id ) );
	}

	/**
	 * Why this walk-in may not be added to this session from the desk, or null.
	 *
	 * The walk-in is matched by email to the account it would land on: an
	 * existing client is held to booking_refusal(); someone new is a real
	 * person, so they are never created inside a demo class (the keepfull
	 * pattern, 2026-10-08).
	 */
	public static function walk_in_refusal( string $email, int $session_id ): ?string {
		if ( ! DemoMode::is_active() ) {
			return null;
		}

		$client_id = self::client_id_for_email( $email );
		if ( $client_id > 0 ) {
			return self::booking_refusal( $client_id, $session_id );
		}

		if ( DemoMode::should_stamp_demo( $session_id ) ) {
			return __( 'This is a demo class, so a new walk-in can’t be added to it. Add them to a real class — demo classes are for the sample studio’s clients only.', 'gather-grove-booking' );
		}

		return null;
	}

	/**
	 * The client row an email belongs to (its own email, or its login's), or 0.
	 */
	public static function client_id_for_email( string $email ): int {
		global $wpdb;

		$email = sanitize_email( $email );
		if ( '' === $email ) {
			return 0;
		}

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT c.id FROM %i c LEFT JOIN {$wpdb->users} u ON u.ID = c.user_id
				 WHERE c.email = %s OR u.user_email = %s
				 ORDER BY c.is_demo ASC, c.id ASC LIMIT 1",
				DbTables::clients(),
				$email,
				$email
			)
		);
	}

	/**
	 * Is this a seeded demo account (DemoMode::SEED_USER_META), whatever the mode?
	 */
	public static function is_seed_user( ?int $user_id = null ): bool {
		$user_id = $user_id ?? get_current_user_id();

		return $user_id > 0 && '' !== (string) get_user_meta( $user_id, DemoMode::SEED_USER_META, true );
	}

	/**
	 * A seeded demo account works the desk only while Demo Mode is on: with
	 * the sandbox off there is nothing left to scope it to, and it would be
	 * a full Front Desk login on the real studio.
	 */
	public static function refuses_desk_user( ?int $user_id = null ): bool {
		return self::is_seed_user( $user_id ) && ! DemoMode::is_active();
	}

	public static function is_demo_client( int $client_id ): bool {
		global $wpdb;

		if ( $client_id <= 0 ) {
			return false;
		}

		return 1 === (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT is_demo FROM %i WHERE id = %d', DbTables::clients(), $client_id )
		);
	}

	/**
	 * Is the signed-in desk user a seeded demo account, while Demo Mode is on?
	 */
	public static function is_scoped_user( ?int $user_id = null ): bool {
		return DemoMode::is_active() && self::is_seed_user( $user_id );
	}

	/**
	 * Hooks the demo-user scope onto the desk routes. Idempotent; called
	 * from FrontDeskPage::register_hooks() at boot.
	 */
	public static function register_scope(): void {
		if ( false !== has_filter( 'rest_request_before_callbacks', [ self::class, 'before_desk_callback' ] ) ) {
			return;
		}

		add_filter( 'rest_request_before_callbacks', [ self::class, 'before_desk_callback' ], 10, 3 );
		add_filter( 'rest_request_after_callbacks', [ self::class, 'after_desk_callback' ], 10, 3 );
	}

	/**
	 * Refuses, before the route runs, anything a scoped demo user may not touch.
	 *
	 * @param mixed            $response A result already set by an earlier filter, or null.
	 * @param array            $handler  The matched route handler.
	 * @param \WP_REST_Request $request  The request.
	 * @return mixed
	 */
	public static function before_desk_callback( $response, $handler, $request ) {
		if ( null !== $response || ! $request instanceof \WP_REST_Request ) {
			return $response;
		}
		$route = (string) $request->get_route();
		if ( 0 !== strpos( $route, self::DESK_PREFIX ) || ! self::is_scoped_user() ) {
			return $response;
		}

		$refusal = self::scope_refusal( $route, $request );

		return null === $refusal
			? $response
			: new \WP_Error( 'gg_demo_desk_scope', $refusal, [ 'status' => 403 ] );
	}

	/**
	 * Trims the list routes — calendar, the Today view and client search — to demo records.
	 *
	 * @param mixed            $response The route's result.
	 * @param array            $handler  The matched route handler.
	 * @param \WP_REST_Request $request  The request.
	 * @return mixed
	 */
	public static function after_desk_callback( $response, $handler, $request ) {
		if ( ! $request instanceof \WP_REST_Request || ! $response instanceof \WP_REST_Response ) {
			return $response;
		}
		$route = (string) $request->get_route();
		if ( ! in_array( $route, [ self::DESK_PREFIX . 'calendar', self::DESK_PREFIX . 'day', self::DESK_PREFIX . 'clients' ], true ) || ! self::is_scoped_user() ) {
			return $response;
		}

		// The Today view wraps the calendar's events: {date, events}.
		if ( self::DESK_PREFIX . 'day' === $route ) {
			$data           = (array) $response->get_data();
			$data['events'] = array_values( array_filter(
				(array) ( $data['events'] ?? [] ),
				static fn( $event ): bool => DemoMode::should_stamp_demo( (int) ( $event['extendedProps']['session_id'] ?? 0 ) )
			) );
			$response->set_data( $data );
			return $response;
		}

		$rows = (array) $response->get_data();
		if ( self::DESK_PREFIX . 'calendar' === $route ) {
			$rows = array_filter(
				$rows,
				static fn( $event ): bool => DemoMode::should_stamp_demo( (int) ( $event['extendedProps']['session_id'] ?? 0 ) )
			);
		} else {
			$rows = array_filter(
				$rows,
				static fn( $client ): bool => self::is_demo_client( (int) ( $client['client_id'] ?? 0 ) )
			);
		}
		$response->set_data( array_values( $rows ) );

		return $response;
	}

	/**
	 * What a scoped demo user is refused on this route, or null.
	 */
	private static function scope_refusal( string $route, \WP_REST_Request $request ): ?string {
		$allowed = false;
		foreach ( self::SCOPED_ROUTES as $pattern ) {
			if ( preg_match( $pattern, $route ) ) {
				$allowed = true;
				break;
			}
		}
		$demo_only = __( 'The demo Front Desk works on the sample studio only.', 'gather-grove-booking' );
		if ( ! $allowed ) {
			return $demo_only;
		}

		if ( preg_match( '#/desk/sessions/(\d+)#', $route, $m ) && ! DemoMode::should_stamp_demo( (int) $m[1] ) ) {
			return $demo_only;
		}
		if ( preg_match( '#/desk/bookings/(\d+)#', $route, $m ) && ! DemoMode::is_demo_booking( (int) $m[1] ) ) {
			return $demo_only;
		}
		if ( preg_match( '#/desk/clients/(\d+)#', $route, $m ) && ! self::is_demo_client( (int) $m[1] ) ) {
			return $demo_only;
		}

		// A client named in the body (book, enroll, gift card buyer, pay-options).
		foreach ( [ 'client_id', 'buyer_client_id' ] as $key ) {
			$id = (int) $request->get_param( $key );
			if ( $id > 0 && ! self::is_demo_client( $id ) ) {
				return $demo_only;
			}
		}
		$booking_id = (int) $request->get_param( 'booking_id' );
		if ( $booking_id > 0 && ! DemoMode::is_demo_booking( $booking_id ) ) {
			return $demo_only;
		}
		$session_id = (int) $request->get_param( 'session_id' );
		if ( $session_id > 0 && ! DemoMode::should_stamp_demo( $session_id ) ) {
			return $demo_only;
		}

		// A walk-in or buyer typed by email resolves to an existing account:
		// that account must be a demo one, or the demo desk could seat (and
		// show) a real member.
		$email = sanitize_email( (string) $request->get_param( 'email' ) );
		if ( '' === $email ) {
			$email = sanitize_email( (string) $request->get_param( 'buyer_email' ) );
		}
		if ( '' !== $email ) {
			global $wpdb;
			$existing = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT c.is_demo FROM %i c LEFT JOIN {$wpdb->users} u ON u.ID = c.user_id WHERE c.email = %s OR u.user_email = %s",
					DbTables::clients(),
					$email,
					$email
				)
			);
			foreach ( (array) $existing as $row ) {
				if ( 1 !== (int) $row->is_demo ) {
					return $demo_only;
				}
			}
			$user = get_user_by( 'email', $email );
			if ( $user instanceof \WP_User && '' === (string) get_user_meta( $user->ID, DemoMode::SEED_USER_META, true ) && [] === (array) $existing ) {
				return $demo_only;
			}
		}

		return null;
	}
}
