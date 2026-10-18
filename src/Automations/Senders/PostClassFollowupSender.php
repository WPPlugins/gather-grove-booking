<?php
/**
 * Sender for post_class_followup automations.
 *
 * Fired by SessionListener after a session is marked completed (rule 50).
 * One row scheduled per attended booking; identifies the booking via
 * row->related_id (related_type='booking'). Recipient resolution falls
 * back to gg_bookings.guest_email when the booking has no client_id.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Automations\Senders;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\LabelHelper;

final class PostClassFollowupSender extends AutomationSender {

	private string $recipient_email = '';
	private string $client_name     = '';
	private ?int   $user_id         = null;

	private string $class_name      = '';
	private string $session_date    = '';
	private string $session_time    = '';
	private string $instructor_name = '';
	private string $studio_name     = '';
	private int    $booking_id      = 0;
	private int    $session_id      = 0;

	protected function load_context(): bool {
		global $wpdb;

		$booking_id = (int) ( $this->row->related_id ?? 0 );
		if ( $booking_id <= 0 ) {
			return false;
		}
		$this->booking_id = $booking_id;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT b.id, b.client_id, b.guest_name, b.guest_email,
				        b.status, b.session_id,
				        s.start_datetime, s.class_id, s.instructor_id, s.location_id
				 FROM %i b
				 JOIN %i s ON s.id = b.session_id
				 WHERE b.id = %d",
				DbTables::bookings(),
				DbTables::sessions(),
				$booking_id
			)
		);

		if ( ! $row ) {
			return false;
		}

		// Skip cancelled bookings — listener should have caught these but
		// guarding here protects against a cancellation happening after
		// scheduling but before dispatch.
		if ( 'cancelled' === ( $row->status ?? '' ) ) {
			return false;
		}

		$this->session_id = (int) $row->session_id;

		// Recipient via gg_clients → WP user, then fall back to guest fields.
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

		// Class + instructor names.
		$class_post            = $row->class_id      ? get_post( (int) $row->class_id ) : null;
		$instructor_post       = $row->instructor_id ? get_post( (int) $row->instructor_id ) : null;
		$location_post         = $row->location_id   ? get_post( (int) $row->location_id ) : null;
		$this->class_name      = $class_post      ? (string) $class_post->post_title : '';
		$this->label_class_id      = (int) ( $row->class_id ?? 0 );
		$this->label_instructor_id = (int) ( $row->instructor_id ?? 0 );
		$this->instructor_name = $instructor_post ? (string) $instructor_post->post_title : '';

		// Format session date/time in the location's timezone when available.
		try {
			$tz   = DateTimeHelper::get_site_timezone();
			$meta = $location_post
				? (string) get_post_meta( (int) $row->location_id, 'gg_location_timezone', true )
				: '';
			if ( '' !== $meta ) {
				$tz = $meta;
			}
			$dt                 = DateTimeHelper::to_local( DateTimeHelper::from_db( (string) $row->start_datetime ), $tz );
			$this->session_date = DateTimeHelper::wp_format( $dt, (string) SettingsManager::get( 'general.date_format', 'F j, Y' ) );
			$this->session_time = DateTimeHelper::wp_format( $dt, (string) SettingsManager::get( 'general.time_format', 'g:i a' ) );
		} catch ( \Throwable ) {
			// Leave date/time blank — template hides empty rows.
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
			'post_class_followup',
			/* translators: %s: class name */
		sprintf( __( 'Thanks for joining %s!', 'gather-grove-booking' ), $this->class_name ),
			$this->tokens()
		);
	}

	protected function get_content(): string {
		$tokens   = $this->tokens();
		$intro    = $this->template_intro( 'post_class_followup', $tokens );
		$fallback = sprintf(
			/* translators: 1: client name 2: class name */
			__( 'Hi %1$s, thanks for taking %2$s today. We hope you enjoyed it — see you again soon.', 'gather-grove-booking' ),
			$this->client_name,
			$this->class_name
		);

		$details = [
			[ 'label' => LabelHelper::class_singular_for( $this->label_class_id ),           'value' => $this->class_name ],
			[ 'label' => LabelHelper::instructor_singular_for( $this->label_instructor_id ), 'value' => $this->instructor_name ],
			[ 'label' => __( 'When', 'gather-grove-booking' ),       'value' => trim( $this->session_date . ' · ' . $this->session_time, ' ·' ) ],
		];

		return $this->get_template( 'automation-generic.php', [
			'heading'   => $this->template_heading( 'post_class_followup', __( 'Thanks for coming!', 'gather-grove-booking' ), $tokens ),
			'intro'     => '' !== $intro ? $intro : $fallback,
			'details'   => $details,
			'cta_label' => $this->template_cta_label( 'post_class_followup', __( 'Browse upcoming {class_label_plural_lower}', 'gather-grove-booking' ), $tokens ),
			'cta_url'   => $this->template_cta_url( 'post_class_followup', $this->browse_url() ),
			'extra_info' => $this->template_extra_info( 'post_class_followup', '', $tokens ),
			'signoff'   => $this->template_signoff( 'post_class_followup', '', $tokens ),
		] );
	}

	/**
	 * @return array<string, string>
	 */
	private function tokens(): array {
		return [
			'{client_name}'     => $this->client_name,
			'{class_name}'      => $this->class_name,
			'{session_date}'    => $this->session_date,
			'{session_time}'    => $this->session_time,
			'{instructor_name}' => $this->instructor_name,
			'{studio_name}'     => $this->studio_name,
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
