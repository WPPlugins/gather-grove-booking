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

	/** @var callable|null Test seam: fn( int $invoice_id ): array{id:string, url:string} — stands in for the Payment Link create. */
	private static $link_creator = null;

	/** @var callable|null Test seam: fn( string $link_id ): bool — stands in for the Payment Link deactivate. */
	private static $link_deactivator = null;

	/** Invoice meta: the PaymentIntent that paid it (rule 184 — what a cancel refunds). */
	public const META_PAYMENT_INTENT = 'gg_invoice_stripe_payment_intent';

	/** @var callable|null Test seam: fn( int $invoice_id, string $link_id ): string — stands in for the PaymentIntent lookup. */
	private static $intent_finder = null;

	/** Test seam for payment_intent_for()'s Stripe lookup. */
	public static function set_intent_finder_for_testing( ?callable $finder ): void {
		self::$intent_finder = $finder;
	}

	/**
	 * The PaymentIntent that paid an invoice — what a cancel refunds against
	 * (rule 184). Recorded when the Payment Link's Checkout Session completes;
	 * an invoice paid before that was recorded is looked up once (the link's
	 * completed Checkout Sessions, matched on the invoice id in their
	 * metadata) and remembered. '' when it cannot be found — the refund is then
	 * reported for a manual refund, never guessed.
	 */
	public static function payment_intent_for( int $invoice_id ): string {
		if ( $invoice_id <= 0 ) {
			return '';
		}
		$known = (string) get_post_meta( $invoice_id, self::META_PAYMENT_INTENT, true );
		if ( str_starts_with( $known, 'pi_' ) ) {
			return $known;
		}

		$link_id = (string) get_post_meta( $invoice_id, 'gg_invoice_stripe_link_id', true );
		$found   = '';
		if ( null !== self::$intent_finder ) {
			$found = (string) ( self::$intent_finder )( $invoice_id, $link_id );
		} elseif ( '' !== $link_id ) {
			$secret_key = (string) SettingsManager::get( 'payments.stripe_secret_key', '' );
			if ( '' !== $secret_key ) {
				try {
					$stripe   = new \Stripe\StripeClient( $secret_key );
					$sessions = $stripe->checkout->sessions->all( [ 'payment_link' => $link_id, 'limit' => 20 ] );
					foreach ( $sessions->data as $session ) {
						$meta_invoice = (int) ( $session->metadata['invoice_id'] ?? 0 );
						if ( 'complete' === (string) $session->status && ( 0 === $meta_invoice || $invoice_id === $meta_invoice ) && is_string( $session->payment_intent ) ) {
							$found = $session->payment_intent;
							break;
						}
					}
				} catch ( \Throwable $e ) {
					Logger::error( 'Invoice: PaymentIntent lookup failed', [
						'invoice_id' => $invoice_id,
						'link_id'    => $link_id,
						'error'      => $e->getMessage(),
					] );
				}
			}
		}

		if ( str_starts_with( $found, 'pi_' ) ) {
			update_post_meta( $invoice_id, self::META_PAYMENT_INTENT, $found );
			return $found;
		}
		return '';
	}

	/** Test seams for the Stripe Payment Link calls (rule 145: nothing leaves the box). */
	public static function set_payment_links_for_testing( ?callable $creator, ?callable $deactivator ): void {
		self::$link_creator     = $creator;
		self::$link_deactivator = $deactivator;
	}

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
	 * @param string      $linked_type  Optional: 'package', 'membership', 'booking' or 'enrollment'.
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
				sprintf( /* translators: %s: minimum amount, e.g. "$0.50" */ __( 'Invoice amount must be at least %s.', 'gather-grove-booking' ), \GatherGrove\Booking\Utilities\CurrencyHelper::site( 0.50 ) )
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
		global $wpdb;

		// The get → increment → set below was never atomic despite the
		// docblock (audit B24): two connections creating invoices in the same
		// instant both read SEQ and both wrote SEQ+1, colliding on
		// INV-YYYY-NNNN. The transactions advisory-lock pattern makes the
		// triple atomic across connections; GET_LOCK is connection-scoped
		// and released on every exit path (and if the connection dies).
		$mutex    = 'gg_invoice_number';
		$acquired = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 5 )', $mutex ) );
		if ( 1 !== $acquired ) {
			Logger::error( 'InvoiceService: could not acquire the invoice-number lock' );
			return new \WP_Error( 'gg_invoice_number_locked', __( 'Could not allocate an invoice number. Please try again.', 'gather-grove-booking' ) );
		}

		try {
			$current_year = (int) gmdate( 'Y' );
			// Read the option fresh — a cached value is exactly what the lock
			// is protecting against.
			wp_cache_delete( 'alloptions', 'options' );
			$stored = (string) SettingsManager::get( 'invoice.number_sequence', '0' );

			// The stored value is "YYYY:SEQ" or just "0" on first run.
			$parts       = explode( ':', $stored );
			$stored_year = isset( $parts[0] ) ? (int) $parts[0] : 0;
			$sequence    = isset( $parts[1] ) ? (int) $parts[1] : 0;

			if ( $stored_year !== $current_year ) {
				$sequence = 0;
			}

			$sequence++;

			SettingsManager::set( 'invoice.number_sequence', $current_year . ':' . $sequence );

			return sprintf( 'INV-%d-%04d', $current_year, $sequence );
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $mutex ) );
		}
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

		if ( null !== self::$link_creator ) {
			$fake = (array) ( self::$link_creator )( $invoice_id );
			update_post_meta( $invoice_id, 'gg_invoice_stripe_link_id', (string) ( $fake['id'] ?? '' ) );
			update_post_meta( $invoice_id, 'gg_invoice_stripe_link_url', (string) ( $fake['url'] ?? '' ) );
			return (string) ( $fake['url'] ?? '' );
		}

		$secret_key = (string) SettingsManager::get( 'payments.stripe_secret_key', '' );
		if ( '' === $secret_key ) {
			return new \WP_Error( 'gg_stripe_not_configured', __( 'Stripe is not configured.', 'gather-grove-booking' ) );
		}

		$stripe = new \Stripe\StripeClient( $secret_key );

		$currency = strtolower( (string) SettingsManager::get( 'general.currency', 'USD' ) );
		$amount_cents = (int) round( $invoice->gg_invoice_amount * 100 );

		try {
			$price = $stripe->prices->create( [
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

			$link = $stripe->paymentLinks->create( [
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
	 * @param string $stripe_link_id    Stripe Payment Link ID.
	 * @param string $payment_intent_id The Checkout Session's PaymentIntent
	 *                                  (rule 184: what a cancel refunds
	 *                                  against). '' when unknown — it is then
	 *                                  looked up the first time a refund needs it.
	 * @return true|\WP_Error
	 */
	public static function process_payment_completion( string $stripe_link_id, string $payment_intent_id = '' ): true|\WP_Error {
		$invoice = Invoice::find_by_stripe_link_id( $stripe_link_id );
		if ( ! $invoice ) {
			return new \WP_Error( 'gg_invoice_not_found', __( 'Invoice not found for this Payment Link.', 'gather-grove-booking' ) );
		}

		if ( InvoicePostType::STATUS_PAID === $invoice->post_status ) {
			return true;
		}

		$now = gmdate( 'Y-m-d H:i:s' );
		update_post_meta( $invoice->id, 'gg_invoice_paid_at', $now );
		if ( str_starts_with( $payment_intent_id, 'pi_' ) ) {
			update_post_meta( $invoice->id, self::META_PAYMENT_INTENT, $payment_intent_id );
		}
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
				// Rule 184: a cancel refunds part of this row (one seat, or a
				// late cancel's refund after its fee) — it is found by invoice.
				'meta'           => [
					'invoice_id'        => (int) $invoice->id,
					'payment_intent_id' => str_starts_with( $payment_intent_id, 'pi_' ) ? $payment_intent_id : '',
				],
			]
		);

		// Rule 156 (extension): PAID is terminal too. A Stripe Payment Link is
		// reusable by default — settling it does NOT retire it, so the link in
		// the customer's inbox stays chargeable and a second click bills them
		// again. Void and expire already kill the link; paid has to as well or
		// the most common terminal state is the one that leaks.
		self::deactivate_stripe_payment_link( $invoice->id );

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
	 * Deactivates the invoice's Stripe Payment Link, if it has one.
	 *
	 * Rule 156: a GG status change is invisible to Stripe. Until the link is
	 * flipped `active = false` it stays payable from the customer's inbox —
	 * voiding or expiring the invoice on our side does NOT stop a payment.
	 *
	 * Deliberately best-effort: the local status change is the source of truth
	 * and must not be blocked by a Stripe outage. Failures are logged loudly
	 * with the link id so the link can be killed by hand.
	 *
	 * @param int $invoice_id  Post ID.
	 * @return bool  True when the link is (now) inactive or there was none.
	 */
	public static function deactivate_stripe_payment_link( int $invoice_id ): bool {
		$link_id = (string) get_post_meta( $invoice_id, 'gg_invoice_stripe_link_id', true );
		if ( '' === $link_id ) {
			return true; // Nothing to deactivate.
		}

		if ( null !== self::$link_deactivator ) {
			return (bool) ( self::$link_deactivator )( $link_id );
		}

		$secret_key = (string) SettingsManager::get( 'payments.stripe_secret_key', '' );
		if ( '' === $secret_key ) {
			Logger::error( 'Stripe Payment Link NOT deactivated — Stripe is not configured', [
				'invoice_id' => $invoice_id,
				'link_id'    => $link_id,
			] );
			return false;
		}

		try {
			( new \Stripe\StripeClient( $secret_key ) )->paymentLinks->update( $link_id, [ 'active' => false ] );
		} catch ( \Stripe\Exception\ApiErrorException $e ) {
			// Loud: the customer can still pay this link until someone acts.
			Logger::error( 'Stripe Payment Link deactivation FAILED — link is still payable', [
				'invoice_id' => $invoice_id,
				'link_id'    => $link_id,
				'error'      => $e->getMessage(),
			] );
			return false;
		}

		Logger::info( 'Stripe Payment Link deactivated', [
			'invoice_id' => $invoice_id,
			'link_id'    => $link_id,
		] );

		return true;
	}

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

		// Rule 156 — an expired invoice must not remain payable at Stripe.
		self::deactivate_stripe_payment_link( $invoice_id );

		Logger::info( 'Invoice expired', [
			'invoice_id' => $invoice_id,
			'number'     => $invoice->gg_invoice_number,
		] );

		/**
		 * An invoice expired unpaid (what it billed for may need releasing —
		 * AddSeatsInvoice listens for invoiced added seats).
		 *
		 * @param int $invoice_id
		 */
		do_action( 'gather_grove_invoice_expired', $invoice_id );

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

		// Rule 156 — voiding on our side does not stop a payment; kill the link.
		self::deactivate_stripe_payment_link( $invoice_id );

		Logger::info( 'Invoice voided', [
			'invoice_id' => $invoice_id,
			'number'     => $invoice->gg_invoice_number,
		] );

		/**
		 * An invoice was voided (what it billed for may need releasing —
		 * AddSeatsInvoice listens for invoiced added seats).
		 *
		 * @param int $invoice_id
		 */
		do_action( 'gather_grove_invoice_voided', $invoice_id );

		return true;
	}

	/**
	 * Voids any live invoice raised against a booking that has been cancelled.
	 *
	 * Rule 156 (extension): retiring a booking on our side is invisible to
	 * Stripe. Without this, cancelling a booking left its invoice `gg_sent`
	 * with a live Payment Link — the client is billed for a seat they no longer
	 * hold, and nothing in the system ever notices. Observed on prod: a
	 * double-booking was cancelled seconds after it was made and its $20 link
	 * stayed payable for two weeks.
	 *
	 * Deliberately NOT called for a late cancel. That is the whole policy
	 * distinction the two cancellation paths encode: a late cancel releases the
	 * seat but not the money, so its invoice must stay collectable.
	 *
	 * Best-effort and never fatal — the cancellation itself has already
	 * committed by the time this runs, and a Stripe outage must not undo it.
	 *
	 * @param int $booking_id  Booking that was cancelled.
	 * @return int  Number of invoices voided.
	 */
	public static function void_for_booking( int $booking_id ): int {
		return self::void_for_linked( 'booking', $booking_id );
	}

	/**
	 * Voids any live invoice linked to a retired object — a cancelled booking
	 * (void_for_booking) or a cancelled, still-unpaid enrollment (1.187.0).
	 * Same best-effort contract as void_for_booking().
	 *
	 * @param string $linked_type 'booking' | 'enrollment'.
	 * @param int    $linked_id   The linked row id.
	 * @return int  Number of invoices voided.
	 */
	public static function void_for_linked( string $linked_type, int $linked_id ): int {
		if ( $linked_id <= 0 ) {
			return 0;
		}

		$voided = 0;

		foreach ( Invoice::find_live_by_linked( $linked_type, $linked_id ) as $invoice ) {
			$result = self::mark_void( (int) $invoice->id );

			if ( is_wp_error( $result ) ) {
				Logger::error( 'Invoice NOT voided after cancellation', [
					'linked_type' => $linked_type,
					'linked_id'   => $linked_id,
					'invoice_id'  => $invoice->id,
					'error'       => $result->get_error_message(),
				] );
				continue;
			}

			++$voided;

			Logger::info( 'Invoice voided — what it billed for was cancelled', [
				'linked_type' => $linked_type,
				'linked_id'   => $linked_id,
				'invoice_id'  => $invoice->id,
				'number'      => $invoice->gg_invoice_number,
			] );
		}

		return $voided;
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

			case 'enrollment':
				self::fulfill_enrollment( $invoice, $linked_id );
				break;

			case AddSeatsInvoice::LINKED_TYPE:
				// Seats added to a booking and paid by invoice (rule 182).
				AddSeatsInvoice::settle( $invoice, $linked_id );
				break;

			case 'rental':
				// A space rental's one invoice (rule 232): paid = booked.
				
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

		$gg_client_id = ClientService::get_or_create( (int) $invoice->gg_invoice_client_id );

		// Route through the ONE package writer. The direct INSERT this
		// replaced wrote no `uuid` (rule 143 — the second invoice-paid pack
		// on a site tripped the UNIQUE key and the insert silently failed,
		// leaving a paid invoice with nothing behind it), logged no
		// `purchase` transaction (rule 32 — invisible to Reports) and fired
		// neither gather_grove_package_purchased nor the activity /
		// product-access hooks. purchase_package() does all of it; the
		// invoice reference rides as the row's transaction_id and the ledger
		// files the money as an invoice payment, not a Stripe charge.
		//
		
		// from the free build, where no invoice can link to a package.
		$client_package_id = 0;
		

		Logger::info( 'Invoice fulfillment: package created', [
			'invoice_id'        => $invoice->id,
			'package_id'        => $package_id,
			'client_package_id' => $client_package_id,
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

		// A booking that has already been retired holds no seat. The money is
		// still recorded below (a LATE cancel keeps its charge by design, rule
		// 156, and a paid link on a cancelled seat is the studio's to refund)
		// — but the payment-confirmed action must not fire: it sends "you're
		// booked" for a class the client is not attending, and re-runs every
		// per-seat listener (Zoom, automations) for a dead row.
		$booking_status = (string) ( $booking->status ?? 'confirmed' );
		$is_retired     = in_array( $booking_status, [ 'cancelled', 'late_cancel' ], true );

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
			'status'     => $booking_status,
		] );

		if ( $is_retired ) {
			Logger::warning( 'Invoice fulfillment: payment recorded against a retired booking — no confirmation sent', [
				'invoice_id' => $invoice->id,
				'booking_id' => $booking_id,
				'status'     => $booking_status,
			] );
			return;
		}

		// Rule 125: a pending_approval booking hears "you're confirmed" only
		// once a human approves — ApprovalService::approve() re-fires the
		// payment-confirmed action then, exactly as WebhookController defers.
		if ( 'confirmed' !== $booking_status ) {
			return;
		}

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

	/**
	 * Settles an invoiced course enrollment when its invoice is paid (1.187.0):
	 * the parent enrollment and every pending child booking flip to paid, and
	 * the enrollment fan-out that creation deferred runs now
	 * (EnrollmentService::settle_invoice). The revenue is the invoice_payment
	 * row process_payment_completion() already logged — nothing is logged here.
	 *
	 * @param object $invoice       Hydrated invoice.
	 * @param int    $enrollment_id gg_enrollments row ID.
	 */
	private static function fulfill_enrollment( object $invoice, int $enrollment_id ): void {
		
		// from the free build, where no invoice can link to an enrollment.
		
	}
}
