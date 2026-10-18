<?php
/**
 * The one email a payer gets when an added-seats invoice closed unpaid
 * before the class and its seats were released (rule 184 C, rule 182):
 *
 *   "Your 2 seats for Sunday Clay on Oct 8 were released because invoice
 *    INV-2026-0042 was voided / was not paid."
 *
 * One email per release (AddSeatsInvoice::on_closed() sends it once, after
 * the seats are cancelled — never one per seat). Not sent when the studio
 * re-bills (seat_released() voids quietly) or when the invoice closes after
 * the class started (the seats are kept).
 *
 * Operational (`seats_released`), declared to core's MessageRegistry through
 * MessageHandshake like every Booking email, so it is listed in Pulse →
 * Messages and logged to the ledger.
 *
 * @package GatherGrove\Booking\Notifications
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\Booking;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\ClientService;
use GatherGrove\Booking\Utilities\DateTimeHelper;

final class SeatsReleasedEmail extends EmailNotification {

	public const REASON_VOIDED  = 'voided';
	public const REASON_EXPIRED = 'expired';

	private string $recipient_email = '';
	private string $recipient_name  = '';
	private string $class_name      = '';
	private int $class_id           = 0;
	private string $session_date    = '';
	private string $session_time    = '';

	/** @var list<string> */
	private array $seat_names = array();

	/**
	 * @param int    $booking_id     The booking the seats were added to.
	 * @param int    $payer_user_id  The invoice's WP user (the recipient).
	 * @param string $invoice_number e.g. INV-2026-0042.
	 * @param string $reason         self::REASON_*.
	 * @param int[]  $seat_ids       The seats released.
	 */
	public function __construct(
		private readonly int $booking_id,
		private readonly int $payer_user_id,
		private readonly string $invoice_number,
		private readonly string $reason,
		private readonly array $seat_ids = array()
	) {
		$this->load();
	}

	public function get_recipient(): string {
		return $this->recipient_email;
	}

	protected function get_subject(): string {
		return sprintf(
			/* translators: %s: class name */
			_n( 'Your extra seat for %s was released', 'Your extra seats for %s were released', max( 1, count( $this->seat_ids ) ), 'gather-grove-booking' ),
			$this->class_name
		);
	}

	protected function get_content(): string {
		$tokens = array_merge(
			array(
				'{client_name}'    => $this->recipient_name,
				'{class_name}'     => $this->class_name,
				'{session_date}'   => $this->session_date,
				'{invoice_number}' => $this->invoice_number,
			),
			$this->label_tokens( $this->class_id )
		);

		return $this->get_template(
			'seats-released.php',
			array(
				'client_name'    => $this->recipient_name,
				'class_name'     => $this->class_name,
				'session_date'   => $this->session_date,
				'session_time'   => $this->session_time,
				'invoice_number' => $this->invoice_number,
				'reason'         => $this->reason,
				'seat_count'     => count( $this->seat_ids ),
				'seat_names'     => $this->seat_names,
				'heading'        => $this->template_heading_for( 'seats_released', __( 'Your extra seats were released', 'gather-grove-booking' ), $tokens ),
				'signoff'        => $this->template_signoff_for( 'seats_released', '', $tokens ),
			)
		);
	}

	protected function get_notification_type(): string {
		return 'seats_released';
	}

	protected function get_related_id(): int {
		return $this->booking_id;
	}

	protected function get_related_type(): string {
		return 'booking';
	}

	protected function get_recipient_user_id(): ?int {
		return $this->payer_user_id > 0 ? $this->payer_user_id : null;
	}

	private function load(): void {
		global $wpdb;

		$booking = Booking::find( $this->booking_id );
		$user    = $this->payer_user_id > 0 ? get_userdata( $this->payer_user_id ) : false;
		if ( $user instanceof \WP_User ) {
			$this->recipient_email = (string) $user->user_email;
			$this->recipient_name  = (string) $user->display_name;
		} elseif ( null !== $booking ) {
			$this->recipient_email = ClientService::deliverable_email( (int) $booking->client_id );
			$this->recipient_name  = ClientService::display_name( (int) $booking->client_id );
		}

		foreach ( $this->seat_ids as $seat_id ) {
			$seat = Booking::find( (int) $seat_id );
			if ( null !== $seat ) {
				$this->seat_names[] = ClientService::display_name( (int) $seat->client_id );
			}
		}

		if ( null === $booking ) {
			return;
		}

		$session = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT class_id, location_id, start_datetime FROM %i WHERE id = %d',
				DbTables::sessions(),
				(int) $booking->session_id
			)
		);
		if ( ! $session ) {
			return;
		}
		$this->class_id   = (int) $session->class_id;
		$this->class_name = html_entity_decode( (string) get_the_title( $this->class_id ), ENT_QUOTES );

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
}
