<?php
/**
 * AppointmentBookingService — converts a (service_id, slot_start_utc)
 * pair into a booking by atomically creating or reusing the
 * corresponding gg_sessions row, then delegating to
 * BookingService::create_booking().
 *
 * Slot validation: every booked slot must map to an availability row
 * for the service. The row's day_of_week / time window / stride
 * (slot_interval_min) determine which slot starts are legal. Anything
 * else returns an `invalid_slot` error before any DB writes.
 *
 * Concurrency: gg_sessions has UNIQUE KEY service_provider_slot (service_id,
 * instructor_id, start_datetime) — one row per provider per start (A3; it
 * was service_slot (service_id,
 * start_datetime). Two clients booking the same fresh slot at the same
 * instant both reach create_or_reuse_session() — the loser hits the
 * duplicate key, retries the SELECT, and shares the winner's session
 * row. BookingService then runs its existing SELECT … FOR UPDATE on
 * the seat increment so capacity is enforced even with multi-seat
 * services.
 *
 * See Appointments arc Rule 127 + Stage 3.B.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\DemoMode;
use GatherGrove\Booking\Utilities\Logger;

defined( 'ABSPATH' ) || exit;

final class AppointmentBookingService {

	/**
	 * Validates that `$slot_start_utc` is a legitimate slot for the
	 * service. Returns:
	 *   ['status' => 'ok',     'row' => object,  'resolved' => array]
	 *   ['status' => 'error',  'error_code' => string, 'message' => string]
	 *
	 * The resolved array carries:
	 *   - slot_duration_min, capacity (from the matching availability row)
	 *   - instructor_id, location_id, room_id (from service-level meta)
	 *   - end_utc (start + duration)
	 *
	 * @return array
	 */
	public static function validate_slot( int $service_id, string $slot_start_utc, ?int $duration_min = null, int $provider_id = 0 ): array {
		if ( $service_id <= 0 ) {
			return self::error( 'invalid_service', __( 'Invalid service.', 'gather-grove-booking' ) );
		}

		if ( 'ggrove_service' !== get_post_type( $service_id ) ) {
			return self::error( 'invalid_service', __( 'Service not found.', 'gather-grove-booking' ) );
		}

		if ( 'publish' !== get_post_status( $service_id ) ) {
			return self::error( 'service_unavailable', __( 'This service is not currently available for booking.', 'gather-grove-booking' ) );
		}

		try {
			$slot_utc = new \DateTimeImmutable( $slot_start_utc, new \DateTimeZone( 'UTC' ) );
		} catch ( \Throwable $e ) {
			return self::error( 'invalid_slot', __( 'Invalid slot time.', 'gather-grove-booking' ) );
		}

		$rows      = AvailabilityService::rows_for( $service_id, $provider_id );
		$overrides = Slots\DateOverrides::for_service( $service_id );
		if ( empty( $rows ) && empty( $overrides ) ) {
			return self::error( 'no_availability', __( 'This service has no availability configured.', 'gather-grove-booking' ) );
		}

		// Date-specific hours replace the weekly hours on their date.
		$date = (string) wp_date( 'Y-m-d', $slot_utc->getTimestamp() );
		if ( isset( $overrides[ $date ] ) ) {
			$rows = Slots\DateOverrides::rows_for( $service_id, $date, $overrides[ $date ], wp_timezone_string() );
		}

		// One of the service's lengths (Slots\ServiceLengths); a length it
		// isn't offered for is refused before anything is written.
		if ( null !== $duration_min && $duration_min > 0 ) {
			if ( null === Slots\ServiceLengths::find( $service_id, $duration_min ) ) {
				return self::error( 'invalid_length', __( 'That length isn\'t offered for this service.', 'gather-grove-booking' ) );
			}
			$rows = AvailabilityService::with_length( $rows, $duration_min );
		}

		foreach ( $rows as $row ) {
			$match = self::row_contains_slot( $row, $slot_utc );
			if ( null === $match ) {
				continue;
			}

			$resolved = self::resolve_attributes( $service_id, $row, $match['end_utc'], $provider_id );

			return [
				'status'   => 'ok',
				'row'      => $row,
				'resolved' => $resolved,
			];
		}

		return self::error( 'invalid_slot', __( 'The selected time is not an available slot.', 'gather-grove-booking' ) );
	}

	/**
	 * Books an appointment. Validates the slot, creates or reuses the
	 * gg_sessions row, then delegates to BookingService::create_booking().
	 *
	 * @param array $args See BookingService::create_booking() for the
	 *                    booking-level args; this method additionally
	 *                    requires `service_id` + `slot_start_utc` and
	 *                    rejects any `session_id` passed by the caller.
	 *
	 * @return array Same shape as BookingService::create_booking().
	 */
	public function book( array $args ): array {
		$service_id     = isset( $args['service_id'] )      ? absint( $args['service_id'] )      : 0;
		$slot_start_utc = isset( $args['slot_start_utc'] )  ? (string) $args['slot_start_utc']   : '';

		if ( $service_id <= 0 || '' === $slot_start_utc ) {
			return [
				'status'     => 'error',
				'booking_id' => 0,
				'message'    => __( 'service_id and slot_start_utc are required.', 'gather-grove-booking' ),
				'error_code' => 'invalid_input',
			];
		}

		$duration_min = isset( $args['duration_min'] ) ? absint( $args['duration_min'] ) : 0;
		$requested    = isset( $args['provider_id'] ) ? absint( $args['provider_id'] ) : 0;

		// The slot pipeline's booking-time check (closures, provider / room /
		// buffers #256, external busy time, limits), re-run here because the
		// listing the client saw can be minutes old or hand-written — and,
		// with several providers (A3), the provider is chosen here. The lock
		// makes check-then-book atomic across appointment bookings: without
		// it two clients could take one provider on two different services
		// in the same instant, each seeing the other's slot as free.
		$locked = self::acquire_lock();
		if ( ! $locked ) {
			return [
				'status'     => 'error',
				'booking_id' => 0,
				'message'    => __( 'We couldn\'t reserve that time just now. Please try again.', 'gather-grove-booking' ),
				'error_code' => 'slot_busy',
			];
		}

		try {
			$choice = self::choose( $service_id, $slot_start_utc, $duration_min > 0 ? $duration_min : null, (int) ( $args['client_id'] ?? 0 ), $requested );
			if ( 'ok' !== $choice['status'] ) {
				return [
					'status'     => 'error',
					'booking_id' => 0,
					'message'    => (string) $choice['message'],
					'error_code' => (string) $choice['error_code'],
				];
			}
			$resolved = $choice['resolved'];

			return $this->book_validated( $args, $service_id, $slot_start_utc, $resolved );
		} finally {
			self::release_lock();
		}
	}

	/**
	 * The part of book() that runs under the appointment lock.
	 *
	 * @return array Same shape as BookingService::create_booking().
	 */
	private function book_validated( array $args, int $service_id, string $slot_start_utc, array $resolved ): array {
		$session_id = $this->create_or_reuse_session( $service_id, $slot_start_utc, $resolved );
		if ( $session_id <= 0 ) {
			return [
				'status'     => 'error',
				'booking_id' => 0,
				'message'    => __( 'Could not reserve the session for this slot. Please try again.', 'gather-grove-booking' ),
				'error_code' => 'session_create_failed',
			];
		}

		// Hand off to BookingService — the existing engine handles capacity,
		// membership, waiver, approval, overdraft, transactions, audit log.
		// All gates resolve their meta via resolve_booking_subject (rule 127)
		// since the session row's service_id is now populated.
		$booking_args = array_merge(
			[
				'booking_type' => 'appointment',
			],
			$args,
			[
				// Force these so callers can't smuggle conflicting values.
				'session_id' => $session_id,
			]
		);

		// Strip our service-specific keys before handing off — BookingService
		// only knows about session_id.
		unset( $booking_args['service_id'], $booking_args['slot_start_utc'], $booking_args['duration_min'], $booking_args['provider_id'] );

		$booking_service = new BookingService();
		return $booking_service->create_booking( $booking_args );
	}

	/**
	 * Picks who takes a slot (appointments A3) and returns the slot as they
	 * would take it.
	 *
	 * The client's chosen provider when they named one (it must be one of the
	 * service's), else every provider in assignment order — "balanced"
	 * (fewest appointments that studio day, then least recently booked) or
	 * "priority" (the list as ordered), per `gg_service_assign`. A candidate
	 * is taken when the slot is in their hours, every slot-pipeline rule lets
	 * them have it, and their session at that start has a seat. Called under
	 * the appointment lock by book(), and without it by the card pre-checks.
	 *
	 * @return array{status:string, provider_id?:int, resolved?:array<string,mixed>, error_code?:string, message?:string}
	 */
	public static function choose( int $service_id, string $slot_start_utc, ?int $duration_min, int $client_id, int $requested = 0, int $exclude_booking_id = 0 ): array {
		$providers = Slots\SlotPipeline::providers( $service_id );

		if ( $requested > 0 ) {
			if ( ! in_array( $requested, $providers, true ) ) {
				return self::error( 'invalid_provider', __( 'That person isn\'t available for this service.', 'gather-grove-booking' ) );
			}
			$candidates = [ $requested ];
		} else {
			$candidates = [] === $providers ? [ 0 ] : self::assignment_order( $service_id, $providers, $slot_start_utc );
		}

		$last = null;
		$full = null;
		foreach ( $candidates as $provider ) {
			$slot = self::validate_slot( $service_id, $slot_start_utc, $duration_min, $provider );
			if ( 'ok' !== ( $slot['status'] ?? '' ) ) {
				$last = $last ?? $slot;
				continue;
			}
			$end     = (string) ( $slot['resolved']['end_utc'] ?? '' );
			$refusal = Slots\SlotPipeline::refusal( $service_id, $slot_start_utc, $end, null, $client_id, $exclude_booking_id, $provider );
			if ( null !== $refusal ) {
				$last = self::error( $refusal['code'], $refusal['message'] );
				continue;
			}
			if ( self::provider_slot_full( $service_id, $provider, $slot_start_utc ) ) {
				$full = $full ?? [ 'status' => 'ok', 'provider_id' => $provider, 'resolved' => $slot['resolved'] ];
				continue;
			}
			return [ 'status' => 'ok', 'provider_id' => $provider, 'resolved' => $slot['resolved'] ];
		}

		// Everyone who could take it is full: hand back the first of them, so
		// BookingService waitlists the client exactly as it always has.
		if ( null !== $full ) {
			return $full;
		}

		return $last ?? self::error( 'invalid_slot', __( 'The selected time is not an available slot.', 'gather-grove-booking' ) );
	}

	/**
	 * Providers in the order "anyone available" tries them.
	 *
	 * @param list<int> $providers In priority order.
	 *
	 * @return list<int>
	 */
	public static function assignment_order( int $service_id, array $providers, string $slot_start_utc ): array {
		if ( count( $providers ) <= 1 || 'priority' === (string) get_post_meta( $service_id, 'gg_service_assign', true ) ) {
			return $providers;
		}

		global $wpdb;
		$tz       = wp_timezone();
		$day      = new \DateTimeImmutable( (string) wp_date( 'Y-m-d', (int) strtotime( $slot_start_utc . ' UTC' ) ) . ' 00:00:00', $tz );
		$from     = $day->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		$to       = $day->modify( '+1 day' )->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		$in       = implode( ',', array_map( 'intval', $providers ) ); // Bound as one string for FIND_IN_SET.
		$sessions = DbTables::sessions();
		$bookings = DbTables::bookings();

		$day_counts = $wpdb->get_results( $wpdb->prepare(
			"SELECT instructor_id, COUNT(*) AS n FROM %i
			 WHERE FIND_IN_SET( instructor_id, %s ) AND status = 'scheduled' AND seats_taken > 0
			   AND COALESCE( service_id, 0 ) > 0 AND start_datetime >= %s AND start_datetime < %s
			 GROUP BY instructor_id",
			$sessions, $in, $from, $to
		), OBJECT_K );
		$last_booked = $wpdb->get_results( $wpdb->prepare(
			"SELECT s.instructor_id, MAX( b.created_at ) AS at FROM %i b JOIN %i s ON s.id = b.session_id
			 WHERE FIND_IN_SET( s.instructor_id, %s ) AND COALESCE( s.service_id, 0 ) > 0
			 GROUP BY s.instructor_id",
			$bookings, $sessions, $in
		), OBJECT_K );

		$rank = array_flip( $providers );
		$out  = $providers;
		usort( $out, static function ( int $a, int $b ) use ( $day_counts, $last_booked, $rank ): int {
			$na = (int) ( $day_counts[ $a ]->n ?? 0 );
			$nb = (int) ( $day_counts[ $b ]->n ?? 0 );
			if ( $na !== $nb ) {
				return $na <=> $nb;
			}
			$la = (string) ( $last_booked[ $a ]->at ?? '' );
			$lb = (string) ( $last_booked[ $b ]->at ?? '' );
			if ( $la !== $lb ) {
				return strcmp( $la, $lb ); // Never booked ('') sorts first.
			}
			return $rank[ $a ] <=> $rank[ $b ];
		} );
		return $out;
	}

	/** Whether the provider's session at this start has no seat left. */
	private static function provider_slot_full( int $service_id, int $provider_id, string $slot_start_utc ): bool {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT capacity, seats_taken FROM %i WHERE service_id = %d AND instructor_id = %d AND start_datetime = %s AND status = 'scheduled'",
			DbTables::sessions(),
			$service_id,
			$provider_id,
			$slot_start_utc
		) );
		return $row && (int) $row->seats_taken >= (int) $row->capacity;
	}

	// -------------------------------------------------------------------
	// Internals
	// -------------------------------------------------------------------

	/**
	 * MySQL named lock serialising appointment bookings (#256), one per site.
	 *
	 * Named locks are server-wide, so a bare name queued every WordPress site
	 * sharing a MySQL server (shared hosting, multisite) behind each other's
	 * bookings. Scoped by database and table prefix; hashed because a lock
	 * name is capped at 64 characters.
	 */
	public static function lock_name(): string {
		global $wpdb;
		$db = defined( 'DB_NAME' ) ? (string) DB_NAME : '';
		return 'gg_appt_' . md5( $db . '|' . $wpdb->prefix );
	}

	/**
	 * Takes the appointment lock, waiting up to 10 seconds. Named locks are
	 * per connection and independent of the booking transaction.
	 */
	public static function acquire_lock(): bool {
		global $wpdb;
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 10 )', self::lock_name() ) );
	}

	public static function release_lock(): void {
		global $wpdb;
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', self::lock_name() ) );
	}

	/**
	 * Atomically inserts or fetches the gg_sessions row for this slot.
	 * Pairs with the UNIQUE KEY service_provider_slot (service_id,
	 * instructor_id, start_datetime) — before A3, service_slot (service_id, start_datetime)
	 * added in Stage 3.B so concurrent inserts collapse to a single row.
	 *
	 * Returns 0 on failure.
	 */
	public function create_or_reuse_session( int $service_id, string $slot_start_utc, array $resolved ): int {
		global $wpdb;

		$table   = DbTables::sessions();
		$end_utc = (string) ( $resolved['end_utc'] ?? '' );
		if ( '' === $end_utc ) {
			return 0;
		}

		// Snapshot the location's virtual URL at creation time — the same
		// copy semantics SessionGenerator uses for group-class rows.
		// AppointmentConfirmedEmail + the reminder senders read the session
		// row's virtual_url; without this snapshot every appointment at a
		// virtual location goes out with an empty join link.
		$location_id = (int) ( $resolved['location_id'] ?? 0 );
		$virtual_url = $location_id > 0
			? (string) get_post_meta( $location_id, 'gg_location_virtual_url', true )
			: '';

		// Try INSERT — the ON DUPLICATE KEY collapses concurrent attempts
		// to a single row (`id = id` is a no-op, so a reused row keeps its
		// existing virtual_url snapshot). We then SELECT to retrieve the id
		// either way.
		// Stamp is_demo from the SERVICE (Phase 2.5). This column was previously
		// omitted, so every appointment session defaulted to 0 — real — and
		// sandbox sessions survived the nightly purge that had already reclaimed
		// their bookings, leaving orphan rows to accumulate. Asking the service
		// also gives a live-flagged offering a real session, which is what lets
		// its bookings outlive the purge on a demo site.
		$session_is_demo = DemoMode::is_active() && ! DemoMode::is_live_offering( $service_id ) ? 1 : 0;

		// uuid MUST be in this column list. Sessions carry a UNIQUE uuid key
		// (rule 143) and every other session writer stamps Uuid::generate() —
		// this INSERT was the one omission, so every appointment session
		// landed uuid = ''. The FIRST one succeeded; the SECOND collided on
		// the unique key, was silently swallowed by ON DUPLICATE KEY, and the
		// follow-up SELECT found no row for the new slot — every appointment
		// after the first on an install failed with session_create_failed
		// (caught on the chakrabreathing 1.94.0 deploy). A concurrent
		// same-slot duplicate still collapses via the service_provider_slot key; the
		// loser's freshly generated uuid is simply discarded.
		$wpdb->query(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"INSERT INTO %i
				(uuid, class_id, service_id, instructor_id, location_id, room_id,
				 start_datetime, end_datetime, capacity, seats_taken, status,
				 is_substitute, is_overridden, virtual_url, is_demo, created_at, updated_at)
				VALUES
				(%s, 0, %d, %d, %d, %d, %s, %s, %d, 0, 'scheduled',
				 0, 0, %s, %d, %s, %s)
				ON DUPLICATE KEY UPDATE id = id",
				$table,
				\GatherGrove\Booking\Utilities\Uuid::generate(),
				$service_id,
				(int) ( $resolved['instructor_id'] ?? 0 ),
				$location_id,
				(int) ( $resolved['room_id']       ?? 0 ),
				$slot_start_utc,
				$end_utc,
				(int) ( $resolved['capacity'] ?? 1 ),
				$virtual_url,
				$session_is_demo,
				gmdate( 'Y-m-d H:i:s' ),
				gmdate( 'Y-m-d H:i:s' )
			)
		);

		if ( $wpdb->last_error ) {
			Logger::error( 'AppointmentBookingService::create_or_reuse_session — INSERT failed', [
				'service_id'  => $service_id,
				'slot_start'  => $slot_start_utc,
				'error'       => $wpdb->last_error,
			] );
			return 0;
		}

		$session_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SELECT id FROM %i WHERE service_id = %d AND instructor_id = %d AND start_datetime = %s LIMIT 1",
				$table,
				$service_id,
				(int) ( $resolved['instructor_id'] ?? 0 ),
				$slot_start_utc
			)
		);

		// The slot's row may be a leftover nobody holds a seat in: cancelled
		// (a closure, an admin cancelling the session — BookingService refuses
		// a cancelled session, so the slot was shown and could never be
		// booked) or scheduled after its booking was cancelled, possibly for
		// another of the service's lengths. Reset it to this booking's end,
		// capacity and people whenever nobody holds a seat; a closure still in
		// force was already refused before this point.
		if ( $session_id > 0 ) {
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE %i
					 SET status = 'scheduled', cancelled_at = NULL, cancelled_by = NULL, cancellation_reason = NULL,
					     end_datetime = %s, capacity = %d, instructor_id = %d, location_id = %d, room_id = %d,
					     virtual_url = %s, virtual_url_source = NULL, zoom_meeting_id = NULL, updated_at = %s
					 WHERE id = %d AND status IN ( 'cancelled', 'scheduled' ) AND seats_taken = 0",
					$table,
					$end_utc,
					(int) ( $resolved['capacity'] ?? 1 ),
					(int) ( $resolved['instructor_id'] ?? 0 ),
					$location_id,
					(int) ( $resolved['room_id'] ?? 0 ),
					$virtual_url,
					gmdate( 'Y-m-d H:i:s' ),
					$session_id
				)
			);
		}

		return $session_id;
	}

	/**
	 * Returns slot end_utc + day_of_week match info if the row's window
	 * contains $slot_utc, or null if no match.
	 *
	 * @return array{end_utc:string,minutes_offset:int}|null
	 */
	private static function row_contains_slot( object $row, \DateTimeImmutable $slot_utc ): ?array {
		try {
			$row_tz = new \DateTimeZone( (string) ( $row->timezone ?? 'UTC' ) );
		} catch ( \Throwable $e ) {
			$row_tz = new \DateTimeZone( 'UTC' );
		}

		$slot_local = $slot_utc->setTimezone( $row_tz );

		// Day-of-week check.
		if ( (int) $slot_local->format( 'w' ) !== (int) $row->day_of_week ) {
			return null;
		}

		// Date bounds.
		if ( ! empty( $row->valid_from ) ) {
			$vf = new \DateTimeImmutable( $row->valid_from . ' 00:00:00', $row_tz );
			if ( $slot_local < $vf ) {
				return null;
			}
		}
		if ( ! empty( $row->valid_until ) ) {
			$vu = new \DateTimeImmutable( $row->valid_until . ' 23:59:59', $row_tz );
			if ( $slot_local > $vu ) {
				return null;
			}
		}

		// Time window: slot must start at or after window start, and slot
		// END must be at or before window end.
		[ $sh, $sm ] = self::split_time( (string) $row->start_time );
		[ $eh, $em ] = self::split_time( (string) $row->end_time );

		$window_start = $slot_local->setTime( $sh, $sm, 0 );
		$window_end   = $slot_local->setTime( $eh, $em, 0 );

		if ( $slot_local < $window_start ) {
			return null;
		}

		$slot_duration = (int) $row->slot_duration_min;
		$slot_interval = (int) $row->slot_interval_min;
		if ( $slot_duration <= 0 || $slot_interval <= 0 ) {
			return null;
		}

		$slot_end_local = $slot_local->modify( '+' . $slot_duration . ' minutes' );
		if ( $slot_end_local > $window_end ) {
			return null;
		}

		// Stride: minutes from window start to slot start must divide
		// evenly by slot_interval_min.
		$minutes_offset = (int) round( ( $slot_local->getTimestamp() - $window_start->getTimestamp() ) / 60 );
		if ( $minutes_offset < 0 || 0 !== $minutes_offset % $slot_interval ) {
			return null;
		}

		$slot_end_utc = $slot_end_local->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );

		return [
			'end_utc'        => $slot_end_utc,
			'minutes_offset' => $minutes_offset,
		];
	}

	private static function resolve_attributes( int $service_id, object $row, string $end_utc, int $provider_id = 0 ): array {
		return [
			'slot_duration_min' => (int) $row->slot_duration_min,
			'capacity'          => max( 1, (int) $row->capacity ),
			'instructor_id'     => $provider_id > 0 ? $provider_id : (int) get_post_meta( $service_id, 'gg_service_instructor_id', true ),
			'location_id'       => (int) get_post_meta( $service_id, 'gg_service_location_id',   true ),
			'room_id'           => (int) get_post_meta( $service_id, 'gg_service_room_id',       true ),
			'end_utc'           => $end_utc,
		];
	}

	/**
	 * @return array{0:int,1:int}
	 */
	private static function split_time( string $time ): array {
		$parts = explode( ':', $time );
		$h = isset( $parts[0] ) ? (int) $parts[0] : 0;
		$m = isset( $parts[1] ) ? (int) $parts[1] : 0;
		return [ max( 0, min( 23, $h ) ), max( 0, min( 59, $m ) ) ];
	}

	private static function error( string $code, string $message ): array {
		return [
			'status'     => 'error',
			'error_code' => $code,
			'message'    => $message,
		];
	}
}
