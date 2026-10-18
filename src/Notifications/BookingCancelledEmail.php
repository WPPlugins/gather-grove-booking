<?php
/**
 * Sends a booking-cancellation email to the client or guest.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\Logger;

final class BookingCancelledEmail extends EmailNotification {

	private string $recipient_email     = '';
	private ?int   $recipient_user_id_v = null;
	private string $client_name         = '';
	private string $class_name          = '';
	private string $session_date        = '';
	private string $session_time        = '';
	private float  $refund_amount       = 0.0;
	private string $currency            = 'USD';
	private string $location_timezone   = '';

	/**
	 * @param int    $booking_id  Row ID in gg_bookings.
	 * @param string $reason      Optional human-readable cancellation reason.
	 */
	public function __construct(
		private readonly int    $booking_id,
		private readonly string $reason = ''
	) {
		$this->load();
	}

	// ── EmailNotification abstract methods ────────────────────────────────────

	public function get_recipient(): string {
		return $this->recipient_email;
	}

	protected function get_subject(): string {
		$stored = (string) SettingsManager::get( 'email.templates.booking_cancelled.subject', '' );
		if ( '' !== $stored ) {
			return $this->replace_placeholders( $stored );
		}

		if ( empty( $this->class_name ) ) {
			return __( 'Booking Cancelled', 'gather-grove-booking' );
		}

		return sprintf(
			/* translators: 1: class name  2: date */
			__( 'Booking Cancelled – %1$s on %2$s', 'gather-grove-booking' ),
			$this->class_name,
			$this->session_date
		);
	}

	protected function get_content(): string {
		$stored_body = (string) SettingsManager::get( 'email.templates.booking_cancelled.body', '' );
		$intro       = '' !== $stored_body ? $this->replace_placeholders( $stored_body ) : '';

		$tokens = [
			'{client_name}'  => $this->client_name,
			'{class_name}'   => $this->class_name,
			'{session_date}' => $this->session_date,
			'{session_time}' => $this->session_time,
		];
		// Custom Labels (rule 124) so CTA / heading defaults and studio-typed
		// text can say {class_label_singular} etc.
		$tokens += $this->label_tokens();

		return $this->get_template(
			'booking-cancelled.php',
			[
				'client_name'   => $this->client_name,
				'class_name'    => $this->class_name,
				'session_date'  => $this->session_date,
				'session_time'  => $this->session_time,
				'refund_amount' => $this->refund_amount > 0.0
					? $this->format_currency( $this->refund_amount, $this->currency )
					: '',
				// What really happened to the money (1.184.0, rule 162).
				'refund_outcome' => \GatherGrove\Booking\Services\CancellationRefund::outcome_for_booking( $this->booking_id ),
				'reason'        => $this->reason,
				'booking_url'   => home_url(),
				'intro'         => $intro,
				'heading'       => $this->template_heading_for( 'booking_cancelled', __( 'Booking cancelled', 'gather-grove-booking' ), $tokens ),
				'extra_info' => $this->template_extra_info_for( 'booking_cancelled', '', $tokens ),
				'cta_label'  => $this->template_cta_label_for( 'booking_cancelled', __( 'Book another {class_label_singular_lower}', 'gather-grove-booking' ), $tokens ),
				'cta_url'    => $this->template_cta_url_for( 'booking_cancelled', home_url() ),
				'signoff'       => $this->template_signoff_for( 'booking_cancelled', '', $tokens ),
			]
		);
	}

	/**
	 * Replaces {placeholder} tokens in a subject or body template.
	 */
	private function replace_placeholders( string $text ): string {
		// Stored subject/body may use the label tokens the Placeholders hint
		// lists ({class_label_singular} …) — resolve them like the defaults do.
		$text = $this->replace_template_tokens( $text, $this->label_tokens() );
		return str_replace(
			[ '{client_name}', '{class_name}', '{session_date}', '{session_time}' ],
			[ $this->client_name, $this->class_name, $this->session_date, $this->session_time ],
			$text
		);
	}

	// ── Audit log overrides ───────────────────────────────────────────────────

	protected function get_notification_type(): string {
		return 'booking_cancelled';
	}

	protected function get_related_id(): int {
		return $this->booking_id;
	}

	protected function get_related_type(): string {
		return 'booking';
	}

	protected function get_recipient_user_id(): ?int {
		return $this->recipient_user_id_v;
	}

	// ── Data loading ──────────────────────────────────────────────────────────

	private function load(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT b.id, b.client_id, b.guest_name, b.guest_email,
				        b.amount_paid, b.currency,
				        s.start_datetime, s.class_id, s.location_id
				 FROM %i b
				 JOIN %i s ON s.id = b.session_id
				 WHERE b.id = %d",
				DbTables::bookings(),
				DbTables::sessions(),
				$this->booking_id
			)
		);

		if ( ! $row ) {
			Logger::error(
				'BookingCancelledEmail: booking not found.',
				[ 'booking_id' => $this->booking_id ]
			);
			return;
		}

		// ── Recipient ─────────────────────────────────────────────────────────
		// gg_bookings.client_id is gg_clients.id — resolve to WP user via gg_clients.
		if ( ! empty( $row->client_id ) ) {
			global $wpdb;
			$wp_user_id = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT user_id FROM %i WHERE id = %d",
					DbTables::clients(),
					(int) $row->client_id
				)
			);
			$user = $wp_user_id > 0 ? get_userdata( $wp_user_id ) : null;
			if ( $user ) {
				$this->recipient_email     = $user->user_email;
				$this->client_name         = $user->display_name;
				$this->recipient_user_id_v = $wp_user_id;
			}
		}

		if ( empty( $this->recipient_email ) ) {
			$this->recipient_email = $row->guest_email ?? '';
			$this->client_name     = $row->guest_name  ?? '';
		}

		// ── Class ─────────────────────────────────────────────────────────────
		$class_post       = get_post( (int) $row->class_id );
		$this->class_name = $class_post ? $class_post->post_title : '';

		// ── Location timezone ─────────────────────────────────────────────────
		$this->location_timezone = (string) get_post_meta( (int) $row->location_id, 'gg_location_timezone', true );
		if ( empty( $this->location_timezone ) ) {
			$this->location_timezone = DateTimeHelper::get_site_timezone();
		}

		// ── Dates ─────────────────────────────────────────────────────────────
		try {
			$tz = new \DateTimeZone( $this->location_timezone );
			$dt = DateTimeHelper::from_db( $row->start_datetime )->setTimezone( $tz );

			$this->session_date = DateTimeHelper::i18n_format( $dt, 'l, F j, Y' );
			$this->session_time = \GatherGrove\Booking\Utilities\DateTimeHelper::with_zone( $dt, 'g:i A' );
		} catch ( \Throwable $e ) {
			Logger::error( 'BookingCancelledEmail: date conversion failed.', [ 'error' => $e->getMessage() ] );
		}

		// ── Refund amount ─────────────────────────────────────────────────────
		// Refund amount = amount_paid for a full refund (actual refund logic
		// lives in the payment service; here we surface what was paid).
		$this->refund_amount = (float) ( $row->amount_paid ?? 0.0 );
		$this->currency      = ! empty( $row->currency ) ? $row->currency : 'USD';
	}
}
