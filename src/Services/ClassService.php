<?php
/**
 * Class CRUD + query helpers for the ggrove_class CPT.
 *
 * Public service surface for sibling plugins (notably gather-grove-companion)
 * that need to create class drafts or list/filter classes without reaching
 * into wp_insert_post / WP_Query directly. Centralizes meta-key knowledge so
 * the canonical key set lives in one place.
 *
 * Per rule 6 / rule 35 / abilities-via-services: callers MUST go through
 * this service instead of $wpdb->insert against postmeta or hand-rolling
 * wp_insert_post in each ability.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\PostTypes\ClassPostType;
use GatherGrove\Booking\Utilities\ClassPrice;
use GatherGrove\Booking\Utilities\Logger;
use WP_Error;
use WP_Query;

defined( 'ABSPATH' ) || exit;

final class ClassService {

	/**
	 * Maximum number of classes returned by a single query() call.
	 *
	 * Hard cap regardless of caller-supplied limit. Companion + REST callers
	 * should paginate using offset for larger result sets.
	 */
	public const QUERY_MAX_LIMIT = 100;

	/**
	 * Default number of classes returned when no limit is supplied.
	 */
	public const QUERY_DEFAULT_LIMIT = 20;

	/**
	 * Creates a new ggrove_class post in draft status with the supplied meta.
	 *
	 * Required args:
	 *   name             string   Title for the class. Used as post_title.
	 *
	 * Optional args (canonical defaults below; missing keys → meta not written):
	 *   description      string   post_content.
	 *   duration_minutes int      gg_class_duration_minutes (1..600).
	 *   capacity         int      gg_class_capacity (>= 0; 0 = unlimited).
	 *   price_dropin     mixed    Decimal string or numeric; passed through
	 *                             ClassPostType::sanitize_price.
	 *   instructor_id    int      gg_class_instructor_id (validated as a
	 *                             published ggrove_instructor post).
	 *   location_id      int      gg_class_location_id (validated as a
	 *                             published ggrove_location post).
	 *   is_virtual       bool     gg_class_is_virtual.
	 *   mode             string   'dropin' (default) | 'enrollment'.
	 *   class_type_term_id int|int[]  Term IDs to set on ggrove_class_type.
	 *   category_term_id   int|int[]  Term IDs to set on ggrove_class_category.
	 *   level_term_id      int|int[]  Term IDs to set on ggrove_class_level.
	 *
	 * The created class is left at gg_class_status = (unset) so the session
	 * generator does not run against it. Admin must publish + flip status to
	 * 'active' before sessions start being generated. This is intentional —
	 * the headline use case (AI-suggested draft) is admin-reviewed before
	 * going live.
	 *
	 * Fires action `gather_grove_class_draft_created` post-insert with
	 * ( int $class_id, array $sanitized_args ). Post-commit per rule 7.
	 *
	 * @return int|WP_Error Post ID on success, WP_Error on validation or
	 *                      insert failure.
	 */
	public static function create_draft( array $args ): int|WP_Error {
		$name = isset( $args['name'] ) ? sanitize_text_field( (string) $args['name'] ) : '';
		if ( '' === $name ) {
			return new WP_Error(
				'gg_class_invalid_name',
				__( 'A class name is required.', 'gather-grove-booking' ),
				[ 'status' => 400 ]
			);
		}

		$description = isset( $args['description'] )
			? wp_kses_post( (string) $args['description'] )
			: '';

		// Validate optional numeric fields before insert so we don't create a
		// half-populated row when meta validation later fails.
		$duration_minutes = null;
		if ( isset( $args['duration_minutes'] ) ) {
			$duration_minutes = (int) $args['duration_minutes'];
			if ( $duration_minutes < 1 || $duration_minutes > 600 ) {
				return new WP_Error(
					'gg_class_invalid_duration',
					__( 'Duration must be between 1 and 600 minutes.', 'gather-grove-booking' ),
					[ 'status' => 400 ]
				);
			}
		}

		$capacity = null;
		if ( isset( $args['capacity'] ) ) {
			$capacity = (int) $args['capacity'];
			if ( $capacity < 0 ) {
				return new WP_Error(
					'gg_class_invalid_capacity',
					__( 'Capacity cannot be negative.', 'gather-grove-booking' ),
					[ 'status' => 400 ]
				);
			}
		}

		$instructor_id = null;
		if ( ! empty( $args['instructor_id'] ) ) {
			$instructor_id = (int) $args['instructor_id'];
			$instructor    = get_post( $instructor_id );
			if ( ! $instructor || 'ggrove_instructor' !== $instructor->post_type ) {
				return new WP_Error(
					'gg_class_invalid_instructor',
					__( 'Instructor not found.', 'gather-grove-booking' ),
					[ 'status' => 400 ]
				);
			}
		}

		$location_id = null;
		if ( ! empty( $args['location_id'] ) ) {
			$location_id = (int) $args['location_id'];
			$location    = get_post( $location_id );
			if ( ! $location || 'ggrove_location' !== $location->post_type ) {
				return new WP_Error(
					'gg_class_invalid_location',
					__( 'Location not found.', 'gather-grove-booking' ),
					[ 'status' => 400 ]
				);
			}
		}

		$mode = isset( $args['mode'] ) ? (string) $args['mode'] : 'dropin';
		if ( ! in_array( $mode, [ 'dropin', 'enrollment' ], true ) ) {
			return new WP_Error(
				'gg_class_invalid_mode',
				__( 'Mode must be either "dropin" or "enrollment".', 'gather-grove-booking' ),
				[ 'status' => 400 ]
			);
		}

		$post_id = wp_insert_post(
			[
				'post_type'    => ClassPostType::POST_TYPE,
				'post_title'   => $name,
				'post_content' => $description,
				'post_status'  => 'draft',
			],
			true
		);

		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}
		if ( ! $post_id ) {
			return new WP_Error(
				'gg_class_insert_failed',
				__( 'Failed to create class draft.', 'gather-grove-booking' ),
				[ 'status' => 500 ]
			);
		}

		$post_id = (int) $post_id;

		if ( null !== $duration_minutes ) {
			update_post_meta( $post_id, 'gg_class_duration_minutes', $duration_minutes );
		}
		if ( null !== $capacity ) {
			update_post_meta( $post_id, 'gg_class_capacity', $capacity );
		}
		if ( isset( $args['price_dropin'] ) ) {
			$class_post_type = new ClassPostType();
			$price           = $class_post_type->sanitize_price( $args['price_dropin'] );
			update_post_meta( $post_id, 'gg_class_price_dropin', $price );
		}
		if ( null !== $instructor_id ) {
			update_post_meta( $post_id, 'gg_class_instructor_id', $instructor_id );
		}
		if ( null !== $location_id ) {
			update_post_meta( $post_id, 'gg_class_location_id', $location_id );
		}
		if ( isset( $args['is_virtual'] ) ) {
			update_post_meta( $post_id, 'gg_class_is_virtual', rest_sanitize_boolean( $args['is_virtual'] ) );
		}
		update_post_meta( $post_id, 'gg_class_mode', $mode );

		self::set_terms_if_provided( $post_id, $args, 'class_type_term_id', 'ggrove_class_type' );
		self::set_terms_if_provided( $post_id, $args, 'category_term_id', 'ggrove_class_category' );
		self::set_terms_if_provided( $post_id, $args, 'level_term_id', 'ggrove_class_level' );

		Logger::info(
			'Class draft created',
			[
				'class_id'  => $post_id,
				'mode'      => $mode,
				'has_meta'  => [
					'duration'   => null !== $duration_minutes,
					'capacity'   => null !== $capacity,
					'price'      => isset( $args['price_dropin'] ),
					'instructor' => null !== $instructor_id,
					'location'   => null !== $location_id,
				],
			]
		);

		/**
		 * Fires after a class draft is created via ClassService::create_draft.
		 *
		 * @param int   $class_id The new draft's post ID.
		 * @param array $args     The sanitized args that were applied.
		 */
		do_action( 'gather_grove_class_draft_created', $post_id, $args );

		return $post_id;
	}

	/**
	 * Queries ggrove_class posts with filterable criteria.
	 *
	 * Args:
	 *   status         string|string[]  Post status(es) — default ['publish','draft'].
	 *   mode           string           'dropin' | 'enrollment'. Omit for both.
	 *   instructor_id  int              Filter by gg_class_instructor_id meta.
	 *   location_id    int              Filter by gg_class_location_id meta.
	 *   taxonomy       array{taxonomy:string, term_ids:int[]}
	 *                                   Single tax filter (ggrove_class_type / ggrove_class_category / ggrove_class_level).
	 *   taxonomies     array<int, array{taxonomy:string, term_ids:int[]}>
	 *                                   Multiple tax filters, AND-combined (Discovery multi-facet).
	 *   search         string           WP_Query 's' (title/content/excerpt). For
	 *                                   broad name/description/instructor/tag search,
	 *                                   resolve via ClassSearch and pass include_ids.
	 *   include_ids    int[]            Restrict to these class IDs (post__in). An
	 *                                   empty array short-circuits to no results.
	 *   created_after  string           Y-m-d or Y-m-d H:i:s; filters by post_date.
	 *   limit          int              Default 20, capped at 100.
	 *   offset         int              Default 0.
	 *
	 * Returns an array of associative arrays:
	 *   id, name, status, mode, capacity, duration_minutes, instructor_id,
	 *   location_id, price_dropin, sliding_scale (null | array, 1.259.0),
	 *   next_session_at (ISO 8601 UTC | null).
	 *
	 * `next_session_at` is the next scheduled session's start_datetime in
	 * UTC, or null if no future scheduled session exists.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function query( array $args = [] ): array {
		$status = $args['status'] ?? [ 'publish', 'draft' ];
		if ( is_string( $status ) ) {
			$status = [ $status ];
		}
		$status = array_values( array_filter( array_map( 'sanitize_key', (array) $status ) ) );
		if ( empty( $status ) ) {
			$status = [ 'publish', 'draft' ];
		}

		$limit  = isset( $args['limit'] ) ? (int) $args['limit'] : self::QUERY_DEFAULT_LIMIT;
		$limit  = max( 1, min( self::QUERY_MAX_LIMIT, $limit ) );
		$offset = max( 0, (int) ( $args['offset'] ?? 0 ) );

		$query_args = [
			'post_type'      => ClassPostType::POST_TYPE,
			'post_status'    => $status,
			'posts_per_page' => $limit,
			'offset'         => $offset,
			'orderby'        => 'title',
			'order'          => 'ASC',
			'no_found_rows'  => true,
			'fields'         => 'ids',
		];

		$meta_query = [];
		if ( ! empty( $args['mode'] ) ) {
			$mode = sanitize_key( (string) $args['mode'] );
			if ( in_array( $mode, [ 'dropin', 'enrollment' ], true ) ) {
				// dropin includes posts where the meta is unset (default).
				if ( 'dropin' === $mode ) {
					$meta_query[] = [
						'relation' => 'OR',
						[ 'key' => 'gg_class_mode', 'compare' => 'NOT EXISTS' ],
						[ 'key' => 'gg_class_mode', 'value' => 'dropin', 'compare' => '=' ],
					];
				} else {
					$meta_query[] = [
						'key'     => 'gg_class_mode',
						'value'   => 'enrollment',
						'compare' => '=',
					];
				}
			}
		}
		if ( ! empty( $args['instructor_id'] ) ) {
			$meta_query[] = [
				'key'     => 'gg_class_instructor_id',
				'value'   => (int) $args['instructor_id'],
				'compare' => '=',
				'type'    => 'NUMERIC',
			];
		}
		if ( ! empty( $args['location_id'] ) ) {
			$meta_query[] = [
				'key'     => 'gg_class_location_id',
				'value'   => (int) $args['location_id'],
				'compare' => '=',
				'type'    => 'NUMERIC',
			];
		}
		if ( ! empty( $meta_query ) ) {
			$query_args['meta_query'] = $meta_query;
		}

		// Taxonomy constraints. Accepts the singular `taxonomy` ({taxonomy,
		// term_ids}) for back-compat AND a `taxonomies` array of the same shape
		// for filtering by Category AND Type AND Level at once (the Discovery
		// widget's multi-facet case). Multiple constraints are AND-combined.
		$tax_clauses = [];
		$tax_inputs  = [];
		if ( ! empty( $args['taxonomy'] ) && is_array( $args['taxonomy'] ) ) {
			$tax_inputs[] = $args['taxonomy'];
		}
		if ( ! empty( $args['taxonomies'] ) && is_array( $args['taxonomies'] ) ) {
			foreach ( $args['taxonomies'] as $tax_input ) {
				if ( is_array( $tax_input ) ) {
					$tax_inputs[] = $tax_input;
				}
			}
		}
		$allowed_tax = [ 'ggrove_class_type', 'ggrove_class_category', 'ggrove_class_level' ];
		foreach ( $tax_inputs as $tax ) {
			if ( empty( $tax['taxonomy'] ) || empty( $tax['term_ids'] ) ) {
				continue;
			}
			$taxonomy = sanitize_key( (string) $tax['taxonomy'] );
			if ( ! in_array( $taxonomy, $allowed_tax, true ) ) {
				continue;
			}
			$term_ids = array_values( array_filter( array_map( 'absint', (array) $tax['term_ids'] ) ) );
			if ( empty( $term_ids ) ) {
				continue;
			}
			$tax_clauses[] = [
				'taxonomy' => $taxonomy,
				'field'    => 'term_id',
				'terms'    => $term_ids,
			];
		}
		if ( ! empty( $tax_clauses ) ) {
			if ( count( $tax_clauses ) > 1 ) {
				$tax_clauses['relation'] = 'AND';
			}
			$query_args['tax_query'] = $tax_clauses;
		}

		if ( ! empty( $args['search'] ) ) {
			$query_args['s'] = sanitize_text_field( (string) $args['search'] );
		}

		// Restrict to an explicit ID set (e.g. the Discovery widget's broad
		// search pre-resolved via ClassSearch). When the key is present but the
		// set is empty, short-circuit: WP_Query treats an empty post__in as
		// "no constraint" and would return everything, so return no results.
		if ( array_key_exists( 'include_ids', $args ) ) {
			$include_ids = array_values( array_filter( array_map( 'absint', (array) $args['include_ids'] ) ) );
			if ( empty( $include_ids ) ) {
				return [];
			}
			$query_args['post__in'] = $include_ids;
		}

		if ( ! empty( $args['created_after'] ) ) {
			$created_after = sanitize_text_field( (string) $args['created_after'] );
			$query_args['date_query'] = [
				[
					'after'     => $created_after,
					'column'    => 'post_date',
					'inclusive' => true,
				],
			];
		}

		$wp_query = new WP_Query( $query_args );
		$ids      = array_map( 'intval', $wp_query->posts );

		$results = [];
		foreach ( $ids as $class_id ) {
			$results[] = self::summarize( $class_id );
		}

		return $results;
	}

	/**
	 * Returns the next scheduled session for a class, or null when none exists.
	 *
	 * Returns ['id' => int, 'start_datetime' => string (UTC mysql format)].
	 *
	 * Reads gg_sessions directly — this is Booking's own table, so the
	 * abilities-via-services rule (which applies to consumer plugins) does
	 * not gate us. Callers from outside Booking should route through this
	 * helper rather than running the same SELECT themselves.
	 *
	 * @return array{id:int, start_datetime:string}|null
	 */
	public static function get_next_session( int $class_id ): ?array {
		if ( $class_id <= 0 ) {
			return null;
		}

		global $wpdb;

		$table = DbTables::sessions();
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, start_datetime
				 FROM %i
				 WHERE class_id = %d
				   AND status = 'scheduled'
				   AND start_datetime > UTC_TIMESTAMP()
				 ORDER BY start_datetime ASC
				 LIMIT 1",
				$table,
				$class_id
			),
			ARRAY_A
		);

		if ( ! is_array( $row ) || empty( $row['id'] ) ) {
			return null;
		}

		return [
			'id'             => (int) $row['id'],
			'start_datetime' => (string) $row['start_datetime'],
		];
	}

	// ---------------------------------------------------------------------------
	// Private helpers
	// ---------------------------------------------------------------------------

	/**
	 * Applies wp_set_post_terms when the args carry a valid term_id reference.
	 *
	 * @param int    $post_id  Class post ID.
	 * @param array  $args     create_draft args.
	 * @param string $arg_key  Key inside $args to read.
	 * @param string $taxonomy Taxonomy slug to set the terms on.
	 */
	private static function set_terms_if_provided( int $post_id, array $args, string $arg_key, string $taxonomy ): void {
		if ( empty( $args[ $arg_key ] ) ) {
			return;
		}
		$term_ids = array_values( array_filter( array_map( 'absint', (array) $args[ $arg_key ] ) ) );
		if ( empty( $term_ids ) ) {
			return;
		}
		wp_set_post_terms( $post_id, $term_ids, $taxonomy, false );
	}

	/**
	 * Returns the canonical summary row for a single class.
	 *
	 * Shape matches what query() returns for each result. Centralizing the
	 * read here means callers that already have a class ID can call
	 * summarize() directly without a roundtrip through query().
	 *
	 * @return array<string, mixed>
	 */
	public static function summarize( int $class_id ): array {
		$post = get_post( $class_id );
		if ( ! $post || ClassPostType::POST_TYPE !== $post->post_type ) {
			return [];
		}

		$next = self::get_next_session( $class_id );

		return [
			'id'               => $class_id,
			'name'             => (string) $post->post_title,
			'status'           => (string) $post->post_status,
			'mode'             => (string) ( get_post_meta( $class_id, 'gg_class_mode', true ) ?: 'dropin' ),
			'capacity'         => (int) get_post_meta( $class_id, 'gg_class_capacity', true ),
			'duration_minutes' => (int) get_post_meta( $class_id, 'gg_class_duration_minutes', true ),
			'instructor_id'    => (int) get_post_meta( $class_id, 'gg_class_instructor_id', true ) ?: null,
			'location_id'      => (int) get_post_meta( $class_id, 'gg_class_location_id', true ) ?: null,
			'price_dropin'     => (string) get_post_meta( $class_id, 'gg_class_price_dropin', true ),
			// Sliding scale (rule 135, 1.259.0): null on a fixed price, else
			// {min, max, floor, allows_free, suggested, band, note} — see
			// ClassPrice::sliding().
			'sliding_scale'    => ClassPrice::sliding( $class_id ),
			'next_session_at'  => $next['start_datetime'] ?? null,
		];
	}
}
