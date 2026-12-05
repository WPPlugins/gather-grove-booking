<?php
/**
 * Optional consents (rule 247) — "May we use photos and video of {name}?"
 * and anything else a studio asks permission for that must never stop
 * someone booking.
 *
 * Deliberately NOT a waiver. A waiver is a gate: every waiver code path
 * (the checkout gate, compliance, reminders, sign-ahead) treats "not
 * signed" as "may not attend". A permission is the opposite: "no" is a
 * perfectly good answer, and "not answered" is not consent. Keeping it in
 * its own post type means no waiver query can ever pick one up.
 *
 * Meta: `gg_opt_consent_version` (string; a new version asks everyone
 * again — answers to an older version read as unanswered) and
 * `gg_opt_consent_active` ('1' / '0', blank reads as '1').
 *
 * @package GatherGrove\Booking\PostTypes
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\PostTypes;

defined( 'ABSPATH' ) || exit;

final class OptionalConsentPostType {

	public const POST_TYPE = 'ggrove_opt_consent';

	public const META_VERSION = 'gg_opt_consent_version';
	public const META_ACTIVE  = 'gg_opt_consent_active';

	public function init(): void {
		add_action( 'init', [ $this, 'register' ], 10 );
		add_action( 'add_meta_boxes', [ $this, 'add_meta_boxes' ] );
		add_action( 'save_post_' . self::POST_TYPE, [ $this, 'save_meta' ] );
		add_filter( 'use_block_editor_for_post_type', [ $this, 'disable_block_editor' ], 10, 2 );
		add_filter( 'enter_title_here', [ $this, 'title_placeholder' ], 10, 2 );
	}

	public function register(): void {
		register_post_type(
			self::POST_TYPE,
			[
				'labels'            => [
					'name'          => __( 'Permissions', 'gather-grove-booking' ),
					'singular_name' => __( 'Permission', 'gather-grove-booking' ),
					'add_new_item'  => __( 'Add New Permission', 'gather-grove-booking' ),
					'edit_item'     => __( 'Edit Permission', 'gather-grove-booking' ),
					'not_found'     => __( 'No permissions yet.', 'gather-grove-booking' ),
				],
				'public'            => false,
				'show_ui'           => true,
				'show_in_menu'      => false,
				'show_in_nav_menus' => false,
				'show_in_rest'      => false,
				'supports'          => [ 'title', 'editor' ],
				'capability_type'   => 'post',
				'map_meta_cap'      => true,
				// Rule 169: the same GG cap that owns waivers owns these.
				'capabilities'      => \GatherGrove\Booking\Capabilities::post_type_capabilities( self::POST_TYPE ),
			]
		);
	}

	public function disable_block_editor( bool $use, string $post_type ): bool {
		return self::POST_TYPE === $post_type ? false : $use;
	}

	/**
	 * @param string   $text
	 * @param \WP_Post $post
	 */
	public function title_placeholder( $text, $post ) {
		if ( $post instanceof \WP_Post && self::POST_TYPE === $post->post_type ) {
			return __( 'e.g. Photos and video', 'gather-grove-booking' );
		}
		return $text;
	}

	/** The version a save should store: typed, else the previous one, else today. */
	public static function resolve_version( string $submitted, string $previous ): string {
		$submitted = trim( $submitted );
		if ( '' !== $submitted ) {
			return substr( $submitted, 0, 50 );
		}
		$previous = trim( $previous );

		return '' !== $previous ? $previous : gmdate( 'Y-m-d' );
	}

	public function add_meta_boxes(): void {
		add_meta_box(
			'gg_opt_consent_settings',
			__( 'Permission Settings', 'gather-grove-booking' ),
			[ $this, 'render_meta_box' ],
			self::POST_TYPE,
			'side',
			'high'
		);
	}

	public function render_meta_box( \WP_Post $post ): void {
		$version = (string) get_post_meta( $post->ID, self::META_VERSION, true );
		$active  = (string) get_post_meta( $post->ID, self::META_ACTIVE, true );
		$active  = '' === $active ? '1' : $active;

		wp_nonce_field( 'gather_grove_opt_consent_meta_' . $post->ID, 'gg_opt_consent_meta_nonce' );
		?>
		<p class="description">
			<?php esc_html_e( 'An optional permission, asked for each person when a membership is bought and when a class is booked. People choose Authorize or Do not authorize, or skip it. It never stops anyone booking, and leaving it blank never counts as a yes.', 'gather-grove-booking' ); ?>
		</p>
		<p>
			<label for="gg_opt_consent_version"><strong><?php esc_html_e( 'Version', 'gather-grove-booking' ); ?></strong></label><br>
			<input type="text" id="gg_opt_consent_version" name="gg_opt_consent_version"
				value="<?php echo esc_attr( $version ); ?>"
				placeholder="<?php echo esc_attr( gmdate( 'Y-m-d' ) ); ?>"
				style="width:100%;">
			<span class="description"><?php esc_html_e( 'Change this when the wording changes in a way people should answer again. Earlier answers then show as unanswered. Leave it as it is to fix a typo.', 'gather-grove-booking' ); ?></span>
		</p>
		<p>
			<label>
				<input type="checkbox" name="gg_opt_consent_active" value="1" <?php checked( '1', $active ); ?>>
				<?php esc_html_e( 'Active (ask it at checkout)', 'gather-grove-booking' ); ?>
			</label>
		</p>
		<?php
	}

	public function save_meta( int $post_id ): void {
		if ( ! isset( $_POST['gg_opt_consent_meta_nonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce(
			sanitize_text_field( wp_unslash( $_POST['gg_opt_consent_meta_nonce'] ) ),
			'gather_grove_opt_consent_meta_' . $post_id
		) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		update_post_meta(
			$post_id,
			self::META_VERSION,
			self::resolve_version(
				sanitize_text_field( wp_unslash( $_POST['gg_opt_consent_version'] ?? '' ) ),
				(string) get_post_meta( $post_id, self::META_VERSION, true )
			)
		);
		update_post_meta( $post_id, self::META_ACTIVE, isset( $_POST['gg_opt_consent_active'] ) ? '1' : '0' );
	}
}
