<?php
/**
 * Gather Grove Sessions admin page.
 *
 * Renders a WP_List_Table reading directly from {prefix}gg_sessions.
 * Provides AJAX handlers for cancelling and marking sessions complete.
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
use GatherGrove\Booking\Services\DemoMode;
use GatherGrove\Booking\Services\InstructorConflictChecker;
use GatherGrove\Booking\Services\RoomConflictChecker;
use GatherGrove\Booking\Services\SessionService;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

// =============================================================================
// List Table
// =============================================================================

/**
 * WP_List_Table implementation for the sessions list.
 *
 * @internal Used only by SessionsPage.
 */
final class Sessions_List_Table extends \WP_List_Table {

	/** @var string Site timezone identifier. */
	private string $timezone;

	/** @var string Date format. */
	private string $date_format;

	/** @var string Time format. */
	private string $time_format;

	/**
	 * Cache of class_id → array of block records (id, label, …), populated
	 * once per page render in prepare_items() so column_default() can resolve
	 * a session's schedule_block_id to a label without hitting get_post_meta
	 * for every row.
	 *
	 * @var array<int, array<int, array<string, mixed>>>
	 */
	private array $block_cache = [];

	/** Allowed date filter values. */
	private const ALLOWED_DATE_FILTERS = [ 'upcoming', 'today', 'this_week', 'past', 'all' ];

	/** Allowed status filter values. */
	private const ALLOWED_STATUSES = [ 'scheduled', 'completed', 'cancelled', 'postponed', 'archived' ];

	/** Allowed ORDER BY columns as [ alias, column ] pairs bound via %i.%i. */
	private const ALLOWED_ORDERBY = [
		'start_datetime' => [ 's', 'start_datetime' ],
		'status'         => [ 's', 'status' ],
		'class_name'     => [ 'p_class', 'post_title' ],
	];

	public function __construct() {
		parent::__construct( [
			'singular' => 'session',
			'plural'   => 'sessions',
			'ajax'     => false,
		] );

		$this->timezone    = DateTimeHelper::get_site_timezone();
		$this->date_format = SettingsManager::get( 'general.date_format', get_option( 'date_format', 'F j, Y' ) );
		$this->time_format = SettingsManager::get( 'general.time_format', get_option( 'time_format', 'g:i a' ) );
	}

	public function get_columns(): array {
		return [
			'class_name'  => esc_html__( 'Class', 'gather-grove-booking' ),
			'date_time'   => esc_html__( 'Date & Time', 'gather-grove-booking' ),
			'duration'    => esc_html__( 'Duration', 'gather-grove-booking' ),
			'instructor'  => esc_html__( 'Instructor', 'gather-grove-booking' ),
			'location'    => esc_html__( 'Location', 'gather-grove-booking' ),
			'capacity'    => esc_html__( 'Capacity', 'gather-grove-booking' ),
			'status'      => esc_html__( 'Status', 'gather-grove-booking' ),
			'actions'     => esc_html__( 'Actions', 'gather-grove-booking' ),
		];
	}

	public function get_sortable_columns(): array {
		return [
			'class_name' => [ 'class_name', false ],
			'date_time'  => [ 'start_datetime', true ],
			'status'     => [ 'status', false ],
		];
	}

	/**
	 * @param object $item
	 * @param string $column_name
	 */
	protected function column_default( $item, $column_name ): string {
		switch ( $column_name ) {
			case 'class_name':
				$class_html = esc_html( $item->class_name ?? '—' );
				$block_id   = (string) ( $item->schedule_block_id ?? '' );
				$class_id   = (int) ( $item->class_id ?? 0 );
				if ( '' !== $block_id && $class_id > 0 ) {
					$block_label = $this->resolve_block_label( $class_id, $block_id );
					if ( '' !== $block_label ) {
						$class_html .= '<br><small class="gg-booking-sessions-block-label">'
							. esc_html( $block_label )
							. '</small>';
					}
				}
				return $class_html;

			case 'date_time':
				$cell = $this->render_datetime_cell( $item->start_datetime ?? '' );

				$session_id     = absint( $item->id ?? 0 );
				$attendance_url = add_query_arg(
					[
						'page'       => 'gg-booking-attendance',
						'session_id' => $session_id,
					],
					admin_url( 'admin.php' )
				);

				if ( $session_id > 0 && '—' !== $cell ) {
					$cell = sprintf(
						'<a href="%1$s" title="%2$s">%3$s</a>',
						esc_url( $attendance_url ),
						esc_attr__( 'View attendance for this session', 'gather-grove-booking' ),
						$cell
					);
				}

				if ( ! empty( $item->is_overridden ) && (int) $item->is_overridden === 1 ) {
					$cell .= ' <span class="gg-badge gg-badge--overridden">'
						. esc_html__( 'Customized', 'gather-grove-booking' )
						. '</span>';
				}
				return $cell;

			case 'duration':
				return $this->render_duration( $item->start_datetime ?? '', $item->end_datetime ?? '' );

			case 'instructor':
				$is_sub   = ! empty( $item->is_substitute ) && (int) $item->is_substitute === 1;
				$sub_name = (string) ( $item->sub_instructor_name ?? '' );

				if ( $is_sub && '' !== $sub_name ) {
					return sprintf(
						'%1$s <span class="gg-badge gg-badge--sub">%2$s</span>'
						. '<span class="gg-booking-sessions-list__original-instructor">%3$s</span>',
						esc_html( $sub_name ),
						esc_html__( 'Sub', 'gather-grove-booking' ),
						esc_html( sprintf(
							/* translators: %s: original instructor name */
							__( 'Originally: %s', 'gather-grove-booking' ),
							(string) ( $item->instructor_name ?? '—' )
						) )
					);
				}

				return esc_html( $item->instructor_name ?? '—' );

			case 'location':
				return esc_html( $item->location_name ?? '—' );

			case 'capacity':
				return $this->render_capacity_cell(
					absint( $item->seats_taken ),
					absint( $item->capacity )
				);

			case 'status':
				return wp_kses(
					$this->render_badge( $item->status ?? '' ),
					[ 'span' => [ 'class' => [] ] ]
				);

			case 'actions':
				return $this->render_actions_cell( $item );

			default:
				return '';
		}
	}

	public function prepare_items(): void {
		$this->_column_headers = [
			$this->get_columns(),
			[],
			$this->get_sortable_columns(),
		];

		$per_page     = 25;
		$current_page = $this->get_pagenum();
		$offset       = ( $current_page - 1 ) * $per_page;

		[ $from, $to, $status, $show_archived, $class_id, $block_id, $loc_id, $day_start, $day_end, $like ] = $this->filter_values();

		global $wpdb;

		// Whitelisted ORDER BY, bound as %i.%i.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$raw_orderby                 = sanitize_key( wp_unslash( $_GET['orderby'] ?? 'start_datetime' ) );
		[ $order_alias, $order_col ] = self::ALLOWED_ORDERBY[ $raw_orderby ] ?? [ 's', 'start_datetime' ];
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$raw_order = strtoupper( sanitize_key( wp_unslash( $_GET['order'] ?? 'asc' ) ) );
		$desc      = 'DESC' === $raw_order;

		// Every filter is folded into ONE fixed statement via bindable flags:
		// an empty value (or 0) disables its clause. The argument lists are
		// spelled out in full so the placeholder count is auditable.

		// COUNT.
		$total_items = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM %i s
			 LEFT JOIN {$wpdb->posts} p_class ON p_class.ID = s.class_id
			 LEFT JOIN {$wpdb->posts} p_instr ON p_instr.ID = s.instructor_id
			 LEFT JOIN {$wpdb->posts} sub_ip  ON sub_ip.ID  = s.sub_instructor_id
			 WHERE ( %s = '' OR s.start_datetime >= %s )
			   AND ( %s = '' OR s.start_datetime < %s )
			   AND ( %s = '' OR s.status = %s )
			   AND ( %d = 1 OR s.status <> 'archived' )
			   AND ( %d = 0 OR s.class_id = %d )
			   AND ( %s = '' OR s.schedule_block_id = %s )
			   AND ( %d = 0 OR s.location_id = %d )
			   AND ( %s = '' OR s.start_datetime >= %s )
			   AND ( %s = '' OR s.start_datetime <= %s )
			   AND ( %s = '' OR ( p_class.post_title LIKE %s OR p_instr.post_title LIKE %s OR sub_ip.post_title LIKE %s ) )",
			[
				DbTables::sessions(),
				$from, $from,
				$to, $to,
				$status, $status,
				$show_archived,
				$class_id, $class_id,
				$block_id, $block_id,
				$loc_id, $loc_id,
				$day_start, $day_start,
				$day_end, $day_end,
				$like, $like, $like, $like,
			]
		) );

		// Data. The sort direction cannot be bound, so the two directions
		// are two complete literal statements.
		if ( $desc ) {
			$this->items = $wpdb->get_results( $wpdb->prepare(
				"SELECT s.id, s.class_id, s.start_datetime, s.end_datetime,
				        s.capacity, s.seats_taken, s.status,
				        s.instructor_id, s.sub_instructor_id, s.is_substitute,
				        s.location_id, s.room_id, s.schedule_block_id,
				        s.notes AS session_note, s.is_overridden,
				        p_class.post_title    AS class_name,
				        p_instr.post_title    AS instructor_name,
				        sub_ip.post_title     AS sub_instructor_name,
				        p_loc.post_title      AS location_name
				 FROM %i s
				 LEFT JOIN {$wpdb->posts} p_class ON p_class.ID = s.class_id
				 LEFT JOIN {$wpdb->posts} p_instr  ON p_instr.ID  = s.instructor_id
				 LEFT JOIN {$wpdb->posts} sub_ip   ON sub_ip.ID   = s.sub_instructor_id
				 LEFT JOIN {$wpdb->posts} p_loc    ON p_loc.ID    = s.location_id
				 WHERE ( %s = '' OR s.start_datetime >= %s )
				   AND ( %s = '' OR s.start_datetime < %s )
				   AND ( %s = '' OR s.status = %s )
				   AND ( %d = 1 OR s.status <> 'archived' )
				   AND ( %d = 0 OR s.class_id = %d )
				   AND ( %s = '' OR s.schedule_block_id = %s )
				   AND ( %d = 0 OR s.location_id = %d )
				   AND ( %s = '' OR s.start_datetime >= %s )
				   AND ( %s = '' OR s.start_datetime <= %s )
				   AND ( %s = '' OR ( p_class.post_title LIKE %s OR p_instr.post_title LIKE %s OR sub_ip.post_title LIKE %s ) )
				 ORDER BY %i.%i DESC
				 LIMIT %d OFFSET %d",
				[
					DbTables::sessions(),
					$from, $from,
					$to, $to,
					$status, $status,
					$show_archived,
					$class_id, $class_id,
					$block_id, $block_id,
					$loc_id, $loc_id,
					$day_start, $day_start,
					$day_end, $day_end,
					$like, $like, $like, $like,
					$order_alias, $order_col,
					$per_page, $offset,
				]
			) );
		} else {
			$this->items = $wpdb->get_results( $wpdb->prepare(
				"SELECT s.id, s.class_id, s.start_datetime, s.end_datetime,
				        s.capacity, s.seats_taken, s.status,
				        s.instructor_id, s.sub_instructor_id, s.is_substitute,
				        s.location_id, s.room_id, s.schedule_block_id,
				        s.notes AS session_note, s.is_overridden,
				        p_class.post_title    AS class_name,
				        p_instr.post_title    AS instructor_name,
				        sub_ip.post_title     AS sub_instructor_name,
				        p_loc.post_title      AS location_name
				 FROM %i s
				 LEFT JOIN {$wpdb->posts} p_class ON p_class.ID = s.class_id
				 LEFT JOIN {$wpdb->posts} p_instr  ON p_instr.ID  = s.instructor_id
				 LEFT JOIN {$wpdb->posts} sub_ip   ON sub_ip.ID   = s.sub_instructor_id
				 LEFT JOIN {$wpdb->posts} p_loc    ON p_loc.ID    = s.location_id
				 WHERE ( %s = '' OR s.start_datetime >= %s )
				   AND ( %s = '' OR s.start_datetime < %s )
				   AND ( %s = '' OR s.status = %s )
				   AND ( %d = 1 OR s.status <> 'archived' )
				   AND ( %d = 0 OR s.class_id = %d )
				   AND ( %s = '' OR s.schedule_block_id = %s )
				   AND ( %d = 0 OR s.location_id = %d )
				   AND ( %s = '' OR s.start_datetime >= %s )
				   AND ( %s = '' OR s.start_datetime <= %s )
				   AND ( %s = '' OR ( p_class.post_title LIKE %s OR p_instr.post_title LIKE %s OR sub_ip.post_title LIKE %s ) )
				 ORDER BY %i.%i ASC
				 LIMIT %d OFFSET %d",
				[
					DbTables::sessions(),
					$from, $from,
					$to, $to,
					$status, $status,
					$show_archived,
					$class_id, $class_id,
					$block_id, $block_id,
					$loc_id, $loc_id,
					$day_start, $day_start,
					$day_end, $day_end,
					$like, $like, $like, $like,
					$order_alias, $order_col,
					$per_page, $offset,
				]
			) );
		}

		if ( ! is_array( $this->items ) ) {
			$this->items = [];
		}

		// Populate the per-class block cache once per render so column_default
		// can resolve schedule_block_id → block label without calling
		// get_post_meta() for every row. Only loads classes that actually
		// appear in the current page of results.
		$this->block_cache = [];
		$class_ids         = array_unique( array_filter( array_map(
			static fn( $row ) => (int) ( $row->class_id ?? 0 ),
			$this->items
		) ) );
		foreach ( $class_ids as $class_id ) {
			$this->block_cache[ $class_id ] = $this->load_blocks_for_class( $class_id );
		}

		$this->set_pagination_args( [
			'total_items' => $total_items,
			'per_page'    => $per_page,
		] );
	}

	/**
	 * Reads the gg_class_schedule_blocks meta for one class and returns the
	 * decoded block array, or [] when no blocks meta exists. Public so the
	 * SessionsPage filter UI can use the same cache.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function load_blocks_for_class( int $class_id ): array {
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

	/**
	 * Adds a 'gg-booking-row--archived' class to <tr> elements for archived sessions
	 * so they render visually muted via the matching CSS rule. Only matters
	 * when the Show Archived toggle is active.
	 *
	 * @param object $item
	 */
	public function single_row( $item ): void {
		$status     = (string) ( $item->status ?? '' );
		$row_class  = 'archived' === $status ? ' class="gg-booking-row--archived"' : '';
		echo wp_kses( '<tr' . $row_class . '>', \GatherGrove\Booking\Utilities\WidgetKses::allowed() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$this->single_row_columns( $item );
		echo '</tr>';
	}

	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}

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

		echo '<div class="alignleft actions">';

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
		echo '</div>';
	}

	// ── Private helpers ──────────────────────────────────────────────────────

	/**
	 * Resolves the list filters into flat, bindable values.
	 *
	 * Each string is '' (each int 0) when its filter is off, which disables
	 * the matching ( %s = '' OR … ) / ( %d = 0 OR … ) clause in the fixed
	 * statements in prepare_items(). The archived toggle is the exception:
	 * 1 SHOWS archived rows, 0 hides them.
	 *
	 * @return array{0: string, 1: string, 2: string, 3: int, 4: int, 5: string, 6: int, 7: string, 8: string, 9: string}
	 *   [ range_from, range_to (exclusive), status, show_archived, class_id, block_id, location_id, day_start, day_end (inclusive), search LIKE ].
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

		return [ $from, $to, $status, $show_archived, $class_id, $block_id, $loc_id, $day_start, $day_end, $like ];
	}

	private function render_datetime_cell( string $utc_datetime ): string {
		if ( empty( $utc_datetime ) ) {
			return '—';
		}
		try {
			$local = DateTimeHelper::to_local( DateTimeHelper::from_db( $utc_datetime ), $this->timezone );
			return esc_html( $local->format( $this->date_format . ' ' . $this->time_format ) );
		} catch ( \Exception $e ) {
			return esc_html( $utc_datetime );
		}
	}

	private function render_duration( string $start_utc, string $end_utc ): string {
		if ( empty( $start_utc ) || empty( $end_utc ) ) {
			return '—';
		}
		try {
			$start   = DateTimeHelper::from_db( $start_utc );
			$end     = DateTimeHelper::from_db( $end_utc );
			$minutes = (int) round( ( $end->getTimestamp() - $start->getTimestamp() ) / 60 );
			if ( $minutes < 60 ) {
				return esc_html( sprintf(
					/* translators: %d: number of minutes */
					__( '%d min', 'gather-grove-booking' ),
					$minutes
				) );
			}
			$hours = (int) floor( $minutes / 60 );
			$rem   = $minutes % 60;
			if ( 0 === $rem ) {
				return esc_html( sprintf(
					/* translators: %d: number of hours */
					__( '%dh', 'gather-grove-booking' ),
					$hours
				) );
			}
			return esc_html( sprintf(
				/* translators: 1: hours, 2: minutes */
				__( '%1$dh %2$dm', 'gather-grove-booking' ),
				$hours,
				$rem
			) );
		} catch ( \Exception $e ) {
			return '—';
		}
	}

	private function render_capacity_cell( int $taken, int $capacity ): string {
		if ( $capacity <= 0 ) {
			return esc_html__( 'Unlimited', 'gather-grove-booking' );
		}

		$pct        = min( 100, (int) round( $taken / $capacity * 100 ) );
		$fill_class = 'gg-booking-capacity-bar__fill';
		if ( $pct >= 90 ) {
			$fill_class .= ' gg-booking-capacity-bar__fill--high';
		} elseif ( $pct >= 70 ) {
			$fill_class .= ' gg-booking-capacity-bar__fill--medium';
		}

		return sprintf(
			'<div class="gg-booking-capacity-bar">
				<div class="gg-booking-capacity-bar__track">
					<div class="%s" style="width:%d%%"></div>
				</div>
				<span class="gg-booking-capacity-bar__label">%s</span>
			</div>',
			esc_attr( $fill_class ),
			$pct,
			esc_html( $taken . ' / ' . $capacity )
		);
	}

	/** @param object $item */
	private function render_actions_cell( object $item ): string {
		$session_id    = absint( $item->id );
		$class_id      = absint( $item->class_id ?? 0 );
		$status        = $item->status ?? '';
		$seats_taken   = absint( $item->seats_taken ?? 0 );
		$class_name    = (string) ( $item->class_name ?? '' );
		$start_dt      = (string) ( $item->start_datetime ?? '' );
		$end_dt        = (string) ( $item->end_datetime ?? '' );
		$instructor_id = absint( $item->instructor_id ?? 0 );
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
			. 'aria-label="' . esc_attr__( 'Session actions', 'gather-grove-booking' ) . '">';
		$out .= '<option value="">' . esc_html__( 'Choose action…', 'gather-grove-booking' ) . '</option>';
		$out .= '<option value="view_bookings">' . esc_html__( 'View Bookings', 'gather-grove-booking' ) . '</option>';

		if ( 'scheduled' === $status && current_user_can( 'gg_manage_bookings' ) ) {
			$out .= '<option value="book_client">' . esc_html__( 'Book Client', 'gather-grove-booking' ) . '</option>';
		}

		if ( 'scheduled' === $status ) {
			$out .= '<option value="edit_session">' . esc_html__( 'Edit Session', 'gather-grove-booking' ) . '</option>';
			$out .= '<option value="mark_complete">' . esc_html__( 'Mark Complete', 'gather-grove-booking' ) . '</option>';
			$out .= '<option value="cancel_session">' . esc_html__( 'Cancel Session', 'gather-grove-booking' ) . '</option>';
		}

		if ( $can_message && 'scheduled' === $status && $seats_taken > 0 ) {
			$out .= '<option value="message_participants">'
				. esc_html__( 'Message Participants', 'gather-grove-booking' )
				. '</option>';
		}

		$out .= '</select>';

		return $out;
	}

	private function render_badge( string $status ): string {
		return sprintf(
			'<span class="%s">%s</span>',
			esc_attr( 'gg-badge gg-badge--' . $status ),
			esc_html( ucwords( str_replace( '_', ' ', $status ) ) )
		);
	}
}

// =============================================================================
// Page class
// =============================================================================

final class SessionsPage {

	/**
	 * Registers AJAX handlers.
	 * Called from Admin::init() so hooks are registered before wp_ajax_* fires.
	 */
	public function register_ajax_hooks(): void {
		add_action( 'wp_ajax_gather_grove_cancel_session',           [ $this, 'ajax_cancel_session' ] );
		add_action( 'wp_ajax_gather_grove_complete_session',         [ $this, 'ajax_complete_session' ] );
		add_action( 'wp_ajax_gather_grove_cancel_session_series',    [ $this, 'ajax_cancel_session_series' ] );
		add_action( 'wp_ajax_gather_grove_clear_archived_sessions',  [ $this, 'ajax_clear_archived_sessions' ] );
		add_action( 'wp_ajax_gather_grove_message_participants',     [ $this, 'ajax_message_participants' ] );
		add_action( 'wp_ajax_gather_grove_edit_session',             [ $this, 'ajax_edit_session' ] );
		add_action( 'admin_enqueue_scripts',               [ $this, 'get_column_widths' ], 20 );
	}

	/**
	 * Outputs inline column-width styles for the sessions WP_List_Table.
	 *
	 * Hooked to admin_head globally but bails on every screen except the
	 * Sessions admin page so other admin pages aren't affected.
	 */
	public function get_column_widths(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || false === strpos( (string) $screen->id, 'gg-booking-sessions' ) ) {
			return;
		}
		wp_add_inline_style(
			'gather-grove-admin',
			'.wp-list-table .column-duration { width: 80px; }'
			. '.wp-list-table .column-capacity { width: 90px; }'
			. '.wp-list-table .column-status   { width: 110px; }'
			. '.wp-list-table .column-actions  { width: 150px; }'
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
		// instead of empty list-table chrome.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.DirectQuery
		$total_sessions = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i", $sessions_t ));
		if ( 0 === $total_sessions ) {
			$classes_url = admin_url( 'edit.php?post_type=ggrove_class' );
			?>
			<div class="wrap">
				<h1 class="wp-heading-inline"><?php esc_html_e( 'Sessions', 'gather-grove-booking' ); ?></h1>
				<hr class="wp-header-end">
				<div class="gg-empty-state">
					<span class="gg-empty-state__icon" aria-hidden="true">🌿</span>
					<h3 class="gg-empty-state__title"><?php esc_html_e( 'No sessions yet.', 'gather-grove-booking' ); ?></h3>
					<p class="gg-empty-state__description"><?php esc_html_e( 'Sessions are generated automatically when you create and publish a Class. Head to Classes to get started.', 'gather-grove-booking' ); ?></p>
					<a href="<?php echo esc_url( $classes_url ); ?>" class="button button-primary">
						<?php esc_html_e( 'Create Your First Class', 'gather-grove-booking' ); ?>
					</a>
				</div>
			</div>
			<?php
			return;
		}

		$list_table = new Sessions_List_Table();
		$list_table->prepare_items();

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

		?>
		<div class="wrap">
			<h1 class="wp-heading-inline">
				<?php esc_html_e( 'Sessions', 'gather-grove-booking' ); ?>
				<span class="gg-page-count" title="<?php esc_attr_e( 'Total sessions on file', 'gather-grove-booking' ); ?>">
					<?php echo esc_html( number_format_i18n( $total_sessions ) ); ?>
				</span>
			</h1>
			<hr class="wp-header-end">

			<p class="gg-page-intro">
				<?php esc_html_e( 'Every scheduled occurrence of a class. Filter by date, status, instructor, or location. Click the row actions to edit a session, cancel it, or jump to its attendance roster.', 'gather-grove-booking' ); ?>
			</p>

			<?php if ( $archived_count > 0 ) : ?>
				<?php
				// Build the toggle URL from the current request URI so existing
				// filters (date_filter, status_filter, etc.) are preserved.
				// Drop 'paged' so flipping the toggle always lands on page 1.
				$toggle_url = add_query_arg(
					'show_archived',
					$show_archived ? '0' : '1',
					remove_query_arg( 'paged' )
				);
				?>
				<p class="gg-booking-archived-toggle">
					<a href="<?php echo esc_url( $toggle_url ); ?>" class="button button-secondary">
						<?php
						if ( $show_archived ) {
							esc_html_e( 'Hide Archived', 'gather-grove-booking' );
						} else {
							printf(
								/* translators: %d: number of archived sessions */
								esc_html__( 'Show Archived (%d)', 'gather-grove-booking' ),
								(int) $archived_count
							);
						}
						?>
					</a>
				</p>
			<?php endif; ?>

			<?php if ( $show_clear_archived ) : ?>
				<p class="gg-booking-clear-archived-wrap">
					<button type="button"
							id="gg-booking-clear-archived"
							class="button button-link-delete"
							data-nonce="<?php echo esc_attr( wp_create_nonce( 'gather_grove_admin_session_action' ) ); ?>"
							data-count="<?php echo esc_attr( (string) $purgeable_count ); ?>">
						<?php
						printf(
							/* translators: %d: number of purgeable archived sessions */
							esc_html__( 'Clear Archived Sessions (%d)', 'gather-grove-booking' ),
							(int) $purgeable_count
						);
						?>
					</button>
				</p>
			<?php endif; ?>

			<form id="gg-booking-sessions-filter" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
				<input type="hidden" name="page" value="gg-booking-sessions">
				<?php if ( $show_archived ) : ?>
					<input type="hidden" name="show_archived" value="1">
				<?php endif; ?>
				<div id="gg-booking-sessions-table">
					<?php $list_table->display(); ?>
				</div>
			</form>

			<?php $this->render_cancel_modal(); ?>
			<?php $this->render_edit_session_modal(); ?>
			<?php if ( $show_clear_archived ) : ?>
				<?php $this->render_clear_archived_modal( $purgeable_count ); ?>
			<?php endif; ?>
		</div>
		<?php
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

		global $wpdb;
		$sessions_t = DbTables::sessions();

		// Confirm session exists and is cancellable.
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

		if ( 'cancelled' === $session->status ) {
			wp_send_json_error( [ 'message' => __( 'Session is already cancelled.', 'gather-grove-booking' ) ], 409 );
		}

		$updated = $wpdb->update(
			$sessions_t,
			[ 'status' => 'cancelled' ],
			[ 'id' => $session_id ],
			[ '%s' ],
			[ '%d' ]
		);

		if ( false === $updated ) {
			wp_send_json_error( [ 'message' => __( 'Database update failed.', 'gather-grove-booking' ) ], 500 );
		}

		// Fire action — triggers SessionCancelledEmail via NotificationService.
		do_action( 'gather_grove_session_cancelled', $session_id );

		// Bundle-handshakes §2.5 — slash-style bridge event for Courses
		// (cohort drip slip) and Communities (pre-class lobby archive).
		do_action( 'gather_grove/booking/session_cancelled', $session_id );

		wp_send_json_success( [
			'message' => __( 'Session cancelled. Clients will be notified.', 'gather-grove-booking' ),
		] );
	}

	/**
	 * AJAX: mark a session complete and set all confirmed bookings to attended.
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
		$sessions_t  = DbTables::sessions();
		$bookings_t  = DbTables::bookings();
		$attendance_t = DbTables::attendance();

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

		// Get all confirmed bookings for this session.
		$confirmed = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, client_id FROM %i
				 WHERE session_id = %d AND status = %s",
				$bookings_t,
				$session_id,
				'confirmed'
			)
		);

		$now = current_time( 'mysql', true );

		foreach ( $confirmed as $booking ) {
			$booking_id = absint( $booking->id );
			$client_id  = $booking->client_id ? absint( $booking->client_id ) : null;

			// Check for existing attendance record.
			$existing = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM %i WHERE booking_id = %d",
					$attendance_t,
					$booking_id
				)
			);

			if ( $existing ) {
				$wpdb->update(
					$attendance_t,
					[
						'status'        => 'attended',
						'checked_in_at' => $now,
					],
					[ 'id' => absint( $existing ) ],
					[ '%s', '%s' ],
					[ '%d' ]
				);
			} else {
				$wpdb->insert(
					$attendance_t,
					[
						'session_id'    => $session_id,
						'booking_id'    => $booking_id,
						'client_id'     => $client_id,
						'status'        => 'attended',
						'checked_in_at' => $now,
					],
					[ '%d', '%d', '%d', '%s', '%s' ]
				);
			}
		}

		wp_send_json_success( [
			'message' => sprintf(
				/* translators: %d: number of attendees marked */
				_n( 'Session complete. %d attendee marked.', 'Session complete. %d attendees marked.', count( $confirmed ), 'gather-grove-booking' ),
				count( $confirmed )
			),
		] );
	}

	/**
	 * AJAX: cancel a single session, all following sessions, or the entire series.
	 *
	 * Delegates to {@see SessionService::cancel_sessions()} which performs the
	 * actual DB work and fires the gather_grove_booking_cancelled and
	 * gather_grove_session_cancelled hooks for NotificationService.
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

			wp_send_json_success(
				[
					'message' => $message,
					'result'  => $result,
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

		// Only delete archived sessions with NO bookings — the NOT EXISTS
		// subquery is mandatory; without it we would destroy financial
		// history. Status and table names are hard-coded constants so no
		// $wpdb->prepare() values are needed.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$deleted = $wpdb->query( $wpdb->prepare(
			"DELETE s FROM %i s
			 WHERE s.status = 'archived'
			 AND NOT EXISTS (
			     SELECT 1 FROM %i b
			     WHERE b.session_id = s.id
			 )", $sessions_t, $bookings_t ));

		if ( false === $deleted ) {
			Logger::error( 'Archived sessions purge failed', [
				'deleted_by' => get_current_user_id(),
				'db_error'   => $wpdb->last_error,
			] );
			wp_send_json_error(
				[ 'message' => __( 'Database delete failed.', 'gather-grove-booking' ) ],
				500
			);
		}

		$deleted = (int) $deleted;

		Logger::info( 'Archived sessions purged', [
			'count'      => $deleted,
			'deleted_by' => get_current_user_id(),
		] );

		wp_send_json_success(
			[
				'message' => sprintf(
					/* translators: %d: number of sessions deleted */
					_n(
						'%d archived session deleted.',
						'%d archived sessions deleted.',
						$deleted,
						'gather-grove-booking'
					),
					$deleted
				),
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
		$is_substitute          = ( $instructor !== $class_instructor_id && $class_instructor_id > 0 ) ? 1 : 0;
		$sub_instructor_id      = $is_substitute ? $instructor : null;
		$instructor_id_to_store = $is_substitute ? $class_instructor_id : $instructor;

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
