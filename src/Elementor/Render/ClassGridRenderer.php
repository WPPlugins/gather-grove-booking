<?php
/**
 * Shared renderer for the Discovery class grid (Discovery arc D2).
 *
 * Produces the `.gg-booking-discovery-results` markup — the filtered grid of
 * class cards + pagination + empty state — from a normalized args array. Both
 * the DiscoveryWidget's server-side first paint AND the ClassBrowseFragment
 * REST endpoint call this, so the initial render and every live-filter refresh
 * are byte-identical (the same pattern ScheduleWidget shares with its fragment
 * controller).
 *
 * Composes the Step-1 data layer (ClassService::query for taxonomy facets +
 * ClassSearch for broad free-text search) and renders each card through
 * ClassCardRenderer. All methods static; never instantiated.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\Render;

use GatherGrove\Booking\Services\ClassService;
use GatherGrove\Booking\Utilities\ClassSearch;

defined( 'ABSPATH' ) || exit;

final class ClassGridRenderer {

	/**
	 * @param array{
	 *   widget_id:string, category_id:int, type_id:int, level_id:int,
	 *   search:string, page:int, per_page:int, card_settings:array<string,mixed>,
	 *   booking_url:string, modal_attr:string, no_classes_text:string
	 * } $args
	 */
	public static function render( array $args ): string {
		$widget_id   = (string) ( $args['widget_id'] ?? '' );
		// Each facet accepts one OR several term IDs (CSV string or array) —
		// multiple terms within a taxonomy are an OR (IN query); across
		// taxonomies they AND. `*_id` (singular int) is still accepted for
		// back-compat with any earlier caller.
		$category_ids = self::parse_term_ids( $args['category_ids'] ?? ( $args['category_id'] ?? '' ) );
		$type_ids     = self::parse_term_ids( $args['type_ids'] ?? ( $args['type_id'] ?? '' ) );
		$level_ids    = self::parse_term_ids( $args['level_ids'] ?? ( $args['level_id'] ?? '' ) );
		$search       = trim( (string) ( $args['search'] ?? '' ) );
		$page         = max( 1, (int) ( $args['page'] ?? 1 ) );
		$per_page     = max( 1, min( 48, (int) ( $args['per_page'] ?? 9 ) ) );

		$card_settings = is_array( $args['card_settings'] ?? null ) ? $args['card_settings'] : [];
		$booking_url   = (string) ( $args['booking_url'] ?? '' );
		$modal_attr    = (string) ( $args['modal_attr'] ?? '' );

		$taxonomies = [];
		if ( ! empty( $category_ids ) ) {
			$taxonomies[] = [ 'taxonomy' => 'ggrove_class_category', 'term_ids' => $category_ids ];
		}
		if ( ! empty( $type_ids ) ) {
			$taxonomies[] = [ 'taxonomy' => 'ggrove_class_type', 'term_ids' => $type_ids ];
		}
		if ( ! empty( $level_ids ) ) {
			$taxonomies[] = [ 'taxonomy' => 'ggrove_class_level', 'term_ids' => $level_ids ];
		}

		$query_args = [
			'status'     => 'publish',
			'taxonomies' => $taxonomies,
			// One extra row to detect a next page without a COUNT query.
			'limit'      => $per_page + 1,
			'offset'     => ( $page - 1 ) * $per_page,
		];

		$no_search_match = false;
		if ( '' !== $search ) {
			$match_ids = ClassSearch::matching_class_ids( $search );
			if ( empty( $match_ids ) ) {
				$no_search_match = true;
			} else {
				$query_args['include_ids'] = $match_ids;
			}
		}

		$rows     = $no_search_match ? [] : ClassService::query( $query_args );
		$has_more = count( $rows ) > $per_page;
		if ( $has_more ) {
			$rows = array_slice( $rows, 0, $per_page );
		}

		$results_id = 'gg-booking-discovery-' . sanitize_html_class( $widget_id ) . '-results';

		// One straight-line open/close. The card renderer runs widget template
		// code, so the catch discards the buffer before rethrowing — a throwing
		// card cannot leave it open to corrupt whatever renders next.
		ob_start();
		try {
			echo '<div class="gg-booking-discovery-results" id="' . esc_attr( $results_id ) . '" data-gg-booking-loading="false">';

			if ( empty( $rows ) ) {
				$no_text = (string) ( $args['no_classes_text'] ?? '' );
				echo '<p class="gg-booking-discovery__empty">' . esc_html( '' !== $no_text ? $no_text : __( 'No classes match your filters.', 'gather-grove-booking' ) ) . '</p>';
			} else {
				echo '<div class="gg-booking-discovery-grid">';
				foreach ( $rows as $row ) {
					$class_id = (int) ( $row['id'] ?? 0 );
					if ( $class_id > 0 ) {
						ClassCardRenderer::render( $class_id, $card_settings, $booking_url, $modal_attr );
					}
				}
				echo '</div>';

				self::render_pagination( $page, $has_more );
			}

			echo '</div>'; // .gg-booking-discovery-results
		} catch ( \Throwable $e ) {
			ob_end_clean();
			throw $e;
		}
		$html = (string) ob_get_clean();

		return $html;
	}

	/**
	 * Normalizes a facet value — a CSV string ("5,8"), a single int/string, or
	 * an array — into a unique list of positive term IDs. Shared by the widget
	 * (server paint) and the REST controller so multi-term parsing lives once.
	 *
	 * @param mixed $raw
	 * @return array<int, int>
	 */
	public static function parse_term_ids( $raw ): array {
		if ( is_array( $raw ) ) {
			$parts = $raw;
		} else {
			$parts = explode( ',', (string) $raw );
		}
		$ids = array_filter( array_map( 'absint', $parts ) );
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Prev / Next pagination — no total-count query (browse UX). "Next" shows
	 * when an extra row was fetched, "Previous" past page 1. Links carry
	 * gg_page; the Discovery JS intercepts them like the filter controls.
	 */
	private static function render_pagination( int $page, bool $has_more ): void {
		if ( $page <= 1 && ! $has_more ) {
			return;
		}

		echo '<nav class="gg-booking-discovery__pagination" aria-label="' . esc_attr__( 'Class browse pagination', 'gather-grove-booking' ) . '">';

		if ( $page > 1 ) {
			printf(
				'<a class="gg-booking-discovery__page-link gg-booking-discovery__page-link--prev" href="%s">%s</a>',
				esc_url( add_query_arg( 'gg_page', $page - 1 ) ),
				esc_html__( 'Previous', 'gather-grove-booking' )
			);
		}

		if ( $has_more ) {
			printf(
				'<a class="gg-booking-discovery__page-link gg-booking-discovery__page-link--next" href="%s">%s</a>',
				esc_url( add_query_arg( 'gg_page', $page + 1 ) ),
				esc_html__( 'Next', 'gather-grove-booking' )
			);
		}

		echo '</nav>';
	}
}
