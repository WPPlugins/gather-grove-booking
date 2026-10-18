<?php
/**
 * Sends ONE course-enrollment confirmation covering every date of the course.
 *
 * This is the student-facing half of rule 157. An enrollment fans out into N
 * child bookings, and each one used to fire its own BookingConfirmedEmail — so
 * buying an eight-week course delivered eight near-identical confirmations,
 * differing only in the date line, on top of the purchase receipt. This
 * replaces all N of them with a single email that lists the whole schedule and
 * links one multi-date calendar invite.
 *
 * The per-session emails are not merely skipped: the enrollment fan-out
 * suppresses them (rule 53's transient) and sends this instead, so the
 * information they carried — dates, times, room, instructor, the .ics — is
 * preserved rather than lost. See Services\EnrollmentNotifier.
 *
 * @package GatherGrove\Booking\Notifications
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\Calendar\CalendarLinks;
use GatherGrove\Booking\Services\Calendar\EnrollmentInvite;
use GatherGrove\Booking\Utilities\CancellationPolicy;
use GatherGrove\Booking\Utilities\LocationAddress;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\Logger;

final class EnrollmentConfirmedEmail extends EmailNotification {

	private string $recipient_email     = '';
	private ?int   $recipient_user_id_v = null;

	private string $client_name         = '';
	private string $booked_for          = '';
	private string $class_name          = '';
	private int    $class_id            = 0;
	private string $location_name       = '';
	private string $location_address    = '';
	private string $instructor_name     = '';
	private int    $instructor_id       = 0;
	private float  $amount_paid         = 0.0;
	private string $currency            = 'USD';
	private string $cancellation_policy = '';
	private string $ics_url             = '';

	/** gg_clients.id of the enrolled member — drives the household CC. */
	private int    $subject_client_id   = 0;

	/** Any child booking being a demo purchase disables the calendar invite. */
	private bool   $is_demo             = false;

	/**
	 * One row per session of the course, in the order the student attends.
	 *
	 * @var array<int, array{date:string, time:string, location_name:string, instructor_name:string, gcal_url:string}>
	 */
	private array $sessions = [];

	/**
	 * @param int $enrollment_id Row ID in gg_enrollments.
	 */
	public function __construct( private readonly int $enrollment_id ) {
		$this->load();
	}

	// ── EmailNotification abstract methods ────────────────────────────────────

	public function get_recipient(): string {
		return $this->recipient_email;
	}

	/**
	 * Copies the household's other responsible adults (Co-Parent Flow), the
	 * same rule the per-session confirmation applied — a parent who enrolled a
	 * dependent stays on the thread.
	 *
	 * @return string[]
	 */
	protected function get_cc_recipients(): array {
		if ( $this->subject_client_id <= 0 ) {
			return [];
		}

		return \GatherGrove\Booking\Services\ClientService::household_copy_recipients(
			$this->subject_client_id,
			$this->recipient_email
		);
	}

	protected function get_subject(): string {
		$stored = (string) SettingsManager::get( 'email.templates.enrollment_confirmed.subject', '' );
		if ( '' !== $stored ) {
			return $this->replace_placeholders( $stored );
		}

		if ( '' === $this->class_name ) {
			return __( "You're enrolled", 'gather-grove-booking' );
		}

		return sprintf(
			/* translators: 1: class name  2: number of sessions */
			_n(
				"You're enrolled – %1\$s (%2\$d session)",
				"You're enrolled – %1\$s (%2\$d sessions)",
				count( $this->sessions ),
				'gather-grove-booking'
			),
			$this->class_name,
			count( $this->sessions )
		);
	}

	protected function get_content(): string {
		$stored_body = (string) SettingsManager::get( 'email.templates.enrollment_confirmed.body', '' );
		$intro       = '' !== $stored_body ? $this->replace_placeholders( $stored_body ) : '';

		$tokens = array_merge(
			[
				'{client_name}'     => $this->client_name,
				'{class_name}'      => $this->class_name,
				'{session_count}'   => (string) count( $this->sessions ),
				'{first_session}'   => $this->sessions[0]['date'] ?? '',
				'{location_name}'   => $this->location_name,
				'{instructor_name}' => $this->instructor_name,
			],
			$this->label_tokens( $this->class_id, $this->instructor_id )
		);

		$heading = $this->template_heading_for(
			'enrollment_confirmed',
			sprintf(
				/* translators: %s: client display name */
				__( "You're enrolled, %s!", 'gather-grove-booking' ),
				$this->client_name
			),
			$tokens
		);

		return $this->get_template(
			'enrollment-confirmed.php',
			[
				'client_name'         => $this->client_name,
				'booked_for'          => $this->booked_for,
				'class_name'          => $this->class_name,
				'sessions'            => $this->sessions,
				'session_count'       => count( $this->sessions ),
				'location_name'       => $this->location_name,
				'location_address'    => $this->location_address,
				'instructor_name'     => $this->instructor_name,
				'enrollment_id'       => $this->enrollment_id,
				'amount_paid'         => $this->amount_paid > 0.0
					? $this->format_currency( $this->amount_paid, $this->currency )
					: '',
				'cancellation_policy' => $this->cancellation_policy,
				'ics_url'             => $this->ics_url,
				'intro'               => $intro,
				'heading'             => $heading,
				'extra_info'          => $this->template_extra_info_for( 'enrollment_confirmed', '', $tokens ),
				'cta_label'           => $this->template_cta_label_for( 'enrollment_confirmed', __( 'Add all dates to your calendar', 'gather-grove-booking' ), $tokens ),
				'cta_url'             => $this->template_cta_url_for( 'enrollment_confirmed', $this->ics_url ),
				'signoff'             => $this->template_signoff_for( 'enrollment_confirmed', '', $tokens ),
			]
		);
	}

	/**
	 * Replaces {placeholder} tokens in a subject or body template.
	 */
	private function replace_placeholders( string $text ): string {
		// Stored subject/body may use the label tokens the Placeholders hint
		// lists ({class_label_singular} …) — resolve them like the defaults do.
		$text = $this->replace_template_tokens( $text, $this->label_tokens( (int) $this->class_id, (int) $this->instructor_id ) );
		return str_replace(
			[ '{client_name}', '{class_name}', '{session_count}', '{first_session}', '{location_name}', '{instructor_name}' ],
			[
				$this->client_name,
				$this->class_name,
				(string) count( $this->sessions ),
				$this->sessions[0]['date'] ?? '',
				$this->location_name,
				$this->instructor_name,
			],
			$text
		);
	}

	// ── Audit log overrides ───────────────────────────────────────────────────

	protected function get_notification_type(): string {
		return 'enrollment_confirmed';
	}

	protected function get_related_id(): int {
		return $this->enrollment_id;
	}

	protected function get_related_type(): string {
		return 'enrollment';
	}

	protected function get_recipient_user_id(): ?int {
		return $this->recipient_user_id_v;
	}

	// ── Data loading ──────────────────────────────────────────────────────────

	private function load(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$enrollment = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, client_id, class_id, purchase_price, currency
				 FROM %i
				 WHERE id = %d",
				DbTables::enrollments(),
				$this->enrollment_id
			)
		);

		if ( ! $enrollment ) {
			Logger::error(
				'EnrollmentConfirmedEmail: enrollment not found.',
				[ 'enrollment_id' => $this->enrollment_id ]
			);
			return;
		}

		$this->class_id          = (int) $enrollment->class_id;
		$this->subject_client_id = (int) $enrollment->client_id;
		$this->amount_paid       = (float) $enrollment->purchase_price;
		$this->currency          = ! empty( $enrollment->currency ) ? (string) $enrollment->currency : 'USD';

		$class_post       = get_post( $this->class_id );
		$this->class_name = $class_post ? (string) $class_post->post_title : '';

		$this->resolve_recipient();
		$this->load_sessions();

		// Calendar invite for the whole run. Withheld for a demo purchase for
		// the same reason the per-booking invite is — a sandbox enrollment must
		// never seed a real calendar.
		if ( ! $this->is_demo && [] !== $this->sessions ) {
			$this->ics_url = EnrollmentInvite::url_for( $this->enrollment_id );
		}

		// ── Refund terms (rule 184) ──────────────────────────────────────────
		// The terms the software applies, in plain words, then the studio's
		// own policy text if any. See CancellationPolicy / RefundTerms.
		$this->cancellation_policy = CancellationPolicy::notice( (int) $this->class_id, true );
	}

	/**
	 * Resolves who this email is addressed to.
	 *
	 * Mirrors BookingConfirmedEmail's ladder exactly — WP user first, then the
	 * household payer for a login-less dependent — so folding N confirmations
	 * into one does not quietly re-route a dependent's mail.
	 */
	private function resolve_recipient(): void {
		global $wpdb;

		if ( $this->subject_client_id <= 0 ) {
			return;
		}

		$wp_user_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT user_id FROM %i WHERE id = %d",
				DbTables::clients(),
				$this->subject_client_id
			)
		);

		$user = $wp_user_id > 0 ? get_userdata( $wp_user_id ) : null;
		if ( $user ) {
			$this->recipient_email     = (string) $user->user_email;
			$this->client_name         = (string) $user->display_name;
			$this->recipient_user_id_v = $wp_user_id;
			return;
		}

		// Family Accounts: a login-less dependent has no inbox — route to the
		// household payer and name the member in a "Booked for" row.
		$deliverable = \GatherGrove\Booking\Services\ClientService::deliverable_email( $this->subject_client_id );
		if ( '' === $deliverable ) {
			return;
		}

		$this->recipient_email = $deliverable;

		$member_name = (string) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT name FROM %i WHERE id = %d",
				DbTables::clients(),
				$this->subject_client_id
			)
		);
		if ( '' !== $member_name ) {
			$this->booked_for  = $member_name;
			$this->client_name = $member_name;
		}
	}

	/**
	 * Builds the schedule rows — one per child booking, in attendance order.
	 *
	 * Reads through the child bookings rather than the class's sessions so the
	 * list is exactly what the student holds a seat in: a session added to the
	 * class after they enrolled is not theirs, and a cancelled child drops out.
	 */
	private function load_sessions(): void {
		global $wpdb;

		$bookings_t = DbTables::bookings();
		$sessions_t = DbTables::sessions();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT b.id AS booking_id, b.is_demo,
				        s.id AS session_id, s.start_datetime, s.end_datetime,
				        s.location_id, s.instructor_id, s.virtual_url
				 FROM %i b
				 JOIN %i s ON s.id = b.session_id
				 WHERE b.enrollment_id = %d
				   AND b.status NOT IN ( 'cancelled', 'late_cancel' )
				 ORDER BY s.start_datetime ASC, b.id ASC",
				$bookings_t,
				$sessions_t,
				$this->enrollment_id
			)
		);

		if ( empty( $rows ) ) {
			return;
		}

		$site_tz = DateTimeHelper::get_site_timezone();

		foreach ( $rows as $row ) {
			if ( 1 === (int) ( $row->is_demo ?? 0 ) ) {
				$this->is_demo = true;
			}

			$location_post = get_post( (int) $row->location_id );
			$location_name = $location_post ? (string) $location_post->post_title : '';

			$instructor_post = get_post( (int) $row->instructor_id );
			$instructor_name = $instructor_post ? (string) $instructor_post->post_title : '';

			// The header pair is the FIRST session's — the common case is a
			// course that keeps one room and one teacher throughout, and the
			// per-row values below still carry any session that differs.
			if ( [] === $this->sessions ) {
				$this->location_name   = $location_name;
				$this->location_address = LocationAddress::single_line( (int) $row->location_id );
				$this->instructor_name = $instructor_name;
				$this->instructor_id   = (int) $row->instructor_id;
			}

			$location_tz = (string) get_post_meta( (int) $row->location_id, 'gg_location_timezone', true );
			$tz_name     = '' !== $location_tz ? $location_tz : $site_tz;

			$date = (string) $row->start_datetime;
			$time = '';
			try {
				$dt   = DateTimeHelper::from_db( (string) $row->start_datetime )->setTimezone( new \DateTimeZone( $tz_name ) );
				$date = DateTimeHelper::i18n_format( $dt, 'l, F j, Y' );
				$time = \GatherGrove\Booking\Utilities\DateTimeHelper::with_zone( $dt, 'g:i A' );
			} catch ( \Throwable $e ) {
				Logger::error(
					'EnrollmentConfirmedEmail: date conversion failed.',
					[ 'enrollment_id' => $this->enrollment_id, 'session_id' => (int) $row->session_id, 'error' => $e->getMessage() ]
				);
			}

			$this->sessions[] = [
				'date'            => $date,
				'time'            => $time,
				'location_name'   => '' !== $location_name ? $location_name : (string) ( $row->virtual_url ?? '' ),
				'instructor_name' => $instructor_name,
				'gcal_url'        => CalendarLinks::google_url(
					$this->class_name,
					CalendarLinks::utc_compact( (string) $row->start_datetime ),
					CalendarLinks::utc_compact( (string) $row->end_datetime ),
					CalendarLinks::join_details(
						sprintf(
							/* translators: %d: enrollment ID */
							__( 'Enrollment #%d', 'gather-grove-booking' ),
							$this->enrollment_id
						),
						(string) ( $row->virtual_url ?? '' )
					),
					LocationAddress::for_calendar(
						(int) $row->location_id,
						$location_name,
						(string) ( $row->virtual_url ?? '' )
					)
				),
			];
		}
	}
}
