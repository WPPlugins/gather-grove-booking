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
 * The label getters return strings in Title Case. Class / instructor /
 * service labels are lowercased at the call site with `mb_strtolower()`
 * when sentence grammar requires it. The STUDIO term never is — it may be
 * a proper name that keeps its capitals; use studio_in_sentence(),
 * studio_ref() or studio_possessive() (see "Studio in running prose").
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
		// The member-facing name for the business itself ("Contact your
		// studio…", "Studio credit balance"). Registered as the core
		// vocabulary term `studio` — the stored override lives in core's
		// `gg_vocabulary_terms` option (no Booking setting), written by the
		// core Wording screen. A dance school says "school", a clinic
		// "practice", a retreat centre "centre".
		'studio_singular'     => 'Studio',
		'studio_plural'       => 'Studios',
	];

	/**
	 * Register Booking's terms with the ecosystem-wide vocabulary registry
	 * (core 0.20.0, `GatherGrove\Core\Vocabulary\Vocabulary`) so sibling
	 * plugins inherit the studio's wording — Communities asks the registry
	 * for `class` or `instructor` ("%s booked a class") and gets whatever this
	 * plugin's Custom Labels setting says, without knowing Booking exists.
	 *
	 * The RESOLVER is the bridge for `class`, `instructor` and `service`: it
	 * reads the same `general.label_*` keys the Custom Labels screen writes,
	 * so nothing moves out from under a studio that customised labels there.
	 *
	 * ONE resolution chain, both directions (core's documented order, see
	 * Vocabulary::resolve()): the core Wording screen's stored word → this
	 * resolver (Custom Labels) → the registered default → the
	 * `gather_grove/vocabulary/term` filter. Booking's own global getters
	 * (class_singular() & co., via resolve()) read through the same chain
	 * once the terms are registered, so a word typed on the Wording screen
	 * outranks Custom Labels in Booking too — the two screens can never
	 * disagree about what a member reads. The Wording screen shows the
	 * Custom Labels value as its grey placeholder; the Custom Labels screen
	 * says when a Wording value is overriding a field
	 * ({@see wording_override()}).
	 *
	 * Per-instance overrides (term meta / post meta — rule 124's layers 2
	 * and 3) deliberately do NOT travel: they need an id context no
	 * cross-plugin reader has. Class-exists-guarded so an older winning core
	 * copy costs the registration, never a fatal.
	 */
	public static function register_vocabulary(): void {
		if ( ! class_exists( '\GatherGrove\Core\Vocabulary\Vocabulary' ) ) {
			return;
		}

		// The bridge answers with the Custom Labels value, else Booking's
		// default IN THE SITE LANGUAGE (1.253.0): the registry's own default
		// is the English source string (terms register before `init`, when
		// __() cannot run), so without this an Italian studio read
		// "Instructor" on every filter. The Wording screen's stored word still
		// outranks this — a studio's own wording is never overridden.
		$bridge = static fn ( string $term ): callable => static function ( string $form ) use ( $term ): string {
			$value = SettingsManager::get( 'general.label_' . $term . '_' . $form, '' );
			$value = is_string( $value ) ? trim( $value ) : '';
			if ( '' !== $value ) {
				return $value;
			}
			// A custom singular with no plural: answer '' so core pluralizes
			// the studio's singular rather than pairing it with our plural.
			if ( 'plural' === $form ) {
				$singular = SettingsManager::get( 'general.label_' . $term . '_singular', '' );
				if ( is_string( $singular ) && '' !== trim( $singular ) ) {
					return '';
				}
			}
			return self::default_label( $term . '_' . $form );
		};

		// The Wording screen's "where this appears" line. A callable: terms
		// register before `init`, and __() there is a just-in-time notice.
		$where = static fn ( string $term ): callable => static function () use ( $term ): string {
			switch ( $term ) {
				case 'class':
					$text = __( 'Classes on the schedule, booking pages and emails.', 'gather-grove-booking' );
					break;
				case 'instructor':
					$text = __( 'The people who teach or lead.', 'gather-grove-booking' );
					break;
				default:
					$text = __( 'Appointments booked one-to-one.', 'gather-grove-booking' );
			}
			return $text . ' ' . __( 'Also set under Settings → General → Custom Labels (shown in grey when blank here). A word typed here takes precedence.', 'gather-grove-booking' );
		};

		\GatherGrove\Core\Vocabulary\Vocabulary::register(
			'booking',
			[
				'class'      => [
					'singular'    => self::DEFAULTS['class_singular'],
					'plural'      => self::DEFAULTS['class_plural'],
					'resolver'    => $bridge( 'class' ),
					'description' => $where( 'class' ),
				],
				'instructor' => [
					'singular'    => self::DEFAULTS['instructor_singular'],
					'plural'      => self::DEFAULTS['instructor_plural'],
					'resolver'    => $bridge( 'instructor' ),
					'description' => $where( 'instructor' ),
				],
				'service'    => [
					'singular'    => self::DEFAULTS['service_singular'],
					'plural'      => self::DEFAULTS['service_plural'],
					'resolver'    => $bridge( 'service' ),
					'description' => $where( 'service' ),
				],
				// No resolver: Booking has no legacy setting for this noun, so
				// the core-stored value (`gg_vocabulary_terms`) is the only
				// override layer, then this default.
				'studio'     => [
					'singular' => self::DEFAULTS['studio_singular'],
					'plural'   => self::DEFAULTS['studio_plural'],
					// Only the translated default — Booking has no setting of
					// its own for this noun.
					'resolver' => static fn ( string $form ): string => self::default_label( 'studio_' . ( 'plural' === $form ? 'plural' : 'singular' ) ),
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

	/**
	 * The class label mid-sentence with its indefinite article — "a class",
	 * "an event", "a session" — for copy like "Book {class_label_with_article}".
	 * The noun is lowercased like the `{class_label_singular_lower}` token.
	 * The article is the studio's own a/an choice from the Wording screen
	 * when the global label applies (core `Vocabulary::article()`), else the
	 * first-letter guess.
	 *
	 * @param int  $class_id   Class context for the per-Class-Type label; 0 = global.
	 * @param bool $capitalize True when the phrase starts a sentence ("A class …").
	 */
	public static function class_with_article_for( int $class_id = 0, bool $capitalize = false ): string {
		$noun       = mb_strtolower( self::class_singular_for( $class_id ) );
		$vocabulary = '\GatherGrove\Core\Vocabulary\Vocabulary';
		$per_type   = '' !== self::class_type_override( $class_id, 'gg_class_type_label_singular' );

		if ( ! $per_type && class_exists( $vocabulary ) && $vocabulary::has( 'class' ) ) {
			$article = $vocabulary::article( 'class' );
		} elseif ( class_exists( $vocabulary ) ) {
			$article = $vocabulary::guess_article( $noun );
		} else {
			$article = preg_match( '/^[aeiou]/i', $noun ) ? 'an' : 'a';
		}

		$phrase = $article . ' ' . $noun;
		return $capitalize ? self::upper_first( $phrase ) : $phrase;
	}

	/**
	 * A phrase built around a studio noun, written whole when the noun is
	 * Booking's own default (1.253.1). "Upcoming %s" glued to a noun cannot
	 * be translated well — Italian needs the adjective to agree with a word
	 * it never sees, so "Upcoming %s" became "Prossime: %s" and read
	 * "Prossime: Lezioni". With the default noun the caller's full phrase
	 * wins ("Upcoming Classes" → "Prossime lezioni", "All instructors" →
	 * "Tutti gli insegnanti"); a studio's own word (Wording screen / Custom
	 * Labels) still goes through $pattern, because no translation can know
	 * its gender.
	 *
	 * @param string $key            A DEFAULTS key, e.g. 'class_plural'.
	 * @param string $default_phrase The whole phrase for the default noun (already translated).
	 * @param string $pattern        sprintf pattern with one %s for a studio's own noun (already translated).
	 * @param bool   $lower          Lowercase the studio's noun in $pattern (mid-sentence).
	 */
	public static function term_phrase( string $key, string $default_phrase, string $pattern, bool $lower = false ): string {
		$word = self::resolve( $key );
		if ( $word === self::default_label( $key ) ) {
			return $default_phrase;
		}
		return sprintf( $pattern, $lower ? mb_strtolower( $word ) : $word );
	}

	/**
	 * "All classes" — a filter's or a pack's "valid for everything" label,
	 * whole in the site language for the default noun (1.253.1: was "All %s",
	 * which Italian could only render "Tutti (lezioni)").
	 */
	public static function all_classes_label(): string {
		return self::term_phrase(
			'class_plural',
			__( 'All classes', 'gather-grove-booking' ),
			/* translators: %s: the studio's own plural class label, lowercase (e.g. "gatherings") */
			__( 'All %s', 'gather-grove-booking' ),
			true
		);
	}

	/**
	 * "All instructors" for filter bars, whole for the default noun (1.253.1).
	 */
	public static function all_instructors_label(): string {
		return self::term_phrase(
			'instructor_plural',
			__( 'All instructors', 'gather-grove-booking' ),
			/* translators: %s: the studio's own plural instructor label, lowercase (e.g. "facilitators") */
			__( 'All %s', 'gather-grove-booking' ),
			true
		);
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
	// Studio (the business itself — core vocabulary term `studio`)
	// ---------------------------------------------------------------------------

	/**
	 * The studio's word for itself, Title Case ("Studio", "School",
	 * "Practice"). Resolves through core's Vocabulary registry (stored
	 * `gg_vocabulary_terms` value → registered default → the
	 * `gather_grove/vocabulary/term` filter); falls back to the hardcoded
	 * default when an older core without the registry won.
	 */
	public static function studio_singular(): string {
		return self::vocabulary_term( 'studio', 'singular', self::default_label( 'studio_singular' ) );
	}

	public static function studio_plural(): string {
		return self::vocabulary_term( 'studio', 'plural', self::default_label( 'studio_plural' ) );
	}

	/*
	 * ── Studio in running prose ─────────────────────────────────────────
	 *
	 * A studio may rename the term to its own NAME ("Alana") and tick core's
	 * "Keep my capitals". Two things then go wrong if a call site builds the
	 * phrase itself:
	 *   1. lowercasing — "contact alana";
	 *   2. a determiner baked into the translatable text — "Contact your
	 *      Alana", "the Alana will review it", "this Alana’s policy".
	 *
	 * So member-facing prose never puts "the / your / this" in front of `%s`.
	 * It asks for the whole reference instead:
	 *
	 *   | helper                           | noun ("studio")   | name ("Alana") |
	 *   |----------------------------------|-------------------|----------------|
	 *   | studio_in_sentence()             | studio            | Alana          |
	 *   | studio_ref( 'the' )              | the studio        | Alana          |
	 *   | studio_ref( 'your' )             | your studio       | Alana          |
	 *   | studio_ref( 'this' )             | this studio       | Alana          |
	 *   | studio_possessive( 'the' )       | the studio’s      | Alana’s        |
	 *   | studio_possessive( 'this' )      | this studio’s     | Alana’s        |
	 *   | studio_pronoun_possessive()      | its               | their          |
	 *
	 * Pass `true` as the second argument of studio_ref()/studio_possessive()
	 * when the reference STARTS a sentence ("The studio’s …" / "Alana’s …").
	 * A label that only makes sense for a noun ("Studio credit balance")
	 * branches on studio_is_name() and uses a second string for a name
	 * ("Credit balance with Alana").
	 *
	 * The determiner phrases are translatable (`_x()`, context "studio
	 * reference"). They are English-shaped by design, like core's articles —
	 * a translator whose language inflects the noun can still reorder them.
	 */

	/**
	 * Whether the studio term is a proper name that keeps its capitals and
	 * takes no determiner ("Alana", "Grove & Co"). Core's "Keep my capitals"
	 * on the Wording screen; false on a core without it.
	 */
	public static function studio_is_name(): bool {
		$vocabulary = '\GatherGrove\Core\Vocabulary\Vocabulary';
		if ( class_exists( $vocabulary ) && method_exists( $vocabulary, 'keeps_case' ) ) {
			return (bool) $vocabulary::keeps_case( 'studio' );
		}
		return false;
	}

	/**
	 * The studio term as a bare noun in running prose — "studio", or the name
	 * verbatim when it keeps its capitals. Core's `Vocabulary::in_sentence()`
	 * when available (the studio's explicit mid-sentence form, keep-case,
	 * acronyms kept); a plain lowercase on an older core.
	 *
	 * @param string $form 'singular' (default) or 'plural'.
	 */
	public static function studio_in_sentence( string $form = 'singular' ): string {
		$form       = 'plural' === $form ? 'plural' : 'singular';
		$vocabulary = '\GatherGrove\Core\Vocabulary\Vocabulary';
		if ( class_exists( $vocabulary ) && method_exists( $vocabulary, 'in_sentence' ) ) {
			$value = trim( (string) $vocabulary::in_sentence( 'studio', $form ) );
			if ( '' !== $value ) {
				return $value;
			}
		}
		return mb_strtolower( 'plural' === $form ? self::studio_plural() : self::studio_singular() );
	}

	/**
	 * Mid-sentence singular. Kept for existing callers; honours keep-case
	 * now. Prefer {@see studio_ref()} whenever a determiner would precede it.
	 */
	public static function studio_lower(): string {
		return self::studio_in_sentence();
	}

	/**
	 * The studio as the subject/object of a sentence, determiner included:
	 * "the studio" / "your studio" / "this studio" — or just "Alana" for a
	 * name. The translatable string carries `%s` alone ("Contact %s to …").
	 *
	 * @param string $determiner 'the' (default), 'your' or 'this'.
	 * @param bool   $capitalize True when the reference starts a sentence.
	 */
	public static function studio_ref( string $determiner = 'the', bool $capitalize = false ): string {
		$noun = self::studio_in_sentence();
		if ( self::studio_is_name() ) {
			return $noun;
		}

		switch ( $determiner ) {
			case 'your':
				/* translators: %s: the studio's word for itself, mid-sentence (e.g. "studio"). */
				$ref = sprintf( _x( 'your %s', 'studio reference', 'gather-grove-booking' ), $noun );
				break;
			case 'this':
				/* translators: %s: the studio's word for itself, mid-sentence (e.g. "studio"). */
				$ref = sprintf( _x( 'this %s', 'studio reference', 'gather-grove-booking' ), $noun );
				break;
			default:
				/* translators: %s: the studio's word for itself, mid-sentence (e.g. "studio"). */
				$ref = sprintf( _x( 'the %s', 'studio reference', 'gather-grove-booking' ), $noun );
		}

		return $capitalize ? self::upper_first( $ref ) : $ref;
	}

	/**
	 * The studio's possessive: "the studio’s" / "this studio’s" / "your
	 * studio’s" — or "Alana’s" for a name. Follow it with the thing owned
	 * ("… per %s policy").
	 *
	 * @param string $determiner 'the' (default), 'your' or 'this'.
	 * @param bool   $capitalize True when the reference starts a sentence.
	 */
	public static function studio_possessive( string $determiner = 'the', bool $capitalize = false ): string {
		/* translators: %s: a reference to the studio (e.g. "the studio", or the studio's name). */
		$possessive = sprintf( _x( '%s’s', 'studio possessive', 'gather-grove-booking' ), self::studio_ref( $determiner ) );

		return $capitalize ? self::upper_first( $possessive ) : $possessive;
	}

	/**
	 * The possessive pronoun that refers back to the studio: "its" for a
	 * noun ("the studio … under its cancellation policy"), "their" for a
	 * name ("Alana … under their cancellation policy").
	 */
	public static function studio_pronoun_possessive(): string {
		return self::studio_is_name()
			? _x( 'their', 'possessive pronoun referring back to the studio when it is a name', 'gather-grove-booking' )
			: _x( 'its', 'possessive pronoun referring back to the studio when it is a common noun', 'gather-grove-booking' );
	}

	/**
	 * Email merge tokens for the studio term — shared by the senders
	 * ({@see \GatherGrove\Booking\Notifications\EmailNotification::label_tokens()})
	 * and the Emails-screen preview so both resolve identically.
	 *
	 *   {studio_label_singular} / {studio_label_plural}             Title form
	 *   {studio_label_singular_lower} / {studio_label_plural_lower}  mid-sentence (keep-case aware)
	 *   {the_studio} / {your_studio} / {this_studio}                 "the studio" … or "Alana"
	 *   {the_studio_possessive}                                      "the studio’s" or "Alana’s"
	 *
	 * @return array<string, string>
	 */
	public static function studio_tokens(): array {
		return [
			'{studio_label_singular}'       => self::studio_singular(),
			'{studio_label_plural}'         => self::studio_plural(),
			'{studio_label_singular_lower}' => self::studio_in_sentence(),
			'{studio_label_plural_lower}'   => self::studio_in_sentence( 'plural' ),
			'{the_studio}'                  => self::studio_ref( 'the' ),
			'{your_studio}'                 => self::studio_ref( 'your' ),
			'{this_studio}'                 => self::studio_ref( 'this' ),
			'{the_studio_possessive}'       => self::studio_possessive( 'the' ),
		];
	}

	/** Multibyte-safe ucfirst. */
	private static function upper_first( string $text ): string {
		if ( '' === $text ) {
			return $text;
		}
		return mb_strtoupper( mb_substr( $text, 0, 1 ) ) . mb_substr( $text, 1 );
	}

	private static function vocabulary_term( string $key, string $form, string $default ): string {
		if ( class_exists( '\GatherGrove\Core\Vocabulary\Vocabulary' ) ) {
			$value = 'plural' === $form
				? \GatherGrove\Core\Vocabulary\Vocabulary::plural( $key )
				: \GatherGrove\Core\Vocabulary\Vocabulary::singular( $key );
			$value = trim( $value );
			if ( '' !== $value ) {
				return $value;
			}
		}
		return $default;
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
			'studio_singular'     => self::studio_singular(),
			'studio_plural'       => self::studio_plural(),
		];
	}

	/**
	 * Every label merge token for email copy — the one definition behind
	 * `EmailNotification::label_tokens()` (transactional + automation
	 * senders) and the Emails settings preview, so a token added here
	 * works everywhere at once. `{class_label_*}` / `{instructor_label_*}` /
	 * `{service_label_*}` (Title, plural, `_lower`), `{class_label_with_article}`
	 * ("a class" / "an event"), plus the studio tokens ({@see studio_tokens()}).
	 * Ids give per-Class-Type / per-instructor / per-service context; 0 = global.
	 *
	 * @return array<string, string>
	 */
	public static function email_tokens( int $class_id = 0, int $instructor_id = 0, int $service_id = 0 ): array {
		$class_s    = self::class_singular_for( $class_id );
		$class_p    = self::class_plural_for( $class_id );
		$instr_s    = self::instructor_singular_for( $instructor_id );
		$instr_p    = self::instructor_plural_for( $instructor_id );
		$svc_s      = self::service_singular_for( $service_id );
		$svc_p      = self::service_plural_for( $service_id );
		// The studio's word for itself (core vocabulary term `studio`) comes
		// from self::studio_tokens(): {studio_label_*} plus the
		// determiner-aware {the_studio} / {your_studio} / {this_studio} /
		// {the_studio_possessive}, which read "Alana" for a named studio.
		return [
			'{class_label_singular}'            => $class_s,
			'{class_label_plural}'              => $class_p,
			'{class_label_singular_lower}'      => mb_strtolower( $class_s ),
			'{class_label_plural_lower}'        => mb_strtolower( $class_p ),
			// "a class" / "an event" — for "Book {class_label_with_article}".
			'{class_label_with_article}'        => self::class_with_article_for( $class_id ),
			'{instructor_label_singular}'       => $instr_s,
			'{instructor_label_plural}'         => $instr_p,
			'{instructor_label_singular_lower}' => mb_strtolower( $instr_s ),
			'{instructor_label_plural_lower}'   => mb_strtolower( $instr_p ),
			// Appointments arc Stage 3.F (rule 127).
			'{service_label_singular}'          => $svc_s,
			'{service_label_plural}'            => $svc_p,
			'{service_label_singular_lower}'    => mb_strtolower( $svc_s ),
			'{service_label_plural_lower}'      => mb_strtolower( $svc_p ),
		] + self::studio_tokens();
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

	/**
	 * The global (context-less) label for `{term}_{form}`.
	 *
	 * Once the term is registered with core's vocabulary registry this is
	 * the registry's answer — the Wording screen's stored word, else Custom
	 * Labels (the registered resolver), else the default — so Booking and
	 * every sibling plugin read the same word. Before registration (or on an
	 * older core without the registry) it is the Custom Labels value, else
	 * the default, exactly as before.
	 */
	private static function resolve( string $key ): string {
		[ $term, $form ] = array_pad( explode( '_', $key, 2 ), 2, 'singular' );

		$vocabulary = '\GatherGrove\Core\Vocabulary\Vocabulary';
		if ( class_exists( $vocabulary ) && $vocabulary::has( $term ) ) {
			$value = trim( 'plural' === $form ? $vocabulary::plural( $term ) : $vocabulary::singular( $term ) );
			if ( '' !== $value ) {
				return $value;
			}
		}

		return self::custom_label( $key );
	}

	/**
	 * The Custom Labels screen's own value for `{term}_{form}`, else the
	 * hardcoded default. Ignores the Wording screen.
	 */
	private static function custom_label( string $key ): string {
		$default = self::default_label( $key );
		$value   = SettingsManager::get( 'general.label_' . $key, $default );
		$value   = is_string( $value ) ? trim( $value ) : '';
		return '' !== $value ? $value : $default;
	}

	/**
	 * Booking's default word for a label key in the SITE LANGUAGE ("Lezione",
	 * "Insegnante" on an Italian site). Before `init` — when the vocabulary
	 * registers and __() would load the text domain too early — it is the
	 * English source string. The English strings stay the registry's
	 * defaults, so nothing changes for an English site.
	 *
	 * @param string $key A DEFAULTS key, e.g. 'instructor_plural'.
	 */
	public static function default_label( string $key ): string {
		$english = self::DEFAULTS[ $key ] ?? '';
		if ( ! function_exists( '__' ) || ! function_exists( 'did_action' ) ) {
			return $english;
		}
		if ( ! did_action( 'init' ) && ! ( function_exists( 'doing_action' ) && doing_action( 'init' ) ) ) {
			return $english;
		}
		switch ( $key ) {
			case 'class_singular':
				return __( 'Class', 'gather-grove-booking' );
			case 'class_plural':
				return __( 'Classes', 'gather-grove-booking' );
			case 'instructor_singular':
				return __( 'Instructor', 'gather-grove-booking' );
			case 'instructor_plural':
				return __( 'Instructors', 'gather-grove-booking' );
			case 'service_singular':
				return __( 'Appointment', 'gather-grove-booking' );
			case 'service_plural':
				return __( 'Appointments', 'gather-grove-booking' );
			case 'studio_singular':
				return __( 'Studio', 'gather-grove-booking' );
			case 'studio_plural':
				return __( 'Studios', 'gather-grove-booking' );
		}
		return $english;
	}

	/**
	 * The word the core Wording screen sets for a Booking term, when it sets
	 * one — '' when the Wording screen leaves the term to Custom Labels.
	 * The Custom Labels screen uses it to say a field is being overridden,
	 * so the two settings never diverge silently. A stored singular with no
	 * stored plural still overrides the plural (core derives it).
	 *
	 * @param string $term 'class', 'instructor' or 'service'.
	 * @param string $form 'singular' or 'plural'.
	 */
	public static function wording_override( string $term, string $form ): string {
		$vocabulary = '\GatherGrove\Core\Vocabulary\Vocabulary';
		$settings   = '\GatherGrove\Core\Settings\SettingsManager';
		if ( ! class_exists( $vocabulary ) || ! class_exists( $settings ) || ! $vocabulary::has( $term ) ) {
			return '';
		}

		$store    = $settings::for( $vocabulary::SETTINGS_PREFIX );
		$singular = trim( (string) $store->get( 'terms.' . $term . '_singular', '' ) );
		$plural   = trim( (string) $store->get( 'terms.' . $term . '_plural', '' ) );
		$stored   = 'plural' === $form ? ( '' !== $plural ? $plural : $singular ) : $singular;
		if ( '' === $stored ) {
			return '';
		}

		return 'plural' === $form ? $vocabulary::plural( $term ) : $vocabulary::singular( $term );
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
