<?php
/**
 * REST controller for appointment slot lookup + booking creation.
 *
 * Routes (namespace: gather-grove/v1):
 *   GET  /services/(?P<id>\d+)/slots   — public slot list for a date
 *   POST /appointments                  — authenticated booking creation
 *
 * Stage 3.C: login required for the booking endpoint. Guest appointment
 * booking (with email + automatic account creation) is a polish-stage
 * follow-on once the core 1:1 + tour use cases are validated.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\REST\Controllers;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Payments\PaymentManager;
use GatherGrove\Booking\Services\PayAtDoor;
use GatherGrove\Booking\Services\AppointmentBookingService;
use GatherGrove\Booking\Services\AvailabilityService;
use GatherGrove\Booking\Services\BalanceService;
use GatherGrove\Booking\Services\ClientService;
use GatherGrove\Booking\Services\DepositCalculator;
use GatherGrove\Booking\Services\FundingSourceService;
use GatherGrove\Booking\Services\PackageService;
use GatherGrove\Booking\Models\PromoCode;
use GatherGrove\Booking\Services\PromoCodeService;
use GatherGrove\Booking\Services\TransactionService;
use GatherGrove\Booking\Utilities\Logger;

final class AppointmentsController {

	private const NAMESPACE = 'gather-grove/v1';

	public function register_routes(): void {
		register_rest_route( self::NAMESPACE, '/services/(?P<id>\d+)/slots', [
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_slots' ],
				'permission_callback' => '__return_true',
				'args'                => [
					'id' => [
						'validate_callback' => fn( $v ) => is_numeric( $v ) && (int) $v > 0,
						'sanitize_callback' => 'absint',
					],
					'date' => [
						'validate_callback' => fn( $v ) => is_string( $v ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $v ),
					],
					'duration' => [
						'sanitize_callback' => 'absint',
						'default'           => 0,
					],
					// Only this provider's times (A3); absent = anyone available.
					'provider' => [
						'sanitize_callback' => 'absint',
						'default'           => 0,
					],
				],
			],
		] );

		// Move an appointment to another time of the same service (§4.3).
		// Staff, the booking's own member, or whoever holds its manage link.
		register_rest_route( self::NAMESPACE, '/appointments/(?P<id>\\d+)/reschedule', [
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'reschedule_appointment' ],
				'permission_callback' => [ $this, 'permission_manage' ],
				'args'                => [
					'id'             => [ 'required' => true, 'sanitize_callback' => 'absint' ],
					'slot_start_utc' => [ 'required' => true, 'sanitize_callback' => 'sanitize_text_field' ],
					'token'          => [ 'required' => false, 'sanitize_callback' => 'sanitize_key', 'default' => '' ],
				],
			],
		] );

		register_rest_route( self::NAMESPACE, '/appointments', [
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'create_appointment' ],
				'permission_callback' => [ $this, 'permission_create' ],
				'args'                => $this->create_args(),
			],
		] );

		// Family Accounts (Phase 2, §4.2): re-resolve the studio-credit funding
		// options for a service when the logged-in payer picks a household member
		// in the "who is this for?" selector. Returns balance option specs (the
		// member's own credit + the payer's credit to spend on the member) the
		// appointment JS renders into the payment <select>. Login-only — guests
		// have no credit account.
		register_rest_route( self::NAMESPACE, '/appointments/funding', [
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_funding_options' ],
				'permission_callback' => fn() => is_user_logged_in(),
				'args'                => [
					'service_id'         => [ 'required' => true, 'sanitize_callback' => 'absint' ],
					'book_for_client_id' => [ 'required' => false, 'sanitize_callback' => 'absint', 'default' => 0 ],
					'duration_min'       => [ 'required' => false, 'sanitize_callback' => 'absint', 'default' => 0 ],
				],
			],
		] );
	}

	// -------------------------------------------------------------------
	// GET /services/{id}/slots
	// -------------------------------------------------------------------

	public function get_slots( \WP_REST_Request $request ) {
		$service_id = (int) $request->get_param( 'id' );
		$date       = (string) $request->get_param( 'date' );

		if ( 'ggrove_service' !== get_post_type( $service_id ) || 'publish' !== get_post_status( $service_id ) ) {
			return new \WP_Error( 'gg_service_not_found', __( 'Service not found.', 'gather-grove-booking' ), [ 'status' => 404 ] );
		}

		try {
			$site_tz     = wp_timezone();
			$range_start = new \DateTimeImmutable( $date . ' 00:00:00', $site_tz );
			$range_end   = $range_start->modify( '+1 day' );
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'gg_invalid_date', __( 'Invalid date.', 'gather-grove-booking' ), [ 'status' => 400 ] );
		}

		$start_utc = $range_start->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		$end_utc   = $range_end->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );

		// The slot pipeline hides past slots too, so a public viewer never sees
		// a "book at 9am" option that's already happened.
		// A logged-in viewer's own per-person limit narrows what they see.
		$viewer_client = is_user_logged_in() ? ClientService::find_by_user_id( get_current_user_id() ) : 0;
		$duration = absint( $request->get_param( 'duration' ) );
		if ( $duration > 0 && null === \GatherGrove\Booking\Services\Slots\ServiceLengths::find( $service_id, $duration ) ) {
			return new \WP_Error( 'gg_invalid_length', __( 'That length isn\'t offered for this service.', 'gather-grove-booking' ), [ 'status' => 400 ] );
		}
		$provider = absint( $request->get_param( 'provider' ) );
		if ( $provider > 0 && ! in_array( $provider, \GatherGrove\Booking\Services\Slots\SlotPipeline::providers( $service_id ), true ) ) {
			return new \WP_Error( 'gg_invalid_provider', __( 'That person isn\'t available for this service.', 'gather-grove-booking' ), [ 'status' => 400 ] );
		}
		$slots = \GatherGrove\Booking\Services\Slots\SlotPipeline::listing( $service_id, $start_utc, $end_utc, null, null, $viewer_client, $duration > 0 ? $duration : null, $provider > 0 ? $provider : null );

		$time_format = (string) get_option( 'time_format', 'g:i a' );

		$response = [];
		foreach ( $slots as $slot ) {
			$start = new \DateTimeImmutable( $slot['start_utc'], new \DateTimeZone( 'UTC' ) );
			$end = new \DateTimeImmutable( $slot['end_utc'], new \DateTimeZone( 'UTC' ) );

			$response[] = [
				'start_utc'     => $slot['start_utc'],
				'end_utc'       => $slot['end_utc'],
				'start_label'   => wp_date( $time_format, $start->getTimestamp(), $site_tz ),
				'end_label'     => wp_date( $time_format, $end->getTimestamp(),   $site_tz ),
				'capacity'      => (int) $slot['capacity'],
				'seats_taken'   => (int) ( $slot['seats_taken'] ?? 0 ),
				// Who can take it (A3): one id, or several for "anyone".
				'provider_ids'  => array_map( 'intval', (array) ( $slot['provider_ids'] ?? [] ) ),
			];
		}

		return rest_ensure_response( [
			'service_id' => $service_id,
			'date'       => $date,
			'timezone'   => $site_tz->getName(),
			'slots'      => $response,
		] );
	}

	// -------------------------------------------------------------------
	// GET /appointments/funding
	// -------------------------------------------------------------------

	/**
	 * Returns the studio-credit funding options for a service, taking the
	 * household "who is this for?" selection into account (Phase 2, §4.2).
	 *
	 * For a self booking: the viewer's own balance. For a member booking: the
	 * member's own balance + the payer's balance to spend on the member. The
	 * appointment JS rebuilds the payment <select>'s balance options from this.
	 * Authorisation re-checked here (actor must can_manage the member).
	 */
	public function get_funding_options( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		global $wpdb;

		$service_id = absint( $request->get_param( 'service_id' ) );
		if ( $service_id <= 0 || 'ggrove_service' !== get_post_type( $service_id ) ) {
			return new \WP_Error( 'gg_invalid_service', __( 'Invalid service.', 'gather-grove-booking' ), [ 'status' => 400 ] );
		}

		$viewer_client_id = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM %i WHERE user_id = %d",
			DbTables::clients(),
			get_current_user_id()
		) );

		$book_for  = absint( $request->get_param( 'book_for_client_id' ) );
		$member_id = 0;
		$payer_id  = 0;
		if ( $book_for > 0
			&& $viewer_client_id > 0
			&& $book_for !== $viewer_client_id
			&& ClientService::household_enabled()
			&& ClientService::can_manage( $viewer_client_id, $book_for )
		) {
			$payer_id  = $viewer_client_id;
			$member_id = $book_for;
		}

		$price       = \GatherGrove\Booking\Services\Slots\ServiceLengths::price( $service_id, absint( $request->get_param( 'duration_min' ) ) ?: null );
		$sliding     = $this->sliding_amount( $request, $service_id, absint( $request->get_param( 'duration_min' ) ) ?: null );
		if ( is_wp_error( $sliding ) ) {
			return $sliding;
		}
		if ( null !== $sliding ) {
			$price = $sliding;
		}
		$overdraft   = (bool) get_post_meta( $service_id, 'gg_service_allow_balance_overdraft', true );
		$currency    = (string) SettingsManager::get( 'general.currency', 'USD' );
		$member_name = $member_id > 0 ? ClientService::display_name( $member_id ) : '';

		$balances = FundingSourceService::balance_options(
			$price,
			$member_id > 0 ? $payer_id : $viewer_client_id,
			$member_id,
			$overdraft,
			$currency,
			$member_name
		);

		return rest_ensure_response( [
			'balances'  => $balances,
			'client_id' => $member_id > 0 ? $member_id : $viewer_client_id,
		] );
	}

	// -------------------------------------------------------------------
	// POST /appointments
	// -------------------------------------------------------------------

	/**
	 * Who may change an existing appointment: staff with gg_manage_bookings,
	 * the member the booking belongs to, or a holder of its manage link.
	 */
	public function permission_manage( \WP_REST_Request $request ): bool {
		$booking_id = (int) $request->get_param( 'id' );
		if ( $booking_id <= 0 ) {
			return false;
		}
		if ( current_user_can( 'gg_manage_bookings' ) ) {
			return true;
		}
		if ( \GatherGrove\Booking\Services\ManageLink::verify( $booking_id, (string) $request->get_param( 'token' ) ) ) {
			return true;
		}

		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return false;
		}
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT c.user_id FROM %i b JOIN %i c ON c.id = b.client_id WHERE b.id = %d',
				DbTables::bookings(),
				DbTables::clients(),
				$booking_id
			)
		) === $user_id;
	}

	/**
	 * POST /appointments/{id}/reschedule — AppointmentReschedule::move().
	 * Staff may move inside the cancellation window; clients may not.
	 */
	public function reschedule_appointment( \WP_REST_Request $request ) {
		if ( \GatherGrove\Booking\Utilities\RateLimiter::exceeded( 'appointment', 20, 300 ) ) {
			return new \WP_Error( 'gg_rate_limited', __( 'Too many requests. Please wait a moment and try again.', 'gather-grove-booking' ), [ 'status' => 429 ] );
		}

		$result = \GatherGrove\Booking\Services\AppointmentReschedule::move(
			(int) $request->get_param( 'id' ),
			(string) $request->get_param( 'slot_start_utc' ),
			current_user_can( 'gg_manage_bookings' )
		);

		if ( 'moved' !== $result['status'] ) {
			$code = (string) ( $result['error_code'] ?? 'move_failed' );
			$http = in_array( $code, [ 'not_found' ], true ) ? 404
				: ( in_array( $code, [ 'invalid_slot', 'same_time', 'not_movable' ], true ) ? 400 : 409 );
			return new \WP_Error( 'gg_' . $code, (string) ( $result['message'] ?? '' ), [ 'status' => $http ] );
		}

		return rest_ensure_response( [
			'status'     => 'moved',
			'booking_id' => (int) $request->get_param( 'id' ),
			'session_id' => (int) $result['session_id'],
			'message'    => __( 'Your appointment has moved. We\'ve emailed you the new details.', 'gather-grove-booking' ),
		] );
	}

	public function permission_create( \WP_REST_Request $request ): bool {
		if ( is_user_logged_in() ) {
			return true;
		}
		// Guest-appointment path (Phase 2.2): let an unauthenticated request
		// through ONLY when the targeted service explicitly allows guests.
		// create_appointment() then enforces the email requirement (rule 38
		// pattern — permission opens the door, the method validates the rest).
		$service_id = (int) $request->get_param( 'service_id' );
		return $service_id > 0 && (bool) get_post_meta( $service_id, 'gg_service_guest_allowed', true );
	}

	private function create_args(): array {
		return [
			'service_id'      => [ 'required' => true, 'sanitize_callback' => 'absint' ],
			'slot_start_utc'  => [ 'required' => true, 'sanitize_callback' => 'sanitize_text_field' ],
			// One of the service's lengths (Slots\ServiceLengths); absent = the default.
			'duration_min'    => [ 'sanitize_callback' => 'absint', 'default' => 0 ],
			// The provider the client picked (A3); 0 / absent = anyone available.
			'provider_id'     => [ 'sanitize_callback' => 'absint', 'default' => 0 ],
			'payment_method'  => [ 'sanitize_callback' => 'sanitize_key' ],
			'notes'           => [ 'sanitize_callback' => 'sanitize_textarea_field' ],
			'payment_intent_id' => [ 'sanitize_callback' => 'sanitize_text_field' ],
			// Guest-appointment fields (Phase 2.2). Only consulted when the
			// service opts in via gg_service_guest_allowed and the request is
			// unauthenticated.
			'guest_name'      => [ 'sanitize_callback' => 'sanitize_text_field' ],
			'guest_email'     => [ 'sanitize_callback' => 'sanitize_email' ],
			// Family Accounts (Phase 1): book this appointment for a managed
			// household member (gg_clients.id). Authorization enforced server-side
			// via ClientService::can_manage — never trust the submitted id.
			'book_for_client_id' => [ 'required' => false, 'sanitize_callback' => 'absint', 'default' => 0 ],
			// Family Accounts (Phase 2, §4.2): when paying a member's appointment
			// with the PAYER's own studio credit, the payer's gg_clients.id.
			// Re-validated server-side (must be the actor + can_manage) — never
			// trusted. 0 = booked client pays from own balance.
			'balance_client_id'  => [ 'required' => false, 'sanitize_callback' => 'absint', 'default' => 0 ],
			// Service Packs (#70): payment_method='package' + the viewer's own
			// gg_client_packages.id. Ownership + service coverage re-verified
			// server-side (never trusted).
			'client_package_id'  => [ 'required' => false, 'sanitize_callback' => 'absint', 'default' => 0 ],
			// Promo codes on the appointment rail (#181). The widget sends the
			// id + code it got back from POST /promo/validate; both are
			// re-validated server-side against the SERVICE price — the
			// client's amount is never trusted (rule 68).
			'promo_id'           => [ 'required' => false, 'sanitize_callback' => 'absint', 'default' => 0 ],
			'promo_code'         => [ 'required' => false, 'sanitize_callback' => 'sanitize_text_field', 'default' => '' ],
			// Buy-a-bundle (1.151.0): payment_method='purchase_package' buys a
			// service pack and books this slot from it in one card charge.
			// purchase_package_id is the ggrove_package post; quantity the unit
			// count on a variable pack (clamped server-side, 1 on a fixed pack);
			// payment_method_id the Stripe PaymentMethod from createPaymentMethod
			// — or payment_intent_id on the 3DS resubmit. Every figure is
			// recomputed from the package meta (rule 68).
			'purchase_package_id' => [ 'required' => false, 'sanitize_callback' => 'absint', 'default' => 0 ],
			'quantity'            => [ 'required' => false, 'sanitize_callback' => 'absint', 'default' => 0 ],
			'payment_method_id'   => [ 'required' => false, 'sanitize_callback' => 'sanitize_text_field', 'default' => '' ],
		];
	}

	public function create_appointment( \WP_REST_Request $request ) {
		// Honeypot — hidden .gg-booking-hp field forwarded as gg_check by the
		// appointment JS. Humans leave it empty; bots fill every input. Reject
		// with a generic 400 so scrapers can't distinguish spam-blocked from a
		// real failure (mirrors BookingsController).
		//
		// ⚠️ PRESENCE is checked as well as emptiness. Testing only the value
		// meant a bot that never loaded the page — POSTing straight at this
		// route after finding it in /wp-json/ — omitted the field entirely and
		// sailed through the trap, which is the shape most WordPress form spam
		// actually takes. The widget has rendered this input since 1.8.1 and
		// the JS forwards the key unconditionally (empty string when the node
		// is missing), so requiring it costs a real submission nothing.
		if ( ! $request->has_param( 'gg_check' ) ) {
			return new \WP_Error( 'gg_invalid_request', __( 'Invalid request.', 'gather-grove-booking' ), [ 'status' => 400 ] );
		}

		if ( '' !== trim( (string) $request->get_param( 'gg_check' ) ) ) {
			return new \WP_Error( 'gg_invalid_request', __( 'Invalid request.', 'gather-grove-booking' ), [ 'status' => 400 ] );
		}

		// Time-trap — a signed render-time stamp (see SubmissionStamp). A null
		// reading means "no signal", NOT "spam": a page cached before this
		// field shipped carries no stamp, and refusing those would break
		// booking for everyone holding a stale Varnish copy. Only a verified
		// stamp that is implausibly fresh is rejected.
		$elapsed = \GatherGrove\Booking\Utilities\SubmissionStamp::elapsed(
			(string) $request->get_param( 'gg_ts' )
		);
		if ( null !== $elapsed && $elapsed < \GatherGrove\Booking\Utilities\SubmissionStamp::MIN_SECONDS ) {
			return new \WP_Error( 'gg_invalid_request', __( 'Invalid request.', 'gather-grove-booking' ), [ 'status' => 400 ] );
		}

		// Per-IP flood guard (pairs with the honeypot). Generous threshold — a
		// real booker won't trip it; only automated floods do.
		if ( \GatherGrove\Booking\Utilities\RateLimiter::exceeded( 'appointment', 20, 300 ) ) {
			return new \WP_Error( 'gg_rate_limited', __( 'Too many requests. Please wait a moment and try again.', 'gather-grove-booking' ), [ 'status' => 429 ] );
		}

		$service_id     = (int) $request->get_param( 'service_id' );
		$slot_start_utc = (string) $request->get_param( 'slot_start_utc' );

		// The length the client chose (default when absent). It decides the
		// slot's end and the price; a length the service doesn't offer is
		// refused here, before anything is written.
		$duration_min = absint( $request->get_param( 'duration_min' ) );
		if ( $duration_min > 0 && null === \GatherGrove\Booking\Services\Slots\ServiceLengths::find( (int) $request->get_param( 'service_id' ), $duration_min ) ) {
			return new \WP_Error( 'gg_invalid_length', __( 'That length isn\'t offered for this service.', 'gather-grove-booking' ), [ 'status' => 400 ] );
		}
		$duration_arg = $duration_min > 0 ? $duration_min : null;
		$payment_method = sanitize_key( (string) ( $request->get_param( 'payment_method' ) ?? '' ) );
		$notes          = (string) ( $request->get_param( 'notes' ) ?? '' );
		$existing_pi_id = (string) ( $request->get_param( 'payment_intent_id' ) ?? '' );
		$guest_name     = sanitize_text_field( (string) ( $request->get_param( 'guest_name' ) ?? '' ) );
		$guest_email    = sanitize_email( (string) ( $request->get_param( 'guest_email' ) ?? '' ) );
		$guest_phone    = sanitize_text_field( (string) ( $request->get_param( 'guest_phone' ) ?? '' ) );

		if ( $service_id <= 0 || '' === $slot_start_utc ) {
			return new \WP_Error( 'gg_invalid_input', __( 'service_id and slot_start_utc are required.', 'gather-grove-booking' ), [ 'status' => 400 ] );
		}

		if ( 'ggrove_service' !== get_post_type( $service_id ) || 'publish' !== get_post_status( $service_id ) ) {
			return new \WP_Error( 'gg_service_not_found', __( 'Service not found.', 'gather-grove-booking' ), [ 'status' => 404 ] );
		}

		// Buying a session bundle needs the package service. Where it is
		// absent, refuse before the guest path below creates an account for a
		// request that can never succeed.
		$bundles_available = false;
		
		if ( 'purchase_package' === $payment_method && ! $bundles_available ) {
			return new \WP_Error( 'gg_invalid_payment_method', __( 'Unsupported payment method.', 'gather-grove-booking' ), [ 'status' => 400 ] );
		}

		// Resolve the client. Logged-in users map to their own client row;
		// guests are accepted only when the service opts in (Phase 2.2,
		// Decision 4.A), reusing the existing guest gg_client pattern (rule 77).
		$user_id = get_current_user_id();
		if ( $user_id > 0 ) {
			$client_id = ClientService::get_or_create( $user_id );
		} else {
			if ( ! get_post_meta( $service_id, 'gg_service_guest_allowed', true ) ) {
				return new \WP_Error( 'gg_login_required', __( 'Please log in to book this appointment.', 'gather-grove-booking' ), [ 'status' => 401 ] );
			}
			if ( '' === $guest_name || '' === $guest_email || ! is_email( $guest_email ) ) {
				return new \WP_Error( 'gg_guest_details_required', __( 'A valid name and email are required to book as a guest.', 'gather-grove-booking' ), [ 'status' => 400 ] );
			}
			// A guest can only pay by card or book a free slot (audit B5). The
			// email is unverified, so 'balance' would let anyone drain the
			// studio credit of whichever account owns that address.
			if ( 'balance' === $payment_method ) {
				return new \WP_Error( 'gg_balance_requires_login', __( 'Pay with balance requires a logged-in account.', 'gather-grove-booking' ), [ 'status' => 401 ] );
			}
			// A pack belongs to an account (Service Packs, #70) — guests never
			// see one and can never spend one.
			if ( 'package' === $payment_method ) {
				return new \WP_Error( 'gg_pass_login_required', __( 'Please log in to use your session pack.', 'gather-grove-booking' ), [ 'status' => 401 ] );
			}

			// #315: refusals that don't depend on WHO is booking run before a
			// guest account is created — a refused attempt leaves no user, no
			// client row and no welcome email. A new account has no phone on
			// file; the slot (and, for a bundle, the pack, amount, conflicts
			// and capacity) is the same for anyone.
			if ( ClientService::phone_required() && '' === trim( $guest_phone ) ) {
				return new \WP_Error( 'gg_phone_required', __( 'Please enter a phone number to book.', 'gather-grove-booking' ), [ 'status' => 400 ] );
			}
			$guest_slot = AppointmentBookingService::choose( $service_id, $slot_start_utc, $duration_arg, 0, absint( $request->get_param( 'provider_id' ) ) );
			if ( 'ok' !== ( $guest_slot['status'] ?? '' ) ) {
				return self::slot_error( $guest_slot );
			}
			if ( 'purchase_package' === $payment_method ) {
				
			}

			// A member's address is never resolved from a form (audit B6): a
			// returning guest row may book again, a claimed account logs in.
			if ( ClientService::email_belongs_to_member( $guest_email ) ) {
				return ClientService::login_required_for_existing_email_error();
			}

			$is_new_account = ! ClientService::email_has_account( $guest_email );

			// Buy-a-bundle as a guest (1.151.0): the bundle must land on an
			// account the buyer controls. A brand-new email gets the guest
			// account the single-appointment path creates and owns the bundle;
			// an EXISTING account is never credited from an unverified email —
			// the class rail's purchase-and-book posture (audit B6).
			//
			// #310: except the account THIS checkout created before its waiver
			// gate, resumed with the gate's sign token — otherwise a guest who
			// had to sign could never finish buying the bundle.
			$resumed_bundle_client = 0;
			if ( 'purchase_package' === $payment_method && ! $is_new_account ) {
				$resumed_bundle_client = ClientService::resumable_checkout_client(
					$guest_email,
					(string) $request->get_param( 'sign_token' )
				);
				if ( $resumed_bundle_client <= 0 ) {
					return ClientService::login_required_for_existing_email_error();
				}
			}

			$client_id      = $resumed_bundle_client > 0
				? $resumed_bundle_client
				: \GatherGrove\Booking\Services\ClientService::get_or_create_by_email( $guest_email, $guest_name, 'booking' );

			// A resumed bundle checkout acts as its account, as the first
			// attempt did (receipt keyed on the current user).
			if ( $resumed_bundle_client > 0 ) {
				$resumed_user_id = (int) $GLOBALS['wpdb']->get_var(
					$GLOBALS['wpdb']->prepare( 'SELECT user_id FROM %i WHERE id = %d', DbTables::clients(), $resumed_bundle_client )
				);
				if ( $resumed_user_id > 0 ) {
					wp_set_current_user( $resumed_user_id );
				}
			}

			// Mark a freshly-CREATED row as a guest so the Clients list badge
			// and the convert-on-login flow (rule 77) behave like class guests.
			// An existing account is never re-flagged from an unverified email
			// (audit B5) — that would demote a member to a guest.
			if ( $client_id > 0 && $is_new_account ) {
				global $wpdb;
				$wpdb->update( DbTables::clients(), [ 'is_guest' => 1 ], [ 'id' => $client_id ], [ '%d' ], [ '%d' ] );

				// Bundle buyer: act as the freshly created account for the rest
				// of the request so the purchase receipt (keyed on the current
				// user, NotificationService::on_package_purchased) reaches the
				// buyer — exactly what purchase_and_book does for a new guest.
				if ( 'purchase_package' === $payment_method ) {
					ClientService::mark_checkout_created( $client_id );
					$guest_user_id = (int) $wpdb->get_var(
						$wpdb->prepare( 'SELECT user_id FROM %i WHERE id = %d', DbTables::clients(), $client_id )
					);
					if ( $guest_user_id > 0 ) {
						wp_set_current_user( $guest_user_id );
					}
				}
			}
		}

		if ( $client_id <= 0 ) {
			return new \WP_Error( 'gg_client_resolve_failed', __( 'Could not resolve your client record.', 'gather-grove-booking' ), [ 'status' => 500 ] );
		}

		// Family Accounts (spec §3.2): resolve a household-member target for
		// logged-in payers. Guests have no household. Server-authoritative — never
		// trust the submitted id; silently fall back to self when gated
		// (own-your-data §5.5). Phase 2 (§4.2): a member appointment can be funded
		// by the member's OWN balance, or the payer's balance spent on the member
		// (gated below). Appointments have no packs (packs are class-bound), so
		// balance + card are the only funding sources.
		$actor_client_id      = $client_id;
		$book_for_client_id   = absint( $request->get_param( 'book_for_client_id' ) );
		$is_household_booking = false;
		$balance_client_id    = 0;
		if ( $user_id > 0
			&& $book_for_client_id > 0
			&& $book_for_client_id !== $client_id
			&& ClientService::household_enabled()
		) {
			if ( ! ClientService::can_manage( $client_id, $book_for_client_id ) ) {
				return new \WP_Error( 'gg_not_household_member', __( "You don't have permission to book for that person.", 'gather-grove-booking' ), [ 'status' => 403 ] );
			}
			$client_id            = $book_for_client_id;
			$is_household_booking = true;
		}

		// Phone gate (booking.require_phone) — the booker must have a number on
		// file so the studio can reach them about cancellations/changes. Mirrors
		// the class-booking gate: household proxy bookings are exempt (the member's
		// phone is managed on their record), and a booker with a number already
		// on file passes. The appointment form renders a required phone field.
		if ( ! $is_household_booking
			&& ClientService::phone_required()
			&& '' === trim( $guest_phone )
			&& ! ClientService::client_has_phone( $actor_client_id )
		) {
			return new \WP_Error( 'gg_phone_required', __( 'Please enter a phone number to book.', 'gather-grove-booking' ), [ 'status' => 400 ] );
		}
		ClientService::save_phone( $actor_client_id, $guest_phone );

		// Buy-a-bundle (1.151.0): its own charge-then-book rail — the amount is
		// the PACK's (unit × qty), not the service price, so none of the
		// price / promo / deposit resolution below applies.
		// Without session bundles on this site the method is refused cleanly.
		if ( 'purchase_package' === $payment_method ) {
			
			return new \WP_Error( 'gg_invalid_payment_method', __( 'Unsupported payment method.', 'gather-grove-booking' ), [ 'status' => 400 ] );
		}

		$price    = \GatherGrove\Booking\Services\Slots\ServiceLengths::price( $service_id, $duration_arg );
		$currency = (string) SettingsManager::get( 'general.currency', 'USD' );

		// 1.285.0 — sliding scale (rule 135): the client's amount for this
		// length, checked against the length's band, or its suggested amount.
		// Before the promo, so a code discounts what they chose; before the
		// deposit, so a deposit is a share of it.
		$sliding = $this->sliding_amount( $request, $service_id, $duration_arg );
		if ( is_wp_error( $sliding ) ) {
			return $sliding;
		}
		if ( null !== $sliding ) {
			$price = $sliding;
		}

		// Promo code (#181) — re-validated here against the service price.
		// The buyer (for per-client / new-clients-only gates) is the actor:
		// the logged-in payer's email, or the guest's typed one. A code that
		// fails validation is a hard 400 (unlike the class rail's silent
		// full-price fallback): the widget showed the customer a discounted
		// total, so charging full price silently would be the wrong surprise.
		$original_price = $price;
		$promo_id       = 0;
		$promo_result   = null;
		$buyer_email    = '';
		if ( $user_id > 0 ) {
			$payer_user  = wp_get_current_user();
			$buyer_email = ( $payer_user && $payer_user->user_email ) ? (string) $payer_user->user_email : '';
		} else {
			$buyer_email = $guest_email;
		}
		$promo_outcome = $this->resolve_promo( $request, $price, $buyer_email, $actor_client_id );
		if ( is_wp_error( $promo_outcome ) ) {
			return $promo_outcome;
		}
		if ( null !== $promo_outcome ) {
			$promo_id     = (int) $promo_outcome['promo_id'];
			$promo_result = $promo_outcome;
			$price        = (float) $promo_outcome['final_amount'];
			// Below the Stripe minimum → free (mirrors the class rail).
			if ( $price > 0 && $price < 0.50 ) {
				$price = 0.00;
			}
		}
		$is_promo_free = ( null !== $promo_result && $price <= 0 );

		// Whitelist payment methods. 3.C supports: 'free' (price=0 only),
		// 'balance', 'stripe'; Service Packs (#70) add 'package' (a session
		// off an owned service pack). 'comp' is admin-only (rule 52).
		$allowed = [ 'free', 'balance', 'stripe', 'package' ];
		if ( '' === $payment_method ) {
			$payment_method = $price <= 0 ? 'free' : 'stripe';
		}
		if ( ! in_array( $payment_method, $allowed, true ) ) {
			return new \WP_Error( 'gg_invalid_payment_method', __( 'Unsupported payment method.', 'gather-grove-booking' ), [ 'status' => 400 ] );
		}

		// price=0 → free is the only valid choice (never burn a pack session
		// on something that costs nothing).
		if ( $price <= 0 && 'free' !== $payment_method ) {
			$payment_method = 'free';
		}

		// …and the converse: 'free' is never a valid choice for a price that is
		// still owed. Before this the row landed pending/unpaid but holding the
		// slot; with promo-zeroed totals now legitimately routing through 'free',
		// the server decides what is free — never the client (rule 68).
		if ( $price > 0 && 'free' === $payment_method ) {
			return new \WP_Error( 'gg_invalid_payment_method', __( 'This appointment is not free.', 'gather-grove-booking' ), [ 'status' => 400 ] );
		}

		// Pay at the door (#254): a card is the only online way to pay a price,
		// and with no gateway connected there is no card step. Record it as
		// owed rather than refusing after the slot row already exists (the
		// old 503 left an unfunded pending row holding the slot).
		if ( 'stripe' === $payment_method && PayAtDoor::applies( (float) $price, null !== PaymentManager::get_active() ) ) {
			$payment_method = PayAtDoor::METHOD;
		}

		// Service-pack gate (#70). The pack must be the BOOKED client's own row
		// (v1: self only — a payer's pack is not spent on a household member),
		// live, and its package must list this service. BookingService re-runs
		// the same verification inside create_booking() as the backstop.
		
		// from the free build, where no pack can exist to redeem.
		$client_package_id = 0;
		$package_client_id = 0;
		if ( 'package' === $payment_method ) {
							return new \WP_Error( 'gg_invalid_payment_method', __( 'Unsupported payment method.', 'gather-grove-booking' ), [ 'status' => 400 ] );
			
			
		}

		// Balance owner gate (Phase 2, §4.2): only the actor's OWN balance may
		// fund a member's appointment. Default debit target is the booked client.
		// Then validate that target's balance early so we can return a clean
		// error before reserving the session. BookingService re-checks inside the
		// transaction.
		if ( 'balance' === $payment_method ) {
			$submitted_balance_owner = absint( $request->get_param( 'balance_client_id' ) );
			if ( $submitted_balance_owner > 0 && $submitted_balance_owner !== $client_id ) {
				if ( $is_household_booking && $submitted_balance_owner === $actor_client_id ) {
					$balance_client_id = $actor_client_id;
				} else {
					return new \WP_Error(
						'gg_balance_owner_invalid',
						__( "You can't use that account's balance for this booking.", 'gather-grove-booking' ),
						[ 'status' => 403 ]
					);
				}
			}

			$debit_target    = $balance_client_id > 0 ? $balance_client_id : $client_id;
			$balance         = BalanceService::get_balance( $debit_target );
			$allow_overdraft = (bool) get_post_meta( $service_id, 'gg_service_allow_balance_overdraft', true );
			if ( $balance < $price && ! $allow_overdraft ) {
				return new \WP_Error(
					'gg_balance_insufficient',
					sprintf(
						\GatherGrove\Booking\Utilities\LabelHelper::studio_is_name()
							? /* translators: %s: the studio's name (e.g. "Alana") */ __( 'Your credit balance with %s does not cover this appointment.', 'gather-grove-booking' )
							: /* translators: %s: the studio's word for itself, mid-sentence (e.g. "studio") */ __( 'Your %s credit balance does not cover this appointment.', 'gather-grove-booking' ),
						\GatherGrove\Booking\Utilities\LabelHelper::studio_in_sentence()
					),
					[ 'status' => 402 ]
				);
			}
		}

		// Resolve deposit split (rule 127 Stage 3.D). For free / balance paths
		// we always pay the full price — the deposit shortcut applies only to
		// the Stripe path so simple "pay with card" customers can put down
		// e.g. 25% upfront. has_deposit=true → charge_amount is the deposit
		// only and total_amount is stamped on the booking row.
		$deposit = DepositCalculator::for_service( $service_id, $price );

		$amount_paid    = 0.00;
		$payment_status = 'pending';
		$charge_amount  = $price; // What Stripe actually charges below.
		$total_amount   = null;   // Stamped on the booking when there's a balance owed.

		switch ( $payment_method ) {
			case 'free':
				$payment_status = 'free';
				$amount_paid    = 0.00;
				break;
			case 'package':
				// One session off the pack (#70): settled at insert, no card,
				// no deposit. BookingService deducts post-commit and cancel
				// restores. Revenue was recognised when the pack was bought.
				$payment_status = 'free';
				$amount_paid    = 0.00;
				$charge_amount  = 0.00;
				$total_amount   = null;
				break;
			case 'balance':
				// Balance always pays full — deposits don't apply (the
				// customer is using stored credit, no card on file to bill
				// later). If studios want partial-balance + remainder-owed,
				// that's a later iteration.
				$payment_status = 'paid';
				$amount_paid    = $price;
				break;
			case PayAtDoor::METHOD:
				// The full price is owed in person; deposits are a card-path
				// shortcut and don't apply. total_amount > amount_paid is the
				// "balance due" shape Mark Settled already settles.
				$payment_status = PayAtDoor::STATUS;
				$amount_paid    = 0.00;
				$charge_amount  = 0.00;
				$total_amount   = $price;
				break;
			case 'stripe':
				if ( $deposit['has_deposit'] ) {
					$charge_amount = $deposit['deposit_amount'];
					$total_amount  = $deposit['total_amount'];
					$amount_paid   = $charge_amount;
				} else {
					$amount_paid   = $price;
				}
				// If the caller already confirmed a PaymentIntent client-side,
				// mark settled; otherwise the booking lands pending and the
				// JS confirms the PI we create below. A caller-supplied PI id is
				// UNTRUSTED (this endpoint serves guests for guest-allowed
				// services), so verify it with Stripe before trusting it — a
				// crafted id must not settle an appointment for free. Require
				// succeeded, sufficient amount, matching currency, this service in
				// the intent metadata (create_payment_intent stamps gg_service_id
				// below), and no replay of an already-consumed PI. Fails closed.
				if ( '' !== $existing_pi_id ) {
					$verdict = \GatherGrove\Booking\Payments\PaymentIntentVerifier::verify(
						$existing_pi_id,
						(float) $charge_amount,
						(string) $currency,
						[
							'gg_service_id'  => (string) $service_id,
							'gg_object_type' => 'appointment',
						]
					);
					if ( ! $verdict['ok']
						|| \GatherGrove\Booking\Payments\PaymentIntentVerifier::already_consumed( $existing_pi_id, 0 )
					) {
						Logger::warning( 'Rejected appointment with unverifiable payment_intent_id', [
							'service_id'        => (int) $service_id,
							'payment_intent_id' => $existing_pi_id,
							'reason'            => $verdict['ok'] ? 'replayed' : $verdict['error'],
						] );
						return new \WP_Error(
							'gg_payment_unverified',
							__( 'We could not confirm your payment. Please try booking again.', 'gather-grove-booking' ),
							[ 'status' => 402 ]
						);
					}
					$payment_status = 'completed';
				} else {
					$payment_status = 'pending';
				}
				break;
		}

		$service_args = [
			'service_id'     => $service_id,
			'slot_start_utc' => $slot_start_utc,
			'duration_min'   => $duration_min,
			'provider_id'    => absint( $request->get_param( 'provider_id' ) ),
			'client_id'      => $client_id,
			// A promo that zeroes the total books like the class rail's
			// free-after-promo path (payment_method null → BookingService stamps
			// 'free'); a plain 'free' string would land the row pending because
			// the subject's own price is non-zero.
			'payment_method' => $is_promo_free ? null : $payment_method,
			'payment_status' => $payment_status,
			'amount_paid'    => $amount_paid,
			'total_amount'   => $total_amount,
			'currency'       => $currency,
			// Phase 2 (§4.2): payer funding a member's appointment from their own
			// balance. 0 = booked client pays from own balance. Gated above.
			'balance_client_id' => $balance_client_id ?: null,
			// Service Packs (#70): verified above; BookingService forces
			// booking_type/payment_method to 'package' and deducts post-commit
			// scoped to the verified owner (audit B2).
			'client_package_id' => $client_package_id ?: null,
			'package_client_id' => $package_client_id ?: null,
			'notes'          => $notes,
			'transaction_id' => '' !== $existing_pi_id ? $existing_pi_id : null,
			'stripe_payment_intent_id' => '' !== $existing_pi_id ? $existing_pi_id : null,
			// Pre-booking intake (spec §4.2): the entry uuid the widget's
			// intake step captured; verified in BookingService Step 2c-3.
			'intake_entry_uuid' => sanitize_text_field( (string) $request->get_param( 'intake_entry_uuid' ) ),
			// Inline form waivers (#308): redeemed in BookingService Step 2d.
			// Identity is fixed here because the guest's email is not a
			// BookingService arg on this rail.
			'waiver_entries'  => $request->get_param( 'waiver_entries' ),
			'waiver_agreements' => $request->get_param( 'waiver_agreements' ),
			'waiver_identity' => \GatherGrove\Booking\Services\WaiverService::entry_identity( $guest_email ),
		];

		$service = new AppointmentBookingService();
		$result  = $service->book( $service_args );

		$status = (string) ( $result['status'] ?? '' );

		// Surface BookingService's structured gate errors.
		if ( 'error' === $status ) {
			$code = (string) ( $result['error_code'] ?? 'gg_appointment_error' );
			$msg  = (string) ( $result['message']    ?? __( 'Booking failed.', 'gather-grove-booking' ) );
			$data = (array)  ( $result['data']       ?? [] );

			// Standardize gate error codes so the JS can route them.
			$status_code_map = [
				'membership_required'   => 403,
				'waiver_required'       => 403,
				'intake_required'       => 403,
				'enrollment_required'   => 403,
				'application_required'  => 403,
				'application_pending'   => 403,
				'application_declined'  => 403,
				'invalid_slot'          => 400,
				'invalid_length'        => 400,
				'invalid_provider'      => 400,
				'no_availability'       => 404,
				'duplicate_booking'     => 409,
				'capacity_full'         => 409,
				'session_create_failed' => 500,
				'slot_conflict'         => 409,
				'slot_busy'             => 409,
				'studio_closed'         => 409,
				'calendar_busy'         => 409,
				'too_soon'              => 409,
				'outside_window'        => 409,
				'daily_limit'           => 409,
				'client_limit'          => 409,
			];
			$http = $status_code_map[ $code ] ?? 400;

			// Waiver gate: mirror BookingsController's shape so the widget can
			// render the signing UI without a second request — `waivers` carries
			// title/content/version for display, `data` carries the gate payload
			// with the internal client_id swapped for the short-lived signing
			// credential (wp.org Round 7). Before this the appointment JS only
			// received bare waiver_ids, had no handler for the code, and showed
			// the refusal with nothing to sign — a logged-out booker on a
			// waiver-required service could never complete (#180).
			if ( 'waiver_required' === $code ) {
				return $this->waiver_required_error( $msg, $data );
			}

			// The intake gate carries internal type/post-id keys; swap them
			// for the form identity the widget's recovery flow needs (spec
			// §4.4 — reveal the intake step, replay with intake_entry_uuid).
			if ( 'intake_required' === $code ) {
				return \GatherGrove\Booking\Services\IntakeService::rest_intake_required_error(
					(string) ( $data['intake_type'] ?? '' ),
					(int) ( $data['intake_post_id'] ?? 0 ),
					$msg
				);
			}

			return new \WP_Error( 'gg_' . $code, $msg, array_merge( [ 'status' => $http ], $data ) );
		}

		// 'pending_approval' is a success shape (rule 125): the booking holds
		// its seat and its payment settles now; only the client's
		// confirmation waits for ApprovalService::approve(). It used to fall
		// through to the 500 below after the row and seat were written.
		if ( ! in_array( $status, [ 'confirmed', 'pending_approval', 'waitlisted' ], true ) ) {
			return new \WP_Error(
				'gg_appointment_unknown_status',
				__( 'Booking returned an unexpected status.', 'gather-grove-booking' ),
				[ 'status' => 500, 'returned_status' => $status ]
			);
		}

		$booking_id = (int) ( $result['booking_id'] ?? 0 );

		// Promo (#181): record the redemption + the discount ledger row against
		// the booking once nothing is left to confirm (free, pack, credit, pay
		// at the door, a verified intent). A card the browser still has to
		// confirm carries the code on its PaymentIntent instead, and the
		// payment_intent.succeeded webhook counts it (rule 67, 1.223.0).
		$is_booked     = in_array( $status, [ 'confirmed', 'pending_approval' ], true );
		$promo_on_card = 'stripe' === $payment_method && '' === $existing_pi_id && $charge_amount > 0;

		if ( $is_booked && $booking_id > 0 && ! $promo_on_card ) {
			$this->record_promo( $promo_id, $promo_result, $buyer_email, $actor_client_id, $client_id, $booking_id );
		}

		// Household: a parent/payer booked a dependent's appointment. Stamp the
		// payer's contact so the payment-confirmed hook sends them a purchaser
		// copy of the confirmation (the member account gets the standard one).
		// Appointments have no for_someone gift path — household is the only
		// "booked for someone else" case. Skipped when the payer IS the booked
		// member. The transient outlives a pending Stripe (3DS) confirmation.
		if ( $is_household_booking && $is_booked && $booking_id > 0 ) {
			$payer = wp_get_current_user();
			if ( $payer && $payer->exists() ) {
				global $wpdb;
				$member_email = (string) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT COALESCE( u.user_email, c.email ) FROM %i c"
						. " LEFT JOIN {$wpdb->users} u ON u.ID = c.user_id WHERE c.id = %d",
						DbTables::clients(),
						(int) $client_id
					)
				);
				if ( 0 !== strcasecmp( (string) $payer->user_email, (string) $member_email ) ) {
					set_transient(
						'gather_grove_gift_purchaser_' . $booking_id,
						[ 'email' => (string) $payer->user_email, 'name' => (string) $payer->display_name ],
						DAY_IN_SECONDS
					);
				}
			}
		}

		// Customer-facing confirmation code, derived from the booking's uuid
		// (rule 143) rather than the auto-increment id — "Reference #1" reads
		// as a placeholder to the first person who books. Empty string when
		// the row predates the uuid backfill; the JS falls back to the id.
		$booking_uuid = '';
		if ( $booking_id > 0 ) {
			global $wpdb;
			$booking_uuid = (string) $wpdb->get_var(
				$wpdb->prepare( 'SELECT uuid FROM %i WHERE id = %d', DbTables::bookings(), $booking_id )
			);
		}

		$response = [
			'status'        => $status,
			'booking_id'    => $booking_id,
			'reference'     => \GatherGrove\Booking\Utilities\Uuid::to_reference( $booking_uuid ),
			// Full uuid: the cancel route only admits a logged-out booker by uuid
			// (can_access_booking), so the widget needs it to release the seat
			// when the card confirm fails client-side.
			'booking_uuid'  => $booking_uuid,
			'message'       => self::booked_message( $status ),
			'requires_payment' => false,
		];

		if ( null !== $promo_result ) {
			$response['promo'] = [
				'promo_id'       => $promo_id,
				'label'          => (string) ( $promo_result['label'] ?? '' ),
				'discount'       => (float) ( $promo_result['discount'] ?? 0 ),
				'original_price' => $original_price,
				'final_price'    => $price,
			];
		}

		// Stripe path: if no existing PI was passed and we owe money, create
		// a PaymentIntent for the charge amount (deposit when configured,
		// else full price). Webhook settles the row when the customer
		// confirms.
		if ( 'stripe' === $payment_method && '' === $existing_pi_id && $charge_amount > 0 && $is_booked ) {
			$gateway = PaymentManager::get_active();
			if ( null === $gateway ) {
				return new \WP_Error(
					'gg_stripe_not_configured',
					__( 'Stripe is not configured. Choose a different payment method.', 'gather-grove-booking' ),
					[ 'status' => 503 ]
				);
			}

			$intent_result = $gateway->create_payment_intent(
				$charge_amount,
				$currency,
				array_merge(
					[
						'booking_id'      => (string) $booking_id,
						'gg_service_id'   => (string) $service_id,
						'gg_client_id'    => (string) $client_id,
						'gg_object_type'  => 'appointment',
						'gg_is_deposit'   => $deposit['has_deposit'] ? '1' : '0',
						'plugin'          => 'gather-grove-booking',
					],
					null !== $promo_result && ! empty( $promo_result['valid'] )
						? PromoCodeService::booking_intent_metadata( $promo_id, (float) ( $promo_result['discount'] ?? 0 ), $buyer_email, $actor_client_id )
						: []
				)
			);

			if ( ! $intent_result['success'] ) {
				// Refund this seat — booking is already in DB but unfunded.
				$booking_service = new \GatherGrove\Booking\Services\BookingService();
				$booking_service->cancel_booking( $booking_id, 'PaymentIntent creation failed' );

				Logger::error( 'AppointmentsController: payment_intent creation failed', [
					'booking_id' => $booking_id,
					'error'      => $intent_result['error'] ?? '',
				] );

				return new \WP_Error( 'gg_payment_intent_failed', __( 'Payment could not be initiated. Please try again.', 'gather-grove-booking' ), [ 'status' => 502 ] );
			}

			// Persist PI id on the booking for webhook reconciliation.
			global $wpdb;
			$wpdb->update(
				DbTables::bookings(),
				[
					'stripe_payment_intent_id' => $intent_result['payment_intent_id'],
					'transaction_id'           => $intent_result['payment_intent_id'],
				],
				[ 'id' => $booking_id ],
				[ '%s', '%s' ],
				[ '%d' ]
			);

			$response['requires_payment']   = true;
			$response['client_secret']      = $intent_result['client_secret'];
			$response['payment_intent_id']  = $intent_result['payment_intent_id'];
			$response['amount']             = $charge_amount;
			$response['currency']           = $currency;
			$response['is_deposit']         = $deposit['has_deposit'];
			$response['total_amount']       = $deposit['total_amount'];
			$response['balance_due']        = $deposit['balance_due'];
		}

		return rest_ensure_response( $response );
	}

	/**
	 * The REST error for a refused slot (AppointmentBookingService::choose()).
	 *
	 * @param array<string, mixed> $refused
	 */
	private static function slot_error( array $refused ): \WP_Error {
		$code = (string) ( $refused['error_code'] ?? 'invalid_slot' );
		$http = 'no_availability' === $code ? 404
			: ( in_array( $code, [ 'invalid_slot', 'invalid_length', 'invalid_provider', 'invalid_service', 'service_unavailable' ], true ) ? 400 : 409 );
		return new \WP_Error(
			'gg_' . $code,
			(string) ( $refused['message'] ?? __( 'The selected time is not available.', 'gather-grove-booking' ) ),
			[ 'status' => $http ]
		);
	}

	/**
	 * What the booker reads after a successful appointment request.
	 */
	private static function booked_message( string $status ): string {
		if ( 'waitlisted' === $status ) {
			return __( 'The slot is full — you have been added to the waitlist.', 'gather-grove-booking' );
		}
		if ( 'pending_approval' === $status ) {
			return __( 'Request received — this appointment needs to be approved. You\'ll get an email as soon as it\'s reviewed.', 'gather-grove-booking' );
		}
		return __( 'Appointment booked.', 'gather-grove-booking' );
	}

	/**
	 * The 403 the widget's signing flow understands: `waivers` carries
	 * title/content/version for display, `data` the gate payload with the
	 * internal client_id swapped for the short-lived signing credential.
	 *
	 * @param array $data BookingService gate payload: waiver_ids, class_id, client_id.
	 */
	private function waiver_required_error( string $msg, array $data ): \WP_Error {
		// #307 C: the SAME builder every other rail uses. This rail used to
		// assemble its own payload and so never carried the form fields — a
		// form waiver on an appointment silently fell back to the checkbox.
		return \GatherGrove\Booking\Services\WaiverService::rest_waiver_required_error(
			array_map( 'intval', (array) ( $data['waiver_ids'] ?? [] ) ),
			(int) ( $data['class_id'] ?? 0 ),
			(int) ( $data['client_id'] ?? 0 ),
			$msg,
			(array) ( $data['entry_refusals'] ?? [] )
		);
	}

	// -------------------------------------------------------------------
	// Buy-a-bundle (1.151.0): payment_method=purchase_package
	// -------------------------------------------------------------------

	/** @var callable|null Test seam standing in for paymentIntents->create() (rule 145). */
	private static $intent_creator = null;

	/** @var callable|null Test seam standing in for StripeGateway::refund(). */
	private static $refunder = null;

	/**
	 * Replaces the synchronous PaymentIntent create+confirm for tests. The
	 * callable receives the exact `paymentIntents->create()` args array and
	 * must return an object with `status`, `id` and `client_secret`. Pass
	 * null to restore. Mirrors PackagesController::set_intent_creator_for_testing().
	 */
	public static function set_intent_creator_for_testing( ?callable $creator ): void {
		self::$intent_creator = $creator;
	}

	/**
	 * Replaces the auto-refund call for tests. The callable receives the
	 * PaymentIntent id and must return StripeGateway::refund()'s shape
	 * (success, refund_id, amount, error). Pass null to restore.
	 */
	public static function set_refunder_for_testing( ?callable $refunder ): void {
		self::$refunder = $refunder;
	}

	private function create_bundle_intent( array $args ): object {
		if ( null !== self::$intent_creator ) {
			return ( self::$intent_creator )( $args );
		}
		$stripe = new \Stripe\StripeClient( (string) SettingsManager::get( 'payments.stripe_secret_key' ) );
		return $stripe->paymentIntents->create( $args );
	}

	private function refund_bundle_intent( string $payment_intent_id ): array {
		if ( null !== self::$refunder ) {
			return ( self::$refunder )( $payment_intent_id );
		}
		return ( new \GatherGrove\Booking\Payments\Gateways\StripeGateway() )->refund( $payment_intent_id, null, 'requested_by_customer' );
	}

	/** A pre-charge bundle refusal: 409, the reason, and "nothing was charged". */
	private static function bundle_refused_before_charge( string $code, string $reason ): \WP_Error {
		if ( '' === trim( $reason ) ) {
			$reason = __( 'That time cannot be booked.', 'gather-grove-booking' );
		}
		return new \WP_Error(
			'already_booked' === $code ? 'gg_already_booked' : 'gg_booking_refused',
			sprintf(
				/* translators: %s: why the time cannot be booked (a full sentence) */
				__( '%s Nothing was charged.', 'gather-grove-booking' ),
				$reason
			),
			[
				'status'             => 409,
				'booking_error_code' => $code,
			]
		);
	}

	/**
	 * The bundle was bought but the time was refused after the charge. The
	 * bundle is kept — active, purchase completed — and the buyer is told
	 * both halves. HTTP 200: money moved and something real was bought.
	 *
	 * Mail: the bundle's own receipt already went out from purchase_package()
	 * (gather_grove_package_purchased), and a refused booking sends nothing,
	 * so this is one purchase, one email (rule 157) — nothing is sent here.
	 *
	 * @param array<string, mixed> $booking_result book()'s refusal.
	 */
	private function bundle_only_response( int $client_package_id, int $package_id, int $quantity, float $amount, int $service_id, array $booking_result ): \WP_REST_Response {
		global $wpdb;

		$reason = trim( (string) ( $booking_result['message'] ?? '' ) );
		if ( '' === $reason ) {
			$reason = __( 'Booking could not be completed.', 'gather-grove-booking' );
		}

		$pack      = $wpdb->get_row( $wpdb->prepare( 'SELECT sessions_total, sessions_remaining FROM %i WHERE id = %d', DbTables::client_packages(), $client_package_id ) );
		$remaining = null === ( $pack->sessions_remaining ?? null ) ? null : (int) $pack->sessions_remaining;
		$name      = get_the_title( $package_id );
		$ready     = null === $remaining
			/* translators: %s: bundle name */
			? sprintf( __( 'Your %s is ready.', 'gather-grove-booking' ), $name )
			: sprintf(
				/* translators: 1: bundle name, 2: number of sessions on it */
				_n( 'Your %1$s is ready (%2$d session).', 'Your %1$s is ready (%2$d sessions).', $remaining, 'gather-grove-booking' ),
				$name,
				$remaining
			);

		Logger::warning( 'purchase_bundle_and_book: bundle kept, booking refused after payment (package_only).', [
			'package_id'        => $package_id,
			'service_id'        => $service_id,
			'client_package_id' => $client_package_id,
			'booking_error'     => $reason,
		] );

		return rest_ensure_response( [
			'status'             => 'package_only',
			'booking_id'         => 0,
			'requires_payment'   => false,
			'booking_error'      => $reason,
			'booking_error_code' => (string) ( $booking_result['error_code'] ?? '' ),
			'message'            => sprintf(
				/* translators: 1: "Your 3-Session Bundle is ready (3 sessions)." 2: why the time could not be booked (a full sentence) */
				__( '%1$s We couldn\'t book that time: %2$s Use it to book another time.', 'gather-grove-booking' ),
				$ready,
				$reason
			),
			'bundle'             => [
				'client_package_id'  => $client_package_id,
				'package_id'         => $package_id,
				'quantity'           => $quantity,
				'amount'             => $amount,
				'sessions_total'     => null === ( $pack->sessions_total ?? null ) ? null : (int) $pack->sessions_total,
				'sessions_remaining' => $remaining,
			],
		] );
	}

	/**
	 * Fulfilment genuinely failed after the charge settled (the bundle row
	 * could not be written, the booking threw — a refused time keeps the
	 * bundle instead, bundle_only_response()). Refund the intent, cancel the
	 * orphaned pack row, flip the purchase transaction to refunded so it
	 * drops out of revenue (audit D2-2), log the refund row, and answer with
	 * a clean error. Mirrors purchase_and_book()'s compensation.
	 */
	private function refund_bundle_after_failure( string $payment_intent_id, int $client_package_id, int $package_id, int $service_id, int $client_id, float $amount, string $error_message ): \WP_Error {
		global $wpdb;

		Logger::error( 'purchase_bundle_and_book: fulfillment failed after Stripe charge succeeded — auto-refunding.', [
			'package_id'        => $package_id,
			'service_id'        => $service_id,
			'payment_intent_id' => $payment_intent_id,
			'client_package_id' => $client_package_id,
			'error'             => $error_message,
		] );

		$refund = $this->refund_bundle_intent( $payment_intent_id );

		if ( $client_package_id > 0 ) {
			$wpdb->update(
				DbTables::client_packages(),
				[
					'status'              => 'cancelled',
					'cancelled_at'        => current_time( 'mysql', true ),
					'cancellation_reason' => 'Auto-refunded: ' . $error_message,
				],
				[ 'id' => $client_package_id ],
				[ '%s', '%s', '%s' ],
				[ '%d' ]
			);
		}

		if ( ! empty( $refund['success'] ) ) {
			$wpdb->query(
				$wpdb->prepare(
					'UPDATE %i' . " SET status = 'refunded' WHERE type = 'purchase' AND status = 'completed' AND stripe_id = %s",
					DbTables::transactions(),
					$payment_intent_id
				)
			);
			TransactionService::log(
				'refund',
				$client_id,
				-$amount,
				[
					'client_package_id' => $client_package_id ?: null,
					'package_id'        => $package_id,
					'stripe_id'         => (string) ( $refund['refund_id'] ?? '' ),
					'payment_method'    => 'stripe',
					'description'       => sprintf(
						/* translators: %s: fulfillment failure reason */
						__( 'Auto-refund (bundle purchase-and-book failed): %s', 'gather-grove-booking' ),
						$error_message
					),
				]
			);

			return new \WP_Error(
				'gg_fulfillment_failed',
				sprintf(
					/* translators: %s: specific failure reason */
					__( '%s Your card was not charged.', 'gather-grove-booking' ),
					$error_message
				),
				[ 'status' => 409 ]
			);
		}

		Logger::error( 'purchase_bundle_and_book: AUTO-REFUND FAILED — manual intervention required.', [
			'payment_intent_id' => $payment_intent_id,
			'client_package_id' => $client_package_id,
			'amount'            => $amount,
			'refund_error'      => (string) ( $refund['error'] ?? '' ),
		] );

		return new \WP_Error(
			'gg_fulfillment_refund_failed',
			sprintf( /* translators: %s: the studio with its determiner (e.g. "the studio"), or its name alone when the studio is a name (e.g. "Alana") */ __( 'Your booking could not be completed and the automatic refund failed. Please contact %s to resolve this — your payment details have been logged.', 'gather-grove-booking' ), \GatherGrove\Booking\Utilities\LabelHelper::studio_ref( 'the' ) ),
			[ 'status' => 500 ]
		);
	}

	/**
	 * The sliding-scale amount for this request (1.285.0, rule 135): the
	 * client's `chosen_amount` when given and inside the length's band, the
	 * length's suggested amount when not given, null when the service isn't on
	 * a sliding scale (the caller keeps the length's price). A refused amount
	 * answers 400 with the class rail's codes and wording.
	 *
	 * @return float|\WP_Error|null
	 */
	private function sliding_amount( \WP_REST_Request $request, int $service_id, ?int $minutes ) {
		if ( ! \GatherGrove\Booking\Utilities\ServicePrice::is_sliding( $service_id ) ) {
			return null;
		}

		$raw    = $request->get_param( 'chosen_amount' );
		$chosen = ( null !== $raw && '' !== trim( (string) $raw ) && is_numeric( $raw ) ) ? (float) $raw : null;

		if ( null !== $chosen ) {
			$refusal = \GatherGrove\Booking\Utilities\ServicePrice::refusal( $service_id, $minutes, $chosen );
			if ( null !== $refusal ) {
				return new \WP_Error( $refusal['code'], $refusal['message'], [ 'status' => 400 ] );
			}
		}

		return \GatherGrove\Booking\Utilities\ServicePrice::amount( $service_id, $minutes, $chosen );
	}

	/**
	 * Resolves the request's promo (if any) against the SERVICE price.
	 *
	 * Accepts promo_id (what /promo/validate returned) or promo_code (typed);
	 * the id wins when both are present. Returns null when no promo was sent,
	 * a WP_Error (400) when one was sent but does not validate, else the
	 * PromoCodeService::validate() result (valid, promo_id, discount,
	 * final_amount, label, …).
	 *
	 * @return array|\WP_Error|null
	 */
	private function resolve_promo( \WP_REST_Request $request, float $price, string $buyer_email, int $buyer_client_id ) {
		$promo_id   = absint( $request->get_param( 'promo_id' ) );
		$promo_code = trim( (string) ( $request->get_param( 'promo_code' ) ?? '' ) );

		if ( $promo_id <= 0 && '' === $promo_code ) {
			return null;
		}

		$invalid = new \WP_Error(
			'gg_invalid_promo',
			__( 'That promo code is not valid for this appointment.', 'gather-grove-booking' ),
			[ 'status' => 400 ]
		);

		if ( $price <= 0 ) {
			// Nothing to discount — a code on a free service is meaningless.
			return $invalid;
		}

		$code = $promo_code;
		if ( $promo_id > 0 ) {
			$promo = PromoCode::find_by_id( $promo_id );
			if ( null === $promo ) {
				return $invalid;
			}
			$code = (string) $promo->code;
		}

		$result = PromoCodeService::validate(
			$code,
			PromoCodeService::CONTEXT_APPOINTMENTS,
			$price,
			0,
			$buyer_email,
			$buyer_client_id
		);

		if ( empty( $result['valid'] ) ) {
			return new \WP_Error(
				'gg_invalid_promo',
				(string) ( $result['message'] ?? $invalid->get_error_message() ),
				[ 'status' => 400 ]
			);
		}

		return $result;
	}

	/**
	 * Records a validated promo against the booking: the redemption row (per-
	 * client limits + uses_count) and the negative promo_discount transaction
	 * the Reports promo panel reads. Mirrors
	 * BookingsController::apply_promo_after_settle() for the single-code case.
	 */
	private function record_promo( int $promo_id, ?array $promo_result, string $buyer_email, int $buyer_client_id, int $client_id, int $booking_id ): void {
		if ( $promo_id <= 0 || ! $promo_result || empty( $promo_result['valid'] ) ) {
			return;
		}

		PromoCodeService::record_booking_promo(
			$booking_id,
			$client_id,
			$promo_id,
			(float) ( $promo_result['discount'] ?? 0 ),
			$buyer_email,
			$buyer_client_id
		);
	}
}
