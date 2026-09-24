<?php
/**
 * Sender for booking_anniversary automations.
 *
 * Scheduled by AutomationDailySweepJob when a client's first_booking_at
 * lines up with today minus one full year. Idempotency key includes the
 * anniversary year so a client gets one greeting per year.
 *
 * The first_booking_at column is lazy-populated by AttendanceListener
 * on the first attended booking; backfill for pre-existing clients is
 * handled by the daily sweep itself (one query per run, only touches
 * NULL rows).
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Automations\Senders;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;

final class BookingAnniversarySender extends AutomationSender {

	private string $recipient_email = '';
	private string $client_name     = '';
	private ?int   $user_id         = null;
	private string $studio_name     = '';
	private int    $years           = 1;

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
		$this->years           = (int) ( $this->payload['years'] ?? 1 );
		if ( $this->years <= 0 ) {
			$this->years = 1;
		}
		$this->studio_name = (string) SettingsManager::get( 'branding.studio_name', (string) get_bloginfo( 'name' ) );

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
			'booking_anniversary',
			sprintf(
				/* translators: %d: number of years */
				_n(
					"It's been %d year — thank you for practicing with us",
					"It's been %d years — thank you for practicing with us",
					$this->years,
					'gather-grove-booking'
				),
				$this->years
			),
			$this->tokens()
		);
	}

	protected function get_content(): string {
		$tokens   = $this->tokens();
		$intro    = $this->template_intro( 'booking_anniversary', $tokens );
		$fallback = sprintf(
			/* translators: 1: client name 2: years 3: studio name */
			_n(
				"Hi %1\$s — %2\$d year ago today you walked in for your first {class_label_singular_lower} at %3\$s. That kind of consistency means the world to a small studio. Thank you for being part of the community.",
				"Hi %1\$s — %2\$d years ago today you walked in for your first {class_label_singular_lower} at %3\$s. That kind of consistency means the world to a small studio. Thank you for being part of the community.",
				$this->years,
				'gather-grove-booking'
			),
			$this->client_name,
			$this->years,
			$this->studio_name
		);

		return $this->get_template( 'automation-generic.php', [
			'heading'   => $this->template_heading( 'booking_anniversary', __( 'Cheers to you', 'gather-grove-booking' ), $tokens ),
			'intro'     => '' !== $intro ? $intro : $this->replace_tokens( $fallback, $tokens ),
			'details'   => [],
			'cta_label' => $this->template_cta_label( 'booking_anniversary', '', $tokens ),
			'cta_url'   => $this->template_cta_url( 'booking_anniversary', '' ),
			'extra_info' => $this->template_extra_info( 'booking_anniversary', '', $tokens ),
			'signoff'   => $this->template_signoff( 'booking_anniversary', '', $tokens ),
		] );
	}

	/**
	 * @return array<string, string>
	 */
	private function tokens(): array {
		return [
			'{client_name}' => $this->client_name,
			'{studio_name}' => $this->studio_name,
			'{years}'       => (string) $this->years,
		];
	}
}
