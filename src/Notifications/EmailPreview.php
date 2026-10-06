<?php
/**
 * Renders any of Booking's templated emails with sample data — the Email
 * settings preview (Admin::ajax_email_preview) and Pulse → Messages
 * (BookingMessages::preview() / send_test(), rule 180) both come here, so the
 * two can never show different emails.
 *
 * Stored wording is used, with unsaved `$overrides` laid over it (the field a
 * studio is typing into right now). Sends nothing, logs nothing.
 *
 * @package GatherGrove\Booking\Notifications
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\EmailSettings;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Automations\MessageCatalog;

final class EmailPreview {

	/** The editable fields an override may carry. */
	public const FIELDS = [ 'subject', 'heading', 'body', 'extra_info', 'signoff', 'cta_label', 'cta_url' ];

	private function __construct() {
	}

	/**
	 * Unsaved field values, cleaned the way the preview always cleaned them.
	 *
	 * @param array<string, mixed> $raw field → value.
	 * @return array<string, string>
	 */
	public static function clean_overrides( array $raw ): array {
		$out = [];
		foreach ( self::FIELDS as $field ) {
			if ( ! isset( $raw[ $field ] ) || ! is_scalar( $raw[ $field ] ) ) {
				continue;
			}
			$out[ $field ] = 'cta_url' === $field
				? esc_url_raw( (string) $raw[ $field ] )
				: sanitize_textarea_field( (string) $raw[ $field ] );
		}
		return $out;
	}

	/**
	 * The rendered email for a template key.
	 *
	 * @param string                    $template_key  An EmailSettings template key (`booking_reminder`, …).
	 * @param array<string, mixed>      $tpl_overrides Unsaved field values.
	 * @param array<string, mixed>|null $styles        Style bag (null = the saved styles).
	 * @return array{subject:string, html:string}|\WP_Error
	 */
	public static function render( string $template_key, array $tpl_overrides = [], ?array $styles = null ): array|\WP_Error {
		$styles = $styles ?? EmailSettings::get_styles();

		$template_map = [
			'booking_confirmed'     => 'booking-confirmed.php',
			'booking_cancelled'     => 'booking-cancelled.php',
			'booking_reminder'      => 'booking-reminder.php',
			'instructor_booking'    => 'instructor-booking-notification.php',
			'enrollment_confirmed'  => 'enrollment-confirmed.php',
			'enrollment_cancelled'  => 'enrollment-cancelled.php',
			'instructor_enrollment' => 'instructor-enrollment-notification.php',
			'session_cancelled'     => 'session-cancelled.php',
			'instructor_session_cancelled' => 'session-cancelled-digest.php',
			'waitlist_session_cancelled'   => 'session-cancelled-digest.php',
			'closure_notice'               => 'closure-notice.php',
			'closure_notice_waitlist'      => 'closure-notice.php',
			'closure_notice_instructor'    => 'closure-notice.php',
			'closure_reminder'             => 'closure-notice.php',
			'closure_summary'              => 'closure-summary.php',
			'closure_reopened'             => 'closure-notice.php',
			'closure_reopened_instructor'  => 'closure-notice.php',
			'waitlist_joined'       => 'waitlist-joined.php',
			'waitlist_notified'     => 'waitlist-notified.php',
			'substitute_assigned'   => 'substitute-assigned.php',
			'substitute_cleared'    => 'substitute-cleared.php',
			'invoice'               => 'invoice.php',
			'guest_account_welcome' => 'guest-account-welcome.php',
			'household_invite'      => 'household-invite.php',
		];

		// Every automation type renders through automation-generic.php — the
		// per-type variation comes from heading / intro / signoff / cta_label
		// / cta_url settings and the sample-data overrides below.
		foreach ( \GatherGrove\Booking\Automations\AutomationType::keys() as $automation_key ) {
			$template_map[ $automation_key ] = 'automation-generic.php';
		}

		$template_file = $template_map[ $template_key ] ?? 'booking-confirmed.php';
		$content_path  = GATHER_GROVE_PLUGIN_DIR . 'templates/' . $template_file;

		if ( ! file_exists( $content_path ) ) {
			return new \WP_Error( 'gg_message_no_preview', 'Template not found.' );
		}

		// Sample data covering every variable the templates may reference.
		$studio_name = (string) SettingsManager::get( 'branding.studio_name', (string) get_bloginfo( 'name' ) );

		$sample = [
			'client_name'              => 'Alex Johnson',
			'invited_name'             => 'Alex Johnson',
			'payer_name'               => 'Jordan Johnson',
			'accept_url'               => home_url( '/' ),
			'decline_url'              => home_url( '/' ),
			'class_name'               => 'Morning Flow Yoga',
			'session_date'             => 'Tuesday, April 22, 2026',
			'session_time'             => '9:00 AM',
			'session_when'             => 'Tuesday, April 22, 2026 · 9:00 AM',
			'location_name'            => 'The Studio',
			'location_address'         => '123 Studio Lane',
			'instructor_name'          => 'Jane Smith',
			'sub_name'                 => 'Jane Smith',
			'original_name'            => 'Sam Rivera',
			'original_instructor_name' => 'Sam Rivera',
			'studio_name'              => $studio_name,
			'display_name'             => 'Alex Johnson',
			'booking_id'                => 42,
			'amount_paid'              => '$25.00',
			'gcal_url'                 => '#',
			'virtual_url'              => '',
			'cancellation_policy'      => 'Cancellations accepted up to 12 hours before class.',
			'cancellation_reason'      => '',
			'credit_issued'            => false,
			// Session cancelled (rule 172): the payment outcome box, and the
			// digest templates' booked-count column (instructors only).
			'refund_lines'             => [ '$25.00 has been refunded to your card. It can take 5–10 business days to appear.' ],
			'booked_for'               => '',
			'show_booked'              => in_array( $template_key, [ 'instructor_session_cancelled', 'closure_notice_instructor' ], true ),
			// Studio closure (rule 173): one person's rows with their outcomes,
			// the staff summary's figures, and the closure tokens.
			'closure_title'            => 'Snow day',
			'closure_dates'            => 'Tuesday, January 12',
			'show_outcomes'            => in_array( $template_key, [ 'closure_notice', 'closure_reopened' ], true ),
			// A reopened session (1.211.0) is not struck through.
			'struck'                   => ! in_array( $template_key, [ 'closure_reopened', 'closure_reopened_instructor' ], true ),
			'waitlist_rows'            => 'closure_notice' === $template_key
				? [ [ 'class_name' => 'Wheel Throwing', 'date' => 'Tuesday, January 12, 2027', 'time' => '6:00 PM' ] ]
				: [],
			'rows'                     => [
				[
					'class_id'           => 0,
					'class_name'         => 'Morning Flow Yoga',
					'date'               => 'Tuesday, January 12, 2027',
					'time'               => '9:00 AM',
					'location_name'      => 'The Studio',
					'booked_for'         => '',
					'seats'              => 1,
					'booked'             => 6,
					'sub_request_closed' => 'closure_notice_instructor' === $template_key,
					'outcome_lines'      => [ 'closure_reopened' === $template_key ? 'Your spot was released and your payment returned, as our last email said. Book again to hold a place.' : '$25.00 has been refunded to your card. It can take 5–10 business days to appear.' ],
				],
				[
					'class_id'           => 0,
					'class_name'         => 'Kids Clay',
					'date'               => 'Tuesday, January 12, 2027',
					'time'               => '3:30 PM',
					'location_name'      => 'The Studio',
					'booked_for'         => 'Maya',
					'seats'              => 1,
					'booked'             => 4,
					'sub_request_closed' => false,
					'outcome_lines'      => [ 'closure_reopened' === $template_key ? 'You are booked in again — nothing to do.' : 'This date of your course will not run. The rest of your course carries on as planned.' ],
				],
			],
			'stats'                    => [
				[ 'label' => 'Sessions cancelled', 'value' => '9' ],
				[ 'label' => 'Bookings cancelled', 'value' => '41' ],
				[ 'label' => 'People affected', 'value' => '33' ],
				[ 'label' => 'Refunded to cards', 'value' => '$412.00' ],
				[ 'label' => 'Class-pack sessions returned', 'value' => '17' ],
			],
			'failures'                 => [],
			'refund_amount'            => '',
			'reason'                   => '',
			'enrolled'                 => 8,
			'capacity'                 => 12,
			'attendance_url'           => '#',
			'schedule_url'             => '#',
			'booking_url'              => '#',
			'accept_by_datetime'       => 'Monday, April 21, 2026 at 9:00 PM',
			'accept_window_hours'      => 12,
			'position'                 => 3,
			'reset_url'                => '#',
			'setup_url'                => '#',
			'verify_url'               => '#',
			'email'                    => 'alex@example.com',
			'context'                  => 'package',
			'is_today'                 => false,
			'intro'                    => '',
			'heading'                  => '',
			'signoff'                  => '',
			'cta_label'                => '',
			'cta_url'                  => '#',
			'details'                  => [],
			// Automation-specific sample tokens.
			'package_name'             => '10-Class Pack',
			'sessions_remaining'       => 3,
			'sessions_used'            => 7,
			'expires_date'             => 'May 15, 2026',
			'renews_date'              => 'May 22, 2026',
			'days_inactive'            => 45,
			'days_away'                => 72,
			'milestone'                => 25,
			'years'                    => 1,
			'type_name'                => 'Vinyasa',
			'count'                    => 8,
			'percent_full'             => 90,
			'seats_taken'              => 11,
			'threshold'                => 80,
			'booked'                   => 2,
			'invoice_number'           => 'INV-2026-0042',
			'amount'                   => '$58.00',
			'description'              => '5-class pack — sample preview',
			'payment_url'              => '#',
			'review_url'               => '#',
			'class_url'                => '#',
			'class_summary'            => 'A flowing 60-minute class blending breath and movement, beginner-friendly.',
			'old_when'                 => 'Tuesday, April 22, 2026 · 9:00 AM',
			'new_when'                 => 'Wednesday, April 23, 2026 · 10:00 AM',
			'old_location'             => 'The Studio',
			'new_location'             => 'The Studio Annex',
			'old_instructor'           => 'Jane Smith',
			'new_instructor'           => 'Sam Rivera',
			// Grace window + sliding scale (pwyw spec §6/§7a).
			'grace_date'               => 'May 6, 2026',
			'current_rate'             => '$650.00',
			'band'                     => '$500.00 – $800.00',
			'note'                     => 'This is a sliding scale. Everyone pays what they can within this range. We will never ask you to explain your number.',
			// Course enrollment (rule 157) — one email covering N dates, so
			// the preview needs a real multi-row schedule rather than the
			// single session_date/session_time pair above.
			'enrollment_id'            => 18,
			'session_count'            => 4,
			'ics_url'                  => '#',
			'roster_url'               => '#',
			'booked_for'               => '',
			'sessions'                 => [
				[
					'date'            => 'Monday, September 21, 2026',
					'time'            => '5:30 PM',
					'location_name'   => 'The Studio',
					'instructor_name' => 'Jane Smith',
					'gcal_url'        => '#',
					'class_name'      => 'Morning Flow Yoga',
					'booked'          => 6,
					'enrolled'        => 6,
					'capacity'        => 12,
				],
				[
					'date'            => 'Monday, September 28, 2026',
					'time'            => '5:30 PM',
					'location_name'   => 'The Studio',
					'instructor_name' => 'Jane Smith',
					'gcal_url'        => '#',
					'class_name'      => 'Morning Flow Yoga',
					'booked'          => 6,
					'enrolled'        => 6,
					'capacity'        => 12,
				],
				[
					'date'            => 'Monday, October 5, 2026',
					'time'            => '5:30 PM',
					'location_name'   => 'The Studio',
					'instructor_name' => 'Jane Smith',
					'gcal_url'        => '#',
					'class_name'      => 'Morning Flow Yoga',
					'booked'          => 6,
					'enrolled'        => 5,
					'capacity'        => 12,
				],
				[
					'date'            => 'Monday, October 12, 2026',
					'time'            => '5:30 PM',
					'location_name'   => 'The Studio',
					'instructor_name' => 'Jane Smith',
					'gcal_url'        => '#',
					'class_name'      => 'Morning Flow Yoga',
					'booked'          => 6,
					'enrolled'        => 5,
					'capacity'        => 12,
				],
			],
		];

		// Resolve all stored template fields for this key so the preview
		// mirrors exactly what the real email will show. Fall back to the
		// TEMPLATE_KEYS defaults when the studio has not customized.
		// Unsaved field values (template_overrides) win over stored values
		// so the iframe reflects whatever the studio is typing right now.
		$template_keys     = EmailSettings::get_template_keys();
		$tk_info           = $template_keys[ $template_key ] ?? [];

		$tpl_overrides = self::clean_overrides( $tpl_overrides );

		$resolve_field = static function ( string $field ) use ( $template_key, $tpl_overrides ): string {
			if ( array_key_exists( $field, $tpl_overrides ) ) {
				return (string) $tpl_overrides[ $field ];
			}
			return (string) SettingsManager::get( 'email.templates.' . $template_key . '.' . $field, '' );
		};

		$stored_subject    = $resolve_field( 'subject' );
		$stored_heading    = $resolve_field( 'heading' );
		$stored_body       = $resolve_field( 'body' );
		$stored_extra_info = $resolve_field( 'extra_info' );
		$stored_signoff    = $resolve_field( 'signoff' );
		$stored_cta_label  = $resolve_field( 'cta_label' );
		$stored_cta_url    = $resolve_field( 'cta_url' );

		// The low sign-ups alert's {threshold} is a head count, not the
		// capacity % the full alert shares the key with; {session_date} is
		// its short subject-line date (1.209.0, rule 179).
		if ( 'class_under_enrolled_alert' === $template_key ) {
			$sample['threshold']    = 4;
			$sample['session_date'] = 'Tue Apr 22';
		}

		// Token replacement on every field so {client_name} etc. resolve
		// to the sample values the studio sees in the iframe.
		$placeholder_tokens = [];
		foreach ( $sample as $sk => $sv ) {
			if ( is_scalar( $sv ) ) {
				$placeholder_tokens[ '{' . $sk . '}' ] = (string) $sv;
			}
		}
		// Label tokens resolve in the preview exactly as at send time — the
		// same map every sender merges (LabelHelper::email_tokens()).
		$placeholder_tokens += \GatherGrove\Booking\Utilities\LabelHelper::email_tokens();
		$replace = static function ( string $text ) use ( $placeholder_tokens ): string {
			return '' === $text ? $text : str_replace( array_keys( $placeholder_tokens ), array_values( $placeholder_tokens ), $text );
		};

		$sample['intro']      = $replace( '' !== $stored_body       ? $stored_body       : (string) ( $tk_info['body']       ?? '' ) );
		$sample['heading']    = $replace( '' !== $stored_heading    ? $stored_heading    : (string) ( $tk_info['heading']    ?? '' ) );
		if ( ! empty( $tk_info['notice_default'] ) ) {
			// Notice callouts: never saved → default text; saved blank → hidden.
			$gg_saved_notice      = array_key_exists( 'extra_info', $tpl_overrides )
				? (string) $tpl_overrides['extra_info']
				: SettingsManager::get( 'email.templates.' . $template_key . '.extra_info', null );
			$sample['extra_info'] = $replace( null === $gg_saved_notice ? EmailSettings::default_notice( $template_key ) : trim( (string) $gg_saved_notice ) );
		} else {
			$sample['extra_info'] = $replace( '' !== $stored_extra_info ? $stored_extra_info : (string) ( $tk_info['extra_info'] ?? '' ) );
		}
		$sample['signoff']    = $replace( '' !== $stored_signoff    ? $stored_signoff    : (string) ( $tk_info['signoff']    ?? '' ) );
		$sample['cta_label']  = $replace( '' !== $stored_cta_label  ? $stored_cta_label  : (string) ( $tk_info['cta_label']  ?? '' ) );
		if ( '' !== $stored_cta_url ) {
			$sample['cta_url'] = $stored_cta_url;
		}

		// For automation-generic preview, supply a sensible details card.
		if ( 'automation-generic.php' === $template_file ) {
			$sample['details'] = self::details_for_automation( $template_key, $sample );
		}

		// The subject as the email would carry it, with the sample data.
		$gg_preview_subject = $replace( '' !== $stored_subject ? $stored_subject : (string) ( $tk_info['subject'] ?? '' ) );

		// Inject all vars into scope and render the inner content template.
		$notification = null;
		foreach ( array_merge( $sample, [ 'styles' => $styles ] ) as $__k => $__v ) {
			if ( 1 === preg_match( '/^[a-zA-Z_]\w*$/', $__k ) ) {
				$$__k = $__v;
			}
		}

		// One straight-line open/close; the catch discards the buffer before
		// rethrowing so a throwing template cannot leave it open.
		ob_start();
		try {
			include $content_path;
		} catch ( \Throwable $e ) {
			ob_end_clean();
			throw $e;
		}
		$content = (string) ob_get_clean();

		// Marketing automations carry the unsubscribe footer (rule 180, G5):
		// preview it as the member will see it, with a link that goes nowhere.
		$gg_preview_id       = (string) ( MessageCatalog::id_for_template( $template_key ) ?? $template_key );
		$gg_preview_context  = [];
		if ( MessageCatalog::GROUP_MARKETING === MessageCatalog::group( $gg_preview_id ) ) {
			$gg_preview_footer = MarketingMail::preview_footer( $styles );
			if ( '' !== $gg_preview_footer['html'] ) {
				$content                             .= $gg_preview_footer['html'];
				$gg_preview_context['hide_footer_note'] = $gg_preview_footer['hide_footer_note'];
			}
		}
		$gg_preview_footer_line = 'staff' === MessageCatalog::audience( $gg_preview_id )
			? EmailSettings::staff_footer_fallback( $studio_name )
			: EmailSettings::footer_fallback( $studio_name );

		$html = \GatherGrove\Core\Email\Layout::render(
			$content,
			$styles,
			array(
				'subject'         => $gg_preview_subject,
				'studio_name'     => $studio_name,
				'footer_fallback' => $gg_preview_footer_line,
			) + $gg_preview_context
		);

		return [
			'subject' => $gg_preview_subject,
			'html'    => $html,
		];
	}

	/**
	 * Per-automation sample details rows for the preview iframe. Uses the
	 * pre-populated sample data so studios see realistic copy without
	 * needing real bookings/packages on file.
	 *
	 * @param array<string, mixed> $sample
	 *
	 * @return array<int, array{label:string, value:string}>
	 */
	private static function details_for_automation( string $type, array $sample ): array {
		$type_lookup = [
			'post_class_followup'         => [ 'Class', 'Instructor', 'When' ],
			'pre_class_prep'              => [ 'Class', 'When', 'Where' ],
			'pre_class_roster'            => [ 'Class', 'When', 'Location', 'Booked' ],
			'package_expiring_soon'       => [ 'Package', 'Remaining', 'Expires' ],
			'package_completed'           => [ 'Package', 'Sessions completed' ],
			'membership_renewal_reminder' => [ 'Membership', 'Renews' ],
			'class_full_alert'            => [ 'Class', 'When', 'Location', 'Capacity', 'Threshold' ],
			'class_under_enrolled_alert'  => [ 'Class', 'When', 'Location', 'Instructor', 'Signed up', 'Seat capacity' ],
			'session_changed'             => [ 'Was', 'Now', 'Location was', 'Location now' ],
			'substitute_assigned_client'  => [ 'Class', 'When', 'Instructor', 'Originally' ],
			'waitlist_expiry_reminder'    => [ 'Class', 'When', 'Position' ],
			'new_class_announcement'      => [ 'About' ],
			'membership_grace_ending'     => [ 'Membership', 'Access continues until' ],
			'membership_grace_expired'    => [ 'Membership' ],
			'membership_rate_check_in'    => [ 'Membership', 'Your current rate', 'The range' ],
			'membership_tuition_ready'    => [ 'For', 'Amount', 'Due' ],
			'membership_invoice_due_soon' => [ 'For', 'Amount', 'Due' ],
			'membership_late_fee_warning' => [ 'Arthur' ],
			'membership_late_fee_applied' => [ 'Arthur' ],
		];

		if ( ! isset( $type_lookup[ $type ] ) ) {
			return [];
		}

		// Static label → sample-value map for preview rows.
		$value_map = [
			'Class'              => $sample['class_name'],
			'Instructor'         => $sample['instructor_name'],
			'When'               => $sample['session_when'],
			'Where'              => $sample['location_name'] . ' · ' . $sample['location_address'],
			'Location'           => $sample['location_name'],
			'Booked'             => $sample['booked'] . ' / ' . $sample['capacity'],
			'Package'            => $sample['package_name'],
			'Remaining'          => $sample['sessions_remaining'] . ' sessions',
			'Sessions completed' => (string) $sample['sessions_used'],
			'Expires'            => $sample['expires_date'],
			'Membership'         => $sample['package_name'],
			'Renews'             => $sample['renews_date'],
			'Capacity'           => $sample['seats_taken'] . ' / ' . $sample['capacity'] . ' (' . $sample['percent_full'] . '%)',
			'Threshold'          => $sample['threshold'] . '%',
			'Minimum'            => (string) $sample['threshold'],
			'Signed up'          => $sample['booked'] . ' of ' . $sample['threshold'] . ' minimum',
			'Seat capacity'      => (string) $sample['capacity'],
			'Was'                => $sample['old_when'],
			'Now'                => $sample['new_when'],
			'Location was'       => $sample['old_location'],
			'Location now'       => $sample['new_location'],
			'Originally'         => $sample['original_instructor_name'],
			'Position'           => '#' . $sample['position'],
			'About'              => $sample['class_summary'],
			'Access continues until' => $sample['grace_date'],
			'Your current rate'  => $sample['current_rate'],
			'The range'          => $sample['band'],
			// Tuition billing (1.214.0 / 1.236.0).
			'For'                => 'Arthur',
			'Amount'             => '$800.00',
			'Due'                => 'June 1, 2026',
			'Arthur'             => 'membership_late_fee_applied' === $type
				? 'Fee 1: $50.00 · $50.00 in late fees so far · next on June 13, 2026'
				: '$800.00 owed · $50.00 fee on June 6, 2026',
		];

		$rows = [];
		foreach ( $type_lookup[ $type ] as $label ) {
			// The row labels a sender prints from Custom Labels (rule 124).
			$display = match ( $label ) {
				'Class'      => \GatherGrove\Booking\Utilities\LabelHelper::class_singular(),
				'Instructor' => \GatherGrove\Booking\Utilities\LabelHelper::instructor_singular(),
				'Seat capacity' => 'Capacity',
				default      => $label,
			};
			$rows[] = [
				'label' => $display,
				'value' => (string) ( $value_map[ $label ] ?? '' ),
			];
		}
		return $rows;
	}
}
