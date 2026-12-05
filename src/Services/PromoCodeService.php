<?php
/**
 * Promo code validation and application service.
 *
 * Validates promo codes against context, limits, and expiry.
 * apply() increments the usage counter and records a redemption row —
 * call ONLY after successful payment. hold() puts a use ON HOLD for money
 * billed later (counts toward limits, not as a use); redeem / release
 * settle it when the bill is paid or dropped.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Models\PromoCode;
use GatherGrove\Booking\Models\PromoRedemption;
use GatherGrove\Booking\Utilities\CurrencyHelper;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\Logger;

final class PromoCodeService {

	/** validate() context for 1:1 service (appointment) bookings (#181). */
	public const CONTEXT_APPOINTMENTS = 'appointments';

	/**
	 * validate() context for a whole-course enrollment bought on the course
	 * panel (1.218.0, POST /enrollments/purchase). The class limit is checked
	 * against the course's class, exactly like a drop-in; a code locked to
	 * packages (`package_ids`) never applies, because no package is bought.
	 */
	public const CONTEXT_COURSES = 'courses';

	/**
	 * Validates a promo code for a given purchase context and amount.
	 *
	 * Per-client-limit and new-clients-only gates require $email. When $email
	 * is blank both gates are skipped — callers must pass the buyer's email
	 * for acquisition-style codes to behave correctly.
	 *
	 * Context 'appointments' (1:1 services, #181) — the applicability rule:
	 * a code applies to an appointment when its applies_to is 'all' or a set
	 * containing 'appointments' AND it carries no class restriction. Class restrictions
	 * are a targeting model over ggrove_class posts (rule 72); an appointment
	 * has no class, so a code scoped to "Yoga Basics only" is treated as NOT
	 * valid for appointments rather than silently matching everything. A
	 * category limit applies to EVERY type a code covers (AND, rule 170), so
	 * "Drop-in + Appointments + Ceramics" works on Ceramics drop-ins only.
	 * There is no per-service restriction yet; $class_id is ignored here.
	 *
	 * applies_to may be a set of purchase types ("dropin,packages", rule 170);
	 * $context is the single type of THIS purchase.
	 *
	 * @param string $code            The promo code entered by the user.
	 * @param string $context         Purchase context: 'dropin' | 'packages' | 'memberships' | 'appointments' | 'courses'.
	 * @param float  $original_amount The original price before discount.
	 * @param int    $class_id        Optional session class for restriction checks.
	 * @param string $email           Buyer email (logged-in user's email or guest input).
	 * @param int    $client_id       Optional gg_clients.id for the buyer (fallback if email blank).
	 * @param int    $quantity        Number of spots in this order (group_size for a group
	 *                                booking, member_count for a family order, else 1). Gates
	 *                                group-discount codes that require a minimum quantity.
	 * @param int    $package_id      The ggrove_package being bought, on the package /
	 *                                membership / enrollment rails. Gates a code whose
	 *                                restrictions carry `package_ids` (1.164.0) — see the
	 *                                package-restriction block below. 0 on every non-package
	 *                                context, which is exactly what refuses a
	 *                                package-scoped code there.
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
		int    $quantity  = 1,
		int    $package_id = 0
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

		// Uses on hold (an outstanding invoice / pay-at-the-door booking) are
		// spoken for, so they count toward the limit too (promo holds).
		if ( null !== $promo->uses_limit && (int) $promo->uses_count + (int) ( $promo->held_count ?? 0 ) >= (int) $promo->uses_limit ) {
			return [ 'valid' => false, 'message' => __( 'This promo code has reached its usage limit.', 'gather-grove-booking' ) ];
		}

		// applies_to is 'all' or a SET of purchase types (rule 170) — read only
		// through PromoCode::applies_to_context(), never compared as a string.
		if ( ! PromoCode::applies_to_context( (string) ( $promo->applies_to ?? '' ), $context ) ) {
			return [ 'valid' => false, 'message' => __( 'This promo code is not valid for this purchase type.', 'gather-grove-booking' ) ];
		}

		$normalized_email = strtolower( trim( $email ) );

		// Per-client usage limit — enforceable when we know the buyer's client
		// or have an email. Counted by client_id OR email (rule 211), so a
		// member who changed their address does not start over.
		if ( isset( $promo->per_client_limit )
			&& null !== $promo->per_client_limit
			&& (int) $promo->per_client_limit > 0
			&& ( '' !== $normalized_email || $client_id > 0 )
		) {
			// 'year' (1.178.0) counts only this calendar year's redemptions,
			// in the studio's timezone — a birthday code usable once a year.
			$per_year = PromoCode::PERIOD_YEAR === PromoCode::sanitize_period( $promo->per_client_period ?? '' );
			$prior    = PromoRedemption::count_by_code_and_email(
				(int) $promo->id,
				$normalized_email,
				$per_year ? self::studio_year_start_utc() : '',
				max( 0, $client_id )
			);
			if ( $prior >= (int) $promo->per_client_limit ) {
				return [
					'valid'   => false,
					'reason'  => 'per_client_limit',
					'message' => $per_year
						? __( 'You have already used this promo code the maximum number of times this year.', 'gather-grove-booking' )
						: __( 'You have already used this promo code the maximum number of times.', 'gather-grove-booking' ),
				];
			}
		}

		// Birthday-month-only gate (1.178.0, docs/birthday-month-spec.md): the
		// code works only for a client whose birthday month is the studio's
		// current month. This is what makes one shared "free birthday class"
		// code safe to publish — passed to a friend, it does nothing unless it
		// is their birthday month too. Keyed on the resolved client only, never
		// on a typed email: an email lookup would let anyone probe a stranger's
		// birth month from the checkout form. A signed-out preview therefore
		// has no month and is told to sign in (PromoController).
		if ( ! empty( $promo->birthday_month_only ) ) {
			$month = BirthdayMonth::for_client( $client_id );
			if ( null === $month || BirthdayMonth::current_month() !== $month ) {
				return [
					'valid'   => false,
					'reason'  => 'birthday_month',
					'message' => null === $month
						? __( 'This code works during your birthday month — add your birthday month to your account to use it.', 'gather-grove-booking' )
						: __( 'This code works during your birthday month.', 'gather-grove-booking' ),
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
					'reason'  => 'new_clients_only',
					'message' => __( 'This promo code is only valid for new clients.', 'gather-grove-booking' ),
				];
			}
		}

		// Class / category restrictions (rule 72; applied below — rule 170).
		$restrictions = null;
		if ( ! empty( $promo->restrictions ) ) {
			$decoded = json_decode( $promo->restrictions, true );
			if ( is_array( $decoded ) && ! empty( $decoded ) ) {
				$restrictions = $decoded;
			}
		}

		// Package restrictions (1.164.0): `package_ids` locks a code to specific
		// ggrove_package posts — the enrollment rails' equivalent of class_ids,
		// and what makes a single-product code ("$500 off the facilitator
		// training") safe to hand out. It is checked BEFORE the appointment and
		// class branches so the answer never depends on their class-shaped
		// logic, and it is deliberately absolute: a code carrying package_ids
		// is valid ONLY on a package purchase whose id is listed. Every other
		// context arrives with $package_id = 0, which is not in any list, so a
		// drop-in / membership / appointment purchase is refused here.
		$package_ids = [];
		if ( null !== $restrictions
			&& ! empty( $restrictions['package_ids'] )
			&& is_array( $restrictions['package_ids'] )
		) {
			$package_ids = array_values( array_filter( array_map( 'intval', $restrictions['package_ids'] ) ) );
		}
		if ( ! empty( $package_ids ) && ! in_array( $package_id, $package_ids, true ) ) {
			return [
				'valid'   => false,
				'reason'  => 'package_restricted',
				'message' => __( 'This promo code is not valid for this purchase.', 'gather-grove-booking' ),
			];
		}

		// Appointments (#181): a class-restricted code never applies to a 1:1
		// service — see the docblock. Checked before the class_id branch so the
		// class_id=0 skip can't let a class-scoped code through.
		if ( self::CONTEXT_APPOINTMENTS === $context && null !== $restrictions ) {
			return [
				'valid'   => false,
				'message' => __( 'This promo code is limited to specific classes and cannot be used for appointments.', 'gather-grove-booking' ),
			];
		}

		// Class / category limit (rule 170) — combines with applies_to by AND:
		// "Class packs + Ceramics" is a Ceramics class pack, nothing else.
		//   - a drop-in (or an enrollment-mode class) is checked against the
		//     class being booked;
		//   - a pack / membership purchase is checked against the PACKAGE: it
		//     qualifies when every class it can be used for is inside the code's
		
		//     pack therefore never picks up a Ceramics-only code.
		// A code that also lists packages (`package_ids`) lets that list answer
		// the package rail. With neither a class nor a package in hand (a
		// preview that sent neither) the check is skipped, as it always was;
		// every server-side purchase path passes one of the two.
		if ( null !== $restrictions && self::has_class_scope( $restrictions ) ) {
			$is_package_purchase = $package_id > 0 && in_array( $context, [ 'packages', 'memberships' ], true );
			if ( $is_package_purchase ) {
				
				
				
				// a free build has no packages to buy anyway.
				// An explicit package list (1.164.0) already answered the package
				// rail above, so only a code WITHOUT one is checked here.
				
			} elseif ( $class_id > 0 && ! self::restrictions_match_class( $restrictions, $class_id ) ) {
				return [
					'valid'   => false,
					'message' => __( 'This promo code is not valid for this class.', 'gather-grove-booking' ),
				];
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
			self::discount_for_order( $promo, $original_amount, max( 1, $quantity ), $context )
		);
	}

	/**
	 * How many of an order's seats one use of this code covers. A seat is a
	 * person: the group's spots, a family order's members, added seats —
	 * governed by Seats per use. On the `packages` context a unit is a PACK
	 * (a variable-quantity pack, packs bought for someone in a quantity), and
	 * the code's own "On packs" choice governs instead (rule 185): one pack,
	 * or every pack in the order. Seats per use never caps packs.
	 *
	 * @return array{seats_total:int, seats_covered:int, seats_full_price:int, seats_per_use:?int, pack_scope:string}
	 */
	public static function seat_coverage( object $promo, int $quantity, string $context = '' ): array {
		$quantity   = max( 1, $quantity );
		$cap        = PromoCode::seats_cap( $promo );
		$pack_scope = PromoCode::pack_scope( $promo );
		if ( 'packages' === $context ) {
			$covered = PromoCode::PACK_SCOPE_ALL === $pack_scope ? $quantity : 1;
		} else {
			$covered = null === $cap ? $quantity : min( $quantity, $cap );
		}

		return [
			'seats_total'      => $quantity,
			'seats_covered'    => $covered,
			'seats_full_price' => $quantity - $covered,
			'seats_per_use'    => $cap,
			'pack_scope'       => $pack_scope,
		];
	}

	/**
	 * The discount on a whole order of $quantity equal units priced
	 * $order_amount together, honouring the code's Seats per use (people) or,
	 * on the `packages` context, its "On packs" choice: the code discounts
	 * the covered units' share and the rest pay full price (never refused).
	 * With every unit covered this is exactly compute_discount() on the whole
	 * amount — what every code did before these limits. A tiered code still
	 * picks its band from the whole order's size.
	 *
	 * Every rail goes through validate(), which calls this, so the cap is
	 * applied server-side wherever a code is used (rule 68).
	 *
	 * @return array<string, mixed> compute_discount()'s keys (discount and
	 *                              final_amount for the WHOLE order) plus
	 *                              seat_coverage()'s, `discountable_amount`
	 *                              and `seats_note` ('' when every unit is
	 *                              covered).
	 */
	public static function discount_for_order( object $promo, float $order_amount, int $quantity, string $context = '' ): array {
		$coverage = self::seat_coverage( $promo, $quantity, $context );
		$all      = $coverage['seats_covered'] >= $coverage['seats_total'];
		$base     = $all
			? $order_amount
			: round( $order_amount * $coverage['seats_covered'] / $coverage['seats_total'], 2 );

		$math     = self::compute_discount( $promo, $base, $coverage['seats_total'] );
		$discount = min( (float) $math['discount'], $order_amount );

		return array_merge(
			$math,
			$coverage,
			[
				'discount'            => $discount,
				'final_amount'        => max( 0.0, $order_amount - $discount ),
				'discountable_amount' => $base,
				'seats_note'          => self::seats_note( $coverage['seats_covered'], $coverage['seats_total'], $context ),
			]
		);
	}

	/**
	 * "Code covers 1 of 3 seats — 2 at full price.", or '' when the code
	 * covers the whole order. On a pack order the units are packs: "Code
	 * covers 1 of 3 packs — 2 at full price."
	 */
	public static function seats_note( int $covered, int $total, string $context = '' ): string {
		if ( $covered >= $total ) {
			return '';
		}
		$full = $total - $covered;

		if ( 'packages' === $context ) {
			return sprintf(
				/* translators: 1: packs the code covers, 2: packs in the order, 3: packs at full price. */
				__( 'Code covers %1$d of %2$d packs — %3$d at full price.', 'gather-grove-booking' ),
				$covered,
				$total,
				$full
			);
		}

		return sprintf(
			// The order always has 2+ seats here (some are not covered).
			/* translators: 1: seats the code covers, 2: seats in the order, 3: seats paying full price. */
			__( 'Code covers %1$d of %2$d seats — %3$d at full price.', 'gather-grove-booking' ),
			$covered,
			$total,
			$full
		);
	}

	/**
	 * Whether a decoded restrictions blob limits WHICH CLASSES a code covers
	 * (as opposed to carrying only `package_ids`, which has its own gate).
	 *
	 * @param array<string,mixed> $restrictions Decoded restrictions JSON.
	 */
	public static function has_class_scope( array $restrictions ): bool {
		if ( ClassTargeting::is_unified_shape( $restrictions ) ) {
			return ! ClassTargeting::from_array( $restrictions )->is_unrestricted();
		}
		// Legacy {class_ids, term_ids, taxonomy} shape.
		return ! empty( $restrictions['class_ids'] )
			|| ( ! empty( $restrictions['term_ids'] ) && ! empty( $restrictions['taxonomy'] ) );
	}

	/**
	 * Whether one class is inside a code's class / category limit. The unified
	 * include/exclude model (rule 72 — the same ClassTargeting packages and
	 * memberships use; a category limit includes its subcategories) or, for a
	 * never-re-saved older code, the legacy
	 * {class_ids, term_ids, taxonomy} shape (kept verbatim so Type/Level codes
	 * keep enforcing until re-saved).
	 *
	 * @param array<string,mixed> $restrictions Decoded restrictions JSON.
	 * @param int                 $class_id     ggrove_class post ID.
	 */
	public static function restrictions_match_class( array $restrictions, int $class_id ): bool {
		if ( $class_id <= 0 ) {
			return false;
		}
		if ( ClassTargeting::is_unified_shape( $restrictions ) ) {
			return ClassTargeting::from_array( $restrictions )->matches( $class_id );
		}

		if ( ! empty( $restrictions['class_ids'] ) && is_array( $restrictions['class_ids'] )
			&& in_array( $class_id, array_map( 'intval', $restrictions['class_ids'] ), true ) ) {
			return true;
		}

		if ( ! empty( $restrictions['term_ids'] ) && ! empty( $restrictions['taxonomy'] )
			&& is_array( $restrictions['term_ids'] ) ) {
			$taxonomy    = sanitize_key( (string) $restrictions['taxonomy'] );
			$class_terms = wp_get_post_terms( $class_id, $taxonomy, [ 'fields' => 'ids' ] );
			if ( is_array( $class_terms )
				&& array_intersect( array_map( 'intval', $restrictions['term_ids'] ), self::with_ancestors( $class_terms, $taxonomy ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * A class's term IDs plus every ancestor of each, so a limit on a parent
	 * category covers its subcategories: a "Wheel Throwing" class (child of
	 * Ceramics) is inside a Ceramics limit, while a plain-Ceramics class is NOT
	 * inside a Wheel Throwing limit. The same cascade ClassTargeting::matches()
	 * applies to the unified shape (1.33.1), which is equivalent to expanding
	 * the code's terms with their descendants. get_ancestors() is [] for a flat
	 * taxonomy; WordPress caches the term hierarchy per request.
	 *
	 * @param array<mixed> $term_ids Term IDs a class is tagged with.
	 * @return int[]
	 */
	private static function with_ancestors( array $term_ids, string $taxonomy ): array {
		$ids = array_map( 'intval', $term_ids );
		foreach ( $ids as $term_id ) {
			$ancestors = get_ancestors( $term_id, $taxonomy, 'taxonomy' );
			if ( is_array( $ancestors ) ) {
				foreach ( $ancestors as $ancestor_id ) {
					$ids[] = (int) $ancestor_id;
				}
			}
		}
		return array_values( array_unique( $ids ) );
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
	 * @param array $context  Optional: email, client_id, booking_id, client_package_id,
	 *                        enrollment_id (a whole-course enrollment, 1.218.0).
	 * @return bool False when the code was already at its uses_limit (audit B11).
	 */
	public static function apply( int $promo_id, array $context = [] ): bool {
		if ( ! PromoCode::increment_uses( $promo_id ) ) {
			// Lost the race: validate() passed for every concurrent buyer but
			// the code had no uses left by the time this one settled. The
			// discount has already been honoured on the charge; the counter
			// is exact and no redemption row is written (audit B11).
			Logger::warning( 'PromoCodeService::apply — code at its uses_limit at settle time; redemption not recorded', [
				'promo_id'          => $promo_id,
				'client_id'         => (int) ( $context['client_id'] ?? 0 ),
				'booking_id'        => (int) ( $context['booking_id'] ?? 0 ),
				'client_package_id' => (int) ( $context['client_package_id'] ?? 0 ),
				'enrollment_id'     => (int) ( $context['enrollment_id'] ?? 0 ),
			] );
			return false;
		}

		$email = strtolower( trim( (string) ( $context['email'] ?? '' ) ) );

		PromoRedemption::create( [
			'promo_code_id'     => $promo_id,
			'client_id'         => isset( $context['client_id'] ) ? (int) $context['client_id'] : null,
			'email'             => $email,
			'booking_id'        => isset( $context['booking_id'] ) ? (int) $context['booking_id'] : null,
			'client_package_id' => isset( $context['client_package_id'] ) ? (int) $context['client_package_id'] : null,
			'enrollment_id'     => isset( $context['enrollment_id'] ) ? (int) $context['enrollment_id'] : null,
		] );

		self::announce_used( $promo_id, $context );

		return true;
	}

	/**
	 * A use of a code became real (apply(), or a held use paid). Course
	 * gifts (rule 253) listen: their card is redeemed when its code is used.
	 *
	 * @param int                  $promo_id The promo code row ID.
	 * @param array<string, mixed> $context  apply()'s context, when known.
	 */
	private static function announce_used( int $promo_id, array $context = [] ): void {
		/**
		 * A promo code was used (counted in uses_count).
		 *
		 * @param int   $promo_id The promo code id.
		 * @param array $context  email, client_id, booking_id, client_package_id, enrollment_id.
		 */
		do_action( 'gather_grove_booking_promo_used', $promo_id, $context );
	}

	/**
	 * Puts one use of a code ON HOLD for money billed later (promo holds) — an
	 * invoiced membership, a pay-at-the-door booking, a "book now, pay later"
	 * booking against studio credit. The hold counts toward uses_limit and the
	 * buyer's per-client limit at once, so a limited code cannot be oversold
	 * while bills are out, but it is not a use (uses_count, Reports) until
	 * the bill is paid — redeem_held_for_booking() / redeem_held_for_package()
	 * — and it is handed back if the bill is dropped (release_for_booking() /
	 * release_held_for_package()).
	 *
	 * @param int    $promo_id The promo code row ID.
	 * @param array  $context  Same keys as apply().
	 * @param string $reason   PromoRedemption::HOLD_* — why the money is outstanding.
	 * @return int The held redemption row id; 0 when the code was already at its limit.
	 */
	public static function hold( int $promo_id, array $context, string $reason ): int {
		if ( ! PromoCode::reserve_hold( $promo_id ) ) {
			Logger::warning( 'PromoCodeService::hold — code at its uses_limit; hold not recorded', [
				'promo_id'          => $promo_id,
				'reason'            => $reason,
				'booking_id'        => (int) ( $context['booking_id'] ?? 0 ),
				'client_package_id' => (int) ( $context['client_package_id'] ?? 0 ),
			] );
			return 0;
		}

		return PromoRedemption::create( [
			'promo_code_id'     => $promo_id,
			'client_id'         => isset( $context['client_id'] ) ? (int) $context['client_id'] : null,
			'email'             => strtolower( trim( (string) ( $context['email'] ?? '' ) ) ),
			'booking_id'        => isset( $context['booking_id'] ) ? (int) $context['booking_id'] : null,
			'client_package_id' => isset( $context['client_package_id'] ) ? (int) $context['client_package_id'] : null,
			'enrollment_id'     => isset( $context['enrollment_id'] ) ? (int) $context['enrollment_id'] : null,
			'status'            => PromoRedemption::STATUS_HELD,
			'hold_reason'       => $reason,
		] );
	}

	/**
	 * A held use becomes a real one — the bill was paid. Idempotent: only the
	 * call that moves the row from `held` moves the counter.
	 */
	public static function redeem_held( int $redemption_id, int $promo_id ): bool {
		if ( ! PromoRedemption::transition( $redemption_id, PromoRedemption::STATUS_HELD, PromoRedemption::STATUS_REDEEMED ) ) {
			return false;
		}
		PromoCode::convert_hold( $promo_id );
		self::announce_used( $promo_id );
		return true;
	}

	/**
	 * Hands a held or redeemed use back. Idempotent per row.
	 */
	public static function release_redemption( int $redemption_id, int $promo_id, string $from ): bool {
		if ( ! in_array( $from, [ PromoRedemption::STATUS_HELD, PromoRedemption::STATUS_REDEEMED ], true )
			|| ! PromoRedemption::transition( $redemption_id, $from, PromoRedemption::STATUS_RELEASED )
		) {
			return false;
		}
		if ( PromoRedemption::STATUS_HELD === $from ) {
			PromoCode::drop_hold( $promo_id );
		} else {
			PromoCode::decrement_uses( $promo_id );
			/**
			 * A counted use of a promo code was handed back.
			 *
			 * @param int $promo_id The promo code id.
			 */
			do_action( 'gather_grove_booking_promo_released', $promo_id );
		}
		return true;
	}

	/**
	 * The booking's bill was paid (staff marked a pay-at-the-door booking
	 * paid): every use held against it becomes real. No-op without a hold.
	 *
	 * @return int How many holds were redeemed.
	 */
	public static function redeem_held_for_booking( int $booking_id ): int {
		$done = 0;
		foreach ( PromoRedemption::live_for_booking( $booking_id ) as $row ) {
			if ( PromoRedemption::STATUS_HELD === (string) $row->status
				&& self::redeem_held( (int) $row->id, (int) $row->promo_code_id )
			) {
				++$done;
			}
		}
		return $done;
	}

	/**
	 * A membership's first invoice was paid: its held code becomes a use.
	 *
	 * @return int How many holds were redeemed.
	 */
	public static function redeem_held_for_package( int $client_package_id ): int {
		$done = 0;
		foreach ( PromoRedemption::live_for_package( $client_package_id ) as $row ) {
			if ( PromoRedemption::STATUS_HELD === (string) $row->status
				&& self::redeem_held( (int) $row->id, (int) $row->promo_code_id )
			) {
				++$done;
			}
		}
		return $done;
	}

	/**
	 * A membership's first invoice was voided / marked uncollectible, or the
	 * membership ended before it was paid: its held code is handed back. A
	 * code already redeemed (the invoice WAS paid) is left alone.
	 *
	 * @return int How many holds were released.
	 */
	public static function release_held_for_package( int $client_package_id ): int {
		$done = 0;
		foreach ( PromoRedemption::live_for_package( $client_package_id ) as $row ) {
			if ( PromoRedemption::STATUS_HELD === (string) $row->status
				&& self::release_redemption( (int) $row->id, (int) $row->promo_code_id, PromoRedemption::STATUS_HELD )
			) {
				++$done;
			}
		}
		if ( $done > 0 ) {
			Logger::info( 'PromoCodeService::release_held_for_package — held code handed back', [
				'client_package_id' => $client_package_id,
				'released'          => $done,
			] );
		}
		return $done;
	}

	/**
	 * A payer's studio credit is back at zero or above — what they owed on
	 * "book now, pay later" bookings has been paid — so every code held on
	 * those bookings becomes a use. Called by BalanceService after each
	 * credit that leaves the balance non-negative; a no-op (one SELECT) when
	 * nothing is held.
	 *
	 * @return int How many holds were redeemed.
	 */
	public static function redeem_held_credit_for_payer( int $payer_client_id ): int {
		$done = 0;
		foreach ( PromoRedemption::held_credit_for_payer( $payer_client_id ) as $row ) {
			if ( self::redeem_held( (int) $row->id, (int) $row->promo_code_id ) ) {
				++$done;
			}
		}
		return $done;
	}

	/**
	 * Why a booking's money is still outstanding — the hold reason a code on
	 * it takes — or '' when it is settled and the code counts now:
	 *
	 *   - owed at the door (PayAtDoor: pay at the door, or Venmo / Zelle /
	 *     other the booker will send) → HOLD_AT_DOOR, redeemed when staff mark
	 *     it paid;
	 *   - paid from studio credit that went below zero ("book now, pay
	 *     later") → HOLD_CREDIT, redeemed when the payer's credit is back at
	 *     zero or above;
	 *   - anything else (free, credit that covered it, a card that charged) → ''.
	 */
	public static function booking_hold_reason( int $booking_id ): string {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, payment_method, payment_status FROM %i WHERE id = %d',
				DbTables::bookings(),
				$booking_id
			)
		);
		if ( ! $row ) {
			return '';
		}
		if ( PayAtDoor::is_owed( $row ) ) {
			return PromoRedemption::HOLD_AT_DOOR;
		}
		if ( 'balance' === (string) $row->payment_method && BalanceService::booking_overdrawn( $booking_id ) ) {
			return PromoRedemption::HOLD_CREDIT;
		}
		// Invoiced and not yet paid (added seats paid by invoice, rule 182):
		// redeemed when the invoice is paid (AddSeatsInvoice::settle()),
		// released when the seats are cancelled or the invoice voided.
		if ( 'invoice' === (string) $row->payment_method && 'pending' === (string) $row->payment_status ) {
			return PromoRedemption::HOLD_INVOICE;
		}
		return '';
	}

	/**
	 * The one refusal every checkout rail sends when the code it was given
	 * does not validate (or no longer exists): 400 `gg_promo_invalid` with
	 * validate()'s own message — sent BEFORE anything is charged, created or
	 * subscribed, so the buyer can remove the code and try again. A rail
	 * never drops a bad code and charges full price behind the buyer's back.
	 *
	 * @param array<string, mixed>|null $result validate()'s answer; null when the code row is gone.
	 */
	public static function refusal( ?array $result ): \WP_Error {
		return new \WP_Error(
			'gg_promo_invalid',
			(string) ( $result['message'] ?? __( 'Invalid promo code.', 'gather-grove-booking' ) ),
			[ 'status' => 400 ]
		);
	}

	/**
	 * Records a code against a booking whose money has settled (rule 67): the
	 * redemption (uses_count + the gg_promo_redemptions row, via apply()) and
	 * the negative `promo_discount` ledger row (rule 69).
	 *
	 * The ONE writer for a booking's code — the drop-in rail when nothing is
	 * left to confirm (free after the code, studio credit, pay later, a card
	 * already confirmed) and the payment_intent.succeeded webhook for a card
	 * confirmed in the browser (record_booking_promo_from_intent()). A card
	 * booking is never counted when its PaymentIntent is minted: an abandoned
	 * or declined card must not spend a use (1.223.0).
	 *
	 * Idempotent per booking: the ledger row is the marker, so a webhook
	 * redelivery or a resubmit cannot count the code twice.
	 *
	 * Promo holds: a booking whose money is still outstanding (owed at the
	 * door, or "book now, pay later" against credit — booking_hold_reason())
	 * HOLDS the code instead; it becomes a use when the bill is paid. The
	 * promo_discount row is written either way — the price WAS discounted —
	 * and Reports count it only once its redemption is redeemed.
	 *
	 * Family Promo (Option A): with a grant order id, every member's booking
	 * logs its own discount, but apply() fires once per order — claimed by the
	 * first member to settle (PromoGrantService::claim_apply()).
	 *
	 * @param int    $booking_id       The booking the code discounted.
	 * @param int    $ledger_client_id Client the promo_discount row is booked to (the booked client).
	 * @param int    $promo_id         The code.
	 * @param float  $discount         The discount honoured on this booking.
	 * @param string $email            The BUYER's email (rule 82).
	 * @param int    $buyer_client_id  The buyer's gg_clients.id.
	 * @param string $grant_order_id   Family grant order id, '' for a single booking.
	 * @return bool True when this call recorded it; false when there was nothing to do.
	 */
	public static function record_booking_promo(
		int $booking_id,
		int $ledger_client_id,
		int $promo_id,
		float $discount,
		string $email,
		int $buyer_client_id,
		string $grant_order_id = ''
	): bool {
		global $wpdb;

		if ( $booking_id <= 0 || $promo_id <= 0 ) {
			return false;
		}

		$already = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE booking_id = %d AND type = 'promo_discount' LIMIT 1",
				DbTables::transactions(),
				$booking_id
			)
		);
		if ( $already > 0 ) {
			return false;
		}

		if ( '' === $grant_order_id || PromoGrantService::claim_apply( $grant_order_id ) ) {
			$context = [
				'email'      => $email,
				'client_id'  => $buyer_client_id,
				'booking_id' => $booking_id,
			];
			// Money still outstanding (pay at the door, book now / pay later):
			// the code is held, not used, until it is paid (promo holds).
			$hold_reason = self::booking_hold_reason( $booking_id );
			if ( '' !== $hold_reason ) {
				self::hold( $promo_id, $context, $hold_reason );
			} else {
				self::apply( $promo_id, $context );
			}
		}

		$promo = PromoCode::find_by_id( $promo_id );
		TransactionService::log(
			'promo_discount',
			max( 0, $ledger_client_id ),
			-round( $discount, 2 ),
			[
				'booking_id'  => $booking_id,
				'description' => 'Promo: ' . ( $promo ? $promo->code : '' ),
			]
		);

		return true;
	}

	/**
	 * The PaymentIntent metadata that carries a booking's code to the settle
	 * webhook (string-only, as Stripe requires). Empty when no code applied.
	 *
	 * Keys are `gg_promo_*` so they never collide with a rail's own metadata
	 * (`gg_client_id` on an appointment intent is the BOOKED client, not the
	 * buyer who used the code).
	 *
	 * @return array<string, string>
	 */
	public static function booking_intent_metadata( int $promo_id, float $discount, string $email, int $buyer_client_id, string $grant_order_id = '' ): array {
		if ( $promo_id <= 0 ) {
			return [];
		}

		$meta = [
			'gg_promo_id'        => (string) $promo_id,
			'gg_promo_discount'  => (string) round( $discount, 2 ),
			'gg_promo_email'     => strtolower( trim( $email ) ),
			'gg_promo_client_id' => (string) max( 0, $buyer_client_id ),
		];
		if ( '' !== $grant_order_id ) {
			$meta['gg_promo_grant'] = $grant_order_id;
		}

		return $meta;
	}

	/**
	 * Records the code a settled booking PaymentIntent carries in its metadata
	 * (booking_intent_metadata()). Called by the payment_intent.succeeded
	 * webhook once the booking is marked paid. No-op without a code.
	 *
	 * @param array<string, mixed> $metadata The intent's metadata.
	 */
	public static function record_booking_promo_from_intent( int $booking_id, int $ledger_client_id, array $metadata ): bool {
		$promo_id = absint( $metadata['gg_promo_id'] ?? 0 );
		if ( $promo_id <= 0 ) {
			return false;
		}

		return self::record_booking_promo(
			$booking_id,
			$ledger_client_id,
			$promo_id,
			(float) ( $metadata['gg_promo_discount'] ?? 0 ),
			sanitize_email( (string) ( $metadata['gg_promo_email'] ?? '' ) ),
			absint( $metadata['gg_promo_client_id'] ?? 0 ),
			sanitize_text_field( (string) ( $metadata['gg_promo_grant'] ?? '' ) )
		);
	}

	/**
	 * Releases the use(s) recorded against a booking: each live row (held or
	 * redeemed) is marked `released` and its code gets the slot back — a held
	 * one off held_count, a redeemed one off uses_count. The row is kept for
	 * the audit trail.
	 *
	 * Called from the cancellation core for a booking that was never paid
	 * (pay at the door, or a card booking created before 1.223.0 that counted
	 * its code when the PaymentIntent was minted), when studio credit is handed
	 * back, and from the refund paths. Idempotent: a booking with nothing live
	 * is a no-op.
	 *
	 * @param int $booking_id
	 * @return int Number of uses released.
	 */
	public static function release_for_booking( int $booking_id ): int {
		$released = [];
		foreach ( PromoRedemption::live_for_booking( $booking_id ) as $row ) {
			if ( self::release_redemption( (int) $row->id, (int) $row->promo_code_id, (string) $row->status ) ) {
				$released[] = (int) $row->promo_code_id;
			}
		}

		if ( ! empty( $released ) ) {
			Logger::info( 'PromoCodeService::release_for_booking — redemption released', [
				'booking_id' => $booking_id,
				'promo_ids'  => $released,
			] );
		}

		return count( $released );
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

	/**
	 * Jan 1 00:00 of the current year in the studio's timezone, as a UTC
	 * 'Y-m-d H:i:s' — the lower bound for a per-calendar-year limit.
	 */
	public static function studio_year_start_utc(): string {
		$local = DateTimeHelper::site_local_date( 'Y' ) . '-01-01 00:00:00';
		return DateTimeHelper::format_for_db(
			DateTimeHelper::local_to_utc( $local, DateTimeHelper::get_site_timezone() )
		);
	}
}
