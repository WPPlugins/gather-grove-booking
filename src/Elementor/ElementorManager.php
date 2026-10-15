<?php
/**
 * Elementor integration manager.
 *
 * Registers the 'gather-grove-booking' widget category, all widgets and dynamic
 * tags, and conditionally enqueues frontend assets when our widgets are
 * actually present on the page. Only boots after Elementor's
 * 'elementor/loaded' action.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Core\REST\Nonce;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Elementor\DynamicTags\ClassCapacityTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassColorTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassImageTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassDescriptionTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassDurationTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassInstructorTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassInstructorPhotoTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassInstructorUrlTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassInstructorSpecialtiesTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassTeamTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassNextSessionTeamTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassLocationTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassNextSessionTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassPriceTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassTitleTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassUrlTag;
use GatherGrove\Booking\Elementor\DynamicTags\InstructorBioTag;
use GatherGrove\Booking\Elementor\DynamicTags\InstructorNameTag;
use GatherGrove\Booking\Elementor\DynamicTags\InstructorPhotoUrlTag;
use GatherGrove\Booking\Elementor\DynamicTags\InstructorSpecialtiesTag;
use GatherGrove\Booking\Elementor\DynamicTags\InstructorUrlTag;
use GatherGrove\Booking\Elementor\DynamicTags\InstructorEmailTag;
use GatherGrove\Booking\Elementor\DynamicTags\InstructorPhoneTag;
use GatherGrove\Booking\Elementor\DynamicTags\InstructorUpcomingSessionCountTag;
use GatherGrove\Booking\Elementor\DynamicTags\InstructorNextSessionDateTag;
use GatherGrove\Booking\Elementor\DynamicTags\InstructorNextSessionClassTag;
use GatherGrove\Booking\Elementor\DynamicTags\LocationAddressTag;
use GatherGrove\Booking\Elementor\DynamicTags\LocationDescriptionTag;
use GatherGrove\Booking\Elementor\DynamicTags\LocationImageUrlTag;
use GatherGrove\Booking\Elementor\DynamicTags\LocationNameTag;
use GatherGrove\Booking\Elementor\DynamicTags\LocationPhoneTag;
use GatherGrove\Booking\Elementor\DynamicTags\LocationUrlTag;
use GatherGrove\Booking\Elementor\DynamicTags\PackageDescriptionTag;
use GatherGrove\Booking\Elementor\DynamicTags\PackageImageTag;
use GatherGrove\Booking\Elementor\DynamicTags\PackagePriceTag;
use GatherGrove\Booking\Elementor\DynamicTags\PackageSessionCountTag;
use GatherGrove\Booking\Elementor\DynamicTags\PackageTitleTag;
use GatherGrove\Booking\Elementor\DynamicTags\PackageTypeTag;
use GatherGrove\Booking\Elementor\DynamicTags\PackageValidityTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassNextSessionDateTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassNextSessionTimeTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassNextSessionBookingUrlTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassNextSessionInstructorTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassNextSessionLocationTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassNextSessionStatusTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassRemainingSpotsTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassIsFullTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassWaitlistCountTag;
use GatherGrove\Booking\Elementor\DynamicTags\SiteNextUpcomingSessionTag;
use GatherGrove\Booking\Elementor\DynamicTags\SiteNextUpcomingSessionDateTag;
use GatherGrove\Booking\Elementor\DynamicTags\SiteNextUpcomingSessionTimeTag;
use GatherGrove\Booking\Elementor\DynamicTags\SiteTodaySessionCountTag;
use GatherGrove\Booking\Elementor\DynamicTags\PackageSessionsRemainingTag;
use GatherGrove\Booking\Elementor\DynamicTags\PackageIsOwnedTag;
// Stage 3 — Class Media + dynamic tag sweep (v0.7.34).
use GatherGrove\Booking\Elementor\DynamicTags\ClassFlyerTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassGalleryTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassStatusTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassModeTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassTypeNameTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassAgeNameTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassLevelNameTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassCategoryNameTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassCourseStartTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassCourseTotalSessionsTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassCourseSessionsRemainingTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassIsBookedByViewerTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassViewerNextBookingDateTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassViewerLastAttendedTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassViewerHasMembershipTag;
use GatherGrove\Booking\Elementor\DynamicTags\SiteStudioNameTag;
use GatherGrove\Booking\Elementor\DynamicTags\SiteStudioLogoTag;
use GatherGrove\Booking\Elementor\DynamicTags\LocationDirectionsUrlTag;
use GatherGrove\Booking\Elementor\DynamicTags\LocationMapEmbedUrlTag;
use GatherGrove\Booking\Elementor\DynamicTags\PackagePricePerSessionTag;
use GatherGrove\Booking\Elementor\DynamicTags\PackageIsMembershipTag;
use GatherGrove\Booking\Elementor\DynamicTags\PackageBillingCycleTag;
// Rooms Stage 3 (v0.7.37).
use GatherGrove\Booking\Elementor\DynamicTags\ClassRoomNameTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassRoomDescriptionTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassRoomPhotoTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassNextSessionRoomTag;
// Appointments arc Stage 3.E (v0.7.51) — ggrove_service tags.
use GatherGrove\Booking\Elementor\DynamicTags\ServiceNameTag;
use GatherGrove\Booking\Elementor\DynamicTags\ServiceDescriptionTag;
use GatherGrove\Booking\Elementor\DynamicTags\ServicePriceTag;
use GatherGrove\Booking\Elementor\DynamicTags\ServiceDurationTag;
use GatherGrove\Booking\Elementor\DynamicTags\ServiceDepositTag;
use GatherGrove\Booking\Elementor\DynamicTags\ServiceInstructorTag;
use GatherGrove\Booking\Elementor\DynamicTags\ServiceLocationTag;
use GatherGrove\Booking\Elementor\DynamicTags\ServiceRoomTag;
use GatherGrove\Booking\Elementor\DynamicTags\ServiceImageTag;
use GatherGrove\Booking\Elementor\DynamicTags\ServiceUrlTag;
use GatherGrove\Booking\Elementor\DynamicTags\ServiceBookingUrlTag;
use GatherGrove\Booking\Elementor\DynamicTags\ServiceCancellationPolicyTag;
use GatherGrove\Booking\Elementor\DynamicTags\ServiceNextAvailableSlotTag;
use GatherGrove\Booking\Elementor\DynamicTags\ServiceNextAvailableSlotDateTag;
use GatherGrove\Booking\Elementor\DynamicTags\ServiceNextAvailableSlotTimeTag;
use GatherGrove\Booking\Elementor\DynamicTags\RoomNameTag;
use GatherGrove\Booking\Elementor\DynamicTags\RoomDescriptionTag;
use GatherGrove\Booking\Elementor\DynamicTags\RoomPhotoTag;
use GatherGrove\Booking\Elementor\DynamicTags\RoomCapacityTag;
use GatherGrove\Booking\Elementor\DynamicTags\RoomEquipmentTag;
use GatherGrove\Booking\Elementor\DynamicTags\RoomLocationTag;
use GatherGrove\Booking\Elementor\DynamicTags\RoomLocationUrlTag;
use GatherGrove\Booking\Elementor\DynamicTags\RoomUrlTag;
use GatherGrove\Booking\Elementor\DynamicTags\LocationStreetTag;
use GatherGrove\Booking\Elementor\DynamicTags\LocationCityTag;
use GatherGrove\Booking\Elementor\DynamicTags\LocationStateTag;
use GatherGrove\Booking\Elementor\DynamicTags\LocationZipTag;
use GatherGrove\Booking\Elementor\DynamicTags\LocationCountryTag;
use GatherGrove\Booking\Elementor\DynamicTags\LocationIsVirtualTag;
use GatherGrove\Booking\Elementor\DynamicTags\LocationVirtualUrlTag;
use GatherGrove\Booking\Elementor\DynamicTags\ClassIsVirtualTag;
use GatherGrove\Booking\Elementor\DynamicTags\PackageMonthlyAllowanceTag;
use GatherGrove\Booking\Elementor\DynamicTags\SiteScheduleUrlTag;
use GatherGrove\Booking\Elementor\DynamicTags\SiteBookUrlTag;
use GatherGrove\Booking\Elementor\DynamicTags\SiteMembershipsUrlTag;
use GatherGrove\Booking\Elementor\DynamicTags\SiteAppointmentsUrlTag;
use GatherGrove\Booking\Elementor\DynamicTags\SiteMyAccountUrlTag;
use GatherGrove\Booking\Elementor\DynamicTags\SiteLoginUrlTag;
use GatherGrove\Booking\Elementor\Widgets\AppointmentBookingWidget;
use GatherGrove\Booking\Elementor\Widgets\BookingFormWidget;
use GatherGrove\Booking\Elementor\Widgets\BookNowButtonWidget;
use GatherGrove\Booking\Elementor\Widgets\ClassCardWidget;
use GatherGrove\Booking\Elementor\Widgets\ClientDashboardWidget;
use GatherGrove\Booking\Elementor\Widgets\InstructorProfileWidget;
use GatherGrove\Booking\Elementor\Widgets\PackageShopWidget;
use GatherGrove\Booking\Elementor\Widgets\GiftCardPurchaseWidget;
use GatherGrove\Booking\Elementor\Widgets\ServicesShowcaseWidget;
use GatherGrove\Booking\Elementor\Widgets\ScheduleWidget;
use GatherGrove\Booking\Elementor\Widgets\DiscoveryWidget;
use GatherGrove\Booking\Elementor\Widgets\InstructorDashboardWidget;
use GatherGrove\Booking\Elementor\Widgets\LoginWidget;
use GatherGrove\Booking\Elementor\Widgets\PasswordResetWidget;
use GatherGrove\Booking\Elementor\Widgets\SessionsListWidget;

final class ElementorManager {

	/**
	 * current_document_has_booking_widget() memo (null = not yet asked).
	 */
	private ?bool $document_has_booking_widget = null;

	/** Handle for the canonical design-tokens stylesheet (assets/css/tokens/tokens.css). */
	public const TOKENS_HANDLE = 'gg-booking-tokens';

	/**
	 * The oldest Elementor this integration can run on.
	 *
	 * 3.5.0 introduced `elementor/widgets/register` and
	 * `elementor/dynamic_tags/register` — the hooks every widget and tag below
	 * registers through. On anything older those hooks never fire, so the
	 * widgets silently do not exist. That is the whole reason for a floor:
	 * below it the integration does not boot and the Elementor-required notice
	 * says "update" instead of "install". "Not tested" is a different thing and
	 * is what the `Elementor tested up to:` plugin header is for — raise this
	 * only when a widget starts needing a newer API.
	 */
	public const MIN_ELEMENTOR_VERSION = '3.5.0';

	/**
	 * Whether the given Elementor version meets {@see MIN_ELEMENTOR_VERSION}.
	 *
	 * Pure so it is unit-testable without Elementor; pass ELEMENTOR_VERSION.
	 * Pre-release suffixes compare as PHP's version_compare does, so
	 * 3.5.0-beta1 is below the floor and 4.4.0-beta1 is above it.
	 */
	public static function supports_version( string $installed ): bool {
		return version_compare( $installed, self::MIN_ELEMENTOR_VERSION, '>=' );
	}

	/**
	 * The loaded Elementor's version, or null when nothing declares one.
	 *
	 * Real Elementor has defined ELEMENTOR_VERSION since 1.0. The integration
	 * suite's stubs fire `elementor/loaded` without it.
	 */
	public static function installed_version(): ?string {
		return defined( 'ELEMENTOR_VERSION' ) ? (string) ELEMENTOR_VERSION : null;
	}

	/**
	 * Whether the loaded Elementor meets the floor.
	 *
	 * With no version to compare (the stubbed test host), the answer is yes:
	 * the floor exists to refuse a KNOWN-old Elementor, never to second-guess
	 * the `elementor/loaded` action the rest of the plugin trusts.
	 */
	public static function installed_version_is_supported(): bool {
		$installed = self::installed_version();
		return null === $installed || self::supports_version( $installed );
	}

	/**
	 * Registers Elementor hooks. Called from Plugin after 'elementor/loaded'.
	 */
	public function init(): void {
		if ( ! did_action( 'elementor/loaded' ) ) {
			return;
		}

		// Below the floor the register hooks do not exist; registering nothing
		// is honest, and ElementorRequiredNotice tells the admin to update.
		if ( ! self::installed_version_is_supported() ) {
			return;
		}

		// ⚠ This hook was missing until 1.128.0. register_categories() existed,
		// complete with title and icon, but nothing ever called it — so the
		// 'gather-grove-booking' category every widget below declares was never
		// registered, and Elementor's panel only renders sections for
		// REGISTERED categories. All 15 Booking widgets were therefore absent
		// from the widget list and reachable only by typing a search term.
		// Measured in the editor on Elementor 4.0.9: 15 panel sections, none of
		// them Booking's. Communities, Courses and Forms all hook this; Booking
		// was the only one that did not.
		add_action( 'elementor/elements/categories_registered', [ $this, 'register_categories' ] );
		add_action( 'elementor/widgets/register',                [ $this, 'register_widgets' ] );
		add_action( 'elementor/dynamic_tags/register',           [ $this, 'register_dynamic_tags' ] );
		add_action( 'elementor/frontend/after_register_scripts', [ $this, 'register_scripts' ] );
		add_action( 'elementor/frontend/after_register_styles',  [ $this, 'register_styles' ] );
		add_action( 'elementor/frontend/after_enqueue_styles',   [ $this, 'enqueue_styles' ] );
		add_action( 'elementor/frontend/after_enqueue_scripts',  [ $this, 'enqueue_scripts' ] );
		add_action( 'elementor/theme/register_conditions',       [ $this, 'register_conditions' ] );

		// Calendar editor WYSIWYG: load the calendar assets eagerly into
		// the Elementor editor preview iframe so ScheduleWidget can boot the REAL
		// FullCalendar there (true WYSIWYG). Preview-only — the live page keeps
		// enqueuing per-widget. Fires only inside the editor preview.
		add_action( 'elementor/preview/enqueue_scripts',         [ $this, 'enqueue_preview_scripts' ] );

		// Invalidate ScheduleWidget transient cache whenever a booking lands,
		// and ONCE per generation run — not per generated session, which was
		// four range-DELETEs on wp_options for every row a nightly run inserted.
		add_action( 'gather_grove_booking_confirmed', [ ScheduleWidget::class, 'invalidate_cache' ] );
		add_action( 'gather_grove_booking_cancelled', [ ScheduleWidget::class, 'invalidate_cache' ] );
		add_action( 'gather_grove_sessions_generated', [ ScheduleWidget::class, 'invalidate_cache' ] );
	}

	/**
	 * Adds the 'gather-grove-booking' widget category to the Elementor panel.
	 *
	 * @param \Elementor\Elements_Manager $elements_manager
	 */
	public function register_categories( \Elementor\Elements_Manager $elements_manager ): void {
		$elements_manager->add_category(
			'gather-grove-booking',
			[
				'title' => esc_html__( 'Gather Grove Booking', 'gather-grove-booking' ),
				'icon'  => 'eicon-calendar',
			]
		);
	}

	/**
	 * Registers all Gather Grove widgets.
	 *
	 * @param \Elementor\Widgets_Manager $widgets_manager
	 */
	public function register_widgets( \Elementor\Widgets_Manager $widgets_manager ): void {
		$widgets_manager->register( new ScheduleWidget() );
		$widgets_manager->register( new DiscoveryWidget() );
		$widgets_manager->register( new BookingFormWidget() );
		$widgets_manager->register( new AppointmentBookingWidget() );
		$widgets_manager->register( new ServicesShowcaseWidget() );
		$widgets_manager->register( new ClientDashboardWidget() );
		$widgets_manager->register( new ClassCardWidget() );
		$widgets_manager->register( new InstructorProfileWidget() );
		$widgets_manager->register( new SessionsListWidget() );
		
		// from the free WordPress.org build.
		
		
		// free build (selling is gated); redemption ships ungated elsewhere.
		
		
		
		$widgets_manager->register( new BookNowButtonWidget() );
		$widgets_manager->register( new InstructorDashboardWidget() );
		$widgets_manager->register( new LoginWidget() );
		$widgets_manager->register( new PasswordResetWidget() );
	}

	/**
	 * Registers all Gather Grove dynamic tags.
	 *
	 * @param \Elementor\Core\DynamicTags\Manager $dynamic_tags_manager
	 */
	public function register_dynamic_tags( \Elementor\Core\DynamicTags\Manager $dynamic_tags_manager ): void {
		$dynamic_tags_manager->register_group(
			'gather-grove-booking',
			[ 'title' => esc_html__( 'Gather Grove Booking', 'gather-grove-booking' ) ]
		);

		$dynamic_tags_manager->register( new ClassTitleTag() );
		$dynamic_tags_manager->register( new ClassPriceTag() );
		$dynamic_tags_manager->register( new ClassDescriptionTag() );
		$dynamic_tags_manager->register( new ClassCapacityTag() );
		$dynamic_tags_manager->register( new InstructorNameTag() );
		$dynamic_tags_manager->register( new ClassInstructorTag() );
		$dynamic_tags_manager->register( new ClassInstructorPhotoTag() );
		$dynamic_tags_manager->register( new ClassInstructorUrlTag() );
		$dynamic_tags_manager->register( new ClassInstructorSpecialtiesTag() );
		$dynamic_tags_manager->register( new ClassTeamTag() );
		$dynamic_tags_manager->register( new ClassLocationTag() );
		$dynamic_tags_manager->register( new ClassNextSessionTag() );
		$dynamic_tags_manager->register( new ClassDurationTag() );
		$dynamic_tags_manager->register( new ClassColorTag() );
		$dynamic_tags_manager->register( new ClassImageTag() );
		$dynamic_tags_manager->register( new ClassUrlTag() );
		$dynamic_tags_manager->register( new InstructorBioTag() );
		$dynamic_tags_manager->register( new InstructorPhotoUrlTag() );
		$dynamic_tags_manager->register( new InstructorSpecialtiesTag() );
		$dynamic_tags_manager->register( new InstructorUrlTag() );
		$dynamic_tags_manager->register( new InstructorEmailTag() );
		$dynamic_tags_manager->register( new InstructorPhoneTag() );
		$dynamic_tags_manager->register( new InstructorUpcomingSessionCountTag() );
		$dynamic_tags_manager->register( new InstructorNextSessionDateTag() );
		$dynamic_tags_manager->register( new InstructorNextSessionClassTag() );
		$dynamic_tags_manager->register( new LocationNameTag() );
		$dynamic_tags_manager->register( new LocationDescriptionTag() );
		$dynamic_tags_manager->register( new LocationImageUrlTag() );
		$dynamic_tags_manager->register( new LocationAddressTag() );
		$dynamic_tags_manager->register( new LocationPhoneTag() );
		$dynamic_tags_manager->register( new LocationUrlTag() );
		
		// stripped from the free WordPress.org build (there is no ggrove_package
		// CPT there), so their registration is guarded.
		

		// Class — next session detail tags.
		$dynamic_tags_manager->register( new ClassNextSessionDateTag() );
		$dynamic_tags_manager->register( new ClassNextSessionTimeTag() );
		$dynamic_tags_manager->register( new ClassNextSessionBookingUrlTag() );
		$dynamic_tags_manager->register( new ClassNextSessionInstructorTag() );
		$dynamic_tags_manager->register( new ClassNextSessionTeamTag() );
		$dynamic_tags_manager->register( new ClassNextSessionLocationTag() );
		$dynamic_tags_manager->register( new ClassNextSessionStatusTag() );
		$dynamic_tags_manager->register( new ClassRemainingSpotsTag() );
		$dynamic_tags_manager->register( new ClassIsFullTag() );
		$dynamic_tags_manager->register( new ClassWaitlistCountTag() );

		// Site-wide tags.
		$dynamic_tags_manager->register( new SiteNextUpcomingSessionTag() );
		$dynamic_tags_manager->register( new SiteNextUpcomingSessionDateTag() );
		$dynamic_tags_manager->register( new SiteNextUpcomingSessionTimeTag() );
		$dynamic_tags_manager->register( new SiteTodaySessionCountTag() );

		
		// stripped from the free WordPress.org build.
		

		// -------------------------------------------------------------
		// Stage 3 (v0.7.34) — dynamic tag sweep.
		// -------------------------------------------------------------

		// Class — image source variants (rule 119, rule 121).
		$dynamic_tags_manager->register( new ClassFlyerTag() );
		$dynamic_tags_manager->register( new ClassGalleryTag() );

		// Class — data tags.
		$dynamic_tags_manager->register( new ClassStatusTag() );
		$dynamic_tags_manager->register( new ClassModeTag() );
		$dynamic_tags_manager->register( new ClassTypeNameTag() );
		$dynamic_tags_manager->register( new ClassLevelNameTag() );
		$dynamic_tags_manager->register( new ClassAgeNameTag() );
		$dynamic_tags_manager->register( new ClassCategoryNameTag() );

		// Class — enrollment-specific tags (return empty for drop-in).
		$dynamic_tags_manager->register( new ClassCourseStartTag() );
		$dynamic_tags_manager->register( new ClassCourseTotalSessionsTag() );
		$dynamic_tags_manager->register( new ClassCourseSessionsRemainingTag() );

		// Class — viewer-aware tags (rule 120: short-circuit on !is_user_logged_in()).
		$dynamic_tags_manager->register( new ClassIsBookedByViewerTag() );
		$dynamic_tags_manager->register( new ClassViewerNextBookingDateTag() );
		$dynamic_tags_manager->register( new ClassViewerLastAttendedTag() );
		
		

		// Site — studio identity tags.
		$dynamic_tags_manager->register( new SiteStudioNameTag() );
		$dynamic_tags_manager->register( new SiteStudioLogoTag() );

		// Location — map tags.
		$dynamic_tags_manager->register( new LocationDirectionsUrlTag() );
		$dynamic_tags_manager->register( new LocationMapEmbedUrlTag() );

		
		// stripped from the free WordPress.org build.
		

		// -------------------------------------------------------------
		// Rooms Stage 3 (v0.7.37) — room dynamic tags.
		// -------------------------------------------------------------
		$dynamic_tags_manager->register( new ClassRoomNameTag() );
		$dynamic_tags_manager->register( new ClassRoomDescriptionTag() );
		$dynamic_tags_manager->register( new ClassRoomPhotoTag() );
		$dynamic_tags_manager->register( new ClassNextSessionRoomTag() );

		// Appointments arc Stage 3.E (v0.7.51) — ggrove_service tags. Studios
		// drop these into Theme Builder templates for the ggrove_service single
		// page or anywhere they want to render service info.
		$dynamic_tags_manager->register( new ServiceNameTag() );
		$dynamic_tags_manager->register( new ServiceDescriptionTag() );
		$dynamic_tags_manager->register( new ServicePriceTag() );
		$dynamic_tags_manager->register( new ServiceDurationTag() );
		$dynamic_tags_manager->register( new ServiceDepositTag() );
		$dynamic_tags_manager->register( new ServiceInstructorTag() );
		$dynamic_tags_manager->register( new ServiceLocationTag() );
		$dynamic_tags_manager->register( new ServiceRoomTag() );
		$dynamic_tags_manager->register( new ServiceImageTag() );

		// Dynamic-tag completeness pass (v1.1.69) — Starter Pages & Templates
		// arc. Fills the Service/Location coverage gaps, adds the missing
		// ggrove_room family + the appointment "next available slot" trio, and a
		// set of site page-URL tags so template/custom-page CTAs link to the
		// canonical functional pages without hardcoded paths.
		$dynamic_tags_manager->register( new ServiceUrlTag() );
		$dynamic_tags_manager->register( new ServiceBookingUrlTag() );
		$dynamic_tags_manager->register( new ServiceCancellationPolicyTag() );
		$dynamic_tags_manager->register( new ServiceNextAvailableSlotTag() );
		$dynamic_tags_manager->register( new ServiceNextAvailableSlotDateTag() );
		$dynamic_tags_manager->register( new ServiceNextAvailableSlotTimeTag() );

		$dynamic_tags_manager->register( new RoomNameTag() );
		$dynamic_tags_manager->register( new RoomDescriptionTag() );
		$dynamic_tags_manager->register( new RoomPhotoTag() );
		$dynamic_tags_manager->register( new RoomCapacityTag() );
		$dynamic_tags_manager->register( new RoomEquipmentTag() );
		$dynamic_tags_manager->register( new RoomLocationTag() );
		$dynamic_tags_manager->register( new RoomLocationUrlTag() );
		$dynamic_tags_manager->register( new RoomUrlTag() );

		$dynamic_tags_manager->register( new LocationStreetTag() );
		$dynamic_tags_manager->register( new LocationCityTag() );
		$dynamic_tags_manager->register( new LocationStateTag() );
		$dynamic_tags_manager->register( new LocationZipTag() );
		$dynamic_tags_manager->register( new LocationCountryTag() );
		$dynamic_tags_manager->register( new LocationIsVirtualTag() );
		$dynamic_tags_manager->register( new LocationVirtualUrlTag() );

		$dynamic_tags_manager->register( new ClassIsVirtualTag() );

		
		

		$dynamic_tags_manager->register( new SiteScheduleUrlTag() );
		$dynamic_tags_manager->register( new SiteBookUrlTag() );
		$dynamic_tags_manager->register( new SiteMembershipsUrlTag() );
		$dynamic_tags_manager->register( new SiteAppointmentsUrlTag() );
		$dynamic_tags_manager->register( new SiteMyAccountUrlTag() );
		$dynamic_tags_manager->register( new SiteLoginUrlTag() );
	}

	/**
	 * Forces Elementor Pro to recognise our custom post types as Theme
	 * Builder conditions.
	 *
	 * ggrove_class + ggrove_instructor are auto-discovered. ggrove_location (since
	 * pre-rename) and ggrove_service (Stage 3.E) need explicit registration
	 * because EP only auto-picks-up types with `public => true` AND
	 * `_builtin => false` AND a few other conditions we don't meet
	 * universally. We extend the internal Post_Type condition class if
	 * available, falling back to the post_types filter if the class has
	 * been renamed or removed in a future Elementor Pro version.
	 *
	 * @param \ElementorPro\Modules\ThemeBuilder\Conditions\Conditions_Manager $conditions_manager
	 */
	public function register_conditions( $conditions_manager ): void {
		$post_types = [ 'ggrove_location', 'ggrove_service' ];

		$class_name = '\\ElementorPro\\Modules\\ThemeBuilder\\Conditions\\Post_Type';

		if ( class_exists( $class_name ) ) {
			$registered_any = false;

			foreach ( $post_types as $post_type ) {
				try {
					$conditions_manager->get_condition( 'general' );

					$condition = new class( $post_type ) extends \ElementorPro\Modules\ThemeBuilder\Conditions\Post_Type {

						private string $pt;

						public function __construct( string $pt ) {
							$this->pt = $pt;
							parent::__construct();
						}

						public function get_name(): string {
							return $this->pt;
						}

						protected function get_post_type(): string {
							return $this->pt;
						}
					};

					$conditions_manager->register( $condition );
					$registered_any = true;
				} catch ( \Throwable $e ) {
					// One type failed — keep trying the rest, then fall back.
				}
			}

			if ( $registered_any ) {
				return;
			}
		}

		// Approach 2: Use the post_types filter (works across all EP versions).
		add_filter(
			'elementor_pro/theme_builder/conditions/post_types',
			function ( array $existing ) use ( $post_types ): array {
				foreach ( $post_types as $pt ) {
					$existing[] = $pt;
				}
				return $existing;
			}
		);
	}

	// ---------------------------------------------------------------------------
	// Asset registration & enqueueing
	// ---------------------------------------------------------------------------

	/**
	 * Registers (but does not enqueue) Gather Grove frontend scripts so that
	 * widgets can declare them via get_script_depends().
	 */
	public function register_scripts(): void {
		wp_register_script( 'stripe-js', 'https://js.stripe.com/v3/', [], null, true );

		// Generic modal host (Modal Arc, Phase 3a). A dependency of the core
		// booking script so window.GGModal is available wherever booking /
		// schedule / appointment JS runs.
		wp_register_script(
			'gather-grove-modal',
			GATHER_GROVE_PLUGIN_URL . 'assets/js/gg-modal.js',
			[ Nonce::HANDLE ],
			GATHER_GROVE_VERSION,
			true
		);

		// Inline form-waiver step (#308): window.GGWaiverFormStep, shared by
		// the class flow, the appointment widget and the portal's Review &
		// Sign modal. Small, config-free; rides along with the core script.
		wp_register_script(
			'gather-grove-waiver-form',
			GATHER_GROVE_PLUGIN_URL . 'assets/js/gg-booking-waiver-form.js',
			[],
			GATHER_GROVE_VERSION,
			true
		);

		// Late-cancel "what happens to the money?" prompt (rule 187) — the
		// instructor dashboard roster declares it; the admin registers its own.
		wp_register_script(
			'gather-grove-late-cancel-money',
			GATHER_GROVE_PLUGIN_URL . 'assets/js/gg-booking-late-cancel-money.js',
			[],
			GATHER_GROVE_VERSION,
			true
		);

		// Client notification channels grid (rule 188) — the account
		// dashboard's Notifications panel declares it. Config-free: the
		// panel carries its REST url + nonce as data attributes.
		wp_register_script(
			'gather-grove-notification-channels',
			GATHER_GROVE_PLUGIN_URL . 'assets/js/gg-booking-notification-channels.js',
			[],
			GATHER_GROVE_VERSION,
			true
		);

		wp_register_script(
			'gather-grove-booking-core',
			GATHER_GROVE_PLUGIN_URL . 'assets/js/gather-grove-booking-core.js',
			[ Nonce::HANDLE, 'gather-grove-modal', 'gather-grove-waiver-form' ],
			GATHER_GROVE_VERSION,
			true
		);
		// Localised at REGISTRATION so the config rides along whenever the
		// handle reaches the page — by a widget's get_script_depends() at
		// render, not only by the page-level enqueue below.
		//
		// Alt payment methods (docs/alt-payment-methods-spec.md §4): the pay
		// panel draws a QR code client-side with the vendored qrcode.js — a
		// dependency only when the studio takes Venmo / Zelle / Other, so no
		// other page pays for it (rule 4). Same handle + file as the gift-card
		// print page; WordPress keeps the first registration.
		wp_register_script( 'gather-grove-qrcode', GATHER_GROVE_PLUGIN_URL . 'assets/js/vendor/qrcode.js', [], '1.4.4', true );
		$booking_deps = [ Nonce::HANDLE, 'gather-grove-booking-core', 'stripe-js' ];
		if ( [] !== array_intersect( \GatherGrove\Booking\Services\AltPayments::enabled_methods(), \GatherGrove\Booking\Services\AltPayments::REMOTE_METHODS ) ) {
			$booking_deps[] = 'gather-grove-qrcode';
		}
		wp_register_script(
			'gather-grove-booking',
			GATHER_GROVE_PLUGIN_URL . 'assets/js/gather-grove-booking.js',
			$booking_deps,
			GATHER_GROVE_VERSION,
			true
		);

		// FullCalendar v6 — bundled locally (assets/js/vendor/) rather than
		// served from a CDN. WordPress.org requires all non-core scripts to
		// ship inside the plugin, not be called remotely.
		wp_register_script(
			'fullcalendar',
			GATHER_GROVE_PLUGIN_URL . 'assets/js/vendor/fullcalendar.min.js',
			[],
			'6.1.20',
			true
		);

		wp_register_script(
			'gather-grove-calendar',
			GATHER_GROVE_PLUGIN_URL . 'assets/js/gg-booking-schedule-calendar.js',
			[ Nonce::HANDLE, 'fullcalendar' ],
			GATHER_GROVE_VERSION,
			true
		);

		// Class Discovery widget — live filtering of the class browse grid.
		// Depends on the core script so window.GGModal is available for the
		// opt-in card Book button (the core's delegated a[data-gg-modal] handler).
		wp_register_script(
			'gather-grove-discovery',
			GATHER_GROVE_PLUGIN_URL . 'assets/js/gg-booking-discovery.js',
			[ Nonce::HANDLE, 'gather-grove-booking-core' ],
			GATHER_GROVE_VERSION,
			true
		);

		// Login widget — AJAX submit + modal. Declared as a script_depend on
		// LoginWidget so it only ships when a login widget is actually
		// rendered on the page.
		wp_register_script(
			'gather-grove-login',
			GATHER_GROVE_PLUGIN_URL . 'assets/js/gg-booking-login.js',
			[ Nonce::HANDLE ],
			GATHER_GROVE_VERSION,
			true
		);

		wp_localize_script(
			'gather-grove-login',
			'gatherGroveLoginConfig',
			[
				'restUrl'     => esc_url_raw( rest_url( 'gather-grove/booking/v1/auth/login' ) ),
				// Register endpoint for the inline sign-up panel (LoginWidget
				// "Enable Sign-Up"). Same controller as the GGLogin modal, but
				// the widget renders its OWN panels so its styling applies.
				'registerUrl' => esc_url_raw( rest_url( 'gather-grove/booking/v1/auth/register' ) ),
				// Magic-link request endpoint (LoginWidget "Sign-in Method",
				// ADR 0013). The link ITSELF lands on /auth/magic — a browser
				// flow the JS never touches.
				'magicRequestUrl' => esc_url_raw( rest_url( 'gather-grove/booking/v1/auth/magic-request' ) ),
				'nonce'       => Nonce::for_output(),
				'i18n'        => [
					// Plain __() — JS writes via textContent so pre-escaped
					// entities would render literally (rule 92).
					'genericError' => __( 'Login failed. Please try again.', 'gather-grove-booking' ),
					'networkError' => __( 'Network error. Please check your connection and try again.', 'gather-grove-booking' ),
					'loginTitle'   => __( 'Log In', 'gather-grove-booking' ),
					'close'        => __( 'Close', 'gather-grove-booking' ),
				],
			]
		);

		// Appointment Booking widget — slot picker + booking form, plus the
		// modal host (Modal Arc PR-A2). Declared as a script_depend on
		// AppointmentBookingWidget so it only ships when an appointment-booking
		// widget is rendered. Depends on stripe-js for the Stripe Elements path
		// and gather-grove-modal so window.GGModal is loaded for the modal host.
		wp_register_script(
			'gather-grove-appointment-booking',
			GATHER_GROVE_PLUGIN_URL . 'assets/js/gg-booking-appointment-booking.js',
			// gather-grove-booking-core carries the shared waiver-sign modal flow
			// (bindWaiverSignButtons) + the window.gatherGrove config the gate's
			// "Review & Sign" buttons need, so depend on it explicitly.
			[ Nonce::HANDLE, 'stripe-js', 'gather-grove-modal', 'gather-grove-booking-core' ],
			GATHER_GROVE_VERSION,
			true
		);

		
		// picker + Stripe card. Declared as a script_depend on
		
		// only when the widget is on the page. Reads window.gatherGroveBooking
		// (localized below alongside the booking + appointment handles).
		
		

		// Services Showcase widget (Modal Arc PR-A2) — card grid that dispatches
		// open-appointment-modal events to the appointment modal host. Depends
		// on the modal host so window.GGModal exists for the isOpen() sync.
		// Declared as a script_depend on ServicesShowcaseWidget so it only
		// ships when a showcase widget is on the page.
		wp_register_script(
			'gather-grove-services-showcase',
			GATHER_GROVE_PLUGIN_URL . 'assets/js/gg-services-showcase.js',
			[ Nonce::HANDLE, 'gather-grove-modal' ],
			GATHER_GROVE_VERSION,
			true
		);

		// Password Reset widget — submits to /auth/reset-request and
		// /auth/reset (AuthController). Declared as a script_depend on
		// PasswordResetWidget so it only ships when the widget is on
		// the page.
		wp_register_script(
			'gather-grove-reset',
			GATHER_GROVE_PLUGIN_URL . 'assets/js/gg-booking-reset.js',
			[ Nonce::HANDLE ],
			GATHER_GROVE_VERSION,
			true
		);

		wp_localize_script(
			'gather-grove-reset',
			'gatherGroveResetConfig',
			[
				'resetRequestUrl' => esc_url_raw( rest_url( 'gather-grove/booking/v1/auth/reset-request' ) ),
				'resetUrl'        => esc_url_raw( rest_url( 'gather-grove/booking/v1/auth/reset' ) ),
				'nonce'           => Nonce::for_output(),
				'i18n'            => [
					'genericError' => __( 'Something went wrong. Please try again.', 'gather-grove-booking' ),
					'networkError' => __( 'Network error. Please check your connection and try again.', 'gather-grove-booking' ),
					'mismatch'     => __( 'Passwords don\'t match. Please try again.', 'gather-grove-booking' ),
					'tooShort'     => __( 'Password must be at least 8 characters.', 'gather-grove-booking' ),
					'success'      => __( 'Success.', 'gather-grove-booking' ),
				],
			]
		);

		// 🚨 LAST, after every handle above exists. wp_localize_script() on a
		// handle that is not yet registered returns false and attaches nothing —
		// 1.162.0 called this before the booking handles were registered, so
		// `gatherGroveBooking` never reached the schedule page and the booking
		// script bailed on its first line. AssetLocalizeOrderTest pins this.
		$this->localize_core_config();
	}

	/**
	 * Registers the frontend stylesheet.
	 */
	public function register_styles(): void {
		// Canonical GG design tokens (--gg-color-primary-strong, --gg-color-surface-raised,
		// spacing/radius/shadow). The widget stylesheet authors against them, so it
		// must never load without them (issue #177: hover states and the account
		// popover collapsed to transparent on pages where Communities was not
		// loading its own copy). Sibling plugins ship the same file; reuse whichever
		// handle is already registered so the tokens are printed once.
		$tokens = self::TOKENS_HANDLE;
		// Courses 1.39.0 and Communities 1.75.0 renamed their handles to the full
		// prefix; the old names are kept for sites still running earlier versions.
		foreach ( [ 'gather-grove-communities-tokens', 'gg-communities-tokens', 'gather-grove-courses-tokens', 'gg-courses-tokens' ] as $sibling ) {
			if ( wp_style_is( $sibling, 'registered' ) ) {
				$tokens = $sibling;
				break;
			}
		}
		if ( self::TOKENS_HANDLE === $tokens && ! wp_style_is( $tokens, 'registered' ) ) {
			wp_register_style(
				$tokens,
				GATHER_GROVE_PLUGIN_URL . 'assets/css/tokens/tokens.css',
				[],
				GATHER_GROVE_VERSION
			);
		}

		wp_register_style(
			'gather-grove-booking',
			GATHER_GROVE_PLUGIN_URL . 'assets/css/gather-grove-booking.css',
			[ $tokens ],
			GATHER_GROVE_VERSION
		);
	}

	/**
	 * Enqueues the frontend stylesheet page-wide — inside the Elementor editor
	 * / preview unconditionally (the canvas renders widgets from JS templates
	 * too, so nothing on the PHP side can declare them), and on the live site
	 * only when the document actually carries a Booking widget (rule 4).
	 *
	 * A widget rendered from somewhere this cannot see (a Theme Builder
	 * template, a nested template shortcode) still gets the sheet: every
	 * widget declares it in get_style_depends() and Elementor enqueues that
	 * at render, exactly as Stripe.js has always ridden on
	 * get_script_depends(). Non-widget surfaces (ShellStrip) enqueue it
	 * explicitly themselves.
	 */
	public function enqueue_styles(): void {
		if ( ! $this->should_enqueue_page_wide() ) {
			return;
		}

		wp_enqueue_style( 'gather-grove-booking' );
	}

	/**
	 * Page-wide enqueue decision shared by enqueue_styles() / enqueue_scripts().
	 */
	private function should_enqueue_page_wide(): bool {
		return $this->is_elementor_editor_context() || $this->current_document_has_booking_widget();
	}

	/**
	 * Editor or preview iframe — the contexts where the canvas needs every
	 * asset up front.
	 */
	private function is_elementor_editor_context(): bool {
		if ( ! class_exists( '\Elementor\Plugin' ) || ! isset( \Elementor\Plugin::$instance ) ) {
			return false;
		}

		try {
			$elementor = \Elementor\Plugin::$instance;
			if ( isset( $elementor->editor ) && $elementor->editor->is_edit_mode() ) {
				return true;
			}
			if ( isset( $elementor->preview ) && $elementor->preview->is_preview_mode() ) {
				return true;
			}
		} catch ( \Throwable $e ) {
			return false;
		}

		return false;
	}

	/**
	 * Does the Elementor document being viewed contain a Booking widget
	 * (any `gg_*` widgetType, at any nesting depth)? Memoised per request.
	 */
	private function current_document_has_booking_widget(): bool {
		if ( null !== $this->document_has_booking_widget ) {
			return $this->document_has_booking_widget;
		}

		$this->document_has_booking_widget = false;

		if ( ! class_exists( '\Elementor\Plugin' ) || ! isset( \Elementor\Plugin::$instance ) ) {
			return false;
		}

		try {
			$post_id = (int) get_queried_object_id();
			if ( $post_id <= 0 ) {
				$post_id = (int) get_the_ID();
			}
			if ( $post_id <= 0 || ! isset( \Elementor\Plugin::$instance->documents ) ) {
				return false;
			}

			$document = \Elementor\Plugin::$instance->documents->get( $post_id );
			if ( ! $document || ! method_exists( $document, 'get_elements_data' ) ) {
				return false;
			}

			$this->document_has_booking_widget = self::elements_contain_booking_widget( (array) $document->get_elements_data() );
		} catch ( \Throwable $e ) {
			$this->document_has_booking_widget = false;
		}

		return $this->document_has_booking_widget;
	}

	/**
	 * Walks an Elementor elements tree for a `gg_*` widget.
	 *
	 * @param array<int, mixed> $elements
	 */
	public static function elements_contain_booking_widget( array $elements ): bool {
		foreach ( $elements as $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}
			if ( 'widget' === ( $element['elType'] ?? '' ) && str_starts_with( (string) ( $element['widgetType'] ?? '' ), 'gg_' ) ) {
				return true;
			}
			if ( ! empty( $element['elements'] ) && is_array( $element['elements'] ) && self::elements_contain_booking_widget( $element['elements'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Calendar editor WYSIWYG: load the calendar assets into the
	 * Elementor editor preview iframe so ScheduleWidget can boot the REAL
	 * FullCalendar there instead of a static mock. The editor can't predict
	 * which widgets a studio will edit, so the preview loads them up front;
	 * the live page keeps enqueuing per-widget. Preview-only — never affects
	 * the published page. `gather-grove-calendar` pulls `fullcalendar` via its
	 * dependency declaration.
	 */
	public function enqueue_preview_scripts(): void {
		wp_enqueue_script( 'gather-grove-calendar' );
	}

	/**
	 * Enqueues the frontend scripts and localises configuration whenever
	 * we're rendering on the front end.
	 */
	public function enqueue_scripts(): void {
		if ( ! $this->should_enqueue_page_wide() ) {
			return;
		}

		wp_enqueue_script( 'gather-grove-booking-core' );
	}

	/**
	 * The `gatherGrove` config object, attached to the registered core handle.
	 */
	private function localize_core_config(): void {
		wp_localize_script(
			'gather-grove-booking-core',
			'gatherGrove',
			[
				'restUrl' => esc_url_raw( rest_url( 'gather-grove/booking/v1/' ) ),
				'nonce'   => Nonce::for_output(),
				// Publishable by design — it is safe in page source, and the
				// portal's save-a-card flow (1.77.0) needs it wherever the
				// dashboard renders. Stripe.js itself is still enqueued only
				// by the widget that needs it (rule 4).
				'stripePublishableKey' => (string) SettingsManager::get( 'payments.stripe_publishable_key', '' ),
				'i18n'    => [
					'cancelConfirm'        => esc_html__( 'Cancel this booking?', 'gather-grove-booking' ),
					// Payment methods (1.77.0). Written via textContent, so
					// plain __() per rule 92 for anything with an apostrophe.
					'removeCardConfirm'    => __( 'Remove this payment method?', 'gather-grove-booking' ),
					'stripeUnavailable'    => __( 'Card payments are not available right now. Please try again later.', 'gather-grove-booking' ),
					// Bank accounts (1.102.0). collectBankAccountForSetup is
					// absent on older Stripe.js, so this is reachable.
					'bankUnavailable'      => __( 'Adding a bank account is not available in this browser. Please try a different one, or add a card instead.', 'gather-grove-booking' ),
					'billingChangeError'   => __( 'We could not save that. Please try again.', 'gather-grove-booking' ),
					'payAheadStarting'     => __( 'Opening secure payment…', 'gather-grove-booking' ),
					'payAheadError'        => __( 'We could not start the payment. Please try again.', 'gather-grove-booking' ),
					'rateChangeError'      => __( 'We could not save that. Please try again.', 'gather-grove-booking' ),
					'rateChangeInvalid'    => __( 'Please enter an amount.', 'gather-grove-booking' ),
					'genericError'         => __( 'Something went wrong. Please try again.', 'gather-grove-booking' ),
					'cancelError'          => esc_html__( 'Cancellation failed. Please try again.', 'gather-grove-booking' ),
					// Client's-choice refund terms (rule 184) — textContent, plain __().
					'refundChoiceCredit'   => __( 'Studio credit for my next class', 'gather-grove-booking' ),
					'refundChoiceCard'     => __( 'A refund to my card', 'gather-grove-booking' ),
					'refundChoiceConfirm'  => __( 'Cancel booking', 'gather-grove-booking' ),
					'refundChoiceKeep'     => __( 'Keep it', 'gather-grove-booking' ),
					// Staff late-cancel money prompt (rule 187) — textContent, plain __().
					'lateMoney'            => \GatherGrove\Booking\Services\LateCancelMoney::i18n(),
					'saving'               => esc_html__( 'Saving…', 'gather-grove-booking' ),
					'saveProfile'          => esc_html__( 'Save Profile', 'gather-grove-booking' ),
					'profileSaved'         => esc_html__( 'Profile saved!', 'gather-grove-booking' ),
					'profileError'         => esc_html__( 'Something went wrong.', 'gather-grove-booking' ),
					'photoUploadError'     => esc_html__( 'Photo upload failed.', 'gather-grove-booking' ),
					'leaveWaitlistConfirm' => esc_html__( 'Leave the waitlist for this class?', 'gather-grove-booking' ),
					'leaving'              => esc_html__( 'Leaving…', 'gather-grove-booking' ),
					'leaveWaitlistError'   => esc_html__( 'Could not leave the waitlist. Please try again.', 'gather-grove-booking' ),
						// Instructor self-cancel (Instructor Dashboard).
						'cancelClassConfirm'   => esc_html__( 'Cancel this class? Booked clients will be notified. This cannot be undone.', 'gather-grove-booking' ),
						'cancelled'            => esc_html__( 'Cancelled', 'gather-grove-booking' ),
						// Instructor Message Class form (Instructor Dashboard).
						'sending'              => esc_html__( 'Sending…', 'gather-grove-booking' ),
						'messageMissingFields' => esc_html__( 'Subject and message are required.', 'gather-grove-booking' ),
					// Waiver signing modal (written via textContent in core.js —
					// plain __() per rule 92; kept apostrophe-free regardless).
					'waiverAgree'          => __( 'I have read and agree to this waiver.', 'gather-grove-booking' ),
					'waiverSign'           => __( 'Agree & Sign', 'gather-grove-booking' ),
					'waiverSigning'        => __( 'Signing…', 'gather-grove-booking' ),
					'waiverSigned'         => __( 'Signed', 'gather-grove-booking' ),
					'waiverResign'         => __( 'View / Re-sign', 'gather-grove-booking' ),
					'waiverError'          => __( 'Could not record your signature. Please try again.', 'gather-grove-booking' ),
					// Inline form waivers in the Review & Sign modal (#308).
					'waiverFormInline'        => __( 'Please complete this form. Your booking carries on as soon as you submit it.', 'gather-grove-booking' ),
					'waiverFormLoading'       => __( 'Loading the form…', 'gather-grove-booking' ),
					'waiverFormBack'          => __( 'Back', 'gather-grove-booking' ),
					'waiverFormUnavailable'   => __( 'This class needs a waiver we can\'t show right now. Please contact the studio.', 'gather-grove-booking' ),
					'waiverFormRefused'       => __( 'We couldn\'t accept that form for this booking. Please go back and try again, or contact the studio.', 'gather-grove-booking' ),
					'waiverFormEmailMismatch' => __( 'The email on the form has to match the email you are booking with. Go back, check both, and try again.', 'gather-grove-booking' ),
					'waiverFormExpired'       => __( 'That form was filled in too long ago. Please go back and book again to fill it in fresh.', 'gather-grove-booking' ),
					'waiverFormNotFound'      => __( 'We couldn\'t find your form submission. Please go back and complete the form again.', 'gather-grove-booking' ),
				// Waiver FIRST (#313): details → waiver → payment.
				'waiverFirstNote'         => __( 'Next: read and sign the waiver. Payment comes after.', 'gather-grove-booking' ),
				'waiverFirstContinue'     => __( 'Continue to waiver', 'gather-grove-booking' ),
				'waiverAgreeContinue'     => __( 'Agree & continue', 'gather-grove-booking' ),
					// Waiver FIRST (#313): details → waiver → payment.
					'waiverFirstNote'         => __( 'Next: read and sign the waiver. Payment comes after.', 'gather-grove-booking' ),
					'waiverFirstContinue'     => __( 'Continue to waiver', 'gather-grove-booking' ),
					'waiverAgreeContinue'     => __( 'Agree & continue', 'gather-grove-booking' ),
					'waiverFormDone'          => __( 'Thanks — your form is in.', 'gather-grove-booking' ),
					// Approval-gated membership request flow. Plain __() per rule 92
					// — all written via textContent.
					'membershipRequestTitle'  => __( 'Request membership', 'gather-grove-booking' ),
					'membershipRequestIntro'  => sprintf( /* translators: %s: the studio with its determiner (e.g. "The studio"), or its name alone when the studio is a name (e.g. "Alana") */ __( 'Request this membership. %s will review it and email you — you won’t be charged until it’s approved.', 'gather-grove-booking' ), \GatherGrove\Booking\Utilities\LabelHelper::studio_ref( 'the', true ) ),
					'pwywBandHint'            => __( 'Sliding scale: ', 'gather-grove-booking' ),
					'pwywAgreedHint'          => __( 'Leave blank to pay your agreed rate.', 'gather-grove-booking' ),
					'membershipRequestNote'   => sprintf( /* translators: %s: the studio with its determiner (e.g. "the studio"), or its name alone when the studio is a name (e.g. "Alana") */ __( 'Anything you’d like %s to know? (optional)', 'gather-grove-booking' ), \GatherGrove\Booking\Utilities\LabelHelper::studio_ref( 'the' ) ),
					'membershipRequestPhone'  => __( 'Phone number', 'gather-grove-booking' ),
					'membershipRequestSubmit' => __( 'Submit request', 'gather-grove-booking' ),
					'membershipRequestDone'   => __( 'Your request has been submitted.', 'gather-grove-booking' ),
				],
				// Chained login modal (GGLogin, Modal Arc PR-B). Plain __()
				// per rule 92 — written via textContent / escaped innerHTML in
				// core.js. forgotUrl prefers the studio's reset page, else WP's.
				'login'   => [
					'title'            => __( 'Log in to continue', 'gather-grove-booking' ),
					'emailLabel'       => __( 'Username or Email', 'gather-grove-booking' ),
					'emailPlaceholder' => __( 'you@example.com or your username', 'gather-grove-booking' ),
					'passwordLabel'    => __( 'Password', 'gather-grove-booking' ),
					'rememberLabel'    => __( 'Keep me signed in', 'gather-grove-booking' ),
					'submit'           => __( 'Sign In', 'gather-grove-booking' ),
					'forgotText'       => __( 'Forgot password?', 'gather-grove-booking' ),
					'forgotUrl'        => esc_url(
						(string) SettingsManager::get( 'general.password_reset_page_url', '' ) ?: wp_lostpassword_url()
					),
					'genericError'     => __( 'Login failed. Please check your details and try again.', 'gather-grove-booking' ),
					'networkError'     => __( 'Network error. Please check your connection and try again.', 'gather-grove-booking' ),
					// In-modal register state (rule 148). registerEnabled turns
					// the "Sign up" toggle + register panel on; toggle texts
					// switch the GGModal between the two views.
					'registerEnabled'  => true,
					'registerToggle'   => __( "Don't have an account? Sign up", 'gather-grove-booking' ),
					'loginToggle'      => __( 'Already have an account? Log in', 'gather-grove-booking' ),
				],
				// Register form strings for the GGLogin register state (rule
				// 148). Plain __() per rule 92 — written via textContent /
				// escaped innerHTML in core.js.
				'register' => [
					'title'            => __( 'Create your account', 'gather-grove-booking' ),
					'nameLabel'        => __( 'Full Name', 'gather-grove-booking' ),
					'namePlaceholder'  => __( 'Jane Smith', 'gather-grove-booking' ),
					'emailLabel'       => __( 'Email', 'gather-grove-booking' ),
					'emailPlaceholder' => __( 'you@example.com', 'gather-grove-booking' ),
					'passwordLabel'    => __( 'Password', 'gather-grove-booking' ),
					'passwordHint'     => __( 'At least 8 characters.', 'gather-grove-booking' ),
					'submit'           => __( 'Create Account', 'gather-grove-booking' ),
					'shortPassword'    => __( 'Password must be at least 8 characters.', 'gather-grove-booking' ),
					'genericError'     => __( 'Sign-up failed. Please check your details and try again.', 'gather-grove-booking' ),
					'networkError'     => __( 'Network error. Please check your connection and try again.', 'gather-grove-booking' ),
					// Phone gate (booking.require_phone, default ON).
					// AuthController::register() refuses a phone-less
					// registration, so the modal MUST render the field whenever
					// the setting is on — without it sign-up is unreachable:
					// the visitor is told to enter a number with nowhere to
					// type one. LoginWidget has read this setting since the
					// gate shipped; GGLogin was never taught to (rule 148 keeps
					// the two renderers separate, so a fix to one misses the
					// other).
					'requirePhone'     => (bool) SettingsManager::get( 'booking.require_phone', true ),
					'phoneLabel'       => __( 'Phone', 'gather-grove-booking' ),
					'phoneRequired'    => __( 'Please enter a phone number.', 'gather-grove-booking' ),
				],
			]
		);

		// Booking JS is registered with stripe-js as a dependency. Localise its
		// own config — wp_localize_script() works on registered (not yet
		// enqueued) handles, and the script will only ship when a widget that
		// declares it (BookingFormWidget) actually renders.
		//
		// The appointment-booking JS reads the SAME window.gatherGroveBooking
		// global. It declares a different handle (gather-grove-appointment-
		// booking), so we localise the identical config onto that handle too —
		// otherwise an appointment-only page (or a modal-host page with no
		// BookingFormWidget) would ship the JS with no restUrl / nonce / Stripe
		// key. Both handles rarely ship together; when they do, the two
		// identical `var gatherGroveBooking` declarations are harmless.
		$booking_js_config = [
			'stripePublishableKey' => (string) SettingsManager::get( 'payments.stripe_publishable_key', '' ),
			'restUrl'              => esc_url_raw( rest_url( 'gather-grove/booking/v1/' ) ),
			'nonce'                => Nonce::for_output(),
			'isLoggedIn'           => is_user_logged_in(),
			'myAccountUrl'         => esc_url( (string) SettingsManager::get( 'general.my_account_page_url', '' ) ),
			// Currency symbol for the few places JS formats money itself (the
			// billing-cadence choices, 1.76.0). Every server-rendered amount
			// still goes through CurrencyHelper; this stops a non-USD studio
			// seeing a hardcoded "$" beside its own real prices.
			'currencySymbol'       => \GatherGrove\Booking\Utilities\CurrencyHelper::symbol(
				(string) SettingsManager::get( 'general.currency', 'USD' )
			),
			// The ISO code itself, lowercased, for Stripe Elements. The deferred
			// -intent Payment Element (1.116.0) is constructed in the browser
			// before any intent exists, so it needs the currency up front to
			// decide which payment methods this studio can actually offer —
			// `currencySymbol` above is for display and cannot answer that.
			'currency'             => strtolower( (string) SettingsManager::get( 'general.currency', 'USD' ) ),
			'i18n'                 => [
				// Variable-quantity packs (1.150.0) — the card / modal total line.
				'total'         => __( 'Total', 'gather-grove-booking' ),
				'for'           => _x( 'for', 'as in "Total: $333 for 3 sessions"', 'gather-grove-booking' ),
				'session'       => __( 'session', 'gather-grove-booking' ),
				'sessions'      => __( 'sessions', 'gather-grove-booking' ),
				'submitting'    => __( 'Processing…', 'gather-grove-booking' ),
				'success'       => __( 'Booking confirmed!', 'gather-grove-booking' ),
				// Member-facing copy that names the studio / class follows the
				// studio's own words (Custom Labels + core vocabulary `studio`).
				// Plain __() — written via textContent (rule 92).
				'pendingApproval'           => sprintf(
					/* translators: 1: the studio's word for a class, lowercase (e.g. "class"), 2: the studio with its determiner (e.g. "the studio"), or its name alone when the studio is a name (e.g. "Alana") */
					__( 'Booking received — this %1$s requires approval from %2$s. You\'ll get an email as soon as it\'s reviewed.', 'gather-grove-booking' ),
					mb_strtolower( \GatherGrove\Booking\Utilities\LabelHelper::class_singular() ),
					\GatherGrove\Booking\Utilities\LabelHelper::studio_ref( 'the' )
				),
				'householdLinkedNote'       => sprintf(
					/* translators: 1: placeholder token {name} kept literally for the script, 2: the studio with its determiner (e.g. "the studio"), or its name alone when the studio is a name (e.g. "Alana") */
					__( '%1$s has been added to your household. Because they have their own account, they choose whether you can book for them — they can turn that on from the Household section of their account, or %2$s can set it up.', 'gather-grove-booking' ),
					'{name}',
					\GatherGrove\Booking\Utilities\LabelHelper::studio_ref( 'the' )
				),
				'enrollmentPendingApproval' => sprintf(
					/* translators: %s: the studio with its determiner (e.g. "the studio"), or its name alone when the studio is a name (e.g. "Alana") */
					__( 'Your enrollment request has been received and is awaiting approval from %s. You\'ll get an email as soon as it\'s reviewed — if it can\'t be approved, any payment is refunded in full automatically.', 'gather-grove-booking' ),
					\GatherGrove\Booking\Utilities\LabelHelper::studio_ref( 'the' )
				),
				'enrollmentCancelConfirm'   => sprintf(
					/* translators: %s: placeholder token {title} kept literally for the script */
					__( 'Cancel your enrollment in "%s"?', 'gather-grove-booking' ),
					'{title}'
				) . "\n\n" . sprintf(
					/* translators: %s: the studio's possessive (e.g. "the studio’s", or "Alana’s" when the studio is a name) */
					__( 'Your remaining sessions will be released and any refund will be issued per %s policy.', 'gather-grove-booking' ),
					\GatherGrove\Booking\Utilities\LabelHelper::studio_possessive( 'the' )
				),
				'waitlistAdded' => __( "You've been added to the waitlist. We'll notify you if a spot opens up.", 'gather-grove-booking' ),
				'redirectingToAccount' => __( 'Taking you to your account page…', 'gather-grove-booking' ),
				'genericError'  => __( 'Something went wrong. Please try again.', 'gather-grove-booking' ),
				'cardError'     => __( 'Please complete your card details.', 'gather-grove-booking' ),
				'waiverAgree'   => __( 'I have read and agree to this waiver.', 'gather-grove-booking' ),
				'waiverSign'    => __( 'Sign & Continue', 'gather-grove-booking' ),
				'signing'       => __( 'Signing…', 'gather-grove-booking' ),
				// Form-as-Waiver, inline (#308): the waiver's form is completed
				// inside checkout (gg-booking-waiver-form.js). Written via
				// textContent — plain __() per rule 92.
				'waiverFormInline'        => __( 'Please complete this form. Your booking carries on as soon as you submit it.', 'gather-grove-booking' ),
				'waiverFormLoading'       => __( 'Loading the form…', 'gather-grove-booking' ),
				'waiverFormBack'          => __( 'Back', 'gather-grove-booking' ),
				'waiverFormUnavailable'   => __( 'This class needs a waiver we can\'t show right now. Please contact the studio.', 'gather-grove-booking' ),
				'waiverFormRefused'       => __( 'We couldn\'t accept that form for this booking. Please go back and try again, or contact the studio.', 'gather-grove-booking' ),
				'waiverFormEmailMismatch' => __( 'The email on the form has to match the email you are booking with. Go back, check both, and try again.', 'gather-grove-booking' ),
				'waiverFormExpired'       => __( 'That form was filled in too long ago. Please go back and book again to fill it in fresh.', 'gather-grove-booking' ),
				'waiverFormNotFound'      => __( 'We couldn\'t find your form submission. Please go back and complete the form again.', 'gather-grove-booking' ),
				'yourCredits'   => __( 'Your Credits', 'gather-grove-booking' ),
				'buyAPackage'   => __( 'Buy a Package', 'gather-grove-booking' ),
				// Subscribe-and-book (1.147.0) — the in-flow membership group.
				'subscribe'     => __( 'Subscribe', 'gather-grove-booking' ),
				'membershipPending' => __( 'Your membership is being set up. Once the first payment settles you can book this class from the schedule.', 'gather-grove-booking' ),
				'payNow'        => __( 'Pay Now', 'gather-grove-booking' ),
				'free'          => __( 'Free', 'gather-grove-booking' ),
				// Alt payment methods — the pay panel shown after booking.
				'altPayTitle'     => __( 'One more step: send your payment', 'gather-grove-booking' ),
				'altPayIntro'     => __( 'Your spot is held. Please pay now so we can confirm it — the same details are in your confirmation email.', 'gather-grove-booking' ),
				'altPayAmount'    => __( 'Amount', 'gather-grove-booking' ),
				'altPayTo'        => __( 'Send to', 'gather-grove-booking' ),
				'altPayNote'      => __( 'Include this note', 'gather-grove-booking' ),
				/* translators: %s: payment method name, e.g. "Venmo" */
				'altPayOpen'      => __( 'Open %s', 'gather-grove-booking' ),
				/* translators: %s: payment method name, e.g. "Venmo" */
				'altPayScan'      => __( 'Scan with your phone camera to pay with %s', 'gather-grove-booking' ),
				'altPayOrLink'    => __( 'Or open the payment page on this device', 'gather-grove-booking' ),
				'altPayZelleQr'   => __( 'Scan in your banking app. It fills in who to pay — enter the amount yourself.', 'gather-grove-booking' ),
				'altPayZelleHow'  => __( 'Open your banking app, choose Zelle, and send the amount above.', 'gather-grove-booking' ),
				'altPayCopy'      => __( 'Copy', 'gather-grove-booking' ),
				'altPayCopied'    => __( 'Copied', 'gather-grove-booking' ),
				'altPayDone'      => __( 'Done', 'gather-grove-booking' ),
				/* translators: %s: amount owed, e.g. "$40.00" */
				'altPayInPerson'  => __( 'You\'re booked — %s due when you arrive.', 'gather-grove-booking' ),
				// Family Accounts (Phase 2) — funding picker group labels.
				'credits'       => __( 'Credits', 'gather-grove-booking' ),
				'useOn'         => __( 'use on', 'gather-grove-booking' ),
				'accountBalance' => __( 'Account Balance', 'gather-grove-booking' ),
				// Studio credit at checkout (1.182.0).
				'useCredit'          => __( 'Use my studio credit', 'gather-grove-booking' ),
				'available'          => __( 'available', 'gather-grove-booking' ),
				/* translators: %s: credit amount applied to the first payment */
				'creditFirstPayment' => __( 'Your credit covers %s of your first payment. Renewals are charged to your card.', 'gather-grove-booking' ),
				/* translators: %s: the total */
				'creditCoversAll'    => __( 'Your credit covers the whole %s — no card needed.', 'gather-grove-booking' ),
				// Seats per use: the seat count changed after a code was applied.
				'promoSeatsChanged'  => __( 'The number of seats changed — apply your code again.', 'gather-grove-booking' ),
				/* translators: 1: credit applied, 2: amount charged to the card */
				'creditSplit'        => __( 'Credit −%1$s · Card %2$s', 'gather-grove-booking' ),
				// Promo code on the credit options (1.223.0) — book now, pay later.
				/* translators: 1: credit applied, 2: amount still owed */
				'creditPayLater'     => __( 'Credit −%1$s · %2$s due after booking', 'gather-grove-booking' ),
				/* translators: %s: amount owed */
				'payLaterDue'        => __( '%s due after booking', 'gather-grove-booking' ),
				// A code refused at checkout (gg_promo_invalid) — Package Shop.
				'promoRefused'       => __( 'That promo code can no longer be used.', 'gather-grove-booking' ),
				'promoRefusedHint'   => __( 'Nothing was charged. Remove the code to continue.', 'gather-grove-booking' ),
				// Promo codes on courses (1.218.0) — the enrollment panel's code box.
				'coursePwywNoPromo'  => __( 'Promo codes can\'t be used on a pay-what-you-want course — just enter the amount that works for you.', 'gather-grove-booking' ),
				/* translators: 1: promo code, 2: discount label e.g. "50% off", 3: new total */
				'coursePromoApplied' => __( '%1$s applied — %2$s. New total: %3$s', 'gather-grove-booking' ),
				'coursePromoFree'    => __( 'Your code covers the whole course — no payment needed.', 'gather-grove-booking' ),
				'removeCode'         => __( 'Remove', 'gather-grove-booking' ),
				/* translators: %s: price (already formatted) */
				'enrollFor'          => __( 'Enroll — %s', 'gather-grove-booking' ),
				'enrollFree'         => __( 'Enroll for Free', 'gather-grove-booking' ),
				'buyFor'        => __( 'buy for', 'gather-grove-booking' ),
				'buyForYourself' => __( 'buy for yourself', 'gather-grove-booking' ),
				// Family Accounts (Phase 3) — multi-member booking summary.
				'myself'         => __( 'Myself', 'gather-grove-booking' ),
				'member'         => __( 'member', 'gather-grove-booking' ),
				'multiBooked'    => __( 'Bookings complete:', 'gather-grove-booking' ),
				'bookedShort'    => __( 'booked', 'gather-grove-booking' ),
				'waitlistedShort' => __( 'waitlisted', 'gather-grove-booking' ),
				'waiverNeededMulti' => __( 'needs a waiver — book them on their own to sign it.', 'gather-grove-booking' ),
			],
		];
		wp_localize_script( 'gather-grove-booking', 'gatherGroveBooking', $booking_js_config );
		wp_localize_script( 'gather-grove-appointment-booking', 'gatherGroveBooking', $booking_js_config );
		// Gift Card purchase widget reads the same global (restUrl / nonce /
		// Stripe key / isLoggedIn). Localize onto its handle so an appointment-
		// or booking-form-free page still ships the config.
		wp_localize_script( 'gather-grove-gift-card', 'gatherGroveBooking', $booking_js_config );
	}
}
