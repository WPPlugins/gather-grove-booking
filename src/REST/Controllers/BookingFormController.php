<?php
/**
 * REST controller — returns the gate-aware booking-form HTML for the booking
 * modal (Modal Arc, Phase 3a A1b + A2a).
 *
 * Routes:
 *   GET /gather-grove/v1/booking-form?session_id=X[&wl=Y&t=Z]   (class booking)
 *   GET /gather-grove/v1/booking-form?service=<slug|id>          (appointment)
 *
 * Public (no auth) — the booking form itself shows the right gate panel
 * (login-required / membership-required / waitlist / guest-inline) based on
 * the viewer, exactly as the on-page BookingFormWidget / AppointmentBookingWidget
 * do. The form's own submit still goes to the existing /bookings or
 * /appointments endpoint with its REST nonce, so this endpoint only renders
 * markup; it never mutates anything.
 *
 * Returns:
 *   {
 *     "html":     "<div class=gg-booking-widget-inner>…</div>",
 *     "title":    "Sunrise Vinyasa",          // dialog heading
 *     "config":   { dropinPrice, sessionClassId, … },  // merged into
 *                                                       // window.gatherGroveBooking
 *     "packages": [ … ]                        // window.gatherGroveBookingPackages
 *   }
 *
 * The modal host fetches this, merges config + packages, injects html, then
 * runs window.GGBookingForm.mount() to wire Stripe + the submit handler.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\REST\Controllers;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Elementor\Widgets\AppointmentBookingWidget;
use GatherGrove\Booking\Elementor\Widgets\BookingFormWidget;
use GatherGrove\Booking\Models\Session;
use GatherGrove\Booking\Models\Waitlist;

final class BookingFormController {

	private const NAMESPACE = 'gather-grove/v1';

	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/booking-form',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_form' ],
					'permission_callback' => '__return_true',
					'args'                => [
						// Class booking: accepts the legacy int id OR the uuid
						// public handle (rule 143) — resolved server-side below.
						// Optional now that ?service= is also accepted; exactly
						// one of session_id / service must be present.
						'session_id' => [ 'required' => false, 'sanitize_callback' => 'sanitize_text_field', 'default' => '' ],
						'wl'         => [ 'required' => false, 'sanitize_callback' => 'sanitize_text_field', 'default' => '' ],
						't'          => [ 'required' => false, 'sanitize_callback' => 'sanitize_text_field', 'default' => '' ],
						// Appointment booking (Modal Arc A2a): a ggrove_service slug
						// or post ID.
						'service'    => [ 'required' => false, 'sanitize_callback' => 'sanitize_text_field', 'default' => '' ],
						// Date-picker overrides passed through so the popup honours
						// the opening widget's Date Picker Style (rule 147 A1b).
						'date_view'       => [ 'required' => false, 'sanitize_callback' => 'sanitize_text_field', 'default' => '' ],
						'calendar_layout' => [ 'required' => false, 'sanitize_callback' => 'sanitize_text_field', 'default' => '' ],
						// Placed "Modal host" widget identity → the popup inherits its
						// saved content settings (toggles / labels / button text /
						// success message), not just its Style CSS.
						'host_post'       => [ 'required' => false, 'sanitize_callback' => 'absint', 'default' => 0 ],
						'host_el'         => [ 'required' => false, 'sanitize_callback' => 'sanitize_text_field', 'default' => '' ],
						// One of the service's lengths (Slots\ServiceLengths) —
						// the popup re-renders for it when the client picks one.
						'length'          => [ 'required' => false, 'sanitize_callback' => 'absint', 'default' => 0 ],
					],
				],
			]
		);
	}

	/**
	 * GET /gather-grove/v1/booking-form
	 */
	public function get_form( \WP_REST_Request $request ): \WP_REST_Response {
		// Placed Modal-host widget identity (optional) — Elementor element ids are
		// short alphanumeric tokens; strip anything else defensively.
		$host_post = absint( $request->get_param( 'host_post' ) );
		$host_el   = (string) preg_replace( '/[^A-Za-z0-9]/', '', (string) $request->get_param( 'host_el' ) );

		// Appointment path takes precedence when a service is named.
		$service_raw = trim( (string) $request->get_param( 'service' ) );
		if ( '' !== $service_raw ) {
			return $this->get_appointment_form(
				$service_raw,
				[
					'date_view'       => (string) $request->get_param( 'date_view' ),
					'calendar_layout' => (string) $request->get_param( 'calendar_layout' ),
					'gg_length'       => absint( $request->get_param( 'length' ) ),
				],
				$host_post,
				$host_el
			);
		}

		$session_id = Session::resolve_handle( $request->get_param( 'session_id' ) );

		// A session whose class is not published is indistinguishable from a
		// session that does not exist: same 404, same body. Without this, an
		// id-walker could tell "hidden session here" (the widget's not-found
		// notice at 200) apart from "nothing here" (404) — a draft-class
		// existence oracle (wp.org Round 8 follow-up). The widget's own
		// fetch_session() publish gate stays as the defence in depth.
		if ( $session_id > 0 ) {
			global $wpdb;
			$class_status = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT p.post_status
					 FROM %i s
					 INNER JOIN {$wpdb->posts} p ON s.class_id = p.ID
					 WHERE s.id = %d",
					\GatherGrove\Booking\Models\DbTables::sessions(),
					$session_id
				)
			);
			if ( 'publish' !== $class_status ) {
				$session_id = 0;
			}
		}

		if ( $session_id <= 0 ) {
			return new \WP_REST_Response(
				[
					'html'     => '<div class="gg-booking-widget-inner"><div class="gg-booking-notice gg-booking-notice--error">'
						. esc_html__( 'Session not found.', 'gather-grove-booking' )
						. '</div></div>',
					'title'    => '',
					'config'   => new \stdClass(),
					'packages' => [],
				],
				404
			);
		}

		// Signed waitlist offer (?wl=&t=) — same contract as the on-page form
		// (rule 91). resolve_handle accepts int or uuid; blank => 0.
		$wl_raw   = (string) $request->get_param( 'wl' );
		$wl_id    = '' !== $wl_raw ? Waitlist::resolve_handle( $wl_raw ) : 0;
		$wl_token = (string) $request->get_param( 't' );

		$fragment = BookingFormWidget::render_form_fragment( $session_id, $wl_id, $wl_token, $host_post, $host_el );

		return rest_ensure_response(
			[
				'html'     => $fragment['html'],
				'title'    => $fragment['title'],
				// Empty config encodes as {} not [] so the JS merge is clean.
				'config'   => empty( $fragment['config'] ) ? new \stdClass() : $fragment['config'],
				'packages' => $fragment['packages'],
			]
		);
	}

	/**
	 * Resolves a ggrove_service slug (or numeric ID) and returns its appointment
	 * form fragment. Per-service data rides on the form's data-* attributes,
	 * so the config envelope is empty (still {} not [] for a clean JS merge).
	 */
	private function get_appointment_form( string $service_raw, array $overrides = [], int $host_post = 0, string $host_el = '' ): \WP_REST_Response {
		$service_id = ctype_digit( $service_raw )
			? (int) $service_raw
			: $this->resolve_service_by_slug( $service_raw );

		$service = $service_id > 0 ? get_post( $service_id ) : null;
		if ( ! $service || 'ggrove_service' !== $service->post_type || 'publish' !== $service->post_status ) {
			return new \WP_REST_Response(
				[
					'html'     => '<div class="gg-booking-widget-inner"><div class="gg-booking-notice gg-booking-notice--error">'
						. esc_html__( 'Service not available.', 'gather-grove-booking' )
						. '</div></div>',
					'title'    => '',
					'config'   => new \stdClass(),
					'packages' => [],
				],
				404
			);
		}

		$fragment = AppointmentBookingWidget::render_form_fragment( $service_id, $overrides, $host_post, $host_el );

		return rest_ensure_response(
			[
				'html'     => $fragment['html'],
				'title'    => $fragment['title'],
				'config'   => empty( $fragment['config'] ) ? new \stdClass() : $fragment['config'],
				'packages' => $fragment['packages'],
			]
		);
	}

	/**
	 * Maps a published ggrove_service post slug to its ID, or 0 when none match.
	 */
	private function resolve_service_by_slug( string $slug ): int {
		$post = get_page_by_path( sanitize_title( $slug ), OBJECT, 'ggrove_service' );
		return ( $post instanceof \WP_Post ) ? (int) $post->ID : 0;
	}
}
