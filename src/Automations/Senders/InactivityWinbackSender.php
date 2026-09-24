<?php
/**
 * Sender for inactivity_winback automations.
 *
 * Lifecycle-scheduled by BookingListener: each new payment_confirmed event
 * pushes the pending row's scheduled_for forward via
 * AutomationScheduler::schedule_lifecycle(). When the row finally fires,
 * it means the client has not booked anything in N days.
 *
 * Recompute days-inactive at send time so the copy reflects reality —
 * if the studio bumped the delay setting after queueing, the original
 * row's scheduled_for is still right but the displayed N may differ
 * from the current setting.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Automations\Senders;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Admin\Settings\SettingsManager;

final class InactivityWinbackSender extends AutomationSender {

	private string $recipient_email = '';
	private string $client_name     = '';
	private ?int   $user_id         = null;
	private string $studio_name     = '';
	private int    $days_inactive   = 0;

	protected function load_context(): bool {
		global $wpdb;

		$client_id = (int) ( $this->row->client_id ?? 0 );
		if ( $client_id <= 0 ) {
			return false;
		}

		$client = $this->resolve_client( $client_id );
		if ( null === $client ) {
			return false;
		}

		// Re-check inactivity at send time. If the client has booked
		// something between scheduling and dispatch, skip — the
		// listener should have rescheduled, but a manual queue insert
		// or an action-fire-order edge could let one slip through.
		$last_booking_at = (string) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT MAX(b.created_at)
				 FROM %i b
				 WHERE b.client_id = %d
				   AND b.status IN ('confirmed','attended')",
				DbTables::bookings(),
				$client_id
			)
		);

		if ( '' === $last_booking_at ) {
			// No bookings at all — listener should not have scheduled.
			// Safe to send anyway, days = 0 will read awkwardly though,
			// so just bail.
			return false;
		}

		try {
			$last  = new \DateTimeImmutable( $last_booking_at, new \DateTimeZone( 'UTC' ) );
			$now   = new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
			$diff  = $last->diff( $now );
			$days  = (int) $diff->days;
		} catch ( \Throwable ) {
			$days = 0;
		}

		// Configured threshold; if the client is below it, the row is
		// either rescheduled-stale or queued too early — skip.
		$threshold = (int) SettingsManager::get( 'automations.inactivity_winback.delay', 45 );
		if ( $days < $threshold ) {
			return false;
		}

		$this->days_inactive   = $days;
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
			'inactivity_winback',
			/* translators: %s: studio name */
		sprintf( __( 'We miss you at %s', 'gather-grove-booking' ), $this->studio_name ),
			$this->tokens()
		);
	}

	protected function get_content(): string {
		$tokens   = $this->tokens();
		$intro    = $this->template_intro( 'inactivity_winback', $tokens );
		$fallback = sprintf(
			/* translators: 1: client name 2: days inactive */
			_n(
				'Hi %1$s, it has been about %2$d day since we saw you last — we would love to have you back.',
				'Hi %1$s, it has been about %2$d days since we saw you last — we would love to have you back.',
				$this->days_inactive,
				'gather-grove-booking'
			),
			$this->client_name,
			$this->days_inactive
		);

		return $this->get_template( 'automation-generic.php', [
			'heading'   => $this->template_heading( 'inactivity_winback', __( 'We miss you', 'gather-grove-booking' ), $tokens ),
			'intro'     => '' !== $intro ? $intro : $fallback,
			'details'   => [],
			'cta_label' => $this->template_cta_label( 'inactivity_winback', __( 'Find your next {class_label_singular_lower}', 'gather-grove-booking' ), $tokens ),
			'cta_url'   => $this->template_cta_url( 'inactivity_winback', $this->browse_url() ),
			'extra_info' => $this->template_extra_info( 'inactivity_winback', '', $tokens ),
			'signoff'   => $this->template_signoff( 'inactivity_winback', '', $tokens ),
		] );
	}

	/**
	 * @return array<string, string>
	 */
	private function tokens(): array {
		return [
			'{client_name}'   => $this->client_name,
			'{studio_name}'   => $this->studio_name,
			'{days_inactive}' => (string) $this->days_inactive,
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
