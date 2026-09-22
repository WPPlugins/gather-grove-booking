<?php
/**
 * Registers the ggrove_class_level taxonomy.
 *
 * Non-hierarchical taxonomy attached to the ggrove_class post type.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Taxonomies;

defined( 'ABSPATH' ) || exit;

final class ClassLevelTaxonomy {

	public const TAXONOMY = 'ggrove_class_level';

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
				'labels'            => [
					'name'          => esc_html__( 'Class Levels', 'gather-grove-booking' ),
					'singular_name' => esc_html__( 'Class Level', 'gather-grove-booking' ),
					'add_new_item'  => esc_html__( 'Add New Class Level', 'gather-grove-booking' ),
					'edit_item'     => esc_html__( 'Edit Class Level', 'gather-grove-booking' ),
					'search_items'  => esc_html__( 'Search Class Levels', 'gather-grove-booking' ),
					'not_found'     => esc_html__( 'No class levels found.', 'gather-grove-booking' ),
					'all_items'     => esc_html__( 'All Class Levels', 'gather-grove-booking' ),
					'menu_name'     => esc_html__( 'Class Levels', 'gather-grove-booking' ),
				],
				'hierarchical'      => false,
				'public'            => true,
				'show_ui'           => true,
				'show_in_rest'      => true,
				'show_admin_column' => true,
				'show_in_menu'      => false,
				'show_in_nav_menus' => false,
				'rewrite'           => [ 'slug' => 'class-level' ],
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
	 * Wraps WordPress's default non-hierarchical (tag-style) taxonomy
	 * metabox renderer with a short descriptor explaining what Class
	 * Level means.
	 *
	 * @param \WP_Post             $post Post being edited.
	 * @param array<string, mixed> $box  Metabox args.
	 */
	public static function render_meta_box( \WP_Post $post, array $box ): void {
		echo '<p class="description" style="margin:0 0 8px;font-style:italic;">';
		esc_html_e( 'Skill or experience required — Beginner, All Levels, Intermediate, Advanced.', 'gather-grove-booking' );
		echo '</p>';
		post_tags_meta_box( $post, $box );
	}
}
