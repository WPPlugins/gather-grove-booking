<?php
/**
 * Tells someone on a waitlist that the session they were waiting for was
 * cancelled (rule 172).
 *
 * Before 1.201.0 a cancelled session kept its waitlist open: people kept
 * waiting for a class that was not happening, and a pending offer could
 * still be clicked. The cancel now closes the rows
 * (WaitlistService::close_for_cancelled_session()) and this says so — one
 * email per person per cancel action, listing every date it took out.
 *
 * @package GatherGrove\Booking\Notifications
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;

final class WaitlistSessionCancelledEmail extends EmailNotification {

	public const KEY = 'waitlist_session_cancelled';

	/**
	 * @param array{email:string, name:string, user_id:?int, booked_for:string} $person
	 *        SessionCancelNotifier::resolve_person() result.
	 * @param list<array<string, mixed>> $sessions SessionCancelNotifier::describe_session() rows.
	 * @param string                     $reason   Typed reason, or ''.
	 */
	public function __construct(
		private readonly array $person,
		private readonly array $sessions,
		private readonly string $reason = ''
	) {}

	public function get_recipient(): string {
		return (string) ( $this->person['email'] ?? '' );
	}

	protected function get_recipient_user_id(): ?int {
		return isset( $this->person['user_id'] ) ? (int) $this->person['user_id'] : null;
	}

	private function class_id(): int {
		return (int) ( $this->sessions[0]['class_id'] ?? 0 );
	}

	/** @return array<string, string> */
	private function tokens(): array {
		return [
			'{client_name}'   => (string) ( $this->person['name'] ?? '' ),
			'{class_name}'    => (string) ( $this->sessions[0]['class_name'] ?? '' ),
			'{session_date}'  => (string) ( $this->sessions[0]['date'] ?? '' ),
			'{session_count}' => (string) count( $this->sessions ),
			'{reason}'        => $this->reason,
		] + $this->label_tokens( $this->class_id() );
	}

	protected function get_subject(): string {
		$stored = (string) SettingsManager::get( 'email.templates.' . self::KEY . '.subject', '' );
		if ( '' !== $stored ) {
			return $this->replace_template_tokens( $stored, $this->tokens() );
		}

		$default = count( $this->sessions ) > 1
			? __( '{session_count} {class_label_plural_lower} you were waiting for have been cancelled', 'gather-grove-booking' )
			: __( '{class_name} on {session_date} has been cancelled', 'gather-grove-booking' );

		return $this->replace_template_tokens( $default, $this->tokens() );
	}

	protected function get_content(): string {
		$tokens = $this->tokens();

		$stored_body = (string) SettingsManager::get( 'email.templates.' . self::KEY . '.body', '' );
		$intro       = '' !== $stored_body
			? $this->replace_template_tokens( $stored_body, $tokens )
			: $this->replace_template_tokens(
				count( $this->sessions ) > 1
					? __( "You were on the waitlist for the {class_label_plural_lower} below. They have been cancelled, so your places on those waitlists are closed — there's nothing you need to do.", 'gather-grove-booking' )
					: __( "You were on the waitlist for the {class_label_singular_lower} below. It has been cancelled, so your place on the waitlist is closed — there's nothing you need to do.", 'gather-grove-booking' ),
				$tokens
			);

		return $this->get_template(
			'session-cancelled-digest.php',
			[
				'class_id'            => $this->class_id(),
				'sessions'            => $this->sessions,
				'session_count'       => count( $this->sessions ),
				'show_booked'         => false,
				'cancellation_reason' => $this->reason,
				'intro'               => $intro,
				'heading'             => $this->template_heading_for( self::KEY, __( 'A {class_label_singular_lower} you were waiting for was cancelled', 'gather-grove-booking' ), $tokens ),
				'extra_info'          => $this->template_extra_info_for( self::KEY, '', $tokens ),
				'cta_label'           => $this->template_cta_label_for( self::KEY, __( 'Browse our schedule', 'gather-grove-booking' ), $tokens ),
				'cta_url'             => $this->template_cta_url_for( self::KEY, home_url( '/' ) ),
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
