<?php
/**
 * ClosureStage — studio closures that close appointments (1.215.2).
 *
 * @package GatherGrove\Booking\Services\Slots
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services\Slots;

use GatherGrove\Booking\Services\AppointmentClosures;

defined( 'ABSPATH' ) || exit;

final class ClosureStage implements SlotStage {

	public function key(): string {
		return 'studio_closed';
	}

	public function reason(): string {
		return __( 'Studio closure', 'gather-grove-booking' );
	}

	public function apply( array $slots, SlotContext $ctx ): array {
		return AppointmentClosures::filter_slots( $slots, $ctx->service_id, $ctx->provider_id );
	}

	public function refusal( SlotContext $ctx, string $start_utc, string $end_utc ): string {
		return AppointmentClosures::closed_message( $ctx->service_id, $start_utc, $end_utc, $ctx->provider_id );
	}
}
