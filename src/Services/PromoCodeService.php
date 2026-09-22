<?php
/**
 * Promo code validation and application service.
 *
 * Validates promo codes against context, limits, and expiry.
 * apply() increments the usage counter and records a redemption row —
 * call ONLY after successful payment.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Models\PromoCode;
use GatherGrove\Booking\Models\PromoRedemption;
use GatherGrove\Booking\Utilities\CurrencyHelper;

final class PromoCodeService {

	/**
	 * Validates a promo code for a given purchase context and amount.
	 *
	 * Per-client-limit and new-clients-only gates require $email. When $email
	 * is blank both gates are skipped — callers must pass the buyer's email
	 * for acquisition-style codes to behave correctly.
	 *
	 * @param string $code            The promo code entered by the user.
	 * @param string $context         Purchase context: 'dropin' | 'packages' | 'memberships'.
	 * @param float  $original_amount The original price before discount.
	 * @param int    $class_id        Optional session class for restriction checks.
	 * @param string $email           Buyer email (logged-in user's email or guest input).
	 * @param int    $client_id       Optional gg_clients.id for the buyer (fallback if email blank).
	 * @param int    $quantity        Number of spots in this order (group_size for a group
	 *                                booking, member_count for a family order, else 1). Gates
	 *                                group-discount codes that require a minimum quantity.
	 *
	 * @return array{valid:bool, promo_id?:int, discount?:float, final_amount?:float,
	 *               label?:string, type?:string, amount?:float, message?:string}
	 */
	public static function validate(
		string $code,
		string $context,
		float  $original_amount,
		int    $class_id = 0,
		string $email    = '',
		int    $client_id = 0,
		int    $quantity  = 1
	): array {
		$promo = PromoCode::find_by_code( $code );

		if ( null === $promo ) {
			return [ 'valid' => false, 'message' => __( 'Invalid promo code.', 'gather-grove-booking' ) ];
		}

		if ( 0 === (int) $promo->active ) {
			return [ 'valid' => false, 'message' => __( 'This promo code is no longer active.', 'gather-grove-booking' ) ];
		}

		if ( null !== $promo->expires_at && $promo->expires_at < current_time( 'mysql', true ) ) {
			return [ 'valid' => false, 'message' => __( 'This promo code has expired.', 'gather-grove-booking' ) ];
		}

		if ( null !== $promo->uses_limit && (int) $promo->uses_count >= (int) $promo->uses_limit ) {
			return [ 'valid' => false, 'message' => __( 'This promo code has reached its usage limit.', 'gather-grove-booking' ) ];
		}

		if ( 'all' !== $promo->applies_to && $promo->applies_to !== $context ) {
			return [ 'valid' => false, 'message' => __( 'This promo code is not valid for this purchase type.', 'gather-grove-booking' ) ];
		}

		$normalized_email = strtolower( trim( $email ) );

		// Per-client usage limit — only enforceable when we have an email.
		if ( isset( $promo->per_client_limit )
			&& null !== $promo->per_client_limit
			&& (int) $promo->per_client_limit > 0
			&& '' !== $normalized_email
		) {
			$prior = PromoRedemption::count_by_code_and_email(
				(int) $promo->id,
				$normalized_email
			);
			if ( $prior >= (int) $promo->per_client_limit ) {
				return [
					'valid'   => false,
					'message' => __( 'You have already used this promo code the maximum number of times.', 'gather-grove-booking' ),
				];
			}
		}

		// Group-discount gate — code requires a minimum order quantity (e.g.
		// "10% off when booking 2+"). $quantity is the spots in this order
		// (group_size / member_count / 1). Defaults to 1 = no minimum, and the
		// isset guard tolerates pre-migration rows that lack the column. For a
		// tiered code the effective floor is the lowest band's min_qty, so a
		// quantity below every band is rejected here rather than silently
		// resolving to no discount.
		$min_quantity = isset( $promo->min_quantity ) ? max( 1, (int) $promo->min_quantity ) : 1;
		if ( 'tiered' === ( $promo->type ?? '' ) ) {
			$tiers = self::parse_tiers( $promo );
			if ( ! empty( $tiers ) ) {
				$min_quantity = min( array_column( $tiers, 'min_qty' ) );
			}
		}
		if ( $min_quantity > 1 && max( 1, $quantity ) < $min_quantity ) {
			return [
				'valid'   => false,
				'message' => sprintf(
					/* translators: %d: minimum number of spots required to use the promo code. */
					__( 'This promo code requires booking %d or more spots.', 'gather-grove-booking' ),
					$min_quantity
				),
			];
		}

		// New-clients-only gate — checked against prior booking history for this
		// email's gg_clients row. Skipped when no email is available.
		if ( ! empty( $promo->new_clients_only ) && '' !== $normalized_email ) {
			if ( self::has_prior_bookings( $normalized_email, $client_id ) ) {
				return [
					'valid'   => false,
					'message' => __( 'This promo code is only valid for new clients.', 'gather-grove-booking' ),
				];
			}
		}

		// Class / category restrictions. The restriction check is skipped when no
		// class context is supplied (class_id = 0, e.g. a standalone package
		// purchase) — see rule 72.
		$restrictions = null;
		if ( ! empty( $promo->restrictions ) ) {
			$decoded = json_decode( $promo->restrictions, true );
			if ( is_array( $decoded ) && ! empty( $decoded ) ) {
				$restrictions = $decoded;
			}
		}

		if ( null !== $restrictions && $class_id > 0 ) {
			if ( ClassTargeting::is_unified_shape( $restrictions ) ) {
				// Unified include/exclude model — shared with packages/memberships
				// (rule 72; the same ClassTargeting used by PackageService).
				if ( ! ClassTargeting::from_array( $restrictions )->matches( $class_id ) ) {
					return [
						'valid'   => false,
						'message' => __( 'This promo code is not valid for this class.', 'gather-grove-booking' ),
					];
				}
			} else {
				// Legacy {class_ids, term_ids, taxonomy} shape — preserved verbatim
				// so existing codes (including Type/Level taxonomies, which the
				// unified UI no longer offers) keep enforcing until re-saved.
				$passes = false;

				if ( ! empty( $restrictions['class_ids'] )
					&& is_array( $restrictions['class_ids'] ) ) {
					if ( in_array( $class_id, array_map( 'intval', $restrictions['class_ids'] ), true ) ) {
						$passes = true;
					}
				}

				if ( ! $passes
					&& ! empty( $restrictions['term_ids'] )
					&& ! empty( $restrictions['taxonomy'] )
					&& is_array( $restrictions['term_ids'] ) ) {
					$class_terms = wp_get_post_terms(
						$class_id,
						sanitize_key( $restrictions['taxonomy'] ),
						[ 'fields' => 'ids' ]
					);
					if ( is_array( $class_terms ) ) {
						$overlap = array_intersect(
							array_map( 'intval', $restrictions['term_ids'] ),
							$class_terms
						);
						if ( ! empty( $overlap ) ) {
							$passes = true;
						}
					}
				}

				if ( ! $passes ) {
					return [
						'valid'   => false,
						'message' => __( 'This promo code is not valid for this class.', 'gather-grove-booking' ),
					];
				}
			}
		}

		// Calculate discount (gates passed).
		return array_merge(
			[
				'valid'               => true,
				'promo_id'            => (int) $promo->id,
				// Membership checkouts read this to pick the Stripe coupon
				// duration: every renewal invoice (forever) vs first only (once).
				'applies_to_renewals' => ! empty( $promo->applies_to_renewals ),
			],
			self::compute_discount( $promo, $original_amount, max( 1, $quantity ) )
		);
	}

	/**
	 * Computes the discount for a promo against an amount — the pure math only,
	 * with NONE of validate()'s gating (uses/per-client/new-clients/restrictions).
	 *
	 * This is the seam the Family Promo grant flow (Option A) relies on: a
	 * family order validates the code ONCE via validate(), then re-derives each
	 * member's discount here without re-running (and re-tripping) the gates.
	 * NEVER trust a client-supplied discount — always recompute via this method
	 * server-side (rule 68).
	 *
	 * @param object $promo           The (already-resolved) promo row — the
	 *                                stdClass that PromoCode::find_by_*() returns
	 *                                (has ->amount, ->type, and optionally ->tiers).
	 * @param float  $original_amount The pre-discount amount.
	 * @param int    $quantity        Order quantity (group_size / member_count / 1).
	 *                                Drives tiered codes — picks the band whose
	 *                                min_qty the quantity reaches. Ignored for flat
	 *                                percent/fixed codes.
	 * @return array{discount:float,final_amount:float,label:string,type:string,amount:float}
	 */
	public static function compute_discount( object $promo, float $original_amount, int $quantity = 1 ): array {
		// Tiered code (Slice 2): resolve the band by quantity, then apply that
		// band's own type/amount via the shared flat math. No matching band
		// (quantity below the lowest tier) yields no discount — the validate()
		// floor normally blocks that before we get here.
		if ( 'tiered' === ( $promo->type ?? '' ) ) {
			$band = self::resolve_tier( $promo, max( 1, $quantity ) );
			if ( null === $band ) {
				return [
					'discount'     => 0.0,
					'final_amount' => $original_amount,
					'label'        => '',
					'type'         => 'tiered',
					'amount'       => 0.0,
				];
			}
			return self::apply_flat( $band['type'], $band['amount'], $original_amount );
		}

		return self::apply_flat( (string) $promo->type, (float) $promo->amount, $original_amount );
	}

	/**
	 * The flat percent/fixed discount math, shared by flat codes and each
	 * resolved tier band. Percent rounds to cents; fixed never exceeds the
	 * original amount (no negative finals).
	 *
	 * @param string $type     'percent' or 'fixed'.
	 * @param float  $amount   The percent (e.g. 10 = 10%) or fixed dollar amount.
	 * @param float  $original The pre-discount amount.
	 * @return array{discount:float,final_amount:float,label:string,type:string,amount:float}
	 */
	private static function apply_flat( string $type, float $amount, float $original ): array {
		if ( 'percent' === $type ) {
			$discount = round( $original * ( $amount / 100 ), 2 );
			$label    = $amount . '% off';
		} else {
			$discount = min( $amount, $original );
			$label    = CurrencyHelper::format( $amount ) . ' off';
		}

		return [
			'discount'     => $discount,
			'final_amount' => max( 0.0, $original - $discount ),
			'label'        => $label,
			'type'         => $type,
			'amount'       => $amount,
		];
	}

	/**
	 * Resolves the active tier band for a quantity: the band with the HIGHEST
	 * min_qty that the quantity still reaches. Returns null when the quantity is
	 * below every band (or the code has no tiers).
	 *
	 * E.g. tiers [2 → 10%, 4 → 20%]: qty 1 → null, qty 2-3 → 10% band,
	 * qty 4+ → 20% band.
	 *
	 * @param object $promo    The promo row (reads ->tiers).
	 * @param int    $quantity The order quantity.
	 * @return array{min_qty:int,type:string,amount:float}|null
	 */
	public static function resolve_tier( object $promo, int $quantity ): ?array {
		$match = null;
		foreach ( self::parse_tiers( $promo ) as $band ) {
			if ( $quantity >= $band['min_qty']
				&& ( null === $match || $band['min_qty'] > $match['min_qty'] )
			) {
				$match = $band;
			}
		}
		return $match;
	}

	/**
	 * Normalizes a promo's tiers JSON into a clean list of bands. Tolerates a
	 * raw JSON string (the DB column) or an already-decoded array. Drops any
	 * malformed band (missing min_qty, zero amount). Each band is
	 * self-describing: {min_qty:int>=1, type:'percent'|'fixed', amount:float>0}.
	 *
	 * @param object $promo The promo row (reads ->tiers).
	 * @return array<int, array{min_qty:int,type:string,amount:float}>
	 */
	public static function parse_tiers( object $promo ): array {
		$raw = $promo->tiers ?? null;
		if ( empty( $raw ) ) {
			return [];
		}
		if ( ! is_array( $raw ) ) {
			$raw = json_decode( (string) $raw, true );
		}
		if ( ! is_array( $raw ) ) {
			return [];
		}

		$bands = [];
		foreach ( $raw as $band ) {
			if ( ! is_array( $band ) ) {
				continue;
			}
			$min  = isset( $band['min_qty'] ) ? (int) $band['min_qty'] : 0;
			$type = ( isset( $band['type'] ) && 'fixed' === $band['type'] ) ? 'fixed' : 'percent';
			$amt  = isset( $band['amount'] ) ? (float) $band['amount'] : 0.0;
			if ( $min >= 1 && $amt > 0 ) {
				$bands[] = [ 'min_qty' => $min, 'type' => $type, 'amount' => $amt ];
			}
		}
		return $bands;
	}

	/**
	 * Records a promo code usage. Call ONLY after successful payment.
	 *
	 * Increments the global uses_count and writes a gg_promo_redemptions row
	 * for per-client-limit enforcement on subsequent validations.
	 *
	 * @param int   $promo_id The promo code row ID.
	 * @param array $context  Optional: email, client_id, booking_id, client_package_id.
	 */
	public static function apply( int $promo_id, array $context = [] ): void {
		PromoCode::increment_uses( $promo_id );

		$email = strtolower( trim( (string) ( $context['email'] ?? '' ) ) );

		PromoRedemption::create( [
			'promo_code_id'     => $promo_id,
			'client_id'         => isset( $context['client_id'] ) ? (int) $context['client_id'] : null,
			'email'             => $email,
			'booking_id'        => isset( $context['booking_id'] ) ? (int) $context['booking_id'] : null,
			'client_package_id' => isset( $context['client_package_id'] ) ? (int) $context['client_package_id'] : null,
		] );
	}

	/**
	 * Returns true if the buyer has any non-cancelled bookings on file.
	 *
	 * Used to enforce "new clients only" promo codes. Resolves to a
	 * gg_clients.id via the provided $client_id, or by looking up the
	 * email on gg_clients.
	 *
	 * @param string $email     Normalized (lowercased, trimmed) email.
	 * @param int    $client_id Optional gg_clients.id shortcut.
	 */
	private static function has_prior_bookings( string $email, int $client_id = 0 ): bool {
		global $wpdb;

		if ( $client_id <= 0 ) {
			$client_id = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM %i
					 WHERE LOWER(email) = %s
					 ORDER BY id ASC LIMIT 1",
					DbTables::clients(),
					$email
				)
			);
		}

		if ( $client_id <= 0 ) {
			return false;
		}

		$has = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM %i
				 WHERE client_id = %d
				   AND status != 'cancelled'
				 LIMIT 1",
				DbTables::bookings(),
				$client_id
			)
		);

		return 1 === $has;
	}
}
