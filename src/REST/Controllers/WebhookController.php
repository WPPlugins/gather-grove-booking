<?php
/**
 * REST controller for incoming payment gateway webhooks.
 *
 * Route: POST /gather-grove/v1/webhooks/stripe
 *
 * Design rules:
 *   - Always responds HTTP 200 to the gateway, even on application errors.
 *     Non-200 responses cause Stripe to retry, which creates duplicate processing.
 *   - Webhook signature is verified before any processing begins.
 *   - Handler is idempotent: updating a booking that is already in the target
 *     state is a no-op.
 *   - Heavy post-webhook work is offloaded to Action Scheduler when available.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\REST\Controllers;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Core\Async\JobRunner;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Payments\Gateways\StripeGateway;
use GatherGrove\Booking\Services\InvoiceService;
use GatherGrove\Booking\Services\PackageService;
use GatherGrove\Booking\Services\PaymentPlanService;
use GatherGrove\Booking\Services\TransactionService;
use GatherGrove\Booking\Utilities\Logger;

final class WebhookController {

	private const NAMESPACE = 'gather-grove/v1';

	/**
	 * Action Scheduler hook that fulfils a verified webhook event.
	 *
	 * The callback for this hook is registered centrally in
	 * {@see \GatherGrove\Booking\Cron\CronManager::init()} (on the 'init'
	 * hook, which runs in EVERY request — including the WP-Cron request the
	 * Action Scheduler worker uses to execute the deferred job). It must NOT
	 * be registered only here in the REST request: handle_stripe() enqueues
	 * the job but the worker runs later in a separate request, so a callback
	 * added during handle_stripe() is absent when the job actually fires.
	 */
	public const ASYNC_HOOK = 'gather_grove_process_payment_webhook';

	// ---------------------------------------------------------------------------
	// Route registration
	// ---------------------------------------------------------------------------

	/**
	 * Registers the Stripe webhook REST route.
	 */
	public function register_routes(): void {
		// Intentionally public (__return_true): Stripe calls this endpoint
		// server-to-server, so there is no WP user/nonce. Authenticity is
		// instead enforced inside handle_stripe() via Stripe webhook
		// signature verification (the Stripe-Signature header checked against
		// the configured signing secret) — the canonical pattern for payment
		// webhooks. An unsigned/forged request is rejected with 400.
		register_rest_route( self::NAMESPACE, '/webhooks/stripe', [
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'handle_stripe' ],
				'permission_callback' => '__return_true',
			],
		] );
	}

	// ---------------------------------------------------------------------------
	// Webhook handler
	// ---------------------------------------------------------------------------

	/**
	 * POST /gather-grove/v1/webhooks/stripe
	 *
	 * Reads raw payload from php://input (Stripe sends raw JSON, not form data),
	 * verifies the signature, then dispatches by event type.
	 *
	 * Always returns HTTP 200 to prevent Stripe retries.
	 *
	 * @param \WP_REST_Request $request
	 *
	 * @return \WP_REST_Response
	 */
	public function handle_stripe( \WP_REST_Request $request ): \WP_REST_Response {
		// Read raw body — Stripe sends raw JSON, not URL-encoded form data.
		$payload   = file_get_contents( 'php://input' );
		$signature = sanitize_text_field(
			wp_unslash( $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '' )
		);

		if ( '' === $payload || '' === $signature ) {
			Logger::error( 'WebhookController: missing payload or signature' );
			// Return 200 — logging the error is sufficient.
			return new \WP_REST_Response( [ 'received' => true ], 200 );
		}

		$gateway = new StripeGateway();
		$result  = $gateway->handle_webhook( $payload, $signature );

		if ( ! $result['success'] ) {
			Logger::error( 'WebhookController: webhook verification failed', [
				'error' => $result['error'],
			] );
			return new \WP_REST_Response( [ 'received' => true ], 200 );
		}

		$event_id   = (string) ( $result['event_id'] ?? '' );
		$event_type = $result['event_type'];
		$event_data = $result['data'];

		// Idempotency by Stripe event ID (rule 144, bundle-handshakes §2.1).
		// INSERT IGNORE writes 1 row if new, 0 rows if a prior delivery of
		// the same event already landed. Zero affected rows means we have
		// already processed this event — return 200 without dispatching.
		// Empty event_id (older SDKs, malformed payloads) is allowed through
		// for back-compat; the per-handler idempotency guards still catch
		// duplicates inside the dispatched event.
		if ( '' !== $event_id && ! $this->record_event_or_skip( $event_id, $event_type ) ) {
			Logger::info( 'WebhookController: duplicate event ignored', [
				'event_id'   => $event_id,
				'event_type' => $event_type,
			] );
			return new \WP_REST_Response( [ 'received' => true, 'duplicate' => true ], 200 );
		}

		// Dispatch event — offload heavy processing to the shared async backend
		// (core's bundled Action Scheduler, via GatherGrove\Core\Async\JobRunner)
		// when present; otherwise process inline so a webhook is never dropped.
		$payload = [ 'event_type' => $event_type, 'data' => $event_data ];

		if ( function_exists( 'as_enqueue_async_action' ) ) {
			// The callback for self::ASYNC_HOOK is registered centrally in
			// CronManager::init() (which runs on 'init' in every request,
			// including the WP-Cron request that executes this deferred job).
			// Registering it here would be ineffective — the Action Scheduler
			// worker runs in a SEPARATE request where handle_stripe() never
			// fires, so a callback added here is absent when the job runs.
			JobRunner::enqueue(
				self::ASYNC_HOOK,
				[ $payload ],
				'gather-grove-booking'
			);
		} else {
			// Async backend not available — process synchronously.
			$this->process_webhook_event( $payload );
		}

		return new \WP_REST_Response( [ 'received' => true ], 200 );
	}

	// ---------------------------------------------------------------------------
	// Event dispatcher (called directly or via Action Scheduler)
	// ---------------------------------------------------------------------------

	/**
	 * Processes a single webhook event payload.
	 *
	 * Called directly when Action Scheduler is unavailable, or invoked by AS
	 * via the gather_grove_process_payment_webhook action.
	 *
	 * Idempotent: checks current booking state before writing.
	 *
	 * @param array{event_type: string, data: array<string, mixed>} $event
	 */
	public function process_webhook_event( array $event ): void {
		$event_type = $event['event_type'] ?? '';
		$data       = $event['data'] ?? [];

		switch ( $event_type ) {
			case 'payment_intent.succeeded':
				$this->on_payment_succeeded( $data );
				break;

			case 'payment_intent.payment_failed':
				$this->on_payment_failed( $data );
				break;

			case 'charge.refunded':
				$this->on_charge_refunded( $data );
				break;

			
			
			// reference PackageService (stripped from the free WordPress.org
			// build). A free studio has no subscriptions, so these events never
			// arrive — but guard the dispatch so a stray event becomes a no-op
			// instead of routing into stripped code.
			case 'invoice.payment_succeeded':
				
				break;

			case 'invoice.payment_failed':
				
				break;

			case 'customer.subscription.deleted':
				
				break;

			case 'customer.subscription.updated':
				
				break;

			case 'checkout.session.completed':
			case 'checkout.session.async_payment_succeeded':
				$this->on_checkout_session_completed( $data );
				break;

			case 'checkout.session.async_payment_failed':
				Logger::error( 'WebhookController: async checkout payment failed (e.g. ACH debit returned) — invoice NOT marked paid', [
					'payment_link' => sanitize_text_field( $data['payment_link'] ?? '' ),
					'invoice_id'   => absint( ( (array) ( $data['metadata'] ?? [] ) )['invoice_id'] ?? 0 ),
				] );
				break;

			default:
				Logger::info( 'WebhookController: unhandled event type', [ 'event_type' => $event_type ] );
				break;
		}
	}

	// ---------------------------------------------------------------------------
	// Event handlers
	// ---------------------------------------------------------------------------

	/**
	 * Marks the booking as paid when the PaymentIntent succeeds.
	 *
	 * @param array<string, mixed> $data  Stripe PaymentIntent object as array.
	 */
	private function on_payment_succeeded( array $data ): void {
		$payment_intent_id = sanitize_text_field( $data['id'] ?? '' );

		if ( '' === $payment_intent_id ) {
			Logger::error( 'WebhookController: payment_intent.succeeded missing id' );
			return;
		}

		// Enrollment intents are tagged with metadata.gg_object_type='enrollment'
		// when EnrollmentsController::purchase creates them. Route to the
		// enrollment fulfillment branch before falling through to the booking
		// path.
		$metadata = isset( $data['metadata'] ) && is_array( $data['metadata'] ) ? $data['metadata'] : [];

		// Split payment (rule 85, free tier): the card portion of a balance+card
		// booking is captured + reconciled synchronously by BookingsController
		// before the booking row exists. The booking already records the FULL
		// price; this webhook only sees the card portion's amount_received and
		// would corrupt amount_paid (and re-fire the confirmation) if it fell
		// through to the booking lookup. Deliberate no-op.
		if ( 'split_booking' === ( $metadata['gg_object_type'] ?? '' ) ) {
			return;
		}

		
		// is stripped from the free WordPress.org build; the free build never
		// creates enrollment intents, so a stray enrollment-tagged intent
		// simply falls through to the booking path below (and finds nothing).
		

		$booking = $this->find_booking_by_payment_intent( $payment_intent_id );

		if ( null === $booking ) {
			Logger::error( 'WebhookController: no booking found for payment intent', [
				'payment_intent_id' => $payment_intent_id,
			] );
			return;
		}

		// Idempotency check — do not update if already completed.
		if ( 'completed' === $booking->payment_status ) {
			return;
		}

		$amount_received = isset( $data['amount_received'] )
			? round( (float) $data['amount_received'] / 100, 2 )
			: 0.00;

		$this->update_booking_payment_status(
			(int) $booking->id,
			'completed',
			$amount_received,
			$payment_intent_id
		);

		// Record the revenue row so Reports reconcile (rule 32). Card drop-in
		// bookings previously wrote no transaction at all — only split-payments
		// did — so plain card revenue was missing from every transaction-based
		// report. Idempotent on webhook retries.
		TransactionService::record_booking_payment(
			(int) $booking->id,
			(int) ( $booking->client_id ?? 0 ),
			$amount_received,
			$payment_intent_id,
			sprintf(
				/* translators: %d: booking ID */
				__( 'Booking payment (#%d)', 'gather-grove-booking' ),
				(int) $booking->id
			),
			strtoupper( (string) ( $data['currency'] ?? '' ) )
		);

		// Approval workflow gate (rule 125): if the booking is in
		// 'pending_approval' status, the client-facing confirmation email
		// is deferred to ApprovalService::approve(). Payment has settled —
		// we just don't tell the client "you're confirmed" until the
		// instructor / admin clicks Approve.
		if ( 'pending_approval' !== (string) $booking->status ) {
			// Payment has now settled — fire the action so the confirmation
			// email goes out. The idempotency guard above ensures this only
			// runs once per booking even if Stripe retries the webhook.
			do_action(
				'gather_grove_booking_payment_confirmed',
				(int) $booking->id,
				(int) $booking->session_id,
				(int) ( $booking->client_id ?? 0 ),
				'completed'
			);

			// Bundle-handshakes §2.8 activity stream — `session.booked`
			// fires alongside the payment-confirmed hook (Stripe drop-in
			// path; the same hook drives client-confirmation emails).
			\GatherGrove\Booking\Services\ActivityEmitter::session_booked(
				\GatherGrove\Booking\Services\ActivityEmitter::resolve_user_id_from_client_id( (int) ( $booking->client_id ?? 0 ) ),
				(int) $booking->session_id,
				(int) $booking->id
			);
		}

		Logger::info( 'WebhookController: booking marked paid', [
			'booking_id'        => $booking->id,
			'payment_intent_id' => $payment_intent_id,
		] );
	}

	/**
	 * Marks the booking payment as failed when the PaymentIntent fails.
	 *
	 * @param array<string, mixed> $data  Stripe PaymentIntent object as array.
	 */
	private function on_payment_failed( array $data ): void {
		$payment_intent_id = sanitize_text_field( $data['id'] ?? '' );

		if ( '' === $payment_intent_id ) {
			Logger::error( 'WebhookController: payment_intent.payment_failed missing id' );
			return;
		}

		$booking = $this->find_booking_by_payment_intent( $payment_intent_id );

		if ( null === $booking ) {
			Logger::error( 'WebhookController: no booking found for failed payment intent', [
				'payment_intent_id' => $payment_intent_id,
			] );
			return;
		}

		// Idempotency check.
		if ( 'failed' === $booking->payment_status ) {
			return;
		}

		$this->update_booking_payment_status( (int) $booking->id, 'failed', 0.00, $payment_intent_id );

		Logger::info( 'WebhookController: booking payment marked failed', [
			'booking_id'        => $booking->id,
			'payment_intent_id' => $payment_intent_id,
		] );
	}

	/**
	 * Syncs a refund initiated outside the plugin (e.g. directly from the Stripe
	 * Dashboard) back into the plugin database.
	 *
	 * Plugin-initiated refunds (BookingsPage::ajax_process_refund) update the DB
	 * inline before Stripe fires this webhook, so the idempotency check below
	 * (payment_status === 'refunded') makes this a no-op on the plugin's own
	 * refund round-trip. Only Dashboard-initiated refunds hit the full flow.
	 *
	 * @param array<string, mixed> $data Stripe Charge object as array.
	 */
	private function on_charge_refunded( array $data ): void {
		$payment_intent_id = sanitize_text_field( $data['payment_intent'] ?? '' );

		if ( '' === $payment_intent_id ) {
			// Non-booking charge (e.g., invoice Payment Link) — ignore.
			return;
		}

		$booking = $this->find_booking_by_payment_intent( $payment_intent_id );

		if ( null === $booking ) {
			// Not a session booking — it may still be a product purchase
			// (package / membership / course-access package). Fire the
			// product_refunded control-channel hook (ADR 0006 #3) so Courses'
			// RefundListener can revoke access. Common no-op for invoice-only
			// Payment Link charges (no matching product row).
			$this->maybe_fire_product_refunded( $payment_intent_id, $data );
			return;
		}

		// Idempotency — plugin-initiated refunds have already set this.
		if ( 'refunded' === $booking->payment_status ) {
			return;
		}

		global $wpdb;

		$refund_amount = isset( $data['amount_refunded'] )
			? round( (float) $data['amount_refunded'] / 100, 2 )
			: 0.00;

		$wpdb->update(
			DbTables::bookings(),
			[
				'payment_status' => 'refunded',
				'updated_at'     => current_time( 'mysql', true ),
			],
			[ 'id' => (int) $booking->id ],
			[ '%s', '%s' ],
			[ '%d' ]
		);

		// Flip the original booking_payment transaction to 'refunded' so
		// reports reconcile — mirrors ajax_process_refund's behaviour.
		$original_tx = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id FROM %i
				 WHERE booking_id = %d AND status = 'completed'
				 ORDER BY created_at DESC LIMIT 1",
				DbTables::transactions(),
				(int) $booking->id
			)
		);

		if ( $original_tx ) {
			$wpdb->update(
				DbTables::transactions(),
				[ 'status' => 'refunded' ],
				[ 'id' => (int) $original_tx->id ],
				[ '%s' ],
				[ '%d' ]
			);
		}

		TransactionService::log(
			'refund',
			(int) ( $booking->client_id ?? 0 ),
			-$refund_amount,
			[
				'booking_id'     => (int) $booking->id,
				'stripe_id'      => sanitize_text_field( $data['id'] ?? '' ),
				'payment_method' => 'stripe',
				'status'         => 'completed',
				'description'    => __( 'Refund (issued from Stripe Dashboard)', 'gather-grove-booking' ),
			]
		);

		do_action( 'gather_grove_booking_refunded_via_webhook', (int) $booking->id, $refund_amount );

		Logger::info( 'WebhookController: dashboard-initiated refund synced', [
			'booking_id' => $booking->id,
			'charge_id'  => $data['id'] ?? '',
			'amount'     => $refund_amount,
		] );
	}

	/**
	 * Fire the `gather_grove/product_refunded` domain hook (ADR 0006 #3) for a
	 * refunded charge that maps to a product purchase (package / membership /
	 * course-access package) rather than a session booking.
	 *
	 * No-op when the charge doesn't match a known product row (e.g. invoice
	 * Payment Links) or has no resolvable Member. Idempotency lives on the
	 * consumer side (Courses' RefundListener only transitions `active` rows),
	 * so webhook retries are safe.
	 *
	 * @param string               $payment_intent_id The charge's payment intent.
	 * @param array<string, mixed> $data              Stripe Charge object.
	 */
	private function maybe_fire_product_refunded( string $payment_intent_id, array $data ): void {
		$resolved = \GatherGrove\Booking\Services\ProductAccess::resolve_refunded_product( $payment_intent_id );
		if ( null === $resolved ) {
			return;
		}

		[ $member_id, $product_id, $product_type ] = $resolved;

		$refund_amount = isset( $data['amount_refunded'] )
			? round( (float) $data['amount_refunded'] / 100, 2 )
			: 0.00;

		\GatherGrove\Booking\Services\ProductAccess::fire_refunded(
			$member_id,
			$product_id,
			$product_type,
			[
				'refund_amount' => $refund_amount,
				'charge_id'     => sanitize_text_field( $data['id'] ?? '' ),
			]
		);

		Logger::info( 'WebhookController: product_refunded hook fired', [
			'product_id'   => $product_id,
			'product_type' => $product_type,
			'amount'       => $refund_amount,
		] );
	}

	// ---------------------------------------------------------------------------
	// Subscription event handlers
	// ---------------------------------------------------------------------------

	/**
	 * Retrieves the subscription from Stripe and updates the next billing date.
	 *
	 * @param string $subscription_id Stripe subscription ID.
	 */
	private function update_next_billing_date( string $subscription_id ): void {
		global $wpdb;

		try {
			$stripe = new \Stripe\StripeClient(
				(string) SettingsManager::get( 'payments.stripe_secret_key' )
			);

			$subscription = $stripe->subscriptions->retrieve( $subscription_id );

			// Stripe API 2025-03+ moved current_period_end from the subscription
			// to the subscription item; fall back to the item so a renewal doesn't
			// blank the next-billing date.
			$period_end = $subscription->current_period_end
				?? ( $subscription->items->data[0]->current_period_end ?? null );

			if ( null === $period_end ) {
				return;
			}

			$next_billing = gmdate( 'Y-m-d H:i:s', $period_end );

			$wpdb->update(
				DbTables::client_packages(),
				[ 'next_billing_date' => $next_billing ],
				[ 'stripe_subscription_id' => $subscription_id ],
				[ '%s' ],
				[ '%s' ]
			);
		} catch ( \Exception $e ) {
			Logger::error( 'Failed to update next billing date', [
				'subscription_id' => $subscription_id,
				'error'           => $e->getMessage(),
			] );
		}
	}

	/**
	 * Extracts the subscription id from a Stripe Invoice webhook payload across
	 * API versions. Legacy invoices carry a top-level `subscription`; Stripe API
	 * 2025-03+ moved it to `parent.subscription_details.subscription`. Reading the
	 * old key there returns '' — which silently skipped renewal fulfilment.
	 *
	 * @param array<string, mixed> $data Stripe Invoice object as array.
	 */
	private static function invoice_subscription_id( array $data ): string {
		$sub = $data['subscription']
			?? ( $data['parent']['subscription_details']['subscription'] ?? '' );

		return sanitize_text_field( is_string( $sub ) ? $sub : '' );
	}

	// ---------------------------------------------------------------------------
	// Payment Link (invoice) handler
	// ---------------------------------------------------------------------------

	/**
	 * Handles checkout.session.completed for Stripe Payment Links.
	 *
	 * Payment Link completions are distinguished from standard Checkout Sessions
	 * by the presence of a non-null payment_link field on the session object.
	 *
	 * @param array<string, mixed> $data Stripe Checkout Session object as array.
	 */
	private function on_checkout_session_completed( array $data ): void {
		// Async payment methods (e.g. ACH us_bank_account) fire
		// checkout.session.completed at submission with payment_status 'unpaid';
		// the money only moves days later. Fulfilment for those belongs to
		// checkout.session.async_payment_succeeded (routed here too, with
		// payment_status 'paid'). Never fulfil an unpaid session.
		$payment_status = sanitize_text_field( $data['payment_status'] ?? '' );
		if ( ! in_array( $payment_status, [ 'paid', 'no_payment_required' ], true ) ) {
			Logger::info( 'WebhookController: checkout session completed but not yet paid — awaiting async payment', [
				'payment_status' => $payment_status,
				'payment_link'   => sanitize_text_field( $data['payment_link'] ?? '' ),
			] );
			return;
		}

		$metadata = (array) ( $data['metadata'] ?? [] );

		// Course-access package bought via the hosted-Checkout rail (ADR 0006 #4).
		
		// gather_grove/product_purchased so Courses enrolls the buyer.
		if ( 'package_checkout' === ( $metadata['gg_object_type'] ?? '' ) ) {
			
			return;
		}

		// Payment-plan checkout (subscription mode) via the same hosted rail
		// (docs/payment-plans-spec.md §4): wrap the created subscription in a
		// Subscription Schedule capped at N iterations, then grant like a
		
		// rides on packages).
		// Literal string (not the PaymentPlanService constant): this dispatch
		// line survives in the FREE build, where the class file is stripped.
		if ( 'package_plan_checkout' === ( $metadata['gg_object_type'] ?? '' ) ) {
			
			return;
		}

		$payment_link = sanitize_text_field( $data['payment_link'] ?? '' );

		if ( '' === $payment_link ) {
			return;
		}

		$metadata   = (array) ( $data['metadata'] ?? [] );
		$invoice_id = absint( $metadata['invoice_id'] ?? 0 );

		if ( $invoice_id <= 0 ) {
			Logger::warning( 'WebhookController: checkout.session.completed from Payment Link missing invoice_id metadata', [
				'payment_link' => $payment_link,
			] );
			return;
		}

		$result = InvoiceService::process_payment_completion( $payment_link );

		if ( is_wp_error( $result ) ) {
			Logger::error( 'WebhookController: invoice payment completion failed', [
				'payment_link' => $payment_link,
				'invoice_id'   => $invoice_id,
				'error'        => $result->get_error_message(),
			] );
		}
	}

	/**
	 * Whether a gg_client_packages row is already keyed to this Stripe intent.
	 */
	private function client_package_exists_for_intent( string $payment_intent ): bool {
		global $wpdb;
		$table = DbTables::client_packages();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$id = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM %i WHERE transaction_id = %s LIMIT 1",
			$table,
			$payment_intent
		) );
		return $id > 0;
	}

	// ---------------------------------------------------------------------------
	// Database helpers
	// ---------------------------------------------------------------------------

	/**
	 * Records a Stripe event_id in the idempotency log, or reports that
	 * the event has already been processed.
	 *
	 * Uses INSERT IGNORE against the UNIQUE KEY on event_id. The driver
	 * returns 1 for a fresh row, 0 if the key collision was suppressed.
	 * Per rule 144 (bundle-handshakes §2.1) this is the single point of
	 * truth for "has Stripe delivered this event before?" — every
	 * downstream handler is allowed to assume it has not.
	 *
	 * Wpdb error (e.g. table missing on a pre-migration install) is
	 * treated as "not a duplicate" so the webhook still processes; the
	 * per-handler idempotency guards remain the safety net.
	 *
	 * @param string $event_id   Stripe event id (evt_...).
	 * @param string $event_type Stripe event type for log column.
	 *
	 * @return bool True if the event is fresh and should be dispatched.
	 *              False if it has already been recorded.
	 */
	private function record_event_or_skip( string $event_id, string $event_type ): bool {
		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );
		$inserted = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (event_id, event_type, received_at) VALUES (%s, %s, %s)',
				DbTables::stripe_webhook_log(),
				$event_id,
				$event_type,
				current_time( 'mysql', true )
			)
		);
		$wpdb->suppress_errors( $suppress );

		if ( false === $inserted ) {
			// SQL failure (e.g. table missing pre-migration) — let the
			// event through. Per-handler guards still de-dup.
			Logger::warning( 'WebhookController: idempotency log insert failed', [
				'event_id'   => $event_id,
				'event_type' => $event_type,
				'last_error' => $wpdb->last_error,
			] );
			return true;
		}

		return 1 === (int) $inserted;
	}

	/**
	 * Finds a booking row by its stored Stripe PaymentIntent ID.
	 *
	 * @param string $payment_intent_id  Stripe pi_... identifier.
	 *
	 * @return object|null
	 */
	private function find_booking_by_payment_intent( string $payment_intent_id ): ?object {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i
				 WHERE stripe_payment_intent_id = %s
				 LIMIT 1",
				DbTables::bookings(),
				$payment_intent_id
			)
		);

		return $row ?: null;
	}

	/**
	 * Updates payment_status, amount_paid, and transaction_id on a booking row.
	 *
	 * @param int    $booking_id         Row ID in gg_bookings.
	 * @param string $payment_status     New payment status.
	 * @param float  $amount_paid        Amount received from gateway.
	 * @param string $payment_intent_id  Stripe PaymentIntent ID for cross-reference.
	 */
	private function update_booking_payment_status(
		int $booking_id,
		string $payment_status,
		float $amount_paid,
		string $payment_intent_id
	): void {
		global $wpdb;

		$wpdb->update(
			DbTables::bookings(),
			[
				'payment_status' => $payment_status,
				'amount_paid'    => number_format( $amount_paid, 2, '.', '' ),
				'transaction_id' => $payment_intent_id,
				'updated_at'     => current_time( 'mysql', true ),
			],
			[ 'id' => $booking_id ]
		);
	}
}
