<?php
/**
 * Tells an instructor that sessions they teach were cancelled (rule 172).
 *
 * Before 1.201.0 nobody told the teacher: the clients got an email, the
 * instructor found out by turning up to an empty room. One email per
 * instructor per cancel action — a series cancel (or a 1.202.0 closure) is
 * one digest listing every date, never one email per session. Sent to the
 * lead of record, the active substitute and every co-instructor by
 * SessionCancelNotifier::notify_instructors().
 *
 * @package GatherGrove\Booking\Notifications
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Frontend\AccountSection;
use GatherGrove\Booking\Frontend\SectionPage;
use GatherGrove\Booking\Utilities\Logger;

final class InstructorSessionCancelledEmail extends EmailNotification {

	public const KEY = 'instructor_session_cancelled';

	private string $recipient_email = '';
	private string $instructor_name = '';

	/**
	 * @param int                        $instructor_id ggrove_instructor post ID.
	 * @param list<array<string, mixed>> $sessions      SessionCancelNotifier::describe_session()
	 *                                                  rows, plus `booked`.
	 * @param string                     $reason        Typed reason, or ''.
	 */
	public function __construct(
		private readonly int $instructor_id,
		private readonly array $sessions,
		private readonly string $reason = ''
	) {
		$this->recipient_email = InstructorBookingEmail::resolve_recipient_email( $this->instructor_id );
		$this->instructor_name = (string) get_the_title( $this->instructor_id );

		if ( '' === $this->recipient_email ) {
			Logger::warning(
				'InstructorSessionCancelledEmail: instructor has no email address and no linked user — notification skipped.',
				[ 'instructor_id' => $this->instructor_id ]
			);
		}
	}

	public function get_recipient(): string {
		return $this->recipient_email;
	}

	/** No address on file → skipped quietly (already logged as a warning). */
	public function send(): bool {
		return '' !== $this->recipient_email && parent::send();
	}

	private function class_id(): int {
		return (int) ( $this->sessions[0]['class_id'] ?? 0 );
	}

	/** @return array<string, string> */
	private function tokens(): array {
		return [
			'{instructor_name}' => $this->instructor_name,
			'{class_name}'      => (string) ( $this->sessions[0]['class_name'] ?? '' ),
			'{session_date}'    => (string) ( $this->sessions[0]['date'] ?? '' ),
			'{session_count}'   => (string) count( $this->sessions ),
			'{reason}'          => $this->reason,
		] + $this->label_tokens( $this->class_id(), $this->instructor_id );
	}

	protected function get_subject(): string {
		$stored = (string) SettingsManager::get( 'email.templates.' . self::KEY . '.subject', '' );
		if ( '' !== $stored ) {
			return $this->replace_template_tokens( $stored, $this->tokens() );
		}

		$default = count( $this->sessions ) > 1
			? __( '{session_count} of your {class_label_plural_lower} were cancelled', 'gather-grove-booking' )
			: __( 'Cancelled: {class_name} on {session_date}', 'gather-grove-booking' );

		return $this->replace_template_tokens( $default, $this->tokens() );
	}

	protected function get_content(): string {
		$tokens = $this->tokens();

		$stored_body = (string) SettingsManager::get( 'email.templates.' . self::KEY . '.body', '' );
		$intro       = '' !== $stored_body
			? $this->replace_template_tokens( $stored_body, $tokens )
			: $this->replace_template_tokens(
				count( $this->sessions ) > 1
					? __( 'These {class_label_plural_lower} have been cancelled. Booked clients have been told, and whatever they paid has been returned.', 'gather-grove-booking' )
					: __( 'The {class_label_singular_lower} below has been cancelled. Booked clients have been told, and whatever they paid has been returned.', 'gather-grove-booking' ),
				$tokens
			);

		$dashboard = SectionPage::url( AccountSection::KEY_INSTRUCTOR_URL );

		return $this->get_template(
			'session-cancelled-digest.php',
			[
				'class_id'            => $this->class_id(),
				'instructor_id'       => $this->instructor_id,
				'sessions'            => $this->sessions,
				'session_count'       => count( $this->sessions ),
				'show_booked'         => true,
				'cancellation_reason' => $this->reason,
				'intro'               => $intro,
				'heading'             => $this->template_heading_for( self::KEY, __( 'Hi {instructor_name},', 'gather-grove-booking' ), $tokens ),
				'extra_info'          => $this->template_extra_info_for( self::KEY, '', $tokens ),
				'cta_label'           => $this->template_cta_label_for( self::KEY, __( 'View your schedule', 'gather-grove-booking' ), $tokens ),
				'cta_url'             => $this->template_cta_url_for( self::KEY, '' !== $dashboard ? $dashboard : home_url( '/' ) ),
				'signoff'             => $this->template_signoff_for( self::KEY, '', $tokens ),
			]
		);
	}

	protected function get_notification_type(): string {
		return self::KEY;
	}

	protected function get_related_id(): int {
		return (int) ( $this->sessions[0]['session_id'] ?? 0 );
	}

	protected function get_related_type(): string {
		return 'session';
	}
}
