<?php
/**
 * Sender for waitlist_expiry_reminder automations.
 *
 * Scheduled by AutomationDailySweepJob for waitlist rows that are still
 * `status='waiting'` (i.e. never promoted) on a session starting within
 * the configured window. The message asks if the waiter wants to keep
 * waiting or be added to a future session — soft hand-raising rather
 * than auto-removal.
 *
 * Distinct from rule 89's WaitlistExpiryJob: that one ages-out
 * `status='notified'` offers (the "you have 12 hours to claim" path).
 * This one nudges still-waiting clients before the class even starts.
 *
 * Skipped at dispatch when:
 *   - the waitlist row no longer exists or is no longer 'waiting'
 *   - the underlying session has been deleted or cancelled
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Automations\Senders;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\LabelHelper;

final class WaitlistExpiryReminderSender extends AutomationSender {

	private string $recipient_email = '';
	private string $client_name     = '';
	private ?int   $user_id         = null;
	private string $studio_name     = '';
	private string $class_name      = '';
	private string $session_when    = '';
	private int    $position        = 0;
	private int    $waitlist_id     = 0;

	protected function load_context(): bool {
		global $wpdb;

		$waitlist_id = (int) ( $this->row->related_id ?? 0 );
		if ( $waitlist_id <= 0 ) {
			return false;
		}
		$this->waitlist_id = $waitlist_id;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT w.id, w.client_id, w.guest_email, w.guest_name, w.position, w.status,
				        s.id AS session_id, s.start_datetime, s.location_id, s.class_id, s.status AS session_status
				 FROM %i w
				 LEFT JOIN %i s ON s.id = w.session_id
				 WHERE w.id = %d",
				DbTables::waitlist(),
				DbTables::sessions(),
				$waitlist_id
			)
		);

		if ( ! $row ) {
			return false;
		}
		// Only fire while still 'waiting' — once promoted/accepted/declined,
		// the reminder is moot.
		if ( 'waiting' !== ( $row->status ?? '' ) ) {
			return false;
		}
		if ( 'scheduled' !== ( $row->session_status ?? '' ) ) {
			return false;
		}

		// Recipient.
		if ( ! empty( $row->client_id ) ) {
			$client = $this->resolve_client( (int) $row->client_id );
			if ( null !== $client ) {
				$this->recipient_email = $client['email'];
				$this->client_name     = $client['name'];
				$this->user_id         = $client['user_id'];
			}
		}
		if ( '' === $this->recipient_email ) {
			$this->recipient_email = (string) ( $row->guest_email ?? '' );
			$this->client_name     = (string) ( $row->guest_name ?? '' );
		}
		if ( '' === $this->recipient_email || ! is_email( $this->recipient_email ) ) {
			return false;
		}

		$this->position = (int) ( $row->position ?? 0 );

		if ( ! empty( $row->class_id ) ) {
			$class_post       = get_post( (int) $row->class_id );
			$this->class_name = $class_post ? (string) $class_post->post_title : '';
			$this->label_class_id = (int) $row->class_id;
		}

		// Format session date/time in the location's timezone.
		try {
			$tz = DateTimeHelper::get_site_timezone();
			if ( ! empty( $row->location_id ) ) {
				$loc_tz = (string) get_post_meta( (int) $row->location_id, 'gg_location_timezone', true );
				if ( '' !== $loc_tz ) {
					$tz = $loc_tz;
				}
			}
			$dt = DateTimeHelper::to_local( DateTimeHelper::from_db( (string) $row->start_datetime ), $tz );
			$this->session_when = DateTimeHelper::wp_format( $dt, (string) SettingsManager::get( 'general.date_format', 'F j, Y' )
				. ' · '
				. (string) SettingsManager::get( 'general.time_format', 'g:i a' ) );
		} catch ( \Throwable ) {
			$this->session_when = '';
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
		return $this->waitlist_id;
	}

	protected function get_related_type(): string {
		return 'waitlist';
	}

	protected function get_subject(): string {
		return $this->template_subject(
			'waitlist_expiry_reminder',
			sprintf(
				/* translators: 1: class name */
				__( "%s is approaching — still waiting?", 'gather-grove-booking' ),
				$this->class_name
			),
			$this->tokens()
		);
	}

	protected function get_content(): string {
		$tokens   = $this->tokens();
		$intro    = $this->template_intro( 'waitlist_expiry_reminder', $tokens );
		$fallback = sprintf(
			/* translators: 1: client name 2: class name 3: session when */
			__( "Hi %1\$s — %2\$s on %3\$s is coming up and you're still on the waitlist. The {class_label_singular_lower} hasn't opened up a spot yet, but we'll let you know if it does. If you'd rather try a different session, browse the schedule below.", 'gather-grove-booking' ),
			$this->client_name,
			$this->class_name,
			$this->session_when
		);

		$details = [
			[ 'label' => LabelHelper::class_singular_for( $this->label_class_id ), 'value' => $this->class_name ],
			[ 'label' => __( 'When', 'gather-grove-booking' ),     'value' => $this->session_when ],
			[ 'label' => __( 'Position', 'gather-grove-booking' ), 'value' => $this->position > 0 ? '#' . $this->position : '' ],
		];

		return $this->get_template( 'automation-generic.php', [
			'heading'   => $this->template_heading( 'waitlist_expiry_reminder', __( 'Still on the waitlist', 'gather-grove-booking' ), $tokens ),
			'intro'     => '' !== $intro ? $intro : $this->replace_tokens( $fallback, $tokens ),
			'details'   => $details,
			'cta_label' => $this->template_cta_label( 'waitlist_expiry_reminder', __( 'Browse other sessions', 'gather-grove-booking' ), $tokens ),
			'cta_url'   => $this->template_cta_url( 'waitlist_expiry_reminder', $this->browse_url() ),
			'extra_info' => $this->template_extra_info( 'waitlist_expiry_reminder', '', $tokens ),
			'signoff'   => $this->template_signoff( 'waitlist_expiry_reminder', '', $tokens ),
		] );
	}

	/**
	 * @return array<string, string>
	 */
	private function tokens(): array {
		return [
			'{client_name}'  => $this->client_name,
			'{class_name}'   => $this->class_name,
			'{session_when}' => $this->session_when,
			'{position}'     => (string) $this->position,
			'{studio_name}'  => $this->studio_name,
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
