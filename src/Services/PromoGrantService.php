<?php
/**
 * Family Promo grant mechanism (Option A): one redemption, every member discounted.
 *
 * A multi-member family booking fires N independent, stateless /bookings calls
 * (one single-seat booking per household member). A naive "send promo_id on each"
 * would (a) call PromoCodeService::apply() N times → N redemptions, and (b)
 * re-run the gates N times → member 2+ fail once member 1's apply() trips the
 * limit. Option A instead validates the code ONCE for the whole order, issues a
 * server-stored, unforgeable, capped GRANT, and lets each per-member booking
 * spend one slot from it — re-deriving the discount server-side (never trusting
 * the client) and firing apply() exactly once.
 *
 * Security model (this is why Family Promo is its own PR — bundle-handshakes /
 * rules 67, 68, 82):
 *   - No client-trusted "skip the limit" flag. The grant is an opaque,
 *     server-stored capability keyed by an unguessable order id + a signed
 *     token (rule 63 hash_equals). The client cannot forge or inflate it.
 *   - Capped: `remaining` (server-side) limits discounted bookings to the
 *     member count; replays past the cap silently get full price.
 *   - One redemption: a single apply() guarded by the `applied` flag, fired on
 *     the first member to SETTLE (rule 67 — apply only after payment).
 *   - Limits intact: per_client_limit / uses_limit / new_clients_only are
 *     enforced once at issue() time (one order = one redemption), so a second
 *     order re-validates and is blocked.
 *   - The per-member booking still passes the rule-126 can_manage household
 *     gate, so a discount can never land on a non-member even if the client
 *     lies about member_count.
 *
 * Store: a WordPress transient per order. Sequential per-member booking makes
 * the read-modify-write low-risk; a SELECT … FOR UPDATE grant table would be
 * the hardened version (deferred — see CHANGELOG).
 *
 * @package GatherGrove\Booking
 */

declare(strict_types=1);

namespace GatherGrove\Booking\Services;

use GatherGrove\Booking\Utilities\Uuid;

defined( 'ABSPATH' ) || exit;

final class PromoGrantService {

	/** Transient key prefix for a stored grant. */
	private const PREFIX = 'gather_grove_promo_grant_';

	/** Grant lifetime — covers the sequential member bookings + 3DS round-trips. */
	private const TTL = 1800; // 30 minutes.

	/** Hard ceiling on members per order (mirrors the rule-130 group-size cap). */
	private const MAX_MEMBERS = 20;

	/**
	 * Validates a promo ONCE for a whole family order and stores a capped grant.
	 *
	 * Caller (PromoController) has already run PromoCodeService::validate() and
	 * confirmed it valid; this method only persists the order state + token.
	 *
	 * @param int    $promo_id          Resolved promo row id.
	 * @param int    $member_count      Members in the order (clamped 1..MAX_MEMBERS).
	 * @param float  $per_member_amount Pre-discount per-member amount (reference).
	 * @param int    $class_id          Class context (reference / restriction echo).
	 * @param string $buyer_email       The PAYER's email (redemption is theirs, rule 82).
	 * @param int    $buyer_client_id   The PAYER's gg_clients.id.
	 * @param int    $covered           Members the code covers (Seats per use) —
	 *                                  the grant's slots. Default: every member.
	 * @return array{order_id:string,token:string,signature:string}
	 */
	public static function issue(
		int $promo_id,
		int $member_count,
		float $per_member_amount,
		int $class_id,
		string $buyer_email,
		int $buyer_client_id,
		int $covered = 0
	): array {
		$member_count = max( 1, min( self::MAX_MEMBERS, $member_count ) );
		$covered      = $covered > 0 ? min( $covered, $member_count ) : $member_count;
		$order_id     = Uuid::generate();
		$signature    = self::signature( $order_id, $promo_id );

		set_transient(
			self::PREFIX . $order_id,
			[
				'promo_id'          => $promo_id,
				'member_count'      => $member_count,
				'covered'           => $covered,
				'remaining'         => $covered,
				'applied'           => false,
				'buyer_email'       => strtolower( trim( $buyer_email ) ),
				'buyer_client_id'   => $buyer_client_id,
				'per_member_amount' => $per_member_amount,
				'class_id'          => $class_id,
			],
			self::TTL
		);

		return [
			'order_id'  => $order_id,
			'signature' => $signature,
			'token'     => $order_id . '.' . $signature,
		];
	}

	/**
	 * Reserves one discount slot from a grant token.
	 *
	 * Verifies the signature, loads the stored order, and if a slot remains
	 * decrements it. Returns the grant data (incl. order_id + promo_id) on
	 * success, or null when the token is missing / forged / expired / exhausted
	 * — in which case the caller books at full price (no hard failure).
	 *
	 * @param string $token The "{order_id}.{signature}" string from the client.
	 * @return array|null Grant data with 'order_id' added, or null.
	 */
	public static function reserve( string $token ): ?array {
		$grant = self::load( $token );
		if ( null === $grant ) {
			return null;
		}

		if ( (int) $grant['remaining'] <= 0 ) {
			return null;
		}

		$grant['remaining'] = (int) $grant['remaining'] - 1;
		set_transient( self::PREFIX . $grant['order_id'], self::strip_order_id( $grant ), self::TTL );

		return $grant;
	}

	/**
	 * Claims the single apply() for an order, if not already claimed.
	 *
	 * Returns true exactly once per order (for the first settled member), so the
	 * caller fires PromoCodeService::apply() that one time. Subsequent calls
	 * return false (caller logs the promo_discount transaction but skips apply).
	 * Reloads the live transient each call so it sees a flag flipped by an
	 * earlier member in the same sequential order.
	 *
	 * @param string $order_id The grant order id.
	 * @return bool True if THIS caller should run apply().
	 */
	public static function claim_apply( string $order_id ): bool {
		$data = get_transient( self::PREFIX . $order_id );
		if ( ! is_array( $data ) || ! empty( $data['applied'] ) ) {
			return false;
		}

		$data['applied'] = true;
		set_transient( self::PREFIX . $order_id, $data, self::TTL );

		return true;
	}

	/**
	 * Loads + signature-verifies a grant from its token. Adds 'order_id' to the
	 * returned data. Null on any mismatch.
	 *
	 * @param string $token The "{order_id}.{signature}" string.
	 */
	private static function load( string $token ): ?array {
		$parts = explode( '.', $token, 2 );
		if ( 2 !== count( $parts ) ) {
			return null;
		}
		list( $order_id, $signature ) = $parts;

		$data = get_transient( self::PREFIX . $order_id );
		if ( ! is_array( $data ) || empty( $data['promo_id'] ) ) {
			return null;
		}

		$expected = self::signature( $order_id, (int) $data['promo_id'] );
		if ( ! hash_equals( $expected, $signature ) ) {
			return null;
		}

		$data['order_id'] = $order_id;
		return $data;
	}

	/**
	 * Tamper-evident signature binding the order id to its promo (rule 63).
	 */
	private static function signature( string $order_id, int $promo_id ): string {
		return wp_hash( $order_id . '|' . $promo_id . '|family_promo_grant' );
	}

	/**
	 * Strips the transient-only 'order_id' helper key before re-persisting.
	 */
	private static function strip_order_id( array $grant ): array {
		unset( $grant['order_id'] );
		return $grant;
	}
}
