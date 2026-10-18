<?php
/**
 * Sends an appointment-confirmation email to the client.
 *
 * Parallel to BookingConfirmedEmail but routes to the ggrove_service post for
 * title resolution and exposes the deposit / balance-due split in the
 * details card. NotificationService picks this class when the underlying
 * session is service-bound (service_id > 0).
 *
 * See Appointments arc Rule 127 + Stage 3.E.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\Calendar\BookingInvite;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Utilities\LocationAddress;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\Logger;

final class AppointmentConfirmedEmail extends EmailNotification {

	private string $recipient_email     = '';
	private ?int   $recipient_user_id_v = null;
	private string $client_name         = '';
	private string $service_name        = '';
	private int    $service_id          = 0;
	private string $session_date        = '';
	private string $session_time        = '';
	private int    $location_id         = 0;
	private string $location_name       = '';
	private string $location_address    = '';
	private string $location_timezone   = '';
	private string $instructor_name     = '';
	private int    $instructor_id       = 0;
	private int    $session_id          = 0;
	// Team Teaching: "with B & C" co-instructor clause (empty until services
	// support teams — service-bound sessions carry no co rows in Phase 0/1).
	private string $instructor_co_clause = '';
	private float  $amount_paid         = 0.0;
	private ?float $total_amount        = null;
	private string $currency            = 'USD';
	private string $virtual_url         = '';
	private string $cancellation_policy = '';
	private string $gc_start            = '';
	private string $gc_end              = '';
	private bool   $is_purchaser_copy   = false;

	// Raw UTC DB datetimes ('Y-m-d H:i:s') for the .ics invite attachment.
	private string $start_db            = '';
	private string $end_db              = '';

	// Demo bookings never attach calendar invites (sandbox isolation).
	private bool   $is_demo             = false;

	/**
	 * @param int    $booking_id      The appointment booking.
	 * @param string $purchaser_email Non-empty = send a "purchaser copy" to the
	 *                                payer (e.g. a parent who booked a dependent
	 *                                whose own email received the standard one).
	 * @param string $purchaser_name  Payer's display name.
	 */
	public function __construct(
		private readonly int $booking_id,
		private readonly string $purchaser_email = '',
		private readonly string $purchaser_name  = '',
		private readonly bool $rescheduled = false
	) {
		$this->is_purchaser_copy = '' !== $this->purchaser_email;
		$this->load();
	}

	/**
	 * The same email, after the appointment moved (AppointmentReschedule):
	 * its own editable template, subject and heading; the details card shows
	 * the new time and the calendar links carry it.
	 */
	public static function rescheduled( int $booking_id ): self {
		return new self( $booking_id, '', '', true );
	}

	/** The Settings → Email template this send reads. */
	private function template_key(): string {
		return $this->rescheduled ? 'appointment_rescheduled' : 'appointment_confirmed';
	}

	public function get_recipient(): string {
		return $this->is_purchaser_copy ? $this->purchaser_email : $this->recipient_email;
	}

	protected function get_subject(): string {
		$stored = (string) SettingsManager::get( 'email.templates.' . $this->template_key() . '.subject', '' );
		if ( '' !== $stored ) {
			return $this->replace_placeholders( $stored );
		}

		if ( empty( $this->service_name ) ) {
			return $this->subject_with_labels(
				__( '{service_label_singular} Confirmed', 'gather-grove-booking' ),
				$this->label_tokens( 0, $this->instructor_id, $this->service_id )
			);
		}

		try {
			$tz = $this->location_timezone ?: DateTimeHelper::get_site_timezone();
			$dt = DateTimeHelper::to_local( DateTimeHelper::from_db( $this->gc_start ), $tz );
			$date = DateTimeHelper::i18n_format( $dt, 'F j' );
		} catch ( \Throwable ) {
			$date = $this->session_date;
		}

		return $this->subject_with_labels(
			sprintf(
				$this->rescheduled
					/* translators: 1: service name  2: date */
					? __( '{service_label_singular} Moved – %1$s, now %2$s', 'gather-grove-booking' )
					/* translators: 1: service name  2: date */
					: __( '{service_label_singular} Confirmed – %1$s on %2$s', 'gather-grove-booking' ),
				$this->service_name,
				$date
			),
			$this->label_tokens( 0, $this->instructor_id, $this->service_id )
		);
	}

	private function replace_placeholders( string $text ): string {
		$balance_due = $this->balance_due_amount();
		$replacements = [
			'{client_name}'     => $this->client_name,
			'{service_name}'    => $this->service_name,
			// {class_name} kept as an alias so studios who reuse the
			// booking_confirmed body fields don't have to maintain two
			// separate copies.
			'{class_name}'      => $this->service_name,
			'{session_date}'    => $this->session_date,
			'{session_time}'    => $this->session_time,
			'{location_name}'   => $this->location_name,
			'{instructor_name}' => $this->instructor_name,
			'{deposit_paid}'    => $this->amount_paid > 0
				? $this->format_currency( $this->amount_paid, $this->currency )
				: '',
			'{balance_due}'     => $balance_due > 0
				? $this->format_currency( $balance_due, $this->currency )
				: '',
			'{total_amount}'    => null !== $this->total_amount
				? $this->format_currency( (float) $this->total_amount, $this->currency )
				: '',
		];

		return str_replace( array_keys( $replacements ), array_values( $replacements ), $text );
	}

	protected function get_content(): string {
		$stored_body = (string) SettingsManager::get( 'email.templates.' . $this->template_key() . '.body', '' );
		$intro       = '' !== $stored_body ? $this->replace_placeholders( $stored_body ) : '';
		if ( '' === $intro && $this->rescheduled ) {
			$intro = __( 'Your appointment has moved. Here are the new details.', 'gather-grove-booking' );
		}

		$balance_due = $this->balance_due_amount();

		// Build the Google Calendar "add to calendar" URL (shared helper).
		$gcal_url = \GatherGrove\Booking\Services\Calendar\CalendarLinks::google_url(
			$this->service_name,
			$this->gc_start,
			$this->gc_end,
			\GatherGrove\Booking\Services\Calendar\CalendarLinks::join_details(
				sprintf(
					/* translators: %d: booking reference number */
					__( 'Appointment #%d', 'gather-grove-booking' ),
					$this->booking_id
				),
				(string) $this->virtual_url
			),
			LocationAddress::for_calendar( $this->location_id, $this->location_name, $this->virtual_url )
		);

		$tokens = array_merge(
			[
				'{client_name}'     => $this->client_name,
				'{service_name}'    => $this->service_name,
				'{class_name}'      => $this->service_name, // alias
				'{session_date}'    => $this->session_date,
				'{session_time}'    => $this->session_time,
				'{location_name}'   => $this->location_name,
				'{instructor_name}' => $this->instructor_name,
				'{deposit_paid}'    => $this->amount_paid > 0
					? $this->format_currency( $this->amount_paid, $this->currency )
					: '',
				'{balance_due}'     => $balance_due > 0
					? $this->format_currency( $balance_due, $this->currency )
					: '',
				'{total_amount}'    => null !== $this->total_amount
					? $this->format_currency( (float) $this->total_amount, $this->currency )
					: '',
			],
			// Custom Labels (rule 124 + Stage 3.F service tokens).
			// service_id surfaces the per-service override, falling back to
			// the global setting and finally the hardcoded "Appointment".
			$this->label_tokens( 0, $this->instructor_id, $this->service_id )
		);

		return $this->get_template(
			'appointment-confirmed.php',
			[
				'client_name'      => $this->client_name,
				'service_name'     => $this->service_name,
				'session_date'     => $this->session_date,
				'session_time'     => $this->session_time,
				'location_name'    => $this->location_name,
				'location_address' => $this->location_address,
				'instructor_name'  => $this->instructor_name,
				'instructor_co'    => $this->instructor_co_clause,
				'booking_id'       => $this->booking_id,
				'amount_paid'      => $this->amount_paid > 0
					? $this->format_currency( $this->amount_paid, $this->currency )
					: '',
				'total_amount'    => null !== $this->total_amount
					? $this->format_currency( (float) $this->total_amount, $this->currency )
					: '',
				'balance_due'     => $balance_due > 0
					? $this->format_currency( $balance_due, $this->currency )
					: '',
				'has_deposit'         => null !== $this->total_amount && $balance_due > 0,
				'gcal_url'            => $gcal_url,
				'ics_url'             => $this->ics_url(),
				// The emailed "Manage booking" page (§4.3) — the booked
				// person's own copy only; never on a demo booking.
				'manage_url'          => $this->is_demo || $this->is_purchaser_copy ? '' : \GatherGrove\Booking\Services\ManageLink::url_for( $this->booking_id ),
				'virtual_url'         => $this->virtual_url,
				'cancellation_policy' => $this->cancellation_policy,
				'intro'           => $intro,
				'heading'         => $this->is_purchaser_copy
					? sprintf(
						/* translators: %s: booked member's name */
						__( "You booked an appointment for %s", 'gather-grove-booking' ),
						$this->client_name
					)
					: $this->template_heading_for(
						$this->template_key(),
						sprintf(
							$this->rescheduled
								/* translators: %s: client display name */
								? __( 'Your new time, %s', 'gather-grove-booking' )
								/* translators: %s: client display name */
								: __( "You're booked, %s!", 'gather-grove-booking' ),
							$this->client_name
						),
						$tokens
					),
				'extra_info'      => $this->template_extra_info_for( $this->template_key(), '', $tokens ),
				'cta_label'       => $this->template_cta_label_for( $this->template_key(), __( 'Add to Google Calendar', 'gather-grove-booking' ), $tokens ),
				'cta_url'         => $this->template_cta_url_for( $this->template_key(), $gcal_url ),
				'signoff'         => $this->template_signoff_for( $this->template_key(), '', $tokens ),
			]
		);
	}

	/**
	 * The .ics invite URL for this appointment, or '' when there is no
	 * invite to offer. Mirrors BookingConfirmedEmail::ics_url().
	 *
	 * The invite used to ride along as a string attachment; it is now a link
	 * to a tokenized endpoint, because FluentSMTP (and API-based providers
	 * generally) mishandle PHPMailer string attachments and were failing the
	 * whole send — see Services\Calendar\BookingInvite.
	 *
	 * Skipped for demo bookings and for the purchaser copy (the booked
	 * member's own confirmation carries the invite; the payer is not the
	 * attendee).
	 */
	private function ics_url(): string {
		if ( $this->is_demo || $this->is_purchaser_copy ) {
			return '';
		}
		if ( '' === $this->start_db || '' === $this->end_db || '' === $this->service_name ) {
			return '';
		}

		return BookingInvite::url_for( $this->booking_id );
	}

	protected function get_notification_type(): string {
		return $this->template_key();
	}

	protected function get_related_id(): int {
		return $this->booking_id;
	}

	protected function get_related_type(): string {
		return 'booking';
	}

	protected function get_recipient_user_id(): ?int {
		// The purchaser copy goes to the payer, not the booked member.
		return $this->is_purchaser_copy ? null : $this->recipient_user_id_v;
	}

	private function balance_due_amount(): float {
		if ( null === $this->total_amount ) {
			return 0.0;
		}
		return max( 0.0, round( (float) $this->total_amount - $this->amount_paid, 2 ) );
	}

	private function load(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT b.id, b.session_id, b.client_id, b.guest_name, b.guest_email,
				        b.amount_paid, b.total_amount, b.currency, b.is_demo,
				        s.start_datetime, s.end_datetime,
				        s.service_id, s.location_id, s.instructor_id, s.virtual_url
				 FROM %i b
				 JOIN %i s ON s.id = b.session_id
				 WHERE b.id = %d",
				DbTables::bookings(),
				DbTables::sessions(),
				$this->booking_id
			)
		);

		if ( ! $row ) {
			Logger::error( 'AppointmentConfirmedEmail: booking not found.', [ 'booking_id' => $this->booking_id ] );
			return;
		}

		// Recipient resolution mirrors BookingConfirmedEmail.
		if ( ! empty( $row->client_id ) ) {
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

		// Family Accounts (spec §5): a login-less dependent has no inbox — route
		// their appointment confirmation to the household payer's email; the
		// greeting keeps the booked member's name.
		if ( empty( $this->recipient_email ) && ! empty( $row->client_id ) ) {
			$deliverable = \GatherGrove\Booking\Services\ClientService::deliverable_email( (int) $row->client_id );
			if ( '' !== $deliverable ) {
				$this->recipient_email = $deliverable;
				if ( empty( $this->client_name ) ) {
					$member_name = (string) $wpdb->get_var(
						$wpdb->prepare(
							"SELECT name FROM %i WHERE id = %d",
							DbTables::clients(),
							(int) $row->client_id
						)
					);
					if ( '' !== $member_name ) {
						$this->client_name = $member_name;
					}
				}
			}
		}

		$this->service_id   = (int) ( $row->service_id ?? 0 );
		$service_post       = $this->service_id > 0 ? get_post( $this->service_id ) : null;
		$this->service_name = $service_post ? $service_post->post_title : '';

		$this->location_id       = (int) $row->location_id;
		$location_post           = get_post( $this->location_id );
		$this->location_name     = $location_post ? $location_post->post_title : '';
		$this->location_address  = LocationAddress::single_line( $this->location_id );
		$this->location_timezone = (string) get_post_meta( (int) $row->location_id, 'gg_location_timezone', true );

		$this->instructor_id   = (int) $row->instructor_id;
		$instructor_post       = get_post( $this->instructor_id );
		$this->instructor_name = $instructor_post ? $instructor_post->post_title : '';

		// Team Teaching: co-instructor clause (empty for service-bound sessions
		// today; populates automatically if services gain teams later).
		$this->session_id           = (int) $row->session_id;
		$this->instructor_co_clause = \GatherGrove\Booking\Services\SessionInstructors::with_clause(
			array_column(
				\GatherGrove\Booking\Services\SessionInstructors::co_for_session_named( $this->session_id ),
				'name'
			)
		);

		$this->amount_paid  = (float) $row->amount_paid;
		$this->total_amount = null !== $row->total_amount ? (float) $row->total_amount : null;
		$this->currency     = (string) ( $row->currency ?: 'USD' );
		$this->virtual_url  = (string) ( $row->virtual_url ?? '' );
		$this->is_demo      = 1 === (int) ( $row->is_demo ?? 0 );
		$this->cancellation_policy = (string) get_post_meta( $this->service_id, 'gg_service_cancellation_policy', true );

		$this->start_db = (string) $row->start_datetime;
		$this->end_db   = (string) $row->end_datetime;

		$this->gc_start = (string) $row->start_datetime;
		$this->gc_end   = (string) $row->end_datetime;

		try {
			$tz = $this->location_timezone ?: DateTimeHelper::get_site_timezone();
			$start_local = DateTimeHelper::to_local( DateTimeHelper::from_db( $this->gc_start ), $tz );
			$date_format = (string) SettingsManager::get( 'general.date_format', get_option( 'date_format', 'F j, Y' ) );
			$time_format = (string) SettingsManager::get( 'general.time_format', get_option( 'time_format', 'g:i a' ) );
			$this->session_date = DateTimeHelper::wp_format( $start_local, $date_format );
			$this->session_time = \GatherGrove\Booking\Utilities\DateTimeHelper::with_zone( $start_local, $time_format );

			// Stripe-friendly GCal timestamps in UTC YYYYMMDDTHHMMSSZ.
			$start_utc = DateTimeHelper::from_db( $this->gc_start );
			$end_utc   = DateTimeHelper::from_db( $this->gc_end );
			$this->gc_start = $start_utc->format( 'Ymd\THis\Z' );
			$this->gc_end   = $end_utc->format( 'Ymd\THis\Z' );
		} catch ( \Throwable $e ) {
			Logger::error( 'AppointmentConfirmedEmail: datetime conversion failed.', [
				'booking_id' => $this->booking_id,
				'error'      => $e->getMessage(),
			] );
		}
	}
}
