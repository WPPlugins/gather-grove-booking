<?php
/**
 * Booking follows core consent (core 0.84.0 `gather_grove/consent/changed`,
 * member lifecycle spec §3.5, rule 225).
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps `gg_clients.marketing_opt_in` / `sms_opt_in` the same fact as core's
 * consent, whoever changed it (audit L6, ID-3/CS-3).
 *
 * Before this, a Pulse unsubscribe, a spam complaint or a Pulse re-subscribe
 * never reached Booking: the client screen said "subscribed" for someone who
 * had left (and "unsubscribed" for someone who came back), and the email-list
 * export a studio loads into Mailchimp followed the flag.
 *
 * - **An account** (`$user_id` > 0): every client row linked to it.
 * - **An address with no account** (`$user_id` 0, a guest's unsubscribe or a
 *   complaint from an address nobody holds): the no-account rows with that
 *   email — never an account's row by a shared address (rule 211).
 * - Marketing only; transactional consent has no Booking copy.
 *
 * 🔑 Booking's own consent writes go through core (`MarketingConsent`), so
 * this hears them back — it is idempotent (an UPDATE to the value already
 * there). It never blocks the change: anything that throws is logged.
 *
 * Queued marketing automations need no cancelling: the dispatcher asks
 * `MarketingConsent` again at send time (rule 180) and skips — or sends only
 * the In-account copy the client keeps (rule 188).
 */
final class ConsentMirror {

	/** Core's event (core 0.84.0). */
	public const EVENT = 'gather_grove/consent/changed';

	/** Core's suppression list, by name (feature-detected). */
	public const SUPPRESSIONS = 'GatherGrove\\Core\\Consent\\Suppressions';

	/** Core's "the person confirmed from their mailbox" (core 0.86.0). */
	public const EVENT_RECONFIRMED = 'gather_grove/consent/reconfirmed';

	public static function register(): void {
		add_action( self::EVENT, [ self::class, 'on_changed' ], 10, 6 );
		add_action( self::EVENT_RECONFIRMED, [ self::class, 'on_reconfirmed' ], 10, 2 );
	}

	/**
	 * `gather_grove/consent/reconfirmed`: the person clicked the link, their
	 * address is off core's list — now their client rows say "subscribed".
	 *
	 * @param mixed $user_id The account.
	 * @param mixed $channel 'email'.
	 */
	public static function on_reconfirmed( $user_id, $channel = 'email' ): void {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 || 'email' !== $channel || ! MarketingConsent::core_available() ) {
			return;
		}
		try {
			$consent = MarketingConsent::CONSENT;
			if ( ! $consent::may_send( $user_id, $consent::CHANNEL_EMAIL, $consent::PURPOSE_MARKETING ) ) {
				return;
			}
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET marketing_opt_in = 1 WHERE user_id = %d AND marketing_opt_in <> 1', DbTables::clients(), $user_id ) );
		} catch ( \Throwable $e ) {
			Logger::error( 'ConsentMirror: could not mirror a confirmation', [ 'user_id' => $user_id, 'error' => $e->getMessage() ] );
		}
	}

	/**
	 * `gather_grove/consent/changed`.
	 *
	 * @param mixed $user_id The account, or 0 for an address alone.
	 * @param mixed $channel 'email' | 'sms'.
	 * @param mixed $purpose 'marketing' | 'transactional'.
	 * @param mixed $status  'granted' | 'withdrawn' | 'opted_out'.
	 * @param mixed $source  Provenance (unused).
	 * @param mixed $context from, to, email, address, …
	 */
	public static function on_changed( $user_id, $channel = '', $purpose = '', $status = '', $source = '', $context = [] ): void {
		if ( 'marketing' !== $purpose ) {
			return;
		}
		$column = [
			'email' => 'marketing_opt_in',
			'sms'   => 'sms_opt_in',
		][ (string) $channel ] ?? '';
		if ( '' === $column || ! in_array( $status, [ 'granted', 'withdrawn', 'opted_out' ], true ) ) {
			return;
		}

		$on      = 'granted' === $status ? 1 : 0;
		$user_id = (int) $user_id;
		$context = is_array( $context ) ? $context : [];

		// A "yes" from an address that unsubscribed waits for the person's
		// click on core's confirmation email (core 0.86.0): until then the
		// flag stays off, and on_reconfirmed() turns it on.
		if ( 1 === $on && 'marketing_opt_in' === $column && $user_id > 0 && MarketingConsent::awaiting_confirmation_of_user( $user_id ) ) {
			$on = 0;
		}

		try {
			global $wpdb;

			if ( $user_id > 0 ) {
				// Column names are literals (identifier-placeholder parity).
				if ( 'marketing_opt_in' === $column ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
					$wpdb->query( $wpdb->prepare( 'UPDATE %i SET marketing_opt_in = %d WHERE user_id = %d AND marketing_opt_in <> %d', DbTables::clients(), $on, $user_id, $on ) );
				} else {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
					$wpdb->query( $wpdb->prepare( 'UPDATE %i SET sms_opt_in = %d WHERE user_id = %d AND sms_opt_in <> %d', DbTables::clients(), $on, $user_id, $on ) );
				}
				if ( 'sms' === $channel && 0 === $on ) {
					self::suppress_phones_of_user( $user_id, (string) $source );
				}
				return;
			}

			// An address alone: only a "no" travels by address (rule 211 —
			// a "yes" for a guest is recorded on that guest's own row).
			$email = strtolower( trim( (string) ( $context['email'] ?? '' ) ) );
			if ( 0 === $on && 'email' === $channel && '' !== $email ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$wpdb->query(
					$wpdb->prepare(
						'UPDATE %i SET marketing_opt_in = 0 WHERE LOWER(email) = %s AND user_id IS NULL AND marketing_opt_in <> 0',
						DbTables::clients(),
						$email
					)
				);
			}
		} catch ( \Throwable $e ) {
			Logger::error( 'ConsentMirror: could not mirror a consent change', [
				'user_id' => $user_id,
				'channel' => (string) $channel,
				'error'   => $e->getMessage(),
			] );
		}
	}

	/**
	 * A guest row being claimed by a new account (`ClientService`): a "no"
	 * the guest gave Booking becomes the account's core consent, so Pulse —
	 * which reads only core — does not mail them (audit ID-3, the guest
	 * carry-over). Only when the account has no decision of its own.
	 *
	 * @param int $client_id The reclaimed row.
	 * @param int $user_id   The account now holding it.
	 */
	public static function carry_guest_refusal( int $client_id, int $user_id ): void {
		if ( $client_id <= 0 || $user_id <= 0 || ! MarketingConsent::core_available() ) {
			return;
		}

		try {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$flag = $wpdb->get_var(
				$wpdb->prepare( 'SELECT marketing_opt_in FROM %i WHERE id = %d', DbTables::clients(), $client_id )
			);
			// Email only: core's SMS marketing default is already "no".
			if ( null === $flag || 0 !== (int) $flag ) {
				return;
			}

			$consent = MarketingConsent::CONSENT;
			if ( $consent::STATUS_DEFAULT === $consent::status( $user_id, $consent::CHANNEL_EMAIL, $consent::PURPOSE_MARKETING ) ) {
				$consent::withdraw( $user_id, $consent::CHANNEL_EMAIL, $consent::PURPOSE_MARKETING, 'booking:guest_row' );
			}
		} catch ( \Throwable $e ) {
			Logger::error( 'ConsentMirror: could not carry a guest refusal', [
				'client_id' => $client_id,
				'error'     => $e->getMessage(),
			] );
		}
	}

	/**
	 * An SMS stop: the account's client phones go on core's suppression list,
	 * since core holds no phone yet (spec §9 Q4).
	 *
	 * @param int    $user_id The account.
	 * @param string $source  Provenance.
	 */
	public static function suppress_phones_of_user( int $user_id, string $source ): void {
		if ( $user_id <= 0 || ! class_exists( self::SUPPRESSIONS ) ) {
			return;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$phones = $wpdb->get_col(
			$wpdb->prepare( "SELECT phone FROM %i WHERE user_id = %d AND phone IS NOT NULL AND phone <> ''", DbTables::clients(), $user_id )
		);

		$list = self::SUPPRESSIONS;
		foreach ( is_array( $phones ) ? $phones : [] as $phone ) {
			$list::add( (string) $phone, 'sms', $list::reason_for_source( $source ), '' !== $source ? $source : 'booking' );
		}
	}
}
