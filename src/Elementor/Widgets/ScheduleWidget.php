<?php
/**
 * Elementor widget — public class schedule.
 *
 * Renders an upcoming-class schedule with optional filter bar, capacity
 * indicators, and Book / Waitlist actions. All database access uses
 * $wpdb->prepare() and results are cached in a transient for five minutes.
 * The cache is invalidated whenever a new booking is confirmed.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\Widgets;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Core\REST\Nonce;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\CapacityService;
use GatherGrove\Booking\Utilities\ClassColorHelper;
use GatherGrove\Booking\Utilities\ClassMedia;
use GatherGrove\Booking\Utilities\ClassPrice;
use GatherGrove\Booking\Utilities\ClassTerms;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\LabelHelper;
use GatherGrove\Booking\Utilities\RowCachePrimer;
use GatherGrove\Booking\Utilities\SessionQuery;
use GatherGrove\Booking\Utilities\DurationFormatter;

use GatherGrove\Booking\Render\ScheduleRenderer;

final class ScheduleWidget extends \Elementor\Widget_Base {

	use \GatherGrove\Core\Elementor\Kit\ButtonControls;
	use \GatherGrove\Core\Elementor\Kit\IconButtonControls;
	use \GatherGrove\Core\Elementor\Kit\LayoutControls;
	use \GatherGrove\Core\Elementor\Kit\GridControls;
	use \GatherGrove\Core\Elementor\Kit\ImageControls;
	use \GatherGrove\Core\Elementor\Kit\SessionMetaControls;
	use \GatherGrove\Core\Elementor\Kit\EditorPreviewControls;
	use \GatherGrove\Booking\Elementor\Kit\EditorHintControls;
	use \GatherGrove\Core\Elementor\Kit\PaletteControls;
	use \GatherGrove\Booking\Elementor\Kit\BookButtonBehavior;

	public const CACHE_PREFIX = ScheduleRenderer::CACHE_PREFIX;
	public const CACHE_TTL = ScheduleRenderer::CACHE_TTL;

	// ---------------------------------------------------------------------------
	// Widget identity
	// ---------------------------------------------------------------------------

	public function get_name(): string {
		return 'gg_schedule';
	}

	public function get_title(): string {
		return esc_html__( 'Class Schedule', 'gather-grove-booking' );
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
		return [ 'gather-grove-booking-core' ];
	}

	/** @return string[] */
	public function get_style_depends(): array {
		return [ 'gather-grove-booking' ];
	}

	public function get_keywords(): array {
		return [ 'schedule', 'classes', 'calendar', 'gather grove' ];
	}

	// ---------------------------------------------------------------------------
	// Fragment render hooks — used by ScheduleFragmentController
	// ---------------------------------------------------------------------------

	// ---------------------------------------------------------------------------
	// Cache invalidation hook
	// ---------------------------------------------------------------------------

	// ---------------------------------------------------------------------------
	// Controls
	// ---------------------------------------------------------------------------

	protected function register_controls(): void {
		$this->register_content_controls();
		$this->register_style_controls();
	}

	private function register_content_controls(): void {
		// --- Layout --------------------------------------------------------------
		// Top-level layout choices (view mode + cadence). Per-element alignment
		// lives in the Style tab → Element Alignment section.
		$this->start_controls_section(
			'section_content_layout',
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
					'card' => [
						'title' => esc_html__( 'Cards', 'gather-grove-booking' ),
						'icon'  => 'eicon-posts-grid',
					],
					'list' => [
						'title' => esc_html__( 'List', 'gather-grove-booking' ),
						'icon'  => 'eicon-editor-list-ul',
					],
					'calendar' => [
						'title' => esc_html__( 'Calendar', 'gather-grove-booking' ),
						'icon'  => 'eicon-calendar',
					],
				],
				'default' => 'card',
				'toggle'  => false,
			]
		);

		// Card-grid columns — Auto (cards flow to fill, sized by Card Min Width)
		// or a fixed count. Reuses the legacy `grid_columns` key so placed
		// widgets keep their saved count (Kit GridControls, rule 117). Calendar
		// view is FullCalendar (not a grid) — condition keeps this card-only.
		$this->gg_register_grid_controls(
			[
				'key'            => 'grid_columns',
				'selector'       => '.gg-booking-schedule-grid',
				'condition'      => [ 'view_mode' => 'card' ],
				// Phones default to a single column so a fixed desktop count
				// doesn't render cramped non-collapsing columns (rule 117).
				'mobile_default' => '1',
			]
		);

		$this->add_control(
			'mobile_calendar_view',
			[
				'label'       => esc_html__( 'Mobile Default Calendar View', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::SELECT,
				'options'     => [
					'listWeek'     => esc_html__( 'List', 'gather-grove-booking' ),
					'timeGridWeek' => esc_html__( 'Week', 'gather-grove-booking' ),
					'dayGridMonth' => esc_html__( 'Month', 'gather-grove-booking' ),
				],
				'default'     => 'listWeek',
				'description' => esc_html__( 'Which calendar sub-view mobile visitors see on first load. Users can still tap Month/Week/List to switch — this only sets the default.', 'gather-grove-booking' ),
				'condition'   => [ 'view_mode' => 'calendar' ],
			]
		);

		// Week-view "all-day" row. Off by default — most class studios schedule
		// timed sessions, so the all-day strip is empty clutter. Drives
		// FullCalendar's `allDaySlot` option (Week/Day views only).
		$this->add_control(
			'calendar_show_all_day',
			[
				'label'        => esc_html__( 'Show "All-Day" Row (Week)', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'label_on'     => esc_html__( 'Show', 'gather-grove-booking' ),
				'label_off'    => esc_html__( 'Hide', 'gather-grove-booking' ),
				'return_value' => 'yes',
				'default'      => '',
				'description'  => esc_html__( 'The empty all-day strip at the top of Week view. Hidden by default; turn on only if you schedule all-day items.', 'gather-grove-booking' ),
				'condition'    => [ 'view_mode' => 'calendar' ],
			]
		);

		$this->add_control(
			'classes_per_page',
			[
				'label'     => esc_html__( 'Classes Per Page', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::NUMBER,
				'min'       => 1,
				'max'       => 50,
				'default'   => 10,
				'condition' => [ 'view_mode!' => 'calendar' ],
			]
		);

		// Per-placement appearance (ADR 0001 payload 3c): Inherit the page brand,
		// the Gather Grove default, or a named palette scoped to this widget.
		$this->gg_register_palette_control(
			array(
				'description' => esc_html__(
					'Inherit the page brand, use the Gather Grove default, or apply a named palette to this schedule.',
					'gather-grove-booking'
				),
			)
		);

		$this->end_controls_section();

		// --- Filters -------------------------------------------------------------
		// All filter wiring lives here: visibility toggles, pre-selected
		// values, and the date filter. Pre-set defaults (default_*_id) are at
		// the bottom under their own heading.
		$this->start_controls_section(
			'section_content_filters',
			[
				'label' => esc_html__( 'Filters', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
			]
		);

		$this->add_control(
			'show_filter_bar',
			[
				'label'        => esc_html__( 'Show Filter Bar', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'label_on'     => esc_html__( 'Yes', 'gather-grove-booking' ),
				'label_off'    => esc_html__( 'No', 'gather-grove-booking' ),
				'return_value' => 'yes',
				'default'      => 'yes',
			]
		);

		$this->add_control(
			'filter_columns_heading',
			[
				'label'     => esc_html__( 'Filter Columns', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::HEADING,
				'separator' => 'before',
				'condition' => [ 'show_filter_bar' => 'yes' ],
			]
		);

		$this->add_control(
			'filter_by_category',
			[
				'label'        => esc_html__( 'Filter by Category', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
				'condition'    => [ 'show_filter_bar' => 'yes' ],
			]
		);

		$this->add_control(
			'filter_by_instructor',
			[
				'label'        => esc_html__( 'Filter by Instructor', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
				'condition'    => [ 'show_filter_bar' => 'yes' ],
			]
		);

		$this->add_control(
			'filter_by_location',
			[
				'label'        => esc_html__( 'Filter by Location', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
				'condition'    => [ 'show_filter_bar' => 'yes' ],
			]
		);

		$this->add_control(
			'filter_by_room',
			[
				'label'        => esc_html__( 'Filter by Room', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => '',
				'description'  => esc_html__( 'Rooms auto-cascade from the Location filter (when both are visible) — picking a Location hides rooms that don\'t belong to it.', 'gather-grove-booking' ),
				'condition'    => [ 'show_filter_bar' => 'yes' ],
			]
		);

		$this->add_control(
			'show_type_filter',
			[
				'label'        => esc_html__( 'Filter by Class Type', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => '',
				'condition'    => [ 'show_filter_bar' => 'yes' ],
			]
		);

		$this->add_control(
			'show_level_filter',
			[
				'label'        => esc_html__( 'Filter by Class Level', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => '',
				'condition'    => [ 'show_filter_bar' => 'yes' ],
			]
		);

		$this->add_control(
			'show_search_filter',
			[
				'label'        => esc_html__( 'Search Field', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => '',
				'description'  => esc_html__( 'Adds a free-text field that searches class name, description, instructor, location/room, and category/type/level tags. Filters live as the visitor types.', 'gather-grove-booking' ),
				'condition'    => [ 'show_filter_bar' => 'yes' ],
			]
		);

		$this->add_control(
			'search_placeholder',
			[
				'label'       => esc_html__( 'Search Placeholder', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::TEXT,
				'default'     => esc_html__( 'Search classes…', 'gather-grove-booking' ),
				'placeholder' => esc_html__( 'Search classes…', 'gather-grove-booking' ),
				'condition'   => [
					'show_filter_bar'    => 'yes',
					'show_search_filter' => 'yes',
				],
			]
		);

		$this->add_control(
			'preselect_category',
			[
				'label'       => esc_html__( 'Pre-select Category', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::SELECT,
				'default'     => '',
				'options'     => $this->get_category_options(),
				'description' => esc_html__( 'Visitors arrive with this category pre-selected; they can still change it.', 'gather-grove-booking' ),
				'condition'   => [ 'show_filter_bar' => 'yes' ],
			]
		);

		$this->add_control(
			'date_filter_heading',
			[
				'label'     => esc_html__( 'Date Filter', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::HEADING,
				'separator' => 'before',
				'condition' => [ 'view_mode!' => 'calendar' ],
			]
		);

		$this->add_control(
			'show_date_filter',
			[
				'label'        => esc_html__( 'Show Date Filter', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'label_on'     => esc_html__( 'Yes', 'gather-grove-booking' ),
				'label_off'    => esc_html__( 'No', 'gather-grove-booking' ),
				'return_value' => 'yes',
				'default'      => 'yes',
				'condition'    => [
					'show_filter_bar' => 'yes',
					'view_mode!'      => 'calendar',
				],
			]
		);

		$this->add_control(
			'date_filter_style',
			[
				'label'     => esc_html__( 'Date Filter Style', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::SELECT,
				'default'   => 'buttons',
				'options'   => [
					'buttons'    => esc_html__( 'Quick Buttons (Today/Week/Month)', 'gather-grove-booking' ),
					'datepicker' => esc_html__( 'Date Picker', 'gather-grove-booking' ),
					'both'       => esc_html__( 'Both', 'gather-grove-booking' ),
				],
				'condition' => [
					'show_date_filter' => 'yes',
					'view_mode!'       => 'calendar',
				],
			]
		);

		$this->add_control(
			'default_date_range',
			[
				'label'     => esc_html__( 'Default Date Range', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::SELECT,
				'default'   => 'all',
				'options'   => [
					'all'   => esc_html__( 'All Upcoming', 'gather-grove-booking' ),
					'today' => esc_html__( 'Today', 'gather-grove-booking' ),
					'week'  => esc_html__( 'This Week', 'gather-grove-booking' ),
					'month' => esc_html__( 'This Month', 'gather-grove-booking' ),
				],
				'condition' => [ 'view_mode!' => 'calendar' ],
			]
		);

		$this->add_control(
			'default_filters_heading',
			[
				'label'       => esc_html__( 'Pre-set Defaults', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::HEADING,
				'separator'   => 'before',
				'description' => esc_html__( 'Hard-filter this widget instance. Useful for dedicated workshop or yoga schedules.', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'default_type_id',
			[
				'label'   => esc_html__( 'Default Class Type', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::SELECT,
				'default' => '',
				'options' => $this->get_type_options(),
			]
		);

		$this->add_control(
			'default_category_id',
			[
				'label'   => esc_html__( 'Default Class Category', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::SELECT,
				'default' => '',
				'options' => $this->get_category_options(),
			]
		);

		$this->add_control(
			'default_level_id',
			[
				'label'   => esc_html__( 'Default Class Level', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::SELECT,
				'default' => '',
				'options' => $this->get_level_options(),
			]
		);

		$this->add_control(
			'default_instructor_id',
			[
				'label'   => esc_html__( 'Default Instructor', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::SELECT,
				'default' => '',
				'options' => $this->get_instructor_options(),
			]
		);

		$this->add_control(
			'default_location_id',
			[
				'label'   => esc_html__( 'Default Location', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::SELECT,
				'default' => '',
				'options' => $this->get_location_options(),
			]
		);

		$this->end_controls_section();

		// --- Sessions ------------------------------------------------------------
		// Toggles + label text overrides + booking page URL — everything that
		// affects WHICH data a session row shows.
		$this->start_controls_section(
			'section_content_sessions',
			[
				'label' => esc_html__( 'Sessions', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
			]
		);

		$this->add_control(
			'show_past_sessions',
			[
				'label'        => esc_html__( 'Show Past Sessions', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => '',
			]
		);

		$this->add_control(
			'show_cancelled',
			[
				'label'        => esc_html__( 'Show Cancelled Sessions', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => '',
				'description'  => esc_html__( 'Display cancelled sessions with a Cancelled badge. Useful for communicating changes to clients.', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'session_elements_heading',
			[
				'label'     => esc_html__( 'Visible Elements', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::HEADING,
				'separator' => 'before',
			]
		);

		$this->add_control(
			'show_class_image',
			[
				'label'        => esc_html__( 'Class Image', 'gather-grove-booking' ),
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
				'description' => esc_html__( 'Which image to pull from the class. Auto uses Flyer when set, otherwise Featured. Applies to card view, list view, and the calendar popover.', 'gather-grove-booking' ),
				'condition'   => [ 'show_class_image' => 'yes' ],
			]
		);

		// Outside-in toggle order (rule 117) — mirrors the render order:
		// Image → Badges → Date/Time/Duration → Instructor → Location → Room →
		// Price → Capacity → Description. (Class Name always renders; no toggle.)
		$this->add_control(
			'show_badges',
			[
				'label'        => esc_html__( 'Type & Level Badges', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'description'  => esc_html__( 'Class type and level badges appear in Cards, List, and the Calendar popover.', 'gather-grove-booking' ),
				'return_value' => 'yes',
				'default'      => 'yes',
			]
		);

		// Session date / time / duration toggles (shared Kit builder). Each part
		// gates independently across Cards, List, and the Calendar popover; all
		// default yes for back-compat. First-client feedback #3.
		$this->gg_register_session_meta_controls();

		$this->add_control(
			'show_instructor',
			[
				'label'        => esc_html__( 'Instructor', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			]
		);

		$this->add_control(
			'show_location',
			[
				'label'        => esc_html__( 'Location', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			]
		);

		$this->add_control(
			'show_room',
			[
				'label'        => esc_html__( 'Room', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => '',
				'description'  => esc_html__( 'Shows the room name under the location. Only renders when the session has a room assigned.', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'show_price',
			[
				'label'        => esc_html__( 'Price', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			]
		);

		$this->add_control(
			'show_capacity',
			[
				'label'        => esc_html__( 'Capacity / Spots Left', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			]
		);

		$this->add_control(
			'show_description',
			[
				'label'        => esc_html__( 'Description', 'gather-grove-booking' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'description'  => esc_html__( 'Class description (first ~30 words). Currently shown only in the Calendar popover.', 'gather-grove-booking' ),
				'return_value' => 'yes',
				'default'      => 'yes',
			]
		);

		
		
		// doesn't exist there), so these never appear in the free editor panel.
		

		$this->add_control(
			'text_overrides_heading',
			[
				'label'     => esc_html__( 'Text Overrides', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::HEADING,
				'separator' => 'before',
			]
		);

		$this->add_control(
			'book_button_text',
			[
				'label'       => esc_html__( 'Book Button Text', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::TEXT,
				'default'     => esc_html__( 'Book Now', 'gather-grove-booking' ),
				'description' => esc_html__( 'Applies to Card, List, AND Calendar popover Book button.', 'gather-grove-booking' ),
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

		// Book Button Behavior (Kit builder; key preserved). Surface-specific
		// description: the calendar popover honours the same setting (v1.1.68).
		$this->gg_register_book_button_behavior( [
			'description' => esc_html__( 'Open a booking popup in place (visitors stay on the schedule) or send them to the booking page. Applies to Card, List, and the Calendar popover. The booking page stays the fallback for direct links, email links, and JS-off visitors.', 'gather-grove-booking' ),
		] );

		$this->add_control(
			'no_classes_text',
			[
				'label'   => esc_html__( 'No Classes Text', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::TEXT,
				// Default honours the studio's plural label override (rule
				// 124). Only affects fresh widget instances — saved layouts
				// keep their persisted no_classes_text value.
				'default' => sprintf(
					/* translators: %s: plural label e.g. "classes" or "gatherings" */
					esc_html__( 'No %s scheduled. Check back soon.', 'gather-grove-booking' ),
					mb_strtolower( LabelHelper::class_plural() )
				),
			]
		);

		$this->add_control(
			'booking_url_heading',
			[
				'label'     => esc_html__( 'Booking Page', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::HEADING,
				'separator' => 'before',
			]
		);

		// Use Global / Override toggle (v0.7.30). Default reads from
		// GG → Settings → General so changing the global propagates to every
		// schedule widget automatically. Studios who need a per-widget URL
		// (e.g. a special workshop booking page) toggle Override to expose
		// the custom URL field.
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

		$this->end_controls_section();

		// --- Editor Preview ------------------------------------------------------
		// Shared Kit controls (rule 117): "Preview in editor" (Sample/Real data)
		// + a Drop-in / Course sample-state switcher. Real data renders the
		// studio's actual upcoming sessions in Card/List views (the Calendar view
		// always keeps the static placeholder — FullCalendar is unreliable in the
		
		// can't exist in the free build), so it's only offered there. NO front-end
		// effect either way.
		$this->start_controls_section(
			'section_editor_preview',
			[
				'label' => esc_html__( 'Editor Preview', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
			]
		);

		$preview_states = [ 'dropin' => esc_html__( 'Drop-in classes', 'gather-grove-booking' ) ];
		

		$this->gg_register_editor_preview_controls(
			[
				'states'                => $preview_states,
				'default_state'         => 'dropin',
				'real_data_description' => esc_html__( 'Sample data shows styleable placeholder sessions. Real data renders your studio\'s actual upcoming sessions in the editor canvas. Card and List views show up to 6; the Calendar view previews a live, styleable calendar either way (sample sessions when Sample, your real sessions when Real). No effect on the live page.', 'gather-grove-booking' ),
			]
		);

		// Editor-only "Preview surface" switcher. The widget has four distinct
		// surfaces (calendar grid, the calendar popover, card view, list view) that
		// can't all be seen at once — and showing the calendar + popover side by
		// side narrowed the calendar so its toolbar laid out differently than live.
		// This lets a studio preview ANY surface full-width to style it in
		// isolation. Editor-only: NO front-end effect — the published page always
		// uses the real View Mode. "Match View Mode" (default) keeps the natural
		// surface for the chosen View Mode, so existing widgets are unchanged.
		$this->add_control(
			'gg_preview_surface',
			[
				'label'       => esc_html__( 'Preview surface', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::SELECT,
				'default'     => 'auto',
				'options'     => [
					'auto'     => esc_html__( 'Match View Mode', 'gather-grove-booking' ),
					'calendar' => esc_html__( 'Calendar grid', 'gather-grove-booking' ),
					'popover'  => esc_html__( 'Calendar popover', 'gather-grove-booking' ),
					'card'     => esc_html__( 'Card view', 'gather-grove-booking' ),
					'list'     => esc_html__( 'List view', 'gather-grove-booking' ),
				],
				'description' => esc_html__( 'Editor-only: preview any surface full-width to style it (e.g. the calendar grid and its popover separately, instead of cramped side by side). No effect on the live page.', 'gather-grove-booking' ),
			]
		);

		// "Show editor hint" — empty-state caption off by default (WYSIWYG canvas).
		$this->gg_register_editor_hint();

		// Editor-only force-state preview: Hover (Book / Filter buttons), Focus
		// (filter search input), Selected (the active pagination page / date-range
		// pill). FullCalendar's own toolbar buttons are FC-native (styled via the
		// --fc-* vars) and aren't covered — only the Kit buttons. The placeholder
		// adds the returned gg-force-* class to its inner root.
		$this->gg_register_interactive_state_control( [ 'states' => [ 'hover', 'focus', 'selected' ] ] );

		$this->end_controls_section();
	}

	private function register_style_controls(): void {
		// Shared option arrays — kept top-of-method so every section can reuse
		// them without redefining (alignment icons, image aspect-ratio
		// dictionary, etc.).
		$flex_alignment_options = [
			'flex-start' => [
				'title' => esc_html__( 'Left', 'gather-grove-booking' ),
				'icon'  => 'eicon-text-align-left',
			],
			'center'     => [
				'title' => esc_html__( 'Center', 'gather-grove-booking' ),
				'icon'  => 'eicon-text-align-center',
			],
			'flex-end'   => [
				'title' => esc_html__( 'Right', 'gather-grove-booking' ),
				'icon'  => 'eicon-text-align-right',
			],
		];

		$text_alignment_options = [
			'left'   => [
				'title' => esc_html__( 'Left', 'gather-grove-booking' ),
				'icon'  => 'eicon-text-align-left',
			],
			'center' => [
				'title' => esc_html__( 'Center', 'gather-grove-booking' ),
				'icon'  => 'eicon-text-align-center',
			],
			'right'  => [
				'title' => esc_html__( 'Right', 'gather-grove-booking' ),
				'icon'  => 'eicon-text-align-right',
			],
		];

		// =====================================================================
		// 1. Layout — all positioning (rule 117: Layout owns positioning)
		// =====================================================================
		// Migrated onto the Widget Kit gg_register_layout_controls builder
		// (v1.0.7-beta). A master Content Alignment cascades to every surface
		// (text-align inheritance + the --gg-*-align flex vars for card / list /
		// popover); each per-element control overrides it. The 3 image-alignment
		// controls were moved IN from the image sections (alignment belongs in
		// Layout). Control keys are preserved verbatim. Calendar-mode items use
		// the same conditions as before (FullCalendar owns its own grid layout).
		$this->start_controls_section(
			'section_style_alignment',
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
						'left'   => 'text-align: left; --gg-grid-justify: flex-start; --gg-card-instructor-align: flex-start; --gg-list-instructor-align: flex-start; --gg-card-badges-align: flex-start; --gg-list-badges-align: flex-start; --gg-cal-popover-badges-align: flex-start; --gg-card-image-align: flex-start; --gg-list-image-align: flex-start; --gg-cal-popover-image-align: flex-start;',
						'center' => 'text-align: center; --gg-grid-justify: center; --gg-card-instructor-align: center; --gg-list-instructor-align: center; --gg-card-badges-align: center; --gg-list-badges-align: center; --gg-cal-popover-badges-align: center; --gg-card-image-align: center; --gg-list-image-align: center; --gg-cal-popover-image-align: center;',
						'right'  => 'text-align: right; --gg-grid-justify: flex-end; --gg-card-instructor-align: flex-end; --gg-list-instructor-align: flex-end; --gg-card-badges-align: flex-end; --gg-list-badges-align: flex-end; --gg-cal-popover-badges-align: flex-end; --gg-card-image-align: flex-end; --gg-list-image-align: flex-end; --gg-cal-popover-image-align: flex-end;',
					],
				],
				'items'     => [
					[
						'key'       => 'card_image_alignment',
						'label'     => esc_html__( 'Image', 'gather-grove-booking' ),
						'selector'  => '{{WRAPPER}} .gg-booking-schedule-card__image',
						'mode'      => 'var',
						'var'       => '--gg-card-image-align',
						'condition' => [ 'view_mode' => 'card' ],
					],
					[
						'key'       => 'list_image_alignment',
						'label'     => esc_html__( 'Image', 'gather-grove-booking' ),
						'selector'  => '{{WRAPPER}} .gg-booking-sessions-list__image',
						'mode'      => 'var',
						'var'       => '--gg-list-image-align',
						'condition' => [ 'view_mode' => 'list' ],
					],
					[
						'key'       => 'cal_popover_image_alignment',
						'label'     => esc_html__( 'Image (Popover)', 'gather-grove-booking' ),
						// Paired selector: {{WRAPPER}} half repaints the editor-preview
						// popover; bare half styles the body-mounted live popover (rule 117).
						'selector'  => '{{WRAPPER}} .gg-booking-cal-popover__image, .gg-booking-cal-popover__image',
						'mode'      => 'var',
						'var'       => '--gg-cal-popover-image-align',
						'condition' => [ 'view_mode' => 'calendar' ],
					],
					[
						'key'       => 'card_badges_alignment',
						'label'     => esc_html__( 'Badges', 'gather-grove-booking' ),
						'selector'  => '{{WRAPPER}} .gg-booking-schedule-card__badges',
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
						'key'       => 'cal_popover_badges_alignment',
						'label'     => esc_html__( 'Badges (Popover)', 'gather-grove-booking' ),
						// Paired selector — see cal_popover_image_alignment (rule 117).
						'selector'  => '{{WRAPPER}} .gg-booking-cal-popover__badges, .gg-booking-cal-popover__badges',
						'mode'      => 'var',
						'var'       => '--gg-cal-popover-badges-align',
						'condition' => [ 'view_mode' => 'calendar', 'show_badges' => 'yes' ],
					],
					[
						'key'       => 'class_name_alignment',
						'label'     => esc_html__( 'Class Name', 'gather-grove-booking' ),
						'selector'  => '{{WRAPPER}} .gg-booking-sessions-list__info, {{WRAPPER}} .gg-booking-sessions-list__class-name, {{WRAPPER}} .gg-booking-schedule-card__title',
						'mode'      => 'text',
						'condition' => [ 'view_mode!' => 'calendar' ],
					],
					[
						'key'        => 'instructor_alignment',
						'label'      => esc_html__( 'Instructor', 'gather-grove-booking' ),
						'selector'   => '{{WRAPPER}} .gg-booking-schedule-card__instructor, {{WRAPPER}} .gg-booking-sessions-list__instructor',
						'dictionary' => [
							'left'   => 'text-align: left;   --gg-list-instructor-align: flex-start; --gg-card-instructor-align: flex-start;',
							'center' => 'text-align: center; --gg-list-instructor-align: center;     --gg-card-instructor-align: center;',
							'right'  => 'text-align: right;  --gg-list-instructor-align: flex-end;    --gg-card-instructor-align: flex-end;',
						],
						'condition'  => [ 'view_mode!' => 'calendar', 'show_instructor' => 'yes' ],
					],
					[
						'key'       => 'location_alignment',
						'label'     => esc_html__( 'Location', 'gather-grove-booking' ),
						'selector'  => '{{WRAPPER}} .gg-booking-schedule-card__location, {{WRAPPER}} .gg-booking-sessions-list__location',
						'mode'      => 'text',
						'condition' => [ 'view_mode!' => 'calendar', 'show_location' => 'yes' ],
					],
					[
						'key'       => 'room_alignment',
						'label'     => esc_html__( 'Room', 'gather-grove-booking' ),
						'selector'  => '{{WRAPPER}} .gg-booking-schedule-card__room, {{WRAPPER}} .gg-booking-sessions-list__room',
						'mode'      => 'text',
						'condition' => [ 'view_mode!' => 'calendar', 'show_room' => 'yes' ],
					],
					[
						'key'       => 'meta_text_alignment',
						'label'     => esc_html__( 'Meta (Date/Time)', 'gather-grove-booking' ),
						'selector'  => '{{WRAPPER}} .gg-booking-schedule-card__when, {{WRAPPER}} .gg-booking-schedule-card__meta, {{WRAPPER}} .gg-booking-sessions-list__time',
						'mode'      => 'text',
						'condition' => [ 'view_mode!' => 'calendar' ],
					],
					[
						'key'       => 'price_alignment',
						'label'     => esc_html__( 'Price', 'gather-grove-booking' ),
						'selector'  => '{{WRAPPER}} .gg-booking-schedule-card__price, {{WRAPPER}} .gg-booking-sessions-list__price',
						'mode'      => 'text',
						'condition' => [ 'view_mode!' => 'calendar', 'show_price' => 'yes' ],
					],
					[
						'key'       => 'capacity_alignment',
						'label'     => esc_html__( 'Capacity', 'gather-grove-booking' ),
						'selector'  => '{{WRAPPER}} .gg-booking-schedule-card__capacity, {{WRAPPER}} .gg-booking-sessions-list__capacity',
						'mode'      => 'text',
						'condition' => [ 'view_mode!' => 'calendar', 'show_capacity' => 'yes' ],
					],
					[
						'key'        => 'date_alignment',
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
						'key'       => 'description_alignment',
						'label'     => esc_html__( 'Description', 'gather-grove-booking' ),
						// Paired selector — see cal_popover_image_alignment (rule 117).
						'selector'  => '{{WRAPPER}} .gg-booking-cal-popover__desc, .gg-booking-cal-popover__desc',
						'mode'      => 'text',
						'condition' => [ 'view_mode' => 'calendar', 'show_description' => 'yes' ],
					],
					[
						'key'       => 'button_alignment',
						'label'     => esc_html__( 'Book Button', 'gather-grove-booking' ),
						'selector'  => '{{WRAPPER}} .gg-booking-sessions-list__action, {{WRAPPER}} .gg-booking-schedule-card__actions',
						'mode'      => 'text',
						'condition' => [ 'view_mode!' => 'calendar' ],
					],
				],
			]
		);

		$this->end_controls_section();

		// =====================================================================
		// 2. Schedule Container
		// =====================================================================
		$this->start_controls_section(
			'section_style_container',
			[
				'label' => esc_html__( 'Schedule Container', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		$this->add_responsive_control(
			'container_padding',
			[
				'label'      => esc_html__( 'Padding', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', 'em', '%' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-schedule' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);

		$this->add_control(
			'container_background',
			[
				'label'     => esc_html__( 'Background', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-schedule' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_responsive_control(
			'container_border_radius',
			[
				'label'      => esc_html__( 'Border Radius', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', '%' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-schedule' => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);

		$this->end_controls_section();

		// =====================================================================
		// 3. Filter Bar
		// =====================================================================
		$this->start_controls_section(
			'section_style_filter_bar',
			[
				'label'     => esc_html__( 'Filter Bar', 'gather-grove-booking' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => [ 'show_filter_bar' => 'yes' ],
			]
		);

		$this->add_control(
			'filter_bar_background',
			[
				'label'     => esc_html__( 'Background', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-schedule-filters' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_responsive_control(
			'filter_bar_padding',
			[
				'label'      => esc_html__( 'Padding', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', 'em' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-schedule-filters' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);

		$this->add_responsive_control(
			'filter_bar_gap',
			[
				'label'      => esc_html__( 'Field Spacing', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => [ 'px', 'em' ],
				'range'      => [
					'px' => [ 'min' => 0, 'max' => 40 ],
					'em' => [ 'min' => 0, 'max' => 4, 'step' => 0.1 ],
				],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-schedule-filters' => 'gap: {{SIZE}}{{UNIT}};',
				],
			]
		);

		$this->add_responsive_control(
			'filter_bar_border_radius',
			[
				'label'      => esc_html__( 'Border Radius', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', '%' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-schedule-filters' => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Border::get_type(),
			[
				'name'     => 'filter_bar_border',
				'selector' => '{{WRAPPER}} .gg-booking-schedule-filters',
			]
		);

		// --- Field labels + selects ---
		$this->add_control(
			'filter_field_heading',
			[
				'label'     => esc_html__( 'Filter Fields', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::HEADING,
				'separator' => 'before',
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'filter_label_typography',
				'label'    => esc_html__( 'Label Typography', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-schedule-filters__field span',
			]
		);

		$this->add_control(
			'filter_label_color',
			[
				'label'     => esc_html__( 'Label Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-schedule-filters__field span' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'filter_select_typography',
				'label'    => esc_html__( 'Field Typography', 'gather-grove-booking' ),
				// Skins both the dropdowns and the optional search input.
				'selector' => '{{WRAPPER}} .gg-booking-schedule-filters__field select, {{WRAPPER}} .gg-booking-schedule-filters__search',
			]
		);

		$this->add_control(
			'filter_select_text_color',
			[
				'label'     => esc_html__( 'Field Text Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-schedule-filters__field select, {{WRAPPER}} .gg-booking-schedule-filters__search' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'filter_select_background',
			[
				'label'     => esc_html__( 'Field Background', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-schedule-filters__field select, {{WRAPPER}} .gg-booking-schedule-filters__search' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Border::get_type(),
			[
				'name'     => 'filter_select_border',
				'selector' => '{{WRAPPER}} .gg-booking-schedule-filters__field select, {{WRAPPER}} .gg-booking-schedule-filters__search',
			]
		);

		$this->add_responsive_control(
			'filter_select_border_radius',
			[
				'label'      => esc_html__( 'Field Border Radius', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', '%' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-schedule-filters__field select, {{WRAPPER}} .gg-booking-schedule-filters__search' => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);

		// --- Filter submit button (primary CTA — Kit button standard) ---
		$this->gg_register_button_controls(
			[
				'prefix'   => 'filter_button',
				'selector' => '{{WRAPPER}} .gg-booking-schedule-filters .gg-booking-btn',
				'heading'  => esc_html__( 'Filter Button', 'gather-grove-booking' ),
				'primary'  => true,
			]
		);

		$this->end_controls_section();

		// =====================================================================
		// 4. Date Filter (Quick-range pill buttons + date-picker input)
		// =====================================================================
		$this->start_controls_section(
			'section_style_date_filter',
			[
				'label'     => esc_html__( 'Date Filter', 'gather-grove-booking' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => [ 'show_date_filter' => 'yes' ],
			]
		);

		$this->add_responsive_control(
			'date_filter_button_gap',
			[
				'label'      => esc_html__( 'Spacing Between Buttons', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => [ 'px' ],
				'range'      => [ 'px' => [ 'min' => 0, 'max' => 40 ] ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-schedule-date-filter__buttons' => 'gap: {{SIZE}}{{UNIT}};',
				],
			]
		);

		// Quick-range pill buttons — Toggle/Selectable class (Kit button
		// standard). "active" = the selected range (.gg-booking-date-btn--active),
		// not a press; it maps to the builder's Selected tab. The old
		// date_filter_button_active_* keys are retired in favour of *_selected_*.
		$this->gg_register_button_controls(
			[
				'prefix'            => 'date_filter_button',
				'selector'          => '{{WRAPPER}} .gg-booking-date-btn',
				'selected_selector' => '{{WRAPPER}} .gg-booking-date-btn.gg-booking-date-btn--active',
				'with_selected'     => true,
				'primary'           => true,
			]
		);

		$this->add_control(
			'date_filter_picker_heading',
			[
				'label'     => esc_html__( 'Date Picker Input', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::HEADING,
				'separator' => 'before',
				'condition' => [ 'date_filter_style' => [ 'datepicker', 'both' ] ],
			]
		);

		$this->add_control(
			'date_filter_picker_text_color',
			[
				'label'     => esc_html__( 'Text Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-schedule-date-filter__picker input[type="date"]' => 'color: {{VALUE}};',
				],
				'condition' => [ 'date_filter_style' => [ 'datepicker', 'both' ] ],
			]
		);

		$this->add_control(
			'date_filter_picker_background',
			[
				'label'     => esc_html__( 'Background', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-schedule-date-filter__picker input[type="date"]' => 'background-color: {{VALUE}};',
				],
				'condition' => [ 'date_filter_style' => [ 'datepicker', 'both' ] ],
			]
		);

		$this->add_control(
			'date_filter_picker_border_color',
			[
				'label'     => esc_html__( 'Border Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-schedule-date-filter__picker input[type="date"]' => 'border-color: {{VALUE}};',
				],
				'condition' => [ 'date_filter_style' => [ 'datepicker', 'both' ] ],
			]
		);

		$this->end_controls_section();

		// =====================================================================
		// 5. Class Card (card view container)
		// =====================================================================
		$this->start_controls_section(
			'section_style_card',
			[
				'label'     => esc_html__( 'Class Card', 'gather-grove-booking' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => [ 'view_mode' => 'card' ],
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
					'{{WRAPPER}} .gg-booking-schedule-card' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Box_Shadow::get_type(),
			[
				'name'     => 'card_box_shadow',
				'selector' => '{{WRAPPER}} .gg-booking-schedule-card',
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
					'{{WRAPPER}} .gg-booking-schedule-card:hover' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Box_Shadow::get_type(),
			[
				'name'     => 'card_hover_box_shadow',
				'selector' => '{{WRAPPER}} .gg-booking-schedule-card:hover',
			]
		);

		$this->add_responsive_control(
			'card_hover_lift',
			[
				'label'       => esc_html__( 'Lift on Hover', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::SLIDER,
				'size_units'  => [ 'px' ],
				'range'       => [ 'px' => [ 'min' => 0, 'max' => 20 ] ],
				'selectors'   => [
					'{{WRAPPER}} .gg-booking-schedule-card:hover' => 'transform: translateY(-{{SIZE}}{{UNIT}});',
				],
				'description' => esc_html__( 'Vertical lift on hover. Pairs nicely with a Box Shadow.', 'gather-grove-booking' ),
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
					'{{WRAPPER}} .gg-booking-schedule-card' => 'transition: background-color {{SIZE}}{{UNIT}} ease, transform {{SIZE}}{{UNIT}} ease, box-shadow {{SIZE}}{{UNIT}} ease;',
				],
			]
		);

		$this->end_controls_tab();

		$this->end_controls_tabs();

		$this->add_responsive_control(
			'card_padding',
			[
				'label'      => esc_html__( 'Padding', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', 'em', '%' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-schedule-card__body' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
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
					'{{WRAPPER}} .gg-booking-schedule-card' => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Border::get_type(),
			[
				'name'     => 'card_border',
				'selector' => '{{WRAPPER}} .gg-booking-schedule-card',
			]
		);

		$this->end_controls_section();

		// =====================================================================
		// 6. List Item (list view container)
		// =====================================================================
		$this->start_controls_section(
			'section_style_list_item',
			[
				'label'     => esc_html__( 'List Item', 'gather-grove-booking' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => [ 'view_mode' => 'list' ],
			]
		);

		$this->start_controls_tabs( 'list_item_state_tabs' );

		$this->start_controls_tab(
			'list_item_state_normal',
			[ 'label' => esc_html__( 'Normal', 'gather-grove-booking' ) ]
		);

		$this->add_control(
			'list_item_background',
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
				'name'     => 'list_item_box_shadow',
				'selector' => '{{WRAPPER}} .gg-booking-sessions-list__item',
			]
		);

		$this->end_controls_tab();

		$this->start_controls_tab(
			'list_item_state_hover',
			[ 'label' => esc_html__( 'Hover', 'gather-grove-booking' ) ]
		);

		$this->add_control(
			'list_item_hover_background',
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
				'name'     => 'list_item_hover_box_shadow',
				'selector' => '{{WRAPPER}} .gg-booking-sessions-list__item:hover',
			]
		);

		$this->add_responsive_control(
			'list_item_hover_transition',
			[
				'label'      => esc_html__( 'Transition Duration', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => [ 'ms' ],
				'range'      => [ 'ms' => [ 'min' => 0, 'max' => 1000, 'step' => 25 ] ],
				'default'    => [ 'unit' => 'ms', 'size' => 200 ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-sessions-list__item' => 'transition: background-color {{SIZE}}{{UNIT}} ease, box-shadow {{SIZE}}{{UNIT}} ease;',
				],
			]
		);

		$this->end_controls_tab();

		$this->end_controls_tabs();

		$this->add_responsive_control(
			'list_item_padding',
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
			'list_item_border_radius',
			[
				'label'      => esc_html__( 'Border Radius', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', '%' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-sessions-list__item' => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);

		$this->end_controls_section();

		// =====================================================================
		// 7. Color Strip (card + list left-edge color bar)
		// =====================================================================
		$this->start_controls_section(
			'section_style_color_strip',
			[
				'label'     => esc_html__( 'Color Strip', 'gather-grove-booking' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => [ 'view_mode!' => 'calendar' ],
			]
		);

		$this->add_control(
			'color_strip_show',
			[
				'label'                => esc_html__( 'Show Color Strip', 'gather-grove-booking' ),
				'type'                 => \Elementor\Controls_Manager::SWITCHER,
				'return_value'         => 'yes',
				'default'              => 'yes',
				'selectors_dictionary' => [
					'yes' => '--gg-color-strip-display: block;',
					''    => '--gg-color-strip-display: none;',
				],
				'selectors'            => [
					'{{WRAPPER}} .gg-booking-schedule-card, {{WRAPPER}} .gg-booking-sessions-list__item' => '{{VALUE}}',
				],
				'description'          => esc_html__( 'The vertical color bar. Color is set per class on the Class edit page.', 'gather-grove-booking' ),
			]
		);

		$this->add_responsive_control(
			'color_strip_width',
			[
				'label'       => esc_html__( 'Width', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::SLIDER,
				'size_units'  => [ 'px' ],
				'range'       => [ 'px' => [ 'min' => 0, 'max' => 24 ] ],
				'selectors'   => [
					'{{WRAPPER}} .gg-booking-schedule-card, {{WRAPPER}} .gg-booking-sessions-list__item' => '--gg-color-strip-width: {{SIZE}}{{UNIT}};',
				],
				'description' => esc_html__( 'Thickness of the strip. Cards default 6px, list 4px.', 'gather-grove-booking' ),
				'condition'   => [ 'color_strip_show' => 'yes' ],
			]
		);

		$this->end_controls_section();

		// =====================================================================
		// 8. Featured Image — three view sub-sections gated by view_mode
		// =====================================================================
		$this->start_controls_section(
			'section_style_featured_image',
			[
				'label'     => esc_html__( 'Featured Image', 'gather-grove-booking' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => [ 'show_class_image' => 'yes' ],
			]
		);

		// --- Cards image ---
		$this->add_control(
			'card_image_heading',
			[
				'label'     => esc_html__( 'Cards View Image', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::HEADING,
				'condition' => [ 'view_mode' => 'card' ],
			]
		);

		$this->gg_register_image_controls(
			[
				'prefix'           => 'card_image',
				'selector'         => '{{WRAPPER}} img.gg-booking-schedule-card__img',
				'wrapper_selector' => '{{WRAPPER}} .gg-booking-schedule-card__image',
				'default_aspect'   => '16/9',
				'default_size'     => 100,
				'condition'        => [ 'view_mode' => 'card' ],
			]
		);

		// --- List image ---
		$this->add_control(
			'list_image_heading',
			[
				'label'     => esc_html__( 'List View Image', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::HEADING,
				'separator' => 'before',
				'condition' => [ 'view_mode' => 'list' ],
			]
		);

		$this->gg_register_image_controls(
			[
				'prefix'            => 'list_image',
				'selector'          => '{{WRAPPER}} img.gg-booking-sessions-list__img',
				'wrapper_selector'  => '{{WRAPPER}} .gg-booking-sessions-list__image',
				'default_aspect'    => '1/1',
				'default_size'      => 80,
				'default_size_unit' => 'px',
				'condition'         => [ 'view_mode' => 'list' ],
			]
		);

		// --- Calendar popover image (lives outside {{WRAPPER}} per rule 117) ---
		$this->add_control(
			'cal_popover_image_heading',
			[
				'label'     => esc_html__( 'Calendar Popover Image', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::HEADING,
				'separator' => 'before',
				'condition' => [ 'view_mode' => 'calendar' ],
			]
		);

		$this->gg_register_image_controls(
			[
				'prefix'           => 'cal_popover_image',
				'selector'         => '{{WRAPPER}} .gg-booking-cal-popover__image img, .gg-booking-cal-popover__image img',
				'wrapper_selector' => '{{WRAPPER}} .gg-booking-cal-popover__image, .gg-booking-cal-popover__image',
				'default_aspect'   => '16/9',
				'default_size'     => 100,
				'condition'        => [ 'view_mode' => 'calendar' ],
			]
		);

		$this->end_controls_section();

		// =====================================================================
		// 9. Badges (Type / Level + status-state overrides inline)
		// =====================================================================
		// Paired-selector targets across all three views (rule 117). State
		// overrides at the bottom layer on top of the base bg/text.
		$this->start_controls_section(
			'section_style_badges',
			[
				'label'     => esc_html__( 'Badges', 'gather-grove-booking' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => [ 'show_badges' => 'yes' ],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'badge_typography',
				'selector' => '{{WRAPPER}} .gg-badge, .gg-booking-cal-popover .gg-badge',
			]
		);

		$this->add_control(
			'color_badge_bg',
			[
				'label'     => esc_html__( 'Background', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-badge, .gg-booking-cal-popover .gg-badge' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'color_badge_text',
			[
				'label'     => esc_html__( 'Text Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-badge, .gg-booking-cal-popover .gg-badge' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_responsive_control(
			'badge_padding',
			[
				'label'      => esc_html__( 'Padding', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', 'em' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-badge, .gg-booking-cal-popover .gg-badge' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);

		$this->add_responsive_control(
			'badge_border_radius',
			[
				'label'      => esc_html__( 'Border Radius', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', '%' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-badge, .gg-booking-cal-popover .gg-badge' => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);

		// Per-view gap (each view has its own badge container).
		$this->add_responsive_control(
			'card_badges_gap',
			[
				'label'      => esc_html__( 'Gap Between Badges (Cards)', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => [ 'px' ],
				'range'      => [ 'px' => [ 'min' => 0, 'max' => 24 ] ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-schedule-card__badges' => '--gg-card-badges-gap: {{SIZE}}{{UNIT}};',
				],
				'condition'  => [ 'view_mode' => 'card' ],
			]
		);

		$this->add_responsive_control(
			'list_badges_gap',
			[
				'label'      => esc_html__( 'Gap Between Badges (List)', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => [ 'px' ],
				'range'      => [ 'px' => [ 'min' => 0, 'max' => 24 ] ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-sessions-list__badges' => '--gg-list-badges-gap: {{SIZE}}{{UNIT}};',
				],
				'condition'  => [ 'view_mode' => 'list' ],
			]
		);

		$this->add_responsive_control(
			'cal_popover_badges_gap',
			[
				'label'      => esc_html__( 'Gap Between Badges (Popover)', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => [ 'px' ],
				'range'      => [ 'px' => [ 'min' => 0, 'max' => 24 ] ],
				'selectors'  => [
					// Paired selector — editor-preview ({{WRAPPER}}) + body-mounted
					// live popover (bare). Rule 117 popover exception.
					'{{WRAPPER}} .gg-booking-cal-popover__badges, .gg-booking-cal-popover__badges' => '--gg-cal-popover-badges-gap: {{SIZE}}{{UNIT}};',
				],
				'condition'  => [ 'view_mode' => 'calendar' ],
			]
		);

		// --- Status-state overrides (inline at bottom of section) ---
		$this->add_control(
			'status_badges_heading',
			[
				'label'       => esc_html__( 'Status Badges (Per-State Overrides)', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::HEADING,
				'separator'   => 'before',
				'description' => esc_html__( 'Override colors per badge state. Leave blank to inherit the base badge colors above.', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'badge_confirmed_bg',
			[
				'label'       => esc_html__( 'Available Background', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::COLOR,
				'description' => esc_html__( 'Sessions with normal availability (more than 3 spots).', 'gather-grove-booking' ),
				'selectors'   => [
					'{{WRAPPER}} .gg-badge--confirmed, .gg-booking-cal-popover .gg-badge--confirmed' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'badge_confirmed_text',
			[
				'label'     => esc_html__( 'Available Text', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-badge--confirmed, .gg-booking-cal-popover .gg-badge--confirmed' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'badge_warning_bg',
			[
				'label'       => esc_html__( 'Warning Background', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::COLOR,
				'description' => esc_html__( 'Low-availability sessions (3 or fewer spots left).', 'gather-grove-booking' ),
				'selectors'   => [
					'{{WRAPPER}} .gg-badge--warning, .gg-booking-cal-popover .gg-badge--warning' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'badge_warning_text',
			[
				'label'     => esc_html__( 'Warning Text', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-badge--warning, .gg-booking-cal-popover .gg-badge--warning' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'badge_full_bg',
			[
				'label'     => esc_html__( 'Full Background', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-badge--full, .gg-booking-cal-popover .gg-badge--full' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'badge_full_text',
			[
				'label'     => esc_html__( 'Full Text', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-badge--full, .gg-booking-cal-popover .gg-badge--full' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'badge_cancelled_bg',
			[
				'label'     => esc_html__( 'Cancelled Background', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-badge--cancelled, .gg-booking-cal-popover .gg-badge--cancelled' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'badge_cancelled_text',
			[
				'label'     => esc_html__( 'Cancelled Text', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-badge--cancelled, .gg-booking-cal-popover .gg-badge--cancelled' => 'color: {{VALUE}};',
				],
			]
		);

		$this->end_controls_section();

		// =====================================================================
		// 10. Class Name
		// =====================================================================
		// Paired selectors so card, list, AND calendar popover title all
		// pick up the same typography/color.
		$this->start_controls_section(
			'section_style_class_name',
			[
				'label' => esc_html__( 'Class Name', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'class_name_typography',
				'selector' => '{{WRAPPER}} .gg-booking-sessions-list__class-name, {{WRAPPER}} .gg-booking-sessions-list__class-name a, {{WRAPPER}} .gg-booking-schedule-card__title, {{WRAPPER}} .gg-booking-schedule-card__title a, {{WRAPPER}} .gg-booking-cal-popover__title, .gg-booking-cal-popover__title',
			]
		);

		$this->add_control(
			'class_name_color',
			[
				'label'     => esc_html__( 'Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-sessions-list__class-name, {{WRAPPER}} .gg-booking-sessions-list__class-name a, {{WRAPPER}} .gg-booking-schedule-card__title, {{WRAPPER}} .gg-booking-schedule-card__title a, {{WRAPPER}} .gg-booking-cal-popover__title, .gg-booking-cal-popover__title' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'class_name_hover_color',
			[
				'label'       => esc_html__( 'Link Hover Color', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::COLOR,
				'description' => esc_html__( 'Hover color for the class-name link (when the class has its own page).', 'gather-grove-booking' ),
				'selectors'   => [
					'{{WRAPPER}} .gg-booking-sessions-list__class-name a:hover, {{WRAPPER}} .gg-booking-schedule-card__title a:hover' => 'color: {{VALUE}};',
				],
			]
		);

		$this->end_controls_section();

		// =====================================================================
		// 11. Date / Time
		// =====================================================================
		$this->start_controls_section(
			'section_style_datetime',
			[
				'label' => esc_html__( 'Date / Time', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'datetime_typography',
				'selector' => '{{WRAPPER}} .gg-booking-schedule-card__when, {{WRAPPER}} .gg-booking-schedule-card__meta, {{WRAPPER}} .gg-booking-sessions-list__day, {{WRAPPER}} .gg-booking-sessions-list__date, {{WRAPPER}} .gg-booking-sessions-list__time, {{WRAPPER}} .gg-booking-sessions-list__duration, {{WRAPPER}} .gg-booking-cal-popover__when, {{WRAPPER}} .gg-booking-cal-popover__duration, .gg-booking-cal-popover__when, .gg-booking-cal-popover__duration',
			]
		);

		$this->add_control(
			'datetime_color',
			[
				'label'     => esc_html__( 'Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-schedule-card__when, {{WRAPPER}} .gg-booking-schedule-card__meta, {{WRAPPER}} .gg-booking-sessions-list__day, {{WRAPPER}} .gg-booking-sessions-list__date, {{WRAPPER}} .gg-booking-sessions-list__time, {{WRAPPER}} .gg-booking-sessions-list__duration, {{WRAPPER}} .gg-booking-cal-popover__when, .gg-booking-cal-popover__when' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'date_block_background',
			[
				'label'     => esc_html__( 'Date Block Background (List)', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-sessions-list__date-block' => 'background-color: {{VALUE}};',
				],
				'condition' => [ 'view_mode' => 'list' ],
			]
		);

		$this->end_controls_section();

		// =====================================================================
		// 12. Instructor
		// =====================================================================
		$this->start_controls_section(
			'section_style_instructor',
			[
				'label'     => esc_html__( 'Instructor', 'gather-grove-booking' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => [ 'show_instructor' => 'yes' ],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'instructor_typography',
				'selector' => '{{WRAPPER}} .gg-booking-schedule-card__instructor, {{WRAPPER}} .gg-booking-schedule-card__instructor a, {{WRAPPER}} .gg-booking-sessions-list__instructor, {{WRAPPER}} .gg-booking-sessions-list__instructor a, {{WRAPPER}} .gg-booking-cal-popover__instructor, {{WRAPPER}} .gg-booking-cal-popover__instructor span, .gg-booking-cal-popover__instructor, .gg-booking-cal-popover__instructor span',
			]
		);

		$this->add_control(
			'instructor_color',
			[
				'label'     => esc_html__( 'Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-schedule-card__instructor, {{WRAPPER}} .gg-booking-schedule-card__instructor a, {{WRAPPER}} .gg-booking-sessions-list__instructor, {{WRAPPER}} .gg-booking-sessions-list__instructor a, {{WRAPPER}} .gg-booking-cal-popover__instructor, {{WRAPPER}} .gg-booking-cal-popover__instructor span, .gg-booking-cal-popover__instructor, .gg-booking-cal-popover__instructor span' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'instructor_hover_color',
			[
				'label'     => esc_html__( 'Link Hover Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-schedule-card__instructor a:hover, {{WRAPPER}} .gg-booking-sessions-list__instructor a:hover' => 'color: {{VALUE}};',
				],
			]
		);

		$this->end_controls_section();

		// =====================================================================
		// 13. Location
		// =====================================================================
		$this->start_controls_section(
			'section_style_location',
			[
				'label'     => esc_html__( 'Location', 'gather-grove-booking' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => [ 'show_location' => 'yes' ],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'location_typography',
				'selector' => '{{WRAPPER}} .gg-booking-schedule-card__location, {{WRAPPER}} .gg-booking-schedule-card__location a, {{WRAPPER}} .gg-booking-sessions-list__location, {{WRAPPER}} .gg-booking-sessions-list__location a, {{WRAPPER}} .gg-booking-cal-popover__location, .gg-booking-cal-popover__location',
			]
		);

		$this->add_control(
			'location_color',
			[
				'label'     => esc_html__( 'Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-schedule-card__location, {{WRAPPER}} .gg-booking-schedule-card__location a, {{WRAPPER}} .gg-booking-sessions-list__location, {{WRAPPER}} .gg-booking-sessions-list__location a, {{WRAPPER}} .gg-booking-cal-popover__location, .gg-booking-cal-popover__location' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'location_hover_color',
			[
				'label'     => esc_html__( 'Link Hover Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-schedule-card__location a:hover, {{WRAPPER}} .gg-booking-sessions-list__location a:hover' => 'color: {{VALUE}};',
				],
			]
		);

		$this->end_controls_section();

		// =====================================================================
		// 11b. Room
		// =====================================================================
		// Room is a sub-detail of Location (rule 122) and renders just below it
		// in all three views. It gets its OWN section (not folded into Location)
		// because show_room is independent of show_location — a studio can show
		// room without location, and a Location-conditioned section would hide
		// these controls in that case. Mirrors the Location control set; the
		// popover selector is paired (body-mounted, rule 117).
		$this->start_controls_section(
			'section_style_room',
			[
				'label'     => esc_html__( 'Room', 'gather-grove-booking' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => [ 'show_room' => 'yes' ],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'room_typography',
				'selector' => '{{WRAPPER}} .gg-booking-schedule-card__room, {{WRAPPER}} .gg-booking-sessions-list__room, {{WRAPPER}} .gg-booking-cal-popover__room, .gg-booking-cal-popover__room',
			]
		);

		$this->add_control(
			'room_color',
			[
				'label'     => esc_html__( 'Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-schedule-card__room, {{WRAPPER}} .gg-booking-sessions-list__room, {{WRAPPER}} .gg-booking-cal-popover__room, .gg-booking-cal-popover__room' => 'color: {{VALUE}};',
				],
			]
		);

		$this->end_controls_section();

		// =====================================================================
		// 14. Price
		// =====================================================================
		// Price before Capacity — outside-in render order (price renders above
		// capacity in card + list; v1.0.9 standardisation).
		$this->start_controls_section(
			'section_style_price',
			[
				'label'     => esc_html__( 'Price', 'gather-grove-booking' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => [ 'show_price' => 'yes' ],
			]
		);

		// Paired popover selector (rule 117 popover exception): the {{WRAPPER}}
		// half repaints the editor-preview popover price; the bare half styles
		// the body-mounted live popover price.
		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'price_typography',
				'selector' => '{{WRAPPER}} .gg-booking-sessions-list__price, {{WRAPPER}} .gg-booking-schedule-card__price, {{WRAPPER}} .gg-booking-cal-popover__price, .gg-booking-cal-popover__price',
			]
		);

		$this->add_control(
			'price_color',
			[
				'label'     => esc_html__( 'Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-sessions-list__price, {{WRAPPER}} .gg-booking-schedule-card__price, {{WRAPPER}} .gg-booking-cal-popover__price, .gg-booking-cal-popover__price' => 'color: {{VALUE}};',
				],
			]
		);

		$this->end_controls_section();

		// =====================================================================
		// 15. Capacity (Spots Left / Full)
		// =====================================================================
		$this->start_controls_section(
			'section_style_capacity',
			[
				'label'     => esc_html__( 'Capacity', 'gather-grove-booking' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => [ 'show_capacity' => 'yes' ],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'capacity_typography',
				'selector' => '{{WRAPPER}} .gg-booking-schedule-card__capacity, {{WRAPPER}} .gg-booking-sessions-list__capacity, {{WRAPPER}} .gg-booking-cal-popover__capacity, .gg-booking-cal-popover__capacity',
			]
		);

		$this->add_control(
			'capacity_color',
			[
				'label'     => esc_html__( 'Color (Available)', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-schedule-card__capacity, {{WRAPPER}} .gg-booking-sessions-list__capacity, {{WRAPPER}} .gg-booking-cal-popover__capacity, .gg-booking-cal-popover__capacity' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'capacity_full_color',
			[
				'label'     => esc_html__( 'Color (Full)', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-schedule-card__capacity--full' => 'color: {{VALUE}};',
				],
			]
		);

		$this->end_controls_section();

		// =====================================================================
		// 16. Description (Calendar popover only)
		// =====================================================================
		$this->start_controls_section(
			'section_style_description',
			[
				'label'     => esc_html__( 'Description', 'gather-grove-booking' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => [
					'view_mode'        => 'calendar',
					'show_description' => 'yes',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'description_typography',
				// Paired selector: editor-preview popover ({{WRAPPER}}) + body-mounted
				// live popover (bare). Rule 117 popover exception.
				'selector' => '{{WRAPPER}} .gg-booking-cal-popover__desc, .gg-booking-cal-popover__desc',
			]
		);

		$this->add_control(
			'description_color',
			[
				'label'     => esc_html__( 'Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-cal-popover__desc, .gg-booking-cal-popover__desc' => 'color: {{VALUE}};',
				],
			]
		);

		$this->end_controls_section();

		// =====================================================================
		// 17. Book Button — applies to ALL views via paired selectors
		// =====================================================================
		// Single source of truth for the Book Now / Join Waitlist button
		// across Cards, List, AND the Calendar popover. The popover button is
		// body-mounted, so its segment is a PAIRED selector ({{WRAPPER}} … , …):
		// the {{WRAPPER}} half repaints the editor-preview popover button, the
		// bare half styles the live body-mounted one (rule 117 popover exception).
		$book_btn = '{{WRAPPER}} .gg-booking-schedule-card__actions .gg-booking-btn, {{WRAPPER}} .gg-booking-sessions-list__action .gg-booking-btn, {{WRAPPER}} .gg-booking-cal-popover__book, .gg-booking-cal-popover__book';

		$this->start_controls_section(
			'section_style_book_button',
			[
				'label' => esc_html__( 'Book Button', 'gather-grove-booking' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		// Primary CTA across Cards, List, AND the Calendar popover (paired
		// selector reaches the body-mounted popover button). Migrated to the Kit
		// button standard (v1.0.6-beta): the press-:active tab was dropped, the
		// border kept as a full Border group via with_border. is_anchor stays
		// false to preserve the prior selectors (no theme link-colour defense).
		$this->gg_register_button_controls(
			[
				'prefix'      => 'button',
				'selector'    => $book_btn,
				'primary'     => true,
				'with_border' => true,
			]
		);

		// Full / Waitlist State — the same button in its session-full state
		// (rendered with the `--secondary` modifier + "Join Waitlist" label). A
		// state-variant override (Kit pattern): shape (typography / radius /
		// padding) is SHARED from the base above; this only overrides the
		// appearance (colour / bg / border / shadow), so it's fully stylable
		// while staying beautiful-by-default (the `--secondary` outline look).
		// Built by reusing the button builder with shape controls off — no new
		// Kit API. Scoped to the `--secondary` full-state button across card /
		// list / popover.
		$waitlist_btn = '{{WRAPPER}} .gg-booking-schedule-card__actions .gg-booking-btn--secondary, {{WRAPPER}} .gg-booking-sessions-list__action .gg-booking-btn--secondary, {{WRAPPER}} .gg-booking-cal-popover__book.gg-booking-btn--secondary, .gg-booking-cal-popover__book.gg-booking-btn--secondary';
		$this->gg_register_button_controls(
			[
				'prefix'          => 'waitlist_button',
				'selector'        => $waitlist_btn,
				'heading'         => esc_html__( 'Full / Waitlist State', 'gather-grove-booking' ),
				'primary'         => true,
				'with_typography' => false,
				'with_dimensions' => false,
			]
		);

		$this->end_controls_section();

		// =====================================================================
		// 18. Calendar Surface (grid background, lines, today highlight, frame)
		// =====================================================================
		// Drives FullCalendar's native --fc-* CSS variables on the calendar
		// container so the values cascade into the month grid, the week
		// time-grid AND the list view at once (FC reads these vars itself — no
		// competing .fc-* overrides, so none of the load-order/specificity
		// fights of the toolbar arc). {{WRAPPER}} .gg-booking-calendar is (0,2,0),
		// which beats FC's runtime `.fc` (0,1,0) defaults regardless of load
		// order. Frame controls style the outer .gg-booking-calendar box. Gated
		// to the calendar view; all surfaces preview live in the editor now that
		// the real FullCalendar renders there (v1.1.23).
		$this->start_controls_section(
			'section_style_calendar_surface',
			[
				'label'     => esc_html__( 'Calendar Surface', 'gather-grove-booking' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => [ 'view_mode' => 'calendar' ],
			]
		);

		// NOTE: there is intentionally NO single "calendar background" control.
		// A container/page background bleeds through FullCalendar's transparent
		// day + header cells (and would tint Today and any un-painted cell),
		// which reads as a bug rather than a feature. Each region is coloured by
		// its own non-overlapping control instead: Day Cell Background (grid),
		// Day Headers → Background (header row), Today Highlight (today), and the
		// Toolbar section's background (chrome). None of those bleed into cells.

		// Grid line colour — --fc-border-color draws month cell borders, the
		// week slot + hour lines, and list separators alike.
		$this->add_control(
			'calendar_border_color',
			[
				'label'     => esc_html__( 'Grid Line Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-calendar' => '--fc-border-color: {{VALUE}};',
				],
			]
		);

		// Today highlight — tints today's cell (month) and today's column
		// (week) via --fc-today-bg-color.
		$this->add_control(
			'calendar_today_bg_color',
			[
				'label'     => esc_html__( 'Today Highlight', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-calendar' => '--fc-today-bg-color: {{VALUE}};',
				],
			]
		);

		// --- Day cells -------------------------------------------------------
		// FullCalendar paints a background on ONLY the sticky header row, the
		// selection highlight, and today — the regular day cells + time-slot
		// lanes are transparent, so any grey there is the host theme showing
		// through. These controls feed --gg-cal-* vars that base CSS paints onto
		// the cells (covering the theme grey). Every base rule uses
		// :not(.fc-day-today) so the Today Highlight always wins on top. Day Cell
		// Background covers Month day cells + the Week all-day row + Week time-grid
		// columns; the Week column-stripe falls back to the same --gg-cal-cell-bg
		// on its non-striped columns, so striping never re-exposes the theme grey.
		$this->add_control(
			'calendar_day_cells_heading',
			[
				'label'     => esc_html__( 'Day Cells', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::HEADING,
				'separator' => 'before',
			]
		);

		$this->add_control(
			'calendar_day_cell_bg',
			[
				'label'       => esc_html__( 'Day Cell Background', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::COLOR,
				'description' => esc_html__( 'Paints the grid day cells + week time-slot lanes. Use this to recolor the grey shading (which usually comes from your theme showing through FullCalendar\'s transparent cells). Today keeps its own highlight.', 'gather-grove-booking' ),
				'selectors'   => [
					// Feeds --gg-cal-cell-bg; base CSS paints the month day cells +
					// week columns from it, and the Week column-stripe falls back to
					// it on non-striped columns (so the stripe can't re-expose grey).
					'{{WRAPPER}} .gg-booking-calendar' => '--gg-cal-cell-bg: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'calendar_day_cell_alt_bg',
			[
				'label'       => esc_html__( 'Alternate Row Shading', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::COLOR,
				'description' => esc_html__( 'Optional — shades every other week row (Month view) in this color, layered over the Day Cell Background, for a striped look. Leave empty for a flat fill.', 'gather-grove-booking' ),
				'selectors'   => [
					'{{WRAPPER}} .gg-booking-calendar .fc-daygrid-body tr:nth-child(even) .fc-daygrid-day:not(.fc-day-today)' => 'background-color: {{VALUE}};',
				],
			]
		);

		// --- Outer frame (the .gg-booking-calendar box itself) ----------------
		$this->add_control(
			'calendar_frame_heading',
			[
				'label'     => esc_html__( 'Frame', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::HEADING,
				'separator' => 'before',
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Border::get_type(),
			[
				'name'     => 'calendar_frame_border',
				'selector' => '{{WRAPPER}} .gg-booking-calendar',
			]
		);

		$this->add_responsive_control(
			'calendar_frame_radius',
			[
				'label'      => esc_html__( 'Border Radius', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', '%' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-calendar' => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);

		$this->add_responsive_control(
			'calendar_frame_padding',
			[
				'label'      => esc_html__( 'Padding', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', 'em', '%' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-calendar' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Box_Shadow::get_type(),
			[
				'name'     => 'calendar_frame_shadow',
				'selector' => '{{WRAPPER}} .gg-booking-calendar',
			]
		);

		$this->end_controls_section();

		// =====================================================================
		// 19. Calendar Toolbar (Month / Week / List buttons)
		// =====================================================================
		$this->start_controls_section(
			'section_style_calendar_toolbar',
			[
				'label'     => esc_html__( 'Calendar Toolbar', 'gather-grove-booking' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => [ 'view_mode' => 'calendar' ],
			]
		);

		// Toolbar row background — paints ONLY the toolbar strip (.fc-header-toolbar),
		// which is not an ancestor of the grid cells, so it gives the "coloured
		// chrome" look without bleeding into the day cells (the reason there is no
		// global calendar-background control — see the Calendar Surface section).
		$this->add_control(
			'calendar_toolbar_bg',
			[
				'label'     => esc_html__( 'Toolbar Background', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-calendar .fc-header-toolbar' => 'background-color: {{VALUE}};',
				],
			]
		);

		// Toolbar nav buttons — Toggle/Selectable class (Kit button standard).
		// Standard button typography (buttons only); the toolbar TITLE is a
		// separate text element with its own typography + colour below — so the
		// button typography conforms to every other widget rather than bleeding
		// onto the title. "active" = the current view (.fc-button-active) → the
		// builder's Selected tab; the old calendar_toolbar_active_* keys are
		// retired in favour of *_selected_*.
		$this->gg_register_button_controls(
			[
				'prefix'            => 'calendar_toolbar',
				'selector'          => '{{WRAPPER}} .gg-booking-calendar .fc-button-primary',
				'selected_selector' => '{{WRAPPER}} .gg-booking-calendar .fc-button-primary:not(:disabled).fc-button-active',
				'with_selected'     => true,
				'primary'           => true,
			]
		);

		// Space between the toolbar button groups (prev/next group ↔ today ↔
		// view-switcher). Drives --gg-cal-toolbar-button-gap on the WRAPPER so it
		// cascades to BOTH the live body of FullCalendar's .fc-toolbar-chunk AND
		// the editor placeholder's mock chunk — the single source of truth that
		// keeps editor and live in sync (the pre-1.1.2 mock hardcoded 4px while
		// live FC used its own default, so they never matched). Grouped buttons
		// (Month/Week/List share borders inside .fc-button-group) are unaffected
		// — the gap only separates the flex children of the chunk.
		$this->add_responsive_control(
			'calendar_toolbar_button_gap',
			[
				'label'      => esc_html__( 'Button Spacing', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => [ 'px' ],
				'range'      => [ 'px' => [ 'min' => 0, 'max' => 40 ] ],
				'selectors'  => [
					'{{WRAPPER}}' => '--gg-cal-toolbar-button-gap: {{SIZE}}{{UNIT}};',
				],
			]
		);

		// Toolbar title ("May 2026") — its own text-element controls, kept
		// separate from the button typography so fonts behave consistently.
		$this->add_control(
			'calendar_toolbar_title_heading',
			[
				'label'     => esc_html__( 'Toolbar Title', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::HEADING,
				'separator' => 'before',
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'calendar_toolbar_title_typography',
				'selector' => '{{WRAPPER}} .gg-booking-calendar .fc-toolbar-title',
			]
		);

		$this->add_control(
			'calendar_toolbar_title_color',
			[
				'label'     => esc_html__( 'Title Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-calendar .fc-toolbar-title' => 'color: {{VALUE}};',
				],
			]
		);

		$this->end_controls_section();

		// =====================================================================
		// 18b. Day Headers (the Sun / Mon / Tue … column label row)
		// =====================================================================
		// The day-of-week header row, shared by Month and Week (`Sun` vs
		// `Sun 5/31`). Background on the header cell, typography + colour on the
		// label text. Gated to the calendar view.
		$this->start_controls_section(
			'section_style_calendar_dayheaders',
			[
				'label'     => esc_html__( 'Calendar Day Headers', 'gather-grove-booking' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => [ 'view_mode' => 'calendar' ],
			]
		);

		$this->add_control(
			'calendar_dayheader_bg',
			[
				'label'       => esc_html__( 'Background', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::COLOR,
				'description' => esc_html__( 'Colors the day-of-week label cells AND the empty top-left corner in Week view, so the whole top row reads as one continuous band.', 'gather-grove-booking' ),
				'selectors'   => [
					// Day-label cells + the Week-view top-left corner (the axis cell
					// in the header row, left of Sun/Mon) so the header is one band.
					'{{WRAPPER}} .gg-booking-calendar .fc-col-header-cell, {{WRAPPER}} .gg-booking-calendar .fc-col-header .fc-timegrid-axis' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'calendar_dayheader_typography',
				'selector' => '{{WRAPPER}} .gg-booking-calendar .fc-col-header-cell-cushion',
			]
		);

		$this->add_control(
			'calendar_dayheader_color',
			[
				'label'     => esc_html__( 'Text Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-calendar .fc-col-header-cell-cushion' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_responsive_control(
			'calendar_dayheader_padding',
			[
				'label'      => esc_html__( 'Padding', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', 'em' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-calendar .fc-col-header-cell-cushion' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);

		$this->end_controls_section();

		// =====================================================================
		// 18c. Day Number (the date number in each Month cell)
		// =====================================================================
		$this->start_controls_section(
			'section_style_calendar_daynumber',
			[
				'label'     => esc_html__( 'Calendar Day Number', 'gather-grove-booking' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => [ 'view_mode' => 'calendar' ],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'calendar_daynumber_typography',
				'selector' => '{{WRAPPER}} .gg-booking-calendar .fc-daygrid-day-number',
			]
		);

		$this->add_control(
			'calendar_daynumber_color',
			[
				'label'     => esc_html__( 'Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-calendar .fc-daygrid-day-number' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'calendar_daynumber_today_color',
			[
				'label'     => esc_html__( 'Today\'s Number Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					// (0,3,0) beats the base number rule so Today\'s date can stand out.
					'{{WRAPPER}} .gg-booking-calendar .fc-day-today .fc-daygrid-day-number' => 'color: {{VALUE}};',
				],
			]
		);

		$this->end_controls_section();

		// =====================================================================
		// 20. Calendar Events (colored class pills on the calendar grid)
		// =====================================================================
		$this->start_controls_section(
			'section_style_calendar_events',
			[
				'label'     => esc_html__( 'Calendar Events', 'gather-grove-booking' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => [ 'view_mode' => 'calendar' ],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'cal_event_typography',
				'label'    => esc_html__( 'Event Typography', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-calendar .fc-daygrid-event',
			]
		);

		$this->add_control(
			'cal_event_text_color',
			[
				'label'       => esc_html__( 'Event Text Color', 'gather-grove-booking' ),
				'description' => esc_html__( 'Text color on the colored class pills. Defaults to white.', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::COLOR,
				'selectors'   => [
					'{{WRAPPER}} .gg-booking-widget-inner' => '--gg-class-event-text: {{VALUE}};',
				],
			]
		);

		$this->add_responsive_control(
			'cal_event_padding',
			[
				'label'      => esc_html__( 'Event Padding', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', 'em' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-calendar .fc-daygrid-event' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);

		$this->add_responsive_control(
			'cal_event_border_radius',
			[
				'label'      => esc_html__( 'Event Border Radius', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', '%' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-calendar .fc-daygrid-event' => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);

		$this->add_control(
			'cal_event_hover_opacity',
			[
				'label'       => esc_html__( 'Hover Opacity', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::SLIDER,
				'size_units'  => [ '%' ],
				'range'       => [ '%' => [ 'min' => 30, 'max' => 100, 'step' => 5 ] ],
				'default'     => [ 'unit' => '%', 'size' => 85 ],
				'selectors'   => [
					'{{WRAPPER}} .gg-booking-calendar .fc-daygrid-event:hover' => 'opacity: calc({{SIZE}} / 100);',
				],
				'description' => esc_html__( 'Opacity applied to event pills on hover. 100% = no change.', 'gather-grove-booking' ),
			]
		);

		$this->add_responsive_control(
			'cal_event_hover_transition',
			[
				'label'      => esc_html__( 'Hover Transition', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => [ 'ms' ],
				'range'      => [ 'ms' => [ 'min' => 0, 'max' => 1000, 'step' => 25 ] ],
				'default'    => [ 'unit' => 'ms', 'size' => 150 ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-calendar .fc-daygrid-event' => 'transition: opacity {{SIZE}}{{UNIT}} ease;',
				],
			]
		);

		$this->end_controls_section();

		// =====================================================================
		// 19b. Week Time-Grid (timeGridWeek — day columns, axis, slots)
		// =====================================================================
		// Styling specific to the Week (time-grid) view: alternating day-column
		// shading, the time-axis (hour labels + "all-day" gutter), the now-
		// indicator line, slot height, and the structural divider/axis grey that
		// FullCalendar leaves transparent (so the host theme shows through). The
		// .fc-timegrid-* classes only exist in week/day views, so these never
		// touch the Month grid. Gated to the calendar view.
		$this->start_controls_section(
			'section_style_calendar_timegrid',
			[
				'label'     => esc_html__( 'Calendar Week (Time Grid)', 'gather-grove-booking' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => [ 'view_mode' => 'calendar' ],
			]
		);

		// Alternating day-column shading — positional nth-child so it alternates
		// regardless of the week's start day (the first td in each row is the
		// time axis, so the day columns are children 2-8; even = cols 1/3/5/7).
		// Layered over the Day Cell Background; :not(.fc-day-today) keeps Today on
		// top. (0,6,1) beats the Day Cell Background rule (0,4,0).
		// The colour feeds a CSS var; the parity toggle routes it to the even OR
		// odd column var (selectors_dictionary — rule 28, no ternaries in
		// selectors). Base CSS carries the two :nth-child rules that read each
		// var, so the live + editor calendars need no JS. Today is excluded in
		// the base rules so the highlight always wins.
		$this->add_control(
			'calendar_week_col_alt_bg',
			[
				'label'       => esc_html__( 'Alternating Column Shading', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::COLOR,
				'description' => esc_html__( 'Shades every other day column in Week view (the column equivalent of the Month row striping). Layered over the Day Cell Background; Today keeps its highlight. Use "Shaded Columns" below to choose which set. Leave empty for a flat fill.', 'gather-grove-booking' ),
				'selectors'   => [
					'{{WRAPPER}} .gg-booking-calendar' => '--gg-cal-week-stripe: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'calendar_week_col_alt_parity',
			[
				'label'                => esc_html__( 'Shaded Columns', 'gather-grove-booking' ),
				'type'                 => \Elementor\Controls_Manager::SELECT,
				'default'              => 'even',
				'options'              => [
					'even' => esc_html__( '1st, 3rd, 5th, 7th', 'gather-grove-booking' ),
					'odd'  => esc_html__( '2nd, 4th, 6th', 'gather-grove-booking' ),
				],
				// Set ONLY the chosen parity's var — the other stays unset so its
				// base rule falls back to --gg-cal-cell-bg (no transparent clobber).
				'selectors_dictionary' => [
					'even' => '--gg-cal-week-stripe-even: var(--gg-cal-week-stripe);',
					'odd'  => '--gg-cal-week-stripe-odd: var(--gg-cal-week-stripe);',
				],
				'selectors'            => [
					'{{WRAPPER}} .gg-booking-calendar' => '{{VALUE}}',
				],
				'condition'            => [ 'calendar_week_col_alt_bg!' => '' ],
			]
		);

		// Structural divider + axis gutter background — these FC cells are
		// transparent, so any grey there is the host theme showing through (the
		// strip under the "all-day" row). This recolors them.
		$this->add_control(
			'calendar_week_axis_bg',
			[
				'label'       => esc_html__( 'Axis / Divider Background', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::COLOR,
				'description' => esc_html__( 'Recolors the left time-axis gutter and the strip below the all-day row (where the theme grey can show through FullCalendar\'s transparent structural cells).', 'gather-grove-booking' ),
				'selectors'   => [
					'{{WRAPPER}} .gg-booking-calendar .fc-timegrid-axis'    => 'background-color: {{VALUE}};',
					'{{WRAPPER}} .gg-booking-calendar .fc-timegrid-divider' => 'background-color: {{VALUE}};',
				],
			]
		);

		// --- Time axis (hour labels + "all-day" gutter text) ------------------
		$this->add_control(
			'calendar_week_axis_heading',
			[
				'label'     => esc_html__( 'Time Axis', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::HEADING,
				'separator' => 'before',
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'calendar_week_axis_typography',
				'selector' => '{{WRAPPER}} .gg-booking-calendar .fc-timegrid-slot-label-cushion, {{WRAPPER}} .gg-booking-calendar .fc-timegrid-axis-cushion',
			]
		);

		$this->add_control(
			'calendar_week_axis_color',
			[
				'label'     => esc_html__( 'Time Label Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-calendar .fc-timegrid-slot-label-cushion, {{WRAPPER}} .gg-booking-calendar .fc-timegrid-axis-cushion' => 'color: {{VALUE}};',
				],
			]
		);

		// --- Slots + now-indicator -------------------------------------------
		$this->add_control(
			'calendar_week_slot_heading',
			[
				'label'     => esc_html__( 'Slots', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::HEADING,
				'separator' => 'before',
			]
		);

		$this->add_responsive_control(
			'calendar_week_slot_height',
			[
				'label'      => esc_html__( 'Slot Height', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => [ 'px', 'em' ],
				'range'      => [
					'px' => [ 'min' => 12, 'max' => 80 ],
					'em' => [ 'min' => 1, 'max' => 5, 'step' => 0.1 ],
				],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-calendar .fc-timegrid-slot' => 'height: {{SIZE}}{{UNIT}};',
				],
			]
		);

		$this->add_control(
			'calendar_week_now_indicator_color',
			[
				'label'     => esc_html__( 'Now Indicator Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-calendar' => '--fc-now-indicator-color: {{VALUE}};',
				],
			]
		);

		$this->end_controls_section();

		// =====================================================================
		// 19c. List View (listWeek — day headings + event rows)
		// =====================================================================
		// Styling for the List view: the day-heading bands (which FullCalendar
		// shades grey via --fc-neutral-bg-color) and the event rows. Gated to the
		// calendar view; .fc-list-* classes only exist in list view.
		$this->start_controls_section(
			'section_style_calendar_list',
			[
				'label'     => esc_html__( 'Calendar List View', 'gather-grove-booking' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => [ 'view_mode' => 'calendar' ],
			]
		);

		// --- Day heading bands -----------------------------------------------
		$this->add_control(
			'calendar_list_day_heading',
			[
				'label' => esc_html__( 'Day Headings', 'gather-grove-booking' ),
				'type'  => \Elementor\Controls_Manager::HEADING,
			]
		);

		$this->add_control(
			'calendar_list_day_bg',
			[
				'label'       => esc_html__( 'Background', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::COLOR,
				'description' => esc_html__( 'The day-heading bands default to a grey (FullCalendar\'s neutral shade) — recolor them here.', 'gather-grove-booking' ),
				'selectors'   => [
					'{{WRAPPER}} .gg-booking-calendar .fc-list-day-cushion' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'calendar_list_day_typography',
				'selector' => '{{WRAPPER}} .gg-booking-calendar .fc-list-day-cushion',
			]
		);

		$this->add_control(
			'calendar_list_day_color',
			[
				'label'     => esc_html__( 'Text Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-calendar .fc-list-day-text, {{WRAPPER}} .gg-booking-calendar .fc-list-day-side-text' => 'color: {{VALUE}};',
				],
			]
		);

		// --- Event rows -------------------------------------------------------
		$this->add_control(
			'calendar_list_event_heading',
			[
				'label'     => esc_html__( 'Event Rows', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::HEADING,
				'separator' => 'before',
			]
		);

		// Resting row background — the device-agnostic one. List view is the
		// mobile default (rule 96) and touch screens have NO :hover, so the hover
		// control below never fires on a phone; this is how you brand the rows
		// on mobile. Direct rule on the row cells (FC leaves them transparent).
		$this->add_control(
			'calendar_list_event_bg',
			[
				'label'       => esc_html__( 'Row Background', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::COLOR,
				'selectors'   => [
					'{{WRAPPER}} .gg-booking-calendar .fc-list-event td' => 'background-color: {{VALUE}};',
				],
				'description' => esc_html__( 'Background for each event row. Applies on every device — use this for mobile, where the list is the default view and rows have no hover state.', 'gather-grove-booking' ),
			]
		);

		// Hover background — DESKTOP only (touch has no hover). A direct,
		// higher-specificity rule on `.fc-list-event:hover td` so it reliably
		// beats FullCalendar's injected `.fc .fc-list-event:hover td` default
		// (which reads --fc-list-event-hover-bg-color) without !important — the
		// rule-117 vendor-default pattern. (Was setting the FC var, which FC's
		// runtime-injected CSS could win over depending on load order.)
		$this->add_control(
			'calendar_list_event_hover_bg',
			[
				'label'       => esc_html__( 'Row Hover Background', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::COLOR,
				'selectors'   => [
					'{{WRAPPER}} .gg-booking-calendar .fc-list-event:hover td' => 'background-color: {{VALUE}};',
				],
				'description' => esc_html__( 'Desktop only — touch devices have no hover, so set Row Background above for mobile.', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'calendar_list_event_hover_transition',
			[
				'label'      => esc_html__( 'Row Hover Transition', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => [ 'ms' ],
				'range'      => [ 'ms' => [ 'min' => 0, 'max' => 1000, 'step' => 25 ] ],
				'default'    => [ 'unit' => 'ms', 'size' => 150 ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-calendar .fc-list-event td' => 'transition: background-color {{SIZE}}{{UNIT}} ease;',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'calendar_list_event_typography',
				'selector' => '{{WRAPPER}} .gg-booking-calendar .fc-list-event-title, {{WRAPPER}} .gg-booking-calendar .fc-list-event-time',
			]
		);

		// Title color — the list-event title is an <a> (the booking link), so its
		// colour (and :hover/:focus/:visited) is owned by the theme's `a {}`
		// rules, not the .fc-list-event-title cell. We therefore qualify the
		// anchor in ALL states (link/visited/hover/focus) so the studio's colour
		// actually wins — without this the title shows the theme link colour and,
		// on touch (no real hover, the list is the mobile default — rule 96), the
		// tapped/visited link stays "stuck on one colour." Same anchor-state
		// defence as the membership gate. (0,3,2) beats theme `a:hover` (0,0,2)
		// with no !important. The Title Hover Color below overrides hover/focus.
		$this->add_control(
			'calendar_list_event_title_color',
			[
				'label'     => esc_html__( 'Title Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-calendar .fc-list-event-title, {{WRAPPER}} .gg-booking-calendar .fc-list-event-title a, {{WRAPPER}} .gg-booking-calendar .fc-list-event-title a:link, {{WRAPPER}} .gg-booking-calendar .fc-list-event-title a:visited, {{WRAPPER}} .gg-booking-calendar .fc-list-event-title a:hover, {{WRAPPER}} .gg-booking-calendar .fc-list-event-title a:focus' => 'color: {{VALUE}};',
				],
				'description' => esc_html__( 'Title text colour in all states. Set this so the title no longer falls back to your theme link colour (which otherwise sticks after a tap on mobile).', 'gather-grove-booking' ),
			]
		);

		// Optional distinct hover/focus colour. Registered after Title Color so it
		// wins on hover/focus when set; left empty, the title stays the resting
		// colour above (so it never "flips" on a mobile tap).
		$this->add_control(
			'calendar_list_event_title_hover_color',
			[
				'label'       => esc_html__( 'Title Hover Color', 'gather-grove-booking' ),
				'type'        => \Elementor\Controls_Manager::COLOR,
				'selectors'   => [
					'{{WRAPPER}} .gg-booking-calendar .fc-list-event-title a:hover, {{WRAPPER}} .gg-booking-calendar .fc-list-event-title a:focus' => 'color: {{VALUE}};',
				],
				'description' => esc_html__( 'Desktop hover only. Leave empty to keep the title one colour (recommended for mobile, where there is no hover).', 'gather-grove-booking' ),
			]
		);

		$this->add_control(
			'calendar_list_event_time_color',
			[
				'label'     => esc_html__( 'Time Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-calendar .fc-list-event-time' => 'color: {{VALUE}};',
				],
			]
		);

		$this->end_controls_section();

		// =====================================================================
		// 21. Calendar Popover (container)
		// =====================================================================
		// Container chrome — bg, border, radius, shadow. Image, badges,
		// description, and book button all have their own sections.
		$this->start_controls_section(
			'section_style_calendar_popover',
			[
				'label'     => esc_html__( 'Calendar Popover', 'gather-grove-booking' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => [ 'view_mode' => 'calendar' ],
			]
		);

		// Paired selectors throughout this section: the {{WRAPPER}} half repaints
		// the editor-preview popover; the bare half styles the body-mounted live
		// popover (rule 117 popover exception).
		$this->add_control(
			'popover_background',
			[
				'label'     => esc_html__( 'Background', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-cal-popover, .gg-booking-cal-popover' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Border::get_type(),
			[
				'name'     => 'popover_border',
				'selector' => '{{WRAPPER}} .gg-booking-cal-popover, .gg-booking-cal-popover',
			]
		);

		$this->add_responsive_control(
			'popover_border_radius',
			[
				'label'      => esc_html__( 'Border Radius', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', '%' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-cal-popover, .gg-booking-cal-popover' => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Box_Shadow::get_type(),
			[
				'name'     => 'popover_box_shadow',
				'selector' => '{{WRAPPER}} .gg-booking-cal-popover, .gg-booking-cal-popover',
			]
		);

		$this->end_controls_section();

		// =====================================================================
		// 22. Popover Close Button (icon button — Kit IconButtonControls)
		// =====================================================================
		$this->start_controls_section(
			'section_style_popover_close',
			[
				'label'     => esc_html__( 'Popover Close Button', 'gather-grove-booking' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => [ 'view_mode' => 'calendar' ],
			]
		);

		// Icon button — Kit IconButtonControls: icon size, padding, radius,
		// border + box-shadow, Normal/Hover — matching the other primary
		// buttons. Body-mounted popover → paired selector (rule 117 popover
		// exception): the {{WRAPPER}} half repaints the editor-preview close
		// button, the bare half styles the live body-mounted one. The Kit's
		// per-segment pseudo-class suffixing handles both halves' :hover/:focus.
		// Direct properties replace the old --gg-popover-close-* var controls;
		// the base-CSS var defaults remain the beautiful-by-default baseline. Old
		// keys (popover_close_size / _bg / _hover_bg) are retired in favour of the
		// builder's *_icon_size / _background / _hover_background.
		$this->gg_register_icon_button_controls(
			[
				'prefix'      => 'popover_close',
				// Body-mounted popover: the second segment is scoped under
				// `.gg-booking-cal-popover` (0,2,0) — NOT a bare `.…__close`
				// (0,1,0) — so studio overrides beat Elementor's global Kit
				// button rule `.elementor-kit-N button` (0,1,1) on the live
				// front end. The {{WRAPPER}} segment covers the in-widget
				// editor preview. See the matching base rule in
				// gather-grove-booking.css (rule 117 popover exception).
				'selector'    => '{{WRAPPER}} .gg-booking-cal-popover__close, .gg-booking-cal-popover .gg-booking-cal-popover__close',
				'with_border' => true,
			]
		);

		$this->end_controls_section();

		// =====================================================================
		// 23. Pagination (card / list views)
		// =====================================================================
		$this->start_controls_section(
			'section_style_pagination',
			[
				'label'     => esc_html__( 'Pagination', 'gather-grove-booking' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => [ 'view_mode!' => 'calendar' ],
			]
		);

		$this->add_responsive_control(
			'pagination_align',
			[
				'label'     => esc_html__( 'Alignment', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::CHOOSE,
				'options'   => $flex_alignment_options,
				'default'   => 'center',
				'toggle'    => false,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-schedule-pagination' => 'justify-content: {{VALUE}};',
				],
			]
		);

		$this->add_responsive_control(
			'pagination_gap',
			[
				'label'      => esc_html__( 'Gap Between Pages', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => [ 'px' ],
				'range'      => [ 'px' => [ 'min' => 0, 'max' => 24 ] ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-schedule-pagination' => 'gap: {{SIZE}}{{UNIT}};',
				],
			]
		);

		// Page buttons — Toggle/Selectable class (Kit button standard). The
		// current page (.is-active) maps to the builder's Selected tab; the old
		// pagination_active_* keys are retired in favour of *_selected_*.
		// is_anchor stays false to preserve the prior (un-defended) selectors.
		$this->gg_register_button_controls(
			[
				'prefix'            => 'pagination',
				'selector'          => '{{WRAPPER}} .gg-booking-schedule-pagination__page',
				'selected_selector' => '{{WRAPPER}} .gg-booking-schedule-pagination__page.is-active',
				'with_selected'     => true,
				'primary'           => true,
			]
		);

		$this->end_controls_section();

		// =====================================================================
		// 24. Empty State
		// =====================================================================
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
				'label'    => esc_html__( 'Typography', 'gather-grove-booking' ),
				'selector' => '{{WRAPPER}} .gg-booking-schedule__empty',
			]
		);

		$this->add_control(
			'empty_text_color',
			[
				'label'     => esc_html__( 'Text Color', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-schedule__empty' => 'color: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'empty_background',
			[
				'label'     => esc_html__( 'Background', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-schedule__empty' => 'background-color: {{VALUE}};',
				],
			]
		);

		$this->add_responsive_control(
			'empty_padding',
			[
				'label'      => esc_html__( 'Padding', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', 'em' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-schedule__empty' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);

		$this->add_responsive_control(
			'empty_border_radius',
			[
				'label'      => esc_html__( 'Border Radius', 'gather-grove-booking' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', '%' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-schedule__empty' => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Border::get_type(),
			[
				'name'     => 'empty_border',
				'selector' => '{{WRAPPER}} .gg-booking-schedule__empty',
			]
		);

		$this->add_responsive_control(
			'empty_text_align',
			[
				'label'     => esc_html__( 'Text Alignment', 'gather-grove-booking' ),
				'type'      => \Elementor\Controls_Manager::CHOOSE,
				'options'   => $text_alignment_options,
				'default'   => 'center',
				'toggle'    => true,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-schedule__empty' => 'text-align: {{VALUE}};',
				],
			]
		);

		$this->end_controls_section();
	}

	/**
	 * Returns the [term_id => name] options used by the category select control.
	 *
	 * @return array<int|string, string>
	 */
	private function get_category_options(): array {
		$options = [ '' => esc_html__( 'All categories', 'gather-grove-booking' ) ];

		$terms = get_terms(
			[
				'taxonomy'   => 'ggrove_class_category',
				'hide_empty' => false,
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

	/**
	 * Returns [term_id => name] options for the Class Type select control.
	 *
	 * @return array<int|string, string>
	 */
	private function get_type_options(): array {
		$options = [ '' => esc_html__( 'All Types', 'gather-grove-booking' ) ];
		$terms   = get_terms( [ 'taxonomy' => 'ggrove_class_type', 'hide_empty' => false ] );
		if ( is_wp_error( $terms ) ) {
			return $options;
		}
		foreach ( $terms as $term ) {
			$options[ (string) $term->term_id ] = $term->name;
		}
		return $options;
	}

	/**
	 * Returns [term_id => name] options for the Class Level select control.
	 *
	 * @return array<int|string, string>
	 */
	private function get_level_options(): array {
		$options = [ '' => esc_html__( 'All Levels', 'gather-grove-booking' ) ];
		$terms   = get_terms( [ 'taxonomy' => 'ggrove_class_level', 'hide_empty' => false ] );
		if ( is_wp_error( $terms ) ) {
			return $options;
		}
		foreach ( $terms as $term ) {
			$options[ (string) $term->term_id ] = $term->name;
		}
		return $options;
	}

	/**
	 * Returns [post_id => title] options for the Instructor select control.
	 *
	 * @return array<int|string, string>
	 */
	private function get_instructor_options(): array {
		$options = [ '' => esc_html__( 'All Instructors', 'gather-grove-booking' ) ];
		$posts   = get_posts( [
			'post_type'      => 'ggrove_instructor',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
		] );
		foreach ( $posts as $post ) {
			$options[ (string) $post->ID ] = $post->post_title;
		}
		return $options;
	}

	/**
	 * Returns [post_id => title] options for the Location select control.
	 *
	 * @return array<int|string, string>
	 */
	private function get_location_options(): array {
		$options = [ '' => esc_html__( 'All Locations', 'gather-grove-booking' ) ];
		$posts   = get_posts( [
			'post_type'      => 'ggrove_location',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
		] );
		foreach ( $posts as $post ) {
			$options[ (string) $post->ID ] = $post->post_title;
		}
		return $options;
	}

	// ---------------------------------------------------------------------------
	// Render
	// ---------------------------------------------------------------------------

	/**
	 * Renders through ScheduleRenderer — the same body the shortcode and the REST
	 * fragments use (works without Elementor, 1.252.0).
	 */
	protected function render(): void {
		( new ScheduleRenderer( $this->get_settings_for_display(), (string) $this->get_id() ) )->render();
	}

	// ---------------------------------------------------------------------------
	// Data fetching
	// ---------------------------------------------------------------------------

	// ---------------------------------------------------------------------------
	// Sub-renderers
	// ---------------------------------------------------------------------------

}
