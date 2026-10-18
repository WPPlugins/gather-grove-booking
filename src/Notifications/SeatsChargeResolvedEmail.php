<?php
/**
 * The one email a buyer gets when an add-seats card charge was finished by
 * the orphaned-charge job (rule 182, OrphanSeatCharges): their card check
 * (3DS) went through but the browser never came back, so either
 *
 *   - `added`    — the seats were added with that payment (listing them), or
 *   - `refunded` — they could not be added any more (the class filled, the
 *                  booking was cancelled, …) and the charge was refunded.
 *
 * Operational (`seats_charge_resolved`), declared to core's MessageRegistry
 * through MessageHandshake like every Booking email, so it is listed in
 * Pulse → Messages and logged to the ledger.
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

final class SeatsChargeResolvedEmail extends EmailNotification {

	public const OUTCOME_ADDED    = 'added';
	public const OUTCOME_REFUNDED = 'refunded';

	private string $recipient_email = '';
	private string $recipient_name  = '';
	private string $class_name      = '';
	private int $class_id           = 0;
	private string $session_date    = '';
	private string $session_time    = '';

	/** @var list<string> */
	private array $seat_names = array();

	/**
	 * @param int    $booking_id       The booking the seats were for.
	 * @param int    $actor_client_id  Who paid (the recipient).
	 * @param string $outcome          self::OUTCOME_*.
	 * @param float  $amount           What the card was charged.
	 * @param string $reason           Why the seats could not be added (refunded).
	 * @param int[]  $seat_booking_ids The seats added (added).
	 */
	public function __construct(
		private readonly int $booking_id,
		private readonly int $actor_client_id,
		private readonly string $outcome,
		private readonly float $amount,
		private readonly string $reason = '',
		private readonly array $seat_booking_ids = array()
	) {
		$this->load();
	}

	public function get_recipient(): string {
		return $this->recipient_email;
	}

	protected function get_subject(): string {
		return self::OUTCOME_ADDED === $this->outcome
			/* translators: %s: class name */
			? sprintf( __( 'Your extra seats for %s are booked', 'gather-grove-booking' ), $this->class_name )
			/* translators: %s: class name */
			: sprintf( __( 'We refunded your payment for extra seats at %s', 'gather-grove-booking' ), $this->class_name );
	}

	protected function get_content(): string {
		$tokens = array_merge(
			array(
				'{client_name}'  => $this->recipient_name,
				'{class_name}'   => $this->class_name,
				'{session_date}' => $this->session_date,
			),
			$this->label_tokens( $this->class_id )
		);

		return $this->get_template(
			'seats-charge-resolved.php',
			array(
				'client_name'  => $this->recipient_name,
				'class_name'   => $this->class_name,
				'session_date' => $this->session_date,
				'session_time' => $this->session_time,
				'outcome'      => $this->outcome,
				'amount'       => CurrencyHelper::format( $this->amount, (string) SettingsManager::get( 'general.currency', 'USD' ) ),
				'reason'       => $this->reason,
				'seat_names'   => $this->seat_names,
				'heading'      => $this->template_heading_for(
					'seats_charge_resolved',
					self::OUTCOME_ADDED === $this->outcome ? __( 'Your seats are booked', 'gather-grove-booking' ) : __( 'Your payment has been refunded', 'gather-grove-booking' ),
					$tokens
				),
				'signoff'      => $this->template_signoff_for( 'seats_charge_resolved', '', $tokens ),
			)
		);
	}

	protected function get_notification_type(): string {
		return 'seats_charge_resolved';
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
		$payer   = $this->actor_client_id > 0 ? $this->actor_client_id : (int) ( $booking->client_id ?? 0 );

		$this->recipient_email = ClientService::deliverable_email( $payer );
		$this->recipient_name  = ClientService::display_name( $payer );

		foreach ( $this->seat_booking_ids as $seat_id ) {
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
		$this->class_name = (string) get_the_title( $this->class_id );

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
