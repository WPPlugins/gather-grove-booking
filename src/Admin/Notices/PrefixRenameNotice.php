<?php
/**
 * Admin notice for the one thing the ggrove_ prefix rename could not fix
 * for the studio automatically.
 *
 * The migration moves every class, instructor, location and term onto the new
 * post-type and taxonomy keys, so the site keeps working. But Elementor stores
 * those same keys INSIDE its own serialized `_elementor_data` — a Theme Builder
 * template's display condition ("show on Class archive"), a Loop Grid's query
 * ("posts of type gg_class"), a nav menu built against the archive. Rewriting
 * another plugin's storage format from ours is a worse risk than the one it
 * solves: the format is Elementor's to change, and a bad rewrite corrupts page
 * layouts rather than merely leaving a stale reference.
 *
 * So we tell the studio instead — but only when there is actually something to
 * tell them. The scan below reads Elementor's meta looking for the old keys and
 * stays silent when it finds none, which is the common case for a site that
 * never built a Theme Builder template. A notice that fires for everyone
 * teaches people to dismiss notices without reading them.
 *
 * The scan looks for the old keys in TWO shapes, in postmeta AND in options.
 * Missing either shape makes the notice claim a clean site that isn't:
 *
 *   1. As a complete quoted string — `"post_type":"gg_class"` in Elementor's
 *      JSON query settings. Quoted, so it can never match a meta key that
 *      legitimately still starts `gg_` (gg_instructor_user_id).
 *   2. As a condition PATH segment — `include/singular/gg_class`,
 *      `include/archive/gg_class_archive`. Here the character before `gg_` is
 *      `/`, not `"`, so shape 1 alone misses EVERY `_elementor_conditions` row
 *      on the site.
 *
 * ...and in `wp_options`, not just postmeta: Elementor Pro keeps the Theme
 * Builder condition INDEX in an option, and SEO plugins keep per-post-type
 * title/meta maps keyed by the post type. Neither lives in postmeta, so a
 * postmeta-only scan reports zero on a site with real work outstanding.
 *
 * Read-only and deliberately approximate: it answers "is there anything here,
 * and roughly how much", which is all the notice claims. `bin/wporg-prefix-
 * rename-fixup.php` is the precise instrument — see docs/upgrade-to-1.85-
 * runbook.md.
 *
 * Owner-level, dismissible for good once actioned (unlike the deliverability
 * notice, which recurs — this one describes a one-time upgrade task).
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Notices;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Upgrader;

final class PrefixRenameNotice {

	/** Set once the studio dismisses; this task never comes back. */
	private const DISMISSED_OPTION = 'gather_grove_prefix_rename_notice_dismissed';

	/**
	 * Caches the scan so we don't run a LIKE over postmeta on every page load.
	 * `_v2` because the cached shape changed from an int to a per-source array;
	 * the old key simply expires unread.
	 */
	private const SCAN_TRANSIENT = 'gather_grove_prefix_rename_leftovers_v2';

	/** The pre-v2 key. Still cleared on dismiss so nothing is left behind. */
	private const SCAN_TRANSIENT_LEGACY = 'gather_grove_prefix_rename_leftovers';

	private const NONCE_ACTION = 'gather_grove_dismiss_prefix_rename_notice';

	/**
	 * Option-name prefixes worth scanning. Third-party namespaces only.
	 *
	 * Ours are deliberately excluded: `gather_grove_*` options legitimately
	 * store `gg_`-prefixed META keys and capabilities, none of which moved, so
	 * including them would make the notice fire on every single site forever.
	 * Kept in step with the allowlist in bin/wporg-prefix-rename-fixup.php.
	 */
	private const OPTION_PREFIXES = array(
		'elementor',
		'seopress',
		'wpseo',
		'rank_math',
		'aioseo',
		'squirrly',
		'slim_seo',
	);

	/** Postmeta keys that can carry a stale reference. */
	private const META_KEYS = array(
		'_elementor_data',
		'_elementor_conditions',
		'_elementor_page_settings',
	);

	public function init(): void {
		add_action( 'admin_notices', [ $this, 'maybe_render' ] );
		add_action( 'admin_init', [ $this, 'handle_dismiss' ] );
	}

	public function maybe_render(): void {
		if ( ! current_user_can( 'gg_manage_settings' ) ) {
			return;
		}

		if ( get_option( self::DISMISSED_OPTION ) ) {
			return;
		}

		// Nothing to say until the migration has actually run.
		if ( ! get_option( 'gather_grove_migration_prefix_rename_v3' ) ) {
			return;
		}

		$counts = self::count_stale_references();

		if ( $counts['posts'] <= 0 && $counts['options'] <= 0 ) {
			return;
		}

		$dismiss_url = wp_nonce_url(
			add_query_arg( 'gather_grove_dismiss_prefix_rename_notice', '1' ),
			self::NONCE_ACTION
		);

		?>
		<div class="notice notice-warning gg-booking-notice">
			<p>
				<strong><?php esc_html_e( 'Gather Grove — a few templates and settings need re-saving', 'gather-grove-booking' ); ?></strong>
			</p>
			<p>
				<?php esc_html_e( 'Your classes, instructors and locations all moved across safely in this update. A few places still point at their old internal names, though — they live inside other plugins\' saved data, where we can\'t safely edit them for you.', 'gather-grove-booking' ); ?>
			</p>
			<p><?php esc_html_e( 'We found:', 'gather-grove-booking' ); ?></p>
			<ul style="list-style:disc;margin-left:22px;">
				<?php if ( $counts['posts'] > 0 ) : ?>
					<li>
						<?php
						printf(
							/* translators: %d: number of Elementor templates or pages still referencing the old keys. */
							esc_html( _n(
								'%d Elementor template or page',
								'%d Elementor templates or pages',
								$counts['posts'],
								'gather-grove-booking'
							) ),
							(int) $counts['posts']
						);
						?>
					</li>
				<?php endif; ?>
				<?php if ( $counts['options'] > 0 ) : ?>
					<li>
						<?php
						printf(
							/* translators: %d: number of saved plugin settings still referencing the old keys. */
							esc_html( _n(
								'%d saved plugin setting (your Theme Builder display conditions, or your SEO plugin\'s per-content-type titles)',
								'%d saved plugin settings (your Theme Builder display conditions, or your SEO plugin\'s per-content-type titles)',
								$counts['options'],
								'gather-grove-booking'
							) ),
							(int) $counts['options']
						);
						?>
					</li>
				<?php endif; ?>
			</ul>
			<p>
				<?php esc_html_e( 'Open each one and re-select or re-save the same option you had before — nothing else changes:', 'gather-grove-booking' ); ?>
			</p>
			<ul style="list-style:disc;margin-left:22px;">
				<li><?php esc_html_e( 'Theme Builder templates — re-pick the display condition (for example "Classes archive"), then update. That also repairs the saved conditions list.', 'gather-grove-booking' ); ?></li>
				<li><?php esc_html_e( 'Loop Grid or Posts widgets — re-pick the source in the query settings.', 'gather-grove-booking' ); ?></li>
				<?php if ( $counts['options'] > 0 ) : ?>
					<li><?php esc_html_e( 'Your SEO plugin — open its title and meta settings and re-save the Classes, Instructors and Locations content types.', 'gather-grove-booking' ); ?></li>
				<?php endif; ?>
				<li><?php esc_html_e( 'Menu items pointing at an archive were updated for you and need no action.', 'gather-grove-booking' ); ?></li>
			</ul>
			<p>
				<a href="<?php echo esc_url( $dismiss_url ); ?>" class="button button-small">
					<?php esc_html_e( 'Done — hide this', 'gather-grove-booking' ); ?>
				</a>
			</p>
		</div>
		<?php
	}

	/**
	 * Builds the "value still names an old key" test as ONE MySQL REGEXP
	 * pattern, bound as a single `%s` value — so the SQL that uses it is a
	 * literal with no assembled clauses.
	 *
	 * Two shapes, because either alone reports a clean site that isn't — see the
	 * file docblock.
	 *
	 * @return string Pattern for `<column> REGEXP %s`.
	 */
	private static function stale_value_pattern(): string {
		// Shape 1 — the key as a complete quoted string. Quoted so we match the
		// key as Elementor stores it, not as a prefix of one of the meta keys
		// that legitimately still start gg_ (gg_instructor_user_id).
		$keys = array_map(
			static fn( string $k ): string => preg_quote( $k, '/' ),
			array_keys( Upgrader::prefix_rename_v3_map() )
		);

		// Shape 2 — the key as an Elementor condition path segment. One
		// alternative covers all 12 keys at once: the segment is our namespace,
		// and it is suffix-agnostic, so it catches `include/archive/
		// gg_class_archive` — the form a right-hand word boundary silently
		// misses. It also cannot match its own fix: a renamed path reads
		// `/ggrove_class`, which contains no `gg_` substring.
		return '"(' . implode( '|', $keys ) . ')"|(include|exclude)/.*/gg_';
	}

	/**
	 * Counts postmeta rows and options still naming a pre-rename key.
	 *
	 * Read-only and deliberately approximate: it answers "is there anything
	 * here, and roughly how much", which is all the notice claims. Cached for a
	 * day so the LIKE scan can't become a per-request cost on a large site.
	 *
	 * @return array{posts:int, options:int}
	 */
	private static function count_stale_references(): array {
		$cached = get_transient( self::SCAN_TRANSIENT );
		if ( is_array( $cached ) && isset( $cached['posts'], $cached['options'] ) ) {
			return [
				'posts'   => (int) $cached['posts'],
				'options' => (int) $cached['options'],
			];
		}

		global $wpdb;

		// --- postmeta -------------------------------------------------------
		// The stale-key test is one REGEXP value, so the statement is a literal.
		$pattern = self::stale_value_pattern();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$posts = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta}
				 WHERE meta_key IN ( %s, %s, %s )
				   AND meta_value REGEXP %s",
				self::META_KEYS[0],
				self::META_KEYS[1],
				self::META_KEYS[2],
				$pattern
			)
		);

		// --- options --------------------------------------------------------
		// Elementor Pro's Theme Builder condition INDEX and SEO plugins' per-
		// post-type title maps live here, not in postmeta. Restricted to
		// third-party namespaces: see OPTION_PREFIXES.
		$name_pattern = '^(' . implode( '|', array_map( static fn( string $p ): string => preg_quote( $p, '/' ), self::OPTION_PREFIXES ) ) . ')';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$options = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->options}
				 WHERE option_name REGEXP %s
				   AND option_value REGEXP %s",
				$name_pattern,
				$pattern
			)
		);

		$counts = [
			'posts'   => $posts,
			'options' => $options,
		];

		set_transient( self::SCAN_TRANSIENT, $counts, DAY_IN_SECONDS );

		return $counts;
	}

	public function handle_dismiss(): void {
		if ( empty( $_GET['gather_grove_dismiss_prefix_rename_notice'] ) ) {
			return;
		}

		check_admin_referer( self::NONCE_ACTION );

		if ( ! current_user_can( 'gg_manage_settings' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'gather-grove-booking' ) );
		}

		update_option( self::DISMISSED_OPTION, '1', false );
		delete_transient( self::SCAN_TRANSIENT );
		delete_transient( self::SCAN_TRANSIENT_LEGACY );

		wp_safe_redirect( remove_query_arg( [ 'gather_grove_dismiss_prefix_rename_notice', '_wpnonce' ] ) );
		exit;
	}
}
