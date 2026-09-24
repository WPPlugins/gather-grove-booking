<?php
/**
 * Cache-backed term reads for class posts.
 *
 * `wp_get_post_terms()` is a query every time it is called — it goes through
 * `wp_get_object_terms()`, which never consults the object-term cache. Every
 * list surface that draws a Type / Level / Age badge per row was therefore
 * paying three term queries per row, whatever the page size.
 *
 * `get_the_terms()` reads the object-term cache first, and that cache is
 * filled in ONE query per taxonomy for a whole result set by
 * `RowCachePrimer::prime_class_terms()`. Ordering is identical (both resolve
 * through `wp_get_object_terms()` ordered by name), so the first term — the
 * one the badges show — is the same term either way.
 *
 * @package GatherGrove\Booking\Utilities
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Utilities;

defined( 'ABSPATH' ) || exit;

final class ClassTerms {

	/**
	 * Terms assigned to a post in one taxonomy, or an empty array.
	 *
	 * Normalises the three shapes the WP readers can return (`array`, `false`
	 * for "no terms", `WP_Error` for an unregistered taxonomy) so callers can
	 * test `! empty()` and index `[0]` without a `is_wp_error()` dance.
	 *
	 * @return array<int, object> Term objects (`WP_Term` on a live site).
	 */
	public static function get( int $post_id, string $taxonomy ): array {
		if ( $post_id <= 0 || '' === $taxonomy ) {
			return [];
		}

		if ( function_exists( 'get_the_terms' ) ) {
			$terms = get_the_terms( $post_id, $taxonomy );
		} elseif ( function_exists( 'wp_get_post_terms' ) ) {
			$terms = wp_get_post_terms( $post_id, $taxonomy );
		} else {
			return [];
		}

		if ( ! is_array( $terms ) ) {
			return [];
		}

		return array_values( $terms );
	}

	/**
	 * The first assigned term, or null — the disambiguation every badge and
	 * label reader already used (`$terms[0]`).
	 */
	public static function first( int $post_id, string $taxonomy ): ?object {
		$terms = self::get( $post_id, $taxonomy );

		return isset( $terms[0] ) && is_object( $terms[0] ) ? $terms[0] : null;
	}
}
