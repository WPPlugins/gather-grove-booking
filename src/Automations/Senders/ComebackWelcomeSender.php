<?php
/**
 * Sender for comeback_welcome automations.
 *
 * Fires immediately when BookingListener observes a payment_confirmed
 * for a client whose previous confirmed booking was more than N days
 * ago (default 60). Companion to inactivity_winback — that one chases
 * stale clients to come back; this one greets them when they actually
 * do.
 *
 * Idempotent per (client, related booking) — back-to-back returns
 * within the same booking flow get one email, not two.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Automations\Senders;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;

final class ComebackWelcomeSender extends AutomationSender {

	private string $recipient_email = '';
	private string $client_name     = '';
	private ?int   $user_id         = null;
	private string $studio_name     = '';
	private int    $days_away       = 0;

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
		$this->days_away       = (int) ( $this->payload['days_away'] ?? 0 );
		$this->studio_name     = (string) SettingsManager::get( 'branding.studio_name', (string) get_bloginfo( 'name' ) );

		return true;
	}

	public function get_recipient(): string {
		return $this->recipient_email;
	}

	protected function get_recipient_user_id(): ?int {
		return $this->user_id;
	}

	protected function get_related_id(): int {
		return (int) ( $this->row->related_id ?? 0 );
	}

	protected function get_related_type(): string {
		return (string) ( $this->row->related_type ?? 'booking' );
	}

	protected function get_subject(): string {
		return $this->template_subject(
			'comeback_welcome',
			__( "Welcome back!", 'gather-grove-booking' ),
			$this->tokens()
		);
	}

	protected function get_content(): string {
		$tokens   = $this->tokens();
		$intro    = $this->template_intro( 'comeback_welcome', $tokens );
		$fallback = $this->days_away > 0
			? sprintf(
				/* translators: 1: client name 2: days away */
				_n(
					"Hi %1\$s — so glad to see you back after %2\$d day. We've got you on the schedule.",
					"Hi %1\$s — so glad to see you back after %2\$d days. We've got you on the schedule.",
					$this->days_away,
					'gather-grove-booking'
				),
				$this->client_name,
				$this->days_away
			)
			: sprintf(
				/* translators: 1: client name */
				__( "Hi %1\$s — so glad to see you back. We've got you on the schedule.", 'gather-grove-booking' ),
				$this->client_name
			);

		return $this->get_template( 'automation-generic.php', [
			'heading'   => $this->template_heading( 'comeback_welcome', __( 'Welcome back', 'gather-grove-booking' ), $tokens ),
			'intro'     => '' !== $intro ? $intro : $fallback,
			'details'   => [],
			'cta_label' => $this->template_cta_label( 'comeback_welcome', '', $tokens ),
			'cta_url'   => $this->template_cta_url( 'comeback_welcome', '' ),
			'extra_info' => $this->template_extra_info( 'comeback_welcome', '', $tokens ),
			'signoff'   => $this->template_signoff( 'comeback_welcome', '', $tokens ),
		] );
	}

	/**
	 * @return array<string, string>
	 */
	private function tokens(): array {
		return [
			'{client_name}' => $this->client_name,
			'{studio_name}' => $this->studio_name,
			'{days_away}'   => (string) $this->days_away,
		];
	}
}
