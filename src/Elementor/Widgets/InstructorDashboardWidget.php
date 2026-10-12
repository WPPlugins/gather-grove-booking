<?php
/**
 * Elementor widget — Instructor Dashboard.
 *
 * Shows the logged-in instructor's upcoming sessions with optional client
 * rosters. Only renders live data for users linked to a published
 * ggrove_instructor post; everyone else sees a contextual fallback message.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\Widgets;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\BookingAmountDisplay;
use GatherGrove\Booking\Utilities\RowCachePrimer;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Services\Zoom\ZoomHostStartLink;
use GatherGrove\Core\Elementor\Kit\ButtonControls;
use GatherGrove\Core\Elementor\Kit\LayoutControls;
use GatherGrove\Core\Elementor\Kit\TabControls;
use GatherGrove\Core\Elementor\Kit\EditorPreviewControls;
use GatherGrove\Core\Elementor\Kit\FieldControls;

final class InstructorDashboardWidget extends \Elementor\Widget_Base {

	use ButtonControls;
	use LayoutControls;
	use TabControls;
	use EditorPreviewControls;
	use FieldControls;
	use \GatherGrove\Core\Elementor\Kit\PaletteControls;

	// ---------------------------------------------------------------------------
	// Widget identity
	// ---------------------------------------------------------------------------

	public function get_name(): string {
		return 'gg_instructor_dashboard';
	}

	public function get_title(): string {
		return esc_html__( 'Instructor Dashboard', 'gather-grove-booking' );
	}

	public function get_icon(): string {
		return 'eicon-calendar';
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
		return [ 'gather-grove-booking-core', 'gather-grove-late-cancel-money' ];
	}

	/** @return string[] */
	public function get_style_depends(): array {
		return [ 'gather-grove-booking' ];
	}

	public function get_keywords(): array {
		return [ 'instructor', 'dashboard', 'schedule', 'roster', 'gather grove' ];
	}

	// No get_style_depends() override — this widget's CSS now lives in the
	// always-enqueued main `gather-grove-booking` stylesheet like every other
	// widget (the standalone instructor-dashboard.css was removed at v1.1.65).

	// ---------------------------------------------------------------------------
	// Controls
	// ---------------------------------------------------------------------------

	protected function register_controls(): void {
		$this->register_content_controls();
		$this->register_style_controls();
	}

	private function register_content_controls(): void {
		$this->start_controls_section(
			'section_content',
			[
				'label' => esc_html__( 'Content', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
			]
		);

		$this->add_control(
			'days_ahead',
			[
				'label'       => esc_html__( 'Default Days to Show', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::NUMBER,
				'min'         => 7,
				'max'         => 365,
				'step'        => 1,
				'default'     => 30,
				'description' => esc_html__( 'The window shown when the dashboard first loads. Instructors can widen it (up to "All upcoming") or pick a custom date range themselves via the range filter.', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'show_range_filter',
			[
				'label'        => esc_html__( 'Show Range Filter', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'label_on'     => esc_html__( 'Yes', 'gather-grove-booking' ),
				'label_off'    => esc_html__( 'No', 'gather-grove-booking' ),
				'return_value' => 'yes',
				'default'      => 'yes',
				'description'  => esc_html__( 'Lets instructors choose how far ahead to look (30 days … all upcoming) or pick a custom date range — so a workshop months out is never hidden.', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'show_cancelled',
			[
				'label'        => esc_html__( 'Show Cancelled Classes', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => '',
				'description'  => esc_html__( 'Also list the instructor\'s cancelled sessions (with a Cancelled badge) alongside their upcoming schedule. Off by default.', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'show_roster',
			[
				'label'        => esc_html__( 'Show Client Roster', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			]
		);

		$this->add_control(
			'show_walk_in',
			[
				'label'        => esc_html__( 'Show Walk-in Form', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
				'description'  => esc_html__( 'Lets instructors add a walk-in client to the class from the roster. Respects Settings → Bookings → Instructor Walk-in Billing.', 'gather-grove-booking' ),
				'condition'    => [ 'show_roster' => 'yes' ],
			]
		);

		$this->add_control(
			'show_roster_contact',
			[
				'label'        => esc_html__( 'Show Client Contact Info', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
				'description'  => esc_html__( 'Show each attendee\'s email and phone on the roster so the instructor can reach them about changes.', 'gather-grove-booking' ),
				'condition'    => [ 'show_roster' => 'yes' ],
			]
		);

		$this->add_control(
			'show_cancel_class',
			[
				'label'        => esc_html__( 'Show "Cancel Class" Button', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				// ON by default: this button has always been present, and a
				// studio upgrading into this control must not silently lose it.
				'default'      => 'yes',
				'description'  => esc_html__( 'Lets an instructor cancel one of their own upcoming classes from the dashboard. Booked clients are notified. Turn it off to keep cancellations with the front desk.', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'show_find_a_sub',
			[
				'label'        => esc_html__( 'Show "Find a Sub" Button', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => '',
				'description'  => esc_html__( 'Lets an instructor ask the whole teaching team to cover a class, and lets any other instructor claim it. Off by default so a studio can announce it before it appears.', 'gather-grove-booking' ),
				'condition'    => [ 'show_roster' => 'yes' ],
			]
		);

		$this->add_control(
			'show_roster_payment',
			[
				'label'        => esc_html__( 'Show How They Paid', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => '',
				'description'  => esc_html__( 'Show how each attendee is covered for this class — Pack, Membership, Credit, Paid or Unpaid — and, on a class pack, how many sessions they had left after it. Off by default: it puts a client\'s balance in front of whoever is teaching.', 'gather-grove-booking' ),
				'condition'    => [ 'show_roster' => 'yes' ],
			]
		);

		$this->add_control(
			'show_message_class',
			[
				'label'        => esc_html__( 'Show "Message Class" Form', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
				'description'  => esc_html__( 'Lets instructors email every confirmed participant of a session from the roster.', 'gather-grove-booking' ),
				'condition'    => [ 'show_roster' => 'yes' ],
			]
		);

		$this->add_control(
			'show_profile_tab',
			[
				'label'        => esc_html__( 'Show Profile Tab', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
				'description'  => esc_html__( 'Lets instructors edit their own bio, photo, specialties, and notification cadence.', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'show_location',
			[
				'label'        => esc_html__( 'Show Location', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
				'description'  => esc_html__( 'Show each session\'s location in the meta row.', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'show_enrolled_count',
			[
				'label'        => esc_html__( 'Show Enrolled Count', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
				'description'  => esc_html__( 'Show the seats-taken / capacity badge on each session card header.', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'empty_message',
			[
				'label'   => esc_html__( 'No Sessions Message', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::TEXTAREA,
				'default' => esc_html__( 'You have no upcoming sessions.', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'login_message',
			[
				'label'   => esc_html__( 'Login Message', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::TEXTAREA,
				'default' => esc_html__( 'Please log in to view your schedule.', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'login_button_text',
			[
				'label'   => esc_html__( 'Login Button Text', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::TEXT,
				'default' => esc_html__( 'Log in →', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'show_logout',
			[
				'label'        => esc_html__( 'Show Logout Button', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			]
		);

		$this->add_control(
			'logout_button_text',
			[
				'label'     => esc_html__( 'Logout Button Text', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::TEXT,
				'default'   => esc_html__( 'Log out', 'gather-grove-booking' ),
				'condition' => [ 'show_logout' => 'yes' ],
			]
		);

		$this->add_control(
			'logout_redirect_url',
			[
				'label'         => esc_html__( 'Redirect After Logout', 'gather-grove-booking' ),
				'type'          => \Elementor\Controls_Manager::URL,
				'placeholder'   => esc_html__( 'Leave blank for site home', 'gather-grove-booking' ),
				'show_external' => false,
				'default'       => [ 'url' => '' ],
				'condition'     => [ 'show_logout' => 'yes' ],
			]
		);

		// Switch-view link to the member/student dashboard, for instructors who
		// also take classes. Links to general.my_account_page_url; renders only
		// when that page is configured. (The Member dashboard reciprocates with
		// an "Instructor Portal" link, shown only to linked instructors.)
		$this->add_control(
			'show_account_link',
			[
				'label'        => esc_html__( 'Show "My Account" Link', 'gather-grove-booking' ),
				'description'  => esc_html__( 'For instructors who also book classes — a link to their member account / bookings. Shown only when a My Account page is set in General Settings.', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			]
		);

		$this->add_control(
			'account_link_text',
			[
				'label'     => esc_html__( '"My Account" Link Text', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::TEXT,
				'default'   => esc_html__( 'My Account', 'gather-grove-booking' ),
				'condition' => [ 'show_account_link' => 'yes' ],
			]
		);

		// Per-placement appearance (ADR 0001 payload 3c): Inherit the page brand,
		// the Gather Grove default, or a named palette scoped to this widget.
		$this->gg_register_palette_control(
			array(
				'description' => esc_html__(
					'Inherit the page brand, use the Gather Grove default, or apply a named palette to this dashboard.',
					'gather-grove-booking'
				),
			)
		);

		$this->end_controls_section();

		// --- Editor Preview ----------------------------------------------------
		// Sample-states-only (with_real_data=false). Real data keys off the
		// logged-in user being a linked instructor — an editing admin isn't one,
		// so Real would always resolve to the "no profile" branch. The SELECT
		// instead lets the studio style each of the three mutually-exclusive
		// render states on its own (rule 117): the full Dashboard, the
		// no-instructor-profile message, and the logged-out Guest login prompt.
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
				'default_state'  => 'dashboard',
				'states'         => [
					'dashboard'  => esc_html__( 'Dashboard (Schedule)', 'gather-grove-booking' ),
					'profile'    => esc_html__( 'My Profile tab', 'gather-grove-booking' ),
					'no_profile' => esc_html__( 'No Instructor Profile', 'gather-grove-booking' ),
					'guest'      => esc_html__( 'Guest (logged out)', 'gather-grove-booking' ),
				],
			]
		);

		// Editor-only force-state preview (Kit-consistent across all widgets).
		$this->gg_register_interactive_state_control( [ 'states' => [ 'hover', 'focus' ] ] );

		$this->end_controls_section();
	}

	private function register_style_controls(): void {
		$this->register_layout_style_controls();
		$this->register_tabs_style_controls();
		$this->register_typography_style_controls();
		$this->register_colors_style_controls();
		$this->register_session_card_style_controls();
		$this->register_roster_style_controls();
		$this->register_buttons_style_controls();
		$this->register_inputs_style_controls();
		$this->register_logout_style_controls();
	}

	// ── Layout ─────────────────────────────────────────────────────────────

	private function register_layout_style_controls(): void {
		$this->start_controls_section(
			'section_layout',
			[
				'label' => esc_html__( 'Layout', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		// Global content_alignment removed in v0.7.28 — replaced by
		// per-element alignment controls in section_element_alignment
		// further down. The old control cascaded text-align across every
		// dashboard child element, conflicting with individual element
		// alignment intent (canonical pattern per ScheduleWidget v0.7.26).

		// Legacy `max_width` control removed (v1.1.65) — it duplicated the
		// universal Frame "Max Width" added below by the Kit `frame => true`
		// option (rule 122), producing two Max Width sliders in the Layout
		// section. Every other widget (ClientDashboard / Schedule / SessionsList /
		// InstructorProfile) caps via the Frame on `.gg-booking-widget-inner`;
		// InstructorDashboard now matches. The old control targeted the inner
		// `.gg-booking-instructor-dashboard` element, which fills widget-inner,
		// so the Frame's cap covers the same visual width.

		// Element alignment — folded into Layout via Kit LayoutControls
		// (rule 117: Layout owns positioning). The canonical flex-var pattern
		// this widget pioneered is now the Kit standard; the header rows use the
		// Kit's new Spread (space-between) option. Keys preserved (header_align /
		// session_header_align / meta_align / logout_align).
		$dash = '{{WRAPPER}} .gg-booking-instructor-dashboard';
		$this->gg_register_layout_controls(
			[
				'frame'     => true,
				'items' => [
					[
						'key'      => 'header_align',
						'label'    => esc_html__( 'Header Row', 'gather-grove-booking' ),
						'selector' => $dash,
						'mode'     => 'var',
						'var'      => '--gg-header-align',
						'spread'   => true,
						'default'  => 'between',
					],
					[
						'key'      => 'session_header_align',
						'label'    => esc_html__( 'Session Card Header (name + badge)', 'gather-grove-booking' ),
						'selector' => $dash,
						'mode'     => 'var',
						'var'      => '--gg-session-header-align',
						'spread'   => true,
						'default'  => 'between',
					],
					[
						'key'      => 'meta_align',
						'label'    => esc_html__( 'Session Meta Row', 'gather-grove-booking' ),
						'selector' => $dash,
						'mode'     => 'var',
						'var'      => '--gg-meta-align',
						'default'  => 'left',
					],
					[
						'key'       => 'logout_align',
						'label'     => esc_html__( 'Logout Button', 'gather-grove-booking' ),
						'selector'  => '{{WRAPPER}} .gg-booking-instructor-dashboard__logout',
						'mode'      => 'justify',
						'default'   => 'right',
						'condition' => [ 'show_logout' => 'yes' ],
					],
				],
			]
		);

		$this->end_controls_section();
	}

	// ── Typography ─────────────────────────────────────────────────────────

	private function register_typography_style_controls(): void {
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
				'name'     => 'greeting_typography',
				'label'    => esc_html__( 'Greeting', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-instructor-dashboard__greeting',
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'window_typography',
				'label'    => esc_html__( 'Date Range Label', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-instructor-dashboard__window',
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'class_name_typography',
				'label'    => esc_html__( 'Class Name', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-instructor-dashboard__class-name',
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'meta_typography',
				'label'    => esc_html__( 'Session Meta', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-instructor-dashboard__meta',
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'roster_heading_typography',
				'label'    => esc_html__( 'Roster Heading', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-instructor-dashboard__roster-heading',
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'roster_row_typography',
				'label'    => esc_html__( 'Roster Row', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-roster-row__name',
			]
		);

		$this->end_controls_section();
	}

	// ── Colors ─────────────────────────────────────────────────────────────

	private function register_colors_style_controls(): void {
		// Renamed to "Text Colors" in v0.7.28 — every control in this section
		// targets a specific dashboard text element (base, heading, meta,
		// class-name link). Brand-level palette colours cascade from
		// Elementor Kit globals into --gg-* defaults (rule 46) and are NOT
		// duplicated here.
		$this->start_controls_section(
			'section_colors',
			[
				'label' => esc_html__( 'Text Colors', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		$this->add_control(
			'text_color',
			[
				'label'     => esc_html__( 'Base Text Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-instructor-dashboard' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'heading_color',
			[
				'label'     => esc_html__( 'Heading Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-instructor-dashboard__greeting, '
						. '{{WRAPPER}} .gg-booking-instructor-dashboard__class-name' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'meta_color',
			[
				'label'     => esc_html__( 'Meta Text Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-instructor-dashboard__meta, '
						. '{{WRAPPER}} .gg-booking-instructor-dashboard__window' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'link_color',
			[
				'label'     => esc_html__( 'Class Name Link Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-instructor-dashboard__class-name a' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'link_hover_color',
			[
				'label'     => esc_html__( 'Class Name Link Hover', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-instructor-dashboard__class-name a:hover' => 'color: {{VALUE}};',
				],
			]
		);

		$this->end_controls_section();
	}

	// ── Tabs ───────────────────────────────────────────────────────────────

	private function register_tabs_style_controls(): void {
		$this->start_controls_section(
			'section_tabs_style',
			[
				'label'     => esc_html__( 'Tabs', 'gather-grove-booking' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => [ 'show_profile_tab' => 'yes' ],
			]
		);

		// All tab-bar styling via the shared Kit TabControls builder — the same
		// standard the Client Dashboard uses. Keys preserved (tabs_* / tab_*).
		$this->gg_register_tab_controls(
			[
				'tabs_selector'   => '{{WRAPPER}} .gg-booking-instructor-dashboard__tabs',
				'tab_selector'    => '{{WRAPPER}} .gg-booking-instructor-dashboard__tab',
				'active_selector' => '{{WRAPPER}} .gg-booking-instructor-dashboard__tab--active',
			]
		);

		$this->end_controls_section();
	}

	// ── Session Cards ──────────────────────────────────────────────────────

	private function register_session_card_style_controls(): void {
		$this->start_controls_section(
			'section_session_card_style',
			[
				'label' => esc_html__( 'Session Cards', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Border::get_type(),
			[
				'name'     => 'card_border',
				'label'    => esc_html__( 'Border', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-instructor-dashboard__session',
			]
		);

		$this->add_responsive_control(
			'card_radius',
			[
				'label'      => esc_html__( 'Border Radius', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', '%' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-instructor-dashboard__session' => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);

		$this->add_responsive_control(
			'card_padding',
			[
				'label'      => esc_html__( 'Padding', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', 'em' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-instructor-dashboard__session' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);

		$this->add_responsive_control(
			'card_gap',
			[
				'label'      => esc_html__( 'Gap Between Cards', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => [ 'px' ],
				'range'      => [ 'px' => [ 'min' => 0, 'max' => 60 ] ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-instructor-dashboard__session' => 'margin-bottom: {{SIZE}}{{UNIT}};',
				],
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
					'{{WRAPPER}} .gg-booking-instructor-dashboard__session' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Box_Shadow::get_type(),
			[
				'name'     => 'card_shadow',
				'label'    => esc_html__( 'Box Shadow', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-instructor-dashboard__session',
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
					'{{WRAPPER}} .gg-booking-instructor-dashboard__session:hover' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Box_Shadow::get_type(),
			[
				'name'     => 'card_hover_shadow',
				'label'    => esc_html__( 'Box Shadow', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-instructor-dashboard__session:hover',
			]
		);

		$this->add_responsive_control(
			'card_hover_lift',
			[
				'label'      => esc_html__( 'Lift on Hover', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => [ 'px' ],
				'range'      => [ 'px' => [ 'min' => 0, 'max' => 20 ] ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-instructor-dashboard__session:hover' => 'transform: translateY(-{{SIZE}}{{UNIT}});',
				],
			]
		);

		$this->add_responsive_control(
			'card_hover_transition',
			[
				'label'      => esc_html__( 'Transition Duration', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => [ 'ms' ],
				'range'      => [ 'ms' => [ 'min' => 0, 'max' => 1000, 'step' => 25 ] ],
				'default'    => [ 'unit' => 'ms', 'size' => 200 ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-instructor-dashboard__session' => 'transition: background-color {{SIZE}}{{UNIT}} ease, transform {{SIZE}}{{UNIT}} ease, box-shadow {{SIZE}}{{UNIT}} ease;',
				],
			]
		);

		$this->end_controls_tab();

		$this->end_controls_tabs();

		$this->add_control(
			'heading_card_badge',
			[
				'label' => esc_html__( 'Enrolled Badge', 'gather-grove-booking' ),
				'type'  => \Elementor\Controls_Manager::HEADING,
				'separator' => 'before',
			]
		);

		$this->add_control(
			'badge_background',
			[
				'label'     => esc_html__( 'Background', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-instructor-dashboard__enrolled-badge' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'badge_color',
			[
				'label'     => esc_html__( 'Text Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-instructor-dashboard__enrolled-badge' => 'color: {{VALUE}};',
				],
			]
		);

		$this->end_controls_section();
	}

	// ── Roster ─────────────────────────────────────────────────────────────

	private function register_roster_style_controls(): void {
		$this->start_controls_section(
			'section_roster_style',
			[
				'label'     => esc_html__( 'Roster', 'gather-grove-booking' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => [ 'show_roster' => 'yes' ],
			]
		);

		$this->add_control(
			'roster_heading_color',
			[
				'label'     => esc_html__( 'Heading Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-instructor-dashboard__roster-heading' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'roster_row_background',
			[
				'label'     => esc_html__( 'Row Background', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-roster-row' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Border::get_type(),
			[
				'name'     => 'roster_row_border',
				'label'    => esc_html__( 'Row Border', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-roster-row',
			]
		);

		$this->add_control(
			'roster_divider_color',
			[
				'label'     => esc_html__( 'Divider Above Roster', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-instructor-dashboard__roster' => 'border-top-color: {{VALUE}};',
				],
			]
		);

		// Row-action button gap (layout). Their typography / padding / colour live
		// in the shared "Buttons" section via the Kit (prefix `roster_action`,
		// keys preserved). Only the inter-button gap stays here — it's a
		// roster-row layout concern.
		$this->add_control(
			'heading_roster_actions',
			[
				'label'     => esc_html__( 'Row Action Buttons', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::HEADING,
				'separator' => 'before',
			]
		);

		$this->add_responsive_control(
			'roster_action_gap',
			[
				'label'      => esc_html__( 'Gap Between Buttons', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => [ 'px' ],
				'range'      => [ 'px' => [ 'min' => 0, 'max' => 24 ] ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-roster-row__actions' => 'gap: {{SIZE}}{{UNIT}};',
				],
			]
		);

		$this->add_control(
			'heading_status_colors',
			[
				'label'     => esc_html__( 'Attendance Status Badges', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::HEADING,
				'separator' => 'before',
			]
		);

		$this->add_control(
			'status_attended_color',
			[
				'label'     => esc_html__( 'Attended', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-roster-row__status--attended' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'status_no_show_color',
			[
				'label'     => esc_html__( 'No-show', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-roster-row__status--no_show' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'status_late_cancel_color',
			[
				'label'     => esc_html__( 'Late Cancel', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-roster-row__status--late_cancel' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'status_pending_color',
			[
				'label'     => esc_html__( 'Not Checked In', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-roster-row__status--pending' => 'color: {{VALUE}};',
				],
			]
		);

		$this->end_controls_section();
	}

	// ── Buttons ──────────────────────────────────────────────────────────────

	private function register_buttons_style_controls(): void {
		$this->start_controls_section(
			'section_buttons_style',
			[
				'label' => esc_html__( 'Buttons', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		// Primary CTAs (login, walk-in submit, Save Profile) and Secondary
		// (logout, walk-in toggle, Upload Photo) via the shared Kit. The roster
		// check-in buttons are uniform (their per-status semantics live in the
		// status PILLS, styled in the Roster section) so they get their own
		// compact Secondary group — prefix `roster_action` preserves the prior
		// typography / padding keys.
		$this->gg_register_button_controls(
			[
				'prefix'    => 'btn_primary',
				'heading'   => esc_html__( 'Primary Buttons', 'gather-grove-booking' ),
				'selector'  => '{{WRAPPER}} .gg-booking-instructor-dashboard .gg-booking-btn--primary',
				'is_anchor' => true,
				'primary'   => true,
			]
		);

		$this->gg_register_button_controls(
			[
				'prefix'    => 'btn_secondary',
				'heading'   => esc_html__( 'Secondary Buttons', 'gather-grove-booking' ),
				'selector'  => '{{WRAPPER}} .gg-booking-instructor-dashboard .gg-booking-btn--secondary',
				'is_anchor' => true,
				'primary'   => false,
			]
		);

		$this->gg_register_button_controls(
			[
				'prefix'    => 'roster_action',
				'heading'   => esc_html__( 'Roster Action Buttons', 'gather-grove-booking' ),
				'selector'  => '{{WRAPPER}} .gg-booking-roster-row__action.gg-booking-btn',
				'is_anchor' => false,
				'primary'   => false,
			]
		);

		$this->end_controls_section();
	}

	// ── Form Inputs ────────────────────────────────────────────────────────
	// The instructor profile editor (`.gg-booking-profile-field`) + the walk-in
	// check-in form (`.gg-booking-walkin__field`) render text inputs + textareas
	// that had no field-style controls (rule 117 coverage gap). Kit FieldControls.

	private function register_inputs_style_controls(): void {
		$this->start_controls_section(
			'section_inputs_style',
			[
				'label' => esc_html__( 'Form Inputs', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		$this->gg_register_field_controls(
			[
				'prefix'   => 'field',
				'selector' => '{{WRAPPER}} .gg-booking-profile-field input, {{WRAPPER}} .gg-booking-profile-field textarea, {{WRAPPER}} .gg-booking-walkin__field input',
			]
		);

		$this->end_controls_section();
	}

	// ── Logout ─────────────────────────────────────────────────────────────

	private function register_logout_style_controls(): void {
		$this->start_controls_section(
			'section_logout_style',
			[
				'label'     => esc_html__( 'Logout', 'gather-grove-booking' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => [ 'show_logout' => 'yes' ],
			]
		);

		$this->add_control(
			'logout_divider_color',
			[
				'label'     => esc_html__( 'Divider Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-instructor-dashboard__logout' => 'border-top-color: {{VALUE}};',
				],
			]
		);

		$this->add_responsive_control(
			'logout_spacing',
			[
				'label'      => esc_html__( 'Spacing Above', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => [ 'px' ],
				'range'      => [ 'px' => [ 'min' => 0, 'max' => 80 ] ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-instructor-dashboard__logout' => 'margin-top: {{SIZE}}{{UNIT}}; padding-top: {{SIZE}}{{UNIT}};',
				],
			]
		);

		$this->end_controls_section();

		$this->register_switch_link_style_controls( 'show_account_link', esc_html__( 'My Account Link', 'gather-grove-booking' ) );
	}

	/**
	 * Registers the Style section for the dashboard switch-view link
	 * (.gg-booking-dashboard-switch). Shared shape used by both dashboards.
	 */
	private function register_switch_link_style_controls( string $condition_key, string $label ): void {
		$this->start_controls_section(
			'section_style_switch_link',
			[
				'label'     => $label,
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => [ $condition_key => 'yes' ],
			]
		);

		$this->add_responsive_control(
			'switch_link_align',
			[
				'label'     => esc_html__( 'Alignment', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::CHOOSE,
				'options'   => [
					'flex-start' => [ 'title' => esc_html__( 'Left', 'gather-grove-booking' ), 'icon' => 'eicon-text-align-left' ],
					'center'     => [ 'title' => esc_html__( 'Center', 'gather-grove-booking' ), 'icon' => 'eicon-text-align-center' ],
					'flex-end'   => [ 'title' => esc_html__( 'Right', 'gather-grove-booking' ), 'icon' => 'eicon-text-align-right' ],
				],
				'default'   => 'flex-end',
				'selectors' => [
					'{{WRAPPER}} .gg-booking-dashboard-switch' => 'justify-content: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'switch_link_color',
			[
				'label'     => esc_html__( 'Text Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-dashboard-switch__link' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'switch_link_bg',
			[
				'label'     => esc_html__( 'Background', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-dashboard-switch__link' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'switch_link_hover_color',
			[
				'label'     => esc_html__( 'Text Color (Hover)', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-dashboard-switch__link:hover, {{WRAPPER}} .gg-booking-dashboard-switch__link:focus' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'switch_link_hover_bg',
			[
				'label'     => esc_html__( 'Background (Hover)', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-dashboard-switch__link:hover, {{WRAPPER}} .gg-booking-dashboard-switch__link:focus' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'switch_link_typography',
				'selector' => '{{WRAPPER}} .gg-booking-dashboard-switch__link',
			]
		);

		$this->end_controls_section();
	}

	// ---------------------------------------------------------------------------
	// Render
	// ---------------------------------------------------------------------------

	protected function render(): void {
		$settings = $this->get_settings_for_display();

		// Editor preview — render a sample dashboard so the studio can style
		// it live (respects Content toggles). All interactive elements are
		// marked disabled by the `--editor` modifier class.
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			$this->render_editor_preview( $settings );
			return;
		}

		// Guest fallback.
		if ( ! is_user_logged_in() ) {
			$this->render_guest_state( $settings );
			return;
		}

		// Resolve instructor post.
		$instructor_posts = get_posts( [
			'post_type'   => 'ggrove_instructor',
			'post_status' => 'publish',
			'meta_key'    => 'gg_instructor_user_id',
			'meta_value'  => get_current_user_id(),
			'numberposts' => 1,
		] );

		if ( empty( $instructor_posts ) ) {
			$this->render_no_profile_state( $settings );
			return;
		}

		$instructor_post_id = $instructor_posts[0]->ID;
		$days_ahead         = absint( $settings['days_ahead'] ?? 30 );
		$show_range_filter   = 'yes' === ( $settings['show_range_filter'] ?? 'yes' );
		$show_roster         = 'yes' === ( $settings['show_roster'] ?? 'yes' );
		$show_walk_in        = 'yes' === ( $settings['show_walk_in'] ?? 'yes' );
		$show_contact        = 'yes' === ( $settings['show_roster_contact'] ?? 'yes' );
		$show_message_class  = 'yes' === ( $settings['show_message_class'] ?? 'yes' );
		$show_funding        = 'yes' === ( $settings['show_roster_payment'] ?? '' );
		$show_find_a_sub     = 'yes' === ( $settings['show_find_a_sub'] ?? '' );
		$show_cancel_class   = 'yes' === ( $settings['show_cancel_class'] ?? 'yes' );
		$show_profile_tab    = 'yes' === ( $settings['show_profile_tab'] ?? 'yes' );
		$show_location       = 'yes' === ( $settings['show_location'] ?? 'yes' );
		$show_enrolled_count = 'yes' === ( $settings['show_enrolled_count'] ?? 'yes' );
		$empty_message       = $settings['empty_message'] ?? '';

		// Resolve the schedule window. The instructor self-serves via the range
		// filter (?gg_idays / ?gg_ifrom / ?gg_ito); falls back to the widget's
		// configured default window. 'all' / a custom open-ended range mean an
		// instructor's own session is never hidden behind a fixed horizon.
		$timezone = DateTimeHelper::get_site_timezone();
		$window   = $this->resolve_schedule_window( $days_ahead, $timezone );
		$now_utc  = $window['lower'];
		$end_utc  = $window['upper']; // null === "All upcoming" (no upper bound).

		// Query sessions.
		global $wpdb;
		// Show every session this instructor is *actually teaching* — i.e. the
		// active-teacher slot (rule 51). When is_substitute=1, instructor_id
		// pins to the original class instructor for series reporting and
		// sub_instructor_id holds the sub. Filtering on instructor_id alone
		// would hide subbed sessions from the sub and falsely show them to
		// the original instructor who is not actually there.
		// Upper bound is optional — "All upcoming" (or an open-ended custom range)
		// passes null so the horizon clause is dropped entirely. LIMIT 250 is a
		// generous safety cap for a very busy instructor on the unbounded view.
		// Team Teaching: include co-taught sessions (active lead / sub / co).
		// The id is int-cast + baked into the fragment, so no %d placeholders.
		// One literal statement. The assignment test is SessionInstructors::
		// assigned_clause() written out with placeholders (lead / sub / co);
		// "Show Cancelled Classes" and the optional upper bound are %d flags
		// that switch their clause off. 'completed' is always included: it
		// keeps a class earlier today on the dashboard after the completion
		// cron runs, and it's what makes past rosters reachable through the
		// range filter.
		$iid            = (int) $instructor_post_id;
		$show_cancelled = ( 'yes' === ( $settings['show_cancelled'] ?? '' ) ) ? 1 : 0;
		$has_upper      = null === $end_utc ? 0 : 1;
		$upper_value    = null === $end_utc ? '' : DateTimeHelper::format_for_db( $end_utc );

		$sessions = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT s.id, s.class_id, s.start_datetime, s.end_datetime,
						s.capacity, s.seats_taken, s.status, s.location_id,
						s.is_substitute, s.sub_instructor_id, s.instructor_id,
						s.virtual_url, s.zoom_meeting_id, s.virtual_url_source,
						p.post_title AS class_name,
						lp.post_title AS location_name
				 FROM %i s
				 INNER JOIN {$wpdb->prefix}posts p ON p.ID = s.class_id AND p.post_status = 'publish'
				 LEFT JOIN {$wpdb->prefix}posts lp ON lp.ID = s.location_id
				 WHERE ( ( s.is_substitute = 0 AND s.instructor_id = %d )
				      OR ( s.is_substitute = 1 AND s.sub_instructor_id = %d )
				      OR EXISTS ( SELECT 1 FROM %i si WHERE si.session_id = s.id AND si.instructor_id = %d ) )
				   AND ( s.status IN ( 'scheduled', 'completed' ) OR ( %d = 1 AND s.status = 'cancelled' ) )
				   AND s.start_datetime >= %s
				   AND ( %d = 0 OR s.start_datetime <= %s )
				 ORDER BY s.start_datetime ASC
				 LIMIT 250",
				DbTables::sessions(),
				$iid,
				$iid,
				DbTables::session_instructors(),
				$iid,
				$show_cancelled,
				DateTimeHelper::format_for_db( $now_utc ),
				$has_upper,
				$upper_value
			)
		);

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
		echo wp_kses( $this->gg_widget_wrapper_open(
			$settings,
			array(
				'base'         => 'gg-booking-widget-inner',
				'marker'       => 'gg-booking--gg',
			)
		), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
		echo '<div class="gg-booking-instructor-dashboard">';

		$this->render_account_switch_link( $settings );

		// Studio closures upcoming or in effect (1.202.0, rule 173).
		\GatherGrove\Booking\Frontend\ClosureBanner::render_for_instructor( (int) $instructor_post_id );

		// Other instructors' classes needing cover — where every claim link
		// lands. Above the tabs so it is the first thing seen, whichever tab.
		if ( $show_find_a_sub ) {
			$this->render_sub_board( (int) $instructor_post_id );
		}

		$external_tabs = $this->get_external_tabs();

		// The bar appears when there is more than one place to go — Booking's
		// own Profile tab, or anything a sibling contributed.
		if ( $show_profile_tab || [] !== $external_tabs ) {
			echo '<div class="gg-booking-instructor-dashboard__tabs">';
			echo '<button type="button" class="gg-booking-instructor-dashboard__tab gg-booking-instructor-dashboard__tab--active" data-instr-tab="schedule">'
				. esc_html__( 'My Schedule', 'gather-grove-booking' )
				. '</button>';
			if ( $show_profile_tab ) {
				echo '<button type="button" class="gg-booking-instructor-dashboard__tab" data-instr-tab="profile">'
					. esc_html__( 'My Profile', 'gather-grove-booking' )
					. '</button>';
			}
			foreach ( $external_tabs as $tab ) {
				printf(
					'<button type="button" class="gg-booking-instructor-dashboard__tab" data-instr-tab="%s">%s</button>',
					esc_attr( $tab['id'] ),
					esc_html( $tab['label'] )
				);
			}
			echo '</div>';
		}

		echo '<div class="gg-booking-instructor-dashboard__panel" id="gg-booking-instructor-panel-schedule">';

		// Header. The window label doubles as the self-serve range filter when
		// enabled (the "Next 30 days" text becomes a click-to-open dropdown so an
		// instructor can widen the view / pick a custom range — nothing is ever
		// hidden). When disabled it's a plain static label.
		echo '<div class="gg-booking-instructor-dashboard__header">';
		echo '<h2 class="gg-booking-instructor-dashboard__greeting">' . esc_html__( 'Your Schedule', 'gather-grove-booking' ) . '</h2>';
		if ( $show_range_filter ) {
			$this->render_range_filter( $window );
		} else {
			printf(
				'<span class="gg-booking-instructor-dashboard__window">%s</span>',
				esc_html( $window['label'] )
			);
		}
		echo '</div>';

		// Empty state.
		if ( empty( $sessions ) ) {
			echo '<div class="gg-booking-instructor-dashboard__empty">';

			// "You have no upcoming sessions" is a lie whenever the window is
			// bounded and the term simply starts later — which is every
			// instructor's view in the weeks before a term opens. It reads as
			// a broken dashboard rather than an empty month, and a studio owner
			// six weeks out from his first day reported exactly that. Name the
			// window, and answer the obvious next question.
			$next = ( null !== $end_utc )
				// format_for_db(), not a string cast: $window['upper'] is a
				// DateTimeImmutable, and casting an object to string is a
				// fatal. Same conversion the main query above uses.
				? $this->next_session_after( (int) $instructor_post_id, DateTimeHelper::format_for_db( $end_utc ) )
				: null;

			if ( null !== $next ) {
				printf(
					'<p>%s</p>',
					esc_html( sprintf(
						/* translators: %s: the active range, e.g. "Next 30 days". */
						__( 'Nothing scheduled in this range (%s).', 'gather-grove-booking' ),
						(string) $window['label']
					) )
				);
				printf(
					'<p class="gg-booking-instructor-dashboard__empty-next">%s</p>',
					esc_html( sprintf(
						/* translators: %s: a formatted date and time, e.g. "Tuesday, September 1 at 9:30 AM". */
						__( 'Your next session is %s.', 'gather-grove-booking' ),
						$next
					) )
				);
				printf(
					'<p><a href="%s">%s</a></p>',
					esc_url( add_query_arg( 'gg_idays', 'all', remove_query_arg( [ 'gg_idays', 'gg_ifrom', 'gg_ito' ] ) ) ),
					esc_html__( 'Show all upcoming', 'gather-grove-booking' )
				);
			} else {
				// Genuinely nothing ahead — the studio's own wording stands.
				echo '<p>' . esc_html( $empty_message ) . '</p>';
			}

			echo '</div>';
			echo '</div>'; // .gg-booking-instructor-dashboard__panel (schedule)
			if ( $show_profile_tab ) {
				$this->render_profile_panel( $instructor_post_id );
			}
			$this->render_external_panels( $external_tabs );
			$this->render_logout_button( $settings );
			echo '</div>'; // .gg-booking-instructor-dashboard
			echo '</div>'; // .gg-booking-widget-inner
			return;
		}

		// Session cards. "Past" = the session's local calendar day is before
		// today — used to gate the walk-in form (its service enforces the same
		// same-day bound) and the completed badge. Attendance marking stays
		// live on past rosters so an instructor can correct a missed check-in.
		$today_local = DateTimeHelper::to_local( DateTimeHelper::now_utc(), $timezone )->format( 'Y-m-d' );

		// get_permalink() per session card below — prime the class / location
		// posts once (up to 250 rows) instead of one post query per distinct id.
		RowCachePrimer::prime_session_rows( $sessions );

		foreach ( $sessions as $session ) {
			$local_dt       = DateTimeHelper::to_local( DateTimeHelper::from_db( $session->start_datetime ), $timezone );
			$formatted_date = $local_dt->format( 'l, F j' );
			$formatted_time = $local_dt->format( 'g:i A' );

			$is_cancelled = ( 'cancelled' === (string) $session->status );
			$is_completed = ( 'completed' === (string) $session->status );
			$is_past_day  = $local_dt->format( 'Y-m-d' ) < $today_local;
			printf(
				'<div class="gg-booking-instructor-dashboard__session%s">',
				$is_cancelled ? ' gg-booking-instructor-dashboard__session--cancelled' : ''
			);

			// Session header.
			$class_permalink = get_permalink( (int) $session->class_id );
			echo '<div class="gg-booking-instructor-dashboard__session-header">';
			if ( $class_permalink ) {
				printf(
					'<h3 class="gg-booking-instructor-dashboard__class-name"><a href="%s">%s</a></h3>',
					esc_url( $class_permalink ),
					esc_html( (string) $session->class_name )
				);
			} else {
				echo '<h3 class="gg-booking-instructor-dashboard__class-name">' . esc_html( (string) $session->class_name ) . '</h3>';
			}
			if ( $show_enrolled_count ) {
				printf(
					'<span class="gg-booking-instructor-dashboard__enrolled-badge">%s / %s</span>',
					esc_html( (string) $session->seats_taken ),
					esc_html( (string) $session->capacity )
				);
			}
			if ( $is_cancelled ) {
				echo '<span class="gg-badge gg-badge--cancelled gg-booking-instructor-dashboard__cancelled-badge">'
					. esc_html__( 'Cancelled', 'gather-grove-booking' ) . '</span>';
			} elseif ( $is_completed || $is_past_day ) {
				echo '<span class="gg-badge gg-badge--completed gg-booking-instructor-dashboard__completed-badge">'
					. esc_html__( 'Past', 'gather-grove-booking' ) . '</span>';
			}
			echo '</div>';

			// Meta.
			echo '<div class="gg-booking-instructor-dashboard__meta">';
			echo '<span class="gg-booking-instructor-dashboard__date">' . esc_html( $formatted_date ) . '</span>';
			echo '<span class="gg-booking-instructor-dashboard__time">' . esc_html( $formatted_time ) . '</span>';
			if ( $show_location && ! empty( $session->location_name ) ) {
				echo '<span class="gg-booking-instructor-dashboard__location">' . esc_html( $session->location_name ) . '</span>';
			}
			echo '</div>';

			// Virtual session: the host's button and the attendee join link.
			// Host button (ZoomHostStartLink::host_url): a plugin-created Zoom
			// meeting gets "Start Zoom Meeting" (resolves Zoom's short-lived
			// start_url at click time); a facilitator's regular room or a
			// class's fixed link gets "Open Meeting Room", which is simply that
			// link — there is no separate host URL, and no old meeting to point
			// at. Same-day-or-future scheduled sessions only; a past or
			// cancelled session has nothing to start.
			$virtual_url = (string) ( $session->virtual_url ?? '' );
			if ( '' !== $virtual_url && ! $is_cancelled && ! $is_completed && ! $is_past_day ) {
				$host_url = ZoomHostStartLink::host_url( $session );
				echo '<div class="gg-booking-instructor-dashboard__virtual-actions">';
				if ( ZoomHostStartLink::has_meeting( $session ) ) {
					echo '<a class="gg-booking-btn gg-booking-btn--primary gg-booking-btn--sm gg-booking-instructor-dashboard__start-meeting-btn" target="_blank" rel="noopener" href="' . esc_url( $host_url ) . '">'
						. esc_html__( 'Start Zoom Meeting', 'gather-grove-booking' ) . '</a>';
				} elseif ( '' !== $host_url ) {
					echo '<a class="gg-booking-btn gg-booking-btn--primary gg-booking-btn--sm gg-booking-instructor-dashboard__start-meeting-btn gg-booking-instructor-dashboard__open-room-btn" target="_blank" rel="noopener" href="' . esc_url( $host_url ) . '">'
						. esc_html__( 'Open Meeting Room', 'gather-grove-booking' ) . '</a>';
				}
				echo '<a class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm gg-booking-instructor-dashboard__join-btn" target="_blank" rel="noopener" href="' . esc_url( $virtual_url ) . '">'
					. esc_html__( 'Join Link', 'gather-grove-booking' ) . '</a>';
				echo '</div>';
			}

			// Instructor self-cancel — only for still-scheduled sessions that
			// haven't already run (cancelling a class that happened makes no
			// sense from the portal). Hits POST /instructor/sessions/{id}/cancel
			// (wired in gather-grove-booking-core.js), which notifies clients.
			if ( $show_cancel_class && ! $is_cancelled && ! $is_completed && ! $is_past_day ) {
				printf(
					'<div class="gg-booking-instructor-dashboard__session-actions"><button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm gg-booking-instructor-dashboard__cancel-btn" data-cancel-session data-session-id="%d">%s</button></div>',
					(int) $session->id,
					esc_html__( 'Cancel Class', 'gather-grove-booking' )
				);
			}

			// Find a Sub — only for a future, non-cancelled session the viewer is
			// actually down to teach. Rendered after Cancel Class so the
			// destructive option is not the first one reached.
			if ( $show_find_a_sub && ! $is_past_day && ! $is_cancelled && ! $is_completed ) {
				$this->render_find_a_sub( (int) $session->id );
			}

			// Roster. Walk-in is same-day-or-future only (the walk-in service
			// enforces the same bound server-side); Message Class is upcoming
			// + same-day only — emailing a roster about a class that already
			// ran is more likely a misfire than a need.
			if ( $show_roster ) {
				$this->render_session_roster(
					(int) $session->id,
					(int) $session->seats_taken,
					(int) $session->capacity,
					[
						'show_walk_in' => $show_walk_in && ! $is_past_day && ! $is_cancelled,
						'show_contact' => $show_contact,
						'show_message' => $show_message_class && ! $is_past_day && ! $is_cancelled,
						'show_funding' => $show_funding,
					]
				);
			}

			echo '</div>'; // .gg-booking-instructor-dashboard__session
		}

		echo '</div>'; // .gg-booking-instructor-dashboard__panel (schedule)

		if ( $show_profile_tab ) {
			$this->render_profile_panel( $instructor_post_id );
		}

		$this->render_external_panels( $external_tabs );

		$this->render_logout_button( $settings );

		echo '</div>'; // .gg-booking-instructor-dashboard
		echo '</div>'; // .gg-booking-widget-inner
	}

	/**
	 * Tabs contributed by sibling plugins — the instructor-side twin of the
	 * ADR 0005 client-dashboard seam.
	 *
	 * Instructors are not clients. On a studio where facilitators hold
	 * `ggrove_instructor` and live in this portal, anything registered only on
	 * `client_dashboard_tabs` is unreachable to them — which is exactly how
	 * Communities' rooms and "start a room" ended up invisible to the people
	 * who run them. A separate seam rather than a shared one, because what an
	 * instructor wants here ("rooms I facilitate", "who is enrolled in my
	 * course") is a different surface from the client equivalent, not the same
	 * surface with different data.
	 *
	 * Entry shape is the frozen `[ id, label, order, render ]` of the client
	 * seam — same validation, same defensive posture, same contract — so a
	 * sibling that already speaks one speaks both. `render` resolves its own
	 * identity (ADR 0004 MemberContext); Booking passes nothing in.
	 *
	 * @return array<int, array{id:string,label:string,order:int,render:callable}>
	 */
	private function get_external_tabs(): array {
		$raw = apply_filters( 'gather_grove/booking/instructor_dashboard_tabs', [] );
		if ( ! is_array( $raw ) ) {
			return [];
		}

		$tabs = [];
		foreach ( $raw as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$id     = isset( $entry['id'] ) ? sanitize_key( (string) $entry['id'] ) : '';
			$label  = isset( $entry['label'] ) ? (string) $entry['label'] : '';
			$render = $entry['render'] ?? null;
			// Reserve Booking's own panel slugs so a sibling can't shadow them.
			if ( '' === $id || '' === $label || ! is_callable( $render )
				|| in_array( $id, [ 'schedule', 'profile' ], true ) ) {
				continue;
			}
			$tabs[] = [
				'id'     => $id,
				'label'  => $label,
				'order'  => isset( $entry['order'] ) ? (int) $entry['order'] : 50,
				'render' => $render,
			];
		}

		usort( $tabs, static fn( array $a, array $b ): int => $a['order'] <=> $b['order'] );

		return $tabs;
	}

	/**
	 * Render each sibling tab's panel, hidden, after Booking's own.
	 *
	 * The callback returns trusted pre-escaped HTML (the client seam's
	 * contract), but it still passes WidgetKses on the way out — a sibling
	 * bug should not be able to put arbitrary markup on the studio's page.
	 *
	 * @param array<int, array{id:string,label:string,order:int,render:callable}> $tabs Validated sibling tabs, already sorted by order.
	 */
	private function render_external_panels( array $tabs ): void {
		foreach ( $tabs as $tab ) {
			printf(
				'<div class="gg-booking-instructor-dashboard__panel gg-booking-instructor-dashboard__panel--hidden" id="gg-booking-instructor-panel-%s">',
				esc_attr( $tab['id'] )
			);
			echo wp_kses( (string) call_user_func( $tab['render'] ), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
			echo '</div>';
		}
	}

	/**
	 * The logged-out "please log in" prompt. Shared by the live guest fallback
	 * and the editor "Guest" preview state. In editor mode the CTA is inert and
	 * the `--editor` modifier disables interaction.
	 *
	 * @param array<string, mixed> $settings
	 */
	private function render_guest_state( array $settings, bool $editor = false ): void {
		$login_message = (string) ( $settings['login_message'] ?? __( 'Please log in to view your schedule.', 'gather-grove-booking' ) );
		$button_text   = (string) ( $settings['login_button_text'] ?? __( 'Log in →', 'gather-grove-booking' ) );

		if ( $editor ) {
			$login_url = '#';
		} else {
			$login_page = (string) SettingsManager::get( 'general.login_page_url', '' );
			$login_url  = '' !== $login_page
				? add_query_arg( 'redirect_to', rawurlencode( (string) get_permalink() ), $login_page )
				: wp_login_url( (string) get_permalink() );
		}

		$root = 'gg-booking-instructor-dashboard gg-booking-instructor-dashboard--guest gg-booking-instructor-dashboard--login'
			. ( $editor ? ' gg-booking-instructor-dashboard--editor' : '' );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
		echo wp_kses( $this->gg_widget_wrapper_open(
			$settings,
			array(
				'base'         => 'gg-booking-widget-inner',
				'marker'       => 'gg-booking--gg',
			)
		), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
		echo '<div class="' . esc_attr( $root ) . '">';
		echo '<p>' . esc_html( $login_message ) . '</p>';
		echo '<a class="gg-booking-btn gg-booking-btn--primary" href="' . esc_url( $login_url ) . '">'
			. esc_html( $button_text )
			. '</a>';
		echo '</div>'; // .gg-booking-instructor-dashboard
		echo '</div>'; // .gg-booking-widget-inner
	}

	/**
	 * Resolves the schedule window from the instructor's self-serve range filter,
	 * falling back to the widget's configured default. Reads three query params:
	 *   - gg_idays  : '30' | '90' | '180' | 'all'  (preset window from now)
	 *   - gg_ifrom  : 'Y-m-d' local custom lower bound (inclusive, 00:00)
	 *   - gg_ito    : 'Y-m-d' local custom upper bound (inclusive, 23:59:59)
	 * A custom range (either bound) overrides the preset. 'all' / an open-ended
	 * custom range return a null upper so no horizon clause is applied.
	 *
	 * @return array{lower:\DateTimeImmutable, upper:?\DateTimeImmutable, key:string, from:string, to:string, label:string}
	 */
	/**
	 * The instructor's next teaching session beyond a window's upper bound,
	 * formatted in the site's timezone — or null when there genuinely is
	 * nothing further ahead.
	 *
	 * Exists so the empty state can tell an instructor *why* the panel is
	 * blank. "You have no upcoming sessions" is actively wrong in the weeks
	 * before a term opens: the sessions exist, they are simply past the
	 * default 30-day horizon, and the message reads as a broken dashboard.
	 *
	 * Uses the same assignment test (rule 51 + Team Teaching: active lead /
	 * sub / co-instructor) as the main query, written out literally with
	 * placeholders, so it can never disagree with the list it is explaining.
	 */
	private function next_session_after( int $instructor_post_id, string $after_utc ): ?string {
		if ( $instructor_post_id <= 0 || '' === $after_utc ) {
			return null;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$start = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT s.start_datetime
				 FROM %i s
				 WHERE ( ( s.is_substitute = 0 AND s.instructor_id = %d )
				   OR ( s.is_substitute = 1 AND s.sub_instructor_id = %d )
				   OR EXISTS ( SELECT 1 FROM %i si WHERE si.session_id = s.id AND si.instructor_id = %d ) )
				   AND s.status IN ( 'scheduled', 'postponed' )
				   AND s.is_demo = 0
				   AND s.start_datetime > %s
				 ORDER BY s.start_datetime ASC
				 LIMIT 1",
				DbTables::sessions(),
				$instructor_post_id,
				$instructor_post_id,
				DbTables::session_instructors(),
				$instructor_post_id,
				$after_utc
			)
		);

		if ( ! $start ) {
			return null;
		}

		try {
			$local = DateTimeHelper::to_local( DateTimeHelper::from_db( (string) $start ), DateTimeHelper::get_site_timezone() );
		} catch ( \Throwable $e ) {
			return null;
		}

		return sprintf(
			/* translators: 1: date, 2: time. */
			__( '%1$s at %2$s', 'gather-grove-booking' ),
			$local->format( (string) get_option( 'date_format', 'F j, Y' ) ),
			$local->format( (string) get_option( 'time_format', 'g:i a' ) )
		);
	}

	private function resolve_schedule_window( int $default_days, string $timezone ): array {
		$now = DateTimeHelper::now_utc();

		// Lower bound is start-of-today in the site timezone (not "now"), so a
		// class earlier today stays on the dashboard once it has started/ended —
		// the instructor can still open its roster to check-in or add a walk-in
		// during or after the class. Horizons are still measured forward from
		// $now. (Sessions before today drop off; the walk-in service enforces
		// the same same-day bound server-side.)
		$today_start = DateTimeHelper::to_utc(
			DateTimeHelper::to_local( $now, $timezone )->setTime( 0, 0, 0 )
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only, idempotent view filter (no state change); mirrors the schedule widget's URL-param view switching (rule 96).
		$preset = isset( $_GET['gg_idays'] ) ? sanitize_key( wp_unslash( (string) $_GET['gg_idays'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see above.
		$from_raw = isset( $_GET['gg_ifrom'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['gg_ifrom'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see above.
		$to_raw = isset( $_GET['gg_ito'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['gg_ito'] ) ) : '';

		$from_utc = $this->local_date_bound_to_utc( $from_raw, $timezone, false );
		$to_utc   = $this->local_date_bound_to_utc( $to_raw, $timezone, true );

		// Custom range wins when either bound parsed cleanly.
		if ( null !== $from_utc || null !== $to_utc ) {
			$lower = $from_utc ?? $today_start;
			$label = $this->format_range_label( $from_raw, $to_raw, $timezone );
			return [
				'lower' => $lower,
				'upper' => $to_utc, // may be null → open-ended.
				'key'   => 'custom',
				'from'  => null !== $from_utc ? $from_raw : '',
				'to'    => null !== $to_utc ? $to_raw : '',
				'label' => $label,
			];
		}

		$presets = [
			'30'  => [ 30,  __( 'Next 30 days', 'gather-grove-booking' ) ],
			'90'  => [ 90,  __( 'Next 90 days', 'gather-grove-booking' ) ],
			'180' => [ 180, __( 'Next 6 months', 'gather-grove-booking' ) ],
		];

		// Past presets — a one-click way to review who attended recent classes
		// (Kathy's ask). Lower = N days back, upper = end of today so classes
		// earlier today are included alongside genuinely past ones.
		$past_presets = [
			'p30' => [ 30, __( 'Past 30 days', 'gather-grove-booking' ) ],
			'p90' => [ 90, __( 'Past 90 days', 'gather-grove-booking' ) ],
		];

		if ( isset( $past_presets[ $preset ] ) ) {
			[ $days, $label ] = $past_presets[ $preset ];
			$today_end        = DateTimeHelper::to_utc(
				DateTimeHelper::to_local( $now, $timezone )->setTime( 23, 59, 59 )
			);
			return [
				'lower' => $today_start->modify( '-' . $days . ' days' ),
				'upper' => $today_end,
				'key'   => $preset,
				'from'  => '',
				'to'    => '',
				'label' => $label,
			];
		}

		// An invalid / empty preset falls back to the widget's configured default,
		// snapped UP to the nearest preset bucket so the dropdown selection and
		// the window always agree (snapping up never hides a session the admin's
		// default would otherwise have shown).
		if ( ! in_array( $preset, [ '30', '90', '180', 'all' ], true ) ) {
			$preset = $default_days <= 30 ? '30' : ( $default_days <= 90 ? '90' : ( $default_days <= 180 ? '180' : 'all' ) );
		}

		if ( 'all' === $preset ) {
			return [
				'lower' => $today_start,
				'upper' => null,
				'key'   => 'all',
				'from'  => '',
				'to'    => '',
				'label' => __( 'All upcoming', 'gather-grove-booking' ),
			];
		}

		[ $days, $label ] = $presets[ $preset ];
		return [
			'lower' => $today_start,
			'upper' => DateTimeHelper::add_days( $now, $days ),
			'key'   => $preset,
			'from'  => '',
			'to'    => '',
			'label' => $label,
		];
	}

	/**
	 * Parses a 'Y-m-d' local date into a UTC bound, or null when blank/invalid.
	 * `$end_of_day` snaps to 23:59:59 (inclusive upper bound) vs 00:00:00.
	 */
	private function local_date_bound_to_utc( string $date, string $timezone, bool $end_of_day ): ?\DateTimeImmutable {
		if ( '' === $date || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			return null;
		}
		try {
			$tz    = new \DateTimeZone( $timezone );
			$local = \DateTimeImmutable::createFromFormat(
				'Y-m-d H:i:s',
				$date . ( $end_of_day ? ' 23:59:59' : ' 00:00:00' ),
				$tz
			);
			if ( false === $local ) {
				return null;
			}
			return DateTimeHelper::to_utc( $local );
		} catch ( \Exception $e ) {
			return null;
		}
	}

	/**
	 * Human label for a custom range, e.g. "Mar 1 – Mar 31", "From Mar 1",
	 * "Through Mar 31". Dates are echoed in the site's local terms.
	 */
	private function format_range_label( string $from, string $to, string $timezone ): string {
		$fmt = static function ( string $d ) use ( $timezone ): string {
			$ts = strtotime( $d . ' 12:00:00' );
			return false === $ts ? $d : wp_date( 'M j', $ts, new \DateTimeZone( $timezone ) );
		};
		$has_from = '' !== $from && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from );
		$has_to   = '' !== $to && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to );

		if ( $has_from && $has_to ) {
			/* translators: 1: start date, 2: end date */
			return sprintf( __( '%1$s – %2$s', 'gather-grove-booking' ), $fmt( $from ), $fmt( $to ) );
		}
		if ( $has_from ) {
			/* translators: %s: start date */
			return sprintf( __( 'From %s', 'gather-grove-booking' ), $fmt( $from ) );
		}
		/* translators: %s: end date */
		return sprintf( __( 'Through %s', 'gather-grove-booking' ), $fmt( $to ) );
	}

	/**
	 * Renders the self-serve range filter as the interactive window label: the
	 * header's "Next 30 days" becomes a click-to-open <details> trigger (with a
	 * caret). The dropdown lists the presets (active one highlighted) and, at the
	 * bottom, a "Custom range" section with the From/To date pickers + Apply.
	 *
	 * No-JS safe by construction: <details>/<summary> opens natively, presets are
	 * plain links, and custom is a small inline GET form. The dashboard JS only
	 * adds the outside-click-to-close nicety.
	 *
	 * @param array{key:string, from:string, to:string, label:string} $window
	 * @param bool $editor Editor preview — open + inert (links/inputs don't act).
	 */
	private function render_range_filter( array $window, bool $editor = false ): void {
		$selected = $window['key'];
		$presets  = [
			'30'  => __( 'Next 30 days', 'gather-grove-booking' ),
			'90'  => __( 'Next 90 days', 'gather-grove-booking' ),
			'180' => __( 'Next 6 months', 'gather-grove-booking' ),
			'all' => __( 'All upcoming', 'gather-grove-booking' ),
			'p30' => __( 'Past 30 days', 'gather-grove-booking' ),
			'p90' => __( 'Past 90 days', 'gather-grove-booking' ),
		];

		// Preset links rebuild the current URL with gg_idays set and the custom
		// bounds cleared. In the editor everything is inert (#).
		$base = $editor ? '' : remove_query_arg( [ 'gg_idays', 'gg_ifrom', 'gg_ito' ] );

		printf(
			'<details class="gg-booking-instructor-dashboard__range" data-instr-range%s>',
			$editor ? ' open' : ''
		);

		// The trigger IS the window label (the caret is added in CSS).
		printf(
			'<summary class="gg-booking-instructor-dashboard__range-trigger gg-booking-instructor-dashboard__window">%s</summary>',
			esc_html( $window['label'] )
		);

		echo '<div class="gg-booking-instructor-dashboard__range-menu">';

		foreach ( $presets as $value => $label ) {
			$active = $selected === $value ? ' gg-booking-instructor-dashboard__range-option--active' : '';
			$href   = $editor ? '#' : add_query_arg( 'gg_idays', $value, $base );
			printf(
				'<a class="gg-booking-instructor-dashboard__range-option%s" href="%s">%s</a>',
				esc_attr( $active ),
				esc_url( $href ),
				esc_html( $label )
			);
		}

		// Custom range — its own GET form. Submitting carries only the date
		// fields, so the preset clears and the URL lands on ?gg_ifrom&gg_ito.
		$dis = $editor ? ' disabled' : '';
		echo '<div class="gg-booking-instructor-dashboard__range-custom">';
		echo '<span class="gg-booking-instructor-dashboard__range-custom-label">' . esc_html__( 'Custom range', 'gather-grove-booking' ) . '</span>';
		echo '<form class="gg-booking-instructor-dashboard__range-form" method="get">';
		echo '<div class="gg-booking-instructor-dashboard__range-custom-row">';
		echo wp_kses( '<input type="date" name="gg_ifrom" class="gg-booking-instructor-dashboard__range-date" value="' . esc_attr( $window['from'] ) . '" aria-label="' . esc_attr__( 'From date', 'gather-grove-booking' ) . '"' . $dis . ' />', \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
		echo '<span class="gg-booking-instructor-dashboard__range-sep">&ndash;</span>';
		echo wp_kses( '<input type="date" name="gg_ito" class="gg-booking-instructor-dashboard__range-date" value="' . esc_attr( $window['to'] ) . '" aria-label="' . esc_attr__( 'To date', 'gather-grove-booking' ) . '"' . $dis . ' />', \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
		echo '</div>';
		echo wp_kses( '<button type="submit" class="gg-booking-btn gg-booking-btn--secondary gg-booking-instructor-dashboard__range-apply"' . $dis . '>'
			. esc_html__( 'Apply', 'gather-grove-booking' ) . '</button>', \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
		echo '</form>';
		echo '</div>'; // custom

		echo '</div>'; // menu
		echo '</details>';
	}

	/**
	 * The "no instructor profile is linked" state — a logged-in user whose
	 * account isn't tied to a ggrove_instructor post. Shared by the live render and
	 * the editor "No Instructor Profile" preview state.
	 *
	 * @param array<string, mixed> $settings
	 */
	private function render_no_profile_state( array $settings, bool $editor = false ): void {
		$root = 'gg-booking-instructor-dashboard' . ( $editor ? ' gg-booking-instructor-dashboard--editor' : '' );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
		echo wp_kses( $this->gg_widget_wrapper_open(
			$settings,
			array(
				'base'         => 'gg-booking-widget-inner',
				'marker'       => 'gg-booking--gg',
			)
		), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
		echo '<div class="' . esc_attr( $root ) . '">';
		echo '<p>' . esc_html__( 'No instructor profile is linked to your account.', 'gather-grove-booking' ) . '</p>';
		if ( $editor ) {
			// Inert logout button mirror (live render uses render_logout_button).
			if ( 'yes' === ( $settings['show_logout'] ?? '' ) ) {
				$logout_label = (string) ( $settings['logout_button_text'] ?? __( 'Log out', 'gather-grove-booking' ) );
				echo '<div class="gg-booking-instructor-dashboard__logout">';
				echo '<a class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm" href="#">' . esc_html( $logout_label ) . '</a>';
				echo '</div>';
			}
		} else {
			$this->render_logout_button( $settings );
		}
		echo '</div>'; // .gg-booking-instructor-dashboard
		echo '</div>'; // .gg-booking-widget-inner
	}

	/**
	 * Editor-only preview: renders a realistic sample dashboard so studios
	 * can style it in the Elementor editor without needing real data.
	 * Mirrors the public render's structure and respects Content toggles
	 * so the preview reacts live to Show Client Roster / Show Profile Tab
	 * / Show Logout Button settings.
	 *
	 * @param array<string, mixed> $settings Widget settings.
	 */
	private function render_editor_preview( array $settings ): void {
		// Preview state switcher (rule 117) — each render state is styleable on
		// its own. Real data isn't offered (with_real_data=false): it keys off the
		// logged-in user being a linked instructor, which an editing admin isn't.
		$state = $this->gg_preview_state( $settings );
		if ( 'guest' === $state ) {
			$this->render_guest_state( $settings, true );
			return;
		}
		if ( 'no_profile' === $state ) {
			$this->render_no_profile_state( $settings, true );
			return;
		}

		// 'profile' previews the My Profile tab panel (visible) instead of the
		// schedule panel, so the studio can style the profile form. It implies
		// the tab bar is shown (My Profile active).
		$profile_preview = ( 'profile' === $state );

		$days_ahead          = absint( $settings['days_ahead'] ?? 30 );
		$show_range_filter   = 'yes' === ( $settings['show_range_filter'] ?? 'yes' );
		$show_roster         = 'yes' === ( $settings['show_roster'] ?? 'yes' );
		$show_walk_in        = 'yes' === ( $settings['show_walk_in'] ?? 'yes' );
		$show_profile_tab    = 'yes' === ( $settings['show_profile_tab'] ?? 'yes' );
		$show_logout         = 'yes' === ( $settings['show_logout'] ?? 'yes' );
		$show_location       = 'yes' === ( $settings['show_location'] ?? 'yes' );
		$show_enrolled_count = 'yes' === ( $settings['show_enrolled_count'] ?? 'yes' );

		$sample_sessions = [
			[
				'class'    => __( 'Sunrise Vinyasa', 'gather-grove-booking' ),
				'date'     => __( 'Monday, May 5', 'gather-grove-booking' ),
				'time'     => __( '7:00 AM', 'gather-grove-booking' ),
				'location' => __( 'Studio A', 'gather-grove-booking' ),
				'capacity' => 12,
				'enrolled' => 8,
				// One attendee per attendance state. There are four status COLOUR
				// controls (attended / no-show / late cancel / pending) and the
				// mock previously covered only three, so Late Cancel Colour acted
				// on a row the canvas never drew.
				'roster'   => [
					[ 'name' => __( 'Sarah Chen', 'gather-grove-booking' ),    'status' => 'attended' ],
					[ 'name' => __( 'Miguel Torres', 'gather-grove-booking' ), 'status' => 'late_cancel' ],
					[ 'name' => __( 'Priya Patel', 'gather-grove-booking' ),   'status' => '' ],
					[ 'name' => __( 'Jordan Kim', 'gather-grove-booking' ),    'status' => 'no_show' ],
				],
			],
			[
				'class'    => __( 'Restorative Flow', 'gather-grove-booking' ),
				'date'     => __( 'Tuesday, May 6', 'gather-grove-booking' ),
				'time'     => __( '6:30 PM', 'gather-grove-booking' ),
				'location' => __( 'Studio B', 'gather-grove-booking' ),
				// Intentionally at capacity so the walk-in override checkbox
				// renders in the editor preview — lets studios style the
				// "session full" state of the walk-in form without having to
				// mock a full session in the real dashboard.
				'capacity' => 4,
				'enrolled' => 4,
				'roster'   => [
					[ 'name' => __( 'Alex Rivera', 'gather-grove-booking' ),   'status' => '' ],
					[ 'name' => __( 'Dana Brooks', 'gather-grove-booking' ),   'status' => '' ],
					[ 'name' => __( 'Samir Hassan', 'gather-grove-booking' ),  'status' => '' ],
					[ 'name' => __( 'Lena Ortiz', 'gather-grove-booking' ),    'status' => '' ],
				],
			],
		];

		// Show Cancelled gates a SQL clause on the live query — which the mock,
		// being static sample data, has nothing to filter. Without a cancelled
		// sample the toggle changes nothing on the canvas and the cancelled
		// badge and dimmed row cannot be styled at all. Same reasoning as the
		// at-capacity session above, and as the Find-a-Sub states (1.143.2).
		if ( 'yes' === ( $settings['show_cancelled'] ?? '' ) ) {
			$sample_sessions[] = [
				'class'     => __( 'Candlelight Yin', 'gather-grove-booking' ),
				'date'      => __( 'Wednesday, May 7', 'gather-grove-booking' ),
				'time'      => __( '7:00 PM', 'gather-grove-booking' ),
				'location'  => __( 'Studio A', 'gather-grove-booking' ),
				'capacity'  => 12,
				'enrolled'  => 3,
				'cancelled' => true,
				'roster'    => [
					[ 'name' => __( 'Rosa Delgado', 'gather-grove-booking' ), 'status' => '' ],
				],
			];
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
		echo wp_kses( $this->gg_widget_wrapper_open(
			$settings,
			array(
				'base'         => 'gg-booking-widget-inner',
				'marker'       => 'gg-booking--gg',
			)
		), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
		echo '<div class="' . esc_attr( trim( 'gg-booking-instructor-dashboard gg-booking-instructor-dashboard--editor ' . $this->gg_interactive_state_class() ) ) . '">';

		$this->render_account_switch_link( $settings, true );

		// 'profile' preview implies the tab bar (with My Profile active).
		if ( $show_profile_tab || $profile_preview ) {
			$sched_active = $profile_preview ? '' : ' gg-booking-instructor-dashboard__tab--active';
			$prof_active  = $profile_preview ? ' gg-booking-instructor-dashboard__tab--active' : '';
			echo '<div class="gg-booking-instructor-dashboard__tabs">';
			echo '<button type="button" class="gg-booking-instructor-dashboard__tab' . esc_attr( $sched_active ) . '">'
				. esc_html__( 'My Schedule', 'gather-grove-booking' )
				. '</button>';
			echo '<button type="button" class="gg-booking-instructor-dashboard__tab' . esc_attr( $prof_active ) . '">'
				. esc_html__( 'My Profile', 'gather-grove-booking' )
				. '</button>';
			echo '</div>';
		}

		// Schedule panel — hidden when previewing the profile tab.
		echo '<div class="gg-booking-instructor-dashboard__panel' . ( $profile_preview ? ' gg-booking-instructor-dashboard__panel--hidden' : '' ) . '">';

		echo '<div class="gg-booking-instructor-dashboard__header">';
		echo '<h2 class="gg-booking-instructor-dashboard__greeting">' . esc_html__( 'Your Schedule', 'gather-grove-booking' ) . '</h2>';
		// The window label is the range-filter trigger when enabled (rule 117 —
		// rendered open + inert so the studio can style the dropdown in-canvas).
		/* translators: %d: number of days */
		$sample_label = sprintf( __( 'Next %d days', 'gather-grove-booking' ), $days_ahead );
		if ( $show_range_filter ) {
			$this->render_range_filter( [ 'key' => '30', 'from' => '', 'to' => '', 'label' => $sample_label ], true );
		} else {
			printf( '<span class="gg-booking-instructor-dashboard__window">%s</span>', esc_html( $sample_label ) );
		}
		echo '</div>';

		$sample_session_i = 0;

		$virtual_sample_shown = false;
		foreach ( $sample_sessions as $session ) {
			$sample_cancelled = ! empty( $session['cancelled'] );

			echo '<div class="gg-booking-instructor-dashboard__session'
				. ( $sample_cancelled ? ' gg-booking-instructor-dashboard__session--cancelled' : '' ) . '">';

			echo '<div class="gg-booking-instructor-dashboard__session-header">';
			echo '<h3 class="gg-booking-instructor-dashboard__class-name"><a href="#">' . esc_html( $session['class'] ) . '</a></h3>';
			if ( $show_enrolled_count ) {
				printf(
					'<span class="gg-booking-instructor-dashboard__enrolled-badge">%d / %d</span>',
					(int) $session['enrolled'],
					(int) $session['capacity']
				);
			}
			if ( $sample_cancelled ) {
				echo '<span class="gg-badge gg-badge--cancelled gg-booking-instructor-dashboard__cancelled-badge">'
					. esc_html__( 'Cancelled', 'gather-grove-booking' ) . '</span>';
			}
			echo '</div>';

			echo '<div class="gg-booking-instructor-dashboard__meta">';
			echo '<span class="gg-booking-instructor-dashboard__date">' . esc_html( $session['date'] ) . '</span>';
			echo '<span class="gg-booking-instructor-dashboard__time">' . esc_html( $session['time'] ) . '</span>';
			if ( $show_location ) {
				echo '<span class="gg-booking-instructor-dashboard__location">' . esc_html( $session['location'] ) . '</span>';
			}
			echo '</div>';

			// Virtual-session links — inert in the editor mock, shown on the
			// first sample so studios can style the host + join buttons.
			if ( ! $virtual_sample_shown && ! $sample_cancelled ) {
				$virtual_sample_shown = true;
				echo '<div class="gg-booking-instructor-dashboard__virtual-actions">'
					. '<a class="gg-booking-btn gg-booking-btn--primary gg-booking-btn--sm gg-booking-instructor-dashboard__start-meeting-btn" href="#" onclick="return false;">'
					. esc_html__( 'Start Zoom Meeting', 'gather-grove-booking' ) . '</a>'
					. '<a class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm gg-booking-instructor-dashboard__join-btn" href="#" onclick="return false;">'
					. esc_html__( 'Join Link', 'gather-grove-booking' ) . '</a>'
					. '</div>';
			}

			// Self-cancel button — inert in the editor mock (live: hits the
			// instructor cancel endpoint). Mirrors the live schedule render so
			// studios can style it in-canvas.
			if ( ! $sample_cancelled && 'yes' === ( $settings['show_cancel_class'] ?? 'yes' ) ) {
				echo '<div class="gg-booking-instructor-dashboard__session-actions"><button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm gg-booking-instructor-dashboard__cancel-btn" disabled>'
					. esc_html__( 'Cancel Class', 'gather-grove-booking' ) . '</button></div>';
			}

			// Find a Sub — inert in the editor mock. Both states are shown
			// across the sample sessions (ask on the first, already-asked on
			// the rest) because the pending pill has its own styling and a
			// studio cannot style what the canvas never draws. Omitting this
			// was why the button appeared to be missing entirely: the live
			// render had it, the editor preview did not.
			if ( ! $sample_cancelled && 'yes' === ( $settings['show_find_a_sub'] ?? '' ) ) {
				echo '<div class="gg-booking-find-a-sub">';
				if ( 0 === $sample_session_i ) {
					echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm gg-booking-find-a-sub__request" disabled>'
						. esc_html__( 'Find a Sub', 'gather-grove-booking' ) . '</button>';
				} else {
					echo '<span class="gg-booking-find-a-sub__pending">'
						. esc_html__( 'Sub requested — waiting for a taker', 'gather-grove-booking' )
						. '</span>';
					echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm gg-booking-find-a-sub__withdraw" disabled>'
						. esc_html__( 'Withdraw', 'gather-grove-booking' ) . '</button>';
				}
				echo '</div>';
			}
			++$sample_session_i;

			if ( $show_roster ) {
				$is_full = (int) $session['enrolled'] >= (int) $session['capacity'];
				echo '<details class="gg-booking-instructor-dashboard__roster" open>';
				printf(
					'<summary class="gg-booking-instructor-dashboard__roster-heading">%s <span class="gg-booking-instructor-dashboard__roster-count">(%d)</span></summary>',
					esc_html__( 'Roster', 'gather-grove-booking' ),
					count( $session['roster'] )
				);
				echo '<ul class="gg-booking-instructor-dashboard__roster-list">';
				$sample_i = 0;
				foreach ( $session['roster'] as $attendee ) {
					$status       = (string) $attendee['status'];
					$status_class = '' !== $status ? $status : 'pending';
					echo '<li class="gg-booking-roster-row">';
					echo '<span class="gg-booking-roster-row__who">';
					echo '<span class="gg-booking-roster-row__name">' . esc_html( (string) $attendee['name'] ) . '</span>';
					if ( 'yes' === ( $settings['show_roster_contact'] ?? 'yes' ) ) {
						$sample_email = strtolower( str_replace( ' ', '.', (string) $attendee['name'] ) ) . '@example.com';
						echo '<span class="gg-booking-roster-row__contact">';
						echo '<a class="gg-booking-roster-row__contact-email" href="#">' . esc_html( $sample_email ) . '</a>';
						echo '<a class="gg-booking-roster-row__contact-phone" href="#">' . esc_html( '(555) 010-4477' ) . '</a>';
						echo '</span>';
					}
					if ( 'yes' === ( $settings['show_roster_payment'] ?? '' ) ) {
						// Editor mock: cycle the funding states so a studio can
						// style every chip without hunting for a real roster
						// that happens to contain all of them.
						$sample = [
							[ 'pack', __( 'Pack 3/8', 'gather-grove-booking' ) ],
							[ 'paid', __( 'Paid', 'gather-grove-booking' ) ],
							[ 'membership', __( 'Membership', 'gather-grove-booking' ) ],
							[ 'pending', __( 'Unpaid', 'gather-grove-booking' ) ],
							[ 'credit', __( 'Credit', 'gather-grove-booking' ) ],
						];
						list( $tok, $lbl ) = $sample[ $sample_i % count( $sample ) ];
						++$sample_i;
						printf(
							'<span class="gg-booking-roster-row__funding"><span class="gg-booking-roster-row__funding-badge gg-booking-roster-row__funding-badge--%1$s">%2$s</span></span>',
							esc_attr( $tok ),
							esc_html( $lbl )
						);
					}
					echo '</span>';
					echo '<span class="gg-booking-roster-row__status gg-booking-roster-row__status--' . esc_attr( $status_class ) . '">'
						. esc_html( self::attendance_label( $status ) )
						. '</span>';
					echo '<span class="gg-booking-roster-row__actions">';
					echo '<button type="button" class="gg-booking-btn gg-booking-btn--sm gg-booking-roster-row__action gg-booking-roster-row__action--attended" disabled>'
						. esc_html__( 'Attended', 'gather-grove-booking' ) . '</button>';
					echo '<button type="button" class="gg-booking-btn gg-booking-btn--sm gg-booking-roster-row__action gg-booking-roster-row__action--no_show" disabled>'
						. esc_html__( 'No-show', 'gather-grove-booking' ) . '</button>';
					echo '<button type="button" class="gg-booking-btn gg-booking-btn--sm gg-booking-roster-row__action gg-booking-roster-row__action--late_cancel" disabled>'
						. esc_html__( 'Late cancel', 'gather-grove-booking' ) . '</button>';
					echo '</span>';
					echo '</li>';
				}
				echo '</ul>';

				// Message Class toggle — inert in the editor mock (live: opens
				// the subject/message form wired to the message endpoint).
				if ( 'yes' === ( $settings['show_message_class'] ?? 'yes' ) ) {
					echo '<div class="gg-booking-message-class">';
					echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm gg-booking-message-class__toggle" disabled>'
						. esc_html__( 'Message Class', 'gather-grove-booking' ) . '</button>';
					echo '</div>';
				}

				if ( $show_walk_in ) {
					$this->render_editor_walk_in_sample( $is_full );
				}

				echo '</details>';
			}

			echo '</div>'; // .gg-booking-instructor-dashboard__session
		}

		echo '</div>'; // .gg-booking-instructor-dashboard__panel (schedule)

		if ( $show_profile_tab || $profile_preview ) {
			$this->render_editor_profile_panel( $profile_preview );
		}

		if ( $show_logout ) {
			$logout_label = (string) ( $settings['logout_button_text'] ?? __( 'Log out', 'gather-grove-booking' ) );
			echo '<div class="gg-booking-instructor-dashboard__logout">';
			echo '<a class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm" href="#">' . esc_html( $logout_label ) . '</a>';
			echo '</div>';
		}

		echo '</div>'; // .gg-booking-instructor-dashboard--editor
		echo '</div>'; // .gg-booking-widget-inner
	}

	/**
	 * Editor-only: render the profile panel populated with realistic sample
	 * data. Hidden by default (the schedule panel leads); pass `$visible = true`
	 * (the "My Profile tab" preview state) to show it so the studio can style
	 * the profile form.
	 */
	private function render_editor_profile_panel( bool $visible = false ): void {
		$hidden = $visible ? '' : ' gg-booking-instructor-dashboard__panel--hidden';
		echo '<div class="gg-booking-instructor-dashboard__panel' . esc_attr( $hidden ) . '">';
		echo '<div class="gg-booking-instructor-profile-form">';

		echo '<div class="gg-booking-profile-photo">';
		echo '<div class="gg-booking-profile-photo__preview">';
		echo '<div class="gg-booking-profile-photo__placeholder"><span class="eicon-person"></span></div>';
		echo '</div>';
		echo '<div class="gg-booking-profile-photo__actions">';
		echo '<span class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm">' . esc_html__( 'Upload Photo', 'gather-grove-booking' ) . '</span>';
		echo '<p class="gg-booking-profile-photo__hint">' . esc_html__( 'JPG, PNG or WebP. Max 5MB.', 'gather-grove-booking' ) . '</p>';
		echo '</div>';
		echo '</div>';

		echo '<div class="gg-booking-profile-section">';
		echo '<h4>' . esc_html__( 'Public Profile', 'gather-grove-booking' ) . '</h4>';

		echo '<div class="gg-booking-profile-field">';
		echo '<label>' . esc_html__( 'Display Name', 'gather-grove-booking' ) . '</label>';
		echo '<input type="text" value="' . esc_attr__( 'Jane Smith', 'gather-grove-booking' ) . '" readonly>';
		echo '</div>';

		// Biography — rich-text on the live dashboard (TinyMCE lazy-loads when the
		// tab opens); the editor mock shows the textarea + the same helper hint.
		echo '<div class="gg-booking-profile-field gg-booking-profile-field--bio">';
		echo '<label>' . esc_html__( 'Biography', 'gather-grove-booking' ) . '</label>';
		echo '<textarea rows="6" readonly>' . esc_textarea( __( 'Certified yoga instructor with 10+ years of teaching experience in vinyasa, yin, and restorative traditions.', 'gather-grove-booking' ) ) . '</textarea>';
		echo '<p class="gg-booking-profile-photo__hint">' . esc_html__( 'Use the toolbar to add bold, italics, lists and links — your formatting shows on your public profile.', 'gather-grove-booking' ) . '</p>';
		echo '</div>';

		// Specialties — repeater with add/remove affordances (mirrors live).
		echo '<div class="gg-booking-profile-field">';
		echo '<label>' . esc_html__( 'Specialties', 'gather-grove-booking' ) . '</label>';
		echo '<div class="gg-booking-repeat" data-gg-repeat="specialties">';
		echo '<div class="gg-booking-repeat__rows">';
		foreach ( [ 'Vinyasa Flow', 'Restorative', 'Beginners' ] as $sample_specialty ) {
			echo '<div class="gg-booking-repeat__row">';
			printf(
				'<input type="text" class="gg-booking-instructor-specialty" value="%s" readonly>',
				esc_attr( $sample_specialty )
			);
			echo '<button type="button" class="gg-booking-repeat__remove" aria-label="' . esc_attr__( 'Remove', 'gather-grove-booking' ) . '" disabled>&times;</button>';
			echo '</div>';
		}
		echo '</div>';
		echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm gg-booking-repeat__add" disabled>' . esc_html__( '+ Add specialty', 'gather-grove-booking' ) . '</button>';
		echo '</div>';
		echo '<p class="gg-booking-profile-photo__hint">' . esc_html__( 'Shown on your public profile.', 'gather-grove-booking' ) . '</p>';
		echo '</div>';

		// External Links — label/url repeater (mirrors live; was missing).
		echo '<div class="gg-booking-profile-field">';
		echo '<label>' . esc_html__( 'External Links', 'gather-grove-booking' ) . '</label>';
		echo '<div class="gg-booking-repeat" data-gg-repeat="links">';
		echo '<div class="gg-booking-repeat__rows">';
		$sample_links = [
			[ 'label' => __( 'Instagram', 'gather-grove-booking' ), 'url' => 'https://instagram.com/janesmith' ],
			[ 'label' => __( 'Website', 'gather-grove-booking' ), 'url' => 'https://janesmith.com' ],
		];
		foreach ( $sample_links as $sample_link ) {
			echo '<div class="gg-booking-repeat__row gg-booking-instructor-link-row">';
			printf(
				'<input type="text" class="gg-booking-instructor-link-label" value="%s" readonly>',
				esc_attr( $sample_link['label'] )
			);
			printf(
				'<input type="url" class="gg-booking-instructor-link-url" value="%s" readonly>',
				esc_attr( $sample_link['url'] )
			);
			echo '<button type="button" class="gg-booking-repeat__remove" aria-label="' . esc_attr__( 'Remove', 'gather-grove-booking' ) . '" disabled>&times;</button>';
			echo '</div>';
		}
		echo '</div>';
		echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm gg-booking-repeat__add" disabled>' . esc_html__( '+ Add link', 'gather-grove-booking' ) . '</button>';
		echo '</div>';
		echo '<p class="gg-booking-profile-photo__hint">' . esc_html__( 'Personal site, social profiles, portfolio — shown as clickable pills on your public profile.', 'gather-grove-booking' ) . '</p>';
		echo '</div>';

		echo '</div>'; // .gg-booking-profile-section

		// Notifications — cadence selector (mirrors live; was missing).
		echo '<div class="gg-booking-profile-section">';
		echo '<h4>' . esc_html__( 'Notifications', 'gather-grove-booking' ) . '</h4>';
		echo '<div class="gg-booking-profile-field">';
		echo '<label>' . esc_html__( 'Booking Notifications', 'gather-grove-booking' ) . '</label>';
		echo '<select disabled><option>' . esc_html__( 'Immediate — notify on every booking', 'gather-grove-booking' ) . '</option></select>';
		echo '</div>';
		echo '</div>'; // .gg-booking-profile-section

		echo '<div class="gg-booking-profile-actions">';
		echo '<button type="button" class="gg-booking-btn gg-booking-btn--primary" disabled>' . esc_html__( 'Save Profile', 'gather-grove-booking' ) . '</button>';
		echo '</div>';

		echo '</div>'; // .gg-booking-instructor-profile-form
		echo '</div>'; // panel
	}

	/**
	 * Render the hidden-by-default profile panel. Form is populated via a
	 * REST GET on first tab activation (gg-booking-instructor-profile.js).
	 */
	private function render_profile_panel( int $instructor_post_id ): void {
		// Load TinyMCE + Quicktags on the front end so the bio field can become a
		// rich-text editor. Safe to call during widget render (well before the
		// footer); JS lazy-inits the editor only when the Profile tab opens —
		// initialising inside this display:none panel would give TinyMCE a
		// zero-height iframe (the reason this was deferred in 1.24.0).
		wp_enqueue_editor();

		$photo_id  = (int) get_post_meta( $instructor_post_id, 'gg_instructor_photo_id', true );
		$photo_url = $photo_id ? (string) wp_get_attachment_image_url( $photo_id, 'thumbnail' ) : '';

		$raw_specialties = get_post_meta( $instructor_post_id, 'gg_instructor_specialties', true );
		$specialties     = [];
		if ( is_array( $raw_specialties ) ) {
			$specialties = $raw_specialties;
		} elseif ( is_string( $raw_specialties ) && '' !== $raw_specialties ) {
			$decoded = json_decode( $raw_specialties, true );
			if ( is_array( $decoded ) ) {
				$specialties = $decoded;
			}
		}
		$specialties = array_values( array_map( 'strval', $specialties ) );
		for ( $i = count( $specialties ); $i < 3; $i++ ) {
			$specialties[] = '';
		}
		$specialties = array_slice( $specialties, 0, 10 );

		// External links (repeatable {label,url}); always show at least one row.
		$link_rows = \GatherGrove\Booking\Utilities\InstructorLinks::get( $instructor_post_id );
		if ( empty( $link_rows ) ) {
			$link_rows = [ [ 'label' => '', 'url' => '' ] ];
		}

		$bio     = (string) get_post_meta( $instructor_post_id, 'gg_instructor_bio', true );
		$cadence = (string) get_post_meta( $instructor_post_id, 'gg_instructor_notification_cadence', true );
		if ( ! in_array( $cadence, [ 'immediate', 'daily', 'weekly', 'off' ], true ) ) {
			$cadence = 'immediate';
		}

		$name = (string) get_the_title( $instructor_post_id );

		echo '<div class="gg-booking-instructor-dashboard__panel gg-booking-instructor-dashboard__panel--hidden" id="gg-booking-instructor-panel-profile">';
		echo '<div class="gg-booking-instructor-profile-form">';

		// Photo.
		echo '<div class="gg-booking-profile-photo">';
		echo '<div class="gg-booking-profile-photo__preview" id="gg-booking-instructor-photo-preview">';
		if ( $photo_url ) {
			echo '<img src="' . esc_url( $photo_url ) . '" alt="">';
		} else {
			echo '<div class="gg-booking-profile-photo__placeholder"><span class="eicon-person"></span></div>';
		}
		echo '</div>';
		echo '<div class="gg-booking-profile-photo__actions">';
		echo '<label class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm" for="gg-booking-instructor-photo-input">'
			. esc_html__( 'Upload Photo', 'gather-grove-booking' )
			. '</label>';
		echo '<input type="file" id="gg-booking-instructor-photo-input" accept="image/jpeg,image/png,image/webp" style="display:none;">';
		echo '<p class="gg-booking-profile-photo__hint">'
			. esc_html__( 'JPG, PNG or WebP. Max 5MB.', 'gather-grove-booking' )
			. '</p>';
		echo '</div>';
		echo '</div>';

		echo '<div class="gg-booking-profile-section">';
		echo '<h4>' . esc_html__( 'Public Profile', 'gather-grove-booking' ) . '</h4>';

		echo '<div class="gg-booking-profile-field">';
		echo '<label for="gg-booking-instructor-name">' . esc_html__( 'Display Name', 'gather-grove-booking' ) . '</label>';
		echo '<input type="text" id="gg-booking-instructor-name" value="' . esc_attr( $name ) . '">';
		echo '</div>';

		echo '<div class="gg-booking-profile-field gg-booking-profile-field--bio">';
		echo '<label for="gg-booking-instructor-bio">' . esc_html__( 'Biography', 'gather-grove-booking' ) . '</label>';
		echo '<textarea id="gg-booking-instructor-bio" class="gg-booking-instructor-bio" rows="6">' . esc_textarea( $bio ) . '</textarea>';
		echo '<p class="gg-booking-profile-photo__hint">' . esc_html__( 'Use the toolbar to add bold, italics, lists and links — your formatting shows on your public profile.', 'gather-grove-booking' ) . '</p>';
		echo '</div>';

		echo '<div class="gg-booking-profile-field">';
		echo '<label>' . esc_html__( 'Specialties', 'gather-grove-booking' ) . '</label>';
		echo '<div class="gg-booking-repeat" data-gg-repeat="specialties">';
		echo '<div class="gg-booking-repeat__rows">';
		foreach ( $specialties as $specialty ) {
			echo '<div class="gg-booking-repeat__row">';
			printf(
				'<input type="text" class="gg-booking-instructor-specialty" value="%s" placeholder="%s">',
				esc_attr( (string) $specialty ),
				esc_attr__( 'e.g. Vinyasa Yoga', 'gather-grove-booking' )
			);
			echo '<button type="button" class="gg-booking-repeat__remove" aria-label="' . esc_attr__( 'Remove', 'gather-grove-booking' ) . '">&times;</button>';
			echo '</div>';
		}
		echo '</div>';
		echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm gg-booking-repeat__add">' . esc_html__( '+ Add specialty', 'gather-grove-booking' ) . '</button>';
		echo '</div>';
		echo '<p class="gg-booking-profile-photo__hint">' . esc_html__( 'Shown on your public profile.', 'gather-grove-booking' ) . '</p>';
		echo '</div>';

		echo '<div class="gg-booking-profile-field">';
		echo '<label>' . esc_html__( 'External Links', 'gather-grove-booking' ) . '</label>';
		echo '<div class="gg-booking-repeat" data-gg-repeat="links">';
		echo '<div class="gg-booking-repeat__rows">';
		foreach ( $link_rows as $row ) {
			echo '<div class="gg-booking-repeat__row gg-booking-instructor-link-row">';
			printf(
				'<input type="text" class="gg-booking-instructor-link-label" value="%s" placeholder="%s">',
				esc_attr( (string) ( $row['label'] ?? '' ) ),
				esc_attr__( 'Label (e.g. Instagram)', 'gather-grove-booking' )
			);
			printf(
				'<input type="url" class="gg-booking-instructor-link-url" value="%s" placeholder="https://">',
				esc_attr( (string) ( $row['url'] ?? '' ) )
			);
			echo '<button type="button" class="gg-booking-repeat__remove" aria-label="' . esc_attr__( 'Remove', 'gather-grove-booking' ) . '">&times;</button>';
			echo '</div>';
		}
		echo '</div>';
		echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm gg-booking-repeat__add">' . esc_html__( '+ Add link', 'gather-grove-booking' ) . '</button>';
		echo '</div>';
		echo '<p class="gg-booking-profile-photo__hint">' . esc_html__( 'Personal site, social profiles, portfolio — shown as clickable pills on your public profile.', 'gather-grove-booking' ) . '</p>';
		echo '</div>';

		echo '</div>'; // section

		echo '<div class="gg-booking-profile-section">';
		echo '<h4>' . esc_html__( 'Notifications', 'gather-grove-booking' ) . '</h4>';

		echo '<div class="gg-booking-profile-field">';
		echo '<label for="gg-booking-instructor-cadence">' . esc_html__( 'Booking Notifications', 'gather-grove-booking' ) . '</label>';
		echo '<select id="gg-booking-instructor-cadence">';
		$cadence_options = [
			'immediate' => __( 'Immediate — notify on every booking', 'gather-grove-booking' ),
			'daily'     => __( 'Daily digest — one email per day', 'gather-grove-booking' ),
			'weekly'    => __( 'Weekly digest — one email per week', 'gather-grove-booking' ),
			'off'       => __( 'Off — no booking notifications', 'gather-grove-booking' ),
		];
		foreach ( $cadence_options as $value => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $value ),
				selected( $cadence, $value, false ),
				esc_html( $label )
			);
		}
		echo '</select>';
		echo '</div>';

		echo '</div>'; // section

		echo '<div class="gg-booking-profile-actions">';
		echo '<button type="button" class="gg-booking-btn gg-booking-btn--primary" id="gg-booking-save-instructor-profile">'
			. esc_html__( 'Save Profile', 'gather-grove-booking' )
			. '</button>';
		echo '<span class="gg-booking-profile-feedback" id="gg-booking-instructor-profile-feedback" style="display:none;"></span>';
		echo '</div>';

		echo '</div>'; // .gg-booking-instructor-profile-form
		echo '</div>'; // .gg-booking-instructor-dashboard__panel (profile)
	}

	/**
	 * "Classes needing a sub" — other instructors' open requests, each with a
	 * Take this class button that claims it.
	 *
	 * This is the half of Find a Sub that 1.143.0 never drew: requests could be
	 * raised, and `POST /instructor/sub-requests/{id}/claim` existed, but no
	 * screen called it — the bell and email sent instructors to the public class
	 * page, which can only enrol them. Renders nothing when nothing is open.
	 */
	private function render_sub_board( int $instructor_post_id ): void {
		$rows = \GatherGrove\Booking\Services\SubRequestService::open_for_others( $instructor_post_id );
		if ( [] === $rows ) {
			return;
		}

		$tz = DateTimeHelper::get_site_timezone();

		echo '<section class="gg-booking-sub-board" id="' . esc_attr( \GatherGrove\Booking\Services\SubRequestNotifier::BOARD_ANCHOR ) . '">';
		echo '<h3 class="gg-booking-sub-board__title">' . esc_html__( 'Classes needing a sub', 'gather-grove-booking' ) . '</h3>';
		echo '<ul class="gg-booking-sub-board__list">';

		foreach ( $rows as $row ) {
			$when = DateTimeHelper::to_local( DateTimeHelper::from_db( (string) $row->start_datetime ), $tz )->format( 'D M j, g:ia' );

			echo '<li class="gg-booking-sub-board__item">';
			printf(
				'<span class="gg-booking-sub-board__class">%1$s</span> <span class="gg-booking-sub-board__meta">%2$s · %3$s</span>',
				esc_html( (string) get_the_title( (int) $row->class_id ) ),
				esc_html( $when ),
				esc_html(
					sprintf(
						/* translators: %s: name of the instructor who asked for cover. */
						__( 'asked by %s', 'gather-grove-booking' ),
						(string) get_the_title( (int) $row->requested_by )
					)
				)
			);
			echo '<div class="gg-booking-find-a-sub" data-request-id="' . esc_attr( (string) $row->id ) . '">';
			echo '<button type="button" class="gg-booking-btn gg-booking-btn--primary gg-booking-btn--sm gg-booking-find-a-sub__claim" data-find-a-sub="claim">'
				. esc_html__( 'Take this class', 'gather-grove-booking' )
				. '</button>';
			echo '<span class="gg-booking-find-a-sub__feedback" role="status" aria-live="polite"></span>';
			echo '</div>';
			echo '</li>';
		}

		echo '</ul>';
		echo '</section>';
	}

	/**
	 * The Find-a-Sub control for one session.
	 *
	 * Two states, decided by whether a request is already open: ask for cover,
	 * or show that cover has been asked for with a way to take it back. The
	 * open state deliberately names nobody — a request is a request until
	 * somebody claims it, and claiming happens on the OTHER instructors'
	 * dashboards, in {@see self::render_sub_board()}.
	 */
	private function render_find_a_sub( int $session_id ): void {
		$open = \GatherGrove\Booking\Services\SubRequestService::open_for_session( $session_id );

		echo '<div class="gg-booking-find-a-sub" data-session-id="' . esc_attr( (string) $session_id ) . '">';

		if ( null === $open ) {
			echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm gg-booking-find-a-sub__request" data-find-a-sub="request">'
				. esc_html__( 'Find a Sub', 'gather-grove-booking' )
				. '</button>';
		} else {
			echo '<span class="gg-booking-find-a-sub__pending">'
				. esc_html__( 'Sub requested — waiting for a taker', 'gather-grove-booking' )
				. '</span>';
			echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm gg-booking-find-a-sub__withdraw" data-find-a-sub="withdraw">'
				. esc_html__( 'Withdraw', 'gather-grove-booking' )
				. '</button>';
		}

		echo '<span class="gg-booking-find-a-sub__feedback" role="status" aria-live="polite"></span>';
		echo '</div>';
	}

	/**
	 * One roster row's funding line — "how is this person covered for today?".
	 *
	 * Rendered inside the name/contact stack rather than as its own grid
	 * column so it inherits the existing responsive behaviour untouched.
	 *
	 * @param object $row Roster row from render_session_roster()'s query.
	 */
	private static function render_funding_line( object $row ): void {
		$funding = BookingAmountDisplay::funding_summary( $row );

		if ( null === $funding ) {
			return;
		}

		printf(
			'<span class="gg-booking-roster-row__funding"><span class="gg-booking-roster-row__funding-badge gg-booking-roster-row__funding-badge--%1$s"%2$s>%3$s</span></span>',
			esc_attr( $funding['token'] ),
			'' !== $funding['detail'] ? ' title="' . esc_attr( $funding['detail'] ) . '"' : '',
			esc_html( $funding['label'] )
		);
	}

	/**
	 * Render a collapsible roster for one session with check-in controls.
	 * Uses native <details>/<summary> for the toggle so we don't need JS just
	 * to expand — JS only handles the AJAX mutation.
	 */
	private function render_session_roster( int $session_id, int $seats_taken = 0, int $capacity = 0, array $opts = [] ): void {
		global $wpdb;

		$show_walk_in = (bool) ( $opts['show_walk_in'] ?? true );
		$show_contact = (bool) ( $opts['show_contact'] ?? true );
		$show_message = (bool) ( $opts['show_message'] ?? true );
		$show_funding = (bool) ( $opts['show_funding'] ?? false );

		// package_later_count = how many further SEATS the client has taken off
		// the SAME pack since this booking. The row's balance is then
		// reconstructed backwards from the pack's live `sessions_remaining`,
		// which keeps each row true for its own date instead of parroting
		// today's number onto history.
		//
		// 🚨 SEATS, NOT BOOKINGS. `PackageService::deduct_session()` debits by
		// the booking's `group_size` (rule 130) — one booking for a member plus
		// a guest takes TWO sessions off the pack. Counting rows here instead
		// of seats reports a rosier balance than the client actually has, and
		// only on the group bookings, so it looks right almost everywhere.
		//
		// Counting BACK from the live balance rather than forward from
		// sessions_total is the other deliberate half: `adjust_sessions()`
		// moves `sessions_remaining` WITHOUT touching `sessions_used` or
		// leaving a booking behind, so an admin correction desynchronises the
		// two. Anchoring on the authoritative live figure means the most recent
		// row always matches what the client will be told at the desk, and any
		// divergence is pushed into the distant past rather than into the
		// number that matters. Ordered by created_at with id as the tiebreak so
		// two bookings made in the same second stay deterministic.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT b.id AS booking_id,
				        b.client_id,
				        b.guest_name,
				        b.guest_email,
				        b.payment_status,
				        b.payment_method,
				        b.client_package_id,
				        COALESCE( u.display_name, c.name, b.guest_name, %s ) AS display_name,
				        COALESCE( NULLIF( c.email, '' ), u.user_email, NULLIF( b.guest_email, '' ) ) AS contact_email,
				        c.phone AS contact_phone,
				        a.status AS attendance_status,
				        cp.sessions_total AS package_sessions_total,
				        cp.sessions_remaining AS package_sessions_remaining,
				        GREATEST( 1, b.group_size ) AS package_seats,
				        CASE WHEN b.client_package_id IS NULL OR b.client_package_id = 0 THEN NULL ELSE (
				            SELECT COALESCE( SUM( GREATEST( 1, b2.group_size ) ), 0 )
				              FROM %i b2
				             WHERE b2.client_package_id = b.client_package_id
				               AND b2.status <> 'cancelled'
				               AND ( b2.created_at > b.created_at
				                     OR ( b2.created_at = b.created_at AND b2.id > b.id ) )
				        ) END AS package_later_count
				 FROM %i b
				 LEFT JOIN %i c ON c.id = b.client_id
				 LEFT JOIN {$wpdb->users} u ON u.ID = c.user_id
				 LEFT JOIN %i a ON a.booking_id = b.id
				 LEFT JOIN %i cp ON cp.id = b.client_package_id
				 WHERE b.session_id = %d
				   AND b.status = 'confirmed'
				 ORDER BY COALESCE( u.display_name, c.name, b.guest_name ) ASC",
				__( 'Guest', 'gather-grove-booking' ),
				DbTables::bookings(),
				DbTables::bookings(),
				DbTables::clients(),
				DbTables::attendance(),
				DbTables::client_packages(),
				$session_id
			)
		);

		$count   = count( $rows );
		$is_full = $capacity > 0 && $seats_taken >= $capacity;

		echo '<details class="gg-booking-instructor-dashboard__roster" data-session-id="' . esc_attr( (string) $session_id ) . '"'
			. ( $show_contact ? ' data-show-contact="1"' : '' )
			// Rule 187: staff who may move money are asked about it on a late cancel.
			. ( \GatherGrove\Booking\Services\LateCancelMoney::can_choose() ? ' data-late-money="1"' : '' ) . '>';
		printf(
			'<summary class="gg-booking-instructor-dashboard__roster-heading">%s <span class="gg-booking-instructor-dashboard__roster-count">(%d)</span></summary>',
			esc_html__( 'Roster', 'gather-grove-booking' ),
			(int) $count
		);

		if ( empty( $rows ) ) {
			echo '<p class="gg-booking-instructor-dashboard__roster-empty">'
				. esc_html__( 'No bookings yet.', 'gather-grove-booking' )
				. '</p>';
		} else {
			echo '<ul class="gg-booking-instructor-dashboard__roster-list">';

			// One package lookup for the roster (the funding line reads it).
			BookingAmountDisplay::prime_rows( $rows );

			// Who still owes a signature — the same live verdict as the admin
			// attendance roster (1.188.0). The instructor is often the only
			// person standing in front of them before class, so the flag has
			// to reach this screen, not just the office's.
			$owing_waiver = \GatherGrove\Booking\Services\WaiverComplianceService::owing_client_ids(
				array_map( static fn( object $r ): int => (int) ( $r->client_id ?? 0 ), $rows )
			);

			foreach ( $rows as $row ) {
				$attendance = (string) ( $row->attendance_status ?? '' );
				echo '<li class="gg-booking-roster-row" data-booking-id="' . esc_attr( (string) $row->booking_id ) . '">';

				echo '<span class="gg-booking-roster-row__who">';
				echo '<span class="gg-booking-roster-row__name">' . esc_html( (string) $row->display_name ) . '</span>';
				if ( isset( $owing_waiver[ (int) ( $row->client_id ?? 0 ) ] ) ) {
					echo '<span class="gg-booking-roster-row__waiver" title="' . esc_attr__( 'Has not signed a required waiver — collect a signature at the door.', 'gather-grove-booking' ) . '">'
						. esc_html__( 'Owes a waiver', 'gather-grove-booking' )
						. '</span>';
				}
				if ( $show_contact ) {
					$email = (string) ( $row->contact_email ?? '' );
					$phone = (string) ( $row->contact_phone ?? '' );
					if ( '' !== $email || '' !== $phone ) {
						echo '<span class="gg-booking-roster-row__contact">';
						if ( '' !== $email && is_email( $email ) ) {
							echo '<a class="gg-booking-roster-row__contact-email" href="' . esc_url( 'mailto:' . $email ) . '">' . esc_html( $email ) . '</a>';
						}
						if ( '' !== $phone ) {
							echo '<a class="gg-booking-roster-row__contact-phone" href="' . esc_url( 'tel:' . preg_replace( '/[^\d+]/', '', $phone ) ) . '">' . esc_html( $phone ) . '</a>';
						}
						echo '</span>';
					}
				}
				if ( $show_funding ) {
					self::render_funding_line( $row );
				}
				echo '</span>';

				echo '<span class="gg-booking-roster-row__status gg-booking-roster-row__status--' . esc_attr( '' !== $attendance ? $attendance : 'pending' ) . '"'
					. ' data-status="' . esc_attr( $attendance ) . '">'
					. esc_html( self::attendance_label( $attendance ) )
					. '</span>';

				echo '<span class="gg-booking-roster-row__actions">';
				$actions = [
					'attended'    => __( 'Attended', 'gather-grove-booking' ),
					'no_show'     => __( 'No-show', 'gather-grove-booking' ),
					'late_cancel' => __( 'Late cancel', 'gather-grove-booking' ),
				];
				foreach ( $actions as $status => $label ) {
					printf(
						'<button type="button" class="gg-booking-btn gg-booking-btn--sm gg-booking-roster-row__action gg-booking-roster-row__action--%1$s" data-check-in data-session-id="%2$d" data-booking-id="%3$d" data-status="%1$s">%4$s</button>',
						esc_attr( $status ),
						(int) $session_id,
						(int) $row->booking_id,
						esc_html( $label )
					);
				}
				echo '</span>';

				echo '</li>';
			}

			echo '</ul>';

			if ( [] !== $owing_waiver ) {
				echo '<p class="gg-booking-instructor-dashboard__waiver-hint">'
					. esc_html__( 'Anyone marked "Owes a waiver" has not signed yet — please collect a signature at the door before class.', 'gather-grove-booking' )
					. '</p>';
			}
		}

		if ( $show_message && $count > 0 ) {
			$this->render_message_class_form( $session_id );
		}

		if ( $show_walk_in ) {
			$this->render_walk_in_form( $session_id, $is_full );
		}

		echo '</details>';
	}

	/**
	 * Render the "✉ Message Class" collapsible form below the roster list.
	 * JS wires submission to POST /instructor/sessions/{id}/message, which
	 * emails every confirmed participant (shared ParticipantMessenger path).
	 */
	private function render_message_class_form( int $session_id ): void {
		echo '<div class="gg-booking-message-class" data-message-class data-session-id="' . esc_attr( (string) $session_id ) . '">';

		echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm gg-booking-message-class__toggle" aria-expanded="false">'
			. esc_html__( 'Message Class', 'gather-grove-booking' )
			. '</button>';

		echo '<div class="gg-booking-message-class__form" hidden>';

		echo wp_kses(
			'<input type="text" class="gg-booking-message-class__subject" maxlength="150" placeholder="' . esc_attr__( 'Subject', 'gather-grove-booking' ) . '" aria-label="' . esc_attr__( 'Subject', 'gather-grove-booking' ) . '" />',
			\GatherGrove\Booking\Utilities\WidgetKses::allowed()
		);
		echo wp_kses(
			'<textarea class="gg-booking-message-class__body" rows="4" placeholder="' . esc_attr__( 'Your message to everyone booked into this class…', 'gather-grove-booking' ) . '" aria-label="' . esc_attr__( 'Message', 'gather-grove-booking' ) . '"></textarea>',
			\GatherGrove\Booking\Utilities\WidgetKses::allowed()
		);
		echo wp_kses(
			'<label class="gg-booking-message-class__copy"><input type="checkbox" class="gg-booking-message-class__copy-toggle" /> ' . esc_html__( 'Send me a copy', 'gather-grove-booking' ) . '</label>',
			\GatherGrove\Booking\Utilities\WidgetKses::allowed()
		);

		echo '<div class="gg-booking-message-class__actions">';
		echo '<button type="button" class="gg-booking-btn gg-booking-btn--sm gg-booking-message-class__send">'
			. esc_html__( 'Send', 'gather-grove-booking' )
			. '</button>';
		echo '</div>';

		echo '<p class="gg-booking-message-class__feedback" style="display:none;" role="status"></p>';

		echo '</div>'; // __form
		echo '</div>'; // .gg-booking-message-class
	}

	/**
	 * Render the "+ Add Walk-in" collapsible form below the roster list.
	 * The override-capacity checkbox only appears (and is required) when
	 * the session is full. JS wires submission to
	 * POST /instructor/sessions/{id}/walk-in.
	 */
	private function render_walk_in_form( int $session_id, bool $is_full ): void {
		echo '<div class="gg-booking-walkin" data-session-id="' . esc_attr( (string) $session_id ) . '">';

		echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm gg-booking-walkin__toggle" aria-expanded="false">'
			. '+ ' . esc_html__( 'Add Walk-in', 'gather-grove-booking' )
			. '</button>';

		echo '<div class="gg-booking-walkin__form" hidden>';

		echo '<div class="gg-booking-walkin__row">';
		echo '<label class="gg-booking-walkin__field">';
		echo '<span>' . esc_html__( 'First name', 'gather-grove-booking' ) . '</span>';
		echo '<input type="text" data-walkin-field="first_name" autocomplete="given-name" required>';
		echo '</label>';
		echo '<label class="gg-booking-walkin__field">';
		echo '<span>' . esc_html__( 'Last name', 'gather-grove-booking' ) . '</span>';
		echo '<input type="text" data-walkin-field="last_name" autocomplete="family-name">';
		echo '</label>';
		echo '</div>';

		echo '<div class="gg-booking-walkin__row">';
		echo '<label class="gg-booking-walkin__field">';
		echo '<span>' . esc_html__( 'Email', 'gather-grove-booking' ) . '</span>';
		echo '<input type="email" data-walkin-field="email" autocomplete="email" required>';
		echo '</label>';
		echo '<label class="gg-booking-walkin__field">';
		echo '<span>' . esc_html__( 'Phone (optional)', 'gather-grove-booking' ) . '</span>';
		echo '<input type="tel" data-walkin-field="phone" autocomplete="tel">';
		echo '</label>';
		echo '</div>';

		if ( $is_full ) {
			echo '<label class="gg-booking-walkin__override">';
			echo '<input type="checkbox" data-walkin-field="override_capacity">';
			echo '<span>' . esc_html__( 'This session is full — add them anyway', 'gather-grove-booking' ) . '</span>';
			echo '</label>';
		}

		echo '<div class="gg-booking-walkin__actions">';
		echo '<button type="button" class="gg-booking-btn gg-booking-btn--primary gg-booking-btn--sm" data-walkin-submit>'
			. esc_html__( 'Add to Class', 'gather-grove-booking' )
			. '</button>';
		echo '<span class="gg-booking-walkin__feedback" data-walkin-feedback></span>';
		echo '</div>';

		echo '</div>'; // .gg-booking-walkin__form
		echo '</div>'; // .gg-booking-walkin
	}

	/**
	 * Editor-only walk-in sample: renders the form open (not collapsed) so
	 * studios can style every field at a glance. All inputs are disabled
	 * and the submit button is non-functional (wrapped in the
	 * gg-booking-instructor-dashboard--editor scope which sets pointer-events:none).
	 */
	private function render_editor_walk_in_sample( bool $is_full ): void {
		echo '<div class="gg-booking-walkin">';

		echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm gg-booking-walkin__toggle" aria-expanded="true">'
			. '+ ' . esc_html__( 'Add Walk-in', 'gather-grove-booking' )
			. '</button>';

		echo '<div class="gg-booking-walkin__form">';

		echo '<div class="gg-booking-walkin__row">';
		echo '<label class="gg-booking-walkin__field"><span>' . esc_html__( 'First name', 'gather-grove-booking' ) . '</span>';
		echo '<input type="text" value="' . esc_attr__( 'Priya', 'gather-grove-booking' ) . '" disabled></label>';
		echo '<label class="gg-booking-walkin__field"><span>' . esc_html__( 'Last name', 'gather-grove-booking' ) . '</span>';
		echo '<input type="text" value="' . esc_attr__( 'Patel', 'gather-grove-booking' ) . '" disabled></label>';
		echo '</div>';

		echo '<div class="gg-booking-walkin__row">';
		echo '<label class="gg-booking-walkin__field"><span>' . esc_html__( 'Email', 'gather-grove-booking' ) . '</span>';
		echo '<input type="email" value="priya@example.com" disabled></label>';
		echo '<label class="gg-booking-walkin__field"><span>' . esc_html__( 'Phone (optional)', 'gather-grove-booking' ) . '</span>';
		echo '<input type="tel" value="" disabled></label>';
		echo '</div>';

		if ( $is_full ) {
			echo '<label class="gg-booking-walkin__override">';
			echo '<input type="checkbox" disabled>';
			echo '<span>' . esc_html__( 'This session is full — add them anyway', 'gather-grove-booking' ) . '</span>';
			echo '</label>';
		}

		echo '<div class="gg-booking-walkin__actions">';
		echo '<button type="button" class="gg-booking-btn gg-booking-btn--primary gg-booking-btn--sm" disabled>'
			. esc_html__( 'Add to Class', 'gather-grove-booking' )
			. '</button>';
		echo '</div>';

		echo '</div>'; // .gg-booking-walkin__form
		echo '</div>'; // .gg-booking-walkin
	}

	/**
	 * Human label for an attendance status, including the pending/empty case.
	 */
	private static function attendance_label( string $status ): string {
		switch ( $status ) {
			case 'attended':
				return __( 'Attended', 'gather-grove-booking' );
			case 'no_show':
				return __( 'No-show', 'gather-grove-booking' );
			case 'late_cancel':
				return __( 'Late cancel', 'gather-grove-booking' );
			case 'excused':
				return __( 'Excused', 'gather-grove-booking' );
			case 'registered':
				return __( 'Registered', 'gather-grove-booking' );
			default:
				return __( 'Not checked in', 'gather-grove-booking' );
		}
	}

	/**
	 * Render the logout button when enabled. Uses `wp_logout_url()` so
	 * WordPress handles the logout nonce automatically.
	 *
	 * @param array<string, mixed> $settings Widget settings.
	 */
	/**
	 * Renders the "My Account" switch-view link for instructors who also take
	 * classes. Links to the configured My Account page; renders nothing when the
	 * toggle is off or no My Account page is set. In editor mode it always shows
	 * a sample (href="#") so the link is stylable.
	 */
	private function render_account_switch_link( array $settings, bool $editor = false ): void {
		if ( 'yes' !== ( $settings['show_account_link'] ?? 'yes' ) ) {
			return;
		}

		if ( $editor ) {
			$url = '#';
		} else {
			$url = (string) SettingsManager::get( 'general.my_account_page_url', '' );
			if ( '' === $url ) {
				return;
			}
		}

		$text = (string) ( $settings['account_link_text'] ?? '' );
		if ( '' === $text ) {
			$text = __( 'My Account', 'gather-grove-booking' );
		}

		printf(
			'<div class="gg-booking-dashboard-switch"><a class="gg-booking-dashboard-switch__link" href="%1$s">%2$s <span aria-hidden="true">&rarr;</span></a></div>',
			esc_url( $url ),
			esc_html( $text )
		);
	}

	private function render_logout_button( array $settings ): void {
		if ( 'yes' !== ( $settings['show_logout'] ?? '' ) ) {
			return;
		}

		$label      = (string) ( $settings['logout_button_text'] ?? __( 'Log out', 'gather-grove-booking' ) );
		$redirect   = (string) ( $settings['logout_redirect_url']['url'] ?? '' );
		$redirect   = '' !== $redirect ? $redirect : home_url();
		$logout_url = wp_logout_url( $redirect );

		echo '<div class="gg-booking-instructor-dashboard__logout">';
		echo '<a class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm" href="' . esc_url( $logout_url ) . '">'
			. esc_html( $label )
			. '</a>';
		echo '</div>';
	}
}
