<?php
/**
 * How each client message reaches a client: by email, in their account
 * (the portal Inbox), or both (rule 188).
 *
 * Rob, 2026-10-05: every client-facing message has two channels — Email and
 * In-account. The client chooses per category × channel (with a per-message
 * drill-down); the studio sets the default for each cell and may lock it on
 * or off; a short list of ESSENTIAL emails is always emailed.
 *
 * 🔑 **ONE resolver.** Every send path asks {@see allows()} — the seam in
 * `EmailNotification::send()` (so transactional, automation, account-update
 * and course/seat/invoice emails all ask it without a line of their own),
 * the automation dispatcher and scheduler, and the in-app notifiers that
 * write their own bell rows. Nothing else reads `gg_clients.notification_prefs`.
 *
 * Resolution order for ( client, message, channel ):
 *   1. not a client message (staff / unknown) → email yes, inbox no;
 *   2. an essential message's EMAIL → yes, always ({@see essentials()});
 *   3. the studio's lock for the category × channel → on / off;
 *   4. News & offers by email → the client's marketing consent (rule 180 —
 *      MarketingConsent: Booking's flag AND core's consent) must allow it;
 *   5. the client's own choice for that message, else for its category;
 *   6. the studio's default for the category × channel (on unless set off).
 *
 * Storage — `gg_clients.notification_prefs` (JSON), version 2:
 *   { "v": 2,
 *     "categories": { "<category>": { "email": bool, "inbox": bool } },
 *     "messages":   { "<message id>": { "email": bool, "inbox": bool } } }
 * Read backward-compatibly: a stored value without `v` is the pre-1.234
 * per-type map `{ "<automation type>": bool }`, which means that message's
 * EMAIL channel. Rows are rewritten in the new shape the next time the
 * client saves — a lazy migration, nothing runs on upgrade.
 *
 * Channels are a list, not a pair: adding SMS later means a CHANNELS entry,
 * a label and a sender — the storage, the studio grid and the resolver take
 * any channel in the list.
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Automations\AutomationType;
use GatherGrove\Booking\Automations\MessageCatalog;
use GatherGrove\Booking\Automations\MessageHandshake;
use GatherGrove\Booking\Models\DbTables;

final class ClientChannels {

	public const EMAIL = 'email';
	public const INBOX = 'inbox';

	/** Every channel a client message can use. SMS would be added here. */
	public const CHANNELS = array( self::EMAIL, self::INBOX );

	/** Storage version written into `notification_prefs`. */
	public const PREFS_VERSION = 2;

	/** Studio cell modes (Settings → Notifications → client channels). */
	public const MODE_ON       = 'on';
	public const MODE_OFF      = 'off';
	public const MODE_LOCK_ON  = 'lock_on';
	public const MODE_LOCK_OFF = 'lock_off';

	/** Category of every marketing automation; its email cell is the marketing opt-in. */
	public const NEWS = 'news';

	/** Skip reason logged when neither channel may carry a message. */
	public const REASON_PREFS_OFF = 'client_preference_off';

	/** Why a channel was not used: the studio locked it off for the category. */
	public const REASON_STUDIO_LOCK = 'studio_lock';

	/** Why a channel was not used: the studio's default is off and the client never chose. */
	public const REASON_STUDIO_DEFAULT_OFF = 'studio_default_off';

	/** Why a channel was not used: News & offers without marketing consent (rule 180). */
	public const REASON_NO_CONSENT = 'no_consent';

	/** Why the In-account copy was not written: the recipient cannot sign in. */
	public const REASON_NO_ACCOUNT = 'no_account';

	/** Why a channel was not used: staff chose "Don't email the client" (AccountNotice). */
	public const REASON_STAFF_SILENT = 'staff_chose_silent';

	/**
	 * The account notices (rule 187) — their own row, "Account changes".
	 */
	private const ACCOUNT_CHANGES = array(
		'booking_late_cancelled',
		'refund_issued',
		'credit_adjusted',
		'sessions_adjusted',
		'invoice_voided',
		'membership_cancelled',
	);

	/** Topic slug (MessageCatalog) → client category. */
	private const TOPIC_TO_CATEGORY = array(
		'bookings'    => 'bookings',
		'courses'     => 'bookings',
		'waitlist'    => 'bookings',
		'closures'    => 'bookings',
		'payments'    => 'payments',
		'memberships' => 'memberships',
		'account'     => 'account',
	);

	/**
	 * THE essentials list — messages that are always emailed (their
	 * In-account copy can still be turned off). message id → reason kind.
	 */
	private const ESSENTIAL_EMAIL = array(
		// Sign-in and account security: the email IS the link.
		'password_reset'             => 'security',
		'email_changed'              => 'security',
		'magic_link'                 => 'security',
		'email_verification'         => 'security',
		'guest_account_welcome'      => 'security',
		'household_invite'           => 'security',
		'course_free_claim'          => 'security',
		// Receipts, refunds and payment confirmations.
		'booking_purchase_receipt'   => 'receipt',
		'purchase_receipt'           => 'receipt',
		'invoice'                    => 'receipt',
		'invoice_receipt'            => 'receipt',
		'refund_issued'              => 'receipt',
		'gift_card'                  => 'receipt',
		'course_balance_due'         => 'receipt',
		'course_balance_refunded'    => 'receipt',
		'seats_charge_resolved'      => 'receipt',
		// Booking, enrollment and purchase confirmations.
		'booking_confirmed'          => 'confirmation',
		'appointment_confirmed'      => 'confirmation',
		'enrollment_confirmed'       => 'confirmation',
		'seats_added'                => 'confirmation',
		'guest_seat'                 => 'confirmation',
		// Tuition bills and their reminders (Rob, 2026-10-06): money a family
		// owes on a date is not something to opt out of by email.
		'membership_tuition_ready'    => 'billing',
		'membership_invoice_due_soon' => 'billing',
		'membership_late_fee_warning' => 'billing',
		'membership_late_fee_applied' => 'billing',
		// Legally required.
		'waiver_reminder'            => 'legal',
		'document_expiry_reminder'   => 'legal',
		// Must-know changes (AutomationType force_send, and a moved appointment).
		'session_changed'            => 'changes',
		'appointment_rescheduled'    => 'changes',
		'membership_grace_ending'    => 'changes',
		'membership_grace_expired'   => 'changes',
		// Cancellations (Rob, 2026-10-05): a cancelled booking, class,
		// course or closure is never something a client opts out of by email.
		'booking_cancelled'          => 'cancellation',
		'booking_rejected'           => 'cancellation',
		'booking_late_cancelled'     => 'cancellation',
		'session_cancelled'          => 'cancellation',
		'waitlist_session_cancelled' => 'cancellation',
		'enrollment_cancelled'       => 'cancellation',
		'closure_notice'             => 'cancellation',
		'closure_notice_waitlist'    => 'cancellation',
		'closure_reminder'           => 'cancellation',
		'closure_reopened'           => 'cancellation',
		// A message from the instructor about a class the client booked.
		'instructor_message'         => 'instructor',
	);

	/**
	 * URGENT messages — time-critical news about something the client is
	 * booked on or owes: cancellations, closures, moved sessions/appointments,
	 * and the late-fee warning (pay today or be charged).
	 * Every one is also essential (always emailed).
	 *
	 * 🔑 For the future SMS channel (not built): when an `sms` channel is
	 * added to CHANNELS, an urgent message defaults ON by SMS for a client
	 * who has given SMS consent (`gg_clients.sms_opt_in = 1`) and OFF for
	 * everyone else; non-urgent messages default OFF by SMS. Nothing reads
	 * this list today except {@see is_urgent()}.
	 */
	public const URGENT = array(
		'booking_cancelled',
		'booking_rejected',
		'booking_late_cancelled',
		'session_cancelled',
		'waitlist_session_cancelled',
		'enrollment_cancelled',
		'closure_notice',
		'closure_notice_waitlist',
		'closure_reminder',
		'closure_reopened',
		'session_changed',
		'appointment_rescheduled',
		// Pay today or a late fee is added tomorrow (Rob, 2026-10-06).
		'membership_late_fee_warning',
	);

	/**
	 * Messages whose In-account copy is NOT the email's: a notifier of its
	 * own writes that moment's bell row (under the same In-account choice),
	 * so the email adds none. message id → the class that writes it.
	 */
	private const SEPARATE_INBOX = array(
		'birthday_greeting'     => 'BirthdayInAppNotifier',
		'milestone_class_count' => 'MilestoneInAppNotifier',
	);

	/**
	 * Depth of the current batch (decide() / view()); the row cache below
	 * is only used inside one, so a later call always reads fresh.
	 *
	 * @var int
	 */
	private static int $batch = 0;

	/**
	 * Cache of decoded client rows for the current batch, keyed by
	 * gg_clients.id.
	 *
	 * @var array<int, array{user_id:int, prefs:array{categories:array<string, array<string, bool>>, messages:array<string, array<string, bool>>}}|null>
	 */
	private static array $cache = array();

	private function __construct() {
	}

	// ── Vocabulary ───────────────────────────────────────────────────────────

	/**
	 * Channel labels, keyed by channel.
	 *
	 * @return array<string, string>
	 */
	public static function channel_labels(): array {
		return array(
			self::EMAIL => __( 'Email', 'gather-grove-booking' ),
			self::INBOX => __( 'In your account', 'gather-grove-booking' ),
		);
	}

	/**
	 * The client's categories, in display order.
	 *
	 * @return array<string, array{label:string, description:string}>
	 */
	public static function categories(): array {
		return array(
			'bookings'        => array(
				'label'       => __( 'Bookings & reminders', 'gather-grove-booking' ),
				'description' => __( 'Confirmations, reminders, waitlist spots, courses, and anything about a class you booked.', 'gather-grove-booking' ),
			),
			'payments'        => array(
				'label'       => __( 'Payments & receipts', 'gather-grove-booking' ),
				'description' => __( 'Receipts, invoices, gift cards and balances due.', 'gather-grove-booking' ),
			),
			'account_changes' => array(
				'label'       => __( 'Account changes', 'gather-grove-booking' ),
				'description' => __( 'When the studio refunds you, changes your credit or sessions, marks a late cancel or voids a bill.', 'gather-grove-booking' ),
			),
			'memberships'     => array(
				'label'       => __( 'Memberships & passes', 'gather-grove-booking' ),
				'description' => __( 'Membership approvals and renewals, packs about to expire, and payment problems.', 'gather-grove-booking' ),
			),
			'account'         => array(
				'label'       => __( 'Sign-in & your account', 'gather-grove-booking' ),
				'description' => __( 'Sign-in links, password resets, household invitations and waiver reminders.', 'gather-grove-booking' ),
			),
			self::NEWS        => array(
				'label'       => __( 'News & offers', 'gather-grove-booking' ),
				'description' => __( 'Class follow-ups, milestones and birthday notes, offers and new-class announcements.', 'gather-grove-booking' ),
			),
		);
	}

	/**
	 * Why an essential email is always sent, keyed by reason kind.
	 *
	 * @return array<string, string>
	 */
	public static function essential_reasons(): array {
		return array(
			'security'     => __( 'Sign-in and account-security links always go by email.', 'gather-grove-booking' ),
			'receipt'      => __( 'Receipts, refunds and payment notices always go by email.', 'gather-grove-booking' ),
			'confirmation' => __( 'Booking and purchase confirmations always go by email.', 'gather-grove-booking' ),
			'billing'      => __( 'Bills, payment reminders and late fees always go by email.', 'gather-grove-booking' ),
			'legal'        => __( 'Waiver and policy notices always go by email.', 'gather-grove-booking' ),
			'changes'      => __( 'Changes to something you booked or pay for always go by email.', 'gather-grove-booking' ),
			'cancellation' => __( 'Cancellations and closures always go by email, so you never miss one.', 'gather-grove-booking' ),
			'instructor'   => __( 'Messages from your instructor about a class you booked always go by email.', 'gather-grove-booking' ),
		);
	}

	/**
	 * The essentials list: message id → the one-line reason it is always
	 * emailed.
	 *
	 * @return array<string, string>
	 */
	public static function essentials(): array {
		$reasons = self::essential_reasons();
		$out     = array();
		foreach ( self::ESSENTIAL_EMAIL as $id => $kind ) {
			$out[ $id ] = $reasons[ $kind ] ?? '';
		}
		return $out;
	}

	/** Whether this channel of this message can never be turned off. */
	public static function is_essential( string $id, string $channel = self::EMAIL ): bool {
		return self::EMAIL === $channel && isset( self::ESSENTIAL_EMAIL[ $id ] );
	}

	/** Whether this message is urgent (see URGENT — for the future SMS channel). */
	public static function is_urgent( string $id ): bool {
		return in_array( $id, self::URGENT, true );
	}

	/** The one-line "always emailed" reason, '' for a message that is not essential. */
	public static function essential_reason( string $id ): string {
		return self::essentials()[ $id ] ?? '';
	}

	/**
	 * Whether sending this message writes its own In-account copy (false
	 * for a message whose bell row comes from a notifier of its own).
	 */
	public static function mirrors_to_inbox( string $id ): bool {
		return self::is_client_message( $id ) && ! isset( self::SEPARATE_INBOX[ $id ] );
	}

	/** Whether `$channel` is one Booking knows. */
	public static function is_channel( string $channel ): bool {
		return in_array( $channel, self::CHANNELS, true );
	}

	/** Whether this message goes to a client (not the studio's own people). */
	public static function is_client_message( string $id ): bool {
		return MessageCatalog::exists( $id ) && 'members' === MessageCatalog::audience( $id );
	}

	/**
	 * The client category a message sits in, '' when it is not a client
	 * message.
	 */
	public static function category_for( string $id ): string {
		if ( ! self::is_client_message( $id ) ) {
			return '';
		}
		if ( MessageCatalog::GROUP_MARKETING === MessageCatalog::group( $id ) ) {
			return self::NEWS;
		}
		if ( in_array( $id, self::ACCOUNT_CHANGES, true ) ) {
			return 'account_changes';
		}
		return self::TOPIC_TO_CATEGORY[ MessageCatalog::topic_slug( $id ) ] ?? 'bookings';
	}

	/**
	 * The client messages in a category, in registration order. With
	 * `$sent_only`, messages the studio has switched off (or a paused
	 * automation) are left out — nobody would get them anyway.
	 *
	 * @return list<string>
	 */
	public static function messages_in( string $category, bool $sent_only = false ): array {
		$out = array();
		foreach ( MessageCatalog::ids() as $id ) {
			if ( self::category_for( $id ) !== $category ) {
				continue;
			}
			if ( $sent_only && ! self::studio_sends( $id ) ) {
				continue;
			}
			$out[] = $id;
		}
		return $out;
	}

	/** A message's label, for the client's drill-down. */
	public static function message_label( string $id ): string {
		$meta = AutomationType::get( $id );
		if ( null !== $meta ) {
			return (string) $meta['label'];
		}
		$label = (string) ( MessageHandshake::transactional()[ $id ] ?? $id );
		return trim( (string) preg_replace( '/\s*\((client)\)$/i', '', $label ) );
	}

	/** Whether the studio sends this message at all (its own on/off switch). */
	private static function studio_sends( string $id ): bool {
		if ( AutomationType::exists( $id ) ) {
			return MessageHandshake::automation_enabled( $id );
		}
		return MessageHandshake::transactional_enabled( $id );
	}

	// ── The studio's defaults and locks ──────────────────────────────────────

	/**
	 * The modes a studio may pick for one cell. News by email follows each
	 * client's own marketing choice — a studio may switch it off for
	 * everyone, never force it on (consent, rule 180).
	 *
	 * @return list<string>
	 */
	public static function allowed_modes( string $category, string $channel ): array {
		if ( self::NEWS === $category ) {
			return array( self::MODE_ON, self::MODE_LOCK_OFF );
		}
		return array( self::MODE_ON, self::MODE_OFF, self::MODE_LOCK_ON, self::MODE_LOCK_OFF );
	}

	/**
	 * Labels for the studio's cell modes.
	 *
	 * @return array<string, string>
	 */
	public static function mode_labels( string $category = '', string $channel = '' ): array {
		if ( self::NEWS === $category && self::EMAIL === $channel ) {
			return array(
				self::MODE_ON       => __( 'Each client chooses (their news sign-up)', 'gather-grove-booking' ),
				self::MODE_LOCK_OFF => __( 'Never — locked off', 'gather-grove-booking' ),
			);
		}
		if ( self::NEWS === $category ) {
			return array(
				self::MODE_ON       => __( 'Each client chooses (starts on only if they signed up for news)', 'gather-grove-booking' ),
				self::MODE_LOCK_OFF => __( 'Never — locked off', 'gather-grove-booking' ),
			);
		}
		return array(
			self::MODE_ON       => __( 'On — client can turn off', 'gather-grove-booking' ),
			self::MODE_OFF      => __( 'Off — client can turn on', 'gather-grove-booking' ),
			self::MODE_LOCK_ON  => __( 'Always — locked on', 'gather-grove-booking' ),
			self::MODE_LOCK_OFF => __( 'Never — locked off', 'gather-grove-booking' ),
		);
	}

	/** The studio's mode for one cell (default: on). */
	public static function studio_mode( string $category, string $channel ): string {
		$stored = SettingsManager::get( 'notifications.client_channels', array() );
		$mode   = is_array( $stored ) ? (string) ( $stored[ $category ][ $channel ] ?? '' ) : '';
		return in_array( $mode, self::allowed_modes( $category, $channel ), true ) ? $mode : self::MODE_ON;
	}

	/**
	 * Every cell's studio mode.
	 *
	 * @return array<string, array<string, string>>
	 */
	public static function studio_modes(): array {
		$out = array();
		foreach ( array_keys( self::categories() ) as $category ) {
			foreach ( self::CHANNELS as $channel ) {
				$out[ $category ][ $channel ] = self::studio_mode( $category, $channel );
			}
		}
		return $out;
	}

	/**
	 * Cleans the studio grid for storage. Unknown categories / channels are
	 * dropped; a mode a cell may not take becomes `on`.
	 *
	 * @param mixed $input `{ category: { channel: mode } }`.
	 * @return array<string, array<string, string>>
	 */
	public static function sanitize_studio( mixed $input ): array {
		$out   = array();
		$input = is_array( $input ) ? $input : array();
		foreach ( array_keys( self::categories() ) as $category ) {
			foreach ( self::CHANNELS as $channel ) {
				$mode                         = isset( $input[ $category ] ) && is_array( $input[ $category ] )
					? sanitize_key( (string) ( $input[ $category ][ $channel ] ?? '' ) )
					: '';
				$out[ $category ][ $channel ] = in_array( $mode, self::allowed_modes( $category, $channel ), true ) ? $mode : self::MODE_ON;
			}
		}
		return $out;
	}

	/** Whether the studio locked this cell (the client cannot change it). */
	public static function studio_locked( string $category, string $channel ): bool {
		return in_array( self::studio_mode( $category, $channel ), array( self::MODE_LOCK_ON, self::MODE_LOCK_OFF ), true );
	}

	// ── The resolver ─────────────────────────────────────────────────────────

	/**
	 * May `$id` reach this client on `$channel`? THE question — every send
	 * path asks it (see the class docblock for the order).
	 *
	 * @param int $client_id gg_clients.id, 0 when the recipient has no client
	 *                       row (studio defaults alone then decide).
	 */
	public static function allows( int $client_id, string $id, string $channel ): bool {
		return null === self::resolve( $client_id, $id, $channel );
	}

	/**
	 * Why `$id` may NOT reach this client on `$channel` — one of the REASON_*
	 * slugs — or null when it may. The same order as {@see allows()} (which
	 * is this, answered as a bool), so the message log's "skipped: why"
	 * can never disagree with the decision it explains.
	 *
	 * A channel that is not in {@see CHANNELS}, or the In-account copy of
	 * staff / unregistered mail, answers `not_a_channel` — nothing a send
	 * reports.
	 */
	public static function why_not( int $client_id, string $id, string $channel ): ?string {
		return self::resolve( $client_id, $id, $channel );
	}

	/**
	 * The resolver itself: null = allowed, else the reason it is not.
	 */
	private static function resolve( int $client_id, string $id, string $channel ): ?string {
		if ( ! self::is_channel( $channel ) ) {
			return 'not_a_channel';
		}
		if ( ! self::is_client_message( $id ) ) {
			// Staff and unregistered mail: email as always, no inbox copy.
			return self::EMAIL === $channel ? null : 'not_a_channel';
		}
		if ( self::is_essential( $id, $channel ) ) {
			return null;
		}
		// No sign-in, no account to put it in.
		if ( self::INBOX === $channel && $client_id > 0 && self::user_id_for_client( $client_id ) <= 0 ) {
			return self::REASON_NO_ACCOUNT;
		}

		$category = self::category_for( $id );
		$mode     = self::studio_mode( $category, $channel );
		if ( self::MODE_LOCK_OFF === $mode ) {
			return self::REASON_STUDIO_LOCK;
		}
		if ( self::MODE_LOCK_ON === $mode && self::NEWS !== $category ) {
			return null;
		}

		if ( self::NEWS === $category && self::EMAIL === $channel && $client_id > 0
			&& null !== MarketingConsent::skip_reason_for_client( $client_id ) ) {
			return self::REASON_NO_CONSENT;
		}

		$prefs = self::prefs_for( $client_id );
		if ( isset( $prefs['messages'][ $id ][ $channel ] ) ) {
			return $prefs['messages'][ $id ][ $channel ] ? null : self::REASON_PREFS_OFF;
		}
		if ( isset( $prefs['categories'][ $category ][ $channel ] ) ) {
			return $prefs['categories'][ $category ][ $channel ] ? null : self::REASON_PREFS_OFF;
		}
		// News & offers In-account starts where the client's marketing
		// consent is: signed up → on, not → off (until they tick it).
		if ( self::NEWS === $category && $client_id > 0 ) {
			return self::news_subscribed( $client_id ) ? null : self::REASON_NO_CONSENT;
		}
		return self::MODE_OFF !== $mode ? null : self::REASON_STUDIO_DEFAULT_OFF;
	}

	/**
	 * Every channel's answer for one message.
	 *
	 * @return array<string, bool> channel → allowed.
	 */
	public static function decide( int $client_id, string $id ): array {
		$out = array();
		foreach ( self::decide_with_reasons( $client_id, $id ) as $channel => $reason ) {
			$out[ $channel ] = null === $reason;
		}
		return $out;
	}

	/**
	 * Every channel's answer for one message, with the reason a channel is
	 * not allowed (null = allowed). One prefs read for all channels.
	 *
	 * @return array<string, ?string> channel → null | REASON_* slug.
	 */
	public static function decide_with_reasons( int $client_id, string $id ): array {
		$out = array();
		self::begin();
		try {
			foreach ( self::CHANNELS as $channel ) {
				$out[ $channel ] = self::resolve( $client_id, $id, $channel );
			}
		} finally {
			self::end();
		}
		return $out;
	}

	/**
	 * A category-level answer, for an in-app notice with no message of its
	 * own (MembershipGraceInAppNotifier's "payment didn't go through").
	 */
	public static function allows_category( int $client_id, string $category, string $channel ): bool {
		if ( ! self::is_channel( $channel ) || ! isset( self::categories()[ $category ] ) ) {
			return false;
		}
		$mode = self::studio_mode( $category, $channel );
		if ( self::MODE_LOCK_OFF === $mode ) {
			return false;
		}
		if ( self::MODE_LOCK_ON === $mode ) {
			return true;
		}
		$prefs = self::prefs_for( $client_id );
		if ( isset( $prefs['categories'][ $category ][ $channel ] ) ) {
			return $prefs['categories'][ $category ][ $channel ];
		}
		return self::MODE_OFF !== $mode;
	}

	/** The gg_clients.id behind a WP user, 0 for none. */
	public static function client_id_for_user( int $user_id ): int {
		global $wpdb;
		if ( $user_id <= 0 ) {
			return 0;
		}
		return (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT id FROM %i WHERE user_id = %d ORDER BY id ASC LIMIT 1', DbTables::clients(), $user_id )
		);
	}

	/** The gg_clients.id with this email (no WP account needed), 0 for none. */
	public static function client_id_for_email( string $email ): int {
		global $wpdb;
		$email = strtolower( trim( $email ) );
		if ( '' === $email ) {
			return 0;
		}
		return (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT id FROM %i WHERE LOWER( email ) = %s ORDER BY ( user_id IS NULL ), id ASC LIMIT 1', DbTables::clients(), $email )
		);
	}

	/** The WP user id on a client row, 0 for none. */
	public static function user_id_for_client( int $client_id ): int {
		$row = self::row( $client_id );
		return null === $row ? 0 : $row['user_id'];
	}

	// ── The client's own choices ─────────────────────────────────────────────

	/**
	 * Decodes a stored `notification_prefs` value into the version-2 shape.
	 * A legacy per-type map (no `v`) becomes per-message EMAIL choices.
	 *
	 * @return array{categories:array<string, array<string, bool>>, messages:array<string, array<string, bool>>}
	 */
	public static function decode( mixed $raw ): array {
		$out = array(
			'categories' => array(),
			'messages'   => array(),
		);
		if ( is_string( $raw ) && '' !== $raw ) {
			$raw = json_decode( $raw, true );
		}
		if ( ! is_array( $raw ) ) {
			return $out;
		}

		if ( ! isset( $raw['v'] ) ) {
			// Pre-1.234: { "<type>": bool } — that message's email channel.
			foreach ( $raw as $key => $value ) {
				if ( is_string( $key ) && '' !== $key && ( is_bool( $value ) || is_int( $value ) || is_string( $value ) ) ) {
					$out['messages'][ $key ][ self::EMAIL ] = (bool) $value;
				}
			}
			return $out;
		}

		foreach ( array( 'categories', 'messages' ) as $level ) {
			foreach ( (array) ( $raw[ $level ] ?? array() ) as $key => $cells ) {
				if ( ! is_string( $key ) || '' === $key || ! is_array( $cells ) ) {
					continue;
				}
				foreach ( $cells as $channel => $value ) {
					if ( is_string( $channel ) && self::is_channel( $channel ) ) {
						$out[ $level ][ $key ][ $channel ] = (bool) $value;
					}
				}
			}
		}
		return $out;
	}

	/**
	 * Encodes the version-2 shape for storage.
	 *
	 * @param array{categories?:array<string, array<string, bool>>, messages?:array<string, array<string, bool>>} $prefs
	 */
	public static function encode( array $prefs ): string {
		return (string) wp_json_encode(
			array(
				'v'          => self::PREFS_VERSION,
				'categories' => (object) ( $prefs['categories'] ?? array() ),
				'messages'   => (object) ( $prefs['messages'] ?? array() ),
			)
		);
	}

	/**
	 * A client's decoded choices (empty for client 0 or an unknown client).
	 *
	 * @return array{categories:array<string, array<string, bool>>, messages:array<string, array<string, bool>>}
	 */
	public static function prefs_for( int $client_id ): array {
		$row = self::row( $client_id );
		return null === $row
			? array(
				'categories' => array(),
				'messages'   => array(),
			)
			: $row['prefs'];
	}

	/**
	 * Applies a client's save. `$input`:
	 *   { categories: { cat: { channel: bool } }, messages: { id: { channel: bool } } }
	 * and, from pre-1.234 dashboards, `types: { type: bool }` (email
	 * channel). Locked cells and essential email are ignored; a message
	 * choice equal to its category's is not stored (so a later category
	 * switch moves it). News & offers by email writes the marketing consent
	 * (MarketingConsent::set_subscribed — both facts, rule 180), only when it
	 * changed.
	 *
	 * @param array<string, mixed> $input
	 * @return array{categories:array<string, array<string, bool>>, messages:array<string, array<string, bool>>} What was stored.
	 */
	public static function save( int $client_id, array $input, string $source = 'booking_profile' ): array {
		global $wpdb;

		$current    = self::prefs_for( $client_id );
		$categories = $current['categories'];
		$messages   = array();

		// Category cells.
		$posted_categories = is_array( $input['categories'] ?? null ) ? $input['categories'] : array();
		foreach ( array_keys( self::categories() ) as $category ) {
			foreach ( self::CHANNELS as $channel ) {
				if ( ! isset( $posted_categories[ $category ] ) || ! is_array( $posted_categories[ $category ] ) || ! array_key_exists( $channel, $posted_categories[ $category ] ) ) {
					continue;
				}
				if ( self::studio_locked( $category, $channel ) ) {
					continue;
				}
				$on = self::to_bool( $posted_categories[ $category ][ $channel ] );
				if ( self::NEWS === $category && self::EMAIL === $channel ) {
					if ( $client_id > 0 && self::news_subscribed( $client_id ) !== $on ) {
						MarketingConsent::set_subscribed( $client_id, $on, $source );
					}
					continue;
				}
				if ( self::NEWS === $category && $client_id > 0 && self::news_subscribed( $client_id ) === $on ) {
					// Same as the consent default: not a choice of its own, so
					// a later unsubscribe / sign-up still moves it.
					unset( $categories[ $category ][ $channel ] );
					if ( isset( $categories[ $category ] ) && array() === $categories[ $category ] ) {
						unset( $categories[ $category ] );
					}
					continue;
				}
				$categories[ $category ][ $channel ] = $on;
			}
		}

		// Message cells — keep earlier choices the save did not carry.
		$posted_messages = is_array( $input['messages'] ?? null ) ? $input['messages'] : array();
		foreach ( (array) ( $input['types'] ?? array() ) as $type => $on ) {
			$posted_messages[ (string) $type ][ self::EMAIL ] = $on;
		}
		foreach ( $current['messages'] as $id => $cells ) {
			if ( self::is_client_message( (string) $id ) ) {
				$messages[ (string) $id ] = $cells;
			}
		}
		foreach ( $posted_messages as $id => $cells ) {
			$id = (string) $id;
			if ( ! self::is_client_message( $id ) || ! is_array( $cells ) ) {
				continue;
			}
			$category = self::category_for( $id );
			foreach ( self::CHANNELS as $channel ) {
				if ( ! array_key_exists( $channel, $cells ) || self::is_essential( $id, $channel ) || self::studio_locked( $category, $channel ) ) {
					continue;
				}
				$on = self::to_bool( $cells[ $channel ] );
				unset( $messages[ $id ][ $channel ] );
				if ( self::category_value( $client_id, $category, $channel, $categories ) !== $on ) {
					$messages[ $id ][ $channel ] = $on;
				}
			}
			if ( isset( $messages[ $id ] ) && array() === $messages[ $id ] ) {
				unset( $messages[ $id ] );
			}
		}

		$stored = array(
			'categories' => $categories,
			'messages'   => $messages,
		);
		if ( $client_id > 0 ) {
			$wpdb->update( DbTables::clients(), array( 'notification_prefs' => self::encode( $stored ) ), array( 'id' => $client_id ), array( '%s' ), array( '%d' ) );
		}
		self::reset_cache();
		return $stored;
	}

	/**
	 * Everything the client's preference page (and the REST GET) shows:
	 * one row per category with an on/locked state per channel, and each
	 * row's messages for the drill-down.
	 *
	 * @return array{channels:array<string, string>, categories:list<array<string, mixed>>, marketing_opt_in:bool}
	 */
	public static function view( int $client_id ): array {
		self::begin();
		try {
			return self::build_view( $client_id );
		} finally {
			self::end();
		}
	}

	/**
	 * @return array{channels:array<string, string>, categories:list<array<string, mixed>>, marketing_opt_in:bool}
	 */
	private static function build_view( int $client_id ): array {
		$rows = array();
		foreach ( self::categories() as $category => $meta ) {
			$cells = array();
			foreach ( self::CHANNELS as $channel ) {
				$cells[ $channel ] = self::category_cell( $client_id, $category, $channel );
			}
			$messages = array();
			foreach ( self::messages_in( $category, true ) as $id ) {
				$message_cells = array();
				foreach ( self::CHANNELS as $channel ) {
					$message_cells[ $channel ] = self::message_cell( $client_id, $id, $category, $channel );
				}
				$messages[] = array(
					'id'        => $id,
					'label'     => self::message_label( $id ),
					'essential' => self::essential_reason( $id ),
					'cells'     => $message_cells,
				);
			}
			$rows[] = array(
				'key'         => $category,
				'label'       => $meta['label'],
				'description' => $meta['description'],
				'cells'       => $cells,
				'messages'    => $messages,
			);
		}

		return array(
			'channels'         => self::channel_labels(),
			'categories'       => $rows,
			'marketing_opt_in' => $client_id > 0 && self::news_subscribed( $client_id ),
			// 1.255.0: a "yes" waiting for the person's click on core's
			// confirmation email — never shown as simply subscribed.
			'marketing_confirm_pending' => $client_id > 0 && MarketingConsent::confirm_pending( $client_id ),
		);
	}

	/** Test seam + after a save: forget the batch cache. */
	public static function reset_cache(): void {
		self::$cache = array();
	}

	private static function begin(): void {
		++self::$batch;
	}

	private static function end(): void {
		self::$batch = max( 0, self::$batch - 1 );
		if ( 0 === self::$batch ) {
			self::$cache = array();
		}
	}

	// ── Internals ────────────────────────────────────────────────────────────

	/**
	 * One client's row, decoded and cached for the request.
	 *
	 * @return array{user_id:int, prefs:array{categories:array<string, array<string, bool>>, messages:array<string, array<string, bool>>}}|null
	 */
	private static function row( int $client_id ): ?array {
		global $wpdb;

		if ( $client_id <= 0 ) {
			return null;
		}
		if ( self::$batch > 0 && array_key_exists( $client_id, self::$cache ) ) {
			return self::$cache[ $client_id ];
		}
		$row     = $wpdb->get_row(
			$wpdb->prepare( 'SELECT user_id, notification_prefs FROM %i WHERE id = %d', DbTables::clients(), $client_id )
		);
		$decoded = null === $row
			? null
			: array(
				'user_id' => (int) ( $row->user_id ?? 0 ),
				'prefs'   => self::decode( $row->notification_prefs ?? null ),
			);
		if ( self::$batch > 0 ) {
			self::$cache[ $client_id ] = $decoded;
		}
		return $decoded;
	}

	/** Booking's flag AND core's consent (rule 180). */
	private static function news_subscribed( int $client_id ): bool {
		return null === MarketingConsent::skip_reason_for_client( $client_id );
	}

	/**
	 * A category's effective value for one channel, given the categories
	 * about to be stored.
	 *
	 * @param array<string, array<string, bool>> $categories
	 */
	private static function category_value( int $client_id, string $category, string $channel, array $categories ): bool {
		$mode = self::studio_mode( $category, $channel );
		if ( self::MODE_LOCK_OFF === $mode ) {
			return false;
		}
		if ( self::NEWS === $category && self::EMAIL === $channel ) {
			return $client_id <= 0 || self::news_subscribed( $client_id );
		}
		if ( self::MODE_LOCK_ON === $mode ) {
			return true;
		}
		if ( isset( $categories[ $category ][ $channel ] ) ) {
			return $categories[ $category ][ $channel ];
		}
		if ( self::NEWS === $category ) {
			return $client_id <= 0 || self::news_subscribed( $client_id );
		}
		return self::MODE_OFF !== $mode;
	}

	/**
	 * @return array{on:bool, locked:bool, note:string}
	 */
	private static function category_cell( int $client_id, string $category, string $channel ): array {
		$prefs = self::prefs_for( $client_id );
		$on    = self::category_value( $client_id, $category, $channel, $prefs['categories'] );
		$mode  = self::studio_mode( $category, $channel );

		$locked = in_array( $mode, array( self::MODE_LOCK_ON, self::MODE_LOCK_OFF ), true );
		$note   = '';
		if ( self::NEWS === $category && self::EMAIL === $channel && self::MODE_LOCK_OFF !== $mode ) {
			$locked = false;
		}
		if ( $locked ) {
			$note = self::MODE_LOCK_ON === $mode
				? __( 'The studio always sends these.', 'gather-grove-booking' )
				: __( 'The studio does not send these this way.', 'gather-grove-booking' );
		} elseif ( self::NEWS === $category && self::EMAIL === $channel && ! $on && MarketingConsent::confirm_pending( $client_id ) ) {
			// Turned on, but core is waiting for the email link (core 0.86.0).
			$note = MarketingConsent::confirm_pending_note();
		}
		return array(
			'on'     => $on,
			'locked' => $locked,
			'note'   => $note,
		);
	}

	/**
	 * @return array{on:bool, locked:bool, note:string}
	 */
	private static function message_cell( int $client_id, string $id, string $category, string $channel ): array {
		if ( self::is_essential( $id, $channel ) ) {
			return array(
				'on'     => true,
				'locked' => true,
				'note'   => __( 'Always emailed', 'gather-grove-booking' ),
			);
		}
		$category_cell = self::category_cell( $client_id, $category, $channel );
		if ( $category_cell['locked'] ) {
			return $category_cell;
		}
		return array(
			'on'     => self::allows( $client_id, $id, $channel ),
			'locked' => false,
			'note'   => '',
		);
	}

	private static function to_bool( mixed $value ): bool {
		if ( is_string( $value ) ) {
			return ! in_array( strtolower( trim( $value ) ), array( '', '0', 'false', 'off', 'no' ), true );
		}
		return (bool) $value;
	}
}
