<?php
/**
 * Free-text CLASS search — the class-side analogue of SessionSearch, behind the
 * Discovery widget's search field (Discovery arc D2).
 *
 * Resolves a visitor's search term to the set of published ggrove_class IDs that
 * match across everything a studio would expect "search" to find: class name,
 * description (gg_class_description meta) + content/excerpt, the assigned
 * instructor's name, and the names of the class's Category / Type / Level terms.
 * Returns a unique int[] the caller feeds to ClassService::query() via its
 * `include_ids` arg (a `post__in` constraint).
 *
 * Publish-only by design — this drives a public browse surface. All methods are
 * static; the class is never instantiated.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Utilities;

use GatherGrove\Booking\PostTypes\ClassPostType;
use GatherGrove\Booking\PostTypes\InstructorPostType;

defined( 'ABSPATH' ) || exit;

final class ClassSearch {

	/** Class taxonomies whose term names a search term also matches against. */
	public const SEARCHABLE_TAXONOMIES = [ 'ggrove_class_category', 'ggrove_class_type', 'ggrove_class_level' ];

	/**
	 * Resolve a free-text term to matching published class IDs.
	 *
	 * @param string $term Raw search term (trimmed here).
	 * @return array<int, int> Unique class IDs; empty when the term is blank or
	 *                         nothing matches. The caller distinguishes "blank
	 *                         term → no search filter" before calling.
	 */
	public static function matching_class_ids( string $term ): array {
		global $wpdb;

		$term = trim( $term );
		if ( '' === $term ) {
			return [];
		}

		$like = '%' . $wpdb->esc_like( $term ) . '%';
		$cpt  = ClassPostType::POST_TYPE;

		// 1. Class title / content / excerpt, plus the gg_class_description meta.
		$by_text = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID
				 FROM {$wpdb->posts} p
				 LEFT JOIN {$wpdb->postmeta} pm_desc
				   ON pm_desc.post_id = p.ID AND pm_desc.meta_key = 'gg_class_description'
				 WHERE p.post_type = %s AND p.post_status = 'publish'
				   AND ( p.post_title LIKE %s OR p.post_content LIKE %s OR p.post_excerpt LIKE %s OR pm_desc.meta_value LIKE %s )",
				$cpt,
				$like,
				$like,
				$like,
				$like
			)
		);

		// 2. Instructor name → classes assigned to a matching instructor.
		$by_instructor = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT pm.post_id
				 FROM {$wpdb->postmeta} pm
				 INNER JOIN {$wpdb->posts} ip
				   ON ip.ID = pm.meta_value AND ip.post_type = %s
				 INNER JOIN {$wpdb->posts} cp
				   ON cp.ID = pm.post_id AND cp.post_type = %s AND cp.post_status = 'publish'
				 WHERE pm.meta_key = 'gg_class_instructor_id' AND ip.post_title LIKE %s",
				InstructorPostType::POST_TYPE,
				$cpt,
				$like
			)
		);

		// 3. Category / Type / Level term names → classes in matching terms,
		// or in any term BELOW a matching hierarchical term (rule 171 —
		// "Yoga" finds a Vinyasa-only class). Descendant ids come from
		// SessionSearch so the schedule and the class grid agree.
		// Taxonomy slugs are a fixed class constant, bound as one
		// comma-separated %s and matched with FIND_IN_SET so the statement
		// stays a single literal (no interpolated placeholder list).
		$by_term = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT tr.object_id
				 FROM {$wpdb->term_relationships} tr
				 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
				 INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
				 INNER JOIN {$wpdb->posts} cp
				   ON cp.ID = tr.object_id AND cp.post_type = %s AND cp.post_status = 'publish'
				 WHERE FIND_IN_SET( tt.taxonomy, %s ) AND ( t.name LIKE %s OR FIND_IN_SET( tt.term_id, %s ) )",
				$cpt,
				implode( ',', self::SEARCHABLE_TAXONOMIES ),
				$like,
				SessionSearch::descendant_term_csv( $term )
			)
		);

		$ids = array_merge(
			array_map( 'intval', (array) $by_text ),
			array_map( 'intval', (array) $by_instructor ),
			array_map( 'intval', (array) $by_term )
		);

		return array_values( array_unique( array_filter( $ids ) ) );
	}
}
