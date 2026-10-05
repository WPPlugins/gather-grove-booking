<?php
/**
 * Every seat fires the per-seat booking events — named guest seats included
 * (rule 182 follow-up, rule 130).
 *
 * A booking's public events are per SEAT: `gather_grove_booking_confirmed`
 * means "a seat exists" (Communities' lobby roster syncs on it, dashboard
 * and schedule caches drop) and `gather_grove_booking_payment_confirmed`
 * means "a seat is settled" (Zoom registration, the automations engine,
 * instant instructor emails, ApplicationApprovalListener). Until now a
 * guest's seat — an original Me + Guests seat or one added later — was a
 * child row that fired neither, so none of those listeners ever saw the
 * person in it. This class is the one place that announces a child seat:
 *
 *   - held()     — `booking_confirmed` for the seat, when it is written.
 *   - settled()  — `booking_payment_confirmed` + the `session.booked`
 *                  activity, ONCE per seat (a short-lived marker guards
 *                  against a webhook and a request both settling the same
 *                  parent). The per-seat CLIENT confirmation is always
 *                  silenced (rule 53's transient): the booker gets one email
 *                  for the whole purchase (rule 157) and a guest with an
 *                  address gets their own GuestSeatEmail. The instructor
 *                  half is silenced for an original guest seat (the parent's
 *                  own instructor email announced the group) and left on for
 *                  an added seat (nothing else tells the instructor who was
 *                  added).
 *   - released() — the matching cancel event for each child a parent's
 *                  cancel cascaded, silently (the booker's email covers the
 *                  group).
 *
 * An original guest seat settles when its parent does: on_payment_confirmed()
 * listens for the parent's `booking_payment_confirmed` — from create_booking(),
 * the Stripe webhook, BookingsController, an approval or a paid invoice — and
 * settles its `group` children. An added seat carries its own payment, so
 * AddSeats::add() settles it directly.
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;

final class SeatEvents {

	/** Marker: this seat has already been announced as settled. */
	public const SETTLED_PREFIX = 'gather_grove_seat_settled_';

	/** Rule 53's client-confirmation suppressor (NotificationService). */
	private const SUPPRESS_CONFIRM_PREFIX = 'gather_grove_suppress_confirm_';

	/** NotificationService's cancel-email suppressor. */
	private const SUPPRESS_CANCEL_PREFIX = 'gather_grove_suppress_cancel_';

	/** Registers the parent → guest-seat settle listener. */
	public static function register_hooks(): void {
		// After the parent's own listeners (client email 10, instructor 20).
		add_action( 'gather_grove_booking_payment_confirmed', array( self::class, 'on_payment_confirmed' ), 30, 4 );
	}

	/**
	 * A seat exists: `gather_grove_booking_confirmed` for one child row.
	 */
	public static function held( int $seat_id, int $session_id, int $client_id ): void {
		if ( $seat_id <= 0 ) {
			return;
		}
		do_action( 'gather_grove_booking_confirmed', $seat_id, $session_id, $client_id );
	}

	/**
	 * A seat is settled: `gather_grove_booking_payment_confirmed` for one
	 * child row, once. Its client email is always silenced; its instructor
	 * email only when `$tell_instructor` is false.
	 *
	 * @return bool True when the events fired, false when this seat was
	 *              already announced.
	 */
	public static function settled( int $seat_id, int $session_id, int $client_id, string $payment_status, bool $tell_instructor ): bool {
		if ( $seat_id <= 0 || get_transient( self::SETTLED_PREFIX . $seat_id ) ) {
			return false;
		}
		set_transient( self::SETTLED_PREFIX . $seat_id, 1, DAY_IN_SECONDS );

		set_transient( self::SUPPRESS_CONFIRM_PREFIX . $seat_id, 1, 30 );
		if ( ! $tell_instructor ) {
			set_transient( EnrollmentNotifier::SUPPRESS_INSTRUCTOR_PREFIX . $seat_id, 1, 30 );
		}

		do_action( 'gather_grove_booking_payment_confirmed', $seat_id, $session_id, $client_id, $payment_status );

		// The listeners consume their own suppressor; clear whatever was not
		// consumed (a silenced listener, a migration) so it cannot leak.
		delete_transient( self::SUPPRESS_CONFIRM_PREFIX . $seat_id );
		delete_transient( EnrollmentNotifier::SUPPRESS_INSTRUCTOR_PREFIX . $seat_id );

		ActivityEmitter::session_booked(
			ActivityEmitter::resolve_user_id_from_client_id( $client_id ),
			$session_id,
			$seat_id
		);

		return true;
	}

	/**
	 * A parent booking settled — settle its original guest seats (whose
	 * money is the parent's). A child's own event is ignored here, so this
	 * never recurses.
	 *
	 * @param int    $booking_id
	 * @param int    $session_id
	 * @param int    $client_id
	 * @param string $payment_status
	 */
	public static function on_payment_confirmed( $booking_id, $session_id = 0, $client_id = 0, $payment_status = '' ): void {
		global $wpdb;

		$booking_id = (int) $booking_id;
		if ( $booking_id <= 0 ) {
			return;
		}

		$children = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, session_id, client_id, payment_status FROM %i
				 WHERE parent_booking_id = %d
				   AND payment_method = %s
				   AND status = 'confirmed'
				 ORDER BY id ASC",
				DbTables::bookings(),
				$booking_id,
				AddSeats::INCLUDED_METHOD
			)
		);

		foreach ( (array) $children as $child ) {
			self::settled(
				(int) $child->id,
				(int) $child->session_id,
				(int) ( $child->client_id ?? 0 ),
				(string) ( $child->payment_status ?? '' ),
				false
			);
		}
	}

	/**
	 * The child seats a parent's cancel cascaded: each fires the cancel event
	 * that matches the parent's (late or not), with its email silenced — the
	 * booker's own cancellation covers the group.
	 *
	 * @param list<object> $seats      Child rows as they were BEFORE the cascade (id, session_id, client_id).
	 * @param string       $reason     The parent's cancellation reason.
	 * @param bool         $is_late    A late cancel (rule 156).
	 */
	public static function released( array $seats, string $reason, bool $is_late ): void {
		foreach ( $seats as $seat ) {
			$seat_id = (int) ( $seat->id ?? 0 );
			if ( $seat_id <= 0 ) {
				continue;
			}
			set_transient( self::SUPPRESS_CANCEL_PREFIX . $seat_id, 1, 30 );
			do_action( $is_late ? 'gather_grove_booking_late_cancelled' : 'gather_grove_booking_cancelled', $seat_id, $reason );
			delete_transient( self::SUPPRESS_CANCEL_PREFIX . $seat_id );

			ActivityEmitter::session_cancelled(
				ActivityEmitter::resolve_user_id_from_client_id( (int) ( $seat->client_id ?? 0 ) ),
				(int) ( $seat->session_id ?? 0 ),
				$seat_id,
				get_current_user_id(),
				$reason
			);
		}
	}
}
