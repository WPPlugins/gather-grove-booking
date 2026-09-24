<?php
/**
 * One canonical postal address for a `ggrove_location`, shared by every surface
 * that has to tell a human where to physically go.
 *
 * This exists because "where is it?" was answered three different ways, and
 * mostly not at all. `BookingReminderEmail` built `street, city, state, zip`;
 * `PreClassPrepSender` built `street · city, state` and dropped the zip; every
 * other notification — the booking confirmation included — printed only the
 * location's post title. For a studio whose title is its brand name ("The
 * Source Yoga & Healing Center") rather than a street, that means the single
 * email a first-time student actually opens tells them the name of a place they
 * have never been and no way to find it.
 *
 * The same blank fed the calendar hand-offs. `CalendarLinks::google_url()` and
 * `IcsBuilder` both accept a location string and both were handed the post
 * title, so "Add to Calendar" produced an entry Maps cannot resolve — the exact
 * moment a student is most likely to need directions.
 *
 * ── Two things worth knowing before you touch this ────────────────────────
 *
 * 1. **The street key is `gg_location_address_1`, not `gg_location_street`.**
 *    `LocationStreetTag::get_name()` returns the *string* `gg_location_street`
 *    as its Elementor tag ID, which reads exactly like a meta key and is not
 *    one — the same file reads `address_1` a few lines later. Anything that
 *    infers the meta key from that tag name writes a key nothing ever reads,
 *    and every address on the site silently goes blank while the admin screen
 *    still shows the value. {@see LocationPostType::register_meta()} is the
 *    authority on which keys exist.
 *
 * 2. **Virtual locations return `''` on purpose.** A Zoom room has no street,
 *    and emitting a half-filled address for one puts ", , CO" in a
 *    confirmation. Callers already fall back to the join URL when this is
 *    empty, which is the correct thing to show for an online session.
 *
 * @package GatherGrove\Booking
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Utilities;

defined( 'ABSPATH' ) || exit;

final class LocationAddress {

	/**
	 * Single-line postal address, US convention: street, city, state zip.
	 *
	 * "116 Alder St., Crestone, CO 81131" — note the state and zip are joined
	 * by a space rather than a comma, which is how a mail carrier, a
	 * geocoder, and a human all expect to read it. The previous
	 * comma-before-zip form ("Crestone, CO, 81131") was not wrong so much as
	 * conspicuously machine-generated.
	 *
	 * Every part is optional and blanks collapse, so a studio that has filled
	 * in only a city still gets "Crestone, CO" rather than a string of stray
	 * punctuation. Returns `''` when nothing usable is on file, which every
	 * caller treats as "no address to show".
	 *
	 * @param int $location_id `ggrove_location` post ID.
	 * @return string Formatted address, or '' when virtual/empty/not a location.
	 */
	public static function single_line( int $location_id ): string {
		if ( $location_id <= 0 ) {
			return '';
		}

		if ( get_post_meta( $location_id, 'gg_location_is_virtual', true ) ) {
			return '';
		}

		$street = array_filter(
			[
				self::meta( $location_id, 'gg_location_address_1' ),
				self::meta( $location_id, 'gg_location_address_2' ),
			],
			static fn( string $part ): bool => '' !== $part
		);

		$city  = self::meta( $location_id, 'gg_location_city' );
		$state = self::meta( $location_id, 'gg_location_state' );
		$zip   = self::meta( $location_id, 'gg_location_zip' );

		// State and zip are one unit ("CO 81131"); city joins them with a
		// comma only when there is a city to separate.
		$region = trim( $state . ' ' . $zip );

		$parts = array_filter(
			array_merge(
				$street,
				[ $city, $region ]
			),
			static fn( string $part ): bool => '' !== $part
		);

		return implode( ', ', $parts );
	}

	/**
	 * The location string handed to a calendar hand-off.
	 *
	 * Google Calendar's `location` param and the `.ics` `LOCATION:` field both
	 * feed a maps lookup, and both used to receive the location's post title
	 * alone. A studio whose title is its brand ("The Source Yoga & Healing
	 * Center") rather than a street therefore produced a calendar entry no map
	 * could resolve — at precisely the moment a student taps it for directions.
	 *
	 * Name *and* address, because the entry is read by a person before it is
	 * parsed by a geocoder: "The Source Yoga & Healing Center, 116 Alder St.,
	 * Crestone, CO 81131" tells them where they are going and still resolves.
	 * Virtual sessions have no street, so they fall through to the join URL,
	 * which is the useful destination for an online class.
	 *
	 * @param int    $location_id   `ggrove_location` post ID.
	 * @param string $location_name Location post title, may be ''.
	 * @param string $virtual_url   Join URL for online sessions, may be ''.
	 * @return string Calendar-facing location, possibly ''.
	 */
	public static function for_calendar( int $location_id, string $location_name, string $virtual_url = '' ): string {
		$parts = array_filter(
			[ trim( $location_name ), self::single_line( $location_id ) ],
			static fn( string $part ): bool => '' !== $part
		);

		if ( ! empty( $parts ) ) {
			return implode( ', ', $parts );
		}

		return $virtual_url;
	}

	/**
	 * Trimmed string post meta. Meta can hold non-scalars if something wrote
	 * badly; casting an array to string is a PHP notice, so guard the type.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 * @return string Trimmed value, or ''.
	 */
	private static function meta( int $post_id, string $key ): string {
		$value = get_post_meta( $post_id, $key, true );

		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}
}
