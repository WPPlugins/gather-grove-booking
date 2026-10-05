<?php
/**
 * Elementor widget — instructor profile.
 *
 * Displays a single instructor's photo, bio, specialties, and a list of
 * upcoming classes they are leading. Used for team pages, instructor
 * spotlights, and about sections.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\Widgets;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\LabelHelper;
use GatherGrove\Core\Elementor\Kit\ButtonControls;
use GatherGrove\Core\Elementor\Kit\LayoutControls;
use GatherGrove\Core\Elementor\Kit\EditorPreviewControls;

final class InstructorProfileWidget extends \Elementor\Widget_Base {

	use ButtonControls;
	use LayoutControls;
	use EditorPreviewControls;
	use \GatherGrove\Core\Elementor\Kit\PaletteControls;

	// ---------------------------------------------------------------------------
	// Widget identity
	// ---------------------------------------------------------------------------

	public function get_name(): string {
		return 'gg_instructor_profile';
	}

	public function get_title(): string {
		return esc_html__( 'Instructor Profile', 'gather-grove-booking' );
	}

	public function get_icon(): string {
		return 'eicon-person';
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
		return [ ...self::player_handles(), 'gather-grove-booking-core' ];
	}

	/** @return string[] */
	public function get_style_depends(): array {
		return [ ...self::player_handles(), 'gather-grove-booking' ];
	}

	/**
	 * The core media player (0.74.0) for a self-hosted intro video: declared
	 * so Elementor's editor preview has it too, not only the published page.
	 *
	 * @return string[]
	 */
	private static function player_handles(): array {
		if ( ! class_exists( \GatherGrove\Core\Player\Assets::class ) ) {
			return [];
		}
		\GatherGrove\Core\Player\Assets::register();
		return [ \GatherGrove\Core\Player\Assets::HANDLE ];
	}

	public function get_keywords(): array {
		return [ 'instructor', 'teacher', 'profile', 'gather grove' ];
	}

	// ---------------------------------------------------------------------------
	// Controls
	// ---------------------------------------------------------------------------

	protected function register_controls(): void {
		$this->register_content_controls();
		$this->register_style_controls();
	}

	private function register_content_controls(): void {
		// --- Instructor Selection ------------------------------------------------
		$this->start_controls_section(
			'section_instructor',
			[
				'label' => esc_html__( 'Instructor Selection', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
			]
		);

		$instructor_options = $this->get_instructor_options();

		$this->add_control(
			'instructor_source',
			[
				'label'       => esc_html__( 'Instructor Source', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::SELECT,
				'options'     => [
					'manual' => esc_html__( 'Choose manually', 'gather-grove-booking' ),
					'auto'   => esc_html__( 'Auto-detect from page', 'gather-grove-booking' ),
				],
				'default'     => 'manual',
				'description' => esc_html__(
					'Choose manually to pin the widget to a specific instructor. Switch to Auto-detect on single-instructor Theme Builder templates to show whichever instructor the page is rendering for.',
					'gather-grove-booking'
				),
			]
		);

		$this->add_control(
			'instructor_id',
			[
				'label'     => esc_html__( 'Select Instructor', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::SELECT,
				'options'   => $instructor_options,
				'default'   => '0',
				'condition' => [ 'instructor_source' => 'manual' ],
			]
		);

		$this->add_control(
			'show_name',
			[
				// Default on; turned OFF by the starter instructor template
				// where a hero band above already shows the name.
				'label'        => esc_html__( 'Show Name', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			]
		);

		// Specialties sit directly under the Name (above the Bio) — matching
		// the order they now render in the card.
		$this->add_control(
			'show_specialties',
			[
				'label'        => esc_html__( 'Show Specialties', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			]
		);

		$this->add_control(
			'show_photo',
			[
				'label'        => esc_html__( 'Show Photo', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			]
		);

		$this->add_control(
			'show_bio',
			[
				'label'        => esc_html__( 'Show Bio', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			]
		);

		$this->add_control(
			'show_video',
			[
				'label'        => esc_html__( 'Show Intro Video', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
				'description'  => esc_html__( 'Shows the instructor\'s intro video when an Intro Video URL is set on their profile.', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'show_links',
			[
				'label'        => esc_html__( 'Show Links', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			]
		);

		$this->add_control(
			'show_upcoming_classes',
			[
				'label'        => esc_html__( 'Show Upcoming Classes', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			]
		);

		$this->add_control(
			'upcoming_classes_limit',
			[
				'label'     => esc_html__( 'Upcoming Classes to Show', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::NUMBER,
				'min'       => 1,
				'max'       => 10,
				'default'   => 3,
				'condition' => [ 'show_upcoming_classes' => 'yes' ],
			]
		);

		$this->add_control(
			'show_button',
			[
				'label'        => esc_html__( 'Show Schedule Button', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			]
		);

		$this->add_control(
			'view_schedule_text',
			[
				'label'   => esc_html__( 'Schedule Button Text', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::TEXT,
				'default' => esc_html__( 'View Full Schedule', 'gather-grove-booking' ),
			]
		);

		// Per-placement appearance (ADR 0001 payload 3c): Inherit the page brand,
		// the Gather Grove default, or a named palette scoped to this widget.
		$this->gg_register_palette_control(
			array(
				'description' => esc_html__(
					'Inherit the page brand, use the Gather Grove default, or apply a named palette to this instructor profile.',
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

		// Use Global / Override toggle (v0.7.30). Default reads from
		// GG → Settings → General → Schedule Page URL.
		$this->add_control(
			'use_custom_schedule_url',
			[
				'label'        => esc_html__( 'Override Schedule Page URL', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'description'  => esc_html__( 'By default this widget reads the Schedule Page URL from GG → Settings → General. Toggle ON to override with a custom URL for this widget only.', 'gather-grove-booking' ),
				'return_value' => 'yes',
				'default'      => '',
			]
		);

		$this->add_control(
			'schedule_page_url',
			[
				'label'         => esc_html__( 'Custom Schedule Page URL', 'gather-grove-booking' ),
				'type'          => \Elementor\Controls_Manager::URL,
				'placeholder'   => home_url( '/schedule/' ),
				'description'   => esc_html__(
					'The instructor filter will be pre-applied so clients see only this instructor\'s classes.',
					'gather-grove-booking'
				),
				'show_external' => false,
				'default'       => [ 'url' => '' ],
				'condition'     => [ 'use_custom_schedule_url' => 'yes' ],
			]
		);

		$this->end_controls_section();

		// --- Editor Preview ----------------------------------------------------
		// Real-data capable: a manually-picked (or auto-detected) instructor
		// resolves in the editor canvas, so Real data renders the live profile.
		// The sample-state SELECT covers the two states a studio can't otherwise
		// see while styling — the sample Profile and the Empty (no instructor)
		// message. Falls back to the sample placeholder whenever real data can't
		// resolve (nothing picked / auto with no page context).
		$this->start_controls_section(
			'section_editor_preview',
			[
				'label' => esc_html__( 'Editor Preview', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
			]
		);

		$this->gg_register_editor_preview_controls(
			[
				'with_real_data' => true,
				'default_state'  => 'profile',
				'states'         => [
					'profile' => esc_html__( 'Profile (sample)', 'gather-grove-booking' ),
					'empty'   => esc_html__( 'Empty (no instructor)', 'gather-grove-booking' ),
				],
			]
		);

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

		// Kit LayoutControls: ONE master Content Alignment (compound dictionary —
		// the single source of truth, was split across content_alignment + the
		// now-removed card_text_align) cascading text-align + every per-element
		// flex var; the per-element controls under "Element Alignment" override
		// individual elements. All keys preserved from the prior hand-rolled
		// controls (incl. the folded-in section_element_alignment). Default
		// center (consolidates the old card_text_align=center default = the
		// classic centered profile-card look).
		$this->gg_register_layout_controls(
			[
				'frame'     => true,
				'container' => [
					'key'        => 'content_alignment',
					'label'      => esc_html__( 'Content Alignment', 'gather-grove-booking' ),
					'selector'   => '{{WRAPPER}}',
					'default'    => 'center',
					'dictionary' => [
						'left'   => 'text-align: left; --gg-instructor-align: flex-start; --gg-specialties-align: flex-start; --gg-links-align: flex-start; --gg-upcoming-align: flex-start; --gg-upcoming-align-text: left; --gg-photo-align: flex-start; --gg-name-align: flex-start; --gg-btn-align: flex-start;',
						'center' => 'text-align: center; --gg-instructor-align: center; --gg-specialties-align: center; --gg-links-align: center; --gg-upcoming-align: center; --gg-upcoming-align-text: center; --gg-photo-align: center; --gg-name-align: center; --gg-btn-align: center;',
						'right'  => 'text-align: right; --gg-instructor-align: flex-end; --gg-specialties-align: flex-end; --gg-links-align: flex-end; --gg-upcoming-align: flex-end; --gg-upcoming-align-text: right; --gg-photo-align: flex-end; --gg-name-align: flex-end; --gg-btn-align: flex-end;',
					],
				],
				// Every per-element control moves its OWN element the same way —
				// align-self positions the element in the card column, text-align
				// (where the element holds text) aligns its contents. Each
				// overrides the master for that element only. Photo / Name / Button
				// / Specialties stay on the existing `--gg-*-align` vars (the base
				// CSS maps them to align-self); the text-bearing surfaces use a
				// compound align-self + text-align dictionary on their own selector.
				'items'     => [
					[
						'key'      => 'photo_alignment',
						'label'    => esc_html__( 'Photo', 'gather-grove-booking' ),
						'selector' => '{{WRAPPER}}',
						'mode'     => 'var',
						'var'      => '--gg-photo-align',
					],
					[
						'key'      => 'name_alignment',
						'label'    => esc_html__( 'Name', 'gather-grove-booking' ),
						'selector' => '{{WRAPPER}}',
						'mode'     => 'var',
						'var'      => '--gg-name-align',
					],
					[
						'key'      => 'specialties_alignment',
						'label'    => esc_html__( 'Specialties', 'gather-grove-booking' ),
						'selector' => '{{WRAPPER}}',
						'mode'     => 'var',
						'var'      => '--gg-specialties-align',
					],
					// Bio split: Position moves the (capped-width) block; Text Align
					// aligns the prose inside it. Pair with Bio Max Width below.
					[
						'key'        => 'bio_position',
						'label'      => esc_html__( 'Bio Position', 'gather-grove-booking' ),
						'selector'   => '{{WRAPPER}} .gg-booking-instructor-profile__bio',
						'dictionary' => [
							'left'   => 'align-self: flex-start;',
							'center' => 'align-self: center;',
							'right'  => 'align-self: flex-end;',
						],
					],
					[
						'key'      => 'bio_alignment',
						'label'    => esc_html__( 'Bio Text Align', 'gather-grove-booking' ),
						'selector' => '{{WRAPPER}} .gg-booking-instructor-profile__bio, {{WRAPPER}} .gg-booking-instructor-profile__bio p',
						'mode'     => 'text',
					],
					// Upcoming-classes split: the "Upcoming Classes" heading positions
					// independently of the Class Item rows below it.
					[
						'key'        => 'schedule_alignment',
						'label'      => esc_html__( 'Upcoming Classes', 'gather-grove-booking' ),
						'selector'   => '{{WRAPPER}} .gg-booking-instructor-profile__schedule-title',
						'dictionary' => [
							'left'   => 'align-self: flex-start; text-align: left;',
							'center' => 'align-self: center; text-align: center;',
							'right'  => 'align-self: flex-end; text-align: right;',
						],
					],
					[
						'key'        => 'class_item_alignment',
						'label'      => esc_html__( 'Class Items', 'gather-grove-booking' ),
						'selector'   => '{{WRAPPER}} .gg-booking-instructor-profile__class-item',
						'dictionary' => [
							'left'   => 'align-self: flex-start; text-align: left;',
							'center' => 'align-self: center; text-align: center;',
							'right'  => 'align-self: flex-end; text-align: right;',
						],
					],
					[
						'key'      => 'button_alignment',
						'label'    => esc_html__( 'Button', 'gather-grove-booking' ),
						'selector' => '{{WRAPPER}}',
						'mode'     => 'var',
						'var'      => '--gg-btn-align',
					],
				],
			]
		);

		// Bio Max Width — caps the bio column so Bio Position + Bio Text Align are
		// both meaningful (a narrow, positioned bio whose text aligns on its own).
		// Surfaced directly under "Bio Text Align" (the alignment items register
		// before it via the core Layout Kit builder, so we position relative to
		// `bio_alignment` rather than reordering core). Range reaches full-bleed:
		// px/rem ceilings cover ultrawide layouts; % and vw hit 100 for true
		// container / viewport fill. No default — an untouched bio keeps the 60ch
		// readability cap from the base stylesheet, which the (0,3,0) selector
		// below overrides cleanly the moment a value is set.
		$this->add_responsive_control(
			'bio_max_width',
			[
				'label'       => esc_html__( 'Bio Max Width', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::SLIDER,
				'size_units'  => [ 'px', 'rem', '%', 'vw' ],
				'range'       => [
					'px'  => [ 'min' => 120, 'max' => 2400, 'step' => 10 ],
					'rem' => [ 'min' => 8, 'max' => 160 ],
					'%'   => [ 'min' => 10, 'max' => 100 ],
					'vw'  => [ 'min' => 10, 'max' => 100 ],
				],
				'description' => esc_html__( 'Caps the bio column width. Leave empty for the readable default (~60 characters); raise it — or switch to % / vw — to fill a full-width layout.', 'gather-grove-booking' ),
				'selectors'   => [
					'{{WRAPPER}} .gg-booking-instructor-profile__bio' => 'max-width: {{SIZE}}{{UNIT}};',
				],
			],
			[
				'position' => [
					'type' => 'control',
					'at'   => 'after',
					'of'   => 'bio_alignment',
				],
			]
		);

		$this->end_controls_section();

		// --- Profile Card --------------------------------------------------------
		$this->start_controls_section(
			'section_style_card',
			[
				'label' => esc_html__( 'Profile Card', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		$this->add_responsive_control(
			'card_padding',
			[
				'label'      => esc_html__( 'Padding', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', 'em' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-instructor-profile' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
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
					'{{WRAPPER}} .gg-booking-instructor-profile' => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Border::get_type(),
			[
				'name'     => 'card_border',
				'selector' => '{{WRAPPER}} .gg-booking-instructor-profile',
			]
		);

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
					'{{WRAPPER}} .gg-booking-instructor-profile' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Box_Shadow::get_type(),
			[
				'name'     => 'card_box_shadow',
				'label'    => esc_html__( 'Box Shadow', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-instructor-profile',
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
					'{{WRAPPER}} .gg-booking-instructor-profile:hover' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Box_Shadow::get_type(),
			[
				'name'     => 'card_hover_box_shadow',
				'label'    => esc_html__( 'Box Shadow', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-instructor-profile:hover',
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
					'{{WRAPPER}} .gg-booking-instructor-profile:hover' => 'transform: translateY(-{{SIZE}}{{UNIT}});',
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
					'{{WRAPPER}} .gg-booking-instructor-profile' => 'transition: background-color {{SIZE}}{{UNIT}} ease, transform {{SIZE}}{{UNIT}} ease, box-shadow {{SIZE}}{{UNIT}} ease;',
				],
			]
		);

		$this->end_controls_tab();

		$this->end_controls_tabs();

		// NOTE: the old `card_text_align` (default center) was removed — it fought
		// the master Content Alignment (Layout) by setting text-align on the card
		// directly. Overall alignment is now driven solely by Content Alignment
		// (rule 117: one control per property).

		$this->end_controls_section();

		// --- Photo ---------------------------------------------------------------
		$this->start_controls_section(
			'section_style_photo',
			[
				'label'     => esc_html__( 'Photo', 'gather-grove-booking' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => [ 'show_photo' => 'yes' ],
			]
		);

		$this->add_responsive_control(
			'photo_size',
			[
				'label'      => esc_html__( 'Photo Size', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => [ 'px' ],
				'range'      => [
					'px' => [ 'min' => 60, 'max' => 300 ],
				],
				'default'    => [ 'unit' => 'px', 'size' => 120 ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-instructor-profile__photo,
					 {{WRAPPER}} .gg-booking-instructor-profile__photo img,
					 {{WRAPPER}} .gg-booking-instructor-profile__photo-placeholder' => 'width: {{SIZE}}{{UNIT}}; height: {{SIZE}}{{UNIT}};',
				],
			]
		);

		$this->add_responsive_control(
			'photo_border_radius',
			[
				'label'      => esc_html__( 'Photo Border Radius', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => [ '%' ],
				'range'      => [
					'%' => [ 'min' => 0, 'max' => 50 ],
				],
				'default'    => [ 'unit' => '%', 'size' => 50 ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-instructor-profile__photo,
					 {{WRAPPER}} .gg-booking-instructor-profile__photo img,
					 {{WRAPPER}} .gg-booking-instructor-profile__photo-placeholder' => 'border-radius: {{SIZE}}{{UNIT}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Border::get_type(),
			[
				'name'     => 'photo_border',
				'selector' => '{{WRAPPER}} .gg-booking-instructor-profile__photo img, {{WRAPPER}} .gg-booking-instructor-profile__photo-placeholder',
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
				'name'     => 'name_typography',
				'label'    => esc_html__( 'Name', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-instructor-profile__name',
			]
		);

		$this->add_control(
			'name_color',
			[
				'label'     => esc_html__( 'Name Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-instructor-profile__name' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'specialties_typography',
				'label'    => esc_html__( 'Specialties', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-instructor-profile__specialties',
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'bio_typography',
				'label'    => esc_html__( 'Bio', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-instructor-profile__bio',
			]
		);

		$this->add_control(
			'bio_color',
			[
				'label'     => esc_html__( 'Bio Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-instructor-profile__bio' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'links_typography',
				'label'    => esc_html__( 'Links (pills)', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-instructor-profile__link',
			]
		);

		$this->add_control(
			'links_text_color',
			[
				'label'     => esc_html__( 'Link Text Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-instructor-profile__link, {{WRAPPER}} .gg-booking-instructor-profile__link:link, {{WRAPPER}} .gg-booking-instructor-profile__link:visited' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'links_bg_color',
			[
				'label'     => esc_html__( 'Link Background', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-instructor-profile__link' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'links_text_hover_color',
			[
				'label'     => esc_html__( 'Link Text Hover Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-instructor-profile__link:hover, {{WRAPPER}} .gg-booking-instructor-profile__link:focus' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'links_bg_hover_color',
			[
				'label'     => esc_html__( 'Link Background Hover', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-instructor-profile__link:hover, {{WRAPPER}} .gg-booking-instructor-profile__link:focus' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'links_border_radius',
			[
				'label'      => esc_html__( 'Link Border Radius', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => [ 'px', 'em' ],
				'range'      => [ 'px' => [ 'min' => 0, 'max' => 50 ] ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-instructor-profile__link' => 'border-radius: {{SIZE}}{{UNIT}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'class_meta_typography',
				'label'    => esc_html__( 'Class Meta', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-instructor-profile__class-meta',
			]
		);

		$this->end_controls_section();

		// =====================================================================
		// Badges — minimal section to retain badge colour overrides after
		// the v0.7.28 audit removed the catch-all Colors section. Brand
		// palette colours now cascade from Elementor Kit globals into
		// --gg-* defaults (rule 46).
		// =====================================================================
		$this->start_controls_section(
			'section_style_badges',
			[
				'label' => esc_html__( 'Badges', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		$this->add_control(
			'color_badge_bg',
			[
				'label'     => esc_html__( 'Background', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-badge' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'color_badge_text',
			[
				'label'     => esc_html__( 'Text Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-badge' => 'color: {{VALUE}};',
				],
			]
		);

		$this->end_controls_section();

		// --- Upcoming Classes ----------------------------------------------------
		$this->start_controls_section(
			'section_style_classes',
			[
				'label'     => esc_html__( 'Upcoming Classes', 'gather-grove-booking' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => [ 'show_upcoming_classes' => 'yes' ],
			]
		);

		$this->add_responsive_control(
			'class_item_padding',
			[
				'label'      => esc_html__( 'Padding', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', 'em' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-instructor-profile__class-item' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);

		$this->add_responsive_control(
			'class_item_border_radius',
			[
				'label'      => esc_html__( 'Border Radius', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', '%' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-instructor-profile__class-item' => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Border::get_type(),
			[
				'name'     => 'class_item_border',
				'selector' => '{{WRAPPER}} .gg-booking-instructor-profile__class-item',
			]
		);

		$this->start_controls_tabs( 'class_item_state_tabs' );

		$this->start_controls_tab(
			'class_item_state_normal',
			[ 'label' => esc_html__( 'Normal', 'gather-grove-booking' ) ]
		);

		$this->add_control(
			'class_item_background',
			[
				'label'     => esc_html__( 'Background', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-instructor-profile__class-item' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Box_Shadow::get_type(),
			[
				'name'     => 'class_item_box_shadow',
				'label'    => esc_html__( 'Box Shadow', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-instructor-profile__class-item',
			]
		);

		$this->end_controls_tab();

		$this->start_controls_tab(
			'class_item_state_hover',
			[ 'label' => esc_html__( 'Hover', 'gather-grove-booking' ) ]
		);

		$this->add_control(
			'class_item_hover_background',
			[
				'label'     => esc_html__( 'Background', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-instructor-profile__class-item:hover' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Box_Shadow::get_type(),
			[
				'name'     => 'class_item_hover_box_shadow',
				'label'    => esc_html__( 'Box Shadow', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-instructor-profile__class-item:hover',
			]
		);

		$this->add_responsive_control(
			'class_item_hover_transition',
			[
				'label'      => esc_html__( 'Transition Duration', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => [ 'ms' ],
				'range'      => [
					'ms' => [ 'min' => 0, 'max' => 1000, 'step' => 25 ],
				],
				'default'    => [ 'unit' => 'ms', 'size' => 200 ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-instructor-profile__class-item' => 'transition: background-color {{SIZE}}{{UNIT}} ease, box-shadow {{SIZE}}{{UNIT}} ease;',
				],
			]
		);

		$this->end_controls_tab();

		$this->end_controls_tabs();

		$this->end_controls_section();

		// --- Schedule Button — Kit ButtonControls (Primary CTA; <a> → is_anchor=true).
		//    All keys preserved: button_typography, button_padding, button_border_radius,
		//    button_text_color / button_background / button_border_color / button_box_shadow,
		//    button_hover_* (+ transition). No :active tab existed → nothing retired.
		$this->start_controls_section(
			'section_style_button',
			[
				'label' => esc_html__( 'Schedule Button', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		$this->gg_register_button_controls(
			[
				'prefix'    => 'button',
				'selector'  => '{{WRAPPER}} .gg-booking-instructor-profile .gg-booking-btn',
				'is_anchor' => true,
				'primary'   => true,
			]
		);

		$this->end_controls_section();
	}

	/**
	 * Returns [post_id => post_title] for all published ggrove_instructor posts.
	 *
	 * @return array<string, string>
	 */
	private function get_instructor_options(): array {
		$options = [ '0' => esc_html__( '— Select an instructor —', 'gather-grove-booking' ) ];

		$instructors = get_posts(
			[
				'post_type'      => 'ggrove_instructor',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
			]
		);

		foreach ( $instructors as $instructor ) {
			$options[ (string) $instructor->ID ] = get_the_title( $instructor );
		}

		return $options;
	}

	// ---------------------------------------------------------------------------
	// Render
	// ---------------------------------------------------------------------------

	protected function render(): void {
		$settings  = $this->get_settings_for_display();
		$is_editor = \Elementor\Plugin::$instance->editor->is_edit_mode();

		// Editor + Sample data → the sample placeholder for the chosen state.
		// Editor + Real data falls through to the live render path below (the
		// preview iframe is a frontend request, so a picked/auto instructor
		// resolves); if nothing resolves there we fall back to the placeholder
		// (rule 117 — always degrade to the placeholder when real data can't
		// resolve).
		if ( $is_editor && ! $this->gg_preview_real_data( $settings ) ) {
			$this->render_editor_placeholder( $settings );
			return;
		}

		$source        = (string) ( $settings['instructor_source'] ?? 'manual' );
		$instructor_id = $this->resolve_instructor_id( $settings );

		$instructor = $instructor_id > 0 ? get_post( $instructor_id ) : null;
		$valid      = $instructor instanceof \WP_Post
			&& 'ggrove_instructor' === $instructor->post_type
			&& 'publish' === $instructor->post_status;

		if ( ! $valid ) {
			if ( $is_editor ) {
				// Real-data requested but nothing to show — degrade gracefully.
				$this->render_editor_placeholder( $settings );
				return;
			}
			$this->render_empty_state( $source, $settings );
			return;
		}

		$photo_id    = (int) get_post_meta( $instructor_id, 'gg_instructor_photo_id', true );
		$bio         = (string) get_post_meta( $instructor_id, 'gg_instructor_bio', true );

		// Specialties are stored as a JSON string by InstructorMetaBox::save()
		// + InstructorController::update(); the Migrate writer stores a PHP
		// array (WP serializes it). Decode all three forms — raw array, JSON,
		// then legacy serialized. The previous `maybe_unserialize()`-only read
		// silently dropped the JSON form, so specialties entered via the admin
		// metabox never rendered on the frontend (they DID in the editor, which
		// uses hardcoded placeholder samples). Mirrors InstructorSpecialtiesTag.
		$raw_specialties = get_post_meta( $instructor_id, 'gg_instructor_specialties', true );
		$specialties     = [];
		if ( is_array( $raw_specialties ) ) {
			$specialties = $raw_specialties;
		} elseif ( is_string( $raw_specialties ) && '' !== $raw_specialties ) {
			$decoded = json_decode( $raw_specialties, true );
			if ( is_array( $decoded ) ) {
				$specialties = $decoded;
			} else {
				$maybe = maybe_unserialize( $raw_specialties );
				if ( is_array( $maybe ) ) {
					$specialties = $maybe;
				}
			}
		}
		$specialties = array_values(
			array_filter(
				array_map( 'strval', $specialties ),
				static fn( string $value ): bool => '' !== trim( $value )
			)
		);

		$show_classes = 'yes' === ( $settings['show_upcoming_classes'] ?? '' );
		$limit        = max( 1, min( 10, (int) ( $settings['upcoming_classes_limit'] ?? 3 ) ) );
		$sessions     = $show_classes ? $this->get_upcoming_sessions( $instructor_id, $limit ) : [];

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
		echo wp_kses( $this->gg_widget_wrapper_open(
			$settings,
			array(
				'base'         => 'gg-booking-widget-inner',
				'marker'       => 'gg-booking--gg',
			)
		), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
		echo '<div class="' . esc_attr( trim( 'gg-booking-instructor-profile ' . $this->gg_interactive_state_class() ) ) . '">';

		if ( 'yes' === ( $settings['show_photo'] ?? '' ) ) {
			if ( $photo_id > 0 ) {
				echo '<div class="gg-booking-instructor-profile__photo">';
				echo wp_get_attachment_image( $photo_id, 'medium', false, [ 'class' => 'gg-booking-instructor-profile__photo-img' ] );
				echo '</div>';
			} elseif ( has_post_thumbnail( $instructor_id ) ) {
				echo '<div class="gg-booking-instructor-profile__photo">';
				echo get_the_post_thumbnail( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					$instructor_id,
					'medium',
					[ 'class' => 'gg-booking-instructor-profile__photo-img' ]
				);
				echo '</div>';
			} else {
				echo '<div class="gg-booking-instructor-profile__photo-placeholder" aria-hidden="true">';
				echo '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" width="50%" height="50%"><path d="M12 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0 2c-2.67 0-8 1.34-8 4v2h16v-2c0-2.66-5.33-4-8-4z"/></svg>';
				echo '</div>';
			}
		}

		if ( 'yes' === ( $settings['show_name'] ?? 'yes' ) ) {
			echo '<h3 class="gg-booking-instructor-profile__name">' . esc_html( get_the_title( $instructor ) ) . '</h3>';
		}

		if ( 'yes' === ( $settings['show_specialties'] ?? '' ) && ! empty( $specialties ) ) {
			echo '<div class="gg-booking-instructor-profile__specialties">';
			foreach ( $specialties as $specialty ) {
				echo '<span class="gg-booking-tag">' . esc_html( (string) $specialty ) . '</span>';
			}
			echo '</div>';
		}

		if ( 'yes' === ( $settings['show_bio'] ?? '' ) && '' !== trim( $bio ) ) {
			echo '<div class="gg-booking-instructor-profile__bio">' . wp_kses_post( wpautop( $bio ) ) . '</div>';
		}

		if ( 'yes' === ( $settings['show_video'] ?? '' ) ) {
			$video_url = (string) get_post_meta( $instructor_id, 'gg_instructor_video_url', true );
			if ( '' !== trim( $video_url ) ) {
				// A video file the studio hosts plays in the Gather Grove media
				// player (core's `Player`, 0.74.0), the same player as a course
				// lesson; a YouTube or Vimeo link goes to the provider as before.
				// Before this, a self-hosted file showed nothing at all.
				if ( class_exists( \GatherGrove\Core\Player\Renderer::class ) && \GatherGrove\Core\Player\MediaUrl::is_direct( $video_url ) ) {
					$player = \GatherGrove\Core\Player\Renderer::render( $video_url, 'video', array( 'wrapper_class' => 'gg-booking-instructor-profile__video gg-player-media gg-player-media--video' ) );
					if ( '' !== $player ) {
						\GatherGrove\Core\Player\Assets::enqueue();
						echo wp_kses( $player, \GatherGrove\Core\Player\Renderer::allowed_html() );
					}
					$video_url = '';
				}
			}
			if ( '' !== trim( $video_url ) ) {
				$embed = wp_oembed_get( $video_url );
				if ( is_string( $embed ) && '' !== $embed ) {
					// Provider HTML is filtered at output: WidgetKses::embed() is
					// the widget allow-list plus <iframe> (wp.org Round 14).
					echo wp_kses( '<div class="gg-booking-instructor-profile__video">' . $embed . '</div>', \GatherGrove\Booking\Utilities\WidgetKses::embed() );
				}
			}
		}

		if ( 'yes' === ( $settings['show_links'] ?? 'yes' ) ) {
			$links = \GatherGrove\Booking\Utilities\InstructorLinks::get( $instructor_id );
			if ( ! empty( $links ) ) {
				echo '<div class="gg-booking-instructor-profile__links">';
				foreach ( $links as $link ) {
					printf(
						'<a class="gg-booking-instructor-profile__link" href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
						esc_url( $link['url'] ),
						esc_html( $link['label'] )
					);
				}
				echo '</div>';
			}
		}

		if ( $show_classes ) {
			echo '<div class="gg-booking-instructor-profile__schedule">';
			echo '<h4 class="gg-booking-instructor-profile__schedule-title">' . esc_html(
				sprintf(
					/* translators: %s: plural label e.g. "Classes" or "Gatherings" */
					__( 'Upcoming %s', 'gather-grove-booking' ),
					LabelHelper::class_plural()
				)
			) . '</h4>';

			if ( empty( $sessions ) ) {
				echo '<p class="gg-booking-instructor-profile__no-classes">' . esc_html(
					sprintf(
						/* translators: %s: plural label e.g. "classes" or "gatherings" */
						__( 'No upcoming %s scheduled.', 'gather-grove-booking' ),
						mb_strtolower( LabelHelper::class_plural() )
					)
				) . '</p>';
			} else {
				foreach ( $sessions as $session ) {
					echo '<div class="gg-booking-instructor-profile__class-item">';

					// Link the class name to its single page so a visitor can act
					// on an upcoming class (was plain text — rule: entity names are
					// clickable). get_permalink is reliable here since the query
					// INNER JOINs only published ggrove_class posts.
					$class_name_html = esc_html( (string) $session->class_name );
					$class_url       = (string) get_permalink( (int) $session->class_id );
					if ( '' !== $class_url ) {
						$class_name_html = '<a href="' . esc_url( $class_url ) . '">' . $class_name_html . '</a>';
					}
					echo wp_kses( '<span class="gg-booking-instructor-profile__class-name">' . $class_name_html . '</span>', \GatherGrove\Booking\Utilities\WidgetKses::allowed() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- parts escaped above.

					$meta_parts = [];
					$when       = $this->format_session_when( (string) $session->start_datetime );
					if ( '' !== $when ) {
						$meta_parts[] = $when;
					}
					if ( ! empty( $session->location_name ) ) {
						$meta_parts[] = (string) $session->location_name;
					}

					if ( ! empty( $meta_parts ) ) {
						echo '<span class="gg-booking-instructor-profile__class-meta">' . esc_html( implode( ' · ', $meta_parts ) ) . '</span>';
					}
					echo '</div>';
				}
			}
			echo '</div>';
		}

		if ( 'yes' === ( $settings['show_button'] ?? 'yes' ) ) {
			$button_text  = (string) ( $settings['view_schedule_text'] ?? '' );

			// v0.7.30: widget custom URL only applies when
			// 'use_custom_schedule_url' switcher is on. Default OFF so
			// changes to GG → Settings → General → Schedule Page URL
			// propagate here automatically.
			$schedule_url = '';
			$use_custom   = 'yes' === ( $settings['use_custom_schedule_url'] ?? '' );
			if ( $use_custom ) {
				$schedule_url = (string) ( $settings['schedule_page_url']['url'] ?? '' );
			}
			if ( '' === $schedule_url ) {
				$schedule_url = (string) \GatherGrove\Booking\Admin\Settings\SettingsManager::get( 'general.schedule_page_url', '' );
			}

			if ( '' !== $schedule_url ) {
				// Pre-filter the Schedule widget to this instructor. ScheduleWidget
				// reads $_GET['ggrove_instructor'] in render() to filter its query.
				$schedule_url = add_query_arg( 'ggrove_instructor', $instructor_id, $schedule_url );
			}

			if ( '' !== $schedule_url && '' !== trim( $button_text ) ) {
				echo '<div class="gg-booking-instructor-profile__actions">';
				printf(
					'<a href="%1$s" class="gg-booking-btn gg-booking-btn--secondary">%2$s</a>',
					esc_url( $schedule_url ),
					esc_html( $button_text )
				);
				echo '</div>';
			}
		}

		echo '</div>';
		echo '</div>';
	}

	/**
	 * Sample placeholder for the editor canvas (Sample-data mode, or the
	 * fallback when Real data can't resolve). Renders ONE state at a time
	 * (Profile / Empty) chosen via Content → Editor Preview → Preview state,
	 * using the live class names so Style controls preview accurately.
	 *
	 * @param array<string, mixed> $settings
	 */
	private function render_editor_placeholder( array $settings ): void {
		$state = $this->gg_preview_state( $settings );

		// Empty (no instructor) state — mirrors render_empty_state()'s markup so
		// the Profile Card section styles it too.
		if ( 'empty' === $state ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
			echo wp_kses( $this->gg_widget_wrapper_open(
				$settings,
				array(
					'base'         => 'gg-booking-widget-inner',
					'marker'       => 'gg-booking--gg',
				)
			), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
			echo '<div class="gg-booking-instructor-profile gg-booking-instructor-profile--empty">';
			echo '<p>' . esc_html__( 'Please select an instructor in the widget settings.', 'gather-grove-booking' ) . '</p>';
			echo '</div>';
			echo '</div>';
			return;
		}

		$show_bio         = ( $settings['show_bio'] ?? 'yes' ) === 'yes';
		$show_video       = ( $settings['show_video'] ?? 'yes' ) === 'yes';
		$show_specialties = ( $settings['show_specialties'] ?? 'yes' ) === 'yes';
		$show_schedule    = ( $settings['show_upcoming_classes'] ?? 'yes' ) === 'yes';
		$show_photo       = ( $settings['show_photo'] ?? 'yes' ) === 'yes';
		$show_name        = ( $settings['show_name'] ?? 'yes' ) === 'yes';
		$show_button      = ( $settings['show_button'] ?? 'yes' ) === 'yes';

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
		echo wp_kses( $this->gg_widget_wrapper_open(
			$settings,
			array(
				'base'         => 'gg-booking-widget-inner',
				'marker'       => 'gg-booking--gg',
			)
		), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
		echo '<div class="' . esc_attr( trim( 'gg-booking-instructor-profile ' . $this->gg_interactive_state_class() ) ) . '">';

		// Photo placeholder.
		if ( $show_photo ) {
			echo '<div class="gg-booking-instructor-profile__photo-placeholder" aria-hidden="true">';
			echo '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" width="50%" height="50%"><path d="M12 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0 2c-2.67 0-8 1.34-8 4v2h16v-2c0-2.66-5.33-4-8-4z"/></svg>';
			echo '</div>';
		}

		// Name.
		if ( $show_name ) {
			echo '<h3 class="gg-booking-instructor-profile__name">' . esc_html__( 'Sarah Johnson', 'gather-grove-booking' ) . '</h3>';
		}

		// Specialties.
		if ( $show_specialties ) {
			echo '<div class="gg-booking-instructor-profile__specialties">';
			foreach ( [
				__( 'Vinyasa', 'gather-grove-booking' ),
				__( 'Restorative', 'gather-grove-booking' ),
				__( 'Yin Yoga', 'gather-grove-booking' ),
			] as $tag ) {
				echo '<span class="gg-booking-tag">' . esc_html( $tag ) . '</span>';
			}
			echo '</div>';
		}

		// Bio.
		if ( $show_bio ) {
			echo '<div class="gg-booking-instructor-profile__bio">';
			echo '<p>' . esc_html__( 'Certified yoga instructor with 10 years of experience leading vinyasa, restorative, and yin classes. Trained in Bali and passionate about making yoga accessible to everyone.', 'gather-grove-booking' ) . '</p>';
			echo '</div>';
		}

		// Intro video (placeholder — the live profile embeds the instructor's Intro Video URL).
		if ( $show_video ) {
			echo '<div class="gg-booking-instructor-profile__video gg-booking-instructor-profile__video--placeholder" aria-hidden="true">';
			echo '<span>' . esc_html__( 'Intro video', 'gather-grove-booking' ) . '</span>';
			echo '</div>';
		}

		// External links (clickable pills).
		if ( ( $settings['show_links'] ?? 'yes' ) === 'yes' ) {
			echo '<div class="gg-booking-instructor-profile__links">';
			foreach ( [ 'Instagram', 'Website', 'YouTube' ] as $link_label ) {
				echo '<a class="gg-booking-instructor-profile__link" href="#" onclick="return false;">' . esc_html( $link_label ) . '</a>';
			}
			echo '</div>';
		}

		// Upcoming classes.
		if ( $show_schedule ) {
			echo '<div class="gg-booking-instructor-profile__schedule">';
			echo '<h4 class="gg-booking-instructor-profile__schedule-title">' . esc_html(
				sprintf(
					/* translators: %s: plural label e.g. "Classes" or "Gatherings" */
					__( 'Upcoming %s', 'gather-grove-booking' ),
					LabelHelper::class_plural()
				)
			) . '</h4>';
			foreach ( [
				[ __( 'Sunrise Vinyasa', 'gather-grove-booking' ), __( 'Mon · 7:00 AM · Studio A', 'gather-grove-booking' ) ],
				[ __( 'Restorative Flow', 'gather-grove-booking' ), __( 'Wed · 6:30 PM · Studio B', 'gather-grove-booking' ) ],
				[ __( 'Weekend Yin', 'gather-grove-booking' ), __( 'Sat · 10:00 AM · Online', 'gather-grove-booking' ) ],
			] as $class ) {
				echo '<div class="gg-booking-instructor-profile__class-item">';
				echo '<span class="gg-booking-instructor-profile__class-name">' . esc_html( $class[0] ) . '</span>';
				echo '<span class="gg-booking-instructor-profile__class-meta">' . esc_html( $class[1] ) . '</span>';
				echo '</div>';
			}
			echo '</div>';
		}

		// Button.
		if ( $show_button ) {
			echo '<div class="gg-booking-instructor-profile__actions">';
			echo '<a href="#" class="gg-booking-btn gg-booking-btn--secondary">' . esc_html__( 'View Full Schedule', 'gather-grove-booking' ) . '</a>';
			echo '</div>';
		}

		echo '</div>'; // gg-booking-instructor-profile
		echo '</div>'; // gg-booking-widget-inner
	}

	// ---------------------------------------------------------------------------
	// Helpers
	// ---------------------------------------------------------------------------

	/**
	 * Resolves the instructor ID based on the configured source.
	 *
	 * Auto mode reads the current queried object — works on single-instructor
	 * Theme Builder templates and any page resolving to a ggrove_instructor post.
	 * Manual mode returns the explicitly selected instructor ID.
	 */
	private function resolve_instructor_id( array $settings ): int {
		$source = (string) ( $settings['instructor_source'] ?? 'manual' );

		if ( 'manual' === $source ) {
			return absint( $settings['instructor_id'] ?? 0 );
		}

		$queried = get_queried_object();
		if ( $queried instanceof \WP_Post && 'ggrove_instructor' === $queried->post_type ) {
			return (int) $queried->ID;
		}

		$current = get_post();
		if ( $current instanceof \WP_Post && 'ggrove_instructor' === $current->post_type ) {
			return (int) $current->ID;
		}

		return 0;
	}

	/**
	 * @param array<string, mixed> $settings
	 */
	private function render_empty_state( string $source, array $settings ): void {
		$message = 'auto' === $source
			? __( 'No instructor detected on this page. Place this widget on a single-instructor Theme Builder template, or switch Instructor Source to "Choose manually" in the widget settings.', 'gather-grove-booking' )
			: __( 'Please select an instructor in the widget settings.', 'gather-grove-booking' );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
		echo wp_kses( $this->gg_widget_wrapper_open(
			$settings,
			array(
				'base'         => 'gg-booking-widget-inner',
				'marker'       => 'gg-booking--gg',
			)
		), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
		echo '<div class="gg-booking-instructor-profile gg-booking-instructor-profile--empty">';
		echo '<p>' . esc_html( $message ) . '</p>';
		echo '</div>';
		echo '</div>';
	}

	/**
	 * Returns the next $limit upcoming scheduled sessions for an instructor.
	 *
	 * @return array<int, object>
	 */
	private function get_upcoming_sessions( int $instructor_id, int $limit ): array {
		global $wpdb;

		// Show sessions where this instructor is actually teaching — own
		// classes that have NOT been subbed out, plus classes where they
		// are the assigned substitute (rule 51).
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT s.*, p.post_title AS class_name, lp.post_title AS location_name
					FROM %i s
					INNER JOIN {$wpdb->posts} p ON s.class_id = p.ID AND p.post_status = 'publish'
					LEFT JOIN {$wpdb->posts} lp ON s.location_id = lp.ID
					WHERE ( ( s.is_substitute = 0 AND s.instructor_id = %d )
					        OR ( s.is_substitute = 1 AND s.sub_instructor_id = %d ) )
					AND s.status = %s
					AND s.start_datetime > %s
					ORDER BY s.start_datetime ASC
					LIMIT %d",
				DbTables::sessions(),
				$instructor_id,
				$instructor_id,
				'scheduled',
				current_time( 'mysql', true ),
				$limit
			)
		);

		return is_array( $rows ) ? $rows : [];
	}

	private function format_session_when( string $start_datetime_utc ): string {
		try {
			$dt    = DateTimeHelper::from_db( $start_datetime_utc );
			$local = DateTimeHelper::to_local( $dt, DateTimeHelper::get_site_timezone() );
		} catch ( \Throwable $e ) {
			return '';
		}

		$date_format = (string) get_option( 'date_format', 'F j, Y' );
		$time_format = (string) get_option( 'time_format', 'g:i a' );

		return $local->format( $date_format . ' · ' . $time_format );
	}
}
