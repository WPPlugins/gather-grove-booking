<?php
/**
 * Sends a gift-card delivery email to the recipient once a purchase settles.
 *
 * Dispatched by NotificationService::on_gift_card_activated() — which only
 * fires from GiftCardService::activate(), i.e. AFTER payment settles (rule 7 /
 * rule 86 discipline: a failed charge never emails a code). Carries the code
 * (the deliverable), the value, the optional gift message, and a redeem CTA.
 *
 * Recipient resolution: the card's recipient_email when set (gift-to-someone),
 * otherwise the purchaser's own email (buy-for-self / print-and-hand-over). If
 * neither resolves, the base-class invalid-recipient guard logs + aborts.
 *
 * @package GatherGrove\Booking\Notifications
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Models\GiftCard;
use GatherGrove\Booking\Utilities\CurrencyHelper;
use GatherGrove\Booking\Utilities\Logger;

final class GiftCardEmail extends EmailNotification {

	private string $recipient_email     = '';
	private ?int   $recipient_user_id_v = null;
	private string $recipient_name      = '';
	private string $sender_name         = '';
	private string $code                = '';
	private string $value_display       = '';
	private string $gift_message        = '';
	private string $card_uuid           = '';
	private string $course_title        = '';
	private string $course_url          = '';

	public function __construct( private readonly int $card_id ) {
		$this->load();
	}

	public function get_recipient(): string {
		return $this->recipient_email;
	}

	protected function get_subject(): string {
		$studio = (string) SettingsManager::get( 'branding.studio_name', get_bloginfo( 'name' ) );
		$stored = (string) SettingsManager::get( 'email.templates.gift_card.subject', '' );

		// A course gift (rule 253) names the course; the studio's gift card
		// subject is written for an amount, so it is not used here.
		if ( '' !== $this->course_title ) {
			return sprintf(
				/* translators: 1: course name, 2: studio name */
				__( 'A gift for you: %1$s — %2$s', 'gather-grove-booking' ),
				$this->course_title,
				$studio
			);
		}

		if ( '' !== $stored ) {
			return str_replace( '{studio_name}', $studio, $stored );
		}

		return sprintf(
			/* translators: %s: studio name */
			__( 'You&rsquo;ve received a gift card — %s', 'gather-grove-booking' ),
			$studio
		);
	}

	protected function get_content(): string {
		$studio_name = (string) SettingsManager::get( 'branding.studio_name', get_bloginfo( 'name' ) );
		$redeem_url  = $this->redeem_url();

		$tokens = array_merge(
			[
				'{recipient_name}' => '' !== $this->recipient_name ? $this->recipient_name : __( 'there', 'gather-grove-booking' ),
				'{studio_name}'    => $studio_name,
				'{gift_card_code}' => $this->code,
				'{gift_value}'     => $this->value_display,
			],
			$this->label_tokens()
		);

		return $this->get_template(
			'gift-card.php',
			[
				'recipient_name' => $this->recipient_name,
				'studio_name'    => $studio_name,
				'sender_name'    => $this->sender_name,
				'code'           => $this->code,
				'value_display'  => $this->value_display,
				'gift_message'   => $this->gift_message,
				'redeem_url'     => $redeem_url,
				// Printable card (1.182.0) — for handing the gift over in person.
				'print_url'      => '' !== $this->card_uuid
					? \GatherGrove\Booking\REST\Controllers\GiftCardRedeemController::print_url( (object) [ 'uuid' => $this->card_uuid ] )
					: '',
				'course_title'   => $this->course_title,
				'cta_label'      => '' !== $this->course_title
					? __( 'Start your course', 'gather-grove-booking' )
					: $this->template_cta_label_for( 'gift_card', __( 'Redeem Your Gift Card', 'gather-grove-booking' ), $tokens ),
				'heading'        => $this->template_heading_for( 'gift_card', '', $tokens ),
				'signoff'        => $this->template_signoff_for( 'gift_card', '', $tokens ),
			]
		);
	}

	/**
	 * Account-context footer line — this email delivers a gift card, not a
	 * class booking, so it overrides the base booking-context fallback.
	 */
	protected function footer_line( string $studio_name ): string {
		if ( '' !== $this->course_title ) {
			return sprintf(
				/* translators: %s: studio name */
				__( 'You are receiving this email because someone gave you a course at %s.', 'gather-grove-booking' ),
				$studio_name
			);
		}
		return sprintf(
			/* translators: %s: studio name */
			__( 'You are receiving this email because someone sent you a gift card for %s.', 'gather-grove-booking' ),
			$studio_name
		);
	}

	protected function get_notification_type(): string {
		return 'gift_card';
	}

	protected function get_related_id(): int {
		return $this->card_id;
	}

	protected function get_related_type(): string {
		return 'gift_card';
	}

	protected function get_recipient_user_id(): ?int {
		return $this->recipient_user_id_v;
	}

	/**
	 * Where the recipient goes to redeem. Studio-overridable via the gift_card
	 * template cta_url; otherwise the signed-uuid redeem-landing route (Phase 2)
	 * which resolves the card, prompts login when needed, and offers a one-click
	 * redeem-to-balance. Falls back to the configured My Account page (the
	 * dashboard redeem panel), then home, when the card has no uuid (shouldn't
	 * happen post-backfill, rule 143).
	 */
	private function redeem_url(): string {
		// A course gift opens at its course's checkout with the code filled
		// in (rule 253) — the studio's gift card link is for credit.
		if ( '' !== $this->course_url ) {
			return $this->course_url;
		}
		if ( '' !== $this->card_uuid ) {
			$default = add_query_arg(
				'card',
				rawurlencode( $this->card_uuid ),
				rest_url( 'gather-grove/v1/gift-cards/redeem-landing' )
			);
		} else {
			$default = (string) SettingsManager::get( 'general.my_account_page_url', '' );
		}
		if ( '' === $default ) {
			$default = home_url( '/' );
		}
		return $this->template_cta_url_for( 'gift_card', $default );
	}

	private function load(): void {
		global $wpdb;

		$card = GiftCard::find_by_id( $this->card_id );
		if ( null === $card ) {
			Logger::error( 'GiftCardEmail: gift card not found', [ 'card_id' => $this->card_id ] );
			return;
		}

		$this->code          = (string) $card->code;
		$this->card_uuid     = (string) ( $card->uuid ?? '' );
		$this->value_display = CurrencyHelper::format( (float) $card->initial_value, (string) $card->currency );
		$this->gift_message  = (string) ( $card->gift_message ?? '' );
		if ( GiftCard::is_course_gift( $card ) ) {
			$this->course_title = \GatherGrove\Booking\Services\GiftCardService::course_gift_title( $card );
			$this->course_url   = \GatherGrove\Booking\Services\GiftCardService::course_gift_url( $card );
		}

		// Recipient: explicit recipient_email, else the purchaser (self-purchase).
		$recipient_email = (string) ( $card->recipient_email ?? '' );
		$recipient_name  = (string) ( $card->recipient_name ?? '' );

		if ( '' === $recipient_email && ! empty( $card->purchaser_client_id ) ) {
			$buyer = $wpdb->get_row( $wpdb->prepare(
				"SELECT user_id, email, name FROM %i WHERE id = %d LIMIT 1",
				DbTables::clients(),
				(int) $card->purchaser_client_id
			) );
			if ( $buyer ) {
				$recipient_email           = (string) $buyer->email;
				$recipient_name            = $recipient_name ?: (string) $buyer->name;
				$this->recipient_user_id_v = null !== $buyer->user_id ? (int) $buyer->user_id : null;
			}
		}

		// Sender display name (the purchaser), used in the email copy.
		if ( ! empty( $card->purchaser_client_id ) ) {
			$sender = $wpdb->get_var( $wpdb->prepare(
				"SELECT name FROM %i WHERE id = %d LIMIT 1",
				DbTables::clients(),
				(int) $card->purchaser_client_id
			) );
			$this->sender_name = (string) ( $sender ?? '' );
		}

		// If the recipient matches the purchaser row we already resolved the
		// user_id; otherwise try to map the recipient email to a WP user so the
		// log/prefs link to an account when one exists.
		if ( null === $this->recipient_user_id_v && '' !== $recipient_email ) {
			$user = get_user_by( 'email', $recipient_email );
			if ( $user ) {
				$this->recipient_user_id_v = (int) $user->ID;
			}
		}

		$this->recipient_email = $recipient_email;
		$this->recipient_name  = $recipient_name;
	}
}
