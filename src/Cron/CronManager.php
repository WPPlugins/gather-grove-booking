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

	/** Chases sub requests nobody has claimed yet. Never cancels anything. */
	private const HOOK_ESCALATE_SUBS = 'gather_grove_escalate_sub_requests';

	/**
	 * Hourly release of space-rental holds left unpaid (rule 232). Handler:
	 * SpaceRentals::register_hooks(); keep in sync with SpaceRentals::HOOK_RELEASE
	 * (a literal so this class never names a class some builds lack).
	 */
	private const HOOK_RELEASE_RENTAL_HOLDS = 'gather_grove_release_rental_holds';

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
	 * WP-Cron hook: daily late-fee sweep (tuition billing §4). Literal for the
	 */
	private const HOOK_LATE_FEES = 'gather_grove_late_fees';

	/**
	 * Site-local hour the late-fee sweep runs: after the 06:00 automation
	 * sweep, early enough that a fee "on the 6th" is on the 6th.
	 */
	public const LATE_FEES_LOCAL_HOUR = 7;

	/**
	 * WP-Cron hook: 5-minute drain of the gg_automations queue.
	 */
	private const HOOK_DISPATCH_AUTOMATIONS = AutomationDispatcherJob::HOOK;

	/**
	 * WP-Cron hook: daily sweep for date-window automations and backfills.
	 */
	private const HOOK_AUTOMATION_DAILY = AutomationDailySweepJob::HOOK;

	/**
	 * Site-local hour (0–23) the daily automation sweep runs at. Early
	 * morning: birthday / anniversary rows are queued before the studio's
	 * day starts, and after midnight local so "today" is settled.
	 */
	public const AUTOMATION_DAILY_LOCAL_HOUR = 6;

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
	/**
	 * "Your class starts soon" — the bell notification the PWA tier's P4 found
	 * did not exist. Five-minutely, because the sweep is stateless: the
	 * notification's own dedupe key makes a repeat a silent no-op, so ticking
	 * often costs a bounded read and buys a tighter reminder window.
	 */
	private const HOOK_SESSION_REMINDERS = \GatherGrove\Booking\Services\SessionReminders::HOOK_SWEEP;

	private const HOOK_AUTO_ENROLL_SWEEP = 'gather_grove_booking_auto_enroll_sweep';

	/**
	 * Daily 07:00-local tick that emails managers the monthly instructor
	 * hours report on the 1st (catching up a missed 1st). Literal, not
	 * MonthlyInstructorReportJob::HOOK, for the same reason as
	 * HOOK_RECONCILE_SUBSCRIPTIONS: the job class is stripped from the free
	 * build. Keep in sync with MonthlyInstructorReportJob::HOOK.
	 */
	private const HOOK_MONTHLY_INSTRUCTOR_REPORT = 'gather_grove_monthly_instructor_report';

	/** Site-local hour the monthly-report tick runs at. */
	private const MONTHLY_INSTRUCTOR_REPORT_LOCAL_HOUR = 7;

	/** Daily waiver-reminder sweep (1.188.0). */
	private const HOOK_WAIVER_REMINDERS = WaiverReminderJob::HOOK;

	/** Daily document-expiry reminder sweep (1.272.0, rule 240). */
	private const HOOK_DOCUMENT_EXPIRY = DocumentExpiryReminderJob::HOOK;

	/**
	 * Hourly release of alt-payment seats still unpaid N hours before class
	 * (docs/alt-payment-methods-spec.md §6). A no-op unless the studio sets
	 * the hours under Settings → Payments.
	 */
	private const HOOK_RELEASE_ALT_PAYMENTS = AltPaymentReleaseJob::HOOK;

	/**
	 * Site-local hour the waiver reminders go out. Mid-morning: an email that
	 * asks someone to sign something reads better at 9 than at 3 a.m.
	 */
	public const WAIVER_REMINDER_LOCAL_HOUR = 9;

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
		add_action( self::HOOK_ESCALATE_SUBS, [ new SubRequestEscalationJob(), 'run' ] );
		add_action( self::HOOK_CLEANUP_PENDING, [ new BookingCleanupJob(), 'run' ] );
		add_action( self::HOOK_EXPIRE_WAITLIST, [ new WaitlistExpiryJob(), 'run' ] );
		
		// the missed-webhook safety net for membership status drift.
		
		add_action( self::HOOK_DISPATCH_AUTOMATIONS, [ new AutomationDispatcherJob(), 'run' ] );
		add_action( self::HOOK_AUTOMATION_DAILY, [ new AutomationDailySweepJob(), 'run' ] );
		add_action( self::HOOK_DEMO_RESET, [ new DemoResetJob(), 'run' ] );
		add_action( self::HOOK_WAIVER_REMINDERS, [ new WaiverReminderJob(), 'run' ] );
		add_action( self::HOOK_DOCUMENT_EXPIRY, [ new DocumentExpiryReminderJob(), 'run' ] );
		add_action( self::HOOK_RELEASE_ALT_PAYMENTS, [ new AltPaymentReleaseJob(), 'run' ] );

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
		

		
		// their class starts soon is basic hospitality, not a plan feature —
		// and the app tier it feeds is free by decision (PWA spec §10 Q4).
		add_action( self::HOOK_SESSION_REMINDERS, [ \GatherGrove\Booking\Services\SessionReminders::class, 'sweep' ] );

		// Studio closures (1.202.0, rule 173) — free in both builds. The batch
		// callback runs in a LATER Action Scheduler request, so it is
		// registered on this 'init' boot like the webhook worker above; the
		// hourly reminder tick is kept to exactly one chain by
		// JobRunner::ensure_recurring() on wp_loaded (schedule_events()).
		\GatherGrove\Booking\Services\ClosureService::register_hooks();

		// Instructor ICS feed: rebuild on appointment book / cancel.
		\GatherGrove\Booking\Services\Calendar\InstructorCalendarFeed::register_hooks();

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

		// Hourly, not five-minutely: the tightest rung is four hours out, so
		// an hourly walk is more than fine and keeps a quiet studio from doing
		// pointless work every five minutes.
		if ( ! wp_next_scheduled( self::HOOK_ESCALATE_SUBS ) ) {
			wp_schedule_event( time(), 'hourly', self::HOOK_ESCALATE_SUBS );
		}

		if ( ! wp_next_scheduled( self::HOOK_CLEANUP_PENDING ) ) {
			wp_schedule_event( time(), self::SCHEDULE_FIVE_MINUTES, self::HOOK_CLEANUP_PENDING );
		}

		if ( ! wp_next_scheduled( self::HOOK_RELEASE_ALT_PAYMENTS ) ) {
			wp_schedule_event( time(), 'hourly', self::HOOK_RELEASE_ALT_PAYMENTS );
		}

		// Space rentals (rule 232): a hold whose payment window ran out is
		// released within the hour. The handler is not part of every build,
		// so scheduling it there would queue a handler-less event.
		

		if ( ! wp_next_scheduled( self::HOOK_SESSION_REMINDERS ) ) {
			wp_schedule_event( time(), self::SCHEDULE_FIVE_MINUTES, self::HOOK_SESSION_REMINDERS );
		}

		if ( ! wp_next_scheduled( self::HOOK_EXPIRE_WAITLIST ) ) {
			wp_schedule_event( time(), self::SCHEDULE_FIVE_MINUTES, self::HOOK_EXPIRE_WAITLIST );
		}

		
		// free build strips SubscriptionReconciliationJob, so scheduling it
		// would queue a handler-less event.
		

		if ( ! wp_next_scheduled( self::HOOK_DISPATCH_AUTOMATIONS ) ) {
			wp_schedule_event( time(), self::SCHEDULE_FIVE_MINUTES, self::HOOK_DISPATCH_AUTOMATIONS );
		}

		// The date-window sweep (birthdays, anniversaries) is anchored at a
		// site-local morning, like the instructor digest — activation-time
		// anchoring put it at whatever hour the plugin happened to be switched
		// on, and a 23:00 run greets tomorrow's birthdays today.
		$this->anchor_daily_at_local_hour( self::HOOK_AUTOMATION_DAILY, self::AUTOMATION_DAILY_LOCAL_HOUR );

		// Scheduled even while the setting is off — the job checks the switch
		// itself, so turning reminders back on needs no reschedule.
		$this->anchor_daily_at_local_hour( self::HOOK_WAIVER_REMINDERS, self::WAIVER_REMINDER_LOCAL_HOUR );
		// Same morning hour; the job checks its own switch (rule 240).
		$this->anchor_daily_at_local_hour( self::HOOK_DOCUMENT_EXPIRY, self::WAIVER_REMINDER_LOCAL_HOUR );

		if ( ! wp_next_scheduled( self::HOOK_DEMO_RESET ) ) {
			wp_schedule_event( time(), 'daily', self::HOOK_DEMO_RESET );
		}

		// Closure day-before reminders: an Action Scheduler recurring chain,
		// converged by JobRunner::ensure_recurring() (never the leaky
		// is_scheduled() guard).
		\GatherGrove\Booking\Services\ClosureService::ensure_schedules();
	}

	/**
	 * Schedules a daily hook at the next $hour:00 in the site timezone, and
	 * re-anchors an existing event that has drifted off that hour (a
	 * pre-anchoring install, or the 24h interval crossing a DST change).
	 * Idempotent: once the next run is at the target hour it is left alone.
	 */
	private function anchor_daily_at_local_hour( string $hook, int $hour ): void {
		try {
			$tz   = new \DateTimeZone( \GatherGrove\Booking\Utilities\DateTimeHelper::get_site_timezone() );
			$next = wp_next_scheduled( $hook );

			if ( false !== $next && (int) $next > 0 ) {
				$local_hour = (int) ( new \DateTimeImmutable( '@' . (int) $next ) )->setTimezone( $tz )->format( 'G' );
				if ( $local_hour === $hour ) {
					return;
				}
				wp_clear_scheduled_hook( $hook );
			}

			$anchor = new \DateTimeImmutable( sprintf( 'today %02d:00:00', $hour ), $tz );
			if ( $anchor <= new \DateTimeImmutable( 'now', $tz ) ) {
				$anchor = $anchor->modify( '+1 day' );
			}
			wp_schedule_event( $anchor->getTimestamp(), 'daily', $hook );
		} catch ( \Throwable $e ) {
			// Never leave the sweep unscheduled over a timezone parse failure.
			if ( ! wp_next_scheduled( $hook ) ) {
				wp_schedule_event( time(), 'daily', $hook );
			}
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
		wp_clear_scheduled_hook( self::HOOK_ESCALATE_SUBS );
		wp_clear_scheduled_hook( self::HOOK_EXPIRE_INVOICES );
		wp_clear_scheduled_hook( self::HOOK_CLEANUP_PENDING );
		wp_clear_scheduled_hook( self::HOOK_EXPIRE_WAITLIST );
		wp_clear_scheduled_hook( self::HOOK_RECONCILE_SUBSCRIPTIONS );
		wp_clear_scheduled_hook( self::HOOK_DISPATCH_AUTOMATIONS );
		wp_clear_scheduled_hook( self::HOOK_AUTOMATION_DAILY );
		wp_clear_scheduled_hook( self::HOOK_LATE_FEES );
		wp_clear_scheduled_hook( self::HOOK_DEMO_RESET );
		wp_clear_scheduled_hook( self::HOOK_SESSION_REMINDERS );
		wp_clear_scheduled_hook( self::HOOK_AUTO_ENROLL_SWEEP );
		wp_clear_scheduled_hook( self::HOOK_MONTHLY_INSTRUCTOR_REPORT );
		wp_clear_scheduled_hook( self::HOOK_WAIVER_REMINDERS );
		wp_clear_scheduled_hook( self::HOOK_DOCUMENT_EXPIRY );
		wp_clear_scheduled_hook( self::HOOK_RELEASE_ALT_PAYMENTS );
		wp_clear_scheduled_hook( self::HOOK_RELEASE_RENTAL_HOLDS );
		ReminderDispatcher::deactivate();
		InstructorDigestDispatcher::deactivate();
		if ( class_exists( \GatherGrove\Core\Async\JobRunner::class ) ) {
			\GatherGrove\Core\Async\JobRunner::cancel( \GatherGrove\Booking\Services\ClosureService::HOOK_REMINDERS, [], \GatherGrove\Booking\Services\ClosureService::GROUP );
		}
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
