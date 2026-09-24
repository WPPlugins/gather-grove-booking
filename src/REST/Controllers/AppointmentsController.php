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
			if ( 'purchase_package' === $payment_method && ! $is_new_account ) {
				return ClientService::login_required_for_existing_email_error();
			}

			$client_id      = \GatherGrove\Booking\Services\ClientService::get_or_create_by_email( $guest_email, $guest_name, 'booking' );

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
		if ( 'purchase_package' === $payment_method ) {
			return $this->purchase_bundle_and_book( $request, $service_id, $slot_start_utc, $client_id, $is_household_booking, $notes );
		}

		$price    = (float) get_post_meta( $service_id, 'gg_service_price', true );
		$currency = (string) SettingsManager::get( 'general.currency', 'USD' );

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
				'slot_conflict'         => 409,
				'slot_busy'             => 409,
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

		if ( ! in_array( $status, [ 'confirmed', 'waitlisted' ], true ) ) {
			return new \WP_Error(
				'gg_appointment_unknown_status',
				__( 'Booking returned an unexpected status.', 'gather-grove-booking' ),
				[ 'status' => 500, 'returned_status' => $status ]
			);
		}

		$booking_id = (int) ( $result['booking_id'] ?? 0 );

		// Promo (#181): record the redemption + the discount ledger row against
		// the booking — at the same point the class rail does (when the booking
		// exists and the charge is about to be minted). If the PaymentIntent
		// below fails, cancel_booking() releases it again (pending-cancel rule).
		if ( 'confirmed' === $status && $booking_id > 0 ) {
			$this->record_promo( $promo_id, $promo_result, $buyer_email, $actor_client_id, $client_id, $booking_id );
		}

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
			// Full uuid: the cancel route only admits a logged-out booker by uuid
			// (can_access_booking), so the widget needs it to release the seat
			// when the card confirm fails client-side.
			'booking_uuid'  => $booking_uuid,
			'message'       => 'waitlisted' === $status
				? __( 'The slot is full — you have been added to the waitlist.', 'gather-grove-booking' )
				: __( 'Appointment booked.', 'gather-grove-booking' ),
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

	/**
	 * The 403 the widget's signing flow understands: `waivers` carries
	 * title/content/version for display, `data` the gate payload with the
	 * internal client_id swapped for the short-lived signing credential.
	 *
	 * @param array $data BookingService gate payload: waiver_ids, class_id, client_id.
	 */
	private function waiver_required_error( string $msg, array $data ): \WP_Error {
		$waivers_for_display = [];
		foreach ( (array) ( $data['waiver_ids'] ?? [] ) as $wid ) {
			$waiver = \GatherGrove\Booking\Services\WaiverService::get_waiver_for_display( (int) $wid );
			if ( null !== $waiver ) {
				$waivers_for_display[] = $waiver;
			}
		}

		return new \WP_Error(
			'gg_waiver_required',
			$msg,
			[
				'status'  => 403,
				'waivers' => $waivers_for_display,
				'data'    => \GatherGrove\Booking\Services\WaiverService::attach_sign_token( $data ),
			]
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

	/**
	 * Buys a service pack and books this slot from it in ONE card charge —
	 * the appointment twin of PackagesController::purchase_and_book().
	 *
	 * Order of operations (every refusal before the charge costs nothing):
	 *   1. package published, service_pack, covers this service; quantity
	 *      clamped (400 outside min..max; fixed packs → 1); amount = unit × qty.
	 *   2. slot pre-validated, waiver gate, service intake gate — the same
	 *      gates BookingService would raise AFTER the money moved.
	 *   3. PaymentIntent created + confirmed synchronously with the submitted
	 *      PaymentMethod (`requires_action` → client_secret back to the widget
	 *      for handleCardAction; it re-POSTs with payment_intent_id, verified
	 *      against the intent's metadata + amount and refused if a pack already
	 *      consumed it).
	 *   4. on `succeeded`: purchase_package(…, qty) → AppointmentBookingService
	 *      ::book() with payment_method=package. A booking failure after the
	 *      charge refunds the intent, cancels the pack row and flips the
	 *      purchase transaction to refunded (mirrors purchase_and_book).
	 *
	 * Promo codes are refused on this method: the appointment promo context
	 * discounts the SERVICE price, a pack promo the PACK total, and the widget
	 * has no way to show which one a code would mean here. Self only —
	 * a household-member booking cannot buy a bundle (packs are self-only).
	 *
	 * @param \WP_REST_Request $request
	 * @param int              $service_id
	 * @param string           $slot_start_utc
	 * @param int              $client_id            The booked client — owns the bundle.
	 * @param bool             $is_household_booking
	 * @param string           $notes
	 */
	private function purchase_bundle_and_book( \WP_REST_Request $request, int $service_id, string $slot_start_utc, int $client_id, bool $is_household_booking, string $notes ): \WP_REST_Response|\WP_Error {
		global $wpdb;

					return new \WP_Error( 'gg_invalid_payment_method', __( 'Unsupported payment method.', 'gather-grove-booking' ), [ 'status' => 400 ] );
		
		if ( $is_household_booking ) {
			return new \WP_Error( 'gg_package_owner_invalid', __( 'Session bundles can only be bought for your own appointments.', 'gather-grove-booking' ), [ 'status' => 400 ] );
		}

		$package_id        = absint( $request->get_param( 'purchase_package_id' ) );
		$payment_method_id = sanitize_text_field( (string) ( $request->get_param( 'payment_method_id' ) ?? '' ) );
		$payment_intent_id = sanitize_text_field( (string) ( $request->get_param( 'payment_intent_id' ) ?? '' ) );
		$intake_entry_uuid = sanitize_text_field( (string) $request->get_param( 'intake_entry_uuid' ) );

		if ( $package_id <= 0 ) {
			return new \WP_Error( 'gg_package_required', __( 'Please choose a session bundle to buy.', 'gather-grove-booking' ), [ 'status' => 400 ] );
		}
		if ( '' === $payment_method_id && '' === $payment_intent_id ) {
			return new \WP_Error( 'gg_payment_method_required', __( 'Please enter your card details to buy a bundle.', 'gather-grove-booking' ), [ 'status' => 400 ] );
		}
		if ( absint( $request->get_param( 'promo_id' ) ) > 0 || '' !== trim( (string) $request->get_param( 'promo_code' ) ) ) {
			return new \WP_Error( 'gg_promo_not_combinable', __( 'Promo codes cannot be combined with a session bundle purchase.', 'gather-grove-booking' ), [ 'status' => 400 ] );
		}

		if ( 'ggrove_package' !== get_post_type( $package_id ) || 'publish' !== get_post_status( $package_id ) ) {
			return new \WP_Error( 'gg_package_not_found', __( 'That session bundle is no longer available.', 'gather-grove-booking' ), [ 'status' => 404 ] );
		}
		if ( ! PackageService::package_applies_to_service( $package_id, $service_id ) || PackageService::is_access_only( $package_id ) ) {
			return new \WP_Error( 'gg_package_not_valid_for_service', __( 'That bundle cannot be used for this appointment.', 'gather-grove-booking' ), [ 'status' => 400 ] );
		}

		$quantity = PackageService::resolve_purchase_quantity( $package_id, absint( $request->get_param( 'quantity' ) ) );
		if ( is_wp_error( $quantity ) ) {
			return $quantity;
		}
		$unit_price = (float) get_post_meta( $package_id, 'gg_package_price', true );
		$amount     = PackageService::purchase_amount( $unit_price, $quantity );
		if ( $amount < 0.50 ) {
			return new \WP_Error( 'gg_amount_too_small', __( 'This bundle is below the minimum card charge amount.', 'gather-grove-booking' ), [ 'status' => 400 ] );
		}

		// Slot pre-validation — an invalid / unavailable slot must never
		// reach the card. BookingService re-checks capacity inside its
		// transaction; that race is what the post-charge refund covers.
		$slot = AppointmentBookingService::validate_slot( $service_id, $slot_start_utc );
		if ( 'ok' !== ( $slot['status'] ?? '' ) ) {
			$slot_code = (string) ( $slot['error_code'] ?? 'invalid_slot' );
			return new \WP_Error(
				'gg_' . $slot_code,
				(string) ( $slot['message'] ?? __( 'The selected time is not available.', 'gather-grove-booking' ) ),
				[ 'status' => 'no_availability' === $slot_code ? 404 : 400 ]
			);
		}

		// Provider / room / buffer pre-check (#256) — a slot the provider can't
		// take must not reach the card either. book() re-checks under its lock.
		$conflict = \GatherGrove\Booking\Services\AppointmentConflicts::conflict_message(
			$service_id,
			$slot_start_utc,
			(string) ( $slot['resolved']['end_utc'] ?? '' )
		);
		if ( '' !== $conflict ) {
			return new \WP_Error( 'gg_slot_conflict', $conflict, [ 'status' => 409 ] );
		}

		// Capacity pre-check — a slot that is already full must not reach the
		// card. A bundle is never waitlisted (nothing to redeem the pack on),
		// so the customer gets the plain 409 the class rail gives. The
		// SELECT … FOR UPDATE inside BookingService still decides the race.
		$existing_session = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT capacity, seats_taken, status FROM %i WHERE service_id = %d AND start_datetime = %s LIMIT 1',
				DbTables::sessions(),
				$service_id,
				$slot_start_utc
			)
		);
		if ( $existing_session && ( 'scheduled' !== (string) $existing_session->status || (int) $existing_session->seats_taken >= (int) $existing_session->capacity ) ) {
			return new \WP_Error( 'gg_capacity_full', __( 'That time was just taken. Please choose another slot.', 'gather-grove-booking' ), [ 'status' => 409 ] );
		}

		// Waiver gate — BEFORE the charge, so a missing signature is a plain
		// 403 the widget's signing flow handles, not a charge + auto-refund.
		// Same rule BookingService step 2d applies: a guest row under the
		// 'pending' policy is not gated (the booking is flagged instead).
		$guest_pending = 'pending' === (string) SettingsManager::get( 'booking.guest_waiver_mode', 'require' )
			&& 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT is_guest FROM %i WHERE id = %d', DbTables::clients(), $client_id ) );
		if ( ! $guest_pending ) {
			$unsigned = [];
			foreach ( \GatherGrove\Booking\Services\WaiverService::get_required_waiver_ids_for( $service_id, 'gg_service_required_waiver' ) as $wid ) {
				if ( ! \GatherGrove\Booking\Services\WaiverService::has_valid_signature( $client_id, $wid ) ) {
					$unsigned[] = $wid;
				}
			}
			if ( ! empty( $unsigned ) ) {
				return $this->waiver_required_error(
					__( 'Please review and sign the required waiver(s) before booking.', 'gather-grove-booking' ),
					[ 'waiver_ids' => $unsigned, 'class_id' => $service_id, 'client_id' => $client_id ]
				);
			}
		}

		// Service intake gate — pre-charge for the same reason.
		$intake = \GatherGrove\Booking\Services\IntakeService::resolve(
			\GatherGrove\Booking\Services\IntakeService::TYPE_SERVICE,
			$service_id,
			$intake_entry_uuid,
			\GatherGrove\Booking\Services\ApplicationGateService::identity_for_client( $client_id )
		);
		if ( 'pass' !== ( $intake['status'] ?? '' ) ) {
			return \GatherGrove\Booking\Services\IntakeService::rest_intake_required_error(
				\GatherGrove\Booking\Services\IntakeService::TYPE_SERVICE,
				$service_id,
				(string) ( $intake['reason'] ?? '' )
			);
		}

		$currency        = strtolower( (string) SettingsManager::get( 'general.currency', 'usd' ) );
		$intent_metadata = [
			'plugin'         => 'gather-grove-booking',
			'gg_object_type' => 'appointment_bundle',
			'gg_package_id'  => (string) $package_id,
			'gg_quantity'    => (string) $quantity,
			'gg_service_id'  => (string) $service_id,
			'gg_client_id'   => (string) $client_id,
		];

		try {
			if ( '' !== $payment_intent_id ) {
				// 3DS resubmit. The id is client-supplied: it must have
				// succeeded for THIS package + quantity + service + client, for
				// at least the recomputed amount, in the site's currency — and
				// must not already have bought a pack.
				$verdict = \GatherGrove\Booking\Payments\PaymentIntentVerifier::verify( $payment_intent_id, $amount, $currency, $intent_metadata );
				if ( ! $verdict['ok'] ) {
					return new \WP_Error( 'gg_payment_unverified', __( 'We could not verify that payment. Please try again.', 'gather-grove-booking' ), [ 'status' => 402, 'reason' => $verdict['error'] ] );
				}
				$consumed = (int) $wpdb->get_var(
					$wpdb->prepare( 'SELECT id FROM %i WHERE transaction_id = %s LIMIT 1', DbTables::client_packages(), $payment_intent_id )
				);
				if ( $consumed > 0 ) {
					return new \WP_Error( 'gg_payment_intent_consumed', __( 'That payment has already been used.', 'gather-grove-booking' ), [ 'status' => 409 ] );
				}
				$intent = (object) [ 'id' => $payment_intent_id, 'status' => 'succeeded' ];
			} else {
				$intent = $this->create_bundle_intent( [
					'amount'              => (int) round( $amount * 100 ),
					'currency'            => $currency,
					'payment_method'      => $payment_method_id,
					'confirmation_method' => 'manual',
					'confirm'             => true,
					'return_url'          => home_url(),
					'metadata'            => $intent_metadata,
				] );
			}

			if ( 'requires_action' === $intent->status ) {
				return rest_ensure_response( [
					'status'              => 'requires_action',
					'client_secret'       => $intent->client_secret,
					'payment_intent_id'   => $intent->id,
					'purchase_package_id' => $package_id,
					'quantity'            => $quantity,
				] );
			}

			if ( 'succeeded' !== $intent->status ) {
				return new \WP_Error( 'gg_payment_failed', __( 'Payment could not be completed.', 'gather-grove-booking' ), [ 'status' => 402 ] );
			}
		} catch ( \Stripe\Exception\CardException $e ) {
			return new \WP_Error( 'gg_card_error', $e->getMessage(), [ 'status' => 402 ] );
		} catch ( \Throwable $e ) {
			Logger::error( 'Appointment bundle purchase failed', [ 'package_id' => $package_id, 'service_id' => $service_id, 'error' => $e->getMessage() ] );
			return new \WP_Error( 'gg_server_error', __( 'Something went wrong.', 'gather-grove-booking' ), [ 'status' => 500 ] );
		}

		// Stripe charged the card. From here on any failure must leave the
		// buyer made whole: refund, cancel the pack row, flip the ledger.
		$client_package_id = 0;
		try {
			$client_package_id = PackageService::purchase_package( $package_id, $client_id, (string) $intent->id, $amount, [], $quantity );

			$result = ( new AppointmentBookingService() )->book( [
				'service_id'        => $service_id,
				'slot_start_utc'    => $slot_start_utc,
				'client_id'         => $client_id,
				'payment_method'    => 'package',
				'payment_status'    => 'free',
				'amount_paid'       => 0.00,
				'total_amount'      => null,
				'currency'          => (string) SettingsManager::get( 'general.currency', 'USD' ),
				'client_package_id' => $client_package_id,
				'package_client_id' => $client_id,
				'notes'             => $notes,
				'intake_entry_uuid' => $intake_entry_uuid,
			] );

			$status = (string) ( $result['status'] ?? '' );
			if ( 'waitlisted' === $status ) {
				// The seat went while the card was processing. A waitlist
				// place is not what was bought — drop it and refund.
				$waitlist_id = (int) ( $result['data']['waitlist_id'] ?? 0 );
				if ( $waitlist_id > 0 ) {
					$wpdb->delete( DbTables::waitlist(), [ 'id' => $waitlist_id ], [ '%d' ] );
				}
				throw new \RuntimeException( __( 'That time was just taken. Please choose another slot.', 'gather-grove-booking' ) );
			}
			if ( 'confirmed' !== $status ) {
				throw new \RuntimeException(
					(string) ( $result['message'] ?? __( 'Booking could not be completed.', 'gather-grove-booking' ) )
				);
			}
			$booking_id = (int) ( $result['booking_id'] ?? 0 );
		} catch ( \Throwable $fulfillment_error ) {
			return $this->refund_bundle_after_failure( (string) $intent->id, $client_package_id, $package_id, $service_id, $client_id, $amount, $fulfillment_error->getMessage() );
		}

		$pack         = $wpdb->get_row( $wpdb->prepare( 'SELECT sessions_total, sessions_remaining FROM %i WHERE id = %d', DbTables::client_packages(), $client_package_id ) );
		$booking_uuid = $booking_id > 0
			? (string) $wpdb->get_var( $wpdb->prepare( 'SELECT uuid FROM %i WHERE id = %d', DbTables::bookings(), $booking_id ) )
			: '';

		return rest_ensure_response( [
			'status'           => 'confirmed',
			'booking_id'       => $booking_id,
			'reference'        => \GatherGrove\Booking\Utilities\Uuid::to_reference( $booking_uuid ),
			'message'          => __( 'Appointment booked.', 'gather-grove-booking' ),
			'requires_payment' => false,
			'bundle'           => [
				'client_package_id'  => $client_package_id,
				'package_id'         => $package_id,
				'quantity'           => $quantity,
				'amount'             => $amount,
				'sessions_total'     => null === ( $pack->sessions_total ?? null ) ? null : (int) $pack->sessions_total,
				'sessions_remaining' => null === ( $pack->sessions_remaining ?? null ) ? null : (int) $pack->sessions_remaining,
			],
		] );
	}

	/**
	 * Fulfilment failed after the charge settled (most commonly the slot was
	 * taken while Stripe processed the card). Refund the intent, cancel the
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

		PromoCodeService::apply( $promo_id, [
			'email'      => $buyer_email,
			'client_id'  => $buyer_client_id,
			'booking_id' => $booking_id,
		] );

		$promo_obj = PromoCode::find_by_id( $promo_id );
		TransactionService::log(
			'promo_discount',
			$client_id,
			-(float) ( $promo_result['discount'] ?? 0 ),
			[
				'booking_id'  => $booking_id,
				'description' => 'Promo: ' . ( $promo_obj ? $promo_obj->code : '' ),
			]
		);
	}
}
