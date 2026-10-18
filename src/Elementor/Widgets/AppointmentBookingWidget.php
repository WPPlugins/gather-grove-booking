<?php
/**
 * Elementor widget — appointment booking for a single service.
 *
 * Two render modes (Modal Arc PR-A2):
 *
 *   - **Modal host** (default for new instances): the widget renders a hidden
 *     marker and the appointment JS listens for the
 *     `gather-grove-booking:open-appointment-modal` event (dispatched by
 *     ServicesShowcaseWidget or a `#book-service=<slug>` deep-link). On the
 *     event it fetches the per-service form from
 *     GET /gather-grove/v1/booking-form?service=<slug>, mounts it in GGModal,
 *     wires Stripe + the slot picker, and on success fires
 *     `gather-grove-booking:appointment-confirmed`.
 *   - **Inline** (legacy / deep-link page): renders the full single-service
 *     flow on the page (service header + date strip → slots → payment → book).
 *     This is exactly the pre-modal-arc behaviour.
 *
 * Mode resolution (rule 147): a widget is a modal host only when
 * `render_mode='modal'` AND no `service_id` is pinned. Every pre-modal-arc
 * instance pinned a service (the widget was inert without one) and predates
 * the render_mode control, so legacy instances always fall through to inline
 * rendering and are never silently turned into an empty shell — no migration
 * needed.
 *
 * All payment + booking logic happens server-side via
 * AppointmentBookingService → BookingService. This widget never touches the
 * DB or payment gateway directly. Guest appointment booking + custom labels +
 * deposit support shipped in Stages 3.D/3.F (Phase 2.2 added the guest path).
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\Widgets;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Elementor\Support\HostWidgetSettings;
use GatherGrove\Core\Elementor\Kit\ButtonControls;
use GatherGrove\Core\Elementor\Kit\EditorPreviewControls;
use GatherGrove\Core\Elementor\Kit\FieldControls;
use GatherGrove\Core\Elementor\Kit\LayoutControls;
use GatherGrove\Core\Elementor\Kit\PaletteControls;
use GatherGrove\Booking\Elementor\Kit\MemberSelectorControls;
use GatherGrove\Booking\Services\AvailabilityService;
use GatherGrove\Booking\Services\BalanceService;
use GatherGrove\Booking\Services\ClientService;
use GatherGrove\Booking\Services\DepositCalculator;
use GatherGrove\Booking\Services\PackageService;
use GatherGrove\Booking\Services\WaiverService;
use GatherGrove\Booking\Utilities\LabelHelper;
use GatherGrove\Booking\Utilities\CurrencyHelper;
use GatherGrove\Booking\Utilities\ServiceDescription;
use GatherGrove\Booking\Utilities\DurationFormatter;

use GatherGrove\Booking\Render\AppointmentBookingRenderer;

final class AppointmentBookingWidget extends \Elementor\Widget_Base {

	use ButtonControls;
	use EditorPreviewControls;
	use FieldControls;
	use LayoutControls;
	use PaletteControls;
	use MemberSelectorControls;

	public function get_name(): string {
		return 'gg_appointment_booking';
	}

	public function get_title(): string {
		return esc_html__( 'Appointment Booking', 'gather-grove-booking' );
	}

	public function get_icon(): string {
		return 'eicon-calendar';
	}

	public function get_categories(): array {
		return [ 'gather-grove-booking' ];
	}

	public function get_keywords(): array {
		return [ 'appointment', 'booking', 'service', 'reservation', 'gather grove' ];
	}

	public function get_script_depends(): array {
		return [ 'gather-grove-booking-core', 'gather-grove-appointment-booking' ];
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
	// Controls
	// -------------------------------------------------------------------

	protected function register_controls(): void {
		$this->register_content_controls();
		$this->register_editor_preview();
		$this->register_layout_style();
		$this->register_container_style();
		$this->register_picker_style();
		$this->register_header_style();
		$this->register_datepicker_style();
		$this->register_slots_style();
		$this->register_book_panel_style();
		$this->gg_register_member_selector_controls();
		$this->register_gates_style();
		$this->register_confirmation_style();
	}

	private function register_content_controls(): void {
		$this->start_controls_section( 'section_content', [
			'label' => esc_html__( 'Service', 'gather-grove-booking' ),
			'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
		] );

		// Display axis (rule 147 redesign). Keeps the `render_mode` key for
		// back-compat (values unchanged: modal | inline).
		$this->add_control( 'render_mode', [
			'label'       => esc_html__( 'Display', 'gather-grove-booking' ),
			'type'        => \Elementor\Controls_Manager::SELECT,
			'default'     => 'modal',
			'options'     => [
				'inline' => esc_html__( 'Inline (on the page)', 'gather-grove-booking' ),
				'modal'  => esc_html__( 'Modal (open in a popup)', 'gather-grove-booking' ),
			],
			'description' => esc_html__( 'Inline renders the booker on the page. Modal renders a "Book" button that opens the booker in a popup (and lets a Services Showcase open it too).', 'gather-grove-booking' ),
		] );

		// Service source axis.
		$this->add_control( 'service_source', [
			'label'       => esc_html__( 'Service Source', 'gather-grove-booking' ),
			'type'        => \Elementor\Controls_Manager::SELECT,
			'default'     => 'pinned',
			'options'     => [
				'pinned'  => esc_html__( 'Pinned (pick one below)', 'gather-grove-booking' ),
				'inherit' => esc_html__( 'Inherit the current service page', 'gather-grove-booking' ),
				'picker'  => esc_html__( 'Let the visitor choose', 'gather-grove-booking' ),
			],
			'description' => esc_html__( 'Pinned: always this service. Inherit: the service whose page this widget sits on. Let the visitor choose: show a service picker (good for a standalone booker with no Services Showcase in front).', 'gather-grove-booking' ),
		] );

		$this->add_control( 'service_id', [
			'label'       => esc_html__( 'Service', 'gather-grove-booking' ),
			'type'        => \Elementor\Controls_Manager::SELECT,
			'options'     => $this->get_service_options(),
			'default'     => '',
			'condition'   => [ 'service_source' => 'pinned' ],
		] );

		// Picker config (used by the A2 picker branch; present now so the model
		// is whole and saved values survive).
		$this->add_control( 'picker_source', [
			'label'     => esc_html__( 'Picker: Which Services', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::SELECT,
			'default'   => 'all',
			'options'   => [
				'all'        => esc_html__( 'All published', 'gather-grove-booking' ),
				'handpicked' => esc_html__( 'Hand-picked', 'gather-grove-booking' ),
			],
			'condition' => [ 'service_source' => 'picker' ],
		] );

		$this->add_control( 'picker_handpicked_ids', [
			'label'       => esc_html__( 'Pick Services', 'gather-grove-booking' ),
			'type'        => \Elementor\Controls_Manager::SELECT2,
			'multiple'    => true,
			'options'     => $this->get_service_options(),
			'label_block' => true,
			'condition'   => [ 'service_source' => 'picker', 'picker_source' => 'handpicked' ],
		] );

		// Date view axis (modern day-strip vs Calendly-style month calendar).
		$this->add_control( 'date_view', [
			'label'       => esc_html__( 'Date Picker Style', 'gather-grove-booking' ),
			'type'        => \Elementor\Controls_Manager::SELECT,
			'default'     => 'strip',
			'options'     => [
				'strip'    => esc_html__( 'Day strip (modern)', 'gather-grove-booking' ),
				'calendar' => esc_html__( 'Calendar (month grid)', 'gather-grove-booking' ),
			],
			'description' => esc_html__( 'How visitors pick a date. Day strip is a horizontal scroller; Calendar is a month grid (Calendly-style).', 'gather-grove-booking' ),
		] );

		// Calendar can feel cramped on phones; default to the easier-to-tap day
		// strip there. Off keeps the month grid on every screen (responsive).
		$this->add_control( 'calendar_mobile_fallback', [
			'label'        => esc_html__( 'Mobile Fallback', 'gather-grove-booking' ),
			'type'         => \Elementor\Controls_Manager::SWITCHER,
			'label_on'     => esc_html__( 'Day strip', 'gather-grove-booking' ),
			'label_off'    => esc_html__( 'Calendar', 'gather-grove-booking' ),
			'default'      => 'yes',
			'condition'    => [ 'date_view' => 'calendar' ],
			'description'  => esc_html__( 'On phones (≤767px), fall back to the horizontal day strip instead of the month grid. Turn off to keep the calendar on every screen.', 'gather-grove-booking' ),
		] );

		// Side-by-side (Calendly-style: month left, times right) vs stacked.
		$this->add_control( 'calendar_layout', [
			'label'       => esc_html__( 'Calendar Layout', 'gather-grove-booking' ),
			'type'        => \Elementor\Controls_Manager::SELECT,
			'default'     => 'split',
			'options'     => [
				'split'   => esc_html__( 'Side by side (calendar + times)', 'gather-grove-booking' ),
				'stacked' => esc_html__( 'Stacked (calendar above times)', 'gather-grove-booking' ),
			],
			'condition'   => [ 'date_view' => 'calendar' ],
			'description' => esc_html__( 'Side by side puts the month on the left and available times on the right (stacks on phones). Stacked shows times below the calendar.', 'gather-grove-booking' ),
		] );

		$this->add_control( 'days_ahead', [
			'label'       => esc_html__( 'Days Ahead', 'gather-grove-booking' ),
			'type'        => \Elementor\Controls_Manager::NUMBER,
			'min'         => 1,
			'max'         => 60,
			'default'     => 14,
			'description' => esc_html__( 'How many days of dates to show. The service\'s own Booking Window (on the service) still decides how far ahead people can book; this can only show fewer days.', 'gather-grove-booking' ),
		] );

		$this->add_control( 'show_service_title', [
			'label'        => esc_html__( 'Show Service Title', 'gather-grove-booking' ),
			'type'         => \Elementor\Controls_Manager::SWITCHER,
			'default'      => 'yes',
		] );

		$this->add_control( 'show_service_description', [
			'label'        => esc_html__( 'Show Service Description', 'gather-grove-booking' ),
			'type'         => \Elementor\Controls_Manager::SWITCHER,
			'default'      => 'yes',
		] );

		$this->add_control( 'show_price', [
			'label'   => esc_html__( 'Show Price', 'gather-grove-booking' ),
			'type'    => \Elementor\Controls_Manager::SWITCHER,
			'default' => 'yes',
		] );

		$this->add_control( 'show_duration', [
			'label'   => esc_html__( 'Show Duration', 'gather-grove-booking' ),
			'type'    => \Elementor\Controls_Manager::SWITCHER,
			'default' => 'yes',
		] );

		// Promo codes (#181). Mirrors the booking form's show_promo_code toggle.
		// Even when on, the row renders only if at least one active code can
		// apply to appointments — studios without codes never see an empty field.
		$this->add_control( 'show_promo_code', [
			'label'       => esc_html__( 'Show Promo Code Field', 'gather-grove-booking' ),
			'type'        => \Elementor\Controls_Manager::SWITCHER,
			'default'     => 'yes',
			'description' => esc_html__( 'Shown only when an active promo code applies to appointments.', 'gather-grove-booking' ),
		] );

		
		// for a logged-in client of a studio with the feature unlocked; this toggle
		// hides it for studios that never do family bookings. Style controls live
		
		// code does not exist in the free build (wp.org Round 9).
		

		// Modal trigger label (the button that opens the popup).
		$this->add_control( 'modal_button_label', [
			'label'       => esc_html__( 'Popup Button Label', 'gather-grove-booking' ),
			'type'        => \Elementor\Controls_Manager::TEXT,
			'default'     => '',
			'placeholder' => esc_html__( 'Book Appointment', 'gather-grove-booking' ),
			'condition'   => [ 'render_mode' => 'modal' ],
			'description' => esc_html__( 'Text on the button that opens the popup. Blank uses "Book {service_label_singular}".', 'gather-grove-booking' ),
		] );

		$this->add_control( 'book_button_label', [
			'label'       => esc_html__( 'Book Button Label', 'gather-grove-booking' ),
			'type'        => \Elementor\Controls_Manager::TEXT,
			'default'     => '',
			'placeholder' => esc_html__( 'Book Appointment', 'gather-grove-booking' ),
			'description' => esc_html__( 'Inside the form. Leave blank to use "Book {service_label_singular}" from your Custom Labels (rule 124/127).', 'gather-grove-booking' ),
		] );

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
	}

	private function register_editor_preview(): void {
		$this->start_controls_section( 'section_editor_preview', [
			'label' => esc_html__( 'Editor Preview', 'gather-grove-booking' ),
			'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
		] );

		$this->gg_register_editor_preview_controls( [
			'states'                => [
				'flow'       => esc_html__( 'Booking flow', 'gather-grove-booking' ),
				'login'      => esc_html__( 'Login gate', 'gather-grove-booking' ),
				'membership' => esc_html__( 'Membership gate', 'gather-grove-booking' ),
				'waiver'     => esc_html__( 'Waiver gate', 'gather-grove-booking' ),
				'guest'      => esc_html__( 'Guest checkout', 'gather-grove-booking' ),
				'confirmed'  => esc_html__( 'Booking confirmed', 'gather-grove-booking' ),
			],
			'default_state'         => 'flow',
			'real_data_description' => esc_html__( 'Sample data shows a styleable placeholder for whichever state you pick below. Real data renders the pinned service\'s actual inline form in the editor (pick a Service + Inline mode above). No effect on the live page. In Modal display the "Booking flow" state shows the popup trigger button; pick any other state to preview + style that gate / form state.', 'gather-grove-booking' ),
		] );

		// Date-picker preview override (editor-only). "Match settings" follows the
		// live Date Picker Style + Calendar Layout; the others force a surface so
		// studios can style the day strip (e.g. the mobile fallback) even when the
		// live setting is calendar, without flipping the real control. No effect
		// on the published page. Only meaningful in the date-bearing flow / guest
		// states (the gates have no date picker).
		$this->add_control( 'preview_date_picker', [
			'label'       => esc_html__( 'Preview: Date Picker', 'gather-grove-booking' ),
			'type'        => \Elementor\Controls_Manager::SELECT,
			'default'     => 'match',
			'options'     => [
				'match'    => esc_html__( 'Match settings', 'gather-grove-booking' ),
				'strip'    => esc_html__( 'Day strip', 'gather-grove-booking' ),
				'calendar' => esc_html__( 'Calendar (month grid)', 'gather-grove-booking' ),
			],
			'description' => esc_html__( 'Editor only — which date picker the sample preview shows. "Match settings" follows your Date Picker Style above; the others let you style the day strip or calendar regardless of the live setting.', 'gather-grove-booking' ),
		] );

		// Editor-only force-state preview: Hover (book button), Focus (inputs),
		// Selected (the active date / time-slot toggle). The placeholder adds the
		// returned gg-force-* class to its inner root.
		$this->gg_register_interactive_state_control( [ 'states' => [ 'hover', 'focus', 'selected' ] ] );

		$this->end_controls_section();
	}

	private function register_layout_style(): void {
		$this->start_controls_section( 'section_style_layout', [
			'label' => esc_html__( 'Layout', 'gather-grove-booking' ),
			'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
		] );

		// Scope note: per-widget Style controls reach the INLINE form, the editor
		// placeholder, AND the modal popup. The popup is body-mounted in the
		// shared GGModal, but it now carries this widget's Elementor element-id
		// class (data-gg-style-scope → GGModal panelClass), so the per-instance
		// Style CSS resolves on it too — true per-widget WYSIWYG.
		$this->add_control( 'layout_scope_note', [
			'type'            => \Elementor\Controls_Manager::RAW_HTML,
			'raw'             => esc_html__( 'These controls style the form on this page — both the inline form and the appointment popup (Modal host mode). The popup matches this widget’s settings.', 'gather-grove-booking' ),
			'content_classes' => 'elementor-descriptor',
		] );

		// Frame (GG Widget Frame standard): Max Width + Alignment via the shared
		// Kit builder. Appointment's .gg-booking-appointment-widget is a co-class
		// on its widget-inner, so it IS the frame; it routes its existing
		// content_max_width / widget_alignment keys + 720px default through the
		// Kit — the same control every widget shows, saved values preserved. The
		// master Content Alignment below (an item) stays separate: frame Alignment
		// moves the block, Content Alignment aligns what's inside it.
		$this->gg_register_layout_controls( [
			'frame'     => [
				'max_width' => [
					'key'        => 'content_max_width',
					'selector'   => '{{WRAPPER}} .gg-booking-appointment-widget',
					'css'        => 'max-width: {{SIZE}}{{UNIT}};',
					'size_units' => [ 'px', '%' ],
					'range'      => [
						'px' => [ 'min' => 320, 'max' => 1200 ],
						'%'  => [ 'min' => 20, 'max' => 100 ],
					],
					'default'    => [ 'unit' => 'px', 'size' => 720 ],
				],
				'align'     => [
					'key'     => 'widget_alignment',
					'default' => 'center',
				],
			],
			'items'     => [
				// Master Content Alignment (Kit protocol — cascades to ALL content
				// via one compound rule: text-align for the header text + CSS vars
				// the flex meta row and the capped-width calendar read). The
				// per-element controls below override it. Default center.
				[
					'key'         => 'content_alignment',
					'label'       => esc_html__( 'Content Alignment', 'gather-grove-booking' ),
					'selector'    => '{{WRAPPER}} .gg-booking-appointment-widget',
					'mode'        => 'text',
					'default'     => 'center',
					'dictionary'  => [
						'left'   => 'text-align: left; --gg-appt-meta-justify: flex-start; --gg-appt-cal-ml: 0; --gg-appt-cal-mr: auto;',
						'center' => 'text-align: center; --gg-appt-meta-justify: center; --gg-appt-cal-ml: auto; --gg-appt-cal-mr: auto;',
						'right'  => 'text-align: right; --gg-appt-meta-justify: flex-end; --gg-appt-cal-ml: auto; --gg-appt-cal-mr: 0;',
					],
					'description' => esc_html__( 'Master alignment for all content. The per-element controls below override it.', 'gather-grove-booking' ),
				],
				[
					'key'       => 'title_alignment',
					'label'     => esc_html__( 'Title', 'gather-grove-booking' ),
					'selector'  => '{{WRAPPER}} .gg-booking-appointment-title',
					'mode'      => 'text',
					'condition' => [ 'show_service_title' => 'yes' ],
				],
				[
					'key'       => 'description_alignment',
					'label'     => esc_html__( 'Description', 'gather-grove-booking' ),
					'selector'  => '{{WRAPPER}} .gg-booking-appointment-description',
					'mode'      => 'text',
					'condition' => [ 'show_service_description' => 'yes' ],
				],
				[
					'key'      => 'meta_alignment',
					'label'    => esc_html__( 'Meta (price / duration)', 'gather-grove-booking' ),
					'selector' => '{{WRAPPER}} .gg-booking-appointment-meta',
					'mode'     => 'justify',
				],
				// Centre/left/right the capped-width month grid. Dictionary sets
				// only margin-left/right (auto) so the calendar's bottom spacing is
				// preserved; overrides the master's cal vars. Calendar-only (the
				// day strip has no max width). Most useful in stacked mode.
				[
					'key'        => 'calendar_alignment',
					'label'      => esc_html__( 'Calendar', 'gather-grove-booking' ),
					'selector'   => '{{WRAPPER}} .gg-booking-appointment-calendar',
					'mode'       => 'text',
					'dictionary' => [
						'left'   => 'margin-left: 0; margin-right: auto;',
						'center' => 'margin-left: auto; margin-right: auto;',
						'right'  => 'margin-left: auto; margin-right: 0;',
					],
					'condition'  => [ 'date_view' => 'calendar' ],
				],
				// The booking card is insulated to left-aligned by default (it's a
				// form); this overrides that to follow the master or a custom value.
				[
					'key'         => 'book_panel_alignment',
					'label'       => esc_html__( 'Book Panel', 'gather-grove-booking' ),
					'selector'    => '{{WRAPPER}} .gg-booking-appointment-book-panel',
					'mode'        => 'text',
					'description' => esc_html__( 'The booking card text (Selected slot, labels). Defaults to left like a form; set to center/right to match a centered layout.', 'gather-grove-booking' ),
				],
			],
		] );

		$this->end_controls_section();
	}

	private function register_container_style(): void {
		$this->start_controls_section( 'section_style_container', [
			'label' => esc_html__( 'Container', 'gather-grove-booking' ),
			'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
		] );

		$this->add_control( 'container_note', [
			'type'            => \Elementor\Controls_Manager::RAW_HTML,
			'raw'             => esc_html__( 'Optional card frame around the whole form. Leave blank for the default frameless look.', 'gather-grove-booking' ),
			'content_classes' => 'elementor-descriptor',
		] );

		// Card-chrome controls are PAIRED: `{{WRAPPER}} .gg-booking-appointment-widget`
		// styles the inline widget card; the unscoped `.gg-modal.gg-booking-appointment-modal`
		// styles the body-mounted modal dialog so the SAME control skins the
		// modal-host popup (the widget's own chrome is stripped inside the modal in
		// CSS — see "Appointment widget inside GGModal" — so the dialog is the single
		// card). Mirrors the LoginWidget v1.1.62 modal-container model. Padding is
		// intentionally NOT paired (GGModal's body padding governs in-modal).
		$this->add_control( 'container_bg', [
			'label'     => esc_html__( 'Background', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::COLOR,
			'selectors' => [ '{{WRAPPER}} .gg-booking-appointment-widget, .gg-modal.gg-booking-appointment-modal' => 'background-color: {{VALUE}};' ],
		] );

		$this->add_group_control( \Elementor\Group_Control_Border::get_type(), [
			'name'     => 'container_border',
			'selector' => '{{WRAPPER}} .gg-booking-appointment-widget, .gg-modal.gg-booking-appointment-modal',
		] );

		$this->add_responsive_control( 'container_radius', [
			'label'      => esc_html__( 'Border Radius', 'gather-grove-booking' ),
			'type'       => \Elementor\Controls_Manager::SLIDER,
			'size_units' => [ 'px', '%' ],
			'range'      => [ 'px' => [ 'min' => 0, 'max' => 40 ] ],
			'selectors'  => [
				'{{WRAPPER}} .gg-booking-appointment-widget' => 'border-radius: {{SIZE}}{{UNIT}};',
				// On the modal dialog: round the corners AND publish the radius as a
				// var so the header (title + close) + body auto-inset to clear the
				// rounding (the dialog's overflow:hidden would otherwise clip the
				// header chrome at a large radius). See the matching CSS rule.
				'.gg-modal.gg-booking-appointment-modal' => 'border-radius: {{SIZE}}{{UNIT}}; --gg-am-radius: {{SIZE}}{{UNIT}};',
			],
		] );

		$this->add_responsive_control( 'container_padding', [
			'label'      => esc_html__( 'Padding', 'gather-grove-booking' ),
			'type'       => \Elementor\Controls_Manager::DIMENSIONS,
			'size_units' => [ 'px', 'rem' ],
			'selectors'  => [
				'{{WRAPPER}} .gg-booking-appointment-widget' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
			],
		] );

		$this->add_group_control( \Elementor\Group_Control_Box_Shadow::get_type(), [
			'name'     => 'container_shadow',
			'selector' => '{{WRAPPER}} .gg-booking-appointment-widget, .gg-modal.gg-booking-appointment-modal',
		] );

		$this->end_controls_section();
	}

	/**
	 * Service Picker (A2) — styles the inline picker dropdown + label (only shown
	 * when Service Source = picker). Reaches the inline picker; the modal-cloned
	 * picker inherits global styles (same scope note as the modal form). Outside-in:
	 * the picker renders at the top, so this section sits right after Container.
	 */
	private function register_picker_style(): void {
		$this->start_controls_section( 'section_style_picker', [
			'label'     => esc_html__( 'Service Picker', 'gather-grove-booking' ),
			'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
			'condition' => [ 'service_source' => 'picker' ],
		] );

		$this->add_control( 'picker_note', [
			'type'            => \Elementor\Controls_Manager::RAW_HTML,
			'raw'             => esc_html__( 'The "choose a service" dropdown (Service Source = Let the visitor choose). The chosen service\'s form loads below it.', 'gather-grove-booking' ),
			'content_classes' => 'elementor-descriptor',
		] );

		// Label.
		$this->add_control( 'picker_label_color', [
			'label'     => esc_html__( 'Label Color', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::COLOR,
			'selectors' => [ '{{WRAPPER}} .gg-booking-appointment-picker-label' => 'color: {{VALUE}};' ],
		] );
		$this->add_group_control( \Elementor\Group_Control_Typography::get_type(), [
			'name'     => 'picker_label_typography',
			'selector' => '{{WRAPPER}} .gg-booking-appointment-picker-label',
		] );

		// Dropdown.
		$this->add_control( 'heading_picker_dropdown', [
			'label'     => esc_html__( 'Dropdown', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::HEADING,
			'separator' => 'before',
		] );
		$this->add_control( 'picker_select_text_color', [
			'label'     => esc_html__( 'Text Color', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::COLOR,
			'selectors' => [ '{{WRAPPER}} .gg-booking-appointment-picker-select' => 'color: {{VALUE}};' ],
		] );
		$this->add_control( 'picker_select_bg', [
			'label'     => esc_html__( 'Background', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::COLOR,
			'selectors' => [ '{{WRAPPER}} .gg-booking-appointment-picker-select' => 'background-color: {{VALUE}};' ],
		] );
		$this->add_group_control( \Elementor\Group_Control_Border::get_type(), [
			'name'     => 'picker_select_border',
			'selector' => '{{WRAPPER}} .gg-booking-appointment-picker-select',
		] );
		$this->add_responsive_control( 'picker_select_radius', [
			'label'      => esc_html__( 'Border Radius', 'gather-grove-booking' ),
			'type'       => \Elementor\Controls_Manager::SLIDER,
			'size_units' => [ 'px' ],
			'range'      => [ 'px' => [ 'min' => 0, 'max' => 24 ] ],
			'selectors'  => [ '{{WRAPPER}} .gg-booking-appointment-picker-select' => 'border-radius: {{SIZE}}{{UNIT}};' ],
		] );

		$this->end_controls_section();
	}

	private function register_header_style(): void {
		$this->start_controls_section( 'section_style_header', [
			'label' => esc_html__( 'Service Header', 'gather-grove-booking' ),
			'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
		] );

		// Title.
		$this->add_control( 'heading_title', [
			'label'     => esc_html__( 'Title', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::HEADING,
			'condition' => [ 'show_service_title' => 'yes' ],
		] );
		$this->add_control( 'title_color', [
			'label'     => esc_html__( 'Color', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::COLOR,
			'selectors' => [ '{{WRAPPER}} .gg-booking-appointment-title' => 'color: {{VALUE}};' ],
			'condition' => [ 'show_service_title' => 'yes' ],
		] );
		$this->add_group_control( \Elementor\Group_Control_Typography::get_type(), [
			'name'      => 'title_typography',
			'selector'  => '{{WRAPPER}} .gg-booking-appointment-title',
			'condition' => [ 'show_service_title' => 'yes' ],
		] );

		// Description.
		$this->add_control( 'heading_description', [
			'label'     => esc_html__( 'Description', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::HEADING,
			'separator' => 'before',
			'condition' => [ 'show_service_description' => 'yes' ],
		] );
		$this->add_control( 'description_color', [
			'label'     => esc_html__( 'Color', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::COLOR,
			'selectors' => [ '{{WRAPPER}} .gg-booking-appointment-description' => 'color: {{VALUE}};' ],
			'condition' => [ 'show_service_description' => 'yes' ],
		] );
		$this->add_group_control( \Elementor\Group_Control_Typography::get_type(), [
			'name'      => 'description_typography',
			'selector'  => '{{WRAPPER}} .gg-booking-appointment-description',
			'condition' => [ 'show_service_description' => 'yes' ],
		] );

		// Price.
		$this->add_control( 'heading_price', [
			'label'     => esc_html__( 'Price', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::HEADING,
			'separator' => 'before',
			'condition' => [ 'show_price' => 'yes' ],
		] );
		$this->add_control( 'price_color', [
			'label'     => esc_html__( 'Color', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::COLOR,
			'selectors' => [ '{{WRAPPER}} .gg-booking-appointment-price' => 'color: {{VALUE}};' ],
			'condition' => [ 'show_price' => 'yes' ],
		] );
		$this->add_group_control( \Elementor\Group_Control_Typography::get_type(), [
			'name'      => 'price_typography',
			'selector'  => '{{WRAPPER}} .gg-booking-appointment-price',
			'condition' => [ 'show_price' => 'yes' ],
		] );

		// Duration.
		$this->add_control( 'heading_duration', [
			'label'     => esc_html__( 'Duration', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::HEADING,
			'separator' => 'before',
			'condition' => [ 'show_duration' => 'yes' ],
		] );
		$this->add_control( 'duration_color', [
			'label'     => esc_html__( 'Color', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::COLOR,
			'selectors' => [ '{{WRAPPER}} .gg-booking-appointment-duration' => 'color: {{VALUE}};' ],
			'condition' => [ 'show_duration' => 'yes' ],
		] );
		$this->add_group_control( \Elementor\Group_Control_Typography::get_type(), [
			'name'      => 'duration_typography',
			'selector'  => '{{WRAPPER}} .gg-booking-appointment-duration',
			'condition' => [ 'show_duration' => 'yes' ],
		] );

		$this->end_controls_section();
	}

	private function register_datepicker_style(): void {
		$this->start_controls_section( 'section_style_datepicker', [
			'label' => esc_html__( 'Date Picker', 'gather-grove-booking' ),
			'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
		] );

		// Day Button is shared by BOTH surfaces (the strip days + the calendar
		// cells reuse `.gg-booking-appointment-day`), so its Kit controls below
		// style both. These two are the strip-only chrome (the strip is the
		// mobile fallback in calendar mode, so they stay unconditioned).
		$this->add_control( 'heading_strip', [
			'label' => esc_html__( 'Day Strip', 'gather-grove-booking' ),
			'type'  => \Elementor\Controls_Manager::HEADING,
		] );

		$this->add_responsive_control( 'datestrip_gap', [
			'label'      => esc_html__( 'Day Spacing', 'gather-grove-booking' ),
			'type'       => \Elementor\Controls_Manager::SLIDER,
			'size_units' => [ 'px' ],
			'range'      => [ 'px' => [ 'min' => 0, 'max' => 40 ] ],
			'selectors'  => [ '{{WRAPPER}} .gg-booking-appointment-date-strip' => 'gap: {{SIZE}}{{UNIT}};' ],
		] );

		$this->add_control( 'datestrip_divider_color', [
			'label'     => esc_html__( 'Divider Color', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::COLOR,
			'selectors' => [ '{{WRAPPER}} .gg-booking-appointment-date-strip' => 'border-bottom-color: {{VALUE}};' ],
		] );

		// Day button — Toggle/Selectable (rule 117). Normal/Hover/Selected
		// (`.is-active`). Typography off here: the day-name + day-date spans get
		// their own type controls below.
		$this->gg_register_button_controls( [
			'prefix'            => 'day',
			'heading'           => esc_html__( 'Day Button', 'gather-grove-booking' ),
			'selector'          => '{{WRAPPER}} .gg-booking-appointment-day',
			'selected_selector' => '{{WRAPPER}} .gg-booking-appointment-day.is-active',
			'selected_label'    => esc_html__( 'Selected', 'gather-grove-booking' ),
			'primary'           => true,
			'with_selected'     => true,
			'with_border'       => true,
			'with_typography'   => false,
		] );

		$this->add_control( 'heading_day_name', [
			'label'     => esc_html__( 'Day Name', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::HEADING,
			'separator' => 'before',
		] );
		$this->add_group_control( \Elementor\Group_Control_Typography::get_type(), [
			'name'     => 'day_name_typography',
			'selector' => '{{WRAPPER}} .gg-booking-appointment-day-name',
		] );

		$this->add_control( 'heading_day_date', [
			'label'     => esc_html__( 'Day Date', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::HEADING,
			'separator' => 'before',
		] );
		$this->add_group_control( \Elementor\Group_Control_Typography::get_type(), [
			'name'     => 'day_date_typography',
			'selector' => '{{WRAPPER}} .gg-booking-appointment-day-date',
		] );

		// --- Calendar chrome (month grid only; the day cells themselves use the
		// shared Day Button Kit above). Conditioned on the live calendar mode. ---
		$this->add_control( 'heading_calendar', [
			'label'     => esc_html__( 'Calendar', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::HEADING,
			'separator' => 'before',
			'condition' => [ 'date_view' => 'calendar' ],
		] );

		$this->add_responsive_control( 'calendar_gap', [
			'label'      => esc_html__( 'Day Spacing', 'gather-grove-booking' ),
			'type'       => \Elementor\Controls_Manager::SLIDER,
			'size_units' => [ 'px' ],
			'range'      => [ 'px' => [ 'min' => 0, 'max' => 16 ] ],
			'selectors'  => [
				'{{WRAPPER}} .gg-booking-appointment-cal-weekdays' => 'gap: {{SIZE}}{{UNIT}};',
				'{{WRAPPER}} .gg-booking-appointment-cal-grid'     => 'gap: {{SIZE}}{{UNIT}};',
			],
			'condition'  => [ 'date_view' => 'calendar' ],
		] );

		// Month title.
		$this->add_control( 'cal_title_color', [
			'label'     => esc_html__( 'Month Title Color', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::COLOR,
			'selectors' => [ '{{WRAPPER}} .gg-booking-appointment-cal-title' => 'color: {{VALUE}};' ],
			'condition' => [ 'date_view' => 'calendar' ],
		] );
		$this->add_group_control( \Elementor\Group_Control_Typography::get_type(), [
			'name'      => 'cal_title_typography',
			'selector'  => '{{WRAPPER}} .gg-booking-appointment-cal-title',
			'condition' => [ 'date_view' => 'calendar' ],
		] );

		// Weekday labels.
		$this->add_control( 'cal_weekday_color', [
			'label'     => esc_html__( 'Weekday Label Color', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::COLOR,
			'selectors' => [ '{{WRAPPER}} .gg-booking-appointment-cal-weekday' => 'color: {{VALUE}};' ],
			'condition' => [ 'date_view' => 'calendar' ],
		] );
		$this->add_group_control( \Elementor\Group_Control_Typography::get_type(), [
			'name'      => 'cal_weekday_typography',
			'selector'  => '{{WRAPPER}} .gg-booking-appointment-cal-weekday',
			'condition' => [ 'date_view' => 'calendar' ],
		] );

		// Unavailable (greyed) days.
		$this->add_control( 'cal_muted_color', [
			'label'     => esc_html__( 'Unavailable Day Color', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::COLOR,
			'selectors' => [ '{{WRAPPER}} .gg-booking-appointment-cal-day--muted' => 'color: {{VALUE}}; opacity: 1;' ],
			'condition' => [ 'date_view' => 'calendar' ],
		] );

		// Month nav buttons (‹ ›). Scoped to the calendar so they beat the editor
		// atomic <button> baseline (rule 117 — body-mounted/bare-button gotcha).
		$this->add_control( 'heading_cal_nav', [
			'label'     => esc_html__( 'Month Nav Buttons', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::HEADING,
			'separator' => 'before',
			'condition' => [ 'date_view' => 'calendar' ],
		] );
		$this->add_responsive_control( 'cal_nav_size', [
			'label'      => esc_html__( 'Arrow Size', 'gather-grove-booking' ),
			'type'       => \Elementor\Controls_Manager::SLIDER,
			'size_units' => [ 'px', 'em' ],
			'range'      => [
				'px' => [ 'min' => 10, 'max' => 32 ],
				'em' => [ 'min' => 0.5, 'max' => 3, 'step' => 0.1 ],
			],
			'selectors'  => [ '{{WRAPPER}} .gg-booking-appointment-cal-nav' => 'font-size: {{SIZE}}{{UNIT}};' ],
			'condition'  => [ 'date_view' => 'calendar' ],
		] );
		$this->add_responsive_control( 'cal_nav_radius', [
			'label'      => esc_html__( 'Border Radius', 'gather-grove-booking' ),
			'type'       => \Elementor\Controls_Manager::SLIDER,
			'size_units' => [ 'px', '%' ],
			'range'      => [ 'px' => [ 'min' => 0, 'max' => 40 ] ],
			'selectors'  => [ '{{WRAPPER}} .gg-booking-appointment-cal-nav' => 'border-radius: {{SIZE}}{{UNIT}};' ],
			'condition'  => [ 'date_view' => 'calendar' ],
		] );
		$this->add_group_control( \Elementor\Group_Control_Border::get_type(), [
			'name'      => 'cal_nav_border',
			'selector'  => '{{WRAPPER}} .gg-booking-appointment-cal-nav',
			'condition' => [ 'date_view' => 'calendar' ],
		] );
		$this->add_control( 'cal_nav_color', [
			'label'     => esc_html__( 'Arrow Color', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::COLOR,
			// Sets the var the base + hover both read, so a studio colour holds
			// in both states (and beats the Kit's white button:hover glyph).
			'selectors' => [ '{{WRAPPER}} .gg-booking-appointment-cal-nav' => '--gg-cal-nav-color: {{VALUE}};' ],
			'condition' => [ 'date_view' => 'calendar' ],
		] );
		$this->add_control( 'cal_nav_bg', [
			'label'     => esc_html__( 'Background', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::COLOR,
			'selectors' => [ '{{WRAPPER}} .gg-booking-appointment-cal-nav' => 'background-color: {{VALUE}};' ],
			'condition' => [ 'date_view' => 'calendar' ],
		] );
		$this->add_control( 'cal_nav_hover_bg', [
			'label'     => esc_html__( 'Hover Background', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::COLOR,
			'selectors' => [ '{{WRAPPER}} .gg-booking-appointment-cal-nav:hover:not(:disabled)' => 'background-color: {{VALUE}};' ],
			'condition' => [ 'date_view' => 'calendar' ],
		] );

		$this->end_controls_section();
	}

	private function register_slots_style(): void {
		$this->start_controls_section( 'section_style_slots', [
			'label' => esc_html__( 'Time Slots', 'gather-grove-booking' ),
			'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
		] );

		$this->add_responsive_control( 'slot_gap', [
			'label'      => esc_html__( 'Slot Spacing', 'gather-grove-booking' ),
			'type'       => \Elementor\Controls_Manager::SLIDER,
			'size_units' => [ 'px' ],
			'range'      => [ 'px' => [ 'min' => 0, 'max' => 32 ] ],
			'selectors'  => [ '{{WRAPPER}} .gg-booking-appointment-slot-grid' => 'gap: {{SIZE}}{{UNIT}};' ],
		] );

		$this->add_responsive_control( 'slot_min_width', [
			'label'      => esc_html__( 'Min Slot Width', 'gather-grove-booking' ),
			'type'       => \Elementor\Controls_Manager::SLIDER,
			'size_units' => [ 'px' ],
			'range'      => [ 'px' => [ 'min' => 80, 'max' => 280 ] ],
			'default'    => [ 'unit' => 'px', 'size' => 140 ],
			'selectors'  => [ '{{WRAPPER}} .gg-booking-appointment-slot-grid' => 'grid-template-columns: repeat( auto-fill, minmax( {{SIZE}}{{UNIT}}, 1fr ) );' ],
		] );

		// Slot button — Toggle/Selectable (rule 117). Normal/Hover/Selected
		// (`.is-selected`). Typography on (the time text is direct).
		$this->gg_register_button_controls( [
			'prefix'            => 'slot',
			'heading'           => esc_html__( 'Slot Button', 'gather-grove-booking' ),
			'selector'          => '{{WRAPPER}} .gg-booking-appointment-slot',
			'selected_selector' => '{{WRAPPER}} .gg-booking-appointment-slot.is-selected',
			'selected_label'    => esc_html__( 'Selected', 'gather-grove-booking' ),
			'primary'           => true,
			'with_selected'     => true,
			'with_border'       => true,
		] );

		$this->add_control( 'heading_slot_status', [
			'label'     => esc_html__( 'Status Text', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::HEADING,
			'separator' => 'before',
		] );
		$this->add_control( 'slot_status_color', [
			'label'     => esc_html__( 'Color', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::COLOR,
			'selectors' => [ '{{WRAPPER}} .gg-booking-appointment-slot-status' => 'color: {{VALUE}};' ],
		] );
		$this->add_group_control( \Elementor\Group_Control_Typography::get_type(), [
			'name'     => 'slot_status_typography',
			'selector' => '{{WRAPPER}} .gg-booking-appointment-slot-status',
		] );

		$this->end_controls_section();
	}

	/**
	 * Book Panel — the booking card revealed after a slot is picked (v1.1.48).
	 * Outside-in: sits after Time Slots (its render position). Styles the card
	 * frame, the Selected-slot line, the field labels, the inputs, and the Book
	 * button (Kit Primary). Alignment is in Layout (the Book Panel item) — this
	 * section owns appearance only (rule 117). All selectors are {{WRAPPER}}-
	 * scoped, so they reach the inline form but not the body-mounted modal popup
	 * (which inherits global brand styles — see the Layout scope note).
	 */
	private function register_book_panel_style(): void {
		$this->start_controls_section( 'section_style_book_panel', [
			'label' => esc_html__( 'Book Panel', 'gather-grove-booking' ),
			'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
		] );

		$this->add_control( 'book_panel_note', [
			'type'            => \Elementor\Controls_Manager::RAW_HTML,
			'raw'             => esc_html__( 'The booking card that appears once a time slot is picked (payment, notes, and the Book button).', 'gather-grove-booking' ),
			'content_classes' => 'elementor-descriptor',
		] );

		// Card frame.
		$this->add_control( 'book_panel_bg', [
			'label'     => esc_html__( 'Background', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::COLOR,
			'selectors' => [ '{{WRAPPER}} .gg-booking-appointment-book-panel' => 'background-color: {{VALUE}};' ],
		] );
		$this->add_group_control( \Elementor\Group_Control_Border::get_type(), [
			'name'     => 'book_panel_border',
			'selector' => '{{WRAPPER}} .gg-booking-appointment-book-panel',
		] );
		$this->add_responsive_control( 'book_panel_radius', [
			'label'      => esc_html__( 'Border Radius', 'gather-grove-booking' ),
			'type'       => \Elementor\Controls_Manager::SLIDER,
			'size_units' => [ 'px', '%' ],
			'range'      => [ 'px' => [ 'min' => 0, 'max' => 40 ] ],
			'selectors'  => [ '{{WRAPPER}} .gg-booking-appointment-book-panel' => 'border-radius: {{SIZE}}{{UNIT}};' ],
		] );
		$this->add_responsive_control( 'book_panel_padding', [
			'label'      => esc_html__( 'Padding', 'gather-grove-booking' ),
			'type'       => \Elementor\Controls_Manager::DIMENSIONS,
			'size_units' => [ 'px', 'rem' ],
			'selectors'  => [
				'{{WRAPPER}} .gg-booking-appointment-book-panel' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
			],
		] );
		$this->add_group_control( \Elementor\Group_Control_Box_Shadow::get_type(), [
			'name'     => 'book_panel_shadow',
			'selector' => '{{WRAPPER}} .gg-booking-appointment-book-panel',
		] );

		// Selected-slot line ("Selected: 9:00 AM").
		$this->add_control( 'heading_book_selected', [
			'label'     => esc_html__( 'Selected Slot', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::HEADING,
			'separator' => 'before',
		] );
		$this->add_control( 'book_selected_color', [
			'label'     => esc_html__( 'Color', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::COLOR,
			'selectors' => [ '{{WRAPPER}} .gg-booking-appointment-selected-slot' => 'color: {{VALUE}};' ],
		] );
		$this->add_group_control( \Elementor\Group_Control_Typography::get_type(), [
			'name'     => 'book_selected_typography',
			'selector' => '{{WRAPPER}} .gg-booking-appointment-selected-slot',
		] );

		// Field labels (Payment Method / Notes / guest name + email).
		$labels_sel = '{{WRAPPER}} .gg-booking-appointment-payment label, {{WRAPPER}} .gg-booking-appointment-notes-label, {{WRAPPER}} .gg-booking-appointment-guest-label';
		$this->add_control( 'heading_book_labels', [
			'label'     => esc_html__( 'Field Labels', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::HEADING,
			'separator' => 'before',
		] );
		$this->add_control( 'book_label_color', [
			'label'     => esc_html__( 'Color', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::COLOR,
			'selectors' => [ $labels_sel => 'color: {{VALUE}};' ],
		] );
		$this->add_group_control( \Elementor\Group_Control_Typography::get_type(), [
			'name'     => 'book_label_typography',
			'selector' => $labels_sel,
		] );

		// Inputs (payment select + notes textarea + guest inputs).
		$inputs_sel = '{{WRAPPER}} .gg-booking-appointment-payment .gg-booking-select, {{WRAPPER}} .gg-booking-appointment-notes, {{WRAPPER}} .gg-booking-appointment-guest-fields input';
		// Inputs — Kit FieldControls (migrated from hand-rolled text/bg/border/
		// radius). prefix 'book_input' preserves book_input_text_color +
		// book_input_border_color; gains typography, padding, full border group,
		// and a focus state + force-focus. The prior book_input_bg / book_input_radius
		// keys are superseded by the Kit's book_input_background / book_input_border_radius
		// (a value reset on those two only).
		$this->gg_register_field_controls( [
			'prefix'   => 'book_input',
			'selector' => $inputs_sel,
			'heading'  => esc_html__( 'Inputs', 'gather-grove-booking' ),
		] );

		// Book button — Kit Primary CTA (replaces the hand-rolled look; base CSS
		// keeps the beautiful default + the appearance/shadow/hover hardening).
		$this->gg_register_button_controls( [
			'prefix'      => 'book_btn',
			'heading'     => esc_html__( 'Book Button', 'gather-grove-booking' ),
			'selector'    => '{{WRAPPER}} .gg-booking-appointment-book-btn',
			'primary'     => true,
			'with_border' => true,
		] );

		$this->end_controls_section();
	}

	/**
	 * Gates — the login / membership / waiver panels shown instead of the booker
	 * when access is gated (v1.1.49). Styles the shared `.gg-booking-appointment-
	 * gate` panel frame + text + plan links, plus the gate buttons via two Kit
	 * builders: Primary (Log In, View Memberships) and Secondary (Create account,
	 * the Waiver "Review & Sign" button). The login-gate buttons were standardized
	 * onto `.gg-booking-btn` primary/secondary so they share these controls.
	 */
	private function register_gates_style(): void {
		$this->start_controls_section( 'section_style_gates', [
			'label' => esc_html__( 'Gates', 'gather-grove-booking' ),
			'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
		] );

		$this->add_control( 'gates_note', [
			'type'            => \Elementor\Controls_Manager::RAW_HTML,
			'raw'             => esc_html__( 'The panels shown instead of the booker when access is gated — log-in required, members-only, or sign-a-waiver. The Waiver "Review & Sign" button is the Secondary gate button below.', 'gather-grove-booking' ),
			'content_classes' => 'elementor-descriptor',
		] );

		// Panel frame.
		$this->add_control( 'gate_bg', [
			'label'     => esc_html__( 'Background', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::COLOR,
			'selectors' => [ '{{WRAPPER}} .gg-booking-appointment-gate' => 'background-color: {{VALUE}};' ],
		] );
		$this->add_group_control( \Elementor\Group_Control_Border::get_type(), [
			'name'     => 'gate_border',
			'selector' => '{{WRAPPER}} .gg-booking-appointment-gate',
		] );
		$this->add_responsive_control( 'gate_radius', [
			'label'      => esc_html__( 'Border Radius', 'gather-grove-booking' ),
			'type'       => \Elementor\Controls_Manager::SLIDER,
			'size_units' => [ 'px', '%' ],
			'range'      => [ 'px' => [ 'min' => 0, 'max' => 40 ] ],
			'selectors'  => [ '{{WRAPPER}} .gg-booking-appointment-gate' => 'border-radius: {{SIZE}}{{UNIT}};' ],
		] );
		$this->add_responsive_control( 'gate_padding', [
			'label'      => esc_html__( 'Padding', 'gather-grove-booking' ),
			'type'       => \Elementor\Controls_Manager::DIMENSIONS,
			'size_units' => [ 'px', 'rem' ],
			'selectors'  => [
				'{{WRAPPER}} .gg-booking-appointment-gate' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
			],
		] );

		// Gate text (prompts + the membership plan list + waiver name).
		$gate_text_sel = '{{WRAPPER}} .gg-booking-appointment-gate p, {{WRAPPER}} .gg-booking-appointment-gate li, {{WRAPPER}} .gg-booking-appointment-waiver-name';
		$this->add_control( 'heading_gate_text', [
			'label'     => esc_html__( 'Text', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::HEADING,
			'separator' => 'before',
		] );
		$this->add_control( 'gate_text_color', [
			'label'     => esc_html__( 'Color', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::COLOR,
			'selectors' => [ $gate_text_sel => 'color: {{VALUE}};' ],
		] );
		$this->add_group_control( \Elementor\Group_Control_Typography::get_type(), [
			'name'     => 'gate_text_typography',
			'selector' => $gate_text_sel,
		] );

		// Membership plan deep-links.
		$this->add_control( 'heading_gate_plan_links', [
			'label'     => esc_html__( 'Plan Links', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::HEADING,
			'separator' => 'before',
		] );
		$this->add_control( 'gate_plan_link_color', [
			'label'     => esc_html__( 'Color', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::COLOR,
			'selectors' => [ '{{WRAPPER}} .gg-booking-appointment-plan-link' => 'color: {{VALUE}};' ],
		] );
		$this->add_control( 'gate_plan_link_hover_color', [
			'label'     => esc_html__( 'Hover Color', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::COLOR,
			'selectors' => [ '{{WRAPPER}} .gg-booking-appointment-plan-link:hover, {{WRAPPER}} .gg-booking-appointment-plan-link:focus' => 'color: {{VALUE}};' ],
		] );

		// Waiver row frame.
		$this->add_control( 'heading_gate_waiver_row', [
			'label'     => esc_html__( 'Waiver Row', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::HEADING,
			'separator' => 'before',
		] );
		$this->add_control( 'gate_waiver_row_bg', [
			'label'     => esc_html__( 'Background', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::COLOR,
			'selectors' => [ '{{WRAPPER}} .gg-booking-appointment-waiver-item' => 'background-color: {{VALUE}};' ],
		] );
		$this->add_control( 'gate_waiver_row_border', [
			'label'     => esc_html__( 'Border Color', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::COLOR,
			'selectors' => [ '{{WRAPPER}} .gg-booking-appointment-waiver-item' => 'border-color: {{VALUE}};' ],
		] );

		// Primary gate button (Log In, View Memberships) — anchors, so is_anchor.
		$this->gg_register_button_controls( [
			'prefix'      => 'gate_primary',
			'heading'     => esc_html__( 'Gate Button (Primary)', 'gather-grove-booking' ),
			'selector'    => '{{WRAPPER}} .gg-booking-appointment-gate .gg-booking-btn--primary',
			'primary'     => true,
			'is_anchor'   => true,
			'with_border' => true,
		] );

		// Secondary gate button (Create account, Waiver "Review & Sign").
		$this->gg_register_button_controls( [
			'prefix'      => 'gate_secondary',
			'heading'     => esc_html__( 'Gate Button (Secondary) — incl. Waiver "Review & Sign"', 'gather-grove-booking' ),
			'selector'    => '{{WRAPPER}} .gg-booking-appointment-gate .gg-booking-btn--secondary',
			'primary'     => false,
			'is_anchor'   => true,
			'with_border' => true,
		] );

		$this->end_controls_section();
	}

	/**
	 * Confirmation & Policy (final Stage-B section) — styles the cancellation-
	 * policy note (rendered below the book panel) and the booking-confirmed
	 * success card (the terminal state). Both preview via the Editor Preview State
	 * switcher: policy under "Booking flow", the success card under "Booking
	 * confirmed". Outside-in: last section (the confirmation is the end state).
	 */
	private function register_confirmation_style(): void {
		$this->start_controls_section( 'section_style_confirmation', [
			'label' => esc_html__( 'Confirmation & Policy', 'gather-grove-booking' ),
			'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
		] );

		// --- Cancellation policy note ---
		$this->add_control( 'heading_policy', [
			'label' => esc_html__( 'Cancellation Policy', 'gather-grove-booking' ),
			'type'  => \Elementor\Controls_Manager::HEADING,
		] );
		$this->add_control( 'policy_bg', [
			'label'     => esc_html__( 'Background', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::COLOR,
			'selectors' => [ '{{WRAPPER}} .gg-booking-appointment-policy' => 'background-color: {{VALUE}};' ],
		] );
		$this->add_control( 'policy_text_color', [
			'label'     => esc_html__( 'Text Color', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::COLOR,
			'selectors' => [ '{{WRAPPER}} .gg-booking-appointment-policy' => 'color: {{VALUE}};' ],
		] );
		$this->add_group_control( \Elementor\Group_Control_Typography::get_type(), [
			'name'     => 'policy_typography',
			'selector' => '{{WRAPPER}} .gg-booking-appointment-policy',
		] );
		$this->add_responsive_control( 'policy_radius', [
			'label'      => esc_html__( 'Border Radius', 'gather-grove-booking' ),
			'type'       => \Elementor\Controls_Manager::SLIDER,
			'size_units' => [ 'px' ],
			'range'      => [ 'px' => [ 'min' => 0, 'max' => 24 ] ],
			'selectors'  => [ '{{WRAPPER}} .gg-booking-appointment-policy' => 'border-radius: {{SIZE}}{{UNIT}};' ],
		] );

		// --- Confirmation success card ---
		$this->add_control( 'heading_success_card', [
			'label'     => esc_html__( 'Confirmation Card', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::HEADING,
			'separator' => 'before',
		] );
		$this->add_control( 'success_bg', [
			'label'     => esc_html__( 'Background', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::COLOR,
			'selectors' => [ '{{WRAPPER}} .gg-booking-appointment-success' => 'background-color: {{VALUE}};' ],
		] );
		$this->add_group_control( \Elementor\Group_Control_Border::get_type(), [
			'name'     => 'success_border',
			'selector' => '{{WRAPPER}} .gg-booking-appointment-success',
		] );
		$this->add_responsive_control( 'success_radius', [
			'label'      => esc_html__( 'Border Radius', 'gather-grove-booking' ),
			'type'       => \Elementor\Controls_Manager::SLIDER,
			'size_units' => [ 'px', '%' ],
			'range'      => [ 'px' => [ 'min' => 0, 'max' => 40 ] ],
			'selectors'  => [ '{{WRAPPER}} .gg-booking-appointment-success' => 'border-radius: {{SIZE}}{{UNIT}};' ],
		] );
		$this->add_responsive_control( 'success_padding', [
			'label'      => esc_html__( 'Padding', 'gather-grove-booking' ),
			'type'       => \Elementor\Controls_Manager::DIMENSIONS,
			'size_units' => [ 'px', 'rem' ],
			'selectors'  => [
				'{{WRAPPER}} .gg-booking-appointment-success' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
			],
		] );

		// Confirmation heading ("Appointment booked!").
		$this->add_control( 'heading_success_title', [
			'label'     => esc_html__( 'Heading', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::HEADING,
			'separator' => 'before',
		] );
		$this->add_control( 'success_title_color', [
			'label'     => esc_html__( 'Color', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::COLOR,
			'selectors' => [ '{{WRAPPER}} .gg-booking-appointment-success h3' => 'color: {{VALUE}};' ],
		] );
		$this->add_group_control( \Elementor\Group_Control_Typography::get_type(), [
			'name'     => 'success_title_typography',
			'selector' => '{{WRAPPER}} .gg-booking-appointment-success h3',
		] );

		// Details line (service · time).
		$this->add_control( 'heading_success_details', [
			'label'     => esc_html__( 'Details', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::HEADING,
			'separator' => 'before',
		] );
		$this->add_control( 'success_details_color', [
			'label'     => esc_html__( 'Color', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::COLOR,
			'selectors' => [ '{{WRAPPER}} .gg-booking-appointment-success p:not(.gg-booking-appointment-success-id)' => 'color: {{VALUE}};' ],
		] );
		$this->add_group_control( \Elementor\Group_Control_Typography::get_type(), [
			'name'     => 'success_details_typography',
			'selector' => '{{WRAPPER}} .gg-booking-appointment-success p:not(.gg-booking-appointment-success-id)',
		] );

		// Reference / confirmation number.
		$this->add_control( 'heading_success_ref', [
			'label'     => esc_html__( 'Reference Number', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::HEADING,
			'separator' => 'before',
		] );
		$this->add_control( 'success_ref_color', [
			'label'     => esc_html__( 'Color', 'gather-grove-booking' ),
			'type'      => \Elementor\Controls_Manager::COLOR,
			'selectors' => [ '{{WRAPPER}} .gg-booking-appointment-success-id' => 'color: {{VALUE}};' ],
		] );
		$this->add_group_control( \Elementor\Group_Control_Typography::get_type(), [
			'name'     => 'success_ref_typography',
			'selector' => '{{WRAPPER}} .gg-booking-appointment-success-id',
		] );

		$this->end_controls_section();
	}

	private function get_service_options(): array {
		$opts = [ '' => esc_html__( '— Select a service —', 'gather-grove-booking' ) ];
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

	/**
	 * Renders through AppointmentBookingRenderer — the same body the shortcode and the REST
	 * fragments use (works without Elementor, 1.252.0).
	 */
	protected function render(): void {
		( new AppointmentBookingRenderer( $this->get_settings_for_display(), (string) $this->get_id() ) )->render();
	}

	// -------------------------------------------------------------------
	// Fragment mode (Modal Arc PR-A2) — REST-delivered form HTML.
	// -------------------------------------------------------------------

	// -------------------------------------------------------------------
	// Shared body — used by both inline render() and the modal fragment.
	// -------------------------------------------------------------------

}
