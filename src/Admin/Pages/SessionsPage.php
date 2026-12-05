<?php
/**
 * Gather Grove Sessions admin page.
 *
 * Renders the sessions list from {prefix}gg_sessions through Admin\Ui
 * (card, purpose-built table, toolbar, badges, pager) since 1.159.0, and
 * provides the AJAX handlers for editing, cancelling and completing sessions.
 *
 * Slug: gg-booking-sessions
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Pages;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\Logger;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Admin\SessionCourseLink;
use GatherGrove\Booking\Admin\Ui;
use GatherGrove\Booking\Services\InstructorConflictChecker;
use GatherGrove\Booking\Services\RoomConflictChecker;
use GatherGrove\Booking\Plugin;
use GatherGrove\Booking\Services\OnlineRoom\OnlineLinkResolver;
use GatherGrove\Booking\Services\OnlineRoom\OnlineRoomService;
use GatherGrove\Booking\Services\SessionCancelNotifier;
use GatherGrove\Booking\Services\SessionService;
use GatherGrove\Booking\Services\Zoom\ZoomHostStartLink;
use GatherGrove\Booking\Utilities\LabelHelper;

final class SessionsPage {

	/** Rows per page. */
	private const PER_PAGE = 25;

	/** Allowed date filter values. */
	private const ALLOWED_DATE_FILTERS = [ 'upcoming', 'today', 'this_week', 'past', 'all' ];

	/** Allowed status filter values. */
	private const ALLOWED_STATUSES = [ 'scheduled', 'completed', 'cancelled', 'postponed', 'archived' ];

	/** Allowed ORDER BY columns: sort key => [ table alias, column ]. */
	private const ALLOWED_ORDERBY = [
		'start_datetime' => [ 's', 'start_datetime' ],
		'status'         => [ 's', 'status' ],
		'class_name'     => [ 'p_class', 'post_title' ],
	];

	/** @var string Site timezone identifier. */
	private string $timezone = 'UTC';

	/** @var string Date format. */
	private string $date_format = 'F j, Y';

	/** @var string Time format. */
	private string $time_format = 'g:i a';

	/**
	 * Cache of class_id → array of block records (id, label, …), populated
	 * once per page render so a row can resolve its schedule_block_id to a
	 * label without hitting get_post_meta for every row.
	 *
	 * @var array<int, array<int, array<string, mixed>>>
	 */
	private array $block_cache = [];

	/**
	 * Registers AJAX handlers.
	 * Called from Admin::init() so hooks are registered before wp_ajax_* fires.
	 */
	public function register_ajax_hooks(): void {
		add_action( 'wp_ajax_gather_grove_cancel_session',           [ $this, 'ajax_cancel_session' ] );
		add_action( 'wp_ajax_gather_grove_complete_session',         [ $this, 'ajax_complete_session' ] );
		add_action( 'wp_ajax_gather_grove_cancel_session_series',    [ $this, 'ajax_cancel_session_series' ] );
		add_action( 'wp_ajax_gather_grove_clear_archived_sessions',  [ $this, 'ajax_clear_archived_sessions' ] );
		add_action( 'wp_ajax_gather_grove_clear_cancelled_sessions', [ $this, 'ajax_clear_cancelled_sessions' ] );
		add_action( 'wp_ajax_gather_grove_message_participants',     [ $this, 'ajax_message_participants' ] );
		add_action( 'wp_ajax_gather_grove_edit_session',             [ $this, 'ajax_edit_session' ] );
	}

	/**
	 * " 2 payments need a manual refund: bookings #12, #15." — '' when none
	 * (a failed card refund, or a booking marked paid nothing could refund).
	 *
	 * @param list<int> $booking_ids
	 */
	public static function manual_refund_note( array $booking_ids ): string {
		if ( [] === $booking_ids ) {
			return '';
		}
		return ' ' . sprintf(
			/* translators: 1: number of payments, 2: booking numbers */
			_n( '%1$d payment needs a manual refund: booking %2$s.', '%1$d payments need a manual refund: bookings %2$s.', count( $booking_ids ), 'gather-grove-booking' ),
			count( $booking_ids ),
			implode( ', ', array_map( static fn( int $id ): string => '#' . $id, $booking_ids ) )
		);
	}

	/**
	 * Renders the Sessions admin page.
	 */
	public function render(): void {
		if ( ! current_user_can( 'gg_manage_sessions' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'gather-grove-booking' ) );
		}

		global $wpdb;
		$sessions_t = DbTables::sessions();

		// Welcome empty state — no sessions exist at all. Shown before any
		// filter is applied so studio owners land on a clear call-to-action
		// instead of empty table chrome.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.DirectQuery
		$total_sessions = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i", $sessions_t ));
		if ( 0 === $total_sessions ) {
			$classes_url = admin_url( 'edit.php?post_type=ggrove_class' );

			Ui::page_open( __( 'Sessions', 'gather-grove-booking' ) );
			Ui::empty_state(
				__( 'No sessions yet.', 'gather-grove-booking' ),
				__( 'Sessions are generated automatically when you create and publish a Class. Head to Classes to get started.', 'gather-grove-booking' ),
				sprintf( '<a href="%s" class="button button-primary">%s</a>', esc_url( $classes_url ), esc_html__( 'Create Your First Class', 'gather-grove-booking' ) ),
				'🌿'
			);
			Ui::page_close();

			return;
		}

		$this->timezone    = DateTimeHelper::get_site_timezone();
		$this->date_format = SettingsManager::get( 'general.date_format', get_option( 'date_format', 'F j, Y' ) );
		$this->time_format = SettingsManager::get( 'general.time_format', get_option( 'time_format', 'g:i a' ) );

		$bookings_t     = DbTables::bookings();
		$archived_count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE status = %s",
				$sessions_t,
				'archived'
			)
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$show_archived = sanitize_text_field( wp_unslash( $_GET['show_archived'] ?? '' ) ) === '1';

		// Count archived sessions that have NO bookings — only those are
		// safe to purge. Sessions with any booking history (regardless of
		// status) are financial records and must be preserved.
		$purgeable_count = 0;
		if ( $show_archived && $archived_count > 0 ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$purgeable_count = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM %i s
				 WHERE s.status = 'archived'
				 AND NOT EXISTS (
				     SELECT 1 FROM %i b
				     WHERE b.session_id = s.id
				 )", $sessions_t, $bookings_t ));
		}
		$show_clear_archived = ( $show_archived && $purgeable_count > 0 );

		// Cancelled sessions with no bookings are the same class of clutter —
		// schedule rearrangements cancelled before anyone ever booked. Unlike
		// archived rows they are visible in the default list, so the purge
		// button is offered whenever any exist. Cancelled sessions WITH
		// booking history stay: those cancellations are studio history.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$cancelled_purgeable = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM %i s
			 WHERE s.status = 'cancelled'
			 AND NOT EXISTS (
			     SELECT 1 FROM %i b
			     WHERE b.session_id = s.id
			 )", $sessions_t, $bookings_t ));
		$show_clear_cancelled = ( $cancelled_purgeable > 0 );

		// Sort, page and rows. The base URL carries every current filter so
		// sorting and paging never drop a filter; only 'paged' is reset.
		$base_url = remove_query_arg( 'paged' );
		$sort     = Ui::sort_state( array_keys( self::ALLOWED_ORDERBY ), 'start_datetime', 'asc', $base_url );
		$page     = Ui::page_number();

		[ $total_items, $items ] = $this->query_items( $sort, $page, self::PER_PAGE );
		$this->prime_block_cache( $items );

		Ui::page_open(
			__( 'Sessions', 'gather-grove-booking' ),
			ClosuresPage::header_actions_html(),
			$total_sessions,
			__( 'Every scheduled occurrence of a class. Filter by date, status, instructor, or location. Click the row actions to edit a session, cancel it, or jump to its attendance roster.', 'gather-grove-booking' )
		);

		Ui::card_open( '', '', '', 'gg-booking-card--table' );

		printf( '<form id="gg-booking-sessions-filter" method="get" action="%s">', esc_url( admin_url( 'admin.php' ) ) );
		echo '<input type="hidden" name="page" value="gg-booking-sessions">';
		if ( $show_archived ) {
			echo '<input type="hidden" name="show_archived" value="1">';
		}

		Ui::toolbar_open();
		$this->render_filters();
		echo '<span class="gg-booking-toolbar__spacer"></span>';
		$this->render_housekeeping_actions( $show_archived, $archived_count, $show_clear_archived, $purgeable_count, $show_clear_cancelled, $cancelled_purgeable );
		Ui::toolbar_close();

		echo '</form>';

		Ui::table_open(
			[
				[
					'label' => __( 'Class', 'gather-grove-booking' ),
					'sort'  => 'class_name',
				],
				[
					'label' => __( 'Date & Time', 'gather-grove-booking' ),
					'sort'  => 'start_datetime',
				],
				[
					'label' => __( 'Duration', 'gather-grove-booking' ),
					'class' => 'column-duration',
				],
				__( 'Instructor', 'gather-grove-booking' ),
				__( 'Location', 'gather-grove-booking' ),
				[
					'label' => __( 'Capacity', 'gather-grove-booking' ),
					'class' => 'column-capacity',
				],
				[
					'label' => __( 'Status', 'gather-grove-booking' ),
					'sort'  => 'status',
					'class' => 'column-status',
				],
				[
					'label' => __( 'Actions', 'gather-grove-booking' ),
					'class' => 'column-actions',
				],
			],
			$sort,
			'gg-booking-sessions-table'
		);

		if ( empty( $items ) ) {
			Ui::empty_row( __( 'No sessions match the current filters.', 'gather-grove-booking' ), 8 );
		}

		foreach ( $items as $item ) {
			$this->render_row( $item );
		}

		Ui::table_close();
		Ui::pager( $total_items, self::PER_PAGE, $page, $base_url );
		Ui::card_close();

		$this->render_cancel_modal();
		$this->render_edit_session_modal();
		( new SessionCourseLink() )->render_modal();
		if ( $show_clear_archived ) {
			$this->render_clear_archived_modal( $purgeable_count );
		}
		if ( $show_clear_cancelled ) {
			$this->render_clear_cancelled_modal( $cancelled_purgeable );
		}

		Ui::page_close();
	}

	// ── List query ───────────────────────────────────────────────────────────

	/**
	 * Counts and fetches the page of sessions the current filters select.
	 *
	 * @param array{orderby: string, order: string, base_url: string} $sort     From Ui::sort_state().
	 * @param int                                                       $page     1-based page.
	 * @param int                                                       $per_page Rows per page.
	 * @return array{0: int, 1: array<int, object>} [ total rows, rows on this page ].
	 */
	private function query_items( array $sort, int $page, int $per_page ): array {
		$offset = ( $page - 1 ) * $per_page;

		[ $from, $to, $subs_only, $status, $show_archived, $class_id, $block_id, $loc_id, $day_start, $day_end, $like ] = $this->filter_values();

		global $wpdb;

		// Whitelisted ORDER BY, bound as %i.%i.
		[ $order_alias, $order_col ] = self::ALLOWED_ORDERBY[ $sort['orderby'] ] ?? [ 's', 'start_datetime' ];
		$desc                        = 'desc' === $sort['order'];

		// Every filter is folded into ONE fixed statement via bindable flags:
		// an empty value (or 0) disables its clause. The DATE bounds are the
		// exception — MySQL 8 will not compare a DATETIME with '' even behind
		// a true flag, so filter_values() binds a real datetime at each end
		// (DateTimeHelper::db_lower_bound / db_upper_bound) and the clause
		// compares directly. The argument lists are spelled out in full so the
		// placeholder count is auditable.

		// COUNT.
		$total_items = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM %i s
			 LEFT JOIN {$wpdb->posts} p_class ON p_class.ID = s.class_id
			 LEFT JOIN {$wpdb->posts} p_instr ON p_instr.ID = s.instructor_id
			 LEFT JOIN {$wpdb->posts} sub_ip  ON sub_ip.ID  = s.sub_instructor_id
			 WHERE s.start_datetime >= %s
			   AND s.start_datetime < %s
			   AND ( %d = 0 OR ( s.is_substitute = 1 AND s.sub_instructor_id IS NOT NULL AND s.sub_instructor_id > 0 ) )
			   AND ( %s = '' OR s.status = %s )
			   AND ( %d = 1 OR s.status <> 'archived' )
			   AND ( %d = 0 OR s.class_id = %d )
			   AND ( %s = '' OR s.schedule_block_id = %s )
			   AND ( %d = 0 OR s.location_id = %d )
			   AND s.start_datetime >= %s
			   AND s.start_datetime <= %s
			   AND ( %s = '' OR ( p_class.post_title LIKE %s OR p_instr.post_title LIKE %s OR sub_ip.post_title LIKE %s ) )",
			[
				DbTables::sessions(),
				$from,
				$to,
				$subs_only,
				$status, $status,
				$show_archived,
				$class_id, $class_id,
				$block_id, $block_id,
				$loc_id, $loc_id,
				$day_start,
				$day_end,
				$like, $like, $like, $like,
			]
		) );

		// Data. The sort direction cannot be bound, so the two directions
		// are two complete literal statements.
		if ( $desc ) {
			$items = $wpdb->get_results( $wpdb->prepare(
				"SELECT s.id, s.class_id, s.start_datetime, s.end_datetime,
				        s.capacity, s.seats_taken, s.status,
				        s.instructor_id, s.sub_instructor_id, s.is_substitute,
				        s.location_id, s.room_id, s.schedule_block_id,
				        s.notes AS session_note, s.is_overridden,
				        s.course_lesson_id, s.cohort_id, s.cohort_position, s.recording_url,
				        s.virtual_url, s.zoom_meeting_id, s.virtual_url_source,
				        p_class.post_title    AS class_name,
				        p_instr.post_title    AS instructor_name,
				        sub_ip.post_title     AS sub_instructor_name,
				        p_loc.post_title      AS location_name
				 FROM %i s
				 LEFT JOIN {$wpdb->posts} p_class ON p_class.ID = s.class_id
				 LEFT JOIN {$wpdb->posts} p_instr  ON p_instr.ID  = s.instructor_id
				 LEFT JOIN {$wpdb->posts} sub_ip   ON sub_ip.ID   = s.sub_instructor_id
				 LEFT JOIN {$wpdb->posts} p_loc    ON p_loc.ID    = s.location_id
				 WHERE s.start_datetime >= %s
				   AND s.start_datetime < %s
				   AND ( %d = 0 OR ( s.is_substitute = 1 AND s.sub_instructor_id IS NOT NULL AND s.sub_instructor_id > 0 ) )
				   AND ( %s = '' OR s.status = %s )
				   AND ( %d = 1 OR s.status <> 'archived' )
				   AND ( %d = 0 OR s.class_id = %d )
				   AND ( %s = '' OR s.schedule_block_id = %s )
				   AND ( %d = 0 OR s.location_id = %d )
				   AND s.start_datetime >= %s
				   AND s.start_datetime <= %s
				   AND ( %s = '' OR ( p_class.post_title LIKE %s OR p_instr.post_title LIKE %s OR sub_ip.post_title LIKE %s ) )
				 ORDER BY %i.%i DESC
				 LIMIT %d OFFSET %d",
				[
					DbTables::sessions(),
					$from,
					$to,
					$subs_only,
					$status, $status,
					$show_archived,
					$class_id, $class_id,
					$block_id, $block_id,
					$loc_id, $loc_id,
					$day_start,
					$day_end,
					$like, $like, $like, $like,
					$order_alias, $order_col,
					$per_page, $offset,
				]
			) );
		} else {
			$items = $wpdb->get_results( $wpdb->prepare(
				"SELECT s.id, s.class_id, s.start_datetime, s.end_datetime,
				        s.capacity, s.seats_taken, s.status,
				        s.instructor_id, s.sub_instructor_id, s.is_substitute,
				        s.location_id, s.room_id, s.schedule_block_id,
				        s.notes AS session_note, s.is_overridden,
				        s.course_lesson_id, s.cohort_id, s.cohort_position, s.recording_url,
				        s.virtual_url, s.zoom_meeting_id, s.virtual_url_source,
				        p_class.post_title    AS class_name,
				        p_instr.post_title    AS instructor_name,
				        sub_ip.post_title     AS sub_instructor_name,
				        p_loc.post_title      AS location_name
				 FROM %i s
				 LEFT JOIN {$wpdb->posts} p_class ON p_class.ID = s.class_id
				 LEFT JOIN {$wpdb->posts} p_instr  ON p_instr.ID  = s.instructor_id
				 LEFT JOIN {$wpdb->posts} sub_ip   ON sub_ip.ID   = s.sub_instructor_id
				 LEFT JOIN {$wpdb->posts} p_loc    ON p_loc.ID    = s.location_id
				 WHERE s.start_datetime >= %s
				   AND s.start_datetime < %s
				   AND ( %d = 0 OR ( s.is_substitute = 1 AND s.sub_instructor_id IS NOT NULL AND s.sub_instructor_id > 0 ) )
				   AND ( %s = '' OR s.status = %s )
				   AND ( %d = 1 OR s.status <> 'archived' )
				   AND ( %d = 0 OR s.class_id = %d )
				   AND ( %s = '' OR s.schedule_block_id = %s )
				   AND ( %d = 0 OR s.location_id = %d )
				   AND s.start_datetime >= %s
				   AND s.start_datetime <= %s
				   AND ( %s = '' OR ( p_class.post_title LIKE %s OR p_instr.post_title LIKE %s OR sub_ip.post_title LIKE %s ) )
				 ORDER BY %i.%i ASC
				 LIMIT %d OFFSET %d",
				[
					DbTables::sessions(),
					$from,
					$to,
					$subs_only,
					$status, $status,
					$show_archived,
					$class_id, $class_id,
					$block_id, $block_id,
					$loc_id, $loc_id,
					$day_start,
					$day_end,
					$like, $like, $like, $like,
					$order_alias, $order_col,
					$per_page, $offset,
				]
			) );
		}

		if ( ! is_array( $items ) ) {
			$items = [];
		}

		return [ $total_items, $items ];
	}

	/**
	 * Populates the per-class block cache once per render so a row can
	 * resolve schedule_block_id → block label without calling get_post_meta()
	 * for every row. Only loads classes that actually appear on this page.
	 *
	 * @param array<int, object> $items Rows on this page.
	 */
	private function prime_block_cache( array $items ): void {
		$this->block_cache = [];
		$class_ids         = array_unique( array_filter( array_map(
			static fn( $row ) => (int) ( $row->class_id ?? 0 ),
			$items
		) ) );
		foreach ( $class_ids as $class_id ) {
			$this->block_cache[ $class_id ] = $this->load_blocks_for_class( $class_id );
		}
	}

	/**
	 * Reads the gg_class_schedule_blocks meta for one class and returns the
	 * decoded block array, or [] when no blocks meta exists. The toolbar's
	 * block filter reads the same source.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function load_blocks_for_class( int $class_id ): array {
		$json = (string) get_post_meta( $class_id, 'gg_class_schedule_blocks', true );
		if ( '' === $json ) {
			return [];
		}
		$decoded = json_decode( $json, true );
		return is_array( $decoded ) ? $decoded : [];
	}

	/**
	 * Resolves a session's schedule_block_id into a short label suitable for
	 * the class_name column. Returns '' when the class has zero or one block
	 * (no need to disambiguate).
	 */
	private function resolve_block_label( int $class_id, string $block_id ): string {
		$blocks = $this->block_cache[ $class_id ] ?? [];

		// Single-block (or no-block) classes don't need a label disambiguator.
		if ( count( $blocks ) < 2 ) {
			return '';
		}

		foreach ( $blocks as $idx => $block ) {
			if ( ( (string) ( $block['id'] ?? '' ) ) === $block_id ) {
				$label = trim( (string) ( $block['label'] ?? '' ) );
				if ( '' !== $label ) {
					return $label;
				}
				/* translators: %d: ordinal block index, 1-based */
				return sprintf( __( 'Schedule %d', 'gather-grove-booking' ), (int) $idx + 1 );
			}
		}

		// Session is tagged with a block id that no longer exists on the
		// class — likely a pre-PR-3 zombie. Surface clearly.
		return __( 'Orphan schedule', 'gather-grove-booking' );
	}

	// ── Toolbar ──────────────────────────────────────────────────────────────

	/**
	 * The filter controls: search, date range, specific date, substituted-only,
	 * status, class, schedule block and location, plus the Filter button.
	 * Echoed inside the page's <form method="get"> between Ui::toolbar_open()
	 * and Ui::toolbar_close().
	 */
	private function render_filters(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$date_filter   = sanitize_text_field( wp_unslash( $_GET['date_filter'] ?? 'upcoming' ) );
		$status_filter = sanitize_text_field( wp_unslash( $_GET['status_filter'] ?? '' ) );
		$class_filter  = absint( $_GET['class_filter'] ?? 0 );
		$loc_filter    = absint( $_GET['loc_filter'] ?? 0 );
		$show_archived = sanitize_text_field( wp_unslash( $_GET['show_archived'] ?? '' ) ) === '1';
		$search        = sanitize_text_field( wp_unslash( $_GET['gg_search'] ?? '' ) );
		$date_specific = sanitize_text_field( wp_unslash( $_GET['date_specific'] ?? '' ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		// Validate date_specific format — only accept YYYY-MM-DD.
		if ( $date_specific !== '' ) {
			$parsed = \DateTime::createFromFormat( 'Y-m-d', $date_specific );
			if ( ! $parsed || $parsed->format( 'Y-m-d' ) !== $date_specific ) {
				$date_specific = '';
			}
		}

		if ( ! in_array( $date_filter, self::ALLOWED_DATE_FILTERS, true ) ) {
			$date_filter = 'upcoming';
		}
		if ( $status_filter !== '' && ! in_array( $status_filter, self::ALLOWED_STATUSES, true ) ) {
			$status_filter = '';
		}

		$date_labels = [
			'upcoming'  => __( 'Upcoming', 'gather-grove-booking' ),
			'today'     => __( 'Today', 'gather-grove-booking' ),
			'this_week' => __( 'This Week', 'gather-grove-booking' ),
			'past'      => __( 'Past', 'gather-grove-booking' ),
			'all'       => __( 'All', 'gather-grove-booking' ),
		];

		$status_labels = [
			''           => __( 'All Statuses', 'gather-grove-booking' ),
			'scheduled'  => __( 'Scheduled', 'gather-grove-booking' ),
			'completed'  => __( 'Completed', 'gather-grove-booking' ),
			'cancelled'  => __( 'Cancelled', 'gather-grove-booking' ),
			'postponed'  => __( 'Postponed', 'gather-grove-booking' ),
		];

		// Only expose 'Archived' as a status filter option when archived rows
		// are actually being shown — otherwise selecting it would silently
		// return zero rows because the WHERE clause excludes them.
		if ( $show_archived ) {
			$status_labels['archived'] = __( 'Archived', 'gather-grove-booking' );
		}

		// Class dropdown options.
		$classes = get_posts( [
			'post_type'      => 'ggrove_class',
			'posts_per_page' => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
			'fields'         => 'ids',
		] );

		// Location dropdown options.
		$locations = get_posts( [
			'post_type'      => 'ggrove_location',
			'posts_per_page' => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
			'fields'         => 'ids',
		] );


		// Keyword search (class name or instructor name).
		echo '<input type="search" name="gg_search" id="gg-booking-sessions-search" class="gg-booking-sessions-search" value="'
			. esc_attr( $search )
			. '" placeholder="' . esc_attr__( 'Search class or instructor…', 'gather-grove-booking' ) . '" />';

		// Date filter.
		echo '<select name="date_filter">';
		foreach ( $date_labels as $val => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $val ),
				selected( $date_filter, $val, false ),
				esc_html( $label )
			);
		}
		echo '</select>';

		// Specific date picker — jumps to a single calendar day.
		echo '<input type="date" name="date_specific" id="gg-booking-sessions-date-specific" class="gg-booking-sessions-date-specific" value="'
			. esc_attr( $date_specific )
			. '" title="' . esc_attr__( 'Jump to a specific date', 'gather-grove-booking' ) . '" />';

		if ( '' !== $date_specific ) {
			$clear_url = remove_query_arg( 'date_specific' );
			echo '<a href="' . esc_url( $clear_url ) . '" class="gg-booking-filter-clear-date" title="'
				. esc_attr__( 'Clear date filter', 'gather-grove-booking' ) . '">✕</a>';
		}

		// Substituted-only toggle — the payroll reconciliation view.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$subs_only = '1' === sanitize_text_field( wp_unslash( $_GET['subs_only'] ?? '' ) );
		printf(
			'<label class="gg-booking-sessions-subs-only"><input type="checkbox" name="subs_only" value="1"%s /> %s</label>',
			checked( $subs_only, true, false ),
			esc_html__( 'Substituted only', 'gather-grove-booking' )
		);

		// Status filter.
		echo '<select name="status_filter">';
		foreach ( $status_labels as $val => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $val ),
				selected( $status_filter, $val, false ),
				esc_html( $label )
			);
		}
		echo '</select>';

		// Class filter.
		if ( ! empty( $classes ) ) {
			echo '<select name="class_filter">';
			printf( '<option value="0"%s>%s</option>', selected( $class_filter, 0, false ), esc_html__( 'All Classes', 'gather-grove-booking' ) );
			foreach ( $classes as $class_id ) {
				printf(
					'<option value="%d"%s>%s</option>',
					absint( $class_id ),
					selected( $class_filter, absint( $class_id ), false ),
					esc_html( get_the_title( $class_id ) )
				);
			}
			echo '</select>';
		}

		// Block filter — only meaningful (and only rendered) when a class is
		// already selected AND that class has 2+ blocks. For single-block
		// classes the dropdown would just have one option and add noise.
		if ( $class_filter > 0 ) {
			$class_blocks = $this->load_blocks_for_class( $class_filter );
			if ( count( $class_blocks ) > 1 ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$current_block = sanitize_text_field( wp_unslash( $_GET['block_filter'] ?? '' ) );
				echo '<select name="block_filter">';
				printf(
					'<option value=""%s>%s</option>',
					selected( $current_block, '', false ),
					esc_html__( 'All Schedules', 'gather-grove-booking' )
				);
				foreach ( $class_blocks as $idx => $block ) {
					$block_id    = (string) ( $block['id'] ?? '' );
					$block_label = trim( (string) ( $block['label'] ?? '' ) );
					if ( '' === $block_label ) {
						/* translators: %d: ordinal block index */
						$block_label = sprintf( __( 'Schedule %d', 'gather-grove-booking' ), (int) $idx + 1 );
					}
					printf(
						'<option value="%s"%s>%s</option>',
						esc_attr( $block_id ),
						selected( $current_block, $block_id, false ),
						esc_html( $block_label )
					);
				}
				echo '</select>';
			}
		}

		// Location filter.
		if ( ! empty( $locations ) ) {
			echo '<select name="loc_filter">';
			printf( '<option value="0"%s>%s</option>', selected( $loc_filter, 0, false ), esc_html__( 'All Locations', 'gather-grove-booking' ) );
			foreach ( $locations as $loc_id ) {
				printf(
					'<option value="%d"%s>%s</option>',
					absint( $loc_id ),
					selected( $loc_filter, absint( $loc_id ), false ),
					esc_html( get_the_title( $loc_id ) )
				);
			}
			echo '</select>';
		}

		submit_button( esc_html__( 'Filter', 'gather-grove-booking' ), 'button', 'filter_action', false );
	}

	/**
	 * The archived toggle and the two purge buttons, on the right of the
	 * toolbar. Ids and data attributes are what gather-grove-admin.js reads
	 * (initClearSessionsModal), so they stay exactly as they were.
	 */
	private function render_housekeeping_actions( bool $show_archived, int $archived_count, bool $show_clear_archived, int $purgeable_count, bool $show_clear_cancelled, int $cancelled_purgeable ): void {
		if ( $archived_count > 0 ) {
			// Build the toggle URL from the current request URI so existing
			// filters (date_filter, status_filter, etc.) are preserved.
			// Drop 'paged' so flipping the toggle always lands on page 1.
			$toggle_url = add_query_arg(
				'show_archived',
				$show_archived ? '0' : '1',
				remove_query_arg( 'paged' )
			);

			$toggle_label = $show_archived
				? __( 'Hide Archived', 'gather-grove-booking' )
				: sprintf(
					/* translators: %d: number of archived sessions */
					__( 'Show Archived (%d)', 'gather-grove-booking' ),
					(int) $archived_count
				);

			printf(
				'<a href="%s" class="button button-secondary gg-booking-archived-toggle">%s</a>',
				esc_url( $toggle_url ),
				esc_html( $toggle_label )
			);
		}

		if ( $show_clear_archived ) {
			printf(
				'<button type="button" id="gg-booking-clear-archived" class="button button-link-delete" data-nonce="%s" data-count="%d">%s</button>',
				esc_attr( wp_create_nonce( 'gather_grove_admin_session_action' ) ),
				(int) $purgeable_count,
				esc_html( sprintf(
					/* translators: %d: number of purgeable archived sessions */
					__( 'Clear Archived Sessions (%d)', 'gather-grove-booking' ),
					(int) $purgeable_count
				) )
			);
		}

		if ( $show_clear_cancelled ) {
			printf(
				'<button type="button" id="gg-booking-clear-cancelled" class="button button-link-delete" data-nonce="%s" data-count="%d">%s</button>',
				esc_attr( wp_create_nonce( 'gather_grove_admin_session_action' ) ),
				(int) $cancelled_purgeable,
				esc_html( sprintf(
					/* translators: %d: number of purgeable cancelled sessions */
					__( 'Clear Cancelled Sessions (%d)', 'gather-grove-booking' ),
					(int) $cancelled_purgeable
				) )
			);
		}
	}

	// ── Rows ─────────────────────────────────────────────────────────────────

	/**
	 * One session row. Archived rows are muted; the status badge is the pill
	 * the admin JS rewrites after Mark Complete / Cancel.
	 *
	 * @param object $item Session row from query_items().
	 */
	private function render_row( object $item ): void {
		$status = (string) ( $item->status ?? '' );

		if ( 'archived' === $status ) {
			echo '<tr class="is-muted gg-booking-row--archived">';
		} else {
			echo '<tr>';
		}

		echo '<td class="gg-booking-table__primary">';
		$this->class_cell( $item );
		echo '</td>';

		echo '<td>';
		$this->datetime_cell( $item );
		echo '</td>';

		echo '<td class="column-duration">' . esc_html( $this->duration_text( (string) ( $item->start_datetime ?? '' ), (string) ( $item->end_datetime ?? '' ) ) ) . '</td>';

		echo '<td>';
		$this->instructor_cell( $item );
		echo '</td>';

		echo '<td>';
		echo esc_html( (string) ( $item->location_name ?? '—' ) );
		$this->render_virtual_links( $item );
		echo '</td>';

		echo '<td class="column-capacity">';
		$this->capacity_cell( absint( $item->seats_taken ?? 0 ), absint( $item->capacity ?? 0 ) );
		echo '</td>';

		echo '<td class="column-status">';
		Ui::badge( ucwords( str_replace( '_', ' ', $status ) ), $status );
		echo '</td>';

		echo '<td class="column-actions">';
		Ui::row_actions( $this->render_actions_cell( $item ) );
		echo '</td>';

		echo '</tr>';
	}

	/**
	 * Class name, with the schedule-block label under it when the class has
	 * more than one block.
	 *
	 * @param object $item Session row.
	 */
	private function class_cell( object $item ): void {
		$class_name  = (string) ( $item->class_name ?? '' );
		$block_id    = (string) ( $item->schedule_block_id ?? '' );
		$class_id    = (int) ( $item->class_id ?? 0 );
		$block_label = ( '' !== $block_id && $class_id > 0 ) ? $this->resolve_block_label( $class_id, $block_id ) : '';

		if ( '' === $class_name ) {
			$class_name = '—';
		}

		if ( '' === $block_label ) {
			echo esc_html( $class_name );

			return;
		}

		echo '<span class="gg-booking-table__stack"><span>' . esc_html( $class_name ) . '</span>';
		Ui::muted( $block_label );
		echo '</span>';
	}

	/**
	 * Local start time linked to the attendance roster, plus the Customized
	 * badge for a manually edited occurrence.
	 *
	 * @param object $item Session row.
	 */
	private function datetime_cell( object $item ): void {
		$text       = $this->datetime_text( (string) ( $item->start_datetime ?? '' ) );
		$session_id = absint( $item->id ?? 0 );

		if ( $session_id > 0 && '—' !== $text ) {
			$attendance_url = add_query_arg(
				[
					'page'       => 'gg-booking-attendance',
					'session_id' => $session_id,
				],
				admin_url( 'admin.php' )
			);

			printf(
				'<a href="%1$s" title="%2$s">%3$s</a>',
				esc_url( $attendance_url ),
				esc_attr__( 'View attendance for this session', 'gather-grove-booking' ),
				esc_html( $text )
			);
		} else {
			echo esc_html( $text );
		}

		if ( ! empty( $item->is_overridden ) && (int) $item->is_overridden === 1 ) {
			echo ' ';
			Ui::badge( __( 'Customized', 'gather-grove-booking' ), 'overridden' );
		}
	}

	/**
	 * The instructor of record — or the substitute with a Sub badge and the
	 * original instructor under it.
	 *
	 * @param object $item Session row.
	 */
	private function instructor_cell( object $item ): void {
		$is_sub   = ! empty( $item->is_substitute ) && (int) $item->is_substitute === 1;
		$sub_name = (string) ( $item->sub_instructor_name ?? '' );

		if ( ! $is_sub || '' === $sub_name ) {
			echo esc_html( (string) ( $item->instructor_name ?? '—' ) );

			return;
		}

		echo '<span class="gg-booking-table__stack"><span>' . esc_html( $sub_name ) . ' ';
		Ui::badge( __( 'Sub', 'gather-grove-booking' ), 'sub' );
		echo '</span>';
		Ui::muted( sprintf(
			/* translators: %s: original instructor name */
			__( 'Originally: %s', 'gather-grove-booking' ),
			(string) ( $item->instructor_name ?? '—' )
		) );
		echo '</span>';
	}

	/**
	 * The seats-taken bar. The fill width is the one inline style left on
	 * this screen: it is the datum itself, not presentation.
	 */
	private function capacity_cell( int $taken, int $capacity ): void {
		if ( $capacity <= 0 ) {
			esc_html_e( 'Unlimited', 'gather-grove-booking' );

			return;
		}

		$pct        = min( 100, (int) round( $taken / $capacity * 100 ) );
		$fill_class = 'gg-booking-capacity-bar__fill';
		if ( $pct >= 90 ) {
			$fill_class .= ' gg-booking-capacity-bar__fill--high';
		} elseif ( $pct >= 70 ) {
			$fill_class .= ' gg-booking-capacity-bar__fill--medium';
		}

		printf(
			'<div class="gg-booking-capacity-bar"><div class="gg-booking-capacity-bar__track"><div class="%s" style="width:%d%%"></div></div><span class="gg-booking-capacity-bar__label">%s</span></div>',
			esc_attr( $fill_class ),
			(int) $pct,
			esc_html( $taken . ' / ' . $capacity )
		);
	}

	/**
	 * Local date + time for a UTC datetime, or '—'. Plain text; the caller escapes.
	 */
	private function datetime_text( string $utc_datetime ): string {
		if ( '' === $utc_datetime ) {
			return '—';
		}
		try {
			$local = DateTimeHelper::to_local( DateTimeHelper::from_db( $utc_datetime ), $this->timezone );
			return DateTimeHelper::wp_format( $local, $this->date_format . ' ' . $this->time_format );
		} catch ( \Exception $e ) {
			return $utc_datetime;
		}
	}

	/**
	 * "45 min", "1h", "1h 30m", or '—'. Plain text; the caller escapes.
	 */
	private function duration_text( string $start_utc, string $end_utc ): string {
		if ( '' === $start_utc || '' === $end_utc ) {
			return '—';
		}
		try {
			$start   = DateTimeHelper::from_db( $start_utc );
			$end     = DateTimeHelper::from_db( $end_utc );
			$minutes = (int) round( ( $end->getTimestamp() - $start->getTimestamp() ) / 60 );
			if ( $minutes < 60 ) {
				return sprintf(
					/* translators: %d: number of minutes */
					__( '%d min', 'gather-grove-booking' ),
					$minutes
				);
			}
			$hours = (int) floor( $minutes / 60 );
			$rem   = $minutes % 60;
			if ( 0 === $rem ) {
				return sprintf(
					/* translators: %d: number of hours */
					__( '%dh', 'gather-grove-booking' ),
					$hours
				);
			}
			return sprintf(
				/* translators: 1: hours, 2: minutes */
				__( '%1$dh %2$dm', 'gather-grove-booking' ),
				$hours,
				$rem
			);
		} catch ( \Exception $e ) {
			return '—';
		}
	}

	/**
	 * The per-row Actions <select>. Returned as escaped markup for
	 * Ui::row_actions(); every data-* attribute is what gather-grove-admin.js
	 * reads (onSessionActionSelect / ggOpenEditSessionModal).
	 *
	 * @param object $item Session row.
	 */
	private function render_actions_cell( object $item ): string {
		$session_id    = absint( $item->id );
		$class_id      = absint( $item->class_id ?? 0 );
		$status        = $item->status ?? '';
		$seats_taken   = absint( $item->seats_taken ?? 0 );
		$class_name    = (string) ( $item->class_name ?? '' );
		$start_dt      = (string) ( $item->start_datetime ?? '' );
		$end_dt        = (string) ( $item->end_datetime ?? '' );
		// The person TEACHING, not the instructor of record: the Edit Session
		// form submits this value back, and prefilling it with the instructor
		// of record made every save of a covered session remove its
		// substitute (audit 2026-11 round two, R2-H1).
		$instructor_id = \GatherGrove\Booking\Services\SessionInstructors::effective_id(
			absint( $item->instructor_id ?? 0 ),
			absint( $item->is_substitute ?? 0 ),
			absint( $item->sub_instructor_id ?? 0 )
		);
		$location_id   = absint( $item->location_id ?? 0 );
		$room_id       = absint( $item->room_id ?? 0 );
		$capacity      = absint( $item->capacity ?? 0 );
		$session_note  = (string) ( $item->session_note ?? '' );
		$is_overridden = absint( $item->is_overridden ?? 0 );

		$attendance_url = add_query_arg(
			[
				'page'       => 'gg-booking-attendance',
				'session_id' => $session_id,
			],
			admin_url( 'admin.php' )
		);

		$can_message = current_user_can( 'gg_manage_bookings' ) || current_user_can( 'gg_instructor' );

		$out  = '<select class="gg-booking-session-action-select" '
			. 'data-session-id="' . esc_attr( (string) $session_id ) . '" '
			. 'data-class-id="' . esc_attr( (string) $class_id ) . '" '
			. 'data-class-name="' . esc_attr( $class_name ) . '" '
			. 'data-confirmed="' . esc_attr( (string) $seats_taken ) . '" '
			. 'data-nonce="' . esc_attr( wp_create_nonce( 'gather_grove_admin_session_action' ) ) . '" '
			. 'data-message-nonce="' . esc_attr( wp_create_nonce( 'gather_grove_message_participants' ) ) . '" '
			. 'data-attendance-url="' . esc_attr( $attendance_url ) . '" '
			. 'data-start-datetime="' . esc_attr( $start_dt ) . '" '
			. 'data-end-datetime="' . esc_attr( $end_dt ) . '" '
			. 'data-instructor-id="' . esc_attr( (string) $instructor_id ) . '" '
			. 'data-location-id="' . esc_attr( (string) $location_id ) . '" '
			. 'data-room-id="' . esc_attr( (string) $room_id ) . '" '
			. 'data-capacity="' . esc_attr( (string) $capacity ) . '" '
			. 'data-session-note="' . esc_attr( $session_note ) . '" '
			. 'data-is-overridden="' . esc_attr( (string) $is_overridden ) . '" '
			. 'data-course-lesson-id="' . esc_attr( (string) absint( $item->course_lesson_id ?? 0 ) ) . '" '
			. 'data-cohort-id="' . esc_attr( (string) absint( $item->cohort_id ?? 0 ) ) . '" '
			. 'data-cohort-position="' . esc_attr( null === ( $item->cohort_position ?? null ) ? '' : (string) absint( $item->cohort_position ) ) . '" '
			. 'data-recording-url="' . esc_attr( (string) ( $item->recording_url ?? '' ) ) . '" '
			. 'data-virtual-url="' . esc_attr( (string) ( $item->virtual_url ?? '' ) ) . '" '
			. 'data-session-link="' . esc_attr( OnlineLinkResolver::SOURCE_MANUAL === OnlineLinkResolver::effective_source( $item ) ? (string) ( $item->virtual_url ?? '' ) : '' ) . '" '
			. 'data-start-meeting-url="' . esc_attr( ZoomHostStartLink::has_meeting( $item ) ? ZoomHostStartLink::url( $session_id ) : '' ) . '" '
			. 'aria-label="' . esc_attr__( 'Session actions', 'gather-grove-booking' ) . '">';
		$out .= '<option value="">' . esc_html__( 'Choose action…', 'gather-grove-booking' ) . '</option>';
		$out .= '<option value="view_bookings">' . esc_html__( 'View Bookings', 'gather-grove-booking' ) . '</option>';

		// Virtual sessions: the host's start link (plugin-created Zoom meeting)
		// or the plain join link (any other virtual URL). Both open in a new
		// tab via the JS dispatcher; the start link resolves Zoom's short-lived
		// start_url at click time — see ZoomHostStartLink.
		if ( 'scheduled' === $status && ZoomHostStartLink::has_meeting( $item ) ) {
			$out .= '<option value="start_meeting">' . esc_html__( 'Start Zoom Meeting (host)', 'gather-grove-booking' ) . '</option>';
		}
		if ( 'scheduled' === $status && '' !== (string) ( $item->virtual_url ?? '' ) ) {
			$out .= '<option value="open_join_link">' . esc_html__( 'Open Join Link', 'gather-grove-booking' ) . '</option>';
		}

		if ( 'scheduled' === $status && current_user_can( 'gg_manage_bookings' ) ) {
			$out .= '<option value="book_client">' . esc_html__( 'Book Client', 'gather-grove-booking' ) . '</option>';
		}

		if ( 'scheduled' === $status ) {
			$out .= '<option value="edit_session">' . esc_html__( 'Edit Session', 'gather-grove-booking' ) . '</option>';
			$out .= '<option value="mark_complete">' . esc_html__( 'Mark Complete', 'gather-grove-booking' ) . '</option>';
			$out .= '<option value="cancel_session">' . esc_html__( 'Cancel Session', 'gather-grove-booking' ) . '</option>';
		}

		// Offered on EVERY status, deliberately: a recording URL is set after the
		// session has happened, by which point the status is 'completed' and the
		// scheduled-only actions above are gone.
		if ( current_user_can( 'gg_manage_bookings' ) && SessionCourseLink::courses_available() ) {
			$out .= '<option value="course_link">' . esc_html__( 'Link to Course', 'gather-grove-booking' ) . '</option>';
		}

		if ( $can_message && 'scheduled' === $status && $seats_taken > 0 ) {
			$out .= '<option value="message_participants">'
				. esc_html__( 'Message Participants', 'gather-grove-booking' )
				. '</option>';
		}

		$out .= '</select>';

		return $out;
	}

	/**
	 * Small links under the Location cell for virtual sessions: the host's
	 * "Start meeting" link when the session carries a plugin-created Zoom
	 * meeting, and the attendee join link whenever a virtual URL exists.
	 * Nothing for in-person rows and anything not scheduled.
	 *
	 * @param object $item Session row.
	 */
	private function render_virtual_links( object $item ): void {
		$session_id  = absint( $item->id ?? 0 );
		$virtual_url = (string) ( $item->virtual_url ?? '' );

		if ( $session_id <= 0 || 'scheduled' !== (string) ( $item->status ?? '' ) || '' === $virtual_url ) {
			return;
		}

		echo '<br><small class="gg-booking-sessions-virtual">';

		if ( ZoomHostStartLink::has_meeting( $item ) ) {
			printf(
				'<a class="gg-booking-sessions-virtual__start" href="%1$s" target="_blank" rel="noopener" title="%2$s">%3$s</a> · ',
				esc_url( ZoomHostStartLink::url( $session_id ) ),
				esc_attr__( 'Open the Zoom meeting as host', 'gather-grove-booking' ),
				esc_html__( 'Start meeting', 'gather-grove-booking' )
			);
		}

		printf(
			'<a class="gg-booking-sessions-virtual__join" href="%1$s" target="_blank" rel="noopener" title="%2$s">%3$s</a>',
			esc_url( $virtual_url ),
			esc_attr__( 'The link attendees receive', 'gather-grove-booking' ),
			esc_html__( 'Join link', 'gather-grove-booking' )
		);

		echo '</small>';
	}

	/**
	 * Resolves the list filters into flat, bindable values.
	 *
	 * Each string is '' (each int 0) when its filter is off, which disables
	 * the matching ( %s = '' OR … ) / ( %d = 0 OR … ) clause in the fixed
	 * statements in query_items(). The archived toggle is the exception:
	 * 1 SHOWS archived rows, 0 hides them.
	 *
	 * @return array{0: string, 1: string, 2: int, 3: string, 4: int, 5: int, 6: string, 7: int, 8: string, 9: string, 10: string}
	 *   [ range_from, range_to (exclusive), subs_only, status, show_archived, class_id, block_id, location_id, day_start, day_end (inclusive), search LIKE ].
	 */
	private function filter_values(): array {
		global $wpdb;

		$tz  = new \DateTimeZone( $this->timezone );
		$now = DateTimeHelper::format_for_db( DateTimeHelper::now_utc() );

		// Date filter.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$date_filter = sanitize_text_field( wp_unslash( $_GET['date_filter'] ?? 'upcoming' ) );
		if ( ! in_array( $date_filter, self::ALLOWED_DATE_FILTERS, true ) ) {
			$date_filter = 'upcoming';
		}

		// Specific date picker — overrides the date_filter range when set.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$date_specific = sanitize_text_field( wp_unslash( $_GET['date_specific'] ?? '' ) );
		if ( $date_specific !== '' ) {
			$parsed = \DateTime::createFromFormat( 'Y-m-d', $date_specific );
			if ( ! $parsed || $parsed->format( 'Y-m-d' ) !== $date_specific ) {
				$date_specific = '';
			}
		}

		// Keyword search.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$search = sanitize_text_field( wp_unslash( $_GET['gg_search'] ?? '' ) );

		$effective_date_filter = ( '' !== $date_specific ) ? 'all' : $date_filter;

		// Date range → a [ from, to ) pair on s.start_datetime.
		$from = '';
		$to   = '';
		switch ( $effective_date_filter ) {
			case 'today':
				$from = DateTimeHelper::format_for_db( DateTimeHelper::to_utc( new \DateTimeImmutable( 'today', $tz ) ) );
				$to   = DateTimeHelper::format_for_db( DateTimeHelper::to_utc( new \DateTimeImmutable( 'tomorrow', $tz ) ) );
				break;
			case 'this_week':
				$from = DateTimeHelper::format_for_db( DateTimeHelper::to_utc( new \DateTimeImmutable( 'monday this week', $tz ) ) );
				$to   = DateTimeHelper::format_for_db( DateTimeHelper::to_utc( new \DateTimeImmutable( 'monday next week', $tz ) ) );
				break;
			case 'past':
				$to = $now;
				break;
			case 'all':
				// No date constraint.
				break;
			case 'upcoming':
			default:
				$from = $now;
				break;
		}

		// Substituted-only filter.
		//
		// This is the reconciliation view: HVIA-style studios do not pay through
		// the software, so the system records who TAUGHT but not who gets PAID.
		// Ticking this with a date range gives whoever does payroll the one list
		// they actually need — scheduled teacher, actual teacher, class, date —
		// out of columns already being written on every substitution.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$subs_only = '1' === sanitize_text_field( wp_unslash( $_GET['subs_only'] ?? '' ) ) ? 1 : 0;

		// Status filter.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$status = sanitize_text_field( wp_unslash( $_GET['status_filter'] ?? '' ) );
		if ( ! in_array( $status, self::ALLOWED_STATUSES, true ) ) {
			$status = '';
		}

		// Hide archived sessions unless explicitly toggled on. Archived is a
		// session-level housekeeping state used when a class is removed; we
		// keep the rows in the DB so admins can audit history but they
		// shouldn't clutter the default list view.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$show_archived = sanitize_text_field( wp_unslash( $_GET['show_archived'] ?? '' ) ) === '1' ? 1 : 0;

		// Class filter.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$class_id = absint( $_GET['class_filter'] ?? 0 );
		$block_id = '';
		if ( $class_id > 0 ) {
			// Block filter — only honoured when a class is selected, since
			// schedule_block_id values are scoped per-class.
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$block_id = sanitize_text_field( wp_unslash( $_GET['block_filter'] ?? '' ) );
			if ( ! preg_match( '/^[a-zA-Z0-9_-]{1,36}$/', $block_id ) ) {
				$block_id = '';
			}
		}

		// Location filter.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$loc_id = absint( $_GET['loc_filter'] ?? 0 );

		// Specific date — narrows to a single calendar day in site timezone.
		$day_start = '';
		$day_end   = '';
		if ( '' !== $date_specific ) {
			try {
				$day_start = DateTimeHelper::format_for_db(
					DateTimeHelper::to_utc(
						new \DateTimeImmutable( $date_specific . ' 00:00:00', $tz )
					)
				);
				$day_end   = DateTimeHelper::format_for_db(
					DateTimeHelper::to_utc(
						new \DateTimeImmutable( $date_specific . ' 23:59:59', $tz )
					)
				);
			} catch ( \Throwable $e ) {
				$day_start = '';
				$day_end   = '';
				Logger::error(
					'Sessions filter: invalid date_specific value.',
					[
						'date_specific' => $date_specific,
						'error'         => $e->getMessage(),
					]
				);
			}
		}

		// Keyword search — class name or instructor name (original or substitute).
		$like = '' !== $search ? '%' . $wpdb->esc_like( $search ) . '%' : '';

		return [
			DateTimeHelper::db_lower_bound( $from ),
			DateTimeHelper::db_upper_bound( $to ),
			$subs_only,
			$status,
			$show_archived,
			$class_id,
			$block_id,
			$loc_id,
			DateTimeHelper::db_lower_bound( $day_start ),
			DateTimeHelper::db_upper_bound( $day_end ),
			$like,
		];
	}

	/**
	 * Renders the confirmation modal for the Clear Archived Sessions action.
	 *
	 * Only output when the parent render() determined that the button should
	 * be visible — keeps the DOM clean for studios with no purgeable rows.
	 *
	 * @param int $purgeable_count Number of archived sessions with no bookings.
	 */
	private function render_clear_archived_modal( int $purgeable_count ): void {
		?>
		<div id="gg-booking-clear-archived-modal" class="gg-booking-admin-modal" style="display:none;">
			<div class="gg-booking-admin-modal__overlay">
				<div class="gg-booking-admin-modal__box" role="dialog" aria-modal="true" aria-labelledby="gg-booking-clear-archived-title">
					<div class="gg-booking-admin-modal__header">
						<h2 id="gg-booking-clear-archived-title"><?php esc_html_e( 'Clear Archived Sessions', 'gather-grove-booking' ); ?></h2>
						<button type="button" class="gg-booking-admin-modal__close" id="gg-booking-clear-archived-x" aria-label="<?php esc_attr_e( 'Close', 'gather-grove-booking' ); ?>">&times;</button>
					</div>
					<div class="gg-booking-admin-modal__body">
						<p>
							<?php
							printf(
								/* translators: %s: number of archived sessions, wrapped in <strong> */
								esc_html__( 'This will permanently delete %s that have no booking history.', 'gather-grove-booking' ),
								'<strong>' . sprintf(
									/* translators: %d: number of archived sessions */
									esc_html( _n( '%d archived session', '%d archived sessions', $purgeable_count, 'gather-grove-booking' ) ),
									(int) $purgeable_count
								) . '</strong>'
							);
							?>
						</p>

						<p><strong><?php esc_html_e( 'This cannot be undone.', 'gather-grove-booking' ); ?></strong></p>

						<p class="gg-booking-modal-hint">
							<?php esc_html_e( 'Sessions with booking history are preserved automatically and will not be affected.', 'gather-grove-booking' ); ?>
						</p>
					</div>
					<div class="gg-booking-admin-modal__footer">
						<button type="button" id="gg-booking-clear-archived-dismiss" class="button">
							<?php esc_html_e( 'Cancel', 'gather-grove-booking' ); ?>
						</button>
						<button type="button" id="gg-booking-clear-archived-confirm" class="button button-primary gg-booking-button--danger">
							<?php esc_html_e( 'Yes, Delete Archived Sessions', 'gather-grove-booking' ); ?>
						</button>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Renders the confirmation modal for the Clear Cancelled Sessions action.
	 *
	 * Only output when the parent render() determined that the button should
	 * be visible. Mirrors the archived modal: only cancelled sessions with no
	 * booking history at all are eligible, so cancellations people were
	 * actually booked into remain on record.
	 *
	 * @param int $purgeable_count Number of cancelled sessions with no bookings.
	 */
	private function render_clear_cancelled_modal( int $purgeable_count ): void {
		?>
		<div id="gg-booking-clear-cancelled-modal" class="gg-booking-admin-modal" style="display:none;">
			<div class="gg-booking-admin-modal__overlay">
				<div class="gg-booking-admin-modal__box" role="dialog" aria-modal="true" aria-labelledby="gg-booking-clear-cancelled-title">
					<div class="gg-booking-admin-modal__header">
						<h2 id="gg-booking-clear-cancelled-title"><?php esc_html_e( 'Clear Cancelled Sessions', 'gather-grove-booking' ); ?></h2>
						<button type="button" class="gg-booking-admin-modal__close" id="gg-booking-clear-cancelled-x" aria-label="<?php esc_attr_e( 'Close', 'gather-grove-booking' ); ?>">&times;</button>
					</div>
					<div class="gg-booking-admin-modal__body">
						<p>
							<?php
							printf(
								/* translators: %s: number of cancelled sessions, wrapped in <strong> */
								esc_html__( 'This will permanently delete %s that have no booking history.', 'gather-grove-booking' ),
								'<strong>' . sprintf(
									/* translators: %d: number of cancelled sessions */
									esc_html( _n( '%d cancelled session', '%d cancelled sessions', $purgeable_count, 'gather-grove-booking' ) ),
									(int) $purgeable_count
								) . '</strong>'
							);
							?>
						</p>

						<p><strong><?php esc_html_e( 'This cannot be undone.', 'gather-grove-booking' ); ?></strong></p>

						<p class="gg-booking-modal-hint">
							<?php esc_html_e( 'Cancelled sessions that had bookings are preserved automatically — those cancellations are part of your studio history.', 'gather-grove-booking' ); ?>
						</p>
					</div>
					<div class="gg-booking-admin-modal__footer">
						<button type="button" id="gg-booking-clear-cancelled-dismiss" class="button">
							<?php esc_html_e( 'Cancel', 'gather-grove-booking' ); ?>
						</button>
						<button type="button" id="gg-booking-clear-cancelled-confirm" class="button button-primary gg-booking-button--danger">
							<?php esc_html_e( 'Yes, Delete Cancelled Sessions', 'gather-grove-booking' ); ?>
						</button>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Renders the cancel-series modal once per page load.
	 *
	 * The modal is hidden by default; admin JS opens it when a Cancel Session
	 * button is clicked and reads its data attributes for the session id, class
	 * id, and nonce. Output is escaped throughout — labels go through esc_html_e
	 * and the textarea placeholder uses esc_attr_e.
	 */
	private function render_cancel_modal(): void {
		?>
		<div id="gg-booking-cancel-session-modal" class="gg-booking-admin-modal" style="display:none;">
			<div class="gg-booking-admin-modal__overlay">
				<div class="gg-booking-admin-modal__box" role="dialog" aria-modal="true" aria-labelledby="gg-booking-cancel-modal-title">
					<div class="gg-booking-admin-modal__header">
						<h2 id="gg-booking-cancel-modal-title"><?php esc_html_e( 'Cancel Session', 'gather-grove-booking' ); ?></h2>
						<button type="button" class="gg-booking-admin-modal__close" id="gg-booking-cancel-session-x" aria-label="<?php esc_attr_e( 'Close', 'gather-grove-booking' ); ?>">&times;</button>
					</div>
					<div class="gg-booking-admin-modal__body">
						<p><?php esc_html_e( 'How would you like to cancel this session?', 'gather-grove-booking' ); ?></p>

						<div class="gg-booking-modal__options">
							<label class="gg-booking-modal__option">
								<strong>
									<input type="radio" name="gg_cancel_scope" value="single" checked>
									<?php esc_html_e( 'This session only', 'gather-grove-booking' ); ?>
								</strong>
								<span><?php esc_html_e( 'Cancel just this occurrence. Future sessions continue as scheduled.', 'gather-grove-booking' ); ?></span>
							</label>

							<label class="gg-booking-modal__option">
								<strong>
									<input type="radio" name="gg_cancel_scope" value="following">
									<?php esc_html_e( 'This and all following sessions', 'gather-grove-booking' ); ?>
								</strong>
								<span><?php esc_html_e( 'Cancel this session and every session after it in this series. The class will be paused.', 'gather-grove-booking' ); ?></span>
							</label>

							<label class="gg-booking-modal__option">
								<strong>
									<input type="radio" name="gg_cancel_scope" value="all">
									<?php esc_html_e( 'All sessions in this series', 'gather-grove-booking' ); ?>
								</strong>
								<span><?php esc_html_e( 'Cancel every scheduled session for this class — past and future. The class will be archived.', 'gather-grove-booking' ); ?></span>
							</label>
						</div>

						<div class="gg-booking-modal__reason">
							<label for="gg-booking-cancel-reason">
								<?php esc_html_e( 'Reason (sent to clients in notification)', 'gather-grove-booking' ); ?>
							</label>
							<textarea
								id="gg-booking-cancel-reason"
								rows="3"
								placeholder="<?php esc_attr_e( 'e.g. Instructor unavailable', 'gather-grove-booking' ); ?>"
							></textarea>
						</div>
					</div>
					<div class="gg-booking-admin-modal__footer">
						<button type="button" id="gg-booking-cancel-session-dismiss" class="button">
							<?php esc_html_e( 'Go Back', 'gather-grove-booking' ); ?>
						</button>
						<button type="button" id="gg-booking-cancel-session-confirm" class="button button-primary gg-booking-button--danger">
							<?php esc_html_e( 'Cancel Session(s)', 'gather-grove-booking' ); ?>
						</button>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Renders the Edit Session modal.
	 *
	 * Populated client-side from data attributes on the row action select.
	 * Edits only the selected occurrence and flips is_overridden = 1 so the
	 * session generator never overwrites the manual changes.
	 */
	private function render_edit_session_modal(): void {
		$instructors = get_posts(
			[
				'post_type'   => 'ggrove_instructor',
				'post_status' => 'publish',
				'numberposts' => -1,
				'orderby'     => 'title',
				'order'       => 'ASC',
			]
		);

		$locations = get_posts(
			[
				'post_type'   => 'ggrove_location',
				'post_status' => 'publish',
				'numberposts' => -1,
				'orderby'     => 'title',
				'order'       => 'ASC',
			]
		);

		// Phase 3 Stage 2: rooms list with parent-location id so the modal's
		// Room dropdown can cascade-filter when the studio changes Location.
		$rooms_raw = get_posts(
			[
				'post_type'   => 'ggrove_room',
				'post_status' => 'publish',
				'numberposts' => -1,
				'orderby'     => 'title',
				'order'       => 'ASC',
			]
		);
		$rooms = [];
		foreach ( $rooms_raw as $room_post ) {
			$rooms[] = (object) [
				'ID'          => (int) $room_post->ID,
				'post_title'  => (string) $room_post->post_title,
				'location_id' => (int) get_post_meta( $room_post->ID, 'gg_room_location_id', true ),
			];
		}

		?>
		<div id="gg-booking-edit-session-modal" class="gg-booking-admin-modal" style="display:none;">
			<div class="gg-booking-admin-modal__overlay">
				<div class="gg-booking-admin-modal__box gg-booking-admin-modal__box--wide" role="dialog" aria-modal="true">
					<div class="gg-booking-admin-modal__header">
						<h2><?php esc_html_e( 'Edit Session', 'gather-grove-booking' ); ?></h2>
						<button type="button" class="gg-booking-admin-modal__close" id="gg-booking-edit-session-x" aria-label="<?php esc_attr_e( 'Close', 'gather-grove-booking' ); ?>">&times;</button>
					</div>
					<div class="gg-booking-admin-modal__body">

				<p class="gg-booking-modal__notice">
					<?php esc_html_e( 'Editing this session only — the class series will not be affected.', 'gather-grove-booking' ); ?>
				</p>

				<div class="gg-booking-modal__fields">

					<div class="gg-booking-modal__field">
						<label for="gg-booking-edit-session-date">
							<?php esc_html_e( 'Date', 'gather-grove-booking' ); ?>
						</label>
						<input type="date" id="gg-booking-edit-session-date" class="regular-text" />
					</div>

					<div class="gg-booking-modal__field-row">
						<div class="gg-booking-modal__field">
							<label for="gg-booking-edit-session-time">
								<?php esc_html_e( 'Start Time', 'gather-grove-booking' ); ?>
							</label>
							<input type="time" id="gg-booking-edit-session-time" class="regular-text" />
						</div>
						<div class="gg-booking-modal__field">
							<label for="gg-booking-edit-session-duration">
								<?php esc_html_e( 'Duration (minutes)', 'gather-grove-booking' ); ?>
							</label>
							<input type="number" id="gg-booking-edit-session-duration" class="small-text" min="15" step="15" />
						</div>
					</div>

					<div class="gg-booking-modal__field">
						<label for="gg-booking-edit-session-instructor">
							<?php esc_html_e( 'Instructor', 'gather-grove-booking' ); ?>
						</label>
						<select id="gg-booking-edit-session-instructor">
							<?php foreach ( $instructors as $inst ) : ?>
								<option value="<?php echo esc_attr( (string) $inst->ID ); ?>">
									<?php echo esc_html( $inst->post_title ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</div>

					<div class="gg-booking-modal__field">
						<label for="gg-booking-edit-session-location">
							<?php esc_html_e( 'Location', 'gather-grove-booking' ); ?>
						</label>
						<select id="gg-booking-edit-session-location"
							class="gg-booking-room-cascade-trigger"
							data-room-target="gg-booking-edit-session-room-name">
							<?php foreach ( $locations as $loc ) : ?>
								<option value="<?php echo esc_attr( (string) $loc->ID ); ?>">
									<?php echo esc_html( $loc->post_title ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</div>

					<div class="gg-booking-modal__field">
						<label for="gg-booking-edit-session-room">
							<?php esc_html_e( 'Room', 'gather-grove-booking' ); ?>
						</label>
						<select id="gg-booking-edit-session-room"
							name="gg-booking-edit-session-room-name"
							class="gg-booking-room-cascade-target">
							<option value="0" data-location-id="0">
								<?php esc_html_e( '— No room assigned —', 'gather-grove-booking' ); ?>
							</option>
							<?php foreach ( $rooms as $room ) : ?>
								<option
									value="<?php echo esc_attr( (string) $room->ID ); ?>"
									data-location-id="<?php echo esc_attr( (string) $room->location_id ); ?>"
								>
									<?php echo esc_html( $room->post_title ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</div>

					<div class="gg-booking-modal__field">
						<label for="gg-booking-edit-session-capacity">
							<?php esc_html_e( 'Capacity', 'gather-grove-booking' ); ?>
						</label>
						<input type="number" id="gg-booking-edit-session-capacity" class="small-text" min="1" />
					</div>

					<div class="gg-booking-modal__field">
						<label for="gg-booking-edit-session-note">
							<?php esc_html_e( 'Session Note', 'gather-grove-booking' ); ?>
							<span class="gg-booking-modal__hint">
								<?php esc_html_e( '(shown to booked clients and on schedule)', 'gather-grove-booking' ); ?>
							</span>
						</label>
						<textarea id="gg-booking-edit-session-note" rows="2" class="large-text"></textarea>
					</div>

					<div class="gg-booking-modal__field">
						<label for="gg-booking-edit-session-link">
							<?php esc_html_e( 'Online link for this session', 'gather-grove-booking' ); ?>
							<span class="gg-booking-modal__hint">
								<?php esc_html_e( '(optional)', 'gather-grove-booking' ); ?>
							</span>
						</label>
						<input type="url" id="gg-booking-edit-session-link" class="large-text" placeholder="https://" />
						<p class="description">
							<?php
							printf(
								/* translators: %s: the studio's word for an instructor, lowercase (e.g. "facilitator"). */
								esc_html__( 'Only for this one session — it replaces the class link, the %s’s regular room and any automatic Zoom meeting. Leave blank to use those.', 'gather-grove-booking' ),
								esc_html( mb_strtolower( LabelHelper::instructor_singular() ) )
							);
							?>
						</p>
					</div>

				</div>

				<div class="gg-booking-modal__message" id="gg-booking-edit-session-message" style="display:none;"></div>

				</div><!-- /.gg-booking-admin-modal__body -->

				<div class="gg-booking-admin-modal__footer">
					<button type="button" class="button" id="gg-booking-edit-session-cancel">
						<?php esc_html_e( 'Cancel', 'gather-grove-booking' ); ?>
					</button>
					<button type="button" class="button button-primary" id="gg-booking-edit-session-confirm">
						<?php esc_html_e( 'Save Changes', 'gather-grove-booking' ); ?>
					</button>
				</div>

				</div><!-- /.gg-booking-admin-modal__box -->
			</div>
		</div>
		<?php
	}

	// ── AJAX handlers ────────────────────────────────────────────────────────

	/**
	 * AJAX: cancel a session and notify confirmed clients.
	 */
	public function ajax_cancel_session(): void {
		if ( ! wp_verify_nonce(
			sanitize_text_field( wp_unslash( $_POST['nonce'] ?? '' ) ),
			'gather_grove_admin_session_action'
		) ) {
			wp_send_json_error( [ 'message' => __( 'Security check failed.', 'gather-grove-booking' ) ], 403 );
		}

		if ( ! current_user_can( 'gg_manage_sessions' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ], 403 );
		}

		$session_id = absint( $_POST['session_id'] ?? 0 );
		if ( $session_id <= 0 ) {
			wp_send_json_error( [ 'message' => __( 'Invalid session ID.', 'gather-grove-booking' ) ], 400 );
		}

		$reason = sanitize_textarea_field( wp_unslash( $_POST['reason'] ?? '' ) );

		// The canonical cancel (rule 172): retire + refund every booking,
		// close the waitlist and any open sub request, THEN mail clients,
		// the teaching team and the waitlist.
		$result = ( new SessionService() )->cancel_session( $session_id, $reason, [ 'source' => 'admin' ] );

		if ( ! $result['cancelled'] ) {
			if ( 'not_found' === $result['error'] ) {
				wp_send_json_error( [ 'message' => __( 'Session not found.', 'gather-grove-booking' ) ], 404 );
			}
			if ( 'already_cancelled' === $result['error'] ) {
				wp_send_json_error( [ 'message' => __( 'Session is already cancelled.', 'gather-grove-booking' ) ], 409 );
			}
			wp_send_json_error( [ 'message' => __( 'Database update failed.', 'gather-grove-booking' ) ], 500 );
		}

		wp_send_json_success( [
			'message' => sprintf(
				/* translators: %d: number of bookings cancelled and refunded */
				_n(
					'Session cancelled. %d booking was cancelled and its payment returned; clients, instructors and the waitlist have been notified.',
					'Session cancelled. %d bookings were cancelled and their payments returned; clients, instructors and the waitlist have been notified.',
					count( $result['bookings'] ),
					'gather-grove-booking'
				),
				count( $result['bookings'] )
			) . self::manual_refund_note( SessionCancelNotifier::manual_refund_ids( $result['bookings'] ) ),
			'manual_refunds' => SessionCancelNotifier::manual_refund_ids( $result['bookings'] ),
		] );
	}

	/**
	 * AJAX: mark a session complete and mark every still-unmarked confirmed
	 * booking attended (marks already on the roster are kept).
	 */
	public function ajax_complete_session(): void {
		if ( ! wp_verify_nonce(
			sanitize_text_field( wp_unslash( $_POST['nonce'] ?? '' ) ),
			'gather_grove_admin_session_action'
		) ) {
			wp_send_json_error( [ 'message' => __( 'Security check failed.', 'gather-grove-booking' ) ], 403 );
		}

		if ( ! current_user_can( 'gg_manage_sessions' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ], 403 );
		}

		$session_id = absint( $_POST['session_id'] ?? 0 );
		if ( $session_id <= 0 ) {
			wp_send_json_error( [ 'message' => __( 'Invalid session ID.', 'gather-grove-booking' ) ], 400 );
		}

		global $wpdb;
		$sessions_t = DbTables::sessions();

		$session = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, status FROM %i WHERE id = %d",
				$sessions_t,
				$session_id
			)
		);

		if ( ! $session ) {
			wp_send_json_error( [ 'message' => __( 'Session not found.', 'gather-grove-booking' ) ], 404 );
		}

		if ( in_array( $session->status, [ 'completed', 'cancelled' ], true ) ) {
			wp_send_json_error( [
				'message' => sprintf(
					/* translators: %s: current session status */
					__( 'Session is already %s.', 'gather-grove-booking' ),
					$session->status
				),
			], 409 );
		}

		// Update session status.
		$wpdb->update(
			$sessions_t,
			[ 'status' => 'completed' ],
			[ 'id' => $session_id ],
			[ '%s' ],
			[ '%d' ]
		);

		// Rule 156 — fills only the rows nobody has marked, so a no-show taken
		// on the roster survives the session being closed (#253).
		$marked = \GatherGrove\Booking\Services\AttendanceService::mark_unmarked_attended( $session_id );

		wp_send_json_success( [
			'message' => sprintf(
				/* translators: %d: number of attendees marked */
				_n( 'Session complete. %d attendee marked.', 'Session complete. %d attendees marked.', $marked, 'gather-grove-booking' ),
				$marked
			),
		] );
	}

	/**
	 * AJAX: cancel a single session, all following sessions, or the entire series.
	 *
	 * Delegates to {@see SessionService::cancel_sessions()}, which runs every
	 * session through the canonical SessionService::cancel_session() (rule 172).
	 */
	public function ajax_cancel_session_series(): void {
		if ( ! wp_verify_nonce(
			sanitize_text_field( wp_unslash( $_POST['nonce'] ?? '' ) ),
			'gather_grove_admin_session_action'
		) ) {
			wp_send_json_error( [ 'message' => __( 'Security check failed.', 'gather-grove-booking' ) ], 403 );
		}

		if ( ! current_user_can( 'gg_manage_sessions' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ], 403 );
		}

		$session_id = absint( $_POST['session_id'] ?? 0 );
		$scope      = sanitize_text_field( wp_unslash( $_POST['scope'] ?? 'single' ) );
		$reason     = sanitize_textarea_field( wp_unslash( $_POST['reason'] ?? '' ) );

		if ( $session_id <= 0 ) {
			wp_send_json_error( [ 'message' => __( 'Invalid session ID.', 'gather-grove-booking' ) ], 400 );
		}

		$allowed_scopes = [ 'single', 'following', 'all' ];
		if ( ! in_array( $scope, $allowed_scopes, true ) ) {
			wp_send_json_error( [ 'message' => __( 'Invalid scope.', 'gather-grove-booking' ) ], 400 );
		}

		try {
			$service = new SessionService();
			$result  = $service->cancel_sessions(
				$session_id,
				$scope,
				$reason,
				get_current_user_id()
			);

			$message = sprintf(
				/* translators: 1: sessions cancelled, 2: bookings cancelled, 3: notifications sent */
				__( '%1$d session(s) cancelled. %2$d booking(s) cancelled. %3$d notification(s) sent.', 'gather-grove-booking' ),
				(int) $result['sessions_cancelled'],
				(int) $result['bookings_cancelled'],
				(int) $result['notifications_sent']
			);

			$manual = [];
			foreach ( (array) ( $result['results'] ?? [] ) as $one ) {
				$manual = array_merge( $manual, SessionCancelNotifier::manual_refund_ids( (array) ( $one['bookings'] ?? [] ) ) );
			}

			wp_send_json_success(
				[
					'message'        => $message . self::manual_refund_note( $manual ),
					'manual_refunds' => $manual,
					'result'         => $result,
				]
			);
		} catch ( \Exception $e ) {
			Logger::error(
				'Series cancellation failed',
				[
					'session_id' => $session_id,
					'scope'      => $scope,
					'error'      => $e->getMessage(),
				]
			);
			wp_send_json_error(
				[
					'message' => sprintf(
						/* translators: %s: error message */
						__( 'Cancellation failed: %s', 'gather-grove-booking' ),
						$e->getMessage()
					),
				],
				500
			);
		}
	}

	/**
	 * AJAX: permanently delete archived sessions that have NO bookings.
	 *
	 * Sessions with any booking rows (regardless of booking status) are
	 * financial history and must never be removed — the NOT EXISTS subquery
	 * enforces that invariant at the SQL layer so no application-level bug
	 * can accidentally purge bookable history.
	 */
	public function ajax_clear_archived_sessions(): void {
		$this->purge_bookingless_sessions( 'archived' );
	}

	/**
	 * AJAX: permanently delete cancelled sessions that have no bookings.
	 *
	 * Same shape as the archived purge: cancelled sessions that anyone was
	 * ever booked into are preserved as studio history.
	 */
	public function ajax_clear_cancelled_sessions(): void {
		$this->purge_bookingless_sessions( 'cancelled' );
	}

	/**
	 * Shared purge behind the two Clear buttons.
	 *
	 * Only deletes sessions of the given status with NO bookings — the
	 * NOT EXISTS subquery is mandatory; without it we would destroy
	 * financial history.
	 *
	 * @param string $status Session status to purge: 'archived' or 'cancelled'.
	 */
	private function purge_bookingless_sessions( string $status ): void {
		if ( ! wp_verify_nonce(
			sanitize_text_field( wp_unslash( $_POST['nonce'] ?? '' ) ),
			'gather_grove_admin_session_action'
		) ) {
			wp_send_json_error( [ 'message' => __( 'Security check failed.', 'gather-grove-booking' ) ], 403 );
		}

		if ( ! current_user_can( 'gg_manage_sessions' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ], 403 );
		}

		global $wpdb;
		$sessions_t = DbTables::sessions();
		$bookings_t = DbTables::bookings();

		// Table names are hard-coded constants; the status value is prepared.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$deleted = $wpdb->query(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"DELETE s FROM %i s
				 WHERE s.status = %s
				 AND NOT EXISTS (
				     SELECT 1 FROM %i b
				     WHERE b.session_id = s.id
				 )",
				$sessions_t,
				$status,
				$bookings_t
			)
		);

		if ( false === $deleted ) {
			Logger::error( 'Sessions purge failed', [
				'status'     => $status,
				'deleted_by' => get_current_user_id(),
				'db_error'   => $wpdb->last_error,
			] );
			wp_send_json_error(
				[ 'message' => __( 'Database delete failed.', 'gather-grove-booking' ) ],
				500
			);
		}

		$deleted = (int) $deleted;

		Logger::info( 'Sessions purged', [
			'status'     => $status,
			'count'      => $deleted,
			'deleted_by' => get_current_user_id(),
		] );

		$message = ( 'cancelled' === $status )
			? sprintf(
				/* translators: %d: number of sessions deleted */
				_n( '%d cancelled session deleted.', '%d cancelled sessions deleted.', $deleted, 'gather-grove-booking' ),
				$deleted
			)
			: sprintf(
				/* translators: %d: number of sessions deleted */
				_n( '%d archived session deleted.', '%d archived sessions deleted.', $deleted, 'gather-grove-booking' ),
				$deleted
			);

		wp_send_json_success(
			[
				'message' => $message,
				'deleted' => $deleted,
			]
		);
	}

	/**
	 * AJAX: send a message to all confirmed participants of a session.
	 *
	 * Permissions:
	 *   gg_manage_bookings → any session
	 *   ggrove_instructor      → own sessions only
	 */
	public function ajax_message_participants(): void {
		check_ajax_referer( 'gather_grove_message_participants', 'nonce' );

		$can_manage    = current_user_can( 'gg_manage_bookings' );
		$is_instructor = current_user_can( 'gg_instructor' );

		if ( ! $can_manage && ! $is_instructor ) {
			wp_send_json_error(
				[ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ],
				403
			);
		}

		$session_id = absint( $_POST['session_id'] ?? 0 );
		$subject    = sanitize_text_field( wp_unslash( $_POST['subject'] ?? '' ) );
		$message    = sanitize_textarea_field( wp_unslash( $_POST['message'] ?? '' ) );
		$send_copy  = ! empty( $_POST['send_copy'] );

		if ( ! $session_id ) {
			wp_send_json_error(
				[ 'message' => __( 'Invalid session ID.', 'gather-grove-booking' ) ],
				400
			);
		}

		if ( '' === $subject || '' === $message ) {
			wp_send_json_error(
				[ 'message' => __( 'Subject and message are required.', 'gather-grove-booking' ) ],
				400
			);
		}

		// Instructors can only message participants of sessions they teach
		// (lead of record, active substitute, or co-instructor — the same
		// authorization as portal check-in / walk-in). Resolved via the
		// gg_instructor_user_id link, NOT the CPT's post_author: instructor
		// posts are usually authored by the admin who created them.
		if ( ! $can_manage && $is_instructor ) {
			$instructor_post_id = \GatherGrove\Booking\REST\Controllers\InstructorController::resolve_instructor_post_id();
			if ( $instructor_post_id <= 0
				|| ! \GatherGrove\Booking\Services\SessionInstructors::teaches( $instructor_post_id, $session_id ) ) {
				wp_send_json_error(
					[ 'message' => __( 'You can only message participants of your own sessions.', 'gather-grove-booking' ) ],
					403
				);
			}
		}

		$result = \GatherGrove\Booking\Services\ParticipantMessenger::send( $session_id, $subject, $message, $send_copy );

		if ( is_wp_error( $result ) ) {
			$status = (int) ( $result->get_error_data()['status'] ?? 400 );
			wp_send_json_error( [ 'message' => $result->get_error_message() ], $status );
		}

		wp_send_json_success(
			[
				'message' => sprintf(
					/* translators: 1: number of recipients the message was sent to, 2: number of failed sends */
					__( 'Message sent to %1$d participant(s). %2$d failed.', 'gather-grove-booking' ),
					$result['sent'],
					$result['failed']
				),
				'sent'    => $result['sent'],
				'failed'  => $result['failed'],
			]
		);
	}

	/**
	 * AJAX: edit a single session occurrence.
	 *
	 * Flips is_overridden to 1 so the session generator preserves the manual
	 * changes. Per CLAUDE.md Rule 47, the timezone string from
	 * DateTimeHelper::get_site_timezone() is passed directly into DateTimeZone
	 * here only because we're using raw \DateTime, not DateTimeHelper::to_local().
	 */
	public function ajax_edit_session(): void {
		check_ajax_referer( 'gather_grove_admin_session_action', 'nonce' );

		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ], 403 );
		}

		$session_id = absint( $_POST['session_id'] ?? 0 );
		$date       = sanitize_text_field( wp_unslash( $_POST['date'] ?? '' ) );
		$time       = sanitize_text_field( wp_unslash( $_POST['time'] ?? '' ) );
		$duration   = absint( $_POST['duration'] ?? 0 );
		$instructor = absint( $_POST['instructor_id'] ?? 0 );
		$location   = absint( $_POST['location_id'] ?? 0 );
		// Phase 3 Stage 2: optional room. 0 = no room assigned; stored as
		// SQL NULL on gg_sessions.room_id (rule 122). Server-side validation
		// that the room actually belongs to the chosen location lands in
		// Stage 4 alongside the conflict-detection work.
		$room       = absint( $_POST['room_id'] ?? 0 );
		$capacity   = absint( $_POST['capacity'] ?? 0 );
		$note       = sanitize_textarea_field( wp_unslash( $_POST['session_note'] ?? '' ) );
		// Optional per-session online link (regular-room feature). Absent key =
		// an older admin script that doesn't send it: leave the link alone.
		$has_link   = isset( $_POST['session_link'] );
		$link_raw   = $has_link ? trim( sanitize_text_field( wp_unslash( (string) $_POST['session_link'] ) ) ) : '';
		$link       = OnlineLinkResolver::sanitize_url( esc_url_raw( $link_raw ) );

		if ( $has_link && '' !== $link_raw && '' === $link ) {
			wp_send_json_error( [ 'message' => __( 'The online link must be a full web address starting with https://', 'gather-grove-booking' ) ], 400 );
		}

		if ( ! $session_id || ! $date || ! $time ) {
			wp_send_json_error( [ 'message' => __( 'Missing required fields.', 'gather-grove-booking' ) ], 400 );
		}

		$tz_string = (string) get_post_meta( $location, 'gg_location_timezone', true );
		if ( '' === $tz_string ) {
			$tz_string = DateTimeHelper::get_site_timezone();
		}

		try {
			$tz        = new \DateTimeZone( $tz_string );
			$local_dt  = new \DateTime( $date . ' ' . $time, $tz );
			$utc_dt    = clone $local_dt;
			$utc_dt->setTimezone( new \DateTimeZone( 'UTC' ) );
			$start_utc = $utc_dt->format( 'Y-m-d H:i:s' );

			$end_dt = clone $utc_dt;
			$end_dt->modify( '+' . $duration . ' minutes' );
			$end_utc = $end_dt->format( 'Y-m-d H:i:s' );
		} catch ( \Throwable $e ) {
			wp_send_json_error(
				[
					'message' => sprintf(
						/* translators: %s: error message */
						__( 'Invalid date or timezone: %s', 'gather-grove-booking' ),
						$e->getMessage()
					),
				],
				400
			);
		}

		global $wpdb;

		// Fetch the session's current instructor_id, is_substitute, sub_instructor_id
		// and the parent class's original instructor so we can detect a substitute
		// assignment (new instructor differs from the class-level canonical instructor).
		$session_row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT s.instructor_id AS current_instructor_id,
				        s.class_id,
				        s.is_substitute,
				        s.sub_instructor_id,
				        s.start_datetime,
				        s.end_datetime,
				        s.location_id,
				        s.room_id
				 FROM %i s
				 WHERE s.id = %d",
				DbTables::sessions(),
				$session_id
			)
		);

		if ( ! $session_row ) {
			wp_send_json_error(
				[ 'message' => __( 'Session not found.', 'gather-grove-booking' ) ],
				404
			);
		}

		$original_instructor_id = (int) $session_row->current_instructor_id;
		$class_id               = (int) $session_row->class_id;
		$previously_substitute  = (int) $session_row->is_substitute;
		$previous_sub_id        = (int) $session_row->sub_instructor_id;

		// The class-level instructor is the canonical "owner" of this series.
		$class_instructor_id = (int) get_post_meta( $class_id, 'gg_class_instructor_id', true );

		// A substitute exists when the chosen instructor differs from the
		// class-level instructor. instructor_id stays pinned to the class
		// instructor so series reporting remains intact.
		//
		// An edit that leaves the instructor as it is leaves all three columns
		// as they are (SessionInstructors::columns_after_edit, R2-H1 / R2-M12).
		$instructor_columns     = \GatherGrove\Booking\Services\SessionInstructors::columns_after_edit(
			(int) $instructor,
			$class_instructor_id,
			$original_instructor_id,
			$previously_substitute,
			$previous_sub_id > 0 ? $previous_sub_id : null
		);
		$is_substitute          = $instructor_columns['is_substitute'];
		$sub_instructor_id      = $instructor_columns['sub_instructor_id'];
		$instructor_id_to_store = $instructor_columns['instructor_id'];

		// Conflict pre-checks: room (rule 122-123) + instructor (PR 5,
		// v0.7.97). Both run under the same gg_override_conflict=1
		// soft-warn pattern — the JS dialog lists every conflict found,
		// studio either fixes the time/room/instructor or ticks the
		// override checkbox and re-submits. Self-exclusion via
		// $session_id prevents the row from flagging itself when only
		// unrelated fields change.
		$override_conflict = ( '1' === sanitize_text_field( wp_unslash( $_POST['gg_override_conflict'] ?? '' ) ) );

		// $instructor is the EFFECTIVE instructor present at the
		// session (per rule 51) — class instructor or sub. That's what
		// the conflict check needs to test against.
		$effective_instructor = (int) $instructor;

		if ( ! $override_conflict ) {
			$payload          = [];
			$conflict_message = '';

			// Rule 122: NULL / unassigned rooms never participate.
			if ( $room > 0 ) {
				$room_conflicts = RoomConflictChecker::check_conflict(
					$room,
					$start_utc,
					$end_utc,
					$session_id
				);
				foreach ( $room_conflicts as $cf ) {
					$payload[] = [
						'id'         => (int) $cf->id,
						'class_name' => (string) ( $cf->class_name ?? '' ),
						'when'       => (string) ( $cf->start_datetime ?? '' ),
						'kind'       => 'room',
					];
				}
				if ( ! empty( $room_conflicts ) ) {
					$conflict_message = __( 'This time slot is already booked in the selected room.', 'gather-grove-booking' );
				}
			}

			if ( $effective_instructor > 0 ) {
				$instructor_conflicts = InstructorConflictChecker::check_conflict(
					$effective_instructor,
					$start_utc,
					$end_utc,
					$session_id
				);
				foreach ( $instructor_conflicts as $cf ) {
					$payload[] = [
						'id'         => (int) $cf->id,
						'class_name' => (string) ( $cf->class_name ?? '' ),
						'when'       => (string) ( $cf->start_datetime ?? '' ),
						'kind'       => 'sub_instructor' === ( $cf->role ?? '' ) ? 'sub_instructor' : 'instructor',
					];
				}
				if ( ! empty( $instructor_conflicts ) && '' === $conflict_message ) {
					$conflict_message = __( 'The selected instructor is already scheduled at this time.', 'gather-grove-booking' );
				} elseif ( ! empty( $instructor_conflicts ) ) {
					// Both room AND instructor conflicts present — generic
					// message lets the dialog list both.
					$conflict_message = __( 'The selected time conflicts with the instructor\'s schedule and/or the room.', 'gather-grove-booking' );
				}
			}

			if ( ! empty( $payload ) ) {
				wp_send_json_error(
					[
						'message'   => $conflict_message,
						'conflict'  => true,
						'conflicts' => $payload,
					],
					409
				);
			}
		}

		if ( $override_conflict ) {
			Logger::info(
				'Session edit: studio overrode a conflict (room and/or instructor).',
				[
					'session_id'    => $session_id,
					'room_id'       => $room,
					'instructor_id' => $effective_instructor,
					'user_id'       => get_current_user_id(),
				]
			);
		}

		// $wpdb->update with %d format + literal PHP null writes SQL NULL.
		$result = $wpdb->update(
			DbTables::sessions(),
			[
				'start_datetime'    => $start_utc,
				'end_datetime'      => $end_utc,
				'instructor_id'     => $instructor_id_to_store,
				'sub_instructor_id' => $sub_instructor_id,
				'is_substitute'     => $is_substitute,
				'location_id'       => $location,
				'room_id'           => $room > 0 ? $room : null,
				'capacity'          => $capacity,
				'notes'             => $note,
				'is_overridden'     => 1,
				'updated_at'        => current_time( 'mysql', true ),
			],
			[ 'id' => $session_id ],
			[ '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%d', '%s', '%d', '%s' ],
			[ '%d' ]
		);

		if ( false === $result ) {
			wp_send_json_error(
				[
					'message' => sprintf(
						/* translators: %s: database error */
						__( 'Database update failed: %s', 'gather-grove-booking' ),
						$wpdb->last_error
					),
				],
				500
			);
		}

		// Capacity / date edits move a promoted class's facts (rule 177).
		// session_edited below fires only for material date/place changes,
		// so a capacity edit is signalled here.
		\GatherGrove\Booking\Integrations\Promotable\Registrar::on_session_changed( $session_id );

		// Online link: the admin's own link pins this session; clearing it
		// hands the session back to the class / facilitator / location chain.
		// Otherwise a new instructor (their regular room) or location may
		// change which link applies. OnlineRoomService does both and removes
		// any plugin-created Zoom meeting the session no longer uses.
		$online_rooms = Plugin::instance()->get( OnlineRoomService::class );
		if ( $has_link ) {
			$online_rooms->set_manual_link( $session_id, $link );
		}
		if ( ! $has_link || '' === $link ) {
			$online_rooms->reconcile_session( $session_id );
		}

		// A raised capacity opens seats the waitlist has been waiting for
		// (#255). No-op when nothing opened or nobody is waiting.
		( new \GatherGrove\Booking\Services\WaitlistService() )->offer_open_seats( $session_id );

		Logger::info(
			'Session edited manually.',
			[
				'session_id'        => $session_id,
				'edited_by'         => get_current_user_id(),
				'is_overridden'     => 1,
				'is_substitute'     => $is_substitute,
				'sub_instructor_id' => $sub_instructor_id,
			]
		);

		// Substitute notifications — fire after successful DB commit.
		if ( $is_substitute && $sub_instructor_id && $sub_instructor_id !== $previous_sub_id ) {
			do_action(
				'gather_grove_substitute_assigned',
				$session_id,
				(int) $sub_instructor_id,
				$class_instructor_id
			);
		}

		if ( $previously_substitute && ! $is_substitute ) {
			do_action(
				'gather_grove_substitute_cleared',
				$session_id,
				$class_instructor_id
			);
		}

		// Fire a generic "session edited" action when material non-substitute
		// fields changed — date/time/location, or a non-substitute instructor
		// change. Substitute swaps already fire their own action above and
		// have a dedicated client-facing email, so we exclude them here.
		$old = [
			'start_datetime' => (string) ( $session_row->start_datetime ?? '' ),
			'end_datetime'   => (string) ( $session_row->end_datetime ?? '' ),
			'location_id'    => (int) ( $session_row->location_id ?? 0 ),
			'room_id'        => (int) ( $session_row->room_id ?? 0 ),
			'instructor_id'  => $original_instructor_id,
		];
		$new = [
			'start_datetime' => $start_utc,
			'end_datetime'   => $end_utc,
			'location_id'    => $location,
			'room_id'        => $room,
			'instructor_id'  => $instructor_id_to_store,
		];

		// Room moves don't fire gather_grove_session_edited (clients don't see
		// a session as "moved" when only the internal room assignment changed
		// without the building/address changing). Stage 4 can revisit this if
		// studios want client-facing room-change notifications.
		$material_changed = (
			$old['start_datetime'] !== $new['start_datetime']
			|| $old['end_datetime'] !== $new['end_datetime']
			|| $old['location_id']  !== $new['location_id']
		);

		// Instructor change without a substitute flag flip is a permanent
		// reassignment — material change. With a substitute flag flip it
		// is a substitute event, handled separately.
		$instructor_swap        = $old['instructor_id'] !== $new['instructor_id'];
		$substitute_state_swap  = (bool) $previously_substitute !== (bool) $is_substitute;
		if ( $instructor_swap && ! $substitute_state_swap ) {
			$material_changed = true;
		}

		if ( $material_changed ) {
			/**
			 * Fires after a session is manually edited and the change is
			 * material to booked clients (date/time/location moved, or
			 * non-substitute instructor reassignment).
			 *
			 * @param int                $session_id
			 * @param array<string,mixed> $old  Pre-update values.
			 * @param array<string,mixed> $new  Post-update values.
			 */
			do_action( 'gather_grove_session_edited', $session_id, $old, $new );
		}

		wp_send_json_success(
			[ 'message' => __( 'Session updated successfully.', 'gather-grove-booking' ) ]
		);
	}
}
