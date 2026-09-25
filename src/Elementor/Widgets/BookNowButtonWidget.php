<?php
/**
 * Elementor widget — standalone Book Now button for a specific class.
 *
 * Resolves the class's next upcoming session at render time and deep-links
 * to the configured Booking page with ?session_id=N, so BookingFormWidget
 * pre-selects the session. When no upcoming session exists the button
 * renders disabled.
 *
 * Markup and settings resolution live in Render\BookNowButtonRenderer (core
 * ADR 0015); this class owns the controls, the wrapper, and the
 * Elementor-only concerns.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\Widgets;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Elementor\Render\BookNowButtonRenderer;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\WidgetKses;

final class BookNowButtonWidget extends \Elementor\Widget_Base {

	use \GatherGrove\Core\Elementor\Kit\ButtonControls;
	use \GatherGrove\Core\Elementor\Kit\EditorPreviewControls;
	use \GatherGrove\Core\Elementor\Kit\PaletteControls;
	use \GatherGrove\Booking\Elementor\Kit\BookButtonBehavior;

	// ---------------------------------------------------------------------------
	// Widget identity
	// ---------------------------------------------------------------------------

	public function get_name(): string {
		return 'gg_book_now_button';
	}

	public function get_title(): string {
		return esc_html__( 'Book Now Button', 'gather-grove-booking' );
	}

	public function get_icon(): string {
		return 'eicon-button';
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
		return [ 'book', 'booking', 'class', 'button', 'cta', 'gather grove' ];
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

		$class_options = $this->get_class_options();

		$this->add_control(
			'class_id',
			[
				'label'       => esc_html__( 'Select Class', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::SELECT,
				'options'     => $class_options,
				'default'     => (string) ( array_key_first( $class_options ) ?? '0' ),
				'description' => esc_html__( 'Links to the next upcoming session for this class. Ignored when a specific session is picked below.', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'session_id',
			[
				'label'       => esc_html__( 'Specific Session (optional)', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::SELECT,
				'options'     => $this->get_session_options(),
				'default'     => '0',
				'description' => esc_html__( 'Pin the button to a single upcoming session. Overrides the class above. Shows up to 200 upcoming sessions.', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'button_text',
			[
				'label'       => esc_html__( 'Button Text', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::TEXT,
				'default'     => esc_html__( 'Book Now', 'gather-grove-booking' ),
				'placeholder' => esc_html__( 'Book Now', 'gather-grove-booking' ),
				'label_block' => true,
			]
		);

		$this->add_control(
			'unavailable_text',
			[
				'label'       => esc_html__( 'No Session Text', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::TEXT,
				'default'     => esc_html__( 'No Upcoming Sessions', 'gather-grove-booking' ),
				'description' => esc_html__( 'Shown on a disabled button when the class has no future scheduled sessions.', 'gather-grove-booking' ),
				'label_block' => true,
			]
		);

		$this->add_control(
			'link_target',
			[
				'label'   => esc_html__( 'Link Target', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::SELECT,
				'default' => '_self',
				'options' => [
					'_self'  => esc_html__( 'Same Window', 'gather-grove-booking' ),
					'_blank' => esc_html__( 'New Tab', 'gather-grove-booking' ),
				],
			]
		);

		$this->add_control(
			'show_class_name',
			[
				'label'        => esc_html__( 'Show Class Name', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'label_on'     => esc_html__( 'Yes', 'gather-grove-booking' ),
				'label_off'    => esc_html__( 'No', 'gather-grove-booking' ),
				'return_value' => 'yes',
				'default'      => 'no',
			]
		);

		$this->add_control(
			'class_name_position',
			[
				'label'     => esc_html__( 'Class Name Position', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::SELECT,
				'default'   => 'above',
				'options'   => [
					'above'  => esc_html__( 'Above Button', 'gather-grove-booking' ),
					'below'  => esc_html__( 'Below Button', 'gather-grove-booking' ),
					'inside' => esc_html__( 'Inside Button', 'gather-grove-booking' ),
				],
				'condition' => [
					'show_class_name' => 'yes',
				],
			]
		);

		// Per-placement appearance (ADR 0001 payload 3c): Inherit the page brand,
		// the Gather Grove default, or a named palette scoped to this button. The
		// shared core Kit trait registers the control; render() emits the wrapper
		// marker + palette vars.
		$this->gg_register_palette_control(
			array(
				'description' => esc_html__(
					'Inherit the page brand, use the Gather Grove default, or apply a named palette to this button.',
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

		$this->gg_register_book_button_behavior();

		// Use Global / Override toggle (v0.7.30). Default reads from
		// GG → Settings → General → Booking Page URL. Studios who need a
		// per-widget URL toggle Override to expose the custom URL field.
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
		// Lets the studio preview (and style) the disabled "no upcoming sessions"
		// state without having to wire up a class that has none. No front-end
		// effect. `with_real_data=false` — when a class IS picked the editor
		// already renders that class's real button (see render()), so a
		// Sample/Real toggle would be redundant; this only governs the
		// no-class-picked sample.
		$this->start_controls_section(
			'section_editor_preview',
			[
				'label' => esc_html__( 'Editor Preview', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
			]
		);

		$this->gg_register_editor_preview_controls(
			[
				'with_real_data' => false,
				'states'         => [
					'available' => esc_html__( 'Available (active button)', 'gather-grove-booking' ),
					'disabled'  => esc_html__( 'No upcoming sessions (disabled)', 'gather-grove-booking' ),
				],
				'default_state'  => 'available',
			]
		);

		$this->add_control(
			'editor_preview_note',
			[
				'type'            => \Elementor\Controls_Manager::RAW_HTML,
				'raw'             => esc_html__( 'Previews only when no class is selected above. Once you pick a class, the editor shows its real button.', 'gather-grove-booking' ),
				'content_classes' => 'elementor-descriptor',
			]
		);

		// Editor-only force-state preview (Kit-consistent across all widgets).
		$this->gg_register_interactive_state_control( [ 'states' => [ 'hover' ] ] );

		$this->end_controls_section();
	}

	private function register_style_controls(): void {
		// Outside-in (rule 117): Layout → Button → Class Name → Disabled (edge).

		// --- Layout (alignment + width) ------------------------------------------
		$this->start_controls_section(
			'section_layout',
			[
				'label' => esc_html__( 'Layout', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		$this->add_responsive_control(
			'content_alignment',
			[
				'label'                => esc_html__( 'Alignment', 'gather-grove-booking' ),
				'type'                 => \Elementor\Controls_Manager::CHOOSE,
				'options'              => [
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
				'selectors_dictionary' => [
					'left'   => 'text-align: left;',
					'center' => 'text-align: center;',
					'right'  => 'text-align: right;',
				],
				'default'              => 'center',
				'selectors'            => [
					'{{WRAPPER}}' => '{{VALUE}}',
				],
				'toggle'               => true,
			]
		);

		$this->add_responsive_control(
			'button_full_width',
			[
				'label'        => esc_html__( 'Full Width', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'label_on'     => esc_html__( 'Yes', 'gather-grove-booking' ),
				'label_off'    => esc_html__( 'No', 'gather-grove-booking' ),
				'return_value' => 'yes',
				'default'      => 'no',
				'selectors'    => [
					'{{WRAPPER}} .gg-booking-book-now-button' => 'display: block; width: 100%;',
				],
			]
		);

		$this->end_controls_section();

		// --- Button --------------------------------------------------------------
		// Composes the canonical Kit Primary-CTA builder (rule 117): typography +
		// border-radius + padding + Normal/Hover state tabs (text / background /
		// Border group / box-shadow + hover transition). `is_anchor` defends the
		// <a> text colour against a theme's global link colour. The bespoke
		// Lift-on-Hover add-on (translateY) follows the builder — it has no Kit
		// equivalent. The button markup also carries `.gg-booking-btn
		// gg-booking-btn--primary` so it inherits the shared flex-centred base
		// and the double-class brand-colour rule that wins over the Elementor
		// editor canvas's atomic <a> baseline (rule 117 invariant).
		$this->start_controls_section(
			'section_button_style',
			[
				'label' => esc_html__( 'Button', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		$this->gg_register_button_controls(
			[
				'prefix'          => 'button',
				'selector'        => '{{WRAPPER}} .gg-booking-book-now-button',
				'primary'         => true,
				'is_anchor'       => true,
				'with_border'     => true,
				'with_typography' => true,
				'with_dimensions' => true,
			]
		);

		$this->add_responsive_control(
			'button_hover_lift',
			[
				'label'       => esc_html__( 'Lift on Hover', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::SLIDER,
				'size_units'  => [ 'px' ],
				'range'       => [
					'px' => [ 'min' => 0, 'max' => 20 ],
				],
				'selectors'   => [
					'{{WRAPPER}} .gg-booking-book-now-button:hover, {{WRAPPER}} .gg-booking-book-now-button:focus' => 'transform: translateY(-{{SIZE}}{{UNIT}});',
				],
				'description' => esc_html__( 'Vertical lift on hover (translateY). Pairs nicely with a Hover Box Shadow.', 'gather-grove-booking' ),
				'separator'   => 'before',
			]
		);

		$this->end_controls_section();

		// --- Class Name ----------------------------------------------------------
		// Consolidated home for the optional class-name label's skin (its
		// typography / colour / spacing were scattered across three sections
		// pre-1.1.33). Whole section gated on the Show Class Name toggle.
		$this->start_controls_section(
			'section_style_class_name',
			[
				'label'     => esc_html__( 'Class Name', 'gather-grove-booking' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => [
					'show_class_name' => 'yes',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'class_name_typography',
				'label'    => esc_html__( 'Typography', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-book-now__class-name',
			]
		);

		$this->add_control(
			'class_name_color',
			[
				'label'     => esc_html__( 'Colour', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-book-now__class-name' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_responsive_control(
			'class_name_spacing',
			[
				'label'      => esc_html__( 'Spacing', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => [ 'px', 'em' ],
				'range'      => [
					'px' => [
						'min' => 0,
						'max' => 60,
					],
					'em' => [
						'min' => 0,
						'max' => 5,
					],
				],
				'default'    => [
					'unit' => 'px',
					'size' => 12,
				],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-book-now__class-name--above' => 'margin-bottom: {{SIZE}}{{UNIT}};',
					'{{WRAPPER}} .gg-booking-book-now__class-name--below' => 'margin-top: {{SIZE}}{{UNIT}};',
				],
			]
		);

		$this->end_controls_section();

		// --- Disabled State (edge state — last per outside-in) -------------------
		// Rendered when the resolved class has no upcoming sessions — the button
		// becomes a `<button disabled>` with the studio's "No Session Text".
		// Selector targets .gg-booking-book-now-button--disabled, which the editor
		// "No upcoming sessions" preview state also carries so all four colours /
		// shadow / opacity tweaks preview live.
		$this->start_controls_section(
			'section_disabled_state',
			[
				'label' => esc_html__( 'Disabled State', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		$this->add_control(
			'disabled_text_color',
			[
				'label'     => esc_html__( 'Text Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-book-now-button--disabled, {{WRAPPER}} .gg-booking-book-now-button--disabled:hover, {{WRAPPER}} .gg-booking-book-now-button--disabled:focus' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'disabled_background',
			[
				'label'     => esc_html__( 'Background', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-book-now-button--disabled, {{WRAPPER}} .gg-booking-book-now-button--disabled:hover, {{WRAPPER}} .gg-booking-book-now-button--disabled:focus' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'disabled_border_color',
			[
				'label'     => esc_html__( 'Border Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-book-now-button--disabled, {{WRAPPER}} .gg-booking-book-now-button--disabled:hover, {{WRAPPER}} .gg-booking-book-now-button--disabled:focus' => 'border-color: {{VALUE}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Box_Shadow::get_type(),
			[
				'name'     => 'disabled_box_shadow',
				'label'    => esc_html__( 'Box Shadow', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-book-now-button--disabled',
			]
		);

		$this->add_control(
			'disabled_opacity',
			[
				'label'      => esc_html__( 'Opacity', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => [ '%' ],
				'range'      => [
					'%' => [ 'min' => 30, 'max' => 100, 'step' => 5 ],
				],
				'default'    => [ 'unit' => '%', 'size' => 60 ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-book-now-button--disabled' => 'opacity: calc({{SIZE}} / 100);',
				],
			]
		);

		$this->end_controls_section();
	}

	// ---------------------------------------------------------------------------
	// Data helpers
	// ---------------------------------------------------------------------------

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

	/**
	 * Upcoming-session options for the session_id dropdown.
	 * Labels are "<class title> — <short date/time>". Capped at 200.
	 */
	private function get_session_options(): array {
		global $wpdb;

		$options = [ '0' => esc_html__( '— Use next upcoming session —', 'gather-grove-booking' ) ];

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT s.id, s.start_datetime, p.post_title
					FROM %i s
					INNER JOIN {$wpdb->posts} p ON s.class_id = p.ID
					WHERE s.status = %s
					AND s.start_datetime > %s
					AND p.post_status = %s
					AND p.post_type = %s
					ORDER BY s.start_datetime ASC
					LIMIT 200",
				DbTables::sessions(),
				'scheduled',
				current_time( 'mysql', true ),
				'publish',
				'ggrove_class'
			)
		);

		if ( ! is_array( $rows ) ) {
			return $options;
		}

		foreach ( $rows as $row ) {
			$when  = BookNowButtonRenderer::format_session_datetime_short( (string) $row->start_datetime );
			$label = '' === $when
				? (string) $row->post_title
				: sprintf( '%s — %s', $row->post_title, $when );

			$options[ (string) $row->id ] = $label;
		}

		return $options;
	}

	// ---------------------------------------------------------------------------
	// Render
	// ---------------------------------------------------------------------------

	protected function render(): void {
		$settings = $this->get_settings_for_display();
		$is_edit  = \Elementor\Plugin::$instance->editor->is_edit_mode();

		// Load the booking runtime when the button opens the in-page popup.
		if ( ! $is_edit ) {
			$this->gg_maybe_enqueue_booking_modal( $settings );
		}

		// Per-placement palette (3c) via the core wrapper-opener seam (payload 3c
		// follow-on d): one builder bakes the gg-booking--gg marker + scoped
		// `--gg-color-*` vars into the outer div. Inherit emits neither, so the
		// page/Kit cascade stands. The seam returns a fully escaped open tag.
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
		echo wp_kses( $this->gg_widget_wrapper_open(
			$settings,
			array(
				'base'         => 'gg-booking-widget-inner gg-booking-book-now-wrapper',
				'extra'        => $this->gg_interactive_state_class(),
				'marker'       => 'gg-booking--gg',
			)
		), WidgetKses::allowed() );

		// Nothing bookable picked — the editor shows a realistic sample button
		// so styling is live (its Preview state decides active vs disabled);
		// the front end stays silent.
		$view = BookNowButtonRenderer::live_view( $settings );
		if ( null === $view && $is_edit ) {
			$view = BookNowButtonRenderer::sample_view( $settings, $this->gg_preview_state( $settings ) );
		}

		if ( null !== $view ) {
			$modal_attr = $view['sample'] ? '' : $this->gg_book_button_modal_attr( $settings );
			echo wp_kses( BookNowButtonRenderer::markup( $view, $modal_attr ), WidgetKses::allowed() );
		}

		echo '</div>'; // .gg-booking-widget-inner
	}
}
