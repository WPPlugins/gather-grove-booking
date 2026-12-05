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
	 * Finds a gift card by its code string. Forgiving by design (gift cards
	 * are typed off paper and phone screens): case, whitespace and dashes are
	 * all ignored, so "gg abcd efgh jkmn" finds GG-ABCD-EFGH-JKMN. The exact
	 * match runs first (the indexed path); the dash-insensitive fallback only
	 * runs when it misses.
	 *
	 * @param string $code The gift card code.
	 * @return object|null stdClass row or null.
	 */
	public static function find_by_code( string $code ): ?object {
		global $wpdb;

		$normalized = self::normalize_code( $code );
		if ( '' === $normalized ) {
			return null;
		}

		$table = DbTables::gift_cards();
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE code = %s",
				$table,
				$normalized
			)
		);

		if ( ! $row ) {
			$compact = str_replace( '-', '', $normalized );
			if ( '' !== $compact ) {
				$row = $wpdb->get_row(
					$wpdb->prepare(
						"SELECT * FROM %i WHERE REPLACE( code, '-', '' ) = %s LIMIT 1",
						$table,
						$compact
					)
				);
			}
		}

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
	 * Front-desk search (1.182.0): matches the code (ignoring dashes, spaces
	 * and case), the recipient's name or email, or the purchaser's name or
	 * email. Newest first. An empty term returns every card.
	 *
	 * @return object[]
	 */
	public static function search( string $term ): array {
		global $wpdb;

		$term = trim( $term );
		if ( '' === $term ) {
			return self::get_all();
		}

		$like      = '%' . $wpdb->esc_like( $term ) . '%';
		$code_like = '%' . $wpdb->esc_like( str_replace( '-', '', self::normalize_code( $term ) ) ) . '%';

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT g.* FROM %i g
				 LEFT JOIN %i c ON c.id = g.purchaser_client_id
				 WHERE REPLACE( g.code, '-', '' ) LIKE %s
				    OR g.recipient_name LIKE %s
				    OR g.recipient_email LIKE %s
				    OR c.name LIKE %s
				    OR c.email LIKE %s
				 ORDER BY g.created_at DESC",
				DbTables::gift_cards(),
				DbTables::clients(),
				$code_like,
				$like,
				$like,
				$like,
				$like
			)
		);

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
	 *                    transaction_id, is_demo, expires_at, package_id
	 *                    (a course gift, rule 253), deliver_at.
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
				'package_id'          => '%d',
				'deliver_at'          => '%s',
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
			'promo_code_id'       => '%d',
			'delivered_at'        => '%s',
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
	 * Whether a card is a COURSE GIFT (rule 253): tied to one package, it
	 * unlocks that course through its linked promo code and is never studio
	 * credit. Every stored-value path (redeem, credit, the code box's gift
	 * branch) asks this first.
	 */
	public static function is_course_gift( ?object $card ): bool {
		return null !== $card && (int) ( $card->package_id ?? 0 ) > 0;
	}

	/**
	 * The card a typed code names, when it is a stored-value card (not a
	 * course gift). The code box's "this is a gift card, add it to your
	 * credit" branches use this, so a course gift's code falls through to
	 * the promo code it really is.
	 */
	public static function find_stored_value_by_code( string $code ): ?object {
		$card = self::find_by_code( $code );
		return self::is_course_gift( $card ) ? null : $card;
	}

	/**
	 * Normalizes a code for storage + lookup: uppercase, all whitespace
	 * removed. Codes are generated uppercase (GiftCardService::generate_code)
	 * so this guarantees a user typing lowercase, or copying "GG-ABCD - EFGH"
	 * with stray spaces, still matches. Dashes are kept here (they are part of
	 * the stored code); find_by_code() handles a dash-less entry.
	 */
	public static function normalize_code( string $code ): string {
		return strtoupper( (string) preg_replace( '/\s+/u', '', $code ) );
	}
}
