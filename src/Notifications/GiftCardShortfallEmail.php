<?php
/**
 * The email a manager gets when a gift card was refunded after its value
 * had already gone into a client's studio credit — and some of that credit
 * was spent (access & money spec §3.6, §9 Q4; rule 215). Booking took back
 * what was left and never takes a balance below zero; this tells staff the
 * rest, so they can decide whether to ask for it.
 *
 * All context arrives as plain values, so the words can be tested without a
 * database.
 *
 * @package GatherGrove\Booking\Notifications
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;

final class GiftCardShortfallEmail extends EmailNotification {

	/**
	 * @param array{who: string, code: string, refunded: string, taken: string, shortfall: string} $ctx
	 */
	public function __construct(
		private readonly string $recipient,
		private readonly ?int $recipient_uid,
		private readonly int $gift_card_id,
		private readonly array $ctx,
		private readonly string $client_url
	) {}

	public function get_recipient(): string {
		return $this->recipient;
	}

	protected function get_recipient_user_id(): ?int {
		return $this->recipient_uid;
	}

	protected function get_notification_type(): string {
		return 'gift_card_shortfall';
	}

	protected function get_related_id(): int {
		return $this->gift_card_id;
	}

	protected function get_related_type(): string {
		return 'gift_card';
	}

	/** Staff mail: the staff footer line (rule 180). */
	protected function audience(): string {
		return 'staff';
	}

	public function get_subject(): string {
		return sprintf(
			/* translators: 1: client name, 2: amount */
			__( 'Gift card refund: %1$s had already spent %2$s of it', 'gather-grove-booking' ),
			(string) ( $this->ctx['who'] ?? '' ),
			(string) ( $this->ctx['shortfall'] ?? '' )
		);
	}

	public function get_content(): string {
		return $this->get_template(
			'gift-card-shortfall.php',
			[
				'lead'        => sprintf(
					/* translators: 1: amount taken back, 2: amount still out */
					__( 'A gift card was refunded after its value had gone into this client\'s studio credit, and they had spent some of it. Booking took back the %1$s that was left and kept their balance at zero. The other %2$s has been spent: decide whether to ask them for it.', 'gather-grove-booking' ),
					(string) ( $this->ctx['taken'] ?? '' ),
					(string) ( $this->ctx['shortfall'] ?? '' )
				),
				'client'      => (string) ( $this->ctx['who'] ?? '' ),
				'code'        => (string) ( $this->ctx['code'] ?? '' ),
				'refunded'    => (string) ( $this->ctx['refunded'] ?? '' ),
				'taken'       => (string) ( $this->ctx['taken'] ?? '' ),
				'shortfall'   => (string) ( $this->ctx['shortfall'] ?? '' ),
				'cta_label'   => __( 'Open their client page', 'gather-grove-booking' ),
				'cta_url'     => $this->client_url,
				'studio_name' => (string) SettingsManager::get( 'branding.studio_name', 'Studio' ),
			]
		);
	}
}
