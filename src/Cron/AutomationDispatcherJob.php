<?php
/**
 * 5-minute cron entry point for the automation dispatcher.
 *
 * Wraps AutomationDispatcher::run() so CronManager has a stable hook
 * target. Runs on the existing gather_grove_five_minutes schedule (rules 84/89 —
 * shared with BookingCleanupJob and WaitlistExpiryJob, no new schedule
 * needed).
 *
 * This file is the queue *consumer*. The queue *producers* are the
 * various Listener classes that ship with each subsequent phase
 * (BookingListener, PackageListener, SessionListener, etc.).
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Cron;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Automations\AutomationDispatcher;
use GatherGrove\Booking\Utilities\Logger;

final class AutomationDispatcherJob {

	public const HOOK = 'gather_grove_dispatch_automations';

	public function run(): void {
		try {
			( new AutomationDispatcher() )->run();
		} catch ( \Throwable $e ) {
			Logger::error( 'AutomationDispatcherJob: dispatcher threw', [
				'error' => $e->getMessage(),
			] );
		}
	}
}
