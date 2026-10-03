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

	protected function render(): void {
		$settings = $this->get_settings_for_display();

		// Per-placement palette (3c) is baked into every wrapper through the core
		// wrapper-opener seam (payload 3c follow-on d): gg_widget_wrapper_open().
		// No need to pre-resolve it here — each render path (inline, modal trigger,
		// editor preview, the shared static body) opens its own outer div via that
		// seam from $settings, so palette / marker coverage can't drift between
		// paths the way it did when only the inline-picker branch carried it.
		$is_editor  = \Elementor\Plugin::$instance->editor->is_edit_mode();
		$display    = (string) ( $settings['render_mode'] ?? 'modal' );
		$source     = (string) ( $settings['service_source'] ?? 'pinned' );
		$service_id = $this->resolve_service_id( $settings, $source );

		// Editor: ALWAYS render the inert placeholder — form fields never go
		// live in the canvas (no slot fetch, no Stripe mount, no booking JS),
		// so styling can never trip a real booking. Real-data preview simply
		// feeds the resolved service's real title / description / price /
		// duration into the placeholder header; the scheduler + book panel stay
		// the same inert mock as Sample mode. Gate / flow states come from the
		// Preview State switcher.
		if ( $is_editor ) {
			$real_id = ( $this->gg_preview_real_data( $settings ) && $service_id > 0 ) ? $service_id : 0;
			$this->render_editor_placeholder( $settings, $real_id );
			return;
		}

		// Inline form waivers (#308): a waiver's form is fetched over REST
		// when the gate asks for it, so Forms' assets must already be here.
		\GatherGrove\Booking\Services\FormsBridge::enqueue_for_all_active();

		// Modal display: the headless host (showcase pairing, rules 147-148) plus
		// a "Book" trigger. A resolved service (pinned / inherit) opens straight
		// to that service; the picker source opens the service picker (A2).
		if ( ! $is_editor && 'modal' === $display ) {
			$this->render_modal_host( $settings );
			if ( $service_id > 0 || 'picker' === $source ) {
				$this->render_modal_trigger( $service_id, $settings );
			}
			return;
		}

		// Inline display.
		if ( $service_id <= 0 ) {
			if ( 'picker' === $source ) {
				// A2: inline service picker — a dropdown that loads the chosen
				// service's booking form (via the booking-form fragment endpoint).
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
				echo wp_kses( $this->gg_widget_wrapper_open(
					$settings,
					array(
						'base'         => 'gg-booking-widget-inner gg-booking-appointment-picker-wrap',
						'marker'       => 'gg-booking--gg',
					)
				), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
				$this->render_service_picker( $settings, false );
				echo '</div>';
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
			echo '<p>' . esc_html__( 'No service selected for this widget.', 'gather-grove-booking' ) . '</p>';
			echo '</div>';
			return;
		}

		self::render_inner( $service_id, $settings, false );
	}

	/**
	 * Resolve the effective service ID from the Service Source axis.
	 * Pinned → the control; Inherit → the current ggrove_service page; Picker → 0
	 * (the visitor chooses).
	 */
	private function resolve_service_id( array $settings, string $source ): int {
		if ( 'inherit' === $source ) {
			$obj = get_queried_object();
			if ( $obj instanceof \WP_Post && 'ggrove_service' === $obj->post_type ) {
				return (int) $obj->ID;
			}
			return 0;
		}
		if ( 'picker' === $source ) {
			return 0;
		}
		// pinned (default).
		return (int) ( $settings['service_id'] ?? 0 );
	}

	/**
	 * The on-page "Book" button for Modal display. Carries the service slug/id so
	 * the appointment JS opens the popup via the shared event bus (rules 147-148).
	 * With no resolved service (picker source) it opens the service picker (A2).
	 */
	private function render_modal_trigger( int $service_id, array $settings ): void {
		$label = trim( (string) ( $settings['modal_button_label'] ?? '' ) );
		if ( '' === $label ) {
			$label = sprintf(
				/* translators: %s: service label e.g. "Appointment" */
				esc_html__( 'Book %s', 'gather-grove-booking' ),
				$service_id > 0 ? LabelHelper::service_singular_for( $service_id ) : LabelHelper::service_singular()
			);
		}

		$date_view = (string) ( $settings['date_view'] ?? 'strip' );
		$cal_layout = (string) ( $settings['calendar_layout'] ?? 'split' );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
		echo wp_kses( $this->gg_widget_wrapper_open(
			$settings,
			array(
				'base'         => 'gg-booking-widget-inner gg-booking-appointment-trigger-wrap',
				'marker'       => 'gg-booking--gg',
			)
		), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
		if ( $service_id > 0 ) {
			$service   = get_post( $service_id );
			$slug      = $service ? (string) $service->post_name : '';
			$permalink = (string) get_permalink( $service_id );
			printf(
				'<a class="gg-booking-btn gg-booking-btn--primary gg-booking-appointment-modal-trigger" href="%s" data-gg-service-slug="%s" data-gg-service-id="%d" data-gg-date-view="%s" data-gg-calendar-layout="%s">%s</a>',
				esc_url( $permalink ),
				esc_attr( $slug ),
				(int) $service_id,
				esc_attr( $date_view ),
				esc_attr( $cal_layout ),
				esc_html( $label )
			);
		} else {
			// Picker source (A2): the button opens a service-chooser popup. The
			// hidden picker template beside it is cloned into the GGModal by the JS
			// (the same picker markup as the inline mode, so one renderer serves
			// both surfaces).
			printf(
				'<a class="gg-booking-btn gg-booking-btn--primary gg-booking-appointment-modal-trigger" href="#" data-gg-appointment-picker="1">%s</a>',
				esc_html( $label )
			);
			$this->render_service_picker( $settings, true );
		}
		echo '</div>';
	}

	/**
	 * Service picker (A2) — a compact dropdown of services that loads the chosen
	 * service's booking form into a mount below it (inline) or in the popup
	 * (modal). Shared renderer for both surfaces; pass $hidden=true for the modal
	 * template the JS clones. The dropdown is the locked choice over a card grid
	 * (ServicesShowcase owns the card surface, rule 147). The data-* attrs carry
	 * the widget's Date Picker Style through to the fetched form fragment.
	 */
	private function render_service_picker( array $settings, bool $hidden = false ): void {
		$services   = $this->picker_service_posts( $settings );
		$date_view  = (string) ( $settings['date_view'] ?? 'strip' );
		$cal_layout = (string) ( $settings['calendar_layout'] ?? 'split' );
		$label_svc  = LabelHelper::service_singular();

		printf(
			'<div class="gg-booking-appointment-picker" data-gg-date-view="%s" data-gg-calendar-layout="%s"%s>',
			esc_attr( $date_view ),
			esc_attr( $cal_layout ),
			$hidden ? ' hidden' : ''
		);

		printf(
			'<label class="gg-booking-appointment-picker-label">%s</label>',
			esc_html( sprintf(
				/* translators: %s: service label e.g. "Appointment" */
				esc_html__( 'Choose %s', 'gather-grove-booking' ),
				$label_svc
			) )
		);

		printf(
			'<select class="gg-booking-appointment-picker-select gg-booking-select" aria-label="%s">',
			esc_attr( sprintf(
				/* translators: %s: service label */
				esc_html__( 'Choose %s', 'gather-grove-booking' ),
				$label_svc
			) )
		);
		printf( '<option value="">%s</option>', esc_html__( '— Select —', 'gather-grove-booking' ) );
		foreach ( $services as $s ) {
			printf(
				'<option value="%s">%s</option>',
				esc_attr( $s->post_name ),
				esc_html( $s->post_title )
			);
		}
		echo '</select>';

		if ( empty( $services ) ) {
			echo '<p class="gg-booking-appointment-picker-empty">' . esc_html__( 'No services are available to book yet.', 'gather-grove-booking' ) . '</p>';
		}

		// JS injects the chosen service's form fragment here + mounts it.
		echo '<div class="gg-booking-appointment-picker-mount" aria-live="polite"></div>';

		echo '</div>';
	}

	/**
	 * Resolve the picker's service posts: all published, or the hand-picked set
	 * (preserving the studio's chosen order).
	 *
	 * @return \WP_Post[]
	 */
	private function picker_service_posts( array $settings ): array {
		if ( 'handpicked' === (string) ( $settings['picker_source'] ?? 'all' ) ) {
			$ids = array_values( array_filter( array_map( 'absint', (array) ( $settings['picker_handpicked_ids'] ?? [] ) ) ) );
			if ( empty( $ids ) ) {
				return [];
			}
			return get_posts( [
				'post_type'      => 'ggrove_service',
				'post_status'    => 'publish',
				'post__in'       => $ids,
				'orderby'        => 'post__in',
				'posts_per_page' => 100,
			] );
		}
		return get_posts( [
			'post_type'      => 'ggrove_service',
			'post_status'    => 'publish',
			'posts_per_page' => 200,
			'orderby'        => 'title',
			'order'          => 'ASC',
		] );
	}

	/**
	 * Headless host marker. Its presence on the page tells
	 * gg-booking-appointment-booking.js to handle open-appointment-modal
	 * events. GGModal (singleton) owns the actual overlay chrome, so no
	 * shell markup is needed here.
	 */
	private function render_modal_host( array $settings = [] ): void {
		// The host's date_view / layout drive showcase-initiated opens (the card
		// click has no widget context), so the popup honours this widget's
		// Date Picker Style. The trigger carries the same attrs for direct opens.
		//
		// Per-instance Style scope for the body-mounted modal. Elementor scopes a
		// widget's Style CSS to its full {{WRAPPER}}, which — depending on the
		// Elementor version / CSS settings — expands to EITHER the short form
		// (`.elementor-element-{id} …`) OR the long form
		// (`.elementor-{post} .elementor-element.elementor-element-{id} …`). The
		// popup lives outside that wrapper, so the appointment JS rebuilds the
		// FULL chain around the fetched form (`.elementor-{post}` →
		// `.elementor-element.elementor-element-{id}`), which satisfies both forms.
		// data-gg-style-scope = the element-id class, data-gg-style-doc = the
		// document wrapper class.
		//
		// NOT routed through gg_widget_wrapper_open(): this is a hidden, empty JS
		// mount, not a palette-bearing render surface — the popup's content (the
		// fetched form fragment) carries its own appearance via render_inner(). Keep
		// it hand-rolled when the seam rolls out to the rest of the widgets.
		// data-gg-host-el / -post let the appointment JS pass this widget's identity
		// to the booking-form REST endpoint so the popup inherits its saved content
		// settings (service description / price / duration / button text), not just CSS.
		// Document id = the page OR Theme Builder template that owns this widget,
		// NOT get_the_ID() (which is the queried service on a template and would
		// point the popup's settings-load + CSS scope at the wrong post).
		echo wp_kses( sprintf(
			'<div class="gg-booking-widget-inner gg-booking-appointment-modal-host" data-gg-appointment-host="1" data-gg-style-scope="elementor-element-%1$s" data-gg-style-doc="elementor-%2$d" data-gg-host-el="%1$s" data-gg-host-post="%2$d" data-gg-date-view="%3$s" data-gg-calendar-layout="%4$s" hidden aria-hidden="true"></div>',
			esc_attr( (string) $this->get_id() ),
			(int) HostWidgetSettings::current_document_id(),
			esc_attr( (string) ( $settings['date_view'] ?? 'strip' ) ),
			esc_attr( (string) ( $settings['calendar_layout'] ?? 'split' ) )
		), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
	}

	// -------------------------------------------------------------------
	// Fragment mode (Modal Arc PR-A2) — REST-delivered form HTML.
	// -------------------------------------------------------------------

	/**
	 * Renders the gate-aware appointment form for a single service as a
	 * headless fragment, for the booking modal. Mirrors
	 * BookingFormWidget::render_form_fragment() (Modal Arc PR-A1b).
	 *
	 * Per-service data (price, currency, deposit) rides on the root element's
	 * data-* attributes — the JS reads them there, so the config envelope is
	 * intentionally empty. The page-level window.gatherGroveBooking carries
	 * the shared restUrl / nonce / Stripe key.
	 *
	 * @param int    $service_id Resolved ggrove_service post ID.
	 * @param array  $overrides  Optional setting overrides (e.g. date_view,
	 *                           calendar_layout) passed through from the opening
	 *                           widget so the popup honours its Date Picker Style.
	 * @param int    $host_post  Post ID hosting the placed "Modal host" widget (0 = none).
	 * @param string $host_el    Elementor element id of that widget (loads its saved content settings).
	 * @return array{html:string,title:string,config:array,packages:array}
	 */
	public static function render_form_fragment( int $service_id, array $overrides = [], int $host_post = 0, string $host_el = '' ): array {
		$service = get_post( $service_id );

		if ( ! $service || 'ggrove_service' !== $service->post_type || 'publish' !== $service->post_status ) {
			return [
				'html'     => '<div class="gg-booking-widget-inner"><div class="gg-booking-notice gg-booking-notice--error">'
					. esc_html__( 'Service not available.', 'gather-grove-booking' )
					. '</div></div>',
				'title'    => '',
				'config'   => [],
				'packages' => [],
			];
		}

		$settings = self::fragment_default_settings( $overrides );

		// Inherit the placed "Modal host" widget's content settings (service
		// description / price / duration toggles, book button label) so the popup
		// mirrors what the studio configured — its Style CSS already matches via
		// the JS wrapper-chain rebuild. The service title stays suppressed (the
		// dialog header already shows it), and the trigger's Date Picker Style
		// (date_view / calendar_layout from $overrides) stays authoritative.
		$host_settings = HostWidgetSettings::load( $host_post, $host_el );
		if ( ! empty( $host_settings ) ) {
			$settings = array_merge( $settings, $host_settings );
			foreach ( [ 'date_view', 'calendar_layout' ] as $ov_key ) {
				if ( isset( $overrides[ $ov_key ] ) && '' !== (string) $overrides[ $ov_key ] ) {
					$settings[ $ov_key ] = (string) $overrides[ $ov_key ];
				}
			}
			$settings['show_service_title'] = 'no';
		}

		// The length the popup is drawn for, and how to fetch it again for
		// another length (ServiceLengths) — the JS re-requests this fragment.
		$settings['gg_length']   = (int) ( $overrides['gg_length'] ?? 0 );
		$settings['gg_fragment'] = http_build_query( array_filter( [
			'service'         => (string) $service_id,
			'date_view'       => (string) ( $overrides['date_view'] ?? '' ),
			'calendar_layout' => (string) ( $overrides['calendar_layout'] ?? '' ),
			'host_post'       => $host_post > 0 ? (string) $host_post : '',
			'host_el'         => $host_el,
		] ) );

		// The buffer opens and closes on one straight-line path. render_inner
		// runs the full widget body, so the catch discards the buffer before
		// rethrowing — a throw can never leak an open buffer into the REST
		// response.
		ob_start();
		try {
			self::render_inner( $service_id, $settings, true );
		} catch ( \Throwable $e ) {
			ob_end_clean();
			throw $e;
		}
		$html = (string) ob_get_clean();

		return [
			'html'     => $html,
			'title'    => $service->post_title,
			'config'   => [],
			'packages' => [],
		];
	}

	/**
	 * The booking form for a page built without Elementor's editor — the
	 * `[gather_grove_appointment]` shortcode and the "Appointment Booking"
	 * block (Frontend\AppointmentEmbed, appointments-parity §4.4). Same body
	 * as the widget, with the widget's defaults; enqueues what the widget
	 * would have declared.
	 *
	 * @param array{date_view?:string, calendar_layout?:string, days_ahead?:int, show_title?:bool, show_description?:bool} $options
	 */
	public static function render_standalone( int $service_id, array $options = [] ): string {
		$service = $service_id > 0 ? get_post( $service_id ) : null;
		if ( ! $service || 'ggrove_service' !== $service->post_type || 'publish' !== $service->post_status ) {
			return current_user_can( 'edit_posts' )
				? '<p class="gg-booking-notice gg-booking-notice--error">' . esc_html__( 'Choose a published service for this booking form.', 'gather-grove-booking' ) . '</p>'
				: '';
		}

		$view   = (string) ( $options['date_view'] ?? 'strip' );
		$layout = (string) ( $options['calendar_layout'] ?? 'split' );

		$settings = [
			'days_ahead'               => max( 1, min( 60, (int) ( $options['days_ahead'] ?? 14 ) ) ),
			'show_service_title'       => ( $options['show_title'] ?? true ) ? 'yes' : 'no',
			'show_service_description' => ( $options['show_description'] ?? true ) ? 'yes' : 'no',
			'show_price'               => 'yes',
			'show_duration'            => 'yes',
			'book_button_label'        => '',
			'date_view'                => in_array( $view, [ 'strip', 'calendar' ], true ) ? $view : 'strip',
			'calendar_layout'          => in_array( $layout, [ 'split', 'stacked' ], true ) ? $layout : 'split',
			'calendar_mobile_fallback' => 'yes',
		];

		// Elementor registers Booking's front-end handles on every page it
		// loads; should it not have on this one, register them here so the
		// form never renders without its script and config.
		if ( ! wp_script_is( 'gather-grove-appointment-booking', 'registered' ) ) {
			$manager = \GatherGrove\Booking\Plugin::instance()->get( \GatherGrove\Booking\Elementor\ElementorManager::class );
			$manager->register_styles();
			$manager->register_scripts();
		}
		wp_enqueue_style( 'gather-grove-booking' );
		wp_enqueue_script( 'gather-grove-appointment-booking' );

		ob_start();
		try {
			self::render_inner( $service_id, $settings, false );
		} catch ( \Throwable $e ) {
			ob_end_clean();
			throw $e;
		}
		return (string) ob_get_clean();
	}

	/**
	 * Default settings for the fragment (no Elementor instance in REST
	 * context). The service title is suppressed because the modal header
	 * already shows it.
	 */
	private static function fragment_default_settings( array $overrides = [] ): array {
		$defaults = [
			'days_ahead'               => 14,
			'show_service_title'       => 'no',
			'show_service_description' => 'yes',
			'show_price'               => 'yes',
			'show_duration'            => 'yes',
			'book_button_label'        => '',
			'date_view'                => 'strip',
			'calendar_layout'          => 'split',
			// Modal popup is desktop-and-up sized; no day-strip fallback needed
			// (GGModal isn't viewport-fragile the way an inline column is), but
			// keep the key so render_picker's lookups are defined.
			'calendar_mobile_fallback' => 'yes',
		];
		// Whitelist the override keys so a crafted REST request can't inject
		// arbitrary settings into the fragment render.
		$allowed = [ 'date_view', 'calendar_layout' ];
		foreach ( $allowed as $key ) {
			if ( isset( $overrides[ $key ] ) && '' !== (string) $overrides[ $key ] ) {
				$defaults[ $key ] = (string) $overrides[ $key ];
			}
		}
		return $defaults;
	}

	// -------------------------------------------------------------------
	// Shared body — used by both inline render() and the modal fragment.
	// -------------------------------------------------------------------

	/**
	 * Emits the full single-service body: the data-* root, service header,
	 * the exclusive gate panel (login / membership / waiver) OR the picker.
	 *
	 * @param int   $service_id Validated, published ggrove_service ID.
	 * @param array $settings   Elementor settings (or fragment defaults).
	 * @param bool  $in_modal   True when rendered inside GGModal.
	 */
	private static function render_inner( int $service_id, array $settings, bool $in_modal ): void {
		$service = get_post( $service_id );
		if ( ! $service || 'ggrove_service' !== $service->post_type || 'publish' !== $service->post_status ) {
			// Static path: the seam is `static`, so call it as self:: — in the REST
			// fragment context $settings carry no gg_palette, so this resolves to a
			// clean, palette-free wrapper (current behaviour preserved).
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
			echo wp_kses( self::gg_widget_wrapper_open(
				$settings,
				array(
					'base'         => 'gg-booking-widget-inner',
					'marker'       => 'gg-booking--gg',
				)
			), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
			echo '<p>' . esc_html__( 'Service not available.', 'gather-grove-booking' ) . '</p>';
			echo '</div>';
			return;
		}

		// The length being booked (ServiceLengths): the popup passes it in the
		// fragment settings, an on-page widget reads ?gg_length=. Everything
		// priced below — deposit, balance options, promo, card — follows it.
		$asked    = (int) ( $settings['gg_length'] ?? 0 );
		if ( $asked <= 0 && ! $in_modal ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a display choice (which length to show), validated against the service's own lengths.
			$asked = absint( wp_unslash( $_GET['gg_length'] ?? 0 ) );
		}
		$lengths  = \GatherGrove\Booking\Services\Slots\ServiceLengths::all( $service_id );
		$length   = \GatherGrove\Booking\Services\Slots\ServiceLengths::find( $service_id, $asked > 0 ? $asked : null ) ?? $lengths[0];
		$price    = $length['price'];
		$duration = $length['min'];
		$currency = (string) SettingsManager::get( 'general.currency', 'USD' );
		$deposit  = DepositCalculator::for_service( $service_id, $price );

		$root_classes = 'gg-booking-widget-inner gg-booking-appointment-widget';
		if ( $in_modal ) {
			$root_classes .= ' gg-booking-appointment-widget--modal';
		}

		// Per-service data rides on the root's data-* attributes; the wrapper-opener
		// seam emits them (already esc_attr()'d) between the class and the palette
		// style. Static call (self::) — render_inner is shared with the REST
		// fragment, whose synthetic settings carry no gg_palette, so the modal popup
		// keeps inheriting; the inline render() passes real settings, so the
		// on-page single-service body now carries the chosen palette.
		$data_attrs  = sprintf( ' data-service-id="%d"', (int) $service_id );
		// Waiver FIRST (#313, rule 175): the JS asks GET waivers/owed and puts
		// the waiver between the details and payment. Only when one applies.
		if ( [] !== \GatherGrove\Booking\Services\WaiverService::get_required_waiver_ids_for( (int) $service_id, 'gg_service_required_waiver' ) ) {
			$data_attrs .= ' data-gg-waiver-first="1"';
		}
		$data_attrs .= sprintf( ' data-price="%s"', esc_attr( number_format( $price, 2, '.', '' ) ) );
		$data_attrs .= sprintf( ' data-duration="%d"', (int) $duration );
		if ( $in_modal && '' !== (string) ( $settings['gg_fragment'] ?? '' ) ) {
			$data_attrs .= sprintf( ' data-gg-fragment="%s"', esc_attr( (string) $settings['gg_fragment'] ) );
		}
		$data_attrs .= sprintf( ' data-currency="%s"', esc_attr( $currency ) );
		$data_attrs .= sprintf( ' data-deposit="%s"', esc_attr( $deposit['has_deposit'] ? '1' : '0' ) );
		$data_attrs .= sprintf( ' data-deposit-amount="%s"', esc_attr( number_format( $deposit['deposit_amount'], 2, '.', '' ) ) );
		$data_attrs .= sprintf( ' data-balance-due="%s"', esc_attr( number_format( $deposit['balance_due'], 2, '.', '' ) ) );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag; $data_attrs are esc_attr()'d above.
		echo wp_kses( self::gg_widget_wrapper_open(
			$settings,
			array(
				'base'         => $root_classes,
				'marker'       => 'gg-booking--gg',
				'attrs'        => $data_attrs,
			)
		), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );

		// Service header.
		if ( 'yes' === ( $settings['show_service_title'] ?? 'yes' ) ) {
			echo '<h2 class="gg-booking-appointment-title">' . esc_html( $service->post_title ) . '</h2>';
		}

		// Meta-first with post_content fallback — the admin Description field
		// is the authoring surface (ServiceDescription resolver).
		$service_description = ServiceDescription::resolve( (int) $service->ID, $service );
		if ( 'yes' === ( $settings['show_service_description'] ?? 'yes' ) && '' !== $service_description ) {
			echo '<div class="gg-booking-appointment-description">' . wp_kses_post( wpautop( $service_description ) ) . '</div>';
		}

		echo '<div class="gg-booking-appointment-meta">';
		if ( 'yes' === ( $settings['show_price'] ?? 'yes' ) ) {
			echo '<span class="gg-booking-appointment-price">';
			echo $price > 0 ? esc_html( CurrencyHelper::format( $price, $currency ) ) : esc_html__( 'Free', 'gather-grove-booking' );
			echo '</span>';
		}
		if ( 'yes' === ( $settings['show_duration'] ?? 'yes' ) && $duration > 0 ) {
			echo '<span class="gg-booking-appointment-duration">' . esc_html( DurationFormatter::format( $duration ) ) . '</span>';
		}
		echo '</div>';

		// Provider choice (A3): "Anyone available" or one named provider, when
		// the service has several and lets clients choose. The times reload
		// for the choice; the booking carries it.
		$providers = \GatherGrove\Booking\Services\Slots\SlotPipeline::providers( $service_id );
		if ( count( $providers ) > 1 && 'no' !== (string) get_post_meta( $service_id, 'gg_service_client_picks', true ) ) {
			echo '<div class="gg-booking-appointment-provider-pick"><label>';
			echo '<span class="gg-booking-appointment-provider-label">' . esc_html__( 'With', 'gather-grove-booking' ) . '</span> ';
			echo '<select class="gg-booking-appointment-provider">';
			echo '<option value="0">' . esc_html__( 'Anyone available', 'gather-grove-booking' ) . '</option>';
			foreach ( $providers as $pid ) {
				printf( '<option value="%d">%s</option>', (int) $pid, esc_html( get_the_title( $pid ) ) );
			}
			echo '</select></label></div>';
		}

		// Length choice (ServiceLengths): picked before a day and a time. On a
		// page each is a link back to the page for that length; in the popup
		// the script re-fetches the form for it.
		if ( count( $lengths ) > 1 ) {
			echo '<div class="gg-booking-appointment-lengths" role="group" aria-label="' . esc_attr__( 'Length', 'gather-grove-booking' ) . '">';
			foreach ( $lengths as $option ) {
				$current = $option['min'] === $duration;
				printf(
					'<a class="gg-booking-appointment-length%s" href="%s" data-gg-length="%d"%s>%s <span class="gg-booking-appointment-length-price">%s</span></a>',
					$current ? ' is-active' : '',
					esc_url( $in_modal ? '#' : add_query_arg( 'gg_length', $option['min'] ) ),
					(int) $option['min'],
					$current ? ' aria-current="true"' : '',
					esc_html( DurationFormatter::format( $option['min'] ) ),
					esc_html( $option['price'] > 0 ? CurrencyHelper::format( $option['price'], $currency ) : __( 'Free', 'gather-grove-booking' ) )
				);
			}
			echo '</div>';
		}

		// Gate panels — render exclusively, never alongside the form.
		$required_memberships = get_post_meta( $service_id, 'gg_service_membership_required', true );
		$has_membership_req   = is_array( $required_memberships ) && ! empty( $required_memberships );

		// Guest booking (Phase 2.2, Decision 4.A): allowed only when the service
		// opts in AND has no membership requirement (membership needs a real
		// account, so those services keep the login wall).
		$guest_allowed = (bool) get_post_meta( $service_id, 'gg_service_guest_allowed', true ) && ! $has_membership_req;

		if ( ! is_user_logged_in() ) {
			if ( ! $guest_allowed ) {
				self::render_login_gate();
				echo '</div>';
				return;
			}
			// Guests bypass the waiver gate (rule 73 — no client record yet).
			// The picker renders an inline name + email block for them.
			self::render_picker( $service_id, $settings, $price, $currency, 0, $deposit, true );
			echo '</div>';
			return;
		}

		
		// application-gated service replaces the picker with an Apply /
		// received / closed panel until the viewer's Forms application for
		// this service is approved. Guests on guest-allowed gated services
		// reach the picker and are enforced server-side (BookingService
		// Step 2c-2 resolves their identity by the captured email — an
		// approved guest applicant booking with the email they applied
		// with passes). Rule 138 pairing: UI hide + server check.
		

		
		// PackageService is stripped from the free WordPress.org build and no
		// service can carry a membership restriction there, so the gate is
		
		// out of the free build.
		// Household-scoped (see BookingFormWidget): a parent booking for a child
		// holds no membership themselves, so a viewer-only check hid the form
		// from exactly the people entitled to it. The server-side gate in
		// BookingService step 2c still verifies the person being booked.
		

		// Waiver gate (logged-in).
		$client_id = ClientService::get_or_create( get_current_user_id() );
		$required_waiver_ids = WaiverService::get_required_waiver_ids_for( $service_id, 'gg_service_required_waiver' );
		$unsigned = [];
		foreach ( $required_waiver_ids as $wid ) {
			if ( ! WaiverService::has_valid_signature( $client_id, $wid ) ) {
				$unsigned[] = $wid;
			}
		}
		if ( ! empty( $unsigned ) ) {
			self::render_waiver_gate( $unsigned );
			echo '</div>';
			return;
		}

		self::render_picker( $service_id, $settings, $price, $currency, $client_id, $deposit, false );

		echo '</div>';
	}

	private static function render_picker( int $service_id, array $settings, float $price, string $currency, int $client_id, array $deposit, bool $is_guest = false ): void {
		$days_ahead = max( 1, min( 60, (int) ( $settings['days_ahead'] ?? 14 ) ) );

		$site_tz = wp_timezone();
		try {
			$today = new \DateTimeImmutable( 'now', $site_tz );
		} catch ( \Throwable $e ) {
			$today = new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		}

		// The service's booking window (appointments-parity §4.2) is the
		// authority: Days Ahead can narrow it, never widen it. A window that
		// opens later starts the dates there.
		$bounds = \GatherGrove\Booking\Services\Slots\BookingRules::service_bounds( $service_id, $today->format( 'Y-m-d' ) );
		if ( null !== $bounds['first'] && $bounds['first'] > $today->format( 'Y-m-d' ) ) {
			$today = new \DateTimeImmutable( $bounds['first'] . ' 00:00:00', $today->getTimezone() );
		}
		if ( null !== $bounds['last'] ) {
			$span       = (int) floor( ( strtotime( $bounds['last'] . ' UTC' ) - strtotime( $today->format( 'Y-m-d' ) . ' UTC' ) ) / DAY_IN_SECONDS ) + 1;
			$days_ahead = max( 1, min( $days_ahead, $span ) );
		}

		// Date UI (rule 147 A1b). Two surfaces share the same
		// `.gg-booking-appointment-day[data-date]` buttons, so the JS day-click
		// delegation + loadSlots() + the whole slot/payment/book flow below are
		// reused identically by both:
		//   - Day strip (default surface; also the phone fallback in calendar
		//     mode when Mobile Fallback is on).
		//   - Calendar month grid (Calendly-style; desktop in calendar mode).
		$date_view       = (string) ( $settings['date_view'] ?? 'strip' );
		$mobile_fallback = 'yes' === (string) ( $settings['calendar_mobile_fallback'] ?? 'yes' );
		$rows            = AvailabilityService::get_availability_rows( $service_id );
		self::$picker_overrides = \GatherGrove\Booking\Services\Slots\DateOverrides::for_service( $service_id );

		// Initial date = today if the service is offered today, else the first
		// offered day in the window (strip mode keeps today as-is). The JS reads
		// data-initial-date to auto-load this day's slots on open.
		$initial_date = $today->format( 'Y-m-d' );
		if ( 'calendar' === $date_view ) {
			for ( $i = 0; $i < $days_ahead; $i++ ) {
				$d = $today->modify( '+' . $i . ' day' );
				if ( self::service_offers_date( $rows, $d ) ) {
					$initial_date = $d->format( 'Y-m-d' );
					break;
				}
			}
		}

		// Render the strip in strip mode, or in calendar mode only when Mobile
		// Fallback is on (it's the phone surface; CSS hides it on desktop).
		$render_strip = ( 'calendar' !== $date_view ) || $mobile_fallback;

		$dates_classes = 'gg-booking-appointment-dates';
		if ( 'calendar' === $date_view ) {
			$dates_classes .= ' gg-booking-appointment-dates--calendar';
			if ( $mobile_fallback ) {
				$dates_classes .= ' gg-booking-appointment-dates--mobile-strip';
			}
		}

		// Side-by-side (Calendly): the scheduler becomes a 2-col grid on desktop
		// (calendar left, times right); stacks otherwise. The book/payment panel
		// stays full-width below, so it sits OUTSIDE this wrapper.
		$is_split = ( 'calendar' === $date_view && 'split' === (string) ( $settings['calendar_layout'] ?? 'split' ) );
		printf(
			'<div class="gg-booking-appointment-scheduler%s">',
			$is_split ? ' gg-booking-appointment-scheduler--split' : ''
		);

		printf(
			'<div class="%s" data-date-view="%s" data-initial-date="%s">',
			esc_attr( $dates_classes ),
			esc_attr( $date_view ),
			esc_attr( $initial_date )
		);

		if ( 'calendar' === $date_view ) {
			self::render_calendar( $rows, $today, $days_ahead, $initial_date, $site_tz );
		}

		if ( $render_strip ) {
			echo '<div class="gg-booking-appointment-date-strip" role="tablist">';
			for ( $i = 0; $i < $days_ahead; $i++ ) {
				$d         = $today->modify( '+' . $i . ' day' );
				$date_iso  = $d->format( 'Y-m-d' );
				$is_active = ( $date_iso === $initial_date );
				$day_label = wp_date( 'D', $d->getTimestamp(), $site_tz );
				$dom_label = wp_date( 'M j', $d->getTimestamp(), $site_tz );
				printf(
					'<button type="button" class="gg-booking-appointment-day%s" data-date="%s" role="tab" aria-selected="%s">
						<span class="gg-booking-appointment-day-name">%s</span>
						<span class="gg-booking-appointment-day-date">%s</span>
					</button>',
					$is_active ? ' is-active' : '',
					esc_attr( $date_iso ),
					$is_active ? 'true' : 'false',
					esc_html( $day_label ),
					esc_html( $dom_label )
				);
			}
			echo '</div>';
		}

		echo '</div>'; // .gg-booking-appointment-dates

		// Slot grid (filled in by JS). The "Available times" heading shows only
		// in the side-by-side layout (CSS-gated) where the times form a distinct
		// right column.
		echo '<div class="gg-booking-appointment-slot-column">';
		echo '<p class="gg-booking-appointment-slot-heading">' . esc_html__( 'Available times', 'gather-grove-booking' ) . '</p>';
		echo '<div class="gg-booking-appointment-slot-grid" aria-live="polite">';
		echo '<p class="gg-booking-appointment-slot-status">' . esc_html__( 'Loading slots…', 'gather-grove-booking' ) . '</p>';
		echo '</div>';
		echo '</div>'; // .gg-booking-appointment-slot-column

		echo '</div>'; // .gg-booking-appointment-scheduler

		// Payment + book panel (revealed after a slot is picked).
		echo '<div class="gg-booking-appointment-book-panel" style="display:none;">';

		echo '<div class="gg-booking-appointment-selected-slot"></div>';

		
		// service's intake form renders inline inside the book panel; the JS
		// listens for Forms' gg-forms:submitted event, captures the entry
		// uuid, and sends it with the booking payload. Guests included —
		// possession of the uuid is the proof, no account needed. Rule 138:
		// this is UX; BookingService Step 2c-3 enforces server-side. The form
		// is dispatched via Forms' shortcode (never Forms classes — rule 152;
		// the Courses lesson form block set the do_shortcode precedent).
		

		// Guest name + email (Phase 2.2). Presence of these inputs is the JS's
		// signal to send guest_name/guest_email; logged-in bookings omit them.
		if ( $is_guest ) {
			echo '<div class="gg-booking-appointment-guest-fields">';
			echo '<label class="gg-booking-appointment-guest-label">' . esc_html__( 'Your name', 'gather-grove-booking' );
			echo '<input type="text" class="gg-booking-appointment-guest-name" autocomplete="name" required>';
			echo '</label>';
			echo '<label class="gg-booking-appointment-guest-label">' . esc_html__( 'Your email', 'gather-grove-booking' );
			echo '<input type="email" class="gg-booking-appointment-guest-email" autocomplete="email" required>';
			echo '</label>';
			echo '</div>';
		}

		// Phone field — shown (and required) when booking.require_phone is on, for
		// guests AND logged-in bookers alike (pre-filled from a number already on
		// file). The presence of this input tells the appointment JS to forward
		// guest_phone; the server re-enforces in create_appointment().
		if ( ClientService::phone_required() ) {
			$viewer_phone = $is_guest ? '' : ClientService::get_phone( $client_id );
			echo '<div class="gg-booking-appointment-guest-fields gg-booking-appointment-phone-row">';
			echo '<label class="gg-booking-appointment-guest-label">' . esc_html__( 'Phone', 'gather-grove-booking' );
			echo '<input type="tel" class="gg-booking-appointment-guest-phone" autocomplete="tel" value="' . esc_attr( $viewer_phone ) . '" required>';
			echo '</label>';
			echo '</div>';
		}

		// Family Accounts (spec §3.1): "Who is this for?" member selector for a
		// logged-in payer. Guests never have one ($is_guest → $client_id is 0).
		// No-op when gated; with an empty household it collapses to the compact
		// "+ Add a family member" affordance. Studio can hide it via the picker
		// toggle — SWITCHER off-value is '' not 'no', so test the explicit 'yes'
		// (was `'no' !== …`, always true for the empty off-value → toggle never hid).
		if ( ! $is_guest && 'yes' === ( $settings['show_household_selector'] ?? 'yes' ) ) {
			\GatherGrove\Booking\Frontend\HouseholdSelector::render( $client_id );
		}

		// Payment method picker — server-side compute available methods.
		$balance         = BalanceService::get_balance( $client_id );
		$allow_overdraft = (bool) get_post_meta( $service_id, 'gg_service_allow_balance_overdraft', true );
		$has_stripe      = '' !== (string) SettingsManager::get( 'payments.stripe_publishable_key', '' );

		echo '<div class="gg-booking-appointment-payment">';
		echo '<label for="gg-booking-appt-payment-method">' . esc_html__( 'Payment Method', 'gather-grove-booking' ) . '</label>';
		echo '<select id="gg-booking-appt-payment-method" class="gg-booking-select">';

		if ( $price <= 0 ) {
			echo '<option value="free" selected>' . esc_html__( 'Free', 'gather-grove-booking' ) . '</option>';
		} else {
			// Service Packs (#70): one option per owned, live pack that covers
			// this service — "Use <Pack> (N of M remaining)". Offered for the
			// viewer (self) only in v1 and selected by default; the member
			// selector JS drops these options while a household member is
			// picked. Guests never see packs. memberships-and-packs
			
			$has_pack_opt = false;
			$bundle_offers = [];
			

			$balance_covers   = $balance >= $price;
			// Guests have no studio-credit account, so never offer balance to
			// them (Phase 2.2) — they pay by card or it's free.
			$show_balance_opt = ! $is_guest && $client_id > 0 && ( $balance_covers || $allow_overdraft );

			if ( $show_balance_opt ) {
				// A studio that is a name ("Alana") reads "Credit balance with
				// Alana", not "Alana credit balance".
				$studio_is_name = \GatherGrove\Booking\Utilities\LabelHelper::studio_is_name();
				if ( $balance_covers ) {
					$label = sprintf(
						$studio_is_name
							? /* translators: 1: formatted balance amount, 2: the studio's name (e.g. "Alana") */ __( 'Credit balance with %2$s (%1$s available)', 'gather-grove-booking' )
							: /* translators: 1: formatted balance amount, 2: the studio's word for itself (e.g. "Studio") */ __( '%2$s credit balance (%1$s available)', 'gather-grove-booking' ),
						CurrencyHelper::format( $balance, $currency ),
						\GatherGrove\Booking\Utilities\LabelHelper::studio_singular()
					);
				} else {
					$shortfall = $price - $balance;
					$label     = sprintf(
						$studio_is_name
							? /* translators: 1: balance available, 2: amount that will be owed, 3: the studio's name (e.g. "Alana") */ __( 'Credit balance with %3$s (%1$s available — %2$s due)', 'gather-grove-booking' )
							: /* translators: 1: balance available, 2: amount that will be owed, 3: the studio's word for itself (e.g. "Studio") */ __( '%3$s credit balance (%1$s available — %2$s due)', 'gather-grove-booking' ),
						CurrencyHelper::format( $balance, $currency ),
						CurrencyHelper::format( $shortfall, $currency ),
						\GatherGrove\Booking\Utilities\LabelHelper::studio_singular()
					);
				}
				// data-balance-client-id (= the viewer/self) lets the Phase 2
				// submit forwarding + member re-resolution treat this consistently
				// with the member/payer options the funding endpoint returns.
				printf(
					'<option value="balance" data-balance-client-id="%d" data-balance-owner="self"%s>%s</option>',
					(int) $client_id,
					( $has_stripe || $has_pack_opt ) ? '' : ' selected',
					esc_html( $label )
				);
			}

			if ( $has_stripe ) {
				if ( $deposit['has_deposit'] ) {
					$stripe_label = sprintf(
						/* translators: 1: deposit amount, 2: remaining balance due at appointment */
						__( 'Pay %1$s deposit now (%2$s due at appointment)', 'gather-grove-booking' ),
						CurrencyHelper::format( $deposit['deposit_amount'], $currency ),
						CurrencyHelper::format( $deposit['balance_due'], $currency )
					);
				} else {
					$stripe_label = sprintf(
						/* translators: %s: price */
						__( 'Pay %s with card', 'gather-grove-booking' ),
						CurrencyHelper::format( $price, $currency )
					);
				}
				printf( '<option value="stripe"%s>%s</option>', $has_pack_opt ? '' : ' selected', esc_html( $stripe_label ) );
			}

			
		}

		echo '</select>';

		if ( ! empty( $bundle_offers ) ) {
			self::render_bundle_block( $currency );
		}

		if ( $deposit['has_deposit'] ) {
			echo '<p class="gg-booking-appointment-deposit-note" data-payment-hint="stripe">';
			echo esc_html( sprintf(
				/* translators: 1: deposit amount, 2: total price */
				__( 'Card payment: %1$s deposit now, %2$s total. The remaining balance is settled at your appointment.', 'gather-grove-booking' ),
				CurrencyHelper::format( $deposit['deposit_amount'], $currency ),
				CurrencyHelper::format( $price, $currency )
			) );
			echo '</p>';
		}

		echo '</div>';

		// Promo code row (#181) — own block, own JS wiring (wirePromo in
		// gg-booking-appointment-booking.js). Rendered for guests and members.
		if ( $price > 0 && 'yes' === ( $settings['show_promo_code'] ?? 'yes' ) && self::appointment_promos_available() ) {
			self::render_promo_row( $service_id, $price, $currency, $deposit );
		}

		// Stripe card mount — present only when configured. Hidden until method=stripe.
		if ( $has_stripe && $price > 0 ) {
			echo '<div class="gg-booking-appointment-card-wrapper" style="display:none;">';
			echo '<label for="gg-booking-appt-card-element">' . esc_html__( 'Card Details', 'gather-grove-booking' ) . '</label>';
			echo '<div id="gg-booking-appt-card-element" class="gg-booking-card-element"></div>';
			echo '<div class="gg-booking-appointment-card-errors" role="alert"></div>';
			echo '</div>';
		}

		echo '<label class="gg-booking-appointment-notes-label">' . esc_html__( 'Notes (optional)', 'gather-grove-booking' ) . '</label>';
		echo '<textarea class="gg-booking-appointment-notes" rows="2"></textarea>';

		// Honeypot — hidden off-screen via .gg-booking-hp; humans don't fill it,
		// bots do. Forwarded as gg_check by the appointment JS and rejected in
		// AppointmentsController::create_appointment (mirrors the booking form).
		echo '<input type="text" name="gg_check" value="" tabindex="-1" autocomplete="off" aria-hidden="true" class="gg-booking-hp gg-booking-appointment-hp" />';

		// Signed render-time stamp backing the controller's time-trap. Pairs
		// with the honeypot: the decoy catches bots that fill every field, this
		// catches the ones that submit faster than a human could have read the
		// form. Safe behind a page cache — an aged stamp only ever passes.
		printf(
			'<input type="hidden" name="gg_ts" value="%s" class="gg-booking-appointment-ts" />',
			esc_attr( \GatherGrove\Booking\Utilities\SubmissionStamp::issue() )
		);

		$book_label = trim( (string) ( $settings['book_button_label'] ?? '' ) );
		if ( '' === $book_label ) {
			$book_label = sprintf(
				/* translators: %s: service label e.g. "Appointment" / "Reservation" */
				__( 'Book %s', 'gather-grove-booking' ),
				LabelHelper::service_singular_for( $service_id )
			);
		}
		printf(
			'<button type="button" class="gg-booking-appointment-book-btn">%s</button>',
			esc_html( $book_label )
		);

		// Cancellation policy (Stage 3.F) — rendered below the book panel
		// so customers see it before submitting.
		$cancel_policy = trim( (string) get_post_meta( $service_id, 'gg_service_cancellation_policy', true ) );
		if ( '' !== $cancel_policy ) {
			echo '<div class="gg-booking-appointment-policy"><strong>' . esc_html__( 'Cancellation policy:', 'gather-grove-booking' ) . '</strong> ';
			echo esc_html( $cancel_policy ) . '</div>';
		}

		echo '<div class="gg-booking-appointment-feedback" role="status"></div>';
		echo '</div>';
	}

	/**
	 * The inline block under the payment select for a bundle purchase: a −/+
	 * quantity stepper (variable packs only) and the live "N sessions × $111 =
	 * $333 · 1 used for this appointment, N−1 saved for later" line. Hidden
	 * until a bundle option is selected.
	 */
	private static function render_bundle_block( string $currency ): void {
		printf( '<div class="gg-booking-appointment-bundle" data-currency="%s" style="display:none;">', esc_attr( $currency ) );
		echo '<div class="gg-booking-appointment-bundle-stepper gg-booking-package-card__qty-stepper">';
		echo '<label class="gg-booking-appointment-bundle-label" for="gg-booking-appt-bundle-qty">' . esc_html__( 'Sessions', 'gather-grove-booking' ) . '</label>';
		echo '<button type="button" class="gg-booking-package-card__qty-btn gg-booking-appointment-bundle-minus" aria-label="' . esc_attr__( 'Fewer sessions', 'gather-grove-booking' ) . '">&minus;</button>';
		echo '<input type="number" id="gg-booking-appt-bundle-qty" class="gg-booking-package-card__qty-input gg-booking-appointment-bundle-qty" inputmode="numeric" value="1" min="1" />';
		echo '<button type="button" class="gg-booking-package-card__qty-btn gg-booking-appointment-bundle-plus" aria-label="' . esc_attr__( 'More sessions', 'gather-grove-booking' ) . '">+</button>';
		echo '</div>';
		echo '<p class="gg-booking-appointment-bundle-summary" role="status"></p>';
		echo '</div>';
	}

	/**
	 * True when at least one active promo code can apply to appointments
	 * ('all', or a set that includes 'appointments' — rule 170). Gates the
	 * promo row so a studio with no codes never renders an empty field.
	 */
	private static function appointment_promos_available(): bool {
		return \GatherGrove\Booking\Models\PromoCode::any_active_for_context(
			\GatherGrove\Booking\Services\PromoCodeService::CONTEXT_APPOINTMENTS
		);
	}

	/**
	 * The promo input + Apply + feedback + live Total line (#181). The data-*
	 * attributes carry what the JS needs to recompute the total and the
	 * deposit client-side after /promo/validate answers; the server recomputes
	 * both from the service price regardless (rule 68).
	 *
	 * @param array{has_deposit:bool,deposit_amount:float,total_amount:float,balance_due:float,type:string} $deposit
	 */
	private static function render_promo_row( int $service_id, float $price, string $currency, array $deposit ): void {
		$deposit_type  = (string) get_post_meta( $service_id, 'gg_service_deposit_type', true );
		$deposit_value = (float) get_post_meta( $service_id, 'gg_service_deposit_value', true );

		printf(
			'<div class="gg-booking-promo-row gg-booking-appointment-promo" data-gg-appt-promo="1" data-service-id="%d" data-price="%s" data-currency="%s" data-deposit-type="%s" data-deposit-value="%s">',
			absint( $service_id ),
			esc_attr( number_format( $price, 2, '.', '' ) ),
			esc_attr( $currency ),
			esc_attr( in_array( $deposit_type, [ 'percent', 'fixed' ], true ) ? $deposit_type : 'none' ),
			esc_attr( number_format( $deposit_value, 2, '.', '' ) )
		);
		echo '<label class="gg-booking-appointment-promo-label" for="gg-booking-appt-promo-code">' . esc_html__( 'Gift card or promo code', 'gather-grove-booking' ) . '</label>';
		echo '<div class="gg-booking-promo-input-wrap">';
		echo '<input type="text" id="gg-booking-appt-promo-code" class="gg-booking-input gg-booking-promo-input gg-booking-appointment-promo-input" placeholder="' . esc_attr__( 'Gift card or promo code', 'gather-grove-booking' ) . '" autocomplete="off">';
		echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-promo-apply-btn gg-booking-appointment-promo-apply">' . esc_html__( 'Apply', 'gather-grove-booking' ) . '</button>';
		echo '</div>';
		echo '<div class="gg-booking-promo-feedback gg-booking-appointment-promo-feedback" role="status"></div>';

		// Live total. Static markup carries the undiscounted figures; the JS
		// rewrites the amounts after a code applies (and restores on Remove).
		echo '<div class="gg-booking-appointment-total" aria-live="polite">';
		echo '<span class="gg-booking-appointment-total-label">' . esc_html__( 'Total', 'gather-grove-booking' ) . '</span> ';
		echo '<span class="gg-booking-appointment-total-original" style="display:none;"></span>';
		echo '<span class="gg-booking-appointment-total-final">' . esc_html( CurrencyHelper::format( $price, $currency ) ) . '</span>';
		if ( $deposit['has_deposit'] ) {
			echo '<span class="gg-booking-appointment-total-deposit"> · ';
			echo esc_html( sprintf(
				/* translators: %s: deposit amount */
				__( '%s deposit now', 'gather-grove-booking' ),
				CurrencyHelper::format( $deposit['deposit_amount'], $currency )
			) );
			echo '</span>';
		}
		echo '</div>';
		echo '</div>';
	}

	/**
	 * Renders the Calendly-style month grid (rule 147 A1b). One panel per month
	 * spanned by the booking window [today, today+days_ahead]; the first is
	 * visible, the rest carry `hidden` and the JS prev/next nav toggles them.
	 * Bookable cells are `.gg-booking-appointment-day[data-date]` (same buttons
	 * as the strip → Day Button Kit styles them + the JS day-click handler wires
	 * them); out-of-window / never-offered days render as muted, inert cells.
	 *
	 * @param array<int, object> $rows  Availability rows from AvailabilityService.
	 */
	private static function render_calendar( array $rows, \DateTimeImmutable $today, int $days_ahead, string $active_date, \DateTimeZone $tz ): void {
		global $wp_locale;

		$start_of_week = (int) get_option( 'start_of_week', 0 ); // 0 = Sunday.
		$today_ymd     = $today->format( 'Y-m-d' );
		$window_end    = $today->modify( '+' . $days_ahead . ' day' );
		$end_ymd       = $window_end->format( 'Y-m-d' );

		// Month-start dates from today's month through the window-end month.
		$months = [];
		$cursor = $today->modify( 'first day of this month' );
		$last   = $window_end->modify( 'first day of this month' );
		while ( $cursor->format( 'Y-m' ) <= $last->format( 'Y-m' ) ) {
			$months[] = $cursor;
			$cursor   = $cursor->modify( 'first day of next month' );
		}
		if ( empty( $months ) ) {
			$months[] = $today->modify( 'first day of this month' );
		}

		echo '<div class="gg-booking-appointment-calendar">';

		// Header — prev / title / next. Nav is driven by JS (panel toggle).
		echo '<div class="gg-booking-appointment-cal-header">';
		printf(
			'<button type="button" class="gg-booking-appointment-cal-nav" data-cal-dir="prev" disabled aria-label="%s">&#8249;</button>',
			esc_attr__( 'Previous month', 'gather-grove-booking' )
		);
		printf(
			'<span class="gg-booking-appointment-cal-title">%s</span>',
			esc_html( wp_date( 'F Y', $months[0]->getTimestamp(), $tz ) )
		);
		printf(
			'<button type="button" class="gg-booking-appointment-cal-nav" data-cal-dir="next"%s aria-label="%s">&#8250;</button>',
			count( $months ) > 1 ? '' : ' disabled',
			esc_attr__( 'Next month', 'gather-grove-booking' )
		);
		echo '</div>';

		// Weekday header row (respects start_of_week + locale).
		echo '<div class="gg-booking-appointment-cal-weekdays" aria-hidden="true">';
		for ( $c = 0; $c < 7; $c++ ) {
			$wd      = ( $start_of_week + $c ) % 7;
			$initial = $wp_locale ? $wp_locale->get_weekday_initial( $wp_locale->get_weekday( $wd ) ) : '';
			echo '<span class="gg-booking-appointment-cal-weekday">' . esc_html( $initial ) . '</span>';
		}
		echo '</div>';

		echo '<div class="gg-booking-appointment-cal-panels">';
		foreach ( $months as $idx => $month_start ) {
			printf(
				'<div class="gg-booking-appointment-cal-panel" data-month-label="%s"%s>',
				esc_attr( wp_date( 'F Y', $month_start->getTimestamp(), $tz ) ),
				0 === $idx ? '' : ' hidden'
			);
			echo '<div class="gg-booking-appointment-cal-grid">';

			$days_in_month = (int) $month_start->format( 't' );
			$first_dow     = (int) $month_start->format( 'w' ); // 0 = Sunday.
			$lead          = ( $first_dow - $start_of_week + 7 ) % 7;

			for ( $b = 0; $b < $lead; $b++ ) {
				echo '<span class="gg-booking-appointment-cal-cell gg-booking-appointment-cal-cell--blank" aria-hidden="true"></span>';
			}

			for ( $day = 1; $day <= $days_in_month; $day++ ) {
				$d        = $month_start->modify( '+' . ( $day - 1 ) . ' day' );
				$ymd      = $d->format( 'Y-m-d' );
				$bookable = ( $ymd >= $today_ymd && $ymd <= $end_ymd && self::service_offers_date( $rows, $d ) );

				if ( $bookable ) {
					printf(
						'<button type="button" class="gg-booking-appointment-day gg-booking-appointment-cal-day%s" data-date="%s" aria-label="%s"><span class="gg-booking-appointment-day-date">%d</span></button>',
						$ymd === $active_date ? ' is-active' : '',
						esc_attr( $ymd ),
						esc_attr( wp_date( 'l, F j', $d->getTimestamp(), $tz ) ),
						esc_html( $day )
					);
				} else {
					printf(
						'<span class="gg-booking-appointment-cal-cell gg-booking-appointment-cal-day--muted" aria-hidden="true">%d</span>',
						esc_html( $day )
					);
				}
			}

			echo '</div>'; // .gg-booking-appointment-cal-grid
			echo '</div>'; // .gg-booking-appointment-cal-panel
		}
		echo '</div>'; // .gg-booking-appointment-cal-panels
		echo '</div>'; // .gg-booking-appointment-calendar
	}

	/**
	 * Cheap "does the studio offer this service on this date?" check — true when
	 * any availability row matches the date's weekday and (if set) its
	 * valid_from / valid_until bounds. Used only to grey never-offered weekdays
	 * in the calendar; a date that passes can still come back with zero open
	 * slots (fully booked), which the slot endpoint reports on click. With NO
	 * availability rows configured, returns true so the whole calendar isn't
	 * greyed out (the slot endpoint reports emptiness instead).
	 *
	 * @param array<int, object> $rows
	 */
	/**
	 * The date-specific hours of the service render_picker() is drawing, so
	 * the day strip and calendar grey out a closed date and light up an
	 * extra one (DateOverrides).
	 *
	 * @var array<string, array{closed:bool, windows:list<mixed>}>
	 */
	private static array $picker_overrides = [];

	private static function service_offers_date( array $rows, \DateTimeImmutable $date ): bool {
		return \GatherGrove\Booking\Services\Slots\BookingRules::offers_date( $rows, $date->format( 'Y-m-d' ), self::$picker_overrides );
	}

	private static function render_login_gate(): void {
		$permalink = get_permalink();
		$login_url = wp_login_url( $permalink ? $permalink : home_url( '/' ) );
		echo '<div class="gg-booking-appointment-gate gg-booking-appointment-gate--login">';
		echo '<p>' . esc_html__( 'Please log in to book this appointment.', 'gather-grove-booking' ) . '</p>';
		// data-gg-login opens the chained login modal (GGLogin, PR-B); the
		// href stays as the JS-off / no-modal fallback. On success the page
		// reloads and the gate clears. The "Create account" sibling
		// (data-gg-register) opens the same modal on the register view
		// (rule 148) so logged-out visitors can sign up in-flow.
		printf(
			'<a class="gg-booking-btn gg-booking-btn--primary gg-booking-appointment-login-btn" href="%s" data-gg-login="1">%s</a>',
			esc_url( $login_url ),
			esc_html__( 'Log In', 'gather-grove-booking' )
		);
		printf(
			'<a class="gg-booking-btn gg-booking-btn--secondary gg-booking-appointment-register-btn" href="%s" data-gg-register="1">%s</a>',
			esc_url( $login_url ),
			esc_html__( 'Create account', 'gather-grove-booking' )
		);
		echo '</div>';
	}

	private static function render_membership_gate( array $required_memberships ): void {
		// ggrove_package has no public single, so each plan deep-links to the
		// Memberships page anchored to that plan (#gg-package-{id}) — the studio's
		// own learn/apply/buy flow lives there. Plain text when no Memberships
		// page is set (see membership-gate-signpost decision). Pure navigation —
		// never a stacked purchase modal over the booker.
		$memberships_url = (string) SettingsManager::get( 'general.memberships_page_url', '' );

		echo '<div class="gg-booking-appointment-gate gg-booking-appointment-gate--membership">';
		echo '<p>' . esc_html__( 'This appointment is reserved for members on one of the qualifying plans:', 'gather-grove-booking' ) . '</p>';
		echo '<ul class="gg-booking-appointment-plan-list">';
		foreach ( $required_memberships as $pid ) {
			$pid = (int) $pid;
			if ( $pid <= 0 || 'publish' !== get_post_status( $pid ) ) {
				continue;
			}
			$name = get_the_title( $pid );
			echo '<li class="gg-booking-appointment-plan-item">';
			if ( '' !== $memberships_url ) {
				echo '<a class="gg-booking-appointment-plan-link" href="' . esc_url( $memberships_url . '#gg-package-' . $pid ) . '">' . esc_html( $name ) . '</a>';
			} else {
				echo esc_html( $name );
			}
			echo '</li>';
		}
		echo '</ul>';
		if ( '' !== $memberships_url ) {
			echo '<a class="gg-booking-btn gg-booking-btn--primary gg-booking-appointment-memberships-btn" href="' . esc_url( $memberships_url ) . '">' . esc_html__( 'View Memberships', 'gather-grove-booking' ) . '</a>';
		}
		echo '</div>';
	}

	/**
	 * The application gate panel (workspace spec §5.1) — shown instead of
	 * the slot picker while the logged-in viewer has no approved Forms
	 * application for this service. 'apply' covers 'none' AND 'declined' —
	 * Forms owns the re-apply rules.
	 *
	 * @param array{state: string, apply_url: string} $cta ApplicationGateService::cta() view model.
	 */
	private static function render_application_gate( array $cta ): void {
		$state = (string) ( $cta['state'] ?? 'apply' );

		echo '<div class="gg-booking-appointment-gate gg-booking-appointment-gate--application">';

		if ( 'pending' === $state ) {
			echo '<p>' . esc_html__( 'Your application has been received — we\'ll email you once it\'s reviewed.', 'gather-grove-booking' ) . '</p>';
		} elseif ( 'blocked' === $state ) {
			echo '<p>' . esc_html( sprintf( /* translators: %s: the studio with its determiner (e.g. "the studio"), or its name alone when the studio is a name (e.g. "Alana") */ __( 'This service requires an approved application, and applications are currently unavailable. Please contact %s.', 'gather-grove-booking' ), \GatherGrove\Booking\Utilities\LabelHelper::studio_ref( 'the' ) ) ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'This service requires an approved application before you can book it.', 'gather-grove-booking' ) . '</p>';
			$apply_url = (string) ( $cta['apply_url'] ?? '' );
			if ( '' !== $apply_url ) {
				echo '<a class="gg-booking-btn gg-booking-btn--primary gg-booking-appointment-apply-btn" href="' . esc_url( $apply_url ) . '">' . esc_html__( 'Apply', 'gather-grove-booking' ) . '</a>';
			}
		}

		echo '</div>';
	}

	private static function render_waiver_gate( array $unsigned ): void {
		echo '<div class="gg-booking-appointment-gate gg-booking-appointment-gate--waiver">';
		echo '<p>' . esc_html__( 'Please sign the required waivers before booking.', 'gather-grove-booking' ) . '</p>';
		echo '<ul class="gg-booking-appointment-waiver-list">';
		foreach ( $unsigned as $wid ) {
			$wid = (int) $wid;
			if ( $wid <= 0 ) {
				continue;
			}
			// Each unsigned waiver gets a "Review & Sign" button wired to the
			// shared core-JS modal flow (GET/POST /waivers/{id}). data-gg-reload
			// re-evaluates the gate after signing so the booker appears.
			$version = (string) get_post_meta( $wid, 'gg_waiver_version', true );
			echo '<li class="gg-booking-appointment-waiver-item">';
			echo '<span class="gg-booking-appointment-waiver-name">' . esc_html( get_the_title( $wid ) ) . '</span>';
			printf(
				'<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-sign-waiver-btn" data-waiver-id="%d" data-version="%s" data-gg-reload="1">%s</button>',
				esc_attr( $wid ),
				esc_attr( $version ),
				esc_html__( 'Review &amp; Sign', 'gather-grove-booking' )
			);
			echo '</li>';
		}
		echo '</ul>';
		echo '</div>';
	}

	/**
	 * The pre-booking intake step inside the book panel (spec §4.4). Renders
	 * the service's Forms intake form via its shortcode with the service_id
	 * placement hint; pre-satisfied (collapsed to a confirmation line) when
	 * the viewer already holds an unconsumed submission. When Forms is
	 * unavailable and the fallback is 'block', renders the unavailable notice
	 * instead — the server refuses regardless.
	 *
	 * @param array{form_uuid: string, page_url: string, hint_att: string, blocked: bool, satisfied_entry_uuid: string} $config
	 */
	private static function render_intake_step( array $config, int $service_id ): void {
		if ( $config['blocked'] ) {
			echo '<div class="gg-booking-appointment-gate gg-booking-appointment-gate--intake">';
			echo '<p>' . esc_html( sprintf( /* translators: %s: the studio with its determiner (e.g. "the studio"), or its name alone when the studio is a name (e.g. "Alana") */ __( 'Booking is temporarily unavailable — this appointment requires a short intake form and forms are offline. Please contact %s.', 'gather-grove-booking' ), \GatherGrove\Booking\Utilities\LabelHelper::studio_ref( 'the' ) ) ) . '</p>';
			echo '</div>';
			return;
		}

		$satisfied = '' !== $config['satisfied_entry_uuid'];

		printf(
			'<div class="gg-booking-appointment-intake%s" data-intake-form-uuid="%s" data-intake-entry-uuid="%s">',
			$satisfied ? ' is-complete' : '',
			esc_attr( $config['form_uuid'] ),
			esc_attr( $config['satisfied_entry_uuid'] )
		);

		echo '<p class="gg-booking-appointment-intake-heading">' . esc_html__( 'Before you book', 'gather-grove-booking' ) . '</p>';

		printf(
			'<p class="gg-booking-appointment-intake-status"%s>%s</p>',
			$satisfied ? '' : ' style="display:none;"',
			esc_html__( '✓ Thanks — your answers are in.', 'gather-grove-booking' )
		);

		printf( '<div class="gg-booking-appointment-intake-form"%s>', $satisfied ? ' style="display:none;"' : '' );
		if ( shortcode_exists( 'gather_grove_form' ) ) {
			// Forms' shortcode output is fully escaped by Forms' renderers.
			echo do_shortcode(
				sprintf(
					'[gather_grove_form id="%s" %s="%d"]',
					esc_attr( $config['form_uuid'] ),
					sanitize_key( $config['hint_att'] ),
					$service_id
				)
			); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- rendered form markup from Forms' own renderer.
		} elseif ( '' !== $config['page_url'] ) {
			printf(
				'<p><a class="gg-booking-btn gg-booking-btn--secondary" href="%s">%s</a></p>',
				esc_url( $config['page_url'] ),
				esc_html__( 'Answer the intake questions', 'gather-grove-booking' )
			);
		}
		echo '</div>';

		echo '</div>';
	}

	private function render_editor_placeholder( array $settings, int $real_service_id = 0 ): void {
		$display = (string) ( $settings['render_mode'] ?? 'modal' );
		$state   = $this->gg_preview_state( $settings );

		// Modal display: the on-page element is the "Book" button (the form opens
		// in a popup). Show the button preview by default — but the Preview State
		// switcher OVERRIDES it, so picking any specific state (gates / guest /
		// confirmed) previews that state for styling even in Modal display. The
		// live popup now carries this widget's element-id scope (render_modal_host
		// → panelClass), so these per-widget Style controls reach the popup too —
		// what you style here is what the popup shows.
		if ( 'modal' === $display && 'flow' === $state ) {
			$label = trim( (string) ( $settings['modal_button_label'] ?? '' ) );
			if ( '' === $label ) {
				$label = sprintf(
					/* translators: %s: service label e.g. "Appointment" */
					esc_html__( 'Book %s', 'gather-grove-booking' ),
					LabelHelper::service_singular()
				);
			}
			// Editor canvas: route the preview root through the seam too, so a chosen
			// palette recolours the in-editor preview — not just the live front end
			// (the 3c editor-canvas gap this seam closes).
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
			echo wp_kses( $this->gg_widget_wrapper_open(
				$settings,
				array(
					'base'         => 'gg-booking-widget-inner gg-booking-appointment-widget gg-booking-appointment-widget--editor gg-booking-appointment-host-preview',
					'marker'       => 'gg-booking--gg',
				)
			), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
			echo '<div class="gg-booking-appointment-trigger-wrap">';
			printf(
				'<a class="gg-booking-btn gg-booking-btn--primary gg-booking-appointment-modal-trigger" href="#">%s</a>',
				esc_html( $label )
			);
			echo '</div>';
			echo '<p class="gg-booking-appointment-description">' . esc_html__( 'This button opens the booker in a popup. A Services Showcase on the same page can open it too. The popup uses this widget’s Style settings. Pick a specific Preview State above to preview + style the gate / form states here.', 'gather-grove-booking' ) . '</p>';
			echo '</div>';
			return;
		}

		// Force-state preview class (gg-force-hover / -focus / -selected) on the
		// inner root so descendant buttons / inputs / date+slot toggles show the
		// state without interaction (editor only).
		$force = $this->gg_interactive_state_class( $settings );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
		echo wp_kses( $this->gg_widget_wrapper_open(
			$settings,
			array(
				'base'         => 'gg-booking-widget-inner gg-booking-appointment-widget gg-booking-appointment-widget--editor',
				'extra'        => $force,
				'marker'       => 'gg-booking--gg',
			)
		), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );

		// Picker source (A2): preview the service dropdown above the sample form
		// (the live widget loads the chosen service's form below it). Disabled in
		// the editor; same classes as the live picker so it styles identically.
		if ( 'picker' === (string) ( $settings['service_source'] ?? 'pinned' ) ) {
			printf(
				'<label class="gg-booking-appointment-picker-label">%s</label>',
				esc_html( sprintf(
					/* translators: %s: service label */
					esc_html__( 'Choose %s', 'gather-grove-booking' ),
					LabelHelper::service_singular()
				) )
			);
			echo '<select class="gg-booking-appointment-picker-select gg-booking-select" disabled><option>' . esc_html__( '— Select —', 'gather-grove-booking' ) . '</option></select>';
		}

		// Confirmed replaces the whole form with the success card; every other
		// state keeps the service header above it (mirrors the live render).
		if ( 'confirmed' === $state ) {
			$this->render_placeholder_confirmed();
			echo '</div>';
			return;
		}

		$this->render_placeholder_header( $settings, $real_service_id );

		switch ( $state ) {
			case 'login':
				$this->render_placeholder_login_gate();
				break;
			case 'membership':
				$this->render_placeholder_membership_gate();
				break;
			case 'waiver':
				$this->render_placeholder_waiver_gate();
				break;
			case 'guest':
				$this->render_placeholder_flow( $settings, true );
				break;
			case 'flow':
			default:
				$this->render_placeholder_flow( $settings, false );
				break;
		}

		echo '</div>';
	}

	private function render_placeholder_header( array $settings, int $real_service_id = 0 ): void {
		// Sample defaults — raw values, escaped at output below. Description is
		// HTML (echoed raw, mirroring the live render at render_inner()).
		$title       = __( 'Reiki Session', 'gather-grove-booking' );
		$description = '<p>' . esc_html__( 'A restorative energy-balancing session in a calm, private room. Sample copy shown for styling.', 'gather-grove-booking' ) . '</p>';
		$price       = '$90.00';
		$duration    = DurationFormatter::format( 60 );

		// Real-data preview swaps in the resolved service's actual title /
		// description / price / duration so the canvas shows the studio's real
		// service. The scheduler + book panel below stay the inert mock either
		// way — form fields never go live in the editor.
		if ( $real_service_id > 0 ) {
			$service = get_post( $real_service_id );
			if ( $service instanceof \WP_Post ) {
				$title       = $service->post_title;
				// Same meta-first resolution as the live render above.
				$resolved    = ServiceDescription::resolve( $real_service_id, $service );
				$description = '' !== $resolved
					? wp_kses_post( wpautop( $resolved ) )
					: '';

				$currency = (string) SettingsManager::get( 'general.currency', 'USD' );
				$price_v  = (float) get_post_meta( $real_service_id, 'gg_service_price', true );
				$price    = $price_v > 0
					? CurrencyHelper::format( $price_v, $currency )
					: __( 'Free', 'gather-grove-booking' );

				$dur_v    = (int) get_post_meta( $real_service_id, 'gg_service_duration_min', true );
				$duration = DurationFormatter::format( $dur_v );
			}
		}

		if ( 'yes' === ( $settings['show_service_title'] ?? 'yes' ) ) {
			echo '<h2 class="gg-booking-appointment-title">' . esc_html( $title ) . '</h2>';
		}
		if ( 'yes' === ( $settings['show_service_description'] ?? 'yes' ) && '' !== $description ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $description is HTML by design, already escaped at assignment (wp_kses_post( wpautop(...) ) for real data; sample copy is a <p> wrapper around esc_html__'d text), mirroring the live render at render_inner().
			echo wp_kses( '<div class="gg-booking-appointment-description">' . $description . '</div>', \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
		}
		echo '<div class="gg-booking-appointment-meta">';
		if ( 'yes' === ( $settings['show_price'] ?? 'yes' ) ) {
			echo '<span class="gg-booking-appointment-price">' . esc_html( $price ) . '</span>';
		}
		if ( 'yes' === ( $settings['show_duration'] ?? 'yes' ) && '' !== $duration ) {
			echo '<span class="gg-booking-appointment-duration">' . esc_html( $duration ) . '</span>';
		}
		echo '</div>';
	}

	private function render_placeholder_flow( array $settings, bool $is_guest ): void {
		// Real dates from today, capped at 10 for a tidy strip (it scrolls), so
		// the Days Ahead setting visibly changes the preview.
		$days = max( 1, min( 10, (int) ( $settings['days_ahead'] ?? 14 ) ) );
		$tz   = wp_timezone();
		try {
			$today = new \DateTimeImmutable( 'now', $tz );
		} catch ( \Throwable $e ) {
			$today = new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		}

		// Effective preview surface: the editor-only "Preview: Date Picker"
		// override wins; "match" follows the live Date Picker Style. Side-by-side
		// follows the live Calendar Layout (so toggling it previews here too).
		$preview_dp = (string) ( $settings['preview_date_picker'] ?? 'match' );
		$eff_view   = ( 'match' === $preview_dp ) ? (string) ( $settings['date_view'] ?? 'strip' ) : $preview_dp;
		$is_split   = ( 'calendar' === $eff_view && 'split' === (string) ( $settings['calendar_layout'] ?? 'split' ) );

		printf(
			'<div class="gg-booking-appointment-scheduler%s">',
			$is_split ? ' gg-booking-appointment-scheduler--split' : ''
		);

		// Calendar mode previews the month-grid mock; otherwise the day strip.
		if ( 'calendar' === $eff_view ) {
			$this->render_placeholder_calendar_mock( $today, $tz );
		} else {
			echo '<div class="gg-booking-appointment-dates"><div class="gg-booking-appointment-date-strip">';
			for ( $i = 0; $i < $days; $i++ ) {
				$d = $today->modify( '+' . $i . ' day' );
				printf(
					'<button type="button" class="gg-booking-appointment-day%s">
						<span class="gg-booking-appointment-day-name">%s</span>
						<span class="gg-booking-appointment-day-date">%s</span>
					</button>',
					0 === $i ? ' is-active' : '',
					esc_html( wp_date( 'D', $d->getTimestamp(), $tz ) ),
					esc_html( wp_date( 'M j', $d->getTimestamp(), $tz ) )
				);
			}
			echo '</div></div>';
		}

		echo '<div class="gg-booking-appointment-slot-column">';
		echo '<p class="gg-booking-appointment-slot-heading">' . esc_html__( 'Available times', 'gather-grove-booking' ) . '</p>';
		echo '<div class="gg-booking-appointment-slot-grid">';
		foreach ( [ '9:00 AM', '9:30 AM', '10:00 AM', '10:30 AM', '11:00 AM', '11:30 AM' ] as $idx => $t ) {
			printf(
				'<button type="button" class="gg-booking-appointment-slot%s">%s</button>',
				0 === $idx ? ' is-selected' : '',
				esc_html( $t )
			);
		}
		echo '</div>';
		echo '</div>'; // .gg-booking-appointment-slot-column

		echo '</div>'; // .gg-booking-appointment-scheduler

		$this->render_placeholder_book_panel( $settings, $is_guest );
	}

	/**
	 * Editor-only month-grid mock (rule 9 / 117) — same class names as the live
	 * calendar so the Date Picker style controls (Day Button Kit, etc.) preview
	 * against it. Non-functional: nav is disabled, cells don't navigate.
	 */
	private function render_placeholder_calendar_mock( \DateTimeImmutable $today, \DateTimeZone $tz ): void {
		global $wp_locale;
		$start_of_week = (int) get_option( 'start_of_week', 0 );
		$month_start   = $today->modify( 'first day of this month' );
		$days_in_month = (int) $month_start->format( 't' );
		$first_dow     = (int) $month_start->format( 'w' );
		$lead          = ( $first_dow - $start_of_week + 7 ) % 7;
		$today_dom     = (int) $today->format( 'j' );

		echo '<div class="gg-booking-appointment-dates gg-booking-appointment-dates--calendar">';
		echo '<div class="gg-booking-appointment-calendar">';

		echo '<div class="gg-booking-appointment-cal-header">';
		echo '<button type="button" class="gg-booking-appointment-cal-nav" disabled aria-hidden="true">&#8249;</button>';
		echo '<span class="gg-booking-appointment-cal-title">' . esc_html( wp_date( 'F Y', $today->getTimestamp(), $tz ) ) . '</span>';
		echo '<button type="button" class="gg-booking-appointment-cal-nav" aria-hidden="true">&#8250;</button>';
		echo '</div>';

		echo '<div class="gg-booking-appointment-cal-weekdays" aria-hidden="true">';
		for ( $c = 0; $c < 7; $c++ ) {
			$wd      = ( $start_of_week + $c ) % 7;
			$initial = $wp_locale ? $wp_locale->get_weekday_initial( $wp_locale->get_weekday( $wd ) ) : '';
			echo '<span class="gg-booking-appointment-cal-weekday">' . esc_html( $initial ) . '</span>';
		}
		echo '</div>';

		echo '<div class="gg-booking-appointment-cal-panels"><div class="gg-booking-appointment-cal-panel"><div class="gg-booking-appointment-cal-grid">';
		for ( $b = 0; $b < $lead; $b++ ) {
			echo '<span class="gg-booking-appointment-cal-cell gg-booking-appointment-cal-cell--blank" aria-hidden="true"></span>';
		}
		for ( $day = 1; $day <= $days_in_month; $day++ ) {
			// Past days muted; today active; weekends (sample) muted to show the
			// greyed-out treatment in the canvas.
			$d       = $month_start->modify( '+' . ( $day - 1 ) . ' day' );
			$weekday = (int) $d->format( 'w' );
			$muted   = ( $day < $today_dom ) || ( 0 === $weekday );
			if ( $muted ) {
				printf( '<span class="gg-booking-appointment-cal-cell gg-booking-appointment-cal-day--muted" aria-hidden="true">%d</span>', esc_html( $day ) );
			} else {
				printf(
					'<button type="button" class="gg-booking-appointment-day gg-booking-appointment-cal-day%s"><span class="gg-booking-appointment-day-date">%d</span></button>',
					$day === $today_dom ? ' is-active' : '',
					esc_html( $day )
				);
			}
		}
		echo '</div></div></div>';
		echo '</div></div>';
	}

	private function render_placeholder_book_panel( array $settings, bool $is_guest ): void {
		echo '<div class="gg-booking-appointment-book-panel">';
		echo '<div class="gg-booking-appointment-selected-slot">' . esc_html__( 'Selected: 9:00 AM', 'gather-grove-booking' ) . '</div>';

		if ( $is_guest ) {
			echo '<div class="gg-booking-appointment-guest-fields">';
			echo '<label class="gg-booking-appointment-guest-label">' . esc_html__( 'Your name', 'gather-grove-booking' );
			echo '<input type="text" class="gg-booking-appointment-guest-name" disabled></label>';
			echo '<label class="gg-booking-appointment-guest-label">' . esc_html__( 'Your email', 'gather-grove-booking' );
			echo '<input type="email" class="gg-booking-appointment-guest-email" disabled></label>';
			echo '</div>';
		}

		// Who is this for? — above Payment Method, matching the live render order.
		// The live path calls HouseholdSelector::render(); the preview never
		// called anything, so Show Household Selector did nothing on the canvas
		// and the selector could not be styled. BookingFormWidget already draws
		// the same sample, which is why its toggle previewed and this one did
		// not. Single-select here (an appointment is one person's slot),
		// unlike the class form's multi-select.
		if ( ! $is_guest && 'yes' === ( $settings['show_household_selector'] ?? 'yes' ) ) {
			\GatherGrove\Booking\Frontend\HouseholdSelector::render_editor_sample( false );
		}

		echo '<div class="gg-booking-appointment-payment">';
		echo '<label>' . esc_html__( 'Payment Method', 'gather-grove-booking' ) . '</label>';
		echo '<select class="gg-booking-select" disabled><option>' . esc_html__( 'Pay $90.00 with card', 'gather-grove-booking' ) . '</option></select>';
		echo '</div>';

		echo '<label class="gg-booking-appointment-notes-label">' . esc_html__( 'Notes (optional)', 'gather-grove-booking' ) . '</label>';
		echo '<textarea class="gg-booking-appointment-notes" rows="2" disabled></textarea>';

		printf(
			'<button type="button" class="gg-booking-appointment-book-btn">%s</button>',
			esc_html( $this->placeholder_book_label( $settings ) )
		);

		echo '<div class="gg-booking-appointment-policy"><strong>' . esc_html__( 'Cancellation policy:', 'gather-grove-booking' ) . '</strong> ' . esc_html__( 'Please give 24 hours notice to cancel or reschedule.', 'gather-grove-booking' ) . '</div>';

		echo '</div>';
	}

	private function placeholder_book_label( array $settings ): string {
		$label = trim( (string) ( $settings['book_button_label'] ?? '' ) );
		if ( '' !== $label ) {
			return $label;
		}
		return sprintf(
			/* translators: %s: service label e.g. "Appointment" */
			esc_html__( 'Book %s', 'gather-grove-booking' ),
			LabelHelper::service_singular()
		);
	}

	private function render_placeholder_login_gate(): void {
		// `<a href="#">` (non-navigating) mirrors the live element type so the
		// Stage-2 gate button controls (is_anchor) preview correctly.
		echo '<div class="gg-booking-appointment-gate gg-booking-appointment-gate--login">';
		echo '<p>' . esc_html__( 'Please log in to book this appointment.', 'gather-grove-booking' ) . '</p>';
		echo '<a class="gg-booking-btn gg-booking-btn--primary gg-booking-appointment-login-btn" href="#">' . esc_html__( 'Log In', 'gather-grove-booking' ) . '</a>';
		echo '<a class="gg-booking-btn gg-booking-btn--secondary gg-booking-appointment-register-btn" href="#">' . esc_html__( 'Create account', 'gather-grove-booking' ) . '</a>';
		echo '</div>';
	}

	private function render_placeholder_membership_gate(): void {
		// Mirrors the live gate (plan links + View Memberships CTA) so both the
		// plan-link style and the button style preview. Links are non-navigating.
		echo '<div class="gg-booking-appointment-gate gg-booking-appointment-gate--membership">';
		echo '<p>' . esc_html__( 'This appointment is reserved for members on one of the qualifying plans:', 'gather-grove-booking' ) . '</p>';
		echo '<ul class="gg-booking-appointment-plan-list">';
		echo '<li class="gg-booking-appointment-plan-item"><a class="gg-booking-appointment-plan-link" href="#">' . esc_html__( 'Unlimited Membership', 'gather-grove-booking' ) . '</a></li>';
		echo '<li class="gg-booking-appointment-plan-item"><a class="gg-booking-appointment-plan-link" href="#">' . esc_html__( 'Monthly Pass', 'gather-grove-booking' ) . '</a></li>';
		echo '</ul>';
		echo '<a class="gg-booking-btn gg-booking-btn--primary gg-booking-appointment-memberships-btn" href="#">' . esc_html__( 'View Memberships', 'gather-grove-booking' ) . '</a>';
		echo '</div>';
	}

	private function render_placeholder_waiver_gate(): void {
		// Sample button carries the styling class but NO data-waiver-id, so the
		// delegated core-JS handler short-circuits (no fetch in the editor).
		echo '<div class="gg-booking-appointment-gate gg-booking-appointment-gate--waiver">';
		echo '<p>' . esc_html__( 'Please sign the required waivers before booking.', 'gather-grove-booking' ) . '</p>';
		echo '<ul class="gg-booking-appointment-waiver-list">';
		echo '<li class="gg-booking-appointment-waiver-item">';
		echo '<span class="gg-booking-appointment-waiver-name">' . esc_html__( 'Liability Waiver', 'gather-grove-booking' ) . '</span>';
		echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-sign-waiver-btn">' . esc_html__( 'Review &amp; Sign', 'gather-grove-booking' ) . '</button>';
		echo '</li>';
		echo '</ul>';
		echo '</div>';
	}

	private function render_placeholder_confirmed(): void {
		echo '<div class="gg-booking-appointment-success">';
		echo '<h3>' . esc_html__( 'Appointment booked!', 'gather-grove-booking' ) . '</h3>';
		echo '<p>' . esc_html__( 'Reiki Session · 9:00 AM', 'gather-grove-booking' ) . '</p>';
		echo '<p class="gg-booking-appointment-success-id">' . esc_html__( 'Confirmation #APPT-1042', 'gather-grove-booking' ) . '</p>';
		echo '</div>';
	}
}
