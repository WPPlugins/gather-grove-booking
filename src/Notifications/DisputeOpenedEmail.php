<?php
/**
 * The email a manager gets when a client disputes a payment with their bank
 * (a chargeback; access & money spec §3.5, rule 214). The bell is the fast
 * surface; this one reaches a manager who is not on the site — the respond-by
 * date is days away, not weeks.
 *
 * All context arrives as plain values (Disputes::describe()), so the words
 * can be tested without a database.
 *
 * @package GatherGrove\Booking\Notifications
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;

final class DisputeOpenedEmail extends EmailNotification {

	/**
	 * @param array{who: string, what: string, amount: string, reason: string, due: string} $ctx
	 */
	public function __construct(
		private readonly string $recipient,
		private readonly ?int $recipient_uid,
		private readonly int $dispute_id,
		private readonly array $ctx,
		private readonly string $stripe_url
	) {}

	public function get_recipient(): string {
		return $this->recipient;
	}

	protected function get_recipient_user_id(): ?int {
		return $this->recipient_uid;
	}

	protected function get_notification_type(): string {
		return 'dispute_opened';
	}

	protected function get_related_id(): int {
		return $this->dispute_id;
	}

	protected function get_related_type(): string {
		return 'dispute';
	}

	/** Staff mail: the staff footer line (rule 180). */
	protected function audience(): string {
		return 'staff';
	}

	public function get_subject(): string {
		return sprintf(
			/* translators: 1: client name, 2: amount */
			__( 'Chargeback: %1$s disputed %2$s', 'gather-grove-booking' ),
			(string) ( $this->ctx['who'] ?? '' ),
			(string) ( $this->ctx['amount'] ?? '' )
		);
	}

	public function get_content(): string {
		$due  = (string) ( $this->ctx['due'] ?? '' );
		$lead = '' !== $due
			? sprintf(
				/* translators: %s: respond-by date */
				__( 'A client disputed a payment with their bank. Stripe has taken the money back for now. Send Stripe your evidence by %s — a booking history and your policies usually win it. Their access is unchanged unless the dispute is lost.', 'gather-grove-booking' ),
				$due
			)
			: __( 'A client disputed a payment with their bank. Stripe has taken the money back for now. Send Stripe your evidence — a booking history and your policies usually win it. Their access is unchanged unless the dispute is lost.', 'gather-grove-booking' );

		return $this->get_template(
			'dispute-opened.php',
			[
				'lead'        => $lead,
				'client'      => (string) ( $this->ctx['who'] ?? '' ),
				'amount'      => (string) ( $this->ctx['amount'] ?? '' ),
				'what'        => (string) ( $this->ctx['what'] ?? '' ),
				'reason'      => (string) ( $this->ctx['reason'] ?? '' ),
				'due'         => $due,
				'cta_label'   => __( 'Respond in Stripe', 'gather-grove-booking' ),
				'cta_url'     => $this->stripe_url,
				'studio_name' => (string) SettingsManager::get( 'branding.studio_name', 'Studio' ),
			]
		);
	}
}
