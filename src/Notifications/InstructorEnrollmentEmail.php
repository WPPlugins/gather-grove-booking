<?php
/**
 * Tells an instructor about a course enrollment — once, for the whole run.
 *
 * The instructor-facing half of rule 157. An enrollment fans out into N child
 * bookings, and the immediate-cadence handler used to fire one
 * InstructorBookingEmail per child: the instructor of a four-week course was
 * told four times, seconds apart, that one student had joined. This says it
 * once and lists every date the student is now on the roster for.
 *
 * Cadence still governs delivery — this is the 'immediate' branch only.
 * Digest instructors are unaffected: InstructorDigestDispatcher reads the
 * bookings table directly, so the same enrollment already reached them as
 * grouped rows in one daily/weekly email.
 *
 * @package GatherGrove\Booking\Notifications
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\Logger;

final class InstructorEnrollmentEmail extends EmailNotification {

	private string $recipient_email = '';
	private string $instructor_name = '';
	private string $client_name     = '';
	private string $class_name      = '';
	private int    $class_id        = 0;
	private string $location_name   = '';
	private string $roster_url      = '';
	private int    $first_session_id = 0;

	/**
	 * One row per session the enrolling student now holds a seat in.
	 *
	 * @var array<int, array{date:string, enrolled:int, capacity:int}>
	 */
	private array $sessions = [];

	/**
	 * @param int $enrollment_id Row ID in gg_enrollments.
	 * @param int $instructor_id ggrove_instructor post ID to address.
	 */
	public function __construct(
		private readonly int $enrollment_id,
		private readonly int $instructor_id
	) {
		$this->load();
	}

	// ── EmailNotification abstract methods ────────────────────────────────────

	public function get_recipient(): string {
		return $this->recipient_email;
	}

	protected function get_subject(): string {
		$stored = (string) SettingsManager::get( 'email.templates.instructor_enrollment.subject', '' );
		if ( '' !== $stored ) {
			return $this->replace_placeholders( $stored );
		}

		return sprintf(
			/* translators: 1: client name 2: class name */
			__( 'New enrollment: %1$s joined %2$s', 'gather-grove-booking' ),
			$this->client_name,
			$this->class_name
		);
	}

	protected function get_content(): string {
		$studio_name = (string) SettingsManager::get( 'branding.studio_name', 'Studio' );

		$stored_body = (string) SettingsManager::get( 'email.templates.instructor_enrollment.body', '' );
		$intro       = '' !== $stored_body ? $this->replace_placeholders( $stored_body ) : '';

		$tokens = [
			'{instructor_name}' => $this->instructor_name,
			'{class_name}'      => $this->class_name,
			'{client_name}'     => $this->client_name,
			'{session_count}'   => (string) count( $this->sessions ),
			'{first_session}'   => $this->sessions[0]['date'] ?? '',
		];

		return $this->get_template(
			'instructor-enrollment-notification.php',
			[
				'instructor_name' => $this->instructor_name,
				'client_name'     => $this->client_name,
				'class_name'      => $this->class_name,
				'location_name'   => $this->location_name,
				'sessions'        => $this->sessions,
				'session_count'   => count( $this->sessions ),
				'roster_url'      => $this->roster_url,
				'studio_name'     => $studio_name,
				'intro'           => $intro,
				'heading'         => $this->template_heading_for( 'instructor_enrollment', '', $tokens ),
				'extra_info'      => $this->template_extra_info_for( 'instructor_enrollment', '', $tokens ),
				'cta_label'       => $this->template_cta_label_for( 'instructor_enrollment', __( 'View Course Roster', 'gather-grove-booking' ), $tokens ),
				'cta_url'         => $this->template_cta_url_for( 'instructor_enrollment', $this->roster_url ),
				'signoff'         => $this->template_signoff_for( 'instructor_enrollment', '', $tokens ),
			]
		);
	}

	/**
	 * Replaces {placeholder} tokens in a subject or body template.
	 */
	private function replace_placeholders( string $text ): string {
		// Stored subject/body may use the label tokens the Placeholders hint
		// lists ({class_label_singular} …) — resolve them like the defaults do.
		$text = $this->replace_template_tokens( $text, $this->label_tokens( (int) $this->class_id ) );
		return str_replace(
			[ '{instructor_name}', '{class_name}', '{client_name}', '{session_count}', '{first_session}' ],
			[
				$this->instructor_name,
				$this->class_name,
				$this->client_name,
				(string) count( $this->sessions ),
				$this->sessions[0]['date'] ?? '',
			],
			$text
		);
	}

	// ── Audit log overrides ───────────────────────────────────────────────────

	protected function get_notification_type(): string {
		return 'instructor_enrollment';
	}

	protected function get_related_id(): int {
		return $this->enrollment_id;
	}

	protected function get_related_type(): string {
		return 'enrollment';
	}

	// ── Data loading ──────────────────────────────────────────────────────────

	private function load(): void {
		global $wpdb;

		// The same resolver the per-booking notification uses, so the two can
		// never disagree about which address an instructor is reachable at (and
		// so InstructorNoEmailNotice's warning stays accurate for both).
		$this->recipient_email = InstructorBookingEmail::resolve_recipient_email( $this->instructor_id );
		$this->instructor_name = (string) get_the_title( $this->instructor_id );

		if ( '' === $this->recipient_email ) {
			Logger::warning(
				'InstructorEnrollmentEmail: instructor has no email address and no linked user — notification skipped.',
				[ 'instructor_id' => $this->instructor_id, 'enrollment_id' => $this->enrollment_id ]
			);
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$enrollment = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, client_id, class_id FROM %i WHERE id = %d",
				DbTables::enrollments(),
				$this->enrollment_id
			)
		);

		if ( ! $enrollment ) {
			Logger::error(
				'InstructorEnrollmentEmail: enrollment not found.',
				[ 'enrollment_id' => $this->enrollment_id ]
			);
			$this->recipient_email = '';
			return;
		}

		$this->class_id   = (int) $enrollment->class_id;
		$class_post       = get_post( $this->class_id );
		$this->class_name = $class_post ? (string) $class_post->post_title : '';

		$this->client_name = $this->resolve_client_name( (int) $enrollment->client_id );
		$this->load_sessions();

		// The attendance list for the first date they'll be on — the same
		// destination the per-session notification offered, and a page that
		// actually filters to something. (The Enrollments screen has no
		// class filter, so a link there would land on an unfiltered list.)
		if ( $this->first_session_id > 0 ) {
			$this->roster_url = add_query_arg(
				[
					'page'       => 'gg-booking-attendance',
					'session_id' => $this->first_session_id,
				],
				admin_url( 'admin.php' )
			);
		}
	}

	/**
	 * Display name for the enrolling student — the WP account's name, falling
	 * back to the gg_clients row for a login-less dependent.
	 */
	private function resolve_client_name( int $client_id ): string {
		if ( $client_id <= 0 ) {
			return '';
		}

		global $wpdb;

		$name = (string) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE( NULLIF( u.display_name, '' ), c.name )
				 FROM %i c
				 LEFT JOIN {$wpdb->users} u ON u.ID = c.user_id
				 WHERE c.id = %d",
				DbTables::clients(),
				$client_id
			)
		);

		return $name;
	}

	/**
	 * The dates this enrollment put the student on, with each session's seat
	 * count as of send time — the roster line an instructor actually reads.
	 */
	private function load_sessions(): void {
		global $wpdb;

		$bookings_t = DbTables::bookings();
		$sessions_t = DbTables::sessions();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT s.id AS session_id, s.start_datetime, s.capacity, s.location_id,
				        ( SELECT COUNT(*) FROM %i cb
				          WHERE cb.session_id = s.id AND cb.status = 'confirmed' ) AS enrolled
				 FROM %i b
				 JOIN %i s ON s.id = b.session_id
				 WHERE b.enrollment_id = %d
				   AND b.status NOT IN ( 'cancelled', 'late_cancel' )
				 ORDER BY s.start_datetime ASC",
				$bookings_t,
				$bookings_t,
				$sessions_t,
				$this->enrollment_id
			)
		);

		if ( empty( $rows ) ) {
			return;
		}

		$timezone = DateTimeHelper::get_site_timezone();

		foreach ( $rows as $row ) {
			if ( [] === $this->sessions ) {
				$location_post          = get_post( (int) $row->location_id );
				$this->location_name    = $location_post ? (string) $location_post->post_title : '';
				$this->first_session_id = (int) $row->session_id;
			}

			$date = (string) $row->start_datetime;
			try {
				$date = DateTimeHelper::i18n_format( DateTimeHelper::to_local(
					DateTimeHelper::from_db( (string) $row->start_datetime ),
					$timezone
				), 'l, F j \a\t g:i A' );
			} catch ( \Throwable $e ) {
				Logger::error(
					'InstructorEnrollmentEmail: date conversion failed.',
					[ 'enrollment_id' => $this->enrollment_id, 'session_id' => (int) $row->session_id, 'error' => $e->getMessage() ]
				);
			}

			$this->sessions[] = [
				'date'     => $date,
				'enrolled' => (int) $row->enrolled,
				'capacity' => (int) $row->capacity,
			];
		}
	}
}
