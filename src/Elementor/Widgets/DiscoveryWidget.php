<?php
/**
 * Class Discovery widget — a native, free-tier browse grid of class offerings
 * (Discovery arc D2).
 *
 * Top-level "what does this studio offer?" surface: a filterable grid of class
 * cards (Category / Type / Level facets + free-text search) that supersedes the
 * class single page (the "View" action via a linked title), where the schedule
 * + booking live — discover *what*, dive in for *when*. An optional Book button
 * is opt-in per card.
 *
 * Built on the Widget Kit: LayoutControls (Frame), GridControls (columns),
 * FilterControls (filter fields), ButtonControls (pills as toggle buttons +
 * the card Book button), EditorPreviewControls, BookButtonBehavior. Renders the
 * grid through the shared ClassGridRenderer / ClassCardRenderer, and live-filters
 * via the classes-fragment REST endpoint (gg-booking-discovery.js).
 *
 * Single-entity (Classes) for D2; the entity selector + other entities arrive
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\Widgets;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Core\REST\Nonce;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Elementor\Kit\BookButtonBehavior;
use GatherGrove\Core\Elementor\Kit\ButtonControls;
use GatherGrove\Core\Elementor\Kit\EditorPreviewControls;
use GatherGrove\Core\Elementor\Kit\FilterControls;
use GatherGrove\Core\Elementor\Kit\GridControls;
use GatherGrove\Core\Elementor\Kit\ImageControls;
use GatherGrove\Core\Elementor\Kit\LayoutControls;
use GatherGrove\Booking\Elementor\Render\ClassGridRenderer;
use GatherGrove\Booking\Utilities\ClassMedia;

final class DiscoveryWidget extends \Elementor\Widget_Base {

	use BookButtonBehavior;
	use ButtonControls;
	use EditorPreviewControls;
	use FilterControls;
	use GridControls;
	use ImageControls;
	use LayoutControls;
	use \GatherGrove\Core\Elementor\Kit\PaletteControls;

	/** The facets a Discovery instance can expose, keyed by GET param. */
	private const FACETS = [
		'gg_category' => [ 'taxonomy' => 'ggrove_class_category', 'toggle' => 'facet_category', 'label' => 'Category' ],
		'gg_type'     => [ 'taxonomy' => 'ggrove_class_type',     'toggle' => 'facet_type',     'label' => 'Type' ],
		'gg_level'    => [ 'taxonomy' => 'ggrove_class_level',    'toggle' => 'facet_level',    'label' => 'Level' ],
	];

	public function get_name(): string {
		return 'gg_discovery';
	}

	public function get_title(): string {
		return esc_html__( 'Class Discovery', 'gather-grove-booking' );
	}

	public function get_icon(): string {
		return 'eicon-filter';
	}

	public function get_categories(): array {
		return [ 'gather-grove-booking' ];
	}

	public function get_keywords(): array {
		return [ 'gather', 'grove', 'class', 'classes', 'discovery', 'browse', 'filter', 'search', 'grid' ];
	}

	public function get_script_depends(): array {
		return [ 'gather-grove-booking-core', 'gather-grove-discovery' ];
	}

	/**
	 * Rule 4 — the shared stylesheet loads only when a Booking widget is on
	 * the page: declared here, enqueued by Elementor at render.
	 *
	 * @return string[]
	 */
	public function get_style_depends(): array {
		return [ 'gather-grove-booking' ];
	}

	protected function register_controls(): void {
		$this->register_content_controls();
		$this->register_style_controls();
	}

	// =====================================================================
	// Content
	// =====================================================================

	private function register_content_controls(): void {
		// --- Browse (view + facets) ---
		$this->start_controls_section(
			'section_browse',
			[ 'label' => esc_html__( 'Browse', 'gather-grove-booking' ) ]
		);

		$this->add_control(
			'per_page',
			[
				'label'   => esc_html__( 'Classes per page', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::NUMBER,
				'min'     => 1,
				'max'     => 48,
				'default' => 9,
			]
		);

		$this->add_control(
			'facet_display',
			[
				'label'       => esc_html__( 'Filter Style', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::SELECT,
				'default'     => 'pills',
				'options'     => [
					'pills'     => esc_html__( 'Tag pills (grouped)', 'gather-grove-booking' ),
					'cloud'     => esc_html__( 'Tag cloud (merged, sized by popularity)', 'gather-grove-booking' ),
					'dropdowns' => esc_html__( 'Dropdowns', 'gather-grove-booking' ),
				],
				'description' => esc_html__( 'Pills group tags by taxonomy with an "All" reset. Cloud merges every tag into one alphabetical cloud, sized by how many classes use each tag. Dropdowns are compact selects.', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'show_filter_button',
			[
				'label'        => esc_html__( 'Show Apply Button', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => '',
				'description'  => esc_html__( 'Filtering is live as visitors click or type, so the button is usually unnecessary. Turn it on to show an explicit "Filter" button (it always works as a fallback when JavaScript is off).', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'show_search',
			[
				'label'        => esc_html__( 'Search Field', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
				'description'  => esc_html__( 'Searches class name, description, instructor, and tags. Filters live as the visitor types.', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'search_placeholder',
			[
				'label'     => esc_html__( 'Search Placeholder', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::TEXT,
				'default'   => esc_html__( 'Search classes…', 'gather-grove-booking' ),
				'condition' => [ 'show_search' => 'yes' ],
			]
		);

		$this->add_control(
			'facets_heading',
			[
				'label'     => esc_html__( 'Filters', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::HEADING,
				'separator' => 'before',
			]
		);

		$this->add_control(
			'facet_category',
			[
				'label'        => esc_html__( 'Category Filter', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			]
		);

		$this->add_control(
			'facet_type',
			[
				'label'        => esc_html__( 'Type Filter', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			]
		);

		$this->add_control(
			'facet_level',
			[
				'label'        => esc_html__( 'Level Filter', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			]
		);

		$this->add_control(
			'facet_multi_select',
			[
				'label'        => esc_html__( 'Allow Multiple Tags', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => '',
				'separator'    => 'before',
				'description'  => esc_html__( 'Let visitors pick several tags within a filter (e.g. Yoga or Meditation) to broaden results. Applies to pills and cloud; dropdowns stay single-select.', 'gather-grove-booking' ),
				'condition'    => [ 'facet_display' => [ 'pills', 'cloud' ] ],
			]
		);

		// Per-placement appearance (ADR 0001 payload 3c): Inherit the page brand,
		// the Gather Grove default, or a named palette scoped to this widget.
		$this->gg_register_palette_control(
			array(
				'description' => esc_html__(
					'Inherit the page brand, use the Gather Grove default, or apply a named palette to this Discovery grid.',
					'gather-grove-booking'
				),
			)
		);

		$this->end_controls_section();

		// --- Card (rule-117 per-element visibility) ---
		$this->start_controls_section(
			'section_card',
			[ 'label' => esc_html__( 'Card', 'gather-grove-booking' ) ]
		);

		$this->add_control(
			'show_featured_image',
			[
				'label'        => esc_html__( 'Show Image', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			]
		);

		// Image Source (Featured / Flyer / Auto) and Image Resolution live in the
		// Style → Featured Image section alongside the rest of the image controls
		// (mirroring ClassCardWidget); keys `card_image_source` / `image_size`
		// are unchanged so saved values carry over.

		foreach (
			[
				'show_type'         => [ esc_html__( 'Show Type Badge', 'gather-grove-booking' ), 'yes' ],
				'show_level'        => [ esc_html__( 'Show Level Badge', 'gather-grove-booking' ), 'yes' ],
				'show_category'     => [ esc_html__( 'Show Category Badge', 'gather-grove-booking' ), 'yes' ],
				'show_title'        => [ esc_html__( 'Show Class Name', 'gather-grove-booking' ), 'yes' ],
				'link_title'        => [ esc_html__( 'Link Name to Class Page', 'gather-grove-booking' ), 'yes' ],
				'show_description'  => [ esc_html__( 'Show Description', 'gather-grove-booking' ), 'yes' ],
				'show_next_session' => [ esc_html__( 'Show Next Session', 'gather-grove-booking' ), 'yes' ],
				'show_instructor'   => [ esc_html__( 'Show Instructor', 'gather-grove-booking' ), 'yes' ],
				'show_capacity'     => [ esc_html__( 'Show Capacity', 'gather-grove-booking' ), '' ],
				'show_price'        => [ esc_html__( 'Show Price', 'gather-grove-booking' ), 'yes' ],
			] as $key => $info
		) {
			$this->add_control(
				$key,
				[
					'label'        => $info[0],
					'type'         => \Elementor\Controls_Manager::SWITCHER,
					'return_value' => 'yes',
					'default'      => $info[1],
				]
			);
		}

		$this->add_control(
			'show_button',
			[
				'label'        => esc_html__( 'Show Book Button', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => '',
				'separator'    => 'before',
				'description'  => esc_html__( 'Off by default — Discovery cards lead to the class page. Turn on to add a Book button to each card.', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'book_button_text',
			[
				'label'     => esc_html__( 'Book Button Text', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::TEXT,
				'default'   => esc_html__( 'Book This Class', 'gather-grove-booking' ),
				'condition' => [ 'show_button' => 'yes' ],
			]
		);

		$this->add_control(
			'full_button_text',
			[
				'label'     => esc_html__( 'Full Button Text', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::TEXT,
				'default'   => esc_html__( 'Join Waitlist', 'gather-grove-booking' ),
				'condition' => [ 'show_button' => 'yes' ],
			]
		);

		$this->gg_register_book_button_behavior(
			[ 'condition' => [ 'show_button' => 'yes' ] ]
		);

		$this->add_control(
			'use_custom_booking_url',
			[
				'label'        => esc_html__( 'Custom Booking Page', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => '',
				'condition'    => [ 'show_button' => 'yes' ],
			]
		);

		$this->add_control(
			'booking_page_url',
			[
				'label'         => esc_html__( 'Booking Page URL', 'gather-grove-booking' ),
				'type'          => \Elementor\Controls_Manager::URL,
				'show_external' => false,
				'condition'     => [
					'show_button'            => 'yes',
					'use_custom_booking_url' => 'yes',
				],
			]
		);

		$this->add_control(
			'no_classes_text',
			[
				'label'     => esc_html__( 'Empty Text', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::TEXT,
				// Default follows the Custom Label plural (rule 124); saved
				// widgets keep their persisted text.
				'default'   => sprintf(
					/* translators: %s: the studio's plural class label, lowercase (e.g. "classes", "sessions") */
					esc_html__( 'No %s match your filters.', 'gather-grove-booking' ),
					esc_html( mb_strtolower( \GatherGrove\Booking\Utilities\LabelHelper::class_plural() ) )
				),
				'separator' => 'before',
			]
		);

		$this->end_controls_section();

		// --- Editor preview ---
		$this->start_controls_section(
			'section_editor_preview',
			[ 'label' => esc_html__( 'Editor Preview', 'gather-grove-booking' ) ]
		);
		$this->gg_register_editor_preview_controls();
		$this->end_controls_section();
	}

	// =====================================================================
	// Style
	// =====================================================================

	private function register_style_controls(): void {
		// --- Layout / Frame (rule 122) ---
		$this->start_controls_section(
			'section_style_layout',
			[ 'label' => esc_html__( 'Layout', 'gather-grove-booking' ), 'tab' => \Elementor\Controls_Manager::TAB_STYLE ]
		);
		$this->gg_register_layout_controls(
			[
				'frame' => true,
				'items' => [
					[
						// Image alignment lives here, not in the Featured Image
						// section — Layout owns all positioning (rule 117). The
						// card image wrapper consumes `--gg-card-image-align` via
						// justify-content; only visible when Image Size < 100%.
						'key'       => 'card_image_alignment',
						'label'     => esc_html__( 'Image', 'gather-grove-booking' ),
						'selector'  => '{{WRAPPER}}',
						'mode'      => 'var',
						'var'       => '--gg-card-image-align',
						'condition' => [ 'show_featured_image' => 'yes' ],
					],
				],
			]
		);
		$this->end_controls_section();

		// --- Filter bar ---
		$this->start_controls_section(
			'section_style_filters',
			[ 'label' => esc_html__( 'Filter Bar', 'gather-grove-booking' ), 'tab' => \Elementor\Controls_Manager::TAB_STYLE ]
		);

		$this->add_responsive_control(
			'filters_gap',
			[
				'label'      => esc_html__( 'Gap', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'range'      => [ 'px' => [ 'min' => 0, 'max' => 48 ] ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-discovery-filters' => 'gap: {{SIZE}}{{UNIT}};',
				],
			]
		);

		// Dropdown fields (Kit FilterControls).
		$this->gg_register_filter_controls(
			[
				'prefix'         => 'filter',
				'field_selector' => '{{WRAPPER}} .gg-booking-discovery-filters__field select, {{WRAPPER}} .gg-booking-discovery-filters__search',
				'label_selector' => '{{WRAPPER}} .gg-booking-discovery-filters__field > span',
				'heading'        => esc_html__( 'Fields & Search', 'gather-grove-booking' ),
			]
		);

		// Tag pills are toggle/selectable buttons (button class #3, rule 117).
		$this->gg_register_button_controls(
			[
				'prefix'            => 'pill',
				'selector'          => '{{WRAPPER}} .gg-booking-discovery-pill',
				'selected_selector' => '{{WRAPPER}} .gg-booking-discovery-pill.is-active',
				'heading'           => esc_html__( 'Tag Pills', 'gather-grove-booking' ),
				'primary'           => true,
				'with_selected'     => true,
			]
		);

		// No-JS "Filter" submit button.
		$this->gg_register_button_controls(
			[
				'prefix'   => 'filter_button',
				'selector' => '{{WRAPPER}} .gg-booking-discovery-filters__submit',
				'heading'  => esc_html__( 'Apply Button', 'gather-grove-booking' ),
				'primary'  => false,
			]
		);

		$this->end_controls_section();

		// --- Grid ---
		$this->start_controls_section(
			'section_style_grid',
			[ 'label' => esc_html__( 'Grid', 'gather-grove-booking' ), 'tab' => \Elementor\Controls_Manager::TAB_STYLE ]
		);
		$this->gg_register_grid_controls(
			[
				'selector'       => '{{WRAPPER}} .gg-booking-discovery-grid',
				'key'            => 'grid_columns',
				'mobile_default' => '1',
			]
		);
		$this->end_controls_section();

		// --- Featured Image (rule-117 canonical image model, shared with the
		// Class Card widget: same Kit builder, same selectors — Discovery cards
		// render through the same ClassCardRenderer markup, so the controls
		// style both the initial grid and REST-filtered fragments). ---
		$this->start_controls_section(
			'section_style_featured_image',
			[
				'label'     => esc_html__( 'Featured Image', 'gather-grove-booking' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => [ 'show_featured_image' => 'yes' ],
			]
		);

		$this->gg_register_image_controls(
			[
				'prefix'           => 'card_image',
				'selector'         => '{{WRAPPER}} img.gg-booking-class-card__img, {{WRAPPER}} .gg-booking-class-card__img--placeholder',
				'wrapper_selector' => '{{WRAPPER}} .gg-booking-class-card__image',
				'with_source'      => true,
				'source_options'   => ClassMedia::source_options(),
				'source_default'   => ClassMedia::SOURCE_FEATURED,
				'default_aspect'   => '16/9',
				'default_size'     => 100,
			]
		);

		// Image Resolution — which registered WordPress image size is fetched (a
		// performance / sharpness knob), distinct from the builder's "Size"
		// control (rendered width). Key kept as `image_size` (the legacy content-
		// tab "Image Size" control) so saved values carry over.
		$this->add_control(
			'image_size',
			[
				'label'       => esc_html__( 'Image Resolution', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::SELECT,
				'default'     => 'medium',
				'options'     => [
					'thumbnail' => esc_html__( 'Thumbnail', 'gather-grove-booking' ),
					'medium'    => esc_html__( 'Medium', 'gather-grove-booking' ),
					'large'     => esc_html__( 'Large', 'gather-grove-booking' ),
					'full'      => esc_html__( 'Full', 'gather-grove-booking' ),
				],
				'description' => esc_html__( 'Which stored image size to load. Larger = sharper but heavier; the rendered dimensions are set by the Size and Aspect Ratio controls above.', 'gather-grove-booking' ),
				'separator'   => 'before',
			]
		);

		$this->end_controls_section();

		// --- Card (container chrome; internals inherit the token-driven base
		// card CSS shared with the Class Card widget) ---
		$this->start_controls_section(
			'section_style_card',
			[ 'label' => esc_html__( 'Card', 'gather-grove-booking' ), 'tab' => \Elementor\Controls_Manager::TAB_STYLE ]
		);

		$this->add_control(
			'card_background',
			[
				'label'     => esc_html__( 'Background', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-discovery-grid .gg-booking-class-card' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Border::get_type(),
			[
				'name'     => 'card_border',
				'selector' => '{{WRAPPER}} .gg-booking-discovery-grid .gg-booking-class-card',
			]
		);

		$this->add_responsive_control(
			'card_radius',
			[
				'label'      => esc_html__( 'Border Radius', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', '%' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-discovery-grid .gg-booking-class-card' => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}}; overflow: hidden;',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Box_Shadow::get_type(),
			[
				'name'     => 'card_shadow',
				'selector' => '{{WRAPPER}} .gg-booking-discovery-grid .gg-booking-class-card',
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'card_title_typography',
				'label'    => esc_html__( 'Title Typography', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-class-card__title',
			]
		);

		$this->end_controls_section();

		// --- Card Book button (opt-in) ---
		$this->start_controls_section(
			'section_style_card_button',
			[
				'label'     => esc_html__( 'Book Button', 'gather-grove-booking' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => [ 'show_button' => 'yes' ],
			]
		);
		$this->gg_register_button_controls(
			[
				'prefix'      => 'card_book_button',
				'selector'    => '{{WRAPPER}} .gg-booking-class-card .gg-booking-btn',
				'primary'     => true,
				'with_border' => true,
			]
		);
		$this->end_controls_section();
	}

	// =====================================================================
	// Render
	// =====================================================================

	protected function render(): void {
		$settings = $this->get_settings_for_display();
		$is_edit  = \Elementor\Plugin::$instance->editor->is_edit_mode();

		if ( $is_edit && ! $this->gg_preview_real_data( $settings ) ) {
			$this->render_editor_placeholder( $settings );
			return;
		}

		$widget_uid = 'gg-booking-discovery-' . $this->get_id();
		$per_page   = max( 1, min( 48, (int) ( $settings['per_page'] ?? 9 ) ) );

		// Active filter state (live from URL; shared links + pagination win).
		// Each facet is a CSV term-id list (multi-select OR; one id in single mode).
		$category_ids = ClassGridRenderer::parse_term_ids( sanitize_text_field( wp_unslash( $_GET['gg_category'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$type_ids     = ClassGridRenderer::parse_term_ids( sanitize_text_field( wp_unslash( $_GET['gg_type'] ?? '' ) ) );     // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$level_ids    = ClassGridRenderer::parse_term_ids( sanitize_text_field( wp_unslash( $_GET['gg_level'] ?? '' ) ) );    // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$search       = isset( $_GET['gg_search'] ) ? sanitize_text_field( wp_unslash( $_GET['gg_search'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page         = isset( $_GET['gg_page'] ) ? max( 1, absint( wp_unslash( $_GET['gg_page'] ) ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$booking_url   = $this->resolve_booking_page_url( $settings );
		$modal_attr    = $this->gg_book_button_modal_attr( $settings );
		// Book buttons in modal mode need the booking runtime (GGModal +
		// GGBookingForm + the localized gatherGroveBooking config) enqueued on
		// THIS page — Discovery-only pages otherwise render data-gg-modal
		// buttons that silently no-op (found on The Source onboarding).
		if ( 'yes' === ( $settings['show_button'] ?? '' ) ) {
			$this->gg_maybe_enqueue_booking_modal( $settings );
		}
		$card_settings = $this->build_card_settings( $settings );
		$multi         = 'yes' === ( $settings['facet_multi_select'] ?? '' )
			&& in_array( (string) ( $settings['facet_display'] ?? 'pills' ), [ 'pills', 'cloud' ], true );

		$active = [ 'gg_category' => $category_ids, 'gg_type' => $type_ids, 'gg_level' => $level_ids ];

		$grid_args = [
			'widget_id'       => $this->get_id(),
			'category_ids'    => $category_ids,
			'type_ids'        => $type_ids,
			'level_ids'       => $level_ids,
			'search'          => $search,
			'page'            => $page,
			'per_page'        => $per_page,
			'card_settings'   => $card_settings,
			'booking_url'     => $booking_url,
			'modal_attr'      => $modal_attr,
			'no_classes_text' => (string) ( $settings['no_classes_text'] ?? '' ),
		];

		$fragment_config = array_merge(
			[
				'widgetId'   => $this->get_id(),
				'restUrl'    => esc_url_raw( rest_url( 'gather-grove/booking/v1/classes-fragment' ) ),
				'nonce'      => Nonce::for_output(),
				'perPage'    => $per_page,
				'bookingUrl' => esc_url_raw( $booking_url ),
				'multiSelect' => $multi,
				'bookButtonBehavior' => (string) ( $settings['book_button_behavior'] ?? 'modal' ),
				'noClassesText'      => (string) ( $settings['no_classes_text'] ?? '' ),
			],
			$this->card_settings_for_js( $card_settings )
		);

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag; $attrs are esc_attr()'d above.
		echo wp_kses( $this->gg_widget_wrapper_open(
			$settings,
			array(
				'base'         => 'gg-booking-widget-inner',
				'marker'       => 'gg-booking--gg',
				'attrs'        => ' id="' . esc_attr( $widget_uid ) . '"',
			)
		), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
		wp_add_inline_script(
			'gather-grove-discovery',
			'window.ggDiscoveryWidgets = window.ggDiscoveryWidgets || {};'
			. 'window.ggDiscoveryWidgets[' . wp_json_encode( $widget_uid ) . '] = ' . wp_json_encode( $fragment_config ) . ';',
			'before'
		);

		echo '<div class="gg-booking-discovery" data-gg-discovery-widget="' . esc_attr( $widget_uid ) . '">';
		$this->render_filter_bar( $settings, $widget_uid, $active, $search );
		echo wp_kses( ClassGridRenderer::render( $grid_args ), \GatherGrove\Booking\Utilities\WidgetKses::allowed() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- renderer escapes internally.
		echo '</div>';
		echo '</div>';
	}

	/**
	 * Renders the filter bar — search + the enabled facets as dropdowns or tag
	 * pills. A GET <form> so it works without JS (page reload); the Discovery JS
	 * intercepts it for live filtering. Pills are <a> links (no-JS fallback)
	 * carrying data-* for the JS.
	 *
	 * @param array<string, mixed> $settings
	 */
	/**
	 * The current request path, query string stripped — the base every facet
	 * link and the filter form's action is built from.
	 *
	 * 🚨 `strtok()` returns **false** for an empty subject, and both
	 * render_cloud() and render_facet_pills() take `string $base_url` under
	 * strict_types. So with no REQUEST_URI — WP-CLI, cron, or any render
	 * outside an HTTP request — the widget threw a TypeError instead of
	 * degrading to a relative link. Cast the result; never trust strtok() to
	 * hand back a string.
	 *
	 * Extracted from render_filter_bar() so the empty case is testable without
	 * a full Elementor render stack.
	 */
	private static function current_base_url(): string {
		$request_uri = sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		return (string) strtok( $request_uri, '?' );
	}

	/**
	 * @param array<string,mixed>        $settings
	 * @param array<string,array<int,int>> $active Active term-id arrays per facet param.
	 */
	private function render_filter_bar( array $settings, string $widget_uid, array $active, string $search ): void {
		$display  = (string) ( $settings['facet_display'] ?? 'pills' );
		$base_url = self::current_base_url();

		echo '<form class="gg-booking-discovery-filters gg-booking-discovery-filters--' . esc_attr( $display ) . '" method="get" action="' . esc_url( $base_url ) . '" data-gg-discovery-filter="true" data-gg-discovery-target="' . esc_attr( $widget_uid ) . '">';

		// Search — its own full-width row above the facets.
		if ( 'yes' === ( $settings['show_search'] ?? 'yes' ) ) {
			$placeholder = '' !== trim( (string) ( $settings['search_placeholder'] ?? '' ) )
				? (string) $settings['search_placeholder']
				: __( 'Search classes…', 'gather-grove-booking' );
			echo '<div class="gg-booking-discovery-filters__search-row">';
			echo '<label class="gg-booking-discovery-filters__field gg-booking-discovery-filters__field--search"><span class="screen-reader-text">' . esc_html__( 'Search', 'gather-grove-booking' ) . '</span>';
			echo '<input type="search" name="gg_search" class="gg-booking-discovery-filters__search" value="' . esc_attr( $search ) . '" placeholder="' . esc_attr( $placeholder ) . '" autocomplete="off"></label>';
			echo '</div>';
		}

		// Facets — a merged sized cloud, or grouped pills / dropdowns.
		if ( 'cloud' === $display ) {
			$this->render_cloud( $settings, $base_url, $active, $search );
		} else {
			echo '<div class="gg-booking-discovery-filters__facets">';
			foreach ( self::FACETS as $param => $facet ) {
				if ( 'yes' !== ( $settings[ $facet['toggle'] ] ?? 'yes' ) ) {
					continue;
				}
				$terms = get_terms( [ 'taxonomy' => $facet['taxonomy'], 'hide_empty' => false ] );
				if ( is_wp_error( $terms ) || empty( $terms ) ) {
					continue;
				}
				if ( 'dropdowns' === $display ) {
					$this->render_facet_dropdown( $param, $facet, $terms, $active );
				} else {
					$this->render_facet_pills( $param, $facet, $terms, $active, $base_url );
				}
			}
			echo '</div>';
		}

		// Apply button — visible only when opted in; otherwise a screen-reader
		// submit so Enter + no-JS visitors can still apply.
		if ( 'yes' === ( $settings['show_filter_button'] ?? '' ) ) {
			echo '<button type="submit" class="gg-booking-btn gg-booking-btn--secondary gg-booking-discovery-filters__submit">' . esc_html__( 'Filter', 'gather-grove-booking' ) . '</button>';
		} else {
			echo '<button type="submit" class="screen-reader-text">' . esc_html__( 'Filter', 'gather-grove-booking' ) . '</button>';
		}
		echo '</form>';
	}

	/**
	 * Grouped pills for one facet — an "All" reset + a pill per term. Each pill
	 * carries data-gg-facet + data-gg-value so the JS treats pills and cloud
	 * tags uniformly.
	 *
	 * @param array<string,mixed>     $facet
	 * @param array<int,\WP_Term>     $terms
	 * @param array<string,int>       $active
	 */
	private function render_facet_pills( string $param, array $facet, array $terms, array $active, string $base_url ): void {
		$active_ids = (array) ( $active[ $param ] ?? [] );
		echo '<div class="gg-booking-discovery-pills" data-gg-facet="' . esc_attr( $param ) . '">';
		printf(
			'<a class="gg-booking-discovery-pill%1$s" href="%2$s" data-gg-facet="%4$s" data-gg-value="0">%3$s</a>',
			empty( $active_ids ) ? ' is-active' : '',
			esc_url( remove_query_arg( [ $param, 'gg_page' ], $base_url . $this->preserve_query( $param ) ) ),
			sprintf(
				/* translators: %s: facet label. */
				esc_html__( 'All %s', 'gather-grove-booking' ),
				esc_html( $facet['label'] )
			),
			esc_attr( $param )
		);
		foreach ( $terms as $term ) {
			printf(
				'<a class="gg-booking-discovery-pill%1$s" href="%2$s" data-gg-facet="%5$s" data-gg-value="%3$d">%4$s</a>',
				in_array( (int) $term->term_id, $active_ids, true ) ? ' is-active' : '',
				esc_url( add_query_arg( [ $param => (int) $term->term_id, 'gg_page' => 1 ], $base_url . $this->preserve_query( $param ) ) ),
				(int) $term->term_id,
				esc_html( $term->name ),
				esc_attr( $param )
			);
		}
		echo '</div>';
	}

	/**
	 * A <select> dropdown for one facet.
	 *
	 * @param array<string,mixed> $facet
	 * @param array<int,\WP_Term> $terms
	 * @param array<string,int>   $active
	 */
	private function render_facet_dropdown( string $param, array $facet, array $terms, array $active ): void {
		echo '<label class="gg-booking-discovery-filters__field"><span>' . esc_html( $facet['label'] ) . '</span>';
		echo '<select name="' . esc_attr( $param ) . '">';
		echo '<option value="">' . sprintf(
			/* translators: %s: facet label. */
			esc_html__( 'All %s', 'gather-grove-booking' ),
			esc_html( $facet['label'] )
		) . '</option>';
		$active_ids = (array) ( $active[ $param ] ?? [] );
		foreach ( $terms as $term ) {
			printf(
				'<option value="%1$d"%2$s>%3$s</option>',
				(int) $term->term_id,
				in_array( (int) $term->term_id, $active_ids, true ) ? ' selected' : '',
				esc_html( $term->name )
			);
		}
		echo '</select></label>';
	}

	/**
	 * A true tag cloud — every term from the enabled facets merged into one
	 * alphabetical cloud, each sized by how many classes use it (WP-tag-cloud
	 * style). Each tag carries its own data-gg-facet so a click filters the
	 * right taxonomy. A "Clear filters" chip appears when any facet is active.
	 *
	 * @param array<string,mixed> $settings
	 * @param array<string,int>   $active
	 */
	private function render_cloud( array $settings, string $base_url, array $active, string $search ): void {
		$entries = [];
		$counts  = [];
		foreach ( self::FACETS as $param => $facet ) {
			if ( 'yes' !== ( $settings[ $facet['toggle'] ] ?? 'yes' ) ) {
				continue;
			}
			$terms = get_terms( [ 'taxonomy' => $facet['taxonomy'], 'hide_empty' => false ] );
			if ( is_wp_error( $terms ) || empty( $terms ) ) {
				continue;
			}
			foreach ( $terms as $term ) {
				$entries[] = [ 'param' => $param, 'term' => $term ];
				$counts[]  = (int) $term->count;
			}
		}
		if ( empty( $entries ) ) {
			return;
		}

		usort(
			$entries,
			static function ( $a, $b ) {
				return strcasecmp( $a['term']->name, $b['term']->name );
			}
		);
		$min = empty( $counts ) ? 0 : min( $counts );
		$max = empty( $counts ) ? 0 : max( $counts );

		echo '<div class="gg-booking-discovery-cloud">';
		foreach ( $entries as $entry ) {
			$param = (string) $entry['param'];
			$term  = $entry['term'];
			printf(
				'<a class="gg-booking-discovery-pill gg-booking-discovery-pill--cloud%1$s" style="font-size:%6$srem" href="%2$s" data-gg-facet="%5$s" data-gg-value="%3$d" title="%7$s">%4$s</a>',
				in_array( (int) $term->term_id, (array) ( $active[ $param ] ?? [] ), true ) ? ' is-active' : '',
				esc_url( add_query_arg( [ $param => (int) $term->term_id, 'gg_page' => 1 ], $base_url . $this->preserve_query( $param ) ) ),
				(int) $term->term_id,
				esc_html( $term->name ),
				esc_attr( $param ),
				esc_attr( number_format( $this->cloud_font_size( (int) $term->count, $min, $max ), 2 ) ),
				esc_attr(
					sprintf(
						/* translators: %d: number of classes with this tag. */
						_n( '%d class', '%d classes', (int) $term->count, 'gather-grove-booking' ),
						(int) $term->count
					)
				)
			);
		}

		if ( ! empty( $active['gg_category'] ) || ! empty( $active['gg_type'] ) || ! empty( $active['gg_level'] ) ) {
			$clear_base = $base_url . ( '' !== $search ? '?gg_search=' . rawurlencode( $search ) : '' );
			printf(
				'<a class="gg-booking-discovery-cloud__clear" href="%1$s" data-gg-clear="1">%2$s</a>',
				esc_url( remove_query_arg( [ 'gg_category', 'gg_type', 'gg_level', 'gg_page' ], $clear_base ) ),
				esc_html__( 'Clear filters', 'gather-grove-booking' )
			);
		}

		echo '</div>';
	}

	/** Maps a term's class-count onto a cloud font-size (rem), 0.85–1.6. */
	private function cloud_font_size( int $count, int $min, int $max ): float {
		$min_size = 0.85;
		$max_size = 1.6;
		if ( $max <= $min ) {
			return ( $min_size + $max_size ) / 2;
		}
		$ratio = ( $count - $min ) / ( $max - $min );
		return $min_size + ( $ratio * ( $max_size - $min_size ) );
	}

	/**
	 * Builds the query-string of currently-active OTHER filters, so a pill link
	 * preserves them. Excludes the facet being changed + page. Returns '' or
	 * '?key=val&…' suitable to append to the base path before add/remove_query_arg.
	 */
	private function preserve_query( string $changing_param ): string {
		$keep = [];
		foreach ( [ 'gg_category', 'gg_type', 'gg_level', 'gg_search' ] as $key ) {
			if ( $key === $changing_param ) {
				continue;
			}
			if ( isset( $_GET[ $key ] ) && '' !== $_GET[ $key ] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$keep[ $key ] = sanitize_text_field( wp_unslash( $_GET[ $key ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			}
		}
		return empty( $keep ) ? '' : '?' . http_build_query( $keep );
	}

	/**
	 * Maps widget settings → ClassCardRenderer card settings. Discovery forces
	 * link_title on (the title is the "View" action to the class page).
	 *
	 * @param array<string, mixed> $settings
	 * @return array<string, mixed>
	 */
	private function build_card_settings( array $settings ): array {
		return [
			'show_featured_image' => (string) ( $settings['show_featured_image'] ?? 'yes' ),
			'show_type'           => (string) ( $settings['show_type'] ?? 'yes' ),
			'show_level'          => (string) ( $settings['show_level'] ?? 'yes' ),
			'show_category'       => (string) ( $settings['show_category'] ?? 'yes' ),
			'show_title'          => (string) ( $settings['show_title'] ?? 'yes' ),
			'link_title'          => (string) ( $settings['link_title'] ?? 'yes' ),
			'show_description'    => (string) ( $settings['show_description'] ?? 'yes' ),
			'show_next_session'   => (string) ( $settings['show_next_session'] ?? 'yes' ),
			'show_instructor'     => (string) ( $settings['show_instructor'] ?? 'yes' ),
			'show_capacity'       => (string) ( $settings['show_capacity'] ?? '' ),
			'show_price'          => (string) ( $settings['show_price'] ?? 'yes' ),
			'show_button'         => (string) ( $settings['show_button'] ?? '' ),
			'card_image_source'   => (string) ( $settings['card_image_source'] ?? ClassMedia::SOURCE_FEATURED ),
			'image_size'          => (string) ( $settings['image_size'] ?? 'medium' ),
			'book_button_text'    => (string) ( $settings['book_button_text'] ?? '' ),
			'full_button_text'    => (string) ( $settings['full_button_text'] ?? '' ),
		];
	}

	/**
	 * The card settings the JS forwards to the fragment endpoint, camel-free
	 * (the REST param names match the card_settings keys 1:1).
	 *
	 * @param array<string, mixed> $card_settings
	 * @return array<string, mixed>
	 */
	private function card_settings_for_js( array $card_settings ): array {
		// The JS sends these verbatim as query params (snake_case keys match the
		// REST args), under a 'card' bag the Discovery JS spreads onto requests.
		return [ 'card' => $card_settings ];
	}

	private function resolve_booking_page_url( array $settings ): string {
		if ( 'yes' === ( $settings['use_custom_booking_url'] ?? '' ) ) {
			$widget_url = isset( $settings['booking_page_url']['url'] )
				? trim( (string) $settings['booking_page_url']['url'] )
				: '';
			if ( '' !== $widget_url ) {
				return $widget_url;
			}
		}

		$global_url = trim( (string) SettingsManager::get( 'general.booking_page_url', '' ) );
		if ( '' !== $global_url ) {
			return $global_url;
		}

		$page_id = (int) SettingsManager::get( 'booking.booking_page_id', 0 );
		if ( $page_id > 0 ) {
			$url = get_permalink( $page_id );
			if ( $url ) {
				return (string) $url;
			}
		}

		return '';
	}

	// =====================================================================
	// Editor placeholder
	// =====================================================================

	/**
	 * @param array<string, mixed> $settings
	 */
	private function render_editor_placeholder( array $settings ): void {
		$display = (string) ( $settings['facet_display'] ?? 'pills' );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
		echo wp_kses( $this->gg_widget_wrapper_open(
			$settings,
			array(
				'base'         => 'gg-booking-widget-inner',
				'marker'       => 'gg-booking--gg',
			)
		), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
		echo '<div class="gg-booking-discovery gg-booking-discovery--editor">';

		// Filter bar mock — mirrors the live structure (search row on top, then
		// facets in the chosen mode) so every Style control previews.
		echo '<div class="gg-booking-discovery-filters gg-booking-discovery-filters--' . esc_attr( $display ) . '">';

		if ( 'yes' === ( $settings['show_search'] ?? 'yes' ) ) {
			$placeholder = '' !== trim( (string) ( $settings['search_placeholder'] ?? '' ) )
				? (string) $settings['search_placeholder']
				: __( 'Search classes…', 'gather-grove-booking' );
			echo '<div class="gg-booking-discovery-filters__search-row">';
			echo '<label class="gg-booking-discovery-filters__field gg-booking-discovery-filters__field--search"><span class="screen-reader-text">' . esc_html__( 'Search', 'gather-grove-booking' ) . '</span>';
			echo '<input type="search" class="gg-booking-discovery-filters__search" placeholder="' . esc_attr( $placeholder ) . '" disabled></label>';
			echo '</div>';
		}

		if ( 'cloud' === $display ) {
			// A merged cloud of sample tags at varied sizes.
			echo '<div class="gg-booking-discovery-cloud">';
			$samples = [ [ 'Yoga', 1.5 ], [ 'Meditation', 1.1 ], [ 'Beginner', 1.3 ], [ 'Workshop', 0.95 ], [ 'Breathwork', 1.2 ], [ 'Series', 0.85 ] ];
			foreach ( $samples as $s ) {
				echo '<span class="gg-booking-discovery-pill gg-booking-discovery-pill--cloud" style="font-size:' . esc_attr( (string) $s[1] ) . 'rem">' . esc_html( $s[0] ) . '</span>';
			}
			echo '</div>';
		} else {
			echo '<div class="gg-booking-discovery-filters__facets">';
			foreach ( self::FACETS as $facet ) {
				if ( 'yes' !== ( $settings[ $facet['toggle'] ] ?? 'yes' ) ) {
					continue;
				}
				if ( 'dropdowns' === $display ) {
					/* translators: %s: facet label, e.g. "Category". */
					echo '<label class="gg-booking-discovery-filters__field"><span>' . esc_html( $facet['label'] ) . '</span><select disabled><option>' . sprintf( esc_html__( 'All %s', 'gather-grove-booking' ), esc_html( $facet['label'] ) ) . '</option></select></label>';
				} else {
					echo '<div class="gg-booking-discovery-pills">';
					/* translators: %s: facet label, e.g. "Category". */
					echo '<span class="gg-booking-discovery-pill is-active">' . sprintf( esc_html__( 'All %s', 'gather-grove-booking' ), esc_html( $facet['label'] ) ) . '</span>';
					echo '<span class="gg-booking-discovery-pill">' . esc_html__( 'Sample', 'gather-grove-booking' ) . '</span>';
					echo '<span class="gg-booking-discovery-pill">' . esc_html__( 'Sample', 'gather-grove-booking' ) . '</span>';
					echo '</div>';
				}
			}
			echo '</div>';
		}

		if ( 'yes' === ( $settings['show_filter_button'] ?? '' ) ) {
			echo '<span class="gg-booking-btn gg-booking-btn--secondary gg-booking-discovery-filters__submit">' . esc_html__( 'Filter', 'gather-grove-booking' ) . '</span>';
		}
		echo '</div>';

		// Sample grid — every element gated by its own toggle, same classes as
		// the live card so the Style controls preview against the placeholder.
		echo '<div class="gg-booking-discovery-grid">';
		for ( $i = 1; $i <= 3; $i++ ) {
			echo '<div class="gg-booking-class-card" style="border-left-style: solid; border-left-color: var(--gg-color-primary, #254032);">';

			if ( 'yes' === ( $settings['show_featured_image'] ?? 'yes' ) ) {
				// An <img> placeholder (not a div) so the Featured Image style
				// controls — object-fit included — preview faithfully in the editor.
				echo '<div class="gg-booking-class-card__image">';
				echo '<img class="gg-booking-class-card__img--placeholder" src="' . esc_url( \Elementor\Utils::get_placeholder_image_src() ) . '" alt="">';
				echo '</div>';
			}

			echo '<div class="gg-booking-class-card__body">';

			$show_type     = 'yes' === ( $settings['show_type'] ?? 'yes' );
			$show_level    = 'yes' === ( $settings['show_level'] ?? 'yes' );
			$show_category = 'yes' === ( $settings['show_category'] ?? 'yes' );
			if ( $show_type || $show_level || $show_category ) {
				echo '<div class="gg-booking-class-card__badges">';
				if ( $show_type ) {
					echo '<span class="gg-badge gg-badge--type">' . esc_html__( 'Type', 'gather-grove-booking' ) . '</span>';
				}
				if ( $show_level ) {
					echo '<span class="gg-badge gg-badge--level">' . esc_html__( 'Level', 'gather-grove-booking' ) . '</span>';
				}
				if ( $show_category ) {
					echo '<span class="gg-badge gg-badge--category">' . esc_html__( 'Category', 'gather-grove-booking' ) . '</span>';
				}
				echo '</div>';
			}

			if ( 'yes' === ( $settings['show_title'] ?? 'yes' ) ) {
				// Link Name to Class Page changes the title into an anchor on the
				// live card, and the Title style controls have separate link
				// colours — so the preview has to draw the anchor or those
				// controls have nothing to act on. Mirrors ClassCardWidget.
				$dw_title = esc_html__( 'Sample Class', 'gather-grove-booking' );
				if ( 'yes' === ( $settings['link_title'] ?? 'yes' ) ) {
					$dw_title = '<a href="#">' . $dw_title . '</a>';
				}
				echo '<h3 class="gg-booking-class-card__title">' . wp_kses( $dw_title, [ 'a' => [ 'href' => [] ] ] ) . '</h3>';
			}
			if ( 'yes' === ( $settings['show_description'] ?? 'yes' ) ) {
				echo '<div class="gg-booking-class-card__description"><p>' . esc_html__( 'A short class description previews here.', 'gather-grove-booking' ) . '</p></div>';
			}
			if ( 'yes' === ( $settings['show_next_session'] ?? 'yes' ) ) {
				echo '<div class="gg-booking-class-card__meta">' . esc_html__( 'Tomorrow · 6:00 pm · 60 min', 'gather-grove-booking' ) . '</div>';
			}
			if ( 'yes' === ( $settings['show_instructor'] ?? 'yes' ) ) {
				echo '<div class="gg-booking-class-card__instructor"><span>' . esc_html__( 'Sample Instructor', 'gather-grove-booking' ) . '</span></div>';
			}
			if ( 'yes' === ( $settings['show_capacity'] ?? '' ) ) {
				echo '<div class="gg-booking-class-card__capacity">' . esc_html__( '8 spots remaining', 'gather-grove-booking' ) . '</div>';
			}
			if ( 'yes' === ( $settings['show_price'] ?? 'yes' ) ) {
				echo '<div class="gg-booking-class-card__price">$20.00</div>';
			}
			if ( 'yes' === ( $settings['show_button'] ?? '' ) ) {
				echo '<div class="gg-booking-class-card__footer"><span class="gg-booking-btn gg-booking-btn--primary">' . esc_html( (string) ( $settings['book_button_text'] ?? __( 'Book This Class', 'gather-grove-booking' ) ) ) . '</span></div>';
			}

			echo '</div></div>';
		}
		echo '</div>';

		echo '</div></div>';
	}
}
