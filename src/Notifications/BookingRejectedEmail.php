<?php
/**
 * Email sent to the client when their pending_approval booking has
 * been rejected (rule 125). Communicates the rejection + the refund
 * state in plain language. Optional reason field surfaces only when
 * the studio supplied one.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\Booking;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\Logger;

final class BookingRejectedEmail extends EmailNotification {

	private string $recipient_email     = '';
	private ?int   $recipient_user_id_v = null;
	private string $client_name         = '';
	private string $class_name          = '';
	private int    $class_id            = 0;
	private int    $instructor_id       = 0;
	private string $session_date        = '';
	private string $session_time        = '';
	private string $location_name       = '';

	public function __construct(
		private readonly int    $booking_id,
		private readonly string $reason = '',
		private readonly bool   $refund_issued = false
	) {
		$this->load();
	}

	public function get_recipient(): string {
		return $this->recipient_email;
	}

	protected function get_recipient_user_id(): ?int {
		return $this->recipient_user_id_v;
	}

	protected function get_subject(): string {
		return sprintf(
			/* translators: %s: class name */
			__( 'Booking declined: %s', 'gather-grove-booking' ),
			$this->class_name
		);
	}

	protected function get_content(): string {
		$studio_name = (string) SettingsManager::get( 'branding.studio_name', 'Studio' );

		$tokens = array_merge(
			[
				'{client_name}'   => $this->client_name,
				'{class_name}'    => $this->class_name,
				'{session_date}'  => $this->session_date,
				'{session_time}'  => $this->session_time,
				'{location_name}' => $this->location_name,
			],
			$this->label_tokens( $this->class_id, $this->instructor_id )
		);

		return $this->get_template(
			'booking-rejected.php',
			[
				'client_name'    => $this->client_name,
				'class_name'     => $this->class_name,
				'session_date'   => $this->session_date,
				'session_time'   => $this->session_time,
				'location_name'  => $this->location_name,
				'reason'         => $this->reason,
				'refund_issued'  => $this->refund_issued,
				'studio_name'    => $studio_name,
				'schedule_url'   => (string) SettingsManager::get( 'general.schedule_page_url', '' ),
				'heading'        => $this->template_heading_for( 'booking_rejected', __( 'Your booking was declined', 'gather-grove-booking' ), $tokens ),
				'signoff'        => $this->template_signoff_for( 'booking_rejected', '', $tokens ),
			]
		);
	}

	protected function get_notification_type(): string {
		return 'booking_rejected';
	}

	protected function get_related_id(): int {
		return $this->booking_id;
	}

	protected function get_related_type(): string {
		return 'booking';
	}

	private function load(): void {
		global $wpdb;

		$booking = Booking::find( $this->booking_id );
		if ( null === $booking ) {
			Logger::error( 'BookingRejectedEmail: booking not found.', [ 'booking_id' => $this->booking_id ] );
			return;
		}

		// Recipient (client).
		if ( ! empty( $booking->client_id ) ) {
			$client_row = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT c.name, c.email, c.user_id, u.user_email, u.display_name
					 FROM %i c
					 LEFT JOIN {$wpdb->users} u ON u.ID = c.user_id
					 WHERE c.id = %d",
					DbTables::clients(),
					(int) $booking->client_id
				)
			);
			if ( $client_row ) {
				$this->client_name         = (string) ( $client_row->display_name ?? $client_row->name ?? '' );
				$this->recipient_email     = (string) ( $client_row->user_email ?? $client_row->email ?? '' );
				$this->recipient_user_id_v = $client_row->user_id ? (int) $client_row->user_id : null;
			}
		}
		if ( '' === $this->recipient_email ) {
			$this->recipient_email = (string) ( $booking->guest_email ?? '' );
			$this->client_name     = (string) ( $booking->guest_name  ?? '' );
		}

		// Session details.
		$session = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT s.class_id, s.instructor_id, s.location_id, s.start_datetime,
				        p_class.post_title AS class_name,
				        p_loc.post_title   AS location_name
				 FROM %i s
				 LEFT JOIN {$wpdb->posts} p_class ON p_class.ID = s.class_id
				 LEFT JOIN {$wpdb->posts} p_loc   ON p_loc.ID   = s.location_id
				 WHERE s.id = %d",
				DbTables::sessions(),
				(int) $booking->session_id
			)
		);
		if ( $session ) {
			$this->class_id      = (int) $session->class_id;
			$this->instructor_id = (int) $session->instructor_id;
			$this->class_name    = (string) ( $session->class_name ?? '' );
			$this->location_name = (string) ( $session->location_name ?? '' );

			$tz_string = (string) get_post_meta( (int) $session->location_id, 'gg_location_timezone', true );
			if ( '' === $tz_string ) {
				$tz_string = DateTimeHelper::get_site_timezone();
			}
			try {
				$dt = DateTimeHelper::to_local(
					DateTimeHelper::from_db( (string) $session->start_datetime ),
					$tz_string
				);
				$this->session_date = DateTimeHelper::wp_format( $dt, (string) get_option( 'date_format', 'F j, Y' ) );
				$this->session_time = \GatherGrove\Booking\Utilities\DateTimeHelper::with_zone( $dt, (string) get_option( 'time_format', 'g:i a' ) );
			} catch ( \Throwable ) {
				$this->session_date = (string) $session->start_datetime;
				$this->session_time = '';
			}
		}
	}
}
