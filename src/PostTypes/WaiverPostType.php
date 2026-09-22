<?php
declare( strict_types=1 );

namespace GatherGrove\Booking\PostTypes;

defined( 'ABSPATH' ) || exit;

final class WaiverPostType {

	public const POST_TYPE = 'ggrove_waiver';

	public function init(): void {
		add_action( 'init', [ $this, 'register' ], 10 );
		add_action( 'add_meta_boxes', [ $this, 'add_meta_boxes' ] );
		add_action( 'save_post_' . self::POST_TYPE, [ $this, 'save_meta' ] );
		add_filter( 'use_block_editor_for_post_type', [ $this, 'disable_block_editor' ], 10, 2 );
		add_filter( 'wp_insert_post_empty_content', [ $this, 'allow_empty_content' ], 10, 2 );
	}

	public function register(): void {
		register_post_type( self::POST_TYPE, [
			'labels'              => [
				'name'               => __( 'Waivers', 'gather-grove-booking' ),
				'singular_name'      => __( 'Waiver', 'gather-grove-booking' ),
				'add_new_item'       => __( 'Add New Waiver', 'gather-grove-booking' ),
				'edit_item'          => __( 'Edit Waiver', 'gather-grove-booking' ),
			],
			'public'              => false,
			'show_ui'             => true,
			'show_in_menu'        => false,
			'show_in_nav_menus'   => true,
			'show_in_rest'        => false,
			'supports'            => [ 'title', 'editor' ],
			'capability_type'     => 'post',
			'map_meta_cap'        => true,
		] );
	}

	public function disable_block_editor( bool $use, string $post_type ): bool {
		if ( self::POST_TYPE === $post_type ) {
			return false;
		}
		return $use;
	}

	public function allow_empty_content( bool $empty, array $postarr ): bool {
		if ( isset( $postarr['post_type'] ) && self::POST_TYPE === $postarr['post_type'] ) {
			return false;
		}
		return $empty;
	}

	public function add_meta_boxes(): void {
		add_meta_box(
			'gg_waiver_settings',
			__( 'Waiver Settings', 'gather-grove-booking' ),
			[ $this, 'render_meta_box' ],
			self::POST_TYPE,
			'side',
			'high'
		);
	}

	public function render_meta_box( \WP_Post $post ): void {
		$version        = get_post_meta( $post->ID, 'gg_waiver_version', true ) ?: '';
		$valid_for_days = get_post_meta( $post->ID, 'gg_waiver_valid_for_days', true );
		$active         = get_post_meta( $post->ID, 'gg_waiver_active', true );
		$active         = ( '' === $active ) ? '1' : $active;

		wp_nonce_field( 'gather_grove_waiver_meta_' . $post->ID, 'gg_waiver_meta_nonce' );
		?>
		<p>
			<label for="gg_waiver_version"><strong><?php esc_html_e( 'Version', 'gather-grove-booking' ); ?></strong></label><br>
			<input type="text" id="gg_waiver_version" name="gg_waiver_version"
				   value="<?php echo esc_attr( $version ); ?>"
				   placeholder="<?php echo esc_attr( gmdate( 'Y-m-d' ) ); ?>"
				   style="width:100%;">
			<span class="description"><?php esc_html_e( 'Change this to require all clients to re-sign.', 'gather-grove-booking' ); ?></span>
		</p>
		<p>
			<label for="gg_waiver_valid_for_days"><strong><?php esc_html_e( 'Valid For (days)', 'gather-grove-booking' ); ?></strong></label><br>
			<input type="number" id="gg_waiver_valid_for_days" name="gg_waiver_valid_for_days"
				   value="<?php echo esc_attr( $valid_for_days ?? '' ); ?>"
				   min="1" style="width:100%;">
			<span class="description"><?php esc_html_e( 'Leave blank = sign once, valid forever.', 'gather-grove-booking' ); ?></span>
		</p>
		<p>
			<label>
				<input type="checkbox" name="gg_waiver_active" value="1"
					<?php checked( '1', $active ); ?>>
				<?php esc_html_e( 'Active', 'gather-grove-booking' ); ?>
			</label>
		</p>
		<?php
	}

	public function save_meta( int $post_id ): void {
		if ( ! isset( $_POST['gg_waiver_meta_nonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce(
			sanitize_text_field( wp_unslash( $_POST['gg_waiver_meta_nonce'] ) ),
			'gather_grove_waiver_meta_' . $post_id
		) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		$version = sanitize_text_field( wp_unslash( $_POST['gg_waiver_version'] ?? '' ) );
		if ( '' === $version ) {
			$version = gmdate( 'Y-m-d' );
		}
		update_post_meta( $post_id, 'gg_waiver_version', $version );

		$valid_for_days = isset( $_POST['gg_waiver_valid_for_days'] ) && '' !== $_POST['gg_waiver_valid_for_days']
			? absint( $_POST['gg_waiver_valid_for_days'] )
			: null;
		if ( null === $valid_for_days ) {
			delete_post_meta( $post_id, 'gg_waiver_valid_for_days' );
		} else {
			update_post_meta( $post_id, 'gg_waiver_valid_for_days', $valid_for_days );
		}

		$active = isset( $_POST['gg_waiver_active'] ) ? '1' : '0';
		update_post_meta( $post_id, 'gg_waiver_active', $active );
	}
}
