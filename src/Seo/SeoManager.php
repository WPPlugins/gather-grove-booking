<?php
/**
 * Outputs noindex/nofollow meta robots tags for URL types that should
 * never be indexed by search engines.
 *
 * Design decisions:
 *   - CPT archives and taxonomy archives are always noindex — they are
 *     thin listing pages superseded by Elementor widgets.
 *   - The public invoice view (/gather-grove-booking/invoice/*) is always
 *     noindex,nofollow — it contains sensitive billing information.
 *   - If a major SEO plugin (Yoast, RankMath, AIOSEO) is active, this
 *     class stays silent on CPT/taxonomy pages and defers to that plugin.
 *     The invoice noindex fires unconditionally regardless of SEO plugins.
 *   - Individual CPT single posts (instructor profiles, class details) are
 *     NOT noindexed here — studios may want them to rank. A future settings
 *     toggle can add per-CPT control.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Seo;

defined( 'ABSPATH' ) || exit;

final class SeoManager {

	/**
	 * Post type slugs whose archives are noindexed.
	 *
	 * @var string[]
	 */
	private const PLUGIN_CPT_ARCHIVES = [
		'ggrove_class',
		'ggrove_instructor',
		'ggrove_location',
		'ggrove_package',
	];

	/**
	 * Taxonomy slugs whose term archives are noindexed.
	 *
	 * @var string[]
	 */
	private const PLUGIN_TAXONOMIES = [
		'ggrove_class_type',
		'ggrove_class_category',
		'ggrove_class_level',
		'ggrove_class_age',
	];

	/**
	 * Registers hooks.
	 */
	public function init(): void {
		add_action( 'wp_head', [ $this, 'maybe_output_noindex' ], 1 );
	}

	/**
	 * Conditionally outputs a meta robots tag for non-indexable URL types.
	 */
	public function maybe_output_noindex(): void {
		// 1. Invoice page — unconditional, even with SEO plugins active.
		if ( '' !== get_query_var( 'gg_invoice_number', '' ) ) {
			echo "\t" . '<meta name="robots" content="noindex,nofollow">' . "\n";
			return;
		}

		// 2. Private class single view (v0.7.63) — unconditional, even with
		// SEO plugins active. The class permalink stays reachable so studios
		// can share invite links, but search engines should never index it.
		if ( is_singular( 'ggrove_class' ) ) {
			$post_id = get_queried_object_id();
			if ( $post_id > 0 && '1' === (string) get_post_meta( $post_id, 'gg_class_is_private', true ) ) {
				echo "\t" . '<meta name="robots" content="noindex,follow">' . "\n";
				return;
			}
		}

		// 3. Defer to major SEO plugins for CPT/taxonomy archive handling.
		if ( defined( 'WPSEO_VERSION' ) || defined( 'RANK_MATH_VERSION' ) || defined( 'AIOSEO_VERSION' ) ) {
			return;
		}

		// 4. CPT archive pages.
		if ( is_post_type_archive( self::PLUGIN_CPT_ARCHIVES ) ) {
			echo "\t" . '<meta name="robots" content="noindex,follow">' . "\n";
			return;
		}

		// 5. Taxonomy archive pages.
		if ( is_tax( self::PLUGIN_TAXONOMIES ) ) {
			echo "\t" . '<meta name="robots" content="noindex,follow">' . "\n";
			return;
		}
	}
}
