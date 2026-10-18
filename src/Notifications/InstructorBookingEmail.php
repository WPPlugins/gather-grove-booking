<?php
/**
 * Sends an immediate booking notification email to the instructor.
 *
 * Fired when a booking is confirmed and the instructor's cadence preference
 * is set to 'immediate'. Loads session, booking, and instructor data to
 * populate the instructor-booking-notification template.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\Logger;

final class InstructorBookingEmail extends EmailNotification {

	private string $recipient_email  = '';
	private string $instructor_name  = '';
	private string $client_name      = '';
	private string $class_name       = '';
	private string $formatted_date   = '';
	private string $location_name    = '';
	private int    $enrolled         = 0;
	private int    $capacity         = 0;
	private string $attendance_url   = '';
	private int    $instructor_id    = 0;

	/**
	 * @param int      $booking_id           Row ID in gg_bookings.
	 * @param int      $session_id           Row ID in gg_sessions.
	 * @param int|null $target_instructor_id Team Teaching: address this specific
	 *                                       instructor (co-instructor fan-out).
	 *                                       Null = the session's lead (default).
	 */
	public function __construct(
		private readonly int $booking_id,
		private readonly int $session_id,
		private readonly ?int $target_instructor_id = null
	) {
		$this->load();
	}

	// ── EmailNotification abstract methods ────────────────────────────────────

	public function get_recipient(): string {
		return $this->recipient_email;
	}

	protected function get_subject(): string {
		$stored = (string) SettingsManager::get( 'email.templates.instructor_booking.subject', '' );
		if ( '' !== $stored ) {
			return $this->replace_placeholders( $stored );
		}

		return sprintf(
			/* translators: 1: client name 2: class name */
			__( 'New booking: %1$s booked %2$s', 'gather-grove-booking' ),
			$this->client_name,
			$this->class_name
		);
	}

	protected function get_content(): string {
		$studio_name = (string) SettingsManager::get( 'branding.studio_name', 'Studio' );

		$stored_body = (string) SettingsManager::get( 'email.templates.instructor_booking.body', '' );
		$intro       = '' !== $stored_body ? $this->replace_placeholders( $stored_body ) : '';

		$tokens = [
			'{instructor_name}' => $this->instructor_name,
			'{class_name}'      => $this->class_name,
			'{session_date}'    => $this->formatted_date,
			'{client_name}'     => $this->client_name,
			'{enrolled}'        => (string) $this->enrolled,
			'{capacity}'        => (string) $this->capacity,
		];
		// Custom Labels (rule 124) so CTA / heading defaults and studio-typed
		// text can say {class_label_singular} etc.
		$tokens += $this->label_tokens();

		return $this->get_template(
			'instructor-booking-notification.php',
			[
				'instructor_name' => $this->instructor_name,
				'client_name'     => $this->client_name,
				'class_name'      => $this->class_name,
				'session_date'    => $this->formatted_date,
				'location_name'   => $this->location_name,
				'enrolled'        => $this->enrolled,
				'capacity'        => $this->capacity,
				'attendance_url'  => $this->attendance_url,
				'studio_name'     => $studio_name,
				'intro'           => $intro,
				'heading'         => $this->template_heading_for( 'instructor_booking', '', $tokens ),
				'extra_info' => $this->template_extra_info_for( 'instructor_booking', '', $tokens ),
				'cta_label'  => $this->template_cta_label_for( 'instructor_booking', __( 'View Attendance List', 'gather-grove-booking' ), $tokens ),
				'cta_url'    => $this->template_cta_url_for( 'instructor_booking', $this->attendance_url ),
				'signoff'         => $this->template_signoff_for( 'instructor_booking', '', $tokens ),
			]
		);
	}

	/**
	 * Replaces {placeholder} tokens in a subject or body template.
	 */
	private function replace_placeholders( string $text ): string {
		// Stored subject/body may use the label tokens the Placeholders hint
		// lists ({class_label_singular} …) — resolve them like the defaults do.
		$text = $this->replace_template_tokens( $text, $this->label_tokens( 0, (int) $this->instructor_id ) );
		return str_replace(
			[ '{instructor_name}', '{class_name}', '{session_date}', '{client_name}', '{enrolled}', '{capacity}' ],
			[ $this->instructor_name, $this->class_name, $this->formatted_date, $this->client_name, (string) $this->enrolled, (string) $this->capacity ],
			$text
		);
	}

	// ── Audit log overrides ───────────────────────────────────────────────────

	protected function get_notification_type(): string {
		return 'instructor_booking';
	}

	protected function get_related_id(): int {
		return $this->booking_id;
	}

	protected function get_related_type(): string {
		return 'booking';
	}

	/**
	 * Resolves the address a given instructor's booking mail should go to.
	 *
	 * Order matters and is deliberate: the `gg_instructor_email` meta wins, and
	 * only when it is empty do we fall back to the email of the linked WordPress
	 * user (`gg_instructor_user_id`). A studio may well want notifications going
	 * somewhere other than the person's login address.
	 *
	 * Shared with {@see \GatherGrove\Booking\Admin\Notices\InstructorNoEmailNotice}
	 * so the warning the studio sees is derived from exactly the rule the mailer
	 * applies — a second, drifting copy of this is how you end up warning about
	 * instructors who are fine, or staying quiet about ones who are not.
	 *
	 * @return string Empty string when the instructor is unreachable.
	 */
	public static function resolve_recipient_email( int $instructor_id ): string {
		$email = (string) get_post_meta( $instructor_id, 'gg_instructor_email', true );
		if ( '' !== $email ) {
			return $email;
		}

		$user_id = (int) get_post_meta( $instructor_id, 'gg_instructor_user_id', true );
		if ( $user_id > 0 ) {
			$user = get_user_by( 'id', $user_id );
			if ( $user && ! empty( $user->user_email ) ) {
				return (string) $user->user_email;
			}
		}

		return '';
	}

	// ── Data loading ──────────────────────────────────────────────────────────

	private function load(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$session = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT s.*,
					COALESCE(p.post_title, sp.post_title) AS class_name,
					ip.post_title AS instructor_name,
					lp.post_title AS location_name
				 FROM %i s
				 LEFT JOIN {$wpdb->prefix}posts p   ON s.class_id      = p.ID
				 LEFT JOIN {$wpdb->prefix}posts sp  ON s.service_id    = sp.ID
				 LEFT JOIN {$wpdb->prefix}posts ip  ON s.instructor_id = ip.ID
				 LEFT JOIN {$wpdb->prefix}posts lp  ON s.location_id   = lp.ID
				 WHERE s.id = %d",
				DbTables::sessions(),
				$this->session_id
			)
		);

		if ( ! $session ) {
			Logger::error(
				'InstructorBookingEmail: session not found.',
				[ 'session_id' => $this->session_id ]
			);
			return;
		}

		// Team Teaching: address a specific instructor when given (co-instructor
		// fan-out); otherwise the session's lead (default / back-compat).
		if ( null !== $this->target_instructor_id && $this->target_instructor_id > 0 ) {
			$this->instructor_id   = (int) $this->target_instructor_id;
			$this->instructor_name = (string) get_the_title( $this->instructor_id );
		} else {
			$this->instructor_id   = (int) $session->instructor_id;
			$this->instructor_name = $session->instructor_name ?? '';
		}
		$this->class_name      = $session->class_name ?? '';
		$this->location_name   = $session->location_name ?? '';
		$this->capacity        = (int) ( $session->capacity ?? 0 );

		// Resolve instructor email.
		$this->recipient_email = self::resolve_recipient_email( $this->instructor_id );

		if ( empty( $this->recipient_email ) ) {
			// ⚠️ WARNING, not info. Logger::info is emitted only under WP_DEBUG,
			// so on a production site this skip was completely silent: the studio
			// assigns an instructor, bookings come in, and nobody ever learns the
			// instructor is not being told. Surfaced in the admin too — see
			// Admin\Notices\InstructorNoEmailNotice, which uses this same
			// resolver so the two can never disagree about who is reachable.
			Logger::warning(
				'InstructorBookingEmail: instructor has no email address and no linked user — notification skipped.',
				[
					'instructor_id' => $this->instructor_id,
					'session_id'    => $this->session_id,
					'booking_id'    => $this->booking_id,
				]
			);
			return;
		}

		// Booking details.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$booking = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE id = %d",
				DbTables::bookings(),
				$this->booking_id
			)
		);

		if ( $booking ) {
			$this->client_name = $booking->guest_name ?? '';
			// gg_bookings.client_id is gg_clients.id — resolve to display_name via gg_clients + users.
			if ( empty( $this->client_name ) && ! empty( $booking->client_id ) ) {
				$display_name = (string) $wpdb->get_var(
					$wpdb->prepare(
						// A login-less seat (a named guest, a dependent) has no
						// WP user — its client row carries the name.
						"SELECT COALESCE( NULLIF( u.display_name, '' ), c.name, '' )
						 FROM %i c
						 LEFT JOIN {$wpdb->users} u ON u.ID = c.user_id
						 WHERE c.id = %d",
						DbTables::clients(),
						(int) $booking->client_id
					)
				);
				if ( '' !== $display_name ) {
					$this->client_name = $display_name;
				}
			}
		}

		// Current enrollment count.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->enrolled = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				 WHERE session_id = %d AND status = 'confirmed'",
				DbTables::bookings(),
				$this->session_id
			)
		);

		// Format session date/time in studio timezone.
		$timezone = DateTimeHelper::get_site_timezone();
		try {
			$dt = DateTimeHelper::to_local(
				DateTimeHelper::from_db( $session->start_datetime ),
				$timezone
			);
			$this->formatted_date = DateTimeHelper::i18n_format( $dt, 'l, F j \a\t g:i A' );
		} catch ( \Throwable ) {
			$this->formatted_date = $session->start_datetime;
		}

		// Attendance page URL.
		$this->attendance_url = add_query_arg(
			[
				'page'       => 'gg-booking-attendance',
				'session_id' => $this->session_id,
			],
			admin_url( 'admin.php' )
		);
	}
}
