<?php
/**
 * Registers the ggrove_class_category taxonomy.
 *
 * Hierarchical taxonomy attached to the ggrove_class post type.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Taxonomies;

defined( 'ABSPATH' ) || exit;

final class ClassCategoryTaxonomy {

	public const TAXONOMY = 'ggrove_class_category';

	/**
	 * Registers hooks. Called by Plugin::init().
	 */
	public function init(): void {
		add_action( 'init', [ $this, 'register' ], 10 );
	}

	/**
	 * Registers the taxonomy with WordPress.
	 */
	public function register(): void {
		register_taxonomy(
			self::TAXONOMY,
			[ \GatherGrove\Booking\PostTypes\ClassPostType::POST_TYPE ],
			[
				'labels'            => $this->labels(),
				'hierarchical'      => true,
				'public'            => true,
				'show_in_rest'      => true,
				'show_admin_column' => true,
				'show_in_menu'      => false,
				'show_ui'           => true,
				'rewrite'           => [ 'slug' => 'gg-booking-class-category' ],
				'meta_box_cb'       => [ self::class, 'render_meta_box' ],
				'capabilities'      => [
					'manage_terms' => 'gg_manage_classes',
					'edit_terms'   => 'gg_manage_classes',
					'delete_terms' => 'gg_manage_classes',
					'assign_terms' => 'gg_manage_classes',
				],
			]
		);
	}

	/**
	 * Wraps WordPress's default hierarchical-taxonomy metabox renderer
	 * with a short descriptor explaining what Class Category means.
	 *
	 * @param \WP_Post             $post Post being edited.
	 * @param array<string, mixed> $box  Metabox args.
	 */
	public static function render_meta_box( \WP_Post $post, array $box ): void {
		echo '<p class="description" style="margin:0 0 8px;font-style:italic;">';
		esc_html_e( 'What the class is about — subject area like Vinyasa Yoga, Ceramics, BJJ.', 'gather-grove-booking' );
		echo '</p>';
		post_categories_meta_box( $post, $box );
	}

	// ---------------------------------------------------------------------------
	// Private helpers
	// ---------------------------------------------------------------------------

	private function labels(): array {
		return [
			'name'                       => esc_html_x( 'Class Categories', 'taxonomy general name', 'gather-grove-booking' ),
			'singular_name'              => esc_html_x( 'Class Category', 'taxonomy singular name', 'gather-grove-booking' ),
			'search_items'               => esc_html__( 'Search Class Categories', 'gather-grove-booking' ),
			'all_items'                  => esc_html__( 'All Class Categories', 'gather-grove-booking' ),
			'parent_item'                => esc_html__( 'Parent Class Category', 'gather-grove-booking' ),
			'parent_item_colon'          => esc_html__( 'Parent Class Category:', 'gather-grove-booking' ),
			'edit_item'                  => esc_html__( 'Edit Class Category', 'gather-grove-booking' ),
			'update_item'                => esc_html__( 'Update Class Category', 'gather-grove-booking' ),
			'add_new_item'               => esc_html__( 'Add New Class Category', 'gather-grove-booking' ),
			'new_item_name'              => esc_html__( 'New Class Category Name', 'gather-grove-booking' ),
			'not_found'                  => esc_html__( 'No class categories found.', 'gather-grove-booking' ),
			'no_terms'                   => esc_html__( 'No class categories', 'gather-grove-booking' ),
			'items_list_navigation'      => esc_html__( 'Class Categories list navigation', 'gather-grove-booking' ),
			'items_list'                 => esc_html__( 'Class Categories list', 'gather-grove-booking' ),
			'menu_name'                  => esc_html__( 'Class Categories', 'gather-grove-booking' ),
			'back_to_items'              => esc_html__( '&larr; Go to Class Categories', 'gather-grove-booking' ),
		];
	}
}
