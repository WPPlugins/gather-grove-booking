<?php
/**
 * Closed for Business — studio closures, release A (1.202.0, rule 173).
 *
 * A closure is a window ("closed Tuesday", "closed 2–6pm on the 14th") and a
 * scope (the whole studio, some locations, rooms, classes or instructors).
 * Confirming one cancels every scheduled session inside it through the ONE
 * canonical cancel (SessionService::cancel_session(), rule 172) — in Action
 * Scheduler batches of BATCH_SIZE, each session recorded in gg_closure_items
 * — and only when every batch is done does anybody hear about it: ONE email
 * per person, saying where each booking's money went (ClosureNotifier).
 *
 *   draft → previewed → running → notifying → done | failed → (lifted)
 *
 *   - preview()   — a dry run: what would be cancelled, day by day; what is
 *                   left out (already over / in progress); which sessions
 *                   only overlap an edge; counts; and the money by where it
 *                   goes, under the refund rule in effect.
 *   - confirm()   — records the sessions (pending), fires
 *                   `gather_grove_closure_created`, queues the first batch.
 *   - run_batch() — cancels up to BATCH_SIZE pending sessions, then queues
 *                   the next batch, or finish() once nothing is pending.
 *   - finish()    — sends the closing messages (once — `notified_at`), the
 *                   staff summary, fires `gather_grove_closure_completed`.
 *   - retry()     — failed rows back to pending; nothing done is touched.
 *   - lift()      — the closure stops showing; cancelled sessions stay
 *                   cancelled (never un-cancels, never refunds back).
 *
 * covers() guards appointment slots (AppointmentClosures, listing and
 * booking). Release B wires it into the class session generator.
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\Closure;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\Logger;
use GatherGrove\Core\Async\JobRunner;

final class ClosureService {

	/** Sessions per Action Scheduler batch. */
	public const BATCH_SIZE = 20;

	/** Action Scheduler hook: one batch of a running closure. Args: [ closure_id ]. */
	public const HOOK_BATCH = 'gather_grove_closure_batch';

	/** Hourly tick that sends the day-before reminders. */
	public const HOOK_REMINDERS = 'gather_grove_closure_reminder_tick';

	/** Action Scheduler group. */
	public const GROUP = 'gather-grove-booking';

	/** Minutes after which a claimed row / a `notifying` closure counts as crashed. */
	public const STALE_MINUTES = 15;

	/** How far ahead the portal banner announces a closure. */
	public const PORTAL_DAYS_AHEAD = 7;

	/** Registers the async callbacks. Called on every `init` (CronManager). */
	public static function register_hooks(): void {
		add_action( self::HOOK_BATCH, [ self::class, 'run_batch' ], 10, 1 );
		add_action( self::HOOK_REMINDERS, [ self::class, 'reminder_tick' ], 10, 0 );
	}

	/**
	 * Keeps exactly one hourly reminder tick scheduled. JobRunner::
	 * ensure_recurring(), never `if ( ! is_scheduled() ) recurring()` — that
	 * idiom doubles an Action Scheduler chain whenever a request lands while
	 * the current run is in progress. Admin and cron requests only: the front
	 * end never pays for the lookup.
	 */
	public static function ensure_schedules(): void {
		if ( ! class_exists( JobRunner::class ) || ! function_exists( 'as_get_scheduled_actions' ) || ! ( is_admin() || wp_doing_cron() ) ) {
			return;
		}
		JobRunner::ensure_recurring( HOUR_IN_SECONDS, self::HOOK_REMINDERS, [], self::GROUP );
	}

	// ── covers() — release B's guard, shipped now ────────────────────────────

	/**
	 * The confirmed closure that covers a class / appointment slot, or null.
	 *
	 * @param array{class_id?:int, service_id?:int, location_id?:int, room_id?:int, instructor_ids?:array<int>} $ctx
	 * @param string $start_utc Slot start, 'Y-m-d H:i:s' UTC.
	 * @param string $end_utc   Slot end ('' = start).
	 */
	public static function covers( array $ctx, string $start_utc, string $end_utc = '' ): ?object {
		$end_utc = '' !== $end_utc ? $end_utc : $start_utc;

		// The stored UTC window is read in the closure's timezone; a location
		// elsewhere can sit up to a day off it, so widen, then decide exactly.
		$from = gmdate( 'Y-m-d H:i:s', (int) strtotime( $start_utc . ' UTC' ) - DAY_IN_SECONDS - HOUR_IN_SECONDS * 2 );
		$to   = gmdate( 'Y-m-d H:i:s', (int) strtotime( $end_utc . ' UTC' ) + DAY_IN_SECONDS + HOUR_IN_SECONDS * 2 );

		$timezone = self::location_timezone( (int) ( $ctx['location_id'] ?? 0 ) );

		foreach ( Closure::confirmed_between( $from, $to ) as $closure ) {
			if ( self::closure_covers( $closure, $ctx, $start_utc, $end_utc, $timezone ) ) {
				return $closure;
			}
		}

		return null;
	}

	/**
	 * Whether one closure covers a slot (pure — the unit-tested core of
	 * covers()). Any overlap counts: a class that would start inside a closed
	 * afternoon is closed, even if it would end after it.
	 *
	 * @param array<string, mixed> $ctx See covers().
	 */
	public static function closure_covers( object $closure, array $ctx, string $start_utc, string $end_utc, string $timezone ): bool {
		if ( ! in_array( (string) $closure->status, Closure::CONFIRMED_STATUSES, true ) ) {
			return false;
		}
		if ( ! ClosureWindow::scope_matches( (array) $closure->scope, $ctx, (bool) $closure->block_appointments ) ) {
			return false;
		}
		return ClosureWindow::NONE !== ClosureWindow::overlap( $start_utc, $end_utc, $timezone, (string) $closure->start_local, (string) $closure->end_local );
	}

	// ── preview() ────────────────────────────────────────────────────────────

	/**
	 * The dry run. Nothing is written.
	 *
	 * @return array{
	 *   days: array<string, array{label:string, sessions:list<array<string, mixed>>}>,
	 *   excluded: list<array<string, mixed>>,
	 *   included_ids: list<int>,
	 *   already_cancelled: int,
	 *   counts: array<string, int>,
	 *   money: array<string, float|int>,
	 *   refund_override: string,
	 *   refund_rule: string
	 * }
	 */
	public static function preview( object $closure, ?string $now_utc = null ): array {
		$now_utc  = $now_utc ?? gmdate( 'Y-m-d H:i:s' );
		$excluded = array_map( 'intval', (array) ( $closure->excluded_sessions ?? [] ) );

		$out = [
			'days'              => [],
			'excluded'          => [],
			'included_ids'      => [],
			'already_cancelled' => 0,
			'counts'            => [
				'sessions'     => 0,
				'edge'         => 0,
				'unticked'     => 0,
				'appointments' => 0,
				'bookings'     => 0,
				'seats'        => 0,
				'people'       => 0,
				'instructors'  => 0,
				'waitlisted'   => 0,
				'sub_requests' => 0,
				'course_dates' => 0,
			],
			'money'             => self::empty_money(),
			'refund_override'   => 'credit' === ( $closure->refund_override ?? '' ) ? 'credit' : 'card',
			'refund_rule'       => self::refund_rule_text( (string) ( $closure->refund_override ?? 'card' ) ),
		];

		$people      = [];
		$instructors = [];

		foreach ( self::candidate_sessions( $closure ) as $session ) {
			$row = self::describe( $session );

			if ( 'cancelled' === $session->status ) {
				++$out['already_cancelled'];
				continue;
			}
			if ( ! in_array( (string) $session->status, [ 'scheduled', 'postponed' ], true ) ) {
				continue; // Completed / archived: history, not something to close.
			}

			if ( strcmp( (string) $session->start_datetime, $now_utc ) <= 0 ) {
				$row['why']        = strcmp( (string) $session->end_datetime, $now_utc ) > 0 ? 'in_progress' : 'past';
				$out['excluded'][] = $row;
				continue;
			}

			$row['edge']     = ClosureWindow::EDGE === $session->overlap;
			$row['included'] = ! in_array( (int) $session->id, $excluded, true );

			$bookings           = self::live_bookings( (int) $session->id );
			$row['bookings']    = count( $bookings );
			$row['booked']      = SessionCancelNotifier::seats( array_map( static fn( object $b ): array => (array) $b, $bookings ) );
			$row['waitlisted']  = self::waitlisted( (int) $session->id );
			$row['sub_request'] = null !== SubRequestService::open_for_session( (int) $session->id );

			$out['days'][ $row['day'] ]['label']      = $row['day_label'];
			$out['days'][ $row['day'] ]['sessions'][] = $row;

			if ( $row['edge'] ) {
				++$out['counts']['edge'];
			}
			if ( ! $row['included'] ) {
				++$out['counts']['unticked'];
				continue;
			}

			$out['included_ids'][] = (int) $session->id;
			++$out['counts']['sessions'];
			if ( (int) $session->class_id <= 0 ) {
				++$out['counts']['appointments'];
			}
			$out['counts']['waitlisted']   += $row['waitlisted'];
			$out['counts']['sub_requests'] += $row['sub_request'] ? 1 : 0;
			$out['counts']['seats']        += $row['booked'];

			foreach ( SessionService::teaching_team( (int) $session->id ) as $instructor_id ) {
				$instructors[ $instructor_id ] = true;
			}

			foreach ( $bookings as $booking ) {
				++$out['counts']['bookings'];
				$key = (int) ( $booking->client_id ?? 0 ) > 0
					? 'c' . (int) $booking->client_id
					: 'e' . strtolower( (string) ( $booking->guest_email ?? '' ) );
				$people[ $key ] = true;

				$estimate = self::estimate_booking(
					$booking,
					$out['refund_override'],
					self::card_amount( $booking ),
					array_sum( BalanceService::spent_on_booking( (int) $booking->id ) )
				);
				foreach ( $estimate as $k => $v ) {
					$out['money'][ $k ] = ( $out['money'][ $k ] ?? 0 ) + $v;
				}
				if ( (int) ( $booking->enrollment_id ?? 0 ) > 0 ) {
					++$out['counts']['course_dates'];
				}
			}
		}

		ksort( $out['days'] );
		$out['counts']['people']      = count( $people );
		$out['counts']['instructors'] = count( $instructors );
		$out['money']['card']           = round( (float) $out['money']['card'], 2 );
		$out['money']['card_to_credit'] = round( (float) $out['money']['card_to_credit'], 2 );
		$out['money']['credit']         = round( (float) $out['money']['credit'], 2 );

		return $out;
	}

	/**
	 * Where one booking's money would go if its session were cancelled now
	 * (pure). Mirrors what the real cancel does: card payment → card, or →
	 * studio credit under the closure's "credit" rule; studio credit, pack
	 * seats, session credits come back; an unpaid invoice is voided; a course
	 * seat moves nothing (the course carries on).
	 *
	 * @param float $card_amount   The booking's live card payment (0 when none).
	 * @param float $credit_spent  Studio credit still spent on it.
	 *
	 * @return array<string, float|int>
	 */
	public static function estimate_booking( object $booking, string $refund_override, float $card_amount, float $credit_spent ): array {
		$money = self::empty_money();

		if ( (int) ( $booking->parent_booking_id ?? 0 ) > 0 || (int) ( $booking->enrollment_id ?? 0 ) > 0 ) {
			return $money; // A guest seat rides on its buyer; a course seat moves nothing.
		}

		if ( $card_amount > 0 ) {
			// Credit needs someone to hold it: a guest's card payment goes
			// back to the card even under the credit rule (CancellationRefund).
			if ( 'credit' === $refund_override && (int) ( $booking->client_id ?? 0 ) > 0 ) {
				$money['card_to_credit'] += $card_amount;
			} else {
				$money['card'] += $card_amount;
			}
		}
		if ( $credit_spent > 0 ) {
			$money['credit'] += $credit_spent;
		}

		$method = (string) ( $booking->payment_method ?? '' );
		if ( (int) ( $booking->client_package_id ?? 0 ) > 0 && 'package' === $method ) {
			$money['pack_sessions'] += max( 1, (int) ( $booking->group_size ?? 1 ) );
		}
		if ( (int) ( $booking->session_credit_id ?? 0 ) > 0 ) {
			++$money['session_credits'];
		}
		if ( 'invoice' === $method && in_array( (string) ( $booking->payment_status ?? '' ), [ 'pending', 'unpaid' ], true ) ) {
			++$money['invoices_voided'];
		}

		return $money;
	}

	/** @return array<string, float|int> */
	public static function empty_money(): array {
		return [
			'card'            => 0.0,
			'card_to_credit'  => 0.0,
			'credit'          => 0.0,
			'pack_sessions'   => 0,
			'session_credits' => 0,
			'invoices_voided' => 0,
		];
	}

	/** The refund rule a closure runs under, as staff read it. */
	public static function refund_rule_text( string $refund_override ): string {
		return 'credit' === $refund_override
			? __( 'Card payments become studio credit (you chose credit for this closure). Studio credit, class-pack sessions and session credits come back as they were paid; unpaid invoices are cancelled.', 'gather-grove-booking' )
			: __( 'Card payments are refunded to the card — the studio cancelled, so clients get their money back. Studio credit, class-pack sessions and session credits come back as they were paid; unpaid invoices are cancelled.', 'gather-grove-booking' );
	}

	// ── confirm / batches / finish ──────────────────────────────────────────

	/**
	 * Runs a closure. Saves the preview's unticked sessions and the refund
	 * choice, records the sessions as pending, fires
	 * `gather_grove_closure_created` and queues the first batch.
	 *
	 * @param list<int> $excluded        Session ids staff unticked.
	 * @param string    $refund_override 'card' | 'credit'.
	 *
	 * @return array{ok:bool, error:string, sessions:int}
	 */
	public static function confirm( int $closure_id, array $excluded, string $refund_override, int $user_id = 0 ): array {
		$closure = Closure::find( $closure_id );
		if ( null === $closure ) {
			return [ 'ok' => false, 'error' => 'not_found', 'sessions' => 0 ];
		}
		if ( ! in_array( (string) $closure->status, [ Closure::STATUS_DRAFT, Closure::STATUS_PREVIEWED ], true ) ) {
			return [ 'ok' => false, 'error' => 'not_editable', 'sessions' => 0 ];
		}

		$refund_override = 'credit' === $refund_override ? 'credit' : 'card';
		$excluded        = array_values( array_unique( array_filter( array_map( 'absint', $excluded ) ) ) );
		Closure::set( $closure_id, [ 'excluded_sessions' => $excluded, 'refund_override' => $refund_override ] );

		$closure->excluded_sessions = $excluded;
		$closure->refund_override   = $refund_override;
		$preview                    = self::preview( $closure );

		// Only one confirm wins a double-click.
		if ( ! Closure::transition( $closure_id, [ Closure::STATUS_DRAFT, Closure::STATUS_PREVIEWED ], Closure::STATUS_RUNNING ) ) {
			return [ 'ok' => false, 'error' => 'not_editable', 'sessions' => 0 ];
		}

		Closure::add_session_items( $closure_id, $preview['included_ids'] );
		Closure::set( $closure_id, [
			'started_at' => gmdate( 'Y-m-d H:i:s' ),
			'counts'     => [
				'preview'      => [ 'counts' => $preview['counts'], 'money' => $preview['money'] ],
				'confirmed_by' => $user_id > 0 ? $user_id : (int) get_current_user_id(),
			],
		] );

		Logger::info( 'Closure confirmed', [
			'closure_id' => $closure_id,
			'sessions'   => count( $preview['included_ids'] ),
			'refund'     => $refund_override,
			'user_id'    => $user_id,
		] );

		/**
		 * A studio closure was confirmed and is cancelling its sessions.
		 *
		 * @param int                  $closure_id
		 * @param array<string, mixed> $window  self::window_payload().
		 */
		do_action( 'gather_grove_closure_created', $closure_id, self::window_payload( Closure::find( $closure_id ) ?? $closure ) );

		self::schedule_batch( $closure_id );

		return [ 'ok' => true, 'error' => '', 'sessions' => count( $preview['included_ids'] ) ];
	}

	/**
	 * Queues the next batch. Without Action Scheduler the batch runs inline
	 * (it re-queues itself until nothing is pending), so a closure never
	 * stalls for want of a queue.
	 *
	 * @param bool $chain True from run_batch(): always queue the next batch.
	 */
	public static function schedule_batch( int $closure_id, bool $chain = false ): void {
		/**
		 * Whether closure batches run on Action Scheduler (default) or inline
		 * in the current request. Tests and WP-CLI turn it off to run a
		 * closure to the end synchronously.
		 *
		 * @param bool $async
		 * @param int  $closure_id
		 */
		$async = (bool) apply_filters( 'gather_grove/booking/closures_async', true, $closure_id );

		if ( $async && class_exists( JobRunner::class ) && function_exists( 'as_enqueue_async_action' ) ) {
			// 🚨 From inside a batch ($chain) the next one is queued
			// UNCONDITIONALLY: is_scheduled() asks as_next_scheduled_action(),
			// which counts the batch that is running right now — the guard
			// would never queue batch 2 and a closure over BATCH_SIZE sessions
			// would stall in `running` with nobody told. The guard is only
			// for confirm() and the progress poll, where no batch is running
			// in this request. finish()'s running → notifying flip keeps a
			// stray duplicate batch from sending twice, and items are claimed
			// one at a time (Closure::claim_item()).
			if ( $chain || ! JobRunner::is_scheduled( self::HOOK_BATCH, [ $closure_id ], self::GROUP ) ) {
				JobRunner::enqueue( self::HOOK_BATCH, [ $closure_id ], self::GROUP );
			}
			return;
		}
		self::run_batch( $closure_id );
	}

	/**
	 * Cancels up to BATCH_SIZE pending sessions of a running closure, then
	 * queues the next batch or finishes.
	 *
	 * @return array{processed:int, done:int, failed:int, pending:int}
	 */
	public static function run_batch( $closure_id ): array {
		$closure_id = (int) $closure_id;
		$report     = [ 'processed' => 0, 'done' => 0, 'failed' => 0, 'pending' => 0 ];

		$closure = Closure::find( $closure_id );
		if ( null === $closure || Closure::STATUS_RUNNING !== (string) $closure->status ) {
			return $report;
		}

		// A batch that died mid-session left its row claimed (`running`):
		// after STALE_MINUTES it is pending again, and process_item()
		// recovers the half-done cancel.
		Closure::release_stale_claims( $closure_id, self::STALE_MINUTES );

		foreach ( Closure::session_items( $closure_id, Closure::ITEM_PENDING, self::BATCH_SIZE ) as $item ) {
			if ( ! Closure::claim_item( (int) $item->id ) ) {
				continue; // Another batch has it.
			}
			++$report['processed'];
			if ( self::process_item( $closure, $item ) ) {
				++$report['done'];
			} else {
				++$report['failed'];
			}
		}

		$progress          = Closure::progress( $closure_id );
		$report['pending'] = $progress['pending'];

		if ( $progress['pending'] > 0 ) {
			self::schedule_batch( $closure_id, true );
		} else {
			self::finish( $closure_id );
		}

		return $report;
	}

	/**
	 * Cancels one session of a closure and records what happened. True when
	 * the row is done (cancelled, recovered, or skipped with a reason).
	 *
	 *   - The session is gone → failed.
	 *   - THIS closure already cancelled it (an earlier attempt died between
	 *     cancel_session() and recording it) → recover_item(): record what
	 *     that attempt refunded, retire whatever it did not reach.
	 *   - It has started or finished (a late / stalled run) → skipped
	 *     `already_started`: a class that happened is never cancelled or
	 *     refunded.
	 *   - Someone else cancelled it → skipped `already_cancelled`.
	 */
	private static function process_item( object $closure, object $item ): bool {
		global $wpdb;

		$session_id = (int) $item->session_id;
		$reason     = self::reason_for( $closure );
		$card_to    = 'credit' === $closure->refund_override ? CancellationRefund::TO_CREDIT : CancellationRefund::TO_CARD;

		$session = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, class_id, status, start_datetime, cancelled_at, cancellation_reason FROM %i WHERE id = %d',
				DbTables::sessions(),
				$session_id
			)
		);
		if ( ! $session ) {
			Closure::finish_item( (int) $item->id, Closure::ITEM_FAILED, [], 'not_found' );
			return false;
		}

		if ( self::cancelled_by_this_closure( $closure, $session, $reason ) ) {
			return self::recover_item( $closure, $item, $session, $reason, $card_to );
		}

		if ( in_array( (string) $session->status, [ 'scheduled', 'postponed' ], true )
			&& strcmp( (string) $session->start_datetime, gmdate( 'Y-m-d H:i:s' ) ) <= 0
		) {
			Closure::finish_item( (int) $item->id, Closure::ITEM_DONE, [ 'skipped' => 'already_started' ] );
			return true;
		}

		try {
			$result = ( new SessionService() )->cancel_session( $session_id, $reason, [
				'source'                 => 'closure',
				'cancelled_by'           => (int) ( $closure->created_by ?? 0 ),
				'suppress_notifications' => true,
				'refund_to'              => $card_to,
			] );
		} catch ( \Throwable $e ) {
			Logger::error( 'Closure: session cancel threw', [ 'closure_id' => $closure->id, 'session_id' => $session_id, 'error' => $e->getMessage() ] );
			Closure::finish_item( (int) $item->id, Closure::ITEM_FAILED, [], $e->getMessage() );
			return false;
		}

		if ( ! empty( $result['cancelled'] ) ) {
			self::record_done( $closure, $item, self::compact_result( $result ) );
			return true;
		}

		if ( 'already_cancelled' === ( $result['error'] ?? '' ) ) {
			// Someone else cancelled it meanwhile: they told its clients.
			Closure::finish_item( (int) $item->id, Closure::ITEM_DONE, [ 'skipped' => 'already_cancelled' ] );
			return true;
		}

		Closure::finish_item( (int) $item->id, Closure::ITEM_FAILED, [], (string) ( $result['error'] ?? 'unknown' ) );
		return false;
	}

	/** The reason a closure's cancels record (and clients read). */
	private static function reason_for( object $closure ): string {
		return '' !== trim( (string) $closure->reason ) ? (string) $closure->reason : (string) $closure->title;
	}

	/**
	 * Whether a cancelled session was cancelled by THIS closure's own earlier
	 * attempt: cancelled since the closure started, with its reason.
	 */
	public static function cancelled_by_this_closure( object $closure, object $session, string $reason ): bool {
		if ( 'cancelled' !== (string) $session->status ) {
			return false;
		}
		$started = (string) ( $closure->started_at ?? '' );
		$at      = (string) ( $session->cancelled_at ?? '' );
		if ( '' === $started || '' === $at || strcmp( $at, $started ) < 0 ) {
			return false;
		}
		return trim( sanitize_textarea_field( $reason ) ) === trim( (string) $session->cancellation_reason );
	}

	/**
	 * Finishes a cancel an earlier attempt started: the session is already
	 * cancelled, so cancel_session() would refuse. Bookings that attempt
	 * already retired are recorded from the ledger (so their people still
	 * get their notice); any still live are retired now — CancellationRefund
	 * claims each payment before moving it, so nothing is refunded twice.
	 */
	private static function recover_item( object $closure, object $item, object $session, string $reason, string $card_to ): bool {
		global $wpdb;

		$session_id = (int) $session->id;
		$recorded   = [];
		foreach ( Closure::booking_items( (int) $closure->id ) as $row ) {
			if ( (int) $row->session_id === $session_id ) {
				$recorded[ (int) $row->booking_id ] = true;
			}
		}

		try {
			$retired_before = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM %i WHERE session_id = %d AND status = 'cancelled' AND cancelled_at >= %s",
					DbTables::bookings(),
					$session_id,
					(string) $closure->started_at
				)
			);

			$rows = [];
			foreach ( (array) $retired_before as $booking ) {
				if ( isset( $recorded[ (int) $booking->id ] ) ) {
					continue;
				}
				$money  = CancellationRefund::outcome_for_booking( (int) $booking->id );
				$refund = CancellationRefund::TO_CARD === $money['kind']
					? [ 'status' => 'refunded', 'amount' => $money['amount'] ]
					: ( CancellationRefund::TO_CREDIT === $money['kind'] ? [ 'status' => 'credited', 'amount' => $money['amount'] ] : [ 'status' => 'none', 'amount' => 0.0 ] );
				$rows[] = BookingService::outcomes_for( $booking, [
					'pack_restored'   => (int) ( $booking->client_package_id ?? 0 ) > 0 && 'package' === (string) ( $booking->payment_method ?? '' ),
					'credit_refunded' => (int) ( $booking->session_credit_id ?? 0 ) > 0,
				], $refund );
			}

			$rows = array_merge( $rows, ( new BookingService() )->retire_bookings_for_cancelled_session( $session_id, $reason, $card_to ) );

			$result = [
				'session_id'          => $session_id,
				'class_id'            => (int) $session->class_id,
				'start_datetime'      => (string) $session->start_datetime,
				'reason'              => $reason,
				'bookings'            => $rows,
				'waitlist'            => ( new WaitlistService() )->close_for_cancelled_session( $session_id ),
				'sub_requests_closed' => SubRequestService::close_for_session( $session_id ),
				'instructors'         => SessionService::teaching_team( $session_id ),
			];
		} catch ( \Throwable $e ) {
			Logger::error( 'Closure: recovering a half-done cancel threw', [ 'closure_id' => $closure->id, 'session_id' => $session_id, 'error' => $e->getMessage() ] );
			Closure::finish_item( (int) $item->id, Closure::ITEM_FAILED, [], $e->getMessage() );
			return false;
		}

		Logger::warning( 'Closure: recovered a session an earlier batch had half-cancelled', [ 'closure_id' => $closure->id, 'session_id' => $session_id, 'bookings' => count( $rows ) ] );
		self::record_done( $closure, $item, self::compact_result( $result ) + [ 'recovered' => true ] );
		return true;
	}

	/**
	 * Records a cancelled session and its retired bookings.
	 *
	 * @param array<string, mixed> $outcome compact_result() row.
	 */
	private static function record_done( object $closure, object $item, array $outcome ): void {
		foreach ( $outcome['bookings'] as $row ) {
			Closure::add_booking_item(
				(int) $closure->id,
				(int) $item->session_id,
				(int) $row['booking_id'],
				(int) ( $row['enrollment_id'] ?? 0 ) > 0 ? Closure::ACTION_COURSE_DATE : Closure::ACTION_BOOKING,
				$row
			);
		}
		Closure::finish_item( (int) $item->id, Closure::ITEM_DONE, $outcome );
	}

	/**
	 * The part of a cancel_session() result a closure keeps: enough to write
	 * every closing message and the summary, with each booking's course link
	 * and booker (household bookers hear, rule 173).
	 *
	 * @param array<string, mixed> $result
	 *
	 * @return array<string, mixed>
	 */
	public static function compact_result( array $result ): array {
		global $wpdb;

		$bookings = [];
		$ids      = array_map( static fn( array $b ): int => (int) ( $b['booking_id'] ?? 0 ), (array) ( $result['bookings'] ?? [] ) );
		$extra    = [];
		foreach ( array_filter( $ids ) as $booking_id ) {
			$extra[ $booking_id ] = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT enrollment_id, booked_by_user_id FROM %i WHERE id = %d',
					DbTables::bookings(),
					$booking_id
				)
			);
		}

		foreach ( (array) ( $result['bookings'] ?? [] ) as $row ) {
			$booking_id = (int) ( $row['booking_id'] ?? 0 );
			$more       = $extra[ $booking_id ] ?? null;
			$refund     = (array) ( $row['refund'] ?? [] );
			$bookings[] = [
				'booking_id'        => $booking_id,
				'client_id'         => (int) ( $row['client_id'] ?? 0 ),
				'parent_booking_id' => (int) ( $row['parent_booking_id'] ?? 0 ),
				'group_size'        => (int) ( $row['group_size'] ?? 1 ),
				'guest_email'       => (string) ( $row['guest_email'] ?? '' ),
				'guest_name'        => (string) ( $row['guest_name'] ?? '' ),
				'payment_method'    => (string) ( $row['payment_method'] ?? '' ),
				'payment_status'    => (string) ( $row['payment_status'] ?? '' ),
				'outcomes'          => array_values( (array) ( $row['outcomes'] ?? [] ) ),
				'card_amount'       => (float) ( $row['card_amount'] ?? 0 ),
				'credit_amount'     => (float) ( $row['credit_amount'] ?? 0 ),
				'card_to_credit'    => 'credited' === ( $refund['status'] ?? '' ) ? round( (float) ( $refund['amount'] ?? 0 ), 2 ) : 0.0,
				'entitlements'      => array_intersect_key( (array) ( $row['entitlements'] ?? [] ), array_flip( [ 'pack_restored', 'credit_refunded', 'invoices_voided', 'balance_refunded', 'balance_amount' ] ) ),
				'enrollment_id'     => $more ? (int) ( $more->enrollment_id ?? 0 ) : 0,
				'booked_by_user_id' => $more ? (int) ( $more->booked_by_user_id ?? 0 ) : 0,
			];
		}

		return [
			'session_id'          => (int) ( $result['session_id'] ?? 0 ),
			'class_id'            => (int) ( $result['class_id'] ?? 0 ),
			'start_datetime'      => (string) ( $result['start_datetime'] ?? '' ),
			'reason'              => (string) ( $result['reason'] ?? '' ),
			'bookings'            => $bookings,
			'waitlist'            => array_values( (array) ( $result['waitlist'] ?? [] ) ),
			'sub_requests_closed' => array_values( array_map( 'intval', (array) ( $result['sub_requests_closed'] ?? [] ) ) ),
			'instructors'         => array_values( array_map( 'intval', (array) ( $result['instructors'] ?? [] ) ) ),
		];
	}

	/**
	 * Every batch is done: send the closing messages ONCE, then the staff
	 * summary. Only the request that flips running → notifying sends, and
	 * only rows no earlier finish covered (a retry mails only the newly
	 * cancelled).
	 */
	public static function finish( int $closure_id, ?string $now_utc = null ): bool {
		if ( ! Closure::transition( $closure_id, [ Closure::STATUS_RUNNING ], Closure::STATUS_NOTIFYING ) ) {
			return false;
		}

		$closure = Closure::find( $closure_id );
		if ( null === $closure ) {
			return false;
		}
		$now_utc = $now_utc ?? gmdate( 'Y-m-d H:i:s' );

		$fresh   = [];
		$results = [];
		foreach ( Closure::session_items( $closure_id, Closure::ITEM_DONE ) as $item ) {
			if ( null === $item->notified_at && isset( $item->outcome['bookings'] ) ) {
				$fresh[]   = (int) $item->id;
				$results[] = $item->outcome;
			}
		}

		$urgency = ClosureWindow::urgency( (string) $closure->start_local, (string) $closure->timezone, $now_utc );
		$sent    = ClosureNotifier::send_notices( $closure, $results, $urgency );

		$booking_item_ids = [];
		foreach ( Closure::booking_items( $closure_id ) as $row ) {
			if ( null === $row->notified_at && in_array( (int) $row->session_id, array_map( static fn( array $r ): int => (int) $r['session_id'], $results ), true ) ) {
				$booking_item_ids[] = (int) $row->id;
			}
		}
		Closure::mark_notified( array_merge( $fresh, $booking_item_ids ) );

		$progress = Closure::progress( $closure_id );
		$counts   = self::tally( $closure_id );
		$previous = (array) ( $closure->counts['notified'] ?? [] );
		foreach ( $sent as $k => $v ) {
			$previous[ $k ] = (int) ( $previous[ $k ] ?? 0 ) + (int) $v;
		}
		$counts['notified'] = $previous;
		$counts['preview']  = $closure->counts['preview'] ?? [];
		$counts['confirmed_by'] = (int) ( $closure->counts['confirmed_by'] ?? 0 );
		$counts['urgency']  = $urgency;
		// A dates change (1.211.0) keeps its history and what it reopened.
		foreach ( [ 'changes', 'reopened' ] as $keep ) {
			if ( isset( $closure->counts[ $keep ] ) ) {
				$counts[ $keep ] = $closure->counts[ $keep ];
			}
		}

		$failed = $progress['failed'] > 0;
		Closure::set( $closure_id, [
			'status'         => $failed ? Closure::STATUS_FAILED : Closure::STATUS_DONE,
			'counts'         => $counts,
			'completed_at'   => $now_utc,
			'notice_sent_at' => '' !== (string) ( $closure->notice_sent_at ?? '' ) ? (string) $closure->notice_sent_at : $now_utc,
		] );

		$closure = Closure::find( $closure_id ) ?? $closure;
		ClosureNotifier::send_summary( $closure, $counts, self::failures( $closure_id ), self::manual_refunds( $closure_id ) );

		Logger::info( 'Closure finished', [ 'closure_id' => $closure_id, 'failed' => $progress['failed'], 'notified' => $sent ] );

		/**
		 * A studio closure finished cancelling (and has told everyone).
		 *
		 * @param int                  $closure_id
		 * @param array<string, mixed> $window  self::window_payload().
		 * @param array<string, mixed> $counts  The run's totals.
		 */
		do_action( 'gather_grove_closure_completed', $closure_id, self::window_payload( $closure ), $counts );

		return true;
	}

	/**
	 * Retry: failed session rows go back to pending and a batch is queued.
	 * Nothing already done is touched.
	 */
	public static function retry( int $closure_id ): bool {
		$closure = Closure::find( $closure_id );
		if ( null !== $closure && Closure::STATUS_NOTIFYING === (string) $closure->status ) {
			return self::revive_stalled( $closure_id );
		}
		if ( null === $closure || ! in_array( (string) $closure->status, [ Closure::STATUS_FAILED, Closure::STATUS_DONE ], true ) ) {
			return false;
		}
		if ( 0 === Closure::requeue_failed( $closure_id ) ) {
			return false;
		}
		if ( ! Closure::transition( $closure_id, [ Closure::STATUS_FAILED, Closure::STATUS_DONE ], Closure::STATUS_RUNNING ) ) {
			return false;
		}
		self::schedule_batch( $closure_id );
		return true;
	}

	/**
	 * A closure left in `notifying` for over STALE_MINUTES — finish() died
	 * after claiming the run — goes back to running and finishes again. Rows
	 * already stamped `notified_at` are not mailed again; the rest are.
	 */
	public static function revive_stalled( int $closure_id ): bool {
		if ( ! self::is_stalled( Closure::find( $closure_id ) ) ) {
			return false;
		}
		if ( ! Closure::transition( $closure_id, [ Closure::STATUS_NOTIFYING ], Closure::STATUS_RUNNING ) ) {
			return false;
		}
		Logger::warning( 'Closure: finishing a run whose notify step stalled', [ 'closure_id' => $closure_id ] );
		self::schedule_batch( $closure_id, true );
		return true;
	}

	/** Whether a closure is stuck in `notifying`. */
	public static function is_stalled( ?object $closure ): bool {
		if ( null === $closure || Closure::STATUS_NOTIFYING !== (string) $closure->status ) {
			return false;
		}
		$updated = strtotime( (string) ( $closure->updated_at ?? '' ) . ' UTC' );
		return false !== $updated && ( time() - $updated ) > self::STALE_MINUTES * MINUTE_IN_SECONDS;
	}

	/**
	 * Ends a closure ("Lift"): it stops showing (portal, reminders) and
	 * release B's guards stop honouring it. With $reopen (1.211.0) its
	 * cancelled sessions that have not started yet go back on the schedule,
	 * EMPTY, and everyone they were cancelled for is told "it is back on —
	 * book again" (course dates are restored, since they moved no money).
	 * Money never moves back: nobody is charged again, no refund is undone.
	 *
	 * @return array{ok:bool, reopened:int}
	 */
	public static function lift( int $closure_id, int $user_id = 0, bool $reopen = false ): array {
		$user_id = $user_id > 0 ? $user_id : (int) get_current_user_id();
		$ok      = Closure::transition(
			$closure_id,
			[ Closure::STATUS_DRAFT, Closure::STATUS_PREVIEWED, Closure::STATUS_DONE, Closure::STATUS_FAILED ],
			Closure::STATUS_LIFTED
		);
		if ( ! $ok ) {
			return [ 'ok' => false, 'reopened' => 0 ];
		}
		Closure::set( $closure_id, [ 'lifted_at' => gmdate( 'Y-m-d H:i:s' ), 'lifted_by' => $user_id ] );

		$reopened = [];
		$closure  = Closure::find( $closure_id );
		if ( $reopen && null !== $closure ) {
			$reopened = self::reopen_items( $closure, array_keys( self::cancelled_sessions( $closure_id ) ), $user_id );
			self::record_reopen( $closure, $reopened, ClosureNotifier::send_reopened( $closure, $reopened ), $user_id );
		}

		return [ 'ok' => true, 'reopened' => count( $reopened ) ];
	}

	// ── Change dates (1.211.0) ───────────────────────────────────────────────

	/**
	 * Sessions this closure actually cancelled (done, not skipped), with the
	 * UTC start of each: session_id => start_datetime.
	 *
	 * @return array<int, string>
	 */
	public static function cancelled_sessions( int $closure_id ): array {
		$out = [];
		foreach ( Closure::session_items( $closure_id, Closure::ITEM_DONE ) as $item ) {
			if ( isset( $item->outcome['skipped'] ) || ! isset( $item->outcome['bookings'] ) ) {
				continue;
			}
			$out[ (int) $item->session_id ] = (string) ( $item->outcome['start_datetime'] ?? '' );
		}
		return $out;
	}

	/**
	 * Splits the sessions a closure cancelled by a new window (pure):
	 *   - reopen — outside the new window and not started yet: back on;
	 *   - stay   — inside the new window: still cancelled, nobody re-told;
	 *   - past   — outside, but already started or over: history.
	 *
	 * @param array<int, string> $cancelled session_id => UTC start (cancelled_sessions()).
	 * @param list<int>          $in_new    Session ids the new window and scope take in.
	 *
	 * @return array{reopen:list<int>, stay:list<int>, past:list<int>}
	 */
	public static function change_plan( array $cancelled, array $in_new, string $now_utc ): array {
		$in_new = array_flip( array_map( 'intval', $in_new ) );
		$plan   = [ 'reopen' => [], 'stay' => [], 'past' => [] ];
		foreach ( $cancelled as $session_id => $start ) {
			if ( isset( $in_new[ (int) $session_id ] ) ) {
				$plan['stay'][] = (int) $session_id;
			} elseif ( '' !== $start && strcmp( $start, $now_utc ) > 0 ) {
				$plan['reopen'][] = (int) $session_id;
			} else {
				$plan['past'][] = (int) $session_id;
			}
		}
		return $plan;
	}

	/**
	 * A copy of the closure read with another window (nothing is written).
	 *
	 * @param array{start_local:string, end_local:string, all_day:bool} $window
	 */
	public static function with_window( object $closure, array $window ): object {
		$copy              = clone $closure;
		$copy->start_local = (string) $window['start_local'];
		$copy->end_local   = (string) $window['end_local'];
		$copy->all_day     = ! empty( $window['all_day'] );
		$copy->start_utc   = ClosureWindow::local_to_utc( $copy->start_local, (string) $closure->timezone );
		$copy->end_utc     = ClosureWindow::local_to_utc( $copy->end_local, (string) $closure->timezone );
		return $copy;
	}

	/**
	 * Saves the new window a finished closure should move to, for the change
	 * preview. Nothing is cancelled or reopened until apply_change().
	 *
	 * @param array{start_local:string, end_local:string, all_day:bool} $window ClosureWindow::normalise() + all_day.
	 */
	public static function propose_change( int $closure_id, array $window, int $user_id = 0 ): bool {
		$closure = Closure::find( $closure_id );
		if ( null === $closure || ! in_array( (string) $closure->status, [ Closure::STATUS_DONE, Closure::STATUS_FAILED ], true ) ) {
			return false;
		}
		$counts           = (array) $closure->counts;
		$counts['change'] = [
			'start_local' => (string) $window['start_local'],
			'end_local'   => (string) $window['end_local'],
			'all_day'     => ! empty( $window['all_day'] ),
			'excluded'    => [],
			'by'          => $user_id > 0 ? $user_id : (int) get_current_user_id(),
		];
		return Closure::set( $closure_id, [ 'counts' => $counts ] );
	}

	/** Drops a proposed change (the studio backed out). */
	public static function discard_change( int $closure_id ): void {
		$closure = Closure::find( $closure_id );
		if ( null !== $closure && isset( $closure->counts['change'] ) ) {
			$counts = (array) $closure->counts;
			unset( $counts['change'] );
			Closure::set( $closure_id, [ 'counts' => $counts ] );
		}
	}

	/**
	 * What moving a finished closure to its proposed window would do: the
	 * normal preview of the new window (sessions it would newly cancel — the
	 * ones this closure already cancelled count as already cancelled), plus
	 * which of this closure's cancelled sessions come back and which stay.
	 * Null when no change is proposed.
	 *
	 * @return array{window: array<string, mixed>, closure: object, preview: array<string, mixed>, plan: array{reopen:list<int>, stay:list<int>, past:list<int>}, reopen_rows: list<array<string, mixed>>}|null
	 */
	public static function change_preview( object $closure, ?string $now_utc = null ): ?array {
		$window = $closure->counts['change'] ?? null;
		if ( ! is_array( $window ) ) {
			return null;
		}
		$now_utc = $now_utc ?? gmdate( 'Y-m-d H:i:s' );

		$moved                    = self::with_window( $closure, $window );
		$moved->excluded_sessions = array_map( 'intval', (array) ( $window['excluded'] ?? [] ) );
		$in_new                   = array_map( static fn( object $s ): int => (int) $s->id, self::candidate_sessions( $moved ) );
		$plan                     = self::change_plan( self::cancelled_sessions( (int) $closure->id ), $in_new, $now_utc );

		$bookings = [];
		foreach ( Closure::session_items( (int) $closure->id, Closure::ITEM_DONE ) as $item ) {
			$bookings[ (int) $item->session_id ] = count( (array) ( $item->outcome['bookings'] ?? [] ) );
		}
		$rows = [];
		foreach ( $plan['reopen'] as $session_id ) {
			$row = SessionCancelNotifier::describe_session( $session_id );
			if ( null !== $row ) {
				$rows[] = $row + [ 'session_id' => $session_id, 'bookings' => $bookings[ $session_id ] ?? 0 ];
			}
		}

		return [
			'window'      => $window,
			'closure'     => $moved,
			'preview'     => self::preview( $moved, $now_utc ),
			'plan'        => $plan,
			'reopen_rows' => $rows,
		];
	}

	/**
	 * Moves a finished closure to its proposed window (1.211.0):
	 *
	 *   1. the closure takes the new window (reminder re-armed);
	 *   2. its cancelled sessions outside the new window that have not
	 *      started go back on the schedule, EMPTY (reopen_items()) — minus
	 *      any staff chose to keep cancelled — and their people are told
	 *      "it is back on, book again" right away;
	 *   3. sessions the new window newly takes in are cancelled the usual way
	 *      (batches → finish() → one notice per person, only to people not
	 *      told before). Sessions inside both windows stay cancelled and
	 *      nobody hears about them again.
	 *
	 * Money never moves back.
	 *
	 * @param list<int> $excluded       New-window sessions staff unticked.
	 * @param list<int> $keep_cancelled Sessions outside the new window staff want left cancelled.
	 *
	 * @return array{ok:bool, error:string, reopened:int, sessions:int}
	 */
	public static function apply_change( int $closure_id, array $excluded, array $keep_cancelled, int $user_id = 0 ): array {
		$fail    = static fn( string $error ): array => [ 'ok' => false, 'error' => $error, 'reopened' => 0, 'sessions' => 0 ];
		$user_id = $user_id > 0 ? $user_id : (int) get_current_user_id();
		$closure = Closure::find( $closure_id );
		if ( null === $closure ) {
			return $fail( 'not_found' );
		}
		if ( ! is_array( $closure->counts['change'] ?? null ) ) {
			return $fail( 'no_change' );
		}

		$counts                       = (array) $closure->counts;
		$counts['change']['excluded'] = array_values( array_unique( array_filter( array_map( 'absint', $excluded ) ) ) );
		$closure->counts              = $counts;
		$change                       = self::change_preview( $closure );
		if ( null === $change ) {
			return $fail( 'no_change' );
		}

		// Only one apply wins a double-click; running keeps Lift / Retry off it.
		if ( ! Closure::transition( $closure_id, [ Closure::STATUS_DONE, Closure::STATUS_FAILED ], Closure::STATUS_RUNNING ) ) {
			return $fail( 'not_editable' );
		}

		$window    = $change['window'];
		$history   = (array) ( $counts['changes'] ?? [] );
		$history[] = [
			'from' => [ 'start_local' => (string) $closure->start_local, 'end_local' => (string) $closure->end_local, 'all_day' => (bool) $closure->all_day ],
			'to'   => [ 'start_local' => (string) $window['start_local'], 'end_local' => (string) $window['end_local'], 'all_day' => ! empty( $window['all_day'] ) ],
			'by'   => $user_id,
			'at'   => gmdate( 'Y-m-d H:i:s' ),
		];
		unset( $counts['change'] );
		$counts['changes'] = $history;

		Closure::set( $closure_id, [
			'start_local'       => (string) $change['closure']->start_local,
			'end_local'         => (string) $change['closure']->end_local,
			'all_day'           => $change['closure']->all_day ? 1 : 0,
			'start_utc'         => (string) $change['closure']->start_utc,
			'end_utc'           => (string) $change['closure']->end_utc,
			'excluded_sessions' => $change['closure']->excluded_sessions,
			'reminder_sent_at'  => null,
			'notice_sent_at'    => null,
			'counts'            => $counts,
		] );
		$closure = Closure::find( $closure_id ) ?? $closure;

		$reopen   = array_values( array_diff( $change['plan']['reopen'], array_map( 'intval', $keep_cancelled ) ) );
		$reopened = self::reopen_items( $closure, $reopen, $user_id );
		self::record_reopen( $closure, $reopened, ClosureNotifier::send_reopened( $closure, $reopened ), $user_id );

		$new = $change['preview']['included_ids'];
		Closure::add_session_items( $closure_id, $new );
		Closure::set( $closure_id, [ 'started_at' => gmdate( 'Y-m-d H:i:s' ) ] );

		Logger::info( 'Closure dates changed', [
			'closure_id' => $closure_id,
			'reopened'   => count( $reopened ),
			'new'        => count( $new ),
			'user_id'    => $user_id,
		] );

		/**
		 * A finished closure was moved to new dates (1.211.0). Sessions it
		 * newly takes in are being cancelled; ones it let go are reopened.
		 *
		 * @param int                  $closure_id
		 * @param array<string, mixed> $window     window_payload() — the NEW window.
		 * @param array<string, mixed> $change     reopened (session ids), new (session ids).
		 */
		do_action( 'gather_grove_closure_changed', $closure_id, self::window_payload( $closure ), [
			'reopened' => array_map( static fn( array $r ): int => (int) $r['session_id'], $reopened ),
			'new'      => $new,
		] );

		self::schedule_batch( $closure_id );

		return [ 'ok' => true, 'error' => '', 'reopened' => count( $reopened ), 'sessions' => count( $new ) ];
	}

	/**
	 * Puts sessions this closure cancelled back on the schedule, through the
	 * one reopen path (SessionService::reopen_session()), restores the course
	 * dates on them (no money moved for those), and marks each row reopened.
	 * Sessions that have started, are no longer cancelled (someone rebuilt
	 * them by hand) or were never this closure's are skipped.
	 *
	 * @param list<int> $session_ids
	 *
	 * @return list<array<string, mixed>> The rows' compact_result() outcomes + `restored` (course booking ids).
	 */
	public static function reopen_items( object $closure, array $session_ids, int $user_id ): array {
		$wanted = array_flip( array_map( 'intval', $session_ids ) );
		if ( [] === $wanted ) {
			return [];
		}

		$sessions = new SessionService();
		$bookings = new BookingService();
		$out      = [];

		foreach ( Closure::session_items( (int) $closure->id, Closure::ITEM_DONE ) as $item ) {
			$session_id = (int) $item->session_id;
			if ( ! isset( $wanted[ $session_id ] ) || isset( $item->outcome['skipped'] ) || ! isset( $item->outcome['bookings'] ) ) {
				continue;
			}

			$result = $sessions->reopen_session( $session_id, [
				'source'      => 'closure',
				'reopened_by' => $user_id,
				'closure_id'  => (int) $closure->id,
			] );
			if ( empty( $result['reopened'] ) ) {
				Logger::info( 'Closure: session not reopened', [ 'closure_id' => $closure->id, 'session_id' => $session_id, 'why' => $result['error'] ?? '' ] );
				continue;
			}

			$restored = [];
			foreach ( (array) $item->outcome['bookings'] as $booking ) {
				if ( (int) ( $booking['enrollment_id'] ?? 0 ) > 0 && $bookings->restore_course_date( (int) $booking['booking_id'], $session_id ) ) {
					$restored[] = (int) $booking['booking_id'];
				}
			}

			Closure::mark_reopened( (int) $item->id, [
				'at'       => gmdate( 'Y-m-d H:i:s' ),
				'by'       => $user_id,
				'restored' => $restored,
			] );
			$out[] = $item->outcome + [ 'restored' => $restored ];
		}

		return $out;
	}

	/**
	 * Adds a reopen to the closure's record: how many came back and who was
	 * told, kept across finish() (counts['reopened']).
	 *
	 * @param list<array<string, mixed>> $reopened reopen_items() rows.
	 * @param array<string, int>         $sent     ClosureNotifier::send_reopened() counts.
	 */
	private static function record_reopen( object $closure, array $reopened, array $sent, int $user_id ): void {
		if ( [] === $reopened ) {
			return;
		}
		$fresh              = Closure::find( (int) $closure->id ) ?? $closure;
		$counts             = (array) $fresh->counts;
		$record             = (array) ( $counts['reopened'] ?? [] );
		$record['sessions'] = (int) ( $record['sessions'] ?? 0 ) + count( $reopened );
		$record['restored'] = (int) ( $record['restored'] ?? 0 ) + array_sum( array_map( static fn( array $r ): int => count( (array) ( $r['restored'] ?? [] ) ), $reopened ) );
		foreach ( $sent as $k => $v ) {
			$record['notified'][ $k ] = (int) ( $record['notified'][ $k ] ?? 0 ) + (int) $v;
		}
		$record['by']       = $user_id;
		$counts['reopened'] = $record;
		// The list and the result page read these figures: refresh them so a
		// closure shows what it still cancels (a running change re-tallies in
		// finish()).
		if ( isset( $counts['sessions'] ) ) {
			$counts = array_merge( $counts, self::tally( (int) $closure->id ) );
		}
		Closure::set( (int) $closure->id, [ 'counts' => $counts ] );

		Logger::info( 'Closure: sessions reopened', [ 'closure_id' => $closure->id, 'sessions' => count( $reopened ), 'notified' => $sent ] );
	}

	/**
	 * The run's totals, from the item rows (so a retry recounts everything).
	 *
	 * @return array<string, mixed>
	 */
	public static function tally( int $closure_id ): array {
		$session_outcomes = [];
		$statuses         = [];
		$reopened         = [];
		foreach ( Closure::session_items( $closure_id ) as $item ) {
			$session_outcomes[] = $item->outcome;
			$statuses[]         = (string) $item->status;
			if ( Closure::ITEM_REOPENED === (string) $item->status ) {
				$reopened[ (int) $item->session_id ] = true;
			}
		}
		// A booking on a session since put back on (1.211.0) keeps its money
		// in the totals — that money did move — but is no longer one of the
		// bookings or people this closure cancels.
		$booking_outcomes = array_map(
			static fn( object $row ): array => $row->outcome + [ 'reopened' => isset( $reopened[ (int) $row->session_id ] ) ],
			Closure::booking_items( $closure_id )
		);

		return self::tally_rows( $session_outcomes, $statuses, $booking_outcomes );
	}

	/**
	 * Pure tally over item outcomes.
	 *
	 * @param list<array<string, mixed>> $session_outcomes
	 * @param list<string>               $statuses         Parallel to $session_outcomes.
	 * @param list<array<string, mixed>> $booking_outcomes Rows flagged `reopened` count toward the money only.
	 *
	 * @return array<string, mixed>
	 */
	public static function tally_rows( array $session_outcomes, array $statuses, array $booking_outcomes ): array {
		$counts = [
			'sessions'          => 0,
			'already_cancelled' => 0,
			'already_started'   => 0,
			'failed'            => 0,
			'pending'           => 0,
			'bookings'          => 0,
			'people'            => 0,
			'course_dates'      => 0,
			'waitlist_closed'   => 0,
			'sub_requests'      => 0,
			'refund_failed'     => 0,
			'reopened_sessions' => 0,
			'money'             => self::empty_money(),
		];

		foreach ( $session_outcomes as $i => $outcome ) {
			$status = (string) ( $statuses[ $i ] ?? '' );
			if ( Closure::ITEM_FAILED === $status ) {
				++$counts['failed'];
				continue;
			}
			if ( Closure::ITEM_PENDING === $status ) {
				++$counts['pending'];
				continue;
			}
			if ( Closure::ITEM_REOPENED === $status ) {
				++$counts['reopened_sessions'];
				continue;
			}
			if ( isset( $outcome['skipped'] ) ) {
				if ( 'already_started' === $outcome['skipped'] ) {
					++$counts['already_started'];
				} else {
					++$counts['already_cancelled'];
				}
				continue;
			}
			++$counts['sessions'];
			$counts['waitlist_closed'] += count( (array) ( $outcome['waitlist'] ?? [] ) );
			$counts['sub_requests']    += count( (array) ( $outcome['sub_requests_closed'] ?? [] ) );
		}

		$people = [];
		foreach ( $booking_outcomes as $row ) {
			if ( empty( $row['reopened'] ) ) {
				++$counts['bookings'];
				$key            = (int) ( $row['client_id'] ?? 0 ) > 0 ? 'c' . (int) $row['client_id'] : 'e' . strtolower( (string) ( $row['guest_email'] ?? '' ) );
				$people[ $key ] = true;

				if ( (int) ( $row['enrollment_id'] ?? 0 ) > 0 ) {
					++$counts['course_dates'];
				}
			}

			$outcomes = (array) ( $row['outcomes'] ?? [] );
			$counts['money']['card']           += (float) ( $row['card_amount'] ?? 0 );
			$counts['money']['card_to_credit'] += (float) ( $row['card_to_credit'] ?? 0 );
			$counts['money']['credit']         += max( 0.0, (float) ( $row['credit_amount'] ?? 0 ) - (float) ( $row['card_to_credit'] ?? 0 ) );
			if ( in_array( 'pack_returned', $outcomes, true ) ) {
				$counts['money']['pack_sessions'] += max( 1, (int) ( $row['group_size'] ?? 1 ) );
			}
			if ( in_array( 'session_credit_returned', $outcomes, true ) ) {
				++$counts['money']['session_credits'];
			}
			$counts['money']['invoices_voided'] += (int) ( $row['entitlements']['invoices_voided'] ?? ( in_array( 'invoice_voided', $outcomes, true ) ? 1 : 0 ) );
			if ( [] !== array_intersect( [ 'refund_failed', 'manual_refund' ], $outcomes ) ) {
				++$counts['refund_failed'];
			}
		}
		$counts['people'] = count( $people );

		foreach ( [ 'card', 'card_to_credit', 'credit' ] as $k ) {
			$counts['money'][ $k ] = round( (float) $counts['money'][ $k ], 2 );
		}

		return $counts;
	}

	/**
	 * Failed session rows, described, for the summary and the Retry screen.
	 *
	 * @return list<array{session_id:int, label:string, error:string}>
	 */
	public static function failures( int $closure_id ): array {
		$out = [];
		foreach ( Closure::session_items( $closure_id, Closure::ITEM_FAILED ) as $item ) {
			$row   = SessionCancelNotifier::describe_session( (int) $item->session_id );
			$out[] = [
				'session_id' => (int) $item->session_id,
				'label'      => null !== $row ? trim( $row['class_name'] . ' — ' . $row['date'] . ' ' . $row['time'] ) : '#' . (int) $item->session_id,
				'error'      => (string) ( $item->error ?? '' ),
			];
		}
		return $out;
	}

	/**
	 * Bookings whose payment staff must refund by hand (a failed card
	 * refund, or marked paid with nothing refundable), described.
	 *
	 * @return list<array{booking_id:int, label:string, error:string}>
	 */
	public static function manual_refunds( int $closure_id ): array {
		$out = [];
		foreach ( Closure::booking_items( $closure_id ) as $item ) {
			$outcomes = (array) ( $item->outcome['outcomes'] ?? [] );
			if ( [] === array_intersect( [ 'refund_failed', 'manual_refund' ], $outcomes ) ) {
				continue;
			}
			$row    = SessionCancelNotifier::describe_session( (int) $item->session_id );
			$person = SessionCancelNotifier::resolve_person( (int) ( $item->outcome['client_id'] ?? 0 ), (string) ( $item->outcome['guest_email'] ?? '' ), (string) ( $item->outcome['guest_name'] ?? '' ) );
			$out[]  = [
				'booking_id' => (int) $item->booking_id,
				'label'      => trim( sprintf( '#%d · %s — %s', (int) $item->booking_id, '' !== $person['name'] ? $person['name'] : $person['email'], null !== $row ? $row['class_name'] . ' ' . $row['date'] : '' ) ),
				'error'      => in_array( 'refund_failed', $outcomes, true )
					? __( 'card refund failed — refund by hand', 'gather-grove-booking' )
					: sprintf(
						/* translators: %s: how it was paid, e.g. cash */
						__( 'paid by %s — needs a manual refund', 'gather-grove-booking' ),
						(string) ( $item->outcome['payment_method'] ?? '' )
					),
			];
		}
		return $out;
	}

	/**
	 * What the public events carry.
	 *
	 * @return array<string, mixed>
	 */
	public static function window_payload( object $closure ): array {
		return [
			'closure_id'  => (int) $closure->id,
			'title'       => (string) $closure->title,
			'reason'      => (string) $closure->reason,
			'start_local' => (string) $closure->start_local,
			'end_local'   => (string) $closure->end_local,
			'timezone'    => (string) $closure->timezone,
			'start_utc'   => (string) ( $closure->start_utc ?? '' ),
			'end_utc'     => (string) ( $closure->end_utc ?? '' ),
			'all_day'     => (bool) $closure->all_day,
			'scope'       => (array) $closure->scope,
		];
	}

	// ── Day-before reminders ─────────────────────────────────────────────────

	/**
	 * Hourly: for every finished closure starting in the next two days, send
	 * the "no class tomorrow" reminder on the studio's day before, from
	 * REMINDER_LOCAL_HOUR — unless the notice itself went out under 36 hours
	 * before the start (then it WAS the urgent notice, and a second email the
	 * same evening is noise). Each closure is decided once
	 * (`reminder_sent_at`).
	 *
	 * @return array{sent:int, skipped:int}
	 */
	public static function reminder_tick( ?string $now_utc = null ): array {
		$now_utc = $now_utc ?? gmdate( 'Y-m-d H:i:s' );
		$report  = [ 'sent' => 0, 'skipped' => 0 ];

		$horizon = gmdate( 'Y-m-d H:i:s', (int) strtotime( $now_utc . ' UTC' ) + 3 * DAY_IN_SECONDS );

		foreach ( Closure::confirmed_between( $now_utc, $horizon ) as $closure ) {
			if ( ! in_array( (string) $closure->status, [ Closure::STATUS_DONE, Closure::STATUS_FAILED ], true ) ) {
				continue;
			}
			if ( '' !== (string) ( $closure->reminder_sent_at ?? '' ) ) {
				continue;
			}

			$decision = ClosureWindow::reminder_decision(
				(string) $closure->start_local,
				(string) $closure->timezone,
				(string) ( $closure->notice_sent_at ?? '' ),
				$now_utc
			);

			if ( 'wait' === $decision ) {
				continue;
			}

			$counts = (array) $closure->counts;
			if ( 'skip' === $decision ) {
				$counts['reminder'] = [ 'status' => 'skipped' ];
				++$report['skipped'];
			} else {
				$counts['reminder'] = [ 'status' => 'sent' ] + ClosureNotifier::send_reminders( $closure );
				++$report['sent'];
			}

			Closure::set( (int) $closure->id, [ 'reminder_sent_at' => $now_utc, 'counts' => $counts ] );
		}

		return $report;
	}

	// ── Portal notices ───────────────────────────────────────────────────────

	/**
	 * Closures to announce on a client's My Account page: upcoming within
	 * PORTAL_DAYS_AHEAD days or in effect. A whole-studio closure shows to
	 * everyone; a narrower one only to someone whose booking it cancelled
	 * (their own, or one they booked for a household member).
	 *
	 * @return list<array{closure_id:int, title:string, dates:string, reason:string}>
	 */
	public static function portal_notices_for_client( int $client_id, int $user_id ): array {
		global $wpdb;

		$out = [];
		foreach ( self::portal_candidates() as $closure ) {
			if ( 'all' !== ( $closure->scope['type'] ?? 'all' ) ) {
				$hit = (int) $wpdb->get_var(
					$wpdb->prepare(
						'SELECT COUNT(*) FROM %i ci
						 INNER JOIN %i b ON b.id = ci.booking_id
						 WHERE ci.closure_id = %d AND ci.booking_id > 0
						   AND ( b.client_id = %d OR b.booked_by_user_id = %d )
						   AND NOT EXISTS ( SELECT 1 FROM %i r WHERE r.closure_id = ci.closure_id AND r.session_id = ci.session_id AND r.booking_id = 0 AND r.status = %s )',
						DbTables::closure_items(),
						DbTables::bookings(),
						(int) $closure->id,
						$client_id,
						$user_id,
						DbTables::closure_items(),
						Closure::ITEM_REOPENED
					)
				);
				if ( 0 === $hit ) {
					continue;
				}
			}
			$out[] = self::portal_row( $closure );
		}
		return $out;
	}

	/**
	 * Closures to announce on an instructor's dashboard — whole-studio, or
	 * one that cancelled a session they lead, were subbing or co-teach.
	 *
	 * @return list<array{closure_id:int, title:string, dates:string, reason:string}>
	 */
	public static function portal_notices_for_instructor( int $instructor_id ): array {
		global $wpdb;

		$out = [];
		foreach ( self::portal_candidates() as $closure ) {
			if ( 'all' !== ( $closure->scope['type'] ?? 'all' ) ) {
				$hit = (int) $wpdb->get_var(
					$wpdb->prepare(
						'SELECT COUNT(*) FROM %i ci
						 INNER JOIN %i s ON s.id = ci.session_id
						 WHERE ci.closure_id = %d AND ci.booking_id = 0 AND ci.status <> %s
						   AND ( s.instructor_id = %d OR s.sub_instructor_id = %d
						         OR EXISTS ( SELECT 1 FROM %i si WHERE si.session_id = s.id AND si.instructor_id = %d ) )',
						DbTables::closure_items(),
						DbTables::sessions(),
						(int) $closure->id,
						Closure::ITEM_REOPENED,
						$instructor_id,
						$instructor_id,
						DbTables::session_instructors(),
						$instructor_id
					)
				);
				if ( 0 === $hit ) {
					continue;
				}
			}
			$out[] = self::portal_row( $closure );
		}
		return $out;
	}

	/** @return list<object> */
	private static function portal_candidates(): array {
		$now = gmdate( 'Y-m-d H:i:s' );
		$to  = gmdate( 'Y-m-d H:i:s', time() + self::PORTAL_DAYS_AHEAD * DAY_IN_SECONDS );
		return Closure::confirmed_between( $now, $to );
	}

	/** @return array{closure_id:int, title:string, dates:string, reason:string, whole_studio:bool} */
	private static function portal_row( object $closure ): array {
		return [
			'closure_id'   => (int) $closure->id,
			'title'        => (string) $closure->title,
			'dates'        => ClosureWindow::label( (string) $closure->start_local, (string) $closure->end_local, (bool) $closure->all_day ),
			'reason'       => (string) $closure->reason,
			'whole_studio' => ClosureWindow::is_whole_studio( (array) $closure->scope ),
		];
	}

	// ── Session lookup ───────────────────────────────────────────────────────

	/**
	 * Sessions the closure's window and scope take in, each with `overlap`
	 * (FULL | EDGE) and `timezone` attached. Read broadly by UTC, then decided
	 * exactly on each location's wall clock (DST-safe).
	 *
	 * @return list<object>
	 */
	public static function candidate_sessions( object $closure ): array {
		global $wpdb;

		$start_utc = '' !== (string) ( $closure->start_utc ?? '' ) ? (string) $closure->start_utc : ClosureWindow::local_to_utc( (string) $closure->start_local, (string) $closure->timezone );
		$end_utc   = '' !== (string) ( $closure->end_utc ?? '' ) ? (string) $closure->end_utc : ClosureWindow::local_to_utc( (string) $closure->end_local, (string) $closure->timezone );
		$from      = gmdate( 'Y-m-d H:i:s', (int) strtotime( $start_utc . ' UTC' ) - 2 * DAY_IN_SECONDS );
		$to        = gmdate( 'Y-m-d H:i:s', (int) strtotime( $end_utc . ' UTC' ) + 2 * DAY_IN_SECONDS );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, class_id, service_id, instructor_id, is_substitute, sub_instructor_id,
				        location_id, room_id, start_datetime, end_datetime, status, seats_taken, capacity
				 FROM %i
				 WHERE start_datetime < %s
				   AND end_datetime > %s
				   AND status IN ( 'scheduled', 'postponed', 'cancelled', 'completed' )
				 ORDER BY start_datetime ASC, id ASC",
				DbTables::sessions(),
				$to,
				$from
			)
		);

		$scope = (array) $closure->scope;
		$out   = [];
		foreach ( (array) $rows as $session ) {
			$timezone = self::location_timezone( (int) $session->location_id );
			$overlap  = ClosureWindow::overlap(
				(string) $session->start_datetime,
				(string) $session->end_datetime,
				$timezone,
				(string) $closure->start_local,
				(string) $closure->end_local
			);
			if ( ClosureWindow::NONE === $overlap ) {
				continue;
			}

			$team = [];
			if ( 'instructors' === ( $scope['type'] ?? '' ) ) {
				$team = SessionService::teaching_team( (int) $session->id );
			}

			$ctx = [
				'class_id'       => (int) $session->class_id,
				'service_id'     => (int) ( $session->service_id ?? 0 ),
				'location_id'    => (int) $session->location_id,
				'room_id'        => (int) ( $session->room_id ?? 0 ),
				'instructor_ids' => $team,
			];
			if ( ! ClosureWindow::scope_matches( $scope, $ctx, (bool) $closure->block_appointments ) ) {
				continue;
			}

			$session->overlap  = $overlap;
			$session->timezone = $timezone;
			$out[]             = $session;
		}

		return $out;
	}

	/** A location's timezone, or the site's. */
	public static function location_timezone( int $location_id ): string {
		static $cache = [];
		if ( isset( $cache[ $location_id ] ) ) {
			return $cache[ $location_id ];
		}
		$tz = $location_id > 0 ? (string) get_post_meta( $location_id, 'gg_location_timezone', true ) : '';
		if ( '' === $tz ) {
			$tz = DateTimeHelper::get_site_timezone();
		}
		return $cache[ $location_id ] = $tz;
	}

	/**
	 * A preview row for one session.
	 *
	 * @return array<string, mixed>
	 */
	private static function describe( object $session ): array {
		$timezone = (string) ( $session->timezone ?? self::location_timezone( (int) $session->location_id ) );
		$start    = ClosureWindow::utc_to_local( (string) $session->start_datetime, $timezone );
		$end      = ClosureWindow::utc_to_local( (string) $session->end_datetime, $timezone );
		$start_ts = (int) strtotime( $start . ' UTC' );
		$end_ts   = (int) strtotime( $end . ' UTC' );
		$utc      = new \DateTimeZone( 'UTC' );

		$class_id   = (int) $session->class_id;
		$service_id = (int) ( $session->service_id ?? 0 );
		$post_id    = $class_id > 0 ? $class_id : $service_id;

		$instructor_id = 1 === (int) ( $session->is_substitute ?? 0 ) && (int) ( $session->sub_instructor_id ?? 0 ) > 0
			? (int) $session->sub_instructor_id
			: (int) $session->instructor_id;

		return [
			'session_id'      => (int) $session->id,
			'class_id'        => $class_id,
			'is_appointment'  => $class_id <= 0 && $service_id > 0,
			'class_name'      => $post_id > 0 ? (string) get_the_title( $post_id ) : '',
			'day'             => substr( $start, 0, 10 ),
			'day_label'       => wp_date( DateTimeHelper::localized_format( 'l, F j, Y' ), $start_ts, $utc ),
			'time'            => wp_date( DateTimeHelper::localized_format( 'g:i A' ), $start_ts, $utc ) . ' – ' . wp_date( DateTimeHelper::localized_format( 'g:i A' ), $end_ts, $utc ),
			'location_name'   => (int) $session->location_id > 0 ? (string) get_the_title( (int) $session->location_id ) : '',
			'instructor_name' => $instructor_id > 0 ? (string) get_the_title( $instructor_id ) : '',
			'status'          => (string) $session->status,
			'edge'            => false,
			'included'        => true,
		];
	}

	/** @return list<object> */
	private static function live_bookings( int $session_id ): array {
		global $wpdb;
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE session_id = %d AND status IN ( 'confirmed', 'pending_approval' )",
				DbTables::bookings(),
				$session_id
			)
		);
	}

	private static function waitlisted( int $session_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE session_id = %d AND status IN ( 'waiting', 'notified' )",
				DbTables::waitlist(),
				$session_id
			)
		);
	}

	/** The live card (or paid-invoice, rule 184) payment on a booking, 0 when none. */
	private static function card_amount( object $booking ): float {
		$txn = CancellationRefund::card_payment( $booking ) ?? CancellationRefund::invoice_payment( $booking );
		return null !== $txn ? round( (float) $txn->amount, 2 ) : 0.0;
	}
}
