<?php
/**
 * The shared vocabulary — every plugin's studio-facing nouns, one registry.
 *
 * @package GatherGrove\Core\Vocabulary
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Vocabulary;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Core\Settings\SettingsManager;

/**
 * A studio that renames "Instructors" to "Facilitators" means it everywhere —
 * the booking portal, the community room badges, a future course certificate —
 * not just in the plugin that happens to own the setting. This registry is how
 * that works: each plugin REGISTERS the terms it owns (Booking:
 * class/instructor/service; Communities: room/member/campfire), and ANY plugin
 * may READ any registered term. Communities asks for `instructor` and gets
 * "Facilitator" whether or not it knows Booking exists.
 *
 * Resolution order per form (singular/plural):
 *   1. The core-owned stored value (`gg_vocabulary_terms` option — the future
 *      unified vocabulary screen writes here).
 *   2. The registrant's RESOLVER callback — the bridge to wherever that
 *      plugin's existing setting lives. Booking's terms resolve through
 *      LabelHelper's global layer this way, so nothing moves out from under
 *      a studio that already customised labels there.
 *   3. The registered default.
 *   4. Title-cased key (unregistered terms degrade to readable text).
 * The `gather_grove/vocabulary/term` filter runs last — the site-level escape
 * hatch that per-site mu-plugins used to be.
 *
 * **Phrase packs.** Some terms are not nouns but VERB SYSTEMS: a campfire is
 * *lit*, hits *last call*, is *doused*, leaves a *keepsake*. Renaming only the
 * noun yields "Light a Study Hall", so such terms register PACKS — complete,
 * internally-consistent phrase sets — and a studio picks a pack rather than
 * typing free text. The registry stores and serves them (`phrase()` /
 * `active_pack()`); pack selection lives in the same stored option
 * (`{key}_pack`). The default pack is the registrant's own vocabulary and
 * survives unless deliberately changed.
 *
 * **Reach contract (carried over from Booking's LabelHelper — do not
 * rediscover it):** vocabulary applies to studio-facing UI copy, widget
 * output defaults, and email body copy. It deliberately does NOT apply to
 * Elementor widget CONTROL labels or dynamic-tag picker titles (Elementor
 * caches widget definitions; renames orphan saved layouts) nor to CPT
 * registration labels / list-table headers (dev-facing; renaming trips WP
 * internals). Registrants enforce their own reach; this registry only
 * answers questions.
 *
 * All values are Title Case; lowercase at the call site with
 * `mb_strtolower()` when sentence grammar requires it.
 */
final class Vocabulary {

	/**
	 * Registered terms, keyed by term key.
	 *
	 * @var array<string, array{
	 *   plugin: string,
	 *   singular: string,
	 *   plural: string,
	 *   resolver: ?callable,
	 *   packs: array<string, array{label:string, phrases:array<string,string>}>,
	 *   default_pack: string
	 * }>
	 */
	private static array $terms = array();

	private function __construct() {
	}

	/**
	 * Register a plugin's terms. Last registration of a key wins within one
	 * plugin; a key already registered by ANOTHER plugin is left alone (first
	 * owner keeps it — terms are owned nouns, not a commons).
	 *
	 * @param string $plugin Registrant slug (e.g. 'booking').
	 * @param array<string, array{
	 *   singular?: string,
	 *   plural?: string,
	 *   resolver?: callable,
	 *   packs?: array<string, array{label?:string, phrases?:array<string,string>}>,
	 *   default_pack?: string
	 * }> $terms Term definitions keyed by term key.
	 */
	public static function register( string $plugin, array $terms ): void {
		foreach ( $terms as $key => $def ) {
			$key = sanitize_key( (string) $key );
			if ( '' === $key || ! is_array( $def ) ) {
				continue;
			}
			if ( isset( self::$terms[ $key ] ) && self::$terms[ $key ]['plugin'] !== $plugin ) {
				continue;
			}

			$singular = trim( (string) ( $def['singular'] ?? '' ) );
			if ( '' === $singular ) {
				$singular = ucfirst( $key );
			}

			$packs = array();
			foreach ( (array) ( $def['packs'] ?? array() ) as $pack_key => $pack ) {
				$pack_key = sanitize_key( (string) $pack_key );
				if ( '' === $pack_key || ! is_array( $pack ) ) {
					continue;
				}
				$phrases = array();
				foreach ( (array) ( $pack['phrases'] ?? array() ) as $phrase_key => $phrase ) {
					$phrase_key = sanitize_key( (string) $phrase_key );
					if ( '' !== $phrase_key && is_string( $phrase ) ) {
						$phrases[ $phrase_key ] = $phrase;
					}
				}
				$packs[ $pack_key ] = array(
					'label'   => trim( (string) ( $pack['label'] ?? ucfirst( $pack_key ) ) ),
					'phrases' => $phrases,
				);
			}

			$default_pack = sanitize_key( (string) ( $def['default_pack'] ?? '' ) );
			if ( array() !== $packs && ! isset( $packs[ $default_pack ] ) ) {
				$default_pack = (string) array_key_first( $packs );
			}

			self::$terms[ $key ] = array(
				'plugin'       => $plugin,
				'singular'     => $singular,
				'plural'       => trim( (string) ( $def['plural'] ?? '' ) ) !== '' ? trim( (string) $def['plural'] ) : self::pluralize( $singular ),
				'resolver'     => is_callable( $def['resolver'] ?? null ) ? $def['resolver'] : null,
				'packs'        => $packs,
				'default_pack' => $default_pack,
			);
		}
	}

	public static function has( string $key ): bool {
		return isset( self::$terms[ sanitize_key( $key ) ] );
	}

	/**
	 * Every registered term (introspection / the future settings screen).
	 *
	 * @return array<string, array{plugin:string, singular:string, plural:string, packs:array<string, array{label:string, phrases:array<string,string>}>, default_pack:string}>
	 */
	public static function registered(): array {
		$out = array();
		foreach ( self::$terms as $key => $def ) {
			unset( $def['resolver'] );
			$out[ $key ] = $def;
		}
		return $out;
	}

	public static function singular( string $key ): string {
		return self::resolve( $key, 'singular' );
	}

	public static function plural( string $key ): string {
		return self::resolve( $key, 'plural' );
	}

	/**
	 * The active phrase pack's rendering of one phrase (e.g.
	 * `phrase( 'campfire', 'light' )` → "Light a campfire"). Falls back to
	 * the default pack's phrase, then ''.
	 */
	public static function phrase( string $key, string $phrase_key ): string {
		$key        = sanitize_key( $key );
		$phrase_key = sanitize_key( $phrase_key );
		$def        = self::$terms[ $key ] ?? null;
		if ( null === $def || array() === $def['packs'] ) {
			return '';
		}

		$active = self::active_pack( $key );
		$value  = $def['packs'][ $active ]['phrases'][ $phrase_key ]
			?? $def['packs'][ $def['default_pack'] ]['phrases'][ $phrase_key ]
			?? '';

		/**
		 * Site-level phrase override, the pack-aware sibling of the term
		 * filter.
		 *
		 * @param string $value      The resolved phrase.
		 * @param string $key        The term key.
		 * @param string $phrase_key The phrase key inside the pack.
		 * @param string $active     The active pack key.
		 */
		return (string) apply_filters( 'gather_grove/vocabulary/phrase', $value, $key, $phrase_key, $active );
	}

	/**
	 * Which phrase pack is active for a term: stored choice when it names a
	 * registered pack, else the registrant's default.
	 */
	public static function active_pack( string $key ): string {
		$key = sanitize_key( $key );
		$def = self::$terms[ $key ] ?? null;
		if ( null === $def || array() === $def['packs'] ) {
			return '';
		}

		$stored = (string) self::settings()->get( 'terms.' . $key . '_pack', '' );

		return isset( $def['packs'][ $stored ] ) ? $stored : $def['default_pack'];
	}

	/**
	 * Lightweight English pluralizer (consonant+y → -ies; s/x/z/sh/ch/ss →
	 * +es; else +s). Irregulars belong in an explicit registered plural, not
	 * in more rules here.
	 */
	public static function pluralize( string $singular ): string {
		$s = trim( $singular );
		if ( '' === $s ) {
			return '';
		}
		if ( preg_match( '/[^aeiou]y$/i', $s ) ) {
			return substr( $s, 0, -1 ) . 'ies';
		}
		if ( preg_match( '/(s|x|z|sh|ch)$/i', $s ) ) {
			return $s . 'es';
		}
		return $s . 's';
	}

	/**
	 * Tests only — the registry is process-static.
	 */
	public static function reset(): void {
		self::$terms = array();
	}

	private static function resolve( string $key, string $form ): string {
		$key = sanitize_key( $key );
		$def = self::$terms[ $key ] ?? null;

		$value = trim( (string) self::settings()->get( 'terms.' . $key . '_' . $form, '' ) );

		if ( '' === $value && null !== $def && null !== $def['resolver'] ) {
			$value = trim( (string) call_user_func( $def['resolver'], $form ) );
		}

		if ( '' === $value ) {
			$value = null !== $def
				? (string) $def[ $form ]
				: ( 'plural' === $form ? self::pluralize( ucfirst( $key ) ) : ucfirst( $key ) );
		}

		/**
		 * Site-level vocabulary override — the escape hatch that per-site
		 * label mu-plugins used to be.
		 *
		 * @param string $value The resolved Title Case value.
		 * @param string $key   The term key (e.g. 'instructor').
		 * @param string $form  'singular' or 'plural'.
		 */
		return (string) apply_filters( 'gather_grove/vocabulary/term', $value, $key, $form );
	}

	private static function settings(): SettingsManager {
		return SettingsManager::for( 'gg_vocabulary' );
	}
}
