<?php
/**
 * Books a member into every session their membership covers.
 *
 * For programmes rather than drop-in studios. A yoga studio's monthly
 * unlimited membership means "book what you like" and auto-booking 400
 * sessions for its holder would be actively wrong — it would exhaust every
 * class's capacity on people who are not coming. But a school, co-op or
 * term-based programme means the opposite: acceptance IS attendance, the
 * timetable is the offer, and a family who has paid should not then have to
 * click through 300 individual sessions to be on the register.
 *
 * So this is strictly opt-in per package (`gg_package_auto_enroll`), and
 * inert everywhere else.
 *
 * ── Attendance days ──
 *
 * A part-time member attends some weekdays and not others, and until now the
 * system had nowhere to record which. `ClassTargeting` deliberately has no
 * day dimension (it targets classes, and a Mon+Tue class is one record), so
 * "part time, Tuesdays and Thursdays" was written in a note for a human to
 * read. That is fine for a human and useless to a scheduler: without it, a
 * part-time child gets booked into all four days and the studio has to unpick
 * it by hand.
 *
 * `gg_client_packages.attend_days` records it per member as ISO weekday
 * numbers — `'2,4'` for Tue+Thu. Empty means every day the membership covers,
 * which is what a full-time member wants and what every membership sold
 * before this release is.
 *
 * ── Why this runs in the background ──
 *
 * A full-time member on a four-month term is ~335 bookings, each its own
 * transaction with a `SELECT … FOR UPDATE` on the session row (rule 6).
 * That cannot happen inside a Stripe webhook or a checkout response without
 * risking a timeout, and a timeout here would leave a half-enrolled child.
 * So the work is queued, processed in bounded batches, and re-queued until
 * done — restartable at any point because it re-derives what is missing
 * rather than tracking a cursor.
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\Logger;
use GatherGrove\Core\Async\JobRunner;

final class AutoEnroll {

	/** Package meta: '1' when holders are booked into every covered session. */
	public const META_ENABLED = 'gg_package_auto_enroll';

	/** Async hook. The callback is registered in CronManager (see below). */
	public const ASYNC_HOOK = 'gather_grove_booking_auto_enroll';

	/**
	 * Bookings per batch.
	 *
	 * Sized so a batch finishes well inside any sane PHP time limit even on
	 * slow shared hosting, since the alternative to a small batch is a
	 * half-finished one.
	 */
	public const BATCH = 60;

	/** Guards against an unbounded re-queue loop if something is badly wrong. */
	private const MAX_BATCHES = 60;

	public static function is_enabled( int $package_id ): bool {
		return $package_id > 0
			&& '1' === (string) get_post_meta( $package_id, self::META_ENABLED, true );
	}

	/**
	 * The weekdays a member attends, as ISO numbers (1 = Monday).
	 *
	 * An empty array means "every day this membership covers" — not "no
	 * days". Callers must treat it as no restriction.
	 *
	 * @return int[]
	 */
	public static function attend_days( object $client_package ): array {
		$raw = trim( (string) ( $client_package->attend_days ?? '' ) );

		if ( '' === $raw ) {
			return [];
		}

		$days = [];
		foreach ( explode( ',', $raw ) as $part ) {
			$n = (int) trim( $part );
			if ( $n >= 1 && $n <= 7 ) {
				$days[ $n ] = $n;
			}
		}

		return array_values( $days );
	}

	/**
	 * Normalises a submitted day set for storage. Returns '' for "no
	 * restriction", which is deliberately indistinguishable from unset.
	 *
	 * @param array<int|string> $days
	 */
	public static function normalise_days( array $days ): string {
		$clean = [];

		foreach ( $days as $d ) {
			$n = (int) $d;
			if ( $n >= 1 && $n <= 7 ) {
				$clean[ $n ] = $n;
			}
		}

		ksort( $clean );

		// All seven is the same statement as none, and storing '' keeps one
		// representation of "no restriction" rather than two.
		if ( 7 === count( $clean ) ) {
			return '';
		}

		return implode( ',', $clean );
	}

	/**
	 * Queues enrolment for a membership, or runs it inline when there is no
	 * async backend.
	 *
	 * Safe to call more than once: the work itself is idempotent, so a
	 * duplicate queue entry costs one wasted query rather than a double
	 * booking.
	 */
	public static function schedule( int $client_package_id, int $batch = 0 ): void {
		if ( $client_package_id <= 0 ) {
			return;
		}

		if ( class_exists( JobRunner::class ) && function_exists( 'as_enqueue_async_action' ) ) {
			JobRunner::enqueue(
				self::ASYNC_HOOK,
				[ $client_package_id, $batch ],
				'gather-grove-booking'
			);
			return;
		}

		// No Action Scheduler: do it now rather than not at all. run() bounds
		// itself per call and re-queues, which degrades here to a single
		// batch — the cron sweep picks up the remainder.
		self::run( $client_package_id, $batch );
	}

	/**
	 * Books one batch, then re-queues if more remain.
	 *
	 * @return array{booked: int, skipped: int, failed: int, remaining: int}
	 */
	public static function run( int $client_package_id, int $batch = 0 ): array {
		$result = [ 'booked' => 0, 'skipped' => 0, 'failed' => 0, 'remaining' => 0 ];

		$cp = self::eligible_row( $client_package_id );
		if ( null === $cp ) {
			return $result;
		}

		$pending = self::pending_session_ids( $cp );
		if ( ! $pending ) {
			return $result;
		}

		$slice               = array_slice( $pending, 0, self::BATCH );
		$result['remaining'] = max( 0, count( $pending ) - count( $slice ) );

		// A member receiving one confirmation email per session would get
		// hundreds. Detach every listener on the two booking actions for this
		// process only — the same approach the cohort import used, and the
		// only one that holds when a mailer replaces wp_mail() wholesale.
		remove_all_actions( 'gather_grove_booking_payment_confirmed' );
		remove_all_actions( 'gather_grove_booking_confirmed' );

		$service = new BookingService();

		foreach ( $slice as $session_id ) {
			$res = $service->create_booking( [
				'session_id'        => $session_id,
				'client_id'         => (int) $cp->client_id,
				'client_package_id' => (int) $cp->id,
				'notes'             => __( 'Enrolled with membership', 'gather-grove-booking' ),

				// A staff-initiated enrolment, and treated as one — the same
				// contract as an admin manual booking (rule 125's admin-bypass)
				// and an instructor walk-in.
				//
				// The waiver is the important one. The member is not at the
				// keyboard, so a required waiver would refuse every booking and
				// the whole feature would silently do nothing on any studio
				// that uses one — which is most of them. It is NOT waived: the
				// booking is flagged "waiver pending" in the notes so it is
				// collected at the first visit, exactly as a walk-in is. An
				// auto-enrolment must never forge a signature, and it must not
				// pretend a signature is not owed either.
				'bypass_waiver'         => true,
				'bypass_waiver_context' => __( 'membership enrolment', 'gather-grove-booking' ),
				'bypass_intake'         => true,
				'bypass_intake_context' => __( 'membership enrolment', 'gather-grove-booking' ),

				// Turning auto-enrolment on for a membership IS the studio's
				// approval; asking it to approve each of 300 sessions again is
				// not a decision anybody wants to make.
				'bypass_approval_check' => true,

				// A term enrolment should not be refused because one class's
				// registration window has closed — the member joined the
				// programme, not a single session.
				'bypass_registration_window' => true,

				// Capacity is deliberately NOT bypassed. A full session must
				// refuse so the studio finds out it is over-subscribed, rather
				// than discovering it in the room. It is counted as failed
				// below and logged.
				'bypass_waitlist'       => true,
			] );

			if ( is_array( $res ) && ! empty( $res['booking_id'] ) ) {
				++$result['booked'];
				continue;
			}

			// A full session is a legitimate outcome, not an error — the
			// studio over-subscribed and a human needs to decide, so record
			// it and move on rather than aborting the whole enrolment.
			++$result['failed'];

			Logger::warning( 'AutoEnroll: could not book a session', [
				'client_package_id' => $client_package_id,
				'session_id'        => $session_id,
				'reason'            => is_array( $res ) ? ( $res['error_code'] ?? $res['status'] ?? 'unknown' ) : 'unknown',
			] );
		}

		Logger::info( 'AutoEnroll batch complete', array_merge(
			[ 'client_package_id' => $client_package_id, 'batch' => $batch ],
			$result
		) );

		if ( $result['remaining'] > 0 && $batch + 1 < self::MAX_BATCHES ) {
			self::schedule( $client_package_id, $batch + 1 );
		} elseif ( $result['remaining'] > 0 ) {
			Logger::error( 'AutoEnroll gave up: batch ceiling reached', [
				'client_package_id' => $client_package_id,
				'remaining'         => $result['remaining'],
			] );
		}

		return $result;
	}

	/**
	 * The membership row, if it should be auto-enrolled at all.
	 */
	private static function eligible_row( int $client_package_id ): ?object {
		global $wpdb;

		$cp = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d',
				DbTables::client_packages(),
				$client_package_id
			)
		);

		if ( ! $cp ) {
			return null;
		}

		// Rule 25: pending counts as owned, so a member part-way through
		// checkout (or trialling ahead of a term) is enrolled — that is the
		// whole point of selling ahead of a start date.
		if ( ! in_array( (string) $cp->status, [ 'active', 'pending' ], true ) ) {
			return null;
		}

		if ( ! self::is_enabled( (int) $cp->package_id ) ) {
			return null;
		}

		// An access pass never covers a booking, so it must not silently book
		// its holder into every matching session either — that would spend
		// nothing and seat everyone.
		if ( PackageService::is_access_only( (int) $cp->package_id ) ) {
			return null;
		}

		return $cp;
	}

	/**
	 * Sessions this member should be booked into but is not.
	 *
	 * Re-derived every batch rather than tracked, so the job is restartable
	 * and a partially-enrolled member is repaired by simply running again.
	 *
	 * @return int[]
	 */
	public static function pending_session_ids( object $cp ): array {
		global $wpdb;

		$targeting = ClassTargeting::for_package( (int) $cp->package_id );
		$days      = self::attend_days( $cp );

		// Only future, still-scheduled sessions. The horizon is whatever is
		// generated, which is also where the term end lives.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT s.id, s.class_id, s.start_datetime
				   FROM %i s
				  WHERE s.status = %s
				    AND s.start_datetime > %s
				    AND s.class_id > 0
				  ORDER BY s.start_datetime ASC',
				DbTables::sessions(),
				'scheduled',
				current_time( 'mysql', true )
			)
		);

		if ( ! $rows ) {
			return [];
		}

		// Bookings this member already holds, so a re-run never doubles up.
		$existing = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT session_id FROM %i' . " WHERE client_id = %d AND status <> 'cancelled'",
				DbTables::bookings(),
				(int) $cp->client_id
			)
		);
		$existing = array_flip( array_map( 'intval', $existing ) );

		$tz  = DateTimeHelper::get_site_timezone();
		$out = [];

		foreach ( $rows as $row ) {
			$session_id = (int) $row->id;

			if ( isset( $existing[ $session_id ] ) ) {
				continue;
			}

			if ( ! $targeting->matches( (int) $row->class_id ) ) {
				continue;
			}

			if ( $days ) {
				// Weekday must be judged in the STUDIO's timezone. A 9:30am
				// Monday class is stored as Monday 15:30 UTC, and in the other
				// direction a 7pm class lands on the FOLLOWING UTC day — so
				// reading the weekday off the stored value would silently drop
				// every evening session from a day-restricted enrolment.
				// Rule 47: the timezone is a string.
				$local = DateTimeHelper::utc_to_local( (string) $row->start_datetime, $tz );

				if ( ! in_array( (int) $local->format( 'N' ), $days, true ) ) {
					continue;
				}
			}

			$out[] = $session_id;
		}

		return $out;
	}

	/**
	 * Sweep: enrol anyone who was missed.
	 *
	 * The hook fires on activation, but a membership can also be created by a
	 * direct service call (a staff activation script, an import) which never
	 * reaches it — and a queued job can be lost if Action Scheduler is
	 * cleared. A family who has paid and has no classes is a bad enough
	 * outcome to justify a belt as well as braces.
	 *
	 * Cheap: one query, and it only queues work for memberships that actually
	 * have sessions missing.
	 */
	public static function sweep(): void {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT cp.*
				   FROM %i cp
				   JOIN ' . $wpdb->postmeta . ' pm
				     ON pm.post_id = cp.package_id
				    AND pm.meta_key = %s
				    AND pm.meta_value = %s
				  WHERE cp.status IN ( %s, %s )',
				DbTables::client_packages(),
				self::META_ENABLED,
				'1',
				'active',
				'pending'
			)
		);

		foreach ( $rows as $cp ) {
			if ( self::pending_session_ids( $cp ) ) {
				self::schedule( (int) $cp->id );
			}
		}
	}
}
