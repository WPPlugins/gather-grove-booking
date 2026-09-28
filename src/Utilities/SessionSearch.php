<?php
/**
 * Free-text session search — the SQL WHERE fragment behind the Schedule
 * widget's "Search Field" (Discovery arc D1).
 *
 * Returns a self-contained boolean clause that matches a visitor's search
 * term against everything a studio would reasonably expect "search" to find:
 * class name + description, the assigned instructor / location / room name,
 * and the class's Category / Type / Level term names — including the name of
 * any ANCESTOR of a hierarchical term, so "Yoga" finds a class filed under
 * Movement › Yoga › Vinyasa (rule 171). The fragment depends
 * ONLY on the `s` (sessions) and `p` (class post) aliases that BOTH schedule
 * query paths already expose — ScheduleFragmentController (card/list) and
 * SessionsCalendarController (calendar) — so the two share one definition and
 * can't drift. Instructor / location / room are matched via id-IN-subquery
 * (not the controllers' display JOINs) precisely so the same clause works in
 * the count query, which carries no such JOINs.
 *
 * All methods are static; the class is never instantiated. When the shared
 * SessionQueryBuilder lands (D2) this absorbs into it.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Utilities;

defined( 'ABSPATH' ) || exit;

final class SessionSearch {

	/**
	 * Class taxonomies whose term names a search term also matches against.
	 * Hardcoded (no user input) so the list is safe to interpolate into SQL.
	 */
	public const SEARCHABLE_TAXONOMIES = [ 'ggrove_class_category', 'ggrove_class_type', 'ggrove_class_level' ];

	/**
	 * Builds the search WHERE fragment + its bound params.
	 *
	 * @param string $term Raw search term (trimmed here).
	 * @return array{sql: string, params: array<int, string>}|null
	 *         Null when the term is blank — caller skips the clause entirely.
	 */
	public static function where_clause( string $term ): ?array {
		global $wpdb;

		$term = trim( $term );
		if ( '' === $term ) {
			return null;
		}

		$like   = '%' . $wpdb->esc_like( $term ) . '%';
		$tax_in = "'" . implode( "','", self::SEARCHABLE_TAXONOMIES ) . "'";

		$sql =
			'( p.post_title LIKE %s'
			. ' OR p.post_content LIKE %s'
			. ' OR s.instructor_id IN ( SELECT ID FROM ' . $wpdb->posts . ' WHERE post_title LIKE %s )'
			. ' OR s.location_id IN ( SELECT ID FROM ' . $wpdb->posts . ' WHERE post_title LIKE %s )'
			. ' OR s.room_id IN ( SELECT ID FROM ' . $wpdb->posts . ' WHERE post_title LIKE %s )'
			. ' OR p.ID IN ('
				. ' SELECT tr.object_id FROM ' . $wpdb->term_relationships . ' tr'
				. ' INNER JOIN ' . $wpdb->term_taxonomy . ' tt ON tr.term_taxonomy_id = tt.term_taxonomy_id'
				. ' INNER JOIN ' . $wpdb->terms . ' t ON tt.term_id = t.term_id'
				. ' WHERE tt.taxonomy IN (' . $tax_in . ') AND ( t.name LIKE %s OR FIND_IN_SET( tt.term_id, %s ) )'
			. ' ) )';

		return [
			'sql'    => $sql,
			// One bound value per %s, in placeholder order.
			'params' => [ $like, $like, $like, $like, $like, $like, self::descendant_term_csv( $term ) ],
		];
	}

	/**
	 * Term ids that sit BELOW a hierarchical searchable term whose name matches
	 * the search — so a class filed only under "Vinyasa" (child of "Yoga")
	 * matches "Yoga". Direct name matches are left to the `t.name LIKE` arm;
	 * only strict descendants are returned. Non-hierarchical taxonomies
	 * (Type / Level as registered) contribute nothing. The walk runs in PHP
	 * via get_term_children() (backed by WP's cached `{$taxonomy}_children`
	 * option) so the SQL stays one literal statement: the ids are bound as a
	 * single comma-separated %s and matched with FIND_IN_SET (against '' it
	 * is 0 — no descendants, no extra matches).
	 *
	 * Every caller mirroring SessionSearch's WHERE (SessionsCalendarController,
	 * ScheduleFragmentController, ClassSearch) binds this same value.
	 *
	 * @param string $term Raw search term (trimmed here).
	 * @return array<int, int> Unique descendant term ids; empty for a blank term.
	 */
	public static function descendant_term_ids( string $term ): array {
		$term = trim( $term );
		if ( '' === $term ) {
			return [];
		}

		$taxonomies = array_values( array_filter( self::SEARCHABLE_TAXONOMIES, 'is_taxonomy_hierarchical' ) );
		if ( empty( $taxonomies ) ) {
			return [];
		}

		// name__like is WP's own `name LIKE '%term%'` — same semantics as the
		// SQL arm, so an ancestor matches exactly when it would have matched
		// directly.
		$matches = get_terms(
			[
				'taxonomy'   => $taxonomies,
				'name__like' => $term,
				'hide_empty' => false,
			]
		);
		if ( is_wp_error( $matches ) || empty( $matches ) ) {
			return [];
		}

		$ids = [];
		foreach ( $matches as $match ) {
			if ( ! is_object( $match ) ) {
				continue;
			}
			$children = get_term_children( (int) $match->term_id, (string) $match->taxonomy );
			if ( is_wp_error( $children ) || empty( $children ) ) {
				continue;
			}
			foreach ( $children as $child_id ) {
				$ids[] = (int) $child_id;
			}
		}

		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * descendant_term_ids() as the comma-separated string bound to the
	 * `FIND_IN_SET( tt.term_id, %s )` arm ('' when there are none).
	 *
	 * @param string $term Raw search term.
	 */
	public static function descendant_term_csv( string $term ): string {
		return implode( ',', self::descendant_term_ids( $term ) );
	}
}
