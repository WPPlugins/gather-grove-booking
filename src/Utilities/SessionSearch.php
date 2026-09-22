<?php
/**
 * Free-text session search — the SQL WHERE fragment behind the Schedule
 * widget's "Search Field" (Discovery arc D1).
 *
 * Returns a self-contained boolean clause that matches a visitor's search
 * term against everything a studio would reasonably expect "search" to find:
 * class name + description, the assigned instructor / location / room name,
 * and the class's Category / Type / Level term names. The fragment depends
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
				. ' WHERE tt.taxonomy IN (' . $tax_in . ') AND t.name LIKE %s'
			. ' ) )';

		return [
			'sql'    => $sql,
			// One bound value per %s, in placeholder order.
			'params' => [ $like, $like, $like, $like, $like, $like ],
		];
	}
}
