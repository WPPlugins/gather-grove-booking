<?php
declare( strict_types=1 );

namespace GatherGrove\Booking\REST;

defined( 'ABSPATH' ) || exit;

/**
 * RestNamespaceBridge — mirrors Booking's legacy REST namespace to the
 * canonical one per `gather-grove-core/docs/ecosystem-conventions.md` §5.
 *
 * Closes B-3's REST half of the alignment deferral. After this filter
 * is wired every route Booking registers at `gather-grove/v1/*` is
 * also accessible at `gather-grove/booking/v1/*` — the canonical
 * per-plugin sub-namespace the ecosystem-conventions specifies.
 *
 * **How it works.** WordPress's REST server stores routes in a single
 * `$endpoints` array keyed by regex pattern. The `rest_endpoints`
 * filter receives this array after every controller has registered
 * its routes (priority 10 on `rest_api_init`). This class hooks the
 * filter, walks every entry that starts with `/gather-grove/v1/`, and
 * adds a parallel entry keyed `/gather-grove/booking/v1/` pointing
 * to the same handler-args array. WP REST server then matches
 * incoming requests against both patterns.
 *
 * **Why a filter-based bridge over per-controller dual-registration.**
 * The alternative — refactor every `register_rest_route` call across
 * ~15 REST controller files to register at both namespaces — would
 * be a ~60-edit churn that's reviewable only as a single big diff.
 * The filter-based approach is one class, one filter, one hook
 * registration, with the same end-state for callers: routes at both
 * namespaces work identically.
 *
 * **Indexing / discovery completeness.** `gather-grove/v1` appears in
 * WP REST's `/wp-json/` discovery index because the controllers
 * register their routes under that namespace; `gather-grove/booking/v1`
 * does NOT appear in the index (it's added at the endpoints level,
 * not the namespace level). That's an acceptable wart for Session C
 * — actual route access works at both namespaces; index discovery
 * completeness for the canonical namespace is a polish improvement
 * for a follow-up session (would require either adding routes via
 * `register_rest_route()` directly at the canonical namespace OR
 * filtering `rest_index` to add the canonical namespace entry).
 *
 * **Removal path at Booking 2.0.** When B-3's backcompat window
 * closes, sweep the 15 controllers' `NAMESPACE` constants from
 * `'gather-grove/v1'` to `'gather-grove/booking/v1'` in one commit,
 * then delete this class.
 *
 * @package GatherGrove\Booking\REST
 * @since 0.7.77-beta (alignment Session C)
 */

final class RestNamespaceBridge {

	/**
	 * The legacy namespace Booking registers routes under today.
	 * Sourced from `RestApi::NAMESPACE` + the 15 controllers' own
	 * `NAMESPACE` constants which agree on this value.
	 */
	public const LEGACY_NAMESPACE = 'gather-grove/v1';

	/**
	 * The canonical per-plugin sub-namespace from
	 * `gather-grove-core/docs/ecosystem-conventions.md` §5
	 * (`gather-grove/<plugin>/v1`).
	 */
	public const CANONICAL_NAMESPACE = 'gather-grove/booking/v1';

	/**
	 * Wires the filter. Called once from `Plugin::register_hooks()`.
	 */
	public static function register_hooks(): void {
		add_filter( 'rest_endpoints', array( self::class, 'mirror_legacy_to_canonical' ) );
	}

	/**
	 * Walks every legacy-namespace route and adds a parallel
	 * canonical-namespace entry pointing to the same handler array.
	 *
	 * Routes are stored keyed by regex-prefixed path like
	 * `/gather-grove/v1/bookings`. The mirror is a simple
	 * str_replace at the prefix.
	 *
	 * @param array<string, array<int, array<string, mixed>>> $endpoints
	 * @return array<string, array<int, array<string, mixed>>>
	 */
	public static function mirror_legacy_to_canonical( array $endpoints ): array {
		$legacy_prefix    = '/' . self::LEGACY_NAMESPACE . '/';
		$canonical_prefix = '/' . self::CANONICAL_NAMESPACE . '/';

		$mirror = array();
		foreach ( $endpoints as $route => $args ) {
			if ( 0 !== strpos( $route, $legacy_prefix ) ) {
				continue;
			}
			$canonical_route = $canonical_prefix . substr( $route, strlen( $legacy_prefix ) );

			// Don't clobber an existing canonical route (forward
			// compat — a future controller may register under
			// canonical directly).
			if ( isset( $endpoints[ $canonical_route ] ) ) {
				continue;
			}

			$mirror[ $canonical_route ] = $args;
		}

		return $endpoints + $mirror;
	}
}
