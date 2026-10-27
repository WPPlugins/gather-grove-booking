<?php
/**
 * Elementor widget — single class card.
 *
 * Displays a featured class with its next upcoming session, instructor,
 * capacity, price and a Book / Waitlist action. Used for hero sections,
 * spotlights and manual class promotions.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\Widgets;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Elementor\Render\ClassCardRenderer;
use GatherGrove\Booking\Utilities\ClassMedia;

final class ClassCardWidget extends \Elementor\Widget_Base {

	use \GatherGrove\Core\Elementor\Kit\ButtonControls;
	use \GatherGrove\Core\Elementor\Kit\ImageControls;
	use \GatherGrove\Core\Elementor\Kit\LayoutControls;
	use \GatherGrove\Core\Elementor\Kit\EditorPreviewControls;
	use \GatherGrove\Booking\Elementor\Kit\EditorHintControls;
	use \GatherGrove\Core\Elementor\Kit\PaletteControls;
	use \GatherGrove\Core\Elementor\Kit\SessionMetaControls;
	use \GatherGrove\Booking\Elementor\Kit\BookButtonBehavior;

	// ---------------------------------------------------------------------------
	// Widget identity
	// ---------------------------------------------------------------------------

	public function get_name(): string {
		return 'gg_class_card';
	}

	public function get_title(): string {
		return esc_html__( 'Class Card', 'gather-grove-booking' );
	}

	public function get_icon(): string {
		return 'eicon-image-box';
	}

	public function get_categories(): array {
		return [ 'gather-grove-booking' ];
	}

	/**
	 * Rule 4 — the shared stylesheet / core script load only when a Booking
	 * widget is actually on the page: declared here, enqueued by Elementor at
	 * render, the way Stripe.js already rides on get_script_depends().
	 *
	 * @return string[]
	 */
	public function get_script_depends(): array {
		return [ 'gather-grove-booking-core' ];
	}

	/** @return string[] */
	public function get_style_depends(): array {
		return [ 'gather-grove-booking' ];
	}

	public function get_keywords(): array {
		return [ 'class', 'card', 'session', 'gather grove' ];
	}

	// ---------------------------------------------------------------------------
	// Controls
	// ---------------------------------------------------------------------------

	protected function register_controls(): void {
		$this->register_content_controls();
		$this->register_style_controls();
	}

	private function register_content_controls(): void {
		// --- Class Selection -----------------------------------------------------
		$this->start_controls_section(
			'section_class',
			[
				'label' => esc_html__( 'Class Selection', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
			]
		);

		$this->add_control(
			'class_source',
			[
				'label'   => esc_html__( 'Class', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::SELECT,
				'default' => 'auto',
				'options' => [
					'auto'   => esc_html__( 'Auto-detect (current class page)', 'gather-grove-booking' ),
					'manual' => esc_html__( 'Select a specific class', 'gather-grove-booking' ),
				],
			]
		);

		$this->add_control(
			'class_id',
			[
				'label'       => esc_html__( 'Select Class', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::SELECT,
				'options'     => $this->get_class_options(),
				'default'     => '',
				'description' => esc_html__( 'Select which class to display', 'gather-grove-booking' ),
				'condition'   => [ 'class_source' => 'manual' ],
			]
		);

		$this->add_control(
			'show_featured_image',
			[
				'label'        => esc_html__( 'Show Class Image', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'label_on'     => esc_html__( 'Yes', 'gather-grove-booking' ),
				'label_off'    => esc_html__( 'No', 'gather-grove-booking' ),
				'return_value' => 'yes',
				'default'      => 'yes',
			]
		);

		// Image Source (Featured / Flyer / Auto) and Image Resolution both live in
		// the Style → Featured Image section alongside the rest of the image
		// controls (source via the Widget Kit ImageControls builder with
		// with_source=true; resolution as a sibling control).

		$this->add_control(
			'show_type',
			[
				'label'   => esc_html__( 'Show Class Type Badge', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::SWITCHER,
				'default' => 'yes',
			]
		);

		$this->add_control(
			'show_level',
			[
				'label'   => esc_html__( 'Show Level Badge', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::SWITCHER,
				'default' => 'yes',
			]
		);

		$this->add_control(
			'show_age',
			[
				'label'   => esc_html__( 'Show Age Range Badge', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::SWITCHER,
				'default' => 'yes',
			]
		);

		$this->add_control(
			'show_category',
			[
				'label'   => esc_html__( 'Show Category Badge', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::SWITCHER,
				'default' => 'yes',
			]
		);

		// Class name / title. Default on; turned OFF by the starter
		// single-class template where a hero band above already shows the
		// title (so it isn't rendered twice).
		$this->add_control(
			'show_title',
			[
				'label'   => esc_html__( 'Show Class Name', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::SWITCHER,
				'default' => 'yes',
			]
		);

		// Link the class name to its single page. Off by default (a card pinned
		// to one class on a landing page usually isn't a navigation link); turned
		// on for browse surfaces like the Class Archive loop item, where the card
		// is the link to the detail page. Mirrors the already-linked instructor
		// name. Only takes effect when the name is shown.
		$this->add_control(
			'link_title',
			[
				'label'     => esc_html__( 'Link Name to Class Page', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::SWITCHER,
				'default'   => 'no',
				'condition' => [ 'show_title' => 'yes' ],
			]
		);

		// Ordered to follow the card's render flow: title → badges →
		// description → next session → instructor → capacity → price → button.
		$this->add_control(
			'show_description',
			[
				'label'        => esc_html__( 'Show Description', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			]
		);

		$this->add_control(
			'show_next_session',
			[
				'label'        => esc_html__( 'Show Next Session', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'label_on'     => esc_html__( 'Yes', 'gather-grove-booking' ),
				'label_off'    => esc_html__( 'No', 'gather-grove-booking' ),
				'return_value' => 'yes',
				'default'      => 'yes',
				'description'  => esc_html__( 'Shows the next upcoming session\'s date, time and duration. Toggle the individual parts below.', 'gather-grove-booking' ),
			]
		);

		// Per-element date / time / duration toggles (rule 117) — gated by the
		// master Show Next Session switch above. Defaults are all 'yes', so an
		// existing card that only saved show_next_session keeps rendering the
		// full "Date · Time · Duration" line unchanged.
		$this->gg_register_session_meta_controls(
			[
				'condition' => [ 'show_next_session' => 'yes' ],
			]
		);

		$this->add_control(
			'show_instructor',
			[
				'label'        => esc_html__( 'Show Instructor', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			]
		);

		$this->add_control(
			'show_capacity',
			[
				'label'        => esc_html__( 'Show Capacity', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			]
		);

		$this->add_control(
			'show_price',
			[
				'label'        => esc_html__( 'Show Price', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			]
		);

		$this->add_control(
			'show_button',
			[
				'label'        => esc_html__( 'Show Book Button', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
				'description'  => esc_html__( 'The button links to the booking page. When a next session exists it pre-selects that session; otherwise it opens the booking page so visitors can pick a date.', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'book_button_text',
			[
				'label'     => esc_html__( 'Button Text', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::TEXT,
				'default'   => esc_html__( 'Book This Class', 'gather-grove-booking' ),
				'condition' => [ 'show_button' => 'yes' ],
			]
		);

		$this->add_control(
			'full_button_text',
			[
				'label'     => esc_html__( 'Full Class Button Text', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::TEXT,
				'default'   => esc_html__( 'Join Waitlist', 'gather-grove-booking' ),
				'condition' => [ 'show_button' => 'yes' ],
			]
		);

		// Per-placement appearance (ADR 0001 payload 3c): Inherit the page brand,
		// the Gather Grove default, or a named palette scoped to this widget.
		$this->gg_register_palette_control(
			array(
				'description' => esc_html__(
					'Inherit the page brand, use the Gather Grove default, or apply a named palette to this class card.',
					'gather-grove-booking'
				),
			)
		);

		$this->end_controls_section();

		// --- Page Links ----------------------------------------------------------
		$this->start_controls_section(
			'section_links',
			[
				'label' => esc_html__( 'Page Links', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
			]
		);

		// Book Button Behavior (Kit builder). Modal mode opens the booking popup
		// in place; with no upcoming session the button links to the booking page
		// with no session_id, so the JS lets it navigate (the natural fallback).
		$this->gg_register_book_button_behavior();

		// Use Global / Override toggle (v0.7.30). Default reads from
		// GG → Settings → General → Booking Page URL.
		$this->add_control(
			'use_custom_booking_url',
			[
				'label'        => esc_html__( 'Override Booking Page URL', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'description'  => esc_html__( 'By default this widget reads the Booking Page URL from GG → Settings → General. Toggle ON to override with a custom URL for this widget only.', 'gather-grove-booking' ),
				'return_value' => 'yes',
				'default'      => '',
			]
		);

		$this->add_control(
			'booking_page_url',
			[
				'label'         => esc_html__( 'Custom Booking Page URL', 'gather-grove-booking' ),
				'type'          => \Elementor\Controls_Manager::URL,
				'placeholder'   => home_url( '/book-a-class/' ),
				'show_external' => false,
				'default'       => [ 'url' => '' ],
				'condition'     => [ 'use_custom_booking_url' => 'yes' ],
			]
		);

		$this->end_controls_section();

		// --- Editor Preview ------------------------------------------------------
		// Shared Kit controls (rule 117): "Preview in editor" (Sample/Real data)
		// + a sample-state switcher. Real data renders the SELECTED class in the
		// editor canvas so studios style against actual content; Sample data shows
		// the placeholder, with the state switcher to preview the otherwise-unseen
		// "Full → Join Waitlist" state. NO front-end effect either way.
		$this->start_controls_section(
			'section_editor_preview',
			[
				'label' => esc_html__( 'Editor Preview', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
			]
		);

		$this->gg_register_editor_preview_controls(
			[
				'states'        => [
					'available' => esc_html__( 'Available (Book)', 'gather-grove-booking' ),
					'full'      => esc_html__( 'Full (Join Waitlist)', 'gather-grove-booking' ),
				],
				'default_state' => 'available',
				'real_data_description' => esc_html__( 'Sample data shows a styleable placeholder. Real data renders the selected class in the editor — pick a class above (Class Source = Specific class). Auto-from-page mode keeps the placeholder here since the editor has no class context. No effect on the live page.', 'gather-grove-booking' ),
			]
		);

		// "Show editor hint" — empty-state caption off by default (WYSIWYG canvas).
		$this->gg_register_editor_hint();

		// Editor-only force-state preview (Kit-consistent across all widgets).
		$this->gg_register_interactive_state_control( [ 'states' => [ 'hover' ] ] );

		$this->end_controls_section();
	}

	private function register_style_controls(): void {
		// --- Layout (alignment) --------------------------------------------------
		$this->start_controls_section(
			'section_layout',
			[
				'label' => esc_html__( 'Layout', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		// Layout owns all positioning (rule 117) via the Widget Kit LayoutControls
		// builder: a master Content Alignment, then an Element Alignment
		// subsection with one control per surface. Each surface's `mode` maps to
		// the correct CSS mechanism (text-align / a flex var / etc.) so the
		// rule-31 class of bug is structurally impossible. Control keys are kept
		// verbatim from the prior hand-rolled set — saved studio alignment values
		// carry over with no orphaning.
		$this->gg_register_layout_controls(
			[
				'frame'     => true,
				'container' => [
					'key'        => 'content_alignment',
					'label'      => esc_html__( 'Content Alignment', 'gather-grove-booking' ),
					'selector'   => '{{WRAPPER}}',
					'mode'       => 'text',
					'default'    => 'left',
					'dictionary' => [
						'left'   => 'text-align: left; --gg-card-instructor-align: flex-start; --gg-badges-align: flex-start; --gg-card-image-align: flex-start;',
						'center' => 'text-align: center; --gg-card-instructor-align: center; --gg-badges-align: center; --gg-card-image-align: center;',
						'right'  => 'text-align: right; --gg-card-instructor-align: flex-end; --gg-badges-align: flex-end; --gg-card-image-align: flex-end;',
					],
				],
				'items'     => [
					[
						// Image alignment lives here (not in the Featured Image
						// section) so Layout owns all positioning. Uses the `var`
						// pattern (like Badges / Instructor) so the master Content
						// Alignment above cascades to the image too; setting this
						// control overrides it. The image wrapper consumes
						// `--gg-card-image-align` via justify-content. Only visible
						// when Image Size < 100%.
						'key'       => 'card_image_alignment',
						'label'     => esc_html__( 'Image', 'gather-grove-booking' ),
						'selector'  => '{{WRAPPER}}',
						'mode'      => 'var',
						'var'       => '--gg-card-image-align',
						'condition' => [ 'show_featured_image' => 'yes' ],
					],
					[
						'key'      => 'badges_alignment',
						'label'    => esc_html__( 'Badges', 'gather-grove-booking' ),
						'selector' => '{{WRAPPER}}',
						'mode'     => 'var',
						'var'      => '--gg-badges-align',
					],
					[
						'key'      => 'title_alignment',
						'label'    => esc_html__( 'Title', 'gather-grove-booking' ),
						'selector' => '{{WRAPPER}} .gg-booking-class-card__title',
						'mode'     => 'text',
					],
					[
						'key'      => 'description_alignment',
						'label'    => esc_html__( 'Description', 'gather-grove-booking' ),
						'selector' => '{{WRAPPER}} .gg-booking-class-card__description',
						'mode'     => 'text',
					],
					[
						'key'      => 'meta_alignment',
						'label'    => esc_html__( 'Meta Info', 'gather-grove-booking' ),
						'selector' => '{{WRAPPER}} .gg-booking-class-card__meta',
						'mode'     => 'text',
					],
					[
						'key'      => 'instructor_alignment',
						'label'    => esc_html__( 'Instructor', 'gather-grove-booking' ),
						'selector' => '{{WRAPPER}}',
						'mode'     => 'var',
						'var'      => '--gg-card-instructor-align',
					],
					[
						'key'      => 'price_alignment',
						'label'    => esc_html__( 'Price', 'gather-grove-booking' ),
						'selector' => '{{WRAPPER}} .gg-booking-class-card__price',
						'mode'     => 'text',
					],
					[
						'key'      => 'capacity_alignment',
						'label'    => esc_html__( 'Capacity', 'gather-grove-booking' ),
						'selector' => '{{WRAPPER}} .gg-booking-class-card__capacity',
						'mode'     => 'text',
					],
					[
						'key'      => 'button_alignment',
						'label'    => esc_html__( 'Button', 'gather-grove-booking' ),
						'selector' => '{{WRAPPER}} .gg-booking-class-card__footer',
						'mode'     => 'text',
					],
				],
			]
		);

		$this->end_controls_section();

		// --- Card ----------------------------------------------------------------
		$this->start_controls_section(
			'section_style_card',
			[
				'label' => esc_html__( 'Card', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		// Pads the content body only — the featured image is full-bleed to the
		// card edges by design (the card's own overflow:hidden rounds its top
		// corners to match the radius). Labeled "Content Padding" so it's clear
		// it doesn't inset the image.
		$this->add_responsive_control(
			'card_padding',
			[
				'label'       => esc_html__( 'Content Padding', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units'  => [ 'px', 'em' ],
				'description' => esc_html__( 'Padding around the text content. The featured image stays full-bleed to the card edges.', 'gather-grove-booking' ),
				'selectors'   => [
					'{{WRAPPER}} .gg-booking-class-card__body' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);

		$this->add_responsive_control(
			'card_border_radius',
			[
				'label'      => esc_html__( 'Border Radius', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', '%' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-class-card' => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Border::get_type(),
			[
				'name'     => 'card_border',
				'selector' => '{{WRAPPER}} .gg-booking-class-card',
			]
		);

		$this->add_responsive_control(
			'color_strip_width',
			[
				'label'      => esc_html__( 'Color Strip Width', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => [ 'px' ],
				'range'      => [
					'px' => [ 'min' => 0, 'max' => 20 ],
				],
				'default'    => [ 'unit' => 'px', 'size' => 4 ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-class-card' => 'border-left-width: {{SIZE}}{{UNIT}};',
				],
			]
		);

		// Card Normal / Hover state tabs (rule 117).
		$this->start_controls_tabs( 'card_state_tabs' );

		$this->start_controls_tab(
			'card_state_normal',
			[ 'label' => esc_html__( 'Normal', 'gather-grove-booking' ) ]
		);

		$this->add_control(
			'card_background',
			[
				'label'     => esc_html__( 'Background', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-class-card' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Box_Shadow::get_type(),
			[
				'name'     => 'card_box_shadow',
				'label'    => esc_html__( 'Box Shadow', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-class-card',
			]
		);

		$this->end_controls_tab();

		$this->start_controls_tab(
			'card_state_hover',
			[ 'label' => esc_html__( 'Hover', 'gather-grove-booking' ) ]
		);

		$this->add_control(
			'card_hover_background',
			[
				'label'     => esc_html__( 'Background', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-class-card:hover' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Box_Shadow::get_type(),
			[
				'name'     => 'card_hover_box_shadow',
				'label'    => esc_html__( 'Box Shadow', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-class-card:hover',
			]
		);

		$this->add_responsive_control(
			'card_hover_lift',
			[
				'label'      => esc_html__( 'Lift on Hover', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => [ 'px' ],
				'range'      => [
					'px' => [ 'min' => 0, 'max' => 20 ],
				],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-class-card:hover' => 'transform: translateY(-{{SIZE}}{{UNIT}});',
				],
			]
		);

		$this->add_responsive_control(
			'card_hover_transition',
			[
				'label'      => esc_html__( 'Transition Duration', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => [ 'ms' ],
				'range'      => [
					'ms' => [ 'min' => 0, 'max' => 1000, 'step' => 25 ],
				],
				'default'    => [ 'unit' => 'ms', 'size' => 200 ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-class-card' => 'transition: background-color {{SIZE}}{{UNIT}} ease, transform {{SIZE}}{{UNIT}} ease, box-shadow {{SIZE}}{{UNIT}} ease;',
				],
			]
		);

		$this->end_controls_tab();

		$this->end_controls_tabs();

		$this->end_controls_section();

		// --- Featured Image ------------------------------------------------------
		// Ordered before Badges to follow the canonical rule-117 section order
		// (Typography → Featured Image → Badges → Card → Book Button → …).
		$this->start_controls_section(
			'section_style_featured_image',
			[
				'label'     => esc_html__( 'Featured Image', 'gather-grove-booking' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => [ 'show_featured_image' => 'yes' ],
			]
		);

		// Widget Kit ImageControls — appearance only (rule 117: Layout owns ALL
		// positioning, so image alignment lives in the Layout section's Element
		// Alignment list, NOT here — with_alignment defaults false). ClassCard is
		// the first `with_source=true` consumer (Featured / Flyer / Auto). Image
		// Padding (insets the otherwise full-bleed image; 0 = full-bleed) is a
		// default-on Kit control. Prefix `card_image` → control keys
		// card_image_source / _aspect_ratio / _size / _custom_height /
		// _object_fit / _object_position / _border_radius / _box_shadow / _padding.
		// The paired selector lets the editor placeholder <img> (.--placeholder)
		// preview the same controls.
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

		// Image Resolution — which registered WordPress image size is fetched
		// (a performance / sharpness knob), distinct from the builder's "Size"
		// control (which is the rendered width %). Relabeled from the legacy
		// "Image Size" to avoid two "Size" controls in one section. Key kept as
		// `image_size` so saved values carry over.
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

		// =====================================================================
		// Badges & Status — Type / Level / Category badge colours plus the
		// capacity status-state colours (rule 117 status-state requirement).
		// Brand palette cascades from Elementor globals into --gg-* defaults
		// (rule 46), so only per-widget overrides live here.
		// =====================================================================
		$this->start_controls_section(
			'section_style_badges',
			[
				'label' => esc_html__( 'Badges & Status', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		$this->add_control(
			'color_badge_bg',
			[
				'label'     => esc_html__( 'Badge Background', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-badge' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'color_badge_text',
			[
				'label'     => esc_html__( 'Badge Text Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-badge' => 'color: {{VALUE}};',
				],
			]
		);

		// Capacity status states (rule 117). Base capacity text is green
		// (--gg-color-success); the Full state is red (--gg-color-error). Each is overridable
		// independently — the available control is scoped with :not(--full) so it
		// doesn't fight the Full override on the element that carries both classes.
		$this->add_control(
			'heading_capacity_status',
			[
				'label'     => esc_html__( 'Capacity Status', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::HEADING,
				'separator' => 'before',
			]
		);

		$this->add_control(
			'capacity_color',
			[
				'label'     => esc_html__( 'Spots Remaining Text', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-class-card__capacity:not(.gg-booking-class-card__capacity--full)' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'capacity_full_color',
			[
				'label'     => esc_html__( 'Full Text', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-class-card__capacity--full' => 'color: {{VALUE}};',
				],
			]
		);

		$this->end_controls_section();

		// --- Typography ----------------------------------------------------------
		$this->start_controls_section(
			'section_style_typography',
			[
				'label' => esc_html__( 'Typography', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'title_typography',
				'label'    => esc_html__( 'Title', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-class-card__title',
			]
		);

		$this->add_control(
			'title_color',
			[
				'label'     => esc_html__( 'Title Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-class-card__title' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'meta_typography',
				'label'    => esc_html__( 'Meta', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-class-card__meta',
			]
		);

		$this->add_control(
			'meta_color',
			[
				'label'     => esc_html__( 'Meta Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-class-card__meta' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'description_typography',
				'label'    => esc_html__( 'Description', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-class-card__description',
			]
		);

		$this->add_control(
			'description_color',
			[
				'label'     => esc_html__( 'Description Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-class-card__description' => 'color: {{VALUE}};',
				],
			]
		);

		$this->end_controls_section();

		// --- Button --------------------------------------------------------------
		$this->start_controls_section(
			'section_style_button',
			[
				'label' => esc_html__( 'Button', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		// Widget Kit ButtonControls — primary CTA (Normal/Hover state tabs incl.
		// box-shadow + transition). is_anchor=true applies the theme link-colour
		// text defense since the booked/waitlist action renders as an <a>. The
		// generated control keys (button_typography / _padding / _border_radius /
		// _text_color / _background / _border_color / _box_shadow / _hover_*)
		// match the prior hand-rolled set verbatim, so saved studio values carry
		// over with no orphaning.
		$this->gg_register_button_controls(
			[
				'prefix'    => 'button',
				'selector'  => '{{WRAPPER}} .gg-booking-class-card .gg-booking-btn',
				'primary'   => true,
				'is_anchor' => true,
			]
		);

		$this->end_controls_section();

		// --- Empty State -------------------------------------------------------
		// .gg-booking-class-card--empty renders when the resolved class is unpublished
		// or the Class Selection control points at a deleted post.
		$this->start_controls_section(
			'section_style_empty',
			[
				'label' => esc_html__( 'Empty State', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'empty_typography',
				'selector' => '{{WRAPPER}} .gg-booking-class-card--empty .gg-booking-class-card__body',
			]
		);

		$this->add_control(
			'empty_text_color',
			[
				'label'     => esc_html__( 'Text Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-class-card--empty .gg-booking-class-card__body' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'empty_background',
			[
				'label'     => esc_html__( 'Background', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-class-card--empty' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_responsive_control(
			'empty_text_align',
			[
				'label'     => esc_html__( 'Text Alignment', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::CHOOSE,
				'options'   => [
					'left'   => [
						'title' => esc_html__( 'Left', 'gather-grove-booking' ),
						'icon'  => 'eicon-text-align-left',
					],
					'center' => [
						'title' => esc_html__( 'Center', 'gather-grove-booking' ),
						'icon'  => 'eicon-text-align-center',
					],
					'right'  => [
						'title' => esc_html__( 'Right', 'gather-grove-booking' ),
						'icon'  => 'eicon-text-align-right',
					],
				],
				'default'   => 'center',
				'toggle'    => true,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-class-card--empty .gg-booking-class-card__body' => 'text-align: {{VALUE}};',
				],
			]
		);

		$this->end_controls_section();
	}

	/**
	 * Returns [post_id => post_title] for all published ggrove_class posts.
	 *
	 * @return array<string, string>
	 */
	private function get_class_options(): array {
		$options = [ '0' => esc_html__( '— Select a class —', 'gather-grove-booking' ) ];

		$classes = get_posts(
			[
				'post_type'      => 'ggrove_class',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
			]
		);

		foreach ( $classes as $class ) {
			$options[ (string) $class->ID ] = get_the_title( $class );
		}

		return $options;
	}

	// ---------------------------------------------------------------------------
	// Render
	// ---------------------------------------------------------------------------

	protected function render(): void {
		$settings = $this->get_settings_for_display();

		$is_edit  = \Elementor\Plugin::$instance->editor->is_edit_mode();

		// Editor: show the styleable placeholder unless the studio opted into
		// Real-data preview (editor-real-data arc / rule 117). On the live front
		// end this is always false, so we fall through to the real render below.
		if ( $is_edit && ! $this->gg_preview_real_data( $settings ) ) {
			$this->render_editor_placeholder();
			return;
		}

		// Load the booking runtime when the Book button opens the in-page popup.
		if ( ! $is_edit ) {
			$this->gg_maybe_enqueue_booking_modal( $settings );
		}

		$class_source = (string) ( $settings['class_source'] ?? 'auto' );

		if ( 'manual' === $class_source ) {
			$class_id = absint( $settings['class_id'] ?? 0 );
		} else {
			// Auto-detect: resolve from queried object.
			$class_id = 0;
			$post_id  = (int) get_the_ID();
			if ( $post_id && 'ggrove_class' === get_post_type( $post_id ) ) {
				$class_id = $post_id;
			} else {
				$queried = get_queried_object();
				if ( $queried instanceof \WP_Post && 'ggrove_class' === $queried->post_type ) {
					$class_id = (int) $queried->ID;
				}
			}
		}

		// In the editor's Real-data mode, fall back to the placeholder when no
		// class can be resolved — nothing picked yet, or auto-from-page mode has
		// no class context inside the editor canvas.
		if ( $is_edit && $class_id <= 0 ) {
			$this->render_editor_placeholder();
			return;
		}

		if ( $class_id <= 0 ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
			echo wp_kses( $this->gg_widget_wrapper_open(
				$settings,
				array(
					'base'         => 'gg-booking-widget-inner',
					'marker'       => 'gg-booking--gg',
				)
			), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
			echo '<div class="gg-booking-class-card gg-booking-class-card--empty"><div class="gg-booking-class-card__body">';
			echo '<p>' . esc_html__( 'Please select a class in the widget settings.', 'gather-grove-booking' ) . '</p>';
			echo '</div></div>';
			echo '</div>';
			return;
		}

		$class = get_post( $class_id );
		if ( ! $class || 'ggrove_class' !== $class->post_type || 'publish' !== $class->post_status ) {
			// Editor Real-data mode with an unpublished/invalid pick → placeholder.
			if ( $is_edit ) {
				$this->render_editor_placeholder();
				return;
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
			echo wp_kses( $this->gg_widget_wrapper_open(
				$settings,
				array(
					'base'         => 'gg-booking-widget-inner',
					'marker'       => 'gg-booking--gg',
				)
			), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
			echo '<div class="gg-booking-class-card gg-booking-class-card--empty"><div class="gg-booking-class-card__body">';
			echo '<p>' . esc_html__( 'Please select a class in the widget settings.', 'gather-grove-booking' ) . '</p>';
			echo '</div></div>';
			echo '</div>';
			return;
		}

		// Card markup is owned by the shared ClassCardRenderer (Discovery arc
		// D2) so this widget and the Discovery browse grid render identical
		// cards from one place. The widget keeps class resolution, the
		// widget-inner wrapper, empty states, and the two widget/Kit-specific
		// strings: the resolved booking-page URL and the Book-button modal attr.
		$booking_url = $this->resolve_booking_page_url( $settings );
		$modal_attr  = $this->gg_book_button_modal_attr( $settings );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
		echo wp_kses( $this->gg_widget_wrapper_open(
			$settings,
			array(
				'base'         => 'gg-booking-widget-inner',
				'marker'       => 'gg-booking--gg',
			)
		), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
		ClassCardRenderer::render( $class_id, $settings, $booking_url, $modal_attr );
		echo '</div>';
	}

	private function render_editor_placeholder(): void {
		$settings = $this->get_settings_for_display();

		$show_featured_image = ( $settings['show_featured_image'] ?? 'yes' ) === 'yes';
		$show_title          = ( $settings['show_title'] ?? 'yes' ) === 'yes';
		$show_description    = ( $settings['show_description'] ?? 'yes' ) === 'yes';
		$show_instructor     = ( $settings['show_instructor'] ?? 'yes' ) === 'yes';
		$show_capacity       = ( $settings['show_capacity'] ?? 'yes' ) === 'yes';
		$show_price          = ( $settings['show_price'] ?? 'yes' ) === 'yes';
		$show_next_session   = ( $settings['show_next_session'] ?? 'yes' ) === 'yes';
		$show_button         = ( $settings['show_button'] ?? 'yes' ) === 'yes';

		$preview_full = 'full' === $this->gg_preview_state( $settings );

		$book_label = (string) ( $settings['book_button_text'] ?? '' );
		if ( '' === $book_label ) {
			$book_label = __( 'Book This Class', 'gather-grove-booking' );
		}

		$full_label = (string) ( $settings['full_button_text'] ?? '' );
		if ( '' === $full_label ) {
			$full_label = __( 'Join Waitlist', 'gather-grove-booking' );
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
		echo wp_kses( $this->gg_widget_wrapper_open(
			$settings,
			array(
				'base'         => 'gg-booking-widget-inner',
				'marker'       => 'gg-booking--gg',
			)
		), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
		echo '<div class="' . esc_attr( trim( 'gg-booking-class-card ' . $this->gg_interactive_state_class() ) ) . '" style="border-left-color: #5c7a5c;">';

		if ( $show_featured_image ) {
			// No inline style on the img — the Widget Kit Featured Image controls
			// (aspect / size / object-fit / focus / radius / shadow) drive the
			// image directly. The `--placeholder` class pairs with the builder's
			// selector so those controls preview on this editor <img> (rule 117 +
			// the Kit paired-selector convention); inline styles would block them.
			echo '<div class="gg-booking-class-card__image">';
			echo '<img class="gg-booking-class-card__img--placeholder" src="' . esc_url( \Elementor\Utils::get_placeholder_image_src() ) . '" alt="">';
			echo '</div>';
		}

		echo '<div class="gg-booking-class-card__body">';

		$show_type     = ( $settings['show_type'] ?? 'yes' ) === 'yes';
		$show_level    = ( $settings['show_level'] ?? 'yes' ) === 'yes';
		$show_category = ( $settings['show_category'] ?? 'yes' ) === 'yes';
		// The live card renders an age badge via ClassCardRenderer; the preview
		// drew type/level/category but never age, so Show Age Range did nothing
		// on the canvas.
		$show_age_badge = ( $settings['show_age'] ?? 'yes' ) === 'yes';

		if ( $show_type || $show_level || $show_category || $show_age_badge ) {
			echo '<div class="gg-booking-class-card__badges">';
			if ( $show_type ) {
				echo '<span class="gg-badge gg-badge--type">' . esc_html__( 'Class', 'gather-grove-booking' ) . '</span>';
			}
			if ( $show_level ) {
				echo '<span class="gg-badge gg-badge--level">' . esc_html__( 'All Levels', 'gather-grove-booking' ) . '</span>';
			}
			if ( $show_category ) {
				echo '<span class="gg-badge gg-badge--category">' . esc_html__( 'Yoga', 'gather-grove-booking' ) . '</span>';
			}
			if ( $show_age_badge ) {
				echo '<span class="gg-badge gg-badge--age">' . esc_html__( '18+', 'gather-grove-booking' ) . '</span>';
			}
			echo '</div>';
		}

		if ( $show_title ) {
			$ph_title = esc_html__( 'Yoga Flow', 'gather-grove-booking' );
			if ( 'yes' === ( $settings['link_title'] ?? 'no' ) ) {
				$ph_title = '<a href="#">' . $ph_title . '</a>';
			}
			echo wp_kses( '<h3 class="gg-booking-class-card__title">' . $ph_title . '</h3>', \GatherGrove\Booking\Utilities\WidgetKses::allowed() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- parts escaped above.
		}

		if ( $show_description ) {
			echo '<div class="gg-booking-class-card__description">' . esc_html__( 'A balanced vinyasa flow for all levels. Build strength, flexibility and mindfulness in every session.', 'gather-grove-booking' ) . '</div>';
		}

		if ( $show_next_session ) {
			// Mirror the live render's per-element date / time / duration toggles
			// so the studio previews exactly what publishes (rule 9 / 117).
			$meta_parts = [];
			if ( ( $settings['show_date'] ?? 'yes' ) === 'yes' ) {
				$meta_parts[] = esc_html__( 'Tuesday', 'gather-grove-booking' );
			}
			if ( ( $settings['show_time'] ?? 'yes' ) === 'yes' ) {
				$meta_parts[] = esc_html__( '9:00 AM', 'gather-grove-booking' );
			}
			if ( ( $settings['show_duration'] ?? 'yes' ) === 'yes' ) {
				$meta_parts[] = esc_html__( '60 min', 'gather-grove-booking' );
			}
			if ( $meta_parts ) {
				echo '<div class="gg-booking-class-card__meta">' . esc_html( implode( ' · ', $meta_parts ) ) . '</div>';
			}
		}

		if ( $show_instructor ) {
			echo '<div class="gg-booking-class-card__instructor">';
			echo '<span>' . esc_html__( 'with Jane Smith', 'gather-grove-booking' ) . '</span>';
			echo '</div>';
		}

		if ( $show_capacity ) {
			if ( $preview_full ) {
				echo '<div class="gg-booking-class-card__capacity gg-booking-class-card__capacity--full">' . esc_html__( 'Full', 'gather-grove-booking' ) . '</div>';
			} else {
				echo '<div class="gg-booking-class-card__capacity">' . esc_html__( '8 spots remaining', 'gather-grove-booking' ) . '</div>';
			}
		}

		if ( $show_price ) {
			echo '<div class="gg-booking-class-card__price">' . esc_html( \GatherGrove\Booking\Utilities\CurrencyHelper::site( 18.00 ) ) . '</div>';
		}

		if ( $show_button ) {
			echo '<div class="gg-booking-class-card__footer">';
			if ( $preview_full ) {
				echo '<a href="#" class="gg-booking-btn gg-booking-btn--secondary" disabled>' . esc_html( $full_label ) . '</a>';
			} else {
				echo '<a href="#" class="gg-booking-btn gg-booking-btn--primary" disabled>' . esc_html( $book_label ) . '</a>';
			}
			echo '</div>';
		}

		echo '</div>'; // __body
		echo '</div>'; // gg-booking-class-card

		// Empty state preview — labelled, always rendered so Empty State
		// Style controls preview live without studio configuring an
		// unpublished class.
		echo '<div class="gg-booking-editor-placeholder__empty-preview-wrap">';
		if ( $this->gg_show_editor_hint() ) {
			echo '<div class="gg-booking-editor-placeholder__preview-label">' . esc_html__( 'Empty state preview (shown when class is unpublished or missing)', 'gather-grove-booking' ) . '</div>';
		}
		echo '<div class="gg-booking-class-card gg-booking-class-card--empty"><div class="gg-booking-class-card__body">';
		echo esc_html__( 'Class not found or unpublished.', 'gather-grove-booking' );
		echo '</div></div>';
		echo '</div>';

		echo '</div>'; // gg-booking-widget-inner
	}

	// ---------------------------------------------------------------------------
	// Helpers
	// ---------------------------------------------------------------------------

	// get_next_session() + format_session_when() moved to the shared
	// ClassCardRenderer (Discovery arc D2). resolve_booking_page_url() stays —
	// render() still calls it to pass the booking URL into the renderer.

	/**
	 * Resolves the URL of the page that hosts the booking form.
	 *
	 * Resolution order:
	 *   1. The widget's "Booking Page URL" control.
	 *   2. The page id stored in SettingsManager under "booking.booking_page_id".
	 *
	 * Returns an empty string when no valid booking page can be determined,
	 * which signals the caller to render a disabled button rather than a
	 * self-link to the current page.
	 *
	 * @param array<string, mixed> $settings Widget settings.
	 */
	private function resolve_booking_page_url( array $settings ): string {
		// v0.7.30: widget custom URL only applies when the
		// 'use_custom_booking_url' switcher is on. Default OFF so changes
		// to the global setting propagate here automatically. Adds the
		// general.booking_page_url fallback which was previously missing
		// from this widget (booking.booking_page_id was the only fallback).
		$use_custom = 'yes' === ( $settings['use_custom_booking_url'] ?? '' );
		if ( $use_custom ) {
			$widget_url = isset( $settings['booking_page_url']['url'] )
				? trim( (string) $settings['booking_page_url']['url'] )
				: '';

			if ( '' !== $widget_url ) {
				return $widget_url;
			}
		}

		$global_url = trim( (string) \GatherGrove\Booking\Admin\Settings\SettingsManager::get( 'general.booking_page_url', '' ) );
		if ( '' !== $global_url ) {
			return $global_url;
		}

		$page_id = (int) \GatherGrove\Booking\Admin\Settings\SettingsManager::get( 'booking.booking_page_id', 0 );

		if ( $page_id > 0 ) {
			$url = get_permalink( $page_id );
			if ( $url ) {
				return (string) $url;
			}
		}

		return '';
	}
}
