<?php
/**
 * One short "something changed on your account" email (rule 187).
 *
 * Every account update a client is told about — a late cancel, a refund,
 * studio credit or sessions added or taken away by the studio, a voided
 * invoice, a membership the studio cancelled — goes out through this one
 * class. What it says is decided by `Services\AccountNotice`, which builds a
 * plain summary (heading, one sentence, a few "what changed" rows, an
 * optional note) and picks the message id; this class only renders and
 * sends it, so every account notice looks the same.
 *
 * Operational (never marketing): sent even to someone who opted out of news.
 * The message id is the notification_type, so each kind is its own row in
 * Pulse → Messages and in gg_notifications_log.
 *
 * @package GatherGrove\Booking\Notifications
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\ClientService;

final class AccountUpdateEmail extends EmailNotification {

	private string $recipient_email = '';
	private string $recipient_name  = '';
	private ?int $recipient_user_id = null;

	/**
	 * @param string               $message_id  A MessageHandshake::transactional() id (the notification_type).
	 * @param int                  $client_id   gg_clients.id of the person whose account changed.
	 * @param array<string, mixed> $summary     {subject, heading, intro, rows: list<array{0:string,1:string}>,
	 *                                          note, related_type, related_id, class_id, to_email, to_user_id}.
	 */
	public function __construct(
		private readonly string $message_id,
		private readonly int $client_id,
		private readonly array $summary
	) {
		$this->load();
	}

	public function get_recipient(): string {
		return $this->recipient_email;
	}

	/** The name the email greets. */
	public function recipient_name(): string {
		return $this->recipient_name;
	}

	protected function get_subject(): string {
		return (string) ( $this->summary['subject'] ?? '' );
	}

	protected function get_content(): string {
		$rows = array();
		foreach ( (array) ( $this->summary['rows'] ?? array() ) as $row ) {
			if ( is_array( $row ) && isset( $row[0], $row[1] ) && '' !== (string) $row[1] ) {
				$rows[] = array( (string) $row[0], (string) $row[1] );
			}
		}

		return $this->get_template(
			'account-update.php',
			array(
				'client_name' => $this->recipient_name,
				'heading'     => (string) ( $this->summary['heading'] ?? '' ),
				'intro'       => (string) ( $this->summary['intro'] ?? '' ),
				'rows'        => $rows,
				'note'        => (string) ( $this->summary['note'] ?? '' ),
				'class_id'    => (int) ( $this->summary['class_id'] ?? 0 ),
			)
		);
	}

	protected function get_notification_type(): string {
		return $this->message_id;
	}

	protected function get_related_id(): int {
		return (int) ( $this->summary['related_id'] ?? 0 );
	}

	protected function get_related_type(): string {
		return (string) ( $this->summary['related_type'] ?? 'client' );
	}

	protected function get_recipient_user_id(): ?int {
		return $this->recipient_user_id;
	}

	private function load(): void {
		global $wpdb;

		// An explicit address wins (an invoice goes to the WP user it was
		// addressed to); otherwise the client's deliverable address — their
		// own, or a login-less dependent's payer.
		$to_user = (int) ( $this->summary['to_user_id'] ?? 0 );
		if ( $to_user > 0 ) {
			$user = get_userdata( $to_user );
			if ( $user instanceof \WP_User && is_email( $user->user_email ) ) {
				$this->recipient_email   = (string) $user->user_email;
				$this->recipient_name    = (string) $user->display_name;
				$this->recipient_user_id = $to_user;
				return;
			}
		}

		$to_email = (string) ( $this->summary['to_email'] ?? '' );
		if ( '' !== $to_email && is_email( $to_email ) ) {
			$this->recipient_email = $to_email;
		} else {
			$this->recipient_email = ClientService::deliverable_email( $this->client_id );
		}

		$this->recipient_name = ClientService::display_name( $this->client_id );
		if ( $this->client_id > 0 ) {
			$user_id = (int) $wpdb->get_var(
				$wpdb->prepare( 'SELECT user_id FROM %i WHERE id = %d', DbTables::clients(), $this->client_id )
			);
			if ( $user_id > 0 ) {
				$this->recipient_user_id = $user_id;
				if ( '' === $this->recipient_name ) {
					$user                 = get_userdata( $user_id );
					$this->recipient_name = $user instanceof \WP_User ? (string) $user->display_name : '';
				}
			}
		}
	}
}
