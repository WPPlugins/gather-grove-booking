<?php
/**
 * Quick Edit enrichment — inline image (+ optional description) edit fields.
 *
 * Adds Gather Grove fields to the WP Quick Edit (inline edit) panel on GG CPT
 * list screens (rule 11 / first-client feedback #11). Classes are wired first
 * and expose two image pickers — Featured Image + Flyer; the FIELD_CONFIG
 * registry makes extending to the other meta-description CPTs (Instructors /
 * Locations / Rooms / Services / Packages) a one-line addition each.
 *
 * Design + constraints (from the feasibility spike):
 *  - Each CPT entry declares an ordered `images` list (key => storage) plus an
 *    optional `description_meta`. Classes drop the description (it made the
 *    inline panel tall and is better edited in the full editor) in favour of
 *    the Featured + Flyer image pair; the description mechanism stays for the
 *    other CPTs, where the bio/description postmeta textarea is still useful.
 *  - "Description" is a postmeta textarea (e.g. gg_instructor_bio), NOT
 *    post_content — these CPTs have no 'editor' support, so a plain inline
 *    textarea is a faithful match. ggrove_waiver (real editor) is excluded.
 *  - Image storage is per-image: 'thumbnail' = _thumbnail_id via
 *    set_post_thumbnail(); 'meta' = an attachment-id postmeta key (the flyer is
 *    gg_class_flyer_id). Both follow rule 118's validation — only real image
 *    attachments are stored; anything else clears the slot rather than writing a
 *    bad id. Quick Edit now co-writes Featured + Flyer for ggrove_class; the gallery
 *    + the full image UI still live in ClassMetaBox (rule 118).
 *  - WordPress does NOT auto-populate custom Quick Edit fields, so the current
 *    values are fetched by AJAX when the inline editor opens. A `gg_qe_ready`
 *    flag (set by the populate JS) guards the save: if populate didn't run, the
 *    fields hold empty/stale values and we skip — so a failed populate can
 *    never clobber the saved description or images.
 *  - quick_edit_custom_box only fires for CPTs that expose at least one custom
 *    column; ggrove_class does. Bulk Edit is intentionally NOT wired (you don't
 *    bulk-set a description or image).
 *
 * @package GatherGrove\Booking\Admin\QuickEdit
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\QuickEdit;

defined( 'ABSPATH' ) || exit;

use WP_Post;

final class QuickEditService {

	private const NONCE_ACTION = 'gather_grove_quick_edit';
	private const NONCE_FIELD  = 'gather_grove_qe_nonce';

	/**
	 * post_type => field config.
	 *   description_meta : meta key for the textarea, or '' to omit.
	 *   images           : ordered key => image-slot config. Each slot:
	 *                        storage : 'thumbnail' (_thumbnail_id) | 'meta'.
	 *                        meta    : attachment-id meta key (storage='meta').
	 *                        label   : English source label (see IMAGE_LABELS
	 *                                  for the translated render label).
	 *
	 * @var array<string, array{description_meta: string, images: array<string, array{storage: string, meta?: string, label?: string}>}>
	 */
	private const FIELD_CONFIG = [
		'ggrove_class' => [
			// Description dropped for Classes — see class docblock. The image
			// pair below is what shows in the panel.
			'description_meta' => '',
			'images'           => [
				'featured' => [ 'storage' => 'thumbnail', 'label' => 'Featured Image' ],
				'flyer'    => [ 'storage' => 'meta', 'meta' => 'gg_class_flyer_id', 'label' => 'Flyer' ],
			],
		],
		// Extend once the Classes pass is validated — each is a one-liner. These
		// CPTs have no flyer, so they expose Description + Featured only:
		// 'ggrove_instructor' => [ 'description_meta' => 'gg_instructor_bio',      'images' => [ 'featured' => [ 'storage' => 'thumbnail', 'label' => 'Photo' ] ] ],
		// 'ggrove_location'   => [ 'description_meta' => 'gg_location_description', 'images' => [ 'featured' => [ 'storage' => 'thumbnail', 'label' => 'Featured Image' ] ] ],
		// 'ggrove_room'       => [ 'description_meta' => 'gg_room_description',     'images' => [ 'featured' => [ 'storage' => 'thumbnail', 'label' => 'Featured Image' ] ] ],
		// 'ggrove_service'    => [ 'description_meta' => 'gg_service_description',  'images' => [ 'featured' => [ 'storage' => 'thumbnail', 'label' => 'Featured Image' ] ] ],
		// 'ggrove_package'    => [ 'description_meta' => 'gg_package_description',  'images' => [ 'featured' => [ 'storage' => 'thumbnail', 'label' => 'Featured Image' ] ] ],
	];

	/**
	 * Translated render labels keyed by image slot. Kept here (not in the const
	 * FIELD_CONFIG, which can't call __()) so string extraction sees them; the
	 * config 'label' is the English fallback for any unmapped key.
	 *
	 * @return array<string, string>
	 */
	private function image_labels(): array {
		return [
			'featured' => __( 'Featured Image', 'gather-grove-booking' ),
			'flyer'    => __( 'Flyer', 'gather-grove-booking' ),
			'photo'    => __( 'Photo', 'gather-grove-booking' ),
		];
	}

	/**
	 * Per-request guard so the box renders once per inline row even though
	 * quick_edit_custom_box fires for every custom column.
	 *
	 * @var array<string, bool>
	 */
	private array $rendered = [];

	public function init(): void {
		add_action( 'quick_edit_custom_box',     [ $this, 'render_box' ], 10, 2 );
		add_action( 'save_post',                  [ $this, 'save' ], 10, 2 );
		add_action( 'admin_enqueue_scripts',      [ $this, 'enqueue' ] );
		add_action( 'wp_ajax_gather_grove_quick_edit_get',  [ $this, 'ajax_get' ] );
	}

	/**
	 * Renders the Quick Edit fields. Fires once per custom column, so we guard
	 * to a single render per post type.
	 *
	 * @param string $column_name The column the box is being rendered under.
	 * @param string $post_type   The current list-screen post type.
	 */
	public function render_box( string $column_name, string $post_type ): void {
		if ( ! isset( self::FIELD_CONFIG[ $post_type ] ) ) {
			return;
		}
		if ( isset( $this->rendered[ $post_type ] ) ) {
			return;
		}
		$this->rendered[ $post_type ] = true;

		$config = self::FIELD_CONFIG[ $post_type ];

		echo '<fieldset class="inline-edit-col-left gg-qe-fieldset"><div class="inline-edit-col">';
		echo '<h4 class="gg-qe-heading">' . esc_html__( 'Gather Grove', 'gather-grove-booking' ) . '</h4>';
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );
		// Set to '1' by the populate JS once the AJAX fetch fills the fields;
		// the save handler refuses to write unless it's '1' (see class docblock).
		echo '<input type="hidden" name="gg_qe_ready" class="gg-qe-ready" value="0">';

		if ( '' !== (string) ( $config['description_meta'] ?? '' ) ) {
			echo '<label class="inline-edit-group gg-qe-field gg-qe-field--description">';
			echo '<span class="title">' . esc_html__( 'Description', 'gather-grove-booking' ) . '</span>';
			echo '<textarea name="gg_qe_description" class="gg-qe-description" rows="3"></textarea>';
			echo '</label>';
		}

		$images = (array) ( $config['images'] ?? [] );
		if ( $images ) {
			$labels = $this->image_labels();
			echo '<div class="gg-qe-images-row">';
			foreach ( $images as $key => $img ) {
				$label = $labels[ $key ] ?? (string) ( $img['label'] ?? ucfirst( (string) $key ) );
				echo '<div class="inline-edit-group gg-qe-field gg-qe-field--image" data-gg-qe-image="' . esc_attr( (string) $key ) . '" data-frame-title="' . esc_attr( $label ) . '">';
				echo '<span class="title">' . esc_html( $label ) . '</span>';
				echo '<span class="gg-qe-image">';
				echo '<span class="gg-qe-image__preview" aria-hidden="true"></span>';
				echo '<span class="gg-qe-image__actions">';
				echo '<button type="button" class="button button-small gg-qe-image__set">' . esc_html__( 'Set image', 'gather-grove-booking' ) . '</button> ';
				echo '<button type="button" class="button-link gg-qe-image__remove">' . esc_html__( 'Remove', 'gather-grove-booking' ) . '</button>';
				echo '</span>';
				echo '<input type="hidden" name="gg_qe_image_id[' . esc_attr( (string) $key ) . ']" class="gg-qe-image-id" value="">';
				echo '</span>';
				echo '</div>';
			}
			echo '</div>';
		}

		echo '</div></fieldset>';
	}

	/**
	 * AJAX populate. The inline editor opens, then the JS fetches the current
	 * field values from here so a custom Quick Edit field shows its real value
	 * (WP only auto-populates its built-in fields).
	 */
	public function ajax_get(): void {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );

		$post_id = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
		$post    = $post_id ? get_post( $post_id ) : null;

		if ( ! ( $post instanceof WP_Post ) || ! isset( self::FIELD_CONFIG[ $post->post_type ] ) ) {
			wp_send_json_error( [ 'message' => 'invalid_post' ], 400 );
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( [ 'message' => 'forbidden' ], 403 );
		}

		$config = self::FIELD_CONFIG[ $post->post_type ];
		$data   = [
			'description' => '',
			'images'      => [],
		];

		if ( '' !== (string) ( $config['description_meta'] ?? '' ) ) {
			$data['description'] = (string) get_post_meta( $post_id, $config['description_meta'], true );
		}

		foreach ( (array) ( $config['images'] ?? [] ) as $key => $img ) {
			$id = 'thumbnail' === ( $img['storage'] ?? 'thumbnail' )
				? (int) get_post_thumbnail_id( $post_id )
				: (int) get_post_meta( $post_id, (string) ( $img['meta'] ?? '' ), true );

			$url = '';
			if ( $id > 0 ) {
				$src = wp_get_attachment_image_src( $id, 'thumbnail' );
				$url = is_array( $src ) ? (string) $src[0] : '';
			}
			$data['images'][ $key ] = [ 'id' => $id, 'url' => $url ];
		}

		wp_send_json_success( $data );
	}

	/**
	 * Saves the Quick Edit fields. Runs on save_post for every save, so it
	 * bails unless OUR nonce field is present (which only happens on our inline
	 * submit) and the populate guard ran.
	 *
	 * @param int     $post_id The post being saved.
	 * @param WP_Post $post    The post object.
	 */
	public function save( int $post_id, WP_Post $post ): void {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! isset( self::FIELD_CONFIG[ $post->post_type ] ) ) {
			return;
		}
		// Our nonce field is only ever present on our Quick Edit submit, so its
		// absence means this is a full-editor save (or someone else's) — leave
		// our fields untouched.
		if ( ! isset( $_POST[ self::NONCE_FIELD ] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ), self::NONCE_ACTION )
		) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		// Populate guard (see class docblock): without it a failed/blocked AJAX
		// fetch would submit empty fields and wipe the real values.
		if ( '1' !== sanitize_text_field( wp_unslash( $_POST['gg_qe_ready'] ?? '0' ) ) ) {
			return;
		}

		$config = self::FIELD_CONFIG[ $post->post_type ];

		if ( '' !== (string) ( $config['description_meta'] ?? '' ) && isset( $_POST['gg_qe_description'] ) ) {
			update_post_meta(
				$post_id,
				(string) $config['description_meta'],
				sanitize_textarea_field( wp_unslash( $_POST['gg_qe_description'] ) )
			);
		}

		$posted = ( isset( $_POST['gg_qe_image_id'] ) && is_array( $_POST['gg_qe_image_id'] ) )
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- array of attachment ids unslashed here; each element absint()'d at use below (line ~261).
			? wp_unslash( $_POST['gg_qe_image_id'] )
			: [];

		foreach ( (array) ( $config['images'] ?? [] ) as $key => $img ) {
			if ( ! array_key_exists( $key, $posted ) ) {
				continue;
			}
			$id = absint( $posted[ $key ] );
			// Mirrors rule 118's validation: only real image attachments win;
			// anything else clears the slot rather than storing a bad id.
			$valid = $id > 0 && wp_attachment_is_image( $id );

			if ( 'thumbnail' === ( $img['storage'] ?? 'thumbnail' ) ) {
				if ( $valid ) {
					set_post_thumbnail( $post_id, $id );
				} else {
					delete_post_thumbnail( $post_id );
				}
				continue;
			}

			$meta = (string) ( $img['meta'] ?? '' );
			if ( '' === $meta ) {
				continue;
			}
			if ( $valid ) {
				update_post_meta( $post_id, $meta, $id );
			} else {
				delete_post_meta( $post_id, $meta );
			}
		}
	}

	/**
	 * Enqueues the Quick Edit JS + the media frame on registered CPT list
	 * screens. The admin stylesheet (which carries the .gg-qe-* rules) already
	 * loads on these edit.php screens via Admin::enqueue_assets().
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public function enqueue( string $hook ): void {
		if ( 'edit.php' !== $hook ) {
			return;
		}
		$screen    = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$post_type = $screen ? (string) ( $screen->post_type ?? '' ) : '';
		if ( ! isset( self::FIELD_CONFIG[ $post_type ] ) ) {
			return;
		}

		wp_enqueue_media();
		wp_enqueue_script(
			'gather-grove-quick-edit',
			GATHER_GROVE_PLUGIN_URL . 'assets/admin/js/gg-quick-edit.js',
			// inline-edit-post is WP's Quick Edit script — depend on it so our
			// override of inlineEditPost.edit binds after it exists.
			[ 'jquery', 'inline-edit-post' ],
			GATHER_GROVE_VERSION,
			true
		);
		wp_localize_script( 'gather-grove-quick-edit', 'gatherGroveQuickEdit', [
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( self::NONCE_ACTION ),
			'i18n'    => [
				'frameTitle'  => __( 'Select Image', 'gather-grove-booking' ),
				'frameButton' => __( 'Use this image', 'gather-grove-booking' ),
				'setImage'    => __( 'Set image', 'gather-grove-booking' ),
				'changeImage' => __( 'Change image', 'gather-grove-booking' ),
			],
		] );
	}
}
