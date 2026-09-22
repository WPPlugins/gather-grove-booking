<?php
/**
 * Shared helper for ggrove_location dynamic tags. Centralises the "current post
 * is ggrove_location?" resolution. Used by the granular-address + virtual-studio
 * tags added in the dynamic-tag completeness pass; the original location tags
 * inline the same resolution.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class LocationTagHelper {

	/**
	 * Returns the current ggrove_location post ID, or 0 when the tag is being
	 * rendered outside a location context.
	 */
	public static function resolve_post_id(): int {
		$post_id = (int) get_the_ID();

		if ( $post_id && 'ggrove_location' === get_post_type( $post_id ) ) {
			return $post_id;
		}

		$queried = get_queried_object();
		if ( $queried instanceof \WP_Post && 'ggrove_location' === $queried->post_type ) {
			return (int) $queried->ID;
		}

		return 0;
	}
}
