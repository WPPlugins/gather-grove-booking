<?php
/**
 * Sender for no_show_followup automations.
 *
 * Caring "we missed you" check-in scheduled by AttendanceListener after
 * a booking is marked no_show. Fires the next morning at 10am local
 * (configurable). Soft tone — not punitive; never references late-cancel
 * fees or attendance penalties.
 *
 * Skipped at dispatch when the attendance row has been amended back to
 * 'attended' (e.g. admin correction between schedule and dispatch).
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Automations\Senders;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Admin\Settings\SettingsManager;

final class NoShowFollowupSender extends AutomationSender {

	private string $recipient_email = '';
	private string $client_name     = '';
	private ?int   $user_id         = null;
	private string $studio_name     = '';
	private string $class_name      = '';
	private int    $booking_id      = 0;

	protected function load_context(): bool {
		global $wpdb;

		$booking_id = (int) ( $this->row->related_id ?? 0 );
		if ( $booking_id <= 0 ) {
			return false;
		}
		$this->booking_id = $booking_id;

		// Re-check attendance status — admin may have corrected to 'attended'.
		$attendance_status = (string) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT a.status
				 FROM %i a
				 WHERE a.booking_id = %d",
				DbTables::attendance(),
				$booking_id
			)
		);
		if ( 'no_show' !== $attendance_status ) {
			return false;
		}

		$booking = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT b.client_id, b.guest_name, b.guest_email,
				        s.class_id
				 FROM %i b
				 LEFT JOIN %i s ON s.id = b.session_id
				 WHERE b.id = %d",
				DbTables::bookings(),
				DbTables::sessions(),
				$booking_id
			)
		);

		if ( ! $booking ) {
			return false;
		}

		// Recipient.
		if ( ! empty( $booking->client_id ) ) {
			$client = $this->resolve_client( (int) $booking->client_id );
			if ( null !== $client ) {
				$this->recipient_email = $client['email'];
				$this->client_name     = $client['name'];
				$this->user_id         = $client['user_id'];
			}
		}
		if ( '' === $this->recipient_email ) {
			$this->recipient_email = (string) ( $booking->guest_email ?? '' );
			$this->client_name     = (string) ( $booking->guest_name ?? '' );
		}
		if ( '' === $this->recipient_email || ! is_email( $this->recipient_email ) ) {
			return false;
		}

		if ( ! empty( $booking->class_id ) ) {
			$class_post       = get_post( (int) $booking->class_id );
			$this->class_name = $class_post ? (string) $class_post->post_title : '';
			$this->label_class_id = (int) $booking->class_id;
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
		return $this->booking_id;
	}

	protected function get_related_type(): string {
		return 'booking';
	}

	protected function get_subject(): string {
		return $this->template_subject(
			'no_show_followup',
			__( 'We missed you yesterday', 'gather-grove-booking' ),
			$this->tokens()
		);
	}

	protected function get_content(): string {
		$tokens   = $this->tokens();
		$intro    = $this->template_intro( 'no_show_followup', $tokens );
		$fallback = sprintf(
			/* translators: 1: client name 2: class name */
			__( "Hi %1\$s, we noticed you didn't make it to %2\$s. No worries at all — we hope everything is okay. Reach out if there's anything we can do.", 'gather-grove-booking' ),
			$this->client_name,
			$this->class_name
		);

		return $this->get_template( 'automation-generic.php', [
			'heading'   => $this->template_heading( 'no_show_followup', __( 'We missed you', 'gather-grove-booking' ), $tokens ),
			'intro'     => '' !== $intro ? $intro : $fallback,
			'details'   => [],
			'cta_label' => $this->template_cta_label( 'no_show_followup', __( 'Browse upcoming {class_label_plural_lower}', 'gather-grove-booking' ), $tokens ),
			'cta_url'   => $this->template_cta_url( 'no_show_followup', $this->browse_url() ),
			'extra_info' => $this->template_extra_info( 'no_show_followup', '', $tokens ),
			'signoff'   => $this->template_signoff( 'no_show_followup', '', $tokens ),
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
