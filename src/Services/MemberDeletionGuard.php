<?php
/**
 * Booking's side of deleting a member (core 0.82.0 `Identity\MemberDeletion`,
 * member lifecycle spec §3.2, rule 216).
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\CurrencyHelper;
use GatherGrove\Booking\Utilities\Logger;
use GatherGrove\Core\Consent\Consent;
use GatherGrove\Core\Identity\MemberDeletion;

defined( 'ABSPATH' ) || exit;

/**
 * What Booking does when a member's WordPress account is deleted — from
 * Booking's own Delete Client, from wp-admin Users, or by another plugin:
 *
 * - **Before you delete** (`gather_grove/member/deletion_blockers`): a member
 *   with a membership or payment plan still charging through Stripe — their
 *   own, or one they pay for in their household — is named. When this site
 *   has code that cancels it on deletion (the `cancels_billing` filter) that
 *   code says so as a warning; otherwise this is a hard stop, because nothing
 *   would stop the charges (audit L9). Studio credit left on the record is a
 *   warning.
 * - **`gather_grove/member/deleting`** (the account still readable): a
 *   marketing-email or text refusal recorded in core Consent is copied onto
 *   the client row, so it outlives the user meta it was stored in (audit L6b).
 * - **`gather_grove/member/deleted`**: the client row is sealed — unlinked
 *   from the account and stamped `member_deleted_at`. Every booking, payment
 *   and household link keeps pointing at it under the person's name (rule 11,
 *   spec §9 Q2: delete keeps business records). A later sign-up with the same
 *   email gets a fresh row instead of silently inheriting the old notes,
 *   credit and household (audit ID-8, `ClientService::get_or_create()`).
 *
 * A merge (reason `merge`) is not a person leaving: nothing is copied, sealed
 * or cancelled — the account being merged away has no Booking data of its own
 * (`MemberMergeFootprint` refuses the merge otherwise).
 */
final class MemberDeletionGuard {

	public const SLUG = 'gather-grove-booking';

	/** Entry codes. */
	public const CODE_STILL_BILLING = 'still_billing';
	public const CODE_CREDIT        = 'studio_credit';

	/**
	 * Whether code on this site cancels a deleted member's billing itself.
	 * `apply_filters( CANCELS_BILLING, false ): bool`.
	 */
	public const CANCELS_BILLING = 'gather_grove_booking/member_deletion_cancels_billing';

	/** Statuses a membership or plan can still charge in (billing_rows() spells them out). */
	public const LIVE_STATUSES = [ 'active', 'pending', 'past_due', 'exhausted', 'paused' ];

	/** True while Factory Reset deletes accounts: its tables are already gone. */
	private static bool $quiet = false;

	public static function register(): void {
		add_filter( 'gather_grove/member/deletion_blockers', [ self::class, 'entries' ], 10, 3 );
		add_action( 'gather_grove/member/deleting', [ self::class, 'on_deleting' ], 20, 2 );
		add_action( 'gather_grove/member/deleted', [ self::class, 'on_deleted' ], 10, 3 );
	}

	/**
	 * Runs $work with every Booking deletion subscriber silent — for a wipe
	 * that has already dropped Booking's tables (Factory Reset).
	 *
	 * @param callable $work The work.
	 * @return mixed What $work returned.
	 */
	public static function quietly( callable $work ) {
		$was         = self::$quiet;
		self::$quiet = true;
		try {
			return $work();
		} finally {
			self::$quiet = $was;
		}
	}

	public static function is_quiet(): bool {
		return self::$quiet;
	}

	/** Whether a deletion with this context should leave Booking's records alone. */
	public static function skips( array $context ): bool {
		return self::$quiet || MemberDeletion::REASON_MERGE === (string) ( $context['reason'] ?? '' );
	}

	// ── before you delete ────────────────────────────────────────────────────

	/**
	 * @param array $entries What other plugins said.
	 * @param int   $user_id The account.
	 * @param array $context reason, actor_id, surface.
	 */
	public static function entries( $entries, $user_id = 0, $context = [] ): array {
		$entries = is_array( $entries ) ? $entries : [];
		$context = is_array( $context ) ? $context : [];
		if ( MemberDeletion::REASON_MERGE === (string) ( $context['reason'] ?? '' ) ) {
			return $entries;
		}

		try {
			$client_id = self::client_id_for_user( (int) $user_id );
			if ( $client_id <= 0 ) {
				return $entries;
			}

			$rows = self::billing_rows( $client_id );
			if ( [] !== $rows && ! (bool) apply_filters( self::CANCELS_BILLING, false ) ) {
				$entries[] = [
					'plugin'   => self::SLUG,
					'code'     => self::CODE_STILL_BILLING,
					'message'  => sprintf(
						/* translators: %s: list of memberships, e.g. "Monthly Unlimited (Sam)" */
						__( 'Still paying for %s through Stripe. Cancel it in Stripe first — deleting the account would not stop the charges.', 'gather-grove-booking' ),
						self::describe_rows( $rows, $client_id )
					),
					'severity' => MemberDeletion::BLOCK,
				];
			}

			$credit = self::credit( $client_id );
			if ( $credit > 0.0 ) {
				$entries[] = [
					'plugin'   => self::SLUG,
					'code'     => self::CODE_CREDIT,
					'message'  => sprintf(
						/* translators: %s: amount of studio credit */
						__( 'Has %s of studio credit. It stays on their client record, but nobody can sign in to use it.', 'gather-grove-booking' ),
						CurrencyHelper::format( $credit, (string) SettingsManager::get( 'general.currency', 'USD' ) )
					),
					'severity' => MemberDeletion::WARN,
				];
			}
		} catch ( \Throwable $e ) {
			Logger::error( 'Member deletion check failed', [ 'user_id' => (int) $user_id, 'error' => $e->getMessage() ] );
		}

		return $entries;
	}

	// ── deleting ─────────────────────────────────────────────────────────────

	/**
	 * Copies a refusal in core Consent onto the client row before the user
	 * meta holding it is deleted (audit L6b). Refusals only: a grant is never
	 * copied, so this can never opt anyone in.
	 *
	 * @param int   $user_id The account.
	 * @param array $context As core's.
	 */
	public static function on_deleting( $user_id, $context = [] ): void {
		$user_id = (int) $user_id;
		$context = is_array( $context ) ? $context : [];
		if ( $user_id <= 0 || self::skips( $context ) ) {
			return;
		}

		try {
			$client_id = self::client_id_for_user( $user_id );
			if ( $client_id <= 0 ) {
				return;
			}

			$update = [];
			if ( self::refused( $user_id, Consent::CHANNEL_EMAIL ) ) {
				$update['marketing_opt_in'] = 0;
			}
			if ( self::refused( $user_id, Consent::CHANNEL_SMS ) ) {
				$update['sms_opt_in'] = 0;
				// Core keeps the email refusal on its suppression list itself
				// (0.84.0); the phone is Booking's, so Booking adds it.
				ConsentMirror::suppress_phones_of_user( $user_id, 'member_deleted' );
			}
			if ( [] !== $update ) {
				global $wpdb;
				$wpdb->update( DbTables::clients(), $update, [ 'id' => $client_id ] );
			}
		} catch ( \Throwable $e ) {
			Logger::error( 'Member deletion: consent copy failed', [ 'user_id' => $user_id, 'error' => $e->getMessage() ] );
		}
	}

	private static function refused( int $user_id, string $channel ): bool {
		return Consent::is_opted_out( $user_id, $channel )
			|| Consent::STATUS_WITHDRAWN === Consent::status( $user_id, $channel, Consent::PURPOSE_MARKETING );
	}

	// ── deleted ──────────────────────────────────────────────────────────────

	/**
	 * Seals the client row: unlinked from the gone account, stamped
	 * `member_deleted_at`, and out of any household it belonged to — a row
	 * with no user and a household parent reads as a login-less child
	 * everywhere (`PublicApi\Household`), so a deleted adult would otherwise
	 * show up as one of the payer's children. Children who point at THIS row
	 * as their payer keep pointing at it. Runs before `UserSyncService`
	 * (which only unlinks), so the row is still found by its user id.
	 *
	 * @param int   $user_id  The account that was deleted.
	 * @param array $snapshot email, display_name, first_name, last_name.
	 * @param array $context  As core's.
	 */
	public static function on_deleted( $user_id, $snapshot = [], $context = [] ): void {
		$user_id = (int) $user_id;
		$context = is_array( $context ) ? $context : [];
		if ( $user_id <= 0 || self::skips( $context ) ) {
			return;
		}

		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET user_id = NULL, household_parent_id = NULL, household_manager = 0, member_deleted_at = %s WHERE user_id = %d',
				DbTables::clients(),
				current_time( 'mysql', true ),
				$user_id
			)
		);
		if ( '' !== (string) $wpdb->last_error ) {
			Logger::error( 'Member deletion: sealing the client row failed', [ 'user_id' => $user_id, 'error' => $wpdb->last_error ] );
		}
	}

	// ── reading ──────────────────────────────────────────────────────────────

	public static function client_id_for_user( int $user_id ): int {
		if ( $user_id <= 0 ) {
			return 0;
		}
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT id FROM %i WHERE user_id = %d LIMIT 1', DbTables::clients(), $user_id )
		);
	}

	/**
	 * Every live membership or payment plan this client holds or pays for —
	 * their own, and a household member's billed to them
	 * (`ClientService::membership_payer_of()`). A row is live while it can
	 * still charge: a Stripe subscription in a live status, or a membership /
	 * plan billed by invoice that has not ended.
	 *
	 * @return list<object> gg_client_packages rows.
	 */
	public static function billing_rows( int $client_id ): array {
		if ( $client_id <= 0 ) {
			return [];
		}
		global $wpdb;

		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT cp.*
				 FROM %i cp
				 WHERE cp.status IN ( 'active', 'pending', 'past_due', 'exhausted', 'paused' )
				   AND ( cp.client_id = %d
				         OR cp.payer_client_id = %d
				         OR cp.client_id IN ( SELECT id FROM %i WHERE household_parent_id = %d ) )
				 ORDER BY cp.id ASC",
				DbTables::client_packages(),
				$client_id,
				$client_id,
				DbTables::clients(),
				$client_id
			)
		);

		$out = [];
		foreach ( $rows as $row ) {
			$subscribed = '' !== (string) ( $row->stripe_subscription_id ?? '' );
			$is_plan    = '' !== (string) ( $row->plan_status ?? '' ) && 'none' !== (string) ( $row->plan_status ?? 'none' );
			$is_member  = 'membership' === (string) get_post_meta( (int) $row->package_id, 'gg_package_type', true );
			if ( ! $subscribed && ! $is_plan && ! $is_member ) {
				continue; // A class pack: nothing left to charge.
			}
			if ( $is_plan && in_array( (string) $row->plan_status, [ 'completed', 'defaulted' ], true ) ) {
				continue;
			}
			$held = (int) $row->client_id === $client_id;
			if ( $held || ClientService::membership_payer_of( $row ) === $client_id ) {
				$out[] = $row;
			}
		}
		return $out;
	}

	/**
	 * "Monthly Unlimited, Kids Monthly (Sam)" — each row's title, with the
	 * holder's name when it is not this client.
	 *
	 * @param list<object> $rows From billing_rows().
	 */
	public static function describe_rows( array $rows, int $client_id ): string {
		$names = [];
		foreach ( $rows as $row ) {
			$names[] = self::describe_row( $row, $client_id );
		}
		return implode( ', ', $names );
	}

	public static function describe_row( object $row, int $client_id ): string {
		$title = (string) get_the_title( (int) $row->package_id );
		if ( '' === $title ) {
			$title = __( 'A membership', 'gather-grove-booking' );
		}
		if ( (int) $row->client_id === $client_id ) {
			return $title;
		}
		$holder = self::client_name( (int) $row->client_id );
		/* translators: 1: membership title, 2: household member's name */
		return '' === $holder ? $title : sprintf( __( '%1$s (%2$s)', 'gather-grove-booking' ), $title, $holder );
	}

	public static function client_name( int $client_id ): string {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT user_id, name, email FROM %i WHERE id = %d', DbTables::clients(), $client_id )
		);
		if ( ! $row ) {
			return '';
		}
		$user = ! empty( $row->user_id ) ? get_userdata( (int) $row->user_id ) : false;
		if ( $user && '' !== (string) $user->display_name ) {
			return (string) $user->display_name;
		}
		return '' !== (string) ( $row->name ?? '' ) ? (string) $row->name : (string) ( $row->email ?? '' );
	}

	private static function credit( int $client_id ): float {
		global $wpdb;
		return (float) $wpdb->get_var(
			$wpdb->prepare( 'SELECT studio_credit_balance FROM %i WHERE id = %d', DbTables::clients(), $client_id )
		);
	}
}
