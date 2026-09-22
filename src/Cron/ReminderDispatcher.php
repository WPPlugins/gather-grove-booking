<?php
/**
 * Schedules the gather_grove_send_reminders cron event.
 *
 * This class is responsible only for scheduling — it registers the WP-Cron
 * event that fires twice daily.  The actual work (querying bookings and
 * dispatching reminder emails) is handled by
 * NotificationService::send_upcoming_reminders(), which is registered as a
 * callback to gather_grove_send_reminders in NotificationService::init().
 *
 * CronManager::init() calls ReminderDispatcher::init() so the schedule is
 * set up at the same time as the other cron events.
 * CronManager::deactivate() calls ReminderDispatcher::deactivate() to clean
 * up the scheduled event on plugin deactivation.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Cron;

defined( 'ABSPATH' ) || exit;

final class ReminderDispatcher {

	/**
	 * WP-Cron hook fired twice daily to trigger reminder delivery.
	 */
	public const HOOK = 'gather_grove_send_reminders';

	/**
	 * Registers the wp_loaded callback that ensures the event is scheduled.
	 *
	 * Called by CronManager::init().
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'wp_loaded', [ $this, 'schedule_event' ] );
	}

	/**
	 * Schedules the twice-daily cron event if it is not already queued.
	 *
	 * Safe to call on every request — wp_next_scheduled() returns immediately
	 * when the event is already registered.
	 *
	 * @return void
	 */
	public function schedule_event(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time(), 'twicedaily', self::HOOK );
		}
	}

	/**
	 * Removes the scheduled cron event on plugin deactivation.
	 *
	 * Called by CronManager::deactivate().
	 *
	 * @return void
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}
}
