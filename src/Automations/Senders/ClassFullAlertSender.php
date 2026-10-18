<?php
/**
 * Sender for class_full_alert automations.
 *
 * Audience: studio admin (resolve_admin_recipients() — first valid
 * email from notifications.admin_alert_recipients setting, falling
 * through to from_email/admin_email).
 *
 * Triggered by BookingListener when a payment_confirmed booking pushes
 * the session's seats_taken across the configured threshold (default
 * 80%). Idempotent per session — once an alert row exists for a given
 * session, additional bookings do not re-fire.
 *
 * Skipped at dispatch when:
 *   - the session has been deleted or cancelled
 *   - the session's seat count has dropped back below threshold (e.g.
 *     a cancellation between schedule and dispatch). The alert is
 *     about an active overload condition; if it has resolved itself,
 *     don't bother the studio.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Automations\Senders;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\LabelHelper;

final class ClassFullAlertSender extends AutomationSender {

	private string $recipient_email = '';
	private string $studio_name     = '';
	private string $class_name      = '';
	private string $session_when    = '';
	private string $location_name   = '';
	private int    $session_id      = 0;
	private int    $capacity        = 0;
	private int    $seats_taken     = 0;
	private int    $threshold       = 80;

	protected function load_context(): bool {
		global $wpdb;

		$session_id = (int) ( $this->row->related_id ?? 0 );
		if ( $session_id <= 0 ) {
			return false;
		}
		$this->session_id = $session_id;

		$session = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, class_id, location_id, start_datetime, status, capacity, seats_taken
				 FROM %i
				 WHERE id = %d",
				DbTables::sessions(),
				$session_id
			)
		);

		if ( ! $session || 'scheduled' !== ( $session->status ?? '' ) ) {
			return false;
		}

		$this->capacity    = (int) ( $session->capacity ?? 0 );
		$this->seats_taken = (int) ( $session->seats_taken ?? 0 );

		if ( $this->capacity <= 0 ) {
			return false;
		}

		// Re-check threshold at dispatch — if a cancellation between
		// schedule and dispatch dropped seats below threshold, the
		// alert is no longer warranted.
		$threshold_pct = (int) ( $this->payload['threshold_pct'] ?? 80 );
		if ( $threshold_pct <= 0 || $threshold_pct > 100 ) {
			$threshold_pct = 80;
		}
		$this->threshold = $threshold_pct;

		$current_pct = (int) floor( ( $this->seats_taken / $this->capacity ) * 100 );
		if ( $current_pct < $threshold_pct ) {
			return false;
		}

		// Resolve admin recipient.
		$recipients = $this->resolve_admin_recipients();
		if ( empty( $recipients ) ) {
			return false;
		}
		$this->recipient_email = $recipients[0];

		// Class + location names + when.
		$class_post          = $session->class_id    ? get_post( (int) $session->class_id )    : null;
		$location_post       = $session->location_id ? get_post( (int) $session->location_id ) : null;
		$this->class_name    = $class_post    ? (string) $class_post->post_title    : '';
		$this->label_class_id = (int) ( $session->class_id ?? 0 );
		$this->location_name = $location_post ? (string) $location_post->post_title : '';

		try {
			$tz = DateTimeHelper::get_site_timezone();
			if ( $location_post ) {
				$loc_tz = (string) get_post_meta( (int) $session->location_id, 'gg_location_timezone', true );
				if ( '' !== $loc_tz ) {
					$tz = $loc_tz;
				}
			}
			$dt = DateTimeHelper::to_local( DateTimeHelper::from_db( (string) $session->start_datetime ), $tz );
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

	protected function get_related_id(): int {
		return $this->session_id;
	}

	protected function get_related_type(): string {
		return 'session';
	}

	protected function get_subject(): string {
		$pct_now = $this->capacity > 0
			? (int) floor( ( $this->seats_taken / $this->capacity ) * 100 )
			: 0;

		return $this->template_subject(
			'class_full_alert',
			sprintf(
				/* translators: 1: percentage 2: class name */
				__( '[Alert] %1$d%% full — %2$s', 'gather-grove-booking' ),
				$pct_now,
				$this->class_name
			),
			$this->tokens()
		);
	}

	protected function get_content(): string {
		$tokens   = $this->tokens();
		$intro    = $this->template_intro( 'class_full_alert', $tokens );
		$pct_now  = $this->capacity > 0
			? (int) floor( ( $this->seats_taken / $this->capacity ) * 100 )
			: 0;
		$fallback = sprintf(
			/* translators: 1: class name 2: session when 3: percentage 4: seats taken 5: capacity */
			__( 'Heads-up — %1$s on %2$s has crossed %3$d%% capacity (%4$d / %5$d). Consider opening overflow or moving rooms.', 'gather-grove-booking' ),
			$this->class_name,
			$this->session_when,
			$pct_now,
			$this->seats_taken,
			$this->capacity
		);

		$details = [
			[ 'label' => LabelHelper::class_singular_for( $this->label_class_id ), 'value' => $this->class_name ],
			[ 'label' => __( 'When', 'gather-grove-booking' ),      'value' => $this->session_when ],
			[ 'label' => __( 'Location', 'gather-grove-booking' ),  'value' => $this->location_name ],
			[ 'label' => __( 'Capacity', 'gather-grove-booking' ),  'value' => sprintf( '%d / %d (%d%%)', $this->seats_taken, $this->capacity, $pct_now ) ],
			[ 'label' => __( 'Threshold', 'gather-grove-booking' ), 'value' => $this->threshold . '%' ],
		];

		return $this->get_template( 'automation-generic.php', [
			'heading'   => $this->template_heading( 'class_full_alert', sprintf( /* translators: %s: the studio's word for a class with its article, e.g. "A class". */ __( '%s is filling up fast', 'gather-grove-booking' ), LabelHelper::class_with_article_for( $this->label_class_id, true ) ), $tokens ),
			'intro'     => '' !== $intro ? $intro : $fallback,
			'details'   => $details,
			'cta_label' => $this->template_cta_label( 'class_full_alert', '', $tokens ),
			'cta_url'   => $this->template_cta_url( 'class_full_alert', '' ),
			'extra_info' => $this->template_extra_info( 'class_full_alert', '', $tokens ),
			'signoff'   => $this->template_signoff( 'class_full_alert', '', $tokens ),
		] );
	}

	/**
	 * @return array<string, string>
	 */
	private function tokens(): array {
		$pct = $this->capacity > 0
			? (int) floor( ( $this->seats_taken / $this->capacity ) * 100 )
			: 0;
		return [
			'{class_name}'    => $this->class_name,
			'{session_when}'  => $this->session_when,
			'{location_name}' => $this->location_name,
			'{capacity}'      => (string) $this->capacity,
			'{seats_taken}'   => (string) $this->seats_taken,
			'{percent_full}'  => (string) $pct,
			'{threshold}'     => (string) $this->threshold,
			'{studio_name}'   => $this->studio_name,
		];
	}
}
