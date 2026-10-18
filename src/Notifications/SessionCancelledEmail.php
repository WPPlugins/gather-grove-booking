<?php
/**
 * Notifies every booked client that a session has been cancelled.
 *
 * Unlike other notification classes, send() iterates over the session's
 * bookings and dispatches one email per booking. Since 1.201.0 (rule 172)
 * SessionService::cancel_session() retires + refunds the bookings FIRST and
 * passes the per-booking outcomes in, so each email says where that
 * booking's money went. Without outcomes (legacy callers) it falls back to
 * the session's confirmed bookings and says nothing about money.  The
 * base class send() method is called for each booking; get_recipient(),
 * get_subject(), get_content(), and the audit-log overrides all read from
 * per-iteration instance state that is updated before each parent::send().
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\Logger;

final class SessionCancelledEmail extends EmailNotification {

	// ── Session-level data (set once, shared across all iterations) ───────────
	private string $class_name       = '';
	private string $session_date     = '';
	private string $session_time     = '';
	private string $location_name    = '';
	private string $location_timezone = '';

	// ── Per-recipient state (mutated on every loop iteration) ─────────────────
	private string $current_recipient     = '';
	private ?int   $current_user_id       = null;
	private string $current_client_name   = '';
	private int    $current_booking_id_v  = 0;
	/** @var list<string> */
	private array  $current_refund_lines  = [];
	private string $current_booked_for    = '';
	/** @var list<string> */
	private array  $current_seat_names    = [];

	/** Emails actually handed to the mailer by the last send(). */
	private int $sent = 0;

	// ── Stored intro (resolved once per send(), reused per-iteration) ─────────
	private string $stored_intro = '';

	/**
	 * @param int    $session_id           Row ID in gg_sessions.
	 * @param string $cancellation_reason  Human-readable reason, shown to clients.
	 * @param bool   $credit_issued        Whether studio credit was issued as compensation.
	 * @param array|null $bookings          Retired-booking rows from cancel_session()
	 *                                      (BookingService::outcomes_for() shape), or null
	 *                                      to read the session's confirmed bookings.
	 */
	public function __construct(
		private readonly int    $session_id,
		private readonly string $cancellation_reason = '',
		private readonly bool   $credit_issued       = false,
		private readonly ?array $bookings            = null
	) {}

	/** Number of emails sent by the last send(). */
	public function sent_count(): int {
		return $this->sent;
	}

	// ── EmailNotification abstract methods (use per-iteration state) ──────────

	public function get_recipient(): string {
		return $this->current_recipient;
	}

	protected function get_subject(): string {
		$stored = (string) SettingsManager::get( 'email.templates.session_cancelled.subject', '' );
		if ( '' !== $stored ) {
			return $this->replace_placeholders( $stored );
		}

		if ( empty( $this->class_name ) ) {
			return $this->subject_with_labels(
				__( '{class_label_singular} Cancelled', 'gather-grove-booking' ),
				$this->label_tokens()
			);
		}

		return $this->subject_with_labels(
			sprintf(
				/* translators: 1: class name  2: date */
				__( '{class_label_singular} Cancelled – %1$s on %2$s', 'gather-grove-booking' ),
				$this->class_name,
				$this->session_date
			),
			$this->label_tokens()
		);
	}

	protected function get_content(): string {
		$tokens = [
			'{client_name}'  => $this->current_client_name,
			'{class_name}'   => $this->class_name,
			'{session_date}' => $this->session_date,
		];
		// Custom Labels (rule 124) so CTA / heading defaults and studio-typed
		// text can say {class_label_singular} etc.
		$tokens += $this->label_tokens();

		return $this->get_template(
			'session-cancelled.php',
			[
				'client_name'         => $this->current_client_name,
				'class_name'          => $this->class_name,
				'session_date'        => $this->session_date,
				'session_time'        => $this->session_time,
				'cancellation_reason' => $this->cancellation_reason,
				'credit_issued'       => $this->credit_issued,
				'refund_lines'        => $this->current_refund_lines,
				'booked_for'          => $this->current_booked_for,
				'seat_names'          => $this->current_seat_names,
				'schedule_url'        => home_url( '/' ),
				'intro'               => $this->stored_intro,
				'heading'             => $this->template_heading_for( 'session_cancelled', '', $tokens ),
				'extra_info' => $this->template_extra_info_for( 'session_cancelled', '', $tokens ),
				'cta_label'  => $this->template_cta_label_for( 'session_cancelled', __( 'View our schedule', 'gather-grove-booking' ), $tokens ),
				'cta_url'    => $this->template_cta_url_for( 'session_cancelled', home_url( "/" ) ),
				'signoff'             => $this->template_signoff_for( 'session_cancelled', '', $tokens ),
			]
		);
	}

	/**
	 * Replaces {placeholder} tokens.
	 *
	 * {client_name} uses the per-iteration name for the subject; for the
	 * intro body the replacement happens once before the loop and
	 * {client_name} is left blank so the salutation already shown in the
	 * template isn't duplicated.
	 */
	private function replace_placeholders( string $text, bool $include_client = true ): string {
		// Stored subject/body may use the label tokens the Placeholders hint
		// lists ({class_label_singular} …) — resolve them like the defaults do.
		$text = $this->replace_template_tokens( $text, $this->label_tokens() );
		return str_replace(
			[ '{client_name}', '{class_name}', '{session_date}' ],
			[ $include_client ? $this->current_client_name : '', $this->class_name, $this->session_date ],
			$text
		);
	}

	// ── Audit log overrides ───────────────────────────────────────────────────

	protected function get_notification_type(): string {
		return 'session_cancelled';
	}

	/**
	 * Logs per-booking related_id so each audit row identifies a specific booking.
	 */
	protected function get_related_id(): int {
		return $this->current_booking_id_v;
	}

	protected function get_related_type(): string {
		return 'booking';
	}

	protected function get_recipient_user_id(): ?int {
		return $this->current_user_id;
	}

	// ── Overridden send(): loop over all confirmed bookings ───────────────────

	/**
	 * Sends one cancellation email per booking.
	 *
	 * Returns true only when every individual send succeeds.
	 * Returns true (with no sends) when there are no bookings.
	 *
	 * @return bool
	 */
	public function send(): bool {
		$this->sent = 0;

		if ( ! $this->load_session() ) {
			return false;
		}

		// Resolve the stored intro once (not per-iteration) so we don't
		// repeat the SettingsManager lookup for every recipient.
		$stored_body        = (string) SettingsManager::get( 'email.templates.session_cancelled.body', '' );
		$this->stored_intro = '' !== $stored_body
			? $this->replace_placeholders( $stored_body, false )
			: '';

		$rows = $this->bookings ?? $this->confirmed_booking_rows();
		if ( empty( $rows ) ) {
			return true;
		}

		$all_sent = true;

		// One email per ADDRESS (rule 182 follow-up): the booker hears about
		// every seat on their booking and every added seat's money; anyone
		// else in a seat with an address of their own hears too; nobody gets
		// two copies. Outcomes only exist when the canceller retired the
		// bookings first (rule 172); the legacy path says nothing about money.
		$recipients = \GatherGrove\Booking\Services\SessionCancelNotifier::client_recipients( $rows, null !== $this->bookings );

		foreach ( $recipients as $person ) {
			$this->current_recipient    = (string) $person['email'];
			$this->current_client_name  = (string) $person['name'];
			$this->current_user_id      = $person['user_id'];
			$this->current_booked_for   = (string) $person['booked_for'];
			$this->current_booking_id_v = (int) $person['booking_id'];
			$this->current_refund_lines = (array) $person['refund_lines'];
			$this->current_seat_names   = (array) $person['seat_names'];

			if ( empty( $this->current_recipient ) ) {
				continue;
			}

			// Delegate to base class send() which calls get_recipient(),
			// get_subject(), get_content(), and write_log() for this iteration.
			if ( parent::send() ) {
				++$this->sent;
			} else {
				$all_sent = false;
			}
		}

		return $all_sent;
	}

	/**
	 * The session's confirmed bookings, in the outcome-row shape — the
	 * legacy recipient list for a caller that passed no outcomes.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function confirmed_booking_rows(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$bookings = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT b.id, b.client_id, b.guest_name, b.guest_email, b.parent_booking_id, b.payment_method
				 FROM %i b
				 WHERE b.session_id = %d AND b.status = 'confirmed'",
				DbTables::bookings(),
				$this->session_id
			)
		);

		$rows = [];
		foreach ( (array) $bookings as $booking ) {
			$rows[] = [
				'booking_id'        => (int) $booking->id,
				'client_id'         => (int) ( $booking->client_id ?? 0 ),
				'guest_email'       => (string) ( $booking->guest_email ?? '' ),
				'guest_name'        => (string) ( $booking->guest_name ?? '' ),
				'parent_booking_id' => (int) ( $booking->parent_booking_id ?? 0 ),
				'payment_method'    => (string) ( $booking->payment_method ?? '' ),
			];
		}
		return $rows;
	}

	// ── Data loading ──────────────────────────────────────────────────────────

	private function load_session(): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$session = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, class_id, location_id, start_datetime, end_datetime
				 FROM %i
				 WHERE id = %d",
				DbTables::sessions(),
				$this->session_id
			)
		);

		if ( ! $session ) {
			Logger::error(
				'SessionCancelledEmail: session not found.',
				[ 'session_id' => $this->session_id ]
			);
			return false;
		}

		// ── Class ─────────────────────────────────────────────────────────────
		$class_post       = get_post( (int) $session->class_id );
		$this->class_name = $class_post ? $class_post->post_title : '';

		// ── Location ─────────────────────────────────────────────────────────
		$location_id             = (int) $session->location_id;
		$location_post           = get_post( $location_id );
		$this->location_name     = $location_post ? $location_post->post_title : '';
		$this->location_timezone = (string) get_post_meta( $location_id, 'gg_location_timezone', true );

		if ( empty( $this->location_timezone ) ) {
			$this->location_timezone = DateTimeHelper::get_site_timezone();
		}

		// ── Dates ─────────────────────────────────────────────────────────────
		try {
			$tz = new \DateTimeZone( $this->location_timezone );
			$dt = DateTimeHelper::from_db( $session->start_datetime )->setTimezone( $tz );

			$this->session_date = DateTimeHelper::i18n_format( $dt, 'l, F j, Y' );
			$this->session_time = \GatherGrove\Booking\Utilities\DateTimeHelper::with_zone( $dt, 'g:i A' );
		} catch ( \Throwable $e ) {
			Logger::error( 'SessionCancelledEmail: date conversion failed.', [ 'error' => $e->getMessage() ] );
		}

		return true;
	}
}
