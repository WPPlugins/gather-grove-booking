<?php
/**
 * JobRunner — the canonical async/background-job facade for the Gather Grove
 * ecosystem, with an opt-in retry + dead-letter layer.
 *
 * @package GatherGrove\Core
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Async;

use GatherGrove\Core\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * A thin facade over the bundled Action Scheduler (`as_*` functions) plus a
 * retry-aware dispatch wrapper.
 *
 * Two layers:
 *
 *  1. The FACADE — {@see enqueue()} / {@see schedule()} / {@see recurring()} /
 *     {@see cancel()} / {@see is_scheduled()} — straight pass-throughs to Action
 *     Scheduler. Use these anywhere you'd reach for `as_*` directly; they give
 *     every GG plugin one uniform call site and degrade to a no-op if AS somehow
 *     isn't present (core bundles it, so at runtime it is).
 *
 *  2. The RETRY layer — {@see register()}. Register a handler with a retry
 *     policy and JobRunner wraps it: a thrown handler is re-enqueued with
 *     exponential backoff up to `max_attempts`, then parked in
 *     {@see DeadLetterLog}. This is ADR 0001's Async payload value (longevity
 *     gap #3) — Action Scheduler does NOT retry failed actions on its own.
 *
 * Retry bookkeeping rides in an envelope arg ({@see ENVELOPE_FLAG}), so a
 * registered handler still receives exactly the arguments the caller passed to
 * {@see enqueue()} / {@see schedule()} — the attempt counter stays invisible to
 * consumer code.
 */
final class JobRunner {

	/**
	 * Marker key identifying a JobRunner retry envelope (vs. a raw AS arg).
	 */
	private const ENVELOPE_FLAG = '__gg_job';

	/**
	 * Default attempt ceiling for {@see register()} when `max_attempts` is unset.
	 */
	public const DEFAULT_MAX_ATTEMPTS = 5;

	/**
	 * Default backoff schedule in seconds: 1m → 5m → 30m → 2h → 12h. The element
	 * at index N is the wait after the Nth (0-based) attempt fails. Mirrors
	 * notion-sync's hand-rolled RetryQueue so its convergence is behaviour-for-
	 * behaviour.
	 *
	 * @var int[]
	 */
	public const DEFAULT_BACKOFF = array( 60, 300, 1800, 7200, 43200 );

	/**
	 * Registered retry policies, keyed by hook.
	 *
	 * @var array<string, array{handler: callable, max_attempts: int, backoff: int[], group: string, dlq: bool}>
	 */
	private static $registry = array();

	// ---------------------------------------------------------------------
	// Facade — straight Action Scheduler pass-throughs.
	// ---------------------------------------------------------------------

	/**
	 * Run `$hook` as soon as possible, asynchronously.
	 *
	 * @param string                   $hook  The action hook to fire.
	 * @param array<int|string, mixed> $args  Handler arguments.
	 * @param string                   $group Optional Action Scheduler group.
	 * @return void
	 */
	public static function enqueue( string $hook, array $args = array(), string $group = '' ): void {
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}
		as_enqueue_async_action( $hook, self::dispatch_args( $hook, $args ), $group );
	}

	/**
	 * Run `$hook` once at a specific time.
	 *
	 * @param int                      $timestamp Unix timestamp to run at.
	 * @param string                   $hook      The action hook to fire.
	 * @param array<int|string, mixed> $args      Handler arguments.
	 * @param string                   $group     Optional Action Scheduler group.
	 * @return void
	 */
	public static function schedule( int $timestamp, string $hook, array $args = array(), string $group = '' ): void {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}
		as_schedule_single_action( $timestamp, $hook, self::dispatch_args( $hook, $args ), $group );
	}

	/**
	 * Schedule `$hook` to run every `$interval` seconds.
	 *
	 * Retry wrapping does NOT apply to recurring actions (each run is independent
	 * and the schedule itself re-fires), so args pass straight through even for a
	 * registered hook.
	 *
	 * @param int                      $interval Seconds between runs.
	 * @param string                   $hook     The action hook to fire.
	 * @param array<int|string, mixed> $args     Handler arguments.
	 * @param string                   $group    Optional Action Scheduler group.
	 * @param int|null                 $first    First-run timestamp (default now + interval).
	 * @return void
	 */
	public static function recurring( int $interval, string $hook, array $args = array(), string $group = '', ?int $first = null ): void {
		if ( ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}
		$start = null !== $first ? $first : time() + $interval;
		as_schedule_recurring_action( $start, $interval, $hook, $args, $group );
	}

	/**
	 * Cancel all scheduled instances of `$hook`.
	 *
	 * @param string                   $hook  The action hook.
	 * @param array<int|string, mixed> $args  Match these args (empty = any).
	 * @param string                   $group Optional Action Scheduler group.
	 * @return void
	 */
	public static function cancel( string $hook, array $args = array(), string $group = '' ): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( $hook, $args, $group );
		}
	}

	/**
	 * Whether `$hook` has a pending scheduled action.
	 *
	 * @param string                   $hook  The action hook.
	 * @param array<int|string, mixed> $args  Match these args (empty = any).
	 * @param string                   $group Optional Action Scheduler group.
	 * @return bool
	 */
	public static function is_scheduled( string $hook, array $args = array(), string $group = '' ): bool {
		if ( ! function_exists( 'as_next_scheduled_action' ) ) {
			return false;
		}
		return false !== as_next_scheduled_action( $hook, $args, $group );
	}

	// ---------------------------------------------------------------------
	// Retry layer.
	// ---------------------------------------------------------------------

	/**
	 * Register a retry-aware handler for `$hook`.
	 *
	 * The handler is invoked with exactly the arguments passed to
	 * {@see enqueue()} / {@see schedule()}. If it throws, the job is re-enqueued
	 * with backoff up to `max_attempts`; on final failure it is dead-lettered
	 * (see {@see DeadLetterLog}).
	 *
	 * @param string               $hook    The action hook.
	 * @param callable             $handler Receives the caller's args; throw to signal failure.
	 * @param array<string, mixed> $opts Policy keys: `max_attempts` (int),
	 *                                    `backoff` (int[] seconds), `group`
	 *                                    (string), `dlq` (bool, default true).
	 * @return void
	 */
	public static function register( string $hook, callable $handler, array $opts = array() ): void {
		self::$registry[ $hook ] = array(
			'handler'      => $handler,
			'max_attempts' => max( 1, (int) ( $opts['max_attempts'] ?? self::DEFAULT_MAX_ATTEMPTS ) ),
			'backoff'      => self::normalize_backoff( $opts['backoff'] ?? self::DEFAULT_BACKOFF ),
			'group'        => (string) ( $opts['group'] ?? '' ),
			'dlq'          => (bool) ( $opts['dlq'] ?? true ),
		);

		if ( function_exists( 'add_action' ) ) {
			add_action(
				$hook,
				static function ( $envelope = array() ) use ( $hook ) {
					self::dispatch( $hook, is_array( $envelope ) ? $envelope : array( $envelope ) );
				},
				10,
				1
			);
		}
	}

	/**
	 * Run a registered handler, applying the retry/dead-letter policy. Called by
	 * the wrapper {@see register()} attaches to the hook.
	 *
	 * @param string               $hook     The action hook.
	 * @param array<string, mixed> $envelope The retry envelope (or a raw arg).
	 * @return void
	 */
	private static function dispatch( string $hook, array $envelope ): void {
		$policy = self::$registry[ $hook ] ?? null;
		if ( null === $policy ) {
			return;
		}

		$is_envelope = ! empty( $envelope[ self::ENVELOPE_FLAG ] );
		$args        = $is_envelope ? (array) ( $envelope['args'] ?? array() ) : array( $envelope );
		$attempt     = $is_envelope ? (int) ( $envelope['attempt'] ?? 0 ) : 0;

		try {
			( $policy['handler'] )( ...array_values( $args ) );
		} catch ( \Throwable $e ) {
			self::handle_failure( $hook, $policy, $args, $attempt, $e );
		}
	}

	/**
	 * Decide a failed attempt's fate: re-enqueue with backoff, or dead-letter.
	 *
	 * @param string                   $hook    The action hook.
	 * @param array<string, mixed>     $policy  Normalised policy (see register()).
	 * @param array<int|string, mixed> $args    The handler args (unwrapped).
	 * @param int                      $attempt The 0-based attempt that just failed.
	 * @param \Throwable               $error   The failure.
	 * @return void
	 */
	private static function handle_failure( string $hook, array $policy, array $args, int $attempt, \Throwable $error ): void {
		$next = $attempt + 1;

		if ( $next >= $policy['max_attempts'] ) {
			if ( $policy['dlq'] ) {
				DeadLetterLog::record( $hook, $policy['group'], $args, $next, $error->getMessage() );
			}
			Logger::warning(
				'JobRunner: job dead-lettered after exhausting retries',
				array(
					'hook'     => $hook,
					'attempts' => $next,
					'error'    => $error->getMessage(),
				)
			);
			return;
		}

		$delay = self::backoff_delay( $policy['backoff'], $attempt );

		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action(
				time() + $delay,
				$hook,
				array( self::envelope( $args, $next ) ),
				$policy['group']
			);
		}
	}

	/**
	 * The backoff wait (seconds) after a given 0-based attempt fails. The last
	 * schedule entry is reused once attempts run past its length.
	 *
	 * @param int[] $backoff Backoff schedule.
	 * @param int   $attempt The 0-based attempt that just failed.
	 * @return int
	 */
	public static function backoff_delay( array $backoff, int $attempt ): int {
		if ( array() === $backoff ) {
			$backoff = self::DEFAULT_BACKOFF;
		}
		$index = max( 0, $attempt );
		$last  = count( $backoff ) - 1;
		if ( $index > $last ) {
			$index = $last;
		}
		return max( 0, (int) $backoff[ $index ] );
	}

	// ---------------------------------------------------------------------
	// Internals.
	// ---------------------------------------------------------------------

	/**
	 * The AS args list for a hook: a retry envelope when the hook is registered,
	 * the raw args otherwise (so the facade stays a clean pass-through for code
	 * that just wants Action Scheduler).
	 *
	 * @param string                   $hook The action hook.
	 * @param array<int|string, mixed> $args Caller args.
	 * @return array<int, mixed>
	 */
	private static function dispatch_args( string $hook, array $args ): array {
		if ( isset( self::$registry[ $hook ] ) ) {
			return array( self::envelope( $args, 0 ) );
		}
		return $args;
	}

	/**
	 * Build a retry envelope carrying the caller args and the attempt counter.
	 *
	 * @param array<int|string, mixed> $args    Caller args.
	 * @param int                      $attempt The attempt this envelope represents.
	 * @return array<string, mixed>
	 */
	private static function envelope( array $args, int $attempt ): array {
		return array(
			self::ENVELOPE_FLAG => true,
			'args'              => array_values( $args ),
			'attempt'           => $attempt,
		);
	}

	/**
	 * Coerce a backoff option to a list of non-negative ints, falling back to
	 * {@see DEFAULT_BACKOFF} when empty/invalid.
	 *
	 * @param mixed $backoff Raw `backoff` option.
	 * @return int[]
	 */
	private static function normalize_backoff( $backoff ): array {
		if ( ! is_array( $backoff ) || array() === $backoff ) {
			return self::DEFAULT_BACKOFF;
		}

		$out = array();
		foreach ( $backoff as $seconds ) {
			$out[] = max( 0, (int) $seconds );
		}
		return $out;
	}
}
