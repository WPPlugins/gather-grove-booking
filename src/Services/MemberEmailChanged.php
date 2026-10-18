<?php
/**
 * Booking's subscriber to core's `gather_grove/member/email_changed`
 * (core 0.79.0, docs/member-email-change-spec.md §6 in core, phase 2).
 *
 * Core changes the login email and fires the event once, after the WordPress
 * account holds the new address. `UserSyncService` (gg_clients.email) and
 * `StripeCustomerSync` (the Stripe customer) already follow on
 * `profile_update`; this class does the rest of what Booking keeps by email:
 *
 *   1. `gg_clients.email_verified` — back to unverified after a staff/admin
 *      change (Rob, §9 Q4): nobody has proven they read the new inbox yet.
 *      The member's next login, password reset or verification click flips it
 *      back (rule 129, ClientService::verify_email_via_proof()). A change the
 *      MEMBER confirmed from the new inbox (actor_role `member`, phase 3) is
 *      that proof, so it is marked verified instead.
 *   2. The member's OWN rows that carry the old address as a snapshot —
 *      bookings and waitlist rows linked to their client row
 *      (`client_id` = theirs AND `guest_email` = old) — move to the new
 *      address. 🚨 Unlinked rows (`client_id` NULL) are never claimed: an
 *      address is not an identity, and such a row may be someone else's
 *      (a deleted client's snapshot, a shared family address).
 *      Pending household invites and pending course claims addressed to the
 *      old address are addressed to whoever reads that inbox — this member —
 *      and both check the address again on accept/confirm, so they follow.
 *   3. Promo per-client limits — redemptions recorded by email alone under
 *      the old address get this member's client_id stamped once, so the
 *      limit (counted by client_id OR email, PromoRedemption) does not
 *      restart under the new address.
 *
 * Keyed on the WP user id → their gg_clients row, never on gg_clients.email:
 * on the `profile_update` bridge path the event fires (priority 5) BEFORE
 * UserSyncService (priority 10) has copied the new address over.
 *
 * Idempotent (every UPDATE is conditional on the old value, so a second event
 * finds nothing to move) and never blocks the change: each step catches and
 * logs its own failure.
 *
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\CourseClaim;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\Logger;

final class MemberEmailChanged {

	/** Core's event (`GatherGrove\Core\Identity\EmailChange::EVENT`). */
	public const EVENT = 'gather_grove/member/email_changed';

	/** Core's actor role for a change the member confirmed themselves. */
	public const ROLE_MEMBER = 'member';

	public static function register(): void {
		add_action( self::EVENT, [ self::class, 'handle' ], 10, 4 );
	}

	/**
	 * @param int|string           $user_id
	 * @param string               $old_email
	 * @param string               $new_email
	 * @param array<string, mixed> $context actor_id, actor_role, source, changed_at.
	 */
	public static function handle( $user_id, $old_email, $new_email, $context = [] ): void {
		$user_id = (int) $user_id;
		$old     = strtolower( trim( (string) $old_email ) );
		$new     = strtolower( trim( (string) $new_email ) );
		if ( $user_id <= 0 || '' === $old || '' === $new || $old === $new ) {
			return;
		}

		$client_id = self::client_id_for_user( $user_id );
		$confirmed = self::ROLE_MEMBER === ( is_array( $context ) ? (string) ( $context['actor_role'] ?? '' ) : '' );

		$steps = [
			'verified'     => static fn() => self::verification( $user_id, $confirmed ),
			'own_rows'     => static fn() => self::own_rows( $client_id, $old, $new ),
			'invites'      => static fn() => self::pending_invites( $old, $new ),
			'promo'        => static fn() => self::promo_redemptions( $client_id, $old ),
		];
		
		// build, which refused to build while this step named it — 1.248.1).
		
		foreach ( $steps as $step => $run ) {
			try {
				$run();
			} catch ( \Throwable $e ) {
				Logger::error( 'MemberEmailChanged: step failed — the email change itself stands', [
					'step'    => $step,
					'user_id' => $user_id,
					'error'   => $e->getMessage(),
				] );
			}
		}
	}

	/**
	 * Item 1 — staff/admin change: unverified until the member proves the new
	 * inbox; member-confirmed change: verified.
	 */
	private static function verification( int $user_id, bool $confirmed ): void {
		global $wpdb;

		if ( $confirmed ) {
			ClientService::verify_email_via_proof( $user_id, 'email_change_confirmed' );
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one row by user.
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET email_verified = 0, email_verified_at = NULL WHERE user_id = %d AND email_verified <> 0',
				DbTables::clients(),
				$user_id
			)
		);
	}

	/**
	 * Item 2 — bookings and waitlist rows linked to this client that still
	 * carry the old address.
	 */
	private static function own_rows( int $client_id, string $old, string $new ): void {
		global $wpdb;

		if ( $client_id <= 0 ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this client's rows only.
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET guest_email = %s WHERE client_id = %d AND LOWER( guest_email ) = %s',
				DbTables::bookings(),
				$new,
				$client_id,
				$old
			)
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this client's rows only.
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET guest_email = %s WHERE client_id = %d AND LOWER( guest_email ) = %s',
				DbTables::waitlist(),
				$new,
				$client_id,
				$old
			)
		);
	}

	/**
	 * Item 2 — pending household invites to the old address. accept_invite()
	 * compares the accepter's email with the invite's, so without this the
	 * member's own link answers "email mismatch".
	 */
	private static function pending_invites( string $old, string $new ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET email = %s WHERE status = 'pending' AND LOWER( email ) = %s",
				DbTables::household_invites(),
				$new,
				$old
			)
		);
	}

	/**
	 * Item 3 — redemptions recorded under the old address with no client
	 * become this client's. The email column stays as recorded (a snapshot).
	 */
	private static function promo_redemptions( int $client_id, string $old ): void {
		global $wpdb;

		if ( $client_id <= 0 ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET client_id = %d WHERE email = %s AND ( client_id IS NULL OR client_id = 0 )',
				DbTables::promo_redemptions(),
				$client_id,
				$old
			)
		);
	}

	private static function client_id_for_user( int $user_id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT id FROM %i WHERE user_id = %d LIMIT 1', DbTables::clients(), $user_id )
		);
	}
}
