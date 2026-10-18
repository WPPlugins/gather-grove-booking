<?php
/**
 * Elementor widget — flexible sessions list with multiple filter modes.
 *
 * Supports filtering by class, taxonomy (type/category/level), instructor,
 * location, or auto-detection from the current queried object. Renders in
 * list or card view with full style controls.
 *
 * Phase 3b Widget Kit pass (v1.1.31): every renderable element is now
 * individually selectable — own Content toggle, own Layout alignment, own
 * Style group — matching the ScheduleWidget / ClassCard canonical model
 * (rule 117). Composes the Kit LayoutControls / ImageControls /
 * SessionMetaControls / ButtonControls builders; the Book / Waitlist buttons
 * are on the Kit via ButtonControls' shared-skin `bg_selector` option (one skin,
 * per-variant background). Room, description, and a badges toggle were added so
 * the element set matches ScheduleWidget exactly.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\Widgets;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\CapacityService;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Utilities\ClassColorHelper;
use GatherGrove\Booking\Utilities\ClassMedia;
use GatherGrove\Booking\Utilities\ClassPrice;
use GatherGrove\Booking\Utilities\ClassTerms;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\RowCachePrimer;
use GatherGrove\Booking\Utilities\SessionQuery;
use GatherGrove\Booking\Utilities\DurationFormatter;

use GatherGrove\Booking\Render\SessionsListRenderer;

final class SessionsListWidget extends \Elementor\Widget_Base {

	use \GatherGrove\Core\Elementor\Kit\LayoutControls;
	use \GatherGrove\Core\Elementor\Kit\GridControls;
	use \GatherGrove\Core\Elementor\Kit\ImageControls;
	use \GatherGrove\Core\Elementor\Kit\SessionMetaControls;
	use \GatherGrove\Core\Elementor\Kit\EditorPreviewControls;
	use \GatherGrove\Core\Elementor\Kit\ButtonControls;
	use \GatherGrove\Core\Elementor\Kit\PaletteControls;
	use \GatherGrove\Booking\Elementor\Kit\BookButtonBehavior;

	// ---------------------------------------------------------------------------
	// Widget identity
	// ---------------------------------------------------------------------------

	public function get_name(): string {
		return 'gg_sessions_list';
	}

	public function get_title(): string {
		return esc_html__( 'Sessions List', 'gather-grove-booking' );
	}

	public function get_icon(): string {
		return 'eicon-post-list';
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
		return [ 'sessions', 'classes', 'schedule', 'list', 'gather grove' ];
	}

	// ---------------------------------------------------------------------------
	// Controls
	// ---------------------------------------------------------------------------

	protected function register_controls(): void {
		// CONTENT tab — outside-in: data source → view + visible elements →
		// booking → editor preview (editor-only meta, last).
		$this->register_filter_controls();
		$this->register_display_controls();
		$this->register_booking_controls();
		$this->register_editor_preview_controls();

		// STYLE tab — outside-in (rule 117): Layout → containers (List Item / Card)
		// → Image → Badges → Typography → Button → Empty State.
		$this->register_style_layout_controls();
		$this->register_style_list_item_controls();
		$this->register_style_card_controls();
		$this->register_style_image_controls();
		$this->register_style_badges_controls();
		$this->register_style_typography_controls();
		$this->register_style_button_controls();
		$this->register_style_empty_controls();
	}

	// --- CONTENT TAB: Filter Section -----------------------------------------

	private function register_filter_controls(): void {
		$this->start_controls_section(
			'section_filter',
			[
				'label' => esc_html__( 'Filter', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
			]
		);

		$this->add_control(
			'filter_by',
			[
				'label'   => esc_html__( 'Filter By', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::SELECT,
				'default' => 'auto',
				'options' => [
					'all'        => esc_html__( 'All Sessions', 'gather-grove-booking' ),
					'class'      => esc_html__( 'Specific Class', 'gather-grove-booking' ),
					'type'       => esc_html__( 'Class Type', 'gather-grove-booking' ),
					'category'   => esc_html__( 'Class Category', 'gather-grove-booking' ),
					'level'      => esc_html__( 'Class Level', 'gather-grove-booking' ),
					'instructor' => esc_html__( 'Instructor', 'gather-grove-booking' ),
					'location'   => esc_html__( 'Location', 'gather-grove-booking' ),
					'auto'       => esc_html__( 'Auto-detect (current page)', 'gather-grove-booking' ),
				],
			]
		);

		$this->add_control(
			'filter_class_id',
			[
				'label'     => esc_html__( 'Select Class', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::SELECT,
				'options'   => $this->get_class_options(),
				'default'   => '',
				'condition' => [ 'filter_by' => 'class' ],
			]
		);

		$this->add_control(
			'filter_type_id',
			[
				'label'     => esc_html__( 'Select Type', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::SELECT,
				'options'   => $this->get_taxonomy_options( 'ggrove_class_type' ),
				'default'   => '',
				'condition' => [ 'filter_by' => 'type' ],
			]
		);

		$this->add_control(
			'filter_category_id',
			[
				'label'     => esc_html__( 'Select Category', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::SELECT,
				'options'   => $this->get_taxonomy_options( 'ggrove_class_category' ),
				'default'   => '',
				'condition' => [ 'filter_by' => 'category' ],
			]
		);

		$this->add_control(
			'filter_level_id',
			[
				'label'     => esc_html__( 'Select Level', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::SELECT,
				'options'   => $this->get_taxonomy_options( 'ggrove_class_level' ),
				'default'   => '',
				'condition' => [ 'filter_by' => 'level' ],
			]
		);

		$this->add_control(
			'filter_instructor_id',
			[
				'label'     => esc_html__( 'Select Instructor', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::SELECT,
				'options'   => $this->get_instructor_options(),
				'default'   => '',
				'condition' => [ 'filter_by' => 'instructor' ],
			]
		);

		$this->add_control(
			'filter_location_id',
			[
				'label'     => esc_html__( 'Select Location', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::SELECT,
				'options'   => $this->get_location_options(),
				'default'   => '',
				'condition' => [ 'filter_by' => 'location' ],
			]
		);

		// Per-placement appearance (ADR 0001 payload 3c): Inherit the page brand,
		// the Gather Grove default, or a named palette scoped to this widget.
		$this->gg_register_palette_control(
			array(
				'description' => esc_html__(
					'Inherit the page brand, use the Gather Grove default, or apply a named palette to this list.',
					'gather-grove-booking'
				),
			)
		);

		$this->end_controls_section();
	}

	// --- CONTENT TAB: Display Section ----------------------------------------

	private function register_display_controls(): void {
		$this->start_controls_section(
			'section_display',
			[
				'label' => esc_html__( 'Layout & View', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
			]
		);

		$this->add_control(
			'view_mode',
			[
				'label'   => esc_html__( 'View Mode', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::CHOOSE,
				'options' => [
					'list' => [
						'title' => esc_html__( 'List', 'gather-grove-booking' ),
						'icon'  => 'eicon-editor-list-ul',
					],
					'card' => [
						'title' => esc_html__( 'Card', 'gather-grove-booking' ),
						'icon'  => 'eicon-posts-grid',
					],
				],
				'default' => 'list',
				'toggle'  => false,
			]
		);

		// Card-grid columns — Auto (cards flow to fill, sized by Card Min Width)
		// or a fixed count. Reuses the legacy `grid_columns` key so placed
		// widgets keep their saved count (Kit GridControls, rule 117).
		$this->gg_register_grid_controls(
			[
				'key'            => 'grid_columns',
				'selector'       => '.gg-booking-sessions-grid',
				'condition'      => [ 'view_mode' => 'card' ],
				// Phones default to a single column so a fixed desktop count
				// doesn't render cramped non-collapsing columns (rule 117).
				'mobile_default' => '1',
			]
		);

		$this->add_control(
			'sessions_limit',
			[
				'label'   => esc_html__( 'Number of Sessions', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::NUMBER,
				'min'     => 1,
				'max'     => 50,
				'default' => 10,
			]
		);

		$this->add_control(
			'date_range',
			[
				'label'   => esc_html__( 'Date Range', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::SELECT,
				'default' => 'upcoming',
				'options' => [
					'upcoming' => esc_html__( 'All Upcoming', 'gather-grove-booking' ),
					'today'    => esc_html__( 'Today', 'gather-grove-booking' ),
					'week'     => esc_html__( 'This Week', 'gather-grove-booking' ),
					'month'    => esc_html__( 'This Month', 'gather-grove-booking' ),
					'custom'   => esc_html__( 'Custom Start Date', 'gather-grove-booking' ),
				],
			]
		);

		$this->add_control(
			'custom_start_date',
			[
				'label'       => esc_html__( 'Start From', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::DATE_TIME,
				'description' => esc_html__( 'Show sessions from this date forward.', 'gather-grove-booking' ),
				'condition'   => [ 'date_range' => 'custom' ],
			]
		);

		// --- Visible Elements -------------------------------------------------
		// In render order (rule 117): Image → Badges → Class Name → Date/Time/
		// Duration → Instructor → Location → Room → Price → Capacity →
		// Description. Each element gets its own toggle; alignment + styling live
		// in their own Layout / Style sections.
		$this->add_control(
			'heading_elements',
			[
				'label'     => esc_html__( 'Visible Elements', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::HEADING,
				'separator' => 'before',
			]
		);

		$this->add_control(
			'show_class_image',
			[
				'label'        => esc_html__( 'Show Class Image', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => '',
			]
		);

		$this->add_control(
			'class_image_source',
			[
				'label'       => esc_html__( 'Image Source', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::SELECT,
				'default'     => ClassMedia::SOURCE_FEATURED,
				'options'     => ClassMedia::source_options(),
				'description' => esc_html__( 'Which image to pull from the class. Auto uses Flyer when set, otherwise Featured.', 'gather-grove-booking' ),
				'condition'   => [ 'show_class_image' => 'yes' ],
			]
		);

		$this->add_control(
			'show_badges',
			[
				'label'        => esc_html__( 'Show Badges', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
				'description'  => esc_html__( 'Class type and level badges, shown in both Card and List views.', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'show_class_name',
			[
				'label'        => esc_html__( 'Show Class Name', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			]
		);

		// Date / Time / Duration — three independent toggles (Widget Kit
		// SessionMetaControls). Replaces the prior single bundled show_date.
		$this->gg_register_session_meta_controls();

		$this->add_control(
			'show_instructor',
			[
				'label'        => esc_html__( 'Show Instructor', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			]
		);

		$this->add_control(
			'show_instructor_image',
			[
				'label'        => esc_html__( 'Show Instructor Photo', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => '',
				'condition'    => [ 'show_instructor' => 'yes' ],
			]
		);

		$this->add_control(
			'show_location',
			[
				'label'        => esc_html__( 'Show Location', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			]
		);

		$this->add_control(
			'show_room',
			[
				'label'        => esc_html__( 'Show Room', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => '',
				'description'  => esc_html__( 'Shows the room name under the location. Only renders when the session has a room assigned.', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'show_price',
			[
				'label'        => esc_html__( 'Show Price', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			]
		);

		$this->add_control(
			'show_capacity',
			[
				'label'        => esc_html__( 'Show Capacity', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			]
		);

		$this->add_control(
			'show_description',
			[
				'label'        => esc_html__( 'Show Description', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => '',
				'description'  => esc_html__( 'Class description (first ~30 words).', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'show_cancelled',
			[
				'label'        => esc_html__( 'Show Cancelled Sessions', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => '',
				'separator'    => 'before',
				'description'  => esc_html__( 'Display cancelled sessions with a Cancelled badge. Useful for communicating changes to clients.', 'gather-grove-booking' ),
			]
		);

		$this->end_controls_section();
	}

	// --- CONTENT TAB: Booking Section ----------------------------------------

	private function register_booking_controls(): void {
		$this->start_controls_section(
			'section_booking',
			[
				'label' => esc_html__( 'Booking', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
			]
		);

		$this->gg_register_book_button_behavior();

		// Use Global / Override toggle (v0.7.30). Default reads from
		// GG → Settings → General → Booking Page URL.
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

		$this->add_control(
			'book_button_text',
			[
				'label'   => esc_html__( 'Book Button Text', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::TEXT,
				'default' => esc_html__( 'Book Now', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'full_button_text',
			[
				'label'   => esc_html__( 'Full Button Text', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::TEXT,
				'default' => esc_html__( 'Join Waitlist', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'no_sessions_text',
			[
				'label'   => esc_html__( 'No Sessions Text', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::TEXT,
				'default' => esc_html__( 'No upcoming sessions.', 'gather-grove-booking' ),
			]
		);

		$this->end_controls_section();
	}

	// --- CONTENT TAB: Editor Preview -----------------------------------------
	// Editor-only "Preview in editor: Sample / Real data" toggle (Widget Kit
	// EditorPreviewControls). Real-data renders the studio's actual upcoming
	// sessions in the editor canvas. No "Preview state" SELECT — the List / Card
	// views are directly switchable via View Mode, so there are no hidden states
	// to mock. No front-end effect.

	private function register_editor_preview_controls(): void {
		$this->start_controls_section(
			'section_editor_preview',
			[
				'label' => esc_html__( 'Editor Preview', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
			]
		);

		$this->gg_register_editor_preview_controls(
			[
				// "No sessions" is a state a studio can style — `no_sessions_text`
				// has colour and alignment controls targeting
				// `.gg-booking-sessions-list__empty` — and it was previously
				// unreachable on the canvas, so those controls acted on nothing.
				'states'                => [
					'default' => esc_html__( 'Sessions', 'gather-grove-booking' ),
					'empty'   => esc_html__( 'No sessions', 'gather-grove-booking' ),
				],
				'real_data_description' => esc_html__( 'Sample data shows styleable placeholder sessions. Real data renders your studio\'s actual upcoming sessions in the editor canvas (up to 6) for the current filter — Auto-detect previews all upcoming sessions, since it has no page context here. Falls back to the sample preview only when no sessions match. No effect on the live page.', 'gather-grove-booking' ),
			]
		);

		// Editor-only force-state preview (Kit-consistent across all widgets).
		$this->gg_register_interactive_state_control( [ 'states' => [ 'hover' ] ] );

		$this->end_controls_section();
	}

	// --- STYLE TAB: Layout ---------------------------------------------------
	// Layout owns ALL positioning (rule 117) via the Widget Kit LayoutControls
	// builder: a master Content Alignment cascades to every surface, then an
	// Element Alignment subsection gives each renderable element its own
	// left/center/right control. Each surface's `mode` maps to the correct CSS
	// mechanism (text-align / a flex var) so rule-31 mistakes are structurally
	// impossible. Mirrors ScheduleWidget (shared sessions-list classes), minus
	// the calendar/popover surfaces, plus Room.

	private function register_style_layout_controls(): void {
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
					'key'        => 'content_alignment',
					'label'      => esc_html__( 'Content Alignment', 'gather-grove-booking' ),
					'selector'   => '{{WRAPPER}}',
					'default'    => 'left',
					'dictionary' => [
						'left'   => 'text-align: left; --gg-grid-justify: flex-start; --gg-card-instructor-align: flex-start; --gg-list-instructor-align: flex-start; --gg-card-badges-align: flex-start; --gg-list-badges-align: flex-start; --gg-card-image-align: flex-start; --gg-list-image-align: flex-start;',
						'center' => 'text-align: center; --gg-grid-justify: center; --gg-card-instructor-align: center; --gg-list-instructor-align: center; --gg-card-badges-align: center; --gg-list-badges-align: center; --gg-card-image-align: center; --gg-list-image-align: center;',
						'right'  => 'text-align: right; --gg-grid-justify: flex-end; --gg-card-instructor-align: flex-end; --gg-list-instructor-align: flex-end; --gg-card-badges-align: flex-end; --gg-list-badges-align: flex-end; --gg-card-image-align: flex-end; --gg-list-image-align: flex-end;',
					],
				],
				'items'     => [
					[
						'key'       => 'card_image_alignment',
						'label'     => esc_html__( 'Image', 'gather-grove-booking' ),
						'selector'  => '{{WRAPPER}} .gg-booking-sessions-card__image',
						'mode'      => 'var',
						'var'       => '--gg-card-image-align',
						'condition' => [ 'view_mode' => 'card', 'show_class_image' => 'yes' ],
					],
					[
						'key'       => 'list_image_alignment',
						'label'     => esc_html__( 'Image', 'gather-grove-booking' ),
						'selector'  => '{{WRAPPER}} .gg-booking-sessions-list__image',
						'mode'      => 'var',
						'var'       => '--gg-list-image-align',
						'condition' => [ 'view_mode' => 'list', 'show_class_image' => 'yes' ],
					],
					[
						'key'       => 'card_badges_alignment',
						'label'     => esc_html__( 'Badges', 'gather-grove-booking' ),
						'selector'  => '{{WRAPPER}} .gg-booking-sessions-card__badges',
						'mode'      => 'var',
						'var'       => '--gg-card-badges-align',
						'condition' => [ 'view_mode' => 'card', 'show_badges' => 'yes' ],
					],
					[
						'key'       => 'list_badges_alignment',
						'label'     => esc_html__( 'Badges', 'gather-grove-booking' ),
						'selector'  => '{{WRAPPER}} .gg-booking-sessions-list__badges',
						'mode'      => 'var',
						'var'       => '--gg-list-badges-align',
						'condition' => [ 'view_mode' => 'list', 'show_badges' => 'yes' ],
					],
					[
						'key'       => 'class_name_alignment',
						'label'     => esc_html__( 'Class Name', 'gather-grove-booking' ),
						'selector'  => '{{WRAPPER}} .gg-booking-sessions-list__class-name, {{WRAPPER}} .gg-booking-sessions-card__title',
						'mode'      => 'text',
						'condition' => [ 'show_class_name' => 'yes' ],
					],
					[
						'key'        => 'date_block_alignment',
						'label'      => esc_html__( 'Date Block (List)', 'gather-grove-booking' ),
						'selector'   => '{{WRAPPER}} .gg-booking-sessions-list__date-block',
						'mode'       => 'var',
						// `.gg-booking-sessions-list__date-block` is a COLUMN flex
						// with `align-items: center`, so its spans shrink to their
						// text and stay centred no matter what `text-align` says —
						// this chooser did nothing. Drive both axes at once, the
						// same compound-dictionary fix ClientDashboard already uses
						// for its flex-row cards.
						'dictionary' => [
							'left'   => 'align-items: flex-start; text-align: left;',
							'center' => 'align-items: center; text-align: center;',
							'right'  => 'align-items: flex-end; text-align: right;',
						],
						'condition' => [ 'view_mode' => 'list' ],
					],
					[
						'key'      => 'date_alignment',
						'label'    => esc_html__( 'Date / Time (Card)', 'gather-grove-booking' ),
						'selector' => '{{WRAPPER}} .gg-booking-sessions-card__date',
						'mode'     => 'text',
						'condition' => [ 'view_mode' => 'card' ],
					],
					[
						'key'        => 'instructor_alignment',
						'label'      => esc_html__( 'Instructor', 'gather-grove-booking' ),
						'selector'   => '{{WRAPPER}} .gg-booking-sessions-card__instructor, {{WRAPPER}} .gg-booking-sessions-list__instructor',
						'dictionary' => [
							'left'   => 'text-align: left;   --gg-list-instructor-align: flex-start; --gg-card-instructor-align: flex-start;',
							'center' => 'text-align: center; --gg-list-instructor-align: center;     --gg-card-instructor-align: center;',
							'right'  => 'text-align: right;  --gg-list-instructor-align: flex-end;    --gg-card-instructor-align: flex-end;',
						],
						'condition'  => [ 'show_instructor' => 'yes' ],
					],
					[
						'key'       => 'location_alignment',
						'label'     => esc_html__( 'Location', 'gather-grove-booking' ),
						'selector'  => '{{WRAPPER}} .gg-booking-sessions-card__location, {{WRAPPER}} .gg-booking-sessions-list__location',
						'mode'      => 'text',
						'condition' => [ 'show_location' => 'yes' ],
					],
					[
						'key'       => 'room_alignment',
						'label'     => esc_html__( 'Room', 'gather-grove-booking' ),
						'selector'  => '{{WRAPPER}} .gg-booking-sessions-card__room, {{WRAPPER}} .gg-booking-sessions-list__room',
						'mode'      => 'text',
						'condition' => [ 'show_room' => 'yes' ],
					],
					[
						'key'       => 'price_alignment',
						'label'     => esc_html__( 'Price', 'gather-grove-booking' ),
						'selector'  => '{{WRAPPER}} .gg-booking-sessions-card__price, {{WRAPPER}} .gg-booking-sessions-list__price',
						'mode'      => 'text',
						'condition' => [ 'show_price' => 'yes' ],
					],
					[
						'key'       => 'capacity_alignment',
						'label'     => esc_html__( 'Capacity', 'gather-grove-booking' ),
						'selector'  => '{{WRAPPER}} .gg-booking-sessions-card__capacity, {{WRAPPER}} .gg-booking-sessions-list__capacity',
						'mode'      => 'text',
						'condition' => [ 'show_capacity' => 'yes' ],
					],
					[
						'key'       => 'description_alignment',
						'label'     => esc_html__( 'Description', 'gather-grove-booking' ),
						'selector'  => '{{WRAPPER}} .gg-booking-sessions-card__description, {{WRAPPER}} .gg-booking-sessions-list__description',
						'mode'      => 'text',
						'condition' => [ 'show_description' => 'yes' ],
					],
					[
						'key'      => 'button_alignment',
						'label'    => esc_html__( 'Book Button', 'gather-grove-booking' ),
						'selector' => '{{WRAPPER}} .gg-booking-sessions-list__action, {{WRAPPER}} .gg-booking-sessions-card__footer',
						'mode'     => 'text',
					],
				],
			]
		);

		$this->end_controls_section();
	}

	// --- STYLE TAB: List Item ------------------------------------------------

	private function register_style_list_item_controls(): void {
		$this->start_controls_section(
			'section_style_list_item',
			[
				'label'     => esc_html__( 'List Item', 'gather-grove-booking' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => [ 'view_mode' => 'list' ],
			]
		);

		$this->add_responsive_control(
			'item_padding',
			[
				'label'      => esc_html__( 'Padding', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', 'em', '%' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-sessions-list__item' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);

		$this->add_responsive_control(
			'item_border_radius',
			[
				'label'      => esc_html__( 'Border Radius', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', '%' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-sessions-list__item' => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Border::get_type(),
			[
				'name'     => 'item_border',
				'selector' => '{{WRAPPER}} .gg-booking-sessions-list__item',
			]
		);

		$this->start_controls_tabs( 'item_state_tabs' );

		$this->start_controls_tab(
			'item_state_normal',
			[ 'label' => esc_html__( 'Normal', 'gather-grove-booking' ) ]
		);

		$this->add_control(
			'item_background',
			[
				'label'     => esc_html__( 'Background', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-sessions-list__item' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Box_Shadow::get_type(),
			[
				'name'     => 'item_box_shadow',
				'label'    => esc_html__( 'Box Shadow', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-sessions-list__item',
			]
		);

		$this->end_controls_tab();

		$this->start_controls_tab(
			'item_state_hover',
			[ 'label' => esc_html__( 'Hover', 'gather-grove-booking' ) ]
		);

		$this->add_control(
			'item_hover_background',
			[
				'label'     => esc_html__( 'Background', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-sessions-list__item:hover' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Box_Shadow::get_type(),
			[
				'name'     => 'item_hover_box_shadow',
				'label'    => esc_html__( 'Box Shadow', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-sessions-list__item:hover',
			]
		);

		$this->add_responsive_control(
			'item_hover_lift',
			[
				'label'      => esc_html__( 'Lift on Hover', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => [ 'px' ],
				'range'      => [
					'px' => [ 'min' => 0, 'max' => 20 ],
				],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-sessions-list__item:hover' => 'transform: translateY(-{{SIZE}}{{UNIT}});',
				],
			]
		);

		$this->add_responsive_control(
			'item_hover_transition',
			[
				'label'      => esc_html__( 'Transition Duration', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => [ 'ms' ],
				'range'      => [
					'ms' => [ 'min' => 0, 'max' => 1000, 'step' => 25 ],
				],
				'default'    => [ 'unit' => 'ms', 'size' => 200 ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-sessions-list__item' => 'transition: background-color {{SIZE}}{{UNIT}} ease, transform {{SIZE}}{{UNIT}} ease, box-shadow {{SIZE}}{{UNIT}} ease;',
				],
			]
		);

		$this->end_controls_tab();

		$this->end_controls_tabs();

		$this->add_responsive_control(
			'item_color_strip_width',
			[
				'label'      => esc_html__( 'Color Strip Width', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => [ 'px' ],
				'range'      => [
					'px' => [ 'min' => 0, 'max' => 20 ],
				],
				'default'    => [ 'unit' => 'px', 'size' => 4 ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-sessions-list__item' => 'border-left-width: {{SIZE}}{{UNIT}};',
				],
			]
		);

		$this->end_controls_section();
	}

	// --- STYLE TAB: Card -----------------------------------------------------

	private function register_style_card_controls(): void {
		$this->start_controls_section(
			'section_style_card',
			[
				'label'     => esc_html__( 'Card', 'gather-grove-booking' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => [ 'view_mode' => 'card' ],
			]
		);

		$this->add_responsive_control(
			'card_padding',
			[
				'label'      => esc_html__( 'Padding', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', 'em', '%' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-sessions-card' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);

		$this->add_responsive_control(
			'card_body_padding',
			[
				'label'      => esc_html__( 'Body Padding', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', 'em', '%' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-sessions-card__body' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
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
					'{{WRAPPER}} .gg-booking-sessions-card' => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Border::get_type(),
			[
				'name'     => 'card_border',
				'selector' => '{{WRAPPER}} .gg-booking-sessions-card',
			]
		);

		$this->add_responsive_control(
			'card_color_strip_width',
			[
				'label'      => esc_html__( 'Color Strip Width', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => [ 'px' ],
				'range'      => [
					'px' => [ 'min' => 0, 'max' => 20 ],
				],
				'default'    => [ 'unit' => 'px', 'size' => 4 ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-sessions-card' => 'border-left-width: {{SIZE}}{{UNIT}};',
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
					'{{WRAPPER}} .gg-booking-sessions-card' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Box_Shadow::get_type(),
			[
				'name'     => 'card_box_shadow',
				'label'    => esc_html__( 'Box Shadow', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-sessions-card',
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
					'{{WRAPPER}} .gg-booking-sessions-card:hover' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Box_Shadow::get_type(),
			[
				'name'     => 'card_hover_box_shadow',
				'label'    => esc_html__( 'Box Shadow', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-sessions-card:hover',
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
					'{{WRAPPER}} .gg-booking-sessions-card:hover' => 'transform: translateY(-{{SIZE}}{{UNIT}});',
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
					'{{WRAPPER}} .gg-booking-sessions-card' => 'transition: background-color {{SIZE}}{{UNIT}} ease, transform {{SIZE}}{{UNIT}} ease, box-shadow {{SIZE}}{{UNIT}} ease;',
				],
			]
		);

		$this->end_controls_tab();

		$this->end_controls_tabs();

		$this->end_controls_section();
	}

	// --- STYLE TAB: Class Image ----------------------------------------------
	// Widget Kit ImageControls — appearance only (rule 117: alignment lives in
	// Layout). Two calls, one per view, each gated on its view_mode + the shared
	// Show Class Image toggle. Paired `img.X, .X--placeholder` selectors so the
	// editor placeholder <img> previews the same controls. Image Source stays in
	// the Content tab (class_image_source), so with_source=false here.

	private function register_style_image_controls(): void {
		$this->start_controls_section(
			'section_style_image',
			[
				'label'     => esc_html__( 'Class Image', 'gather-grove-booking' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => [ 'show_class_image' => 'yes' ],
			]
		);

		// Card view — full-width 16:9 by default.
		$this->gg_register_image_controls(
			[
				'prefix'           => 'card_image',
				'selector'         => '{{WRAPPER}} img.gg-booking-sessions-card__img, {{WRAPPER}} .gg-booking-sessions-card__img--placeholder',
				'wrapper_selector' => '{{WRAPPER}} .gg-booking-sessions-card__image',
				'default_aspect'   => '16/9',
				'default_size'     => 100,
				'condition'        => [ 'view_mode' => 'card' ],
			]
		);

		// List view — compact square thumbnail at the row start.
		$this->gg_register_image_controls(
			[
				'prefix'            => 'list_image',
				'selector'          => '{{WRAPPER}} img.gg-booking-sessions-list__img, {{WRAPPER}} .gg-booking-sessions-list__img--placeholder',
				'wrapper_selector'  => '{{WRAPPER}} .gg-booking-sessions-list__image',
				'default_aspect'    => '1/1',
				'default_size'      => 80,
				'default_size_unit' => 'px',
				'condition'         => [ 'view_mode' => 'list' ],
			]
		);

		$this->end_controls_section();
	}

	// --- STYLE TAB: Badges ---------------------------------------------------
	// Brand-level palette colours cascade from Elementor Kit globals into --gg-*
	// defaults (rule 46); only the per-widget badge bg + text overrides live here.

	private function register_style_badges_controls(): void {
		$this->start_controls_section(
			'section_style_badges',
			[
				'label'     => esc_html__( 'Badges', 'gather-grove-booking' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => [ 'show_badges' => 'yes' ],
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
	}

	// --- STYLE TAB: Typography -----------------------------------------------

	private function register_style_typography_controls(): void {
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
				'name'     => 'class_name_typography',
				'label'    => esc_html__( 'Class Name', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-sessions-list__class-name, {{WRAPPER}} .gg-booking-sessions-card__title',
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'date_typography',
				'label'    => esc_html__( 'Date / Time', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-sessions-list__day, {{WRAPPER}} .gg-booking-sessions-list__date, {{WRAPPER}} .gg-booking-sessions-list__time, {{WRAPPER}} .gg-booking-sessions-list__duration, {{WRAPPER}} .gg-booking-sessions-card__date',
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'meta_typography',
				'label'    => esc_html__( 'Meta (Instructor / Location / Room)', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-sessions-list__instructor, {{WRAPPER}} .gg-booking-sessions-list__location, {{WRAPPER}} .gg-booking-sessions-list__room, {{WRAPPER}} .gg-booking-sessions-card__instructor, {{WRAPPER}} .gg-booking-sessions-card__location, {{WRAPPER}} .gg-booking-sessions-card__room',
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'price_typography',
				'label'    => esc_html__( 'Price', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-sessions-list__price, {{WRAPPER}} .gg-booking-sessions-card__price',
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'capacity_typography',
				'label'    => esc_html__( 'Capacity', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-sessions-list__capacity, {{WRAPPER}} .gg-booking-sessions-card__capacity',
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'description_typography',
				'label'    => esc_html__( 'Description', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-sessions-list__description, {{WRAPPER}} .gg-booking-sessions-card__description',
			]
		);

		$this->end_controls_section();
	}

	// --- STYLE TAB: Button ---------------------------------------------------
	// On the Kit (ButtonControls) via the shared-skin `bg_selector` option: the
	// Book (primary) + Full/Waitlist (secondary) buttons share one skin while
	// their backgrounds split per variant. The `button_full_background` one-off
	// below carries the --secondary (Full/Waitlist) background.

	private function register_style_button_controls(): void {
		$this->start_controls_section(
			'section_style_button',
			[
				'label' => esc_html__( 'Button', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		// Book (primary) + Full/Waitlist (secondary) share ONE skin via the Kit's
		// bg_selector: typography / border / radius / padding / hover all target the
		// bare .gg-booking-btn (both buttons), while the BACKGROUND splits — Book bg
		// on --primary (bg_selector), Full/Waitlist bg on --secondary (the one-off
		// below). Every prior key is preserved (button_*); gains border width/style,
		// normal box-shadow + the editor force-state pairing. <a> → is_anchor=true.
		$this->gg_register_button_controls( [
			'prefix'      => 'button',
			'selector'    => '{{WRAPPER}} .gg-booking-sessions-list__item .gg-booking-btn, {{WRAPPER}} .gg-booking-sessions-card .gg-booking-btn',
			'bg_selector' => '{{WRAPPER}} .gg-booking-sessions-list__item .gg-booking-btn--primary, {{WRAPPER}} .gg-booking-sessions-card .gg-booking-btn--primary',
			'is_anchor'   => true,
			'primary'     => true,
		] );

		$this->add_control(
			'button_full_background',
			[
				'label'     => esc_html__( 'Full/Waitlist Background', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-sessions-list__item .gg-booking-btn--secondary, {{WRAPPER}} .gg-booking-sessions-card .gg-booking-btn--secondary' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->end_controls_section();
	}

	// --- STYLE TAB: Empty State ----------------------------------------------
	// .gg-booking-sessions-list__empty renders when the resolved filter returns
	// no sessions.

	private function register_style_empty_controls(): void {
		$this->start_controls_section(
			'section_style_empty',
			[
				'label' => esc_html__( 'Empty State', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'empty_typography',
				'selector' => '{{WRAPPER}} .gg-booking-sessions-list__empty',
			]
		);

		$this->add_control(
			'empty_text_color',
			[
				'label'     => esc_html__( 'Text Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-sessions-list__empty' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_responsive_control(
			'empty_text_align',
			[
				'label'     => esc_html__( 'Alignment', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::CHOOSE,
				'options'   => [
					'left'   => [ 'title' => esc_html__( 'Left', 'gather-grove-booking' ), 'icon' => 'eicon-text-align-left' ],
					'center' => [ 'title' => esc_html__( 'Center', 'gather-grove-booking' ), 'icon' => 'eicon-text-align-center' ],
					'right'  => [ 'title' => esc_html__( 'Right', 'gather-grove-booking' ), 'icon' => 'eicon-text-align-right' ],
				],
				'toggle'    => true,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-sessions-list__empty' => 'text-align: {{VALUE}};',
				],
			]
		);

		$this->end_controls_section();
	}

	// ---------------------------------------------------------------------------
	// Render
	// ---------------------------------------------------------------------------

	/**
	 * Renders through SessionsListRenderer — the same body the shortcode and the REST
	 * fragments use (works without Elementor, 1.252.0).
	 */
	protected function render(): void {
		( new SessionsListRenderer( $this->get_settings_for_display(), (string) $this->get_id() ) )->render();
	}

	// ---------------------------------------------------------------------------
	// Editor placeholder
	// ---------------------------------------------------------------------------

	// ---------------------------------------------------------------------------
	// Filter resolution
	// ---------------------------------------------------------------------------

	// ---------------------------------------------------------------------------
	// Date range resolution
	// ---------------------------------------------------------------------------

	// ---------------------------------------------------------------------------
	// Data fetching
	// ---------------------------------------------------------------------------

	// ---------------------------------------------------------------------------
	// List view renderer
	// ---------------------------------------------------------------------------

	// ---------------------------------------------------------------------------
	// Card view renderer
	// ---------------------------------------------------------------------------

	// ---------------------------------------------------------------------------
	// Shared sub-renderers
	// ---------------------------------------------------------------------------

	// ---------------------------------------------------------------------------
	// Helpers
	// ---------------------------------------------------------------------------

	/**
	 * Returns SELECT options for published ggrove_class posts.
	 *
	 * @return array<string, string>
	 */
	private function get_class_options(): array {
		$options = [ '' => esc_html__( '-- Select a class --', 'gather-grove-booking' ) ];

		$posts = get_posts(
			[
				'post_type'      => 'ggrove_class',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
			]
		);

		foreach ( $posts as $post ) {
			$options[ (string) $post->ID ] = get_the_title( $post );
		}

		return $options;
	}

	/**
	 * Returns SELECT options for published ggrove_instructor posts.
	 *
	 * @return array<string, string>
	 */
	private function get_instructor_options(): array {
		$options = [ '' => esc_html__( '-- Select an instructor --', 'gather-grove-booking' ) ];

		$posts = get_posts(
			[
				'post_type'      => 'ggrove_instructor',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
			]
		);

		foreach ( $posts as $post ) {
			$options[ (string) $post->ID ] = get_the_title( $post );
		}

		return $options;
	}

	/**
	 * Returns SELECT options for published ggrove_location posts.
	 *
	 * @return array<string, string>
	 */
	private function get_location_options(): array {
		$options = [ '' => esc_html__( '-- Select a location --', 'gather-grove-booking' ) ];

		$posts = get_posts(
			[
				'post_type'      => 'ggrove_location',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
			]
		);

		foreach ( $posts as $post ) {
			$options[ (string) $post->ID ] = get_the_title( $post );
		}

		return $options;
	}

	/**
	 * Returns SELECT options for a given taxonomy.
	 *
	 * @param string $taxonomy Taxonomy name.
	 *
	 * @return array<string, string>
	 */
	private function get_taxonomy_options( string $taxonomy ): array {
		$options = [ '' => esc_html__( '-- Select --', 'gather-grove-booking' ) ];

		$terms = get_terms(
			[
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'orderby'    => 'name',
				'order'      => 'ASC',
			]
		);

		if ( is_wp_error( $terms ) ) {
			return $options;
		}

		foreach ( $terms as $term ) {
			$options[ (string) $term->term_id ] = $term->name;
		}

		return $options;
	}
}
