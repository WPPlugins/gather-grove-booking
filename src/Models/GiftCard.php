<?php
/**
 * Gift card data access model (Gift Cards arc — Phase 0).
 *
 * Static-method wrapper around the gg_gift_cards table. Returns stdClass
 * objects — consistent with PromoCode and every other model in this plugin.
 *
 * A gift card is a stored-value voucher: a buyer pays $X, a unique `code` is
 * issued worth $X, and the holder redeems it for studio credit (rule 126
 * BalanceService). Storage is a TABLE (not a CPT) so live value-bearing codes
 * never land in wp_posts — mirrors gg_promo_codes. See docs/gift-cards-spec.md.
 *
 * The mutating-balance / redeem path lives in GiftCardService, which locks the
 * row with SELECT … FOR UPDATE inside its own transaction; this model only
 * handles plain reads + inserts + simple field updates.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Models;

use GatherGrove\Booking\Utilities\Uuid;

defined( 'ABSPATH' ) || exit;

final class GiftCard {

	/**
	 * Lifecycle statuses. A card is created `pending`, becomes `active` when
	 * payment settles, and ends `redeemed` (value claimed), `void` (admin
	 * cancelled), or `expired` (cron, if expires_at passed). Never hard-deleted
	 * (rule 11 — financial history).
	 */
	public const STATUS_PENDING  = 'pending';
	public const STATUS_ACTIVE   = 'active';
	public const STATUS_REDEEMED = 'redeemed';
	public const STATUS_VOID     = 'void';
	public const STATUS_EXPIRED  = 'expired';

	/**
	 * Finds a gift card by its code string (case-insensitive — codes are
	 * stored uppercase, callers may pass any case).
	 *
	 * @param string $code The gift card code.
	 * @return object|null stdClass row or null.
	 */
	public static function find_by_code( string $code ): ?object {
		global $wpdb;

		$table = DbTables::gift_cards();
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE code = %s",
				$table,
				self::normalize_code( $code )
			)
		);

		return $row ?: null;
	}

	/**
	 * Finds a gift card by ID.
	 *
	 * @param int $id Row ID.
	 * @return object|null stdClass row or null.
	 */
	public static function find_by_id( int $id ): ?object {
		global $wpdb;

		$table = DbTables::gift_cards();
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
	 * Resolves a public URL handle (int id or v4 uuid) to the int row id
	 * (rule 143). Returns 0 when a uuid handle doesn't match any row.
	 *
	 * @param int|string $handle Int id, numeric string, or 36-char v4 uuid.
	 */
	public static function resolve_handle( $handle ): int {
		if ( Uuid::looks_like( $handle ) ) {
			global $wpdb;

			$table = DbTables::gift_cards();
			$id    = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM %i WHERE uuid = %s LIMIT 1",
					$table,
					$handle
				)
			);

			return (int) $id;
		}

		return absint( $handle );
	}

	/**
	 * Returns all gift cards ordered by creation date descending (admin list).
	 *
	 * @return object[] Array of stdClass rows.
	 */
	public static function get_all(): array {
		global $wpdb;

		$table   = DbTables::gift_cards();
		$results = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i ORDER BY created_at DESC", $table ));

		return is_array( $results ) ? $results : [];
	}

	/**
	 * Cheap "does this studio use gift cards at all?" probe. Drives the
	 * dashboard redeem tab's visibility the same way an active-waiver check
	 * gates the waivers tab — a studio that never sold (or was gifted) a card
	 * shouldn't see a redeem field. A downgraded studio with outstanding cards
	 * still has rows, so its recipients keep the redeem surface (Own-Your-Data).
	 */
	public static function any_exist(): bool {
		global $wpdb;

		$table = DbTables::gift_cards();

		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM %i LIMIT 1", $table ));
	}

	/**
	 * Inserts a new gift card row.
	 *
	 * @param array $data Column values. Required: code, initial_value, balance.
	 *                    Optional: status, currency, purchaser_client_id,
	 *                    recipient_email, recipient_name, gift_message,
	 *                    transaction_id, is_demo, expires_at.
	 * @return int The new row ID (0 on failure).
	 */
	public static function create( array $data ): int {
		global $wpdb;

		$row = [
			'uuid'          => Uuid::generate(),
			'code'          => self::normalize_code( (string) ( $data['code'] ?? '' ) ),
			'initial_value' => round( (float) ( $data['initial_value'] ?? 0.00 ), 2 ),
			'balance'       => round( (float) ( $data['balance'] ?? ( $data['initial_value'] ?? 0.00 ) ), 2 ),
			'currency'      => (string) ( $data['currency'] ?? 'USD' ),
			'status'        => (string) ( $data['status'] ?? self::STATUS_PENDING ),
			'is_demo'       => ! empty( $data['is_demo'] ) ? 1 : 0,
		];
		$formats = [ '%s', '%s', '%f', '%f', '%s', '%s', '%d' ];

		// Nullable columns — only included when supplied so the DB DEFAULTs / NULLs apply.
		foreach (
			[
				'purchaser_client_id' => '%d',
				'recipient_client_id' => '%d',
				'recipient_email'     => '%s',
				'recipient_name'      => '%s',
				'gift_message'        => '%s',
				'transaction_id'      => '%s',
				'expires_at'          => '%s',
			] as $key => $format
		) {
			if ( array_key_exists( $key, $data ) && '' !== (string) $data[ $key ] && null !== $data[ $key ] ) {
				$row[ $key ] = '%d' === $format ? (int) $data[ $key ] : (string) $data[ $key ];
				$formats[]   = $format;
			}
		}

		$wpdb->insert( DbTables::gift_cards(), $row, $formats );

		return (int) $wpdb->insert_id;
	}

	/**
	 * Updates simple fields on a gift card. Whitelisted columns only — the
	 * balance/redeem path goes through GiftCardService (locked), never here.
	 *
	 * @param int   $id   Row ID.
	 * @param array $data Column values to update.
	 * @return bool True on success.
	 */
	public static function update( int $id, array $data ): bool {
		global $wpdb;

		$columns = [
			'status'              => '%s',
			'balance'             => '%f',
			'recipient_client_id' => '%d',
			'transaction_id'      => '%s',
			'activated_at'        => '%s',
			'redeemed_at'         => '%s',
			'expires_at'          => '%s',
		];

		$update  = [];
		$formats = [];
		foreach ( $columns as $col => $format ) {
			if ( ! array_key_exists( $col, $data ) ) {
				continue;
			}
			if ( null === $data[ $col ] ) {
				// wpdb::update() writes `col = NULL` for null values (WP 4.4+).
				$update[ $col ] = null;
			} else {
				$update[ $col ] = '%d' === $format ? (int) $data[ $col ] : ( '%f' === $format ? (float) $data[ $col ] : (string) $data[ $col ] );
			}
			$formats[] = $format;
		}

		if ( empty( $update ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		return false !== $wpdb->update( DbTables::gift_cards(), $update, [ 'id' => $id ], $formats, [ '%d' ] );
	}

	/**
	 * Normalizes a code for storage + lookup: uppercase, trimmed. Codes are
	 * generated uppercase (GiftCardService::generate_code) so this guarantees
	 * a user typing lowercase still matches.
	 */
	public static function normalize_code( string $code ): string {
		return strtoupper( trim( $code ) );
	}
}
