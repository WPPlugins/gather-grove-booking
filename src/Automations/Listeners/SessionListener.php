<?php
/**
 * Schedules session-driven automations.
 *
 * Phase 1.2 scope:
 *   - post_class_followup (one row per attended booking, end_at + N hours)
 *   - first_class_followup (one row per first-time attendee, next 8am local)
 *
 * Phase 1.3 scope:
 *   - session_changed (one row per booked client, immediate)
 *   - substitute_assigned_client (one row per booked client, immediate)
 *
 * Hooks consumed:
 *   gather_grove_session_completed   ($session_id, $source)
 *   gather_grove_session_edited      ($session_id, $old, $new)
 *   gather_grove_substitute_assigned ($session_id, $sub_id, $original_id)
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

final class SessionListener {

	public function init(): void {
		add_action( 'gather_grove_session_completed',   [ $this, 'on_session_completed' ], 10, 2 );
		add_action( 'gather_grove_session_edited',      [ $this, 'on_session_edited' ], 10, 3 );
		add_action( 'gather_grove_substitute_assigned', [ $this, 'on_substitute_assigned' ], 10, 3 );
		add_action( 'gather_grove_session_cancelled',  [ $this, 'on_session_cancelled' ], 10, 1 );
	}

	/**
	 * A cancelled session has nothing left to prepare for: drop every pending
	 * prep / roster / changed / substitute row bound to it so nobody is told
	 * to bring a mat to a class that is not happening. The cancellation
	 * email itself is NotificationService's, not an automation.
	 */
	public function on_session_cancelled( int $session_id ): void {
		if ( $session_id <= 0 ) {
			return;
		}
		\GatherGrove\Booking\Models\Automation::cancel_pending_for_session( $session_id );
	}

	public function on_session_completed( int $session_id, string $source = 'auto' ): void {
		global $wpdb;

		if ( $session_id <= 0 ) {
			return;
		}

		$session = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, class_id, location_id, start_datetime, end_datetime
				 FROM %i
				 WHERE id = %d",
				DbTables::sessions(),
				$session_id
			)
		);
		if ( ! $session ) {
			return;
		}

		$attendees = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT a.id, a.booking_id, a.client_id
				 FROM %i a
				 WHERE a.session_id = %d
				   AND a.status = 'attended'",
				DbTables::attendance(),
				$session_id
			)
		);

		if ( empty( $attendees ) ) {
			return;
		}

		$location_tz = '';
		if ( ! empty( $session->location_id ) ) {
			$location_tz = (string) get_post_meta( (int) $session->location_id, 'gg_location_timezone', true );
		}

		$class_id = (int) ( $session->class_id ?? 0 );

		foreach ( $attendees as $att ) {
			$booking_id = (int) ( $att->booking_id ?? 0 );
			$client_id  = (int) ( $att->client_id ?? 0 );

			if ( $booking_id > 0 ) {
				$this->schedule_post_class_followup(
					$booking_id,
					$client_id,
					$class_id,
					(string) ( $session->end_datetime ?? '' )
				);
			}

			if ( $client_id > 0 ) {
				$this->maybe_schedule_first_class_followup(
					$client_id,
					$class_id,
					(string) ( $session->end_datetime ?? '' ),
					$location_tz
				);
			}
		}
	}

	private function schedule_post_class_followup(
		int $booking_id,
		int $client_id,
		int $class_id,
		string $end_datetime_utc
	): void {
		$type = AutomationType::POST_CLASS_FOLLOWUP;
		if ( ! AutomationConfig::is_enabled( $type, $class_id ?: null ) ) {
			return;
		}

		$hours = AutomationConfig::delay( $type, $class_id ?: null );
		if ( null === $hours || $hours < 0 ) {
			$hours = 3;
		}

		if ( '' === $end_datetime_utc ) {
			return;
		}

		try {
			$end  = new \DateTimeImmutable( $end_datetime_utc, new \DateTimeZone( 'UTC' ) );
			$when = $end->modify( '+' . $hours . ' hours' );
		} catch ( \Throwable $e ) {
			Logger::error( 'SessionListener: post-class datetime build failed', [ 'error' => $e->getMessage() ] );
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
				'payload'         => [ 'class_id' => $class_id ],
			]
		);
	}

	private function maybe_schedule_first_class_followup(
		int $client_id,
		int $class_id,
		string $end_datetime_utc,
		string $location_tz
	): void {
		global $wpdb;

		$type = AutomationType::FIRST_CLASS_FOLLOWUP;
		if ( ! AutomationConfig::is_enabled( $type ) ) {
			return;
		}

		// Single-shot per client — short-circuit before counting.
		$idempotency_key = $type . ':client_' . $client_id;
		if ( AutomationScheduler::exists( $idempotency_key ) ) {
			return;
		}

		// Count attended bookings for this client. The completion job has
		// already inserted this session's attendance rows by the time the
		// action fires, so a count of exactly 1 means this is their first.
		$attended = (int) $wpdb->get_var(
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

		if ( 1 !== $attended ) {
			return;
		}

		try {
			$tz   = '' !== $location_tz ? new \DateTimeZone( $location_tz ) : new \DateTimeZone( DateTimeHelper::get_site_timezone() );
			$end  = new \DateTimeImmutable( $end_datetime_utc ?: 'now', new \DateTimeZone( 'UTC' ) );
			$local = $end->setTimezone( $tz );

			// Next 08:00 local time strictly after the session end.
			$candidate = $local->setTime( 8, 0, 0 );
			if ( $candidate <= $local ) {
				$candidate = $candidate->modify( '+1 day' );
			}

			$when = $candidate->setTimezone( new \DateTimeZone( 'UTC' ) );
		} catch ( \Throwable $e ) {
			Logger::error( 'SessionListener: first-class datetime build failed', [ 'error' => $e->getMessage() ] );
			return;
		}

		$class_post = $class_id > 0 ? get_post( $class_id ) : null;

		AutomationScheduler::schedule(
			$type,
			$when,
			[
				'client_id'       => $client_id,
				'related_id'      => $client_id,
				'related_type'    => 'client',
				'idempotency_key' => $idempotency_key,
				'payload'         => [
					'class_id'   => $class_id,
					'class_name' => $class_post ? (string) $class_post->post_title : '',
				],
			]
		);
	}

	/**
	 * Schedules a session_changed row per confirmed booking when an admin
	 * edits the session's date/time/location/instructor (excluding pure
	 * substitute swaps — those have their own dedicated automation).
	 *
	 * @param array<string, mixed> $old
	 * @param array<string, mixed> $new
	 */
	public function on_session_edited( int $session_id, array $old, array $new ): void {
		global $wpdb;

		// A moved session drags its queued pre-class rows with it — the
		// roster and every attendee's prep email were scheduled against the
		// OLD start, and the scheduler refuses to re-queue a key that exists.
		// Runs before the enabled check: the shift is bookkeeping for other
		// automations, not part of the "your class changed" email.
		$this->shift_pending_rows( $session_id, (string) ( $old['start_datetime'] ?? '' ), (string) ( $new['start_datetime'] ?? '' ) );

		$type = AutomationType::SESSION_CHANGED;
		if ( ! AutomationConfig::is_enabled( $type ) ) {
			return;
		}

		$bookings = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, client_id
				 FROM %i
				 WHERE session_id = %d
				   AND status = 'confirmed'",
				DbTables::bookings(),
				$session_id
			)
		);

		if ( empty( $bookings ) ) {
			return;
		}

		$location_id = (int) ( $new['location_id'] ?? 0 );
		$location_tz = $location_id > 0
			? (string) get_post_meta( $location_id, 'gg_location_timezone', true )
			: '';
		if ( '' === $location_tz ) {
			$location_tz = DateTimeHelper::get_site_timezone();
		}

		$payload_base = [
			'old'         => $old,
			'new'         => $new,
			'location_tz' => $location_tz,
		];

		// Pin a single timestamp into the idempotency key so two near-
		// simultaneous edits each generate distinct rows. The same admin
		// resubmitting the form twice in <1s is the realistic worst case;
		// millisecond precision is overkill but free.
		$edit_stamp = (int) ( microtime( true ) * 1000 );

		foreach ( $bookings as $booking ) {
			$booking_id = (int) ( $booking->id ?? 0 );
			$client_id  = (int) ( $booking->client_id ?? 0 );
			if ( $booking_id <= 0 ) {
				continue;
			}

			AutomationScheduler::schedule(
				$type,
				'now',
				[
					'client_id'       => $client_id ?: null,
					'related_id'      => $booking_id,
					'related_type'    => 'booking',
					'idempotency_key' => $type . ':booking_' . $booking_id . ':' . $edit_stamp,
					'payload'         => $payload_base,
				]
			);
		}
	}

	private function shift_pending_rows( int $session_id, string $old_start_utc, string $new_start_utc ): void {
		if ( $session_id <= 0 || '' === $old_start_utc || '' === $new_start_utc || $old_start_utc === $new_start_utc ) {
			return;
		}

		try {
			$utc   = new \DateTimeZone( 'UTC' );
			$delta = ( new \DateTimeImmutable( $new_start_utc, $utc ) )->getTimestamp()
				- ( new \DateTimeImmutable( $old_start_utc, $utc ) )->getTimestamp();
		} catch ( \Throwable $e ) {
			Logger::error( 'SessionListener: reschedule delta build failed', [ 'error' => $e->getMessage() ] );
			return;
		}

		\GatherGrove\Booking\Models\Automation::shift_pending_for_session( $session_id, $delta );
	}

	/**
	 * Schedules a substitute_assigned_client row per confirmed booking on
	 * the session. Mirrors the existing instructor-facing email path —
	 * fires from the rule-51 action that already runs after a substitute
	 * is set on a session.
	 */
	public function on_substitute_assigned( int $session_id, int $sub_instructor_id, int $original_instructor_id ): void {
		global $wpdb;

		$type = AutomationType::SUBSTITUTE_ASSIGNED_CLIENT;
		if ( ! AutomationConfig::is_enabled( $type ) ) {
			return;
		}

		$bookings = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, client_id
				 FROM %i
				 WHERE session_id = %d
				   AND status = 'confirmed'",
				DbTables::bookings(),
				$session_id
			)
		);

		if ( empty( $bookings ) ) {
			return;
		}

		$payload = [
			'sub_instructor_id'      => $sub_instructor_id,
			'original_instructor_id' => $original_instructor_id,
			'session_id'             => $session_id,
		];

		// Same-session substitute swaps could be undone and redone — the
		// timestamp suffix lets a re-assign generate a fresh row.
		$assign_stamp = (int) ( microtime( true ) * 1000 );

		foreach ( $bookings as $booking ) {
			$booking_id = (int) ( $booking->id ?? 0 );
			$client_id  = (int) ( $booking->client_id ?? 0 );
			if ( $booking_id <= 0 ) {
				continue;
			}

			AutomationScheduler::schedule(
				$type,
				'now',
				[
					'client_id'       => $client_id ?: null,
					'related_id'      => $booking_id,
					'related_type'    => 'booking',
					'idempotency_key' => $type . ':booking_' . $booking_id . ':' . $assign_stamp,
					'payload'         => $payload,
				]
			);
		}
	}
}
