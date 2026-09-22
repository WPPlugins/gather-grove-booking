<?php
/**
 * Add-to-calendar link builder — the single source of the Google Calendar
 * template URL, replacing the three ad-hoc builders that used to live in
 * BookingConfirmedEmail, AppointmentConfirmedEmail, and
 * ClientDashboardWidget.
 *
 * Times are always UTC in Google's compact basic format ('Ymd\THis\Z') —
 * Google converts to the viewer's calendar timezone itself, so passing UTC
 * with the trailing Z is both correct and DST-proof. (The old dashboard
 * builder passed a *local* wall time with no zone designator, which
 * silently shifted the event for any user whose Google Calendar timezone
 * differed from the site's — consolidating here fixes that.)
 *
 * @package GatherGrove\Booking\Services\Calendar
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services\Calendar;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Utilities\DateTimeHelper;

final class CalendarLinks {

	private const GOOGLE_RENDER_BASE = 'https://calendar.google.com/calendar/render';

	/**
	 * Builds the Google Calendar "add event" template URL.
	 *
	 * Built by hand rather than via add_query_arg() so the output is fully
	 * deterministic (and unit-testable without WP loaded): rawurlencode on
	 * every value, fixed parameter order matching the previous builders.
	 *
	 * @param string $title         Event title (plain text).
	 * @param string $start_compact UTC start in 'Ymd\THis\Z' (see utc_compact()).
	 * @param string $end_compact   UTC end in the same format.
	 * @param string $details       Optional description line(s).
	 * @param string $location      Optional location string.
	 */
	public static function google_url(
		string $title,
		string $start_compact,
		string $end_compact,
		string $details = '',
		string $location = ''
	): string {
		return self::GOOGLE_RENDER_BASE
			. '?action=TEMPLATE'
			. '&text=' . rawurlencode( $title )
			. '&dates=' . rawurlencode( $start_compact . '/' . $end_compact )
			. '&details=' . rawurlencode( $details )
			. '&location=' . rawurlencode( $location );
	}

	/**
	 * Converts a UTC DB datetime ('Y-m-d H:i:s', rule 5) to Google's compact
	 * UTC format ('Ymd\THis\Z') — the same shape IcsBuilder::utc_basic()
	 * emits for DTSTART/DTEND.
	 *
	 * @throws \RuntimeException When the input doesn't parse (from_db).
	 */
	public static function utc_compact( string $db_datetime ): string {
		return DateTimeHelper::from_db( $db_datetime )->format( 'Ymd\THis\Z' );
	}
}
