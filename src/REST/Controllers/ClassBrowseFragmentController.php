<?php
/**
 * REST controller — returns the rendered Discovery class-grid HTML fragment.
 *
 * Route: GET /gather-grove/v1/classes-fragment
 *
 * Backs the Discovery widget's live filtering (Discovery arc D2). Mirrors
 * ScheduleFragmentController, but browses CLASSES (ggrove_class offerings) rather
 * than sessions: it composes the Step-1 data layer (ClassService::query for
 * taxonomy facets + ClassSearch for broad free-text search) and renders each
 * card through the shared ClassCardRenderer, so the live-filtered grid is
 * byte-identical to the widget's server-side first paint.
 *
 * Returns {"html": "..."} containing the .gg-booking-discovery-results markup.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\REST\Controllers;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Elementor\Render\ClassGridRenderer;

final class ClassBrowseFragmentController {

	private const NAMESPACE = 'gather-grove/v1';

	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/classes-fragment',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_fragment' ],
					'permission_callback' => '__return_true',
					'args'                => [
						'widget_id'            => [ 'required' => true,  'sanitize_callback' => 'sanitize_text_field' ],
						// CSV term-id list per facet ("5" or "5,8") — multi-select OR.
						'gg_category'          => [ 'required' => false, 'sanitize_callback' => 'sanitize_text_field', 'default' => '' ],
						'gg_type'              => [ 'required' => false, 'sanitize_callback' => 'sanitize_text_field', 'default' => '' ],
						'gg_level'             => [ 'required' => false, 'sanitize_callback' => 'sanitize_text_field', 'default' => '' ],
						'gg_search'            => [ 'required' => false, 'sanitize_callback' => 'sanitize_text_field', 'default' => '' ],
						'gg_page'              => [ 'required' => false, 'sanitize_callback' => 'absint',              'default' => 1 ],
						'per_page'             => [ 'required' => false, 'sanitize_callback' => 'absint',              'default' => 9 ],
						// Card display settings → ClassCardRenderer.
						'show_featured_image'  => [ 'required' => false, 'sanitize_callback' => 'sanitize_key',        'default' => 'yes' ],
						'show_type'            => [ 'required' => false, 'sanitize_callback' => 'sanitize_key',        'default' => 'yes' ],
						'show_level'           => [ 'required' => false, 'sanitize_callback' => 'sanitize_key',        'default' => 'yes' ],
						'show_category'        => [ 'required' => false, 'sanitize_callback' => 'sanitize_key',        'default' => 'yes' ],
						'show_title'           => [ 'required' => false, 'sanitize_callback' => 'sanitize_key',        'default' => 'yes' ],
						'link_title'           => [ 'required' => false, 'sanitize_callback' => 'sanitize_key',        'default' => 'yes' ],
						'show_description'     => [ 'required' => false, 'sanitize_callback' => 'sanitize_key',        'default' => 'yes' ],
						'show_next_session'    => [ 'required' => false, 'sanitize_callback' => 'sanitize_key',        'default' => 'yes' ],
						'show_instructor'      => [ 'required' => false, 'sanitize_callback' => 'sanitize_key',        'default' => 'yes' ],
						'show_capacity'        => [ 'required' => false, 'sanitize_callback' => 'sanitize_key',        'default' => 'no' ],
						'show_price'           => [ 'required' => false, 'sanitize_callback' => 'sanitize_key',        'default' => 'yes' ],
						'show_button'          => [ 'required' => false, 'sanitize_callback' => 'sanitize_key',        'default' => 'no' ],
						'card_image_source'    => [ 'required' => false, 'sanitize_callback' => 'sanitize_key',        'default' => 'featured' ],
						'image_size'           => [ 'required' => false, 'sanitize_callback' => 'sanitize_key',        'default' => 'medium' ],
						'book_button_text'     => [ 'required' => false, 'sanitize_callback' => 'sanitize_text_field', 'default' => '' ],
						'full_button_text'     => [ 'required' => false, 'sanitize_callback' => 'sanitize_text_field', 'default' => '' ],
						'book_button_behavior' => [ 'required' => false, 'sanitize_callback' => 'sanitize_key',        'default' => 'modal' ],
						'booking_url'          => [ 'required' => false, 'sanitize_callback' => 'esc_url_raw',         'default' => '' ],
						'no_classes_text'      => [ 'required' => false, 'sanitize_callback' => 'sanitize_text_field', 'default' => '' ],
					],
				],
			]
		);
	}

	/**
	 * GET /gather-grove/v1/classes-fragment
	 *
	 * Maps request params → ClassGridRenderer args. The renderer is shared with
	 * the DiscoveryWidget's server-side first paint so the two never diverge.
	 */
	public function get_fragment( \WP_REST_Request $request ): \WP_REST_Response {
		$behavior   = (string) $request->get_param( 'book_button_behavior' );
		$modal_attr = ( 'modal' === ( '' !== $behavior ? $behavior : 'modal' ) ) ? ' data-gg-modal="1"' : '';

		$html = ClassGridRenderer::render(
			[
				'widget_id'       => (string) $request->get_param( 'widget_id' ),
				'category_ids'    => ClassGridRenderer::parse_term_ids( $request->get_param( 'gg_category' ) ),
				'type_ids'        => ClassGridRenderer::parse_term_ids( $request->get_param( 'gg_type' ) ),
				'level_ids'       => ClassGridRenderer::parse_term_ids( $request->get_param( 'gg_level' ) ),
				'search'          => (string) $request->get_param( 'gg_search' ),
				'page'            => (int) $request->get_param( 'gg_page' ),
				'per_page'        => (int) $request->get_param( 'per_page' ),
				'booking_url'     => (string) $request->get_param( 'booking_url' ),
				'modal_attr'      => $modal_attr,
				'no_classes_text' => (string) $request->get_param( 'no_classes_text' ),
				// Card display settings → ClassCardRenderer. Discovery's card
				// leads to the class page via the linked title; Book is opt-in.
				'card_settings'   => [
					'show_featured_image' => (string) $request->get_param( 'show_featured_image' ),
					'show_type'           => (string) $request->get_param( 'show_type' ),
					'show_level'          => (string) $request->get_param( 'show_level' ),
					'show_category'       => (string) $request->get_param( 'show_category' ),
					'show_title'          => (string) $request->get_param( 'show_title' ),
					'link_title'          => (string) $request->get_param( 'link_title' ),
					'show_description'    => (string) $request->get_param( 'show_description' ),
					'show_next_session'   => (string) $request->get_param( 'show_next_session' ),
					'show_instructor'     => (string) $request->get_param( 'show_instructor' ),
					'show_capacity'       => (string) $request->get_param( 'show_capacity' ),
					'show_price'          => (string) $request->get_param( 'show_price' ),
					'show_button'         => (string) $request->get_param( 'show_button' ),
					'card_image_source'   => (string) $request->get_param( 'card_image_source' ),
					'image_size'          => (string) $request->get_param( 'image_size' ),
					'book_button_text'    => (string) $request->get_param( 'book_button_text' ),
					'full_button_text'    => (string) $request->get_param( 'full_button_text' ),
				],
			]
		);

		return rest_ensure_response( [ 'html' => $html ] );
	}
}
