<?php
/**
 * Sweeps expired waitlist offers and advances the queue.
 *
 * Runs every 5 minutes via WP-Cron on the
 * gather_grove_expire_waitlist_notifications hook.  Delegates to
 * WaitlistService::expire_stale_notifications(), which marks any
 * status='notified' rows past their accept_by deadline as 'expired'
 * and then calls promote_next() for each affected session so the
 * next person in line is offered the seat.
 *
 * Without this, a notified client who never responds would hold the
 * open seat indefinitely — blocking every waiter behind them from
 * ever being promoted.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Cron;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Services\WaitlistService;

final class WaitlistExpiryJob {

	/**
	 * The WP-Cron hook name for this job.
	 */
	public const HOOK = 'gather_grove_expire_waitlist_notifications';

	/**
	 * Entry point called by the cron hook.
	 */
	public function run(): void {
		( new WaitlistService() )->expire_stale_notifications();
	}
}
