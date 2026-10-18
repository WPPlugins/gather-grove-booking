<?php
/**
 * Email sent to a named guest when a buyer books them a seat on a group
 * booking (Me + Guests, rule 130 extension). Tells the guest who added
 * them, when and where the class is, and — when a required waiver is
 * still unsigned — carries the tokened signing link so they can sign
 * before arriving.
 *
 * Only sent when the buyer supplied a guest email; email-less guests are
 * simply flagged "waiver pending" for collection at the door.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\Booking;
use GatherGrove\Booking\REST\Controllers\GuestWaiverController;
use GatherGrove\Booking\Services\WaiverService;
use GatherGrove\Booking\Utilities\LocationAddress;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\Logger;

final class GuestSeatEmail extends EmailNotification {

	private string $recipient_email  = '';
	private string $guest_name       = '';
	private string $buyer_name       = '';
	private string $class_name       = '';
	private int    $class_id         = 0;
	private int    $instructor_id    = 0;
	private string $session_date     = '';
	private string $session_time     = '';
	private string $location_name    = '';
	private string $location_address = '';
	private string $waiver_url       = '';

	public function __construct( private readonly int $booking_id ) {
		$this->load();
	}

	public function get_recipient(): string {
		return $this->recipient_email;
	}

	protected function get_subject(): string {
		return sprintf(
			/* translators: 1: buyer name, 2: class name */
			__( '%1$s booked you a spot in %2$s', 'gather-grove-booking' ),
			$this->buyer_name ?: __( 'A friend', 'gather-grove-booking' ),
			$this->class_name
		);
	}

	protected function get_content(): string {
		$studio_name = (string) SettingsManager::get( 'branding.studio_name', 'Studio' );

		$tokens = array_merge(
			[
				'{client_name}'   => $this->guest_name,
				'{class_name}'    => $this->class_name,
				'{session_date}'  => $this->session_date,
				'{session_time}'  => $this->session_time,
				'{location_name}' => $this->location_name,
			],
			$this->label_tokens( $this->class_id, $this->instructor_id )
		);

		return $this->get_template(
			'guest-seat.php',
			[
				'guest_name'       => $this->guest_name,
				'buyer_name'       => $this->buyer_name,
				'class_name'       => $this->class_name,
				'session_date'     => $this->session_date,
				'session_time'     => $this->session_time,
				'location_name'    => $this->location_name,
				'location_address' => $this->location_address,
				'waiver_url'       => $this->waiver_url,
				'studio_name'      => $studio_name,
				'heading'          => $this->template_heading_for( 'guest_seat', __( 'You\'re on the list!', 'gather-grove-booking' ), $tokens ),
				'signoff'          => $this->template_signoff_for( 'guest_seat', '', $tokens ),
			]
		);
	}

	protected function get_notification_type(): string {
		return 'guest_seat';
	}

	protected function get_related_id(): int {
		return $this->booking_id;
	}

	protected function get_related_type(): string {
		return 'booking';
	}

	private function load(): void {
		global $wpdb;

		$booking = Booking::find( $this->booking_id );
		if ( null === $booking || empty( $booking->parent_booking_id ) ) {
			Logger::error( 'GuestSeatEmail: guest booking not found.', [ 'booking_id' => $this->booking_id ] );
			return;
		}

		// Guest identity — the guest's OWN email only. No payer fallback here:
		// the buyer already receives their own confirmation, and an email-less
		// guest simply gets no message.
		$guest = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT name, email FROM %i WHERE id = %d",
				DbTables::clients(),
				(int) ( $booking->client_id ?? 0 )
			)
		);
		if ( $guest ) {
			$this->guest_name      = (string) ( $guest->name ?? '' );
			$this->recipient_email = (string) ( $guest->email ?? '' );
		}

		// Buyer name from the parent booking's client.
		$parent = Booking::find( (int) $booking->parent_booking_id );
		if ( $parent ) {
			$buyer_name = \GatherGrove\Booking\Services\ClientService::display_name( (int) ( $parent->client_id ?? 0 ) );
			if ( '' === $buyer_name ) {
				$buyer_name = (string) ( $parent->guest_name ?? '' );
			}
			$this->buyer_name = $buyer_name;
		}

		// Session details (same resolution pattern as BookingRejectedEmail).
		$session = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT s.class_id, s.instructor_id, s.location_id, s.start_datetime,
				        p_class.post_title AS class_name,
				        p_loc.post_title   AS location_name
				 FROM %i s
				 LEFT JOIN {$wpdb->posts} p_class ON p_class.ID = s.class_id
				 LEFT JOIN {$wpdb->posts} p_loc   ON p_loc.ID   = s.location_id
				 WHERE s.id = %d",
				DbTables::sessions(),
				(int) $booking->session_id
			)
		);
		if ( $session ) {
			$this->class_id      = (int) $session->class_id;
			$this->instructor_id = (int) $session->instructor_id;
			$this->class_name    = (string) ( $session->class_name ?? '' );
			$this->location_name = (string) ( $session->location_name ?? '' );
			$this->location_address = LocationAddress::single_line( (int) ( $session->location_id ?? 0 ) );

			$tz_string = (string) get_post_meta( (int) $session->location_id, 'gg_location_timezone', true );
			if ( '' === $tz_string ) {
				$tz_string = DateTimeHelper::get_site_timezone();
			}
			try {
				$dt = DateTimeHelper::to_local(
					DateTimeHelper::from_db( (string) $session->start_datetime ),
					$tz_string
				);
				$this->session_date = DateTimeHelper::wp_format( $dt, (string) get_option( 'date_format', 'F j, Y' ) );
				$this->session_time = \GatherGrove\Booking\Utilities\DateTimeHelper::with_zone( $dt, (string) get_option( 'time_format', 'g:i a' ) );
			} catch ( \Throwable ) {
				$this->session_date = (string) $session->start_datetime;
				$this->session_time = '';
			}
		}

		// Signing link — only when something is actually unsigned.
		$unsigned = WaiverService::unsigned_waiver_ids_for( (int) ( $booking->client_id ?? 0 ), $this->class_id );
		if ( ! empty( $unsigned ) ) {
			$this->waiver_url = GuestWaiverController::signing_url( $booking );
		}
	}
}
