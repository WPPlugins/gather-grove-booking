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
use GatherGrove\Booking\Elementor\DynamicTags\PackageRegularPriceTag;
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
	public const TOKENS_HANDLE = \GatherGrove\Booking\Frontend\Assets::TOKENS_HANDLE;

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

		// The schedule cache flush (booking confirmed / cancelled / a generation
		// run) is hooked from Plugin::boot() on ScheduleRenderer — it must run
		// without Elementor too.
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
		// Space rentals (rule 232). The widget is not part of every build.
		
		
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
		\GatherGrove\Booking\Frontend\Assets::register_scripts();
	}

	/**
	 * Registers the frontend stylesheet.
	 */
	public function register_styles(): void {
		\GatherGrove\Booking\Frontend\Assets::register_styles();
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
}

