<?php
/**
 * Abstract base for every automation sender.
 *
 * Senders extend this class instead of EmailNotification directly. The base
 * wires the automation row → render → wp_mail → log pipeline so concrete
 * subclasses only need to supply: recipient, subject, content.
 *
 * Concrete subclasses ship in Phases 1.2 onward — see the implementation
 * spec for the per-type breakdown. Phase 1.1 ships only this base class so
 * the dispatcher can be wired and verified end-to-end (with no senders
 * registered the dispatcher is a no-op, which is the intended Phase 1.1
 * behaviour).
 *
 * Subclass contract:
 *   protected function load_context(): bool
 *     Hydrates the sender from $this->row + $this->payload. Return false
 *     when required state is missing (deleted client, missing session, etc.)
 *     and the dispatcher will mark the row 'skipped'.
 *
 *   public function get_recipient(): string
 *   protected function get_subject(): string
 *   protected function get_content(): string
 *
 * Inherited overrides for audit-log fidelity (rule on EmailNotification):
 *   get_notification_type, get_related_id, get_related_type,
 *   get_recipient_user_id.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Automations\Senders;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Notifications\EmailNotification;

abstract class AutomationSender extends EmailNotification {

	/**
	 * The gg_automations row this send is fulfilling.
	 */
	protected object $row;

	/**
	 * Decoded payload from gg_automations.payload, or empty array.
	 *
	 * @var array<string, mixed>
	 */
	protected array $payload = [];

	/**
	 * Label context for the `{class_label_*}` / `{instructor_label_*}`
	 * tokens (rule 124). A sender that knows the class or instructor sets
	 * these in load_context() so a per-Class-Type or per-instructor label
	 * applies; 0 = the studio's global Custom Labels.
	 */
	protected int $label_class_id = 0;

	protected int $label_instructor_id = 0;

	/**
	 * @var array<string, string>|null
	 */
	private ?array $label_token_cache = null;

	final public function __construct( object $row ) {
		$this->row = $row;

		if ( ! empty( $row->payload ) ) {
			$decoded       = json_decode( (string) $row->payload, true );
			$this->payload = is_array( $decoded ) ? $decoded : [];
		}
	}

	/**
	 * Hydrates the sender from $this->row + $this->payload. Override in
	 * subclasses to fetch the related session, package, client, etc.
	 *
	 * Return false to abort the send (dispatcher marks the row 'skipped').
	 * The base implementation always returns true — subclasses with no
	 * additional state can leave it as-is.
	 */
	protected function load_context(): bool {
		return true;
	}

	/**
	 * Public driver invoked by AutomationDispatcher. Wraps load_context()
	 * + send() so the dispatcher does not have to know the sender's
	 * internals.
	 *
	 * @return array{
	 *   ok: bool,
	 *   skipped: bool,
	 *   reason: string,
	 * }
	 */
	final public function dispatch(): array {
		try {
			if ( ! $this->load_context() ) {
				return [
					'ok'      => false,
					'skipped' => true,
					'reason'  => 'context_unavailable',
				];
			}

			$ok = $this->send();

			return [
				'ok'      => $ok,
				'skipped' => false,
				'reason'  => $ok ? '' : 'wp_mail_failed',
			];
		} catch ( \Throwable $e ) {
			return [
				'ok'      => false,
				'skipped' => false,
				'reason'  => $e->getMessage(),
			];
		}
	}

	/**
	 * Default audit-log type matches the automation_type column on the
	 * row, so gg_notifications_log entries align with the queue rows.
	 */
	protected function get_notification_type(): string {
		return (string) ( $this->row->automation_type ?? 'automation' );
	}

	/**
	 * Default audit-log related_id mirrors the row's related_id when set,
	 * otherwise the automation row's own ID. Subclasses override when
	 * they want a different anchor (e.g. session_id rather than booking_id).
	 */
	protected function get_related_id(): int {
		if ( ! empty( $this->row->related_id ) ) {
			return (int) $this->row->related_id;
		}
		return (int) ( $this->row->id ?? 0 );
	}

	protected function get_related_type(): string {
		return (string) ( $this->row->related_type ?? 'automation' );
	}

	/**
	 * Resolves a gg_clients.id to a recipient bundle (email, display
	 * name, WP user ID). Returns null when the client row no longer
	 * exists or has no usable email — load_context() should treat
	 * that as a hard skip.
	 *
	 * Falls back to the gg_clients.email / .name columns when the WP
	 * user has been deleted (orphaned client row, see rule 97).
	 *
	 * @return array{email:string, name:string, user_id:?int}|null
	 */
	protected function resolve_client( int $client_id ): ?array {
		global $wpdb;

		if ( $client_id <= 0 ) {
			return null;
		}

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT c.id, c.user_id, c.email, c.name
				 FROM %i c
				 WHERE c.id = %d",
				DbTables::clients(),
				$client_id
			)
		);

		if ( null === $row ) {
			return null;
		}

		$email     = '';
		$name      = '';
		$wp_user   = null;
		$user_id   = $row->user_id ? (int) $row->user_id : null;

		if ( $user_id ) {
			$wp_user = get_userdata( $user_id );
			if ( $wp_user ) {
				$email = (string) $wp_user->user_email;
				$name  = (string) $wp_user->display_name;
			}
		}

		if ( '' === $email ) {
			$email = (string) ( $row->email ?? '' );
		}
		if ( '' === $name ) {
			$name = (string) ( $row->name ?? '' );
		}

		if ( '' === $email || ! is_email( $email ) ) {
			return null;
		}

		return [
			'email'   => $email,
			'name'    => $name,
			'user_id' => $user_id,
		];
	}

	/**
	 * Pulls the configured subject for an automation type from the same
	 * email.templates.{type}.subject key the existing notifications use,
	 * with placeholder substitution.
	 *
	 * @param array<string, string> $tokens Replacement map: '{key}' => value.
	 */
	protected function template_subject( string $type, string $fallback, array $tokens = [] ): string {
		$stored = (string) \GatherGrove\Booking\Admin\Settings\SettingsManager::get(
			'email.templates.' . $type . '.subject',
			''
		);
		$raw = '' !== $stored ? $stored : $fallback;
		return $this->replace_tokens( $raw, $tokens );
	}

	/**
	 * Pulls the configured body intro for an automation type, with
	 * placeholder substitution. Empty string when the studio has not
	 * customised the template (subclass falls back to its hardcoded
	 * default copy in that case).
	 */
	protected function template_intro( string $type, array $tokens = [] ): string {
		$stored = (string) \GatherGrove\Booking\Admin\Settings\SettingsManager::get(
			'email.templates.' . $type . '.body',
			''
		);
		if ( '' === $stored ) {
			return '';
		}
		return $this->replace_tokens( $stored, $tokens );
	}

	/**
	 * Pulls the configured heading. Empty string returned when not set
	 * — caller should treat empty as "use my hardcoded fallback."
	 *
	 * @param array<string, string> $tokens
	 */
	protected function template_heading( string $type, string $fallback, array $tokens = [] ): string {
		$stored = (string) \GatherGrove\Booking\Admin\Settings\SettingsManager::get(
			'email.templates.' . $type . '.heading',
			''
		);
		$raw = '' !== $stored ? $stored : $fallback;
		return $this->replace_tokens( $raw, $tokens );
	}

	/**
	 * Pulls the configured signoff/closing paragraph.
	 *
	 * @param array<string, string> $tokens
	 */
	protected function template_signoff( string $type, string $fallback, array $tokens = [] ): string {
		$stored = (string) \GatherGrove\Booking\Admin\Settings\SettingsManager::get(
			'email.templates.' . $type . '.signoff',
			''
		);
		$raw = '' !== $stored ? $stored : $fallback;
		return $this->replace_tokens( $raw, $tokens );
	}

	/**
	 * Pulls the configured extra-info / notice block. Empty means the
	 * template should hide the callout. Studios use this for prep
	 * instructions, what-happens-next notes, internal reminders.
	 *
	 * @param array<string, string> $tokens
	 */
	protected function template_extra_info( string $type, string $fallback = '', array $tokens = [] ): string {
		$stored = (string) \GatherGrove\Booking\Admin\Settings\SettingsManager::get(
			'email.templates.' . $type . '.extra_info',
			''
		);
		$raw = '' !== $stored ? $stored : $fallback;
		return $this->replace_tokens( $raw, $tokens );
	}

	/**
	 * Pulls the configured CTA button label.
	 *
	 * @param array<string, string> $tokens
	 */
	protected function template_cta_label( string $type, string $fallback, array $tokens = [] ): string {
		$stored = (string) \GatherGrove\Booking\Admin\Settings\SettingsManager::get(
			'email.templates.' . $type . '.cta_label',
			''
		);
		$raw = '' !== $stored ? $stored : $fallback;
		return $this->replace_tokens( $raw, $tokens );
	}

	/**
	 * Pulls the configured CTA URL override. Empty / blank stored value
	 * returns the supplied dynamic fallback URL — most senders pass a
	 * smart default like the schedule page or virtual meeting link.
	 */
	protected function template_cta_url( string $type, string $fallback ): string {
		$stored = (string) \GatherGrove\Booking\Admin\Settings\SettingsManager::get(
			'email.templates.' . $type . '.cta_url',
			''
		);
		return '' !== $stored ? $stored : $fallback;
	}

	/**
	 * Replaces `{token}` placeholders. The studio's vocabulary tokens
	 * ({@see EmailNotification::label_tokens()} — `{class_label_*}`,
	 * `{instructor_label_*}`, `{service_label_*}`, `{studio_label_*}`,
	 * `{the_studio}` …) are always available underneath the sender's own
	 * tokens, so every default and every studio-edited field of every
	 * automation can say "{class_label_plural_lower}" and follow a rename
	 * (rule 124). A sender's own token of the same name wins.
	 *
	 * @param array<string, string> $tokens
	 */
	protected function replace_tokens( string $text, array $tokens ): string {
		if ( '' === $text || ! str_contains( $text, '{' ) ) {
			return $text;
		}
		$tokens += $this->automation_label_tokens();
		return str_replace( array_keys( $tokens ), array_values( $tokens ), $text );
	}

	/**
	 * The label tokens for this send, resolved once per sender instance with
	 * the sender's class / instructor context (per-Class-Type and
	 * per-instructor overrides apply when the sender knows them).
	 *
	 * @return array<string, string>
	 */
	private function automation_label_tokens(): array {
		if ( null === $this->label_token_cache ) {
			$this->label_token_cache = $this->label_tokens( $this->label_class_id, $this->label_instructor_id );
		}
		return $this->label_token_cache;
	}

	/**
	 * Resolves a ggrove_instructor CPT ID to a recipient bundle. Mirrors the
	 * lookup used by InstructorBookingEmail / SubstituteAssignedEmail —
	 * gg_instructor_email meta first, then linked WP user via
	 * gg_instructor_user_id.
	 *
	 * @return array{email:string, name:string, user_id:?int}|null
	 */
	protected function resolve_instructor( int $instructor_post_id ): ?array {
		if ( $instructor_post_id <= 0 ) {
			return null;
		}

		$post = get_post( $instructor_post_id );
		if ( ! $post ) {
			return null;
		}

		$email   = (string) get_post_meta( $instructor_post_id, 'gg_instructor_email', true );
		$user_id = null;

		if ( '' === $email ) {
			$user_id_meta = (int) get_post_meta( $instructor_post_id, 'gg_instructor_user_id', true );
			if ( $user_id_meta > 0 ) {
				$user = get_userdata( $user_id_meta );
				if ( $user ) {
					$email   = (string) $user->user_email;
					$user_id = $user_id_meta;
				}
			}
		}

		if ( '' === $email || ! is_email( $email ) ) {
			return null;
		}

		return [
			'email'   => $email,
			'name'    => (string) $post->post_title,
			'user_id' => $user_id,
		];
	}

	/**
	 * Resolves the configured admin-alert recipients to a deduplicated
	 * list of valid email addresses. Falls back through:
	 *   notifications.admin_alert_recipients  (comma-separated)
	 *     → notifications.from_email
	 *     → site admin_email
	 *
	 * Returns empty array if nothing valid is configured — caller should
	 * skip the send.
	 *
	 * @return string[]
	 */
	protected function resolve_admin_recipients(): array {
		$raw = (string) \GatherGrove\Booking\Admin\Settings\SettingsManager::get(
			'notifications.admin_alert_recipients',
			''
		);

		if ( '' === trim( $raw ) ) {
			$raw = (string) \GatherGrove\Booking\Admin\Settings\SettingsManager::get(
				'notifications.from_email',
				(string) get_bloginfo( 'admin_email' )
			);
		}

		if ( '' === trim( $raw ) ) {
			return [];
		}

		$candidates = array_map( 'trim', explode( ',', $raw ) );
		$valid      = [];

		foreach ( $candidates as $candidate ) {
			$candidate = sanitize_email( $candidate );
			if ( '' !== $candidate && is_email( $candidate ) ) {
				$valid[ strtolower( $candidate ) ] = $candidate;
			}
		}

		return array_values( $valid );
	}
}
