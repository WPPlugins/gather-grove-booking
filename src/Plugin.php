<?php
/**
 * Plugin bootstrap + minimal PSR-11-compatible service container.
 *
 * Singleton entrypoint — the only sanctioned singleton in the plugin
 * per ecosystem-conventions.md §3. All other services are instances
 * managed by this container.
 *
 * Boot order (always identical, runs once via the booted flag):
 *   1. load_textdomain()
 *   2. register_services()             — factory registrations, lazy resolved
 *   3. register_hooks()                — instantiate services + wire WP hooks
 *   4. register_one_time_migrations()  — gated init-priority-20 migration runs
 *
 * Aligns with the Forms / Migrate bootstrap pattern. Static services
 * (ClientService::get_or_create(), WaiverService::sign(), etc.) stay
 * static — convention §3 sanctions Plugin as the lone singleton; static
 * service methods are fine. Container manages instance services only.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Admin;
use GatherGrove\Booking\Admin\BookingModule;
use GatherGrove\Booking\Automations\AutomationManager;
use GatherGrove\Booking\Cron\CronManager;
use GatherGrove\Booking\Elementor\ElementorManager;
use GatherGrove\Booking\Frontend\Frontend;
use GatherGrove\Booking\Frontend\HouseholdInviteLanding;
use GatherGrove\Booking\Frontend\InstructorClassesTab;
use GatherGrove\Booking\Frontend\NotificationInboxTab;
use GatherGrove\Booking\Frontend\AccountSection;
use GatherGrove\Booking\Frontend\PortalTabsBridge;
use GatherGrove\Booking\Frontend\ScheduleSection;
use GatherGrove\Booking\Frontend\ShellStrip;
use GatherGrove\Booking\Frontend\AppointmentEmbed;
use GatherGrove\Booking\Frontend\ViewerRole;
use GatherGrove\Booking\Integrations\Communities\ScheduleStrip;
use GatherGrove\Booking\Integrations\Migration\BookingTarget;
use GatherGrove\Booking\Integrations\Migration\Registrar as MigrationRegistrar;
use GatherGrove\Booking\Integrations\Migration\Support\MigrationStateGate;
use GatherGrove\Booking\Integrations\Migration\Support\NotificationSilencer;
use GatherGrove\Booking\Integrations\Migration\Writers\BookingWriter;
use GatherGrove\Booking\Integrations\Migration\Writers\ClassTypeWriter;
use GatherGrove\Booking\Integrations\Migration\Writers\ClientWriter;
use GatherGrove\Booking\Integrations\Migration\Writers\InstructorWriter;
use GatherGrove\Booking\Integrations\Migration\Writers\LocationWriter;
use GatherGrove\Booking\Integrations\Migration\Writers\PackagePurchaseWriter;
use GatherGrove\Booking\Integrations\Migration\Writers\PackageWriter;
use GatherGrove\Booking\Integrations\Migration\Writers\SessionWriter;
use GatherGrove\Booking\Payments\PaymentManager;
use GatherGrove\Booking\Payments\CourseCheckout;
use GatherGrove\Booking\PostTypes\ClassPostType;
use GatherGrove\Booking\PostTypes\InstructorPostType;
use GatherGrove\Booking\PostTypes\InvoicePostType;
use GatherGrove\Booking\PostTypes\LocationPostType;
use GatherGrove\Booking\PostTypes\PackagePostType;
use GatherGrove\Booking\PostTypes\RoomPostType;
use GatherGrove\Booking\PostTypes\ServicePostType;
use GatherGrove\Booking\PostTypes\WaiverPostType;
use GatherGrove\Booking\REST\RestApi;
use GatherGrove\Booking\Services\ApplicationApprovalListener;
use GatherGrove\Booking\Services\ApplicationFormsBridge;
use GatherGrove\Booking\Services\ChildFormLinkBridge;
use GatherGrove\Booking\Services\FormWaiverBridge;
use GatherGrove\Booking\Services\RecordingEligibility;
use GatherGrove\Booking\Services\ApplicationGateService;
use GatherGrove\Booking\Services\ClientService;
use GatherGrove\Booking\Services\DemoModeBanner;
use GatherGrove\Booking\Services\DemoSeeder;
use GatherGrove\Booking\Services\InvoiceService;
use GatherGrove\Booking\Services\LoginUrlFilters;
use GatherGrove\Booking\Services\MilestoneInAppNotifier;
use GatherGrove\Booking\Services\SubRequestNotifier;
use GatherGrove\Booking\Services\MembershipGraceInAppNotifier;
use GatherGrove\Booking\Services\NotificationService;
use GatherGrove\Booking\Services\RoleSwitcher;
use GatherGrove\Booking\Services\SessionService;
use GatherGrove\Booking\Services\UserSyncService;
use GatherGrove\Booking\Services\Zoom\ZoomHostStartLink;
use GatherGrove\Booking\Services\OnlineRoom\OnlineRoomService;
use GatherGrove\Booking\Services\Zoom\ZoomMeetingService;
use GatherGrove\Booking\Services\Zoom\ZoomRecordingFetcher;
use GatherGrove\Booking\Taxonomies\ClassCategoryColorMeta;
use GatherGrove\Booking\Taxonomies\ClassCategoryTaxonomy;
use GatherGrove\Booking\Taxonomies\ClassAgeTaxonomy;
use GatherGrove\Booking\Taxonomies\ClassLevelTaxonomy;
use GatherGrove\Booking\Taxonomies\ClassTypeLabelMeta;
use GatherGrove\Booking\Taxonomies\ClassTypeTaxonomy;
use RuntimeException;

final class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Resolved services keyed by class name.
	 *
	 * @var array<string, object>
	 */
	private array $services = [];

	/**
	 * Service factories keyed by class name. Lazily evaluated on first get().
	 *
	 * @var array<string, callable>
	 */
	private array $factories = [];

	/**
	 * Whether boot() has run.
	 *
	 * @var bool
	 */
	private bool $booted = false;

	/**
	 * Returns the singleton instance, creating it on first call.
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Private constructor — use Plugin::instance().
	 */
	private function __construct() {}

	/**
	 * Boots all subsystems. Idempotent — repeated calls are no-ops.
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		$this->maybe_load_textdomain();
		$this->register_services();
		$this->register_hooks();
		$this->register_one_time_migrations();
	}

	// -------------------------------------------------------------------------
	// PSR-11-style container
	// -------------------------------------------------------------------------

	/**
	 * Resolves a service by id (class name). Factories are evaluated on first
	 * call and the resulting instance is cached.
	 *
	 * @param string $id Service identifier (typically a class name).
	 * @return object The resolved service instance.
	 * @throws RuntimeException When no service or factory is registered.
	 */
	public function get( string $id ): object {
		if ( isset( $this->services[ $id ] ) ) {
			return $this->services[ $id ];
		}
		if ( ! isset( $this->factories[ $id ] ) ) {
			throw new RuntimeException(
				esc_html( sprintf( 'Gather Grove Booking: service not registered: %s', $id ) )
			);
		}
		$this->services[ $id ] = ( $this->factories[ $id ] )( $this );
		return $this->services[ $id ];
	}

	/**
	 * Whether the container can resolve the given id.
	 *
	 * @param string $id Service identifier.
	 */
	public function has( string $id ): bool {
		return isset( $this->services[ $id ] ) || isset( $this->factories[ $id ] );
	}

	/**
	 * Registers a service. Accepts a concrete instance or a factory callable
	 * that receives the container and returns the instance.
	 *
	 * @param string          $id      Service identifier.
	 * @param callable|object $service Concrete instance or factory.
	 */
	public function set( string $id, $service ): void {
		if ( is_callable( $service ) ) {
			$this->factories[ $id ] = $service;
			unset( $this->services[ $id ] );
			return;
		}
		$this->services[ $id ] = $service;
		unset( $this->factories[ $id ] );
	}

	// -------------------------------------------------------------------------
	// Boot phases
	// -------------------------------------------------------------------------

	/**
	 * Conditionally load the plugin textdomain.
	 *
	 * The free WordPress.org build does NOT call load_plugin_textdomain():
	 * since WP 4.6, WordPress.org-hosted plugins have their translations
	 * so the free build ships without the call — which is what the
	 * WordPress.org review guidelines ask for.
	 *
	 * so it must load its own textdomain. We defer to `init` because WP 6.7+
	 * emits a `_doing_it_wrong` notice when translations load before `init`.
	 */
	private function maybe_load_textdomain(): void {
		
		
		
		
	}

	/**
	 * Registers every container-managed service as a factory. Services are
	 * not instantiated here — that happens lazily on first get().
	 */
	private function register_services(): void {
		
		
		// is called from the main plugin file (gather-grove-booking.php)
		// synchronously before plugins_loaded fires, so get_provider() is
		// always callable by the time any service resolves this factory.
		
		
		
		
		
		
		

		$this->set( NotificationService::class, static fn(): NotificationService => new NotificationService() );
		$this->set( AutomationManager::class,   static fn(): AutomationManager   => new AutomationManager() );
		$this->set( SessionService::class,      static fn(): SessionService      => new SessionService() );
		$this->set( ZoomMeetingService::class,  static fn(): ZoomMeetingService  => new ZoomMeetingService() );
		$this->set( ZoomHostStartLink::class,   static fn(): ZoomHostStartLink   => new ZoomHostStartLink() );
		$this->set( ZoomRecordingFetcher::class, static fn(): ZoomRecordingFetcher => new ZoomRecordingFetcher() );
		$this->set(
			OnlineRoomService::class,
			static fn( Plugin $c ): OnlineRoomService => new OnlineRoomService( null, $c->get( ZoomMeetingService::class ) )
		);
		$this->set( Admin::class,               static fn(): Admin               => new Admin() );
		$this->set( Frontend::class,            static fn(): Frontend            => new Frontend() );
		$this->set( ElementorManager::class,    static fn(): ElementorManager    => new ElementorManager() );
		$this->set( RestApi::class,             static fn(): RestApi             => new RestApi() );
		$this->set( CronManager::class,         static fn(): CronManager         => new CronManager() );
		$this->set( LoginUrlFilters::class,     static fn(): LoginUrlFilters     => new LoginUrlFilters() );
		$this->set( UserSyncService::class,     static fn(): UserSyncService     => new UserSyncService() );
		$this->set( \GatherGrove\Booking\Services\MemberMergeFootprint::class, static fn(): \GatherGrove\Booking\Services\MemberMergeFootprint => new \GatherGrove\Booking\Services\MemberMergeFootprint() );
		$this->set( InstructorClassesTab::class, static fn(): InstructorClassesTab => new InstructorClassesTab() );
		$this->set( NotificationInboxTab::class, static fn(): NotificationInboxTab => new NotificationInboxTab() );
		$this->set( ScheduleSection::class,     static fn(): ScheduleSection     => new ScheduleSection() );
		$this->set( AccountSection::class,      static fn(): AccountSection      => new AccountSection() );
		$this->set( ShellStrip::class,          static fn(): ShellStrip          => new ShellStrip() );
		$this->set( AppointmentEmbed::class,    static fn(): AppointmentEmbed    => new AppointmentEmbed() );
		$this->set( PortalTabsBridge::class,    static fn(): PortalTabsBridge    => new PortalTabsBridge() );
		$this->set( ViewerRole::class,          static fn(): ViewerRole          => new ViewerRole() );
		$this->set( MilestoneInAppNotifier::class, static fn(): MilestoneInAppNotifier => new MilestoneInAppNotifier() );
		$this->set( SubRequestNotifier::class, static fn(): SubRequestNotifier => new SubRequestNotifier() );
		$this->set( MembershipGraceInAppNotifier::class, static fn(): MembershipGraceInAppNotifier => new MembershipGraceInAppNotifier() );
		// Form-as-Waiver. FREE, because waivers are free in both builds and a
		// studio that cannot record who signed cannot act on the one thing a
		
		// no ChildFormLinkBridge registered no submission ever carries a
		// child_client_id, so the bridge falls back to the logged-in submitter
		
		// per-member links.
		$this->set( FormWaiverBridge::class,    static fn(): FormWaiverBridge    => new FormWaiverBridge() );
		// Courses' recording-policy seam (issue #234): answers
		// requires_attendance / cohort_only from Booking's attendance + the
		// session's cohort. Inert without Courses (the filter never runs).
		$this->set( RecordingEligibility::class, static fn(): RecordingEligibility => new RecordingEligibility() );
		
		// closures are lazy so registering here is harmless, but the whole
		// block strips along with its register_hooks() sites below).
		

		// Migration target — wires gather-grove-migrate's TargetInterface contract.
		// Writers are lazy: only resolved if Registrar finds Migrate installed.
		$this->set( ClientWriter::class,           static fn(): ClientWriter           => new ClientWriter() );
		$this->set( InstructorWriter::class,       static fn(): InstructorWriter       => new InstructorWriter() );
		$this->set( ClassTypeWriter::class,        static fn(): ClassTypeWriter        => new ClassTypeWriter() );
		$this->set( LocationWriter::class,         static fn(): LocationWriter         => new LocationWriter() );
		$this->set( PackageWriter::class,          static fn(): PackageWriter          => new PackageWriter() );
		$this->set( SessionWriter::class,          static fn(): SessionWriter          => new SessionWriter() );
		$this->set( BookingWriter::class,          static fn(): BookingWriter          => new BookingWriter() );
		$this->set( PackagePurchaseWriter::class,  static fn(): PackagePurchaseWriter  => new PackagePurchaseWriter() );
		$this->set( MigrationStateGate::class,     static fn(): MigrationStateGate     => new MigrationStateGate() );
		$this->set(
			NotificationSilencer::class,
			static fn( Plugin $c ): NotificationSilencer => new NotificationSilencer(
				$c->get( NotificationService::class ),
				$c->get( AutomationManager::class )
			)
		);
		$this->set(
			BookingTarget::class,
			static fn( Plugin $c ): BookingTarget => new BookingTarget(
				$c->get( ClientWriter::class ),
				$c->get( InstructorWriter::class ),
				$c->get( ClassTypeWriter::class ),
				$c->get( LocationWriter::class ),
				$c->get( PackageWriter::class ),
				$c->get( SessionWriter::class ),
				$c->get( BookingWriter::class ),
				$c->get( PackagePurchaseWriter::class )
			)
		);
		$this->set(
			MigrationRegistrar::class,
			static fn( Plugin $c ): MigrationRegistrar => new MigrationRegistrar( $c )
		);
		$this->set(
			ScheduleStrip::class,
			static fn( Plugin $c ): ScheduleStrip => new ScheduleStrip()
		);
	}

	/**
	 * Instantiates services + wires every WP hook the plugin owns. Order
	 * preserved from the legacy Plugin::init() so subtle timing dependencies
	 * (Elementor priority gate, cron-before-CPT priority, etc.) survive
	 * intact.
	 */
	private function register_hooks(): void {
		// Session C / B-3 alignment — bridges every legacy `gather_grove_X`
		// emission to its canonical `gather_grove/booking/X` slash-style
		// equivalent. Wired first so the canonical hooks are live for
		// every subsystem's emissions below. See HookBridge::MAP for the
		// full legacy → canonical table.
		\GatherGrove\Booking\Utilities\HookBridge::register_hooks();

		// Session C / B-3 alignment (REST half) — mirrors every legacy
		// `gather-grove/v1/*` route to the canonical
		// `gather-grove/booking/v1/*` namespace via a filter on
		// `rest_endpoints`. Wired here so the filter is registered
		// before WP REST init runs.
		\GatherGrove\Booking\REST\RestNamespaceBridge::register_hooks();

		// Declare which of those routes an anonymous visitor may legitimately
		// call, so core can forgive a nonce that expired inside a cached page
		// instead of answering "Cookie check failed" (core 0.21.0
		// REST\PublicRoutes). Registration-time only — no route behaviour
		// changes; every permission_callback still runs exactly as written.
		\GatherGrove\Booking\REST\RestApi::declare_public_routes();

		// Admin Shell host now lives in gather-grove-core, booted by
		// GG_Core_Loader at plugins_loaded:10 (ADR 0001 Phase 2). Booking just
		// self-registers as a consumer module at plugins_loaded:20, like every
		// other plugin. See gather-grove-core/docs/admin-shell-contract.md.
		BookingModule::register_hooks();
		// The core Reports hub: filters, hosting, cache flushes (1.242.0).
		\GatherGrove\Booking\Reports\HubBridge::register_hooks();


		// CPT + taxonomy registration — a coherent group of 13 instantiations.
		$this->register_post_types();

		// Container-managed instance services.
		$this->get( NotificationService::class )->init();
		$this->get( AutomationManager::class )->init();
		$this->get( SessionService::class )->init();
		// Every guest seat fires the per-seat booking events (rule 182).
		\GatherGrove\Booking\Services\SeatEvents::register_hooks();
		// Add-seat card charges whose 3DS confirmation never came back.
		\GatherGrove\Booking\Services\OrphanSeatCharges::register_hooks();
		// One-time catch-up of every-other-week classes after New Year 2026/27
		// (audit 2026-11 H3). Runs on init:99, once per site.
		\GatherGrove\Booking\Services\BiweeklyCatchUp::register_hooks();
		// Added seats paid by invoice: release them when the invoice is
		// voided / expires before the class (rule 182).
		\GatherGrove\Booking\Services\AddSeatsInvoice::register_hooks();
		// Members-only site mode (rule 249): a no-op unless Settings →
		// General → "Who can see the site" is "Signed-in people only".
		( new \GatherGrove\Booking\Frontend\MembersOnlySite() )->register_hooks();
		// Space rentals (rule 232): invoice void/expiry releases a hold; the
		// hourly hold sweep; who is emailed at each step.
		
		// Zoom v1 — auto meetings for virtual bookings. Listens at priority 5
		// on booking_payment_confirmed (before NotificationService's emails at
		// 10) so {virtual_url} is populated when the confirmation renders.
		// Every guard is settings-gated, so this is a no-op until a studio
		// configures Settings → Integrations → Zoom.
		$this->get( ZoomMeetingService::class )->init();
		// Host "Start meeting" redirect (admin-post) — resolves Zoom's short-lived
		// start_url at click time for the instructor dashboard + admin Sessions.
		$this->get( ZoomHostStartLink::class )->init();
		// Cloud recordings → the session's recording link after it completes
		// (Settings → Integrations → Zoom, off by default).
		$this->get( ZoomRecordingFetcher::class )->init();
		PaymentManager::init();

		// Demo Mode email suppression is scoped to Gather Grove's own send paths
		// (EmailNotification::send + the direct wp_mail call sites gate on
		// DemoMode::should_block_gg_mail), so there is no global mail hook here.
		// Other plugins' and WordPress-core email keep working while demo mode is
		// on. (The previous site-wide `pre_wp_mail` guard was removed in v0.7.151.)

		// Demo Mode banner (Phase 4d) — admin-bar node + front-end sandbox bar.
		// Self-checks DemoMode::is_active() at render time, so this is a no-op
		// on a normal site.
		( new DemoModeBanner() )->register_hooks();

		// Demo Mode sample-studio seeder (Phase 4c) — listens for the nightly
		// reset's reseed action (DemoResetJob fires it after the wipe) so the
		// public .io demo refills automatically. The "Seed sample studio"
		// settings button calls DemoSeeder directly via AJAX.
		( new DemoSeeder() )->register_hooks();

		if ( is_admin() ) {
			$this->get( Admin::class )->init();
		}
		$this->get( Frontend::class )->init();
		// Front-end handles + the booking config, Elementor or not (works
		// without Elementor, 1.252.0). The Elementor integration below reuses
		// the same handles; the shortcodes enqueue them at render.
		\GatherGrove\Booking\Frontend\Assets::init();
		\GatherGrove\Booking\Frontend\Shortcodes::register_hooks();
		// Invalidate the schedule's transient cache whenever a booking lands,
		// and ONCE per generation run — not per generated session, which was
		// four range-DELETEs on wp_options for every row a nightly run inserted.
		// (Hooked here, not in ElementorManager, since 1.252.0: the shortcode
		// schedule reads the same cache.)
		add_action( 'gather_grove_booking_confirmed', [ \GatherGrove\Booking\Render\ScheduleRenderer::class, 'invalidate_cache' ] );
		add_action( 'gather_grove_booking_cancelled', [ \GatherGrove\Booking\Render\ScheduleRenderer::class, 'invalidate_cache' ] );
		add_action( 'gather_grove_sessions_generated', [ \GatherGrove\Booking\Render\ScheduleRenderer::class, 'invalidate_cache' ] );
		$this->boot_elementor();
		$this->get( RestApi::class )->init();

		// CronManager hooks on init priority 5 — before CPT registration at
		// priority 10 — so cron hooks are available before any post-type
		// query that a callback might trigger.
		add_action( 'init', [ $this->get( CronManager::class ), 'init' ], 5 );

		// `wp gather-grove report monthly` (1.189.0) — the monthly
		// instructor hours report from the command line. Inert off WP-CLI.
		

		// Admin-bar "Switch View" dropdown for users with multiple roles.
		RoleSwitcher::register();

		// Extracted services: login-surface URL filters + WP user lifecycle sync.
		$this->get( LoginUrlFilters::class )->register_hooks();
		$this->get( UserSyncService::class )->register_hooks();
		// Core 0.79.0 member email change: Booking says who is staff, whether
		// an address belongs to another client, and how the notices look.
		\GatherGrove\Booking\Services\MemberEmailBridge::register();
		// …and follows the change (1.248.0, rule 211): verified flag, the
		// member's own booking/waitlist rows, pending invites and course
		// claims, promo redemptions recorded by the old address.
		\GatherGrove\Booking\Services\MemberEmailChanged::register();
		// Core 0.82.0 member deletion (rule 216): what deleting a member
		// would end, their consent refusals kept on the client row, and the
		// row sealed so a re-signup with the same email starts fresh.
		\GatherGrove\Booking\Services\MemberDeletionGuard::register();
		// Core consent changes → gg_clients flags (core 0.84.0, rule 225).
		\GatherGrove\Booking\Services\ConsentMirror::register();
		// Privacy export / erase through core's one runner (core 0.88.0,
		// rule 229, audit ID-5): hook names only, inert on an older core.
		\GatherGrove\Booking\Services\MemberPrivacy::register();
		// The site moved (core `gather_grove/site/url_changed`): point the
		// Stripe webhook at the new address and turn the old one off
		// (1.255.0, rule 226, audit URL-4).
		\GatherGrove\Booking\Payments\StripeWebhookSiteMove::register();
		// …and say instructors' calendar subscriptions need renewing.
		\GatherGrove\Booking\Services\Calendar\InstructorFeedSiteMove::register();
		// Rule 197 — answers the suite's member-merge footprint contract.
		$this->get( \GatherGrove\Booking\Services\MemberMergeFootprint::class )->register_hooks();

		// "My Classes" instructor roster tab — registers on Booking's own
		// instructor_dashboard_tabs seam (order 5, ahead of the sibling bands).
		$this->get( InstructorClassesTab::class )->register_hooks();

		// The member-facing shell (slice P2). ScheduleSection registers the
		// Schedule tab through core's public section filter — a string, so no
		// core dependency and inert on a site with no shell. ShellStrip is the
		// other half: it RENDERS that strip on Booking's own member pages,
		// which is the return trip Communities alone could never provide.
		$this->get( ScheduleSection::class )->register_hooks();
		// Account @20, so the bar reads Community · Classroom · Schedule ·
		// Account. It also carries the instructor's "My Classes", which is the
		// first section anywhere to read core's `role` stamp — the reason P1
		// had to land before this one.
		$this->get( AccountSection::class )->register_hooks();
		$this->get( ShellStrip::class )->register_hooks();
		// [gather_grove_appointment] + the Appointment Booking block
		// (appointments-parity §4.4): a booking form without Elementor's editor.
		$this->get( AppointmentEmbed::class )->register_hooks();
		// A3: a service's provider list follows its single-provider field.
		\GatherGrove\Booking\Services\Slots\ServiceProviders::register_hooks();

		// P4: Booking's two dashboard-tab filters ALIAS core's re-homed
		// `gather_grove/portal/tabs`. The old names stay live — this adds to
		// them, so nothing registered on them stops working, and the widget
		// still validates and sorts afterwards.
		$this->get( PortalTabsBridge::class )->register_hooks();

		// Answers core's gather_grove/portal/viewer_role. Only Booking can:
		// "instructor" means a linked ggrove_instructor post, not a WP role.
		// Without this, an instructor placing "My Classes" in the studio's own
		// nav menu gets an item that resolves to nothing on every request.
		$this->get( ViewerRole::class )->register_hooks();

		// Portal Inbox (in-app notifications) — one tab on BOTH dashboard
		// seams, plus the attendance-milestone emitter. The birthday emitter
		// rides AutomationDailySweepJob's daily tick.
		$this->get( NotificationInboxTab::class )->register_hooks();
		$this->get( MilestoneInAppNotifier::class )->register_hooks();
		$this->get( SubRequestNotifier::class )->register_hooks();
		// Dunning grace + rate-change inbox rows (pwyw spec §7a). The hooks
		
		// free — registered unconditionally like the email listeners.
		$this->get( MembershipGraceInAppNotifier::class )->register_hooks();

		// Form-as-Waiver: a completed submission of a form a waiver delegates
		// to becomes an ordinary signature row. Inert without Gather Grove
		// Forms (the action never fires) and inert on a site whose waivers
		// name no form (the reverse lookup returns nothing).
		$this->get( FormWaiverBridge::class )->register_hooks();

		// #307: remember who each REST request AUTHENTICATED as, before a guest
		// rail's wp_set_current_user() can change the answer. The waiver gate
		// asks this before handing out a per-client form link or redeeming a
		// form entry for someone (WaiverService::authenticated_user_id()).
		add_filter( 'rest_pre_dispatch', [ \GatherGrove\Booking\Services\WaiverService::class, 'capture_request_user' ], 0, 1 );

		// Waiver gaps (1.188.0): the sign-ahead page ([gather_grove_waiver])
		// and the "⚠ Waiver pending" clean-up that runs on every signature,
		// whatever route it came by. Free, like waivers themselves.
		// Core's Team screen (core 0.77.0) offers Booking's roles as checkboxes —
		// how a studio gives desk staff the Front Desk role (rule 199).
		add_filter( 'gather_grove/team/assignable_roles', [ \GatherGrove\Booking\Capabilities::class, 'team_roles' ] );

		( new \GatherGrove\Booking\Frontend\WaiverSignAheadShortcode() )->register_hooks();
		( new \GatherGrove\Booking\Frontend\PackagePriceShortcode() )->register_hooks();

		
		// shortcode and its assets — no Elementor needed. The class is
		
		
		\GatherGrove\Booking\Services\WaiverPendingNotes::register();

		// Recording eligibility for Courses' requires_attendance / cohort_only
		// policies (issue #234). A filter Courses applies at read time; with
		// Courses absent it is never called.
		$this->get( RecordingEligibility::class )->register_hooks();

		// Shared vocabulary (core 0.20.0): Booking's class/instructor/service
		// terms become readable ecosystem-wide, bridged to the existing
		// Custom Labels storage. From here on LabelHelper's global getters
		// read through the same registry, so the core Wording screen's word
		// (when set) outranks Custom Labels in Booking and every sibling alike.
		\GatherGrove\Booking\Utilities\LabelHelper::register_vocabulary();

		// Promotable seam (core 0.67.0, rule 177): Booking registers its
		// classes as `booking.class` and signals when their facts move.
		// Feature-detected — inert when a stale core without it won.
		\GatherGrove\Booking\Integrations\Promotable\Registrar::register_hooks();

		// Team Teaching (Phase 0): seed each generated session's co-instructor
		// team from the class default. Fires for every session insert path
		// (block / enrollment / custom-date) — all three dispatch this action.
		add_action(
			'gather_grove_session_generated',
			[ \GatherGrove\Booking\Services\SessionInstructors::class, 'on_session_generated' ],
			10,
			2
		);

		
		// their service files):
		//  - Course-access hosted-Stripe-Checkout rail + the Courses enroll_url
		//    seam (ADR 0006 #4).
		//  - Application-gated enrollment (workspace spec §5.1, Phase C) —
		//    three hook-shaped Forms seams.
		//  - Adult invite/accept browser landings (Family Accounts Phase 4) on
		//    admin-post.php — see HouseholdInviteLanding for why not REST.
		

		// Migration Target registration. The Registrar defers the actual
		// do_action('gather_grove/migrate/register_target', ...) to
		// plugins_loaded priority 25 (after Booking's own boot at 10) and
		// gates on Migrate being installed. Inert when Migrate is absent.
		$this->get( MigrationRegistrar::class )->register_hooks();

		// The A.2 schedule strip Booking contributes to the Communities home
		// — two add_filter calls that cost nothing until Communities fires
		// them, so no Communities-installed check is needed or wanted.
		$this->get( ScheduleStrip::class )->register_hooks();

		// The silencer's crash net, wired unconditionally — the Registrar above
		// only reaches it when Migrate is installed, but the founding-cohort
		// import silences notifications on any site at all. A run that dies
		// outright (PHP fatal, worker killed) leaves the detach snapshot in a
		// transient with nothing to undo it, and a studio that can no longer
		// email anybody has no way to discover why. Re-registering the same
		// [instance, method] at the same priority is a no-op when the Registrar
		// has already done it.
		add_action(
			'admin_init',
			[ $this->get( NotificationSilencer::class ), 'maybe_force_restore_after_crash' ],
			10
		);

		// ClientService static-callback wiring — guest conversion on login +
		// passive email verification on password reset (rule 86 / v0.7.64).
		// on_wp_login() carries both concerns in one method.
		add_action( 'wp_login',       [ ClientService::class, 'on_wp_login' ],       10, 2 );
		add_action( 'password_reset', [ ClientService::class, 'on_password_reset' ], 10, 2 );

		// Starter-importer deferred Theme Builder conditions rebuild. The
		// importer can't reliably rebuild the conditions cache in the same
		// request it creates the templates (Elementor registers archive
		// sub-conditions lazily), so it flags the work and this consumer runs it
		// on the next request — admin OR frontend — after Elementor's own
		// register_conditions (priority 10) on wp_loaded. No-op unless flagged.
		add_action( 'wp_loaded', [ \GatherGrove\Booking\Admin\StarterPageImporter::class, 'maybe_flush_theme_conditions' ], 20 );

		// Session-credits ledger — Courses → Booking grant listener. Inert
		// until a sibling Courses plugin fires the event, so zero coupling
		// when Courses is absent (spec §5.1). The handler maps member_id →
		// client_id and grants an idempotent lot.
		add_action(
			'gather_grove/courses/session_credits_granted',
			[ \GatherGrove\Booking\Services\SessionCreditService::class, 'on_credits_granted' ],
			10,
			1
		);
	}

	/**
	 * Wires the four one-time migration / repair runs.
	 *
	 * Each runs on init priority 20, gated by an option flag so it executes
	 * exactly once per install. Safe to remove individually after every studio
	 * has been upgraded past the version that introduced each.
	 */
	private function register_one_time_migrations(): void {
		// General upgrader — applies any pending DB migrations.
		add_action( 'init', static function (): void {
			Upgrader::maybe_upgrade();
		}, 20 );

		// byhour/byminute recurrence shape repair (pre-v0.2.0).
		add_action( 'init', static function (): void {
			if ( get_option( 'gather_grove_migration_byhour_fixed' ) ) {
				return;
			}
			Upgrader::fix_recurrence_byhour();
			update_option( 'gather_grove_migration_byhour_fixed', '1' );
		}, 20 );

		// Transactions backfill — populates gg_transactions from historical
		// gg_client_packages so reporting shows pre-transactions-table data.
		add_action( 'init', static function (): void {
			if ( get_option( 'gather_grove_migration_transactions_backfill_v1' ) ) {
				return;
			}
			Upgrader::backfill_transactions();
		}, 20 );

		// Invoice status repair — corrects any ggrove_invoice posts saved with a
		// built-in WP status before custom statuses were registered.
		add_action( 'init', static function (): void {
			if ( get_option( 'gather_grove_migration_invoice_status_repair_v1' ) ) {
				return;
			}
			InvoiceService::repair_invoice_statuses();
			update_option( 'gather_grove_migration_invoice_status_repair_v1', '1' );
		}, 20 );
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	private function register_post_types(): void {
		// Force classic editor for all Gather Grove CPTs — meta boxes and
		// title mirroring require the classic editor layout.
		add_filter( 'use_block_editor_for_post_type', static function ( bool $use, string $post_type ): bool {
			$gg_types = [ 'ggrove_class', 'ggrove_instructor', 'ggrove_location', 'ggrove_room', 'ggrove_service', 'ggrove_package', 'ggrove_invoice', 'ggrove_waiver', 'ggrove_opt_consent' ];
			if ( in_array( $post_type, $gg_types, true ) ) {
				return false;
			}
			return $use;
		}, 10, 2 );

		( new ClassPostType() )->init();
		( new InstructorPostType() )->init();
		// Announces facilitator status changes to siblings (member-departure
		// spec §4.1). Registered beside the CPT because it is that CPT's
		// lifecycle it watches, and it is inert on a site with no consumer.
		( new \GatherGrove\Booking\Services\FacilitatorStatus() )->init();
		( new LocationPostType() )->init();
		( new RoomPostType() )->init();
		( new ServicePostType() )->init();
		
		// from the free WordPress.org build, so its registration is guarded.
		
		( new InvoicePostType() )->init();
		( new WaiverPostType() )->init();
		// Optional consents (rule 247) — permissions, never a gate.
		( new \GatherGrove\Booking\PostTypes\OptionalConsentPostType() )->init();
		( new ClassCategoryTaxonomy() )->init();
		( new ClassTypeTaxonomy() )->init();
		( new ClassLevelTaxonomy() )->init();
		( new ClassAgeTaxonomy() )->init();
		( new ClassCategoryColorMeta() )->init();
		( new ClassTypeLabelMeta() )->init();
	}

	/**
	 * Elementor's plugins_loaded callback at priority 0 may have already
	 * fired by the time we reach here (we run at priority 10). Register
	 * immediately if so; otherwise wait for elementor/loaded.
	 */
	private function boot_elementor(): void {
		if ( did_action( 'elementor/loaded' ) ) {
			$this->get( ElementorManager::class )->init();
			return;
		}

		add_action(
			'elementor/loaded',
			function (): void {
				$this->get( ElementorManager::class )->init();
			}
		);
	}
}
