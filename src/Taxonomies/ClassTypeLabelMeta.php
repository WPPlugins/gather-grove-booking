<?php
/**
 * Per-Class-Type label override fields on the ggrove_class_type taxonomy
 * admin screens. Lets studios keep "Class" globally but render specific
 * types as "Workshop" or "Gathering" or "Session".
 *
 * Stores one term meta entry (since v0.7.92):
 *   gg_class_type_label_singular — e.g. "Workshop"
 *
 * The plural form is derived automatically from the singular via
 * `LabelHelper::pluralize()`, with the
 * `gather_grove/class_type/plural_label` filter for irregular cases.
 * Pre-v0.7.92 installs may still have `gg_class_type_label_plural` term
 * meta on file; LabelHelper honors it as legacy back-compat.
 *
 * Blank value inherits the global Custom Labels override (rule 124),
 * which itself falls back to the hardcoded "Class" / "Classes" default
 * when the studio hasn't set anything in General Settings.
 *
 * Mirrors the ClassCategoryColorMeta pattern (color picker on
 * ggrove_class_category) for UI consistency.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Taxonomies;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Utilities\LabelHelper;

final class ClassTypeLabelMeta {

	public const META_SINGULAR = 'gg_class_type_label_singular';
	public const META_PLURAL   = 'gg_class_type_label_plural';

	private const NONCE_ACTION = 'gather_grove_save_class_type_label';
	private const NONCE_NAME   = 'gather_grove_class_type_label_nonce';

	/**
	 * Registers hooks. Called from Plugin::init() alongside taxonomy
	 * registration.
	 */
	public function init(): void {
		add_action( 'ggrove_class_type_add_form_fields',  [ $this, 'render_add_fields' ] );
		add_action( 'ggrove_class_type_edit_form_fields', [ $this, 'render_edit_fields' ] );
		add_action( 'created_ggrove_class_type',          [ $this, 'save' ] );
		add_action( 'edited_ggrove_class_type',           [ $this, 'save' ] );

		add_filter( 'manage_edit-ggrove_class_type_columns',  [ $this, 'add_label_columns' ] );
		add_filter( 'manage_ggrove_class_type_custom_column', [ $this, 'render_label_column' ], 10, 3 );
	}

	/**
	 * "Add New Class Type" form fields.
	 */
	public function render_add_fields(): void {
		$defaults = LabelHelper::all();
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME );
		?>
		<div class="form-field">
			<label for="gg_class_type_label_singular"><?php esc_html_e( 'Label Override (optional)', 'gather-grove-booking' ); ?></label>
			<input type="text"
				   name="gg_class_type_label_singular"
				   id="gg_class_type_label_singular"
				   value=""
				   placeholder="<?php echo esc_attr( $defaults['class_singular'] ); ?>"
			/>
			<p><?php
				printf(
					/* translators: %s: current global singular label, e.g. "Class" */
					esc_html__( 'Leave blank to inherit the global label (currently "%s"). Useful when one Class Type should render as "Workshop" or "Gathering" while others stay "Class". The plural is derived automatically (e.g. "Workshop" → "Workshops").', 'gather-grove-booking' ),
					esc_html( $defaults['class_singular'] )
				);
			?></p>
		</div>
		<?php
	}

	/**
	 * "Edit Class Type" form fields.
	 *
	 * @param \WP_Term $term The term being edited.
	 */
	public function render_edit_fields( \WP_Term $term ): void {
		$defaults = LabelHelper::all();
		$singular = (string) get_term_meta( $term->term_id, self::META_SINGULAR, true );
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME );
		?>
		<tr class="form-field">
			<th scope="row">
				<label for="gg_class_type_label_singular"><?php esc_html_e( 'Label Override', 'gather-grove-booking' ); ?></label>
			</th>
			<td>
				<input type="text"
					   name="gg_class_type_label_singular"
					   id="gg_class_type_label_singular"
					   value="<?php echo esc_attr( $singular ); ?>"
					   class="regular-text"
					   placeholder="<?php echo esc_attr( $defaults['class_singular'] ); ?>"
				/>
				<p class="description"><?php
					printf(
						/* translators: %s: current global singular label */
						esc_html__( 'Optional. Leave blank to inherit the global label (currently "%s"). Frontend widgets and emails use this override when a class with this type is displayed. The plural is derived automatically (e.g. "Workshop" → "Workshops").', 'gather-grove-booking' ),
						esc_html( $defaults['class_singular'] )
					);
				?></p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Adds a "Label" column to the Class Type list table so studios can
	 * see at a glance which types have overrides set.
	 *
	 * @param array<string,string> $columns
	 * @return array<string,string>
	 */
	public function add_label_columns( array $columns ): array {
		$new = [];
		foreach ( $columns as $key => $label ) {
			$new[ $key ] = $label;
			if ( 'name' === $key ) {
				$new['gg_class_type_label'] = esc_html__( 'Label Override', 'gather-grove-booking' );
			}
		}
		return $new;
	}

	/**
	 * Renders the Label column content.
	 *
	 * @param string $content   Existing content (passed through for other columns).
	 * @param string $column    Column name.
	 * @param int    $term_id   Term ID.
	 */
	public function render_label_column( string $content, string $column, int $term_id ): string {
		if ( 'gg_class_type_label' !== $column ) {
			return $content;
		}

		$singular = (string) get_term_meta( $term_id, self::META_SINGULAR, true );

		if ( '' === $singular ) {
			return '<span style="color:#999;">&mdash;</span>';
		}

		return esc_html( $singular );
	}

	/**
	 * Saves the label term meta on create/update.
	 *
	 * @param int $term_id The term ID being saved.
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

		// Singular only — plural is derived from singular via
		// LabelHelper::pluralize() with the
		// `gather_grove/class_type/plural_label` filter. Legacy
		// META_PLURAL term meta is still read by LabelHelper for
		// back-compat but no new writes go through here.
		$singular = sanitize_text_field( wp_unslash( $_POST['gg_class_type_label_singular'] ?? '' ) );

		if ( '' !== $singular ) {
			update_term_meta( $term_id, self::META_SINGULAR, $singular );
		} else {
			delete_term_meta( $term_id, self::META_SINGULAR );
		}
	}
}
