<?php
/**
 * Per-booking calendar invite — the single source of the .ics a customer
 * adds to their own calendar after booking a class or an appointment.
 *
 * WHY THIS EXISTS (the bug it retires): confirmation emails used to carry
 * the invite as a PHPMailer STRING attachment (in-memory content, so a
 * deferred Action Scheduler send still carried it — see
 * Notifications\MailThrottle). That is correct PHPMailer usage, but
 * FluentSMTP replaces wp_mail() wholesale and its SMTP handler re-adds
 * every harvested attachment through the PATH-based addAttachment(),
 * never checking PHPMailer's isStringAttachment flag — so the raw
 * "BEGIN:VCALENDAR…" body was passed in as a filename and the send died
 * with "Could not access file". It failed ASYMMETRICALLY: the studio's own
 * admin notification has no attachment and sent fine, so staff saw nothing
 * wrong while every customer confirmation for that site silently failed.
 *
 * Chasing per-mailer attachment compatibility is unwinnable (API-based
 * providers mishandle string attachments too, each differently), so the
 * invite now has a URL and the email carries a link. Nothing rides in the
 * mail payload, so no mailer can break it.
 *
 * Auth model: the URL carries the booking id plus a 128-bit HMAC of that
 * id, keyed on wp_salt('auth'). Same public-link posture as the invoice,
 * waitlist-offer and instructor-feed URLs — the token IS the credential —
 * but derived rather than stored, so this needed NO schema change and no
 * token column to keep in sync. The id travels in the URL alongside it so
 * the endpoint is a direct lookup, not a scan.
 *
 * @package GatherGrove\Booking\Services\Calendar
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services\Calendar;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\SessionInstructors;
use GatherGrove\Booking\Utilities\LocationAddress;

final class BookingInvite {

	/**
	 * Namespacing prefix for the HMAC message. Keeps a booking token from
	 * ever colliding with another id-keyed token derived off the same salt.
	 */
	private const TOKEN_CONTEXT = 'gg_booking_invite:';

	/** Token length in hex characters (128 bits). Matches the feed token shape. */
	private const TOKEN_LENGTH = 32;

	/**
	 * Booking statuses that no longer deserve a calendar invite. A cancelled
	 * booking's emailed link goes dead rather than seeding a calendar with a
	 * session the member is no longer holding a seat in.
	 *
	 * @var string[]
	 */
	private const DEAD_STATUSES = [ 'cancelled', 'late_cancel' ];

	// -------------------------------------------------------------------------
	// Token + URL
	// -------------------------------------------------------------------------

	/**
	 * The invite token for a booking — a truncated HMAC of the booking id.
	 *
	 * Deterministic: the same booking always yields the same URL, so a
	 * resent confirmation does not invalidate the first one. Rotating
	 * wp_salt('auth') invalidates every outstanding link, which is the
	 * intended blast radius for a salt rotation.
	 */
	public static function token_for( int $booking_id ): string {
		if ( $booking_id <= 0 ) {
			return '';
		}

		return substr(
			hash_hmac( 'sha256', self::TOKEN_CONTEXT . $booking_id, wp_salt( 'auth' ) ),
			0,
			self::TOKEN_LENGTH
		);
	}

	/**
	 * Constant-time token check. Malformed tokens fail without hashing.
	 */
	public static function verify_token( int $booking_id, string $token ): bool {
		if ( $booking_id <= 0 || 1 !== preg_match( '/^[a-f0-9]{' . self::TOKEN_LENGTH . '}$/', $token ) ) {
			return false;
		}

		return hash_equals( self::token_for( $booking_id ), $token );
	}

	/**
	 * The public invite URL (…/gather-grove-booking/invite/{id}/{token}.ics).
	 *
	 * No trailing-slash variant: calendar clients treat the URL as an opaque
	 * file path, same as the instructor subscribe feed.
	 *
	 * @return string '' for an invalid booking id.
	 */
	public static function url_for( int $booking_id ): string {
		$token = self::token_for( $booking_id );
		if ( '' === $token ) {
			return '';
		}

		return home_url( '/gather-grove-booking/invite/' . $booking_id . '/' . $token . '.ics' );
	}

	// -------------------------------------------------------------------------
	// Event + document
	// -------------------------------------------------------------------------

	/**
	 * Builds the VEVENT array for a booking, or null when the booking has no
	 * invite to give.
	 *
	 * This is the shared source the confirmation emails and the public
	 * endpoint both read, so the link in the email and the file it serves
	 * cannot drift apart. It was previously duplicated inline in
	 * BookingConfirmedEmail::get_attachments() and its appointment twin.
	 *
	 * Returns null for: an unknown booking, a demo booking (a sandbox
	 * booking must never seed a real calendar), a session missing the
	 * datetimes / title an invite needs, or — unless $include_cancelled — a
	 * cancelled booking (the per-booking file serves it as CANCELLED; a
	 * course file leaves its cancelled dates out).
	 *
	 * @return array<string, mixed>|null
	 */
	public static function event_for( int $booking_id, bool $include_cancelled = false ): ?array {
		if ( $booking_id <= 0 ) {
			return null;
		}

		global $wpdb;

		$bookings_t = DbTables::bookings();
		$sessions_t = DbTables::sessions();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT b.id, b.status, b.is_demo, b.session_id, b.created_at, b.updated_at,
				        s.start_datetime, s.end_datetime, s.virtual_url,
				        s.class_id, s.service_id, s.location_id, s.instructor_id
				 FROM %i b
				 JOIN %i s ON s.id = b.session_id
				 WHERE b.id = %d",
				$bookings_t,
				$sessions_t,
				$booking_id
			)
		);

		if ( ! $row ) {
			return null;
		}

		if ( 1 === (int) ( $row->is_demo ?? 0 ) ) {
			return null;
		}

		$cancelled = in_array( (string) ( $row->status ?? '' ), self::DEAD_STATUSES, true );
		if ( $cancelled && ! $include_cancelled ) {
			return null;
		}

		$start = (string) ( $row->start_datetime ?? '' );
		$end   = (string) ( $row->end_datetime ?? '' );
		if ( '' === $start || '' === $end ) {
			return null;
		}

		// Rule 127: a service-bound session carries service_id > 0 with
		// class_id = 0, and the booking's subject is the service title.
		$service_id     = (int) ( $row->service_id ?? 0 );
		$is_appointment = $service_id > 0;
		$subject_post   = get_post( $is_appointment ? $service_id : (int) ( $row->class_id ?? 0 ) );
		$summary        = $subject_post ? (string) $subject_post->post_title : '';

		if ( '' === $summary ) {
			return null;
		}

		$location_post    = get_post( (int) ( $row->location_id ?? 0 ) );
		$location_name    = $location_post ? (string) $location_post->post_title : '';
		$virtual_url      = (string) ( $row->virtual_url ?? '' );
		$ics_location     = LocationAddress::for_calendar(
			(int) ( $row->location_id ?? 0 ),
			$location_name,
			$virtual_url
		);

		$description = $is_appointment
			? sprintf(
				/* translators: %d: booking reference number */
				__( 'Appointment #%d', 'gather-grove-booking' ),
				$booking_id
			)
			: sprintf(
				/* translators: %d: booking reference number */
				__( 'Booking #%d', 'gather-grove-booking' ),
				$booking_id
			);

		$with = self::instructor_line( (int) ( $row->instructor_id ?? 0 ), (int) ( $row->session_id ?? 0 ), $is_appointment );
		if ( '' !== $with ) {
			$description .= "\n" . sprintf(
				/* translators: %s: instructor name(s) */
				__( 'With %s', 'gather-grove-booking' ),
				$with
			);
		}

		if ( '' !== $virtual_url ) {
			$description .= "\n" . sprintf(
				/* translators: %s: online meeting URL */
				__( 'Join online: %s', 'gather-grove-booking' ),
				$virtual_url
			);
		}

		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		if ( '' === $host ) {
			$host = 'gather-grove-booking';
		}

		return [
			'uid'         => 'booking-' . $booking_id . '@' . $host,
			'start'       => $start,
			'end'         => $end,
			'summary'     => $summary,
			'location'    => $ics_location,
			'description' => $description,
			'url'         => $virtual_url,
			'status'      => $cancelled ? 'CANCELLED' : 'CONFIRMED',
			// Minutes the booking row has been changed since it was made:
			// only ever grows (updated_at moves forward on a move, a cancel,
			// a payment), so a re-downloaded invite always outranks the copy
			// a calendar already holds under the same UID.
			'sequence'    => max( 0, (int) floor( ( (int) strtotime( (string) ( $row->updated_at ?? '' ) . ' UTC' ) - (int) strtotime( (string) ( $row->created_at ?? '' ) . ' UTC' ) ) / 60 ) ),
		];
	}

	/**
	 * The rendered .ics document for a booking, or '' when there is nothing
	 * to serve.
	 *
	 * METHOD:PUBLISH, not REQUEST. The old emailed attachment used REQUEST
	 * with an ATTENDEE so Gmail/Outlook would draw an inline RSVP card, but
	 * a downloaded file has no addressee — the endpoint cannot know who is
	 * fetching it, and a REQUEST naming the wrong attendee is worse than
	 * none. ORGANIZER is still emitted so the studio is credited as the
	 * source.
	 */
	public static function ics_for( int $booking_id ): string {
		// A cancelled booking is served as STATUS:CANCELLED rather than a
		// 404, so opening its link again takes the event off the calendar.
		$event = self::event_for( $booking_id, true );
		if ( null === $event ) {
			return '';
		}

		$studio_name = (string) SettingsManager::get( 'branding.studio_name', (string) get_bloginfo( 'name' ) );
		$from_name   = (string) SettingsManager::get( 'notifications.from_name', $studio_name );
		$from_email  = (string) SettingsManager::get( 'notifications.from_email', (string) get_bloginfo( 'admin_email' ) );

		return IcsBuilder::build(
			[ $event ],
			[
				'method'    => 'PUBLISH',
				'organizer' => [
					'name'  => $from_name,
					'email' => $from_email,
				],
			]
		);
	}

	// -------------------------------------------------------------------------
	// Private
	// -------------------------------------------------------------------------

	/**
	 * The "With …" line for the invite description.
	 *
	 * Class bookings name the full teaching team (lead of record first, then
	 * co-instructors) exactly as the old attachment did; appointments name
	 * only the instructor the session is bound to, since Team Teaching does
	 * not apply to one-to-one services.
	 */
	private static function instructor_line( int $instructor_id, int $session_id, bool $is_appointment ): string {
		$instructor_post = $instructor_id > 0 ? get_post( $instructor_id ) : null;
		$lead            = $instructor_post ? (string) $instructor_post->post_title : '';

		if ( $is_appointment || $session_id <= 0 ) {
			return $lead;
		}

		$co_names = array_column(
			SessionInstructors::co_for_session_named( $session_id ),
			'name'
		);

		return SessionInstructors::join_names( array_filter( array_merge( [ $lead ], $co_names ) ) );
	}
}
