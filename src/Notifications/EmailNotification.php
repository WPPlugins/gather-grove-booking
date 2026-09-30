<?php
/**
 * Abstract base class for all outgoing email notifications.
 *
 * Subclasses implement the three abstract methods to provide the recipient,
 * subject, and body HTML.  send() handles template rendering, wp_mail()
 * dispatch, and writing an audit row to gg_notifications_log — always,
 * regardless of success or failure.
 *
 * Subclass responsibility summary:
 *   get_recipient()       — return the TO address
 *   get_subject()         — return the plain-text subject line
 *   get_content()         — return the HTML body (not the full wrapper)
 *
 * Optional overrides for accurate audit logging:
 *   get_notification_type()   — e.g. 'booking_confirmed'
 *   get_related_id()          — e.g. $booking_id
 *   get_related_type()        — e.g. 'booking'
 *   get_recipient_user_id()   — WP user ID, or null for guests
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Admin\Settings\EmailSettings;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Automations\MessageCatalog;
use GatherGrove\Booking\Automations\MessageHandshake;
use GatherGrove\Booking\Services\DemoMode;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\LabelHelper;
use GatherGrove\Booking\Utilities\Logger;
use GatherGrove\Booking\Utilities\MailAddress;

abstract class EmailNotification {

	// -------------------------------------------------------------------------
	// Abstract — subclasses MUST implement
	// -------------------------------------------------------------------------

	/**
	 * Returns the recipient email address.
	 */
	abstract public function get_recipient(): string;

	/**
	 * Returns the plain-text subject line.
	 */
	abstract protected function get_subject(): string;

	/**
	 * Returns the HTML body content (the inner portion, not the full template).
	 * Called once per send() invocation.
	 */
	abstract protected function get_content(): string;

	// -------------------------------------------------------------------------
	// Overridable — subclasses MAY override for accurate audit logging
	// -------------------------------------------------------------------------

	/**
	 * Returns the notification_type value stored in gg_notifications_log.
	 */
	protected function get_notification_type(): string {
		return 'email';
	}

	/**
	 * Returns the related record ID stored in gg_notifications_log.
	 * Return 0 to omit the column.
	 */
	protected function get_related_id(): int {
		return 0;
	}

	/**
	 * Returns the related record type stored in gg_notifications_log.
	 * Return '' to omit the column.
	 */
	protected function get_related_type(): string {
		return '';
	}

	/**
	 * Returns the WP user ID of the recipient, or null for guests.
	 */
	protected function get_recipient_user_id(): ?int {
		return null;
	}

	/**
	 * Who this email is for: `members` (the studio's clients) or `staff`
	 * (instructors, front desk, admin). Staff mail carries the staff footer
	 * line (rule 180). Answered by the message catalog from the
	 * notification type, so the 13 staff transactional emails and the staff
	 * automations need no override of their own.
	 */
	protected function audience(): string {
		$id = MessageCatalog::id_for_notification_type( $this->get_notification_type() );
		return null !== $id ? MessageCatalog::audience( $id ) : 'members';
	}

	/**
	 * `marketing` or `transactional` (rule 180, G5). Only a marketing
	 * automation answers `marketing` (AutomationSender) — everything else is
	 * operational and never gets the marketing purpose, the unsubscribe link
	 * or tracking.
	 */
	protected function mail_purpose(): string {
		return 'transactional';
	}

	/**
	 * The client a marketing email is about, for the unsubscribe link of a
	 * recipient with no WP account. 0 = none.
	 */
	protected function marketing_client_id(): int {
		return 0;
	}

	/**
	 * `<kind>:<id>` naming this send on the unsubscribe link (attribution
	 * only, never part of the signature).
	 */
	protected function marketing_source(): string {
		return 'booking_' . $this->get_related_type() . ':' . $this->get_related_id();
	}

	/**
	 * Returns in-memory attachments for this email. Default: none.
	 *
	 * Each entry: `{ filename: string, content: string, type: string }` —
	 * the raw file CONTENT, not a path. Content rides inside the mail
	 * payload (see MailThrottle), so a deferred/retried send still carries
	 * the attachment with no temp-file lifecycle to manage. Keep
	 * attachments small (an .ics invite, not a PDF archive) — deferred
	 * payloads are serialized into the Action Scheduler args table.
	 *
	 * Called AFTER the demo-mode mail block in send(), so sandbox mail
	 * never builds attachments at all.
	 *
	 * Overriding this is SAFE — but only because MailThrottle materialises
	 * each entry to a real temp file and passes wp_mail() a PATH. It must
	 * never go back to a PHPMailer STRING attachment: that is correct
	 * PHPMailer usage, but SMTP-replacement plugins re-add attachments from
	 * getAttachments() without checking the isStringAttachment flag.
	 * FluentSMTP 2.2.95 is the proven case — its SMTP handler passes the
	 * content in as a filename and THE WHOLE SEND FAILS, while its API
	 * handlers silently drop the attachment. It fails asymmetrically, so
	 * nobody notices. That bug cost a real studio a booking confirmation.
	 * See the block comment in MailThrottle::deliver() before changing the
	 * delivery mechanism.
	 *
	 * Independently of all that: prefer a tokenized endpoint over an
	 * attachment for anything a recipient could equally well click. The
	 * .ics invite is LINKED, not attached, for that reason
	 * (see Services\Calendar\BookingInvite) — nothing overrides this today.
	 *
	 * @return array<int, array{filename: string, content: string, type: string}>
	 */
	protected function get_attachments(): array {
		return [];
	}

	// -------------------------------------------------------------------------
	// Concrete — final public API
	// -------------------------------------------------------------------------

	/**
	 * Renders the email and delivers it via wp_mail().
	 *
	 * Writes an audit row to gg_notifications_log on every call,
	 * regardless of whether wp_mail() succeeded or failed.
	 *
	 * @return bool True on successful delivery, false on failure.
	 */
	public function send(): bool {
		$to = $this->get_recipient();

		if ( empty( $to ) || ! is_email( $to ) ) {
			Logger::error(
				'EmailNotification: invalid or empty recipient — send aborted.',
				[ 'class' => static::class, 'recipient' => $to ]
			);
			return false;
		}

		// Reserved-domain recipients (.test/.invalid/.localhost/.example) can
		// never receive mail, so sending only buys an NXDOMAIN bounce into the
		// studio's own inbox and a hit to its sender reputation. Report success
		// so MailThrottle doesn't treat it as transient and retry with backoff —
		// there is nothing transient about a domain the RFCs reserve. Logged at
		// warning so a real address typo'd into a reserved TLD is still visible.
		if ( MailAddress::is_undeliverable( $to ) ) {
			Logger::warning(
				'EmailNotification: recipient domain is RFC-reserved and undeliverable — send skipped.',
				[ 'class' => static::class, 'recipient' => $to ]
			);
			$this->write_log( $to, true, null );
			return true;
		}

		$subject = $this->get_subject();

		// Demo Mode: Gather Grove withholds mail while the sandbox is on. Record
		// the would-have-sent for the Demo card, write a benign "sent" audit row
		// (so callers don't see a failure), and stop here. Scoped to GG's own
		// mail — other plugins' and WordPress-core email are untouched.
		//
		// Phase 2.5: a notification that names its booking is judged on THAT
		// booking, so a real reservation on a live offering confirms normally
		// even while the sandbox runs. Notifications with no booking behind them
		// stay blanket-suppressed — see should_block_gg_mail().
		if ( DemoMode::should_block_gg_mail( array(
			'to'         => $to,
			'subject'    => $subject,
			'booking_id' => 'booking' === $this->get_related_type() ? $this->get_related_id() : 0,
		) ) ) {
			$this->write_log( $to, true, null );
			return true;
		}

		$content = $this->get_content();
		$context = [];
		$headers = $this->build_headers();

		// Marketing automations go out AS marketing (rule 180, G5): core's
		// marketing stream + tracking, the one-click List-Unsubscribe pair,
		// and a visible unsubscribe link. Never on operational mail.
		if ( 'marketing' === $this->mail_purpose() ) {
			$marketing = MarketingMail::for_send( $to, $this->get_recipient_user_id(), $this->marketing_client_id(), $this->marketing_source() );
			$content  .= $marketing['html'];
			$headers   = array_merge( $headers, $marketing['headers'] );
			if ( $marketing['hide_footer_note'] ) {
				$context['hide_footer_note'] = true;
			}
		}

		$message = $this->render_base_template( $subject, $content, $context );

		// Hand off to the throttled dispatcher: it sends inline when the send
		// rate allows, defers a burst to Action Scheduler, retries transient
		// failures with backoff, and writes the gg_notifications_log row at the
		// final outcome. Keeps single transactional emails synchronous while
		// stopping bulk bursts from tripping the provider's rate limit (the
		// SendLayer 429s that were silently dropping mail). See MailThrottle.
		$mail = [
			'to'      => $to,
			'subject' => $subject,
			'message' => $message,
			'headers' => $headers,
		];

		// In-memory attachments travel inside the mail payload so deferred
		// sends (serialized into Action Scheduler args) still carry them.
		$attachments = $this->get_attachments();
		if ( [] !== $attachments ) {
			$mail['attachments'] = $attachments;
		}

		return MailThrottle::dispatch(
			$mail,
			[
				'notification_type' => $this->get_notification_type(),
				'related_id'        => $this->get_related_id(),
				'related_type'      => $this->get_related_type(),
				'recipient_user_id' => $this->get_recipient_user_id(),
			]
		);
	}

	/**
	 * Returns the body content wrapped in the full core email layout — the
	 * same complete `<html>` document that send() produces.
	 *
	 * For callers that dispatch the mail themselves rather than through
	 * send() — notably WordPress's own retrieve_password() flow, which we
	 * feed via the `retrieve_password_message` filter. Returning the bare
	 * get_content() fragment there leaves the recipient with a document-less
	 * HTML snippet and no studio header/footer, which content-sniffing mail
	 * transports can misclassify as text/plain (the symptom: the email shows
	 * raw HTML tags, and any `&amp;`-encoded query separators in links survive
	 * literally — mangling e.g. `&login=` into a `amp;login=` param).
	 */
	public function get_wrapped_content(): string {
		return $this->render_base_template( $this->get_subject(), $this->get_content() );
	}

	// -------------------------------------------------------------------------
	// Protected helpers for subclasses
	// -------------------------------------------------------------------------

	/**
	 * Loads and renders a PHP template from the /templates/ directory.
	 *
	 * Every template receives:
	 *   $notification  EmailNotification  This instance (for helper method calls).
	 *
	 * Plus any key => value pairs supplied via $vars, each made available as a
	 * local PHP variable of the same name.  Keys must be valid PHP identifiers;
	 * any that do not match are silently skipped.
	 *
	 * @param string               $template_name  Filename inside /templates/, e.g. 'booking-confirmed.php'.
	 * @param array<string, mixed> $vars           Additional variables to inject into template scope.
	 *
	 * @return string Rendered HTML string.
	 */
	protected function get_template( string $template_name, array $vars = [] ): string {
		$path = GATHER_GROVE_PLUGIN_DIR . 'templates/' . $template_name;

		if ( ! file_exists( $path ) ) {
			Logger::error(
				'EmailNotification: template file not found.',
				[ 'template' => $template_name ]
			);
			return '';
		}

		// $notification is always available in template scope.
		$notification = $this;

		// Assign each variable individually — no extract().
		// The regex ensures only valid PHP identifier names are assigned.
		foreach ( $vars as $__k => $__v ) {
			if ( 1 === preg_match( '/^[a-zA-Z_]\w*$/', $__k ) ) {
				$$__k = $__v;
			}
		}

		// Always inject the studio's Custom Labels (rule 124) so a template's
		// "Class" / "Instructor" row labels follow a rename without every
		// sender having to pass them. A sender that knows the class /
		// instructor passes `class_id` / `instructor_id` and gets the
		// per-type / per-instructor override; otherwise the global label.
		// An explicit `class_label` / `instructor_label` var always wins.
		if ( ! isset( $class_label ) || ! is_string( $class_label ) || '' === $class_label ) {
			$class_label = LabelHelper::class_singular_for( (int) ( $vars['class_id'] ?? 0 ) );
		}
		if ( ! isset( $instructor_label ) || ! is_string( $instructor_label ) || '' === $instructor_label ) {
			$instructor_label = LabelHelper::instructor_singular_for( (int) ( $vars['instructor_id'] ?? 0 ) );
		}

		// Always inject $styles so content templates can reference color/style
		// values without callers having to pass them explicitly.
		if ( ! isset( $styles ) ) {
			$styles = EmailSettings::get_styles();
		}

		// One straight-line open/close; the catch discards the buffer before
		// rethrowing so a throwing template cannot leave it open.
		ob_start();
		try {
			include $path;
		} catch ( \Throwable $e ) {
			ob_end_clean();
			throw $e;
		}
		$content = (string) ob_get_clean();
		return $content;
	}

	/**
	 * Converts a UTC datetime string to a human-readable local datetime.
	 *
	 * Example output: "Tuesday, April 15, 2026 at 9:00 AM"
	 *
	 * @param string $utc_datetime  UTC datetime in 'Y-m-d H:i:s' format.
	 * @param string $timezone      PHP timezone identifier.  Falls back to site
	 *                              timezone when empty.
	 *
	 * @return string Formatted datetime string, or the raw input on parse error.
	 */
	protected function format_datetime( string $utc_datetime, string $timezone = '' ): string {
		if ( empty( $timezone ) ) {
			$timezone = DateTimeHelper::get_site_timezone();
		}

		try {
			$dt = DateTimeHelper::to_local(
				DateTimeHelper::from_db( $utc_datetime ),
				$timezone
			);
			return $dt->format( 'l, F j, Y \a\t g:i A' );
		} catch ( \Throwable ) {
			return $utc_datetime;
		}
	}

	/**
	 * Formats a decimal amount as a currency string, e.g. "$15.00".
	 *
	 * @param float  $amount    The amount to format.
	 * @param string $currency  ISO 4217 currency code (default 'USD').
	 *
	 * @return string Formatted string with currency symbol.
	 */
	protected function format_currency( float $amount, string $currency = 'USD' ): string {
		$symbols = [
			'USD' => '$',
			'EUR' => '€',
			'GBP' => '£',
			'CAD' => 'CA$',
			'AUD' => 'A$',
			'NZD' => 'NZ$',
			'CHF' => 'CHF ',
			'JPY' => '¥',
		];

		$symbol = $symbols[ strtoupper( $currency ) ] ?? ( strtoupper( $currency ) . ' ' );
		return $symbol . number_format( $amount, 2 );
	}

	/**
	 * Returns the 8 Custom Label merge tokens, resolved with optional
	 * class / instructor context. Subclasses merge this into their
	 * $tokens array so studio-customized subject/body/CTA strings
	 * (and the hardcoded defaults that use these tokens) pick up the
	 * studio's "Gathering" / "Facilitator" / etc. overrides.
	 *
	 * The lowercase variants exist so default body copy can use natural
	 * grammar like "see you at {class_label_singular_lower}" without
	 * forcing every studio's label to be capitalised mid-sentence.
	 *
	 * Per rule 124: $class_id resolves through the per-Class-Type
	 * override (gg_class_type_label_*); $instructor_id resolves through
	 * the per-instructor post meta. 0 short-circuits to the global value.
	 *
	 * @return array<string, string>
	 */
	protected function label_tokens( int $class_id = 0, int $instructor_id = 0, int $service_id = 0 ): array {
		return LabelHelper::email_tokens( $class_id, $instructor_id, $service_id );
	}

	/**
	 * A subject line with the studio's own vocabulary substituted in.
	 *
	 * 🚨 **Subjects were the hole.** `template_heading_for()` and
	 * `template_signoff_for()` have always run {@see replace_template_tokens()}
	 * over their *defaults*, so a heading saying `{class_label_singular}`
	 * follows a rename. `get_subject()` never did: its stored branch runs the
	 * per-email `replace_placeholders()` (a different token set — names, dates,
	 * amounts) and its hardcoded branch ran nothing at all. So a studio that
	 * renamed Class → Gathering got "Gathering" inside the email and **"Class
	 * Cancelled" in their member's inbox list** — the one string everybody
	 * reads and the only one that never followed the rename.
	 *
	 * `vocabulary-spec-draft.md` §3.3 reported this as *"zero email templates
	 * read any label"*. That was overstated — twelve of them resolve label
	 * tokens today — but the conclusion was right for the surface that matters.
	 *
	 * @param string                $default The shipped subject, which may carry
	 *                                       `{class_label_*}` / `{instructor_label_*}`
	 *                                       / `{service_label_*}` tokens.
	 * @param array<string, string> $tokens  Usually {@see label_tokens()}.
	 */
	protected function subject_with_labels( string $default, array $tokens ): string {
		return $this->replace_template_tokens( $default, $tokens );
	}

	/**
	 * Replaces {token} placeholders in a string. No-op when $tokens is empty.
	 *
	 * @param array<string, string> $tokens
	 */
	protected function replace_template_tokens( string $text, array $tokens ): string {
		if ( empty( $tokens ) || '' === $text ) {
			return $text;
		}
		return str_replace( array_keys( $tokens ), array_values( $tokens ), $text );
	}

	/**
	 * Pulls the configured heading for a template key, with token
	 * substitution. Falls back to the supplied default when the studio
	 * has not customised the field.
	 *
	 * @param array<string, string> $tokens
	 */
	protected function template_heading_for( string $key, string $default, array $tokens = [] ): string {
		$stored = (string) SettingsManager::get( 'email.templates.' . $key . '.heading', '' );
		return $this->replace_template_tokens( '' !== $stored ? $stored : $default, $tokens );
	}

	/**
	 * Pulls the configured signoff for a template key, with token
	 * substitution. Empty default is fine — the layout hides empty
	 * signoff blocks.
	 *
	 * @param array<string, string> $tokens
	 */
	protected function template_signoff_for( string $key, string $default = '', array $tokens = [] ): string {
		$stored = (string) SettingsManager::get( 'email.templates.' . $key . '.signoff', '' );
		return $this->replace_template_tokens( '' !== $stored ? $stored : $default, $tokens );
	}

	/**
	 * Pulls the configured extra-info / notice block. Empty result means
	 * the template should hide the callout entirely. Studios use this
	 * for prep instructions, what-happens-next notes, internal reminders.
	 *
	 * @param array<string, string> $tokens
	 */
	protected function template_extra_info_for( string $key, string $default = '', array $tokens = [] ): string {
		$stored = (string) SettingsManager::get( 'email.templates.' . $key . '.extra_info', '' );
		return $this->replace_template_tokens( '' !== $stored ? $stored : $default, $tokens );
	}

	/**
	 * A callout whose default text SHOWS until the studio says otherwise —
	 * unlike {@see template_extra_info_for()}, where blank means "use the
	 * default". Three states:
	 *   - never saved (the key is absent from the stored option) → $default;
	 *   - saved with text → that text;
	 *   - saved blank → '' (the template hides the block).
	 * Used where a template used to hardcode the same advice beside the
	 * editable box (the reminder's "prepare" tips, the waitlist's "what happens
	 * next"), so there is ONE block the studio edits or clears. The Emails
	 * settings screen pre-fills these fields with the default (TEMPLATE_KEYS
	 * `notice_default`) so saving the page untouched keeps the text.
	 *
	 * @param array<string, string> $tokens
	 */
	protected function template_notice_for( string $key, string $default, array $tokens = [] ): string {
		$stored = SettingsManager::get( 'email.templates.' . $key . '.extra_info', null );
		$text   = null === $stored ? $default : trim( (string) $stored );
		return $this->replace_template_tokens( $text, $tokens );
	}

	/**
	 * Pulls the configured CTA button label.
	 *
	 * @param array<string, string> $tokens
	 */
	protected function template_cta_label_for( string $key, string $default = '', array $tokens = [] ): string {
		$stored = (string) SettingsManager::get( 'email.templates.' . $key . '.cta_label', '' );
		return $this->replace_template_tokens( '' !== $stored ? $stored : $default, $tokens );
	}

	/**
	 * Pulls the configured CTA URL override. Empty stored value returns
	 * the supplied dynamic fallback (e.g. gcal_url, virtual_url, the
	 * schedule page) — most senders pass a smart default. When the
	 * studio has typed a custom URL, that value wins.
	 */
	protected function template_cta_url_for( string $key, string $default = '' ): string {
		$stored = (string) SettingsManager::get( 'email.templates.' . $key . '.cta_url', '' );
		return '' !== $stored ? $stored : $default;
	}

	// -------------------------------------------------------------------------
	// Private helpers
	// -------------------------------------------------------------------------

	/**
	 * Renders the core email wrapper ({@see \GatherGrove\Core\Email\Layout::render()})
	 * around the given subject and body content.
	 *
	 * Reads all email.* style settings via EmailSettings::get_styles() and passes
	 * them to the layout as $styles, with Booking's footer fallback copy.
	 *
	 * @param array<string, mixed> $context Extra layout context (`hide_footer_note`).
	 */
	private function render_base_template( string $subject, string $content, array $context = [] ): string {
		$studio_name = (string) SettingsManager::get( 'branding.studio_name', (string) get_bloginfo( 'name' ) );
		$styles      = EmailSettings::get_styles();

		return \GatherGrove\Core\Email\Layout::render(
			$content,
			$styles,
			array(
				'subject'         => $subject,
				'studio_name'     => $studio_name,
				'footer_fallback' => $this->footer_line( $studio_name ),
			) + $context
		);
	}

	/**
	 * The footer line shown when the studio has set no custom email footer_text.
	 *
	 * Defaults to Booking's booking-context copy ("you booked a class at …"),
	 * which suits the bulk of GG email (confirmations, reminders, waitlist,
	 * invoices, etc.). Account / auth emails that have nothing to do with a
	 * booking — e.g. the password-reset and email-verification flows — override
	 * this so the footer reads accurately for that recipient. A studio's own
	 * `email.footer_text` setting still wins over this for every email (resolved
	 * in the core email layout).
	 */
	protected function footer_line( string $studio_name ): string {
		// Staff mail says so (rule 180) — "you have a booking with…" is wrong
		// for an instructor or the front desk.
		if ( 'staff' === $this->audience() ) {
			return EmailSettings::staff_footer_fallback( $studio_name );
		}
		return EmailSettings::footer_fallback( $studio_name );
	}

	/**
	 * Builds the wp_mail() headers array.
	 *
	 * From name and from address come from SettingsManager; defaults fall back
	 * to the studio name and the WordPress admin email address.
	 *
	 * @return string[]
	 */
	private function build_headers(): array {
		$headers = self::sender_headers();

		foreach ( $this->get_cc_recipients() as $cc ) {
			$cc = trim( (string) $cc );
			if ( '' !== $cc && is_email( $cc ) && strtolower( $cc ) !== strtolower( $this->get_recipient() ) ) {
				$headers[] = 'Cc: ' . $cc;
			}
		}

		// Tag the send for the suite's message screen (core 0.69.0, rule 180):
		// core's SentTracker strips these lines before anything leaves and
		// announces the send. They ride inside the mail payload, so a
		// MailThrottle-deferred send carries them too.
		return array_merge( $headers, $this->message_tag() );
	}

	/**
	 * `Content-Type` + `From` for any Booking email — also used by
	 * BookingMessages::send_test().
	 *
	 * @return list<string>
	 */
	public static function sender_headers(): array {
		$studio_name = (string) SettingsManager::get( 'branding.studio_name', (string) get_bloginfo( 'name' ) );
		$from_name   = (string) SettingsManager::get( 'notifications.from_name', $studio_name );
		$from_email  = (string) SettingsManager::get( 'notifications.from_email', (string) get_bloginfo( 'admin_email' ) );

		return [
			'Content-Type: text/html; charset=UTF-8',
			sprintf( 'From: %s <%s>', $from_name, $from_email ),
		];
	}

	/**
	 * `MessageRegistry::tag()` lines for this send, or none — on a core older
	 * than 0.69.0 (no `tag()`, and nothing that would strip the lines), or
	 * for a notification type that is not a registered message.
	 *
	 * @return list<string>
	 */
	private function message_tag(): array {
		$registry = MessageHandshake::REGISTRY;
		if ( ! MessageHandshake::available() || ! method_exists( $registry, 'tag' ) ) {
			return [];
		}
		$id = MessageCatalog::id_for_notification_type( $this->get_notification_type() );
		if ( null === $id ) {
			return [];
		}
		$related = $this->get_related_type();
		$ref     = '' !== $related && $this->get_related_id() > 0 ? $related . ':' . $this->get_related_id() : '';
		try {
			$lines = $registry::tag(
				MessageHandshake::key( $id ),
				[
					'user_id' => (int) ( $this->get_recipient_user_id() ?? 0 ),
					'ref'     => $ref,
				]
			);
		} catch ( \Throwable $e ) {
			return [];
		}
		return is_array( $lines ) ? array_values( array_filter( $lines, 'is_string' ) ) : [];
	}

	/**
	 * Additional addresses to copy on this notification.
	 *
	 * Empty for every notification unless a subclass says otherwise. Added for
	 * the Co-Parent Flow (1.121.0), where a booking made for a dependent must
	 * reach BOTH adults who can act for that child — the one who clicked and
	 * the one whose account carries it.
	 *
	 * ⚠️ Cc, not a second send. Two separate emails about one booking read as a
	 * duplicate-send bug to the family, and each would write its own
	 * `gg_notifications_log` row, making one booking look like two
	 * notifications in the studio's own audit trail. One message, visibly
	 * addressed to both, is also the honest description of what happened.
	 *
	 * Invalid addresses and any address equal to the primary recipient are
	 * dropped by `build_headers()`, so implementations need not de-duplicate.
	 *
	 * @return string[]
	 */
	protected function get_cc_recipients(): array {
		return [];
	}

	/**
	 * Inserts one row into gg_notifications_log.
	 *
	 * Nullable columns (recipient_user_id, related_id, related_type,
	 * error_message) are omitted from the INSERT when they have no value,
	 * so the column receives its DB DEFAULT (NULL) rather than 0 or ''.
	 *
	 * @param string      $to_email      Recipient address.
	 * @param bool        $success       Whether wp_mail() returned true.
	 * @param string|null $error_message Error detail on failure, null on success.
	 */
	private function write_log( string $to_email, bool $success, ?string $error_message ): void {
		global $wpdb;

		$data    = [];
		$formats = [];

		$data['recipient_email'] = $to_email;
		$formats[]               = '%s';

		$user_id = $this->get_recipient_user_id();
		if ( null !== $user_id ) {
			$data['recipient_user_id'] = $user_id;
			$formats[]                 = '%d';
		}

		$data['notification_type'] = $this->get_notification_type();
		$formats[]                 = '%s';

		$related_id = $this->get_related_id();
		if ( $related_id > 0 ) {
			$data['related_id'] = $related_id;
			$formats[]          = '%d';
		}

		$related_type = $this->get_related_type();
		if ( '' !== $related_type ) {
			$data['related_type'] = $related_type;
			$formats[]            = '%s';
		}

		$data['channel'] = 'email';
		$formats[]       = '%s';

		$data['status'] = $success ? 'sent' : 'failed';
		$formats[]      = '%s';

		if ( null !== $error_message ) {
			$data['error_message'] = $error_message;
			$formats[]             = '%s';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert( DbTables::notifications_log(), $data, $formats );
	}
}
