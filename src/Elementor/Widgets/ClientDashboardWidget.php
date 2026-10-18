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
use GatherGrove\Booking\Services\DueDay;
use GatherGrove\Booking\Services\LateFees;
use GatherGrove\Booking\Services\PackageService;
use GatherGrove\Booking\Services\PayAhead;
use GatherGrove\Booking\Services\PaymentMethods;
use GatherGrove\Booking\Services\SlidingScale;
use GatherGrove\Booking\Services\WaiverComplianceService;
use GatherGrove\Booking\Services\WaiverService;
use GatherGrove\Booking\Models\WaiverSignature;
use GatherGrove\Booking\Services\BalanceService;
use GatherGrove\Booking\Utilities\CurrencyHelper;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\LabelHelper;
use GatherGrove\Booking\Utilities\PackStack;
use GatherGrove\Core\Elementor\Kit\ButtonControls;
use GatherGrove\Core\Elementor\Kit\LayoutControls;
use GatherGrove\Core\Elementor\Kit\TabControls;
use GatherGrove\Core\Elementor\Kit\EditorPreviewControls;
use GatherGrove\Core\Elementor\Kit\FieldControls;
use GatherGrove\Core\Elementor\Kit\PaletteControls;

use GatherGrove\Booking\Render\ClientDashboardRenderer;

final class ClientDashboardWidget extends \Elementor\Widget_Base {

	use ButtonControls;
	use LayoutControls;
	use TabControls;
	use EditorPreviewControls;
	use FieldControls;
	use PaletteControls;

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
		return [ 'gather-grove-booking-core', 'gather-grove-notification-channels' ];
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
		foreach ( ClientDashboardRenderer::tab_label_defaults() as $gg_tab_key => $gg_tab_default ) {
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

	/**
	 * Renders through ClientDashboardRenderer — the same body the shortcode and the REST
	 * fragments use (works without Elementor, 1.252.0).
	 */
	protected function render(): void {
		( new ClientDashboardRenderer( $this->get_settings_for_display(), (string) $this->get_id() ) )->render();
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

	// ---------------------------------------------------------------------------
	// Sections
	// ---------------------------------------------------------------------------

	// ---------------------------------------------------------------------------
	
	// ---------------------------------------------------------------------------

	// ---------------------------------------------------------------------------
	// Card renderers
	// ---------------------------------------------------------------------------

}
