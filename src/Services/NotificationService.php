<?php
/**
 * Outgoing notification dispatcher.
 *
 * Wires plugin action hooks to the appropriate email notification classes.
 * All callbacks execute AFTER the DB transaction has committed — this class
 * never calls BookingService or touches the booking critical section.
 *
 * Hook registrations live in init() so they are not added inside the
 * constructor, per CLAUDE.md § "Do not register hooks inside constructors".
 *
 * The gather_grove_send_reminders cron hook is registered by ReminderDispatcher;
 * this service provides the callback that runs when that hook fires.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\EmailSettings;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Models\Invoice;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Notifications\InvoiceReceiptEmail;
use GatherGrove\Booking\Notifications\BookingApprovalRequestEmail;
use GatherGrove\Booking\Notifications\BookingCancelledEmail;
use GatherGrove\Booking\Notifications\AppointmentConfirmedEmail;
use GatherGrove\Booking\Notifications\BookingConfirmedEmail;
use GatherGrove\Booking\Notifications\GiftCardEmail;
use GatherGrove\Booking\Notifications\PurchaseReceiptEmail;
use GatherGrove\Booking\Notifications\CourseWelcomeEmail;
use GatherGrove\Booking\Notifications\CourseEnrollmentAlertEmail;
use GatherGrove\Booking\Notifications\BookingRejectedEmail;
use GatherGrove\Booking\Notifications\BookingReminderEmail;
use GatherGrove\Booking\Notifications\MembershipRequestedEmail;
use GatherGrove\Booking\Notifications\MembershipApprovedEmail;
use GatherGrove\Booking\Notifications\MembershipRejectedEmail;
use GatherGrove\Booking\Notifications\EnrollmentApprovalRequestEmail;
use GatherGrove\Booking\Notifications\EnrollmentRejectedEmail;
use GatherGrove\Booking\Notifications\EnrollmentRequestReceivedEmail;
use GatherGrove\Booking\Notifications\EmailVerificationEmail;
use GatherGrove\Booking\Notifications\GuestAccountWelcomeEmail;
use GatherGrove\Booking\Notifications\GuestSeatEmail;
use GatherGrove\Booking\Notifications\InstructorBookingEmail;
use GatherGrove\Booking\Services\EnrollmentNotifier;
use GatherGrove\Booking\Notifications\MailThrottle;
use GatherGrove\Booking\Notifications\SessionCancelledEmail;
use GatherGrove\Booking\Notifications\SubstituteAssignedEmail;
use GatherGrove\Booking\Notifications\SubstituteClearedEmail;
use GatherGrove\Booking\Notifications\WaitlistJoinedEmail;
use GatherGrove\Booking\Notifications\WaitlistNotifiedEmail;
use GatherGrove\Booking\Utilities\Logger;

final class NotificationService {

	/**
	 * Registers all notification hooks.
	 *
	 * Called by Plugin::boot_notifications() during plugins_loaded.
	 */
	public function init(): void {
		// Client-facing booking confirmation email fires on the payment-confirmed
		// action — NOT on booking_confirmed — so pending Stripe bookings do not
		// trigger a "you're confirmed" email before the card has actually been
		// charged. Settled bookings (free/comp/paid/package) fire both actions
		// in sequence from BookingService post-commit.
		add_action( 'gather_grove_booking_payment_confirmed', [ $this, 'on_booking_payment_confirmed' ], 10, 4 );
		add_action( AppointmentReschedule::ACTION, [ $this, 'on_appointment_rescheduled' ], 10, 1 );
		add_action( 'gather_grove_booking_cancelled',  [ $this, 'on_booking_cancelled'  ], 10, 2 );
		// Rule 187: a late cancel gets its own one email (what happened to
		// the money); a Stripe-dashboard refund tells the client too.
		add_action( 'gather_grove_booking_late_cancelled', [ $this, 'on_booking_late_cancelled' ], 10, 2 );
		add_action( 'gather_grove_booking_refunded_via_webhook', [ $this, 'on_booking_refunded_via_webhook' ], 10, 2 );
		// Every other way of paying already receipts the payer; paying an
		// invoice sent nothing at all until 1.90.0. The hook was fired from
		// InvoiceService all along — it simply had no listener.
		add_action( 'gather_grove_invoice_paid',       [ $this, 'on_invoice_paid' ], 10, 1 );
		add_action( 'gather_grove_waitlist_joined',    [ $this, 'on_waitlist_joined'   ], 10, 3 );
		add_action( 'gather_grove_waitlist_promoted', [ $this, 'on_waitlist_promoted' ], 10, 1 );
		// 3 args (rule 172): ( $session_id, $reason, $result ). Registered with
		// accepted_args = 1 until 1.201.0, so the reason never reached the
		// client email.
		add_action( 'gather_grove_session_cancelled',  [ $this, 'on_session_cancelled'  ], 10, 3 );
		add_action( 'gather_grove_send_reminders',     [ $this, 'send_upcoming_reminders' ] );
		// Instructor notification also waits for payment to settle — no point
		// pinging the instructor about a pending booking that might be swept.
		add_action( 'gather_grove_booking_payment_confirmed',  [ $this, 'handle_instructor_notification' ], 20, 3 );
		add_action( 'gather_grove_membership_cancelled',      [ $this, 'send_membership_cancelled' ], 10, 2 );
		add_action( 'gather_grove_membership_payment_failed', [ $this, 'send_membership_payment_failed' ], 10, 2 );
		// A checkout's FIRST payment failed (1.266.1): not dunning — the
		// member never started and Stripe won't retry. "Try again" for the
		// buyer, "signup payment failed" for staff.
		add_action( 'gather_grove_membership_signup_payment_failed', [ $this, 'send_membership_signup_payment_failed' ], 10, 3 );
		// Grace window + sliding scale (pwyw spec §7a): cure restores access
		// and everyone hears about it; a family changing their own rate
		// confirms to them and surfaces to staff so nobody is surprised at
		
		// PWYW ride on packages), so these registrations are inert in free.
		add_action( 'gather_grove_membership_payment_cured',       [ $this, 'send_membership_payment_cured' ], 10, 2 );
		add_action( 'gather_grove_membership_rate_change_scheduled', [ $this, 'send_membership_rate_changed' ], 10, 3 );
		// Payment-plan installment receipt ("Payment k of N"). The action only
		
		// so this registration is inert in the free build.
		add_action( 'gather_grove_plan_installment_paid',     [ $this, 'send_plan_installment_receipt' ], 10, 4 );
		// Unpaid first checkout expired (never activated, never charged) — the
		// buyer gets a "didn't complete, you were not charged" note instead of
		// the alarming membership-cancelled email.
		add_action( 'gather_grove_membership_checkout_expired', [ $this, 'send_membership_checkout_expired' ], 10, 2 );
		// Gift welcome email is queued at account creation (meta flag) and
		// flushed only after the associated payment settles — so a failed
		// gift checkout never leaves the recipient with a phantom
		// "you've been gifted…" email.
		add_action( 'gather_grove_client_created_for',        [ $this, 'mark_gift_welcome_pending' ], 10, 5 );
		// Email verification (v0.7.64). Setting-gated — when enabled, every
		// new account creation triggers a verification email immediately.
		// Doesn't conflict with rule 39's "no user-visible emails pre-payment"
		// constraint: verification is account-integrity (like WP's password-
		// setup email), not gift-related.
		add_action( 'gather_grove_client_created_for',        [ $this, 'on_client_created_send_verification' ], 10, 5 );
		add_action( 'gather_grove_package_gifted',            [ $this, 'on_package_gifted' ], 10, 3 );
		add_action( 'gather_grove_membership_gifted',         [ $this, 'on_membership_gifted' ], 10, 3 );
		// Buyer purchase receipts (every commerce purchase). package_purchased
		// fires for self AND gift purchases; on_package_purchased sends the
		// SELF receipt (gift receipts come from on_package_gifted/_membership_gifted,
		// which know the buyer). enrollment_created covers course purchases. The
		
		// so these registrations strip from the free build with their senders.
		
		add_action( 'gather_grove_substitute_assigned',       [ $this, 'on_substitute_assigned' ], 10, 3 );
		add_action( 'gather_grove_substitute_cleared',        [ $this, 'on_substitute_cleared' ], 10, 2 );
		add_action( 'gather_grove_client_created_for',        [ $this, 'on_client_created_send_welcome' ], 10, 5 );
		// Approval workflow (rule 125). pending_approval sends the
		// approve/reject request email to the class instructor + admins.
		// rejected fires after Stripe refund completes (or is skipped for
		// non-Stripe bookings); we already short-circuit the standard
		// booking_cancelled email via a suppress transient set in
		// ApprovalService::reject().
		add_action( 'gather_grove_booking_pending_approval',  [ $this, 'on_booking_pending_approval' ], 10, 4 );
		add_action( 'gather_grove_booking_rejected',          [ $this, 'on_booking_rejected' ], 10, 5 );
		// Approval-gated course enrollments (rule 125, enrollment flavour).
		// pending → approve/reject request to instructor + staff AND a
		// request-received acknowledgement to the buyer (their card was
		// charged, so silence is not an option). rejected → dedicated
		// rejection email; the per-child cancel emails are suppressed by
		// EnrollmentApprovalService::reject(). Approval fires the deferred
		
		// enrollment email classes strip from the free build.
		
		// Me + Guests (rule 130 extension): each named guest seat announces
		// itself post-commit; guests who came with an email get a "you've
		// been added" notice carrying the waiver signing link when one is
		// outstanding. Email-less guests get nothing (door collection).
		add_action( 'gather_grove_guest_seat_created', [ $this, 'on_guest_seat_created' ], 10, 4 );
		// Seats added to an existing booking (rule 182): ONE email to whoever
		// added them, for all of them (rule 157). Named guests still get their
		// own guest-seat notice above.
		add_action( 'gather_grove_booking_seats_added', [ $this, 'on_seats_added' ], 10, 4 );
		// …and ONE email per teaching instructor for the whole add, not one
		// per seat (the per-seat instructor email is silenced for added
		// seats in SeatEvents). Not gated by the adder's suppression: staff
		// who untick "email the client" still tell the instructor.
		add_action( 'gather_grove_booking_seats_added', [ $this, 'on_seats_added_instructor' ], 20, 4 );
		// Approval-gated memberships (request first, pay on approval). Requested
		// → studio admins; approved/rejected → the buyer. No money moves at
		// request or rejection time, so there is no refund email here.
		
		// the free build, so these registrations strip with them.
		
		
		// 'gather_grove_gift_card_activated' is dispatched by
		// GiftCardService::activate(), reached only via the (stripped) purchase +
		// webhook paths. activate() runs post-settle, so the email never goes out
		
		

		// Studio-brand the sender on every WordPress-core / third-party email
		// that doesn't set its own From: header (the WP new-user notification,
		// the lost-password email, etc.) so a studio's clients never receive
		// mail that appears to come from "WordPress". Our own EmailNotification
		// subclasses always pass an explicit From: header, which overrides
		// these filters — so this governs only the otherwise-unbranded paths.
		// Registered early (priority 5) and upgrades ONLY WordPress's hardcoded
		// defaults, so an SMTP / mail-branding plugin that sets its own sender
		// (typically at priority 10) is never stomped.
		add_filter( 'wp_mail_from_name', [ $this, 'filter_default_mail_from_name' ], 5 );
		add_filter( 'wp_mail_from',      [ $this, 'filter_default_mail_from' ],      5 );
	}

	/**
	 * Upgrades WordPress's default mail-sender NAME ("WordPress") to the
	 * studio's configured From name. Only the literal WP default is replaced —
	 * any other value means the site owner or another plugin has already
	 * customised the sender, and we leave it untouched. The plugin's own
	 * EmailNotification subclasses pass an explicit From: header, which
	 * overrides this filter entirely.
	 *
	 * @param string $from_name Incoming sender name (WP default: "WordPress").
	 * @return string
	 */
	public function filter_default_mail_from_name( $from_name ): string {
		$from_name = (string) $from_name;

		if ( 'WordPress' !== $from_name ) {
			return $from_name;
		}

		$studio     = (string) SettingsManager::get( 'branding.studio_name', (string) get_bloginfo( 'name' ) );
		$configured = (string) SettingsManager::get( 'notifications.from_name', $studio );

		return '' !== $configured ? $configured : $from_name;
	}

	/**
	 * Upgrades WordPress's default mail-sender ADDRESS ("wordpress@<sitedomain>")
	 * to the studio's configured From email. Mirrors
	 * filter_default_mail_from_name(): only the computed WP default is
	 * replaced, so existing customisation (including SMTP plugins) wins.
	 *
	 * @param string $from_email Incoming sender address (WP default: "wordpress@<host>").
	 * @return string
	 */
	public function filter_default_mail_from( $from_email ): string {
		$from_email = (string) $from_email;

		// Reconstruct WP core's default exactly (see wp_mail() in
		// pluggable.php): the site host with any leading "www." stripped,
		// prefixed with "wordpress@".
		$sitename = strtolower( (string) wp_parse_url( network_home_url(), PHP_URL_HOST ) );
		if ( str_starts_with( $sitename, 'www.' ) ) {
			$sitename = substr( $sitename, 4 );
		}
		$wp_default = 'wordpress@' . $sitename;

		if ( strtolower( $from_email ) !== $wp_default ) {
			return $from_email;
		}

		$configured = (string) SettingsManager::get( 'notifications.from_email', '' );

		return ( '' !== $configured && is_email( $configured ) ) ? $configured : $from_email;
	}

	/**
	 * Meta key used to queue a pending gift-welcome email for a recipient
	 * whose account was created during a for-someone purchase or booking.
	 * Consumed and deleted when the associated payment settles.
	 */
	private const WELCOME_PENDING_META = '_gather_grove_gift_welcome_pending';

	/**
	 * Fires on gather_grove_client_created_for.
	 *
	 * Queues a pending welcome email for genuine gift recipients (is_gift=true).
	 * The actual send happens from the settle hooks below once payment clears.
	 * Self-purchases and self-bookings are no-ops here.
	 *
	 * @param int    $user_id  Newly created WP user ID.
	 * @param string $email    Recipient email (unused here — looked up at flush time).
	 * @param string $name     Recipient display name (unused here — looked up at flush time).
	 * @param string $context  'package' or 'booking'. Drives email copy at flush time.
	 * @param bool   $is_gift  True for for-someone flows only.
	 */
	public function mark_gift_welcome_pending(
		int $user_id,
		string $email,
		string $name,
		string $context,
		bool $is_gift
	): void {
		if ( ! $is_gift ) {
			return;
		}
		update_user_meta( $user_id, self::WELCOME_PENDING_META, $context );
	}

	/**
	 * Sends the email-verification message immediately on new-account
	 * creation (v0.7.64). Setting-gated: noop unless
	 * `general.email_verification_enabled` is on. Distinct from the gift
	 * welcome pattern (rule 86) — verification ALWAYS fires at creation
	 * time, not deferred to payment settle, because it's about email
	 * ownership rather than gift fulfillment. Pairs with the WordPress
	 * password-setup email which also lands pre-payment.
	 *
	 * Resolves user_id → client_id via ClientService::get_or_create (rule 34),
	 * which is idempotent. At this point in the flow the gg_clients row
	 * may not yet exist; this call creates it. Subsequent get_or_create
	 * calls in the same request find the existing row.
	 */
	public function on_client_created_send_verification(
		int $user_id,
		string $email,
		string $name,
		string $context,
		bool $is_gift
	): void {
		if ( '1' !== (string) SettingsManager::get( 'general.email_verification_enabled', '0' ) ) {
			return;
		}

		$client_id = ClientService::get_or_create( $user_id );
		if ( $client_id > 0 ) {
			$this->send_verification_email( $client_id );
		}
	}

	/**
	 * Public entry point used by:
	 *   - on_client_created_send_verification() above (new-account path)
	 *   - ClientsPage "Resend verification email" admin action
	 *
	 * No setting gate here — callers should check the setting before
	 * invoking. Always-on for admin resend so studios can manually
	 * trigger a fresh verification link for a specific client even when
	 * the global auto-send setting is off.
	 */
	public function send_verification_email( int $client_id ): void {
		( new EmailVerificationEmail( $client_id ) )->send();
	}

	/**
	 * Fires on gather_grove_package_gifted (post-payment success).
	 *
	 * @param int $client_package_id  Row ID in gg_client_packages.
	 * @param int $recipient_client_id  Row ID in gg_clients.
	 * @param int $purchaser_user_id  WP user ID of the buyer (unused).
	 */
	public function on_package_gifted(
		int $client_package_id,
		int $recipient_client_id,
		int $purchaser_user_id
	): void {
		$this->handle_gifted_purchase( $client_package_id, $recipient_client_id, $purchaser_user_id );
	}

	/**
	 * Fires on gather_grove_membership_gifted (post-payment success).
	 *
	 * @param int $client_package_id  Row ID in gg_client_packages.
	 * @param int $recipient_client_id  Row ID in gg_clients.
	 * @param int $purchaser_user_id  WP user ID of the buyer (unused).
	 */
	public function on_membership_gifted(
		int $client_package_id,
		int $recipient_client_id,
		int $purchaser_user_id
	): void {
		$this->handle_gifted_purchase( $client_package_id, $recipient_client_id, $purchaser_user_id );
	}

	/**
	 * Shared gift settle: flush the recipient welcome (now naming what they got)
	 * AND send the BUYER a purchase receipt framed as a gift. Used by both
	 * on_package_gifted and on_membership_gifted — the item type is derived from
	 * the package meta so each renders correctly.
	 */
	private function handle_gifted_purchase( int $client_package_id, int $recipient_client_id, int $purchaser_user_id ): void {
		$details        = $this->package_receipt_details( $client_package_id );
		$recipient_user = $this->user_id_from_client_id( $recipient_client_id );
		$recipient_name = '';
		if ( $recipient_user > 0 ) {
			$ru             = get_userdata( $recipient_user );
			$recipient_name = $ru ? (string) $ru->display_name : '';
			$this->flush_pending_welcome(
				$recipient_user,
				(string) ( $details['item_name'] ?? '' ),
				(string) ( $details['item_type'] ?? 'package' )
			);
		}

		// Buyer receipt (true-gift framing). Resolve the buyer from the purchaser
		// WP user. on_package_purchased skips true gifts (the recipient is not a
		// household member the buyer manages), so there is no double-send here.
		if ( ! empty( $details ) && $purchaser_user_id > 0 ) {
			$pu = get_userdata( $purchaser_user_id );
			if ( $pu && is_email( (string) $pu->user_email ) ) {
				( new PurchaseReceiptEmail(
					(string) $pu->user_email,
					(string) $pu->display_name,
					$details['item_name'],
					$details['item_type'],
					$details['amount'],
					$details['currency'],
					$recipient_name,
					$purchaser_user_id,
					true // is_true_gift
				) )->send();
			}
		}
	}

	/**
	 * How a course package was paid, in one line for both emails.
	 *
	 * @param array{amount:float,currency:string} $details
	 */
	public static function course_payment_line( array $details, ?object $purchase_txn ): string {
		$meta   = null !== $purchase_txn ? (array) $purchase_txn->meta : array();
		$method = null !== $purchase_txn ? (string) $purchase_txn->payment_method : '';
		$type   = null !== $purchase_txn ? (string) $purchase_txn->type : '';
		$amount = (float) $details['amount'];
		$money  = \GatherGrove\Booking\Utilities\CurrencyHelper::format( $amount, $details['currency'] );

		if ( ! empty( $meta['payment_plan'] ) ) {
			return sprintf(
				/* translators: %s: first payment amount */
				__( 'Payment plan — first payment: %s', 'gather-grove-booking' ),
				$money
			);
		}
		if ( 'free' === $type || 'free' === $method || $amount <= 0.0 ) {
			return ! empty( $meta['promo_id'] )
				? __( 'Free with a promo code', 'gather-grove-booking' )
				: __( 'Free', 'gather-grove-booking' );
		}
		$credit = (float) ( $meta['balance_applied'] ?? 0 );
		if ( 'balance' === $method || ( $credit > 0 && $credit >= $amount - 0.001 ) ) {
			return sprintf(
				/* translators: %s: amount */
				__( 'Paid with studio credit: %s', 'gather-grove-booking' ),
				$money
			);
		}
		if ( $credit > 0 ) {
			return sprintf(
				/* translators: 1: total, 2: credit part */
				__( 'Paid: %1$s (%2$s of it with studio credit)', 'gather-grove-booking' ),
				$money,
				\GatherGrove\Booking\Utilities\CurrencyHelper::format( $credit, $details['currency'] )
			);
		}
		return sprintf(
			/* translators: %s: amount */
			__( 'Paid: %s', 'gather-grove-booking' ),
			$money
		);
	}

	/**
	 * Notifications → "Admin alert recipients", falling back to the From
	 * address, then the site admin (the same chain as AutomationSender's
	 * class-full alerts). Deduplicated, valid addresses only.
	 *
	 * @return string[]
	 */
	public static function admin_alert_recipients(): array {
		$raw = (string) SettingsManager::get( 'notifications.admin_alert_recipients', '' );
		if ( '' === trim( $raw ) ) {
			$raw = (string) SettingsManager::get( 'notifications.from_email', (string) get_bloginfo( 'admin_email' ) );
		}
		$valid = array();
		foreach ( array_map( 'trim', explode( ',', $raw ) ) as $candidate ) {
			$candidate = sanitize_email( $candidate );
			if ( '' !== $candidate && is_email( $candidate ) && ! isset( $valid[ strtolower( $candidate ) ] ) ) {
				$valid[ strtolower( $candidate ) ] = $candidate;
			}
		}
		return array_values( $valid );
	}

	/**
	 * Resolves a client_package row into the fields PurchaseReceiptEmail needs.
	 * Returns [] when the row is missing.
	 *
	 * @return array{package_id:int,client_id:int,item_name:string,item_type:string,amount:float,currency:string}|array{}
	 */
	private function package_receipt_details( int $client_package_id ): array {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT package_id, client_id, purchase_price, currency FROM %i WHERE id = %d",
				DbTables::client_packages(),
				$client_package_id
			)
		);
		if ( ! $row ) {
			return [];
		}
		$pkg_type  = (string) get_post_meta( (int) $row->package_id, 'gg_package_type', true );
		$item_name = (string) get_the_title( (int) $row->package_id );

		// Variable quantity (1.150.0): the receipt names the unit count and
		// unit price — "3 × Coaching Reset Session ($111.00 each)".
		$qty_details = null;
		
		if ( null !== $qty_details ) {
			$item_name = sprintf(
				/* translators: 1: quantity, 2: package title, 3: formatted unit price */
				__( '%1$d × %2$s (%3$s each)', 'gather-grove-booking' ),
				$qty_details['quantity'],
				$item_name,
				\GatherGrove\Booking\Utilities\CurrencyHelper::format( $qty_details['unit_price'], (string) ( $row->currency ?: 'USD' ) )
			);
		}

		return [
			'package_id' => (int) $row->package_id,
			'client_id'  => (int) $row->client_id,
			'item_name'  => $item_name,
			'item_type'  => 'membership' === $pkg_type ? 'membership' : 'package',
			'amount'     => (float) $row->purchase_price,
			'currency'   => (string) ( $row->currency ?: 'USD' ),
		];
	}

	/**
	 * Resolves a gg_clients.id to a buyer contact for receipts.
	 *
	 * @return array{email:string,name:string,user_id:int}
	 */
	private function client_contact( int $client_id ): array {
		$user_id = $this->user_id_from_client_id( $client_id );
		if ( $user_id > 0 ) {
			$u = get_userdata( $user_id );
			if ( $u ) {
				return [ 'email' => (string) $u->user_email, 'name' => (string) $u->display_name, 'user_id' => $user_id ];
			}
		}
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT email, name FROM %i WHERE id = %d", DbTables::clients(), $client_id )
		);
		return [
			'email'   => (string) ( $row->email ?? '' ),
			'name'    => (string) ( $row->name ?? '' ),
			'user_id' => $user_id,
		];
	}

	/**
	 * Sends the queued welcome email (if any) and clears the meta flag.
	 * Optional $item_name / $item_kind let the package/membership gift path name
	 * what the recipient received (e.g. "10-Class Pack" / a membership); the
	 * booking path passes neither and keeps the generic copy.
	 */
	private function flush_pending_welcome( int $user_id, string $item_name = '', string $item_kind = '' ): void {
		$context = (string) get_user_meta( $user_id, self::WELCOME_PENDING_META, true );
		if ( '' === $context ) {
			return;
		}

		$user = get_userdata( $user_id );
		if ( $user ) {
			$this->send_recipient_welcome(
				$user_id,
				$user->user_email,
				$user->display_name,
				$context,
				$item_name,
				$item_kind
			);
		}

		delete_user_meta( $user_id, self::WELCOME_PENDING_META );
	}

	/**
	 * Resolves a gg_clients.id to its WP user_id. Returns 0 if not found
	 * or if the client row has no associated WP user.
	 */
	private function user_id_from_client_id( int $client_id ): int {
		if ( $client_id <= 0 ) {
			return 0;
		}
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT user_id FROM %i WHERE id = %d",
				DbTables::clients(),
				$client_id
			)
		);
	}

	/**
	 * Fires on gather_grove_substitute_assigned.
	 *
	 * @param int $session_id               Session ID.
	 * @param int $substitute_instructor_id Sub instructor post ID.
	 * @param int $original_instructor_id   Original class-level instructor post ID.
	 */
	public function on_substitute_assigned(
		int $session_id,
		int $substitute_instructor_id,
		int $original_instructor_id
	): void {
		( new SubstituteAssignedEmail(
			$session_id,
			$substitute_instructor_id,
			$original_instructor_id
		) )->send();
	}

	/**
	 * Fires on gather_grove_substitute_cleared.
	 *
	 * @param int $session_id             Session ID.
	 * @param int $original_instructor_id Original class-level instructor post ID.
	 */
	public function on_substitute_cleared(
		int $session_id,
		int $original_instructor_id
	): void {
		( new SubstituteClearedEmail(
			$session_id,
			$original_instructor_id
		) )->send();
	}

	/**
	 * Sends a branded welcome email whenever a new WP account is auto-
	 * created during any guest checkout — booking OR package purchase OR
	 * purchase-and-book. Replaces WordPress's bare
	 * `wp_new_user_notification()` (sterile "Login Details" copy, sent
	 * from the `wordpress@` system address, often spam-flagged) with
	 * `GuestAccountWelcomeEmail` — same one-time password-setup link,
	 * but studio-branded layout, editable via the Templates accordion
	 * (rule 104), routed through the plugin's own sender configuration.
	 *
	 * Gift-context flows (`$is_gift=true`) are NOT handled here. Gift
	 * recipient welcomes are queued by `mark_gift_welcome_pending()` and
	 * flushed post-payment-settle via `flush_pending_welcome()` (rule
	 * 86), so the recipient gets one cohesive "you've been gifted X"
	 * email instead of two overlapping ones.
	 *
	 * `$context` is intentionally NOT used to gate the send. Pre-0.7.81
	 * the listener gated on `'booking' === $context`, which meant guests
	 * purchasing a package fell through with no welcome at all — caught
	 * during v0.7.80 smoke testing.
	 *
	 * @param int    $user_id  Newly created WP user ID.
	 * @param string $email    User email address.
	 * @param string $name     User display name (unused here — resolved
	 *                         from get_userdata inside the email class).
	 * @param string $context  'booking' or 'package' (unused here, see above).
	 * @param bool   $is_gift  True only for for-someone purchase / booking flows.
	 */
	/**
	 * Fires on `gather_grove_invoice_paid` — sends the payer their receipt.
	 *
	 * ⚠️ `gg_invoice_client_id` holds a **WP user id**, not a `gg_clients.id`
	 * (rule 35 does not apply to this meta — the same gotcha that bit
	 * INV-2026-0001 and INV-2026-0002 at creation time). Resolve the address
	 * from `get_userdata()`, not from the clients table.
	 *
	 * Silent when there is no address to send to: a studio-recorded invoice
	 * for a walk-in with no account is legitimate, and a receipt with nowhere
	 * to go is not an error worth surfacing to the payer's absent inbox.
	 */
	public function on_invoice_paid( int $invoice_id ): void {
		$invoice = Invoice::find( $invoice_id );
		if ( null === $invoice ) {
			return;
		}

		// A booked space rental's own "you're booked" email is its receipt
		// (rule 232 — one email, rule 157).
		

		$user_id = (int) $invoice->gg_invoice_client_id;
		$user    = $user_id > 0 ? get_userdata( $user_id ) : null;
		if ( ! $user || '' === (string) $user->user_email ) {
			Logger::info( 'Invoice receipt skipped: no payer email on file', [ 'invoice_id' => $invoice_id ] );
			return;
		}

		$paid_on = '';
		if ( ! empty( $invoice->gg_invoice_paid_at ) ) {
			try {
				$local   = DateTimeHelper::to_local(
					DateTimeHelper::from_db( (string) $invoice->gg_invoice_paid_at ),
					DateTimeHelper::get_site_timezone()
				);
				$paid_on = DateTimeHelper::wp_format( $local, (string) get_option( 'date_format', 'F j, Y' ) );
			} catch ( \Throwable $e ) {
				// A receipt without a date is still a receipt.
				$paid_on = '';
			}
		}

		// An invoice's post_title defaults to its own number, so passing the
		// title through blindly prints the number twice in the receipt. Only
		// send a description when the studio actually wrote one.
		$number      = (string) $invoice->gg_invoice_number;
		$title       = (string) get_the_title( $invoice_id );
		$description = ( trim( $title ) === trim( $number ) ) ? '' : $title;

		( new InvoiceReceiptEmail(
			(string) $user->user_email,
			(string) ( $user->display_name ?: $user->user_email ),
			$number,
			(float) $invoice->gg_invoice_amount,
			(string) SettingsManager::get( 'general.currency', 'USD' ),
			$description,
			$paid_on,
			$user_id
		) )->send();

		Logger::info( 'Invoice receipt sent', [
			'invoice_id' => $invoice_id,
			'number'     => $invoice->gg_invoice_number,
			'user_id'    => $user_id,
		] );
	}

	public function on_client_created_send_welcome(
		int $user_id,
		string $email,
		string $name,
		string $context,
		bool $is_gift = false
	): void {
		// Gift recipients are handled by mark_gift_welcome_pending +
		// flush_pending_welcome — skip here to avoid two welcomes.
		if ( $is_gift ) {
			return;
		}

		// A flow that sends its own account email says so here — a guest's
		// confirmed free course claim (rule 186): the confirmation email WAS
		// the welcome, and the landing page offers the set-password link, so
		// the buyer gets one email in all.
		if ( ! apply_filters( 'gather_grove_booking_send_guest_welcome', true, $user_id, $context ) ) {
			return;
		}

		// Only send to genuinely new users — the action only fires from
		// get_or_create_client_by_email's create branch, but a 60-second
		// safety guard against any future caller that might re-fire the
		// action for an existing user.
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}

		$registered_ts = strtotime( $user->user_registered );
		$is_new        = ( time() - $registered_ts ) < 60;

		if ( ! $is_new ) {
			return;
		}

		( new GuestAccountWelcomeEmail( $user_id ) )->send();

		Logger::info( 'NotificationService: guest account welcome email sent', [
			'user_id' => $user_id,
			'email'   => $email,
			'context' => $context,
		] );
	}

	// -------------------------------------------------------------------------
	// Hook callbacks
	// -------------------------------------------------------------------------

	/**
	 * Fires on gather_grove_booking_payment_confirmed.
	 *
	 * Sends the client-facing booking confirmation email once payment has
	 * actually settled. For settled-at-insert bookings (free/comp/paid/
	 * package), this fires immediately after BookingService commits. For
	 * pending Stripe drop-in bookings, this fires later from the webhook
	 * on payment_intent.succeeded or from BookingsController when the
	 * client supplied a pre-confirmed payment_intent_id.
	 *
	 * @param int    $booking_id     Row ID in gg_bookings.
	 * @param int    $session_id     Row ID in gg_sessions.
	 * @param int    $client_id      gg_clients.id, or 0 for guests.
	 * @param string $payment_status Settled status value ('paid', 'completed', 'free', 'comp').
	 */
	public function on_booking_payment_confirmed(
		int $booking_id,
		int $session_id,
		?int $client_id,
		string $payment_status = ''
	): void {
		// Rule 53: admin manual bookings may set 'gg_suppress_confirm_{booking_id}'
		// to opt out of the client-facing confirmation email. The suppressor is
		// installed at priority 1 on gather_grove_booking_confirmed (which fires
		// BEFORE gather_grove_booking_payment_confirmed from BookingService),
		// so the transient is always present by the time we read it here.
		$suppress_key = 'gather_grove_suppress_confirm_' . $booking_id;
		if ( get_transient( $suppress_key ) ) {
			delete_transient( $suppress_key );
			return;
		}
		// Appointments arc Stage 3.E (rule 127): service-bound sessions
		// route to AppointmentConfirmedEmail (uses ggrove_service post for the
		// title + surfaces the deposit / balance-due split). Class
		// bookings continue to use BookingConfirmedEmail unchanged.
		global $wpdb;
		$service_id_for_session = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT service_id FROM %i WHERE id = %d",
				DbTables::sessions(),
				$session_id
			)
		);

		if ( $service_id_for_session > 0 ) {
			( new AppointmentConfirmedEmail( $booking_id ) )->send();
		} else {
			( new BookingConfirmedEmail( $booking_id ) )->send();
		}

		// Purchaser copy for a booking made for someone else. The booking/
		// appointment path stamps gather_grove_gift_purchaser_{id} with the BUYER's
		// (payer's) contact at creation — a gift (for_someone) OR a household
		// parent booking a dependent. The booked person was just emailed their
		// confirmation above; now send the buyer their own copy so they know it
		// went through. One-shot: delete the marker after handling. Routes to the
		// appointment-flavoured copy for service-bound sessions, the class copy
		// otherwise.
		$gift_key   = 'gather_grove_gift_purchaser_' . $booking_id;
		$gift_buyer = get_transient( $gift_key );
		if ( is_array( $gift_buyer ) && ! empty( $gift_buyer['email'] ) ) {
			delete_transient( $gift_key );
			$buyer_email = sanitize_email( (string) $gift_buyer['email'] );
			$buyer_name  = sanitize_text_field( (string) ( $gift_buyer['name'] ?? '' ) );
			if ( is_email( $buyer_email ) ) {
				if ( $service_id_for_session > 0 ) {
					( new AppointmentConfirmedEmail( $booking_id, $buyer_email, $buyer_name ) )->send();
				} else {
					( new BookingConfirmedEmail( $booking_id, $buyer_email, $buyer_name ) )->send();
				}
			}
		}

		// For-someone bookings: if the recipient has a pending gift-welcome
		// email queued from account creation, flush it now that the payment
		// has settled. Self-bookings have no meta set so this is a no-op.
		if ( null !== $client_id && $client_id > 0 ) {
			$user_id = $this->user_id_from_client_id( $client_id );
			if ( $user_id > 0 ) {
				$this->flush_pending_welcome( $user_id );
			}
		}
	}

	/**
	 * Fires on gather_grove_booking_cancelled.
	 *
	 * Honours a 'gg_suppress_cancel_{booking_id}' transient for code paths
	 * that cancel silently (e.g. BookingCleanupJob sweeping stuck pending
	 * bookings whose charge never completed — the customer already saw the
	 * decline inline and a follow-up cancellation email would be noise).
	 *
	 * @param int    $booking_id  Row ID in gg_bookings.
	 * @param string $reason      Human-readable cancellation reason.
	 */
	public function on_booking_cancelled( int $booking_id, string $reason ): void {
		$suppress_key = 'gather_grove_suppress_cancel_' . $booking_id;
		if ( get_transient( $suppress_key ) ) {
			delete_transient( $suppress_key );
			return;
		}
		( new BookingCancelledEmail( $booking_id, $reason ) )->send();
	}

	/**
	 * Fires on gather_grove_booking_late_cancelled (rule 156 + 187).
	 *
	 * One email per late cancel saying what happened to the money (the
	 * terms' fee, a staff full refund, nothing). Seats cascaded with a
	 * parent fire the same action under the suppress transient — the
	 * parent's email covers them — and so does an admin removal with
	 * "email the client" unticked.
	 */
	public function on_booking_late_cancelled( int $booking_id, string $reason = '' ): void {
		$suppress_key = 'gather_grove_suppress_cancel_' . $booking_id;
		if ( get_transient( $suppress_key ) ) {
			delete_transient( $suppress_key );
			return;
		}
		AccountNotice::late_cancelled( $booking_id, BookingService::late_outcome( $booking_id ) );
	}

	/**
	 * Fires on gather_grove_booking_refunded_via_webhook — a refund made in
	 * the Stripe dashboard (rule 187). Refunds Booking makes itself are
	 * already on the ledger, so the webhook writes nothing new ($written 0)
	 * and no second email goes out.
	 */
	public function on_booking_refunded_via_webhook( int $booking_id, float $written = 0.0 ): void {
		if ( $written <= 0 ) {
			return;
		}
		$ctx = AccountNotice::booking_context( $booking_id );
		if ( null === $ctx ) {
			return;
		}
		AccountNotice::refund_issued(
			$ctx['client_id'],
			[
				'for'          => trim( $ctx['class_name'] . ' — ' . $ctx['date'], ' —' ),
				'card'         => $written,
				'related_type' => 'booking',
				'related_id'   => $booking_id,
				'class_id'     => $ctx['class_id'],
				'to_email'     => $ctx['guest_email'],
			]
		);
	}

	/**
	 * Fires on gather_grove_booking_pending_approval (rule 125).
	 *
	 * Sends the approve/reject request email to the session's primary
	 * instructor + every user holding `gg_manage_bookings` capability.
	 * One email per recipient, dedup'd by lowercased address. Failures
	 * to resolve an instructor email are logged but don't block the
	 * admin notifications.
	 *
	 * @param int $booking_id     Row ID in gg_bookings.
	 * @param int $session_id     Row ID in gg_sessions.
	 * @param int $client_id      gg_clients.id (0 for guests).
	 * @param int $class_id       Parent class post ID — passed through so
	 *                            recipient resolution doesn't need a
	 *                            re-query.
	 */
	public function on_booking_pending_approval(
		int $booking_id,
		int $session_id,
		int $client_id,
		int $class_id
	): void {
		$recipients = $this->resolve_class_approval_recipients( $class_id );

		if ( empty( $recipients ) ) {
			Logger::warning( 'BookingApprovalRequestEmail: no recipients resolved.', [
				'booking_id' => $booking_id,
				'class_id'   => $class_id,
			] );
			return;
		}

		foreach ( $recipients as $r ) {
			( new BookingApprovalRequestEmail( $booking_id, $r['email'], $r['name'] ) )->send();
		}
	}

	/**
	 * Fires on gather_grove_booking_rejected (rule 125).
	 *
	 * Sends the client a decline-and-refund-status notice. The standard
	 * BookingCancelledEmail is suppressed via the transient installed by
	 * ApprovalService::reject() so the client never receives both.
	 *
	 * @param int    $booking_id    Row ID in gg_bookings.
	 * @param int    $session_id    Row ID in gg_sessions.
	 * @param int    $client_id     gg_clients.id (0 for guests).
	 * @param string $reason        Optional studio-supplied reason.
	 * @param bool   $refund_issued True when a Stripe refund completed.
	 */
	public function on_booking_rejected(
		int $booking_id,
		int $session_id,
		int $client_id,
		string $reason,
		bool $refund_issued
	): void {
		( new BookingRejectedEmail( $booking_id, $reason, $refund_issued ) )->send();
	}

	/**
	 * Recipient resolution shared by the booking + enrollment approval
	 * requests: class instructor first (the most directly-affected party),
	 * then studio staff. Dedup by lowercased email so a single admin who is
	 * also linked to the instructor record only gets one copy.
	 *
	 * Instructor resolves via the same lookup pattern
	 * InstructorBookingNotificationEmail uses (gg_instructor_email meta
	 * first, then linked WP user). Staff = the configured shared inbox(es),
	 * or every user with gg_manage_bookings when no override is set.
	 *
	 * @return array<string, array{email:string, name:string}> Keyed by lowercased email.
	 */
	private function resolve_class_approval_recipients( int $class_id ): array {
		$recipients = [];

		$instructor_post_id = (int) get_post_meta( $class_id, 'gg_class_instructor_id', true );
		if ( $instructor_post_id > 0 ) {
			$instr_email = (string) get_post_meta( $instructor_post_id, 'gg_instructor_email', true );
			$instr_name  = (string) get_the_title( $instructor_post_id );
			if ( '' === $instr_email ) {
				$linked_user_id = (int) get_post_meta( $instructor_post_id, 'gg_instructor_user_id', true );
				if ( $linked_user_id > 0 ) {
					$u = get_user_by( 'id', $linked_user_id );
					if ( $u ) {
						$instr_email = (string) $u->user_email;
						if ( '' === $instr_name ) {
							$instr_name = (string) $u->display_name;
						}
					}
				}
			}
			if ( '' !== $instr_email ) {
				$recipients[ strtolower( $instr_email ) ] = [
					'email' => $instr_email,
					'name'  => $instr_name,
				];
			}
		}

		foreach ( self::resolve_staff_recipients() as $email => $r ) {
			if ( ! isset( $recipients[ $email ] ) ) {
				$recipients[ $email ] = $r;
			}
		}

		return $recipients;
	}

	/**
	 * Fires on gather_grove_guest_seat_created (Me + Guests). Sends the
	 * guest their seat notice IF the buyer supplied an email for them —
	 * deliberately no payer fallback (the buyer gets their own
	 * confirmation) and no message for email-less guests.
	 */
	public function on_guest_seat_created( int $booking_id, int $guest_client_id, int $parent_booking_id, int $session_id ): void {
		$email = new GuestSeatEmail( $booking_id );
		if ( ! is_email( $email->get_recipient() ) ) {
			return;
		}
		$email->send();
	}

	/**
	 * Fires on gather_grove_booking_seats_added (rule 182). One "seats added"
	 * confirmation to the person who added them, listing every new seat and
	 * how it was paid — one purchase, one email (rule 157).
	 *
	 * @param int   $booking_id       The booking that grew.
	 * @param int[] $seat_booking_ids The new seat rows.
	 */
	public function on_seats_added( int $booking_id, array $seat_booking_ids, int $session_id, int $actor_client_id ): void {
		// Staff who unticked "email the client", or the orphaned-charge job
		// (which sends its own one email) — AddSeats::SUPPRESS_EMAIL_PREFIX.
		if ( get_transient( AddSeats::SUPPRESS_EMAIL_PREFIX . $booking_id ) ) {
			return;
		}
		$email = new \GatherGrove\Booking\Notifications\SeatsAddedEmail( $booking_id, $seat_booking_ids, $actor_client_id );
		if ( ! is_email( $email->get_recipient() ) ) {
			return;
		}
		$email->send();
	}

	/**
	 * Fires on gather_grove_booking_seats_added (rule 182). ONE email per
	 * instructor teaching the session, listing every seat the add brought —
	 * one purchase, one email (rule 157). Cadence is honoured exactly as the
	 * per-booking handler does: only `immediate` instructors are mailed here;
	 * daily / weekly instructors get every seat row through
	 * InstructorDigestDispatcher; `off` gets nothing.
	 *
	 * @param int   $booking_id       The booking that grew.
	 * @param int[] $seat_booking_ids The new seat rows.
	 */
	public function on_seats_added_instructor( int $booking_id, array $seat_booking_ids, int $session_id, int $actor_client_id ): void {
		if ( [] === $seat_booking_ids || $session_id <= 0 ) {
			return;
		}
		foreach ( \GatherGrove\Booking\Services\SessionInstructors::for_session( $session_id ) as $instructor_id ) {
			$instructor_id = (int) $instructor_id;
			if ( $instructor_id <= 0 ) {
				continue;
			}
			$cadence = get_post_meta( $instructor_id, 'gg_instructor_notification_cadence', true ) ?: 'immediate';
			if ( 'immediate' !== $cadence ) {
				continue;
			}
			$email = new \GatherGrove\Booking\Notifications\InstructorSeatsAddedEmail( $booking_id, array_map( 'intval', $seat_booking_ids ), $instructor_id );
			if ( is_email( $email->get_recipient() ) ) {
				$email->send();
			}
		}
	}

	/**
	 * Resolves the studio-staff recipients for approval/request notifications.
	 *
	 * When the `notifications.staff_notification_emails` setting holds one or
	 * more addresses, those are used (a shared front-desk inbox, say) — name is
	 * left blank since these aren't necessarily WP users. Otherwise it falls
	 * back to the default fan-out: every user holding the `gg_manage_bookings`
	 * capability (admins + managers). Keyed + deduped by lowercased email so
	 * callers can merge in other parties (e.g. the class instructor) without
	 * double-sending.
	 *
	 * Public static since the grace-window work (pwyw spec §7a): the in-app
	 * notifier and the grace automation senders address the same staff group,
	 * and two resolvers would eventually disagree.
	 *
	 * @return array<string, array{email:string,name:string}> Keyed by lowercased email.
	 */
	public static function resolve_staff_recipients(): array {
		$recipients = [];

		$configured = (string) SettingsManager::get( 'notifications.staff_notification_emails', '' );
		if ( '' !== trim( $configured ) ) {
			foreach ( array_map( 'trim', explode( ',', $configured ) ) as $addr ) {
				$email = sanitize_email( $addr );
				if ( '' === $email || ! is_email( $email ) ) {
					continue;
				}
				$key = strtolower( $email );
				if ( ! isset( $recipients[ $key ] ) ) {
					$recipients[ $key ] = [ 'email' => $email, 'name' => '' ];
				}
			}
			// Only honour the override when it yields at least one valid address;
			// otherwise fall through to the cap-based default so a typo can't
			// silence staff notifications entirely.
			if ( ! empty( $recipients ) ) {
				return $recipients;
			}
		}

		$admin_users = get_users( [
			'capability__in' => [ 'gg_manage_bookings' ],
			'fields'         => [ 'ID', 'user_email', 'display_name' ],
		] );
		foreach ( $admin_users as $u ) {
			$email = strtolower( (string) $u->user_email );
			if ( '' === $email || isset( $recipients[ $email ] ) ) {
				continue;
			}
			$recipients[ $email ] = [
				'email' => (string) $u->user_email,
				'name'  => (string) ( $u->display_name ?? '' ),
			];
		}

		return $recipients;
	}

	/**
	 * Fires on gather_grove_waitlist_joined.
	 *
	 * Sent immediately after a successful insert into gg_waitlist (the action
	 * is not fired on duplicate-join attempts, so a re-join does not produce
	 * a duplicate email).
	 *
	 * @param int      $waitlist_id Row ID in gg_waitlist.
	 * @param int      $session_id  Row ID in gg_sessions.
	 * @param int|null $client_id   gg_clients.id, or null for guests.
	 */
	public function on_waitlist_joined( int $waitlist_id, int $session_id, ?int $client_id ): void {
		( new WaitlistJoinedEmail( $waitlist_id ) )->send();
	}

	/**
	 * Fires on gather_grove_waitlist_promoted.
	 *
	 * @param int $waitlist_id  Row ID in gg_waitlist.
	 */
	public function on_waitlist_promoted( int $waitlist_id ): void {
		( new WaitlistNotifiedEmail( $waitlist_id ) )->send();
	}

	/**
	 * Fires on gather_grove_session_cancelled — only for a hook fired WITHOUT
	 * SessionService::cancel_session() (rule 172).
	 *
	 * cancel_session() mails clients, instructors and the waitlist itself,
	 * after the refunds, and passes its result as the third argument — so a
	 * result here means the mail is already done (or deliberately suppressed).
	 * For a bare hook, SessionService's priority-5 fallback has already
	 * retired and refunded the bookings; mail its outcomes the same way.
	 *
	 * @param int        $session_id Row ID in gg_sessions.
	 * @param string     $reason     The canceller's reason ('' when none).
	 * @param array|null $result     cancel_session()'s result, when it fired the hook.
	 */
	public function on_session_cancelled( int $session_id, $reason = '', $result = null ): void {
		if ( is_array( $result ) ) {
			return;
		}

		$suppress_key = SessionCancelNotifier::SUPPRESS_PREFIX . $session_id;
		if ( get_transient( $suppress_key ) ) {
			delete_transient( $suppress_key );
			return;
		}

		$fallback = SessionService::fallback_result( $session_id );
		if ( null === $fallback ) {
			// Nothing retired (SessionService not booted): the old behaviour —
			// every confirmed booking, with the reason, no money line.
			( new SessionCancelledEmail( $session_id, (string) $reason ) )->send();
			return;
		}

		$fallback['reason'] = (string) $reason;
		SessionCancelNotifier::notify_clients( $fallback );
		SessionCancelNotifier::notify_instructors( [ $fallback ], (string) $reason, (int) get_current_user_id() );
		SessionCancelNotifier::notify_waitlist( [ $fallback ], (string) $reason );
	}

	// -------------------------------------------------------------------------
	// Instructor booking notification (immediate cadence)
	// -------------------------------------------------------------------------

	/**
	 * Sends an immediate booking notification to the instructor if their
	 * cadence preference is 'immediate'.
	 *
	 * Fires on gather_grove_booking_payment_confirmed at priority 20 — we
	 * only ping the instructor once the payment has settled, so a Stripe
	 * decline that later gets cleaned up by BookingCleanupJob never reaches
	 * the instructor as a phantom booking.
	 *
	 * @param int $booking_id Row ID in gg_bookings.
	 * @param int $session_id Row ID in gg_sessions.
	 * @param int $client_id  gg_clients.id, or 0 for guests.
	 */
	public function handle_instructor_notification( int $booking_id, int $session_id, ?int $client_id ): void {
		// Rule 157: a course enrollment's child bookings are silenced here and
		// answered by ONE InstructorEnrollmentEmail covering the whole run,
		// sent by EnrollmentNotifier after the fan-out. Without this the
		// instructor of an eight-week course was pinged eight times, seconds
		// apart, for a single student joining. Separate key from the client-
		// facing suppressor (rule 53) — a silent comp still tells the
		// instructor a seat was filled.
		$suppress_key = EnrollmentNotifier::SUPPRESS_INSTRUCTOR_PREFIX . $booking_id;
		if ( get_transient( $suppress_key ) ) {
			delete_transient( $suppress_key );
			return;
		}

		// Team Teaching: notify everyone actively teaching the session — the
		// active lead (the substitute when subbed out, rule 51) plus every
		// co-instructor — each honoring their OWN cadence. SessionInstructors::
		// for_session() returns [active-lead, …co]; a subbed-out lead is not in
		// the set (they're not teaching this one).
		$team = \GatherGrove\Booking\Services\SessionInstructors::for_session( $session_id );

		if ( empty( $team ) ) {
			return;
		}

		foreach ( $team as $instructor_id ) {
			$instructor_id = (int) $instructor_id;
			if ( $instructor_id <= 0 ) {
				continue;
			}

			$cadence = get_post_meta( $instructor_id, 'gg_instructor_notification_cadence', true ) ?: 'immediate';
			if ( 'immediate' !== $cadence ) {
				continue;
			}

			$email = new InstructorBookingEmail( $booking_id, $session_id, $instructor_id );
			$email->send();

			Logger::info(
				'Instructor booking notification sent (immediate).',
				[
					'booking_id'    => $booking_id,
					'session_id'    => $session_id,
					'instructor_id' => $instructor_id,
				]
			);
		}
	}

	/**
	 * An appointment moved (AppointmentReschedule): the client gets the
	 * "rescheduled" email with the new time and fresh calendar links. A
	 * reminder already sent for the old time is relabelled `reminder_moved`
	 * (kept in the log, no longer the dedupe key) so the new time is reminded.
	 */
	public function on_appointment_rescheduled( $booking_id ): void {
		global $wpdb;
		$wpdb->update(
			DbTables::notifications_log(),
			[ 'notification_type' => 'reminder_moved' ],
			[ 'related_id' => (int) $booking_id, 'related_type' => 'booking', 'notification_type' => 'reminder' ],
			[ '%s' ],
			[ '%d', '%s', '%s' ]
		);

		AppointmentConfirmedEmail::rescheduled( (int) $booking_id )->send();
	}

	// -------------------------------------------------------------------------
	// Reminder dispatcher — called by gather_grove_send_reminders cron hook
	// -------------------------------------------------------------------------

	/**
	 * The reminder window, in hours ahead, around the studio's "send the
	 * reminder N hours before" setting (`notifications.reminder_hours_before`).
	 *
	 * The cron is twice-daily (12 h apart), so the band MUST be at least 12 h
	 * wide or a slice of sessions falls between two runs: 20–28 h left a
	 * 4-hour hole every cycle and a third of classes were never reminded.
	 * REMINDER_WINDOW_LEAD_HOURS + REMINDER_WINDOW_TRAIL_HOURS = 14 h, the
	 * cron period plus a 2 h drift cushion; the NOT EXISTS dedupe keeps the
	 * overlap from producing a second email. At the default 24 the band is
	 * 20–34 h, as it was before the setting was read.
	 *
	 * Below the band, down to REMINDER_FLOOR_HOURS, the query also picks up
	 * bookings that never got a reminder because they were made after their
	 * band had passed — an appointment booked the evening before — as long as
	 * the booking is older than REMINDER_MIN_AGE_HOURS (its confirmation email
	 * has only just gone out).
	 */
	public const REMINDER_WINDOW_LEAD_HOURS  = 4;
	public const REMINDER_WINDOW_TRAIL_HOURS = 10;
	public const REMINDER_FLOOR_HOURS        = 1;
	public const REMINDER_MIN_AGE_HOURS      = 2;

	/**
	 * The studio's reminder lead time in hours (default 24, at least 1).
	 */
	public static function reminder_hours_before(): int {
		return max( 1, (int) SettingsManager::get( 'notifications.reminder_hours_before', 24 ) );
	}

	/**
	 * The [lower, upper] hours-ahead band the reminder query sends inside.
	 *
	 * @return array{0:int, 1:int}
	 */
	public static function reminder_window( int $hours_before ): array {
		$hours_before = max( 1, $hours_before );
		return [
			max( self::REMINDER_FLOOR_HOURS, $hours_before - self::REMINDER_WINDOW_LEAD_HOURS ),
			$hours_before + self::REMINDER_WINDOW_TRAIL_HOURS,
		];
	}

	/**
	 * Sends the reminder email for every booking reminder_due_booking_ids()
	 * returns: sessions starting inside reminder_window(), plus late bookings
	 * between REMINDER_FLOOR_HOURS and the band (see the constants).
	 *
	 * A NOT EXISTS sub-query against gg_notifications_log prevents double-sends:
	 * once a 'reminder' row with status = 'sent' exists for a booking_id,
	 * that booking is excluded from future runs.
	 *
	 * @return void
	 */
	public function send_upcoming_reminders(): void {
		$booking_ids = self::reminder_due_booking_ids();

		if ( empty( $booking_ids ) ) {
			return;
		}

		Logger::info(
			'NotificationService: dispatching reminder emails.',
			[ 'count' => count( $booking_ids ) ]
		);

		foreach ( $booking_ids as $booking_id ) {
			( new BookingReminderEmail( $booking_id ) )->send();
		}
	}

	/**
	 * The bookings send_upcoming_reminders() would remind right now.
	 *
	 * @return list<int>
	 */
	public static function reminder_due_booking_ids(): array {
		global $wpdb;

		[ $from_hours, $to_hours ] = self::reminder_window( self::reminder_hours_before() );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$bookings = $wpdb->get_results( $wpdb->prepare(
			"SELECT b.id
			 FROM %i b
			 JOIN %i  s  ON s.id = b.session_id
			 WHERE b.status    = 'confirmed'
			   AND s.status    = 'scheduled'
			   AND s.start_datetime < DATE_ADD( UTC_TIMESTAMP(), INTERVAL %d HOUR )
			   AND (
			       s.start_datetime > DATE_ADD( UTC_TIMESTAMP(), INTERVAL %d HOUR )
			       OR (
			           s.start_datetime > DATE_ADD( UTC_TIMESTAMP(), INTERVAL %d HOUR )
			           AND b.created_at < DATE_SUB( UTC_TIMESTAMP(), INTERVAL %d HOUR )
			       )
			   )
			   AND NOT EXISTS (
			       SELECT 1
			       FROM %i nl
			       WHERE nl.related_id         = b.id
			         AND nl.related_type        = 'booking'
			         AND nl.notification_type   = 'reminder'
			         AND nl.status              IN ( 'sent', 'skipped' )
			   )", DbTables::bookings(), DbTables::sessions(), $to_hours, $from_hours, self::REMINDER_FLOOR_HOURS, self::REMINDER_MIN_AGE_HOURS, DbTables::notifications_log() ));

		return array_map( static fn( object $row ): int => (int) $row->id, (array) $bookings );
	}

	// -------------------------------------------------------------------------
	// Membership lifecycle emails
	// -------------------------------------------------------------------------

	/**
	 * Sends a membership cancellation email to the client.
	 *
	 * @param int $client_package_id Row ID in gg_client_packages.
	 * @param int $user_id           WP user ID.
	 */
	public function send_membership_cancelled( int $client_package_id, int $user_id ): void {
		// Rule 187: the branded account notice (listed in Pulse → Messages as
		// `membership_cancelled`), no longer a bare plain-text wp_mail.
		if ( AccountNotice::membership_cancelled( $client_package_id, $user_id ) ) {
			Logger::info( 'Membership cancellation email sent', [
				'user_id'           => $user_id,
				'client_package_id' => $client_package_id,
			] );
		}
	}

	/**
	 * Fires on gather_grove_membership_checkout_expired — a membership whose
	 * first payment never confirmed was expired by Stripe and lapsed by the
	 * reconciliation sweep. Nobody was charged.
	 *
	 * The email goes to the BUYER: on a gifted membership that's the purchaser
	 * recovered from the txn meta (the recipient never received a welcome —
	 * gift notifications only fire post-payment — so a cancellation-style
	 * email to them would be the first they hear of any of it); on a self
	 * purchase the buyer is the member.
	 *
	 * @param int $client_package_id Row ID in gg_client_packages.
	 * @param int $member_user_id    WP user id of the membership holder.
	 */
	public function send_membership_checkout_expired( int $client_package_id, int $member_user_id ): void {
		// Without the package service there is no purchase record to read a
		// gift buyer from, so the member is treated as the buyer.
		$txn = null;
		
		$buyer_user_id  = (int) ( $txn->meta['gift_purchaser_user_id'] ?? 0 );
		if ( $buyer_user_id <= 0 ) {
			$buyer_user_id = $member_user_id;
		}

		$buyer = get_user_by( 'id', $buyer_user_id );
		if ( ! $buyer ) {
			return;
		}

		global $wpdb;
		$package_name = (string) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT p.post_title
				 FROM %i cp
				 INNER JOIN {$wpdb->posts} p ON cp.package_id = p.ID
				 WHERE cp.id = %d",
				DbTables::client_packages(),
				$client_package_id
			)
		);
		if ( '' === $package_name ) {
			return;
		}

		// A failed first payment tells the buyer to try again (1.266.1). One
		// who did, with a fresh checkout, now holds a live membership of the
		// same package: the abandoned first attempt expiring is no news to
		// them, and "didn't complete" would read as if the new one failed.
		$retried = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*)
				 FROM %i cp
				 INNER JOIN %i old ON old.client_id = cp.client_id AND old.package_id = cp.package_id
				 WHERE old.id = %d
				   AND cp.id <> old.id
				   AND cp.status IN ( 'active', 'pending' )",
				DbTables::client_packages(),
				DbTables::client_packages(),
				$client_package_id
			)
		);
		if ( $retried > 0 ) {
			Logger::info( 'Membership checkout-expired email skipped — the buyer has since checked out again', [
				'client_package_id' => $client_package_id,
			] );
			return;
		}

		$subject = sprintf(
			/* translators: %s: membership name */
			__( 'Your %s purchase didn\'t complete — you were not charged', 'gather-grove-booking' ),
			$package_name
		);

		$body = sprintf(
			/* translators: 1: buyer name, 2: membership name */
			__( "Hi %1\$s,\n\nIt looks like your recent %2\$s purchase didn't finish — the card confirmation step never completed, so no payment was taken and the membership was not started.\n\nYou have not been charged.\n\nIf you'd still like the membership, simply complete the purchase again. If you keep running into trouble, reply to this email and we'll get you sorted out.\n\nThank you.", 'gather-grove-booking' ),
			$buyer->display_name,
			$package_name
		);

		if ( DemoMode::should_block_gg_mail( [ 'to' => $buyer->user_email, 'subject' => $subject ] ) ) {
			return;
		}

		MailThrottle::dispatch(
			[
				'to'      => $buyer->user_email,
				'subject' => $subject,
				'message' => nl2br( esc_html( $body ) ),
				'headers' => [ 'Content-Type: text/html; charset=UTF-8' ],
			],
			[
				'notification_type' => 'membership_checkout_expired',
				'related_id'        => $client_package_id,
				'related_type'      => 'client_package',
				'recipient_user_id' => $buyer_user_id,
			]
		);

		Logger::info( 'Membership checkout-expired email sent', [
			'buyer_user_id'     => $buyer_user_id,
			'client_package_id' => $client_package_id,
		] );
	}

	/**
	 * Fires on gather_grove_membership_signup_payment_failed — the FIRST
	 * payment of a membership checkout failed (WebhookController, 1.266.1).
	 * The membership never started, nobody was charged, and Stripe does not
	 * retry a checkout's first invoice: it expires the subscription after
	 * about 23 hours. So the buyer is asked to try again (the invoice's own
	 * payment page when Stripe gave one, else the packages page), and staff
	 * hear that this is a signup that didn't go through, not a lapse.
	 *
	 * @param int    $client_package_id Row ID in gg_client_packages.
	 * @param int    $member_user_id    WP user ID (billing contact).
	 * @param string $retry_url         Stripe hosted invoice URL ('' if none).
	 */
	public function send_membership_signup_payment_failed( int $client_package_id, int $member_user_id, string $retry_url = '' ): void {
		// A gift is paid by its giver: they are the one who has to try again.
		$txn = null;
		
		$buyer_user_id = (int) ( $txn->meta['gift_purchaser_user_id'] ?? 0 );
		if ( $buyer_user_id <= 0 ) {
			$buyer_user_id = $member_user_id;
		}

		global $wpdb;
		$package_name = (string) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT p.post_title
				 FROM %i cp
				 INNER JOIN {$wpdb->posts} p ON cp.package_id = p.ID
				 WHERE cp.id = %d",
				DbTables::client_packages(),
				$client_package_id
			)
		);

		$retry_url = esc_url_raw( $retry_url );
		if ( '' === $retry_url ) {
			$page_id   = (int) SettingsManager::get( 'general.packages_page_id', 0 );
			$page_url  = $page_id > 0 ? get_permalink( $page_id ) : false;
			$retry_url = $page_url ? (string) $page_url : home_url( '/' );
		}

		$buyer = get_user_by( 'id', $buyer_user_id );
		if ( $buyer ) {
			$subject = sprintf(
				/* translators: %s: membership name */
				__( 'Your %s payment didn\'t go through', 'gather-grove-booking' ),
				$package_name
			);

			$body = sprintf(
				/* translators: 1: buyer name, 2: membership name, 3: link to try the payment again */
				__( "Hi %1\$s,\n\nThe payment for your %2\$s membership didn't go through, so the membership hasn't started and you have not been charged.\n\nThis is usually something on the bank's or card's side. You can try again, with the same card or a different one, here:\n%3\$s\n\nThis checkout stays open for about 23 hours. If you keep running into trouble, reply to this email and we'll get you sorted out.\n\nThank you.", 'gather-grove-booking' ),
				$buyer->display_name,
				$package_name,
				$retry_url
			);

			if ( ! DemoMode::should_block_gg_mail( [ 'to' => $buyer->user_email, 'subject' => $subject ] ) ) {
				// The plain-text body, escaped, with the retry link made clickable.
				$message = str_replace(
					esc_html( $retry_url ),
					'<a href="' . esc_url( $retry_url ) . '">' . esc_html( $retry_url ) . '</a>',
					nl2br( esc_html( $body ) )
				);

				MailThrottle::dispatch(
					[
						'to'      => $buyer->user_email,
						'subject' => $subject,
						'message' => $message,
						'headers' => [ 'Content-Type: text/html; charset=UTF-8' ],
					],
					[
						'notification_type' => 'membership_signup_payment_failed',
						'related_id'        => $client_package_id,
						'related_type'      => 'client_package',
						'recipient_user_id' => $buyer_user_id,
					]
				);

				Logger::info( 'Membership signup-payment-failed email sent', [
					'buyer_user_id'     => $buyer_user_id,
					'client_package_id' => $client_package_id,
				] );
			}
		}

		$member = get_user_by( 'id', $member_user_id );
		$this->send_staff_membership_notice(
			__( 'Membership signup payment failed', 'gather-grove-booking' ),
			sprintf(
				/* translators: 1: member name, 2: membership/package name */
				__( 'The first payment for %1$s\'s new %2$s membership failed at checkout, so the membership has not started and they have no booking access. This is a signup, not a renewal: Stripe won\'t retry this payment. The buyer has been emailed a link to try again; if it isn\'t paid, the checkout expires in about 23 hours and nothing is charged.', 'gather-grove-booking' ),
				$member ? $member->display_name : ( '#' . $client_package_id ),
				$package_name
			),
			'membership_signup_payment_failed_staff',
			$client_package_id
		);
	}

	/**
	 * Sends a payment failure notification to the client.
	 *
	 * @param int $client_package_id Row ID in gg_client_packages.
	 * @param int $user_id           WP user ID.
	 */
	public function send_membership_payment_failed( int $client_package_id, int $user_id ): void {
		$user = get_user_by( 'id', $user_id );
		if ( ! $user ) {
			return;
		}

		// Payment-plan rows share this dunning routing (1.63.0) — same
		// machinery, plan-accurate wording. Detected off the row itself so
		
		global $wpdb;
		$cp = $wpdb->get_row( $wpdb->prepare(
			'SELECT plan_status, grace_until, package_id FROM %i WHERE id = %d',
			DbTables::client_packages(),
			$client_package_id
		) );
		$plan_status = (string) ( $cp->plan_status ?? '' );
		$is_plan     = '' !== $plan_status && 'none' !== $plan_status;

		// Grace window (pwyw spec §7a). Copy discipline: a failed card is
		// nearly always a BANK problem, not a person problem — name the date
		// access runs to, never read as a debt notice.
		$grace_line  = '';
		$grace_human = self::format_grace_until( $cp->grace_until ?? null );
		if ( '' !== $grace_human ) {
			$grace_line = "\n\n" . sprintf(
				/* translators: %s: date the grace window ends */
				__( 'No rush and no interruption yet: your booking access continues as normal until %s while this gets sorted out. Card hiccups are almost always a bank-side thing.', 'gather-grove-booking' ),
				$grace_human
			);
		}

		if ( $is_plan ) {
			$subject = __( 'Action required: payment plan installment failed', 'gather-grove-booking' );

			$body = sprintf(
				/* translators: %s: user name */
				__( "Hi %s,\n\nWe were unable to process your latest payment plan installment. Please update your payment method so your plan (and your access) isn't interrupted.\n\nIf you have any questions, please contact us.\n\nThank you.", 'gather-grove-booking' ),
				$user->display_name
			) . $grace_line;
		} else {
			$subject = __( 'Action required: membership payment failed', 'gather-grove-booking' );

			$body = sprintf(
				/* translators: %s: user name */
				__( "Hi %s,\n\nWe were unable to process your membership payment. Please update your payment method to avoid interruption in your membership.\n\nIf you have any questions, please contact us.\n\nThank you.", 'gather-grove-booking' ),
				$user->display_name
			) . $grace_line;
		}

		if ( ! DemoMode::should_block_gg_mail( [ 'to' => $user->user_email, 'subject' => $subject ] ) ) {
			MailThrottle::dispatch(
				[
					'to'      => $user->user_email,
					'subject' => $subject,
					'message' => nl2br( esc_html( $body ) ),
					'headers' => [ 'Content-Type: text/html; charset=UTF-8' ],
				],
				[
					'notification_type' => 'membership_payment_failed',
					'related_id'        => $client_package_id,
					'related_type'      => 'client_package',
					'recipient_user_id' => $user_id,
				]
			);

			Logger::info( 'Membership payment failed email sent', [
				'user_id'            => $user_id,
				'client_package_id'  => $client_package_id,
			] );
		}

		// Both sides (spec §7a): staff hear about every dunning transition
		// too — a family should never be the one to tell the studio their
		// payment bounced.
		$package_name = $cp ? get_the_title( (int) $cp->package_id ) : '';
		$staff_body   = sprintf(
			/* translators: 1: member name, 2: membership/package name */
			__( "A membership payment failed for %1\$s (%2\$s).", 'gather-grove-booking' ),
			$user->display_name,
			$package_name
		);
		if ( '' !== $grace_human ) {
			$staff_body .= ' ' . sprintf(
				/* translators: %s: date the grace window ends */
				__( 'Their booking access continues until %s under the package\'s grace period; Stripe will retry the charge automatically.', 'gather-grove-booking' ),
				$grace_human
			);
		} else {
			$staff_body .= ' ' . __( 'Their booking access is paused until the payment is cured; Stripe will retry the charge automatically.', 'gather-grove-booking' );
		}
		$this->send_staff_membership_notice(
			__( 'Membership payment failed', 'gather-grove-booking' ),
			$staff_body,
			'membership_payment_failed_staff',
			$client_package_id
		);
	}

	/**
	 * Fires on gather_grove_membership_payment_cured (webhook, both cure
	 * sites) — the warm counterpart to the failure email. Both sides again:
	 * the family hears "all set", staff hear the dunning entry is closed.
	 *
	 * @param int $client_package_id Row ID in gg_client_packages.
	 * @param int $user_id           WP user ID.
	 */
	public function send_membership_payment_cured( int $client_package_id, int $user_id ): void {
		global $wpdb;

		$package_name = (string) $wpdb->get_var( $wpdb->prepare(
			'SELECT p.post_title FROM %i cp
			 INNER JOIN ' . $wpdb->posts . ' p ON p.ID = cp.package_id
			 WHERE cp.id = %d',
			DbTables::client_packages(),
			$client_package_id
		) );

		$user = get_user_by( 'id', $user_id );
		if ( $user ) {
			$subject = __( 'All sorted — your membership payment went through', 'gather-grove-booking' );
			$body    = sprintf(
				/* translators: 1: user name, 2: membership/package name */
				__( "Hi %1\$s,\n\nGood news — your %2\$s payment has gone through and everything is back to normal. Your booking access continues uninterrupted.\n\nThanks for getting it sorted, and reach out any time if something looks off.", 'gather-grove-booking' ),
				$user->display_name,
				$package_name
			);

			if ( ! DemoMode::should_block_gg_mail( [ 'to' => $user->user_email, 'subject' => $subject ] ) ) {
				MailThrottle::dispatch(
					[
						'to'      => $user->user_email,
						'subject' => $subject,
						'message' => nl2br( esc_html( $body ) ),
						'headers' => [ 'Content-Type: text/html; charset=UTF-8' ],
					],
					[
						'notification_type' => 'membership_payment_cured',
						'related_id'        => $client_package_id,
						'related_type'      => 'client_package',
						'recipient_user_id' => $user_id,
					]
				);
			}
		}

		$this->send_staff_membership_notice(
			__( 'Membership payment cured', 'gather-grove-booking' ),
			sprintf(
				/* translators: 1: member name, 2: membership/package name */
				__( 'The failed payment for %1$s (%2$s) has been cured — access is fully restored and no follow-up is needed.', 'gather-grove-booking' ),
				$user ? $user->display_name : ( '#' . $client_package_id ),
				$package_name
			),
			'membership_payment_cured_staff',
			$client_package_id
		);
	}

	/**
	 * Fires on gather_grove_membership_rate_change_scheduled (pwyw spec §7a
	 * table, last row) — confirms to the family that their change SAVED and
	 * names when it lands, and tells staff so nobody is surprised at the
	 * roster. The hook fired unheard from 1.98.0 until this listener.
	 *
	 * @param int    $client_package_id Row ID in gg_client_packages.
	 * @param float  $new_amount        The per-period rate that will apply.
	 * @param string $effective         UTC datetime the change takes effect.
	 */
	public function send_membership_rate_changed( int $client_package_id, float $new_amount, string $effective ): void {
		global $wpdb;

		$cp = $wpdb->get_row( $wpdb->prepare(
			'SELECT cp.client_id, cp.package_id, p.post_title AS package_name, c.name AS member_name
			 FROM %i cp
			 INNER JOIN ' . $wpdb->posts . ' p ON p.ID = cp.package_id
			 LEFT JOIN %i c ON c.id = cp.client_id
			 WHERE cp.id = %d',
			DbTables::client_packages(),
			DbTables::clients(),
			$client_package_id
		) );
		if ( ! $cp ) {
			return;
		}

		$amount_human    = \GatherGrove\Booking\Utilities\CurrencyHelper::format(
			$new_amount,
			(string) SettingsManager::get( 'general.currency', 'USD' )
		);
		$effective_human = self::format_grace_until( $effective );
		$member_name     = (string) ( $cp->member_name ?? '' );

		$user_id = ActivityEmitter::resolve_user_id_from_client_id( (int) $cp->client_id );
		$user    = $user_id > 0 ? get_user_by( 'id', $user_id ) : false;
		if ( $user ) {
			$subject = __( 'Your rate change is saved', 'gather-grove-booking' );
			$body    = sprintf(
				/* translators: 1: user name, 2: membership/package name, 3: formatted new rate, 4: date the change takes effect */
				__( "Hi %1\$s,\n\nYour %2\$s rate change is saved: from %4\$s you'll pay %3\$s. Your current period is unchanged — the new rate simply applies from your next renewal.\n\nWe'll never ask you to explain your number. Thanks for being here.", 'gather-grove-booking' ),
				$user->display_name,
				(string) $cp->package_name,
				$amount_human,
				'' !== $effective_human ? $effective_human : __( 'your next renewal', 'gather-grove-booking' )
			);

			if ( ! DemoMode::should_block_gg_mail( [ 'to' => $user->user_email, 'subject' => $subject ] ) ) {
				MailThrottle::dispatch(
					[
						'to'      => $user->user_email,
						'subject' => $subject,
						'message' => nl2br( esc_html( $body ) ),
						'headers' => [ 'Content-Type: text/html; charset=UTF-8' ],
					],
					[
						'notification_type' => 'membership_rate_changed',
						'related_id'        => $client_package_id,
						'related_type'      => 'client_package',
						'recipient_user_id' => $user_id,
					]
				);
			}
		}

		$this->send_staff_membership_notice(
			__( 'Sliding-scale rate changed', 'gather-grove-booking' ),
			sprintf(
				/* translators: 1: member name, 2: membership/package name, 3: formatted new rate, 4: date the change takes effect */
				__( '%1$s changed their %2$s rate to %3$s, effective %4$s. In-band changes need no approval — this is visibility, not a request.', 'gather-grove-booking' ),
				'' !== $member_name ? $member_name : ( 'Client #' . (int) $cp->client_id ),
				(string) $cp->package_name,
				$amount_human,
				'' !== $effective_human ? $effective_human : __( 'next renewal', 'gather-grove-booking' )
			),
			'membership_rate_changed_staff',
			$client_package_id
		);
	}

	/**
	 * One staff email per dunning/rate event — resolve_staff_recipients()'s
	 * fan-out (configured CSV, else every gg_manage_bookings holder), deduped,
	 * demo-gated, one MailThrottle audit row per recipient.
	 */
	private function send_staff_membership_notice( string $subject, string $body, string $type, int $client_package_id ): void {
		foreach ( self::resolve_staff_recipients() as $r ) {
			if ( DemoMode::should_block_gg_mail( [ 'to' => $r['email'], 'subject' => $subject ] ) ) {
				continue;
			}
			MailThrottle::dispatch(
				[
					'to'      => $r['email'],
					'subject' => $subject,
					'message' => nl2br( esc_html( $body ) ),
					'headers' => [ 'Content-Type: text/html; charset=UTF-8' ],
				],
				[
					'notification_type' => $type,
					'related_id'        => $client_package_id,
					'related_type'      => 'client_package',
				]
			);
		}
	}

	/**
	 * A UTC DB datetime as a member-facing local date ('' when unset/past).
	 */
	private static function format_grace_until( ?string $utc ): string {
		if ( null === $utc || '' === trim( (string) $utc ) ) {
			return '';
		}
		try {
			$dt = DateTimeHelper::from_db( (string) $utc );
			if ( $dt->getTimestamp() <= time() ) {
				return '';
			}
			return DateTimeHelper::to_local( $dt, DateTimeHelper::get_site_timezone() )
				->format( (string) SettingsManager::get( 'general.date_format', 'F j, Y' ) );
		} catch ( \Throwable ) {
			return '';
		}
	}

	/**
	 * Sends the buyer a "Payment k of N" receipt when a payment-plan
	 * installment settles (gather_grove_plan_installment_paid, fired by
	 *
	 * @param int   $client_package_id Row ID in gg_client_packages.
	 * @param int   $paid_count        This installment's ordinal (k).
	 * @param int   $installments      Total installments (N).
	 * @param float $amount_paid       Amount collected for this installment.
	 */
	public function send_plan_installment_receipt( int $client_package_id, int $paid_count, int $installments, float $amount_paid ): void {
		global $wpdb;

		$cp = $wpdb->get_row( $wpdb->prepare(
			'SELECT client_id, package_id FROM %i WHERE id = %d',
			DbTables::client_packages(),
			$client_package_id
		) );
		if ( ! $cp ) {
			return;
		}

		$user_id = ActivityEmitter::resolve_user_id_from_client_id( (int) $cp->client_id );
		$user    = $user_id > 0 ? get_user_by( 'id', $user_id ) : false;
		if ( ! $user ) {
			return;
		}

		$package_title = get_the_title( (int) $cp->package_id );
		$is_final      = $installments > 0 && $paid_count >= $installments;

		$subject = sprintf(
			/* translators: 1: installment number, 2: total installments, 3: package title */
			__( 'Payment %1$d of %2$d received — %3$s', 'gather-grove-booking' ),
			$paid_count,
			$installments,
			$package_title
		);

		$body = sprintf(
			/* translators: 1: user name, 2: amount with currency (e.g. "$40.00"), 3: installment number, 4: total installments, 5: package title */
			__( "Hi %1\$s,\n\nWe've received your payment of %2\$s — that's payment %3\$d of %4\$d on your payment plan for %5\$s.", 'gather-grove-booking' ),
			$user->display_name,
			\GatherGrove\Booking\Utilities\CurrencyHelper::site( (float) $amount_paid ),
			$paid_count,
			$installments,
			$package_title
		);
		$body .= "\n\n" . ( $is_final
			? __( 'That was your final installment — your plan is paid in full. Nothing more to do!', 'gather-grove-booking' )
			: __( 'Your next installment will be collected automatically next month.', 'gather-grove-booking' ) );
		$body .= "\n\n" . __( 'Thank you.', 'gather-grove-booking' );

		if ( DemoMode::should_block_gg_mail( [ 'to' => $user->user_email, 'subject' => $subject ] ) ) {
			return;
		}

		MailThrottle::dispatch(
			[
				'to'      => $user->user_email,
				'subject' => $subject,
				'message' => nl2br( esc_html( $body ) ),
				'headers' => [ 'Content-Type: text/html; charset=UTF-8' ],
			],
			[
				'notification_type' => 'plan_installment_receipt',
				'related_id'        => $client_package_id,
				'related_type'      => 'client_package',
				'recipient_user_id' => $user_id,
			]
		);

		Logger::info( 'Plan installment receipt sent', [
			'user_id'           => $user_id,
			'client_package_id' => $client_package_id,
			'paid_count'        => $paid_count,
		] );
	}

	// -------------------------------------------------------------------------
	// Gift recipient welcome email
	// -------------------------------------------------------------------------

	/**
	 * Sends a welcome email to a newly created recipient when someone
	 * purchases a package or books a class on their behalf.
	 *
	 * @param int    $user_id User ID of the new recipient.
	 * @param string $email   Recipient email.
	 * @param string $name    Recipient display name.
	 * @param string $context 'package' or 'booking'. Determines email copy.
	 */
	public function send_recipient_welcome( int $user_id, string $email, string $name, string $context = 'package', string $item_name = '', string $item_kind = '' ): void {
		$studio_name = (string) SettingsManager::get( 'branding.studio_name', 'Studio' );
		$reset_url   = add_query_arg( 'action', 'lostpassword', wp_login_url() );
		$styles      = EmailSettings::get_styles();

		if ( 'booking' === $context ) {
			$subject = sprintf(
				/* translators: %s: studio name */
				__( 'A class has been booked for you at %s', 'gather-grove-booking' ),
				$studio_name
			);
		} elseif ( 'membership' === $item_kind ) {
			$subject = sprintf(
				/* translators: %s: studio name */
				__( 'You have been gifted a membership at %s', 'gather-grove-booking' ),
				$studio_name
			);
		} else {
			$subject = sprintf(
				/* translators: %s: studio name */
				__( 'You have been gifted a package at %s', 'gather-grove-booking' ),
				$studio_name
			);
		}

		// Render inner content. $context is also aliased to $context_var so
		// the template retains access to the string even after outer scope
		// changes in future refactors.
		$display_name = $name ?: $email;
		$context_var  = $context;
		// Optional gift specifics (package/membership gift path) so the welcome
		// can name what the recipient received instead of a generic "a package".
		$gift_item_name = $item_name;
		$gift_item_kind = $item_kind; // 'membership' | 'package' | ''

		ob_start();
		$content_path = GATHER_GROVE_PLUGIN_DIR . 'templates/recipient-welcome.php';
		if ( file_exists( $content_path ) ) {
			include $content_path;
		}
		$content = (string) ob_get_clean();

		if ( '' === $content ) {
			Logger::error( 'Recipient welcome email template not found', [ 'user_id' => $user_id ] );
			return;
		}

		// Wrap in the shared core email layout with resolved styles.
		$message = \GatherGrove\Core\Email\Layout::render(
			$content,
			$styles,
			array(
				'subject'         => $subject,
				'studio_name'     => $studio_name,
				'footer_fallback' => EmailSettings::footer_fallback( $studio_name ),
			)
		);

		if ( DemoMode::should_block_gg_mail( [ 'to' => $email, 'subject' => $subject ] ) ) {
			return;
		}

		MailThrottle::dispatch(
			[
				'to'      => $email,
				'subject' => $subject,
				'message' => $message,
				'headers' => [ 'Content-Type: text/html; charset=UTF-8' ],
			],
			[
				'notification_type' => 'recipient_welcome',
				'recipient_user_id' => $user_id,
			]
		);

		Logger::info( 'Recipient welcome email sent', [ 'user_id' => $user_id ] );
	}
}
