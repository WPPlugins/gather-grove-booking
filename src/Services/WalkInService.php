<?php
/**
 * Instructor walk-in orchestrator.
 *
 * Given a session + instructor + contact info for a walk-in client, resolves
 * (or creates) the client account, chooses a billing path based on the
 * studio's `booking.instructor_walk_in_mode` setting, creates the booking
 * via `BookingService::create_booking()` (optionally bypassing capacity),
 * stamps the attendance row as `attended`, and issues an invoice when the
 * billing path calls for one.
 *
 * Billing paths:
 *   - auto    → use available credit (package or membership); fall back to
 *               invoice at the class drop-in price when none available.
 *   - invoice → skip credit lookup; always invoice at the drop-in price.
 *   - comp    → no charge; booking + transaction logged as comp.
 *
 * Authorization is the REST controller's responsibility — this service
 * assumes the caller has already verified the instructor owns the session.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\Booking;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\ClassPrice;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\Logger;

final class WalkInService {

	/**
	 * Record a walk-in. Returns a structured outcome array or WP_Error.
	 *
	 * @param int   $session_id Session being walked into.
	 * @param array $args {
	 *   Walk-in payload.
	 *
	 *   @type string $first_name        Required.
	 *   @type string $last_name         Optional.
	 *   @type string $email             Required, validated upstream.
	 *   @type string $phone             Optional.
	 *   @type bool   $override_capacity Instructor acknowledges the session is full.
	 *   @type float  $amount            Sliding scale only (rule 135, 1.260.0): the
	 *                                   amount to invoice, inside the class's band;
	 *                                   omitted = the suggested amount.
	 * }
	 *
	 * @return array{outcome:string,label:string,booking_id:int,client_id:int,client_name:string}|\WP_Error
	 */
	public static function record_walkin( int $session_id, array $args ) {
		global $wpdb;

		$first_name        = sanitize_text_field( (string) ( $args['first_name'] ?? '' ) );
		$last_name         = sanitize_text_field( (string) ( $args['last_name'] ?? '' ) );
		$email             = sanitize_email( (string) ( $args['email'] ?? '' ) );
		$phone             = sanitize_text_field( (string) ( $args['phone'] ?? '' ) );
		$override_capacity = ! empty( $args['override_capacity'] );

		if ( '' === $first_name || ! is_email( $email ) ) {
			return new \WP_Error( 'gg_invalid_walkin', __( 'First name and a valid email are required.', 'gather-grove-booking' ), [ 'status' => 400 ] );
		}

		$requested_amount = isset( $args['amount'] ) && '' !== (string) $args['amount'] && null !== $args['amount']
			? round( (float) $args['amount'], 2 )
			: null;

		// Step 1 — Load session + class context.
		$session = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT s.id, s.class_id, s.capacity, s.seats_taken, s.status,
				        s.start_datetime,
				        p.post_title AS class_name
				 FROM %i s
				 LEFT JOIN {$wpdb->posts} p ON p.ID = s.class_id
				 WHERE s.id = %d",
				DbTables::sessions(),
				$session_id
			)
		);

		if ( ! $session ) {
			return new \WP_Error( 'gg_session_not_found', __( 'Session not found.', 'gather-grove-booking' ), [ 'status' => 404 ] );
		}

		if ( 'scheduled' !== (string) $session->status ) {
			return new \WP_Error( 'gg_session_not_bookable', __( 'This session is not accepting walk-ins.', 'gather-grove-booking' ), [ 'status' => 409 ] );
		}

		// Sliding scale (rule 135, 1.260.0): an amount staff name must sit
		// inside the band — refused here, before anyone is created or booked.
		if ( null !== $requested_amount ) {
			$refusal = ClassPrice::staff_refusal( (int) $session->class_id, $requested_amount );
			if ( null !== $refusal ) {
				return new \WP_Error( $refusal['code'], $refusal['message'], [ 'status' => 400 ] );
			}
		}

		// Walk-ins may be recorded during or after a class (an instructor signing
		// in a late arrival), but not for sessions before today — that guards
		// against attaching a walk-in to a long-past session by mistake. The
		// bound is start-of-today in the site timezone, mirroring the instructor
		// dashboard's lower bound. Downstream, create_booking() is called with
		// bypass_started_gate so the "already started" guard does not block us.
		$today_start = DateTimeHelper::format_for_db(
			DateTimeHelper::to_utc(
				DateTimeHelper::to_local(
					DateTimeHelper::now_utc(),
					DateTimeHelper::get_site_timezone()
				)->setTime( 0, 0, 0 )
			)
		);
		if ( (string) $session->start_datetime < $today_start ) {
			return new \WP_Error(
				'gg_session_past',
				__( 'This session is from a previous day and can no longer accept walk-ins.', 'gather-grove-booking' ),
				[ 'status' => 409 ]
			);
		}

		$is_full = CapacityService::is_full( (int) $session->capacity, (int) $session->seats_taken );
		if ( $is_full && ! $override_capacity ) {
			return new \WP_Error(
				'gg_capacity_full',
				__( 'This session is full. Enable the override to add the walk-in anyway.', 'gather-grove-booking' ),
				[ 'status' => 409, 'capacity_full' => true ]
			);
		}

		// Step 2 — Resolve or create the client account. The helper returns
		// gg_clients.id (per its docblock), NOT a WP user_id — treating the
		// return value as a user_id would cross-wire the walk-in to an
		// unrelated client via ID collisions.
		$display_name = trim( $first_name . ' ' . $last_name );
		$client_id    = \GatherGrove\Booking\Services\ClientService::get_or_create_by_email( $email, $display_name, 'booking', false );

		if ( $client_id <= 0 ) {
			return new \WP_Error( 'gg_client_create_failed', __( 'Could not resolve or create a client account for this email.', 'gather-grove-booking' ), [ 'status' => 500 ] );
		}

		// Resolve the linked WP user_id from the gg_clients row so we can
		// update first/last name on the WP user. We only fill blanks — we
		// never overwrite values the client has already set themselves.
		$user_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT user_id FROM %i WHERE id = %d",
				DbTables::clients(),
				$client_id
			)
		);

		if ( $user_id > 0 ) {
			$user = get_user_by( 'id', $user_id );
			if ( $user ) {
				$update = [];
				if ( '' === (string) $user->first_name && '' !== $first_name ) {
					$update['first_name'] = $first_name;
				}
				if ( '' === (string) $user->last_name && '' !== $last_name ) {
					$update['last_name'] = $last_name;
				}
				if ( ! empty( $update ) ) {
					$update['ID'] = $user_id;
					wp_update_user( $update );
				}
			}
		}

		// Update phone if provided and the row doesn't already have one.
		if ( '' !== $phone ) {
			$existing_phone = (string) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT phone FROM %i WHERE id = %d",
					DbTables::clients(),
					$client_id
				)
			);
			if ( '' === $existing_phone ) {
				$wpdb->update(
					DbTables::clients(),
					[ 'phone' => $phone ],
					[ 'id' => $client_id ],
					[ '%s' ],
					[ '%d' ]
				);
			}
		}

		// Step 3 — Already booked? Just stamp attendance and return.
		if ( Booking::exists_for_session_and_client( $session_id, $client_id ) ) {
			$existing_booking_id = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM %i
					 WHERE session_id = %d AND client_id = %d
					   AND status = 'confirmed'
					 ORDER BY created_at ASC LIMIT 1",
					DbTables::bookings(),
					$session_id,
					$client_id
				)
			);

			self::stamp_attendance( $session_id, $existing_booking_id, $client_id );

			return [
				'outcome'     => 'already_booked',
				'label'       => __( 'Already booked — checked in.', 'gather-grove-booking' ),
				'booking_id'  => $existing_booking_id,
				'client_id'   => $client_id,
				'client_name' => $display_name,
			];
		}

		// Step 4 — Remove any waitlist row for this client on this session.
		// The walk-in supersedes a waitlist entry: they're in the room now.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM %i
				 WHERE session_id = %d AND client_id = %d
				   AND status IN ('waiting','notified')",
				DbTables::waitlist(),
				$session_id,
				$client_id
			)
		);

		// Step 5 — Decide billing path.
		$mode = (string) SettingsManager::get( 'booking.instructor_walk_in_mode', 'auto' );
		if ( ! in_array( $mode, [ 'auto', 'comp', 'invoice' ], true ) ) {
			$mode = 'auto';
		}

		
		// PackageService (stripped from the free WordPress.org build). In the
		// free build there are no owned packages, so skip the lookup and fall
		// through to the invoice path (rule 94's documented no-credit fallback).
		
		
		// where $credit_package stays null and the flow falls through to invoice.
		$credit_package = null;
		

		$drop_in_price = self::resolve_drop_in_price( (int) $session->class_id, $requested_amount );

		if ( 'comp' === $mode ) {
			return self::create_comp_booking( $session_id, $client_id, $display_name, $override_capacity );
		}

		if ( null !== $credit_package ) {
			return self::create_credit_booking( $session_id, $client_id, $display_name, $credit_package, $override_capacity );
		}

		// Fall-through for auto-no-credit or explicit invoice mode.
		return self::create_invoice_booking( $session_id, $client_id, $display_name, $drop_in_price, (int) $session->class_id, $override_capacity, (string) $session->class_name );
	}

	/**
	 * Returns the class's configured drop-in price, or 0.0 when not set. On a
	 * sliding scale (rule 135, 1.260.0) the amount staff named (already
	 * checked against the band), else the class's suggested amount.
	 */
	private static function resolve_drop_in_price( int $class_id, ?float $requested = null ): float {
		$raw   = (string) get_post_meta( $class_id, 'gg_class_price_dropin', true );
		$price = '' === $raw ? 0.0 : (float) $raw;

		if ( ClassPrice::is_pwyw( $class_id ) ) {
			return null !== $requested ? max( 0.0, $requested ) : ClassPrice::suggested( $class_id, $price );
		}

		return $price;
	}

	/**
	 * Credit path — books via BookingService with payment_method='package'.
	 */
	private static function create_credit_booking( int $session_id, int $client_id, string $display_name, object $pkg, bool $override_capacity ): array {
		$service = new BookingService();
		$result  = $service->create_booking( [
			'session_id'             => $session_id,
			'client_id'              => $client_id,
			'booking_type'           => 'package',
			'client_package_id'      => (int) $pkg->client_package_id,
			'payment_method'         => 'package',
			'payment_status'         => 'paid',
			'amount_paid'            => 0.00,
			'bypass_capacity'        => $override_capacity,
			'bypass_membership_check' => true,
			// Admin / instructor-initiated bookings are a deliberate studio
			// action — skip the requires_approval gate (rule 125's
			// admin-bypass contract; audit D1 F4).
			'bypass_approval_check'   => true,
			// Instructor walk-in: independent of the student self-registration
			// window and the "already started" guard (see record_walkin's
			// same-day bound for the outer limit).
			'bypass_registration_window' => true,
			'bypass_started_gate'     => true,
			// Walk-in client may not have signed the studio/class waiver yet;
			// book anyway and flag it 'waiver pending' for the studio to collect.
			'bypass_waiver'           => true,
			'bypass_intake'           => true,
		] );

		if ( ! isset( $result['status'] ) || 'confirmed' !== $result['status'] ) {
			return [
				'outcome'     => 'error',
				'label'       => (string) ( $result['message'] ?? __( 'Could not create booking.', 'gather-grove-booking' ) ),
				'booking_id'  => 0,
				'client_id'   => $client_id,
				'client_name' => $display_name,
			];
		}

		$booking_id = (int) $result['booking_id'];
		self::stamp_attendance( $session_id, $booking_id, $client_id );

		$package_title = get_the_title( (int) $pkg->package_id );
		$remaining     = max( 0, (int) ( $pkg->sessions_remaining ?? 0 ) - 1 );

		return [
			'outcome'     => 'credit',
			'label'       => sprintf(
				/* translators: 1: package name, 2: sessions remaining after deduction. */
				__( 'Used %1$s — %2$d remaining', 'gather-grove-booking' ),
				$package_title,
				$remaining
			),
			'booking_id'  => $booking_id,
			'client_id'   => $client_id,
			'client_name' => $display_name,
		];
	}

	/**
	 * Comp path — payment_status='comp', amount_paid=0.
	 */
	private static function create_comp_booking( int $session_id, int $client_id, string $display_name, bool $override_capacity ): array {
		$service = new BookingService();
		$result  = $service->create_booking( [
			'session_id'             => $session_id,
			'client_id'              => $client_id,
			'booking_type'           => 'dropin',
			'payment_method'         => 'comp',
			'payment_status'         => 'comp',
			'amount_paid'            => 0.00,
			'transaction_id'         => 'comp',
			'bypass_capacity'        => $override_capacity,
			'bypass_membership_check' => true,
			// Admin / instructor-initiated bookings are a deliberate studio
			// action — skip the requires_approval gate (rule 125's
			// admin-bypass contract; audit D1 F4).
			'bypass_approval_check'   => true,
			// Instructor walk-in: independent of the student self-registration
			// window and the "already started" guard (see record_walkin's
			// same-day bound for the outer limit).
			'bypass_registration_window' => true,
			'bypass_started_gate'     => true,
			// Walk-in client may not have signed the studio/class waiver yet;
			// book anyway and flag it 'waiver pending' for the studio to collect.
			'bypass_waiver'           => true,
			'bypass_intake'           => true,
		] );

		if ( ! isset( $result['status'] ) || 'confirmed' !== $result['status'] ) {
			return [
				'outcome'     => 'error',
				'label'       => (string) ( $result['message'] ?? __( 'Could not create booking.', 'gather-grove-booking' ) ),
				'booking_id'  => 0,
				'client_id'   => $client_id,
				'client_name' => $display_name,
			];
		}

		$booking_id = (int) $result['booking_id'];
		self::stamp_attendance( $session_id, $booking_id, $client_id );

		return [
			'outcome'     => 'comp',
			'label'       => __( 'Comped — no charge', 'gather-grove-booking' ),
			'booking_id'  => $booking_id,
			'client_id'   => $client_id,
			'client_name' => $display_name,
		];
	}

	/**
	 * Invoice path — booking created at payment_status='pending',
	 * payment_method='invoice', then InvoiceService generates + sends.
	 * BookingCleanupJob excludes payment_method='invoice' so the pending
	 * booking is not swept by the 15-minute sweeper.
	 */
	private static function create_invoice_booking(
		int $session_id,
		int $client_id,
		string $display_name,
		float $drop_in_price,
		int $class_id,
		bool $override_capacity,
		string $class_name
	): array {
		$service = new BookingService();
		$result  = $service->create_booking( [
			'session_id'             => $session_id,
			'client_id'              => $client_id,
			'booking_type'           => 'dropin',
			'payment_method'         => 'invoice',
			'payment_status'         => 'pending',
			'amount_paid'            => 0.00,
			'bypass_capacity'        => $override_capacity,
			'bypass_membership_check' => true,
			// Admin / instructor-initiated bookings are a deliberate studio
			// action — skip the requires_approval gate (rule 125's
			// admin-bypass contract; audit D1 F4).
			'bypass_approval_check'   => true,
			// Instructor walk-in: independent of the student self-registration
			// window and the "already started" guard (see record_walkin's
			// same-day bound for the outer limit).
			'bypass_registration_window' => true,
			'bypass_started_gate'     => true,
			// Walk-in client may not have signed the studio/class waiver yet;
			// book anyway and flag it 'waiver pending' for the studio to collect.
			'bypass_waiver'           => true,
			'bypass_intake'           => true,
		] );

		if ( ! isset( $result['status'] ) || 'confirmed' !== $result['status'] ) {
			return [
				'outcome'     => 'error',
				'label'       => (string) ( $result['message'] ?? __( 'Could not create booking.', 'gather-grove-booking' ) ),
				'booking_id'  => 0,
				'client_id'   => $client_id,
				'client_name' => $display_name,
			];
		}

		$booking_id = (int) $result['booking_id'];
		self::stamp_attendance( $session_id, $booking_id, $client_id );

		if ( $drop_in_price <= 0 ) {
			// No drop-in price configured — leave the booking as pending and
			// flag so the studio reconciles manually. Better than pretending
			// we invoiced.
			Logger::warning( 'Walk-in invoice skipped: no drop-in price configured', [
				'booking_id' => $booking_id,
				'class_id'   => $class_id,
			] );
			return [
				'outcome'     => 'invoice_pending_price',
				'label'       => __( 'Added — no drop-in price set; studio must reconcile.', 'gather-grove-booking' ),
				'booking_id'  => $booking_id,
				'client_id'   => $client_id,
				'client_name' => $display_name,
			];
		}

		$description = sprintf(
			/* translators: %s: class name. */
			__( 'Drop-in: %s', 'gather-grove-booking' ),
			$class_name
		);

		// InvoiceService keys invoices on a WP USER id (get_userdata at create
		// AND at send) — $client_id here is a gg_clients.id. Passing it raw
		// cross-wires the invoice to whichever unrelated WP user shares the
		// number (or fails when none does). Resolve the owning user first.
		global $wpdb;
		$invoice_user_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT user_id FROM %i WHERE id = %d LIMIT 1',
				DbTables::clients(),
				$client_id
			)
		);
		if ( $invoice_user_id <= 0 ) {
			Logger::warning( 'Walk-in invoice skipped: client has no WP user to invoice', [
				'booking_id' => $booking_id,
				'client_id'  => $client_id,
			] );
			return [
				'outcome'     => 'invoice_pending_price',
				'label'       => __( 'Added — client has no account to invoice; studio must reconcile.', 'gather-grove-booking' ),
				'booking_id'  => $booking_id,
				'client_id'   => $client_id,
				'client_name' => $display_name,
			];
		}

		$invoice_id = InvoiceService::create_invoice(
			$invoice_user_id,
			$drop_in_price,
			$description,
			'booking',
			$booking_id
		);

		if ( is_wp_error( $invoice_id ) ) {
			Logger::error( 'Walk-in invoice creation failed', [
				'booking_id' => $booking_id,
				'error'      => $invoice_id->get_error_message(),
			] );
			return [
				'outcome'     => 'invoice_failed',
				'label'       => __( 'Added — invoice could not be generated. Check logs.', 'gather-grove-booking' ),
				'booking_id'  => $booking_id,
				'client_id'   => $client_id,
				'client_name' => $display_name,
			];
		}

		$send_result = InvoiceService::send_invoice_email( (int) $invoice_id );
		if ( is_wp_error( $send_result ) ) {
			Logger::warning( 'Walk-in invoice send failed', [
				'booking_id' => $booking_id,
				'invoice_id' => $invoice_id,
				'error'      => $send_result->get_error_message(),
			] );
		}

		return [
			'outcome'     => 'invoice',
			'label'       => sprintf(
				/* translators: 1: formatted amount, 2: email address (the recipient). */
				__( 'Invoice for %1$s sent', 'gather-grove-booking' ),
				number_format_i18n( $drop_in_price, 2 )
			),
			'booking_id'  => $booking_id,
			'client_id'   => $client_id,
			'client_name' => $display_name,
		];
	}

	/**
	 * Upsert the attendance row as `attended`. Preserves an existing row
	 * if one was already recorded for this booking (instructor double-
	 * checking wouldn't overwrite). Public: the admin past-session manual
	 * booking (ManualBookingAjax) stamps backfilled bookings the same way.
	 */
	public static function stamp_attendance( int $session_id, int $booking_id, int $client_id ): void {
		global $wpdb;

		if ( $booking_id <= 0 ) {
			return;
		}

		$attendance_t = DbTables::attendance();
		$existing_id  = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE booking_id = %d",
				$attendance_t,
				$booking_id
			)
		);

		$now = current_time( 'mysql', true );

		if ( $existing_id ) {
			$wpdb->update(
				$attendance_t,
				[
					'status'        => 'attended',
					'checked_in_at' => $now,
					'checked_in_by' => get_current_user_id(), // Who checked them in (rule 243).
				],
				[ 'id' => absint( $existing_id ) ],
				[ '%s', '%s', '%d' ],
				[ '%d' ]
			);
			$attendance_id = absint( $existing_id );
		} else {
			$wpdb->insert(
				$attendance_t,
				[
					'session_id'    => $session_id,
					'booking_id'    => $booking_id,
					'client_id'     => $client_id,
					'status'        => 'attended',
					'checked_in_at' => $now,
					'checked_in_by' => get_current_user_id(), // Who checked them in (rule 243).
				],
				[ '%d', '%d', '%d', '%s', '%s', '%d' ]
			);
			$attendance_id = (int) $wpdb->insert_id;
		}

		do_action(
			'gather_grove_attendance_marked_attended',
			$attendance_id,
			$booking_id,
			$session_id,
			$client_id ?: null
		);

		// Bundle-handshakes §2.3 (THE MOAT) — slash-style bridge event for
		// Courses lesson completion. Guests + orphaned clients skipped.
		if ( $client_id ) {
			$user_id = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT user_id FROM %i WHERE id = %d",
				DbTables::clients(),
				$client_id
			) );
			if ( $user_id > 0 ) {
				do_action(
					'gather_grove/booking/attendance_recorded',
					$session_id,
					[ $user_id ]
				);
				// Bundle-handshakes §2.8 activity stream — walk-in's actor
				// is the current admin / instructor recording the walk-in.
				\GatherGrove\Booking\Services\ActivityEmitter::session_attended(
					$user_id,
					$session_id,
					$booking_id,
					get_current_user_id()
				);
			}
		}
	}
}
