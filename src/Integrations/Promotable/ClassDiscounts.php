<?php
/**
 * Booking's promo codes, as core's PromotableDiscounts (rule 177).
 *
 * A promotion's early-bird code is an ordinary Booking promo code made with
 * {@see PromoCode::create()}: `{PREFIX}-{SLUG6}-{4 digits}` (shown upper-case,
 * stored lower-case like every code), `applies_to` = `dropin` — the purchase
 * type a class checkout validates as, enrollment-mode classes included
 * (rule 170) — limited to the one class through the unified targeting shape
 * `{include:{class_ids:[id]}}`, one use per person, active, expiring at the
 * promotion's UTC deadline. It then shows up (and can be edited or switched
 * off) on Booking → Promo Codes like any other code.
 *
 * no plan guard here; {@see ClassPromotable::discounts()} always answers.
 *
 * **Updates (1.208.0, rule 178, core 0.68.0 `PromotableDiscountUpdates`).**
 * {@see update()} moves a promotion code's `expires_at` — the only key it
 * changes — through {@see PromoCode::update()}. It refuses (null) any code
 * that is not a promotion's code by shape ({@see is_promotion_code()}), so a
 * promoter can never edit a code the studio made by hand.
 *
 * @package GatherGrove\Booking\Integrations\Promotable
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Integrations\Promotable;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\PromoCode;
use GatherGrove\Booking\Utilities\Logger;
use GatherGrove\Core\Promotable\PromotableDiscounts;
use GatherGrove\Core\Promotable\PromotableDiscountUpdates;

final class ClassDiscounts implements PromotableDiscounts, PromotableDiscountUpdates {

	/** Prefix when the promoter sends none. */
	public const DEFAULT_PREFIX = 'PROMO';

	/** Attempts at a free random suffix before giving up. */
	private const MAX_ATTEMPTS = 12;

	/** The Promo Codes admin screen. */
	public const ADMIN_PAGE = 'gg-booking-promo-codes';

	/**
	 * @param array<string, mixed> $args {kind, amount, expires_at, label, prefix?, per_person?, uses_limit?}.
	 * @return array{id:int, code:string, expires_at:string, admin_url:string}|null
	 */
	public function create( int $item_id, array $args ): ?array {
		if ( $item_id <= 0 || 'ggrove_class' !== get_post_type( $item_id ) ) {
			return null;
		}

		$kind   = (string) ( $args['kind'] ?? '' );
		$amount = is_numeric( $args['amount'] ?? null ) ? round( (float) $args['amount'], 2 ) : 0.0;
		if ( ! in_array( $kind, [ 'percent', 'fixed' ], true ) || $amount <= 0.0 || ( 'percent' === $kind && $amount > 100.0 ) ) {
			return null;
		}

		$expires_at = self::utc( (string) ( $args['expires_at'] ?? '' ) );
		if ( null === $expires_at || strtotime( $expires_at . ' UTC' ) <= time() ) {
			return null;
		}

		$per_person = isset( $args['per_person'] ) && is_numeric( $args['per_person'] ) ? max( 1, (int) $args['per_person'] ) : 1;
		$uses_limit = isset( $args['uses_limit'] ) && is_numeric( $args['uses_limit'] ) && (int) $args['uses_limit'] > 0 ? (int) $args['uses_limit'] : null;
		$stem       = self::prefix( (string) ( $args['prefix'] ?? '' ) ) . '-' . self::slug6( $item_id ) . '-';

		$code = '';
		for ( $i = 0; $i < self::MAX_ATTEMPTS; $i++ ) {
			$candidate = $stem . sprintf( '%04d', wp_rand( 0, 9999 ) );
			if ( ! PromoCode::code_exists( $candidate ) ) {
				$code = $candidate;
				break;
			}
		}
		if ( '' === $code ) {
			Logger::error( 'ClassDiscounts: no free promo code', [ 'class_id' => $item_id, 'stem' => $stem ] );
			return null;
		}

		$id = PromoCode::create(
			[
				'code'             => $code,
				'type'             => $kind,
				'amount'           => $amount,
				'applies_to'       => [ 'dropin' ],
				'uses_limit'       => $uses_limit,
				'per_client_limit' => $per_person,
				'expires_at'       => $expires_at,
				'active'           => 1,
				'restrictions'     => [ 'include' => [ 'class_ids' => [ $item_id ] ] ],
			]
		);

		$row = $id > 0 ? PromoCode::find_by_id( $id ) : null;
		if ( null === $row || strtolower( $code ) !== (string) $row->code ) {
			Logger::error( 'ClassDiscounts: promo code insert failed', [ 'class_id' => $item_id, 'code' => $code ] );
			return null;
		}

		Logger::info(
			'ClassDiscounts: promotion code created',
			[
				'class_id'   => $item_id,
				'promo_id'   => $id,
				'code'       => $code,
				'label'      => (string) ( $args['label'] ?? '' ),
				'expires_at' => $expires_at,
			]
		);

		return [
			'id'         => $id,
			'code'       => $code,
			'expires_at' => $expires_at,
			'admin_url'  => admin_url( 'admin.php?page=' . self::ADMIN_PAGE ),
		];
	}

	public function end( int $discount_id ): bool {
		if ( $discount_id <= 0 || null === PromoCode::find_by_id( $discount_id ) ) {
			return false;
		}
		return PromoCode::update( $discount_id, [ 'active' => 0 ] );
	}

	/**
	 * Move a promotion code's expiry. Only `expires_at` is supported; any
	 * other key is ignored. A past time is allowed — the code then simply
	 * stops validating, like any expired code.
	 *
	 * @param array<string, mixed> $args array{expires_at?:string} UTC 'Y-m-d H:i:s'.
	 * @return array{id:int, code:string, expires_at:string, admin_url:string}|null
	 */
	public function update( int $discount_id, array $args ): ?array {
		$row = $discount_id > 0 ? PromoCode::find_by_id( $discount_id ) : null;
		if ( null === $row || ! self::is_promotion_code( $row ) ) {
			return null;
		}

		if ( array_key_exists( 'expires_at', $args ) ) {
			$expires_at = self::utc( (string) $args['expires_at'] );
			if ( null === $expires_at ) {
				return null;
			}
			if ( $expires_at !== (string) $row->expires_at ) {
				if ( ! PromoCode::update( $discount_id, [ 'expires_at' => $expires_at ] ) ) {
					return null;
				}
				Logger::info(
					'ClassDiscounts: promotion code expiry moved',
					[
						'promo_id' => $discount_id,
						'from'     => (string) $row->expires_at,
						'to'       => $expires_at,
					]
				);
				$row = PromoCode::find_by_id( $discount_id );
				if ( null === $row ) {
					return null;
				}
			}
		}

		return [
			'id'         => (int) $row->id,
			'code'       => strtoupper( (string) $row->code ),
			'expires_at' => (string) $row->expires_at,
			'admin_url'  => admin_url( 'admin.php?page=' . self::ADMIN_PAGE ),
		];
	}

	/**
	 * Whether a promo code row is one {@see create()} made: the
	 * `{PREFIX}-{SLUG6}-{NNNN}` shape, `applies_to` exactly `dropin`, and
	 * restricted to exactly one class (and nothing else).
	 */
	public static function is_promotion_code( object $row ): bool {
		if ( 1 !== preg_match( '/^[a-z0-9]{1,12}-[a-z0-9]{1,6}-\d{4}$/', (string) ( $row->code ?? '' ) ) ) {
			return false;
		}
		if ( 'dropin' !== (string) ( $row->applies_to ?? '' ) ) {
			return false;
		}
		// Empty keys an admin re-save may add (`exclude: {}`, `category_ids: []`)
		// do not change what the code covers.
		$restrictions = self::without_empties( json_decode( (string) ( $row->restrictions ?? '' ), true ) );
		if ( ! is_array( $restrictions ) || [ 'include' ] !== array_keys( $restrictions ) || [ 'class_ids' ] !== array_keys( (array) $restrictions['include'] ) ) {
			return false;
		}
		$ids = $restrictions['include']['class_ids'];
		return is_array( $ids ) && 1 === count( $ids ) && 'ggrove_class' === get_post_type( (int) reset( $ids ) );
	}

	/**
	 * A decoded JSON value with empty arrays / strings / nulls removed, recursively.
	 *
	 * @param mixed $value Decoded JSON.
	 * @return mixed
	 */
	private static function without_empties( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$out = [];
		foreach ( $value as $key => $item ) {
			$item = self::without_empties( $item );
			if ( null === $item || '' === $item || [] === $item ) {
				continue;
			}
			$out[ $key ] = $item;
		}
		return $out;
	}

	/**
	 * The class ids a promo code is limited to (`restrictions.include.class_ids`);
	 * [] for an unknown or unrestricted code.
	 *
	 * @return list<int>
	 */
	public static function target_class_ids( int $promo_id ): array {
		$row = $promo_id > 0 ? PromoCode::find_by_id( $promo_id ) : null;
		if ( null === $row ) {
			return [];
		}
		$restrictions = json_decode( (string) ( $row->restrictions ?? '' ), true );
		$ids          = is_array( $restrictions ) ? ( $restrictions['include']['class_ids'] ?? [] ) : [];
		return is_array( $ids ) ? array_values( array_filter( array_map( 'intval', $ids ) ) ) : [];
	}

	public function uses( int $discount_id ): int {
		$row = $discount_id > 0 ? PromoCode::find_by_id( $discount_id ) : null;
		return null === $row ? 0 : (int) $row->uses_count;
	}

	/**
	 * Upper-case letters and digits, at most 12; default PROMO.
	 */
	public static function prefix( string $prefix ): string {
		$clean = substr( (string) preg_replace( '/[^A-Z0-9]/', '', strtoupper( $prefix ) ), 0, 12 );
		return '' !== $clean ? $clean : self::DEFAULT_PREFIX;
	}

	/**
	 * The first six letters/digits of the class slug (else its title),
	 * upper-case; CLASS when neither has any.
	 */
	public static function slug6( int $class_id ): string {
		$post   = get_post( $class_id );
		$source = '';
		if ( $post instanceof \WP_Post ) {
			$source = '' !== (string) $post->post_name ? (string) $post->post_name : (string) $post->post_title;
		}
		$clean = substr( (string) preg_replace( '/[^A-Z0-9]/', '', strtoupper( remove_accents( $source ) ) ), 0, 6 );
		return '' !== $clean ? $clean : 'CLASS';
	}

	/**
	 * A UTC 'Y-m-d H:i:s' string, normalised, or null when unparseable.
	 */
	private static function utc( string $value ): ?string {
		$value = trim( $value );
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?$/', $value ) ) {
			return null;
		}
		$ts = strtotime( str_replace( 'T', ' ', $value ) . ' UTC' );
		return false === $ts ? null : gmdate( 'Y-m-d H:i:s', $ts );
	}
}
