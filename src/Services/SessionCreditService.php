<?php
/**
 * Session-credits ledger service.
 *
 * A lot-based, per-member, per-class-type tally of bookable session
 * entitlements ("this 10-class pack grants 10 Vinyasa credits"). Distinct
 * from the money balance (BalanceService / gg_clients.studio_credit_balance):
 * session credits are counts of specific class types, each lot with its own
 * expiry.
 *
 * Each grant is an immutable lot (one row in gg_session_credits) with a
 * decrementing count_remaining and its own expires_at. Consumption draws down
 * the soonest-expiring, non-empty, non-expired lot first (FIFO-by-expiry) so
 * members never lose credits to expiry while a later-expiring lot sits unused.
 * A booking that consumes a credit records which lot it drew from on
 * gg_bookings.session_credit_id, so a cancellation can refund that exact lot.
 *
 * Mirrors BalanceService's atomicity discipline (rule 126): every mutation
 * runs inside START TRANSACTION … SELECT … FOR UPDATE … COMMIT so concurrent
 * books / grants / refunds never race. consume() is designed to be called from
 * INSIDE the caller's open booking transaction (see consume_within_tx) so the
 * credit decrement and the booking insert commit or roll back together.
 *
 * @see docs/session-credits-ledger-spec.md
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\Logger;

final class SessionCreditService {

	/**
	 * Recognised grant sources. source_ref is interpreted per source
	 * (course/enrollment id, gg_client_packages.id, admin user id, …).
	 */
	public const SOURCE_COURSES_ENROLLMENT = 'courses_enrollment';
	public const SOURCE_PACKAGE_PURCHASE   = 'package_purchase';
	public const SOURCE_ADMIN_GRANT        = 'admin_grant';
	public const SOURCE_MIGRATION          = 'migration';

	/**
	 * Display-only, unlocked read. Sum of count_remaining across the client's
	 * valid (non-expired, count_remaining > 0) lots for a class type.
	 *
	 * Do NOT use this to gate a spend decision — that races with concurrent
	 * consumes. consume() re-checks under FOR UPDATE.
	 */
	public static function balance_for( int $client_id, int $class_type_id ): int {
		if ( $client_id <= 0 || $class_type_id <= 0 ) {
			return 0;
		}

		global $wpdb;

		$total = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE( SUM( count_remaining ), 0 )
				 FROM %i
				 WHERE client_id = %d
				   AND class_type_id = %d
				   AND count_remaining > 0
				   AND ( expires_at IS NULL OR expires_at > UTC_TIMESTAMP() )",
				DbTables::session_credits(),
				$client_id,
				$class_type_id
			)
		);

		return null === $total ? 0 : (int) $total;
	}

	/**
	 * Grants a lot of session credits. Idempotent on (source, source_ref) when
	 * a non-empty $source_ref is supplied: a repeated grant event (e.g. Courses
	 * re-firing on re-sync) must NOT double-credit — the existing lot id is
	 * returned unchanged.
	 *
	 * @param int         $client_id     gg_clients.id (never a WP user_id, rule 35).
	 * @param int         $class_type_id ggrove_class_type term id.
	 * @param int         $count         Lot size (> 0).
	 * @param string      $source        One of the SOURCE_* constants.
	 * @param string|null $source_ref    Per-source reference; enables idempotency.
	 * @param string|null $expires_at    UTC 'Y-m-d H:i:s' expiry, or null = never.
	 *
	 * @return int New (or existing, on idempotent re-grant) lot id; 0 on failure.
	 */
	public static function grant(
		int     $client_id,
		int     $class_type_id,
		int     $count,
		string  $source,
		?string $source_ref = null,
		?string $expires_at = null
	): int {
		if ( $client_id <= 0 || $class_type_id <= 0 || $count <= 0 || '' === $source ) {
			Logger::error( 'SessionCreditService::grant invalid args', [
				'client_id'     => $client_id,
				'class_type_id' => $class_type_id,
				'count'         => $count,
				'source'        => $source,
			] );
			return 0;
		}

		$source     = substr( $source, 0, 40 );
		$source_ref = ( null === $source_ref || '' === $source_ref ) ? null : substr( $source_ref, 0, 191 );

		global $wpdb;
		$table = DbTables::session_credits();
		$now   = current_time( 'mysql', true ); // UTC.

		$wpdb->query( 'START TRANSACTION' );

		try {
			// Idempotency: when a ref is supplied, a matching lot means this
			// grant already landed. Lock the row so a concurrent duplicate
			// grant blocks here rather than inserting a second lot.
			if ( null !== $source_ref ) {
				$existing_id = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT id FROM %i
						 WHERE source = %s AND source_ref = %s
						 LIMIT 1
						 FOR UPDATE",
						DbTables::session_credits(),
						$source,
						$source_ref
					)
				);

				if ( null !== $existing_id ) {
					$wpdb->query( 'COMMIT' );
					return (int) $existing_id;
				}
			}

			$inserted = $wpdb->insert(
				$table,
				[
					'client_id'       => $client_id,
					'class_type_id'   => $class_type_id,
					'count_granted'   => $count,
					'count_remaining' => $count,
					'granted_at'      => $now,
					'expires_at'      => $expires_at,
					'source'          => $source,
					'source_ref'      => $source_ref,
					'created_at'      => $now,
				],
				[ '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s' ]
			);

			if ( false === $inserted ) {
				$wpdb->query( 'ROLLBACK' );
				Logger::error( 'SessionCreditService::grant INSERT failed', [
					'client_id'     => $client_id,
					'class_type_id' => $class_type_id,
					'source'        => $source,
					'db_error'      => $wpdb->last_error,
				] );
				return 0;
			}

			$lot_id = (int) $wpdb->insert_id;
			$wpdb->query( 'COMMIT' );

			return $lot_id;

		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );
			Logger::error( 'SessionCreditService::grant transaction failed', [
				'client_id'     => $client_id,
				'class_type_id' => $class_type_id,
				'error'         => $e->getMessage(),
			] );
			return 0;
		}
	}

	/**
	 * Atomically consumes ONE credit for this client + class type, FIFO-by-
	 * expiry, managing its own transaction. Returns the consumed lot id, or
	 * null if no valid lot is available.
	 *
	 * Most callers that need the consume to be atomic with a booking insert
	 * should use consume_within_tx() from inside their own open transaction
	 * instead — this self-managing wrapper is for standalone consumes.
	 */
	public static function consume( int $client_id, int $class_type_id ): ?int {
		global $wpdb;

		$wpdb->query( 'START TRANSACTION' );

		try {
			$lot_id = self::consume_within_tx( $client_id, $class_type_id );

			if ( null === $lot_id ) {
				$wpdb->query( 'ROLLBACK' );
				return null;
			}

			$wpdb->query( 'COMMIT' );
			return $lot_id;

		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );
			Logger::error( 'SessionCreditService::consume transaction failed', [
				'client_id'     => $client_id,
				'class_type_id' => $class_type_id,
				'error'         => $e->getMessage(),
			] );
			return null;
		}
	}

	/**
	 * Consumes ONE credit INSIDE the caller's existing DB transaction.
	 *
	 * Contract (mirrors BalanceService::debit_within_tx):
	 *   - Caller MUST have already issued START TRANSACTION on the same $wpdb.
	 *   - Does NOT call COMMIT / ROLLBACK — that is the caller's job, so the
	 *     credit decrement and the booking settlement commit (or roll back)
	 *     together (rule: balance/entitlement atomicity, spec §6).
	 *
	 * Selects the soonest-expiring, non-empty, non-expired lot FOR UPDATE
	 * (never-expires lots draw last) and decrements its count_remaining by 1,
	 * clamped at 0 so a concurrent consume can never overdraw.
	 *
	 * @return int|null The consumed lot id, or null if no valid lot exists.
	 */
	public static function consume_within_tx( int $client_id, int $class_type_id ): ?int {
		if ( $client_id <= 0 || $class_type_id <= 0 ) {
			return null;
		}

		global $wpdb;

		$lot = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, count_remaining FROM %i
				 WHERE client_id = %d
				   AND class_type_id = %d
				   AND count_remaining > 0
				   AND ( expires_at IS NULL OR expires_at > UTC_TIMESTAMP() )
				 ORDER BY ( expires_at IS NULL ), expires_at ASC, id ASC
				 LIMIT 1
				 FOR UPDATE",
				DbTables::session_credits(),
				$client_id,
				$class_type_id
			)
		);

		if ( null === $lot ) {
			return null;
		}

		$lot_id = (int) $lot->id;

		// GREATEST clamp keeps count_remaining >= 0 even under a racing
		// consume that already drew this lot to its last credit.
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i
				 SET count_remaining = GREATEST( 0, count_remaining - 1 )
				 WHERE id = %d AND count_remaining > 0",
				DbTables::session_credits(),
				$lot_id
			)
		);

		// 0 rows affected = a concurrent consume emptied the lot between our
		// locked SELECT and UPDATE (shouldn't happen under FOR UPDATE, but be
		// defensive): treat as "nothing consumed".
		if ( ! $updated ) {
			return null;
		}

		if ( false === $updated ) {
			Logger::error( 'SessionCreditService::consume_within_tx UPDATE failed', [
				'lot_id'   => $lot_id,
				'db_error' => $wpdb->last_error,
			] );
			return null;
		}

		return $lot_id;
	}

	/**
	 * Returns one credit to a specific lot (booking cancellation). No-op when
	 * the lot is already fully refunded (count_remaining == count_granted) or
	 * has since expired — expired credits are gone and are NOT resurrected by
	 * a refund (spec §6).
	 *
	 * Manages its own transaction so it is safe to call from a post-commit
	 * cancellation step OR from inside a cancellation transaction (the inner
	 * START/COMMIT nest is a no-op on MySQL — a nested START TRANSACTION
	 * implicitly commits the outer; cancel_booking calls this AFTER its own
	 * COMMIT to keep the side effect outside the booking transaction per the
	 * integration note below).
	 *
	 * @return bool True when a credit was returned; false on no-op or failure.
	 */
	public static function refund( int $session_credit_id ): bool {
		if ( $session_credit_id <= 0 ) {
			return false;
		}

		global $wpdb;

		$wpdb->query( 'START TRANSACTION' );

		try {
			$lot = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT id, count_granted, count_remaining, expires_at
					 FROM %i
					 WHERE id = %d
					 FOR UPDATE",
					DbTables::session_credits(),
					$session_credit_id
				)
			);

			if ( null === $lot ) {
				$wpdb->query( 'ROLLBACK' );
				return false;
			}

			// Already full — nothing to return.
			if ( (int) $lot->count_remaining >= (int) $lot->count_granted ) {
				$wpdb->query( 'ROLLBACK' );
				return false;
			}

			// Expiry is final: a lot expired at refund time is gone (spec §6).
			if ( null !== $lot->expires_at ) {
				$expired = (bool) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT %s <= UTC_TIMESTAMP()",
						$lot->expires_at
					)
				);
				if ( $expired ) {
					$wpdb->query( 'ROLLBACK' );
					return false;
				}
			}

			// LEAST clamp keeps count_remaining <= count_granted (no over-refund).
			$updated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i
					 SET count_remaining = LEAST( count_granted, count_remaining + 1 )
					 WHERE id = %d",
					DbTables::session_credits(),
					$session_credit_id
				)
			);

			if ( false === $updated ) {
				$wpdb->query( 'ROLLBACK' );
				Logger::error( 'SessionCreditService::refund UPDATE failed', [
					'lot_id'   => $session_credit_id,
					'db_error' => $wpdb->last_error,
				] );
				return false;
			}

			$wpdb->query( 'COMMIT' );
			return true;

		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );
			Logger::error( 'SessionCreditService::refund transaction failed', [
				'lot_id' => $session_credit_id,
				'error'  => $e->getMessage(),
			] );
			return false;
		}
	}

	/**
	 * Listener for the Courses → Booking grant event
	 * (gather_grove/courses/session_credits_granted). Wired in Plugin::register_hooks().
	 *
	 * Payload (courses-spec §3.3/§5): {
	 *   member_id, class_type_id, count, expires_at?, source_ref?
	 * }
	 *
	 * Maps member_id → client_id at this boundary (today they are the same
	 * gg_clients.id; when wp_gg_members lands, resolve via the member↔client
	 * map). Idempotent via grant()'s (source, source_ref) guard so a re-fired
	 * sync event can't double-credit. Degrades to a no-op when the payload is
	 * malformed (Courses absent ⇒ the event simply never fires — zero coupling).
	 *
	 * @param array<string,mixed> $payload Event payload.
	 */
	public static function on_credits_granted( $payload ): void {
		if ( ! is_array( $payload ) ) {
			return;
		}

		// member_id maps directly to client_id today (both gg_clients.id).
		$client_id     = isset( $payload['member_id'] ) ? (int) $payload['member_id'] : 0;
		$class_type_id = isset( $payload['class_type_id'] ) ? (int) $payload['class_type_id'] : 0;
		$count         = isset( $payload['count'] ) ? (int) $payload['count'] : 0;
		$expires_at    = isset( $payload['expires_at'] ) && '' !== $payload['expires_at']
			? (string) $payload['expires_at']
			: null;

		// source_ref keys the idempotency guard. Prefer an explicit ref;
		// fall back to the enrollment/course id when supplied under a
		// well-known key.
		$source_ref = null;
		if ( isset( $payload['source_ref'] ) && '' !== (string) $payload['source_ref'] ) {
			$source_ref = (string) $payload['source_ref'];
		} elseif ( isset( $payload['enrollment_id'] ) && (int) $payload['enrollment_id'] > 0 ) {
			$source_ref = 'enrollment:' . (int) $payload['enrollment_id'];
		} elseif ( isset( $payload['course_id'] ) && (int) $payload['course_id'] > 0 ) {
			$source_ref = 'course:' . (int) $payload['course_id'];
		}

		if ( $client_id <= 0 || $class_type_id <= 0 || $count <= 0 ) {
			Logger::warning( 'SessionCreditService::on_credits_granted ignored malformed payload', [
				'client_id'     => $client_id,
				'class_type_id' => $class_type_id,
				'count'         => $count,
			] );
			return;
		}

		self::grant(
			$client_id,
			$class_type_id,
			$count,
			self::SOURCE_COURSES_ENROLLMENT,
			$source_ref,
			$expires_at
		);
	}
}
