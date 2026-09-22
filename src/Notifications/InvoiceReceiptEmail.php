<?php
declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;

/**
 * Receipt for a paid invoice.
 *
 * Every other way of paying a studio already receipts the payer — a package
 * or membership purchase sends `PurchaseReceiptEmail`, an enrollment sends
 * one, a class booking's confirmation carries the amount. Paying an invoice
 * sent **nothing at all**: `InvoiceService::process_payment_completion()`
 * marked the invoice paid, logged the transaction, fulfilled whatever was
 * attached, fired `gather_grove_invoice_paid` — and nothing listened.
 *
 * Stripe did not cover for it either. A Payment Link is created with no
 * customer and no `receipt_email`, so Stripe issues no receipt unless the
 * studio has separately enabled account-wide payment emails. The first real
 * customer to pay an invoice on a live site asked where her receipt was, and
 * the honest answer was that one had never been possible.
 *
 * Deliberately its own notification type rather than a reuse of
 * `PurchaseReceiptEmail`: an invoice is not a product. It has a number that
 * matters for the payer's records, it may cover something with no package
 * behind it (a month's tuition, a deposit), and its description is written by
 * the studio rather than derived from a catalogue item.
 */
final class InvoiceReceiptEmail extends EmailNotification {

	/**
	 * @param string $payer_email    TO address.
	 * @param string $payer_name     Display name for the greeting.
	 * @param string $invoice_number Human handle, e.g. INV-2026-0001.
	 * @param float  $amount         Amount paid.
	 * @param string $currency       ISO 4217 code.
	 * @param string $description    What the invoice was for; may be blank.
	 * @param string $paid_on        Formatted local date the payment settled.
	 * @param ?int   $payer_user_id  WP user id for the audit log, or null.
	 */
	public function __construct(
		private readonly string $payer_email,
		private readonly string $payer_name,
		private readonly string $invoice_number,
		private readonly float $amount,
		private readonly string $currency = 'USD',
		private readonly string $description = '',
		private readonly string $paid_on = '',
		private readonly ?int $payer_user_id = null
	) {}

	public function get_recipient(): string {
		return $this->payer_email;
	}

	protected function get_recipient_user_id(): ?int {
		return ( null !== $this->payer_user_id && $this->payer_user_id > 0 ) ? $this->payer_user_id : null;
	}

	protected function get_notification_type(): string {
		return 'invoice_receipt';
	}

	protected function get_related_type(): string {
		return 'invoice';
	}

	protected function get_subject(): string {
		$studio = (string) SettingsManager::get( 'branding.studio_name', (string) get_bloginfo( 'name' ) );

		return sprintf(
			/* translators: 1: invoice number, 2: studio name */
			__( 'Receipt for %1$s — %2$s', 'gather-grove-booking' ),
			$this->invoice_number,
			$studio
		);
	}

	protected function get_content(): string {
		return $this->get_template( 'invoice-receipt.php', [
			'payer_name'     => $this->payer_name,
			'invoice_number' => $this->invoice_number,
			'amount_display' => $this->format_currency( $this->amount, $this->currency ),
			'description'    => $this->description,
			'paid_on'        => $this->paid_on,
		] );
	}
}
