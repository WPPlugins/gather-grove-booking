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
use GatherGrove\Booking\Services\ActivityEmitter;
use GatherGrove\Booking\Services\InvoiceService;
use GatherGrove\Booking\Services\PackageService;
use GatherGrove\Booking\Services\PaymentPlanService;
use GatherGrove\Booking\Services\RefundRecorder;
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

		// A rejected delivery must be a 4xx (audit B18): Stripe retries a
		// non-2xx for days and shows the endpoint as failing, whereas a 200
		// here told Stripe every event landed — a mode-mismatched whsec_
		// silently dropped all of them while the dashboard read healthy.
		if ( '' === $payload || '' === $signature ) {
			Logger::error( 'WebhookController: missing payload or signature' );
			return new \WP_REST_Response( [ 'received' => false, 'error' => 'missing_signature' ], 400 );
		}

		$gateway = new StripeGateway();
		$result  = $gateway->handle_webhook( $payload, $signature );

		if ( ! $result['success'] ) {
			Logger::error( 'WebhookController: webhook verification failed', [
				'error' => $result['error'],
			] );
			return new \WP_REST_Response( [ 'received' => false, 'error' => 'signature_verification_failed' ], 400 );
		}

		$event_id   = (string) ( $result['event_id'] ?? '' );
		$event_type = $result['event_type'];
		$event_data = $result['data'];

		// Idempotency by Stripe event ID (rule 144, bundle-handshakes §2.1) is
		// recorded by process_webhook_event() — at the moment the event is
		// actually handled, not here at enqueue time (audit B18). Recording
		// it before the async job ran meant a lost Action Scheduler job made
		// Stripe's retry a "duplicate" and the event unrecoverable.
		//
		// Dispatch event — offload heavy processing to the shared async backend
		// (core's bundled Action Scheduler, via GatherGrove\Core\Async\JobRunner)
		// when present; otherwise process inline so a webhook is never dropped.
		$payload = [ 'event_type' => $event_type, 'data' => $event_data, 'event_id' => $event_id ];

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
		$event_id   = (string) ( $event['event_id'] ?? '' );

		// Idempotency by Stripe event ID (rule 144). INSERT IGNORE writes 1
		// row if new, 0 if a prior delivery already landed — in which case
		// the event has been handled and is not dispatched again. Empty
		// event_id (older payloads, direct callers) is allowed through; the
		// per-handler idempotency guards still catch duplicates.
		if ( '' !== $event_id && ! $this->record_event_or_skip( $event_id, (string) $event_type ) ) {
			Logger::info( 'WebhookController: duplicate event ignored', [
				'event_id'   => $event_id,
				'event_type' => $event_type,
			] );
			return;
		}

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

			// Chargebacks (access & money spec §3.5, rule 214). Free: a
			// booking charge can be disputed on any build. Each event refreshes
			// the dispute and its ledger rows; access ends only on a loss.
			case 'charge.dispute.created':
			case 'charge.dispute.updated':
			case 'charge.dispute.closed':
			case 'charge.dispute.funds_withdrawn':
			case 'charge.dispute.funds_reinstated':
				$this->on_dispute( (string) $event_type, $data );
				break;

			
			
			// reference PackageService (stripped from the free WordPress.org
			// build). A free studio has no subscriptions, so these events never
			// arrive — but guard the dispatch so a stray event becomes a no-op
			// instead of routing into stripped code.
			case 'invoice.payment_succeeded':
				
				break;

			// Tuition billing §6 (1.236.0): a membership invoice was issued —
			// `payment.invoiced` on the activity bus.
			case 'invoice.finalized':
				
				break;

			// Rule 228 (audit URL-5, 1.256.0): a draft membership invoice gets
			// its own membership's current payment terms as its footer.
			case 'invoice.created':
				
				break;

			case 'invoice.payment_failed':
				
				break;

			// Promo holds: a membership's FIRST invoice voided or written off
			// before it was paid hands back the code held on it.
			case 'invoice.voided':
			case 'invoice.marked_uncollectible':
				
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
				if ( 'pay_ahead' === ( ( (array) ( $data['metadata'] ?? [] ) )['gg_object_type'] ?? '' ) ) {
					
					break;
				}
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
		// Credit + card packs and enrollments (BalanceCheckout, 1.182.0) work
		// the same way: fulfilled in the request, card portion only here.
		if ( in_array( $metadata['gg_object_type'] ?? '', \GatherGrove\Booking\Payments\BalanceCheckout::OBJECT_TYPES, true ) ) {
			return;
		}

		// Add seats to a booking (rule 182): charged and fulfilled in the
		// request (SeatsController — synchronous confirm, 3DS resubmit), each
		// added seat carrying its share. Falling through would find a seat by
		// its intent id and overwrite its share with the whole charge. A charge
		// whose seats never landed (the 3DS resubmit never arrived) is logged
		// for the studio, never auto-refunded here: the webhook can beat the
		// browser's resubmit, and refunding then would strand that request.
		// Card on file charged at the front desk (rule 199): booked and
		// recorded in the request. Falling through would treat the booking's
		// explicit 'paid' row as an unfinished card payment.
		if ( 'desk_booking' === ( $metadata['gg_object_type'] ?? '' ) ) {
			
			return;
		}

		if ( 'add_seats' === ( $metadata['gg_object_type'] ?? '' ) ) {
			\GatherGrove\Booking\REST\Controllers\SeatsController::reconcile_intent( $payment_intent_id, $metadata );
			return;
		}

		// The rest of a course price, paid on the balance page after the
		// studio credit chosen at checkout was spent elsewhere
		// (CourseBalanceDue). Charged and granted in the buyer's request; this
		// finishes the job only if that request died after the charge. A
		// settled balance (or a redelivery) is a no-op. Literal string: this
		// line survives in the FREE build, where the class is stripped.
		if ( 'course_balance' === ( $metadata['gg_object_type'] ?? '' ) ) {
			
			return;
		}

		// Part of a pack's open balance paid online (rule 238). Recorded in
		// the client's request; this finishes the job only if that request
		// died after the charge. Already recorded (or a redelivery) is a no-op.
		// Literal string: this line survives in the FREE build.
		if ( 'open_balance' === ( $metadata['gg_object_type'] ?? '' ) ) {
			
			return;
		}

		// A season registration fee paid online (rule 239) — the same
		// finish-the-job path as an open balance. Literal string: this line
		// survives in the FREE build.
		if ( 'season_fee' === ( $metadata['gg_object_type'] ?? '' ) ) {
			
			return;
		}

		// Pay ahead: credited from the intent too, so a saved-card payment
		// whose request died after Stripe charged it is still credited, and a
		// Checkout payment is credited whichever event lands first (both key
		// on the intent, so it happens once). No booking behind it.
		if ( 'pay_ahead' === ( $metadata['gg_object_type'] ?? '' ) ) {
			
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

		// The seat is gone. A booking the cleanup sweep (or the client)
		// cancelled while the card was still authenticating must not be
		// flipped to completed and "confirmed" by a late succeeded event —
		// the money comes back instead (audit B8). The refund's own
		// charge.refunded webhook writes the ledger row + refunded status.
		if ( in_array( (string) $booking->status, [ 'cancelled', 'late_cancel' ], true ) ) {
			$refund = ( new StripeGateway() )->refund( $payment_intent_id, null, 'requested_by_customer' );
			if ( $refund['success'] ) {
				Logger::warning( 'WebhookController: payment succeeded for a cancelled booking — refunded', [
					'booking_id'        => $booking->id,
					'payment_intent_id' => $payment_intent_id,
					'refund_id'         => $refund['refund_id'],
				] );
			} else {
				Logger::error( 'WebhookController: payment succeeded for a cancelled booking and the refund FAILED — needs manual handling', [
					'booking_id'        => $booking->id,
					'payment_intent_id' => $payment_intent_id,
					'error'             => $refund['error'],
				] );
			}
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

		// The code the booker used is counted now that the card has actually
		// been charged (rule 67) — never when the intent was minted. Drop-ins
		// and appointments carry it in the intent's gg_promo_* metadata.
		// Idempotent per booking, on top of the completed-status guard above.
		\GatherGrove\Booking\Services\PromoCodeService::record_booking_promo_from_intent(
			(int) $booking->id,
			(int) ( $booking->client_id ?? 0 ),
			$metadata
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

		// A declined attempt followed by a successful retry on the same
		// intent delivers payment_failed AFTER succeeded often enough — and
		// Stripe makes no ordering promise. Money that has settled (or been
		// refunded) is never un-settled by a late failure event (audit B10).
		if ( in_array( (string) $booking->payment_status, [ 'completed', 'refunded' ], true ) ) {
			Logger::info( 'WebhookController: late payment_failed ignored — booking already settled', [
				'booking_id'        => $booking->id,
				'payment_status'    => $booking->payment_status,
				'payment_intent_id' => $payment_intent_id,
			] );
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

		// A refunded pay-ahead payment must take its credit back, or the
		// family keeps a paid month the studio has returned the money for.
		
		

		$booking = $this->find_booking_by_payment_intent( $payment_intent_id );

		if ( null === $booking ) {
			// Not a session booking — it may still be a product purchase (a
			// pack, a course's second card, a membership charge, a gift card).
			// Recorded through RefundRecorder (rules 213, 215); a full pack
			// refund ends its access there, a gift card loses the value. A
			// no-op for charges that are no product of ours (invoice Payment
			// Links).
			$this->record_product_refund( $payment_intent_id, $data );
			return;
		}

		// Idempotency — plugin-initiated refunds have already set this, and a
		// FULLY refunded booking has nothing left to sync.
		if ( 'refunded' === $booking->payment_status ) {
			return;
		}

		global $wpdb;

		// amount_refunded is CUMULATIVE across every refund on the charge
		// (audit B13). A $5 partial used to read as "refunded" and the next
		// partial was then dropped by the guard above. The status now follows
		// the comparison with what was paid, and each refund is its own ledger
		// row keyed on its Stripe refund id (re.…), so a redelivered event —
		// or the second partial — never double-writes or vanishes.
		$cumulative  = isset( $data['amount_refunded'] ) ? round( (float) $data['amount_refunded'] / 100, 2 ) : 0.00;
		$amount_paid = round( (float) ( $booking->amount_paid ?? 0 ), 2 );
		$is_full     = $amount_paid > 0 ? $cumulative >= $amount_paid : true;
		$charge_id   = sanitize_text_field( $data['id'] ?? '' );

		// Per-refund rows. Stripe embeds the refund list on the charge; when
		// it is absent (trimmed payload), fall back to the cumulative delta
		// against what this booking has already logged.
		$refunds = [];
		foreach ( (array) ( $data['refunds']['data'] ?? [] ) as $refund ) {
			$refund = (array) $refund;
			$rid    = sanitize_text_field( (string) ( $refund['id'] ?? '' ) );
			$ramt   = round( (float) ( $refund['amount'] ?? 0 ) / 100, 2 );
			if ( '' !== $rid && $ramt > 0 ) {
				$refunds[ $rid ] = $ramt;
			}
		}
		if ( empty( $refunds ) ) {
			$already = round( abs( (float) $wpdb->get_var( $wpdb->prepare(
				"SELECT COALESCE( SUM( amount ), 0 ) FROM %i
				 WHERE booking_id = %d AND type = 'refund'",
				DbTables::transactions(),
				(int) $booking->id
			) ) ), 2 );
			$delta   = round( $cumulative - $already, 2 );
			if ( $delta > 0 ) {
				$refunds[ $charge_id . ':' . (string) (int) round( $cumulative * 100 ) ] = $delta;
			}
		}

		$written = 0.00;
		foreach ( $refunds as $rid => $ramt ) {
			$exists = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT id FROM %i WHERE stripe_id = %s AND type = 'refund' LIMIT 1",
				DbTables::transactions(),
				$rid
			) );
			if ( $exists > 0 ) {
				continue;
			}
			TransactionService::log(
				'refund',
				(int) ( $booking->client_id ?? 0 ),
				-$ramt,
				[
					'booking_id'     => (int) $booking->id,
					'stripe_id'      => $rid,
					'payment_method' => 'stripe',
					'status'         => 'completed',
					'description'    => $is_full
						? __( 'Refund (issued from Stripe Dashboard)', 'gather-grove-booking' )
						: __( 'Partial refund (issued from Stripe Dashboard)', 'gather-grove-booking' ),
				]
			);
			$written += $ramt;
		}

		$wpdb->update(
			DbTables::bookings(),
			[
				'payment_status' => $is_full ? 'refunded' : 'partially_refunded',
				'updated_at'     => current_time( 'mysql', true ),
			],
			[ 'id' => (int) $booking->id ],
			[ '%s', '%s' ],
			[ '%d' ]
		);

		// Flip the original booking_payment transaction to 'refunded' so
		// reports reconcile — mirrors ajax_process_refund's behaviour. Only
		// once the charge is FULLY refunded: a partial leaves revenue partly
		// earned.
		if ( $is_full ) {
			$original_tx = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT id FROM %i
					 WHERE booking_id = %d AND status = 'completed' AND type <> 'refund'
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
		}

		do_action( 'gather_grove_booking_refunded_via_webhook', (int) $booking->id, $written, $is_full, $cumulative );

		Logger::info( 'WebhookController: dashboard-initiated refund synced', [
			'booking_id' => $booking->id,
			'charge_id'  => $charge_id,
			'amount'     => $written,
			'cumulative' => $cumulative,
			'full'       => $is_full,
		] );
	}

	/**
	 * Stores the PaymentIntent that paid a membership invoice on its ledger
	 * row (1.249.0, rule 213; access & money spec §3.1). From the event's own
	 * `payments` when Stripe included them, else one invoicePayments call
	 * (stripe-php 21 / API 2025-03+: an invoice no longer names its charge or
	 * payment intent). Best effort: a failure leaves the column empty and a
	 * later refund looks it up.
	 *
	 * @param array<string, mixed> $invoice Stripe Invoice object.
	 */
	private function remember_invoice_payment( int $txn_id, array $invoice ): void {
		if ( $txn_id <= 0 || (int) ( $invoice['amount_paid'] ?? 0 ) <= 0 ) {
			return;
		}

		$pi = '';
		foreach ( (array) ( $invoice['payments']['data'] ?? [] ) as $payment ) {
			$payment = (array) $payment;
			$inner   = (array) ( $payment['payment'] ?? [] );
			if ( 'paid' === (string) ( $payment['status'] ?? '' ) && 'payment_intent' === (string) ( $inner['type'] ?? '' ) ) {
				$pi = (string) ( is_array( $inner['payment_intent'] ?? null ) ? ( $inner['payment_intent']['id'] ?? '' ) : ( $inner['payment_intent'] ?? '' ) );
				break;
			}
		}
		if ( '' === $pi ) {
			$invoice_id = sanitize_text_field( (string) ( $invoice['id'] ?? '' ) );
			$pi         = '' !== $invoice_id ? ( new StripeGateway() )->payment_intent_for_billing_ref( $invoice_id ) : '';
		}

		RefundRecorder::remember_payment_intent( $txn_id, sanitize_text_field( $pi ) );
	}

	/**
	 * Records a refund of a product charge — a pack, a course's second card,
	 * a membership charge — through RefundRecorder (rule 213, access & money
	 * spec §3.1, audit L8 / $-3 / $-16). The refund is usually one made in the
	 * Stripe Dashboard; when it is the echo of Booking's own Refund button the
	 * recorder finds it on the books and nothing more happens.
	 *
	 * Matching. A pack's ledger row (and a second card's) keeps the
	 * PaymentIntent as its `stripe_id`. A membership charge's row keeps the
	 * `sub_…` / `in_…` — the PaymentIntent is in `stripe_payment_intent_id`
	 * from 1.249.0, and for an older row it is looked up once
	 * (invoicePayments → the invoice → its subscription) and stored. A gift
	 * card is matched first, by its `transaction_id` or the charge's
	 * `gift_card_id` metadata (1.251.0, rule 215): the refund settles its
	 * `gift_card_purchase` row and the card — or the credit it became — loses
	 * the value (GiftCardRefunds). Invoice Payment Links match nothing.
	 *
	 * Each refund on the charge is recorded once: by its `re_…` when Stripe
	 * sent the list, otherwise as what the cumulative `amount_refunded` adds
	 * to what the ledger already holds for the payment. A full refund of a
	 * pack ends its access; a part only records the money (Q1); a membership
	 * charge never ends the membership (Q2).
	 *
	 * @param string               $payment_intent_id The charge's payment intent.
	 * @param array<string, mixed> $data              Stripe Charge object.
	 */
	private function record_product_refund( string $payment_intent_id, array $data ): void {
		// A gift card first: a local lookup, so a card bought by a member who
		// also holds a subscription never costs paid_row_for_payment()'s
		// Stripe call.
		$card = \GatherGrove\Booking\Services\GiftCardRefunds::card_for_payment( $payment_intent_id, (array) ( $data['metadata'] ?? [] ) );
		if ( null !== $card ) {
			$paid = \GatherGrove\Booking\Services\GiftCardRefunds::purchase_row( (int) $card->id );
		} else {
			$paid = $this->paid_row_for_payment( $payment_intent_id, $data );
			if ( null === $paid ) {
				return;
			}
		}

		$is_charge  = null !== $paid && in_array( (string) $paid->type, [ 'membership', 'membership_renewal' ], true );
		$charge_id  = sanitize_text_field( (string) ( $data['id'] ?? '' ) );
		$cumulative = round( (float) ( $data['amount_refunded'] ?? 0 ) / 100, 2 );
		$currency   = strtoupper( sanitize_text_field( (string) ( $data['currency'] ?? '' ) ) );

		// Oldest first, so a part that brings the total to the whole is the
		// one recorded as the full refund.
		$refunds = [];
		foreach ( array_reverse( (array) ( $data['refunds']['data'] ?? [] ) ) as $refund ) {
			$refund = (array) $refund;
			$rid    = sanitize_text_field( (string) ( $refund['id'] ?? '' ) );
			$ramt   = round( (float) ( $refund['amount'] ?? 0 ) / 100, 2 );
			if ( '' !== $rid && $ramt > 0 && 'failed' !== (string) ( $refund['status'] ?? '' ) ) {
				$refunds[ $rid ] = $ramt;
			}
		}
		if ( [] === $refunds ) {
			$delta = round( $cumulative - RefundRecorder::refunded_for_payment( $payment_intent_id ), 2 );
			if ( $delta > 0 ) {
				$refunds[ $charge_id . ':' . (string) (int) round( $cumulative * 100 ) ] = $delta;
			}
		}

		$charged = (int) ( $data['amount'] ?? 0 );
		foreach ( $refunds as $rid => $ramt ) {
			// Never more than Stripe says has gone back off this payment.
			$room = round( $cumulative - RefundRecorder::refunded_for_payment( $payment_intent_id ), 2 );
			$ramt = min( $ramt, $room );
			if ( $ramt <= 0 ) {
				continue;
			}

			$result = RefundRecorder::record( [
				'gift_card_id'        => null !== $card ? (int) $card->id : 0,
				'client_package_id'   => $is_charge || null !== $card ? 0 : (int) $paid->client_package_id,
				'transaction_id'      => $is_charge && null === $card ? (int) $paid->id : 0,
				'amount'              => $ramt,
				'stripe_refund_id'    => (string) $rid,
				'payment_intent_id'   => $payment_intent_id,
				'method'              => 'stripe',
				'source'              => 'webhook',
				'end_access'          => false,
				'settle'              => true,
				'paid_transaction_id' => null !== $paid ? (int) $paid->id : 0,
				'charge_id'           => $charge_id,
				'currency'            => $currency,
				'description'         => $charged > 0 && (int) round( $ramt * 100 ) >= $charged
					? __( 'Refund (issued from Stripe Dashboard)', 'gather-grove-booking' )
					: __( 'Partial refund (issued from Stripe Dashboard)', 'gather-grove-booking' ),
			] );

			Logger::info( 'WebhookController: product refund synced', [
				'transaction_id'    => null !== $paid ? (int) $paid->id : 0,
				'client_package_id' => null !== $paid ? (int) $paid->client_package_id : 0,
				'gift_card_id'      => null !== $card ? (int) $card->id : 0,
				'refund'            => $rid,
				'amount'            => $ramt,
				'recorded'          => $result->recorded,
				'full'              => $result->is_full,
				'access_ended'      => $result->access_ended,
			] );
		}
	}

	/**
	 * A chargeback event (rule 214): match the disputed payment to what it
	 * paid for, then Services\Disputes keeps the record, the ledger and the
	 * staff notice. Never throws — a dispute that cannot be handled is logged
	 * and Stripe still gets its 200.
	 *
	 * @param array<string, mixed> $data Stripe Dispute object.
	 */
	private function on_dispute( string $event_type, array $data ): void {
		try {
			\GatherGrove\Booking\Services\Disputes::handle( $event_type, $data, $this->match_dispute( $data ) );
		} catch ( \Throwable $e ) {
			Logger::error( 'WebhookController: dispute event failed', [
				'event_type' => $event_type,
				'dispute'    => sanitize_text_field( (string) ( $data['id'] ?? '' ) ),
				'error'      => $e->getMessage(),
			] );
		}
	}

	/**
	 * What a disputed payment paid for — the same matching a Dashboard
	 * refund uses (a booking by its PaymentIntent, then a pack / membership
	 * charge through paid_row_for_payment()), then a gift card, then any
	 * other payment on the ledger. A dispute already matched keeps its match
	 * (no second Stripe call per event). Nothing found → object_type ''; the
	 * dispute is still recorded and staff still hear about it.
	 *
	 * @param array<string, mixed> $data Stripe Dispute object.
	 * @return array{object_type: string, object_id: int, client_package_id: int, booking_id: int, client_id: int}
	 */
	private function match_dispute( array $data ): array {
		global $wpdb;

		$match = [ 'object_type' => '', 'object_id' => 0, 'client_package_id' => 0, 'booking_id' => 0, 'client_id' => 0 ];

		$known = $wpdb->get_row( $wpdb->prepare(
			"SELECT object_type, object_id, client_package_id, booking_id, client_id FROM %i WHERE stripe_dispute_id = %s AND object_type <> ''",
			DbTables::disputes(),
			sanitize_text_field( (string) ( $data['id'] ?? '' ) )
		) );
		if ( $known ) {
			return [
				'object_type'       => (string) $known->object_type,
				'object_id'         => (int) $known->object_id,
				'client_package_id' => (int) $known->client_package_id,
				'booking_id'        => (int) $known->booking_id,
				'client_id'         => (int) $known->client_id,
			];
		}

		$pi = $data['payment_intent'] ?? '';
		$pi = sanitize_text_field( (string) ( is_array( $pi ) ? ( $pi['id'] ?? '' ) : $pi ) );
		if ( ! str_starts_with( $pi, 'pi_' ) ) {
			return $match;
		}

		$booking = $this->find_booking_by_payment_intent( $pi );
		if ( null !== $booking ) {
			return array_merge( $match, [ 'object_type' => 'booking', 'object_id' => (int) $booking->id, 'booking_id' => (int) $booking->id, 'client_id' => (int) ( $booking->client_id ?? 0 ) ] );
		}

		$paid = $this->paid_row_for_payment( $pi, [] );
		if ( null === $paid && 0 < (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM %i WHERE stripe_subscription_id IS NOT NULL AND stripe_subscription_id <> '' LIMIT 1",
			DbTables::client_packages()
		) ) ) {
			// A membership charge from before 1.249.0: its customer first.
			$customer = ( new StripeGateway() )->customer_for_payment_intent( $pi );
			if ( '' !== $customer ) {
				$paid = $this->paid_row_for_payment( $pi, [ 'customer' => $customer ] );
			}
		}
		if ( null !== $paid ) {
			$is_charge = in_array( (string) $paid->type, [ 'membership', 'membership_renewal' ], true );
			return array_merge( $match, [
				'object_type'       => $is_charge ? 'membership_charge' : 'package',
				'object_id'         => $is_charge ? (int) $paid->id : (int) $paid->client_package_id,
				'client_package_id' => (int) $paid->client_package_id,
				'client_id'         => (int) $paid->client_id,
			] );
		}

		$card = $wpdb->get_row( $wpdb->prepare(
			'SELECT id, purchaser_client_id FROM %i WHERE transaction_id = %s ORDER BY id ASC LIMIT 1',
			DbTables::gift_cards(),
			$pi
		) );
		if ( $card ) {
			return array_merge( $match, [ 'object_type' => 'gift_card', 'object_id' => (int) $card->id, 'client_id' => (int) ( $card->purchaser_client_id ?? 0 ) ] );
		}

		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT id, client_id, booking_id, client_package_id FROM %i
			 WHERE ( stripe_id = %s OR stripe_payment_intent_id = %s )
			   AND type NOT IN ( 'refund', 'dispute', 'dispute_fee' ) AND amount > 0
			 ORDER BY id ASC LIMIT 1",
			DbTables::transactions(),
			$pi,
			$pi
		) );
		if ( $row ) {
			return array_merge( $match, [
				'object_type'       => 'payment',
				'object_id'         => (int) $row->id,
				'client_package_id' => (int) ( $row->client_package_id ?? 0 ),
				'booking_id'        => (int) ( $row->booking_id ?? 0 ),
				'client_id'         => (int) $row->client_id,
			] );
		}

		return $match;
	}

	/**
	 * The ledger row that holds the money a refunded PaymentIntent paid: a
	 * pack's purchase row or a second card's row (`stripe_id` = the PI), a
	 * membership charge (`stripe_payment_intent_id`, or found once through
	 * Stripe for a row older than 1.249.0), or the purchase row of a pack
	 * whose `transaction_id` is the PI. Null when the payment is no product
	 * charge Booking knows.
	 *
	 * @param array<string, mixed> $data Stripe Charge object.
	 */
	private function paid_row_for_payment( string $payment_intent_id, array $data ): ?object {
		global $wpdb;

		$tx = DbTables::transactions();

		// A pack's purchase row / a course's second-card row.
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM %i
			 WHERE stripe_id = %s AND client_package_id IS NOT NULL AND booking_id IS NULL
			   AND type IN ( 'purchase', 'free', 'comp' )
			   AND ( meta IS NULL OR JSON_EXTRACT( meta, '$.carved_from' ) IS NULL )
			 ORDER BY id ASC LIMIT 1",
			$tx,
			$payment_intent_id
		) );
		if ( $row ) {
			return $row;
		}

		// A membership charge that already knows its payment.
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM %i
			 WHERE stripe_payment_intent_id = %s AND type IN ( 'membership', 'membership_renewal' )
			   AND ( meta IS NULL OR JSON_EXTRACT( meta, '$.carved_from' ) IS NULL )
			 ORDER BY id ASC LIMIT 1",
			$tx,
			$payment_intent_id
		) );
		if ( $row ) {
			return $row;
		}

		// A pack whose purchase row has no Stripe id of its own.
		$cp_id = (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT id FROM %i WHERE transaction_id = %s ORDER BY id DESC LIMIT 1',
			DbTables::client_packages(),
			$payment_intent_id
		) );
		if ( $cp_id > 0 ) {
			$row = $wpdb->get_row( $wpdb->prepare(
				"SELECT * FROM %i
				 WHERE client_package_id = %d AND booking_id IS NULL AND type IN ( 'purchase', 'free', 'comp' )
				   AND ( meta IS NULL OR JSON_EXTRACT( meta, '$.carved_from' ) IS NULL )
				 ORDER BY id ASC LIMIT 1",
				$tx,
				$cp_id
			) );
			if ( $row ) {
				return $row;
			}
		}

		// A membership charge from before 1.249.0. Ask Stripe only when the
		// charge's customer holds a subscription here — a refunded gift card
		// or invoice Payment Link never costs a call.
		$customer = sanitize_text_field( (string) ( $data['customer'] ?? '' ) );
		if ( '' === $customer || 0 === (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM %i WHERE stripe_customer_id = %s AND stripe_subscription_id IS NOT NULL AND stripe_subscription_id <> ''",
			DbTables::client_packages(),
			$customer
		) ) ) {
			return null;
		}

		$invoice = ( new StripeGateway() )->invoice_for_payment_intent( $payment_intent_id );
		$row     = null;
		if ( '' !== $invoice['invoice_id'] ) {
			$row = $wpdb->get_row( $wpdb->prepare(
				"SELECT * FROM %i WHERE type = 'membership_renewal' AND stripe_id = %s ORDER BY id ASC LIMIT 1",
				$tx,
				$invoice['invoice_id']
			) );
		}
		if ( ! $row && '' !== $invoice['subscription_id'] && 'subscription_create' === $invoice['billing_reason'] ) {
			$row = $wpdb->get_row( $wpdb->prepare(
				"SELECT * FROM %i WHERE type = 'membership' AND stripe_id = %s ORDER BY id ASC LIMIT 1",
				$tx,
				$invoice['subscription_id']
			) );
		}
		if ( ! $row ) {
			return null;
		}

		RefundRecorder::remember_payment_intent( (int) $row->id, $payment_intent_id );

		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $tx, (int) $row->id ) );
	}

	// ---------------------------------------------------------------------------
	// Subscription event handlers
	// ---------------------------------------------------------------------------

	/**
	 * Whether a failed invoice is a checkout's FIRST payment rather than a
	 * renewal: Stripe's `subscription_create` billing reason on a membership
	 * that never started. 'pending' is the checkout row, 'incomplete' is one
	 * already marked failed, and a 'past_due' row that was never activated is
	 * one an earlier build wrongly sent into dunning. An invoiced membership
	 * is 'active' (with activated_at) before its first bill is paid, so it is
	 * a started membership and keeps the dunning path.
	 *
	 * @param array<string, mixed> $data Stripe Invoice object as array.
	 * @param object               $cp   gg_client_packages row.
	 */
	private static function is_signup_payment_failure( array $data, object $cp ): bool {
		if ( 'subscription_create' !== (string) ( $data['billing_reason'] ?? '' ) ) {
			return false;
		}

		$status = (string) $cp->status;
		if ( in_array( $status, [ 'pending', 'incomplete' ], true ) ) {
			return true;
		}

		return 'past_due' === $status && empty( $cp->activated_at );
	}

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
		// Pay ahead (tuition billing §7) handles its own unpaid state — a bank
		// payment shows as "processing" on the portal until it clears — so it
		// is routed before the generic not-yet-paid return below. Literal
		// string, not the PayAhead constant: this line survives in the FREE
		// build, where the class is stripped.
		if ( 'pay_ahead' === ( ( (array) ( $data['metadata'] ?? [] ) )['gg_object_type'] ?? '' ) ) {
			
			return;
		}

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

		// Rule 184: the PaymentIntent is what a later cancel refunds against.
		$result = InvoiceService::process_payment_completion( $payment_link, sanitize_text_field( (string) ( $data['payment_intent'] ?? '' ) ) );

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
