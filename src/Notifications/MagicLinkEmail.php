<?php
/**
 * Branded magic-link sign-in email (ADR 0013).
 *
 * Carries the one-click sign-in link minted by AuthController::magic_request()
 * (token engine: \GatherGrove\Core\Auth\MagicLink). Sent via send() like most
 * EmailNotification subclasses — unlike PasswordResetEmail, nothing here rides
 * WP's retrieve_password() machinery.
 *
 * Copy splits on returning vs. new: under the 'anyone' policy an unknown email
 * gets "create my account" framing (the account is created only when the link
 * is clicked — never at request time). Only the mailbox owner reads this, so
 * the split leaks nothing; the REST response stays uniformly generic.
 *
 * Template-key parity: studios can customise subject/heading/body/signoff/
 * cta_label via `email.templates.magic_link.*` settings the same way every
 * other transactional template works (rule 104).
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use WP_User;

final class MagicLinkEmail extends EmailNotification {

	private string $first_name = '';

	/**
	 * @param string       $email    Recipient address.
	 * @param string       $link_url The fully-built /auth/magic URL. Bearer
	 *                               credential — must never be logged.
	 * @param WP_User|null $user     The matched account, or null when the
	 *                               'anyone' policy is sending to a fresh email.
	 */
	public function __construct(
		private readonly string $email,
		private readonly string $link_url,
		private readonly ?WP_User $user = null
	) {
		if ( $user instanceof WP_User ) {
			$this->first_name = (string) get_user_meta( $user->ID, 'first_name', true );
			if ( '' === $this->first_name ) {
				$this->first_name = $user->display_name;
			}
		}
	}

	// ── EmailNotification abstract methods ──────────────────────────────────

	public function get_recipient(): string {
		return $this->email;
	}

	protected function get_subject(): string {
		$stored = (string) SettingsManager::get( 'email.templates.magic_link.subject', '' );
		if ( '' !== $stored ) {
			return $this->replace_placeholders( $stored );
		}

		$site_name = (string) get_bloginfo( 'name' );

		if ( null === $this->user ) {
			return '' !== $site_name
				? sprintf(
					/* translators: %s: site name */
					__( 'Welcome to %s — your account is one click away', 'gather-grove-booking' ),
					$site_name
				)
				: __( 'Welcome — your account is one click away', 'gather-grove-booking' );
		}

		return '' !== $site_name
			? sprintf(
				/* translators: %s: site name */
				__( 'Your sign-in link — %s', 'gather-grove-booking' ),
				$site_name
			)
			: __( 'Your sign-in link', 'gather-grove-booking' );
	}

	protected function get_content(): string {
		$site_name = (string) get_bloginfo( 'name' );
		$is_new    = null === $this->user;

		$tokens = [
			'{first_name}'   => $this->first_name,
			'{display_name}' => $this->user instanceof WP_User ? $this->user->display_name : '',
			'{site_name}'    => $site_name,
		];

		$stored_body = (string) SettingsManager::get( 'email.templates.magic_link.body', '' );
		$intro       = '' !== $stored_body ? $this->replace_placeholders( $stored_body ) : '';

		$default_heading = $is_new
			? __( 'Come on in', 'gather-grove-booking' )
			: __( 'Sign in with one click', 'gather-grove-booking' );

		$default_cta = $is_new
			? __( 'Create my account', 'gather-grove-booking' )
			: __( 'Sign in', 'gather-grove-booking' );

		return $this->get_template(
			'magic-link.php',
			[
				'first_name' => $this->first_name,
				'site_name'  => $site_name,
				'link_url'   => $this->link_url,
				'is_new'     => $is_new,
				'intro'      => $intro,
				'heading'    => $this->template_heading_for( 'magic_link', $default_heading, $tokens ),
				'cta_label'  => $this->template_cta_label_for( 'magic_link', $default_cta, $tokens ),
				'cta_url'    => $this->template_cta_url_for( 'magic_link', $this->link_url ),
				'signoff'    => $this->template_signoff_for( 'magic_link', '', $tokens ),
			]
		);
	}

	private function replace_placeholders( string $text ): string {
		return str_replace(
			[ '{first_name}', '{display_name}', '{site_name}' ],
			[
				$this->first_name,
				$this->user instanceof WP_User ? $this->user->display_name : '',
				(string) get_bloginfo( 'name' ),
			],
			$text
		);
	}

	/**
	 * Account-context footer line — this email exists because a sign-in link
	 * was requested, not because the recipient booked a class, so it overrides
	 * the base booking-context fallback (the PasswordResetEmail precedent).
	 */
	protected function footer_line( string $studio_name ): string {
		return sprintf(
			/* translators: %s: studio name */
			__( 'You are receiving this email because a sign-in link was requested for this address at %s. If that wasn\'t you, you can safely ignore it — nothing happens without the click.', 'gather-grove-booking' ),
			$studio_name
		);
	}

	// ── Audit log overrides ──────────────────────────────────────────────────

	protected function get_notification_type(): string {
		return 'magic_link';
	}

	protected function get_recipient_user_id(): ?int {
		return $this->user instanceof WP_User ? (int) $this->user->ID : null;
	}
}
