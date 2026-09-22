<?php
/**
 * Meta boxes for the ggrove_location post type.
 *
 * Renders the "Location Details" meta box: address, contact, timezone, and
 * virtual-meeting settings.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\MetaBoxes;

defined( 'ABSPATH' ) || exit;

use WP_Post;

final class LocationMetaBox {

	private const POST_TYPE    = 'ggrove_location';
	private const NONCE_NAME   = 'gather_grove_location_meta_nonce';
	private const NONCE_ACTION = 'gather_grove_save_location_meta';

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
			'gg_location_details',
			esc_html__( 'Location Details', 'gather-grove-booking' ),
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

		$description = (string) get_post_meta( $post->ID, 'gg_location_description', true );
		$address_1   = (string) get_post_meta( $post->ID, 'gg_location_address_1', true );
		$address_2   = (string) get_post_meta( $post->ID, 'gg_location_address_2', true );
		$city        = (string) get_post_meta( $post->ID, 'gg_location_city', true );
		$state       = (string) get_post_meta( $post->ID, 'gg_location_state', true );
		$zip         = (string) get_post_meta( $post->ID, 'gg_location_zip', true );
		$country     = (string) get_post_meta( $post->ID, 'gg_location_country', true );
		if ( '' === $country ) {
			$country = 'US';
		}
		$phone       = (string) get_post_meta( $post->ID, 'gg_location_phone', true );
		$timezone    = (string) get_post_meta( $post->ID, 'gg_location_timezone', true );
		if ( '' === $timezone ) {
			$timezone = (string) get_option( 'timezone_string' ) ?: 'UTC';
		}
		$is_virtual  = (bool) get_post_meta( $post->ID, 'gg_location_is_virtual', true );
		$virtual_url = (string) get_post_meta( $post->ID, 'gg_location_virtual_url', true );
		?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row">
					<label for="gg_location_name"><?php esc_html_e( 'Location Name', 'gather-grove-booking' ); ?></label>
				</th>
				<td>
					<input
						type="text"
						id="gg_location_name"
						name="gg_location_name"
						value="<?php
						$gg_post  = get_post( $post->ID );
						$gg_title = '';
						if ( $gg_post && 'auto-draft' !== $gg_post->post_status && 'Auto Draft' !== $gg_post->post_title ) {
							$gg_title = $gg_post->post_title;
						}
						echo esc_attr( $gg_title );
					?>"
						class="large-text"
						placeholder="<?php esc_attr_e( 'e.g. Downtown Studio', 'gather-grove-booking' ); ?>"
					>
				</td>
			</tr>
			<tr>
				<th scope="row">
					<label for="gg_location_description"><?php esc_html_e( 'Description', 'gather-grove-booking' ); ?></label>
				</th>
				<td>
					<?php
					wp_editor(
						$description,
						'gg_location_description',
						[
							'textarea_name' => 'gg_location_description',
							'textarea_rows' => 5,
							'media_buttons' => false,
							'teeny'         => true,
							'quicktags'     => true,
						]
					);
					?>
					<p class="description"><?php esc_html_e( 'Shown on the location page template. Basic formatting (bold, lists, links) is supported.', 'gather-grove-booking' ); ?></p>
				</td>
			</tr>
		</table>

		<h3 class="gg-booking-meta-section-title"><?php esc_html_e( 'Address', 'gather-grove-booking' ); ?></h3>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="gg_location_address_1"><?php esc_html_e( 'Street Address', 'gather-grove-booking' ); ?></label></th>
				<td><input type="text" name="gg_location_address_1" id="gg_location_address_1" value="<?php echo esc_attr( $address_1 ); ?>" class="regular-text"></td>
			</tr>
			<tr>
				<th scope="row"><label for="gg_location_address_2"><?php esc_html_e( 'Suite / Unit (optional)', 'gather-grove-booking' ); ?></label></th>
				<td><input type="text" name="gg_location_address_2" id="gg_location_address_2" value="<?php echo esc_attr( $address_2 ); ?>" class="regular-text"></td>
			</tr>
			<tr>
				<th scope="row"><label for="gg_location_city"><?php esc_html_e( 'City', 'gather-grove-booking' ); ?></label></th>
				<td><input type="text" name="gg_location_city" id="gg_location_city" value="<?php echo esc_attr( $city ); ?>" class="regular-text"></td>
			</tr>
			<tr>
				<th scope="row"><label for="gg_location_state"><?php esc_html_e( 'State', 'gather-grove-booking' ); ?></label></th>
				<td><input type="text" name="gg_location_state" id="gg_location_state" value="<?php echo esc_attr( $state ); ?>" class="regular-text"></td>
			</tr>
			<tr>
				<th scope="row"><label for="gg_location_zip"><?php esc_html_e( 'ZIP Code', 'gather-grove-booking' ); ?></label></th>
				<td><input type="text" name="gg_location_zip" id="gg_location_zip" value="<?php echo esc_attr( $zip ); ?>" class="regular-text"></td>
			</tr>
			<tr>
				<th scope="row"><label for="gg_location_country"><?php esc_html_e( 'Country', 'gather-grove-booking' ); ?></label></th>
				<td><input type="text" name="gg_location_country" id="gg_location_country" value="<?php echo esc_attr( $country ); ?>" class="regular-text"></td>
			</tr>
		</table>

		<h3 class="gg-booking-meta-section-title"><?php esc_html_e( 'Contact', 'gather-grove-booking' ); ?></h3>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="gg_location_phone"><?php esc_html_e( 'Phone Number', 'gather-grove-booking' ); ?></label></th>
				<td><input type="tel" name="gg_location_phone" id="gg_location_phone" value="<?php echo esc_attr( $phone ); ?>" class="regular-text"></td>
			</tr>
		</table>

		<h3 class="gg-booking-meta-section-title"><?php esc_html_e( 'Settings', 'gather-grove-booking' ); ?></h3>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="gg_location_timezone"><?php esc_html_e( 'Timezone', 'gather-grove-booking' ); ?></label></th>
				<td>
					<select name="gg_location_timezone" id="gg_location_timezone">
						<?php
						// wp_timezone_choice() returns full <option> markup, already escaped.
						echo wp_timezone_choice( $timezone, get_user_locale() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
						?>
					</select>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Virtual Location', 'gather-grove-booking' ); ?></th>
				<td>
					<label for="gg_location_is_virtual">
						<input type="checkbox" name="gg_location_is_virtual" id="gg_location_is_virtual" value="1" <?php checked( $is_virtual ); ?>>
						<?php esc_html_e( 'Check if this is an online/virtual location', 'gather-grove-booking' ); ?>
					</label>
				</td>
			</tr>
			<tr class="gg-booking-location-virtual-url-row" <?php echo $is_virtual ? '' : 'style="display:none;"'; ?>>
				<th scope="row"><label for="gg_location_virtual_url"><?php esc_html_e( 'Default Virtual Meeting URL', 'gather-grove-booking' ); ?></label></th>
				<td>
					<input type="url" name="gg_location_virtual_url" id="gg_location_virtual_url"
						value="<?php echo esc_attr( $virtual_url ); ?>" class="regular-text" placeholder="https://">
					<p class="description"><?php esc_html_e( 'Default meeting link. Can be overridden per session.', 'gather-grove-booking' ); ?></p>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Saves location meta. Called by save_post_gg_location.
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

		// --- Location Title ---
		// Persist the friendly name field back to the WordPress post title.
		// We unhook ourselves around wp_update_post() to avoid an infinite
		// save_post recursion loop.
		$title = sanitize_text_field( wp_unslash( $_POST['gg_location_name'] ?? '' ) );
		if ( '' !== $title ) {
			remove_action( 'save_post_' . self::POST_TYPE, [ $this, 'save' ], 10 );

			wp_update_post( [
				'ID'         => $post_id,
				'post_title' => $title,
				'post_name'  => sanitize_title( $title ),
			] );

			add_action( 'save_post_' . self::POST_TYPE, [ $this, 'save' ], 10, 2 );
		}

		$description = wp_kses_post( wp_unslash( $_POST['gg_location_description'] ?? '' ) );
		update_post_meta( $post_id, 'gg_location_description', $description );

		$text_fields = [
			'gg_location_address_1',
			'gg_location_address_2',
			'gg_location_city',
			'gg_location_state',
			'gg_location_zip',
			'gg_location_country',
			'gg_location_phone',
		];
		foreach ( $text_fields as $key ) {
			update_post_meta( $post_id, $key, sanitize_text_field( wp_unslash( $_POST[ $key ] ?? '' ) ) );
		}

		// Validate timezone against the canonical PHP list (also accepts "UTC" and Etc/* aliases).
		$timezone_raw = sanitize_text_field( wp_unslash( $_POST['gg_location_timezone'] ?? '' ) );
		$valid_zones  = timezone_identifiers_list();
		$timezone     = in_array( $timezone_raw, $valid_zones, true ) ? $timezone_raw : 'UTC';
		update_post_meta( $post_id, 'gg_location_timezone', $timezone );

		$is_virtual = ! empty( $_POST['gg_location_is_virtual'] ) ? 1 : 0;
		update_post_meta( $post_id, 'gg_location_is_virtual', $is_virtual );

		$virtual_url = esc_url_raw( wp_unslash( $_POST['gg_location_virtual_url'] ?? '' ) );
		update_post_meta( $post_id, 'gg_location_virtual_url', $virtual_url );
	}
}
