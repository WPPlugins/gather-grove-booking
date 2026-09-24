<?php
/**
 * The post-commit notification fan-out for a course enrollment (rule 157).
 *
 * WHY THIS EXISTS: an enrollment is ONE purchase that fans out into N child
 * bookings. Both fan-out sites — EnrollmentService::create_enrollment() and
 * EnrollmentApprovalService::approve() — used to loop
 * `gather_grove_booking_payment_confirmed` over the children and leave it
 * there. That action carries two email handlers that know nothing about
 * enrollments, so every child produced a full pair: a booking confirmation to
 * the student and an immediate-cadence ping to the instructor. Buying a
 * four-week course delivered four of each, seconds apart; the eight-week Tai
 * Chi course delivered eight.
 *
 * The action itself still fires per child, and must: Zoom registration, the
 * automations engine, HookBridge's Communities roster and the approval
 * listener are all genuinely per-seat and would break if the fan-out were
 * collapsed at the hook. What is collapsed is the MAIL — the two email
 * handlers are suppressed per child (rule 53's transient mechanism, extended
 * here with an instructor-side twin), and one enrollment-shaped email is sent
 * to each party afterwards instead.
 *
 * Both call sites route through here so the two can never drift into
 * disagreeing about what a course purchase sounds like in an inbox.
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Notifications\EnrollmentCancelledEmail;
use GatherGrove\Booking\Notifications\EnrollmentConfirmedEmail;
use GatherGrove\Booking\Notifications\InstructorEnrollmentEmail;
use GatherGrove\Booking\Utilities\Logger;

final class EnrollmentNotifier {

	/**
	 * Transient prefix suppressing the client's per-booking CANCELLATION
	 * email. Read and cleared by NotificationService::on_booking_cancelled();
	 * the same literal BookingCleanupJob, ApprovalService and
	 * EnrollmentApprovalService spell out.
	 */
	public const SUPPRESS_CANCEL_PREFIX = 'gather_grove_suppress_cancel_';

	/**
	 * Transient prefix suppressing the client's per-booking confirmation
	 * (rule 53). Read and cleared by
	 * NotificationService::on_booking_payment_confirmed() at priority 10.
	 */
	public const SUPPRESS_CONFIRM_PREFIX = 'gather_grove_suppress_confirm_';

	/**
	 * Transient prefix suppressing the instructor's per-booking notification.
	 * Read and cleared by NotificationService::handle_instructor_notification()
	 * at priority 20. Deliberately a SEPARATE key from the client one: a comp
	 * enrollment silences the buyer's mail while still telling the instructor
	 * someone joined, so the two suppressions are not one switch.
	 */
	public const SUPPRESS_INSTRUCTOR_PREFIX = 'gather_grove_suppress_instructor_';

	/**
	 * TTL for both suppression transients, in seconds.
	 *
	 * Generous relative to the loop it guards (the action fires microseconds
	 * later, in-process) but bounded, so a fatal between setting the transient
	 * and firing the action cannot silence a later, unrelated booking that
	 * happens to reuse the id.
	 */
	private const SUPPRESS_TTL = 60;

	/**
	 * Runs the post-commit notification chain for a freshly-settled enrollment.
	 *
	 * MUST be called after COMMIT (rule 7) — it sends mail.
	 *
	 * @param int   $enrollment_id  Row ID in gg_enrollments.
	 * @param int   $client_id      gg_clients.id of the enrollee.
	 * @param int   $class_id       Enrollment-mode ggrove_class id.
	 * @param array $children       List of [ 'booking_id' => int, 'session_id' => int ].
	 * @param string $payment_status Settled status ('paid'/'free'/'comp'/'completed').
	 * @param bool  $send_client_email Whether the enrollee hears about it at all
	 *                                 (false for a silent admin comp, rule 52).
	 */
	public static function fan_out(
		int $enrollment_id,
		int $client_id,
		int $class_id,
		array $children,
		string $payment_status,
		bool $send_client_email = true
	): void {
		// 1. Silence the two per-booking email handlers BEFORE the action runs.
		//    Everything else listening on the action is untouched.
		foreach ( $children as $child ) {
			$booking_id = (int) ( $child['booking_id'] ?? 0 );
			if ( $booking_id <= 0 ) {
				continue;
			}
			set_transient( self::SUPPRESS_CONFIRM_PREFIX . $booking_id, 1, self::SUPPRESS_TTL );
			set_transient( self::SUPPRESS_INSTRUCTOR_PREFIX . $booking_id, 1, self::SUPPRESS_TTL );
		}

		// 2. The purchase receipt — the money document, unchanged. Fires first
		//    so the receipt lands ahead of the schedule email, matching the
		//    order a buyer saw before.
		do_action( 'gather_grove_enrollment_created', $enrollment_id, $client_id, $class_id );

		// 3. Per-child payment-confirmed. Still one per seat: Zoom
		//    registration, automations, the Communities lobby roster and the
		//    application-gate listener all need the seat-level signal.
		foreach ( $children as $child ) {
			$booking_id = (int) ( $child['booking_id'] ?? 0 );
			$session_id = (int) ( $child['session_id'] ?? 0 );
			if ( $booking_id <= 0 || $session_id <= 0 ) {
				continue;
			}

			do_action(
				'gather_grove_booking_payment_confirmed',
				$booking_id,
				$session_id,
				$client_id,
				$payment_status
			);
		}

		// 4. The one email each, in place of the N we just silenced.
		if ( $send_client_email ) {
			( new EnrollmentConfirmedEmail( $enrollment_id ) )->send();
		}

		self::notify_instructors( $enrollment_id, $children );

		Logger::info(
			'EnrollmentNotifier: enrollment fan-out complete.',
			[
				'enrollment_id'      => $enrollment_id,
				'children'           => count( $children ),
				'client_email_sent'  => $send_client_email,
			]
		);
	}

	/**
	 * Runs the post-commit notification chain for a cancelled enrollment —
	 * the cancel-side twin of fan_out().
	 *
	 * The per-child `gather_grove_booking_cancelled` action still fires once
	 * per released seat (cache invalidation, Zoom de-registration, the
	 * cross-plugin bridge are all per-seat) with its canonical
	 * `( int $booking_id, string $reason )` signature. What is collapsed is
	 * the MAIL: NotificationService's per-booking cancellation email is
	 * suppressed for every child (rule 53's cancel-side transient, set BEFORE
	 * the action fires) and one EnrollmentCancelledEmail goes out instead.
	 *
	 * MUST be called after COMMIT (rule 7) — it sends mail.
	 *
	 * @param int    $enrollment_id     Row ID in gg_enrollments.
	 * @param int    $client_id         gg_clients.id of the enrollee.
	 * @param int    $class_id          Enrollment-mode ggrove_class id.
	 * @param array  $children          List of [ 'booking_id' => int, 'session_id' => int ] — the children just cancelled.
	 * @param string $reason            Human-readable cancellation reason.
	 * @param float  $refund_amount     Amount refunded (0 when none was due).
	 * @param bool   $refund_issued     Whether the refund actually went through.
	 * @param bool   $send_client_email Whether the enrollee hears about it (false when
	 *                                  another email already covers it, e.g. a rejection).
	 */
	public static function cancel_fan_out(
		int $enrollment_id,
		int $client_id,
		int $class_id,
		array $children,
		string $reason,
		float $refund_amount = 0.0,
		bool $refund_issued = false,
		bool $send_client_email = true
	): void {
		$booking_ids = [];

		// 1. Silence the per-booking cancellation email BEFORE the action runs.
		foreach ( $children as $child ) {
			$booking_id = (int) ( $child['booking_id'] ?? 0 );
			if ( $booking_id <= 0 ) {
				continue;
			}
			$booking_ids[] = $booking_id;
			set_transient( self::SUPPRESS_CANCEL_PREFIX . $booking_id, true, self::SUPPRESS_TTL );
		}

		// 2. Per-child cancelled, canonical signature. Still one per seat.
		foreach ( $booking_ids as $booking_id ) {
			do_action( 'gather_grove_booking_cancelled', $booking_id, $reason );
		}

		// 3. The one email, in place of the N just silenced.
		if ( $send_client_email ) {
			( new EnrollmentCancelledEmail( $enrollment_id, $reason, $refund_amount, $refund_issued, $booking_ids ) )->send();
		}

		Logger::info(
			'EnrollmentNotifier: enrollment cancel fan-out complete.',
			[
				'enrollment_id'     => $enrollment_id,
				'client_id'         => $client_id,
				'class_id'          => $class_id,
				'children'          => count( $booking_ids ),
				'client_email_sent' => $send_client_email,
			]
		);
	}

	/**
	 * Sends one enrollment notification to each instructor actively teaching
	 * any session of the course.
	 *
	 * The team is the UNION across the child sessions, not the class's default
	 * roster: a course with a substitute on week three has two people who need
	 * to know, and SessionInstructors::for_session() is the only thing that
	 * knows which of them is actually on which date (rule 51 — a subbed-out
	 * lead is not in their own session's set).
	 *
	 * Cadence is honoured exactly as the per-booking handler does: only
	 * 'immediate' instructors are mailed here. 'daily'/'weekly' already receive
	 * these bookings through InstructorDigestDispatcher, which reads the
	 * bookings table and is unaffected by the suppression above; 'off' gets
	 * nothing, which is what it means.
	 *
	 * @param array $children List of [ 'booking_id' => int, 'session_id' => int ].
	 */
	private static function notify_instructors( int $enrollment_id, array $children ): void {
		$instructor_ids = [];

		foreach ( $children as $child ) {
			$session_id = (int) ( $child['session_id'] ?? 0 );
			if ( $session_id <= 0 ) {
				continue;
			}

			foreach ( SessionInstructors::for_session( $session_id ) as $instructor_id ) {
				$instructor_id = (int) $instructor_id;
				if ( $instructor_id > 0 ) {
					$instructor_ids[ $instructor_id ] = true;
				}
			}
		}

		foreach ( array_keys( $instructor_ids ) as $instructor_id ) {
			$cadence = get_post_meta( $instructor_id, 'gg_instructor_notification_cadence', true ) ?: 'immediate';
			if ( 'immediate' !== $cadence ) {
				continue;
			}

			( new InstructorEnrollmentEmail( $enrollment_id, $instructor_id ) )->send();

			Logger::info(
				'Instructor enrollment notification sent (immediate).',
				[
					'enrollment_id' => $enrollment_id,
					'instructor_id' => $instructor_id,
				]
			);
		}
	}
}
