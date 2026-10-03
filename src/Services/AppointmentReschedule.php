<?php
/**
 * AppointmentReschedule — moves an appointment booking to another time of
 * the same service (appointments-parity spec §4.3).
 *
 * The booking keeps its row, its payment and its reference; only its session
 * changes. Under the appointment lock and one transaction:
 *
 *   1. free the seat on the old session (so the client's own booking never
 *      blocks the move — 10:00 → 10:30 with the same provider is fine);
 *   2. validate the new start against the availability rows and run the slot
 *      pipeline's refusal() — notice, window, closures, provider / room /
 *      buffers, external busy time, the daily limit;
 *   3. create or reuse the new session, take its seat with SELECT … FOR
 *      UPDATE and a capacity check;
 *   4. point the booking at it.
 *
 * Any refusal rolls the whole thing back. Then
 * `gather_grove_booking_rescheduled( $booking_id, $old_session_id,
 * $new_session_id )` fires (the "rescheduled" email listens; calendar sync
 * will), and both sessions' provider feeds are flushed.
 *
 * Who may move it is the caller's business (REST permission, manage token);
 * WHETHER it may be moved is decided here by can_move().
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\Calendar\InstructorCalendarFeed;
use GatherGrove\Booking\Utilities\Logger;

defined( 'ABSPATH' ) || exit;

final class AppointmentReschedule {

	public const ACTION = 'gather_grove_booking_rescheduled';

	/** Booking statuses that can be moved. */
	private const MOVABLE = [ 'confirmed', 'pending_approval' ];

	/**
	 * The booking with its session, or null.
	 */
	public static function load( int $booking_id ): ?object {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT b.id, b.uuid, b.status, b.client_id, b.group_size, b.parent_booking_id, b.session_id,
				        s.service_id, s.instructor_id, s.start_datetime, s.end_datetime, s.status AS session_status
				 FROM %i b JOIN %i s ON s.id = b.session_id
				 WHERE b.id = %d',
				DbTables::bookings(),
				DbTables::sessions(),
				$booking_id
			)
		);

		return $row ?: null;
	}

	/**
	 * Why this booking can't be moved by its client, or '' when it can.
	 * Staff (`$as_staff`) may move inside the cancellation window.
	 */
	public static function can_move( object $booking, bool $as_staff = false, ?int $now = null ): string {
		$now = $now ?? time();

		if ( (int) ( $booking->service_id ?? 0 ) <= 0 ) {
			return __( 'Only appointments can be moved this way.', 'gather-grove-booking' );
		}
		if ( ! in_array( (string) $booking->status, self::MOVABLE, true ) || 'scheduled' !== (string) $booking->session_status ) {
			return __( 'This booking can no longer be changed.', 'gather-grove-booking' );
		}
		if ( (int) ( $booking->parent_booking_id ?? 0 ) > 0 ) {
			return __( 'A guest seat moves with the booking it belongs to.', 'gather-grove-booking' );
		}
		if ( (int) strtotime( (string) $booking->start_datetime . ' UTC' ) <= $now ) {
			return __( 'This appointment has already started.', 'gather-grove-booking' );
		}
		if ( ! $as_staff && CancellationRefund::is_inside_window( (string) $booking->start_datetime, $now ) ) {
			return sprintf(
				/* translators: %d: hours */
				_n(
					'Appointments can be moved up to %d hour before they start. Please contact the studio.',
					'Appointments can be moved up to %d hours before they start. Please contact the studio.',
					CancellationRefund::window_hours(),
					'gather-grove-booking'
				),
				CancellationRefund::window_hours()
			);
		}

		return '';
	}

	/**
	 * Moves the booking. Returns ['status' => 'moved', 'session_id' => int]
	 * or ['status' => 'error', 'error_code' => string, 'message' => string].
	 *
	 * @return array{status:string, session_id?:int, error_code?:string, message?:string}
	 */
	public static function move( int $booking_id, string $new_start_utc, bool $as_staff = false ): array {
		$booking = self::load( $booking_id );
		if ( null === $booking ) {
			return self::error( 'not_found', __( 'Booking not found.', 'gather-grove-booking' ) );
		}

		$why = self::can_move( $booking, $as_staff );
		if ( '' !== $why ) {
			return self::error( 'not_movable', $why );
		}

		$service_id = (int) $booking->service_id;
		$old_id     = (int) $booking->session_id;
		$seats      = max( 1, (int) $booking->group_size );

		if ( $new_start_utc === (string) $booking->start_datetime ) {
			return self::error( 'same_time', __( 'That is already the time of this appointment.', 'gather-grove-booking' ) );
		}

		// The appointment keeps its length (and so its price).
		$length = Slots\ServiceLengths::minutes_between( (string) $booking->start_datetime, (string) $booking->end_datetime );
		// …and its provider (A3); a move to someone else is a new booking.
		$provider = (int) ( $booking->instructor_id ?? 0 );
		$slot     = AppointmentBookingService::validate_slot( $service_id, $new_start_utc, $length > 0 ? $length : null, $provider );
		if ( 'ok' !== ( $slot['status'] ?? '' ) ) {
			return self::error( (string) ( $slot['error_code'] ?? 'invalid_slot' ), (string) ( $slot['message'] ?? '' ) );
		}
		$resolved = (array) $slot['resolved'];

		if ( ! AppointmentBookingService::acquire_lock() ) {
			return self::error( 'slot_busy', __( 'We couldn\'t reserve that time just now. Please try again.', 'gather-grove-booking' ) );
		}

		global $wpdb;
		$wpdb->query( 'START TRANSACTION' );

		try {
			// 1. Free the old seat, so the booking never blocks its own move.
			$wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET seats_taken = CASE WHEN seats_taken > %d THEN seats_taken - %d ELSE 0 END WHERE id = %d',
					DbTables::sessions(),
					$seats,
					$seats,
					$old_id
				)
			);

			// 2. The same rules a new booking meets.
			$refusal = Slots\SlotPipeline::refusal( $service_id, $new_start_utc, (string) ( $resolved['end_utc'] ?? '' ), null, (int) $booking->client_id, $booking_id, $provider );
			if ( null !== $refusal ) {
				$wpdb->query( 'ROLLBACK' );
				return self::error( $refusal['code'], $refusal['message'] );
			}

			// 3. Take the new seat.
			$new_id = ( new AppointmentBookingService() )->create_or_reuse_session( $service_id, $new_start_utc, $resolved );
			$new    = $new_id > 0
				? $wpdb->get_row( $wpdb->prepare( 'SELECT id, capacity, seats_taken, status FROM %i WHERE id = %d FOR UPDATE', DbTables::sessions(), $new_id ) )
				: null;
			if ( ! $new || 'scheduled' !== (string) $new->status ) {
				$wpdb->query( 'ROLLBACK' );
				return self::error( 'session_create_failed', __( 'Could not reserve that time. Please try again.', 'gather-grove-booking' ) );
			}
			if ( (int) $new->seats_taken + $seats > (int) $new->capacity ) {
				$wpdb->query( 'ROLLBACK' );
				return self::error( 'capacity_full', __( 'That time has just filled up. Please choose another.', 'gather-grove-booking' ) );
			}

			$wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET seats_taken = seats_taken + %d, updated_at = %s WHERE id = %d',
					DbTables::sessions(),
					$seats,
					gmdate( 'Y-m-d H:i:s' ),
					$new_id
				)
			);

			// 4. Move the booking (and any guest seats riding on it).
			$wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET session_id = %d, updated_at = %s WHERE id = %d OR parent_booking_id = %d',
					DbTables::bookings(),
					$new_id,
					gmdate( 'Y-m-d H:i:s' ),
					$booking_id,
					$booking_id
				)
			);

			if ( '' !== $wpdb->last_error ) {
				$wpdb->query( 'ROLLBACK' );
				Logger::error( 'AppointmentReschedule::move — write failed', [ 'booking_id' => $booking_id, 'error' => $wpdb->last_error ] );
				return self::error( 'move_failed', __( 'Could not move this appointment. Please try again.', 'gather-grove-booking' ) );
			}

			$wpdb->query( 'COMMIT' );
		} finally {
			AppointmentBookingService::release_lock();
		}

		foreach ( [ $old_id, $new_id ] as $session_id ) {
			InstructorCalendarFeed::flush_for_session( $session_id );
		}

		/**
		 * An appointment booking moved to another session of the same service.
		 *
		 * @param int $booking_id
		 * @param int $old_session_id
		 * @param int $new_session_id
		 */
		do_action( self::ACTION, $booking_id, $old_id, $new_id );

		return [ 'status' => 'moved', 'session_id' => $new_id ];
	}

	/** @return array{status:string, error_code:string, message:string} */
	private static function error( string $code, string $message ): array {
		return [ 'status' => 'error', 'error_code' => $code, 'message' => $message ];
	}
}
