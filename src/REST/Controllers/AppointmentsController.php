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
use GatherGrove\Booking\Services\AppointmentBookingService;
use GatherGrove\Booking\Services\AvailabilityService;
use GatherGrove\Booking\Services\BalanceService;
use GatherGrove\Booking\Services\ClientService;
use GatherGrove\Booking\Services\DepositCalculator;
use GatherGrove\Booking\Services\FundingSourceService;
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

		$slots = AvailabilityService::generate_slots( $service_id, $start_utc, $end_utc );
		$slots = AvailabilityService::filter_against_sessions( $slots, $service_id );

		$time_format = (string) get_option( 'time_format', 'g:i a' );
		$now_utc     = new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );

		$response = [];
		foreach ( $slots as $slot ) {
			$start = new \DateTimeImmutable( $slot['start_utc'], new \DateTimeZone( 'UTC' ) );

			// Hide past slots so a public viewer never sees a "book at 9am"
			// option that's already happened. Admin tester intentionally
			// shows the same set without the filter.
			if ( $start < $now_utc ) {
				continue;
			}

			$end = new \DateTimeImmutable( $slot['end_utc'], new \DateTimeZone( 'UTC' ) );

			$response[] = [
				'start_utc'     => $slot['start_utc'],
				'end_utc'       => $slot['end_utc'],
				'start_label'   => wp_date( $time_format, $start->getTimestamp(), $site_tz ),
				'end_label'     => wp_date( $time_format, $end->getTimestamp(),   $site_tz ),
				'capacity'      => (int) $slot['capacity'],
				'seats_taken'   => (int) ( $slot['seats_taken'] ?? 0 ),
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

		$price       = (float) get_post_meta( $service_id, 'gg_service_price', true );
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
			$client_id = \GatherGrove\Booking\Services\ClientService::get_or_create_by_email( $guest_email, $guest_name, 'booking' );

			// Mark the freshly-resolved row as a guest so the Clients list badge
			// and the convert-on-login flow (rule 77) behave like class guests.
			if ( $client_id > 0 ) {
				global $wpdb;
				$wpdb->update( DbTables::clients(), [ 'is_guest' => 1 ], [ 'id' => $client_id ], [ '%d' ], [ '%d' ] );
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

		$price    = (float) get_post_meta( $service_id, 'gg_service_price', true );
		$currency = (string) SettingsManager::get( 'general.currency', 'USD' );

		// Whitelist payment methods. 3.C supports: 'free' (price=0 only),
		// 'balance', 'stripe'. 'comp' is admin-only (rule 52). Deposits land
		// in 3.D.
		$allowed = [ 'free', 'balance', 'stripe' ];
		if ( '' === $payment_method ) {
			$payment_method = $price <= 0 ? 'free' : 'stripe';
		}
		if ( ! in_array( $payment_method, $allowed, true ) ) {
			return new \WP_Error( 'gg_invalid_payment_method', __( 'Unsupported payment method.', 'gather-grove-booking' ), [ 'status' => 400 ] );
		}

		// price=0 → free is the only valid choice.
		if ( $price <= 0 && 'free' !== $payment_method ) {
			$payment_method = 'free';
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
					__( 'Your studio credit balance does not cover this appointment.', 'gather-grove-booking' ),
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
			case 'balance':
				// Balance always pays full — deposits don't apply (the
				// customer is using stored credit, no card on file to bill
				// later). If studios want partial-balance + remainder-owed,
				// that's a later iteration.
				$payment_status = 'paid';
				$amount_paid    = $price;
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
			'client_id'      => $client_id,
			'payment_method' => $payment_method,
			'payment_status' => $payment_status,
			'amount_paid'    => $amount_paid,
			'total_amount'   => $total_amount,
			'currency'       => $currency,
			// Phase 2 (§4.2): payer funding a member's appointment from their own
			// balance. 0 = booked client pays from own balance. Gated above.
			'balance_client_id' => $balance_client_id ?: null,
			'notes'          => $notes,
			'transaction_id' => '' !== $existing_pi_id ? $existing_pi_id : null,
			'stripe_payment_intent_id' => '' !== $existing_pi_id ? $existing_pi_id : null,
			// Pre-booking intake (spec §4.2): the entry uuid the widget's
			// intake step captured; verified in BookingService Step 2c-3.
			'intake_entry_uuid' => sanitize_text_field( (string) $request->get_param( 'intake_entry_uuid' ) ),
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
				'no_availability'       => 404,
				'duplicate_booking'     => 409,
				'capacity_full'         => 409,
				'session_create_failed' => 500,
			];
			$http = $status_code_map[ $code ] ?? 400;

			// The waiver gate carries an internal client_id; swap it for the
			// short-lived signing credential before it reaches the browser
			// (wp.org Round 7). Every other gate passes through untouched.
			if ( 'waiver_required' === $code ) {
				$data = \GatherGrove\Booking\Services\WaiverService::attach_sign_token( $data );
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

		if ( ! in_array( $status, [ 'confirmed', 'waitlisted' ], true ) ) {
			return new \WP_Error(
				'gg_appointment_unknown_status',
				__( 'Booking returned an unexpected status.', 'gather-grove-booking' ),
				[ 'status' => 500, 'returned_status' => $status ]
			);
		}

		$booking_id = (int) ( $result['booking_id'] ?? 0 );

		// Household: a parent/payer booked a dependent's appointment. Stamp the
		// payer's contact so the payment-confirmed hook sends them a purchaser
		// copy of the confirmation (the member account gets the standard one).
		// Appointments have no for_someone gift path — household is the only
		// "booked for someone else" case. Skipped when the payer IS the booked
		// member. The transient outlives a pending Stripe (3DS) confirmation.
		if ( $is_household_booking && 'confirmed' === $status && $booking_id > 0 ) {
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
			'message'       => 'waitlisted' === $status
				? __( 'The slot is full — you have been added to the waitlist.', 'gather-grove-booking' )
				: __( 'Appointment booked.', 'gather-grove-booking' ),
			'requires_payment' => false,
		];

		// Stripe path: if no existing PI was passed and we owe money, create
		// a PaymentIntent for the charge amount (deposit when configured,
		// else full price). Webhook settles the row when the customer
		// confirms.
		if ( 'stripe' === $payment_method && '' === $existing_pi_id && $charge_amount > 0 && 'confirmed' === $status ) {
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
				[
					'booking_id'      => (string) $booking_id,
					'gg_service_id'   => (string) $service_id,
					'gg_client_id'    => (string) $client_id,
					'gg_object_type'  => 'appointment',
					'gg_is_deposit'   => $deposit['has_deposit'] ? '1' : '0',
					'plugin'          => 'gather-grove-booking',
				]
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
}
