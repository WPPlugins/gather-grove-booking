<?php
/**
 * REST API bootstrapper.
 *
 * Registers all Gather Grove REST route controllers.
 * Namespace: gather-grove/v1
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\REST;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\REST\Controllers\AppointmentsController;
use GatherGrove\Booking\REST\Controllers\AuthController;
use GatherGrove\Booking\REST\Controllers\BookingApprovalController;
use GatherGrove\Booking\REST\Controllers\MembershipApprovalController;
use GatherGrove\Booking\REST\Controllers\BookingFormController;
use GatherGrove\Booking\REST\Controllers\BookingsController;
use GatherGrove\Booking\REST\Controllers\EnrollmentsController;
use GatherGrove\Booking\REST\Controllers\EnrollmentApprovalController;
use GatherGrove\Booking\REST\Controllers\FrontDeskController;
use GatherGrove\Booking\REST\Controllers\ClientWaiverController;
use GatherGrove\Booking\REST\Controllers\GuestWaiverController;
use GatherGrove\Booking\REST\Controllers\InvoicesController;
use GatherGrove\Booking\REST\Controllers\ClientsController;
use GatherGrove\Booking\REST\Controllers\HouseholdController;
use GatherGrove\Booking\REST\Controllers\InstructorController;
use GatherGrove\Booking\REST\Controllers\NotificationsController;
use GatherGrove\Booking\REST\Controllers\PackagesController;
use GatherGrove\Booking\REST\Controllers\GiftCardsController;
use GatherGrove\Booking\REST\Controllers\GiftCardRedeemController;
use GatherGrove\Booking\REST\Controllers\ScheduleFragmentController;
use GatherGrove\Booking\REST\Controllers\ClassBrowseFragmentController;
use GatherGrove\Booking\REST\Controllers\SeatsController;
use GatherGrove\Booking\REST\Controllers\SessionCreditsController;
use GatherGrove\Booking\REST\Controllers\SessionsCalendarController;
use GatherGrove\Booking\REST\Controllers\PromoController;
use GatherGrove\Booking\REST\Controllers\WaiversController;
use GatherGrove\Booking\REST\Controllers\WebhookController;

final class RestApi {

	public const NAMESPACE = 'gather-grove/v1';

	/**
	 * Route prefixes an anonymous visitor may legitimately call.
	 *
	 * The public booking surface: signing up, logging in, booking or being
	 * seen as a guest, buying a package, validating a promo code, and the
	 * read-only fragments the schedule/discovery widgets fetch. Almost all of
	 * these are `permission_callback => '__return_true'`; `/appointments` is the
	 * exception, and belongs here for the same reason — `permission_create()`
	 * deliberately admits an unauthenticated caller when the targeted service
	 * sets `gg_service_guest_allowed`, so guest appointments are submitted from
	 * exactly the cacheable pages this list exists to protect.
	 *
	 * ⚠️ Listing a prefix does NOT open a route. It only tells core that a
	 * REJECTED NONCE from a caller with no session should be treated as the
	 * anonymous request it already was, instead of a 403 — see
	 * `GatherGrove\Core\REST\PublicRoutes`. Each route's own
	 * `permission_callback` still runs and still decides. That is what makes a
	 * whole family safe to list when only part of it is open: `/gift-cards/`
	 * covers `/gift-cards/redeem` and `/appointments` covers
	 * `/appointments/funding`, both of which require a login and both of which
	 * still refuse on their own terms.
	 *
	 * ⚠️ Prefixes are literal and matched from the start, so they must be wide
	 * enough to cover the family. `/sessions/calendar` was NOT enough — it left
	 * `/sessions/{id}/availability`, which the booking form calls on every
	 * session change, still 403ing behind a cache.
	 *
	 * `/webhooks/stripe` is deliberately ABSENT. Stripe never sends a nonce and
	 * the route authenticates by signature; it has no business in a nonce
	 * conversation.
	 */
	private const PUBLIC_ROUTE_PREFIXES = [
		'/auth/',              // login, register, reset-request, reset.
		'/verify-email',       // clicked from an email, by definition logged out.
		'/bookings',           // guest booking + the signed approve/reject links.
		'/appointments',       // guest appointments — see the note below.
		'/waivers/',           // guest waiver fetch + sign.
		'/opt-consents/',      // optional permissions a guest checkout asks (rule 247).
		'/client-waiver/',     // emailed waiver-reminder signing page.
		'/booking-form',       // widget fragment (GET).
		'/schedule-fragment',  // widget fragment (GET).
		'/classes-fragment',   // widget fragment (GET).
		'/sessions/',          // calendar feed + per-session availability (GET).
		'/services/',          // appointment slot availability (GET).
		'/packages',           // list, available, purchase, purchase-and-book.
		'/enrollments/',       // eligibility, purchase, approve/reject.
		'/memberships/requests/', // signed approve/reject links from email.
		'/gift-cards/',        // config, purchase, redeem-landing.
		'/promo/validate',     // promo code check before checkout.
		'/invoices',           // public invoice view.
		'/rentals/',           // space rental request form (rule 232).
	];

	/**
	 * Hand the public-route allow-list to core.
	 *
	 * Registered under BOTH namespaces because `RestNamespaceBridge` mirrors
	 * every legacy route to the canonical one, so a client may call either and
	 * the `rest_route` query var carries whichever it used.
	 *
	 * Silently does nothing when the active core copy predates 0.21.0 — the
	 * plugin keeps working, it just loses the safety net.
	 *
	 * @return void
	 */
	public static function declare_public_routes(): void {
		if ( ! class_exists( \GatherGrove\Core\REST\PublicRoutes::class ) ) {
			return;
		}

		foreach ( self::PUBLIC_ROUTE_PREFIXES as $route ) {
			\GatherGrove\Core\REST\PublicRoutes::allow( self::NAMESPACE, $route );
			\GatherGrove\Core\REST\PublicRoutes::allow( RestNamespaceBridge::CANONICAL_NAMESPACE, $route );
		}

		// Tell core's client-side nonce refresh which config globals carry a
		// nonce, so one refresh repairs every later call on the page.
		add_filter(
			'gather_grove/core/rest_nonce_globals',
			static function ( array $globals ): array {
				return array_merge(
					$globals,
					[
						'gatherGrove',
						'gatherGroveBooking',
						'gatherGroveLoginConfig',
						'gatherGroveResetConfig',
						'gatherGroveDiscovery',
						'gatherGroveRedeemLanding',
					]
				);
			}
		);
	}

	/**
	 * Registers hooks. Called by Plugin::init().
	 */
	public function init(): void {
		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
	}

	/**
	 * Initialises all route controllers.
	 */
	public function register_routes(): void {
		( new SessionsCalendarController() )->register_routes();
		( new ScheduleFragmentController() )->register_routes();
		( new ClassBrowseFragmentController() )->register_routes();
		( new BookingFormController() )->register_routes();
		( new BookingsController() )->register_routes();
		( new BookingApprovalController() )->register_routes();
		// Add seats to an existing booking (rule 182). Unconditional — group
		// bookings exist in the free build too; the pack rail inside is gated.
		( new SeatsController() )->register_routes();
		// Me + Guests: public tokened waiver-signing page for named guest
		// seats. Unconditional — group bookings exist in the free build too.
		( new GuestWaiverController() )->register_routes();
		// Waiver-reminder signing page for an existing client. Unconditional —
		// a waiver is a free-tier feature, so the way to collect one must be
		// too.
		( new ClientWaiverController() )->register_routes();
		
		// model are stripped from the free build.
		
		( new AppointmentsController() )->register_routes();
		( new ClientsController() )->register_routes();
		
		// free build along with the household invite/selector surfaces.
		
		( new SessionCreditsController() )->register_routes();
		( new InstructorController() )->register_routes();
		( new NotificationsController() )->register_routes();
		
		// from the free WordPress.org build, so its route registration is
		// guarded. (get_or_create_client_by_email moved to ClientService so the
		// free booking flows no longer depend on this controller.)
		
		
		
		
		
		// from the free WordPress.org build, so its route registration is
		
		// controller rides the same gate — approval-gated enrollments only
		// exist where enrollments can be purchased.
		
		
		// are stripped from the free build. Redemption ships as a separate,
		// ungated controller (Phase 2) per Own-Your-Data.
		
		// Redemption is UNGATED + always registered — a downgraded studio's
		// outstanding cards must still redeem (Own-Your-Data, Phase 2).
		( new GiftCardRedeemController() )->register_routes();
		// Monthly statement (rule 243). Ungated: proof of a client's own
		// classes and receipts is their data (Own-Your-Data).
		( new \GatherGrove\Booking\REST\Controllers\StatementController() )->register_routes();
		// Space rentals (rule 232). The controller is not part of every build.
		
		( new WebhookController() )->register_routes();
		( new InvoicesController() )->register_routes();
		( new PromoController() )->register_routes();
		( new WaiversController() )->register_routes();
		( new \GatherGrove\Booking\REST\Controllers\OptionalConsentsController() )->register_routes();
		( new AuthController() )->register_routes();
	}
}
