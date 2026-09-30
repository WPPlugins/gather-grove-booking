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

		// Safety net for code that fires `gather_grove_session_cancelled`
		// itself instead of calling cancel_session() (third-party code, or a
		// path this plugin has not converged yet). Priority 5 = BEFORE every
		// notification listener, so the bookings are retired and refunded
		// before anyone is told where their money went (rule 172). A no-op
		// when cancel_session() fired the hook — it passes its result as the
		// third argument, and it has already done the work.
		add_action( 'gather_grove_session_cancelled', [ $this, 'retire_bookings_after_cancel' ], 5, 3 );
	}

	/**
	 * Handler for gather_grove_session_cancelled (priority 5) — the fallback
	 * for a hook fired without cancel_session(). Idempotent: a session whose
	 * bookings are already retired leaves nothing to do.
	 *
	 * @param int        $session_id Cancelled session.
	 * @param string     $reason     Optional reason from the canceller.
	 * @param array|null $result     cancel_session()'s result, when it fired the hook.
	 */
	public function retire_bookings_after_cancel( int $session_id, $reason = '', $result = null ): void {
		if ( is_array( $result ) ) {
			return;
		}

		self::$fallback_results[ $session_id ] = $this->complete_cancellation(
			$session_id,
			(string) $reason,
			[ 'source' => 'hook' ]
		);
	}

	/**
	 * Results of fallback cancellations in this request, keyed by session ID,
	 * so NotificationService can mail the outcomes for a hook fired without
	 * cancel_session().
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private static array $fallback_results = [];

	/** The fallback result for $session_id in this request, or null. */
	public static function fallback_result( int $session_id ): ?array {
		return self::$fallback_results[ $session_id ] ?? null;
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

	/** Default reason when the canceller gave none. */
	public static function default_reason(): string {
		return __( 'Cancelled by the studio', 'gather-grove-booking' );
	}

	/**
	 * Cancels one session — THE canonical session cancel (rule 172).
	 *
	 * Every path converges here: the Sessions page quick cancel, the series
	 * cancel (cancel_sessions()), the instructor dashboard, a trashed class,
	 * and 1.202.0's closures. In order:
	 *
	 *   1. flips the session to `cancelled` (or `archived` for a trashed
	 *      class) with a conditional UPDATE and stores the reason in
	 *      `sessions.cancellation_reason` — never in `notes`, the staff note;
	 *   2. retires every live booking and returns what it used — card → card,
	 *      studio credit, pack session, session credit, invoice voided
	 *      (BookingService::retire_bookings_for_cancelled_session());
	 *   3. closes the waitlist and withdraws an open sub request;
	 *   4. mails — AFTER the money moved, so each email says where it went:
	 *      clients (one per booking, with the reason and the outcome), the
	 *      teaching team (lead, active substitute, co-instructors) and the
	 *      waitlist. SessionCancelNotifier; each leg can be switched off;
	 *   5. fires `gather_grove_session_cancelled` ( $session_id, $reason,
	 *      $result ), `gather_grove_booking_cancelled` per retired booking
	 *      (its per-booking email suppressed — the session email covers it)
	 *      and the `gather_grove/booking/session_cancelled` bridge.
	 *
	 * Context ($ctx):
	 *   - source (string)  'admin' | 'series' | 'instructor' | 'class_removed'
	 *                      | 'closure' | … — recorded in the log and result.
	 *   - cancelled_by (int) WP user ID; defaults to the current user. That
	 *                      user's own instructor profile is not emailed.
	 *   - final_status     'cancelled' (default) | 'archived' (trashed class).
	 *   - suppress_notifications (bool) — send NO mail at all; the caller
	 *                      composes its own from the returned outcomes
	 *                      (closures). Also set by the transient
	 *                      SessionCancelNotifier::SUPPRESS_PREFIX . $id.
	 *   - notify (array{clients?:bool, instructors?:bool, waitlist?:bool}) —
	 *                      per-leg switches (default all true). The series
	 *                      cancel turns instructors + waitlist off and sends
	 *                      ONE digest per person for the whole series.
	 *   - refund_to (string) CancellationRefund::TO_CARD (default — the studio
	 *                      cancelled, so card money goes back to the card) or
	 *                      TO_CREDIT: card money becomes studio credit. Only a
	 *                      closure run with "refund as studio credit" passes
	 *                      it (1.202.0, rule 173).
	 *
	 * @param int                  $session_id Session to cancel.
	 * @param string               $reason     Typed reason; shown to clients when not ''. The
	 *                                         records store default_reason() when blank.
	 * @param array<string, mixed> $ctx        See above.
	 *
	 * @return array{
	 *   cancelled: bool,
	 *   session_id: int,
	 *   class_id: int,
	 *   start_datetime: string,
	 *   reason: string,           // as typed; '' when none was given
	 *   source: string,
	 *   error: string,
	 *   bookings: list<array<string, mixed>>,
	 *   waitlist: list<array<string, mixed>>,
	 *   sub_requests_closed: list<int>,
	 *   instructors: list<int>,
	 *   notified: array{clients:int, instructors:int, waitlist:int}
	 * } `cancelled` is false (and nothing else happened) when the session is
	 *   missing, already cancelled/archived, or the UPDATE lost a race —
	 *   `error` says which ('not_found' | 'already_cancelled' | 'db_error').
	 */
	public function cancel_session( int $session_id, string $reason = '', array $ctx = [] ): array {
		global $wpdb;

		// $given is what the canceller typed ('' when nothing) — the emails
		// show a Reason box only for that. $reason is what the records keep:
		// the booking's cancellation_reason is client-visible, so it is a
		// human sentence, never a code like 'bulk_cancel'.
		$given        = trim( sanitize_textarea_field( $reason ) );
		$reason       = '' !== $given ? $given : self::default_reason();
		$source       = sanitize_key( (string) ( $ctx['source'] ?? 'admin' ) );
		$cancelled_by = isset( $ctx['cancelled_by'] ) ? (int) $ctx['cancelled_by'] : (int) get_current_user_id();
		$final_status = 'archived' === ( $ctx['final_status'] ?? '' ) ? 'archived' : 'cancelled';

		$result = self::empty_result( $session_id, $given, $source );

		$session = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, class_id, status, start_datetime FROM %i WHERE id = %d',
				DbTables::sessions(),
				$session_id
			)
		);

		if ( ! $session ) {
			$result['error'] = 'not_found';
			return $result;
		}
		if ( in_array( (string) $session->status, [ 'cancelled', 'archived' ], true ) ) {
			$result['error'] = 'already_cancelled';
			return $result;
		}

		$result['class_id']       = (int) $session->class_id;
		$result['start_datetime'] = (string) $session->start_datetime;

		// Conditional flip: only one caller can win a double-submit, so the
		// clients are never mailed or refunded twice.
		$flipped = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i
				 SET status = %s,
				     cancellation_reason = %s,
				     cancelled_at = UTC_TIMESTAMP(),
				     cancelled_by = %d,
				     updated_at = UTC_TIMESTAMP()
				 WHERE id = %d
				   AND status NOT IN ( 'cancelled', 'archived' )",
				DbTables::sessions(),
				$final_status,
				$reason,
				$cancelled_by,
				$session_id
			)
		);

		if ( false === $flipped ) {
			// The cancellation columns may not exist yet (migration pending
			// on this request) — the status is what matters; the reason still
			// reaches the bookings and the emails.
			Logger::warning( 'SessionService::cancel_session — full UPDATE failed, retrying status only', [
				'session_id' => $session_id,
				'error'      => $wpdb->last_error,
			] );
			$flipped = $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET status = %s, updated_at = UTC_TIMESTAMP()
					 WHERE id = %d AND status NOT IN ( 'cancelled', 'archived' )",
					DbTables::sessions(),
					$final_status,
					$session_id
				)
			);
		}

		if ( false === $flipped ) {
			Logger::error( 'SessionService::cancel_session — status UPDATE failed', [ 'session_id' => $session_id ] );
			$result['error'] = 'db_error';
			return $result;
		}
		if ( 1 !== (int) $flipped ) {
			$result['error'] = 'already_cancelled';
			return $result;
		}

		$result = array_merge( $result, $this->complete_cancellation( $session_id, $reason, $ctx ) );
		$result['reason']         = $given;
		$result['cancelled']      = true;
		$result['class_id']       = (int) $session->class_id;
		$result['start_datetime'] = (string) $session->start_datetime;

		// Mail — after the money moved (step 2), so it can say where it went.
		$notify = self::notify_flags( $session_id, $ctx );
		if ( $notify['clients'] ) {
			$result['notified']['clients'] = SessionCancelNotifier::notify_clients( $result );
		}
		if ( $notify['instructors'] ) {
			$result['notified']['instructors'] = SessionCancelNotifier::notify_instructors( [ $result ], $given, $cancelled_by );
		}
		if ( $notify['waitlist'] ) {
			$result['notified']['waitlist'] = SessionCancelNotifier::notify_waitlist( [ $result ], $given );
		}

		// Per-booking cancellation event — Zoom, dashboard caches and the
		// ecosystem bridge are per seat. Its email is suppressed: the session
		// email above already told the client (rule 53's pattern).
		foreach ( $result['bookings'] as $row ) {
			$booking_id = (int) $row['booking_id'];
			set_transient( 'gather_grove_suppress_cancel_' . $booking_id, true, 30 );
			do_action( 'gather_grove_booking_cancelled', $booking_id, $reason );
			delete_transient( 'gather_grove_suppress_cancel_' . $booking_id );
		}

		/**
		 * Fires after a session is cancelled and its bookings retired.
		 *
		 * @param int                  $session_id Cancelled session.
		 * @param string               $reason     The recorded reason (typed, or default_reason()).
		 *                                         $result['reason'] is what was typed ('' if none).
		 * @param array<string, mixed> $result     cancel_session()'s result.
		 */
		do_action( 'gather_grove_session_cancelled', $session_id, $reason, $result );
		// Bundle-handshakes §2.5 — slash-style bridge event for Courses
		// (cohort drip slip) and Communities (pre-class lobby archive).
		do_action( 'gather_grove/booking/session_cancelled', $session_id );

		$manual = SessionCancelNotifier::manual_refund_ids( $result['bookings'] );
		if ( [] !== $manual ) {
			Logger::warning( 'Session cancelled — payments need a manual refund', [ 'session_id' => $session_id, 'booking_ids' => $manual ] );
		}

		Logger::info( 'Session cancelled', [
			'session_id'   => $session_id,
			'source'       => $source,
			'status'       => $final_status,
			'bookings'     => count( $result['bookings'] ),
			'waitlist'     => count( $result['waitlist'] ),
			'sub_requests' => count( $result['sub_requests_closed'] ),
			'cancelled_by' => $cancelled_by,
		] );

		return $result;
	}

	/**
	 * Everything a cancel does after the status flip, before any mail:
	 * retire + refund the bookings, close the waitlist, withdraw an open sub
	 * request, and name the teaching team. Shared by cancel_session() and the
	 * hook fallback.
	 *
	 * @param array<string, mixed> $ctx cancel_session() context.
	 *
	 * @return array<string, mixed> The bookings / waitlist / sub_requests_closed / instructors keys.
	 */
	private function complete_cancellation( int $session_id, string $reason, array $ctx ): array {
		$reason = '' !== $reason ? $reason : self::default_reason();

		$result             = self::empty_result( $session_id, $reason, sanitize_key( (string) ( $ctx['source'] ?? 'admin' ) ) );
		$card_to            = CancellationRefund::TO_CREDIT === ( $ctx['refund_to'] ?? '' ) ? CancellationRefund::TO_CREDIT : CancellationRefund::TO_CARD;
		$result['bookings'] = ( new BookingService() )->retire_bookings_for_cancelled_session( $session_id, $reason, $card_to );
		$result['waitlist'] = ( new WaitlistService() )->close_for_cancelled_session( $session_id );

		$result['sub_requests_closed'] = SubRequestService::close_for_session( $session_id );
		$result['instructors']         = self::teaching_team( $session_id );

		return $result;
	}

	/**
	 * Who was teaching a session: the lead of record, the active substitute,
	 * and every co-instructor. Instructor post IDs, de-duplicated.
	 *
	 * @return list<int>
	 */
	public static function teaching_team( int $session_id ): array {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT instructor_id, is_substitute, sub_instructor_id FROM %i WHERE id = %d',
				DbTables::sessions(),
				$session_id
			)
		);

		$team = [];
		if ( $row ) {
			$team[] = (int) $row->instructor_id;
			if ( 1 === (int) $row->is_substitute ) {
				$team[] = (int) $row->sub_instructor_id;
			}
		}
		$team = array_merge( $team, SessionInstructors::co_for_session( $session_id ) );

		return array_values( array_unique( array_filter( array_map( 'intval', $team ) ) ) );
	}

	/**
	 * Resolves the three mail switches from the context and the rule-53-style
	 * suppression transient (consumed here).
	 *
	 * @param array<string, mixed> $ctx
	 *
	 * @return array{clients:bool, instructors:bool, waitlist:bool}
	 */
	private static function notify_flags( int $session_id, array $ctx ): array {
		$key        = SessionCancelNotifier::SUPPRESS_PREFIX . $session_id;
		$suppressed = ! empty( $ctx['suppress_notifications'] );
		if ( get_transient( $key ) ) {
			delete_transient( $key );
			$suppressed = true;
		}

		$notify = is_array( $ctx['notify'] ?? null ) ? $ctx['notify'] : [];

		return [
			'clients'     => ! $suppressed && ( $notify['clients'] ?? true ),
			'instructors' => ! $suppressed && ( $notify['instructors'] ?? true ),
			'waitlist'    => ! $suppressed && ( $notify['waitlist'] ?? true ),
		];
	}

	/** @return array<string, mixed> */
	private static function empty_result( int $session_id, string $reason, string $source ): array {
		return [
			'cancelled'           => false,
			'session_id'          => $session_id,
			'class_id'            => 0,
			'start_datetime'      => '',
			'reason'              => $reason,
			'source'              => '' !== $source ? $source : 'admin',
			'error'               => '',
			'bookings'            => [],
			'waitlist'            => [],
			'sub_requests_closed' => [],
			'instructors'         => [],
			'notified'            => [ 'clients' => 0, 'instructors' => 0, 'waitlist' => 0 ],
		];
	}

	/**
	 * Puts a cancelled session back on the schedule (1.211.0, rule 172's
	 * other half) — the ONE place a session goes cancelled → scheduled.
	 *
	 * The session comes back EMPTY: the cancel retired its bookings and moved
	 * their money, and none of that is undone here — nobody is charged again
	 * and no refund is taken back. Whoever calls this decides who hears (a
	 * closure writes "it is back on — book again") and restores anything that
	 * moved no money (ClosureService restores course dates).
	 *
	 * Refused when the session is missing, is not `cancelled` (an archived
	 * date is gone for good), or has already started.
	 *
	 * @param array{source?:string, reopened_by?:int, closure_id?:int} $ctx
	 *
	 * @return array{reopened:bool, session_id:int, class_id:int, start_datetime:string, error:string}
	 *   `error`: 'not_found' | 'not_cancelled' | 'started' | 'db_error'.
	 */
	public function reopen_session( int $session_id, array $ctx = [] ): array {
		global $wpdb;

		$source      = sanitize_key( (string) ( $ctx['source'] ?? 'admin' ) );
		$reopened_by = isset( $ctx['reopened_by'] ) ? (int) $ctx['reopened_by'] : (int) get_current_user_id();
		$result      = [ 'reopened' => false, 'session_id' => $session_id, 'class_id' => 0, 'start_datetime' => '', 'error' => '' ];

		$session = $wpdb->get_row(
			$wpdb->prepare( 'SELECT id, class_id, status, start_datetime FROM %i WHERE id = %d', DbTables::sessions(), $session_id )
		);
		if ( ! $session ) {
			$result['error'] = 'not_found';
			return $result;
		}
		$result['class_id']       = (int) $session->class_id;
		$result['start_datetime'] = (string) $session->start_datetime;

		if ( 'cancelled' !== (string) $session->status ) {
			$result['error'] = 'not_cancelled';
			return $result;
		}
		if ( strcmp( (string) $session->start_datetime, gmdate( 'Y-m-d H:i:s' ) ) <= 0 ) {
			$result['error'] = 'started';
			return $result;
		}

		// Conditional flip, like the cancel: only one caller wins.
		$flipped = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i
				 SET status = 'scheduled',
				     cancellation_reason = NULL,
				     cancelled_at = NULL,
				     cancelled_by = NULL,
				     updated_at = UTC_TIMESTAMP()
				 WHERE id = %d
				   AND status = 'cancelled'
				   AND start_datetime > UTC_TIMESTAMP()",
				DbTables::sessions(),
				$session_id
			)
		);
		if ( false === $flipped ) {
			Logger::error( 'SessionService::reopen_session — UPDATE failed', [ 'session_id' => $session_id, 'error' => $wpdb->last_error ] );
			$result['error'] = 'db_error';
			return $result;
		}
		if ( 1 !== (int) $flipped ) {
			$result['error'] = 'not_cancelled';
			return $result;
		}

		$result['reopened'] = true;

		/**
		 * Fires after a cancelled session is back on the schedule — empty; its
		 * old bookings stay cancelled.
		 *
		 * @param int                  $session_id
		 * @param array<string, mixed> $ctx        source ('closure' | 'admin' …), reopened_by, closure_id.
		 */
		do_action( 'gather_grove_session_reopened', $session_id, $ctx );
		// Slash-style bridge, the mirror of gather_grove/booking/session_cancelled.
		do_action( 'gather_grove/booking/session_reopened', $session_id );

		Logger::info( 'Session reopened', [ 'session_id' => $session_id, 'source' => $source, 'reopened_by' => $reopened_by ] );

		return $result;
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
	 * Each session goes through cancel_session() (rule 172) — refunds, credit,
	 * packs, waitlist, sub requests and the per-session client email. The
	 * teaching team and the waitlist hear ONCE for the whole series: one
	 * digest per instructor / per waiting person, sent after the loop.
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
	 *   results: list<array<string, mixed>>,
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

		$results = [
			'sessions_cancelled' => 0,
			'bookings_cancelled' => 0,
			'notifications_sent' => 0,
			'errors'             => [],
			'results'            => [],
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

		// (c) Each session through the canonical cancel. Clients hear per
		// session (their booking, their refund); the team + waitlist digests
		// wait for the loop.
		$cancelled = [];
		foreach ( $session_ids as $sid ) {
			$one = $this->cancel_session( $sid, $reason, [
				'source'       => 'series',
				'cancelled_by' => $cancelled_by,
				'notify'       => [ 'clients' => true, 'instructors' => false, 'waitlist' => false ],
			] );

			if ( ! $one['cancelled'] ) {
				if ( 'already_cancelled' !== $one['error'] ) {
					$results['errors'][] = sprintf( 'Failed to cancel session %d: %s', $sid, $one['error'] );
				}
				continue;
			}

			$cancelled[] = $one;
			++$results['sessions_cancelled'];
			$results['bookings_cancelled'] += count( $one['bookings'] );
			$results['notifications_sent'] += (int) $one['notified']['clients'];
		}

		if ( [] !== $cancelled ) {
			$effective_reason = (string) $cancelled[0]['reason'];
			$results['notifications_sent'] += SessionCancelNotifier::notify_instructors( $cancelled, $effective_reason, $cancelled_by );
			$results['notifications_sent'] += SessionCancelNotifier::notify_waitlist( $cancelled, $effective_reason );
		}
		$results['results'] = $cancelled;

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

		return $results;
	}
}
