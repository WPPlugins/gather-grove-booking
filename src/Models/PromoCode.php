<?php
/**
 * Promo code data access model.
 *
 * Static-method wrapper around the gg_promo_codes table.
 * Returns stdClass objects — consistent with all other models in this plugin.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Models;

use GatherGrove\Booking\Utilities\Uuid;

defined( 'ABSPATH' ) || exit;

final class PromoCode {

	/**
	 * Finds an active promo code by its code string.
	 *
	 * @param string $code The promo code (case-insensitive).
	 * @return object|null stdClass row or null.
	 */
	public static function find_by_code( string $code ): ?object {
		global $wpdb;

		$table = DbTables::promo_codes();
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE code = %s AND active = 1",
				$table,
				strtolower( $code )
			)
		);

		return $row ?: null;
	}

	/**
	 * Whether ANY row (active or not) already holds this code — the UNIQUE
	 * key spans inactive codes too, so a generator must check this, not
	 * find_by_code().
	 *
	 * @param string $code The promo code (case-insensitive).
	 */
	public static function code_exists( string $code ): bool {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE code = %s",
				DbTables::promo_codes(),
				strtolower( $code )
			)
		) > 0;
	}

	/**
	 * Finds a promo code by ID (regardless of active status).
	 *
	 * @param int $id Row ID.
	 * @return object|null stdClass row or null.
	 */
	public static function find_by_id( int $id ): ?object {
		global $wpdb;

		$table = DbTables::promo_codes();
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE id = %d",
				$table,
				$id
			)
		);

		return $row ?: null;
	}

	/** Per-client limit counts every redemption ever (the default). */
	public const PERIOD_LIFETIME = 'lifetime';

	/** Per-client limit resets each calendar year, studio timezone (1.178.0). */
	public const PERIOD_YEAR = 'year';

	/**
	 * Normalises a per_client_period value; anything unknown is 'lifetime'.
	 */
	public static function sanitize_period( mixed $value ): string {
		return self::PERIOD_YEAR === $value ? self::PERIOD_YEAR : self::PERIOD_LIFETIME;
	}

	/** applies_to value meaning "every purchase type" (rule 170). */
	public const APPLIES_ALL = 'all';

	/**
	 * The purchase types a code can be limited to, in canonical storage order.
	 * Each is also a validate() context.
	 *
	 * 'courses' (1.218.0) is a whole-course enrollment bought on the course
	 * panel (EnrollmentsController::purchase(), POST /enrollments/purchase).
	 * It was appended LAST so every stored set keeps its canonical order, and
	 * it needs no data migration: a code saved as 'all' admits it at once
	 * (applies_to_context()), while a code saved with an explicit set
	 * ("dropin,packages") does not silently gain it — the studio ticks
	 * Courses on that code to opt in. A course-access package (CourseCheckout)
	 * still validates as 'packages'; a single drop-in session on a course
	 * that allows them (rule 155) is still a 'dropin'.
	 */
	public const TYPES = [ 'dropin', 'packages', 'memberships', 'appointments', 'courses' ];

	/**
	 * Parses a stored / posted applies_to value into its purchase types — the
	 * ONE reader of that column (rule 170). The column holds either 'all' or a
	 * comma-separated set of TYPES ("dropin,packages"); a pre-1.199.0 single
	 * value ("dropin") is simply a set of one, so no data migration was needed.
	 *
	 * Returns [ 'all' ] when 'all' is present (it wins over anything beside it),
	 * otherwise the known TYPES in canonical order, de-duplicated. Unknown
	 * tokens are dropped; junk-only input returns [] — a code that applies to
	 * nothing, never one that applies to everything.
	 *
	 * @param mixed $applies_to Stored string, posted array, or a promo row object.
	 * @return string[]
	 */
	public static function applies_to_types( mixed $applies_to ): array {
		if ( is_object( $applies_to ) ) {
			$applies_to = $applies_to->applies_to ?? '';
		}
		$tokens = is_array( $applies_to )
			? $applies_to
			: explode( ',', is_scalar( $applies_to ) ? (string) $applies_to : '' );

		$seen = [];
		foreach ( $tokens as $token ) {
			if ( ! is_scalar( $token ) ) {
				continue;
			}
			$seen[ strtolower( trim( (string) $token ) ) ] = true;
		}

		if ( isset( $seen[ self::APPLIES_ALL ] ) ) {
			return [ self::APPLIES_ALL ];
		}

		return array_values( array_filter(
			self::TYPES,
			static fn ( string $type ): bool => isset( $seen[ $type ] )
		) );
	}

	/**
	 * Whether a code's applies_to admits a purchase context (a TYPES key).
	 * 'all' admits every context; otherwise the context must be in the set.
	 *
	 * @param mixed  $applies_to Stored string, array, or a promo row object.
	 * @param string $context    'dropin' | 'packages' | 'memberships' | 'appointments' | 'courses'.
	 */
	public static function applies_to_context( mixed $applies_to, string $context ): bool {
		$types = self::applies_to_types( $applies_to );
		if ( [ self::APPLIES_ALL ] === $types ) {
			return true;
		}
		return '' !== $context && in_array( $context, $types, true );
	}

	/**
	 * Canonical storage string for an applies_to input: 'all', a comma-joined
	 * set in TYPES order, or '' when nothing valid was given (callers treat ''
	 * as a validation error — PromoCodesPage refuses the save).
	 *
	 * @param mixed $applies_to Stored string or posted array.
	 */
	public static function normalize_applies_to( mixed $applies_to ): string {
		return implode( ',', self::applies_to_types( $applies_to ) );
	}

	/**
	 * Whether the code can reach a membership checkout — the only place the
	 * "discount every renewal" flag means anything.
	 *
	 * @param mixed $applies_to Stored string, array, or a promo row object.
	 */
	public static function can_discount_renewals( mixed $applies_to ): bool {
		return self::applies_to_context( $applies_to, 'memberships' );
	}

	/**
	 * Whether any ACTIVE code admits a purchase context. The appointment booker
	 * uses it to decide whether to render a promo box at all. Reads the (tiny)
	 * applies_to column and filters in PHP so the answer comes from
	 * applies_to_context() — never a second, SQL-side reading of the set.
	 *
	 * @param string $context A TYPES key.
	 */
	public static function any_active_for_context( string $context ): bool {
		global $wpdb;

		$values = $wpdb->get_col( $wpdb->prepare(
			'SELECT applies_to FROM %i WHERE active = 1',
			DbTables::promo_codes()
		) );

		foreach ( is_array( $values ) ? $values : [] as $value ) {
			if ( self::applies_to_context( (string) $value, $context ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Returns all promo codes ordered by creation date descending.
	 *
	 * @return object[] Array of stdClass rows.
	 */
	public static function get_all(): array {
		global $wpdb;

		$table   = DbTables::promo_codes();
		$results = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM %i ORDER BY created_at DESC", $table ));

		return is_array( $results ) ? $results : [];
	}

	/** Seats per use: the highest number the admin form accepts. */
	public const SEATS_PER_USE_MAX = 999;

	/**
	 * A stored / posted "Seats per use" as the column holds it: a whole number
	 * of seats ≥ 1, or null for Unlimited (null, '', 0, 'unlimited').
	 */
	public static function sanitize_seats_per_use( mixed $value ): ?int {
		if ( null === $value || '' === $value || 'unlimited' === $value ) {
			return null;
		}
		$n = (int) $value;
		return $n <= 0 ? null : min( self::SEATS_PER_USE_MAX, $n );
	}

	/**
	 * How many seats one use of this code discounts, or null for every seat.
	 * A row read before the column existed (no property) is Unlimited — what
	 * every code did then.
	 */
	public static function seats_cap( object $promo ): ?int {
		if ( ! property_exists( $promo, 'seats_per_use' ) ) {
			return null;
		}
		return self::sanitize_seats_per_use( $promo->seats_per_use );
	}

	/** "On packs": one use discounts ONE pack of a multi-pack order (the default). */
	public const PACK_SCOPE_ONE = 'one';

	/** "On packs": one use discounts every pack in the order. */
	public const PACK_SCOPE_ALL = 'all';

	/**
	 * A stored / posted "On packs" value: 'one' or 'all'. Anything else is
	 * null (not a value — the reader falls back, the save refuses).
	 */
	public static function sanitize_pack_scope( mixed $value ): ?string {
		$value = is_scalar( $value ) ? strtolower( trim( (string) $value ) ) : '';
		return in_array( $value, array( self::PACK_SCOPE_ONE, self::PACK_SCOPE_ALL ), true ) ? $value : null;
	}

	/**
	 * How many packs of a multi-pack order one use of this code discounts —
	 * 'one' or 'all' — the ONE reader of `pack_scope` (rule 185). It governs
	 * the `packages` context only (a variable-quantity pack, a pack bought for
	 * someone in a quantity); Seats per use governs people in bookings.
	 *
	 * A row with no stored value (read before the column existed, or before
	 * its migration ran) answers what 1.230.0–1.231.1 did with that row: the
	 * pack quantity was capped by Seats per use, so Unlimited is 'all' and
	 * any number is 'one' — the closest of the two choices, and never more
	 * discount than the code gave before. Upgrader::add_promo_pack_scope_column()
	 * stores exactly this for every existing code.
	 */
	public static function pack_scope( object $promo ): string {
		$stored = property_exists( $promo, 'pack_scope' ) ? self::sanitize_pack_scope( $promo->pack_scope ) : null;
		if ( null !== $stored ) {
			return $stored;
		}
		return self::legacy_pack_scope( $promo );
	}

	/**
	 * The "On packs" equivalent of a code's Seats per use under 1.230.0–1.231.1
	 * (the migration and the reader's fallback): Unlimited → every pack, a
	 * number → one pack.
	 */
	public static function legacy_pack_scope( object $promo ): string {
		return null === self::seats_cap( $promo ) ? self::PACK_SCOPE_ALL : self::PACK_SCOPE_ONE;
	}

	/**
	 * Whether a code is a group discount (a minimum quantity of 2+, or tiers):
	 * it exists to discount the whole group, so it starts Unlimited on seats
	 * and on packs.
	 *
	 * @param array<string, mixed>|object $data Row or create() data.
	 */
	public static function is_group_discount( array|object $data ): bool {
		$data = (array) $data;
		return max( 1, (int) ( $data['min_quantity'] ?? 1 ) ) > 1 || 'tiered' === ( $data['type'] ?? '' );
	}

	/**
	 * Creates a new promo code.
	 *
	 * @param array $data Column values: code, type, amount, applies_to (string or
	 *                    array of TYPES; normalized — rule 170), uses_limit, expires_at, active.
	 * @return int The new row ID.
	 */
	public static function create( array $data ): int {
		global $wpdb;

		$uses_limit = isset( $data['uses_limit'] ) && $data['uses_limit'] > 0
			? (int) $data['uses_limit']
			: null;
		$per_client_limit = isset( $data['per_client_limit'] ) && $data['per_client_limit'] > 0
			? (int) $data['per_client_limit']
			: null;
		$expires_at = ! empty( $data['expires_at'] ) ? $data['expires_at'] : null;

		// Seats per use (Unreleased): a new code covers ONE seat unless told
		// otherwise — null / 0 / 'unlimited' means every seat. A group-discount
		// code (a minimum quantity or tiers) exists to discount the group, so
		// it starts Unlimited when nobody said.
		$is_group = self::is_group_discount( $data );
		if ( array_key_exists( 'seats_per_use', $data ) ) {
			$seats_per_use = self::sanitize_seats_per_use( $data['seats_per_use'] );
		} else {
			$seats_per_use = $is_group ? null : 1;
		}

		// On packs (rule 185): a new code discounts ONE pack of a multi-pack
		// order unless told otherwise; a group discount covers every pack.
		$pack_scope = self::sanitize_pack_scope( $data['pack_scope'] ?? null )
			?? ( $is_group ? self::PACK_SCOPE_ALL : self::PACK_SCOPE_ONE );

		$row = [
			'uuid'                => Uuid::generate(),
			'code'                => strtolower( $data['code'] ),
			'type'                => $data['type'] ?? 'percent',
			'amount'              => (float) ( $data['amount'] ?? 0.00 ),
			'applies_to'          => self::normalize_applies_to( $data['applies_to'] ?? self::APPLIES_ALL ),
			'new_clients_only'    => ! empty( $data['new_clients_only'] ) ? 1 : 0,
			'min_quantity'        => max( 1, (int) ( $data['min_quantity'] ?? 1 ) ),
			'applies_to_renewals' => ! empty( $data['applies_to_renewals'] ) ? 1 : 0,
			'per_client_period'   => self::sanitize_period( $data['per_client_period'] ?? '' ),
			'birthday_month_only' => ! empty( $data['birthday_month_only'] ) ? 1 : 0,
			'pack_scope'          => $pack_scope,
			'active'              => (int) ( $data['active'] ?? 1 ),
		];
		$formats = [ '%s', '%s', '%s', '%f', '%s', '%d', '%d', '%d', '%s', '%d', '%s', '%d' ];

		if ( null !== $uses_limit ) {
			$row['uses_limit'] = $uses_limit;
			$formats[]         = '%d';
		}
		if ( null !== $seats_per_use ) {
			$row['seats_per_use'] = $seats_per_use;
			$formats[]            = '%d';
		}
		if ( null !== $per_client_limit ) {
			$row['per_client_limit'] = $per_client_limit;
			$formats[]               = '%d';
		}
		if ( null !== $expires_at ) {
			$row['expires_at'] = $expires_at;
			$formats[]         = '%s';
		}

		if ( array_key_exists( 'restrictions', $data ) ) {
			if ( is_array( $data['restrictions'] ) && ! empty( $data['restrictions'] ) ) {
				$row['restrictions'] = wp_json_encode( $data['restrictions'] );
			} else {
				$row['restrictions'] = null;
			}
			$formats[] = '%s';
		}

		if ( array_key_exists( 'tiers', $data ) ) {
			if ( is_array( $data['tiers'] ) && ! empty( $data['tiers'] ) ) {
				$row['tiers'] = wp_json_encode( $data['tiers'] );
			} else {
				$row['tiers'] = null;
			}
			$formats[] = '%s';
		}

		$wpdb->insert( DbTables::promo_codes(), $row, $formats );

		return (int) $wpdb->insert_id;
	}

	/**
	 * Updates an existing promo code.
	 *
	 * @param int   $id   Row ID.
	 * @param array $data Column values to update.
	 * @return bool True on success.
	 */
	public static function update( int $id, array $data ): bool {
		global $wpdb;

		// One fixed statement with a ( flag, value ) pair per updatable column:
		// a flag of 0 leaves that column untouched, so the shape never changes
		// with the keys present (wp.org Round 12). Nullable columns bind 0 / ''
		// and NULLIF() turns that into NULL — the same "empty clears it"
		// semantics the old per-key SET list had.
		$has = [
			'code'                => isset( $data['code'] ),
			'type'                => isset( $data['type'] ),
			'amount'              => isset( $data['amount'] ),
			'applies_to'          => isset( $data['applies_to'] ),
			'uses_limit'          => array_key_exists( 'uses_limit', $data ),
			'per_client_limit'    => array_key_exists( 'per_client_limit', $data ),
			'new_clients_only'    => array_key_exists( 'new_clients_only', $data ),
			'min_quantity'        => array_key_exists( 'min_quantity', $data ),
			'seats_per_use'       => array_key_exists( 'seats_per_use', $data ),
			'pack_scope'          => null !== self::sanitize_pack_scope( $data['pack_scope'] ?? null ),
			'applies_to_renewals' => array_key_exists( 'applies_to_renewals', $data ),
			'per_client_period'   => array_key_exists( 'per_client_period', $data ),
			'birthday_month_only' => array_key_exists( 'birthday_month_only', $data ),
			'expires_at'          => array_key_exists( 'expires_at', $data ),
			'active'              => isset( $data['active'] ),
			'restrictions'        => array_key_exists( 'restrictions', $data ),
			'tiers'               => array_key_exists( 'tiers', $data ),
		];

		if ( ! in_array( true, $has, true ) ) {
			return false;
		}

		$code                = $has['code'] ? strtolower( (string) $data['code'] ) : '';
		$type                = $has['type'] ? (string) $data['type'] : '';
		$amount              = $has['amount'] ? (float) $data['amount'] : 0.0;
		$applies_to          = $has['applies_to'] ? self::normalize_applies_to( $data['applies_to'] ) : '';
		$uses_limit          = ( $has['uses_limit'] && $data['uses_limit'] > 0 ) ? (int) $data['uses_limit'] : 0;
		$per_client_limit    = ( $has['per_client_limit'] && $data['per_client_limit'] > 0 ) ? (int) $data['per_client_limit'] : 0;
		$new_clients_only    = ( $has['new_clients_only'] && ! empty( $data['new_clients_only'] ) ) ? 1 : 0;
		$min_quantity        = $has['min_quantity'] ? max( 1, (int) $data['min_quantity'] ) : 1;
		$seats_per_use       = $has['seats_per_use'] ? (int) self::sanitize_seats_per_use( $data['seats_per_use'] ) : 0;
		$pack_scope          = $has['pack_scope'] ? (string) self::sanitize_pack_scope( $data['pack_scope'] ) : '';
		$applies_to_renewals = ( $has['applies_to_renewals'] && ! empty( $data['applies_to_renewals'] ) ) ? 1 : 0;
		$per_client_period   = self::sanitize_period( $has['per_client_period'] ? $data['per_client_period'] : '' );
		$birthday_month_only = ( $has['birthday_month_only'] && ! empty( $data['birthday_month_only'] ) ) ? 1 : 0;
		$expires_at          = ( $has['expires_at'] && ! empty( $data['expires_at'] ) ) ? (string) $data['expires_at'] : '';
		$active              = $has['active'] ? (int) $data['active'] : 0;
		$restrictions        = ( $has['restrictions'] && is_array( $data['restrictions'] ) && ! empty( $data['restrictions'] ) )
			? (string) wp_json_encode( $data['restrictions'] )
			: '';
		$tiers               = ( $has['tiers'] && is_array( $data['tiers'] ) && ! empty( $data['tiers'] ) )
			? (string) wp_json_encode( $data['tiers'] )
			: '';

		$result = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i
				 SET code                = IF( %d = 1, %s, code ),
				     type                = IF( %d = 1, %s, type ),
				     amount              = IF( %d = 1, %f, amount ),
				     applies_to          = IF( %d = 1, %s, applies_to ),
				     uses_limit          = IF( %d = 1, NULLIF( %d, 0 ), uses_limit ),
				     per_client_limit    = IF( %d = 1, NULLIF( %d, 0 ), per_client_limit ),
				     new_clients_only    = IF( %d = 1, %d, new_clients_only ),
				     min_quantity        = IF( %d = 1, %d, min_quantity ),
				     seats_per_use       = IF( %d = 1, NULLIF( %d, 0 ), seats_per_use ),
				     pack_scope          = IF( %d = 1, %s, pack_scope ),
				     applies_to_renewals = IF( %d = 1, %d, applies_to_renewals ),
				     per_client_period   = IF( %d = 1, %s, per_client_period ),
				     birthday_month_only = IF( %d = 1, %d, birthday_month_only ),
				     expires_at          = IF( %d = 1, NULLIF( %s, '' ), expires_at ),
				     active              = IF( %d = 1, %d, active ),
				     restrictions        = IF( %d = 1, NULLIF( %s, '' ), restrictions ),
				     tiers               = IF( %d = 1, NULLIF( %s, '' ), tiers )
				 WHERE id = %d",
				DbTables::promo_codes(),
				(int) $has['code'],
				$code,
				(int) $has['type'],
				$type,
				(int) $has['amount'],
				$amount,
				(int) $has['applies_to'],
				$applies_to,
				(int) $has['uses_limit'],
				$uses_limit,
				(int) $has['per_client_limit'],
				$per_client_limit,
				(int) $has['new_clients_only'],
				$new_clients_only,
				(int) $has['min_quantity'],
				$min_quantity,
				(int) $has['seats_per_use'],
				$seats_per_use,
				(int) $has['pack_scope'],
				$pack_scope,
				(int) $has['applies_to_renewals'],
				$applies_to_renewals,
				(int) $has['per_client_period'],
				$per_client_period,
				(int) $has['birthday_month_only'],
				$birthday_month_only,
				(int) $has['expires_at'],
				$expires_at,
				(int) $has['active'],
				$active,
				(int) $has['restrictions'],
				$restrictions,
				(int) $has['tiers'],
				$tiers,
				$id
			)
		);

		return false !== $result;
	}

	/**
	 * Deletes a promo code.
	 *
	 * @param int $id Row ID.
	 * @return bool True on success.
	 */
	public static function delete( int $id ): bool {
		global $wpdb;

		$result = $wpdb->delete(
			DbTables::promo_codes(),
			[ 'id' => $id ],
			[ '%d' ]
		);

		return false !== $result;
	}

	/**
	 * Increments the usage counter for a promo code — atomically, and only
	 * while the code is still under its uses_limit (audit B11). Uses on hold
	 * (reserve_hold()) count toward the limit too, so a paid buyer cannot take
	 * a slot an outstanding invoice is holding.
	 *
	 * validate() is a check; the Stripe round-trip sits between it and this
	 * act, so N concurrent redemptions of a uses_limit=1 code all passed the
	 * check. The limit is now enforced in the UPDATE's WHERE clause, which is
	 * the only place MySQL can make it exact.
	 *
	 * @param int $id Row ID.
	 * @return bool True when the counter moved; false when the code was
	 *              already at its limit (or does not exist).
	 */
	public static function increment_uses( int $id ): bool {
		global $wpdb;

		$table    = DbTables::promo_codes();
		$affected = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i
				 SET uses_count = uses_count + 1
				 WHERE id = %d
				   AND ( uses_limit IS NULL OR uses_count + held_count < uses_limit )",
				$table,
				$id
			)
		);

		return false !== $affected && $affected > 0;
	}

	/**
	 * Takes one of the code's uses ON HOLD (promo holds) — for money
	 * not yet collected: an invoiced membership, a pay-at-the-door booking, a
	 * "book now, pay later" booking against studio credit.
	 *
	 * A hold takes a slot under uses_limit exactly as a use does (the WHERE
	 * counts uses + holds), so a limited code cannot be oversold while bills
	 * are out, but it is not a use: uses_count — what the admin list and
	 * Reports call "used" — moves only when the bill is paid
	 * (convert_hold()). Atomic in the UPDATE, like increment_uses().
	 *
	 * @return bool True when the hold was taken; false at the limit.
	 */
	public static function reserve_hold( int $id ): bool {
		global $wpdb;

		$affected = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i
				 SET held_count = held_count + 1
				 WHERE id = %d
				   AND ( uses_limit IS NULL OR uses_count + held_count < uses_limit )",
				DbTables::promo_codes(),
				$id
			)
		);

		return false !== $affected && $affected > 0;
	}

	/**
	 * A held use became a real one: the bill was paid. The slot moves from
	 * held_count to uses_count — never re-checked against uses_limit, since
	 * the hold already owns it.
	 */
	public static function convert_hold( int $id ): bool {
		global $wpdb;

		$affected = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i
				 SET held_count = IF( held_count > 0, held_count - 1, 0 ),
				     uses_count = uses_count + 1
				 WHERE id = %d",
				DbTables::promo_codes(),
				$id
			)
		);

		return false !== $affected && $affected > 0;
	}

	/**
	 * A held use was given back without ever being paid (the bill was
	 * voided, the booking cancelled). Floored at zero.
	 */
	public static function drop_hold( int $id ): bool {
		global $wpdb;

		$affected = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i
				 SET held_count = held_count - 1
				 WHERE id = %d
				   AND held_count > 0",
				DbTables::promo_codes(),
				$id
			)
		);

		return false !== $affected && $affected > 0;
	}

	/**
	 * Hands a use back to the code — the inverse of increment_uses(), floored
	 * at zero. Called when a redemption is released (the booking it was
	 * recorded against was cancelled before it was ever paid, or refunded).
	 *
	 * @param int $id Row ID.
	 * @return bool True when the counter moved.
	 */
	public static function decrement_uses( int $id ): bool {
		global $wpdb;

		$table    = DbTables::promo_codes();
		$affected = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i
				 SET uses_count = uses_count - 1
				 WHERE id = %d
				   AND uses_count > 0",
				$table,
				$id
			)
		);

		return false !== $affected && $affected > 0;
	}
}
