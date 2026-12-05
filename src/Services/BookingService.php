<?php
/**
 * Core booking engine.
 *
 * Implements the concurrency-safe booking flow documented in CLAUDE.md:
 *
 *   START TRANSACTION
 *   → SELECT … FOR UPDATE  (pessimistic row lock)
 *   → Re-check capacity
 *   → INSERT booking + UPDATE seats_taken = seats_taken + 1
 *   → COMMIT
 *   → POST-COMMIT: fire action, deduct package session
 *
 * This is the most critical class in the plugin.  Read CLAUDE.md § Booking Flow
 * before touching any method here.
 *
 * @see CLAUDE.md  § Concurrency-Safe Booking Flow
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\Booking;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Models\Session;
use GatherGrove\Booking\Utilities\Logger;
use GatherGrove\Booking\Utilities\Uuid;

defined( 'ABSPATH' ) || exit;

final class BookingService {

	/**
	 * Known booking status values — used to whitelist query parameters.
	 *
	 * @var string[]
	 */
	private const VALID_BOOKING_STATUSES = [
		'confirmed',
		'cancelled',
		'waitlisted',
		'attended',
		'no_show',
		'late_cancel',
	];

	// ---------------------------------------------------------------------------
	// Core booking flow
	// ---------------------------------------------------------------------------

	/**
	 * Creates a confirmed booking or adds the client to the waitlist.
	 *
	 * Implements the full concurrency-safe flow from CLAUDE.md exactly.
	 * Steps are numbered in inline comments to match the spec.
	 *
	 * @param array<string, mixed> $args {
	 *   @type int         $session_id        Required.
	 *   @type int|null    $client_id         Optional — gg_clients.id (never WP user_id). Null for guests.
	 *   @type int|null    $package_client_id Optional — gg_clients.id the submitted
	 *         $client_package_id has been verified to belong to. The post-commit
	 *         deduction is scoped to it (audit B2).
	 *   @type int|null    $balance_client_id Optional — gg_clients.id whose studio-credit
	 *         balance is debited when payment_method='balance'. Defaults to
	 *         $client_id (the booked client pays from their own balance). Family
	 *         Accounts Phase 2 (rule 126 / spec §4.2): a household payer can spend
	 *         their OWN balance on a member's booking — the controller sets this to
	 *         the payer's client_id after verifying ownership + can_manage. The
	 *         booking row still keys on $client_id (the member); only the debit
	 *         target differs. NEVER honoured from a public REST request without the
	 *         controller's ownership check.
	 *   @type string      $guest_name        Required when client_id is null.
	 *   @type string      $guest_email       Required when client_id is null.
	 *   @type string      $guest_phone       Optional.
	 *   @type string      $booking_type      Default 'dropin'.
	 *   @type int|null    $client_package_id Optional.
	 *   @type int         $group_size        Default 1.
	 *   @type float       $amount_paid       Default 0.00.
	 *   @type float|null  $balance_debit_amount Optional — the explicit portion to
	 *         pull from studio credit when payment_method='balance_and_card' (split
	 *         payment: gift-card / credit balance covers part, a card covers the
	 *         remainder; rule 126 + rule 85). The card portion is charged by the
	 *         controller BEFORE this call; here we debit exactly this amount (never
	 *         overdrafting — the card covered the shortfall) and record amount_paid
	 *         as the FULL price with the card PaymentIntent as transaction_id.
	 *   @type string      $payment_status    Default 'pending'.
	 *   @type string|null $payment_method    Optional. 'balance_and_card' = split.
	 *   @type string|null $transaction_id    Optional.
	 *   @type string      $notes             Optional.
	 *   @type bool        $bypass_membership_check Optional. Admin manual
	 *         bookings set this to true to bypass the gg_class_membership_required
	 *         gate. Defaults to false (gate is enforced).
	 *   @type bool        $bypass_capacity   Optional. Instructor walk-in
	 *         override — when true, the capacity check is skipped and the
	 *         booking is created even when the session is full. Must NEVER
	 *         be exposed on a public REST endpoint; today it's set only by
	 *         WalkInService when an instructor explicitly confirms the
	 *         override. Defaults to false (capacity is enforced).
	 *   @type bool        $bypass_approval_check Optional. Admin manual
	 *         bookings set this to true so the booking lands directly in
	 *         'confirmed' status even when the class has
	 *         gg_class_requires_approval=1. Defaults to false (gate is
	 *         enforced). See rule 125 for the approval flow contract.
	 * }
	 *
	 * @return array{
	 *   status: string,
	 *   booking_id: int,
	 *   message: string,
	 *   data: array<string, mixed>,
	 * }
	 */
	public function create_booking( array $args ): array {
		global $wpdb;

		// -----------------------------------------------------------------------
		// Step 1 — Validate inputs (no DB transaction opened yet).
		// -----------------------------------------------------------------------

		$session_id        = isset( $args['session_id'] )        ? absint( $args['session_id'] )               : 0;
		$client_id         = isset( $args['client_id'] )         ? ( $args['client_id'] ? absint( $args['client_id'] ) : null ) : null;
		// Balance debit target (rule 126 / Family Accounts Phase 2). Defaults to
		// the booked client below once $client_id is finalised; a household payer
		// spending their own balance on a member sets this explicitly (controller
		// verified ownership + can_manage). Resolved after Step 1b so guest →
		// resolved-client transitions still default correctly.
		$balance_client_id = isset( $args['balance_client_id'] ) && $args['balance_client_id'] ? absint( $args['balance_client_id'] ) : null;
		$guest_name        = isset( $args['guest_name'] )        ? sanitize_text_field( $args['guest_name'] )  : '';
		$guest_email       = isset( $args['guest_email'] )       ? sanitize_email( $args['guest_email'] )      : '';
		$guest_phone       = isset( $args['guest_phone'] )       ? sanitize_text_field( $args['guest_phone'] ) : '';
		$booking_type      = isset( $args['booking_type'] )      ? sanitize_key( $args['booking_type'] )       : 'dropin';
		$client_package_id = isset( $args['client_package_id'] ) ? ( $args['client_package_id'] ? absint( $args['client_package_id'] ) : null ) : null;
		// The pack's verified owner (audit B2). When the controller has gated
		// ownership it passes the owner here and the post-commit deduction is
		// scoped to `id AND client_id`, so a pack id can never debit a row
		// belonging to someone else. Null = caller did not gate (admin paths).
		$package_client_id = isset( $args['package_client_id'] ) && $args['package_client_id'] ? absint( $args['package_client_id'] ) : null;
		$group_size        = isset( $args['group_size'] )        ? absint( $args['group_size'] )               : 1;
		$amount_paid       = isset( $args['amount_paid'] )       ? (float) $args['amount_paid']                : 0.00;
		$balance_debit_amount = isset( $args['balance_debit_amount'] ) && null !== $args['balance_debit_amount'] ? (float) $args['balance_debit_amount'] : null;
		$total_amount      = isset( $args['total_amount'] ) && null !== $args['total_amount'] ? (float) $args['total_amount'] : null;
		$payment_status    = isset( $args['payment_status'] )    ? sanitize_key( $args['payment_status'] )     : 'pending';
		$payment_method    = isset( $args['payment_method'] )    ? sanitize_key( $args['payment_method'] )     : null;
		$transaction_id    = isset( $args['transaction_id'] )    ? sanitize_text_field( $args['transaction_id'] ) : null;
		$notes             = isset( $args['notes'] )             ? sanitize_textarea_field( $args['notes'] )   : '';
		$tnc_accepted      = isset( $args['tnc_accepted'] )      ? absint( $args['tnc_accepted'] )             : 0;
		// Alt payment methods (docs/alt-payment-methods-spec.md §3): which way
		// the booker said they'd pay a pay-at-the-door row. Whitelisted here;
		// stored only when the row actually lands as owed at the door (below).
		$pay_via           = isset( $args['pay_via'] ) && in_array( (string) $args['pay_via'], AltPayments::METHODS, true ) ? (string) $args['pay_via'] : null;
		$bypass_membership = ! empty( $args['bypass_membership_check'] );
		$bypass_capacity   = ! empty( $args['bypass_capacity'] );
		$bypass_approval   = ! empty( $args['bypass_approval_check'] );
		$bypass_reg_window = ! empty( $args['bypass_registration_window'] );
		// Instructor / front-desk walk-ins record attendance during or after a
		// class, so they bypass the "already started or passed" guard below.
		// Student self-registration never sets this — it stays gated by both the
		// started guard and the registration window.
		$bypass_started    = ! empty( $args['bypass_started_gate'] );
		// Instructor walk-in / gifted booking: allow booking a client who has
		// not yet signed a required waiver, but flag the booking so the studio
		// collects it later (see the waiver gate below). Student
		// self-registration never sets this — both setters are server-side
		// (WalkInService, BookingsController's for_someone branch), never
		// client input. bypass_waiver_context labels the pending-note.
		$bypass_waiver         = ! empty( $args['bypass_waiver'] );
		$bypass_waiver_context = isset( $args['bypass_waiver_context'] )
			? sanitize_text_field( (string) $args['bypass_waiver_context'] )
			: __( 'walk-in', 'gather-grove-booking' );
		// Pre-booking intake (docs/intake-forms-spec.md): the Forms entry uuid
		// the booker's intake step captured — verified against the subject's
		// configured form in Step 2c-3 below, recorded on the row at INSERT.
		// bypass_intake mirrors bypass_waiver's posture exactly: staff-initiated
		// and third-party paths (walk-in, gifted booking, auto-enroll) never
		// block on intake — the attendee isn't at the keyboard — but the
		// booking is flagged in notes so the studio can collect answers later.
		// Both setters are server-side, never client input.
		$intake_entry_uuid     = isset( $args['intake_entry_uuid'] )
			? sanitize_text_field( (string) $args['intake_entry_uuid'] )
			: '';
		$bypass_intake         = ! empty( $args['bypass_intake'] );
		// Inline form waivers (#308): the Forms entries the checkout's form
		// step captured, redeemed as signatures in Step 2d BEFORE the gate
		// reads signatures. `waiver_identity` is who presents them
		// ({@see WaiverService::entry_identity()}); defaults to the request's
		// authenticated user, else the typed guest email.
		$waiver_entries  = \GatherGrove\Booking\Services\WaiverService::normalize_form_entries( $args['waiver_entries'] ?? [] );
		// Waiver-first (#313): agree-and-sign waivers read before payment,
		// recorded in Step 2d against the resolved client.
		$waiver_agreements = $args['waiver_agreements'] ?? [];
		$waiver_identity = isset( $args['waiver_identity'] ) && is_array( $args['waiver_identity'] )
			? $args['waiver_identity']
			: null;
		$bypass_intake_context = isset( $args['bypass_intake_context'] )
			? sanitize_text_field( (string) $args['bypass_intake_context'] )
			: $bypass_waiver_context;
		// Admin backfill (past-session manual booking): sessions that already
		// ran are status 'completed', which the scheduled-only guard below
		// rejects. Server-side only — set by ManualBookingAjax, never REST
		// input. Cancelled sessions stay unbookable regardless.
		$allow_completed = ! empty( $args['allow_completed_session'] );

		// A card was charged for this booking before this call (a verified
		// PaymentIntent on a resubmit): Step 7a must not also spend a session
		// credit on it. Server-side only — never REST input.
		$skip_session_credit = ! empty( $args['skip_session_credit'] );

		// Me + Guests (rule 130 extension): named attendees for the extra
		// seats of a group booking. Each entry {name, email?} becomes a
		// login-less guest_attendee client row + a $0 child booking linked
		// via parent_booking_id. Seat math stays entirely on the parent
		// (children carry group_size=0), so capacity, pricing, package
		// deduction, and the seats_taken = SUM(group_size) audit invariant
		// are untouched. At most group_size - 1 entries are honoured.
		$guests = [];
		if ( ! empty( $args['guests'] ) && is_array( $args['guests'] ) ) {
			foreach ( $args['guests'] as $g ) {
				$g_name  = isset( $g['name'] ) ? trim( sanitize_text_field( (string) $g['name'] ) ) : '';
				$g_email = isset( $g['email'] ) ? sanitize_email( (string) $g['email'] ) : '';
				if ( '' !== $g_name ) {
					$guests[] = [ 'name' => $g_name, 'email' => $g_email ];
				}
			}
		}

		if ( $session_id <= 0 ) {
			return $this->error_result( __( 'Invalid session ID.', 'gather-grove-booking' ) );
		}

		// Demo Mode runtime gate (Phase 4a, scoped per-offering in Phase 2.5).
		// A demo booking is forced onto the comp path below (no Stripe, no
		// package, no balance) and stamped is_demo=1 so the nightly purge can
		// reclaim it. Computed once here and consulted at the payment-resolution
		// + INSERT steps.
		//
		// The decision is now the SESSION's, not the site's: Demo Mode still
		// makes everything demo by default, but a session whose offering is
		// flagged live produces a real booking, so a genuine service can take
		// genuine reservations alongside the sandbox. On a site with demo mode
		// off this is always false and the booking flows through the normal
		// money logic untouched.
		//
		// Deliberately computed AFTER the session-id guard — the predicate has
		// to read the session row to find its offering.
		$is_demo = DemoMode::should_stamp_demo( $session_id );

		if ( null === $client_id ) {
			if ( '' === $guest_name ) {
				return $this->error_result( __( 'Guest name is required.', 'gather-grove-booking' ) );
			}
			if ( '' === $guest_email || ! is_email( $guest_email ) ) {
				return $this->error_result( __( 'A valid guest email address is required.', 'gather-grove-booking' ) );
			}
		}

		// -----------------------------------------------------------------------
		// Step 1b — For guest bookings, resolve or create a WP user + gg_clients row.
		// This ensures every booker has a client record and appears in the Clients list.
		// Uses the same get_or_create_client_by_email() pattern as PackagesController.
		// -----------------------------------------------------------------------

		if ( null === $client_id && '' !== $guest_email ) {
			// Only a row this call CREATES is a guest. Re-flagging an existing
			// account from an unverified email demoted members to guests (and
			// waived their waiver gate under guest_waiver_mode=pending).
			$account_existed    = \GatherGrove\Booking\Services\ClientService::email_has_account( $guest_email );
			$resolved_client_id = \GatherGrove\Booking\Services\ClientService::get_or_create_by_email(
				$guest_email,
				$guest_name,
				'booking'
			);
			if ( $resolved_client_id > 0 ) {
				$client_id = $resolved_client_id;
				// Resolve the WP user ID so is_guest flag can be set correctly.
				$resolved_user_id = (int) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT user_id FROM %i WHERE id = %d",
						DbTables::clients(),
						$client_id
					)
				);
				// Mark as guest in gg_clients so the Clients list badge works correctly.
				// In demo mode also stamp is_demo on the freshly-resolved guest row so
				// the nightly purge reclaims the account (a real logged-in client who
				// books during a studio's demo-mode test never reaches this branch —
				// client_id is non-null — so their row is never flagged).
				if ( $resolved_user_id > 0 && ! $account_existed ) {
					$client_update_data    = [ 'is_guest' => 1 ];
					$client_update_formats = [ '%d' ];
					if ( $is_demo ) {
						$client_update_data['is_demo'] = 1;
						$client_update_formats[]       = '%d';
					}
					$wpdb->update(
						DbTables::clients(),
						$client_update_data,
						[ 'id' => $client_id ],
						$client_update_formats,
						[ '%d' ]
					);
				}
			}
			// If user creation failed, we continue with client_id = null (guest_email
			// still stored on booking row as fallback — no hard failure).
		}

		// Persist the booker's phone onto their gg_clients row when supplied —
		// covers guests (just resolved above) and logged-in clients alike, so a
		// number entered at booking is kept on file for cancellation contact
		// (booking.require_phone). Non-destructive: only writes when provided.
		if ( null !== $client_id && '' !== $guest_phone ) {
			$wpdb->update(
				DbTables::clients(),
				[ 'phone' => substr( $guest_phone, 0, 30 ) ],
				[ 'id' => $client_id ],
				[ '%s' ],
				[ '%d' ]
			);
		}

		if ( $group_size < 1 ) {
			return $this->error_result( __( 'Group size must be at least 1.', 'gather-grove-booking' ) );
		}

		// Validate session exists, is scheduled, starts in the future and is
		// still open for registration; then the Step 2 duplicate check. Both
		// live in session_refusal() so a pre-charge caller (purchase-and-book,
		// 1.219.0) asks the SAME questions before any money moves.
		$preflight = Session::find( $session_id );
		$refusal   = $this->session_refusal(
			$session_id,
			$preflight,
			$client_id,
			$guest_email,
			[
				'allow_completed_session'    => $allow_completed,
				'bypass_started_gate'        => $bypass_started,
				'bypass_registration_window' => $bypass_reg_window,
			]
		);
		if ( null !== $refusal ) {
			return $refusal;
		}

		// -----------------------------------------------------------------------
		// Step 2a — Release this booker's own stale card-pending attempt.
		// -----------------------------------------------------------------------
		// The duplicate checks above deliberately ignore payment_status='pending'
		// rows so a failed card can be retried — but that earlier row still holds
		// the seat until the 15-minute sweep. On a capacity-1 appointment slot the
		// retry therefore found the slot full and was WAITLISTED: a success
		// message, no payment, and the seat freed only when the sweep cancelled
		// the first row (chakrabreathing.org #295, 2026-08-27). Ask Stripe about
		// each such row now (settle if it actually paid, void it otherwise) so
		// the retry competes for its own seat. Notifications are suppressed —
		// the booker saw the decline inline.
		//
		// The waitlist is deliberately NOT advanced here ($promote_waitlist =
		// false): the freed seat is the retry's own, and promoting first would
		// hand it to the next waiter before the retry's INSERT — the exact
		// "waitlisted with a success message" failure this step exists to
		// prevent. If the retry then fails, the seat is simply open again and
		// the next cancellation / expiry / promote trigger offers it.
		foreach ( StalePendingReleaser::find_for_booker( $session_id, $client_id, $guest_email ) as $stale_id ) {
			$stale   = Booking::find( $stale_id );
			$outcome = StalePendingReleaser::release(
				$stale_id,
				null !== $stale ? (string) ( $stale->stripe_payment_intent_id ?? '' ) : '',
				__( 'Superseded by a new booking attempt.', 'gather-grove-booking' ),
				false
			);
			Logger::info( 'create_booking: released stale pending attempt before retry', [
				'session_id'       => $session_id,
				'stale_booking_id' => $stale_id,
				'outcome'          => $outcome,
			] );
			// It actually paid (webhook late) — that IS their booking.
			if ( StalePendingReleaser::SETTLED === $outcome ) {
				return $this->error_result( __( 'You are already booked for this session.', 'gather-grove-booking' ), 'already_booked' );
			}
		}

		// -----------------------------------------------------------------------
		// Step 2b — Time overlap check.
		// Prevents a logged-in client from booking two sessions that overlap in
		// time. Guest bookings are not checked — we don't have reliable identity
		// across guest bookings. A booking awaiting approval holds its seat and
		// its payment, so it counts.
		// -----------------------------------------------------------------------

		$overlap_refusal = $this->overlap_refusal( $session_id, $preflight, $client_id );
		if ( null !== $overlap_refusal ) {
			return $overlap_refusal;
		}

		// -----------------------------------------------------------------------
		// Step 2b-2 — Enrollment-mode class gate.
		// Sessions on enrollment-mode classes are normally bookable only as
		// part of an enrollment fan-out (which writes to gg_bookings directly,
		// bypassing this method). A direct booking attempt is therefore an
		// attempt to drop in to a course session — allowed only when the
		// studio explicitly opted in via gg_class_allow_dropin_alongside_enrollment.
		// Admin manual bookings can override via $bypass_membership_check
		// (same flag — enrollment is conceptually the same kind of gate).
		// -----------------------------------------------------------------------

		// Enrollment mode is a class-only concept — service-bound sessions
		// never run the enrollment gate (resolve_booking_subject returns
		// kind='service' for those, and we skip).
		$subject_for_mode = $this->resolve_booking_subject( $preflight );
		if ( ! $bypass_membership && 'class' === $subject_for_mode['kind'] ) {
			$class_id_for_mode = $subject_for_mode['post_id'];
			$mode_for_gate     = (string) get_post_meta( $class_id_for_mode, 'gg_class_mode', true );

			if ( 'enrollment' === $mode_for_gate ) {
				$allow_dropin = (bool) get_post_meta( $class_id_for_mode, 'gg_class_allow_dropin_alongside_enrollment', true );
				$booking_type_arg = isset( $args['booking_type'] ) ? sanitize_key( $args['booking_type'] ) : 'dropin';

				// Allow the enrollment fan-out path — it sets booking_type='enrollment'
				// even though it doesn't currently call create_booking(). Future-proofs
				// against any caller that does route enrollment child rows here.
				if ( 'enrollment' !== $booking_type_arg && ! $allow_dropin ) {
					return $this->error_result(
						__( 'This session is part of an enrollment course. Please enroll in the full course instead of booking individual sessions.', 'gather-grove-booking' ),
						'enrollment_required',
						[ 'class_id' => $class_id_for_mode ]
					);
				}
			}
		}

		// -----------------------------------------------------------------------
		// Step 2c — Membership-restricted class gate.
		// Classes may limit booking to holders of specific membership packages
		// via the gg_class_membership_required meta. Admin manual bookings
		// bypass this via $bypass_membership_check.
		//
		
		
		// guard removes the whole block there. Correct behaviourally too — no
		// class can carry a membership-required restriction in the free build
		// (the ggrove_class membership-required field is stripped as well).
		// -----------------------------------------------------------------------

		
		// whole block (including the PackageService reference) from the free
		// build; the runtime !$bypass_membership check nests inside.
		

		// -----------------------------------------------------------------------
		// Step 2c-2 — Application gate (workspace spec §5.1).
		// Subject-generic, like the membership gate above: an
		// application-gated class blocks drop-in bookings and an
		// application-gated service blocks appointments unless the booker
		// holds an APPROVED Forms application for that exact target.
		// Identity: the resolved gg_clients row (guests got one in Step 1b),
		// with the raw guest_email as fallback when client creation failed —
		// a viewer with no identity at all can never be approved. Admin
		// manual bookings bypass via $bypass_membership_check (same flag,
		
		
		// offering can be application-gated in the free build.
		// -----------------------------------------------------------------------
		

		// -----------------------------------------------------------------------
		// Step 2c-3 — Pre-booking intake gate (docs/intake-forms-spec.md §4.2).
		// Subject-generic like the two gates above: an intake-configured class
		// or service requires a completed submission of its Forms intake form
		// in this same flow — no approval, nobody turned away, the studio is
		// simply guaranteed the answers. The presented entry uuid is the
		// proof (guest-safe — possession, not identity); the identity path
		// inside IntakeService::resolve() covers a booker who already
		// submitted. The verified uuid is recorded on the row at INSERT
		// (consumption — each booking needs a fresh entry). bypass_intake
		// (walk-in / gifted / auto-enroll) stamps a follow-up note instead of
		
		
		// -----------------------------------------------------------------------
		$intake_entry_uuid_verified = '';
		

		// -----------------------------------------------------------------------
		// Step 2d — Waiver gate.
		// Guests bypass waiver signing (no client record). Only authenticated
		// bookings (client_id > 0 that resolves to a gg_clients.id) are gated.
		// -----------------------------------------------------------------------

		// A booking made WITHOUT an account still ends up with a client row — both this
		// service (above) and AppointmentsController create one from the guest's email
		// before the gate below runs. So by the time we get here a guest is
		// indistinguishable from a member by `client_id` alone, and the studio's guest
		// policy would never be consulted. `is_guest` on that row is the signal.
		//
		// 🔑 This is also the bug that made the gate unsatisfiable: the booking widgets
		// decide "guest → show no waiver" at RENDER time, while this ran the member rule
		// at SUBMIT time. Under `pending` the two now agree — nothing is shown, nothing
		// is demanded, and the person is recorded as owing one.
		if ( ! $bypass_waiver
			&& 'pending' === (string) SettingsManager::get( 'booking.guest_waiver_mode', 'require' )
			&& $this->client_booked_as_guest( $client_id )
		) {
			$bypass_waiver         = true;
			$bypass_waiver_context = 'guest';
		}

		// Open balance (rule 238) and expired documents (rule 240): a studio
		// set to block booking while money is owing, or while the client's
		// medical certificate has run out, turns the CLIENT away here. Staff-made bookings (walk-in,
		// Front Desk, auto-enroll, booking for someone) never are — the
		// waiver bypass marks exactly those, and the staff see the balance.
		if ( ! $bypass_waiver ) {
			$balance_refusal = $this->balance_refusal( $client_id ) ?? $this->document_refusal( $client_id );
			if ( null !== $balance_refusal ) {
				return $balance_refusal;
			}
		}

		if ( null !== $client_id && $client_id > 0 ) {
			// $client_id is gg_clients.id — use directly.
			$subject_for_waiver  = $this->resolve_booking_subject( $preflight );
			$class_id_for_waiver = $subject_for_waiver['post_id'];
			$required_waiver_ids = \GatherGrove\Booking\Services\WaiverService::get_required_waiver_ids_for(
				$class_id_for_waiver,
				$subject_for_waiver['meta_prefix'] . 'required_waiver'
			);
			$unsigned_waiver_ids = [];

			// #308: redeem presented form entries first, so a form completed
			// inline in this checkout counts. Skipped for bypassed bookings —
			// the attendee is not at the keyboard, nothing was presented.
			$entry_refusals = [];
			if ( ! $bypass_waiver ) {
				\GatherGrove\Booking\Services\WaiverService::record_agreements( (int) $client_id, $waiver_agreements );
			}
			if ( ! $bypass_waiver && [] !== $waiver_entries ) {
				$redeemed       = \GatherGrove\Booking\Services\WaiverService::redeem_form_entries(
					(int) $client_id,
					$waiver_entries,
					$waiver_identity ?? \GatherGrove\Booking\Services\WaiverService::entry_identity( $guest_email )
				);
				$entry_refusals = $redeemed['refused'];
			}

			foreach ( $required_waiver_ids as $wid ) {
				if ( ! \GatherGrove\Booking\Services\WaiverService::has_valid_signature( $client_id, $wid ) ) {
					$unsigned_waiver_ids[] = $wid;
				}
			}

			if ( ! empty( $unsigned_waiver_ids ) ) {
				if ( $bypass_waiver ) {
					// Instructor walk-in or gifted booking — don't block, but
					// stamp a follow-up flag onto the booking's notes so the
					// studio can collect the waiver before/at the client's
					// next visit.
					$pending_note = sprintf(
						/* translators: 1: bypass context (walk-in / gifted booking), 2: comma-separated waiver post IDs still unsigned. */
						__( '⚠ Waiver pending (%1$s) — unsigned waiver ID(s): %2$s', 'gather-grove-booking' ),
						$bypass_waiver_context,
						implode( ', ', array_map( 'absint', $unsigned_waiver_ids ) )
					);
					$notes = '' === $notes ? $pending_note : $notes . "\n" . $pending_note;
					Logger::warning( 'Booked with waiver pending', [
						'context'    => $bypass_waiver_context,
						'client_id'  => $client_id,
						'class_id'   => $class_id_for_waiver,
						'waiver_ids' => $unsigned_waiver_ids,
					] );
				} else {
					return $this->error_result(
						__( 'Please review and sign the required waiver(s) before booking.', 'gather-grove-booking' ),
						'waiver_required',
						[
							'waiver_ids' => $unsigned_waiver_ids,
							'class_id'   => $class_id_for_waiver,
							// Internal — the REST layer swaps this for an opaque
							// signing token via WaiverService::attach_sign_token()
							// and never returns the raw id to the browser.
							'client_id'  => $client_id,
							// #308: why a presented form entry was refused.
							'entry_refusals' => $entry_refusals,
						]
					);
				}
			}
		}

		// Subject-aware pack gate (Service Packs, #70). A pack is bound to ONE
		// kind of subject: a service_pack redeems only on an appointment for a
		// service it lists, and a class pack / membership never funds an
		// appointment. The appointment controller runs the same check before
		// reserving the slot; this is the engine-level backstop for every
		// caller (admin manual booking, tests, future rails). BOTH rails refuse
		// an expired / exhausted / inactive pack and a pack whose targeting does
		// not cover this subject: the submitted client_package_id is client
		// input, so a stale form (or a crafted request) must never book on it
		// unchecked.
		//
		// Several packs of one package (rule 168, 1.197.0): the submitted id
		// means "pay with this PACKAGE". resolve_booking_pack() gathers every
		// usable row the same owner holds of it, spends them FIFO (soonest
		// expiry, then oldest purchase) and checks the COMBINED count against
		// the group — so a 3-seat group books across a 1-left pack and a
		// 2-left pack, and a form that still names an exhausted pack books on
		// its sibling. Group booking gate (v0.7.65, rule 130) folded in: too
		// few seats across all of them is `insufficient_package_sessions`.
		// Pre-transaction fail-fast; deduct_for_booking() below re-plans under
		// row locks and is the authority. memberships-and-packs
		
		// where client_package_id is always null.
		

		// -----------------------------------------------------------------------
		// Steps 3–8 — DB transaction (concurrency-safe critical section).
		// -----------------------------------------------------------------------

		$booking_id = 0;

		try {

			// Step 3 — Open DB transaction.
			$wpdb->query( 'START TRANSACTION' );

			// Step 4 — Acquire pessimistic row lock.
			$session = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM %i WHERE id = %d FOR UPDATE",
					DbTables::sessions(),
					$session_id
				)
			);

			if ( null === $session ) {
				$wpdb->query( 'ROLLBACK' );
				return $this->error_result( __( 'Session not found.', 'gather-grove-booking' ) );
			}

			// Step 4b — Detect whether this booker already has a seat held
			// via a 'notified' waitlist row for this session. When true,
			// the seat was reserved by WaitlistService::promote_next() and
			// is already counted in seats_taken — the capacity gate must
			// let them through and the increment below must be skipped to
			// avoid double-counting. Matches on client_id OR guest_email
			// so the hold follows the person across guest → logged-in
			// transitions (the email link may land them logged in as the
			// account auto-created at waitlist-join time).
			$has_held_seat = false;

			if ( null !== $client_id && $client_id > 0 ) {
				$has_held_seat = (bool) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT 1 FROM %i
						 WHERE session_id = %d
						   AND client_id  = %d
						   AND status     = 'notified'
						 LIMIT 1",
						DbTables::waitlist(),
						$session_id,
						$client_id
					)
				);
			}

			if ( ! $has_held_seat && '' !== $guest_email ) {
				$has_held_seat = (bool) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT 1 FROM %i
						 WHERE session_id  = %d
						   AND guest_email = %s
						   AND status      = 'notified'
						 LIMIT 1",
						DbTables::waitlist(),
						$session_id,
						$guest_email
					)
				);
			}

			// Step 4c — Authoritative duplicate re-check (concurrency audit).
			// Step 2's pre-flight duplicate check is a non-locking read OUTSIDE
			// this transaction: two simultaneous submits (double-click, two
			// tabs) both pass it, then serialize on the Step 4 session lock and
			// BOTH insert — a duplicate booking, a double-counted seat, and on
			// a card class potentially two charges. Re-check here, AFTER the
			// lock, as a LOCKING read (FOR UPDATE) so it reads the latest
			// committed state rather than this transaction's snapshot — the
			// first submit's committed row is therefore always visible.
			// Also covers 'pending_approval' (Step 2 checks only 'confirmed'):
			// a double-submit on a requires-approval class must not mint two
			// charged pending rows. Failed-payment retries stay allowed (their
			// stuck rows are CARD-pending, excluded below) — an invoice-backed
			// pending row is a real, held seat and still counts (rule 94).
			if ( null !== $client_id && $client_id > 0 ) {
				$dup = (int) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT id FROM %i
						 WHERE session_id = %d
						   AND client_id = %d
						   AND status IN ( 'confirmed', 'pending_approval' )
						   AND NOT ( payment_status = 'pending'
						             AND ( payment_method IS NULL OR payment_method <> 'invoice' ) )
						 LIMIT 1
						 FOR UPDATE",
						DbTables::bookings(),
						$session_id,
						$client_id
					)
				);
				if ( $dup > 0 ) {
					$wpdb->query( 'ROLLBACK' );
					return $this->error_result( __( 'You are already booked for this session.', 'gather-grove-booking' ), 'already_booked' );
				}
			} elseif ( '' !== $guest_email ) {
				$dup = (int) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT id FROM %i
						 WHERE session_id = %d
						   AND guest_email = %s
						   AND status IN ( 'confirmed', 'pending_approval' )
						   AND NOT ( payment_status = 'pending'
						             AND ( payment_method IS NULL OR payment_method <> 'invoice' ) )
						 LIMIT 1
						 FOR UPDATE",
						DbTables::bookings(),
						$session_id,
						$guest_email
					)
				);
				if ( $dup > 0 ) {
					$wpdb->query( 'ROLLBACK' );
					return $this->error_result( __( 'You are already booked for this session.', 'gather-grove-booking' ), 'already_booked' );
				}
			}

			// Step 5 — Re-check capacity inside the transaction (authoritative check).
			// Skipped when the booker has a held seat — the hold already
			// reserves their slot inside seats_taken. Also skipped when the
			// caller passes `bypass_capacity = true` (instructor walk-in
			// override — never exposed to public endpoints). In that case
			// seats_taken may legitimately exceed capacity for this session.
			//
			// Group booking (v0.7.65, rule 130): the group requests
			// $group_size contiguous seats, so the check compares
			// `seats_taken + group_size > capacity`. group_size=1 keeps the
			// original `seats_taken >= capacity` semantics. Group bookings
			// (>1) where capacity is partial-fillable get an explicit error
			// rather than auto-waitlisting — group-waitlist UX is its own
			// piece of work (deferred).
			// Unlimited sessions (capacity 0, ClassService contract) always
			// admit — PHP_INT_MAX keeps the group_size comparison valid.
			// Held-seat groups (rule 130 × rule 91): a waitlist offer holds
			// exactly ONE seat, so an N-seat booking arriving on a hold still
			// needs N-1 more. The gate here and the increment at Step 7 both
			// run on that remainder — before this the whole group rode in on
			// the single hold, skipping the check AND the increment, and left
			// the session over-full by N-1 with seats_taken understated.
			$seats_needed    = $has_held_seat ? $group_size - 1 : $group_size;
			$seats_available = CapacityService::is_unlimited( (int) $session->capacity )
				? PHP_INT_MAX
				: max( 0, (int) $session->capacity - (int) $session->seats_taken );
			if ( ! $bypass_capacity && $seats_needed > 0 && $seats_available < $seats_needed ) {
				$wpdb->query( 'ROLLBACK' );

				if ( $group_size > 1 ) {
					return [
						'status'     => 'capacity',
						'booking_id' => 0,
						'message'    => sprintf(
							/* translators: 1: number of seats requested 2: number of seats actually available */
							_n(
								'You requested %1$d seat but only %2$d remains on this session.',
								'You requested %1$d seats but only %2$d remain on this session.',
								$group_size,
								'gather-grove-booking'
							),
							$group_size,
							$seats_available
						),
						'data'       => [
							'requested'      => $group_size,
							'available'      => $seats_available,
							'capacity_full'  => 0 === $seats_available,
						],
					];
				}

				// Single-seat path — preserve the existing waitlist UX unless the
				// caller opted out. `bypass_waitlist` is server-set only — never
				// trusted from REST input — matching the existing
				// `bypass_capacity` / `bypass_membership_check` pattern.
				if ( ! empty( $args['bypass_waitlist'] ) ) {
					return [
						'status'     => 'capacity',
						'booking_id' => 0,
						'message'    => __( 'This session is full.', 'gather-grove-booking' ),
						'data'       => [
							'available'     => 0,
							'capacity_full' => true,
						],
					];
				}

				$waitlist_service = new WaitlistService();
				$waitlist_id      = $waitlist_service->add_to_waitlist(
					$session_id,
					$client_id,
					$guest_email,
					$guest_name
				);

				return [
					'status'     => 'waitlisted',
					'booking_id' => 0,
					'message'    => __( 'This session is full. You have been added to the waitlist.', 'gather-grove-booking' ),
					'data'       => [ 'waitlist_id' => $waitlist_id ],
				];
			}

			// Step 6 — Seat is available. Insert the booking row.

			// Determine payment status at insert time.
			$class_id = (int) $session->class_id;

			// Admin manual bookings explicitly pass payment_status='comp' or 'paid'
			// and should never be reclassified by the auto-detect logic below.
			$explicit_status    = isset( $args['payment_status'] ) ? sanitize_key( $args['payment_status'] ) : '';
			$is_admin_override  = in_array( $explicit_status, [ 'comp', 'paid' ], true );

			// Rule 33: when paying with an owned package credit, force
			// payment_method AND booking_type to 'package' regardless of
			// what the JS sent. The frontend booking JS does not send
			// booking_type, so without this override the column defaults
			// to 'dropin' and corrupts type-based reporting.
			if ( ! empty( $client_package_id ) && $client_package_id > 0 ) {
				$booking_type   = 'package';
				$payment_method = 'package';
			}

			if ( $is_admin_override ) {
				$payment_status = $explicit_status;
			} elseif ( ! empty( $client_package_id ) && $client_package_id > 0 ) {
				// Package bookings are always free.
				$payment_status = 'free';
			} elseif ( 'package' === $payment_method ) {
				$payment_status = 'free';
			} elseif ( 'balance' === $payment_method ) {
				// Pay-with-balance bookings settle inline below via
				// BalanceService::debit_within_tx(). At INSERT time we
				// optimistically mark 'paid' — the in-transaction debit
				// either succeeds (in which case the status stays correct)
				// or fails (in which case the whole transaction ROLLBACKs).
				$payment_status = 'paid';
			} elseif ( 'balance_and_card' === $payment_method ) {
				// Split payment (rule 126 + rule 85): the card portion was
				// charged synchronously by BookingsController BEFORE this call
				// (charge-then-book); the balance portion is debited inline in
				// Step 7b. The row records the FULL price as amount_paid with the
				// card PaymentIntent as transaction_id. Settled at insert.
				$payment_status = 'paid';
			} elseif ( 'stripe' === $payment_method ) {
				// Will be updated to 'completed' after Stripe confirms.
				$payment_status = 'pending';
			} elseif ( PayAtDoor::METHOD === $payment_method ) {
				// No gateway: the price is owed and collected in person (#254).
				// 'unpaid', never 'pending' — the stale-pending sweepers would
				// release the seat after 15 minutes.
				$payment_status = PayAtDoor::STATUS;
				$amount_paid    = 0.00;
			} elseif ( empty( $payment_method ) ) {
				$payment_status = 'free';
			} else {
				$payment_status = 'pending';
			}

			// Override for $0 sessions regardless of payment method — except
			// when the admin has explicitly set payment_status (comp / paid).
			//
			// Subject-aware (rule 127): a service-bound appointment session has
			// class_id = 0, so reading gg_class_price_dropin here saw '' → 0.0 and
			// stamped EVERY paid appointment free/confirmed at insert — the
			// payment-confirmed action (and the client + instructor emails)
			// fired before the card was ever charged, amount_paid recorded the
			// full price with nothing collected, and an abandoned card left a
			// "paid" booking holding the slot. Read the subject's own price.
			//
			// An amount the studio typed is exempt too: admin "Book + Send
			// Invoice" (the invoice amount rides as total_amount) and the admin
			// studio-credit debit. A course-priced class has no drop-in price,
			// so this rule rewrote an invoiced booking to free/free: the invoice
			// went out, the booking read "Free", and paying it changed nothing
			// the studio could see (1.187.0).
			$explicit_amount = null !== $total_amount
				&& $total_amount > 0
				&& in_array( (string) $payment_method, [ 'invoice', 'balance' ], true );
			if ( ! $is_admin_override && ! $explicit_amount ) {
				$subject_for_price = $this->resolve_booking_subject( $session );
				$price_meta_key    = 'service' === $subject_for_price['kind'] ? 'gg_service_price' : 'gg_class_price_dropin';
				$subject_price     = 'service' === $subject_for_price['kind']
					? Slots\ServiceLengths::price_for_session( (int) $subject_for_price['post_id'], (string) $session->start_datetime, (string) $session->end_datetime )
					: (float) get_post_meta( $subject_for_price['post_id'], $price_meta_key, true );
				// A sliding-scale subject's listed price says nothing about what
				// this booking costs (rule 135): a $0-listed donation service
				// or class can still be paid for. The rails decide free there.
				$is_sliding = 'service' === $subject_for_price['kind']
					? \GatherGrove\Booking\Utilities\ServicePrice::is_sliding( (int) $subject_for_price['post_id'] )
					: \GatherGrove\Booking\Utilities\ClassPrice::is_pwyw( (int) $subject_for_price['post_id'] );
				if ( ( 0.0 === $subject_price && 'package' !== $payment_method && ! $is_sliding )
					|| ( $is_sliding && 'free' === $payment_method ) ) {
					$payment_status = 'free';
					$payment_method = 'free';
				} elseif ( PayAtDoor::METHOD === $payment_method && null === $total_amount ) {
					// The amount owed is what "$X due" and Mark Settled read.
					$total_amount = $subject_price;
				}
			}

			// Demo Mode runtime gate (Phase 4a). Supersedes everything the
			// resolution above decided: a demo booking is always comp — never
			// touches Stripe, a package credit, or a stored balance — and is
			// stamped is_demo=1 on the row below. Nulling client_package_id here
			// keeps the rule-33 package-force (already run) inert at the
			// post-commit package-deduct (Step 9), and forcing payment_method to
			// 'comp' makes the Step 7b balance debit a no-op.
			if ( $is_demo ) {
				$client_package_id = null;
				$booking_type      = 'dropin';
				$payment_method    = 'comp';
				$payment_status    = 'comp';
				$transaction_id    = 'comp';
				$amount_paid       = 0.00;
			}

			// Approval gate (rule 125). When the subject (class OR service)
			// has *_requires_approval=1 and the caller hasn't bypassed
			// the gate (admin manual booking), the booking lands in
			// 'pending_approval' status. Payment still settles normally;
			// the instructor / admin approves or rejects post-hoc and the
			// status flips on that action.
			$subject_for_approval     = $this->resolve_booking_subject( $session );
			$class_id_for_approval    = $subject_for_approval['post_id'];
			$approval_meta_key        = $subject_for_approval['meta_prefix'] . 'requires_approval';
			$requires_approval        = ! $bypass_approval
				&& ! $is_demo
				&& 1 === (int) get_post_meta( $class_id_for_approval, $approval_meta_key, true );

			$booking_status = $requires_approval ? 'pending_approval' : 'confirmed';

			$booking_data = [
				'uuid'               => Uuid::generate(),
				'session_id'         => $session_id,
				'client_id'          => $client_id,
				'guest_name'         => '' !== $guest_name  ? $guest_name  : null,
				'guest_email'        => '' !== $guest_email ? $guest_email : null,
				'guest_phone'        => '' !== $guest_phone ? $guest_phone : null,
				'booking_type'       => $booking_type,
				'client_package_id'  => $client_package_id,
				'group_size'         => $group_size,
				'amount_paid'        => number_format( $amount_paid, 2, '.', '' ),
				'total_amount'       => null === $total_amount ? null : number_format( $total_amount, 2, '.', '' ),
				'payment_status'     => $payment_status,
				'payment_method'     => $payment_method ?: null,
				'transaction_id'     => $transaction_id ?: null,
				'status'             => $booking_status,
				'is_demo'            => $is_demo ? 1 : 0,
				'notes'              => '' !== $notes ? $notes : null,
				'tnc_accepted'       => $tnc_accepted,
				'intake_entry_uuid'  => '' !== $intake_entry_uuid_verified ? $intake_entry_uuid_verified : null,
				'created_at'         => current_time( 'mysql', true ), // UTC
				'updated_at'         => current_time( 'mysql', true ),
			];

			// Alt payment method (spec §3). Only on a row that really landed as
			// owed at the door — a demo / free / comp resolution above leaves
			// nothing to pay, by Venmo or otherwise. Keyed only when set, so a
			// site mid-upgrade (column not added yet) still books normally.
			if ( null !== $pay_via && PayAtDoor::METHOD === $payment_method && PayAtDoor::STATUS === $payment_status ) {
				$booking_data['pay_via'] = $pay_via;
			}

			$insert_result = $wpdb->insert( DbTables::bookings(), $booking_data );

			if ( false === $insert_result ) {
				$wpdb->query( 'ROLLBACK' );
				Logger::error( 'Booking INSERT failed', [
					'session_id' => $session_id,
					'client_id'  => $client_id,
					'error'      => $wpdb->last_error,
				] );
				return $this->error_result( __( 'Booking could not be saved. Please try again.', 'gather-grove-booking' ) );
			}

			$booking_id = (int) $wpdb->insert_id;

			// Step 7 — Increment seats_taken atomically.
			// Skipped when the booker already has a held seat (notified
			// waitlist row) — WaitlistService::promote_next() incremented
			// seats_taken at offer time, so incrementing again here would
			// double-count and push the session past capacity. The paired
			// accept_for_client() call in post-commit flips the notified
			// row to 'accepted', keeping the
			//   seats_taken = confirmed_bookings + notified_rows
			// invariant intact.
			if ( $seats_needed > 0 ) {
				// Group booking (v0.7.65): increment by group_size, not 1.
				// On a held seat the hold already counts one of them, so only
				// the remainder (group_size - 1) is added — see Step 5.
				$update_result = $wpdb->query(
					$wpdb->prepare(
						"UPDATE %i
						 SET seats_taken = seats_taken + %d,
						     updated_at  = UTC_TIMESTAMP()
						 WHERE id = %d",
						DbTables::sessions(),
						$seats_needed,
						$session_id
					)
				);

				if ( false === $update_result ) {
					$wpdb->query( 'ROLLBACK' );
					Logger::error( 'seats_taken UPDATE failed', [
						'session_id' => $session_id,
						'booking_id' => $booking_id,
						'error'      => $wpdb->last_error,
					] );
					return $this->error_result( __( 'Booking could not be completed. Please try again.', 'gather-grove-booking' ) );
				}
			}

			// Step 7-guests — Me + Guests fan-out (rule 130 extension). One $0
			// child row per named guest, linked via parent_booking_id, status
			// mirroring the parent (incl. pending_approval). group_size=0 keeps
			// the seat audit invariant: the parent's group_size already accounts
			// for every seat. Same-transaction so a mid-fanout failure rolls the
			// whole group back. Guests require a resolved buyer client row (the
			// household_parent_id anchor); an unresolved buyer skips the fan-out
			// rather than failing the paid booking.
			$guest_seats = [];
			if ( ! empty( $guests ) && null !== $client_id && $client_id > 0 && $group_size > 1 ) {
				$guests = array_slice( $guests, 0, $group_size - 1 );

				foreach ( $guests as $guest ) {
					$guest_client_id = \GatherGrove\Booking\Services\ClientService::create_guest_attendee(
						(int) $client_id,
						$guest['name'],
						$guest['email']
					);

					if ( is_wp_error( $guest_client_id ) ) {
						$wpdb->query( 'ROLLBACK' );
						return $this->error_result( $guest_client_id->get_error_message() );
					}

					// Guests are never present at checkout — flag their unsigned
					// waivers on the child row (same note contract as walk-ins);
					// the guest signs via the emailed link or at the door.
					$guest_notes        = null;
					$guest_unsigned_ids = \GatherGrove\Booking\Services\WaiverService::unsigned_waiver_ids_for(
						(int) $guest_client_id,
						$class_id_for_approval
					);
					if ( ! empty( $guest_unsigned_ids ) ) {
						$guest_notes = sprintf(
							/* translators: %s: comma-separated waiver IDs */
							__( '⚠ Waiver pending (guest seat) — unsigned waiver ID(s): %s', 'gather-grove-booking' ),
							implode( ', ', array_map( 'intval', $guest_unsigned_ids ) )
						);
					}

					$child_inserted = $wpdb->insert(
						DbTables::bookings(),
						[
							'uuid'              => Uuid::generate(),
							'session_id'        => $session_id,
							'client_id'         => (int) $guest_client_id,
							'parent_booking_id' => $booking_id,
							'booking_type'      => 'dropin',
							'group_size'        => 0, // Seat is accounted on the parent.
							'amount_paid'       => 0.00,
							'payment_status'    => 'paid',
							'payment_method'    => 'group',
							'transaction_id'    => 'group:' . $booking_id,
							'status'            => $booking_status,
							'is_demo'           => $is_demo ? 1 : 0,
							'notes'             => $guest_notes,
							'created_at'        => current_time( 'mysql', true ),
							'updated_at'        => current_time( 'mysql', true ),
						]
					);

					if ( false === $child_inserted ) {
						$wpdb->query( 'ROLLBACK' );
						Logger::error( 'Guest seat INSERT failed mid-fanout', [
							'parent_booking_id' => $booking_id,
							'guest_client_id'   => $guest_client_id,
							'error'             => $wpdb->last_error,
						] );
						return $this->error_result( __( 'Booking could not be saved. Please try again.', 'gather-grove-booking' ) );
					}

					$guest_seats[] = [
						'booking_id'   => (int) $wpdb->insert_id,
						'client_id'    => (int) $guest_client_id,
						'name'         => $guest['name'],
						'email'        => $guest['email'],
						'unsigned_ids' => $guest_unsigned_ids,
					];
				}
			}

			// Step 7a — Session-credit consume (spec §5.2). After the seat is
			// held, within the SAME transaction, try to draw a session credit
			// (FIFO-by-expiry) for this client + the session's class type. On
			// success the booking is credit-paid: record the lot id on the row,
			// mark it free/session_credit, zero the amount, and skip every
			// downstream charge (balance debit, package deduct).
			//
			// Only attempted for the "would otherwise be charged" path: a real
			// client, not demo, not a package booking, and not an admin
			// comp/paid override (those are deliberate explicit states). A $0
			// free drop-in already needs no payment, so consuming a credit on
			// it would waste an entitlement — skip when already free.
			//
			// Never when other money already answers for this booking (audit
			// 2026-11 C1): the caller says so with `skip_session_credit` (a
			// card charged before this call), or the booking is billed by an
			// invoice. And never for more than one seat: a credit is one seat,
			// so it cannot turn a group booking free — those seats are paid
			// the way the booker chose and the credit stays on file.
			$session_credit_id = null;
			$credit_eligible   =
				null !== $client_id && $client_id > 0
				&& ! $is_demo
				&& ! $is_admin_override
				&& ! $skip_session_credit
				&& $group_size <= 1
				&& empty( $guests )
				&& ( null === $client_package_id || $client_package_id <= 0 )
				&& 'package' !== $payment_method
				&& 'invoice' !== $payment_method
				&& 'free' !== $payment_status;

			if ( $credit_eligible ) {
				$class_type_id = $this->resolve_session_class_type_id( $session );
				if ( $class_type_id > 0 ) {
					$consumed_lot_id = \GatherGrove\Booking\Services\SessionCreditService::consume_within_tx(
						(int) $client_id,
						$class_type_id
					);

					if ( null !== $consumed_lot_id ) {
						$session_credit_id = $consumed_lot_id;

						$credit_update = $wpdb->update(
							DbTables::bookings(),
							[
								'session_credit_id' => $session_credit_id,
								'payment_status'    => 'free',
								'payment_method'    => 'session_credit',
								'amount_paid'       => number_format( 0, 2, '.', '' ),
								'updated_at'        => current_time( 'mysql', true ),
							],
							[ 'id' => $booking_id ],
							[ '%d', '%s', '%s', '%s', '%s' ],
							[ '%d' ]
						);

						if ( false === $credit_update ) {
							$wpdb->query( 'ROLLBACK' );
							Logger::error( 'Booking session-credit settle UPDATE failed', [
								'booking_id'        => $booking_id,
								'session_credit_id' => $session_credit_id,
								'error'             => $wpdb->last_error,
							] );
							return $this->error_result( __( 'Booking could not be completed. Please try again.', 'gather-grove-booking' ) );
						}

						// The booking is now credit-paid; reflect that in the
						// in-memory values the post-commit steps key off so the
						// balance debit + package deduct are skipped and the
						// confirmation email still fires (free is settled).
						$payment_status = 'free';
						$payment_method = 'session_credit';
						$amount_paid    = 0.00;
					}
				}
			}

			// Step 7b — Pay-with-balance debit (Stage 2.C / rule 126).
			// Runs INSIDE the booking transaction via debit_within_tx()
			// so insufficient balance rolls back the booking + seat
			// increment atomically. The transaction log row is written
			// post-commit so a logging failure can never roll back a
			// successful debit (rule 7).
			$pay_with_balance_debit = null;
			// Resolve the debit target: the explicit balance_client_id (a household
			// payer spending their own balance on a member, rule 126 / spec §4.2)
			// or, by default, the booked client paying from their own balance.
			$debit_client_id = $balance_client_id ?? $client_id;
			// Split payment (rule 85) is a balance debit too — of the explicit
			// balance portion the controller sized to the available credit, with
			// the card already covering the remainder.
			$is_split_payment = ( 'balance_and_card' === $payment_method );
			if ( 'balance' === $payment_method || $is_split_payment ) {
				if ( null === $debit_client_id || $debit_client_id <= 0 ) {
					$wpdb->query( 'ROLLBACK' );
					return $this->error_result( __( 'Pay with balance requires a logged-in client account.', 'gather-grove-booking' ) );
				}

				// Pure balance debits the full booking amount; a split debits
				// only the balance portion (the card portion is already charged).
				$debit_amount = $is_split_payment
					? (float) ( $balance_debit_amount ?? 0.0 )
					: $amount_paid;

				if ( $debit_amount <= 0 ) {
					$wpdb->query( 'ROLLBACK' );
					return $this->error_result( __( 'Pay with balance requires a non-zero booking amount.', 'gather-grove-booking' ) );
				}

				if ( $is_split_payment ) {
					// Split never overdrafts — the card covered the shortfall, so
					// the balance portion is sized to exactly what's available. If
					// the balance was drained between the controller's read and this
					// locked debit, this fails and the whole booking rolls back; the
					// controller then refunds the card (rule 85).
					$allow_overdraft = false;
				} else {
					// Stage 2.D: subject-level "book now, pay later" toggle
					// (rule 126). When enabled, the debit is allowed to drive
					// the balance negative; otherwise insufficient balance
					// rolls back the whole booking transaction. Reads
					// gg_class_allow_balance_overdraft for class sessions,
					// gg_service_allow_balance_overdraft for service-bound
					// sessions (rule 127).
					$subject_for_overdraft = $this->resolve_booking_subject( $session );
					$allow_overdraft = (bool) get_post_meta(
						$subject_for_overdraft['post_id'],
						$subject_for_overdraft['meta_prefix'] . 'allow_balance_overdraft',
						true
					);
				}

				$pay_with_balance_debit = \GatherGrove\Booking\Services\BalanceService::debit_within_tx(
					$debit_client_id,
					$debit_amount,
					[
						'booking_id'      => $booking_id,
						'allow_overdraft' => $allow_overdraft,
					]
				);

				if ( 'ok' !== ( $pay_with_balance_debit['status'] ?? '' ) ) {
					$wpdb->query( 'ROLLBACK' );
					return $this->error_result( (string) $pay_with_balance_debit['message'] );
				}
			}

			// Step 8 — Commit the transaction.
			$wpdb->query( 'COMMIT' );

		} catch ( \Throwable $e ) {
			// On any exception inside the critical section, roll back and surface the error.
			$wpdb->query( 'ROLLBACK' );
			Logger::error( 'Booking transaction failed', [
				'session_id' => $session_id,
				'client_id'  => $client_id,
				'error'      => $e->getMessage(),
			] );
			return $this->error_result( __( 'An unexpected error occurred. Please try again.', 'gather-grove-booking' ) );
		}

		// -----------------------------------------------------------------------
		// Step 9 — POST-COMMIT actions (must never run inside the transaction).
		// -----------------------------------------------------------------------

		// Log the balance debit audit row (rule 7: side effects outside
		// the DB transaction). The balance change itself was durable at
		// COMMIT; this just writes the gg_transactions audit entry.
		if ( null !== $pay_with_balance_debit && ( $balance_client_id ?? $client_id ) ) {
			\GatherGrove\Booking\Services\BalanceService::log_balance_transaction(
				(int) ( $balance_client_id ?? $client_id ),
				$pay_with_balance_debit,
				'debit',
				sprintf(
					/* translators: %d: booking ID */
					__( 'Booking payment #%d', 'gather-grove-booking' ),
					$booking_id
				),
				// Record the booked member when a payer funded the booking, so
				// the audit row makes the cross-account spend explicit.
				( null !== $balance_client_id && $balance_client_id !== $client_id )
					? [ 'booking_id' => $booking_id, 'booked_client_id' => $client_id ]
					: [ 'booking_id' => $booking_id ]
			);
		}

		// If this booker had a 'waiting' or 'notified' waitlist row for this
		// session, mark it accepted so it drops off the admin waitlist panel
		// and the client's "My Waitlist" dashboard section. accept_for_client
		// tries client_id first, then falls back to guest_email — covers
		// guest-waitlist → authenticated-booking transitions and token-
		// verified guest bookings where the client_id was resolved at
		// Step 1b but the original waitlist row was email-only.
		//
		// Runs BEFORE the package deduction below on purpose: if that deduction
		// fails and the booking is released, the held seat must already have
		// been converted into this booking so the release returns it cleanly.
		( new WaitlistService() )->accept_for_client(
			$session_id,
			null !== $client_id ? (int) $client_id : 0,
			$booking_id,
			$guest_email
		);

		// Deduct from package if applicable — also post-commit per CLAUDE.md.
		// Group booking (v0.7.65, rule 130): debit N sessions for an N-seat
		// booking. Rule 168: deduct_for_booking() debits the client's packs of
		// this package FIFO in one locked transaction, spanning packs when the
		// first cannot cover the group, and records each pack's share in
		// gg_package_draws. The package gate above already validated the
		
		// PackageService is stripped from the free build and client_package_id is
		// always null there (no package payment option), so the call is guarded.
		//
		// A refused deduction is a HARD failure: the WHERE in deduct_session()
		// is the authoritative check (row still active, still owned, still has
		// group_size sessions) and losing that race — two bookings draining
		// the same pack at once, a pack expired between gate and commit —
		// used to leave a confirmed, "package-paid" seat that no pack ever
		// paid for. Release the seat silently (the booker sees the error
		// inline) and keep the pack untouched: nothing was debited, so the
		// restore path must not hand sessions back.
		

		// Notify listeners (seat is held; instructor notifications, admin
		// suppressor transients, etc. hook here regardless of payment outcome).
		do_action( 'gather_grove_booking_confirmed', $booking_id, $session_id, $client_id ?? 0 );

		// Each named guest's seat exists too (rule 182 follow-up): the same
		// per-seat event, so the lobby roster, caches and the ecosystem bridge
		// see the person in it. It settles with the parent (SeatEvents).
		foreach ( $guest_seats as $seat ) {
			SeatEvents::held( (int) $seat['booking_id'], $session_id, (int) $seat['client_id'] );
		}

		// Approval workflow (rule 125): pending_approval bookings DO settle
		// payment normally (caller's payment_status reflects that) but the
		// client-facing confirmation email is deferred — payment_confirmed
		// fires later from ApprovalService::approve() once the instructor /
		// admin clicks Approve. Until then we fire a separate
		// pending_approval action which NotificationService maps to the
		// instructor approval-request email.
		if ( 'pending_approval' === $booking_status ) {
			do_action(
				'gather_grove_booking_pending_approval',
				$booking_id,
				$session_id,
				$client_id ?? 0,
				$class_id_for_approval
			);
		} elseif ( in_array( $payment_status, [ 'free', 'comp', 'paid', 'completed', PayAtDoor::STATUS ], true ) ) {
			// For bookings that are already settled at insert time
			// (package/free/comp/paid), fire the payment-confirmed action
			// immediately so the confirmation email goes out. A pay-at-the-
			// door booking (#254) is final at insert too — nothing online will
			// ever confirm it — so it confirms here, and its email says what
			// is due. Stripe drop-in
			// bookings are inserted with payment_status='pending' and fire
			// this later — from the webhook on payment_intent.succeeded, or
			// from BookingsController when a pre-confirmed payment_intent_id
			// is supplied.
			do_action(
				'gather_grove_booking_payment_confirmed',
				$booking_id,
				$session_id,
				$client_id ?? 0,
				$payment_status
			);

			// Bundle-handshakes §2.8 activity stream — `session.booked`
			// fires alongside the payment-confirmed hook so subscribers see
			// the same trigger that drives client-confirmation emails.
			ActivityEmitter::session_booked(
				ActivityEmitter::resolve_user_id_from_client_id( $client_id ?? 0 ),
				$session_id,
				$booking_id
			);
		}

		// Me + Guests: announce each named guest seat (rule 7 — post-commit).
		// NotificationService sends the guest their "you've been added" email
		// (with a waiver signing link when one is pending and an email exists).
		// Approval-gated bookings defer this until ApprovalService::approve()
		// flips the group — a guest must not hear about a seat the studio may
		// still reject.
		if ( 'pending_approval' !== $booking_status ) {
			foreach ( $guest_seats as $seat ) {
				do_action(
					'gather_grove_guest_seat_created',
					$seat['booking_id'],
					$seat['client_id'],
					$booking_id,
					$session_id
				);
			}
		}

		// -----------------------------------------------------------------------
		// Step 10 — Return success.
		// -----------------------------------------------------------------------

		$booking_row = Booking::find( $booking_id );

		$data = $booking_row ? (array) $booking_row : [];
		if ( ! empty( $guest_seats ) ) {
			$data['guest_seats'] = array_map(
				static fn( array $seat ): array => [
					'booking_id' => $seat['booking_id'],
					'name'       => $seat['name'],
				],
				$guest_seats
			);
		}

		// Approval honesty (audit D1 F6): a requires-approval booking must
		// not be reported "confirmed" — the booker was previously told
		// "Booking confirmed." while the row sat pending_approval, making a
		// later rejection+refund a surprise. Callers treat both values as
		// success; only the messaging differs.
		if ( 'pending_approval' === $booking_status ) {
			return [
				'status'     => 'pending_approval',
				'booking_id' => $booking_id,
				'message'    => sprintf(
					/* translators: 1: the studio's word for a class, lowercase (e.g. "class"), 2: the studio with its determiner (e.g. "the studio"), or its name alone when the studio is a name (e.g. "Alana") */
					__( 'Booking received — this %1$s requires approval from %2$s. You\'ll get an email as soon as it\'s reviewed.', 'gather-grove-booking' ),
					mb_strtolower( \GatherGrove\Booking\Utilities\LabelHelper::class_singular() ),
					\GatherGrove\Booking\Utilities\LabelHelper::studio_ref( 'the' )
				),
				'data'       => $data,
			];
		}

		return [
			'status'     => 'confirmed',
			'booking_id' => $booking_id,
			'message'    => __( 'Booking confirmed.', 'gather-grove-booking' ),
			'data'       => $data,
		];
	}

	// ---------------------------------------------------------------------------
	// Cancellation
	// ---------------------------------------------------------------------------

	/**
	 * Cancels a confirmed booking and opens the seat for the next waitlisted person.
	 *
	 * Uses a DB transaction wrapping the booking status update and the atomic
	 * seats_taken decrement.  Post-commit: fires the cancellation action and
	 * calls WaitlistService::promote_next().
	 *
	 * @param int    $booking_id       Booking to cancel.
	 * @param string $reason           Optional human-readable cancellation reason.
	 * @param int    $cancelled_by     WP user ID of the staff member, or 0 for self-cancel.
	 * @param bool   $promote_waitlist Advance the waitlist for the freed seat(s).
	 *                                 Default true. StalePendingReleaser passes
	 *                                 false on the booking-time retry path: the
	 *                                 seat belongs to the retry, not the queue.
	 * @param array  $opts             Rule 184: `refund_to` — the client's pick
	 *                                 ('credit' | 'card') when the refund terms
	 *                                 let the client choose; ignored otherwise.
	 *
	 * @return bool  True on success, false on failure.
	 */
	public function cancel_booking( int $booking_id, string $reason = '', int $cancelled_by = 0, bool $promote_waitlist = true, array $opts = [] ): bool {
		return $this->run_cancellation( $booking_id, $reason, $cancelled_by, 'cancelled', $promote_waitlist, $opts );
	}

	/**
	 * Retires a booking as a LATE cancel — the seat is released, the money is not.
	 *
	 * Rule 156. Same transactional core as cancel_booking() with two policy
	 * differences that are the whole point of the distinction:
	 *
	 *   - terminal status is `late_cancel`, not `cancelled`. Reporting counts
	 *     `late_cancel` alongside attended/no_show as a consumed slot, whereas
	 *     `cancelled` is excluded — a late cancel still "used" the booking.
	 *   - the session credit is NOT refunded. Cancelling inside the window
	 *     forfeits the credit; that is the studio's late-cancel policy and the
	 *     reason the two paths exist at all.
	 *
	 * Card money is untouched either way — neither path issues a card refund.
	 * Studio credit follows the pack rule (1.183.0): returned on a timely
	 * cancel, forfeited on a late one — see restore_entitlements().
	 *
	 * @param int    $booking_id       Booking to retire.
	 * @param string $reason           Optional human-readable reason.
	 * @param int    $cancelled_by     WP user ID of the staff member, or 0.
	 * @param bool   $promote_waitlist Advance the waitlist for the freed seat(s). Default true.
	 * @param array  $opts             Rule 184: `late_refund` (bool) — a CLIENT's
	 *                                 own late cancel: under a late-cancel fee
	 *                                 the rest of the money comes back;
	 *                                 `refund_to` — the client's pick.
	 *                                 Rule 187 (staff marking Late Cancel —
	 *                                 LateCancelMoney::staff_opts()):
	 *                                 `staff_money` 'terms' | 'none' | 'full',
	 *                                 `staff_refund_to` 'credit' | 'card' | null
	 *                                 (null = the terms' method), `by_staff`.
	 *
	 * @return bool  True on success, false on failure.
	 */
	public function late_cancel_booking( int $booking_id, string $reason = '', int $cancelled_by = 0, bool $promote_waitlist = true, array $opts = [] ): bool {
		return $this->run_cancellation( $booking_id, $reason, $cancelled_by, 'late_cancel', $promote_waitlist, $opts );
	}

	/**
	 * Shared transactional core behind cancel_booking() and late_cancel_booking().
	 *
	 * @param int    $booking_id       Booking to retire.
	 * @param string $reason           Optional human-readable reason.
	 * @param int    $cancelled_by     WP user ID of the staff member, or 0.
	 * @param string $terminal_status  'cancelled' | 'late_cancel'.
	 * @param bool   $promote_waitlist Advance the waitlist for the freed seat(s).
	 * @param array  $opts             See cancel_booking() / late_cancel_booking().
	 *
	 * @return bool  True on success, false on failure.
	 */
	private function run_cancellation( int $booking_id, string $reason, int $cancelled_by, string $terminal_status, bool $promote_waitlist = true, array $opts = [] ): bool {
		global $wpdb;

		if ( $booking_id <= 0 ) {
			return false;
		}

		if ( ! in_array( $terminal_status, [ 'cancelled', 'late_cancel' ], true ) ) {
			Logger::error( 'run_cancellation: invalid terminal status', [
				'booking_id'      => $booking_id,
				'terminal_status' => $terminal_status,
			] );
			return false;
		}

		$is_late = 'late_cancel' === $terminal_status;

		// Pre-flight check — booking must exist and still hold its seat.
		// 'pending_approval' holds a seat exactly as 'confirmed' does (rule
		// 125), so it is cancellable here too: a card that failed on a
		// requires-approval class used to leave a row nothing could release —
		// not the 15-minute sweep, not the controller's own fallback cancel —
		// and the seat was held until someone rejected it by hand.
		$booking = Booking::find( $booking_id );

		if ( null === $booking ) {
			Logger::error( 'cancel_booking: booking not found', [ 'booking_id' => $booking_id ] );
			return false;
		}

		if ( ! in_array( (string) $booking->status, [ 'confirmed', 'pending_approval' ], true ) ) {
			Logger::error( 'cancel_booking: booking is not confirmed', [
				'booking_id' => $booking_id,
				'status'     => $booking->status,
			] );
			return false;
		}

		$session_id = (int) $booking->session_id;

		// Seats added to this booking later (rule 182) carry their OWN payment
		// (a card share, a credit debit, a pack draw) — unlike an original
		// guest seat, whose money sits on this row. Read them before the
		// cascade so their money can be returned the same way this row's is.
		$paid_children = empty( $booking->parent_booking_id ) ? $this->paid_children( $booking_id ) : [];
		// Every seat the cascade below releases fires its own cancel event
		// afterwards (SeatEvents::released()) — each one fired its own
		// booking_confirmed when it was written.
		$cascaded_seats = empty( $booking->parent_booking_id ) ? $this->live_children( $booking_id ) : [];

		try {

			$wpdb->query( 'START TRANSACTION' );

			// Update booking status — record who cancelled and why.
			$updated = $wpdb->update(
				DbTables::bookings(),
				[
					'status'               => $terminal_status,
					'cancellation_reason'  => sanitize_textarea_field( $reason ),
					'cancelled_at'         => current_time( 'mysql', true ),
					'updated_at'           => current_time( 'mysql', true ),
				],
				[ 'id' => $booking_id ]
			);

			if ( false === $updated ) {
				$wpdb->query( 'ROLLBACK' );
				Logger::error( 'cancel_booking: booking UPDATE failed', [
					'booking_id' => $booking_id,
					'error'      => $wpdb->last_error,
				] );
				return false;
			}

			// Me + Guests cascades (rule 130 extension).
			$is_guest_child = ! empty( $booking->parent_booking_id );

			if ( $is_guest_child ) {
				// Cancelling ONE guest seat: its seat is accounted in the
				// PARENT's group_size, so hand it back there — the seat
				// decrement below restores exactly 1 (max(1, group_size=0)),
				// and shrinking the parent keeps a later parent-cancel from
				// over-restoring. Floor of 1 = the buyer's own seat.
				// No automatic money/package return on a freed guest seat
				// (v1) — the studio refunds at its discretion.
				$wpdb->query(
					$wpdb->prepare(
						"UPDATE %i
						 SET group_size = GREATEST( 1, group_size - 1 ),
						     updated_at = UTC_TIMESTAMP()
						 WHERE id = %d",
						DbTables::bookings(),
						(int) $booking->parent_booking_id
					)
				);
			} else {
				// Cancelling the buyer's (parent) booking: named guests can't
				// attend a booking that no longer exists — cascade the child
				// rows. Status-only: the parent's group_size restore below
				// returns EVERY seat. Each child then fires its own silent
				// cancel event after the parent's (SeatEvents::released() —
				// the buyer's own notification covers the group; the
				// waitlist promotes off the parent's freed seats).
				// Children inherit the parent's terminal status so a late cancel
				// doesn't leave the group half-cancelled / half-late-cancelled.
				$wpdb->query(
					$wpdb->prepare(
						"UPDATE %i
						 SET status = %s,
						     cancellation_reason = %s,
						     cancelled_at = %s,
						     updated_at = %s
						 WHERE parent_booking_id = %d
						   AND status IN ( 'confirmed', 'pending_approval' )",
						DbTables::bookings(),
						$terminal_status,
						__( 'Group booking cancelled', 'gather-grove-booking' ),
						current_time( 'mysql', true ),
						current_time( 'mysql', true ),
						$booking_id
					)
				);
			}

			// Decrement seats_taken atomically; GREATEST prevents going below 0.
			// Group booking (v0.7.65, rule 130): cancellation restores ALL
			// seats from this booking — single row covers the whole group.
			// Pre-v0.7.65 rows default to group_size=1 (column default), so
			// existing bookings decrement by 1 unchanged. A guest child row
			// (group_size=0) restores exactly 1 via the max() floor.
			$group_size_to_restore = max( 1, (int) ( $booking->group_size ?? 1 ) );
			// 🚨 CASE, not a GREATEST() clamp: seats_taken is UNSIGNED,
			// and MySQL errors on the subtraction before GREATEST can clamp it
			// (ERROR 1690), so a drifted count made the cancel fail. See
			// tests/unit/UnsignedDecrementTest.php.
			$decremented = $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i
					 SET seats_taken = CASE WHEN seats_taken > %d THEN seats_taken - %d ELSE 0 END,
					     updated_at  = UTC_TIMESTAMP()
					 WHERE id = %d",
					DbTables::sessions(),
					$group_size_to_restore,
					$group_size_to_restore,
					$session_id
				)
			);

			if ( false === $decremented ) {
				$wpdb->query( 'ROLLBACK' );
				Logger::error( 'cancel_booking: seats_taken decrement failed', [
					'booking_id' => $booking_id,
					'session_id' => $session_id,
					'error'      => $wpdb->last_error,
				] );
				return false;
			}

			$wpdb->query( 'COMMIT' );

		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );
			Logger::error( 'cancel_booking: transaction failed', [
				'booking_id' => $booking_id,
				'session_id' => $session_id,
				'error'      => $e->getMessage(),
			] );
			return false;
		}

		// The booking's refund terms (rule 184 — RefundTerms is the one
		// resolver): where money goes, and on a late cancel whether part of it
		// comes back. On time = all of it; late = nothing, unless the terms
		// keep a late-cancel fee AND this is the client's own cancel
		// (late_refund) — then (100 − fee)% of the money comes back.
		//
		// Staff marking a late cancel (rule 187, LateCancelMoney) choose:
		// per refund terms (the client's own late-cancel answer), no refund,
		// or a full refund — a goodwill override that returns everything an
		// on-time cancel would, the pack session and class credit included.
		$terms       = RefundTerms::for_booking( $booking );
		$staff_money = $is_late && isset( $opts['staff_money'] ) ? LateCancelMoney::sanitize( (string) $opts['staff_money'] ) : null;
		$destination = RefundTerms::destination( $terms, isset( $opts['refund_to'] ) ? (string) $opts['refund_to'] : null );
		// Staff may name the method (rule 187): a late-cancel prompt, or the
		// admin "Remove from Session" box's "refund to the card".
		if ( ( null !== $staff_money || ! empty( $opts['by_staff'] ) ) && ! empty( $opts['staff_refund_to'] ) ) {
			$destination = CancellationRefund::TO_CARD === $opts['staff_refund_to'] ? CancellationRefund::TO_CARD : CancellationRefund::TO_CREDIT;
		}
		$full_refund = LateCancelMoney::FULL === $staff_money;
		if ( ! $is_late || $full_refund ) {
			$fraction = 1.0;
		} elseif ( LateCancelMoney::NONE === $staff_money ) {
			$fraction = 0.0;
		} elseif ( LateCancelMoney::TERMS === $staff_money || ! empty( $opts['late_refund'] ) ) {
			$fraction = RefundTerms::fraction( $terms, true );
		} else {
			$fraction = 0.0;
		}
		// A late cancel forfeits what cannot be split — the pack session, the
		// class credit — and keeps an unpaid invoice collectable (rule 156);
		// a staff full refund forfeits nothing.
		$forfeit = $is_late && ! $full_refund;
		$money   = $is_late ? ( $staff_money ?? ( ! empty( $opts['late_refund'] ) ? LateCancelMoney::TERMS : LateCancelMoney::NONE ) ) : '';

		// Who chose what rides on the refund's ledger rows (rule 187).
		$ledger_meta = null !== $staff_money
			? [
				'late_cancel_money' => $staff_money,
				'chosen_by'         => $cancelled_by > 0 ? $cancelled_by : get_current_user_id(),
			]
			: [];

		// Post-commit: hand back what the booking consumed — promo redemption,
		// session credit, invoice, pack seats (rule 7: all outside the
		// transaction). Shared with ApprovalService::reject() so a rejected
		// booking returns exactly what a cancelled one does.
		$entitlements = [ $this->restore_entitlements( $booking, [ 'is_late' => $forfeit, 'late_fraction' => $forfeit ? $fraction : 0.0 ] ) ];

		// Card / paid-invoice money (rule 162; invoices since rule 184). An
		// on-time cancel sends it back to the terms' destination — studio
		// credit by default, or the card (the card that paid the invoice). A
		// late cancel keeps it (rule 156) unless the terms keep only a fee, or
		// staff chose otherwise (rule 187). Idempotent: a booking the admin
		// Refund button already refunded is skipped.
		$refunds = [];
		if ( $fraction > 0 ) {
			if ( $full_refund ) {
				$reason_text = sprintf(
					/* translators: %d: booking ID */
					__( 'Booking #%d late cancel — full refund chosen by staff', 'gather-grove-booking' ),
					$booking_id
				);
			} elseif ( $is_late ) {
				$reason_text = sprintf(
					/* translators: 1: booking ID, 2: late-cancel fee percent */
					__( 'Booking #%1$d late cancel — payment returned less a %2$d%% late-cancel fee', 'gather-grove-booking' ),
					$booking_id,
					(int) $terms['late_fee_percent']
				);
			} else {
				$reason_text = sprintf(
					/* translators: %d: booking ID */
					__( 'Booking #%d cancelled in time — payment returned', 'gather-grove-booking' ),
					$booking_id
				);
			}
			$refunds = [ CancellationRefund::refund( $booking, $destination, $reason_text, $fraction, $ledger_meta ) ];
		}

		// Rule 182: every added seat cascaded above gets back what it paid,
		// by the same rules as this booking (a late cancel keeps it all).
		foreach ( $paid_children as $child ) {
			$entitlements[] = $this->restore_entitlements( $child, [ 'is_late' => $forfeit, 'late_fraction' => $forfeit ? $fraction : 0.0 ] );
			if ( $fraction > 0 ) {
				$refunds[] = CancellationRefund::refund(
					$child,
					$destination,
					sprintf(
						/* translators: 1: seat booking ID, 2: booking ID */
						__( 'Added seat #%1$d on booking #%2$d cancelled — payment returned', 'gather-grove-booking' ),
						(int) $child->id,
						$booking_id
					),
					$fraction,
					$ledger_meta
				);
			}
		}
		if ( $fraction > 0 && count( $refunds ) > 1 ) {
			// What the client is told is the whole booking's money, not the
			// last seat's.
			CancellationRefund::$last = CancellationRefund::combine( $refunds );
		}

		// What a late cancel did, for its one email (rule 187) and the
		// booking's notes — read by AccountNotice::late_cancelled() from the
		// action fired below.
		if ( $is_late ) {
			self::$late_outcomes[ $booking_id ] = self::summarise_late( $booking, $entitlements, $refunds, $money, (int) $terms['late_fee_percent'], ! empty( $opts['by_staff'] ), $forfeit );
			if ( null !== $staff_money ) {
				self::append_note( $booking_id, LateCancelMoney::note( $staff_money, $cancelled_by > 0 ? $cancelled_by : get_current_user_id(), self::$late_outcomes[ $booking_id ] ) );
			}
		}

		// Post-commit: fire the cancellation action (NotificationService hooks
		// the standard one). A late cancel gets its OWN action and deliberately
		// does not fire the standard one: the client already knows they are not
		// coming, and the stock cancellation copy implies a release/refund that
		// a late cancel does not grant. Studios that DO want to notify can hook
		// `gather_grove_booking_late_cancelled`.
		do_action(
			$is_late ? 'gather_grove_booking_late_cancelled' : 'gather_grove_booking_cancelled',
			$booking_id,
			$reason
		);
		SeatEvents::released( $cascaded_seats, $reason, $is_late );

		// Bundle-handshakes §2.8 activity stream — `session.cancelled`.
		// Actor = the current WP user (admin/member/instructor); 0 for
		// system contexts (BookingCleanupJob sweep, etc.). Per
		// activity-events.md §2, a single `session.cancelled` kind covers
		// every actor — `context.actor_id` is how subscribers distinguish.
		ActivityEmitter::session_cancelled(
			ActivityEmitter::resolve_user_id_from_client_id( (int) ( $booking->client_id ?? 0 ) ),
			$session_id,
			$booking_id,
			get_current_user_id(),
			$reason
		);

		// Post-commit: advance the waitlist — group_size seats just opened
		// up, so offer each of them (promote_next() hands out ONE seat per
		// call; a 3-seat cancel used to promote a single waiter and leave two
		// seats idle behind a queue).
		if ( $promote_waitlist ) {
			( new WaitlistService() )->promote_for_freed_seats( $session_id, $group_size_to_restore );
		}

		return true;
	}

	/**
	 * What each late cancel in this request did (rule 187), by booking id —
	 * see summarise_late(). Read by the late-cancel email.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public static array $late_outcomes = [];

	/**
	 * What a late cancel did to booking `$booking_id`, or [] when this request
	 * did not late-cancel it.
	 *
	 * @return array<string, mixed>
	 */
	public static function late_outcome( int $booking_id ): array {
		return self::$late_outcomes[ $booking_id ] ?? [];
	}

	/**
	 * The plain facts of a late cancel: who, which money choice, what came
	 * back where, and what was used.
	 *
	 * @param object                          $booking      Row as read before the flip.
	 * @param list<array<string, mixed>>      $entitlements restore_entitlements() results (booking + added seats).
	 * @param list<array<string, mixed>>      $refunds      CancellationRefund::refund() results.
	 *
	 * @return array<string, mixed>
	 */
	private static function summarise_late( object $booking, array $entitlements, array $refunds, string $money, int $fee_percent, bool $by_staff, bool $forfeit ): array {
		$card   = 0.0;
		$credit = 0.0;
		$failed = false;
		foreach ( $refunds as $r ) {
			$status = (string) ( $r['status'] ?? 'none' );
			if ( 'refunded' === $status ) {
				$card += (float) ( $r['amount'] ?? 0 );
			} elseif ( 'credited' === $status ) {
				$credit += (float) ( $r['amount'] ?? 0 );
			} elseif ( 'error' === $status ) {
				$failed = true;
			}
		}
		$pack_back   = false;
		$credit_back = false;
		foreach ( $entitlements as $e ) {
			$credit     += (float) ( $e['balance_amount'] ?? 0 );
			$pack_back   = $pack_back || ! empty( $e['pack_restored'] );
			$credit_back = $credit_back || ! empty( $e['credit_refunded'] );
		}

		$method = (string) ( $booking->payment_method ?? '' );
		return [
			'by_staff'                => $by_staff,
			'money'                   => $money,
			'fee_percent'             => $fee_percent,
			'card_amount'             => round( $card, 2 ),
			'credit_amount'           => round( $credit, 2 ),
			'pack_returned'           => $pack_back,
			'pack_used'               => ! $pack_back && 'package' === $method && (int) ( $booking->client_package_id ?? 0 ) > 0,
			'session_credit_returned' => $credit_back,
			'session_credit_used'     => ! $credit_back && (int) ( $booking->session_credit_id ?? 0 ) > 0,
			'refund_failed'           => $failed,
			'invoice_due'             => $forfeit && 'invoice' === $method && ! in_array( (string) ( $booking->payment_status ?? '' ), [ 'completed', 'paid', 'refunded' ], true ),
			'paid_amount'             => round( (float) ( $booking->amount_paid ?? 0 ), 2 ),
		];
	}

	/** Adds one line to a booking's notes (shown on the admin booking screen). */
	private static function append_note( int $booking_id, string $line ): void {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET notes = CASE WHEN notes IS NULL OR notes = '' THEN %s ELSE CONCAT( notes, %s, %s ) END WHERE id = %d",
				DbTables::bookings(),
				$line,
				"\n",
				$line,
				$booking_id
			)
		);
	}

	/**
	 * Retires every live booking on a session the STUDIO cancelled (1.183.0).
	 *
	 * Called by SessionService::cancel_session() BEFORE any mail goes out
	 * (1.201.0, rule 172) — the client email states where each booking's
	 * money went, so the money has to have moved first. Each booking flips to
	 * `cancelled` with a conditional UPDATE — so a second call, or a booking
	 * cancelled meanwhile, is skipped — and then gets back what it used via
	 * restore_entitlements() (never a late cancel: the client did nothing
	 * wrong) and CancellationRefund (card → card). No waitlist promotion
	 * (there is no class).
	 *
	 * `$card_to` is where a card payment goes: the card (default — the studio
	 * cancelled, rule 162) or studio credit, which only a closure run with
	 * the "refund as studio credit" choice passes (1.202.0, rule 173).
	 *
	 * @param int    $session_id Session the studio cancelled.
	 * @param string $reason     Recorded on each booking (client-visible).
	 * @param string $card_to    CancellationRefund::TO_CARD | TO_CREDIT.
	 *
	 * @return list<array{
	 *   booking_id:int, client_id:int, parent_booking_id:int, group_size:int,
	 *   guest_email:string, guest_name:string, payment_method:string,
	 *   payment_status:string, outcomes:list<string>, card_amount:float,
	 *   credit_amount:float, entitlements:array<string,mixed>,
	 *   refund:array<string,mixed>
	 * }> One row per booking retired by THIS call (see outcomes_for()).
	 */
	public function retire_bookings_for_cancelled_session( int $session_id, string $reason, string $card_to = CancellationRefund::TO_CARD ): array {
		global $wpdb;

		$card_to = CancellationRefund::TO_CREDIT === $card_to ? CancellationRefund::TO_CREDIT : CancellationRefund::TO_CARD;

		if ( $session_id <= 0 ) {
			return [];
		}

		$bookings = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i
				 WHERE session_id = %d
				   AND status IN ( 'confirmed', 'pending_approval' )",
				DbTables::bookings(),
				$session_id
			)
		);

		$retired = [];
		foreach ( (array) $bookings as $booking ) {
			$flipped = $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i
					 SET status = 'cancelled',
					     cancellation_reason = %s,
					     cancelled_at = UTC_TIMESTAMP(),
					     updated_at = UTC_TIMESTAMP()
					 WHERE id = %d
					   AND status IN ( 'confirmed', 'pending_approval' )",
					DbTables::bookings(),
					sanitize_textarea_field( $reason ),
					(int) $booking->id
				)
			);
			if ( 1 !== (int) $flipped ) {
				continue;
			}

			$entitlements = $this->restore_entitlements( $booking, [
				'balance_reason' => sprintf(
					/* translators: %d: booking ID */
					__( 'Booking #%d — class cancelled by the studio, returned to credit', 'gather-grove-booking' ),
					(int) $booking->id
				),
			] );
			// The studio cancelled: a card payment goes back to the card —
			// unless a closure was run with "refund as studio credit".
			$refund = CancellationRefund::refund(
				$booking,
				$card_to,
				CancellationRefund::TO_CREDIT === $card_to
					? sprintf(
						/* translators: %d: booking ID */
						__( 'Booking #%d — class cancelled by the studio, returned to credit', 'gather-grove-booking' ),
						(int) $booking->id
					)
					: sprintf(
						/* translators: %d: booking ID */
						__( 'Booking #%d — class cancelled by the studio, refunded', 'gather-grove-booking' ),
						(int) $booking->id
					)
			);

			$retired[] = self::outcomes_for( $booking, $entitlements, $refund );
		}

		if ( [] !== $retired ) {
			$wpdb->update(
				DbTables::sessions(),
				[ 'seats_taken' => 0 ],
				[ 'id' => $session_id ],
				[ '%d' ],
				[ '%d' ]
			);
			Logger::info( 'Studio-cancelled session: bookings retired and entitlements returned', [
				'session_id' => $session_id,
				'bookings'   => count( $retired ),
			] );
		}

		return $retired;
	}

	/**
	 * Gives an enrolled student their course date back when a cancelled date
	 * is reopened (1.211.0). A course seat moved no money when it was
	 * dropped, so nothing is charged or taken back — the booking is simply
	 * confirmed again and its seat retaken. Refused (false) when the booking
	 * is not a cancelled course seat on that session, or the enrollment is no
	 * longer active (they left the course since).
	 */
	public function restore_course_date( int $booking_id, int $session_id ): bool {
		global $wpdb;

		$booking = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT b.id, b.group_size, b.enrollment_id FROM %i b
				 INNER JOIN %i e ON e.id = b.enrollment_id
				 WHERE b.id = %d AND b.session_id = %d AND b.status = %s
				   AND b.enrollment_id > 0 AND e.status IN ( %s, %s )',
				DbTables::bookings(),
				DbTables::enrollments(),
				$booking_id,
				$session_id,
				'cancelled',
				'active',
				'pending'
			)
		);
		if ( ! $booking ) {
			return false;
		}

		$flipped = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i
				 SET status = 'confirmed', cancellation_reason = NULL, cancelled_at = NULL, updated_at = UTC_TIMESTAMP()
				 WHERE id = %d AND status = 'cancelled'",
				DbTables::bookings(),
				$booking_id
			)
		);
		if ( 1 !== (int) $flipped ) {
			return false;
		}

		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET seats_taken = seats_taken + %d, updated_at = UTC_TIMESTAMP() WHERE id = %d',
				DbTables::sessions(),
				max( 1, (int) $booking->group_size ),
				$session_id
			)
		);

		/** Same event an attendance fix fires (rule 156): a retired seat is back. */
		do_action( 'gather_grove_booking_reinstated', $booking_id );

		return true;
	}

	/**
	 * Describes what a studio-cancelled booking got back, as data (rule 172).
	 *
	 * `outcomes` is a list drawn from: `card_refunded`, `credit_returned`,
	 * `pack_returned`, `session_credit_returned`, `invoice_voided`,
	 * `manual_refund` (marked paid but nothing refundable ran — staff refund
	 * it by hand), `refund_failed` (a card refund that could not run — staff must refund by
	 * hand). An empty list means there was nothing to return (free, comp,
	 * unpaid pay-at-the-door, a guest seat carried on its parent).
	 *
	 * @param object               $booking      Row as read before the flip.
	 * @param array<string, mixed> $entitlements restore_entitlements() result.
	 * @param array<string, mixed> $refund       CancellationRefund::refund() result.
	 *
	 * @return array<string, mixed>
	 */
	public static function outcomes_for( object $booking, array $entitlements, array $refund ): array {
		$outcomes = [];
		$status   = (string) ( $refund['status'] ?? 'none' );

		if ( 'refunded' === $status ) {
			$outcomes[] = 'card_refunded';
		} elseif ( 'credited' === $status ) {
			$outcomes[] = 'credit_returned';
		} elseif ( 'error' === $status ) {
			$outcomes[] = 'refund_failed';
		}
		if ( ! empty( $entitlements['balance_refunded'] ) && ! in_array( 'credit_returned', $outcomes, true ) ) {
			$outcomes[] = 'credit_returned';
		}
		if ( ! empty( $entitlements['pack_restored'] ) ) {
			$outcomes[] = 'pack_returned';
		}
		if ( ! empty( $entitlements['credit_refunded'] ) ) {
			$outcomes[] = 'session_credit_returned';
		}
		if ( (int) ( $entitlements['invoices_voided'] ?? 0 ) > 0 ) {
			$outcomes[] = 'invoice_voided';
		}

		// Marked paid, yet nothing refundable ran (cash, check, an alt payment,
		// a card payment with no refundable row): staff must refund by hand —
		// flagged like a failed card refund (1.202.0).
		// An original guest seat's money is its parent's ('group'); a seat
		// added later (rule 182) carries its own, so it is flagged the same.
		if ( [] === $outcomes
			&& ( (int) ( $booking->parent_booking_id ?? 0 ) <= 0 || AddSeats::INCLUDED_METHOD !== (string) ( $booking->payment_method ?? '' ) )
			&& 'manual' === SessionCancelNotifier::nothing_moved_kind( [
				'payment_method' => (string) ( $booking->payment_method ?? '' ),
				'payment_status' => (string) ( $booking->payment_status ?? '' ),
				'enrollment_id'  => (int) ( $booking->enrollment_id ?? 0 ),
			] )
		) {
			$outcomes[] = 'manual_refund';
		}

		// The card part went back, but money taken at the desk on the same
		// booking (a deposit's balance settled in cash) did not: staff hand
		// that back (audit 2026-11 R2-M10).
		if ( (float) ( $refund['desk_left'] ?? 0 ) > 0 && ! in_array( 'manual_refund', $outcomes, true ) ) {
			$outcomes[] = 'manual_refund';
		}

		$credit_amount = (float) ( $entitlements['balance_amount'] ?? 0 );
		if ( 'credited' === $status ) {
			$credit_amount += (float) ( $refund['amount'] ?? 0 );
		}

		return [
			'booking_id'        => (int) ( $booking->id ?? 0 ),
			'client_id'         => (int) ( $booking->client_id ?? 0 ),
			'parent_booking_id' => (int) ( $booking->parent_booking_id ?? 0 ),
			'group_size'        => max( 0, (int) ( $booking->group_size ?? 1 ) ),
			'guest_email'       => (string) ( $booking->guest_email ?? '' ),
			'guest_name'        => (string) ( $booking->guest_name ?? '' ),
			'payment_method'    => (string) ( $booking->payment_method ?? '' ),
			'payment_status'    => (string) ( $booking->payment_status ?? '' ),
			'outcomes'          => $outcomes,
			'card_amount'       => 'refunded' === $status ? round( (float) ( $refund['amount'] ?? 0 ), 2 ) : 0.0,
			'credit_amount'     => round( $credit_amount, 2 ),
			'entitlements'      => $entitlements,
			'refund'            => $refund,
		];
	}

	/**
	 * Returns everything a retired booking consumed, post-commit (rule 7).
	 *
	 * The one place that knows what a booking took at creation time —
	 * promo redemption, session credit, an invoice, pack seats, a balance
	 * debit — and hands it back. Both retirement paths call it:
	 * run_cancellation() (cancel + late cancel) and
	 * ApprovalService::reject(), which used to flip status and free the seat
	 * while the member's pack stayed one session short, their studio credit
	 * stayed debited and their single-use promo stayed burned.
	 *
	 * Options:
	 *   - is_late (bool, default false) — rule 156: a late cancel forfeits
	 *     the credit, keeps the invoice collectable and keeps the pack debit.
	 *   - release_promo (bool|null, default null) — null = only when the
	 *     booking was never paid (payment_status 'pending' / 'failed' / pay at
	 *     the door 'unpaid'); a paid booking's redemption is released by
	 *     whichever path returns the money — including the credit return
	 *     below for a booking paid wholly from studio credit (or booked now,
	 *     pay later against it).
	 *   - refund_balance (bool) — accepted for compatibility; since 1.183.0
	 *     studio credit is ALWAYS returned on a non-late retirement.
	 *   - balance_reason (string) — ledger description for that credit.
	 *   - late_fraction (float, default 0) — rule 184: a client's late cancel
	 *     under a late-cancel fee gets this share of its studio credit back
	 *     (packs and session credits are still forfeited — they cannot be split).
	 *
	 * @param object               $booking Booking row (as read BEFORE the status flip).
	 * @param array<string, mixed> $opts    See above.
	 *
	 * @return array{promo_released:int, credit_refunded:bool, invoices_voided:int, pack_restored:bool, balance_refunded:bool, balance_amount:float}
	 */
	public function restore_entitlements( object $booking, array $opts = [] ): array {
		$booking_id     = (int) ( $booking->id ?? 0 );
		$is_late        = ! empty( $opts['is_late'] );
		$payment_status = (string) ( $booking->payment_status ?? '' );
		$payment_method = (string) ( $booking->payment_method ?? '' );
		$release_promo  = array_key_exists( 'release_promo', $opts ) && null !== $opts['release_promo']
			? (bool) $opts['release_promo']
			: in_array( $payment_status, [ 'pending', 'failed', PayAtDoor::STATUS ], true );

		$result = [
			'promo_released'   => 0,
			'credit_refunded'  => false,
			'invoices_voided'  => 0,
			'pack_restored'    => false,
			'balance_refunded' => false,
			// How much studio credit went back (rule 172: the session-cancel
			// email states it). 0.0 when none did.
			'balance_amount'   => 0.0,
		];

		if ( $booking_id <= 0 ) {
			return $result;
		}

		// Promo redemption. Both rails apply the code when the PaymentIntent
		// is minted (before the card is charged), so a declined / abandoned
		// card that cancels the pending booking would otherwise burn a
		// single-use code for good (#181). Paid bookings keep their
		// redemption unless the caller says the money went back.
		if ( $release_promo ) {
			$result['promo_released'] = PromoCodeService::release_for_booking( $booking_id );
		}

		// Session credit (spec §5.3). refund() manages its own SELECT … FOR
		// UPDATE transaction. No-op when the lot is already full or has since
		// expired — expiry is final (spec §6). Rule 156: a LATE cancel
		// forfeits the credit.
		$session_credit_id = isset( $booking->session_credit_id ) ? (int) $booking->session_credit_id : 0;
		if ( $session_credit_id > 0 && ! $is_late ) {
			$result['credit_refunded'] = \GatherGrove\Booking\Services\SessionCreditService::refund( $session_credit_id );
		}

		// Invoice. The seat is gone and the money is not owed, so an unpaid
		// invoice must stop being payable — including its Stripe Payment
		// Link. Rule 156: a late cancel keeps the charge, so its invoice stays
		// collectable.
		if ( ! $is_late ) {
			$result['invoices_voided'] = \GatherGrove\Booking\Services\InvoiceService::void_for_booking( $booking_id );
			// An added seat paid by invoice (rule 182) is billed on its
			// add's ONE invoice (linked to the parent) — void it, and re-bill
			// any seats still held on it.
			if ( ! empty( $booking->parent_booking_id ) && AddSeatsInvoice::METHOD === $payment_method ) {
				AddSeatsInvoice::seat_released( $booking );
			}
		}

		// Pack seats (audit B14). deduct_session() debited group_size seats at
		// booking time. A LATE cancel forfeits them (rule 156). An admin can
		// keep the debit deliberately via the keep_pack_debit transient.
		
		// from the free build, where client_package_id is always null.
		

		// Studio credit (rule 126, 1.183.0). A timely cancel hands the credit
		// back exactly like it hands back a pack session or a session credit —
		// credit is prepaid value, and before 1.183.0 a client who cancelled
		// in good time simply lost it. A late cancel forfeits it (rule 156),
		// the same as the pack debit above. The ledger decides the amount and
		// the payer (BalanceService::spent_on_booking): that covers a split
		// credit + card booking (credit portion only; the card stays with the
		// admin refund path), a household payer's credit, and a refund that
		// already ran — so this can never pay twice.
		if ( ! $is_late && ! \GatherGrove\Booking\Services\BalanceService::booking_has_credit_ledger( $booking_id ) ) {
			// No ledger debit on record (a pre-audit-trail or hand-written
			// booking): keep the old contract — credit the booking's price back
			// only when the caller asked (a rejection).
			$client_id = (int) ( $booking->client_id ?? 0 );
			$amount    = (float) ( $booking->amount_paid ?? 0 );
			if ( ! empty( $opts['refund_balance'] ) && 'balance' === $payment_method && $client_id > 0 && $amount > 0 ) {
				$credited = \GatherGrove\Booking\Services\BalanceService::credit(
					$client_id,
					$amount,
					(string) ( $opts['balance_reason'] ?? sprintf(
						/* translators: %d: booking ID */
						__( 'Booking #%d returned to balance', 'gather-grove-booking' ),
						$booking_id
					) ),
					[ 'booking_id' => $booking_id ]
				);
				$result['balance_refunded'] = 'ok' === (string) ( $credited['status'] ?? '' );
				$result['balance_amount']   = $result['balance_refunded'] ? round( $amount, 2 ) : 0.0;
			}
		} elseif ( $is_late && (float) ( $opts['late_fraction'] ?? 0 ) > 0 ) {
			$returned = \GatherGrove\Booking\Services\BalanceService::return_booking_credit_share(
				$booking_id,
				(float) $opts['late_fraction'],
				sprintf(
					/* translators: %d: booking ID */
					__( 'Booking #%d late cancel — credit returned less the late-cancel fee', 'gather-grove-booking' ),
					$booking_id
				)
			);
			$result['balance_refunded'] = $returned['amount'] > 0;
			$result['balance_amount']   = round( (float) $returned['amount'], 2 );
		} elseif ( ! $is_late ) {
			$returned = \GatherGrove\Booking\Services\BalanceService::return_booking_credit(
				$booking_id,
				(string) ( $opts['balance_reason'] ?? sprintf(
					/* translators: %d: booking ID */
					__( 'Booking #%d cancelled — returned to credit', 'gather-grove-booking' ),
					$booking_id
				) )
			);
			$result['balance_refunded'] = $returned['amount'] > 0;
			$result['balance_amount']   = round( (float) $returned['amount'], 2 );
		}

		// A booking paid wholly from studio credit — or booked now, pay later
		// against it — whose credit just went back was never paid for: hand
		// its code back too, exactly as a card refund does (CancellationRefund).
		// A split credit + card booking keeps it here; its card refund path
		// releases it. Unless the caller decided explicitly (release_promo).
		if ( $result['balance_refunded']
			&& ! $is_late
			&& 'balance' === $payment_method
			&& ! $release_promo
			&& ! ( array_key_exists( 'release_promo', $opts ) && false === $opts['release_promo'] )
		) {
			$result['promo_released'] = PromoCodeService::release_for_booking( $booking_id );
		}

		return $result;
	}

	/**
	 * Undoes a late cancel — puts the seat back and returns the booking to
	 * `confirmed`.
	 *
	 * Rule 156. Exists so that fixing a mis-click cannot re-open the very seam
	 * this rule closes: without it, an instructor who marks Late Cancel and
	 * then marks the person Attended would leave the roster saying "here" while
	 * the booking stayed retired with its seat given away.
	 *
	 * Only ever acts on a `late_cancel` booking — a genuinely `cancelled` one
	 * is not resurrected by an attendance click, and anything else is a no-op
	 * success (nothing to undo).
	 *
	 * The seat is taken back even when the session is now full: the instructor
	 * marking someone present is asserting a physical fact, and refusing would
	 * leave the two records disagreeing again. Over-capacity is logged.
	 *
	 * @param int $booking_id      Booking to reinstate.
	 * @param int $reinstated_by   WP user ID of the staff member, or 0.
	 *
	 * @return bool  True on success (including the no-op case), false on failure.
	 */
	public function reinstate_booking( int $booking_id, int $reinstated_by = 0 ): bool {
		global $wpdb;

		if ( $booking_id <= 0 ) {
			return false;
		}

		$booking = Booking::find( $booking_id );

		if ( null === $booking ) {
			Logger::error( 'reinstate_booking: booking not found', [ 'booking_id' => $booking_id ] );
			return false;
		}

		// Nothing to undo — not an error.
		if ( 'late_cancel' !== $booking->status ) {
			return true;
		}

		$session_id = (int) $booking->session_id;

		try {
			$wpdb->query( 'START TRANSACTION' );

			$updated = $wpdb->update(
				DbTables::bookings(),
				[
					'status'              => 'confirmed',
					'cancellation_reason' => null,
					'cancelled_at'        => null,
					'updated_at'          => current_time( 'mysql', true ),
				],
				[ 'id' => $booking_id ]
			);

			if ( false === $updated ) {
				$wpdb->query( 'ROLLBACK' );
				Logger::error( 'reinstate_booking: booking UPDATE failed', [
					'booking_id' => $booking_id,
					'error'      => $wpdb->last_error,
				] );
				return false;
			}

			// Mirror of the cancellation cascade, in reverse.
			if ( ! empty( $booking->parent_booking_id ) ) {
				// A guest seat returning: give the seat back to the parent's
				// group_size, exactly as the cancel path took it away.
				$wpdb->query(
					$wpdb->prepare(
						"UPDATE %i
						 SET group_size = group_size + 1,
						     updated_at = UTC_TIMESTAMP()
						 WHERE id = %d",
						DbTables::bookings(),
						(int) $booking->parent_booking_id
					)
				);
			} else {
				// A buyer returning: restore ONLY the children the cascade
				// retired — matched on the cascade's own reason string. A guest
				// seat that was late-cancelled on its own, before the buyer
				// was, made its own decision and must stay retired.
				$wpdb->query(
					$wpdb->prepare(
						"UPDATE %i
						 SET status = 'confirmed',
						     cancellation_reason = NULL,
						     cancelled_at = NULL,
						     updated_at = %s
						 WHERE parent_booking_id = %d
						   AND status = 'late_cancel'
						   AND cancellation_reason = %s",
						DbTables::bookings(),
						current_time( 'mysql', true ),
						$booking_id,
						__( 'Group booking cancelled', 'gather-grove-booking' )
					)
				);
			}

			$seats_to_retake = max( 1, (int) ( $booking->group_size ?? 1 ) );
			$incremented     = $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i
					 SET seats_taken = seats_taken + %d,
					     updated_at  = UTC_TIMESTAMP()
					 WHERE id = %d",
					DbTables::sessions(),
					$seats_to_retake,
					$session_id
				)
			);

			if ( false === $incremented ) {
				$wpdb->query( 'ROLLBACK' );
				Logger::error( 'reinstate_booking: seats_taken increment failed', [
					'booking_id' => $booking_id,
					'session_id' => $session_id,
					'error'      => $wpdb->last_error,
				] );
				return false;
			}

			$wpdb->query( 'COMMIT' );

		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );
			Logger::error( 'reinstate_booking: transaction failed', [
				'booking_id' => $booking_id,
				'session_id' => $session_id,
				'error'      => $e->getMessage(),
			] );
			return false;
		}

		// Non-fatal: the instructor's assertion wins, but leave a trail.
		$session = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT capacity, seats_taken FROM %i WHERE id = %d",
				DbTables::sessions(),
				$session_id
			)
		);
		if ( $session && (int) $session->seats_taken > (int) $session->capacity ) {
			Logger::warning( 'reinstate_booking: session is now over capacity', [
				'booking_id'  => $booking_id,
				'session_id'  => $session_id,
				'seats_taken' => (int) $session->seats_taken,
				'capacity'    => (int) $session->capacity,
			] );
		}

		Logger::info( 'Booking reinstated from late_cancel', [
			'booking_id'     => $booking_id,
			'session_id'     => $session_id,
			'reinstated_by'  => $reinstated_by,
		] );

		do_action( 'gather_grove_booking_reinstated', $booking_id, $reinstated_by );

		return true;
	}

	// ---------------------------------------------------------------------------
	// Read helpers
	// ---------------------------------------------------------------------------

	/**
	 * Returns a single booking row by primary key, or null if not found.
	 *
	 * @param int $booking_id  Row ID in gg_bookings.
	 *
	 * @return object|null
	 */
	public function get_booking( int $booking_id ): ?object {
		return Booking::find( $booking_id );
	}

	/**
	 * Returns booking rows for a session, optionally filtered by status.
	 *
	 * Validates $status against known values before using it in a query.
	 *
	 * @param int    $session_id  Row ID in gg_sessions.
	 * @param string $status      Status filter; defaults to 'confirmed'.
	 *
	 * @return object[]
	 */
	public function get_bookings_for_session( int $session_id, string $status = 'confirmed' ): array {
		if ( '' !== $status && ! in_array( $status, self::VALID_BOOKING_STATUSES, true ) ) {
			Logger::error( 'get_bookings_for_session: invalid status filter', [ 'status' => $status ] );
			return [];
		}

		return Booking::find_by_session( $session_id, $status );
	}

	/**
	 * Returns bookings for a client, optionally filtered by status.
	 *
	 * Orders by the session's start_datetime DESC via a JOIN on gg_sessions so
	 * the most recent (or upcoming) sessions appear first.
	 *
	 * @param int    $client_id  gg_clients.id.
	 * @param string $status     Optional status filter; empty string = all statuses.
	 *
	 * @return object[]
	 */
	public function get_bookings_for_client( int $client_id, string $status = '' ): array {
		global $wpdb;

		if ( $client_id <= 0 ) {
			return [];
		}

		if ( '' !== $status && ! in_array( $status, self::VALID_BOOKING_STATUSES, true ) ) {
			Logger::error( 'get_bookings_for_client: invalid status filter', [ 'status' => $status ] );
			return [];
		}

		// One literal: the status filter switches itself off when empty.
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT b.*
				 FROM %i b
				 INNER JOIN %i s ON s.id = b.session_id
				 WHERE b.client_id = %d
				   AND ( %s = '' OR b.status = %s )
				 ORDER BY s.start_datetime DESC",
				DbTables::bookings(),
				DbTables::sessions(),
				$client_id,
				$status,
				$status
			)
		);

		return $results ?: [];
	}

	/**
	 * Every live child seat of a booking — original guest seats and added
	 * ones — as the parent's cancel is about to cascade them.
	 *
	 * @return list<object> Rows with id, session_id, client_id.
	 */
	private function live_children( int $booking_id ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, session_id, client_id FROM %i
				 WHERE parent_booking_id = %d
				   AND status IN ( 'confirmed', 'pending_approval' )",
				DbTables::bookings(),
				$booking_id
			)
		);

		return is_array( $rows ) ? $rows : [];
	}

	/**
	 * The class type an added seat's session credit is drawn for (rule 182) —
	 * the same term create_booking() draws a booking's credit for.
	 *
	 * @param object $session A gg_sessions row (class_id / service_id).
	 */
	public function session_class_type_id( object $session ): int {
		return $this->resolve_session_class_type_id( $session );
	}

	/**
	 * The live child rows of a booking that carry their own payment — seats
	 * added after the booking was made (rule 182). An original guest seat
	 * (payment_method 'group') holds no money and is not one of them.
	 *
	 * @return object[] Full booking rows.
	 */
	private function paid_children( int $booking_id ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i
				 WHERE parent_booking_id = %d
				   AND status IN ( 'confirmed', 'pending_approval' )
				   AND COALESCE( payment_method, '' ) NOT IN ( '', %s )",
				DbTables::bookings(),
				$booking_id,
				AddSeats::INCLUDED_METHOD
			)
		);

		return is_array( $rows ) ? $rows : [];
	}

	// ---------------------------------------------------------------------------
	// Pre-charge checks (1.219.0)
	// ---------------------------------------------------------------------------

	/**
	 * Would create_booking() turn this person away from this session no
	 * matter how they pay?
	 *
	 * Asks exactly the questions create_booking() asks before it looks at
	 * money — the session is scheduled, has not started, is still open for
	 * registration, the person is not already booked on it, and they have
	 * nothing else booked at the same time — through the same helpers, so
	 * the two can never disagree. A rail that takes money BEFORE it books
	 * (purchase-and-book) calls this first: a refusal here means nothing has
	 * been charged and nothing has been created.
	 *
	 * Read-only. It does not lock, so create_booking() still re-checks under
	 * the session lock — a race between this answer and the booking is
	 * possible and the booking stays the authority.
	 *
	 * Pass a null client to ask only the questions that do not depend on who
	 * is booking (a guest whose account does not exist yet).
	 *
	 * @return array{status: string, booking_id: int, message: string, error_code: string, data: array<string, mixed>}|null
	 *         Null when nothing here refuses; otherwise create_booking()'s own
	 *         error shape, with error_code set (e.g. 'already_booked').
	 */
	public function preflight( int $session_id, ?int $client_id, string $guest_email = '' ): ?array {
		if ( $session_id <= 0 ) {
			return $this->error_result( __( 'Invalid session ID.', 'gather-grove-booking' ), 'session_unavailable' );
		}
		$session = Session::find( $session_id );
		$client  = null !== $client_id && $client_id > 0 ? $client_id : null;

		return $this->session_refusal( $session_id, $session, $client, $guest_email, [] )
			?? $this->overlap_refusal( $session_id, $session, $client )
			?? $this->balance_refusal( $client )
			?? $this->document_refusal( $client );
	}

	/**
	 * The expired-document refusal (rule 240), or null: only when the studio
	 * blocks online booking on an expired (or missing) medical certificate,
	 * and never for staff (ExpiringDocuments::booking_refusal()).
	 *
	 * @return array{status: string, booking_id: int, message: string, error_code: string, data: array<string, mixed>}|null
	 */
	private function document_refusal( ?int $client_id ): ?array {
		if ( null === $client_id || $client_id <= 0 ) {
			return null;
		}
		$message = ExpiringDocuments::booking_refusal( $client_id );
		return null === $message ? null : $this->error_result( $message, 'document_expired' );
	}

	/**
	 * The open-balance refusal (rule 238), or null: only when the studio
	 * blocks booking while money is owing, and never for staff
	 * (OpenBalance::booking_refusal()).
	 *
	 * @return array{status: string, booking_id: int, message: string, error_code: string, data: array<string, mixed>}|null
	 */
	private function balance_refusal( ?int $client_id ): ?array {
		if ( null === $client_id || $client_id <= 0 ) {
			return null;
		}
		$message = null;
		
		return null === $message ? null : $this->error_result( $message, 'balance_owing' );
	}

	/**
	 * Would this person be turned away for having something else booked in
	 * this window? The Step 2b overlap question, asked for a time span rather
	 * than a session — an appointment slot often has no session row until it
	 * is booked. Same helper create_booking() uses, so the two cannot drift.
	 * `$session_id` (when the slot's session already exists) is left out of
	 * the comparison, exactly as create_booking() leaves out its own session.
	 *
	 * @return array{status: string, booking_id: int, message: string, error_code: string, data: array<string, mixed>}|null
	 */
	public function window_refusal( int $client_id, string $start_utc, string $end_utc, int $session_id = 0 ): ?array {
		if ( $client_id <= 0 || '' === $start_utc || '' === $end_utc ) {
			return null;
		}
		return $this->overlap_refusal(
			$session_id,
			(object) [ 'start_datetime' => $start_utc, 'end_datetime' => $end_utc ],
			$client_id
		);
	}

	/**
	 * The session-level refusals and the Step 2 duplicate check, shared by
	 * create_booking() and preflight(). Bypass flags are the create_booking()
	 * args of the same names (server-side only).
	 *
	 * @param array<string, bool> $bypass allow_completed_session, bypass_started_gate, bypass_registration_window.
	 */
	private function session_refusal( int $session_id, ?object $session, ?int $client_id, string $guest_email, array $bypass ): ?array {
		if ( null === $session ) {
			return $this->error_result( __( 'Session not found.', 'gather-grove-booking' ), 'session_unavailable' );
		}

		if ( 'scheduled' !== $session->status
			&& ! ( ! empty( $bypass['allow_completed_session'] ) && 'completed' === $session->status )
		) {
			return $this->error_result( __( 'This session is not available for booking.', 'gather-grove-booking' ), 'session_unavailable' );
		}

		if ( empty( $bypass['bypass_started_gate'] ) && strtotime( $session->start_datetime ) <= time() ) {
			return $this->error_result( __( 'This session has already started or passed.', 'gather-grove-booking' ), 'session_started' );
		}

		// Registration-close cutoff (global default → per-class override, anchored
		// to this session's start; see RegistrationWindow). Admin/front-desk
		// walk-in flows pass bypass_registration_window to register late in person.
		if ( empty( $bypass['bypass_registration_window'] )
			&& (int) ( $session->class_id ?? 0 ) > 0
			&& ! \GatherGrove\Booking\Services\RegistrationWindow::is_open( (int) $session->class_id, (string) $session->start_datetime )
		) {
			return $this->error_result(
				__( 'Registration for this session has closed.', 'gather-grove-booking' ),
				'registration_closed'
			);
		}

		// Step 2 — Duplicate booking check (non-locking read). The locking
		// re-check is Step 4c, inside the transaction.
		if ( null !== $client_id && Booking::exists_for_session_and_client( $session_id, $client_id ) ) {
			return $this->error_result( __( 'You are already booked for this session.', 'gather-grove-booking' ), 'already_booked' );
		}

		if ( null === $client_id && '' !== $guest_email && Booking::exists_for_session_and_email( $session_id, $guest_email ) ) {
			return $this->error_result( __( 'You are already booked for this session.', 'gather-grove-booking' ), 'already_booked' );
		}

		return null;
	}

	/**
	 * Step 2b — Time overlap check, shared by create_booking() and
	 * preflight(). Prevents a logged-in client from booking two sessions that
	 * overlap in time. Guest bookings are not checked — we don't have reliable
	 * identity across guest bookings. A booking awaiting approval holds its
	 * seat and its payment, so it counts.
	 */
	private function overlap_refusal( int $session_id, ?object $session, ?int $client_id ): ?array {
		global $wpdb;

		if ( null === $client_id || null === $session ) {
			return null;
		}

		$overlap = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*)
				 FROM %i b
				 INNER JOIN %i s
				   ON b.session_id = s.id
				 WHERE b.client_id  = %d
				   AND b.status IN ( 'confirmed', 'pending_approval' )
				   AND b.session_id != %d
				   AND s.start_datetime < %s
				   AND s.end_datetime   > %s",
				DbTables::bookings(),
				DbTables::sessions(),
				$client_id,
				$session_id,
				$session->end_datetime,
				$session->start_datetime
			)
		);

		if ( (int) $overlap > 0 ) {
			return $this->error_result( __( 'You already have something booked at this time.', 'gather-grove-booking' ), 'time_overlap' );
		}

		return null;
	}

	// ---------------------------------------------------------------------------
	// Private helpers
	// ---------------------------------------------------------------------------

	/**
	 * Builds a standardised error result array.
	 *
	 * @param string               $message    Human-readable error description.
	 * @param string               $error_code Optional machine-readable code
	 *                                         (e.g. 'membership_required') so
	 *                                         REST callers can render tailored
	 *                                         UI. Defaults to empty.
	 * @param array<string, mixed> $data       Optional supporting data for the
	 *                                         caller (e.g. required_package_ids).
	 *
	 * @return array{status: string, booking_id: int, message: string, error_code: string, data: array<string, mixed>}
	 */
	private function error_result( string $message, string $error_code = '', array $data = [] ): array {
		return [
			'status'     => 'error',
			'booking_id' => 0,
			'message'    => $message,
			'error_code' => $error_code,
			'data'       => $data,
		];
	}

	/**
	 * Did this booking come from somebody without an account?
	 *
	 * Reads `is_guest` on the resolved client row, which both guest-creation paths stamp
	 * at the moment they mint the row.
	 *
	 * ⚠️ `is_guest` describes the CLIENT, not this booking, and it is cleared when a guest
	 * later converts to a real account (rule 77). That is the right trade here — the flag
	 * is accurate at the instant a booking is made, which is the only instant this asks —
	 * but it means the answer is not stable for the same client over time. Do not reuse it
	 * to reason about a booking after the fact; read the booking's own note for that.
	 */
	private function client_booked_as_guest( ?int $client_id ): bool {
		if ( null === $client_id || $client_id <= 0 ) {
			return false;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- single flag read; table via DbTables.
		return 1 === (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT is_guest FROM %i WHERE id = %d', DbTables::clients(), $client_id )
		);
	}

	/**
	 * Resolves the "booking subject" for a session: either the ggrove_class
	 * or the ggrove_service the session is bound to. Used by every booking
	 * gate (mode / membership / waiver / approval / overdraft) so
	 * service-bound sessions honour gg_service_* meta instead of
	 * gg_class_* meta. See Appointments arc Rule 127.
	 *
	 * For class-bound sessions, this is a no-op — falls back to class_id
	 * with the gg_class_ meta prefix, identical to pre-Stage-3.B behaviour.
	 *
	 * @return array{post_id:int,kind:string,meta_prefix:string}
	 */
	private function resolve_booking_subject( ?object $session ): array {
		$class_id   = (int) ( $session->class_id   ?? 0 );
		$service_id = (int) ( $session->service_id ?? 0 );

		if ( $service_id > 0 ) {
			return [
				'post_id'     => $service_id,
				'kind'        => 'service',
				'meta_prefix' => 'gg_service_',
			];
		}

		return [
			'post_id'     => $class_id,
			'kind'        => 'class',
			'meta_prefix' => 'gg_class_',
		];
	}

	/**
	 * Resolves the ggrove_class_type term id for a session, used to look up
	 * matching session credits (spec §5.2 — "class-type match is exact").
	 *
	 * Sessions don't carry a class_type_id column; the type is the
	 * ggrove_class_type taxonomy term assigned to the session's class CPT. Only
	 * class sessions can draw session credits — service-bound appointments
	 * return 0 (no class type, never credit-eligible). Returns the first
	 * assigned term id, or 0 when none.
	 *
	 * @param object $session A locked gg_sessions row (has class_id/service_id).
	 */
	private function resolve_session_class_type_id( object $session ): int {
		$subject = $this->resolve_booking_subject( $session );
		if ( 'class' !== $subject['kind'] || $subject['post_id'] <= 0 ) {
			return 0;
		}

		$terms = get_the_terms( $subject['post_id'], 'ggrove_class_type' );
		if ( empty( $terms ) || is_wp_error( $terms ) ) {
			return 0;
		}

		$first = reset( $terms );
		return isset( $first->term_id ) ? (int) $first->term_id : 0;
	}
}
