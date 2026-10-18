<?php
/**
 * Email to the person who added seats to a booking (rule 182).
 *
 * One email for the whole addition, however many seats it added (rule 157:
 * one purchase, one email): who is in each new seat, how they were paid for,
 * and the booking's new seat count. Named guests who came with an email get
 * their own GuestSeatEmail as well — a different recipient, the same notice
 * an original guest seat sends.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\Booking;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\ClientService;
use GatherGrove\Booking\Utilities\CurrencyHelper;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\LocationAddress;
use GatherGrove\Booking\Utilities\Logger;

final class SeatsAddedEmail extends EmailNotification {

	private string $recipient_email  = '';
	private string $recipient_name   = '';
	private string $class_name       = '';
	private int    $class_id         = 0;
	private int    $instructor_id    = 0;
	private string $session_date     = '';
	private string $session_time     = '';
	private string $location_name    = '';
	private string $location_address = '';
	private int    $total_seats      = 0;

	/** @var list<array{name: string, paid: string}> */
	private array $added = [];

	/**
	 * @param int   $booking_id       The booking that grew.
	 * @param int[] $seat_booking_ids The added seat rows.
	 * @param int   $actor_client_id  Who added them (the recipient).
	 */
	public function __construct( private readonly int $booking_id, private readonly array $seat_booking_ids, private readonly int $actor_client_id ) {
		$this->load();
	}

	public function get_recipient(): string {
		return $this->recipient_email;
	}

	protected function get_subject(): string {
		return sprintf(
			/* translators: 1: number of seats added, 2: class name */
			_n( '%1$d seat added to your booking for %2$s', '%1$d seats added to your booking for %2$s', count( $this->added ), 'gather-grove-booking' ),
			count( $this->added ),
			$this->class_name
		);
	}

	protected function get_content(): string {
		$tokens = array_merge(
			[
				'{client_name}'   => $this->recipient_name,
				'{class_name}'    => $this->class_name,
				'{session_date}'  => $this->session_date,
				'{session_time}'  => $this->session_time,
				'{location_name}' => $this->location_name,
			],
			$this->label_tokens( $this->class_id, $this->instructor_id )
		);

		return $this->get_template(
			'seats-added.php',
			[
				'client_name'      => $this->recipient_name,
				'class_name'       => $this->class_name,
				'session_date'     => $this->session_date,
				'session_time'     => $this->session_time,
				'location_name'    => $this->location_name,
				'location_address' => $this->location_address,
				'added'            => $this->added,
				'total_seats'      => $this->total_seats,
				'studio_name'      => (string) SettingsManager::get( 'branding.studio_name', 'Studio' ),
				'heading'          => $this->template_heading_for( 'seats_added', __( 'Your booking has grown', 'gather-grove-booking' ), $tokens ),
				'signoff'          => $this->template_signoff_for( 'seats_added', '', $tokens ),
			]
		);
	}

	protected function get_notification_type(): string {
		return 'seats_added';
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
		if ( null === $booking ) {
			Logger::error( 'SeatsAddedEmail: booking not found.', [ 'booking_id' => $this->booking_id ] );
			return;
		}

		$recipient_id          = $this->actor_client_id > 0 ? $this->actor_client_id : (int) $booking->client_id;
		$this->recipient_email = ClientService::deliverable_email( $recipient_id );
		$this->recipient_name  = ClientService::display_name( $recipient_id );
		$this->total_seats     = max( 1, (int) $booking->group_size );

		foreach ( $this->seat_booking_ids as $seat_id ) {
			$seat = Booking::find( (int) $seat_id );
			if ( null === $seat ) {
				continue;
			}
			$this->added[] = [
				'name' => ClientService::display_name( (int) $seat->client_id ),
				'paid' => self::paid_label( $seat ),
			];
		}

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
		if ( ! $session ) {
			return;
		}
		$this->class_id         = (int) $session->class_id;
		$this->instructor_id    = (int) $session->instructor_id;
		$this->class_name       = (string) ( $session->class_name ?? '' );
		$this->location_name    = (string) ( $session->location_name ?? '' );
		$this->location_address = LocationAddress::single_line( (int) ( $session->location_id ?? 0 ) );

		$tz = (string) get_post_meta( (int) $session->location_id, 'gg_location_timezone', true );
		if ( '' === $tz ) {
			$tz = DateTimeHelper::get_site_timezone();
		}
		try {
			$dt                 = DateTimeHelper::to_local( DateTimeHelper::from_db( (string) $session->start_datetime ), $tz );
			$this->session_date = DateTimeHelper::wp_format( $dt, (string) get_option( 'date_format', 'F j, Y' ) );
			$this->session_time = \GatherGrove\Booking\Utilities\DateTimeHelper::with_zone( $dt, (string) get_option( 'time_format', 'g:i a' ) );
		} catch ( \Throwable ) {
			$this->session_date = (string) $session->start_datetime;
		}
	}

	/** How one added seat was paid for, in a few words. */
	private static function paid_label( object $seat ): string {
		$method = (string) ( $seat->payment_method ?? '' );
		$amount = (float) ( $seat->amount_paid ?? 0 );
		$cur    = (string) SettingsManager::get( 'general.currency', 'USD' );

		switch ( $method ) {
			case 'package':
				$pack_id = (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT package_id FROM %i WHERE id = %d', DbTables::client_packages(), (int) $seat->client_package_id ) );
				$title   = $pack_id > 0 ? get_the_title( $pack_id ) : '';
				return '' !== $title
					/* translators: %s: package name */
					? sprintf( __( '1 session from your %s', 'gather-grove-booking' ), $title )
					: __( '1 package session', 'gather-grove-booking' );
			case 'stripe':
				/* translators: %s: amount */
				return sprintf( __( '%s by card', 'gather-grove-booking' ), CurrencyHelper::format( $amount, $cur ) );
			case 'balance':
				/* translators: %s: amount */
				return sprintf( __( '%s from studio credit', 'gather-grove-booking' ), CurrencyHelper::format( $amount, $cur ) );
			case 'invoice':
				/* translators: %s: amount */
				return sprintf( __( '%s on invoice', 'gather-grove-booking' ), CurrencyHelper::format( max( $amount, (float) ( $seat->total_amount ?? 0 ) ), $cur ) );
			case 'comp':
				return __( 'complimentary', 'gather-grove-booking' );
			case 'session_credit':
				return __( '1 session credit', 'gather-grove-booking' );
			case 'cash':
			case 'check':
			case 'admin_override':
				/* translators: %s: amount */
				return sprintf( __( '%s paid at the studio', 'gather-grove-booking' ), CurrencyHelper::format( $amount, $cur ) );
			default:
				return __( 'no charge', 'gather-grove-booking' );
		}
	}
}
