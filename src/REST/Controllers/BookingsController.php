<?php
/**
 * REST controller for booking creation and management.
 *
 * Routes (namespace: gather-grove/v1):
 *   POST   /bookings                                — create booking + payment intent
 *   GET    /bookings/(?P<id>[\w-]+)                 — get a single booking
 *   POST   /bookings/(?P<id>[\w-]+)/cancel          — cancel a booking
 *   POST   /waitlist/(?P<id>[\w-]+)/leave           — leave the waitlist (owner only)
 *   GET    /sessions/(?P<id>[\w-]+)/availability    — live seat count (public)
 *
 * Path `id` accepts either the legacy auto-increment integer OR the new
 * uuid public handle (Session D alignment per ecosystem-conventions §4).
 * Each callback resolves the handle to an int row id via the matching
 * model's `resolve_handle()` helper.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\REST\Controllers;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\Booking;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Models\PromoCode;
use GatherGrove\Booking\Models\Session;
use GatherGrove\Booking\Models\Waitlist;
use GatherGrove\Booking\Payments\PaymentManager;
use GatherGrove\Booking\Services\BookingService;
use GatherGrove\Booking\Services\CapacityService;
use GatherGrove\Booking\Services\CheckoutConsent;
use GatherGrove\Booking\Services\ClientService;
use GatherGrove\Booking\Services\DemoMode;
use GatherGrove\Booking\Services\PackageService;
use GatherGrove\Booking\Services\AltPayments;
use GatherGrove\Booking\Services\PayAtDoor;
use GatherGrove\Booking\Services\PromoCodeService;
use GatherGrove\Booking\Services\PromoGrantService;
use GatherGrove\Booking\Services\TransactionService;
use GatherGrove\Booking\Services\WaitlistService;
use GatherGrove\Booking\Utilities\ClassPrice;
use GatherGrove\Booking\Utilities\Logger;
use GatherGrove\Booking\Utilities\Uuid;

final class BookingsController {

	private const NAMESPACE = 'gather-grove/v1';

	// ---------------------------------------------------------------------------
	// Route registration
	// ---------------------------------------------------------------------------

	/**
	 * Registers all REST routes for this controller.
	 */
	public function register_routes(): void {
		register_rest_route( self::NAMESPACE, '/bookings', [
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'create_booking' ],
				'permission_callback' => '__return_true',
				'args'                => $this->get_create_booking_args(),
			],
		] );

		register_rest_route( self::NAMESPACE, '/bookings/(?P<id>[\w-]+)', [
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_booking' ],
				'permission_callback' => [ $this, 'can_access_booking' ],
				'args'                => [
					'id' => self::handle_arg(),
				],
			],
		] );

		register_rest_route( self::NAMESPACE, '/bookings/(?P<id>[\w-]+)/cancel', [
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'cancel_booking' ],
				'permission_callback' => [ $this, 'can_access_booking' ],
				'args'                => [
					'id'     => self::handle_arg(),
					'reason' => [
						'required'          => false,
						'sanitize_callback' => 'sanitize_textarea_field',
						'default'           => '',
					],
					// The booking's manage-link token (§4.3): a logged-out
					// client cancels from the emailed Manage page.
					'token'  => [
						'required'          => false,
						'sanitize_callback' => 'sanitize_key',
						'default'           => '',
					],
					// Rule 184: under "client's choice" refund terms, where the
					// money goes — 'credit' (default) or 'card'.
					'refund_to' => [
						'required'          => false,
						'sanitize_callback' => 'sanitize_key',
						'default'           => '',
					],
				],
			],
		] );

		register_rest_route( self::NAMESPACE, '/waitlist/(?P<id>[\w-]+)/leave', [
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'leave_waitlist' ],
				'permission_callback' => 'is_user_logged_in',
				'args'                => [
					'id' => self::handle_arg(),
				],
			],
		] );

		register_rest_route( self::NAMESPACE, '/sessions/(?P<id>[\w-]+)/availability', [
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_session_availability' ],
				'permission_callback' => '__return_true',
				'args'                => [
					'id' => self::handle_arg(),
				],
			],
		] );
	}

	/**
	 * Shared `args` config for path-param `id` slots that accept either the
	 * legacy auto-increment integer OR the new uuid public handle. Callbacks
	 * resolve to an int row id via the relevant `Model::resolve_handle()`.
	 *
	 * @return array{validate_callback: callable, sanitize_callback: string}
	 */
	private static function handle_arg(): array {
		return [
			'validate_callback' => static fn( $v ): bool => Uuid::looks_like( $v )
				|| ( is_numeric( $v ) && (int) $v > 0 ),
			'sanitize_callback' => 'sanitize_text_field',
		];
	}

	// ---------------------------------------------------------------------------
	// Endpoint handlers
	// ---------------------------------------------------------------------------

	/**
	 * POST /gather-grove/v1/bookings
	 *
	 * Creates a booking via BookingService.  If payment is required and the
	 * active gateway is available, creates a PaymentIntent and returns the
	 * client_secret for the frontend to complete via Stripe Elements.
	 *
	 * @param \WP_REST_Request $request
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_booking( \WP_REST_Request $request ) {
		// No manual nonce check here. For logged-in users, WordPress REST API
		// automatically verifies the X-WP-Nonce header (wp_rest nonce). For
		// guests, this endpoint is intentionally open (permission_callback =>
		// '__return_true'). Double-verifying against a custom nonce action breaks
		// both cases.

		// Honeypot — hidden field rendered by BookingFormWidget (.gg-booking-hp).
		// Humans never see it; bots fill every input. Reject with a generic
		// 400 so scrapers can't distinguish "spam blocked" from "real failure."
		// Covers waitlist join too: same endpoint, same form, action_type flag
		// switches behaviour downstream.
		//
		// ⚠️ This check was INERT from 0.7.62 until the booking JS was taught
		// to forward the field: the widget rendered the decoy, this line read
		// `gg_check`, and nothing in between ever put it on the wire — so the
		// param was always absent, always trimmed to '', and always passed. It
		// read like a working feature in both the markup and the controller.
		if ( '' !== trim( (string) $request->get_param( 'gg_check' ) ) ) {
			return new \WP_Error(
				'gg_invalid_request',
				__( 'Invalid request.', 'gather-grove-booking' ),
				[ 'status' => 400 ]
			);
		}

		// Time-trap — signed render-time stamp (see SubmissionStamp). Null
		// means "no signal", never "spam", so a page cached before the field
		// shipped keeps booking normally.
		$gg_elapsed = \GatherGrove\Booking\Utilities\SubmissionStamp::elapsed(
			(string) $request->get_param( 'gg_ts' )
		);
		if ( null !== $gg_elapsed && $gg_elapsed < \GatherGrove\Booking\Utilities\SubmissionStamp::MIN_SECONDS ) {
			return new \WP_Error(
				'gg_invalid_request',
				__( 'Invalid request.', 'gather-grove-booking' ),
				[ 'status' => 400 ]
			);
		}

		// NOTE: deliberately NOT requiring `gg_check` to be PRESENT here, the
		// way AppointmentsController does. The appointment JS has always sent
		// the key unconditionally, so requiring it there costs a real booker
		// nothing; this form's JS only starts sending it in this release, and
		// a visitor holding a cached page + its older bundle would be refused.
		// Turn the presence check on once the caches have rolled.

		// Per-IP flood guard for this public booking + waitlist-join endpoint.
		// Generous: a member booking several classes in one sitting won't trip
		// it; only automated floods do. Pairs with the honeypot above.
		if ( \GatherGrove\Booking\Utilities\RateLimiter::exceeded( 'booking', 20, 300 ) ) {
			return new \WP_Error(
				'gg_rate_limited',
				__( 'Too many requests. Please wait a moment and try again.', 'gather-grove-booking' ),
				[ 'status' => 429 ]
			);
		}

		// Guest-booking gate (rule 138). When the viewer is not logged in and
		// the studio has disabled guest booking, reject — an account is
		// required. BookingFormWidget hides the form behind a login gate for
		// the same condition, but this server check is authoritative and covers
		// both the booking and waitlist-join paths (they share this endpoint).
		if ( ! is_user_logged_in() && ! (bool) SettingsManager::get( 'booking.guest_booking_enabled', true ) ) {
			return new \WP_Error(
				'gg_guest_booking_disabled',
				__( 'Please log in or create an account to book.', 'gather-grove-booking' ),
				[ 'status' => 403 ]
			);
		}

		// Sanitize inputs.
		$session_id        = absint( $request->get_param( 'session_id' ) );
		$guest_first_name  = sanitize_text_field( (string) $request->get_param( 'guest_first_name' ) );
		$guest_last_name   = sanitize_text_field( (string) $request->get_param( 'guest_last_name' ) );
		$guest_name        = trim( $guest_first_name . ' ' . $guest_last_name );
		$guest_email       = sanitize_email( (string) $request->get_param( 'guest_email' ) );
		$guest_phone       = sanitize_text_field( (string) $request->get_param( 'guest_phone' ) );

		// 🚨 An unverified email never resolves a MEMBER's account (audit B6,
		// now on the class rail too). A returning guest row is fine; an
		// account somebody has claimed is asked to log in — otherwise a typed
		// address books under their name, mails them, and used to re-flag
		// them a guest. See ClientService::email_belongs_to_member().
		if ( ! is_user_logged_in() && '' !== $guest_email && ClientService::email_belongs_to_member( $guest_email ) ) {
			return ClientService::login_required_for_existing_email_error();
		}
		$booking_type      = sanitize_key( (string) ( $request->get_param( 'booking_type' ) ?: 'dropin' ) );
		$client_package_id = absint( $request->get_param( 'client_package_id' ) ) ?: null;
		$group_size        = absint( $request->get_param( 'group_size' ) ) ?: 1;
		$group_size        = max( 1, min( 20, $group_size ) ); // Hard cap (rule 130).
		$notes             = sanitize_textarea_field( (string) $request->get_param( 'notes' ) );
		$payment_intent_id = sanitize_text_field( (string) ( $request->get_param( 'payment_intent_id' ) ?? '' ) );
		$tnc_accepted      = absint( $request->get_param( 'tnc_accepted' ) );

		// Stage 2.C: pay-with-balance support. Whitelist to known values
		// so callers can't smuggle an unsupported method through. BookingService
		// rejects unknown values defensively too.
		$requested_payment_method = sanitize_key( (string) $request->get_param( 'payment_method' ) );
		$pay_with_balance         = ( 'balance' === $requested_payment_method );
		// Split payment (gift-card / studio-credit balance covers part, a card
		// covers the remainder; rule 126 + rule 85). The card portion is charged
		// synchronously below BEFORE the booking is created; on any booking
		// failure the card is auto-refunded so the buyer is made whole.
		$pay_with_balance_and_card = ( 'balance_and_card' === $requested_payment_method );

		// Handle booking for someone else (one-off gift; rule 39-40).
		$for_someone     = (bool) ( $request['for_someone'] ?? false );
		$recipient_email = sanitize_email( (string) ( $request['recipient_email'] ?? '' ) );
		$recipient_name  = sanitize_text_field( (string) ( $request['recipient_name'] ?? '' ) );

		// Family Accounts (spec §3): an optional standing-household member target —
		// book for a managed dependent or linked adult on the payer's roster.
		// Distinct from for_someone: the booking is the member's. Phase 2 (§4.2)
		// adds the "who pays?" picker — a member can be funded by their own pack /
		// balance, OR by the payer spending their own pack / balance on the member.
		$book_for_client_id   = absint( $request->get_param( 'book_for_client_id' ) );
		$is_household_booking  = false;
		$actor_client_id       = null;
		// Balance debit target (Phase 2, rule 126). 0 = the booked client pays
		// from their own balance (BookingService default); set to the payer's
		// client_id below when they choose to spend their own credit on a member.
		$balance_client_id     = 0;

		// The pack's verified owner, handed to BookingService so the post-commit
		// deduction is scoped to that row AND that owner (audit B2).
		$package_client_id     = 0;

		// A gift is bought by someone we know. Anonymous for_someone minted
		// accounts for arbitrary emails, mailed them, and booked them past the
		// waiver + intake gates (bypass_waiver / bypass_intake are the gift
		// contract) — on a $0 class the whole flow completed unauthenticated.
		if ( $for_someone && ! is_user_logged_in() ) {
			return new \WP_Error(
				'gg_login_required_for_gift',
				__( 'Please log in to book for someone else.', 'gather-grove-booking' ),
				[ 'status' => 401 ]
			);
		}

		if ( $for_someone && ! empty( $recipient_email ) ) {
			$client_id = \GatherGrove\Booking\Services\ClientService::get_or_create_by_email( $recipient_email, $recipient_name, 'booking', true );

			// Gift funding gate (audit B2). A gift is paid for by the BUYER —
			// never by the recipient's own pack or balance, because the
			// recipient is resolved from an unverified email and could be
			// anyone. So the funding owner is the logged-in actor, full stop:
			// a pack must belong to the actor (a logged-out buyer has no pack),
			// and pay-with-balance debits the actor's balance, never the
			// recipient's. gate_household_funding() with the actor as the
			// "booked" client expresses exactly that ownership rule.
			$wp_user_id      = get_current_user_id();
			$actor_client_id = $wp_user_id > 0 ? ClientService::get_or_create( $wp_user_id ) : null;

			$gate = $this->gate_household_funding(
				$actor_client_id,
				$actor_client_id,
				false,
				$client_package_id,
				false,
				0
			);
			if ( is_wp_error( $gate ) ) {
				return $gate;
			}
			$package_client_id = (int) $gate['package_client_id'];

			if ( $pay_with_balance || $pay_with_balance_and_card ) {
				if ( empty( $actor_client_id ) ) {
					return new \WP_Error(
						'gg_balance_requires_login',
						__( 'Pay with balance requires a logged-in account.', 'gather-grove-booking' ),
						[ 'status' => 401 ]
					);
				}
				$balance_client_id = (int) $actor_client_id;
			}
		} else {
			$wp_user_id      = get_current_user_id();
			$actor_client_id = $wp_user_id > 0 ? ClientService::get_or_create( $wp_user_id ) : null;
			$client_id       = $actor_client_id;

			// Resolve a household-member target when supplied. Server is
			// authoritative (spec §3.2): never trust the submitted id. When the
			// feature is gated (lapsed plan) we silently fall back to self so a
			// downgraded studio's data is never *broken* — they just can't
			
			// demo short-circuits apply inside household_enabled()).
			if ( $book_for_client_id > 0
				&& $actor_client_id
				&& $book_for_client_id !== $actor_client_id
				&& ClientService::household_enabled()
			) {
				if ( ! ClientService::can_manage( $actor_client_id, $book_for_client_id ) ) {
					return new \WP_Error(
						'gg_not_household_member',
						__( "You don't have permission to book for that person.", 'gather-grove-booking' ),
						[ 'status' => 403 ]
					);
				}

				$client_id            = $book_for_client_id;
				$is_household_booking = true;
				$group_size           = 1; // Member bookings are single-seat (rule 130, like for_someone).
			}

			// Funding-source ownership gate (Phase 2, spec §4.2). Applies to self
			// AND member bookings (and closes the pre-existing gap where any
			// client_package_id could be submitted unchecked). A pack may fund
			// the booking when it belongs to the booked client (their own), or —
			// for a member booking — to the actor (the payer spending their own
			// pack on the member). The actor's pack on a member must be a class
			// pack, never a membership (rule 41 / §4.3 — memberships stay
			// self-only). The balance debit target is gated the same way.
			$gate = $this->gate_household_funding(
				$client_id,
				$actor_client_id,
				$is_household_booking,
				$client_package_id,
				$pay_with_balance || $pay_with_balance_and_card,
				absint( $request->get_param( 'balance_client_id' ) )
			);
			if ( is_wp_error( $gate ) ) {
				return $gate;
			}
			$balance_client_id = (int) $gate['balance_client_id'];
			$package_client_id = (int) $gate['package_client_id'];
		}

		// Memberships are non-transferable — block using a membership to book
		// for someone else. Class packs remain allowed.
		if ( $for_someone && ! empty( $client_package_id ) ) {
			global $wpdb;

			$owned_pkg = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT package_id FROM %i WHERE id = %d",
					DbTables::client_packages(),
					absint( $client_package_id )
				)
			);

			if ( $owned_pkg ) {
				$pkg_type = get_post_meta( (int) $owned_pkg->package_id, 'gg_package_type', true );
				if ( 'membership' === $pkg_type ) {
					return new \WP_Error(
						'gg_membership_not_transferable',
						__( 'Memberships cannot be used to book for another person. Please purchase a class pack to book for someone else.', 'gather-grove-booking' ),
						[ 'status' => 400 ]
					);
				}
			}
		}

		// Phone gate (booking.require_phone, default on — server boundary; the
		// booking form mirrors it client-side). Self/guest bookings must have a
		// phone on file so the studio can reach the participant about
		// cancellations. Gift / household proxy bookings check the BUYER
		// instead (audit D1 F5): the participant's own phone is managed on
		// their record, but the buyer — the studio's actual contact for the
		// purchase — was previously exempt entirely, so a buyer who had never
		// booked for themselves could check out with no phone anywhere on file.
		if ( SettingsManager::get( 'booking.require_phone', true )
			&& '' === trim( $guest_phone )
			&& ! $this->is_waitlist_join( $session_id, (int) ( $client_id ?: 0 ), $guest_email )
		) {
			// Whose record must carry the number: the booked client for a
			// self booking; the buyer (their own client row) for proxies.
			// A logged-out gift buyer has no row yet → the phone field is
			// simply required, same as guest self-checkout.
			$phone_client_id = ( $for_someone || $is_household_booking )
				? ( is_user_logged_in() ? (int) ClientService::get_or_create( get_current_user_id() ) : 0 )
				: (int) ( $client_id ?: 0 );

			$has_phone_on_file = false;
			if ( $phone_client_id > 0 ) {
				global $wpdb;
				$existing_phone = (string) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT phone FROM %i WHERE id = %d",
						DbTables::clients(),
						$phone_client_id
					)
				);
				$has_phone_on_file = '' !== trim( $existing_phone );
			}
			if ( ! $has_phone_on_file ) {
				return new \WP_Error(
					'gg_phone_required',
					__( 'Please enter a phone number to book.', 'gather-grove-booking' ),
					[ 'status' => 400 ]
				);
			}
		}

		if ( $session_id <= 0 ) {
			return new \WP_Error(
				'gg_invalid_session',
				__( 'A valid session ID is required.', 'gather-grove-booking' ),
				[ 'status' => 400 ]
			);
		}

		// Group booking (v0.7.65, rule 130): validate $group_size against the
		// class's max + force back to 1 for non-applicable booking modes.
		// Service-bound sessions (appointments) and for-someone purchases
		// stay single-seat regardless of what the client sends. Enrollment
		// bookings get a similar guard inside BookingService Step 2b-2.
		if ( $for_someone || $is_household_booking ) {
			$group_size = 1;
		}

		if ( $group_size > 1 ) {
			global $wpdb;
			$resolved = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT class_id, service_id FROM %i WHERE id = %d",
					DbTables::sessions(),
					$session_id
				)
			);

			if ( $resolved && (int) ( $resolved->service_id ?? 0 ) > 0 ) {
				// Service-bound (appointment) — forced to single seat.
				$group_size = 1;
			} elseif ( $resolved && (int) $resolved->class_id > 0 ) {
				$class_id_for_group = (int) $resolved->class_id;
				$allowed            = '1' === (string) get_post_meta( $class_id_for_group, 'gg_class_allow_group_booking', true );
				$class_max          = max( 1, (int) get_post_meta( $class_id_for_group, 'gg_class_max_group_size', true ) );

				if ( ! $allowed ) {
					return new \WP_Error(
						'gg_group_booking_not_allowed',
						__( "This class doesn't support group bookings. Please book one seat at a time.", 'gather-grove-booking' ),
						[ 'status' => 400 ]
					);
				}
				if ( $group_size > $class_max ) {
					return new \WP_Error(
						'gg_group_size_too_large',
						sprintf(
							/* translators: %d: maximum allowed seats per booking */
							__( 'This class allows a maximum of %d seats per booking.', 'gather-grove-booking' ),
							$class_max
						),
						[ 'status' => 400 ]
					);
				}
			}
		}

		// Me + Guests (rule 130 extension): named attendees for the extra
		// seats. Optional — an anonymous group booking is still allowed —
		// but when the form sends guests, every extra seat must be named
		// (count = group_size - 1) so seats and identities can't drift.
		// Only meaningful on a real group booking; other modes ignore it.
		$guests_param = $request->get_param( 'guests' );
		$guests       = [];
		if ( $group_size > 1 && is_array( $guests_param ) && ! empty( $guests_param ) ) {
			foreach ( $guests_param as $g ) {
				if ( ! is_array( $g ) ) {
					continue;
				}
				$g_name  = trim( sanitize_text_field( (string) ( $g['name'] ?? '' ) ) );
				$g_email = sanitize_email( (string) ( $g['email'] ?? '' ) );
				if ( '' !== ( (string) ( $g['email'] ?? '' ) ) && '' === $g_email ) {
					return new \WP_Error(
						'gg_invalid_guest_email',
						__( 'One of the guest email addresses is not valid.', 'gather-grove-booking' ),
						[ 'status' => 400 ]
					);
				}
				if ( '' === $g_name ) {
					return new \WP_Error(
						'gg_guest_name_required',
						__( 'Please provide a name for each guest seat.', 'gather-grove-booking' ),
						[ 'status' => 400 ]
					);
				}
				$guests[] = [ 'name' => $g_name, 'email' => $g_email ];
			}

			if ( count( $guests ) !== $group_size - 1 ) {
				return new \WP_Error(
					'gg_guest_count_mismatch',
					sprintf(
						/* translators: %d: expected number of guests */
						__( 'Please provide a name for each of the %d guest seat(s).', 'gather-grove-booking' ),
						$group_size - 1
					),
					[ 'status' => 400 ]
				);
			}
		}

		// Resolve class_id from session early — both the PWYW check
		// (below) and the promo validate (further down) need it.
		$promo_class_id = 0;
		if ( $session_id > 0 ) {
			global $wpdb;
			$promo_class_id = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT class_id FROM %i WHERE id = %d",
					DbTables::sessions(),
					$session_id
				)
			);
		}

		// Determine session price for payment intent.
		// Group booking: the unit price is multiplied by group_size for every
		// non-package payment method. Package bookings consume N sessions
		// from the package and remain $0.00 cash (deduct_session handles N).
		$amount   = $this->get_session_price( $session_id, $booking_type, $client_package_id );

		// Pay-What-You-Want (v0.7.70 / rule 135). Drop-in / Stripe / balance
		// payment methods accept a chosen_amount override when the class has
		// gg_class_pwyw_enabled=1. Package / comp / free / membership skip
		// this entirely — they don't use the unit-price input. Class-level
		// min/max bound the input; Stripe's $0.50 floor is also enforced
		// (BookingService rejects amounts below it independently per rule 23).
		if ( 'package' !== $booking_type ) {
			$resolved_class_id = $promo_class_id;
			if ( $resolved_class_id > 0 && '1' === (string) get_post_meta( $resolved_class_id, 'gg_class_pwyw_enabled', true ) ) {
				$chosen_raw = $request->get_param( 'chosen_amount' );
				if ( null !== $chosen_raw && '' !== (string) $chosen_raw ) {
					$chosen = round( (float) $chosen_raw, 2 );

					// $0 IS NOT A SMALL PAYMENT — IT IS NO PAYMENT (rule 135):
					// a $0 choice is fine only on a class that opted in to
					// free (never inferred from a zero minimum — ClassMetaBox
					// stores "0.00" for a blank one); any other amount must
					// clear max( Stripe's $0.50, the class minimum ) and stay
					// under a set maximum. ClassPrice::pwyw_refusal() is the
					// one place those bounds live — added seats (rule 182)
					// ask it too.
					$pwyw_refusal = ClassPrice::pwyw_refusal( $resolved_class_id, $chosen );
					if ( null !== $pwyw_refusal ) {
						return new \WP_Error( $pwyw_refusal['code'], $pwyw_refusal['message'], [ 'status' => 400 ] );
					}
					$chosen = max( 0.0, $chosen );

					$amount = $chosen;
				} elseif ( 'free' !== $booking_type ) {
					// No amount sent — "accept the suggested amount" (rule 135,
					// 1.259.0): the class's own Suggested amount, else the
					// drop-in price through the same filtered reader a fixed
					// seat uses (never the guest price — a sliding scale ignores
					// it), fitted into the band. Never trusts the client; the
					// group_size multiply below still applies.
					$amount = ClassPrice::suggested(
						$resolved_class_id,
						ClassPrice::dropin_for_session( $resolved_class_id, $session_id, get_current_user_id() )
					);
				}
			}
		}

		// Member pricing (Membership Benefits arc — Phase 1). If the logged-in
		// booker owns a package that grants a discount on this class, compute the
		// discounted per-seat price now (on the standard base price only). The
		// winner between this and any promo is decided best-of below (rule 68:
		// always recompute server-side, never trust a client-sent amount).
		//
		// Never applies to a PWYW class — there the booker names their own amount
		// (matches BookingFormWidget, which hides the member option for PWYW).
		// Gate on the class flag, not on whether an amount was submitted, so a
		// crafted request can't slip a member discount onto a PWYW booking.
		//
		
		
		
		// PackageService reference — from the free build (matches
		// BookingService / WalkInService). No packages exist in free anyway.
		$is_pwyw_class = $promo_class_id > 0
			&& '1' === (string) get_post_meta( $promo_class_id, 'gg_class_pwyw_enabled', true );
		$member_total = null;
		

		if ( $group_size > 1 && 'package' !== $booking_type ) {
			$amount = round( $amount * $group_size, 2 );
		}
		// The studio currency (Settings → General). Until 1.247.1 this read
		// 'payments.currency', which nothing writes — every class booking was
		// charged in USD while the Payment Element was built in the studio's
		// currency (rule 204).
		$currency = (string) \GatherGrove\Booking\Admin\Settings\SettingsManager::get( 'general.currency', 'USD' );

		// Apply promo code discount if provided.
		$promo_id     = absint( $request->get_param( 'promo_id' ) );
		$promo_result = null;
		// Family Promo (Option A): a multi-member family booking sends a signed
		// grant token (instead of promo_id) on each per-member booking. The grant
		// was validated ONCE up front (POST /promo/family-grant); here we just
		// spend one capped slot and re-derive this member's discount server-side.
		$promo_grant_token    = (string) $request->get_param( 'promo_grant' );
		$promo_is_grant       = false;
		$promo_grant_order_id = '';
		// $promo_class_id resolved earlier (see above) — both PWYW and
		// the promo validator use it.

		// Resolve buyer email + gg_clients.id for per-client / new-clients-only
		// promo gates. The buyer is always the purchaser — for for-someone
		// bookings, the recipient's email is irrelevant to promo enforcement.
		$buyer_email     = '';
		$buyer_client_id = 0;
		if ( is_user_logged_in() ) {
			$current_user = wp_get_current_user();
			if ( $current_user && $current_user->user_email ) {
				$buyer_email = (string) $current_user->user_email;
			}
			$buyer_client_id = ClientService::get_or_create( (int) $current_user->ID );
		} elseif ( ! empty( $guest_email ) ) {
			$buyer_email = $guest_email;
		}

		if ( '' !== $promo_grant_token && $amount > 0 ) {
			// Family Promo grant path. reserve() verifies the signature, checks
			// the cap, and decrements one slot. A missing / forged / expired /
			// exhausted grant is REFUSED (gg_promo_invalid) before anything is
			// booked or charged — never a silent full price, as on every rail.
			$grant = PromoGrantService::reserve( $promo_grant_token );
			if ( null === $grant ) {
				return PromoCodeService::refusal( [
					'message' => __( 'This family discount has expired or was already used. Remove the code and apply it again.', 'gather-grove-booking' ),
				] );
			}
			if ( null !== $grant ) {
				$promo = PromoCode::find_by_id( (int) $grant['promo_id'] );
				if ( $promo ) {
					// Re-derive THIS member's discount server-side — never trust
					// a client-supplied amount (rule 68). compute_discount() runs
					// the math only, with none of validate()'s (already-spent) gates.
					// Pass the order's member_count as the quantity so a tiered code
					// resolves the SAME band for every member of the family order.
					$disc                 = PromoCodeService::compute_discount( $promo, $amount, (int) ( $grant['member_count'] ?? 1 ) );
					$promo_id             = (int) $grant['promo_id'];
					$promo_result         = array_merge( [ 'valid' => true ], $disc );
					$promo_is_grant       = true;
					$promo_grant_order_id = (string) $grant['order_id'];
					$amount               = (float) $disc['final_amount'];

					if ( $amount > 0 && $amount < 0.50 ) {
						$amount = 0.00;
					}
				}
			}
		} elseif ( $promo_id > 0 && $amount > 0 ) {
			$promo = PromoCode::find_by_id( $promo_id );
			if ( $promo ) {
				$promo_result = PromoCodeService::validate(
					$promo->code,
					'dropin',
					$amount,
					$promo_class_id,
					$buyer_email,
					$buyer_client_id,
					$group_size
				);
				if ( ! $promo_result['valid'] ) {
					// Refused, never dropped (gg_promo_invalid): the buyer
					// removes the code and books again at the price they see.
					return PromoCodeService::refusal( $promo_result );
				}
				$amount = $promo_result['final_amount'];

				// If discount brings total below Stripe minimum, treat as free.
				if ( $amount > 0 && $amount < 0.50 ) {
					$amount = 0.00;
				}
			} else {
				return PromoCodeService::refusal( null );
			}
		}

		// Best-of member price vs. promo (non-stackable). At this point $amount is
		// the promo-adjusted total (or the plain total when no promo applied).
		// Take whichever is cheaper; if member pricing wins, discard the promo so
		// it is not consumed (apply_promo_after_settle is a no-op on promo_id=0).
		if ( null !== $member_total ) {
			$promo_beats_member = ( null !== $promo_result && $amount < $member_total );
			if ( ! $promo_beats_member ) {
				$amount         = $member_total;
				$promo_id       = 0;
				$promo_result   = null;
				$promo_is_grant = false;
				if ( $amount > 0 && $amount < 0.50 ) {
					$amount = 0.00;
				}
			}
		}

		// A package-funded booking owes no card money regardless of what the
		// front-end labelled it: the JS sends client_package_id and
		// payment_method='package' but never booking_type, so testing
		// booking_type alone minted a full-price PaymentIntent that was then
		// abandoned — one dangling uncharged PI in Stripe per membership/pack
		// booking (found via Joe Mulvaney, 2026-07-21).
		$payment_required = $amount > 0.00
			&& 'package' !== $booking_type
			&& 'package' !== $requested_payment_method
			&& empty( $client_package_id )
			&& null !== PaymentManager::get_active();

		// Demo Mode runtime gate (Phase 4a, scoped per-offering in Phase 2.5).
		// For a demo booking BookingService forces the comp path, so no money is
		// owed and no Stripe PaymentIntent should be created. Flipping
		// $payment_required off here skips both the pre-confirmed-PI branch and
		// the create_payment_intent branch below; the post-success block then
		// auto-logs the demo visitor.
		//
		// Must agree with BookingService's own decision, so it asks the same
		// question about the same session. A live-flagged offering is a real
		// booking that keeps its real money path — were this still global, a
		// paid live service on a demo site would take reservations without ever
		// charging for them.
		if ( DemoMode::should_stamp_demo( $session_id ) ) {
			$payment_required = false;
		}

		// Alt payment methods (docs/alt-payment-methods-spec.md §4). The booker
		// chose Venmo / Zelle / Other instead of a card: honoured only on a
		// plain priced drop-in, and only for a method the studio has enabled.
		// Anything else is refused outright — never a silent fall-through to a
		// card charge the booker didn't choose, or to a free booking.
		$alt_method_raw = sanitize_key( (string) ( $request->get_param( 'alt_method' ) ?? '' ) );
		$alt_method     = '';
		if ( '' !== $alt_method_raw ) {
			$alt_method = AltPayments::requested( $alt_method_raw );
			// Nothing to pay (a pay-what-you-want class booked at $0, or a promo
			// that zeroed the price): the booking is simply free, whichever way
			// the booker said they'd pay. An enabled method is dropped, not
			// refused — 1.190.0 returned 400 here for a $0 PWYW booking with
			// Venmo still selected. An unknown / disabled method still is.
			if ( '' !== $alt_method && $amount <= 0.00 ) {
				$alt_method_raw = '';
				$alt_method     = '';
			}
		}
		if ( '' !== $alt_method_raw ) {
			$alt_plain_dropin = $amount > 0.00
				&& ! $pay_with_balance
				&& ! $pay_with_balance_and_card
				&& 'package' !== $booking_type
				&& 'package' !== $requested_payment_method
				&& empty( $client_package_id )
				&& '' === $payment_intent_id;
			if ( '' === $alt_method || ! $alt_plain_dropin ) {
				return new \WP_Error(
					'gg_alt_method_unavailable',
					__( 'That payment option isn\'t available for this booking. Please choose another way to pay.', 'gather-grove-booking' ),
					[ 'status' => 400 ]
				);
			}
			if ( ! DemoMode::should_stamp_demo( $session_id ) ) {
				// Off the card path: the booking lands owed (pay-at-the-door
				// shape) with pay_via recording the method.
				$payment_required = false;
			}
		}

		// Owned-credit backstop (rule 153). A card-funded self booking whose
		// booked person already owns a valid covering pass gets a 409 prompt
		// instead of a silent charge. The front-end's owned-credit detection is
		// advisory only — for guests it hinges on an email-entry fetch that
		// browser autofill can skip entirely, and a lapsed session/nonce books
		// an account holder as a guest — so the server is the authority on "you
		// are about to pay cash for something you already own" (Joe Mulvaney
		// paid $140 against an unlimited membership this way, 2026-07-20).
		// Deliberate card payment stays one click away: the prompt's "pay by
		// card" resubmits with acknowledge_card=1. Guests can't SPEND the pass
		// without logging in (funding gate below), so their prompt routes
		// through the login flow — data.login_required drives that choice.
		// Scope: single-seat self bookings on the plain card path only. Not
		// proxy/household/group modes, not balance/split (stored value is
		// already theirs), not the confirmed-PI resubmit (money already moved),
		// not waitlist joins (nothing is charged). memberships-and-packs
		
		
		// from the free build (no packages exist there).
		

		// A code that takes the whole price away leaves nothing for studio
		// credit to pay: the booking is simply free, whichever credit option
		// was picked (1.223.0 — the code box now shows on the credit options).
		// Without this the "no charge — no balance debit needed" refusal below
		// turned a 100%-off code into an error.
		if ( ( $pay_with_balance || $pay_with_balance_and_card ) && $amount <= 0.00 && null !== $promo_result ) {
			$pay_with_balance          = false;
			$pay_with_balance_and_card = false;
		}

		// Stage 2.C: pay-with-balance routing. Requires a logged-in client
		// and a positive booking amount (we don't debit balance for free
		// sessions — there'd be nothing to debit). BookingService runs the
		// atomic debit inside its transaction; insufficient-balance returns
		// a clear error back to the client.
		if ( $pay_with_balance ) {
			if ( null === $client_id || $client_id <= 0 ) {
				return new \WP_Error(
					'gg_balance_requires_login',
					__( 'Pay with balance requires a logged-in account.', 'gather-grove-booking' ),
					[ 'status' => 401 ]
				);
			}
			if ( $amount <= 0 ) {
				return new \WP_Error(
					'gg_balance_no_amount',
					__( 'This session has no charge — no balance debit needed.', 'gather-grove-booking' ),
					[ 'status' => 400 ]
				);
			}
			// Settle this booking entirely via balance — bypass the Stripe
			// PaymentIntent + payment_method_id branches below.
			$payment_required = false;
		}

		// Split payment (rule 126 + rule 85): studio-credit / gift-card balance
		// covers part of the price and a card covers the remainder. We charge the
		// card FIRST (synchronous-confirm, mirroring purchase_and_book) so the
		// money is definitively captured before the booking transaction debits the
		// balance; any booking failure auto-refunds the card. Defaults below are
		// also read by the post-success + error paths.
		$split_card_pi_id  = '';
		$split_card_amount = 0.00;
		$split_balance_amt = 0.00;
		if ( $pay_with_balance_and_card ) {
			if ( null === $client_id || $client_id <= 0 ) {
				return new \WP_Error(
					'gg_split_requires_login',
					__( 'Paying with account balance requires a logged-in account.', 'gather-grove-booking' ),
					[ 'status' => 401 ]
				);
			}
			if ( $amount <= 0 ) {
				return new \WP_Error(
					'gg_split_no_amount',
					__( 'This session has no charge — no balance is needed.', 'gather-grove-booking' ),
					[ 'status' => 400 ]
				);
			}

			// Debit target: a household payer's own credit spent on a member
			// (gate-validated above) or, by default, the booked client's own.
			$split_debit_client = $balance_client_id > 0 ? $balance_client_id : (int) $client_id;
			$available_balance  = \GatherGrove\Booking\Services\BalanceService::get_balance( $split_debit_client );
			$portions           = self::split_portions( (float) $amount, $available_balance );

			if ( 'balance' === $portions['mode'] ) {
				// Balance covers the whole price — no card needed. Fall through to
				// the pure-balance path rather than charging $0 to a card.
				$pay_with_balance          = true;
				$pay_with_balance_and_card = false;
				$payment_required          = false;
			} elseif ( 'card' === $portions['mode'] ) {
				// Nothing left to apply (a race drained it since the form loaded).
				// Don't silently charge the full price to the card under a "split"
				// label — surface it so the buyer can re-pick a payment method.
				return new \WP_Error(
					'gg_split_no_balance',
					__( 'Your account balance is no longer available. Please choose another payment method.', 'gather-grove-booking' ),
					[ 'status' => 409 ]
				);
			} else {
				// True split. Portions honor Stripe's $0.50 floor (rule 23) — see
				// split_portions(). Charge the card portion first (rule 85).
				$split_balance_amt = (float) $portions['balance'];
				$split_card_amount = (float) $portions['card'];

				$pm_id        = sanitize_text_field( (string) $request->get_param( 'payment_method_id' ) );
				$charge       = $this->charge_split_card(
					$split_card_amount,
					$currency,
					$pm_id,
					$payment_intent_id,
					$session_id
				);

				if ( 'requires_action' === $charge['result'] ) {
					// 3DS/SCA — hand the client_secret back so the browser can
					// complete authentication, then it re-submits with
					// payment_intent_id set. No booking exists yet, so nothing to
					// unwind if the buyer abandons here.
					return new \WP_REST_Response( [
						'status'            => 'requires_action',
						'client_secret'     => $charge['client_secret'],
						'payment_intent_id' => $charge['payment_intent_id'],
					], 200 );
				}
				if ( 'error' === $charge['result'] ) {
					return $charge['wp_error'];
				}

				// Card captured. Use the PaymentIntent's actual amount as the
				// authoritative card portion (covers the 3DS resubmit path) and
				// re-derive the balance portion from it.
				$split_card_pi_id  = (string) $charge['payment_intent_id'];
				$split_card_amount = (float) $charge['card_amount'];
				$split_balance_amt = round( $amount - $split_card_amount, 2 );
				$payment_required  = false;
			}
		}

		
		
		// the capacity-full fallback inside BookingService returns 'capacity'
		// instead of 'waitlisted'. The flag is set server-side here from
		// Waitlist auto-promote is a free feature (wp.org Round 6) — the
		// bypass_waitlist server-set key remains for future callers but is
		// never engaged from this controller.
		$bypass_waitlist = false;

		// Pay at the door (#254): a price is owed, nothing funded it (no pack,
		// no studio credit, not a demo), and there is no gateway to charge.
		// The booking is recorded as unpaid with the amount due — never as
		// free — and settled by staff when the money is collected.
		$pay_at_door = ! $payment_required
			&& ! $pay_with_balance
			&& ! $pay_with_balance_and_card
			&& 'package' !== $booking_type
			&& 'package' !== $requested_payment_method
			&& empty( $client_package_id )
			&& ! DemoMode::should_stamp_demo( $session_id )
			&& ( '' !== $alt_method || PayAtDoor::applies( (float) $amount, null !== PaymentManager::get_active() ) );

		// "Keep me posted" (CheckoutConsent): only a guest booking for
		// themselves carries the box. Whether the address had an account is
		// read BEFORE the booking creates one — an unticked box writes
		// "no" only on a row this booking made.
		$optin_answer = null;
		$optin_had_account = false;
		if ( ! is_user_logged_in() && ! $for_someone && '' !== $guest_email ) {
			$optin_answer      = CheckoutConsent::answer(
				$request->get_param( CheckoutConsent::FIELD ),
				$request->get_param( CheckoutConsent::FIELD_PRESENT )
			);
			$optin_had_account = ClientService::email_has_account( $guest_email );
		}

		// Create the booking first (seat is held; payment pending).
		$service = new BookingService();
		$result  = $service->create_booking( [
			'session_id'        => $session_id,
			'client_id'         => $client_id,
			'guest_name'        => $guest_name,
			'guest_email'       => $guest_email,
			'guest_phone'       => $guest_phone,
			'booking_type'      => $booking_type,
			'client_package_id' => $client_package_id,
			'package_client_id' => $package_client_id ?: null,
			'group_size'        => $group_size,
			// Me + Guests: named attendees for the extra group seats
			// (validated above — count matches group_size - 1 when present).
			'guests'            => $guests,
			'bypass_waitlist'   => $bypass_waitlist,
			// Gifted booking (for_someone): the required waiver belongs to the
			// RECIPIENT, who isn't present — the buyer signing as themselves can
			// never satisfy the gate (it would loop the signing UI forever).
			// Book it and flag the signature for collection at the visit, the
			// same follow-up contract as instructor walk-ins. Server-side
			// decision only; REST input cannot supply bypass_waiver directly.
			'bypass_waiver'         => $for_someone,
			'bypass_waiver_context' => __( 'gifted booking', 'gather-grove-booking' ),
			// Pre-booking intake (spec §4.2): the entry uuid the frontend's
			// intake step captured; verified server-side in Step 2c-3. Gifted
			// bookings bypass with a pending note — the recipient (whose
			// answers the studio wants) isn't at the keyboard, same follow-up
			// contract as the waiver bypass above.
			'intake_entry_uuid'     => sanitize_text_field( (string) $request->get_param( 'intake_entry_uuid' ) ),
			'bypass_intake'         => $for_someone,
			// Inline form waivers (#308): entries the checkout's form step
			// captured; redeemed in BookingService Step 2d before the gate.
			'waiver_entries'        => $request->get_param( 'waiver_entries' ),
			// Waiver-first (#313): agree-and-sign waivers read before payment.
			'waiver_agreements'     => $request->get_param( 'waiver_agreements' ),
			'bypass_intake_context' => __( 'gifted booking', 'gather-grove-booking' ),
			// Phase 2 (rule 126 / §4.2): a household payer funding a member's
			// booking from their OWN balance. 0 = booked client pays from their
			// own balance (BookingService default). Gated above.
			'balance_client_id' => $balance_client_id ?: null,
			// Pay-with-balance settles inline via BalanceService inside
			// BookingService's transaction; everything else stays at 0.00
			// until Stripe (or the existing free / package / comp flows)
			// confirms downstream.
			// Split payment (rule 85): the row records the FULL price as
			// amount_paid (card portion already captured), the card PaymentIntent
			// as transaction_id, and balance_debit_amount tells BookingService how
			// much to pull from studio credit inside its transaction.
			'balance_debit_amount' => $pay_with_balance_and_card ? $split_balance_amt : null,
			'amount_paid'       => ( $pay_with_balance || $pay_with_balance_and_card ) ? (float) $amount : 0.00,
			'total_amount'      => $pay_at_door ? (float) $amount : null,
			'payment_status'    => ( $pay_with_balance || $pay_with_balance_and_card )
				? 'paid'
				: ( $payment_required ? 'pending' : ( $amount <= 0.00 ? 'free' : 'pending' ) ),
			'payment_method'    => $pay_with_balance_and_card
				? 'balance_and_card'
				: ( $pay_with_balance
					? 'balance'
					: ( $payment_required ? 'stripe' : ( $pay_at_door ? PayAtDoor::METHOD : null ) ) ),
			'transaction_id'    => $pay_with_balance_and_card ? $split_card_pi_id : null,
			'pay_via'           => $pay_at_door && '' !== $alt_method ? $alt_method : null,
			// A resubmit that carries a PaymentIntent the browser already
			// confirmed: the card paid, so a session credit is not spent too.
			'skip_session_credit' => ! empty( $payment_intent_id ),
			'notes'             => $notes,
			'tnc_accepted'      => $tnc_accepted,
		] );

		if ( null !== $optin_answer && 'error' !== $result['status'] ) {
			$optin_client = ClientService::find_by_email( $guest_email );
			$optin_class  = $promo_class_id > 0 ? get_the_title( $promo_class_id ) : '';
			CheckoutConsent::record(
				$optin_client,
				$guest_email,
				$guest_name,
				$optin_answer,
				'' !== $optin_class
					/* translators: %s: class name */
					? sprintf( __( 'Guest booking: %s', 'gather-grove-booking' ), $optin_class )
					: __( 'Guest booking', 'gather-grove-booking' ),
				! $optin_had_account,
				'guest_booking'
			);
		}

		// Booked-for-someone-else: stamp the BUYER's (payer's) contact so the
		// payment-confirmed hook can send them a purchase receipt (the booked
		// account receives the standard confirmation). Two cases:
		//   - for_someone gift: buyer = the guest_* fields (logged-out) or the
		//     current user; the booked person is recipient_email.
		//   - household: a parent/payer booking a dependent — buyer = the current
		//     user (household requires login); the booked person is the member.
		// Skipped when the buyer IS the booked person (no point double-emailing).
		// Set for the async/pre-confirmed settle paths; lives a day to outlast a
		// pending Stripe confirmation.
		if ( ( $for_someone || $is_household_booking ) && 'error' !== $result['status'] && ! empty( $result['booking_id'] ) ) {
			$buyer_email = $for_someone ? $guest_email : '';
			$buyer_name  = $for_someone ? $guest_name  : '';
			if ( '' === $buyer_email ) {
				$current = wp_get_current_user();
				if ( $current && $current->exists() ) {
					$buyer_email = (string) $current->user_email;
					$buyer_name  = (string) $current->display_name;
				}
			}

			// The address the standard confirmation goes to (the booked client).
			if ( $for_someone ) {
				$booked_email = $recipient_email;
			} else {
				global $wpdb;
				$booked_email = (string) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT COALESCE( u.user_email, c.email ) FROM %i c"
						. " LEFT JOIN {$wpdb->users} u ON u.ID = c.user_id WHERE c.id = %d",
						DbTables::clients(),
						(int) $client_id
					)
				);
			}

			if ( '' !== $buyer_email && 0 !== strcasecmp( $buyer_email, (string) $booked_email ) ) {
				set_transient(
					'gather_grove_gift_purchaser_' . (int) $result['booking_id'],
					[ 'email' => $buyer_email, 'name' => $buyer_name ],
					DAY_IN_SECONDS
				);
			}
		}

		if ( 'error' === $result['status'] ) {
			// Split payment (rule 85): the card was captured before the booking
			// transaction ran, but the booking failed (most often a capacity race
			// where the last seat filled while Stripe processed the card). The
			// balance debit lived inside the rolled-back transaction, so only the
			// card needs unwinding — auto-refund it before returning the error.
			// (A waiver_required error still refunds + surfaces the waiver flow;
			// the buyer re-submits after signing and the card re-charges — the
			// same auth-then-refund churn purchase_and_book accepts.)
			if ( $pay_with_balance_and_card && '' !== $split_card_pi_id ) {
				$this->refund_split_card(
					$split_card_pi_id,
					$split_card_amount,
					(int) ( $client_id ?: 0 ),
					(string) ( $result['message'] ?? '' )
				);
			}

			// Waiver-required gate: return waiver content so the frontend
			// can render inline signing UI without a second request.
			//
			// Built by the SAME helper the course / pack / appointment rails
			// use (1.188.0). This site used to assemble the payload by hand and
			// so never carried `form_url`, which left a form-backed waiver on
			// a drop-in with a "Review & Sign" that had nowhere to go. The
			// helper also swaps the gate's internal client_id for the
			// short-lived signing credential (wp.org Round 7).
			if ( 'waiver_required' === ( $result['error_code'] ?? '' ) ) {
				return \GatherGrove\Booking\Services\WaiverService::rest_waiver_required_error(
					array_map( 'intval', (array) ( $result['data']['waiver_ids'] ?? [] ) ),
					(int) ( $result['data']['class_id'] ?? 0 ),
					(int) ( $result['data']['client_id'] ?? 0 ),
					'',
					(array) ( $result['data']['entry_refusals'] ?? [] )
				);
			}

			// Intake-required gate (spec §4.2): return the form identity so the
			// frontend can reveal/render the intake step inline and replay the
			// original payload with intake_entry_uuid attached — the same
			// intercept-and-replay arc as the waiver flow above.
			if ( 'intake_required' === ( $result['error_code'] ?? '' ) ) {
				return \GatherGrove\Booking\Services\IntakeService::rest_intake_required_error(
					(string) ( $result['data']['intake_type'] ?? '' ),
					(int) ( $result['data']['intake_post_id'] ?? 0 ),
					(string) ( $result['message'] ?? '' )
				);
			}

			// Membership-required gate: surface a richer error shape so the
			// frontend can render plan names and the correct CTA URLs.
			if ( 'membership_required' === ( $result['error_code'] ?? '' ) ) {
				$required_ids = array_map( 'intval', (array) ( $result['data']['required_package_ids'] ?? [] ) );
				$plan_names   = [];
				foreach ( $required_ids as $pid ) {
					$post = get_post( $pid );
					if ( $post instanceof \WP_Post && 'ggrove_package' === $post->post_type ) {
						$plan_names[] = html_entity_decode( $post->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
					}
				}

				$memberships_url = (string) \GatherGrove\Booking\Admin\Settings\SettingsManager::get( 'general.memberships_page_url', '' );
				$my_account_url  = (string) \GatherGrove\Booking\Admin\Settings\SettingsManager::get( 'general.my_account_page_url', '' );

				$message = ! empty( $plan_names )
					? sprintf(
						/* translators: %s: comma/or-joined membership plan names */
						__( 'This class requires a %s membership.', 'gather-grove-booking' ),
						implode( ' ' . __( 'or', 'gather-grove-booking' ) . ' ', $plan_names )
					)
					: $result['message'];

				return new \WP_Error(
					'gg_membership_required',
					$message,
					[
						'status'           => 403,
						'error_code'       => 'membership_required',
						'required_plans'   => $plan_names,
						'memberships_url'  => $memberships_url,
						'my_account_url'   => $my_account_url,
						'is_logged_in'     => is_user_logged_in(),
					]
				);
			}

			// Application gate (workspace spec §5.1): 403 like the membership
			// gate — the booking-form widget renders the Apply panel up front,
			// so this is the server-authoritative backstop for direct calls.
			if ( in_array( (string) ( $result['error_code'] ?? '' ), [ 'application_required', 'application_pending', 'application_declined' ], true ) ) {
				return new \WP_Error(
					'gg_' . $result['error_code'],
					$result['message'],
					[
						'status'     => 403,
						'error_code' => $result['error_code'],
						'data'       => $result['data'] ?? [],
					]
				);
			}

			return new \WP_Error(
				'gg_booking_failed',
				$result['message'],
				[ 'status' => 422 ]
			);
		}

		$response_data = [
			'status'     => $result['status'],
			'booking_id' => $result['booking_id'],
			// Audit D5-1 full fix: the uuid is the browser's proof-of-creation
			// for the unauthenticated payment-failure cleanup (numeric ids are
			// no longer accepted on that path — they're enumerable).
			'booking_uuid' => (string) ( $result['data']['uuid'] ?? '' ),
			'message'    => $result['message'],
		];

		// A requires-approval booking (D1 F6) is a SUCCESS whose payment still
		// settles normally (charge-then-refund contract) — only the client
		// confirmation email defers until approval (F7 guard below).
		$booking_created = in_array( $result['status'], [ 'confirmed', 'pending_approval' ], true );

		// A session credit paid this booking (BookingService Step 7a; audit
		// 2026-11 C1). The stored row is the authority: nothing is owed, so no
		// PaymentIntent is minted and the browser is given nothing to charge.
		// Before this check the card was charged for the full price on top of
		// the credit. Nothing was paid either, so a promo code is not spent.
		$credit_paid = $booking_created
			&& 'session_credit' === (string) ( $result['data']['payment_method'] ?? '' );
		if ( $credit_paid ) {
			$payment_required                    = false;
			$response_data['payment_status']      = 'free';
			$response_data['session_credit_used'] = true;
			if ( 'confirmed' === $result['status'] ) {
				$response_data['message'] = __( 'Booking confirmed. Your session credit was used, so nothing was charged.', 'gather-grove-booking' );
			}
		}

		// Optional permissions (rule 247), recorded for the person booked once
		// the booking exists — never a condition of it. Not for a gift: the
		// recipient answers for themselves. A guest (no sign-in) may give a
		// first answer but never change one on file.
		if ( $booking_created && ! $for_someone && null !== $request->get_param( 'consent_answers' ) ) {
			global $wpdb;
			$consent_actor     = get_current_user_id();
			$consent_client_id = (int) ( $client_id ?? 0 );
			if ( $consent_client_id <= 0 && ! empty( $result['booking_id'] ) ) {
				$consent_client_id = (int) $wpdb->get_var(
					$wpdb->prepare( 'SELECT client_id FROM %i WHERE id = %d', DbTables::bookings(), (int) $result['booking_id'] )
				);
			}
			\GatherGrove\Booking\Services\OptionalConsents::record_quietly(
				$consent_client_id,
				$request->get_param( 'consent_answers' ),
				\GatherGrove\Booking\Services\OptionalConsents::SOURCE_BOOKING,
				$consent_actor,
				$consent_actor <= 0
			);
		}

		// Alt payment methods (spec §4): hand the browser what to show — the
		// Venmo link, the Zelle recipient, the Other instructions — so the
		// success state becomes a pay panel. Read back from the stored row,
		// so a demo / free resolution inside BookingService yields nothing.
		if ( $booking_created && '' !== $alt_method ) {
			$alt_payment = AltPayments::for_booking( (int) $result['booking_id'] );
			if ( null !== $alt_payment ) {
				$response_data['alt_payment'] = $alt_payment;
			}
		}

		// Split payment success (rule 85): the card was captured pre-booking and
		// the balance portion was debited inside BookingService's transaction
		// (logged there as a non-revenue balance_debit — gift-card / credit money
		// was already recognized when it was funded). Here we record only the CARD
		// portion as new revenue, and stamp the PaymentIntent id for webhook
		// reconciliation + later refunds. BookingService already fired
		// payment_confirmed (status 'paid'), so the confirmation email is handled.
		if ( $booking_created && $pay_with_balance_and_card && '' !== $split_card_pi_id ) {
			$booking_id = (int) $result['booking_id'];
			$this->store_payment_intent_id( $booking_id, $split_card_pi_id );

			TransactionService::log(
				'booking_payment',
				(int) ( $client_id ?: 0 ),
				$split_card_amount,
				[
					'booking_id'     => $booking_id,
					'stripe_id'      => $split_card_pi_id,
					'payment_method' => 'stripe',
					'description'    => sprintf(
						/* translators: 1: card amount, 2: balance amount */
						__( 'Split payment — %1$s by card, %2$s from account balance.', 'gather-grove-booking' ),
						number_format( $split_card_amount, 2 ),
						number_format( $split_balance_amt, 2 )
					),
				]
			);

			$response_data['payment_status'] = 'completed';
		}

		// If payment required and the booking was created, handle payment —
		// including pending_approval rows, whose charge settles now and is
		// refunded automatically only if the studio later rejects.
		if ( $booking_created && $payment_required ) {
			$booking_id = $result['booking_id'];

			if ( ! empty( $payment_intent_id ) ) {
				// Payment already confirmed client-side. This endpoint is public
				// (permission_callback => '__return_true'), so a caller-supplied
				// PaymentIntent id is UNTRUSTED input — verify it with Stripe
				// before marking the booking paid, or a crafted request could
				// mint a free confirmed booking + a phantom revenue row. Require
				// it to have actually succeeded, to cover the expected amount, to
				// be in the right currency, to carry this session in its metadata
				// (create_payment_intent stamps session_id below), and to not be a
				// replay of a PI already consumed by another booking. Fails closed.
				$verdict = \GatherGrove\Booking\Payments\PaymentIntentVerifier::verify(
					(string) $payment_intent_id,
					(float) $amount,
					(string) $currency,
					[ 'session_id' => (string) $session_id ]
				);
				$replayed = \GatherGrove\Booking\Payments\PaymentIntentVerifier::already_consumed(
					(string) $payment_intent_id,
					(int) $booking_id
				);

				if ( ! $verdict['ok'] || $replayed ) {
					// Release the seat we optimistically held — no money settled.
					( new BookingService() )->cancel_booking(
						(int) $booking_id,
						'PaymentIntent verification failed: ' . ( $replayed ? 'replayed' : $verdict['error'] )
					);
					Logger::warning( 'Rejected booking with unverifiable payment_intent_id', [
						'booking_id'        => (int) $booking_id,
						'session_id'        => (int) $session_id,
						'payment_intent_id' => (string) $payment_intent_id,
						'reason'            => $replayed ? 'replayed' : $verdict['error'],
					] );
					return new \WP_Error(
						'gg_payment_unverified',
						__( 'We could not confirm your payment. Please try booking again.', 'gather-grove-booking' ),
						[ 'status' => 402 ]
					);
				}

				// Payment verified — mark completed immediately.
				global $wpdb;
				$wpdb->update(
					DbTables::bookings(),
					[
						'payment_status'           => 'completed',
						'transaction_id'           => $payment_intent_id,
						'stripe_payment_intent_id' => $payment_intent_id,
						'amount_paid'              => number_format( $amount, 2, '.', '' ),
						'updated_at'               => current_time( 'mysql', true ),
					],
					[ 'id' => $booking_id ],
					[ '%s', '%s', '%s', '%s', '%s' ],
					[ '%d' ]
				);

				$response_data['payment_status'] = 'completed';

				// Payment just settled — fire the action so the confirmation
				// email goes out. BookingService skipped this at insert time
				// because payment_status was 'pending'. The Stripe webhook
				// guards against double-processing by returning early when
				// payment_status is already 'completed', so only one of these
				// paths will actually dispatch the email for a given booking.
				//
				// Approval gate (audit D1 F7): pending_approval bookings defer
				// the client confirmation until ApprovalService::approve() —
				// the same guard the webhook path applies. Without this, a
				// card-paid booking on a requires-approval class emailed
				// "confirmed" immediately, defeating the deferred contract.
				if ( 'pending_approval' !== $result['status'] ) {
					do_action(
						'gather_grove_booking_payment_confirmed',
						$booking_id,
						$session_id,
						$client_id ?: 0,
						'completed'
					);
				}

				// Bundle-handshakes §2.8 activity stream — `session.booked`
				// fires alongside the payment-confirmed hook on the
				// pre-confirmed-PI path.
				\GatherGrove\Booking\Services\ActivityEmitter::session_booked(
					\GatherGrove\Booking\Services\ActivityEmitter::resolve_user_id_from_client_id( (int) ( $client_id ?: 0 ) ),
					$session_id,
					$booking_id
				);

				// Record the revenue row so Reports reconcile (rule 32).
				// Mirrors the Stripe-webhook settlement path; idempotent, so
				// settling inline here AND a later webhook retry never
				// double-count the same booking.
				TransactionService::record_booking_payment(
					(int) $booking_id,
					(int) ( $client_id ?: 0 ),
					(float) $amount,
					(string) $payment_intent_id,
					sprintf(
						/* translators: %d: booking ID */
						__( 'Booking payment (#%d)', 'gather-grove-booking' ),
						(int) $booking_id
					),
					(string) $currency
				);

					// Apply promo after settle (grant-aware — one redemption per
					// family order, every member's discount logged).
					$this->apply_promo_after_settle(
						$promo_id,
						$promo_result,
						$promo_is_grant,
						$promo_grant_order_id,
						$buyer_email,
						$buyer_client_id,
						(int) ( $client_id ?: 0 ),
						$booking_id
					);
			} else {
				// Create new PaymentIntent for client-side confirmation.
				$gateway = PaymentManager::get_active();

				// The code rides on the intent and is counted by the
				// payment_intent.succeeded webhook once the card is confirmed —
				// never here, where the card has not been charged yet (rule 67:
				// an abandoned or declined card must not spend a use).
				$intent_result = $gateway->create_payment_intent(
					$amount,
					$currency,
					array_merge(
						[
							'booking_id' => (string) $booking_id,
							'session_id' => (string) $session_id,
							'plugin'     => 'gather-grove-booking',
						],
						$this->promo_intent_metadata( $promo_id, $promo_result, $promo_is_grant, $promo_grant_order_id, $buyer_email, $buyer_client_id )
					)
				);

				if ( $intent_result['success'] ) {
					// Store payment intent ID on the booking for webhook reconciliation.
					$this->store_payment_intent_id( $booking_id, $intent_result['payment_intent_id'] );

					$response_data['client_secret']     = $intent_result['client_secret'];
					$response_data['payment_intent_id'] = $intent_result['payment_intent_id'];
					$response_data['amount']            = $amount;
					$response_data['currency']          = $currency;
				} else {
					// Payment intent creation failed — cancel the booking to release the seat.
					$service->cancel_booking( $booking_id, 'Payment intent creation failed.' );

					Logger::error( 'BookingsController: payment intent creation failed', [
						'booking_id' => $booking_id,
						'error'      => $intent_result['error'],
					] );

					return new \WP_Error(
						'gg_payment_intent_failed',
						__( 'Payment could not be initiated. Please try again.', 'gather-grove-booking' ),
						[ 'status' => 502 ]
					);
				}
			}
		}

		// Nothing left to confirm — free after the code, studio credit (or
		// book now, pay later against it), pay at the door, a split whose card
		// is already captured: the seat is reserved, so the code is counted now.
		// Only a booking that exists counts (a waitlist place has no seat).
		if ( ! $payment_required && $booking_created && ! $credit_paid ) {
			$this->apply_promo_after_settle(
				$promo_id,
				$promo_result,
				$promo_is_grant,
				$promo_grant_order_id,
				$buyer_email,
				$buyer_client_id,
				(int) ( $client_id ?: 0 ),
				(int) ( $result['booking_id'] ?? 0 )
			);
		}

		return new \WP_REST_Response( $response_data, 'confirmed' === $result['status'] ? 201 : 200 );
	}

	/**
	 * Applies a promo after a booking settles — aware of the Family Promo grant.
	 *
	 * Single-mode (no grant): applies once for this booking, exactly as before.
	 * Grant mode (multi-member family order, Option A): every member logs its own
	 * promo_discount transaction (rule 69 — reporting shows the whole family's
	 * discount), but PromoCodeService::apply() — the redemption side-effect
	 * (uses++ + gg_promo_redemptions row) — fires EXACTLY ONCE per order, claimed
	 * by the first member to settle via PromoGrantService::claim_apply(). That is
	 * "one redemption, whole family discounted." No-op when no valid promo is set.
	 */
	private function apply_promo_after_settle(
		int $promo_id,
		?array $promo_result,
		bool $is_grant,
		string $grant_order_id,
		string $buyer_email,
		int $buyer_client_id,
		int $client_id,
		int $booking_id
	): void {
		if ( $promo_id <= 0 || ! $promo_result || empty( $promo_result['valid'] ) ) {
			return;
		}

		PromoCodeService::record_booking_promo(
			$booking_id,
			$client_id,
			$promo_id,
			(float) $promo_result['discount'],
			$buyer_email,
			$buyer_client_id,
			$is_grant ? $grant_order_id : ''
		);
	}

	/**
	 * The code a card booking carries on its PaymentIntent, for the settle
	 * webhook to count (PromoCodeService::record_booking_promo_from_intent()).
	 *
	 * @param array<string, mixed>|null $promo_result
	 * @return array<string, string>
	 */
	private function promo_intent_metadata( int $promo_id, ?array $promo_result, bool $is_grant, string $grant_order_id, string $buyer_email, int $buyer_client_id ): array {
		if ( $promo_id <= 0 || ! $promo_result || empty( $promo_result['valid'] ) ) {
			return [];
		}

		return PromoCodeService::booking_intent_metadata(
			$promo_id,
			(float) $promo_result['discount'],
			$buyer_email,
			$buyer_client_id,
			$is_grant ? $grant_order_id : ''
		);
	}

	/**
	 * GET /gather-grove/v1/bookings/(?P<id>\d+)
	 *
	 * @param \WP_REST_Request $request
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_booking( \WP_REST_Request $request ) {
		$booking_id = Booking::resolve_handle( $request->get_param( 'id' ) );

		$service = new BookingService();
		$booking = $service->get_booking( $booking_id );

		if ( null === $booking ) {
			return new \WP_Error(
				'gg_booking_not_found',
				__( 'Booking not found.', 'gather-grove-booking' ),
				[ 'status' => 404 ]
			);
		}

		return new \WP_REST_Response( (array) $booking, 200 );
	}

	/**
	 * POST /gather-grove/v1/bookings/(?P<id>\d+)/cancel
	 *
	 * @param \WP_REST_Request $request
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function cancel_booking( \WP_REST_Request $request ) {
		$booking_id = Booking::resolve_handle( $request->get_param( 'id' ) );
		$reason     = sanitize_textarea_field( (string) $request->get_param( 'reason' ) );

		// The cancellation window is enforced here (1.184.0, rule 162). Until
		// now `booking.cancellation_window_hours` was only quoted in emails:
		// every self-cancel was "on time", even at the door. Inside the window
		// it is a late cancel — seat released, nothing refunded (rule 156).
		//
		// A card booking whose payment never settled is not a cancellation at
		// all: it is the booking widget releasing the seat after the card
		// failed or 3-D Secure was abandoned. Counting that as a late cancel
		// put "late_cancel" in reports for people who never booked.
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT s.start_datetime, s.class_id, b.payment_method, b.payment_status FROM %i b JOIN %i s ON s.id = b.session_id WHERE b.id = %d',
				DbTables::bookings(),
				DbTables::sessions(),
				$booking_id
			)
		);
		$start          = (string) ( $row->start_datetime ?? '' );
		$unpaid_attempt = $row && 'stripe' === (string) $row->payment_method && 'pending' === (string) $row->payment_status;
		// The booking's own refund terms (rule 184): a class may carry its own
		// window, destination and late-cancel fee.
		$terms   = \GatherGrove\Booking\Services\RefundTerms::for_class( (int) ( $row->class_id ?? 0 ) );
		$is_late = ! $unpaid_attempt && \GatherGrove\Booking\Services\RefundTerms::is_late( $terms, $start );

		// "Client's choice" terms: the client picked credit or a refund in the
		// cancel prompt. Any other terms ignore the pick.
		$choice = sanitize_key( (string) $request->get_param( 'refund_to' ) );
		$opts   = [
			'refund_to'   => in_array( $choice, [ 'credit', 'card' ], true ) ? $choice : null,
			// A client's own late cancel: under a late-cancel fee the rest of
			// the money comes back (rule 184).
			'late_refund' => true,
		];

		$service = new BookingService();
		\GatherGrove\Booking\Services\CancellationRefund::$last = null;
		$success = $is_late
			? $service->late_cancel_booking( $booking_id, $reason, get_current_user_id(), true, $opts )
			: $service->cancel_booking( $booking_id, $reason, get_current_user_id(), true, $opts );

		if ( ! $success ) {
			return new \WP_Error(
				'gg_cancel_failed',
				__( 'Booking could not be cancelled.', 'gather-grove-booking' ),
				[ 'status' => 422 ]
			);
		}

		$refund   = \GatherGrove\Booking\Services\CancellationRefund::$last;
		$failed   = is_array( $refund ) && 'error' === ( $refund['status'] ?? '' );
		$returned = ! $failed && is_array( $refund ) && '' !== ( $refund['message'] ?? '' );
		if ( ! $is_late ) {
			$message = __( 'Booking cancelled.', 'gather-grove-booking' );
		} elseif ( \GatherGrove\Booking\Services\RefundTerms::late_refunds( $terms ) ) {
			$message = sprintf(
				/* translators: %d: late-cancel fee percent */
				__( 'Booking cancelled. Because it was within the cancellation window, this counts as a late cancel and a %d%% late-cancel fee was kept.', 'gather-grove-booking' ),
				(int) $terms['late_fee_percent']
			);
		} else {
			$message = __( 'Booking cancelled. Because it was within the cancellation window, this counts as a late cancel and nothing is refunded.', 'gather-grove-booking' );
		}
		if ( $returned ) {
			$message .= ' ' . $refund['message'];
		} elseif ( $failed ) {
			// Never a gateway's raw error text; the details are logged.
			$message .= ' ' . __( 'We could not return your payment automatically — please contact the studio so they can refund it.', 'gather-grove-booking' );
		}

		return new \WP_REST_Response(
			[
				'success'     => true,
				'late_cancel' => $is_late,
				'refund'      => $refund,
				'message'     => $message,
			],
			200
		);
	}

	/**
	 * POST /gather-grove/v1/waitlist/(?P<id>\d+)/leave
	 *
	 * Removes the current user from a waitlist they joined. Owner-gated:
	 * resolves the logged-in user to a gg_clients.id and passes it to
	 * WaitlistService::remove_entry() so users cannot leave each other's
	 * waitlist spots. Admin removal goes through the AttendancePage AJAX
	 * handler instead.
	 *
	 * @param \WP_REST_Request $request
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function leave_waitlist( \WP_REST_Request $request ) {
		$waitlist_id = Waitlist::resolve_handle( $request->get_param( 'id' ) );

		if ( $waitlist_id <= 0 ) {
			return new \WP_Error(
				'gg_invalid_waitlist_id',
				__( 'A valid waitlist ID is required.', 'gather-grove-booking' ),
				[ 'status' => 400 ]
			);
		}

		$user_id   = get_current_user_id();
		$client_id = $user_id > 0 ? ClientService::get_or_create( $user_id ) : 0;

		if ( $client_id <= 0 ) {
			return new \WP_Error(
				'gg_not_logged_in',
				__( 'You must be logged in to leave the waitlist.', 'gather-grove-booking' ),
				[ 'status' => 401 ]
			);
		}

		$service = new WaitlistService();
		$removed = $service->remove_entry( $waitlist_id, $client_id );

		if ( ! $removed ) {
			return new \WP_Error(
				'gg_waitlist_remove_failed',
				__( 'Could not leave the waitlist. The entry may no longer exist.', 'gather-grove-booking' ),
				[ 'status' => 404 ]
			);
		}

		return new \WP_REST_Response(
			[
				'status'      => 'removed',
				'waitlist_id' => $waitlist_id,
				'message'     => __( 'You have been removed from the waitlist.', 'gather-grove-booking' ),
			],
			200
		);
	}

	/**
	 * GET /gather-grove/v1/sessions/(?P<id>\d+)/availability
	 *
	 * Public endpoint — returns a live seat count snapshot for the given session.
	 * Non-locking read via CapacityService — not to be used for booking decisions.
	 *
	 * @param \WP_REST_Request $request
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_session_availability( \WP_REST_Request $request ) {
		$session_id = Session::resolve_handle( $request->get_param( 'id' ) );

		$status = CapacityService::get_session_status( $session_id );

		if ( '' === $status['status'] ) {
			return new \WP_Error(
				'gg_session_not_found',
				__( 'Session not found.', 'gather-grove-booking' ),
				[ 'status' => 404 ]
			);
		}

		return new \WP_REST_Response( $status, 200 );
	}

	// ---------------------------------------------------------------------------
	// Permission callbacks
	// ---------------------------------------------------------------------------

	/**
	 * Permission check for single-booking endpoints.
	 *
	 * Allows access when the current user owns the booking or has manage capability.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function can_access_booking( \WP_REST_Request $request ): bool {
		$booking_id = Booking::resolve_handle( $request->get_param( 'id' ) );

		if ( current_user_can( 'gg_manage_bookings' ) ) {
			return true;
		}

		// Whoever holds the booking's emailed manage link (§4.3).
		$token = (string) $request->get_param( 'token' );
		if ( '' !== $token && $booking_id > 0 && \GatherGrove\Booking\Services\ManageLink::verify( $booking_id, $token ) ) {
			return true;
		}

		$current_user_id = get_current_user_id();

		// Allow unauthenticated cancellation of a specific booking when the
		// request comes via the JS payment-failure cleanup path. Ownership is
		// proved by POSSESSION OF THE UUID (audit D5-1 full fix): the uuid is
		// only ever handed to the browser that created the booking, and it is
		// unguessable — so unlike the old numeric-id path, bookings cannot be
		// enumerated (1, 2, 3, …) and other people's rows can't be viewed
		// (PII) or cancelled. Belt-and-braces, the booking must ALSO still be
		// 'pending' (never settled) — the only state the failed-payment
		// cleanup legitimately touches (the 1.52.1 mitigation).
		if ( 0 === $current_user_id ) {
			if ( ! Uuid::looks_like( $request->get_param( 'id' ) ) ) {
				return false;
			}
			if ( $booking_id > 0 ) {
				global $wpdb;
				$booking_check = $wpdb->get_row(
					$wpdb->prepare(
						"SELECT id, payment_status, client_id FROM %i WHERE id = %d",
						DbTables::bookings(),
						$booking_id
					)
				);
				if ( $booking_check && 'pending' === $booking_check->payment_status ) {
					return true;
				}
			}
			return false;
		}

		$service = new BookingService();
		$booking = $service->get_booking( $booking_id );

		if ( null === $booking ) {
			return false;
		}

		$current_gg_client_id = ClientService::get_or_create( $current_user_id );

		return (int) $booking->client_id === $current_gg_client_id;
	}

	// ---------------------------------------------------------------------------
	// Private helpers
	// ---------------------------------------------------------------------------

	/**
	 * Validates the funding source (pack + balance) for a self or household-member
	 * booking and resolves the balance debit target (Phase 2, spec §4.2).
	 *
	 * The booking row keys on $booking_client_id (the booked person — self or a
	 * managed member). A pack / balance may fund it when it belongs to that
	 * person, OR — for a member booking — to the actor (the payer spending their
	 * own resource on the member, already authorised via can_manage when
	 * $is_household_booking is true). The actor's pack on a member must be a class
	 * pack, never a membership (rule 41 / §4.3 — memberships stay self-only).
	 *
	 * This also closes the pre-existing gap where any client_package_id could be
	 * submitted without an ownership check: a pack owned by neither the booked
	 * client nor (for member bookings) the actor is now rejected.
	 *
	 * @param int|null $booking_client_id   gg_clients.id the booking is for (null = guest).
	 * @param int|null $actor_client_id     The logged-in actor's gg_clients.id (null = guest).
	 * @param bool     $is_household_booking True when booking for a managed member (can_manage already verified).
	 * @param int|null $client_package_id   Submitted pack row id (gg_client_packages.id), or null.
	 * @param bool     $pay_with_balance     True when payment_method='balance'.
	 * @param int      $submitted_balance_client_id The balance_client_id from the request (0 = default).
	 *
	 * @return array{balance_client_id: int, package_client_id: int}|\WP_Error
	 *         package_client_id is the verified owner of the submitted pack (0
	 *         when no pack was submitted) — BookingService scopes the deduction
	 *         to it (audit B2).
	 */
	private function gate_household_funding(
		?int $booking_client_id,
		?int $actor_client_id,
		bool $is_household_booking,
		?int $client_package_id,
		bool $pay_with_balance,
		int $submitted_balance_client_id
	) {
		global $wpdb;

		$booking_client_id = (int) $booking_client_id;
		$package_client_id = 0;

		// --- Pack ownership gate ---
		if ( ! empty( $client_package_id ) && $client_package_id > 0 ) {
			$pkg_row = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT client_id, package_id FROM %i WHERE id = %d",
					DbTables::client_packages(),
					$client_package_id
				)
			);

			if ( ! $pkg_row ) {
				return new \WP_Error(
					'gg_package_unavailable',
					__( 'The selected pass is no longer available.', 'gather-grove-booking' ),
					[ 'status' => 400 ]
				);
			}

			$pkg_owner = (int) $pkg_row->client_id;

			// A pass belongs to an account. When the booker isn't signed in —
			// a true guest, or (far more common) a logged-in visitor whose WP
			// session / REST nonce lapsed so an authenticated submit arrived as
			// a guest — there is no account to match the pass against. Say
			// "log in" rather than implying the pass itself is unusable, and
			// hand the front-end a code it can turn into a login prompt.
			if ( $booking_client_id <= 0 && empty( $actor_client_id ) ) {
				$this->log_pass_gate_denial( 'gg_pass_login_required', $booking_client_id, $actor_client_id, (int) $client_package_id, $pkg_owner );
				return new \WP_Error(
					'gg_pass_login_required',
					__( 'Please log in to use your class pass.', 'gather-grove-booking' ),
					[ 'status' => 401 ]
				);
			}

			if ( $pkg_owner === $booking_client_id ) {
				// The booked person's own pack (self, or a member's own). Always
				// allowed — including a member self-using their own membership.
				$ok = true;
			} elseif ( $is_household_booking && $actor_client_id && $pkg_owner === (int) $actor_client_id ) {
				// The payer's pack spent on the member — class packs only.
				$pkg_type = get_post_meta( (int) $pkg_row->package_id, 'gg_package_type', true );
				if ( 'membership' === $pkg_type ) {
					return new \WP_Error(
						'gg_membership_not_transferable',
						__( 'Memberships cannot be used to book for a household member. Use a class pack, account balance, or pay by card.', 'gather-grove-booking' ),
						[ 'status' => 400 ]
					);
				}
				$ok = true;
			} else {
				$ok = false;
			}

			if ( ! $ok ) {
				$this->log_pass_gate_denial( 'gg_package_owner_invalid', $booking_client_id, $actor_client_id, (int) $client_package_id, $pkg_owner );
				return new \WP_Error(
					'gg_package_owner_invalid',
					__( "You can't use that pass for this booking.", 'gather-grove-booking' ),
					[ 'status' => 403 ]
				);
			}

			$package_client_id = $pkg_owner;
		}

		// --- Balance owner gate ---
		// Default debit target is the booked client (0 → BookingService falls
		// back to client_id). Only the actor's OWN balance may be spent on a
		// member, and only for a household booking the actor can manage.
		$balance_client_id = 0;
		if ( $pay_with_balance && $submitted_balance_client_id > 0 && $submitted_balance_client_id !== $booking_client_id ) {
			if ( $is_household_booking && $actor_client_id && $submitted_balance_client_id === (int) $actor_client_id ) {
				$balance_client_id = (int) $actor_client_id;
			} else {
				return new \WP_Error(
					'gg_balance_owner_invalid',
					__( "You can't use that account's balance for this booking.", 'gather-grove-booking' ),
					[ 'status' => 403 ]
				);
			}
		}

		return [
			'balance_client_id' => $balance_client_id,
			'package_client_id' => $package_client_id,
		];
	}

	/**
	 * Diagnostic: record why a submitted pass was rejected, with just enough
	 * auth context to tell "truly logged out" apart from "was logged in but the
	 * session / REST nonce lapsed so the submit arrived unauthenticated" — the
	 * ambiguous case behind the customer report this gate now handles. Warning
	 * level so it reaches the production log without WP_DEBUG. No secrets: only
	 * ids, booleans, and the cookie's own username/expiry — never a token.
	 *
	 * @param string   $code              The WP_Error code being returned.
	 * @param int      $booking_client_id gg_clients.id the booking is for (0 = guest).
	 * @param int|null $actor_client_id   The logged-in actor's gg_clients.id.
	 * @param int      $client_package_id Submitted pass row id.
	 * @param int      $pkg_owner         gg_clients.id that owns the pass.
	 */
	private function log_pass_gate_denial( string $code, int $booking_client_id, ?int $actor_client_id, int $client_package_id, int $pkg_owner ): void {
		$cookie = function_exists( 'wp_parse_auth_cookie' ) ? wp_parse_auth_cookie( 'logged_in' ) : false;
		$nonce  = isset( $_SERVER['HTTP_X_WP_NONCE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_WP_NONCE'] ) ) : '';

		Logger::warning(
			'Pass funding gate denied',
			[
				'code'                => $code,
				'client_package_id'   => $client_package_id,
				'pkg_owner'           => $pkg_owner,
				'booking_client_id'   => $booking_client_id,
				'actor_client_id'     => (int) $actor_client_id,
				'current_user_id'     => get_current_user_id(),
				'is_user_logged_in'   => is_user_logged_in() ? 1 : 0,
				// Did the browser send a logged-in cookie, and for whom / still valid?
				'auth_cookie_sent'    => $cookie ? 1 : 0,
				'auth_cookie_user'    => is_array( $cookie ) ? ( $cookie['username'] ?? '' ) : '',
				'auth_cookie_expired' => ( is_array( $cookie ) && isset( $cookie['expiration'] ) ) ? ( (int) $cookie['expiration'] < time() ? 1 : 0 ) : '',
				// Was a REST nonce sent at all? Deliberately NOT re-verified here —
				// this is a log line, not a gate, and a stray wp_verify_nonce()
				// outside an authorization path is exactly the kind of stray nonce
				// logic that gets misread as one. The lapsed-session case is
				// already legible without it: auth_cookie_sent=1 alongside
				// is_user_logged_in=0 IS the signature of a session WP refused.
				'rest_nonce_sent'     => '' !== $nonce ? 1 : 0,
			]
		);
	}

	/**
	 * Splits a booking amount between available studio credit and a card charge.
	 *
	 * Single source of truth for the split math — used by the booking flow and by
	 * BookingFormWidget's payment-option label so the two never disagree.
	 *
	 * @param float $amount            The full price to settle (post promo / group / PWYW).
	 * @param float $available_balance The debit target's current studio credit.
	 *
	 * @return array{mode:string,balance:float,card:float} mode is:
	 *   - 'balance' — credit covers the whole price (card = 0).
	 *   - 'card'    — no usable credit (balance = 0; caller decides what to do).
	 *   - 'split'   — credit covers part, the card covers the rest. Honors
	 *                 Stripe's $0.50 floor (rule 23): a sub-50¢ remainder rounds
	 *                 up to 50¢ on the card, pulling a few cents less from balance
	 *                 (the buyer keeps slightly more credit; the total is unchanged).
	 */
	public static function split_portions( float $amount, float $available_balance ): array {
		return \GatherGrove\Booking\Payments\BalanceCheckout::portions( $amount, $available_balance );
	}


	/**
	 * Charges the card portion of a split (balance + card) booking, synchronously.
	 *
	 * Mirrors PackagesController::purchase_and_book / GiftCardsController (rule 85):
	 * a manual-confirmation PaymentIntent, captured before the booking is created
	 * so the money is definitively in hand. When $existing_pi_id is supplied (the
	 * 3DS/SCA resubmit after the browser ran handleCardAction), the PaymentIntent
	 * is retrieved + verified instead of created — its actual amount becomes the
	 * authoritative card portion.
	 *
	 * @return array{result:string,payment_intent_id?:string,client_secret?:string,card_amount?:float,wp_error?:\WP_Error}
	 *         result is 'succeeded' | 'requires_action' | 'error'.
	 */
	private function charge_split_card(
		float $card_amount,
		string $currency,
		string $payment_method_id,
		string $existing_pi_id,
		int $session_id
	): array {
		return \GatherGrove\Booking\Payments\BalanceCheckout::charge_card(
			$card_amount,
			$currency,
			$payment_method_id,
			$existing_pi_id,
			'split_booking',
			[ 'session_id' => (string) $session_id ]
		);
	}


	/**
	 * Refunds the captured card portion when a split booking fails after the
	 * charge (rule 85). The balance portion lived inside the rolled-back booking
	 * transaction, so only the card needs unwinding. Logs a 'refund' audit row;
	 * a refund-API failure is logged at ERROR level for manual follow-up.
	 */
	private function refund_split_card(
		string $pi_id,
		float $card_amount,
		int $client_id,
		string $reason
	): void {
		\GatherGrove\Booking\Payments\BalanceCheckout::refund_card( $pi_id, $card_amount, $client_id, $reason );
	}


	/**
	 * Returns the price for a session based on booking type and class meta.
	 *
	 * For package bookings the fee has already been paid; return 0.00.
	 *
	 * @param int         $session_id        Row ID in gg_sessions.
	 * @param string      $booking_type      dropin | package | membership | free.
	 * @param int|null    $client_package_id Client package row ID.
	 *
	 * @return float
	 */
	private function get_session_price( int $session_id, string $booking_type, ?int $client_package_id ): float {
		if ( 'package' === $booking_type && null !== $client_package_id ) {
			return 0.00;
		}

		if ( 'free' === $booking_type ) {
			return 0.00;
		}

		global $wpdb;

		$class_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT class_id FROM %i WHERE id = %d",
				DbTables::sessions(),
				$session_id
			)
		);

		if ( $class_id <= 0 ) {
			return 0.00;
		}

		if ( 'guest' !== $booking_type ) {
			// The same reader an added seat is priced by (rule 182).
			return ClassPrice::dropin_for_session( $class_id, $session_id, get_current_user_id() );
		}

		$price = (float) get_post_meta( $class_id, 'gg_class_price_guest', true );

		/** Filter the resolved session price before payment intent creation. */
		return (float) apply_filters( 'gather_grove_booking_price', $price, $session_id, get_current_user_id() );
	}

	/**
	 * Stores the Stripe PaymentIntent ID on the booking row.
	 *
	 * @param int    $booking_id         Row ID in gg_bookings.
	 * @param string $payment_intent_id  Stripe PaymentIntent ID (pi_...).
	 */
	private function store_payment_intent_id( int $booking_id, string $payment_intent_id ): void {
		global $wpdb;

		$wpdb->update(
			DbTables::bookings(),
			[
				'stripe_payment_intent_id' => $payment_intent_id,
				'updated_at'               => current_time( 'mysql', true ),
			],
			[ 'id' => $booking_id ]
		);
	}

	/**
	 * Whether this request can only result in a waitlist add, not a booking.
	 *
	 * The waitlist join shares this endpoint with real bookings and
	 * BookingService branches on session fullness, not on the form's
	 * action_type flag — so this check reads capacity server-side too.
	 * Trusting the client flag would let a real booking dodge the phone
	 * gate. Waitlist adds are non-financial and the waitlist row stores no
	 * phone, so the gate has nothing to protect on this path; requiring one
	 * rejected every joiner without a phone on file, because the waitlist
	 * form renders no phone field.
	 *
	 * A waitlist-promoted booker is the one exception: their held seat sits
	 * inside seats_taken so the session reads as full while they make a REAL
	 * booking — detected the same way BookingService does (a 'notified'
	 * waitlist row for this client or email) and kept behind the gate.
	 *
	 * @param int    $session_id  Session being requested.
	 * @param int    $client_id   Resolved client row id, 0 for guests.
	 * @param string $guest_email Submitted email ('' when absent).
	 */
	private function is_waitlist_join( int $session_id, int $client_id, string $guest_email ): bool {
		if ( $session_id <= 0 ) {
			return false;
		}

		global $wpdb;
		$session = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT capacity, seats_taken FROM %i WHERE id = %d",
				DbTables::sessions(),
				$session_id
			)
		);
		if ( ! $session || (int) $session->seats_taken < (int) $session->capacity ) {
			return false;
		}

		$has_held_seat = false;
		if ( $client_id > 0 ) {
			$has_held_seat = (bool) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT 1 FROM %i
					 WHERE session_id = %d AND client_id = %d AND status = 'notified'
					 LIMIT 1",
					DbTables::waitlist(),
					$session_id,
					$client_id
				)
			);
		}
		if ( ! $has_held_seat && '' !== $guest_email ) {
			$has_held_seat = (bool) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT 1 FROM %i
					 WHERE session_id = %d AND guest_email = %s AND status = 'notified'
					 LIMIT 1",
					DbTables::waitlist(),
					$session_id,
					$guest_email
				)
			);
		}

		return ! $has_held_seat;
	}

	/**
	 * Returns argument schema for the create-booking endpoint.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function get_create_booking_args(): array {
		return [
			'session_id' => [
				'required'          => true,
				'validate_callback' => fn( $v ) => is_numeric( $v ) && (int) $v > 0,
				'sanitize_callback' => 'absint',
			],
			'guest_first_name' => [
				'required'          => false,
				'sanitize_callback' => 'sanitize_text_field',
				'default'           => '',
			],
			'guest_last_name' => [
				'required'          => false,
				'sanitize_callback' => 'sanitize_text_field',
				'default'           => '',
			],
			'guest_email' => [
				'required'          => false,
				'sanitize_callback' => 'sanitize_email',
				'default'           => '',
			],
			'guest_phone' => [
				'required'          => false,
				'sanitize_callback' => 'sanitize_text_field',
				'default'           => '',
			],
			'booking_type' => [
				'required'          => false,
				'sanitize_callback' => 'sanitize_key',
				'default'           => 'dropin',
			],
			'client_package_id' => [
				'required'          => false,
				'sanitize_callback' => 'absint',
				'default'           => 0,
			],
			'group_size' => [
				'required'          => false,
				'sanitize_callback' => 'absint',
				'default'           => 1,
			],
			'chosen_amount' => [
				// Pay-What-You-Want (v0.7.70 / rule 135). Per-seat amount
				// the booker chose when the class has PWYW enabled.
				// String here so empty / missing reads naturally as "not
				// supplied" — the controller then falls back to the
				// class's suggested amount (ClassPrice::suggested(),
				// 1.259.0). Float validation happens inside
				// the bounds-check (rejected with gg_pwyw_below_min /
				// gg_pwyw_above_max).
				'required'          => false,
				'sanitize_callback' => 'sanitize_text_field',
				'default'           => '',
			],
			'notes' => [
				'required'          => false,
				'sanitize_callback' => 'sanitize_textarea_field',
				'default'           => '',
			],
			'payment_intent_id' => [
				'required'          => false,
				'sanitize_callback' => 'sanitize_text_field',
				'default'           => '',
			],
			'for_someone' => [
				'required'          => false,
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => false,
			],
			'recipient_name' => [
				'required'          => false,
				'sanitize_callback' => 'sanitize_text_field',
				'default'           => '',
			],
			'recipient_email' => [
				'required'          => false,
				'sanitize_callback' => 'sanitize_email',
				'default'           => '',
			],
			'book_for_client_id' => [
				// Family Accounts (Phase 1): book this session for a managed
				// household member (gg_clients.id). Authorization is enforced
				// server-side via ClientService::can_manage — never trust the
				// submitted id. Distinct from for_someone (one-off gift).
				'required'          => false,
				'sanitize_callback' => 'absint',
				'default'           => 0,
			],
			'balance_client_id' => [
				// Family Accounts (Phase 2, §4.2): when paying a member's booking
				// with the PAYER's own studio credit, the payer's gg_clients.id.
				// Re-validated server-side (must be the actor + can_manage the
				// member) — never trusted. 0 = booked client pays from own balance.
				'required'          => false,
				'sanitize_callback' => 'absint',
				'default'           => 0,
			],
			'tnc_accepted' => [
				'required'          => false,
				'sanitize_callback' => 'absint',
				'default'           => 0,
			],
			// Alt payment methods (docs/alt-payment-methods-spec.md §4): pay a
			// priced drop-in by Venmo / Zelle / the studio's Other method
			// instead of a card. Validated against the studio's settings in
			// create_booking(); an unknown or disabled value is a 400.
			'alt_method' => [
				'required'          => false,
				'sanitize_callback' => 'sanitize_key',
				'default'           => '',
			],
			'promo_id' => [
				'required'          => false,
				'sanitize_callback' => 'absint',
				'default'           => 0,
			],
			// Family Promo (Option A): signed grant token "{order_id}.{signature}"
			// sent per-member instead of promo_id. Resolved via PromoGrantService.
			'promo_grant' => [
				'required'          => false,
				'sanitize_callback' => 'sanitize_text_field',
				'default'           => '',
			],
		];
	}
}
