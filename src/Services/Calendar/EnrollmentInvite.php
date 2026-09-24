<?php
/**
 * Per-enrollment calendar invite — one .ics carrying every date of a course.
 *
 * WHY THIS EXISTS: an enrollment is one purchase that fans out into N child
 * bookings (rule 157). Each child already has its own single-event invite via
 * {@see BookingInvite}, but handing a buyer eight separate "add to calendar"
 * links for an eight-week course is the calendar equivalent of the eight
 * emails rule 157 exists to stop. This serves the whole course as a single
 * multi-VEVENT document, so one click seats the entire run.
 *
 * The events themselves are NOT built here — every VEVENT comes from
 * {@see BookingInvite::event_for()}, the same source the per-booking endpoint
 * reads. That is deliberate: a second copy of the event-building rules is how
 * the course invite and the per-session invite drift into disagreeing about
 * the same session. It also inherits that method's exclusions for free — a
 * cancelled child, or a demo booking, simply yields no event and drops out of
 * the document.
 *
 * Auth model is BookingInvite's, keyed on the enrollment id instead: the URL
 * carries the id plus a 128-bit HMAC of it, derived from wp_salt('auth') under
 * a distinct context string so an enrollment token can never be replayed as
 * the booking token for the same number.
 *
 * @package GatherGrove\Booking\Services\Calendar
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services\Calendar;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;

final class EnrollmentInvite {

	/**
	 * Namespacing prefix for the HMAC message. Distinct from BookingInvite's
	 * so enrollment #42's token is not booking #42's token.
	 */
	private const TOKEN_CONTEXT = 'gg_enrollment_invite:';

	/** Token length in hex characters (128 bits). Matches the booking invite. */
	private const TOKEN_LENGTH = 32;

	// -------------------------------------------------------------------------
	// Token + URL
	// -------------------------------------------------------------------------

	/**
	 * The invite token for an enrollment — a truncated HMAC of its id.
	 *
	 * Deterministic, so a resent confirmation reuses the first email's link.
	 */
	public static function token_for( int $enrollment_id ): string {
		if ( $enrollment_id <= 0 ) {
			return '';
		}

		return substr(
			hash_hmac( 'sha256', self::TOKEN_CONTEXT . $enrollment_id, wp_salt( 'auth' ) ),
			0,
			self::TOKEN_LENGTH
		);
	}

	/**
	 * Constant-time token check. Malformed tokens fail without hashing.
	 */
	public static function verify_token( int $enrollment_id, string $token ): bool {
		if ( $enrollment_id <= 0 || 1 !== preg_match( '/^[a-f0-9]{' . self::TOKEN_LENGTH . '}$/', $token ) ) {
			return false;
		}

		return hash_equals( self::token_for( $enrollment_id ), $token );
	}

	/**
	 * The public invite URL
	 * (…/gather-grove-booking/course-invite/{id}/{token}.ics).
	 *
	 * A distinct path segment from the per-booking invite, so the two rewrite
	 * rules cannot shadow each other.
	 *
	 * @return string '' for an invalid enrollment id.
	 */
	public static function url_for( int $enrollment_id ): string {
		$token = self::token_for( $enrollment_id );
		if ( '' === $token ) {
			return '';
		}

		return home_url( '/gather-grove-booking/course-invite/' . $enrollment_id . '/' . $token . '.ics' );
	}

	// -------------------------------------------------------------------------
	// Document
	// -------------------------------------------------------------------------

	/**
	 * Child booking ids of an enrollment, in session-start order.
	 *
	 * Ordered so the .ics events, and the date list in the confirmation email
	 * that links to it, run in the order the student will attend them.
	 *
	 * @return int[]
	 */
	public static function booking_ids_for( int $enrollment_id ): array {
		if ( $enrollment_id <= 0 ) {
			return [];
		}

		global $wpdb;

		$bookings_t = DbTables::bookings();
		$sessions_t = DbTables::sessions();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT b.id
				 FROM %i b
				 JOIN %i s ON s.id = b.session_id
				 WHERE b.enrollment_id = %d
				 ORDER BY s.start_datetime ASC, b.id ASC",
				$bookings_t,
				$sessions_t,
				$enrollment_id
			)
		);

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * The rendered multi-event .ics for an enrollment, or '' when there is
	 * nothing left to serve (every child cancelled, unknown enrollment, a
	 * demo purchase).
	 *
	 * METHOD:PUBLISH for the same reason BookingInvite uses it — a downloaded
	 * file has no addressee to name in an ATTENDEE line.
	 */
	public static function ics_for( int $enrollment_id ): string {
		$events = [];

		foreach ( self::booking_ids_for( $enrollment_id ) as $booking_id ) {
			$event = BookingInvite::event_for( $booking_id );
			if ( null !== $event ) {
				$events[] = $event;
			}
		}

		if ( [] === $events ) {
			return '';
		}

		$studio_name = (string) SettingsManager::get( 'branding.studio_name', (string) get_bloginfo( 'name' ) );
		$from_name   = (string) SettingsManager::get( 'notifications.from_name', $studio_name );
		$from_email  = (string) SettingsManager::get( 'notifications.from_email', (string) get_bloginfo( 'admin_email' ) );

		return IcsBuilder::build(
			$events,
			[
				'method'    => 'PUBLISH',
				'organizer' => [
					'name'  => $from_name,
					'email' => $from_email,
				],
			]
		);
	}
}
