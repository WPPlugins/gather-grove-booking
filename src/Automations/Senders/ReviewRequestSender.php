<?php
/**
 * Sender for review_request automations.
 *
 * Fires once per client after their Nth attended class (default 3rd,
 * configurable via `automations.review_request.delay` extras key).
 * Single-shot per client — once a row exists with the canonical
 * idempotency key, no future N-th class re-triggers.
 *
 * The review URL comes from `general.google_review_url` (or any future
 * platform-agnostic review URL setting). When unset, the email still
 * sends but renders a generic "tell others about us" CTA pointed at
 * the home page.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Automations\Senders;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;

final class ReviewRequestSender extends AutomationSender {

	private string $recipient_email = '';
	private string $client_name     = '';
	private ?int   $user_id         = null;
	private string $studio_name     = '';
	private string $review_url      = '';

	protected function load_context(): bool {
		$client_id = (int) ( $this->row->client_id ?? 0 );
		if ( $client_id <= 0 ) {
			return false;
		}

		$client = $this->resolve_client( $client_id );
		if ( null === $client ) {
			return false;
		}

		$this->recipient_email = $client['email'];
		$this->client_name     = $client['name'];
		$this->user_id         = $client['user_id'];
		$this->studio_name     = (string) SettingsManager::get( 'branding.studio_name', (string) get_bloginfo( 'name' ) );

		$configured = (string) SettingsManager::get( 'general.google_review_url', '' );
		$this->review_url = '' !== $configured ? esc_url_raw( $configured ) : home_url( '/' );

		return true;
	}

	public function get_recipient(): string {
		return $this->recipient_email;
	}

	protected function get_recipient_user_id(): ?int {
		return $this->user_id;
	}

	protected function get_related_id(): int {
		return (int) ( $this->row->client_id ?? 0 );
	}

	protected function get_related_type(): string {
		return 'client';
	}

	protected function get_subject(): string {
		return $this->template_subject(
			'review_request',
			/* translators: %s: studio name */
		sprintf( __( 'Mind sharing how it\'s going at %s?', 'gather-grove-booking' ), $this->studio_name ),
			$this->tokens()
		);
	}

	protected function get_content(): string {
		$tokens   = $this->tokens();
		$intro    = $this->template_intro( 'review_request', $tokens );
		$fallback = sprintf(
			/* translators: 1: client name 2: studio name */
			__( "Hi %1\$s — we've loved having you in class. If you've got a moment, would you share a quick review? Word-of-mouth is the biggest help small studios like %2\$s get.", 'gather-grove-booking' ),
			$this->client_name,
			$this->studio_name
		);

		return $this->get_template( 'automation-generic.php', [
			'heading'   => $this->template_heading( 'review_request', __( 'Got 30 seconds?', 'gather-grove-booking' ), $tokens ),
			'intro'     => '' !== $intro ? $intro : $fallback,
			'details'   => [],
			'cta_label' => $this->template_cta_label( 'review_request', __( 'Leave a review', 'gather-grove-booking' ), $tokens ),
			'cta_url'   => $this->template_cta_url( 'review_request', $this->review_url ),
			'extra_info' => $this->template_extra_info( 'review_request', '', $tokens ),
			'signoff'   => $this->template_signoff( 'review_request', __( 'Thank you — it really does mean a lot.', 'gather-grove-booking' ), $tokens ),
		] );
	}

	/**
	 * @return array<string, string>
	 */
	private function tokens(): array {
		return [
			'{client_name}' => $this->client_name,
			'{studio_name}' => $this->studio_name,
			'{review_url}'  => $this->review_url,
		];
	}
}
