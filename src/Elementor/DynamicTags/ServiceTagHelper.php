<?php
/**
 * Shared helpers for ggrove_service dynamic tags. Centralises the
 * "current post is ggrove_service?" resolution so each tag file stays
 * trivially small. See Appointments arc Rule 127 + Stage 3.E.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

use GatherGrove\Booking\Services\AvailabilityService;

defined( 'ABSPATH' ) || exit;

final class ServiceTagHelper {

	/**
	 * Returns the current ggrove_service post ID, or 0 when the tag is being
	 * rendered outside a service context (e.g. on a class single page).
	 */
	public static function resolve_post_id(): int {
		$post_id = (int) get_the_ID();

		if ( $post_id && 'ggrove_service' === get_post_type( $post_id ) ) {
			return $post_id;
		}

		$queried = get_queried_object();
		if ( $queried instanceof \WP_Post && 'ggrove_service' === $queried->post_type ) {
			return (int) $queried->ID;
		}

		return 0;
	}

	/**
	 * Resolves the UTC start datetime of the next bookable appointment slot
	 * for a service, looking ahead `$horizon_days`. Returns null when the
	 * service has no availability rows or every upcoming slot is full.
	 *
	 * Computed on demand from gg_availability (no stored "next slot"), then
	 * filtered against existing service-bound sessions so a fully-booked slot
	 * is skipped. Powers the Service: Next Available Slot tag family — the
	 * appointment analog of Class: Next Session.
	 */
	public static function next_available_slot_utc( int $service_id, int $horizon_days = 90 ): ?string {
		if ( $service_id <= 0 ) {
			return null;
		}

		$now = gmdate( 'Y-m-d H:i:s' );
		$end = gmdate( 'Y-m-d H:i:s', time() + ( $horizon_days * DAY_IN_SECONDS ) );

		$slots = AvailabilityService::generate_slots( $service_id, $now, $end );
		if ( empty( $slots ) ) {
			return null;
		}

		$slots = AvailabilityService::filter_against_sessions( $slots, $service_id );

		foreach ( $slots as $slot ) {
			if ( (int) ( $slot['capacity'] ?? 0 ) > 0 && (string) $slot['start_utc'] > $now ) {
				return (string) $slot['start_utc'];
			}
		}

		return null;
	}
}
