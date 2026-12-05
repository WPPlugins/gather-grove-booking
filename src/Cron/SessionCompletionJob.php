<?php
/**
 * Auto-completes sessions whose end_datetime has passed without manual completion.
 *
 * Runs daily via WP-Cron on the gather_grove_complete_past_sessions hook.
 *
 * For each session completed:
 *  - Sets status → 'completed'
 *  - For each confirmed booking on the session:
 *      If an attendance record already exists (created by manual check-in):
 *      leave it alone.
 *      If no attendance record exists: create one with status = 'attended',
 *      reflecting the assumption that confirmed clients showed up unless
 *      explicitly marked otherwise.
 *
 * Processes in batches of BATCH_SIZE to prevent timeout on sites with many
 * past sessions.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Cron;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\Logger;

final class SessionCompletionJob {

	/**
	 * Maximum sessions to process per cron run.
	 */
	private const BATCH_SIZE = 100;

	/**
	 * The WP-Cron hook name for this job.
	 */
	public const HOOK = 'gather_grove_complete_past_sessions';

	/**
	 * Entry point called by the cron hook.
	 *
	 * Finds all past scheduled sessions and completes them.
	 *
	 * @return void
	 */
	public function run(): void {
		global $wpdb;

		Logger::info( 'SessionCompletionJob: started.' );

		$sessions_t   = DbTables::sessions();
		$bookings_t   = DbTables::bookings();
		$attendance_t = DbTables::attendance();

		// Fetch past sessions that are still 'scheduled'. Use end_datetime so
		// we don't complete a session mid-class. Guard: end_datetime must be
		// non-null.
		$sessions = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id
				 FROM %i
				 WHERE status = 'scheduled'
				   AND end_datetime IS NOT NULL
				   AND end_datetime < UTC_TIMESTAMP()
				 ORDER BY end_datetime ASC
				 LIMIT %d",
				$sessions_t,
				self::BATCH_SIZE
			)
		);

		if ( empty( $sessions ) ) {
			Logger::info( 'SessionCompletionJob: no past sessions to complete.' );
			return;
		}

		$completed_count   = 0;
		$attendance_seeded = 0;

		foreach ( $sessions as $session ) {
			$session_id = absint( $session->id );

			// 1. Mark the session completed.
			$updated = $wpdb->update(
				$sessions_t,
				[
					'status'     => 'completed',
					'updated_at' => current_time( 'mysql', true ),
				],
				[ 'id' => $session_id ],
				[ '%s', '%s' ],
				[ '%d' ]
			);

			if ( false === $updated ) {
				Logger::error(
					'SessionCompletionJob: failed to update session status.',
					[
						'session_id' => $session_id,
						'db_error'   => $wpdb->last_error,
					]
				);
				continue;
			}

			++$completed_count;

			// 2. Fetch all confirmed bookings for this session — with the
			//    linked WP user joined in, so the Member resolution below
			//    (bundle-handshakes §2.3) is not a statement per booking.
			$bookings = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT b.id, b.client_id, c.user_id
					 FROM %i b
					 LEFT JOIN %i c ON c.id = b.client_id
					 WHERE b.session_id = %d
					   AND b.status = 'confirmed'",
					$bookings_t,
					DbTables::clients(),
					$session_id
				)
			);

			if ( empty( $bookings ) ) {
				continue;
			}

			$now = current_time( 'mysql', true );

			// 3. Existing attendance records for this session in ONE read
			//    (manual check-ins at Front Desk / the instructor roster). The
			//    old per-booking probe was a statement each, on a column that
			//    had no index of its own.
			$existing_rows = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT booking_id
					 FROM %i
					 WHERE session_id = %d",
					$attendance_t,
					$session_id
				)
			);
			$already_recorded = array_fill_keys( array_map( 'intval', (array) $existing_rows ), true );

			foreach ( $bookings as $booking ) {
				$booking_id = absint( $booking->id );
				$client_id  = $booking->client_id
					? absint( $booking->client_id )
					: null;

				if ( isset( $already_recorded[ $booking_id ] ) ) {
					// Manual check-in data takes priority over auto-completion.
					continue;
				}

				// 4. No record exists — seed with 'attended'. Studio owner can
				//    retroactively mark no-shows on the Attendance page.
				$wpdb->insert(
					$attendance_t,
					[
						'session_id'    => $session_id,
						'booking_id'    => $booking_id,
						'client_id'     => $client_id,
						'status'        => 'attended',
						'checked_in_at' => $now,
						// 0 = recorded by this job, not a staff check-in (rule 243).
						'checked_in_by' => 0,
					],
					[ '%d', '%d', '%d', '%s', '%s', '%d' ]
				);

				$attendance_id = (int) $wpdb->insert_id;
				++$attendance_seeded;

				/**
				 * Fires when an attendance row is recorded as 'attended'.
				 *
				 * @param int      $attendance_id  Row ID in gg_attendance.
				 * @param int      $booking_id     Row ID in gg_bookings.
				 * @param int      $session_id     Row ID in gg_sessions.
				 * @param int|null $client_id      gg_clients.id or null for guests.
				 */
				do_action(
					'gather_grove_attendance_marked_attended',
					$attendance_id,
					$booking_id,
					$session_id,
					$client_id
				);

				// Bundle-handshakes §2.3 (THE MOAT) — emit the canonical
				// slash-style bridge event Courses listens to for lesson
				// completion. Payload is an array of WP user IDs ("Members"
				// per data-model.md §2.1). Guests (null client_id) and
				// orphaned clients (no linked WP user) are skipped — the
				// event is for resolvable Members only.
				if ( null !== $client_id ) {
					$user_id = (int) ( $booking->user_id ?? 0 );
					if ( $user_id > 0 ) {
						do_action(
							'gather_grove/booking/attendance_recorded',
							$session_id,
							[ $user_id ]
						);
						// Bundle-handshakes §2.8 activity stream — cron
						// auto-completion has no acting user (system actor).
						\GatherGrove\Booking\Services\ActivityEmitter::session_attended(
							$user_id,
							$session_id,
							$booking_id,
							0
						);
					}
				}
			}

			/**
			 * Fires after a session is auto-completed.
			 *
			 * Allows other systems to hook in (e.g. loyalty points in Phase 3).
			 *
			 * @param int $session_id The completed session ID.
			 */
			do_action( 'gather_grove_session_auto_completed', $session_id );

			/**
			 * Stable session-completed action used by AutomationScheduler
			 * listeners. Fires on every completion path — cron auto-complete
			 * here, plus any future manual-completion path. Keep both this
			 * and gather_grove_session_auto_completed in sync so existing
			 * subscribers don't break.
			 *
			 * @param int $session_id The completed session ID.
			 * @param string $source 'auto' for the nightly cron, 'manual' for an admin action.
			 */
			do_action( 'gather_grove_session_completed', $session_id, 'auto' );
		}

		Logger::info(
			'SessionCompletionJob: finished.',
			[
				'sessions_completed' => $completed_count,
				'attendance_seeded'  => $attendance_seeded,
			]
		);
	}
}
