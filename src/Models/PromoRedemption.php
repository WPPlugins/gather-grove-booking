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
	public static function count_by_code_and_email( int $promo_code_id, string $email ): int {
		global $wpdb;

		$normalized = strtolower( trim( $email ) );
		if ( '' === $normalized ) {
			return 0;
		}

		$table = DbTables::promo_redemptions();
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				 WHERE promo_code_id = %d AND email = %s",
				$table,
				$promo_code_id,
				$normalized
			)
		);
	}
}
