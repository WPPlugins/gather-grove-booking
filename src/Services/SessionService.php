<?php
/**
 * Session management service.
 *
 * Handles manual session creation, cancellation, and capacity adjustments.
 * Automated session generation lives in Cron\SessionGenerator.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Cron\SessionGenerator;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\Logger;

final class SessionService {

	/** Allowed scope values for {@see cancel_sessions()}. */
	private const ALLOWED_SCOPES = [ 'single', 'following', 'all' ];

	/**
	 * Registers WP hooks owned by this service. Called once from Plugin::init().
	 */
	public function init(): void {
		add_action(
			'gather_grove_generate_sessions_for_class',
			[ $this, 'handle_generate_for_class' ]
		);

		// Studio cancelled a session → give every booking back what it used
		// (1.183.0). Priority 100 = after SessionCancelledEmail (priority 10),
		// which finds its recipients among the CONFIRMED bookings. A hook, not
		// a call inside cancel_session(), because four different places
		// cancel a session (this service, the Sessions admin page, the class
		// post type, the series cancel) and every one fires this action.
		add_action( 'gather_grove_session_cancelled', [ $this, 'retire_bookings_after_cancel' ], 100, 2 );
	}

	/**
	 * Handler for gather_grove_session_cancelled (priority 100). Idempotent:
	 * paths that already cancelled their bookings leave nothing to retire.
	 *
	 * @param int    $session_id Cancelled session.
	 * @param string $reason     Optional reason from the canceller.
	 */
	public function retire_bookings_after_cancel( int $session_id, $reason = '' ): void {
		( new BookingService() )->retire_bookings_for_cancelled_session(
			$session_id,
			'' !== (string) $reason ? (string) $reason : __( 'Session cancelled by the studio', 'gather-grove-booking' )
		);
	}

	/**
	 * Handler for gather_grove_generate_sessions_for_class.
	 *
	 * Fired by ClassMetaBox after saving a class with status = 'active' and a
	 * valid recurrence rule, so studio owners see sessions immediately rather
	 * than waiting for the daily cron.
	 *
	 * @param int $class_id The ggrove_class post ID.
	 */
	public function handle_generate_for_class( int $class_id ): void {
		if ( $class_id <= 0 ) {
			return;
		}

		( new SessionGenerator() )->generate_for_class( $class_id );
	}

	/**
	 * Cancels a single session and fires the cancellation hooks.
	 *
	 * The shared cancellation path for every caller (admin Sessions page, the
	 * instructor dashboard, future automations): flips status to 'cancelled' and
	 * fires `gather_grove_session_cancelled` (NotificationService emails booked
	 * clients; refund / cleanup listeners ride the same hook) plus the slash-style
	 * `gather_grove/booking/session_cancelled` bridge (Courses / Communities).
	 *
	 * Idempotent: a missing or already-cancelled session is a no-op (returns
	 * false), so a double-submit never double-fires the client notifications.
	 *
	 * @param int    $session_id  Session to cancel.
	 * @param string $reason      Optional cancellation reason (passed to listeners).
	 *
	 * @return bool  True if this call cancelled the session; false on no-op/error.
	 */
	public function cancel_session( int $session_id, string $reason = '' ): bool {
		global $wpdb;

		$sessions_t = DbTables::sessions();

		$session = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, status FROM %i WHERE id = %d",
				$sessions_t,
				$session_id
			)
		);

		if ( ! $session || 'cancelled' === $session->status ) {
			return false;
		}

		$updated = $wpdb->update(
			$sessions_t,
			[ 'status' => 'cancelled' ],
			[ 'id' => $session_id ],
			[ '%s' ],
			[ '%d' ]
		);

		if ( false === $updated ) {
			Logger::error( 'SessionService::cancel_session — status UPDATE failed', [ 'session_id' => $session_id ] );
			return false;
		}

		// Notify clients + bridge to sibling plugins. Mirrors
		// SessionsPage::ajax_cancel_session so admin + instructor share one path.
		do_action( 'gather_grove_session_cancelled', $session_id, $reason );
		do_action( 'gather_grove/booking/session_cancelled', $session_id );

		// Bookings are retired + refunded by retire_bookings_after_cancel(),
		// hooked on the first action above at priority 100 (1.183.0).

		return true;
	}

	/**
	 * Cancels one or more sessions in a recurring class series.
	 *
	 * Scope values:
	 *   - 'single'    — only the target session is cancelled.
	 *   - 'following' — the target session and every subsequent scheduled
	 *                   session for the same class are cancelled, and the
	 *                   parent class is paused (gg_class_status = 'paused').
	 *   - 'all'       — every scheduled session for the parent class is
	 *                   cancelled, and the class is archived
	 *                   (gg_class_status = 'archived').
	 *
	 * For each cancelled session, all confirmed bookings are cancelled,
	 * seats_taken is decremented, and the gather_grove_booking_cancelled +
	 * gather_grove_session_cancelled actions fire so NotificationService can
	 * dispatch emails out-of-band.
	 *
	 * @param int    $session_id    Target session row ID in {prefix}gg_sessions.
	 * @param string $scope         One of: 'single' | 'following' | 'all'.
	 * @param string $reason        Optional cancellation reason (sent to clients).
	 * @param int    $cancelled_by  WP user ID of the staff member performing the action.
	 *
	 * @return array{
	 *   sessions_cancelled: int,
	 *   bookings_cancelled: int,
	 *   notifications_sent: int,
	 *   errors: array<int, string>,
	 * }
	 *
	 * @throws \InvalidArgumentException If $scope is not in the whitelist.
	 * @throws \RuntimeException         If the target session does not exist.
	 */
	public function cancel_sessions(
		int $session_id,
		string $scope,
		string $reason = '',
		int $cancelled_by = 0
	): array {
		if ( ! in_array( $scope, self::ALLOWED_SCOPES, true ) ) {
			throw new \InvalidArgumentException(
				esc_html( sprintf( 'Invalid cancellation scope "%s".', $scope ) )
			);
		}

		global $wpdb;
		$sessions_t = DbTables::sessions();
		$bookings_t = DbTables::bookings();

		$results = [
			'sessions_cancelled' => 0,
			'bookings_cancelled' => 0,
			'notifications_sent' => 0,
			'errors'             => [],
		];

		// (a) Fetch the target session.
		$target_session = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, class_id, start_datetime FROM %i WHERE id = %d",
				$sessions_t,
				$session_id
			)
		);

		if ( ! $target_session ) {
			throw new \RuntimeException(
				esc_html( sprintf( 'Session %d not found.', $session_id ) )
			);
		}

		$class_id = (int) $target_session->class_id;

		// (b) Build the list of session IDs to cancel based on scope.
		switch ( $scope ) {
			case 'single':
				$session_ids = [ $session_id ];
				break;

			case 'following':
				$session_ids = $wpdb->get_col(
					$wpdb->prepare(
						"SELECT id FROM %i
						 WHERE class_id = %d
						   AND start_datetime >= %s
						   AND status = %s
						 ORDER BY start_datetime ASC",
						$sessions_t,
						$class_id,
						$target_session->start_datetime,
						'scheduled'
					)
				);
				break;

			case 'all':
			default:
				$session_ids = $wpdb->get_col(
					$wpdb->prepare(
						"SELECT id FROM %i
						 WHERE class_id = %d
						   AND status = %s
						 ORDER BY start_datetime ASC",
						$sessions_t,
						$class_id,
						'scheduled'
					)
				);
				break;
		}

		$session_ids = array_map( 'absint', (array) $session_ids );
		$session_ids = array_values( array_filter( $session_ids ) );

		$now_utc = current_time( 'mysql', true );

		// (c) Cancel each session and its confirmed bookings.
		foreach ( $session_ids as $sid ) {
			// i. Mark the session cancelled.
			$updated = $wpdb->update(
				$sessions_t,
				[
					'status'     => 'cancelled',
					'notes'      => $reason,
					'updated_at' => $now_utc,
				],
				[ 'id' => $sid ],
				[ '%s', '%s', '%s' ],
				[ '%d' ]
			);

			if ( false === $updated ) {
				$results['errors'][] = sprintf(
					'Failed to update session %d: %s',
					$sid,
					$wpdb->last_error
				);
				continue;
			}

			$results['sessions_cancelled']++;

			// ii. Pull confirmed bookings for this session.
			$bookings = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM %i
					 WHERE session_id = %d
					   AND status = %s",
					$bookings_t,
					$sid,
					'confirmed'
				)
			);

			if ( ! is_array( $bookings ) ) {
				$bookings = [];
			}

			// iii. Cancel each booking and decrement seats_taken.
			foreach ( $bookings as $booking ) {
				$booking_id = absint( $booking->id );
				if ( $booking_id <= 0 ) {
					continue;
				}

				$booking_updated = $wpdb->update(
					$bookings_t,
					[
						'status'              => 'cancelled',
						'cancelled_at'        => $now_utc,
						'cancellation_reason' => $reason,
						'updated_at'          => $now_utc,
					],
					[ 'id' => $booking_id ],
					[ '%s', '%s', '%s', '%s' ],
					[ '%d' ]
				);

				if ( false === $booking_updated ) {
					$results['errors'][] = sprintf(
						'Failed to cancel booking %d: %s',
						$booking_id,
						$wpdb->last_error
					);
					continue;
				}

				// Decrement seats_taken with GREATEST(0, …) guard.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->query(
					$wpdb->prepare(
						"UPDATE %i
						 SET seats_taken = GREATEST(0, seats_taken - 1)
						 WHERE id = %d",
						$sessions_t,
						$sid
					)
				);

				$results['bookings_cancelled']++;

				// Hand back what the booking used — pack session, session
				// credit, studio credit, invoice (1.183.0; the studio cancelled,
				// so never a late cancel). Before this a series cancel kept it all.
				( new BookingService() )->restore_entitlements( $booking, [
					'balance_reason' => __( 'Class cancelled by the studio — returned to credit', 'gather-grove-booking' ),
				] );
				// The studio cancelled: a card payment always goes back to the card (1.184.0).
				\GatherGrove\Booking\Services\CancellationRefund::refund(
					$booking,
					\GatherGrove\Booking\Services\CancellationRefund::TO_CARD,
					__( 'Class cancelled by the studio — refunded', 'gather-grove-booking' )
				);

				/**
				 * Fires after a booking is cancelled as part of a series cancellation.
				 *
				 * NotificationService listens to this hook and dispatches the
				 * BookingCancelledEmail.
				 */
				do_action( 'gather_grove_booking_cancelled', $booking_id, $reason );

				// One booking_cancelled email per cancelled booking.
				$results['notifications_sent']++;
			}

			// iv. Fire the session-level cancellation hook.
			do_action( 'gather_grove_session_cancelled', $sid );

			// Bundle-handshakes §2.5 — slash-style bridge event for Courses
			// (cohort drip slip) and Communities (pre-class lobby archive).
			do_action( 'gather_grove/booking/session_cancelled', $sid );
		}

		// (d) For 'following' / 'all', update the parent class status so the
		// session generator stops producing new occurrences.
		if ( 'all' === $scope ) {
			update_post_meta( $class_id, 'gg_class_status', 'archived' );
			Logger::info(
				'Class archived as part of full series cancellation.',
				[
					'class_id'     => $class_id,
					'cancelled_by' => $cancelled_by,
				]
			);
		} elseif ( 'following' === $scope ) {
			update_post_meta( $class_id, 'gg_class_status', 'paused' );
			Logger::info(
				'Class paused as part of forward series cancellation.',
				[
					'class_id'     => $class_id,
					'cancelled_by' => $cancelled_by,
				]
			);
		}

		// (e) Audit log for the full operation.
		Logger::info(
			'Series cancellation completed',
			[
				'scope'              => $scope,
				'class_id'           => $class_id,
				'sessions_cancelled' => $results['sessions_cancelled'],
				'bookings_cancelled' => $results['bookings_cancelled'],
				'notifications_sent' => $results['notifications_sent'],
				'cancelled_by'       => $cancelled_by,
				'errors'             => count( $results['errors'] ),
			]
		);

		// (f) Return the results array.
		return $results;
	}
}
