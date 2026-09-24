<?php
/**
 * Sender for first_class_followup automations.
 *
 * Fired by SessionListener once per client when their attended-booking
 * count flips from 0 to 1. Identifies the client via row->client_id
 * (related_type='client'). The email is intentionally generic — it's a
 * studio welcome, not a per-class follow-up.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Automations\Senders;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;

final class FirstClassFollowupSender extends AutomationSender {

	private string $recipient_email = '';
	private string $client_name     = '';
	private ?int   $user_id         = null;
	private string $studio_name     = '';
	private string $class_name      = '';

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
		$this->class_name      = (string) ( $this->payload['class_name'] ?? '' );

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
			'first_class_followup',
			/* translators: %s: studio name */
		sprintf( __( 'Welcome to %s — what comes next', 'gather-grove-booking' ), $this->studio_name ),
			$this->tokens()
		);
	}

	protected function get_content(): string {
		$tokens   = $this->tokens();
		$intro    = $this->template_intro( 'first_class_followup', $tokens );
		$fallback = sprintf(
			/* translators: 1: client name */
			__( 'Hi %1$s, congratulations on completing your first {class_label_singular_lower} with us! We loved having you — and there is plenty more where that came from.', 'gather-grove-booking' ),
			$this->client_name
		);

		return $this->get_template( 'automation-generic.php', [
			'heading'   => $this->template_heading( 'first_class_followup', __( 'Welcome to the community!', 'gather-grove-booking' ), $tokens ),
			'intro'     => '' !== $intro ? $intro : $this->replace_tokens( $fallback, $tokens ),
			'details'   => [],
			'cta_label' => $this->template_cta_label( 'first_class_followup', __( 'See upcoming {class_label_plural_lower}', 'gather-grove-booking' ), $tokens ),
			'cta_url'   => $this->template_cta_url( 'first_class_followup', $this->browse_url() ),
			'extra_info' => $this->template_extra_info( 'first_class_followup', '', $tokens ),
			'signoff'   => $this->template_signoff( 'first_class_followup', '', $tokens ),
		] );
	}

	/**
	 * @return array<string, string>
	 */
	private function tokens(): array {
		return [
			'{client_name}' => $this->client_name,
			'{class_name}'  => $this->class_name,
			'{studio_name}' => $this->studio_name,
		];
	}

	private function browse_url(): string {
		$page_id = (int) SettingsManager::get( 'general.schedule_page_id', 0 );
		if ( $page_id > 0 ) {
			$url = get_permalink( $page_id );
			if ( $url ) {
				return $url;
			}
		}
		return home_url( '/' );
	}
}
