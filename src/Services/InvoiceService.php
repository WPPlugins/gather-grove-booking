<?php
/**
 * Invoice management service.
 *
 * Handles creation, Stripe Payment Link generation, email delivery,
 * payment completion with auto-fulfillment, and expiration.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Models\Invoice;
use GatherGrove\Booking\Notifications\InvoiceEmail;
use GatherGrove\Booking\PostTypes\InvoicePostType;
use GatherGrove\Booking\Utilities\Logger;
use GatherGrove\Booking\Services\ClientService;

final class InvoiceService {

	// ---------------------------------------------------------------------------
	// One-time repair
	// ---------------------------------------------------------------------------

	/**
	 * One-time repair: corrects any ggrove_invoice posts stored with a built-in
	 * WP status instead of the correct custom status.
	 *
	 * This can happen if wp_insert_post() was called before register_post_status()
	 * had fired, causing WP to silently fall back to 'draft'.
	 *
	 * Safe to call multiple times — only updates rows that need it.
	 */
	public static function repair_invoice_statuses(): void {
		global $wpdb;

		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts}
				 WHERE post_type = %s
				 AND post_status IN ('draft','publish','pending','private','auto-draft')",
				InvoicePostType::POST_TYPE
			)
		);

		if ( empty( $ids ) ) {
			return;
		}

		foreach ( $ids as $id ) {
			wp_update_post( [
				'ID'          => (int) $id,
				'post_status' => InvoicePostType::STATUS_DRAFT,
			] );
		}

		Logger::info( 'InvoiceService: repaired invoice statuses', [
			'count' => count( $ids ),
			'ids'   => $ids,
		] );
	}

	// ---------------------------------------------------------------------------
	// Invoice creation
	// ---------------------------------------------------------------------------

	/**
	 * Creates a new invoice in draft status.
	 *
	 * @param int         $client_id    WP user ID of the recipient.
	 * @param float       $amount       Invoice total.
	 * @param string      $description  Freeform description.
	 * @param string      $linked_type  Optional: 'package', 'membership', or 'booking'.
	 * @param int         $linked_id    Optional: ID of the linked object.
	 * @param int|null    $expires_days Override for default expiry days.
	 * @return int|\WP_Error  Invoice post ID on success.
	 */
	public static function create_invoice(
		int    $client_id,
		float  $amount,
		string $description,
		string $linked_type = '',
		int    $linked_id = 0,
		?int   $expires_days = null
	): int|\WP_Error {
		if ( $client_id <= 0 ) {
			return new \WP_Error( 'gg_invalid_client', __( 'A valid client is required.', 'gather-grove-booking' ) );
		}

		if ( $amount < 0.50 ) {
			return new \WP_Error(
				'gg_invalid_amount',
				__( 'Invoice amount must be at least $0.50.', 'gather-grove-booking' )
			);
		}

		$user = get_userdata( $client_id );
		if ( ! $user ) {
			return new \WP_Error( 'gg_client_not_found', __( 'Client not found.', 'gather-grove-booking' ) );
		}

		$invoice_number = self::generate_invoice_number();
		if ( is_wp_error( $invoice_number ) ) {
			return $invoice_number;
		}

		$days       = $expires_days ?? (int) SettingsManager::get( 'general.invoice_expiry_days', 30 );
		$expires_at = gmdate( 'Y-m-d H:i:s', time() + ( $days * DAY_IN_SECONDS ) );

		$post_id = wp_insert_post( [
			'post_type'    => InvoicePostType::POST_TYPE,
			'post_status'  => InvoicePostType::STATUS_DRAFT,
			'post_title'   => $invoice_number,
			'post_content' => sanitize_textarea_field( $description ),
		], true );

		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		update_post_meta( $post_id, 'gg_invoice_number', $invoice_number );
		update_post_meta( $post_id, 'gg_invoice_amount', number_format( $amount, 2, '.', '' ) );
		update_post_meta( $post_id, 'gg_invoice_client_id', $client_id );
		update_post_meta( $post_id, 'gg_invoice_expires_at', $expires_at );

		if ( '' !== $linked_type && $linked_id > 0 ) {
			update_post_meta( $post_id, 'gg_invoice_linked_type', $linked_type );
			update_post_meta( $post_id, 'gg_invoice_linked_id', $linked_id );
		}

		Logger::info( 'Invoice created', [
			'invoice_id' => $post_id,
			'number'     => $invoice_number,
			'client_id'  => $client_id,
			'amount'     => $amount,
		] );

		return $post_id;
	}

	// ---------------------------------------------------------------------------
	// Invoice number generation
	// ---------------------------------------------------------------------------

	/**
	 * Generates the next sequential invoice number.
	 *
	 * Format: INV-{YEAR}-{0001}. Resets sequence when the year changes.
	 * Uses SettingsManager for atomic read/write.
	 *
	 * @return string|\WP_Error
	 */
	public static function generate_invoice_number(): string|\WP_Error {
		$current_year = (int) gmdate( 'Y' );
		$stored       = (string) SettingsManager::get( 'invoice.number_sequence', '0' );

		// The stored value is "YYYY:SEQ" or just "0" on first run.
		$parts      = explode( ':', $stored );
		$stored_year = isset( $parts[0] ) ? (int) $parts[0] : 0;
		$sequence    = isset( $parts[1] ) ? (int) $parts[1] : 0;

		if ( $stored_year !== $current_year ) {
			$sequence = 0;
		}

		$sequence++;

		SettingsManager::set( 'invoice.number_sequence', $current_year . ':' . $sequence );

		return sprintf( 'INV-%d-%04d', $current_year, $sequence );
	}

	// ---------------------------------------------------------------------------
	// Stripe Payment Link
	// ---------------------------------------------------------------------------

	/**
	 * Creates a Stripe Payment Link for the invoice.
	 *
	 * @param int $invoice_id  Post ID.
	 * @return string|\WP_Error  Payment URL on success.
	 */
	public static function create_stripe_payment_link( int $invoice_id ): string|\WP_Error {
		$invoice = Invoice::find( $invoice_id );
		if ( ! $invoice ) {
			return new \WP_Error( 'gg_invoice_not_found', __( 'Invoice not found.', 'gather-grove-booking' ) );
		}

		if ( Invoice::is_terminal( $invoice->post_status ) ) {
			return new \WP_Error( 'gg_invoice_terminal', __( 'This invoice cannot be modified.', 'gather-grove-booking' ) );
		}

		$existing_url = (string) $invoice->gg_invoice_stripe_link_url;
		if ( '' !== $existing_url ) {
			return $existing_url;
		}

		$secret_key = (string) SettingsManager::get( 'payments.stripe_secret_key', '' );
		if ( '' === $secret_key ) {
			return new \WP_Error( 'gg_stripe_not_configured', __( 'Stripe is not configured.', 'gather-grove-booking' ) );
		}

		\Stripe\Stripe::setApiKey( $secret_key );

		$currency = strtolower( (string) SettingsManager::get( 'general.currency', 'USD' ) );
		$amount_cents = (int) round( $invoice->gg_invoice_amount * 100 );

		try {
			$price = \Stripe\Price::create( [
				'unit_amount'  => $amount_cents,
				'currency'     => $currency,
				'product_data' => [
					'name' => sprintf(
						/* translators: %s: invoice number */
						__( 'Invoice %s', 'gather-grove-booking' ),
						$invoice->gg_invoice_number
					),
				],
			] );

			$link = \Stripe\PaymentLink::create( [
				'line_items' => [
					[
						'price'    => $price->id,
						'quantity' => 1,
					],
				],
				'metadata' => [
					'invoice_id'     => $invoice_id,
					'invoice_number' => $invoice->gg_invoice_number,
				],
			] );
		} catch ( \Stripe\Exception\ApiErrorException $e ) {
			Logger::error( 'Stripe Payment Link creation failed', [
				'invoice_id' => $invoice_id,
				'error'      => $e->getMessage(),
			] );

			return new \WP_Error( 'gg_stripe_error', $e->getMessage() );
		}

		update_post_meta( $invoice_id, 'gg_invoice_stripe_price_id', $price->id );
		update_post_meta( $invoice_id, 'gg_invoice_stripe_link_id', $link->id );
		update_post_meta( $invoice_id, 'gg_invoice_stripe_link_url', $link->url );

		Logger::info( 'Stripe Payment Link created', [
			'invoice_id' => $invoice_id,
			'link_id'    => $link->id,
			'url'        => $link->url,
		] );

		return $link->url;
	}

	// ---------------------------------------------------------------------------
	// Email sending
	// ---------------------------------------------------------------------------

	/**
	 * Sends the invoice email to the client.
	 *
	 * Generates a Payment Link first if one does not exist.
	 *
	 * @param int $invoice_id  Post ID.
	 * @return true|\WP_Error
	 */
	public static function send_invoice_email( int $invoice_id ): true|\WP_Error {
		$invoice = Invoice::find( $invoice_id );
		if ( ! $invoice ) {
			return new \WP_Error( 'gg_invoice_not_found', __( 'Invoice not found.', 'gather-grove-booking' ) );
		}

		if ( Invoice::is_terminal( $invoice->post_status ) ) {
			return new \WP_Error( 'gg_invoice_terminal', __( 'This invoice cannot be sent.', 'gather-grove-booking' ) );
		}

		// Ensure Payment Link exists.
		$payment_url = (string) $invoice->gg_invoice_stripe_link_url;
		if ( '' === $payment_url ) {
			$result = self::create_stripe_payment_link( $invoice_id );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$payment_url = $result;
		}

		$user = get_userdata( $invoice->gg_invoice_client_id );
		if ( ! $user ) {
			return new \WP_Error( 'gg_client_not_found', __( 'Client not found.', 'gather-grove-booking' ) );
		}

		$email = new InvoiceEmail( $invoice, $user, $payment_url );
		$sent  = $email->send();

		if ( ! $sent ) {
			wp_update_post( [
				'ID'          => $invoice_id,
				'post_status' => InvoicePostType::STATUS_SEND_FAILED,
			] );
			return new \WP_Error( 'gg_email_failed', __( 'Failed to send invoice email.', 'gather-grove-booking' ) );
		}

		update_post_meta( $invoice_id, 'gg_invoice_sent_at', gmdate( 'Y-m-d H:i:s' ) );
		wp_update_post( [
			'ID'          => $invoice_id,
			'post_status' => InvoicePostType::STATUS_SENT,
		] );

		Logger::info( 'Invoice email sent', [
			'invoice_id' => $invoice_id,
			'recipient'  => $user->user_email,
		] );

		return true;
	}

	// ---------------------------------------------------------------------------
	// Payment completion + auto-fulfillment
	// ---------------------------------------------------------------------------

	/**
	 * Processes a completed payment for an invoice.
	 *
	 * Idempotent: returns early if invoice is already paid.
	 *
	 * @param string $stripe_link_id  Stripe Payment Link ID.
	 * @return true|\WP_Error
	 */
	public static function process_payment_completion( string $stripe_link_id ): true|\WP_Error {
		$invoice = Invoice::find_by_stripe_link_id( $stripe_link_id );
		if ( ! $invoice ) {
			return new \WP_Error( 'gg_invoice_not_found', __( 'Invoice not found for this Payment Link.', 'gather-grove-booking' ) );
		}

		if ( InvoicePostType::STATUS_PAID === $invoice->post_status ) {
			return true;
		}

		$now = gmdate( 'Y-m-d H:i:s' );
		update_post_meta( $invoice->id, 'gg_invoice_paid_at', $now );
		wp_update_post( [
			'ID'          => $invoice->id,
			'post_status' => InvoicePostType::STATUS_PAID,
		] );

		$invoice_gg_client_id = ClientService::get_or_create( (int) $invoice->gg_invoice_client_id );

		TransactionService::log(
			'invoice_payment',
			$invoice_gg_client_id,
			$invoice->gg_invoice_amount,
			[
				'description'    => sprintf( 'Invoice %s paid', $invoice->gg_invoice_number ),
				'payment_method' => 'stripe',
				'stripe_id'      => $stripe_link_id,
			]
		);

		Logger::info( 'Invoice paid', [
			'invoice_id' => $invoice->id,
			'number'     => $invoice->gg_invoice_number,
			'amount'     => $invoice->gg_invoice_amount,
		] );

		self::maybe_fulfill( $invoice );

		do_action( 'gather_grove_invoice_paid', $invoice->id );

		return true;
	}

	// ---------------------------------------------------------------------------
	// Status mutations
	// ---------------------------------------------------------------------------

	/**
	 * Marks an invoice as expired.
	 *
	 * @param int $invoice_id  Post ID.
	 * @return true|\WP_Error
	 */
	public static function mark_expired( int $invoice_id ): true|\WP_Error {
		$invoice = Invoice::find( $invoice_id );
		if ( ! $invoice ) {
			return new \WP_Error( 'gg_invoice_not_found', __( 'Invoice not found.', 'gather-grove-booking' ) );
		}

		if ( Invoice::is_terminal( $invoice->post_status ) ) {
			return true;
		}

		wp_update_post( [
			'ID'          => $invoice_id,
			'post_status' => InvoicePostType::STATUS_EXPIRED,
		] );

		Logger::info( 'Invoice expired', [
			'invoice_id' => $invoice_id,
			'number'     => $invoice->gg_invoice_number,
		] );

		return true;
	}

	/**
	 * Marks an invoice as void.
	 *
	 * @param int $invoice_id  Post ID.
	 * @return true|\WP_Error
	 */
	public static function mark_void( int $invoice_id ): true|\WP_Error {
		$invoice = Invoice::find( $invoice_id );
		if ( ! $invoice ) {
			return new \WP_Error( 'gg_invoice_not_found', __( 'Invoice not found.', 'gather-grove-booking' ) );
		}

		if ( ! Invoice::can_void( $invoice->post_status ) ) {
			return new \WP_Error( 'gg_cannot_void', __( 'This invoice cannot be voided.', 'gather-grove-booking' ) );
		}

		wp_update_post( [
			'ID'          => $invoice_id,
			'post_status' => InvoicePostType::STATUS_VOID,
		] );

		Logger::info( 'Invoice voided', [
			'invoice_id' => $invoice_id,
			'number'     => $invoice->gg_invoice_number,
		] );

		return true;
	}

	// ---------------------------------------------------------------------------
	// Token generation / validation for public invoice view
	// ---------------------------------------------------------------------------

	/**
	 * Generates a secure token for the public invoice view.
	 *
	 * @param int $invoice_id  Post ID.
	 * @return string
	 */
	public static function generate_token( int $invoice_id ): string {
		// wp_hash() salts internally; hosts like WP Engine don't define the
		// SECURE_AUTH_KEY constant (DB-stored salts), so never reference it.
		$post_date = get_post_field( 'post_date', $invoice_id );
		return wp_hash( $invoice_id . '|' . $post_date . '|invoice-public' );
	}

	/**
	 * Validates a token against the expected value.
	 *
	 * @param int    $invoice_id  Post ID.
	 * @param string $token       Token to validate.
	 * @return bool
	 */
	public static function validate_token( int $invoice_id, string $token ): bool {
		$expected = self::generate_token( $invoice_id );
		return hash_equals( $expected, $token );
	}

	// ---------------------------------------------------------------------------
	// Private: auto-fulfillment
	// ---------------------------------------------------------------------------

	/**
	 * Fulfills the linked object when an invoice is paid.
	 *
	 * Handles gracefully when linked objects have been deleted.
	 *
	 * @param object $invoice  Hydrated invoice stdClass.
	 */
	private static function maybe_fulfill( object $invoice ): void {
		$linked_type = (string) $invoice->gg_invoice_linked_type;
		$linked_id   = (int) $invoice->gg_invoice_linked_id;

		if ( '' === $linked_type || $linked_id <= 0 ) {
			return;
		}

		switch ( $linked_type ) {
			case 'package':
				self::fulfill_package( $invoice, $linked_id );
				break;

			case 'membership':
				self::fulfill_membership( $invoice, $linked_id );
				break;

			case 'booking':
				self::fulfill_booking( $invoice, $linked_id );
				break;

			default:
				Logger::warning( 'Unknown invoice linked type', [
					'invoice_id'  => $invoice->id,
					'linked_type' => $linked_type,
				] );
		}
	}

	/**
	 * Creates a client package from a paid invoice.
	 *
	 * @param object $invoice    Hydrated invoice.
	 * @param int    $package_id ggrove_package post ID.
	 */
	private static function fulfill_package( object $invoice, int $package_id ): void {
		$package = get_post( $package_id );
		if ( ! $package || 'ggrove_package' !== $package->post_type ) {
			Logger::warning( 'Invoice fulfillment: linked package not found', [
				'invoice_id' => $invoice->id,
				'package_id' => $package_id,
			] );
			return;
		}

		global $wpdb;

		$gg_client_id = ClientService::get_or_create( $invoice->gg_invoice_client_id );

		$sessions_total     = (int) get_post_meta( $package_id, 'gg_package_sessions', true );
		$validity_days      = (int) get_post_meta( $package_id, 'gg_package_validity_days', true );
		$sessions_remaining = $sessions_total > 0 ? $sessions_total : null;
		$expires_at         = $validity_days > 0
			? gmdate( 'Y-m-d H:i:s', time() + ( $validity_days * DAY_IN_SECONDS ) )
			: null;

		$wpdb->insert(
			DbTables::client_packages(),
			[
				'client_id'          => $gg_client_id,
				'package_id'         => $package_id,
				'sessions_total'     => $sessions_total > 0 ? $sessions_total : null,
				'sessions_remaining' => $sessions_remaining,
				'purchase_price'     => $invoice->gg_invoice_amount,
				'currency'           => SettingsManager::get( 'general.currency', 'USD' ),
				'payment_status'     => 'paid',
				'transaction_id'     => 'invoice_' . $invoice->id,
				'status'             => 'active',
				'expires_at'         => $expires_at,
				'purchased_at'       => current_time( 'mysql', true ),
			],
			[ '%d', '%d', '%d', '%d', '%f', '%s', '%s', '%s', '%s', '%s', '%s' ]
		);

		Logger::info( 'Invoice fulfillment: package created', [
			'invoice_id'        => $invoice->id,
			'package_id'        => $package_id,
			'client_package_id' => $wpdb->insert_id,
		] );
	}

	/**
	 * Placeholder for membership fulfillment via invoice.
	 *
	 * Full subscription creation requires Stripe subscription setup which
	 * is beyond the scope of a single payment link. Logs a notice for
	 * manual admin follow-up.
	 *
	 * @param object $invoice      Hydrated invoice.
	 * @param int    $package_id   ggrove_package (membership) post ID.
	 */
	private static function fulfill_membership( object $invoice, int $package_id ): void {
		Logger::info( 'Invoice fulfillment: membership requires manual setup', [
			'invoice_id' => $invoice->id,
			'package_id' => $package_id,
		] );

		do_action( 'gather_grove_invoice_membership_pending', $invoice->id, $package_id );
	}

	/**
	 * Marks a booking as paid from an invoice payment.
	 *
	 * @param object $invoice    Hydrated invoice.
	 * @param int    $booking_id gg_bookings row ID.
	 */
	private static function fulfill_booking( object $invoice, int $booking_id ): void {
		global $wpdb;

		$booking = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE id = %d",
				DbTables::bookings(),
				$booking_id
			)
		);

		if ( ! $booking ) {
			Logger::warning( 'Invoice fulfillment: linked booking not found', [
				'invoice_id' => $invoice->id,
				'booking_id' => $booking_id,
			] );
			return;
		}

		// Idempotency guard — if the invoice webhook fires twice, don't
		// re-mark and don't re-fire the payment-confirmed action.
		if ( 'paid' === (string) $booking->payment_status ) {
			return;
		}

		$wpdb->update(
			DbTables::bookings(),
			[
				'payment_status' => 'paid',
				'payment_method' => 'invoice',
				'amount_paid'    => $invoice->gg_invoice_amount,
				'transaction_id' => 'invoice_' . $invoice->id,
				'updated_at'     => current_time( 'mysql', true ),
			],
			[ 'id' => $booking_id ],
			[ '%s', '%s', '%f', '%s', '%s' ],
			[ '%d' ]
		);

		Logger::info( 'Invoice fulfillment: booking marked paid', [
			'invoice_id' => $invoice->id,
			'booking_id' => $booking_id,
		] );

		// Rule 83 — fire the payment-confirmed action so NotificationService
		// sends the client confirmation and instructor immediate-cadence
		// notification. Matches the dispatch signature used by BookingService
		// and WebhookController.
		do_action(
			'gather_grove_booking_payment_confirmed',
			$booking_id,
			(int) $booking->session_id,
			$booking->client_id ? (int) $booking->client_id : 0,
			'paid'
		);
	}
}
