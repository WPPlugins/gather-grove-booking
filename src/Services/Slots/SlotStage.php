<?php
/**
 * SlotStage — one rule in the appointment slot pipeline (appointments-parity
 * spec §4.1).
 *
 * A stage does two jobs, and both must agree: apply() narrows a listing, and
 * refusal() answers for one slot at booking time. A rule that only lives in
 * the listing can be walked around by a hand-written request; a rule that only
 * lives at submit time shows clients times they can't have.
 *
 * @package GatherGrove\Booking\Services\Slots
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services\Slots;

defined( 'ABSPATH' ) || exit;

interface SlotStage {

	/** Stable machine key, used by the trace and in error codes. */
	public function key(): string;

	/** Why a slot this stage removed is missing, for the studio (trace). */
	public function reason(): string;

	/**
	 * Narrows a listing. Slots keep their shape; a stage may annotate them
	 * (the capacity stage sets remaining capacity, seats_taken, session_id).
	 *
	 * @param list<array<string, mixed>> $slots Sorted by start_utc.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function apply( array $slots, SlotContext $ctx ): array;

	/**
	 * Booking-time check for one slot: a message the client can read, or ''
	 * when this stage has no objection. Stages whose rule BookingService
	 * already enforces inside its transaction (capacity, the past) answer ''.
	 */
	public function refusal( SlotContext $ctx, string $start_utc, string $end_utc ): string;
}
