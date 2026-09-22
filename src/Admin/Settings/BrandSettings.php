<?php
/**
 * "Brand" settings tab — the studio's single brand surface for Gather Grove.
 *
 * Merges what used to be two sibling tabs (v1.0 Phase 1B, Decision 4.K):
 *   - "Style"     (StyleSettings, `gather_grove_style`)    — the --gg-* CSS
 *                  variable overrides + fonts (rule 132).
 *   - "Branding"  (BrandingSettings, `gather_grove_branding`) — studio name,
 *                  logo, and the Reports chart color (rule 146).
 *
 * Both option names are KEPT as-is so the ~35 `SettingsManager::get('branding.*')`
 * and `get_option('gather_grove_style')` readers across the plugin (emails,
 * automations, dynamic tags, invoice header, Reports, Frontend::inject_style_defaults)
 * need NO changes. The merge is purely an admin-tab reorganization: this one
 * class registers BOTH option names under a single shared settings group
 * (`gather_grove_brand`) so `options.php` saves both in one submit — one form,
 * one Save button, two preserved option stores. No migration shims.
 *
 * Cascade context: the --gg-* color/font tokens cascade
 *   studio override (this tab → gather_grove_style → Frontend::inject_style_defaults)
 *     → --gg-brand-* Elementor 4 Variable (Phase 1B PR-1B-3)
 *     → Elementor classic global (--e-global-*)
 *     → hardcoded default (tokens.css)
 * Blank color/font fields = "no override, fall through the cascade."
 *
 * Email-template colors stay separate (EmailSettings::get_styles()) because
 * email clients can't resolve CSS vars at render time (rule 54). Phase 1B
 * PR-1B-4 rewires emails to inherit this brand source as flat hex at send time.
 *
 * NOTE: the Variables-aware editing UI (per-row "edit"/"pin"/"re-sync" + the
 * first-run "Adopt my site brand" choice screen) is Phase 1B PR-1B-3 — this
 * class is the structural rename/merge + the .io-palette defaults only.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Settings;

use GatherGrove\Booking\Admin\Brand\ElementorVariablesBridge;
use GatherGrove\Core\Brand\Palettes;

defined( 'ABSPATH' ) || exit;

final class BrandSettings {

	private const OPTION_STYLE    = 'gather_grove_style';
	private const OPTION_BRANDING = 'gather_grove_branding';

	/** Shared settings group: both option names register under this so one form saves both. */
	private const SETTINGS_GROUP = 'gather_grove_brand';
	private const PAGE_SLUG      = 'gg-booking-settings-brand';

	/**
	 * Installation-wide flag (WP option, like the Upgrader's migration flags —
	 * not a user "setting", so it lives outside SettingsManager) recording that
	 * the first-run "Adopt my site brand" / "Start from GG defaults" choice has
	 * been made and the gg-brand-* Variables created.
	 */
	private const INIT_OPTION = 'gather_grove_brand_variables_initialized';

	public const CHART_PRIMARY_FALLBACK = '#254032';

	/**
	 * The overridable --gg-* CSS variables (stored in `gather_grove_style`).
	 * `group` routes each field to its Brand-tab section:
	 *   main       → the 5 brand-significant colors (Variables in PR-1B-3)
	 *   advanced   → semantic UI colors, under a collapsible "Advanced colors"
	 *   typography → the 2 font stacks
	 *
	 * Defaults are the canonical gathergrove.io palette (matches tokens.css)
	 * and double as the color-picker placeholder + reset value.
	 *
	 * @var array<string, array{label: string, type: string, group: string, fallback: string, description: string}>
	 */
	private const FIELDS = [
		'primary'      => [ 'label' => 'Primary',      'type' => 'color', 'group' => 'main',       'fallback' => '#254032', 'description' => 'Main brand color — Book buttons, focused borders, link colors.' ],
		'primary_dark' => [ 'label' => 'Secondary',    'type' => 'color', 'group' => 'main',       'fallback' => '#8eb18c', 'description' => 'Secondary brand color — soft fills, accent rules, and the hover/active state of primary.' ],
		'accent'       => [ 'label' => 'Accent',       'type' => 'color', 'group' => 'main',       'fallback' => '#c4a484', 'description' => 'Highlight color — badges, callouts, alternate emphasis.' ],
		'background'   => [ 'label' => 'Background',    'type' => 'color', 'group' => 'main',       'fallback' => '#fefaf7', 'description' => 'Widget surface background (cards, form wrappers).' ],
		'text'         => [ 'label' => 'Text',         'type' => 'color', 'group' => 'main',       'fallback' => '#2c2a26', 'description' => 'Default body text.' ],
		'text_light'   => [ 'label' => 'Text (Light)', 'type' => 'color', 'group' => 'advanced',   'fallback' => '#6b675f', 'description' => 'Muted text — captions, metadata, helper copy.' ],
		'border'       => [ 'label' => 'Border',       'type' => 'color', 'group' => 'advanced',   'fallback' => '#e8e3d8', 'description' => 'Card edges, form input outlines, dividers.' ],
		'success'      => [ 'label' => 'Success',      'type' => 'color', 'group' => 'advanced',   'fallback' => '#4a7c4a', 'description' => 'Confirmation notices, verified badges, "good" states.' ],
		'error'        => [ 'label' => 'Error',        'type' => 'color', 'group' => 'advanced',   'fallback' => '#b04646', 'description' => 'Form errors, cancellation notices, destructive actions.' ],
		'warning'      => [ 'label' => 'Warning',      'type' => 'color', 'group' => 'advanced',   'fallback' => '#c98828', 'description' => 'Capacity warnings, pending states, attention prompts.' ],
		'font_base'    => [ 'label' => 'Body Font',    'type' => 'font',  'group' => 'typography', 'fallback' => '',        'description' => 'CSS font-family stack for body copy. Quote multi-word names ("Open Sans", sans-serif).' ],
		'font_heading' => [ 'label' => 'Heading Font', 'type' => 'font',  'group' => 'typography', 'fallback' => '',        'description' => 'CSS font-family stack for headings.' ],
	];

	/** True when the Elementor 4 Variables panel is the active brand surface. */
	private bool $variables_active = false;

	/** Live Variable values (brand_key => value) when {@see $variables_active}. */
	private array $variable_values = [];

	/**
	 * Returns the --gg-* field registry. Used by both the admin form renderer
	 * and Frontend::inject_style_defaults().
	 *
	 * @return array<string, array{label: string, type: string, group: string, fallback: string, description: string}>
	 */
	public static function get_fields(): array {
		return self::FIELDS;
	}

	/**
	 * Resolves a {@see SettingsManager}-style dotted key for a --gg-* field.
	 * Storage stays under the `style.*` namespace (the `gather_grove_style`
	 * option is unchanged), so existing readers keep resolving.
	 */
	public static function setting_key( string $field_key ): string {
		return 'style.' . $field_key;
	}

	public function init(): void {
		add_action( 'admin_init', [ $this, 'register' ] );
		add_action( 'wp_ajax_gather_grove_brand_adopt', [ $this, 'ajax_adopt' ] );
		add_action( 'wp_ajax_gather_grove_brand_defaults', [ $this, 'ajax_defaults' ] );
		add_action( 'wp_ajax_gather_grove_brand_save_variables', [ $this, 'ajax_save_variables' ] );
		add_action( 'wp_ajax_gather_grove_brand_resync', [ $this, 'ajax_resync' ] );
		add_action( 'wp_ajax_gather_grove_brand_apply_palette', [ $this, 'ajax_apply_palette' ] );
	}

	public function register(): void {
		// Both option names register under ONE shared settings group so a single
		// options.php submit (one Save button) persists both stores.
		register_setting(
			self::SETTINGS_GROUP,
			self::OPTION_STYLE,
			[
				'type'              => 'array',
				'sanitize_callback' => [ $this, 'sanitize_style' ],
				'default'           => [],
			]
		);

		register_setting(
			self::SETTINGS_GROUP,
			self::OPTION_BRANDING,
			[
				'type'              => 'array',
				'sanitize_callback' => [ $this, 'sanitize_branding' ],
				'default'           => [],
			]
		);

		// Studio identity is always a prominent section (gather_grove_branding).
		add_settings_section(
			'gg_brand_identity',
			esc_html__( 'Studio identity', 'gather-grove-booking' ),
			[ $this, 'render_identity_intro' ],
			self::PAGE_SLUG
		);
		add_settings_field( 'studio_name', esc_html__( 'Studio name', 'gather-grove-booking' ), [ $this, 'render_studio_name_field' ], self::PAGE_SLUG, 'gg_brand_identity' );
		add_settings_field( 'studio_logo_id', esc_html__( 'Studio logo', 'gather-grove-booking' ), [ $this, 'render_studio_logo_field' ], self::PAGE_SLUG, 'gg_brand_identity' );

		// Reports chart is always prominent (gather_grove_branding).
		add_settings_section(
			'gg_brand_reports',
			esc_html__( 'Reports chart', 'gather-grove-booking' ),
			[ $this, 'render_reports_intro' ],
			self::PAGE_SLUG
		);
		add_settings_field( 'chart_primary_color', esc_html__( 'Chart primary color', 'gather-grove-booking' ), [ $this, 'render_chart_primary_color_field' ], self::PAGE_SLUG, 'gg_brand_reports' );

		// Brand color reference — a read-only, click-to-copy swatch grid of the
		// studio's EFFECTIVE brand colors (override → Variable → default). Shown
		// in BOTH layouts; registered before the Variables-path early-return
		// below so it appears either way. No fields — the intro callback renders
		// the whole grid.
		add_settings_section(
			'gg_brand_swatches',
			esc_html__( 'Brand color reference', 'gather-grove-booking' ),
			[ $this, 'render_swatches_intro' ],
			self::PAGE_SLUG
		);

		// Decide the colors/fonts layout. On any Elementor 4 site that can hold
		// Variables (whether or not the studio has adopted yet), the --gg-* fields
		// are OPTIONAL Booking-specific overrides: one consolidated,
		// collapsed-by-default section, each placeholder showing the live Variable
		// value once set. Keying on availability ALONE — not "initialized" — keeps
		// the section structure identical before vs after the first-run choice, so
		// only the top swaps (choice card → Variables panel); clicking "Adopt" no
		// longer reshuffles the whole tab. Without Elementor 4 Variables, the --gg-*
		// fields ARE the primary editor — prominent Colors + Typography sections.
		$bridge                 = new ElementorVariablesBridge();
		$this->variables_active = $bridge->is_available();

		if ( $this->variables_active ) {
			$this->variable_values = $bridge->read_all(); // empty until the studio adopts / picks defaults

			add_settings_section(
				'gg_brand_overrides',
				esc_html__( 'Booking-specific overrides', 'gather-grove-booking' ),
				[ $this, 'render_overrides_intro' ],
				self::PAGE_SLUG
			);
			foreach ( self::FIELDS as $field_key => $cfg ) {
				add_settings_field(
					$field_key,
					esc_html( $cfg['label'] ),
					function () use ( $field_key, $cfg ): void {
						$this->render_style_field( $field_key, $cfg );
					},
					self::PAGE_SLUG,
					'gg_brand_overrides'
				);
			}
			return;
		}

		// Legacy layout (no Elementor 4 Variables): the --gg-* fields are the editor.
		add_settings_section( 'gg_brand_colors', esc_html__( 'Colors', 'gather-grove-booking' ), [ $this, 'render_colors_intro' ], self::PAGE_SLUG );
		add_settings_section( 'gg_brand_typography', esc_html__( 'Typography', 'gather-grove-booking' ), [ $this, 'render_typography_intro' ], self::PAGE_SLUG );
		add_settings_section( 'gg_brand_advanced', esc_html__( 'Advanced colors', 'gather-grove-booking' ), [ $this, 'render_advanced_intro' ], self::PAGE_SLUG );

		foreach ( self::FIELDS as $field_key => $cfg ) {
			$section = match ( $cfg['group'] ) {
				'typography' => 'gg_brand_typography',
				'advanced'   => 'gg_brand_advanced',
				default      => 'gg_brand_colors',
			};

			add_settings_field(
				$field_key,
				esc_html( $cfg['label'] ),
				function () use ( $field_key, $cfg ): void {
					$this->render_style_field( $field_key, $cfg );
				},
				self::PAGE_SLUG,
				$section
			);
		}
	}

	/* ───────────── First-run: Adopt my site brand / GG defaults (PR-1B-3) ───────────── */

	/** Whether the first-run brand-Variables choice has been made. */
	public static function is_initialized(): bool {
		return (bool) get_option( self::INIT_OPTION, false );
	}

	private static function mark_initialized(): void {
		update_option( self::INIT_OPTION, '1' );
	}

	/**
	 * The 7 brand-Variable defaults (gathergrove.io palette): the 5 colors from
	 * the FIELDS fallbacks + 2 font stacks. brand_key => CSS value.
	 *
	 * @return array<string, string>
	 */
	public static function default_variable_values(): array {
		return [
			'primary'      => self::FIELDS['primary']['fallback'],
			'primary_dark' => self::FIELDS['primary_dark']['fallback'],
			'accent'       => self::FIELDS['accent']['fallback'],
			'text'         => self::FIELDS['text']['fallback'],
			'background'   => self::FIELDS['background']['fallback'],
			'font_base'    => 'Montserrat, sans-serif',
			'font_heading' => '"Red Hat Display", sans-serif',
		];
	}

	/**
	 * Entry point rendered at the top of the Brand tab (above the settings form).
	 * Branches on the Elementor 4 Variables system's state:
	 *   - unavailable      → a note that values save as legacy plugin overrides.
	 *   - available, fresh → the Adopt-or-Defaults first-run choice card.
	 *   - available, set   → the steady-state Variables panel (view + edit + re-sync).
	 */
	public static function render_brand_tab_top(): void {
		// One color-picker init for the whole Brand tab (binds the Variables-panel
		// pickers + every form .gg-booking-color-picker on document-ready, so it
		// works regardless of which sections render below).
		self::emit_color_picker_init();

		$bridge = new ElementorVariablesBridge();

		if ( ! $bridge->is_available() ) {
			// No Elementor 4 Variables: the palette picker is the brand starting
			// point and values save as Gather Grove plugin overrides.
			self::render_palette_picker( 'standalone' );
			echo '<div class="notice notice-info inline gg-booking-notice"><p>'
				. esc_html__( 'Brand colors and fonts below are saved as Gather Grove plugin overrides. Activate Elementor 4 (with the Variables experiment) to also sync them as site-wide Variables you can reuse across your whole site.', 'gather-grove-booking' )
				. '</p></div>';
			return;
		}

		if ( self::is_initialized() ) {
			self::render_variables_panel( $bridge );
			// Persistent re-theme switcher beneath the Variables panel (rule:
			// palette = studio-level starting point, available any time).
			self::render_palette_picker( 'switcher' );
			return;
		}

		self::render_first_run_card();
	}

	/**
	 * First-run choice card (Elementor 4 Variables available + not yet
	 * initialized). The studio picks a starting point: one of the four named
	 * palettes (Grove = "Gather Grove defaults") OR "Adopt my site brand"
	 * (pull from the site's existing Elementor globals). Either path creates the
	 * 7 gg-brand-* Variables and marks brand setup initialized.
	 */
	private static function render_first_run_card(): void {
		$nonce = wp_create_nonce( 'gather_grove_brand_init' );
		?>
		<div class="gg-brand-firstrun card" style="max-width:880px;padding:20px;margin:12px 0;">
			<h2 style="margin-top:0;"><?php esc_html_e( 'Brand for Gather Grove', 'gather-grove-booking' ); ?></h2>
			<p><?php esc_html_e( 'Your Gather Grove plugins share one brand. Pick a starting palette below — or adopt your site’s existing brand. Either way you can fine-tune every color and font afterward.', 'gather-grove-booking' ); ?></p>
			<?php self::render_palette_picker( 'firstrun' ); ?>
			<div style="display:flex;gap:16px;flex-wrap:wrap;align-items:center;margin-top:20px;padding-top:16px;border-top:1px solid #e0e0e0;">
				<button type="button" class="button button-hero" id="gg-brand-adopt">
					<?php esc_html_e( '✨ Adopt my site brand', 'gather-grove-booking' ); ?>
				</button>
				<span class="description" style="max-width:520px;">
					<?php esc_html_e( 'Uses your existing Elementor global colors and fonts as the starting point instead of a palette.', 'gather-grove-booking' ); ?>
				</span>
			</div>
			<p id="gg-brand-firstrun-status" style="margin-top:8px;color:#646970;" role="status"></p>
		</div>
		<?php
		$nonce_js       = $nonce;
		$msg_working_js = __( 'Creating your brand Variables…', 'gather-grove-booking' );
		$msg_error_js   = __( 'Something went wrong. Please try again.', 'gather-grove-booking' );
		ob_start();
		?>
( function () {
	var nonce  = <?php echo wp_json_encode( $nonce_js ); ?>;
	var status = document.getElementById( 'gg-brand-firstrun-status' );
	var adopt  = document.getElementById( 'gg-brand-adopt' );
	var msgWorking = <?php echo wp_json_encode( $msg_working_js ); ?>;
	var msgError   = <?php echo wp_json_encode( $msg_error_js ); ?>;
	if ( ! adopt ) { return; }
	adopt.addEventListener( 'click', function () {
		adopt.disabled = true;
		if ( status ) { status.textContent = msgWorking; }
		var body = new URLSearchParams();
		body.append( 'action', 'gather_grove_brand_adopt' );
		body.append( 'nonce', nonce );
		fetch( ajaxurl, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body.toString() } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( res ) {
				if ( res && res.success ) { window.location.reload(); return; }
				if ( status ) { status.textContent = ( res && res.data && res.data.message ) ? res.data.message : msgError; }
				adopt.disabled = false;
			} )
			.catch( function () {
				if ( status ) { status.textContent = msgError; }
				adopt.disabled = false;
			} );
	} );
} )();
		<?php
		$inline_js = (string) ob_get_clean();
		wp_add_inline_script( 'gather-grove-admin', $inline_js );
		?>
		<?php
	}

	/* ───────────────────────────── Palette picker ───────────────────────────── */

	/**
	 * Renders the named-palette picker (Grove / Stone / River / Hearth).
	 *
	 * Each card applies its palette via the `gather_grove_brand_apply_palette` AJAX
	 * action — baking the themed brand + neutral values into `gather_grove_style`
	 * (so Booking widgets and every sibling plugin's StyleBridge inherit it,
	 * front and admin) and, on Elementor-4-Variables sites, syncing the 5 brand
	 * colors into the gg-brand-* Variables.
	 *
	 * @param string $context 'firstrun' (inside the choice card, no confirm),
	 *                        'switcher' (beneath the steady-state Variables panel),
	 *                        or 'standalone' (no Variables — top of the legacy layout).
	 */
	private static function render_palette_picker( string $context ): void {
		$stored = get_option( self::OPTION_STYLE, [] );
		$stored = is_array( $stored ) ? $stored : [];
		$active = Palettes::match( $stored ); // '' when custom / none applied yet.
		$marker = ( isset( $stored['palette'] ) && Palettes::exists( (string) $stored['palette'] ) ) ? (string) $stored['palette'] : '';

		// Swatch keys shown on each card, in visual order.
		$swatch_keys = [ 'primary', 'primary_dark', 'accent', 'background', 'text' ];

		$wrap_style = 'firstrun' === $context
			? 'margin-top:16px;'
			: 'max-width:880px;padding:16px 20px;margin:12px 0;';
		$wrap_class = 'firstrun' === $context ? 'gg-brand-palettes' : 'gg-brand-palettes card';
		?>
		<div class="<?php echo esc_attr( $wrap_class ); ?>" style="<?php echo esc_attr( $wrap_style ); ?>">
			<?php if ( 'firstrun' !== $context ) : ?>
				<h3 style="margin:0 0 4px;"><?php esc_html_e( 'Color theme', 'gather-grove-booking' ); ?></h3>
				<p class="description" style="margin:0 0 12px;">
					<?php esc_html_e( 'Apply a ready-made Gather Grove palette as your brand starting point. Picking one sets your brand colors; you can still fine-tune any field afterward.', 'gather-grove-booking' ); ?>
				</p>
			<?php endif; ?>

			<div class="gg-brand-palette-grid" style="display:flex;gap:12px;flex-wrap:wrap;">
				<?php foreach ( Palettes::all() as $slug => $cfg ) : ?>
					<?php $is_active = ( $slug === $active ); ?>
					<button
						type="button"
						class="gg-brand-palette-card<?php echo $is_active ? ' is-active' : ''; ?>"
						data-gg-palette="<?php echo esc_attr( $slug ); ?>"
						aria-pressed="<?php echo $is_active ? 'true' : 'false'; ?>"
						title="<?php echo esc_attr( Palettes::mood( $slug ) ); ?>"
						style="flex:1 1 180px;min-width:170px;text-align:left;cursor:pointer;padding:12px;border-radius:8px;background:#fff;border:2px solid <?php echo $is_active ? '#254032' : '#dcdcde'; ?>;box-shadow:<?php echo $is_active ? '0 0 0 1px #254032 inset' : 'none'; ?>;"
					>
						<span style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px;">
							<strong style="font-size:13px;"><?php echo esc_html( $cfg['label'] ); ?></strong>
							<?php if ( $is_active ) : ?>
								<span style="font-size:11px;color:#254032;font-weight:600;">✓ <?php esc_html_e( 'Active', 'gather-grove-booking' ); ?></span>
							<?php endif; ?>
						</span>
						<span style="display:flex;gap:0;border-radius:4px;overflow:hidden;border:1px solid rgba(0,0,0,.08);">
							<?php foreach ( $swatch_keys as $sk ) : $hex = (string) ( $cfg['colors'][ $sk ] ?? '#ffffff' ); ?>
								<span style="flex:1;height:28px;background:<?php echo esc_attr( $hex ); ?>;"></span>
							<?php endforeach; ?>
						</span>
						<span class="description" style="display:block;margin-top:8px;font-size:11px;line-height:1.4;"><?php echo esc_html( $cfg['mood'] ); ?></span>
					</button>
				<?php endforeach; ?>
			</div>

			<?php if ( '' !== $marker && '' === $active ) : ?>
				<p class="description" style="margin-top:10px;">
					<?php
					/* translators: %s: palette name, e.g. "Stone". */
					printf( esc_html__( 'Based on the %s palette (customized — your brand colors no longer match the palette exactly).', 'gather-grove-booking' ), esc_html( Palettes::label( $marker ) ) );
					?>
				</p>
			<?php endif; ?>

			<p class="gg-brand-palette-status" role="status" style="margin-top:8px;color:#646970;"></p>
		</div>
		<?php

		$nonce_js   = wp_create_nonce( 'gather_grove_brand_init' );
		$ctx_js     = $context;
		$working_js = __( 'Applying palette…', 'gather-grove-booking' );
		$error_js   = __( 'Something went wrong. Please try again.', 'gather-grove-booking' );
		$confirm_js = __( 'Apply this palette as your brand? It replaces your current brand colors (you can fine-tune afterward).', 'gather-grove-booking' );
		ob_start();
		?>
( function () {
	var grids = document.querySelectorAll( '.gg-brand-palette-grid' );
	if ( ! grids.length ) { return; }
	var nonce     = <?php echo wp_json_encode( $nonce_js ); ?>;
	var ctx       = <?php echo wp_json_encode( $ctx_js ); ?>;
	var msgWorking = <?php echo wp_json_encode( $working_js ); ?>;
	var msgError   = <?php echo wp_json_encode( $error_js ); ?>;
	var confirmMsg = <?php echo wp_json_encode( $confirm_js ); ?>;
	grids.forEach( function ( grid ) {
		// Guard against double-binding if this script is emitted more than once.
		if ( grid.dataset.ggPaletteBound === '1' ) { return; }
		grid.dataset.ggPaletteBound = '1';
		var status = grid.parentNode ? grid.parentNode.querySelector( '.gg-brand-palette-status' ) : null;
		grid.addEventListener( 'click', function ( e ) {
			var btn = e.target.closest( '[data-gg-palette]' );
			if ( ! btn || ! grid.contains( btn ) ) { return; }
			var slug = btn.getAttribute( 'data-gg-palette' );
			if ( 'firstrun' !== ctx && ! window.confirm( confirmMsg ) ) { return; }
			var cards = grid.querySelectorAll( '[data-gg-palette]' );
			cards.forEach( function ( c ) { c.disabled = true; } );
			if ( status ) { status.textContent = msgWorking; }
			var body = new URLSearchParams();
			body.append( 'action', 'gather_grove_brand_apply_palette' );
			body.append( 'nonce', nonce );
			body.append( 'palette', slug );
			fetch( ajaxurl, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body.toString() } )
				.then( function ( r ) { return r.json(); } )
				.then( function ( res ) {
					if ( res && res.success ) { window.location.reload(); return; }
					if ( status ) { status.textContent = ( res && res.data && res.data.message ) ? res.data.message : msgError; }
					cards.forEach( function ( c ) { c.disabled = false; } );
				} )
				.catch( function () {
					if ( status ) { status.textContent = msgError; }
					cards.forEach( function ( c ) { c.disabled = false; } );
				} );
		} );
	} );
} )();
		<?php
		$inline_js = (string) ob_get_clean();
		wp_add_inline_script( 'gather-grove-admin', $inline_js );
	}

	/**
	 * Steady-state Variables panel (available + initialized). Shows the 7
	 * gg-brand-* Variables with their current values, lets the studio edit them
	 * (saved back to the Variables via AJAX) and re-sync from the site's Elementor
	 * globals. The settings form below stays available as per-Booking "pin"
	 * overrides (tier 1 of the cascade — they win over the Variables).
	 */
	private static function render_variables_panel( ElementorVariablesBridge $bridge ): void {
		$values = array_merge( self::default_variable_values(), $bridge->read_all() );
		$map    = ElementorVariablesBridge::map();
		$nonce  = wp_create_nonce( 'gather_grove_brand_init' );
		?>
		<?php $swatch_keys = [ 'primary', 'primary_dark', 'accent', 'text', 'background' ]; ?>
		<details class="gg-brand-variables card" id="gg-brand-variables-panel" style="max-width:820px;padding:0;margin:12px 0;">
			<summary style="padding:14px 20px;cursor:pointer;font-size:13px;">
				<strong><?php esc_html_e( 'Brand Variables', 'gather-grove-booking' ); ?></strong>&nbsp;
				<?php foreach ( $swatch_keys as $sk ) : $sc = (string) ( $values[ $sk ] ?? '' ); ?>
					<span title="<?php echo esc_attr( $sc ); ?>" style="display:inline-block;width:16px;height:16px;border-radius:3px;border:1px solid rgba(0,0,0,.15);background:<?php echo esc_attr( $sc ); ?>;vertical-align:middle;margin-right:2px;"></span>
				<?php endforeach; ?>
				<span class="description" style="margin-left:8px;"><?php esc_html_e( 'synced to Elementor — click to edit', 'gather-grove-booking' ); ?></span>
			</summary>
			<div style="padding:0 20px 20px;">
			<p class="description" style="margin-bottom:8px;">
				<?php esc_html_e( 'Your brand lives in Elementor 4 Variables — these drive colors and fonts across every Gather Grove plugin. Edit a value and Save, or re-pull from your site’s Elementor globals.', 'gather-grove-booking' ); ?>
				<button type="button" class="button button-small" id="gg-brand-resync" style="margin-left:8px;">↻ <?php esc_html_e( 'Re-sync from site', 'gather-grove-booking' ); ?></button>
			</p>
			<table class="form-table" role="presentation"><tbody>
				<?php
				foreach ( $map as $key => $cfg ) :
					$is_color = ElementorVariablesBridge::TYPE_COLOR === $cfg['type'];
					$val      = (string) ( $values[ $key ] ?? '' );
					$flabel   = self::FIELDS[ $key ]['label'];
					?>
				<tr>
					<th scope="row">
						<label for="gg-brandvar-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $flabel ); ?></label>
					</th>
					<td>
						<?php if ( $is_color ) : ?>
							<input type="text" id="gg-brandvar-<?php echo esc_attr( $key ); ?>" class="gg-booking-color-picker gg-brand-var" data-key="<?php echo esc_attr( $key ); ?>" data-default-color="<?php echo esc_attr( self::FIELDS[ $key ]['fallback'] ); ?>" value="<?php echo esc_attr( $val ); ?>" />
						<?php else : ?>
							<input type="text" id="gg-brandvar-<?php echo esc_attr( $key ); ?>" class="regular-text gg-brand-var" data-key="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( $val ); ?>" />
						<?php endif; ?>
						<code style="margin-left:8px;color:#646970;">--<?php echo esc_html( $cfg['label'] ); ?></code>
					</td>
				</tr>
				<?php endforeach; ?>
			</tbody></table>
			<p>
				<button type="button" class="button button-primary" id="gg-brand-vars-save"><?php esc_html_e( 'Save brand Variables', 'gather-grove-booking' ); ?></button>
				<span id="gg-brand-vars-status" role="status" style="margin-left:8px;color:#646970;"></span>
			</p>
			</div>
		</details>
		<?php
		ob_start();
		?>
( function () {
	// Collapsed by default once set up; remember the studio's last open/closed choice.
	var det = document.getElementById( 'gg-brand-variables-panel' );
	if ( det ) {
		try { if ( '1' === window.localStorage.getItem( 'gatherGroveBrandPanelOpen' ) ) { det.open = true; } } catch ( e ) {}
		det.addEventListener( 'toggle', function () {
			try { window.localStorage.setItem( 'gatherGroveBrandPanelOpen', det.open ? '1' : '0' ); } catch ( e ) {}
		} );
	}
} )();
		<?php
		$inline_js = (string) ob_get_clean();
		wp_add_inline_script( 'gather-grove-admin', $inline_js );

		$nonce_js      = $nonce;
		$msg_saving_js = __( 'Saving…', 'gather-grove-booking' );
		$msg_resync_js = __( 'Re-syncing from your site…', 'gather-grove-booking' );
		$msg_error_js  = __( 'Something went wrong. Please try again.', 'gather-grove-booking' );
		$confirm_js    = __( 'Replace your brand Variables with the current values from your Elementor site globals? Any Booking-specific pinned overrides below are kept.', 'gather-grove-booking' );
		ob_start();
		?>
( function () {
	var nonce     = <?php echo wp_json_encode( $nonce_js ); ?>;
	var status    = document.getElementById( 'gg-brand-vars-status' );
	var saveBtn   = document.getElementById( 'gg-brand-vars-save' );
	var resyncBtn = document.getElementById( 'gg-brand-resync' );
	var msgSaving = <?php echo wp_json_encode( $msg_saving_js ); ?>;
	var msgResync = <?php echo wp_json_encode( $msg_resync_js ); ?>;
	var msgError  = <?php echo wp_json_encode( $msg_error_js ); ?>;
	function post( action, extra ) {
		if ( status ) { status.textContent = ( 'gather_grove_brand_resync' === action ) ? msgResync : msgSaving; }
		if ( saveBtn ) { saveBtn.disabled = true; }
		if ( resyncBtn ) { resyncBtn.disabled = true; }
		var body = new URLSearchParams();
		body.append( 'action', action );
		body.append( 'nonce', nonce );
		if ( extra ) { Object.keys( extra ).forEach( function ( k ) { body.append( k, extra[ k ] ); } ); }
		fetch( ajaxurl, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body.toString() } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( res ) {
				if ( res && res.success ) { window.location.reload(); return; }
				if ( status ) { status.textContent = ( res && res.data && res.data.message ) ? res.data.message : msgError; }
				if ( saveBtn ) { saveBtn.disabled = false; }
				if ( resyncBtn ) { resyncBtn.disabled = false; }
			} )
			.catch( function () {
				if ( status ) { status.textContent = msgError; }
				if ( saveBtn ) { saveBtn.disabled = false; }
				if ( resyncBtn ) { resyncBtn.disabled = false; }
			} );
	}
	if ( saveBtn ) {
		saveBtn.addEventListener( 'click', function () {
			var extra = {};
			document.querySelectorAll( '.gg-brand-var' ).forEach( function ( el ) {
				extra[ 'values[' + el.getAttribute( 'data-key' ) + ']' ] = el.value;
			} );
			post( 'gather_grove_brand_save_variables', extra );
		} );
	}
	if ( resyncBtn ) {
		resyncBtn.addEventListener( 'click', function () {
			if ( ! window.confirm( <?php echo wp_json_encode( $confirm_js ); ?> ) ) { return; }
			post( 'gather_grove_brand_resync', null );
		} );
	}
} )();
		<?php
		$inline_js = (string) ob_get_clean();
		wp_add_inline_script( 'gather-grove-admin', $inline_js );
		?>
		<?php
	}

	/** AJAX: "Adopt my site brand" — Elementor site globals over the GG defaults. */
	public function ajax_adopt(): void {
		$this->handle_first_run( true );
	}

	/** AJAX: "Start from Gather Grove defaults". */
	public function ajax_defaults(): void {
		$this->handle_first_run( false );
	}

	private function handle_first_run( bool $adopt ): void {
		check_ajax_referer( 'gather_grove_brand_init', 'nonce' );

		if ( ! current_user_can( 'gg_manage_settings' ) ) {
			wp_send_json_error( [ 'message' => esc_html__( 'You do not have permission to do this.', 'gather-grove-booking' ) ], 403 );
		}

		$bridge = new ElementorVariablesBridge();
		if ( ! $bridge->is_available() ) {
			wp_send_json_error( [ 'message' => esc_html__( 'Elementor 4 Variables are not available.', 'gather-grove-booking' ) ], 409 );
		}

		$values = self::default_variable_values();
		if ( $adopt ) {
			// Site globals win where present; background (no Elementor global) keeps the default.
			$values = array_merge( $values, $bridge->read_site_globals() );
		}

		// skip_if_exists=true — never clobber a Variable the studio already created.
		$result = $bridge->write_all( $values, true );
		self::mark_initialized();

		wp_send_json_success(
			[
				'written' => $result['written'],
				'failed'  => $result['failed'],
				'message' => esc_html__( 'Brand Variables created.', 'gather-grove-booking' ),
			]
		);
	}

	/** AJAX: save the edited Variable values from the steady-state panel. */
	public function ajax_save_variables(): void {
		check_ajax_referer( 'gather_grove_brand_init', 'nonce' );

		if ( ! current_user_can( 'gg_manage_settings' ) ) {
			wp_send_json_error( [ 'message' => esc_html__( 'You do not have permission to do this.', 'gather-grove-booking' ) ], 403 );
		}

		$bridge = new ElementorVariablesBridge();
		if ( ! $bridge->is_available() ) {
			wp_send_json_error( [ 'message' => esc_html__( 'Elementor 4 Variables are not available.', 'gather-grove-booking' ) ], 409 );
		}

		// Nonce verified above; sanitize each value per its Variable type.
		$raw    = isset( $_POST['values'] ) && is_array( $_POST['values'] ) ? wp_unslash( $_POST['values'] ) : []; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON blob unslashed + decoded + sanitized element-wise below.
		$values = [];
		foreach ( ElementorVariablesBridge::map() as $key => $cfg ) {
			if ( ! isset( $raw[ $key ] ) ) {
				continue;
			}
			$val = (string) $raw[ $key ];
			if ( ElementorVariablesBridge::TYPE_COLOR === $cfg['type'] ) {
				$hex = sanitize_hex_color( trim( $val ) );
				if ( null !== $hex && '' !== $hex ) {
					$values[ $key ] = $hex;
				}
			} else {
				$clean = preg_replace( '/\s+/', ' ', sanitize_text_field( $val ) );
				if ( '' !== $clean ) {
					$values[ $key ] = $clean;
				}
			}
		}

		$result = $bridge->write_all( $values, false ); // overwrite existing
		wp_send_json_success(
			[
				'written' => $result['written'],
				'message' => esc_html__( 'Brand Variables saved.', 'gather-grove-booking' ),
			]
		);
	}

	/** AJAX: rebuild the Variables from the site's current Elementor globals. */
	public function ajax_resync(): void {
		check_ajax_referer( 'gather_grove_brand_init', 'nonce' );

		if ( ! current_user_can( 'gg_manage_settings' ) ) {
			wp_send_json_error( [ 'message' => esc_html__( 'You do not have permission to do this.', 'gather-grove-booking' ) ], 403 );
		}

		$bridge = new ElementorVariablesBridge();
		if ( ! $bridge->is_available() ) {
			wp_send_json_error( [ 'message' => esc_html__( 'Elementor 4 Variables are not available.', 'gather-grove-booking' ) ], 409 );
		}

		$values = array_merge( self::default_variable_values(), $bridge->read_site_globals() );
		$result = $bridge->write_all( $values, false ); // overwrite from site globals
		wp_send_json_success(
			[
				'written' => $result['written'],
				'message' => esc_html__( 'Re-synced from your site.', 'gather-grove-booking' ),
			]
		);
	}

	/**
	 * AJAX: apply a named palette as the studio's brand.
	 *
	 * Bakes the palette's themed brand + neutral values into the
	 * `gather_grove_style` option (the universal source every Booking widget +
	 * sibling-plugin StyleBridge reads, front and admin) and stores the palette
	 * slug as a marker. On Elementor-4-Variables sites it also syncs the 5 brand
	 * colors into the gg-brand-* Variables so the palette becomes the studio's
	 * real, reusable site brand — and marks brand setup initialized so the
	 * first-run choice card gives way to the steady-state panel.
	 *
	 * Semantic colors (success / error / warning) and fonts are intentionally
	 * untouched — palettes theme brand + neutrals only (see {@see Palettes}).
	 */
	public function ajax_apply_palette(): void {
		check_ajax_referer( 'gather_grove_brand_init', 'nonce' );

		if ( ! current_user_can( 'gg_manage_settings' ) ) {
			wp_send_json_error( [ 'message' => esc_html__( 'You do not have permission to do this.', 'gather-grove-booking' ) ], 403 );
		}

		$slug = isset( $_POST['palette'] ) ? sanitize_key( wp_unslash( $_POST['palette'] ) ) : '';
		if ( ! Palettes::exists( $slug ) ) {
			wp_send_json_error( [ 'message' => esc_html__( 'Unknown palette.', 'gather-grove-booking' ) ], 400 );
		}

		// Bake the themed values into gather_grove_style (preserve fonts /
		// semantics / any other stored keys; overwrite only the themed keys).
		$stored = get_option( self::OPTION_STYLE, [] );
		$stored = is_array( $stored ) ? $stored : [];
		foreach ( Palettes::colors( $slug ) as $key => $hex ) {
			$stored[ $key ] = $hex;
		}
		$stored['palette'] = $slug;
		update_option( self::OPTION_STYLE, $stored );

		// Sync the 5 brand colors into Elementor 4 Variables when available so the
		// palette becomes the site-wide brand, then mark setup initialized.
		$synced = false;
		$bridge = new ElementorVariablesBridge();
		if ( $bridge->is_available() ) {
			$bridge->write_all( Palettes::variable_values( $slug ), false ); // overwrite existing
			self::mark_initialized();
			$synced = true;
		}

		wp_send_json_success(
			[
				'palette'          => $slug,
				'synced_variables' => $synced,
				'message'          => esc_html__( 'Palette applied.', 'gather-grove-booking' ),
			]
		);
	}

	/* ───────────────────────── Section intros ───────────────────────── */

	public function render_identity_intro(): void {
		echo '<p>' . esc_html__( 'Your studio name and logo appear on the public invoice header, email greetings, and the Revenue Trend PNG export from the Reports page.', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * One-shot color-picker init for the whole Brand tab. wp-color-picker is
	 * enqueued by Admin::enqueue_scripts on every gg-booking-settings* page; this
	 * binds every .gg-booking-color-picker field on the page on document-ready
	 * (the Variables-panel pickers, the override fields, and the chart color).
	 */
	private static function emit_color_picker_init(): void {
		// Same Gather Grove brand palette the Email tab + Class color pickers use.
		$palette = \GatherGrove\Booking\Utilities\ClassColorHelper::palette();
		ob_start();
		?>
( function ( $ ) {
	$( function () {
		if ( typeof $.fn.wpColorPicker !== 'function' ) { return; }
		$( '.gg-booking-color-picker' ).wpColorPicker( { palettes: <?php echo wp_json_encode( $palette ); ?> } );
	} );
} )( jQuery );
		<?php
		$inline_js = (string) ob_get_clean();
		wp_add_inline_script( 'gather-grove-admin', $inline_js );
	}

	public function render_colors_intro(): void {
		// Only rendered in the legacy (no Elementor 4 Variables) layout, where
		// these fields ARE the brand editor.
		echo '<p>' . esc_html__( 'Set your brand colors. Blank fields fall through to your Elementor global colors (when Elementor is active) and then to the plugin defaults. Each field placeholder shows the current default.', 'gather-grove-booking' ) . '</p>';
	}

	public function render_typography_intro(): void {
		echo '<p>' . esc_html__( 'Optional studio-wide font overrides. Leave blank to inherit your Elementor typography globals. Use a full CSS font-family stack with multi-word names quoted, e.g. "Open Sans", sans-serif.', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * Intro for the consolidated, collapsed Booking-specific overrides section
	 * (Variables-active layout). The hidden marker tells the rule-149 accordion
	 * to collapse this section by default — overrides are the exception, tucked
	 * out of the way; the Variables panel above is the brand surface.
	 */
	public function render_overrides_intro(): void {
		if ( self::is_initialized() ) {
			echo '<p>' . esc_html__( 'Optional — most studios never need these. Leave a field blank to use your brand Variable above (its placeholder shows the value you’ll get). Fill one only to pin a Booking-specific color or font that overrides your brand for Booking widgets.', 'gather-grove-booking' ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'Optional. Set up your brand above first. Fill a field here only to pin a Booking-specific color or font for Booking widgets — leave them blank otherwise.', 'gather-grove-booking' ) . '</p>';
		}
		echo '<span class="gg-settings-default-collapsed" hidden></span>';
	}

	public function render_reports_intro(): void {
		echo '<p>' . esc_html__( 'Color used for the Revenue Trend line on the Reports page and the matching trend line in the PNG export. Leave blank to use the default Forest tone.', 'gather-grove-booking' ) . '</p>';
	}

	public function render_advanced_intro(): void {
		echo '<p>' . esc_html__( 'Semantic UI colors. Most studios never need to change these — they default to readable success / error / warning conventions. Blank = use the plugin default.', 'gather-grove-booking' ) . '</p>';
	}

	/* ───────────────────────── Brand color reference ───────────────────────── */

	/**
	 * Resolves a color field's EFFECTIVE hex through the brand cascade
	 * (studio override → Elementor 4 Variable, when active → hardcoded default).
	 * Mirrors the resolution {@see render_style_field} previews and that
	 * Frontend::inject_style_defaults() emits, so the swatch shows the real
	 * in-use color.
	 *
	 * @param array{label: string, type: string, group: string, fallback: string, description: string} $cfg
	 */
	private function effective_color( string $field_key, array $cfg ): string {
		$options  = $this->get_style_options();
		$override = isset( $options[ $field_key ] ) ? trim( (string) $options[ $field_key ] ) : '';
		if ( '' !== $override ) {
			return $override;
		}

		// Only the 5 main colors have an Elementor 4 Variable; the rest
		// (text_light / border / success / error / warning) fall straight to
		// the hardcoded default when not overridden.
		if ( $this->variables_active && '' !== (string) ( $this->variable_values[ $field_key ] ?? '' ) ) {
			return (string) $this->variable_values[ $field_key ];
		}

		return (string) $cfg['fallback'];
	}

	/**
	 * Renders the Brand color reference — a click-to-copy swatch grid of the
	 * studio's effective brand colors. Read-only (no settings fields); a quick
	 * reference for grabbing exact hex values to reuse elsewhere (Elementor
	 * controls, third-party design tools, custom CSS).
	 */
	public function render_swatches_intro(): void {
		echo '<p>' . esc_html__( 'Your brand colors currently in use, resolved through your overrides, Variables, and defaults. Click any swatch to copy its hex code.', 'gather-grove-booking' ) . '</p>';

		echo '<div class="gg-brand-swatches">';
		foreach ( self::FIELDS as $field_key => $cfg ) {
			if ( 'color' !== $cfg['type'] ) {
				continue; // fonts aren't swatches.
			}

			$hex     = $this->effective_color( $field_key, $cfg );
			$css_var = '--gg-' . str_replace( '_', '-', $field_key );
			$text    = \GatherGrove\Booking\Utilities\ClassColorHelper::contrast_text( $hex );

			printf(
				'<button type="button" class="gg-brand-swatch" data-gg-copy="%1$s" title="%2$s">'
					. '<span class="gg-brand-swatch__chip" style="background:%1$s;color:%3$s;">%1$s</span>'
					. '<span class="gg-brand-swatch__meta">'
						. '<span class="gg-brand-swatch__label">%4$s</span>'
						. '<code class="gg-brand-swatch__var">%5$s</code>'
					. '</span>'
				. '</button>',
				esc_attr( $hex ),
				/* translators: %s: hex color code. */
				esc_attr( sprintf( __( 'Copy %s', 'gather-grove-booking' ), $hex ) ),
				esc_attr( $text ),
				esc_html( $cfg['label'] ),
				esc_html( $css_var )
			);
		}
		echo '</div>';

		echo '<p class="gg-brand-swatch-status" role="status" aria-live="polite"></p>';

		/* translators: %s: the color value that was copied to the clipboard. */
		$copied_js = __( 'Copied %s to your clipboard', 'gather-grove-booking' );
		$failed_js = __( 'Couldn’t copy — press Ctrl/Cmd-C to copy the highlighted value.', 'gather-grove-booking' );
		ob_start();
		?>
( function () {
	var grid = document.querySelector( '.gg-brand-swatches' );
	if ( ! grid || grid.dataset.ggSwatchBound === '1' ) { return; }
	grid.dataset.ggSwatchBound = '1';

	var status     = document.querySelector( '.gg-brand-swatch-status' );
	var copiedTmpl = <?php echo wp_json_encode( $copied_js ); ?>;
	var failedMsg  = <?php echo wp_json_encode( $failed_js ); ?>;

	function announce( msg ) { if ( status ) { status.textContent = msg; } }

	function flash( btn, hex ) {
		announce( copiedTmpl.replace( '%s', hex ) );
		btn.classList.add( 'is-copied' );
		setTimeout( function () { btn.classList.remove( 'is-copied' ); }, 1200 );
	}

	function legacyCopy( hex, btn ) {
		var tmp = document.createElement( 'input' );
		tmp.value = hex;
		document.body.appendChild( tmp );
		tmp.select();
		try { document.execCommand( 'copy' ); flash( btn, hex ); }
		catch ( e ) { announce( failedMsg ); }
		tmp.remove();
	}

	grid.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest( '[data-gg-copy]' );
		if ( ! btn || ! grid.contains( btn ) ) { return; }
		var hex = btn.getAttribute( 'data-gg-copy' );
		if ( navigator.clipboard && navigator.clipboard.writeText ) {
			navigator.clipboard.writeText( hex ).then(
				function () { flash( btn, hex ); },
				function () { legacyCopy( hex, btn ); }
			);
		} else {
			legacyCopy( hex, btn );
		}
	} );
} )();
		<?php
		$inline_js = (string) ob_get_clean();
		wp_add_inline_script( 'gather-grove-admin', $inline_js );
	}

	/* ───────────────────────── --gg-* field renderer ───────────────────────── */

	/**
	 * Renders one --gg-* color/font field (stored in gather_grove_style).
	 *
	 * @param array{label: string, type: string, group: string, fallback: string, description: string} $cfg
	 */
	private function render_style_field( string $field_key, array $cfg ): void {
		$options = $this->get_style_options();
		$value   = isset( $options[ $field_key ] ) ? (string) $options[ $field_key ] : '';
		$name    = self::OPTION_STYLE . '[' . $field_key . ']';
		$id      = 'gg_brand_' . $field_key;

		// When Variables drive the brand, the placeholder shows the live Variable
		// value ("blank = your brand color/font"); otherwise the hardcoded default.
		$has_var = $this->variables_active
			&& isset( $this->variable_values[ $field_key ] )
			&& '' !== (string) $this->variable_values[ $field_key ];

		if ( 'color' === $cfg['type'] ) {
			$placeholder = $has_var ? (string) $this->variable_values[ $field_key ] : (string) $cfg['fallback'];
			printf(
				'<input type="text" id="%s" name="%s" value="%s" class="gg-booking-color-picker" data-default-color="%s" placeholder="%s" />',
				esc_attr( $id ),
				esc_attr( $name ),
				esc_attr( $value ),
				esc_attr( $placeholder ),
				esc_attr( $placeholder )
			);
		} else {
			$placeholder = $has_var ? (string) $this->variable_values[ $field_key ] : __( 'inherit', 'gather-grove-booking' );
			printf(
				'<input type="text" id="%s" name="%s" value="%s" class="regular-text" placeholder="%s" />',
				esc_attr( $id ),
				esc_attr( $name ),
				esc_attr( $value ),
				esc_attr( $placeholder )
			);
		}

		echo '<p class="description">' . esc_html( $cfg['description'] ) . '</p>';
	}

	/* ───────────────────── Studio identity + chart fields ───────────────────── */

	public function render_studio_name_field(): void {
		$options = $this->get_branding_options();
		$value   = sanitize_text_field( (string) ( $options['studio_name'] ?? '' ) );

		printf(
			'<input type="text" id="gg_brand_studio_name" name="%s" value="%s" class="regular-text" placeholder="%s" />',
			esc_attr( self::OPTION_BRANDING . '[studio_name]' ),
			esc_attr( $value ),
			esc_attr( (string) get_bloginfo( 'name' ) )
		);

		echo '<p class="description">' . esc_html__( 'Your studio or business name. Leave blank to fall back to your WordPress site title.', 'gather-grove-booking' ) . '</p>';
	}

	public function render_studio_logo_field(): void {
		$options  = $this->get_branding_options();
		$logo_id  = absint( $options['studio_logo_id'] ?? 0 );
		$logo_url = $logo_id ? wp_get_attachment_image_url( $logo_id, 'medium' ) : '';

		echo '<div id="gg-booking-logo-preview" style="margin-bottom:8px;">';
		if ( $logo_url ) {
			echo '<img src="' . esc_url( $logo_url ) . '" style="max-height:80px;max-width:300px;" />';
		}
		echo '</div>';
		printf(
			'<input type="hidden" id="gg_studio_logo_id" name="%s" value="%s" />',
			esc_attr( self::OPTION_BRANDING . '[studio_logo_id]' ),
			esc_attr( (string) $logo_id )
		);
		echo '<button type="button" class="button" id="gg-booking-upload-logo">' . esc_html__( 'Select logo', 'gather-grove-booking' ) . '</button> ';
		echo '<button type="button" class="button" id="gg-booking-remove-logo"' . ( ! $logo_id ? ' style="display:none;"' : '' ) . '>' . esc_html__( 'Remove', 'gather-grove-booking' ) . '</button>';
		echo '<p class="description">' . esc_html__( 'Used in the public invoice header, email header, and the Revenue Trend PNG export header. Recommended max height: 80px.', 'gather-grove-booking' ) . '</p>';
	}

	public function render_chart_primary_color_field(): void {
		$options = $this->get_branding_options();
		$value   = (string) ( $options['chart_primary_color'] ?? '' );

		printf(
			'<input type="text" id="gg_brand_chart_primary_color" name="%s" value="%s" class="gg-booking-color-picker" data-default-color="%s" placeholder="%s" />',
			esc_attr( self::OPTION_BRANDING . '[chart_primary_color]' ),
			esc_attr( $value ),
			esc_attr( self::CHART_PRIMARY_FALLBACK ),
			esc_attr( self::CHART_PRIMARY_FALLBACK )
		);

		echo '<p class="description">' . esc_html__( 'Used for the Revenue Trend line on the Reports page and the matching trend line in the PNG export. Blank = use the default Forest tone.', 'gather-grove-booking' ) . '</p>';
	}

	/* ───────────────────────────── Sanitizers ───────────────────────────── */

	/**
	 * Sanitizes the `gather_grove_style` option (colors + fonts). Colors run
	 * through sanitize_hex_color (invalid → dropped so the fallback kicks in);
	 * fonts use sanitize_text_field with internal whitespace collapsed.
	 *
	 * @param mixed $input
	 * @return array<string, string>
	 */
	public function sanitize_style( mixed $input ): array {
		if ( ! is_array( $input ) ) {
			return [];
		}

		$clean = [];

		foreach ( self::FIELDS as $field_key => $cfg ) {
			$raw = isset( $input[ $field_key ] ) ? trim( (string) $input[ $field_key ] ) : '';

			if ( '' === $raw ) {
				continue;
			}

			if ( 'color' === $cfg['type'] ) {
				$validated = sanitize_hex_color( $raw );
				if ( null !== $validated && '' !== $validated ) {
					$clean[ $field_key ] = $validated;
				}
				continue;
			}

			$clean[ $field_key ] = preg_replace( '/\s+/', ' ', sanitize_text_field( $raw ) );
		}

		// Keep the palette marker truthful: derive it from the saved colors. When
		// the themed brand + neutral values exactly match a named palette, stamp
		// that slug; when the studio has hand-edited away from every palette, the
		// marker is dropped (the theme reads as "customized"). This runs on the
		// standard "Save Changes" submit, which doesn't round-trip the marker.
		$matched = Palettes::match( $clean );
		if ( '' !== $matched ) {
			$clean['palette'] = $matched;
		}

		return $clean;
	}

	/**
	 * Sanitizes the `gather_grove_branding` option (studio name, logo, chart color).
	 *
	 * @param mixed $input
	 * @return array<string, scalar>
	 */
	public function sanitize_branding( mixed $input ): array {
		if ( ! is_array( $input ) ) {
			return [];
		}

		$clean = [];

		$studio_name = isset( $input['studio_name'] ) ? sanitize_text_field( (string) $input['studio_name'] ) : '';
		if ( '' !== $studio_name ) {
			$clean['studio_name'] = $studio_name;
		}

		$logo_id = isset( $input['studio_logo_id'] ) ? absint( $input['studio_logo_id'] ) : 0;
		if ( $logo_id > 0 && wp_attachment_is_image( $logo_id ) ) {
			$clean['studio_logo_id'] = $logo_id;
		}

		$color = isset( $input['chart_primary_color'] ) ? trim( (string) $input['chart_primary_color'] ) : '';
		if ( '' !== $color ) {
			$validated = sanitize_hex_color( $color );
			if ( null !== $validated && '' !== $validated ) {
				$clean['chart_primary_color'] = $validated;
			}
		}

		return $clean;
	}

	/* ───────────────────────────── Option getters ───────────────────────────── */

	/**
	 * @return array<string, string>
	 */
	private function get_style_options(): array {
		$stored = get_option( self::OPTION_STYLE, [] );
		return is_array( $stored ) ? $stored : [];
	}

	/**
	 * @return array<string, scalar>
	 */
	private function get_branding_options(): array {
		$stored = get_option( self::OPTION_BRANDING, [] );
		return is_array( $stored ) ? $stored : [];
	}
}
