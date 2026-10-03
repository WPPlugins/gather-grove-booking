<?php
/**
 * SlotPipeline — the one place an appointment slot is decided
 * (appointments-parity spec §4.1).
 *
 *   candidates = AvailabilityService::generate_slots()   weekly rows → stride
 *              → past            already started
 *              → too_soon        minimum notice (§4.2)
 *              → outside_window  booking window (§4.2)
 *              → studio_closed   closures that close appointments
 *              → slot_conflict   provider / room / buffers
 *              → calendar_busy   external busy time (filter; none shipped)
 *              → daily_limit     appointments a day (§4.2)
 *              → client_limit    per person per day / week (§4.2)
 *              → full            remaining capacity
 *
 * listing() narrows a range for the slots endpoint and the "next available"
 * tags; refusal() runs the same stages for the one slot a client submits, so
 * the listing and the booking can never disagree. Every scheduling rule is a
 * stage here (rule 181).
 *
 * Pass a SlotTrace to learn which stage removed each candidate.
 *
 * @package GatherGrove\Booking\Services\Slots
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services\Slots;

use GatherGrove\Booking\Services\AvailabilityService;

defined( 'ABSPATH' ) || exit;

final class SlotPipeline {

	/** @return list<SlotStage> In order. */
	public static function stages(): array {
		return [
			new PastStage(),
			new NoticeStage(),
			new WindowStage(),
			new ClosureStage(),
			new ConflictStage(),
			new ExternalBusyStage(),
			new DailyLimitStage(),
			new ClientLimitStage(),
			new CapacityStage(),
		];
	}

	/**
	 * The bookable slots of a service between two UTC times.
	 *
	 * @return list<array<string, mixed>> generate_slots() tuples plus seats_taken / session_id.
	 */
	public static function listing( int $service_id, string $from_utc, string $to_utc, ?SlotTrace $trace = null, ?string $now_utc = null, int $client_id = 0, ?int $duration_min = null, ?int $provider_id = null ): array {
		$providers = null !== $provider_id ? [ $provider_id ] : self::providers( $service_id );

		if ( count( $providers ) <= 1 ) {
			$one   = (int) ( $providers[0] ?? 0 );
			$slots = AvailabilityService::generate_slots( $service_id, $from_utc, $to_utc, $duration_min, $one );
			$ctx   = SlotContext::for_service( $service_id, $from_utc, $to_utc, $now_utc, $client_id, 0, $one );
			$out   = self::run( self::stages(), $slots, $ctx, $trace );
			foreach ( $out as &$slot ) {
				$slot['provider_ids'] = [ $one ];
			}
			unset( $slot );
			return $out;
		}

		// Several providers (A3): each one's own listing, merged by start. A
		// time is offered while ANY of them can take it; provider_ids says who.
		$by_start = [];
		foreach ( $providers as $one ) {
			$slots = AvailabilityService::generate_slots( $service_id, $from_utc, $to_utc, $duration_min, $one );
			$ctx   = SlotContext::for_service( $service_id, $from_utc, $to_utc, $now_utc, $client_id, 0, $one );
			foreach ( self::run( self::stages(), $slots, $ctx ) as $slot ) {
				$key = (string) $slot['start_utc'];
				if ( ! isset( $by_start[ $key ] ) ) {
					$slot['provider_ids'] = [ $one ];
					$slot['session_id']   = null;
					$by_start[ $key ]     = $slot;
					continue;
				}
				$by_start[ $key ]['provider_ids'][] = $one;
				$by_start[ $key ]['capacity']        = max( (int) $by_start[ $key ]['capacity'], (int) $slot['capacity'] );
			}
		}
		ksort( $by_start );
		return array_values( $by_start );
	}

	/**
	 * The providers a service is booked with, in priority order: its whole
	 *
	 * @return list<int>
	 */
	public static function providers( int $service_id ): array {
		$all = ServiceProviders::for_service( $service_id );
		if ( count( $all ) > 1 && ! self::multi_provider_enabled() ) {
			return array_slice( $all, 0, 1 );
		}
		return $all;
	}

	/**
	 */
	public static function multi_provider_enabled(): bool {
		
		return false;
	}

	/**
	 * Runs stages over a candidate list.
	 *
	 * @param list<SlotStage>            $stages
	 * @param list<array<string, mixed>> $slots
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function run( array $stages, array $slots, SlotContext $ctx, ?SlotTrace $trace = null ): array {
		$trace?->start( $slots );

		foreach ( $stages as $stage ) {
			if ( empty( $slots ) ) {
				break;
			}
			$after = $stage->apply( $slots, $ctx );
			$trace?->record( $stage, $slots, $after );
			$slots = $after;
		}

		return $slots;
	}

	/**
	 * Booking-time check for one slot the availability rows already allow
	 * (AppointmentBookingService::validate_slot()). Returns null when every
	 * stage agrees, else the first objection.
	 *
	 * @return array{code:string, message:string}|null
	 */
	public static function refusal( int $service_id, string $start_utc, string $end_utc, ?string $now_utc = null, int $client_id = 0, int $exclude_booking_id = 0, int $provider_id = 0 ): ?array {
		$ctx = SlotContext::for_service( $service_id, $start_utc, $end_utc, $now_utc, $client_id, $exclude_booking_id, $provider_id );

		foreach ( self::stages() as $stage ) {
			$message = $stage->refusal( $ctx, $start_utc, $end_utc );
			if ( '' !== $message ) {
				return [ 'code' => $stage->key(), 'message' => $message ];
			}
		}

		return null;
	}
}
