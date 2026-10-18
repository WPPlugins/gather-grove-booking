<?php
/**
 * One-click starter page + Theme Builder template importer.
 *
 * Creates the pages a studio needs (Schedule, Book a Class, My Account,
 * Instructor Dashboard, Packages & Memberships, Services, Login, Register,
 * Password Reset) pre-built with Gather Grove Elementor widgets, and the
 * Elementor Theme Builder single templates (Class, Instructor, Service,
 * Location) wired to the ggrove_class / ggrove_instructor / ggrove_service / ggrove_location
 * CPTs. Page URLs are written into general settings so the rest of the plugin
 * can link to them automatically.
 *
 * Existing pages/templates (matched by slug) are reused rather than
 * duplicated — only missing settings URLs are backfilled.
 *
 * Login + Password Reset pages use our own `gg_login` and `gg_password_reset`
 * widgets (added in v0.7.27 and v0.7.30 respectively) so they work without
 *
 * Theme Builder conditions are persisted via
 * `Conditions_Manager::save_conditions()` so the `elementor_pro_theme_builder_conditions`
 * cache option is regenerated atomically — without that, raw
 * `_elementor_conditions` meta writes would not appear in the frontend
 * location resolver.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Utilities\Logger;

final class StarterPageImporter {

	/**
	 * Option flag set by import() when Theme Builder templates were created, so
	 * the next request rebuilds the conditions cache (see import() + rule note).
	 */
	private const CONDITIONS_FLUSH_FLAG = 'gather_grove_starter_conditions_flush_pending';

	/**
	 * Rebuilds the Theme Builder conditions cache on the request AFTER an import,
	 * so freshly-created single/archive templates bind without a manual editor
	 * re-save. No-op unless import() set the flag. Hooked on `wp_loaded` at a
	 * priority after Elementor registers its conditions (so the full condition
	 * tree — including each CPT's lazily-registered archive sub-condition — is
	 * available for the rebuild). Runs on the first admin OR frontend request
	 * after the import, then clears the flag.
	 */
	public static function maybe_flush_theme_conditions(): void {
		if ( ! get_option( self::CONDITIONS_FLUSH_FLAG ) ) {
			return;
		}

		// Clear first so a fatal in the (third-party) regenerate can't wedge
		// every subsequent request into retrying.
		delete_option( self::CONDITIONS_FLUSH_FLAG );

		if ( ! class_exists( '\\ElementorPro\\Modules\\ThemeBuilder\\Module' ) ) {
			return;
		}

		$module = \ElementorPro\Modules\ThemeBuilder\Module::instance();
		if ( ! $module || ! method_exists( $module, 'get_conditions_manager' ) ) {
			return;
		}

		$manager = $module->get_conditions_manager();

		// This runs on the first request after an import — which may well be a
		// visitor's, not an admin's. regenerate() walks every theme-builder
		// document on the site, so a malformed `_elementor_conditions` on a
		// template we did not create would throw here and white-screen that
		// request. The flag is already cleared above, so a failure costs the
		// cache rebuild, not the page.
		try {
			if ( method_exists( $manager, 'register_conditions' ) ) {
				$manager->register_conditions();
			}
			if ( method_exists( $manager, 'get_cache' ) ) {
				$manager->get_cache()->regenerate();
			}
			// Drop the in-memory per-location memo so THIS request's later
			// template resolution re-reads the freshly-rebuilt cache (otherwise
			// the heal only takes effect on the following request).
			if ( method_exists( $manager, 'clear_location_cache' ) ) {
				$manager->clear_location_cache();
			}
		} catch ( \Throwable $e ) {
			Logger::error( 'Starter import: Theme Builder conditions cache rebuild failed.', [
				'error' => $e->getMessage(),
			] );
		}
	}

	/**
	 * True when the stored URL resolves to a currently-published WP page.
	 * Empty / unresolvable / trashed / draft → false, so OnboardingNotice
	 * and DashboardPage re-open the studio-pages step after a studio
	 * deletes the underlying pages without clearing the settings URL.
	 */
	public static function url_points_to_published_page( string $url ): bool {
		if ( '' === trim( $url ) ) {
			return false;
		}
		$post_id = url_to_postid( $url );
		if ( $post_id <= 0 ) {
			return false;
		}
		return 'publish' === get_post_status( $post_id );
	}

	/**
	 * Runs the import.
	 *
	 * @param int  $parent_id   Optional parent page ID for all created pages.
	 *                          Does not apply to Theme Builder templates.
	 * @param bool $create_home When true, also builds the opt-in Home / studio
	 *                          landing page (P10) and sets it as the site's
	 *                          front page — but only if no static front page is
	 *                          already configured (never clobbers an existing
	 *                          homepage). Default false.
	 *
	 * @return array{success:bool, message:string, items:array<int,array<string,mixed>>}
	 */
	public static function import( int $parent_id = 0, bool $create_home = false ): array {
		$items            = [];
		$skipped_messages = [];

		// ── Category A: Regular pages ───────────────────────────────────────
		$pages = [
			[
				'key'          => 'schedule',
				'title'        => __( 'Schedule', 'gather-grove-booking' ),
				'slug'         => 'schedule',
				'template'     => 'elementor_header_footer',
				'setting_key'  => 'general.schedule_page_url',
				'heading'      => __( 'Our Schedule', 'gather-grove-booking' ),
			],
			[
				'key'          => 'booking',
				'title'        => __( 'Book a Class', 'gather-grove-booking' ),
				'slug'         => 'book',
				'template'     => 'elementor_canvas',
				'setting_key'  => 'general.booking_page_url',
				'heading'      => '',
			],
			[
				'key'          => 'my_account',
				'title'        => __( 'My Account', 'gather-grove-booking' ),
				'slug'         => 'my-account',
				'template'     => 'elementor_header_footer',
				'setting_key'  => 'general.my_account_page_url',
				'heading'      => __( 'My Account', 'gather-grove-booking' ),
			],
			[
				'key'          => 'instructor_dashboard',
				'title'        => __( 'My Classes', 'gather-grove-booking' ),
				'slug'         => 'instructor',
				'template'     => 'elementor_header_footer',
				'setting_key'  => 'general.instructor_dashboard_page_url',
				'heading'      => __( 'My Classes', 'gather-grove-booking' ),
			],
			[
				'key'          => 'memberships',
				'title'        => __( 'Packages & Memberships', 'gather-grove-booking' ),
				'slug'         => 'memberships',
				'template'     => 'elementor_header_footer',
				'setting_key'  => 'general.memberships_page_url',
				'heading'      => __( 'Packages & Memberships', 'gather-grove-booking' ),
			],
			[
				// Services front door (Modal Arc PR-C). Slug is /appointments/,
				// NOT /services/ — the bare /services/ belongs to the ggrove_service
				// CPT archive (kept for loop grids / Theme Builder, consistent
				// with /classes/ + /locations/), so a page there would be
				// shadowed by the archive. /appointments/ parallels /schedule/ +
				// /book/ (functional pages get distinct slugs). See rule 147.
				'key'          => 'services',
				'title'        => __( 'Services', 'gather-grove-booking' ),
				'slug'         => 'appointments',
				'template'     => 'elementor_header_footer',
				'setting_key'  => 'general.services_page_url',
				'heading'      => __( 'Our Services', 'gather-grove-booking' ),
			],
			[
				'key'          => 'login',
				'title'        => __( 'Login', 'gather-grove-booking' ),
				'slug'         => 'login',
				'template'     => 'elementor_header_footer',
				'setting_key'  => 'general.login_page_url',
				'heading'      => __( 'Welcome Back', 'gather-grove-booking' ),
			],
			[
				// Register front door — the SAME LoginWidget, pre-set to the
				// Register panel (default_view=register). Visitors can switch
				// back to Log In in place, so /login/ and /register/ are two
				// entry points into one widget rather than two widgets.
				'key'          => 'register',
				'title'        => __( 'Register', 'gather-grove-booking' ),
				'slug'         => 'register',
				'template'     => 'elementor_header_footer',
				'setting_key'  => 'general.register_page_url',
				'heading'      => __( 'Create Your Account', 'gather-grove-booking' ),
			],
			[
				'key'          => 'password_reset',
				'title'        => __( 'Password Reset', 'gather-grove-booking' ),
				'slug'         => 'password-reset',
				'template'     => 'elementor_header_footer',
				'setting_key'  => 'general.password_reset_page_url',
				'heading'      => '',
			],
		];

		// Without Elementor (works without Elementor, 1.252.0) each page is a
		// classic page whose content is the matching shortcode — it renders on
		// any theme or builder (WPBakery, Gutenberg, Divi) — instead of an
		// `_elementor_data` tree nothing would draw.
		$classic = ! self::uses_elementor();

		foreach ( $pages as $p ) {
			if ( $classic ) {
				$content = self::classic_page_content( $p['key'] );
				if ( '' === $content ) {
					// This build has no shortcode for the page (e.g. the shop).
					continue;
				}
				$result = self::create_or_get_classic_page( $p['key'], $p['title'], $p['slug'], $content, $parent_id );
			} else {
				$elements = self::get_page_elements( $p['key'], $p['heading'] );
				$result   = self::create_or_get_page( $p['key'], $p['title'], $p['slug'], $p['template'], $elements, $parent_id );
			}

			// Always write the settings URL — fills in a missing key even
			// when the page already existed so stale/empty settings get
			// backfilled from existing pages on re-import.
			SettingsManager::set( $p['setting_key'], get_permalink( $result['id'] ) );

			// Mark the page with its starter-key so the body_class filter
			// in Frontend::add_starter_page_body_class can detect it on
			// every render and apply the card chrome via CSS. Bypasses
			// Elementor container's `css_classes` field which silently
			// dropped our class on nested containers (Elementor's frontend
			// renderer doesn't honor it for inner containers reliably).
			update_post_meta( $result['id'], '_gg_starter_page_key', $p['key'] );

			$items[] = [
				'key'      => $p['key'],
				'type'     => 'page',
				'id'       => $result['id'],
				'title'    => $p['title'],
				'url'      => get_permalink( $result['id'] ),
				'edit_url' => get_edit_post_link( $result['id'], 'raw' ),
				'status'   => $result['created'] ? 'created' : 'existing',
			];
		}

		// ── Category A2: Opt-in Home / studio landing page (P10) ───────────
		// Built only when the studio ticks the importer checkbox. Reuses the
		// leveled-up scaffold builders (hero / widget sections / CTA band) so it
		
		// page ONLY when no static front page is already configured — a "posts"
		// (blog) front page is safe to take over; a configured static homepage
		// is left untouched (decision §8.3 / P10).
		if ( $create_home && $classic ) {
			// The landing page is an Elementor layout; with Elementor absent
			// the studio's own theme / builder home page stays as it is.
			$items[]            = [
				'key'    => 'home',
				'type'   => 'page',
				'title'  => __( 'Home', 'gather-grove-booking' ),
				'status' => 'skipped',
				'reason' => __( 'The starter home page is built with Elementor. Your own home page is left as it is.', 'gather-grove-booking' ),
			];
			$skipped_messages[] = __( 'Home', 'gather-grove-booking' );
		} elseif ( $create_home ) {
			$home_elements = self::get_home_page_elements();
			// Home is created at ROOT level regardless of the parent selector —
			// it's the site's front page, so nesting it under another page (e.g.
			// /booking/home) would be wrong. The parent only groups the
			// functional pages (schedule/book/etc.).
			$home_result   = self::create_or_get_page(
				'home',
				__( 'Home', 'gather-grove-booking' ),
				'home',
				'elementor_header_footer',
				$home_elements,
				0
			);

			if ( $home_result['id'] > 0 ) {
				SettingsManager::set( 'general.home_page_url', get_permalink( $home_result['id'] ) );
				update_post_meta( $home_result['id'], '_gg_starter_page_key', 'home' );

				$has_static_front = ( 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) > 0 );
				if ( ! $has_static_front ) {
					update_option( 'show_on_front', 'page' );
					update_option( 'page_on_front', $home_result['id'] );
				}

				$items[] = [
					'key'      => 'home',
					'type'     => 'page',
					'id'       => $home_result['id'],
					'title'    => __( 'Home', 'gather-grove-booking' ),
					'url'      => get_permalink( $home_result['id'] ),
					'edit_url' => get_edit_post_link( $home_result['id'], 'raw' ),
					'status'   => $home_result['created'] ? 'created' : 'existing',
				];
			}
		}

		// ── Category B: Theme Builder templates ────────────────────────────
		// Three kinds, distinguished by `type`:
		//   - 'single'    — a CPT single template (hero + the entity's display
		//                   surface). Condition: singular/{cpt}.
		//   - 'loop-item' — an Elementor Loop document that renders ONE card;
		//                   referenced by an archive's loop-grid via template_id.
		//                   No Theme Builder condition (it's not location-resolved).
		//                   Created BEFORE the archive that references it.
		//   - 'archive'   — a CPT archive template (hero + a loop-grid bound to
		//                   the loop item named by `loop_item_key`). Condition:
		//                   archive/{cpt}_archive — only registers when the CPT
		//                   has an archive (the ggrove_instructor has_archive flip is
		//                   this rev's prerequisite, §8.1).
		$templates = [
			[ 'key' => 'class_template',      'title' => __( 'Class — Default', 'gather-grove-booking' ),                'slug' => 'gg-booking-tmpl-class',            'cpt' => 'ggrove_class',      'type' => 'single' ],
			[ 'key' => 'instructor_template', 'title' => __( 'Instructor Profile — Default', 'gather-grove-booking' ),   'slug' => 'gg-booking-tmpl-instructor',       'cpt' => 'ggrove_instructor', 'type' => 'single' ],
			[ 'key' => 'service_template',    'title' => __( 'Service — Default', 'gather-grove-booking' ),              'slug' => 'gg-booking-tmpl-service',          'cpt' => 'ggrove_service',    'type' => 'single' ],
			[ 'key' => 'location_template',   'title' => __( 'Location — Default', 'gather-grove-booking' ),             'slug' => 'gg-booking-tmpl-location',         'cpt' => 'ggrove_location',   'type' => 'single' ],
			[ 'key' => 'room_template',       'title' => __( 'Room — Default', 'gather-grove-booking' ),                'slug' => 'gg-booking-tmpl-room',             'cpt' => 'ggrove_room',       'type' => 'single' ],
			// Loop items first — archives below reference them by the created ID.
			[ 'key' => 'class_loop_item',      'title' => __( 'Class Card — Loop Item', 'gather-grove-booking' ),        'slug' => 'gg-booking-loop-class',            'cpt' => 'ggrove_class',      'type' => 'loop-item' ],
			[ 'key' => 'instructor_loop_item', 'title' => __( 'Instructor Card — Loop Item', 'gather-grove-booking' ),   'slug' => 'gg-booking-loop-instructor',       'cpt' => 'ggrove_instructor', 'type' => 'loop-item' ],
			[ 'key' => 'location_loop_item',   'title' => __( 'Location Card — Loop Item', 'gather-grove-booking' ),     'slug' => 'gg-booking-loop-location',         'cpt' => 'ggrove_location',   'type' => 'loop-item' ],
			[ 'key' => 'room_loop_item',       'title' => __( 'Room Card — Loop Item', 'gather-grove-booking' ),         'slug' => 'gg-booking-loop-room',             'cpt' => 'ggrove_room',       'type' => 'loop-item' ],
			// Archives.
			[ 'key' => 'class_archive',      'title' => __( 'Classes — Archive', 'gather-grove-booking' ),               'slug' => 'gg-booking-tmpl-class-archive',    'cpt' => 'ggrove_class',      'type' => 'archive', 'loop_item_key' => 'class_loop_item' ],
			[ 'key' => 'instructor_archive', 'title' => __( 'Our Team — Archive', 'gather-grove-booking' ),              'slug' => 'gg-booking-tmpl-instructor-archive', 'cpt' => 'ggrove_instructor', 'type' => 'archive', 'loop_item_key' => 'instructor_loop_item' ],
			[ 'key' => 'location_archive',   'title' => __( 'Locations — Archive', 'gather-grove-booking' ),             'slug' => 'gg-booking-tmpl-location-archive', 'cpt' => 'ggrove_location',   'type' => 'archive', 'loop_item_key' => 'location_loop_item' ],
			[ 'key' => 'room_archive',       'title' => __( 'Rooms — Archive', 'gather-grove-booking' ),                 'slug' => 'gg-booking-tmpl-room-archive',     'cpt' => 'ggrove_room',       'type' => 'archive', 'loop_item_key' => 'room_loop_item' ],
		];

		$created_template_conditions = [];
		$template_ids_by_key         = [];
		$condition_failures          = [];

		foreach ( $templates as $t ) {
			// Theme Builder templates (incl. loop items + archives) require
			// Elementor Pro. Without it the posts would be created but never
			// render — skip and surface a note. Loop items are internal
			// plumbing, so don't add a user-facing skipped line for them (the
			// archive line conveys the same thing).
			if ( ! defined( 'ELEMENTOR_PRO_VERSION' ) ) {
				if ( 'loop-item' !== $t['type'] ) {
					$items[] = [
						'key'    => $t['key'],
						'type'   => 'template',
						'title'  => $t['title'],
						'status' => 'skipped',
						'reason' => $classic
							? __( 'Class, instructor and location pages use your theme’s layout (these templates need Elementor Pro’s Theme Builder).', 'gather-grove-booking' )
							: __( 'Elementor Pro is required for Theme Builder templates.', 'gather-grove-booking' ),
					];
					$skipped_messages[] = $t['title'];
				}
				continue;
			}

			// Build the element tree per kind.
			if ( 'archive' === $t['type'] ) {
				$loop_item_id = (int) ( $template_ids_by_key[ $t['loop_item_key'] ] ?? 0 );
				$elements     = self::get_archive_template_elements( $t['cpt'], $loop_item_id );
			} elseif ( 'loop-item' === $t['type'] ) {
				$elements = self::get_loop_item_elements( $t['cpt'] );
			} else {
				$elements = self::get_template_elements( $t['key'] );
			}

			$result                            = self::create_or_get_template( $t['key'], $t['title'], $t['slug'], $t['cpt'], $t['type'], $elements );
			$template_ids_by_key[ $t['key'] ]  = $result['id'];

			// Loop items don't get a condition (referenced by id) and aren't
			// surfaced in the result list — they're invisible plumbing.
			if ( 'loop-item' === $t['type'] ) {
				continue;
			}

			// Newly created templates always need their condition written.
			// So do templates that already exist but carry no usable one —
			// otherwise a run that failed part-way through the conditions
			// block below could never be repaired by re-importing: the second
			// run resolves every template as `created => false` and skips the
			// write, leaving them on disk but bound to nothing. Re-asserting a
			// condition that is already correct is idempotent.
			if ( $result['created'] || ! self::template_has_conditions( $result['id'] ) ) {
				$created_template_conditions[] = [
					'id'   => $result['id'],
					'cpt'  => $t['cpt'],
					'type' => $t['type'],
				];
			}

			$items[] = [
				'key'      => $t['key'],
				'type'     => 'template',
				'id'       => $result['id'],
				'title'    => $t['title'],
				'edit_url' => get_edit_post_link( $result['id'], 'raw' ),
				'status'   => $result['created'] ? 'created' : 'existing',
				'cpt'      => $t['cpt'],
			];
		}

		// Persist conditions via the Theme Builder's own manager so the
		// conditions-cache option is regenerated. Raw meta writes alone would be
		// invisible to the frontend resolver. Single templates → singular/{cpt};
		// archive templates → archive/{cpt}_archive.
		//
		// IMPORTANT — the conditions cache must be rebuilt AFTER the full
		// condition tree is registered, or freshly-created templates silently
		// fail to bind until a studio opens each one and re-saves its display
		// conditions in the editor (the symptom that prompted this fix). Two
		// load-bearing steps the per-template save_conditions() doesn't
		// guarantee on its own during an import request:
		//   1. flush_rewrite_rules() — so a just-enabled CPT archive (the
		//      ggrove_instructor has_archive flip) is routable and its archive
		//      sub-condition (`gg_instructor_archive`) registers.
		//   2. register_conditions() BEFORE a final get_cache()->regenerate() —
		//      builds the archive/singular condition tree so every saved
		//      condition validates and lands in the cache. Without the explicit
		//      pre-registration the archive conditions were dropped from the
		//      cache (single conditions happened to survive, hence the
		//      inconsistency).
		if ( ! empty( $created_template_conditions ) && class_exists( '\\ElementorPro\\Modules\\ThemeBuilder\\Module' ) ) {
			$module = \ElementorPro\Modules\ThemeBuilder\Module::instance();
			if ( $module && method_exists( $module, 'get_conditions_manager' ) ) {
				flush_rewrite_rules( false );

				$manager = $module->get_conditions_manager();
				foreach ( $created_template_conditions as $entry ) {
					$condition = 'archive' === $entry['type']
						? [ 'include', 'archive', $entry['cpt'] . '_archive' ]
						: [ 'include', 'singular', $entry['cpt'] ];

					// Elementor's save_conditions() regenerates the conditions
					// cache, and that walks EVERY theme-builder document on the
					// site — including ones we did not create. A single
					// malformed `_elementor_conditions` anywhere (a
					// double-serialized value reads back as a string where
					// Conditions_Cache::add() type-hints an array) throws a
					// TypeError that took down the whole import: pages and
					// templates were already on disk, but the nav menu step
					// never ran and the remaining templates never got their
					// conditions. A studio's own hand-built header is not
					// something we control, so one bad document must not cost
					// them the import. Record and carry on; the next run heals
					// the skipped ones via template_has_conditions() above.
					try {
						$manager->save_conditions( $entry['id'], [ $condition ] );
					} catch ( \Throwable $e ) {
						$condition_failures[] = $entry['id'];
						Logger::error( 'Starter import: could not save Theme Builder conditions.', [
							'template_id' => $entry['id'],
							'cpt'         => $entry['cpt'],
							'type'        => $entry['type'],
							'error'       => $e->getMessage(),
						] );
					}
				}

				// Defer the authoritative cache rebuild to the NEXT request.
				// Regenerating in the SAME request that creates the templates
				// drops the archive conditions: Elementor registers a CPT's
				// archive sub-condition (`gg_class_archive`) lazily, and that
				// registration isn't complete during the creation request — so
				// only the `singular` conditions survive the rebuild (the exact
				// symptom that forced studios to open each template and re-save
				// its display conditions by hand). A fresh request registers the
				// full tree cleanly, so `maybe_flush_theme_conditions()` (hooked
				// on the next `wp_loaded`) does the register + regenerate then.
				update_option( self::CONDITIONS_FLUSH_FLAG, 1, false );
			}
		}

		// ── Category C: Starter navigation menu (M1) ───────────────────────
		// Always attempted (not opt-in). Idempotent + non-destructive: skips
		// entirely when a menu by our name already exists, so a studio's edits
		// to it are never clobbered on re-import.
		$nav_result = self::create_or_get_nav_menu();
		if ( null !== $nav_result ) {
			$items[] = [
				'key'    => 'nav_menu',
				'type'   => 'menu',
				'title'  => __( 'Navigation menu', 'gather-grove-booking' ),
				'status' => $nav_result['created'] ? 'created' : 'existing',
			];
		}

		// Summary message.
		$created_count = count( array_filter( $items, static fn( $i ) => 'created' === ( $i['status'] ?? '' ) ) );
		if ( 0 === $created_count ) {
			$message = __( 'All pages and templates already exist. Any missing URLs have been written to Settings.', 'gather-grove-booking' );
		} else {
			$message = sprintf(
				/* translators: %d: count of created items */
				_n( '%d item created.', '%d items created.', $created_count, 'gather-grove-booking' ),
				$created_count
			);
		}

		if ( ! empty( $skipped_messages ) ) {
			$message .= ' ' . sprintf(
				/* translators: %s: comma-separated list of skipped item titles */
				__( 'Skipped: %s.', 'gather-grove-booking' ),
				implode( ', ', $skipped_messages )
			);
		}

		// Conditions that could not be saved leave a template on disk bound to
		// nothing, which looks like "the template does not work" rather than
		// "another template on this site is corrupt". Say so plainly — and say
		// that re-running fixes it, because now it does.
		if ( ! empty( $condition_failures ) ) {
			$message .= ' ' . sprintf(
				/* translators: %d: number of templates whose display conditions could not be saved */
				_n(
					'%d template was created but its display conditions could not be saved — another Elementor template on this site has corrupt condition data. Check the error log, then run the import again.',
					'%d templates were created but their display conditions could not be saved — another Elementor template on this site has corrupt condition data. Check the error log, then run the import again.',
					count( $condition_failures ),
					'gather-grove-booking'
				),
				count( $condition_failures )
			);
		}

		return [
			'success' => true,
			'message' => $message,
			'items'   => $items,
		];
	}

	/**
	 * Finds an existing starter page by its `_gg_starter_page_key` meta,
	 * regardless of parent or slug. Excludes trashed pages so a deliberately
	 * deleted starter page is recreated on re-import.
	 */
	private static function find_starter_page_by_key( string $key ): ?\WP_Post {
		$pages = get_posts( [
			'post_type'        => 'page',
			'post_status'      => [ 'publish', 'draft', 'pending', 'private', 'future' ],
			'meta_key'         => '_gg_starter_page_key',
			'meta_value'       => $key,
			'numberposts'      => 1,
			'orderby'          => 'ID',
			'order'            => 'ASC',
		] );

		return $pages[0] ?? null;
	}

	/**
	 * Finds an existing importer-created Theme Builder template by its
	 * `_gg_starter_template_key` meta. Excludes trashed templates so a
	 * deliberately deleted default is recreated on re-import.
	 *
	 * Keyed by the unique template key (class_template, class_archive,
	 * class_loop_item, …) rather than the CPT — multiple templates now share a
	 * CPT (a single + a loop-item + an archive all bind to ggrove_class), so a
	 * CPT-keyed lookup would collide. Legacy templates created before this key
	 * was introduced carry only `_gg_starter_template_cpt`; they're caught by
	 * the slug fallback in create_or_get_template() (their slugs are stable) and
	 * backfilled with the key meta there.
	 */
	private static function find_starter_template_by_key( string $key ): ?\WP_Post {
		$templates = get_posts( [
			'post_type'        => 'elementor_library',
			'post_status'      => [ 'publish', 'draft', 'pending', 'private', 'future' ],
			'meta_key'         => '_gg_starter_template_key',
			'meta_value'       => $key,
			'numberposts'      => 1,
			'orderby'          => 'ID',
			'order'            => 'ASC',
		] );

		return $templates[0] ?? null;
	}

	/**
	 * Whether a Theme Builder template already carries a usable display
	 * condition. "Usable" means a non-empty ARRAY: Elementor stores conditions
	 * as an array of `include/...` strings, and a value that reads back as a
	 * string is the double-serialization corruption that breaks the conditions
	 * cache — treat it as absent so the import rewrites it cleanly.
	 */
	private static function template_has_conditions( int $template_id ): bool {
		if ( $template_id <= 0 ) {
			return false;
		}
		$conditions = get_post_meta( $template_id, '_elementor_conditions', true );

		return is_array( $conditions ) && ! empty( $conditions );
	}

	/**
	 * Creates a page if no matching starter page exists (resolved by
	 * `_gg_starter_page_key` meta, then bare slug), or returns the existing
	 * page's ID untouched.
	 *
	 * @return array{id:int, created:bool}
	 */
	private static function create_or_get_page( string $key, string $title, string $slug, string $template, array $elements, int $parent_id ): array {
		// Resolve an existing starter page by its `_gg_starter_page_key` meta
		// FIRST — parent-independent and slug-drift-proof. The legacy
		// get_page_by_path() slug lookup only matched TOP-LEVEL pages, so
		// running the importer with a parent (pages nested under e.g. /demo/)
		// never found them and created `-2` duplicates. The meta is written by
		// import() on every created page, so re-runs always find the originals.
		$existing = self::find_starter_page_by_key( $key );
		if ( $existing instanceof \WP_Post ) {
			return [ 'id' => (int) $existing->ID, 'created' => false ];
		}

		// Fallback: bare-slug path lookup. Covers pre-meta installs and a page
		// a studio hand-created at the canonical top-level slug before running
		// the importer.
		$by_path = get_page_by_path( $slug, OBJECT, 'page' );
		if ( $by_path instanceof \WP_Post ) {
			return [ 'id' => (int) $by_path->ID, 'created' => false ];
		}

		$post_id = wp_insert_post( [
			'post_title'   => $title,
			'post_name'    => $slug,
			'post_status'  => 'publish',
			'post_type'    => 'page',
			'post_parent'  => $parent_id,
			'post_content' => '',
		] );

		if ( ! $post_id || is_wp_error( $post_id ) ) {
			return [ 'id' => 0, 'created' => false ];
		}

		update_post_meta( $post_id, '_wp_page_template', $template );
		self::write_elementor_data( (int) $post_id, $elements, 'wp-page' );

		return [ 'id' => (int) $post_id, 'created' => true ];
	}

	/**
	 * Whether the pages should be built with Elementor (it is active) or as
	 * classic shortcode pages.
	 */
	public static function uses_elementor(): bool {
		return (bool) did_action( 'elementor/loaded' );
	}

	/**
	 * The classic-page body for a starter page: the shortcode(s) that draw it.
	 * '' when this build has no shortcode for that page.
	 */
	public static function classic_page_content( string $key ): string {
		$map = [
			'schedule'             => [ 'gather_grove_schedule', '[gather_grove_schedule view="calendar" align="wide"]' ],
			'booking'              => [ 'gather_grove_booking_form', '[gather_grove_booking_form]' ],
			'my_account'           => [ 'gather_grove_account', '[gather_grove_account align="wide"]' ],
			'instructor_dashboard' => [ 'gather_grove_instructor_dashboard', '[gather_grove_instructor_dashboard align="wide"]' ],
			'memberships'          => [ 'gather_grove_package_shop', '[gather_grove_package_shop align="wide"]' ],
			'services'             => [ 'gather_grove_services', '[gather_grove_services align="wide"]' ],
			'login'                => [ 'gather_grove_login', '[gather_grove_login mode="inline" show_signup="yes"]' ],
			'register'             => [ 'gather_grove_login', '[gather_grove_login mode="inline" show_signup="yes" start_on="register"]' ],
			'password_reset'       => [ 'gather_grove_password_reset', '[gather_grove_password_reset]' ],
		];
		if ( ! isset( $map[ $key ] ) || ! shortcode_exists( $map[ $key ][0] ) ) {
			return '';
		}
		return $map[ $key ][1];
	}

	/**
	 * A classic (non-Elementor) starter page holding a shortcode. Finds an
	 * existing starter page exactly as {@see create_or_get_page()} does.
	 *
	 * @return array{id:int, created:bool}
	 */
	private static function create_or_get_classic_page( string $key, string $title, string $slug, string $content, int $parent_id ): array {
		$existing = self::find_starter_page_by_key( $key );
		if ( $existing instanceof \WP_Post ) {
			return [ 'id' => (int) $existing->ID, 'created' => false ];
		}
		$by_path = get_page_by_path( $slug, OBJECT, 'page' );
		if ( $by_path instanceof \WP_Post ) {
			return [ 'id' => (int) $by_path->ID, 'created' => false ];
		}

		$post_id = wp_insert_post( [
			'post_title'   => $title,
			'post_name'    => $slug,
			'post_status'  => 'publish',
			'post_type'    => 'page',
			'post_parent'  => $parent_id,
			'post_content' => $content,
		] );

		if ( ! $post_id || is_wp_error( $post_id ) ) {
			return [ 'id' => 0, 'created' => false ];
		}

		return [ 'id' => (int) $post_id, 'created' => true ];
	}

	/**
	 * Maps an importer template `type` to the Elementor `_elementor_template_type`
	 * the document system expects: single → 'single-post', archive → 'archive',
	 * loop-item → 'loop-item' (the Loop Builder document type the loop-grid's
	 * template_id resolves against). Unknown types fall back to 'single-post'.
	 */
	private static function elementor_template_type_for( string $type ): string {
		return match ( $type ) {
			'archive'   => 'archive',
			'loop-item' => 'loop-item',
			default     => 'single-post',
		};
	}

	/**
	 * Creates a Theme Builder template (single / archive / loop-item) if no
	 * matching importer-created template exists, or returns the existing one's
	 * ID untouched.
	 *
	 * @param string $key      Unique template key (also the dedup marker).
	 * @param string $type     'single' | 'archive' | 'loop-item'.
	 * @return array{id:int, created:bool}
	 */
	private static function create_or_get_template( string $key, string $title, string $slug, string $cpt, string $type, array $elements ): array {
		// Resolve an existing importer-created template by its
		// `_gg_starter_template_key` meta first (unique per template; a CPT now
		// backs multiple templates). Only matches templates THIS importer made —
		// a studio's own custom CPT template (no meta) is never reused or
		// clobbered. A deliberately-trashed default is excluded by the finder's
		// status filter, so it gets cleanly recreated.
		$existing = self::find_starter_template_by_key( $key );
		if ( $existing instanceof \WP_Post ) {
			return [ 'id' => (int) $existing->ID, 'created' => false ];
		}

		// Fallback: bare-slug path lookup. Catches LEGACY templates created
		// before the key meta existed (their slugs are stable) and a studio's
		// hand-created template at the canonical slug. Skip a trashed match so a
		// deliberately-deleted default is recreated (mirrors the key finder's
		// status filter). When reused, backfill the key meta so the next run
		// resolves by key directly.
		$by_path = get_page_by_path( $slug, OBJECT, 'elementor_library' );
		if ( $by_path instanceof \WP_Post && 'trash' !== $by_path->post_status ) {
			update_post_meta( (int) $by_path->ID, '_gg_starter_template_key', $key );
			return [ 'id' => (int) $by_path->ID, 'created' => false ];
		}

		$post_id = wp_insert_post( [
			'post_title'   => $title,
			'post_name'    => $slug,
			'post_status'  => 'publish',
			'post_type'    => 'elementor_library',
			'post_content' => '',
		] );

		if ( ! $post_id || is_wp_error( $post_id ) ) {
			return [ 'id' => 0, 'created' => false ];
		}

		self::write_elementor_data( (int) $post_id, $elements, self::elementor_template_type_for( $type ) );

		// Conditions written separately via Conditions_Manager::save_conditions()
		// in import() so the cache option is regenerated. The key is the dedup
		// marker; the cpt meta is kept for back-compat with prior readers.
		update_post_meta( $post_id, '_gg_starter_template_key', $key );
		update_post_meta( $post_id, '_gg_starter_template_cpt', $cpt );

		return [ 'id' => (int) $post_id, 'created' => true ];
	}

	/**
	 * Writes the Elementor meta required to render a page or template.
	 *
	 * @param int    $post_id       Target post.
	 * @param array  $elements      Element tree (container → widgets).
	 * @param string $template_type 'wp-page' for regular pages; 'single-post' /
	 *                              'archive' / 'loop-item' for Theme Builder
	 *                              documents (see elementor_template_type_for()).
	 */
	private static function write_elementor_data( int $post_id, array $elements, string $template_type ): void {
		update_post_meta( $post_id, '_elementor_edit_mode', 'builder' );
		update_post_meta( $post_id, '_elementor_template_type', $template_type );
		update_post_meta(
			$post_id,
			'_elementor_version',
			defined( 'ELEMENTOR_VERSION' ) ? ELEMENTOR_VERSION : '3.0.0'
		);
		update_post_meta(
			$post_id,
			'_elementor_data',
			wp_slash( (string) wp_json_encode( $elements ) )
		);
	}

	/**
	 * Page keys that get wrapped in a styled card.
	 *
	 * Decision driven by the v0.7.111 widget audit (`docs/modal-arc-plan.md`
	 * for the broader UX context). Per the audit:
	 *   - Form widgets (Book a Class, Login, Password Reset) BENEFIT from
	 *     a wrapping card — they're minimal-chrome forms that read as a
	 *     focused panel when boxed.
	 *   - Content widgets (Schedule, My Account, Instructor Dashboard,
	 *     Memberships) are SELF-CONTAINED — they render their own card
	 *     subcomponents (booking-card, session-card, package-card, etc.)
	 *     which get visually flattened when wrapped in another card.
	 *     They render directly on the page background instead.
	 *
	 * All carded pages use the 'narrow' width variant (cards stay
	 * focused). The wide/medium variants in the CSS are kept as
	 * future-proof tokens but no page consumes them today.
	 */
	private const CARDED_PAGES = [
		'booking',
		'login',
		'register',
		'password_reset',
	];

	/**
	 * Public-facing pages that ship a full launch-ready scaffold (hero band
	 * → context strip → the functional widget → supporting band → CTA band)
	 * rather than the lean heading-plus-widget layout. These three are the
	 * studio's marketing-adjacent surfaces where a hero pays off; the
	 * functional surfaces (Book, dashboards, auth) stay deliberately lean
	 * (spec §7.1 / design principle: don't decorate a booking form).
	 *
	 * baked at import time from branding settings (rule 146) and all chrome
	 * is token-driven CSS keyed off the `gg-starter-*` classes — never inline
	 * Builder templates instead).
	 */
	private const LEVELED_UP_PAGES = [
		'schedule',
		'memberships',
		'services',
	];

	/**
	 * Returns the element tree for one of the seven regular pages.
	 *
	 * Layout (v0.7.111): two-mode based on widget self-containment.
	 *
	 *   ── Carded mode (forms: Booking, Login, Password Reset):
	 *       outer container (60/80 padding) → heading → card → widget
	 *
	 *   ── Bare mode (content widgets: Schedule, My Account, Instructor
	 *       Dashboard, Packages & Memberships):
	 *       outer container (60/80 padding) → heading → widget
	 *
	 * Self-contained widgets render their own card-like subcomponents
	 * (booking-card, session-card, package-card, etc.) which read more
	 * clearly against the cream page background than against a white
	 * outer card. Forms have minimal chrome of their own, so a wrapping
	 * card provides the focal frame they need.
	 *
	 * Studios can edit either mode in Elementor after import — both are
	 * native Elementor containers.
	 */
	private static function get_page_elements( string $key, string $heading_text ): array {
		// Public-facing pages get the full launch-ready scaffold (hero +
		// supporting bands). Isolated in its own builder so the lean pages
		// below stay byte-for-byte unchanged.
		if ( in_array( $key, self::LEVELED_UP_PAGES, true ) ) {
			return self::get_leveled_up_page_elements( $key );
		}

		// Inner-card children — the actual widget for this page.
		$card_children = [];

		switch ( $key ) {
			case 'schedule':
				$card_children[] = self::widget( 'gg_schedule', [ 'view_mode' => 'calendar' ] );
				break;

			case 'booking':
				$card_children[] = self::widget( 'gg_booking_form' );
				break;

			case 'my_account':
				$card_children[] = self::widget( 'gg_client_dashboard' );
				break;

			case 'instructor_dashboard':
				$card_children[] = self::widget( 'gg_instructor_dashboard' );
				break;

			case 'memberships':
				$card_children[] = self::widget( 'gg_package_shop' );
				break;

			case 'services':
				// Two widgets compose via the event bus (rule 147): the
				// showcase renders the service cards; the appointment widget
				// in MODAL-HOST mode (no service pinned) is the hidden host
				// that catches a card click and opens the booking popup.
				// Both are self-contained / invisible, so neither is carded.
				$card_children[] = self::widget( 'gg_services_showcase', [
					'display_mode' => 'grid',
					'source'       => 'all',
				] );
				$card_children[] = self::widget( 'gg_appointment_booking', [
					'render_mode' => 'modal',
				] );
				break;

			case 'login':
				// Inline mode hosts the full form on this page; relies on
				// LoginRedirectService for post-login routing. No Elementor Pro
				// dependency. show_signup_link enables the inline Register panel
				// + the in-place "Sign up" switch (default_view defaults to
				// login, so this page opens on the Log In panel).
				$card_children[] = self::widget( 'gg_login', [
					'display_mode'     => 'inline',
					'show_signup_link' => 'yes',
				] );
				break;

			case 'register':
				// Same widget as /login/, pre-set to open on the Register panel.
				// Visitors switch back to Log In in place via the widget's own
				// link (no separate login widget needed).
				$card_children[] = self::widget( 'gg_login', [
					'display_mode'     => 'inline',
					'show_signup_link' => 'yes',
					'default_view'     => 'register',
				] );
				break;

			case 'password_reset':
				// Auto-detects which form to render based on URL query
				// params: ?key=&login= shows the new-password form, no
				// params shows the email request form.
				$card_children[] = self::widget( 'gg_password_reset' );
				break;
		}

		// Outer container children — heading (optional) above the widget
		// (or card-wrapped widget for the form pages).
		$outer_children = [];
		if ( '' !== $heading_text ) {
			$outer_children[] = self::heading_widget( $heading_text );
		}

		if ( in_array( $key, self::CARDED_PAGES, true ) ) {
			$outer_children[] = self::card_container( $card_children, 'narrow' );
		} else {
			// Self-contained widgets render directly in the outer section.
			// Their own card subcomponents (booking-card, session-card,
			// etc.) provide the visual hierarchy.
			foreach ( $card_children as $widget_element ) {
				$outer_children[] = $widget_element;
			}
		}

		return [ self::outer_section( $outer_children ) ];
	}

	/**
	 * Returns the multi-section element tree for a leveled-up public page
	 * (Schedule / Memberships / Services). Layout per spec §4:
	 *
	 *   hero band (full-width, branded) → [intro/context] → the functional
	 *   widget(s) in a boxed section → supporting band (steps / FAQ / trust)
	 *   → closing CTA band.
	 *
	 * The functional widgets are self-contained (they ship their own card
	 * chrome), so they render un-carded directly in a boxed section — the
	 * hero sits ABOVE them, never around them (spec principle #5). Copy is
	 * static + brand-baked so the page needs no Elementor Pro.
	 */
	private static function get_leveled_up_page_elements( string $key ): array {
		$studio = (string) SettingsManager::get( 'branding.studio_name', (string) get_bloginfo( 'name' ) );

		switch ( $key ) {
			case 'schedule':
				return [
					self::hero_section(
						__( 'Our Schedule', 'gather-grove-booking' ),
						/* translators: %s: studio name. */
						sprintf( __( 'Find your next class at %s and reserve your spot in seconds.', 'gather-grove-booking' ), $studio )
					),
					self::widget_section( [
						self::widget( 'gg_schedule', [ 'view_mode' => 'calendar' ] ),
						// Skins the in-page "Book" popup this calendar opens.
						self::booking_modal_host(),
					] ),
					self::steps_strip(
						__( 'How booking works', 'gather-grove-booking' ),
						[
							[ __( 'Pick a class', 'gather-grove-booking' ), __( 'Browse the calendar and choose what fits your week.', 'gather-grove-booking' ) ],
							[ __( 'Reserve your spot', 'gather-grove-booking' ), __( 'Book in a couple of taps — drop-in, pack, or membership.', 'gather-grove-booking' ) ],
							[ __( 'Show up & flow', 'gather-grove-booking' ), __( 'Arrive a few minutes early and settle in. That’s it.', 'gather-grove-booking' ) ],
						]
					),
					self::cta_band(
						__( 'Practice more, pay less', 'gather-grove-booking' ),
						__( 'Memberships and class packs make every visit count.', 'gather-grove-booking' ),
						__( 'View memberships', 'gather-grove-booking' ),
						self::page_url( 'general.memberships_page_url', 'memberships' )
					),
				];

			case 'memberships':
				return [
					self::hero_section(
						__( 'Ways to Practice With Us', 'gather-grove-booking' ),
						__( 'Memberships and class packs for every kind of practice — find the one that fits.', 'gather-grove-booking' )
					),
					self::widget_section( [ self::widget( 'gg_package_shop' ) ] ),
					self::faq_block(
						__( 'Common questions', 'gather-grove-booking' ),
						[
							[ __( 'Do credits expire?', 'gather-grove-booking' ), __( 'Each pack lists its own validity window. Memberships renew on a cycle — your credits refresh each period.', 'gather-grove-booking' ) ],
							[ __( 'Can I freeze a membership?', 'gather-grove-booking' ), __( 'Reach out and we’ll help you pause when life gets busy.', 'gather-grove-booking' ) ],
							[ __( 'Drop-in vs. pack — what’s cheaper?', 'gather-grove-booking' ), __( 'Packs and memberships bring the per-class price down the more you practice. Drop-ins are perfect for trying us out.', 'gather-grove-booking' ) ],
						]
					),
					self::cta_band(
						__( 'Ready to begin?', 'gather-grove-booking' ),
						__( 'See what’s on this week and book your first class.', 'gather-grove-booking' ),
						__( 'Browse the schedule', 'gather-grove-booking' ),
						self::page_url( 'general.schedule_page_url', 'schedule' )
					),
				];

			case 'services':
				// Two widgets compose via the event bus (rule 147): the showcase
				// renders the service cards; the appointment widget in MODAL-HOST
				// mode (no service pinned) catches a card click and opens the
				// booking popup. Both are self-contained / invisible — un-carded.
				return [
					self::hero_section(
						__( 'Book a One-on-One', 'gather-grove-booking' ),
						__( 'Personal sessions and appointments, scheduled around you.', 'gather-grove-booking' )
					),
					self::steps_strip(
						__( 'How appointments work', 'gather-grove-booking' ),
						[
							[ __( 'Choose a service', 'gather-grove-booking' ), __( 'Pick the session that’s right for you from the options below.', 'gather-grove-booking' ) ],
							[ __( 'Pick a time', 'gather-grove-booking' ), __( 'Choose an open slot that works with your schedule.', 'gather-grove-booking' ) ],
							[ __( 'Confirm & you’re set', 'gather-grove-booking' ), __( 'Reserve with any deposit due and we’ll see you soon.', 'gather-grove-booking' ) ],
						]
					),
					self::widget_section( [
						self::widget( 'gg_services_showcase', [ 'display_mode' => 'grid', 'source' => 'all' ] ),
						self::widget( 'gg_appointment_booking', [ 'render_mode' => 'modal' ] ),
					] ),
					self::cta_band(
						__( 'Looking for a class instead?', 'gather-grove-booking' ),
						__( 'See the full group-class calendar.', 'gather-grove-booking' ),
						__( 'View the schedule', 'gather-grove-booking' ),
						self::page_url( 'general.schedule_page_url', 'schedule' )
					),
				];
		}

		return [];
	}

	/**
	 * Display name of the starter navigation menu. A studio menu found by this
	 * name is treated as already-set-up and never modified (respects edits).
	 */
	private const NAV_MENU_NAME = 'Gather Grove Menu';

	/**
	 * Creates the starter primary navigation menu (M1) and wires the studio's
	 * key pages into it, then assigns it to the theme's primary nav location if
	 * that slot is empty. Idempotent + non-destructive:
	 *
	 *   - If a menu named NAV_MENU_NAME already exists, returns it untouched
	 *     (status 'existing') — never re-adds items or re-assigns a location, so
	 *     a studio's curation of the menu survives re-imports.
	 *   - The Locations item is added ONLY when 2+ published locations exist
	 *     (§8.2) — a single-address studio gets no stray Locations link.
	 *   - The menu is assigned to the 'primary' nav location (or the theme's
	 *     first registered location) ONLY when that slot has no menu yet —
	 *     never displaces a menu the studio already assigned.
	 *
	 * Rooms, Login/Register, and Book are intentionally NOT in the nav.
	 *
	 * @return array{created:bool}|null Null when menu creation failed.
	 */
	private static function create_or_get_nav_menu(): ?array {
		$existing = wp_get_nav_menu_object( self::NAV_MENU_NAME );
		if ( $existing instanceof \WP_Term ) {
			return [ 'created' => false ];
		}

		$menu_id = wp_create_nav_menu( self::NAV_MENU_NAME );
		if ( is_wp_error( $menu_id ) || ! $menu_id ) {
			return null;
		}
		$menu_id = (int) $menu_id;

		// Display order. Each entry: [ title, url ]. The page items resolve
		// their persisted settings URL (written by the pages loop above) with a
		// slug fallback; the CPT items resolve the archive permalink.
		$nav_items = [
			[ __( 'Schedule', 'gather-grove-booking' ),    self::page_url( 'general.schedule_page_url', 'schedule' ) ],
			[ __( 'Classes', 'gather-grove-booking' ),      (string) get_post_type_archive_link( 'ggrove_class' ) ],
			[ __( 'Services', 'gather-grove-booking' ),     self::page_url( 'general.services_page_url', 'appointments' ) ],
			[ __( 'Memberships', 'gather-grove-booking' ),  self::page_url( 'general.memberships_page_url', 'memberships' ) ],
			[ __( 'Team', 'gather-grove-booking' ),         (string) get_post_type_archive_link( 'ggrove_instructor' ) ],
		];

		if ( self::published_count( 'ggrove_location' ) >= 2 ) {
			$nav_items[] = [ __( 'Locations', 'gather-grove-booking' ), (string) get_post_type_archive_link( 'ggrove_location' ) ];
		}

		$nav_items[] = [ __( 'My Account', 'gather-grove-booking' ), self::page_url( 'general.my_account_page_url', 'my-account' ) ];

		$position = 0;
		foreach ( $nav_items as $entry ) {
			[ $title, $url ] = $entry;
			if ( '' === $url ) {
				continue; // A CPT archive link can be empty if the CPT lost its archive.
			}
			wp_update_nav_menu_item( $menu_id, 0, [
				'menu-item-title'    => $title,
				'menu-item-url'      => $url,
				'menu-item-type'     => 'custom',
				'menu-item-status'   => 'publish',
				'menu-item-position' => ++$position,
			] );
		}

		// Assign to the primary location only if it's empty (never clobber).
		$registered = get_registered_nav_menus();
		if ( ! empty( $registered ) ) {
			$slot      = array_key_exists( 'primary', $registered ) ? 'primary' : (string) array_key_first( $registered );
			$locations = get_theme_mod( 'nav_menu_locations', [] );
			if ( ! is_array( $locations ) ) {
				$locations = [];
			}
			if ( empty( $locations[ $slot ] ) ) {
				$locations[ $slot ] = $menu_id;
				set_theme_mod( 'nav_menu_locations', $locations );
			}
		}

		return [ 'created' => true ];
	}

	/**
	 * Count of published posts of a CPT. Used to gate the conditional Locations
	 * nav item (§8.2 — only surfaced for multi-location studios).
	 */
	private static function published_count( string $post_type ): int {
		$counts = wp_count_posts( $post_type );

		return (int) ( $counts->publish ?? 0 );
	}

	/**
	 * Element tree for the opt-in Home / studio landing page (P10). A branded
	 * hero (studio name + tagline + CTA → schedule) over a stack of teaser
	 * sections: upcoming classes → ways to practice → book a one-on-one → a
	 * closing "meet the team" CTA band. All built from the existing scaffold
	 * self-contained widgets (schedule / package shop / showcase) render
	 * un-carded with their own chrome, and each data-driven block ships its own
	 * empty state, so a brand-new studio's Home reads intentional with no data.
	 */
	private static function get_home_page_elements(): array {
		$studio = (string) SettingsManager::get( 'branding.studio_name', (string) get_bloginfo( 'name' ) );

		return [
			self::home_hero_section(
				$studio,
				__( 'Browse the schedule, book your spot, and start your practice with us.', 'gather-grove-booking' ),
				__( 'Browse the schedule', 'gather-grove-booking' ),
				self::page_url( 'general.schedule_page_url', 'schedule' )
			),
			self::home_section(
				__( 'Upcoming Classes', 'gather-grove-booking' ),
				[
					self::widget( 'gg_schedule', [ 'view_mode' => 'list', 'classes_per_page' => 5 ] ),
					// Skins the in-page "Book" popup this list opens.
					self::booking_modal_host(),
				]
			),
			self::home_section(
				__( 'Ways to Practice', 'gather-grove-booking' ),
				[ self::widget( 'gg_package_shop' ) ]
			),
			self::home_section(
				__( 'Book a One-on-One', 'gather-grove-booking' ),
				[
					// Same event-bus pairing as the Services page (rule 147): the
					// showcase renders the cards, the appointment widget in
					// modal-host mode catches a card click and opens the booker.
					self::widget( 'gg_services_showcase', [ 'display_mode' => 'grid', 'source' => 'all' ] ),
					self::widget( 'gg_appointment_booking', [ 'render_mode' => 'modal' ] ),
				]
			),
			self::cta_band(
				__( 'Meet the Team', 'gather-grove-booking' ),
				__( 'Get to know the instructors who’ll guide your practice.', 'gather-grove-booking' ),
				__( 'Meet the team', 'gather-grove-booking' ),
				(string) get_post_type_archive_link( 'ggrove_instructor' )
			),
		];
	}

	/**
	 * Home hero band — the page `hero_section()` shape plus a CTA button under
	 * the subtitle. Carries `gg-starter-hero--home` so the button picks up its
	 * top spacing from CSS; everything else inherits the shared hero chrome.
	 */
	private static function home_hero_section( string $title, string $subtitle, string $cta_text, string $cta_url ): array {
		$inner = [
			'id'       => wp_generate_uuid4(),
			'elType'   => 'container',
			'settings' => [
				'content_width' => 'boxed',
				'css_classes'   => 'gg-starter-hero__inner',
			],
			'elements' => [
				self::widget( 'heading', [
					'title'       => $title,
					'header_size' => 'h1',
					'align'       => 'center',
				] ),
				self::text_widget( '<p>' . esc_html( $subtitle ) . '</p>', 'gg-starter-hero__sub' ),
				self::button_widget( $cta_text, $cta_url ),
			],
			'isInner'  => true,
		];

		return [
			'id'       => wp_generate_uuid4(),
			'elType'   => 'container',
			'settings' => [
				'content_width' => 'full',
				'css_classes'   => 'gg-starter-hero gg-starter-hero--home',
			],
			'elements' => [ $inner ],
			'isInner'  => false,
		];
	}

	/**
	 * A Home content section: a centered H2 heading above the section's
	 * widget(s), wrapped in the same boxed `widget_section()` the leveled-up
	 * pages use (self-contained widgets render un-carded).
	 *
	 * @param string           $heading Section heading.
	 * @param array<int,array> $widgets Widget elements to render below it.
	 */
	private static function home_section( string $heading, array $widgets ): array {
		$children = [
			self::widget( 'heading', [
				'title'       => $heading,
				'header_size' => 'h2',
				'align'       => 'center',
				'_margin'     => [ 'top' => '0', 'right' => '0', 'bottom' => '24', 'left' => '0', 'unit' => 'px', 'isLinked' => false ],
			] ),
		];

		foreach ( $widgets as $widget_element ) {
			$children[] = $widget_element;
		}

		return self::widget_section( $children );
	}

	/**
	 * Resolves a related starter page's public URL for cross-page CTA links.
	 * Prefers the persisted settings URL (correct after the first import,
	 * including parent-nested installs); falls back to a top-level
	 * slug-relative permalink on a brand-new install where the target page's
	 * setting hasn't been written yet.
	 */
	private static function page_url( string $setting_key, string $slug ): string {
		$url = (string) SettingsManager::get( $setting_key, '' );

		return '' !== $url ? $url : home_url( user_trailingslashit( $slug ) );
	}

	/**
	 * Returns the element tree for a Theme Builder single template.
	 *
	 * Each template = a branded hero band (dynamic H1 + meta chips) above the
	 * entity's display surface. For Class / Instructor / Service the surface is
	 * the complete, auto-resolving widget (the hero owns the name; the widget's
	 * own title is toggled off so nothing duplicates — see CHANGELOG 1.1.71).
	 * Location has no display widget, so its body is tag-composed.
	 *
	 * The widget templates render their widgets directly in the outer
	 * breathing-room section — no card wrapping. The v0.7.111 widget
	 * audit confirmed the widgets are SELF-CONTAINED:
	 *
	 *   - gg_class_card + gg_sessions_list — both ship `.gg-booking-class-card`
	 *     and `.gg-booking-sessions-card` chrome internally.
	 *   - gg_instructor_profile — renders `.gg-booking-instructor-profile`
	 *     with photo, bio, specialties, tags, and embedded schedule.
	 *
	 * Wrapping either in a card creates card-in-card visual flattening.
	 */
	private static function get_template_elements( string $key ): array {
		switch ( $key ) {
			case 'class_template':
				// Branded hero band (title + a couple of logistics chips) above
				// the COMPLETE, auto-resolving gg_class_card — the card already
				// renders the image, colored category pills (ClassColorHelper),
				// description, linked instructor, price, capacity, and a Book
				// button, and auto-detects the current class. The card's own
				// title is turned OFF (`show_title` empty) so the hero owns the
				// name with no duplication. A tag-composed body would only
				// re-implement the card with LESS (no colored pills, no Book
				// button) — see CHANGELOG 1.1.71. gg_sessions_list below lists
				// the bookable sessions. Hero chips are logistics (duration,
				// next date) so they don't echo the card's taxonomy badges.
				return [
					self::template_hero_section(
						self::dynamic_heading( 'gg_class_title', 'h1', __( 'Class', 'gather-grove-booking' ) ),
						[
							self::dynamic_heading( 'gg_class_duration', 'span', '', 'gg-starter-hero__meta-item' ),
							self::dynamic_heading( 'gg_class_next_session_date', 'span', '', 'gg-starter-hero__meta-item' ),
						]
					),
					self::widget_section( [
						self::widget( 'gg_class_card', [ 'show_title' => '' ] ),
						self::widget( 'gg_sessions_list' ),
						// Skins the in-page "Book" popup the card / list opens.
						self::booking_modal_host(),
					] ),
				];

			case 'instructor_template':
				// Branded hero (name + specialties) above the COMPLETE,
				// auto-resolving gg_instructor_profile. instructor_source='auto'
				// resolves the widget to the CURRENT queried instructor —
				// REQUIRED for a Theme Builder template applied to every
				// instructor single (without it the widget defaults to 'manual'
				// and renders "Please select an instructor in the widget
				// settings"). The widget's own name + specialties are turned OFF
				// so the hero owns identity and the widget contributes photo +
				// bio + upcoming classes with no duplication.
				return [
					self::template_hero_section(
						self::dynamic_heading( 'gg_instructor_name', 'h1', __( 'Instructor', 'gather-grove-booking' ) ),
						[
							self::dynamic_heading( 'gg_instructor_specialties', 'span', '', 'gg-starter-hero__meta-item' ),
						]
					),
					self::widget_section( [
						self::widget( 'gg_instructor_profile', [
							'instructor_source' => 'auto',
							'show_name'         => '',
							'show_specialties'  => '',
						] ),
					] ),
				];

			case 'service_template':
				// Branded hero (name + duration/price chips) above the COMPLETE,
				// auto-resolving gg_appointment_booking widget. service_source=
				// 'inherit' resolves the widget to the CURRENT queried service
				// (get_queried_object) — REQUIRED for a Theme Builder template
				// applied to every service single. render_mode='inline' renders
				// the full booker on the page (description, price, duration, slot
				// picker) rather than a modal trigger. show_service_title='no' so
				// the hero owns the name with no duplication (same hero-owns-
				// identity pattern as the Class + Instructor templates, 1.1.71).
				// A tag-composed body would only re-implement the widget with
				// LESS, so there is none.
				return [
					self::template_hero_section(
						self::dynamic_heading( 'gg_service_name', 'h1', __( 'Service', 'gather-grove-booking' ) ),
						[
							self::dynamic_heading( 'gg_service_duration', 'span', '', 'gg-starter-hero__meta-item' ),
							self::dynamic_heading( 'gg_service_price', 'span', '', 'gg-starter-hero__meta-item' ),
						]
					),
					self::widget_section( [
						self::widget( 'gg_appointment_booking', [
							'service_source'     => 'inherit',
							'render_mode'        => 'inline',
							'show_service_title' => 'no',
						] ),
					] ),
				];

			case 'location_template':
				// Location has NO self-resolving display widget (unlike Class /
				// Instructor / Service), so its single template is genuinely
				// tag-composed: hero (name + address chip) → photo → description
				// → "Get directions" button (dynamic link) + phone. Every piece
				// is a native Elementor widget bound to a Location dynamic tag, so
				// empty fields collapse (CSS) and a studio can restyle/remove any
				// of them. Map-embed iframe is deferred (Elementor can't bind an
				// iframe src to a dynamic tag cleanly) — the Directions button
				// covers the practical "where is this / take me there" need.
				return [
					self::template_hero_section(
						self::dynamic_heading( 'gg_location_name', 'h1', __( 'Location', 'gather-grove-booking' ) ),
						[
							self::dynamic_heading( 'gg_location_address', 'span', '', 'gg-starter-hero__meta-item' ),
						]
					),
					self::entity_body_section( 'gg-starter-location', [
						self::dynamic_image( 'gg_location_image_url', 'gg-starter-location__photo' ),
						self::dynamic_text( 'gg_location_description', 'gg-starter-location__desc' ),
						self::dynamic_button(
							__( 'Get directions', 'gather-grove-booking' ),
							'gg_location_directions_url',
							'gg-starter-location__directions'
						),
						self::dynamic_text( 'gg_location_phone', 'gg-starter-location__phone' ),
					] ),
					// Upcoming sessions at this location. gg_sessions_list defaults
					// to filter_by='auto', which resolves a ggrove_location single to
					// that location's sessions (SessionsList::resolve_auto_filter),
					// with its own empty state when none are scheduled.
					self::widget_section( [
						self::heading_widget( __( 'Upcoming Classes Here', 'gather-grove-booking' ) ),
						self::widget( 'gg_sessions_list' ),
						// Skins the in-page "Book" popup the session list opens.
						self::booking_modal_host(),
					] ),
				];

			case 'room_template':
				// Like the Location single, Room has no self-resolving display
				// widget, so it's tag-composed: hero (name + capacity chip) →
				// photo → description → equipment → a "View location" button
				// linking to its parent location. Empty fields collapse via CSS.
				return [
					self::template_hero_section(
						self::dynamic_heading( 'gg_room_name', 'h1', __( 'Room', 'gather-grove-booking' ) ),
						[
							self::dynamic_heading( 'gg_room_capacity', 'span', '', 'gg-starter-hero__meta-item' ),
							self::dynamic_heading( 'gg_room_location', 'span', '', 'gg-starter-hero__meta-item' ),
						]
					),
					self::entity_body_section( 'gg-starter-room', [
						self::dynamic_image( 'gg_room_photo', 'gg-starter-room__photo' ),
						self::dynamic_text( 'gg_room_description', 'gg-starter-room__desc' ),
						self::dynamic_text( 'gg_room_equipment', 'gg-starter-room__equipment' ),
						self::dynamic_button(
							__( 'View location', 'gather-grove-booking' ),
							'gg_room_location_url',
							'gg-starter-room__location-link'
						),
					] ),
				];
		}

		return [];
	}

	/**
	 * Returns the element tree for a CPT-archive template (T3/T4). A static
	 * hero band (the archive isn't a single post, so its title/subtitle are
	 * plain text, not dynamic tags) above an Elementor Loop Grid bound to the
	 * matching loop-item template.
	 *
	 * The Loop Grid uses `query_post_type = 'current_query'`, so it inherits
	 * whatever archive is being viewed — the CPT archive AND, for free, any of
	 * that CPT's taxonomy archives if the studio adds extra conditions later
	 * (spec §7.3 "cheap win"). When the loop item couldn't be created
	 * ($loop_item_id <= 0) the grid is omitted so the template degrades to just
	 * the hero rather than emitting a broken empty grid.
	 *
	 * @param string $cpt          'ggrove_class' | 'ggrove_instructor'.
	 * @param int    $loop_item_id Post ID of the loop-item template to repeat.
	 */
	private static function get_archive_template_elements( string $cpt, int $loop_item_id ): array {
		$copy = [
			'ggrove_class'      => [
				__( 'Our Classes', 'gather-grove-booking' ),
				__( 'Browse everything we offer and find your next class.', 'gather-grove-booking' ),
			],
			'ggrove_instructor' => [
				__( 'Meet the Team', 'gather-grove-booking' ),
				__( 'The people who’ll guide your practice.', 'gather-grove-booking' ),
			],
			'ggrove_location'   => [
				__( 'Our Locations', 'gather-grove-booking' ),
				__( 'Find the space that works for you.', 'gather-grove-booking' ),
			],
			'ggrove_room'       => [
				__( 'Our Spaces', 'gather-grove-booking' ),
				__( 'Take a look at the rooms where it all happens.', 'gather-grove-booking' ),
			],
		];

		[ $title, $subtitle ] = $copy[ $cpt ] ?? [ '', '' ];

		$sections = [ self::hero_section( $title, $subtitle ) ];

		if ( $loop_item_id > 0 ) {
			if ( 'ggrove_class' === $cpt ) {
				
				// widgets) above the grid. The filters target the grid by its
				// element id, so the grid is built with a fixed id that the
				// filter band references via `selected_element`.
				$grid_id    = substr( str_replace( '-', '', wp_generate_uuid4() ), 0, 7 );
				$sections[] = self::class_tag_filter_band( $grid_id );
				$sections[] = self::widget_section( [ self::loop_grid_widget( $loop_item_id, $cpt, $grid_id ) ] );
			} else {
				$sections[] = self::widget_section( [ self::loop_grid_widget( $loop_item_id, $cpt ) ] );
			}
		}

		return $sections;
	}

	/**
	 * Builds the clickable tag-cloud band for the Class Archive (T3): one
	 * Elementor Pro `taxonomy-filter` widget per class taxonomy (Category /
	 * Type / Level), each wired to the loop grid by `selected_element` and set
	 * to `multiple_selection` so visitors can click one or more tags to narrow
	 * the grid in place (no page reload). The three render as stacked pill rows
	 * that read as one tag cloud (styled by `gg-starter-tag-cloud` CSS).
	 *
	 * tags" = three widgets, not a single mixed cloud (that would need a custom
	 * widget). Control names verified against the live widget: `selected_element`,
	 * `taxonomy`, `multiple_selection`.
	 *
	 * @param string $grid_id Element id of the loop grid the filters target.
	 */
	private static function class_tag_filter_band( string $grid_id ): array {
		// Each row's "All" reset is renamed per taxonomy ("All Categories" /
		// "All Types" / "All Levels") so the three stacked filters read as
		// distinct groups instead of three ambiguous "All" chips.
		$taxonomies = [
			'ggrove_class_category' => __( 'All Categories', 'gather-grove-booking' ),
			'ggrove_class_type'     => __( 'All Types', 'gather-grove-booking' ),
			'ggrove_class_level'    => __( 'All Levels', 'gather-grove-booking' ),
		];
		$children   = [];

		foreach ( $taxonomies as $tax => $all_label ) {
			$children[] = self::widget( 'taxonomy-filter', [
				'selected_element'   => $grid_id,
				'taxonomy'           => $tax,
				'multiple_selection' => 'yes',
				'first_item_title'   => $all_label,
			] );
		}

		return self::band_section( 'gg-starter-tag-cloud', $children );
	}

	/**
	 * Returns the element tree for an Elementor Loop Builder loop-item document
	 * (the card repeated once per post by an archive's Loop Grid).
	 *
	 *   - ggrove_class      → a COMPACT `gg_class_card` (browse card, not the full
	 *     detail card): featured image, the LINKED class name (link_title='yes'
	 *     → the class single), the colored category/type/level pills, and the
	 *     description. Price, capacity, instructor, next session, and the Book
	 *     button are toggled OFF — those belong on the single page, not the
	 *     browse grid. Reuses the existing card (keeps the colored pills) rather
	 *     than re-implementing it with plain-text tags. class_source='auto'
	 *     resolves to each looped post via get_the_ID() (which a loop item sets
	 *     up).
	 *   - ggrove_instructor → a compact tag-composed card (photo + linked name +
	 *     specialties). `gg_instructor_profile` is too heavy for a grid cell
	 *     (it renders bio + an embedded session list per instructor).
	 *
	 * @param string $cpt 'ggrove_class' | 'ggrove_instructor'.
	 */
	private static function get_loop_item_elements( string $cpt ): array {
		if ( 'ggrove_instructor' === $cpt ) {
			return [
				[
					'id'       => wp_generate_uuid4(),
					'elType'   => 'container',
					'settings' => [
						'content_width' => 'full',
						'css_classes'   => 'gg-starter-loop-instructor',
					],
					'elements' => [
						self::dynamic_image( 'gg_instructor_photo_url', 'gg-starter-loop-instructor__photo' ),
						self::dynamic_heading( 'gg_instructor_name', 'h3', __( 'Instructor', 'gather-grove-booking' ), 'gg-starter-loop-instructor__name', 'center', 'gg_instructor_url' ),
						self::dynamic_heading( 'gg_instructor_specialties', 'span', '', 'gg-starter-loop-instructor__specialties' ),
					],
					'isInner'  => false,
				],
			];
		}

		if ( 'ggrove_location' === $cpt ) {
			return [
				[
					'id'       => wp_generate_uuid4(),
					'elType'   => 'container',
					'settings' => [
						'content_width' => 'full',
						'css_classes'   => 'gg-starter-loop-location',
					],
					'elements' => [
						self::dynamic_image( 'gg_location_image_url', 'gg-starter-loop-location__photo' ),
						self::dynamic_heading( 'gg_location_name', 'h3', __( 'Location', 'gather-grove-booking' ), 'gg-starter-loop-location__name', 'center', 'gg_location_url' ),
						self::dynamic_heading( 'gg_location_address', 'span', '', 'gg-starter-loop-location__address' ),
					],
					'isInner'  => false,
				],
			];
		}

		if ( 'ggrove_room' === $cpt ) {
			return [
				[
					'id'       => wp_generate_uuid4(),
					'elType'   => 'container',
					'settings' => [
						'content_width' => 'full',
						'css_classes'   => 'gg-starter-loop-room',
					],
					'elements' => [
						self::dynamic_image( 'gg_room_photo', 'gg-starter-loop-room__photo' ),
						self::dynamic_heading( 'gg_room_name', 'h3', __( 'Room', 'gather-grove-booking' ), 'gg-starter-loop-room__name', 'center', 'gg_room_url' ),
						self::dynamic_heading( 'gg_room_capacity', 'span', '', 'gg-starter-loop-room__capacity' ),
						self::dynamic_heading( 'gg_room_location', 'span', '', 'gg-starter-loop-room__location' ),
					],
					'isInner'  => false,
				],
			];
		}

		// ggrove_class (default) — compact browse card.
		return [
			[
				'id'       => wp_generate_uuid4(),
				'elType'   => 'container',
				'settings' => [ 'content_width' => 'full' ],
				'elements' => [
					self::widget( 'gg_class_card', [
						'class_source'        => 'auto',
						'link_title'          => 'yes',
						'show_featured_image' => 'yes',
						'show_title'          => 'yes',
						'show_category'       => 'yes',
						'show_type'           => 'yes',
						'show_level'          => 'yes',
						'show_description'    => 'yes',
						'show_instructor'     => 'no',
						'show_next_session'   => 'no',
						'show_capacity'       => 'no',
						'show_price'          => 'no',
						'show_button'         => 'no',
					] ),
				],
				'isInner'  => false,
			],
		];
	}

	/**
	 * Builds an Elementor Pro Loop Grid widget bound to a loop-item template.
	 * (`_skin='post'`), the loop item via `template_id`, a responsive column
	 * count, items-per-page, sensible gaps, and an EXPLICIT
	 * `query_post_type = $cpt`.
	 *
	 * The query source control is `post_query_post_type` (the Loop Grid's Posts
	 * skin registers its query group as `post_query`, confirmed against the live
	 * widget's registered controls — NOT `query_post_type`, which Elementor
	 * silently ignores and then defaults to `'post'`, looping blog posts).
	 *
	 * Explicit CPT, NOT `'current_query'` — current_query resolved to the global
	 * blog query rather than the CPT archive. Binding the query to the post type
	 * directly makes the archive show all of that CPT's posts regardless of how
	 * the surrounding query resolves. Trade-off: this won't auto-filter on a
	 * taxonomy sub-archive (e.g. `/classes/type/yoga`) — revisit per-taxonomy
	 * coverage separately if a studio asks. Do NOT switch back to current_query
	 * (or to `query_post_type`) without re-testing the LIVE archive render.
	 *
	 * @param int    $loop_item_id Post ID of the loop-item template to repeat.
	 * @param string $cpt          Post type the grid queries (ggrove_class, etc.).
	 * @param string $id           Optional explicit element id (so a taxonomy
	 *                             filter can target this grid via selected_element).
	 */
	private static function loop_grid_widget( int $loop_item_id, string $cpt, string $id = '' ): array {
		$widget = self::widget( 'loop-grid', [
			'_skin'                => 'post',
			'template_id'          => (string) $loop_item_id,
			'columns'              => 3,
			'columns_tablet'       => 2,
			'columns_mobile'       => 1,
			'posts_per_page'       => 9,
			'post_query_post_type' => $cpt,
			'column_gap'           => [ 'size' => 24, 'unit' => 'px' ],
			'row_gap'              => [ 'size' => 24, 'unit' => 'px' ],
		] );

		if ( '' !== $id ) {
			$widget['id'] = $id;
		}

		return $widget;
	}

	/**
	 * Builds an Elementor dynamic-tag shortcode string for binding a GG
	 * dynamic tag to a widget control via the `__dynamic__` settings key.
	 * The tags used in the template heroes take no settings, so the encoded
	 * payload is always `{}` (url-encoded `%7B%7D`). The `id` is a short
	 * unique token Elementor uses to key the tag instance — any 7-char
	 * alnum works; we derive it from a fresh uuid.
	 */
	private static function dynamic_tag( string $tag_name ): string {
		$id = substr( str_replace( '-', '', wp_generate_uuid4() ), 0, 7 );

		// %%7B%%7D -> %7B%7D (url-encoded {}) after sprintf collapses %%.
		return sprintf( '[elementor-tag id="%s" name="%s" settings="%%7B%%7D"]', $id, $tag_name );
	}

	/**
	 * Native Heading widget whose text is bound to a GG dynamic tag. The
	 * static `title` is kept as an editor-time fallback (Elementor shows it
	 * when the dynamic value is empty / in non-dynamic contexts); the live
	 * frontend renders the tag value. Fully native — a studio can detach the
	 * dynamic binding or restyle the heading from Elementor's panel.
	 *
	 * @param string $tag_name    GG dynamic-tag name (e.g. 'gg_class_title').
	 * @param string $header_size 'h1'…'h6' | 'div' | 'span' | 'p'.
	 * @param string $fallback    Static fallback text (editor display).
	 * @param string $css_class   Optional widget CSS class (underscore key).
	 */
	private static function dynamic_heading( string $tag_name, string $header_size, string $fallback, string $css_class = '', string $align = 'center', string $link_tag = '' ): array {
		$settings = [
			'title'       => $fallback,
			'header_size' => $header_size,
			'align'       => $align,
			'__dynamic__' => [
				'title' => self::dynamic_tag( $tag_name ),
			],
		];

		// Optionally make the heading a link, with the href bound to a URL
		// dynamic tag. The Heading widget's `link` control is long-standing
		// and reliable across Elementor versions (unlike the container `link`
		// control, which an older Elementor may not expose) — so this is the
		// canonical way to link a dynamic-tag element.
		if ( '' !== $link_tag ) {
			$settings['link']                = [ 'url' => '', 'is_external' => '', 'nofollow' => '' ];
			$settings['__dynamic__']['link'] = self::dynamic_tag( $link_tag );
		}

		if ( '' !== $css_class ) {
			$settings['_css_classes'] = $css_class;
		}

		return self::widget( 'heading', $settings );
	}

	/**
	 * Native Image widget whose source is bound to an IMAGE-category GG
	 * dynamic tag (e.g. 'gg_location_image_url'). The static `image` is an
	 * empty media value so the editor shows Elementor's placeholder until the
	 * dynamic value resolves; the live frontend renders the tag's image. An
	 * empty tag value renders nothing (Elementor emits no <img>), which the
	 * body CSS treats as the designed empty state.
	 *
	 * @param string $tag_name  GG dynamic-tag name (IMAGE category).
	 * @param string $css_class Optional widget CSS class (underscore key).
	 */
	private static function dynamic_image( string $tag_name, string $css_class = '' ): array {
		$settings = [
			'image'       => [ 'url' => '', 'id' => '' ],
			'align'       => 'center',
			'__dynamic__' => [
				'image' => self::dynamic_tag( $tag_name ),
			],
		];

		if ( '' !== $css_class ) {
			$settings['_css_classes'] = $css_class;
		}

		return self::widget( 'image', $settings );
	}

	/**
	 * Text-editor widget whose body is bound to a TEXT-category GG dynamic tag
	 * (e.g. 'gg_location_description'). The static `editor` is empty (editor-
	 * time placeholder); the live frontend renders the tag value. An empty
	 * value collapses to nothing — the designed empty state for a field a
	 * studio hasn't filled in.
	 *
	 * @param string $tag_name  GG dynamic-tag name (TEXT category).
	 * @param string $css_class Optional widget CSS class (underscore key).
	 */
	private static function dynamic_text( string $tag_name, string $css_class = '' ): array {
		$settings = [
			'editor'      => '',
			'__dynamic__' => [
				'editor' => self::dynamic_tag( $tag_name ),
			],
		];

		if ( '' !== $css_class ) {
			$settings['_css_classes'] = $css_class;
		}

		return self::widget( 'text-editor', $settings );
	}

	/**
	 * Centered Button widget whose href is bound to a URL-category GG dynamic
	 * tag (e.g. 'gg_location_directions_url'). Static text is the visible
	 * label; the link resolves live. Styling inherits from the studio's
	 * Elementor kit (no color override — the kit-button specificity gotcha
	 * never comes into play).
	 *
	 * @param string $text      Button label.
	 * @param string $url_tag   GG dynamic-tag name (URL category).
	 * @param string $css_class Optional widget CSS class (underscore key).
	 */
	private static function dynamic_button( string $text, string $url_tag, string $css_class = '' ): array {
		$settings = [
			'text'        => $text,
			'align'       => 'center',
			'link'        => [ 'url' => '', 'is_external' => '', 'nofollow' => '' ],
			'__dynamic__' => [
				'link' => self::dynamic_tag( $url_tag ),
			],
		];

		if ( '' !== $css_class ) {
			$settings['_css_classes'] = $css_class;
		}

		return self::widget( 'button', $settings );
	}

	/**
	 * Boxed body section for a tag-composed single template (Location, Room).
	 * Like `widget_section()` (breathing room, trimmed top padding because the
	 * hero sits directly above) but carries the given scaffold class
	 * (`gg-starter-location` / `gg-starter-room`) so the photo / description /
	 * etc. children pick up their stacked layout + empty-field collapse from
	 * `gather-grove-booking.css`.
	 */
	private static function entity_body_section( string $css_class, array $children ): array {
		$section                               = self::outer_section( $children );
		$section['settings']['css_classes']    = $css_class;
		$section['settings']['padding']['top'] = '40';

		return $section;
	}

	/**
	 * Theme Builder hero band for a single-CPT template. A full-bleed branded
	 * band (token-styled via the `gg-starter-hero` CSS — no inline colors, no
	 * Each meta item is its own native Heading widget bound to one dynamic
	 * tag, so empty values render nothing (and are hidden by CSS) and a studio
	 * can add/remove items freely. Mirrors the page `hero_section()` shape but
	 * carries dynamic widgets and the `gg-starter-hero--template` modifier so
	 * its scoping rides the `body.gg-starter-template` class (added by
	 * Frontend::add_starter_page_body_class on CPT singles).
	 *
	 * @param array            $title H1 heading widget (dynamic).
	 * @param array<int,array> $meta  Inline meta heading widgets (may be empty).
	 */
	private static function template_hero_section( array $title, array $meta ): array {
		$inner_children = [ $title ];

		if ( ! empty( $meta ) ) {
			$inner_children[] = [
				'id'       => wp_generate_uuid4(),
				'elType'   => 'container',
				'settings' => [
					'content_width'  => 'full',
					'flex_direction' => 'row',
					'css_classes'    => 'gg-starter-hero__meta',
				],
				'elements' => $meta,
				'isInner'  => true,
			];
		}

		$inner = [
			'id'       => wp_generate_uuid4(),
			'elType'   => 'container',
			'settings' => [
				'content_width' => 'boxed',
				'css_classes'   => 'gg-starter-hero__inner',
			],
			'elements' => $inner_children,
			'isInner'  => true,
		];

		return [
			'id'       => wp_generate_uuid4(),
			'elType'   => 'container',
			'settings' => [
				'content_width' => 'full',
				'css_classes'   => 'gg-starter-hero gg-starter-hero--template',
			],
			'elements' => [ $inner ],
			'isInner'  => false,
		];
	}

	/**
	 * Outer page section — boxed content width with generous vertical
	 * padding. Provides the breathing room around whatever sits inside
	 * (heading + card, or bare widgets for class_template). No card
	 * chrome at this layer.
	 *
	 * Asymmetric 60/80 vertical padding gives the heading + card room
	 * to breathe. Inline 20px handles narrow-viewport collapse.
	 */
	private static function outer_section( array $children ): array {
		return [
			'id'       => wp_generate_uuid4(),
			'elType'   => 'container',
			'settings' => [
				'content_width' => 'boxed',
				'padding'       => [
					'top'      => '60',
					'right'    => '20',
					'bottom'   => '80',
					'left'     => '20',
					'unit'     => 'px',
					'isLinked' => false,
				],
			],
			'elements' => $children,
			'isInner'  => false,
		];
	}

	/**
	 * Inner card container — the styled wrapper that holds the actual
	 * widget. Background, radius, shadow, padding, max-width and
	 * centering all live in `gather-grove-booking.css`. Card chrome is reached
	 * via two parallel CSS selectors for resilience:
	 *
	 *   1. `body.gg-starter-page .gg-starter-page-card` — Elementor
	 *      container `css_classes` route (this method sets it). Works
	 *      when Elementor honors custom container classes (most
	 *      versions).
	 *   2. `body.gg-starter-page .e-con-inner > .e-con.e-child` —
	 *      DOM-structural fallback that doesn't depend on the class
	 *      being rendered. Covers Elementor versions where the
	 *      `css_classes` setting on inner containers is silently
	 *      stripped.
	 *
	 * The body class itself (`gg-starter-page` + per-page modifier)
	 * is appended by `Frontend::add_starter_page_body_class()` via
	 * `body_class` filter — that's the load-bearing piece that
	 * scopes the rules to starter pages only. Per-page widths
	 * cascade from the body class modifier.
	 *
	 * Field name reminder: Elementor CONTAINERS use `css_classes`
	 * (no underscore); WIDGETS use `_css_classes` (with underscore).
	 * They are NOT interchangeable — see
	 * elementor/includes/elements/container.php line ~1786 vs
	 * elementor/includes/widgets/common-base.php for the canonical
	 * control registrations.
	 *
	 * @param array  $children Widgets to render inside the card.
	 * @param string $variant  'narrow' | 'medium' | 'wide'. Stamped onto
	 *                         the container as `gg-starter-page-card--{variant}`
	 *                         class, alongside the base `gg-starter-page-card`
	 *                         class. CSS widths actually cascade from the
	 *                         body class (`gg-starter-page--{page_key}`) per
	 *                         the per-page mapping in gather-grove-booking.css — the
	 *                         container modifier is informational / future
	 *                         targeting.
	 */
	private static function card_container( array $children, string $variant = 'medium' ): array {
		// Whitelist the variant — falls back to medium on invalid input.
		if ( ! in_array( $variant, [ 'narrow', 'medium', 'wide' ], true ) ) {
			$variant = 'medium';
		}

		return [
			'id'       => wp_generate_uuid4(),
			'elType'   => 'container',
			'settings' => [
				'content_width' => 'boxed',
				'css_classes'   => 'gg-starter-page-card gg-starter-page-card--' . $variant,
			],
			'elements' => $children,
			'isInner'  => true,
		];
	}

	/**
	 * Builds a widget element with the given widgetType and settings.
	 */
	private static function widget( string $widget_type, array $settings = [] ): array {
		return [
			'id'         => wp_generate_uuid4(),
			'elType'     => 'widget',
			'widgetType' => $widget_type,
			'settings'   => $settings,
			'elements'   => [],
		];
	}

	/**
	 * Hidden "Modal host" Booking Form (rule 147 / BookingFormWidget
	 * render_mode = 'host'). Renders nothing visible on the live page — it
	 * only emits the `data-gg-booking-host` marker so a "Book" popup opened
	 * from a Schedule / Sessions List / Class Card on the SAME page is skinned
	 * by this widget's Style controls instead of falling back to bare
	 * defaults. One per page is enough (the modal JS uses the first marker
	 * found); never place inside a loop item, which would duplicate it per
	 * card. The class-session Book button defaults to the popup
	 * (BookButtonBehavior 'modal'), so every page that renders one needs this.
	 */
	private static function booking_modal_host(): array {
		return self::widget( 'gg_booking_form', [ 'render_mode' => 'host' ] );
	}

	/**
	 * Builds a centered H1 heading widget with bottom margin so the card
	 * below it isn't visually crowded. Inherits typography from the
	 * studio's Elementor kit / Studio Style settings — no color override
	 * applied at this layer, so headings pick up the studio's brand
	 * automatically.
	 */
	private static function heading_widget( string $title ): array {
		return self::widget( 'heading', [
			'title'       => $title,
			'header_size' => 'h1',
			'align'       => 'center',
			'_margin'     => [
				'top'      => '0',
				'right'    => '0',
				'bottom'   => '32',
				'left'     => '0',
				'unit'     => 'px',
				'isLinked' => false,
			],
		] );
	}

	/**
	 * Full-bleed hero band: a full-width outer container (so the background
	 * runs edge-to-edge) holding a boxed inner container with the H1 + a
	 * subtitle. All color/spacing lives in `gather-grove-booking.css` under
	 * `body.gg-starter-page .gg-starter-hero`, token-driven so the band
	 */
	private static function hero_section( string $title, string $subtitle ): array {
		$inner = [
			'id'       => wp_generate_uuid4(),
			'elType'   => 'container',
			'settings' => [
				'content_width' => 'boxed',
				'css_classes'   => 'gg-starter-hero__inner',
			],
			'elements' => [
				self::widget( 'heading', [
					'title'       => $title,
					'header_size' => 'h1',
					'align'       => 'center',
				] ),
				self::text_widget( '<p>' . esc_html( $subtitle ) . '</p>', 'gg-starter-hero__sub' ),
			],
			'isInner'  => true,
		];

		return [
			'id'       => wp_generate_uuid4(),
			'elType'   => 'container',
			'settings' => [
				'content_width' => 'full',
				'css_classes'   => 'gg-starter-hero',
			],
			'elements' => [ $inner ],
			'isInner'  => false,
		];
	}

	/**
	 * Boxed section that holds a leveled-up page's functional widget(s)
	 * directly (no card wrapper — the widgets are self-contained). Mirrors
	 * `outer_section()`'s breathing room but is reserved for the scaffold
	 * builder so the lean-page path stays untouched.
	 */
	private static function widget_section( array $children ): array {
		$section                            = self::outer_section( $children );
		$section['settings']['css_classes'] = 'gg-starter-widget-section';
		// A hero band sits directly above, so trim the top padding (the
		// outer_section default is tuned for a heading-led page). Elementor
		// honors this inline setting over CSS without needing !important.
		$section['settings']['padding']['top'] = '40';

		return $section;
	}

	/**
	 * "How it works" strip: a boxed band with an optional heading and a row
	 * of equal steps, each a small container with a step title + blurb.
	 * Laid out as a responsive flex row by the `gg-starter-steps` CSS.
	 *
	 * @param string                 $heading Section heading.
	 * @param array<int,array{0:string,1:string}> $steps  [ [title, body], … ].
	 */
	private static function steps_strip( string $heading, array $steps ): array {
		$step_children = [];
		foreach ( $steps as $step ) {
			$step_children[] = [
				'id'       => wp_generate_uuid4(),
				'elType'   => 'container',
				'settings' => [
					'content_width' => 'full',
					'css_classes'   => 'gg-starter-step',
				],
				'elements' => [
					self::widget( 'heading', [
						'title'       => $step[0],
						'header_size' => 'h3',
						'align'       => 'center',
					] ),
					self::text_widget( '<p>' . esc_html( $step[1] ) . '</p>' ),
				],
				'isInner'  => true,
			];
		}

		$row = [
			'id'       => wp_generate_uuid4(),
			'elType'   => 'container',
			'settings' => [
				'content_width' => 'full',
				'flex_direction' => 'row',
				'css_classes'   => 'gg-starter-steps__row',
			],
			'elements' => $step_children,
			'isInner'  => true,
		];

		$children = [];
		if ( '' !== $heading ) {
			$children[] = self::widget( 'heading', [
				'title'       => $heading,
				'header_size' => 'h2',
				'align'       => 'center',
			] );
		}
		$children[] = $row;

		return self::band_section( 'gg-starter-steps', $children );
	}

	/**
	 * Short FAQ band: heading + a stack of question/answer pairs. Renders
	 * `gg-starter-faq` CSS gives each pair its divider + spacing.
	 *
	 * @param string                 $heading Section heading.
	 * @param array<int,array{0:string,1:string}> $qas [ [question, answer], … ].
	 */
	private static function faq_block( string $heading, array $qas ): array {
		$children = [
			self::widget( 'heading', [
				'title'       => $heading,
				'header_size' => 'h2',
				'align'       => 'center',
			] ),
		];

		foreach ( $qas as $qa ) {
			$children[] = [
				'id'       => wp_generate_uuid4(),
				'elType'   => 'container',
				'settings' => [
					'content_width' => 'full',
					'css_classes'   => 'gg-starter-faq__item',
				],
				'elements' => [
					self::widget( 'heading', [
						'title'       => $qa[0],
						'header_size' => 'h4',
					] ),
					self::text_widget( '<p>' . esc_html( $qa[1] ) . '</p>' ),
				],
				'isInner'  => true,
			];
		}

		return self::band_section( 'gg-starter-faq', $children );
	}

	/**
	 * Closing CTA band: heading + subline + a button linking to a sibling
	 * starter page. Solid brand background via `gg-starter-cta` CSS.
	 */
	private static function cta_band( string $heading, string $subline, string $button_text, string $button_url ): array {
		return self::band_section( 'gg-starter-cta', [
			self::widget( 'heading', [
				'title'       => $heading,
				'header_size' => 'h2',
				'align'       => 'center',
			] ),
			self::text_widget( '<p>' . esc_html( $subline ) . '</p>', 'gg-starter-cta__sub' ),
			self::button_widget( $button_text, $button_url ),
		] );
	}

	/**
	 * Generic boxed band container with a scaffold CSS class. Vertical
	 * padding is supplied by the `gg-starter-*` CSS so each band can tune
	 * its own rhythm.
	 */
	private static function band_section( string $css_class, array $children ): array {
		return [
			'id'       => wp_generate_uuid4(),
			'elType'   => 'container',
			'settings' => [
				'content_width' => 'boxed',
				'css_classes'   => $css_class,
			],
			'elements' => $children,
			'isInner'  => false,
		];
	}

	/**
	 * Text-editor widget. Optional extra class is stamped via `_css_classes`
	 * (WIDGETS use the underscore-prefixed key — see card_container note).
	 */
	private static function text_widget( string $html, string $extra_classes = '' ): array {
		$settings = [ 'editor' => $html ];
		if ( '' !== $extra_classes ) {
			$settings['_css_classes'] = $extra_classes;
		}

		return self::widget( 'text-editor', $settings );
	}

	/**
	 * Centered button widget linking to a starter page. Styling inherits
	 * from the studio's Elementor kit; the `gg-starter-cta` CSS only handles
	 * placement.
	 */
	private static function button_widget( string $text, string $url ): array {
		return self::widget( 'button', [
			'text'  => $text,
			'align' => 'center',
			'link'  => [
				'url'         => $url,
				'is_external' => '',
				'nofollow'    => '',
			],
		] );
	}
}
