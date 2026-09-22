<?php
/**
 * Gather Grove Bookings admin page.
 *
 * Renders a WP_List_Table for all bookings with status/date/search filters
 * and bulk actions (Mark Attended, Cancel Selected).
 *
 * Slug: gg-booking-bookings
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Pages;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\DemoMode;
use GatherGrove\Booking\Services\TransactionService;
use GatherGrove\Booking\Utilities\BookingAmountDisplay;
use GatherGrove\Booking\Utilities\CurrencyHelper;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\Logger;
use GatherGrove\Booking\Utilities\MailAddress;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

// =============================================================================
// List Table
// =============================================================================

/**
 * WP_List_Table implementation for the bookings list.
 *
 * @internal Used only by BookingsPage.
 */
final class Bookings_List_Table extends \WP_List_Table {

	/** @var string Site timezone identifier. */
	private string $timezone;

	/** @var string Date format from settings. */
	private string $date_format;

	/** @var string Time format from settings. */
	private string $time_format;

	/** @var string Currency code. */
	private string $currency;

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

	public function __construct() {
		parent::__construct( [
			'singular' => 'booking',
			'plural'   => 'bookings',
			'ajax'     => false,
		] );

		$this->timezone    = DateTimeHelper::get_site_timezone();
		$this->date_format = SettingsManager::get( 'general.date_format', get_option( 'date_format', 'F j, Y' ) );
		$this->time_format = SettingsManager::get( 'general.time_format', get_option( 'time_format', 'g:i a' ) );
		$this->currency    = SettingsManager::get( 'general.currency', 'USD' );
	}

	public function get_columns(): array {
		return [
			'cb'             => '<input type="checkbox">',
			'id'             => esc_html__( 'ID', 'gather-grove-booking' ),
			'client'         => esc_html__( 'Client', 'gather-grove-booking' ),
			'class_session'  => esc_html__( 'Class & Session', 'gather-grove-booking' ),
			'booking_type'   => esc_html__( 'Type', 'gather-grove-booking' ),
			'amount_paid'    => esc_html__( 'Amount', 'gather-grove-booking' ),
			'payment_status' => esc_html__( 'Payment', 'gather-grove-booking' ),
			'status'         => esc_html__( 'Status', 'gather-grove-booking' ),
			'created_at'     => esc_html__( 'Date Booked', 'gather-grove-booking' ),
			'actions'        => esc_html__( 'Actions', 'gather-grove-booking' ),
		];
	}

	public function get_sortable_columns(): array {
		return [
			'id'             => [ 'id', false ],
			'amount_paid'    => [ 'amount_paid', false ],
			'payment_status' => [ 'payment_status', false ],
			'status'         => [ 'status', false ],
			'created_at'     => [ 'created_at', true ], // default sort
		];
	}

	public function get_bulk_actions(): array {
		$actions = [
			'approve' => esc_html__( 'Approve Selected', 'gather-grove-booking' ),
			'reject'  => esc_html__( 'Reject Selected (Refund)', 'gather-grove-booking' ),
			'cancel'  => esc_html__( 'Cancel Selected', 'gather-grove-booking' ),
		];

		$actions = array_merge(
			[ 'mark_attended' => esc_html__( 'Mark as Attended', 'gather-grove-booking' ) ],
			$actions
		);

		return $actions;
	}

	/** @param object $item */
	protected function column_cb( $item ): string {
		return sprintf(
			'<input type="checkbox" name="booking[]" value="%d">',
			absint( $item->id )
		);
	}

	/**
	 * @param object $item
	 * @param string $column_name
	 */
	protected function column_default( $item, $column_name ): string {
		switch ( $column_name ) {
			case 'id':
				return '#' . absint( $item->id );

			case 'client':
				return $this->render_client_cell( $item );

			case 'class_session':
				return $this->render_class_session_cell( $item );

			case 'booking_type':
				return wp_kses(
					$this->render_badge( $item->booking_type ?? '', 'booking_type' ),
					[ 'span' => [ 'class' => [], 'style' => [] ] ]
				);

			case 'amount_paid':
				// Enrollment session rows store $0 here (payment is on the
				// parent enrollment); render "Included" + the course total.
				$enrollment_cell = BookingAmountDisplay::enrollment_cell( $item, $this->currency );
				if ( null !== $enrollment_cell ) {
					return $enrollment_cell;
				}
				// Named guest seats (Me + Guests) also store $0 — the payment
				// lives on the buyer's parent booking.
				$guest_cell = BookingAmountDisplay::guest_seat_cell( $item );
				if ( null !== $guest_cell ) {
					return $guest_cell;
				}
				// Membership / class-pack covered rows also store $0 (the
				// prepaid package absorbed the cost); label them rather than
				// showing a misleading "$0.00".
				$coverage_cell = BookingAmountDisplay::coverage_cell( $item );
				if ( null !== $coverage_cell ) {
					return $coverage_cell;
				}
				$paid  = (float) ( $item->amount_paid ?? 0 );
				$total = isset( $item->total_amount ) && null !== $item->total_amount
					? (float) $item->total_amount
					: null;
				$paid_str = esc_html( CurrencyHelper::format( $paid, $this->currency ) );
				if ( null !== $total && $total > $paid ) {
					// Deposit booking — surface the outstanding balance inline.
					$balance_due = $total - $paid;
					return sprintf(
						'%s <span class="gg-booking-balance-due" style="display:block;font-size:11px;color:#854d0e;">%s</span>',
						$paid_str,
						esc_html( sprintf(
							/* translators: 1: balance owed, 2: full total */
							__( '%1$s due (of %2$s)', 'gather-grove-booking' ),
							CurrencyHelper::format( $balance_due, $this->currency ),
							CurrencyHelper::format( $total, $this->currency )
						) )
					);
				}
				return $paid_str;

			case 'payment_status':
				return wp_kses(
					$this->render_badge( BookingAmountDisplay::payment_badge_value( $item ), 'payment_status' ),
					[ 'span' => [ 'class' => [], 'style' => [] ] ]
				);

			case 'status':
				return wp_kses(
					$this->render_badge( $item->status ?? '' ),
					[ 'span' => [ 'class' => [], 'style' => [] ] ]
				);

			case 'created_at':
				return $this->render_datetime( $item->created_at ?? '' );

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

		[ $status, $from, $to, $like ] = $this->filter_values();

		global $wpdb;

		// ORDER BY — whitelisted column name, bound as %i.%i.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$raw_orderby                 = sanitize_key( wp_unslash( $_GET['orderby'] ?? 'created_at' ) );
		[ $order_alias, $order_col ] = self::ALLOWED_ORDERBY[ $raw_orderby ] ?? [ 'b', 'created_at' ];
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$raw_order = strtoupper( sanitize_key( wp_unslash( $_GET['order'] ?? 'desc' ) ) );
		$desc      = 'ASC' !== $raw_order;

		// Every filter is folded into ONE fixed statement via bindable flags:
		// an empty value disables its clause ( %s = '' OR … ). The argument
		// lists are spelled out in full so the placeholder count is auditable.

		// COUNT query for pagination.
		$total_items = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM %i b
			 LEFT JOIN %i s ON s.id = b.session_id
			 LEFT JOIN {$wpdb->posts} p_class ON p_class.ID = s.class_id
			 LEFT JOIN %i gc ON gc.id = b.client_id
			 LEFT JOIN {$wpdb->users} u ON u.ID = gc.user_id
			 WHERE ( %s = '' OR b.status = %s )
			   AND ( %s = '' OR b.created_at >= %s )
			   AND ( %s = '' OR b.created_at < %s )
			   AND ( %s = '' OR ( u.display_name LIKE %s OR gc.name LIKE %s OR b.guest_name LIKE %s OR b.guest_email LIKE %s ) )",
			[
				DbTables::bookings(),
				DbTables::sessions(),
				DbTables::clients(),
				$status, $status,
				$from, $from,
				$to, $to,
				$like, $like, $like, $like, $like,
			]
		) );

		// Data query. The sort direction cannot be bound, so the two
		// directions are two complete literal statements.
		if ( $desc ) {
			$this->items = $wpdb->get_results( $wpdb->prepare(
				"SELECT b.id, b.client_id, b.guest_name, b.guest_email,
				        b.booking_type, b.amount_paid, b.total_amount, b.payment_status,
				        b.payment_method, b.client_package_id, b.parent_booking_id,
				        b.status, b.created_at, b.session_id, b.group_size,
				        s.start_datetime, s.service_id,
				        COALESCE(p_class.post_title, p_service.post_title) AS class_name,
				        u.display_name,
				        gc.name AS gg_client_name,
				        gc.user_id AS wp_user_id,
				        e.purchase_price AS enrollment_price,
				        e.total_sessions AS enrollment_sessions
				 FROM %i b
				 LEFT JOIN %i s ON s.id = b.session_id
				 LEFT JOIN {$wpdb->posts} p_class   ON p_class.ID   = s.class_id
				 LEFT JOIN {$wpdb->posts} p_service ON p_service.ID = s.service_id
				 LEFT JOIN %i gc ON gc.id = b.client_id
				 LEFT JOIN {$wpdb->users} u ON u.ID = gc.user_id
				 LEFT JOIN %i e ON e.id = b.enrollment_id
				 WHERE ( %s = '' OR b.status = %s )
				   AND ( %s = '' OR b.created_at >= %s )
				   AND ( %s = '' OR b.created_at < %s )
				   AND ( %s = '' OR ( u.display_name LIKE %s OR gc.name LIKE %s OR b.guest_name LIKE %s OR b.guest_email LIKE %s ) )
				 ORDER BY %i.%i DESC
				 LIMIT %d OFFSET %d",
				[
					DbTables::bookings(),
					DbTables::sessions(),
					DbTables::clients(),
					DbTables::enrollments(),
					$status, $status,
					$from, $from,
					$to, $to,
					$like, $like, $like, $like, $like,
					$order_alias, $order_col,
					$per_page, $offset,
				]
			) );
		} else {
			$this->items = $wpdb->get_results( $wpdb->prepare(
				"SELECT b.id, b.client_id, b.guest_name, b.guest_email,
				        b.booking_type, b.amount_paid, b.total_amount, b.payment_status,
				        b.payment_method, b.client_package_id, b.parent_booking_id,
				        b.status, b.created_at, b.session_id, b.group_size,
				        s.start_datetime, s.service_id,
				        COALESCE(p_class.post_title, p_service.post_title) AS class_name,
				        u.display_name,
				        gc.name AS gg_client_name,
				        gc.user_id AS wp_user_id,
				        e.purchase_price AS enrollment_price,
				        e.total_sessions AS enrollment_sessions
				 FROM %i b
				 LEFT JOIN %i s ON s.id = b.session_id
				 LEFT JOIN {$wpdb->posts} p_class   ON p_class.ID   = s.class_id
				 LEFT JOIN {$wpdb->posts} p_service ON p_service.ID = s.service_id
				 LEFT JOIN %i gc ON gc.id = b.client_id
				 LEFT JOIN {$wpdb->users} u ON u.ID = gc.user_id
				 LEFT JOIN %i e ON e.id = b.enrollment_id
				 WHERE ( %s = '' OR b.status = %s )
				   AND ( %s = '' OR b.created_at >= %s )
				   AND ( %s = '' OR b.created_at < %s )
				   AND ( %s = '' OR ( u.display_name LIKE %s OR gc.name LIKE %s OR b.guest_name LIKE %s OR b.guest_email LIKE %s ) )
				 ORDER BY %i.%i ASC
				 LIMIT %d OFFSET %d",
				[
					DbTables::bookings(),
					DbTables::sessions(),
					DbTables::clients(),
					DbTables::enrollments(),
					$status, $status,
					$from, $from,
					$to, $to,
					$like, $like, $like, $like, $like,
					$order_alias, $order_col,
					$per_page, $offset,
				]
			) );
		}

		if ( ! is_array( $this->items ) ) {
			$this->items = [];
		}

		$this->set_pagination_args( [
			'total_items' => $total_items,
			'per_page'    => $per_page,
		] );
	}

	// ── Extra tab nav (filter dropdowns) ────────────────────────────────────

	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$current_status = sanitize_text_field( wp_unslash( $_GET['status'] ?? '' ) );
		$current_range  = sanitize_text_field( wp_unslash( $_GET['date_range'] ?? 'all' ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! in_array( $current_status, self::ALLOWED_STATUSES, true ) ) {
			$current_status = '';
		}
		if ( ! in_array( $current_range, self::ALLOWED_DATE_RANGES, true ) ) {
			$current_range = 'all';
		}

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

		echo '<div class="alignleft actions">';

		// Status dropdown.
		echo '<select name="status">';
		foreach ( $status_labels as $val => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $val ),
				selected( $current_status, $val, false ),
				esc_html( $label )
			);
		}
		echo '</select>';

		// Date range dropdown.
		echo '<select name="date_range">';
		foreach ( $range_labels as $val => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $val ),
				selected( $current_range, $val, false ),
				esc_html( $label )
			);
		}
		echo '</select>';

		submit_button( esc_html__( 'Filter', 'gather-grove-booking' ), 'button', 'filter_action', false );

		echo '</div>';
	}

	// ── Private helpers ──────────────────────────────────────────────────────

	/**
	 * Resolves the list filters into flat, bindable values.
	 *
	 * Each value is '' when its filter is off, which disables the matching
	 * ( %s = '' OR … ) clause in the fixed statements in prepare_items().
	 *
	 * @return array{0: string, 1: string, 2: string, 3: string} [ status, created_from, created_to, search LIKE ].
	 */
	private function filter_values(): array {
		global $wpdb;

		// Status filter.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$status = sanitize_text_field( wp_unslash( $_GET['status'] ?? '' ) );
		if ( ! in_array( $status, self::ALLOWED_STATUSES, true ) ) {
			$status = '';
		}

		// Date range filter → a [ from, to ) pair on b.created_at.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$date_range = sanitize_text_field( wp_unslash( $_GET['date_range'] ?? 'all' ) );
		if ( ! in_array( $date_range, self::ALLOWED_DATE_RANGES, true ) ) {
			$date_range = 'all';
		}

		$from = '';
		$to   = '';
		if ( 'all' !== $date_range ) {
			$tz = new \DateTimeZone( $this->timezone );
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

		// Search.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$search = sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) );
		$like   = '' !== $search ? '%' . $wpdb->esc_like( $search ) . '%' : '';

		return [ $status, $from, $to, $like ];
	}

	/** @param object $item */
	private function render_client_cell( object $item ): string {
		if ( ! empty( $item->client_id ) ) {
			// Prefer the WP display name, fall back to the gg_clients name
			// (login-less household dependents have no WP user), then a stub.
			$name = $item->display_name
				?: ( ! empty( $item->gg_client_name )
					? $item->gg_client_name
					: sprintf(
						/* translators: %d: client ID */
						__( 'Client #%d', 'gather-grove-booking' ),
						absint( $item->client_id )
					) );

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
				return '<a href="' . esc_url( $url ) . '">' . esc_html( $name ) . '</a>';
			}

			return esc_html( $name );
		}

		// Guest.
		$guest = esc_html( $item->guest_name ?: __( 'Guest', 'gather-grove-booking' ) );
		if ( ! empty( $item->guest_email ) ) {
			$guest .= '<br><span style="color:#646970">' . esc_html( $item->guest_email ) . '</span>';
		}
		return $guest;
	}

	/** @param object $item */
	private function render_class_session_cell( object $item ): string {
		$class = esc_html( $item->class_name ?? '—' );

		// Group booking marker (v0.7.65, rule 130). Surfaces "× N" next to
		// the class name when this booking covers more than one seat so
		// studios can spot group bookings at a glance. Single-seat
		// bookings render unchanged.
		$group_size = (int) ( $item->group_size ?? 1 );
		if ( $group_size > 1 ) {
			$class .= ' <span class="gg-badge gg-badge--group" title="' .
				esc_attr( sprintf(
					/* translators: %d: number of seats this booking covers */
					_n( '%d-seat group booking', '%d-seat group booking', $group_size, 'gather-grove-booking' ),
					$group_size
				) ) .
				'">× ' . esc_html( (string) $group_size ) . '</span>';
		}

		if ( empty( $item->start_datetime ) ) {
			$cell = $class;
		} else {
			try {
				$local_dt = DateTimeHelper::to_local(
					DateTimeHelper::from_db( $item->start_datetime ),
					$this->timezone
				);
				$formatted = esc_html( $local_dt->format( $this->date_format . ' ' . $this->time_format ) );
			} catch ( \Exception $e ) {
				$formatted = esc_html( $item->start_datetime );
			}

			$cell = $class . '<br><span style="color:#646970">' . $formatted . '</span>';
		}

		$session_id = absint( $item->session_id ?? 0 );
		if ( $session_id <= 0 ) {
			return $cell;
		}

		$attendance_url = add_query_arg(
			[
				'page'       => 'gg-booking-attendance',
				'session_id' => $session_id,
			],
			admin_url( 'admin.php' )
		);

		return '<a href="' . esc_url( $attendance_url ) . '" title="'
			. esc_attr__( 'View attendance for this session', 'gather-grove-booking' )
			. '">' . $cell . '</a>';
	}

	/** @param object $item */
	private function render_actions_cell( object $item ): string {
		$view_url = add_query_arg(
			[
				'page'    => 'gg-booking-bookings',
				'view'    => 'detail',
				'booking' => absint( $item->id ),
			],
			admin_url( 'admin.php' )
		);

		// Row actions: plain text links + button-styled-as-link buttons so the
		// View / Cancel / Mark Settled trio renders as a tidy `View | Cancel`
		// row instead of mixing a bare <a> with a chunky .button. Cancel and
		// Mark Settled stay <button> elements for semantic correctness (they
		// trigger JS-driven destructive / state-changing actions, not
		// navigation); .button-link strips the chrome so they LOOK like links.
		$actions = '<a href="' . esc_url( $view_url ) . '">' . esc_html__( 'View', 'gather-grove-booking' ) . '</a>';

		if ( 'confirmed' === ( $item->status ?? '' ) ) {
			$actions .= ' | <button type="button"'
				. ' class="button-link button-link-delete gg-booking-cancel-booking"'
				. ' data-booking-id="' . absint( $item->id ) . '"'
				. ' data-nonce="' . esc_attr( wp_create_nonce( 'gather_grove_admin_booking_action' ) ) . '">'
				. esc_html__( 'Cancel', 'gather-grove-booking' )
				. '</button>';

			// Deposit booking with outstanding balance — offer Mark Settled.
			$paid  = (float) ( $item->amount_paid ?? 0 );
			$total = isset( $item->total_amount ) && null !== $item->total_amount
				? (float) $item->total_amount
				: null;
			if ( null !== $total && $total > $paid ) {
				$actions .= ' | <button type="button"'
					. ' class="button-link gg-booking-settle-balance"'
					. ' data-booking-id="' . absint( $item->id ) . '"'
					. ' data-balance-due="' . esc_attr( number_format( $total - $paid, 2, '.', '' ) ) . '"'
					. ' data-nonce="' . esc_attr( wp_create_nonce( 'gather_grove_settle_balance' ) ) . '">'
					. esc_html__( 'Mark Settled', 'gather-grove-booking' )
					. '</button>';
			}
		}

		return $actions;
	}

	private function render_datetime( string $utc_datetime ): string {
		if ( empty( $utc_datetime ) ) {
			return '—';
		}
		try {
			$local_dt = DateTimeHelper::to_local(
				DateTimeHelper::from_db( $utc_datetime ),
				$this->timezone
			);
			return esc_html( $local_dt->format( $this->date_format ) );
		} catch ( \Exception $e ) {
			return esc_html( $utc_datetime );
		}
	}

	private function render_badge( string $value, string $type = 'status' ): string {
		$badge = self::get_badge_config( $value, $type );

		return sprintf(
			'<span class="gg-badge gg-badge--%s">%s</span>',
			esc_attr( $badge['class'] ),
			esc_html( $badge['label'] )
		);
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
	public static function get_badge_config( string $value, string $type ): array {
		$badges = [
			'status'         => [
				'confirmed'        => [ 'label' => __( 'Confirmed', 'gather-grove-booking' ),        'class' => 'confirmed' ],
				'pending_approval' => [ 'label' => __( 'Pending Approval', 'gather-grove-booking' ), 'class' => 'pending-approval' ],
				'cancelled'        => [ 'label' => __( 'Cancelled', 'gather-grove-booking' ),        'class' => 'cancelled' ],
				'completed'        => [ 'label' => __( 'Completed', 'gather-grove-booking' ),        'class' => 'completed' ],
				'no_show'          => [ 'label' => __( 'No Show', 'gather-grove-booking' ),          'class' => 'no-show' ],
			],
			'payment_status' => [
				'completed'  => [ 'label' => __( 'Paid', 'gather-grove-booking' ),       'class' => 'paid' ],
				'paid'       => [ 'label' => __( 'Paid', 'gather-grove-booking' ),       'class' => 'paid' ],
				'free'       => [ 'label' => __( 'Free', 'gather-grove-booking' ),       'class' => 'free' ],
				'pending'    => [ 'label' => __( 'Pending', 'gather-grove-booking' ),    'class' => 'pending' ],
				'refunded'   => [ 'label' => __( 'Refunded', 'gather-grove-booking' ),   'class' => 'refunded' ],
				'comp'       => [ 'label' => __( 'Comp', 'gather-grove-booking' ),       'class' => 'comp' ],
				// Funding-source tokens (BookingAmountDisplay::payment_badge_value):
				// covered by a prepaid instrument — deliberately not "Free"/"Paid".
				'pack'       => [ 'label' => __( 'Pack', 'gather-grove-booking' ),       'class' => 'pack' ],
				'membership' => [ 'label' => __( 'Membership', 'gather-grove-booking' ), 'class' => 'membership' ],
				'credit'     => [ 'label' => __( 'Credit', 'gather-grove-booking' ),     'class' => 'credit' ],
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
}

// =============================================================================
// Page class
// =============================================================================

final class BookingsPage {

	/** Allowed bulk action values (whitelist). */
	private const ALLOWED_BULK_ACTIONS = [ 'mark_attended', 'approve', 'reject', 'cancel' ];

	/**
	 * Renders the Bookings admin page.
	 * Processes bulk actions before any output to allow redirects.
	 */
	public function render(): void {
		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'gather-grove-booking' ) );
		}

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

		$list_table = new Bookings_List_Table();
		$list_table->prepare_items();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$search = sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$updated = absint( $_GET['updated'] ?? 0 );

		// Total bookings ever (any status, no filter) — drives the welcome
		// empty-state card. Cheap COUNT(*) on an indexed table.
		global $wpdb;
		$total_bookings_ever = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM %i", DbTables::bookings() ));

		?>
		<div class="wrap">
			<h1 class="wp-heading-inline">
				<?php esc_html_e( 'Bookings', 'gather-grove-booking' ); ?>
				<?php if ( $total_bookings_ever > 0 ) : ?>
					<span class="gg-page-count" title="<?php esc_attr_e( 'Total bookings on file', 'gather-grove-booking' ); ?>">
						<?php echo esc_html( number_format_i18n( $total_bookings_ever ) ); ?>
					</span>
				<?php endif; ?>
			</h1>
			<button type="button" class="page-title-action gg-booking-open-manual-book-blank">
				<?php esc_html_e( 'Book Client', 'gather-grove-booking' ); ?>
			</button>
			<hr class="wp-header-end">

			<?php if ( $total_bookings_ever > 0 ) : ?>
				<p class="gg-page-intro">
					<?php esc_html_e( 'View, manage, and refund individual bookings. Click View on any row to open its detail page, or use the bulk actions to update multiple bookings at once.', 'gather-grove-booking' ); ?>
				</p>
			<?php endif; ?>

			<?php if ( $updated > 0 ) : ?>
				<div class="notice notice-success is-dismissible gg-booking-notice">
					<p>
						<?php
						echo esc_html(
							sprintf(
								/* translators: %d: number of bookings updated */
								_n( '%d booking updated.', '%d bookings updated.', $updated, 'gather-grove-booking' ),
								$updated
							)
						);
						?>
					</p>
				</div>
			<?php endif; ?>

			<?php if ( 0 === $total_bookings_ever ) : ?>
				<div class="gg-empty-state">
					<span class="gg-empty-state__icon" aria-hidden="true">📅</span>
					<h3 class="gg-empty-state__title"><?php esc_html_e( 'No bookings yet.', 'gather-grove-booking' ); ?></h3>
					<p class="gg-empty-state__description">
						<?php esc_html_e( 'Once clients start booking — through the public schedule, a Book Now button, or an admin-created booking — they will appear here. You can also create a booking manually for a walk-in.', 'gather-grove-booking' ); ?>
					</p>
					<?php
					$session_url = admin_url( 'admin.php?page=gg-booking-sessions' );
					?>
					<a href="<?php echo esc_url( $session_url ); ?>" class="button button-primary">
						<?php esc_html_e( 'Go to Sessions', 'gather-grove-booking' ); ?>
					</a>
				</div>
			<?php endif; ?>

			<!--
				Single GET form: search, status/date filters, sorting, pagination,
				and bulk actions all submit via GET so prepare_items() can read
				every value from $_GET in one consistent place.
			-->
			<form id="gg-booking-bookings-filter" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
				<input type="hidden" name="page" value="gg-booking-bookings">
				<?php $list_table->search_box( esc_html__( 'Search Bookings', 'gather-grove-booking' ), 'booking-search' ); ?>
				<?php $list_table->display(); ?>
			</form>
		</div>
		<?php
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
						],
						[ 'booking_id' => $id ],
						[ '%s', '%s' ],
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
						],
						[ '%d', '%d', '%d', '%s', '%s' ]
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

		// Verify nonce generated by WP_List_Table::display_tablenav(), then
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
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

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

		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT id, client_id, amount_paid, total_amount, payment_status
			 FROM %i WHERE id = %d",
			DbTables::bookings(),
			$booking_id
		) );

		if ( ! $row ) {
			wp_send_json_error( [ 'message' => __( 'Booking not found.', 'gather-grove-booking' ) ], 404 );
		}

		if ( null === $row->total_amount ) {
			wp_send_json_error( [ 'message' => __( 'This booking has no outstanding balance.', 'gather-grove-booking' ) ], 400 );
		}

		$paid    = (float) $row->amount_paid;
		$total   = (float) $row->total_amount;
		$balance = round( $total - $paid, 2 );

		if ( $balance <= 0 ) {
			wp_send_json_error( [ 'message' => __( 'No balance owed on this booking.', 'gather-grove-booking' ) ], 400 );
		}

		$updated = $wpdb->update(
			DbTables::bookings(),
			[
				'amount_paid'    => number_format( $total, 2, '.', '' ),
				'payment_status' => 'paid',
				'updated_at'     => current_time( 'mysql', true ),
			],
			[ 'id' => $booking_id ],
			[ '%s', '%s', '%s' ],
			[ '%d' ]
		);

		if ( false === $updated ) {
			wp_send_json_error( [ 'message' => __( 'Could not settle balance.', 'gather-grove-booking' ) ], 500 );
		}

		\GatherGrove\Booking\Services\TransactionService::log(
			'offline_payment',
			(int) ( $row->client_id ?? 0 ),
			$balance,
			[
				'booking_id'  => $booking_id,
				'description' => 'Deposit balance settled offline',
			]
		);

		wp_send_json_success( [
			'message'         => __( 'Balance marked settled.', 'gather-grove-booking' ),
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

					$refund_id = $result['refund_id'];
				}

				if ( $balance_portion > 0 && ! empty( $booking->client_id ) ) {
					$credit_result = \GatherGrove\Booking\Services\BalanceService::credit(
						(int) $booking->client_id,
						$balance_portion,
						sprintf(
							/* translators: %s: class name */
							__( 'Refund credit (split payment): %s', 'gather-grove-booking' ),
							$booking->class_name
						),
						[ 'booking_id' => $booking_id ]
					);
					if ( 'ok' === ( $credit_result['status'] ?? '' ) ) {
						$balance_credit_id     = (int) $credit_result['transaction_id'];
						$balance_credit_amount = $balance_portion;
					}
				}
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
					(int) $booking->client_id,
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
			} elseif ( ! empty( $stripe_id ) ) {
				$gateway = new \GatherGrove\Booking\Payments\Gateways\StripeGateway();
				$result  = $gateway->refund( $stripe_id, null, $reason );

				if ( ! $result['success'] ) {
					wp_send_json_error( [ 'message' => $result['error'] ] );
				}

				$refund_id = $result['refund_id'];
			}
		}

		$wpdb->update(
			DbTables::bookings(),
			[ 'payment_status' => 'refunded' ],
			[ 'id' => $booking_id ],
			[ '%s' ],
			[ '%d' ]
		);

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
			(int) $booking->client_id,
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

		if ( ! empty( $booking->client_package_id ) && 'package' === $booking->payment_method ) {
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE %i
					 SET sessions_remaining = CASE
					         WHEN sessions_remaining IS NOT NULL
					         THEN sessions_remaining + 1
					         ELSE NULL
					     END,
					     sessions_used = GREATEST( 0, sessions_used - 1 ),
					     sessions_used_this_period = CASE
					         WHEN sessions_monthly_allowance IS NOT NULL
					              AND sessions_used_this_period IS NOT NULL
					              AND sessions_used_this_period > 0
					         THEN sessions_used_this_period - 1
					         ELSE sessions_used_this_period
					     END
					 WHERE id = %d",
					DbTables::client_packages(),
					(int) $booking->client_package_id
				)
			);

			Logger::info( 'Session returned to package after refund', [
				'booking_id'        => $booking_id,
				'client_package_id' => $booking->client_package_id,
			] );
		}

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

		$user               = ! empty( $booking->wp_user_id ) ? get_userdata( (int) $booking->wp_user_id ) : null;
		$card_refund_issued = ! empty( $refund_id );
		if ( $user ) {
			$subject = sprintf(
				/* translators: %s: class name */
				__( 'Your refund for %s has been processed', 'gather-grove-booking' ),
				$booking->class_name
			);

			$greeting = sprintf(
				/* translators: %s: client display name */
				__( 'Hi %s,', 'gather-grove-booking' ),
				$user->display_name
			);

			if ( $card_refund_issued ) {
				$body_line = sprintf(
					/* translators: 1: refund amount, 2: class name */
					__( 'Your refund of $%1$s for %2$s has been processed and should appear on your original payment method within 5-10 business days.', 'gather-grove-booking' ),
					number_format( $refund_amount, 2 ),
					$booking->class_name
				);
			} else {
				// Package / membership credit restore — no money movement.
				$body_line = sprintf(
					/* translators: %s: class name */
					__( 'Your booking for %s has been refunded. The session has been returned to your class pack or membership.', 'gather-grove-booking' ),
					$booking->class_name
				);
			}

			$email_body = $greeting . "\n\n" . $body_line;

			// Split payment: the card portion went back to the card (above); tell
			// the client the balance portion was returned to their studio credit.
			if ( $is_split_booking && $balance_credit_amount > 0 ) {
				$email_body .= "\n\n" . sprintf(
					/* translators: %s: amount credited back to studio balance */
					__( 'In addition, $%s has been returned to your account balance.', 'gather-grove-booking' ),
					number_format( $balance_credit_amount, 2 )
				);
			}

			if ( $also_cancelled ) {
				$email_body .= "\n\n" . __( 'Your seat has also been released, so you will no longer appear on the class roster.', 'gather-grove-booking' );
			}

			$email_body .= "\n\n" . __( 'If you have any questions please contact us.', 'gather-grove-booking' );
			$email_body .= "\n\n" . __( 'Thank you.', 'gather-grove-booking' );

			if ( ! DemoMode::should_block_gg_mail( [ 'to' => $user->user_email, 'subject' => $subject ] )
				&& ! MailAddress::is_undeliverable( (string) $user->user_email ) ) {
				wp_mail( $user->user_email, $subject, $email_body );
			}
		}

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
				/* translators: 1: card refund amount, 2: balance credit amount */
				__( 'Refunded $%1$s to card and credited $%2$s to account balance.', 'gather-grove-booking' ),
				number_format( $refund_amount, 2 ),
				number_format( $balance_credit_amount, 2 )
			);
			if ( $also_cancelled ) {
				$response_message .= ' ' . __( 'Client removed from class.', 'gather-grove-booking' );
			}
		} else {
			$response_message = $also_cancelled
				? sprintf(
					/* translators: %s: refund amount */
					__( 'Refund of $%s processed. Client removed from class.', 'gather-grove-booking' ),
					number_format( $refund_amount, 2 )
				)
				: sprintf(
					/* translators: %s: refund amount */
					__( 'Refund of $%s processed successfully.', 'gather-grove-booking' ),
					number_format( $refund_amount, 2 )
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

		$booking = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM %i WHERE id = %d", $bookings_t, $booking_id )
		);

		if ( ! $booking ) {
			echo '<div class="wrap"><div class="notice notice-error"><p>'
				. esc_html__( 'Booking not found.', 'gather-grove-booking' )
				. '</p></div></div>';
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

		$timezone    = DateTimeHelper::get_site_timezone();
		$date_format = SettingsManager::get( 'general.date_format', get_option( 'date_format', 'F j, Y' ) );
		$time_format = SettingsManager::get( 'general.time_format', get_option( 'time_format', 'g:i a' ) );
		$currency    = SettingsManager::get( 'general.currency', 'USD' );

		// Session start datetime in local timezone.
		$session_display = '—';
		if ( $session && ! empty( $session->start_datetime ) ) {
			try {
				$session_display = DateTimeHelper::to_local(
					DateTimeHelper::from_db( $session->start_datetime ),
					$timezone
				)->format( $date_format . ' ' . $time_format );
			} catch ( \Exception $e ) {
				$session_display = esc_html( $session->start_datetime );
			}
		}

		// Booking created_at in local timezone.
		$created_display = '—';
		if ( ! empty( $booking->created_at ) ) {
			try {
				$created_display = DateTimeHelper::to_local(
					DateTimeHelper::from_db( $booking->created_at ),
					$timezone
				)->format( $date_format . ' ' . $time_format );
			} catch ( \Exception $e ) {
				$created_display = esc_html( $booking->created_at );
			}
		}

		$back_url   = admin_url( 'admin.php?page=gg-booking-bookings' );
		$att_status = $attendance->status ?? 'registered';
		$att_nonce  = wp_create_nonce( 'gather_grove_admin_attendance_action' );

		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Booking Detail', 'gather-grove-booking' ); ?></h1>
			<hr class="wp-header-end">

			<a href="<?php echo esc_url( $back_url ); ?>" class="gg-booking-back-link">
				&larr; <?php esc_html_e( 'Back to Bookings', 'gather-grove-booking' ); ?>
			</a>

			<!-- Two-column grid: Booking + Session details. Layout lives in CSS
				 (.gg-booking-detail-grid) so studios who restyle space/gap tokens
				 see the cascade. Each card uses the shared .gg-card component
				 vendored from -core (rule E6 / Session E). -->
			<div class="gg-booking-detail-grid">

				<!-- Left: Booking Details -->
				<div class="gg-card">
					<h2 class="gg-card__title">
						<span class="gg-card__title-icon" aria-hidden="true">📋</span>
						<?php esc_html_e( 'Booking Details', 'gather-grove-booking' ); ?>
					</h2>
					<div class="gg-card__body">
					<table class="form-table">
						<tr>
							<th scope="row"><?php esc_html_e( 'Booking ID', 'gather-grove-booking' ); ?></th>
							<td><?php echo esc_html( '#' . absint( $booking->id ) ); ?></td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Status', 'gather-grove-booking' ); ?></th>
							<td><?php echo wp_kses_post( $this->render_badge( $booking->status ?? '' ) ); ?></td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Booking Type', 'gather-grove-booking' ); ?></th>
							<td><?php echo wp_kses_post( $this->render_badge( $booking->booking_type ?? '', 'booking_type' ) ); ?></td>
						</tr>
						<?php
						// Group booking row (v0.7.65, rule 130) — only shown
						// when this booking covers more than one seat so
						// single-seat bookings keep their tidy layout.
						$detail_group_size = (int) ( $booking->group_size ?? 1 );
						if ( $detail_group_size > 1 ) :
						?>
						<tr>
							<th scope="row"><?php esc_html_e( 'Seats', 'gather-grove-booking' ); ?></th>
							<td>
								<?php
								printf(
									/* translators: %d: number of seats this booking covers */
									esc_html( _n( '%d seat in one booking', '%d seats in one booking', $detail_group_size, 'gather-grove-booking' ) ),
									(int) $detail_group_size
								);
								?>
							</td>
						</tr>
						<?php endif; ?>
						<tr>
							<th scope="row"><?php esc_html_e( 'Amount Paid', 'gather-grove-booking' ); ?></th>
							<td>
								<?php echo esc_html( CurrencyHelper::format( (float) ( $booking->amount_paid ?? 0 ), $currency ) ); ?>
								&nbsp;<?php echo wp_kses_post( $this->render_badge( BookingAmountDisplay::payment_badge_value( $booking ), 'payment_status' ) ); ?>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Payment Method', 'gather-grove-booking' ); ?></th>
							<td><?php echo wp_kses_post( $this->render_badge( $booking->payment_method ?? '', 'payment_method' ) ); ?></td>
						</tr>
						<?php if ( ! empty( $booking->transaction_id ) ) : ?>
						<tr>
							<th scope="row"><?php esc_html_e( 'Transaction ID', 'gather-grove-booking' ); ?></th>
							<td><?php echo esc_html( $booking->transaction_id ); ?></td>
						</tr>
						<?php endif; ?>
						<?php
						$can_refund = ! empty( $booking->id )
							&& ! in_array( $booking->payment_status ?? '', [ 'refunded', 'free' ], true )
							&& (
								'stripe' === ( $booking->payment_method ?? '' )
								|| ! empty( $booking->client_package_id )
							);
						?>
						<?php if ( $can_refund ) : ?>
						<tr>
							<th scope="row"><?php esc_html_e( 'Refund', 'gather-grove-booking' ); ?></th>
							<td>
								<?php
								// Deposit hint (rule 127 / Stage 3.D). For deposit bookings,
								// amount_paid is the deposit; the remainder was never charged
								// so there's nothing to refund there. Surface this in the
								// modal so admins don't think the refund is short.
								$booking_paid  = (float) ( $booking->amount_paid ?? 0 );
								$booking_total = isset( $booking->total_amount ) && null !== $booking->total_amount
									? (float) $booking->total_amount
									: null;
								$booking_currency = (string) ( $booking->currency ?? SettingsManager::get( 'general.currency', 'USD' ) );
								?>
								<button
									type="button"
									class="button gg-button-primary gg-booking-refund-btn"
									data-booking-id="<?php echo esc_attr( (string) $booking->id ); ?>"
									data-amount-paid="<?php echo esc_attr( number_format( $booking_paid, 2, '.', '' ) ); ?>"
									data-total-amount="<?php echo null === $booking_total ? '' : esc_attr( number_format( $booking_total, 2, '.', '' ) ); ?>"
									data-currency="<?php echo esc_attr( $booking_currency ); ?>"
									data-nonce="<?php echo esc_attr( wp_create_nonce( 'gather_grove_process_refund' ) ); ?>">
									<?php esc_html_e( 'Issue Refund', 'gather-grove-booking' ); ?>
								</button>
								<span class="gg-booking-refund-feedback"></span>
							</td>
						</tr>
						<?php endif; ?>
						<?php if ( 'refunded' === ( $booking->payment_status ?? '' ) ) : ?>
						<tr>
							<th scope="row"><?php esc_html_e( 'Refund', 'gather-grove-booking' ); ?></th>
							<td>
								<span class="gg-badge gg-badge--refunded">
									<?php esc_html_e( 'Refunded', 'gather-grove-booking' ); ?>
								</span>
							</td>
						</tr>
						<?php endif; ?>
						<tr>
							<th scope="row"><?php esc_html_e( 'Date Booked', 'gather-grove-booking' ); ?></th>
							<td><?php echo esc_html( $created_display ); ?></td>
						</tr>
						<?php if ( ! empty( $booking->notes ) ) : ?>
						<tr>
							<th scope="row"><?php esc_html_e( 'Notes', 'gather-grove-booking' ); ?></th>
							<td><?php echo esc_html( $booking->notes ); ?></td>
						</tr>
						<?php endif; ?>
						<?php if ( 'cancelled' === ( $booking->status ?? '' ) && ! empty( $booking->cancellation_reason ) ) : ?>
						<tr>
							<th scope="row"><?php esc_html_e( 'Cancellation Reason', 'gather-grove-booking' ); ?></th>
							<td><?php echo esc_html( $booking->cancellation_reason ); ?></td>
						</tr>
						<?php endif; ?>
					</table>
					</div><!-- .gg-card__body -->
				</div><!-- .gg-card (Booking Details) -->

				<!-- Right: Session Details -->
				<div class="gg-card">
					<h2 class="gg-card__title">
						<span class="gg-card__title-icon" aria-hidden="true">🗓</span>
						<?php esc_html_e( 'Session Details', 'gather-grove-booking' ); ?>
					</h2>
					<div class="gg-card__body">
					<table class="form-table">
						<tr>
							<th scope="row"><?php esc_html_e( 'Class', 'gather-grove-booking' ); ?></th>
							<td><?php echo esc_html( $session->class_name ?? '—' ); ?></td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Date & Time', 'gather-grove-booking' ); ?></th>
							<td><?php echo esc_html( $session_display ); ?></td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Instructor', 'gather-grove-booking' ); ?></th>
							<td><?php echo esc_html( $session->instructor_name ?? '—' ); ?></td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Location', 'gather-grove-booking' ); ?></th>
							<td><?php echo esc_html( $session->location_name ?? '—' ); ?></td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Session Status', 'gather-grove-booking' ); ?></th>
							<td>
								<?php
								if ( $session ) {
									echo wp_kses( $this->render_badge( $session->status ?? '' ), \GatherGrove\Booking\Utilities\WidgetKses::allowed() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
								} else {
									echo '—';
								}
								?>
							</td>
						</tr>
					</table>
					</div><!-- .gg-card__body -->
				</div><!-- .gg-card (Session Details) -->

			</div><!-- .gg-booking-detail-grid -->

			<!-- Client Details -->
			<div class="gg-card">
				<h2 class="gg-card__title">
					<span class="gg-card__title-icon" aria-hidden="true">👤</span>
					<?php esc_html_e( 'Client Details', 'gather-grove-booking' ); ?>
				</h2>
				<div class="gg-card__body">
				<table class="form-table">
					<?php if ( $client_user || $client_record ) : ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Name', 'gather-grove-booking' ); ?></th>
						<td><?php echo esc_html( $client_user ? $client_user->display_name : ( $client_record->name ?: '—' ) ); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Email', 'gather-grove-booking' ); ?></th>
						<td><?php echo esc_html( $client_user ? $client_user->user_email : ( $client_record->email ?: '—' ) ); ?></td>
					</tr>
					<?php if ( $client_record && ! empty( $client_record->phone ) ) : ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Phone', 'gather-grove-booking' ); ?></th>
						<td><?php echo esc_html( $client_record->phone ); ?></td>
					</tr>
					<?php endif; ?>
					<?php else : ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Name', 'gather-grove-booking' ); ?></th>
						<td><?php echo esc_html( $booking->guest_name ?: '—' ); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Email', 'gather-grove-booking' ); ?></th>
						<td><?php echo esc_html( $booking->guest_email ?: '—' ); ?></td>
					</tr>
					<?php if ( ! empty( $booking->guest_phone ) ) : ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Phone', 'gather-grove-booking' ); ?></th>
						<td><?php echo esc_html( $booking->guest_phone ); ?></td>
					</tr>
					<?php endif; ?>
					<?php endif; ?>
				</table>
				</div><!-- .gg-card__body -->
			</div><!-- .gg-card (Client Details) -->

			<!-- Attendance -->
			<div class="gg-card">
				<h2 class="gg-card__title">
					<span class="gg-card__title-icon" aria-hidden="true">✅</span>
					<?php esc_html_e( 'Attendance', 'gather-grove-booking' ); ?>
				</h2>
				<div class="gg-card__body">
				<table class="form-table">
					<tr>
						<th scope="row"><?php esc_html_e( 'Status', 'gather-grove-booking' ); ?></th>
						<td>
							<span class="gg-badge gg-booking-attendance-status gg-badge--<?php echo esc_attr( $att_status ); ?>">
								<?php echo esc_html( ucwords( str_replace( '_', ' ', $att_status ) ) ); ?>
							</span>
						</td>
					</tr>
					<?php
					if ( $attendance && ! empty( $attendance->checked_in_at ) ) {
						try {
							$checkin_display = DateTimeHelper::to_local(
								DateTimeHelper::from_db( $attendance->checked_in_at ),
								$timezone
							)->format( $time_format );
						} catch ( \Exception $e ) {
							$checkin_display = $attendance->checked_in_at;
						}
						?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Checked In At', 'gather-grove-booking' ); ?></th>
						<td><span class="gg-booking-checkin-time"><?php echo esc_html( $checkin_display ); ?></span></td>
					</tr>
						<?php
					}
					?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Update Status', 'gather-grove-booking' ); ?></th>
						<td>
							<select id="gg-booking-attendance-status-select" name="attendance_status">
								<option value="registered"<?php selected( $att_status, 'registered' ); ?>><?php esc_html_e( 'Registered', 'gather-grove-booking' ); ?></option>
								<option value="attended"<?php selected( $att_status, 'attended' ); ?>><?php esc_html_e( 'Attended', 'gather-grove-booking' ); ?></option>
								<option value="no_show"<?php selected( $att_status, 'no_show' ); ?>><?php esc_html_e( 'No Show', 'gather-grove-booking' ); ?></option>
								<option value="late_cancel"<?php selected( $att_status, 'late_cancel' ); ?>><?php esc_html_e( 'Late Cancel', 'gather-grove-booking' ); ?></option>
								<option value="excused"<?php selected( $att_status, 'excused' ); ?>><?php esc_html_e( 'Excused', 'gather-grove-booking' ); ?></option>
							</select>
							<button type="button"
								class="button gg-button-primary gg-booking-update-attendance"
								data-booking-id="<?php echo absint( $booking_id ); ?>"
								data-nonce="<?php echo esc_attr( $att_nonce ); ?>">
								<?php esc_html_e( 'Update Attendance', 'gather-grove-booking' ); ?>
							</button>
						</td>
					</tr>
				</table>
				</div><!-- .gg-card__body -->
			</div><!-- .gg-card (Attendance) -->

		</div><!-- .wrap -->
		<?php
	}

	/**
	 * Renders a styled badge span.
	 *
	 * @param string $value  Status/method slug, e.g. 'confirmed', 'stripe'.
	 * @param string $type   One of 'status', 'payment_status', 'payment_method', 'booking_type'.
	 * @return string         Safe HTML string.
	 */
	private function render_badge( string $value, string $type = 'status' ): string {
		$badge = Bookings_List_Table::get_badge_config( $value, $type );

		return sprintf(
			'<span class="gg-badge gg-badge--%s">%s</span>',
			esc_attr( $badge['class'] ),
			esc_html( $badge['label'] )
		);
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
	 * Cancels a set of confirmed bookings.
	 *
	 * @param int[] $booking_ids
	 * @return int Number of rows updated.
	 */
	private function bulk_cancel( array $booking_ids ): int {
		global $wpdb;

		$count      = 0;
		$bookings_t = DbTables::bookings();
		$sessions_t = DbTables::sessions();

		foreach ( $booking_ids as $id ) {
			// Only cancel confirmed bookings.
			$booking = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT id, session_id, status FROM %i WHERE id = %d AND status = %s",
					$bookings_t,
					$id,
					'confirmed'
				)
			);

			if ( ! $booking ) {
				continue;
			}

			$wpdb->update(
				$bookings_t,
				[
					'status'       => 'cancelled',
					'cancelled_at' => current_time( 'mysql', true ),
				],
				[ 'id' => $id ],
				[ '%s', '%s' ],
				[ '%d' ]
			);

			// Decrement seats_taken.
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE %i
					 SET seats_taken = GREATEST( 0, seats_taken - 1 )
					 WHERE id = %d",
					$sessions_t,
					$booking->session_id
				)
			);

			do_action( 'gather_grove_booking_cancelled', $id, 'bulk_cancel' );

			++$count;
		}

		return $count;
	}
}
