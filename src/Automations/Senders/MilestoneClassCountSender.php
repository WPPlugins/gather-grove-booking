<?php
/**
 * Sender for milestone_class_count automations.
 *
 * Fires immediately when a client's attended-booking count crosses one
 * of the configured milestones (default 10, 25, 50, 100). The milestone
 * value is carried in the payload so the email can render specific copy
 * for the achievement.
 *
 * Idempotent per (client, milestone) — the listener stamps a key like
 * `milestone_class_count:client_42:25` so the same milestone never fires
 * twice for the same client.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Automations\Senders;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;

final class MilestoneClassCountSender extends AutomationSender {

	private string $recipient_email = '';
	private string $client_name     = '';
	private ?int   $user_id         = null;
	private string $studio_name     = '';
	private int    $milestone       = 0;

	protected function load_context(): bool {
		$client_id = (int) ( $this->row->client_id ?? 0 );
		if ( $client_id <= 0 ) {
			return false;
		}

		$client = $this->resolve_client( $client_id );
		if ( null === $client ) {
			return false;
		}

		$this->milestone = (int) ( $this->payload['milestone'] ?? 0 );
		if ( $this->milestone <= 0 ) {
			return false;
		}

		$this->recipient_email = $client['email'];
		$this->client_name     = $client['name'];
		$this->user_id         = $client['user_id'];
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
		return (int) ( $this->row->client_id ?? 0 );
	}

	protected function get_related_type(): string {
		return 'client';
	}

	protected function get_subject(): string {
		return $this->template_subject(
			'milestone_class_count',
			sprintf(
				/* translators: %d: milestone number */
				__( "%d {class_label_plural_lower} — that's something to celebrate!", 'gather-grove-booking' ),
				$this->milestone
			),
			$this->tokens()
		);
	}

	protected function get_content(): string {
		$tokens   = $this->tokens();
		$intro    = $this->template_intro( 'milestone_class_count', $tokens );
		$fallback = sprintf(
			/* translators: 1: client name 2: milestone */
			__( 'Hi %1$s, you just hit %2$d attended {class_label_plural_lower} with us. That kind of consistency really shows — keep it up!', 'gather-grove-booking' ),
			$this->client_name,
			$this->milestone
		);

		$default_heading = sprintf(
			/* translators: %d: milestone count */
			__( "%d {class_label_plural_lower} strong", 'gather-grove-booking' ),
			$this->milestone
		);

		return $this->get_template( 'automation-generic.php', [
			'heading'   => $this->template_heading( 'milestone_class_count', $default_heading, $tokens ),
			'intro'     => '' !== $intro ? $intro : $this->replace_tokens( $fallback, $tokens ),
			'details'   => [],
			'cta_label' => $this->template_cta_label( 'milestone_class_count', '', $tokens ),
			'cta_url'   => $this->template_cta_url( 'milestone_class_count', '' ),
			'extra_info' => $this->template_extra_info( 'milestone_class_count', '', $tokens ),
			'signoff'   => $this->template_signoff( 'milestone_class_count', '', $tokens ),
		] );
	}

	/**
	 * @return array<string, string>
	 */
	private function tokens(): array {
		return [
			'{client_name}' => $this->client_name,
			'{milestone}'   => (string) $this->milestone,
			'{studio_name}' => $this->studio_name,
		];
	}

	/**
	 * No In-account copy from the email (rule 188): MilestoneInAppNotifier writes
	 * this moment's own bell row, under the same In-account choice — two
	 * rows for one birthday / milestone would be a duplicate.
	 */
	protected function inbox_copy( string $subject, string $content ): ?array {
		return null;
	}
}
