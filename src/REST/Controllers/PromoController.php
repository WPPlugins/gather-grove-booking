<?php
/**
 * REST controller for promo code validation.
 *
 * Route: POST /gather-grove/v1/promo/validate
 * Public endpoint — used by the checkout UI to validate promo codes.
 * Rate-limited by IP to prevent brute-force code guessing.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\REST\Controllers;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Models\GiftCard;
use GatherGrove\Booking\Models\PromoCode;
use GatherGrove\Booking\Utilities\CurrencyHelper;
use GatherGrove\Booking\Services\GiftCardService;
use GatherGrove\Booking\Services\ClientService;
use GatherGrove\Booking\Services\PromoCodeService;
use GatherGrove\Booking\Services\PromoGrantService;
use GatherGrove\Core\Support\ClientIp;

final class PromoController {

	private const NAMESPACE = 'gather-grove/v1';

	/**
	 * Registers REST routes for this controller.
	 */
	public function register_routes(): void {
		// Intentionally public (__return_true): promo codes must be validatable
		// by logged-out guests during checkout. The endpoint reveals only
		// whether a code is valid for a given amount/context (no private data),
		// re-validates everything server-side at apply time (never trusts the
		// client), and IP-rate-limits to 10 requests / 60s inside validate()
		// to deter code-guessing.
		register_rest_route( self::NAMESPACE, '/promo/validate', [
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'validate' ],
				'permission_callback' => '__return_true',
				'args'                => [
					'code' => [
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					],
					'context' => [
						'required'          => true,
						'sanitize_callback' => 'sanitize_key',
						'validate_callback' => function ( $value ): bool {
							// The PURCHASE being made — always one type. The code's
							// own applies_to may be a set (rule 170); validate()
							// asks PromoCode::applies_to_context() whether it admits this.
							return in_array( $value, PromoCode::TYPES, true );
						},
					],
					// Appointments (#181): the ggrove_service being booked. Carried
					// for parity with class_id / future per-service targeting;
					// validate() ignores it today (no per-service restriction).
					'service_id' => [
						'required'          => false,
						'sanitize_callback' => 'absint',
						'default'           => 0,
					],
					'amount' => [
						'required'          => true,
						'validate_callback' => function ( $value ): bool {
							return is_numeric( $value ) && (float) $value > 0;
						},
						'sanitize_callback' => function ( $value ): float {
							return (float) $value;
						},
					],
					'class_id' => [
						'required'          => false,
						'sanitize_callback' => 'absint',
						'default'           => 0,
					],
					// Packages / memberships / enrollment (1.164.0): the
					// ggrove_package being bought. Carries the package-restriction
					// gate, so a code locked to one product answers honestly here
					// instead of previewing a discount the purchase then refuses.
					'package_id' => [
						'required'          => false,
						'sanitize_callback' => 'absint',
						'default'           => 0,
					],
					'email' => [
						'required'          => false,
						'sanitize_callback' => 'sanitize_email',
						'default'           => '',
					],
					'quantity' => [
						'required'          => false,
						'sanitize_callback' => 'absint',
						'default'           => 1,
					],
				],
			],
		] );

		// Family Promo (Option A): issue a capped, single-redemption grant for a
		// multi-member family booking. Logged-in only (multi-member is a logged-in
		// payer flow, rule 126); the handler IP-rate-limits + validates the code
		// once, then PromoGrantService stores the server-side order.
		register_rest_route( self::NAMESPACE, '/promo/family-grant', [
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'family_grant' ],
				'permission_callback' => function (): bool {
					return is_user_logged_in();
				},
				'args'                => [
					'code'         => [
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					],
					'session_id'   => [
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
					'member_count' => [
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
					'amount'       => [
						'required'          => true,
						'validate_callback' => function ( $value ): bool {
							return is_numeric( $value ) && (float) $value > 0;
						},
						'sanitize_callback' => function ( $value ): float {
							return (float) $value;
						},
					],
				],
			],
		] );
	}

	/**
	 * POST /gather-grove/v1/promo/validate
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function validate( \WP_REST_Request $request ) {
		// Rate limiting by IP — max 10 attempts per 60 seconds.
		$ip_hash       = ClientIp::bucket();
		$transient_key = 'gather_grove_promo_rl_' . $ip_hash;
		$attempts      = (int) get_transient( $transient_key );

		if ( $attempts >= 10 ) {
			return new \WP_Error(
				'rate_limited',
				__( 'Too many attempts. Please wait a moment and try again.', 'gather-grove-booking' ),
				[ 'status' => 429 ]
			);
		}

		set_transient( $transient_key, $attempts + 1, 60 );

		$code     = (string) $request->get_param( 'code' );
		$context  = (string) $request->get_param( 'context' );
		$amount   = (float) $request->get_param( 'amount' );
		$class_id = absint( $request->get_param( 'class_id' ) );
		$email    = (string) $request->get_param( 'email' );
		$quantity = max( 1, absint( $request->get_param( 'quantity' ) ) );
		$package_id = absint( $request->get_param( 'package_id' ) );

		// Resolve email + client_id for logged-in users when not supplied.
		$client_id = 0;
		if ( is_user_logged_in() ) {
			$current = wp_get_current_user();
			if ( '' === $email && $current && $current->user_email ) {
				$email = $current->user_email;
			}
			global $wpdb;
			$client_id = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM %i WHERE user_id = %d",
					DbTables::clients(),
					$current->ID
				)
			);
		}

		// One box for both kinds of code (docs/gift-cards-everywhere-spec.md
		// D1): buyers type a gift card into the promo field first, every time.
		// A code that is a gift card is redeemed into the buyer's studio credit
		// right here, and the checkout then spends that credit.
		$gift_card = GiftCard::find_by_code( $code );
		if ( GiftCard::is_course_gift( $gift_card ) ) {
			// A course gift (rule 253) is a promo code for its own course,
			// never credit: check it as that code, or name its course.
			if ( (int) $gift_card->package_id !== $package_id ) {
				return new \WP_Error(
					'invalid_promo',
					GiftCardService::course_gift_message( $gift_card ),
					[ 'status' => 422, 'course_url' => GiftCardService::course_gift_url( $gift_card ) ]
				);
			}
			$code = (string) $gift_card->code;
		} elseif ( null !== $gift_card ) {
			return $this->redeem_gift_card_code( $code );
		}

		$result = PromoCodeService::validate( $code, $context, $amount, $class_id, $email, $client_id, $quantity, $package_id );

		if ( $result['valid'] ) {
			return new \WP_REST_Response( $result, 200 );
		}

		// An anonymous caller supplied the email, so a per-client answer would
		// tell them whether THAT address is an existing customer — or, for a
		// birthday code (1.178.0), which month that person was born in. One
		// message for every client-keyed gate; the booking re-validates anyway
		// (rule 68). A birthday code points them at signing in instead.
		if ( ! is_user_logged_in() && in_array( $result['reason'] ?? '', [ 'per_client_limit', 'new_clients_only' ], true ) ) {
			$result['message'] = __( 'This promo code cannot be applied to this order.', 'gather-grove-booking' );
		}
		if ( ! is_user_logged_in() && 'birthday_month' === ( $result['reason'] ?? '' ) ) {
			$result['message'] = __( 'This is a birthday code — sign in to your account to use it.', 'gather-grove-booking' );
		}

		return new \WP_Error(
			'invalid_promo',
			$result['message'],
			[ 'status' => 422 ]
		);
	}

	/**
	 * POST /gather-grove/v1/promo/family-grant
	 *
	 * Validates a promo ONCE for a whole family order and returns a signed,
	 * capped grant token the booking form then spends one slot from per member
	 * (Family Promo Option A — one redemption, every member discounted). See
	 * PromoGrantService for the security model.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function family_grant( \WP_REST_Request $request ) {
		// Shared IP rate limit with /promo/validate (anti brute-force).
		$ip_hash       = ClientIp::bucket();
		$transient_key = 'gather_grove_promo_rl_' . $ip_hash;
		$attempts      = (int) get_transient( $transient_key );

		if ( $attempts >= 10 ) {
			return new \WP_Error(
				'rate_limited',
				__( 'Too many attempts. Please wait a moment and try again.', 'gather-grove-booking' ),
				[ 'status' => 429 ]
			);
		}

		set_transient( $transient_key, $attempts + 1, 60 );

		$code         = (string) $request->get_param( 'code' );
		$session_id   = absint( $request->get_param( 'session_id' ) );
		$member_count = max( 1, absint( $request->get_param( 'member_count' ) ) );
		$amount       = (float) $request->get_param( 'amount' );

		global $wpdb;

		// Resolve class_id from the session (for restriction checks) — the same
		// lookup BookingsController uses for its promo validation.
		$class_id = 0;
		if ( $session_id > 0 ) {
			$class_id = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT class_id FROM %i WHERE id = %d",
					DbTables::sessions(),
					$session_id
				)
			);
		}

		// The PAYER is the redeemer (rule 82) — always the logged-in user.
		$current   = wp_get_current_user();
		$email     = ( $current && $current->user_email ) ? (string) $current->user_email : '';
		$client_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE user_id = %d",
				DbTables::clients(),
				$current->ID
			)
		);

		// 🚨 member_count is the caller's claim; the household is the fact.
		// Unclamped, a single-person household asked for 20 and got the
		// large-family tier on twenty separate bookings from one redemption.
		// manageable_client_ids() includes the actor, so its size IS the
		// largest order this payer can place.
		$member_count = min( $member_count, max( 1, count( ClientService::manageable_client_ids( $client_id ) ) ) );

		// Validate ONCE for the whole order — full gates (rule 68). The per-member
		// bookings then skip the gates and just re-derive the discount. member_count
		// is the order quantity, so a group-discount "N+" code is gated here for the
		// whole family (the per-member bookings book single-seat and skip the gate).
		// $amount is ONE member's price; validate() takes the whole order.
		$result = PromoCodeService::validate( $code, 'dropin', round( $amount * $member_count, 2 ), $class_id, $email, $client_id, $member_count );
		if ( empty( $result['valid'] ) ) {
			return new \WP_Error(
				'invalid_promo',
				$result['message'] ?? __( 'Invalid promo code.', 'gather-grove-booking' ),
				[ 'status' => 422 ]
			);
		}

		// Seats per use: the grant holds a slot for each member the code
		// covers, no more. A member past those books at full price; the
		// booking refuses a grant with no slot left (never a silent price).
		$covered = (int) ( $result['seats_covered'] ?? $member_count );
		$grant   = PromoGrantService::issue(
			(int) $result['promo_id'],
			$member_count,
			$amount,
			$class_id,
			$email,
			$client_id,
			$covered
		);

		// Each covered member's discount — the same math the booking runs
		// (BookingsController: compute_discount on one member's price, the
		// order's member count picking a tier).
		$promo               = PromoCode::find_by_id( (int) $result['promo_id'] );
		$per_member_discount = null !== $promo
			? (float) PromoCodeService::compute_discount( $promo, $amount, $member_count )['discount']
			: 0.0;

		return new \WP_REST_Response( [
			'valid'               => true,
			'grant'               => $grant['token'],
			'discount_per_member' => $per_member_discount,
			'total_discount'      => round( $per_member_discount * $covered, 2 ),
			'member_count'        => $member_count,
			'covered_members'     => $covered,
			'seats_note'          => (string) ( $result['seats_note'] ?? '' ),
			'label'               => $result['label'] ?? '',
		], 200 );
	}
	/**
	 * The gift-card branch of the promo box. Always 200 with `valid:false` —
	 * a gift card is not a discount on this line (it becomes credit), and a
	 * checkout script that only knows promos then shows the message rather
	 * than applying a phantom discount. `kind:'gift_card'` tells the newer
	 * scripts to refresh the credit display and apply it.
	 *
	 * @return \WP_REST_Response
	 */
	private function redeem_gift_card_code( string $code ): \WP_REST_Response {
		if ( ! is_user_logged_in() ) {
			return new \WP_REST_Response(
				[
					'valid'          => false,
					'kind'           => 'gift_card',
					'login_required' => true,
					'message'        => __( 'That\'s a gift card! Log in or create your free account to add it to your credit — then it applies to this purchase.', 'gather-grove-booking' ),
				],
				200
			);
		}

		$client_id = ClientService::get_or_create( get_current_user_id() );
		$result    = GiftCardService::redeem( $code, (int) $client_id );

		if ( is_wp_error( $result ) ) {
			return new \WP_REST_Response(
				[
					'valid'   => false,
					'kind'    => 'gift_card',
					'reason'  => $result->get_error_code(),
					'message' => $result->get_error_message(),
				],
				200
			);
		}

		$new_balance = (float) $result['new_balance'];

		return new \WP_REST_Response(
			[
				'valid'                 => false,
				'kind'                  => 'gift_card',
				'redeemed'              => true,
				'amount'                => (float) $result['amount'],
				'amount_formatted'      => CurrencyHelper::format( (float) $result['amount'] ),
				'new_balance'           => $new_balance,
				'new_balance_formatted' => CurrencyHelper::format( $new_balance ),
				'message'               => sprintf(
					/* translators: 1: gift card amount, 2: the buyer's credit balance after redeeming */
					__( '🎉 %1$s gift card added to your credit (%2$s available). It will be used for this purchase.', 'gather-grove-booking' ),
					CurrencyHelper::format( (float) $result['amount'] ),
					CurrencyHelper::format( $new_balance )
				),
			],
			200
		);
	}
}
