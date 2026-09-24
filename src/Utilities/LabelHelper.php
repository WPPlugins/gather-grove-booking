<?php
/**
 * Resolves studio-customizable labels for the two primary object types
 * Gather Grove exposes to clients: Classes and Instructors. Studios with
 * different domain language (Gatherings, Sessions, Facilitators,
 * Teachers, Coaches) pick their own wording in General Settings and
 * everywhere we call this helper picks up the change.
 *
 * Stage 1 (v0.7.39) is the global override. Stage 2 layers a
 * per-Class-Type override (term meta on ggrove_class_type) and a
 * per-instructor override (post meta on ggrove_instructor) on top of the
 * helpers below. Until Stage 2 ships, *_for_class() / *_for_instructor()
 * variants simply return the global value.
 *
 * Reach contract (rule 124):
 *   APPLIES TO:
 *     - Admin submenu labels under the Gather Grove main menu
 *     - Frontend widget user-facing copy (empty-state messages,
 *       section headings, control defaults that are echoed to the
 *       page)
 *     - Email body copy (Stage 2 follow-on; helper API ready today)
 *   DOES NOT APPLY TO:
 *     - Elementor widget CONTROL labels in the editor panel
 *       (Elementor caches widget definitions; renaming mid-build
 *       could orphan saved layouts referencing old control labels)
 *     - Dynamic-tag picker titles in the Elementor editor
 *       (same caching concern)
 *     - Admin WP_List_Table column headers (dev-facing surface)
 *     - WP post-type registration labels (changing these requires a
 *       full CPT re-registration and trips other WP internals)
 *
 * All public methods return strings in Title Case. Callers that need
 * lower-case should `mb_strtolower()` at the call site.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Utilities;

use GatherGrove\Booking\Admin\Settings\SettingsManager;

defined( 'ABSPATH' ) || exit;

final class LabelHelper {

	/**
	 * First ggrove_class_type term id per class id, resolved once per request
	 * (0 = the class has no type term). See class_type_override().
	 *
	 * @var array<int, int>
	 */
	private static array $class_type_term_memo = [];


	/**
	 * Hardcoded fallbacks. Used when the settings store is empty (fresh
	 * install) or returns an empty string (studio cleared the field). The
	 * defaults intentionally match WP's plain-English expectation so
	 * studios who never visit Settings see no change.
	 */
	private const DEFAULTS = [
		'class_singular'      => 'Class',
		'class_plural'        => 'Classes',
		'instructor_singular' => 'Instructor',
		'instructor_plural'   => 'Instructors',
		// Appointments arc Stage 3.F (rule 127). Defaults match the
		// hardcoded copy in AppointmentBookingWidget / AppointmentConfirmedEmail
		// so studios who never touch the setting see no change.
		'service_singular'    => 'Appointment',
		'service_plural'      => 'Appointments',
	];

	/**
	 * Register Booking's terms with the ecosystem-wide vocabulary registry
	 * (core 0.20.0, `GatherGrove\Core\Vocabulary\Vocabulary`) so sibling
	 * plugins inherit the studio's wording — Communities asks the registry
	 * for `instructor` and gets whatever this plugin's Custom Labels setting
	 * says, without knowing Booking exists.
	 *
	 * The RESOLVER is the bridge: it reads the same `general.label_*` keys
	 * resolve() below has always read, so the existing Custom Labels screen
	 * stays the single write surface and nothing moves out from under a
	 * studio. Per-instance overrides (term meta / post meta — rule 124's
	 * layers 1) deliberately do NOT travel: they need an id context no
	 * cross-plugin reader has. Class-exists-guarded so an older winning core
	 * copy costs the registration, never a fatal.
	 */
	public static function register_vocabulary(): void {
		if ( ! class_exists( '\GatherGrove\Core\Vocabulary\Vocabulary' ) ) {
			return;
		}

		$bridge = static fn ( string $term ): callable => static function ( string $form ) use ( $term ): string {
			$value = SettingsManager::get( 'general.label_' . $term . '_' . $form, '' );
			return is_string( $value ) ? trim( $value ) : '';
		};

		\GatherGrove\Core\Vocabulary\Vocabulary::register(
			'booking',
			[
				'class'      => [
					'singular' => self::DEFAULTS['class_singular'],
					'plural'   => self::DEFAULTS['class_plural'],
					'resolver' => $bridge( 'class' ),
				],
				'instructor' => [
					'singular' => self::DEFAULTS['instructor_singular'],
					'plural'   => self::DEFAULTS['instructor_plural'],
					'resolver' => $bridge( 'instructor' ),
				],
				'service'    => [
					'singular' => self::DEFAULTS['service_singular'],
					'plural'   => self::DEFAULTS['service_plural'],
					'resolver' => $bridge( 'service' ),
				],
			]
		);
	}

	// ---------------------------------------------------------------------------
	// Class
	// ---------------------------------------------------------------------------

	public static function class_singular(): string {
		return self::resolve( 'class_singular' );
	}

	public static function class_plural(): string {
		return self::resolve( 'class_plural' );
	}

	/**
	 * Per-Class-Type override (Stage 2 / v0.7.40). Resolution order:
	 *   1. Class's first `ggrove_class_type` term carries a non-empty
	 *      `gg_class_type_label_singular` term meta → use it.
	 *   2. Global override (rule 124) via class_singular().
	 *   3. Hardcoded default ("Class").
	 *
	 * Passing `$class_id = 0` short-circuits straight to the global
	 * helper so non-class contexts (theme builder loops, archive
	 * pages, generic copy) still resolve cleanly.
	 */
	public static function class_singular_for( int $class_id = 0 ): string {
		$override = self::class_type_override( $class_id, 'gg_class_type_label_singular' );
		return '' !== $override ? $override : self::class_singular();
	}

	/**
	 * Per-Class-Type plural override. Resolution order:
	 *   1. Legacy per-type plural meta (`gg_class_type_label_plural`) if a
	 *      studio set it before v0.7.92 dropped the explicit plural input.
	 *   2. If a per-type singular override is set, derive plural via the
	 *      shared inflector + `gather_grove/class_type/plural_label` filter
	 *      so studios with irregular plurals can override at one place.
	 *   3. Global plural via class_plural().
	 */
	public static function class_plural_for( int $class_id = 0 ): string {
		$legacy = self::class_type_override( $class_id, 'gg_class_type_label_plural' );
		if ( '' !== $legacy ) {
			return $legacy;
		}
		$singular = self::class_type_override( $class_id, 'gg_class_type_label_singular' );
		if ( '' !== $singular ) {
			return (string) apply_filters(
				'gather_grove/class_type/plural_label',
				self::pluralize( $singular ),
				$singular,
				$class_id
			);
		}
		return self::class_plural();
	}

	// ---------------------------------------------------------------------------
	// Instructor
	// ---------------------------------------------------------------------------

	public static function instructor_singular(): string {
		return self::resolve( 'instructor_singular' );
	}

	public static function instructor_plural(): string {
		return self::resolve( 'instructor_plural' );
	}

	/**
	 * Per-instructor override (Stage 2 / v0.7.40). Resolution order:
	 *   1. ggrove_instructor post meta `gg_instructor_label_singular`,
	 *      non-empty → use it.
	 *   2. Global override (rule 124) via instructor_singular().
	 *   3. Hardcoded default ("Instructor").
	 */
	public static function instructor_singular_for( int $instructor_id = 0 ): string {
		$override = self::instructor_override( $instructor_id, 'gg_instructor_label_singular' );
		return '' !== $override ? $override : self::instructor_singular();
	}

	/**
	 * Per-instructor plural override. Resolution order:
	 *   1. Legacy per-instructor plural meta (`gg_instructor_label_plural`)
	 *      if a studio set it before v0.7.92 dropped the explicit plural
	 *      input.
	 *   2. If per-instructor singular is overridden, derive plural via the
	 *      shared inflector + `gather_grove/instructor/plural_label` filter
	 *      so studios with irregular plurals (Sensei → Sensei) can override.
	 *   3. Global plural via instructor_plural().
	 */
	public static function instructor_plural_for( int $instructor_id = 0 ): string {
		$legacy = self::instructor_override( $instructor_id, 'gg_instructor_label_plural' );
		if ( '' !== $legacy ) {
			return $legacy;
		}
		$singular = self::instructor_override( $instructor_id, 'gg_instructor_label_singular' );
		if ( '' !== $singular ) {
			return (string) apply_filters(
				'gather_grove/instructor/plural_label',
				self::pluralize( $singular ),
				$singular,
				$instructor_id
			);
		}
		return self::instructor_plural();
	}

	// ---------------------------------------------------------------------------
	// Service (Appointments arc Stage 3.F / rule 127)
	// ---------------------------------------------------------------------------

	public static function service_singular(): string {
		return self::resolve( 'service_singular' );
	}

	public static function service_plural(): string {
		return self::resolve( 'service_plural' );
	}

	/**
	 * Per-service post-meta override. Resolution order:
	 *   1. ggrove_service post meta `gg_service_label_singular`, non-empty → use it.
	 *   2. Global override via service_singular().
	 *   3. Hardcoded default ("Appointment").
	 *
	 * Passing `$service_id = 0` short-circuits straight to the global helper
	 * so non-service contexts (generic copy, archives) still resolve cleanly.
	 */
	public static function service_singular_for( int $service_id = 0 ): string {
		$override = self::service_override( $service_id, 'gg_service_label_singular' );
		return '' !== $override ? $override : self::service_singular();
	}

	/**
	 * Per-service plural override. Resolution order:
	 *   1. Legacy per-service plural meta (`gg_service_label_plural`) if a
	 *      studio set it before v0.7.92 dropped the explicit plural input.
	 *   2. If per-service singular is overridden, derive plural via the
	 *      shared inflector + `gather_grove/service/plural_label` filter.
	 *   3. Global plural via service_plural().
	 */
	public static function service_plural_for( int $service_id = 0 ): string {
		$legacy = self::service_override( $service_id, 'gg_service_label_plural' );
		if ( '' !== $legacy ) {
			return $legacy;
		}
		$singular = self::service_override( $service_id, 'gg_service_label_singular' );
		if ( '' !== $singular ) {
			return (string) apply_filters(
				'gather_grove/service/plural_label',
				self::pluralize( $singular ),
				$singular,
				$service_id
			);
		}
		return self::service_plural();
	}

	// ---------------------------------------------------------------------------
	// Introspection — used by the General Settings rendering + email merge
	// tag listings so studios can see the current resolved values.
	// ---------------------------------------------------------------------------

	/**
	 * Returns the active label set as a flat assoc array.
	 *
	 * @return array<string, string>
	 */
	public static function all(): array {
		return [
			'class_singular'      => self::class_singular(),
			'class_plural'        => self::class_plural(),
			'instructor_singular' => self::instructor_singular(),
			'instructor_plural'   => self::instructor_plural(),
			'service_singular'    => self::service_singular(),
			'service_plural'      => self::service_plural(),
		];
	}

	/**
	 * Returns the hardcoded defaults (matches what a studio sees before
	 * touching the Labels settings). Useful for help text + diffs.
	 *
	 * @return array<string, string>
	 */
	public static function defaults(): array {
		return self::DEFAULTS;
	}

	// ---------------------------------------------------------------------------
	// Inflector
	// ---------------------------------------------------------------------------

	/**
	 * Lightweight English pluralizer. Covers the common regular cases:
	 *   - consonant + y → -ies   ("party" → "parties")
	 *   - vowel + y     → +s     ("toy" → "toys")
	 *   - s, x, z, ch, sh, ss → +es   ("class" → "classes", "box" → "boxes")
	 *   - default       → +s     ("coach" already covered above)
	 *
	 * For irregular forms (Sensei → Sensei, Sifu → Sifu, etc.) studios
	 * override at the call site via the per-domain plural_label filters
	 * (gather_grove/instructor/plural_label etc.).
	 *
	 * Returns the original string verbatim when empty. Preserves the
	 * casing of the input by only modifying the trailing characters.
	 */
	public static function pluralize( string $singular ): string {
		$s = trim( $singular );
		if ( '' === $s ) {
			return $s;
		}

		$lower = strtolower( $s );
		$len   = strlen( $lower );
		$last  = $lower[ $len - 1 ];
		$last2 = $len >= 2 ? substr( $lower, -2 ) : '';

		// consonant + y → -ies
		if ( 'y' === $last && $len >= 2 ) {
			$penultimate = $lower[ $len - 2 ];
			if ( ! in_array( $penultimate, [ 'a', 'e', 'i', 'o', 'u' ], true ) ) {
				return substr( $s, 0, -1 ) . 'ies';
			}
		}

		// s, x, z, sh, ch, ss → +es
		if ( in_array( $last, [ 's', 'x', 'z' ], true )
			|| in_array( $last2, [ 'sh', 'ch', 'ss' ], true )
		) {
			return $s . 'es';
		}

		return $s . 's';
	}

	// ---------------------------------------------------------------------------
	// Internal
	// ---------------------------------------------------------------------------

	private static function resolve( string $key ): string {
		$default = self::DEFAULTS[ $key ] ?? '';
		$value   = SettingsManager::get( 'general.label_' . $key, $default );
		$value   = is_string( $value ) ? trim( $value ) : '';
		return '' !== $value ? $value : $default;
	}

	/**
	 * Returns the per-Class-Type term-meta override for the class, or
	 * '' if there is no override. Pulls the FIRST assigned class type
	 * — same disambiguation the badge / type-name dynamic tags use, so
	 * studios with multi-type classes get a predictable answer.
	 */
	private static function class_type_override( int $class_id, string $meta_key ): string {
		if ( $class_id <= 0 ) {
			return '';
		}

		// Memoised per request: label_tokens() asks for singular AND plural
		// per email, and a reminder batch asks per recipient — the old
		// per-call term read was an uncached query on every one of those
		// calls. ClassTerms reads the object-term cache (warm after any list
		// prime); the memo keeps the "which term" answer for the whole request.
		if ( ! array_key_exists( $class_id, self::$class_type_term_memo ) ) {
			$term = ClassTerms::first( $class_id, 'ggrove_class_type' );

			self::$class_type_term_memo[ $class_id ] = $term ? (int) ( $term->term_id ?? 0 ) : 0;
		}

		$term_id = self::$class_type_term_memo[ $class_id ];
		if ( $term_id <= 0 ) {
			return '';
		}

		$value = (string) get_term_meta( $term_id, $meta_key, true );
		return trim( $value );
	}

	/**
	 * Forgets the per-request class → type-term memo. Tests, and any path
	 * that re-terms a class and re-reads its label in the same request.
	 */
	public static function flush_term_memo(): void {
		self::$class_type_term_memo = [];
	}

	/**
	 * Returns the per-instructor post-meta override, or '' if unset.
	 */
	private static function instructor_override( int $instructor_id, string $meta_key ): string {
		if ( $instructor_id <= 0 ) {
			return '';
		}
		$value = (string) get_post_meta( $instructor_id, $meta_key, true );
		return trim( $value );
	}

	/**
	 * Returns the per-service post-meta override, or '' if unset.
	 */
	private static function service_override( int $service_id, string $meta_key ): string {
		if ( $service_id <= 0 ) {
			return '';
		}
		$value = (string) get_post_meta( $service_id, $meta_key, true );
		return trim( $value );
	}
}
