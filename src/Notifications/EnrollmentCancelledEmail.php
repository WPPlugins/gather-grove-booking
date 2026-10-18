<?php
/**
 * Sends ONE course-cancellation email covering every released date.
 *
 * The cancel-side twin of EnrollmentConfirmedEmail (rule 157). Cancelling an
 * enrollment cascades through N child bookings, and each used to fire its own
 * BookingCancelledEmail — one per remaining week of the course — with the
 * session id in the reason line. This replaces all N with a single email that
 * lists the dates released and states the refund plainly.
 *
 * The per-session emails are suppressed by the fan-out, not merely skipped, so
 * nothing they carried is lost: the dates are here, the refund is here. See
 * Services\EnrollmentNotifier::cancel_fan_out().
 *
 * Recipient resolution mirrors EnrollmentConfirmedEmail exactly — WP user
 * first, then the household payer for a login-less dependent — so folding N
 * notices into one does not quietly re-route a dependent's mail.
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

final class EnrollmentCancelledEmail extends EmailNotification {

	private string $recipient_email     = '';
	private ?int   $recipient_user_id_v = null;

	private string $client_name       = '';
	private string $booked_for        = '';
	private string $class_name        = '';
	private int    $class_id          = 0;
	private string $currency          = 'USD';
	private float  $purchase_price    = 0.0;

	/** gg_clients.id of the enrolled member — drives the household CC. */
	private int    $subject_client_id = 0;

	/**
	 * One row per released session, in date order.
	 *
	 * @var array<int, array{date:string, time:string}>
	 */
	private array $sessions = [];

	/**
	 * @param int      $enrollment_id Row ID in gg_enrollments.
	 * @param string   $reason        Human-readable cancellation reason ('' for none).
	 * @param float    $refund_amount Amount refunded; 0 when none was due.
	 * @param bool     $refund_issued Whether the refund actually went through.
	 * @param int[]    $booking_ids   The child bookings released by this cancellation.
	 */
	public function __construct(
		private readonly int    $enrollment_id,
		private readonly string $reason = '',
		private readonly float  $refund_amount = 0.0,
		private readonly bool   $refund_issued = false,
		private readonly array  $booking_ids = []
	) {
		$this->load();
	}

	// ── EmailNotification abstract methods ────────────────────────────────────

	public function get_recipient(): string {
		return $this->recipient_email;
	}

	/**
	 * Copies the household's other responsible adults, the same rule the
	 * confirmation applied — a parent who enrolled a dependent stays on the
	 * thread when the course is cancelled.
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
		$stored = (string) SettingsManager::get( 'email.templates.enrollment_cancelled.subject', '' );
		if ( '' !== $stored ) {
			return $this->replace_placeholders( $stored );
		}

		if ( '' === $this->class_name ) {
			return __( 'Your enrollment has been cancelled', 'gather-grove-booking' );
		}

		return sprintf(
			/* translators: %s: class name */
			__( 'Your enrollment has been cancelled — %s', 'gather-grove-booking' ),
			$this->class_name
		);
	}

	protected function get_content(): string {
		$stored_body = (string) SettingsManager::get( 'email.templates.enrollment_cancelled.body', '' );
		$intro       = '' !== $stored_body ? $this->replace_placeholders( $stored_body ) : '';

		$tokens = array_merge(
			[
				'{client_name}'   => $this->client_name,
				'{class_name}'    => $this->class_name,
				'{session_count}' => (string) count( $this->sessions ),
				'{refund_amount}' => $this->refund_amount > 0.0 ? $this->format_currency( $this->refund_amount, $this->currency ) : '',
			],
			$this->label_tokens( $this->class_id )
		);

		$heading = $this->template_heading_for(
			'enrollment_cancelled',
			__( 'Your enrollment has been cancelled', 'gather-grove-booking' ),
			$tokens
		);

		return $this->get_template(
			'enrollment-cancelled.php',
			[
				'client_name'   => $this->client_name,
				'booked_for'    => $this->booked_for,
				'class_name'    => $this->class_name,
				'sessions'      => $this->sessions,
				'session_count' => count( $this->sessions ),
				'enrollment_id' => $this->enrollment_id,
				'reason'        => $this->reason,
				'refund_amount' => $this->refund_amount > 0.0
					? $this->format_currency( $this->refund_amount, $this->currency )
					: '',
				'refund_issued' => $this->refund_issued,
				'refund_failed' => $this->refund_amount > 0.0 && ! $this->refund_issued,
				'schedule_url'  => (string) SettingsManager::get( 'general.schedule_page_url', '' ),
				'intro'         => $intro,
				'heading'       => $heading,
				'extra_info'    => $this->template_extra_info_for( 'enrollment_cancelled', '', $tokens ),
				'cta_label'     => $this->template_cta_label_for( 'enrollment_cancelled', __( 'Browse our schedule', 'gather-grove-booking' ), $tokens ),
				'cta_url'       => $this->template_cta_url_for( 'enrollment_cancelled', (string) SettingsManager::get( 'general.schedule_page_url', '' ) ),
				'signoff'       => $this->template_signoff_for( 'enrollment_cancelled', '', $tokens ),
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
			[ '{client_name}', '{class_name}', '{session_count}', '{refund_amount}' ],
			[
				$this->client_name,
				$this->class_name,
				(string) count( $this->sessions ),
				$this->refund_amount > 0.0 ? $this->format_currency( $this->refund_amount, $this->currency ) : '',
			],
			$text
		);
	}

	// ── Audit log overrides ───────────────────────────────────────────────────

	protected function get_notification_type(): string {
		return 'enrollment_cancelled';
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
				'EnrollmentCancelledEmail: enrollment not found.',
				[ 'enrollment_id' => $this->enrollment_id ]
			);
			return;
		}

		$this->class_id          = (int) $enrollment->class_id;
		$this->subject_client_id = (int) $enrollment->client_id;
		$this->purchase_price    = (float) $enrollment->purchase_price;
		$this->currency          = ! empty( $enrollment->currency ) ? (string) $enrollment->currency : 'USD';
		$this->class_name        = (string) get_the_title( $this->class_id );

		$this->resolve_recipient();
		$this->load_sessions();
	}

	/**
	 * Resolves who this email is addressed to — the EnrollmentConfirmedEmail
	 * ladder: WP user first, then the household payer for a dependent.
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
	 * Builds the released-dates list — exactly the child bookings this
	 * cancellation retired, in date order. Past sessions the student attended
	 * are not in the list because they were not released (rule 11).
	 */
	private function load_sessions(): void {
		global $wpdb;

		$ids = array_values( array_filter( array_map( 'intval', $this->booking_ids ), static fn( int $id ): bool => $id > 0 ) );
		if ( [] === $ids ) {
			return;
		}

		$bookings_t = DbTables::bookings();
		$sessions_t = DbTables::sessions();

		// One literal statement (wp.org Round 12): read the enrollment's
		// cancelled children and keep the ones this cancellation released —
		// a course is a dozen rows at most, so the narrowing happens in PHP
		// rather than through a dynamic IN() list.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT b.id AS booking_id, s.start_datetime, s.location_id
				 FROM %i b
				 JOIN %i s ON s.id = b.session_id
				 WHERE b.enrollment_id = %d
				   AND b.status = 'cancelled'
				 ORDER BY s.start_datetime ASC, b.id ASC",
				$bookings_t,
				$sessions_t,
				$this->enrollment_id
			)
		);

		$rows = array_filter(
			(array) $rows,
			static fn( object $row ): bool => in_array( (int) ( $row->booking_id ?? 0 ), $ids, true )
		);

		if ( empty( $rows ) ) {
			return;
		}

		$site_tz = DateTimeHelper::get_site_timezone();

		foreach ( $rows as $row ) {
			$location_tz = (string) get_post_meta( (int) ( $row->location_id ?? 0 ), 'gg_location_timezone', true );
			$tz_name     = '' !== $location_tz ? $location_tz : $site_tz;

			$date = (string) $row->start_datetime;
			$time = '';
			try {
				$dt   = DateTimeHelper::from_db( (string) $row->start_datetime )->setTimezone( new \DateTimeZone( $tz_name ) );
				$date = DateTimeHelper::i18n_format( $dt, 'l, F j, Y' );
				$time = \GatherGrove\Booking\Utilities\DateTimeHelper::with_zone( $dt, 'g:i A' );
			} catch ( \Throwable $e ) {
				Logger::error(
					'EnrollmentCancelledEmail: date conversion failed.',
					[ 'enrollment_id' => $this->enrollment_id, 'error' => $e->getMessage() ]
				);
			}

			$this->sessions[] = [
				'date' => $date,
				'time' => $time,
			];
		}
	}
}
