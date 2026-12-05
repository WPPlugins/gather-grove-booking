<?php
/**
 * Gather Grove Bookings admin page.
 *
 * Renders the bookings list — status / date / search filters, sortable
 * columns, pagination and bulk actions (Mark Attended, Approve, Reject,
 * Cancel) — and the single-booking detail view. Since 1.159.0 every surface
 * renders through Admin\Ui (cards, badges, purpose-built rows); the bulk
 * handler, the AJAX handlers and every query are unchanged.
 *
 * Slug: gg-booking-bookings
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Pages;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\BookingsExport;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Admin\Ui;
use GatherGrove\Booking\Capabilities;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\PayAtDoor;
use GatherGrove\Booking\Services\TransactionService;
use GatherGrove\Booking\Utilities\BookingAmountDisplay;
use GatherGrove\Booking\Utilities\Csv;
use GatherGrove\Booking\Utilities\CurrencyHelper;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\Logger;

final class BookingsPage {

	/** Allowed bulk action values (whitelist). */
	private const ALLOWED_BULK_ACTIONS = [ 'mark_attended', 'approve', 'reject', 'cancel' ];

	/** Allowed booking status values (whitelist for SQL). */
	private const ALLOWED_STATUSES = [
		'confirmed',
		'pending_approval',
		'cancelled',
		'waitlisted',
		'attended',
		'no_show',
		'late_cancel',
	];

	/** Allowed date range values (whitelist). */
	private const ALLOWED_DATE_RANGES = [ 'today', 'this_week', 'this_month', 'all' ];

	/** Allowed ORDER BY columns (whitelist) as [ alias, column ] pairs bound via %i.%i. */
	private const ALLOWED_ORDERBY = [
		'id'             => [ 'b', 'id' ],
		'created_at'     => [ 'b', 'created_at' ],
		'amount_paid'    => [ 'b', 'amount_paid' ],
		'status'         => [ 'b', 'status' ],
		'payment_status' => [ 'b', 'payment_status' ],
	];

	/** Rows per page on the list screen. */
	private const PER_PAGE = 25;

	/** Export CSV: the POST field that asks for the file, and the nonce action. */
	private const EXPORT_ACTION = 'gather_grove_export_bookings';

	/** Export CSV: the nonce field name. */
	private const EXPORT_NONCE = 'gg_export_bookings_nonce';

	/** Element id of the list table — the select-all script hangs off it. */
	private const TABLE_ID = 'gg-booking-bookings-table';

	/** Tags the pre-escaped Amount-cell fragments from BookingAmountDisplay may carry. */
	private const AMOUNT_CELL_KSES = [
		'span' => [
			'class' => [],
			'style' => [],
			'title' => [],
		],
	];

	/** @var string Site timezone identifier. */
	private string $timezone = 'UTC';

	/** @var string Date format from settings. */
	private string $date_format = 'F j, Y';

	/** @var string Time format from settings. */
	private string $time_format = 'g:i a';

	/** @var string Currency code. */
	private string $currency = 'USD';

	/**
	 * Renders the Bookings admin page.
	 * Processes bulk actions before any output to allow redirects.
	 */
	public function render(): void {
		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'gather-grove-booking' ) );
		}

		$this->load_formats();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$view       = sanitize_text_field( wp_unslash( $_GET['view'] ?? '' ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$booking_id = absint( $_GET['booking'] ?? 0 );

		if ( 'detail' === $view && $booking_id > 0 ) {
			$this->render_booking_detail( $booking_id );
			return;
		}

		// Bulk actions are processed on admin_init (see maybe_process_bulk_actions),
		// BEFORE the admin header is sent, so their post-action wp_safe_redirect()
		// succeeds. Processing them here in render() ran after output had already
		// started, so the redirect was dropped and the page rendered blank.

		$this->render_list();
	}

	/**
	 * Reads the site's display formats once per request.
	 */
	private function load_formats(): void {
		$this->timezone    = DateTimeHelper::get_site_timezone();
		$this->date_format = SettingsManager::get( 'general.date_format', get_option( 'date_format', 'F j, Y' ) );
		$this->time_format = SettingsManager::get( 'general.time_format', get_option( 'time_format', 'g:i a' ) );
		$this->currency    = SettingsManager::get( 'general.currency', 'USD' );
	}

	// ── List view ────────────────────────────────────────────────────────────

	/**
	 * Renders the bookings list: header, filters, rows, bulk bar and pager.
	 */
	private function render_list(): void {
		global $wpdb;

		$list_url = add_query_arg( 'page', 'gg-booking-bookings', admin_url( 'admin.php' ) );

		// The header button opens the shared manual-booking modal
		// (assets/admin/js/manual-booking.js binds .gg-booking-open-manual-book-blank).
		$book_client_html = sprintf(
			'<button type="button" class="page-title-action gg-booking-open-manual-book-blank">%s</button>',
			esc_html__( 'Book Client', 'gather-grove-booking' )
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$updated = absint( $_GET['updated'] ?? 0 );

		// Total bookings ever (any status, no filter) — drives the welcome
		// empty-state card. Cheap COUNT(*) on an indexed table.
		$total_bookings_ever = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM %i", DbTables::bookings() ));

		// Welcome empty state — no bookings exist at all. Shown instead of
		// empty chrome so new studios see a clear CTA.
		if ( 0 === $total_bookings_ever ) {
			Ui::page_open( __( 'Bookings', 'gather-grove-booking' ), $book_client_html );
			Ui::empty_state(
				__( 'No bookings yet.', 'gather-grove-booking' ),
				__( 'Once clients start booking — through the public schedule, a Book Now button, or an admin-created booking — they will appear here. You can also create a booking manually for a walk-in.', 'gather-grove-booking' ),
				sprintf(
					'<a href="%s" class="button button-primary">%s</a>',
					esc_url( admin_url( 'admin.php?page=gg-booking-sessions' ) ),
					esc_html__( 'Go to Sessions', 'gather-grove-booking' )
				),
				'📅'
			);
			Ui::page_close();

			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read-only list filters, sanitised key by key in filter_values().
		$filters = $this->filter_values( wp_unslash( $_GET ) );

		// Every current filter rides on the base URL so a sort or a page
		// change keeps the list the studio was looking at.
		$base_url = add_query_arg( self::filter_query_args( $filters ), $list_url );

		$sort = Ui::sort_state( array_keys( self::ALLOWED_ORDERBY ), 'created_at', 'desc', $base_url );
		$page = Ui::page_number();

		$pager_url = add_query_arg(
			[
				'orderby' => $sort['orderby'],
				'order'   => $sort['order'],
			],
			$base_url
		);

		$total_items = $this->count_bookings( $filters );

		[ $order_alias, $order_col ] = self::ALLOWED_ORDERBY[ $sort['orderby'] ] ?? [ 'b', 'created_at' ];

		$items = $this->fetch_bookings(
			$filters,
			$order_alias,
			$order_col,
			'desc' === $sort['order'],
			self::PER_PAGE,
			( $page - 1 ) * self::PER_PAGE
		);

		Ui::page_open(
			__( 'Bookings', 'gather-grove-booking' ),
			$book_client_html,
			$total_bookings_ever,
			__( 'View, manage, and refund individual bookings. Click View on any row to open its detail page, or use the bulk actions to update multiple bookings at once.', 'gather-grove-booking' )
		);

		// Post-redirect notice from a bulk action (rule 17: stays a WP notice).
		if ( $updated > 0 ) {
			printf(
				'<div class="notice notice-success is-dismissible gg-booking-notice"><p>%s</p></div>',
				esc_html( sprintf(
					/* translators: %d: number of bookings updated */
					_n( '%d booking updated.', '%d bookings updated.', $updated, 'gather-grove-booking' ),
					$updated
				) )
			);
		}

		Ui::card_open( '', '', '', 'gg-booking-card--table' );

		// Single GET form: search, status/date filters, sorting, pagination,
		// and bulk actions all submit via GET so the bulk handler and the
		// query read every value from the request in one consistent place.
		printf( '<form id="gg-booking-bookings-filter" method="get" action="%s">', esc_url( admin_url( 'admin.php' ) ) );
		echo '<input type="hidden" name="page" value="gg-booking-bookings">';

		// Keep the current sort across a filter submit, as the list table did.
		printf( '<input type="hidden" name="orderby" value="%s">', esc_attr( $sort['orderby'] ) );
		printf( '<input type="hidden" name="order" value="%s">', esc_attr( $sort['order'] ) );

		$this->render_toolbar( $filters );

		$headings = [
			[ 'check' => true ],
			[
				'label' => __( 'ID', 'gather-grove-booking' ),
				'sort'  => 'id',
			],
			__( 'Client', 'gather-grove-booking' ),
			__( 'Class & Session', 'gather-grove-booking' ),
			__( 'Type', 'gather-grove-booking' ),
			[
				'label' => __( 'Amount', 'gather-grove-booking' ),
				'sort'  => 'amount_paid',
			],
			[
				'label' => __( 'Payment', 'gather-grove-booking' ),
				'sort'  => 'payment_status',
			],
			[
				'label' => __( 'Status', 'gather-grove-booking' ),
				'sort'  => 'status',
			],
			[
				'label' => __( 'Date Booked', 'gather-grove-booking' ),
				'sort'  => 'created_at',
			],
			__( 'Actions', 'gather-grove-booking' ),
		];

		Ui::table_open( $headings, $sort, self::TABLE_ID );

		if ( empty( $items ) ) {
			Ui::empty_row( __( 'No bookings match the current filters.', 'gather-grove-booking' ), count( $headings ) );
		}

		// One package lookup for the page instead of one per distinct pack.
		BookingAmountDisplay::prime_rows( $items );

		foreach ( $items as $item ) {
			$this->render_row( $item );
		}

		Ui::table_close();

		// Bulk actions — the same field names and nonce maybe_process_bulk_actions()
		// reads: booking[] ids, an `action` select, `_wpnonce` for 'bulk-bookings'.
		wp_nonce_field( 'bulk-bookings' );
		Ui::bulk_bar(
			[
				'mark_attended' => __( 'Mark as Attended', 'gather-grove-booking' ),
				'approve'       => __( 'Approve Selected', 'gather-grove-booking' ),
				'reject'        => __( 'Reject Selected (Refund)', 'gather-grove-booking' ),
				'cancel'        => __( 'Cancel Selected', 'gather-grove-booking' ),
			],
			'action'
		);

		Ui::pager( $total_items, self::PER_PAGE, $page, $pager_url );

		echo '</form>';
		Ui::card_close();
		Ui::page_close();

		// Select-all for the bulk checkboxes — scoped to this table's id.
		$js  = '(function(){';
		$js .= "var t=document.getElementById('" . self::TABLE_ID . "');if(!t){return;}";
		$js .= "var all=t.querySelector('.gg-booking-table__select-all');if(!all){return;}";
		$js .= "all.addEventListener('change',function(){";
		$js .= "t.querySelectorAll('.gg-booking-table__select').forEach(function(cb){cb.checked=all.checked;});";
		$js .= '});})();';

		wp_add_inline_script( 'gather-grove-admin', $js );
	}

	/**
	 * The filter toolbar: status, date booked, class date, package, search,
	 * Filter button. "Date booked" and "Class date" carry VISIBLE labels —
	 * they filter different columns (b.created_at vs s.start_datetime) and
	 * look alike otherwise.
	 *
	 * @param array<string, mixed> $filters From {@see filter_values()}.
	 */
	private function render_toolbar( array $filters ): void {
		$current_status = (string) $filters['status'];
		$current_range  = (string) $filters['date_range'];
		$search         = (string) $filters['search'];

		$status_labels = [
			''                 => __( 'All Statuses', 'gather-grove-booking' ),
			'pending_approval' => __( 'Pending Approval', 'gather-grove-booking' ),
			'confirmed'        => __( 'Confirmed', 'gather-grove-booking' ),
			'cancelled'        => __( 'Cancelled', 'gather-grove-booking' ),
			'waitlisted'       => __( 'Waitlisted', 'gather-grove-booking' ),
			'attended'         => __( 'Attended', 'gather-grove-booking' ),
		];

		$range_labels = [
			'all'        => __( 'All Time', 'gather-grove-booking' ),
			'today'      => __( 'Today', 'gather-grove-booking' ),
			'this_week'  => __( 'This Week', 'gather-grove-booking' ),
			'this_month' => __( 'This Month', 'gather-grove-booking' ),
		];

		Ui::toolbar_open();

		printf( '<label class="screen-reader-text" for="gg-booking-filter-status">%s</label>', esc_html__( 'Filter by status', 'gather-grove-booking' ) );
		echo '<select name="status" id="gg-booking-filter-status">';
		foreach ( $status_labels as $val => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $val ),
				selected( $current_status, $val, false ),
				esc_html( $label )
			);
		}
		echo '</select>';

		echo '<span class="gg-booking-toolbar__field">';
		printf( '<label class="gg-booking-toolbar__label" for="gg-booking-filter-date-range">%s</label>', esc_html__( 'Date booked', 'gather-grove-booking' ) );
		echo '<select name="date_range" id="gg-booking-filter-date-range">';
		foreach ( $range_labels as $val => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $val ),
				selected( $current_range, $val, false ),
				esc_html( $label )
			);
		}
		echo '</select>';
		echo '</span>';

		echo '<span class="gg-booking-toolbar__field">';
		printf( '<label class="gg-booking-toolbar__label" for="gg-booking-filter-class-from">%s</label>', esc_html__( 'Class date', 'gather-grove-booking' ) );
		printf(
			'<input type="date" id="gg-booking-filter-class-from" name="class_from" value="%s">',
			esc_attr( (string) $filters['class']['from'] )
		);
		printf( '<label class="screen-reader-text" for="gg-booking-filter-class-to">%s</label>', esc_html__( 'Class date to', 'gather-grove-booking' ) );
		echo '<span class="gg-booking-toolbar__sep" aria-hidden="true">–</span>';
		printf(
			'<input type="date" id="gg-booking-filter-class-to" name="class_to" value="%s">',
			esc_attr( (string) $filters['class']['to'] )
		);
		echo '</span>';

		$this->render_package_filter( $filters['package_ids'] );

		printf( '<label class="screen-reader-text" for="booking-search-input">%s</label>', esc_html__( 'Search Bookings', 'gather-grove-booking' ) );
		printf(
			'<input type="search" id="booking-search-input" name="s" value="%s" placeholder="%s">',
			esc_attr( $search ),
			esc_attr__( 'Search by client name or email…', 'gather-grove-booking' )
		);

		// Filter stays the FIRST submit button, so Enter in a field filters.
		printf( '<button type="submit" class="button" name="filter_action" value="filter">%s</button>', esc_html__( 'Filter', 'gather-grove-booking' ) );

		echo '<span class="gg-booking-toolbar__spacer"></span>';
		$this->render_export_button();

		Ui::toolbar_close();
	}

	/**
	 * The Package filter: a compact checkbox list in a <details> dropdown,
	 * so several packages are one click each (a `<select multiple>` needs
	 * Ctrl/Cmd-click). Nothing renders when the studio has no packages.
	 *
	 * @param array<int, int> $selected Selected package post ids.
	 */
	private function render_package_filter( array $selected ): void {
		$options = $this->package_options();
		if ( [] === $options ) {
			return;
		}

		$chosen = array_values( array_intersect( array_keys( $options ), $selected ) );
		if ( [] === $chosen ) {
			$summary = __( 'All packages', 'gather-grove-booking' );
		} elseif ( 1 === count( $chosen ) ) {
			$summary = (string) $options[ $chosen[0] ];
		} else {
			$summary = sprintf(
				/* translators: %d: number of packages selected */
				_n( '%d package', '%d packages', count( $chosen ), 'gather-grove-booking' ),
				count( $chosen )
			);
		}

		echo '<span class="gg-booking-toolbar__field">';
		printf( '<span class="gg-booking-toolbar__label" id="gg-booking-filter-package-label">%s</span>', esc_html__( 'Package', 'gather-grove-booking' ) );
		printf( '<details class="gg-booking-filter-menu"%s>', [] !== $chosen ? ' data-active="1"' : '' );
		printf(
			'<summary class="button" aria-describedby="gg-booking-filter-package-label">%s</summary>',
			esc_html( $summary )
		);
		echo '<fieldset class="gg-booking-filter-menu__panel">';
		printf( '<legend class="screen-reader-text">%s</legend>', esc_html__( 'Filter by package', 'gather-grove-booking' ) );
		foreach ( $options as $id => $title ) {
			printf(
				'<label class="gg-booking-filter-menu__option"><input type="checkbox" name="package[]" value="%d"%s> %s</label>',
				(int) $id,
				checked( in_array( (int) $id, $selected, true ), true, false ),
				esc_html( $title )
			);
		}
		printf(
			'<p class="gg-booking-filter-menu__hint">%s</p>',
			esc_html__( 'Bookings that draw on any of the ticked packages. A guest seat counts under the package that paid for it.', 'gather-grove-booking' )
		);
		echo '</fieldset>';
		echo '</details>';
		echo '</span>';
	}

	/**
	 * The studio's packages for the Package filter, title-sorted: published,
	 * private and draft, because a retired package still has bookings on it
	 * (the Reports package picker lists the same set). Titles are decoded —
	 * get_the_title() texturizes "–" to `&#8211;`, which esc_html() would
	 * print literally.
	 *
	 * @return array<int, string> Package post id → title.
	 */
	private function package_options(): array {
		$out = [];

		

		return $out;
	}

	/**
	 * Export CSV: a submit button INSIDE the GET filter form that posts that
	 * form instead (`formmethod="post"`), so the file follows whatever is set
	 * in the toolbar right now — ticked packages, typed class dates — even
	 * when the studio never clicked Filter. No script needed.
	 *
	 * The button's name/value is the export switch, so only a click on it
	 * asks for a file (a Filter or bulk Apply submit never carries it), and
	 * its own nonce field rides in the form. The same POST also carries the
	 * bulk-action select and the bulk nonce; pending_bulk_action() refuses
	 * any request carrying the export switch, so Export can never run a bulk
	 * action.
	 */
	private function render_export_button(): void {
		wp_nonce_field( self::EXPORT_ACTION, self::EXPORT_NONCE, false );
		printf(
			'<button type="submit" class="button" name="%s" value="1" formmethod="post" formaction="%s">%s</button>',
			esc_attr( self::EXPORT_ACTION ),
			esc_url( add_query_arg( 'page', 'gg-booking-bookings', admin_url( 'admin.php' ) ) ),
			esc_html__( 'Export CSV', 'gather-grove-booking' )
		);
	}

	/**
	 * The query-string form of the active filters — for sort / pager links.
	 * Filters at their default are left
	 * out, so an unfiltered list keeps its plain URL.
	 *
	 * @param array<string, mixed> $filters From {@see filter_values()}.
	 * @return array<string, string|array<int, int>>
	 */
	private static function filter_query_args( array $filters ): array {
		$args = [];
		if ( '' !== $filters['status'] ) {
			$args['status'] = (string) $filters['status'];
		}
		if ( 'all' !== $filters['date_range'] ) {
			$args['date_range'] = (string) $filters['date_range'];
		}
		if ( '' !== $filters['class']['from'] ) {
			$args['class_from'] = (string) $filters['class']['from'];
		}
		if ( '' !== $filters['class']['to'] ) {
			$args['class_to'] = (string) $filters['class']['to'];
		}
		if ( [] !== $filters['package_ids'] ) {
			$args['package'] = $filters['package_ids'];
		}
		if ( '' !== $filters['search'] ) {
			$args['s'] = (string) $filters['search'];
		}

		return $args;
	}

	/**
	 * Counts the bookings matching the filters (the pager's total).
	 *
	 * Every filter is folded into ONE fixed WHERE via bindable flags, and
	 * the count, both data statements in fetch_bookings() spell it
	 * identically (BookingsListQueryShapeTest pins that), so the list, its
	 * pager and the CSV export can never disagree:
	 *
	 * - text filters: `( %s = '' OR … )` — an empty value disables them;
	 * - date bounds: MySQL 8 will not compare a DATETIME with '' even
	 *   behind a true flag, so every datetime is a REAL bound.
	 *   created_at is always compared (filter off = the DB min / max);
	 *   the class date sits behind an INTEGER flag, `( %d = 0 OR … )`,
	 *   because a booking whose session is gone has no start_datetime and
	 *   must still list when the class-date filter is off;
	 * - package: `( %s = '' OR FIND_IN_SET( cp.package_id, %s ) )` over the
	 *   package the seat draws on — its own, or for a Me + Guests seat
	 *   (`payment_method = 'group'`, money on the parent) the parent's.
	 *
	 * The argument lists are spelled out in full so the placeholder count
	 * is auditable.
	 *
	 * @param array<string, mixed> $f From {@see filter_values()}.
	 */
	private function count_bookings( array $f ): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM %i b
			 LEFT JOIN %i s ON s.id = b.session_id
			 LEFT JOIN {$wpdb->posts} p_class ON p_class.ID = s.class_id
			 LEFT JOIN %i gc ON gc.id = b.client_id
			 LEFT JOIN {$wpdb->users} u ON u.ID = gc.user_id
			 LEFT JOIN %i pb ON pb.id = b.parent_booking_id
			 LEFT JOIN %i cp ON cp.id = CASE WHEN b.payment_method = 'group' AND b.parent_booking_id > 0 THEN pb.client_package_id ELSE b.client_package_id END
			 WHERE ( %s = '' OR b.status = %s )
			   AND b.created_at >= %s
			   AND b.created_at < %s
			   AND ( %d = 0 OR ( s.start_datetime >= %s AND s.start_datetime < %s ) )
			   AND ( %s = '' OR FIND_IN_SET( cp.package_id, %s ) > 0 )
			   AND ( %s = '' OR ( u.display_name LIKE %s OR gc.name LIKE %s OR b.guest_name LIKE %s OR b.guest_email LIKE %s ) )",
			[
				DbTables::bookings(),
				DbTables::sessions(),
				DbTables::clients(),
				DbTables::bookings(),
				DbTables::client_packages(),
				$f['status'], $f['status'],
				$f['created_from'],
				$f['created_to'],
				$f['class']['active'], $f['class']['utc_from'], $f['class']['utc_to'],
				$f['package_set'], $f['package_set'],
				$f['like'], $f['like'], $f['like'], $f['like'], $f['like'],
			]
		) );
	}

	/**
	 * The matching bookings, one row per booking, with every column the list
	 * cells and the CSV export read. The list asks for one page; the export
	 * asks for all of them (limit PHP_INT_MAX) and orders them itself.
	 *
	 * The sort direction cannot be bound, so the two directions are two
	 * complete literal statements. Their WHERE is {@see count_bookings()}'s.
	 *
	 * @param array<string, mixed> $f           From {@see filter_values()}.
	 * @param string               $order_alias Table alias of the sort column.
	 * @param string               $order_col   Sort column.
	 * @param bool                 $desc        Sort direction.
	 * @param int                  $limit       Rows to return.
	 * @param int                  $offset      Rows to skip.
	 * @return array<int, object>
	 */
	private function fetch_bookings( array $f, string $order_alias, string $order_col, bool $desc, int $limit, int $offset ): array {
		global $wpdb;

		$released = BookingsExport::RELEASED_STATUSES;

		if ( $desc ) {
			$items = $wpdb->get_results( $wpdb->prepare(
				"SELECT b.id, b.client_id, b.guest_name, b.guest_email, b.guest_phone,
				        b.booking_type, b.amount_paid, b.total_amount, b.payment_status,
				        b.payment_method, b.pay_via, b.client_package_id, b.parent_booking_id,
				        b.status, b.created_at, b.session_id, b.group_size, b.booked_by_user_id,
				        s.start_datetime, s.end_datetime, s.service_id,
				        COALESCE(p_class.post_title, p_service.post_title) AS class_name,
				        s.is_substitute, s.sub_instructor_id,
				        p_instr.post_title AS instructor_name,
				        p_sub.post_title AS sub_instructor_name,
				        p_loc.post_title AS location_name,
				        u.display_name,
				        u.user_email,
				        gc.name AS gg_client_name,
				        gc.email AS gg_client_email,
				        gc.phone AS gg_client_phone,
				        gc.user_id AS wp_user_id,
				        pb.client_id AS parent_client_id,
				        pb.guest_name AS parent_guest_name,
				        pgc.name AS parent_gg_client_name,
				        pu.display_name AS parent_display_name,
				        bu.display_name AS booker_display_name,
				        a.status AS attendance_status,
				        p_pkg.post_title AS package_name,
				        e.purchase_price AS enrollment_price,
				        e.total_sessions AS enrollment_sessions,
				        ( SELECT COUNT(*) FROM %i k WHERE k.parent_booking_id = b.id AND k.status NOT IN ( %s, %s ) ) AS named_live,
				        ( SELECT COUNT(*) FROM %i k2 WHERE k2.parent_booking_id = b.id AND NOT ( k2.status IN ( %s, %s ) AND k2.cancelled_at IS NOT NULL AND b.cancelled_at IS NOT NULL AND k2.cancelled_at < b.cancelled_at ) ) AS named_held
				 FROM %i b
				 LEFT JOIN %i s ON s.id = b.session_id
				 LEFT JOIN {$wpdb->posts} p_class   ON p_class.ID   = s.class_id
				 LEFT JOIN {$wpdb->posts} p_service ON p_service.ID = s.service_id
				 LEFT JOIN {$wpdb->posts} p_instr   ON p_instr.ID   = s.instructor_id
				 LEFT JOIN {$wpdb->posts} p_sub     ON p_sub.ID     = s.sub_instructor_id
				 LEFT JOIN {$wpdb->posts} p_loc     ON p_loc.ID     = s.location_id
				 LEFT JOIN %i gc ON gc.id = b.client_id
				 LEFT JOIN {$wpdb->users} u ON u.ID = gc.user_id
				 LEFT JOIN %i pb ON pb.id = b.parent_booking_id
				 LEFT JOIN %i pgc ON pgc.id = pb.client_id
				 LEFT JOIN {$wpdb->users} pu ON pu.ID = pgc.user_id
				 LEFT JOIN {$wpdb->users} bu ON bu.ID = b.booked_by_user_id
				 LEFT JOIN %i a ON a.booking_id = b.id AND a.session_id = b.session_id
				 LEFT JOIN %i cp ON cp.id = CASE WHEN b.payment_method = 'group' AND b.parent_booking_id > 0 THEN pb.client_package_id ELSE b.client_package_id END
				 LEFT JOIN {$wpdb->posts} p_pkg ON p_pkg.ID = cp.package_id
				 LEFT JOIN %i e ON e.id = b.enrollment_id
				 WHERE ( %s = '' OR b.status = %s )
				   AND b.created_at >= %s
				   AND b.created_at < %s
				   AND ( %d = 0 OR ( s.start_datetime >= %s AND s.start_datetime < %s ) )
				   AND ( %s = '' OR FIND_IN_SET( cp.package_id, %s ) > 0 )
				   AND ( %s = '' OR ( u.display_name LIKE %s OR gc.name LIKE %s OR b.guest_name LIKE %s OR b.guest_email LIKE %s ) )
				 ORDER BY %i.%i DESC
				 LIMIT %d OFFSET %d",
				[
					DbTables::bookings(),
					$released[0], $released[1],
					DbTables::bookings(),
					$released[0], $released[1],
					DbTables::bookings(),
					DbTables::sessions(),
					DbTables::clients(),
					DbTables::bookings(),
					DbTables::clients(),
					DbTables::attendance(),
					DbTables::client_packages(),
					DbTables::enrollments(),
					$f['status'], $f['status'],
					$f['created_from'],
					$f['created_to'],
					$f['class']['active'], $f['class']['utc_from'], $f['class']['utc_to'],
					$f['package_set'], $f['package_set'],
					$f['like'], $f['like'], $f['like'], $f['like'], $f['like'],
					$order_alias, $order_col,
					$limit, $offset,
				]
			) );
		} else {
			$items = $wpdb->get_results( $wpdb->prepare(
				"SELECT b.id, b.client_id, b.guest_name, b.guest_email, b.guest_phone,
				        b.booking_type, b.amount_paid, b.total_amount, b.payment_status,
				        b.payment_method, b.pay_via, b.client_package_id, b.parent_booking_id,
				        b.status, b.created_at, b.session_id, b.group_size, b.booked_by_user_id,
				        s.start_datetime, s.end_datetime, s.service_id,
				        COALESCE(p_class.post_title, p_service.post_title) AS class_name,
				        s.is_substitute, s.sub_instructor_id,
				        p_instr.post_title AS instructor_name,
				        p_sub.post_title AS sub_instructor_name,
				        p_loc.post_title AS location_name,
				        u.display_name,
				        u.user_email,
				        gc.name AS gg_client_name,
				        gc.email AS gg_client_email,
				        gc.phone AS gg_client_phone,
				        gc.user_id AS wp_user_id,
				        pb.client_id AS parent_client_id,
				        pb.guest_name AS parent_guest_name,
				        pgc.name AS parent_gg_client_name,
				        pu.display_name AS parent_display_name,
				        bu.display_name AS booker_display_name,
				        a.status AS attendance_status,
				        p_pkg.post_title AS package_name,
				        e.purchase_price AS enrollment_price,
				        e.total_sessions AS enrollment_sessions,
				        ( SELECT COUNT(*) FROM %i k WHERE k.parent_booking_id = b.id AND k.status NOT IN ( %s, %s ) ) AS named_live,
				        ( SELECT COUNT(*) FROM %i k2 WHERE k2.parent_booking_id = b.id AND NOT ( k2.status IN ( %s, %s ) AND k2.cancelled_at IS NOT NULL AND b.cancelled_at IS NOT NULL AND k2.cancelled_at < b.cancelled_at ) ) AS named_held
				 FROM %i b
				 LEFT JOIN %i s ON s.id = b.session_id
				 LEFT JOIN {$wpdb->posts} p_class   ON p_class.ID   = s.class_id
				 LEFT JOIN {$wpdb->posts} p_service ON p_service.ID = s.service_id
				 LEFT JOIN {$wpdb->posts} p_instr   ON p_instr.ID   = s.instructor_id
				 LEFT JOIN {$wpdb->posts} p_sub     ON p_sub.ID     = s.sub_instructor_id
				 LEFT JOIN {$wpdb->posts} p_loc     ON p_loc.ID     = s.location_id
				 LEFT JOIN %i gc ON gc.id = b.client_id
				 LEFT JOIN {$wpdb->users} u ON u.ID = gc.user_id
				 LEFT JOIN %i pb ON pb.id = b.parent_booking_id
				 LEFT JOIN %i pgc ON pgc.id = pb.client_id
				 LEFT JOIN {$wpdb->users} pu ON pu.ID = pgc.user_id
				 LEFT JOIN {$wpdb->users} bu ON bu.ID = b.booked_by_user_id
				 LEFT JOIN %i a ON a.booking_id = b.id AND a.session_id = b.session_id
				 LEFT JOIN %i cp ON cp.id = CASE WHEN b.payment_method = 'group' AND b.parent_booking_id > 0 THEN pb.client_package_id ELSE b.client_package_id END
				 LEFT JOIN {$wpdb->posts} p_pkg ON p_pkg.ID = cp.package_id
				 LEFT JOIN %i e ON e.id = b.enrollment_id
				 WHERE ( %s = '' OR b.status = %s )
				   AND b.created_at >= %s
				   AND b.created_at < %s
				   AND ( %d = 0 OR ( s.start_datetime >= %s AND s.start_datetime < %s ) )
				   AND ( %s = '' OR FIND_IN_SET( cp.package_id, %s ) > 0 )
				   AND ( %s = '' OR ( u.display_name LIKE %s OR gc.name LIKE %s OR b.guest_name LIKE %s OR b.guest_email LIKE %s ) )
				 ORDER BY %i.%i ASC
				 LIMIT %d OFFSET %d",
				[
					DbTables::bookings(),
					$released[0], $released[1],
					DbTables::bookings(),
					$released[0], $released[1],
					DbTables::bookings(),
					DbTables::sessions(),
					DbTables::clients(),
					DbTables::bookings(),
					DbTables::clients(),
					DbTables::attendance(),
					DbTables::client_packages(),
					DbTables::enrollments(),
					$f['status'], $f['status'],
					$f['created_from'],
					$f['created_to'],
					$f['class']['active'], $f['class']['utc_from'], $f['class']['utc_to'],
					$f['package_set'], $f['package_set'],
					$f['like'], $f['like'], $f['like'], $f['like'], $f['like'],
					$order_alias, $order_col,
					$limit, $offset,
				]
			) );
		}

		return is_array( $items ) ? $items : [];
	}

	/**
	 * Resolves the list filters into flat, bindable values — the ONE
	 * resolver the list, its pager links and the CSV export share.
	 *
	 * Text values are '' when their filter is off, which disables the
	 * matching ( %s = '' OR … ) clause; datetime bounds are always real
	 * (see {@see count_bookings()}). The raw keys ride along for the toolbar
	 * and the filter-carrying URLs / hidden fields.
	 *
	 * @param array<string, mixed> $src Unslashed request values ($_GET for the
	 *                                  list, $_POST for the export).
	 * @return array{status: string, date_range: string, created_from: string, created_to: string,
	 *               search: string, like: string,
	 *               class: array{active: int, from: string, to: string, utc_from: string, utc_to: string},
	 *               package_ids: array<int, int>, package_set: string}
	 */
	private function filter_values( array $src ): array {
		global $wpdb;

		// Status filter.
		$status = is_string( $src['status'] ?? null ) ? sanitize_text_field( $src['status'] ) : '';
		if ( ! in_array( $status, self::ALLOWED_STATUSES, true ) ) {
			$status = '';
		}

		// Date booked → a [ from, to ) pair on b.created_at.
		$date_range = is_string( $src['date_range'] ?? null ) ? sanitize_text_field( $src['date_range'] ) : 'all';
		if ( ! in_array( $date_range, self::ALLOWED_DATE_RANGES, true ) ) {
			$date_range = 'all';
		}

		$tz   = new \DateTimeZone( $this->timezone );
		$from = '';
		$to   = '';
		if ( 'all' !== $date_range ) {
			switch ( $date_range ) {
				case 'today':
					$from = DateTimeHelper::format_for_db( DateTimeHelper::to_utc( new \DateTimeImmutable( 'today', $tz ) ) );
					$to   = DateTimeHelper::format_for_db( DateTimeHelper::to_utc( new \DateTimeImmutable( 'tomorrow', $tz ) ) );
					break;
				case 'this_week':
					$from = DateTimeHelper::format_for_db( DateTimeHelper::to_utc( new \DateTimeImmutable( 'monday this week', $tz ) ) );
					$to   = DateTimeHelper::format_for_db( DateTimeHelper::to_utc( new \DateTimeImmutable( 'monday next week', $tz ) ) );
					break;
				case 'this_month':
					$from = DateTimeHelper::format_for_db( DateTimeHelper::to_utc( new \DateTimeImmutable( 'first day of this month midnight', $tz ) ) );
					$to   = DateTimeHelper::format_for_db( DateTimeHelper::to_utc( new \DateTimeImmutable( 'first day of next month midnight', $tz ) ) );
					break;
			}
		}

		// Class date → a [ from, to ) pair on s.start_datetime, site-local days.
		$class = BookingsExport::class_date_range( $src['class_from'] ?? '', $src['class_to'] ?? '', $tz );

		// Package → the package post ids the seat may draw on.
		$package_ids = BookingsExport::package_ids( $src['package'] ?? null );

		// Search.
		$search = is_string( $src['s'] ?? null ) ? sanitize_text_field( $src['s'] ) : '';
		$like   = '' !== $search ? '%' . $wpdb->esc_like( $search ) . '%' : '';

		return [
			'status'       => $status,
			'date_range'   => $date_range,
			'created_from' => DateTimeHelper::db_lower_bound( $from ),
			'created_to'   => DateTimeHelper::db_upper_bound( $to ),
			'search'       => $search,
			'like'         => $like,
			'class'        => $class,
			'package_ids'  => $package_ids,
			'package_set'  => implode( ',', $package_ids ),
		];
	}

	// ── CSV export ───────────────────────────────────────────────────────────

	/**
	 * Export CSV's entry point, on admin_init. Runs before any output so the
	 * download's headers can be sent. Routing values are read first; the
	 * nonce and the capability are checked before any filter is read.
	 */
	public function maybe_stream_export(): void {
		// phpcs:disable WordPress.Security.NonceVerification -- routing only; the nonce is verified below, before anything is read or sent.
		if ( 'gg-booking-bookings' !== sanitize_key( wp_unslash( $_GET['page'] ?? '' ) ) ) {
			return;
		}
		if ( empty( $_POST[ self::EXPORT_ACTION ] ) ) {
			return;
		}
		// phpcs:enable WordPress.Security.NonceVerification

		check_admin_referer( self::EXPORT_ACTION, self::EXPORT_NONCE );

		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_die( esc_html__( 'You do not have permission to export bookings.', 'gather-grove-booking' ), 403 );
		}

		$this->load_formats();

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised key by key in filter_values().
		$filters = $this->filter_values( wp_unslash( $_POST ) );

		$this->stream_export( $filters );
	}

	/**
	 * Streams every booking matching the filters — all pages — as CSV, one
	 * row per person attending (BookingsExport::rows_for()), ordered by class
	 * start, then attendee name. Terminates the request (Csv::stream exits).
	 *
	 * @param array<string, mixed> $filters From {@see filter_values()}.
	 */
	private function stream_export( array $filters ): void {
		$items = $this->fetch_bookings( $filters, 's', 'start_datetime', false, PHP_INT_MAX, 0 );

		// One package lookup for the whole file (the Payment column reads it).
		BookingAmountDisplay::prime_rows( $items );
		self::flag_staff_bookers( $items );

		$items = BookingsExport::sort( $items );
		$ctx   = [
			'timezone'    => $this->timezone,
			'date_format' => $this->date_format,
			'time_format' => $this->time_format,
		];

		$people = 0;
		foreach ( $items as $item ) {
			$people += BookingsExport::people( $item );
		}

		Logger::info( 'Bookings exported to CSV.', [
			'bookings' => count( $items ),
			'rows'     => $people,
			'actor'    => get_current_user_id(),
		] );

		$rows = static function () use ( $items, $ctx ): \Generator {
			foreach ( $items as $item ) {
				foreach ( BookingsExport::rows_for( $item, $ctx ) as $row ) {
					yield $row;
				}
			}
		};

		Csv::stream(
			BookingsExport::filename(
				sanitize_title( (string) get_bloginfo( 'name' ) ),
				(string) $filters['class']['from'],
				(string) $filters['class']['to'],
				DateTimeHelper::site_local_date()
			),
			BookingsExport::header(),
			$rows(),
			// UTF-8 BOM: studios open this in Excel, which garbles "—" and
			// accented names in a BOM-less UTF-8 file.
			true
		);
	}

	/**
	 * Marks rows booked by a member of staff, so "Booked by" names the payer
	 * rather than the desk (a walk-in booked by Front Desk is the client's
	 * own booking). One user-cache fill for the whole file.
	 *
	 * @param array<int, object> $items List rows (mutated: ->booker_is_staff).
	 */
	private static function flag_staff_bookers( array $items ): void {
		$ids = [];
		foreach ( $items as $item ) {
			$id = (int) ( $item->booked_by_user_id ?? 0 );
			if ( $id > 0 ) {
				$ids[ $id ] = $id;
			}
		}
		if ( [] === $ids ) {
			return;
		}
		if ( function_exists( 'cache_users' ) ) {
			cache_users( array_values( $ids ) );
		}

		$staff = [];
		foreach ( $ids as $id ) {
			$staff[ $id ] = user_can( $id, 'gg_manage_bookings' ) || user_can( $id, Capabilities::WORK_FRONT_DESK );
		}

		foreach ( $items as $item ) {
			$id                    = (int) ( $item->booked_by_user_id ?? 0 );
			$item->booker_is_staff = $id > 0 && ! empty( $staff[ $id ] );
		}
	}

	// ── List cells ───────────────────────────────────────────────────────────

	/**
	 * One booking row.
	 *
	 * @param object $item Booking row from query_bookings().
	 */
	private function render_row( object $item ): void {
		$id = absint( $item->id );

		echo '<tr>';

		Ui::row_check(
			'booking[]',
			$id,
			sprintf(
				/* translators: %d: booking ID */
				__( 'Select booking #%d', 'gather-grove-booking' ),
				$id
			)
		);

		echo '<td class="gg-booking-table__primary">' . esc_html( '#' . $id ) . '</td>';

		echo '<td>';
		$this->client_cell( $item );
		echo '</td>';

		echo '<td>';
		$this->class_session_cell( $item );
		echo '</td>';

		echo '<td>';
		$this->badge( $item->booking_type ?? '', 'booking_type' );
		echo '</td>';

		echo '<td>';
		$this->amount_cell( $item );
		echo '</td>';

		echo '<td>';
		$this->badge( BookingAmountDisplay::payment_badge_value( $item ), 'payment_status' );
		echo '</td>';

		// .column-status is what onCancelBooking() in gather-grove-admin.js
		// targets to flip the pill after an inline cancel.
		echo '<td class="column-status">';
		$this->badge( $item->status ?? '' );
		echo '</td>';

		echo '<td>' . esc_html( $this->date_cell( (string) ( $item->created_at ?? '' ) ) ) . '</td>';

		echo '<td>';
		$this->actions_cell( $item );
		echo '</td>';

		echo '</tr>';
	}

	/**
	 * Client name (linked when a WP user backs the row) with the guest email
	 * muted beneath it.
	 */
	private function client_cell( object $item ): void {
		if ( ! empty( $item->client_id ) ) {
			// Prefer the WP display name, fall back to the gg_clients name
			// (login-less household dependents have no WP user), then a stub.
			// BookingsExport::attendee_name() is the one reader (the CSV's too).
			$name = BookingsExport::attendee_name( $item );

			// Link to the client detail page only when a WP user backs the row
			// (the detail view is keyed by user_id); dependents render as text.
			if ( ! empty( $item->wp_user_id ) ) {
				$url = add_query_arg(
					[
						'page'    => 'gg-booking-clients',
						'view'    => 'detail',
						'user_id' => absint( $item->wp_user_id ),
					],
					admin_url( 'admin.php' )
				);
				printf( '<a href="%s">%s</a>', esc_url( $url ), esc_html( $name ) );

				return;
			}

			echo esc_html( $name );

			return;
		}

		// Guest.
		echo '<div class="gg-booking-table__stack">';
		echo '<span>' . esc_html( BookingsExport::attendee_name( $item ) ) . '</span>';
		if ( ! empty( $item->guest_email ) ) {
			Ui::muted( (string) $item->guest_email );
		}
		echo '</div>';
	}

	/**
	 * Class name (linked to the session's attendance screen), the group-size
	 * pill, and the session's local start beneath.
	 */
	private function class_session_cell( object $item ): void {
		$class      = (string) ( $item->class_name ?? '—' );
		$session_id = absint( $item->session_id ?? 0 );

		echo '<div class="gg-booking-table__stack">';
		echo '<span>';

		if ( $session_id > 0 ) {
			$attendance_url = add_query_arg(
				[
					'page'       => 'gg-booking-attendance',
					'session_id' => $session_id,
				],
				admin_url( 'admin.php' )
			);
			printf(
				'<a href="%s" title="%s">%s</a>',
				esc_url( $attendance_url ),
				esc_attr__( 'View attendance for this session', 'gather-grove-booking' ),
				esc_html( $class )
			);
		} else {
			echo esc_html( $class );
		}

		// Group booking marker (v0.7.65, rule 130). Surfaces "× N" next to
		// the class name when this booking covers more than one seat so
		// studios can spot group bookings at a glance. Single-seat
		// bookings render unchanged.
		$group_size = (int) ( $item->group_size ?? 1 );
		if ( $group_size > 1 ) {
			echo ' ';
			Ui::badge(
				'× ' . $group_size,
				'group',
				sprintf(
					/* translators: %d: number of seats this booking covers */
					_n( '%d-seat group booking', '%d-seat group booking', $group_size, 'gather-grove-booking' ),
					$group_size
				)
			);
		}

		echo '</span>';

		if ( ! empty( $item->start_datetime ) ) {
			try {
				$local_dt  = DateTimeHelper::to_local(
					DateTimeHelper::from_db( $item->start_datetime ),
					$this->timezone
				);
				$formatted = DateTimeHelper::wp_format( $local_dt, $this->date_format . ' ' . $this->time_format );
			} catch ( \Exception $e ) {
				$formatted = (string) $item->start_datetime;
			}
			Ui::muted( $formatted );
		}

		echo '</div>';
	}

	/**
	 * The Amount column. Enrollment children, named guest seats and
	 * pack/membership-covered rows all store $0 here — BookingAmountDisplay
	 * labels those; everything else is the amount plus any deposit balance.
	 */
	private function amount_cell( object $item ): void {
		// Enrollment session rows store $0 here (payment is on the
		// parent enrollment); render "Included" + the course total.
		$enrollment_cell = BookingAmountDisplay::enrollment_cell( $item, $this->currency );
		if ( null !== $enrollment_cell ) {
			echo wp_kses( $enrollment_cell, self::AMOUNT_CELL_KSES );

			return;
		}

		// Named guest seats (Me + Guests) also store $0 — the payment
		// lives on the buyer's parent booking.
		$guest_cell = BookingAmountDisplay::guest_seat_cell( $item );
		if ( null !== $guest_cell ) {
			echo wp_kses( $guest_cell, self::AMOUNT_CELL_KSES );

			return;
		}

		// Membership / class-pack covered rows also store $0 (the
		// prepaid package absorbed the cost); label them rather than
		// showing a misleading "$0.00".
		$coverage_cell = BookingAmountDisplay::coverage_cell( $item );
		if ( null !== $coverage_cell ) {
			echo wp_kses( $coverage_cell, self::AMOUNT_CELL_KSES );

			return;
		}

		$paid  = (float) ( $item->amount_paid ?? 0 );
		$total = isset( $item->total_amount ) && null !== $item->total_amount
			? (float) $item->total_amount
			: null;

		// Pay at the door (#254): nothing has been paid, so "$0.00 … due (of
		// $X)" would read as a deposit. Say what it is. The same
		// .gg-booking-balance-due hook lets the settle JS drop it on success.
		if ( PayAtDoor::is_owed( $item ) && null !== $total && $total > $paid ) {
			printf(
				'<span class="gg-booking-balance-due">%s</span>',
				esc_html( PayAtDoor::due_label( $item, CurrencyHelper::format( $total - $paid, $this->currency ) ) )
			);

			return;
		}

		// Book + Send Invoice (1.187.0): nothing is paid until the invoice is
		// — say so rather than "$0.00 … due (of $X)", which reads as a deposit.
		if ( 'invoice' === (string) ( $item->payment_method ?? '' )
			&& 'pending' === (string) ( $item->payment_status ?? '' )
			&& null !== $total && $total > $paid
		) {
			printf(
				'<span class="gg-booking-balance-due">%s</span>',
				esc_html( sprintf(
					/* translators: %s: amount owed on the invoice */
					__( '%s due (invoiced)', 'gather-grove-booking' ),
					CurrencyHelper::format( $total - $paid, $this->currency )
				) )
			);

			return;
		}

		echo esc_html( CurrencyHelper::format( $paid, $this->currency ) );

		if ( null !== $total && $total > $paid ) {
			// Deposit booking — surface the outstanding balance inline.
			// .gg-booking-balance-due is removed by onSettleBalance() in
			// gather-grove-admin.js once the balance is marked settled.
			$balance_due = $total - $paid;
			printf(
				'<span class="gg-booking-balance-due">%s</span>',
				esc_html( sprintf(
					/* translators: 1: balance owed, 2: full total */
					__( '%1$s due (of %2$s)', 'gather-grove-booking' ),
					CurrencyHelper::format( $balance_due, $this->currency ),
					CurrencyHelper::format( $total, $this->currency )
				) )
			);
		}
	}

	/**
	 * An upcoming appointment that can still be moved to another time.
	 */
	private static function is_movable_appointment( object $item ): bool {
		return (int) ( $item->service_id ?? 0 ) > 0
			&& in_array( (string) ( $item->status ?? '' ), [ 'confirmed', 'pending_approval' ], true )
			&& (int) ( $item->parent_booking_id ?? 0 ) <= 0
			&& (int) strtotime( (string) ( $item->start_datetime ?? '' ) . ' UTC' ) > time();
	}

	/**
	 * View / Cancel / Mark Settled. Cancel and Mark Settled stay <button>
	 * elements (they trigger JS-driven state changes, not navigation);
	 * .button-link strips the chrome so they read as links.
	 */
	private function actions_cell( object $item ): void {
		$id       = absint( $item->id );
		$view_url = add_query_arg(
			[
				'page'    => 'gg-booking-bookings',
				'view'    => 'detail',
				'booking' => $id,
			],
			admin_url( 'admin.php' )
		);

		$links = sprintf( '<a href="%s">%s</a>', esc_url( $view_url ), esc_html__( 'View', 'gather-grove-booking' ) );

		// Move an appointment (§4.3): the booking's Manage page, which a
		// member of staff uses in staff mode (no cancellation window).
		if ( self::is_movable_appointment( $item ) ) {
			$links .= sprintf(
				'<a href="%s" target="_blank" rel="noopener">%s</a>',
				esc_url( \GatherGrove\Booking\Services\ManageLink::url_for( $id ) ),
				esc_html__( 'Move', 'gather-grove-booking' )
			);
		}

		if ( 'confirmed' === ( $item->status ?? '' ) ) {
			$links .= sprintf(
				'<button type="button" class="button-link button-link-delete gg-booking-cancel-booking" data-booking-id="%d" data-nonce="%s">%s</button>',
				$id,
				esc_attr( wp_create_nonce( 'gather_grove_admin_booking_action' ) ),
				esc_html__( 'Cancel', 'gather-grove-booking' )
			);

			// Deposit booking with outstanding balance — offer Mark Settled.
			$paid  = (float) ( $item->amount_paid ?? 0 );
			$total = isset( $item->total_amount ) && null !== $item->total_amount
				? (float) $item->total_amount
				: null;
			if ( null !== $total && $total > $paid ) {
				$links .= self::settle_buttons_html( $item, $total - $paid );
			}
		}

		Ui::row_actions( $links );
	}

	/**
	 * The settle action(s) for a row with money still owed. A deposit
	 * balance gets Mark Settled; a pay-at-the-door booking (#254) gets one
	 * button per way the money can arrive, so the record says how it was
	 * paid. All of them post to ajax_settle_balance. Public + static so the
	 * Attendance roster renders the same buttons at check-in.
	 */
	public static function settle_buttons_html( object $item, float $due ): string {
		$id    = absint( $item->id );
		$nonce = wp_create_nonce( 'gather_grove_settle_balance' );
		$due   = number_format( $due, 2, '.', '' );

		if ( ! PayAtDoor::is_owed( $item ) ) {
			return sprintf(
				'<button type="button" class="button-link gg-booking-settle-balance" data-booking-id="%d" data-balance-due="%s" data-nonce="%s">%s</button>',
				$id,
				esc_attr( $due ),
				esc_attr( $nonce ),
				esc_html__( 'Mark Settled', 'gather-grove-booking' )
			);
		}

		// Cash and check always; Venmo / Zelle / Other when the studio takes
		// them, with the one the booker chose first (alt payment methods).
		$html = '';
		foreach ( PayAtDoor::settle_methods_for( $item ) as $method ) {
			$html .= sprintf(
				'<button type="button" class="button-link gg-booking-settle-balance" data-booking-id="%d" data-balance-due="%s" data-method="%s" data-nonce="%s">%s</button>',
				$id,
				esc_attr( $due ),
				esc_attr( $method ),
				esc_attr( $nonce ),
				esc_html( PayAtDoor::settle_label( $method ) )
			);
		}

		return $html;
	}

	/**
	 * A UTC DB datetime as a site-local date, or a dash. Plain text; the
	 * caller escapes.
	 */
	private function date_cell( string $utc_datetime ): string {
		if ( '' === $utc_datetime ) {
			return '—';
		}
		try {
			$local_dt = DateTimeHelper::to_local(
				DateTimeHelper::from_db( $utc_datetime ),
				$this->timezone
			);
			return DateTimeHelper::wp_format( $local_dt, $this->date_format );
		} catch ( \Exception $e ) {
			return $utc_datetime;
		}
	}

	/**
	 * Echoes the status pill for a value of the given type.
	 *
	 * @param string $value Status/method slug, e.g. 'confirmed', 'stripe'.
	 * @param string $type  One of 'status', 'payment_status', 'payment_method', 'booking_type'.
	 */
	private function badge( string $value, string $type = 'status' ): void {
		$badge = self::get_badge_config( $value, $type );

		Ui::badge( $badge['label'], $badge['class'] );
	}

	/**
	 * The plain-text label of a pill — what the list shows, for the CSV.
	 *
	 * @param string $value Status/method slug.
	 * @param string $type  One of 'status', 'payment_status', 'payment_method', 'booking_type'.
	 */
	public static function badge_label( string $value, string $type = 'status' ): string {
		return self::get_badge_config( $value, $type )['label'];
	}

	/**
	 * Returns badge config (label + CSS modifier class) for a given value
	 * and type. The class slug always maps to a `.gg-badge--{slug}` rule
	 * defined in assets/admin/css/gather-grove-admin.css — no inline
	 * background/color styles. Slugs use hyphens (CSS convention).
	 *
	 * @param string $value  The status/method value.
	 * @param string $type   One of 'status', 'payment_status', 'payment_method', 'booking_type'.
	 * @return array{label: string, class: string}
	 */
	private static function get_badge_config( string $value, string $type ): array {
		$badges = [
			'status'         => [
				'confirmed'        => [ 'label' => __( 'Confirmed', 'gather-grove-booking' ),        'class' => 'confirmed' ],
				'pending_approval' => [ 'label' => __( 'Pending Approval', 'gather-grove-booking' ), 'class' => 'pending-approval' ],
				'cancelled'        => [ 'label' => __( 'Cancelled', 'gather-grove-booking' ),        'class' => 'cancelled' ],
				'completed'        => [ 'label' => __( 'Completed', 'gather-grove-booking' ),        'class' => 'completed' ],
				'no_show'          => [ 'label' => __( 'No Show', 'gather-grove-booking' ),          'class' => 'no-show' ],
				'late_cancel'      => [ 'label' => __( 'Late Cancel', 'gather-grove-booking' ),      'class' => 'late-cancel' ],
				'attended'         => [ 'label' => __( 'Attended', 'gather-grove-booking' ),         'class' => 'attended' ],
				'waitlisted'       => [ 'label' => __( 'Waitlisted', 'gather-grove-booking' ),       'class' => 'waitlisted' ],
				'scheduled'        => [ 'label' => __( 'Scheduled', 'gather-grove-booking' ),        'class' => 'scheduled' ],
			],
			'payment_status' => [
				'completed'  => [ 'label' => __( 'Paid', 'gather-grove-booking' ),       'class' => 'paid' ],
				'paid'       => [ 'label' => __( 'Paid', 'gather-grove-booking' ),       'class' => 'paid' ],
				'free'       => [ 'label' => __( 'Free', 'gather-grove-booking' ),       'class' => 'free' ],
				'pending'    => [ 'label' => __( 'Pending', 'gather-grove-booking' ),    'class' => 'pending' ],
				'refunded'   => [ 'label' => __( 'Refunded', 'gather-grove-booking' ),   'class' => 'refunded' ],
				'partially_refunded' => [ 'label' => __( 'Partly refunded', 'gather-grove-booking' ), 'class' => 'refunded' ],
				'comp'       => [ 'label' => __( 'Comp', 'gather-grove-booking' ),       'class' => 'comp' ],
				// Funding-source tokens (BookingAmountDisplay::payment_badge_value):
				// covered by a prepaid instrument — deliberately not "Free"/"Paid".
				'pack'       => [ 'label' => __( 'Pack', 'gather-grove-booking' ),       'class' => 'pack' ],
				'membership' => [ 'label' => __( 'Membership', 'gather-grove-booking' ), 'class' => 'membership' ],
				'credit'     => [ 'label' => _x( 'Credit', 'booking covered by a session credit', 'gather-grove-booking' ), 'class' => 'credit' ],
			],
			'payment_method' => [
				'stripe'     => [ 'label' => __( 'Card', 'gather-grove-booking' ),       'class' => 'method-card' ],
				'package'    => [ 'label' => __( 'Package', 'gather-grove-booking' ),    'class' => 'method-package' ],
				'free'       => [ 'label' => __( 'Free', 'gather-grove-booking' ),       'class' => 'free' ],
				'cash'       => [ 'label' => __( 'Cash', 'gather-grove-booking' ),       'class' => 'method-cash' ],
				'comp'       => [ 'label' => __( 'Comp', 'gather-grove-booking' ),       'class' => 'comp' ],
				'membership' => [ 'label' => __( 'Membership', 'gather-grove-booking' ), 'class' => 'membership' ],
			],
			'booking_type'   => [
				'drop_in'  => [ 'label' => __( 'Drop-in', 'gather-grove-booking' ),  'class' => 'type-dropin' ],
				'package'  => [ 'label' => __( 'Package', 'gather-grove-booking' ),  'class' => 'method-package' ],
				'guest'    => [ 'label' => __( 'Guest', 'gather-grove-booking' ),    'class' => 'type-guest' ],
				'waitlist' => [ 'label' => __( 'Waitlist', 'gather-grove-booking' ), 'class' => 'waitlisted' ],
			],
		];

		$fallback_label = ucwords( str_replace( '_', ' ', $value ) );

		return $badges[ $type ][ $value ] ?? [
			'label' => $fallback_label,
			'class' => 'free', // Generic neutral fallback.
		];
	}

	// ── Private helpers ──────────────────────────────────────────────────────

	/**
	 * Runs an already-authorised bulk action, then redirects. Must be called
	 * before any output.
	 *
	 * Only ever reached from maybe_process_bulk_actions(), which has already
	 * confirmed the action is one of ALLOWED_BULK_ACTIONS and verified both
	 * the nonce and the capability. Re-checked here so the guarantee holds
	 * even if a future caller forgets.
	 */
	private function process_bulk_actions( string $action ): void {
		if ( ! in_array( $action, self::ALLOWED_BULK_ACTIONS, true ) ) {
			return;
		}

		check_admin_referer( 'bulk-bookings' );

		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'gather-grove-booking' ) );
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- array unslashed here, sanitized element-wise via array_map( 'absint' ) below.
		$raw_ids     = isset( $_REQUEST['booking'] ) ? (array) wp_unslash( $_REQUEST['booking'] ) : [];
		$booking_ids = array_filter( array_map( 'absint', $raw_ids ) );

		if ( empty( $booking_ids ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=gg-booking-bookings' ) );
			exit;
		}

		$count = 0;

		switch ( $action ) {
			case 'mark_attended':
				$count = $this->bulk_mark_attended( $booking_ids );
				break;
			case 'approve':
				$count = $this->bulk_approve( $booking_ids );
				break;
			case 'reject':
				$count = $this->bulk_reject( $booking_ids );
				break;
			case 'cancel':
				$count = $this->bulk_cancel( $booking_ids );
				break;
		}

		wp_safe_redirect( add_query_arg( 'updated', $count, admin_url( 'admin.php?page=gg-booking-bookings' ) ) );
		exit;
	}

	/**
	 * Marks a set of bookings as attended.
	 *
	 * @param int[] $booking_ids
	 * @return int Number of rows updated.
	 */
	private function bulk_mark_attended( array $booking_ids ): int {
		global $wpdb;

		$count      = 0;
		$bookings_t = DbTables::bookings();
		$attend_t   = DbTables::attendance();

		foreach ( $booking_ids as $id ) {
			// Rule 156 — must run BEFORE the status write below: reinstating a
			// late cancel keys off `status = 'late_cancel'`, and overwriting it
			// with 'attended' first would strand the released seat.
			\GatherGrove\Booking\Services\AttendanceService::sync_booking_lifecycle(
				(int) $id,
				'attended',
				get_current_user_id()
			);

			// Update booking status to attended.
			$wpdb->update(
				$bookings_t,
				[ 'status' => 'attended' ],
				[ 'id' => $id ],
				[ '%s' ],
				[ '%d' ]
			);

			// Upsert attendance record.
			$existing = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT id, session_id, client_id FROM %i WHERE id = %d",
					$bookings_t,
					$id
				)
			);

			if ( $existing ) {
				$check = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT id FROM %i WHERE booking_id = %d",
						$attend_t,
						$id
					)
				);

				if ( $check ) {
					$wpdb->update(
						$attend_t,
						[
							'status'        => 'attended',
							'checked_in_at' => current_time( 'mysql', true ),
							'checked_in_by' => get_current_user_id(), // Who checked them in (rule 243).
						],
						[ 'booking_id' => $id ],
						[ '%s', '%s', '%d' ],
						[ '%d' ]
					);
					$attendance_id = absint( $check );
				} else {
					$wpdb->insert(
						$attend_t,
						[
							'session_id'    => $existing->session_id,
							'booking_id'    => $id,
							'client_id'     => $existing->client_id,
							'status'        => 'attended',
							'checked_in_at' => current_time( 'mysql', true ),
							'checked_in_by' => get_current_user_id(), // Who checked them in (rule 243).
						],
						[ '%d', '%d', '%d', '%s', '%s', '%d' ]
					);
					$attendance_id = (int) $wpdb->insert_id;
				}

				do_action(
					'gather_grove_attendance_marked_attended',
					$attendance_id,
					(int) $id,
					(int) $existing->session_id,
					$existing->client_id ? (int) $existing->client_id : null
				);

				// Bundle-handshakes §2.3 (THE MOAT) — slash-style bridge event
				// for Courses lesson completion. Per-booking emission inside
				// the bulk loop (one event per attending member) so consumers
				// see the same shape regardless of bulk vs single mark path.
				// Guests + orphaned clients skipped.
				if ( $existing->client_id ) {
					$user_id = (int) $wpdb->get_var( $wpdb->prepare(
						"SELECT user_id FROM %i WHERE id = %d",
						DbTables::clients(),
						(int) $existing->client_id
					) );
					if ( $user_id > 0 ) {
						do_action(
							'gather_grove/booking/attendance_recorded',
							(int) $existing->session_id,
							[ $user_id ]
						);
						// Bundle-handshakes §2.8 activity stream — bulk
						// admin mark, actor is the current admin.
						\GatherGrove\Booking\Services\ActivityEmitter::session_attended(
							$user_id,
							(int) $existing->session_id,
							(int) $id,
							get_current_user_id()
						);
					}
				}
			}

			++$count;
		}

		return $count;
	}

	// ── AJAX handlers ───────────────────────────────────────────────────────

	/**
	 * Registers AJAX hooks for booking actions.
	 * Called from Admin::init() before wp_ajax_* fires.
	 */
	public function register_ajax_hooks(): void {
		add_action( 'wp_ajax_gather_grove_cancel_booking', [ $this, 'ajax_cancel_booking' ] );
		add_action( 'wp_ajax_gather_grove_process_refund', [ $this, 'ajax_process_refund' ] );
		add_action( 'wp_ajax_gather_grove_settle_balance', [ $this, 'ajax_settle_balance' ] );

		// Process list-table bulk actions on admin_init — BEFORE the admin
		// header is output — so the post-action redirect can send headers.
		// (Called from Admin::init(), which runs before admin_init fires.)
		add_action( 'admin_init', [ $this, 'maybe_process_bulk_actions' ] );

		// Export CSV streams on admin_init too — a download must send its
		// headers before the admin header prints.
		add_action( 'admin_init', [ $this, 'maybe_stream_export' ] );
	}

	/**
	 * admin_init entry point for bulk-action processing. Runs on every admin
	 * request, so it bails immediately unless we're on the Bookings list
	 * screen with a recognised bulk action pending.
	 *
	 * Ordering is deliberate and load-bearing: the only request values read
	 * ahead of the nonce are the ones that decide whether this request is even
	 * aimed at us (screen, view, which action). Nothing is acted on and no
	 * state can change until check_admin_referer() and the capability check
	 * below have both passed — so an off-site POST dies here, before any
	 * booking id is read.
	 */
	public function maybe_process_bulk_actions(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- routing only; the nonce is verified below, before anything is acted on.
		if ( 'gg-booking-bookings' !== sanitize_key( wp_unslash( $_GET['page'] ?? '' ) ) ) {
			return;
		}
		// The detail view never carries a bulk action.
		if ( 'detail' === sanitize_key( wp_unslash( $_GET['view'] ?? '' ) ) ) {
			return;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$action = $this->pending_bulk_action();

		if ( '' === $action ) {
			return;
		}

		// Verify the bulk-bookings nonce rendered beside the bulk bar, then
		// the capability. Both precede every remaining request read.
		check_admin_referer( 'bulk-bookings' );

		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'gather-grove-booking' ) );
		}

		$this->process_bulk_actions( $action );
	}

	/**
	 * Returns the recognised bulk action on this request, or '' when there
	 * isn't one. Pure routing — reads the submitted action name and nothing
	 * else, so it is safe to call before the nonce is verified.
	 */
	private function pending_bulk_action(): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- routing only; see maybe_process_bulk_actions().
		$action = sanitize_text_field( wp_unslash( $_REQUEST['action'] ?? '-1' ) );
		if ( '-1' === $action ) {
			$action = sanitize_text_field( wp_unslash( $_REQUEST['action2'] ?? '-1' ) );
		}
		// Export CSV posts the whole filter form, bulk select included: a
		// request asking for the file is never a bulk action.
		$exporting = ! empty( $_REQUEST[ self::EXPORT_ACTION ] );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( $exporting ) {
			return '';
		}

		return in_array( $action, self::ALLOWED_BULK_ACTIONS, true ) ? $action : '';
	}

	/**
	 * AJAX: mark an outstanding deposit-booking balance as settled
	 * (Appointments Stage 3.D). Bumps amount_paid up to total_amount and
	 * logs an offline_payment transaction. Used when the studio collects
	 * the remaining balance via cash / saved card / other means outside
	 * of Stripe.
	 *
	 * Expected POST params: nonce, booking_id.
	 */
	public function ajax_settle_balance(): void {
		if ( ! wp_verify_nonce(
			sanitize_text_field( wp_unslash( $_POST['nonce'] ?? '' ) ),
			'gather_grove_settle_balance'
		) ) {
			wp_send_json_error( [ 'message' => __( 'Security check failed.', 'gather-grove-booking' ) ], 403 );
		}

		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ], 403 );
		}

		$booking_id = absint( $_POST['booking_id'] ?? 0 );
		if ( $booking_id <= 0 ) {
			wp_send_json_error( [ 'message' => __( 'Invalid booking ID.', 'gather-grove-booking' ) ], 400 );
		}

		$settled = PayAtDoor::settle( $booking_id, sanitize_text_field( wp_unslash( $_POST['method'] ?? '' ) ) );
		if ( empty( $settled['ok'] ) ) {
			wp_send_json_error( [ 'message' => (string) $settled['message'] ], (int) $settled['status'] );
		}
		$at_door = (bool) $settled['at_door'];
		$total   = (float) $settled['total'];
		$balance = (float) $settled['balance'];

		wp_send_json_success( [
			'message'         => $at_door
				? __( 'Marked paid.', 'gather-grove-booking' )
				: __( 'Balance marked settled.', 'gather-grove-booking' ),
			'payment_label'   => $at_door ? __( 'Paid', 'gather-grove-booking' ) : '',
			'amount_label'    => $at_door
				? CurrencyHelper::format( $total, (string) SettingsManager::get( 'general.currency', 'USD' ) )
				: '',
			'booking_id'      => $booking_id,
			'balance_settled' => number_format( $balance, 2, '.', '' ),
		] );
	}

	/**
	 * AJAX: cancel a single confirmed booking.
	 *
	 * Expected POST params: nonce, booking_id, reason (optional).
	 */
	public function ajax_cancel_booking(): void {
		if ( ! wp_verify_nonce(
			sanitize_text_field( wp_unslash( $_POST['nonce'] ?? '' ) ),
			'gather_grove_admin_booking_action'
		) ) {
			wp_send_json_error( [ 'message' => __( 'Security check failed.', 'gather-grove-booking' ) ], 403 );
		}

		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ], 403 );
		}

		$booking_id = absint( $_POST['booking_id'] ?? 0 );
		$reason     = sanitize_text_field( wp_unslash( $_POST['reason'] ?? '' ) );

		if ( $booking_id <= 0 ) {
			wp_send_json_error( [ 'message' => __( 'Invalid booking ID.', 'gather-grove-booking' ) ], 400 );
		}

		$service = new \GatherGrove\Booking\Services\BookingService();
		$result  = $service->cancel_booking( $booking_id, $reason, get_current_user_id() );

		if ( $result ) {
			wp_send_json_success( [
				'message'    => __( 'Booking cancelled successfully.', 'gather-grove-booking' ),
				'booking_id' => $booking_id,
			] );
		} else {
			wp_send_json_error( [
				'message' => __( 'Could not cancel booking. It may already be cancelled.', 'gather-grove-booking' ),
			] );
		}
	}

	/**
	 * AJAX: process a refund for a booking.
	 *
	 * Verifies nonce + capability, loads the booking and its transaction,
	 * calls Stripe when applicable, updates DB records, logs the refund
	 * transaction, returns the package session if applicable, and sends
	 * a confirmation email.
	 */
	public function ajax_process_refund(): void {
		global $wpdb;

		check_ajax_referer( 'gather_grove_process_refund', 'nonce' );

		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ] );
		}

		$booking_id    = absint( $_POST['booking_id'] ?? 0 );
		$reason        = sanitize_text_field( wp_unslash( $_POST['reason'] ?? 'requested_by_customer' ) );
		$keep_in_class = ! empty( $_POST['keep_in_class'] ) && '0' !== sanitize_text_field( wp_unslash( $_POST['keep_in_class'] ) );

		// Stage 2.C: refund destination — 'stripe' (default, existing
		// behavior) or 'balance' (credit the client's studio_credit_balance
		// instead of touching the original payment method). Anything else
		// falls back to 'stripe' for safety.
		$refund_destination = sanitize_key( (string) ( $_POST['refund_destination'] ?? 'stripe' ) );
		if ( ! in_array( $refund_destination, [ 'stripe', 'balance' ], true ) ) {
			$refund_destination = 'stripe';
		}

		if ( ! $booking_id ) {
			wp_send_json_error( [ 'message' => __( 'Invalid booking.', 'gather-grove-booking' ) ] );
		}

		// LEFT JOINs + COALESCE so the lookup works for both class-bound
		// and service-bound bookings (rule 127). Pre-3.D the INNER JOIN on
		// posts via s.class_id silently dropped appointment bookings,
		// blocking their refunds entirely.
		$booking = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT b.*,
				        COALESCE(p_class.post_title, p_service.post_title) AS class_name,
				        s.start_datetime,
				        gc.user_id     AS wp_user_id
				 FROM %i b
				 INNER JOIN %i s ON b.session_id = s.id
				 LEFT JOIN {$wpdb->posts} p_class   ON p_class.ID   = s.class_id
				 LEFT JOIN {$wpdb->posts} p_service ON p_service.ID = s.service_id
				 LEFT JOIN %i gc ON gc.id = b.client_id
				 WHERE b.id = %d",
				DbTables::bookings(),
				DbTables::sessions(),
				DbTables::clients(),
				$booking_id
			)
		);

		if ( ! $booking ) {
			wp_send_json_error( [ 'message' => __( 'Booking not found.', 'gather-grove-booking' ) ] );
		}

		if ( 'refunded' === $booking->payment_status ) {
			wp_send_json_error( [ 'message' => __( 'This booking has already been refunded.', 'gather-grove-booking' ) ] );
		}

		// Split payment (rule 85): the booking was settled by a balance debit
		// (gift-card / studio credit) PLUS a card charge for the remainder. A
		// refund returns each portion whence it came — the card to the card, the
		// balance to studio credit — so the refund_destination toggle doesn't
		// apply. transaction_id holds the card PaymentIntent.
		$is_split_booking = ( 'balance_and_card' === $booking->payment_method );

		$stripe_id = '';
		if ( ( 'stripe' === $booking->payment_method || $is_split_booking ) && ! empty( $booking->transaction_id ) ) {
			$stripe_id = $booking->transaction_id;
		}

		$transaction = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i
				 WHERE booking_id = %d
				 AND status = 'completed'
				 ORDER BY created_at DESC
				 LIMIT 1",
				DbTables::transactions(),
				$booking_id
			)
		);

		$refund_amount = $transaction ? (float) $transaction->amount : 0.0;

		// A seat added to a booking later (rule 182) shares ONE card charge
		// with the other seats added with it, and was paid by the booking's
		// holder, not the person in the seat. Refund only this seat's share
		// (never the whole charge), and credit the payer.
		$is_added_seat = (int) ( $booking->parent_booking_id ?? 0 ) > 0
			&& in_array( (string) $booking->payment_method, [ 'stripe', 'balance' ], true );
		$payer_id      = $is_added_seat && $transaction && (int) $transaction->client_id > 0
			? (int) $transaction->client_id
			: (int) $booking->client_id;

		// A booking settled from studio credit has no card to refund to (audit
		// B12): with the default 'stripe' destination nothing would move and
		// the client would still be told they were refunded. The credit goes
		// back where it came from.
		if ( 'balance' === (string) $booking->payment_method ) {
			$refund_destination = 'balance';
		}

		// Whether any value actually moved — a card refund, a balance credit,
		// or a pack seat returned. Nothing moved means nothing to record and
		// nobody to email (audit B12).
		$money_moved = false;

		// A split booking has TWO completed transactions — the non-revenue
		// balance_debit and the card booking_payment — so "most recent" is
		// nondeterministic. Pin the refund to the CARD booking_payment row so the
		// amount and the 'refunded' flip below target it (never the $50 balance
		// row against a $5 card charge). The balance portion is credited back
		// separately inside the split branch.
		if ( $is_split_booking ) {
			$card_txn = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM %i
					 WHERE booking_id = %d
					 AND type = 'booking_payment'
					 AND status = 'completed'
					 ORDER BY created_at DESC
					 LIMIT 1",
					DbTables::transactions(),
					$booking_id
				)
			);
			if ( $card_txn ) {
				$transaction   = $card_txn;
				$refund_amount = (float) $card_txn->amount;
			}
		}

		$refund_id              = '';
		$balance_credit_id      = 0;
		$balance_credit_amount  = 0.00;
		if ( $refund_amount > 0 ) {
			if ( $is_split_booking ) {
				// The most-recent completed transaction is the booking_payment for
				// the CARD portion (the balance portion logged a non-revenue
				// balance_debit). Refund the card to the card and credit the
				// balance portion (amount_paid minus the card portion) back to
				// studio credit, in one action.
				$card_portion    = $refund_amount;
				$balance_portion = round( (float) $booking->amount_paid - $card_portion, 2 );

				if ( ! empty( $stripe_id ) ) {
					$gateway = new \GatherGrove\Booking\Payments\Gateways\StripeGateway();
					$result  = $gateway->refund( $stripe_id, null, $reason );

					if ( ! $result['success'] ) {
						wp_send_json_error( [ 'message' => $result['error'] ] );
					}

					$refund_id   = $result['refund_id'];
					$money_moved = true;
				}

				// The credit portion goes back from the ledger (1.183.0): to the
				// payer who spent it, and only what is still spent — a cancel
				// may already have returned it.
				if ( $balance_portion > 0 ) {
					$returned = \GatherGrove\Booking\Services\BalanceService::return_booking_credit(
						$booking_id,
						sprintf(
							/* translators: %s: class name */
							__( 'Refund credit (split payment): %s', 'gather-grove-booking' ),
							$booking->class_name
						)
					);
					if ( $returned['amount'] > 0 ) {
						$balance_credit_id     = (int) ( $returned['transaction_ids'][0] ?? 0 );
						$balance_credit_amount = $returned['amount'];
						$money_moved           = true;
					}
				}
			} elseif ( 'balance' === $refund_destination
				&& 'balance' === (string) $booking->payment_method
				&& \GatherGrove\Booking\Services\BalanceService::booking_has_credit_ledger( $booking_id )
			) {
				// Paid from studio credit: return exactly what the ledger still
				// shows as spent, to whoever spent it (1.183.0). Zero means a
				// cancel already gave it back — say so rather than pay twice.
				$returned = \GatherGrove\Booking\Services\BalanceService::return_booking_credit(
					$booking_id,
					sprintf(
						/* translators: %s: class name */
						__( 'Refund credit: %s', 'gather-grove-booking' ),
						$booking->class_name
					)
				);
				if ( $returned['amount'] <= 0 ) {
					wp_send_json_error( [
						'message' => __( 'This booking\'s studio credit has already been returned (it was given back when the booking was cancelled).', 'gather-grove-booking' ),
					] );
				}
				$balance_credit_id     = (int) ( $returned['transaction_ids'][0] ?? 0 );
				$balance_credit_amount = $returned['amount'];
				$money_moved           = true;
			} elseif ( 'balance' === $refund_destination ) {
				// Credit the client's studio balance instead of refunding
				// the original payment method. Useful when the studio
				// wants the client to keep the value in-system (faster
				// re-book, avoids Stripe fees on a refund + recharge).
				if ( empty( $booking->client_id ) ) {
					wp_send_json_error( [
						'message' => __( 'Cannot refund to balance: this booking has no linked client account.', 'gather-grove-booking' ),
					] );
				}
				$credit_result = \GatherGrove\Booking\Services\BalanceService::credit(
					$payer_id,
					$refund_amount,
					sprintf(
						/* translators: %s: class name */
						__( 'Refund credit: %s', 'gather-grove-booking' ),
						$booking->class_name
					),
					[ 'booking_id' => $booking_id ]
				);
				if ( 'ok' !== ( $credit_result['status'] ?? '' ) ) {
					wp_send_json_error( [ 'message' => $credit_result['message'] ?? __( 'Could not credit balance.', 'gather-grove-booking' ) ] );
				}
				$balance_credit_id     = (int) $credit_result['transaction_id'];
				$balance_credit_amount = $refund_amount;
				$money_moved           = true;
			} elseif ( ! empty( $stripe_id ) ) {
				$gateway = new \GatherGrove\Booking\Payments\Gateways\StripeGateway();
				$result  = $gateway->refund( $stripe_id, $is_added_seat ? $refund_amount : null, $reason );

				if ( ! $result['success'] ) {
					wp_send_json_error( [ 'message' => $result['error'] ] );
				}

				$refund_id   = $result['refund_id'];
				$money_moved = true;
			}
		}

		// Pack credit restore (audit B14): the seats this booking consumed go
		// back to the pack — ALL of them, not a hard-coded 1. When the booking
		// is also being cancelled below, run_cancellation() restores them
		// itself; only the keep-in-class path restores here.
		// Without packages there is no pack balance to return seats to, so a
		// leftover pack booking moves no money here and the free path falls
		// through to the "nothing was refunded" answer below.
		

		if ( ! $money_moved ) {
			wp_send_json_error( [
				'message' => __( 'Nothing was refunded: this booking has no card charge, balance debit or pack credit to return.', 'gather-grove-booking' ),
			] );
		}

		$wpdb->update(
			DbTables::bookings(),
			[ 'payment_status' => 'refunded' ],
			[ 'id' => $booking_id ],
			[ '%s' ],
			[ '%d' ]
		);

		// A refunded booking hands its promo redemption back (#181) — the
		// code's use is released and the per-client count drops, so the
		// customer can use it again on a rebooking.
		\GatherGrove\Booking\Services\PromoCodeService::release_for_booking( $booking_id );

		if ( $transaction ) {
			$wpdb->update(
				DbTables::transactions(),
				[ 'status' => 'refunded' ],
				[ 'id' => (int) $transaction->id ],
				[ '%s' ],
				[ '%d' ]
			);
		}

		TransactionService::log(
			'refund',
			$payer_id,
			-$refund_amount,
			[
				'booking_id'     => $booking_id,
				'stripe_id'      => $refund_id,
				'payment_method' => $booking->payment_method,
				'status'         => 'completed',
				'description'    => sprintf(
					/* translators: %s: class name */
					__( 'Refund: %s', 'gather-grove-booking' ),
					$booking->class_name
				),
			]
		);


		// Default behavior: also cancel the booking so the seat is released
		// and the waitlist advances. Admin can opt out by ticking "Keep client
		// in class" in the refund prompt. Suppress the cancellation email —
		// the refund email (below) is the single notification for this action.
		$also_cancelled = false;
		if ( ! $keep_in_class && 'confirmed' === ( $booking->status ?? '' ) ) {
			set_transient( 'gather_grove_suppress_cancel_' . $booking_id, 1, 30 );
			$service        = new \GatherGrove\Booking\Services\BookingService();
			$also_cancelled = $service->cancel_booking(
				$booking_id,
				__( 'Cancelled as part of refund.', 'gather-grove-booking' ),
				get_current_user_id()
			);
		}

		// One email for the whole action (rule 157 / 187): the refund notice
		// says where the money went and whether the seat was released — the
		// cancellation email above was suppressed for exactly this reason.
		$card_refund_issued = ! empty( $refund_id );
		$sessions_returned  = 0;
		if ( ! empty( $booking->client_package_id ) && 'package' === (string) $booking->payment_method ) {
			$sessions_returned = max( 1, (int) ( $booking->group_size ?? 1 ) );
		}
		$refund_ctx = \GatherGrove\Booking\Services\AccountNotice::booking_context( $booking_id );
		\GatherGrove\Booking\Services\AccountNotice::refund_issued(
			(int) $booking->client_id,
			[
				'for'           => null !== $refund_ctx
					? trim( $refund_ctx['class_name'] . ' — ' . $refund_ctx['date'], ' —' )
					: (string) $booking->class_name,
				'card'          => $card_refund_issued ? $refund_amount : 0.0,
				'credit'        => $balance_credit_amount,
				'sessions'      => $sessions_returned,
				'seat_released' => $also_cancelled,
				'related_type'  => 'booking',
				'related_id'    => $booking_id,
				'class_id'      => null !== $refund_ctx ? $refund_ctx['class_id'] : 0,
				'to_email'      => null !== $refund_ctx ? $refund_ctx['guest_email'] : '',
			]
		);

		Logger::info( 'Booking refunded', [
			'booking_id'     => $booking_id,
			'amount'         => $refund_amount,
			'refund_id'      => $refund_id,
			'also_cancelled' => $also_cancelled,
		] );

		// Split refunds move money to two places — report both so the studio
		// knows the balance portion was handled, not just the card.
		if ( $is_split_booking && $balance_credit_amount > 0 ) {
			$response_message = sprintf(
				/* translators: 1: card refund amount with currency (e.g. "$40.00"), 2: balance credit amount with currency */
				__( 'Refunded %1$s to card and credited %2$s to account balance.', 'gather-grove-booking' ),
				CurrencyHelper::site( (float) $refund_amount ),
				CurrencyHelper::site( (float) $balance_credit_amount )
			);
			if ( $also_cancelled ) {
				$response_message .= ' ' . __( 'Client removed from class.', 'gather-grove-booking' );
			}
		} else {
			$response_message = $also_cancelled
				? sprintf(
					/* translators: %s: refund amount with currency, e.g. "$40.00" */
					__( 'Refund of %s processed. Client removed from class.', 'gather-grove-booking' ),
					CurrencyHelper::site( (float) $refund_amount )
				)
				: sprintf(
					/* translators: %s: refund amount with currency, e.g. "$40.00" */
					__( 'Refund of %s processed successfully.', 'gather-grove-booking' ),
					CurrencyHelper::site( (float) $refund_amount )
				);
		}

		wp_send_json_success( [ 'message' => $response_message ] );
	}


	// ── Detail view ──────────────────────────────────────────────────────────

	/**
	 * Renders the full detail view for a single booking.
	 *
	 * @param int $booking_id  Row ID in gg_bookings.
	 */
	private function render_booking_detail( int $booking_id ): void {
		global $wpdb;

		$bookings_t   = DbTables::bookings();
		$sessions_t   = DbTables::sessions();
		$clients_t    = DbTables::clients();
		$attendance_t = DbTables::attendance();

		$back_url = admin_url( 'admin.php?page=gg-booking-bookings' );

		$booking = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM %i WHERE id = %d", $bookings_t, $booking_id )
		);

		if ( ! $booking ) {
			Ui::page_open( __( 'Booking Detail', 'gather-grove-booking' ), Ui::page_action( __( 'Back to Bookings', 'gather-grove-booking' ), $back_url ) );
			Ui::banner( __( 'Booking not found.', 'gather-grove-booking' ), 'error' );
			Ui::page_close();
			return;
		}

		// Session with joined display names. COALESCE class/service so
		// service-bound sessions surface their service title in the
		// detail view (rule 127).
		$session = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT s.*,
				        COALESCE(p_class.post_title, p_service.post_title) AS class_name,
				        p_instr.post_title AS instructor_name,
				        p_loc.post_title   AS location_name
				 FROM %i s
				 LEFT JOIN {$wpdb->posts} p_class    ON p_class.ID    = s.class_id
				 LEFT JOIN {$wpdb->posts} p_service  ON p_service.ID  = s.service_id
				 LEFT JOIN {$wpdb->posts} p_instr    ON p_instr.ID    = s.instructor_id
				 LEFT JOIN {$wpdb->posts} p_loc      ON p_loc.ID      = s.location_id
				 WHERE s.id = %d",
				$sessions_t,
				absint( $booking->session_id )
			)
		);

		// Attendance record (may not exist yet).
		$attendance = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE booking_id = %d",
				$attendance_t,
				$booking_id
			)
		);

		// Client WP user + studio profile.
		// gg_bookings.client_id is gg_clients.id — resolve to wp_users via gg_clients.
		$client_user   = null;
		$client_record = null;
		if ( ! empty( $booking->client_id ) ) {
			$client_record = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM %i WHERE id = %d",
					$clients_t,
					absint( $booking->client_id )
				)
			);
			if ( $client_record && ! empty( $client_record->user_id ) ) {
				$client_user = get_userdata( absint( $client_record->user_id ) );
			}
		}

		$timezone    = $this->timezone;
		$date_format = $this->date_format;
		$time_format = $this->time_format;
		$currency    = $this->currency;

		// Session start datetime in local timezone.
		$session_display = '—';
		if ( $session && ! empty( $session->start_datetime ) ) {
			try {
				$session_display = DateTimeHelper::wp_format( DateTimeHelper::to_local(
					DateTimeHelper::from_db( $session->start_datetime ),
					$timezone
				), $date_format . ' ' . $time_format );
			} catch ( \Exception $e ) {
				$session_display = (string) $session->start_datetime;
			}
		}

		// Booking created_at in local timezone.
		$created_display = '—';
		if ( ! empty( $booking->created_at ) ) {
			try {
				$created_display = DateTimeHelper::wp_format( DateTimeHelper::to_local(
					DateTimeHelper::from_db( $booking->created_at ),
					$timezone
				), $date_format . ' ' . $time_format );
			} catch ( \Exception $e ) {
				$created_display = (string) $booking->created_at;
			}
		}

		$att_status = $attendance->status ?? 'registered';
		$att_nonce  = wp_create_nonce( 'gather_grove_admin_attendance_action' );

		Ui::page_open(
			sprintf(
				/* translators: %d: booking ID */
				__( 'Booking #%d', 'gather-grove-booking' ),
				absint( $booking->id )
			),
			Ui::page_action( '← ' . __( 'Back to Bookings', 'gather-grove-booking' ), $back_url, 'gg-booking-back-link' )
			. ( self::is_movable_appointment( (object) [
				'service_id'        => $session->service_id ?? 0,
				'status'            => $booking->status,
				'parent_booking_id' => $booking->parent_booking_id ?? 0,
				'start_datetime'    => $session->start_datetime ?? '',
			] )
				? Ui::page_action( __( 'Move to another time', 'gather-grove-booking' ), \GatherGrove\Booking\Services\ManageLink::url_for( absint( $booking->id ) ) )
				: '' )
		);

		// Two-column grid: Booking + Session details. Layout lives in CSS
		// (.gg-booking-detail-grid) so studios who restyle space/gap tokens
		// see the cascade.
		echo '<div class="gg-booking-detail-grid">';

		// Left: Booking Details.
		Ui::card_open( __( 'Booking Details', 'gather-grove-booking' ) );
		echo '<table class="form-table">';

		$this->detail_row( __( 'Booking ID', 'gather-grove-booking' ), '#' . absint( $booking->id ) );

		$this->detail_row_open( __( 'Status', 'gather-grove-booking' ) );
		$this->badge( $booking->status ?? '' );
		$this->detail_row_close();

		$this->detail_row_open( __( 'Booking Type', 'gather-grove-booking' ) );
		$this->badge( $booking->booking_type ?? '', 'booking_type' );
		$this->detail_row_close();

		// Group booking row (v0.7.65, rule 130) — only shown when this
		// booking covers more than one seat so single-seat bookings keep
		// their tidy layout.
		$detail_group_size = (int) ( $booking->group_size ?? 1 );
		if ( $detail_group_size > 1 ) {
			$this->detail_row(
				__( 'Seats', 'gather-grove-booking' ),
				sprintf(
					/* translators: %d: number of seats this booking covers */
					_n( '%d seat in one booking', '%d seats in one booking', $detail_group_size, 'gather-grove-booking' ),
					$detail_group_size
				)
			);
		}

		// An unsettled booking — invoiced, due at the door, or a deposit with
		// a balance — leads with what is still owed. "Amount Paid $0.00" on an
		// invoiced booking read as free (1.187.0).
		$detail_paid    = (float) ( $booking->amount_paid ?? 0 );
		$detail_total   = isset( $booking->total_amount ) && null !== $booking->total_amount
			? (float) $booking->total_amount
			: null;
		$detail_settled = ! in_array( (string) ( $booking->payment_status ?? '' ), [ 'pending', PayAtDoor::STATUS ], true );

		// Where returned money went (card / studio credit), for a refunded booking.
		$detail_returned = in_array( (string) ( $booking->payment_status ?? '' ), [ 'refunded', 'partially_refunded' ], true )
			? \GatherGrove\Booking\Services\CancellationRefund::returned_split( (int) $booking->id )
			: [ 'card' => 0.0, 'credit' => 0.0 ];

		if ( ! $detail_settled && null !== $detail_total && $detail_total > $detail_paid ) {
			$this->detail_row_open( __( 'Amount Due', 'gather-grove-booking' ) );
			echo esc_html( CurrencyHelper::format( $detail_total - $detail_paid, $currency ) ) . ' ';
			$this->badge( BookingAmountDisplay::payment_badge_value( $booking ), 'payment_status' );
			$this->detail_row_close();

			if ( $detail_paid > 0 ) {
				$this->detail_row(
					__( 'Amount Paid', 'gather-grove-booking' ),
					CurrencyHelper::format( $detail_paid, $currency )
				);
			}
		} else {
			$this->detail_row_open( __( 'Amount Paid', 'gather-grove-booking' ) );
			echo esc_html( CurrencyHelper::format( $detail_paid, $currency ) ) . ' ';
			if ( $detail_returned['credit'] > 0 && $detail_returned['card'] <= 0 ) {
				// All of it went back as studio credit: "Refunded" next to a
				// card payment read as a card refund.
				Ui::badge( __( 'Returned as credit', 'gather-grove-booking' ), 'refunded' );
			} else {
				$this->badge( BookingAmountDisplay::payment_badge_value( $booking ), 'payment_status' );
			}
			$this->detail_row_close();
		}

		$this->detail_row_open( __( 'Payment Method', 'gather-grove-booking' ) );
		$this->badge( $booking->payment_method ?? '', 'payment_method' );
		$this->detail_row_close();

		if ( ! empty( $booking->transaction_id ) ) {
			$this->detail_row( __( 'Transaction ID', 'gather-grove-booking' ), (string) $booking->transaction_id );
		}

		$can_refund = ! empty( $booking->id )
			&& ! in_array( $booking->payment_status ?? '', [ 'refunded', 'free' ], true )
			&& (
				// Studio credit and credit + card are refundable too: the
				// handler returns the credit from the ledger (1.183.0), #257.
				in_array( $booking->payment_method ?? '', [ 'stripe', 'balance', 'balance_and_card' ], true )
				|| ! empty( $booking->client_package_id )
			);

		if ( $can_refund ) {
			// Deposit hint (rule 127 / Stage 3.D). For deposit bookings,
			// amount_paid is the deposit; the remainder was never charged
			// so there's nothing to refund there. Surface this in the
			// modal so admins don't think the refund is short.
			$booking_paid     = (float) ( $booking->amount_paid ?? 0 );
			$booking_total    = isset( $booking->total_amount ) && null !== $booking->total_amount
				? (float) $booking->total_amount
				: null;
			$booking_currency = (string) ( $booking->currency ?? SettingsManager::get( 'general.currency', 'USD' ) );

			$this->detail_row_open( __( 'Refund', 'gather-grove-booking' ) );
			printf(
				'<button type="button" class="button gg-button-primary gg-booking-refund-btn" data-booking-id="%s" data-amount-paid="%s" data-total-amount="%s" data-currency="%s" data-nonce="%s">%s</button>',
				esc_attr( (string) $booking->id ),
				esc_attr( number_format( $booking_paid, 2, '.', '' ) ),
				null === $booking_total ? '' : esc_attr( number_format( $booking_total, 2, '.', '' ) ),
				esc_attr( $booking_currency ),
				esc_attr( wp_create_nonce( 'gather_grove_process_refund' ) ),
				esc_html__( 'Issue Refund', 'gather-grove-booking' )
			);
			echo '<span class="gg-booking-refund-feedback"></span>';
			$this->detail_row_close();
		}

		if ( $detail_returned['card'] > 0 || $detail_returned['credit'] > 0 ) {
			// Say where the money went, not just "Refunded".
			$this->detail_row_open( __( 'Refund', 'gather-grove-booking' ) );
			$parts = [];
			if ( $detail_returned['credit'] > 0 ) {
				$parts[] = sprintf(
					/* translators: %s: amount returned as studio credit */
					__( 'Returned as studio credit: %s', 'gather-grove-booking' ),
					CurrencyHelper::format( $detail_returned['credit'], $currency )
				);
			}
			if ( $detail_returned['card'] > 0 ) {
				$parts[] = sprintf(
					/* translators: %s: amount refunded to the card */
					__( 'Refunded to card: %s', 'gather-grove-booking' ),
					CurrencyHelper::format( $detail_returned['card'], $currency )
				);
			}
			echo esc_html( implode( ' · ', $parts ) );
			$this->detail_row_close();
		} elseif ( 'refunded' === ( $booking->payment_status ?? '' ) ) {
			$this->detail_row_open( __( 'Refund', 'gather-grove-booking' ) );
			Ui::badge( __( 'Refunded', 'gather-grove-booking' ), 'refunded' );
			$this->detail_row_close();
		}

		$this->detail_row( __( 'Date Booked', 'gather-grove-booking' ), $created_display );

		if ( ! empty( $booking->notes ) ) {
			$this->detail_row( __( 'Notes', 'gather-grove-booking' ), (string) $booking->notes );
		}

		if ( 'cancelled' === ( $booking->status ?? '' ) && ! empty( $booking->cancellation_reason ) ) {
			$this->detail_row( __( 'Cancellation Reason', 'gather-grove-booking' ), (string) $booking->cancellation_reason );
		}

		echo '</table>';
		Ui::card_close();

		// Right: Session Details.
		Ui::card_open( __( 'Session Details', 'gather-grove-booking' ) );
		echo '<table class="form-table">';

		$this->detail_row( __( 'Class', 'gather-grove-booking' ), (string) ( $session->class_name ?? '—' ) );
		$this->detail_row( __( 'Date & Time', 'gather-grove-booking' ), $session_display );
		$this->detail_row( __( 'Instructor', 'gather-grove-booking' ), (string) ( $session->instructor_name ?? '—' ) );
		$this->detail_row( __( 'Location', 'gather-grove-booking' ), (string) ( $session->location_name ?? '—' ) );

		$this->detail_row_open( __( 'Session Status', 'gather-grove-booking' ) );
		if ( $session ) {
			$this->badge( $session->status ?? '' );
		} else {
			echo '—';
		}
		$this->detail_row_close();

		echo '</table>';
		Ui::card_close();

		echo '</div>'; // .gg-booking-detail-grid

		// Add seats (rule 182, staff mode) — a top-level confirmed class booking.
		if ( empty( $booking->parent_booking_id ) && 'confirmed' === (string) ( $booking->status ?? '' ) ) {
			$this->render_add_seats_card( (int) $booking->id );
		}

		// Client Details.
		Ui::card_open( __( 'Client Details', 'gather-grove-booking' ) );
		echo '<table class="form-table">';

		if ( $client_user || $client_record ) {
			$this->detail_row( __( 'Name', 'gather-grove-booking' ), (string) ( $client_user ? $client_user->display_name : ( $client_record->name ?: '—' ) ) );
			$this->detail_row( __( 'Email', 'gather-grove-booking' ), (string) ( $client_user ? $client_user->user_email : ( $client_record->email ?: '—' ) ) );
			if ( $client_record && ! empty( $client_record->phone ) ) {
				$this->detail_row( __( 'Phone', 'gather-grove-booking' ), (string) $client_record->phone );
			}
		} else {
			$this->detail_row( __( 'Name', 'gather-grove-booking' ), (string) ( $booking->guest_name ?: '—' ) );
			$this->detail_row( __( 'Email', 'gather-grove-booking' ), (string) ( $booking->guest_email ?: '—' ) );
			if ( ! empty( $booking->guest_phone ) ) {
				$this->detail_row( __( 'Phone', 'gather-grove-booking' ), (string) $booking->guest_phone );
			}
		}

		echo '</table>';
		Ui::card_close();

		// Attendance. The card carries .gg-booking-detail-section because
		// the Update Attendance handler in gather-grove-admin.js scopes its
		// badge + check-in refresh to btn.closest('.gg-booking-detail-section').
		Ui::card_open( __( 'Attendance', 'gather-grove-booking' ), '', '', 'gg-booking-detail-section' );
		echo '<table class="form-table">';

		$this->detail_row_open( __( 'Status', 'gather-grove-booking' ) );
		// Hand-rendered pill: the JS handler swaps this element's className
		// wholesale ('gg-badge gg-booking-attendance-status gg-badge--…'), so
		// the hook class has to live on the pill itself.
		printf(
			'<span class="gg-badge gg-booking-attendance-status gg-badge--%s">%s</span>',
			esc_attr( $att_status ),
			esc_html( ucwords( str_replace( '_', ' ', $att_status ) ) )
		);
		$this->detail_row_close();

		if ( $attendance && ! empty( $attendance->checked_in_at ) ) {
			try {
				$checkin_display = DateTimeHelper::wp_format( DateTimeHelper::to_local(
					DateTimeHelper::from_db( $attendance->checked_in_at ),
					$timezone
				), $time_format );
			} catch ( \Exception $e ) {
				$checkin_display = (string) $attendance->checked_in_at;
			}

			$this->detail_row_open( __( 'Checked In At', 'gather-grove-booking' ) );
			printf( '<span class="gg-booking-checkin-time">%s</span>', esc_html( $checkin_display ) );
			$this->detail_row_close();
		}

		$this->detail_row_open( __( 'Update Status', 'gather-grove-booking' ) );
		echo '<select id="gg-booking-attendance-status-select" name="attendance_status">';
		foreach ( [
			'registered'  => __( 'Registered', 'gather-grove-booking' ),
			'attended'    => __( 'Attended', 'gather-grove-booking' ),
			'no_show'     => __( 'No Show', 'gather-grove-booking' ),
			'late_cancel' => __( 'Late Cancel', 'gather-grove-booking' ),
			'excused'     => __( 'Excused', 'gather-grove-booking' ),
		] as $value => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $value ),
				selected( $att_status, $value, false ),
				esc_html( $label )
			);
		}
		echo '</select> ';
		printf(
			'<button type="button" class="button gg-button-primary gg-booking-update-attendance" data-booking-id="%d" data-nonce="%s">%s</button>',
			absint( $booking_id ),
			esc_attr( $att_nonce ),
			esc_html__( 'Update Attendance', 'gather-grove-booking' )
		);
		$this->detail_row_close();

		echo '</table>';
		Ui::card_close();

		Ui::page_close();
	}

	/**
	 * The booking detail's "Add seats" card (rule 182): the holder's household
	 * members or named guests, paid from the holder's pack / studio credit /
	 * session credits, comp, or marked paid at the desk. Posts to
	 * AdminAddSeatsAjax (nonce + gg_manage_bookings). When seats cannot be
	 * added it says why instead.
	 */
	private function render_add_seats_card( int $booking_id ): void {
		$offer = \GatherGrove\Booking\Admin\Ajax\AdminAddSeatsAjax::options( $booking_id );

		Ui::card_open( __( 'Add seats', 'gather-grove-booking' ) );
		if ( empty( $offer['ok'] ) ) {
			echo '<p class="description">' . esc_html( (string) ( $offer['message'] ?? '' ) ) . '</p>';
			Ui::card_close();
			return;
		}

		wp_enqueue_script(
			'gather-grove-admin-add-seats',
			GATHER_GROVE_PLUGIN_URL . 'assets/admin/js/admin-add-seats.js',
			[],
			GATHER_GROVE_VERSION,
			true
		);

		$currency = $this->currency;
		printf(
			'<form class="gg-admin-add-seats" data-booking-id="%d" data-nonce="%s" data-max="%d" data-ajax-url="%s" data-unit-price="%s" data-error="%s" data-name-needed="%s">',
			absint( $booking_id ),
			esc_attr( wp_create_nonce( \GatherGrove\Booking\Admin\Ajax\AdminAddSeatsAjax::NONCE ) ),
			(int) $offer['max_add'],
			esc_url( admin_url( 'admin-ajax.php' ) ),
			esc_attr( number_format( (float) $offer['unit_price'], 2, '.', '' ) ),
			esc_attr__( 'The seats could not be added. Please try again.', 'gather-grove-booking' ),
			esc_attr__( 'Each guest needs a name.', 'gather-grove-booking' )
		);

		echo '<p class="description">' . esc_html( sprintf(
			/* translators: 1: seats on the booking, 2: seats that can still be added, 3: price of one seat */
			__( 'This booking has %1$d seat(s). Up to %2$d more can be added (capacity is never exceeded). One seat costs %3$s.', 'gather-grove-booking' ),
			(int) $offer['seats'],
			(int) $offer['max_add'],
			CurrencyHelper::format( (float) $offer['unit_price'], $currency )
		) ) . '</p>';

		echo '<div class="gg-admin-add-seats__rows">';
		echo '<div class="gg-admin-add-seats__row" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:8px;">';
		echo '<select class="gg-admin-add-seats__who" aria-label="' . esc_attr__( 'Who is coming?', 'gather-grove-booking' ) . '">';
		echo '<option value="guest">' . esc_html__( 'A guest', 'gather-grove-booking' ) . '</option>';
		foreach ( (array) $offer['members'] as $member ) {
			printf(
				'<option value="%d"%s>%s</option>',
				(int) $member['client_id'],
				empty( $member['available'] ) ? ' disabled' : '',
				esc_html( (string) $member['name'] . ( empty( $member['available'] ) ? ' — ' . __( 'already booked', 'gather-grove-booking' ) : '' ) )
			);
		}
		echo '</select>';
		echo '<input type="text" class="gg-admin-add-seats__name" placeholder="' . esc_attr__( 'Guest name', 'gather-grove-booking' ) . '" />';
		echo '<input type="email" class="gg-admin-add-seats__email" placeholder="' . esc_attr__( 'Guest email (optional)', 'gather-grove-booking' ) . '" />';
		echo '</div></div>';
		echo '<p><button type="button" class="button gg-admin-add-seats__more">' . esc_html__( 'Add another seat', 'gather-grove-booking' ) . '</button></p>';

		echo '<p><label>' . esc_html__( 'Payment', 'gather-grove-booking' ) . ' <select class="gg-admin-add-seats__method">';
		foreach ( (array) $offer['packs'] as $pack ) {
			printf(
				'<option value="package" data-package-id="%d">%s</option>',
				(int) $pack['client_package_id'],
				esc_html( sprintf(
					/* translators: 1: pack name, 2: sessions left ("unlimited" when none) */
					__( 'Use the client\'s %1$s (%2$s left)', 'gather-grove-booking' ),
					(string) $pack['name'],
					null === $pack['remaining'] ? __( 'unlimited', 'gather-grove-booking' ) : (string) (int) $pack['remaining']
				) )
			);
		}
		if ( (float) $offer['balance'] > 0 ) {
			printf(
				'<option value="balance">%s</option>',
				esc_html( sprintf(
					/* translators: %s: studio credit available */
					__( 'Studio credit (%s available)', 'gather-grove-booking' ),
					CurrencyHelper::format( (float) $offer['balance'], $currency )
				) )
			);
		}
		if ( (int) $offer['session_credits'] > 0 ) {
			printf(
				'<option value="session_credit">%s</option>',
				esc_html( sprintf(
					/* translators: %d: session credits available */
					_n( 'Session credit (%d available)', 'Session credits (%d available)', (int) $offer['session_credits'], 'gather-grove-booking' ),
					(int) $offer['session_credits']
				) )
			);
		}
		if ( (float) $offer['unit_price'] <= 0 ) {
			echo '<option value="free">' . esc_html__( 'No charge', 'gather-grove-booking' ) . '</option>';
		}
		if ( (float) $offer['unit_price'] > 0 && ! empty( $offer['saved_card'] ) ) {
			printf(
				'<option value="saved_card">%s</option>',
				esc_html( sprintf(
					/* translators: %s: card label, e.g. "Visa •• 4242" */
					__( 'Charge the client\'s card on file (%s)', 'gather-grove-booking' ),
					(string) $offer['saved_card']['label']
				) )
			);
		}
		if ( (float) $offer['unit_price'] > 0 && ! empty( $offer['invoice'] ) ) {
			echo '<option value="invoice">' . esc_html__( 'Send the client an invoice (seats held until paid)', 'gather-grove-booking' ) . '</option>';
		}
		echo '<option value="comp">' . esc_html__( 'Comp (no charge)', 'gather-grove-booking' ) . '</option>';
		echo '<option value="cash">' . esc_html__( 'Paid in cash', 'gather-grove-booking' ) . '</option>';
		echo '<option value="check">' . esc_html__( 'Paid by check', 'gather-grove-booking' ) . '</option>';
		echo '<option value="admin_override">' . esc_html__( 'Marked paid (other)', 'gather-grove-booking' ) . '</option>';
		echo '</select></label></p>';

		echo '<p class="gg-admin-add-seats__amount-wrap"><label>' . esc_html__( 'Total collected', 'gather-grove-booking' ) . ' <input type="number" step="0.01" min="0" class="gg-admin-add-seats__amount small-text" /></label></p>';
		echo '<p><label><input type="checkbox" class="gg-admin-add-seats__notify" checked /> ' . esc_html__( 'Email the client a "seats added" confirmation', 'gather-grove-booking' ) . '</label></p>';
		echo '<p><button type="button" class="button button-primary gg-admin-add-seats__submit">' . esc_html__( 'Add seats', 'gather-grove-booking' ) . '</button> <span class="gg-admin-add-seats__feedback" role="status"></span></p>';
		echo '</form>';
		Ui::card_close();
	}

	/**
	 * One label/value row of a detail card's form-table. Plain text value.
	 */
	private function detail_row( string $label, string $value ): void {
		$this->detail_row_open( $label );
		echo esc_html( $value );
		$this->detail_row_close();
	}

	/**
	 * Opens a detail row whose value cell the caller fills. Pair with
	 * {@see detail_row_close()}.
	 */
	private function detail_row_open( string $label ): void {
		printf( '<tr><th scope="row">%s</th><td>', esc_html( $label ) );
	}

	private function detail_row_close(): void {
		echo '</td></tr>';
	}

	/**
	 * Approves a set of pending_approval bookings via ApprovalService.
	 * Skips any booking not currently in pending_approval — counter
	 * reflects successful flips only. Each approve fires the same
	 * downstream actions as a single-booking approve (rule 125):
	 * payment_confirmed → BookingConfirmedEmail, etc.
	 *
	 * @param int[] $booking_ids
	 * @return int Number of bookings successfully approved.
	 */
	private function bulk_approve( array $booking_ids ): int {
		$count   = 0;
		$user_id = (int) get_current_user_id();

		foreach ( $booking_ids as $id ) {
			$result = \GatherGrove\Booking\Services\ApprovalService::approve( $id, $user_id );
			if ( 'ok' === ( $result['status'] ?? '' ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Rejects a set of pending_approval bookings via ApprovalService.
	 * Each reject issues a full Stripe refund (when applicable),
	 * decrements seats_taken, and sends the BookingRejectedEmail to
	 * the client. No reason text is supplied in bulk-action mode —
	 * single-booking rejects via the email link can carry one.
	 *
	 * @param int[] $booking_ids
	 * @return int Number of bookings successfully rejected.
	 */
	private function bulk_reject( array $booking_ids ): int {
		$count   = 0;
		$user_id = (int) get_current_user_id();

		foreach ( $booking_ids as $id ) {
			$result = \GatherGrove\Booking\Services\ApprovalService::reject( $id, $user_id, '' );
			if ( 'ok' === ( $result['status'] ?? '' ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Cancels a set of bookings from the Bookings list bulk action.
	 *
	 * Rule 172: each one goes through BookingService::cancel_booking() — the
	 * same path as the row's Cancel button — so seats, the waitlist, pack
	 * sessions, session credits, studio credit, invoices and card money all
	 * come back (rule 161 / 162). Before 1.201.0 this flipped the status and
	 * the seat count by hand: nothing was returned, and every client was sent
	 * the reason code "bulk_cancel". It is never a late cancel (the studio
	 * chose to cancel; the cancellation window is not applied).
	 *
	 * @param int[] $booking_ids
	 * @return int Number of bookings cancelled.
	 */
	private function bulk_cancel( array $booking_ids ): int {
		$reason  = __( 'Cancelled by the studio', 'gather-grove-booking' );
		$service = new \GatherGrove\Booking\Services\BookingService();
		$count   = 0;

		foreach ( $booking_ids as $id ) {
			// cancel_booking() refuses anything not confirmed / pending_approval.
			if ( $service->cancel_booking( (int) $id, $reason, get_current_user_id() ) ) {
				++$count;
			}
		}

		return $count;
	}
}
