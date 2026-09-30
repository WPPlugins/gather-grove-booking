<?php
/**
 * Data-access model for the gg_automations scheduler table.
 *
 * No business logic lives here — that belongs in AutomationScheduler /
 * AutomationDispatcher. All queries use $wpdb->prepare(). Idempotency
 * via UNIQUE KEY on idempotency_key — duplicate inserts return 0.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Models;

defined( 'ABSPATH' ) || exit;

final class Automation {

	/**
	 * Status values written to the row.
	 */
	public const STATUS_PENDING   = 'pending';
	public const STATUS_SENT      = 'sent';
	public const STATUS_CANCELLED = 'cancelled';
	public const STATUS_SKIPPED   = 'skipped';
	public const STATUS_FAILED    = 'failed';
	/**
	 * Transient status held while a dispatcher tick is sending the row. A
	 * second overlapping tick cannot claim it, and a claim that never
	 * resolved (fatal mid-send) is released back to pending by
	 * release_stale_claims() so it retries instead of leaking.
	 */
	public const STATUS_PROCESSING = 'processing';

	/**
	 * Inserts a new automation row. Returns the inserted ID, or 0 if the
	 * idempotency_key already exists (duplicate skipped) or the insert failed.
	 *
	 * @param array{
	 *   automation_type: string,
	 *   client_id?: int|null,
	 *   related_id?: int|null,
	 *   related_type?: string|null,
	 *   scheduled_for: string,
	 *   idempotency_key: string,
	 *   payload?: array<string, mixed>|null,
	 * } $args
	 */
	public static function insert( array $args ): int {
		global $wpdb;

		$type = trim( (string) ( $args['automation_type'] ?? '' ) );
		$key  = trim( (string) ( $args['idempotency_key'] ?? '' ) );
		$when = trim( (string) ( $args['scheduled_for'] ?? '' ) );

		if ( '' === $type || '' === $key || '' === $when ) {
			return 0;
		}

		$data    = [
			'automation_type' => $type,
			'scheduled_for'   => $when,
			'status'          => self::STATUS_PENDING,
			'idempotency_key' => $key,
		];
		$formats = [ '%s', '%s', '%s', '%s' ];

		if ( isset( $args['client_id'] ) && null !== $args['client_id'] ) {
			$data['client_id'] = (int) $args['client_id'];
			$formats[]         = '%d';
		}
		if ( isset( $args['related_id'] ) && null !== $args['related_id'] ) {
			$data['related_id'] = (int) $args['related_id'];
			$formats[]          = '%d';
		}
		if ( isset( $args['related_type'] ) && null !== $args['related_type'] ) {
			$data['related_type'] = (string) $args['related_type'];
			$formats[]            = '%s';
		}
		if ( isset( $args['payload'] ) && null !== $args['payload'] ) {
			$data['payload'] = (string) wp_json_encode( $args['payload'] );
			$formats[]       = '%s';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$ok = $wpdb->insert( DbTables::automations(), $data, $formats );

		if ( false === $ok || 0 === $ok ) {
			return 0;
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Returns a row by primary key, or null if not found.
	 */
	public static function find( int $id ): ?object {
		global $wpdb;

		if ( $id <= 0 ) {
			return null;
		}

		$table = DbTables::automations();
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE id = %d",
				$table,
				$id
			)
		);

		return $row ?: null;
	}

	/**
	 * Returns the row matching an idempotency key, or null.
	 */
	/**
	 * Insert that yields to an existing row with the same idempotency_key.
	 *
	 * ONE statement — `INSERT IGNORE` against the UNIQUE KEY — where the
	 * scheduler used to SELECT the key and then INSERT (two statements per
	 * scheduled row across all six daily sweeps and every listener, plus a
	 * check-then-act gap two listeners could both fall through). A row with
	 * the key in ANY status wins: something that already went out, or was
	 * cancelled deliberately, is never re-scheduled.
	 *
	 * Nullable columns are bound through a `( %d = 1 )` presence flag so the
	 * statement stays one literal with every value bound (1.157.0) while
	 * still writing SQL NULL — the same stored shape insert() produces when
	 * it omits the column.
	 *
	 * @param array<string, mixed> $args Same shape as insert().
	 * @return int New row ID, or 0 when a row with that key already existed
	 *             (or the row could not be written).
	 */
	public static function insert_if_absent( array $args ): int {
		global $wpdb;

		$type = trim( (string) ( $args['automation_type'] ?? '' ) );
		$key  = trim( (string) ( $args['idempotency_key'] ?? '' ) );
		$when = trim( (string) ( $args['scheduled_for'] ?? '' ) );

		if ( '' === $type || '' === $key || '' === $when ) {
			return 0;
		}

		$has_client  = isset( $args['client_id'] ) && null !== $args['client_id'];
		$has_related = isset( $args['related_id'] ) && null !== $args['related_id'];
		$has_rtype   = isset( $args['related_type'] ) && null !== $args['related_type'];
		$has_payload = isset( $args['payload'] ) && null !== $args['payload'];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$result = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO %i
				 ( automation_type, client_id, related_id, related_type, scheduled_for, status, idempotency_key, payload )
				 VALUES (
					%s,
					IF( %d = 1, %d, NULL ),
					IF( %d = 1, %d, NULL ),
					IF( %d = 1, %s, NULL ),
					%s,
					%s,
					%s,
					IF( %d = 1, %s, NULL )
				 )",
				DbTables::automations(),
				$type,
				(int) $has_client,
				$has_client ? (int) $args['client_id'] : 0,
				(int) $has_related,
				$has_related ? (int) $args['related_id'] : 0,
				(int) $has_rtype,
				$has_rtype ? (string) $args['related_type'] : '',
				$when,
				self::STATUS_PENDING,
				$key,
				(int) $has_payload,
				$has_payload ? (string) wp_json_encode( $args['payload'] ) : ''
			)
		);

		if ( false === $result || (int) $wpdb->rows_affected < 1 ) {
			return 0;
		}

		return (int) $wpdb->insert_id;
	}

	public static function find_by_idempotency_key( string $key ): ?object {
		global $wpdb;

		if ( '' === $key ) {
			return null;
		}

		$table = DbTables::automations();
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE idempotency_key = %s",
				$table,
				$key
			)
		);

		return $row ?: null;
	}

	/**
	 * Returns up to $limit pending rows whose scheduled_for is now-or-earlier,
	 * ordered by scheduled_for ascending.
	 *
	 * @return object[]
	 */
	public static function find_due( int $limit = 50 ): array {
		global $wpdb;

		$limit = max( 1, min( 500, $limit ) );

		$table = DbTables::automations();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT *
				 FROM %i
				 WHERE status = %s
				   AND scheduled_for <= UTC_TIMESTAMP()
				 ORDER BY scheduled_for ASC
				 LIMIT %d",
				$table,
				self::STATUS_PENDING,
				$limit
			)
		);

		return is_array( $rows ) ? $rows : [];
	}

	/**
	 * Claims a due row for this dispatcher tick: pending → processing, guarded
	 * on the status so two overlapping cron runs cannot both take it. Returns
	 * true only when THIS call flipped the row — the loser sees 0 rows and
	 * must skip. Check-then-act on the SELECT alone is exactly the race.
	 */
	public static function claim( int $id ): bool {
		global $wpdb;

		if ( $id <= 0 ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$affected = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i
				 SET status = %s
				 WHERE id = %d
				   AND status = %s",
				DbTables::automations(),
				self::STATUS_PROCESSING,
				$id,
				self::STATUS_PENDING
			)
		);

		return 1 === (int) $affected;
	}

	/**
	 * Returns rows stuck in 'processing' longer than $minutes to 'pending'.
	 * A claim only outlives its tick when the sending request died, so a
	 * stale lock is a crashed send, not a slow one. updated_at is stamped by
	 * MySQL in its own session zone, hence NOW() rather than UTC_TIMESTAMP().
	 */
	public static function release_stale_claims( int $minutes = 15 ): int {
		global $wpdb;

		$minutes = max( 1, $minutes );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$affected = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i
				 SET status = %s
				 WHERE status = %s
				   AND updated_at < DATE_SUB( NOW(), INTERVAL %d MINUTE )",
				DbTables::automations(),
				self::STATUS_PENDING,
				self::STATUS_PROCESSING,
				$minutes
			)
		);

		return (int) $affected;
	}

	/**
	 * Marks a row as sent. Stores sent_at = UTC now.
	 */
	public static function mark_sent( int $id ): bool {
		return self::update_status( $id, self::STATUS_SENT, [
			'sent_at' => gmdate( 'Y-m-d H:i:s' ),
		] );
	}

	/**
	 * Marks a row as skipped (suppressed by guard chain).
	 */
	public static function mark_skipped( int $id, string $reason = '' ): bool {
		$extra = [];
		if ( '' !== $reason ) {
			$extra['last_error'] = $reason;
		}
		return self::update_status( $id, self::STATUS_SKIPPED, $extra );
	}

	/**
	 * Puts a claimed row back in the queue for later without counting an
	 * attempt (1.206.0 — the suite frequency limit, rule 176). The caller
	 * supplies the payload so the row's original due time rides along.
	 */
	public static function defer( int $id, string $scheduled_for, string $payload, string $reason = '' ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$ok = $wpdb->update(
			DbTables::automations(),
			[
				'status'        => self::STATUS_PENDING,
				'scheduled_for' => $scheduled_for,
				'payload'       => $payload,
				'last_error'    => $reason,
			],
			[ 'id' => $id ],
			[ '%s', '%s', '%s', '%s' ],
			[ '%d' ]
		);

		return false !== $ok;
	}

	/**
	 * Marks a row as failed and increments the attempt counter. After 3
	 * attempts the row is moved to 'failed' permanently; before that it
	 * stays 'pending' so the dispatcher retries on the next run.
	 */
	public static function record_attempt( int $id, string $error ): bool {
		global $wpdb;

		$row = self::find( $id );
		if ( null === $row ) {
			return false;
		}

		$attempts = ( (int) $row->attempts ) + 1;
		$status   = $attempts >= 3 ? self::STATUS_FAILED : self::STATUS_PENDING;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$ok = $wpdb->update(
			DbTables::automations(),
			[
				'status'     => $status,
				'attempts'   => $attempts,
				'last_error' => $error,
			],
			[ 'id' => $id ],
			[ '%s', '%d', '%s' ],
			[ '%d' ]
		);

		return false !== $ok;
	}

	/**
	 * Cancels every pending row matching the supplied filters.
	 *
	 * Filter keys: automation_type, client_id, related_id, related_type.
	 * Any combination is supported. Returns the number of rows cancelled.
	 */
	public static function cancel_pending( array $where ): int {
		global $wpdb;

		// Each optional filter is a fixed clause that switches itself off when
		// its value is empty ('' for the string columns, 0 for the id columns),
		// so the statement is one literal and every value rides a placeholder.
		$automation_type = isset( $where['automation_type'] ) ? (string) $where['automation_type'] : '';
		$related_type    = isset( $where['related_type'] ) ? (string) $where['related_type'] : '';
		$client_id       = isset( $where['client_id'] ) ? (int) $where['client_id'] : 0;
		$related_id      = isset( $where['related_id'] ) ? (int) $where['related_id'] : 0;

		$table = DbTables::automations();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery -- $table is a constant-backed identifier.
		$affected = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i
				 SET status = %s
				 WHERE status = %s
				   AND ( %s = '' OR automation_type = %s )
				   AND ( %s = '' OR related_type = %s )
				   AND ( %d = 0 OR client_id = %d )
				   AND ( %d = 0 OR related_id = %d )",
				$table,
				self::STATUS_CANCELLED,
				self::STATUS_PENDING,
				$automation_type,
				$automation_type,
				$related_type,
				$related_type,
				$client_id,
				$client_id,
				$related_id,
				$related_id
			)
		);

		return (int) $affected;
	}

	/**
	 * Cancels every pending row that only makes sense while this session is
	 * still happening: the session-bound alerts (roster, full, under-enrolled)
	 * and the booking-bound sends for every booking on it (prep, changed,
	 * substitute, follow-up). Called from the session-cancelled action.
	 * Returns rows affected.
	 */
	public static function cancel_pending_for_session( int $session_id ): int {
		global $wpdb;

		if ( $session_id <= 0 ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$affected = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i
				 SET status = %s
				 WHERE status = %s
				   AND (
				         ( related_type = 'session'
				           AND related_id = %d
				           AND automation_type IN ( %s, %s, %s ) )
				      OR ( related_type = 'booking'
				           AND automation_type IN ( %s, %s, %s, %s )
				           AND related_id IN ( SELECT id FROM %i WHERE session_id = %d ) )
				   )",
				DbTables::automations(),
				self::STATUS_CANCELLED,
				self::STATUS_PENDING,
				$session_id,
				'pre_class_roster',
				'class_full_alert',
				'class_under_enrolled_alert',
				'pre_class_prep',
				'session_changed',
				'substitute_assigned_client',
				'post_class_followup',
				DbTables::bookings(),
				$session_id
			)
		);

		return (int) $affected;
	}

	/**
	 * Moves the pending pre-class rows for a session by $delta_seconds when
	 * the session itself moves: the instructor roster (session-bound) and
	 * every attendee's prep email (booking-bound). Shifting by the delta keeps
	 * whatever per-class delay each row was scheduled with. Returns rows
	 * affected; a zero delta is a no-op.
	 */
	public static function shift_pending_for_session( int $session_id, int $delta_seconds ): int {
		global $wpdb;

		if ( $session_id <= 0 || 0 === $delta_seconds ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$affected = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i
				 SET scheduled_for = DATE_ADD( scheduled_for, INTERVAL %d SECOND )
				 WHERE status = %s
				   AND (
				         ( related_type = 'session'
				           AND related_id = %d
				           AND automation_type = %s )
				      OR ( related_type = 'booking'
				           AND automation_type = %s
				           AND related_id IN ( SELECT id FROM %i WHERE session_id = %d ) )
				   )",
				DbTables::automations(),
				$delta_seconds,
				self::STATUS_PENDING,
				$session_id,
				'pre_class_roster',
				'pre_class_prep',
				DbTables::bookings(),
				$session_id
			)
		);

		return (int) $affected;
	}

	/**
	 * Reschedules a pending row to a new datetime. No-op when the row is
	 * not pending.
	 */
	public static function reschedule( int $id, string $new_scheduled_for ): bool {
		global $wpdb;

		if ( $id <= 0 || '' === $new_scheduled_for ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$ok = $wpdb->update(
			DbTables::automations(),
			[ 'scheduled_for' => $new_scheduled_for ],
			[ 'id' => $id, 'status' => self::STATUS_PENDING ],
			[ '%s' ],
			[ '%d', '%s' ]
		);

		return (bool) $ok;
	}

	/**
	 * @param array<string, scalar> $extra Additional columns to set alongside status.
	 */
	private static function update_status( int $id, string $status, array $extra = [] ): bool {
		global $wpdb;

		if ( $id <= 0 ) {
			return false;
		}

		$data    = array_merge( [ 'status' => $status ], $extra );
		$formats = array_fill( 0, count( $data ), '%s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$ok = $wpdb->update(
			DbTables::automations(),
			$data,
			[ 'id' => $id ],
			$formats,
			[ '%d' ]
		);

		return false !== $ok;
	}
}
