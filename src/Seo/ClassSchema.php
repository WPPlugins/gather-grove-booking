<?php
/**
 * Emits Event / Course JSON-LD on class single pages.
 *
 * Why this exists:
 *   A studio's class pages are the pages people search for, and until now they
 *   carried only the generic WebPage graph an SEO plugin emits for any post.
 *   Everything Google wants for an Event rich result — real dated sessions, a
 *   price, an instructor, a venue, remaining seats — is already in the plugin;
 *   it just was not being published in a form a search engine can read.
 *
 * Shape:
 *   - Session-based class types emit one Event per upcoming session. Google
 *     reads multiple Event entities on a page happily, and per-session entities
 *     are what make a drop-in class eligible for date-stamped results.
 *   - Multi-week types (course / enrollment / retreat) emit a single Course
 *     with one CourseInstance covering the run. A learner enrolls in the
 *     course, not in week three of it, so a per-session Event would misdescribe
 *     the offer and compete with itself.
 *
 * Deliberately quiet when there is nothing true to say: no upcoming sessions
 * means no markup, rather than an Event with no date. Private classes are
 * skipped entirely — {@see SeoManager} noindexes them, and markup on a
 * noindexed page is at best wasted and at worst contradictory.
 *
 * @package GatherGrove\Booking
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Seo;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\DemoMode;
use GatherGrove\Booking\Utilities\ClassPrice;
use GatherGrove\Booking\Utilities\DateTimeHelper;

defined( 'ABSPATH' ) || exit;

final class ClassSchema {

	/**
	 * Upper bound on Events emitted for one class.
	 *
	 * A weekly drop-in generates sessions a year out (gg_class_session_horizon
	 * defaults to 365), and dumping fifty near-identical Events into the head
	 * costs page weight without adding anything a search engine will show.
	 */
	private const MAX_SESSIONS = 12;

	/**
	 * Class types that describe a run rather than a series of drop-ins.
	 *
	 * @var string[]
	 */
	private const COURSE_TYPES = [ 'course', 'enrollment', 'retreat' ];

	public function init(): void {
		// After SeoManager (priority 1) has had its say about noindex.
		add_action( 'wp_head', [ $this, 'maybe_output' ], 20 );
	}

	public function maybe_output(): void {
		if ( ! is_singular( 'ggrove_class' ) ) {
			return;
		}

		$class_id = get_queried_object_id();
		if ( $class_id <= 0 || 'publish' !== get_post_status( $class_id ) ) {
			return;
		}

		// Mirrors SeoManager's private-class noindex.
		if ( '1' === (string) get_post_meta( $class_id, 'gg_class_is_private', true ) ) {
			return;
		}

		// ⚠️ Never publish structured data for the demo studio.
		//
		// `is_demo = 0` on a session does NOT mean "real". The showroom seed is
		// deliberately stamped 0 so it survives the nightly purge (which clears
		// is_demo = 1 only), so on a site running Demo Mode the seeded classes
		// are indistinguishable from real ones by that column — on
		// gathergrove.io every one of the 849 sessions is is_demo = 0. Filtering
		// the session query on it therefore removes nothing, and this would have
		// published ten fictional yoga classes to Google as dated Events, with
		// prices, an instructor and a real venue attached.
		//
		// DemoMode::is_live_offering() is the canonical per-offering predicate:
		// Demo Mode sets the default, and a live-flagged class opts back in, so
		// a real offering and the sandbox can coexist on one site.
		if ( DemoMode::is_active() && ! DemoMode::is_live_offering( $class_id ) ) {
			return;
		}

		$graph = $this->build_graph( $class_id );

		/**
		 * Filters the JSON-LD graph before it is printed.
		 *
		 * @param array<int, array<string, mixed>> $graph    Schema.org entities.
		 * @param int                              $class_id Class post ID.
		 */
		$graph = (array) apply_filters( 'gather_grove_booking_schema_graph', $graph, $class_id );

		if ( [] === $graph ) {
			return;
		}

		// Slashes stay escaped on purpose: an unescaped `</script>` inside a
		// studio's own class description would otherwise close this tag early.
		$data = 1 === count( $graph ) ? $graph[0] : $graph;
		if ( false === wp_json_encode( $data, JSON_UNESCAPED_UNICODE ) ) {
			return;
		}

		// Encoded AT the echo: wp_json_encode() is the escaping function for
		// this context, and the review scanner only credits it there.
		echo "\t" . '<script type="application/ld+json">' . wp_json_encode( $data, JSON_UNESCAPED_UNICODE ) . '</script>' . "\n";
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	private function build_graph( int $class_id ): array {
		$sessions = $this->upcoming_sessions( $class_id );
		if ( [] === $sessions ) {
			return [];
		}

		$types = wp_get_object_terms( $class_id, 'ggrove_class_type', [ 'fields' => 'slugs' ] );
		$types = is_wp_error( $types ) ? [] : $types;

		if ( [] !== array_intersect( $types, self::COURSE_TYPES ) ) {
			return [ $this->build_course( $class_id, $sessions ) ];
		}

		$events = [];
		foreach ( $sessions as $session ) {
			$events[] = $this->build_event( $class_id, $session );
		}

		return $events;
	}

	/**
	 * Scheduled, future, non-demo sessions for a class.
	 *
	 * @return array<int, object>
	 */
	private function upcoming_sessions( int $class_id ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i -- phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
					WHERE class_id = %d
					AND status = %s
					AND is_demo = 0
					AND start_datetime > %s
					ORDER BY start_datetime ASC
					LIMIT %d',
				DbTables::sessions(),
				$class_id,
				'scheduled',
				current_time( 'mysql', true ),
				self::MAX_SESSIONS
			)
		); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		return is_array( $rows ) ? $rows : [];
	}

	/**
	 * @param object $session Session row.
	 * @return array<string, mixed>
	 */
	private function build_event( int $class_id, object $session ): array {
		$location_id = (int) ( $session->location_id ?? 0 );
		$is_virtual  = $this->is_virtual( $session, $location_id );

		$event = [
			'@context'            => 'https://schema.org',
			'@type'               => 'Event',
			'name'                => wp_strip_all_tags( get_the_title( $class_id ) ),
			'url'                 => get_permalink( $class_id ),
			'startDate'           => $this->iso_date( (string) $session->start_datetime, $location_id ),
			'eventStatus'         => 'https://schema.org/EventScheduled',
			'eventAttendanceMode' => $is_virtual
				? 'https://schema.org/OnlineEventAttendanceMode'
				: 'https://schema.org/OfflineEventAttendanceMode',
			'organizer'           => $this->organizer(),
		];

		$end = $this->iso_date( (string) ( $session->end_datetime ?? '' ), $location_id );
		if ( '' !== $end ) {
			$event['endDate'] = $end;
		}

		$description = $this->description( $class_id );
		if ( '' !== $description ) {
			$event['description'] = $description;
		}

		$image = $this->image( $class_id );
		if ( '' !== $image ) {
			$event['image'] = $image;
		}

		$location = $this->location( $location_id, $is_virtual, $class_id );
		if ( [] !== $location ) {
			$event['location'] = $location;
		}

		$performer = $this->performer( (int) ( $session->instructor_id ?? 0 ), $class_id );
		if ( [] !== $performer ) {
			$event['performer'] = $performer;
		}

		$capacity = (int) ( $session->capacity ?? 0 );
		$taken    = (int) ( $session->seats_taken ?? 0 );
		if ( $capacity > 0 ) {
			$event['maximumAttendeeCapacity']   = $capacity;
			$event['remainingAttendeeCapacity'] = max( 0, $capacity - $taken );
		}

		$offer = $this->offer( $class_id, $capacity > 0 && $taken >= $capacity, false );
		if ( [] !== $offer ) {
			$event['offers'] = $offer;
		}

		return $event;
	}

	/**
	 * @param array<int, object> $sessions Ordered ascending.
	 * @return array<string, mixed>
	 */
	private function build_course( int $class_id, array $sessions ): array {
		$first       = $sessions[0];
		$last        = $sessions[ count( $sessions ) - 1 ];
		$location_id = (int) ( $first->location_id ?? 0 );
		$is_virtual  = $this->is_virtual( $first, $location_id );

		$course = [
			'@context'  => 'https://schema.org',
			'@type'     => 'Course',
			'name'      => wp_strip_all_tags( get_the_title( $class_id ) ),
			'url'       => get_permalink( $class_id ),
			'provider'  => $this->organizer(),
		];

		$description = $this->description( $class_id );
		if ( '' !== $description ) {
			$course['description'] = $description;
		}

		$image = $this->image( $class_id );
		if ( '' !== $image ) {
			$course['image'] = $image;
		}

		$instance = [
			'@type'              => 'CourseInstance',
			'courseMode'         => $is_virtual ? 'online' : 'onsite',
			'startDate'          => $this->iso_date( (string) $first->start_datetime, $location_id ),
			'courseWorkload'     => $this->workload( $class_id, count( $sessions ) ),
		];

		$end = $this->iso_date( (string) ( $last->end_datetime ?? $last->start_datetime ), $location_id );
		if ( '' !== $end ) {
			$instance['endDate'] = $end;
		}

		$location = $this->location( $location_id, $is_virtual, $class_id );
		if ( [] !== $location ) {
			$instance['location'] = $location;
		}

		$performer = $this->performer( (int) ( $first->instructor_id ?? 0 ), $class_id );
		if ( [] !== $performer ) {
			$instance['instructor'] = $performer;
		}

		$course['hasCourseInstance'] = [ $instance ];

		$offer = $this->offer( $class_id, false, true );
		if ( [] !== $offer ) {
			$course['offers'] = $offer;
		}

		return $course;
	}

	/**
	 * ISO-8601 with a real UTC offset, in the venue's timezone where it has one.
	 *
	 * Sessions are stored UTC. Emitting the raw UTC string would be accurate but
	 * would show a class as 10pm when the studio teaches it at 6pm, so the
	 * offset is resolved against the location's timezone and then the site's.
	 */
	private function iso_date( string $utc_datetime, int $location_id ): string {
		$utc_datetime = trim( $utc_datetime );
		if ( '' === $utc_datetime || '0000-00-00 00:00:00' === $utc_datetime ) {
			return '';
		}

		$timezone = '';
		if ( $location_id > 0 ) {
			$timezone = (string) get_post_meta( $location_id, 'gg_location_timezone', true );
		}
		if ( '' === $timezone ) {
			$timezone = DateTimeHelper::get_site_timezone();
		}

		try {
			return DateTimeHelper::to_local( DateTimeHelper::from_db( $utc_datetime ), $timezone )->format( 'c' );
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	private function organizer(): array {
		// Settings keys are `group.field`; a bare key trips a doing_it_wrong.
		$name = (string) SettingsManager::get( 'branding.studio_name', '' );
		if ( '' === $name ) {
			$name = (string) get_bloginfo( 'name' );
		}

		return [
			'@type' => 'Organization',
			'name'  => $name,
			'url'   => home_url( '/' ),
		];
	}

	/**
	 * Is this session taught online?
	 *
	 * 🚨 A studio can express "online" in EITHER of two places, and reading only
	 * one publishes structured data that contradicts itself. The session row's
	 * `virtual_url` is the per-session meeting link — but a studio that keeps
	 * one standing room sets `gg_location_is_virtual` on the LOCATION instead
	 * and leaves the column empty. Keying off the column alone advertised every
	 * such session as `OfflineEventAttendanceMode` at a physical `Place` named
	 * "Online — Live via Zoom": a venue Google is invited to put on a map, with
	 * no address, for a class nobody can travel to. Google flags the pair.
	 *
	 * @param object $session Session row.
	 */
	private function is_virtual( object $session, int $location_id ): bool {
		if ( '' !== trim( (string) ( $session->virtual_url ?? '' ) ) ) {
			return true;
		}

		return $location_id > 0
			&& (bool) get_post_meta( $location_id, 'gg_location_is_virtual', true );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function location( int $location_id, bool $is_virtual, int $class_id ): array {
		if ( $is_virtual ) {
			// ⚠️ The class page, NEVER the meeting link. Sessions carry a real
			// join URL and JSON-LD is world-readable, so publishing it here
			// hands every scraper a door into a paid class. Google asks only
			// for the page that explains how to attend, which is this one.
			return [
				'@type' => 'VirtualLocation',
				'url'   => get_permalink( $class_id ),
			];
		}

		if ( $location_id <= 0 || 'publish' !== get_post_status( $location_id ) ) {
			return [];
		}

		$place = [
			'@type' => 'Place',
			'name'  => wp_strip_all_tags( get_the_title( $location_id ) ),
		];

		// The metabox stores the street across two fields; there is no
		// `gg_location_street` key, so reading one emits no address at all.
		$street = array_filter(
			[
				(string) get_post_meta( $location_id, 'gg_location_address_1', true ),
				(string) get_post_meta( $location_id, 'gg_location_address_2', true ),
			],
			static fn( string $part ): bool => '' !== trim( $part )
		);

		$address = array_filter(
			[
				'streetAddress'   => implode( ', ', $street ),
				'addressLocality' => (string) get_post_meta( $location_id, 'gg_location_city', true ),
				'addressRegion'   => (string) get_post_meta( $location_id, 'gg_location_state', true ),
				'postalCode'      => (string) get_post_meta( $location_id, 'gg_location_zip', true ),
				'addressCountry'  => (string) get_post_meta( $location_id, 'gg_location_country', true ),
			],
			static fn( $value ): bool => '' !== trim( (string) $value )
		);

		// A Place with no address at all tells a search engine nothing, and
		// Google rejects the Event rather than partially accepting it.
		if ( [] !== $address ) {
			$place['address'] = [ '@type' => 'PostalAddress' ] + $address;
		}

		return $place;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function performer( int $instructor_id, int $class_id ): array {
		if ( $instructor_id <= 0 ) {
			$instructor_id = (int) get_post_meta( $class_id, 'gg_class_instructor_id', true );
		}
		if ( $instructor_id <= 0 || 'publish' !== get_post_status( $instructor_id ) ) {
			return [];
		}

		return [
			'@type' => 'Person',
			'name'  => wp_strip_all_tags( get_the_title( $instructor_id ) ),
			'url'   => get_permalink( $instructor_id ),
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	/**
	 * @param bool $whole_course True for the Course node (one offer for the
	 *                           whole run), false for one Event (a session).
	 */
	private function offer( int $class_id, bool $sold_out, bool $whole_course ): array {
		$currency     = strtoupper( (string) SettingsManager::get( 'general.currency', 'USD' ) );
		$availability = $sold_out ? 'https://schema.org/SoldOut' : 'https://schema.org/InStock';

		// A sliding scale (rule 135, 1.260.0) has no single price: publish the
		// band as an AggregateOffer — lowPrice the lowest amount the class
		// accepts (0 when $0 is allowed), highPrice its maximum, omitted when
		// there is no ceiling. AggregateOffer is an Offer subtype that
		// schema.org's Event / Course `offers` accept; publishing the
		// suggested or drop-in amount as `price` would state a price nobody
		// is required to pay.
		$sliding = ClassPrice::sliding( $class_id );
		if ( null !== $sliding ) {
			$offer = [
				'@type'         => 'AggregateOffer',
				'lowPrice'      => number_format( (float) $sliding['floor'], 2, '.', '' ),
				'priceCurrency' => $currency,
				'availability'  => $availability,
				'url'           => get_permalink( $class_id ),
			];
			if ( $sliding['max'] > 0 ) {
				$offer['highPrice'] = number_format( (float) $sliding['max'], 2, '.', '' );
			}

			return $offer;
		}

		// 🐛 HVIA 2026-11-03: a $150 enrollment course published price 0.00,
		// because only the drop-in price was read and an enrollment class
		// stores "0.00" there. The price that buys in is the course price on
		// an enrollment class (ClassPrice::amount()), except for one session's
		// Event when the course also sells drop-ins.
		$mode = (string) get_post_meta( $class_id, 'gg_class_mode', true );
		$key  = 'enrollment' === $mode && ( $whole_course || ! ClassPrice::allows_dropin_alongside( $class_id ) )
			? 'gg_class_course_price'
			: 'gg_class_price_dropin';
		$raw  = get_post_meta( $class_id, $key, true );
		if ( '' === $raw || null === $raw || false === $raw ) {
			return [];
		}

		return [
			'@type'         => 'Offer',
			'price'         => number_format( (float) $raw, 2, '.', '' ),
			'priceCurrency' => $currency,
			'availability'  => $availability,
			'url'           => get_permalink( $class_id ),
		];
	}

	private function description( int $class_id ): string {
		$text = (string) get_post_meta( $class_id, 'gg_class_description', true );
		if ( '' === trim( $text ) ) {
			$post = get_post( $class_id );
			$text = $post instanceof \WP_Post ? $post->post_content : '';
		}

		$text = trim( wp_strip_all_tags( $text ) );

		return '' === $text ? '' : wp_html_excerpt( $text, 500, '…' );
	}

	/**
	 * The class's own picture, else the site's.
	 *
	 * Google asks for `image` on an Event (Search Console "Missing field
	 * image"; 28 HVIA classes had no featured image, 2026-11-03). In order:
	 * featured image, flyer, first gallery image (rule 118's three slots),
	 * the SEO plugin's default share image (Yoast, Rank Math), the site logo,
	 * the site icon. Filter: `gather_grove_booking_schema_image`.
	 */
	private function image( int $class_id ): string {
		$url = (string) get_the_post_thumbnail_url( $class_id, 'large' );

		if ( '' === $url ) {
			$ids = array_merge(
				[ (int) get_post_meta( $class_id, 'gg_class_flyer_id', true ) ],
				array_map( 'intval', (array) get_post_meta( $class_id, 'gg_class_gallery_ids', true ) )
			);
			foreach ( $ids as $id ) {
				if ( $id > 0 && wp_attachment_is_image( $id ) ) {
					$url = (string) wp_get_attachment_image_url( $id, 'large' );
					if ( '' !== $url ) {
						break;
					}
				}
			}
		}

		if ( '' === $url ) {
			$url = $this->site_image();
		}

		/**
		 * The image published in a class's Event / Course JSON-LD.
		 *
		 * @param string $url      '' publishes no image.
		 * @param int    $class_id
		 */
		$url = (string) apply_filters( 'gather_grove_booking_schema_image', $url, $class_id );

		return '' === $url ? '' : esc_url_raw( $url );
	}

	/** The site's default share image, else its logo, else its icon. */
	private function site_image(): string {
		if ( class_exists( 'WPSEO_Options' ) && is_callable( [ 'WPSEO_Options', 'get' ] ) ) {
			$yoast = (string) \WPSEO_Options::get( 'og_default_image', '' );
			if ( '' !== $yoast ) {
				return $yoast;
			}
		}

		if ( function_exists( 'rank_math' ) ) {
			$titles = get_option( 'rank-math-options-titles' );
			if ( is_array( $titles ) && ! empty( $titles['open_graph_image'] ) ) {
				return (string) $titles['open_graph_image'];
			}
		}

		$logo = (int) get_theme_mod( 'custom_logo' );
		if ( $logo > 0 ) {
			$url = (string) wp_get_attachment_image_url( $logo, 'full' );
			if ( '' !== $url ) {
				return $url;
			}
		}

		return (string) get_site_icon_url( 512 );
	}

	private function workload( int $class_id, int $session_count ): string {
		$minutes = (int) get_post_meta( $class_id, 'gg_class_duration_minutes', true );
		if ( $minutes <= 0 || $session_count <= 0 ) {
			return '';
		}

		// ISO-8601 duration for the whole run, which is what a prospective
		// student is actually deciding about.
		return 'PT' . ( $minutes * $session_count ) . 'M';
	}
}
