<?php
/**
 * Admin subsystem bootstrapper.
 *
 * Registers admin menu pages, meta boxes, settings sections,
 * AJAX handlers, and admin asset enqueueing.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Ajax\DocumentsAjax;
use GatherGrove\Booking\Capabilities;
use GatherGrove\Booking\Admin\Ajax\EmailExportAjax;
use GatherGrove\Booking\Admin\Ajax\ManualBookingAjax;
use GatherGrove\Booking\Admin\Ajax\StripeSettingsAjax;
use GatherGrove\Booking\Admin\Notices\OnboardingNotice;
use GatherGrove\Booking\Admin\Notices\OnboardingTour;
use GatherGrove\Booking\Admin\Notices\CptListEmptyNotice;
use GatherGrove\Booking\Admin\Notices\StripeNotConfiguredNotice;
use GatherGrove\Booking\Admin\Notices\ElementorRequiredNotice;
use GatherGrove\Booking\Admin\Notices\EmailDeliverabilityNotice;
use GatherGrove\Booking\Admin\Notices\PrefixRenameNotice;
use GatherGrove\Booking\Admin\Notices\InstructorNoEmailNotice;
use GatherGrove\Booking\Admin\Notices\WaiverFormUnavailableNotice;
use GatherGrove\Booking\Admin\MetaBoxes\ClassMetaBox;
use GatherGrove\Booking\Admin\MetaBoxes\CollapseCustomFieldsBox;
use GatherGrove\Booking\Admin\MetaBoxes\InstructorMetaBox;
use GatherGrove\Booking\Admin\MetaBoxes\LocationMetaBox;
use GatherGrove\Booking\Admin\MetaBoxes\PackageMetaBox;
use GatherGrove\Booking\Admin\MetaBoxes\RoomMetaBox;
use GatherGrove\Booking\Admin\MetaBoxes\ServiceMetaBox;
use GatherGrove\Booking\Admin\Pages\AttendancePage;
use GatherGrove\Booking\Admin\Pages\BookingsPage;
use GatherGrove\Booking\Admin\Pages\ClosuresPage;
use GatherGrove\Booking\Admin\Pages\EnrollmentsPage;
use GatherGrove\Booking\Admin\Pages\ClientsPage;
use GatherGrove\Booking\Admin\Pages\WaiversPage;
use GatherGrove\Booking\Admin\Pages\DashboardPage;
use GatherGrove\Booking\Admin\Pages\FactoryResetPage;
use GatherGrove\Booking\Admin\Pages\InvoicesPage;
use GatherGrove\Booking\Admin\Pages\PromoCodesPage;
use GatherGrove\Booking\Admin\Pages\GiftCardsPage;
use GatherGrove\Booking\Admin\Pages\MembershipRequestsPage;
use GatherGrove\Booking\Admin\Pages\SessionsPage;
use GatherGrove\Booking\Admin\Pages\ReportsPage;
use GatherGrove\Booking\Admin\Pages\SettingsPage;
use GatherGrove\Booking\Admin\Settings\AutomationSettings;
use GatherGrove\Booking\Admin\Settings\BookingSettings;
use GatherGrove\Booking\Admin\Settings\EmailSettings;
use GatherGrove\Booking\Admin\Settings\GeneralSettings;
use GatherGrove\Booking\Admin\Settings\NotificationSettings;
use GatherGrove\Booking\Admin\Settings\IntegrationsSettings;
use GatherGrove\Booking\Admin\Settings\PaymentSettings;
use GatherGrove\Booking\Admin\Settings\SettingsCapabilities;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Utilities\LabelHelper;

final class Admin {

	/**
	 * Slug of the top-level "Gather Grove Booking" admin menu (the Dashboard
	 * page). Public so sibling Gather Grove plugins (Companion, Chat, …) can
	 * nest their submenus under it via add_submenu_page() without hardcoding
	 * the value and drifting out of sync. The Admin Shell (at the Phase 2 flip) will
	 * formalize this; until then this constant is the canonical reference.
	 */
	public const MENU_SLUG = 'gg-booking-dashboard';

	private DashboardPage      $dashboard_page;
	private BookingsPage       $bookings_page;
	private ?EnrollmentsPage   $enrollments_page = null;
	private ClientsPage        $clients_page;
	private WaiversPage        $waivers_page;
	private SessionsPage       $sessions_page;
	private ClosuresPage       $closures_page;
	private AttendancePage     $attendance_page;
	private ReportsPage        $reports_page;
	private SettingsPage       $settings_page;
	private InvoicesPage       $invoices_page;
	private PromoCodesPage     $promo_codes_page;
	private ?GiftCardsPage     $gift_cards_page = null;
	private ?MembershipRequestsPage $membership_requests_page = null;
	private FactoryResetPage   $factory_reset_page;
	private ManualBookingAjax          $manual_booking_ajax;
	private ?EmailExportAjax           $email_export_ajax = null;
	private DocumentsAjax              $documents_ajax;
	private StripeSettingsAjax         $stripe_settings_ajax;
	private StripeNotConfiguredNotice  $stripe_notice;

	/**
	 * Post types whose edit screens load our admin assets (for meta-box JS).
	 */
	// Every GG CPT that should be treated as "GG admin context" — loads
	// gather-grove-admin.css/js, picks up the `gg-admin` body class via
	// add_admin_body_class, gets the WP-chrome override sweep. Despite
	// the historical name, this is now the canonical "is this a GG CPT
	// screen" list — used by enqueue_assets() AND add_admin_body_class().
	private const META_BOX_POST_TYPES = [ 'ggrove_class', 'ggrove_instructor', 'ggrove_location', 'ggrove_room', 'ggrove_service', 'ggrove_package', 'ggrove_waiver', 'ggrove_invoice' ];

	/**
	 * Registers all admin hooks.
	 * Called by Plugin::boot_admin() on plugins_loaded.
	 */
	public function init(): void {
		// Instantiate all page objects once so AJAX hooks and transient
		// invalidation hooks can be registered before admin_menu fires.
		$this->dashboard_page  = new DashboardPage();
		$this->bookings_page   = new BookingsPage();
		
		// the free WordPress.org build, so it is only instantiated — and its
		
		
		$this->clients_page    = new ClientsPage();
		$this->waivers_page    = new WaiversPage();
		$this->sessions_page   = new SessionsPage();
		$this->closures_page   = new ClosuresPage();
		$this->attendance_page = new AttendancePage();
		$this->reports_page    = new ReportsPage();
		$this->settings_page   = new SettingsPage();

		// Page-level hook registration.
		$this->dashboard_page->init();              // transient invalidation hooks
		$this->sessions_page->register_ajax_hooks();   // wp_ajax_gather_grove_cancel/complete_session
		$this->closures_page->register_hooks();        // admin_post_gather_grove_closure_* + progress (rule 173)
		( new SessionCourseLink() )->register_ajax_hooks(); // wp_ajax_gather_grove_link_session_course
		$this->attendance_page->register_ajax_hooks(); // wp_ajax_gather_grove_mark_attendance
		$this->bookings_page->register_ajax_hooks();   // wp_ajax_gather_grove_cancel_booking
		$this->clients_page->init();                   // wp_ajax_gather_grove_admin_cancel_membership
		$this->waivers_page->register_ajax_hooks();    // wp_ajax_gather_grove_export_waiver_compliance
		$this->reports_page->init();                   // wp_ajax_gather_grove_export_transactions

		$this->invoices_page = new InvoicesPage();
		$this->invoices_page->register_ajax_hooks();   // wp_ajax_gather_grove_*_invoice*

		$this->promo_codes_page = new PromoCodesPage();
		$this->promo_codes_page->register_ajax_hooks(); // wp_ajax_gather_grove_save/delete_promo_code

		
		// WordPress.org build, so it is only instantiated — and its menu
		
		

		// Factory Reset — hidden submenu accessed only from Settings → General
		// Danger Zone. Registers wp_ajax_gather_grove_factory_reset.
		$this->factory_reset_page = new FactoryResetPage();
		$this->factory_reset_page->register_ajax_hooks();

		// Quick-Add AJAX handler for inline creation from ClassMetaBox.
		add_action( 'wp_ajax_gather_grove_quick_add', [ $this, 'ajax_quick_add' ] );

		// Live email preview on Email settings tab.
		add_action( 'wp_ajax_gather_grove_email_preview', [ $this, 'ajax_email_preview' ] );

		// Manual booking (Book Client) AJAX handlers — shared across Sessions
		// and Client detail pages.
		$this->manual_booking_ajax = new ManualBookingAjax();
		$this->manual_booking_ajax->register_ajax_hooks();

		// Email export (Reports page) — CSV download of client segments.
		
		// EmailExportAjax class is stripped from the free WordPress.org
		
		// wrapper.
		

		// Document upload/delete and manual waiver signing (Client detail page).
		$this->documents_ajax = new DocumentsAjax();
		$this->documents_ajax->register_ajax_hooks();

		// Stripe webhook auto-connect (Settings → Payments tab).
		$this->stripe_settings_ajax = new StripeSettingsAjax();
		$this->stripe_settings_ajax->register_ajax_hooks();

		// Create instructor WP account from meta box.
		add_action( 'wp_ajax_gather_grove_create_instructor_account', [ $this, 'ajax_create_instructor_account' ] );

		// Remove instructor WP account from meta box (deletes the WP user).
		add_action( 'wp_ajax_gather_grove_remove_instructor_account', [ $this, 'ajax_remove_instructor_account' ] );

		// Starter page import (Dashboard card) — populates parent dropdown
		// and runs the one-click import.
		add_action( 'wp_ajax_gather_grove_get_pages_for_import', [ $this, 'ajax_get_pages_for_import' ] );
		add_action( 'wp_ajax_gather_grove_import_starter_pages', [ $this, 'ajax_import_starter_pages' ] );

		// Email deliverability test (System Status → Email Deliverability).
		add_action( 'wp_ajax_gather_grove_send_test_email', [ $this, 'ajax_send_test_email' ] );

		// Admin notices.
		$this->stripe_notice = new StripeNotConfiguredNotice();
		$this->stripe_notice->init();

		( new OnboardingNotice() )->init();
		( new OnboardingTour() )->init();
		( new CptListEmptyNotice() )->init();
		( new ElementorRequiredNotice() )->init();
		( new EmailDeliverabilityNotice() )->init();
		( new PrefixRenameNotice() )->init();
		( new InstructorNoEmailNotice() )->init();
		( new WaiverFormUnavailableNotice() )->init();

		// Meta boxes — each class registers its own add_meta_boxes_{cpt}
		// and save_post_{cpt} hooks. Save hooks must be wired during init,
		// not from inside add_meta_boxes (which doesn't fire on the save request).
		( new ClassMetaBox() )->init();
		( new InstructorMetaBox() )->init();
		// "Use this room for upcoming sessions" (regular meeting room) —
		// admin-post handler + result notice for the two editors above.
		( new OnlineRoomAction() )->init();
		( new LocationMetaBox() )->init();
		( new RoomMetaBox() )->init();
		( new ServiceMetaBox() )->init();
		
		// the free WordPress.org build along with the ggrove_package CPT.
		
		( new CollapseCustomFieldsBox() )->init();

		// Quick Edit enrichment — Description + Featured Image inline fields on
		// CPT list screens (rule 11). Classes wired; extend via FIELD_CONFIG.
		( new \GatherGrove\Booking\Admin\QuickEdit\QuickEditService() )->init();

		// Duplicate Class — "Duplicate" row action + clone-to-draft modal on the
		// Classes list (InterArts feedback). Admin CSS/JS already load on the
		// ggrove_class list screen, so the service only wires the row action + AJAX.
		( new \GatherGrove\Booking\Admin\ClassDuplicate\ClassDuplicateService() )->init();

		// Core WordPress hooks.
		add_action( 'admin_menu',            [ $this, 'register_menu_pages' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ], 20 ); // After core's shell (10), so its gg-admin-chrome handle exists to alias.


		// `gg-admin` body class on every GG admin context — GG submenu
		// pages AND GG CPT edit/list screens. The CSS chrome-override
		// sweep in `gather-grove-admin.css` scopes every rule to
		// `body.gg-admin .<wp-class>` so WP's Posts / Comments / Users
		// / other-plugin screens stay untouched. Naming is generic
		// (`gg-admin`, not `gg-booking-admin`) so the convention can
		// extract to `gather-grove-core` for sibling plugins.
		add_filter( 'admin_body_class', [ $this, 'add_admin_body_class' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'hide_hidden_menu_items' ] );
		add_action( 'admin_footer',          [ $this, 'render_shared_modals' ] );
		add_filter( 'parent_file',           [ $this, 'fix_taxonomy_menu_parent' ] );
		add_filter( 'submenu_file',          [ $this, 'fix_taxonomy_menu_highlight' ] );
		add_action( 'admin_notices',         [ $this, 'render_class_taxonomy_links' ] );
		add_action( 'edit_form_top',         [ $this, 'render_cpt_back_link' ] );

		$this->boot_settings();
	}

	/**
	 * Initialises each settings-tab class so they can register their
	 * admin_init hooks before that action fires.
	 */
	private function boot_settings(): void {
		// Must run before `admin_init`: options.php resolves
		// option_page_capability_* during the save request, and without these
		// filters every tab falls back to core's manage_options default —
		// which is the dead-save bug SettingsCapabilities documents.
		SettingsCapabilities::register();

		( new GeneralSettings() )->init();
		( new BookingSettings() )->init();
		( new NotificationSettings() )->init();
		( new EmailSettings() )->init();
		( new \GatherGrove\Booking\Admin\Settings\BrandTab() )->init();
		( new AutomationSettings() )->init();
		( new PaymentSettings() )->init();
		( new IntegrationsSettings() )->init();
	}

	/**
	 * Registers the Gather Grove top-level menu and all sub-menu items.
	 *
	 * Menu slug: gg-booking-dashboard (matches the Dashboard page URL).
	 * Position: 30 — below Comments, above Appearance.
	 *
	 * Sub-menu layout (visible entries):
	 *   Dashboard   → admin.php?page=gg-booking-dashboard
	 *   Sessions    → admin.php?page=gg-booking-sessions
	 *   Bookings    → admin.php?page=gg-booking-bookings
	 *   Clients     → admin.php?page=gg-booking-clients
	 *   Classes     → edit.php?post_type=ggrove_class
	 *   Packages    → edit.php?post_type=ggrove_package
	 *   Instructors → edit.php?post_type=ggrove_instructor
	 *   Locations   → edit.php?post_type=ggrove_location
	 *   Waivers     → edit.php?post_type=ggrove_waiver, then Waiver Compliance
	 *   Settings    → admin.php?page=gg-booking-settings
	 *
	 * Hidden pages (registered but not in nav):
	 *   Attendance  → admin.php?page=gg-booking-attendance&session_id=X
	 */
	public function register_menu_pages(): void {
		// Booking's daily-driver mark is a calendar — scheduling, read instantly.
		// (The earlier leaf-cluster read as a community/group; the leaf-grove
		// motif now lives on the Gather Grove suite parent instead.) Fills #000
		// per rule 70 so WP's admin CSS mask recolors them.
		$icon_svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20">'
    . '<rect x="5.5" y="2.2" width="1.6" height="3.2" rx="0.7" fill="#000"/>'
    . '<rect x="12.9" y="2.2" width="1.6" height="3.2" rx="0.7" fill="#000"/>'
    . '<path fill-rule="evenodd" d="M3.2 4.3 h13.6 a1.4 1.4 0 0 1 1.4 1.4 v10.6 a1.4 1.4 0 0 1 -1.4 1.4 h-13.6 a1.4 1.4 0 0 1 -1.4 -1.4 v-10.6 a1.4 1.4 0 0 1 1.4 -1.4 Z M3.6 8.5 v6.4 a0.8 0.8 0 0 0 0.8 0.8 h11.2 a0.8 0.8 0 0 0 0.8 -0.8 v-6.4 Z" fill="#000"/>'
    . '<circle cx="7" cy="11.3" r="1" fill="#000"/>'
    . '<circle cx="10" cy="11.3" r="1" fill="#000"/>'
    . '<circle cx="13" cy="11.3" r="1" fill="#000"/>'
    . '<circle cx="7" cy="14" r="1" fill="#000"/>'
    . '<circle cx="10" cy="14" r="1" fill="#000"/>'
    . '</svg>';
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$icon = 'data:image/svg+xml;base64,' . base64_encode( $icon_svg );

		// Top-level menu. The slug doubles as the Dashboard page URL so that
		// admin.php?page=gg-booking-dashboard resolves without a separate redirect.
		add_menu_page(
			esc_html__( 'Gather Grove Booking', 'gather-grove-booking' ),
			esc_html__( 'Gather Grove Booking', 'gather-grove-booking' ),
			'gg_manage_classes',
			self::MENU_SLUG,
			[ $this->dashboard_page, 'render' ],
			$icon,
			30
		);

		// Submenu order follows studio-owner workflow (1.198.0): daily
		// operations first (Sessions, Bookings, Enrollments, Clients), then the
		// catalog (Classes, Appointments, Packages, Instructors, Locations,
		// Rooms), then waivers (Waivers, Waiver Compliance), then commerce
		// (Invoices, Promo Codes, Gift Cards, Membership Requests), then
		// analysis + config (Reports, Settings). Catalog links are gated on
		// gg_manage_catalog and Waivers on gg_manage_waivers — the same caps
		// the CPTs demand, so a link is shown only to someone it will open
		// for (rule 169).

		// Replace the auto-created "Gather Grove" first submenu with "Dashboard".
		add_submenu_page(
			self::MENU_SLUG,
			esc_html__( 'Dashboard', 'gather-grove-booking' ),
			esc_html__( 'Dashboard', 'gather-grove-booking' ),
			'gg_manage_classes',
			self::MENU_SLUG,
			[ $this->dashboard_page, 'render' ]
		);

		// ── Daily operations ────────────────────────────────────────────────

		// Sessions — custom DB-backed list table.
		add_submenu_page(
			self::MENU_SLUG,
			esc_html__( 'Sessions', 'gather-grove-booking' ),
			esc_html__( 'Sessions', 'gather-grove-booking' ),
			'gg_manage_sessions',
			'gg-booking-sessions',
			[ $this->sessions_page, 'render' ]
		);

		// Closures (1.202.0, rule 173) — "close the studio", right under
		// Sessions. Readable by the front desk (gg_manage_sessions); creating,
		// running and lifting a closure asks gg_manage_closures inside the page.
		add_submenu_page(
			self::MENU_SLUG,
			esc_html__( 'Closures', 'gather-grove-booking' ),
			esc_html__( 'Closures', 'gather-grove-booking' ),
			ClosuresPage::CAP_VIEW,
			ClosuresPage::SLUG,
			[ $this->closures_page, 'render' ]
		);

		// Bookings.
		add_submenu_page(
			self::MENU_SLUG,
			esc_html__( 'Bookings', 'gather-grove-booking' ),
			esc_html__( 'Bookings', 'gather-grove-booking' ),
			'gg_manage_bookings',
			'gg-booking-bookings',
			[ $this->bookings_page, 'render' ]
		);

		
		// removed from the free WordPress.org build along with EnrollmentsPage.
		

		// Attendance — registered under the Gather Grove parent so its hookname
		// resolves correctly (gather-grove_page_gg-booking-attendance), then hidden from
		// the sidebar via CSS in hide_hidden_menu_items(). It must remain in
		// $submenu so user_can_access_admin_page() can locate it on direct visits.
		add_submenu_page(
			self::MENU_SLUG,
			esc_html__( 'Attendance', 'gather-grove-booking' ),
			esc_html__( 'Attendance', 'gather-grove-booking' ),
			'gg_checkin_attendance',
			'gg-booking-attendance',
			[ $this->attendance_page, 'render' ]
		);

		// Clients.
		add_submenu_page(
			self::MENU_SLUG,
			esc_html__( 'Clients', 'gather-grove-booking' ),
			esc_html__( 'Clients', 'gather-grove-booking' ),
			'gg_manage_clients',
			'gg-booking-clients',
			[ $this->clients_page, 'render' ]
		);

		// ── Setup / reference data ──────────────────────────────────────────

		// Classes — links to the built-in CPT list table. Submenu label
		// honours the studio's Custom Labels override (rule 124) so a
		// studio running with "Gatherings" sees that wording here.
		$classes_label     = \GatherGrove\Booking\Utilities\LabelHelper::class_plural();
		$instructors_label = \GatherGrove\Booking\Utilities\LabelHelper::instructor_plural();
		$services_label    = \GatherGrove\Booking\Utilities\LabelHelper::service_plural();

		add_submenu_page(
			self::MENU_SLUG,
			$classes_label,
			$classes_label,
			Capabilities::MANAGE_CATALOG,
			'edit.php?post_type=ggrove_class',
			''
		);

		// Services — appointments / reservations primitive (Appointments arc).
		// Submenu label honours the Custom Labels service override (rule 124),
		// matching the Classes / Instructors submenus.
		// CPT registered with show_in_menu=false; manual submenu mirrors the
		// Rooms + Waivers pattern.
		add_submenu_page(
			self::MENU_SLUG,
			$services_label,
			$services_label,
			Capabilities::MANAGE_CATALOG,
			'edit.php?post_type=ggrove_service',
			''
		);

		// Packages — links to the built-in CPT list table.
		add_submenu_page(
			self::MENU_SLUG,
			esc_html__( 'Packages', 'gather-grove-booking' ),
			esc_html__( 'Packages', 'gather-grove-booking' ),
			Capabilities::MANAGE_CATALOG,
			'edit.php?post_type=ggrove_package',
			''
		);

		// Instructors — links to the built-in CPT list table.
		add_submenu_page(
			self::MENU_SLUG,
			$instructors_label,
			$instructors_label,
			Capabilities::MANAGE_CATALOG,
			'edit.php?post_type=ggrove_instructor',
			''
		);

		// Locations — links to the built-in CPT list table.
		add_submenu_page(
			self::MENU_SLUG,
			esc_html__( 'Locations', 'gather-grove-booking' ),
			esc_html__( 'Locations', 'gather-grove-booking' ),
			Capabilities::MANAGE_CATALOG,
			'edit.php?post_type=ggrove_location',
			''
		);

		// Rooms — links to the built-in CPT list table. Rooms are optional
		// spaces within a Location (see Absolute Rule 122). Hidden as a
		// top-level WP menu via show_in_menu=false on RoomPostType; surfaced
		// here so studios who use rooms have a dedicated entry point.
		add_submenu_page(
			self::MENU_SLUG,
			esc_html__( 'Rooms', 'gather-grove-booking' ),
			esc_html__( 'Rooms', 'gather-grove-booking' ),
			Capabilities::MANAGE_CATALOG,
			'edit.php?post_type=ggrove_room',
			''
		);

		// Waivers — CPT list table.
		add_submenu_page(
			self::MENU_SLUG,
			esc_html__( 'Waivers', 'gather-grove-booking' ),
			esc_html__( 'Waivers', 'gather-grove-booking' ),
			Capabilities::MANAGE_WAIVERS,
			'edit.php?post_type=ggrove_waiver',
			''
		);

		// Waiver compliance — directly after the Waivers documents it reports
		// on (1.198.0). Free in both builds: a studio that can't see who is
		// unsigned can't act on the one thing a waiver is for. Labeled "Waiver
		// Compliance" (matching its own H1) to distinguish it from the
		// waiver-documents entry above. Stays on gg_manage_clients, NOT
		// gg_manage_waivers: it is the front desk's roster (paper signatures,
		// reminders), and gg_manager must keep it (rule 169).
		add_submenu_page(
			self::MENU_SLUG,
			esc_html__( 'Waiver Compliance', 'gather-grove-booking' ),
			esc_html__( 'Waiver Compliance', 'gather-grove-booking' ),
			'gg_manage_clients',
			'gg-booking-waivers',
			[ $this->waivers_page, 'render' ]
		);

		// ── Commerce ────────────────────────────────────────────────────────

		// Invoices.
		add_submenu_page(
			self::MENU_SLUG,
			esc_html__( 'Invoices', 'gather-grove-booking' ),
			esc_html__( 'Invoices', 'gather-grove-booking' ),
			'gg_manage_bookings',
			'gg-booking-invoices',
			[ $this->invoices_page, 'render' ]
		);

		// Promo Codes.
		add_submenu_page(
			self::MENU_SLUG,
			esc_html__( 'Promo Codes', 'gather-grove-booking' ),
			esc_html__( 'Promo Codes', 'gather-grove-booking' ),
			'gg_manage_bookings',
			'gg-booking-promo-codes',
			[ $this->promo_codes_page, 'render' ]
		);

		
		// the free WordPress.org build along with GiftCardsPage.
		

		
		// Menu label carries a pending-count bubble so studios notice new requests.
		// The count includes membership applications held in GG Forms that this
		// user may review (1.177.0) — the page lists both, so the badge does too.
		

		// ── Analysis + config ───────────────────────────────────────────────

		// Reports.
		add_submenu_page(
			self::MENU_SLUG,
			__( 'Reports', 'gather-grove-booking' ),
			__( 'Reports', 'gather-grove-booking' ),
			'gg_view_reports',
			'gg-booking-reports',
			[ $this->reports_page, 'render' ]
		);

		// Settings — custom admin page.
		add_submenu_page(
			self::MENU_SLUG,
			esc_html__( 'Gather Grove Booking Settings', 'gather-grove-booking' ),
			esc_html__( 'Settings', 'gather-grove-booking' ),
			'gg_manage_settings',
			'gg-booking-settings',
			[ $this->settings_page, 'render' ]
		);

		// Factory Reset — hidden submenu, accessed only via the Open Factory
		// Reset button on Settings → General → Danger Zone. Stays in $submenu
		// (so user_can_access_admin_page resolves) but hidden from the sidebar
		// in hide_hidden_menu_items(). Capability is manage_options — stricter
		// than the rest of the plugin because resetting destroys financial
		// history.
		add_submenu_page(
			self::MENU_SLUG,
			esc_html__( 'Factory Reset', 'gather-grove-booking' ),
			esc_html__( 'Factory Reset', 'gather-grove-booking' ),
			'manage_options',
			'gg-booking-factory-reset',
			[ $this->factory_reset_page, 'render' ]
		);
	}

	/**
	 * Hides menu items that are registered for direct-URL access only.
	 *
	 * The Attendance page must stay in $submenu (otherwise WordPress can't
	 * resolve its hookname and denies access), so we hide the link visually
	 * rather than calling remove_submenu_page().
	 */
	public function hide_hidden_menu_items(): void {
		// Attached to core's always-present admin stylesheet ('common') so the
		// rule applies on every admin screen where the menu shows, without
		// echoing a raw <style> tag.
		wp_add_inline_style(
			'common',
			'#adminmenu a[href$="page=gg-booking-attendance"],'
			. '#adminmenu a[href$="page=gg-booking-factory-reset"]'
			. '{display:none;}'
		);
	}

	/**
	 * Outputs shared admin modals once per page footer so any Gather Grove
	 * admin page can trigger them without each page rendering its own copy.
	 *
	 * Currently renders the Message Participants modal used by the Sessions
	 * and Attendance pages.
	 */
	public function render_shared_modals(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return;
		}

		$screen_id = (string) ( $screen->id ?? '' );
		// 'gg-booking-', not 'gg-': the broad match also hit sibling GG
		// plugins' screens (gg-forms-*, gg-courses-*, …) and injected this
		// modal markup into their footers. The modal's only consumers are
		// the Sessions and Attendance pages, both under gg-booking-* slugs.
		$is_gg     = false !== strpos( $screen_id, 'gather-grove-booking' )
			|| false !== strpos( $screen_id, 'gg-booking-' )
			|| in_array(
				$screen->post_type ?? '',
				[ 'ggrove_class', 'ggrove_instructor', 'ggrove_location', 'ggrove_room', 'ggrove_service', 'ggrove_package' ],
				true
			);

		if ( ! $is_gg ) {
			return;
		}
		?>
		<div id="gg-booking-message-modal" class="gg-booking-admin-modal" style="display:none;">
			<div class="gg-booking-admin-modal__overlay">
				<div class="gg-booking-admin-modal__box" role="dialog" aria-modal="true" aria-labelledby="gg-booking-message-modal-title">

					<div class="gg-booking-admin-modal__header">
						<h2 id="gg-booking-message-modal-title"><?php esc_html_e( 'Message Participants', 'gather-grove-booking' ); ?></h2>
						<button type="button" id="gg-booking-message-modal-close" class="gg-booking-admin-modal__close" aria-label="<?php esc_attr_e( 'Close', 'gather-grove-booking' ); ?>">&times;</button>
					</div>

					<div class="gg-booking-admin-modal__body">

						<p id="gg-booking-message-modal-info" style="color:#6b7280; margin-bottom:16px;"></p>

						<table class="form-table">
							<tr>
								<th scope="row">
									<label for="gg-booking-msg-subject"><?php esc_html_e( 'Subject', 'gather-grove-booking' ); ?></label>
								</th>
								<td>
									<input type="text" id="gg-booking-msg-subject" class="regular-text" style="width:100%;">
								</td>
							</tr>
							<tr>
								<th scope="row">
									<label for="gg-booking-msg-body"><?php esc_html_e( 'Message', 'gather-grove-booking' ); ?></label>
								</th>
								<td>
									<textarea id="gg-booking-msg-body" rows="6" style="width:100%;"></textarea>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Send copy to me', 'gather-grove-booking' ); ?></th>
								<td>
									<label>
										<input type="checkbox" id="gg-booking-msg-copy">
										<?php esc_html_e( 'Send a copy to my email', 'gather-grove-booking' ); ?>
									</label>
								</td>
							</tr>
						</table>

						<div id="gg-booking-message-feedback" style="display:none; margin-top:12px;"></div>

					</div>

					<div class="gg-booking-admin-modal__footer">
						<button type="button" id="gg-booking-message-send-btn" class="button button-primary">
							<?php esc_html_e( 'Send Message', 'gather-grove-booking' ); ?>
						</button>
						<button type="button" id="gg-booking-message-cancel-btn" class="button">
							<?php esc_html_e( 'Cancel', 'gather-grove-booking' ); ?>
						</button>
					</div>

				</div>
			</div>
		</div>

		<?php $this->render_manual_booking_modal(); ?>
		<?php
	}

	/**
	 * Renders the admin "Book Client" modal.
	 *
	 * Appended to render_shared_modals() so it's available on any GG admin
	 * screen where manual-booking.js is enqueued.
	 */
	private function render_manual_booking_modal(): void {
		?>
		<div id="gg-booking-manual-book-modal" class="gg-booking-admin-modal" style="display:none;">
			<div class="gg-booking-admin-modal__overlay">
				<div class="gg-booking-admin-modal__box" role="dialog" aria-modal="true" aria-labelledby="gg-booking-manual-book-title" style="max-width:560px;">

					<div class="gg-booking-admin-modal__header">
						<h2 id="gg-booking-manual-book-title"><?php esc_html_e( 'Book a Client', 'gather-grove-booking' ); ?></h2>
						<button type="button" id="gg-booking-manual-book-close" class="gg-booking-admin-modal__close" aria-label="<?php esc_attr_e( 'Close', 'gather-grove-booking' ); ?>">&times;</button>
					</div>

					<div class="gg-booking-admin-modal__body">

						<div id="gg-booking-mb-context-bar" style="background:#f0f4f0;border-radius:4px;padding:10px 14px;margin-bottom:20px;font-size:13px;color:#3c434a;display:none;"></div>

						<div id="gg-booking-mb-client-row" class="form-field" style="margin-bottom:16px;position:relative;">
							<label for="gg-booking-mb-client-search"><strong><?php esc_html_e( 'Client', 'gather-grove-booking' ); ?></strong></label>
							<input type="text" id="gg-booking-mb-client-search" class="regular-text" placeholder="<?php esc_attr_e( 'Search by name or email…', 'gather-grove-booking' ); ?>" autocomplete="off" style="width:100%;margin-top:4px;">
							<div id="gg-booking-mb-client-suggestions" style="display:none;border:1px solid #ddd;background:#fff;max-height:180px;overflow-y:auto;border-radius:3px;position:absolute;z-index:9999;width:100%;"></div>
							<input type="hidden" id="gg-booking-mb-client-id" value="">
							<input type="hidden" id="gg-booking-mb-user-id" value="">
							<p class="description"><?php esc_html_e( 'Search clients and household members (dependents included).', 'gather-grove-booking' ); ?></p>
						</div>

						<div id="gg-booking-mb-session-row" class="form-field" style="margin-bottom:16px;display:none;">
							<label for="gg-booking-mb-class-select"><strong><?php esc_html_e( 'Class', 'gather-grove-booking' ); ?></strong></label>
							<select id="gg-booking-mb-class-select" style="width:100%;margin-top:4px;">
								<option value=""><?php esc_html_e( '— Select a class —', 'gather-grove-booking' ); ?></option>
							</select>
							<label for="gg-booking-mb-session-select" style="margin-top:10px;display:block;"><strong><?php esc_html_e( 'Session', 'gather-grove-booking' ); ?></strong></label>
							<select id="gg-booking-mb-session-select" style="width:100%;margin-top:4px;" disabled>
								<option value=""><?php esc_html_e( '— Select a session —', 'gather-grove-booking' ); ?></option>
							</select>
							<input type="hidden" id="gg-booking-mb-session-id" value="">
							<label style="margin-top:8px;display:block;font-size:13px;">
								<input type="checkbox" id="gg-booking-mb-include-past">
								<?php esc_html_e( 'Show past sessions (last 90 days) — for adding a client to a class that already happened', 'gather-grove-booking' ); ?>
							</label>
						</div>

						<?php
						// Outside the session row: the session-first entry (roster
						// "+ Add Client" on a past session) hides that row but
						// still needs this notice visible.
						?>
						<div id="gg-booking-mb-past-notice" style="display:none;background:#fcf9e8;border-left:4px solid #dba617;padding:8px 12px;margin-bottom:16px;font-size:13px;">
							<?php esc_html_e( 'This session already happened. The client will be marked as attended on the roster, and no booking-confirmation email will be sent.', 'gather-grove-booking' ); ?>
						</div>

						<div class="form-field" style="margin-bottom:16px;">
							<label><strong><?php esc_html_e( 'Payment Method', 'gather-grove-booking' ); ?></strong></label>
							<div id="gg-booking-mb-payment-options" style="margin-top:8px;display:flex;flex-direction:column;gap:8px;">

								<label id="gg-booking-mb-pkg-option" style="display:none;">
									<input type="radio" name="gg_mb_payment" value="existing_package">
									<?php esc_html_e( 'Use Existing Package', 'gather-grove-booking' ); ?>
									<select id="gg-booking-mb-existing-pkg" style="margin-left:10px;display:none;">
										<option value=""><?php esc_html_e( '— loading —', 'gather-grove-booking' ); ?></option>
									</select>
								</label>

								<label>
									<input type="radio" name="gg_mb_payment" value="single_comp" checked>
									<?php esc_html_e( 'Single Comp (one session, no package)', 'gather-grove-booking' ); ?>
								</label>

								<label>
									<input type="radio" name="gg_mb_payment" value="assign_comp_package">
									<?php esc_html_e( 'Assign Comp Package', 'gather-grove-booking' ); ?>
									<select id="gg-booking-mb-comp-pkg" style="margin-left:10px;display:none;">
										<option value=""><?php esc_html_e( '— select package —', 'gather-grove-booking' ); ?></option>
									</select>
									<?php // Variable-quantity service packs (1.150.0): how many units to grant. ?>
									<span id="gg-booking-mb-comp-qty-wrap" style="margin-left:10px;display:none;">
										<label for="gg-booking-mb-comp-qty"><?php esc_html_e( 'Quantity', 'gather-grove-booking' ); ?></label>
										<input type="number" id="gg-booking-mb-comp-qty" class="small-text" min="1" step="1" value="1">
									</span>
								</label>

								<label>
									<input type="radio" name="gg_mb_payment" value="cash">
									<?php esc_html_e( 'Cash', 'gather-grove-booking' ); ?>
								</label>

								<label>
									<input type="radio" name="gg_mb_payment" value="check">
									<?php esc_html_e( 'Check', 'gather-grove-booking' ); ?>
								</label>

								<label>
									<input type="radio" name="gg_mb_payment" value="admin_override">
									<?php esc_html_e( 'Mark as Paid (no payment record)', 'gather-grove-booking' ); ?>
								</label>

								<label>
									<input type="radio" name="gg_mb_payment" value="balance">
									<?php esc_html_e( 'Studio Credit Balance (debits the client\'s balance)', 'gather-grove-booking' ); ?>
								</label>

								<label>
									<input type="radio" name="gg_mb_payment" value="invoice">
									<?php esc_html_e( 'Book + Send Invoice (books now, emails a payment link)', 'gather-grove-booking' ); ?>
								</label>

								<label id="gg-booking-mb-enrollment-option" style="display:none;">
									<input type="radio" name="gg_mb_payment" value="comp_entire_enrollment">
									<?php esc_html_e( 'Comp entire enrollment (whole course)', 'gather-grove-booking' ); ?>
									<span id="gg-booking-mb-enrollment-hint" class="description" style="margin-left:6px;"></span>
								</label>

								<label id="gg-booking-mb-invoice-enrollment-option" style="display:none;">
									<input type="radio" name="gg_mb_payment" value="invoice_entire_enrollment">
									<?php esc_html_e( 'Book + Send Invoice for the whole course (enrolls now, emails one payment link)', 'gather-grove-booking' ); ?>
								</label>

							</div>

							<div id="gg-booking-mb-amount-row" style="display:none;margin-top:12px;">
								<?php // The label follows the payment choice (manual-booking.js, amountLabels). ?>
								<label for="gg-booking-mb-amount"><strong id="gg-booking-mb-amount-label"><?php esc_html_e( 'Amount Paid ($)', 'gather-grove-booking' ); ?></strong></label>
								<input type="number" id="gg-booking-mb-amount" step="0.01" min="0" value="0.00" style="width:120px;margin-left:8px;">
							</div>
						</div>

						<div id="gg-booking-mb-invoice-panel" style="display:none;border-top:1px solid #e2e8f0;margin-top:16px;padding-top:16px;">
							<p style="margin:0 0 12px;font-size:13px;color:#3c434a;">
								<?php esc_html_e( 'An invoice will be created in draft status. No booking will be made. You can review and send it from the Invoices page.', 'gather-grove-booking' ); ?>
							</p>
							<div class="form-field" style="margin-bottom:12px;">
								<label for="gg-booking-mb-invoice-amount"><strong><?php esc_html_e( 'Amount ($)', 'gather-grove-booking' ); ?></strong></label>
								<input type="number" id="gg-booking-mb-invoice-amount" step="0.01" min="0.50" placeholder="0.00"
									   style="width:140px;margin-top:4px;">
							</div>
							<div class="form-field" style="margin-bottom:0;">
								<label for="gg-booking-mb-invoice-description"><strong><?php esc_html_e( 'Description', 'gather-grove-booking' ); ?></strong></label>
								<textarea id="gg-booking-mb-invoice-description" rows="2"
										  style="width:100%;margin-top:4px;"
										  placeholder="<?php esc_attr_e( 'e.g. Drop-in class — May 3rd', 'gather-grove-booking' ); ?>"></textarea>
							</div>
						</div>

						<div class="form-field" style="margin-bottom:8px;">
							<label>
								<input type="checkbox" id="gg-booking-mb-send-confirm" checked>
								<?php esc_html_e( 'Send booking confirmation email to client', 'gather-grove-booking' ); ?>
							</label>
						</div>

						<div id="gg-booking-mb-feedback" style="display:none;margin-top:12px;"></div>

					</div>

					<div class="gg-booking-admin-modal__footer" style="display:flex;gap:8px;">
						<button type="button" id="gg-booking-mb-invoice-toggle" class="button" disabled
								style="margin-right:auto;">
							<?php esc_html_e( 'Create Invoice Instead', 'gather-grove-booking' ); ?>
						</button>
						<button type="button" id="gg-booking-mb-cancel" class="button"><?php esc_html_e( 'Cancel', 'gather-grove-booking' ); ?></button>
						<button type="button" id="gg-booking-mb-submit" class="button button-primary"><?php esc_html_e( 'Book Client', 'gather-grove-booking' ); ?></button>
					</div>

				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * AJAX handler for the live email preview on the Email settings tab.
	 *
	 * Renders any notification template against the currently saved email.*
	 * style settings using sample data. The rendered HTML is returned in
	 * JSON and loaded into the preview iframe via srcdoc.
	 */
	public function ajax_email_preview(): void {
		check_ajax_referer( 'gather_grove_email_preview', 'nonce' );

		if ( ! current_user_can( 'gg_manage_settings' ) ) {
			wp_die();
		}

		$template_key = sanitize_key( $_POST['template'] ?? 'booking_confirmed' );
		$styles       = EmailSettings::get_styles();

		// Accept unsaved style values from the form so the preview reflects
		// changes before saving. Each value is sanitized before use.
		
		
		

		$template_map = [
			'booking_confirmed'     => 'booking-confirmed.php',
			'booking_cancelled'     => 'booking-cancelled.php',
			'booking_reminder'      => 'booking-reminder.php',
			'instructor_booking'    => 'instructor-booking-notification.php',
			'enrollment_confirmed'  => 'enrollment-confirmed.php',
			'enrollment_cancelled'  => 'enrollment-cancelled.php',
			'instructor_enrollment' => 'instructor-enrollment-notification.php',
			'session_cancelled'     => 'session-cancelled.php',
			'instructor_session_cancelled' => 'session-cancelled-digest.php',
			'waitlist_session_cancelled'   => 'session-cancelled-digest.php',
			'closure_notice'               => 'closure-notice.php',
			'closure_notice_waitlist'      => 'closure-notice.php',
			'closure_notice_instructor'    => 'closure-notice.php',
			'closure_reminder'             => 'closure-notice.php',
			'closure_summary'              => 'closure-summary.php',
			'waitlist_joined'       => 'waitlist-joined.php',
			'waitlist_notified'     => 'waitlist-notified.php',
			'substitute_assigned'   => 'substitute-assigned.php',
			'substitute_cleared'    => 'substitute-cleared.php',
			'invoice'               => 'invoice.php',
			'guest_account_welcome' => 'guest-account-welcome.php',
			'household_invite'      => 'household-invite.php',
		];

		// Every automation type renders through automation-generic.php — the
		// per-type variation comes from heading / intro / signoff / cta_label
		// / cta_url settings and the sample-data overrides below.
		foreach ( \GatherGrove\Booking\Automations\AutomationType::keys() as $automation_key ) {
			$template_map[ $automation_key ] = 'automation-generic.php';
		}

		$template_file = $template_map[ $template_key ] ?? 'booking-confirmed.php';
		$content_path  = GATHER_GROVE_PLUGIN_DIR . 'templates/' . $template_file;

		if ( ! file_exists( $content_path ) ) {
			wp_send_json_error( [ 'message' => 'Template not found.' ] );
		}

		// Sample data covering every variable the templates may reference.
		$studio_name = (string) SettingsManager::get( 'branding.studio_name', (string) get_bloginfo( 'name' ) );

		$sample = [
			'client_name'              => 'Alex Johnson',
			'invited_name'             => 'Alex Johnson',
			'payer_name'               => 'Jordan Johnson',
			'accept_url'               => home_url( '/' ),
			'decline_url'              => home_url( '/' ),
			'class_name'               => 'Morning Flow Yoga',
			'session_date'             => 'Tuesday, April 22, 2026',
			'session_time'             => '9:00 AM',
			'session_when'             => 'Tuesday, April 22, 2026 · 9:00 AM',
			'location_name'            => 'The Studio',
			'location_address'         => '123 Studio Lane',
			'instructor_name'          => 'Jane Smith',
			'sub_name'                 => 'Jane Smith',
			'original_name'            => 'Sam Rivera',
			'original_instructor_name' => 'Sam Rivera',
			'studio_name'              => $studio_name,
			'display_name'             => 'Alex Johnson',
			'booking_id'                => 42,
			'amount_paid'              => '$25.00',
			'gcal_url'                 => '#',
			'virtual_url'              => '',
			'cancellation_policy'      => 'Cancellations accepted up to 12 hours before class.',
			'cancellation_reason'      => '',
			'credit_issued'            => false,
			// Session cancelled (rule 172): the payment outcome box, and the
			// digest templates' booked-count column (instructors only).
			'refund_lines'             => [ '$25.00 has been refunded to your card. It can take 5–10 business days to appear.' ],
			'booked_for'               => '',
			'show_booked'              => in_array( $template_key, [ 'instructor_session_cancelled', 'closure_notice_instructor' ], true ),
			// Studio closure (rule 173): one person's rows with their outcomes,
			// the staff summary's figures, and the closure tokens.
			'closure_title'            => 'Snow day',
			'closure_dates'            => 'Tuesday, January 12',
			'show_outcomes'            => 'closure_notice' === $template_key,
			'waitlist_rows'            => 'closure_notice' === $template_key
				? [ [ 'class_name' => 'Wheel Throwing', 'date' => 'Tuesday, January 12, 2027', 'time' => '6:00 PM' ] ]
				: [],
			'rows'                     => [
				[
					'class_id'           => 0,
					'class_name'         => 'Morning Flow Yoga',
					'date'               => 'Tuesday, January 12, 2027',
					'time'               => '9:00 AM',
					'location_name'      => 'The Studio',
					'booked_for'         => '',
					'seats'              => 1,
					'booked'             => 6,
					'sub_request_closed' => 'closure_notice_instructor' === $template_key,
					'outcome_lines'      => [ '$25.00 has been refunded to your card. It can take 5–10 business days to appear.' ],
				],
				[
					'class_id'           => 0,
					'class_name'         => 'Kids Clay',
					'date'               => 'Tuesday, January 12, 2027',
					'time'               => '3:30 PM',
					'location_name'      => 'The Studio',
					'booked_for'         => 'Maya',
					'seats'              => 1,
					'booked'             => 4,
					'sub_request_closed' => false,
					'outcome_lines'      => [ 'This date of your course will not run. The rest of your course carries on as planned.' ],
				],
			],
			'stats'                    => [
				[ 'label' => 'Sessions cancelled', 'value' => '9' ],
				[ 'label' => 'Bookings cancelled', 'value' => '41' ],
				[ 'label' => 'People affected', 'value' => '33' ],
				[ 'label' => 'Refunded to cards', 'value' => '$412.00' ],
				[ 'label' => 'Class-pack sessions returned', 'value' => '17' ],
			],
			'failures'                 => [],
			'refund_amount'            => '',
			'reason'                   => '',
			'enrolled'                 => 8,
			'capacity'                 => 12,
			'attendance_url'           => '#',
			'schedule_url'             => '#',
			'booking_url'              => '#',
			'accept_by_datetime'       => 'Monday, April 21, 2026 at 9:00 PM',
			'accept_window_hours'      => 12,
			'position'                 => 3,
			'reset_url'                => '#',
			'setup_url'                => '#',
			'verify_url'               => '#',
			'email'                    => 'alex@example.com',
			'context'                  => 'package',
			'is_today'                 => false,
			'intro'                    => '',
			'heading'                  => '',
			'signoff'                  => '',
			'cta_label'                => '',
			'cta_url'                  => '#',
			'details'                  => [],
			// Automation-specific sample tokens.
			'package_name'             => '10-Class Pack',
			'sessions_remaining'       => 3,
			'sessions_used'            => 7,
			'expires_date'             => 'May 15, 2026',
			'renews_date'              => 'May 22, 2026',
			'days_inactive'            => 45,
			'days_away'                => 72,
			'milestone'                => 25,
			'years'                    => 1,
			'type_name'                => 'Vinyasa',
			'count'                    => 8,
			'percent_full'             => 90,
			'seats_taken'              => 11,
			'threshold'                => 80,
			'booked'                   => 2,
			'invoice_number'           => 'INV-2026-0042',
			'amount'                   => '$58.00',
			'description'              => '5-class pack — sample preview',
			'payment_url'              => '#',
			'review_url'               => '#',
			'class_url'                => '#',
			'class_summary'            => 'A flowing 60-minute class blending breath and movement, beginner-friendly.',
			'old_when'                 => 'Tuesday, April 22, 2026 · 9:00 AM',
			'new_when'                 => 'Wednesday, April 23, 2026 · 10:00 AM',
			'old_location'             => 'The Studio',
			'new_location'             => 'The Studio Annex',
			'old_instructor'           => 'Jane Smith',
			'new_instructor'           => 'Sam Rivera',
			// Grace window + sliding scale (pwyw spec §6/§7a).
			'grace_date'               => 'May 6, 2026',
			'current_rate'             => '$650.00',
			'band'                     => '$500.00 – $800.00',
			'note'                     => 'This is a sliding scale. Everyone pays what they can within this range. We will never ask you to explain your number.',
			// Course enrollment (rule 157) — one email covering N dates, so
			// the preview needs a real multi-row schedule rather than the
			// single session_date/session_time pair above.
			'enrollment_id'            => 18,
			'session_count'            => 4,
			'ics_url'                  => '#',
			'roster_url'               => '#',
			'booked_for'               => '',
			'sessions'                 => [
				[
					'date'            => 'Monday, September 21, 2026',
					'time'            => '5:30 PM',
					'location_name'   => 'The Studio',
					'instructor_name' => 'Jane Smith',
					'gcal_url'        => '#',
					'class_name'      => 'Morning Flow Yoga',
					'booked'          => 6,
					'enrolled'        => 6,
					'capacity'        => 12,
				],
				[
					'date'            => 'Monday, September 28, 2026',
					'time'            => '5:30 PM',
					'location_name'   => 'The Studio',
					'instructor_name' => 'Jane Smith',
					'gcal_url'        => '#',
					'class_name'      => 'Morning Flow Yoga',
					'booked'          => 6,
					'enrolled'        => 6,
					'capacity'        => 12,
				],
				[
					'date'            => 'Monday, October 5, 2026',
					'time'            => '5:30 PM',
					'location_name'   => 'The Studio',
					'instructor_name' => 'Jane Smith',
					'gcal_url'        => '#',
					'class_name'      => 'Morning Flow Yoga',
					'booked'          => 6,
					'enrolled'        => 5,
					'capacity'        => 12,
				],
				[
					'date'            => 'Monday, October 12, 2026',
					'time'            => '5:30 PM',
					'location_name'   => 'The Studio',
					'instructor_name' => 'Jane Smith',
					'gcal_url'        => '#',
					'class_name'      => 'Morning Flow Yoga',
					'booked'          => 6,
					'enrolled'        => 5,
					'capacity'        => 12,
				],
			],
		];

		// Resolve all stored template fields for this key so the preview
		// mirrors exactly what the real email will show. Fall back to the
		// TEMPLATE_KEYS defaults when the studio has not customized.
		// Unsaved field values (template_overrides) win over stored values
		// so the iframe reflects whatever the studio is typing right now.
		$template_keys     = EmailSettings::get_template_keys();
		$tk_info           = $template_keys[ $template_key ] ?? [];

		$tpl_overrides = [];
		if ( ! empty( $_POST['template_overrides'] ) && is_array( $_POST['template_overrides'] ) ) {
			$raw_o = map_deep( wp_unslash( $_POST['template_overrides'] ), 'sanitize_textarea_field' );
			foreach ( [ 'subject', 'heading', 'body', 'extra_info', 'signoff', 'cta_label', 'cta_url' ] as $field ) {
				if ( isset( $raw_o[ $field ] ) ) {
					$tpl_overrides[ $field ] = 'cta_url' === $field
						? esc_url_raw( (string) $raw_o[ $field ] )
						: sanitize_textarea_field( (string) $raw_o[ $field ] );
				}
			}
		}

		$resolve_field = static function ( string $field ) use ( $template_key, $tpl_overrides ): string {
			if ( array_key_exists( $field, $tpl_overrides ) ) {
				return (string) $tpl_overrides[ $field ];
			}
			return (string) SettingsManager::get( 'email.templates.' . $template_key . '.' . $field, '' );
		};

		$stored_subject    = $resolve_field( 'subject' );
		$stored_heading    = $resolve_field( 'heading' );
		$stored_body       = $resolve_field( 'body' );
		$stored_extra_info = $resolve_field( 'extra_info' );
		$stored_signoff    = $resolve_field( 'signoff' );
		$stored_cta_label  = $resolve_field( 'cta_label' );
		$stored_cta_url    = $resolve_field( 'cta_url' );

		// Token replacement on every field so {client_name} etc. resolve
		// to the sample values the studio sees in the iframe.
		$placeholder_tokens = [];
		foreach ( $sample as $sk => $sv ) {
			if ( is_scalar( $sv ) ) {
				$placeholder_tokens[ '{' . $sk . '}' ] = (string) $sv;
			}
		}
		// Label tokens resolve in the preview exactly as at send time — the
		// same map every sender merges (LabelHelper::email_tokens()).
		$placeholder_tokens += \GatherGrove\Booking\Utilities\LabelHelper::email_tokens();
		$replace = static function ( string $text ) use ( $placeholder_tokens ): string {
			return '' === $text ? $text : str_replace( array_keys( $placeholder_tokens ), array_values( $placeholder_tokens ), $text );
		};

		$sample['intro']      = $replace( '' !== $stored_body       ? $stored_body       : (string) ( $tk_info['body']       ?? '' ) );
		$sample['heading']    = $replace( '' !== $stored_heading    ? $stored_heading    : (string) ( $tk_info['heading']    ?? '' ) );
		if ( ! empty( $tk_info['notice_default'] ) ) {
			// Notice callouts: never saved → default text; saved blank → hidden.
			$gg_saved_notice      = array_key_exists( 'extra_info', $tpl_overrides )
				? (string) $tpl_overrides['extra_info']
				: SettingsManager::get( 'email.templates.' . $template_key . '.extra_info', null );
			$sample['extra_info'] = $replace( null === $gg_saved_notice ? EmailSettings::default_notice( $template_key ) : trim( (string) $gg_saved_notice ) );
		} else {
			$sample['extra_info'] = $replace( '' !== $stored_extra_info ? $stored_extra_info : (string) ( $tk_info['extra_info'] ?? '' ) );
		}
		$sample['signoff']    = $replace( '' !== $stored_signoff    ? $stored_signoff    : (string) ( $tk_info['signoff']    ?? '' ) );
		$sample['cta_label']  = $replace( '' !== $stored_cta_label  ? $stored_cta_label  : (string) ( $tk_info['cta_label']  ?? '' ) );
		if ( '' !== $stored_cta_url ) {
			$sample['cta_url'] = $stored_cta_url;
		}

		// For automation-generic preview, supply a sensible details card.
		if ( 'automation-generic.php' === $template_file ) {
			$sample['details'] = $this->preview_details_for_automation( $template_key, $sample );
		}

		// Inject all vars into scope and render the inner content template.
		$notification = null;
		foreach ( array_merge( $sample, [ 'styles' => $styles ] ) as $__k => $__v ) {
			if ( 1 === preg_match( '/^[a-zA-Z_]\w*$/', $__k ) ) {
				$$__k = $__v;
			}
		}

		// One straight-line open/close; the catch discards the buffer before
		// rethrowing so a throwing template cannot leave it open.
		ob_start();
		try {
			include $content_path;
		} catch ( \Throwable $e ) {
			ob_end_clean();
			throw $e;
		}
		$content = (string) ob_get_clean();

		// Wrap in the shared core email layout.
		$subject = 'Email Preview — ' . $template_key;

		$html = \GatherGrove\Core\Email\Layout::render(
			$content,
			$styles,
			array(
				'subject'         => $subject,
				'studio_name'     => $studio_name,
				'footer_fallback' => EmailSettings::footer_fallback( $studio_name ),
			)
		);

		wp_send_json_success( [ 'html' => $html ] );
	}

	/**
	 * Per-automation sample details rows for the preview iframe. Uses the
	 * pre-populated sample data so studios see realistic copy without
	 * needing real bookings/packages on file.
	 *
	 * @param array<string, mixed> $sample
	 *
	 * @return array<int, array{label:string, value:string}>
	 */
	private function preview_details_for_automation( string $type, array $sample ): array {
		$type_lookup = [
			'post_class_followup'         => [ 'Class', 'Instructor', 'When' ],
			'pre_class_prep'              => [ 'Class', 'When', 'Where' ],
			'pre_class_roster'            => [ 'Class', 'When', 'Location', 'Booked' ],
			'package_expiring_soon'       => [ 'Package', 'Remaining', 'Expires' ],
			'package_completed'           => [ 'Package', 'Sessions completed' ],
			'membership_renewal_reminder' => [ 'Membership', 'Renews' ],
			'class_full_alert'            => [ 'Class', 'When', 'Location', 'Capacity', 'Threshold' ],
			'class_under_enrolled_alert'  => [ 'Class', 'When', 'Location', 'Booked', 'Minimum' ],
			'session_changed'             => [ 'Was', 'Now', 'Location was', 'Location now' ],
			'substitute_assigned_client'  => [ 'Class', 'When', 'Instructor', 'Originally' ],
			'waitlist_expiry_reminder'    => [ 'Class', 'When', 'Position' ],
			'new_class_announcement'      => [ 'About' ],
			'membership_grace_ending'     => [ 'Membership', 'Access continues until' ],
			'membership_grace_expired'    => [ 'Membership' ],
			'membership_rate_check_in'    => [ 'Membership', 'Your current rate', 'The range' ],
		];

		if ( ! isset( $type_lookup[ $type ] ) ) {
			return [];
		}

		// Static label → sample-value map for preview rows.
		$value_map = [
			'Class'              => $sample['class_name'],
			'Instructor'         => $sample['instructor_name'],
			'When'               => $sample['session_when'],
			'Where'              => $sample['location_name'] . ' · ' . $sample['location_address'],
			'Location'           => $sample['location_name'],
			'Booked'             => $sample['booked'] . ' / ' . $sample['capacity'],
			'Package'            => $sample['package_name'],
			'Remaining'          => $sample['sessions_remaining'] . ' sessions',
			'Sessions completed' => (string) $sample['sessions_used'],
			'Expires'            => $sample['expires_date'],
			'Membership'         => $sample['package_name'],
			'Renews'             => $sample['renews_date'],
			'Capacity'           => $sample['seats_taken'] . ' / ' . $sample['capacity'] . ' (' . $sample['percent_full'] . '%)',
			'Threshold'          => $sample['threshold'] . '%',
			'Minimum'            => (string) $sample['threshold'],
			'Was'                => $sample['old_when'],
			'Now'                => $sample['new_when'],
			'Location was'       => $sample['old_location'],
			'Location now'       => $sample['new_location'],
			'Originally'         => $sample['original_instructor_name'],
			'Position'           => '#' . $sample['position'],
			'About'              => $sample['class_summary'],
			'Access continues until' => $sample['grace_date'],
			'Your current rate'  => $sample['current_rate'],
			'The range'          => $sample['band'],
		];

		$rows = [];
		foreach ( $type_lookup[ $type ] as $label ) {
			// The row labels a sender prints from Custom Labels (rule 124).
			$display = match ( $label ) {
				'Class'      => \GatherGrove\Booking\Utilities\LabelHelper::class_singular(),
				'Instructor' => \GatherGrove\Booking\Utilities\LabelHelper::instructor_singular(),
				default      => $label,
			};
			$rows[] = [
				'label' => $display,
				'value' => (string) ( $value_map[ $label ] ?? '' ),
			];
		}
		return $rows;
	}

	/**
	 * AJAX handler for quick-adding instructors, locations, and taxonomy terms
	 * from the ClassMetaBox inline modal.
	 */
	public function ajax_quick_add(): void {
		if ( ! wp_verify_nonce(
			sanitize_text_field( wp_unslash( $_POST['nonce'] ?? '' ) ),
			'gather_grove_quick_add'
		) ) {
			wp_send_json_error( [ 'message' => __( 'Security check failed.', 'gather-grove-booking' ) ] );
		}

		// Creates catalog posts (instructors, locations, rooms) from the
		// class editor, so it asks what that editor asks (rule 169).
		if ( ! current_user_can( Capabilities::MANAGE_CATALOG ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ] );
		}

		$type = sanitize_text_field( wp_unslash( $_POST['type'] ?? '' ) );
		$name = sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) );

		if ( '' === $name ) {
			wp_send_json_error( [ 'message' => __( 'Name is required.', 'gather-grove-booking' ) ] );
		}

		$allowed_types = [ 'instructor', 'location', 'room', 'class_type', 'class_category', 'class_level' ];
		if ( ! in_array( $type, $allowed_types, true ) ) {
			wp_send_json_error( [ 'message' => __( 'Invalid type.', 'gather-grove-booking' ) ] );
		}

		$id = 0;

		$instructor_account_message = '';
		$room_location_id           = 0;

		switch ( $type ) {
			case 'instructor':
				$email = sanitize_email( wp_unslash( $_POST['email'] ?? '' ) );
				$id    = wp_insert_post( [
					'post_title'  => $name,
					'post_type'   => 'ggrove_instructor',
					'post_status' => 'publish',
				] );
				if ( $id && ! is_wp_error( $id ) && '' !== $email ) {
					update_post_meta( $id, 'gg_instructor_email', $email );

					// Email provided → provision the WP login and fire the
					// welcome email so the studio doesn't have to follow
					// up with a manual "Create Login Account" click. Email
					// blank = placeholder instructor; the studio can add a
					// login later from the InstructorMetaBox once they
					// have the address.
					$account_result = $this->create_or_link_instructor_user( $email, $name, (int) $id );
					if ( ! is_wp_error( $account_result ) ) {
						$instructor_account_message = (string) $account_result['message'];
					}
					// WP_Error path: the CPT still exists with the email
					// stamped, and the InstructorMetaBox will show the
					// "Create Login Account" button for retry.
				}
				break;

			case 'location':
				$city = sanitize_text_field( wp_unslash( $_POST['city'] ?? '' ) );
				$id   = wp_insert_post( [
					'post_title'  => $name,
					'post_type'   => 'ggrove_location',
					'post_status' => 'publish',
				] );
				if ( $id && ! is_wp_error( $id ) && '' !== $city ) {
					update_post_meta( $id, 'gg_location_city', $city );
				}
				break;

			case 'room':
				// Rooms belong to a Location (rule 122). The trigger reads the
				// current Location selection on the parent form and posts it as
				// `location_id` — refuse the create when missing or invalid so
				// orphan rooms can't slip in.
				$room_location_id = absint( $_POST['location_id'] ?? 0 );
				if ( $room_location_id <= 0 || 'ggrove_location' !== get_post_type( $room_location_id ) ) {
					wp_send_json_error( [
						'message' => __( 'Please pick a Location on the form before adding a Room.', 'gather-grove-booking' ),
					] );
				}
				$id = wp_insert_post( [
					'post_title'  => $name,
					'post_type'   => 'ggrove_room',
					'post_status' => 'publish',
				] );
				if ( $id && ! is_wp_error( $id ) ) {
					update_post_meta( $id, 'gg_room_location_id', $room_location_id );
				}
				break;

			case 'class_type':
				$result = wp_insert_term( $name, 'ggrove_class_type' );
				$id     = ! is_wp_error( $result ) ? (int) $result['term_id'] : 0;
				break;

			case 'class_category':
				$result = wp_insert_term( $name, 'ggrove_class_category' );
				$id     = ! is_wp_error( $result ) ? (int) $result['term_id'] : 0;
				break;

			case 'class_level':
				$result = wp_insert_term( $name, 'ggrove_class_level' );
				$id     = ! is_wp_error( $result ) ? (int) $result['term_id'] : 0;
				break;
		}

		if ( ! $id || is_wp_error( $id ) ) {
			wp_send_json_error( [
				'message' => __( 'Could not create record. It may already exist.', 'gather-grove-booking' ),
			] );
		}

		$message = sprintf(
			/* translators: %s: record name */
			__( '"%s" created successfully.', 'gather-grove-booking' ),
			$name
		);
		if ( '' !== $instructor_account_message ) {
			$message .= ' ' . $instructor_account_message;
		}

		wp_send_json_success( [
			'id'          => $id,
			'name'        => $name,
			'message'     => $message,
			'location_id' => $room_location_id, // 0 for non-room types
		] );
	}

	/**
	 * Ensures taxonomy edit screens highlight the Gather Grove parent menu.
	 *
	 * @param string $parent_file Current parent file.
	 */
	public function fix_taxonomy_menu_parent( ?string $parent_file ): ?string {
		if ( null === $parent_file ) {
			return $parent_file;
		}

		global $current_screen;

		$taxonomies = [
			'ggrove_class_type',
			'ggrove_class_level',
			'ggrove_class_category',
		];

		if ( isset( $current_screen->taxonomy )
			&& in_array( $current_screen->taxonomy, $taxonomies, true )
		) {
			return 'gg-booking-classes';
		}

		// Waivers + Rooms + Services CPTs use show_in_menu => false with a manual
		// submenu entry, so WordPress cannot resolve the parent automatically.
		if ( isset( $current_screen->post_type )
			&& in_array( $current_screen->post_type, [ 'ggrove_waiver', 'ggrove_room', 'ggrove_service' ], true )
		) {
			return self::MENU_SLUG;
		}

		return $parent_file;
	}

	/**
	 * Highlights the correct taxonomy submenu item when viewing that screen.
	 *
	 * @param string $submenu_file Current submenu file.
	 */
	public function fix_taxonomy_menu_highlight( ?string $submenu_file ): ?string {
		if ( null === $submenu_file ) {
			return $submenu_file;
		}

		global $current_screen;

		$map = [
			'ggrove_class_type'     => 'edit-tags.php?taxonomy=ggrove_class_type&post_type=ggrove_class',
			'ggrove_class_level'    => 'edit-tags.php?taxonomy=ggrove_class_level&post_type=ggrove_class',
			'ggrove_class_category' => 'edit-tags.php?taxonomy=ggrove_class_category&post_type=ggrove_class',
		];

		if ( isset( $current_screen->taxonomy, $map[ $current_screen->taxonomy ] ) ) {
			return $map[ $current_screen->taxonomy ];
		}

		return $submenu_file;
	}

	/**
	 * Renders taxonomy management links above the Classes list table.
	 *
	 * Fires on admin_notices (which outputs inside .wrap on list-table screens).
	 * Only displays on the ggrove_class post type list screen.
	 */
	public function render_class_taxonomy_links(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'edit-ggrove_class' !== $screen->id ) {
			return;
		}

		$taxonomy_links = [
			[
				'label' => __( 'Class Types', 'gather-grove-booking' ),
				'url'   => admin_url( 'edit-tags.php?taxonomy=ggrove_class_type&post_type=ggrove_class' ),
			],
			[
				'label' => __( 'Class Categories', 'gather-grove-booking' ),
				'url'   => admin_url( 'edit-tags.php?taxonomy=ggrove_class_category&post_type=ggrove_class' ),
			],
			[
				'label' => __( 'Class Levels', 'gather-grove-booking' ),
				'url'   => admin_url( 'edit-tags.php?taxonomy=ggrove_class_level&post_type=ggrove_class' ),
			],
		];

		echo '<div class="gg-booking-taxonomy-links" style="margin: 8px 0 16px;">';
		echo '<strong style="font-size:13px; color:#3c434a;">';
		esc_html_e( 'Manage:', 'gather-grove-booking' );
		echo '</strong> ';
		foreach ( $taxonomy_links as $i => $link ) {
			if ( $i > 0 ) {
				echo ' <span style="color:#ccc;">&middot;</span> ';
			}
			echo '<a href="' . esc_url( $link['url'] ) . '" style="font-size:13px;">';
			echo esc_html( $link['label'] );
			echo '</a>';
		}
		echo '</div>';
	}

	/**
	 * Renders a "← Back to {Plural}" link at the top of every Gather Grove CPT
	 * edit screen (Class / Instructor / Location / Room / Service / Package /
	 * Waiver), so studios can return to the list without hunting for the menu.
	 *
	 * Fires on `edit_form_top`, which runs inside the post-edit <form> above the
	 * title — visible on both edit (post.php) and add-new (post-new.php) screens.
	 * The link target is the CPT's native list table (the same URL the Gather
	 * Grove submenu points at). `ggrove_invoice` is intentionally excluded — invoices
	 * are managed via the custom Invoices admin page, not their native list.
	 *
	 * @param \WP_Post $post The post being edited.
	 */
	public function render_cpt_back_link( \WP_Post $post ): void {
		$post_type = (string) $post->post_type;

		// Every meta-box CPT except invoices (custom-page-managed).
		if ( 'ggrove_invoice' === $post_type || ! in_array( $post_type, self::META_BOX_POST_TYPES, true ) ) {
			return;
		}

		$list_url = admin_url( 'edit.php?post_type=' . $post_type );
		$label    = $this->cpt_list_label( $post_type );

		printf(
			'<div class="gg-booking-cpt-back-link" style="margin: 4px 0 12px;"><a href="%1$s" style="font-size:13px; text-decoration:none;">&larr; %2$s</a></div>',
			esc_url( $list_url ),
			esc_html(
				sprintf(
					/* translators: %s: the plural label of the post type, e.g. "Classes". */
					__( 'Back to %s', 'gather-grove-booking' ),
					$label
				)
			)
		);
	}

	/**
	 * Resolves the plural list label for a Gather Grove CPT, honouring the
	 * studio's Custom Labels (rule 124 / 127) for Class / Instructor / Service
	 * and falling back to the registered post type's plural name for the rest.
	 *
	 * @param string $post_type The CPT slug.
	 * @return string Plural label, e.g. "Classes".
	 */
	private function cpt_list_label( string $post_type ): string {
		switch ( $post_type ) {
			case 'ggrove_class':
				return LabelHelper::class_plural();
			case 'ggrove_instructor':
				return LabelHelper::instructor_plural();
			case 'ggrove_service':
				return LabelHelper::service_plural();
			default:
				$obj = get_post_type_object( $post_type );
				return $obj && ! empty( $obj->labels->name )
					? (string) $obj->labels->name
					: ucfirst( str_replace( 'gg_', '', $post_type ) ) . 's';
		}
	}

	/**
	 * Enqueues admin CSS and JS only on Booking-owned admin pages.
	 *
	 * Loads on:
	 *   - Booking's own admin pages (hook contains 'gg-booking-' — covers every
	 *     registered slug incl. the hidden Attendance / Factory Reset pages,
	 *     whose hooks resolve as e.g. `gather-grove_page_gg-booking-attendance`)
	 *   - post.php / post-new.php for our custom post types (so meta-box
	 *     JavaScript — media uploader, recurrence toggles — is available)
	 *   - edit.php list screens for those same CPTs
	 *
	 * Deliberately NOT a bare 'gg-' match: sibling Gather Grove plugins
	 * (Companion, Courses, Notion Sync, Communities) and the core-hosted shell
	 * pages also live on gg-* slugs, and Booking's 4k-line admin stylesheet
	 * carries unscoped rules that would leak into their screens (core 0.22.0
	 * sets body.gg-admin on all of them).
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public function enqueue_assets( string $hook ): void {
		$is_gg_page = false !== strpos( $hook, 'gg-booking-' );

		$is_cpt_edit = false;
		if ( in_array( $hook, [ 'post.php', 'post-new.php' ], true ) ) {
			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			if ( $screen && in_array( $screen->post_type, self::META_BOX_POST_TYPES, true ) ) {
				$is_cpt_edit = true;
			}
		}

		// CPT list screens (edit.php?post_type=gg_*) need our admin CSS so
		// the empty-state block + onboarding notice pick up their styles.
		$is_cpt_list = false;
		if ( 'edit.php' === $hook ) {
			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			if ( $screen && in_array( (string) ( $screen->post_type ?? '' ), self::META_BOX_POST_TYPES, true ) ) {
				$is_cpt_list = true;
			}
		}

		if ( ! $is_gg_page && ! $is_cpt_edit && ! $is_cpt_list ) {
			return;
		}

		// Media library for the instructor photo uploader and studio logo.
		if ( $is_cpt_edit || $is_gg_page ) {
			wp_enqueue_media();
		}

		// Core's tokens + component sheets as registered handles (AdminAssets);
		// our sheet depends on them so it always lands after and can build on
		// .gg-card / .gg-badge / .gg-banner / .gg-empty-state.
		AdminAssets::register();

		wp_enqueue_style(
			'gather-grove-admin',
			GATHER_GROVE_PLUGIN_URL . 'assets/admin/css/gather-grove-admin.css',
			AdminAssets::dependencies(),
			GATHER_GROVE_VERSION
		);

		// 🚨 Admin-safe brand tokens, inlined AFTER our stylesheet so they win.
		//
		// Our admin CSS reads --gg-color-text / -surface / -background, and on
		// an admin screen those are already set to the studio's FRONT-END
		// palette: Companion's Assets\TokensEnqueue inlines it on every
		// wp-admin screen, unscoped. On a dark-brand studio that made this
		// dashboard's <h1> render at 1.01:1 — cream on WP's #f0f0f1 chrome,
		// invisible — plus eight more AA failures on the same screen.
		//
		// core 0.47.2's admin_css() re-points those same token NAMES at WP's
		// admin chrome and contrast-clamps the identity hues, so every rule in
		// gather-grove-admin.css becomes correct without editing any of them.
		if ( class_exists( '\\GatherGrove\\Core\\Brand\\StyleBridge' ) ) {
			wp_add_inline_style(
				'gather-grove-admin',
				( new \GatherGrove\Core\Brand\StyleBridge() )->admin_css()
			);
		}

		wp_enqueue_script(
			'gather-grove-admin',
			GATHER_GROVE_PLUGIN_URL . 'assets/admin/js/gather-grove-admin.js',
			// jQuery is required by the meta-box handlers (wp.media + form
			// toggles); the existing session/attendance code still uses fetch.
			// jquery-ui-sortable powers the Class Media gallery reorder UI.
			[ 'jquery', 'jquery-ui-sortable' ],
			GATHER_GROVE_VERSION,
			true // load in footer
		);

		// Onboarding tour (v0.7.71 / rule 136). Self-contained IIFE with
		// no external deps — bootstrapped via wp_localize_script. Enqueued
		// on every GG admin page so the tour can resume across page
		// navigations (the "Take me there" buttons append ?gg_tour_step=N
		// and the JS reads that on load).
		wp_enqueue_script(
			'gather-grove-onboarding',
			GATHER_GROVE_PLUGIN_URL . 'assets/admin/js/gather-grove-onboarding.js',
			[],
			GATHER_GROVE_VERSION,
			true
		);
		wp_localize_script(
			'gather-grove-onboarding',
			'gatherGroveOnboardingTour',
			\GatherGrove\Booking\Admin\Notices\OnboardingTour::get_js_config()
		);

		// Color picker for ClassMetaBox palette.
		if ( $is_cpt_edit ) {
			wp_enqueue_style( 'wp-color-picker' );
			wp_enqueue_script( 'wp-color-picker' );
		}

		wp_localize_script(
			'gather-grove-admin',
			'gatherGroveAdmin',
			[
				'ajaxUrl'         => admin_url( 'admin-ajax.php' ),
				'sessionNonce'    => wp_create_nonce( 'gather_grove_admin_session_action' ),
				'attendanceNonce' => wp_create_nonce( 'gather_grove_admin_attendance_action' ),
				'colorPalette'    => \GatherGrove\Booking\Utilities\ClassColorHelper::palette(),
				'siteTimezone'    => \GatherGrove\Booking\Utilities\DateTimeHelper::get_site_timezone(),
				'i18n'            => [
					'confirmCancel'        => esc_html__( 'Are you sure you want to cancel this session? All confirmed clients will be notified.', 'gather-grove-booking' ),
					'confirmComplete'      => esc_html__( 'Mark this session as complete? All confirmed bookings will be marked as attended.', 'gather-grove-booking' ),
					'confirmCancelBooking' => esc_html__( 'Are you sure you want to cancel this booking?', 'gather-grove-booking' ),
					'cancelled'            => esc_html__( 'Cancelled', 'gather-grove-booking' ),
					'processing'           => esc_html__( 'Processing…', 'gather-grove-booking' ),
					'error'                => esc_html__( 'An error occurred. Please try again.', 'gather-grove-booking' ),
					'demoPurgeConfirm'     => esc_html__( 'Permanently delete all demo data? Your real bookings, clients, and history are not touched.', 'gather-grove-booking' ),
					'demoPurging'          => esc_html__( 'Purging…', 'gather-grove-booking' ),
					'demoPurgeFailed'      => esc_html__( 'Could not purge demo data. Please try again.', 'gather-grove-booking' ),
					'demoDisablePurge'     => esc_html__( "You're turning off Demo Mode and have demo data on file.\n\nOK — turn off and permanently delete the demo data.\nCancel — see another option.", 'gather-grove-booking' ),
					'demoDisableKeep'      => esc_html__( "Keep the demo data but still turn Demo Mode off?\n\nOK — turn off and keep the demo data.\nCancel — leave Demo Mode unchanged.", 'gather-grove-booking' ),
					'expandAll'            => esc_html__( 'Expand all', 'gather-grove-booking' ),
					'collapseAll'          => esc_html__( 'Collapse all', 'gather-grove-booking' ),
				],
			]
		);

		// Manual booking modal — enqueued on every GG admin page that loads
		// the main admin script, so either entry point (Sessions dropdown or
		// Client detail bookings tab) can open it.
		wp_enqueue_script(
			'gather-grove-manual-booking',
			GATHER_GROVE_PLUGIN_URL . 'assets/admin/js/manual-booking.js',
			[ 'jquery', 'gather-grove-admin' ],
			GATHER_GROVE_VERSION,
			true
		);

		// Reports page — Chart.js + Revenue Trend Hero + Email export.
		if ( false !== strpos( $hook, 'gg-booking-reports' ) ) {
			// Vendored Chart.js 4.5.1 (UMD). Pin per CLAUDE.md.
			wp_enqueue_script(
				'gather-grove-chart-js',
				GATHER_GROVE_PLUGIN_URL . 'assets/admin/js/vendor/chart.js',
				[],
				'4.5.1',
				true
			);

			// Hero mount + comparison toggle + PNG export. Depends on
			// Chart.js (UMD exposes `window.Chart`); inline config emitted
			// via wp_add_inline_script per rule 36.
			wp_enqueue_script(
				'gather-grove-reports-hero',
				GATHER_GROVE_PLUGIN_URL . 'assets/admin/js/gather-grove-reports-hero.js',
				[ 'gather-grove-chart-js' ],
				GATHER_GROVE_VERSION,
				true
			);

			// Metric-over-time chart (Phase 2) — filter-driven companion to
			// the Hero. Reads its colors from the --gg-* design tokens at
			// runtime (getComputedStyle), so only i18n + locale need localizing.
			wp_enqueue_script(
				'gather-grove-reports-metric',
				GATHER_GROVE_PLUGIN_URL . 'assets/admin/js/gather-grove-reports-metric.js',
				[ 'gather-grove-chart-js' ],
				GATHER_GROVE_VERSION,
				true
			);
			wp_localize_script(
				'gather-grove-reports-metric',
				'gatherGroveReportsMetric',
				[
					'locale' => str_replace( '_', '-', get_locale() ),
					'i18n'   => [
						'loading'  => __( 'Loading…', 'gather-grove-booking' ),
						'error'    => __( 'Could not load data.', 'gather-grove-booking' ),
						'vsPrev'   => __( 'vs previous period', 'gather-grove-booking' ),
						'current'  => __( 'This range', 'gather-grove-booking' ),
						'previous' => __( 'Previous period', 'gather-grove-booking' ),
					],
				]
			);

			$site_url        = (string) get_bloginfo( 'url' );
			$wp_site_title   = (string) get_bloginfo( 'name' );
			$studio_name     = (string) SettingsManager::get( 'branding.studio_name', $wp_site_title );
			$studio_slug     = sanitize_title( '' !== $studio_name ? $studio_name : $wp_site_title );
			$studio_logo_id  = (int) SettingsManager::get( 'branding.studio_logo_id', 0 );
			$studio_logo_url = $studio_logo_id > 0 ? (string) wp_get_attachment_image_url( $studio_logo_id, 'medium' ) : '';
			$chart_primary   = (string) SettingsManager::get( 'branding.chart_primary_color', '' );
			$forest_color    = '' !== $chart_primary ? $chart_primary : '#254032';

			wp_localize_script(
				'gather-grove-reports-hero',
				'gatherGroveReportsHero',
				[
					'locale' => str_replace( '_', '-', determine_locale() ),
					'leafMarkUrl' => GATHER_GROVE_PLUGIN_URL . 'assets/admin/img/gg-leaf-mark.svg',
					'studio' => [
						'name'    => $studio_name,
						'slug'    => '' !== $studio_slug ? $studio_slug : 'studio',
						'url'     => $site_url,
						// Empty string when no logo configured. JS treats
						// '' as "no logo, fall back to studio name only."
						'logoUrl' => $studio_logo_url,
					],
					'brand' => [
						// Locked palette per the v1.1 Hero spec. The
						// `forest` line color is overridable per studio
						// via Branding → Chart primary color
						// (branding.chart_primary_color); the rest of the
						// palette stays fixed.
						'forest'    => $forest_color,
						'sage'      => '#8EB18C',
						'sand'      => '#C4A484',
						'cream'     => '#FEFAF7',
						'warmRed'   => '#A0524D',
						'mutedGray' => '#555555',
					],
					'i18n' => [
						'loading'      => __( 'Loading…', 'gather-grove-booking' ),
						'error'        => __( 'Could not load revenue series.', 'gather-grove-booking' ),
						'currentLabel' => __( 'Current period', 'gather-grove-booking' ),
						'priorLabel'   => __( 'Prior period', 'gather-grove-booking' ),
						/* translators: %s: named comparison period, e.g. "April", "Q1 2026", "2025" — already formatted by JS */
						/* translators: %s: the named comparison period, e.g. "April". */
						'vsNamed'      => __( 'vs %s', 'gather-grove-booking' ),
						'vsPrior'      => __( 'vs the previous period', 'gather-grove-booking' ),
						'best'         => __( 'Best', 'gather-grove-booking' ),
						'worst'        => __( 'Worst', 'gather-grove-booking' ),
						'noPriorData'  => __( 'no prior data', 'gather-grove-booking' ),
						'exportTitle'  => __( 'Revenue Trend', 'gather-grove-booking' ),
						'exportSuccess' => __( 'Revenue chart downloaded.', 'gather-grove-booking' ),
						'exportError'  => __( 'Unable to export — try refreshing the page.', 'gather-grove-booking' ),
						'exportFooterMark' => __( 'Generated by Gather Grove', 'gather-grove-booking' ),
						/* translators: 1: total revenue formatted, 2: upward/downward, 3: percent change */
						/* translators: 1: total revenue; 2: trend description; 3: change vs the prior period. */
						'a11ySummary'  => __( 'Revenue chart for selected range. Total: %1$s. Trend: %2$s. Change vs prior period: %3$s.', 'gather-grove-booking' ),
						/* translators: short month name for "Q1 2026"-style labels — quarter prefix */
						'quarterPrefix' => __( 'Q', 'gather-grove-booking' ),
						// v0.7.126 — rolling-window Hero: delta captions + legend.
						/* translators: %s: number of days in the window (30 or 90) */
						/* translators: %s: number of days in the comparison window. */
						'vsPrevDays'    => __( 'vs previous %s days', 'gather-grove-booking' ),
						'vsPrevYear'    => __( 'vs previous year', 'gather-grove-booking' ),
						'vsYearAgo'     => __( 'vs a year ago', 'gather-grove-booking' ),
						'legendCurrent' => __( 'This period', 'gather-grove-booking' ),
						/* translators: %s: number of days in the window (30 or 90) */
						/* translators: %s: number of days in the previous period. */
						'legendPrev'    => __( 'Previous %s days', 'gather-grove-booking' ),
						'legendPrevYear' => __( 'Previous year', 'gather-grove-booking' ),
						'legendYear'    => __( 'A year ago', 'gather-grove-booking' ),
						'noComparison'  => __( 'no comparison data', 'gather-grove-booking' ),
					],
				]
			);

			// Email export — also Reports-only. Part of
			
			// email-export.js asset is stripped from the free
			// WordPress.org build, so the enqueue is removed there via
			
			 
		}

		// Email settings preview — only on the Gather Grove Settings page.
		if ( false !== strpos( $hook, 'gg-booking-settings' ) ) {
			wp_enqueue_style( 'wp-color-picker' );
			wp_enqueue_script(
				'gather-grove-email-settings',
				GATHER_GROVE_PLUGIN_URL . 'assets/admin/js/email-settings.js',
				[ 'jquery', 'wp-color-picker' ],
				GATHER_GROVE_VERSION,
				true
			);

			wp_localize_script(
				'gather-grove-email-settings',
				'gatherGroveEmailSettings',
				[
					'ajaxUrl'          => admin_url( 'admin-ajax.php' ),
					'nonce'            => wp_create_nonce( 'gather_grove_email_preview' ),
					'defaultColors'    => EmailSettings::get_defaults(),
					'elementorGlobals' => EmailSettings::get_elementor_globals(),
					'palette'          => \GatherGrove\Booking\Utilities\ClassColorHelper::palette(),
					'i18n'             => [
						'updated'        => esc_html__( 'Updated', 'gather-grove-booking' ),
						'rendering'      => esc_html__( 'Rendering…', 'gather-grove-booking' ),
						'error'          => esc_html__( 'Preview failed to load.', 'gather-grove-booking' ),
						'confirmResetAll' => esc_html__( 'Reset every template back to its default subject and body? You will still need to click Save Settings to apply.', 'gather-grove-booking' ),
					],
				]
			);
		}

		// Studio closures — progress polling, day toggles, lift confirm.
		if ( false !== strpos( $hook, ClosuresPage::SLUG ) ) {
			wp_enqueue_script(
				'gather-grove-closures',
				GATHER_GROVE_PLUGIN_URL . 'assets/admin/js/closures.js',
				[],
				GATHER_GROVE_VERSION,
				true
			);
			wp_localize_script(
				'gather-grove-closures',
				'gatherGroveClosures',
				[
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'nonce'   => wp_create_nonce( ClosuresPage::NONCE_PROGRESS ),
					'i18n'    => [
						/* translators: 1: sessions done, 2: total sessions */
						'progress' => esc_html__( '%1$d of %2$d sessions cancelled', 'gather-grove-booking' ),
						'emailing' => esc_html__( 'All sessions cancelled — sending the emails…', 'gather-grove-booking' ),
					],
				]
			);
		}

		// Invoice admin — only on the Invoices page.
		if ( false !== strpos( $hook, 'gg-booking-invoices' ) ) {
			wp_enqueue_script(
				'gather-grove-invoice-admin',
				GATHER_GROVE_PLUGIN_URL . 'assets/admin/js/invoice-admin.js',
				[ 'jquery' ],
				GATHER_GROVE_VERSION,
				true
			);

			wp_localize_script(
				'gather-grove-invoice-admin',
				'gatherGroveInvoice',
				[
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'nonce'   => wp_create_nonce( 'gather_grove_invoice_action' ),
					'i18n'    => [
						'confirmSend' => esc_html__( 'Send this invoice email to the client?', 'gather-grove-booking' ),
						'confirmVoid' => esc_html__( 'Are you sure you want to void this invoice?', 'gather-grove-booking' ),
						'processing'  => esc_html__( 'Processing…', 'gather-grove-booking' ),
						'copied'      => esc_html__( 'Copied!', 'gather-grove-booking' ),
						'error'       => esc_html__( 'An error occurred. Please try again.', 'gather-grove-booking' ),
					],
				]
			);
		}

		wp_localize_script(
			'gather-grove-manual-booking',
			'gatherGroveManualBook',
			[
				'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
				'nonce'       => wp_create_nonce( 'gather_grove_manual_book' ),
				'restRoot'    => esc_url_raw( rest_url() ),
				'restNonce'   => wp_create_nonce( 'wp_rest' ),
				'allPackages' => $this->get_packages_for_manual_booking(),
				'i18n'        => [
					'errGeneric'        => esc_html__( 'Something went wrong. Please try again.', 'gather-grove-booking' ),
					'errSelectClient'   => esc_html__( 'Please select a client.', 'gather-grove-booking' ),
					'errSelectSession'  => esc_html__( 'Please select a session.', 'gather-grove-booking' ),
					'errSelectPackage'  => esc_html__( 'Please select a package.', 'gather-grove-booking' ),
					'processing'        => esc_html__( 'Booking…', 'gather-grove-booking' ),
					'bookClient'        => esc_html__( 'Book Client', 'gather-grove-booking' ),
					'noOwnedPackages'   => esc_html__( 'No owned packages valid for this class.', 'gather-grove-booking' ),
					'forSession'        => esc_html__( 'Session:', 'gather-grove-booking' ),
					'forClient'         => esc_html__( 'Client:', 'gather-grove-booking' ),
					'createInvoice'     => esc_html__( 'Create Invoice Instead', 'gather-grove-booking' ),
					'creatingInvoice'   => esc_html__( 'Creating…', 'gather-grove-booking' ),
					'invoiceCreated'    => esc_html__( 'Invoice created! Redirecting…', 'gather-grove-booking' ),
					'backToBooking'     => esc_html__( '← Back to Booking', 'gather-grove-booking' ),
					/* translators: %d: booking ID number. */
					'bookingNumber'     => esc_html__( 'Booking #%d.', 'gather-grove-booking' ),
					'bookingCreated'    => esc_html__( 'Booking created successfully.', 'gather-grove-booking' ),
					'enrollmentCreated' => esc_html__( 'Enrollment created.', 'gather-grove-booking' ),
					/* translators: %d: number of upcoming sessions in the course. */
					'upcomingSessions'  => esc_html__( '(%d upcoming sessions)', 'gather-grove-booking' ),
					'upcomingSession'   => esc_html__( '(1 upcoming session)', 'gather-grove-booking' ),
					'noUpcoming'        => esc_html__( '(no upcoming sessions)', 'gather-grove-booking' ),
					// The single amount field's label follows the payment choice.
					'amountLabels'      => [
						'invoice'                   => esc_html__( 'Amount Due ($)', 'gather-grove-booking' ),
						'invoice_entire_enrollment' => esc_html__( 'Amount Due for the Course ($)', 'gather-grove-booking' ),
						'balance'                   => esc_html__( 'Amount to Debit ($)', 'gather-grove-booking' ),
						'cash'                      => esc_html__( 'Amount Collected ($)', 'gather-grove-booking' ),
						'check'                     => esc_html__( 'Amount Collected ($)', 'gather-grove-booking' ),
						'admin_override'            => esc_html__( 'Amount Paid ($)', 'gather-grove-booking' ),
					],
				],
			]
		);
	}

	/**
	 * Filter callback for `admin_body_class`. Appends `gg-admin` whenever the
	 * current screen is a Gather Grove context — top-level menu, submenu
	 * page, OR a GG CPT edit/list screen (ggrove_class, ggrove_instructor, etc.).
	 *
	 * Used by the CSS chrome override sweep in `gather-grove-admin.css` to
	 * scope WP-admin overrides (.button-primary → GG primary, focus rings,
	 * list-table headers, etc.) to GG contexts only. WP-admin Posts /
	 * Comments / Users / other-plugin screens stay WP-default.
	 *
	 * @param string $classes Space-separated body classes assembled by WP.
	 * @return string         Same string with ` gg-admin` appended when applicable.
	 */
	public function add_admin_body_class( string $classes ): string {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return $classes;
		}

		// Top-level GG menu page or any submenu — screen id contains the
		// page slug prefix. Example matches: `toplevel_page_gg-booking-dashboard`,
		// `gather-grove-booking_page_gg-booking-bookings`.
		if ( false !== strpos( (string) ( $screen->id ?? '' ), 'gg-booking-' ) ) {
			return trim( $classes . ' gg-admin' );
		}

		// GG CPT edit / list screens — ggrove_class, ggrove_instructor, ggrove_location,
		// ggrove_room, ggrove_package, ggrove_waiver, ggrove_service, ggrove_invoice. Reuses the
		// same constant as enqueue_assets() so the surface stays in sync if a
		// new CPT is added.
		$post_type = (string) ( $screen->post_type ?? '' );
		if ( '' !== $post_type && in_array( $post_type, self::META_BOX_POST_TYPES, true ) ) {
			return trim( $classes . ' gg-admin' );
		}

		return $classes;
	}

	/**
	 * AJAX handler: creates (or links) a WordPress user account for an instructor.
	 *
	 * Assigns the gg_instructor role, sends a password-set email, and links the
	 * new user to the instructor post via gg_instructor_user_id meta.
	 */
	public function ajax_create_instructor_account(): void {
		if ( ! check_ajax_referer( 'gather_grove_save_instructor_meta', 'nonce', false ) ) {
			wp_send_json_error( [ 'message' => __( 'Security check failed.', 'gather-grove-booking' ) ], 403 );
		}

		// Instructor editor action — same bar as editing the instructor (rule 169).
		if ( ! current_user_can( Capabilities::MANAGE_CATALOG ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ], 403 );
		}

		$post_id = absint( $_POST['post_id'] ?? 0 );
		$email   = sanitize_email( wp_unslash( $_POST['email'] ?? '' ) );
		$name    = sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) );

		if ( $post_id <= 0 ) {
			wp_send_json_error( [ 'message' => __( 'Invalid post.', 'gather-grove-booking' ) ], 400 );
		}

		$result = $this->create_or_link_instructor_user( $email, $name, $post_id );

		if ( is_wp_error( $result ) ) {
			$status = (int) ( $result->get_error_data()['status'] ?? 500 );
			wp_send_json_error( [ 'message' => $result->get_error_message() ], $status );
		}

		wp_send_json_success( $result );
	}

	/**
	 * Deletes the WP user linked to an instructor CPT from the meta box.
	 *
	 * Per-user nonce ties the request to a specific user_id so a studio
	 * owner can't accidentally replay the action against a different
	 * user. Authored content is reassigned to the acting admin so no WP
	 * posts are destroyed as a side effect. The `deleted_user` hook in
	 * Plugin::boot_user_deletion_cleanup() handles the
	 * gg_instructor_user_id meta cleanup and the gg_clients.user_id
	 * null-out automatically — we don't touch either directly here.
	 */
	public function ajax_remove_instructor_account(): void {
		$user_id = absint( $_POST['user_id'] ?? 0 );

		if ( $user_id <= 0 ) {
			wp_send_json_error( [ 'message' => __( 'Security check failed.', 'gather-grove-booking' ) ], 400 );
		}

		// Per-user nonce action — the id must be read first to name the action,
		// but the nonce check stands alone and always halts on failure.
		if ( ! check_ajax_referer( 'gather_grove_remove_instructor_account_' . $user_id, 'nonce', false ) ) {
			wp_send_json_error( [ 'message' => __( 'Security check failed.', 'gather-grove-booking' ) ], 403 );
		}

		// Instructor editor action — same bar as editing the instructor (rule 169).
		if ( ! current_user_can( Capabilities::MANAGE_CATALOG ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ], 403 );
		}

		$user = get_userdata( $user_id );
		if ( ! $user ) {
			wp_send_json_error( [ 'message' => __( 'That account has already been removed.', 'gather-grove-booking' ) ], 404 );
		}

		// This endpoint removes INSTRUCTOR login accounts: the account must be
		// the one an instructor record points at, and it must exist for the
		// plugin's sake — every role on it a Gather Grove role. An account that
		// also holds a WordPress role (administrator, editor, author, …) keeps
		// its login; the WordPress Users screen is the only place such an
		// account can be deleted (wp.org Round 12).
		$linked = get_posts( [
			'post_type'   => \GatherGrove\Booking\PostTypes\InstructorPostType::POST_TYPE,
			'post_status' => 'any',
			'meta_key'    => 'gg_instructor_user_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- exact match on one instructor record.
			'meta_value'  => $user_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			'numberposts' => 1,
			'fields'      => 'ids',
		] );
		if ( empty( $linked ) ) {
			wp_send_json_error( [ 'message' => __( 'That account is not linked to an instructor record.', 'gather-grove-booking' ) ], 404 );
		}

		if ( ! \GatherGrove\Booking\Services\PluginAccounts::is_plugin_managed( $user ) ) {
			wp_send_json_error( [ 'message' => __( 'This account also has a WordPress role, so it cannot be removed from here. Use the WordPress Users screen if that is really what you want.', 'gather-grove-booking' ) ], 403 );
		}

		if ( ! function_exists( 'wp_delete_user' ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
		}
		$deleted = wp_delete_user( $user_id, get_current_user_id() );

		if ( ! $deleted ) {
			wp_send_json_error( [ 'message' => __( 'Failed to remove the account. Please try again from the Users screen.', 'gather-grove-booking' ) ], 500 );
		}

		\GatherGrove\Booking\Utilities\Logger::info( 'Instructor WP account removed via meta box', [
			'user_id'     => $user_id,
			'removed_by'  => get_current_user_id(),
		] );

		wp_send_json_success( [
			'message' => sprintf(
				/* translators: %s: email address of the removed account */
				__( 'Login account for %s was removed.', 'gather-grove-booking' ),
				$user->user_email
			),
		] );
	}

	/**
	 * AJAX handler: returns every published page so the starter-import card
	 * can populate its optional parent-page dropdown.
	 */
	public function ajax_get_pages_for_import(): void {
		check_ajax_referer( 'gather_grove_get_pages_for_import', 'nonce' );

		if ( ! current_user_can( 'gg_manage_settings' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ], 403 );
		}

		$pages = get_posts( [
			'post_type'      => 'page',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
		] );

		$out = array_map(
			static fn( \WP_Post $p ) => [
				'id'    => (int) $p->ID,
				'title' => html_entity_decode( get_the_title( $p->ID ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			],
			$pages
		);

		wp_send_json_success( [ 'pages' => $out ] );
	}

	/**
	 * AJAX handler: sends a test email to the current admin and reports back
	 * the real sender + the transport the message actually went out on
	 * (SMTP host vs. PHP mail()). Powers the System Status → Email
	 * Deliverability "Send Test Email" tool so studios can confirm their
	 * setup directly instead of trusting a heuristic.
	 */
	public function ajax_send_test_email(): void {
		check_ajax_referer( 'gather_grove_send_test_email', 'nonce' );

		if ( ! current_user_can( 'gg_manage_settings' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ], 403 );
		}

		$user = wp_get_current_user();
		$to   = $user instanceof \WP_User ? (string) $user->user_email : '';

		if ( '' === $to || ! is_email( $to ) ) {
			wp_send_json_error( [ 'message' => __( 'Your account has no valid email address to send the test to.', 'gather-grove-booking' ) ], 400 );
		}

		$studio  = (string) \GatherGrove\Booking\Admin\Settings\SettingsManager::get( 'branding.studio_name', (string) get_bloginfo( 'name' ) );
		$subject = sprintf(
			/* translators: %s: studio name */
			__( '%s — test email', 'gather-grove-booking' ),
			$studio
		);
		$body = __( "This is a test email from your Gather Grove Booking plugin.\n\nIf you received this, your studio can send email. Check that the sender name and address look right, and that this message landed in your inbox rather than spam.", 'gather-grove-booking' );

		// Capture the live PHPMailer transport just before send. WP core
		// attaches nothing to phpmailer_init by default, so anything we read
		// here reflects the real configuration (an SMTP plugin, etc.).
		$captured = [];
		$grab     = static function ( $phpmailer ) use ( &$captured ): void {
			$captured['mailer'] = (string) ( $phpmailer->Mailer ?? '' );
			$captured['host']   = (string) ( $phpmailer->Host ?? '' );
			$captured['from']   = (string) ( $phpmailer->From ?? '' );
			$captured['name']   = (string) ( $phpmailer->FromName ?? '' );
		};
		add_action( 'phpmailer_init', $grab, 9999 );
		$sent = wp_mail( $to, $subject, $body );
		remove_action( 'phpmailer_init', $grab, 9999 );

		if ( ! $sent ) {
			wp_send_json_error( [
				'message' => __( 'WordPress could not hand off the email. This usually means your server\'s mail function is disabled or your SMTP plugin settings are incorrect. Connecting an email-delivery service (SMTP) plugin will fix this.', 'gather-grove-booking' ),
			], 200 );
		}

		// Describe how it actually went out.
		$mailer = $captured['mailer'] ?? '';
		if ( 'smtp' === $mailer ) {
			$method = sprintf(
				/* translators: %s: SMTP host */
				__( 'over SMTP (%s)', 'gather-grove-booking' ),
				'' !== ( $captured['host'] ?? '' ) ? $captured['host'] : __( 'configured host', 'gather-grove-booking' )
			);
		} elseif ( 'mail' === $mailer || '' === $mailer ) {
			$method = __( 'with the server\'s built-in PHP mailer (no SMTP service) — this is the setup most likely to land in spam', 'gather-grove-booking' );
		} else {
			/* translators: %s: PHPMailer transport name (e.g. sendmail) */
			$method = sprintf( __( 'via %s', 'gather-grove-booking' ), $mailer );
		}

		$from_name = $captured['name'] ?? '';
		$from_addr = $captured['from'] ?? '';

		$message = sprintf(
			/* translators: 1: recipient email, 2: sender "Name <email>", 3: delivery-method phrase */
			__( 'Test email sent to %1$s. It was sent from %2$s, %3$s. Check your inbox (and spam folder) to confirm it arrived.', 'gather-grove-booking' ),
			$to,
			( '' !== $from_name ? $from_name . ' <' . $from_addr . '>' : $from_addr ),
			$method
		);

		wp_send_json_success( [ 'message' => $message ] );
	}

	/**
	 * AJAX handler: runs the one-click starter page + Theme Builder
	 * template import.
	 */
	public function ajax_import_starter_pages(): void {
		check_ajax_referer( 'gather_grove_import_starter_pages', 'nonce' );

		if ( ! current_user_can( 'gg_manage_settings' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ], 403 );
		}

		$parent_id = absint( $_POST['parent_id'] ?? 0 );

		// Validate that the parent, if supplied, is actually a published page.
		if ( $parent_id > 0 ) {
			$parent = get_post( $parent_id );
			if ( ! $parent || 'page' !== $parent->post_type || 'publish' !== $parent->post_status ) {
				$parent_id = 0;
			}
		}

		// Opt-in Home / front page (P10). Default off — the studio ticks the
		// importer checkbox to include it.
		$create_home = isset( $_POST['create_home'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['create_home'] ) );

		$result = StarterPageImporter::import( $parent_id, $create_home );

		wp_send_json_success( $result );
	}

	/**
	 * Creates (or silently links) a WP user for an instructor CPT post.
	 *
	 * Shared by the instructor meta box "Create Login Account" button and
	 * the class quick-add modal. When $post_id > 0, also writes
	 * gg_instructor_user_id meta so the CPT is linked to the resulting user.
	 *
	 * Splits $name on first space into WP user first_name / last_name so the
	 * user record is usable in other contexts (password reset email, admin
	 * Users list, etc.) — see rule-less-plan option A in the QA discussion.
	 *
	 * @param string $email   Contact email. Validated here — callers may pass raw.
	 * @param string $name    Optional. Full display name (e.g. "Jane Smith").
	 * @param int    $post_id Optional. ggrove_instructor post ID to link. 0 = no link.
	 * @return array{user_id:int,display_name:string,login:string,existing:bool,message:string}|\WP_Error
	 */
	private function create_or_link_instructor_user( string $email, string $name = '', int $post_id = 0 ) {
		if ( empty( $email ) || ! is_email( $email ) ) {
			return new \WP_Error(
				'gg_invalid_email',
				__( 'A valid email address is required to create a login account.', 'gather-grove-booking' ),
				[ 'status' => 400 ]
			);
		}

		// Silent link: reuse the WP user if one already exists for this email.
		$existing_user = get_user_by( 'email', $email );
		if ( $existing_user ) {
			if ( ! in_array( 'gg_instructor', (array) $existing_user->roles, true ) ) {
				$existing_user->add_role( 'gg_instructor' );
			}
			if ( $post_id > 0 ) {
				update_post_meta( $post_id, 'gg_instructor_user_id', $existing_user->ID );
			}
			return [
				'user_id'      => (int) $existing_user->ID,
				'display_name' => (string) $existing_user->display_name,
				'login'        => (string) $existing_user->user_login,
				'existing'     => true,
				'message'      => sprintf(
					/* translators: %s: user login */
					__( 'Existing account "%s" linked to this instructor.', 'gather-grove-booking' ),
					$existing_user->user_login
				),
			];
		}

		// Use the full email as the username (matches client creation in
		// PackagesController::get_or_create_client_by_email). Keeps the
		// credential consistent with what studios hand out — they can log in
		// with their email. The username_exists loop remains as a safety net
		// for edge cases where an account exists but email lookup above
		// didn't catch it (e.g., username collision without email match).
		$base_username = sanitize_user( $email, true );
		if ( empty( $base_username ) ) {
			$base_username = 'instructor';
		}
		$username = $base_username;
		$suffix   = 1;
		while ( username_exists( $username ) ) {
			$username = $base_username . '-' . $suffix;
			$suffix++;
		}

		$password = wp_generate_password( 16, true, false );
		$user_id  = wp_create_user( $username, $password, $email );

		if ( is_wp_error( $user_id ) ) {
			return new \WP_Error(
				'gg_create_user_failed',
				$user_id->get_error_message(),
				[ 'status' => 500 ]
			);
		}

		// Heuristic split: "Jane Smith" → first="Jane", last="Smith".
		// "Jane" → first="Jane", last="". Multi-word surnames stay intact
		// as the last-name portion ("Mary Jane Watson" → first="Mary", last="Jane Watson").
		$first_name = '';
		$last_name  = '';
		if ( '' !== $name ) {
			$space_pos = strpos( $name, ' ' );
			if ( false === $space_pos ) {
				$first_name = $name;
			} else {
				$first_name = substr( $name, 0, $space_pos );
				$last_name  = trim( substr( $name, $space_pos + 1 ) );
			}
		}

		wp_update_user( [
			'ID'           => $user_id,
			'display_name' => $name ?: $username,
			'first_name'   => $first_name,
			'last_name'    => $last_name,
		] );

		$user = new \WP_User( $user_id );
		$user->set_role( 'gg_instructor' );

		// Issue our own one-time setup token + welcome email so the
		// instructor can pick BOTH username and password (WP's default
		// password-set link only covers password). InstructorSetupService
		// owns the token lifecycle.
		\GatherGrove\Booking\Services\InstructorSetupService::mark_pending( $user_id );
		\GatherGrove\Booking\Services\InstructorSetupService::send_welcome_email( $user_id );

		if ( $post_id > 0 ) {
			update_post_meta( $post_id, 'gg_instructor_user_id', $user_id );
		}

		\GatherGrove\Booking\Utilities\Logger::info( 'Created instructor WP account', [
			'post_id' => $post_id,
			'user_id' => $user_id,
			'email'   => $email,
		] );

		return [
			'user_id'      => (int) $user_id,
			'display_name' => (string) get_userdata( $user_id )->display_name,
			'login'        => (string) $username,
			'existing'     => false,
			'message'      => sprintf(
				/* translators: %s: email address */
				__( 'Account created and password-set email sent to %s.', 'gather-grove-booking' ),
				$email
			),
		];
	}

	/**
	 * Returns a flat list of every published ggrove_package — used to populate the
	 * "Assign Comp Package" dropdown in the manual booking modal.
	 *
	 * @return array<int, array{id:int,title:string}>
	 */
	private function get_packages_for_manual_booking(): array {
		// The comp-package dropdown only exists where packages do. Without
		// them the list is empty — even when a site still holds package
		// posts from an earlier install, which is why the query itself sits
		// inside the guard.
		$out = [];
		
		return $out;
	}
}
