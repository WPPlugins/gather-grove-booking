<?php
/**
 * Registers the ggrove_instructor custom post type.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\PostTypes;

defined( 'ABSPATH' ) || exit;

final class InstructorPostType {

	public const POST_TYPE = 'ggrove_instructor';

	/**
	 * Registers hooks. Called by Plugin::init().
	 */
	public function init(): void {
		add_action( 'init', [ $this, 'register' ], 10 );

		// Remove WordPress empty title check — we use our own title field in the meta box.
		add_filter( 'wp_insert_post_empty_content', [ $this, 'allow_empty_title' ], 10, 2 );

		// Team Teaching cleanup (rule 97 sibling). Deleting a ggrove_instructor POST
		// orphans its co-instructor junction rows + class-meta references — the
		// junction keys on POST ids, so this is the correct hook (WP-user
		// deletion leaves the instructor post intact and is handled separately
		// by UserSyncService). One hook, one handler.
		add_action( 'before_delete_post', [ $this, 'on_instructor_deleted' ], 10, 1 );
	}

	/**
	 * Purges Team Teaching references to a deleted instructor.
	 *
	 * @param int $post_id The post being permanently deleted.
	 */
	public function on_instructor_deleted( int $post_id ): void {
		if ( self::POST_TYPE !== get_post_type( $post_id ) ) {
			return;
		}

		\GatherGrove\Booking\Services\SessionInstructors::purge_instructor( $post_id );
	}

	/**
	 * Registers the post type and all associated meta fields.
	 */
	public function register(): void {
		register_post_type(
			self::POST_TYPE,
			[
				'labels'          => $this->labels(),
				'public'          => true,
				'show_in_menu'    => false,
				'show_in_rest'    => true,
				// Archive enabled (§8.1) so /instructors behaves like the other
				// CPT archives (classes/services/locations) and a Theme Builder
				// "Our Team" archive template applies natively. SeoManager already
				// noindexes this archive when no SEO plugin is active (rule 76).
				// Bump GATHER_GROVE_REWRITE_VERSION whenever this changes so the
				// Upgrader flushes WP's rule cache (rule 63 pattern).
				'has_archive'     => 'instructors',
				'supports'        => [ 'title', 'thumbnail', 'custom-fields' ],
				'menu_icon'       => 'dashicons-groups',
				'rewrite'         => [
					'slug'       => 'instructors',
					'with_front' => false,
				],
				'capability_type' => 'post',
				'map_meta_cap'    => true,
				// Rule 169: one GG cap owns editing, not core edit_posts.
				'capabilities'    => \GatherGrove\Booking\Capabilities::post_type_capabilities( self::POST_TYPE ),
			]
		);

		$this->register_meta();
	}

	// ---------------------------------------------------------------------------
	// Private helpers
	// ---------------------------------------------------------------------------

	private function labels(): array {
		return [
			'name'               => esc_html_x( 'Instructors', 'post type general name', 'gather-grove-booking' ),
			'singular_name'      => esc_html_x( 'Instructor', 'post type singular name', 'gather-grove-booking' ),
			'add_new'            => esc_html__( 'Add New', 'gather-grove-booking' ),
			'add_new_item'       => esc_html__( 'Add New Instructor', 'gather-grove-booking' ),
			'edit_item'          => esc_html__( 'Edit Instructor', 'gather-grove-booking' ),
			'new_item'           => esc_html__( 'New Instructor', 'gather-grove-booking' ),
			'view_item'          => esc_html__( 'View Instructor', 'gather-grove-booking' ),
			'search_items'       => esc_html__( 'Search Instructors', 'gather-grove-booking' ),
			'not_found'          => esc_html__( 'No instructors found.', 'gather-grove-booking' ),
			'not_found_in_trash' => esc_html__( 'No instructors found in Trash.', 'gather-grove-booking' ),
			'all_items'          => esc_html__( 'All Instructors', 'gather-grove-booking' ),
			'menu_name'          => esc_html__( 'Instructors', 'gather-grove-booking' ),
			'name_admin_bar'     => esc_html__( 'Instructor', 'gather-grove-booking' ),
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

		register_post_meta( $post_type, 'gg_instructor_user_id', array_merge( $common, [
			'type'              => 'integer',
			'description'       => __( 'WordPress user ID linked to this instructor.', 'gather-grove-booking' ),
			'sanitize_callback' => 'absint',
		] ) );

		register_post_meta( $post_type, 'gg_instructor_bio', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'Instructor biography.', 'gather-grove-booking' ),
			// Rich text (wp_editor in the metabox, v1.24.0) — keep safe HTML.
			// A registered sanitize_textarea_field ran wp_strip_all_tags on EVERY
			// save and reverted the bio to plain text regardless of the metabox's
			// own wp_kses_post (the registered callback wins). v1.25.0 fix.
			'sanitize_callback' => 'wp_kses_post',
		] ) );

		register_post_meta( $post_type, 'gg_instructor_photo_id', array_merge( $common, [
			'type'              => 'integer',
			'description'       => __( 'Attachment ID for the instructor profile photo.', 'gather-grove-booking' ),
			'sanitize_callback' => 'absint',
		] ) );

		register_post_meta( $post_type, 'gg_instructor_specialties', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'JSON array of instructor specialties.', 'gather-grove-booking' ),
			'sanitize_callback' => [ $this, 'sanitize_string_array' ],
		] ) );

		register_post_meta( $post_type, 'gg_instructor_video_url', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'Optional intro video URL (YouTube, Vimeo, or a video file) shown on the instructor profile.', 'gather-grove-booking' ),
			'sanitize_callback' => 'esc_url_raw',
		] ) );
	}

	// ---------------------------------------------------------------------------
	// Sanitization callbacks
	// ---------------------------------------------------------------------------

	/**
	 * Sanitizes a JSON-encoded array of plain text strings.
	 *
	 * @param mixed $value Raw input.
	 * @return string Valid JSON array string.
	 */
	public function sanitize_string_array( mixed $value ): string {
		$decoded = json_decode( (string) $value, true );
		if ( ! is_array( $decoded ) ) {
			return '[]';
		}
		$encoded = wp_json_encode( array_map( 'sanitize_text_field', $decoded ) );
		return $encoded !== false ? $encoded : '[]';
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
