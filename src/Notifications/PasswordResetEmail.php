<?php
/**
 * Branded password-reset request email.
 *
 * Renders the HTML body and HTML-safe subject for WP's lost-password flow.
 * Unlike the other EmailNotification subclasses, this one does NOT send via
 * `send()` — WordPress's own `retrieve_password()` function handles
 * `wp_mail()` dispatch. We only provide the body content (via the
 * `retrieve_password_message` filter) and the subject (via
 * `retrieve_password_title`). The Content-Type: text/html header that makes
 * mail/SMTP transports render the body as HTML is set on the dispatch via the
 * `retrieve_password_notification_email` filter (see
 * LoginUrlFilters::filter_retrieve_password_notification_email) — the same
 * header-based mechanism `send()` uses, which transports honour where a
 * `wp_mail_content_type` filter alone does not.
 *
 * Reset URL preference:
 *   1. `general.password_reset_page_url` (the studio's branded reset page
 *      where the `gg_password_reset` widget reads ?key + ?login).
 *   2. WP's native `network_site_url('wp-login.php?action=rp&key=&login=')`
 *      as fallback when the studio hasn't configured a reset page yet.
 *      Our Phase B `login_init` redirect explicitly preserves action=rp
 *      so this fallback continues to work.
 *
 * Template-key parity: studios can customise subject/heading/body/signoff/
 * cta_label via `email.templates.password_reset.*` settings the same way
 * every other transactional template works (rule 104).
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use WP_User;

final class PasswordResetEmail extends EmailNotification {

	private string $first_name = '';

	public function __construct(
		private readonly WP_User $user,
		private readonly string $key
	) {
		$this->first_name = (string) get_user_meta( $user->ID, 'first_name', true );
		if ( '' === $this->first_name ) {
			$this->first_name = $user->display_name;
		}
	}

	// ── EmailNotification abstract methods (made public for filter access) ──

	public function get_recipient(): string {
		return $this->user->user_email;
	}

	/**
	 * Public so the `retrieve_password_title` filter handler can read it
	 * without resorting to reflection. Stored subject in
	 * email.templates.password_reset.subject wins; otherwise a sensible
	 * branded default.
	 */
	public function get_subject(): string {
		$stored = (string) SettingsManager::get( 'email.templates.password_reset.subject', '' );
		if ( '' !== $stored ) {
			return $this->replace_placeholders( $stored );
		}

		$site_name = (string) get_bloginfo( 'name' );
		return '' !== $site_name
			? sprintf(
				/* translators: %s: site name */
				__( 'Reset your password — %s', 'gather-grove-booking' ),
				$site_name
			)
			: __( 'Reset your password', 'gather-grove-booking' );
	}

	/**
	 * Public so the `retrieve_password_message` filter handler can read it
	 * without resorting to reflection.
	 */
	public function get_content(): string {
		$reset_url = $this->build_reset_url();
		$site_name = (string) get_bloginfo( 'name' );

		$tokens = [
			'{first_name}'   => $this->first_name,
			'{display_name}' => $this->user->display_name,
			'{user_login}'   => $this->user->user_login,
			'{site_name}'    => $site_name,
		];

		$stored_body = (string) SettingsManager::get( 'email.templates.password_reset.body', '' );
		$intro       = '' !== $stored_body ? $this->replace_placeholders( $stored_body ) : '';

		return $this->get_template(
			'password-reset.php',
			[
				'first_name'   => $this->first_name,
				'display_name' => $this->user->display_name,
				'user_login'   => $this->user->user_login,
				'site_name'    => $site_name,
				'reset_url'    => $reset_url,
				'intro'        => $intro,
				'heading'      => $this->template_heading_for(
					'password_reset',
					__( 'Reset your password', 'gather-grove-booking' ),
					$tokens
				),
				'cta_label'    => $this->template_cta_label_for(
					'password_reset',
					__( 'Reset Password', 'gather-grove-booking' ),
					$tokens
				),
				'cta_url'      => $this->template_cta_url_for( 'password_reset', $reset_url ),
				'signoff'      => $this->template_signoff_for( 'password_reset', '', $tokens ),
			]
		);
	}

	/**
	 * Builds the reset URL the studio configured (branded reset page) or
	 * falls back to WP's native /wp-login.php?action=rp endpoint. The
	 * Phase B `login_init` allow-list in Plugin.php explicitly preserves
	 * `action=rp` so the wp-login fallback stays functional even with
	 * /wp-login.php redirected for everything else.
	 */
	private function build_reset_url(): string {
		$reset_page_url = (string) SettingsManager::get( 'general.password_reset_page_url', '' );

		if ( '' !== $reset_page_url ) {
			return add_query_arg(
				[
					'key'   => $this->key,
					'login' => rawurlencode( $this->user->user_login ),
				],
				$reset_page_url
			);
		}

		// Native fallback. Use network_site_url() (not site_url()) so this
		// works on multisite installs.
		return network_site_url(
			"wp-login.php?action=rp&key={$this->key}&login=" . rawurlencode( $this->user->user_login ),
			'login'
		);
	}

	private function replace_placeholders( string $text ): string {
		return str_replace(
			[ '{first_name}', '{display_name}', '{user_login}', '{site_name}' ],
			[ $this->first_name, $this->user->display_name, $this->user->user_login, (string) get_bloginfo( 'name' ) ],
			$text
		);
	}

	/**
	 * Account-context footer line — this email is sent in response to a password
	 * reset request, not because the recipient booked a class, so it overrides
	 * the base booking-context fallback.
	 */
	protected function footer_line( string $studio_name ): string {
		return sprintf(
			/* translators: %s: studio name */
			__( 'You are receiving this email because a password reset was requested for your account at %s.', 'gather-grove-booking' ),
			$studio_name
		);
	}

	// ── Audit log overrides ───────────────────────────────────────────────────

	protected function get_notification_type(): string {
		return 'password_reset';
	}

	protected function get_recipient_user_id(): ?int {
		return (int) $this->user->ID;
	}
}
