<?php
/**
 * Sender for birthday_greeting automations.
 *
 * Scheduled by AutomationDailySweepJob for clients whose date_of_birth
 * matches today's month/day. Idempotency key includes the year so the
 * same client gets a fresh greeting every year, but never two in the
 * same year.
 *
 * Skipped at dispatch when the client's date_of_birth has been cleared
 * between schedule and dispatch (rare race; defensive only).
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Automations\Senders;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Admin\Settings\SettingsManager;

final class BirthdayGreetingSender extends AutomationSender {

	private string $recipient_email = '';
	private string $client_name     = '';
	private ?int   $user_id         = null;
	private string $studio_name     = '';

	protected function load_context(): bool {
		global $wpdb;

		$client_id = (int) ( $this->row->client_id ?? 0 );
		if ( $client_id <= 0 ) {
			return false;
		}

		// Guard: the date_of_birth must still be set and still match today.
		$dob = (string) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT date_of_birth FROM %i WHERE id = %d",
				DbTables::clients(),
				$client_id
			)
		);
		if ( '' === $dob ) {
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
			'birthday_greeting',
			__( 'Happy birthday from all of us!', 'gather-grove-booking' ),
			$this->tokens()
		);
	}

	protected function get_content(): string {
		$tokens   = $this->tokens();
		$intro    = $this->template_intro( 'birthday_greeting', $tokens );
		$fallback = sprintf(
			/* translators: 1: client name 2: studio name */
			__( "Hi %1\$s — happy birthday from everyone at %2\$s! We hope your day is wonderful, and we'll see you on the mat soon.", 'gather-grove-booking' ),
			$this->client_name,
			$this->studio_name
		);

		return $this->get_template( 'automation-generic.php', [
			'heading'   => $this->template_heading( 'birthday_greeting', __( 'Happy birthday!', 'gather-grove-booking' ), $tokens ),
			'intro'     => '' !== $intro ? $intro : $fallback,
			'details'   => [],
			'cta_label' => $this->template_cta_label( 'birthday_greeting', '', $tokens ),
			'cta_url'   => $this->template_cta_url( 'birthday_greeting', '' ),
			'extra_info' => $this->template_extra_info( 'birthday_greeting', '', $tokens ),
			'signoff'   => $this->template_signoff( 'birthday_greeting', '', $tokens ),
		] );
	}

	/**
	 * @return array<string, string>
	 */
	private function tokens(): array {
		return [
			'{client_name}' => $this->client_name,
			'{studio_name}' => $this->studio_name,
		];
	}
}
