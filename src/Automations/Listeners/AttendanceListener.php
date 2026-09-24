<?php
/**
 * Schedules attendance-driven automations.
 *
 * Listens to the `gather_grove_attendance_marked_attended` and
 * `gather_grove_attendance_marked_no_show` actions fired by:
 *   - SessionCompletionJob (auto-completion path)
 *   - AttendancePage (Front Desk admin)
 *   - InstructorController (instructor portal REST)
 *   - WalkInService (walk-ins)
 *   - BookingsPage (admin bulk action)
 *
 * Phase 1.5 scope:
 *   - milestone_class_count   (immediate, when count hits 10/25/50/100)
 *   - review_request          (end_at + N hours, after Nth attended)
 *   - no_show_followup        (next 10am local, on no_show)
 *
 * Side effect: lazy-populates gg_clients.first_booking_at on the
 * client's first attended row so the booking_anniversary sweep can
 * find them next year.
 *
 * The action signature is consistent across both events:
 *   ($attendance_id, $booking_id, $session_id, ?$client_id)
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Automations\Listeners;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Automations\AutomationConfig;
use GatherGrove\Booking\Automations\AutomationScheduler;
use GatherGrove\Booking\Automations\AutomationType;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\Logger;

final class AttendanceListener {

	/**
	 * Class-count milestones that fire milestone_class_count.
	 */
	private const MILESTONES = [ 10, 25, 50, 100 ];

	public function init(): void {
		add_action( 'gather_grove_attendance_marked_attended', [ $this, 'on_attended' ], 10, 4 );
		add_action( 'gather_grove_attendance_marked_no_show',  [ $this, 'on_no_show' ], 10, 4 );
	}

	public function on_attended( int $attendance_id, int $booking_id, int $session_id, ?int $client_id ): void {
		if ( ! $client_id || $client_id <= 0 ) {
			return;
		}

		$this->maybe_populate_first_booking_at( $client_id );

		$attended_count = $this->count_attended( $client_id );
		if ( $attended_count <= 0 ) {
			return;
		}

		$this->maybe_schedule_milestone( $client_id, $attended_count );
		$this->maybe_schedule_review_request( $client_id, $session_id, $attended_count );
	}

	public function on_no_show( int $attendance_id, int $booking_id, int $session_id, ?int $client_id ): void {
		$type = AutomationType::NO_SHOW_FOLLOWUP;
		if ( ! AutomationConfig::is_enabled( $type ) ) {
			return;
		}

		// Resolve when to send: next 10am local, in the location's timezone.
		try {
			global $wpdb;
			$session = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT location_id FROM %i WHERE id = %d",
					DbTables::sessions(),
					$session_id
				)
			);

			$tz_string = '';
			if ( $session && ! empty( $session->location_id ) ) {
				$tz_string = (string) get_post_meta( (int) $session->location_id, 'gg_location_timezone', true );
			}
			if ( '' === $tz_string ) {
				$tz_string = DateTimeHelper::get_site_timezone();
			}

			$tz       = new \DateTimeZone( $tz_string );
			$now      = new \DateTimeImmutable( 'now', $tz );
			$candidate = $now->setTime( 10, 0, 0 );
			if ( $candidate <= $now ) {
				$candidate = $candidate->modify( '+1 day' );
			}
			$when = $candidate->setTimezone( new \DateTimeZone( 'UTC' ) );
		} catch ( \Throwable $e ) {
			Logger::error( 'AttendanceListener: no_show datetime build failed', [ 'error' => $e->getMessage() ] );
			return;
		}

		AutomationScheduler::schedule(
			$type,
			$when,
			[
				'client_id'       => $client_id ?: null,
				'related_id'      => $booking_id,
				'related_type'    => 'booking',
				'idempotency_key' => $type . ':booking_' . $booking_id,
			]
		);
	}

	/**
	 * Updates first_booking_at on first attended row. The column is
	 * cached for fast booking_anniversary sweeps; once populated we
	 * never overwrite (the value should reflect the chronological
	 * first booking, not the most recent attended one).
	 */
	private function maybe_populate_first_booking_at( int $client_id ): void {
		global $wpdb;

		$existing = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT first_booking_at FROM %i WHERE id = %d",
				DbTables::clients(),
				$client_id
			)
		);

		if ( ! empty( $existing ) ) {
			return;
		}

		// Use the earliest confirmed/attended booking's created_at —
		// matches the backfill query in AutomationDailySweepJob so a
		// client who's been around longer than the column has been
		// populated retroactively.
		$earliest = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT MIN(created_at)
				 FROM %i
				 WHERE client_id = %d
				   AND status IN ('confirmed','attended')",
				DbTables::bookings(),
				$client_id
			)
		);

		if ( empty( $earliest ) ) {
			return;
		}

		$wpdb->update(
			DbTables::clients(),
			[ 'first_booking_at' => $earliest ],
			[ 'id' => $client_id ],
			[ '%s' ],
			[ '%d' ]
		);
	}

	/**
	 * Returns the client's total attended booking count (across all
	 * sessions, not just this one).
	 */
	private function count_attended( int $client_id ): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*)
				 FROM %i a
				 JOIN %i b ON b.id = a.booking_id
				 WHERE b.client_id = %d
				   AND a.status = 'attended'",
				DbTables::attendance(),
				DbTables::bookings(),
				$client_id
			)
		);
	}

	private function maybe_schedule_milestone( int $client_id, int $count ): void {
		$type = AutomationType::MILESTONE_CLASS_COUNT;
		if ( ! AutomationConfig::is_enabled( $type ) ) {
			return;
		}
		if ( ! in_array( $count, self::MILESTONES, true ) ) {
			return;
		}

		AutomationScheduler::schedule(
			$type,
			'now',
			[
				'client_id'       => $client_id,
				'related_id'      => $client_id,
				'related_type'    => 'client',
				'idempotency_key' => $type . ':client_' . $client_id . ':' . $count,
				'payload'         => [ 'milestone' => $count ],
			]
		);
	}

	private function maybe_schedule_review_request( int $client_id, int $session_id, int $count ): void {
		$type = AutomationType::REVIEW_REQUEST;
		if ( ! AutomationConfig::is_enabled( $type ) ) {
			return;
		}

		// Single-shot per client. Short-circuit before the count match
		// check so a re-mark of an already-attended row doesn't churn.
		$idempotency_key = $type . ':client_' . $client_id;
		if ( AutomationScheduler::exists( $idempotency_key ) ) {
			return;
		}

		// `extras.after_count` is the Nth attended class that triggers the
		// ask (default 3); `delay` is what the Settings page labels "Trigger
		// after (hours)" and is the send offset from the session end. They
		// used to be conflated — the count always won and the hours were a
		// hard-coded 4, so the studio's setting changed nothing.
		$resolved    = AutomationConfig::resolve( $type );
		$after_n     = (int) ( $resolved['extras']['after_count'] ?? 0 );
		if ( $after_n <= 0 ) {
			$after_n = 3;
		}
		$delay_hours = is_int( $resolved['delay'] ?? null ) && $resolved['delay'] >= 0
			? (int) $resolved['delay']
			: 4;

		if ( $count !== $after_n ) {
			return;
		}

		// Schedule for session.end + the configured hours so the email
		// lands while the experience is fresh but not the moment they
		// walk out the door.
		try {
			global $wpdb;
			$session = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT end_datetime FROM %i WHERE id = %d",
					DbTables::sessions(),
					$session_id
				)
			);
			$end_utc = $session ? (string) $session->end_datetime : '';
			if ( '' === $end_utc ) {
				$end_utc = gmdate( 'Y-m-d H:i:s' );
			}
			$end         = new \DateTimeImmutable( $end_utc, new \DateTimeZone( 'UTC' ) );
			$when        = $end->modify( '+' . $delay_hours . ' hours' );
		} catch ( \Throwable $e ) {
			Logger::error( 'AttendanceListener: review_request datetime build failed', [ 'error' => $e->getMessage() ] );
			return;
		}

		AutomationScheduler::schedule(
			$type,
			$when,
			[
				'client_id'       => $client_id,
				'related_id'      => $client_id,
				'related_type'    => 'client',
				'idempotency_key' => $idempotency_key,
				'payload'         => [ 'after_count' => $after_n ],
			]
		);
	}
}
