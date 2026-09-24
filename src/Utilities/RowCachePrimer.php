<?php
/**
 * Warms WordPress's post / meta / term caches for a whole result set at once.
 *
 * The schedule surfaces read session rows straight from `$wpdb` and then, per
 * row, call `get_permalink()` on the class / instructor / location / room,
 * `wp_get_attachment_image()` on the class image and instructor photo, and
 * read three taxonomies for the badges. None of those raw rows ever reach the
 * post cache, so each of those calls was its own query — 20 rows cost roughly
 * 60 term + 20 post + 15 attachment queries on every page view.
 *
 * Priming turns that into a fixed handful of statements per result set
 * regardless of page size: one `_prime_post_caches()` for every post the rows
 * reference, one `update_object_term_cache()` for the class taxonomies, and one
 * more post prime for the attachments the class meta now points at. Every
 * downstream call then hits the cache.
 *
 * Every WP call is `function_exists()`-guarded so the helper is a silent no-op
 * under the unit harness and in any context where the post cache API is not
 * loaded — the callers still render correctly, just without the warm cache.
 *
 * @package GatherGrove\Booking\Utilities
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Utilities;

defined( 'ABSPATH' ) || exit;

final class RowCachePrimer {

	/** The post type whose taxonomies the badge readers consult. */
	public const CLASS_POST_TYPE = 'ggrove_class';

	/** Row columns that hold a post id worth priming. */
	private const POST_ID_COLUMNS = [
		'class_id',
		'instructor_id',
		'sub_instructor_id',
		'location_id',
		'room_id',
		'service_id',
	];

	/** Row columns that hold an attachment id the renderers draw. */
	private const ATTACHMENT_COLUMNS = [ 'instructor_photo_id' ];

	/**
	 * Prime everything a list of session rows will touch while rendering.
	 *
	 * @param array<int, object|array<string, mixed>> $rows Session rows as read
	 *        from `gg_sessions` joined to posts; only the id columns are read.
	 */
	public static function prime_session_rows( array $rows ): void {
		if ( [] === $rows ) {
			return;
		}

		$post_ids       = [];
		$class_ids      = [];
		$attachment_ids = [];

		foreach ( $rows as $row ) {
			$row = is_object( $row ) ? get_object_vars( $row ) : (array) $row;

			foreach ( self::POST_ID_COLUMNS as $column ) {
				$id = (int) ( $row[ $column ] ?? 0 );
				if ( $id > 0 ) {
					$post_ids[ $id ] = $id;
				}
			}

			$class_id = (int) ( $row['class_id'] ?? 0 );
			if ( $class_id > 0 ) {
				$class_ids[ $class_id ] = $class_id;
			}

			foreach ( self::ATTACHMENT_COLUMNS as $column ) {
				$id = (int) ( $row[ $column ] ?? 0 );
				if ( $id > 0 ) {
					$attachment_ids[ $id ] = $id;
				}
			}
		}

		self::prime_posts( array_values( $post_ids ) );
		self::prime_class_terms( array_values( $class_ids ) );

		// The class images are only discoverable once the class meta is warm:
		// the featured image lives in `_thumbnail_id`, the flyer in
		// `gg_class_flyer_id`. Both reads are cache hits after prime_posts().
		foreach ( $class_ids as $class_id ) {
			foreach ( self::class_image_ids( $class_id ) as $id ) {
				$attachment_ids[ $id ] = $id;
			}
		}

		self::prime_posts( array_values( $attachment_ids ) );
	}

	/**
	 * One round-trip for every post (and its meta) that is not already cached.
	 *
	 * @param array<int, int> $ids Post ids; duplicates and non-positive values
	 *        are dropped.
	 */
	public static function prime_posts( array $ids ): void {
		$ids = self::clean_ids( $ids );
		if ( [] === $ids ) {
			return;
		}

		if ( function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $ids, false, true );
		}

		// _prime_post_caches() only fetches posts missing from the cache, so a
		// post that was cached earlier without its meta would stay meta-cold.
		// update_meta_cache() is itself a no-op for ids already warm.
		if ( function_exists( 'update_meta_cache' ) ) {
			update_meta_cache( 'post', $ids );
		}
	}

	/**
	 * One query per taxonomy for every class's terms, so `get_the_terms()`
	 * (via {@see ClassTerms}) is a cache hit for each row.
	 *
	 * @param array<int, int> $class_ids
	 */
	public static function prime_class_terms( array $class_ids ): void {
		$class_ids = self::clean_ids( $class_ids );
		if ( [] === $class_ids ) {
			return;
		}

		if ( function_exists( 'update_object_term_cache' ) ) {
			update_object_term_cache( $class_ids, self::CLASS_POST_TYPE );
		}
	}

	/**
	 * Featured + flyer attachment ids a class card can draw.
	 *
	 * @return array<int, int>
	 */
	private static function class_image_ids( int $class_id ): array {
		$ids = [];

		if ( function_exists( 'get_post_thumbnail_id' ) ) {
			$ids[] = (int) get_post_thumbnail_id( $class_id );
		} elseif ( function_exists( 'get_post_meta' ) ) {
			$ids[] = (int) get_post_meta( $class_id, '_thumbnail_id', true );
		}

		if ( function_exists( 'get_post_meta' ) ) {
			$ids[] = (int) get_post_meta( $class_id, 'gg_class_flyer_id', true );
		}

		return self::clean_ids( $ids );
	}

	/**
	 * @param array<int, mixed> $ids
	 * @return array<int, int> Unique positive ints, list-shaped.
	 */
	private static function clean_ids( array $ids ): array {
		$clean = [];
		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( $id > 0 ) {
				$clean[ $id ] = $id;
			}
		}

		return array_values( $clean );
	}
}
