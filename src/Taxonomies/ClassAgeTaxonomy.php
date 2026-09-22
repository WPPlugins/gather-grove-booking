<?php
/**
 * Registers the ggrove_class_age taxonomy.
 *
 * Non-hierarchical taxonomy attached to the ggrove_class post type. Optional —
 * classes with no age term simply render no Age Range badge, since not
 * every studio segments by age.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Taxonomies;

defined( 'ABSPATH' ) || exit;

final class ClassAgeTaxonomy {

	public const TAXONOMY = 'ggrove_class_age';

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
					'name'          => esc_html__( 'Age Ranges', 'gather-grove-booking' ),
					'singular_name' => esc_html__( 'Age Range', 'gather-grove-booking' ),
					'add_new_item'  => esc_html__( 'Add New Age Range', 'gather-grove-booking' ),
					'edit_item'     => esc_html__( 'Edit Age Range', 'gather-grove-booking' ),
					'search_items'  => esc_html__( 'Search Age Ranges', 'gather-grove-booking' ),
					'not_found'     => esc_html__( 'No age ranges found.', 'gather-grove-booking' ),
					'all_items'     => esc_html__( 'All Age Ranges', 'gather-grove-booking' ),
					'menu_name'     => esc_html__( 'Age Ranges', 'gather-grove-booking' ),
				],
				'hierarchical'      => false,
				'public'            => true,
				'show_ui'           => true,
				'show_in_rest'      => true,
				'show_admin_column' => true,
				'show_in_menu'      => false,
				'show_in_nav_menus' => false,
				'rewrite'           => [ 'slug' => 'class-age' ],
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
	 * metabox renderer with a short descriptor explaining what Age Range
	 * means.
	 *
	 * @param \WP_Post             $post Post being edited.
	 * @param array<string, mixed> $box  Metabox args.
	 */
	public static function render_meta_box( \WP_Post $post, array $box ): void {
		echo '<p class="description" style="margin:0 0 8px;font-style:italic;">';
		esc_html_e( 'Who the class is for — e.g. All Ages, Kids 5–8, Teens, Adults 18+. Optional; leave empty to show no age badge.', 'gather-grove-booking' );
		echo '</p>';
		post_tags_meta_box( $post, $box );
	}
}
