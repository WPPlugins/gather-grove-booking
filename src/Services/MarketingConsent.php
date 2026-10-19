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
 * 3. **Core's suppression list** (core 0.84.0, rule 225) — the address
 *    itself: a guest's unsubscribe, a spam complaint, a permanent bounce, or
 *    the opt-out of a deleted account with this email. Skip reason
 *    `suppressed`. Outlives the account, so a deleted member's "no" holds.
 *
 * Booking's flag follows core through `ConsentMirror` (`consent/changed`),
 * so the client screen shows what core says.
 *
 * Every consent call is feature-detected (`class_exists` / `method_exists`),
 * so on an older core Booking behaves as it did — the flag alone.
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

	/** Skip reason: the address is on core's suppression list (core 0.84.0). */
	public const REASON_SUPPRESSED = 'suppressed';

	private function __construct() {
	}

	/**
	 * Whether core's consent class is loaded.
	 */
	public static function core_available(): bool {
		return class_exists( self::CONSENT );
	}

	/** Core's double opt-in (core 0.86.0), by name (feature-detected). */
	public const RECONFIRM = 'GatherGrove\\Core\\Consent\\Reconfirm';

	/**
	 * Whether this account's address unsubscribed or reported spam, so a
	 * "yes" only counts once the person clicks the confirmation link core
	 * emailed them (core 0.86.0, Rob 2026-10-18).
	 */
	public static function awaiting_confirmation_of_user( int $user_id ): bool {
		if ( $user_id <= 0 || ! self::core_available() || ! class_exists( self::RECONFIRM ) ) {
			return false;
		}
		try {
			$consent   = self::CONSENT;
			$reconfirm = self::RECONFIRM;
			$email     = (string) $consent::email_of( $user_id );
			return '' !== $email && (bool) $reconfirm::needed( $email, $consent::CHANNEL_EMAIL );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Whether this client turned news on and core is waiting for them to
	 * confirm from their mailbox (a link is out and the address is still
	 * on the list).
	 */
	public static function confirm_pending( int $client_id ): bool {
		global $wpdb;

		if ( $client_id <= 0 || ! class_exists( self::RECONFIRM ) ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$user_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT user_id FROM %i WHERE id = %d', DbTables::clients(), $client_id ) );
		if ( $user_id <= 0 ) {
			return false;
		}
		$reconfirm = self::RECONFIRM;
		return (bool) $reconfirm::pending( $user_id ) && self::awaiting_confirmation_of_user( $user_id );
	}

	/**
	 * What a member reads while their "yes" waits for the email link.
	 */
	public static function confirm_pending_note(): string {
		return __( 'Check your email to confirm. Until you do, you won\'t get news and offers.', 'gather-grove-booking' );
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
		// The address itself (core 0.84.0) — last, so a "no" Booking or core
		// recorded keeps its own reason.
		if ( self::address_suppressed( (string) ( $row->email ?? '' ) ) ) {
			return self::REASON_SUPPRESSED;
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
		// The address itself (core 0.84.0, rule 225): a guest's unsubscribe,
		// a complaint, a permanent bounce, a deleted account's "no".
		if ( self::address_suppressed( $email ) ) {
			return self::REASON_SUPPRESSED;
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
	 * Is this address on core's suppression list for marketing email? False
	 * on a core without the list (before 0.84.0), or for ''.
	 */
	public static function address_suppressed( string $email ): bool {
		$email = trim( $email );
		if ( '' === $email || ! self::core_available() || ! method_exists( self::CONSENT, 'is_suppressed' ) ) {
			return false;
		}
		$consent = self::CONSENT;
		try {
			return (bool) $consent::is_suppressed( $email, $consent::CHANNEL_EMAIL, $consent::PURPOSE_MARKETING );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * May this row go into an email-list export (a CSV a studio loads into
	 * Mailchimp)? Not when core's consent or the suppression list says no.
	 *
	 * @param array<string, mixed> $row A segment row with `user_id` and `email`.
	 */
	public static function exportable( array $row ): bool {
		return ! self::user_opted_out( (int) ( $row['user_id'] ?? 0 ) )
			&& ! self::address_suppressed( (string) ( $row['email'] ?? '' ) );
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
	 * core's stop, so the fact is the same everywhere. A guest row's address
	 * goes to core's `opt_out_address()`, which also opts out an account that
	 * holds that address (1.255.0). 🚨 Never another account by a stale copy
	 * of an address on an ACCOUNT's row (1.248.0, rule 211).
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
		} elseif ( '' !== $email && self::core_available() && method_exists( self::CONSENT, 'opt_out_address' ) ) {
			// A guest unsubscribe is a promise about the ADDRESS (core 0.84.0,
			// rule 225): it goes on core's suppression list, so Pulse, Forms
			// and a later account with this email honour it too. When an
			// account holds the address (a dependent booked under a parent's
			// email), core opts that account out as well — Rob 2026-10-18:
			// the stricter reading, because the person who clicked owns the
			// inbox. Rule 211 still holds for ROWS: an account's own choice
			// never moves another account by a shared copy of an address.
			$consent = self::CONSENT;
			$consent::opt_out_address( $email, $consent::CHANNEL_EMAIL, $source );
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
			// An address that unsubscribed stays off until the person clicks
			// the link core just emailed (core 0.86.0): the flag says so too,
			// and ConsentMirror turns it on when they confirm.
			if ( self::awaiting_confirmation_of_user( $user_id ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$wpdb->query( $wpdb->prepare( 'UPDATE %i SET marketing_opt_in = 0 WHERE user_id = %d', DbTables::clients(), $user_id ) );
			}
		} else {
			$consent::withdraw( $user_id, $consent::CHANNEL_EMAIL, $consent::PURPOSE_MARKETING, $source );
		}
	}

	/**
	 * Is this client subscribed to marketing, by every fact? Pass the row's
	 * email to ask the suppression list too.
	 */
	public static function is_subscribed( int $marketing_opt_in, int $user_id, string $email = '' ): bool {
		return 1 === $marketing_opt_in && ! self::user_opted_out( $user_id ) && ! self::address_suppressed( $email );
	}
}
