<?php
/**
 * Meta boxes for the ggrove_room post type.
 *
 * Renders the "Room Details" meta box: parent location, capacity override,
 * description, photo (wp.media picker), and equipment list. Mirrors the
 * Location and Instructor metabox conventions.
 *
 * The photo picker reuses the existing `.gg-booking-media-picker` styles + JS
 * (assets/admin/js/gather-grove-admin.js → initClassMediaPickers) — so
 * this metabox does not need to enqueue anything new.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\MetaBoxes;

defined( 'ABSPATH' ) || exit;

use WP_Post;

final class RoomMetaBox {

	private const POST_TYPE    = 'ggrove_room';
	private const NONCE_NAME   = 'gather_grove_room_meta_nonce';
	private const NONCE_ACTION = 'gather_grove_save_room_meta';

	/**
	 * Registers WP hooks. Called once from Admin::init().
	 */
	public function init(): void {
		add_action( 'add_meta_boxes_' . self::POST_TYPE, [ $this, 'register' ] );
		add_action( 'save_post_' . self::POST_TYPE,      [ $this, 'save' ], 10, 2 );
	}

	/**
	 * Registers the meta box.
	 */
	public function register(): void {
		add_meta_box(
			'gg_room_details',
			esc_html__( 'Room Details', 'gather-grove-booking' ),
			[ $this, 'render' ],
			self::POST_TYPE,
			'normal',
			'high'
		);
	}

	/**
	 * Renders the meta box markup.
	 *
	 * @param WP_Post $post Current post being edited.
	 */
	public function render( WP_Post $post ): void {
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME );

		$location_id = (int) get_post_meta( $post->ID, 'gg_room_location_id', true );
		$capacity    = (int) get_post_meta( $post->ID, 'gg_room_capacity', true );
		$description = (string) get_post_meta( $post->ID, 'gg_room_description', true );
		$photo_id    = (int) get_post_meta( $post->ID, 'gg_room_photo_id', true );
		$photo_url   = $photo_id ? (string) wp_get_attachment_image_url( $photo_id, 'medium' ) : '';
		$equipment   = (string) get_post_meta( $post->ID, 'gg_room_equipment', true );

		$locations = get_posts( [
			'post_type'      => 'ggrove_location',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
		] );
		?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row">
					<label for="gg_room_name"><?php esc_html_e( 'Room Name', 'gather-grove-booking' ); ?></label>
				</th>
				<td>
					<input
						type="text"
						id="gg_room_name"
						name="gg_room_name"
						value="<?php
						$gg_post  = get_post( $post->ID );
						$gg_title = '';
						if ( $gg_post && 'auto-draft' !== $gg_post->post_status && 'Auto Draft' !== $gg_post->post_title ) {
							$gg_title = $gg_post->post_title;
						}
						echo esc_attr( $gg_title );
					?>"
						class="large-text"
						placeholder="<?php esc_attr_e( 'e.g. Studio A', 'gather-grove-booking' ); ?>"
					>
					<p class="description"><?php esc_html_e( 'The room name shown on schedule cards and dynamic tags.', 'gather-grove-booking' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row">
					<label for="gg_room_location_id"><?php esc_html_e( 'Parent Location', 'gather-grove-booking' ); ?> <span class="gg-booking-required" aria-hidden="true">*</span></label>
				</th>
				<td>
					<select name="gg_room_location_id" id="gg_room_location_id" required>
						<option value="0"><?php esc_html_e( '— Select Location —', 'gather-grove-booking' ); ?></option>
						<?php foreach ( $locations as $loc ) : ?>
							<option value="<?php echo esc_attr( (string) $loc->ID ); ?>" <?php selected( $location_id, (int) $loc->ID ); ?>>
								<?php echo esc_html( get_the_title( $loc ) ); ?>
							</option>
						<?php endforeach; ?>
					</select>
					<p class="description"><?php esc_html_e( 'Which location this room belongs to. Required.', 'gather-grove-booking' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row">
					<label for="gg_room_capacity"><?php esc_html_e( 'Capacity Override', 'gather-grove-booking' ); ?></label>
				</th>
				<td>
					<input type="number" name="gg_room_capacity" id="gg_room_capacity"
						value="<?php echo esc_attr( $capacity > 0 ? (string) $capacity : '' ); ?>"
						min="0" step="1" class="small-text"
						placeholder="<?php esc_attr_e( '(inherits)', 'gather-grove-booking' ); ?>">
					<p class="description"><?php esc_html_e( 'Optional. When set, caps how many people fit in this room regardless of the class capacity. Leave blank to inherit from the class.', 'gather-grove-booking' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="gg_room_description"><?php esc_html_e( 'Description', 'gather-grove-booking' ); ?></label></th>
				<td>
					<?php
					wp_editor(
						$description,
						'gg_room_description',
						[
							'textarea_name' => 'gg_room_description',
							'textarea_rows' => 5,
							'media_buttons' => false,
							'teeny'         => true,
							'quicktags'     => true,
						]
					);
					?>
					<p class="description"><?php esc_html_e( 'Public-facing room description, shown on the room page and via dynamic tags. Basic formatting (bold, lists, links) is supported.', 'gather-grove-booking' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Room Photo', 'gather-grove-booking' ); ?></th>
				<td>
					<div class="gg-booking-media-picker" data-target="gg-booking-room-photo-id">
						<input type="hidden" name="gg_room_photo_id" id="gg-booking-room-photo-id" value="<?php echo esc_attr( (string) $photo_id ); ?>">
						<div class="gg-booking-media-picker__preview">
							<?php if ( '' !== $photo_url ) : ?>
								<img src="<?php echo esc_url( $photo_url ); ?>" alt="">
							<?php endif; ?>
						</div>
						<div class="gg-booking-media-picker__actions">
							<button type="button" class="button gg-booking-media-picker__set">
								<?php echo $photo_id ? esc_html__( 'Replace Photo', 'gather-grove-booking' ) : esc_html__( 'Set Room Photo', 'gather-grove-booking' ); ?>
							</button>
							<button type="button" class="button-link gg-booking-media-picker__remove"<?php echo $photo_id ? '' : ' style="display:none;"'; ?>>
								<?php esc_html_e( 'Remove', 'gather-grove-booking' ); ?>
							</button>
						</div>
					</div>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="gg_room_equipment"><?php esc_html_e( 'Equipment / Amenities', 'gather-grove-booking' ); ?></label></th>
				<td>
					<textarea
						id="gg_room_equipment"
						name="gg_room_equipment"
						rows="5"
						class="large-text"
						placeholder="<?php esc_attr_e( "Yoga mats provided\nSound system\nAir conditioning", 'gather-grove-booking' ); ?>"
					><?php echo esc_textarea( $equipment ); ?></textarea>
					<p class="description"><?php esc_html_e( 'One item per line. Surfaced via dynamic tag for class pages.', 'gather-grove-booking' ); ?></p>
				</td>
			</tr>
			<?php
			
			?>
		</table>
		<?php
		
	}

	/**
	 * Saves room meta. Called by save_post_gg_room.
	 *
	 * @param int     $post_id Post being saved.
	 * @param WP_Post $post    Post object.
	 */
	public function save( int $post_id, WP_Post $post ): void {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! isset( $_POST[ self::NONCE_NAME ] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE_NAME ] ) ), self::NONCE_ACTION ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		// --- Room Title ---
		// Mirror friendly name → WP post title. Unhook ourselves around
		// wp_update_post() to avoid an infinite save_post recursion loop.
		$title = sanitize_text_field( wp_unslash( $_POST['gg_room_name'] ?? '' ) );
		if ( '' !== $title ) {
			remove_action( 'save_post_' . self::POST_TYPE, [ $this, 'save' ], 10 );

			wp_update_post( [
				'ID'         => $post_id,
				'post_title' => $title,
				'post_name'  => sanitize_title( $title ),
			] );

			add_action( 'save_post_' . self::POST_TYPE, [ $this, 'save' ], 10, 2 );
		}

		// Parent location — required, but the metabox tolerates a missing
		// value at save time so a half-filled draft doesn't error out.
		// Storing 0 is treated as "unassigned" by every reader.
		$location_id = absint( $_POST['gg_room_location_id'] ?? 0 );
		if ( $location_id > 0 && 'ggrove_location' !== get_post_type( $location_id ) ) {
			$location_id = 0;
		}
		update_post_meta( $post_id, 'gg_room_location_id', $location_id );

		// Capacity override — blank or 0 means "inherit from class".
		$capacity = absint( $_POST['gg_room_capacity'] ?? 0 );
		$capacity = max( 0, min( 500, $capacity ) );
		update_post_meta( $post_id, 'gg_room_capacity', $capacity );

		$description = wp_kses_post( wp_unslash( $_POST['gg_room_description'] ?? '' ) );
		update_post_meta( $post_id, 'gg_room_description', $description );

		// Photo ID — validate that the attachment is actually an image before
		// storing; otherwise delete the meta so the field doesn't render a
		// broken thumbnail. Mirrors ClassMetaBox flyer/featured logic.
		$photo_id = absint( $_POST['gg_room_photo_id'] ?? 0 );
		if ( $photo_id && wp_attachment_is_image( $photo_id ) ) {
			update_post_meta( $post_id, 'gg_room_photo_id', $photo_id );
		} else {
			delete_post_meta( $post_id, 'gg_room_photo_id' );
		}

		$equipment = sanitize_textarea_field( wp_unslash( $_POST['gg_room_equipment'] ?? '' ) );
		update_post_meta( $post_id, 'gg_room_equipment', $equipment );

		// Space rentals (rule 232).
		
	}
}
