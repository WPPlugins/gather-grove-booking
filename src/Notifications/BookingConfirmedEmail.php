<?php
/**
 * Sends a booking-confirmation email to the client or guest.
 *
 * Loads booking, session, class, location, and instructor data on construction.
 * If any required record cannot be found the email is silently skipped —
 * send() returns false and the base class logs an invalid-recipient error.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\Calendar\BookingInvite;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Utilities\CancellationPolicy;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\LocationAddress;
use GatherGrove\Booking\Utilities\Logger;

final class BookingConfirmedEmail extends EmailNotification {

	// ── Booking / session fields ──────────────────────────────────────────────
	private string $recipient_email     = '';
	private ?int   $recipient_user_id_v = null;

	private string $client_name         = '';
	private string $booked_for          = '';
	private string $class_name          = '';
	private int    $class_id            = 0;
	private string $session_date        = '';
	private string $session_time        = '';
	private int    $location_id         = 0;
	private string $location_name       = '';
	private string $location_address    = '';
	private string $location_timezone   = '';
	private string $instructor_name     = '';
	private int    $instructor_id       = 0;
	private int    $session_id          = 0;
	// Team Teaching: "with B & C" co-instructor clause + the full team string.
	private string $instructor_co_clause = '';
	private string $instructor_team      = '';
	private float  $amount_paid         = 0.0;
	private float  $amount_due          = 0.0;
	/**
	 * Alt payment methods: how to pay when the booker chose Venmo / Zelle /
	 * Other (AltPayments::instructions() shape), or [] otherwise.
	 *
	 * @var array<string, string>
	 */
	private array  $alt_payment         = [];
	private string $currency            = 'USD';
	private string $cancellation_policy = '';
	private string $virtual_url         = '';

	// Google Calendar link fields
	private string $gc_start            = '';
	private string $gc_end              = '';

	// Raw UTC DB datetimes ('Y-m-d H:i:s') for the .ics invite attachment.
	private string $start_db            = '';
	private string $end_db              = '';

	// Demo bookings never attach calendar invites (sandbox isolation).
	private bool   $is_demo             = false;

	/**
	 * gg_clients.id of the person the seat is for. Kept so the Co-Parent Flow
	 * can ask who else in the household should be copied (1.121.0).
	 */
	private int    $subject_client_id   = 0;

	// Gift / "booked for someone else" purchaser-receipt mode: when set, this
	// email is the BUYER's copy (the recipient already got their own
	// confirmation). The recipient is re-pointed to the purchaser and the
	// booked person is surfaced in the "Booked for" row.
	private bool $is_purchaser_copy = false;

	/**
	 * @param int    $booking_id      Row ID in gg_bookings.
	 * @param string $purchaser_email When non-empty, render the buyer's receipt
	 *                                copy addressed here instead of the recipient.
	 * @param string $purchaser_name  Buyer display name for the receipt greeting.
	 */
	public function __construct(
		private readonly int $booking_id,
		private readonly string $purchaser_email = '',
		private readonly string $purchaser_name  = ''
	) {
		$this->is_purchaser_copy = ( '' !== $this->purchaser_email );
		$this->load();
	}

	// ── EmailNotification abstract methods ────────────────────────────────────

	public function get_recipient(): string {
		return $this->recipient_email;
	}

	/**
	 * Copies the household's other responsible adults (Co-Parent Flow,
	 * 1.121.0) — the payer and any designated manager. On a solo client, or
	 * any site not using Family Accounts, this is [] and the email is
	 * byte-identical to before.
	 *
	 * ⚠️ Skipped for the purchaser-receipt copy: that message is already a
	 * second email about the same booking, re-pointed at the buyer, and
	 * copying the household on it would put a third and fourth address on a
	 * receipt that is nobody else's business.
	 *
	 * @return string[]
	 */
	protected function get_cc_recipients(): array {
		if ( $this->is_purchaser_copy || $this->subject_client_id <= 0 ) {
			return [];
		}

		return \GatherGrove\Booking\Services\ClientService::household_copy_recipients(
			$this->subject_client_id,
			$this->recipient_email
		);
	}

	protected function get_subject(): string {
		// Purchaser receipt copy uses its own receipt-framed subject (the stored
		// custom subject is recipient-facing).
		if ( $this->is_purchaser_copy ) {
			if ( empty( $this->class_name ) ) {
				return __( 'Your booking purchase is confirmed', 'gather-grove-booking' );
			}
			return sprintf(
				/* translators: 1: class name  2: recipient name */
				__( 'Purchase confirmed – %1$s for %2$s', 'gather-grove-booking' ),
				$this->class_name,
				$this->booked_for
			);
		}

		$stored = (string) SettingsManager::get( 'email.templates.booking_confirmed.subject', '' );
		if ( '' !== $stored ) {
			return $this->replace_placeholders( $stored );
		}

		if ( empty( $this->class_name ) ) {
			return __( 'Booking Confirmed', 'gather-grove-booking' );
		}

		try {
			$tz = $this->location_timezone ?: DateTimeHelper::get_site_timezone();
			$dt = DateTimeHelper::to_local(
				DateTimeHelper::from_db( $this->gc_start ),
				$tz
			);
			$date = DateTimeHelper::i18n_format( $dt, 'F j' );
		} catch ( \Throwable ) {
			$date = $this->session_date;
		}

		return sprintf(
			/* translators: 1: class name  2: date  */
			__( 'Booking Confirmed – %1$s on %2$s', 'gather-grove-booking' ),
			$this->class_name,
			$date
		);
	}

	/**
	 * Replaces {placeholder} tokens in a subject or body template.
	 */
	private function replace_placeholders( string $text ): string {
		// Stored subject/body may use the label tokens the Placeholders hint
		// lists ({class_label_singular} …) — resolve them like the defaults do.
		$text = $this->replace_template_tokens( $text, $this->label_tokens( (int) $this->class_id, (int) $this->instructor_id ) );
		return str_replace(
			[ '{client_name}', '{class_name}', '{session_date}', '{session_time}', '{location_name}', '{instructor_name}', '{instructor_team}' ],
			[ $this->client_name, $this->class_name, $this->session_date, $this->session_time, $this->location_name, $this->instructor_name, $this->instructor_team ],
			$text
		);
	}

	protected function get_content(): string {
		$cancellation_policy = $this->cancellation_policy;
		$booking_url         = home_url();

		$stored_body = (string) SettingsManager::get( 'email.templates.booking_confirmed.body', '' );
		$intro       = '' !== $stored_body ? $this->replace_placeholders( $stored_body ) : '';

		// Build the Google Calendar "add to calendar" URL (shared helper).
		$gcal_url = \GatherGrove\Booking\Services\Calendar\CalendarLinks::google_url(
			$this->class_name,
			$this->gc_start,
			$this->gc_end,
			\GatherGrove\Booking\Services\Calendar\CalendarLinks::join_details(
				sprintf(
					/* translators: %d: booking reference number */
					__( 'Booking #%d', 'gather-grove-booking' ),
					$this->booking_id
				),
				(string) $this->virtual_url
			),
			LocationAddress::for_calendar( $this->location_id, $this->location_name, $this->virtual_url )
		);

		$tokens = array_merge(
			[
				'{client_name}'     => $this->client_name,
				'{class_name}'      => $this->class_name,
				'{session_date}'    => $this->session_date,
				'{session_time}'    => $this->session_time,
				'{location_name}'   => $this->location_name,
				'{instructor_name}' => $this->instructor_name,
				'{instructor_team}' => $this->instructor_team,
			],
			// Custom Labels Stage 2 (rule 124). Per-Class-Type / per-
			// instructor overrides resolve via the class_id / instructor_id
			// context; falls back to the global Labels setting.
			$this->label_tokens( $this->class_id, $this->instructor_id )
		);

		$heading = $this->template_heading_for(
			'booking_confirmed',
			sprintf(
				/* translators: %s: client display name */
				__( "You're booked, %s!", 'gather-grove-booking' ),
				$this->client_name
			),
			$tokens
		);

		// Gift purchaser receipt: buyer-facing greeting + a receipt intro that
		// names the booked recipient and notes they were notified separately.
		if ( $this->is_purchaser_copy ) {
			$heading = sprintf(
				/* translators: %s: buyer display name */
				__( 'Thanks, %s — your purchase is confirmed!', 'gather-grove-booking' ),
				$this->client_name
			);
			$intro = sprintf(
				/* translators: 1: class name  2: recipient name */
				__( "You booked %1\$s for %2\$s. We've sent them their own confirmation — here are the details and your receipt below.", 'gather-grove-booking' ),
				$this->class_name,
				$this->booked_for
			);
		}

		return $this->get_template(
			'booking-confirmed.php',
			[
				'client_name'         => $this->client_name,
				'booked_for'          => $this->booked_for,
				'class_name'          => $this->class_name,
				'session_date'        => $this->session_date,
				'session_time'        => $this->session_time,
				'location_name'       => $this->location_name,
				'location_address'    => $this->location_address,
				'instructor_name'     => $this->instructor_name,
				'instructor_co'       => $this->instructor_co_clause,
				'booking_id'          => $this->booking_id,
				'amount_paid'         => $this->amount_paid > 0.0
					? $this->format_currency( $this->amount_paid, $this->currency )
					: '',
				'amount_due'          => $this->amount_due > 0.0
					? $this->format_currency( $this->amount_due, $this->currency )
					: '',
				'alt_payment'         => $this->alt_payment,
				'cancellation_policy' => $cancellation_policy,
				'gcal_url'            => $gcal_url,
				'ics_url'             => $this->ics_url(),
				'virtual_url'         => $this->virtual_url,
				'intro'               => $intro,
				'heading'             => $heading,
				'extra_info'          => $this->template_extra_info_for( 'booking_confirmed', '', $tokens ),
				'cta_label'           => $this->template_cta_label_for( 'booking_confirmed', __( 'Add to Google Calendar', 'gather-grove-booking' ), $tokens ),
				'cta_url'             => $this->template_cta_url_for( 'booking_confirmed', $gcal_url ),
				'signoff'             => $this->template_signoff_for( 'booking_confirmed', '', $tokens ),
			]
		);
	}

	// ── Calendar invite link ──────────────────────────────────────────────────

	/**
	 * The .ics invite URL for this booking, or '' when there is no invite to
	 * offer.
	 *
	 * The invite used to ride along as a string attachment; it is now a link
	 * to a tokenized endpoint, because FluentSMTP (and API-based providers
	 * generally) mishandle PHPMailer string attachments and were failing the
	 * whole send — see Services\Calendar\BookingInvite for the full story.
	 *
	 * Skipped for demo bookings (a sandbox booking must never seed a real
	 * calendar) and for the purchaser receipt copy — the booked person's own
	 * confirmation carries the invite; the buyer is not the attendee.
	 */
	private function ics_url(): string {
		if ( $this->is_demo || $this->is_purchaser_copy ) {
			return '';
		}
		if ( '' === $this->start_db || '' === $this->end_db || '' === $this->class_name ) {
			return '';
		}

		return BookingInvite::url_for( $this->booking_id );
	}

	// ── Audit log overrides ───────────────────────────────────────────────────

	protected function get_notification_type(): string {
		return $this->is_purchaser_copy ? 'booking_purchase_receipt' : 'booking_confirmed';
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
				"SELECT b.id, b.session_id, b.client_id, b.guest_name, b.guest_email,
				        b.amount_paid, b.total_amount, b.payment_method, b.payment_status, b.currency, b.is_demo,
				        s.start_datetime, s.end_datetime,
				        s.class_id, s.service_id, s.location_id, s.instructor_id, s.virtual_url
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
				'BookingConfirmedEmail: booking not found.',
				[ 'booking_id' => $this->booking_id ]
			);
			return;
		}

		// ── Recipient ─────────────────────────────────────────────────────────
		$this->subject_client_id = (int) ( $row->client_id ?? 0 );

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

		// Fall back to guest fields when no WP user or user lookup failed.
		if ( empty( $this->recipient_email ) ) {
			$this->recipient_email = $row->guest_email ?? '';
			$this->client_name     = $row->guest_name  ?? '';
		}

		// Family Accounts (spec §5): a login-less dependent has no inbox of their
		// own — route their booking confirmation to the household payer's email.
		// The greeting keeps the booked member's name, and a "Booked for" row in
		// the details card makes it unambiguous which member each email covers
		// when a payer books for several dependents in one sitting.
		if ( empty( $this->recipient_email ) && ! empty( $row->client_id ) ) {
			$deliverable = \GatherGrove\Booking\Services\ClientService::deliverable_email( (int) $row->client_id );
			if ( '' !== $deliverable ) {
				$this->recipient_email = $deliverable;
				global $wpdb;
				$member_name = (string) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT name FROM %i WHERE id = %d",
						DbTables::clients(),
						(int) $row->client_id
					)
				);
				if ( '' !== $member_name ) {
					$this->booked_for = $member_name;
					if ( empty( $this->client_name ) ) {
						$this->client_name = $member_name;
					}
				}
			}
		}

		// Purchaser receipt copy (gift / "booked for someone else"): the
		// recipient was addressed above; re-point this copy to the BUYER and
		// move the booked person into the "Booked for" row so the receipt reads
		// "You booked X for <recipient>".
		if ( $this->is_purchaser_copy ) {
			if ( '' === $this->booked_for ) {
				$this->booked_for = $this->client_name;
			}
			$this->client_name         = '' !== $this->purchaser_name ? $this->purchaser_name : $this->client_name;
			$this->recipient_email     = $this->purchaser_email;
			$this->recipient_user_id_v = null;
		}

		// ── Class or Service (rule 127 — service-bound sessions carry
		// service_id>0 with class_id=0; the booking subject is the
		// service post title in that case).
		$this->class_id   = (int) $row->class_id;
		$service_id       = (int) ( $row->service_id ?? 0 );
		if ( $service_id > 0 ) {
			$service_post     = get_post( $service_id );
			$this->class_name = $service_post ? $service_post->post_title : '';
		} else {
			$class_post       = get_post( $this->class_id );
			$this->class_name = $class_post ? $class_post->post_title : '';
		}

		// ── Location ─────────────────────────────────────────────────────────
		$this->location_id       = (int) $row->location_id;
		$location_post           = get_post( $this->location_id );
		$this->location_name     = $location_post ? $location_post->post_title : '';
		$this->location_address  = LocationAddress::single_line( $this->location_id );
		$this->location_timezone = (string) get_post_meta( (int) $row->location_id, 'gg_location_timezone', true );

		if ( empty( $this->location_timezone ) ) {
			$this->location_timezone = DateTimeHelper::get_site_timezone();
		}

		// ── Instructor ────────────────────────────────────────────────────────
		$this->instructor_id    = (int) $row->instructor_id;
		$instructor_post        = get_post( $this->instructor_id );
		$this->instructor_name  = $instructor_post ? $instructor_post->post_title : '';

		// ── Team Teaching: co-instructors on this session ───────────────────────
		$this->session_id = (int) $row->session_id;
		$gg_co_names      = array_column(
			\GatherGrove\Booking\Services\SessionInstructors::co_for_session_named( $this->session_id ),
			'name'
		);
		$this->instructor_co_clause = \GatherGrove\Booking\Services\SessionInstructors::with_clause( $gg_co_names );
		// Full team string ({instructor_team} token) — of-record lead first, then co.
		$this->instructor_team = \GatherGrove\Booking\Services\SessionInstructors::join_names(
			array_filter( array_merge( [ $this->instructor_name ], $gg_co_names ) )
		);

		// ── Dates ─────────────────────────────────────────────────────────────
		$this->start_db = (string) $row->start_datetime;
		$this->end_db   = (string) $row->end_datetime;

		try {
			$tz = new \DateTimeZone( $this->location_timezone );
			$dt = DateTimeHelper::from_db( $row->start_datetime )->setTimezone( $tz );

			$this->session_date = DateTimeHelper::i18n_format( $dt, 'l, F j, Y' );
			$this->session_time = \GatherGrove\Booking\Utilities\DateTimeHelper::with_zone( $dt, 'g:i A' );

			// UTC compact format for Google Calendar link.
			$this->gc_start = \GatherGrove\Booking\Services\Calendar\CalendarLinks::utc_compact( (string) $row->start_datetime );
			$this->gc_end   = \GatherGrove\Booking\Services\Calendar\CalendarLinks::utc_compact( (string) $row->end_datetime );
		} catch ( \Throwable $e ) {
			Logger::error( 'BookingConfirmedEmail: date conversion failed.', [ 'error' => $e->getMessage() ] );
		}

		// ── Payment ───────────────────────────────────────────────────────────
		$this->amount_paid = (float) ( $row->amount_paid ?? 0.0 );
		// Pay at the door (#254): nothing was charged online, so the email
		// says what to bring instead of an "Amount paid" line.
		$this->amount_due  = \GatherGrove\Booking\Services\PayAtDoor::is_owed( $row )
			? max( 0.0, (float) ( $row->total_amount ?? 0.0 ) - $this->amount_paid )
			: 0.0;
		// Alt payment methods (docs/alt-payment-methods-spec.md §7): the same
		// Venmo / Zelle / Other details the pay panel showed after booking.
		if ( $this->amount_due > 0.0 ) {
			$this->alt_payment = \GatherGrove\Booking\Services\AltPayments::for_booking( (int) $row->id ) ?? [];
		}
		$this->currency    = ! empty( $row->currency ) ? $row->currency : 'USD';
		$this->virtual_url = $row->virtual_url ?? '';
		$this->is_demo     = 1 === (int) ( $row->is_demo ?? 0 );

		// ── Refund terms (rule 184) ──────────────────────────────────────────
		// The terms the software applies, in plain words, then the studio's
		// own policy text if any. See CancellationPolicy / RefundTerms.
		$this->cancellation_policy = CancellationPolicy::notice( (int) $this->class_id );
	}
}
