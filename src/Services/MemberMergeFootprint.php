<?php
/**
 * Booking's answer when another plugin asks whether a duplicate account can
 * be merged away.
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

use GatherGrove\Booking\Models\Booking;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\PublicApi\Household;

defined( 'ABSPATH' ) || exit;

/**
 * Answers the suite's member-merge footprint contract (rule 197):
 *
 * - `gather_grove/member/merge_blockers` — `( array $blockers, int
 *   $duplicate_id, int $keeper_id ): array`. Booking appends one entry when
 *   the DUPLICATE (the account that would be deleted) has a client record.
 * - `gather_grove/member/merge_responders` — Booking adds its slug, so the
 *   asking plugin can tell "nothing to say" from "not listening".
 *
 * ## 🚨 Why a client record blocks, whatever it holds
 *
 * The client row carries the person's identity in Booking: household links,
 * the Stripe customer, the children, the bookings, memberships and payments.
 * The WP user is just a login. Deleting the duplicate would set the row's
 * `user_id` to NULL (`UserSyncService::on_user_deleted()`), cutting the person
 * off from it. On Inspire Roots (2026-09-07) keeping "the account with the
 * right email" would have cut Josh out of Teri's household. So:
 *
 * - **The duplicate has a client row, the keeper has none** → refused, with
 *   `reverse: true`: keep the account Booking knows and move the right email
 *   address onto it — merge the other way.
 * - **Both have client rows** → refused. Combining two client records is a
 *   Booking-side job, and Booking has no such merge.
 * - **The duplicate has none** → nothing to say; the merge may go ahead.
 *
 * Booking never moves anything here. Pulse (the asker) moves only its own
 * data, and Booking's `profile_update` listener mirrors a new address onto
 * the keeper's client row by itself.
 *
 * Every question goes through Booking's own services — `ClientService`,
 * `Booking::find_by_client()`, `Household` — or Booking's own tables, so the
 * asker never reads a `gg_*` table (ADR 0012).
 *
 * @since 1.244.0
 */
final class MemberMergeFootprint {

	public const FILTER_BLOCKERS   = 'gather_grove/member/merge_blockers';
	public const FILTER_RESPONDERS = 'gather_grove/member/merge_responders';
	public const SLUG              = 'gather-grove-booking';

	public const CODE_REVERSE = 'merge_the_other_way';
	public const CODE_BOTH    = 'both_are_clients';

	public function register_hooks(): void {
		add_filter( self::FILTER_RESPONDERS, array( $this, 'declare_responder' ) );
		add_filter( self::FILTER_BLOCKERS, array( $this, 'blockers' ), 10, 3 );
	}

	/**
	 * @param mixed $slugs
	 * @return array<int, string>
	 */
	public function declare_responder( $slugs ): array {
		$slugs   = is_array( $slugs ) ? $slugs : array();
		$slugs[] = self::SLUG;

		return array_values( array_unique( array_map( 'strval', $slugs ) ) );
	}

	/**
	 * @param mixed $blockers
	 * @param mixed $duplicate_id
	 * @param mixed $keeper_id
	 * @return array<int, mixed>
	 */
	public function blockers( $blockers, $duplicate_id = 0, $keeper_id = 0 ): array {
		$blockers = is_array( $blockers ) ? $blockers : array();
		$dup      = (int) $duplicate_id;
		$keep     = (int) $keeper_id;

		if ( $dup <= 0 ) {
			return $blockers;
		}

		$dup_client = ClientService::find_by_user_id( $dup );

		if ( $dup_client <= 0 ) {
			return $blockers;
		}

		$holds       = self::describe( $this->footprint( $dup, $dup_client ) );
		$keep_client = $keep > 0 ? ClientService::find_by_user_id( $keep ) : 0;

		if ( $keep_client > 0 ) {
			$blockers[] = array(
				'plugin'  => self::SLUG,
				'code'    => self::CODE_BOTH,
				'message' => sprintf(
					/* translators: %s: what the account holds, e.g. "3 bookings and a membership". */
					__( 'Both accounts have a Booking client record (this one holds %s). Booking can’t combine two client records, so they can’t be merged here.', 'gather-grove-booking' ),
					$holds
				),
				'reverse' => false,
			);

			return $blockers;
		}

		$blockers[] = array(
			'plugin'  => self::SLUG,
			'code'    => self::CODE_REVERSE,
			'message' => sprintf(
				/* translators: %s: what the account holds, e.g. "3 bookings and a membership". */
				__( 'This is the account Booking knows: it holds %s. Keep it and merge the other way round, choosing the other account’s email address if that is the right one.', 'gather-grove-booking' ),
				$holds
			),
			'reverse' => true,
		);

		return $blockers;
	}

	/**
	 * What a client record holds, counted through Booking's own services and
	 * tables.
	 *
	 * @return array{bookings: int, memberships: int, transactions: int, household: bool}
	 */
	public function footprint( int $user_id, int $client_id ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$memberships = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE client_id = %d OR payer_client_id = %d',
				DbTables::client_packages(),
				$client_id,
				$client_id
			)
		);

		$transactions = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE client_id = %d',
				DbTables::transactions(),
				$client_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return array(
			'bookings'     => count( Booking::find_by_client( $client_id ) ),
			'memberships'  => $memberships,
			'transactions' => $transactions,
			'household'    => Household::has_household( $user_id ),
		);
	}

	/**
	 * "3 bookings, a membership and a household", or "a client record with
	 * nothing booked yet".
	 *
	 * @param array{bookings: int, memberships: int, transactions: int, household: bool} $footprint
	 */
	public static function describe( array $footprint ): string {
		$parts = array();

		if ( $footprint['bookings'] > 0 ) {
			/* translators: %d: number of bookings. */
			$parts[] = sprintf( _n( '%d booking', '%d bookings', $footprint['bookings'], 'gather-grove-booking' ), $footprint['bookings'] );
		}

		if ( $footprint['memberships'] > 0 ) {
			/* translators: %d: number of memberships or passes. */
			$parts[] = sprintf( _n( '%d membership or pass', '%d memberships or passes', $footprint['memberships'], 'gather-grove-booking' ), $footprint['memberships'] );
		}

		if ( $footprint['transactions'] > 0 ) {
			/* translators: %d: number of payments. */
			$parts[] = sprintf( _n( '%d payment', '%d payments', $footprint['transactions'], 'gather-grove-booking' ), $footprint['transactions'] );
		}

		if ( $footprint['household'] ) {
			$parts[] = __( 'a household', 'gather-grove-booking' );
		}

		if ( array() === $parts ) {
			return __( 'a client record with nothing booked yet', 'gather-grove-booking' );
		}

		return wp_sprintf( '%l', $parts );
	}
}
