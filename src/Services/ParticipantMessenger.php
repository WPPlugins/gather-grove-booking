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
use GatherGrove\Booking\Notifications\EmailNotification;
use GatherGrove\Booking\Notifications\InstructorMessageEmail;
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
			$session_date = DateTimeHelper::wp_format( $local, $date_format . ' \a\t ' . $time_format );
		} catch ( \Throwable $e ) {
			$session_date = '';
		}

		$sent      = 0;
		$failed    = 0;
		$last_text = '';

		// One email + one In-account row per recipient, through the normal
		// send seam (rule 188): branded, throttled (MailThrottle paces a
		// roster-sized burst), tagged `booking.instructor_message`, logged
		// once, Demo Mode honoured. A guest with no account gets the email.
		foreach ( $bookings as $booking ) {
			$to_email = ! empty( $booking->user_email ) ? (string) $booking->user_email : (string) $booking->guest_email;
			$to_name  = ! empty( $booking->display_name ) ? (string) $booking->display_name : (string) $booking->guest_name;

			if ( '' === $to_email || ! is_email( $to_email ) ) {
				++$failed;
				continue;
			}

			// A reserved-domain participant (seeded demo rosters use
			// @demo.gathergrove.test) can never receive this. Skip silently
			// rather than counting a failure — nothing went wrong, and a blast
			// to a sample roster shouldn't report a wall of errors.
			if ( MailAddress::is_undeliverable( $to_email ) ) {
				continue;
			}

			$mail = new InstructorMessageEmail(
				$to_email,
				$to_name,
				! empty( $booking->user_id ) ? (int) $booking->user_id : null,
				(int) $booking->id,
				$subject,
				$message,
				(string) $session->class_name,
				$session_date
			);

			if ( $mail->send() ) {
				++$sent;
				$last_text = $mail->plain_text();
			} else {
				++$failed;
			}
		}

		if ( $send_copy && '' !== $last_text ) {
			$current_user = wp_get_current_user();
			if ( $current_user && ! empty( $current_user->user_email )
				&& ! DemoMode::should_block_gg_mail( [ 'to' => $current_user->user_email, 'subject' => '[Copy] ' . $subject ] ) ) {
				wp_mail(
					$current_user->user_email,
					'[Copy] ' . $subject,
					$last_text,
					// Plain text: the From line only, not the HTML content type.
					array_values( array_filter( EmailNotification::sender_headers(), static fn( string $h ): bool => 0 === stripos( $h, 'From:' ) ) )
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
