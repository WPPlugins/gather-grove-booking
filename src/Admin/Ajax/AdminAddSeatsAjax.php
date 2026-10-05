<?php
/**
 * Admin "Add seats" on the booking detail screen (rule 182).
 *
 * The front desk adds seats to a client's booking the way it books a walk-in:
 * AddSeats in STAFF mode (`staff = true` — no ownership check, past the
 * registration close window, past the class's group toggle/cap; never past
 * capacity or into a started class). The seats are the booking holder's
 * household members or named guests; they are paid the way the Book Client
 * modal pays a booking — one of the holder's class packs, the holder's
 * studio credit or session credits, comp, or marked paid at the desk (cash /
 * check / other, each seat its share), charged to the holder's card on file
 * (off-session; a card whose bank wants the cardholder to confirm is
 * refused with "send an invoice instead"), or invoiced to the holder (seats
 * held unpaid until the invoice is paid — AddSeatsInvoice). Like the Book
 * Client modal it never
 * books past capacity (that modal has no over-capacity override either).
 *
 * One AJAX action: `gather_grove_admin_add_seats` — nonce
 * `gather_grove_admin_add_seats`, capability `gg_manage_bookings`.
 *
 * @package GatherGrove\Booking\Admin\Ajax
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Ajax;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\REST\Controllers\SeatsController;
use GatherGrove\Booking\Services\AddSeats;
use GatherGrove\Booking\Services\AddSeatsInvoice;
use GatherGrove\Booking\Services\BalanceService;
use GatherGrove\Booking\Services\BookingService;
use GatherGrove\Booking\Services\ClientService;
use GatherGrove\Booking\Services\PackageService;
use GatherGrove\Booking\Services\SessionCreditService;

final class AdminAddSeatsAjax {

	public const ACTION = 'gather_grove_admin_add_seats';
	public const NONCE  = 'gather_grove_admin_add_seats';

	/** Ways staff can pay for added seats from this screen. */
	public const METHODS = array( 'package', 'balance', 'session_credit', 'comp', 'cash', 'check', 'admin_override', 'free', 'saved_card', 'invoice' );

	public function register_ajax_hooks(): void {
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'ajax_add_seats' ) );
	}

	/**
	 * What the detail screen offers for one booking, staff view.
	 *
	 * @return array<string, mixed> ok=false with message when seats cannot be added.
	 */
	public static function options( int $booking_id ): array {
		$elig = AddSeats::eligibility( $booking_id, 0, true );
		if ( ! $elig['ok'] ) {
			return array(
				'ok'      => false,
				'code'    => (string) $elig['code'],
				'message' => (string) $elig['message'],
			);
		}

		$owner    = (int) $elig['owner_client_id'];
		$session  = $elig['session'];
		$class_id = (int) $elig['class_id'];

		$members = array();
		foreach ( ClientService::bookable_members( $owner ) as $member ) {
			$mid = (int) $member['client_id'];
			if ( $mid === $owner ) {
				continue;
			}
			$members[] = array(
				'client_id' => $mid,
				'name'      => (string) $member['name'],
				'available' => ! \GatherGrove\Booking\Models\Booking::exists_for_session_and_client( (int) $session->id, $mid ),
			);
		}

		$packs = array();
		

		$quote      = AddSeats::quote(
			$elig,
			array(
				array(
					'kind'         => 'guest',
					'client_id'    => 0,
					'name'         => '',
					'email'        => '',
					'pending_note' => '',
				),
			),
			$owner
		);
		$class_type = ( new BookingService() )->session_class_type_id( $session );

		return array(
			'ok'              => true,
			'booking_id'      => $booking_id,
			'owner_client_id' => $owner,
			'owner_name'      => ClientService::display_name( $owner ),
			'seats'           => (int) $elig['seats'],
			'max_add'         => (int) $elig['max_add'],
			'seats_left'      => (int) $elig['seats_left'],
			'unit_price'      => (float) ( $quote['prices'][0] ?? $elig['unit_price'] ),
			'members'         => $members,
			'packs'           => $packs,
			'balance'         => round( BalanceService::get_balance( $owner ), 2 ),
			'session_credits' => $class_type > 0 ? SessionCreditService::balance_for( $owner, $class_type ) : 0,
			// The holder's card on file ({id, label}) or null; invoicing on/off.
			'saved_card'      => self::public_card( SeatsController::saved_card_for( $owner, true ) ),
			'invoice'         => AddSeatsInvoice::available( $booking_id, true ) && AddSeatsInvoice::payer_user_id( $owner ) > 0,
		);
	}

	public function ajax_add_seats(): void {
		if ( ! check_ajax_referer( self::NONCE, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'gather-grove-booking' ) ), 403 );
		}
		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ), 403 );
		}

		$booking_id = absint( $_POST['booking_id'] ?? 0 );
		$method     = sanitize_key( wp_unslash( $_POST['payment_method'] ?? '' ) );
		$package_id = absint( $_POST['client_package_id'] ?? 0 );
		$notify     = '1' === sanitize_text_field( wp_unslash( $_POST['notify'] ?? '1' ) );
		$raw_seats  = json_decode( (string) wp_unslash( $_POST['seats'] ?? '[]' ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- decoded then sanitized seat by seat in AddSeats::check_seats().
		$amount     = isset( $_POST['amount_paid'] ) && '' !== (string) $_POST['amount_paid'] ? round( (float) wp_unslash( $_POST['amount_paid'] ), 2 ) : null;

		if ( ! in_array( $method, self::METHODS, true ) ) {
			wp_send_json_error( array( 'message' => __( 'Choose how the seats are paid for.', 'gather-grove-booking' ) ), 400 );
		}

		$seats = array();
		foreach ( is_array( $raw_seats ) ? $raw_seats : array() as $seat ) {
			$seat = is_array( $seat ) ? $seat : array();
			if ( absint( $seat['client_id'] ?? 0 ) > 0 ) {
				$seats[] = array( 'client_id' => absint( $seat['client_id'] ) );
			} else {
				$seats[] = array(
					'name'  => sanitize_text_field( (string) ( $seat['name'] ?? '' ) ),
					'email' => sanitize_email( (string) ( $seat['email'] ?? '' ) ),
				);
			}
		}

		$elig = AddSeats::eligibility( $booking_id, 0, true );
		if ( ! $elig['ok'] ) {
			wp_send_json_error(
				array(
					'message' => $elig['message'],
					'code'    => $elig['code'],
				),
				409
			);
		}
		$owner = (int) $elig['owner_client_id'];

		// Staff mode skips AddSeats' pack-ownership check (any caller may be
		// the front desk); this screen only ever spends the holder's own packs.
		if ( 'package' === $method ) {
			global $wpdb;
			$pack_owner = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT client_id FROM %i WHERE id = %d', DbTables::client_packages(), $package_id ) );
			if ( $package_id <= 0 || $pack_owner !== $owner ) {
				wp_send_json_error( array( 'message' => __( 'Selected package does not belong to this client.', 'gather-grove-booking' ) ), 400 );
			}
		}

		$args = array(
			'booking_id'        => $booking_id,
			'actor_client_id'   => $owner,
			'seats'             => $seats,
			'payment_method'    => $method,
			'client_package_id' => $package_id,
			'staff'             => true,
			'staff_user_id'     => get_current_user_id(),
			'notify'            => $notify,
		);
		if ( null !== $amount && in_array( $method, AddSeats::OFFLINE_METHODS, true ) ) {
			$args['amount_paid'] = max( 0.0, $amount );
		}
		if ( 'balance' === $method && null !== $amount ) {
			$args['amount_paid'] = max( 0.0, $amount );
		}

		if ( 'saved_card' === $method ) {
			$this->add_by_saved_card( $args, $elig );
			return;
		}

		$result = ( new AddSeats() )->add( $args );
		if ( 'confirmed' !== $result['status'] ) {
			wp_send_json_error(
				array(
					'message' => (string) $result['message'],
					'code'    => (string) $result['error_code'],
				),
				'capacity' === $result['status'] ? 409 : 400
			);
		}

		wp_send_json_success(
			array(
				'message'          => (string) $result['message'],
				'seats'            => (int) ( $result['data']['seats'] ?? 0 ),
				'seat_booking_ids' => (array) ( $result['data']['seat_booking_ids'] ?? array() ),
				'invoice_id'       => (int) ( $result['data']['invoice_id'] ?? 0 ),
			)
		);
	}

	/**
	 * Charges the holder's card on file for the seats, off-session (the
	 * client is not at the desk), then adds them — refunding if the add is
	 * refused after the charge (SeatsController::complete_card_add()). A card
	 * whose bank wants the cardholder to confirm cannot be finished here: the
	 * attempt is left unpaid (Stripe never charges it) and staff are told to
	 * send an invoice instead (`card_needs_confirmation`, offer_invoice).
	 *
	 * @param array<string, mixed> $args AddSeats::add() args (staff mode).
	 * @param array<string, mixed> $elig AddSeats::eligibility() (ok).
	 */
	private function add_by_saved_card( array $args, array $elig ): void {
		$owner   = (int) $args['actor_client_id'];
		$checked = AddSeats::check_seats( (array) $args['seats'], $elig, $owner, true );
		if ( ! $checked['ok'] ) {
			wp_send_json_error( array( 'message' => $checked['message'], 'code' => $checked['code'] ), 400 );
		}
		$quote = AddSeats::quote( $elig, $checked['seats'], $owner );
		$due   = (float) $quote['due'];
		if ( $due < 0.50 ) {
			// Nothing (worth) charging: the seats are free.
			$args['payment_method'] = 'free';
			$result                 = ( new AddSeats() )->add( $args );
			if ( 'confirmed' !== $result['status'] ) {
				wp_send_json_error( array( 'message' => (string) $result['message'], 'code' => (string) $result['error_code'] ), 400 );
			}
			wp_send_json_success( array( 'message' => (string) $result['message'], 'seats' => (int) ( $result['data']['seats'] ?? 0 ) ) );
		}

		$request_id = sanitize_key( wp_unslash( $_POST['request_id'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in ajax_add_seats().
		$charge     = SeatsController::charge_saved_card( $owner, (int) $args['booking_id'], count( $checked['seats'] ), $due, '', $request_id );

		if ( 'needs_auth' === $charge['status'] ) {
			wp_send_json_error(
				array(
					'message'       => __( 'The card needs the client to confirm this payment with their bank, which can\'t be done from here. Send them an invoice instead, or ask them to add the seats themselves.', 'gather-grove-booking' ),
					'code'          => 'card_needs_confirmation',
					'offer_invoice' => AddSeatsInvoice::available( (int) $args['booking_id'], true ),
				),
				402
			);
		}
		if ( 'succeeded' !== $charge['status'] || null === $charge['intent'] ) {
			wp_send_json_error(
				array(
					'message'       => (string) $charge['message'],
					'code'          => 'none' === $charge['status'] ? 'no_saved_card' : 'card_declined',
					'offer_invoice' => AddSeatsInvoice::available( (int) $args['booking_id'], true ),
				),
				402
			);
		}

		$done = SeatsController::complete_card_add( (string) $charge['intent']->id, $due, $args );
		if ( is_wp_error( $done ) ) {
			wp_send_json_error( array( 'message' => $done->get_error_message(), 'code' => $done->get_error_code() ), 409 );
		}

		wp_send_json_success(
			array(
				'message'          => (string) $done['message'],
				'seats'            => (int) ( $done['data']['seats'] ?? 0 ),
				'seat_booking_ids' => (array) ( $done['data']['seat_booking_ids'] ?? array() ),
			)
		);
	}

	/**
	 * The saved card without its Stripe customer id (the page only needs a label).
	 *
	 * @param array<string, string>|null $card
	 * @return array{id: string, label: string}|null
	 */
	private static function public_card( ?array $card ): ?array {
		return null === $card ? null : array(
			'id'    => (string) $card['id'],
			'label' => (string) $card['label'],
		);
	}
}
