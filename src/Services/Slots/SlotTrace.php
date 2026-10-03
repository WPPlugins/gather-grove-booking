<?php
/**
 * SlotTrace — records which stage removed each candidate slot, so the setup
 * screen's preview and the admin "why isn't this time showing?" tool can say
 * "Closed: studio closure" instead of showing an unexplained gap.
 *
 * @package GatherGrove\Booking\Services\Slots
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services\Slots;

defined( 'ABSPATH' ) || exit;

final class SlotTrace {

	/** @var array<string, array{stage:string, reason:string}> start_utc => why. */
	private array $removed = [];

	/** @var list<string> Every candidate the pipeline started from. */
	private array $candidates = [];

	/** @param list<array<string, mixed>> $slots */
	public function start( array $slots ): void {
		$this->candidates = array_map( static fn( array $s ): string => (string) $s['start_utc'], $slots );
	}

	/**
	 * Notes every slot in $before that is missing from $after.
	 *
	 * @param list<array<string, mixed>> $before
	 * @param list<array<string, mixed>> $after
	 */
	public function record( SlotStage $stage, array $before, array $after ): void {
		$kept = [];
		foreach ( $after as $slot ) {
			$kept[ (string) $slot['start_utc'] ] = true;
		}
		foreach ( $before as $slot ) {
			$start = (string) $slot['start_utc'];
			if ( ! isset( $kept[ $start ] ) && ! isset( $this->removed[ $start ] ) ) {
				$this->removed[ $start ] = [ 'stage' => $stage->key(), 'reason' => $stage->reason() ];
			}
		}
	}

	/** @return array<string, array{stage:string, reason:string}> */
	public function removed(): array {
		return $this->removed;
	}

	/** @return list<string> */
	public function candidates(): array {
		return $this->candidates;
	}
}
