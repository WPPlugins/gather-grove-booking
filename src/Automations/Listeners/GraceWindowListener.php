<?php
/**
 * Schedules the time-driven grace-window automations (pwyw spec §7a).
 *
 * Both moments are KNOWN the instant a failed renewal opens a grace window
 * — grace_until is stamped on the row — so this listener schedules the
 * whole pair up front rather than adding a daily sweep:
 *
 *   membership_grace_ending   at grace_until − delay (default 3 days)
 *   membership_grace_expired  at grace_until
 *
 * and cancels any pending pair when the payment cures. Senders ALSO
 * re-verify status + grace_until at dispatch time, so a cure that races
 * the queue (or a cancel this listener never heard about) still results
 * in a silent skip, never a wrong email.
 *
 * Idempotency keys carry the grace_until date, so each dunning episode is
 * its own pair — Stripe fires invoice.payment_failed on every retry of the
 * same invoice, and those re-fires dedupe against the existing rows.
 *
 * Hooks consumed:
 *   gather_grove_membership_payment_failed ($client_package_id, $user_id)
 *   gather_grove_membership_payment_cured  ($client_package_id, $user_id)
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Automations\Listeners;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Automations\AutomationConfig;
use GatherGrove\Booking\Automations\AutomationScheduler;
use GatherGrove\Booking\Automations\AutomationType;
use GatherGrove\Booking\Utilities\Logger;

final class GraceWindowListener {

	public function init(): void {
		add_action( 'gather_grove_membership_payment_failed', [ $this, 'on_payment_failed' ], 10, 2 );
		add_action( 'gather_grove_membership_payment_cured', [ $this, 'on_payment_cured' ], 10, 2 );
	}

	public function on_payment_failed( int $client_package_id, int $user_id ): void {
		global $wpdb;

		if ( $client_package_id <= 0 ) {
			return;
		}

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, client_id, status, grace_until
				 FROM %i
				 WHERE id = %d",
				DbTables::client_packages(),
				$client_package_id
			)
		);

		// No grace window on this row (package opted out, or a first charge
		// that never succeeded) — the §7a immediate notifications already
		// fired; there is simply no future moment to schedule.
		if ( ! $row || 'past_due' !== ( $row->status ?? '' ) || empty( $row->grace_until ) ) {
			return;
		}

		$client_id = (int) ( $row->client_id ?? 0 );

		try {
			$grace_until = new \DateTimeImmutable( (string) $row->grace_until, new \DateTimeZone( 'UTC' ) );
		} catch ( \Throwable $e ) {
			Logger::error( 'GraceWindowListener: grace_until parse failed', [ 'error' => $e->getMessage() ] );
			return;
		}

		$now     = new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		$episode = $grace_until->format( 'Y-m-d' );

		// Ending-soon warning — only when the window is long enough that the
		// warning lands meaningfully before the deadline; a 2-day grace with
		// a 3-day lead would fire "ending soon" before "it failed" sank in.
		$ending_type = AutomationType::MEMBERSHIP_GRACE_ENDING;
		if ( AutomationConfig::is_enabled( $ending_type ) ) {
			$days = AutomationConfig::delay( $ending_type );
			if ( null === $days || $days <= 0 ) {
				$days = 3;
			}
			$warn_at = $grace_until->modify( '-' . $days . ' days' );
			if ( $warn_at > $now ) {
				AutomationScheduler::schedule(
					$ending_type,
					$warn_at,
					[
						'client_id'       => $client_id,
						'related_id'      => $client_package_id,
						'related_type'    => 'client_package',
						'idempotency_key' => $ending_type . ':client_package_' . $client_package_id . ':' . $episode,
					]
				);
			}
		}

		$expired_type = AutomationType::MEMBERSHIP_GRACE_EXPIRED;
		if ( AutomationConfig::is_enabled( $expired_type ) ) {
			AutomationScheduler::schedule(
				$expired_type,
				$grace_until,
				[
					'client_id'       => $client_id,
					'related_id'      => $client_package_id,
					'related_type'    => 'client_package',
					'idempotency_key' => $expired_type . ':client_package_' . $client_package_id . ':' . $episode,
				]
			);
		}
	}

	/**
	 * A cure closes the episode — pending grace rows must not fire. The
	 * senders would skip them anyway (status is no longer past_due), but
	 * cancelling keeps the queue honest instead of full of dead rows.
	 */
	public function on_payment_cured( int $client_package_id, int $user_id ): void {
		if ( $client_package_id <= 0 ) {
			return;
		}

		foreach ( [ AutomationType::MEMBERSHIP_GRACE_ENDING, AutomationType::MEMBERSHIP_GRACE_EXPIRED ] as $type ) {
			AutomationScheduler::cancel( [
				'automation_type' => $type,
				'related_id'      => $client_package_id,
				'related_type'    => 'client_package',
			] );
		}
	}
}
