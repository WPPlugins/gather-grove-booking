<?php
/**
 * ClassTargeting — unified include/exclude class + category targeting for
 * packages, memberships, and promo codes.
 *
 * A class qualifies when it is in the INCLUDE set (an empty include set means
 * "all classes") AND not in the EXCLUDE set. Each set is the union of specific
 * class IDs and term IDs across three class taxonomies — Category, Type, and
 * Level (ggrove_class_category / ggrove_class_type / ggrove_class_level) — with OR semantics
 * within a set.
 *
 * This single model expresses every targeting flow the studio asked for:
 *   - "these classes"            → include.class_ids
 *   - "these categories"         → include.category_ids
 *   - "all Assisted classes"     → include.level_ids   (the use case driving v1.26)
 *   - "all Workshop classes"     → include.type_ids
 *   - "all classes except X"     → include empty, exclude = {X}
 *   - "all Yoga except Advanced" → include = {Yoga}, exclude = {Advanced}
 *
 * Canonical storage shape (JSON):
 *   { "include": { "category_ids":[int], "type_ids":[int], "level_ids":[int], "class_ids":[int] },
 *     "exclude": { "category_ids":[int], "type_ids":[int], "level_ids":[int], "class_ids":[int] } }
 *
 * Term IDs are globally unique in WordPress, so the matcher core (evaluate())
 * is taxonomy-agnostic: matches() simply folds the Category/Type/Level term IDs
 * into one term-id set per side and passes them through. evaluate() is pure —
 * no WP calls — so it is fully unit-testable without the WordPress test harness
 * (rule 145). type_ids/level_ids are additive: absent in legacy JSON they
 * default to [] and the model behaves exactly as the category-only one did, so
 * no migration is needed.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Utilities\LabelHelper;

final class ClassTargeting {

	/** @var int[] */
	private array $include_categories;
	/** @var int[] */
	private array $include_classes;
	/** @var int[] */
	private array $exclude_categories;
	/** @var int[] */
	private array $exclude_classes;
	/** @var int[] */
	private array $include_types;
	/** @var int[] */
	private array $include_levels;
	/** @var int[] */
	private array $exclude_types;
	/** @var int[] */
	private array $exclude_levels;

	/**
	 * The category/class params lead so the original 4-arg positional signature
	 * stays backward compatible; type/level are appended as optional params
	 * (callers that need them use named arguments — see for_promo()/from_array()).
	 *
	 * @param array<mixed> $include_categories
	 * @param array<mixed> $include_classes
	 * @param array<mixed> $exclude_categories
	 * @param array<mixed> $exclude_classes
	 * @param array<mixed> $include_types
	 * @param array<mixed> $include_levels
	 * @param array<mixed> $exclude_types
	 * @param array<mixed> $exclude_levels
	 */
	public function __construct(
		array $include_categories = [],
		array $include_classes = [],
		array $exclude_categories = [],
		array $exclude_classes = [],
		array $include_types = [],
		array $include_levels = [],
		array $exclude_types = [],
		array $exclude_levels = []
	) {
		$this->include_categories = self::ints( $include_categories );
		$this->include_classes    = self::ints( $include_classes );
		$this->exclude_categories = self::ints( $exclude_categories );
		$this->exclude_classes    = self::ints( $exclude_classes );
		$this->include_types      = self::ints( $include_types );
		$this->include_levels     = self::ints( $include_levels );
		$this->exclude_types      = self::ints( $exclude_types );
		$this->exclude_levels     = self::ints( $exclude_levels );
	}

	/**
	 * Normalises a mixed list to a deduped array of positive ints.
	 *
	 * @param array<mixed> $list
	 * @return int[]
	 */
	private static function ints( array $list ): array {
		return array_values( array_unique( array_filter(
			array_map( 'intval', $list ),
			static fn ( int $v ): bool => $v > 0
		) ) );
	}

	/**
	 * Builds from the canonical array shape. Tolerant of partial structures.
	 *
	 * @param array<string,mixed> $data
	 */
	public static function from_array( array $data ): self {
		$inc = isset( $data['include'] ) && is_array( $data['include'] ) ? $data['include'] : [];
		$exc = isset( $data['exclude'] ) && is_array( $data['exclude'] ) ? $data['exclude'] : [];

		$pick = static fn ( array $set, string $key ): array => is_array( $set[ $key ] ?? null ) ? $set[ $key ] : [];

		return new self(
			include_categories: $pick( $inc, 'category_ids' ),
			include_classes: $pick( $inc, 'class_ids' ),
			exclude_categories: $pick( $exc, 'category_ids' ),
			exclude_classes: $pick( $exc, 'class_ids' ),
			include_types: $pick( $inc, 'type_ids' ),
			include_levels: $pick( $inc, 'level_ids' ),
			exclude_types: $pick( $exc, 'type_ids' ),
			exclude_levels: $pick( $exc, 'level_ids' ),
		);
	}

	/**
	 * Loads targeting for a ggrove_package post.
	 *
	 * Reads the unified `gg_package_targeting` JSON when present; otherwise
	 * falls back to the legacy include-only keys (`gg_package_category_ids` +
	 * `gg_package_class_ids`) so pre-migration packages keep working.
	 */
	public static function for_package( int $package_id ): self {
		$raw = get_post_meta( $package_id, 'gg_package_targeting', true );
		if ( is_string( $raw ) && '' !== $raw ) {
			$decoded = json_decode( $raw, true );
			if ( is_array( $decoded ) ) {
				return self::from_array( $decoded );
			}
		}

		// Legacy fallback — include-only (categories + specific classes).
		return new self(
			self::decode_legacy( get_post_meta( $package_id, 'gg_package_category_ids', true ) ),
			self::decode_legacy( get_post_meta( $package_id, 'gg_package_class_ids', true ) )
		);
	}

	/**
	 * Builds targeting from a promo code's `restrictions` value.
	 *
	 * Accepts the canonical unified shape ({include,exclude}) directly. For the
	 * legacy promo shape ({class_ids, term_ids, taxonomy}) it maps specific class
	 * IDs plus the term IDs into the matching include set by taxonomy — Category,
	 * Type, or Level. (Since v1.26 the model carries Type/Level term sets, so
	 * legacy Type/Level promos now display correctly in summary() instead of
	 * being dropped; `PromoCodeService::validate()` still keeps its own legacy
	 * branch for enforcement of un-resaved codes per rule 72.) Returns an
	 * unrestricted instance for null / empty / malformed input.
	 *
	 * @param mixed $restrictions Decoded array, JSON string, or null/empty.
	 */
	public static function for_promo( $restrictions ): self {
		$data = self::decode_restrictions( $restrictions );
		if ( null === $data ) {
			return new self();
		}

		if ( self::is_unified_shape( $data ) ) {
			return self::from_array( $data );
		}

		// Legacy promo shape → include-only mapping, routed by taxonomy.
		$inc_classes = self::decode_legacy( $data['class_ids'] ?? null );
		$term_ids    = self::decode_legacy( $data['term_ids'] ?? null );
		$taxonomy    = (string) ( $data['taxonomy'] ?? '' );

		return new self(
			include_categories: 'ggrove_class_category' === $taxonomy ? $term_ids : [],
			include_classes: $inc_classes,
			include_types: 'ggrove_class_type' === $taxonomy ? $term_ids : [],
			include_levels: 'ggrove_class_level' === $taxonomy ? $term_ids : [],
		);
	}

	/**
	 * Whether a decoded restrictions array uses the unified include/exclude
	 * shape (as opposed to the legacy promo {class_ids, term_ids, taxonomy}).
	 *
	 * @param array<string,mixed> $data
	 */
	public static function is_unified_shape( array $data ): bool {
		return isset( $data['include'] ) || isset( $data['exclude'] );
	}

	/**
	 * Normalises a restrictions value (array | JSON string | null) to a non-empty
	 * array, or null when there's nothing to decode.
	 *
	 * @param mixed $restrictions
	 * @return array<string,mixed>|null
	 */
	private static function decode_restrictions( $restrictions ): ?array {
		if ( is_array( $restrictions ) ) {
			return empty( $restrictions ) ? null : $restrictions;
		}
		if ( is_string( $restrictions ) && '' !== $restrictions ) {
			$decoded = json_decode( $restrictions, true );
			return is_array( $decoded ) && ! empty( $decoded ) ? $decoded : null;
		}
		return null;
	}

	/**
	 * @param mixed $raw
	 * @return int[]
	 */
	private static function decode_legacy( $raw ): array {
		if ( is_array( $raw ) ) {
			return self::ints( $raw );
		}
		if ( is_string( $raw ) && '' !== $raw ) {
			$decoded = json_decode( $raw, true );
			return is_array( $decoded ) ? self::ints( $decoded ) : [];
		}
		return [];
	}

	/**
	 * @return array{include:array{category_ids:int[],type_ids:int[],level_ids:int[],class_ids:int[]},exclude:array{category_ids:int[],type_ids:int[],level_ids:int[],class_ids:int[]}}
	 */
	public function to_array(): array {
		return [
			'include' => [
				'category_ids' => $this->include_categories,
				'type_ids'     => $this->include_types,
				'level_ids'    => $this->include_levels,
				'class_ids'    => $this->include_classes,
			],
			'exclude' => [
				'category_ids' => $this->exclude_categories,
				'type_ids'     => $this->exclude_types,
				'level_ids'    => $this->exclude_levels,
				'class_ids'    => $this->exclude_classes,
			],
		];
	}

	public function to_json(): string {
		return (string) wp_json_encode( $this->to_array(), JSON_UNESCAPED_UNICODE );
	}

	/** True when nothing is restricted at all (applies to every class). */
	public function is_unrestricted(): bool {
		return empty( $this->include_categories ) && empty( $this->include_classes )
			&& empty( $this->include_types ) && empty( $this->include_levels )
			&& empty( $this->exclude_categories ) && empty( $this->exclude_classes )
			&& empty( $this->exclude_types ) && empty( $this->exclude_levels );
	}

	/**
	 * Pure matcher — no WP calls, fully unit-testable.
	 *
	 * Qualifies when (include is empty OR class is in include) AND class is not
	 * in exclude. Each set matches by specific class id OR category membership.
	 *
	 * @param int[] $class_category_ids  Category term IDs the class belongs to.
	 * @param int[] $include_categories
	 * @param int[] $include_classes
	 * @param int[] $exclude_categories
	 * @param int[] $exclude_classes
	 */
	public static function evaluate(
		int $class_id,
		array $class_category_ids,
		array $include_categories,
		array $include_classes,
		array $exclude_categories,
		array $exclude_classes
	): bool {
		$class_category_ids = self::ints( $class_category_ids );

		$has_include = ! empty( $include_categories ) || ! empty( $include_classes );
		if ( $has_include ) {
			$included = in_array( $class_id, self::ints( $include_classes ), true )
				|| (bool) array_intersect( self::ints( $include_categories ), $class_category_ids );
			if ( ! $included ) {
				return false;
			}
		}

		$excluded = in_array( $class_id, self::ints( $exclude_classes ), true )
			|| (bool) array_intersect( self::ints( $exclude_categories ), $class_category_ids );

		return ! $excluded;
	}

	/**
	 * Whether a given class qualifies. Resolves the class's Category + Type +
	 * Level term IDs into one set and folds each side's targeting term sets into
	 * one too — term IDs are globally unique, so evaluate() stays taxonomy-blind.
	 */
	public function matches( int $class_id ): bool {
		$class_terms = array_merge(
			self::class_term_ids( $class_id, 'ggrove_class_category' ),
			self::class_term_ids( $class_id, 'ggrove_class_type' ),
			self::class_term_ids( $class_id, 'ggrove_class_level' )
		);

		return self::evaluate(
			$class_id,
			$class_terms,
			array_merge( $this->include_categories, $this->include_types, $this->include_levels ),
			$this->include_classes,
			array_merge( $this->exclude_categories, $this->exclude_types, $this->exclude_levels ),
			$this->exclude_classes
		);
	}

	/**
	 * Term IDs a class belongs to in one taxonomy.
	 *
	 * @return int[]
	 */
	private static function class_term_ids( int $class_id, string $taxonomy ): array {
		$ids = wp_get_post_terms( $class_id, $taxonomy, [ 'fields' => 'ids' ] );
		if ( ! is_array( $ids ) ) {
			return [];
		}
		$ids = array_map( 'intval', $ids );

		// Hierarchy cascade: a class tagged with a CHILD term is also covered by
		// targeting that selects any of its ANCESTORS — e.g. a "Vinyasa" class is
		// matched by a membership / promo / package that targets the parent
		// "Yoga". We fold each assigned term's ancestors into the class's term set
		// so evaluate()'s exact-id intersection naturally cascades down the tree.
		// No-op for flat taxonomies (ggrove_class_level), where get_ancestors()
		// returns []. "All Yoga except Vinyasa" still excludes correctly: the
		// child id stays in the set alongside the folded-in parent, so the
		// exclude check on the child still fires.
		foreach ( $ids as $term_id ) {
			$ancestors = get_ancestors( $term_id, $taxonomy, 'taxonomy' );
			if ( is_array( $ancestors ) ) {
				foreach ( $ancestors as $ancestor_id ) {
					$ids[] = (int) $ancestor_id;
				}
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/** @return int[] */
	public function include_categories(): array {
		return $this->include_categories;
	}

	/** @return int[] */
	public function include_classes(): array {
		return $this->include_classes;
	}

	/** @return int[] */
	public function exclude_categories(): array {
		return $this->exclude_categories;
	}

	/** @return int[] */
	public function exclude_classes(): array {
		return $this->exclude_classes;
	}

	/** @return int[] */
	public function include_types(): array {
		return $this->include_types;
	}

	/** @return int[] */
	public function include_levels(): array {
		return $this->include_levels;
	}

	/** @return int[] */
	public function exclude_types(): array {
		return $this->exclude_types;
	}

	/** @return int[] */
	public function exclude_levels(): array {
		return $this->exclude_levels;
	}

	/**
	 * Human-readable summary for display surfaces, e.g.:
	 *   "All classes", "All Yoga classes", "Vinyasa Flow, Sound Bath",
	 *   "All classes except Advanced Workshop",
	 *   "All Yoga classes except Advanced Workshop".
	 */
	public function summary(): string {
		$class_plural = mb_strtolower( LabelHelper::class_plural() );
		/* translators: %s: plural class label, e.g. "classes". */
		$all_phrase = sprintf( __( 'All %s', 'gather-grove-booking' ), $class_plural );

		$has_include = $this->include_categories || $this->include_types
			|| $this->include_levels || $this->include_classes;

		if ( ! $has_include ) {
			$include_phrase = $all_phrase;
		} else {
			$names = [];
			// Category / Type / Level terms render as "All {Term} {classes}".
			foreach ( self::term_names( $this->include_categories, 'ggrove_class_category' ) as $name ) {
				/* translators: 1: term name, 2: plural class label. */
				$names[] = sprintf( __( 'All %1$s %2$s', 'gather-grove-booking' ), $name, $class_plural );
			}
			foreach ( self::term_names( $this->include_types, 'ggrove_class_type' ) as $name ) {
				/* translators: 1: term name, 2: plural class label. */
				$names[] = sprintf( __( 'All %1$s %2$s', 'gather-grove-booking' ), $name, $class_plural );
			}
			foreach ( self::term_names( $this->include_levels, 'ggrove_class_level' ) as $name ) {
				/* translators: 1: term name, 2: plural class label. */
				$names[] = sprintf( __( 'All %1$s %2$s', 'gather-grove-booking' ), $name, $class_plural );
			}
			foreach ( $this->include_classes as $cid ) {
				$title = get_the_title( $cid );
				if ( '' !== $title ) {
					$names[] = $title;
				}
			}
			$include_phrase = $names ? implode( ', ', $names ) : $all_phrase;
		}

		$exclude_names = array_merge(
			self::term_names( $this->exclude_categories, 'ggrove_class_category' ),
			self::term_names( $this->exclude_types, 'ggrove_class_type' ),
			self::term_names( $this->exclude_levels, 'ggrove_class_level' )
		);
		foreach ( $this->exclude_classes as $cid ) {
			$title = get_the_title( $cid );
			if ( '' !== $title ) {
				$exclude_names[] = $title;
			}
		}

		if ( $exclude_names ) {
			return sprintf(
				/* translators: 1: what it applies to, 2: comma-separated excluded names. */
				__( '%1$s except %2$s', 'gather-grove-booking' ),
				$include_phrase,
				implode( ', ', $exclude_names )
			);
		}

		return $include_phrase;
	}

	/**
	 * Resolves a list of term IDs in one taxonomy to their display names,
	 * skipping any that no longer exist.
	 *
	 * @param int[] $term_ids
	 * @return string[]
	 */
	private static function term_names( array $term_ids, string $taxonomy ): array {
		$names = [];
		foreach ( $term_ids as $term_id ) {
			$term = get_term( $term_id, $taxonomy );
			if ( $term && ! is_wp_error( $term ) ) {
				$names[] = $term->name;
			}
		}
		return $names;
	}
}
