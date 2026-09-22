<?php
/**
 * Registers and manages all plugin cron schedules and events.
 *
 * Three WP-Cron hooks are registered:
 *
 *  gather_grove_generate_sessions        — runs daily
 *    → SessionGenerator::generate()
 *    Processes up to BATCH_SIZE classes per run.  Catches up any class
 *    that has fallen behind the horizon.
 *
 *  gather_grove_extend_session_horizon   — runs every 12 hours (gather_grove_twice_daily)
 *    → SessionGenerator::extend_horizon()
 *    Walks all active classes and tops them up to HORIZON_DAYS ahead.
 *    Exits quickly for classes that are already sufficiently generated.
 *
 *  gather_grove_complete_past_sessions   — runs daily
 *    → SessionCompletionJob::run()
 *    Finds all sessions with status='scheduled' whose end_datetime has
 *    passed. Marks them 'completed' and seeds attendance records for
 *    confirmed bookings (status='attended') unless a manual check-in
 *    record already exists, in which case it is preserved.
 *
 * CronManager::init() is called on the 'init' hook at priority 5 (before
 * CPT registration at priority 10) so cron hooks are available as soon as
 * WordPress is ready.
 *
 * CronManager::deactivate() is called from Installer::deactivate() to
 * clean up all scheduled events when the plugin is deactivated.
 *
 * CronManager::maybe_run_on_activation() is called from Installer::activate()
 * to immediately generate sessions on first activation, without waiting for
 * the first scheduled cron run.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Cron;

defined( 'ABSPATH' ) || exit;

final class CronManager {

	/**
	 * Custom cron schedule name registered by this manager.
	 */
	private const SCHEDULE_TWICE_DAILY = 'gather_grove_twice_daily';

	/**
	 * Custom cron schedule name for the 5-minute booking cleanup sweep.
	 */
	private const SCHEDULE_FIVE_MINUTES = 'gather_grove_five_minutes';

	/**
	 * WP-Cron hook: daily session generation (BATCH_SIZE classes per run).
	 */
	private const HOOK_GENERATE = 'gather_grove_generate_sessions';

	/**
	 * WP-Cron hook: twice-daily horizon extension (all classes).
	 */
	private const HOOK_EXTEND = 'gather_grove_extend_session_horizon';

	/**
	 * WP-Cron hook: daily auto-completion of past sessions.
	 */
	private const HOOK_COMPLETE = 'gather_grove_complete_past_sessions';

	/**
	 * WP-Cron hook: daily invoice expiration sweep.
	 */
	private const HOOK_EXPIRE_INVOICES = 'gather_grove_expire_invoices';

	/**
	 * WP-Cron hook: 5-minute sweep of stuck 'pending' bookings.
	 */
	private const HOOK_CLEANUP_PENDING = BookingCleanupJob::HOOK;

	/**
	 * WP-Cron hook: 5-minute sweep of expired waitlist offers.
	 *
	 * Keep this string in sync with WaitlistExpiryJob::HOOK.
	 */
	private const HOOK_EXPIRE_WAITLIST = 'gather_grove_expire_waitlist_notifications';

	/**
	 * WP-Cron hook: daily Stripe subscription reconciliation sweep.
	 *
	 * Literal (not SubscriptionReconciliationJob::HOOK) on purpose, mirroring
	 * a class-constant initializer can't be guarded. Keep this string in sync
	 * with SubscriptionReconciliationJob::HOOK.
	 */
	private const HOOK_RECONCILE_SUBSCRIPTIONS = 'gather_grove_reconcile_subscriptions';

	/**
	 * WP-Cron hook: 5-minute drain of the gg_automations queue.
	 */
	private const HOOK_DISPATCH_AUTOMATIONS = AutomationDispatcherJob::HOOK;

	/**
	 * WP-Cron hook: daily sweep for date-window automations and backfills.
	 */
	private const HOOK_AUTOMATION_DAILY = AutomationDailySweepJob::HOOK;

	/**
	 * Demo Mode nightly wipe-and-reseed (Phase 4d). Scheduled daily but
	 * dormant unless the GATHER_GROVE_DEMO_RESET_NIGHTLY constant opts in.
	 */
	private const HOOK_DEMO_RESET = DemoResetJob::HOOK;

	/**
	 * Action Scheduler hook: deferred Stripe webhook fulfilment.
	 *
	 * Literal (not WebhookController::ASYNC_HOOK) on purpose, mirroring
	 * HOOK_EXPIRE_WAITLIST: a class-constant initializer is evaluated at
	 * autoload time, and we keep CronManager free of cross-class load
	 * dependencies. Keep this string in sync with
	 * {@see \GatherGrove\Booking\REST\Controllers\WebhookController::ASYNC_HOOK}.
	 *
	 * Unlike the WP-Cron HOOKs above this is NOT scheduled by schedule_events();
	 * it is enqueued on demand by WebhookController::handle_stripe() via Action
	 * Scheduler. Only its callback is registered here.
	 */
	private const HOOK_PAYMENT_WEBHOOK = 'gather_grove_process_payment_webhook';

	/**
	 * Action Scheduler hook: one batch of membership auto-enrolment.
	 *
	 * Literal for the same reason as HOOK_PAYMENT_WEBHOOK — keep this string in
	 * sync with {@see \GatherGrove\Booking\Services\AutoEnroll::ASYNC_HOOK}.
	 * Enqueued on demand, not scheduled; only its callback is registered here.
	 */
	private const HOOK_AUTO_ENROLL = 'gather_grove_booking_auto_enroll';

	/** Daily sweep that catches any membership auto-enrolment missed. */
	private const HOOK_AUTO_ENROLL_SWEEP = 'gather_grove_booking_auto_enroll_sweep';

	// -------------------------------------------------------------------------
	// Public API
	// -------------------------------------------------------------------------

	/**
	 * Registers the custom cron interval and schedules all recurring events.
	 *
	 * Called by Plugin::boot_cron() on the 'init' hook at priority 5.
	 *
	 * @return void
	 */
	public function init(): void {
		// Register the custom 12-hour interval.
		add_filter( 'cron_schedules', [ $this, 'add_cron_schedules' ] );

		// Attach our callbacks to the WP-Cron hooks.
		add_action( self::HOOK_GENERATE, [ new SessionGenerator(), 'generate' ] );
		add_action( self::HOOK_EXTEND,   [ new SessionGenerator(), 'extend_horizon' ] );
		add_action( self::HOOK_COMPLETE, [ new SessionCompletionJob(), 'run' ] );
		add_action( self::HOOK_EXPIRE_INVOICES, [ new InvoiceExpirationJob(), 'run' ] );
		add_action( self::HOOK_CLEANUP_PENDING, [ new BookingCleanupJob(), 'run' ] );
		add_action( self::HOOK_EXPIRE_WAITLIST, [ new WaitlistExpiryJob(), 'run' ] );
		
		// the missed-webhook safety net for membership status drift.
		
		add_action( self::HOOK_DISPATCH_AUTOMATIONS, [ new AutomationDispatcherJob(), 'run' ] );
		add_action( self::HOOK_AUTOMATION_DAILY, [ new AutomationDailySweepJob(), 'run' ] );
		add_action( self::HOOK_DEMO_RESET, [ new DemoResetJob(), 'run' ] );

		// Stripe webhook fulfilment. WebhookController::handle_stripe() verifies
		// the event in the REST request, then offloads the actual fulfilment to
		// an Action Scheduler job (self::HOOK_PAYMENT_WEBHOOK). That job runs
		// LATER in a WP-Cron request, so its callback must be registered HERE —
		// on the 'init'-time boot that runs in every request — not inside the
		// REST handler. Registering it only in handle_stripe() left the cron
		// worker with "no callbacks are registered", so paid bookings were
		// charged but never fulfilled, then swept as stale pending rows.
		add_action(
			self::HOOK_PAYMENT_WEBHOOK,
			[ new \GatherGrove\Booking\REST\Controllers\WebhookController(), 'process_webhook_event' ]
		);

		// Throttled-mail queue worker. Deferred/retried sends run LATER in a
		// WP-Cron request, so — exactly like the payment webhook above — the
		// callback must be registered here on the 'init'-time boot, not in a
		// web-only path, or the worker fires with no callback and mail never
		// drains. See MailThrottle.
		\GatherGrove\Booking\Notifications\MailThrottle::register();

		
		// the two above: the batches run in a later Action Scheduler request,
		// so the callback has to be registered on this 'init' boot or the
		// worker fires with nothing attached and a family who has paid quietly
		// ends up with no classes.
		

		// Schedule the events on wp_loaded (cron_schedules filter must fire
		// before wp_schedule_event so the custom interval is available).
		add_action( 'wp_loaded', [ $this, 'schedule_events' ] );

		// Wire the reminder dispatcher — schedules gather_grove_send_reminders.
		( new ReminderDispatcher() )->init();

		// Wire the instructor digest dispatcher — daily/weekly booking digests.
		( new InstructorDigestDispatcher() )->init();
	}

	/**
	 * Registers the gather_grove_twice_daily (12-hour) cron interval.
	 *
	 * Hooked to 'cron_schedules' by init().
	 *
	 * @param array<string, array{interval: int, display: string}> $schedules Existing schedules.
	 *
	 * @return array<string, array{interval: int, display: string}>
	 */
	public function add_cron_schedules( array $schedules ): array {
		$schedules[ self::SCHEDULE_TWICE_DAILY ] = [
			'interval' => 43200, // 12 hours in seconds.
			'display'  => esc_html__( 'Every 12 Hours', 'gather-grove-booking' ),
		];

		$schedules[ self::SCHEDULE_FIVE_MINUTES ] = [
			'interval' => 300, // 5 minutes in seconds.
			'display'  => esc_html__( 'Every 5 Minutes', 'gather-grove-booking' ),
		];

		return $schedules;
	}

	/**
	 * Ensures both cron events are scheduled.
	 *
	 * Called on 'wp_loaded' so the gather_grove_twice_daily schedule (registered via the
	 * cron_schedules filter) is already known to WordPress.
	 *
	 * Safe to call on every request — wp_next_scheduled() short-circuits
	 * immediately if the event is already queued.
	 *
	 * @return void
	 */
	public function schedule_events(): void {
		// One-shot migration off the pre-1.49 short-prefix schedule names
		// ('gg_twice_daily' / 'gg_five_minutes'): an event still pinned to a
		// legacy schedule can't recur once the filter stops registering that
		// name, so clear it here and let the blocks below re-add it under the
		// gather_grove_* schedule.
		foreach ( [ self::HOOK_EXTEND, self::HOOK_CLEANUP_PENDING, self::HOOK_EXPIRE_WAITLIST, self::HOOK_DISPATCH_AUTOMATIONS ] as $legacy_hook ) {
			$event = wp_get_scheduled_event( $legacy_hook );
			if ( $event && in_array( $event->schedule, [ 'gg_twice_daily', 'gg_five_minutes' ], true ) ) {
				wp_clear_scheduled_hook( $legacy_hook );
			}
		}

		if ( ! wp_next_scheduled( self::HOOK_GENERATE ) ) {
			wp_schedule_event( time(), 'daily', self::HOOK_GENERATE );
		}

		if ( ! wp_next_scheduled( self::HOOK_EXTEND ) ) {
			wp_schedule_event( time(), self::SCHEDULE_TWICE_DAILY, self::HOOK_EXTEND );
		}

		if ( ! wp_next_scheduled( self::HOOK_COMPLETE ) ) {
			wp_schedule_event( time(), 'daily', self::HOOK_COMPLETE );
		}

		if ( ! wp_next_scheduled( self::HOOK_EXPIRE_INVOICES ) ) {
			wp_schedule_event( time(), 'daily', self::HOOK_EXPIRE_INVOICES );
		}

		if ( ! wp_next_scheduled( self::HOOK_CLEANUP_PENDING ) ) {
			wp_schedule_event( time(), self::SCHEDULE_FIVE_MINUTES, self::HOOK_CLEANUP_PENDING );
		}

		if ( ! wp_next_scheduled( self::HOOK_EXPIRE_WAITLIST ) ) {
			wp_schedule_event( time(), self::SCHEDULE_FIVE_MINUTES, self::HOOK_EXPIRE_WAITLIST );
		}

		
		// free build strips SubscriptionReconciliationJob, so scheduling it
		// would queue a handler-less event.
		

		if ( ! wp_next_scheduled( self::HOOK_DISPATCH_AUTOMATIONS ) ) {
			wp_schedule_event( time(), self::SCHEDULE_FIVE_MINUTES, self::HOOK_DISPATCH_AUTOMATIONS );
		}

		if ( ! wp_next_scheduled( self::HOOK_AUTOMATION_DAILY ) ) {
			wp_schedule_event( time(), 'daily', self::HOOK_AUTOMATION_DAILY );
		}

		if ( ! wp_next_scheduled( self::HOOK_DEMO_RESET ) ) {
			wp_schedule_event( time(), 'daily', self::HOOK_DEMO_RESET );
		}
	}

	/**
	 * Clears all scheduled cron events managed by this plugin.
	 *
	 * Called from Installer::deactivate().  Does NOT remove any session data.
	 *
	 * @return void
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::HOOK_GENERATE );
		wp_clear_scheduled_hook( self::HOOK_EXTEND );
		wp_clear_scheduled_hook( self::HOOK_COMPLETE );
		wp_clear_scheduled_hook( self::HOOK_EXPIRE_INVOICES );
		wp_clear_scheduled_hook( self::HOOK_CLEANUP_PENDING );
		wp_clear_scheduled_hook( self::HOOK_EXPIRE_WAITLIST );
		wp_clear_scheduled_hook( self::HOOK_RECONCILE_SUBSCRIPTIONS );
		wp_clear_scheduled_hook( self::HOOK_DISPATCH_AUTOMATIONS );
		wp_clear_scheduled_hook( self::HOOK_AUTOMATION_DAILY );
		wp_clear_scheduled_hook( self::HOOK_DEMO_RESET );
		ReminderDispatcher::deactivate();
		InstructorDigestDispatcher::deactivate();
	}

	/**
	 * Triggers an immediate generation run on plugin activation.
	 *
	 * Without this, operators would have to wait up to 24 hours after
	 * activation before any sessions appear.  Called from Installer::activate()
	 * after tables have been created.
	 *
	 * Wrapped in a try/catch so that a faulty recurrence rule on an existing
	 * class cannot block the rest of the activation process.
	 *
	 * @return void
	 */
	public static function maybe_run_on_activation(): void {
		try {
			( new SessionGenerator() )->generate();
		} catch ( \Throwable $e ) {
			// Log but do not re-throw — activation must complete regardless.
			if ( class_exists( 'GatherGrove\Booking\Utilities\Logger' ) ) {
				\GatherGrove\Booking\Utilities\Logger::error(
					'CronManager: immediate generation on activation threw an exception.',
					[ 'error' => $e->getMessage() ]
				);
			}
		}
	}
}
