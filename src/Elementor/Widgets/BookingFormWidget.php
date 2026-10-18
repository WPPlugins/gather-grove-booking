<?php
/**
 * Elementor widget — booking form for a single session.
 *
 * Reads ?session_id=N from the query string, fetches the session + class
 * data, and renders the appropriate form (logged-in / guest / waitlist /
 * payment-required). Submission is handled by frontend JS POSTing to
 * /wp-json/gather-grove/v1/bookings — this widget never processes payment
 * server-side itself.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\Widgets;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Core\REST\Nonce;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Elementor\DynamicTags\SiteTagHelper;
use GatherGrove\Booking\Elementor\Support\HostWidgetSettings;
use GatherGrove\Booking\Models\Booking;
use GatherGrove\Booking\Models\Session;
use GatherGrove\Booking\Models\Waitlist;
use GatherGrove\Booking\Frontend\AltPaymentChoice;
use GatherGrove\Booking\Services\ApplicationGateService;
use GatherGrove\Booking\Services\CapacityService;
use GatherGrove\Booking\Services\ClientService;
use GatherGrove\Booking\Services\PackageService;
use GatherGrove\Booking\Services\SubscribeAndBook;
use GatherGrove\Booking\Services\WaitlistService;
use GatherGrove\Booking\Utilities\ClassPrice;
use GatherGrove\Booking\Utilities\CurrencyHelper;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\LabelHelper;
use GatherGrove\Core\Elementor\Kit\ButtonControls;
use GatherGrove\Core\Elementor\Kit\LayoutControls;
use GatherGrove\Core\Elementor\Kit\EditorPreviewControls;
use GatherGrove\Core\Elementor\Kit\FieldControls;
use GatherGrove\Core\Elementor\Kit\PaletteControls;
use GatherGrove\Booking\Elementor\Kit\MemberSelectorControls;

use GatherGrove\Booking\Render\BookingFormRenderer;

final class BookingFormWidget extends \Elementor\Widget_Base {

	// Shared Widget Kit builders (src/Elementor/Kit/). The Gates style section
	// uses gg_register_button_controls(); the Layout section uses
	// gg_register_layout_controls(); the Fields section uses
	// gg_register_field_controls() — BookingForm is the prototype both the Layout
	// and Field models were extracted from, now migrated onto the builders.
	use ButtonControls;
	use LayoutControls;
	use EditorPreviewControls;
	use FieldControls;
	use PaletteControls;
	use MemberSelectorControls;

	// ---------------------------------------------------------------------------
	// Widget identity
	// ---------------------------------------------------------------------------

	public function get_name(): string {
		return 'gg_booking_form';
	}

	public function get_title(): string {
		return esc_html__( 'Booking Form', 'gather-grove-booking' );
	}

	public function get_icon(): string {
		return 'eicon-form-horizontal';
	}

	public function get_categories(): array {
		return [ 'gather-grove-booking' ];
	}

	public function get_keywords(): array {
		return [ 'booking', 'form', 'reserve', 'gather grove' ];
	}

	public function get_script_depends(): array {
		return [ 'gather-grove-booking-core', 'gather-grove-booking' ];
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

	// ---------------------------------------------------------------------------
	// Controls
	// ---------------------------------------------------------------------------

	protected function register_controls(): void {
		$this->register_content_controls();
		$this->register_style_controls();
	}

	private function register_content_controls(): void {
		// --- Form Settings -------------------------------------------------------
		$this->start_controls_section(
			'section_form',
			[
				'label' => esc_html__( 'Form Settings', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
			]
		);

		// Display axis. Inline = the booking-page form (default; every existing
		// widget is unchanged). Modal host = render nothing visible, just a
		// hidden marker so a Schedule / Sessions List "Book" popup on the SAME
		// page inherits this widget's per-instance Style CSS (the modal-styling
		// convention — rule 122). Content-tab toggles below govern the inline
		// form; the popup form uses fragment defaults, so in host mode only the
		// Style tab affects the popup.
		$this->add_control(
			'render_mode',
			[
				'label'       => esc_html__( 'Display', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::SELECT,
				'default'     => 'inline',
				'options'     => [
					'inline' => esc_html__( 'Inline (booking page form)', 'gather-grove-booking' ),
					'host'   => esc_html__( 'Modal host (skin the popup)', 'gather-grove-booking' ),
				],
				'description' => esc_html__( 'Inline renders the booking form on the page. Modal host renders nothing visible — place it on a page with a Schedule or Sessions List, then use this widget\'s Style tab to skin the "Book" popup that opens there.', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'form_title',
			[
				'label'   => esc_html__( 'Form Title', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::TEXT,
				'default' => esc_html__( 'Complete Your Booking', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'show_title',
			[
				'label'   => esc_html__( 'Show Form Title', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::SWITCHER,
				'default' => 'yes',
			]
		);

		$this->add_control(
			'show_session_summary',
			[
				'label'        => esc_html__( 'Show Session Summary', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			]
		);

		$this->add_control(
			'show_phone',
			[
				'label'        => esc_html__( 'Show Phone Field', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			]
		);

		$this->add_control(
			'show_notes',
			[
				'label'        => esc_html__( 'Show Notes Field', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			]
		);

		$this->add_control(
			'show_promo_code',
			[
				'label'        => esc_html__( 'Show Promo Code Field', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			]
		);

		$this->add_control(
			'guest_booking_allowed',
			[
				'label'        => esc_html__( 'Allow Guest Booking', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => SettingsManager::get( 'booking.guest_booking_enabled', true ) ? 'yes' : '',
			]
		);

		
		// for a logged-in client of a studio with the feature unlocked; this toggle
		// lets a studio that never does family bookings hide it entirely. Default
		// on. Style controls live in the "Family Picker" Style section.
		
		// build (wp.org Round 9).
		

		$this->add_control(
			'success_message',
			[
				'label'   => esc_html__( 'Success Message', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::TEXTAREA,
				'default' => esc_html__( 'Your booking is confirmed! Check your email for details and to set up your account.', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'redirect_on_success',
			[
				'label'        => esc_html__( 'Redirect After Booking', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => '',
			]
		);

		$this->add_control(
			'success_redirect_url',
			[
				'label'         => esc_html__( 'Redirect URL', 'gather-grove-booking' ),
				'type'          => \Elementor\Controls_Manager::URL,
				'placeholder'   => 'https://example.com/thank-you',
				'show_external' => false,
				'default'       => [
					'url'         => '',
					'is_external' => false,
					'nofollow'    => false,
				],
				'condition'     => [ 'redirect_on_success' => 'yes' ],
			]
		);

		// Per-placement appearance (ADR 0001 payload 3c): Inherit the page brand,
		// the Gather Grove default, or a named palette scoped to this widget.
		$this->gg_register_palette_control(
			array(
				'description' => esc_html__(
					'Inherit the page brand, use the Gather Grove default, or apply a named palette to this booking form.',
					'gather-grove-booking'
				),
			)
		);

		$this->end_controls_section();

		// --- Field Labels --------------------------------------------------------
		$this->start_controls_section(
			'section_labels',
			[
				'label' => esc_html__( 'Field Labels', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
			]
		);

		$this->add_control(
			'label_first_name',
			[
				'label'   => esc_html__( 'First Name Label', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::TEXT,
				'default' => esc_html__( 'First Name', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'label_last_name',
			[
				'label'   => esc_html__( 'Last Name Label', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::TEXT,
				'default' => esc_html__( 'Last Name', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'label_email',
			[
				'label'   => esc_html__( 'Email Label', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::TEXT,
				'default' => esc_html__( 'Email Address', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'label_phone',
			[
				'label'   => esc_html__( 'Phone Label', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::TEXT,
				'default' => esc_html__( 'Phone (optional)', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'label_notes',
			[
				'label'   => esc_html__( 'Notes Label', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::TEXT,
				'default' => esc_html__( 'Notes (optional)', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'submit_button_text',
			[
				'label'   => esc_html__( 'Submit Button Text', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::TEXT,
				'default' => esc_html__( 'Confirm Booking', 'gather-grove-booking' ),
			]
		);

		$this->end_controls_section();

		// --- Editor Preview ------------------------------------------------------
		// Editor-only. The booking form shows different states depending on the
		// viewer + class (the enrollment panel, members-only gate, login gate,
		// or waitlist form). This switcher controls which state the editor
		// canvas renders so studios can style each one — the published page
		// always shows the correct state automatically. NO front-end effect.
		$this->start_controls_section(
			'section_editor_preview',
			[
				'label' => esc_html__( 'Editor Preview', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
			]
		);

		// Sample-state switcher via the shared Kit builder (rule 117). Real-data
		// preview is intentionally NOT offered (with_real_data => false): the form
		// is request-driven — it has no session context in the editor and mounts
		// Stripe Elements via JS — so the 5 sample states are how every state is
		// styled. This widget is the builder's first `with_real_data => false`
		// consumer.
		$this->gg_register_editor_preview_controls(
			[
				'with_real_data' => false,
				'default_state'  => 'form',
				'states'         => [
					'form'       => esc_html__( 'Booking form', 'gather-grove-booking' ),
					'enrollment' => esc_html__( 'Enrollment panel', 'gather-grove-booking' ),
					'members'    => esc_html__( 'Members-only gate', 'gather-grove-booking' ),
					'login'      => esc_html__( 'Login required', 'gather-grove-booking' ),
					'waitlist'   => esc_html__( 'Waitlist (class full)', 'gather-grove-booking' ),
				],
			]
		);

		// Editor-only force-state preview so studios can style the field Focus +
		// button Hover looks without interacting. (No toggle element here → just
		// hover + focus.)
		$this->gg_register_interactive_state_control( [ 'states' => [ 'hover', 'focus' ] ] );

		$this->end_controls_section();
	}

	private function register_style_controls(): void {
		// --- Layout --------------------------------------------------------------
		// Layout owns *positioning* — where things sit, not how they look.
		// v0.7.160 consolidated all alignment here: the whole-form (container)
		// alignment, the per-element alignments (folded in from the former
		// standalone "Element Alignment" section), and the submit button's
		// width. Appearance (colour, typography, borders, shadow, padding)
		// stays in the per-surface sections below. This is the canonical
		// widget Layout model — see rule 117 in src/Elementor/CLAUDE.md.
		$this->start_controls_section(
			'section_layout',
			[
				'label' => esc_html__( 'Layout', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		// Layout — positioning only (rule 117), via the shared Widget Kit builder.
		// BookingForm was the prototype this model was extracted from; every control
		// key / selector / mechanism is preserved verbatim, so the generated CSS and
		// saved studio values are identical to the prior hand-rolled section.
		//
		// Frame (GG Widget Frame standard): Max Width + Alignment. BookingForm's
		// frame is the form card (.gg-booking-booking-form-wrapper), not the bare
		// widget-inner, so it routes its existing form_max_width / form_alignment
		// keys + that selector through the Kit — identical control to every other
		// widget, saved values preserved. Alignment keeps its original blank
		// default (the card sits where its wrapper places it until a studio sets
		// it), so existing forms don't shift.
		$this->gg_register_layout_controls(
			[
				'frame'     => [
					'max_width' => [
						'key'        => 'form_max_width',
						'selector'   => '{{WRAPPER}} .gg-booking-booking-form-wrapper',
						'css'        => 'max-width: {{SIZE}}{{UNIT}};',
						'size_units' => [ 'px', '%' ],
						'range'      => [
							'px' => [ 'min' => 320, 'max' => 1000 ],
							'%'  => [ 'min' => 20, 'max' => 100 ],
						],
					],
					'align'     => [
						'key'     => 'form_alignment',
						'default' => 'center',
					],
				],
				'items'     => [
					[
						'key'      => 'heading_alignment',
						'label'    => esc_html__( 'Form Heading', 'gather-grove-booking' ),
						'selector' => '{{WRAPPER}} .gg-booking-booking-form__title',
						'mode'     => 'text',
					],
					[
						'key'      => 'summary_alignment',
						'label'    => esc_html__( 'Session Summary', 'gather-grove-booking' ),
						'selector' => '{{WRAPPER}} .gg-booking-booking-form__summary',
						'mode'     => 'text',
					],
					[
						'key'      => 'label_alignment',
						'label'    => esc_html__( 'Field Labels', 'gather-grove-booking' ),
						'selector' => '{{WRAPPER}} .gg-booking-booking-form__label',
						'mode'     => 'text',
					],
					[
						'key'         => 'button_alignment',
						'label'       => esc_html__( 'Submit Button', 'gather-grove-booking' ),
						'description' => esc_html__( 'Positions the submit button within the form. Has no visible effect while the button is set to full width.', 'gather-grove-booking' ),
						'selector'    => '{{WRAPPER}} .gg-booking-booking-form__submit',
						'mode'        => 'self',
					],
				],
				'widths'    => [
					[
						'key'      => 'button_width',
						'label'    => esc_html__( 'Submit Button Width', 'gather-grove-booking' ),
						'selector' => '{{WRAPPER}} .gg-booking-booking-form__submit',
						'default'  => 'auto',
					],
				],
			]
		);

		$this->end_controls_section();

		// ── Typography ───────────────────────────────────────────────────────

		// --- Form Container ------------------------------------------------------
		$this->start_controls_section(
			'section_style_form',
			[
				'label' => esc_html__( 'Form Container', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		// Card-chrome controls are PAIRED: `{{WRAPPER}} .gg-booking-booking-form`
		// styles the inline form card; the unscoped `.gg-modal.gg-booking-booking-modal`
		// styles the body-mounted modal dialog so the SAME control skins the
		// modal-host popup (the form's own chrome is stripped inside the modal in
		// CSS — see "Booking form inside GGModal" — so the dialog is the single
		// card). Mirrors the LoginWidget v1.1.62 modal-container model. Padding is
		// intentionally NOT paired (GGModal's body padding governs in-modal, same
		// as Login exposes no modal-padding control).
		$this->add_control(
			'form_background',
			[
				'label'     => esc_html__( 'Background', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-booking-form, .gg-modal.gg-booking-booking-modal' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_responsive_control(
			'form_padding',
			[
				'label'      => esc_html__( 'Form Padding', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', 'em', '%' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-booking-form' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);

		$this->add_responsive_control(
			'form_border_radius',
			[
				'label'      => esc_html__( 'Border Radius', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', '%' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-booking-form' => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
					// On the modal dialog: round the corners AND publish the top
					// corner radii as vars so the header (title + close) + body
					// auto-inset to clear the rounding — the dialog's overflow:hidden
					// would otherwise clip the header chrome at a large radius. See
					// "Booking modal header/body clear the corner radius" in CSS.
					'.gg-modal.gg-booking-booking-modal' => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}}; --gg-bm-radius-tl: {{TOP}}{{UNIT}}; --gg-bm-radius-tr: {{RIGHT}}{{UNIT}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Box_Shadow::get_type(),
			[
				'name'     => 'form_box_shadow',
				'selector' => '{{WRAPPER}} .gg-booking-booking-form, .gg-modal.gg-booking-booking-modal',
			]
		);

		$this->end_controls_section();

		$this->start_controls_section(
			'section_typography',
			[
				'label' => esc_html__( 'Typography', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'typography_title',
				'label'    => esc_html__( 'Titles & Headings', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-booking-form__title',
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'typography_body',
				'label'    => esc_html__( 'Body Text', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-booking-form__field',
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'typography_button',
				'label'    => esc_html__( 'Button Text', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-btn',
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'typography_badge',
				'label'    => esc_html__( 'Badge Text', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-badge',
			]
		);

		$this->end_controls_section();

		// --- Fields --------------------------------------------------------------
		$this->start_controls_section(
			'section_style_fields',
			[
				'label' => esc_html__( 'Fields', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		// Fields — appearance via the shared Field Kit builder. BookingForm is the
		// prototype this builder was extracted from, so prefix 'field' reproduces
		// every prior key + selector verbatim (zero value loss): field_typography,
		// field_background, field_border_color, field_border_radius, field_padding,
		// field_focus_* are all generated below. It gains a Text Color the old
		// hand-rolled section lacked (additive). Labels stay hand-rolled (a
		// distinct element).
		$this->gg_register_field_controls( [
			'prefix'   => 'field',
			'selector' => '{{WRAPPER}} .gg-booking-booking-form__input',
		] );

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'label_typography',
				'label'    => esc_html__( 'Label Typography', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-booking-form__label',
			]
		);

		$this->add_control(
			'label_color',
			[
				'label'     => esc_html__( 'Label Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-booking-form__label' => 'color: {{VALUE}};',
				],
			]
		);

		// (Field Focus state + transition now come from gg_register_field_controls()
		// above — field_focus_heading / _border_color / _background / _box_shadow /
		// _transition keys are generated there, identical to the prior hand-rolled
		// controls.)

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

		// --- Promo Apply Button --------------------------------------------------
		// The inline "Apply" button beside the promo-code field. A Secondary CTA
		// on the Kit (rule 117 — every renderable button gets its own control;
		// this one had none before and just inherited the base secondary look).
		// Ordered BEFORE Submit (outside-in): the promo field + Apply render
		// mid-form, above the Submit button.
		$this->start_controls_section(
			'section_style_promo_apply',
			[
				'label'     => esc_html__( 'Promo Apply Button', 'gather-grove-booking' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => [ 'show_promo_code' => 'yes' ],
			]
		);

		$this->gg_register_button_controls(
			[
				'prefix'   => 'promo_apply',
				'selector' => '{{WRAPPER}} .gg-booking-promo-apply-btn',
				'primary'  => false,
			]
		);

		$this->end_controls_section();

		// --- Submit Button -------------------------------------------------------
		$this->start_controls_section(
			'section_style_submit',
			[
				'label' => esc_html__( 'Submit Button', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		// Submit button — Kit Primary CTA. Migrated from the hand-rolled section:
		// prefix 'submit' reproduces every prior key / selector / tab id verbatim
		// (zero value loss) and gains the editor force-hover pairing. All on the Kit.
		$this->gg_register_button_controls( [
			'prefix'   => 'submit',
			'selector' => '{{WRAPPER}} .gg-booking-booking-form__submit',
			'primary'  => true,
		] );

		// Submit button width lives in the Layout section (consolidated in
		// v0.7.160 — see the note there). This section is now pure appearance.

		$this->end_controls_section();

		// --- Gate Buttons (Members-only / Login) ---------------------------------
		// The membership / login gates replace the form for restricted classes or
		// guest-disabled placements. Their CTAs are <a> buttons, so they use the
		// shared Widget Kit's button builder with is_anchor=true (theme link-color
		// text defense). First consumer of the Kit (src/Elementor/Kit/).
		$this->start_controls_section(
			'section_style_gates',
			[
				'label' => esc_html__( 'Gate Buttons', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		$this->add_control(
			'gate_preview_hint',
			[
				'type'            => \Elementor\Controls_Manager::RAW_HTML,
				'raw'             => esc_html__( 'Styles the buttons on the Members-only and Login gates. To see them while styling, set Content → Editor Preview → "Members-only gate" or "Login required".', 'gather-grove-booking' ),
				'content_classes' => 'elementor-descriptor',
			]
		);

		$this->gg_register_button_controls(
			[
				'prefix'    => 'gate_primary',
				'selector'  => '{{WRAPPER}} .gg-booking-membership-gate__actions .gg-booking-btn--primary',
				'heading'   => esc_html__( 'Primary Button', 'gather-grove-booking' ),
				'primary'   => true,
				'is_anchor' => true,
			]
		);

		$this->gg_register_button_controls(
			[
				'prefix'    => 'gate_secondary',
				'selector'  => '{{WRAPPER}} .gg-booking-membership-gate__actions .gg-booking-btn--secondary',
				'heading'   => esc_html__( 'Secondary Button', 'gather-grove-booking' ),
				'primary'   => false,
				'is_anchor' => true,
			]
		);

		$this->end_controls_section();

		// --- Family Picker -------------------------------------------------------
		
		// Self-contained Style section shared with the appointment widget via the
		// MemberSelectorControls trait.
		$this->gg_register_member_selector_controls();

		// --- Enrollment Panel ----------------------------------------------------
		// Renders only when the resolved session belongs to an enrollment-mode
		// class. Controls let studios restyle the entire course-signup surface
		// (title, price block, CTA button) from the editor — defaults to the
		// CSS-in-stylesheet baseline.
		$this->start_controls_section(
			'section_style_enrollment_panel',
			[
				'label' => esc_html__( 'Enrollment Panel', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		$this->add_control(
			'enrollment_panel_preview_hint',
			[
				'type'            => \Elementor\Controls_Manager::RAW_HTML,
				'raw'             => esc_html__( 'This panel replaces the booking form for enrollment-mode courses. To see it while styling, set Content → Editor Preview → "Enrollment panel".', 'gather-grove-booking' ),
				'content_classes' => 'elementor-descriptor',
			]
		);

		$this->add_control(
			'enrollment_panel_background',
			[
				'label'     => esc_html__( 'Panel Background', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-enrollment-panel' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'enrollment_panel_border_color',
			[
				'label'     => esc_html__( 'Panel Border Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-enrollment-panel' => 'border-color: {{VALUE}};',
				],
			]
		);

		$this->add_responsive_control(
			'enrollment_panel_border_radius',
			[
				'label'      => esc_html__( 'Panel Border Radius', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', '%' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-enrollment-panel' => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);

		$this->add_responsive_control(
			'enrollment_panel_padding',
			[
				'label'      => esc_html__( 'Panel Padding', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', 'em' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-enrollment-panel' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'      => 'enrollment_panel_title_typography',
				'label'     => esc_html__( 'Title Typography', 'gather-grove-booking' ),
				'selector'  => '{{WRAPPER}} .gg-booking-enrollment-panel__title',
				'separator' => 'before',
			]
		);

		$this->add_control(
			'enrollment_panel_title_color',
			[
				'label'     => esc_html__( 'Title Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-enrollment-panel__title' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'enrollment_panel_subtitle_color',
			[
				'label'     => esc_html__( 'Subtitle Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-enrollment-panel__subtitle' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'enrollment_price_background',
			[
				'label'     => esc_html__( 'Price Block Background', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-enrollment-panel__price' => 'background-color: {{VALUE}};',
				],
				'separator' => 'before',
			]
		);

		$this->add_control(
			'enrollment_price_value_color',
			[
				'label'     => esc_html__( 'Price Value Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-enrollment-panel__price-value' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'enrollment_note_background',
			[
				'label'     => esc_html__( 'Open-enrollment Note Background', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-enrollment-panel__note' => 'background-color: {{VALUE}};',
				],
			]
		);

		// CTA button — Kit Primary CTA. Migrated from the hand-rolled Normal/Hover
		// block: prefix 'enrollment_button' reproduces every prior key verbatim
		// (zero value loss) and gains border / box-shadow / transition + force-state.
		$this->gg_register_button_controls( [
			'prefix'   => 'enrollment_button',
			'selector' => '{{WRAPPER}} .gg-booking-enrollment-form__actions .gg-booking-button',
			'heading'  => esc_html__( 'Enroll Button', 'gather-grove-booking' ),
			'primary'  => true,
		] );

		$this->end_controls_section();
	}

	// ---------------------------------------------------------------------------
	// Headless render (Modal Arc, Phase 3a A1b)
	// ---------------------------------------------------------------------------

	// ---------------------------------------------------------------------------
	// Render
	// ---------------------------------------------------------------------------

	/**
	 * Renders through BookingFormRenderer — the same body the shortcode and the REST
	 * fragments use (works without Elementor, 1.252.0).
	 */
	protected function render(): void {
		( new BookingFormRenderer( $this->get_settings_for_display(), (string) $this->get_id() ) )->render();
	}

	// ---------------------------------------------------------------------------
	// Sub-renderers
	// ---------------------------------------------------------------------------

	// ---------------------------------------------------------------------------
	// Data fetching
	// ---------------------------------------------------------------------------

}
