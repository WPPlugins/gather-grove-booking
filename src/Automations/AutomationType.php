<?php
/**
 * Registry of every automation type plus its classification metadata.
 *
 * Phase 1.1 ships the registry only — concrete senders land in Phases 1.2
 * through 1.6. The registry is consulted by AutomationConfig (resolves
 * defaults), AutomationDispatcher (guard chain), and the Settings UI
 * (renders the accordion rows).
 *
 * Classification fields:
 *   class      'marketing' | 'operational'
 *              Marketing types are gated by gg_clients.marketing_opt_in
 *              (rule 59) and per-client notification_prefs. Operational
 *              types ignore marketing_opt_in but still respect prefs for
 *              non-financial categories. Financial / safety-critical types
 *              should set 'force_send' => true to bypass prefs entirely.
 *
 *   audience   'client' | 'instructor' | 'admin'
 *              Determines how the dispatcher resolves the recipient.
 *
 *   per_class  bool — whether ClassMetaBox renders override controls for
 *              this type. Lifecycle/account types (winback, birthday,
 *              renewal) always say false — they aren't tied to a class.
 *
 *   default_enabled  bool — whether the studio sees the toggle ON out of
 *              the box. Operational core types default ON; everything else
 *              starts OFF and the studio opts in.
 *
 *   force_send bool — true means even per-client prefs cannot disable
 *              the send (use sparingly: financial events, safety-critical
 *              schedule changes).
 *
 *   group      'core' | 'addon' — drives Settings tab grouping. Core
 *              types render in the always-visible accordion; add-ons
 *              render in the collapsed "Add-On" accordion below.
 *
 *   client_pref_group  'class_followup' | 'milestones' | 'promotions' | null
 *              Drives the Client Dashboard Notifications panel grouping.
 *              Null = not surfaced as a client-toggleable preference
 *              (operational, force_send, instructor/admin audience).
 *              See ClientDashboardWidget::render_notifications_panel().
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Automations;

defined( 'ABSPATH' ) || exit;

final class AutomationType {

	public const POST_CLASS_FOLLOWUP         = 'post_class_followup';
	public const FIRST_CLASS_FOLLOWUP        = 'first_class_followup';
	public const INACTIVITY_WINBACK          = 'inactivity_winback';
	public const PACKAGE_EXPIRING_SOON       = 'package_expiring_soon';
	public const MEMBERSHIP_RENEWAL_REMINDER = 'membership_renewal_reminder';
	public const PACKAGE_COMPLETED           = 'package_completed';
	public const SESSION_CHANGED             = 'session_changed';
	public const SUBSTITUTE_ASSIGNED_CLIENT  = 'substitute_assigned_client';
	public const PRE_CLASS_ROSTER            = 'pre_class_roster';
	public const CLASS_FULL_ALERT            = 'class_full_alert';
	public const CLASS_UNDER_ENROLLED_ALERT  = 'class_under_enrolled_alert';
	public const BIRTHDAY_GREETING           = 'birthday_greeting';
	public const BOOKING_ANNIVERSARY         = 'booking_anniversary';
	public const COMEBACK_WELCOME            = 'comeback_welcome';
	public const FIRST_CLASS_IN_TYPE         = 'first_class_in_type';
	public const MILESTONE_CLASS_COUNT       = 'milestone_class_count';
	public const REVIEW_REQUEST              = 'review_request';
	public const NO_SHOW_FOLLOWUP            = 'no_show_followup';
	public const PRE_CLASS_PREP              = 'pre_class_prep';
	public const WAITLIST_EXPIRY_REMINDER    = 'waitlist_expiry_reminder';
	public const NEW_CLASS_ANNOUNCEMENT      = 'new_class_announcement';
	public const MEMBERSHIP_GRACE_ENDING     = 'membership_grace_ending';
	public const MEMBERSHIP_GRACE_EXPIRED    = 'membership_grace_expired';
	public const MEMBERSHIP_RATE_CHECK_IN    = 'membership_rate_check_in';
	public const MEMBERSHIP_TUITION_READY    = 'membership_tuition_ready';
	public const MEMBERSHIP_INVOICE_DUE_SOON = 'membership_invoice_due_soon';
	public const MEMBERSHIP_LATE_FEE_WARNING = 'membership_late_fee_warning';
	public const MEMBERSHIP_LATE_FEE_APPLIED = 'membership_late_fee_applied';

	/**
	 * @return array<string, array{
	 *   label: string,
	 *   description: string,
	 *   class: string,
	 *   audience: string,
	 *   per_class: bool,
	 *   default_enabled: bool,
	 *   force_send: bool,
	 *   group: string,
	 *   client_pref_group: ?string
	 * }>
	 */
	public static function all(): array {
		return [
			self::POST_CLASS_FOLLOWUP => [
				'label'             => __( 'Post-Class Follow-Up', 'gather-grove-booking' ),
				'description'       => __( 'Sent a few hours after a class ends, thanking the attendee and inviting them back.', 'gather-grove-booking' ),
				'class'             => 'marketing',
				'audience'          => 'client',
				'per_class'         => true,
				'default_enabled'   => false,
				'force_send'        => false,
				'group'             => 'core',
				'client_pref_group' => 'class_followup',
			],
			self::FIRST_CLASS_FOLLOWUP => [
				'label'             => __( 'First-Class Follow-Up', 'gather-grove-booking' ),
				'description'       => __( "Sent the morning after a client's first attended class.", 'gather-grove-booking' ),
				'class'             => 'marketing',
				'audience'          => 'client',
				'per_class'         => false,
				'default_enabled'   => false,
				'force_send'        => false,
				'group'             => 'core',
				'client_pref_group' => 'class_followup',
			],
			self::INACTIVITY_WINBACK => [
				'label'             => __( 'Inactivity Win-Back', 'gather-grove-booking' ),
				'description'       => __( 'Sent when a client has not booked in a configurable number of days.', 'gather-grove-booking' ),
				'class'             => 'marketing',
				'audience'          => 'client',
				'per_class'         => false,
				'default_enabled'   => false,
				'force_send'        => false,
				'group'             => 'core',
				'client_pref_group' => 'promotions',
			],
			self::PACKAGE_EXPIRING_SOON => [
				'label'             => __( 'Package Expiring Soon', 'gather-grove-booking' ),
				'description'       => __( 'Sent before a class pack expires so unused sessions get used.', 'gather-grove-booking' ),
				'class'             => 'operational',
				'audience'          => 'client',
				'per_class'         => false,
				'default_enabled'   => true,
				'force_send'        => false,
				'group'             => 'core',
				'client_pref_group' => null,
			],
			self::MEMBERSHIP_RENEWAL_REMINDER => [
				'label'             => __( 'Membership Renewal Reminder', 'gather-grove-booking' ),
				'description'       => __( 'Sent before a recurring membership renews so the client is not surprised.', 'gather-grove-booking' ),
				'class'             => 'operational',
				'audience'          => 'client',
				'per_class'         => false,
				'default_enabled'   => true,
				'force_send'        => false,
				'group'             => 'core',
				'client_pref_group' => null,
			],
			self::PACKAGE_COMPLETED => [
				'label'             => __( 'Package Completed', 'gather-grove-booking' ),
				'description'       => __( 'Sent when a client uses the last session of a class pack.', 'gather-grove-booking' ),
				'class'             => 'marketing',
				'audience'          => 'client',
				'per_class'         => false,
				'default_enabled'   => true,
				'force_send'        => false,
				'group'             => 'core',
				'client_pref_group' => 'milestones',
			],
			self::SESSION_CHANGED => [
				'label'             => __( 'Session Changed', 'gather-grove-booking' ),
				'description'       => __( 'Sent automatically when a booked session is rescheduled, moved, or has an instructor change.', 'gather-grove-booking' ),
				'class'             => 'operational',
				'audience'          => 'client',
				'per_class'         => false,
				'default_enabled'   => true,
				'force_send'        => true,
				'group'             => 'core',
				'client_pref_group' => null,
			],
			self::SUBSTITUTE_ASSIGNED_CLIENT => [
				'label'             => __( 'Substitute Assigned (Client)', 'gather-grove-booking' ),
				'description'       => __( 'Notifies booked clients when a substitute instructor is assigned.', 'gather-grove-booking' ),
				'class'             => 'operational',
				'audience'          => 'client',
				'per_class'         => false,
				'default_enabled'   => true,
				'force_send'        => false,
				'group'             => 'core',
				'client_pref_group' => null,
			],
			self::PRE_CLASS_ROSTER => [
				'label'             => __( 'Pre-Class Roster (Instructor)', 'gather-grove-booking' ),
				'description'       => __( 'Sent to the instructor 1 hour before class with the attendee list.', 'gather-grove-booking' ),
				'class'             => 'operational',
				'audience'          => 'instructor',
				'per_class'         => true,
				'default_enabled'   => true,
				'force_send'        => false,
				'group'             => 'addon',
				'client_pref_group' => null,
			],
			self::CLASS_FULL_ALERT => [
				'label'             => __( 'Class Full Alert (Admin)', 'gather-grove-booking' ),
				'description'       => __( 'Sent to studio admins when a session reaches a configurable capacity threshold.', 'gather-grove-booking' ),
				'class'             => 'operational',
				'audience'          => 'admin',
				'per_class'         => true,
				'default_enabled'   => false,
				'force_send'        => false,
				'group'             => 'addon',
				'client_pref_group' => null,
			],
			self::CLASS_UNDER_ENROLLED_ALERT => [
				'label'             => __( 'Low Sign-ups Alert (Instructor + Admin)', 'gather-grove-booking' ),
				'description'       => __( 'Tells the instructor and the studio admin when a class is coming up and not enough people have signed up to reach its minimum. One email per class date, sent a set number of days before. Staff only — students never see it.', 'gather-grove-booking' ),
				'class'             => 'operational',
				'audience'          => 'staff',
				'per_class'         => true,
				'default_enabled'   => false,
				'force_send'        => false,
				'group'             => 'addon',
				'client_pref_group' => null,
			],
			self::BIRTHDAY_GREETING => [
				'label'             => __( 'Birthday Greeting', 'gather-grove-booking' ),
				'description'       => __( 'Sent on the client\'s birthday (requires date_of_birth on file).', 'gather-grove-booking' ),
				'class'             => 'marketing',
				'audience'          => 'client',
				'per_class'         => false,
				'default_enabled'   => false,
				'force_send'        => false,
				'group'             => 'addon',
				'client_pref_group' => 'milestones',
			],
			self::BOOKING_ANNIVERSARY => [
				'label'             => __( 'Booking Anniversary', 'gather-grove-booking' ),
				'description'       => __( 'Sent one year after the client\'s first booking.', 'gather-grove-booking' ),
				'class'             => 'marketing',
				'audience'          => 'client',
				'per_class'         => false,
				'default_enabled'   => false,
				'force_send'        => false,
				'group'             => 'addon',
				'client_pref_group' => 'milestones',
			],
			self::COMEBACK_WELCOME => [
				'label'             => __( 'Comeback Welcome', 'gather-grove-booking' ),
				'description'       => __( 'Sent when a client books again after an extended absence.', 'gather-grove-booking' ),
				'class'             => 'marketing',
				'audience'          => 'client',
				'per_class'         => false,
				'default_enabled'   => false,
				'force_send'        => false,
				'group'             => 'addon',
				'client_pref_group' => 'promotions',
			],
			self::FIRST_CLASS_IN_TYPE => [
				'label'             => __( 'First Class in Type', 'gather-grove-booking' ),
				'description'       => __( 'Sent when a client books a class type they have not tried before.', 'gather-grove-booking' ),
				'class'             => 'marketing',
				'audience'          => 'client',
				'per_class'         => false,
				'default_enabled'   => false,
				'force_send'        => false,
				'group'             => 'addon',
				'client_pref_group' => 'milestones',
			],
			self::MILESTONE_CLASS_COUNT => [
				'label'             => __( 'Class Count Milestone', 'gather-grove-booking' ),
				'description'       => __( 'Sent at 10, 25, 50, and 100 attended classes.', 'gather-grove-booking' ),
				'class'             => 'marketing',
				'audience'          => 'client',
				'per_class'         => false,
				'default_enabled'   => false,
				'force_send'        => false,
				'group'             => 'addon',
				'client_pref_group' => 'milestones',
			],
			self::REVIEW_REQUEST => [
				'label'             => __( 'Review Request', 'gather-grove-booking' ),
				'description'       => __( 'Asks the client for a public review after their Nth attended class.', 'gather-grove-booking' ),
				'class'             => 'marketing',
				'audience'          => 'client',
				'per_class'         => false,
				'default_enabled'   => false,
				'force_send'        => false,
				'group'             => 'addon',
				'client_pref_group' => 'class_followup',
			],
			self::NO_SHOW_FOLLOWUP => [
				'label'             => __( 'No-Show Follow-Up', 'gather-grove-booking' ),
				'description'       => __( 'Caring check-in after a client is marked no-show.', 'gather-grove-booking' ),
				'class'             => 'marketing',
				'audience'          => 'client',
				'per_class'         => false,
				'default_enabled'   => false,
				'force_send'        => false,
				'group'             => 'addon',
				'client_pref_group' => 'class_followup',
			],
			self::PRE_CLASS_PREP => [
				'label'             => __( 'Pre-Class Prep (Client)', 'gather-grove-booking' ),
				'description'       => __( 'Sent before class with what to bring, where to park, and class-specific notes.', 'gather-grove-booking' ),
				'class'             => 'operational',
				'audience'          => 'client',
				'per_class'         => true,
				'default_enabled'   => false,
				'force_send'        => false,
				'group'             => 'addon',
				'client_pref_group' => null,
			],
			self::WAITLIST_EXPIRY_REMINDER => [
				'label'             => __( 'Waitlist Expiry Reminder', 'gather-grove-booking' ),
				'description'       => __( 'Sent to waitlisted clients when class is approaching with no promotion.', 'gather-grove-booking' ),
				'class'             => 'marketing',
				'audience'          => 'client',
				'per_class'         => false,
				'default_enabled'   => false,
				'force_send'        => false,
				'group'             => 'addon',
				'client_pref_group' => 'class_followup',
			],
			self::NEW_CLASS_ANNOUNCEMENT => [
				'label'             => __( 'New Class Announcement', 'gather-grove-booking' ),
				'description'       => __( 'Notifies recently active clients when a new class is published.', 'gather-grove-booking' ),
				'class'             => 'marketing',
				'audience'          => 'client',
				'per_class'         => false,
				'default_enabled'   => false,
				'force_send'        => false,
				'group'             => 'addon',
				'client_pref_group' => 'promotions',
			],
			// Dunning grace window (pwyw spec §7a). Both force_send: losing
			// access over a card hiccup is financial/safety-critical — a
			// member must not be able to pref themselves out of hearing that
			// their access is about to pause. Inert unless a package sets
			// gg_package_grace_days (nothing is ever scheduled otherwise).
			self::MEMBERSHIP_GRACE_ENDING => [
				'label'             => __( 'Membership Grace Ending Soon', 'gather-grove-booking' ),
				'description'       => __( 'Sent a few days before a dunning grace period ends, while there is still time to fix the payment.', 'gather-grove-booking' ),
				'class'             => 'operational',
				'audience'          => 'client',
				'per_class'         => false,
				'default_enabled'   => true,
				'force_send'        => true,
				'group'             => 'core',
				'client_pref_group' => null,
			],
			self::MEMBERSHIP_GRACE_EXPIRED => [
				'label'             => __( 'Membership Grace Expired', 'gather-grove-booking' ),
				'description'       => __( 'Sent when a dunning grace period ends and booking access pauses — names the way back in.', 'gather-grove-booking' ),
				'class'             => 'operational',
				'audience'          => 'client',
				'per_class'         => false,
				'default_enabled'   => true,
				'force_send'        => true,
				'group'             => 'core',
				'client_pref_group' => null,
			],
			// Sliding-scale rate check-in (pwyw spec §6). Fires every
			// gg_package_pwyw_review_months from each membership's OWN
			// activation date — an invitation, not a bill, so prefs may
			// disable it. Inert unless a package enables the sliding scale.
			self::MEMBERSHIP_RATE_CHECK_IN => [
				'label'             => __( 'Sliding-Scale Rate Check-In', 'gather-grove-booking' ),
				'description'       => __( 'Quarterly (configurable) invitation for sliding-scale members to revisit their rate. Doing nothing keeps the current rate.', 'gather-grove-booking' ),
				'class'             => 'operational',
				'audience'          => 'client',
				'per_class'         => false,
				'default_enabled'   => true,
				'force_send'        => false,
				'group'             => 'core',
				'client_pref_group' => null,
			],
			// Tuition billing §6 (1.214.0). For a membership invoiced on a
			// due day: what is owed, when, and a button to pay it now — sent
			// N days before each due date, one email per payer. It replaces
			// the renewal reminder for those memberships. Skipped when the
			// family has already paid ahead. A bill, not an invitation, so
			// it has no client preference to turn it off.
			self::MEMBERSHIP_TUITION_READY => [
				'label'             => __( 'Membership Payment Due Soon', 'gather-grove-booking' ),
				'description'       => __( 'For memberships paid by invoice on a set day of the month: a few days before each due date, tells the family what is owed and links to pay it now. Not sent if they have already paid ahead.', 'gather-grove-booking' ),
				'class'             => 'operational',
				'audience'          => 'client',
				'per_class'         => false,
				'default_enabled'   => true,
				'force_send'        => false,
				'group'             => 'core',
				'client_pref_group' => null,
			],
			// Tuition billing §6 step 4 (1.236.0). The last word before the
			// due date for anyone who has not paid: 2 days before (the
			// Automations delay), re-checked at send time and skipped when
			// pay-ahead credit already covers it. Same audience and grouping
			// as the notice above — one email per payer.
			self::MEMBERSHIP_INVOICE_DUE_SOON => [
				'label'             => __( 'Membership Payment Reminder', 'gather-grove-booking' ),
				'description'       => __( 'For memberships paid by invoice on a set day of the month: a reminder a couple of days before the due date, only if it is still unpaid.', 'gather-grove-booking' ),
				'class'             => 'operational',
				'audience'          => 'client',
				'per_class'         => false,
				'default_enabled'   => true,
				'force_send'        => false,
				'group'             => 'core',
				'client_pref_group' => null,
			],
			// The day before the first late fee: "pay today to avoid the
			// fee". Queued by the late-fee sweep; re-checked at send time.
			self::MEMBERSHIP_LATE_FEE_WARNING => [
				'label'             => __( 'Late Fee Warning', 'gather-grove-booking' ),
				'description'       => __( 'On a package that charges late fees: the day before the first fee, tells the family it can still be avoided by paying today.', 'gather-grove-booking' ),
				'class'             => 'operational',
				'audience'          => 'client',
				'per_class'         => false,
				'default_enabled'   => true,
				'force_send'        => false,
				'group'             => 'core',
				'client_pref_group' => null,
			],
			// Each late fee, as it is added: what, how much, and when the
			// next one falls.
			self::MEMBERSHIP_LATE_FEE_APPLIED => [
				'label'             => __( 'Late Fee Added', 'gather-grove-booking' ),
				'description'       => __( 'Tells the family each time a late fee is added to an overdue membership, with the total so far and when the next one would be added.', 'gather-grove-booking' ),
				'class'             => 'operational',
				'audience'          => 'client',
				'per_class'         => false,
				'default_enabled'   => true,
				'force_send'        => false,
				'group'             => 'core',
				'client_pref_group' => null,
			],
		];
	}

	/**
	 * Returns the metadata array for a single type, or null if unknown.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function get( string $type ): ?array {
		$all = self::all();
		return $all[ $type ] ?? null;
	}

	public static function exists( string $type ): bool {
		return isset( self::all()[ $type ] );
	}

	public static function is_marketing( string $type ): bool {
		$meta = self::get( $type );
		return null !== $meta && 'marketing' === $meta['class'];
	}

	public static function audience( string $type ): string {
		$meta = self::get( $type );
		return null !== $meta ? (string) $meta['audience'] : 'client';
	}

	public static function is_per_class( string $type ): bool {
		$meta = self::get( $type );
		return null !== $meta && (bool) $meta['per_class'];
	}

	public static function default_enabled( string $type ): bool {
		$meta = self::get( $type );
		return null !== $meta && (bool) $meta['default_enabled'];
	}

	public static function force_send( string $type ): bool {
		$meta = self::get( $type );
		return null !== $meta && (bool) $meta['force_send'];
	}

	/**
	 * @return string[]
	 */
	public static function keys(): array {
		return array_keys( self::all() );
	}

	/**
	 * @return string[]
	 */
	public static function keys_in_group( string $group ): array {
		$out = [];
		foreach ( self::all() as $key => $meta ) {
			if ( $meta['group'] === $group ) {
				$out[] = $key;
			}
		}
		return $out;
	}

	/**
	 * Canonical client-preference group definitions for the Client Dashboard
	 * Notifications panel. Returned in display order. Each entry: label +
	 * description. Member type keys are derived on demand via
	 * client_pref_group_members() so the registry stays the single source of
	 * truth.
	 *
	 * @return array<string, array{label: string, description: string}>
	 */
	public static function client_pref_groups(): array {
		return [
			'class_followup' => [
				'label'       => __( 'Class follow-ups', 'gather-grove-booking' ),
				'description' => __( 'Notes after class, review asks, missed-class check-ins.', 'gather-grove-booking' ),
			],
			'milestones' => [
				'label'       => __( 'Milestones & celebrations', 'gather-grove-booking' ),
				'description' => __( 'Birthdays, anniversaries, class-count achievements.', 'gather-grove-booking' ),
			],
			'promotions' => [
				'label'       => __( 'Promotions & news', 'gather-grove-booking' ),
				'description' => __( 'Win-back offers, new class announcements.', 'gather-grove-booking' ),
			],
		];
	}

	/**
	 * Member automation-type keys for a given client_pref_group.
	 *
	 * @return string[]
	 */
	public static function client_pref_group_members( string $group ): array {
		$out = [];
		foreach ( self::all() as $key => $meta ) {
			if ( ( $meta['client_pref_group'] ?? null ) === $group ) {
				$out[] = $key;
			}
		}
		return $out;
	}
}
