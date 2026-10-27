<?php
/**
 * An instructor's (or the front desk's) message to one participant of a
 * session — ParticipantMessenger sends one per confirmed booking (rule 188).
 *
 * Goes through the normal send seam, so it is branded, throttled, tagged
 * `booking.instructor_message`, logged once per recipient, always emailed
 * (essential — the client booked the class) and copied In-account when the
 * client keeps Bookings & reminders In-account on. A guest with no WP account
 * still gets the email; there is no account to put a copy in.
 *
 * @package GatherGrove\Booking\Notifications
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Services\ManageLink;

final class InstructorMessageEmail extends EmailNotification {

	public const TYPE = 'instructor_message';

	/**
	 * @param string   $to           Recipient address.
	 * @param string   $to_name      Recipient display name.
	 * @param int|null $user_id      Recipient WP user id, null for a guest.
	 * @param int      $booking_id   The booking this message is about.
	 * @param string   $subject      Subject (sanitized by the caller).
	 * @param string   $message      Plain-text message (sanitized by the caller).
	 * @param string   $class_name   Class title.
	 * @param string   $session_date Session date/time, site-local, formatted.
	 */
	public function __construct(
		private readonly string $to,
		private readonly string $to_name,
		private readonly ?int $user_id,
		private readonly int $booking_id,
		private readonly string $subject,
		private readonly string $message,
		private readonly string $class_name,
		private readonly string $session_date
	) {
	}

	public function get_recipient(): string {
		return $this->to;
	}

	protected function get_subject(): string {
		return $this->subject;
	}

	protected function get_notification_type(): string {
		return self::TYPE;
	}

	protected function get_related_id(): int {
		return $this->booking_id;
	}

	protected function get_related_type(): string {
		return 'booking';
	}

	protected function get_recipient_user_id(): ?int {
		return null !== $this->user_id && $this->user_id > 0 ? $this->user_id : null;
	}

	protected function get_content(): string {
		$about = '' !== $this->session_date
			? sprintf(
				/* translators: 1: class name, 2: session date and time */
				__( 'This message is about your booking for %1$s on %2$s.', 'gather-grove-booking' ),
				$this->class_name,
				$this->session_date
			)
			: sprintf(
				/* translators: %s: class name */
				__( 'This message is about your booking for %s.', 'gather-grove-booking' ),
				$this->class_name
			);

		return sprintf(
			'<p style="margin:0 0 16px;">%1$s</p><div style="margin:0 0 20px;line-height:1.6;">%2$s</div><p style="margin:0;font-size:13px;opacity:.75;">%3$s</p>',
			esc_html(
				'' !== $this->to_name
					? sprintf(
						/* translators: %s: recipient name */
						__( 'Hi %s,', 'gather-grove-booking' ),
						$this->to_name
					)
					: __( 'Hi,', 'gather-grove-booking' )
			),
			nl2br( esc_html( $this->message ) ),
			esc_html( $about )
		);
	}

	/**
	 * In-account copy: the message itself (an excerpt), linked to the booking.
	 *
	 * @return array<string, string>
	 */
	protected function inbox_copy( string $subject, string $content ): ?array {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $this->message ) ) );
		if ( mb_strlen( $text ) > 200 ) {
			$text = rtrim( mb_substr( $text, 0, 199 ) ) . '…';
		}
		$url = ManageLink::url_for( $this->booking_id );
		return array(
			'title' => $subject,
			'body'  => $text,
			'url'   => '' !== $url ? $url : self::inbox_account_url(),
		);
	}

	/** The plain-text copy the sender may get ("Send me a copy"). */
	public function plain_text(): string {
		return wp_strip_all_tags( str_replace( array( '<br />', '</p>', '</div>' ), array( '', "\n\n", "\n\n" ), $this->get_content() ) );
	}
}
