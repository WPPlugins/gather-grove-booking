<?php
/**
 * Registers the ggrove_room custom post type.
 *
 * Rooms are spaces within a Location ("Studio A" inside "The Farm").
 * Optional at every level — single-location-single-room studios never
 * need to touch them. See Absolute Rule 122 for the architecture
 * conventions.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\PostTypes;

defined( 'ABSPATH' ) || exit;

final class RoomPostType {

	public const POST_TYPE = 'ggrove_room';

	/**
	 * Registers hooks. Called by Plugin::init().
	 */
	public function init(): void {
		add_action( 'init', [ $this, 'register' ], 10 );

		// Remove WordPress empty title check — we use our own title field in the meta box.
		add_filter( 'wp_insert_post_empty_content', [ $this, 'allow_empty_title' ], 10, 2 );
	}

	/**
	 * Registers the post type and all associated meta fields.
	 */
	public function register(): void {
		register_post_type(
			self::POST_TYPE,
			[
				'labels'             => $this->labels(),
				'public'             => true,
				'publicly_queryable' => true,
				'show_ui'            => true,
				// Surfaced as a submenu under the Gather Grove main menu
				// (Admin::register_menu_pages). Hiding from the WP top-level
				// admin menu prevents a duplicate "Rooms" entry.
				'show_in_menu'       => false,
				// Rule 16: Theme Builder support hinges on this being true.
				'show_in_nav_menus'  => true,
				'show_in_rest'       => true,
				'has_archive'        => true,
				'supports'           => [ 'title', 'thumbnail', 'custom-fields' ],
				'menu_icon'          => 'dashicons-admin-home',
				'rewrite'            => [
					'slug'       => 'rooms',
					'with_front' => false,
				],
				'capability_type'    => 'post',
				'map_meta_cap'       => true,
				// Rule 169: one GG cap owns editing, not core edit_posts.
				'capabilities'       => \GatherGrove\Booking\Capabilities::post_type_capabilities( self::POST_TYPE ),
			]
		);

		$this->register_meta();
	}

	// ---------------------------------------------------------------------------
	// Private helpers
	// ---------------------------------------------------------------------------

	private function labels(): array {
		return [
			'name'               => esc_html_x( 'Rooms', 'post type general name', 'gather-grove-booking' ),
			'singular_name'      => esc_html_x( 'Room', 'post type singular name', 'gather-grove-booking' ),
			'add_new'            => esc_html__( 'Add New', 'gather-grove-booking' ),
			'add_new_item'       => esc_html__( 'Add New Room', 'gather-grove-booking' ),
			'edit_item'          => esc_html__( 'Edit Room', 'gather-grove-booking' ),
			'new_item'           => esc_html__( 'New Room', 'gather-grove-booking' ),
			'view_item'          => esc_html__( 'View Room', 'gather-grove-booking' ),
			'search_items'       => esc_html__( 'Search Rooms', 'gather-grove-booking' ),
			'not_found'          => esc_html__( 'No rooms found.', 'gather-grove-booking' ),
			'not_found_in_trash' => esc_html__( 'No rooms found in Trash.', 'gather-grove-booking' ),
			'all_items'          => esc_html__( 'All Rooms', 'gather-grove-booking' ),
			'menu_name'          => esc_html__( 'Rooms', 'gather-grove-booking' ),
			'name_admin_bar'     => esc_html__( 'Room', 'gather-grove-booking' ),
		];
	}

	private function register_meta(): void {
		$post_type = self::POST_TYPE;
		$auth_cb   = [ $this, 'auth_callback' ];
		$common    = [
			'single'        => true,
			'show_in_rest'  => true,
			'auth_callback' => $auth_cb,
		];

		// Parent location. REQUIRED at the metabox layer; nullable here so a
		// half-saved row never errors out the schema.
		register_post_meta( $post_type, 'gg_room_location_id', array_merge( $common, [
			'type'              => 'integer',
			'description'       => __( 'Parent ggrove_location post ID.', 'gather-grove-booking' ),
			'sanitize_callback' => 'absint',
		] ) );

		// Optional capacity override. NULL / 0 means "no override" — fall back
		// to the class-level capacity. When set, conflict/booking checks use
		// this room-level limit for sessions assigned to this room.
		register_post_meta( $post_type, 'gg_room_capacity', array_merge( $common, [
			'type'              => 'integer',
			'description'       => __( 'Capacity override (0 = inherit from class).', 'gather-grove-booking' ),
			'sanitize_callback' => 'absint',
		] ) );

		register_post_meta( $post_type, 'gg_room_description', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'Public-facing room description.', 'gather-grove-booking' ),
			// Rich text (wp_editor, v1.24.0) — keep safe HTML; sanitize_textarea_field
			// stripped it on every save and reverted to plain text. v1.25.0 fix.
			'sanitize_callback' => 'wp_kses_post',
		] ) );

		register_post_meta( $post_type, 'gg_room_photo_id', array_merge( $common, [
			'type'              => 'integer',
			'description'       => __( 'WP attachment ID for the room photo.', 'gather-grove-booking' ),
			'sanitize_callback' => 'absint',
		] ) );

		// Space rentals (rule 232): offered for rent, hourly rate, minimum hours.
		register_post_meta( $post_type, 'gg_room_rentable', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( '"1" when the room can be requested for rent on the website.', 'gather-grove-booking' ),
			'sanitize_callback' => static fn( $v ): string => '1' === (string) $v ? '1' : '',
		] ) );

		register_post_meta( $post_type, 'gg_room_hourly_rate', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'Hourly rental rate (the estimate shown to renters).', 'gather-grove-booking' ),
			'sanitize_callback' => static fn( $v ): string => number_format( max( 0.0, (float) $v ), 2, '.', '' ),
		] ) );

		register_post_meta( $post_type, 'gg_room_min_hours', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'Minimum hours billed for a rental (0 = none).', 'gather-grove-booking' ),
			'sanitize_callback' => static fn( $v ): string => (string) round( max( 0.0, min( 24.0, (float) $v ) ), 2 ),
		] ) );

		// Equipment list as free-form text. Newline-separated for easy display
		// as a bulleted list on room pages without a structured editor.
		register_post_meta( $post_type, 'gg_room_equipment', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'Newline-separated equipment / amenities list.', 'gather-grove-booking' ),
			'sanitize_callback' => 'sanitize_textarea_field',
		] ) );
	}

	// ---------------------------------------------------------------------------
	// Auth callback
	// ---------------------------------------------------------------------------

	/**
	 * Rooms are managed by anyone who can manage classes (the studio admin
	 * surface area). Mirrors LocationPostType::auth_callback.
	 *
	 * @param bool   $allowed  Whether the user can edit meta.
	 * @param string $meta_key The meta key being checked.
	 * @param int    $post_id  The post ID.
	 */
	public function auth_callback( bool $allowed, string $meta_key, int $post_id ): bool {
		return current_user_can( \GatherGrove\Booking\Capabilities::MANAGE_CATALOG, $post_id );
	}

	/**
	 * Tells WordPress to never block publishing for this post type due to
	 * empty content/title.
	 *
	 * @param bool  $maybe_empty Whether WP considers the post empty.
	 * @param array $postarr     Array of post data.
	 */
	public function allow_empty_title( bool $maybe_empty, array $postarr ): bool {
		if ( isset( $postarr['post_type'] ) && $postarr['post_type'] === self::POST_TYPE ) {
			return false;
		}
		return $maybe_empty;
	}
}
