<?php
/**
 * Registers the Email settings section and fields.
 *
 * Option stored as array in 'gather_grove_email'.
 * SettingsManager keys: email.header_bg_color, email.header_text_color,
 * email.body_bg_color, email.card_bg_color, email.body_text_color,
 * email.link_color, email.button_bg_color, email.button_text_color,
 * email.button_border_radius, email.font_family, email.base_font_size,
 * email.footer_text_color, email.footer_text,
 * email.templates.{key}.subject, email.templates.{key}.body.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Settings;

use GatherGrove\Core\Brand\ElementorVariables;
use GatherGrove\Core\Email\Styles;

defined( 'ABSPATH' ) || exit;

final class EmailSettings {

	private const OPTION_NAME      = 'gather_grove_email';

	/** The option holding the email style bag and every template row. */
	public const OPTION = self::OPTION_NAME;
	private const PAGE_SLUG        = 'gg-booking-settings-email';
	private const SECTION_STYLE    = 'gg_email_style';
	private const SECTION_SENDER   = 'gg_email_sender';

	/**
	 * Editable notification templates. Each entry:
	 *   label         — accordion title in Settings UI
	 *   subject       — default subject line (placeholder text in input)
	 *   heading       — default top-of-email heading
	 *   body          — default intro paragraph
	 *   signoff       — default closing paragraph
	 *   cta_label     — (automation types only) default button text
	 *   cta_url       — (automation types only) default button URL — usually
	 *                   resolved dynamically by the sender, leave blank to
	 *                   inherit the sender's resolved value
	 *   has_cta       — bool — whether to render cta_label/cta_url inputs
	 *   notice_default — (optional) bool — extra_info is a callout whose
	 *                   default text SHOWS until the studio saves the field
	 *                   (then saved-blank hides it). The settings screen
	 *                   pre-fills the textarea with the default so saving the
	 *                   page untouched keeps the text. Senders read it via
	 *                   EmailNotification::template_notice_for() and
	 *                   self::default_notice().
	 *   placeholders  — comma-separated tokens shown as a hint
	 *
	 * Studios override any field by typing into the matching input on the
	 * Templates accordion. Blank → fall back to the default.
	 */
	private const TEMPLATE_KEYS = [
		'booking_confirmed'   => [
			'label'        => 'Booking Confirmed',
			'subject'      => 'Your booking is confirmed — {class_name}',
			'heading'      => "You're booked, {client_name}!",
			// Default body uses the new Custom Label merge tokens (rule 124).
			// "{class_label_singular_lower}" resolves to "class" / "gathering"
			// / "session" / etc. depending on the studio's Custom Labels
			// override AND the assigned Class Type's per-type override.
			'body'         => 'Your spot is confirmed. We look forward to seeing you at {class_label_singular_lower}.',
			'extra_info'   => '',
			'signoff'      => '',
			'cta_label'    => 'Add to Google Calendar',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {class_name}, {session_date}, {session_time}, {location_name}, {instructor_name}, {class_label_singular}, {class_label_plural}, {class_label_singular_lower}, {class_label_plural_lower}, {instructor_label_singular}, {instructor_label_plural}',
		],
		'appointment_confirmed' => [
			'label'        => 'Appointment Confirmed',
			'subject'      => 'Your appointment is confirmed — {service_name}',
			'heading'      => "You're booked, {client_name}!",
			'body'         => 'Your appointment is confirmed. We look forward to seeing you.',
			'extra_info'   => '',
			'signoff'      => '',
			'cta_label'    => 'Add to Google Calendar',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {service_name}, {session_date}, {session_time}, {location_name}, {instructor_name}, {deposit_paid}, {balance_due}, {total_amount}, {instructor_label_singular}, {instructor_label_plural}',
		],
		'appointment_rescheduled' => [
			'label'        => 'Appointment Rescheduled',
			'subject'      => 'Your appointment has moved — {service_name}',
			'heading'      => 'Your new time, {client_name}',
			'body'         => 'Your appointment has moved. Here are the new details.',
			'extra_info'   => '',
			'signoff'      => '',
			'cta_label'    => 'Add to Google Calendar',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {service_name}, {session_date}, {session_time}, {location_name}, {instructor_name}, {deposit_paid}, {balance_due}, {total_amount}, {instructor_label_singular}, {instructor_label_plural}',
		],
		'enrollment_confirmed' => [
			'label'        => 'Course Enrollment Confirmed',
			'subject'      => "You're enrolled — {class_name}",
			'heading'      => "You're enrolled, {client_name}!",
			// One email covering the whole course (rule 157), so the body
			// speaks about the run rather than a single date — the schedule
			// itself is rendered below it from the child bookings.
			'body'         => 'Your place in the course is confirmed. All {session_count} dates are listed below.',
			'extra_info'   => '',
			'signoff'      => '',
			'cta_label'    => 'Add all dates to your calendar',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {class_name}, {session_count}, {first_session}, {location_name}, {instructor_name}, {class_label_singular}, {class_label_plural}, {class_label_singular_lower}, {class_label_plural_lower}, {instructor_label_singular}, {instructor_label_plural}',
		],
		'enrollment_cancelled' => [
			'label'        => 'Course Enrollment Cancelled',
			'subject'      => 'Your enrollment has been cancelled — {class_name}',
			'heading'      => 'Your enrollment has been cancelled',
			// One email for the whole course (rule 157): the released dates are
			// listed below the body from the cancelled child bookings.
			'body'         => 'Your place in {class_name} has been cancelled. The {session_count} remaining dates below have been released.',
			'extra_info'   => '',
			'signoff'      => '',
			'cta_label'    => 'Browse our schedule',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {class_name}, {session_count}, {refund_amount}, {class_label_singular}, {class_label_plural}, {class_label_singular_lower}, {class_label_plural_lower}',
		],
		'booking_cancelled'   => [
			'label'        => 'Booking Cancelled',
			'subject'      => 'Your booking has been cancelled — {class_name}',
			'heading'      => 'Your booking has been cancelled',
			'body'         => 'Your booking for {class_name} on {session_date} has been cancelled.',
			'extra_info'   => '',
			'signoff'      => '',
			'cta_label'    => 'Book another {class_label_singular_lower}',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {class_name}, {session_date}, {session_time}',
		],
		'booking_reminder'    => [
			'label'        => 'Booking Reminder',
			'subject'      => 'Reminder: {class_name} at {session_time}',
			'heading'      => 'See you soon!',
			'body'         => 'This is a friendly reminder about your upcoming {class_label_singular_lower}.',
			'extra_info'   => "Arrive a few minutes early, bring water, and wear comfortable clothing. We're excited to see you!",
			'notice_default' => true,
			'signoff'      => '',
			'cta_label'    => 'Join the {class_label_singular_lower} online',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {class_name}, {session_date}, {session_time}, {location_name}, {instructor_name}, {class_label_singular}, {class_label_singular_lower}, {instructor_label_singular}, {studio_label_singular_lower}, {the_studio}, {your_studio}',
		],
		'session_cancelled'   => [
			'label'        => 'Session Cancelled',
			'subject'      => '{class_label_singular} cancelled — {class_name} on {session_date}',
			'heading'      => 'A class on your schedule was cancelled',
			'body'         => "We're sorry to inform you that your upcoming {class_label_singular_lower} has been cancelled.",
			'extra_info'   => '',
			'signoff'      => 'We hope to see you at another {class_label_singular_lower} soon. Thank you for your understanding.',
			'cta_label'    => 'View our schedule',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {class_name}, {session_date}, {class_label_singular}, {class_label_plural}, {class_label_singular_lower}, {class_label_plural_lower}, {class_label_with_article}',
		],
		// Rule 172 (1.201.0): the teaching team and the waitlist hear about a
		// cancel too — one email per person per cancel action (a series is
		// one digest). Multi-session sends switch to plural default copy.
		'instructor_session_cancelled' => [
			'label'        => 'Instructor — Session Cancelled',
			'subject'      => 'Cancelled: {class_name} on {session_date}',
			'heading'      => 'Hi {instructor_name},',
			'body'         => 'The {class_label_singular_lower} below has been cancelled. Booked clients have been told, and whatever they paid has been returned.',
			'extra_info'   => '',
			'signoff'      => '',
			'cta_label'    => 'View your schedule',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{instructor_name}, {class_name}, {session_date}, {session_count}, {reason}, {class_label_singular}, {class_label_plural}, {class_label_singular_lower}, {class_label_plural_lower}',
		],
		'waitlist_session_cancelled' => [
			'label'        => 'Waitlist — Session Cancelled',
			'subject'      => '{class_name} on {session_date} has been cancelled',
			'heading'      => 'A {class_label_singular_lower} you were waiting for was cancelled',
			'body'         => "You were on the waitlist for the {class_label_singular_lower} below. It has been cancelled, so your place on the waitlist is closed — there's nothing you need to do.",
			'extra_info'   => '',
			'signoff'      => '',
			'cta_label'    => 'Browse our schedule',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {class_name}, {session_date}, {session_count}, {reason}, {class_label_singular}, {class_label_plural}, {class_label_singular_lower}, {class_label_plural_lower}',
		],
		// Closed for Business (1.202.0, rule 173): one email per person per
		// closure, sent after every session is cancelled so it can say where
		// each booking's money went. A notice under 36 hours before the
		// closure uses an urgent default subject ("Studio closed tomorrow").
		// The defaults shown are the whole-studio ones; a narrower closure (a
		// bulk cancel, 1.211.0) says "cancelled" instead, and
		// {closure_headline} reads "Studio closed" or "Cancelled" to match.
		'closure_notice' => [
			'label'        => 'Studio Closure — Clients',
			'subject'      => 'Studio closed {closure_dates} — {closure_title}',
			'heading'      => 'Hi {client_name},',
			'body'         => 'The studio is closed {closure_dates}, so the bookings below will not go ahead. Here is what happens to each one — there is nothing you need to do.',
			'extra_info'   => '',
			'signoff'      => '',
			'cta_label'    => 'View your bookings',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {closure_title}, {closure_dates}, {reason}, {session_count}, {closure_headline}, {class_label_singular}, {class_label_plural}, {class_label_singular_lower}, {class_label_plural_lower}',
		],
		'closure_notice_waitlist' => [
			'label'        => 'Studio Closure — Waitlist',
			'subject'      => 'Studio closed {closure_dates} — {closure_title}',
			'heading'      => 'Hi {client_name},',
			'body'         => 'You were on the waitlist for the {class_label_plural_lower} below. The studio is closed {closure_dates}, so they will not run and your waitlist places are closed. There is nothing you need to do.',
			'extra_info'   => '',
			'signoff'      => '',
			'cta_label'    => 'View your bookings',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {closure_title}, {closure_dates}, {reason}, {session_count}, {closure_headline}, {class_label_singular}, {class_label_plural}, {class_label_singular_lower}, {class_label_plural_lower}',
		],
		'closure_notice_instructor' => [
			'label'        => 'Studio Closure — Instructors',
			'subject'      => 'Studio closed {closure_dates} — your {class_label_plural_lower} are cancelled',
			'heading'      => 'Hi {instructor_name},',
			'body'         => 'The studio is closed {closure_dates}. The {class_label_plural_lower} below are cancelled. Booked clients have been told, and whatever they paid has been returned.',
			'extra_info'   => '',
			'signoff'      => '',
			'cta_label'    => 'View your schedule',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{instructor_name}, {closure_title}, {closure_dates}, {reason}, {session_count}, {closure_headline}, {class_label_singular}, {class_label_plural}, {class_label_singular_lower}, {class_label_plural_lower}',
		],
		'closure_reminder' => [
			'label'        => 'Studio Closure — Day-Before Reminder',
			'subject'      => 'No {class_label_singular_lower} tomorrow — studio closed: {closure_title}',
			'heading'      => 'Hi {client_name},',
			'body'         => 'A reminder that the studio is closed tomorrow ({closure_title}), so there is no {class_label_singular_lower} for you. Your booking has already been taken care of — there is nothing you need to do.',
			'extra_info'   => '',
			'signoff'      => '',
			'cta_label'    => 'View your bookings',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {instructor_name}, {closure_title}, {closure_dates}, {reason}, {session_count}, {closure_headline}, {class_label_singular}, {class_label_plural}, {class_label_singular_lower}, {class_label_plural_lower}',
		],
		'closure_summary' => [
			'label'        => 'Studio Closure — Staff Summary',
			'subject'      => 'Closure done: {closure_title} ({closure_dates})',
			'heading'      => '{closure_title}',
			'body'         => 'The studio closure has finished running. Everyone affected has been emailed once, and the money below has been returned.',
			'extra_info'   => '',
			'signoff'      => '',
			'cta_label'    => 'View the closure',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{closure_title}, {closure_dates}, {reason}, {session_count}',
		],
		// A closure's dates changed, or it was ended with "bring the classes
		// back" (1.211.0): the sessions it let go are back on, EMPTY. One
		// email per person — book again (a course date is simply restored).
		'closure_reopened' => [
			'label'        => 'Closure — Back On (Clients)',
			'subject'      => 'Good news: your {class_label_singular_lower} is back on',
			'heading'      => 'Hi {client_name},',
			'body'         => 'Good news — the {class_label_plural_lower} below were cancelled ({closure_title}), but they are going ahead after all. Here is where you stand for each one.',
			'extra_info'   => '',
			'signoff'      => '',
			'cta_label'    => 'Book again',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {closure_title}, {closure_dates}, {session_count}, {closure_headline}, {class_label_singular}, {class_label_plural}, {class_label_singular_lower}, {class_label_plural_lower}',
		],
		'closure_reopened_instructor' => [
			'label'        => 'Closure — Back On (Instructors)',
			'subject'      => 'Good news: your {class_label_singular_lower} is back on',
			'heading'      => 'Hi {instructor_name},',
			'body'         => 'Good news — the {class_label_plural_lower} below were cancelled ({closure_title}), but they are going ahead after all, so they are back on your schedule. Clients can book again now. If you had asked for a sub, that request was withdrawn — ask again if you still need one.',
			'extra_info'   => '',
			'signoff'      => '',
			'cta_label'    => 'View your schedule',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{instructor_name}, {closure_title}, {closure_dates}, {session_count}, {closure_headline}, {class_label_singular}, {class_label_plural}, {class_label_singular_lower}, {class_label_plural_lower}',
		],
		'waitlist_joined'     => [
			'label'        => 'Waitlist — Joined',
			'subject'      => "You're on the waitlist for {class_name}",
			'heading'      => "You're on the waitlist",
			'body'         => "This {class_label_singular_lower} is currently full but we have you on the waitlist for {class_name} on {session_date}. We'll let you know if a spot opens.",
			'extra_info'   => "If a seat opens, you'll receive an email with a link to claim it. You'll have {accept_window_hours} hours to respond before the spot is offered to the next person on the waitlist.",
			'notice_default' => true,
			'signoff'      => '',
			'cta_label'    => 'Browse Other {class_label_plural}',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {class_name}, {session_date}, {session_time}, {position}, {accept_window_hours}, {class_label_singular}, {class_label_plural}, {class_label_singular_lower}, {class_label_singular}, {class_label_plural}, {class_label_singular_lower}, {class_label_plural_lower}, {class_label_with_article}',
		],
		'waitlist_notified'   => [
			'label'        => 'Waitlist — Spot Available',
			'subject'      => 'A spot opened up — {class_name}',
			'heading'      => 'Good news — a spot opened up!',
			'body'         => 'Good news — a spot has opened in {class_name} on {session_date}. Book now before it fills up.',
			'extra_info'   => '',
			'signoff'      => 'This spot cannot be held without completing the booking.',
			'cta_label'    => 'Claim Your Spot',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {class_name}, {session_date}, {session_time}, {booking_url}',
		],
		'instructor_booking'  => [
			'label'        => 'Instructor Booking Notification',
			'subject'      => 'New booking: {class_name} on {session_date}',
			'heading'      => 'A new booking just came in',
			'body'         => 'You have a new booking for one of your {class_label_plural_lower}.',
			'extra_info'   => '',
			'signoff'      => '',
			'cta_label'    => 'View Attendance List',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{instructor_name}, {class_name}, {session_date}, {client_name}, {enrolled}, {capacity}, {class_label_singular}, {class_label_plural}, {class_label_singular_lower}, {class_label_plural_lower}, {class_label_with_article}',
		],
		'instructor_enrollment' => [
			'label'        => 'Instructor Course Enrollment Notification',
			'subject'      => 'New enrollment: {client_name} joined {class_name}',
			'heading'      => 'A new enrollment just came in',
			'body'         => '{client_name} has enrolled in {class_name}, and is now on your roster for all {session_count} sessions below.',
			'extra_info'   => '',
			'signoff'      => '',
			'cta_label'    => 'View Course Roster',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{instructor_name}, {class_name}, {client_name}, {session_count}, {first_session}',
		],
		'substitute_assigned' => [
			'label'        => 'Substitute Assigned',
			'subject'      => "You're covering {class_name} on {session_date}",
			'heading'      => "You're covering {class_label_with_article}",
			'body'         => 'You have been assigned to cover {class_label_with_article}.',
			'extra_info'   => '',
			'signoff'      => '',
			'cta_label'    => 'View {class_label_singular} Roster',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{instructor_name}, {class_name}, {session_date}, {original_instructor_name}, {class_label_singular}, {class_label_plural}, {class_label_singular_lower}, {class_label_plural_lower}, {class_label_with_article}',
		],
		'substitute_cleared'  => [
			'label'        => 'Substitute Cleared',
			'subject'      => "You're back on the roster for {class_name}",
			'heading'      => "You're back on the roster",
			'body'         => "You're back on the roster for the following {class_label_singular_lower}.",
			'extra_info'   => '',
			'signoff'      => '',
			'cta_label'    => 'View {class_label_singular} Roster',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{instructor_name}, {class_name}, {session_date}, {class_label_singular}, {class_label_plural}, {class_label_singular_lower}, {class_label_plural_lower}, {class_label_with_article}',
		],
		'invoice'             => [
			'label'        => 'Invoice',
			'subject'      => 'Invoice {invoice_number} from {studio_name}',
			'heading'      => 'You have a new invoice',
			'body'         => 'You have a new invoice. Please review the details below and click the button to complete your payment.',
			'extra_info'   => '',
			'signoff'      => 'Thank you.',
			'cta_label'    => 'Pay Now',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {invoice_number}, {amount}, {description}, {payment_url}, {expires_date}, {studio_name}',
		],
		'email_verification'  => [
			'label'        => 'Email Verification',
			'subject'      => 'Confirm your email — {studio_name}',
			'heading'      => 'One quick step',
			'body'         => 'Hi {client_name} — thanks for signing up at {studio_name}. Please confirm your email address by clicking the button below.',
			'extra_info'   => '',
			'signoff'      => '',
			'cta_label'    => 'Verify Email',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {studio_name}, {verify_url}',
		],
		'household_invite'    => [
			'label'        => 'Household Invitation',
			'subject'      => '{payer_name} invited you to their household',
			'heading'      => "You've been invited to a household",
			'body'         => 'Hi {invited_name} — {payer_name} would like to add you to their household at {studio_name}. To accept, sign in (or create an account) using this email address.',
			'extra_info'   => '',
			'signoff'      => '',
			'cta_label'    => 'Accept invitation',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{invited_name}, {payer_name}, {studio_name}, {accept_url}',
		],
		'guest_account_welcome' => [
			'label'        => 'Guest Account Welcome',
			'subject'      => 'Welcome to {studio_name} — your account is ready',
			'heading'      => 'Your account is ready',
			'body'         => "Hi {client_name} — thanks for signing up with {studio_name}! We've set up a free account for you so you can manage your bookings and packages, see your booking history, and book again with one click next time.",
			'extra_info'   => '',
			'signoff'      => '',
			'cta_label'    => 'Set Your Password',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {studio_name}, {setup_url}',
		],
		// Sent by hand from the Waivers compliance screen — never scheduled.
		// The body deliberately branches in the template (re-sign vs first
		// ask), so this entry edits the framing around it, not that sentence.
		'waiver_reminder'     => [
			'label'        => 'Waiver Reminder',
			'subject'      => 'We still need your signed waiver for {studio_name}',
			'heading'      => 'A quick signature, please',
			'body'         => '',
			'extra_info'   => '',
			'signoff'      => '',
			'cta_label'    => 'Review and sign',
			'cta_url'      => '',
			'has_cta'      => false,
			'placeholders' => '{client_name}, {studio_name}',
		],
		// Daily sweep (rule 240): before a medical certificate expires and
		// just after. The sentence naming the document and date stays in the
		// template; this entry edits the framing around it.
		'document_expiry_reminder' => [
			'label'        => 'Medical Certificate Reminder',
			'subject'      => 'Your medical certificate expires soon',
			'heading'      => 'Time for a new certificate',
			'body'         => '',
			'extra_info'   => '',
			'signoff'      => '',
			'cta_label'    => '',
			'cta_url'      => '',
			'has_cta'      => false,
			'placeholders' => '{client_name}, {studio_name}',
		],

		// ── Automation senders (Phase 1.2) ─────────────────────────────────────
		'post_class_followup' => [
			'label'        => 'Post-Class Follow-Up',
			'subject'      => 'Thanks for joining {class_name}!',
			'heading'      => 'Thanks for coming!',
			'body'         => "Hi {client_name}, thanks for taking {class_name} today. We hope you enjoyed it — see you again soon.",
			'extra_info'   => '',
			'signoff'      => '',
			'cta_label'    => 'Browse upcoming {class_label_plural_lower}',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {class_name}, {session_date}, {session_time}, {instructor_name}, {studio_name}, {class_label_singular}, {class_label_plural}, {class_label_singular_lower}, {class_label_plural_lower}, {class_label_with_article}',
		],
		'first_class_followup' => [
			'label'        => 'First-Class Follow-Up',
			'subject'      => 'Welcome to {studio_name} — what comes next',
			'heading'      => 'Welcome to the community!',
			'body'         => "Hi {client_name}, congratulations on completing your first {class_label_singular_lower} with us! Here's how to keep the momentum going.",
			'extra_info'   => '',
			'signoff'      => '',
			'cta_label'    => 'See upcoming {class_label_plural_lower}',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {class_name}, {studio_name}, {class_label_singular}, {class_label_plural}, {class_label_singular_lower}, {class_label_plural_lower}, {class_label_with_article}',
		],
		'inactivity_winback' => [
			'label'        => 'Inactivity Win-Back',
			'subject'      => 'We miss you at {studio_name}',
			'heading'      => 'We miss you',
			'body'         => "Hi {client_name}, it's been a while — we'd love to see you back on the mat soon.",
			'extra_info'   => '',
			'signoff'      => '',
			'cta_label'    => 'Find your next {class_label_singular_lower}',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {studio_name}, {days_inactive}, {class_label_singular}, {class_label_plural}, {class_label_singular_lower}, {class_label_plural_lower}, {class_label_with_article}',
		],
		'package_expiring_soon' => [
			'label'        => 'Package Expiring Soon',
			'subject'      => 'Your {package_name} expires {expires_date}',
			'heading'      => 'Use it before it expires',
			'body'         => "Hi {client_name}, you still have {sessions_remaining} session(s) left on your {package_name} — and it expires {expires_date}. Book {class_label_with_article} before it's gone.",
			'extra_info'   => '',
			'signoff'      => '',
			'cta_label'    => 'Book {class_label_with_article}',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {member_name}, {package_name}, {sessions_remaining}, {sessions_remaining_total}, {expires_date}, {studio_name}, {class_label_singular}, {class_label_plural}, {class_label_singular_lower}, {class_label_plural_lower}, {class_label_with_article}',
		],
		'membership_renewal_reminder' => [
			'label'        => 'Membership Renewal Reminder',
			'subject'      => 'Your {package_name} renews {renews_date}',
			'heading'      => 'Heads-up: your membership renews soon',
			'body'         => "Hi {client_name}, just a heads up — your {package_name} will renew on {renews_date}.",
			'extra_info'   => '',
			'signoff'      => 'No action needed if you want to keep going. Reach out if you have any questions.',
			'cta_label'    => '',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {member_name}, {package_name}, {renews_date}, {studio_name}',
		],

		// ── Automation senders (Phase 1.3) ─────────────────────────────────────
		'package_completed' => [
			'label'        => 'Package Completed',
			'subject'      => 'You finished your {package_name} — what\'s next?',
			'heading'      => 'You did it!',
			'body'         => "Hi {client_name}, you finished your {package_name}! Ready to keep the practice going?",
			'extra_info'   => '',
			'signoff'      => '',
			'cta_label'    => 'Renew your package',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {member_name}, {package_name}, {sessions_used}, {studio_name}',
		],
		'session_changed' => [
			'label'        => 'Session Changed',
			'subject'      => 'Update: your {class_name} booking has changed',
			'heading'      => 'Your {class_label_singular_lower} has been updated',
			'body'         => "Hi {client_name}, {class_label_with_article} you're booked for has been updated. Here's what changed.",
			'extra_info'   => '',
			'signoff'      => 'Your spot is still saved. Reach out if the new details do not work for you.',
			'cta_label'    => '',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {class_name}, {old_when}, {new_when}, {old_location}, {new_location}, {old_instructor}, {new_instructor}, {studio_name}, {class_label_singular}, {class_label_plural}, {class_label_singular_lower}, {class_label_plural_lower}, {class_label_with_article}',
		],
		'substitute_assigned_client' => [
			'label'        => 'Substitute Assigned (Client)',
			'subject'      => 'Heads-up: {instructor_name} is covering your {class_name} {class_label_singular_lower}',
			'heading'      => 'A change behind the scenes',
			'body'         => "Hi {client_name}, quick heads-up — {instructor_name} will be covering for {original_instructor_name} in your upcoming {class_name} {class_label_singular_lower}.",
			'extra_info'   => '',
			'signoff'      => 'Your spot is still saved. See you in class.',
			'cta_label'    => '',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {class_name}, {session_when}, {instructor_name}, {original_instructor_name}, {studio_name}, {class_label_singular}, {class_label_plural}, {class_label_singular_lower}, {class_label_plural_lower}, {class_label_with_article}',
		],

		// ── Automation senders (Phase 1.4) ─────────────────────────────────────
		'pre_class_roster' => [
			'label'        => 'Pre-Class Roster (Instructor)',
			'subject'      => 'Roster for {class_name} on {session_when}',
			'heading'      => 'Your roster for today',
			'body'         => "Hi {instructor_name}, here's who's signed up for {class_name}.",
			'extra_info'   => '',
			'signoff'      => '★ marks first-time attendees — say hi.',
			'cta_label'    => '',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{instructor_name}, {class_name}, {session_when}, {location_name}, {count}, {capacity}, {studio_name}',
		],
		'class_full_alert' => [
			'label'        => 'Class Full Alert (Admin)',
			'subject'      => '[Alert] {percent_full}% full — {class_name}',
			'heading'      => 'A class is filling up fast',
			'body'         => "Heads-up — {class_name} on {session_when} has crossed {threshold}% capacity ({seats_taken}/{capacity}). Consider opening overflow or moving rooms.",
			'extra_info'   => '',
			'signoff'      => '',
			'cta_label'    => '',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{class_name}, {session_when}, {location_name}, {capacity}, {seats_taken}, {percent_full}, {threshold}, {studio_name}',
		],
		'class_under_enrolled_alert' => [
			'label'        => 'Low Sign-ups Alert (Instructor + Admin)',
			'subject'      => 'Low sign-ups: {class_name}, {session_date} ({booked} of {threshold} minimum)',
			'heading'      => 'Sign-ups are low',
			'body'         => "{class_name} on {session_when} has {booked} signed up so far. It needs at least {threshold} to run.",
			'extra_info'   => '',
			'signoff'      => 'A reminder to past students or a quick share can help. If it stays short, decide together whether to run, reschedule or cancel it.',
			'cta_label'    => 'See who’s signed up',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{class_name}, {session_when}, {session_date}, {location_name}, {instructor_name}, {booked}, {capacity}, {threshold}, {studio_name}',
		],

		// ── Automation senders (Phase 1.5) ─────────────────────────────────────
		'birthday_greeting' => [
			'label'        => 'Birthday Greeting',
			'subject'      => 'Happy birthday from all of us!',
			'heading'      => 'Happy birthday!',
			'body'         => "Hi {client_name} — happy birthday from everyone at {studio_name}!",
			'extra_info'   => '',
			'signoff'      => '',
			'cta_label'    => '',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {studio_name}, {birthday_month}',
		],
		'booking_anniversary' => [
			'label'        => 'Booking Anniversary',
			'subject'      => "It's been {years} year(s) — thank you for practicing with us",
			'heading'      => 'Cheers to you',
			'body'         => "Hi {client_name} — {years} year(s) ago today you walked in for your first {class_label_singular_lower} at {studio_name}.",
			'extra_info'   => '',
			'signoff'      => '',
			'cta_label'    => '',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {studio_name}, {years}, {class_label_singular}, {class_label_plural}, {class_label_singular_lower}, {class_label_plural_lower}, {class_label_with_article}',
		],
		'comeback_welcome' => [
			'label'        => 'Comeback Welcome',
			'subject'      => 'Welcome back!',
			'heading'      => 'Welcome back',
			'body'         => "Hi {client_name} — so glad to see you back after {days_away} days. We've got you on the schedule.",
			'extra_info'   => '',
			'signoff'      => '',
			'cta_label'    => '',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {studio_name}, {days_away}',
		],
		'first_class_in_type' => [
			'label'        => 'First Class in Type',
			'subject'      => 'Excited for your first {type_name} {class_label_singular_lower}!',
			'heading'      => 'Trying something new',
			'body'         => "Hi {client_name} — looking forward to having you in {class_name}. It's your first {type_name} {class_label_singular_lower} with us.",
			'extra_info'   => '',
			'signoff'      => '',
			'cta_label'    => '',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {class_name}, {type_name}, {studio_name}, {class_label_singular}, {class_label_plural}, {class_label_singular_lower}, {class_label_plural_lower}, {class_label_with_article}',
		],
		'milestone_class_count' => [
			'label'        => 'Class Count Milestone',
			'subject'      => "{milestone} {class_label_plural_lower} — that's something to celebrate!",
			'heading'      => '{milestone} {class_label_plural_lower} strong',
			'body'         => "Hi {client_name}, you just hit {milestone} attended {class_label_plural_lower} with us. Keep it up!",
			'extra_info'   => '',
			'signoff'      => '',
			'cta_label'    => '',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {milestone}, {studio_name}, {class_label_singular}, {class_label_plural}, {class_label_singular_lower}, {class_label_plural_lower}, {class_label_with_article}',
		],
		'no_show_followup' => [
			'label'        => 'No-Show Follow-Up',
			'subject'      => 'We missed you yesterday',
			'heading'      => 'We missed you',
			'body'         => "Hi {client_name}, we noticed you didn't make it to {class_name}. No worries at all — we hope everything is okay.",
			'extra_info'   => '',
			'signoff'      => '',
			'cta_label'    => 'Browse upcoming {class_label_plural_lower}',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {class_name}, {studio_name}, {class_label_singular}, {class_label_plural}, {class_label_singular_lower}, {class_label_plural_lower}, {class_label_with_article}',
		],
		'pre_class_prep' => [
			'label'        => 'Pre-Class Prep (Client)',
			'subject'      => 'Getting ready for {class_name}',
			'heading'      => 'See you soon!',
			'body'         => "Hi {client_name} — looking forward to seeing you at {class_name}. Just a quick reminder of the details.",
			'extra_info'   => '',
			'signoff'      => '',
			'cta_label'    => '',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {class_name}, {session_when}, {location_name}, {location_address}, {virtual_url}, {studio_name}',
		],
		'review_request' => [
			'label'        => 'Review Request',
			'subject'      => "Mind sharing how it's going at {studio_name}?",
			'heading'      => 'Got 30 seconds?',
			'body'         => "Hi {client_name} — we've loved having you in class. If you've got a moment, would you share a quick review?",
			'extra_info'   => '',
			'signoff'      => 'Thank you — it really does mean a lot.',
			'cta_label'    => 'Leave a review',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {studio_name}, {review_url}',
		],

		// ── Automation senders (Phase 1.6) ─────────────────────────────────────
		'waitlist_expiry_reminder' => [
			'label'        => 'Waitlist Expiry Reminder',
			'subject'      => '{class_name} is approaching — still waiting?',
			'heading'      => 'Still on the waitlist',
			'body'         => "Hi {client_name} — {class_name} on {session_when} is coming up and you're still on the waitlist. We'll let you know if a spot opens.",
			'extra_info'   => '',
			'signoff'      => '',
			'cta_label'    => 'Browse other sessions',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {class_name}, {session_when}, {position}, {studio_name}',
		],
		'new_class_announcement' => [
			'label'        => 'New Class Announcement',
			'subject'      => 'We just added a new {class_label_singular_lower}: {class_name}',
			'heading'      => 'Something new on the schedule',
			'body'         => "Hi {client_name} — we just added {class_name} to the schedule. Spots are filling up.",
			'extra_info'   => '',
			'signoff'      => '',
			'cta_label'    => 'See the {class_label_singular_lower}',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {class_name}, {class_url}, {class_summary}, {studio_name}, {class_label_singular}, {class_label_plural}, {class_label_singular_lower}, {class_label_plural_lower}, {class_label_with_article}',
		],

		// ── Grace window + sliding scale (pwyw spec §6/§7a) ────────────────────
		'membership_grace_ending' => [
			'label'        => 'Membership Grace Ending Soon',
			'subject'      => 'A quick heads-up about your {package_name} payment',
			'heading'      => 'Still time to sort this out',
			'body'         => "Hi {client_name}, your {package_name} payment still hasn't gone through — almost always a bank-side thing. Your booking access continues until {grace_date}; updating your card before then keeps everything seamless.",
			'extra_info'   => '',
			'signoff'      => "If anything's tricky right now, just reach out — we'll sort something out together.",
			'cta_label'    => 'Update payment method',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {member_name}, {package_name}, {grace_date}, {studio_name}',
		],
		'membership_grace_expired' => [
			'label'        => 'Membership Grace Expired',
			'subject'      => 'Your {package_name} booking access is paused',
			'heading'      => 'Let\'s get you back in',
			'body'         => "Hi {client_name}, we couldn't collect your {package_name} payment, so your booking access is paused for now. The moment the payment goes through, everything comes straight back — no re-enrolling, nothing lost.",
			'extra_info'   => '',
			'signoff'      => "If money is the tricky part, talk to us — there's always an arrangement to be made.",
			'cta_label'    => 'Update payment method',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {member_name}, {package_name}, {studio_name}',
		],
		'membership_tuition_ready' => [
			'label'        => 'Membership Payment Due Soon',
			'subject'      => '{member_name} — {month} membership, {amount_due} due {due_date}',
			'heading'      => '{month} is ready to pay',
			'body'         => 'Hi {client_name}, {whose} {month} membership is {amount_due}, due on {due_date}. You can pay it now from your account — it only takes a minute, and there will be nothing to do on the day.',
			'extra_info'   => '',
			'signoff'      => 'Paying another way, or already sorted it with us? Just reply and let us know.',
			'cta_label'    => 'Pay {month} now',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {member_name}, {whose}, {month}, {amount_due}, {due_date}, {pay_url}, {studio_name}',
		],
		'membership_invoice_due_soon' => [
			'label'        => 'Membership Payment Reminder',
			'subject'      => 'Reminder: {member_name} — {month} membership due {due_date}',
			'heading'      => 'Due {due_date}',
			'body'         => 'Hi {client_name}, a quick reminder that {whose} {month} membership ({amount_due}) is due on {due_date}. If you pay now from your account, there is nothing more to do.',
			'extra_info'   => '',
			'signoff'      => 'Already paid, or paying another way? Just reply and let us know.',
			'cta_label'    => 'Pay {month} now',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {member_name}, {whose}, {month}, {amount_due}, {due_date}, {pay_url}, {portal_url}, {studio_name}',
		],
		'membership_late_fee_warning' => [
			'label'        => 'Late Fee Warning',
			'subject'      => 'Pay today to avoid a late fee — {member_name}, {month}',
			'heading'      => 'Pay today to avoid a late fee',
			'body'         => "Hi {client_name}, {whose} {month} membership ({amount_due}) was due on {due_date} and is still unpaid. A {late_fee_amount} late fee will be added on {next_fee_date} — pay before then and it won't be.",
			'extra_info'   => '',
			'signoff'      => 'Already paid, or made an arrangement with us? Just reply and let us know.',
			'cta_label'    => 'Pay now',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {member_name}, {whose}, {month}, {amount_due}, {due_date}, {late_fee_amount}, {next_fee_date}, {pay_url}, {portal_url}, {studio_name}',
		],
		'membership_late_fee_applied' => [
			'label'        => 'Late Fee Added',
			'subject'      => 'A late fee was added — {member_name}, {month}',
			'heading'      => 'A late fee was added',
			'body'         => 'Hi {client_name}, {whose} {month} membership, due on {due_date}, is still unpaid, so a {late_fee_amount} late fee has been added. Late fees so far: {fees_total}.',
			'extra_info'   => '',
			'signoff'      => 'Already paid, or made an arrangement with us? Just reply and let us know.',
			'cta_label'    => 'Pay now',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {member_name}, {whose}, {month}, {amount_due}, {due_date}, {late_fee_amount}, {next_fee_date}, {fees_total}, {pay_url}, {portal_url}, {studio_name}',
		],
		'membership_rate_check_in' => [
			'label'        => 'Sliding-Scale Rate Check-In',
			'subject'      => 'A gentle check-in about your {package_name} rate',
			'heading'      => 'How does your rate feel these days?',
			'body'         => "Hi {client_name}, every few months we check in about your {package_name} rate — currently {current_rate}, within a range of {band}. If your situation has shifted either way, you can change it yourself any time. If it still fits, do nothing: your rate simply continues.",
			'extra_info'   => '',
			'signoff'      => "We'll never ask you to explain your number.",
			'cta_label'    => 'Review your rate',
			'cta_url'      => '',
			'has_cta'      => true,
			'placeholders' => '{client_name}, {member_name}, {package_name}, {current_rate}, {band}, {note}, {studio_name}',
		],
	];

	/**
	 * Font family options — web-safe stacks only.
	 */
	private const FONT_FAMILIES = [
		'Georgia, "Times New Roman", serif'                  => 'Georgia (Serif)',
		'"Palatino Linotype", Palatino, serif'               => 'Palatino (Serif)',
		'Arial, Helvetica, sans-serif'                       => 'Arial (Sans-Serif)',
		'"Trebuchet MS", Helvetica, sans-serif'              => 'Trebuchet (Sans-Serif)',
		'Verdana, Geneva, sans-serif'                        => 'Verdana (Sans-Serif)',
		'"Courier New", Courier, monospace'                  => 'Courier New (Monospace)',
		// 1.171.0 — the seven Pulse added when studios asked for more. Kept
		// identical, stack for stack, so a font chosen in either plugin is
		// accepted by both (this sanitiser blanks a stack it does not know).
		'"Times New Roman", Times, serif'                    => 'Times New Roman (Serif)',
		'Garamond, "Times New Roman", serif'                 => 'Garamond (Serif)',
		'"Book Antiqua", Palatino, serif'                    => 'Book Antiqua (Serif)',
		'Helvetica, Arial, sans-serif'                       => 'Helvetica (Sans-Serif)',
		'Tahoma, Geneva, sans-serif'                         => 'Tahoma (Sans-Serif)',
		'"Century Gothic", "Apple Gothic", sans-serif'       => 'Century Gothic (Sans-Serif)',
		'"Lucida Sans Unicode", "Lucida Grande", sans-serif' => 'Lucida (Sans-Serif)',
	];

	/**
	 * Preview template selector options.
	 */
	private const PREVIEW_OPTIONS = [
		'booking_confirmed'   => 'Booking Confirmed',
		'booking_cancelled'   => 'Booking Cancelled',
		'booking_reminder'    => 'Booking Reminder',
		'enrollment_confirmed' => 'Course Enrollment Confirmed',
		'enrollment_cancelled' => 'Course Enrollment Cancelled',
		'instructor_booking'  => 'Instructor Booking Notification',
		'instructor_enrollment' => 'Instructor Course Enrollment Notification',
		'session_cancelled'   => 'Session Cancelled',
		'instructor_session_cancelled' => 'Instructor — Session Cancelled',
		'waitlist_session_cancelled'   => 'Waitlist — Session Cancelled',
		'closure_notice'               => 'Studio Closure — Clients',
		'closure_notice_waitlist'      => 'Studio Closure — Waitlist',
		'closure_notice_instructor'    => 'Studio Closure — Instructors',
		'closure_reminder'             => 'Studio Closure — Day-Before Reminder',
		'closure_summary'              => 'Studio Closure — Staff Summary',
		'closure_reopened'             => 'Closure — Back On (Clients)',
		'closure_reopened_instructor'  => 'Closure — Back On (Instructors)',
		'waitlist_joined'     => 'Waitlist — Joined',
		'waitlist_notified'   => 'Waitlist — Spot Available',
		'substitute_assigned' => 'Substitute Assigned',
		'substitute_cleared'  => 'Substitute Cleared',
	];

	/**
	 * Default values for all email.* style keys.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_defaults(): array {
		// The canonical email style bag now lives in gather-grove-core
		// (GatherGrove\Core\Email\Styles::DEFAULTS) so every GG plugin's email
		// chrome matches — the .io brand palette in flat hex (rule 54: email
		// clients can't resolve CSS vars), Verdana for screen legibility.
		// DEFAULTS only — studios that customised their email styles keep their
		// saved values via get_styles().
		return Styles::DEFAULTS;
	}

	/**
	 * The footer line shown when a studio set no custom `footer_text` — Booking's
	 * own copy, passed to the core {@see \GatherGrove\Core\Email\Layout::render()}
	 * wrapper (which renders it when `footer_text` is empty, else falls back to a
	 * neutral core default). Kept here so the Booking text + text domain stay
	 * Booking-side.
	 */
	public static function footer_fallback( string $studio_name ): string {
		return sprintf(
			/* translators: %s: studio name */
			__( 'You are receiving this email because you have a booking with %s.', 'gather-grove-booking' ),
			$studio_name
		);
	}

	/**
	 * The footer line for mail to the studio's OWN people (instructors, front
	 * desk, admin) — "you have a booking with…" is wrong for them (rule 180).
	 * A studio's own `footer_text` still wins, as for every email.
	 */
	public static function staff_footer_fallback( string $studio_name ): string {
		return sprintf(
			/* translators: %s: studio name */
			__( 'This is a staff notice from %s.', 'gather-grove-booking' ),
			$studio_name
		);
	}

	/**
	 * Returns the editable-template metadata (label, default subject, default
	 * body, placeholder list) for use outside the class — e.g. the Templates
	 * sub-tab on the Settings page renders the accordion directly from this.
	 *
	 * @return array<string, array{label:string, subject:string, body:string, placeholders:string}>
	 */
	public static function get_template_keys(): array {
		// Before `init` __() would load the text domain too early (a notice
		// since WP 6.7): the English constant is the answer then.
		if ( ! function_exists( 'did_action' ) || ! function_exists( '__' ) || ( ! did_action( 'init' ) && ! ( function_exists( 'doing_action' ) && doing_action( 'init' ) ) ) ) {
			return self::TEMPLATE_KEYS;
		}
		return array_replace_recursive( self::TEMPLATE_KEYS, self::translated_defaults() );
	}

	/**
	 * The default wording of every template in the SITE LANGUAGE (1.253.0):
	 * TEMPLATE_KEYS is a constant, so its English text cannot go through
	 * __(); this mirrors each non-empty default field as an explicit __() call
	 * (so the POT carries it) and {@see get_template_keys()} lays it over the
	 * constant. Only DEFAULTS translate — a studio's saved subject / body /
	 * button text lives in the `gather_grove_email` option and is never
	 * touched. Keep in step with TEMPLATE_KEYS (EmailTemplateDefaultsI18nTest).
	 *
	 * @return array<string, array<string, string>>
	 */
	private static function translated_defaults(): array {
		// phpcs:disable WordPress.WP.I18n.MissingTranslatorsComment
		// class_full_alert's subject + body stay English: "{percent_full}% full"
		// and "{threshold}% capacity" read as printf directives ("% f", "% c")
		// to make-pot, so a translation could never pass msgfmt's format check.
		return [
			'booking_confirmed' => [
				'label' => __( 'Booking Confirmed', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Your booking is confirmed — {class_name}', 'gather-grove-booking' ),
				'heading' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'You\'re booked, {client_name}!', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Your spot is confirmed. We look forward to seeing you at {class_label_singular_lower}.', 'gather-grove-booking' ),
				'cta_label' => __( 'Add to Google Calendar', 'gather-grove-booking' ),
			],
			'appointment_confirmed' => [
				'label' => __( 'Appointment Confirmed', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Your appointment is confirmed — {service_name}', 'gather-grove-booking' ),
				'heading' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'You\'re booked, {client_name}!', 'gather-grove-booking' ),
				'body' => __( 'Your appointment is confirmed. We look forward to seeing you.', 'gather-grove-booking' ),
				'cta_label' => __( 'Add to Google Calendar', 'gather-grove-booking' ),
			],
			'appointment_rescheduled' => [
				'label' => __( 'Appointment Rescheduled', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Your appointment has moved — {service_name}', 'gather-grove-booking' ),
				'heading' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Your new time, {client_name}', 'gather-grove-booking' ),
				'body' => __( 'Your appointment has moved. Here are the new details.', 'gather-grove-booking' ),
				'cta_label' => __( 'Add to Google Calendar', 'gather-grove-booking' ),
			],
			'enrollment_confirmed' => [
				'label' => __( 'Course Enrollment Confirmed', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'You\'re enrolled — {class_name}', 'gather-grove-booking' ),
				'heading' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'You\'re enrolled, {client_name}!', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Your place in the course is confirmed. All {session_count} dates are listed below.', 'gather-grove-booking' ),
				'cta_label' => __( 'Add all dates to your calendar', 'gather-grove-booking' ),
			],
			'enrollment_cancelled' => [
				'label' => __( 'Course Enrollment Cancelled', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Your enrollment has been cancelled — {class_name}', 'gather-grove-booking' ),
				'heading' => __( 'Your enrollment has been cancelled', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Your place in {class_name} has been cancelled. The {session_count} remaining dates below have been released.', 'gather-grove-booking' ),
				'cta_label' => __( 'Browse our schedule', 'gather-grove-booking' ),
			],
			'booking_cancelled' => [
				'label' => __( 'Booking Cancelled', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Your booking has been cancelled — {class_name}', 'gather-grove-booking' ),
				'heading' => __( 'Your booking has been cancelled', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Your booking for {class_name} on {session_date} has been cancelled.', 'gather-grove-booking' ),
				'cta_label' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Book another {class_label_singular_lower}', 'gather-grove-booking' ),
			],
			'booking_reminder' => [
				'label' => __( 'Booking Reminder', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Reminder: {class_name} at {session_time}', 'gather-grove-booking' ),
				'heading' => __( 'See you soon!', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'This is a friendly reminder about your upcoming {class_label_singular_lower}.', 'gather-grove-booking' ),
				'extra_info' => __( 'Arrive a few minutes early, bring water, and wear comfortable clothing. We\'re excited to see you!', 'gather-grove-booking' ),
				'cta_label' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Join the {class_label_singular_lower} online', 'gather-grove-booking' ),
			],
			'session_cancelled' => [
				'label' => __( 'Session Cancelled', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( '{class_label_singular} cancelled — {class_name} on {session_date}', 'gather-grove-booking' ),
				'heading' => __( 'A class on your schedule was cancelled', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'We\'re sorry to inform you that your upcoming {class_label_singular_lower} has been cancelled.', 'gather-grove-booking' ),
				'signoff' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'We hope to see you at another {class_label_singular_lower} soon. Thank you for your understanding.', 'gather-grove-booking' ),
				'cta_label' => __( 'View our schedule', 'gather-grove-booking' ),
			],
			'instructor_session_cancelled' => [
				'label' => __( 'Instructor — Session Cancelled', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Cancelled: {class_name} on {session_date}', 'gather-grove-booking' ),
				'heading' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Hi {instructor_name},', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'The {class_label_singular_lower} below has been cancelled. Booked clients have been told, and whatever they paid has been returned.', 'gather-grove-booking' ),
				'cta_label' => __( 'View your schedule', 'gather-grove-booking' ),
			],
			'waitlist_session_cancelled' => [
				'label' => __( 'Waitlist — Session Cancelled', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( '{class_name} on {session_date} has been cancelled', 'gather-grove-booking' ),
				'heading' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'A {class_label_singular_lower} you were waiting for was cancelled', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'You were on the waitlist for the {class_label_singular_lower} below. It has been cancelled, so your place on the waitlist is closed — there\'s nothing you need to do.', 'gather-grove-booking' ),
				'cta_label' => __( 'Browse our schedule', 'gather-grove-booking' ),
			],
			'closure_notice' => [
				'label' => __( 'Studio Closure — Clients', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Studio closed {closure_dates} — {closure_title}', 'gather-grove-booking' ),
				'heading' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Hi {client_name},', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'The studio is closed {closure_dates}, so the bookings below will not go ahead. Here is what happens to each one — there is nothing you need to do.', 'gather-grove-booking' ),
				'cta_label' => __( 'View your bookings', 'gather-grove-booking' ),
			],
			'closure_notice_waitlist' => [
				'label' => __( 'Studio Closure — Waitlist', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Studio closed {closure_dates} — {closure_title}', 'gather-grove-booking' ),
				'heading' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Hi {client_name},', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'You were on the waitlist for the {class_label_plural_lower} below. The studio is closed {closure_dates}, so they will not run and your waitlist places are closed. There is nothing you need to do.', 'gather-grove-booking' ),
				'cta_label' => __( 'View your bookings', 'gather-grove-booking' ),
			],
			'closure_notice_instructor' => [
				'label' => __( 'Studio Closure — Instructors', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Studio closed {closure_dates} — your {class_label_plural_lower} are cancelled', 'gather-grove-booking' ),
				'heading' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Hi {instructor_name},', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'The studio is closed {closure_dates}. The {class_label_plural_lower} below are cancelled. Booked clients have been told, and whatever they paid has been returned.', 'gather-grove-booking' ),
				'cta_label' => __( 'View your schedule', 'gather-grove-booking' ),
			],
			'closure_reminder' => [
				'label' => __( 'Studio Closure — Day-Before Reminder', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'No {class_label_singular_lower} tomorrow — studio closed: {closure_title}', 'gather-grove-booking' ),
				'heading' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Hi {client_name},', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'A reminder that the studio is closed tomorrow ({closure_title}), so there is no {class_label_singular_lower} for you. Your booking has already been taken care of — there is nothing you need to do.', 'gather-grove-booking' ),
				'cta_label' => __( 'View your bookings', 'gather-grove-booking' ),
			],
			'closure_summary' => [
				'label' => __( 'Studio Closure — Staff Summary', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Closure done: {closure_title} ({closure_dates})', 'gather-grove-booking' ),
				'heading' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( '{closure_title}', 'gather-grove-booking' ),
				'body' => __( 'The studio closure has finished running. Everyone affected has been emailed once, and the money below has been returned.', 'gather-grove-booking' ),
				'cta_label' => __( 'View the closure', 'gather-grove-booking' ),
			],
			'closure_reopened' => [
				'label' => __( 'Closure — Back On (Clients)', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Good news: your {class_label_singular_lower} is back on', 'gather-grove-booking' ),
				'heading' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Hi {client_name},', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Good news — the {class_label_plural_lower} below were cancelled ({closure_title}), but they are going ahead after all. Here is where you stand for each one.', 'gather-grove-booking' ),
				'cta_label' => __( 'Book again', 'gather-grove-booking' ),
			],
			'closure_reopened_instructor' => [
				'label' => __( 'Closure — Back On (Instructors)', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Good news: your {class_label_singular_lower} is back on', 'gather-grove-booking' ),
				'heading' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Hi {instructor_name},', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Good news — the {class_label_plural_lower} below were cancelled ({closure_title}), but they are going ahead after all, so they are back on your schedule. Clients can book again now. If you had asked for a sub, that request was withdrawn — ask again if you still need one.', 'gather-grove-booking' ),
				'cta_label' => __( 'View your schedule', 'gather-grove-booking' ),
			],
			'waitlist_joined' => [
				'label' => __( 'Waitlist — Joined', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'You\'re on the waitlist for {class_name}', 'gather-grove-booking' ),
				'heading' => __( 'You\'re on the waitlist', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'This {class_label_singular_lower} is currently full but we have you on the waitlist for {class_name} on {session_date}. We\'ll let you know if a spot opens.', 'gather-grove-booking' ),
				'extra_info' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'If a seat opens, you\'ll receive an email with a link to claim it. You\'ll have {accept_window_hours} hours to respond before the spot is offered to the next person on the waitlist.', 'gather-grove-booking' ),
				'cta_label' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Browse Other {class_label_plural}', 'gather-grove-booking' ),
			],
			'waitlist_notified' => [
				'label' => __( 'Waitlist — Spot Available', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'A spot opened up — {class_name}', 'gather-grove-booking' ),
				'heading' => __( 'Good news — a spot opened up!', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Good news — a spot has opened in {class_name} on {session_date}. Book now before it fills up.', 'gather-grove-booking' ),
				'signoff' => __( 'This spot cannot be held without completing the booking.', 'gather-grove-booking' ),
				'cta_label' => __( 'Claim Your Spot', 'gather-grove-booking' ),
			],
			'instructor_booking' => [
				'label' => __( 'Instructor Booking Notification', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'New booking: {class_name} on {session_date}', 'gather-grove-booking' ),
				'heading' => __( 'A new booking just came in', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'You have a new booking for one of your {class_label_plural_lower}.', 'gather-grove-booking' ),
				'cta_label' => __( 'View Attendance List', 'gather-grove-booking' ),
			],
			'instructor_enrollment' => [
				'label' => __( 'Instructor Course Enrollment Notification', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'New enrollment: {client_name} joined {class_name}', 'gather-grove-booking' ),
				'heading' => __( 'A new enrollment just came in', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( '{client_name} has enrolled in {class_name}, and is now on your roster for all {session_count} sessions below.', 'gather-grove-booking' ),
				'cta_label' => __( 'View Course Roster', 'gather-grove-booking' ),
			],
			'substitute_assigned' => [
				'label' => __( 'Substitute Assigned', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'You\'re covering {class_name} on {session_date}', 'gather-grove-booking' ),
				'heading' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'You\'re covering {class_label_with_article}', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'You have been assigned to cover {class_label_with_article}.', 'gather-grove-booking' ),
				'cta_label' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'View {class_label_singular} Roster', 'gather-grove-booking' ),
			],
			'substitute_cleared' => [
				'label' => __( 'Substitute Cleared', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'You\'re back on the roster for {class_name}', 'gather-grove-booking' ),
				'heading' => __( 'You\'re back on the roster', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'You\'re back on the roster for the following {class_label_singular_lower}.', 'gather-grove-booking' ),
				'cta_label' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'View {class_label_singular} Roster', 'gather-grove-booking' ),
			],
			'invoice' => [
				'label' => __( 'Invoice', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Invoice {invoice_number} from {studio_name}', 'gather-grove-booking' ),
				'heading' => __( 'You have a new invoice', 'gather-grove-booking' ),
				'body' => __( 'You have a new invoice. Please review the details below and click the button to complete your payment.', 'gather-grove-booking' ),
				'signoff' => __( 'Thank you.', 'gather-grove-booking' ),
				'cta_label' => __( 'Pay Now', 'gather-grove-booking' ),
			],
			'email_verification' => [
				'label' => __( 'Email Verification', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Confirm your email — {studio_name}', 'gather-grove-booking' ),
				'heading' => __( 'One quick step', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Hi {client_name} — thanks for signing up at {studio_name}. Please confirm your email address by clicking the button below.', 'gather-grove-booking' ),
				'cta_label' => __( 'Verify Email', 'gather-grove-booking' ),
			],
			'household_invite' => [
				'label' => __( 'Household Invitation', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( '{payer_name} invited you to their household', 'gather-grove-booking' ),
				'heading' => __( 'You\'ve been invited to a household', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Hi {invited_name} — {payer_name} would like to add you to their household at {studio_name}. To accept, sign in (or create an account) using this email address.', 'gather-grove-booking' ),
				'cta_label' => __( 'Accept invitation', 'gather-grove-booking' ),
			],
			'guest_account_welcome' => [
				'label' => __( 'Guest Account Welcome', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Welcome to {studio_name} — your account is ready', 'gather-grove-booking' ),
				'heading' => __( 'Your account is ready', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Hi {client_name} — thanks for signing up with {studio_name}! We\'ve set up a free account for you so you can manage your bookings and packages, see your booking history, and book again with one click next time.', 'gather-grove-booking' ),
				'cta_label' => __( 'Set Your Password', 'gather-grove-booking' ),
			],
			'waiver_reminder' => [
				'label' => __( 'Waiver Reminder', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'We still need your signed waiver for {studio_name}', 'gather-grove-booking' ),
				'heading' => __( 'A quick signature, please', 'gather-grove-booking' ),
				'cta_label' => __( 'Review and sign', 'gather-grove-booking' ),
			],
			'document_expiry_reminder' => [
				'label' => __( 'Medical Certificate Reminder', 'gather-grove-booking' ),
				'subject' => __( 'Your medical certificate expires soon', 'gather-grove-booking' ),
				'heading' => __( 'Time for a new certificate', 'gather-grove-booking' ),
			],
			'post_class_followup' => [
				'label' => __( 'Post-Class Follow-Up', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Thanks for joining {class_name}!', 'gather-grove-booking' ),
				'heading' => __( 'Thanks for coming!', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Hi {client_name}, thanks for taking {class_name} today. We hope you enjoyed it — see you again soon.', 'gather-grove-booking' ),
				'cta_label' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Browse upcoming {class_label_plural_lower}', 'gather-grove-booking' ),
			],
			'first_class_followup' => [
				'label' => __( 'First-Class Follow-Up', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Welcome to {studio_name} — what comes next', 'gather-grove-booking' ),
				'heading' => __( 'Welcome to the community!', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Hi {client_name}, congratulations on completing your first {class_label_singular_lower} with us! Here\'s how to keep the momentum going.', 'gather-grove-booking' ),
				'cta_label' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'See upcoming {class_label_plural_lower}', 'gather-grove-booking' ),
			],
			'inactivity_winback' => [
				'label' => __( 'Inactivity Win-Back', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'We miss you at {studio_name}', 'gather-grove-booking' ),
				'heading' => __( 'We miss you', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Hi {client_name}, it\'s been a while — we\'d love to see you back on the mat soon.', 'gather-grove-booking' ),
				'cta_label' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Find your next {class_label_singular_lower}', 'gather-grove-booking' ),
			],
			'package_expiring_soon' => [
				'label' => __( 'Package Expiring Soon', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Your {package_name} expires {expires_date}', 'gather-grove-booking' ),
				'heading' => __( 'Use it before it expires', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Hi {client_name}, you still have {sessions_remaining} session(s) left on your {package_name} — and it expires {expires_date}. Book {class_label_with_article} before it\'s gone.', 'gather-grove-booking' ),
				'cta_label' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Book {class_label_with_article}', 'gather-grove-booking' ),
			],
			'membership_renewal_reminder' => [
				'label' => __( 'Membership Renewal Reminder', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Your {package_name} renews {renews_date}', 'gather-grove-booking' ),
				'heading' => __( 'Heads-up: your membership renews soon', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Hi {client_name}, just a heads up — your {package_name} will renew on {renews_date}.', 'gather-grove-booking' ),
				'signoff' => __( 'No action needed if you want to keep going. Reach out if you have any questions.', 'gather-grove-booking' ),
			],
			'package_completed' => [
				'label' => __( 'Package Completed', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'You finished your {package_name} — what\'s next?', 'gather-grove-booking' ),
				'heading' => __( 'You did it!', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Hi {client_name}, you finished your {package_name}! Ready to keep the practice going?', 'gather-grove-booking' ),
				'cta_label' => __( 'Renew your package', 'gather-grove-booking' ),
			],
			'session_changed' => [
				'label' => __( 'Session Changed', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Update: your {class_name} booking has changed', 'gather-grove-booking' ),
				'heading' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Your {class_label_singular_lower} has been updated', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Hi {client_name}, {class_label_with_article} you\'re booked for has been updated. Here\'s what changed.', 'gather-grove-booking' ),
				'signoff' => __( 'Your spot is still saved. Reach out if the new details do not work for you.', 'gather-grove-booking' ),
			],
			'substitute_assigned_client' => [
				'label' => __( 'Substitute Assigned (Client)', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Heads-up: {instructor_name} is covering your {class_name} {class_label_singular_lower}', 'gather-grove-booking' ),
				'heading' => __( 'A change behind the scenes', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Hi {client_name}, quick heads-up — {instructor_name} will be covering for {original_instructor_name} in your upcoming {class_name} {class_label_singular_lower}.', 'gather-grove-booking' ),
				'signoff' => __( 'Your spot is still saved. See you in class.', 'gather-grove-booking' ),
			],
			'pre_class_roster' => [
				'label' => __( 'Pre-Class Roster (Instructor)', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Roster for {class_name} on {session_when}', 'gather-grove-booking' ),
				'heading' => __( 'Your roster for today', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Hi {instructor_name}, here\'s who\'s signed up for {class_name}.', 'gather-grove-booking' ),
				'signoff' => __( '★ marks first-time attendees — say hi.', 'gather-grove-booking' ),
			],
			'class_full_alert' => [
				'label' => __( 'Class Full Alert (Admin)', 'gather-grove-booking' ),
				'heading' => __( 'A class is filling up fast', 'gather-grove-booking' ),
			],
			'class_under_enrolled_alert' => [
				'label' => __( 'Low Sign-ups Alert (Instructor + Admin)', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Low sign-ups: {class_name}, {session_date} ({booked} of {threshold} minimum)', 'gather-grove-booking' ),
				'heading' => __( 'Sign-ups are low', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( '{class_name} on {session_when} has {booked} signed up so far. It needs at least {threshold} to run.', 'gather-grove-booking' ),
				'signoff' => __( 'A reminder to past students or a quick share can help. If it stays short, decide together whether to run, reschedule or cancel it.', 'gather-grove-booking' ),
				'cta_label' => __( 'See who’s signed up', 'gather-grove-booking' ),
			],
			'birthday_greeting' => [
				'label' => __( 'Birthday Greeting', 'gather-grove-booking' ),
				'subject' => __( 'Happy birthday from all of us!', 'gather-grove-booking' ),
				'heading' => __( 'Happy birthday!', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Hi {client_name} — happy birthday from everyone at {studio_name}!', 'gather-grove-booking' ),
			],
			'booking_anniversary' => [
				'label' => __( 'Booking Anniversary', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'It\'s been {years} year(s) — thank you for practicing with us', 'gather-grove-booking' ),
				'heading' => __( 'Cheers to you', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Hi {client_name} — {years} year(s) ago today you walked in for your first {class_label_singular_lower} at {studio_name}.', 'gather-grove-booking' ),
			],
			'comeback_welcome' => [
				'label' => __( 'Comeback Welcome', 'gather-grove-booking' ),
				'subject' => __( 'Welcome back!', 'gather-grove-booking' ),
				'heading' => __( 'Welcome back', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Hi {client_name} — so glad to see you back after {days_away} days. We\'ve got you on the schedule.', 'gather-grove-booking' ),
			],
			'first_class_in_type' => [
				'label' => __( 'First Class in Type', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Excited for your first {type_name} {class_label_singular_lower}!', 'gather-grove-booking' ),
				'heading' => __( 'Trying something new', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Hi {client_name} — looking forward to having you in {class_name}. It\'s your first {type_name} {class_label_singular_lower} with us.', 'gather-grove-booking' ),
			],
			'milestone_class_count' => [
				'label' => __( 'Class Count Milestone', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( '{milestone} {class_label_plural_lower} — that\'s something to celebrate!', 'gather-grove-booking' ),
				'heading' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( '{milestone} {class_label_plural_lower} strong', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Hi {client_name}, you just hit {milestone} attended {class_label_plural_lower} with us. Keep it up!', 'gather-grove-booking' ),
			],
			'no_show_followup' => [
				'label' => __( 'No-Show Follow-Up', 'gather-grove-booking' ),
				'subject' => __( 'We missed you yesterday', 'gather-grove-booking' ),
				'heading' => __( 'We missed you', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Hi {client_name}, we noticed you didn\'t make it to {class_name}. No worries at all — we hope everything is okay.', 'gather-grove-booking' ),
				'cta_label' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Browse upcoming {class_label_plural_lower}', 'gather-grove-booking' ),
			],
			'pre_class_prep' => [
				'label' => __( 'Pre-Class Prep (Client)', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Getting ready for {class_name}', 'gather-grove-booking' ),
				'heading' => __( 'See you soon!', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Hi {client_name} — looking forward to seeing you at {class_name}. Just a quick reminder of the details.', 'gather-grove-booking' ),
			],
			'review_request' => [
				'label' => __( 'Review Request', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Mind sharing how it\'s going at {studio_name}?', 'gather-grove-booking' ),
				'heading' => __( 'Got 30 seconds?', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Hi {client_name} — we\'ve loved having you in class. If you\'ve got a moment, would you share a quick review?', 'gather-grove-booking' ),
				'signoff' => __( 'Thank you — it really does mean a lot.', 'gather-grove-booking' ),
				'cta_label' => __( 'Leave a review', 'gather-grove-booking' ),
			],
			'waitlist_expiry_reminder' => [
				'label' => __( 'Waitlist Expiry Reminder', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( '{class_name} is approaching — still waiting?', 'gather-grove-booking' ),
				'heading' => __( 'Still on the waitlist', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Hi {client_name} — {class_name} on {session_when} is coming up and you\'re still on the waitlist. We\'ll let you know if a spot opens.', 'gather-grove-booking' ),
				'cta_label' => __( 'Browse other sessions', 'gather-grove-booking' ),
			],
			'new_class_announcement' => [
				'label' => __( 'New Class Announcement', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'We just added a new {class_label_singular_lower}: {class_name}', 'gather-grove-booking' ),
				'heading' => __( 'Something new on the schedule', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Hi {client_name} — we just added {class_name} to the schedule. Spots are filling up.', 'gather-grove-booking' ),
				'cta_label' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'See the {class_label_singular_lower}', 'gather-grove-booking' ),
			],
			'membership_grace_ending' => [
				'label' => __( 'Membership Grace Ending Soon', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'A quick heads-up about your {package_name} payment', 'gather-grove-booking' ),
				'heading' => __( 'Still time to sort this out', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Hi {client_name}, your {package_name} payment still hasn\'t gone through — almost always a bank-side thing. Your booking access continues until {grace_date}; updating your card before then keeps everything seamless.', 'gather-grove-booking' ),
				'signoff' => __( 'If anything\'s tricky right now, just reach out — we\'ll sort something out together.', 'gather-grove-booking' ),
				'cta_label' => __( 'Update payment method', 'gather-grove-booking' ),
			],
			'membership_grace_expired' => [
				'label' => __( 'Membership Grace Expired', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Your {package_name} booking access is paused', 'gather-grove-booking' ),
				'heading' => __( 'Let\'s get you back in', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Hi {client_name}, we couldn\'t collect your {package_name} payment, so your booking access is paused for now. The moment the payment goes through, everything comes straight back — no re-enrolling, nothing lost.', 'gather-grove-booking' ),
				'signoff' => __( 'If money is the tricky part, talk to us — there\'s always an arrangement to be made.', 'gather-grove-booking' ),
				'cta_label' => __( 'Update payment method', 'gather-grove-booking' ),
			],
			'membership_tuition_ready' => [
				'label' => __( 'Membership Payment Due Soon', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( '{member_name} — {month} membership, {amount_due} due {due_date}', 'gather-grove-booking' ),
				'heading' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( '{month} is ready to pay', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Hi {client_name}, {whose} {month} membership is {amount_due}, due on {due_date}. You can pay it now from your account — it only takes a minute, and there will be nothing to do on the day.', 'gather-grove-booking' ),
				'signoff' => __( 'Paying another way, or already sorted it with us? Just reply and let us know.', 'gather-grove-booking' ),
				'cta_label' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Pay {month} now', 'gather-grove-booking' ),
			],
			'membership_invoice_due_soon' => [
				'label' => __( 'Membership Payment Reminder', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Reminder: {member_name} — {month} membership due {due_date}', 'gather-grove-booking' ),
				'heading' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Due {due_date}', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Hi {client_name}, a quick reminder that {whose} {month} membership ({amount_due}) is due on {due_date}. If you pay now from your account, there is nothing more to do.', 'gather-grove-booking' ),
				'signoff' => __( 'Already paid, or paying another way? Just reply and let us know.', 'gather-grove-booking' ),
				'cta_label' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Pay {month} now', 'gather-grove-booking' ),
			],
			'membership_late_fee_warning' => [
				'label' => __( 'Late Fee Warning', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Pay today to avoid a late fee — {member_name}, {month}', 'gather-grove-booking' ),
				'heading' => __( 'Pay today to avoid a late fee', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Hi {client_name}, {whose} {month} membership ({amount_due}) was due on {due_date} and is still unpaid. A {late_fee_amount} late fee will be added on {next_fee_date} — pay before then and it won\'t be.', 'gather-grove-booking' ),
				'signoff' => __( 'Already paid, or made an arrangement with us? Just reply and let us know.', 'gather-grove-booking' ),
				'cta_label' => __( 'Pay now', 'gather-grove-booking' ),
			],
			'membership_late_fee_applied' => [
				'label' => __( 'Late Fee Added', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'A late fee was added — {member_name}, {month}', 'gather-grove-booking' ),
				'heading' => __( 'A late fee was added', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Hi {client_name}, {whose} {month} membership, due on {due_date}, is still unpaid, so a {late_fee_amount} late fee has been added. Late fees so far: {fees_total}.', 'gather-grove-booking' ),
				'signoff' => __( 'Already paid, or made an arrangement with us? Just reply and let us know.', 'gather-grove-booking' ),
				'cta_label' => __( 'Pay now', 'gather-grove-booking' ),
			],
			'membership_rate_check_in' => [
				'label' => __( 'Sliding-Scale Rate Check-In', 'gather-grove-booking' ),
				'subject' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'A gentle check-in about your {package_name} rate', 'gather-grove-booking' ),
				'heading' => __( 'How does your rate feel these days?', 'gather-grove-booking' ),
				'body' => /* translators: words in {curly_braces} are merge tags — keep them exactly as they are */ __( 'Hi {client_name}, every few months we check in about your {package_name} rate — currently {current_rate}, within a range of {band}. If your situation has shifted either way, you can change it yourself any time. If it still fits, do nothing: your rate simply continues.', 'gather-grove-booking' ),
				'signoff' => __( 'We\'ll never ask you to explain your number.', 'gather-grove-booking' ),
				'cta_label' => __( 'Review your rate', 'gather-grove-booking' ),
			],
		];
		// phpcs:enable WordPress.WP.I18n.MissingTranslatorsComment
	}

	/**
	 * The translated default text of a `notice_default` callout (see
	 * TEMPLATE_KEYS) — '' for any other template. Explicit __() calls so the
	 * text is translatable (TEMPLATE_KEYS itself is a constant). Tokens such
	 * as `{accept_window_hours}` are left for the sender to resolve.
	 */
	public static function default_notice( string $template_key ): string {
		switch ( $template_key ) {
			case 'booking_reminder':
				return __( 'Arrive a few minutes early, bring water, and wear comfortable clothing. We\'re excited to see you!', 'gather-grove-booking' );
			case 'waitlist_joined':
				return __( 'If a seat opens, you\'ll receive an email with a link to claim it. You\'ll have {accept_window_hours} hours to respond before the spot is offered to the next person on the waitlist.', 'gather-grove-booking' );
			default:
				return '';
		}
	}

	/**
	 * Returns the FONT_FAMILIES constant for external validation.
	 *
	 * @return array<string, string>
	 */
	public static function get_font_families(): array {
		return self::FONT_FAMILIES;
	}

	/**
	 * Returns Elementor kit typography font-family values for use in the email
	 * settings UI. Mirrors the kit lookup pattern used by get_elementor_globals()
	 * but for typography_font_family instead of color values.
	 *
	 * Note: Google Fonts and other custom fonts do not render reliably in email
	 * clients. These are exposed as convenience only — the rendered email falls
	 * back to serif/sans-serif generics on receivers without the font installed.
	 *
	 * @return array<int, array{id:string, title:string, family:string}>
	 */
	public static function get_elementor_typography(): array {
		if ( ! did_action( 'elementor/loaded' ) ) {
			return [];
		}

		try {
			$kit = \Elementor\Plugin::$instance->kits_manager->get_active_kit_for_frontend();
			if ( ! $kit || ! $kit->get_id() ) {
				return [];
			}

			$system_typography = $kit->get_settings_for_display( 'system_typography' );
			$custom_typography = $kit->get_settings_for_display( 'custom_typography' );
			$all               = array_merge(
				is_array( $system_typography ) ? $system_typography : [],
				is_array( $custom_typography ) ? $custom_typography : []
			);

			$result = [];
			foreach ( $all as $typo ) {
				if ( empty( $typo['_id'] ) || empty( $typo['typography_font_family'] ) ) {
					continue;
				}
				$result[] = [
					'id'     => sanitize_key( $typo['_id'] ),
					'title'  => sanitize_text_field( $typo['title'] ?? $typo['_id'] ),
					'family' => sanitize_text_field( $typo['typography_font_family'] ),
				];
			}
			return $result;

		} catch ( \Throwable ) {
			return [];
		}
	}

	/**
	 * Returns Elementor kit global colors for use in the email settings UI.
	 *
	 * Mirrors the kit lookup pattern used by Frontend::inject_elementor_globals().
	 * Returns an empty array when Elementor is inactive, no kit is available,
	 * or any internal lookup throws — the email settings UI must stay
	 * functional without Elementor.
	 *
	 * @return array<int, array{id:string, title:string, color:string}>
	 */
	public static function get_elementor_globals(): array {
		if ( ! did_action( 'elementor/loaded' ) ) {
			return [];
		}

		try {
			$kit = \Elementor\Plugin::$instance->kits_manager->get_active_kit_for_frontend();
			if ( ! $kit || ! $kit->get_id() ) {
				return [];
			}

			// Skip inheritance when the studio has never customized their
			// kit. Elementor's get_settings_for_display() returns its
			// hardcoded stock palette (#6EC1E4 primary blue, etc.) for an
			// untouched kit — those don't represent a studio's intended
			// brand and would silently override our GG defaults on every
			// fresh install. _elementor_page_settings is the postmeta key
			// Elementor writes when Site Settings → Global Colors /
			// Global Fonts is saved; missing or empty = untouched.
			if ( empty( get_post_meta( $kit->get_id(), '_elementor_page_settings', true ) ) ) {
				return [];
			}

			$system_colors = $kit->get_settings_for_display( 'system_colors' );
			$custom_colors = $kit->get_settings_for_display( 'custom_colors' );
			$all_colors    = array_merge(
				is_array( $system_colors ) ? $system_colors : [],
				is_array( $custom_colors ) ? $custom_colors : []
			);

			$result = [];
			foreach ( $all_colors as $color ) {
				if ( empty( $color['_id'] ) || empty( $color['color'] ) ) {
					continue;
				}
				$hex = sanitize_hex_color( $color['color'] );
				if ( ! $hex ) {
					continue;
				}
				$result[] = [
					'id'    => sanitize_key( $color['_id'] ),
					'title' => sanitize_text_field( $color['title'] ?? $color['_id'] ),
					'color' => $hex,
				];
			}
			return $result;

		} catch ( \Throwable ) {
			return [];
		}
	}

	/**
	 * Maps each email style key to the Elementor system-color/typography ID
	 * it should inherit from when the studio has not explicitly set a value
	 * AND an active Elementor kit is configured.
	 *
	 * Empty string means "no Elementor inheritance — fall straight to the
	 * Gather Grove hardcoded default." We deliberately keep neutral slots
	 * (white text, light tints) hardcoded so brand colors do not bleed
	 * into spots where they would hurt readability or break the visual
	 * hierarchy of the email layout.
	 *
	 * @var array<string, string>
	 */
	private const ELEMENTOR_INHERIT_MAP = [
		'header_bg_color'   => 'primary',
		'header_text_color' => '',          // always white over brand color
		'body_bg_color'     => '',          // neutral page background
		'card_bg_color'     => '',          // neutral card tint
		'body_text_color'   => 'text',
		'link_color'        => 'accent',
		'button_bg_color'   => 'primary',
		'button_text_color' => '',          // always white on brand button
		'footer_bg_color'   => '',          // neutral footer
		'footer_text_color' => '',          // muted gray, not brand
	];

	/**
	 * get_styles() memo — every email in a batch re-resolved the same 13
	 * (template lookup + base template). Settings cannot change within a
	 * request, so the first resolution is the answer. See flush_styles_cache().
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $styles_memo = null;

	/**
	 * Forgets the per-request styles memo (tests; a settings write followed by
	 * a render in the same request).
	 */
	public static function flush_styles_cache(): void {
		self::$styles_memo = null;
	}

	/**
	 * Single source of truth for resolved email style values passed into the core
	 * email wrapper ({@see \GatherGrove\Core\Email\Layout}) and every content
	 * template via $styles.
	 *
	 * Resolution priority for each color key (resolved to FLAT HEX at send time —
	 * rule 54, email clients can't resolve CSS vars):
	 *   1. per-email override stored under email.{key}
	 *   2. unified brand source — the Brand-tab pin (style.{brand}) then the
	 *      gg-brand-* Elementor Variable — for keys mapped in ELEMENTOR_INHERIT_MAP
	 *   3. Elementor classic global named in ELEMENTOR_INHERIT_MAP
	 *   4. Gather Grove hardcoded default
	 *
	 * Fonts follow the same chain, but the brand/Elementor-sourced family is mapped
	 * to a web-safe stack by category (serif → Georgia, sans → Verdana): webfonts
	 * don't render in email, so the brand choice informs the category, not the
	 * literal family. An explicit email.font_family (web-safe dropdown) is used as-is.
	 *
	 * Studios who set up their brand (Variables or Brand-tab pins) — or who have an
	 * Elementor kit — get email styling that matches their site automatically.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_styles(): array {
		if ( null === self::$styles_memo ) {
			self::$styles_memo = self::resolve_styles();
		}

		return self::$styles_memo;
	}

	/**
	 * The uncached resolution behind get_styles().
	 *
	 * @return array<string, mixed>
	 */
	private static function resolve_styles(): array {
		$defaults = self::get_defaults();
		$logo_id  = absint( SettingsManager::get( 'branding.studio_logo_id', 0 ) );

		// The studio logo is NOT part of the gated branding — it renders in
		// free emails too.
		$defaults['studio_logo_url'] = $logo_id
			? (string) wp_get_attachment_image_url( $logo_id, 'medium' )
			: '';

		
		
		// build entirely, so free emails always use the Gather Grove defaults
		
		// stored branding stays in the DB (rule 11), but rendered output
		
		

		return $defaults;
	}

	/**
	 * Memoized brand lookup maps: gg-brand-* Variables (vars), Elementor classic
	 * global colors (colors), Elementor typography (fonts). Built once per request.
	 *
	 * @return array{vars: array<string, string>, colors: array<string, string>, fonts: array<string, string>}
	 */
	private static function brand_lookup_maps(): array {
		static $maps = null;
		if ( null !== $maps ) {
			return $maps;
		}

		$colors = [];
		foreach ( self::get_elementor_globals() as $c ) {
			if ( ! empty( $c['id'] ) && ! empty( $c['color'] ) ) {
				$colors[ (string) $c['id'] ] = (string) $c['color'];
			}
		}
		$fonts = [];
		foreach ( self::get_elementor_typography() as $t ) {
			if ( ! empty( $t['id'] ) && ! empty( $t['family'] ) ) {
				$fonts[ (string) $t['id'] ] = (string) $t['family'];
			}
		}

		$maps = [
			'vars'   => ( new ElementorVariables() )->read_all(),
			'colors' => $colors,
			'fonts'  => $fonts,
		];
		return $maps;
	}

	/**
	 * Maps a brand font-family value to a web-safe email stack by category.
	 * Webfonts (Montserrat, Red Hat Display, etc.) don't render in email clients
	 * (rule 54), so the brand choice only informs serif vs sans vs mono. An
	 * explicit generic in the value wins; otherwise a small keyword heuristic on
	 * the family name decides, defaulting to sans.
	 */
	private static function map_font_to_websafe( string $family ): string {
		$f = strtolower( $family );

		if ( str_contains( $f, 'monospace' ) ) {
			return '"Courier New", Courier, monospace';
		}
		if ( str_contains( $f, 'sans-serif' ) ) {
			return 'Verdana, Geneva, sans-serif';
		}
		if ( str_contains( $f, 'serif' ) ) {
			return 'Georgia, "Times New Roman", serif';
		}

		// No generic in the value — guess by known serif families, default to sans.
		$serif_hints = [ 'georgia', 'times', 'garamond', 'playfair', 'merriweather', 'lora', 'baskerville', 'cambria', 'minion', 'noto serif', 'pt serif', 'source serif', 'slab', 'tinos' ];
		foreach ( $serif_hints as $hint ) {
			if ( str_contains( $f, $hint ) ) {
				return 'Georgia, "Times New Roman", serif';
			}
		}

		return 'Verdana, Geneva, sans-serif';
	}

	/**
	 * Registers the admin_init hook. Called by Admin::boot_settings().
	 */
	public function init(): void {
		add_action( 'admin_init', [ $this, 'register' ] );
	}

	/**
	 * Registers the option, sections, and fields with the WordPress Settings API.
	 */
	public function register(): void {
		register_setting(
			self::OPTION_NAME,
			self::OPTION_NAME,
			[
				'type'              => 'array',
				'sanitize_callback' => [ $this, 'sanitize_options' ],
				'default'           => [],
			]
		);

		
		
		// preprocessor) so free studios never see style controls that can't
		// take effect — get_styles() always returns Gather Grove defaults in
		// the free build. (Block kept un-indented to minimise diff; it only
		
		 

		// ── Sender/preview section ───────────────────────────────────────────
		add_settings_section(
			self::SECTION_SENDER,
			esc_html__( 'Sender Settings', 'gather-grove-booking' ),
			[ $this, 'render_sender_section_intro' ],
			self::PAGE_SLUG
		);

		add_settings_field(
			'preview_template',
			esc_html__( 'Preview Template', 'gather-grove-booking' ),
			[ $this, 'render_preview_template_field' ],
			self::PAGE_SLUG,
			self::SECTION_SENDER
		);

		// NOTE: there is intentionally NO "Notification Templates" settings-section.
		// The template subject/body fields are rendered manually in the Templates
		// sub-tab (SettingsPage accordion UI), which carries its own intro; the
		// option group is registered by register_setting() above (a field-less
		// section is not needed for that). Registering one here only caused its
		// heading + intro to leak into the Style panel via do_settings_sections().
		// sanitize_options() still handles the full templates array on submit.
	}

	// -------------------------------------------------------------------------
	// Section intros
	// -------------------------------------------------------------------------

	public function render_sender_section_intro(): void {
		echo '<p>' . esc_html__( 'Sender name and email address are configured in the Notifications tab.', 'gather-grove-booking' ) . '</p>';
	}

	// -------------------------------------------------------------------------
	// Field renderers
	// -------------------------------------------------------------------------

	public function render_preview_template_field(): void {
		// No name="" attribute — NOT submitted with the form.
		echo '<select id="gg-booking-email-preview-template" style="min-width:260px;">';
		foreach ( self::PREVIEW_OPTIONS as $key => $label ) {
			printf(
				'<option value="%s">%s</option>',
				esc_attr( $key ),
				esc_html( $label )
			);
		}
		echo '</select>';
		echo '<p class="description">' . esc_html__( 'Changes the template rendered in the live preview below.', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * Renders the subject + body pair for a single template.
	 *
	 * @param array{template_key:string} $args
	 */
	public function render_template_field( array $args ): void {
		$template_key = (string) ( $args['template_key'] ?? '' );
		if ( ! isset( self::TEMPLATE_KEYS[ $template_key ] ) ) {
			return;
		}

		$info    = self::get_template_keys()[ $template_key ];
		$options = $this->get_options();
		$stored  = $options['templates'][ $template_key ] ?? [];
		$subject = (string) ( $stored['subject'] ?? '' );
		$body    = (string) ( $stored['body']    ?? '' );

		printf(
			'<label class="gg-booking-template-label gg-booking-template-label--block">%s</label>
			 <input type="text" name="%s" value="%s" placeholder="%s" class="gg-booking-setting-input">
			 <label class="gg-booking-template-label gg-booking-template-label--block gg-booking-template-label--spaced">%s</label>
			 <textarea name="%s" rows="3" placeholder="%s" class="gg-booking-setting-input">%s</textarea>
			 <p class="description">%s <code>%s</code></p>',
			esc_html__( 'Subject', 'gather-grove-booking' ),
			esc_attr( self::OPTION_NAME . '[templates][' . $template_key . '][subject]' ),
			esc_attr( $subject ),
			esc_attr( $info['subject'] ),
			esc_html__( 'Body (intro paragraph)', 'gather-grove-booking' ),
			esc_attr( self::OPTION_NAME . '[templates][' . $template_key . '][body]' ),
			esc_attr( $info['body'] ),
			esc_textarea( $body ),
			esc_html__( 'Placeholders:', 'gather-grove-booking' ),
			esc_html( $info['placeholders'] )
		);
	}

	// -------------------------------------------------------------------------
	// Sanitization
	// -------------------------------------------------------------------------

	/**
	 * Sanitizes the email options array before it is persisted.
	 *
	 * @param mixed $input
	 *
	 * @return array<string, mixed>
	 */
	public function sanitize_options( mixed $input ): array {
		if ( ! is_array( $input ) ) {
			return [];
		}

		$defaults = self::get_defaults();
		$clean    = [];

		// Color fields — sanitize_hex_color() returns null for invalid.
		$color_keys = [
			'header_bg_color', 'header_text_color', 'body_bg_color', 'card_bg_color',
			'body_text_color', 'link_color', 'button_bg_color', 'button_text_color',
			'footer_bg_color', 'footer_text_color',
		];
		// Empty = "inherit from brand" (resolved to flat hex at send time); only a
		// valid hex is stored as a per-email override. (Previously empty stored the
		// GG default, which permanently divorced emails from the brand.)
		foreach ( $color_keys as $k ) {
			$raw         = trim( (string) ( $input[ $k ] ?? '' ) );
			$clean[ $k ] = '' === $raw ? '' : (string) ( sanitize_hex_color( $raw ) ?? '' );
		}

		// Numeric fields.
		$radius = absint( $input['button_border_radius'] ?? $defaults['button_border_radius'] );
		$clean['button_border_radius'] = max( 0, min( 50, $radius ) );

		$font_size = absint( $input['base_font_size'] ?? $defaults['base_font_size'] );
		$clean['base_font_size'] = max( 12, min( 24, $font_size ) );

		// Font family — empty = inherit the brand font (mapped to a web-safe stack
		// at send time). Otherwise accept a web-safe preset OR a registered Elementor
		// typography family; anything else falls back to inherit.
		$font = trim( (string) ( $input['font_family'] ?? '' ) );
		if ( '' === $font ) {
			$clean['font_family'] = '';
		} else {
			$el_fonts = array_column( self::get_elementor_typography(), 'family' );
			$clean['font_family'] = ( isset( self::FONT_FAMILIES[ $font ] ) || in_array( $font, $el_fonts, true ) ) ? $font : '';
		}

		// Footer text.
		$clean['footer_text'] = sanitize_textarea_field( (string) ( $input['footer_text'] ?? '' ) );

		// Templates — preserve placeholder tokens. Each entry carries seven
		// editable fields uniformly: subject, heading, body, extra_info,
		// signoff, cta_label, cta_url. cta_label / cta_url are only
		// persisted when the template declares has_cta=true. Unknown
		// fields are dropped.
		//
		// 🚨 Carry-over (1.210.0, rule 180): a template the input does not
		// carry keeps its STORED row, byte for byte. Before this, the rows
		// were rebuilt from the POSTED array alone, so a save that did not
		// post a template (its fields shown read-only because Pulse manages
		// the wording, or any programmatic update_option() without
		// `templates`) blanked it. A field missing from a posted entry keeps
		// its stored value the same way.
		$stored_all       = get_option( self::OPTION_NAME, [] );
		$stored_all       = is_array( $stored_all ) ? $stored_all : [];
		$stored_templates = is_array( $stored_all['templates'] ?? null ) ? $stored_all['templates'] : [];
		$submitted        = is_array( $input['templates'] ?? null ) ? $input['templates'] : [];
		$templates_clean  = [];
		foreach ( array_keys( self::TEMPLATE_KEYS ) as $template_key ) {
			$stored_row = is_array( $stored_templates[ $template_key ] ?? null ) ? $stored_templates[ $template_key ] : null;
			if ( ! is_array( $submitted[ $template_key ] ?? null ) ) {
				if ( null !== $stored_row ) {
					$templates_clean[ $template_key ] = $stored_row;
				}
				continue;
			}
			$templates_clean[ $template_key ] = self::sanitize_template_row( $template_key, $submitted[ $template_key ], $stored_row ?? [] );
		}
		$clean['templates'] = $templates_clean;

		// 🚨 **The shared option is SHARED, and this sanitiser was rebuilding it
		// from Booking's key list alone.** `gather_grove_email` is core's
		// `Styles::OPTION`, written by Pulse's Sending tab as well as by this
		// screen — and `update_option()` runs the registered sanitiser on every
		// write, from whichever plugin calls it. So a key Booking did not know
		// (`card_surface_color`, and since core 0.56.0 the layout keys: width,
		// logo height, header layout and alignment, web font) was dropped on
		// the next save from EITHER plugin. Pulse's card colour had been
		// silently discarded on every Booking-and-Pulse site since it shipped.
		//
		// 🔑 Every key core's bag names is carried: from the posted array when
		// it is there (a write from Pulse), else from what is already stored
		// (a save of THIS screen's form, which posts only its own fields and
		// must not remove another plugin's). Sanitised by type, never trusted.
		$stored = get_option( self::OPTION_NAME, [] );
		$stored = is_array( $stored ) ? $stored : [];

		foreach ( Styles::DEFAULTS as $key => $default ) {
			if ( array_key_exists( $key, $clean ) ) {
				continue;
			}

			$value = array_key_exists( $key, $input ) ? $input[ $key ] : ( $stored[ $key ] ?? null );

			if ( null === $value || '' === $value ) {
				continue;
			}

			$sanitized = self::sanitize_shared_key( $key, $value, $default );

			if ( null !== $sanitized ) {
				$clean[ $key ] = $sanitized;
			}
		}

		return $clean;
	}

	/**
	 * One template row as it is stored: the editable fields of `$tpl`,
	 * sanitised. A field the entry does not carry keeps its value from
	 * `$stored_row` (carry-over, rule 180); a field in neither is ''. Also
	 * used by Notifications\TemplateStore, so every writer of wording
	 * sanitises the same way.
	 *
	 * @param array<string, mixed> $entry      Posted / edited fields.
	 * @param array<string, mixed> $stored_row The row as stored now.
	 * @return array<string, string>
	 */
	public static function sanitize_template_row( string $tpl, array $entry, array $stored_row = [] ): array {
		$info  = self::TEMPLATE_KEYS[ $tpl ] ?? [];
		$pick  = static function ( string $field ) use ( $entry, $stored_row ): string {
			if ( array_key_exists( $field, $entry ) ) {
				return (string) $entry[ $field ];
			}
			return is_scalar( $stored_row[ $field ] ?? null ) ? (string) $stored_row[ $field ] : '';
		};
		$carried = static fn( string $field ): bool => ! array_key_exists( $field, $entry ) && array_key_exists( $field, $stored_row );

		$row = [];
		foreach ( [ 'subject' => 'text', 'heading' => 'text', 'body' => 'textarea', 'extra_info' => 'textarea', 'signoff' => 'textarea' ] as $field => $kind ) {
			// A notice callout never saved stays never-saved (its default shows).
			if ( 'extra_info' === $field && ! array_key_exists( $field, $entry ) && ! array_key_exists( $field, $stored_row ) && ! empty( $info['notice_default'] ) ) {
				continue;
			}
			$value         = $pick( $field );
			$row[ $field ] = $carried( $field ) ? $value : ( 'text' === $kind ? sanitize_text_field( $value ) : sanitize_textarea_field( $value ) );
		}
		if ( ! empty( $info['has_cta'] ) ) {
			$label            = $pick( 'cta_label' );
			$row['cta_label'] = $carried( 'cta_label' ) ? $label : sanitize_text_field( $label );
			$url              = trim( $pick( 'cta_url' ) );
			$row['cta_url']   = $carried( 'cta_url' ) || '' === $url ? $url : esc_url_raw( $url );
		}
		return $row;
	}

	/**
	 * The fields a template has, in display order.
	 *
	 * @return list<string>
	 */
	public static function template_fields( string $tpl ): array {
		if ( ! isset( self::TEMPLATE_KEYS[ $tpl ] ) ) {
			return [];
		}
		$fields = [ 'subject', 'heading', 'body', 'extra_info', 'signoff' ];
		if ( ! empty( self::TEMPLATE_KEYS[ $tpl ]['has_cta'] ) ) {
			$fields[] = 'cta_label';
			$fields[] = 'cta_url';
		}
		return $fields;
	}

	/**
	 * One of core's bag keys that another plugin wrote, sanitised by what it is.
	 *
	 * @param mixed      $value   The posted or stored value.
	 * @param string|int $default Core's default, which tells the type.
	 * @return string|int|null Null to drop it.
	 */
	private static function sanitize_shared_key( string $key, $value, $default ) {
		if ( is_int( $default ) ) {
			return is_numeric( $value ) ? absint( $value ) : null;
		}

		if ( str_ends_with( $key, '_color' ) ) {
			$hex = sanitize_hex_color( (string) $value );

			// Lower-cased, as Pulse stores it, so the two writers agree byte
			// for byte and a memo keyed on the option does not churn.
			return is_string( $hex ) && '' !== $hex ? strtolower( $hex ) : null;
		}

		if ( 'studio_logo_url' === $key ) {
			$url = esc_url_raw( (string) $value );

			return '' !== $url ? $url : null;
		}

		if ( 'header_layout' === $key && defined( Styles::class . '::HEADER_LAYOUTS' ) ) {
			return in_array( (string) $value, Styles::HEADER_LAYOUTS, true ) ? (string) $value : null;
		}

		if ( 'header_align' === $key && defined( Styles::class . '::HEADER_ALIGNS' ) ) {
			return in_array( (string) $value, Styles::HEADER_ALIGNS, true ) ? (string) $value : null;
		}

		if ( 'web_font_family' === $key && method_exists( Styles::class, 'web_font_family' ) ) {
			$family = Styles::web_font_family( $value );

			return '' !== $family ? $family : null;
		}

		$text = sanitize_text_field( (string) $value );

		return '' !== $text ? $text : null;
	}

	// -------------------------------------------------------------------------
	// Private helpers
	// -------------------------------------------------------------------------

	/**
	 * @return array<string, mixed>
	 */
	private function get_options(): array {
		$stored = get_option( self::OPTION_NAME, [] );
		return is_array( $stored ) ? $stored : [];
	}

	/**
	 * Picks black or white text for a given background hex to preserve
	 * readability on the Elementor global color swatches.
	 */
	private function contrast_text_color( string $hex ): string {
		$hex = ltrim( $hex, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		if ( 6 !== strlen( $hex ) || ! ctype_xdigit( $hex ) ) {
			return '#000000';
		}
		$r = hexdec( substr( $hex, 0, 2 ) );
		$g = hexdec( substr( $hex, 2, 2 ) );
		$b = hexdec( substr( $hex, 4, 2 ) );
		// Perceived luminance (ITU-R BT.601).
		$luma = ( 0.299 * $r + 0.587 * $g + 0.114 * $b );
		return $luma > 140 ? '#000000' : '#ffffff';
	}
}
