<?php
/**
 * Registers the ggrove_invoice custom post type and custom post statuses.
 *
 * Invoices are admin-created payment requests sent to clients via
 * Stripe Payment Links. They follow a lifecycle: draft → sent → paid,
 * with expired and void as terminal states.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\PostTypes;

defined( 'ABSPATH' ) || exit;

final class InvoicePostType {

	public const POST_TYPE = 'ggrove_invoice';

	public const STATUS_DRAFT       = 'gg_draft';
	public const STATUS_SENT        = 'gg_sent';
	public const STATUS_PAID        = 'gg_paid';
	public const STATUS_EXPIRED     = 'gg_expired';
	public const STATUS_VOID        = 'gg_void';
	public const STATUS_SEND_FAILED = 'gg_send_failed';

	/**
	 * What an invoice can be linked to (gg_invoice_linked_type). Paying the
	 * invoice fulfils the link (InvoiceService::maybe_fulfill). 'enrollment'
	 * (1.187.0) settles a whole invoiced course; 'seats' settles the seats
	 * added to a booking (rule 182 — AddSeatsInvoice, linked id = the booking).
	 */
	public const LINKED_TYPES = [ 'package', 'membership', 'booking', 'enrollment', 'seats', 'rental', '' ];

	/**
	 * Registers hooks. Called by Plugin::init().
	 */
	public function init(): void {
		add_action( 'init', [ $this, 'register' ], 10 );
		add_action( 'init', [ $this, 'register_statuses' ], 1 );
	}

	/**
	 * Registers the post type and all associated meta fields.
	 */
	public function register(): void {
		register_post_type(
			self::POST_TYPE,
			[
				'labels'              => $this->labels(),
				'public'              => false,
				'show_ui'             => true,
				'show_in_menu'        => false,
				'show_in_rest'        => true,
				'show_in_nav_menus'   => true,
				'has_archive'         => false,
				'supports'            => [ 'title' ],
				'menu_icon'           => 'dashicons-media-text',
				'rewrite'             => false,
				'capability_type'     => 'post',
				'map_meta_cap'        => true,
			]
		);

		$this->register_meta();
	}

	/**
	 * Registers custom post statuses for the invoice lifecycle.
	 */
	public function register_statuses(): void {
		register_post_status( self::STATUS_DRAFT, [
			'label'                     => _x( 'Draft', 'invoice status', 'gather-grove-booking' ),
			'public'                    => false,
			'exclude_from_search'       => true,
			'show_in_admin_all_list'    => true,
			'show_in_admin_status_list' => true,
			/* translators: %s: count of draft invoices */
			'label_count'               => _n_noop(
				'Draft <span class="count">(%s)</span>',
				'Draft <span class="count">(%s)</span>',
				'gather-grove-booking'
			),
		] );

		register_post_status( self::STATUS_SENT, [
			'label'                     => _x( 'Sent', 'invoice status', 'gather-grove-booking' ),
			'public'                    => false,
			'exclude_from_search'       => true,
			'show_in_admin_all_list'    => true,
			'show_in_admin_status_list' => true,
			'label_count'               =>
				/* translators: %s: number of invoices */
				_n_noop(
					'Sent <span class="count">(%s)</span>',
					'Sent <span class="count">(%s)</span>',
					'gather-grove-booking'
				),
		] );

		register_post_status( self::STATUS_PAID, [
			'label'                     => _x( 'Paid', 'invoice status', 'gather-grove-booking' ),
			'public'                    => false,
			'exclude_from_search'       => true,
			'show_in_admin_all_list'    => true,
			'show_in_admin_status_list' => true,
			'label_count'               =>
				/* translators: %s: number of invoices */
				_n_noop(
					'Paid <span class="count">(%s)</span>',
					'Paid <span class="count">(%s)</span>',
					'gather-grove-booking'
				),
		] );

		register_post_status( self::STATUS_EXPIRED, [
			'label'                     => _x( 'Expired', 'invoice status', 'gather-grove-booking' ),
			'public'                    => false,
			'exclude_from_search'       => true,
			'show_in_admin_all_list'    => true,
			'show_in_admin_status_list' => true,
			'label_count'               =>
				/* translators: %s: number of invoices */
				_n_noop(
					'Expired <span class="count">(%s)</span>',
					'Expired <span class="count">(%s)</span>',
					'gather-grove-booking'
				),
		] );

		register_post_status( self::STATUS_VOID, [
			'label'                     => _x( 'Void', 'invoice status', 'gather-grove-booking' ),
			'public'                    => false,
			'exclude_from_search'       => true,
			'show_in_admin_all_list'    => true,
			'show_in_admin_status_list' => true,
			'label_count'               =>
				/* translators: %s: number of invoices */
				_n_noop(
					'Void <span class="count">(%s)</span>',
					'Void <span class="count">(%s)</span>',
					'gather-grove-booking'
				),
		] );

		register_post_status( self::STATUS_SEND_FAILED, [
			'label'                     => _x( 'Send Failed', 'invoice status', 'gather-grove-booking' ),
			'public'                    => false,
			'exclude_from_search'       => true,
			'show_in_admin_all_list'    => true,
			'show_in_admin_status_list' => true,
			'label_count'               =>
				/* translators: %s: number of invoices */
				_n_noop(
					'Send Failed <span class="count">(%s)</span>',
					'Send Failed <span class="count">(%s)</span>',
					'gather-grove-booking'
				),
		] );
	}

	// ---------------------------------------------------------------------------
	// Private helpers
	// ---------------------------------------------------------------------------

	private function labels(): array {
		return [
			'name'               => esc_html_x( 'Invoices', 'post type general name', 'gather-grove-booking' ),
			'singular_name'      => esc_html_x( 'Invoice', 'post type singular name', 'gather-grove-booking' ),
			'add_new'            => esc_html__( 'Add New', 'gather-grove-booking' ),
			'add_new_item'       => esc_html__( 'Add New Invoice', 'gather-grove-booking' ),
			'edit_item'          => esc_html__( 'Edit Invoice', 'gather-grove-booking' ),
			'new_item'           => esc_html__( 'New Invoice', 'gather-grove-booking' ),
			'view_item'          => esc_html__( 'View Invoice', 'gather-grove-booking' ),
			'search_items'       => esc_html__( 'Search Invoices', 'gather-grove-booking' ),
			'not_found'          => esc_html__( 'No invoices found.', 'gather-grove-booking' ),
			'not_found_in_trash' => esc_html__( 'No invoices found in Trash.', 'gather-grove-booking' ),
			'all_items'          => esc_html__( 'All Invoices', 'gather-grove-booking' ),
			'menu_name'          => esc_html__( 'Invoices', 'gather-grove-booking' ),
			'name_admin_bar'     => esc_html__( 'Invoice', 'gather-grove-booking' ),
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

		register_post_meta( $post_type, 'gg_invoice_number', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'Sequential invoice number, e.g. INV-2026-0001.', 'gather-grove-booking' ),
			'sanitize_callback' => 'sanitize_text_field',
		] ) );

		register_post_meta( $post_type, 'gg_invoice_amount', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'Invoice total as a decimal string.', 'gather-grove-booking' ),
			'sanitize_callback' => [ $this, 'sanitize_amount' ],
		] ) );

		register_post_meta( $post_type, 'gg_invoice_client_id', array_merge( $common, [
			'type'              => 'integer',
			'description'       => __( 'WordPress user ID of the invoice recipient.', 'gather-grove-booking' ),
			'sanitize_callback' => 'absint',
		] ) );

		register_post_meta( $post_type, 'gg_invoice_stripe_price_id', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'Stripe Price object ID.', 'gather-grove-booking' ),
			'sanitize_callback' => 'sanitize_text_field',
		] ) );

		register_post_meta( $post_type, 'gg_invoice_stripe_link_id', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'Stripe Payment Link ID.', 'gather-grove-booking' ),
			'sanitize_callback' => 'sanitize_text_field',
		] ) );

		register_post_meta( $post_type, 'gg_invoice_stripe_link_url', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'Shareable Stripe Payment Link URL.', 'gather-grove-booking' ),
			'sanitize_callback' => 'esc_url_raw',
		] ) );

		register_post_meta( $post_type, 'gg_invoice_linked_type', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'Linked object type: package, membership, or booking.', 'gather-grove-booking' ),
			'sanitize_callback' => [ $this, 'sanitize_linked_type' ],
		] ) );

		register_post_meta( $post_type, 'gg_invoice_linked_id', array_merge( $common, [
			'type'              => 'integer',
			'description'       => __( 'Post or row ID of the linked object.', 'gather-grove-booking' ),
			'sanitize_callback' => 'absint',
		] ) );

		register_post_meta( $post_type, 'gg_invoice_expires_at', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'UTC datetime when the invoice expires.', 'gather-grove-booking' ),
			'sanitize_callback' => 'sanitize_text_field',
		] ) );

		register_post_meta( $post_type, 'gg_invoice_sent_at', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'UTC datetime when the invoice was first sent.', 'gather-grove-booking' ),
			'sanitize_callback' => 'sanitize_text_field',
		] ) );

		register_post_meta( $post_type, 'gg_invoice_paid_at', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'UTC datetime when the invoice was paid.', 'gather-grove-booking' ),
			'sanitize_callback' => 'sanitize_text_field',
		] ) );
	}

	// ---------------------------------------------------------------------------
	// Sanitization callbacks
	// ---------------------------------------------------------------------------

	public function sanitize_amount( mixed $value ): string {
		return number_format( max( 0.0, (float) $value ), 2, '.', '' );
	}

	public function sanitize_linked_type( mixed $value ): string {
		$value = sanitize_text_field( (string) $value );
		return in_array( $value, self::LINKED_TYPES, true ) ? $value : '';
	}

	// ---------------------------------------------------------------------------
	// Auth callback
	// ---------------------------------------------------------------------------

	public function auth_callback( bool $allowed, string $meta_key, int $post_id ): bool {
		return current_user_can( 'gg_manage_bookings', $post_id );
	}
}
