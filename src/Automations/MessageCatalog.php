<?php
/**
 * What each of Booking's emails IS, for the suite's message screen
 * (Pulse → Messages, core 0.69.0, rule 180).
 *
 * Pure: no database, no options — only the registries Booking already has
 * (AutomationType, MessageHandshake::transactional(), EmailSettings'
 * TEMPLATE_KEYS). For every message id it answers:
 *
 *   - template()  — the `gather_grove_email.templates.{tpl}` row that holds
 *                   its wording (`reminder` → `booking_reminder`), or null
 *                   for the 18 transactional emails with no editable
 *                   template (receipts, magic link, …).
 *   - group()     — `marketing` for the 13 marketing automations, else
 *                   `bookings`.
 *   - topic()     — the sub-heading on the screen (Bookings & reminders ·
 *                   Courses · Waitlist · Payments & receipts · Memberships &
 *                   passes · Account & sign-in · Closures); '' for marketing.
 *   - audience()  — `staff` for anything that goes to the studio's own
 *                   people (instructors, front desk, admin), else `members`.
 *   - switch()    — `toggle` (an automation, or one of the three
 *                   transactional emails with a setting) or `always`.
 *   - locked()    — fields the studio may not edit from another screen
 *                   (the button link of a message whose link Booking must
 *                   fill in — a sign-in link, a payment link, …).
 *   - fixed_parts() — what Booking fills in and nobody edits.
 *
 * @package GatherGrove\Booking\Automations
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Automations;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\EmailSettings;

final class MessageCatalog {

	/** Group for the 13 marketing automations. */
	public const GROUP_MARKETING = 'marketing';

	/** Group for everything else Booking sends. */
	public const GROUP_BOOKINGS = 'bookings';

	/** Message ids whose template key differs from the id. */
	private const TEMPLATE_ALIASES = [
		'reminder' => 'booking_reminder',
	];

	/**
	 * Transactional ids that go to the studio's own people. Automation types
	 * are staff when their AutomationType audience is not `client`.
	 */
	private const STAFF_TRANSACTIONAL = [
		'booking_approval_request',
		'enrollment_approval_request',
		'membership_requested',
		'closure_summary',
		'closure_notice_instructor',
		'closure_reopened_instructor',
		'instructor_session_cancelled',
		'instructor_booking',
		'instructor_seats_added',
		'instructor_enrollment',
		'course_enrollment_alert',
		'instructor_digest',
		'monthly_instructor_report',
		'sub_request',
		'substitute_assigned',
		'substitute_cleared',
		'refund_request',
		'rental_requested',
		'rental_paid',
		'rental_agreement_signed',
	];

	/** Transactional ids with their own on/off setting (MessageHandshake::transactional_enabled()). */
	private const TRANSACTIONAL_TOGGLES = [
		'waiver_reminder',
		'document_expiry_reminder',
		'email_verification',
		'monthly_instructor_report',
		// Account updates (rule 187) — on by default.
		'booking_late_cancelled',
		'refund_issued',
		'credit_adjusted',
		'sessions_adjusted',
		'invoice_voided',
	];

	/**
	 * Messages whose button link Booking must fill in: a sign-in, payment,
	 * verification, claim or invitation link. Overriding it would send every
	 * recipient to the same place, so it is locked from other screens.
	 */
	private const LOCKED_CTA = [
		'magic_link',
		'password_reset',
		'waitlist_notified',
		'invoice',
		'email_verification',
		'household_invite',
		'rental_sign',
	];

	/** Topic slug per message id (marketing automations have none). */
	private const TOPICS = [
		// Bookings & reminders.
		'booking_confirmed'            => 'bookings',
		'appointment_confirmed'        => 'bookings',
		'appointment_rescheduled'      => 'bookings',
		'booking_cancelled'            => 'bookings',
		'booking_late_cancelled'       => 'bookings',
		'instructor_message'           => 'bookings',
		'booking_approval_request'     => 'bookings',
		'booking_rejected'             => 'bookings',
		'reminder'                     => 'bookings',
		'guest_seat'                   => 'bookings',
		'seats_added'                  => 'bookings',
		'seats_charge_resolved'        => 'bookings',
		'seats_released'               => 'bookings',
		'session_cancelled'            => 'bookings',
		'instructor_session_cancelled' => 'bookings',
		'instructor_booking'           => 'bookings',
		'instructor_seats_added'       => 'bookings',
		'instructor_digest'            => 'bookings',
		'sub_request'                  => 'bookings',
		'substitute_assigned'          => 'bookings',
		'substitute_cleared'           => 'bookings',
		'session_changed'              => 'bookings',
		'substitute_assigned_client'   => 'bookings',
		'pre_class_roster'             => 'bookings',
		'pre_class_prep'               => 'bookings',
		'class_full_alert'             => 'bookings',
		'class_under_enrolled_alert'   => 'bookings',
		// Courses.
		'enrollment_confirmed'         => 'courses',
		'enrollment_cancelled'         => 'courses',
		'enrollment_request_received'  => 'courses',
		'enrollment_approval_request'  => 'courses',
		'enrollment_rejected'          => 'courses',
		'instructor_enrollment'        => 'courses',
		'course_free_claim'            => 'courses',
		'course_welcome'               => 'courses',
		'course_enrollment_alert'      => 'courses',
		// Waitlist.
		'waitlist_joined'              => 'waitlist',
		'waitlist_notified'            => 'waitlist',
		'waitlist_session_cancelled'   => 'waitlist',
		// Payments & receipts.
		'booking_purchase_receipt'     => 'payments',
		'purchase_receipt'             => 'payments',
		'invoice'                      => 'payments',
		'invoice_receipt'              => 'payments',
		'gift_card'                    => 'payments',
		'course_balance_due'           => 'payments',
		'course_balance_refunded'      => 'payments',
		'refund_issued'                => 'payments',
		'refund_request'               => 'payments',
		'credit_adjusted'              => 'payments',
		'invoice_voided'               => 'payments',
		'monthly_instructor_report'    => 'payments',
		// Space rentals (rule 232).
		'rental_requested'             => 'bookings',
		'rental_paid'                  => 'payments',
		'rental_received'              => 'bookings',
		'rental_confirmed'             => 'bookings',
		'rental_declined'              => 'bookings',
		'rental_released'              => 'bookings',
		'rental_cancelled'             => 'bookings',
		// Rental agreement (rule 242).
		'rental_sign'                  => 'bookings',
		'rental_signed'                => 'bookings',
		'rental_agreement_signed'      => 'bookings',
		// Memberships & passes.
		'membership_requested'         => 'memberships',
		'membership_approved'          => 'memberships',
		'membership_rejected'          => 'memberships',
		'membership_cancelled'         => 'memberships',
		'sessions_adjusted'            => 'memberships',
		'package_expiring_soon'        => 'memberships',
		'membership_renewal_reminder'  => 'memberships',
		'membership_grace_ending'      => 'memberships',
		'membership_grace_expired'     => 'memberships',
		'membership_rate_check_in'     => 'memberships',
		'membership_tuition_ready'     => 'memberships',
		'membership_invoice_due_soon'  => 'memberships',
		'membership_late_fee_warning'  => 'memberships',
		'membership_late_fee_applied'  => 'memberships',
		// Account & sign-in.
		'email_verification'           => 'account',
		'magic_link'                   => 'account',
		'password_reset'               => 'account',
		'email_changed'                => 'account',
		'guest_account_welcome'        => 'account',
		'household_invite'             => 'account',
		'waiver_reminder'              => 'account',
		'document_expiry_reminder'     => 'account',
		// Closures.
		'closure_notice'               => 'closures',
		'closure_notice_waitlist'      => 'closures',
		'closure_notice_instructor'    => 'closures',
		'closure_reminder'             => 'closures',
		'closure_summary'              => 'closures',
		'closure_reopened'             => 'closures',
		'closure_reopened_instructor'  => 'closures',
	];

	private function __construct() {
	}

	/**
	 * Every message id Booking declares: the 24 automation types, then the 43
	 * transactional emails, in registration order.
	 *
	 * @return list<string>
	 */
	public static function ids(): array {
		return array_merge(
			array_map( 'strval', array_keys( AutomationType::all() ) ),
			array_map( 'strval', array_keys( MessageHandshake::transactional() ) )
		);
	}

	/**
	 * Whether `$id` is one of Booking's messages.
	 */
	public static function exists( string $id ): bool {
		return AutomationType::exists( $id ) || array_key_exists( $id, MessageHandshake::transactional() );
	}

	/**
	 * The message id inside a `booking.<id>` key, or null for any other key.
	 */
	public static function id_from_key( string $key ): ?string {
		$prefix = MessageHandshake::PLUGIN . '.';
		if ( ! str_starts_with( $key, $prefix ) ) {
			return null;
		}
		$id = substr( $key, strlen( $prefix ) );
		return self::exists( $id ) ? $id : null;
	}

	/**
	 * The EmailSettings template key holding this message's wording, or null
	 * when it has none.
	 */
	public static function template( string $id ): ?string {
		$tpl       = self::TEMPLATE_ALIASES[ $id ] ?? $id;
		$templates = EmailSettings::get_template_keys();
		return isset( $templates[ $tpl ] ) && self::exists( $id ) ? $tpl : null;
	}

	/**
	 * The message id whose wording a template holds, or null for an unknown
	 * template.
	 */
	public static function id_for_template( string $tpl ): ?string {
		$alias = array_search( $tpl, self::TEMPLATE_ALIASES, true );
		$id    = false !== $alias ? (string) $alias : $tpl;
		return self::template( $id ) === $tpl ? $id : null;
	}

	/**
	 * The message id for a `gg_notifications_log.notification_type`, or null
	 * when the type is not a registered message. SubRequestEmail logs one
	 * type per moment (`sub_requested`, `sub_escalation_72`, …) — all of them
	 * are the `sub_request` message.
	 */
	public static function id_for_notification_type( string $type ): ?string {
		if ( self::exists( $type ) ) {
			return $type;
		}
		if ( str_starts_with( $type, 'sub_' ) ) {
			return 'sub_request';
		}
		return null;
	}

	/**
	 * `marketing` for a marketing automation, else `bookings`.
	 */
	public static function group( string $id ): string {
		return AutomationType::is_marketing( $id ) ? self::GROUP_MARKETING : self::GROUP_BOOKINGS;
	}

	/**
	 * The screen sub-heading for a message ('' for marketing, which the
	 * screen lists under its own group).
	 */
	public static function topic( string $id ): string {
		if ( self::GROUP_MARKETING === self::group( $id ) ) {
			return '';
		}
		$labels = self::topic_labels();
		$slug   = self::TOPICS[ $id ] ?? 'bookings';
		return $labels[ $slug ] ?? '';
	}

	/**
	 * The topic slug for a message (`bookings`, `courses`, …) — '' for
	 * marketing. ClientChannels groups the client's preference rows by it.
	 */
	public static function topic_slug( string $id ): string {
		if ( self::GROUP_MARKETING === self::group( $id ) ) {
			return '';
		}
		return self::TOPICS[ $id ] ?? 'bookings';
	}

	/**
	 * The seven topic labels, keyed by slug.
	 *
	 * @return array<string, string>
	 */
	public static function topic_labels(): array {
		return [
			'bookings'    => __( 'Bookings & reminders', 'gather-grove-booking' ),
			'courses'     => __( 'Courses', 'gather-grove-booking' ),
			'waitlist'    => __( 'Waitlist', 'gather-grove-booking' ),
			'payments'    => __( 'Payments & receipts', 'gather-grove-booking' ),
			'memberships' => __( 'Memberships & passes', 'gather-grove-booking' ),
			'account'     => __( 'Account & sign-in', 'gather-grove-booking' ),
			'closures'    => __( 'Closures', 'gather-grove-booking' ),
		];
	}

	/**
	 * `staff` for mail to the studio's own people, else `members`.
	 */
	public static function audience( string $id ): string {
		$meta = AutomationType::get( $id );
		if ( null !== $meta ) {
			return 'client' === $meta['audience'] ? 'members' : 'staff';
		}
		return in_array( $id, self::STAFF_TRANSACTIONAL, true ) ? 'staff' : 'members';
	}

	/**
	 * `toggle` when the studio can switch it off, `always` when members need
	 * it (no switch).
	 */
	public static function switch( string $id ): string {
		if ( AutomationType::exists( $id ) || in_array( $id, self::TRANSACTIONAL_TOGGLES, true ) ) {
			return 'toggle';
		}
		// Rule 251: every other transactional email except the ones members
		// cannot do without (EmailControls::ALWAYS).
		if ( \GatherGrove\Booking\Notifications\EmailControls::can_switch_off( $id ) ) {
			return 'toggle';
		}
		return 'always';
	}

	/**
	 * Whether this message is one of the three transactional emails with
	 * their own setting.
	 */
	public static function is_transactional_toggle( string $id ): bool {
		return in_array( $id, self::TRANSACTIONAL_TOGGLES, true );
	}

	/**
	 * Fields another screen may show but not change, with why.
	 *
	 * @return array<string, string> field → plain reason.
	 */
	public static function locked( string $id ): array {
		if ( in_array( $id, self::LOCKED_CTA, true ) ) {
			return [ 'cta_url' => __( 'Filled in by Booking — each person gets their own link.', 'gather-grove-booking' ) ];
		}
		return [];
	}

	/**
	 * What Booking fills in around the studio's wording, in plain words.
	 *
	 * @return list<string>
	 */
	public static function fixed_parts( string $id ): array {
		$topic = self::TOPICS[ $id ] ?? '';
		$parts = [];

		if ( AutomationType::exists( $id ) ) {
			$parts[] = __( 'the details box (what, when and where)', 'gather-grove-booking' );
		} elseif ( 'closures' === $topic ) {
			$parts[] = __( 'the list of affected bookings and what happens to each', 'gather-grove-booking' );
		} elseif ( 'payments' === $topic ) {
			$parts[] = __( 'the amounts, items and payment details', 'gather-grove-booking' );
		} elseif ( in_array( $topic, [ 'bookings', 'courses', 'waitlist' ], true ) ) {
			$parts[] = __( 'the class details table (class, date, time, location, instructor)', 'gather-grove-booking' );
		}

		if ( in_array( $id, [ 'booking_confirmed', 'booking_cancelled', 'enrollment_confirmed', 'reminder' ], true ) ) {
			$parts[] = __( 'the cancellation terms', 'gather-grove-booking' );
		}
		if ( [] !== self::locked( $id ) ) {
			$parts[] = __( 'the personal link in the button', 'gather-grove-booking' );
		}
		if ( self::GROUP_MARKETING === self::group( $id ) ) {
			$parts[] = __( 'the unsubscribe link in the footer', 'gather-grove-booking' );
		}
		$parts[] = __( 'the studio header and footer', 'gather-grove-booking' );

		return $parts;
	}
}
