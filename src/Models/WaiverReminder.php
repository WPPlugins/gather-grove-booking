<?php
/**
 * The waiver-reminder ledger — who was chased for which waiver version, when,
 * and whether a person or the daily sweep sent it.
 *
 * @package GatherGrove\Booking\Models
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Models;

defined( 'ABSPATH' ) || exit;

final class WaiverReminder {

	public const TRIGGER_AUTO   = 'auto';
	public const TRIGGER_MANUAL = 'manual';

	/**
	 * Records one reminder email: one row per waiver it asked for.
	 *
	 * @param int[] $waiver_ids
	 */
	public static function record( int $client_id, array $waiver_ids, string $trigger, bool $sent, string $recipient_email = '' ): void {
		global $wpdb;

		if ( $client_id <= 0 ) {
			return;
		}

		$trigger = self::TRIGGER_MANUAL === $trigger ? self::TRIGGER_MANUAL : self::TRIGGER_AUTO;
		$now     = current_time( 'mysql', true );

		foreach ( array_unique( array_map( 'intval', $waiver_ids ) ) as $waiver_id ) {
			if ( $waiver_id <= 0 ) {
				continue;
			}

			$wpdb->insert(
				DbTables::waiver_reminders(),
				[
					'client_id'       => $client_id,
					'waiver_id'       => $waiver_id,
					'version'         => substr( (string) get_post_meta( $waiver_id, 'gg_waiver_version', true ), 0, 50 ),
					'trigger_type'    => $trigger,
					'status'          => $sent ? 'sent' : 'failed',
					'recipient_email' => substr( $recipient_email, 0, 200 ),
					'sent_at'         => $now,
				],
				[ '%d', '%d', '%s', '%s', '%s', '%s', '%s' ]
			);
		}
	}

	/**
	 * How many AUTOMATIC reminders went out for this waiver at this version
	 * after $since (UTC, 'Y-m-d H:i:s'; '' = ever).
	 *
	 * `$since` is the client's latest signature on the waiver, so a signature
	 * that later lapses starts a fresh allowance rather than inheriting the
	 * reminders sent before they first signed.
	 */
	public static function count_auto( int $client_id, int $waiver_id, string $version, string $since = '' ): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				 WHERE client_id = %d AND waiver_id = %d AND version = %s
				   AND trigger_type = %s AND status = 'sent'
				   AND sent_at > %s",
				DbTables::waiver_reminders(),
				$client_id,
				$waiver_id,
				$version,
				self::TRIGGER_AUTO,
				// Never compare a DATETIME with '' — a hard error on MySQL 8
				// strict mode (the 1.157.0 lesson). "Ever" is the epoch.
				'' === $since ? '1970-01-01 00:00:00' : $since
			)
		);
	}

	/**
	 * When this client was last sent ANY waiver reminder (either trigger),
	 * or '' when never. The spacing rule reads this, so a studio pressing
	 * send by hand also holds the sweep off for a few days.
	 */
	public static function last_sent_at( int $client_id ): string {
		global $wpdb;

		return (string) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT MAX( sent_at ) FROM %i WHERE client_id = %d AND status = 'sent'",
				DbTables::waiver_reminders(),
				$client_id
			)
		);
	}

	/**
	 * Per-client reminder history for one waiver, for the compliance screen:
	 * how many were sent at the waiver's current version and when the last
	 * one went out.
	 *
	 * @param int[] $client_ids
	 * @return array<int, array{count:int, last:string}>
	 */
	public static function summary_for( array $client_ids, int $waiver_id ): array {
		global $wpdb;

		$ids = array_values( array_filter( array_map( 'intval', $client_ids ), static fn( int $id ): bool => $id > 0 ) );
		if ( [] === $ids || $waiver_id <= 0 ) {
			return [];
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT client_id, COUNT(*) AS sent_count, MAX( sent_at ) AS last_sent
				 FROM %i
				 WHERE waiver_id = %d AND version = %s AND status = 'sent'
				   AND FIND_IN_SET( client_id, %s )
				 GROUP BY client_id",
				DbTables::waiver_reminders(),
				$waiver_id,
				(string) get_post_meta( $waiver_id, 'gg_waiver_version', true ),
				implode( ',', $ids )
			)
		);

		$out = [];
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row->client_id ] = [
				'count' => (int) $row->sent_count,
				'last'  => (string) $row->last_sent,
			];
		}

		return $out;
	}
}
