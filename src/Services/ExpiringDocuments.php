<?php
/**
 * ExpiringDocuments — client documents that stop being valid on a date, such
 * as a medical certificate (1.272.0, rule 240).
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Capabilities;

/**
 * Every student needs a valid medical certificate; Reception should see who
 * is about to run out, and the studio may stop clients booking online once
 * theirs has (Yoga Kinesi-k, 2026-10-23).
 *
 * What is stored: `gg_client_documents.expires_on`, a calendar date in the
 * studio's time zone, set when staff upload the copy or later on the
 * client's Documents tab. NULL = the document never expires. The file itself
 * stays where it always was (encrypted, staff-only); nothing here reads it.
 *
 * A client's status comes from the LATEST expiry date among their documents,
 * so uploading this year's certificate clears last year's warning without
 * anyone deleting the old one:
 *
 * - `valid`    — expires after the warning window;
 * - `expiring` — expires within it (default 30 days), the day itself counts;
 * - `expired`  — the date has passed;
 * - `missing`  — no document with a date at all; only reported when the
 *                studio asks for one to be on file (POLICY_BLOCK_MISSING),
 *                otherwise a studio that never uses expiry dates would see a
 *                warning on every client.
 *
 * The policy (Booking → Booking Policies): warn only (default), or also
 * refuse ONLINE bookings once expired (or expired / none on file). Staff are
 * never refused — they are the ones looking at the certificate — exactly as
 * with an open balance (OpenBalance::booking_refusal()).
 *
 * Privacy: the status says a date, never what the document contains, and
 * the client-facing text never names a health condition.
 */
final class ExpiringDocuments {

	/** Settings keys (Booking → Booking Policies). */
	public const POLICY_KEY    = 'booking.document_expiry_policy';
	public const WARN_DAYS_KEY = 'booking.document_expiry_warn_days';
	public const NAME_KEY      = 'booking.document_expiry_name';
	public const REMINDERS_KEY = 'booking.document_expiry_reminders';

	/** How long after expiry the "has expired" reminder may still go out. */
	public const EXPIRED_REMINDER_DAYS = 14;

	public const POLICY_WARN          = 'warn';
	public const POLICY_BLOCK_EXPIRED = 'block_expired';
	public const POLICY_BLOCK_MISSING = 'block_missing';

	public const POLICIES = [ self::POLICY_WARN, self::POLICY_BLOCK_EXPIRED, self::POLICY_BLOCK_MISSING ];

	public const DEFAULT_WARN_DAYS = 30;

	public const STATE_VALID    = 'valid';
	public const STATE_EXPIRING = 'expiring';
	public const STATE_EXPIRED  = 'expired';
	public const STATE_MISSING  = 'missing';

	// -------------------------------------------------------------------------
	// Settings
	// -------------------------------------------------------------------------

	public static function policy(): string {
		$policy = (string) SettingsManager::get( self::POLICY_KEY, self::POLICY_WARN );
		return in_array( $policy, self::POLICIES, true ) ? $policy : self::POLICY_WARN;
	}

	public static function warn_days(): int {
		return max( 0, min( 365, (int) SettingsManager::get( self::WARN_DAYS_KEY, self::DEFAULT_WARN_DAYS ) ) );
	}

	/**
	 * What the studio calls the document ("Medical certificate"). Used in
	 * every warning, so the desk reads "Medical certificate expired".
	 */
	public static function document_name(): string {
		$name = trim( (string) SettingsManager::get( self::NAME_KEY, '' ) );
		return '' !== $name ? $name : __( 'Medical certificate', 'gather-grove-booking' );
	}

	/**
	 * A date from a form (`YYYY-MM-DD`) as stored, or null for blank / invalid.
	 */
	public static function sanitize_date( string $raw ): ?string {
		$raw = trim( $raw );
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $m ) ) {
			return null;
		}
		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? $raw : null;
	}

	// -------------------------------------------------------------------------
	// Status
	// -------------------------------------------------------------------------

	/**
	 * The client's document status, or null when there is nothing to say
	 * (no dated document and the studio doesn't require one).
	 *
	 * @return array{state: string, expires_on: string, days_left: int, name: string}|null
	 */
	public static function status_for_client( int $client_id ): ?array {
		if ( $client_id <= 0 ) {
			return null;
		}
		return self::status(
			self::latest_expiry( $client_id ),
			self::today(),
			self::warn_days(),
			self::POLICY_BLOCK_MISSING === self::policy()
		);
	}

	/**
	 * The pure decision behind status_for_client(), so it can be tested
	 * without a database.
	 *
	 * @param string|null $expires_on    Latest expiry (`YYYY-MM-DD`), or null.
	 * @param string      $today         Today in the studio's time zone.
	 * @param int         $warn_days     How many days ahead counts as expiring.
	 * @param bool        $report_missing Whether "none on file" is worth saying.
	 *
	 * @return array{state: string, expires_on: string, days_left: int, name: string}|null
	 */
	public static function status( ?string $expires_on, string $today, int $warn_days, bool $report_missing ): ?array {
		if ( null === $expires_on || '' === $expires_on ) {
			return $report_missing
				? [ 'state' => self::STATE_MISSING, 'expires_on' => '', 'days_left' => 0, 'name' => self::document_name() ]
				: null;
		}

		$days_left = (int) round( ( strtotime( $expires_on . ' 12:00:00 UTC' ) - strtotime( $today . ' 12:00:00 UTC' ) ) / DAY_IN_SECONDS );

		if ( $days_left < 0 ) {
			$state = self::STATE_EXPIRED;
		} elseif ( $days_left <= $warn_days ) {
			$state = self::STATE_EXPIRING;
		} else {
			$state = self::STATE_VALID;
		}

		return [ 'state' => $state, 'expires_on' => $expires_on, 'days_left' => $days_left, 'name' => self::document_name() ];
	}

	/**
	 * One line for staff: "Medical certificate: valid until 12 Nov 2026",
	 * "… expires in 5 days (12 Nov 2026)", "… expired 3 Oct 2026",
	 * "No medical certificate on file".
	 *
	 * @param array{state: string, expires_on: string, days_left: int, name: string} $status
	 */
	public static function staff_text( array $status ): string {
		$name = $status['name'];
		$date = '' !== $status['expires_on'] ? self::format_date( $status['expires_on'] ) : '';

		switch ( $status['state'] ) {
			case self::STATE_MISSING:
				/* translators: %s: the document's name, e.g. "Medical certificate" */
				return sprintf( __( '%s: none on file', 'gather-grove-booking' ), $name );
			case self::STATE_EXPIRED:
				/* translators: 1: the document's name; 2: the date it expired */
				return sprintf( __( '%1$s: expired %2$s', 'gather-grove-booking' ), $name, $date );
			case self::STATE_EXPIRING:
				if ( 0 === $status['days_left'] ) {
					/* translators: %s: the document's name */
					return sprintf( __( '%s: expires today', 'gather-grove-booking' ), $name );
				}
				return sprintf(
					/* translators: 1: the document's name; 2: number of days; 3: the expiry date */
					_n( '%1$s: expires in %2$d day (%3$s)', '%1$s: expires in %2$d days (%3$s)', $status['days_left'], 'gather-grove-booking' ),
					$name,
					$status['days_left'],
					$date
				);
			default:
				/* translators: 1: the document's name; 2: the expiry date */
				return sprintf( __( '%1$s: valid until %2$s', 'gather-grove-booking' ), $name, $date );
		}
	}

	/**
	 * The same, for the client on My Account; null when there is nothing to
	 * ask of them (valid, or nothing on file and none required).
	 *
	 * @param array{state: string, expires_on: string, days_left: int, name: string} $status
	 */
	public static function client_text( array $status ): ?string {
		$name = $status['name'];
		$date = '' !== $status['expires_on'] ? self::format_date( $status['expires_on'] ) : '';

		switch ( $status['state'] ) {
			case self::STATE_MISSING:
				/* translators: %s: the document's name, e.g. "Medical certificate" */
				return sprintf( __( 'We don’t have your %s on file yet. Please bring or send us a copy.', 'gather-grove-booking' ), self::lower( $name ) );
			case self::STATE_EXPIRED:
				/* translators: 1: the document's name; 2: the date it expired */
				return sprintf( __( 'Your %1$s expired on %2$s. Please bring or send us a new one.', 'gather-grove-booking' ), self::lower( $name ), $date );
			case self::STATE_EXPIRING:
				/* translators: 1: the document's name; 2: the expiry date */
				return sprintf( __( 'Your %1$s expires on %2$s. Please bring or send us a new one before then.', 'gather-grove-booking' ), self::lower( $name ), $date );
			default:
				return null;
		}
	}

	/**
	 * Why the CLIENT can't book online right now, or null. Staff are never
	 * refused (they see the warning on the card and decide).
	 */
	public static function booking_refusal( int $client_id ): ?string {
		$policy = self::policy();
		if ( self::POLICY_WARN === $policy || $client_id <= 0 || self::is_staff() ) {
			return null;
		}
		$status = self::status_for_client( $client_id );
		if ( null === $status || ! in_array( $status['state'], [ self::STATE_EXPIRED, self::STATE_MISSING ], true ) ) {
			return null;
		}
		$text = self::client_text( $status );
		/* translators: appended to "Your medical certificate expired on …" */
		return trim( (string) $text . ' ' . __( 'You can book again once we have it.', 'gather-grove-booking' ) );
	}

	// -------------------------------------------------------------------------
	// Reminder emails (DocumentExpiryReminderJob)
	// -------------------------------------------------------------------------

	/** Whether clients are emailed before and after their document expires. */
	public static function reminders_enabled(): bool {
		return '1' === (string) SettingsManager::get( self::REMINDERS_KEY, '1' );
	}

	/**
	 * Which reminder a document is due, or null. Pure, for tests.
	 *
	 * - `expiring`: inside the warning window (today counts) and not yet told;
	 * - `expired`: past the date by at most EXPIRED_REMINDER_DAYS and not yet
	 *   told that (a document that expired long before the studio started
	 *   using dates gets no surprise email).
	 *
	 * @param string      $notified What was already sent for this date ('' = nothing).
	 */
	public static function reminder_stage( string $expires_on, string $today, int $warn_days, string $notified ): ?string {
		$status = self::status( $expires_on, $today, $warn_days, false );
		if ( null === $status ) {
			return null;
		}
		if ( self::STATE_EXPIRED === $status['state'] ) {
			return $status['days_left'] >= -self::EXPIRED_REMINDER_DAYS && self::STATE_EXPIRED !== $notified ? self::STATE_EXPIRED : null;
		}
		if ( self::STATE_EXPIRING === $status['state'] ) {
			return '' === $notified ? self::STATE_EXPIRING : null;
		}
		return null;
	}

	/**
	 * Every client's CURRENT dated document (the newest date, rule 240) that
	 * is due a reminder today. A newer certificate on file means the old one
	 * is never mentioned.
	 *
	 * @return list<array{document_id: int, client_id: int, expires_on: string, stage: string}>
	 */
	public static function due_reminders(): array {
		global $wpdb;
		$table = DbTables::client_documents();
		$today = self::today();
		$warn  = self::warn_days();

		// Only dates that could be due: from EXPIRED_REMINDER_DAYS ago to the
		// end of the warning window.
		$from = wp_date( 'Y-m-d', (int) strtotime( $today . ' 12:00:00 UTC' ) - self::EXPIRED_REMINDER_DAYS * DAY_IN_SECONDS, new \DateTimeZone( 'UTC' ) );
		$to   = wp_date( 'Y-m-d', (int) strtotime( $today . ' 12:00:00 UTC' ) + $warn * DAY_IN_SECONDS, new \DateTimeZone( 'UTC' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT d.id, d.client_id, d.expires_on, d.expiry_notified
			 FROM %i d
			 INNER JOIN (
				SELECT client_id, MAX(expires_on) AS latest FROM %i WHERE expires_on IS NOT NULL GROUP BY client_id
			 ) m ON m.client_id = d.client_id AND m.latest = d.expires_on
			 WHERE d.expires_on BETWEEN %s AND %s
			 ORDER BY d.expires_on ASC, d.id DESC',
			$table,
			$table,
			$from,
			$to
		) );

		$out  = [];
		$seen = [];
		foreach ( (array) $rows as $row ) {
			$client = (int) $row->client_id;
			if ( isset( $seen[ $client ] ) ) {
				continue; // Two documents with the same newest date: one email.
			}
			$seen[ $client ] = true;
			$expires         = substr( (string) $row->expires_on, 0, 10 );
			$stage           = self::reminder_stage( $expires, $today, $warn, (string) ( $row->expiry_notified ?? '' ) );
			if ( null !== $stage ) {
				$out[] = [ 'document_id' => (int) $row->id, 'client_id' => $client, 'expires_on' => $expires, 'stage' => $stage ];
			}
		}
		return $out;
	}

	/** Records that a document's reminder for this stage went out. */
	public static function mark_notified( int $document_id, string $stage ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET expiry_notified = %s WHERE id = %d', DbTables::client_documents(), $stage, $document_id ) );
	}

	// -------------------------------------------------------------------------
	// Internals
	// -------------------------------------------------------------------------

	/** The latest expiry date among the client's documents, or null. */
	private static function latest_expiry( int $client_id ): ?string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$latest = $wpdb->get_var( $wpdb->prepare(
			'SELECT MAX(expires_on) FROM %i WHERE client_id = %d AND expires_on IS NOT NULL',
			DbTables::client_documents(),
			$client_id
		) );
		return is_string( $latest ) && '' !== $latest ? substr( $latest, 0, 10 ) : null;
	}

	/** Today's date in the studio's time zone. */
	private static function today(): string {
		return wp_date( 'Y-m-d' );
	}

	/** A stored date the site's way. */
	public static function format_date( string $ymd ): string {
		$ts = strtotime( $ymd . ' 12:00:00 UTC' );
		return false === $ts ? $ymd : wp_date( (string) get_option( 'date_format', 'Y-m-d' ), $ts, new \DateTimeZone( 'UTC' ) );
	}

	/** "Medical certificate" → "medical certificate" inside a sentence. */
	public static function lower( string $name ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $name ) : strtolower( $name );
	}

	private static function is_staff(): bool {
		return current_user_can( 'gg_manage_bookings' ) || current_user_can( Capabilities::WORK_FRONT_DESK );
	}
}
