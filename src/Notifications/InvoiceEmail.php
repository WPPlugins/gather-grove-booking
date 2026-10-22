<?php
/**
 * Sends an invoice email to a client with a Stripe Payment Link.
 *
 * Constructed with a hydrated invoice stdClass, the recipient WP_User,
 * and the payment URL. Subject and body support per-template editing
 * via EmailSettings::TEMPLATE_KEYS.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Utilities\DateTimeHelper;

final class InvoiceEmail extends EmailNotification {

	private object   $invoice;
	private \WP_User $user;
	private string   $payment_url;
	private string   $studio_name;
	private string   $currency;

	/**
	 * @param object   $invoice     Hydrated invoice stdClass from Invoice::find().
	 * @param \WP_User $user        Recipient WP user.
	 * @param string   $payment_url Stripe Payment Link URL.
	 */
	public function __construct( object $invoice, \WP_User $user, string $payment_url ) {
		$this->invoice     = $invoice;
		$this->user        = $user;
		$this->payment_url = $payment_url;
		$this->studio_name = (string) SettingsManager::get( 'branding.studio_name', (string) get_bloginfo( 'name' ) );
		$this->currency    = (string) SettingsManager::get( 'general.currency', 'USD' );
	}

	public function get_recipient(): string {
		return $this->user->user_email;
	}

	protected function get_subject(): string {
		$stored = (string) SettingsManager::get( 'email.templates.invoice.subject', '' );
		if ( '' !== $stored ) {
			return $this->replace_placeholders( $stored );
		}

		return sprintf(
			/* translators: 1: invoice number  2: studio name */
			__( 'Invoice %1$s from %2$s', 'gather-grove-booking' ),
			$this->invoice->gg_invoice_number,
			$this->studio_name
		);
	}

	protected function get_content(): string {
		$stored_body = (string) SettingsManager::get( 'email.templates.invoice.body', '' );
		$intro       = '' !== $stored_body ? $this->replace_placeholders( $stored_body ) : '';

		$timezone    = DateTimeHelper::get_site_timezone();
		$date_format = SettingsManager::get( 'general.date_format', 'F j, Y' );
		$expires_str = '';
		if ( '' !== (string) $this->invoice->gg_invoice_expires_at ) {
			try {
				$expires_str = DateTimeHelper::wp_format( DateTimeHelper::to_local(
					DateTimeHelper::from_db( (string) $this->invoice->gg_invoice_expires_at ),
					$timezone
				), (string) $date_format );
			} catch ( \Throwable $e ) {
				$expires_str = (string) $this->invoice->gg_invoice_expires_at;
			}
		}

		$linked_name = '';
		$linked_type = (string) $this->invoice->gg_invoice_linked_type;
		$linked_id   = (int) $this->invoice->gg_invoice_linked_id;
		if ( '' !== $linked_type && $linked_id > 0 ) {
			if ( 'booking' === $linked_type ) {
				/* translators: %d: booking ID number */
			$linked_name = sprintf( __( 'Booking #%d', 'gather-grove-booking' ), $linked_id );
			} elseif ( 'enrollment' === $linked_type ) {
				$linked_name = \GatherGrove\Booking\Models\Invoice::enrollment_link_label( $linked_id, false );
			} elseif ( 'seats' === $linked_type || 'rental' === $linked_type ) {
				$linked_name = (string) $this->invoice->post_content;
			} else {
				$linked_post = get_post( $linked_id );
				$linked_name = $linked_post
					? html_entity_decode( get_the_title( $linked_post ) )
					: ucfirst( $linked_type ) . ' #' . $linked_id;
			}
		}

		$tokens = [
			'{client_name}'    => (string) $this->user->display_name,
			'{invoice_number}' => (string) $this->invoice->gg_invoice_number,
			'{amount}'         => $this->format_currency( $this->invoice->gg_invoice_amount, $this->currency ),
			'{description}'    => (string) $this->invoice->post_content,
			'{payment_url}'    => (string) $this->payment_url,
			'{expires_date}'   => $expires_str,
			'{studio_name}'    => $this->studio_name,
		];

		return $this->get_template(
			'invoice.php',
			[
				'client_name'        => $this->user->display_name,
				'invoice_number'     => $this->invoice->gg_invoice_number,
				'amount'             => $this->format_currency( $this->invoice->gg_invoice_amount, $this->currency ),
				'description'        => $this->invoice->post_content,
				'payment_url'        => $this->payment_url,
				'expires_date'       => $expires_str,
				'linked_object_name' => $linked_name,
				'studio_name'        => $this->studio_name,
				'intro'              => $intro,
				// Rule 184: the terms the billed booking / seats / course follow.
				'refund_terms'       => \GatherGrove\Booking\Services\RefundTerms::notice_for_invoice( $this->invoice ),
				'heading'            => $this->template_heading_for( 'invoice', '', $tokens ),
				'extra_info' => $this->template_extra_info_for( 'invoice', '', $tokens ),
				'cta_label'  => $this->template_cta_label_for( 'invoice', __( 'Pay Now', 'gather-grove-booking' ), $tokens ),
				'cta_url'    => $this->template_cta_url_for( 'invoice', $this->payment_url ),
				'signoff'            => $this->template_signoff_for( 'invoice', '', $tokens ),
			]
		);
	}

	protected function get_notification_type(): string {
		return 'invoice';
	}

	protected function get_related_id(): int {
		return $this->invoice->id;
	}

	protected function get_related_type(): string {
		return 'invoice';
	}

	protected function get_recipient_user_id(): ?int {
		return $this->user->ID;
	}

	private function replace_placeholders( string $text ): string {
		$timezone    = DateTimeHelper::get_site_timezone();
		$date_format = SettingsManager::get( 'general.date_format', 'F j, Y' );

		$expires_str = '';
		if ( '' !== (string) $this->invoice->gg_invoice_expires_at ) {
			try {
				$expires_str = DateTimeHelper::wp_format( DateTimeHelper::to_local(
					DateTimeHelper::from_db( (string) $this->invoice->gg_invoice_expires_at ),
					$timezone
				), (string) $date_format );
			} catch ( \Throwable $e ) {
				$expires_str = (string) $this->invoice->gg_invoice_expires_at;
			}
		}

		return str_replace(
			[
				'{client_name}',
				'{invoice_number}',
				'{amount}',
				'{description}',
				'{payment_url}',
				'{expires_date}',
				'{studio_name}',
			],
			[
				$this->user->display_name,
				$this->invoice->gg_invoice_number,
				$this->format_currency( $this->invoice->gg_invoice_amount, $this->currency ),
				$this->invoice->post_content,
				$this->payment_url,
				$expires_str,
				$this->studio_name,
			],
			$text
		);
	}
}
