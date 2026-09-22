<?php
/**
 * REST controller for invoice management.
 *
 * Routes (namespace: gather-grove/v1):
 *   GET    /invoices                    — list invoices (admin)
 *   POST   /invoices                    — create invoice (admin)
 *   GET    /invoices/(?P<id>\d+)        — get single invoice (admin)
 *   PUT    /invoices/(?P<id>\d+)        — update invoice (admin)
 *   POST   /invoices/(?P<id>\d+)/send   — send invoice email (admin)
 *   GET    /invoices/(?P<id>\d+)/public — public token-validated view
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\REST\Controllers;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\Invoice;
use GatherGrove\Booking\PostTypes\InvoicePostType;
use GatherGrove\Booking\Services\InvoiceService;

final class InvoicesController {

	private const NAMESPACE = 'gather-grove/v1';

	public function register_routes(): void {
		$id_arg = [
			'validate_callback' => fn( $v ) => is_numeric( $v ) && (int) $v > 0,
			'sanitize_callback' => 'absint',
		];

		register_rest_route( self::NAMESPACE, '/invoices', [
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'list_invoices' ],
				'permission_callback' => [ $this, 'can_manage' ],
				'args'                => [
					'status'    => [
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
						'default'           => 'any',
					],
					'client_id' => [
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
						'default'           => 0,
					],
					'per_page'  => [
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
						'default'           => 20,
					],
					'page'      => [
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
						'default'           => 1,
					],
				],
			],
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'create_invoice' ],
				'permission_callback' => [ $this, 'can_manage' ],
				'args'                => $this->get_create_args(),
			],
		] );

		register_rest_route( self::NAMESPACE, '/invoices/(?P<id>\d+)', [
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_invoice' ],
				'permission_callback' => [ $this, 'can_manage' ],
				'args'                => [ 'id' => $id_arg ],
			],
			[
				'methods'             => 'PUT',
				'callback'            => [ $this, 'update_invoice' ],
				'permission_callback' => [ $this, 'can_manage' ],
				'args'                => array_merge( [ 'id' => $id_arg ], $this->get_update_args() ),
			],
		] );

		register_rest_route( self::NAMESPACE, '/invoices/(?P<id>\d+)/send', [
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'send_invoice' ],
				'permission_callback' => [ $this, 'can_manage' ],
				'args'                => [ 'id' => $id_arg ],
			],
		] );

		register_rest_route( self::NAMESPACE, '/invoices/(?P<id>\d+)/public', [
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_public_invoice' ],
				'permission_callback' => '__return_true',
				'args'                => [
					'id'    => $id_arg,
					'token' => [
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					],
				],
			],
		] );
	}

	// ---------------------------------------------------------------------------
	// Permission callback
	// ---------------------------------------------------------------------------

	public function can_manage(): bool {
		return current_user_can( 'gg_manage_bookings' );
	}

	// ---------------------------------------------------------------------------
	// Callbacks
	// ---------------------------------------------------------------------------

	public function list_invoices( \WP_REST_Request $request ): \WP_REST_Response {
		$result = Invoice::query( [
			'status'    => $request->get_param( 'status' ),
			'client_id' => $request->get_param( 'client_id' ),
			'per_page'  => $request->get_param( 'per_page' ),
			'paged'     => $request->get_param( 'page' ),
		] );

		$items = array_map( [ $this, 'prepare_invoice' ], $result['items'] );

		$response = new \WP_REST_Response( $items );
		$response->header( 'X-WP-Total', (string) $result['total'] );

		return $response;
	}

	public function create_invoice( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$result = InvoiceService::create_invoice(
			$request->get_param( 'client_id' ),
			(float) $request->get_param( 'amount' ),
			(string) $request->get_param( 'description' ),
			(string) $request->get_param( 'linked_type' ),
			(int) $request->get_param( 'linked_id' ),
			$request->get_param( 'expires_days' ) > 0 ? (int) $request->get_param( 'expires_days' ) : null
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$invoice = Invoice::find( $result );

		return new \WP_REST_Response( $this->prepare_invoice( $invoice ), 201 );
	}

	public function get_invoice( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$invoice = Invoice::find( $request->get_param( 'id' ) );
		if ( ! $invoice ) {
			return new \WP_Error( 'gg_not_found', __( 'Invoice not found.', 'gather-grove-booking' ), [ 'status' => 404 ] );
		}

		return new \WP_REST_Response( $this->prepare_invoice( $invoice ) );
	}

	public function update_invoice( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$invoice = Invoice::find( $request->get_param( 'id' ) );
		if ( ! $invoice ) {
			return new \WP_Error( 'gg_not_found', __( 'Invoice not found.', 'gather-grove-booking' ), [ 'status' => 404 ] );
		}

		if ( Invoice::is_terminal( $invoice->post_status ) ) {
			return new \WP_Error(
				'gg_invoice_terminal',
				__( 'Paid, expired, or voided invoices cannot be modified.', 'gather-grove-booking' ),
				[ 'status' => 400 ]
			);
		}

		$params = $request->get_json_params();

		if ( isset( $params['description'] ) ) {
			wp_update_post( [
				'ID'           => $invoice->id,
				'post_content' => sanitize_textarea_field( $params['description'] ),
			] );
		}

		if ( isset( $params['expires_at'] ) ) {
			update_post_meta( $invoice->id, 'gg_invoice_expires_at', sanitize_text_field( $params['expires_at'] ) );
		}

		if ( isset( $params['linked_type'] ) ) {
			$allowed = [ 'package', 'membership', 'booking', '' ];
			$type    = sanitize_key( $params['linked_type'] );
			if ( in_array( $type, $allowed, true ) ) {
				update_post_meta( $invoice->id, 'gg_invoice_linked_type', $type );
			}
		}

		if ( isset( $params['linked_id'] ) ) {
			update_post_meta( $invoice->id, 'gg_invoice_linked_id', absint( $params['linked_id'] ) );
		}

		$updated = Invoice::find( $invoice->id );

		return new \WP_REST_Response( $this->prepare_invoice( $updated ) );
	}

	public function send_invoice( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$result = InvoiceService::send_invoice_email( $request->get_param( 'id' ) );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$invoice = Invoice::find( $request->get_param( 'id' ) );

		return new \WP_REST_Response( $this->prepare_invoice( $invoice ) );
	}

	public function get_public_invoice( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$invoice_id = $request->get_param( 'id' );
		$token      = $request->get_param( 'token' );

		if ( ! InvoiceService::validate_token( $invoice_id, $token ) ) {
			return new \WP_Error( 'gg_invalid_token', __( 'Invalid or expired link.', 'gather-grove-booking' ), [ 'status' => 403 ] );
		}

		$invoice = Invoice::find( $invoice_id );
		if ( ! $invoice ) {
			return new \WP_Error( 'gg_not_found', __( 'Invoice not found.', 'gather-grove-booking' ), [ 'status' => 404 ] );
		}

		return new \WP_REST_Response( [
			'invoice_number' => $invoice->gg_invoice_number,
			'amount'         => $invoice->gg_invoice_amount,
			'description'    => $invoice->post_content,
			'status'         => $invoice->post_status,
			'status_label'   => Invoice::status_label( $invoice->post_status ),
			'payment_url'    => $invoice->gg_invoice_stripe_link_url,
			'expires_at'     => $invoice->gg_invoice_expires_at,
			'is_paid'        => InvoicePostType::STATUS_PAID === $invoice->post_status,
			'is_expired'     => InvoicePostType::STATUS_EXPIRED === $invoice->post_status,
		] );
	}

	// ---------------------------------------------------------------------------
	// Args definitions
	// ---------------------------------------------------------------------------

	private function get_create_args(): array {
		return [
			'client_id'   => [
				'type'              => 'integer',
				'required'          => true,
				'sanitize_callback' => 'absint',
			],
			'amount'      => [
				'type'              => 'number',
				'required'          => true,
				'sanitize_callback' => 'floatval',
			],
			'description' => [
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => 'sanitize_textarea_field',
			],
			'linked_type' => [
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => 'sanitize_key',
			],
			'linked_id'   => [
				'type'              => 'integer',
				'default'           => 0,
				'sanitize_callback' => 'absint',
			],
			'expires_days' => [
				'type'              => 'integer',
				'default'           => 0,
				'sanitize_callback' => 'absint',
			],
		];
	}

	private function get_update_args(): array {
		return [
			'description' => [
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_textarea_field',
			],
			'expires_at'  => [
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			],
			'linked_type' => [
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_key',
			],
			'linked_id'   => [
				'type'              => 'integer',
				'sanitize_callback' => 'absint',
			],
		];
	}

	// ---------------------------------------------------------------------------
	// Response preparation
	// ---------------------------------------------------------------------------

	private function prepare_invoice( ?object $invoice ): array {
		if ( ! $invoice ) {
			return [];
		}

		$user = get_userdata( $invoice->gg_invoice_client_id );

		return [
			'id'              => $invoice->id,
			'invoice_number'  => $invoice->gg_invoice_number,
			'amount'          => $invoice->gg_invoice_amount,
			'status'          => $invoice->post_status,
			'status_label'    => Invoice::status_label( $invoice->post_status ),
			'description'     => $invoice->post_content,
			'client_id'       => $invoice->gg_invoice_client_id,
			'client_name'     => $user ? $user->display_name : '',
			'client_email'    => $user ? $user->user_email : '',
			'linked_type'     => $invoice->gg_invoice_linked_type,
			'linked_id'       => $invoice->gg_invoice_linked_id,
			'payment_url'     => $invoice->gg_invoice_stripe_link_url,
			'expires_at'      => $invoice->gg_invoice_expires_at,
			'sent_at'         => $invoice->gg_invoice_sent_at,
			'paid_at'         => $invoice->gg_invoice_paid_at,
			'created_at'      => $invoice->post_date,
		];
	}
}
