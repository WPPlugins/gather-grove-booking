<?php
/**
 * Email to an instructor when seats are added to a booking (rule 182).
 *
 * One email per add, however many seats it added (rule 157: one purchase,
 * one email) — who is in each new seat, who added them, and the roster
 * count now. The per-seat `booking_payment_confirmed` events still fire for
 * every seat (Zoom, automations, Communities); only the instructor's
 * per-seat InstructorBookingEmail is silenced for added seats
 * (SeatEvents::settled( …, false )). Sent only to instructors whose cadence
 * is `immediate` — daily / weekly instructors already get each seat through
 * InstructorDigestDispatcher, which reads the bookings table.
 *
 * Operational (`instructor_seats_added`), declared through MessageHandshake.
 *
 * @package GatherGrove\Booking\Notifications
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\Booking;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\ClientService;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\Logger;

final class InstructorSeatsAddedEmail extends EmailNotification {

	private string $recipient_email = '';
	private string $instructor_name = '';
	private string $holder_name     = '';
	private string $class_name      = '';
	private int $class_id           = 0;
	private string $session_date    = '';
	private string $location_name   = '';
	private int $enrolled           = 0;
	private int $capacity           = 0;
	private string $attendance_url  = '';

	/** @var list<string> */
	private array $names = array();

	/**
	 * @param int   $booking_id       The booking that grew (parent).
	 * @param int[] $seat_booking_ids The added seat rows.
	 * @param int   $instructor_id    ggrove_instructor post id to address.
	 */
	public function __construct( private readonly int $booking_id, private readonly array $seat_booking_ids, private readonly int $instructor_id ) {
		$this->load();
	}

	public function get_recipient(): string {
		return $this->recipient_email;
	}

	/** The names in the new seats (for tests and the subject). @return list<string> */
	public function names(): array {
		return $this->names;
	}

	protected function get_subject(): string {
		return sprintf(
			/* translators: 1: number of seats added, 2: class name, 3: comma-separated names */
			_n( '%1$d seat added to %2$s: %3$s', '%1$d seats added to %2$s: %3$s', count( $this->names ), 'gather-grove-booking' ),
			count( $this->names ),
			$this->class_name,
			implode( ', ', $this->names )
		);
	}

	protected function get_content(): string {
		$tokens = array_merge(
			array(
				'{instructor_name}' => $this->instructor_name,
				'{class_name}'      => $this->class_name,
				'{session_date}'    => $this->session_date,
				'{client_name}'     => $this->holder_name,
				'{enrolled}'        => (string) $this->enrolled,
				'{capacity}'        => (string) $this->capacity,
			),
			$this->label_tokens( $this->class_id, $this->instructor_id )
		);

		return $this->get_template(
			'instructor-seats-added.php',
			array(
				'instructor_name' => $this->instructor_name,
				'holder_name'     => $this->holder_name,
				'class_name'      => $this->class_name,
				'session_date'    => $this->session_date,
				'location_name'   => $this->location_name,
				'names'           => $this->names,
				'enrolled'        => $this->enrolled,
				'capacity'        => $this->capacity,
				'attendance_url'  => $this->attendance_url,
				'studio_name'     => (string) SettingsManager::get( 'branding.studio_name', 'Studio' ),
				'heading'         => $this->template_heading_for( 'instructor_seats_added', '', $tokens ),
				'signoff'         => $this->template_signoff_for( 'instructor_seats_added', '', $tokens ),
			)
		);
	}

	protected function get_notification_type(): string {
		return 'instructor_seats_added';
	}

	protected function get_related_id(): int {
		return $this->booking_id;
	}

	protected function get_related_type(): string {
		return 'booking';
	}

	private function load(): void {
		global $wpdb;

		$this->recipient_email = InstructorBookingEmail::resolve_recipient_email( $this->instructor_id );
		if ( '' === $this->recipient_email ) {
			Logger::warning(
				'InstructorSeatsAddedEmail: instructor has no email address and no linked user — notification skipped.',
				array(
					'instructor_id' => $this->instructor_id,
					'booking_id'    => $this->booking_id,
				)
			);
			return;
		}
		$this->instructor_name = (string) get_the_title( $this->instructor_id );

		$booking = Booking::find( $this->booking_id );
		if ( null === $booking ) {
			$this->recipient_email = '';
			return;
		}
		$this->holder_name = ClientService::display_name( (int) $booking->client_id );

		foreach ( $this->seat_booking_ids as $seat_id ) {
			$seat = Booking::find( (int) $seat_id );
			if ( null !== $seat ) {
				$this->names[] = ClientService::display_name( (int) $seat->client_id );
			}
		}

		$session = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT s.class_id, s.start_datetime, s.capacity,
				        p.post_title  AS class_name,
				        lp.post_title AS location_name
				 FROM %i s
				 LEFT JOIN {$wpdb->posts} p  ON p.ID  = s.class_id
				 LEFT JOIN {$wpdb->posts} lp ON lp.ID = s.location_id
				 WHERE s.id = %d",
				DbTables::sessions(),
				(int) $booking->session_id
			)
		);
		if ( ! $session ) {
			return;
		}
		$this->class_id      = (int) $session->class_id;
		$this->class_name    = (string) ( $session->class_name ?? '' );
		$this->location_name = (string) ( $session->location_name ?? '' );
		$this->capacity      = (int) $session->capacity;

		// The roster count the per-booking email shows: every confirmed row
		// (a seat is one row — a booking's own, or a child seat).
		$this->enrolled = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE session_id = %d AND status = 'confirmed'",
				DbTables::bookings(),
				(int) $booking->session_id
			)
		);

		try {
			$this->session_date = DateTimeHelper::i18n_format( DateTimeHelper::to_local(
				DateTimeHelper::from_db( (string) $session->start_datetime ),
				DateTimeHelper::get_site_timezone()
			), 'l, F j \a\t g:i A' );
		} catch ( \Throwable ) {
			$this->session_date = (string) $session->start_datetime;
		}

		$this->attendance_url = add_query_arg(
			array(
				'page'       => 'gg-booking-attendance',
				'session_id' => (int) $booking->session_id,
			),
			admin_url( 'admin.php' )
		);
	}
}
