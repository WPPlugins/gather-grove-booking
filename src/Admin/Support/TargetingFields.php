<?php
/**
 * Shared "Applies to" / "Except" class-targeting field renderer.
 *
 * One source of truth for the include/exclude targeting UI used by the
 * Package/Membership metabox and the Promo Codes admin page (previously each
 * carried its own divergent copy). Renders a collapsible <details> group
 * containing one nested (parent → child) checklist per taxonomy plus the
 * specific-classes multiselect.
 *
 * Field names are `{$field_prefix}_{$suffix}[]` (e.g. gg_package_include_category_ids[]),
 * matching what each caller's save() already reads — this is a presentation-only
 * extraction, so no save logic changes.
 *
 * The hierarchy shown here is purely visual; the *matching* hierarchy (selecting
 * a parent term covers its children) lives in {@see \GatherGrove\Booking\Services\ClassTargeting}.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Support;

defined( 'ABSPATH' ) || exit;

final class TargetingFields {

	/**
	 * Renders one targeting group as a `<td>` (used for both the include and
	 * exclude rows). Collapsible via a native <details>; the summary shows a
	 * live selected-count so a collapsed group still reads at a glance.
	 *
	 * @param array{
	 *   field_prefix: string,
	 *   help: string,
	 *   taxonomies: array<int, array{suffix:string, terms:array, selected:int[], label:string, empty:string}>,
	 *   classes: array,
	 *   selected_classes: int[],
	 *   open?: bool,
	 *   empty_summary?: string
	 * } $args
	 */
	public static function render_group( array $args ): void {
		$field_prefix     = (string) $args['field_prefix'];
		$help             = (string) ( $args['help'] ?? '' );
		$taxonomies       = is_array( $args['taxonomies'] ?? null ) ? $args['taxonomies'] : [];
		$classes          = is_array( $args['classes'] ?? null ) ? $args['classes'] : [];
		$selected_classes = array_map( 'intval', (array) ( $args['selected_classes'] ?? [] ) );
		$open             = (bool) ( $args['open'] ?? true );
		$empty_summary    = (string) ( $args['empty_summary'] ?? __( 'Nothing selected', 'gather-grove-booking' ) );

		// Total selections drive the collapsed-state summary.
		$selected_count = count( $selected_classes );
		foreach ( $taxonomies as $tax ) {
			$selected_count += count( array_map( 'intval', (array) ( $tax['selected'] ?? [] ) ) );
		}

		$summary = $selected_count > 0
			? sprintf(
				/* translators: %d: number of selected targeting options */
				_n( '%d selected — click to edit', '%d selected — click to edit', $selected_count, 'gather-grove-booking' ),
				$selected_count
			)
			: $empty_summary;

		echo '<td>';
		printf(
			'<details class="gg-targeting-group"%s>',
			$open ? ' open' : ''
		);
		echo '<summary class="gg-targeting-group__summary">' . esc_html( $summary ) . '</summary>';
		echo '<div class="gg-targeting-group__body">';

		foreach ( $taxonomies as $tax ) {
			self::render_term_checklist(
				$field_prefix . '_' . (string) $tax['suffix'],
				is_array( $tax['terms'] ?? null ) ? $tax['terms'] : [],
				array_map( 'intval', (array) ( $tax['selected'] ?? [] ) ),
				(string) ( $tax['label'] ?? '' ),
				(string) ( $tax['empty'] ?? '' )
			);
		}

		echo '<p class="gg-targeting-group__heading"><strong>' . esc_html__( 'Specific classes', 'gather-grove-booking' ) . '</strong></p>';
		printf( '<select name="%s_class_ids[]" multiple size="6" style="min-width:280px;">', esc_attr( $field_prefix ) );
		foreach ( $classes as $class_post ) {
			printf(
				'<option value="%1$s"%2$s>%3$s</option>',
				esc_attr( (string) $class_post->ID ),
				selected( in_array( (int) $class_post->ID, $selected_classes, true ), true, false ),
				esc_html( (string) $class_post->post_title )
			);
		}
		echo '</select>';

		if ( '' !== $help ) {
			echo '<p class="description">' . esc_html( $help ) . '</p>';
		}

		echo '</div>'; // .gg-targeting-group__body
		echo '</details>';
		echo '</td>';
	}

	/**
	 * Renders one taxonomy's terms as a nested (parent → child) checkbox list.
	 * Children are visually indented under their parent and parents are labelled,
	 * so a hierarchical category tree reads as a tree. Term order within a level
	 * follows the order supplied by get_terms().
	 *
	 * @param object[] $terms    Taxonomy terms (need ->term_id, ->name, ->parent).
	 * @param int[]    $sel_ids  Selected term IDs.
	 */
	private static function render_term_checklist( string $field_name, array $terms, array $sel_ids, string $label, string $empty_notice ): void {
		echo '<p class="gg-targeting-group__heading"><strong>' . esc_html( $label ) . '</strong></p>';

		if ( empty( $terms ) ) {
			echo '<p class="description" style="margin:0;">' . esc_html( $empty_notice ) . '</p>';
			return;
		}

		// Group term ids by parent so we can walk the tree. Terms whose parent is
		// not present in this set (shouldn't happen with get_terms-all) are treated
		// as roots so nothing is dropped.
		$by_parent = [];
		$present   = [];
		foreach ( $terms as $term ) {
			$present[ (int) $term->term_id ] = true;
		}
		foreach ( $terms as $term ) {
			$parent = (int) $term->parent;
			if ( $parent > 0 && empty( $present[ $parent ] ) ) {
				$parent = 0; // orphan → render as root.
			}
			$by_parent[ $parent ][] = $term;
		}

		echo '<div class="gg-targeting-checklist">';
		self::render_term_level( $field_name, $by_parent, 0, $sel_ids );
		echo '</div>';
	}

	/**
	 * Recursively renders one level of the term tree and its descendants.
	 *
	 * @param array<int, object[]> $by_parent  parent_id => child terms.
	 * @param int[]                $sel_ids    Selected term IDs.
	 */
	private static function render_term_level( string $field_name, array $by_parent, int $parent_id, array $sel_ids, int $depth = 0 ): void {
		if ( empty( $by_parent[ $parent_id ] ) ) {
			return;
		}

		foreach ( $by_parent[ $parent_id ] as $term ) {
			$term_id     = (int) $term->term_id;
			$has_children = ! empty( $by_parent[ $term_id ] );
			$indent      = $depth * 18;

			printf(
				'<label class="gg-targeting-term%1$s" style="display:block;margin-bottom:4px;padding-left:%2$dpx;">'
				. '<input type="checkbox" name="%3$s[]" value="%4$s"%5$s> %6$s%7$s</label>',
				$has_children ? ' gg-targeting-term--parent' : '',
				(int) $indent,
				esc_attr( $field_name ),
				esc_attr( (string) $term_id ),
				checked( in_array( $term_id, $sel_ids, true ), true, false ),
				$has_children ? '<strong>' . esc_html( (string) $term->name ) . '</strong>' : esc_html( (string) $term->name ),
				$has_children ? ' <span class="gg-targeting-term__hint">' . esc_html__( '(includes everything under it)', 'gather-grove-booking' ) . '</span>' : ''
			);

			self::render_term_level( $field_name, $by_parent, $term_id, $sel_ids, $depth + 1 );
		}
	}
}
