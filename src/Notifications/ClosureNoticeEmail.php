<?php
/**
 * A studio closure, told to one person (1.202.0, rule 173).
 *
 * One class, six editable templates (Settings → Email → Templates):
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
 *   - closure_reopened          — (1.211.0) a client whose session a closure
 *                                 had cancelled: it is back on (its dates
 *                                 changed, or it was ended with "bring the
 *                                 classes back"). Book again — or, for a
 *                                 course date, you are booked in again.
 *   - closure_reopened_instructor — the same, to the teaching team.
 *
 * A closure that is not the whole studio (some rooms, classes, instructors
 * or locations — a bulk cancel) never tells anyone the studio is closed
 * (1.211.0): its defaults say "cancelled", and {closure_headline} reads
 * "Studio closed" or "Cancelled" to match.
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
use GatherGrove\Booking\Frontend\ScheduleSection;
use GatherGrove\Booking\Frontend\SectionPage;
use GatherGrove\Booking\Services\ClosureWindow;

final class ClosureNoticeEmail extends EmailNotification {

	public const KEY                     = 'closure_notice';
	public const KEY_WAITLIST            = 'closure_notice_waitlist';
	public const KEY_INSTRUCTOR          = 'closure_notice_instructor';
	public const KEY_REMINDER            = 'closure_reminder';
	public const KEY_REOPENED            = 'closure_reopened';
	public const KEY_REOPENED_INSTRUCTOR = 'closure_reopened_instructor';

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
			|| self::KEY_REOPENED_INSTRUCTOR === $this->key
			|| ( self::KEY_REMINDER === $this->key && 'instructor' === ( $this->opts['audience'] ?? '' ) );
	}

	private function is_reopened(): bool {
		return in_array( $this->key, [ self::KEY_REOPENED, self::KEY_REOPENED_INSTRUCTOR ], true );
	}

	private function whole_studio(): bool {
		return ClosureWindow::is_whole_studio( (array) ( $this->closure->scope ?? [] ) );
	}

	/** "Studio closed" for a whole-studio closure, "Cancelled" for a bulk cancel. */
	public static function headline( bool $whole_studio ): string {
		return $whole_studio ? __( 'Studio closed', 'gather-grove-booking' ) : __( 'Cancelled', 'gather-grove-booking' );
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
			'{client_name}'      => $name,
			'{instructor_name}'  => $name,
			'{closure_title}'    => (string) $this->closure->title,
			'{closure_dates}'    => $this->dates(),
			'{reason}'           => (string) $this->closure->reason,
			'{session_count}'    => (string) count( $this->rows ),
			'{closure_headline}' => self::headline( $this->whole_studio() ),
		] + $this->label_tokens( (int) ( $this->rows[0]['class_id'] ?? 0 ) );
	}

	protected function get_subject(): string {
		$tokens  = $this->tokens();
		$urgency = $this->urgency();
		$stored  = (string) SettingsManager::get( 'email.templates.' . $this->key . '.subject', '' );

		if ( '' !== $stored ) {
			$subject = $this->replace_template_tokens( $stored, $tokens );
			return ( '' !== $urgency && self::KEY_REMINDER !== $this->key && ! $this->is_reopened() )
				/* translators: %s: the studio's own subject line */
				? sprintf( __( 'Urgent: %s', 'gather-grove-booking' ), $subject )
				: $subject;
		}

		return $this->replace_template_tokens( self::default_subject( $this->key, $urgency, $this->whole_studio(), count( $this->rows ) ), $tokens );
	}

	/**
	 * The default subject for a template key at an urgency. Only a
	 * whole-studio closure says "Studio closed" (1.211.0).
	 *
	 * @param int $rows Sessions in the email (the reopened subject names one or counts them).
	 */
	public static function default_subject( string $key, string $urgency = '', bool $whole_studio = true, int $rows = 1 ): string {
		if ( self::KEY_REOPENED === $key || self::KEY_REOPENED_INSTRUCTOR === $key ) {
			return $rows > 1
				? __( 'Good news: your {class_label_plural_lower} are back on', 'gather-grove-booking' )
				: __( 'Good news: your {class_label_singular_lower} is back on', 'gather-grove-booking' );
		}
		if ( self::KEY_REMINDER === $key ) {
			return $whole_studio
				? __( 'No {class_label_singular_lower} tomorrow — studio closed: {closure_title}', 'gather-grove-booking' )
				: __( 'Reminder: your {class_label_singular_lower} tomorrow is cancelled — {closure_title}', 'gather-grove-booking' );
		}
		if ( ! $whole_studio ) {
			switch ( $urgency ) {
				case 'today':
					return __( 'Cancelled today — {closure_title}', 'gather-grove-booking' );
				case 'tomorrow':
					return __( 'Cancelled tomorrow — {closure_title}', 'gather-grove-booking' );
				case 'soon':
					return __( 'Urgent: cancelled {closure_dates} — {closure_title}', 'gather-grove-booking' );
			}
			return self::KEY_INSTRUCTOR === $key
				? __( 'Your {class_label_plural_lower} on {closure_dates} are cancelled — {closure_title}', 'gather-grove-booking' )
				: __( 'Cancelled {closure_dates} — {closure_title}', 'gather-grove-booking' );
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
		return self::default_body_for( $this->key, $this->whole_studio(), $this->is_instructor(), count( $this->rows ) );
	}

	/**
	 * The default intro paragraph for a key (whole studio or a bulk cancel).
	 *
	 * @param int $rows Sessions in the email — a "back on" email names one or many.
	 */
	public static function default_body_for( string $key, bool $whole_studio, bool $instructor = false, int $rows = 2 ): string {
		switch ( $key ) {
			case self::KEY_REOPENED:
				return 1 === $rows
					? __( 'Good news — the {class_label_singular_lower} below was cancelled ({closure_title}), but it is going ahead after all. Here is where you stand.', 'gather-grove-booking' )
					: __( 'Good news — the {class_label_plural_lower} below were cancelled ({closure_title}), but they are going ahead after all. Here is where you stand for each one.', 'gather-grove-booking' );
			case self::KEY_REOPENED_INSTRUCTOR:
				return 1 === $rows
					? __( 'Good news — the {class_label_singular_lower} below was cancelled ({closure_title}), but it is going ahead after all, so it is back on your schedule. Clients can book again now. If you had asked for a sub, that request was withdrawn — ask again if you still need one.', 'gather-grove-booking' )
					: __( 'Good news — the {class_label_plural_lower} below were cancelled ({closure_title}), but they are going ahead after all, so they are back on your schedule. Clients can book again now. If you had asked for a sub, that request was withdrawn — ask again if you still need one.', 'gather-grove-booking' );
			case self::KEY_WAITLIST:
				return $whole_studio
					? __( 'You were on the waitlist for the {class_label_plural_lower} below. The studio is closed {closure_dates}, so they will not run and your waitlist places are closed. There is nothing you need to do.', 'gather-grove-booking' )
					: __( 'You were on the waitlist for the {class_label_plural_lower} below. They are cancelled ({closure_dates}), so your waitlist places are closed. There is nothing you need to do.', 'gather-grove-booking' );
			case self::KEY_INSTRUCTOR:
				return $whole_studio
					? __( 'The studio is closed {closure_dates}. The {class_label_plural_lower} below are cancelled. Booked clients have been told, and whatever they paid has been returned.', 'gather-grove-booking' )
					: __( 'The {class_label_plural_lower} below are cancelled ({closure_dates}). Booked clients have been told, and whatever they paid has been returned.', 'gather-grove-booking' );
			case self::KEY_REMINDER:
				if ( $whole_studio ) {
					return $instructor
						? __( 'A reminder that the studio is closed tomorrow ({closure_title}), so these {class_label_plural_lower} will not run.', 'gather-grove-booking' )
						: __( 'A reminder that the studio is closed tomorrow ({closure_title}), so there is no {class_label_singular_lower} for you. Your booking has already been taken care of — there is nothing you need to do.', 'gather-grove-booking' );
				}
				return $instructor
					? __( 'A reminder that these {class_label_plural_lower} tomorrow are cancelled ({closure_title}), so they will not run.', 'gather-grove-booking' )
					: __( 'A reminder that your {class_label_singular_lower} tomorrow is cancelled ({closure_title}). Your booking has already been taken care of — there is nothing you need to do.', 'gather-grove-booking' );
		}
		return $whole_studio
			? __( 'The studio is closed {closure_dates}, so the bookings below will not go ahead. Here is what happens to each one — there is nothing you need to do.', 'gather-grove-booking' )
			: __( 'The {class_label_plural_lower} below are cancelled ({closure_dates}), so these bookings will not go ahead. Here is what happens to each one — there is nothing you need to do.', 'gather-grove-booking' );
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
				'show_booked'         => $this->is_instructor() && ! $this->is_reopened(),
				'show_outcomes'       => self::KEY === $this->key || self::KEY_REOPENED === $this->key,
				'struck'              => ! $this->is_reopened(),
				'cancellation_reason' => self::KEY_REMINDER === $this->key || $this->is_reopened() ? '' : (string) $this->closure->reason,
				'reason_heading'      => $this->whole_studio() ? __( 'Why we are closed', 'gather-grove-booking' ) : __( 'Why', 'gather-grove-booking' ),
				'intro'               => $intro,
				'heading'             => $this->template_heading_for( $this->key, $default_heading, $tokens ),
				'extra_info'          => $this->template_extra_info_for( $this->key, '', $tokens ),
				'cta_label'           => $this->template_cta_label_for( $this->key, $this->default_cta_label(), $tokens ),
				'cta_url'             => $this->template_cta_url_for( $this->key, $this->default_cta_url( $portal ) ),
				'signoff'             => $this->template_signoff_for( $this->key, '', $tokens ),
			]
		);
	}

	/** Every row in a "back on" email is already booked again (course dates): nothing to book. */
	private function all_restored(): bool {
		return [] !== $this->rows && [] === array_filter( $this->rows, static fn( array $r ): bool => empty( $r['restored'] ) );
	}

	private function default_cta_label(): string {
		if ( self::KEY_REOPENED === $this->key && ! $this->all_restored() ) {
			return __( 'Book again', 'gather-grove-booking' );
		}
		return $this->is_instructor() ? __( 'View your schedule', 'gather-grove-booking' ) : __( 'View your bookings', 'gather-grove-booking' );
	}

	private function default_cta_url( string $portal ): string {
		if ( self::KEY_REOPENED === $this->key && ! $this->all_restored() ) {
			$schedule = ScheduleSection::schedule_url();
			if ( '' !== $schedule ) {
				return $schedule;
			}
		}
		return '' !== $portal ? $portal : home_url( '/' );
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
