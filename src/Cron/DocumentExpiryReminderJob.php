<?php
/**
 * Daily document-expiry reminder sweep (1.272.0, rule 240).
 *
 * Finds every client whose current dated document (a medical certificate)
 * has just entered the warning window, or expired in the last two weeks,
 * and emails them once for each ({@see ExpiringDocuments::due_reminders()}).
 * The stage sent is stored on the document row, so a re-run the same day,
 * or the next, sends nothing new; a new date on the document starts over.
 *
 * Off switch: Booking → Settings → Booking → Medical certificates
 * (`booking.document_expiry_reminders`, default on). A studio that never
 * gives a document a date sends nothing at all.
 *
 * @package GatherGrove\Booking\Cron
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Cron;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Notifications\DocumentExpiryReminderEmail;
use GatherGrove\Booking\Services\ExpiringDocuments;
use GatherGrove\Booking\Utilities\Logger;

final class DocumentExpiryReminderJob {

	/** WP-Cron hook. Keep in sync with CronManager::HOOK_DOCUMENT_EXPIRY. */
	public const HOOK = 'gather_grove_document_expiry_sweep';

	/** Clients emailed per run: a bounded day's work. */
	private const MAX_SENDS_PER_RUN = 200;

	public function run(): void {
		self::sweep();
	}

	/**
	 * One pass. Public + static so tests (and WP-CLI) can run it.
	 *
	 * @return array{due: int, sent: int, failed: int, no_email: int}
	 */
	public static function sweep(): array {
		$report = [ 'due' => 0, 'sent' => 0, 'failed' => 0, 'no_email' => 0 ];

		if ( ! ExpiringDocuments::reminders_enabled() ) {
			return $report;
		}

		$due            = ExpiringDocuments::due_reminders();
		$report['due']  = count( $due );

		foreach ( $due as $item ) {
			if ( $report['sent'] >= self::MAX_SENDS_PER_RUN ) {
				break;
			}

			$mail = new DocumentExpiryReminderEmail( $item['client_id'], $item['document_id'], $item['stage'], $item['expires_on'] );
			if ( '' === $mail->get_recipient() ) {
				// Nobody to tell: mark it so the desk warning stays the only
				// signal and the sweep doesn't retry every morning.
				ExpiringDocuments::mark_notified( $item['document_id'], $item['stage'] );
				++$report['no_email'];
				continue;
			}

			if ( $mail->send() ) {
				ExpiringDocuments::mark_notified( $item['document_id'], $item['stage'] );
				++$report['sent'];
			} else {
				++$report['failed'];
			}
		}

		if ( $report['due'] > 0 ) {
			Logger::info( 'Document expiry reminders', $report );
		}

		return $report;
	}
}
