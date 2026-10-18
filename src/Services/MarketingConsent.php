<?php
/**
 * May Booking send this person marketing email? (rule 180, G5)
 *
 * Two facts say no, and Booking honours both:
 *
 *   1. **Core's consent** — `GatherGrove\Core\Consent\Consent`, the suite's
 *      one consent authority (user meta on the WP user). A Pulse unsubscribe,
 *      a Booking unsubscribe link and an SMS STOP all land here, so they are
 *      the SAME fact: `Consent::may_send( $user, 'email', 'marketing' )`.
 *      Skip reason `opted_out`.
 *   2. **Booking's own flag** — `gg_clients.marketing_opt_in` (rule 59; the
 *      client's "Email me news" switch and the admin's view of it). Skip
 *      reason `marketing_opt_out`, as before.
 *
 * Core's consent is keyed on the WP user, so a guest client (no account)
 * cannot carry it: for them Booking's flag is the only record, and Booking's
 * own signed guest link ({@see \GatherGrove\Booking\Notifications\MarketingMail})
 * sets it. Pulse only ever mails WP users, so nothing it reads is missed.
 *
 * Every consent call is feature-detected (`class_exists`), so on a core
 * older than the Consent class Booking behaves as it did — the flag alone.
 * Marketing only: 🚨 an opt-out NEVER gates an operational email.
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;

final class MarketingConsent {

	/** Core's consent authority, by name. */
	public const CONSENT = 'GatherGrove\\Core\\Consent\\Consent';

	/** Skip reason: core's consent says no (unsubscribed, here or in Pulse). */
	public const REASON_OPTED_OUT = 'opted_out';

	/** Skip reason: Booking's own `marketing_opt_in` flag is off. */
	public const REASON_FLAG_OFF = 'marketing_opt_out';

	private function __construct() {
	}

	/**
	 * Whether core's consent class is loaded.
	 */
	public static function core_available(): bool {
		return class_exists( self::CONSENT );
	}

	/**
	 * Why a marketing email to this client must not go, or null when it may.
	 * Null too for an unknown client (the caller decides what that means).
	 */
	public static function skip_reason_for_client( int $client_id ): ?string {
		global $wpdb;

		if ( $client_id <= 0 ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT user_id, email, marketing_opt_in FROM %i WHERE id = %d',
				DbTables::clients(),
				$client_id
			)
		);
		if ( null === $row ) {
			return null;
		}

		// Core's consent first: an unsubscribe (Booking's link or Pulse's)
		// reads as `opted_out` even though Booking's flag went off with it.
		$user_id = (int) ( $row->user_id ?? 0 );
		if ( $user_id <= 0 ) {
			$user_id = self::user_id_for_email( (string) ( $row->email ?? '' ) );
		}
		if ( self::user_opted_out( $user_id ) ) {
			return self::REASON_OPTED_OUT;
		}
		if ( 1 !== (int) ( $row->marketing_opt_in ?? 1 ) ) {
			return self::REASON_FLAG_OFF;
		}
		return null;
	}

	/**
	 * Why a marketing email to this RECIPIENT must not go (the address it is
	 * actually going to, which for a household message may be the payer's),
	 * or null when it may.
	 */
	public static function skip_reason_for_recipient( string $email, ?int $user_id ): ?string {
		// A guest client row can share its address with a WP account that
		// unsubscribed (in Pulse, say): the ADDRESS has said no.
		$user_id = null !== $user_id && $user_id > 0 ? $user_id : self::user_id_for_email( $email );
		if ( self::user_opted_out( $user_id ) ) {
			return self::REASON_OPTED_OUT;
		}
		// Booking's flag (1.248.0, rule 211): an account holder's own row, and
		// — because an unsubscribe is a promise about the ADDRESS (CAN-SPAM)
		// — any no-account row with this address (Booking's guest link). Never
		// another ACCOUNT's row by a shared address: email_flag_off() reads
		// only rows with no account.
		$email_off = '' !== $email && self::email_flag_off( $email );
		if ( $user_id > 0 ? ( self::user_flag_off( $user_id ) || $email_off ) : $email_off ) {
			return self::REASON_FLAG_OFF;
		}
		return null;
	}

	/**
	 * Core's consent: has this WP user declined marketing email? False when
	 * core has no Consent class, or for user 0.
	 */
	public static function user_opted_out( int $user_id ): bool {
		if ( $user_id <= 0 || ! self::core_available() ) {
			return false;
		}
		$consent = self::CONSENT;
		try {
			return ! $consent::may_send( $user_id, $consent::CHANNEL_EMAIL, $consent::PURPOSE_MARKETING );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * The WP user with this address, or 0.
	 */
	public static function user_id_for_email( string $email ): int {
		$email = trim( $email );
		if ( '' === $email || ! function_exists( 'get_user_by' ) ) {
			return 0;
		}
		$user = get_user_by( 'email', $email );
		return $user instanceof \WP_User ? (int) $user->ID : 0;
	}

	/**
	 * Is Booking's flag off on this WP user's own client row?
	 */
	public static function user_flag_off( int $user_id ): bool {
		global $wpdb;

		if ( $user_id <= 0 ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$off = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d AND marketing_opt_in = 0', DbTables::clients(), $user_id )
		);
		return $off > 0;
	}

	/**
	 * Is Booking's flag off on a client row with this address that has NO
	 * WordPress account? A row with an account is that person's, found by
	 * their user id (user_flag_off()) — never by an address another row may
	 * share (rule 211).
	 */
	public static function email_flag_off( string $email ): bool {
		global $wpdb;

		$email = strtolower( trim( $email ) );
		if ( '' === $email ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$off = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE LOWER(email) = %s AND user_id IS NULL AND marketing_opt_in = 0',
				DbTables::clients(),
				$email
			)
		);
		return $off > 0;
	}

	/**
	 * The no-account client row id for an address (the oldest when there are
	 * several), or 0 — the row Booking's own guest unsubscribe link is minted
	 * for. A row with a WP account gets core's link instead, so it is never
	 * picked here by an address it may share (rule 211).
	 */
	public static function client_id_for_email( string $email ): int {
		global $wpdb;

		$email = strtolower( trim( $email ) );
		if ( '' === $email ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE LOWER(email) = %s AND user_id IS NULL ORDER BY id ASC LIMIT 1',
				DbTables::clients(),
				$email
			)
		);
	}

	/**
	 * A WP user unsubscribed from marketing (Booking's link, when Booking
	 * handles it): core's global marketing stop — the fact Pulse reads — plus
	 * Booking's flag on their client row, so the admin's view agrees.
	 */
	public static function opt_out_user( int $user_id, string $source ): bool {
		global $wpdb;

		if ( $user_id <= 0 ) {
			return false;
		}
		if ( self::core_available() ) {
			$consent = self::CONSENT;
			$consent::opt_out( $user_id, $consent::CHANNEL_EMAIL, $source );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->update( DbTables::clients(), [ 'marketing_opt_in' => 0 ], [ 'user_id' => $user_id ], [ '%d' ], [ '%d' ] );
		return true;
	}

	/**
	 * A guest (no WP user) unsubscribed through Booking's own link: Booking's
	 * flag off on THIS row, and on the other no-account rows with its address
	 * (the same guest, recorded twice). A row that has a WP user also gets
	 * core's stop, so the fact is the same everywhere. 🚨 Never another
	 * account's row by a shared address (1.248.0, rule 211): that leaked one
	 * person's unsubscribe onto someone else.
	 */
	public static function opt_out_client( int $client_id, string $source ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT id, user_id, email FROM %i WHERE id = %d', DbTables::clients(), $client_id )
		);
		if ( null === $row ) {
			return false;
		}

		$email = strtolower( trim( (string) ( $row->email ?? '' ) ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->update( DbTables::clients(), [ 'marketing_opt_in' => 0 ], [ 'id' => $client_id ], [ '%d' ], [ '%d' ] );
		if ( '' !== $email ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET marketing_opt_in = 0 WHERE LOWER(email) = %s AND user_id IS NULL',
					DbTables::clients(),
					$email
				)
			);
		}

		$user_id = (int) ( $row->user_id ?? 0 );
		if ( $user_id > 0 && self::core_available() ) {
			$consent = self::CONSENT;
			$consent::opt_out( $user_id, $consent::CHANNEL_EMAIL, $source );
		}
		return true;
	}

	/**
	 * The member's own "email me news" switch (client dashboard / REST).
	 * On: Booking's flag on AND core's consent granted (which clears a
	 * previous unsubscribe — the member has come back). Off: flag off and
	 * core's consent withdrawn. Same fact in Booking and Pulse either way.
	 */
	public static function set_subscribed( int $client_id, bool $on, string $source ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$user_id = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT user_id FROM %i WHERE id = %d', DbTables::clients(), $client_id )
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->update( DbTables::clients(), [ 'marketing_opt_in' => $on ? 1 : 0 ], [ 'id' => $client_id ], [ '%d' ], [ '%d' ] );

		if ( $user_id <= 0 || ! self::core_available() ) {
			return;
		}
		$consent = self::CONSENT;
		if ( $on ) {
			$consent::grant( $user_id, $consent::CHANNEL_EMAIL, $consent::PURPOSE_MARKETING, $source );
		} else {
			$consent::withdraw( $user_id, $consent::CHANNEL_EMAIL, $consent::PURPOSE_MARKETING, $source );
		}
	}

	/**
	 * Is this client subscribed to marketing, by both facts?
	 */
	public static function is_subscribed( int $marketing_opt_in, int $user_id ): bool {
		return 1 === $marketing_opt_in && ! self::user_opted_out( $user_id );
	}
}
