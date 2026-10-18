<?php
/**
 * Email sent to the class instructor (and studio admins/managers) when
 * a booking lands in pending_approval status. Carries signed-token
 * Approve and Reject URLs that hit the BookingApprovalController REST
 * endpoints.
 *
 * One email per recipient — NotificationService iterates the recipient
 * list and instantiates this class once per address.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\Booking;
use GatherGrove\Booking\Services\ApprovalService;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\Logger;

final class BookingApprovalRequestEmail extends EmailNotification {

	private string $client_name        = '';
	private string $client_email_str   = '';
	private string $class_name         = '';
	private int    $class_id           = 0;
	private int    $instructor_id      = 0;
	private string $session_date       = '';
	private string $session_time       = '';
	private string $location_name      = '';
	private string $instructor_name    = '';
	private string $approve_url        = '';
	private string $reject_url         = '';
	private string $recipient_user_id_v = '';

	public function __construct(
		private readonly int    $booking_id,
		private readonly string $recipient_email,
		private readonly string $recipient_name = ''
	) {
		$this->load();
	}

	public function get_recipient(): string {
		return $this->recipient_email;
	}

	protected function get_subject(): string {
		return sprintf(
			/* translators: 1: class name, 2: session date */
			__( 'Booking pending approval: %1$s on %2$s', 'gather-grove-booking' ),
			$this->class_name,
			$this->session_date
		);
	}

	protected function get_content(): string {
		$studio_name = (string) SettingsManager::get( 'branding.studio_name', 'Studio' );

		$tokens = array_merge(
			[
				'{client_name}'     => $this->client_name,
				'{class_name}'      => $this->class_name,
				'{session_date}'    => $this->session_date,
				'{session_time}'    => $this->session_time,
				'{location_name}'   => $this->location_name,
				'{instructor_name}' => $this->instructor_name,
			],
			$this->label_tokens( $this->class_id, $this->instructor_id )
		);

		return $this->get_template(
			'booking-approval-request.php',
			[
				'recipient_name' => $this->recipient_name,
				'client_name'    => $this->client_name,
				'client_email'   => $this->client_email_str,
				'class_name'     => $this->class_name,
				'session_date'   => $this->session_date,
				'session_time'   => $this->session_time,
				'location_name'  => $this->location_name,
				'instructor_name' => $this->instructor_name,
				'approve_url'    => $this->approve_url,
				'reject_url'     => $this->reject_url,
				'studio_name'    => $studio_name,
				'heading'        => $this->template_heading_for( 'booking_approval_request', __( 'A booking is awaiting your approval', 'gather-grove-booking' ), $tokens ),
				'extra_info'     => $this->template_extra_info_for( 'booking_approval_request', '', $tokens ),
				'signoff'        => $this->template_signoff_for( 'booking_approval_request', '', $tokens ),
			]
		);
	}

	protected function get_notification_type(): string {
		return 'booking_approval_request';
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
			Logger::error( 'BookingApprovalRequestEmail: booking not found.', [ 'booking_id' => $this->booking_id ] );
			return;
		}

		// Resolve client display name.
		if ( ! empty( $booking->client_id ) ) {
			$client_row = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT c.name, c.email, u.user_email, u.display_name
					 FROM %i c
					 LEFT JOIN {$wpdb->users} u ON u.ID = c.user_id
					 WHERE c.id = %d",
					DbTables::clients(),
					(int) $booking->client_id
				)
			);
			if ( $client_row ) {
				$this->client_name      = (string) ( $client_row->display_name ?? $client_row->name ?? '' );
				$this->client_email_str = (string) ( $client_row->user_email ?? $client_row->email ?? '' );
			}
		}
		if ( '' === $this->client_name ) {
			$this->client_name      = (string) ( $booking->guest_name  ?? '' );
			$this->client_email_str = (string) ( $booking->guest_email ?? '' );
		}

		// Resolve session details.
		$session = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT s.class_id, s.instructor_id, s.location_id, s.start_datetime,
				        p_class.post_title AS class_name,
				        p_loc.post_title   AS location_name,
				        p_inst.post_title  AS instructor_name
				 FROM %i s
				 LEFT JOIN {$wpdb->posts} p_class ON p_class.ID = s.class_id
				 LEFT JOIN {$wpdb->posts} p_loc   ON p_loc.ID   = s.location_id
				 LEFT JOIN {$wpdb->posts} p_inst  ON p_inst.ID  = s.instructor_id
				 WHERE s.id = %d",
				DbTables::sessions(),
				(int) $booking->session_id
			)
		);
		if ( $session ) {
			$this->class_id        = (int) $session->class_id;
			$this->instructor_id   = (int) $session->instructor_id;
			$this->class_name      = (string) ( $session->class_name ?? '' );
			$this->location_name   = (string) ( $session->location_name ?? '' );
			$this->instructor_name = (string) ( $session->instructor_name ?? '' );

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

		// Signed-token approve/reject URLs. The token is bound to the
		// booking's created_at so the URL invalidates once the status
		// flips out of pending_approval.
		//
		// URL handle prefers the uuid public handle (Session D alignment)
		// and falls back to the int id for pre-backfill rows. The token
		// stays bound to the int id internally; BookingApprovalController
		// resolves either form via `Booking::resolve_handle()` before
		// verifying the token.
		$token  = ApprovalService::generate_token( $this->booking_id, (string) $booking->created_at );
		$handle = ! empty( $booking->uuid ) ? rawurlencode( (string) $booking->uuid ) : (string) $this->booking_id;

		$this->approve_url = rest_url( sprintf( 'gather-grove/v1/bookings/%s/approve?token=%s', $handle, rawurlencode( $token ) ) );
		$this->reject_url  = rest_url( sprintf( 'gather-grove/v1/bookings/%s/reject?token=%s', $handle, rawurlencode( $token ) ) );
	}
}
