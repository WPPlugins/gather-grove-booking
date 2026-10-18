<?php
/**
 * Sends a digest email summarising recent bookings for an instructor.
 *
 * Used by InstructorDigestDispatcher for daily and weekly digest cadences.
 * Bookings are grouped by session so that multiple bookings for the same
 * class appear together for easy scanning.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Utilities\DateTimeHelper;

final class InstructorDigestEmail extends EmailNotification {

	private string $email;

	/**
	 * @param int    $instructor_id   Instructor CPT post ID.
	 * @param string $instructor_name Instructor display name.
	 * @param array  $bookings        Raw booking rows from the digest query.
	 * @param string $cadence         'daily' or 'weekly'.
	 * @param string $email           Instructor email address.
	 */
	public function __construct(
		private readonly int    $instructor_id,
		private readonly string $instructor_name,
		private readonly array  $bookings,
		private readonly string $cadence,
		string $email
	) {
		$this->email = $email;
	}

	// ── EmailNotification abstract methods ────────────────────────────────────

	public function get_recipient(): string {
		return $this->email;
	}

	protected function get_subject(): string {
		$period = 'weekly' === $this->cadence
			? __( 'this week', 'gather-grove-booking' )
			: __( 'today', 'gather-grove-booking' );

		return sprintf(
			/* translators: 1: booking count 2: period label */
			_n(
				'You have %1$d new booking %2$s',
				'You have %1$d new bookings %2$s',
				count( $this->bookings ),
				'gather-grove-booking'
			),
			count( $this->bookings ),
			$period
		);
	}

	protected function get_content(): string {
		$studio_name = (string) SettingsManager::get( 'branding.studio_name', 'Studio' );
		$timezone    = DateTimeHelper::get_site_timezone();
		$period      = 'weekly' === $this->cadence
			? __( 'this week', 'gather-grove-booking' )
			: __( 'today', 'gather-grove-booking' );

		$formatted_bookings = [];
		foreach ( $this->bookings as $booking ) {
			try {
				$dt   = DateTimeHelper::to_local(
					DateTimeHelper::from_db( $booking->start_datetime ),
					$timezone
				);
				$date = DateTimeHelper::i18n_format( $dt, 'l, F j \a\t g:i A' );
			} catch ( \Throwable ) {
				$date = $booking->start_datetime;
			}

			$client_name = $booking->guest_name ?? '';
			// gg_bookings.client_id is gg_clients.id — resolve via gg_clients + users.
			if ( empty( $client_name ) && ! empty( $booking->client_id ) ) {
				global $wpdb;
				$display_name = (string) $wpdb->get_var(
					$wpdb->prepare(
						// A login-less seat (a named guest, an added seat's
						// guest) has no WP user — its client row has the name.
						"SELECT COALESCE( NULLIF( u.display_name, '' ), c.name, '' )
						 FROM %i c
						 LEFT JOIN {$wpdb->users} u ON u.ID = c.user_id
						 WHERE c.id = %d",
						DbTables::clients(),
						(int) $booking->client_id
					)
				);
				if ( '' !== $display_name ) {
					$client_name = $display_name;
				}
			}

			$formatted_bookings[] = [
				'client_name'    => $client_name,
				'class_name'     => $booking->class_name ?? '',
				'date'           => $date,
				'location_name'  => $booking->location_name ?? '',
				'enrolled'       => (int) ( $booking->enrolled ?? 0 ),
				'capacity'       => (int) ( $booking->capacity ?? 0 ),
				'session_id'     => (int) $booking->session_id,
				'attendance_url' => add_query_arg(
					[
						'page'       => 'gg-booking-attendance',
						'session_id' => (int) $booking->session_id,
					],
					admin_url( 'admin.php' )
				),
			];
		}

		return $this->get_template(
			'instructor-booking-digest.php',
			[
				'instructor_name' => $this->instructor_name,
				'bookings'        => $formatted_bookings,
				'cadence'         => $this->cadence,
				'period'          => $period,
				'studio_name'     => $studio_name,
			]
		);
	}

	// ── Audit log overrides ───────────────────────────────────────────────────

	protected function get_notification_type(): string {
		return 'instructor_digest';
	}

	protected function get_related_id(): int {
		return $this->instructor_id;
	}

	protected function get_related_type(): string {
		return 'instructor';
	}
}
