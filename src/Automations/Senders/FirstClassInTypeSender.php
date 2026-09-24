<?php
/**
 * Sender for first_class_in_type automations.
 *
 * Fires when a client books a class whose primary `ggrove_class_type`
 * taxonomy term they have never tried before. Companion to
 * first_class_followup — that one fires once after their first ever
 * attended class; this one fires when they branch into a new style.
 *
 * Idempotent per (client, type term). The listener only schedules when
 * the class-type has never appeared on a prior attended booking, so
 * "never tried" is determined at schedule time.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Automations\Senders;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;

final class FirstClassInTypeSender extends AutomationSender {

	private string $recipient_email = '';
	private string $client_name     = '';
	private ?int   $user_id         = null;
	private string $studio_name     = '';
	private string $class_name      = '';
	private string $type_name       = '';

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
		$this->class_name      = (string) ( $this->payload['class_name'] ?? '' );
		$this->type_name       = (string) ( $this->payload['type_name']  ?? '' );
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
			'first_class_in_type',
			sprintf(
				/* translators: %s: class type / class name */
				__( "Excited for your first %s {class_label_singular_lower}!", 'gather-grove-booking' ),
				$this->type_name ?: $this->class_name
			),
			$this->tokens()
		);
	}

	protected function get_content(): string {
		$tokens   = $this->tokens();
		$intro    = $this->template_intro( 'first_class_in_type', $tokens );
		$fallback = sprintf(
			/* translators: 1: client name 2: class name 3: type name */
			__( "Hi %1\$s — looking forward to having you in %2\$s. It's your first %3\$s {class_label_singular_lower} with us, so just come a little early and we'll show you the ropes.", 'gather-grove-booking' ),
			$this->client_name,
			$this->class_name,
			$this->type_name ?: $this->class_name
		);

		return $this->get_template( 'automation-generic.php', [
			'heading'   => $this->template_heading( 'first_class_in_type', __( 'Trying something new', 'gather-grove-booking' ), $tokens ),
			'intro'     => '' !== $intro ? $intro : $this->replace_tokens( $fallback, $tokens ),
			'details'   => [],
			'cta_label' => $this->template_cta_label( 'first_class_in_type', '', $tokens ),
			'cta_url'   => $this->template_cta_url( 'first_class_in_type', '' ),
			'extra_info' => $this->template_extra_info( 'first_class_in_type', '', $tokens ),
			'signoff'   => $this->template_signoff( 'first_class_in_type', '', $tokens ),
		] );
	}

	/**
	 * @return array<string, string>
	 */
	private function tokens(): array {
		return [
			'{client_name}' => $this->client_name,
			'{class_name}'  => $this->class_name,
			'{type_name}'   => $this->type_name,
			'{studio_name}' => $this->studio_name,
		];
	}
}
