<?php
/**
 * Elementor widget — Services Showcase (Modal Arc PR-A2; Phase 3b Kit pass v1.1.44).
 *
 * Renders a grid / list / featured card surface of published ggrove_service posts.
 * Each card's CTA opens the appointment booking modal in place — it dispatches
 * the `gather-grove-booking:open-appointment-modal` event, which an
 * AppointmentBookingWidget in modal-host mode (rule 147) listens for and turns
 * into a GGModal-hosted booking form. No tight coupling: the two widgets talk
 * only through the event bus (spec §5), exactly like Schedule + BookingForm.
 *
 * Fallback: when no modal host is present on the page (or JS is off), each
 * card is a real `<a href>` to the service's permalink, so the click still
 * lands somewhere sensible.
 *
 * Free-tier (services-widget-spec §11): this is a display widget; the value
 *
 * Category filtering (spec §3 "By category") is deferred — ggrove_service has no
 * category taxonomy yet. Sources are All + Hand-picked.
 *
 * Phase 3b Kit pass (rule 117): CTA → ButtonControls (Primary, is_anchor) on a
 * shared `.gg-booking-btn gg-booking-btn--primary` base; image → ImageControls
 * (six/seven-control model); per-element alignment → LayoutControls; editor
 * Preview-state switcher + real-data toggle → EditorPreviewControls; Empty-State
 * style section; placeholder mirrors live (respects every toggle + length).
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\Widgets;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Core\Elementor\Kit\ButtonControls;
use GatherGrove\Core\Elementor\Kit\EditorPreviewControls;
use GatherGrove\Core\Elementor\Kit\GridControls;
use GatherGrove\Core\Elementor\Kit\ImageControls;
use GatherGrove\Core\Elementor\Kit\LayoutControls;
use GatherGrove\Booking\Services\DepositCalculator;
use GatherGrove\Booking\Utilities\CurrencyHelper;
use GatherGrove\Booking\Utilities\LabelHelper;
use GatherGrove\Booking\Utilities\ServiceDescription;
use GatherGrove\Booking\Utilities\DurationFormatter;

final class ServicesShowcaseWidget extends \Elementor\Widget_Base {

	use ButtonControls;
	use EditorPreviewControls;
	use GridControls;
	use ImageControls;
	use LayoutControls;
	use \GatherGrove\Core\Elementor\Kit\PaletteControls;

	public function get_name(): string {
		return 'gg_services_showcase';
	}

	public function get_title(): string {
		return esc_html__( 'Services Showcase', 'gather-grove-booking' );
	}

	public function get_icon(): string {
		return 'eicon-gallery-grid';
	}

	public function get_categories(): array {
		return [ 'gather-grove-booking' ];
	}

	public function get_keywords(): array {
		return [ 'services', 'appointment', 'booking', 'showcase', 'cards', 'gather grove' ];
	}

	public function get_script_depends(): array {
		return [ 'gather-grove-booking-core', 'gather-grove-services-showcase' ];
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

	// -------------------------------------------------------------------
	// Controls — outside-in (rule 117): Content (Services → Editor Preview),
	// then Style (Layout → Card → Image → Typography → Book Button → Empty).
	// -------------------------------------------------------------------

	protected function register_controls(): void {
		$this->register_content_controls();
		$this->register_editor_preview();
		$this->register_layout_style();
		$this->register_card_style();
		$this->register_image_style();
		$this->register_typography_style();
		$this->register_button_style();
		$this->register_empty_style();
	}

	private function register_content_controls(): void {
		$this->start_controls_section( 'section_content', [
			'label' => esc_html__( 'Services', 'gather-grove-booking' ),
			'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
		] );

		$this->add_control( 'display_mode', [
			'label'   => esc_html__( 'Display Mode', 'gather-grove-booking' ),
			'type'    => \Elementor\Controls_Manager::SELECT,
			'default' => 'grid',
			'options' => [
				'grid'     => esc_html__( 'Grid', 'gather-grove-booking' ),
				'list'     => esc_html__( 'List', 'gather-grove-booking' ),
				'featured' => esc_html__( 'Featured single', 'gather-grove-booking' ),
			],
		] );

		$this->add_control( 'source', [
			'label'   => esc_html__( 'Services Source', 'gather-grove-booking' ),
			'type'    => \Elementor\Controls_Manager::SELECT,
			'default' => 'all',
			'options' => [
				'all'        => esc_html__( 'All published', 'gather-grove-booking' ),
				'handpicked' => esc_html__( 'Hand-picked', 'gather-grove-booking' ),
			],
		] );

		$this->add_control( 'handpicked_ids', [
			'label'       => esc_html__( 'Pick Services', 'gather-grove-booking' ),
			'type'        => \Elementor\Controls_Manager::SELECT2,
			'multiple'    => true,
			'options'     => $this->get_service_options(),
			'label_block' => true,
			'condition'   => [ 'source' => 'handpicked' ],
			'description' => esc_html__( 'Cards render in the order you pick them.', 'gather-grove-booking' ),
		] );

		$this->add_control( 'limit', [
			'label'     => esc_html__( 'Max Services', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::NUMBER,
			'min'       => 1,
			'max'       => 50,
			'default'   => 12,
			'condition' => [ 'source' => 'all' ],
		] );

		// Card-grid columns — Auto (cards flow to fill, sized by Card Min Width)
		// or a fixed count. Reuses the legacy `columns` key so placed widgets
		// keep their saved count (Kit GridControls, rule 117). Grid display only.
		$this->gg_register_grid_controls( [
			'key'            => 'columns',
			'selector'       => '.gg-services-showcase--grid',
			'condition'      => [ 'display_mode' => 'grid' ],
			// Phones default to a single column so a fixed desktop count
			// (e.g. 3) doesn't render cramped non-collapsing columns
			// (rule 117 — Auto already collapses via min(100%,W); this
			// covers the fixed counts). Studios can override per breakpoint.
			'mobile_default' => '1',
		] );

		// List-only layout: which side the image sits on. Alternating zigzags
		// image-left / image-right down the list (editorial pattern). Drives a
		// container modifier class read in render() (a re-render, so it previews
		// live in the editor — hence Content, not a Style-tab selector that can't
		// express the :nth-child alternation). Prototype for a shared Kit control
		// that will roll out to SessionsList + Schedule list views.
		$this->add_control( 'list_image_position', [
			'label'       => esc_html__( 'Image Position', 'gather-grove-booking' ),
			'type'        => \Elementor\Controls_Manager::SELECT,
			'default'     => 'left',
			'options'     => [
				'left'  => esc_html__( 'Left', 'gather-grove-booking' ),
				'right' => esc_html__( 'Right', 'gather-grove-booking' ),
				'alt'   => esc_html__( 'Alternating', 'gather-grove-booking' ),
			],
			'condition'   => [ 'display_mode' => 'list' ],
			'description' => esc_html__( 'List layout only. Alternating zigzags image-left then image-right down the list. Collapses to image-on-top on phones.', 'gather-grove-booking' ),
		] );

		$this->add_control( 'single_service_shortcut', [
			'label'        => esc_html__( 'Single-service shortcut', 'gather-grove-booking' ),
			'type'         => \Elementor\Controls_Manager::SWITCHER,
			'default'      => 'yes',
			'description'  => esc_html__( 'When only one service is available, render a single big CTA button instead of a one-card grid.', 'gather-grove-booking' ),
		] );

		$this->add_control( 'heading_display', [
			'label'     => esc_html__( 'Card Content', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::HEADING,
			'separator' => 'before',
		] );

		$this->add_control( 'show_image', [
			'label'   => esc_html__( 'Show Image', 'gather-grove-booking' ),
			'type'    => \Elementor\Controls_Manager::SWITCHER,
			'default' => 'yes',
		] );

		$this->add_control( 'show_duration', [
			'label'   => esc_html__( 'Show Duration', 'gather-grove-booking' ),
			'type'    => \Elementor\Controls_Manager::SWITCHER,
			'default' => 'yes',
		] );

		$this->add_control( 'show_price', [
			'label'   => esc_html__( 'Show Price', 'gather-grove-booking' ),
			'type'    => \Elementor\Controls_Manager::SWITCHER,
			'default' => 'yes',
		] );

		$this->add_control( 'show_deposit', [
			'label'   => esc_html__( 'Show Deposit Hint', 'gather-grove-booking' ),
			'type'    => \Elementor\Controls_Manager::SWITCHER,
			'default' => 'yes',
		] );

		$this->add_control( 'show_description', [
			'label'   => esc_html__( 'Show Short Description', 'gather-grove-booking' ),
			'type'    => \Elementor\Controls_Manager::SWITCHER,
			'default' => 'yes',
		] );

		$this->add_control( 'description_length', [
			'label'     => esc_html__( 'Description Length (chars)', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::NUMBER,
			'min'       => 20,
			'max'       => 400,
			'default'   => 120,
			'condition' => [ 'show_description' => 'yes' ],
		] );

		$this->add_control( 'cta_label', [
			'label'       => esc_html__( 'Card CTA Label', 'gather-grove-booking' ),
			'type'        => \Elementor\Controls_Manager::TEXT,
			'default'     => '',
			'placeholder' => esc_html__( 'Book', 'gather-grove-booking' ),
			'description' => esc_html__( 'Leave blank to use "Book {service_label_singular}" from your Custom Labels.', 'gather-grove-booking' ),
		] );

		$this->add_control( 'on_click', [
			'label'       => esc_html__( 'On Click', 'gather-grove-booking' ),
			'type'        => \Elementor\Controls_Manager::SELECT,
			'default'     => 'modal',
			'options'     => [
				'modal' => esc_html__( 'Open booking popup', 'gather-grove-booking' ),
				'page'  => esc_html__( 'Go to the service page', 'gather-grove-booking' ),
			],
			'description' => esc_html__( 'Popup mode needs an Appointment Booking widget in modal-host mode on the same page; otherwise the card falls back to the service page.', 'gather-grove-booking' ),
		] );

		$this->add_control( 'empty_state', [
			'label'       => esc_html__( 'Empty State Message', 'gather-grove-booking' ),
			'type'        => \Elementor\Controls_Manager::TEXTAREA,
			'default'     => esc_html__( 'No services available right now. Please check back soon.', 'gather-grove-booking' ),
			'rows'        => 2,
		] );

		// Per-placement appearance (ADR 0001 payload 3c): Inherit the page brand,
		// the Gather Grove default, or a named palette scoped to this widget.
		$this->gg_register_palette_control(
			array(
				'description' => esc_html__(
					'Inherit the page brand, use the Gather Grove default, or apply a named palette to these cards.',
					'gather-grove-booking'
				),
			)
		);

		$this->end_controls_section();
	}

	private function register_editor_preview(): void {
		$this->start_controls_section( 'section_editor_preview', [
			'label' => esc_html__( 'Editor Preview', 'gather-grove-booking' ),
			'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
		] );

		$this->gg_register_editor_preview_controls( [
			'states'                => [
				'auto'     => esc_html__( 'Match Display Mode', 'gather-grove-booking' ),
				'grid'     => esc_html__( 'Grid', 'gather-grove-booking' ),
				'list'     => esc_html__( 'List', 'gather-grove-booking' ),
				'featured' => esc_html__( 'Featured single', 'gather-grove-booking' ),
				'single'   => esc_html__( 'Single CTA', 'gather-grove-booking' ),
				'empty'    => esc_html__( 'Empty state', 'gather-grove-booking' ),
			],
			'default_state'         => 'auto',
			'real_data_description' => esc_html__( 'Sample data shows a styleable placeholder. "Match Display Mode" (default) follows the layout you set above; pick a specific state to style the single-CTA or empty states without publishing. Real data renders your published services in the editor canvas. No effect on the live page.', 'gather-grove-booking' ),
		] );

		// Editor-only force-state preview (Kit-consistent across all widgets).
		$this->gg_register_interactive_state_control( [ 'states' => [ 'hover' ] ] );

		$this->end_controls_section();
	}

	private function register_layout_style(): void {
		$this->start_controls_section( 'section_style_layout', [
			'label' => esc_html__( 'Layout', 'gather-grove-booking' ),
			'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
		] );

		$this->add_responsive_control( 'card_gap', [
			'label'      => esc_html__( 'Card Gap', 'gather-grove-booking' ),
			'type'       => \Elementor\Controls_Manager::SLIDER,
			'size_units' => [ 'px', 'rem' ],
			'range'      => [ 'px' => [ 'min' => 0, 'max' => 80 ] ],
			'default'    => [ 'unit' => 'px', 'size' => 24 ],
			'selectors'  => [
				'{{WRAPPER}} .gg-services-showcase' => 'gap: {{SIZE}}{{UNIT}};',
			],
		] );

		// Per-element alignment (rule 117 — Layout owns ALL positioning). Each
		// element maps to the CSS mechanism that actually moves it: text rows use
		// text-align; the image wrapper uses justify-content (only meaningful once
		// the Image Size < 100%); the CTA uses align-self (it's a flex child of
		// the card body, stretched full-width by default — align-self shrinks +
		// places it).
		// Master Content Alignment cascades to every card element (rule 117 — the
		// ClientDashboard / InstructorProfile master pattern): text-align for the
		// text rows + two CSS vars the flex elements read (CTA align-self, image
		// justify-content). Per-element controls below override it. Default blank
		// (no value) → elements keep their natural defaults.
		// Then element-alignment items in render order, top → bottom (outside-in):
		// Image → Name → Meta → Description → Book Button.
		$this->gg_register_layout_controls( [
			'frame'     => true,
			'container' => [
				'key'         => 'content_alignment',
				'label'       => esc_html__( 'Content Alignment', 'gather-grove-booking' ),
				// Also targets the grid container `.gg-services-showcase` (the card's
				// ancestor + the grid element itself) so `--gg-grid-justify` lands
				// where the auto grid's justify-content reads it (container-alignment
				// model). text-align on the container inherits to card text exactly
				// as the card-scoped rule did.
				'selector'    => '{{WRAPPER}} .gg-services-showcase, {{WRAPPER}} .gg-service-card',
				'mode'        => 'text',
				'dictionary'  => [
					'left'   => 'text-align: left; --gg-grid-justify: flex-start; --gg-svc-cta-align: flex-start; --gg-svc-img-align: flex-start;',
					'center' => 'text-align: center; --gg-grid-justify: center; --gg-svc-cta-align: center; --gg-svc-img-align: center;',
					'right'  => 'text-align: right; --gg-grid-justify: flex-end; --gg-svc-cta-align: flex-end; --gg-svc-img-align: flex-end;',
				],
				'description' => esc_html__( 'Master alignment for all card content. The per-element controls below override it.', 'gather-grove-booking' ),
			],
			'items' => [
				[
					'key'       => 'image_alignment',
					'label'     => esc_html__( 'Image', 'gather-grove-booking' ),
					'selector'  => '{{WRAPPER}} .gg-service-card__media',
					'mode'      => 'justify',
					'condition' => [ 'show_image' => 'yes' ],
				],
				[
					'key'      => 'name_alignment',
					'label'    => esc_html__( 'Name', 'gather-grove-booking' ),
					'selector' => '{{WRAPPER}} .gg-service-card__name',
					'mode'     => 'text',
				],
				[
					'key'      => 'meta_alignment',
					'label'    => esc_html__( 'Meta', 'gather-grove-booking' ),
					'selector' => '{{WRAPPER}} .gg-service-card__meta',
					'mode'     => 'text',
				],
				[
					'key'       => 'desc_alignment',
					'label'     => esc_html__( 'Description', 'gather-grove-booking' ),
					'selector'  => '{{WRAPPER}} .gg-service-card__desc',
					'mode'      => 'text',
					'condition' => [ 'show_description' => 'yes' ],
				],
				[
					'key'         => 'cta_alignment',
					'label'       => esc_html__( 'Book Button', 'gather-grove-booking' ),
					'selector'    => '{{WRAPPER}} .gg-service-card__body .gg-service-card__cta',
					'mode'        => 'self',
					'description' => esc_html__( 'Position the button when Book Button Width is Auto.', 'gather-grove-booking' ),
				],
			],
			'widths' => [
				[
					'key'      => 'cta_width',
					'label'    => esc_html__( 'Book Button Width', 'gather-grove-booking' ),
					'selector' => '{{WRAPPER}} .gg-service-card__body .gg-service-card__cta',
					'default'  => '100%',
				],
			],
		] );

		$this->end_controls_section();
	}

	private function register_card_style(): void {
		$this->start_controls_section( 'section_style_card', [
			'label' => esc_html__( 'Card', 'gather-grove-booking' ),
			'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
		] );

		$this->add_control( 'card_bg', [
			'label'     => esc_html__( 'Background', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::COLOR,
			'selectors' => [ '{{WRAPPER}} .gg-service-card' => 'background-color: {{VALUE}};' ],
		] );

		$this->add_group_control( \Elementor\Group_Control_Border::get_type(), [
			'name'     => 'card_border',
			'selector' => '{{WRAPPER}} .gg-service-card',
		] );

		$this->add_responsive_control( 'card_radius', [
			'label'      => esc_html__( 'Border Radius', 'gather-grove-booking' ),
			'type'       => \Elementor\Controls_Manager::SLIDER,
			'size_units' => [ 'px', '%' ],
			'range'      => [ 'px' => [ 'min' => 0, 'max' => 40 ] ],
			'selectors'  => [ '{{WRAPPER}} .gg-service-card' => 'border-radius: {{SIZE}}{{UNIT}};' ],
		] );

		$this->add_responsive_control( 'card_padding', [
			'label'      => esc_html__( 'Body Padding', 'gather-grove-booking' ),
			'type'       => \Elementor\Controls_Manager::DIMENSIONS,
			'size_units' => [ 'px', 'rem' ],
			'selectors'  => [
				'{{WRAPPER}} .gg-service-card__body' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
			],
		] );

		$this->add_group_control( \Elementor\Group_Control_Box_Shadow::get_type(), [
			'name'     => 'card_shadow',
			'selector' => '{{WRAPPER}} .gg-service-card',
		] );

		$this->add_control( 'card_hover_lift', [
			'label'       => esc_html__( 'Hover Lift (px)', 'gather-grove-booking' ),
			'type'        => \Elementor\Controls_Manager::SLIDER,
			'range'       => [ 'px' => [ 'min' => 0, 'max' => 16 ] ],
			'default'     => [ 'unit' => 'px', 'size' => 4 ],
			'selectors'   => [
				'{{WRAPPER}} .gg-service-card:hover' => 'transform: translateY(-{{SIZE}}px);',
			],
		] );

		$this->end_controls_section();
	}

	private function register_image_style(): void {
		$this->start_controls_section( 'section_style_image', [
			'label'     => esc_html__( 'Image', 'gather-grove-booking' ),
			'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
			'condition' => [ 'show_image' => 'yes' ],
		] );

		// Canonical six/seven-control image model (rule 117). Alignment is NOT
		// here — it lives in Layout (image item above). The selector pairs the
		// live <img> with the editor/no-thumb placeholder <div> so both preview
		// the Aspect / Size / Radius / Shadow controls; the wrapper carries the
		// optional Image Padding.
		$this->gg_register_image_controls( [
			'prefix'           => 'service_image',
			'selector'         => '{{WRAPPER}} img.gg-service-card__img, {{WRAPPER}} .gg-service-card__img--placeholder',
			'wrapper_selector' => '{{WRAPPER}} .gg-service-card__media',
			'default_aspect'   => '16/9',
			'default_size'     => 100,
		] );

		$this->end_controls_section();
	}

	private function register_typography_style(): void {
		$this->start_controls_section( 'section_style_type', [
			'label' => esc_html__( 'Typography', 'gather-grove-booking' ),
			'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
		] );

		$this->add_control( 'heading_type_name', [
			'label' => esc_html__( 'Name', 'gather-grove-booking' ),
			'type'  => \Elementor\Controls_Manager::HEADING,
		] );

		$this->add_control( 'name_color', [
			'label'     => esc_html__( 'Color', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::COLOR,
			'selectors' => [ '{{WRAPPER}} .gg-service-card__name' => 'color: {{VALUE}};' ],
		] );

		$this->add_group_control( \Elementor\Group_Control_Typography::get_type(), [
			'name'     => 'name_typography',
			'selector' => '{{WRAPPER}} .gg-service-card__name',
		] );

		$this->add_control( 'heading_type_meta', [
			'label'     => esc_html__( 'Meta', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::HEADING,
			'separator' => 'before',
		] );

		$this->add_control( 'meta_color', [
			'label'     => esc_html__( 'Color', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::COLOR,
			'selectors' => [ '{{WRAPPER}} .gg-service-card__meta' => 'color: {{VALUE}};' ],
		] );

		$this->add_group_control( \Elementor\Group_Control_Typography::get_type(), [
			'name'     => 'meta_typography',
			'selector' => '{{WRAPPER}} .gg-service-card__meta',
		] );

		$this->add_control( 'heading_type_desc', [
			'label'     => esc_html__( 'Description', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::HEADING,
			'separator' => 'before',
		] );

		$this->add_control( 'desc_color', [
			'label'     => esc_html__( 'Color', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::COLOR,
			'selectors' => [ '{{WRAPPER}} .gg-service-card__desc' => 'color: {{VALUE}};' ],
		] );

		$this->add_group_control( \Elementor\Group_Control_Typography::get_type(), [
			'name'     => 'desc_typography',
			'selector' => '{{WRAPPER}} .gg-service-card__desc',
		] );

		$this->end_controls_section();
	}

	private function register_button_style(): void {
		$this->start_controls_section( 'section_style_button', [
			'label' => esc_html__( 'Book Button', 'gather-grove-booking' ),
			'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
		] );

		// Primary CTA (rule 117 button class). The CTA is an `<a>`, so is_anchor
		// applies the theme link-colour text defense. The markup carries
		// `.gg-booking-btn gg-booking-btn--primary` for the shared flex-centred
		// base + brand fill that beats the editor atomic baseline; this control
		// targets `.gg-service-card__cta` ({{WRAPPER}}-scoped → 0,2,0) so studio
		// overrides win. NOTE: migration from the pre-Kit hand-rolled tabs
		// retired `cta_color` / `cta_bg` / `cta_color_hover` / `cta_bg_hover` /
		// `cta_radius` (value loss — documented). `cta_typography` is preserved.
		$this->gg_register_button_controls( [
			'prefix'    => 'cta',
			'selector'  => '{{WRAPPER}} .gg-service-card__cta',
			'primary'   => true,
			'is_anchor' => true,
		] );

		$this->end_controls_section();
	}

	private function register_empty_style(): void {
		$this->start_controls_section( 'section_style_empty', [
			'label' => esc_html__( 'Empty State', 'gather-grove-booking' ),
			'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
		] );

		$this->add_control( 'empty_color', [
			'label'     => esc_html__( 'Text Color', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::COLOR,
			'selectors' => [ '{{WRAPPER}} .gg-services-showcase__empty' => 'color: {{VALUE}};' ],
		] );

		$this->add_group_control( \Elementor\Group_Control_Typography::get_type(), [
			'name'     => 'empty_typography',
			'selector' => '{{WRAPPER}} .gg-services-showcase__empty',
		] );

		$this->add_control( 'empty_bg', [
			'label'     => esc_html__( 'Background', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::COLOR,
			'selectors' => [ '{{WRAPPER}} .gg-services-showcase__empty' => 'background-color: {{VALUE}};' ],
		] );

		$this->add_group_control( \Elementor\Group_Control_Border::get_type(), [
			'name'     => 'empty_border',
			'selector' => '{{WRAPPER}} .gg-services-showcase__empty',
		] );

		$this->add_responsive_control( 'empty_padding', [
			'label'      => esc_html__( 'Padding', 'gather-grove-booking' ),
			'type'       => \Elementor\Controls_Manager::DIMENSIONS,
			'size_units' => [ 'px', 'rem' ],
			'selectors'  => [
				'{{WRAPPER}} .gg-services-showcase__empty' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
			],
		] );

		$this->end_controls_section();
	}

	private function get_service_options(): array {
		$opts = [];
		$svcs = get_posts( [
			'post_type'      => 'ggrove_service',
			'post_status'    => 'publish',
			'posts_per_page' => 200,
			'orderby'        => 'title',
			'order'          => 'ASC',
		] );
		foreach ( $svcs as $s ) {
			$opts[ (string) $s->ID ] = $s->post_title;
		}
		return $opts;
	}

	// -------------------------------------------------------------------
	// Render
	// -------------------------------------------------------------------

	protected function render(): void {
		$settings = $this->get_settings_for_display();

		// Editor: sample placeholder unless the studio opted into Real data.
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() && ! $this->gg_preview_real_data( $settings ) ) {
			$this->render_editor_placeholder( $settings );
			return;
		}

		$services = $this->query_services( $settings );

		// Real-data editor preview with nothing to show → fall back to the
		// styleable sample placeholder (rule 117: always degrade gracefully).
		if ( empty( $services ) && \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			$this->render_editor_placeholder( $settings );
			return;
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
		echo wp_kses( $this->gg_widget_wrapper_open(
			$settings,
			array(
				'base'         => 'gg-booking-widget-inner gg-services-showcase-widget',
				'extra'        => $this->gg_interactive_state_class(),
				'marker'       => 'gg-booking--gg',
			)
		), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );

		if ( empty( $services ) ) {
			echo '<div class="gg-services-showcase__empty">' . esc_html( (string) ( $settings['empty_state'] ?? '' ) ) . '</div>';
			echo '</div>';
			return;
		}

		$on_click = (string) ( $settings['on_click'] ?? 'modal' );

		// Single-service shortcut (spec §9): one big CTA, no grid.
		if ( 'yes' === ( $settings['single_service_shortcut'] ?? 'yes' ) && 1 === count( $services ) ) {
			$this->render_single_cta( (int) $services[0], $settings, $on_click );
			echo '</div>';
			return;
		}

		$mode = (string) ( $settings['display_mode'] ?? 'grid' );
		if ( 'featured' === $mode ) {
			$services = array_slice( $services, 0, 1 );
		}

		printf( '<div class="%s">', esc_attr( $this->showcase_classes( $mode, $settings ) ) );
		foreach ( $services as $sid ) {
			$this->render_card( (int) $sid, $settings, $on_click );
		}
		echo '</div>';

		echo '</div>';
	}

	/**
	 * Build the showcase container classes, including the List-mode image-side
	 * modifier (`--img-right` / `--img-alt`). Shared by the live render + the
	 * editor placeholder so both reflect the Image Position setting.
	 */
	private function showcase_classes( string $mode, array $settings ): string {
		$classes = 'gg-services-showcase gg-services-showcase--' . $mode;
		if ( 'list' === $mode ) {
			$pos = (string) ( $settings['list_image_position'] ?? 'left' );
			if ( 'right' === $pos ) {
				$classes .= ' gg-services-showcase--img-right';
			} elseif ( 'alt' === $pos ) {
				$classes .= ' gg-services-showcase--img-alt';
			}
		}
		return $classes;
	}

	/**
	 * @return int[] Ordered service IDs.
	 */
	private function query_services( array $settings ): array {
		$source = (string) ( $settings['source'] ?? 'all' );

		if ( 'handpicked' === $source ) {
			$ids = array_map( 'absint', (array) ( $settings['handpicked_ids'] ?? [] ) );
			$ids = array_values( array_filter( $ids ) );
			// Keep only published ggrove_service posts, preserving the picked order.
			return array_values( array_filter( $ids, static function ( $id ) {
				return 'ggrove_service' === get_post_type( $id ) && 'publish' === get_post_status( $id );
			} ) );
		}

		$limit = max( 1, min( 50, (int) ( $settings['limit'] ?? 12 ) ) );
		return get_posts( [
			'post_type'      => 'ggrove_service',
			'post_status'    => 'publish',
			'posts_per_page' => $limit,
			'orderby'        => 'title',
			'order'          => 'ASC',
			'fields'         => 'ids',
		] );
	}

	private function render_card( int $service_id, array $settings, string $on_click ): void {
		$service = get_post( $service_id );
		if ( ! $service ) {
			return;
		}

		$currency  = (string) SettingsManager::get( 'general.currency', 'USD' );
		$price     = (float) get_post_meta( $service_id, 'gg_service_price', true );
		$duration  = (int) get_post_meta( $service_id, 'gg_service_duration_min', true );
		$slug      = (string) $service->post_name;
		$permalink = (string) get_permalink( $service_id );

		echo '<article class="gg-service-card">';

		// Image — wrapper is always `.gg-service-card__media`; the live <img> and
		// the no-thumb placeholder share the `__img` styling target so the Image
		// controls preview both.
		if ( 'yes' === ( $settings['show_image'] ?? 'yes' ) ) {
			echo '<div class="gg-service-card__media">';
			$thumb = get_the_post_thumbnail_url( $service_id, 'medium_large' );
			if ( $thumb ) {
				printf(
					'<img class="gg-service-card__img" src="%s" alt="%s" loading="lazy">',
					esc_url( $thumb ),
					esc_attr( $service->post_title )
				);
			} else {
				echo '<div class="gg-service-card__img gg-service-card__img--placeholder"></div>';
			}
			echo '</div>';
		}

		echo '<div class="gg-service-card__body">';

		printf( '<h3 class="gg-service-card__name">%s</h3>', esc_html( $service->post_title ) );

		// Meta line: duration · price · deposit.
		$meta = [];
		if ( 'yes' === ( $settings['show_duration'] ?? 'yes' ) && $duration > 0 ) {
			$meta[] = DurationFormatter::format( $duration );
		}
		if ( 'yes' === ( $settings['show_price'] ?? 'yes' ) ) {
			$meta[] = $price > 0 ? CurrencyHelper::format( $price, $currency ) : esc_html__( 'Free', 'gather-grove-booking' );
		}
		if ( 'yes' === ( $settings['show_deposit'] ?? 'yes' ) && $price > 0 ) {
			$deposit = DepositCalculator::for_service( $service_id, $price );
			if ( $deposit['has_deposit'] ) {
				$meta[] = sprintf(
					/* translators: %s: deposit amount */
					esc_html__( 'Deposit %s', 'gather-grove-booking' ),
					CurrencyHelper::format( $deposit['deposit_amount'], $currency )
				);
			}
		}
		if ( ! empty( $meta ) ) {
			echo '<div class="gg-service-card__meta">' . esc_html( implode( ' · ', $meta ) ) . '</div>';
		}

		// Short description.
		if ( 'yes' === ( $settings['show_description'] ?? 'yes' ) ) {
			$len  = max( 20, (int) ( $settings['description_length'] ?? 120 ) );
			// Meta-first with post_content fallback — the admin Description
			// field is the authoring surface (ServiceDescription resolver).
			$desc = wp_strip_all_tags( ServiceDescription::resolve( $service_id, $service ) );
			if ( '' !== $desc ) {
				printf(
					'<p class="gg-service-card__desc">%s</p>',
					esc_html( $this->truncate( $desc, $len ) )
				);
			}
		}

		// CTA — always a real link to the service page (the no-JS / no-host
		// fallback). In modal mode the data-* attributes are the JS hook;
		// gg-services-showcase.js intercepts and opens the popup when a host is
		// present. Carries the shared `.gg-booking-btn` base classes (rule 117).
		echo '<a class="gg-booking-btn gg-booking-btn--primary gg-service-card__cta" href="' . esc_url( $permalink ) . '"'
			. ( 'modal' === $on_click
				? ' data-gg-service-slug="' . esc_attr( $slug ) . '" data-gg-service-id="' . (int) $service_id . '"'
				: ''
			) . '>' . esc_html( $this->cta_label( $service_id, $settings ) ) . '</a>';

		echo '</div>'; // .gg-service-card__body
		echo '</article>';
	}

	private function render_single_cta( int $service_id, array $settings, string $on_click ): void {
		$service = get_post( $service_id );
		if ( ! $service ) {
			return;
		}
		$slug      = (string) $service->post_name;
		$permalink = (string) get_permalink( $service_id );

		echo '<div class="gg-services-showcase gg-services-showcase--single">';
		echo '<a class="gg-booking-btn gg-booking-btn--primary gg-service-card__cta gg-service-card__cta--single" href="' . esc_url( $permalink ) . '"'
			. ( 'modal' === $on_click
				? ' data-gg-service-slug="' . esc_attr( $slug ) . '" data-gg-service-id="' . (int) $service_id . '"'
				: ''
			) . '>' . esc_html( $this->cta_label( $service_id, $settings ) ) . '</a>';
		echo '</div>';
	}

	/**
	 * Resolve the CTA label: studio override → "Book {service_label_singular}".
	 */
	private function cta_label( int $service_id, array $settings ): string {
		$label = trim( (string) ( $settings['cta_label'] ?? '' ) );
		if ( '' !== $label ) {
			return $label;
		}
		return sprintf(
			/* translators: %s: service label e.g. "Appointment" */
			esc_html__( 'Book %s', 'gather-grove-booking' ),
			LabelHelper::service_singular_for( $service_id )
		);
	}

	private function truncate( string $text, int $len ): string {
		$text = trim( $text );
		if ( mb_strlen( $text ) <= $len ) {
			return $text;
		}
		return rtrim( mb_substr( $text, 0, $len ) ) . '…';
	}

	// -------------------------------------------------------------------
	// Editor preview (rule 9 / 117) — mirrors the live render exactly: same
	// class names, respects every toggle, and a Preview-state switcher for the
	// Single-CTA + Empty states the studio can't otherwise see in the canvas.
	// -------------------------------------------------------------------

	private function render_editor_placeholder( array $settings ): void {
		$state = $this->gg_preview_state( $settings );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
		echo wp_kses( $this->gg_widget_wrapper_open(
			$settings,
			array(
				'base'         => 'gg-booking-widget-inner gg-services-showcase-widget',
				'extra'        => $this->gg_interactive_state_class(),
				'marker'       => 'gg-booking--gg',
			)
		), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );

		if ( 'empty' === $state ) {
			echo '<div class="gg-services-showcase__empty">' . esc_html( (string) ( $settings['empty_state'] ?? '' ) ) . '</div>';
			echo '</div>';
			return;
		}

		$cta_label = trim( (string) ( $settings['cta_label'] ?? '' ) );
		if ( '' === $cta_label ) {
			$cta_label = esc_html__( 'Book', 'gather-grove-booking' );
		}

		if ( 'single' === $state ) {
			echo '<div class="gg-services-showcase gg-services-showcase--single">';
			printf(
				'<span class="gg-booking-btn gg-booking-btn--primary gg-service-card__cta gg-service-card__cta--single">%s</span>',
				esc_html( $cta_label )
			);
			echo '</div></div>';
			return;
		}

		// grid / list / featured — sample cards in the chosen layout. The default
		// 'auto' state follows the live Display Mode so the canvas tracks the
		// studio's setting naturally; an explicit grid/list/featured state pins
		// the sample layout for focused styling. Display Mode also rules the live
		// render + the Real-data editor preview.
		$mode = ( 'auto' === $state )
			? (string) ( $settings['display_mode'] ?? 'grid' )
			: ( in_array( $state, [ 'grid', 'list', 'featured' ], true ) ? $state : 'grid' );
		printf( '<div class="%s">', esc_attr( $this->showcase_classes( $mode, $settings ) ) );

		$samples = [
			[ 'name' => 'Reiki Session',  'duration' => DurationFormatter::format( 60 ), 'price' => '$90',  'deposit' => 'Deposit $45', 'desc' => 'A restorative energy-balancing session in a calm, private room with a certified practitioner who tailors each visit to you.' ],
			[ 'name' => 'Private Lesson', 'duration' => DurationFormatter::format( 45 ), 'price' => '$70',  'deposit' => '',            'desc' => 'One-on-one coaching tailored to your goals and pace, building real skills step by step.' ],
			[ 'name' => 'Discovery Call', 'duration' => DurationFormatter::format( 20 ), 'price' => 'Free', 'deposit' => '',            'desc' => 'A quick intro chat to see if we are a good fit before you book anything.' ],
		];
		$count = ( 'featured' === $mode ) ? 1 : 3;
		for ( $i = 0; $i < $count; $i++ ) {
			$this->render_placeholder_card( $samples[ $i ], $settings, $cta_label );
		}

		echo '</div></div>';
	}

	/**
	 * One sample card for the editor placeholder, respecting the content toggles
	 * + Description Length exactly as the live render does.
	 *
	 * @param array{name:string,duration:string,price:string,deposit:string,desc:string} $s
	 */
	private function render_placeholder_card( array $s, array $settings, string $cta_label ): void {
		echo '<article class="gg-service-card">';

		if ( 'yes' === ( $settings['show_image'] ?? 'yes' ) ) {
			echo '<div class="gg-service-card__media"><div class="gg-service-card__img gg-service-card__img--placeholder"></div></div>';
		}

		echo '<div class="gg-service-card__body">';
		printf( '<h3 class="gg-service-card__name">%s</h3>', esc_html( $s['name'] ) );

		$meta = [];
		if ( 'yes' === ( $settings['show_duration'] ?? 'yes' ) && '' !== $s['duration'] ) {
			$meta[] = $s['duration'];
		}
		if ( 'yes' === ( $settings['show_price'] ?? 'yes' ) && '' !== $s['price'] ) {
			$meta[] = $s['price'];
		}
		if ( 'yes' === ( $settings['show_deposit'] ?? 'yes' ) && '' !== $s['deposit'] ) {
			$meta[] = $s['deposit'];
		}
		if ( ! empty( $meta ) ) {
			printf( '<div class="gg-service-card__meta">%s</div>', esc_html( implode( ' · ', $meta ) ) );
		}

		if ( 'yes' === ( $settings['show_description'] ?? 'yes' ) && '' !== $s['desc'] ) {
			$len = max( 20, (int) ( $settings['description_length'] ?? 120 ) );
			printf( '<p class="gg-service-card__desc">%s</p>', esc_html( $this->truncate( $s['desc'], $len ) ) );
		}

		printf(
			'<span class="gg-booking-btn gg-booking-btn--primary gg-service-card__cta">%s</span>',
			esc_html( $cta_label )
		);

		echo '</div></article>';
	}
}
