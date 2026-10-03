<?php
/**
 * ConflictStage — the provider's other sessions and the room, widened by the
 * service's buffers (#256).
 *
 * @package GatherGrove\Booking\Services\Slots
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services\Slots;

use GatherGrove\Booking\Services\AppointmentConflicts;

defined( 'ABSPATH' ) || exit;

final class ConflictStage implements SlotStage {

	public function key(): string {
		return 'slot_conflict';
	}

	public function reason(): string {
		return __( 'Provider or room already booked', 'gather-grove-booking' );
	}

	public function apply( array $slots, SlotContext $ctx ): array {
		return AppointmentConflicts::filter_slots( $slots, $ctx->service_id, $ctx->resources );
	}

	public function refusal( SlotContext $ctx, string $start_utc, string $end_utc ): string {
		return AppointmentConflicts::conflict_message( $ctx->service_id, $start_utc, $end_utc, $ctx->resources );
	}
}
