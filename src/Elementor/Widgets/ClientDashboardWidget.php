<?php
/**
 * Elementor widget — logged-in client dashboard.
 *
 * Shows the current user's upcoming bookings, past bookings, and active
 * packages. Cancel actions go through the REST API; this widget never
 * mutates state itself.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\Widgets;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Core\REST\Nonce;
use GatherGrove\Booking\Services\BirthdayMonth;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Services\BillingOptions;
use GatherGrove\Booking\Services\ClientService;
use GatherGrove\Booking\Services\PackageService;
use GatherGrove\Booking\Services\PaymentMethods;
use GatherGrove\Booking\Services\SlidingScale;
use GatherGrove\Booking\Services\WaiverComplianceService;
use GatherGrove\Booking\Services\WaiverService;
use GatherGrove\Booking\Models\WaiverSignature;
use GatherGrove\Booking\Services\BalanceService;
use GatherGrove\Booking\Utilities\CurrencyHelper;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\LabelHelper;
use GatherGrove\Core\Elementor\Kit\ButtonControls;
use GatherGrove\Core\Elementor\Kit\LayoutControls;
use GatherGrove\Core\Elementor\Kit\TabControls;
use GatherGrove\Core\Elementor\Kit\EditorPreviewControls;
use GatherGrove\Core\Elementor\Kit\FieldControls;
use GatherGrove\Core\Elementor\Kit\PaletteControls;

final class ClientDashboardWidget extends \Elementor\Widget_Base {

	use ButtonControls;
	use LayoutControls;
	use TabControls;
	use EditorPreviewControls;
	use FieldControls;
	use PaletteControls;

	/**
	 * Per-render memo of which waivers concern which household member.
	 *
	 * @var array<int, int[]>
	 */
	private array $relevant_waivers_cache = [];

	// ---------------------------------------------------------------------------
	// Widget identity
	// ---------------------------------------------------------------------------

	public function get_name(): string {
		return 'gg_client_dashboard';
	}

	public function get_title(): string {
		return esc_html__( 'Client Dashboard', 'gather-grove-booking' );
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
		return [ 'gather-grove-booking-core' ];
	}

	/** @return string[] */
	public function get_style_depends(): array {
		return [ 'gather-grove-booking' ];
	}

	public function get_keywords(): array {
		return [ 'dashboard', 'account', 'bookings', 'gather grove' ];
	}

	// ---------------------------------------------------------------------------
	// Controls
	// ---------------------------------------------------------------------------

	protected function register_controls(): void {
		$this->register_content_controls();
		$this->register_style_controls();
	}

	private function register_content_controls(): void {
		$this->start_controls_section(
			'section_display',
			[
				'label' => esc_html__( 'Display Settings', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
			]
		);

		$this->add_control(
			'show_upcoming',
			[
				'label'        => esc_html__( 'Show Upcoming', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			]
		);

		$this->add_control(
			'show_past',
			[
				'label'        => esc_html__( 'Show Past', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			]
		);

		$this->add_control(
			'show_packages',
			[
				'label'        => esc_html__( 'Show Packages', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			]
		);

		$this->add_control(
			'show_memberships',
			[
				'label'        => esc_html__( 'Show Memberships', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			]
		);

		$this->add_control(
			'show_enrollments',
			[
				'label'        => esc_html__( 'Show Enrollments', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
				'description'  => esc_html__( 'The enrollments section only renders when the client has at least one active or pending course enrollment.', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'show_waivers',
			[
				'label'        => esc_html__( 'Show Waivers', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
				'description'  => esc_html__( 'Lets clients review and sign your active waivers. The section only renders when at least one active waiver exists.', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'show_waitlist',
			[
				'label'        => esc_html__( 'Show Waitlist', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
				'description'  => esc_html__( 'The waitlist section only renders when the client is on at least one waitlist.', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'show_profile',
			[
				'label'        => esc_html__( 'Show Profile Tab', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			]
		);

		$this->add_control(
			'show_notification_prefs',
			[
				'label'        => esc_html__( 'Show Notifications Tab', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
				'description'  => esc_html__( 'Lets clients toggle which automated emails they receive. Operational notifications (booking changes, payment confirmations) always send and are not shown.', 'gather-grove-booking' ),
			]
		);

		
		// free build, so neither should the switch that toggles it (wp.org
		// Round 9 — the free artifact must not describe paid features).
		

		$this->add_control(
			'show_gift_card_redeem',
			[
				'label'        => esc_html__( 'Show Redeem Gift Card Tab', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
				'description'  => esc_html__( 'A "Gift Card" tab where a client redeems a gift card code to their account balance. Only appears once the studio has issued at least one gift card.', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'show_client_name',
			[
				'label'   => esc_html__( 'Show Client Name', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::SWITCHER,
				'default' => 'yes',
			]
		);

		$this->add_control(
			'greeting_text',
			[
				'label'       => esc_html__( 'Greeting Text', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::TEXT,
				'default'     => esc_html__( 'Hi,', 'gather-grove-booking' ),
				'placeholder' => esc_html__( 'Hi,', 'gather-grove-booking' ),
				'condition'   => [
					'show_client_name' => 'yes',
				],
				'description' => esc_html__( 'Text shown before the client\'s name. e.g. "Hi," or "Welcome back," or "Hello,"', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'upcoming_limit',
			[
				'label'       => esc_html__( 'Upcoming Limit', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::NUMBER,
				'min'         => 1,
				'max'         => 20,
				'default'     => 5,
				'description' => esc_html__( 'How many upcoming bookings show before the list collapses behind a "Show all" button.', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'past_limit',
			[
				'label'   => esc_html__( 'Past Limit', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::NUMBER,
				'min'     => 1,
				'max'     => 50,
				'default' => 10,
			]
		);

		$this->add_control(
			'login_message',
			[
				'label'   => esc_html__( 'Login Message', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::TEXTAREA,
				'default' => esc_html__( 'Please log in to view your bookings and account details.', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'empty_upcoming_text',
			[
				'label'   => esc_html__( 'Empty Upcoming Text', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::TEXT,
				// Default honours the studio's Classes label override (rule 124).
				// Studios who saved a layout before this default existed keep
				// their saved value — this only affects fresh widget instances.
				'default' => sprintf(
					/* translators: 1: plural label e.g. "classes", 2: singular label e.g. "class" */
					esc_html__( 'No upcoming %1$s. Book a %2$s today!', 'gather-grove-booking' ),
					mb_strtolower( LabelHelper::class_plural() ),
					mb_strtolower( LabelHelper::class_singular() )
				),
			]
		);

		$this->add_control(
			'empty_past_text',
			[
				'label'   => esc_html__( 'Empty Past Text', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::TEXT,
				'default' => esc_html__( 'No past bookings yet.', 'gather-grove-booking' ),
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

		// Switch-view link to the Instructor Portal, shown ONLY to members who are
		// also linked to an instructor profile. Links to
		// general.instructor_dashboard_page_url. (The Instructor dashboard
		// reciprocates with a "My Account" link.)
		$this->add_control(
			'show_instructor_link',
			[
				'label'        => esc_html__( 'Show "Instructor Portal" Link', 'gather-grove-booking' ),
				'description'  => esc_html__( 'For members who are also instructors — a link to their instructor portal. Shown only to linked instructors, and only when an Instructor Dashboard page is set in General Settings.', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			]
		);

		$this->add_control(
			'instructor_link_text',
			[
				'label'     => esc_html__( '"Instructor Portal" Link Text', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::TEXT,
				'default'   => esc_html__( 'Instructor Portal', 'gather-grove-booking' ),
				'condition' => [ 'show_instructor_link' => 'yes' ],
			]
		);

		// Tab labels — member-facing wording a studio makes its own. Blank
		// (the default) keeps the translated built-in label; the placeholder
		// shows it. Stored per widget, so two dashboards can differ.
		$this->add_control(
			'tab_labels_heading',
			[
				'label'     => esc_html__( 'Tab Labels', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::HEADING,
				'separator' => 'before',
			]
		);
		foreach ( self::tab_label_defaults() as $gg_tab_key => $gg_tab_default ) {
			$this->add_control(
				'tab_label_' . $gg_tab_key,
				[
					/* translators: %s: the built-in tab label, e.g. "My Bookings" */
					'label'       => sprintf( esc_html__( '"%s" tab', 'gather-grove-booking' ), esc_html( $gg_tab_default ) ),
					'type'        => \Elementor\Controls_Manager::TEXT,
					'default'     => '',
					'placeholder' => $gg_tab_default,
					'label_block' => false,
				]
			);
		}
		// Sibling-registered tabs, matched by id. Blank keeps the label the
		// sibling supplies (Courses' own site-wide "Learning" setting), so a
		// per-page rename here wins only when the studio types one.
		foreach ( self::external_tab_label_controls() as $gg_tab_id => $gg_tab_name ) {
			$this->add_control(
				'tab_label_' . $gg_tab_id,
				[
					'label'       => $gg_tab_name,
					'type'        => \Elementor\Controls_Manager::TEXT,
					'default'     => '',
					'placeholder' => esc_html__( 'Leave blank to use the plugin’s own label', 'gather-grove-booking' ),
					'label_block' => false,
				]
			);
		}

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

		// ── Editor Preview ─────────────────────────────────────────────────
		// The dashboard renders one panel at a time behind tabs (My Bookings /
		// My Profile / Notifications), so the Profile + Notifications panels are
		// invisible in the editor by default. This switcher renders the chosen
		// panel as a styleable sample in the canvas. Sample-only (no Real-data
		// toggle): the dashboard is viewer-specific, so "real data" would just
		// show the editing admin's own account. No front-end effect.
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
				'default_state'  => 'bookings',
				'states'         => [
					'bookings'      => esc_html__( 'My Bookings', 'gather-grove-booking' ),
					'profile'       => esc_html__( 'My Profile', 'gather-grove-booking' ),
					'notifications' => esc_html__( 'Notifications', 'gather-grove-booking' ),
					'waivers'       => esc_html__( 'Waivers', 'gather-grove-booking' ),
					'household'     => esc_html__( 'Household', 'gather-grove-booking' ),
					'gift_card'     => esc_html__( 'Gift Card', 'gather-grove-booking' ),
				],
			]
		);

		// Editor-only force-state preview (Kit-consistent across all widgets).
		$this->gg_register_interactive_state_control( [ 'states' => [ 'hover', 'focus' ] ] );

		$this->end_controls_section();
	}

	private function register_style_controls(): void {
		// The previous global content_alignment was removed in v0.7.28 — it
		// cascaded text-align across the whole widget AND set both tab and
		// owned-card alignment vars at once, clobbering individual element
		// alignment intent. Per-element alignment now lives in the existing
		// Element Alignment section further down. Studios who specifically
		// want everything aligned the same way set each element to the same
		// value there.

		// ── Layout ───────────────────────────────────────────────────────────
		// Canonical Layout section (rule 117 + Kit `LayoutControls`). A master
		// Content Alignment cascades to every element via inherited text-align
		// (headings + card text) and the flex-justify vars the tabs + cards
		// consume, so it genuinely moves the whole dashboard; the per-element
		// Element Alignment subsection below overrides the master per element.
		// A blank master = each element keeps its own default.
		$this->start_controls_section(
			'section_layout',
			[
				'label' => esc_html__( 'Layout', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		$this->gg_register_layout_controls(
			[
				'frame'     => true,
				'container' => [
					'key'         => 'dashboard_content_align',
					'label'       => esc_html__( 'Content Alignment', 'gather-grove-booking' ),
					'selector'    => '{{WRAPPER}}',
					'mode'        => 'var',
					'description' => esc_html__( 'Master alignment for the whole dashboard. Override individual elements below.', 'gather-grove-booking' ),
					'dictionary'  => [
						'left'   => 'text-align: left; --gg-tabs-justify: flex-start; --gg-dash-card-justify: flex-start; --gg-dash-card-text-align: left;',
						'center' => 'text-align: center; --gg-tabs-justify: center; --gg-dash-card-justify: center; --gg-dash-card-text-align: center;',
						'right'  => 'text-align: right; --gg-tabs-justify: flex-end; --gg-dash-card-justify: flex-end; --gg-dash-card-text-align: right;',
					],
				],
				'items'     => [
					[
						'key'      => 'tabs_alignment',
						'label'    => esc_html__( 'Tabs', 'gather-grove-booking' ),
						'selector' => '{{WRAPPER}}',
						'mode'     => 'var',
						'var'      => '--gg-tabs-justify',
					],
					[
						'key'      => 'client_name_alignment',
						'label'    => esc_html__( 'Client Name', 'gather-grove-booking' ),
						'selector' => '{{WRAPPER}} .gg-booking-dashboard__client-name',
						'mode'     => 'text',
					],
					[
						'key'      => 'section_heading_alignment',
						'label'    => esc_html__( 'Section Headings', 'gather-grove-booking' ),
						'selector' => '{{WRAPPER}} .gg-booking-dashboard__section-title',
						'mode'     => 'text',
					],
					[
						// Cards are flex rows (`justify-content: space-between`), so a
						// bare text-align only shifted the text. The compound dictionary
						// drives both the flex var and the card text-align var.
						'key'        => 'content_alignment_inner',
						'label'      => esc_html__( 'Card Content', 'gather-grove-booking' ),
						'selector'   => '{{WRAPPER}}',
						'mode'       => 'var',
						'dictionary' => [
							'left'   => '--gg-dash-card-justify: flex-start; --gg-dash-card-text-align: left;',
							'center' => '--gg-dash-card-justify: center; --gg-dash-card-text-align: center;',
							'right'  => '--gg-dash-card-justify: flex-end; --gg-dash-card-text-align: right;',
						],
					],
				],
			]
		);

		$this->end_controls_section();

		// --- Container -----------------------------------------------------------
		$this->start_controls_section(
			'section_style_container',
			[
				'label' => esc_html__( 'Container', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		$this->add_responsive_control(
			'dashboard_padding',
			[
				'label'      => esc_html__( 'Padding', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', 'em' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-dashboard' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);

		$this->add_control(
			'dashboard_background',
			[
				'label'     => esc_html__( 'Background', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-dashboard' => 'background-color: {{VALUE}};',
				],
			]
		);

		// NOTE: the per-section spacing control lives in the "Section Dividers"
		// section (control id `section_spacing`). A duplicate registration here
		// collided on that id and was silently dropped by Elementor, so it was
		// removed (Phase 3b Pass 1) — re-add a *uniquely-id'd* control if the
		// Container section ever needs its own spacing knob.

		$this->end_controls_section();

		// ── Tabs ─────────────────────────────────────────────────────────────

		$this->start_controls_section(
			'section_tabs_style',
			[
				'label'     => esc_html__( 'Tabs', 'gather-grove-booking' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => [
					'show_profile' => 'yes',
				],
			]
		);

		// All tab-bar styling via the shared Kit TabControls builder — the same
		// standard the Instructor Dashboard uses. Keys preserved (tabs_* / tab_*).
		$this->gg_register_tab_controls(
			[
				'tabs_selector'   => '{{WRAPPER}} .gg-booking-dashboard__tabs',
				'tab_selector'    => '{{WRAPPER}} .gg-booking-dashboard__tab',
				'active_selector' => '{{WRAPPER}} .gg-booking-dashboard__tab--active',
			]
		);

		$this->end_controls_section();

		// ── Section Dividers ─────────────────────────────────────────────────

		$this->start_controls_section(
			'section_dividers_style',
			[
				'label' => esc_html__( 'Section Dividers', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		$this->add_control(
			'divider_color',
			[
				'label'     => esc_html__( 'Divider Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'default'   => '',
				'selectors' => [
					'{{WRAPPER}} .gg-booking-dashboard__section-title' => 'border-bottom-color: {{VALUE}};',
				],
			]
		);

		$this->add_responsive_control(
			'divider_width',
			[
				'label'      => esc_html__( 'Divider Width', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => [ 'px' ],
				'range'      => [
					'px' => [
						'min' => 0,
						'max' => 4,
					],
				],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-dashboard__section-title' => 'border-bottom-width: {{SIZE}}{{UNIT}};',
				],
			]
		);

		$this->add_control(
			'divider_style',
			[
				'label'     => esc_html__( 'Divider Style', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::SELECT,
				'options'   => [
					'solid'  => esc_html__( 'Solid', 'gather-grove-booking' ),
					'dashed' => esc_html__( 'Dashed', 'gather-grove-booking' ),
					'dotted' => esc_html__( 'Dotted', 'gather-grove-booking' ),
					'none'   => esc_html__( 'None (hidden)', 'gather-grove-booking' ),
				],
				'default'   => 'solid',
				'selectors' => [
					'{{WRAPPER}} .gg-booking-dashboard__section-title' => 'border-bottom-style: {{VALUE}};',
				],
			]
		);

		$this->add_responsive_control(
			'section_spacing',
			[
				'label'      => esc_html__( 'Section Spacing', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => [ 'px' ],
				'range'      => [
					'px' => [
						'min' => 0,
						'max' => 80,
					],
				],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-dashboard__section + .gg-booking-dashboard__section' => 'margin-top: {{SIZE}}{{UNIT}};',
				],
			]
		);

		$this->add_responsive_control(
			'title_bottom_spacing',
			[
				'label'      => esc_html__( 'Title Bottom Spacing', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => [ 'px' ],
				'range'      => [
					'px' => [
						'min' => 0,
						'max' => 40,
					],
				],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-dashboard__section-title' => 'padding-bottom: {{SIZE}}{{UNIT}};',
				],
			]
		);

		$this->end_controls_section();

		// ── Typography ───────────────────────────────────────────────────────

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
				'selector' => '{{WRAPPER}} .gg-booking-dashboard__section-title',
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'typography_body',
				'label'    => esc_html__( 'Body Text', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-dashboard__booking-card',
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

		// --- Section Headers -----------------------------------------------------
		$this->start_controls_section(
			'section_style_headers',
			[
				'label' => esc_html__( 'Section Headers', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'header_typography',
				'selector' => '{{WRAPPER}} .gg-booking-dashboard__section-title',
			]
		);

		$this->add_control(
			'header_color',
			[
				'label'     => esc_html__( 'Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-dashboard__section-title' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Border::get_type(),
			[
				'name'     => 'header_border_bottom',
				'selector' => '{{WRAPPER}} .gg-booking-dashboard__section-title',
			]
		);

		$this->end_controls_section();

		// --- Booking Cards -------------------------------------------------------
		$this->start_controls_section(
			'section_style_cards',
			[
				'label' => esc_html__( 'Booking Cards', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		$this->add_responsive_control(
			'booking_card_padding',
			[
				'label'      => esc_html__( 'Padding', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', 'em' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-dashboard__booking-card' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);

		$this->add_responsive_control(
			'booking_card_border_radius',
			[
				'label'      => esc_html__( 'Border Radius', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', '%' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-dashboard__booking-card' => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Border::get_type(),
			[
				'name'     => 'booking_card_border',
				'selector' => '{{WRAPPER}} .gg-booking-dashboard__booking-card',
			]
		);

		$this->start_controls_tabs( 'booking_card_state_tabs' );

		$this->start_controls_tab(
			'booking_card_state_normal',
			[ 'label' => esc_html__( 'Normal', 'gather-grove-booking' ) ]
		);

		$this->add_control(
			'booking_card_background',
			[
				'label'     => esc_html__( 'Background', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-dashboard__booking-card' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Box_Shadow::get_type(),
			[
				'name'     => 'booking_card_box_shadow',
				'label'    => esc_html__( 'Box Shadow', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-dashboard__booking-card',
			]
		);

		$this->end_controls_tab();

		$this->start_controls_tab(
			'booking_card_state_hover',
			[ 'label' => esc_html__( 'Hover', 'gather-grove-booking' ) ]
		);

		$this->add_control(
			'booking_card_hover_background',
			[
				'label'     => esc_html__( 'Background', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-dashboard__booking-card:hover' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Box_Shadow::get_type(),
			[
				'name'     => 'booking_card_hover_box_shadow',
				'label'    => esc_html__( 'Box Shadow', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-dashboard__booking-card:hover',
			]
		);

		$this->add_responsive_control(
			'booking_card_hover_lift',
			[
				'label'      => esc_html__( 'Lift on Hover', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => [ 'px' ],
				'range'      => [ 'px' => [ 'min' => 0, 'max' => 20 ] ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-dashboard__booking-card:hover' => 'transform: translateY(-{{SIZE}}{{UNIT}});',
				],
			]
		);

		$this->add_responsive_control(
			'booking_card_hover_transition',
			[
				'label'      => esc_html__( 'Transition Duration', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => [ 'ms' ],
				'range'      => [ 'ms' => [ 'min' => 0, 'max' => 1000, 'step' => 25 ] ],
				'default'    => [ 'unit' => 'ms', 'size' => 200 ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-dashboard__booking-card' => 'transition: background-color {{SIZE}}{{UNIT}} ease, transform {{SIZE}}{{UNIT}} ease, box-shadow {{SIZE}}{{UNIT}} ease;',
				],
			]
		);

		$this->end_controls_tab();

		$this->end_controls_tabs();

		$this->end_controls_section();

		// --- Status Badges -------------------------------------------------------
		$this->start_controls_section(
			'section_style_status_badges',
			[
				'label' => esc_html__( 'Status Badges', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'badge_typography',
				'selector' => '{{WRAPPER}} .gg-badge',
			]
		);

		$this->add_responsive_control(
			'badge_border_radius',
			[
				'label'      => esc_html__( 'Border Radius', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', '%' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-badge' => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);

		$this->end_controls_section();

		// --- Buttons -------------------------------------------------------------
		// The dashboard renders two canonical button classes (rule 117 / Kit
		// `ButtonControls`): the primary CTAs (login, Save Profile, Save
		// preferences) and the secondary panel buttons (Log out, Upload Photo,
		// Leave Waitlist, Cancel enrollment). Before this section they had no
		// colour / hover controls at all — only the shared base styling.
		$this->start_controls_section(
			'section_style_buttons',
			[
				'label' => esc_html__( 'Buttons', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		$this->gg_register_button_controls(
			[
				'prefix'    => 'cta_button',
				'heading'   => esc_html__( 'Primary buttons', 'gather-grove-booking' ),
				'selector'  => '{{WRAPPER}} .gg-booking-btn--primary',
				'is_anchor' => true,
				'primary'   => true,
			]
		);

		$this->gg_register_button_controls(
			[
				'prefix'    => 'secondary_button',
				'heading'   => esc_html__( 'Secondary buttons', 'gather-grove-booking' ),
				'selector'  => '{{WRAPPER}} .gg-booking-btn--secondary',
				'is_anchor' => true,
				'primary'   => false,
			]
		);

		$this->end_controls_section();

		// --- Form Inputs ---------------------------------------------------------
		// The profile-edit + preferences forms render `.gg-booking-input` text
		// inputs + textareas. Before this they had no field-style controls at all
		// (only shared base styling) — a rule-117 coverage gap. Kit FieldControls.
		$this->start_controls_section(
			'section_style_inputs',
			[
				'label' => esc_html__( 'Form Inputs', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		$this->gg_register_field_controls(
			[
				'prefix'   => 'field',
				'selector' => '{{WRAPPER}} .gg-booking-input',
			]
		);

		$this->end_controls_section();

		// Style for the "Instructor Portal" switch-view link.
		$this->start_controls_section(
			'section_style_switch_link',
			[
				'label'     => esc_html__( 'Instructor Portal Link', 'gather-grove-booking' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => [ 'show_instructor_link' => 'yes' ],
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
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			$this->render_editor_placeholder();
			return;
		}

		$settings = $this->get_settings_for_display();

		if ( ! is_user_logged_in() ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
			echo wp_kses( $this->gg_widget_wrapper_open(
				$settings,
				array(
					'base'         => 'gg-booking-widget-inner',
					'marker'       => 'gg-booking--gg',
				)
			), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
			echo '<div class="gg-booking-dashboard gg-booking-dashboard--login">';
			echo '<p>' . esc_html( (string) ( $settings['login_message'] ?? '' ) ) . '</p>';

			$login_page = SettingsManager::get( 'general.login_page_url', '' );
			$login_url  = ! empty( $login_page )
				? add_query_arg( 'redirect_to', rawurlencode( (string) get_permalink() ), $login_page )
				: wp_login_url( (string) get_permalink() );

			echo '<a class="gg-booking-btn gg-booking-btn--primary" href="' . esc_url( $login_url ) . '">'
				. esc_html__( 'Log in or create an account →', 'gather-grove-booking' )
				. '</a>';

			echo '</div>';
			echo '</div>';
			return;
		}

		$user_id      = get_current_user_id();
		$gg_client_id = ClientService::get_or_create( $user_id );
		$show_name    = ( $settings['show_client_name'] ?? 'yes' ) === 'yes';
		$greeting  = sanitize_text_field( $settings['greeting_text'] ?? 'Hi,' );

		$show_profile        = ( $settings['show_profile'] ?? 'yes' ) === 'yes';
		$show_notif_prefs    = ( $settings['show_notification_prefs'] ?? 'yes' ) === 'yes';

		// Waivers are their own tab (a distinct account/compliance concern, not a
		// booking). The tab only appears when enabled AND the studio actually has
		// an active waiver — fetched once here and reused by the panel renderer.
		// ...AND at least one of them actually concerns this household. Since the
		// panel became relevance-scoped, "the studio has a waiver" no longer
		// implies "this family has a row to show" — a studio whose only waiver
		// is bound to a class nobody here booked would otherwise get a tab that
		// opens onto nothing, the same clutter the Documents fold avoids by
		// rendering nothing at all when there is nothing to render.
		$active_waivers   = ( ( $settings['show_waivers'] ?? 'yes' ) === 'yes' && $gg_client_id > 0 )
			? $this->get_active_waivers()
			: [];
		$show_waivers_tab = ! empty( $active_waivers ) && $this->household_has_relevant_waiver( $gg_client_id );

		/**
		 * Documents earns its own tab once a household has enough of them.
		 *
		 * 🔑 **Promotion by volume, not a setting.** Rob, looking at a studio
		 * with a real filing cabinet: *"the Documents section is pretty hidden
		 * at the bottom of their Profile tab."* True there — and false for the
		 * studio that has filed two waivers ever, who would get a near-empty
		 * tab. A site-level toggle cannot tell those apart, because the volume
		 * that matters is **per household**, not per site: one family may have
		 * twelve documents on a site where most have none.
		 *
		 * So the software observes instead of asking. That is not a new rule —
		 * the rooms filter and the room search appear only past eight rooms,
		 * for the same reason.
		 *
		 * ⚠ **Three, not eight.** Rooms are about *scanning a list*, where the
		 * threshold is when a menu gets unwieldy. Documents are *retrieval* —
		 * a member comes to the portal specifically to find one — so the cost
		 * of burying is higher and the bar is lower. Rob's number, and the
		 * better one. It is also flap-safe: studios file documents and
		 * essentially never delete them, so a household crosses this once and
		 * stays across. A tab that appeared and vanished between visits would
		 * be worse than either state.
		 *
		 * @param int $threshold How many documents promote Documents to its own
		 *                       tab. 1 promotes as soon as anything is filed;
		 *                       PHP_INT_MAX pins it to the fold forever.
		 * @param int $client_id The household's payer.
		 */
		$documents_threshold = (int) apply_filters( 'gather_grove/booking/documents_tab_threshold', 3, $gg_client_id );
		$document_count      = $this->household_document_count( $gg_client_id );

		// `max( 1, … )` so a filter returning 0 cannot promote an EMPTY tab:
		// the panel renders nothing when there are no documents, and a tab
		// fronting nothing is the one outcome worse than a buried fold.
		$show_documents_tab = $document_count >= max( 1, $documents_threshold );

		
		// roster + add/remove/rename + each member's upcoming bookings. Shows for a
		// logged-in client of a studio with the feature unlocked (even with an
		// empty roster — the panel offers to add the first member), unless the
		// studio hides it via the toggle. A managed member sees a "managed by"
		// banner instead of a roster (households are one level deep).
		$show_household_tab = ( ( $settings['show_household'] ?? 'yes' ) === 'yes' )
			&& $gg_client_id > 0
			&& ClientService::household_enabled();

		// Gift Card redeem tab (Gift Cards arc — Phase 2). Ungated (a downgraded
		// studio's outstanding cards must still redeem — Own-Your-Data), but only
		// shown once the studio has actually issued a card, so a studio that never
		// sold one doesn't surface an orphan field (mirrors the waivers gate).
		// 1.182.0: also shown to anyone holding credit, so the balance and the
		// redeem box are reachable before a studio has sold its first card
		// (a card imported from a previous system, a refund to credit).
		$viewer_credit      = $gg_client_id > 0 ? BalanceService::get_balance( $gg_client_id ) : 0.0;
		$show_gift_card_tab = ( ( $settings['show_gift_card_redeem'] ?? 'yes' ) === 'yes' )
			&& $gg_client_id > 0
			&& ( $viewer_credit > 0 || \GatherGrove\Booking\Models\GiftCard::any_exist() );

		// Tabs appear whenever there's a second panel to switch to. The
		// "My Bookings" panel always renders (greeting + the always-on
		// waitlist / enrollments sections, plus any enabled upcoming / past /
		// packages / memberships), so as soon as Profile, Notifications, or
		// Waivers is available we need the tab bar to reach it — those panels
		// render `--hidden` and are only revealed by a tab click.
		// Sibling-registered portal tabs (ADR 0005) — e.g. Courses' "My Courses"
		// Library. A pure hook seam: Booking renders whatever a sibling appends,
		// resolving nothing member-specific (the callback owns its own identity).
		$external_tabs       = $this->get_external_tabs();
		$has_tabs            = $show_profile || $show_notif_prefs || $show_waivers_tab || $show_documents_tab || $show_household_tab || $show_gift_card_tab || ! empty( $external_tabs );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
		echo wp_kses( $this->gg_widget_wrapper_open(
			$settings,
			array(
				'base'         => 'gg-booking-widget-inner',
				'marker'       => 'gg-booking--gg',
			)
		), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
		echo '<div class="gg-booking-dashboard">';

		$this->render_instructor_switch_link( $settings, $user_id );

		if ( $has_tabs ) {
			// Build a unified, order-sorted tab list (native + sibling) so a
			// registered tab (e.g. Library at order 30) slots in by its `order`
			// rather than always trailing. Native orders leave gaps for siblings.
			$tab_defs = [ [ 'id' => 'bookings', 'label' => self::tab_label( $settings, 'bookings' ), 'order' => 0 ] ];
			if ( $show_profile ) {
				$tab_defs[] = [ 'id' => 'profile', 'label' => self::tab_label( $settings, 'profile' ), 'order' => 10 ];
			}
			// Notifications and Household are NOT tabs any more — both are
			// "settings about me", which My Profile already is, so they fold
			// in there instead. Note "Notifications" was always a misnomer for
			// the PREFERENCES screen; the actual notifications live in Inbox,
			// and the fold is now labelled "Notification preferences".
			if ( $show_waivers_tab ) {
				$tab_defs[] = [ 'id' => 'waivers', 'label' => self::tab_label( $settings, 'waivers' ), 'order' => 25 ];
			}
			if ( ! $show_profile && $show_notif_prefs ) {
				$tab_defs[] = [ 'id' => 'notifications', 'label' => self::tab_label( $settings, 'notifications' ), 'order' => 20 ];
			}
			if ( ! $show_profile && $show_household_tab ) {
				$tab_defs[] = [ 'id' => 'household', 'label' => self::tab_label( $settings, 'household' ), 'order' => 15 ];
			}
			if ( $show_documents_tab ) {
				// 27 — directly after Waivers (25). Both are paperwork the
				// studio holds about you, and they are looked for together.
				$tab_defs[] = [ 'id' => 'documents', 'label' => self::tab_label( $settings, 'documents' ), 'order' => 27 ];
			}
			if ( $show_gift_card_tab ) {
				$tab_defs[] = [ 'id' => 'gift-card', 'label' => self::tab_label( $settings, 'gift_card' ), 'order' => 22 ];
			}
			foreach ( $external_tabs as $t ) {
				$tab_defs[] = [ 'id' => $t['id'], 'label' => self::tab_label( $settings, $t['id'], $t['label'] ), 'order' => $t['order'] ];
			}
			usort( $tab_defs, static fn( array $a, array $b ): int => $a['order'] <=> $b['order'] );

			echo '<div class="gg-booking-dashboard__tabs">';
			foreach ( $tab_defs as $t ) {
				// Bookings is the always-visible panel, so its button is active
				// regardless of sort position.
				$cls = 'gg-booking-dashboard__tab' . ( 'bookings' === $t['id'] ? ' gg-booking-dashboard__tab--active' : '' );
				echo '<button type="button" class="' . esc_attr( $cls ) . '" data-tab="' . esc_attr( $t['id'] ) . '">'
					. esc_html( $t['label'] )
					. '</button>';
			}
			echo '</div>';
		}

		echo '<div class="gg-booking-dashboard__panel" id="gg-booking-panel-bookings">';

		if ( $show_name && is_user_logged_in() ) {
			$user = wp_get_current_user();
			echo '<div class="gg-booking-dashboard__greeting">';
			echo '<h2 class="gg-booking-dashboard__client-name">' . esc_html( $greeting . ' ' . $user->display_name ) . '</h2>';
			// Studio credit (1.182.0, spec D11): credit nobody can see is
			// credit nobody spends. Shown whenever there is some.
			if ( $viewer_credit > 0 ) {
				echo '<p class="gg-booking-dashboard__credit">'
					. '<span class="gg-booking-dashboard__credit-amount">'
					. esc_html(
						sprintf(
							/* translators: %s: the client's studio credit balance */
							__( 'Studio credit: %s', 'gather-grove-booking' ),
							CurrencyHelper::format( $viewer_credit )
						)
					)
					. '</span> '
					. '<span class="gg-booking-dashboard__credit-hint">'
					. esc_html__( 'It applies automatically at checkout — classes, packs, memberships and courses.', 'gather-grove-booking' )
					. '</span></p>';
			}
			echo '</div>';
		}

		if ( 'yes' === ( $settings['show_upcoming'] ?? '' ) ) {
			$this->render_upcoming_section( $gg_client_id, (int) ( $settings['upcoming_limit'] ?? 5 ), (string) ( $settings['empty_upcoming_text'] ?? '' ) );
		}

		if ( 'yes' === ( $settings['show_past'] ?? '' ) ) {
			$this->render_past_section( $gg_client_id, (int) ( $settings['past_limit'] ?? 10 ), (string) ( $settings['empty_past_text'] ?? '' ) );
		}

		if ( 'yes' === ( $settings['show_packages'] ?? '' ) ) {
			$this->render_packages_section( $gg_client_id );
			// Payment plans ride the packages toggle (a plan IS a package,
			// paid in installments). Silent when the client has none.
			$this->render_payment_plans_section( $gg_client_id );
		}

		// Enrollments render when enabled (default) AND the client has any —
		// the section is silent when there are none.
		if ( 'yes' === ( $settings['show_enrollments'] ?? 'yes' ) ) {
			$this->render_enrollments_section( $gg_client_id );
		}

		if ( 'yes' === ( $settings['show_memberships'] ?? '' ) ) {
			$this->render_memberships_section( $gg_client_id );
		}

		if ( 'yes' === ( $settings['show_waitlist'] ?? 'yes' ) ) {
			$this->render_waitlist_section( $gg_client_id );
		}

		echo '</div>';

		if ( $show_profile ) {
			$this->render_profile_panel( $user_id, $gg_client_id, $show_household_tab, $show_notif_prefs, ! $show_documents_tab );
		} else {
			// No Profile panel to fold into. Rather than strand the two
			// surfaces, fall back to rendering them as their own tabs — which
			// is what a studio that switched Profile off was already getting.
			if ( $show_notif_prefs ) {
				$this->render_notifications_panel( $user_id );
			}
			if ( $show_household_tab ) {
				$this->render_household_panel( $gg_client_id );
			}
		}

		if ( $show_waivers_tab ) {
			$this->render_waivers_panel( $gg_client_id, $active_waivers );
		}

		if ( $show_documents_tab ) {
			$this->render_documents_panel( $gg_client_id, false );
		}

		if ( $show_gift_card_tab ) {
			$this->render_gift_card_redeem_panel( $gg_client_id );
		}

		// Sibling-registered panels (ADR 0005). Rendered hidden (Bookings is the
		// active panel); the tab JS reveals by id. The callback returns trusted,
		// pre-escaped HTML — echoed without re-escaping, the same trust boundary
		// as any widget rendering its own markup.
		foreach ( $external_tabs as $t ) {
			echo '<div class="gg-booking-dashboard__panel gg-booking-dashboard__panel--hidden" id="gg-booking-panel-' . esc_attr( $t['id'] ) . '">';
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- sibling-owned, pre-escaped panel body (ADR 0005).
			echo wp_kses( (string) call_user_func( $t['render'] ), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
			echo '</div>';
		}

		$this->render_logout_button( $settings );

		echo '</div>';
		echo '</div>';
	}

	/**
	 * Render the logout button when enabled. Uses `wp_logout_url()` so
	 * WordPress handles the logout nonce automatically.
	 *
	 * @param array<string, mixed> $settings Widget settings.
	 */
	/**
	 * Renders the "Instructor Portal" switch-view link — only for members who
	 * are also linked to a ggrove_instructor profile. Hidden for regular members and
	 * when no Instructor Dashboard page is configured. In editor mode it always
	 * shows a sample (href="#") so studios can style it.
	 *
	 * @param int $user_id Current WP user ID (0/ignored in editor mode).
	 */
	private function render_instructor_switch_link( array $settings, int $user_id, bool $editor = false ): void {
		if ( 'yes' !== ( $settings['show_instructor_link'] ?? 'yes' ) ) {
			return;
		}

		if ( $editor ) {
			$url = '#';
		} else {
			$url = (string) SettingsManager::get( 'general.instructor_dashboard_page_url', '' );
			if ( '' === $url ) {
				return;
			}
			// Gate: only show to members who are also a linked instructor.
			$instructor = get_posts( [
				'post_type'   => 'ggrove_instructor',
				'post_status' => 'publish',
				'meta_key'    => 'gg_instructor_user_id',
				'meta_value'  => $user_id,
				'numberposts' => 1,
				'fields'      => 'ids',
			] );
			if ( empty( $instructor ) ) {
				return;
			}
		}

		$text = (string) ( $settings['instructor_link_text'] ?? '' );
		if ( '' === $text ) {
			$text = __( 'Instructor Portal', 'gather-grove-booking' );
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

		echo '<div class="gg-booking-dashboard__logout">';
		echo '<a class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm" href="' . esc_url( $logout_url ) . '">'
			. esc_html( $label )
			. '</a>';
		echo '</div>';
	}

	/**
	 * Built-in dashboard tab labels, keyed by the `tab_label_{key}` control.
	 * "My Bookings" etc. stay generic nouns (a booking is a booking whatever
	 * a studio calls its classes), so they are editable per widget rather
	 * than derived from the Custom Labels.
	 *
	 * @return array<string, string>
	 */
	public static function tab_label_defaults(): array {
		return [
			'bookings'      => __( 'My Bookings', 'gather-grove-booking' ),
			'profile'       => __( 'My Profile', 'gather-grove-booking' ),
			'household'     => __( 'Household', 'gather-grove-booking' ),
			'notifications' => __( 'Notification preferences', 'gather-grove-booking' ),
			'gift_card'     => __( 'Gift Card', 'gather-grove-booking' ),
			'waivers'       => __( 'Waivers', 'gather-grove-booking' ),
			'documents'     => __( 'Documents', 'gather-grove-booking' ),
		];
	}

	/**
	 * Per-widget rename controls for sibling-registered tabs, keyed by the
	 * tab id the sibling registers (`gather_grove/booking/client_dashboard_tabs`
	 * / `gather_grove/portal/tabs`). Courses' Library tab is `library`.
	 *
	 * @return array<string, string> id => control label
	 */
	public static function external_tab_label_controls(): array {
		return [
			'library' => __( 'Courses tab (Learning)', 'gather-grove-booking' ),
		];
	}

	/**
	 * The label for one dashboard tab: the widget's `tab_label_{key}` setting
	 * when the studio typed one, else $fallback (a sibling tab's own label),
	 * else the built-in default.
	 *
	 * @param array<string, mixed> $settings Widget settings.
	 */
	public static function tab_label( array $settings, string $key, string $fallback = '' ): string {
		$custom = trim( (string) ( $settings[ 'tab_label_' . $key ] ?? '' ) );
		if ( '' !== $custom ) {
			return $custom;
		}
		if ( '' !== $fallback ) {
			return $fallback;
		}
		return self::tab_label_defaults()[ $key ] ?? '';
	}

	/**
	 * Collect sibling-registered portal tabs (ADR 0005 / courses-spec §6.1.1).
	 *
	 * Any plugin (Courses' Library, Communities, Pulse, …) appends a tab by
	 * filtering `gather_grove/booking/client_dashboard_tabs`. Each entry is the
	 * frozen shape `[ id, label, order, render ]`. Booking validates defensively,
	 * sorts by `order`, and renders — passing nothing member-specific in, since
	 * the `render` callback resolves its own identity (ADR 0004 MemberContext).
	 *
	 * @return array<int, array{id:string,label:string,order:int,render:callable}>
	 */
	private function get_external_tabs(): array {
		$raw = apply_filters( 'gather_grove/booking/client_dashboard_tabs', [] );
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
				|| in_array( $id, [ 'bookings', 'profile', 'notifications', 'waivers', 'documents' ], true ) ) {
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
	 * Renders the profile tab panel.
	 */
	private function render_profile_panel( int $user_id, int $client_id = 0, bool $with_household = false, bool $with_notifications = false, bool $with_documents = true ): void {
		global $wpdb;

		$client = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE user_id = %d",
				DbTables::clients(),
				$user_id
			)
		);

		$user      = wp_get_current_user();
		$photo_url = '';
		if ( $client && ! empty( $client->photo_id ) ) {
			$photo_url = wp_get_attachment_image_url( (int) $client->photo_id, 'thumbnail' ) ?: '';
		}

		$this->panel_open( 'gg-booking-panel-profile', false, '' );
		echo '<div class="gg-booking-profile-form">';

		// Photo.
		echo '<div class="gg-booking-profile-photo">';
		echo '<div class="gg-booking-profile-photo__preview" id="gg-booking-profile-photo-preview">';
		if ( $photo_url ) {
			echo '<img src="' . esc_url( $photo_url ) . '" alt="">';
		} else {
			echo '<div class="gg-booking-profile-photo__placeholder"><span class="eicon-person"></span></div>';
		}
		echo '</div>';
		echo '<div class="gg-booking-profile-photo__actions">';
		echo '<label class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm" for="gg-booking-photo-input">'
			. esc_html__( 'Upload Photo', 'gather-grove-booking' )
			. '</label>';
		echo '<input type="file" id="gg-booking-photo-input" accept="image/jpeg,image/png,image/webp" style="display:none;">';
		echo '<p class="gg-booking-profile-photo__hint">'
			. esc_html__( 'JPG, PNG or WebP. Max 5MB.', 'gather-grove-booking' )
			. '</p>';
		echo '</div>';
		echo '</div>';

		// Personal info.
		echo '<div class="gg-booking-profile-section">';
		echo '<h4>' . esc_html__( 'Personal Information', 'gather-grove-booking' ) . '</h4>';

		$fields = [
			[
				'id'    => 'gg-booking-profile-first-name',
				'name'  => 'first_name',
				'label' => __( 'First Name', 'gather-grove-booking' ),
				'type'  => 'text',
				'value' => $user->first_name,
			],
			[
				'id'    => 'gg-booking-profile-last-name',
				'name'  => 'last_name',
				'label' => __( 'Last Name', 'gather-grove-booking' ),
				'type'  => 'text',
				'value' => $user->last_name,
			],
			[
				'id'       => 'gg-booking-profile-email',
				'name'     => 'email',
				'label'    => __( 'Email', 'gather-grove-booking' ),
				'type'     => 'email',
				'value'    => $user->user_email,
				'required' => true,
				'readonly' => true,
				'hint'     => sprintf( /* translators: %s: the studio with its determiner (e.g. "your studio"), or its name alone when the studio is a name (e.g. "Alana") */ __( 'Contact %s to change your email address.', 'gather-grove-booking' ), \GatherGrove\Booking\Utilities\LabelHelper::studio_ref( 'your' ) ),
			],
			[
				'id'    => 'gg-booking-profile-phone',
				'name'  => 'phone',
				'label' => __( 'Phone', 'gather-grove-booking' ),
				'type'  => 'tel',
				'value' => $client->phone ?? '',
			],
		];

		// Birthday: a full date, or — when the studio greets by birthday
		// month (1.178.0, docs/birthday-month-spec.md) — just the month,
		// rendered as a select after the loop.
		$birthday_by_month = BirthdayMonth::is_month_mode();
		if ( ! $birthday_by_month ) {
			$fields[] = [
				'id'    => 'gg-booking-profile-birthday',
				'name'  => 'birthday',
				'label' => __( 'Birthday', 'gather-grove-booking' ),
				'type'  => 'date',
				'value' => $client->birthday ?? '',
			];
		}

		foreach ( $fields as $field ) {
			echo '<div class="gg-booking-form-row">';
			echo '<label for="' . esc_attr( $field['id'] ) . '">' . esc_html( $field['label'] );
			if ( ! empty( $field['required'] ) ) {
				echo ' <span style="color:var(--gg-color-error)">*</span>';
			}
			echo '</label>';
			echo '<input type="' . esc_attr( $field['type'] ) . '"'
				. ' id="' . esc_attr( $field['id'] ) . '"'
				. ' name="' . esc_attr( $field['name'] ) . '"'
				. ' class="gg-booking-input"'
				. ' value="' . esc_attr( (string) $field['value'] ) . '"'
				. ( ! empty( $field['readonly'] ) ? ' readonly style="opacity:0.6;background:var(--gg-surface);"' : '' ) . '>';
			if ( ! empty( $field['hint'] ) ) {
				echo '<p class="gg-booking-field-hint">' . esc_html( $field['hint'] ) . '</p>';
			}
			echo '</div>';
		}

		if ( $birthday_by_month ) {
			$this->render_profile_birth_month( $client );
		}

		// Bio.
		echo '<div class="gg-booking-form-row">';
		echo '<label for="gg-booking-profile-bio">' . esc_html__( 'About Me', 'gather-grove-booking' ) . '</label>';
		echo '<textarea id="gg-booking-profile-bio" name="bio" class="gg-booking-input" rows="3">'
			. esc_textarea( (string) ( $client->bio ?? '' ) )
			. '</textarea>';
		echo '</div>';
		echo '</div>';

		// Emergency contact.
		echo '<div class="gg-booking-profile-section">';
		echo '<h4>' . esc_html__( 'Emergency Contact', 'gather-grove-booking' ) . '</h4>';
		$emergency_fields = [
			[
				'id'    => 'gg-booking-profile-emergency-name',
				'name'  => 'emergency_contact_name',
				'label' => __( 'Contact Name', 'gather-grove-booking' ),
				'type'  => 'text',
				'value' => $client->emergency_contact_name ?? '',
			],
			[
				'id'    => 'gg-booking-profile-emergency-phone',
				'name'  => 'emergency_contact_phone',
				'label' => __( 'Contact Phone', 'gather-grove-booking' ),
				'type'  => 'tel',
				'value' => $client->emergency_contact_phone ?? '',
			],
		];
		foreach ( $emergency_fields as $field ) {
			echo '<div class="gg-booking-form-row">';
			echo '<label for="' . esc_attr( $field['id'] ) . '">' . esc_html( $field['label'] ) . '</label>';
			echo '<input type="' . esc_attr( $field['type'] ) . '"'
				. ' id="' . esc_attr( $field['id'] ) . '"'
				. ' name="' . esc_attr( $field['name'] ) . '"'
				. ' class="gg-booking-input"'
				. ' value="' . esc_attr( (string) $field['value'] ) . '">';
			echo '</div>';
		}
		echo '</div>';

		// Save button.
		echo '<div class="gg-booking-profile-actions">';
		echo '<button type="button" id="gg-booking-save-profile" class="gg-booking-btn gg-booking-btn--primary">'
			. esc_html__( 'Save Profile', 'gather-grove-booking' )
			. '</button>';
		echo '<span id="gg-booking-profile-feedback" style="margin-left:12px;font-size:14px;display:none;"></span>';
		echo '</div>';

		echo '</div>'; // gg-booking-profile-form

		// Household and notification preferences used to be tabs of their own.
		// They are both answers to "settings about me", which is what this panel
		// already is — so they fold in here rather than costing two more tabs in
		// a bar that had eleven across three plugins.
		if ( $with_household ) {
			$this->render_household_panel( $client_id, true );
		}

		if ( $with_notifications ) {
			$this->render_notifications_panel( $user_id, true );
		}

		// Documents the studio has filed to this household. Folds in here for
		// the same reason as the two above — it answers "about me" — and stays
		// silent entirely when there is nothing filed.
		//
		// ⚠ Unless it has been promoted to its own tab, in which case it must
		// NOT also fold in here. Two copies of one list is worse than either
		// placement: the member cannot tell whether they are the same thing,
		// and the tab looks like a duplicate rather than a destination.
		if ( $with_documents ) {
			$this->render_documents_panel( $client_id, true );
		}

		echo '</div>'; // gg-booking-panel-profile
	}

	/**
	 * Opens a dashboard surface either as a tab panel or as a closed fold.
	 *
	 * Consolidating tabs means the same markup has to work in two places, and
	 * the panels below are long enough that duplicating them would guarantee
	 * drift. `<details>` is deliberate over JS: it works before scripts load
	 * and is keyboard- and screen-reader-native.
	 *
	 * The element keeps its `gg-booking-panel-*` id in both modes so anything
	 * addressing it by id — the dashboard JS, a deep link — still finds it.
	 */
	/**
	 * Renders the member-facing Documents fold.
	 *
	 * Documents were an admin-only surface until 1.88.0 — a studio could file
	 * something to a member's record, and the member had no way to see it.
	 * That made the whole feature half a loop: useful for staff record-keeping,
	 * useless for anything the member is actually meant to read.
	 *
	 * Scoped to the HOUSEHOLD, not the viewer. On a family site the document
	 * hangs off the dependent (a client row with `user_id` NULL by design)
	 * while the guardian is the one signed in, so a viewer-only scope would
	 * show the payer an empty list of their own children's paperwork — the
	 * blind spot rules 1.75.2 / 1.77.0 / 1.79.0 / 1.83.0 each fixed one
	 * surface at a time. Rows belonging to someone else in the household are
	 * NAMED via the shared member badge.
	 *
	 * Renders NOTHING when the household has no documents: most studios never
	 * upload one, and an always-present empty fold would be clutter on every
	 * member's profile on every site.
	 */
	private function render_documents_panel( int $client_id, bool $as_fold ): void {
		global $wpdb;

		$scope = $this->household_scope( $client_id );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT d.id, d.label, d.original_name, d.file_size, d.uploaded_at,
					mc.name AS member_name, mc.id AS member_client_id
				FROM %i d
				INNER JOIN %i mc ON mc.id = d.client_id
				WHERE FIND_IN_SET( d.client_id, %s )
				ORDER BY d.uploaded_at DESC
				LIMIT %d',
				DbTables::client_documents(),
				DbTables::clients(),
				$scope,
				$this->household_row_ceiling( $client_id )
			)
		);

		if ( empty( $rows ) ) {
			return;
		}

		$date_format = (string) get_option( 'date_format', 'F j, Y' );
		$site_tz     = DateTimeHelper::get_site_timezone();

		$this->panel_open( 'gg-booking-panel-documents', $as_fold, __( 'Documents', 'gather-grove-booking' ) );
		echo '<ul class="gg-booking-dashboard__docs">';

		foreach ( $rows as $row ) {
			$doc_id = (int) $row->id;
			$title  = (string) $row->label;
			if ( '' === trim( $title ) ) {
				$title = (string) $row->original_name;
			}

			$url = wp_nonce_url(
				add_query_arg( 'gg_download_doc', $doc_id, home_url( '/' ) ),
				'gather_grove_download_doc_' . $doc_id,
				'nonce'
			);

			$meta = size_format( (int) $row->file_size );
			try {
				$local = DateTimeHelper::to_local( DateTimeHelper::from_db( (string) $row->uploaded_at ), $site_tz );
				$meta .= ' · ' . $local->format( $date_format );
			} catch ( \Throwable $e ) {
				// A document with an unreadable timestamp still downloads fine;
				// drop the date rather than the row.
				$meta = (string) $meta;
			}

			echo '<li class="gg-booking-dashboard__doc">';
			echo '<a class="gg-booking-dashboard__doc-link" href="' . esc_url( $url ) . '">'
				. esc_html( $title )
				. '</a>';
			$this->render_member_badge( $row, $client_id );
			echo '<span class="gg-booking-dashboard__doc-meta">' . esc_html( (string) $meta ) . '</span>';
			echo '</li>';
		}

		echo '</ul>';
		$this->panel_close( $as_fold );
	}

	private function panel_open( string $id, bool $as_fold, string $fold_label, string $extra_class = '' ): void {
		if ( $as_fold ) {
			echo '<details class="gg-booking-dashboard__fold ' . esc_attr( $extra_class ) . '" id="' . esc_attr( $id ) . '">';
			echo '<summary class="gg-booking-dashboard__fold-summary">' . esc_html( $fold_label ) . '</summary>';
			echo '<div class="gg-booking-dashboard__fold-body">';
			return;
		}

		echo '<div class="gg-booking-dashboard__panel gg-booking-dashboard__panel--hidden ' . esc_attr( $extra_class ) . '" id="' . esc_attr( $id ) . '">';
	}

	private function panel_close( bool $as_fold ): void {
		echo $as_fold ? '</div></details>' : '</div>';
	}

	/**
	 * Renders the Notifications preferences panel. The default view shows the
	 * master marketing opt-in plus three client-pref group toggles defined by
	 * AutomationType::client_pref_groups(); a collapsible "Manage individual
	 * preferences" disclosure reveals the underlying per-type checkboxes for
	 * power users. Group state is a derived UI concept (all-on / all-off /
	 * indeterminate) — storage stays per-type in gg_clients.notification_prefs.
	 * Operational, force_send, instructor- and admin-audience types are
	 * excluded (they always send to the appropriate recipient).
	 *
	 * The form posts as JSON via the dashboard JS — no separate AJAX nonce
	 * is required because the REST endpoint validates the standard X-WP-Nonce
	 * header (rule 13).
	 */
	private function render_notifications_panel( int $user_id, bool $as_fold = false ): void {
		global $wpdb;

		$client_row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT marketing_opt_in, notification_prefs
				 FROM %i
				 WHERE user_id = %d",
				DbTables::clients(),
				$user_id
			)
		);

		$prefs = [];
		if ( $client_row && ! empty( $client_row->notification_prefs ) ) {
			$decoded = json_decode( (string) $client_row->notification_prefs, true );
			if ( is_array( $decoded ) ) {
				foreach ( $decoded as $k => $v ) {
					$prefs[ (string) $k ] = (bool) $v;
				}
			}
		}

		$marketing_opt_in = $client_row ? (int) ( $client_row->marketing_opt_in ?? 0 ) === 1 : true;

		$groups = \GatherGrove\Booking\Automations\AutomationType::client_pref_groups();

		// Build a group → [type => meta] map in registry order. A type with a
		// non-null client_pref_group that doesn't match a known group is dropped
		// silently — keeps the registry editable without orphaning the UI.
		$grouped = [];
		foreach ( $groups as $group_key => $_g ) {
			$grouped[ $group_key ] = [];
		}
		foreach ( \GatherGrove\Booking\Automations\AutomationType::all() as $type => $meta ) {
			$group_key = $meta['client_pref_group'] ?? null;
			if ( null === $group_key || ! isset( $grouped[ $group_key ] ) ) {
				continue;
			}
			$grouped[ $group_key ][ $type ] = $meta;
		}

		// Compute initial group states server-side so the markup boots without a
		// flash of "wrong" indeterminate state on slow devices.
		$group_states = [];
		foreach ( $grouped as $group_key => $members ) {
			$on_count  = 0;
			$total     = 0;
			foreach ( $members as $type => $_m ) {
				++$total;
				$is_on = array_key_exists( $type, $prefs ) ? (bool) $prefs[ $type ] : true;
				if ( $is_on ) {
					++$on_count;
				}
			}
			if ( 0 === $total || $on_count === $total ) {
				$group_states[ $group_key ] = 'on';
			} elseif ( 0 === $on_count ) {
				$group_states[ $group_key ] = 'off';
			} else {
				$group_states[ $group_key ] = 'mixed';
			}
		}

		$this->panel_open( 'gg-booking-panel-notifications', $as_fold, __( 'Notification preferences', 'gather-grove-booking' ) );
		echo '<div class="gg-booking-notifications-form" data-rest-nonce="' . esc_attr( Nonce::for_output() ) . '">';

		echo '<h3 style="margin-top:0;">' . esc_html__( 'Notification preferences', 'gather-grove-booking' ) . '</h3>';
		echo '<p class="gg-booking-notifications-intro" style="margin:0 0 18px;color:var(--gg-color-text-muted);">'
			. esc_html__( "Choose which automated emails you'd like to receive. Booking confirmations, payment receipts, and class-change notices always send — those are not listed here.", 'gather-grove-booking' )
			. '</p>';

		// Master marketing opt-in toggle.
		echo '<div class="gg-booking-form-row gg-booking-notif-master" style="padding:12px 14px;background:var(--gg-surface, var(--gg-color-background));border-radius:6px;margin-bottom:18px;">';
		echo '<label style="display:flex;align-items:center;gap:10px;cursor:pointer;">';
		echo '<input type="checkbox" id="gg-booking-notif-marketing-optin"' . checked( $marketing_opt_in, true, false ) . '>';
		echo '<span><strong>' . esc_html__( 'Receive marketing emails', 'gather-grove-booking' ) . '</strong></span>';
		echo '</label>';
		echo '<p style="margin:6px 0 0 26px;font-size:13px;color:var(--gg-color-text-muted);">'
			. esc_html__( 'Master switch. When off, every email below is suppressed — even when individually checked.', 'gather-grove-booking' )
			. '</p>';
		echo '</div>';

		// Group rows — collapsed view (default).
		echo '<div class="gg-booking-notif-groups" style="display:flex;flex-direction:column;gap:10px;">';
		foreach ( $groups as $group_key => $group_meta ) {
			$state   = $group_states[ $group_key ] ?? 'on';
			$checked = 'off' !== $state;
			?>
			<label class="gg-booking-notif-group-row" data-group="<?php echo esc_attr( $group_key ); ?>" style="display:flex;align-items:flex-start;gap:10px;padding:12px 14px;border:1px solid var(--gg-color-border);border-radius:6px;cursor:pointer;">
				<input type="checkbox"
					class="gg-booking-notif-group-toggle"
					data-group="<?php echo esc_attr( $group_key ); ?>"
					data-initial-state="<?php echo esc_attr( $state ); ?>"
					<?php checked( $checked ); ?>>
				<span style="flex:1;">
					<span style="display:block;font-weight:600;color:var(--gg-color-text);"><?php echo esc_html( (string) $group_meta['label'] ); ?></span>
					<span style="display:block;font-size:13px;color:var(--gg-color-text-muted);margin-top:2px;"><?php echo esc_html( (string) $group_meta['description'] ); ?></span>
				</span>
			</label>
			<?php
		}
		echo '</div>';

		// Power-user disclosure — per-type checkboxes grouped under their headings.
		echo '<details class="gg-booking-notif-details" style="margin-top:18px;">';
		echo '<summary style="cursor:pointer;font-size:14px;color:var(--gg-color-text-muted);padding:6px 0;">'
			. esc_html__( 'Manage individual preferences', 'gather-grove-booking' )
			. '</summary>';
		echo '<div class="gg-booking-notif-list" style="display:flex;flex-direction:column;gap:14px;margin-top:12px;">';
		foreach ( $grouped as $group_key => $members ) {
			if ( empty( $members ) ) {
				continue;
			}
			$group_meta = $groups[ $group_key ];
			echo '<div class="gg-booking-notif-subgroup" data-group="' . esc_attr( $group_key ) . '">';
			echo '<h4 style="margin:6px 0 8px;font-size:14px;color:var(--gg-color-text);">' . esc_html( (string) $group_meta['label'] ) . '</h4>';
			echo '<div style="display:flex;flex-direction:column;gap:8px;">';
			foreach ( $members as $type => $meta ) {
				$is_enabled = array_key_exists( $type, $prefs ) ? $prefs[ $type ] : true;
				?>
				<label class="gg-booking-notif-row" style="display:flex;align-items:flex-start;gap:10px;padding:10px 14px;border:1px solid var(--gg-color-border);border-radius:6px;cursor:pointer;">
					<input type="checkbox"
						class="gg-booking-notif-toggle"
						data-type="<?php echo esc_attr( $type ); ?>"
						data-group="<?php echo esc_attr( $group_key ); ?>"
						<?php checked( $is_enabled ); ?>>
					<span style="flex:1;">
						<span style="display:block;font-weight:600;color:var(--gg-color-text);"><?php echo esc_html( (string) $meta['label'] ); ?></span>
						<span style="display:block;font-size:13px;color:var(--gg-color-text-muted);margin-top:2px;"><?php echo esc_html( (string) $meta['description'] ); ?></span>
					</span>
				</label>
				<?php
			}
			echo '</div>';
			echo '</div>';
		}
		echo '</div>';
		echo '</details>';

		echo '<div class="gg-booking-form-row" style="margin-top:20px;">';
		echo '<button type="button" id="gg-booking-save-notif-prefs" class="gg-booking-btn gg-booking-btn--primary">'
			. esc_html__( 'Save preferences', 'gather-grove-booking' )
			. '</button>';
		echo '<span id="gg-booking-notif-prefs-feedback" style="margin-left:12px;font-size:14px;display:none;"></span>';
		echo '</div>';

		echo '</div>'; // .gg-booking-notifications-form
		$this->panel_close( $as_fold );
	}

	/**
	 * Renders the "My Waitlist" section. Only outputs anything when the client
	 * has at least one active waitlist row (status IN waiting/notified) for an
	 * upcoming session — empty queue means no section at all, per UX spec.
	 *
	 * Each row offers a Leave Waitlist button which posts to
	 * /gather-grove/v1/waitlist/{id}/leave (owner-gated). Renumbering of
	 * remaining positions is handled server-side by WaitlistService::remove_entry().
	 */
	private function render_waitlist_section( int $client_id ): void {
		global $wpdb;
		$scope = $this->household_scope( $client_id );

		if ( $client_id <= 0 ) {
			return;
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT w.id, w.position, w.status, w.accept_by,
				        s.start_datetime, s.id AS session_id,
				        p.post_title AS class_name,
				        lp.post_title AS location_name,
				        mc.name AS member_name, mc.id AS member_client_id
				 FROM %i w
				 INNER JOIN %i s ON w.session_id = s.id
				 INNER JOIN {$wpdb->posts} p ON s.class_id = p.ID
				 INNER JOIN %i mc ON mc.id = w.client_id
				 LEFT JOIN {$wpdb->posts} lp ON s.location_id = lp.ID
				 WHERE FIND_IN_SET( w.client_id, %s )
				   AND w.status IN ('waiting','notified')
				   AND s.start_datetime > %s
				 ORDER BY s.start_datetime ASC",
				DbTables::waitlist(),
				DbTables::sessions(),
				DbTables::clients(),
				$scope,
				current_time( 'mysql', true )
			)
		);

		if ( empty( $rows ) ) {
			return;
		}

		$date_format = (string) get_option( 'date_format', 'F j, Y' );
		$time_format = (string) get_option( 'time_format', 'g:i a' );
		$site_tz     = DateTimeHelper::get_site_timezone();

		echo '<section class="gg-booking-dashboard__section">';
		echo '<h3 class="gg-booking-dashboard__section-title">' . esc_html__( 'My Waitlist', 'gather-grove-booking' ) . '</h3>';

		foreach ( $rows as $row ) {
			try {
				$start_local = DateTimeHelper::to_local(
					DateTimeHelper::from_db( (string) $row->start_datetime ),
					$site_tz
				);
				$when = $start_local->format( $date_format . ' · ' . $time_format );
			} catch ( \Throwable $e ) {
				$when = (string) $row->start_datetime;
			}

			$is_notified = 'notified' === (string) $row->status;

			echo '<div class="gg-booking-dashboard__booking-card" data-waitlist-id="' . esc_attr( (string) $row->id ) . '">';
			echo '<div class="gg-booking-dashboard__booking-meta">';
			echo '<strong>' . esc_html( (string) $row->class_name ) . '</strong>';
			$this->render_member_badge( $row, $client_id );
			echo '<br />';
			echo '<span>' . esc_html( $when ) . '</span>';
			if ( ! empty( $row->location_name ) ) {
				echo ' · <span>' . esc_html( (string) $row->location_name ) . '</span>';
			}
			echo '<br />';

			if ( $is_notified ) {
				echo '<span class="gg-badge gg-badge--warning">' . esc_html__( 'Spot available — check your email', 'gather-grove-booking' ) . '</span>';
			} else {
				echo '<span class="gg-badge gg-badge--neutral">' . esc_html(
					sprintf(
						/* translators: %d: position in waitlist */
						__( 'Position #%d', 'gather-grove-booking' ),
						(int) $row->position
					)
				) . '</span>';
			}

			echo '</div>';

			echo '<div class="gg-booking-dashboard__booking-actions">';
			echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-dashboard__leave-waitlist-btn" data-waitlist-id="' . esc_attr( (string) $row->id ) . '">';
			echo esc_html__( 'Leave Waitlist', 'gather-grove-booking' );
			echo '</button>';
			echo '</div>';

			echo '</div>';
		}

		echo '</section>';
	}

	private function render_editor_placeholder(): void {
		$settings = $this->get_settings_for_display();

		$show_name        = ( $settings['show_client_name'] ?? 'yes' ) === 'yes';
		$greeting         = sanitize_text_field( $settings['greeting_text'] ?? 'Hi,' );
		$show_upcoming    = ( $settings['show_upcoming'] ?? 'yes' ) === 'yes';
		$show_past        = ( $settings['show_past'] ?? 'yes' ) === 'yes';
		$show_packages    = ( $settings['show_packages'] ?? 'yes' ) === 'yes';
		$show_memberships = ( $settings['show_memberships'] ?? 'yes' ) === 'yes';
		$show_waitlist    = ( $settings['show_waitlist'] ?? 'yes' ) === 'yes';
		$show_enrollments = ( $settings['show_enrollments'] ?? 'yes' ) === 'yes';
		$show_waivers     = ( $settings['show_waivers'] ?? 'yes' ) === 'yes';
		$show_profile     = ( $settings['show_profile'] ?? 'yes' ) === 'yes';
		$show_notif_prefs = ( $settings['show_notification_prefs'] ?? 'yes' ) === 'yes';
		$show_household   = ( $settings['show_household'] ?? 'yes' ) === 'yes';
		$show_gift_card   = ( $settings['show_gift_card_redeem'] ?? 'yes' ) === 'yes';
		$show_logout      = ( $settings['show_logout'] ?? 'yes' ) === 'yes';
		$logout_label     = (string) ( $settings['logout_button_text'] ?? __( 'Log out', 'gather-grove-booking' ) );

		// Editor Preview state switcher (Kit EditorPreviewControls): which panel
		// the canvas shows so the Profile / Notifications panels (and their
		// primary Save buttons) are styleable. Coerce to an enabled state.
		$state = $this->gg_preview_state( $settings );
		if ( 'profile' === $state && ! $show_profile ) {
			$state = 'bookings';
		}
		if ( 'notifications' === $state && ! $show_notif_prefs ) {
			$state = 'bookings';
		}
		if ( 'waivers' === $state && ! $show_waivers ) {
			$state = 'bookings';
		}
		if ( 'household' === $state && ! $show_household ) {
			$state = 'bookings';
		}
		if ( 'gift_card' === $state && ! $show_gift_card ) {
			$state = 'bookings';
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
		echo wp_kses( $this->gg_widget_wrapper_open(
			$settings,
			array(
				'base'         => 'gg-booking-widget-inner',
				'marker'       => 'gg-booking--gg',
			)
		), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
		echo '<div class="' . esc_attr( trim( 'gg-booking-dashboard gg-booking-dashboard--editor ' . $this->gg_interactive_state_class() ) ) . '">';

		$this->render_instructor_switch_link( $settings, 0, true );

		// Tab bar mirrors live (render method): present whenever Profile,
		// Notifications, or Waivers is enabled, with a tab per enabled panel. The
		// active tab follows the Editor Preview state so the canvas reads right.
		if ( $show_profile || $show_notif_prefs || $show_waivers || $show_household || $show_gift_card ) {
			$active = static fn( string $s ): string => $s === $state ? ' gg-booking-dashboard__tab--active' : '';
			echo '<div class="gg-booking-dashboard__tabs">';
			echo '<button type="button" class="gg-booking-dashboard__tab' . esc_attr( $active( 'bookings' ) ) . '">'
				. esc_html( self::tab_label( $settings, 'bookings' ) )
				. '</button>';
			if ( $show_profile ) {
				echo '<button type="button" class="gg-booking-dashboard__tab' . esc_attr( $active( 'profile' ) ) . '">'
					. esc_html( self::tab_label( $settings, 'profile' ) )
					. '</button>';
			}
			if ( $show_household ) {
				echo '<button type="button" class="gg-booking-dashboard__tab' . esc_attr( $active( 'household' ) ) . '">'
					. esc_html( self::tab_label( $settings, 'household' ) )
					. '</button>';
			}
			if ( $show_notif_prefs ) {
				echo '<button type="button" class="gg-booking-dashboard__tab' . esc_attr( $active( 'notifications' ) ) . '">'
					. esc_html( self::tab_label( $settings, 'notifications' ) )
					. '</button>';
			}
			if ( $show_waivers ) {
				echo '<button type="button" class="gg-booking-dashboard__tab' . esc_attr( $active( 'waivers' ) ) . '">'
					. esc_html( self::tab_label( $settings, 'waivers' ) )
					. '</button>';
			}
			if ( $show_gift_card ) {
				echo '<button type="button" class="gg-booking-dashboard__tab' . esc_attr( $active( 'gift_card' ) ) . '">'
					. esc_html( self::tab_label( $settings, 'gift_card' ) )
					. '</button>';
			}
			echo '</div>';
		}

		if ( 'profile' === $state ) {
			$this->render_profile_panel_preview();
			$this->render_editor_logout_button( $show_logout, $logout_label );
			echo '</div>'; // gg-booking-dashboard
			echo '</div>'; // gg-booking-widget-inner
			return;
		}

		if ( 'notifications' === $state ) {
			$this->render_notifications_panel_preview();
			$this->render_editor_logout_button( $show_logout, $logout_label );
			echo '</div>'; // gg-booking-dashboard
			echo '</div>'; // gg-booking-widget-inner
			return;
		}

		if ( 'waivers' === $state ) {
			$this->render_waivers_panel_preview();
			$this->render_editor_logout_button( $show_logout, $logout_label );
			echo '</div>'; // gg-booking-dashboard
			echo '</div>'; // gg-booking-widget-inner
			return;
		}

		if ( 'household' === $state ) {
			$this->render_household_panel_preview();
			$this->render_editor_logout_button( $show_logout, $logout_label );
			echo '</div>'; // gg-booking-dashboard
			echo '</div>'; // gg-booking-widget-inner
			return;
		}

		if ( 'gift_card' === $state ) {
			$this->render_gift_card_redeem_panel_preview();
			$this->render_editor_logout_button( $show_logout, $logout_label );
			echo '</div>'; // gg-booking-dashboard
			echo '</div>'; // gg-booking-widget-inner
			return;
		}

		// Default: the "My Bookings" panel.
		if ( $show_name ) {
			echo '<div class="gg-booking-dashboard__greeting">';
			echo '<h2 class="gg-booking-dashboard__client-name">' . esc_html( $greeting . ' Sarah' ) . '</h2>';
			echo '</div>';
		}

		// Upcoming Classes.
		if ( $show_upcoming ) {
			echo '<section class="gg-booking-dashboard__section">';
			echo '<h3 class="gg-booking-dashboard__section-title">' . esc_html(
			sprintf(
				/* translators: %s: plural label e.g. "Classes" or "Gatherings" */
				__( 'Upcoming %s', 'gather-grove-booking' ),
				LabelHelper::class_plural()
			)
		) . '</h3>';
			foreach ( [
				[ __( 'Sunrise Vinyasa', 'gather-grove-booking' ), __( 'Mon · 7:00 AM · Studio A', 'gather-grove-booking' ), 'confirmed' ],
				[ __( 'Restorative Flow', 'gather-grove-booking' ), __( 'Tue · 6:30 PM · Studio B', 'gather-grove-booking' ), 'confirmed' ],
			] as $row ) {
				echo '<div class="gg-booking-dashboard__booking-card">';
				echo '<strong>' . esc_html( $row[0] ) . '</strong><br>';
				echo '<span>' . esc_html( $row[1] ) . '</span> ';
				echo '<span class="gg-badge gg-badge--success">' . esc_html__( 'Confirmed', 'gather-grove-booking' ) . '</span>';
				echo '</div>';
			}
			echo '</section>';
		}

		// Past Classes.
		if ( $show_past ) {
			echo '<section class="gg-booking-dashboard__section">';
			echo '<h3 class="gg-booking-dashboard__section-title">' . esc_html(
			sprintf(
				/* translators: %s: plural label e.g. "Classes" or "Gatherings" */
				__( 'Past %s', 'gather-grove-booking' ),
				LabelHelper::class_plural()
			)
		) . '</h3>';
			echo '<div class="gg-booking-dashboard__booking-card">';
			echo '<strong>' . esc_html__( 'Power Yoga', 'gather-grove-booking' ) . '</strong><br>';
			echo '<span>' . esc_html__( 'Last Wednesday · North Studio', 'gather-grove-booking' ) . '</span> ';
			echo '<span class="gg-badge gg-badge--success">' . esc_html__( 'Attended', 'gather-grove-booking' ) . '</span>';
			echo '</div>';
			echo '</section>';
		}

		// Active Packages.
		if ( $show_packages ) {
			echo '<section class="gg-booking-dashboard__section">';
			echo '<h3 class="gg-booking-dashboard__section-title">' . esc_html__( 'Active Packages', 'gather-grove-booking' ) . '</h3>';
			echo '<div class="gg-booking-dashboard__booking-card gg-booking-dashboard__package-card">';
			echo '<strong>' . esc_html__( '10-Class Pack', 'gather-grove-booking' ) . '</strong><br>';
			echo '<span>' . esc_html__( '6 of 10 sessions remaining', 'gather-grove-booking' ) . '</span>';
			echo '</div>';
			echo '</section>';
		}

		// My Enrollments (sample — live section is silent when the client has
		// none, so the editor preview shows it only when the toggle is on).
		if ( $show_enrollments ) {
			echo '<section class="gg-booking-dashboard__section gg-booking-dashboard__enrollments">';
			echo '<h3 class="gg-booking-dashboard__section-title">' . esc_html__( 'My Enrollments', 'gather-grove-booking' ) . '</h3>';
			echo '<div class="gg-booking-dashboard__booking-card gg-booking-dashboard__enrollment-card">';
			echo '<div class="gg-booking-dashboard__booking-meta">';
			echo '<strong>' . esc_html__( '6-Week Beginner Course', 'gather-grove-booking' ) . '</strong><br>';
			echo '<span>' . esc_html__( '2 of 6 sessions attended', 'gather-grove-booking' ) . '</span><br>';
			echo '<span>' . esc_html__( '4 upcoming sessions', 'gather-grove-booking' ) . '</span> ';
			echo '<span class="gg-badge gg-badge--success">' . esc_html__( 'Active', 'gather-grove-booking' ) . '</span>';
			echo '</div>';
			echo '<div class="gg-booking-dashboard__booking-actions">';
			echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm" disabled>' . esc_html__( 'Cancel enrollment', 'gather-grove-booking' ) . '</button>';
			echo '</div>';
			echo '</div>';
			echo '</section>';
		}

		// My Memberships.
		if ( $show_memberships ) {
			echo '<section class="gg-booking-dashboard__section">';
			echo '<h3 class="gg-booking-dashboard__section-title">' . esc_html__( 'My Memberships', 'gather-grove-booking' ) . '</h3>';
			echo '<div class="gg-booking-membership-card">';
			echo '<div class="gg-booking-membership-card__info">';
			echo '<strong>' . esc_html__( 'Monthly Unlimited', 'gather-grove-booking' ) . '</strong>';
			echo '<span>' . esc_html__( 'Monthly', 'gather-grove-booking' ) . '</span>';
			echo '<span>' . esc_html__( 'Unlimited sessions', 'gather-grove-booking' ) . '</span>';
			echo '<span>' . esc_html__( 'Next billing: May 12, 2026', 'gather-grove-booking' ) . '</span>';
			echo '</div>';
			echo '<button class="gg-booking-btn gg-booking-btn--secondary" disabled>' . esc_html__( 'Cancel Membership', 'gather-grove-booking' ) . '</button>';
			echo '</div>';

			// Cancelling membership example.
			echo '<div class="gg-booking-membership-card">';
			echo '<div class="gg-booking-membership-card__info">';
			echo '<strong>' . esc_html__( 'Starter Pack Membership', 'gather-grove-booking' ) . '</strong>';
			echo '<span>' . esc_html__( 'Monthly', 'gather-grove-booking' ) . '</span>';
			echo '<span class="gg-badge gg-badge--warning">' . esc_html__( 'Cancels at period end', 'gather-grove-booking' ) . '</span>';
			echo '</div>';
			echo '</div>';

			echo '</section>';
		}

		// My Waitlist (sample — only renders in editor preview when toggle is on).
		if ( $show_waitlist ) {
			echo '<section class="gg-booking-dashboard__section">';
			echo '<h3 class="gg-booking-dashboard__section-title">' . esc_html__( 'My Waitlist', 'gather-grove-booking' ) . '</h3>';
			echo '<div class="gg-booking-dashboard__booking-card">';
			echo '<div class="gg-booking-dashboard__booking-meta">';
			echo '<strong>' . esc_html__( 'Hot Yoga', 'gather-grove-booking' ) . '</strong><br>';
			echo '<span>' . esc_html__( 'Sat · 10:00 AM · Studio A', 'gather-grove-booking' ) . '</span><br>';
			echo '<span class="gg-badge gg-badge--neutral">' . esc_html__( 'Position #2', 'gather-grove-booking' ) . '</span>';
			echo '</div>';
			echo '<div class="gg-booking-dashboard__booking-actions">';
			echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary" disabled>' . esc_html__( 'Leave Waitlist', 'gather-grove-booking' ) . '</button>';
			echo '</div>';
			echo '</div>';
			echo '</section>';
		}

		$this->render_editor_logout_button( $show_logout, $logout_label );

		echo '</div>'; // gg-booking-dashboard
		echo '</div>'; // gg-booking-widget-inner
	}

	/**
	 * Editor-placeholder logout button (mirrors render_logout_button so the
	 * secondary-button styling previews in the canvas).
	 */
	private function render_editor_logout_button( bool $show, string $label ): void {
		if ( ! $show ) {
			return;
		}
		echo '<div class="gg-booking-dashboard__logout">';
		echo '<a class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm">' . esc_html( $label ) . '</a>';
		echo '</div>';
	}

	/**
	 * Sample Profile panel for the editor canvas — same markup + classes as
	 * render_profile_panel() (minus the --hidden class) with placeholder values,
	 * so the Layout / Button / Typography controls (and the primary Save button)
	 * preview without a logged-in client. No DB query, no front-end effect.
	 */
	private function render_profile_panel_preview(): void {
		echo '<div class="gg-booking-dashboard__panel" id="gg-booking-panel-profile">';
		echo '<div class="gg-booking-profile-form">';

		// Photo.
		echo '<div class="gg-booking-profile-photo">';
		echo '<div class="gg-booking-profile-photo__preview">';
		echo '<div class="gg-booking-profile-photo__placeholder"><span class="eicon-person"></span></div>';
		echo '</div>';
		echo '<div class="gg-booking-profile-photo__actions">';
		echo '<label class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm">' . esc_html__( 'Upload Photo', 'gather-grove-booking' ) . '</label>';
		echo '<p class="gg-booking-profile-photo__hint">' . esc_html__( 'JPG, PNG or WebP. Max 5MB.', 'gather-grove-booking' ) . '</p>';
		echo '</div>';
		echo '</div>';

		// Personal info.
		echo '<div class="gg-booking-profile-section">';
		echo '<h4>' . esc_html__( 'Personal Information', 'gather-grove-booking' ) . '</h4>';
		$sample_fields = [
			[ __( 'First Name', 'gather-grove-booking' ), 'Sarah' ],
			[ __( 'Last Name', 'gather-grove-booking' ), 'Jensen' ],
			[ __( 'Email', 'gather-grove-booking' ), 'sarah@example.com' ],
			[ __( 'Phone', 'gather-grove-booking' ), '(555) 014-2233' ],
		];
		foreach ( $sample_fields as $field ) {
			echo '<div class="gg-booking-form-row">';
			echo '<label>' . esc_html( $field[0] ) . '</label>';
			echo '<input type="text" class="gg-booking-input" value="' . esc_attr( $field[1] ) . '" readonly>';
			echo '</div>';
		}
		echo '</div>';

		// Save button (primary — previews the Buttons → Primary controls).
		echo '<div class="gg-booking-profile-actions">';
		echo '<button type="button" class="gg-booking-btn gg-booking-btn--primary">' . esc_html__( 'Save Profile', 'gather-grove-booking' ) . '</button>';
		echo '</div>';

		echo '</div>';
		echo '</div>';
	}

	/**
	 * Sample Notifications panel for the editor canvas — same markup + classes
	 * as render_notifications_panel() (minus the --hidden class) with a couple
	 * of sample group rows, so its styling and the primary Save button preview.
	 */
	private function render_notifications_panel_preview(): void {
		echo '<div class="gg-booking-dashboard__panel" id="gg-booking-panel-notifications">';
		echo '<div class="gg-booking-notifications-form">';

		echo '<h3 style="margin-top:0;">' . esc_html__( 'Notification preferences', 'gather-grove-booking' ) . '</h3>';
		echo '<p class="gg-booking-notifications-intro" style="margin:0 0 18px;color:var(--gg-color-text-muted);">'
			. esc_html__( "Choose which automated emails you'd like to receive. Booking confirmations, payment receipts, and class-change notices always send — those are not listed here.", 'gather-grove-booking' )
			. '</p>';

		echo '<div class="gg-booking-form-row gg-booking-notif-master" style="padding:12px 14px;background:var(--gg-surface, var(--gg-color-background));border-radius:6px;margin-bottom:18px;">';
		echo '<label style="display:flex;align-items:center;gap:10px;">';
		echo '<input type="checkbox" checked disabled>';
		echo '<span><strong>' . esc_html__( 'Receive marketing emails', 'gather-grove-booking' ) . '</strong></span>';
		echo '</label>';
		echo '</div>';

		echo '<div class="gg-booking-notif-groups" style="display:flex;flex-direction:column;gap:10px;">';
		$sample_groups = [
			[
				/* translators: %s: the studio's word for a class (e.g. "Class") */
				sprintf( __( '%s reminders', 'gather-grove-booking' ), LabelHelper::class_singular() ),
				/* translators: %s: the studio's word for a class, lowercase (e.g. "class") */
				sprintf( __( 'Upcoming %s and schedule-change emails.', 'gather-grove-booking' ), mb_strtolower( LabelHelper::class_singular() ) ),
			],
			[
				__( 'News & offers', 'gather-grove-booking' ),
				/* translators: %s: the studio with its determiner (e.g. "the studio"), or its name alone when the studio is a name (e.g. "Alana") */
				sprintf( __( 'News, promotions, and seasonal updates from %s.', 'gather-grove-booking' ), LabelHelper::studio_ref( 'the' ) ),
			],
		];
		foreach ( $sample_groups as $group ) {
			echo '<label class="gg-booking-notif-group-row" style="display:flex;align-items:flex-start;gap:10px;padding:12px 14px;border:1px solid var(--gg-color-border);border-radius:6px;">';
			echo '<input type="checkbox" checked disabled>';
			echo '<span style="flex:1;">';
			echo '<span style="display:block;font-weight:600;color:var(--gg-color-text);">' . esc_html( $group[0] ) . '</span>';
			echo '<span style="display:block;font-size:13px;color:var(--gg-color-text-muted);margin-top:2px;">' . esc_html( $group[1] ) . '</span>';
			echo '</span>';
			echo '</label>';
		}
		echo '</div>';

		echo '<div class="gg-booking-form-row" style="margin-top:20px;">';
		echo '<button type="button" class="gg-booking-btn gg-booking-btn--primary">' . esc_html__( 'Save preferences', 'gather-grove-booking' ) . '</button>';
		echo '</div>';

		echo '</div>';
		echo '</div>';
	}

	/**
	 * Sample Waivers panel for the editor canvas — same markup + classes as
	 * render_waivers_panel() with placeholder values (one signed, one unsigned),
	 * so the Booking Cards / Status Badges / Buttons controls preview without an
	 * active waiver on file. No query, no front-end effect.
	 */
	private function render_waivers_panel_preview(): void {
		echo '<div class="gg-booking-dashboard__panel gg-booking-dashboard__waivers" id="gg-booking-panel-waivers">';
		echo '<p class="gg-booking-dashboard__waivers-intro">'
			. esc_html__( 'Review and sign your waivers. Signing ahead means a smoother checkout when you book.', 'gather-grove-booking' )
			. '</p>';

		// One row carries a member name, mirroring the household rows the live
		// panel renders — otherwise the member badge has nothing to style in the
		// editor canvas (rule 9: the placeholder mirrors the real render).
		$samples = [
			[ __( 'Liability Waiver', 'gather-grove-booking' ), 'success', __( 'Signed June 1, 2026', 'gather-grove-booking' ), __( 'View / Re-sign', 'gather-grove-booking' ), '' ],
			[ __( 'Liability Waiver', 'gather-grove-booking' ), 'warning', __( 'Not signed', 'gather-grove-booking' ), __( 'Review & Sign', 'gather-grove-booking' ), __( 'Sam', 'gather-grove-booking' ) ],
			[ __( 'Photo Release', 'gather-grove-booking' ), 'warning', __( 'Not signed', 'gather-grove-booking' ), __( 'Review & Sign', 'gather-grove-booking' ), '' ],
		];
		foreach ( $samples as $s ) {
			echo '<div class="gg-booking-dashboard__booking-card gg-booking-dashboard__waiver-card">';
			echo '<div class="gg-booking-dashboard__booking-meta">';
			echo '<strong>' . esc_html( $s[0] ) . '</strong>';
			if ( '' !== $s[4] ) {
				echo '<span class="gg-booking-dashboard__member">' . esc_html( $s[4] ) . '</span>';
			}
			echo '<br />';
			echo '<span class="gg-badge gg-badge--' . esc_attr( $s[1] ) . ' gg-booking-waiver-status">' . esc_html( $s[2] ) . '</span>';
			echo '</div>';
			echo '<div class="gg-booking-dashboard__booking-actions">';
			echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm" disabled>' . esc_html( $s[3] ) . '</button>';
			echo '</div>';
			echo '</div>';
		}

		echo '</div>';
	}

	// ---------------------------------------------------------------------------
	// Sections
	// ---------------------------------------------------------------------------

	/**
	 * SQL scoping a portal query to everyone the viewer may act for.
	 *
	 * A portal query scoped to `client_id = <the viewer>` alone is wrong on
	 * any site using Family Accounts: bookings, packages and enrolments hang
	 * off the CHILD's client row (`user_id` NULL by design, §8.4) while the
	 * GUARDIAN is the one signed in. Scoped to the viewer, the payer sees an
	 * empty screen — which is exactly what happened to memberships before
	 * 1.77.0, and to these sections before 1.79.0.
	 *
	 * 🔑 **Since 1.121.0 this asks `ClientService::manageable_client_ids()` —
	 * the SAME resolver `can_manage()` uses.** It used to hand-roll the set as
	 * `( col = %d OR mc.household_parent_id = %d )`, which was a second,
	 * independent statement of who-may-see-what. That worked only while both
	 * definitions happened to agree; the moment the Co-Parent Flow widened one
	 * of them, a managing adult would have passed every REST gate and still
	 * landed on an EMPTY portal — the gate saying yes while the query said no.
	 * There must stay exactly one answer. Do not reintroduce the literal.
	 *
	 * Binds the set as ONE `%s` — `FIND_IN_SET( col, %s )` over a
	 * comma-separated id string — rather than a variable-length `IN ( %d,%d )`
	 * list. A placeholder list forces every caller to splat an array into
	 * `prepare()` and get the argument order right — the exact fiddliness that
	 * produced the drift in the first place, and later 1.153.4's TypeError —
	 * and it reads as unprepared SQL to the wp.org scanner (Round 12).
	 *
	 * Callers still `INNER JOIN` the clients table aliased `mc` for the member
	 * name on each row; the scope itself no longer needs the join.
	 */
	/**
	 * The household's client ids as ONE comma-separated string — `'12,34'` —
	 * bound to a single `%s` in a `FIND_IN_SET( col, %s )` clause. One value
	 * in one placeholder, so no caller splices a variable-length id list into
	 * its argument array (the shape that produced 1.153.4's TypeError, and
	 * the shape the wp.org scanner flags as unprepared SQL — Round 12). An
	 * empty household yields `'0'` — no client row has id 0, so a viewer
	 * with nothing to see sees nothing.
	 */
	private function household_scope( int $client_id ): string {
		$ids = array_values( array_filter( array_map( 'absint', ClientService::manageable_client_ids( $client_id ) ) ) );
		if ( empty( $ids ) ) {
			$ids = [ 0 ];
		}
		return implode( ',', $ids );
	}

	/**
	 * How many documents the studio has filed to this household.
	 *
	 * Cheap enough to ask on every render (one indexed COUNT), and it has to
	 * be asked before the tab strip is built rather than at panel time —
	 * whether Documents IS a tab is part of the strip.
	 */
	private function household_document_count( int $client_id ): int {
		global $wpdb;

		$scope = $this->household_scope( $client_id );
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i d
				 INNER JOIN %i mc ON mc.id = d.client_id
				 WHERE FIND_IN_SET( d.client_id, %s )',
				DbTables::client_documents(),
				DbTables::clients(),
				$scope
			)
		);
	}

	/**
	 * Query ceiling for a household list.
	 *
	 * The per-section fold ("Show all") exists so a heavily-enrolled client
	 * can always reach their full list. A household multiplies the row count
	 * by the number of people in it, so a flat ceiling would quietly truncate
	 * exactly the families the widening was for. Scale it with the roster.
	 */
	private function household_row_ceiling( int $client_id ): int {
		// Scaled off the SAME set the scope selects (1.121.0) — a managing
		// adult sees the household's dependents, so a ceiling counted from
		// their own (empty) dependent list would truncate the very rows the
		// widening exists to show.
		$people = count( ClientService::manageable_client_ids( $client_id ) );

		return 200 * max( 1, $people );
	}

	/**
	 * Names the household member a row belongs to, when that is not the viewer.
	 *
	 * These sections now mix the viewer's own rows with each dependent's, so
	 * without a name a parent cannot tell which child a booking is for.
	 */
	private function render_member_badge( object $row, int $client_id ): void {
		$member_id = (int) ( $row->member_client_id ?? 0 );
		$name      = (string) ( $row->member_name ?? '' );

		if ( 0 === $member_id || $member_id === $client_id || '' === $name ) {
			return;
		}

		echo '<span class="gg-booking-dashboard__member">' . esc_html( $name ) . '</span>';
	}

	private function render_upcoming_section( int $client_id, int $limit, string $empty_text ): void {
		global $wpdb;
		$scope = $this->household_scope( $client_id );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT b.*, s.start_datetime, s.end_datetime, s.virtual_url, s.location_id,
					p.post_title AS class_name,
					ip.post_title AS instructor_name,
					lp.post_title AS location_name,
					mc.name AS member_name, mc.id AS member_client_id
				FROM %i b
				INNER JOIN %i s ON b.session_id = s.id
				INNER JOIN {$wpdb->posts} p ON s.class_id = p.ID
				INNER JOIN %i mc ON mc.id = b.client_id
				LEFT JOIN {$wpdb->posts} ip ON s.instructor_id = ip.ID
				LEFT JOIN {$wpdb->posts} lp ON s.location_id = lp.ID
				WHERE FIND_IN_SET( b.client_id, %s )
				AND b.status = %s
				AND s.start_datetime > %s
				ORDER BY s.start_datetime ASC
				LIMIT %d",
				DbTables::bookings(),
				DbTables::sessions(),
				DbTables::clients(),
				$scope,
				'confirmed',
				current_time( 'mysql', true ),
				$this->household_row_ceiling( $client_id )
			)
		);

		echo '<section class="gg-booking-dashboard__section">';
		echo '<h3 class="gg-booking-dashboard__section-title">' . esc_html(
			sprintf(
				/* translators: %s: plural label e.g. "Classes" or "Gatherings" */
				__( 'Upcoming %s', 'gather-grove-booking' ),
				LabelHelper::class_plural()
			)
		) . '</h3>';

		if ( empty( $rows ) ) {
			echo '<p class="gg-booking-dashboard__empty">' . esc_html( $empty_text ) . '</p>';
			echo '</section>';
			return;
		}

		// The widget's Upcoming Limit is the fold, not a cap: everything past
		// it renders collapsed behind "Show all" (query ceiling scales with
		// the household roster), so a heavily-enrolled client can always
		// reach their full list.
		$total = count( $rows );

		foreach ( array_slice( $rows, 0, $limit ) as $row ) {
			$this->render_upcoming_card( $row, $client_id );
		}

		if ( $total > $limit ) {
			echo '<div class="gg-booking-dashboard__more" hidden>';
			foreach ( array_slice( $rows, $limit ) as $row ) {
				$this->render_upcoming_card( $row, $client_id );
			}
			echo '</div>';

			echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-dashboard__show-more-btn">';
			echo esc_html(
				sprintf(
					/* translators: 1: total number of upcoming bookings 2: plural label e.g. "Classes" or "Gatherings" */
					__( 'Show all %1$d upcoming %2$s', 'gather-grove-booking' ),
					$total,
					LabelHelper::class_plural()
				)
			);
			echo '</button>';
		}

		echo '</section>';
	}

	private function render_past_section( int $client_id, int $limit, string $empty_text ): void {
		global $wpdb;

		$scope = $this->household_scope( $client_id );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT b.*, s.start_datetime, s.end_datetime,
					p.post_title AS class_name,
					a.status AS attendance_status,
					mc.name AS member_name, mc.id AS member_client_id
				FROM %i b
				INNER JOIN %i s ON b.session_id = s.id
				INNER JOIN {$wpdb->posts} p ON s.class_id = p.ID
				INNER JOIN %i mc ON mc.id = b.client_id
				LEFT JOIN %i a ON a.booking_id = b.id
				WHERE FIND_IN_SET( b.client_id, %s )
				AND s.start_datetime < %s
				ORDER BY s.start_datetime DESC
				LIMIT %d",
				DbTables::bookings(),
				DbTables::sessions(),
				DbTables::clients(),
				DbTables::attendance(),
				$scope,
				current_time( 'mysql', true ),
				$limit
			)
		);

		echo '<section class="gg-booking-dashboard__section">';
		echo '<h3 class="gg-booking-dashboard__section-title">' . esc_html(
			sprintf(
				/* translators: %s: plural label e.g. "Classes" or "Gatherings" */
				__( 'Past %s', 'gather-grove-booking' ),
				LabelHelper::class_plural()
			)
		) . '</h3>';

		if ( empty( $rows ) ) {
			echo '<p class="gg-booking-dashboard__empty">' . esc_html( $empty_text ) . '</p>';
			echo '</section>';
			return;
		}

		foreach ( $rows as $row ) {
			$this->render_past_card( $row, $client_id );
		}

		echo '</section>';
	}

	/**
	 * Renders the "My Enrollments" section. Silent when the client has no
	 * enrollments. Each card shows attended/total progress and a Cancel
	 * button that POSTs to /enrollments/{id}/cancel via the dedicated IIFE
	 * in gather-grove-booking.js. Refund follows the per-class policy
	 * automatically (client path — no override).
	 */
	private function render_enrollments_section( int $client_id ): void {
		global $wpdb;

		// Active or pending enrollments only — cancelled / completed ones
		// don't need a card on the dashboard. Includes attended-count via
		// scalar subquery for the "X of Y attended" display.
		$scope = $this->household_scope( $client_id );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT e.id, e.class_id, e.status, e.payment_status,
				        e.enrolled_at, e.total_sessions, e.purchase_price,
				        e.currency,
				        p.post_title AS class_title,
				        ( SELECT COUNT(*) FROM %i a
				          INNER JOIN %i b ON b.id = a.booking_id
				          WHERE b.enrollment_id = e.id AND a.status = 'attended'
				        ) AS attended_count,
				        ( SELECT COUNT(*) FROM %i b2
				          INNER JOIN %i s2 ON s2.id = b2.session_id
				          WHERE b2.enrollment_id = e.id
				            AND b2.status = 'confirmed'
				            AND s2.start_datetime > UTC_TIMESTAMP()
				        ) AS upcoming_count,
				        mc.name AS member_name, mc.id AS member_client_id
				 FROM %i e
				 INNER JOIN %i mc ON mc.id = e.client_id
				 LEFT JOIN {$wpdb->posts} p ON p.ID = e.class_id
				 WHERE FIND_IN_SET( e.client_id, %s )
				   AND e.status IN ( 'active', 'pending' )
				 ORDER BY e.enrolled_at DESC",
				DbTables::attendance(),
				DbTables::bookings(),
				DbTables::bookings(),
				DbTables::sessions(),
				DbTables::enrollments(),
				DbTables::clients(),
				$scope
			)
		);

		if ( empty( $rows ) ) {
			return;
		}

		echo '<section class="gg-booking-dashboard__section gg-booking-dashboard__enrollments">';
		echo '<h3 class="gg-booking-dashboard__section-title">' . esc_html__( 'My Enrollments', 'gather-grove-booking' ) . '</h3>';

		foreach ( $rows as $row ) {
			$attended = (int) $row->attended_count;
			$upcoming = (int) $row->upcoming_count;
			$total    = (int) $row->total_sessions;

			echo '<div class="gg-booking-dashboard__booking-card gg-booking-dashboard__enrollment-card" data-enrollment-id="' . esc_attr( (string) $row->id ) . '">';
			echo '<strong>' . esc_html( (string) ( $row->class_title ?? '' ) ) . '</strong>';
			$this->render_member_badge( $row, $client_id );
			echo '<br />';
			echo '<span>' . esc_html(
				sprintf(
					/* translators: 1: attended, 2: total */
					__( '%1$d of %2$d sessions attended', 'gather-grove-booking' ),
					$attended,
					$total
				)
			) . '</span>';

			if ( $upcoming > 0 ) {
				echo '<br /><span>' . esc_html(
					sprintf(
						/* translators: %d: upcoming session count */
						_n( '%d upcoming session', '%d upcoming sessions', $upcoming, 'gather-grove-booking' ),
						$upcoming
					)
				) . '</span>';
			}

			echo ' <span class="gg-badge gg-badge--success">' . esc_html__( 'Active', 'gather-grove-booking' ) . '</span>';

			// Cancel button — only shown when there are upcoming sessions
			// (no point cancelling once the course is complete; refund
			// would compute as 0 under prorated and the parent row stays
			// 'active' until SessionCompletionJob marks it 'completed').
			if ( $upcoming > 0 ) {
				echo '<div class="gg-booking-dashboard__booking-actions">';
				echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm gg-booking-cancel-my-enrollment-btn"
					data-enrollment-id="' . esc_attr( (string) $row->id ) . '"
					data-class-title="' . esc_attr( (string) ( $row->class_title ?? '' ) ) . '">'
					. esc_html__( 'Cancel enrollment', 'gather-grove-booking' )
					. '</button>';
				echo '</div>';
			}

			echo '</div>';
		}

		echo '</section>';
	}

	/**
	 * Renders a package's "Included Items" perk list inside a dashboard card
	 * sole outer guard — no packages/memberships exist in free anyway.
	 */
	private function render_included_items( int $package_id ): void {
					return;
		
		$items = \GatherGrove\Booking\Services\PackageService::included_items( $package_id );
		if ( empty( $items ) ) {
			return;
		}
		echo '<span class="gg-booking-included-items__label">' . esc_html__( 'Includes:', 'gather-grove-booking' ) . '</span>';
		echo '<ul class="gg-booking-included-items">';
		foreach ( $items as $item ) {
			echo '<li>' . esc_html( $item ) . '</li>';
		}
		echo '</ul>';
	}

	private function render_packages_section( int $client_id ): void {
		global $wpdb;

		$scope = $this->household_scope( $client_id );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT cp.*, p.post_title AS package_name,
					mc.name AS member_name, mc.id AS member_client_id
				FROM %i cp
				INNER JOIN %i mc ON mc.id = cp.client_id
				LEFT JOIN {$wpdb->posts} p ON cp.package_id = p.ID
				WHERE FIND_IN_SET( cp.client_id, %s )
				AND cp.status = %s
				ORDER BY cp.purchased_at DESC",
				DbTables::client_packages(),
				DbTables::clients(),
				$scope,
				'active'
			)
		);

		echo '<section class="gg-booking-dashboard__section">';
		echo '<h3 class="gg-booking-dashboard__section-title">' . esc_html__( 'Active Packages', 'gather-grove-booking' ) . '</h3>';

		if ( empty( $rows ) ) {
			echo '<p class="gg-booking-dashboard__empty">' . esc_html__( 'You have no active packages.', 'gather-grove-booking' ) . '</p>';
			echo '</section>';
			return;
		}

		foreach ( $rows as $row ) {
			echo '<div class="gg-booking-dashboard__booking-card gg-booking-dashboard__package-card">';
			echo '<strong>' . esc_html( (string) $row->package_name ) . '</strong>';
			$this->render_member_badge( $row, $client_id );
			echo '<br />';

			if ( null === $row->sessions_remaining ) {
				echo '<span>' . esc_html__( 'Unlimited sessions', 'gather-grove-booking' ) . '</span>';
			} else {
				echo '<span>' . esc_html(
					sprintf(
						/* translators: 1: remaining, 2: total */
						__( '%1$d of %2$d sessions remaining', 'gather-grove-booking' ),
						(int) $row->sessions_remaining,
						(int) $row->sessions_total
					)
				) . '</span>';
			}

			// Variable quantity (1.150.0): show how the pack was bought so
			// "3 of 3 sessions" reads as a deliberate choice, not a fixed size.
			$qty_details = \GatherGrove\Booking\Services\PackageService::purchase_quantity_details( (int) $row->id );
			if ( null !== $qty_details ) {
				echo '<br /><span class="gg-booking-dashboard__package-qty">' . esc_html(
					sprintf(
						/* translators: 1: quantity bought, 2: formatted unit price */
						__( 'Bought as %1$d × %2$s', 'gather-grove-booking' ),
						$qty_details['quantity'],
						CurrencyHelper::format( $qty_details['unit_price'], (string) ( $row->currency ?? 'USD' ) )
					)
				) . '</span>';
			}

			$this->render_included_items( (int) $row->package_id );

			if ( ! empty( $row->expires_at ) ) {
				try {
					$expires = DateTimeHelper::to_local( DateTimeHelper::from_db( (string) $row->expires_at ), DateTimeHelper::get_site_timezone() );
					echo '<br /><span>' . esc_html(
						sprintf(
							/* translators: %s: expiry date */
							__( 'Expires %s', 'gather-grove-booking' ),
							$expires->format( (string) get_option( 'date_format', 'F j, Y' ) )
						)
					) . '</span>';
				} catch ( \Throwable $e ) {
					// Skip the expiry line if the date can't be parsed.
				}
			}

			echo ' <span class="gg-badge gg-badge--success">' . esc_html__( 'Active', 'gather-grove-booking' ) . '</span>';
			echo '</div>';
		}

		echo '</section>';
	}

	/**
	 * Payment-plan progress cards (docs/payment-plans-spec.md §6, 1.63.0):
	 * "Payments made: k of N" + a status badge per plan row. Queried by
	 * plan_status (NOT status) so past-due / defaulted / completed plans stay
	 * visible — a buyer in dunning needs to SEE why access closed. Free-build
	 * safe: plain SQL on columns every install has post-migration; no
	 */
	private function render_payment_plans_section( int $client_id ): void {
		global $wpdb;

		$scope = $this->household_scope( $client_id );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT cp.*, p.post_title AS package_name,
					mc.name AS member_name, mc.id AS member_client_id
				FROM %i cp
				INNER JOIN %i mc ON mc.id = cp.client_id
				LEFT JOIN {$wpdb->posts} p ON cp.package_id = p.ID
				WHERE FIND_IN_SET( cp.client_id, %s )
				AND cp.plan_status IN ( 'active', 'past_due', 'defaulted', 'completed' )
				ORDER BY cp.purchased_at DESC",
				DbTables::client_packages(),
				DbTables::clients(),
				$scope
			)
		);

		if ( empty( $rows ) ) {
			return;
		}

		$badges = [
			'active'    => [ 'gg-badge--success', __( 'Payment plan', 'gather-grove-booking' ) ],
			'past_due'  => [ 'gg-badge--warning', __( 'Past due', 'gather-grove-booking' ) ],
			'defaulted' => [ 'gg-badge--error', __( 'Defaulted', 'gather-grove-booking' ) ],
			'completed' => [ 'gg-badge--success', __( 'Paid in full', 'gather-grove-booking' ) ],
		];

		echo '<section class="gg-booking-dashboard__section">';
		echo '<h3 class="gg-booking-dashboard__section-title">' . esc_html__( 'Payment Plans', 'gather-grove-booking' ) . '</h3>';

		foreach ( $rows as $row ) {
			$plan_status = (string) $row->plan_status;
			[ $badge_class, $badge_label ] = $badges[ $plan_status ] ?? $badges['active'];

			echo '<div class="gg-booking-dashboard__booking-card gg-booking-dashboard__plan-card">';
			echo '<strong>' . esc_html( (string) $row->package_name ) . '</strong>';
			$this->render_member_badge( $row, $client_id );
			echo '<br />';

			// Deposit line — resolved from the bought option (plan_key) via
			
			// the free build, where PaymentPlanService is stripped; plan
			
			// and a stripped install simply omits the deposit line.
			$deposit = '';
			if ( '' !== (string) ( $row->plan_key ?? '' )
				&& class_exists( \GatherGrove\Booking\Services\PaymentPlanService::class )
			) {
				$option = \GatherGrove\Booking\Services\PaymentPlanService::plan_option_for_package(
					(int) $row->package_id,
					(string) $row->plan_key
				);
				if ( null !== $option && (float) $option['deposit'] > 0 ) {
					$deposit = (string) $option['deposit'];
				}
			}
			if ( '' !== $deposit ) {
				echo '<span>' . esc_html(
					sprintf(
						/* translators: %s: formatted deposit amount */
						__( 'Deposit paid: $%s', 'gather-grove-booking' ),
						number_format( (float) $deposit, 2 )
					)
				) . '</span><br />';
			}

			echo '<span>' . esc_html(
				sprintf(
					/* translators: 1: payments made (deposit not counted), 2: total installments */
					__( 'Payments made: %1$d of %2$d', 'gather-grove-booking' ),
					(int) $row->plan_paid_count,
					(int) $row->plan_installments
				)
			) . '</span>';

			if ( 'past_due' === $plan_status ) {
				echo '<br /><span>' . esc_html__( 'Your last installment failed — please update your payment method to restore access.', 'gather-grove-booking' ) . '</span>';
			}

			echo ' <span class="gg-badge ' . esc_attr( $badge_class ) . '">' . esc_html( $badge_label ) . '</span>';
			echo '</div>';
		}

		echo '</section>';
	}

	private function render_memberships_section( int $client_id ): void {
		global $wpdb;

		// A household's memberships belong to the CHILDREN, not the payer — so
		// scoping this to the viewer's own client id showed a parent nothing
		// at all: not what they were paying for, and not the controls to
		// change how they paid for it. Include the viewer's dependents, the
		// same set ClientService::can_manage() allows, which is exactly what
		// the billing-options endpoint already authorises.
		// ⚠️ This clause was hand-rolled rather than routed through
		// household_scope() — a THIRD statement of the same rule, missed by the
		// 1.79.0 sweep because it was written in 1.77.0 and reads correctly on
		// its own. It goes through the one resolver now (1.121.0).
		$scope       = $this->household_scope( $client_id );
		$memberships = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT cp.*, p.post_title AS package_name, mc.name AS member_name, mc.id AS member_client_id
				 FROM %i cp
				 INNER JOIN {$wpdb->posts} p ON cp.package_id = p.ID
				 INNER JOIN %i mc ON mc.id = cp.client_id
				 INNER JOIN {$wpdb->postmeta} pm
				   ON p.ID = pm.post_id
				   AND pm.meta_key = 'gg_package_type'
				   AND pm.meta_value = 'membership'
				 WHERE FIND_IN_SET( cp.client_id, %s )
				   AND cp.status IN ('active', 'pending', 'past_due')
				 ORDER BY cp.purchased_at DESC",
				DbTables::client_packages(),
				DbTables::clients(),
				$scope
			)
		);

		if ( empty( $memberships ) ) {
			return;
		}

		$interval_labels = [
			'week'  => __( 'Weekly', 'gather-grove-booking' ),
			'month' => __( 'Monthly', 'gather-grove-booking' ),
			'year'  => __( 'Annual', 'gather-grove-booking' ),
		];

		echo '<section class="gg-booking-dashboard__section">';
		echo '<h3 class="gg-booking-dashboard__section-title">' . esc_html__( 'My Memberships', 'gather-grove-booking' ) . '</h3>';

		// Cards on file (1.77.0), once for the household rather than once per
		// membership — the card belongs to whoever pays, and a family with two
		// children on two subscriptions should nominate a card once.
		//
		// Behind a closed fold (Rob, 2026-07-26): managing a saved card is a
		// once-in-a-while errand, not something to meet every time you open the
		// portal, and it was inconsistent with the "Change how you pay" fold
		// directly beneath it. Same `<details>` treatment, same reasoning.
		//
		// ⚠️ Shown to a household MANAGER too, and that is not an oversight:
		// `PaymentMethods` resolves to the viewer's OWN Stripe customer, so a
		// manager sees their own cards and nobody else's. They need them —
		// a workshop or extra day booked by a manager is charged to the card
		// entered at checkout, not to the payer's subscription method.
		echo '<details class="gg-booking-dashboard__fold gg-booking-dashboard__fold--cards">';
		echo '<summary class="gg-booking-dashboard__fold-summary">'
			. esc_html__( 'Payment methods', 'gather-grove-booking' )
			. '</summary>';
		echo '<div class="gg-booking-dashboard__fold-body">';
		$this->render_payment_methods( $client_id );
		echo '</div>';
		echo '</details>';

		foreach ( $memberships as $m ) {
			$interval_label = $interval_labels[ $m->billing_interval ] ?? esc_html( (string) $m->billing_interval );
			$is_cancelling  = ! empty( $m->cancelled_at ) && 'active' === $m->status;

			// 🔑 MONEY IS THE PAYER'S; MANAGEMENT IS SHARED (Co-Parent Flow,
			// Rob's call 2026-08-16). A household manager sees WHAT each child
			// is enrolled in — that is most of why they were given the portal
			// — but not the rate, nor the controls that change it. On a sliding
			// scale the rate is a number the family agreed privately with the
			// studio, often a hardship one; the whole promise of the scale is
			// that they never have to explain it to anyone.
			//
			// Asked PER MEMBERSHIP, not once per viewer: a linked adult can be
			// a non-payer for a child's plan and the payer of their own in the
			// same list.
			$pays_for_this = ClientService::pays_for( $client_id, (int) $m->member_client_id );

			echo '<div class="gg-booking-membership-card">';
			echo '<div class="gg-booking-membership-card__info">';
			echo '<strong>' . esc_html( (string) $m->package_name ) . '</strong>';

			// Name the member when it is not the viewer — a parent with two
			// children on two memberships otherwise sees two identical cards
			// and cannot tell which child's arrangement they are changing.
			if ( (int) $m->member_client_id !== $client_id && '' !== (string) $m->member_name ) {
				echo '<span class="gg-booking-membership-card__member">' . esc_html( (string) $m->member_name ) . '</span>';
			}

			echo '<span>' . esc_html( $interval_label ) . '</span>';

			if ( $m->sessions_monthly_allowance ) {
				echo '<span>' . esc_html( sprintf(
					/* translators: %d: number of sessions remaining */
					__( '%d sessions remaining this period', 'gather-grove-booking' ),
					(int) $m->sessions_remaining
				) ) . '</span>';
			} else {
				echo '<span>' . esc_html__( 'Unlimited sessions', 'gather-grove-booking' ) . '</span>';
			}

			$this->render_included_items( (int) $m->package_id );

			if ( $m->next_billing_date && ! $is_cancelling ) {
				echo '<span>' . esc_html( sprintf(
					/* translators: %s: next billing date */
					__( 'Next billing: %s', 'gather-grove-booking' ),
					wp_date( (string) get_option( 'date_format', 'F j, Y' ), strtotime( (string) $m->next_billing_date ) )
				) ) . '</span>';
			}

			if ( $is_cancelling ) {
				echo '<span class="gg-badge gg-badge--warning">'
					. esc_html__( 'Cancels at period end', 'gather-grove-booking' )
					. '</span>';
			}

			// Dunning honesty (pwyw spec §7a): a past_due membership stays on
			// the card with a warm, factual line — either "access continues
			// until X" (in grace) or "paused, comes straight back on payment"
			// (grace over / no grace). Hiding the card entirely read as "your
			// membership vanished" at the worst possible moment.
			if ( 'past_due' === (string) $m->status ) {
				$in_grace = ! empty( $m->grace_until ) && strtotime( (string) $m->grace_until . ' UTC' ) > time();
				if ( $in_grace ) {
					echo '<span class="gg-badge gg-badge--warning">' . esc_html( sprintf(
						/* translators: %s: date the grace window ends */
						__( 'Payment issue — access continues until %s', 'gather-grove-booking' ),
						wp_date( (string) get_option( 'date_format', 'F j, Y' ), strtotime( (string) $m->grace_until . ' UTC' ) )
					) ) . '</span>';
				} else {
					echo '<span class="gg-badge gg-badge--warning">'
						. esc_html__( 'Payment issue — booking paused until it clears', 'gather-grove-booking' )
						. '</span>';
				}
				echo '<span>' . esc_html__( 'Update your payment method below and everything comes straight back.', 'gather-grove-booking' ) . '</span>';
			}

			// Both of these state or change an amount, so both are the payer's
			// alone (see the $pays_for_this note above). A manager still sees
			// the plan name, the member it is for, the allowance and the
			// renewal date — everything needed to know where a child stands.
			if ( $pays_for_this ) {
				// How this membership is paid, and the control to change it
				// (1.76.0). Shown only when the package actually offers an
				// alternative — otherwise there is nothing to change and the
				// fold would be a dead end.
				$this->render_membership_billing_control( $m, $is_cancelling );

				// A sliding-scale membership also states its rate and offers
				// the in-band change control (pwyw spec §9: the member's own
				// portal always shows the number they are charged). No-op
				// otherwise.
				$this->render_membership_rate_control( $m, $is_cancelling );
			}

			// ⚠️ SAY WHY, rather than leaving a gap. A manager who simply finds
			// no billing controls reads the portal as broken and emails the
			// studio; naming the payer answers the question before it is asked.
			if ( ! $pays_for_this ) {
				$payer_name = ClientService::display_name(
					ClientService::household_payer_client_id( (int) $m->member_client_id )
				);

				echo '<span class="gg-booking-membership-card__billing-note">'
					. esc_html(
						'' !== $payer_name
							? sprintf(
								/* translators: %s: the household payer's name */
								__( 'Billing is handled by %s.', 'gather-grove-booking' ),
								$payer_name
							)
							: __( 'Billing is handled by the account holder.', 'gather-grove-booking' )
					)
					. '</span>';
			}

			echo '</div>';

			// Cancelling ends the payer's subscription, so it stays with the
			// payer even though a manager may cancel a BOOKING. The line the
			// Co-Parent Flow draws is: attendance is shared, the money
			// arrangement is not.
			if ( ! $is_cancelling && $pays_for_this ) {
				echo '<button class="gg-booking-btn gg-booking-btn--secondary gg-booking-cancel-membership" data-id="' . absint( $m->id ) . '">'
					. esc_html__( 'Cancel Membership', 'gather-grove-booking' )
					. '</button>';
			}

			echo '</div>';
		}

		echo '</section>';
	}

	/**
	 * Renders the cards on file, with controls to add, choose and remove
	 * (1.77.0).
	 *
	 * The gap this closes: the only place a card was ever captured was at
	 * membership purchase. A member on invoiced billing had no way to add one,
	 * so "switch to automatic payments" was a dead end — and a member whose
	 * card expired had to email the studio. Both are ordinary things people
	 * need to do without a human on the other end.
	 *
	 * Rendered even when there are no cards, because "no card on file" plus an
	 * Add button is the state that most needs saying out loud.
	 */
	private function render_payment_methods( int $client_id ): void {
		// Stripe.js only where it is actually needed (rule 4). Registered in
		// ElementorManager; enqueuing at render time still lands in the footer
		// alongside the core script, and the field is only built on click, so
		// load order cannot race.
		if ( '' !== (string) SettingsManager::get( 'payments.stripe_publishable_key', '' ) ) {
			wp_enqueue_script( 'stripe-js' );
		}

		$cards        = PaymentMethods::for_client( $client_id );
		$banks_on     = PaymentMethods::bank_payments_enabled();
		$pending_bank = $banks_on ? PaymentMethods::pending_bank_setups( $client_id ) : [];

		echo '<div class="gg-booking-payment-methods" data-gg-payment-methods'
			. ( $banks_on ? ' data-gg-bank-payments="1"' : '' ) . '>';
		echo '<span class="gg-booking-payment-methods__legend">' . esc_html__( 'Payment method', 'gather-grove-booking' ) . '</span>';

		if ( ! $cards && ! $pending_bank ) {
			echo '<p class="gg-booking-payment-methods__empty">'
				. esc_html__( 'No payment method on file. Add one if you would like memberships charged automatically.', 'gather-grove-booking' )
				. '</p>';
		} elseif ( $cards ) {
			echo '<ul class="gg-booking-payment-methods__list">';
			foreach ( $cards as $card ) {
				$is_bank = 'us_bank_account' === ( $card['type'] ?? 'card' );

				echo '<li class="gg-booking-payment-methods__item' . ( $card['is_default'] ? ' is-default' : '' ) . '">';

				echo '<span class="gg-booking-payment-methods__card">';
				echo esc_html( sprintf(
					/* translators: 1: card brand or bank name e.g. Visa, Chase, 2: last four digits */
					__( '%1$s ending %2$s', 'gather-grove-booking' ),
					$card['brand'],
					$card['last4']
				) );
				echo '</span>';

				// A bank account has no expiry date; printing the zeroed
				// card fields here would render a bogus "00/0000".
				if ( ! $is_bank ) {
					echo '<span class="gg-booking-payment-methods__exp">';
					echo esc_html( sprintf( '%02d/%04d', $card['exp_month'], $card['exp_year'] ) );
					echo '</span>';
				} else {
					echo '<span class="gg-badge">' . esc_html__( 'Bank', 'gather-grove-booking' ) . '</span>';
				}

				// Say an expired card is expired here, rather than letting the
				// member find out when a payment fails.
				if ( $card['is_expired'] ) {
					echo '<span class="gg-badge gg-badge--warning">' . esc_html__( 'Expired', 'gather-grove-booking' ) . '</span>';
				}

				if ( $card['is_default'] ) {
					echo '<span class="gg-badge">' . esc_html__( 'Default', 'gather-grove-booking' ) . '</span>';
				} else {
					echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm gg-booking-pm-default" data-pm="' . esc_attr( $card['id'] ) . '">'
						. esc_html( $is_bank
							? __( 'Use this account', 'gather-grove-booking' )
							: __( 'Use this card', 'gather-grove-booking' ) )
						. '</button>';
				}

				echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm gg-booking-pm-remove" data-pm="' . esc_attr( $card['id'] ) . '">'
					. esc_html__( 'Remove', 'gather-grove-booking' )
					. '</button>';

				echo '</li>';
			}
			echo '</ul>';
		}

		// A bank account waiting on micro-deposits is real but not yet
		// chargeable, so it is absent from for_client(). Saying nothing here
		// reads as "it didn't save" to the one member who most needs
		// reassurance — they typed their account numbers by hand and are now
		// waiting a day or two on something they cannot see.
		if ( $pending_bank ) {
			echo '<ul class="gg-booking-payment-methods__list gg-booking-payment-methods__list--pending">';
			foreach ( $pending_bank as $pending ) {
				echo '<li class="gg-booking-payment-methods__item is-pending">';
				echo '<span class="gg-booking-payment-methods__card">';
				echo esc_html(
					'' !== $pending['last4']
						? sprintf(
							/* translators: 1: bank name, 2: last four digits */
							__( '%1$s ending %2$s', 'gather-grove-booking' ),
							'' !== $pending['bank'] ? $pending['bank'] : __( 'Bank account', 'gather-grove-booking' ),
							$pending['last4']
						)
						: __( 'Bank account', 'gather-grove-booking' )
				);
				echo '</span>';
				echo '<span class="gg-badge gg-badge--warning">' . esc_html__( 'Awaiting verification', 'gather-grove-booking' ) . '</span>';
				echo '</li>';
			}
			echo '</ul>';

			echo '<p class="gg-booking-payment-methods__note">'
				. esc_html__( 'We have sent two small deposits to this account — they usually arrive within one to two business days. Stripe will email you to confirm the amounts, and the account is ready to use as soon as you do.', 'gather-grove-booking' )
				. '</p>';
		}

		echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm gg-booking-pm-add" data-pm-type="card">'
			. esc_html( $cards ? __( 'Add another card', 'gather-grove-booking' ) : __( 'Add a card', 'gather-grove-booking' ) )
			. '</button>';

		if ( $banks_on ) {
			echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm gg-booking-pm-add-bank" data-pm-type="us_bank_account">'
				. esc_html__( 'Add a bank account', 'gather-grove-booking' )
				. '</button>';

			echo '<p class="gg-booking-payment-methods__note">'
				. esc_html__( 'Paying by bank transfer costs us far less than a card, so it is the kindest way to pay us — and it costs you nothing either way.', 'gather-grove-booking' )
				. '</p>';
		}

		// The card field mounts here on demand — Stripe Elements is only built
		// when someone actually chooses to add a card, so a dashboard visit
		// costs no Stripe JS work.
		echo '<div class="gg-booking-payment-methods__form" hidden>';
		echo '<div class="gg-booking-payment-methods__card-element"></div>';
		echo '<div class="gg-booking-payment-methods__card-errors" role="alert"></div>';
		echo '<button type="button" class="gg-booking-btn gg-booking-btn--primary gg-booking-btn--sm gg-booking-pm-save">'
			. esc_html__( 'Save card', 'gather-grove-booking' )
			. '</button>';
		echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm gg-booking-pm-cancel">'
			. esc_html__( 'Cancel', 'gather-grove-booking' )
			. '</button>';
		echo '</div>';

		echo '<div class="gg-booking-payment-methods__feedback" aria-live="polite"></div>';
		echo '</div>';
	}

	/**
	 * Renders how a membership is paid, and a fold to change it (1.76.0).
	 *
	 * Two reasons this lives in the portal rather than only at checkout.
	 * First, "can I switch to monthly?" was previously answered by cancelling
	 * and re-subscribing, which loses the enrolment and any prepayment.
	 * Second, a member who has quietly been on invoices for months should be
	 * able to see that written down — how you pay is not a detail you should
	 * have to email someone to confirm.
	 *
	 * The current arrangement is always stated. The fold only appears when the
	 * package genuinely offers an alternative, so nobody opens it to find one
	 * disabled option.
	 *
	 * @param object $m             A gg_client_packages row joined to its package.
	 * @param bool   $is_cancelling Whether this membership is already winding down.
	 */
	private function render_membership_billing_control( object $m, bool $is_cancelling ): void {
		$package_id = (int) $m->package_id;

		$current_cadence    = PackageService::cadence_of_row( $m );
		$current_collection = (string) ( $m->collection_method ?? '' ) ?: BillingOptions::COLLECT_AUTOMATIC;

		// State the arrangement plainly, whether or not it can be changed.
		echo '<span class="gg-booking-membership-card__billing">';
		echo esc_html(
			BillingOptions::COLLECT_INVOICE === $current_collection
				? __( 'Paid by invoice — we email you each time', 'gather-grove-booking' )
				: __( 'Paid automatically from your card', 'gather-grove-booking' )
		);
		echo '</span>';

		if ( $is_cancelling ) {
			return;
		}

		$cadences    = BillingOptions::cadences_for( $package_id );
		$collections = BillingOptions::collection_methods_for( $package_id );

		if ( count( $cadences ) < 2 && count( $collections ) < 2 ) {
			return;
		}

		$base_amount = BillingOptions::convert(
			(float) $m->purchase_price,
			$current_cadence,
			BillingOptions::base_cadence( $package_id )
		);

		$currency = (string) ( $m->currency ?: SettingsManager::get( 'general.currency', 'USD' ) );

		echo '<details class="gg-booking-membership-card__billing-fold gg-booking-billing-options" data-id="' . absint( $m->id ) . '">';
		echo '<summary>' . esc_html__( 'Change how you pay', 'gather-grove-booking' ) . '</summary>';

		if ( count( $cadences ) > 1 ) {
			echo '<div class="gg-booking-billing-options__group">';
			echo '<span class="gg-booking-billing-options__legend">' . esc_html__( 'How often', 'gather-grove-booking' ) . '</span>';
			echo '<div class="gg-booking-billing-options__choices">';
			foreach ( $cadences as $cadence ) {
				$amount = BillingOptions::amount_for( $package_id, $base_amount, $cadence );
				printf(
					'<label class="gg-booking-billing-options__choice"><input type="radio" name="gg_billing_cadence_%1$d" value="%2$s" %3$s><span>%4$s — %5$s%6$s</span></label>',
					absint( $m->id ),
					esc_attr( $cadence ),
					checked( $cadence, $current_cadence, false ),
					esc_html( BillingOptions::cadence_label( $cadence ) ),
					esc_html( CurrencyHelper::format( $amount, $currency ) ),
					esc_html( BillingOptions::cadence_suffix( $cadence ) )
				);
			}
			echo '</div></div>';
		}

		if ( count( $collections ) > 1 ) {
			echo '<div class="gg-booking-billing-options__group">';
			echo '<span class="gg-booking-billing-options__legend">' . esc_html__( 'How', 'gather-grove-booking' ) . '</span>';
			echo '<div class="gg-booking-billing-options__choices">';
			foreach ( $collections as $method ) {
				printf(
					'<label class="gg-booking-billing-options__choice"><input type="radio" name="gg_billing_collection_%1$d" value="%2$s" %3$s><span>%4$s</span></label>',
					absint( $m->id ),
					esc_attr( $method ),
					checked( $method, $current_collection, false ),
					esc_html( BillingOptions::collection_label( $method ) )
				);
			}
			echo '</div></div>';
		}

		echo '<p class="gg-booking-billing-options__note">'
			. esc_html__( 'Changes start at your next payment. Nothing is charged today, and the period you have already paid for is not affected.', 'gather-grove-booking' )
			. '</p>';

		echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm gg-booking-save-billing-options" data-id="' . absint( $m->id ) . '">'
			. esc_html__( 'Save', 'gather-grove-booking' )
			. '</button>';
		echo '<div class="gg-booking-billing-options__feedback" aria-live="polite"></div>';

		echo '</details>';
	}

	/**
	 * Renders a sliding-scale membership's rate, any scheduled change, and
	 * the fold to change it (pwyw spec §3/§9).
	 *
	 * The rate is always STATED — the member is charged this amount, so
	 * hiding it is both untrustworthy and a support burden — and any pending
	 * change is announced with its date, or a family who changed their rate
	 * would see the old number until the invoice lands and reasonably
	 * conclude the change didn't save.
	 *
	 * The input works in the package's BASE cadence — the same terms the
	 * public band is expressed in — and the server converts to the member's
	 * own billing cadence. Inside the band this needs no approval (spec §13
	 * decision 1); below the floor stays a conversation, which is why the
	 * input's min is the effective floor.
	 *
	 * @param object $m             A gg_client_packages row joined to its package.
	 * @param bool   $is_cancelling Whether this membership is already winding down.
	 */
	private function render_membership_rate_control( object $m, bool $is_cancelling ): void {
		$package_id = (int) $m->package_id;

		if ( ! SlidingScale::is_enabled( $package_id ) ) {
			return;
		}

		$currency = (string) ( $m->currency ?: SettingsManager::get( 'general.currency', 'USD' ) );
		$cadence  = PackageService::cadence_of_row( $m );
		$suffix   = BillingOptions::cadence_suffix( $cadence );

		echo '<span class="gg-booking-membership-card__rate">' . esc_html( sprintf(
			/* translators: 1: amount, 2: billing-cadence suffix e.g. "/month" */
			__( 'Your rate: %1$s%2$s', 'gather-grove-booking' ),
			CurrencyHelper::format( (float) $m->purchase_price, $currency ),
			$suffix
		) ) . '</span>';

		$has_pending = isset( $m->pending_rate ) && null !== $m->pending_rate && '' !== (string) $m->pending_rate;

		if ( $has_pending ) {
			$when = ! empty( $m->pending_rate_effective )
				? wp_date( (string) get_option( 'date_format', 'F j, Y' ), strtotime( (string) $m->pending_rate_effective ) )
				: __( 'your next renewal', 'gather-grove-booking' );
			echo '<span class="gg-booking-membership-card__rate-pending">' . esc_html( sprintf(
				/* translators: 1: date or "your next renewal", 2: new amount, 3: current amount */
				__( 'Renews %1$s at %2$s (you changed this from %3$s).', 'gather-grove-booking' ),
				$when,
				CurrencyHelper::format( (float) $m->pending_rate, $currency ),
				CurrencyHelper::format( (float) $m->purchase_price, $currency )
			) ) . '</span>';
		}

		if ( $is_cancelling ) {
			return;
		}

		$config = SlidingScale::config( $package_id );

		// Current rate expressed in the band's own (base-cadence) terms, so
		// the pre-fill and the band the studio published line up.
		$base_rate = BillingOptions::convert(
			(float) $m->purchase_price,
			$cadence,
			BillingOptions::base_cadence( $package_id )
		);

		echo '<details class="gg-booking-membership-card__billing-fold gg-booking-rate-change" data-id="' . absint( $m->id ) . '">';
		echo '<summary>' . esc_html__( 'Change your rate', 'gather-grove-booking' ) . '</summary>';

		echo '<p class="gg-booking-billing-options__note">' . esc_html( SlidingScale::note( $package_id ) ) . '</p>';

		echo '<div class="gg-booking-billing-options__group">';
		echo '<span class="gg-booking-billing-options__legend">'
			. esc_html( sprintf(
				/* translators: %s: the band, e.g. "$500 – $800" */
				__( 'Sliding scale: %s', 'gather-grove-booking' ),
				SlidingScale::band_label( $package_id )
			) )
			. '</span>';
		printf(
			'<input type="number" class="gg-booking-rate-change__amount" inputmode="decimal" step="0.01" min="%1$s"%2$s value="%3$s" aria-label="%4$s">',
			esc_attr( number_format( SlidingScale::effective_min( $package_id ), 2, '.', '' ) ),
			$config['max'] > 0.0 ? ' max="' . esc_attr( number_format( $config['max'], 2, '.', '' ) ) . '"' : '',
			esc_attr( number_format( $base_rate, 2, '.', '' ) ),
			esc_attr__( 'Your rate', 'gather-grove-booking' )
		);
		echo '</div>';

		echo '<p class="gg-booking-billing-options__note">'
			. esc_html__( 'Your new rate starts at your next renewal. Nothing is charged today, and the period you have already paid for is not affected.', 'gather-grove-booking' )
			. '</p>';

		echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm gg-booking-save-rate" data-id="' . absint( $m->id ) . '">'
			. esc_html__( 'Save', 'gather-grove-booking' )
			. '</button>';
		echo '<div class="gg-booking-billing-options__feedback" aria-live="polite"></div>';

		echo '</details>';
	}

	/**
	 * Active, published waivers (gg_waiver_active = '1'), title-ordered. Fetched
	 * once in render() so the tab-visibility check and the panel renderer share
	 * one query.
	 *
	 * @return \WP_Post[]
	 */
	private function get_active_waivers(): array {
		return get_posts(
			[
				'post_type'        => 'ggrove_waiver',
				'post_status'      => 'publish',
				'numberposts'      => 50,
				'orderby'          => 'title',
				'order'            => 'ASC',
				'suppress_filters' => false,
				'meta_query'       => [
					[
						'key'   => 'gg_waiver_active',
						'value' => '1',
					],
				],
			]
		);
	}

	/**
	 * Renders the "Waivers" tab panel (hidden until its tab is clicked) — lists
	 * every active studio waiver with the client's signing status and a button
	 * that opens the waiver in a modal to review + sign (via the existing
	 * GET /waivers/{id} + POST /waivers/{id}/sign endpoints, wired in
	 * gather-grove-booking-core.js). Reuses the booking-card surface so the
	 * existing Booking Cards / Status Badges / Buttons Style controls all apply.
	 *
	 * ⚠ **Household-scoped, not viewer-scoped.** Waiver state is per-client
	 * (rule 73), and on a Family Accounts site the person who must be covered is
	 * usually a DEPENDENT — a client row with `user_id` NULL by design (§8.4) —
	 * while the GUARDIAN is the one signed in. Asking `has_valid_signature()`
	 * about the viewer alone showed a payer their own status and **none of their
	 * children's**, which for a per-child agreement is the entire feature. That
	 * is the rule-1.77.0 blind spot the Documents fold, memberships, upcoming,
	 * enrollments and the purchase gate were each fixed for in turn; this panel
	 * was the one portal surface still carrying it.
	 *
	 * Unlike those, the fix is NOT a widened WHERE clause — this panel asks a
	 * service per waiver rather than running a query — so it loops the household
	 * roster and asks once per member, naming anyone who is not the viewer.
	 *
	 * The server half needed no change: `WaiversController::sign()` has always
	 * accepted `book_for_client_id` and authorised it through
	 * `ClientService::can_manage()`. This is the 1.81.1 shape (server correct,
	 * display gate wrong), not the 1.83.0 shape (both wrong) — do not reuse that
	 * diagnosis here.
	 *
	 * @param \WP_Post[] $waivers Pre-fetched active waivers (see get_active_waivers()).
	 */
	private function render_waivers_panel( int $client_id, array $waivers ): void {
		if ( $client_id <= 0 || empty( $waivers ) ) {
			return;
		}

		$date_format = (string) get_option( 'date_format', 'F j, Y' );

		// Group by PERSON, not by waiver. The list is a household's paperwork,
		// and a family reads it as "what does each of my children still owe" —
		// so the person is the heading and their agreements sit under it. Read
		// the other way round (a flat waiver x member list, which this was) the
		// same six rows are six near-identical cards distinguished only by a
		// small name chip, and the guardian's own rows carried no chip at all
		// because `render_member_badge()` suppresses the viewer's own name.
		// "No name" silently meaning "yours" is not something anyone can be
		// expected to infer, and families duly did not.
		$groups = [];
		foreach ( $this->waiver_subjects( $client_id ) as $member ) {
			$member_id = (int) $member->member_client_id;
			$relevant  = $this->relevant_waiver_ids( $member_id );

			// Only waivers that actually concern this member. A class-bound
			// waiver shown to someone who never booked that class invents an
			// obligation the booking gate would never raise. Same reader the
			// gate and the compliance screen use, so they cannot disagree.
			$rows = array_values(
				array_filter(
					$waivers,
					static fn ( $waiver ): bool => in_array( (int) $waiver->ID, $relevant, true )
				)
			);

			if ( [] !== $rows ) {
				$groups[] = [
					'member'  => $member,
					'waivers' => $rows,
				];
			}
		}

		if ( [] === $groups ) {
			return;
		}

		// Headings earn their place only when there is more than one person to
		// tell apart. A solo client — every client on a site not using family
		// accounts — gets exactly the list they got before, with no "You"
		// heading over a list that could not be about anybody else.
		$show_headings = count( $groups ) > 1;

		echo '<div class="gg-booking-dashboard__panel gg-booking-dashboard__panel--hidden gg-booking-dashboard__waivers" id="gg-booking-panel-waivers">';
		echo '<p class="gg-booking-dashboard__waivers-intro">';
		echo esc_html__( 'Review and sign your waivers. Signing ahead means a smoother checkout when you book.', 'gather-grove-booking' );
		if ( $show_headings ) {
			echo ' ' . esc_html__( 'Each person taking part has their own — sign for each of them below.', 'gather-grove-booking' );
		}
		echo '</p>';

		foreach ( $groups as $group ) {
			$member    = $group['member'];
			$member_id = (int) $member->member_client_id;

			if ( $show_headings ) {
				echo '<h3 class="gg-booking-dashboard__waiver-group-title">'
					. esc_html( $this->waiver_group_label( $member, $client_id ) )
					. '</h3>';
			}

			foreach ( $group['waivers'] as $waiver ) {
				$waiver_id = (int) $waiver->ID;

				$version = (string) get_post_meta( $waiver_id, 'gg_waiver_version', true );
				// One fetch: the row is displayed below AND judged here — the
				// verdict used to refetch the same row through the gate helper.
				$sig       = WaiverSignature::find_latest( $member_id, $waiver_id );
				$is_valid  = WaiverService::has_valid_signature_row( $sig, $waiver_id );

				echo '<div class="gg-booking-dashboard__booking-card gg-booking-dashboard__waiver-card" data-waiver-id="' . esc_attr( (string) $waiver_id ) . '">';
				echo '<div class="gg-booking-dashboard__booking-meta">';
				echo '<strong>' . esc_html( (string) $waiver->post_title ) . '</strong>';
				// No per-card name chip here: the group heading above already
				// names the person, and repeating it on every card is the
				// clutter the grouping exists to remove. Where there is no
				// heading there is only one person, so there is nothing to
				// disambiguate either.
				echo '<br />';

				if ( $is_valid ) {
					$signed_text = esc_html__( 'Signed', 'gather-grove-booking' );
					if ( $sig && ! empty( $sig->signed_at ) ) {
						try {
							$local       = DateTimeHelper::to_local( DateTimeHelper::from_db( (string) $sig->signed_at ), DateTimeHelper::get_site_timezone() );
							$signed_text = sprintf(
								/* translators: %s: date the waiver was signed */
								__( 'Signed %s', 'gather-grove-booking' ),
								$local->format( $date_format )
							);
						} catch ( \Throwable $e ) {
							// Fall back to the bare "Signed" label.
							$signed_text = esc_html__( 'Signed', 'gather-grove-booking' );
						}
					}
					echo '<span class="gg-badge gg-badge--success gg-booking-waiver-status">' . esc_html( $signed_text ) . '</span>';
				} else {
					// Not valid: never signed, the version changed, or it expired.
					$needs_text = null !== $sig
						? esc_html__( 'Update required', 'gather-grove-booking' )
						: esc_html__( 'Not signed', 'gather-grove-booking' );
					echo '<span class="gg-badge gg-badge--warning gg-booking-waiver-status">' . esc_html( $needs_text ) . '</span>';
				}

				echo '</div>';

				echo '<div class="gg-booking-dashboard__booking-actions">';
				$btn_label = $is_valid
					? esc_html__( 'View / Re-sign', 'gather-grove-booking' )
					: esc_html__( 'Review & Sign', 'gather-grove-booking' );

				// A waiver whose content is a form is signed by completing that
				// form, so the action is a LINK to it rather than the inline
				// signature modal — and the link is addressed to THIS member, so
				// the submission names the person it is about instead of relying
				// on a typed name. This is the surface that makes per-member form
				// links reachable by a family; without it they are a mechanism
				// with no front door.
				$form_url = WaiverService::signing_url_for( $waiver_id, $member_id );

				if ( '' !== $form_url ) {
					echo '<a class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm gg-booking-waiver-form-link"'
						. ' href="' . esc_url( $form_url ) . '"'
						. ' data-waiver-id="' . esc_attr( (string) $waiver_id ) . '"'
						. ' data-client-id="' . esc_attr( (string) $member_id ) . '">'
						. esc_html( $btn_label )
						. '</a>';
				} else {
					// data-client-id names WHO this signature is for. The JS forwards it
					// as book_for_client_id; the server re-authorises it through
					// can_manage() and never trusts it on its own.
					echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm gg-booking-sign-waiver-btn"'
						. ' data-waiver-id="' . esc_attr( (string) $waiver_id ) . '"'
						. ' data-client-id="' . esc_attr( (string) $member_id ) . '"'
						. ' data-version="' . esc_attr( $version ) . '">'
						. esc_html( $btn_label )
						. '</button>';
				}
				echo '</div>';

				echo '</div>';
			}
		}

		echo '</div>'; // gg-booking-dashboard__panel (waivers)
	}

	/**
	 * The heading over one person's waivers.
	 *
	 * The viewer is named AND marked, rather than left unnamed as
	 * {@see render_member_badge()} leaves them. That suppression is right on a
	 * booking row, where an unmarked row plainly belongs to whoever is reading
	 * it — but on a list of agreements each of which is *about* a specific
	 * person, an unlabelled group is the one thing a reader cannot resolve, and
	 * it is exactly the group they are least likely to guess is theirs.
	 *
	 * A client row with no name on it falls back to the bare marker rather than
	 * rendering an empty heading; imported rows and dependents added in a hurry
	 * both turn up nameless.
	 */
	private function waiver_group_label( object $member, int $client_id ): string {
		$name      = trim( (string) ( $member->member_name ?? '' ) );
		$member_id = (int) ( $member->member_client_id ?? 0 );

		if ( $member_id !== $client_id ) {
			return '' !== $name ? $name : __( 'Household member', 'gather-grove-booking' );
		}

		if ( '' === $name ) {
			return __( 'You', 'gather-grove-booking' );
		}

		return sprintf(
			/* translators: %s: the signed-in member's own name. Marks which group of waivers is theirs. */
			__( '%s (you)', 'gather-grove-booking' ),
			$name
		);
	}

	/**
	 * The people whose waiver status this viewer is entitled to see and act on:
	 * themselves plus any household dependents. Shaped like the `mc.*` columns
	 * the other household sections select so {@see render_member_badge()} works
	 * unchanged.
	 *
	 * The viewer is always first and always present, so a solo client (or a site
	 * with Family Accounts switched off) renders exactly one row per waiver —
	 * byte-identical to the pre-household behaviour.
	 *
	 * Dependents are included even when household mode is disabled at the
	 * setting level: the rows exist either way, and hiding a child's outstanding
	 * agreement from the only person who can sign it is the failure this whole
	 * change is about. The SIGN action is separately gated server-side by
	 * `ClientService::household_enabled()` + `can_manage()`, which is where that
	 * policy belongs.
	 *
	 * @return list<object> Rows with `member_client_id` + `member_name`.
	 */
	/**
	 * Does anyone in this household have a waiver worth showing? Drives tab
	 * visibility. Shares the same per-render memo the panel uses, so asking
	 * here costs the panel nothing later.
	 */
	private function household_has_relevant_waiver( int $client_id ): bool {
		foreach ( $this->waiver_subjects( $client_id ) as $member ) {
			if ( [] !== $this->relevant_waiver_ids( (int) $member->member_client_id ) ) {
				return true;
			}
		}

		return false;
	}

	private function relevant_waiver_ids( int $member_id ): array {
		// Memoised per render: the panel asks once per waiver per household
		// member, and each answer costs a subject lookup plus a booking probe.
		// A four-waiver, three-member household would otherwise run this twelve
		// times for three distinct answers.
		if ( ! isset( $this->relevant_waivers_cache[ $member_id ] ) ) {
			$this->relevant_waivers_cache[ $member_id ] = WaiverComplianceService::waivers_relevant_to( $member_id );
		}

		return $this->relevant_waivers_cache[ $member_id ];
	}

	/**
	 * @return list<object> Rows with `member_client_id` + `member_name`.
	 */
	private function waiver_subjects( int $client_id ): array {
		global $wpdb;

		// Fourth reader of the household rule until 1.121.0 — the Waivers tab
		// must list exactly the people the viewer can sign for, which is the
		// resolver's set by definition. Viewer sorts first (1.117.0 groups by
		// person and marks the viewer's own group "(you)").
		$scope = $this->household_scope( $client_id );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id AS member_client_id, name AS member_name
				FROM %i
				WHERE FIND_IN_SET( id, %s )
				ORDER BY ( id = %d ) DESC, name ASC',
				DbTables::clients(),
				$scope,
				$client_id
			)
		);

		if ( ! is_array( $rows ) || [] === $rows ) {
			// Never render an empty panel because a lookup failed — fall back to
			// the viewer alone, which is the pre-change behaviour.
			return [
				(object) [
					'member_client_id' => $client_id,
					'member_name'      => '',
				],
			];
		}

		return $rows;
	}

	// ---------------------------------------------------------------------------
	
	// ---------------------------------------------------------------------------

	/**
	 * The Household management panel: the family's home base. A managed member
	 * (one whose row carries a household_parent_id) sees a "managed by" banner —
	 * households are one level deep, so a member never manages anyone. Otherwise
	 * the viewer is a payer (or a solo client who can become one): roster +
	 * add/remove/rename + each member's upcoming bookings, with a friendly empty
	 * state offering to add the first member. Mutations run through the
	 * HouseholdController REST endpoints, driven by the dashboard JS.
	 */
	private function render_household_panel( int $client_id, bool $as_fold = false ): void {
		$this->panel_open( 'gg-booking-panel-household', $as_fold, __( 'Household', 'gather-grove-booking' ), 'gg-booking-dashboard__household' );

		$payer_id = ClientService::household_parent_of( $client_id );
		if ( $payer_id > 0 ) {
			// The viewer belongs to someone else's household.
			//
			// ⚠️ This branch used to say "Your account is managed by X" — which
			// stopped being true in 1.121.0, when the payer's reach narrowed to
			// the household's children. A linked adult's own bookings, waivers
			// and documents are their own; the payer sees none of them.
			$this->render_household_member_view( $client_id, $payer_id );
			echo '</div>'; // panel
			return;
		}

		echo '<p class="gg-booking-household__intro">'
			. esc_html__( 'Add the people you book for — children and dependents without their own login, or adults who have an account. You can then book classes and appointments for them.', 'gather-grove-booking' )
			. '</p>';

		$members = ClientService::household_members( $client_id );

		echo '<div class="gg-booking-household__roster">';
		if ( empty( $members ) ) {
			echo '<p class="gg-booking-dashboard__empty gg-booking-household__empty">'
				. esc_html__( 'You haven\'t added any family or household members yet.', 'gather-grove-booking' )
				. '</p>';
		} else {
			foreach ( $members as $member ) {
				$this->render_household_member_card( $member );
			}
		}
		echo '</div>';

		$this->render_household_invites_section( ClientService::list_pending_invites( $client_id ) );

		$this->render_household_add_control();

		$this->panel_close( $as_fold );
	}

	/**
	 * What a household MEMBER sees on the Household panel (1.121.0).
	 *
	 * Two shapes, because there are now two kinds of member:
	 *
	 * - **A manager** — told plainly which children they look after, and who
	 *   else looks after them. Rob's call: a co-parent needs to know the other
	 *   co-parents exist, or they cannot tell whether someone already signed a
	 *   waiver or booked Tuesday, and the coordination this feature exists to
	 *   remove comes straight back as a phone call to the studio.
	 * - **A linked adult with no grant** — told they are part of the household
	 *   and nothing more, because nothing more is true of them.
	 *
	 * 🔑 **Names only, in both cases.** No email, no contact details, no link
	 * through to another person. Seeing that someone exists is not the same as
	 * seeing their record, and the whole peer model rests on that line.
	 */
	private function render_household_member_view( int $client_id, int $payer_id ): void {
		$is_manager = ClientService::is_household_manager( $client_id );
		$payer_name = ClientService::display_name( $payer_id );

		echo '<div class="gg-booking-household__managed-by">';

		if ( ! $is_manager ) {
			$is_supported = ClientService::is_supported_adult( $client_id );

			echo '<p>' . esc_html(
				'' !== $payer_name
					? sprintf(
						/* translators: %s: the household payer's name */
						__( 'You are part of %s\'s household. Your own classes and agreements stay private to you.', 'gather-grove-booking' ),
						$payer_name
					)
					: __( 'You are part of a household. Your own classes and agreements stay private to you.', 'gather-grove-booking' )
			) . '</p>';

			$this->render_household_support_control( $client_id, $is_supported );

			echo '</div>';
			return;
		}

		// The children this manager may act for — the resolver's own answer,
		// minus themselves, so the list can never claim more than the gate
		// allows.
		$children = [];
		foreach ( ClientService::manageable_client_ids( $client_id ) as $managed_id ) {
			if ( $managed_id === $client_id ) {
				continue;
			}
			$name = ClientService::display_name( $managed_id );
			if ( '' !== $name ) {
				$children[] = $name;
			}
		}

		echo '<p class="gg-booking-household__caring-for">' . esc_html(
			$children
				? sprintf(
					/* translators: %s: comma-separated list of children's names */
					__( 'You can book, cancel and sign for %s.', 'gather-grove-booking' ),
					implode( ', ', $children )
				)
				: __( 'You have been added to this household, but there are no children on it yet.', 'gather-grove-booking' )
		) . '</p>';

		$caregivers = ClientService::household_caregivers( $client_id, $client_id );
		if ( count( $caregivers ) > 1 ) {
			echo '<p class="gg-booking-household__caregivers-title">'
				. esc_html__( 'Also looking after them', 'gather-grove-booking' )
				. '</p>';
			echo '<ul class="gg-booking-household__caregivers">';
			foreach ( $caregivers as $caregiver ) {
				if ( $caregiver['is_you'] ) {
					continue;
				}
				echo '<li class="gg-booking-household__caregiver">';
				echo esc_html( $caregiver['name'] );
				if ( $caregiver['is_payer'] ) {
					echo ' <span class="gg-badge gg-booking-household__caregiver-role">'
						. esc_html__( 'Handles billing', 'gather-grove-booking' )
						. '</span>';
				}
				echo '</li>';
			}
			echo '</ul>';
		}

		echo '<p class="gg-booking-household__caregivers-note">'
			. esc_html__( 'Billing and membership rates are handled by whoever pays, and are not shown here.', 'gather-grove-booking' )
			. '</p>';

		echo '</div>';
	}

	/**
	 * Renders the "Pending invitations" section (adults invited by email who
	 * haven't accepted yet). The section is `hidden` when empty so the panel
	 * stays clean; the JS reveals it on the first invite sent.
	 *
	 * @param array<int, array<string,mixed>> $invites From ClientService::list_pending_invites().
	 */
	private function render_household_invites_section( array $invites, bool $preview = false ): void {
		$hidden = ( empty( $invites ) && ! $preview ) ? ' hidden' : '';
		echo wp_kses( '<div class="gg-booking-household__invites"' . $hidden . '>', \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
		echo '<h4 class="gg-booking-household__invites-title">' . esc_html__( 'Pending invitations', 'gather-grove-booking' ) . '</h4>';
		echo '<ul class="gg-booking-household__invite-list">';
		foreach ( $invites as $invite ) {
			$this->render_household_invite_row( $invite );
		}
		echo '</ul>';
		echo '</div>';
	}

	/**
	 * One pending-invite row: invited email/name + resend/cancel actions.
	 *
	 * @param array<string,mixed> $invite
	 */
	private function render_household_invite_row( array $invite ): void {
		$id    = (int) ( $invite['id'] ?? 0 );
		$email = (string) ( $invite['email'] ?? '' );
		$name  = (string) ( $invite['invited_name'] ?? '' );
		$label = '' !== $name ? $name : $email;

		echo '<li class="gg-booking-household__invite" data-invite-id="' . esc_attr( (string) $id ) . '">';
		echo '<div class="gg-booking-household__invite-id">';
		echo '<strong class="gg-booking-household__invite-name">' . esc_html( $label ) . '</strong>';
		if ( '' !== $name && $email !== $name ) {
			echo '<span class="gg-booking-household__invite-email">' . esc_html( $email ) . '</span>';
		}
		echo '<span class="gg-badge gg-booking-household__invite-badge">' . esc_html__( 'Invited', 'gather-grove-booking' ) . '</span>';
		echo '</div>';
		echo '<div class="gg-booking-household__invite-actions">';
		echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm gg-booking-household__invite-resend" data-invite-id="' . esc_attr( (string) $id ) . '">'
			. esc_html__( 'Resend', 'gather-grove-booking' ) . '</button>';
		echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm gg-booking-household__invite-cancel" data-invite-id="' . esc_attr( (string) $id ) . '">'
			. esc_html__( 'Cancel', 'gather-grove-booking' ) . '</button>';
		echo '<span class="gg-booking-household__invite-feedback" role="alert" aria-live="polite"></span>';
		echo '</div>';
		echo '</li>';
	}

	/**
	 * The supported-adult consent control, shown on a linked adult's OWN
	 * Household panel (1.168.0, spec §12).
	 *
	 * 🔑 This is the only self-serve place the flag can be set, and it is
	 * deliberately on the page belonging to the person it is about. The payer's
	 * roster shows the same fact with no control beside it — an adult's agency
	 * is not a setting another adult gets to toggle.
	 *
	 * When it is ON, the people who can act are named. "Someone can book for
	 * you" is not a fact anybody should have to accept in the abstract, and the
	 * list is exactly `household_caregivers()` — the same resolver the gate
	 * uses, so the names can never overstate the access.
	 */
	private function render_household_support_control( int $client_id, bool $is_supported ): void {
		echo '<div class="gg-booking-household__support" data-supported="' . ( $is_supported ? '1' : '0' ) . '">';

		if ( $is_supported ) {
			$names = [];
			foreach ( ClientService::household_caregivers( $client_id, $client_id ) as $caregiver ) {
				if ( ! empty( $caregiver['is_you'] ) ) {
					continue;
				}
				if ( '' !== (string) $caregiver['name'] ) {
					$names[] = (string) $caregiver['name'];
				}
			}

			echo '<p class="gg-booking-household__support-state">' . esc_html(
				$names
					? sprintf(
						/* translators: %s: comma-separated list of caregiver names */
						__( '%s can book classes and appointments for you.', 'gather-grove-booking' ),
						implode( ', ', $names )
					)
					: __( 'The adults in your household can book classes and appointments for you.', 'gather-grove-booking' )
			) . '</p>';
		} else {
			echo '<p class="gg-booking-household__support-state">'
				. esc_html__( 'Right now you book for yourself. If you would like the adults in your household to be able to book for you, you can turn that on here — and turn it off again whenever you want.', 'gather-grove-booking' )
				. '</p>';
		}

		echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm gg-booking-household__support-toggle"'
			. ' data-supported="' . ( $is_supported ? '1' : '0' ) . '"'
			. ' aria-pressed="' . ( $is_supported ? 'true' : 'false' ) . '">'
			. esc_html(
				$is_supported
					? __( 'Stop letting them book for me', 'gather-grove-booking' )
					: __( 'Let my household book for me', 'gather-grove-booking' )
			)
			. '</button>';
		echo '<span class="gg-booking-household__support-feedback" role="alert" aria-live="polite"></span>';

		echo '</div>';
	}

	/**
	 * One roster row: name + type badge + rename/remove actions + the member's
	 * upcoming bookings.
	 *
	 * @param array{client_id:int, name:string, is_dependent:bool} $member
	 * @param bool $preview True in the editor canvas — renders a static sample
	 *                      booking line instead of querying the database.
	 */
	private function render_household_member_card( array $member, bool $preview = false ): void {
		$member_id    = (int) $member['client_id'];
		$is_dependent = ! empty( $member['is_dependent'] );
		$name         = (string) $member['name'];

		echo '<div class="gg-booking-dashboard__booking-card gg-booking-household__member" data-member-id="' . esc_attr( (string) $member_id ) . '" data-is-dependent="' . ( $is_dependent ? '1' : '0' ) . '">';

		echo '<div class="gg-booking-household__member-head">';
		echo '<div class="gg-booking-household__member-id">';
		echo '<strong class="gg-booking-household__member-name">' . esc_html( $name ) . '</strong>';
		$is_manager  = ! $is_dependent && ! empty( $member['is_manager'] );
		$badge_label = $is_dependent
			? esc_html__( 'Dependent', 'gather-grove-booking' )
			: esc_html__( 'Linked account', 'gather-grove-booking' );
		echo wp_kses( '<span class="gg-badge gg-booking-household__member-type">' . $badge_label . '</span>', \GatherGrove\Booking\Utilities\WidgetKses::allowed() );

		// Co-Parent Flow (1.121.0): a second badge, not a replacement for the
		// first — "Linked account" says how they joined, "Can manage children"
		// says what they may do, and they are genuinely different facts.
		if ( $is_manager ) {
			echo wp_kses(
				'<span class="gg-badge gg-badge--success gg-booking-household__member-manager">'
					. esc_html__( 'Can manage children', 'gather-grove-booking' )
					. '</span>',
				\GatherGrove\Booking\Utilities\WidgetKses::allowed()
			);
		}

		// Supported adults (1.168.0): a third badge, and the one that answers
		// "why can't I book for them?" without the payer having to discover it
		// at the 403. Read-only here BY DESIGN — the payer never grants this,
		// so there is no control beside it, only the fact.
		$is_supported = ! $is_dependent && ! empty( $member['is_supported'] );
		if ( $is_supported ) {
			echo wp_kses(
				'<span class="gg-badge gg-badge--success gg-booking-household__member-supported">'
					. esc_html__( 'You book for them', 'gather-grove-booking' )
					. '</span>',
				\GatherGrove\Booking\Utilities\WidgetKses::allowed()
			);
		}
		echo '</div>'; // member-id

		echo '<div class="gg-booking-household__member-actions">';
		if ( $is_dependent ) {
			echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm gg-booking-household__rename" data-member-id="' . esc_attr( (string) $member_id ) . '">'
				. esc_html__( 'Rename', 'gather-grove-booking' ) . '</button>';

			// Date of birth (1.83.0). Labelled with what is actually on file so
			// the roster shows at a glance which children still need one — the
			// studio's real question when it asks families to fill these in.
			$dob = (string) ( $member['date_of_birth'] ?? '' );
			echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm gg-booking-household__dob" data-member-id="' . esc_attr( (string) $member_id ) . '" data-dob="' . esc_attr( $dob ) . '">'
				. esc_html(
					'' === $dob
						? __( 'Add date of birth', 'gather-grove-booking' )
						: sprintf(
							/* translators: %s: the member's date of birth, already formatted */
							__( 'Born %s', 'gather-grove-booking' ),
							date_i18n( (string) get_option( 'date_format' ), (int) strtotime( $dob ) )
						)
				)
				. '</button>';
		}
		// The grant/revoke control, offered only for a linked ADULT — a
		// dependent has no login by design (§8.4), so there is nobody for the
		// permission to belong to. Copy names the effect rather than the flag:
		// "Can manage children" is what the payer is deciding, and it says out
		// loud that this does not extend to the other adults.
		if ( ! $is_dependent ) {
			echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm gg-booking-household__manager"'
				. ' data-member-id="' . esc_attr( (string) $member_id ) . '"'
				. ' data-member-name="' . esc_attr( $name ) . '"'
				. ' data-can-manage="' . ( $is_manager ? '1' : '0' ) . '"'
				. ' aria-pressed="' . ( $is_manager ? 'true' : 'false' ) . '">'
				. esc_html(
					$is_manager
						? __( 'Remove child access', 'gather-grove-booking' )
						: __( 'Let them manage children', 'gather-grove-booking' )
				)
				. '</button>';
		}

		echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm gg-booking-household__remove" data-member-id="' . esc_attr( (string) $member_id ) . '" data-member-name="' . esc_attr( $name ) . '">'
			. esc_html__( 'Remove', 'gather-grove-booking' ) . '</button>';
		echo '</div>'; // member-actions

		echo '</div>'; // member-head

		// The explanation the 403 used to deliver. A linked adult who has not
		// agreed to be booked for is in the household but is not a booking
		// target, and the payer needs to know that HERE — on the roster where
		// they added them — rather than at the checkout that turns them down.
		if ( ! $is_dependent && ! $is_supported && ! $is_manager ) {
			echo '<p class="gg-booking-household__member-note">'
				. esc_html(
					sprintf(
						/* translators: 1: the household member's name, 2: the studio with its determiner (e.g. "the studio"), or its name alone when the studio is a name (e.g. "Alana") */
						__( '%1$s has their own account, so they book for themselves. If they would like you to book for them, they can turn that on in the Household section of their account — or ask %2$s to set it up.', 'gather-grove-booking' ),
						'' !== $name ? $name : __( 'This person', 'gather-grove-booking' ),
						LabelHelper::studio_ref( 'the' )
					)
				)
				. '</p>';
		}

		echo '<div class="gg-booking-household__member-bookings">';
		if ( $preview ) {
			echo '<ul class="gg-booking-household__member-list"><li class="gg-booking-household__member-booking">'
				. '<span class="gg-booking-household__member-class">Sunrise Flow</span> '
				. '<span class="gg-booking-household__member-when">' . esc_html__( 'Tomorrow · 9:00 am', 'gather-grove-booking' ) . '</span>'
				. '</li></ul>';
		} else {
			$this->render_member_upcoming_compact( $member_id );
		}
		echo '</div>';

		echo '</div>'; // member card
	}

	/**
	 * A compact list of a member's upcoming confirmed bookings (capped). Mirrors
	 * the render_upcoming_section query, scoped to one member's client_id.
	 */
	private function render_member_upcoming_compact( int $member_client_id ): void {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT s.start_datetime, p.post_title AS class_name
				FROM %i b
				INNER JOIN %i s ON b.session_id = s.id
				INNER JOIN {$wpdb->posts} p ON s.class_id = p.ID
				WHERE b.client_id = %d
				AND b.status = %s
				AND s.start_datetime > %s
				ORDER BY s.start_datetime ASC
				LIMIT %d",
				DbTables::bookings(),
				DbTables::sessions(),
				$member_client_id,
				'confirmed',
				current_time( 'mysql', true ),
				3
			)
		);

		if ( empty( $rows ) ) {
			echo '<p class="gg-booking-household__member-empty">' . esc_html__( 'No upcoming bookings.', 'gather-grove-booking' ) . '</p>';
			return;
		}

		$date_format = (string) get_option( 'date_format', 'F j, Y' );
		$time_format = (string) get_option( 'time_format', 'g:i a' );

		echo '<ul class="gg-booking-household__member-list">';
		foreach ( $rows as $row ) {
			$when = '';
			try {
				$local = DateTimeHelper::to_local( DateTimeHelper::from_db( (string) $row->start_datetime ), DateTimeHelper::get_site_timezone() );
				$when  = $local->format( $date_format . ' · ' . $time_format );
			} catch ( \Throwable $e ) {
				$when = '';
			}
			echo '<li class="gg-booking-household__member-booking">';
			echo '<span class="gg-booking-household__member-class">' . esc_html( (string) $row->class_name ) . '</span>';
			if ( '' !== $when ) {
				echo ' <span class="gg-booking-household__member-when">' . esc_html( $when ) . '</span>';
			}
			echo '</li>';
		}
		echo '</ul>';
	}

	/**
	 * The "+ Add a family member" inline control (dashboard scope). Mirrors the
	 * booking-form member-add form (name [+ DOB] → dependent, or email → link an
	 * adult), wired by the dashboard household JS to the HouseholdController.
	 */
	private function render_household_add_control(): void {
		echo '<div class="gg-booking-household__add">';
		echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-household__add-toggle" aria-expanded="false">'
			. esc_html__( '+ Add a family member', 'gather-grove-booking' ) . '</button>';

		echo '<div class="gg-booking-household__add-form" hidden>';

		echo '<div class="gg-booking-household__add-row">';
		echo '<label class="gg-booking-household__add-label" for="gg-booking-household-add-name">' . esc_html__( 'Name', 'gather-grove-booking' ) . '</label>';
		echo '<input type="text" id="gg-booking-household-add-name" class="gg-booking-household__add-name" autocomplete="off" />';
		echo '</div>';

		echo '<div class="gg-booking-household__add-row">';
		echo '<label class="gg-booking-household__add-label" for="gg-booking-household-add-dob">' . esc_html__( 'Date of birth (optional)', 'gather-grove-booking' ) . '</label>';
		echo '<input type="date" id="gg-booking-household-add-dob" class="gg-booking-household__add-dob" />';
		echo '</div>';

		echo '<p class="gg-booking-household__add-or">' . esc_html__( '…or invite an adult by email — we’ll send them a link to join (they accept by signing in):', 'gather-grove-booking' ) . '</p>';

		echo '<div class="gg-booking-household__add-row">';
		echo '<label class="gg-booking-household__add-label" for="gg-booking-household-add-email">' . esc_html__( 'Their email', 'gather-grove-booking' ) . '</label>';
		echo '<input type="email" id="gg-booking-household-add-email" class="gg-booking-household__add-email" autocomplete="off" />';
		echo '</div>';

		echo '<div class="gg-booking-household__add-actions">';
		echo '<button type="button" class="gg-booking-btn gg-booking-btn--primary gg-booking-btn--sm gg-booking-household__add-save">'
			. esc_html__( 'Add member', 'gather-grove-booking' ) . '</button>';
		echo '<span class="gg-booking-household__add-feedback" role="alert" aria-live="polite"></span>';
		echo '</div>';

		echo '</div>'; // add-form
		echo '</div>'; // add
	}

	/**
	 * Renders the "Gift Card" redeem panel (Gift Cards arc — Phase 2). A code
	 * input + redeem button that POSTs to /gift-cards/redeem (ungated) and
	 * credits the card's value to the client's studio balance, plus the
	 * client's current balance for context. The JS (bindGiftCardRedeem in
	 * gather-grove-booking-core.js) drives the submit + success/error feedback.
	 *
	 * @param int $client_id gg_clients.id of the logged-in viewer.
	 */
	private function render_gift_card_redeem_panel( int $client_id ): void {
		$balance = BalanceService::get_balance( $client_id );

		echo '<div class="gg-booking-dashboard__panel gg-booking-dashboard__panel--hidden gg-booking-dashboard__gift-card" id="gg-booking-panel-gift-card">';
		echo '<h3 class="gg-booking-dashboard__section-title">' . esc_html__( 'Redeem a Gift Card', 'gather-grove-booking' ) . '</h3>';

		echo '<p class="gg-booking-gift-card-redeem__balance">'
			. esc_html__( 'Current account balance:', 'gather-grove-booking' )
			. ' <strong>' . esc_html( CurrencyHelper::format( $balance ) ) . '</strong></p>';

		echo '<p class="gg-booking-field-hint">'
			. esc_html__( 'Enter your gift card code below. The full value is added to your studio credit, which applies automatically at checkout — on classes, packs, memberships, courses and appointments. You can also type the code straight into the "Gift card or promo code" box when you check out.', 'gather-grove-booking' )
			. '</p>';

		echo '<div class="gg-booking-gift-card-redeem">';
		echo '<div class="gg-booking-form-row">';
		echo '<label for="gg-booking-gift-card-code">' . esc_html__( 'Gift card code', 'gather-grove-booking' ) . '</label>';
		echo '<input type="text" id="gg-booking-gift-card-code" name="gift_card_code" class="gg-booking-input"'
			. ' autocomplete="off" spellcheck="false" placeholder="GG-XXXX-XXXX-XXXX"'
			. ' aria-describedby="gg-booking-gift-card-feedback">';
		echo '</div>';

		echo '<button type="button" class="gg-booking-btn gg-booking-btn--primary" id="gg-booking-redeem-gift-card">'
			. esc_html__( 'Redeem', 'gather-grove-booking' ) . '</button>';

		echo '<p class="gg-booking-gift-card-redeem__feedback" id="gg-booking-gift-card-feedback" role="alert" aria-live="polite" style="display:none;"></p>';
		echo '</div>';

		echo '</div>';
	}

	/**
	 * Editor-canvas preview of the Gift Card redeem panel: the code field +
	 * redeem button, using the live class names so the studio can style it
	 * without a real gift card on file (rule 9 / 117).
	 */
	private function render_gift_card_redeem_panel_preview(): void {
		echo '<div class="gg-booking-dashboard__panel gg-booking-dashboard__gift-card" id="gg-booking-panel-gift-card">';
		echo '<h3 class="gg-booking-dashboard__section-title">' . esc_html__( 'Redeem a Gift Card', 'gather-grove-booking' ) . '</h3>';
		echo '<p class="gg-booking-gift-card-redeem__balance">'
			. esc_html__( 'Current account balance:', 'gather-grove-booking' )
			. ' <strong>' . esc_html( CurrencyHelper::format( 0.0 ) ) . '</strong></p>';
		echo '<p class="gg-booking-field-hint">'
			. esc_html__( 'Enter your gift card code below. The full value is added to your studio credit, which applies automatically at checkout — on classes, packs, memberships, courses and appointments. You can also type the code straight into the "Gift card or promo code" box when you check out.', 'gather-grove-booking' )
			. '</p>';
		echo '<div class="gg-booking-gift-card-redeem">';
		echo '<div class="gg-booking-form-row">';
		echo '<label for="gg-booking-gift-card-code-preview">' . esc_html__( 'Gift card code', 'gather-grove-booking' ) . '</label>';
		echo '<input type="text" id="gg-booking-gift-card-code-preview" class="gg-booking-input" placeholder="GG-XXXX-XXXX-XXXX" disabled>';
		echo '</div>';
		echo '<button type="button" class="gg-booking-btn gg-booking-btn--primary" disabled>'
			. esc_html__( 'Redeem', 'gather-grove-booking' ) . '</button>';
		echo '</div>';
		echo '</div>';
	}

	/**
	 * Editor-canvas preview of the Household panel: a sample roster + the add
	 * control, using the same class names as the live render so the studio can
	 * style it without a real household (rule 9 / 117).
	 */
	private function render_household_panel_preview(): void {
		echo '<div class="gg-booking-dashboard__panel gg-booking-dashboard__household">';
		echo '<p class="gg-booking-household__intro">'
			. esc_html__( 'Add the people you book for — children and dependents without their own login, or adults who have an account. You can then book classes and appointments for them.', 'gather-grove-booking' )
			. '</p>';

		echo '<div class="gg-booking-household__roster">';
		$this->render_household_member_card( [ 'client_id' => 1, 'name' => 'Avery', 'is_dependent' => true ], true );
		// The linked adult previews as a MANAGER so the studio can style both
		// the badge and the revoke button without granting anything for real
		// (rule 9 — the placeholder must show every aspect).
		$this->render_household_member_card( [ 'client_id' => 2, 'name' => 'Jordan', 'is_dependent' => false, 'is_manager' => true ], true );
		echo '</div>';

		$this->render_household_invites_section(
			[ [ 'id' => 1, 'email' => 'sam@example.com', 'invited_name' => 'Sam' ] ],
			true
		);

		$this->render_household_add_control();
		echo '</div>';
	}

	// ---------------------------------------------------------------------------
	// Card renderers
	// ---------------------------------------------------------------------------

	private function render_upcoming_card( object $row, int $client_id = 0 ): void {
		$date_format = (string) get_option( 'date_format', 'F j, Y' );
		$time_format = (string) get_option( 'time_format', 'g:i a' );

		try {
			$start_local = DateTimeHelper::to_local(
				DateTimeHelper::from_db( (string) $row->start_datetime ),
				DateTimeHelper::get_site_timezone()
			);
			$when = $start_local->format( $date_format . ' · ' . $time_format );
			// UTC compact for the shared Google Calendar link builder. The old
			// inline builder passed a zone-less LOCAL time (wrong for any viewer
			// whose Google timezone differs from the site's) and start/start.
			$gc_start = \GatherGrove\Booking\Services\Calendar\CalendarLinks::utc_compact( (string) $row->start_datetime );
			$gc_end   = ! empty( $row->end_datetime )
				? \GatherGrove\Booking\Services\Calendar\CalendarLinks::utc_compact( (string) $row->end_datetime )
				: $gc_start;
		} catch ( \Throwable $e ) {
			$when     = (string) $row->start_datetime;
			$gc_start = '';
			$gc_end   = '';
		}

		echo '<div class="gg-booking-dashboard__booking-card" data-booking-id="' . esc_attr( (string) $row->id ) . '">';
		echo '<div class="gg-booking-dashboard__booking-meta">';
		echo '<strong>' . esc_html( (string) $row->class_name ) . '</strong>';
		$this->render_member_badge( $row, $client_id );
		echo '<br />';
		echo '<span>' . esc_html( $when ) . '</span>';
		if ( ! empty( $row->instructor_name ) ) {
			echo '<br /><span>' . esc_html( (string) $row->instructor_name ) . '</span>';
		}
		if ( ! empty( $row->location_name ) ) {
			echo ' · <span>' . esc_html( (string) $row->location_name ) . '</span>';
		}
		echo '</div>';

		echo '<div class="gg-booking-dashboard__booking-actions">';

		if ( ! empty( $row->virtual_url ) ) {
			echo '<a class="gg-booking-btn gg-booking-btn--secondary" target="_blank" rel="noopener" href="' . esc_url( (string) $row->virtual_url ) . '">' . esc_html__( 'Join Online', 'gather-grove-booking' ) . '</a> ';
		}

		if ( '' !== $gc_start ) {
			$gcal_url = \GatherGrove\Booking\Services\Calendar\CalendarLinks::google_url(
				(string) $row->class_name,
				$gc_start,
				$gc_end,
				\GatherGrove\Booking\Services\Calendar\CalendarLinks::join_details( '', (string) ( $row->virtual_url ?? '' ) ),
				\GatherGrove\Booking\Utilities\LocationAddress::for_calendar(
					(int) ( $row->location_id ?? 0 ),
					(string) ( $row->location_name ?? '' ),
					(string) ( $row->virtual_url ?? '' )
				)
			);
			echo '<a class="gg-booking-btn gg-booking-btn--secondary" target="_blank" rel="noopener" href="' . esc_url( $gcal_url ) . '">' . esc_html__( 'Add to Calendar', 'gather-grove-booking' ) . '</a> ';
		}

		// The confirm prompt says what this cancel actually does (1.184.0):
		// a late cancel inside the window, or where the payment goes back.
		echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-dashboard__cancel-btn" data-booking-id="' . esc_attr( (string) $row->id ) . '" data-confirm="' . esc_attr( \GatherGrove\Booking\Services\CancellationRefund::confirm_message( $row ) ) . '">';
		echo esc_html__( 'Cancel', 'gather-grove-booking' );
		echo '</button>';
		echo '</div>';

		echo '</div>';
	}

	private function render_past_card( object $row, int $client_id = 0 ): void {
		$date_format = (string) get_option( 'date_format', 'F j, Y' );

		try {
			$start_local = DateTimeHelper::to_local(
				DateTimeHelper::from_db( (string) $row->start_datetime ),
				DateTimeHelper::get_site_timezone()
			);
			$when = $start_local->format( $date_format );
		} catch ( \Throwable $e ) {
			$when = (string) $row->start_datetime;
		}

		$status_label = $row->attendance_status ?: $row->status;
		$badge_class  = $this->status_badge_class( (string) $status_label );

		echo '<div class="gg-booking-dashboard__booking-card gg-booking-dashboard__booking-card--past">';
		echo '<div class="gg-booking-dashboard__booking-meta">';
		echo '<strong>' . esc_html( (string) $row->class_name ) . '</strong>';
		$this->render_member_badge( $row, $client_id );
		echo '<br />';
		echo '<span>' . esc_html( $when ) . '</span>';
		echo '</div>';
		echo '<span class="gg-badge ' . esc_attr( $badge_class ) . '">' . esc_html( (string) $status_label ) . '</span>';
		echo '</div>';
	}

	private function status_badge_class( string $status ): string {
		switch ( $status ) {
			case 'attended':
				return 'gg-badge--success';
			case 'no_show':
			case 'late_cancel':
				return 'gg-badge--error';
			case 'cancelled':
				return 'gg-badge--warning';
			default:
				return 'gg-badge--neutral';
		}
	}

	/**
	 * The profile's Birthday month select (month mode). Pre-filled with the
	 * client's effective month, so a full date entered earlier shows here.
	 *
	 * @param object|null $client gg_clients row.
	 */
	private function render_profile_birth_month( $client ): void {
		$current = BirthdayMonth::sanitize( $client->birth_month ?? null )
			?? BirthdayMonth::from_date( (string) ( $client->birthday ?? '' ) )
			?? BirthdayMonth::from_date( (string) ( $client->date_of_birth ?? '' ) );

		/**
		 * Filters the hint under the profile's Birthday month field.
		 *
		 * @since 1.178.0
		 * @param string $hint Plain text; '' hides it.
		 */
		$hint = (string) apply_filters(
			'gather_grove_birthday_month_hint',
			__( 'We’ll send you something special during your birthday month.', 'gather-grove-booking' )
		);

		echo '<div class="gg-booking-form-row">';
		echo '<label for="gg-booking-profile-birth-month">' . esc_html__( 'Birthday month', 'gather-grove-booking' ) . '</label>';
		echo '<select id="gg-booking-profile-birth-month" name="birth_month" class="gg-booking-input">';
		echo '<option value="">' . esc_html__( '—', 'gather-grove-booking' ) . '</option>';
		foreach ( BirthdayMonth::options() as $month => $label ) {
			echo '<option value="' . esc_attr( (string) $month ) . '"' . selected( $current, $month, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		if ( '' !== $hint ) {
			echo '<p class="gg-booking-field-hint">' . esc_html( $hint ) . '</p>';
		}
		echo '</div>';
	}
}
