<?php
/**
 * A studio closure, told to one person (1.202.0, rule 173).
 *
 * One class, four editable templates (Settings → Email → Templates):
 *
 *   - closure_notice            — a client: every booking the closure took
 *                                 out, whose seat, and where the money went
 *                                 (or that a course date is simply dropped);
 *                                 plus any waitlist places it closed.
 *   - closure_notice_waitlist   — someone who was only waitlisted.
 *   - closure_notice_instructor — an instructor: their cancelled sessions and
 *                                 whether a find-a-sub request was withdrawn.
 *   - closure_reminder          — the day before: "no class tomorrow — studio
 *                                 closed", to clients and instructors.
 *
 * Sent by ClosureNotifier ONCE per person, after every batch has run. A notice
 * sent under 36 hours before the closure is the urgent one: its default subject
 * says "today" / "tomorrow", and a studio-edited subject gets "Urgent: ".
 *
 * Colours come from `$styles` (EmailSettings::get_styles(), rule 54) — flat
 * hex, since no email client resolves CSS var().
 *
 * @package GatherGrove\Booking\Notifications
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Frontend\AccountSection;
use GatherGrove\Booking\Frontend\SectionPage;
use GatherGrove\Booking\Services\ClosureWindow;

final class ClosureNoticeEmail extends EmailNotification {

	public const KEY            = 'closure_notice';
	public const KEY_WAITLIST   = 'closure_notice_waitlist';
	public const KEY_INSTRUCTOR = 'closure_notice_instructor';
	public const KEY_REMINDER   = 'closure_reminder';

	/**
	 * @param string                     $key     One of the KEY_* constants.
	 * @param array<string, mixed>       $person  email, name, user_id, booked_for.
	 * @param list<array<string, mixed>> $rows    Session rows (describe_session() + outcome_lines,
	 *                                            booked_for, seats, course, booked, sub_request_closed).
	 * @param object                     $closure Decoded gg_closures row.
	 * @param array<string, mixed>       $opts    urgency (''|today|tomorrow|soon), waitlist_rows,
	 *                                            audience ('client'|'instructor', reminders).
	 */
	public function __construct(
		private readonly string $key,
		private readonly array $person,
		private readonly array $rows,
		private readonly object $closure,
		private readonly array $opts = []
	) {}

	public function get_recipient(): string {
		return (string) ( $this->person['email'] ?? '' );
	}

	protected function get_recipient_user_id(): ?int {
		$user_id = (int) ( $this->person['user_id'] ?? 0 );
		return $user_id > 0 ? $user_id : null;
	}

	/** No address on file → skipped quietly. */
	public function send(): bool {
		return '' !== $this->get_recipient() && parent::send();
	}

	private function is_instructor(): bool {
		return self::KEY_INSTRUCTOR === $this->key
			|| ( self::KEY_REMINDER === $this->key && 'instructor' === ( $this->opts['audience'] ?? '' ) );
	}

	private function urgency(): string {
		return (string) ( $this->opts['urgency'] ?? '' );
	}

	private function dates(): string {
		return ClosureWindow::label( (string) $this->closure->start_local, (string) $this->closure->end_local, (bool) $this->closure->all_day );
	}

	/** @return array<string, string> */
	private function tokens(): array {
		$name = (string) ( $this->person['name'] ?? '' );
		return [
			'{client_name}'     => $name,
			'{instructor_name}' => $name,
			'{closure_title}'   => (string) $this->closure->title,
			'{closure_dates}'   => $this->dates(),
			'{reason}'          => (string) $this->closure->reason,
			'{session_count}'   => (string) count( $this->rows ),
		] + $this->label_tokens( (int) ( $this->rows[0]['class_id'] ?? 0 ) );
	}

	protected function get_subject(): string {
		$tokens  = $this->tokens();
		$urgency = $this->urgency();
		$stored  = (string) SettingsManager::get( 'email.templates.' . $this->key . '.subject', '' );

		if ( '' !== $stored ) {
			$subject = $this->replace_template_tokens( $stored, $tokens );
			return ( '' !== $urgency && self::KEY_REMINDER !== $this->key )
				/* translators: %s: the studio's own subject line */
				? sprintf( __( 'Urgent: %s', 'gather-grove-booking' ), $subject )
				: $subject;
		}

		return $this->replace_template_tokens( self::default_subject( $this->key, $urgency ), $tokens );
	}

	/** The default subject for a template key at an urgency. */
	public static function default_subject( string $key, string $urgency = '' ): string {
		if ( self::KEY_REMINDER === $key ) {
			return __( 'No {class_label_singular_lower} tomorrow — studio closed: {closure_title}', 'gather-grove-booking' );
		}
		switch ( $urgency ) {
			case 'today':
				return __( 'Studio closed today — {closure_title}', 'gather-grove-booking' );
			case 'tomorrow':
				return __( 'Studio closed tomorrow — {closure_title}', 'gather-grove-booking' );
			case 'soon':
				return __( 'Urgent: studio closed {closure_dates} — {closure_title}', 'gather-grove-booking' );
		}
		return self::KEY_INSTRUCTOR === $key
			? __( 'Studio closed {closure_dates} — your {class_label_plural_lower} are cancelled', 'gather-grove-booking' )
			: __( 'Studio closed {closure_dates} — {closure_title}', 'gather-grove-booking' );
	}

	/** The default intro paragraph. */
	private function default_body(): string {
		switch ( $this->key ) {
			case self::KEY_WAITLIST:
				return __( 'You were on the waitlist for the {class_label_plural_lower} below. The studio is closed {closure_dates}, so they will not run and your waitlist places are closed. There is nothing you need to do.', 'gather-grove-booking' );
			case self::KEY_INSTRUCTOR:
				return __( 'The studio is closed {closure_dates}. The {class_label_plural_lower} below are cancelled. Booked clients have been told, and whatever they paid has been returned.', 'gather-grove-booking' );
			case self::KEY_REMINDER:
				return $this->is_instructor()
					? __( 'A reminder that the studio is closed tomorrow ({closure_title}), so these {class_label_plural_lower} will not run.', 'gather-grove-booking' )
					: __( 'A reminder that the studio is closed tomorrow ({closure_title}), so there is no {class_label_singular_lower} for you. Your booking has already been taken care of — there is nothing you need to do.', 'gather-grove-booking' );
		}
		return __( 'The studio is closed {closure_dates}, so the bookings below will not go ahead. Here is what happens to each one — there is nothing you need to do.', 'gather-grove-booking' );
	}

	protected function get_content(): string {
		$tokens = $this->tokens();

		$stored_body = (string) SettingsManager::get( 'email.templates.' . $this->key . '.body', '' );
		$intro       = $this->replace_template_tokens( '' !== $stored_body ? $stored_body : $this->default_body(), $tokens );

		$default_heading = $this->is_instructor() ? __( 'Hi {instructor_name},', 'gather-grove-booking' ) : __( 'Hi {client_name},', 'gather-grove-booking' );
		$portal          = SectionPage::url( $this->is_instructor() ? AccountSection::KEY_INSTRUCTOR_URL : AccountSection::KEY_ACCOUNT_URL );

		return $this->get_template(
			'closure-notice.php',
			[
				'class_id'            => (int) ( $this->rows[0]['class_id'] ?? 0 ),
				'rows'                => $this->rows,
				'waitlist_rows'       => (array) ( $this->opts['waitlist_rows'] ?? [] ),
				'show_booked'         => $this->is_instructor(),
				'show_outcomes'       => self::KEY === $this->key,
				'cancellation_reason' => self::KEY_REMINDER === $this->key ? '' : (string) $this->closure->reason,
				'intro'               => $intro,
				'heading'             => $this->template_heading_for( $this->key, $default_heading, $tokens ),
				'extra_info'          => $this->template_extra_info_for( $this->key, '', $tokens ),
				'cta_label'           => $this->template_cta_label_for( $this->key, $this->is_instructor() ? __( 'View your schedule', 'gather-grove-booking' ) : __( 'View your bookings', 'gather-grove-booking' ), $tokens ),
				'cta_url'             => $this->template_cta_url_for( $this->key, '' !== $portal ? $portal : home_url( '/' ) ),
				'signoff'             => $this->template_signoff_for( $this->key, '', $tokens ),
			]
		);
	}

	protected function get_notification_type(): string {
		return $this->key;
	}

	protected function get_related_id(): int {
		return (int) $this->closure->id;
	}

	protected function get_related_type(): string {
		return 'closure';
	}
}
