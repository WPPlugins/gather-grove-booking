<?php
/**
 * Promo code redemption log.
 *
 * One row per use of a code. Used to enforce per-client usage limits
 * (COUNT by promo_code_id + email).
 *
 * Every row has a status (promo holds):
 *   - `redeemed` — a real use: the money was collected. Every row written
 *     before holds existed is one (the column defaults to it).
 *   - `held`     — the code was used on something billed later (an invoiced
 *     membership, pay at the door, book now / pay later against credit).
 *     It counts toward uses_limit and per-client limits, but not as a use
 *     (uses_count, Reports) until the bill is paid.
 *   - `released` — the use was handed back (cancelled / voided before
 *     payment, or refunded). Kept for the audit trail; counts toward nothing.
 *
 * Transitions are conditional UPDATEs (WHERE status = from), so a webhook
 * redelivery or two racing paths move a row — and its code's counter —
 * exactly once.
 *
 * Emails are stored lowercased + trimmed to match the normalization
 * applied in PromoCodeService.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Models;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Utilities\DateTimeHelper;

final class PromoRedemption {

	public const STATUS_HELD     = 'held';
	public const STATUS_REDEEMED = 'redeemed';
	public const STATUS_RELEASED = 'released';

	/** Hold reasons — why the money is not in yet. */
	public const HOLD_AT_DOOR = 'at_door';  // Pay at the door / Venmo / Zelle / other (PayAtDoor::STATUS).
	public const HOLD_CREDIT  = 'credit';   // Book now, pay later: studio credit went below zero.
	public const HOLD_INVOICE = 'invoice';  // Invoiced membership (collection_method = send_invoice); invoiced added seats (rule 182).
	public const HOLD_CLAIM   = 'claim';    // A guest's free course claim waiting for its email confirmation (rule 186).

	/**
	 * Inserts a redemption row.
	 *
	 * @param array{
	 *     promo_code_id: int,
	 *     client_id?: int|null,
	 *     email?: string,
	 *     booking_id?: int|null,
	 *     client_package_id?: int|null,
	 *     enrollment_id?: int|null
	 * } $data
	 * @return int Inserted row ID (0 on failure).
	 */
	public static function create( array $data ): int {
		global $wpdb;

		$row = [
			'promo_code_id'     => (int) $data['promo_code_id'],
			'client_id'         => isset( $data['client_id'] ) && $data['client_id'] > 0 ? (int) $data['client_id'] : null,
			'email'             => strtolower( trim( (string) ( $data['email'] ?? '' ) ) ),
			'booking_id'        => isset( $data['booking_id'] ) && $data['booking_id'] > 0 ? (int) $data['booking_id'] : null,
			'client_package_id' => isset( $data['client_package_id'] ) && $data['client_package_id'] > 0 ? (int) $data['client_package_id'] : null,
			'redeemed_at'       => current_time( 'mysql', true ),
		];

		$formats = [ '%d', '%d', '%s', '%d', '%d', '%s' ];

		// A whole-course enrollment redemption (1.218.0). Added only when set,
		// so every other rail's insert is byte-for-byte what it was — and an
		// install whose column migration has not landed yet keeps recording
		// pack / booking redemptions.
		if ( isset( $data['enrollment_id'] ) && (int) $data['enrollment_id'] > 0 ) {
			$row['enrollment_id'] = (int) $data['enrollment_id'];
			$formats[]            = '%d';
		}

		// A hold (promo holds) records why the money is outstanding. A plain
		// redemption leaves status to the column default ('redeemed').
		if ( self::STATUS_HELD === ( $data['status'] ?? '' ) ) {
			$row['status']      = self::STATUS_HELD;
			$row['hold_reason'] = substr( sanitize_key( (string) ( $data['hold_reason'] ?? '' ) ), 0, 20 );
			$row['held_at']     = $row['redeemed_at'];
			array_push( $formats, '%s', '%s', '%s' );
		}

		// $wpdb->insert() treats PHP null as SQL NULL when no format coerces it.
		$wpdb->insert( DbTables::promo_redemptions(), $row, $formats );

		return (int) $wpdb->insert_id;
	}


	/**
	 * Names the buyer and what they got on a row made before either existed —
	 * a guest's free course claim is held by email alone, and the account
	 * and the course access are made when the email is confirmed.
	 */
	public static function attach( int $id, int $client_id, int $client_package_id ): bool {
		global $wpdb;

		if ( $id <= 0 ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one row by id.
		$affected = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET client_id = NULLIF( %d, 0 ), client_package_id = NULLIF( %d, 0 ) WHERE id = %d',
				DbTables::promo_redemptions(),
				max( 0, $client_id ),
				max( 0, $client_package_id ),
				$id
			)
		);
		return false !== $affected;
	}

	/**
	 * Counts a buyer's uses of a code — redeemed AND held (a code on an
	 * outstanding invoice is spoken for), never released ones.
	 *
	 * Email is normalized (lowercase + trim) to match storage. A held row's
	 * redeemed_at is the moment it was held, so a per-year limit counts it
	 * in the year it was used.
	 *
	 * A known buyer ($client_id > 0) is counted by client_id OR email
	 * (1.248.0, rule 211): by email alone the limit restarted when a member
	 * changed their address. Email still counts guest uses and rows recorded
	 * without a client; MemberEmailChanged stamps the client onto the old
	 * address's rows once.
	 *
	 * @param int    $promo_code_id
	 * @param string $email
	 * @param string $since_utc
	 * @param int    $client_id The buyer's gg_clients.id, 0 when unknown.
	 * @return int
	 */
	public static function count_by_code_and_email( int $promo_code_id, string $email, string $since_utc = '', int $client_id = 0 ): int {
		global $wpdb;

		$normalized = strtolower( trim( $email ) );
		if ( '' === $normalized && $client_id <= 0 ) {
			return 0;
		}

		if ( $client_id > 0 ) {
			// An empty email never matches by email (rows default to '').
			return (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i
					 WHERE promo_code_id = %d
					   AND ( client_id = %d OR ( email <> '' AND email = %s ) )
					   AND status <> %s
					   AND redeemed_at >= %s",
					DbTables::promo_redemptions(),
					$promo_code_id,
					$client_id,
					$normalized,
					self::STATUS_RELEASED,
					DateTimeHelper::db_lower_bound( $since_utc )
				)
			);
		}

		// $since_utc ('Y-m-d H:i:s', UTC) limits the count to redemptions on or
		// after that instant — the "per calendar year" per-client limit (1.178.0).
		// '' counts every redemption ever, as before. The bound is always a real
		// DATETIME (db_lower_bound() maps '' to the floor), never a ( %s = '' OR
		// … ) flag: MySQL 8 rejects comparing a DATETIME column with '' even
		// behind a true flag (see DatetimeBoundFlagTest, 1.158.3).
		$table = DbTables::promo_redemptions();
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				 WHERE promo_code_id = %d AND email = %s
				   AND status <> %s
				   AND redeemed_at >= %s",
				$table,
				$promo_code_id,
				$normalized,
				self::STATUS_RELEASED,
				DateTimeHelper::db_lower_bound( $since_utc )
			)
		);
	}

	/**
	 * Moves one row from one status to another — only if it is still in
	 * `$from`. Returns true for the call that moved it, false otherwise (so
	 * the caller adjusts the code's counter exactly once). `$to` is redeemed
	 * (stamps redeemed_at) or released (stamps released_at).
	 */
	public static function transition( int $id, string $from, string $to ): bool {
		global $wpdb;

		if ( $id <= 0 || $from === $to ) {
			return false;
		}

		$now = current_time( 'mysql', true );
		if ( self::STATUS_REDEEMED === $to ) {
			$affected = $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET status = %s, redeemed_at = %s WHERE id = %d AND status = %s',
					DbTables::promo_redemptions(),
					$to,
					$now,
					$id,
					$from
				)
			);
		} elseif ( self::STATUS_RELEASED === $to ) {
			$affected = $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET status = %s, released_at = %s WHERE id = %d AND status = %s',
					DbTables::promo_redemptions(),
					$to,
					$now,
					$id,
					$from
				)
			);
		} else {
			return false;
		}

		return false !== $affected && (int) $affected > 0;
	}

	/**
	 * Rows (id, promo_code_id, status) recorded against a booking that are
	 * still live — held or redeemed.
	 *
	 * @return array<int, object>
	 */
	public static function live_for_booking( int $booking_id ): array {
		return self::live_where( 'booking_id', $booking_id );
	}

	/**
	 * Live rows recorded against a client package (a membership).
	 *
	 * @return array<int, object>
	 */
	public static function live_for_package( int $client_package_id ): array {
		return self::live_where( 'client_package_id', $client_package_id );
	}

	/**
	 * Held "book now, pay later" rows whose booking was paid (in part) from
	 * this payer's studio credit and is still on the books (any status but
	 * cancelled — a late cancel keeps what it owes, rule 156).
	 *
	 * @return array<int, object>
	 */
	public static function held_credit_for_payer( int $payer_client_id ): array {
		global $wpdb;

		if ( $payer_client_id <= 0 ) {
			return [];
		}

		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT r.id, r.promo_code_id, r.status, r.booking_id
				 FROM %i r
				 INNER JOIN %i b ON b.id = r.booking_id AND b.status <> 'cancelled'
				 WHERE r.status = %s AND r.hold_reason = %s
				   AND EXISTS (
				     SELECT 1 FROM %i t
				     WHERE t.booking_id = r.booking_id AND t.type = 'balance_debit' AND t.client_id = %d
				   )
				 ORDER BY r.id ASC",
				DbTables::promo_redemptions(),
				DbTables::bookings(),
				self::STATUS_HELD,
				self::HOLD_CREDIT,
				DbTables::transactions(),
				$payer_client_id
			)
		);
	}

	/**
	 * @return array<int, object>
	 */
	private static function live_where( string $column, int $value ): array {
		global $wpdb;

		if ( $value <= 0 ) {
			return [];
		}

		if ( 'booking_id' === $column ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT id, promo_code_id, status FROM %i
					 WHERE booking_id = %d AND status IN ( %s, %s )
					 ORDER BY id ASC',
					DbTables::promo_redemptions(),
					$value,
					self::STATUS_HELD,
					self::STATUS_REDEEMED
				)
			);
		} elseif ( 'client_package_id' === $column ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT id, promo_code_id, status FROM %i
					 WHERE client_package_id = %d AND status IN ( %s, %s )
					 ORDER BY id ASC',
					DbTables::promo_redemptions(),
					$value,
					self::STATUS_HELD,
					self::STATUS_REDEEMED
				)
			);
		} else {
			return [];
		}

		return (array) $rows;
	}
}
