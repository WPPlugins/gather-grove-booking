<?php
/**
 * SlotContext — what every slot stage needs to know about one listing or
 * one booking attempt: the service, the UTC range, "now", and the service's
 * provider, room and buffers.
 *
 * @package GatherGrove\Booking\Services\Slots
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services\Slots;

use GatherGrove\Booking\Services\AppointmentConflicts;

defined( 'ABSPATH' ) || exit;

final class SlotContext {

	/**
	 * @param array{instructor_id:int, room_id:int, before:int, after:int} $resources
	 */
	public function __construct(
		public readonly int $service_id,
		public readonly string $from_utc,
		public readonly string $to_utc,
		public readonly string $now_utc,
		public readonly array $resources,
		public readonly int $client_id = 0,
		public readonly int $exclude_booking_id = 0,
		public readonly int $provider_id = 0
	) {
	}

	/**
	 * A context for a service, reading its provider, room and buffers.
	 *
	 * @param int $client_id          Who is booking (gg_clients.id), 0 when unknown (a guest, a public listing).
	 * @param int $exclude_booking_id A booking being moved, which never counts against its own move.
	 * @param int $provider_id        The provider this slot is for (A3); 0 = the service's own.
	 */
	public static function for_service( int $service_id, string $from_utc, string $to_utc, ?string $now_utc = null, int $client_id = 0, int $exclude_booking_id = 0, int $provider_id = 0 ): self {
		return new self(
			$service_id,
			$from_utc,
			$to_utc,
			$now_utc ?? gmdate( 'Y-m-d H:i:s' ),
			AppointmentConflicts::service_resources( $service_id, $provider_id ),
			$client_id,
			$exclude_booking_id,
			$provider_id
		);
	}
}
