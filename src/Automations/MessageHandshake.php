<?php
/**
 * Booking's side of the suite message registry (core 0.66.0, rule 176).
 *
 * Booking DECLARES every email it sends to `GatherGrove\Core\Messages\
 * MessageRegistry` as `booking.<id>`: the 24 automation types (kind from
 * AutomationType's `class`) plus the transactional / staff emails
 * (operational). Another plugin — Pulse — may COVER an automation key while
 * its own equivalent automation is active; Booking then stands down for that
 * type (AutomationConfig::resolve() reports it not enabled, source
 * 'covered', stored settings untouched) until the cover goes inactive or the
 * studio hands the key back.
 *
 * Marketing automations also ask the registry's frequency seam before they
 * send ({@see marketing_allowed()}) and report after a successful send
 * ({@see report_sent()}). Operational types never ask and never report.
 *
 * 🔑 Every entry point is guarded by {@see available()}: a stale sibling can
 * win core arbitration with a copy older than 0.66.0, and then the registry
 * class does not exist. Without it Booking behaves exactly as before 1.206.0
 * — nothing covered, marketing always allowed, nothing reported.
 *
 * Also answers `gather_grove/messages/upcoming` (Pulse's "Going out this
 * week") with the pending marketing automation rows due in a window — each
 * marked `status: 'paused'`, `status_label: 'Paused'` while the studio has
 * paused marketing (core 0.68.0 `marketing_paused()`, rule 178).
 *
 * @package GatherGrove\Booking\Automations
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Automations;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\Automation;
use GatherGrove\Booking\Models\DbTables;

final class MessageHandshake {

	/** Registrant slug — every key Booking owns starts with `booking.`. */
	public const PLUGIN = 'booking';

	/** The registry class, by name (never `::class` on a type that may not exist). */
	public const REGISTRY = 'GatherGrove\\Core\\Messages\\MessageRegistry';

	/** Core's manageable-messages interface, by name (core 0.69.0). */
	public const MANAGEABLE = 'GatherGrove\\Core\\Messages\\ManageableMessages';

	/** Filter Pulse reads for its "Going out this week" screen. */
	public const FILTER_UPCOMING = 'gather_grove/messages/upcoming';

	/** Skip reason a dispatched row carries when another plugin sends the email. */
	public const REASON_COVERED = 'covered';

	/** Skip reason when the suite frequency limit held the email past its window. */
	public const REASON_FREQUENCY_CAP = 'frequency_cap';

	/** Defer reason while the studio has paused marketing suite-wide (core 0.68.0, rule 178). */
	public const REASON_PAUSED = 'paused';

	/** Skip reason once a paused hold outlived its window (7 days past the first due time). */
	public const REASON_PAUSED_TOO_LONG = 'paused_too_long';

	/**
	 * Tests only: force {@see available()} to answer false (simulates a stale
	 * core without the registry). Null = detect.
	 *
	 * @var bool|null
	 */
	private static ?bool $available_override = null;

	private static bool $hooked = false;

	/**
	 * Wires the registration action and the upcoming filter. Idempotent.
	 * Called from AutomationManager::init() on plugins_loaded.
	 */
	public static function register_hooks(): void {
		if ( self::$hooked ) {
			return;
		}
		self::$hooked = true;

		add_filter( self::FILTER_UPCOMING, [ self::class, 'upcoming' ], 10, 3 );

		// Rule 180: wording saved on Booking's own form lands in core's edit
		// log, and Booking's marketing unsubscribe links always have a page —
		// both regardless of which core won (each feature-detects inside).
		\GatherGrove\Booking\Notifications\TemplateStore::register_hooks();
		\GatherGrove\Booking\Integrations\Messages\UnsubscribeHandler::register_hooks();

		if ( ! self::available() ) {
			return;
		}

		$registry = self::REGISTRY;
		$hook     = $registry::HOOK_REGISTER;

		// The registry fires its hook once, lazily, on the first read. If
		// someone read it before Booking booted, register now (late
		// registrations append) rather than miss the one firing.
		if ( function_exists( 'did_action' ) && did_action( $hook ) > 0 ) {
			self::register_messages();
			return;
		}
		add_action( $hook, [ self::class, 'register_messages' ] );
	}

	/**
	 * Whether the core message registry (0.66.0+) is loaded. Feature-detect,
	 * never a version compare (bundle-handshakes §2.16).
	 */
	public static function available(): bool {
		if ( null !== self::$available_override ) {
			return self::$available_override;
		}
		return class_exists( self::REGISTRY );
	}

	/**
	 * Tests only. Pass null to restore detection.
	 */
	public static function set_available_for_tests( ?bool $available ): void {
		self::$available_override = $available;
		self::$hooked             = false;
	}

	/**
	 * `booking.<id>` for an automation type or transactional email id.
	 */
	public static function key( string $id ): string {
		return self::PLUGIN . '.' . $id;
	}

	/**
	 * Everything Booking declares, keyed by message key. Labels are
	 * translated here — this runs inside the registry's lazy hook, never at
	 * boot.
	 *
	 * Every entry carries `is_enabled` (core 0.68.0, rule 178): is Booking's
	 * OWN send of it switched on? Automation types answer the studio's
	 * switch — `AutomationConfig::resolve()['configured_enabled']`, the
	 * global setting over the type default, NOT the covered-effective value
	 * (a cover is the registry's own business: `sender()` / `is_covered()`).
	 * Transactional emails answer their setting where one exists
	 * ({@see transactional_enabled()}), else true — they have no off switch.
	 * Evaluated at every registry call, never cached. An older core ignores
	 * the key.
	 *
	 * Each also carries `group`, `topic` and `audience` (core 0.69.0,
	 * rule 180 — {@see placement()}).
	 *
	 * @return array<string, array{label:string, kind:string, description:string, is_enabled:callable, group:string, topic:string, audience:string}>
	 */
	public static function messages(): array {
		$out = [];

		foreach ( AutomationType::all() as $type => $meta ) {
			$type                         = (string) $type;
			$out[ self::key( $type ) ] = [
				'label'       => (string) $meta['label'],
				'kind'        => 'marketing' === $meta['class'] ? 'marketing' : 'operational',
				'description' => (string) ( $meta['description'] ?? '' ),
				'is_enabled'  => static fn(): bool => self::automation_enabled( $type ),
			] + self::placement( $type );
		}

		foreach ( self::transactional() as $id => $label ) {
			$id                         = (string) $id;
			$out[ self::key( $id ) ] = [
				'label'       => $label,
				'kind'        => 'operational',
				'description' => '',
				'is_enabled'  => static fn(): bool => self::transactional_enabled( $id ),
			] + self::placement( $id );
		}

		return $out;
	}

	/**
	 * Where a message sits on the suite's message screen (core 0.69.0,
	 * rule 180): `group` (bookings | marketing), `topic` (the sub-heading)
	 * and `audience` (members | staff), from MessageCatalog. An older core
	 * ignores the keys.
	 *
	 * @return array{group:string, topic:string, audience:string}
	 */
	public static function placement( string $id ): array {
		return [
			'group'    => MessageCatalog::group( $id ),
			'topic'    => MessageCatalog::topic( $id ),
			'audience' => MessageCatalog::audience( $id ),
		];
	}

	/**
	 * The studio's own switch for an automation type (global setting over
	 * the type default), regardless of any cover.
	 */
	public static function automation_enabled( string $type ): bool {
		return (bool) AutomationConfig::resolve( $type )['configured_enabled'];
	}

	/**
	 * Whether Booking sends a transactional email at all: the ones with a
	 * studio setting answer it; the rest always send when triggered.
	 */
	public static function transactional_enabled( string $id ): bool {
		switch ( $id ) {
			case 'waiver_reminder':
				return '1' === (string) SettingsManager::get( 'general.waiver_auto_reminders', '1' );
			case 'document_expiry_reminder':
				return '1' === (string) SettingsManager::get( 'booking.document_expiry_reminders', '1' );
			case 'email_verification':
				return '1' === (string) SettingsManager::get( 'general.email_verification_enabled', '0' );
			case 'booking_late_cancelled':
			case 'refund_issued':
			case 'credit_adjusted':
			case 'sessions_adjusted':
			case 'invoice_voided':
				// Account updates (rule 187): on unless the studio turns one
				// off under Settings → Notifications (or in Pulse → Messages).
				return \GatherGrove\Booking\Services\AccountNotice::enabled( $id );
			case 'monthly_instructor_report':
				
				$job = 'GatherGrove\\Booking\\Cron\\MonthlyInstructorReportJob';
				return class_exists( $job ) && (bool) $job::is_enabled();
			default:
				// Rule 251: Settings → Notifications → "Which emails are sent".
				return ! \GatherGrove\Booking\Notifications\EmailControls::is_off( $id );
		}
	}

	/**
	 * Booking's non-automation emails. Ids match the `gg_notifications_log`
	 * notification_type (or EmailSettings template key) where one exists.
	 * All operational: each is sent because of something the person (or
	 * the studio, for them) did.
	 *
	 * @return array<string, string> id => label.
	 */
	public static function transactional(): array {
		return [
			// Booking + appointment lifecycle.
			'booking_confirmed'            => __( 'Booking confirmation', 'gather-grove-booking' ),
			'booking_purchase_receipt'     => __( 'Booking purchase receipt', 'gather-grove-booking' ),
			'appointment_confirmed'        => __( 'Appointment confirmation', 'gather-grove-booking' ),
			'appointment_rescheduled'      => __( 'Appointment moved', 'gather-grove-booking' ),
			'booking_cancelled'            => __( 'Booking cancellation', 'gather-grove-booking' ),
			// A late cancel — the client's own, or staff marking it (rule 187).
			'booking_late_cancelled'       => __( 'Late cancel', 'gather-grove-booking' ),
			// An instructor's (or the front desk's) message to a class's
			// participants — ParticipantMessenger (rule 188).
			'instructor_message'           => __( 'Message from the instructor', 'gather-grove-booking' ),
			'booking_approval_request'     => __( 'Booking approval request (staff)', 'gather-grove-booking' ),
			'booking_rejected'             => __( 'Booking request declined', 'gather-grove-booking' ),
			'reminder'                     => __( 'Class reminder', 'gather-grove-booking' ),
			'guest_seat'                   => __( 'Guest seat notice', 'gather-grove-booking' ),
			'seats_added'                  => __( 'Seats added to a booking', 'gather-grove-booking' ),
			'seats_charge_resolved'        => __( 'Extra seats — card check finished later', 'gather-grove-booking' ),
			'seats_released'               => __( 'Extra seats released — invoice not paid', 'gather-grove-booking' ),
			'instructor_seats_added'       => __( 'Seats added to a booking (instructor)', 'gather-grove-booking' ),
			// Session cancellations (rule 172, 1.201.0).
			'session_cancelled'            => __( 'Session cancelled (client)', 'gather-grove-booking' ),
			'instructor_session_cancelled' => __( 'Session cancelled (instructor)', 'gather-grove-booking' ),
			'waitlist_session_cancelled'   => __( 'Session cancelled (waitlist)', 'gather-grove-booking' ),
			// Studio closures (rule 173, 1.202.0).
			'closure_notice'               => __( 'Studio closure notice', 'gather-grove-booking' ),
			'closure_notice_waitlist'      => __( 'Studio closure notice (waitlist)', 'gather-grove-booking' ),
			'closure_notice_instructor'    => __( 'Studio closure notice (instructor)', 'gather-grove-booking' ),
			'closure_reminder'             => __( 'Studio closure reminder', 'gather-grove-booking' ),
			'closure_summary'              => __( 'Studio closure summary (staff)', 'gather-grove-booking' ),
			// A closure let sessions go again — dates changed, or ended with
			// "bring the classes back" (1.211.0).
			'closure_reopened'             => __( 'Closure — back on (client)', 'gather-grove-booking' ),
			'closure_reopened_instructor'  => __( 'Closure — back on (instructor)', 'gather-grove-booking' ),
			// Waitlist.
			'waitlist_joined'              => __( 'Waitlist joined', 'gather-grove-booking' ),
			'waitlist_notified'            => __( 'Waitlist spot available', 'gather-grove-booking' ),
			// Enrollment courses.
			'enrollment_confirmed'         => __( 'Enrollment confirmation', 'gather-grove-booking' ),
			'enrollment_cancelled'         => __( 'Enrollment cancellation', 'gather-grove-booking' ),
			'enrollment_request_received'  => __( 'Enrollment request received', 'gather-grove-booking' ),
			'enrollment_approval_request'  => __( 'Enrollment approval request (staff)', 'gather-grove-booking' ),
			'enrollment_rejected'          => __( 'Enrollment request declined', 'gather-grove-booking' ),
			// Money.
			'purchase_receipt'             => __( 'Purchase receipt', 'gather-grove-booking' ),
			'invoice'                      => __( 'Invoice', 'gather-grove-booking' ),
			'invoice_receipt'              => __( 'Invoice receipt', 'gather-grove-booking' ),
			'gift_card'                    => __( 'Gift card', 'gather-grove-booking' ),
			// Account updates staff make for a client (rule 187).
			'refund_issued'                => __( 'Refund issued', 'gather-grove-booking' ),
			'credit_adjusted'              => __( 'Studio credit changed by the studio', 'gather-grove-booking' ),
			'invoice_voided'               => __( 'Invoice voided', 'gather-grove-booking' ),
			// A course bought partly with studio credit that was spent
			// elsewhere before the card cleared (CourseBalanceDue).
			'course_balance_due'           => __( 'Course purchase — balance still due', 'gather-grove-booking' ),
			'course_balance_refunded'      => __( 'Course purchase — card payment refunded', 'gather-grove-booking' ),
			// A guest's free course claim waits for this (rule 186).
			'course_free_claim'            => __( 'Free course — confirm your email', 'gather-grove-booking' ),
			// A course bought on the course checkout (1.279.0).
			'course_welcome'               => __( 'Course purchase — welcome and receipt', 'gather-grove-booking' ),
			'course_enrollment_alert'      => __( 'New course enrollment (staff)', 'gather-grove-booking' ),
			// Memberships.
			'membership_requested'         => __( 'Membership request (staff)', 'gather-grove-booking' ),
			'membership_approved'          => __( 'Membership approved', 'gather-grove-booking' ),
			'membership_rejected'          => __( 'Membership request declined', 'gather-grove-booking' ),
			'membership_cancelled'         => __( 'Membership cancelled', 'gather-grove-booking' ),
			'sessions_adjusted'            => __( 'Sessions changed by the studio', 'gather-grove-booking' ),
			// Space rentals (rule 232). Approval has no email of its own —
			// the invoice is the approval.
			'rental_requested'             => __( 'Space rental request (staff)', 'gather-grove-booking' ),
			'rental_paid'                  => __( 'Space rental paid (staff)', 'gather-grove-booking' ),
			'rental_received'              => __( 'Space rental request received', 'gather-grove-booking' ),
			'rental_confirmed'             => __( 'Space rental booked', 'gather-grove-booking' ),
			'rental_declined'              => __( 'Space rental request declined', 'gather-grove-booking' ),
			'rental_released'              => __( 'Space rental hold ended unpaid', 'gather-grove-booking' ),
			'rental_cancelled'             => __( 'Space rental cancelled', 'gather-grove-booking' ),
			// Rental agreement (rule 242): the signing link, the renter's
			// signed copy, the staff notice.
			'rental_sign'                  => __( 'Space rental agreement to sign', 'gather-grove-booking' ),
			'rental_signed'                => __( 'Space rental agreement signed (copy)', 'gather-grove-booking' ),
			'rental_agreement_signed'      => __( 'Space rental agreement signed (staff)', 'gather-grove-booking' ),
			// Instructors + staff.
			'instructor_booking'           => __( 'New booking (instructor)', 'gather-grove-booking' ),
			'instructor_enrollment'        => __( 'New enrollment (instructor)', 'gather-grove-booking' ),
			'instructor_digest'            => __( 'Instructor daily digest', 'gather-grove-booking' ),
			'monthly_instructor_report'    => __( 'Monthly instructor report', 'gather-grove-booking' ),
			'sub_request'                  => __( 'Substitute request', 'gather-grove-booking' ),
			// Front Desk asked for a refund; a manager decides (front-desk-spec §5.4).
			'refund_request'               => __( 'Refund request (staff)', 'gather-grove-booking' ),
			'substitute_assigned'          => __( 'Substitute assigned (instructor)', 'gather-grove-booking' ),
			'substitute_cleared'           => __( 'Substitute cleared (instructor)', 'gather-grove-booking' ),
			// Accounts, households, waivers.
			'email_verification'           => __( 'Email verification', 'gather-grove-booking' ),
			'magic_link'                   => __( 'Sign-in link', 'gather-grove-booking' ),
			'password_reset'               => __( 'Password reset', 'gather-grove-booking' ),
			'email_changed'                => __( 'Email address changed by the studio', 'gather-grove-booking' ),
			'guest_account_welcome'        => __( 'Guest account welcome', 'gather-grove-booking' ),
			'household_invite'             => __( 'Household invitation', 'gather-grove-booking' ),
			'waiver_reminder'              => __( 'Waiver reminder', 'gather-grove-booking' ),
			'document_expiry_reminder'     => __( 'Medical certificate reminder', 'gather-grove-booking' ),
		];
	}

	/**
	 * `MessageRegistry::HOOK_REGISTER` callback.
	 */
	public static function register_messages(): void {
		if ( ! self::available() ) {
			return;
		}
		$registry = self::REGISTRY;
		$registry::register( self::PLUGIN, self::messages() );
		self::register_manager();
	}

	/**
	 * Hand core the object that lets another plugin (Pulse → Messages)
	 * manage Booking's emails (rule 180). Feature-detected twice: the
	 * registry must have `manage()` and the interface must exist before
	 * BookingMessages — which implements it — is ever loaded. On an older
	 * core nothing happens and Booking behaves as 1.209.
	 */
	public static function register_manager(): bool {
		if ( ! self::available() || ! method_exists( self::REGISTRY, 'manage' ) || ! interface_exists( self::MANAGEABLE ) ) {
			return false;
		}
		$registry = self::REGISTRY;
		try {
			return (bool) $registry::manage( new \GatherGrove\Booking\Integrations\Messages\BookingMessages() );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Where the studio edits `booking.<id>` when another plugin manages it
	 * (core 0.69.0 `managed_url()`), or null — Booking's own screen stays
	 * editable. Null on an older core.
	 */
	public static function managed_url( string $id ): ?string {
		if ( ! self::available() || ! method_exists( self::REGISTRY, 'managed_url' ) ) {
			return null;
		}
		$registry = self::REGISTRY;
		try {
			$url = $registry::managed_url( self::key( $id ) );
		} catch ( \Throwable $e ) {
			return null;
		}
		return is_string( $url ) && '' !== $url ? $url : null;
	}

	/**
	 * True iff another plugin sends this automation type right now, so
	 * Booking must not. False when the registry is unavailable.
	 */
	public static function is_covered( string $type ): bool {
		if ( ! self::available() ) {
			return false;
		}
		$registry = self::REGISTRY;
		return (bool) $registry::is_covered( self::key( $type ) );
	}

	/**
	 * The registry entry for an automation type (with its resolved cover),
	 * or null when unavailable / unregistered.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function entry( string $type ): ?array {
		if ( ! self::available() ) {
			return null;
		}
		$registry = self::REGISTRY;
		$entry    = $registry::get( self::key( $type ) );
		return is_array( $entry ) ? $entry : null;
	}

	/**
	 * Whether the studio handed this type back to Booking.
	 */
	public static function is_handed_back( string $type ): bool {
		if ( ! self::available() ) {
			return false;
		}
		$registry = self::REGISTRY;
		return (bool) $registry::is_handed_back( self::key( $type ) );
	}

	/**
	 * "Send from Booking instead".
	 */
	public static function hand_back( string $type ): void {
		if ( self::available() ) {
			$registry = self::REGISTRY;
			$registry::hand_back( self::key( $type ) );
		}
	}

	/**
	 * "Let Pulse send it".
	 */
	public static function release( string $type ): void {
		if ( self::available() ) {
			$registry = self::REGISTRY;
			$registry::release( self::key( $type ) );
		}
	}

	/**
	 * May `$email` get this marketing automation now? Always true without
	 * the registry (or without a frequency listener).
	 *
	 * @param array<string, mixed> $context user_id, client_id, scheduled_for, and so on.
	 */
	public static function marketing_allowed( string $email, string $type, array $context = [] ): bool {
		if ( ! self::available() ) {
			return true;
		}
		$registry = self::REGISTRY;
		return (bool) $registry::marketing_allowed( $email, self::key( $type ), $context );
	}

	/**
	 * Is the studio's marketing paused suite-wide right now (core 0.68.0
	 * `MessageRegistry::marketing_paused()`, answered by Pulse)? False
	 * without the registry, or on a core older than 0.68.0 — feature-detected
	 * with `method_exists`, never a version compare.
	 */
	public static function marketing_paused(): bool {
		if ( ! self::available() || ! method_exists( self::REGISTRY, 'marketing_paused' ) ) {
			return false;
		}
		$registry = self::REGISTRY;
		return (bool) $registry::marketing_paused();
	}

	/**
	 * A marketing automation actually went out. No-op without the registry.
	 *
	 * @param array<string, mixed> $context user_id, client_id, and so on.
	 */
	public static function report_sent( string $email, string $type, array $context = [] ): void {
		if ( ! self::available() ) {
			return;
		}
		$registry = self::REGISTRY;
		$registry::report_marketing_sent( $email, self::key( $type ), $context );
	}

	// ── Delivery records (core 0.75.0, rule 189) ─────────────────────────────

	/**
	 * Whether the winning core can take delivery reports (0.75.0) —
	 * feature-detected, never a version compare.
	 */
	public static function delivery_available(): bool {
		return self::available() && method_exists( self::REGISTRY, 'report_delivery' );
	}

	/**
	 * A fresh send group for one send — shared by its email tag and every
	 * delivery report about the same send — or '' on an older core.
	 */
	public static function new_send_group(): string {
		if ( ! self::delivery_available() || ! method_exists( self::REGISTRY, 'new_send_group' ) ) {
			return '';
		}
		$registry = self::REGISTRY;
		try {
			return (string) $registry::new_send_group();
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/**
	 * Core's wire name for one of Booking's channels: `email` → email,
	 * `inbox` (In-account) → core's `account` channel.
	 */
	public static function wire_channel( string $channel ): string {
		return \GatherGrove\Booking\Services\ClientChannels::INBOX === $channel ? 'account' : $channel;
	}

	/**
	 * Report one delivery attempt core cannot see — an In-account row
	 * written / read / dismissed, a channel deliberately skipped and why —
	 * so the managing plugin's message log (Pulse) shows every channel of
	 * a send. A no-op on a core without `report_delivery()`, or when
	 * nobody listens; 🚨 never throws into the send path.
	 *
	 * @param string               $id       Booking message id (`booking_confirmed`), '' when unknown.
	 * @param array<string, mixed> $delivery Core's shape; `channel` may be Booking's own
	 *                                       (`inbox` is translated).
	 */
	public static function report_delivery( string $id, array $delivery ): void {
		if ( ! self::delivery_listened() ) {
			return;
		}
		$registry            = self::REGISTRY;
		$delivery['channel'] = self::wire_channel( (string) ( $delivery['channel'] ?? '' ) );
		if ( ! isset( $delivery['plugin'] ) ) {
			$delivery['plugin'] = self::PLUGIN;
		}
		try {
			$registry::report_delivery( '' !== $id ? self::key( $id ) : '', $delivery );
		} catch ( \Throwable $e ) {
			\GatherGrove\Booking\Utilities\Logger::debug(
				'MessageHandshake: delivery report failed',
				[
					'id'    => $id,
					'error' => $e->getMessage(),
				]
			);
		}
	}

	/**
	 * Whether anyone listens for delivery reports right now — lets a caller
	 * skip the query that would only feed a report (Inbox read/dismiss).
	 */
	public static function delivery_listened(): bool {
		if ( ! self::delivery_available() ) {
			return false;
		}
		$constant = self::REGISTRY . '::ACTION_DELIVERY';
		return defined( $constant ) && function_exists( 'has_action' ) && false !== has_action( constant( $constant ) );
	}

	/**
	 * A client message that went out on NO channel because of a decision
	 * made before any sender ran (the automation dispatcher's gates, a
	 * staff "don't tell the client"): one skipped report per channel, one
	 * send group, addressed from the client row.
	 *
	 * @param array<string, string> $reasons channel (`email` / `inbox`) → reason slug.
	 */
	public static function report_skipped_for_client( string $id, int $client_id, array $reasons, string $ref = '' ): void {
		if ( ! self::delivery_listened() || [] === $reasons ) {
			return;
		}
		$row = null;
		if ( $client_id > 0 ) {
			global $wpdb;
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT user_id, email FROM %i WHERE id = %d', DbTables::clients(), $client_id ) );
		}
		$group = self::new_send_group();
		foreach ( $reasons as $channel => $reason ) {
			self::report_delivery(
				$id,
				[
					'channel'    => (string) $channel,
					'status'     => 'skipped',
					'reason'     => (string) $reason,
					'user_id'    => (int) ( $row->user_id ?? 0 ),
					'email'      => (string) ( $row->email ?? '' ),
					'ref'        => $ref,
					'send_group' => $group,
				]
			);
		}
	}

	/**
	 * Admin URL of Settings → Email → Automated.
	 */
	public static function manage_url( string $type = '' ): string {
		$url = admin_url( 'admin.php?page=gg-booking-settings&tab=email&subtab=automated' );
		return '' !== $type ? $url . '#gg-auto-row-' . $type : $url;
	}

	/**
	 * `gather_grove/messages/upcoming` answer: pending MARKETING automation
	 * rows due in [from, to], by type + site-local date. Covered types (and
	 * types switched off globally, unless per-class) are left out — they
	 * will not go out from Booking.
	 *
	 * One query (status_scheduled index), bucketed by UTC hour so the
	 * site-local date is exact across a DST change (≤ 24 × days × types
	 * rows back).
	 *
	 * @param mixed $rows    Rows other plugins added.
	 * @param mixed $from_ts Window start (unix, inclusive).
	 * @param mixed $to_ts   Window end (unix, inclusive).
	 * @return array<int, array<string, mixed>>
	 */
	public static function upcoming( $rows, $from_ts = 0, $to_ts = 0 ): array {
		$rows    = is_array( $rows ) ? $rows : [];
		$from_ts = (int) $from_ts;
		$to_ts   = (int) $to_ts;
		if ( $to_ts < $from_ts ) {
			return $rows;
		}

		$types = [];
		foreach ( AutomationType::all() as $type => $meta ) {
			$type = (string) $type;
			if ( 'marketing' !== $meta['class'] ) {
				continue;
			}
			if ( self::is_covered( $type ) ) {
				continue;
			}
			if ( ! AutomationType::is_per_class( $type ) && ! AutomationConfig::is_enabled( $type ) ) {
				continue;
			}
			$types[ $type ] = (string) $meta['label'];
		}
		if ( [] === $types ) {
			return $rows;
		}

		// Grouped by type + UTC hour for every type; non-listed types are
		// dropped below (a literal statement beats an IN list of placeholders).
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$found = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT automation_type, DATE_FORMAT( scheduled_for, '%%Y-%%m-%%d %%H:00:00' ) AS hour_utc, COUNT(*) AS n
				 FROM %i
				 WHERE status = %s
				   AND scheduled_for BETWEEN %s AND %s
				 GROUP BY automation_type, hour_utc",
				DbTables::automations(),
				Automation::STATUS_PENDING,
				gmdate( 'Y-m-d H:i:s', $from_ts ),
				gmdate( 'Y-m-d H:i:s', $to_ts )
			)
		);
		if ( ! is_array( $found ) || [] === $found ) {
			return $rows;
		}

		// While the studio has paused marketing, every row here is held, not
		// sent (rule 178): each carries status 'paused' so the promoter's
		// "This week" can say so.
		$paused  = self::marketing_paused();
		$tz      = function_exists( 'wp_timezone' ) ? wp_timezone() : new \DateTimeZone( 'UTC' );
		$buckets = [];
		foreach ( $found as $r ) {
			$type = (string) ( $r->automation_type ?? '' );
			if ( ! isset( $types[ $type ] ) ) {
				continue;
			}
			try {
				$when = new \DateTimeImmutable( (string) $r->hour_utc, new \DateTimeZone( 'UTC' ) );
			} catch ( \Exception $e ) {
				continue;
			}
			$due = $when->setTimezone( $tz )->format( 'Y-m-d' );
			$k   = $type . '|' . $due;
			if ( ! isset( $buckets[ $k ] ) ) {
				$buckets[ $k ] = [
					'key'        => self::key( $type ),
					'label'      => $types[ $type ],
					'plugin'     => self::PLUGIN,
					'due'        => $due,
					'count'      => 0,
					'manage_url' => self::manage_url( $type ),
				];
				if ( $paused ) {
					$buckets[ $k ]['status']       = self::REASON_PAUSED;
					$buckets[ $k ]['status_label'] = __( 'Paused', 'gather-grove-booking' );
				}
			}
			$buckets[ $k ]['count'] += (int) $r->n;
		}

		uasort(
			$buckets,
			static fn( array $a, array $b ): int => [ $a['due'], $a['key'] ] <=> [ $b['due'], $b['key'] ]
		);

		foreach ( $buckets as $bucket ) {
			$rows[] = $bucket;
		}
		return $rows;
	}
}
