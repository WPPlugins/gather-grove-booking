<?php
/**
 * Studio closures and what they did — the gg_closures / gg_closure_items rows
 * (1.202.0, rule 173).
 *
 * Reads decode the JSON columns (`scope`, `excluded_sessions`, `counts`), so a
 * caller never json_decode()s a closure itself.
 *
 * @package GatherGrove\Booking\Models
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Models;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Services\ClosureWindow;
use GatherGrove\Booking\Utilities\Uuid;

final class Closure {

	public const STATUS_DRAFT     = 'draft';
	public const STATUS_PREVIEWED = 'previewed';
	public const STATUS_RUNNING   = 'running';
	public const STATUS_NOTIFYING = 'notifying';
	public const STATUS_DONE      = 'done';
	public const STATUS_FAILED    = 'failed';
	public const STATUS_LIFTED    = 'lifted';

	/** A closure that has cancelled (or is cancelling) sessions. */
	public const CONFIRMED_STATUSES = [ self::STATUS_RUNNING, self::STATUS_NOTIFYING, self::STATUS_DONE, self::STATUS_FAILED ];

	public const ITEM_PENDING = 'pending';
	public const ITEM_RUNNING = 'running';
	public const ITEM_DONE    = 'done';
	public const ITEM_FAILED  = 'failed';
	/** A session this closure cancelled and later put back on (1.211.0). Not counted in progress. */
	public const ITEM_REOPENED = 'reopened';

	public const ACTION_CANCEL_SESSION = 'cancel_session';
	public const ACTION_BOOKING        = 'booking_retired';
	public const ACTION_COURSE_DATE    = 'course_date_dropped';

	/** One closure, decoded, or null. */
	public static function find( int $id ): ?object {
		global $wpdb;

		if ( $id <= 0 ) {
			return null;
		}

		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', DbTables::closures(), $id ) );

		return $row ? self::decode( $row ) : null;
	}

	/**
	 * Newest first.
	 *
	 * @return list<object>
	 */
	public static function list( int $limit = 50, int $offset = 0 ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i ORDER BY start_local DESC, id DESC LIMIT %d OFFSET %d',
				DbTables::closures(),
				max( 1, $limit ),
				max( 0, $offset )
			)
		);

		return array_map( [ self::class, 'decode' ], (array) $rows );
	}

	public static function count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', DbTables::closures() ) );
	}

	/**
	 * Confirmed closures whose window ends after $from_utc and starts before
	 * $to_utc (UTC, read in the closure's own timezone).
	 *
	 * @return list<object>
	 */
	public static function confirmed_between( string $from_utc, string $to_utc ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i
				 WHERE status IN ( 'running', 'notifying', 'done', 'failed' )
				   AND end_utc > %s
				   AND start_utc < %s
				 ORDER BY start_utc ASC, id ASC",
				DbTables::closures(),
				$from_utc,
				$to_utc
			)
		);

		return array_map( [ self::class, 'decode' ], (array) $rows );
	}

	/**
	 * Inserts a draft.
	 *
	 * @param array<string, mixed> $data title, reason, internal_note, start_local, end_local,
	 *                                   timezone, all_day, scope (array), block_appointments,
	 *                                   refund_override, created_by.
	 */
	public static function create( array $data ): int {
		global $wpdb;

		$row = self::columns( $data );
		$row['uuid']       = Uuid::generate();
		$row['status']     = self::STATUS_DRAFT;
		$row['created_by'] = (int) ( $data['created_by'] ?? get_current_user_id() );
		$row['created_at'] = gmdate( 'Y-m-d H:i:s' );
		$row['updated_at'] = $row['created_at'];

		$ok = $wpdb->insert( DbTables::closures(), $row );

		return false === $ok ? 0 : (int) $wpdb->insert_id;
	}

	/**
	 * Updates the editable fields of a closure (draft / previewed only is the
	 * caller's check).
	 *
	 * @param array<string, mixed> $data Same keys as create().
	 */
	public static function update_details( int $id, array $data ): bool {
		global $wpdb;
		return false !== $wpdb->update( DbTables::closures(), self::columns( $data ) + [ 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'id' => $id ] );
	}

	/**
	 * Raw column update (status, counts, timestamps).
	 *
	 * @param array<string, mixed> $fields Column => value; arrays are JSON-encoded.
	 */
	public static function set( int $id, array $fields ): bool {
		global $wpdb;

		foreach ( $fields as $key => $value ) {
			if ( is_array( $value ) ) {
				$fields[ $key ] = (string) wp_json_encode( $value );
			}
		}
		// UTC, not the DB server's clock: the stall check compares it to time().
		$fields['updated_at'] = $fields['updated_at'] ?? gmdate( 'Y-m-d H:i:s' );

		return false !== $wpdb->update( DbTables::closures(), $fields, [ 'id' => $id ] );
	}

	/**
	 * Flips the status only when it is currently one of $from — so two
	 * requests racing (a double-click, two batch workers) cannot both win.
	 *
	 * @param list<string> $from
	 */
	public static function transition( int $id, array $from, string $to ): bool {
		global $wpdb;

		foreach ( $from as $status ) {
			$changed = $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET status = %s, updated_at = UTC_TIMESTAMP() WHERE id = %d AND status = %s',
					DbTables::closures(),
					$to,
					$id,
					(string) $status
				)
			);
			if ( 1 === (int) $changed ) {
				return true;
			}
		}

		return false;
	}

	/** Decodes the JSON columns and casts the flags. */
	public static function decode( object $row ): object {
		$row->id                 = (int) $row->id;
		$row->all_day            = 1 === (int) ( $row->all_day ?? 1 );
		$row->block_appointments = 1 === (int) ( $row->block_appointments ?? 0 );
		$row->scope              = ClosureWindow::sanitize_scope( (string) ( $row->scope ?? '' ) );
		$excluded                = json_decode( (string) ( $row->excluded_sessions ?? '' ), true );
		$row->excluded_sessions  = is_array( $excluded ) ? array_values( array_map( 'intval', $excluded ) ) : [];
		$counts                  = json_decode( (string) ( $row->counts ?? '' ), true );
		$row->counts             = is_array( $counts ) ? $counts : [];
		$row->refund_override    = 'credit' === ( $row->refund_override ?? '' ) ? 'credit' : 'card';
		$row->timezone           = (string) ( $row->timezone ?? '' );
		$row->title              = (string) ( $row->title ?? '' );
		$row->reason             = (string) ( $row->reason ?? '' );
		$row->internal_note      = (string) ( $row->internal_note ?? '' );

		return $row;
	}

	// ── Items ──────────────────────────────────────────────────────────────

	/**
	 * Records the sessions a confirmed closure takes out, as pending session
	 * rows. INSERT IGNORE on the (closure, session, booking) key: confirming
	 * twice, or re-confirming after a retry, adds nothing. A row this closure
	 * reopened earlier (its dates were changed, then changed back) is revived
	 * as pending instead — the key would otherwise swallow it.
	 *
	 * @param list<int> $session_ids
	 *
	 * @return int Rows added.
	 */
	public static function add_session_items( int $closure_id, array $session_ids ): int {
		global $wpdb;

		$added = 0;
		foreach ( array_unique( array_map( 'intval', $session_ids ) ) as $session_id ) {
			if ( $session_id <= 0 ) {
				continue;
			}
			$revived = (int) $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET status = 'pending', outcome = NULL, error = '', notified_at = NULL, updated_at = UTC_TIMESTAMP()
					 WHERE closure_id = %d AND session_id = %d AND booking_id = 0 AND status = %s",
					DbTables::closure_items(),
					$closure_id,
					$session_id,
					self::ITEM_REOPENED
				)
			);
			if ( $revived > 0 ) {
				$added += $revived;
				continue;
			}
			$added += (int) $wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO %i ( closure_id, session_id, booking_id, action, status, created_at )
					 VALUES ( %d, %d, 0, %s, 'pending', UTC_TIMESTAMP() )",
					DbTables::closure_items(),
					$closure_id,
					$session_id,
					self::ACTION_CANCEL_SESSION
				)
			);
		}
		return $added;
	}

	/**
	 * Records one booking a closure's cancel retired (idempotent).
	 *
	 * @param array<string, mixed> $outcome
	 */
	public static function add_booking_item( int $closure_id, int $session_id, int $booking_id, string $action, array $outcome ): void {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO %i ( closure_id, session_id, booking_id, action, outcome, status, created_at )
				 VALUES ( %d, %d, %d, %s, %s, 'done', UTC_TIMESTAMP() )",
				DbTables::closure_items(),
				$closure_id,
				$session_id,
				$booking_id,
				$action,
				(string) wp_json_encode( $outcome )
			)
		);
	}

	/**
	 * Session rows in a status, oldest first.
	 *
	 * @return list<object>
	 */
	public static function session_items( int $closure_id, string $status = '', int $limit = 0 ): array {
		global $wpdb;

		if ( '' !== $status ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE closure_id = %d AND booking_id = 0 AND status = %s ORDER BY id ASC LIMIT %d',
					DbTables::closure_items(),
					$closure_id,
					$status,
					$limit > 0 ? $limit : 100000
				)
			);
		} else {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE closure_id = %d AND booking_id = 0 ORDER BY id ASC',
					DbTables::closure_items(),
					$closure_id
				)
			);
		}

		return array_map( [ self::class, 'decode_item' ], (array) $rows );
	}

	/**
	 * Booking rows (every status), oldest first.
	 *
	 * @return list<object>
	 */
	public static function booking_items( int $closure_id ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE closure_id = %d AND booking_id > 0 ORDER BY id ASC',
				DbTables::closure_items(),
				$closure_id
			)
		);

		return array_map( [ self::class, 'decode_item' ], (array) $rows );
	}

	/**
	 * Session-row counts by status.
	 *
	 * @return array{pending:int, done:int, failed:int, total:int}
	 */
	public static function progress( int $closure_id ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT status, COUNT(*) AS n FROM %i WHERE closure_id = %d AND booking_id = 0 GROUP BY status',
				DbTables::closure_items(),
				$closure_id
			)
		);

		$out = [ 'pending' => 0, 'done' => 0, 'failed' => 0, 'total' => 0 ];
		foreach ( (array) $rows as $row ) {
			$status = (string) $row->status;
			if ( self::ITEM_REOPENED === $status ) {
				continue; // Back on the schedule: not part of this run.
			}
			if ( self::ITEM_RUNNING === $status ) {
				$status = self::ITEM_PENDING; // Claimed by a batch, not finished yet.
			}
			if ( isset( $out[ $status ] ) ) {
				$out[ $status ] += (int) $row->n;
			}
			$out['total'] += (int) $row->n;
		}
		return $out;
	}

	/**
	 * Marks a session row finished.
	 *
	 * @param array<string, mixed> $outcome
	 */
	public static function finish_item( int $item_id, string $status, array $outcome, string $error = '' ): void {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET status = %s, outcome = %s, error = %s, updated_at = UTC_TIMESTAMP() WHERE id = %d',
				DbTables::closure_items(),
				$status,
				(string) wp_json_encode( $outcome ),
				$error,
				$item_id
			)
		);
	}

	/**
	 * Claims a pending session row for this batch (pending → running). Only
	 * one of two overlapping batches wins a row.
	 */
	public static function claim_item( int $item_id ): bool {
		global $wpdb;

		$claimed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = 'running', attempts = attempts + 1, updated_at = UTC_TIMESTAMP() WHERE id = %d AND status = 'pending'",
				DbTables::closure_items(),
				$item_id
			)
		);
		return 1 === (int) $claimed;
	}

	/**
	 * Rows claimed more than $minutes ago whose batch never finished them go
	 * back to pending. @return int Rows released.
	 */
	public static function release_stale_claims( int $closure_id, int $minutes ): int {
		global $wpdb;

		return (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = 'pending', updated_at = UTC_TIMESTAMP()
				 WHERE closure_id = %d AND booking_id = 0 AND status = 'running' AND updated_at < %s",
				DbTables::closure_items(),
				$closure_id,
				gmdate( 'Y-m-d H:i:s', time() - max( 1, $minutes ) * MINUTE_IN_SECONDS )
			)
		);
	}

	/**
	 * Marks a done session row reopened, keeping what the cancel did (the
	 * money moved and stays moved) and noting when and why it came back.
	 *
	 * @param array<string, mixed> $reopened at, by, restored course booking ids.
	 */
	public static function mark_reopened( int $item_id, array $reopened ): bool {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT outcome FROM %i WHERE id = %d', DbTables::closure_items(), $item_id ) );
		if ( ! $row ) {
			return false;
		}
		$outcome             = json_decode( (string) ( $row->outcome ?? '' ), true );
		$outcome             = is_array( $outcome ) ? $outcome : [];
		$outcome['reopened'] = $reopened;

		return 1 === (int) $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET status = %s, outcome = %s, updated_at = UTC_TIMESTAMP() WHERE id = %d AND status = %s',
				DbTables::closure_items(),
				self::ITEM_REOPENED,
				(string) wp_json_encode( $outcome ),
				$item_id,
				self::ITEM_DONE
			)
		);
	}

	/** Failed session rows back to pending (a Retry). @return int Rows re-queued. */
	public static function requeue_failed( int $closure_id ): int {
		global $wpdb;

		return (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = 'pending', error = '', updated_at = UTC_TIMESTAMP()
				 WHERE closure_id = %d AND booking_id = 0 AND status = 'failed'",
				DbTables::closure_items(),
				$closure_id
			)
		);
	}

	/**
	 * Stamps rows as covered by the closing messages.
	 *
	 * @param list<int> $item_ids
	 */
	public static function mark_notified( array $item_ids ): void {
		global $wpdb;

		foreach ( array_unique( array_map( 'intval', $item_ids ) ) as $item_id ) {
			if ( $item_id > 0 ) {
				$wpdb->query(
					$wpdb->prepare(
						'UPDATE %i SET notified_at = UTC_TIMESTAMP() WHERE id = %d AND notified_at IS NULL',
						DbTables::closure_items(),
						$item_id
					)
				);
			}
		}
	}

	/** Decodes an item's outcome JSON. */
	public static function decode_item( object $row ): object {
		$row->id         = (int) $row->id;
		$row->closure_id = (int) $row->closure_id;
		$row->session_id = (int) $row->session_id;
		$row->booking_id = (int) $row->booking_id;
		$outcome         = json_decode( (string) ( $row->outcome ?? '' ), true );
		$row->outcome    = is_array( $outcome ) ? $outcome : [];

		return $row;
	}

	/**
	 * The writable columns from a details array.
	 *
	 * @param array<string, mixed> $data
	 *
	 * @return array<string, mixed>
	 */
	private static function columns( array $data ): array {
		$timezone = (string) ( $data['timezone'] ?? '' );
		$start    = (string) ( $data['start_local'] ?? '' );
		$end      = (string) ( $data['end_local'] ?? '' );

		return [
			'title'              => mb_substr( sanitize_text_field( (string) ( $data['title'] ?? '' ) ), 0, 200 ),
			'reason'             => sanitize_textarea_field( (string) ( $data['reason'] ?? '' ) ),
			'internal_note'      => sanitize_textarea_field( (string) ( $data['internal_note'] ?? '' ) ),
			'start_local'        => $start,
			'end_local'          => $end,
			'timezone'           => $timezone,
			'all_day'            => ! empty( $data['all_day'] ) ? 1 : 0,
			'start_utc'          => ClosureWindow::local_to_utc( $start, $timezone ),
			'end_utc'            => ClosureWindow::local_to_utc( $end, $timezone ),
			'scope'              => (string) wp_json_encode( ClosureWindow::sanitize_scope( $data['scope'] ?? [] ) ),
			'block_appointments' => ! empty( $data['block_appointments'] ) ? 1 : 0,
			'refund_override'    => 'credit' === ( $data['refund_override'] ?? '' ) ? 'credit' : 'card',
		];
	}
}
