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

use GatherGrove\Booking\Render\InstructorDashboardRenderer;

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

	/**
	 * Renders through InstructorDashboardRenderer — the same body the shortcode and the REST
	 * fragments use (works without Elementor, 1.252.0).
	 */
	protected function render(): void {
		( new InstructorDashboardRenderer( $this->get_settings_for_display(), (string) $this->get_id() ) )->render();
	}

}
