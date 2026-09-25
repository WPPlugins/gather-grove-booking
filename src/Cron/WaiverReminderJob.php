<?php
/**
 * Daily waiver-reminder sweep (1.188.0).
 *
 * Every self-serve checkout stops at the waiver gate, but six paths let a
 * booking through on purpose and stamp "⚠ Waiver pending" instead: admin
 * booking, instructor walk-in, a gifted seat, membership auto-enrolment, a
 * named guest seat, and a guest under `guest_waiver_mode = pending`. A waiver
 * revised or expired after someone booked lands them in the same place. Until
 * now nothing followed any of them up unless a person opened the Waivers
 * screen and pressed send.
 *
 * Once a day this finds every client with a CONFIRMED booking on a scheduled
 * session in the next `general.waiver_reminder_days_ahead` days (default 7)
 * whose signature on a waiver that booking requires is missing, outdated or
 * expired, and emails them the existing signing link
 * ({@see \GatherGrove\Booking\Notifications\WaiverReminderEmail}).
 *
 * Guard rails, all read from the gg_waiver_reminders ledger:
 *  - at most {@see self::MAX_PER_VERSION} automatic reminders per client per
 *    waiver version (a signature that later lapses starts a fresh allowance);
 *  - at least {@see self::MIN_GAP_DAYS} days since the last reminder of ANY
 *    kind, so a studio's hand-sent reminder also holds this one off;
 *  - no email on file → skipped, and surfaced on the Waivers screen instead.
 *
 * Off switch: Settings → General → Waivers → Automatic Waiver Reminders
 * (`general.waiver_auto_reminders`, default on).
 *
 * @package GatherGrove\Booking\Cron
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Cron;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Models\WaiverReminder;
use GatherGrove\Booking\Models\WaiverSignature;
use GatherGrove\Booking\Notifications\WaiverReminderEmail;
use GatherGrove\Booking\Services\WaiverService;
use GatherGrove\Booking\Utilities\Logger;

final class WaiverReminderJob {

	/** WP-Cron hook. Keep in sync with CronManager::HOOK_WAIVER_REMINDERS. */
	public const HOOK = 'gather_grove_waiver_reminder_sweep';

	/** Automatic reminders per client per waiver version. */
	public const MAX_PER_VERSION = 2;

	/** Minimum days between two reminders to the same client. */
	public const MIN_GAP_DAYS = 3;

	/** Clients emailed per run — a bounded day's work on a very large roster. */
	private const MAX_SENDS_PER_RUN = 200;

	public function run(): void {
		self::sweep();
	}

	public static function enabled(): bool {
		return '1' === (string) SettingsManager::get( 'general.waiver_auto_reminders', '1' );
	}

	public static function days_ahead(): int {
		return max( 1, min( 60, (int) SettingsManager::get( 'general.waiver_reminder_days_ahead', 7 ) ) );
	}

	/**
	 * One pass. Public + static so tests (and a studio's WP-CLI) can run it.
	 *
	 * @return array{candidates:int, sent:int, failed:int, no_email:int, capped:int, spaced:int}
	 */
	public static function sweep(): array {
		$report = [
			'candidates' => 0,
			'sent'       => 0,
			'failed'     => 0,
			'no_email'   => 0,
			'capped'     => 0,
			'spaced'     => 0,
		];

		if ( ! self::enabled() ) {
			return $report;
		}

		$owing = self::clients_owing_for_upcoming( self::days_ahead() );
		$report['candidates'] = count( $owing );

		foreach ( $owing as $client_id => $waiver_ids ) {
			if ( $report['sent'] >= self::MAX_SENDS_PER_RUN ) {
				break;
			}

			if ( ! self::under_cap( $client_id, $waiver_ids ) ) {
				++$report['capped'];
				continue;
			}

			if ( self::too_soon( $client_id ) ) {
				++$report['spaced'];
				continue;
			}

			$mail = new WaiverReminderEmail( $client_id );

			if ( '' === $mail->get_recipient() ) {
				++$report['no_email'];
				continue;
			}

			if ( ! $mail->is_sendable() ) {
				continue;
			}

			$ok = $mail->send();

			WaiverReminder::record(
				$client_id,
				array_values( array_unique( array_merge( $waiver_ids, $mail->get_waiver_ids() ) ) ),
				WaiverReminder::TRIGGER_AUTO,
				$ok,
				$mail->get_recipient()
			);

			++$report[ $ok ? 'sent' : 'failed' ];
		}

		if ( $report['candidates'] > 0 ) {
			Logger::info( 'WaiverReminderJob: daily waiver reminder sweep', $report );
		}

		return $report;
	}

	/**
	 * Clients with a confirmed booking on a scheduled session starting in the
	 * next $days days who do not hold a valid signature on a waiver that
	 * booking requires — the booking gate's own question (studio waivers +
	 * the class's or service's own), asked of bookings that skipped the gate
	 * or have gone stale since.
	 *
	 * @return array<int, int[]> client_id => unsigned waiver ids
	 */
	public static function clients_owing_for_upcoming( int $days ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT b.client_id, s.class_id, s.service_id
				 FROM %i b
				 INNER JOIN %i s ON s.id = b.session_id
				 WHERE b.status = 'confirmed'
				   AND b.client_id IS NOT NULL AND b.client_id > 0
				   AND b.is_demo = 0
				   AND s.status = 'scheduled'
				   AND s.start_datetime >= UTC_TIMESTAMP()
				   AND s.start_datetime < DATE_ADD( UTC_TIMESTAMP(), INTERVAL %d DAY )
				 ORDER BY b.client_id ASC",
				DbTables::bookings(),
				DbTables::sessions(),
				max( 1, $days )
			)
		);

		$required_memo = [];
		$owing         = [];

		foreach ( (array) $rows as $row ) {
			$client_id  = (int) $row->client_id;
			$service_id = (int) ( $row->service_id ?? 0 );
			$subject    = $service_id > 0 ? 's' . $service_id : 'c' . (int) ( $row->class_id ?? 0 );

			if ( ! isset( $required_memo[ $subject ] ) ) {
				$required_memo[ $subject ] = $service_id > 0
					? WaiverService::get_required_waiver_ids_for( $service_id, 'gg_service_required_waiver' )
					: WaiverService::get_required_waiver_ids_for( (int) ( $row->class_id ?? 0 ), 'gg_class_required_waiver' );
			}

			foreach ( $required_memo[ $subject ] as $waiver_id ) {
				if ( in_array( (int) $waiver_id, $owing[ $client_id ] ?? [], true ) ) {
					continue;
				}
				if ( ! WaiverService::has_valid_signature( $client_id, (int) $waiver_id ) ) {
					$owing[ $client_id ][] = (int) $waiver_id;
				}
			}
		}

		return $owing;
	}

	/**
	 * True while at least one owed waiver still has automatic reminders left
	 * at its current version. Reminders sent before the client's latest
	 * signature do not count — they were for an earlier round.
	 *
	 * @param int[] $waiver_ids
	 */
	private static function under_cap( int $client_id, array $waiver_ids ): bool {
		foreach ( $waiver_ids as $waiver_id ) {
			$version = (string) get_post_meta( $waiver_id, 'gg_waiver_version', true );
			$latest  = WaiverSignature::find_latest( $client_id, $waiver_id );
			$since   = null !== $latest ? (string) $latest->signed_at : '';

			if ( WaiverReminder::count_auto( $client_id, $waiver_id, $version, $since ) < self::MAX_PER_VERSION ) {
				return true;
			}
		}

		return false;
	}

	/** True when the client was reminded (either way) within the spacing window. */
	private static function too_soon( int $client_id ): bool {
		$last = WaiverReminder::last_sent_at( $client_id );
		if ( '' === $last ) {
			return false;
		}

		$last_ts = strtotime( $last . ' UTC' );

		return false !== $last_ts && ( time() - $last_ts ) < self::MIN_GAP_DAYS * DAY_IN_SECONDS;
	}
}
