<?php
/**
 * Registers the ggrove_service custom post type.
 *
 * Services are the appointment/reservation primitive: hair appointments,
 * music lessons, kayak tours, member-gated studio hours. Bookings against
 * services land in gg_sessions with service_id set (class_id NULL) so the
 * existing booking infrastructure (waitlist, refunds, attendance, reports,
 * automation hooks) reuses cleanly. See Stage 3.A of the Appointments arc.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\PostTypes;

defined( 'ABSPATH' ) || exit;

final class ServicePostType {

	public const POST_TYPE = 'ggrove_service';

	/**
	 * Registers hooks. Called by Plugin::init().
	 */
	public function init(): void {
		add_action( 'init', [ $this, 'register' ], 10 );
		add_filter( 'wp_insert_post_empty_content', [ $this, 'allow_empty_title' ], 10, 2 );
	}

	/**
	 * Registers the post type and all associated meta fields.
	 */
	public function register(): void {
		register_post_type(
			self::POST_TYPE,
			[
				'labels'             => $this->labels(),
				'public'             => true,
				'publicly_queryable' => true,
				'show_ui'            => true,
				// Surfaced as a submenu under the Gather Grove main menu
				// (Admin::register_menu_pages). Hiding from the WP top-level
				// admin menu prevents a duplicate "Services" entry.
				'show_in_menu'       => false,
				// Rule 16: Theme Builder support hinges on this being true.
				'show_in_nav_menus'  => true,
				'show_in_rest'       => true,
				'has_archive'        => true,
				'supports'           => [ 'title', 'thumbnail', 'custom-fields' ],
				'menu_icon'          => 'dashicons-calendar-alt',
				'rewrite'            => [
					'slug'       => 'services',
					'with_front' => false,
				],
				'capability_type'    => 'post',
				'map_meta_cap'       => true,
				// Rule 169: one GG cap owns editing, not core edit_posts.
				'capabilities'       => \GatherGrove\Booking\Capabilities::post_type_capabilities( self::POST_TYPE ),
			]
		);

		$this->register_meta();
	}

	// ---------------------------------------------------------------------------
	// Private helpers
	// ---------------------------------------------------------------------------

	private function labels(): array {
		return [
			'name'               => esc_html_x( 'Services', 'post type general name', 'gather-grove-booking' ),
			'singular_name'      => esc_html_x( 'Service', 'post type singular name', 'gather-grove-booking' ),
			'add_new'            => esc_html__( 'Add New', 'gather-grove-booking' ),
			'add_new_item'       => esc_html__( 'Add New Service', 'gather-grove-booking' ),
			'edit_item'          => esc_html__( 'Edit Service', 'gather-grove-booking' ),
			'new_item'           => esc_html__( 'New Service', 'gather-grove-booking' ),
			'view_item'          => esc_html__( 'View Service', 'gather-grove-booking' ),
			'search_items'       => esc_html__( 'Search Services', 'gather-grove-booking' ),
			'not_found'          => esc_html__( 'No services found.', 'gather-grove-booking' ),
			'not_found_in_trash' => esc_html__( 'No services found in Trash.', 'gather-grove-booking' ),
			'all_items'          => esc_html__( 'All Services', 'gather-grove-booking' ),
			'menu_name'          => esc_html__( 'Services', 'gather-grove-booking' ),
			'name_admin_bar'     => esc_html__( 'Service', 'gather-grove-booking' ),
		];
	}

	private function register_meta(): void {
		$post_type = self::POST_TYPE;
		$auth_cb   = [ $this, 'auth_callback' ];
		$common    = [
			'single'        => true,
			'show_in_rest'  => true,
			'auth_callback' => $auth_cb,
		];

		// ---------------------------------------------------------------
		// Description (public-facing; read by the Service Description tag)
		// ---------------------------------------------------------------
		register_post_meta( $post_type, 'gg_service_description', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'Public service description. Shown on the service page and in the Service Description dynamic tag.', 'gather-grove-booking' ),
			// Rich text (wp_editor, v1.24.0) — keep safe HTML; sanitize_textarea_field
			// stripped it on every save and reverted to plain text. v1.25.0 fix.
			'sanitize_callback' => 'wp_kses_post',
		] ) );

		// ---------------------------------------------------------------
		// Pricing
		// ---------------------------------------------------------------
		register_post_meta( $post_type, 'gg_service_price', array_merge( $common, [
			'type'              => 'number',
			'description'       => __( 'Base price per appointment.', 'gather-grove-booking' ),
			'sanitize_callback' => function ( $v ) {
				return number_format( round( (float) $v, 2 ), 2, '.', '' );
			},
		] ) );

		// ---------------------------------------------------------------
		// Slot dimensions (apply to every availability row)
		// ---------------------------------------------------------------
		register_post_meta( $post_type, 'gg_service_duration_min', array_merge( $common, [
			'type'              => 'integer',
			'description'       => __( 'Slot length in minutes. Applies to every availability row.', 'gather-grove-booking' ),
			'sanitize_callback' => 'absint',
		] ) );

		register_post_meta( $post_type, 'gg_service_interval_min', array_merge( $common, [
			'type'              => 'integer',
			'description'       => __( 'Time between slot start times in minutes. Defaults to slot length (back-to-back slots).', 'gather-grove-booking' ),
			'sanitize_callback' => 'absint',
		] ) );

		register_post_meta( $post_type, 'gg_service_capacity', array_merge( $common, [
			'type'              => 'integer',
			'description'       => __( 'Default seats per slot (1 for 1:1, >1 for tours/group reservations).', 'gather-grove-booking' ),
			'sanitize_callback' => 'absint',
		] ) );

		register_post_meta( $post_type, 'gg_service_buffer_before_min', array_merge( $common, [
			'type'              => 'integer',
			'description'       => __( 'Prep buffer before each slot in minutes.', 'gather-grove-booking' ),
			'sanitize_callback' => 'absint',
		] ) );

		register_post_meta( $post_type, 'gg_service_buffer_after_min', array_merge( $common, [
			'type'              => 'integer',
			'description'       => __( 'Cleanup buffer after each slot in minutes.', 'gather-grove-booking' ),
			'sanitize_callback' => 'absint',
		] ) );

		// ---------------------------------------------------------------
		// Resource bindings (mirrored from ggrove_class meta)
		// ---------------------------------------------------------------
		register_post_meta( $post_type, 'gg_service_instructor_id', array_merge( $common, [
			'type'              => 'integer',
			'description'       => __( 'Primary instructor / provider ggrove_instructor post ID.', 'gather-grove-booking' ),
			'sanitize_callback' => 'absint',
		] ) );

		register_post_meta( $post_type, 'gg_service_location_id', array_merge( $common, [
			'type'              => 'integer',
			'description'       => __( 'ggrove_location post ID.', 'gather-grove-booking' ),
			'sanitize_callback' => 'absint',
		] ) );

		register_post_meta( $post_type, 'gg_service_room_id', array_merge( $common, [
			'type'              => 'integer',
			'description'       => __( 'Optional ggrove_room post ID. NULL = no room assigned.', 'gather-grove-booking' ),
			'sanitize_callback' => 'absint',
		] ) );

		// ---------------------------------------------------------------
		// Booking Rules (reuses class-level conventions)
		// ---------------------------------------------------------------
		register_post_meta( $post_type, 'gg_service_requires_approval', array_merge( $common, [
			'type'              => 'integer',
			'description'       => __( 'Bookings must be approved before they are confirmed.', 'gather-grove-booking' ),
			'sanitize_callback' => 'absint',
		] ) );

		register_post_meta( $post_type, 'gg_service_allow_balance_overdraft', array_merge( $common, [
			'type'              => 'integer',
			'description'       => __( 'Allow clients to book even when their studio credit balance is insufficient (book now, pay later).', 'gather-grove-booking' ),
			'sanitize_callback' => 'absint',
		] ) );

		// Application gate (workspace spec §5.1). A Gather Grove Forms uuid;
		// empty = no application required. Read by ApplicationGateService.
		register_post_meta( $post_type, 'gg_service_application_form', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'GG Forms form uuid gating this service behind an approved application. Empty = no gate.', 'gather-grove-booking' ),
			'sanitize_callback' => 'sanitize_text_field',
		] ) );

		register_post_meta( $post_type, 'gg_service_application_page_url', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'The page embedding the application form — the Apply CTA destination. Empty = notice without a link.', 'gather-grove-booking' ),
			'sanitize_callback' => 'esc_url_raw',
		] ) );

		// Pre-booking intake (docs/intake-forms-spec.md). A Gather Grove Forms
		// uuid; empty = no intake required. Read by IntakeService.
		register_post_meta( $post_type, 'gg_service_intake_form', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'GG Forms form uuid answered as part of booking this service. Empty = no intake.', 'gather-grove-booking' ),
			'sanitize_callback' => 'sanitize_text_field',
		] ) );

		register_post_meta( $post_type, 'gg_service_intake_page_url', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'The page embedding the intake form standalone — the hosted-checkout redirect target. Empty = inline only.', 'gather-grove-booking' ),
			'sanitize_callback' => 'esc_url_raw',
		] ) );

		// ---------------------------------------------------------------
		// Deposits (Stage 3.D — rule 127). Stripe-only at the booking
		// step; balance + free continue to pay full amount.
		// ---------------------------------------------------------------
		register_post_meta( $post_type, 'gg_service_deposit_type', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'Deposit type: none|percent|fixed.', 'gather-grove-booking' ),
			'sanitize_callback' => function ( $v ) {
				$v = sanitize_key( (string) $v );
				return in_array( $v, [ 'none', 'percent', 'fixed' ], true ) ? $v : 'none';
			},
		] ) );

		register_post_meta( $post_type, 'gg_service_deposit_value', array_merge( $common, [
			'type'              => 'number',
			'description'       => __( 'Deposit value: percent (0-100) or fixed amount in service currency.', 'gather-grove-booking' ),
			'sanitize_callback' => function ( $v ) {
				return number_format( max( 0.0, round( (float) $v, 2 ) ), 2, '.', '' );
			},
		] ) );

		// ---------------------------------------------------------------
		// Custom Labels (Stage 3.F — rule 127). Per-service overrides for
		// LabelHelper. Blank → fall back to the global setting.
		// ---------------------------------------------------------------
		register_post_meta( $post_type, 'gg_service_label_singular', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'Per-service singular label override (e.g. "Massage" instead of "Appointment").', 'gather-grove-booking' ),
			'sanitize_callback' => 'sanitize_text_field',
		] ) );

		register_post_meta( $post_type, 'gg_service_label_plural', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'Per-service plural label override.', 'gather-grove-booking' ),
			'sanitize_callback' => 'sanitize_text_field',
		] ) );

		// Cancellation policy text — surfaced in the confirmation email
		// + the public widget. Free-form for now; structured rules
		// (e.g. time-windowed refund tiers) can layer on later.
		register_post_meta( $post_type, 'gg_service_cancellation_policy', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'Free-form cancellation policy text.', 'gather-grove-booking' ),
			'sanitize_callback' => 'sanitize_textarea_field',
		] ) );

		register_post_meta( $post_type, 'gg_service_required_waiver', array_merge( $common, [
			'type'              => 'integer',
			'description'       => __( 'Optional service-specific waiver ggrove_waiver post ID.', 'gather-grove-booking' ),
			'sanitize_callback' => 'absint',
		] ) );

		// Membership-required is stored as a flat array of ggrove_package IDs
		// (matches gg_class_membership_required convention from rule 58).
		register_post_meta( $post_type, 'gg_service_membership_required', array_merge( $common, [
			'type'              => 'array',
			'description'       => __( 'Restrict to members on one of these ggrove_package IDs.', 'gather-grove-booking' ),
			'single'            => true,
			'show_in_rest'      => [
				'schema' => [
					'type'  => 'array',
					'items' => [ 'type' => 'integer' ],
				],
			],
		] ) );
	}

	// ---------------------------------------------------------------------------
	// Auth callback
	// ---------------------------------------------------------------------------

	/**
	 * Services are managed by anyone who can manage classes.
	 *
	 * @param bool   $allowed  Whether the user can edit meta.
	 * @param string $meta_key The meta key being checked.
	 * @param int    $post_id  The post ID.
	 */
	public function auth_callback( bool $allowed, string $meta_key, int $post_id ): bool {
		return current_user_can( \GatherGrove\Booking\Capabilities::MANAGE_CATALOG, $post_id );
	}

	/**
	 * Tells WordPress to never block publishing for this post type due to
	 * empty content/title.
	 *
	 * @param bool  $maybe_empty Whether WP considers the post empty.
	 * @param array $postarr     Array of post data.
	 */
	public function allow_empty_title( bool $maybe_empty, array $postarr ): bool {
		if ( isset( $postarr['post_type'] ) && $postarr['post_type'] === self::POST_TYPE ) {
			return false;
		}
		return $maybe_empty;
	}
}
