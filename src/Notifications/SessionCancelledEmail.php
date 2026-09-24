<?php
/**
 * Notifies every confirmed attendee that a session has been cancelled.
 *
 * Unlike other notification classes, send() iterates over all confirmed
 * bookings for the session and dispatches one email per recipient.  The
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

	// ── Stored intro (resolved once per send(), reused per-iteration) ─────────
	private string $stored_intro = '';

	/**
	 * @param int    $session_id           Row ID in gg_sessions.
	 * @param string $cancellation_reason  Human-readable reason, shown to clients.
	 * @param bool   $credit_issued        Whether studio credit was issued as compensation.
	 */
	public function __construct(
		private readonly int    $session_id,
		private readonly string $cancellation_reason = '',
		private readonly bool   $credit_issued       = false
	) {}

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
	 * Sends one cancellation email to every confirmed attendee.
	 *
	 * Returns true only when every individual send succeeds.
	 * Returns true (with no sends) when there are no confirmed bookings.
	 *
	 * @return bool
	 */
	public function send(): bool {
		if ( ! $this->load_session() ) {
			return false;
		}

		// Resolve the stored intro once (not per-iteration) so we don't
		// repeat the SettingsManager lookup for every recipient.
		$stored_body        = (string) SettingsManager::get( 'email.templates.session_cancelled.body', '' );
		$this->stored_intro = '' !== $stored_body
			? $this->replace_placeholders( $stored_body, false )
			: '';

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$bookings = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT b.id, b.client_id, b.guest_name, b.guest_email
				 FROM %i b
				 WHERE b.session_id = %d AND b.status = 'confirmed'",
				DbTables::bookings(),
				$this->session_id
			)
		);

		if ( empty( $bookings ) ) {
			return true;
		}

		$all_sent = true;

		foreach ( $bookings as $booking ) {
			// ── Resolve recipient for this booking ────────────────────────────
			// gg_bookings.client_id is gg_clients.id — resolve to WP user via gg_clients.
			if ( ! empty( $booking->client_id ) ) {
				global $wpdb;
				$wp_user_id = (int) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT user_id FROM %i WHERE id = %d",
						DbTables::clients(),
						(int) $booking->client_id
					)
				);
				$user = $wp_user_id > 0 ? get_userdata( $wp_user_id ) : null;
				if ( $user ) {
					$this->current_recipient   = $user->user_email;
					$this->current_client_name = $user->display_name;
					$this->current_user_id     = $wp_user_id;
				} else {
					$this->current_recipient   = $booking->guest_email ?? '';
					$this->current_client_name = $booking->guest_name  ?? '';
					$this->current_user_id     = null;
				}
			} else {
				$this->current_recipient   = $booking->guest_email ?? '';
				$this->current_client_name = $booking->guest_name  ?? '';
				$this->current_user_id     = null;
			}

			$this->current_booking_id_v = (int) $booking->id;

			if ( empty( $this->current_recipient ) ) {
				continue;
			}

			// Delegate to base class send() which calls get_recipient(),
			// get_subject(), get_content(), and write_log() for this iteration.
			if ( ! parent::send() ) {
				$all_sent = false;
			}
		}

		return $all_sent;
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

			$this->session_date = $dt->format( 'l, F j, Y' );
			$this->session_time = $dt->format( 'g:i A' );
		} catch ( \Throwable $e ) {
			Logger::error( 'SessionCancelledEmail: date conversion failed.', [ 'error' => $e->getMessage() ] );
		}

		return true;
	}
}
