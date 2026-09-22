<?php
/**
 * Adds a color picker field to the ggrove_class_category taxonomy admin screens.
 *
 * Stores the chosen color in term meta under key 'gg_category_color'.
 * The color picker uses the same curated palette as the class meta box
 * so the two UIs feel unified.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Taxonomies;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Utilities\ClassColorHelper;

final class ClassCategoryColorMeta {

	public const META_KEY = 'gg_category_color';
	private const NONCE_ACTION = 'gather_grove_save_category_color';
	private const NONCE_NAME   = 'gather_grove_category_color_nonce';

	/**
	 * Registers hooks. Called from Plugin::init() alongside taxonomy registration.
	 */
	public function init(): void {
		add_action( 'ggrove_class_category_add_form_fields',  [ $this, 'render_add_field' ] );
		add_action( 'ggrove_class_category_edit_form_fields', [ $this, 'render_edit_field' ] );
		add_action( 'created_ggrove_class_category',          [ $this, 'save' ] );
		add_action( 'edited_ggrove_class_category',           [ $this, 'save' ] );
		// Auto-assign a distinct palette color to new categories that have no
		// explicit color. Priority 20 so it runs AFTER save() (priority 10) —
		// an explicit form choice always wins. Creation-only: editing a
		// category to blank intentionally falls back to the plugin default.
		add_action( 'created_ggrove_class_category',          [ $this, 'maybe_auto_assign_color' ], 20 );
		add_action( 'admin_enqueue_scripts',              [ $this, 'enqueue_scripts' ] );

		add_filter( 'manage_edit-ggrove_class_category_columns',  [ $this, 'add_color_column' ] );
		add_filter( 'manage_ggrove_class_category_custom_column', [ $this, 'render_color_column' ], 10, 3 );

		// Color field inside the term-list Quick Edit panel (save() already
		// runs on edited_ggrove_class_category, so no extra save hook is needed —
		// the inline submit posts the same nonce + gg_category_color field).
		add_action( 'quick_edit_custom_box', [ $this, 'render_quick_edit_field' ], 10, 3 );
	}

	/**
	 * Enqueues wp-color-picker only on ggrove_class_category taxonomy screens.
	 */
	public function enqueue_scripts( string $hook ): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return;
		}
		// Fires on edit-tags.php and term.php for our taxonomy.
		if (
			! in_array( $hook, [ 'edit-tags.php', 'term.php' ], true ) ||
			'ggrove_class_category' !== ( $screen->taxonomy ?? '' )
		) {
			return;
		}

		wp_enqueue_style( 'wp-color-picker' );
		wp_enqueue_script( 'wp-color-picker' );

		// Inline script: initialise the color picker with the GG palette.
		// Scoped to .form-field so it only wires the Add/Edit form pickers and
		// never the hidden Quick Edit template field (which must stay plain
		// until its inline row is cloned — see gg-category-quick-edit.js).
		$palette_json = wp_json_encode( ClassColorHelper::palette() );
		wp_add_inline_script(
			'wp-color-picker',
			'(function($){ $(function(){ $(".form-field .gg-booking-category-color-picker").wpColorPicker({ palettes: ' . $palette_json . ' }); }); })(jQuery);'
		);

		// Quick Edit colour picker (term list table only — inline-edit-tax is
		// not present on term.php). Depends on wp-color-picker + WP's own
		// inline edit script so our inlineEditTax.edit override binds after it.
		if ( 'edit-tags.php' === $hook ) {
			wp_enqueue_script(
				'gather-grove-category-quick-edit',
				GATHER_GROVE_PLUGIN_URL . 'assets/admin/js/gg-category-quick-edit.js',
				[ 'jquery', 'wp-color-picker', 'inline-edit-tax' ],
				GATHER_GROVE_VERSION,
				true
			);
			wp_localize_script( 'gather-grove-category-quick-edit', 'gatherGroveCategoryQuickEdit', [
				'palette'      => ClassColorHelper::palette(),
				'defaultColor' => ClassColorHelper::DEFAULT_COLOR,
			] );
		}
	}

	/**
	 * Renders the color field on the "Add Category" form.
	 */
	public function render_add_field(): void {
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME );
		?>
		<div class="form-field">
			<label for="gg_category_color"><?php esc_html_e( 'Category Color', 'gather-grove-booking' ); ?></label>
			<input type="text"
				   name="gg_category_color"
				   id="gg_category_color"
				   class="gg-booking-category-color-picker"
				   value="<?php echo esc_attr( ClassColorHelper::DEFAULT_COLOR ); ?>"
			/>
			<p><?php esc_html_e( 'Classes in this category inherit this color unless they have their own color set.', 'gather-grove-booking' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Renders the color field on the "Edit Category" form.
	 *
	 * @param \WP_Term $term  The term being edited.
	 */
	public function render_edit_field( \WP_Term $term ): void {
		$saved = (string) get_term_meta( $term->term_id, self::META_KEY, true );
		$value = sanitize_hex_color( $saved ) ?: ClassColorHelper::DEFAULT_COLOR;
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME );
		?>
		<tr class="form-field">
			<th scope="row">
				<label for="gg_category_color"><?php esc_html_e( 'Category Color', 'gather-grove-booking' ); ?></label>
			</th>
			<td>
				<input type="text"
					   name="gg_category_color"
					   id="gg_category_color"
					   class="gg-booking-category-color-picker"
					   value="<?php echo esc_attr( $value ); ?>"
				/>
				<p class="description">
					<?php esc_html_e( 'Classes in this category inherit this color unless they have their own color set.', 'gather-grove-booking' ); ?>
				</p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Inserts a Color column after the Name column on the taxonomy list table.
	 *
	 * @param array $columns Existing columns.
	 * @return array Modified columns.
	 */
	public function add_color_column( array $columns ): array {
		$new = [];
		foreach ( $columns as $key => $label ) {
			$new[ $key ] = $label;
			if ( 'name' === $key ) {
				$new['gg_category_color'] = esc_html__( 'Color', 'gather-grove-booking' );
			}
		}
		return $new;
	}

	/**
	 * Renders a color swatch + hex code for the Color column.
	 *
	 * Taxonomy column filters return a string (unlike post column actions,
	 * which echo). An unset value renders an em dash so the column never
	 * looks broken for categories without a color saved.
	 *
	 * @param string $content   Existing content (passed through for other columns).
	 * @param string $column    Column name.
	 * @param int    $term_id   Term ID.
	 * @return string
	 */
	public function render_color_column( string $content, string $column, int $term_id ): string {
		if ( 'gg_category_color' !== $column ) {
			return $content;
		}

		$saved = (string) get_term_meta( $term_id, self::META_KEY, true );
		$color = sanitize_hex_color( $saved );

		// The .gg-cat-color-value wrapper carries the raw hex in data-color so
		// the Quick Edit JS can seed the inline picker (WP doesn't populate
		// custom inline fields). Empty data-color → JS falls back to default.
		if ( ! $color ) {
			return '<span class="gg-cat-color-value" data-color="">'
				. '<span style="color:#999;">&mdash;</span></span>';
		}

		return sprintf(
			'<span class="gg-cat-color-value" data-color="%1$s">'
				. '<span style="display:inline-flex;align-items:center;gap:8px;">'
				. '<span aria-hidden="true" style="display:inline-block;width:18px;height:18px;border-radius:3px;border:1px solid #c3c4c7;background:%1$s;"></span>'
				. '<code style="background:transparent;padding:0;font-size:12px;">%2$s</code>'
				. '</span>'
			. '</span>',
			esc_attr( $color ),
			esc_html( strtoupper( $color ) )
		);
	}

	/**
	 * Renders the colour field inside the term-list Quick Edit panel.
	 *
	 * Fires from WP's WP_Terms_List_Table::inline_edit() once per custom column
	 * with ( $column_name, 'edit-tags', $taxonomy ). The field uses a distinct
	 * class so the page-load picker init skips it; gg-category-quick-edit.js
	 * seeds the value + mounts wp-color-picker once the inline row is cloned.
	 * The shared {@see save()} handler persists it on edited_ggrove_class_category.
	 *
	 * @param string $column_name The column the box is rendered under.
	 * @param string $screen_type WP passes the literal 'edit-tags' for terms.
	 * @param string $taxonomy    The taxonomy of the list screen.
	 */
	public function render_quick_edit_field( string $column_name, string $screen_type, string $taxonomy = '' ): void {
		if ( self::META_KEY !== $column_name || 'ggrove_class_category' !== $taxonomy ) {
			return;
		}

		// No referer field — inline save is AJAX and serializes the row inputs.
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME, false );
		?>
		<fieldset class="inline-edit-col-left">
			<div class="inline-edit-col">
				<label class="inline-edit-group">
					<span class="title"><?php esc_html_e( 'Category Color', 'gather-grove-booking' ); ?></span>
					<span class="input-text-wrap">
						<input type="text"
							   name="gg_category_color"
							   class="gg-booking-category-color-quickedit"
							   value=""
						/>
					</span>
				</label>
				<?php // Populate guard — JS flips this to '1' after seeding (see save()). ?>
				<input type="hidden" name="gg_category_color_qe" class="gg-cat-qe-ready" value="0">
			</div>
		</fieldset>
		<?php
	}

	/**
	 * Saves the color term meta on create/update.
	 *
	 * @param int $term_id  The term ID being saved.
	 */
	public function save( int $term_id ): void {
		if ( ! isset( $_POST[ self::NONCE_NAME ] ) ) {
			return;
		}
		if ( ! wp_verify_nonce(
			sanitize_text_field( wp_unslash( $_POST[ self::NONCE_NAME ] ) ),
			self::NONCE_ACTION
		) ) {
			return;
		}
		if ( ! current_user_can( 'gg_manage_classes' ) ) {
			return;
		}

		// Quick Edit populate guard: the inline submit carries a marker the JS
		// flips to '1' only after seeding the colour from the row. If the marker
		// is present but not '1' (populate JS failed / blocked), skip the write
		// so a stale/empty inline field can't clobber the saved colour. The
		// full Add/Edit forms never render the marker, so they're unaffected.
		if ( isset( $_POST['gg_category_color_qe'] )
			&& '1' !== sanitize_text_field( wp_unslash( $_POST['gg_category_color_qe'] ) )
		) {
			return;
		}

		$color = sanitize_hex_color( wp_unslash( $_POST['gg_category_color'] ?? '' ) );
		if ( $color ) {
			update_term_meta( $term_id, self::META_KEY, $color );
		} else {
			delete_term_meta( $term_id, self::META_KEY );
		}
	}

	/**
	 * Auto-assigns a distinct palette color to a newly-created category that
	 * has no explicit color, so schedules look vibrant out of the box without
	 * the studio having to pick. Runs only on term creation (not edit), and
	 * never overwrites an explicit choice — manual picks always win. Any
	 * category created programmatically (Quick Edit, REST, the demo seeder)
	 * therefore lands with a distinct color automatically.
	 *
	 * @param int $term_id The newly-created term ID.
	 */
	public function maybe_auto_assign_color( int $term_id ): void {
		$existing = (string) get_term_meta( $term_id, self::META_KEY, true );
		if ( '' !== $existing && sanitize_hex_color( $existing ) ) {
			return; // An explicit color already won (Add Category form).
		}

		update_term_meta( $term_id, self::META_KEY, $this->next_distinct_color( $term_id ) );
	}

	/**
	 * Picks the palette color least used across existing categories. Tallies
	 * usage, then delegates the choice to the pure {@see pick_least_used()}
	 * so the selection logic is unit-testable without WP term internals.
	 *
	 * @param int $exclude_term_id Term to exclude from the usage tally.
	 * @return string A hex color from the curated palette.
	 */
	private function next_distinct_color( int $exclude_term_id = 0 ): string {
		$palette = ClassColorHelper::palette();
		$used    = [];

		$terms = get_terms(
			[
				'taxonomy'   => 'ggrove_class_category',
				'hide_empty' => false,
				'fields'     => 'ids',
				'exclude'    => $exclude_term_id ? [ $exclude_term_id ] : [],
			]
		);

		if ( is_array( $terms ) ) {
			foreach ( $terms as $tid ) {
				$color = (string) get_term_meta( (int) $tid, self::META_KEY, true );
				if ( '' !== $color ) {
					$used[] = $color;
				}
			}
		}

		return self::pick_least_used( $palette, $used );
	}

	/**
	 * Returns the palette color least represented in $used, preferring unused
	 * colors and breaking ties in palette order. So the first N categories
	 * (N = palette size) each get a distinct color before any repeats, and
	 * repeats then spread evenly. Pure + case-insensitive — testable in
	 * isolation.
	 *
	 * @param string[] $palette Curated hex palette (assumed non-empty).
	 * @param string[] $used    Hex colors already in use across categories.
	 * @return string  A hex color drawn from $palette.
	 */
	public static function pick_least_used( array $palette, array $used ): string {
		$counts = [];
		foreach ( $palette as $color ) {
			$counts[ strtolower( $color ) ] = 0;
		}
		foreach ( $used as $color ) {
			$key = strtolower( (string) $color );
			if ( isset( $counts[ $key ] ) ) {
				++$counts[ $key ];
			}
		}

		$best       = $palette[0];
		$best_count = PHP_INT_MAX;
		foreach ( $palette as $color ) {
			$c = $counts[ strtolower( $color ) ];
			if ( $c < $best_count ) {
				$best_count = $c;
				$best       = $color;
				if ( 0 === $c ) {
					break; // Unused — nothing beats this.
				}
			}
		}

		return $best;
	}
}
