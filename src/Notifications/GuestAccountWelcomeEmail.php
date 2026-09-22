<?php
/**
 * Sends a branded welcome email to any newly-created guest WP account.
 * Replaces WordPress's bare `wp_new_user_notification()` (which used
 * to fire only for the booking-context branch and never for the
 * package-context branch).
 *
 * Triggered by `gather_grove_client_created_for` for BOTH context
 * branches:
 *   - `'booking'` — BookingService Step 1b's guest-booking path
 *     (rule 77 — guest booking creates a WP user + gg_clients row
 *     marked `is_guest=1`).
 *   - `'package'` — PackagesController's guest purchase + purchase-
 *     and-book paths. Before 0.7.81 these flows fell through with no
 *     welcome at all because the listener gated on
 *     `context==='booking'`. The class was originally named
 *     `GuestBookingWelcomeEmail` for that reason; 0.7.81 renamed it
 *     + dropped the gate so all guest account-creation paths share
 *     one branded welcome.
 *
 * Gift-context flows (`is_gift=true`) are NOT handled here. Gift
 * recipient welcomes are queued by `mark_gift_welcome_pending()` and
 * flushed post-payment-settle by `flush_pending_welcome()` (rule 86),
 * regardless of whether it's a gifted package or a for-someone
 * booking. Without this skip the recipient would get two overlapping
 * "your account is ready" messages.
 *
 * CTA URL is a one-time password-reset key + login pair pointing at
 * `wp-login.php?action=rp&key=…&login=…` (same shape as
 * `wp_new_user_notification`'s default link). Clicking lands the user
 * directly on the password-set form; on submit WP auto-logs them in,
 * which fires `wp_login` → `ClientService::convert_guest()` (rule 77)
 * so `is_guest` flips to 0 cleanly.
 *
 * Distinct from `EmailVerificationEmail` (rule 129): verification is
 * separately setting-gated and tracks `email_verified=1` on
 * `gg_clients`; this is the always-on account-handoff message.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Utilities\Logger;

final class GuestAccountWelcomeEmail extends EmailNotification {

	private string $recipient_email = '';
	private string $client_name     = '';
	private string $setup_url       = '';

	public function __construct( private readonly int $user_id ) {
		$this->load();
	}

	public function get_recipient(): string {
		return $this->recipient_email;
	}

	protected function get_subject(): string {
		$stored = (string) SettingsManager::get( 'email.templates.guest_account_welcome.subject', '' );
		$studio = (string) SettingsManager::get( 'branding.studio_name', get_bloginfo( 'name' ) );

		if ( '' !== $stored ) {
			return $this->replace_placeholders( $stored, $studio );
		}

		return sprintf(
			/* translators: %s: studio name */
			__( 'Welcome to %s — your account is ready', 'gather-grove-booking' ),
			$studio
		);
	}

	protected function get_content(): string {
		$studio_name = (string) SettingsManager::get( 'branding.studio_name', get_bloginfo( 'name' ) );

		$stored_body = (string) SettingsManager::get( 'email.templates.guest_account_welcome.body', '' );
		$intro       = '' !== $stored_body ? $this->replace_placeholders( $stored_body, $studio_name ) : '';

		$tokens = array_merge(
			[
				'{client_name}' => $this->client_name,
				'{studio_name}' => $studio_name,
				'{setup_url}'   => $this->setup_url,
			],
			$this->label_tokens()
		);

		return $this->get_template(
			'guest-account-welcome.php',
			[
				'client_name' => $this->client_name,
				'studio_name' => $studio_name,
				'setup_url'   => $this->setup_url,
				'intro'       => $intro,
				'heading'     => $this->template_heading_for(
					'guest_account_welcome',
					__( 'Your account is ready', 'gather-grove-booking' ),
					$tokens
				),
				'extra_info'  => $this->template_extra_info_for( 'guest_account_welcome', '', $tokens ),
				'cta_label'   => $this->template_cta_label_for(
					'guest_account_welcome',
					__( 'Set Your Password', 'gather-grove-booking' ),
					$tokens
				),
				'cta_url'     => $this->template_cta_url_for( 'guest_account_welcome', $this->setup_url ),
				'signoff'     => $this->template_signoff_for( 'guest_account_welcome', '', $tokens ),
			]
		);
	}

	/**
	 * Account-context footer line — this is an account-handoff message ("your
	 * account is ready / set your password") sent when a guest books OR
	 * purchases, so it overrides the base booking-context fallback to read
	 * accurately for both branches (the package-purchase branch isn't a class
	 * booking). Gift recipients are handled separately (rule 86) and never reach
	 * this email.
	 */
	protected function footer_line( string $studio_name ): string {
		return sprintf(
			/* translators: %s: studio name */
			__( 'You are receiving this email because an account was created for you at %s.', 'gather-grove-booking' ),
			$studio_name
		);
	}

	protected function get_notification_type(): string {
		return 'guest_account_welcome';
	}

	protected function get_related_id(): int {
		return $this->user_id;
	}

	protected function get_related_type(): string {
		return 'user';
	}

	protected function get_recipient_user_id(): ?int {
		return $this->user_id > 0 ? $this->user_id : null;
	}

	private function replace_placeholders( string $text, string $studio_name ): string {
		return str_replace(
			[ '{client_name}', '{studio_name}', '{setup_url}' ],
			[ $this->client_name, $studio_name, $this->setup_url ],
			$text
		);
	}

	/**
	 * Resolves recipient details + generates the one-time password-setup
	 * URL. Mirrors WordPress core's `wp_new_user_notification()` URL
	 * shape so clicking the link lands on the standard WP password-set
	 * form (which auto-logs the user in on submit — see rule 77).
	 */
	private function load(): void {
		$user = get_userdata( $this->user_id );
		if ( ! $user ) {
			Logger::error( 'GuestAccountWelcomeEmail: WP user not found', [ 'user_id' => $this->user_id ] );
			return;
		}

		$this->recipient_email = (string) $user->user_email;
		$this->client_name     = (string) ( $user->display_name ?: $user->user_email );

		$key = get_password_reset_key( $user );
		if ( is_wp_error( $key ) ) {
			Logger::error(
				'GuestAccountWelcomeEmail: failed to generate password-reset key',
				[
					'user_id' => $this->user_id,
					'error'   => $key->get_error_message(),
				]
			);
			return;
		}

		$this->setup_url = network_site_url(
			'wp-login.php?action=rp&key=' . rawurlencode( $key ) . '&login=' . rawurlencode( $user->user_login ),
			'login'
		);
	}
}
