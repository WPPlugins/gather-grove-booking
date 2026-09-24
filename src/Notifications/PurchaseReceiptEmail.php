<?php
/**
 * Sends a purchase receipt to the BUYER for any commerce purchase — a class
 * pack, membership, enrollment course, or gift card. Self-purchases and gifts
 * both get one; on a gift the copy reframes as "your gift to {recipient} is
 * confirmed" (the recipient separately gets their own access/welcome/delivery
 * notification — this is the buyer's money-side receipt).
 *
 * Constructed with already-resolved data (the source rows differ per flow —
 * gg_client_packages, gg_enrollments, gg_gift_cards — so there is no single
 * id to load from). Dispatched post-settle from NotificationService listeners
 * on the package/membership/gift-card/enrollment settle hooks (rule 7 / rule
 * 86 discipline: never on a failed charge).
 *
 * @package GatherGrove\Booking\Notifications
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Utilities\LabelHelper;

final class PurchaseReceiptEmail extends EmailNotification {

	/**
	 * @param string   $buyer_email          Buyer's email (the TO address).
	 * @param string   $buyer_name           Buyer's display name.
	 * @param string   $item_name            What was bought (package title, course title, "$50 Gift Card", …).
	 * @param string   $item_type            One of: package | membership | enrollment | gift_card.
	 * @param float    $amount               Amount charged.
	 * @param string   $currency             ISO 4217 code.
	 * @param string   $recipient_name       Non-empty only when the buyer bought FOR someone else
	 *                                       (a true gift OR a household member they manage).
	 * @param int|null $buyer_user_id        Buyer's WP user id (audit log), or null.
	 * @param bool     $is_true_gift         True for an actual gift (warmer "your gift to X" copy);
	 *                                       false for a household-member purchase ("your purchase for X").
	 */
	public function __construct(
		private readonly string $buyer_email,
		private readonly string $buyer_name,
		private readonly string $item_name,
		private readonly string $item_type,
		private readonly float $amount,
		private readonly string $currency = 'USD',
		private readonly string $recipient_name = '',
		private readonly ?int $buyer_user_id = null,
		private readonly bool $is_true_gift = false
	) {}

	public function get_recipient(): string {
		return $this->buyer_email;
	}

	protected function get_recipient_user_id(): ?int {
		return ( null !== $this->buyer_user_id && $this->buyer_user_id > 0 ) ? $this->buyer_user_id : null;
	}

	protected function get_notification_type(): string {
		return 'purchase_receipt';
	}

	protected function get_related_type(): string {
		return $this->item_type;
	}

	/** Bought for someone else (true gift OR a managed household member). */
	private function is_for_other(): bool {
		return '' !== trim( $this->recipient_name );
	}

	/** Human label for the product kind. */
	private function type_label(): string {
		switch ( $this->item_type ) {
			case 'membership':
				return __( 'Membership', 'gather-grove-booking' );
			case 'enrollment':
				return __( 'Course', 'gather-grove-booking' );
			case 'gift_card':
				return __( 'Gift Card', 'gather-grove-booking' );
			default:
				// Follows the Custom Label: "Session Pack", "Gathering Pack".
				return sprintf(
					/* translators: %s: the studio's word for a class (e.g. "Class", "Session") */
					__( '%s Pack', 'gather-grove-booking' ),
					LabelHelper::class_singular()
				);
		}
	}

	protected function get_subject(): string {
		$studio = (string) SettingsManager::get( 'branding.studio_name', (string) get_bloginfo( 'name' ) );

		if ( $this->is_for_other() && $this->is_true_gift ) {
			return sprintf(
				/* translators: 1: recipient name, 2: studio name */
				__( 'Your gift to %1$s is confirmed — %2$s', 'gather-grove-booking' ),
				$this->recipient_name,
				$studio
			);
		}

		return sprintf(
			/* translators: %s: studio name */
			__( 'Purchase confirmed — %s', 'gather-grove-booking' ),
			$studio
		);
	}

	protected function get_content(): string {
		return $this->get_template( 'purchase-receipt.php', [
			'buyer_name'     => $this->buyer_name,
			'item_name'      => $this->item_name,
			'type_label'     => $this->type_label(),
			'amount_display' => $this->format_currency( $this->amount, $this->currency ),
			'is_for_other'   => $this->is_for_other(),
			'is_true_gift'   => $this->is_true_gift,
			'recipient'      => $this->recipient_name,
		] );
	}
}
