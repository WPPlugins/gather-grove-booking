<?php
/**
 * SessionQuery — the shared WHERE/filter composer for public session queries
 * (Discovery arc, D2 prep).
 *
 * Four surfaces hand-rolled the same session-filtering SQL and had already
 * drifted (inconsistent status sets, date boundaries, and a missing
 * private-class exclusion on the Schedule widget): ScheduleWidget::get_sessions,
 * SessionsListWidget::get_sessions, ScheduleFragmentController, and
 * SessionsCalendarController. This builder owns the genuinely-shared, drift-
 * prone half — status set, date window, the six entity/taxonomy filters,
 * explicit class-id lists, free-text search (via SessionSearch), and the
 * private-listing exclusion — and emits an 'AND'-joined WHERE fragment plus its
 * positional params.
 *
 * It deliberately does NOT own the SELECT projection, display JOINs, ORDER, or
 * LIMIT — those legitimately differ per caller (course fields, uuid, pagination,
 * ScheduleWidget's course-collapse clause). Callers keep those and splice in
 * compile()['where_sql'] + ['params']. When exclude_private() is set the caller
 * MUST join postmeta as `pm_private` (use self::private_join()); every public
 * surface should set it.
 *
 * Clauses are emitted in a fixed canonical order regardless of setter call
 * order, so where_sql and params always stay aligned. The class executes no DB
 * itself (pure SQL composition, like SessionSearch); a fetch()/count() helper
 * can land later once the SELECT projection is unified.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Utilities;

defined( 'ABSPATH' ) || exit;

final class SessionQuery {

	/** @var array<int, string> */
	private array $statuses = [ 'scheduled' ];

	private string $start_utc = '';
	private string $end_utc   = '';
	private bool $start_inclusive = true;

	private int $instructor_id = 0;
	private int $location_id   = 0;
	private int $room_id       = 0;
	private int $category_id   = 0;
	private int $type_id       = 0;
	private int $level_id      = 0;

	/** @var array<int, int>|null Null = no class-id filter; [] = match none. */
	private ?array $class_ids = null;

	private string $search          = '';
	private bool   $exclude_private = false;

	// -------------------------------------------------------------------------
	// Setters (chainable)
	// -------------------------------------------------------------------------

	/**
	 * Replace the status set. Pass the exact statuses to include
	 * (e.g. ['scheduled'] or ['scheduled','cancelled'] or ['scheduled','postponed']).
	 *
	 * @param array<int, string> $statuses
	 */
	public function statuses( array $statuses ): self {
		$this->statuses = array_values( array_unique( array_filter( $statuses, 'is_string' ) ) );
		return $this;
	}

	/** Convenience: add 'cancelled' to whatever status set is configured. */
	public function include_cancelled(): self {
		if ( ! in_array( 'cancelled', $this->statuses, true ) ) {
			$this->statuses[] = 'cancelled';
		}
		return $this;
	}

	/**
	 * Constrain to a UTC start-datetime window. The lower bound is inclusive
	 * (>=) by default; pass $inclusive=false for an exclusive (>) lower bound
	 * (the SessionsList convention). The upper bound is always inclusive (<=).
	 * Pass '' for either bound to leave it unconstrained.
	 */
	public function starts_between( string $start_utc, string $end_utc, bool $inclusive = true ): self {
		$this->start_utc       = $start_utc;
		$this->end_utc         = $end_utc;
		$this->start_inclusive = $inclusive;
		return $this;
	}

	public function instructor( int $id ): self {
		$this->instructor_id = max( 0, $id );
		return $this;
	}

	public function location( int $id ): self {
		$this->location_id = max( 0, $id );
		return $this;
	}

	public function room( int $id ): self {
		$this->room_id = max( 0, $id );
		return $this;
	}

	public function category( int $term_id ): self {
		$this->category_id = max( 0, $term_id );
		return $this;
	}

	public function type( int $term_id ): self {
		$this->type_id = max( 0, $term_id );
		return $this;
	}

	public function level( int $term_id ): self {
		$this->level_id = max( 0, $term_id );
		return $this;
	}

	/**
	 * Constrain to an explicit list of class IDs (SessionsList's resolved-list
	 * path). An empty array means "match no sessions" (1 = 0).
	 *
	 * @param array<int, int|string> $ids
	 */
	public function class_ids( array $ids ): self {
		$this->class_ids = array_map( 'intval', array_values( $ids ) );
		return $this;
	}

	public function search( string $term ): self {
		$this->search = trim( $term );
		return $this;
	}

	public function exclude_private( bool $on = true ): self {
		$this->exclude_private = $on;
		return $this;
	}

	// -------------------------------------------------------------------------
	// Output
	// -------------------------------------------------------------------------

	/**
	 * The pm_private LEFT JOIN every caller using exclude_private() must include
	 * in its FROM. `p` is the published class-posts alias both query paths share.
	 */
	public static function private_join(): string {
		global $wpdb;
		return "LEFT JOIN {$wpdb->postmeta} pm_private "
			. "ON p.ID = pm_private.post_id AND pm_private.meta_key = 'gg_class_is_private'";
	}

	/**
	 * Compile to a ready-to-splice WHERE fragment + positional params.
	 *
	 * @return array{where_sql: string, params: array<int, scalar>}
	 *         where_sql has no leading WHERE and is '1 = 1' when nothing is set.
	 */
	public function compile(): array {
		global $wpdb;

		$where  = [];
		$params = [];

		// Status.
		$statuses = $this->statuses;
		if ( 1 === count( $statuses ) ) {
			$where[]  = 's.status = %s';
			$params[] = $statuses[0];
		} elseif ( count( $statuses ) > 1 ) {
			$placeholders = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
			$where[]      = "s.status IN ({$placeholders})";
			foreach ( $statuses as $st ) {
				$params[] = $st;
			}
		}

		// Date window.
		if ( '' !== $this->start_utc ) {
			$op       = $this->start_inclusive ? '>=' : '>';
			$where[]  = "s.start_datetime {$op} %s";
			$params[] = $this->start_utc;
		}
		if ( '' !== $this->end_utc ) {
			$where[]  = 's.start_datetime <= %s';
			$params[] = $this->end_utc;
		}

		// Entity filters.
		if ( $this->instructor_id > 0 ) {
			$where[]  = 's.instructor_id = %d';
			$params[] = $this->instructor_id;
		}
		if ( $this->location_id > 0 ) {
			$where[]  = 's.location_id = %d';
			$params[] = $this->location_id;
		}
		if ( $this->room_id > 0 ) {
			$where[]  = 's.room_id = %d';
			$params[] = $this->room_id;
		}

		// Taxonomy filters — all three resolve through get_objects_in_term()
		// (the WP-correct term→object lookup the calendar + the type/level paths
		// already used; unifies the Schedule/fragment category path off its
		// term_relationships subquery, which assumed term_id == term_taxonomy_id).
		$this->append_taxonomy( $where, $params, 'ggrove_class_category', $this->category_id );
		$this->append_taxonomy( $where, $params, 'ggrove_class_type', $this->type_id );
		$this->append_taxonomy( $where, $params, 'ggrove_class_level', $this->level_id );

		// Explicit class-id list.
		if ( null !== $this->class_ids ) {
			if ( empty( $this->class_ids ) ) {
				$where[] = '1 = 0';
			} else {
				$placeholders = implode( ',', array_fill( 0, count( $this->class_ids ), '%d' ) );
				$where[]      = "s.class_id IN ({$placeholders})";
				foreach ( $this->class_ids as $id ) {
					$params[] = (int) $id;
				}
			}
		}

		// Free-text search.
		if ( '' !== $this->search ) {
			$clause = SessionSearch::where_clause( $this->search );
			if ( null !== $clause ) {
				$where[] = $clause['sql'];
				$params  = array_merge( $params, $clause['params'] );
			}
		}

		// Private-listing exclusion (always last, matching prior ordering).
		if ( $this->exclude_private ) {
			$where[] = "( pm_private.meta_value IS NULL OR pm_private.meta_value != '1' )";
		}

		return [
			'where_sql' => empty( $where ) ? '1 = 1' : implode( ' AND ', $where ),
			'params'    => $params,
		];
	}

	/** Convenience wrapper around compile(). */
	public function where_sql(): string {
		return $this->compile()['where_sql'];
	}

	/**
	 * Convenience wrapper around compile().
	 *
	 * @return array<int, scalar>
	 */
	public function params(): array {
		return $this->compile()['params'];
	}

	/**
	 * Appends a taxonomy-term filter as `s.class_id IN (...)`, or `1 = 0` when
	 * the term has no classes. No-op when $term_id <= 0.
	 *
	 * @param array<int, string> $where
	 * @param array<int, scalar> $params
	 */
	private function append_taxonomy( array &$where, array &$params, string $taxonomy, int $term_id ): void {
		if ( $term_id <= 0 ) {
			return;
		}
		$class_ids = self::class_ids_for_term( $term_id, $taxonomy );
		if ( ! empty( $class_ids ) ) {
			// %d holes, values on the params array — same shape as the explicit
			// class-id branch above, so every IN clause in this file is uniform.
			$placeholders = implode( ',', array_fill( 0, count( $class_ids ), '%d' ) );
			$where[]      = "s.class_id IN ({$placeholders})";
			foreach ( $class_ids as $id ) {
				$params[] = (int) $id;
			}
		} else {
			$where[] = '1 = 0';
		}
	}

	/**
	 * Resolves a taxonomy term to the class IDs tagged with it, cascading to
	 * descendant terms for hierarchical taxonomies. Selecting a parent
	 * category/level therefore includes its children — matching WP_Query's
	 * `include_children` default and the targeting-cascade behaviour elsewhere
	 * in the plugin. Flat taxonomies (e.g. ggrove_class_type) are unaffected.
	 *
	 * Shared by the schedule/calendar query path and the Sessions List /
	 * Package Shop widgets so every term filter cascades consistently.
	 *
	 * @return int[] Absolute class IDs, de-duplicated (may be empty).
	 */
	public static function class_ids_for_term( int $term_id, string $taxonomy ): array {
		if ( $term_id <= 0 ) {
			return [];
		}

		$term_ids = [ $term_id ];
		if ( is_taxonomy_hierarchical( $taxonomy ) ) {
			$children = get_term_children( $term_id, $taxonomy );
			if ( ! is_wp_error( $children ) && ! empty( $children ) ) {
				$term_ids = array_merge( $term_ids, array_map( 'absint', $children ) );
			}
		}

		$object_ids = get_objects_in_term( $term_ids, $taxonomy );
		if ( is_wp_error( $object_ids ) || empty( $object_ids ) ) {
			return [];
		}

		return array_values( array_unique( array_map( 'absint', $object_ids ) ) );
	}
}
