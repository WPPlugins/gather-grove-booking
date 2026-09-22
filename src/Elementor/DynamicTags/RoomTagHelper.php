<?php
/**
 * Shared helper for ggrove_room dynamic tags. Centralises the "current post is
 * ggrove_room?" resolution so each tag file stays trivially small. Mirrors
 * ServiceTagHelper (rule 127) for the Rooms CPT (rule 122).
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class RoomTagHelper {

	/**
	 * Returns the current ggrove_room post ID, or 0 when the tag is being
	 * rendered outside a room context.
	 */
	public static function resolve_post_id(): int {
		$post_id = (int) get_the_ID();

		if ( $post_id && 'ggrove_room' === get_post_type( $post_id ) ) {
			return $post_id;
		}

		$queried = get_queried_object();
		if ( $queried instanceof \WP_Post && 'ggrove_room' === $queried->post_type ) {
			return (int) $queried->ID;
		}

		return 0;
	}

	/**
	 * Resolves the parent ggrove_location post ID for the current room, or 0
	 * when unset / the location no longer exists.
	 */
	public static function resolve_location_id( int $room_id ): int {
		if ( $room_id <= 0 ) {
			return 0;
		}

		$location_id = (int) get_post_meta( $room_id, 'gg_room_location_id', true );
		if ( $location_id <= 0 || 'ggrove_location' !== get_post_type( $location_id ) ) {
			return 0;
		}

		return $location_id;
	}
}
