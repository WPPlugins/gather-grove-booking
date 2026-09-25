<?php
/**
 * The base URL a Book / Enroll button appends `session_id` to.
 *
 * 🚨 Modal booking must not depend on a booking page existing. The click
 * interceptor in gather-grove-booking-core.js reads `session_id` off the href
 * and fetches the booking-form fragment itself; the href is only where a
 * JS-off visitor (or a failed modal fetch) lands. The Paeony (booking#281,
 * 2026-09-25) never ran the Starter Page importer, so `general.booking_page_url`
 * was empty and every widget rendered its Book button DISABLED ("Booking page
 * not configured") while the calendar popover rendered none at all — a live,
 * priced class nobody could book, found only when the studio owner clicked
 * through after an email went out.
 *
 * Five renderers had the same `'' === $booking_url` gate (Schedule cards and
 * list, Sessions List, Class Card / Discovery, Book Now button, and the
 * calendar popover in JS — see bookingHref() there). They all route here now.
 *
 * @package GatherGrove\Booking\Elementor\Support
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\Support;

defined( 'ABSPATH' ) || exit;

final class BookHref {

	/**
	 * @param string $booking_url The configured booking page ('' when none).
	 * @param bool   $modal       Whether this button opens the booking modal.
	 * @param int    $class_id    The class the button books; its page is the
	 *                            JS-off fallback.
	 * @return string The base URL, or '' when the button genuinely has nowhere
	 *                to go ('navigate' mode with no booking page).
	 */
	public static function base( string $booking_url, bool $modal, int $class_id ): string {
		if ( '' !== $booking_url || ! $modal ) {
			return $booking_url;
		}
		return self::fallback( $class_id );
	}

	/** The class page, else the home page. Never ''. */
	public static function fallback( int $class_id ): string {
		$permalink = $class_id > 0 ? get_permalink( $class_id ) : false;
		return $permalink ? (string) $permalink : (string) home_url( '/' );
	}
}
