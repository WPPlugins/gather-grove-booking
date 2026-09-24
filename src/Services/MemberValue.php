<?php
/**
 * MemberValue — what one member is worth, and who they are in Stripe.
 *
 * @gg-cross-plugin-facade Consumed by Gather Grove Pulse (Member Detail);
 *                         it has no caller inside this plugin by design.
 * @package GatherGrove\Booking
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

use GatherGrove\Booking\Services\Reports\DemoFilter;
use GatherGrove\Booking\Models\DbTables;

defined( 'ABSPATH' ) || exit;

/**
 * The two per-member financial reads the lifecycle layer needs.
 *
 * `pulse-spec-draft.md` §14 lists both as pre-1.0 readiness items Booking owes
 * Pulse — `stripe_customer_id` exposed via a repository, and a Stripe
 * lifetime-value query. Part 1's Member Detail header band shows LTV, so both
 * are Part 1 blockers rather than nice-to-haves.
 *
 * ## Why this is not `ReportsPage::client_lifetime_value()`
 *
 * That method already exists and looks like the answer. It is not: it returns
 * **all-time revenue divided by the number of clients who ever booked** — a
 * single studio-wide average, useful on a dashboard card and meaningless on one
 * person's record. Reusing it would have put the same number on every member's
 * profile. The query here is per-member and unrelated.
 *
 * ## 🚨 It takes a WP user ID, not a client ID
 *
 * The suite has two identifiers for a human and conflating them is a documented
 * way to corrupt reports: `client_id` is `gg_clients.id` (rule 35), while Pulse,
 * `Core\Activity\LastActivity` and every `gather_grove/activity` payload speak
 * **WP user IDs**. This class takes the user ID and resolves it, so a caller
 * holding a `member_id` cannot accidentally pass it where a `client_id` belongs
 * and silently read a different person's money.
 *
 * A member with no `gg_clients` row — someone who registered but never
 * transacted — resolves to `0.0` and `null`, not an error. That is a real and
 * common state, not a failure.
 *
 * ## Demo rows are excluded
 *
 * Every query carries {@see DemoFilter::clause()}. A studio that seeded the
 * showroom and has not torn it down would otherwise see demo transactions
 * inflate a real member's lifetime value — the same class of leak as the
 * schedule strip advertising showroom classes to real members.
 */
final class MemberValue {

	/**
	 * All-time completed revenue attributable to a member, in the store's
	 * currency.
	 *
	 * Counts the same transaction types the revenue reports count
	 * ({@see TransactionService::REVENUE_TYPES}), completed only, positive
	 * amounts only — so a refund does not read as income, and a pending
	 * charge does not count until it clears.
	 *
	 * @param int $user_id WP user ID.
	 * @return float 0.0 when the member has no client row or has never paid.
	 */
	public static function lifetime_value( int $user_id ): float {
		$client_id = self::client_id_for( $user_id );
		if ( $client_id <= 0 ) {
			return 0.0;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- table name from a constant-backed accessor; every value rides a placeholder.
		$total = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE( SUM( amount ), 0 ) FROM %i
				 WHERE FIND_IN_SET( type, %s )
				   AND status = 'completed'
				   AND amount > 0
				   AND client_id = %d AND ( %d = 1 OR is_demo = 0 )",
				DbTables::transactions(),
				implode( ',', TransactionService::REVENUE_TYPES ),
				$client_id,
				DemoFilter::flag()
			)
		);

		return (float) $total;
	}

	/**
	 * The member's Stripe customer ID, or null.
	 *
	 * ⚠ null means **"no Stripe customer on file"**, which is not the same as
	 * "never paid" — a studio taking cash at the desk has paying members with
	 * no Stripe record at all. Do not infer value from its absence; call
	 * {@see lifetime_value()} for that.
	 *
	 * @param int $user_id WP user ID.
	 */
	public static function stripe_customer_id( int $user_id ): ?string {
		$client_id = self::client_id_for( $user_id );
		if ( $client_id <= 0 ) {
			return null;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery -- table name from a constant-backed accessor; the value rides a placeholder.
		$value = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT stripe_customer_id FROM %i WHERE id = %d',
				DbTables::clients(),
				$client_id
			)
		);

		return is_string( $value ) && '' !== $value ? $value : null;
	}

	/**
	 * Both reads in one round trip, shaped for the Member Detail header band.
	 *
	 * @param int $user_id WP user ID.
	 * @return array{user_id:int, client_id:int, lifetime_value:float, stripe_customer_id:?string}
	 */
	public static function profile( int $user_id ): array {
		$client_id = self::client_id_for( $user_id );

		return array(
			'user_id'            => $user_id,
			'client_id'          => $client_id,
			'lifetime_value'     => $client_id > 0 ? self::lifetime_value( $user_id ) : 0.0,
			'stripe_customer_id' => $client_id > 0 ? self::stripe_customer_id( $user_id ) : null,
		);
	}

	/**
	 * Resolves a WP user ID to its `gg_clients.id`.
	 *
	 * Read-only on purpose — this must never call
	 * {@see ClientService::get_or_create()}. Asking what a member is worth is
	 * not a reason to mint them a client record, and a lifecycle sweep running
	 * over every user would otherwise create rows for the whole site.
	 *
	 * @param int $user_id WP user ID.
	 * @return int 0 when the user has no client row.
	 */
	private static function client_id_for( int $user_id ): int {
		if ( $user_id <= 0 ) {
			return 0;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery -- table name from a constant-backed accessor; the value rides a placeholder.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE user_id = %d LIMIT 1',
				DbTables::clients(),
				$user_id
			)
		);
	}
}
