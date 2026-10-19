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

use GatherGrove\Booking\Automations\AutomationType;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Notifications\EmailNotification;
use GatherGrove\Booking\Services\ClientService;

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

	/**
	 * Why load_context() said no, when a sender knows (rule 180):
	 * `filled`, `session_not_scheduled`, … — recorded as the row's skip
	 * reason instead of the catch-all `context_unavailable`.
	 */
	protected string $skip_reason = '';

	/**
	 * Plain words for each skip reason a row can carry, for any screen that
	 * shows why an automation did not go out.
	 *
	 * @return array<string, string>
	 */
	public static function skip_reason_labels(): array {
		return [
			'context_unavailable'      => __( 'Nothing to send any more', 'gather-grove-booking' ),
			'filled'                   => __( 'Filled up — no alert needed', 'gather-grove-booking' ),
			'session_not_scheduled'    => __( 'The class was cancelled or removed', 'gather-grove-booking' ),
			'no_minimum'               => __( 'The class no longer has a minimum', 'gather-grove-booking' ),
			'no_recipients'            => __( 'Nobody to send it to', 'gather-grove-booking' ),
			'opted_out'                => __( 'Unsubscribed from marketing email', 'gather-grove-booking' ),
			'marketing_opt_out'        => __( 'Turned off marketing email', 'gather-grove-booking' ),
			'suppressed'               => __( 'This address can’t get marketing email (unsubscribed, reported as spam or bounced)', 'gather-grove-booking' ),
			'no_postal_address'        => \GatherGrove\Booking\Notifications\MarketingMail::no_address_message(),
			'client_preference_off'    => __( 'Turned this email off', 'gather-grove-booking' ),
			'covered'                  => __( 'Sent by Pulse instead', 'gather-grove-booking' ),
			'disabled'                 => __( 'Switched off', 'gather-grove-booking' ),
			'frequency_cap'            => __( 'Held back by the email frequency limit', 'gather-grove-booking' ),
			'paused_too_long'          => __( 'Marketing was paused too long', 'gather-grove-booking' ),
			'suppressed_via_transient' => __( 'Stopped by a staff action', 'gather-grove-booking' ),
			'no_sender_registered'     => __( 'Not available on this plan', 'gather-grove-booking' ),
			'already_paid'             => __( 'Already paid ahead', 'gather-grove-booking' ),
			'payment_on_its_way'       => __( 'A bank payment is already on its way', 'gather-grove-booking' ),
			'nothing_due'              => __( 'Nothing left to pay', 'gather-grove-booking' ),
			'billed_to_member_account' => __( "Billed to the member's own account, not this payer's", 'gather-grove-booking' ),
			'tuition_notice_replaces'  => __( 'The "payment due soon" email covers this one', 'gather-grove-booking' ),
		];
	}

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
	 * `$before_send` (1.206.0, rule 176) runs after load_context() — once the
	 * recipient is known — and before anything is rendered or mailed. It
	 * returns null to let the send go ahead, or a result array to stop here
	 * (the dispatcher's frequency-limit gate returns `deferred` => true).
	 *
	 * @param (callable(AutomationSender): (array<string, mixed>|null))|null $before_send
	 *
	 * @return array{
	 *   ok: bool,
	 *   skipped: bool,
	 *   reason: string,
	 *   deferred?: bool,
	 *   email_sent?: bool,
	 * }
	 */
	final public function dispatch( ?callable $before_send = null ): array {
		try {
			if ( ! $this->load_context() ) {
				return [
					'ok'      => false,
					'skipped' => true,
					'reason'  => '' !== $this->skip_reason ? $this->skip_reason : 'context_unavailable',
				];
			}

			if ( null !== $before_send ) {
				$verdict = $before_send( $this );
				if ( is_array( $verdict ) ) {
					return $verdict + [
						'ok'      => false,
						'skipped' => false,
						'reason'  => '',
					];
				}
			}

			$ok       = $this->send();
			$channels = $this->last_channels();

			// Neither channel allowed (rule 188) — a skip, never a retry.
			if ( ! $ok && $channels['skipped'] ) {
				return [
					'ok'         => false,
					'skipped'    => true,
					'reason'     => \GatherGrove\Booking\Services\ClientChannels::REASON_PREFS_OFF,
					'email_sent' => false,
				];
			}

			return [
				'ok'         => $ok,
				'skipped'    => false,
				'reason'     => $ok ? '' : 'wp_mail_failed',
				// Only an email counts toward the suite's weekly limit. A
				// sender that replaced send() outright never planned
				// channels: its answer is the email's.
				'email_sent' => [] === $channels['planned'] ? $ok : $channels['email'],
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
	 * One In-account row per queue row (rule 188): a retried row never adds
	 * a second.
	 */
	protected function inbox_dedupe_key( string $id, int $user_id, string $title, string $body ): string {
		$row_id = (int) ( $this->row->id ?? 0 );
		return $row_id > 0 ? 'automation:' . $row_id . ':u' . $user_id : parent::inbox_dedupe_key( $id, $user_id, $title, $body );
	}

	/**
	 * The recipient's WP user id, for callers outside the class hierarchy
	 * (the dispatcher's frequency-limit context). Null for guests.
	 */
	final public function recipient_user_id(): ?int {
		return $this->get_recipient_user_id();
	}

	/**
	 * A marketing automation goes out as marketing (rule 180, G5); every
	 * other automation is operational.
	 */
	protected function mail_purpose(): string {
		return AutomationType::is_marketing( $this->get_notification_type() ) ? 'marketing' : 'transactional';
	}

	/**
	 * The client the row is about — the fallback for a guest recipient's
	 * unsubscribe link.
	 */
	protected function marketing_client_id(): int {
		return (int) ( $this->row->client_id ?? 0 );
	}

	/**
	 * The queue row, on the unsubscribe link (`booking_automation:<id>`).
	 */
	protected function marketing_source(): string {
		return 'booking_automation:' . (int) ( $this->row->id ?? 0 );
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
	 * Resolves who should RECEIVE a message about a client's package or
	 * membership — the member themselves when they have an address, else the
	 * household payer.
	 *
	 * 🔑 A login-less dependent (a child on a family studio) has a name but no
	 * email, so resolve_client() returns null for them and every package /
	 * membership reminder about them skipped as `context_unavailable` — the
	 * parent paying for it never heard a thing. The payer is who a renewal,
	 * grace or rate message is really for anyway (the same edge that drives
	 * Stripe customer resolution — ClientService::household_payer_client_id()).
	 *
	 * ⚠️ Own address first, payer second — the same order as
	 * ClientService::deliverable_email(). Asking for the payer first would
	 * send a LINKED ADULT's own membership mail to the household owner.
	 *
	 * Kept separate from resolve_client() on purpose: the roster and other
	 * callers want the member's own identity, never the parent's.
	 *
	 * `name` is the recipient's (for "Hi {client_name}"); `member_name` is
	 * always the member's own, so the message can say who it is about.
	 *
	 * @return array{email:string, name:string, user_id:?int, member_name:string}|null
	 */
	protected function resolve_package_recipient( int $client_id ): ?array {
		$own = $this->resolve_client( $client_id );
		if ( null !== $own ) {
			return $own + [ 'member_name' => $own['name'] ];
		}

		$payer_id = ClientService::household_payer_client_id( $client_id );
		if ( $payer_id <= 0 || $payer_id === $client_id ) {
			return null;
		}

		$payer = $this->resolve_client( $payer_id );
		if ( null === $payer ) {
			return null;
		}

		return $payer + [ 'member_name' => ClientService::display_name( $client_id ) ];
	}

	/**
	 * Who should receive a BILLING message about a client's membership (Rob,
	 * 2026-10-06): the household payer for a child — with or without a login
	 * of their own — via ClientService::billing_contact_client_id(); the
	 * member otherwise. Falls back to resolve_package_recipient() when the
	 * payer has no usable address.
	 *
	 * For renewal, grace, rate and tuition messages — what is owed and when.
	 * Package-use notices (expiring, completed) stay on
	 * resolve_package_recipient(): they are about the child's classes.
	 *
	 * Pass the membership ROW (1.239.0) where there is one, so the answer is
	 * `ClientService::billing_contact_for_membership()` — who pays for THAT
	 * membership (docs/household-payer-billing-spec.md §3.5).
	 *
	 * @param int|object $membership gg_client_packages row, or the holder's gg_clients.id.
	 * @return array{email:string, name:string, user_id:?int, member_name:string}|null
	 */
	protected function resolve_billing_recipient( int|object $membership ): ?array {
		$client_id = is_object( $membership ) ? (int) ( $membership->client_id ?? 0 ) : $membership;
		$contact   = is_object( $membership )
			? ClientService::billing_contact_for_membership( $membership )
			: ClientService::billing_contact_client_id( $client_id );
		if ( $contact > 0 && $contact !== $client_id ) {
			$payer = $this->resolve_client( $contact );
			if ( null !== $payer ) {
				return $payer + [ 'member_name' => ClientService::display_name( $client_id ) ];
			}
		}

		return $this->resolve_package_recipient( $client_id );
	}

	/**
	 * Leads a details table with who the message is about when that is not
	 * the reader — a parent with two children on memberships needs to know
	 * which one "your membership renews" means. A no-op when the member is
	 * reading about themselves, so single-adult studios see no change.
	 *
	 * @param array<int, array{label:string, value:string}> $details
	 * @return array<int, array{label:string, value:string}>
	 */
	protected function with_member_detail( array $details, string $member_name, string $recipient_name ): array {
		if ( '' === $member_name || $member_name === $recipient_name ) {
			return $details;
		}

		array_unshift( $details, [ 'label' => __( 'For', 'gather-grove-booking' ), 'value' => $member_name ] );
		return $details;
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
