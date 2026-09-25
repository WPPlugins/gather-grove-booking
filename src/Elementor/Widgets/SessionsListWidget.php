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

	protected function render(): void {
		$settings = $this->get_settings_for_display();

		$is_edit  = \Elementor\Plugin::$instance->editor->is_edit_mode();

		// Load the booking runtime when Book buttons open the in-page popup
		// (live render only; the editor shows a placeholder).
		if ( ! $is_edit ) {
			$this->gg_maybe_enqueue_booking_modal( $settings );
		}

		// Editor: styleable placeholder unless the studio opted into Real-data
		// preview (editor-real-data arc / rule 117). On the live front end this is
		// always false, so we fall through to the real render below.
		if ( $is_edit && ! $this->gg_preview_real_data( $settings ) ) {
			$this->render_editor_placeholder();
			return;
		}

		$view  = (string) ( $settings['view_mode'] ?? 'list' );
		$limit = max( 1, min( 50, (int) ( $settings['sessions_limit'] ?? 10 ) ) );
		if ( $is_edit ) {
			// Real-data preview: cap the editor canvas to a handful of rows.
			$limit = min( $limit, 6 );
		}

		$filter = $this->resolve_filter( $settings );

		if ( null === $filter ) {
			// Real-data mode with no resolvable filter — auto-detect has no page
			// context inside the editor canvas. Preview ALL upcoming sessions so
			// "Real data" visibly shows the studio's real content; on the live
			// front end this stays the unresolved-filter notice.
			if ( $is_edit ) {
				$filter = [ 'type' => 'all', 'value' => 0 ];
			} else {
				echo '<p>' . esc_html__(
					'Unable to determine which sessions to display. Please select a filter or place this widget on a class, instructor, or location page.',
					'gather-grove-booking'
				) . '</p>';
				return;
			}
		}

		$rows = $this->get_sessions( $filter, $settings, $limit );

		if ( empty( $rows ) ) {
			// Real-data mode with no matching sessions → sample placeholder.
			if ( $is_edit ) {
				$this->render_editor_placeholder();
				return;
			}
			$no_text = (string) ( $settings['no_sessions_text'] ?? '' );
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
			echo wp_kses( $this->gg_widget_wrapper_open(
				$settings,
				array(
					'base'         => 'gg-booking-widget-inner',
					'marker'       => 'gg-booking--gg',
				)
			), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
			echo '<p class="gg-booking-sessions-list__empty">' . esc_html( $no_text ) . '</p></div>';
			return;
		}

		$booking_url = $this->resolve_booking_page_url( $settings );
		$date_format = (string) get_option( 'date_format', 'F j, Y' );
		$time_format = (string) get_option( 'time_format', 'g:i a' );
		$currency    = (string) SettingsManager::get( 'general.currency', 'USD' );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
		echo wp_kses( $this->gg_widget_wrapper_open(
			$settings,
			array(
				'base'         => 'gg-booking-widget-inner',
				'extra'        => $this->gg_interactive_state_class(),
				'marker'       => 'gg-booking--gg',
			)
		), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );

		// One prime for the page of rows: permalinks, images and badge terms
		// below all read the warm cache instead of querying per row.
		RowCachePrimer::prime_session_rows( $rows );

		if ( 'card' === $view ) {
			echo '<div class="gg-booking-sessions-grid">';
			foreach ( $rows as $row ) {
				$this->render_card( $row, $settings, $booking_url, $date_format, $time_format, $currency );
			}
			echo '</div>';
		} else {
			echo '<div class="gg-booking-sessions-list">';
			foreach ( $rows as $row ) {
				$this->render_list_item( $row, $settings, $booking_url, $date_format, $time_format, $currency );
			}
			echo '</div>';
		}

		echo '</div>';
	}

	// ---------------------------------------------------------------------------
	// Editor placeholder
	// ---------------------------------------------------------------------------

	private function render_editor_placeholder(): void {
		$settings  = $this->get_settings_for_display();
		$view_mode = (string) ( $settings['view_mode'] ?? 'list' );

		$show_class_name       = ( $settings['show_class_name'] ?? 'yes' ) === 'yes';
		$show_badges           = ( $settings['show_badges'] ?? 'yes' ) === 'yes';
		$show_date             = ( $settings['show_date'] ?? 'yes' ) === 'yes';
		$show_time             = ( $settings['show_time'] ?? 'yes' ) === 'yes';
		$show_duration         = ( $settings['show_duration'] ?? 'yes' ) === 'yes';
		$show_instructor       = ( $settings['show_instructor'] ?? 'yes' ) === 'yes';
		$show_instructor_image = ( $settings['show_instructor_image'] ?? '' ) === 'yes';
		$show_class_image      = ( $settings['show_class_image'] ?? '' ) === 'yes';
		$show_location         = ( $settings['show_location'] ?? 'yes' ) === 'yes';
		$show_room             = ( $settings['show_room'] ?? '' ) === 'yes';
		$show_price            = ( $settings['show_price'] ?? 'yes' ) === 'yes';
		$show_capacity         = ( $settings['show_capacity'] ?? 'yes' ) === 'yes';
		$show_description       = ( $settings['show_description'] ?? '' ) === 'yes';
		$show_cancelled        = ( $settings['show_cancelled'] ?? '' ) === 'yes';

		// The "No sessions" sample state — the live empty branch, so the
		// `no_sessions_text` colour and alignment controls have something to act
		// on while styling.
		if ( 'empty' === $this->gg_preview_state( $settings ) ) {
			$empty_text = (string) ( $settings['no_sessions_text'] ?? '' );
			if ( '' === trim( $empty_text ) ) {
				$empty_text = __( 'No upcoming sessions.', 'gather-grove-booking' );
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
			echo wp_kses( $this->gg_widget_wrapper_open(
				$settings,
				array(
					'base'   => 'gg-booking-widget-inner',
					'marker' => 'gg-booking--gg',
				)
			), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
			echo '<p class="gg-booking-sessions-list__empty">' . esc_html( $empty_text ) . '</p></div>';
			return;
		}

		// Respect the Book Button Text control in the placeholder too (rule 9) —
		// the live render reads it in render_book_button(). One sample session is
		// FULL so the Full Button Text control and the `--secondary` button style
		// controls have something to act on; the mock previously had none, so
		// both were unstyleable on the canvas.
		$book_label = (string) ( $settings['book_button_text'] ?? '' );
		if ( '' === $book_label ) {
			$book_label = __( 'Book Now', 'gather-grove-booking' );
		}
		$full_label = (string) ( $settings['full_button_text'] ?? '' );
		if ( '' === $full_label ) {
			$full_label = __( 'Join Waitlist', 'gather-grove-booking' );
		}

		$dummy = [
			[
				'day'         => esc_html__( 'Tuesday', 'gather-grove-booking' ),
				'date'        => esc_html__( 'April 15', 'gather-grove-booking' ),
				'time'        => esc_html__( '9:00 AM', 'gather-grove-booking' ),
				'duration'    => DurationFormatter::format( 60 ),
				'class_name'  => esc_html__( 'Morning Yoga Flow', 'gather-grove-booking' ),
				'instructor'  => esc_html__( 'Jane Smith', 'gather-grove-booking' ),
				'location'    => esc_html__( 'Downtown Studio', 'gather-grove-booking' ),
				'room'        => esc_html__( 'Studio A', 'gather-grove-booking' ),
				'description' => esc_html__( 'A gentle flow to start your day — all levels welcome.', 'gather-grove-booking' ),
				'type'        => esc_html__( 'Class', 'gather-grove-booking' ),
				'level'       => esc_html__( 'All Levels', 'gather-grove-booking' ),
				'price'       => '$18.00',
				'spots'       => esc_html__( '8 spots left', 'gather-grove-booking' ),
				'color'       => '#5c7a5c',
			],
			[
				'day'         => esc_html__( 'Thursday', 'gather-grove-booking' ),
				'date'        => esc_html__( 'April 17', 'gather-grove-booking' ),
				'time'        => esc_html__( '6:00 PM', 'gather-grove-booking' ),
				'duration'    => DurationFormatter::format( 90 ),
				'class_name'  => esc_html__( 'Evening Vinyasa', 'gather-grove-booking' ),
				'instructor'  => esc_html__( 'Mark Johnson', 'gather-grove-booking' ),
				'location'    => esc_html__( 'North Studio', 'gather-grove-booking' ),
				'room'        => esc_html__( 'Main Hall', 'gather-grove-booking' ),
				'description' => esc_html__( 'Build heat with a dynamic, breath-linked sequence.', 'gather-grove-booking' ),
				'type'        => esc_html__( 'Workshop', 'gather-grove-booking' ),
				'level'       => esc_html__( 'Intermediate', 'gather-grove-booking' ),
				'price'       => '$24.00',
				'spots'       => esc_html__( 'Full', 'gather-grove-booking' ),
				'is_full'     => true,
				'color'       => '#7a5c5c',
			],
			[
				'day'         => esc_html__( 'Saturday', 'gather-grove-booking' ),
				'date'        => esc_html__( 'April 19', 'gather-grove-booking' ),
				'time'        => esc_html__( '10:00 AM', 'gather-grove-booking' ),
				'duration'    => DurationFormatter::format( 60 ),
				'class_name'  => esc_html__( 'Weekend Flow', 'gather-grove-booking' ),
				'instructor'  => esc_html__( 'Jane Smith', 'gather-grove-booking' ),
				'location'    => esc_html__( 'Downtown Studio', 'gather-grove-booking' ),
				'room'        => esc_html__( 'Studio B', 'gather-grove-booking' ),
				'description' => esc_html__( 'Unwind into the weekend with a balanced practice.', 'gather-grove-booking' ),
				'type'        => esc_html__( 'Class', 'gather-grove-booking' ),
				'level'       => esc_html__( 'Beginner', 'gather-grove-booking' ),
				'price'       => '$15.00',
				'spots'       => esc_html__( '12 spots left', 'gather-grove-booking' ),
				'color'       => '#5c6e7a',
			],
		];

		if ( $show_cancelled ) {
			$dummy[] = [
				'day'         => esc_html__( 'Thursday', 'gather-grove-booking' ),
				'date'        => esc_html__( 'April 17', 'gather-grove-booking' ),
				'time'        => esc_html__( '7:00 PM', 'gather-grove-booking' ),
				'duration'    => DurationFormatter::format( 45 ),
				'class_name'  => esc_html__( 'Evening Meditation', 'gather-grove-booking' ),
				'instructor'  => esc_html__( 'Jane Smith', 'gather-grove-booking' ),
				'location'    => esc_html__( 'Studio A', 'gather-grove-booking' ),
				'room'        => esc_html__( 'Studio A', 'gather-grove-booking' ),
				'description' => esc_html__( 'A quiet, guided sit to close the day.', 'gather-grove-booking' ),
				'type'        => esc_html__( 'Class', 'gather-grove-booking' ),
				'level'       => esc_html__( 'All Levels', 'gather-grove-booking' ),
				'price'       => '$12.00',
				'spots'       => '',
				'color'       => '#9ca3af',
				'status'      => 'cancelled',
			];
		}

		$placeholder_img = (string) \Elementor\Utils::get_placeholder_image_src();

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
		echo wp_kses( $this->gg_widget_wrapper_open(
			$settings,
			array(
				'base'         => 'gg-booking-widget-inner',
				'extra'        => $this->gg_interactive_state_class(),
				'marker'       => 'gg-booking--gg',
			)
		), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );

		if ( 'card' === $view_mode ) {
			echo '<div class="gg-booking-sessions-grid">';
			foreach ( $dummy as $s ) {
				$is_cancelled = ( $s['status'] ?? 'scheduled' ) === 'cancelled';
				$card_class   = 'gg-booking-sessions-card' . ( $is_cancelled ? ' gg-booking-session--cancelled' : '' );
				echo '<div class="' . esc_attr( $card_class ) . '" style="border-left-color: ' . esc_attr( $s['color'] ) . ';">';
				if ( $is_cancelled ) {
					echo '<div class="gg-booking-sessions-card__cancelled-notice"><span class="gg-badge gg-badge--cancelled">' . esc_html__( 'Cancelled', 'gather-grove-booking' ) . '</span></div>';
				}
				if ( $show_class_image ) {
					echo '<div class="gg-booking-sessions-card__image"><img class="gg-booking-sessions-card__img--placeholder" src="' . esc_url( $placeholder_img ) . '" alt="" /></div>';
				}
				echo '<div class="gg-booking-sessions-card__body">';
				if ( $show_badges ) {
					echo '<div class="gg-booking-sessions-card__badges">';
					echo '<span class="gg-badge gg-badge--type">' . esc_html( $s['type'] ) . '</span>';
					echo '<span class="gg-badge gg-badge--level">' . esc_html( $s['level'] ) . '</span>';
					if ( $is_cancelled ) {
						echo '<span class="gg-badge gg-badge--cancelled gg-booking-session--cancelled-badge">' . esc_html__( 'Cancelled', 'gather-grove-booking' ) . '</span>';
					}
					echo '</div>';
				}
				if ( $show_class_name ) {
					echo '<h3 class="gg-booking-sessions-card__title">' . esc_html( $s['class_name'] ) . '</h3>';
				}
				$when = $this->build_when_string( $s, $show_date, $show_time, $show_duration );
				if ( '' !== $when ) {
					echo '<div class="gg-booking-sessions-card__date">' . esc_html( $when ) . '</div>';
				}
				if ( $show_instructor ) {
					echo '<div class="gg-booking-sessions-card__instructor">';
					if ( $show_instructor_image ) {
						echo '<img class="gg-booking-sessions-card__instructor-photo" src="' . esc_url( $placeholder_img ) . '" alt="" />';
					}
					echo esc_html( $s['instructor'] ) . '</div>';
				}
				if ( $show_location ) {
					echo '<div class="gg-booking-sessions-card__location">' . esc_html( $s['location'] ) . '</div>';
				}
				if ( $show_room ) {
					echo '<div class="gg-booking-sessions-card__room">' . esc_html( $s['room'] ) . '</div>';
				}
				if ( $show_description ) {
					echo '<div class="gg-booking-sessions-card__description">' . esc_html( $s['description'] ) . '</div>';
				}
				echo '<div class="gg-booking-sessions-card__footer">';
				if ( $show_price && ! $is_cancelled ) {
					echo '<div class="gg-booking-sessions-card__price">' . esc_html( $s['price'] ) . '</div>';
				}
				if ( $show_capacity && ! $is_cancelled ) {
					echo '<div class="gg-booking-sessions-card__capacity">' . esc_html( $s['spots'] ) . '</div>';
				}
				if ( $is_cancelled ) {
					echo '<span class="gg-badge gg-badge--cancelled">' . esc_html__( 'Cancelled', 'gather-grove-booking' ) . '</span>';
				} elseif ( ! empty( $s['is_full'] ) ) {
					echo '<a href="#" class="gg-booking-btn gg-booking-btn--secondary">' . esc_html( $full_label ) . '</a>';
				} else {
					echo '<a href="#" class="gg-booking-btn gg-booking-btn--primary">' . esc_html( $book_label ) . '</a>';
				}
				echo '</div>';
				echo '</div></div>';
			}
			echo '</div>';
		} else {
			echo '<div class="gg-booking-sessions-list">';
			foreach ( $dummy as $s ) {
				$is_cancelled = ( $s['status'] ?? 'scheduled' ) === 'cancelled';
				$item_class   = 'gg-booking-sessions-list__item' . ( $is_cancelled ? ' gg-booking-session--cancelled' : '' );
				echo '<div class="' . esc_attr( $item_class ) . '" style="border-left-color: ' . esc_attr( $s['color'] ) . ';">';
				if ( $show_class_image ) {
					echo '<div class="gg-booking-sessions-list__image"><img class="gg-booking-sessions-list__img--placeholder" src="' . esc_url( $placeholder_img ) . '" alt="" /></div>';
				}
				echo '<div class="gg-booking-sessions-list__date-block">';
				if ( $show_date ) {
					echo '<span class="gg-booking-sessions-list__day">' . esc_html( $s['day'] ) . '</span>';
					echo '<span class="gg-booking-sessions-list__date">' . esc_html( $s['date'] ) . '</span>';
				}
				if ( $show_time ) {
					echo '<span class="gg-booking-sessions-list__time">' . esc_html( $s['time'] ) . '</span>';
				}
				if ( $show_duration ) {
					echo '<span class="gg-booking-sessions-list__duration">' . esc_html( $s['duration'] ) . '</span>';
				}
				echo '</div>';
				echo '<div class="gg-booking-sessions-list__info">';
				if ( $show_badges ) {
					echo '<div class="gg-booking-sessions-list__badges">';
					echo '<span class="gg-badge gg-badge--type">' . esc_html( $s['type'] ) . '</span>';
					echo '<span class="gg-badge gg-badge--level">' . esc_html( $s['level'] ) . '</span>';
					if ( $is_cancelled ) {
						echo '<span class="gg-badge gg-badge--cancelled gg-booking-session--cancelled-badge">' . esc_html__( 'Cancelled', 'gather-grove-booking' ) . '</span>';
					}
					echo '</div>';
				}
				if ( $show_class_name ) {
					echo '<div class="gg-booking-sessions-list__class-name">' . esc_html( $s['class_name'] ) . '</div>';
				}
				if ( $show_instructor ) {
					echo '<div class="gg-booking-sessions-list__instructor">';
					if ( $show_instructor_image ) {
						echo '<img class="gg-booking-sessions-list__instructor-photo" src="' . esc_url( $placeholder_img ) . '" alt="" />';
					}
					echo esc_html( $s['instructor'] ) . '</div>';
				}
				if ( $show_location ) {
					echo '<div class="gg-booking-sessions-list__location">' . esc_html( $s['location'] ) . '</div>';
				}
				if ( $show_room ) {
					echo '<div class="gg-booking-sessions-list__room">' . esc_html( $s['room'] ) . '</div>';
				}
				if ( $show_description ) {
					echo '<div class="gg-booking-sessions-list__description">' . esc_html( $s['description'] ) . '</div>';
				}
				echo '</div>';
				echo '<div class="gg-booking-sessions-list__action">';
				if ( $show_price && ! $is_cancelled ) {
					echo '<div class="gg-booking-sessions-list__price">' . esc_html( $s['price'] ) . '</div>';
				}
				if ( $show_capacity && ! $is_cancelled ) {
					echo '<div class="gg-booking-sessions-list__capacity">' . esc_html( $s['spots'] ) . '</div>';
				}
				if ( $is_cancelled ) {
					echo '<span class="gg-badge gg-badge--cancelled">' . esc_html__( 'Cancelled', 'gather-grove-booking' ) . '</span>';
				} elseif ( ! empty( $s['is_full'] ) ) {
					echo '<a href="#" class="gg-booking-btn gg-booking-btn--secondary">' . esc_html( $full_label ) . '</a>';
				} else {
					echo '<a href="#" class="gg-booking-btn gg-booking-btn--primary">' . esc_html( $book_label ) . '</a>';
				}
				echo '</div>';
				echo '</div>';
			}
			echo '</div>';
		}

		echo '</div>';
	}

	// ---------------------------------------------------------------------------
	// Filter resolution
	// ---------------------------------------------------------------------------

	/**
	 * Resolves the filter settings into a structured array for the query builder.
	 *
	 * @param array<string, mixed> $settings Widget settings.
	 *
	 * @return array{type: string, value: int|int[]}|null Null when auto-detect fails.
	 */
	private function resolve_filter( array $settings ): ?array {
		$filter_by = (string) ( $settings['filter_by'] ?? 'auto' );

		switch ( $filter_by ) {
			case 'all':
				return [ 'type' => 'all', 'value' => 0 ];

			case 'class':
				$class_id = absint( $settings['filter_class_id'] ?? 0 );
				return $class_id > 0 ? [ 'type' => 'class', 'value' => $class_id ] : null;

			case 'instructor':
				$instructor_id = absint( $settings['filter_instructor_id'] ?? 0 );
				return $instructor_id > 0 ? [ 'type' => 'instructor', 'value' => $instructor_id ] : null;

			case 'location':
				$location_id = absint( $settings['filter_location_id'] ?? 0 );
				return $location_id > 0 ? [ 'type' => 'location', 'value' => $location_id ] : null;

			case 'type':
				return $this->resolve_taxonomy_filter( 'ggrove_class_type', absint( $settings['filter_type_id'] ?? 0 ) );

			case 'category':
				return $this->resolve_taxonomy_filter( 'ggrove_class_category', absint( $settings['filter_category_id'] ?? 0 ) );

			case 'level':
				return $this->resolve_taxonomy_filter( 'ggrove_class_level', absint( $settings['filter_level_id'] ?? 0 ) );

			case 'auto':
			default:
				return $this->resolve_auto_filter();
		}
	}

	/**
	 * Resolves a taxonomy filter to a list of class IDs.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @param int    $term_id  Term ID.
	 *
	 * @return array{type: string, value: int[]}|null
	 */
	private function resolve_taxonomy_filter( string $taxonomy, int $term_id ): ?array {
		if ( $term_id <= 0 ) {
			return null;
		}

		// Cascades to descendant terms for hierarchical taxonomies (see
		// SessionQuery::class_ids_for_term).
		$class_ids = SessionQuery::class_ids_for_term( $term_id, $taxonomy );

		return [ 'type' => 'class_ids', 'value' => $class_ids ];
	}

	/**
	 * Auto-detects the filter from the current queried object.
	 *
	 * @return array{type: string, value: int|int[]}|null
	 */
	private function resolve_auto_filter(): ?array {
		$queried = get_queried_object();

		if ( $queried instanceof \WP_Post ) {
			switch ( $queried->post_type ) {
				case 'ggrove_class':
					return [ 'type' => 'class', 'value' => (int) $queried->ID ];
				case 'ggrove_instructor':
					return [ 'type' => 'instructor', 'value' => (int) $queried->ID ];
				case 'ggrove_location':
					return [ 'type' => 'location', 'value' => (int) $queried->ID ];
			}
		}

		if ( $queried instanceof \WP_Term ) {
			$taxonomy_map = [
				'ggrove_class_type'     => 'ggrove_class_type',
				'ggrove_class_category' => 'ggrove_class_category',
				'ggrove_class_level'    => 'ggrove_class_level',
			];

			if ( isset( $taxonomy_map[ $queried->taxonomy ] ) ) {
				return $this->resolve_taxonomy_filter( $queried->taxonomy, (int) $queried->term_id );
			}
		}

		return null;
	}

	// ---------------------------------------------------------------------------
	// Date range resolution
	// ---------------------------------------------------------------------------

	/**
	 * Returns UTC start and end datetime strings for the selected date range.
	 *
	 * @param string $range One of: upcoming, today, week, month.
	 *
	 * @return array{start: string, end: string} UTC datetime strings (Y-m-d H:i:s).
	 */
	private function resolve_date_range( string $range ): array {
		$site_tz = DateTimeHelper::get_site_timezone();

		try {
			$tz       = new \DateTimeZone( $site_tz );
			$now_local = new \DateTimeImmutable( 'now', $tz );
		} catch ( \Exception $e ) {
			$tz        = new \DateTimeZone( 'UTC' );
			$now_local = new \DateTimeImmutable( 'now', $tz );
		}

		$now_utc = DateTimeHelper::format_for_db( DateTimeHelper::now_utc() );

		switch ( $range ) {
			case 'today':
				$end_local = $now_local->setTime( 23, 59, 59 );
				$end_utc   = DateTimeHelper::format_for_db( DateTimeHelper::to_utc( $end_local ) );
				return [ 'start' => $now_utc, 'end' => $end_utc ];

			case 'week':
				$day_of_week = (int) $now_local->format( 'N' ); // 1=Mon, 7=Sun
				$days_to_end = 7 - $day_of_week;
				$end_local   = $now_local->modify( "+{$days_to_end} days" )->setTime( 23, 59, 59 );
				$end_utc     = DateTimeHelper::format_for_db( DateTimeHelper::to_utc( $end_local ) );
				return [ 'start' => $now_utc, 'end' => $end_utc ];

			case 'month':
				$end_local = $now_local->modify( 'last day of this month' )->setTime( 23, 59, 59 );
				$end_utc   = DateTimeHelper::format_for_db( DateTimeHelper::to_utc( $end_local ) );
				return [ 'start' => $now_utc, 'end' => $end_utc ];

			case 'custom':
				$custom_start = (string) ( $this->get_settings_for_display()['custom_start_date'] ?? '' );
				if ( '' !== $custom_start ) {
					$start_dt = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i', $custom_start, $tz );
					if ( false !== $start_dt ) {
						$start_utc = DateTimeHelper::format_for_db( DateTimeHelper::to_utc( $start_dt ) );
						$now_utc   = $start_utc;
					}
				}
				$end_local = $now_local->modify( '+2 years' )->setTime( 23, 59, 59 );
				$end_utc   = DateTimeHelper::format_for_db( DateTimeHelper::to_utc( $end_local ) );
				return [ 'start' => $now_utc, 'end' => $end_utc ];

			case 'upcoming':
			default:
				$end_local = $now_local->modify( '+180 days' )->setTime( 23, 59, 59 );
				$end_utc   = DateTimeHelper::format_for_db( DateTimeHelper::to_utc( $end_local ) );
				return [ 'start' => $now_utc, 'end' => $end_utc ];
		}
	}

	// ---------------------------------------------------------------------------
	// Data fetching
	// ---------------------------------------------------------------------------

	/**
	 * Fetches sessions matching the resolved filter and date range.
	 *
	 * @param array{type: string, value: int|int[]} $filter   Resolved filter.
	 * @param array<string, mixed>                  $settings Widget settings.
	 * @param int                                   $limit    Max rows.
	 *
	 * @return array<int, object>
	 */
	private function get_sessions( array $filter, array $settings, int $limit ): array {
		global $wpdb;

		$date_range_key = (string) ( $settings['date_range'] ?? 'upcoming' );
		$range          = $this->resolve_date_range( $date_range_key );

		// Shared filter/status/date/private composition — the literal form of
		// SessionQuery::compile(): ONE fixed statement with every optional
		// filter bound as a ( flag = 0 OR … ) pair, so $wpdb->prepare() receives
		// a literal string (wp.org PreparedSQL). The same clauses appear in
		// ScheduleWidget / ScheduleFragmentController / SessionsCalendarController
		// — keep them in step. The SELECT below JOINs postmeta as pm_private so
		// the private-listing exclusion applies. Date lower bound is exclusive
		// (>) here — the SessionsList convention.
		$show_cancelled = ( $settings['show_cancelled'] ?? '' ) === 'yes';
		$status_csv     = $show_cancelled ? 'scheduled,cancelled' : 'scheduled';
		$start_utc      = DateTimeHelper::db_lower_bound( (string) $range['start'] );
		$end_utc        = DateTimeHelper::db_upper_bound( (string) $range['end'] );

		// Exactly one of these filters is active per widget instance; the
		// inactive ones are bound as 0 / '' and their clause folds to TRUE. An
		// explicit class list rides on FIND_IN_SET( s.class_id, %s ).
		$q_instructor = 0;
		$q_location   = 0;
		$class_flag   = 0;
		$class_csv    = '';

		switch ( $filter['type'] ) {
			case 'class':
				$class_flag = 1;
				$class_csv  = (string) (int) $filter['value'];
				break;

			case 'instructor':
				$q_instructor = max( 0, (int) $filter['value'] );
				break;

			case 'location':
				$q_location = max( 0, (int) $filter['value'] );
				break;

			case 'class_ids':
				$ids = (array) $filter['value'];
				if ( empty( $ids ) ) {
					return [];
				}
				$class_flag = 1;
				$class_csv  = implode( ',', array_map( 'intval', array_values( $ids ) ) );
				break;

			case 'all':
			default:
				// No additional filter.
				break;
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT s.id, s.uuid, s.class_id, s.instructor_id, s.location_id, s.room_id,
					s.start_datetime, s.end_datetime, s.capacity, s.seats_taken, s.status,
					p.post_title AS class_name,
					ip.post_title AS instructor_name,
					lp.post_title AS location_name,
					rp.post_title AS room_name,
					pm_color.meta_value AS class_color,
					pm_price.meta_value AS class_price,
					pm_duration.meta_value AS class_duration,
					pm_photo.meta_value AS instructor_photo_id
				 FROM %i s
				 INNER JOIN {$wpdb->posts} p ON s.class_id = p.ID AND p.post_status = 'publish'
				 LEFT JOIN {$wpdb->posts} ip ON s.instructor_id = ip.ID
				 LEFT JOIN {$wpdb->posts} lp ON s.location_id = lp.ID
				 LEFT JOIN {$wpdb->posts} rp ON s.room_id = rp.ID
				 LEFT JOIN {$wpdb->postmeta} pm_color ON s.class_id = pm_color.post_id AND pm_color.meta_key = 'gg_class_color'
				 LEFT JOIN {$wpdb->postmeta} pm_price ON s.class_id = pm_price.post_id AND pm_price.meta_key = 'gg_class_price_dropin'
				 LEFT JOIN {$wpdb->postmeta} pm_duration ON s.class_id = pm_duration.post_id AND pm_duration.meta_key = 'gg_class_duration_minutes'
				 LEFT JOIN {$wpdb->postmeta} pm_photo ON s.instructor_id = pm_photo.post_id AND pm_photo.meta_key = 'gg_instructor_photo_id'
				 LEFT JOIN {$wpdb->postmeta} pm_private ON s.class_id = pm_private.post_id AND pm_private.meta_key = 'gg_class_is_private'
				 WHERE FIND_IN_SET( s.status, %s )
				   AND s.start_datetime > %s
				   AND s.start_datetime <= %s
				   AND ( %d = 0 OR s.instructor_id = %d )
				   AND ( %d = 0 OR s.location_id = %d )
				   AND ( %d = 0 OR FIND_IN_SET( s.class_id, %s ) )
				   AND ( pm_private.meta_value IS NULL OR pm_private.meta_value != '1' )
				 ORDER BY s.start_datetime ASC
				 LIMIT %d",
				DbTables::sessions(),
				$status_csv,
				$start_utc,
				$end_utc,
				$q_instructor,
				$q_instructor,
				$q_location,
				$q_location,
				$class_flag,
				$class_csv,
				$limit
			)
		);

		return is_array( $rows ) ? $rows : [];
	}

	// ---------------------------------------------------------------------------
	// List view renderer
	// ---------------------------------------------------------------------------

	/**
	 * @param object               $row         Session row with joined data.
	 * @param array<string, mixed> $settings    Widget settings.
	 * @param string               $booking_url Resolved booking page URL.
	 * @param string               $date_format PHP date format.
	 * @param string               $time_format PHP time format.
	 * @param string               $currency    ISO 4217 currency code.
	 */
	private function render_list_item( object $row, array $settings, string $booking_url, string $date_format, string $time_format, string $currency ): void {
		$capacity        = (int) $row->capacity;
		$seats_taken     = (int) $row->seats_taken;
		$is_unlimited    = CapacityService::is_unlimited( $capacity );
		$seats_remaining = max( 0, $capacity - $seats_taken );
		$is_full         = CapacityService::is_full( $capacity, $seats_taken );

		$class_color = ClassColorHelper::resolve( (int) $row->class_id );

		$site_tz = DateTimeHelper::get_site_timezone();
		$local   = null;
		try {
			$dt    = DateTimeHelper::from_db( (string) $row->start_datetime );
			$local = DateTimeHelper::to_local( $dt, $site_tz );
		} catch ( \Throwable $e ) {
			// Fallback — show raw.
		}

		$show_date     = 'yes' === ( $settings['show_date'] ?? 'yes' );
		$show_time     = 'yes' === ( $settings['show_time'] ?? 'yes' );
		$show_duration = 'yes' === ( $settings['show_duration'] ?? 'yes' );
		$duration      = DateTimeHelper::session_duration_minutes(
			(string) $row->start_datetime,
			isset( $row->end_datetime ) ? (string) $row->end_datetime : null,
			(int) ( $row->class_duration ?? 0 )
		);
		$is_cancelled  = 'cancelled' === ( $row->status ?? '' );
		$item_class    = 'gg-booking-sessions-list__item' . ( $is_cancelled ? ' gg-booking-session--cancelled' : '' );

		echo '<div class="' . esc_attr( $item_class ) . '" style="border-left: 4px solid ' . esc_attr( $class_color ) . ';" data-session-id="' . esc_attr( (string) $row->id ) . '">';

		// IMAGE (optional, leftmost).
		if ( 'yes' === ( $settings['show_class_image'] ?? '' ) ) {
			$image_html = $this->get_class_image_html( (int) $row->class_id, $settings, 'list', 'thumbnail' );
			if ( '' !== $image_html ) {
				echo wp_kses( '<div class="gg-booking-sessions-list__image">' . $image_html . '</div>', \GatherGrove\Booking\Utilities\WidgetKses::allowed() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
		}

		// LEFT ZONE — Date/Time/Duration.
		echo '<div class="gg-booking-sessions-list__date-block">';
		if ( $local && $show_date ) {
			echo '<span class="gg-booking-sessions-list__day">' . esc_html( $local->format( 'l' ) ) . '</span>';
			echo '<span class="gg-booking-sessions-list__date">' . esc_html( $local->format( 'F j' ) ) . '</span>';
		}
		if ( $local && $show_time ) {
			echo '<span class="gg-booking-sessions-list__time">' . esc_html( $local->format( (string) get_option( 'time_format', 'g:i A' ) ) ) . '</span>';
		}
		if ( $show_duration && $duration > 0 ) {
			echo '<span class="gg-booking-sessions-list__duration">' . esc_html( DurationFormatter::format( $duration ) ) . '</span>';
		}
		echo '</div>';

		// MIDDLE ZONE — Class info.
		echo '<div class="gg-booking-sessions-list__info">';

		// Badges (above the title, per canonical order).
		if ( 'yes' === ( $settings['show_badges'] ?? 'yes' ) ) {
			$class_id = (int) $row->class_id;
			$badges   = '';
			$types    = ClassTerms::get( $class_id, 'ggrove_class_type' );
			if ( ! empty( $types ) && ! is_wp_error( $types ) ) {
				$badges .= '<span class="gg-badge gg-badge--type">' . esc_html( $types[0]->name ) . '</span>';
			}
			$levels = ClassTerms::get( $class_id, 'ggrove_class_level' );
			if ( ! empty( $levels ) && ! is_wp_error( $levels ) ) {
				$badges .= '<span class="gg-badge gg-badge--level">' . esc_html( $levels[0]->name ) . '</span>';
			}
			$ages = ClassTerms::get( $class_id, 'ggrove_class_age' );
			if ( ! empty( $ages ) && ! is_wp_error( $ages ) ) {
				$badges .= '<span class="gg-badge gg-badge--age">' . esc_html( $ages[0]->name ) . '</span>';
			}
			if ( $is_cancelled ) {
				$badges .= '<span class="gg-badge gg-badge--cancelled gg-booking-session--cancelled-badge">' . esc_html__( 'Cancelled', 'gather-grove-booking' ) . '</span>';
			}
			if ( '' !== $badges ) {
				echo wp_kses( '<div class="gg-booking-sessions-list__badges">' . $badges . '</div>', \GatherGrove\Booking\Utilities\WidgetKses::allowed() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
		}

		// Class name.
		if ( 'yes' === ( $settings['show_class_name'] ?? '' ) && ! empty( $row->class_name ) ) {
			$class_url = get_permalink( (int) $row->class_id );
			echo '<div class="gg-booking-sessions-list__class-name">';
			if ( $class_url ) {
				echo '<a href="' . esc_url( $class_url ) . '">' . esc_html( (string) $row->class_name ) . '</a>';
			} else {
				echo esc_html( (string) $row->class_name );
			}
			echo '</div>';
		}

		// Instructor.
		if ( 'yes' === ( $settings['show_instructor'] ?? '' ) && ! empty( $row->instructor_name ) ) {
			echo '<div class="gg-booking-sessions-list__instructor">';
			if ( 'yes' === ( $settings['show_instructor_image'] ?? '' ) ) {
				$photo_id = (int) ( $row->instructor_photo_id ?? 0 );
				if ( $photo_id > 0 ) {
					echo wp_get_attachment_image( $photo_id, [ 32, 32 ], false, [ 'class' => 'gg-booking-sessions-list__instructor-photo' ] );
				}
			}
			$instructor_url = $row->instructor_id ? get_permalink( (int) $row->instructor_id ) : '';
			if ( $instructor_url ) {
				echo '<a href="' . esc_url( $instructor_url ) . '">' . esc_html( (string) $row->instructor_name ) . '</a>';
			} else {
				echo esc_html( (string) $row->instructor_name );
			}
			// Team Teaching: append "with B & C" when the session has co-instructors.
			$gg_co = \GatherGrove\Booking\Services\SessionInstructors::co_for_session_named( (int) $row->id );
			if ( ! empty( $gg_co ) ) {
				echo ' <span class="gg-booking-sessions-list__co-instructors">'
					. esc_html( \GatherGrove\Booking\Services\SessionInstructors::with_clause( array_column( $gg_co, 'name' ) ) )
					. '</span>';
			}
			echo '</div>';
		}

		// Location.
		if ( 'yes' === ( $settings['show_location'] ?? '' ) && ! empty( $row->location_name ) ) {
			echo '<div class="gg-booking-sessions-list__location">';
			$location_url = $row->location_id ? get_permalink( (int) $row->location_id ) : '';
			if ( $location_url ) {
				echo '<a href="' . esc_url( $location_url ) . '">' . esc_html( (string) $row->location_name ) . '</a>';
			} else {
				echo esc_html( (string) $row->location_name );
			}
			echo '</div>';
		}

		// Room.
		if ( 'yes' === ( $settings['show_room'] ?? '' ) && ! empty( $row->room_name ) ) {
			$room_url = $row->room_id ? get_permalink( (int) $row->room_id ) : '';
			echo '<div class="gg-booking-sessions-list__room">';
			if ( $room_url ) {
				echo '<a href="' . esc_url( $room_url ) . '">' . esc_html( (string) $row->room_name ) . '</a>';
			} else {
				echo esc_html( (string) $row->room_name );
			}
			echo '</div>';
		}

		// Description.
		if ( 'yes' === ( $settings['show_description'] ?? '' ) ) {
			$desc = $this->get_class_description( (int) $row->class_id );
			if ( '' !== $desc ) {
				echo '<div class="gg-booking-sessions-list__description">' . esc_html( $desc ) . '</div>';
			}
		}

		echo '</div>'; // .info

		// RIGHT ZONE — Action. Price above Capacity (canonical order).
		echo '<div class="gg-booking-sessions-list__action">';

		// Price.
		$price_display = ClassPrice::display( (int) $row->class_id );
		if ( 'yes' === ( $settings['show_price'] ?? '' ) && ! $is_cancelled && '' !== $price_display ) {
			echo '<div class="gg-booking-sessions-list__price">' . esc_html( $price_display ) . '</div>';
		}

		// Capacity.
		if ( 'yes' === ( $settings['show_capacity'] ?? '' ) && ! $is_cancelled ) {
			if ( $is_full ) {
				echo '<div class="gg-booking-sessions-list__capacity"><span class="gg-badge gg-badge--full">' . esc_html__( 'Full', 'gather-grove-booking' ) . '</span></div>';
			} elseif ( $is_unlimited ) {
				echo '<div class="gg-booking-sessions-list__capacity">' . esc_html__( 'Open', 'gather-grove-booking' ) . '</div>';
			} else {
				echo '<div class="gg-booking-sessions-list__capacity">' . esc_html(
					sprintf(
						/* translators: %d: spots remaining */
						_n( '%d spot left', '%d spots left', $seats_remaining, 'gather-grove-booking' ),
						$seats_remaining
					)
				) . '</div>';
			}
		}

		// Book / Waitlist button (or Cancelled badge).
		if ( $is_cancelled ) {
			echo '<span class="gg-badge gg-badge--cancelled">' . esc_html__( 'Cancelled', 'gather-grove-booking' ) . '</span>';
		} else {
			$this->render_book_button( $row, $settings, $booking_url, $is_full );
		}

		echo '</div>'; // .action
		echo '</div>'; // .item
	}

	// ---------------------------------------------------------------------------
	// Card view renderer
	// ---------------------------------------------------------------------------

	/**
	 * @param object               $row         Session row with joined data.
	 * @param array<string, mixed> $settings    Widget settings.
	 * @param string               $booking_url Resolved booking page URL.
	 * @param string               $date_format PHP date format.
	 * @param string               $time_format PHP time format.
	 * @param string               $currency    ISO 4217 currency code.
	 */
	private function render_card( object $row, array $settings, string $booking_url, string $date_format, string $time_format, string $currency ): void {
		$capacity        = (int) $row->capacity;
		$seats_taken     = (int) $row->seats_taken;
		$is_unlimited    = CapacityService::is_unlimited( $capacity );
		$seats_remaining = max( 0, $capacity - $seats_taken );
		$is_full         = CapacityService::is_full( $capacity, $seats_taken );

		$color        = ClassColorHelper::resolve( (int) $row->class_id );
		$is_cancelled = 'cancelled' === ( $row->status ?? '' );
		$card_class   = 'gg-booking-sessions-card' . ( $is_cancelled ? ' gg-booking-session--cancelled' : '' );

		echo '<div class="' . esc_attr( $card_class ) . '" style="border-left-style: solid; border-left-color: ' . esc_attr( $color ) . ';">';

		if ( $is_cancelled ) {
			echo '<div class="gg-booking-sessions-card__cancelled-notice"><span class="gg-badge gg-badge--cancelled">' . esc_html__( 'Cancelled', 'gather-grove-booking' ) . '</span></div>';
		}

		// Class image.
		if ( 'yes' === ( $settings['show_class_image'] ?? '' ) ) {
			$image_html = $this->get_class_image_html( (int) $row->class_id, $settings, 'card', 'medium' );
			if ( '' !== $image_html ) {
				echo wp_kses( '<div class="gg-booking-sessions-card__image">' . $image_html . '</div>', \GatherGrove\Booking\Utilities\WidgetKses::allowed() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
		}

		echo '<div class="gg-booking-sessions-card__body">';

		// Badges (above the title, per canonical order).
		if ( 'yes' === ( $settings['show_badges'] ?? 'yes' ) ) {
			$class_id = (int) $row->class_id;
			$badges   = '';
			$types    = ClassTerms::get( $class_id, 'ggrove_class_type' );
			if ( ! empty( $types ) && ! is_wp_error( $types ) ) {
				$badges .= '<span class="gg-badge gg-badge--type">' . esc_html( $types[0]->name ) . '</span>';
			}
			$levels = ClassTerms::get( $class_id, 'ggrove_class_level' );
			if ( ! empty( $levels ) && ! is_wp_error( $levels ) ) {
				$badges .= '<span class="gg-badge gg-badge--level">' . esc_html( $levels[0]->name ) . '</span>';
			}
			$ages = ClassTerms::get( $class_id, 'ggrove_class_age' );
			if ( ! empty( $ages ) && ! is_wp_error( $ages ) ) {
				$badges .= '<span class="gg-badge gg-badge--age">' . esc_html( $ages[0]->name ) . '</span>';
			}
			if ( $is_cancelled ) {
				$badges .= '<span class="gg-badge gg-badge--cancelled gg-booking-session--cancelled-badge">' . esc_html__( 'Cancelled', 'gather-grove-booking' ) . '</span>';
			}
			if ( '' !== $badges ) {
				echo wp_kses( '<div class="gg-booking-sessions-card__badges">' . $badges . '</div>', \GatherGrove\Booking\Utilities\WidgetKses::allowed() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
		}

		// Class name.
		if ( 'yes' === ( $settings['show_class_name'] ?? '' ) && ! empty( $row->class_name ) ) {
			$class_url = get_permalink( (int) $row->class_id );
			echo '<h3 class="gg-booking-sessions-card__title">';
			if ( $class_url ) {
				echo '<a href="' . esc_url( $class_url ) . '">' . esc_html( (string) $row->class_name ) . '</a>';
			} else {
				echo esc_html( (string) $row->class_name );
			}
			echo '</h3>';
		}

		// Date / Time / Duration.
		$show_date     = 'yes' === ( $settings['show_date'] ?? 'yes' );
		$show_time     = 'yes' === ( $settings['show_time'] ?? 'yes' );
		$show_duration = 'yes' === ( $settings['show_duration'] ?? 'yes' );
		$card_duration = DateTimeHelper::session_duration_minutes(
			(string) $row->start_datetime,
			isset( $row->end_datetime ) ? (string) $row->end_datetime : null,
			(int) ( $row->class_duration ?? 0 )
		);
		$when          = $this->build_card_when( (string) $row->start_datetime, $card_duration, $show_date, $show_time, $show_duration, $date_format, $time_format );
		if ( '' !== $when ) {
			echo '<div class="gg-booking-sessions-card__date">' . esc_html( $when ) . '</div>';
		}

		// Instructor.
		if ( 'yes' === ( $settings['show_instructor'] ?? '' ) && ! empty( $row->instructor_name ) ) {
			echo '<div class="gg-booking-sessions-card__instructor">';
			if ( 'yes' === ( $settings['show_instructor_image'] ?? '' ) ) {
				$photo_id = (int) ( $row->instructor_photo_id ?? 0 );
				if ( $photo_id > 0 ) {
					echo wp_get_attachment_image( $photo_id, [ 32, 32 ], false, [ 'class' => 'gg-booking-sessions-card__instructor-photo' ] );
				}
			}
			$instructor_url = $row->instructor_id ? get_permalink( (int) $row->instructor_id ) : '';
			if ( $instructor_url ) {
				echo '<a href="' . esc_url( $instructor_url ) . '">' . esc_html( (string) $row->instructor_name ) . '</a>';
			} else {
				echo esc_html( (string) $row->instructor_name );
			}
			// Team Teaching: append "with B & C" when the session has co-instructors.
			$gg_co = \GatherGrove\Booking\Services\SessionInstructors::co_for_session_named( (int) $row->id );
			if ( ! empty( $gg_co ) ) {
				echo ' <span class="gg-booking-sessions-card__co-instructors">'
					. esc_html( \GatherGrove\Booking\Services\SessionInstructors::with_clause( array_column( $gg_co, 'name' ) ) )
					. '</span>';
			}
			echo '</div>';
		}

		// Location.
		if ( 'yes' === ( $settings['show_location'] ?? '' ) && ! empty( $row->location_name ) ) {
			echo '<div class="gg-booking-sessions-card__location">';
			$location_url = $row->location_id ? get_permalink( (int) $row->location_id ) : '';
			if ( $location_url ) {
				echo '<a href="' . esc_url( $location_url ) . '">' . esc_html( (string) $row->location_name ) . '</a>';
			} else {
				echo esc_html( (string) $row->location_name );
			}
			echo '</div>';
		}

		// Room.
		if ( 'yes' === ( $settings['show_room'] ?? '' ) && ! empty( $row->room_name ) ) {
			$room_url = $row->room_id ? get_permalink( (int) $row->room_id ) : '';
			echo '<div class="gg-booking-sessions-card__room">';
			if ( $room_url ) {
				echo '<a href="' . esc_url( $room_url ) . '">' . esc_html( (string) $row->room_name ) . '</a>';
			} else {
				echo esc_html( (string) $row->room_name );
			}
			echo '</div>';
		}

		// Description.
		if ( 'yes' === ( $settings['show_description'] ?? '' ) ) {
			$desc = $this->get_class_description( (int) $row->class_id );
			if ( '' !== $desc ) {
				echo '<div class="gg-booking-sessions-card__description">' . esc_html( $desc ) . '</div>';
			}
		}

		// Footer: price, capacity, button.
		echo '<div class="gg-booking-sessions-card__footer">';

		$price_display = ClassPrice::display( (int) $row->class_id );
		if ( 'yes' === ( $settings['show_price'] ?? '' ) && ! $is_cancelled && '' !== $price_display ) {
			echo '<span class="gg-booking-sessions-card__price">' . esc_html( $price_display ) . '</span>';
		}

		if ( 'yes' === ( $settings['show_capacity'] ?? '' ) && ! $is_cancelled ) {
			if ( $is_full ) {
				echo '<span class="gg-booking-sessions-card__capacity gg-booking-sessions-card__capacity--full">' . esc_html__( 'Full', 'gather-grove-booking' ) . '</span>';
			} elseif ( $is_unlimited ) {
				echo '<span class="gg-booking-sessions-card__capacity">' . esc_html__( 'Open', 'gather-grove-booking' ) . '</span>';
			} else {
				echo '<span class="gg-booking-sessions-card__capacity">' . esc_html(
					sprintf(
						/* translators: %d: spots remaining */
						_n( '%d spot left', '%d spots left', $seats_remaining, 'gather-grove-booking' ),
						$seats_remaining
					)
				) . '</span>';
			}
		}

		if ( $is_cancelled ) {
			echo '<span class="gg-badge gg-badge--cancelled">' . esc_html__( 'Cancelled', 'gather-grove-booking' ) . '</span>';
		} else {
			$this->render_book_button( $row, $settings, $booking_url, $is_full );
		}

		echo '</div>'; // .footer
		echo '</div>'; // .body
		echo '</div>'; // .card
	}

	// ---------------------------------------------------------------------------
	// Shared sub-renderers
	// ---------------------------------------------------------------------------

	/**
	 * Renders the Book Now / Join Waitlist button for a session.
	 *
	 * @param object               $row         Session row.
	 * @param array<string, mixed> $settings    Widget settings.
	 * @param string               $booking_url Resolved booking page URL.
	 * @param bool                 $is_full     Whether the session is at capacity.
	 */
	private function render_book_button( object $row, array $settings, string $booking_url, bool $is_full ): void {
		$button_label = $is_full
			? (string) ( $settings['full_button_text'] ?? __( 'Join Waitlist', 'gather-grove-booking' ) )
			: (string) ( $settings['book_button_text'] ?? __( 'Book Now', 'gather-grove-booking' ) );

		$button_class = $is_full ? 'gg-booking-btn gg-booking-btn--secondary' : 'gg-booking-btn gg-booking-btn--primary';

		// booking#281: modal booking needs no booking page — see BookHref.
		$booking_url = \GatherGrove\Booking\Elementor\Support\BookHref::base( $booking_url, $this->gg_book_button_is_modal( $settings ), (int) $row->class_id );

		if ( '' === $booking_url ) {
			printf(
				'<button type="button" class="%1$s" disabled title="%2$s">%3$s</button>',
				esc_attr( $button_class ),
				esc_attr__( 'Booking page not configured', 'gather-grove-booking' ),
				esc_html( $button_label )
			);
		} else {
			$session_handle      = ! empty( $row->uuid ) ? (string) $row->uuid : (int) $row->id;
			$session_booking_url = add_query_arg( 'session_id', $session_handle, $booking_url );
			echo wp_kses( sprintf(
				'<a href="%1$s" class="%2$s" data-session-id="%3$d" data-action="%4$s"%6$s>%5$s</a>',
				esc_url( $session_booking_url ),
				esc_attr( $button_class ),
				(int) $row->id,
				$is_full ? 'waitlist' : 'book',
				esc_html( $button_label ),
				$this->gg_book_button_modal_attr( $settings )
			), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
		}
	}

	// ---------------------------------------------------------------------------
	// Helpers
	// ---------------------------------------------------------------------------

	/**
	 * Builds the card "when" string from the live session datetime, honouring the
	 * date / time / duration toggles.
	 */
	private function build_card_when( string $start_datetime_utc, int $duration, bool $show_date, bool $show_time, bool $show_duration, string $date_format, string $time_format ): string {
		$parts = [];
		try {
			$dt    = DateTimeHelper::from_db( $start_datetime_utc );
			$local = DateTimeHelper::to_local( $dt, DateTimeHelper::get_site_timezone() );
			$dt_part = '';
			if ( $show_date ) {
				$dt_part .= $local->format( $date_format );
			}
			if ( $show_time ) {
				$dt_part = '' !== $dt_part ? $dt_part . ' · ' . $local->format( $time_format ) : $local->format( $time_format );
			}
			if ( '' !== $dt_part ) {
				$parts[] = $dt_part;
			}
		} catch ( \Throwable $e ) {
			if ( $show_date || $show_time ) {
				$parts[] = $start_datetime_utc;
			}
		}

		if ( $show_duration && $duration > 0 ) {
			$parts[] = DurationFormatter::format( $duration );
		}

		return implode( ' · ', $parts );
	}

	/**
	 * Builds a placeholder "when" string from a dummy row (editor preview).
	 *
	 * @param array<string, string> $s Dummy session row.
	 */
	private function build_when_string( array $s, bool $show_date, bool $show_time, bool $show_duration ): string {
		$parts   = [];
		$dt_part = '';
		if ( $show_date ) {
			$dt_part .= $s['day'] . ', ' . $s['date'];
		}
		if ( $show_time ) {
			$dt_part = '' !== $dt_part ? $dt_part . ' · ' . $s['time'] : $s['time'];
		}
		if ( '' !== $dt_part ) {
			$parts[] = $dt_part;
		}
		if ( $show_duration && ! empty( $s['duration'] ) ) {
			$parts[] = $s['duration'];
		}
		return implode( ' · ', $parts );
	}

	/**
	 * Returns the first ~30 words of a class description.
	 */
	private function get_class_description( int $class_id ): string {
		$content = (string) get_post_field( 'post_content', $class_id );
		$content = wp_strip_all_tags( strip_shortcodes( $content ) );
		$content = trim( $content );
		if ( '' === $content ) {
			return '';
		}
		return wp_trim_words( $content, 30, '…' );
	}

	/**
	 * Formats a UTC datetime string to local date/time for display.
	 *
	 * @param string $start_datetime_utc UTC datetime from DB.
	 * @param string $date_format        PHP date format.
	 * @param string $time_format        PHP time format.
	 *
	 * @return string Formatted local date/time string.
	 */
	private function format_session_datetime( string $start_datetime_utc, string $date_format, string $time_format ): string {
		try {
			$dt    = DateTimeHelper::from_db( $start_datetime_utc );
			$local = DateTimeHelper::to_local( $dt, DateTimeHelper::get_site_timezone() );
			return $local->format( $date_format . ' · ' . $time_format );
		} catch ( \Throwable $e ) {
			return $start_datetime_utc;
		}
	}

	/**
	 * Returns the HTML for a class image based on the configured source
	 * (featured | flyer | auto). Resolution is delegated to ClassMedia
	 * so widgets and dynamic tags stay in lock-step. The view determines the
	 * `__img` class so the per-view Kit ImageControls target it.
	 *
	 * @param int                  $class_id Class post ID.
	 * @param array<string, mixed> $settings Widget settings.
	 * @param string               $view     'card' | 'list'.
	 * @param string               $size     Image size name.
	 *
	 * @return string Image HTML or empty string.
	 */
	private function get_class_image_html( int $class_id, array $settings, string $view, string $size ): string {
		$source   = (string) ( $settings['class_image_source'] ?? ClassMedia::SOURCE_FEATURED );
		$image_id = ClassMedia::resolve_image_id( $class_id, $source );
		if ( $image_id <= 0 ) {
			return '';
		}
		$class = 'card' === $view ? 'gg-booking-sessions-card__img' : 'gg-booking-sessions-list__img';
		$img   = wp_get_attachment_image( $image_id, $size, false, [ 'class' => $class ] );
		return $img ?: '';
	}

	/**
	 * Resolves the URL of the page that hosts the booking form.
	 *
	 * Resolution order:
	 *   1. The widget's "Booking Page URL" control.
	 *   2. The page ID stored in SettingsManager under "booking.booking_page_id".
	 *
	 * @param array<string, mixed> $settings Widget settings.
	 *
	 * @return string Booking page URL or empty string.
	 */
	private function resolve_booking_page_url( array $settings ): string {
		// v0.7.30: widget custom URL only applies when
		// 'use_custom_booking_url' switcher is on. Default OFF so changes
		// to the global setting propagate here automatically.
		$use_custom = 'yes' === ( $settings['use_custom_booking_url'] ?? '' );
		if ( $use_custom ) {
			$widget_url = isset( $settings['booking_page_url']['url'] )
				? trim( (string) $settings['booking_page_url']['url'] )
				: '';

			if ( '' !== $widget_url ) {
				return $widget_url;
			}
		}

		$global_url = trim( (string) SettingsManager::get( 'general.booking_page_url', '' ) );
		if ( '' !== $global_url ) {
			return $global_url;
		}

		$page_id = (int) SettingsManager::get( 'booking.booking_page_id', 0 );

		if ( $page_id > 0 ) {
			$url = get_permalink( $page_id );
			if ( $url ) {
				return (string) $url;
			}
		}

		return '';
	}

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
