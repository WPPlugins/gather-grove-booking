<?php
/**
 * REST controller — add seats to an existing booking (rule 182).
 *
 * Routes (namespace: gather-grove/v1, also reachable as gather-grove/booking/v1):
 *   GET  /bookings/(?P<id>[\w-]+)/seats — what the "Add seats" panel offers
 *   POST /bookings/(?P<id>[\w-]+)/seats — add them
 *
 * The seats themselves are added by {@see AddSeats::add()}; this controller
 * only chooses how they are paid for and, for a card, charges first:
 *
 *   - package / balance / free: AddSeats::add() directly — nothing is charged
 *     before the seats exist, so a refusal costs nothing.
 *   - card: every refusal AddSeats can give is asked BEFORE the charge
 *     (eligibility, the people, the amount). The PaymentIntent is created and
 *     confirmed synchronously (purchase-and-book's pattern); `requires_action`
 *     hands the browser a client_secret and it re-POSTs with the confirmed
 *     payment_intent_id, verified against the intent's metadata + amount and
 *     refused if a seat already used it. A refusal AFTER the charge (the last
 *     seat went in a race) has bought nothing, so the card is refunded — the
 *     one genuine "nothing was bought" case.
 *
 * Buying a pack and adding the seats in one step is purchase-and-book with
 * `add_to_booking_id` (PackagesController), not this route.
 *
 * @package GatherGrove\Booking\REST\Controllers
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\REST\Controllers;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\Booking;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Models\PromoCode;
use GatherGrove\Booking\Payments\PaymentIntentVerifier;
use GatherGrove\Booking\Services\AddSeats;
use GatherGrove\Booking\Services\BalanceService;
use GatherGrove\Booking\Services\BookingService;
use GatherGrove\Booking\Services\ClientService;
use GatherGrove\Booking\Services\OrphanSeatCharges;
use GatherGrove\Booking\Services\PackageService;
use GatherGrove\Booking\Services\SessionCreditService;
use GatherGrove\Booking\Utilities\ClassPrice;
use GatherGrove\Booking\Services\PromoCodeService;
use GatherGrove\Booking\Utilities\Logger;
use GatherGrove\Booking\Utilities\Uuid;

final class SeatsController {

	private const NAMESPACE = 'gather-grove/v1';

	/** PaymentIntent metadata gg_object_type — the webhook leaves these alone. */
	public const OBJECT_TYPE = 'add_seats';

	/** @var callable|null Test seam standing in for paymentIntents->create() (rule 145). */
	private static $intent_creator = null;

	/** @var callable|null Test seam standing in for StripeGateway::refund(). */
	private static $refunder = null;

	public function register_routes(): void {
		$id_arg = [
			'validate_callback' => static fn( $v ): bool => Uuid::looks_like( $v ) || ( is_numeric( $v ) && (int) $v > 0 ),
			'sanitize_callback' => 'sanitize_text_field',
		];

		register_rest_route( self::NAMESPACE, '/bookings/(?P<id>[\w-]+)/seats', [
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_options' ],
				'permission_callback' => 'is_user_logged_in',
				'args'                => [ 'id' => $id_arg ],
			],
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'add_seats' ],
				'permission_callback' => 'is_user_logged_in',
				'args'                => [ 'id' => $id_arg ],
			],
		] );
	}

	/**
	 * GET /bookings/{id}/seats — everything the panel needs to offer: how many
	 * seats can be added, the price, the household members who can come, the
	 * packs that can pay, studio credit, and packs that can be bought to pay.
	 */
	public function get_options( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$booking_id = Booking::resolve_handle( (string) $request->get_param( 'id' ) );
		$actor      = ClientService::get_or_create( get_current_user_id() );
		return rest_ensure_response( self::options_for( $booking_id, $actor ) );
	}

	/**
	 * The add-seats offer for one booking and viewer. Also rendered into the
	 * booking form (BookingFormWidget) so the panel opens without a request.
	 *
	 * @return array<string, mixed>
	 */
	public static function options_for( int $booking_id, int $actor_client_id ): array {
		$elig = AddSeats::eligibility( $booking_id, $actor_client_id );
		$base = [
			'ok'         => (bool) $elig['ok'],
			'code'       => (string) $elig['code'],
			'message'    => (string) $elig['message'],
			'booking_id' => $booking_id,
			'seats'      => (int) $elig['seats'],
		];
		if ( ! $elig['ok'] ) {
			return $base;
		}

		$session  = $elig['session'];
		$class_id = (int) $elig['class_id'];
		$members  = [];
		if ( ClientService::household_enabled() ) {
			foreach ( ClientService::bookable_members( $actor_client_id ) as $member ) {
				$mid = (int) $member['client_id'];
				if ( $mid === (int) $elig['owner_client_id'] ) {
					continue;
				}
				$reason = '';
				if ( Booking::exists_for_session_and_client( (int) $session->id, $mid ) ) {
					$reason = __( 'already booked', 'gather-grove-booking' );
				}
				$members[] = [
					'client_id' => $mid,
					'name'      => (string) $member['name'],
					'available' => '' === $reason,
					'reason'    => $reason,
				];
			}
		}

		// What each seat costs by the class's real pricing rules (quote()):
		// a guest at the viewer's price, each member at theirs (their own
		// membership may cover them, or price them lower).
		$guest_quote = AddSeats::quote( $elig, [ [ 'kind' => 'guest', 'client_id' => 0, 'name' => '', 'email' => '', 'pending_note' => '' ] ], $actor_client_id );
		$guest_price = (float) ( $guest_quote['prices'][0] ?? $elig['unit_price'] );
		foreach ( $members as $k => $m ) {
			$q                       = AddSeats::quote( $elig, [ [ 'kind' => 'member', 'client_id' => (int) $m['client_id'], 'name' => (string) $m['name'], 'email' => '', 'pending_note' => '' ] ], $actor_client_id );
			$members[ $k ]['price']   = (float) ( $q['prices'][0] ?? $guest_price );
			$members[ $k ]['covered'] = [] !== $q['covered'];
		}

		$pwyw = null;
		if ( ! empty( $elig['pwyw'] ) ) {
			$pwyw = [
				'min'        => ClassPrice::allows_free( $class_id ) ? 0.0 : max( 0.50, (float) get_post_meta( $class_id, 'gg_class_pwyw_min', true ) ),
				'max'        => (float) get_post_meta( $class_id, 'gg_class_pwyw_max', true ),
				'suggested'  => (float) $elig['unit_price'],
				'allow_free' => ClassPrice::allows_free( $class_id ),
			];
		}

		$class_type      = ( new BookingService() )->session_class_type_id( $session );
		$session_credits = $class_type > 0 ? SessionCreditService::balance_for( $actor_client_id, $class_type ) : 0;

		$packs = [];
		$buy   = [];
		

		return array_merge( $base, [
			'session_id'  => (int) $session->id,
			'max_add'     => (int) $elig['max_add'],
			// A guest's seat at the viewer's price (member price applied);
			// `base_price` is the class's own drop-in price.
			'unit_price'  => $guest_price,
			'base_price'  => (float) $elig['unit_price'],
			'pwyw'        => $pwyw,
			'session_credits' => $session_credits,
			'currency'    => (string) SettingsManager::get( 'general.currency', 'USD' ),
			'members'     => $members,
			'packs'       => $packs,
			'buy_packs'   => $buy,
			'balance'     => round( BalanceService::get_balance( $actor_client_id ), 2 ),
			'card'        => '' !== (string) SettingsManager::get( 'payments.stripe_publishable_key', '' ),
		] );
	}

	/**
	 * POST /bookings/{id}/seats
	 *
	 * Body: seats[] ({name, email?} | {client_id}), payment_method
	 * (package|balance|stripe), client_package_id, payment_method_id /
	 * payment_intent_id (card), promo_code / promo_id.
	 */
	public function add_seats( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$booking_id = Booking::resolve_handle( (string) $request->get_param( 'id' ) );
		$actor      = ClientService::get_or_create( get_current_user_id() );
		$seats      = (array) ( $request->get_param( 'seats' ) ?? [] );
		$method     = sanitize_key( (string) ( $request->get_param( 'payment_method' ) ?? '' ) );
		$staff      = false;

		$elig = AddSeats::eligibility( $booking_id, $actor, $staff );
		if ( ! $elig['ok'] ) {
			return self::refusal( $elig['code'], $elig['message'] );
		}
		$checked = AddSeats::check_seats( $seats, $elig, $actor, $staff );
		if ( ! $checked['ok'] ) {
			return self::refusal( $checked['code'], $checked['message'], $checked['data'] );
		}

		$chosen = self::chosen_amount( $request );
		$quote  = AddSeats::quote( $elig, $checked['seats'], $actor, $chosen );
		if ( null !== $quote['refusal'] ) {
			return new \WP_Error( (string) $quote['refusal']['code'], (string) $quote['refusal']['message'], [ 'status' => 400 ] );
		}
		$paying = (int) $quote['paying'];
		$due    = (float) $quote['due'];

		if ( $paying > 0 && $due > 0 && 'stripe' === $method ) {
			return $this->add_by_card( $request, $booking_id, $actor, $checked['seats'], $elig, $paying, $due );
		}

		$args = [
			'booking_id'        => $booking_id,
			'actor_client_id'   => $actor,
			'seats'             => $seats,
			'payment_method'    => $method,
			'client_package_id' => absint( $request->get_param( 'client_package_id' ) ),
			'chosen_amount'     => $chosen,
		];

		if ( 'balance' === $method && $due > 0 ) {
			$promo = $this->resolve_promo( $request, $due, (int) $elig['class_id'], $actor, $paying );
			if ( is_wp_error( $promo ) ) {
				return $promo;
			}
			if ( null !== $promo ) {
				$args['amount_paid']    = (float) $promo['final_amount'];
				$args['promo_id']       = (int) $promo['promo_id'];
				$args['promo_discount'] = (float) $promo['discount'];
				$args['buyer_email']    = (string) wp_get_current_user()->user_email;
				if ( $args['amount_paid'] <= 0 ) {
					$args['payment_method'] = 'free';
				}
			}
		}

		$result = ( new AddSeats() )->add( $args );
		if ( 'confirmed' !== $result['status'] ) {
			return self::refusal( (string) $result['error_code'], (string) $result['message'], (array) $result['data'] );
		}

		return rest_ensure_response( self::success( $result ) );
	}

	/**
	 * The card rail: everything checked, then charge, then add. A refusal
	 * after the charge bought nothing — the card is refunded.
	 *
	 * @param list<array<string, mixed>> $seats check_seats() seats.
	 * @param array<string, mixed>       $elig
	 */
	private function add_by_card( \WP_REST_Request $request, int $booking_id, int $actor, array $seats, array $elig, int $paying, float $due ): \WP_REST_Response|\WP_Error {
		global $wpdb;

		$payment_method_id = sanitize_text_field( (string) ( $request->get_param( 'payment_method_id' ) ?? '' ) );
		$payment_intent_id = sanitize_text_field( (string) ( $request->get_param( 'payment_intent_id' ) ?? '' ) );
		if ( '' === $payment_method_id && '' === $payment_intent_id ) {
			return new \WP_Error( 'gg_payment_method_required', __( 'Please enter your card details.', 'gather-grove-booking' ), [ 'status' => 400 ] );
		}

		$total    = $due;
		$promo    = $this->resolve_promo( $request, $due, (int) $elig['class_id'], $actor, $paying );
		if ( is_wp_error( $promo ) ) {
			return $promo;
		}
		if ( null !== $promo ) {
			$total = (float) $promo['final_amount'];
		}
		if ( $total < 0.50 ) {
			// A code that leaves (almost) nothing to pay: no card needed.
			$result = ( new AddSeats() )->add( [
				'booking_id'      => $booking_id,
				'actor_client_id' => $actor,
				'seats'           => (array) $request->get_param( 'seats' ),
				'payment_method'  => 'free',
				'chosen_amount'   => self::chosen_amount( $request ),
				'promo_id'        => null !== $promo ? (int) $promo['promo_id'] : 0,
				'promo_discount'  => null !== $promo ? (float) $promo['discount'] : 0.0,
				'buyer_email'     => (string) wp_get_current_user()->user_email,
			] );
			return 'confirmed' === $result['status']
				? rest_ensure_response( self::success( $result ) )
				: self::refusal( (string) $result['error_code'], (string) $result['message'], (array) $result['data'] );
		}

		$currency = strtolower( (string) SettingsManager::get( 'general.currency', 'usd' ) );
		$metadata = [
			'plugin'         => 'gather-grove-booking',
			'gg_object_type' => self::OBJECT_TYPE,
			'gg_booking_id'  => (string) $booking_id,
			'gg_seats'       => (string) count( $seats ),
			'gg_client_id'   => (string) $actor,
		];

		try {
			if ( '' !== $payment_intent_id ) {
				// 3DS resubmit — client-supplied id: it must have succeeded for
				// THIS booking + seat count + payer, for the recomputed amount,
				// in the site's currency, and must not have paid for seats yet.
				$verdict = PaymentIntentVerifier::verify( $payment_intent_id, $total, $currency, [
					'gg_object_type' => self::OBJECT_TYPE,
					'gg_booking_id'  => (string) $booking_id,
					'gg_seats'       => (string) count( $seats ),
					'gg_client_id'   => (string) $actor,
				] );
				if ( ! $verdict['ok'] ) {
					return new \WP_Error( 'gg_payment_unverified', __( 'We could not verify that payment. Please try again.', 'gather-grove-booking' ), [ 'status' => 402, 'reason' => $verdict['error'] ] );
				}
				if ( self::intent_used( $payment_intent_id ) ) {
					return new \WP_Error( 'gg_payment_intent_consumed', __( 'That payment has already been used.', 'gather-grove-booking' ), [ 'status' => 409 ] );
				}
				// The orphaned-charge job settled this charge while the
				// browser was away (refunded it, or added the seats).
				if ( OrphanSeatCharges::is_resolved( $payment_intent_id ) ) {
					return new \WP_Error( 'gg_payment_intent_consumed', __( 'That payment has already been settled — please check your email.', 'gather-grove-booking' ), [ 'status' => 409 ] );
				}
				$intent = (object) [ 'id' => $payment_intent_id, 'status' => 'succeeded' ];
			} else {
				$intent = $this->create_intent( [
					'amount'              => (int) round( $total * 100 ),
					'currency'            => $currency,
					'payment_method'      => $payment_method_id,
					'confirmation_method' => 'manual',
					'confirm'             => true,
					'return_url'          => home_url(),
					'metadata'            => $metadata,
				] );
			}

			if ( 'requires_action' === $intent->status ) {
				// If the 3DS resubmit never comes back, the orphaned-charge
				// job finishes the add (or refunds) from this record.
				OrphanSeatCharges::remember( [
					'payment_intent_id' => (string) $intent->id,
					'booking_id'        => $booking_id,
					'actor_client_id'   => $actor,
					'user_id'           => get_current_user_id(),
					'seats'             => (array) $request->get_param( 'seats' ),
					'amount'            => $total,
					'chosen_amount'     => self::chosen_amount( $request ),
					'promo_id'          => null !== $promo ? (int) $promo['promo_id'] : 0,
					'promo_discount'    => null !== $promo ? (float) $promo['discount'] : 0.0,
					'buyer_email'       => (string) wp_get_current_user()->user_email,
				] );
				return rest_ensure_response( [
					'status'            => 'requires_action',
					'client_secret'     => $intent->client_secret,
					'payment_intent_id' => $intent->id,
					'resubmit'          => true,
				] );
			}
			if ( 'succeeded' !== $intent->status ) {
				return new \WP_Error( 'gg_payment_failed', __( 'Payment could not be completed.', 'gather-grove-booking' ), [ 'status' => 402 ] );
			}
		} catch ( \Stripe\Exception\CardException $e ) {
			return new \WP_Error( 'gg_card_error', $e->getMessage(), [ 'status' => 402 ] );
		} catch ( \Throwable $e ) {
			Logger::error( 'Add seats: card payment failed', [ 'booking_id' => $booking_id, 'error' => $e->getMessage() ] );
			return new \WP_Error( 'gg_server_error', __( 'Something went wrong.', 'gather-grove-booking' ), [ 'status' => 500 ] );
		}

		try {
			$result = ( new AddSeats() )->add( [
				'booking_id'      => $booking_id,
				'actor_client_id' => $actor,
				'seats'           => (array) $request->get_param( 'seats' ),
				'payment_method'  => 'stripe',
				'transaction_id'  => (string) $intent->id,
				'amount_paid'     => $total,
				'chosen_amount'   => self::chosen_amount( $request ),
				'promo_id'        => null !== $promo ? (int) $promo['promo_id'] : 0,
				'promo_discount'  => null !== $promo ? (float) $promo['discount'] : 0.0,
				'buyer_email'     => (string) wp_get_current_user()->user_email,
			] );
		} catch ( \Throwable $e ) {
			$result = [ 'status' => 'error', 'message' => $e->getMessage(), 'error_code' => 'insert_failed', 'data' => [] ];
		}

		if ( 'confirmed' === $result['status'] ) {
			OrphanSeatCharges::forget( (string) $intent->id );
			return rest_ensure_response( self::success( $result ) );
		}

		// The card was charged but no seat was added (the last seat went in a
		// race the checks above could not see). Nothing was bought, so the
		// money goes back.
		$reason = (string) ( $result['message'] ?? '' );
		Logger::error( 'Add seats: refused after the card was charged — refunding.', [
			'booking_id'        => $booking_id,
			'payment_intent_id' => (string) $intent->id,
			'error'             => $reason,
		] );
		$refund = $this->refund_intent( (string) $intent->id );
		if ( ! empty( $refund['success'] ) ) {
			OrphanSeatCharges::mark_resolved( (string) $intent->id, OrphanSeatCharges::STATE_REFUNDED );
			// No booking_payment row was written for this charge (no seat
			// exists), so there is no revenue to reverse on the ledger.
			return new \WP_Error(
				'gg_fulfillment_failed',
				sprintf(
					/* translators: %s: why the seats could not be added (a full sentence) */
					__( '%s Your card was not charged.', 'gather-grove-booking' ),
					$reason
				),
				[ 'status' => 409, 'booking_error_code' => (string) ( $result['error_code'] ?? '' ) ]
			);
		}

		Logger::error( 'Add seats: AUTO-REFUND FAILED — manual intervention required.', [
			'payment_intent_id' => (string) $intent->id,
			'amount'            => $total,
			'refund_error'      => (string) ( $refund['error'] ?? '' ),
		] );
		return new \WP_Error(
			'gg_fulfillment_refund_failed',
			sprintf(
				/* translators: %s: the studio with its determiner (e.g. "the studio"), or its name alone */
				__( 'The seats could not be added and the automatic refund failed. Please contact %s to resolve this — your payment details have been logged.', 'gather-grove-booking' ),
				\GatherGrove\Booking\Utilities\LabelHelper::studio_ref( 'the' )
			),
			[ 'status' => 500 ]
		);
	}

	/**
	 * Webhook backstop for an add-seats intent (rule 182). Seats are added in
	 * the request that confirmed the card; this only notices a charge whose
	 * seats never landed (3DS finished but the resubmit never arrived), so
	 * the studio can refund or add the seats by hand. Never refunds by itself:
	 * the webhook can arrive before the browser's resubmit.
	 *
	 * @param array<string, mixed> $metadata
	 */
	public static function reconcile_intent( string $payment_intent_id, array $metadata ): void {
		if ( '' === $payment_intent_id || self::intent_used( $payment_intent_id ) ) {
			return;
		}
		// The orphaned-charge job holds a record for every add-seats charge
		// that went to 3DS; it acts once the resubmit window has passed.
		Logger::warning( 'Add seats: card charged but no seat carries this payment yet — check the booking (the 3DS resubmit may still be on its way).', [
			'payment_intent_id' => $payment_intent_id,
			'booking_id'        => absint( $metadata['gg_booking_id'] ?? 0 ),
			'seats'             => absint( $metadata['gg_seats'] ?? 0 ),
			'client_id'         => absint( $metadata['gg_client_id'] ?? 0 ),
		] );
	}

	/** The request's Pay-What-You-Want amount per seat, or null (rule 135). */
	private static function chosen_amount( \WP_REST_Request $request ): ?float {
		$raw = $request->get_param( 'chosen_amount' );
		return null === $raw || '' === (string) $raw ? null : round( (float) $raw, 2 );
	}

	/** Has a seat already been paid for with this intent? */
	public static function intent_used( string $payment_intent_id ): bool {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE transaction_id = %s AND parent_booking_id IS NOT NULL LIMIT 1',
				DbTables::bookings(),
				$payment_intent_id
			)
		) > 0;
	}

	/**
	 * The request's promo against the seats' total, or null when none was
	 * sent. A code that does not validate is a 400 (the panel shows why).
	 *
	 * @return array{promo_id:int, discount:float, final_amount:float}|\WP_Error|null
	 */
	private function resolve_promo( \WP_REST_Request $request, float $total, int $class_id, int $actor, int $seats ) {
		$promo_id = absint( $request->get_param( 'promo_id' ) );
		$code     = trim( sanitize_text_field( (string) ( $request->get_param( 'promo_code' ) ?? '' ) ) );
		if ( $promo_id > 0 && '' === $code ) {
			$promo = PromoCode::find_by_id( $promo_id );
			if ( ! $promo ) {
				// A code that no longer exists is refused, never dropped (rule 183).
				return PromoCodeService::refusal( null );
			}
			$code = (string) $promo->code;
		}
		if ( '' === $code ) {
			return null;
		}
		$result = PromoCodeService::validate( $code, 'dropin', $total, $class_id, (string) wp_get_current_user()->user_email, $actor, $seats );
		if ( empty( $result['valid'] ) ) {
			return PromoCodeService::refusal( $result );
		}
		return [
			'promo_id'     => (int) ( $result['promo_id'] ?? 0 ),
			'discount'     => round( (float) ( $result['discount'] ?? 0 ), 2 ),
			'final_amount' => round( max( 0.0, (float) ( $result['final_amount'] ?? $total ) ), 2 ),
		];
	}

	/**
	 * @param array<string, mixed> $result AddSeats::add() success.
	 * @return array<string, mixed>
	 */
	public static function success( array $result ): array {
		return [
			'status'           => 'seats_added',
			'booking_id'       => (int) $result['booking_id'],
			'message'          => (string) $result['message'],
			'added'            => (int) ( $result['data']['added'] ?? 0 ),
			'seats'            => (int) ( $result['data']['seats'] ?? 0 ),
			'seat_booking_ids' => (array) ( $result['data']['seat_booking_ids'] ?? [] ),
		];
	}

	/**
	 * A refusal before anything was charged. 409 for "this booking/session
	 * can't take it", 400 for a bad request, 403 for someone else's booking.
	 *
	 * @param array<string, mixed> $data
	 */
	public static function refusal( string $code, string $message, array $data = [] ): \WP_Error {
		$status = 409;
		if ( in_array( $code, [ 'not_found' ], true ) ) {
			$status = 404;
		} elseif ( in_array( $code, [ 'not_yours', 'not_household_member' ], true ) ) {
			$status = 403;
		} elseif ( in_array( $code, [ 'no_seats', 'guest_name_required', 'duplicate_seat', 'payment_method_invalid', 'payment_required', 'gg_membership_not_transferable' ], true ) ) {
			$status = 400;
		}
		return new \WP_Error(
			'gg_seats_' . ( '' !== $code ? $code : 'refused' ),
			$message,
			array_merge( $data, [ 'status' => $status, 'reason' => $code ] )
		);
	}

	public static function set_intent_creator_for_testing( ?callable $creator ): void {
		self::$intent_creator = $creator;
	}

	public static function set_refunder_for_testing( ?callable $refunder ): void {
		self::$refunder = $refunder;
	}

	private function create_intent( array $args ): object {
		if ( null !== self::$intent_creator ) {
			return ( self::$intent_creator )( $args );
		}
		$stripe = new \Stripe\StripeClient( (string) SettingsManager::get( 'payments.stripe_secret_key' ) );
		return $stripe->paymentIntents->create( $args );
	}

	/** @return array{success: bool, refund_id: string, amount: float, error: string} */
	private function refund_intent( string $payment_intent_id ): array {
		if ( null !== self::$refunder ) {
			return ( self::$refunder )( $payment_intent_id );
		}
		return ( new \GatherGrove\Booking\Payments\Gateways\StripeGateway() )->refund( $payment_intent_id, null, 'requested_by_customer' );
	}
}
