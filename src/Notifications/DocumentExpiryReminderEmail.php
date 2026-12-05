<?php
/**
 * Document expiry reminder — "your medical certificate runs out soon" /
 * "… has run out" (1.272.0, rule 240).
 *
 * Sent by the daily {@see \GatherGrove\Booking\Cron\DocumentExpiryReminderJob}
 * at most twice per document: once when it enters the warning window, once
 * in the first two weeks after it expires. The stage sent is recorded on the
 * document row (`expiry_notified`) and cleared when its date changes, so a
 * new date starts again and nothing is ever sent twice.
 *
 * Privacy: the email names the document ("medical certificate") and a date.
 * Never its contents, never a condition, never an attachment.
 *
 * Operational, not marketing: a condition of taking part, like the waiver
 * reminder (rule 99's operational class). Off switch: Booking → Settings →
 * Booking → Medical certificates (`booking.document_expiry_reminders`).
 *
 * @package GatherGrove\Booking\Notifications
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\ExpiringDocuments;

final class DocumentExpiryReminderEmail extends EmailNotification {

	private string $recipient_email = '';
	private string $client_name     = '';
	private int    $user_id         = 0;

	/**
	 * @param int    $client_id  gg_clients.id
	 * @param int    $document_id The dated document the reminder is about.
	 * @param string $stage      ExpiringDocuments::STATE_EXPIRING or STATE_EXPIRED.
	 * @param string $expires_on `YYYY-MM-DD`.
	 */
	public function __construct(
		private readonly int $client_id,
		private readonly int $document_id,
		private readonly string $stage,
		private readonly string $expires_on
	) {
		$this->load();
	}

	public function get_recipient(): string {
		return $this->recipient_email;
	}

	protected function get_subject(): string {
		$studio = (string) SettingsManager::get( 'branding.studio_name', get_bloginfo( 'name' ) );
		$name   = ExpiringDocuments::document_name();

		return ExpiringDocuments::STATE_EXPIRED === $this->stage
			? sprintf(
				/* translators: 1: the document's name, e.g. "Medical certificate"; 2: studio name */
				__( 'Your %1$s has expired — %2$s', 'gather-grove-booking' ),
				ExpiringDocuments::lower( $name ),
				$studio
			)
			: sprintf(
				/* translators: 1: the document's name, e.g. "Medical certificate"; 2: studio name */
				__( 'Your %1$s expires soon — %2$s', 'gather-grove-booking' ),
				ExpiringDocuments::lower( $name ),
				$studio
			);
	}

	protected function get_content(): string {
		$studio = (string) SettingsManager::get( 'branding.studio_name', get_bloginfo( 'name' ) );
		$tokens = [
			'{client_name}' => $this->client_name,
			'{studio_name}' => $studio,
		];

		return $this->get_template(
			'document-expiry-reminder.php',
			[
				'client_name'   => $this->client_name,
				'document_name' => ExpiringDocuments::lower( ExpiringDocuments::document_name() ),
				'expires_on'    => ExpiringDocuments::format_date( $this->expires_on ),
				'is_expired'    => ExpiringDocuments::STATE_EXPIRED === $this->stage,
				'blocks'        => ExpiringDocuments::POLICY_WARN !== ExpiringDocuments::policy(),
				'studio_name'   => $studio,
				'heading'       => $this->template_heading_for( 'document_expiry_reminder', __( 'Time for a new certificate', 'gather-grove-booking' ), $tokens ),
				'signoff'       => $this->template_signoff_for( 'document_expiry_reminder', '', $tokens ),
			]
		);
	}

	protected function get_notification_type(): string {
		return 'document_expiry_reminder';
	}

	protected function get_related_id(): int {
		return $this->document_id;
	}

	protected function get_related_type(): string {
		return 'client_document';
	}

	protected function get_recipient_user_id(): ?int {
		return $this->user_id > 0 ? $this->user_id : null;
	}

	private function load(): void {
		global $wpdb;

		$client = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT c.name, c.user_id, COALESCE( NULLIF( c.email, '' ), u.user_email, '' ) AS email
				 FROM %i c
				 LEFT JOIN {$wpdb->users} u ON u.ID = c.user_id
				 WHERE c.id = %d",
				DbTables::clients(),
				$this->client_id
			)
		);

		if ( null === $client ) {
			return;
		}

		$this->client_name     = (string) ( $client->name ?? '' );
		$this->recipient_email = (string) ( $client->email ?? '' );
		$this->user_id         = (int) ( $client->user_id ?? 0 );
	}
}
