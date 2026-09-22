<?php
/**
 * Canonical reader for a service's *display* description.
 *
 * The Service admin meta box's "Description" field saves to the
 * `gg_service_description` post meta (ServiceMetaBox), but the front-end
 * widgets historically rendered `$service->post_content` — so editing the
 * Description in wp-admin never changed the public Sessions page (the
 * chakrabreathing.org bug that motivated this helper, mirroring the
 * ClassPrice single-meta-assumption story).
 *
 * Resolution: prefer the meta when it has any real text; fall back to the
 * post's `post_content` (backward compatible with services authored before
 * the meta existed). Every widget that displays a service description MUST
 * resolve it here rather than reading `post_content` directly. The
 * `gg_service_description` dynamic tag keeps its own equivalent
 * meta-then-content fallback (it strips to plain text + word-truncates).
 *
 * Returns raw (possibly rich) HTML — callers escape per their surface
 * (`wp_kses_post( wpautop() )` for rich blocks, `wp_strip_all_tags()` for
 * card excerpts).
 *
 * @package GatherGrove\Booking\Utilities
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Utilities;

defined( 'ABSPATH' ) || exit;

final class ServiceDescription {

	/**
	 * The description to display for a service: the
	 * `gg_service_description` meta when it carries any real text,
	 * otherwise the post's `post_content`. '' when neither is set.
	 *
	 * @param int           $service_id ggrove_service post id.
	 * @param \WP_Post|null $service    The post object when the caller
	 *                                  already holds it (skips a lookup).
	 */
	public static function resolve( int $service_id, ?\WP_Post $service = null ): string {
		if ( $service_id <= 0 ) {
			return '';
		}

		$meta = (string) get_post_meta( $service_id, 'gg_service_description', true );
		// "Empty" rich-editor values ('<p>&nbsp;</p>' and friends) must not
		// shadow real post_content: strip tags, then entity/unicode nbsp.
		$meta_text = trim( str_replace( [ '&nbsp;', "\xc2\xa0" ], ' ', wp_strip_all_tags( $meta ) ) );
		if ( '' !== $meta_text ) {
			return $meta;
		}

		if ( ! $service instanceof \WP_Post ) {
			$service = get_post( $service_id );
		}

		return $service instanceof \WP_Post ? (string) $service->post_content : '';
	}
}
