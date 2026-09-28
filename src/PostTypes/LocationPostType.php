<?php
/**
 * Registers the ggrove_location custom post type.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\PostTypes;

defined( 'ABSPATH' ) || exit;

final class LocationPostType {

	public const POST_TYPE = 'ggrove_location';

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
				'show_in_menu'       => false,
				'show_in_nav_menus'  => true,
				'show_in_rest'       => true,
				'has_archive'        => true,
				'supports'           => [ 'title', 'thumbnail', 'custom-fields' ],
				'menu_icon'          => 'dashicons-location',
				'rewrite'            => [
					'slug'       => 'locations',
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
			'name'               => esc_html_x( 'Locations', 'post type general name', 'gather-grove-booking' ),
			'singular_name'      => esc_html_x( 'Location', 'post type singular name', 'gather-grove-booking' ),
			'add_new'            => esc_html__( 'Add New', 'gather-grove-booking' ),
			'add_new_item'       => esc_html__( 'Add New Location', 'gather-grove-booking' ),
			'edit_item'          => esc_html__( 'Edit Location', 'gather-grove-booking' ),
			'new_item'           => esc_html__( 'New Location', 'gather-grove-booking' ),
			'view_item'          => esc_html__( 'View Location', 'gather-grove-booking' ),
			'search_items'       => esc_html__( 'Search Locations', 'gather-grove-booking' ),
			'not_found'          => esc_html__( 'No locations found.', 'gather-grove-booking' ),
			'not_found_in_trash' => esc_html__( 'No locations found in Trash.', 'gather-grove-booking' ),
			'all_items'          => esc_html__( 'All Locations', 'gather-grove-booking' ),
			'menu_name'          => esc_html__( 'Locations', 'gather-grove-booking' ),
			'name_admin_bar'     => esc_html__( 'Location', 'gather-grove-booking' ),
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
		$text_field = array_merge( $common, [
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_text_field',
		] );

		register_post_meta( $post_type, 'gg_location_address_1', array_merge( $text_field, [
			'description' => __( 'Street address line 1.', 'gather-grove-booking' ),
		] ) );

		register_post_meta( $post_type, 'gg_location_address_2', array_merge( $text_field, [
			'description' => __( 'Street address line 2.', 'gather-grove-booking' ),
		] ) );

		register_post_meta( $post_type, 'gg_location_city', array_merge( $text_field, [
			'description' => __( 'City.', 'gather-grove-booking' ),
		] ) );

		register_post_meta( $post_type, 'gg_location_state', array_merge( $text_field, [
			'description' => __( 'State or province.', 'gather-grove-booking' ),
		] ) );

		register_post_meta( $post_type, 'gg_location_zip', array_merge( $text_field, [
			'description' => __( 'Postal / ZIP code.', 'gather-grove-booking' ),
		] ) );

		register_post_meta( $post_type, 'gg_location_country', array_merge( $text_field, [
			'description' => __( 'Two-letter country code.', 'gather-grove-booking' ),
		] ) );

		register_post_meta( $post_type, 'gg_location_timezone', array_merge( $text_field, [
			'description' => __( 'PHP timezone identifier, e.g. America/New_York.', 'gather-grove-booking' ),
		] ) );

		register_post_meta( $post_type, 'gg_location_is_virtual', array_merge( $common, [
			'type'              => 'boolean',
			'description'       => __( 'Whether this is a virtual location.', 'gather-grove-booking' ),
			'sanitize_callback' => 'rest_sanitize_boolean',
		] ) );

		register_post_meta( $post_type, 'gg_location_virtual_url', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'Virtual meeting URL.', 'gather-grove-booking' ),
			'sanitize_callback' => 'esc_url_raw',
		] ) );
	}

	// ---------------------------------------------------------------------------
	// Auth callback
	// ---------------------------------------------------------------------------

	/**
	 * @param bool   $allowed  Whether the user can edit meta.
	 * @param string $meta_key The meta key being checked.
	 * @param int    $post_id  The post ID.
	 */
	public function auth_callback( bool $allowed, string $meta_key, int $post_id ): bool {
		return current_user_can( \GatherGrove\Booking\Capabilities::MANAGE_CATALOG, $post_id );
	}

	/**
	 * Tells WordPress to never block publishing for this post type due to empty content/title.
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
