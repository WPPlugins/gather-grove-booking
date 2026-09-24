<?php
/**
 * Promo code redemption log.
 *
 * One row per successful promo redemption. Used to enforce per-client
 * usage limits (COUNT by promo_code_id + email).
 *
 * Emails are stored lowercased + trimmed to match the normalization
 * applied in PromoCodeService.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Models;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Utilities\DateTimeHelper;

final class PromoRedemption {

	/**
	 * Inserts a redemption row.
	 *
	 * @param array{
	 *     promo_code_id: int,
	 *     client_id?: int|null,
	 *     email?: string,
	 *     booking_id?: int|null,
	 *     client_package_id?: int|null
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

		// $wpdb->insert() treats PHP null as SQL NULL when no format coerces it.
		$wpdb->insert( DbTables::promo_redemptions(), $row, $formats );

		return (int) $wpdb->insert_id;
	}

	/**
	 * Counts redemptions for a promo code by email.
	 *
	 * Email is normalized (lowercase + trim) to match storage.
	 *
	 * @param int    $promo_code_id
	 * @param string $email
	 * @return int
	 */
	public static function count_by_code_and_email( int $promo_code_id, string $email, string $since_utc = '' ): int {
		global $wpdb;

		$normalized = strtolower( trim( $email ) );
		if ( '' === $normalized ) {
			return 0;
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
				   AND redeemed_at >= %s",
				$table,
				$promo_code_id,
				$normalized,
				DateTimeHelper::db_lower_bound( $since_utc )
			)
		);
	}

	/**
	 * Deletes every redemption recorded against a booking and returns the
	 * promo_code_id of each deleted row (so the caller can hand the uses
	 * back). Empty array when the booking carried no redemption.
	 *
	 * @param int $booking_id
	 * @return int[]
	 */
	public static function delete_by_booking( int $booking_id ): array {
		global $wpdb;

		if ( $booking_id <= 0 ) {
			return [];
		}

		$table     = DbTables::promo_redemptions();
		$promo_ids = array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare( "SELECT promo_code_id FROM %i WHERE booking_id = %d", $table, $booking_id )
			)
		);

		if ( empty( $promo_ids ) ) {
			return [];
		}

		$wpdb->delete( $table, [ 'booking_id' => $booking_id ], [ '%d' ] );

		return $promo_ids;
	}
}
