<?php
/**
 * ParticipantMessenger — sends an ad-hoc email to every confirmed
 * participant of a session.
 *
 * Shared send path for the two "message my class" entry points: the admin
 * Sessions page bulk action (wp_ajax_gather_grove_message_participants) and
 * the instructor portal's Message Class form
 * (POST /instructor/sessions/{id}/message). Callers own authorization —
 * this service only validates the session, resolves recipients, and sends.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\Logger;
use GatherGrove\Booking\Utilities\MailAddress;

final class ParticipantMessenger {

	/**
	 * Emails every confirmed participant of a session.
	 *
	 * @param int    $session_id Session row id.
	 * @param string $subject    Email subject (already sanitized by the caller).
	 * @param string $message    Message body (already sanitized by the caller).
	 * @param bool   $send_copy  Also send a copy to the current user.
	 * @return array{sent:int, failed:int}|\WP_Error Counts on success; WP_Error
	 *                                               when the session is missing
	 *                                               or has no participants.
	 */
	public static function send( int $session_id, string $subject, string $message, bool $send_copy = false ) {
		global $wpdb;

		$sessions_t = DbTables::sessions();
		$bookings_t = DbTables::bookings();
		$notif_t    = DbTables::notifications_log();

		$session = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT s.*, p.post_title AS class_name
				 FROM %i s
				 INNER JOIN {$wpdb->posts} p ON s.class_id = p.ID
				 WHERE s.id = %d",
				$sessions_t,
				$session_id
			)
		);

		if ( ! $session ) {
			return new \WP_Error( 'gg_session_not_found', __( 'Session not found.', 'gather-grove-booking' ), [ 'status' => 404 ] );
		}

		$bookings = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT b.id, b.guest_name, b.guest_email, b.client_id,
				        u.ID AS user_id, u.display_name, u.user_email
				 FROM %i b
				 LEFT JOIN %i gc ON gc.id = b.client_id
				 LEFT JOIN {$wpdb->users} u ON u.ID = gc.user_id
				 WHERE b.session_id = %d AND b.status = %s",
				$bookings_t,
				DbTables::clients(),
				$session_id,
				'confirmed'
			)
		);

		if ( empty( $bookings ) ) {
			return new \WP_Error( 'gg_no_participants', __( 'No confirmed participants for this session.', 'gather-grove-booking' ), [ 'status' => 404 ] );
		}

		// Format session date in site timezone for the message footer.
		$session_date = '';
		try {
			$dt           = DateTimeHelper::from_db( (string) $session->start_datetime );
			$local        = DateTimeHelper::to_local( $dt, DateTimeHelper::get_site_timezone() );
			$date_format  = (string) get_option( 'date_format', 'F j, Y' );
			$time_format  = (string) get_option( 'time_format', 'g:i a' );
			$session_date = $local->format( $date_format . ' \a\t ' . $time_format );
		} catch ( \Throwable $e ) {
			$session_date = '';
		}

		$studio_name = get_bloginfo( 'name' );
		$from_header = 'From: ' . $studio_name . ' <' . get_bloginfo( 'admin_email' ) . '>';
		$sent        = 0;
		$failed      = 0;
		$last_body   = '';
		$now_mysql   = current_time( 'mysql', true );

		foreach ( $bookings as $booking ) {
			$to_email = ! empty( $booking->user_email ) ? (string) $booking->user_email : (string) $booking->guest_email;
			$to_name  = ! empty( $booking->display_name ) ? (string) $booking->display_name : (string) $booking->guest_name;

			if ( '' === $to_email || ! is_email( $to_email ) ) {
				$failed++;
				continue;
			}

			// A reserved-domain participant (seeded demo rosters use
			// @demo.gathergrove.test) can never receive this. Skip silently
			// rather than counting a failure — nothing went wrong, and a blast
			// to a sample roster shouldn't report a wall of errors.
			if ( MailAddress::is_undeliverable( $to_email ) ) {
				continue;
			}

			$body = sprintf(
				/* translators: 1: client name, 2: message body, 3: class name, 4: session date, 5: studio name */
				__(
					"Hi %1\$s,\n\n%2\$s\n\n---\nThis message is regarding your booking for %3\$s on %4\$s.\n\n%5\$s",
					'gather-grove-booking'
				),
				$to_name,
				$message,
				(string) $session->class_name,
				$session_date,
				$studio_name
			);

			// Demo Mode: skip the real send (GG-scoped) but treat as sent so the
			// sender's "messaged N participants" flow still reads normally.
			$sent_ok = DemoMode::should_block_gg_mail( [ 'to' => $to_email, 'subject' => $subject ] )
				? true
				: wp_mail( $to_email, $subject, $body, [ $from_header ] );

			if ( $sent_ok ) {
				$sent++;
				$last_body = $body;
				// NB: the columns here must match the real notifications_log
				// schema (recipient_email / notification_type / related_* /
				// channel / sent_at). The admin handler this was extracted
				// from inserted a phantom booking_id/type/recipient/created_at
				// shape, so its logging had silently no-op'd since it shipped.
				$wpdb->insert(
					$notif_t,
					[
						'recipient_email'   => $to_email,
						'recipient_user_id' => ! empty( $booking->user_id ) ? (int) $booking->user_id : null,
						'notification_type' => 'instructor_message',
						'related_id'        => (int) $booking->id,
						'related_type'      => 'booking',
						'channel'           => 'email',
						'status'            => 'sent',
						'sent_at'           => $now_mysql,
					],
					[ '%s', '%d', '%s', '%d', '%s', '%s', '%s', '%s' ]
				);
			} else {
				$failed++;
			}

			// Pace the blast: SendLayer's burst limits dropped sends when a
			// roster's worth of mail went out back-to-back (2026-07-01
			// free-plan incident). 150ms between sends caps a full 25-person
			// roster at under 4s of added wall-time while smoothing the burst
			// enough for per-second API limits. The real fix (queued blast
			// through the planned GG mail throttle) supersedes this.
			usleep( 150000 );
		}

		if ( $send_copy ) {
			$current_user = wp_get_current_user();
			if ( $current_user && ! empty( $current_user->user_email )
				&& ! DemoMode::should_block_gg_mail( [ 'to' => $current_user->user_email, 'subject' => '[Copy] ' . $subject ] ) ) {
				wp_mail(
					$current_user->user_email,
					'[Copy] ' . $subject,
					$last_body,
					[ $from_header ]
				);
			}
		}

		Logger::info(
			'Instructor message sent',
			[
				'session_id' => $session_id,
				'sent'       => $sent,
				'failed'     => $failed,
				'sender'     => get_current_user_id(),
			]
		);

		return [
			'sent'   => $sent,
			'failed' => $failed,
		];
	}
}
