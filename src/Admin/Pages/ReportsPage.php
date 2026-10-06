<?php
/**
 * Reports admin page.
 *
 * Top-of-page KPI bar with prior-period deltas, four tabbed analytics panels
 * (Revenue, Booking Health, Client Insights, Schedule Performance), then the
 * transaction log + email export below.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Pages;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Pages\Reports\MembershipsSection;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Admin\Ui;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\DemoMode;
use GatherGrove\Booking\Services\PayAtDoor;
use GatherGrove\Booking\Services\Reports\DemoFilter;
use GatherGrove\Booking\Services\Reports\MembershipsReport;
use GatherGrove\Booking\Services\Reports\MonthlyInstructorReport;
use GatherGrove\Booking\Services\TransactionService;
use GatherGrove\Booking\Utilities\Csv;
use GatherGrove\Booking\Utilities\CurrencyHelper;
use GatherGrove\Booking\Utilities\DateTimeHelper;

final class ReportsPage {

	private const NO_SHOW_MIN_BOOKINGS   = 5;
	private const TX_PER_PAGE            = 25; // Rows per page of the transaction log.

	/** admin-post actions for the Monthly hours view. */
	private const MONTHLY_CSV_ACTION  = 'gather_grove_monthly_hours_csv';
	private const MONTHLY_SEND_ACTION = 'gather_grove_monthly_hours_send';

	public function init(): void {
		add_action( 'wp_ajax_gather_grove_export_transactions', [ $this, 'export_csv' ] );

		// Monthly instructor hours (1.189.0): CSV download + "send this
		// report to me now". admin-post, so both work from a plain link/form.
		
	}

	public function render(): void {
		if ( ! current_user_can( 'gg_view_reports' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'gather-grove-booking' ) );
		}

		// Monthly hours view (1.189.0) — its own screen under Reports.
		

		$range     = sanitize_text_field( wp_unslash( $_GET['range'] ?? 'month' ) );
		$date_from = sanitize_text_field( wp_unslash( $_GET['date_from'] ?? '' ) );
		$date_to   = sanitize_text_field( wp_unslash( $_GET['date_to'] ?? '' ) );
		$paged     = absint( $_GET['paged'] ?? 1 );
		$type      = sanitize_text_field( wp_unslash( $_GET['type'] ?? 'all' ) );

		[ $start, $end ]               = $this->resolve_date_range( $range, $date_from, $date_to );
		[ $prior_start, $prior_end ]   = $this->resolve_prior_range( $start, $end );

		// Reports → Memberships: the member list behind every number in the
		// Memberships section (1.237.0). Drawn by MembershipsSection.
		

		// The Revenue Trend Hero is self-contained — it owns a rolling
		// 30/90/365-day window and fetches its own data via the `window`
		// param, independent of this page filter. So no hero date plumbing
		// here anymore (it used to derive data-start/data-end from the filter).
		//
		// The filter-driven "metric over time" chart (Phase 2) DOES follow the
		// page filter, so it gets the resolved range as Y-m-d data attributes.
		$filter_start = substr( (string) $start, 0, 10 );
		$filter_end   = substr( (string) $end, 0, 10 );

		$comparison_label    = $this->format_comparison_label( $prior_start, $prior_end );
		// Snapshot stats for all three Hero windows, so the cards can swap
		// instantly (client-side) when a 30/90/365 pill is clicked — the
		// headline block (cards + chart) shares one window control.
		$snapshots           = [
			30  => $this->get_snapshot( 30 ),
			90  => $this->get_snapshot( 90 ),
			365 => $this->get_snapshot( 365 ),
		];
		$kpis                = $this->get_kpis( $start, $end, $prior_start, $prior_end );

		// The six v1.2 drilldown tabs (catalog §3–§8) are the
		
		
		
		
		// — the free build never references the stripped methods. (The
		// Clients tab needs the prior range for its retention calc;
		// $revenue_breakdown keeps its name for the render path — it holds
		// the v1.2 Revenue-tab data.)
		//
		// The transaction log is free (1.237.0, Rob's call): every build
		// fetches its page of rows, like the transactions CSV.
		$revenue_breakdown = [];
		$classes_data      = [];
		$clients_v12_data  = [];
		$instructors_data  = [];
		$promotions_data   = [];
		$operations_data   = [];
		$transactions      = TransactionService::get_transactions( $start, $end, $paged, $type, self::TX_PER_PAGE );
		$total_rows        = (int) TransactionService::get_count( $start, $end, $type );
		

		$this->render_page(
			$snapshots,
			$kpis,
			$revenue_breakdown,
			$classes_data,
			$clients_v12_data,
			$instructors_data,
			$promotions_data,
			$operations_data,
			$transactions,
			$total_rows,
			$range,
			$date_from,
			$date_to,
			$paged,
			$type,
			$comparison_label,
			$filter_start,
			$filter_end
		);
	}

	// ---------------------------------------------------------------------
	// Date range helpers
	// ---------------------------------------------------------------------

	/**
	 * Resolves a named date range into UTC start/end datetime strings.
	 *
	 * @return array{0: string, 1: string}
	 */
	private function resolve_date_range( string $range, string $date_from, string $date_to ): array {
		$timezone = get_option( 'timezone_string' ) ?: 'UTC';
		$tz       = new \DateTimeZone( $timezone );
		$now      = new \DateTime( 'now', $tz );

		// Catalog §9.4 — 12 presets. Calendar-anchored presets ("this X")
		// run from period start through *today*; rolling presets ("Last
		// N days") run N days ending yesterday so today's partial data
		// doesn't distort the rolling window. Past-period presets
		// ("Last month", "Last quarter", "Last year") are FULL prior
		// periods inclusive of both bounds.
		switch ( $range ) {
			case 'today':
				$start = ( clone $now )->setTime( 0, 0, 0 );
				$end   = ( clone $now )->setTime( 23, 59, 59 );
				break;

			case 'week':
				$start = ( clone $now )->modify( 'monday this week' )->setTime( 0, 0, 0 );
				$end   = ( clone $now )->setTime( 23, 59, 59 );
				break;

			case 'quarter':
				$q_start_month = ( (int) floor( ( (int) $now->format( 'n' ) - 1 ) / 3 ) * 3 ) + 1;
				$start         = new \DateTime( $now->format( 'Y' ) . '-' . sprintf( '%02d', $q_start_month ) . '-01', $tz );
				$start->setTime( 0, 0, 0 );
				$end = ( clone $now )->setTime( 23, 59, 59 );
				break;

			case 'year':
				$start = new \DateTime( 'first day of january this year', $tz );
				$start->setTime( 0, 0, 0 );
				$end = ( clone $now )->setTime( 23, 59, 59 );
				break;

			case 'last_30_days':
			case 'last_90_days':
			case 'last_365_days':
				$days = [ 'last_30_days' => 30, 'last_90_days' => 90, 'last_365_days' => 365 ][ $range ];
				$end  = ( clone $now )->modify( '-1 day' )->setTime( 23, 59, 59 );
				$start = ( clone $end )->modify( '-' . ( $days - 1 ) . ' days' )->setTime( 0, 0, 0 );
				break;

			case 'last_month':
				$start = new \DateTime( 'first day of last month', $tz );
				$start->setTime( 0, 0, 0 );
				$end = new \DateTime( 'last day of last month', $tz );
				$end->setTime( 23, 59, 59 );
				break;

			case 'last_quarter':
				$current_month     = (int) $now->format( 'n' );
				$current_q_start   = ( (int) floor( ( $current_month - 1 ) / 3 ) * 3 ) + 1;
				$prev_q_start_mo   = $current_q_start - 3;
				$year              = (int) $now->format( 'Y' );
				if ( $prev_q_start_mo < 1 ) {
					$prev_q_start_mo += 12;
					$year            -= 1;
				}
				$start = new \DateTime( $year . '-' . sprintf( '%02d', $prev_q_start_mo ) . '-01', $tz );
				$start->setTime( 0, 0, 0 );
				$prev_q_end_mo = $prev_q_start_mo + 2;
				$end           = new \DateTime( $year . '-' . sprintf( '%02d', $prev_q_end_mo ) . '-01', $tz );
				$end->modify( 'last day of this month' )->setTime( 23, 59, 59 );
				break;

			case 'last_year':
				$start = new \DateTime( 'first day of january last year', $tz );
				$start->setTime( 0, 0, 0 );
				$end = new \DateTime( 'last day of december last year', $tz );
				$end->setTime( 23, 59, 59 );
				break;

			case 'custom':
				$start = \DateTime::createFromFormat( 'Y-m-d', $date_from, $tz ) ?: new \DateTime( 'now', $tz );
				$start->setTime( 0, 0, 0 );
				$end = \DateTime::createFromFormat( 'Y-m-d', $date_to, $tz ) ?: new \DateTime( 'now', $tz );
				$end->setTime( 23, 59, 59 );
				break;

			case 'month':
			default:
				$start = new \DateTime( 'first day of this month', $tz );
				$start->setTime( 0, 0, 0 );
				$end = ( clone $now )->setTime( 23, 59, 59 );
				break;
		}

		$utc = new \DateTimeZone( 'UTC' );
		$start->setTimezone( $utc );
		$end->setTimezone( $utc );

		return [
			$start->format( 'Y-m-d H:i:s' ),
			$end->format( 'Y-m-d H:i:s' ),
		];
	}

	/**
	 * Returns the prior equivalent window: same length, ending one second
	 * before $start. Used for trend deltas in the KPI bar.
	 *
	 * @return array{0: string, 1: string}
	 */
	private function resolve_prior_range( string $start, string $end ): array {
		$utc        = new \DateTimeZone( 'UTC' );
		$start_dt   = new \DateTime( $start, $utc );
		$end_dt     = new \DateTime( $end, $utc );
		$length_sec = $end_dt->getTimestamp() - $start_dt->getTimestamp();

		$prior_end = ( clone $start_dt )->modify( '-1 second' );
		$prior_start = ( clone $prior_end )->modify( '-' . $length_sec . ' seconds' );

		return [
			$prior_start->format( 'Y-m-d H:i:s' ),
			$prior_end->format( 'Y-m-d H:i:s' ),
		];
	}

	/**
	 * Computes the display labels for every date-range preset against the
	 * current "now," including the Stripe-pattern named relabeling for
	 * past-period presets — "Last month" reads as "Last April" once we're
	 * in May, "Last quarter" reads as "Q1 2026" once we're in Q2, "Last
	 * year" reads as "2025" once we're in 2026 (catalog §9.4 critical
	 * rule). Rolling-window presets ("Last 30 days" etc.) keep their
	 * literal label since they always span ~the same shape.
	 *
	 * @return array<string, string> map of range slug → display label.
	 */
	private function get_preset_labels(): array {
		$timezone = get_option( 'timezone_string' ) ?: 'UTC';
		$tz       = new \DateTimeZone( $timezone );
		$now      = new \DateTime( 'now', $tz );

		// "Last April" / "Last March" — named with full month name.
		$last_month_dt = new \DateTime( 'first day of last month', $tz );
		/* translators: %s: full month name e.g. "Last April" */
		$last_month_label = sprintf( __( 'Last %s', 'gather-grove-booking' ), wp_date( 'F', $last_month_dt->getTimestamp() ) );

		// "Q1 2026" / "Q4 2025"
		$current_month   = (int) $now->format( 'n' );
		$current_q_start = ( (int) floor( ( $current_month - 1 ) / 3 ) * 3 ) + 1;
		$prev_q_start_mo = $current_q_start - 3;
		$prev_q_year     = (int) $now->format( 'Y' );
		if ( $prev_q_start_mo < 1 ) {
			$prev_q_start_mo += 12;
			$prev_q_year     -= 1;
		}
		$prev_q_num = (int) ( ( $prev_q_start_mo - 1 ) / 3 ) + 1;
		/* translators: 1: quarter number 1-4, 2: full year */
		$last_quarter_label = sprintf( __( 'Q%1$d %2$d', 'gather-grove-booking' ), $prev_q_num, $prev_q_year );

		// "2025" — just the year as the label.
		$last_year_label = (string) ( (int) $now->format( 'Y' ) - 1 );

		return [
			'today'         => __( 'Today', 'gather-grove-booking' ),
			'week'          => __( 'This week', 'gather-grove-booking' ),
			'month'         => __( 'This month', 'gather-grove-booking' ),
			'quarter'       => __( 'This quarter', 'gather-grove-booking' ),
			'year'          => __( 'This year', 'gather-grove-booking' ),
			'last_30_days'  => __( 'Last 30 days', 'gather-grove-booking' ),
			'last_90_days'  => __( 'Last 90 days', 'gather-grove-booking' ),
			'last_365_days' => __( 'Last 365 days', 'gather-grove-booking' ),
			'last_month'    => $last_month_label,
			'last_quarter'  => $last_quarter_label,
			'last_year'     => $last_year_label,
			'custom'        => __( 'Custom range', 'gather-grove-booking' ),
		];
	}

	/**
	 * Returns the named comparison period — "April" / "Q1 2026" / "2025" —
	 * when the prior range aligns with a calendar month / quarter / year.
	 * Falls back to "the previous period" when the range doesn't fit a
	 * named shape (typically custom ranges or odd-length spans).
	 *
	 * Mirrors the JS namedPeriod() helper in gather-grove-reports-hero.js so
	 * the page-wide vocabulary stays in sync — both detect the same calendar
	 * shapes via UTC-anchored date math. Per the KPI Catalog §9.3,
	 * comparison labels are ALWAYS the actual prior period name, never
	 * "previous period" or "prior period" when a named form fits.
	 */
	private function format_comparison_label( string $prior_start, string $prior_end ): string {
		$utc      = new \DateTimeZone( 'UTC' );
		$start_dt = \DateTime::createFromFormat( 'Y-m-d H:i:s', $prior_start, $utc );
		$end_dt   = \DateTime::createFromFormat( 'Y-m-d H:i:s', $prior_end,   $utc );
		if ( ! $start_dt || ! $end_dt ) {
			return __( 'the previous period', 'gather-grove-booking' );
		}

		$sy = (int) $start_dt->format( 'Y' );
		$sm = (int) $start_dt->format( 'n' ); // 1-12
		$sd = (int) $start_dt->format( 'j' );
		$ey = (int) $end_dt->format( 'Y' );
		$em = (int) $end_dt->format( 'n' );
		$ed = (int) $end_dt->format( 'j' );

		$end_last_day = (int) ( new \DateTime( "{$ey}-{$em}-01", $utc ) )->format( 't' );

		// Full calendar year: Jan 1 – Dec 31 of same year.
		if ( $sy === $ey && 1 === $sm && 1 === $sd && 12 === $em && 31 === $ed ) {
			return (string) $sy;
		}
		// Full calendar quarter — start day 1, quarter-start month (1/4/7/10),
		// end month is +2 months, end day is last day of end month.
		if ( $sy === $ey && 1 === $sd && 1 === ( $sm % 3 ) && ( $em - $sm ) === 2 && $ed === $end_last_day ) {
			$qnum = (int) ( ( $sm - 1 ) / 3 ) + 1;
			/* translators: 1: quarter number 1-4, 2: full year — e.g. "Q1 2026" */
			return sprintf( __( 'Q%1$d %2$d', 'gather-grove-booking' ), $qnum, $sy );
		}
		// Full calendar month: day 1 through last-day-of-same-month.
		if ( $sy === $ey && $sm === $em && 1 === $sd && $ed === $end_last_day ) {
			return wp_date( 'F', $start_dt->getTimestamp() ) ?: $start_dt->format( 'F' );
		}

		return __( 'the previous period', 'gather-grove-booking' );
	}

	/**
	 * Computes percentage delta for trend display. Returns null if prior is
	 * zero (no baseline) — UI uses "—" instead of a misleading "+∞%".
	 */
	private function compute_delta( float $current, float $prior ): ?float {
		if ( $prior <= 0.0 ) {
			return $current > 0.0 ? null : 0.0;
		}
		return ( ( $current - $prior ) / $prior ) * 100.0;
	}

	// ---------------------------------------------------------------------
	// KPI bar
	// ---------------------------------------------------------------------

	/**
	 * Returns five headline KPIs with prior-period values + deltas, plus
	 * `owed_at_door` ({amount, count}) — money booked at the door and not yet
	 * collected, shown under the cards and never summed into revenue.
	 *
	 * @return array<string, array<string, float|int|null>>
	 */
	private function get_kpis( string $start, string $end, string $prior_start, string $prior_end ): array {
		$revenue_now   = TransactionService::get_revenue( $start, $end );
		$revenue_prior = TransactionService::get_revenue( $prior_start, $prior_end );

		$bookings_now   = $this->count_confirmed_bookings( $start, $end );
		$bookings_prior = $this->count_confirmed_bookings( $prior_start, $prior_end );

		$new_clients_now   = $this->count_new_clients( $start, $end );
		$new_clients_prior = $this->count_new_clients( $prior_start, $prior_end );

		// One definition of a member, shared with the Memberships section,
		// ARPM and churn (catalog §13.1): past-due members in grace count.
		$active_now   = MembershipsReport::count_active_at( $end );
		$active_prior = MembershipsReport::count_active_at( $prior_end );

		$fill_now   = $this->avg_fill_rate( $start, $end );
		$fill_prior = $this->avg_fill_rate( $prior_start, $prior_end );

		return [
			'revenue'         => [
				'value' => $revenue_now,
				'prior' => $revenue_prior,
				'delta' => $this->compute_delta( $revenue_now, $revenue_prior ),
			],
			'bookings'        => [
				'value' => $bookings_now,
				'prior' => $bookings_prior,
				'delta' => $this->compute_delta( (float) $bookings_now, (float) $bookings_prior ),
			],
			'new_clients'     => [
				'value' => $new_clients_now,
				'prior' => $new_clients_prior,
				'delta' => $this->compute_delta( (float) $new_clients_now, (float) $new_clients_prior ),
			],
			'active_members'  => [
				'value' => $active_now,
				'prior' => $active_prior,
				'delta' => $this->compute_delta( (float) $active_now, (float) $active_prior ),
			],
			'fill_rate'       => [
				'value' => $fill_now,
				'prior' => $fill_prior,
				'delta' => $this->compute_delta( $fill_now, $fill_prior ),
			],
			// Not a card and never revenue (#254): money booked with no
			// online payment and not yet collected. render_kpi_bar() shows it
			// as a line under the cards when there is any.
			'owed_at_door'    => PayAtDoor::outstanding( $start, $end ),
			// Alt payment methods: off-platform money collected in the range,
			// by how it arrived (cash / check / Venmo / Zelle / Other). Shown
			// as a caption under the cards, beside the owed line.
			'collected_offline' => PayAtDoor::collected_by_method( $start, $end ),
		];
	}

	private function count_confirmed_bookings( string $start, string $end ): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				 WHERE status IN ( 'confirmed', 'attended', 'no_show', 'late_cancel' )
				 AND created_at BETWEEN %s AND %s AND ( %d = 1 OR is_demo = 0 )",
				DbTables::bookings(),
				$start,
				$end,
				DemoFilter::flag()
			)
		);
	}

	/**
	 * Counts clients whose first-ever booking falls inside the window.
	 * Considers all non-cancelled booking statuses to define "first booking".
	 */
	private function count_new_clients( string $start, string $end ): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM (
					SELECT client_id, MIN( created_at ) AS first_booking
					FROM %i
					WHERE status IN ( 'confirmed', 'attended', 'no_show', 'late_cancel' )
					AND client_id IS NOT NULL AND ( %d = 1 OR is_demo = 0 )
					GROUP BY client_id
					HAVING first_booking BETWEEN %s AND %s
				) AS firsts",
				DbTables::bookings(),
				DemoFilter::flag(),
				$start,
				$end
			)
		);
	}

	// ---------------------------------------------------------------------
	// Business Snapshot (v0.7.66 — rule 131)
	// ---------------------------------------------------------------------

	/**
	 * Builds the four headline metrics shown in the top-of-page snapshot.
	 * Always rolling 30 days from "now" — independent of the date-range
	 * selector that drives the rest of the page. Returns flat scalars so
	 * the renderer can format without branching on shape.
	 *
	 * Card set per docs/reports-kpi-catalog.md §1 (locked v1.0):
	 *   - Revenue, last 30 days        (sum of completed revenue txns)
	 *   - Bookings, last 30 days       (confirmed + terminal booking states)
	 *   - Active clients, last 30 days (distinct client_id with a booking)
	 *   - Class fill rate, last 30 days (sessions seat-fill % in window)
	 *
	 * Replaces the v0.7.66 set (Total Sales / Attendance / New Clients /
	 * Top Pricing Option). The Top Pricing Option metric isn't gone —
	 * `top_pricing_option_in_window()` lives on as a private helper and
	 * feeds v1.2's Revenue drilldown "Top performers" card.
	 *
	 * @return array{
	 *   revenue:           float,
	 *   bookings:          int,
	 *   active_clients:    int,
	 *   class_fill_rate:   float,
	 * }
	 */
	private function get_snapshot( int $days = 30 ): array {
		$now   = current_time( 'mysql', true );
		$start = gmdate( 'Y-m-d H:i:s', strtotime( $now . ' -' . max( 1, $days ) . ' days' ) );

		return [
			'revenue'         => TransactionService::get_revenue( $start, $now ),
			'bookings'        => $this->count_confirmed_bookings( $start, $now ),
			'active_clients'  => $this->count_active_clients( $start, $now ),
			'class_fill_rate' => $this->avg_fill_rate( $start, $now ),
		];
	}

	/**
	 * Distinct clients with at least one confirmed booking in the window.
	 * Includes terminal lifecycle states (attended / no_show / late_cancel)
	 * because the catalog defines "active clients" as anyone who booked
	 * at least once — whether they ultimately showed up or not.
	 */
	private function count_active_clients( string $start, string $end ): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT( DISTINCT client_id ) FROM %i
				 WHERE status IN ( 'confirmed', 'attended', 'no_show', 'late_cancel' )
				 AND client_id IS NOT NULL
				 AND created_at BETWEEN %s AND %s AND ( %d = 1 OR is_demo = 0 )",
				DbTables::bookings(),
				$start,
				$end,
				DemoFilter::flag()
			)
		);
	}

	/**
	 * Most-purchased ggrove_package title in the window, ranked by row count
	 * (not revenue) so the answer reflects what people are buying, not
	 * what they're spending the most on — a single $500 membership
	 * shouldn't outrank ten $20 drop-in packs in this metric.
	 *
	 * Queries gg_transactions for completed purchase / membership /
	 * membership_renewal rows joined to wp_posts via package_id. Rule 32
	 * keeps reporting away from gg_client_packages, so this routes
	 * through the financial-event source.
	 *
	 * @return array{label: string, count: int}
	 */
	/**
	 * Top pricing option (package / membership) BY REVENUE in the window.
	 * v0.7.123: shape changed from `{label, count}` to `{label, revenue}`
	 * to match catalog §3 Card 1 spec — "name + revenue figure". The
	 * count-based version was kept around since v0.7.117 for v1.2 use
	 * (rule 131 note); the count is no longer surfaced anywhere.
	 *
	 * @return array{label: string, revenue: float}
	 */
	private function top_pricing_option_in_window( string $start, string $end ): array {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT p.post_title AS label, COALESCE( SUM( t.amount ), 0 ) AS revenue
			 FROM %i t
			 INNER JOIN {$wpdb->posts} p ON p.ID = t.package_id
			 WHERE t.type IN ( 'purchase', 'membership', 'membership_renewal' )
			 AND t.status = 'completed'
			 AND t.amount > 0
			 AND t.package_id > 0
			 AND t.created_at BETWEEN %s AND %s AND ( %d = 1 OR t.is_demo = 0 )
			 GROUP BY p.ID
			 ORDER BY revenue DESC, t.created_at DESC
			 LIMIT 1",
			DbTables::transactions(),
			$start,
			$end,
			DemoFilter::flag()
		) );

		if ( ! $row ) {
			return [ 'label' => '', 'revenue' => 0.0 ];
		}

		return [
			'label'   => (string) $row->label,
			'revenue' => (float) $row->revenue,
		];
	}

	/**
	 * Top class category by revenue in the window. Attribution: only
	 * booking-linked revenue (`booking_payment`, `invoice_payment`) — those
	 * trace to a session → class → category. Package revenue (`purchase`,
	 * `membership`, etc.) isn't class-attributable since packages span
	 * many classes, so it's excluded from this metric.
	 *
	 * Multi-category classes: revenue attributes to the FIRST term only
	 * (matches the `LabelHelper::class_*_for()` disambiguation pattern per
	 * rule 124). Same convention used by the badge tags.
	 *
	 * @return array{label: string, revenue: float}
	 */
	private function top_class_category_in_window( string $start, string $end ): array {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT terms.name AS label, COALESCE( SUM( t.amount ), 0 ) AS revenue
			 FROM %i t
			 INNER JOIN %i b ON b.id = t.booking_id
			 INNER JOIN %i s ON s.id = b.session_id
			 INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = s.class_id
			 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
				AND tt.taxonomy = 'ggrove_class_category'
			 INNER JOIN {$wpdb->terms} terms ON terms.term_id = tt.term_id
			 WHERE t.type IN ( 'booking_payment', 'invoice_payment' )
			 AND t.status = 'completed'
			 AND t.amount > 0
			 AND t.booking_id > 0
			 AND t.created_at BETWEEN %s AND %s AND ( %d = 1 OR t.is_demo = 0 )
			 GROUP BY terms.term_id
			 ORDER BY revenue DESC
			 LIMIT 1",
			DbTables::transactions(),
			DbTables::bookings(),
			DbTables::sessions(),
			$start,
			$end,
			DemoFilter::flag()
		) );

		if ( ! $row ) {
			return [ 'label' => '', 'revenue' => 0.0 ];
		}

		return [
			'label'   => (string) $row->label,
			'revenue' => (float) $row->revenue,
		];
	}

	/**
	 * Top instructor by revenue in the window. Attribution: same booking-
	 * linked revenue scope as `top_class_category_in_window()`. Uses
	 * `sessions.instructor_id` (the class-level instructor of record per
	 * rule 51 — "instructor_id always holds the original class instructor
	 * for series reporting integrity") rather than `sub_instructor_id`,
	 * since the catalog asks for revenue *attributed* to the instructor
	 * who owns the series, not whoever physically taught a one-off sub
	 * session.
	 *
	 * @return array{label: string, revenue: float}
	 */
	private function top_instructor_by_revenue_in_window( string $start, string $end ): array {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT p.post_title AS label, COALESCE( SUM( t.amount ), 0 ) AS revenue
			 FROM %i t
			 INNER JOIN %i b ON b.id = t.booking_id
			 INNER JOIN %i s ON s.id = b.session_id
			 INNER JOIN {$wpdb->posts} p ON p.ID = s.instructor_id
				AND p.post_type = 'ggrove_instructor'
			 WHERE t.type IN ( 'booking_payment', 'invoice_payment' )
			 AND t.status = 'completed'
			 AND t.amount > 0
			 AND t.booking_id > 0
			 AND s.instructor_id > 0
			 AND t.created_at BETWEEN %s AND %s AND ( %d = 1 OR t.is_demo = 0 )
			 GROUP BY p.ID
			 ORDER BY revenue DESC
			 LIMIT 1",
			DbTables::transactions(),
			DbTables::bookings(),
			DbTables::sessions(),
			$start,
			$end,
			DemoFilter::flag()
		) );

		if ( ! $row ) {
			return [ 'label' => '', 'revenue' => 0.0 ];
		}

		return [
			'label'   => (string) $row->label,
			'revenue' => (float) $row->revenue,
		];
	}

	/**
	 * Revenue by class category, ranked. Same attribution rules as
	 * `top_class_category_in_window()` — booking-linked revenue only,
	 * first category per class. Returns ALL categories with > 0 revenue;
	 * the render method can slice / cap as needed.
	 *
	 * @return array<int, array{label: string, revenue: float, share: float}>
	 */
	private function revenue_by_category( string $start, string $end ): array {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT terms.name AS label, COALESCE( SUM( t.amount ), 0 ) AS revenue
			 FROM %i t
			 INNER JOIN %i b ON b.id = t.booking_id
			 INNER JOIN %i s ON s.id = b.session_id
			 INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = s.class_id
			 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
				AND tt.taxonomy = 'ggrove_class_category'
			 INNER JOIN {$wpdb->terms} terms ON terms.term_id = tt.term_id
			 WHERE t.type IN ( 'booking_payment', 'invoice_payment' )
			 AND t.status = 'completed'
			 AND t.amount > 0
			 AND t.booking_id > 0
			 AND t.created_at BETWEEN %s AND %s AND ( %d = 1 OR t.is_demo = 0 )
			 GROUP BY terms.term_id
			 ORDER BY revenue DESC",
			DbTables::transactions(),
			DbTables::bookings(),
			DbTables::sessions(),
			$start,
			$end,
			DemoFilter::flag()
		) );

		if ( ! is_array( $rows ) || empty( $rows ) ) {
			return [];
		}

		$total = 0.0;
		foreach ( $rows as $row ) {
			$total += (float) $row->revenue;
		}

		$out = [];
		foreach ( $rows as $row ) {
			$revenue = (float) $row->revenue;
			$out[]   = [
				'label'   => (string) $row->label,
				'revenue' => $revenue,
				'share'   => $total > 0 ? ( $revenue / $total ) * 100.0 : 0.0,
			];
		}

		return $out;
	}

	/**
	 * Recurring vs one-time revenue split per catalog §3 Card 3.
	 * - Recurring: class packs (`purchase`), memberships (`membership`),
	 *   membership renewals (`membership_renewal`) — predictable income
	 *   from ongoing customer relationships.
	 * - One-time: drop-in payments (`booking_payment`), invoice payments
	 *   (`invoice_payment`), course enrollments (`enrollment_purchase`).
	 *
	 * Refunds intentionally NOT subtracted here — Card 5 (Refund rate)
	 * surfaces the refund signal separately. This card is about revenue
	 * mix, not net.
	 *
	 * Late fees (tuition billing step 5, 1.236.0) are their OWN bucket, never
	 * recurring: a `next_invoice` fee is collected inside a membership renewal
	 * row, so it is taken back out of recurring here, in the period it was
	 * collected (`settled_at`); an `own_invoice` fee is its own
	 * `late_fee_payment` row and goes straight to the bucket.
	 *
	 * @return array{recurring: float, one_time: float, late_fees: float, recurring_share: float}
	 */
	private function recurring_vs_one_time( string $start, string $end ): array {
		global $wpdb;

		$recurring = (float) $wpdb->get_var( $wpdb->prepare(
			"SELECT COALESCE( SUM( amount ), 0 )
			 FROM %i
			 WHERE type IN ( 'purchase', 'membership', 'membership_renewal' )
			 AND status = 'completed'
			 AND amount > 0
			 AND created_at BETWEEN %s AND %s AND ( %d = 1 OR is_demo = 0 )",
			DbTables::transactions(),
			$start,
			$end,
			DemoFilter::flag()
		) );

		$one_time = (float) $wpdb->get_var( $wpdb->prepare(
			"SELECT COALESCE( SUM( amount ), 0 )
			 FROM %i
			 WHERE type IN ( 'booking_payment', 'invoice_payment', 'enrollment_purchase' )
			 AND status = 'completed'
			 AND amount > 0
			 AND created_at BETWEEN %s AND %s AND ( %d = 1 OR is_demo = 0 )",
			DbTables::transactions(),
			$start,
			$end,
			DemoFilter::flag()
		) );

		$fees      = $this->late_fees_in_window( $start, $end );
		$recurring = max( 0.0, $recurring - $fees['inside_renewals'] );
		$late_fees = $fees['inside_renewals'] + $fees['own_invoices'];

		$total = $recurring + $one_time + $late_fees;
		$share = $total > 0 ? ( $recurring / $total ) * 100.0 : 0.0;

		return [
			'recurring'       => $recurring,
			'one_time'        => $one_time,
			'late_fees'       => $late_fees,
			'recurring_share' => $share,
		];
	}

	/**
	 * Late fees COLLECTED in a window (tuition billing step 5): those that
	 * rode a renewal (completed `late_fee` rows, by `settled_at` — or
	 * created_at for fees settled before 1.236.0 recorded it), and paid fee
	 * invoices (`late_fee_payment`).
	 *
	 * @return array{inside_renewals: float, own_invoices: float}
	 */
	private function late_fees_in_window( string $start, string $end ): array {
		global $wpdb;

		$inside = (float) $wpdb->get_var( $wpdb->prepare(
			"SELECT COALESCE( SUM( amount ), 0 )
			 FROM %i
			 WHERE type = 'late_fee'
			 AND status = 'completed'
			 AND meta NOT LIKE %s
			 AND COALESCE( JSON_UNQUOTE( JSON_EXTRACT( meta, '$.settled_at' ) ), created_at ) BETWEEN %s AND %s
			 AND ( %d = 1 OR is_demo = 0 )",
			DbTables::transactions(),
			'%' . $wpdb->esc_like( 'fee_invoice_id' ) . '%',
			$start,
			$end,
			DemoFilter::flag()
		) );

		$own = (float) $wpdb->get_var( $wpdb->prepare(
			"SELECT COALESCE( SUM( amount ), 0 )
			 FROM %i
			 WHERE type = 'late_fee_payment'
			 AND status = 'completed'
			 AND amount > 0
			 AND created_at BETWEEN %s AND %s AND ( %d = 1 OR is_demo = 0 )",
			DbTables::transactions(),
			$start,
			$end,
			DemoFilter::flag()
		) );

		return [
			'inside_renewals' => $inside,
			'own_invoices'    => $own,
		];
	}

	/**
	 * The Late fees card: fees ADDED in the window by where they stand now —
	 * collected, still owed, waived (tuition billing §4 "its own bucket").
	 *
	 * @return array{added: float, collected: float, owed: float, waived: float}
	 */
	private function late_fee_summary( string $start, string $end ): array {
		global $wpdb;

		$rows = (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT status, COALESCE( SUM( amount ), 0 ) AS total
			 FROM %i
			 WHERE type = 'late_fee'
			 AND created_at BETWEEN %s AND %s AND ( %d = 1 OR is_demo = 0 )
			 GROUP BY status",
			DbTables::transactions(),
			$start,
			$end,
			DemoFilter::flag()
		) );

		$out = [
			'added'     => 0.0,
			'collected' => 0.0,
			'owed'      => 0.0,
			'waived'    => 0.0,
		];
		foreach ( $rows as $row ) {
			$total = (float) $row->total;
			$key   = match ( (string) $row->status ) {
				'completed' => 'collected',
				'pending'   => 'owed',
				'waived'    => 'waived',
				default     => '',
			};
			if ( '' !== $key ) {
				$out[ $key ] += $total;
			}
			if ( 'waived' !== (string) $row->status ) {
				$out['added'] += $total;
			}
		}

		return $out;
	}

	/**
	 * Average Revenue Per Active Member (ARPM) per catalog §3 Card 4.
	 * Boutique benchmark per catalog: $150–$250/month.
	 *
	 * Denominator: the Active memberships KPI figure for the window's end —
	 * MembershipsReport::count_active_at(), the one definition of a member
	 * (catalog §13.1). It used to divide by every client holding ANY
	 * active client package, class packs included, so a studio selling
	 * packs saw its ARPM shrink.
	 *
	 * Revenue numerator: gross revenue from the standard whitelist
	 * (matches `TransactionService::REVENUE_TYPES`). Refunds are NOT
	 * subtracted — ARPM is a gross-per-head metric.
	 *
	 * Returns 0.0 when no active members exist in the window (the
	 * render method translates 0 to the em-dash empty state via
	 * `format_kpi_value`).
	 */
	private function arpm( string $start, string $end ): float {
		$active_members = MembershipsReport::count_active_at( $end );

		if ( $active_members <= 0 ) {
			return 0.0;
		}

		return TransactionService::get_revenue( $start, $end ) / $active_members;
	}

	/**
	 * Refund rate (% of gross revenue refunded) per catalog §3 Card 5.
	 * Watch list above 3% per catalog.
	 *
	 * Uses the canonical gross-revenue whitelist for consistency
	 * (`purchase` / `membership` /
	 * `membership_renewal` / `booking_payment` / `invoice_payment`), same
	 * positive-amount filter, same date window.
	 */
	private function refund_rate( string $start, string $end ): float {
		global $wpdb;

		$gross = (float) $wpdb->get_var( $wpdb->prepare(
			"SELECT COALESCE( SUM( amount ), 0 )
			 FROM %i
			 WHERE type IN ( 'purchase', 'membership', 'membership_renewal', 'booking_payment', 'invoice_payment' )
			 AND status = 'completed'
			 AND amount > 0
			 AND created_at BETWEEN %s AND %s AND ( %d = 1 OR is_demo = 0 )",
			DbTables::transactions(),
			$start,
			$end,
			DemoFilter::flag()
		) );

		if ( $gross <= 0 ) {
			return 0.0;
		}

		$refunds = (float) $wpdb->get_var( $wpdb->prepare(
			"SELECT COALESCE( SUM( ABS( amount ) ), 0 )
			 FROM %i
			 WHERE type = 'refund'
			 AND status = 'completed'
			 AND created_at BETWEEN %s AND %s AND ( %d = 1 OR is_demo = 0 )",
			DbTables::transactions(),
			$start,
			$end,
			DemoFilter::flag()
		) );

		return ( $refunds / $gross ) * 100.0;
	}

	// ---------------------------------------------------------------------
	// v1.2 Classes drilldown tab (catalog §4)
	// ---------------------------------------------------------------------

	/**
	 * Card 1 — Top classes by revenue (catalog §4.1). Booking-linked revenue
	 * only (booking_payment + invoice_payment), same attribution scope as
	 * revenue_by_category() — package / membership revenue spans multiple
	 * classes and isn't attributable to one. Includes per-class booking
	 * count + derived average price.
	 *
	 * @return array<int, object{class_id:int, class_name:?string, revenue:float, bookings:int, avg_price:float}>
	 */
	private function top_classes_by_revenue( string $start, string $end ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT
					s.class_id,
					p.post_title AS class_name,
					COALESCE( SUM( t.amount ), 0 ) AS revenue,
					COUNT( DISTINCT t.booking_id ) AS bookings
				 FROM %i t
				 INNER JOIN %i b ON b.id = t.booking_id
				 INNER JOIN %i s ON s.id = b.session_id
				 LEFT JOIN {$wpdb->prefix}posts p ON p.ID = s.class_id
				 WHERE t.type IN ( 'booking_payment', 'invoice_payment' )
				 AND t.status = 'completed'
				 AND t.amount > 0
				 AND t.booking_id > 0
				 AND t.created_at BETWEEN %s AND %s AND ( %d = 1 OR t.is_demo = 0 )
				 GROUP BY s.class_id, p.post_title
				 ORDER BY revenue DESC
				 LIMIT 10",
				DbTables::transactions(),
				DbTables::bookings(),
				DbTables::sessions(),
				$start,
				$end,
				DemoFilter::flag()
			)
		);

		if ( ! is_array( $rows ) ) {
			return [];
		}

		foreach ( $rows as $row ) {
			$row->class_id  = (int) $row->class_id;
			$row->revenue   = (float) $row->revenue;
			$row->bookings  = (int) $row->bookings;
			$row->avg_price = $row->bookings > 0 ? $row->revenue / $row->bookings : 0.0;
		}

		return $rows;
	}

	/**
	 * Card 2 — Top classes by bookings (catalog §4.2). Ranked by confirmed
	 * booking count whose session ran in the window (session-anchored, like
	 * booking health). Average occupancy is the per-class weighted fill of
	 * those sessions (SUM seats_taken / SUM capacity), fetched separately and
	 * merged by class_id so the booking JOIN can't double-count capacity.
	 * avg_occupancy is null for unlimited-capacity classes (no meaningful %).
	 *
	 * @return array<int, object{class_id:int, class_name:?string, bookings:int, avg_occupancy:?float}>
	 */
	private function top_classes_by_bookings( string $start, string $end ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT
					s.class_id,
					p.post_title AS class_name,
					COUNT(*) AS bookings
				 FROM %i b
				 INNER JOIN %i s ON s.id = b.session_id
				 LEFT JOIN {$wpdb->prefix}posts p ON p.ID = s.class_id
				 WHERE s.start_datetime BETWEEN %s AND %s
				 AND b.status IN ( 'confirmed', 'attended', 'no_show', 'late_cancel' ) AND ( %d = 1 OR b.is_demo = 0 )
				 GROUP BY s.class_id, p.post_title
				 ORDER BY bookings DESC
				 LIMIT 10",
				DbTables::bookings(),
				DbTables::sessions(),
				$start,
				$end,
				DemoFilter::flag()
			)
		);

		if ( ! is_array( $rows ) || empty( $rows ) ) {
			return [];
		}

		$occ_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT
					class_id,
					COALESCE( SUM( seats_taken ), 0 ) AS taken,
					COALESCE( SUM( capacity ), 0 ) AS cap
				 FROM %i
				 WHERE status IN ( 'scheduled', 'completed' )
				 AND start_datetime BETWEEN %s AND %s AND ( %d = 1 OR is_demo = 0 )
				 GROUP BY class_id",
				DbTables::sessions(),
				$start,
				$end,
				DemoFilter::flag()
			)
		);

		// Occupancy is null (not 0) for unlimited-capacity classes — "% full"
		// is undefined when there's no cap, so the renderer shows an em-dash
		// instead of a misleading 0.0%.
		$occ = [];
		foreach ( (array) $occ_rows as $o ) {
			$cap = (float) $o->cap;
			$occ[ (int) $o->class_id ] = $cap > 0 ? ( (float) $o->taken / $cap ) * 100.0 : null;
		}

		foreach ( $rows as $row ) {
			$row->class_id      = (int) $row->class_id;
			$row->bookings      = (int) $row->bookings;
			$row->avg_occupancy = array_key_exists( $row->class_id, $occ ) ? $occ[ $row->class_id ] : null;
		}

		return $rows;
	}

	/**
	 * Card 3 — Class fill heatmap (catalog §4.3, the showcase card). Average
	 * class occupancy by local day-of-week × hour-of-day.
	 *
	 * Sessions are stored UTC (rule 5); the heatmap is a local-time view
	 * ("Tuesdays at 6pm"), so each session is converted to the site timezone
	 * via DateTimeHelper before bucketing (rule 47 — string tz). Per-session
	 * conversion keeps DST-crossing periods accurate rather than applying one
	 * fixed offset across the whole range.
	 *
	 * Grid keyed [dow 1-7 (Mon-Sun)][hour 0-23] => {taken, cap, sessions, fill}.
	 * Only hours that actually carry sessions define the rendered row range
	 * (min_hour..max_hour) so the grid stays tight to real hours of operation.
	 *
	 * @return array{
	 *   grid: array<int, array<int, array{taken:float, cap:float, sessions:int, fill:float}>>,
	 *   min_hour: int,
	 *   max_hour: int,
	 *   has_data: bool
	 * }
	 */
	private function class_fill_heatmap( string $start, string $end ): array {
		global $wpdb;

		$sessions = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT start_datetime, seats_taken, capacity
				 FROM %i
				 WHERE status IN ( 'scheduled', 'completed' )
				 AND capacity > 0
				 AND start_datetime BETWEEN %s AND %s AND ( %d = 1 OR is_demo = 0 )",
				DbTables::sessions(),
				$start,
				$end,
				DemoFilter::flag()
			)
		);

		$grid     = [];
		$min_hour = null;
		$max_hour = null;
		$tz       = DateTimeHelper::get_site_timezone();

		foreach ( (array) $sessions as $row ) {
			$local = DateTimeHelper::to_local( DateTimeHelper::from_db( (string) $row->start_datetime ), $tz );
			$dow   = (int) $local->format( 'N' ); // 1 (Mon) .. 7 (Sun)
			$hour  = (int) $local->format( 'G' ); // 0 .. 23

			if ( ! isset( $grid[ $dow ][ $hour ] ) ) {
				$grid[ $dow ][ $hour ] = [ 'taken' => 0.0, 'cap' => 0.0, 'sessions' => 0, 'fill' => 0.0 ];
			}

			$grid[ $dow ][ $hour ]['taken']    += (float) $row->seats_taken;
			$grid[ $dow ][ $hour ]['cap']      += (float) $row->capacity;
			$grid[ $dow ][ $hour ]['sessions'] += 1;

			$min_hour = null === $min_hour ? $hour : min( $min_hour, $hour );
			$max_hour = null === $max_hour ? $hour : max( $max_hour, $hour );
		}

		foreach ( $grid as $dow => $hours ) {
			foreach ( $hours as $hour => $cell ) {
				$grid[ $dow ][ $hour ]['fill'] = $cell['cap'] > 0
					? ( $cell['taken'] / $cell['cap'] ) * 100.0
					: 0.0;
			}
		}

		$has_data = null !== $min_hour;

		return [
			'grid'     => $grid,
			'min_hour' => $has_data ? (int) $min_hour : 0,
			'max_hour' => $has_data ? (int) $max_hour : 0,
			'has_data' => $has_data,
		];
	}

	/**
	 * Card 4 — No-show rate by class (catalog §4.4). Percentage of booked
	 * spots that didn't check in, ranked by class. Above 15% suggests pricing
	 * or scheduling review. The min-bookings floor (NO_SHOW_MIN_BOOKINGS)
	 * keeps tiny-sample classes from topping the list on a single no-show.
	 * No-show rate by class, surfaced on the Classes tab.
	 *
	 * @return array<int, object{class_id:int, class_name:?string, bookings:int, no_shows:int, no_show_rate:float}>
	 */
	private function no_show_rate_by_class( string $start, string $end ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT
					s.class_id,
					p.post_title AS class_name,
					COUNT(*) AS bookings,
					SUM( CASE WHEN b.status = 'no_show' THEN 1 ELSE 0 END ) AS no_shows
				 FROM %i b
				 INNER JOIN %i s ON s.id = b.session_id
				 LEFT JOIN {$wpdb->prefix}posts p ON p.ID = s.class_id
				 WHERE s.start_datetime BETWEEN %s AND %s
				 AND b.status IN ( 'attended', 'no_show', 'late_cancel' ) AND ( %d = 1 OR b.is_demo = 0 )
				 GROUP BY s.class_id, p.post_title
				 HAVING bookings >= %d
				 ORDER BY ( SUM( CASE WHEN b.status = 'no_show' THEN 1 ELSE 0 END ) / COUNT(*) ) DESC,
				          bookings DESC
				 LIMIT 10",
				DbTables::bookings(),
				DbTables::sessions(),
				$start,
				$end,
				DemoFilter::flag(),
				self::NO_SHOW_MIN_BOOKINGS
			)
		);

		if ( ! is_array( $rows ) ) {
			return [];
		}

		foreach ( $rows as $row ) {
			$row->class_id     = (int) $row->class_id;
			$row->bookings     = (int) $row->bookings;
			$row->no_shows     = (int) $row->no_shows;
			$row->no_show_rate = $row->bookings > 0 ? ( $row->no_shows / $row->bookings ) * 100.0 : 0.0;
		}

		return $rows;
	}

	/**
	 * Card 5 — Waitlist conversion (catalog §4.5). Of all waitlist offers that
	 * reached a terminal outcome this period (accepted / declined / expired),
	 * the share that converted to a booking ('accepted'). Rows still 'waiting'
	 * never got an offer and are excluded from the denominator. Session-
	 * anchored to the window (join on sessions.start_datetime) so it tracks
	 * the same period as the rest of the tab.
	 *
	 * @return array{converted:int, offers:int, rate:float}
	 */
	private function waitlist_conversion( string $start, string $end ): array {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
					SUM( CASE WHEN w.status = 'accepted' THEN 1 ELSE 0 END ) AS converted,
					SUM( CASE WHEN w.status IN ( 'accepted', 'declined', 'expired' ) THEN 1 ELSE 0 END ) AS offers
				 FROM %i w
				 INNER JOIN %i s ON s.id = w.session_id
				 WHERE s.start_datetime BETWEEN %s AND %s AND ( %d = 1 OR s.is_demo = 0 )",
				DbTables::waitlist(),
				DbTables::sessions(),
				$start,
				$end,
				DemoFilter::flag()
			)
		);

		$converted = $row ? (int) $row->converted : 0;
		$offers    = $row ? (int) $row->offers : 0;

		return [
			'converted' => $converted,
			'offers'    => $offers,
			'rate'      => $offers > 0 ? ( $converted / $offers ) * 100.0 : 0.0,
		];
	}

	// ---------------------------------------------------------------------
	// v1.2 Clients drilldown tab (catalog §5)
	// ---------------------------------------------------------------------

	/**
	 * Card 3 — Client retention rate (catalog §5.3). Of the clients active in
	 * the prior equivalent period, the share that booked again in the current
	 * period. 0 when there were no prior-period clients to retain.
	 */
	private function client_retention_rate( string $prior_start, string $prior_end, string $start, string $end ): float {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS prior,
				        SUM( CASE WHEN cur.client_id IS NOT NULL THEN 1 ELSE 0 END ) AS retained
				 FROM (
				   SELECT DISTINCT client_id FROM %i
				   WHERE status IN ( 'confirmed', 'attended', 'no_show', 'late_cancel' )
				     AND client_id IS NOT NULL
				     AND created_at BETWEEN %s AND %s AND ( %d = 1 OR is_demo = 0 )
				 ) p
				 LEFT JOIN (
				   SELECT DISTINCT client_id FROM %i
				   WHERE status IN ( 'confirmed', 'attended', 'no_show', 'late_cancel' )
				     AND client_id IS NOT NULL
				     AND created_at BETWEEN %s AND %s AND ( %d = 1 OR is_demo = 0 )
				 ) cur ON cur.client_id = p.client_id",
				DbTables::bookings(),
				$prior_start,
				$prior_end,
				DemoFilter::flag(),
				DbTables::bookings(),
				$start,
				$end,
				DemoFilter::flag()
			)
		);

		$prior    = $row ? (int) $row->prior : 0;
		$retained = $row ? (int) $row->retained : 0;

		return $prior > 0 ? ( $retained / $prior ) * 100.0 : 0.0;
	}

	/**
	 * Card 5 (left) — Average lifetime value (catalog §5.5). All-time revenue
	 * divided by the number of clients who have booked at least once.
	 */
	private function client_lifetime_value(): float {
		global $wpdb;

		$revenue = (float) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE( SUM( amount ), 0 ) FROM %i
				 WHERE FIND_IN_SET( type, %s ) AND status = 'completed' AND amount > 0 AND ( %d = 1 OR is_demo = 0 )",
				DbTables::transactions(),
				implode( ',', TransactionService::REVENUE_TYPES ),
				DemoFilter::flag()
			)
		);

		$clients = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT( DISTINCT client_id ) FROM %i
			 WHERE status IN ( 'confirmed', 'attended', 'no_show', 'late_cancel' ) AND client_id IS NOT NULL AND ( %d = 1 OR is_demo = 0 )", DbTables::bookings(), DemoFilter::flag() ));

		return $clients > 0 ? $revenue / $clients : 0.0;
	}

	/**
	 * Card 5 (right) — Top clients by all-time revenue (catalog §5.5). Name +
	 * lifetime revenue + last booking date. client_id is gg_clients.id (rule
	 * 35); display name comes through gg_clients → wp_users.
	 *
	 * @return array<int, object{client_id:int, user_id:?int, display_name:?string, revenue:float, last_at:?string}>
	 */
	private function top_clients_by_revenue( int $limit = 5 ): array {
		global $wpdb;

		// Placeholder order after the three tables: the revenue type list, the demo flag, LIMIT.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT c.id AS client_id, c.user_id,
				        COALESCE(
				          NULLIF( u.display_name, '' ),
				          NULLIF( c.name, '' ),
				          NULLIF( hp.name, '' )
				        ) AS display_name,
				        COALESCE( SUM( t.amount ), 0 ) AS revenue,
				        ( SELECT MAX( b.created_at ) FROM %i b
				          WHERE b.client_id = c.id
				            AND b.status IN ( 'confirmed', 'attended', 'no_show', 'late_cancel' ) ) AS last_at
				 FROM %i t
				 INNER JOIN %i c ON c.id = t.client_id
				 LEFT JOIN {$wpdb->users} u ON u.ID = c.user_id
				 LEFT JOIN %i hp ON hp.id = c.household_parent_id
				 WHERE FIND_IN_SET( t.type, %s ) AND t.status = 'completed' AND t.amount > 0 AND ( %d = 1 OR t.is_demo = 0 )
				 GROUP BY c.id, c.user_id, display_name
				 ORDER BY revenue DESC
				 LIMIT %d",
				DbTables::bookings(),
				DbTables::transactions(),
				DbTables::clients(),
				DbTables::clients(),
				implode( ',', TransactionService::REVENUE_TYPES ),
				DemoFilter::flag(),
				$limit
			)
		);

		if ( ! is_array( $rows ) ) {
			return [];
		}
		foreach ( $rows as $r ) {
			$r->client_id = (int) $r->client_id;
			$r->revenue   = (float) $r->revenue;
		}
		return $rows;
	}

	// ---------------------------------------------------------------------
	// v1.2 Instructors drilldown tab (catalog §6)
	// ---------------------------------------------------------------------

	// ---------------------------------------------------------------------
	// v1.2 Promotions drilldown tab (catalog §8)
	// ---------------------------------------------------------------------

	// ---------------------------------------------------------------------
	// v1.2 Operations drilldown tab (catalog §7)
	// ---------------------------------------------------------------------

	/**
	 * Average fill rate (0-100) across sessions starting in the window.
	 * Uses SUM(seats_taken) / SUM(capacity) for a weighted average.
	 */
	private function avg_fill_rate( string $start, string $end ): float {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
				  COALESCE( SUM( seats_taken ), 0 ) AS taken,
				  COALESCE( SUM( capacity ), 0 )    AS cap
				 FROM %i
				 WHERE status IN ( 'scheduled', 'completed' )
				 AND start_datetime BETWEEN %s AND %s AND ( %d = 1 OR is_demo = 0 )",
				DbTables::sessions(),
				$start,
				$end,
				DemoFilter::flag()
			)
		);

		if ( ! $row || (int) $row->cap === 0 ) {
			return 0.0;
		}

		return ( (float) $row->taken / (float) $row->cap ) * 100.0;
	}


	// ---------------------------------------------------------------------
	// Monthly hours view (1.189.0)
	// ---------------------------------------------------------------------

	// ---------------------------------------------------------------------
	// CSV export (unchanged)
	// ---------------------------------------------------------------------

	public function export_csv(): void {
		check_ajax_referer( 'gather_grove_export_transactions', 'nonce' );

		if ( ! current_user_can( 'gg_view_reports' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'gather-grove-booking' ) );
		}

		$range     = sanitize_text_field( wp_unslash( $_POST['range'] ?? 'month' ) );
		$date_from = sanitize_text_field( wp_unslash( $_POST['date_from'] ?? '' ) );
		$date_to   = sanitize_text_field( wp_unslash( $_POST['date_to'] ?? '' ) );
		$type      = sanitize_text_field( wp_unslash( $_POST['type'] ?? 'all' ) );

		[ $start, $end ] = $this->resolve_date_range( $range, $date_from, $date_to );

		global $wpdb;

		// The optional type filter is a bindable flag inside ONE fixed
		// statement: 'all' disables the clause, anything else must match.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT
				  t.created_at AS date,
				  COALESCE(
				    NULLIF( u.display_name, '' ),
				    NULLIF( c.name, '' ),
				    NULLIF( hpu.display_name, '' ),
				    NULLIF( hp.name, '' )
				  ) AS client,
				  COALESCE(
				    NULLIF( u.user_email, '' ),
				    NULLIF( c.email, '' ),
				    NULLIF( hpu.user_email, '' ),
				    NULLIF( hp.email, '' )
				  ) AS email,
				  NULLIF( hp.name, '' ) AS payer,
				  p.post_title AS package,
				  t.type,
				  t.amount,
				  t.status,
				  t.stripe_id
				 FROM %i t
				 LEFT JOIN %i c
				   ON c.id = t.client_id
				 LEFT JOIN {$wpdb->prefix}users u
				   ON u.ID = c.user_id
				 LEFT JOIN %i hp
				   ON hp.id = c.household_parent_id
				 LEFT JOIN {$wpdb->prefix}users hpu
				   ON hpu.ID = hp.user_id
				 LEFT JOIN {$wpdb->prefix}posts p
				   ON t.package_id = p.ID
				 WHERE t.created_at BETWEEN %s AND %s AND ( %d = 1 OR t.is_demo = 0 )
				   AND ( %s = 'all' OR t.type = %s )
				 ORDER BY t.created_at DESC",
				DbTables::transactions(),
				DbTables::clients(),
				DbTables::clients(),
				$start,
				$end,
				DemoFilter::flag(),
				$type,
				$type
			),
			ARRAY_A
		);

		$lines = static function () use ( $rows ): \Generator {
			foreach ( $rows as $row ) {
				yield [
					! empty( $row['date'] ) ? wp_date( 'Y-m-d H:i:s', strtotime( $row['date'] . ' UTC' ) ) : '',
					$row['client'],
					$row['payer'] ?? '',
					$row['email'],
					$row['package'],
					$row['type'],
					number_format( (float) $row['amount'], 2 ),
					$row['status'],
					$row['stripe_id'],
				];
			}
		};

		Csv::stream(
			'gather-grove-transactions-' . gmdate( 'Y-m-d' ) . '.csv',
			[
				__( 'Date', 'gather-grove-booking' ),
				__( 'Client', 'gather-grove-booking' ),
				__( 'Paid By', 'gather-grove-booking' ),
				__( 'Email', 'gather-grove-booking' ),
				__( 'Package', 'gather-grove-booking' ),
				__( 'Type', 'gather-grove-booking' ),
				__( 'Amount', 'gather-grove-booking' ),
				__( 'Status', 'gather-grove-booking' ),
				__( 'Stripe ID', 'gather-grove-booking' ),
			],
			$lines()
		);
	}

	// ---------------------------------------------------------------------
	// Rendering
	// ---------------------------------------------------------------------

	private function render_page(
		array $snapshots,
		array $kpis,
		array $revenue_breakdown,
		array $classes_data,
		array $clients_v12_data,
		array $instructors_data,
		array $promotions_data,
		array $operations_data,
		array $transactions,
		int $total_rows,
		string $range,
		string $date_from,
		string $date_to,
		int $paged,
		string $type,
		string $comparison_label = '',
		string $filter_start = '',
		string $filter_end = ''
	): void {
		$currency = SettingsManager::get( 'general.currency', 'USD' );

		// Welcome card on TRUE first visit only — no bookings AND no
		// transactions across the entire lifetime of the install. The
		// bookings check is what makes studios running free / comp
		// drop-ins (which never write to gg_transactions per the
		// revenue whitelist in rule 32) see the snapshot + KPIs they
		// actually want instead of the welcome card. Either signal
		// alone means the studio is operating; only fresh installs
		// with literally nothing on file should land here.
		global $wpdb;
		$has_any_bookings     = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT 1 FROM %i LIMIT 1", DbTables::bookings() ));
		$has_any_transactions = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT 1 FROM %i LIMIT 1", DbTables::transactions() ));
		$has_any_data = ( $has_any_bookings || $has_any_transactions ) ? 1 : 0;

		Ui::page_open( __( 'Reports', 'gather-grove-booking' ), '', null, '', 'gg-booking-reports-wrap' );

		if ( 0 === $has_any_data ) {
			Ui::empty_state(
				__( 'No data to report on yet.', 'gather-grove-booking' ),
				__( 'Reports come alive once your studio starts taking bookings, selling packages, and processing payments. Revenue, booking health, client insights, and a full transaction log will all appear here automatically.', 'gather-grove-booking' ),
				sprintf(
					'<a href="%s" class="button button-primary">%s</a>',
					esc_url( admin_url( 'admin.php?page=gg-booking-dashboard' ) ),
					esc_html__( 'Back to Dashboard', 'gather-grove-booking' )
				),
				'📊'
			);
			Ui::page_close(); // Skip the rest of the page when empty.

			return;
		}
		?>

			<?php $this->render_snapshot( $snapshots, $currency ); ?>

			<?php
			// Revenue Trend is self-contained — it owns a rolling 30/90/365-day
			// window via its own pills and is NOT driven by the page filter. It
			// sits directly under the (also fixed-window) Snapshot and ABOVE the
			// filter so its independence reads from position alone.
			$this->render_revenue_hero( $currency );
			?>

			<?php $this->render_filters( $range, $date_from, $date_to, $type ); ?>

			<?php
			// Empty-state hierarchy (catalog §9.2). We're past day-zero here
			// (the studio has data somewhere), so distinguish a QUIET PERIOD
			// (nothing in the selected range) from PARTIAL DATA (the range
			// begins before the studio's first activity) — so the filtered
			// cards below read as intentional, not broken. Day-zero already
			// short-circuited to the welcome card above.
			$min_b          = $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(created_at) FROM %i', DbTables::bookings() ));
			$min_t          = $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(created_at) FROM %i', DbTables::transactions() ));
			$first_activity = min( array_filter( [ $min_b, $min_t ] ) ) ?: '';
			$win_start      = $filter_start . ' 00:00:00';
			$win_end        = $filter_end . ' 23:59:59';
			$window_has_data =
				$wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE created_at BETWEEN %s AND %s LIMIT 1', DbTables::bookings(), $win_start, $win_end ) )
				|| $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE created_at BETWEEN %s AND %s LIMIT 1', DbTables::transactions(), $win_start, $win_end ) );
			$first_display  = '' !== $first_activity ? date_i18n( (string) get_option( 'date_format' ), strtotime( $first_activity ) ) : '';
			?>
			<?php
			if ( ! $window_has_data ) {
				Ui::banner(
					sprintf(
						/* translators: %s: date the studio's history begins */
						__( 'No activity in the selected range. Your studio\'s history begins %s — widen the range or pick another period to see data here.', 'gather-grove-booking' ),
						$first_display
					),
					'info'
				);
			} elseif ( '' !== $first_activity && $win_start < $first_activity ) {
				Ui::banner(
					sprintf(
						/* translators: %s: date of the studio's first recorded activity */
						__( 'This range starts before your first recorded activity (%s); earlier dates simply have nothing to show.', 'gather-grove-booking' ),
						$first_display
					),
					'info'
				);
			}
			?>

			<?php $this->render_kpi_bar( $kpis, $currency, $comparison_label ); ?>

			<?php
			// Filter-driven "metric over time" chart (Phase 2). Free tier —
			
			// bar. It's the chart that follows the page filter (the Hero is
			// self-contained), so studios who change the filter still get a
			// trend that responds.
			$this->render_metric_chart( $filter_start, $filter_end, $currency );
			?>

			<?php
			// Reports → Memberships (1.237.0). Counts and the member list for
			// every studio; the analytics inside it follow the drill-down gate.
			
			
			?>

			<?php
			
			// path — the drill-down panels and the email export — carries the
			
			// WordPress.org build. The free build renders NOTHING in their
			// place — no locked-feature notice (wp.org Round 9: a locked-panel
			
			
			// Business Snapshot (rule 131), headline KPI bar, metric chart and
			// the transaction log stay free.
			

			$this->render_transaction_log( $transactions, $total_rows, $range, $date_from, $date_to, $paged, $type );

			

		Ui::page_close();
	}

	/**
	 * The transaction log: a collapsible, paginated table of every ledger
	 * row in the range, filtered by the type select above. Free in every
	 * build since 1.237.0 — it shows the same rows the transactions CSV
	 * already exported to everyone.
	 *
	 * @param array<int, object> $transactions This page of rows.
	 */
	private function render_transaction_log(
		array $transactions,
		int $total_rows,
		string $range,
		string $date_from,
		string $date_to,
		int $paged,
		string $type
	): void {
		$total_pages = (int) ceil( $total_rows / max( 1, self::TX_PER_PAGE ) );

		// Collapsed by default (Phase 3d). Auto-opens when a transaction
		// filter (type) or pagination is active so the section survives
		// the page reload those controls trigger — native <details>, no JS.
		$tx_active = ( '' !== (string) $type && 'all' !== (string) $type ) || (int) $paged > 1;
		?>
		<details class="gg-booking-reports-collapsible gg-booking-reports-collapsible--transactions"<?php echo $tx_active ? ' open' : ''; ?>>
			<summary class="gg-booking-reports-collapsible__summary"><?php esc_html_e( 'Transactions', 'gather-grove-booking' ); ?></summary>

			<?php
			Ui::card_open( '', '', '', 'gg-booking-card--table' );
			if ( empty( $transactions ) ) {
				Ui::empty_state( __( 'No transactions found for this period.', 'gather-grove-booking' ), '', '', '', true );
			} else {
				$this->render_transactions_table( $transactions, $range, $date_from, $date_to, $type, $paged, $total_pages, $total_rows );
			}
			Ui::card_close();
			?>
		</details>
		<?php
	}

	private function render_filters( string $range, string $date_from, string $date_to, string $type ): void {
		?>
		<?php Ui::card_open( '', '', '', 'gg-booking-reports-filters' ); ?>
			<form method="get" action="">
				<input type="hidden" name="page" value="gg-booking-reports">
				<?php Ui::toolbar_open(); ?>
					<select name="range" id="gg-booking-range-select">
						<?php
						// Catalog §9.4 — 12 presets with the Stripe-pattern
						// named relabeling for past periods ("Last April",
						// "Q1 2026", "2025"). Labels computed against
						// current "now" via get_preset_labels().
						foreach ( $this->get_preset_labels() as $val => $label ) {
							printf(
								'<option value="%s"%s>%s</option>',
								esc_attr( $val ),
								selected( $range, $val, false ),
								esc_html( $label )
							);
						}
						?>
					</select>

					<div id="gg-booking-custom-range" class="gg-booking-custom-range" style="display:<?php echo 'custom' === $range ? 'flex' : 'none'; ?>;">
						<input type="date" name="date_from" value="<?php echo esc_attr( $date_from ); ?>">
						<span><?php esc_html_e( 'to', 'gather-grove-booking' ); ?></span>
						<input type="date" name="date_to" value="<?php echo esc_attr( $date_to ); ?>">
					</div>

					<select name="type">
						<?php
						// One source: TransactionService::type_labels() covers
						// every revenue type plus the non-revenue rows worth
						// filtering by, so a new revenue type can't go missing here.
						$types = [ 'all' => __( 'All types', 'gather-grove-booking' ) ] + TransactionService::type_labels();
						foreach ( $types as $val => $label ) {
							printf(
								'<option value="%s"%s>%s</option>',
								esc_attr( $val ),
								selected( $type, $val, false ),
								esc_html( $label )
							);
						}
						?>
					</select>

					<button type="submit" class="button button-primary"><?php esc_html_e( 'Apply', 'gather-grove-booking' ); ?></button>
					<button type="button" class="button" id="gg-booking-export-csv" data-nonce="<?php echo esc_attr( wp_create_nonce( 'gather_grove_export_transactions' ) ); ?>"><?php esc_html_e( 'Export CSV', 'gather-grove-booking' ); ?></button>

					<?php
					// Demo Mode QA toggle (Phase 4a chunk 3). Only shown while
					// Demo Mode is active — normal installs never see it. Checking
					// the box submits gg_demo_data=1, which DemoFilter reads to
					// include demo-flagged rows in every report aggregation.
					if ( DemoMode::is_active() ) :
						?>
						<label class="gg-booking-demo-data-toggle" title="<?php esc_attr_e( 'Demo Mode is on. By default reports hide demo bookings; check this to include them for QA.', 'gather-grove-booking' ); ?>">
							<input type="checkbox" name="gg_demo_data" value="1" <?php checked( DemoFilter::include_demo() ); ?>>
							<?php esc_html_e( 'Include demo data', 'gather-grove-booking' ); ?>
						</label>
					<?php endif; ?>
				<?php Ui::toolbar_close(); ?>
			</form>
		<?php Ui::card_close(); ?>
		<?php
	}

	/**
	 * Renders the Business Snapshot card row at the top of the Reports
	 * page (v0.7.66, rule 131). Four cards, always rolling 30 days from
	 * "now" so the figures stay meaningful regardless of which date range
	 * the studio picks in the filters below.
	 */
	private function render_snapshot( array $snapshots, string $currency ): void {
		$default_window = 30;

		// Pre-format every window's values once. The initial render shows the
		// 30-day set; the same formatted data is handed to JS so the cards
		// swap instantly when a Hero window pill is clicked — the headline
		// block (cards + chart) shares one window control (rule 131, updated
		// v0.7.126: Snapshot now follows the Hero window pills, still
		// independent of the page filter below).
		$formatted = [];
		foreach ( $snapshots as $days => $snap ) {
			$formatted[ (int) $days ] = [
				'revenue'         => $this->format_kpi_value( (float) ( $snap['revenue'] ?? 0 ), 'currency', $currency, true ),
				'bookings'        => $this->format_kpi_value( (float) ( $snap['bookings'] ?? 0 ), 'integer', $currency, true ),
				'active_clients'  => $this->format_kpi_value( (float) ( $snap['active_clients'] ?? 0 ), 'integer', $currency, true ),
				'class_fill_rate' => $this->format_kpi_value( (float) ( $snap['class_fill_rate'] ?? 0 ), 'percent', $currency, true ),
				/* translators: %d: number of days in the rolling window */
				/* translators: %d: number of days. */
				'label'           => sprintf( __( 'Last %d days', 'gather-grove-booking' ), (int) $days ),
			];
		}
		$current = $formatted[ $default_window ] ?? (array) reset( $formatted );

		// Short labels now that the window is named once in the header (and
		// driven by the Hero pills) — no per-card "last N days" suffix to
		// repeat. Tooltips are window-agnostic ("the selected window").
		$cards = [
			[ 'stat' => 'revenue',         'label' => __( 'Revenue', 'gather-grove-booking' ),         'tooltip' => __( 'Total revenue from all completed transactions in the selected window — class bookings, packages, memberships, and retail.', 'gather-grove-booking' ) ],
			[ 'stat' => 'bookings',        'label' => __( 'Bookings', 'gather-grove-booking' ),        'tooltip' => __( 'Confirmed bookings in the selected window. Includes bookings that were attended, no-showed, and any still upcoming within it.', 'gather-grove-booking' ) ],
			[ 'stat' => 'active_clients',  'label' => __( 'Active clients', 'gather-grove-booking' ),  'tooltip' => __( 'Clients with at least one confirmed booking in the selected window. Your loyal regulars.', 'gather-grove-booking' ) ],
			[ 'stat' => 'class_fill_rate', 'label' => __( 'Class fill rate', 'gather-grove-booking' ), 'tooltip' => __( 'Percentage of available class spots that got filled in the selected window. Boutique benchmark: 70%+ is excellent, below 50% needs attention.', 'gather-grove-booking' ) ],
		];

		// Decorative per-metric line glyphs (currentColor, so they inherit the
		// card's text token and any future admin theming). Static developer
		// markup — not user input.
		$icons = [
			'revenue'         => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 17 9 11 13 15 21 7"/><polyline points="16 7 21 7 21 12"/></svg>',
			'bookings'        => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4.5" width="18" height="16" rx="2"/><line x1="3" y1="9" x2="21" y2="9"/><line x1="8" y1="2.5" x2="8" y2="6"/><line x1="16" y1="2.5" x2="16" y2="6"/><polyline points="9 14 11 16 15 12"/></svg>',
			'active_clients'  => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="9" cy="8" r="3.3"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0"/><path d="M16 5.2a3.2 3.2 0 0 1 0 5.6"/><path d="M17.5 14.2A6.5 6.5 0 0 1 21.5 20"/></svg>',
			'class_fill_rate' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3.5 18a8.5 8.5 0 1 1 17 0"/><line x1="12" y1="18" x2="16.5" y2="10.5"/></svg>',
		];
		?>
		<section class="gg-booking-snapshot" aria-labelledby="gg-booking-snapshot-heading"
			data-role="snapshot" data-window="<?php echo esc_attr( (string) $default_window ); ?>">
			<h2 class="gg-booking-snapshot__heading" id="gg-booking-snapshot-heading">
				<?php esc_html_e( 'Business Snapshot', 'gather-grove-booking' ); ?>
				<span class="gg-booking-snapshot__range" data-role="snapshot-window-label"><?php echo esc_html( $current['label'] ); ?></span>
			</h2>

			<div class="gg-booking-snapshot__cards">
				<?php foreach ( $cards as $card ) : ?>
					<div class="gg-card gg-card--accent gg-booking-snapshot__card">
						<span class="gg-booking-snapshot__icon" aria-hidden="true"><?php
							// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static, developer-authored SVG.
							echo wp_kses( $icons[ $card['stat'] ] ?? '', \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
						?></span>
						<div class="gg-booking-snapshot__value" data-role="snapshot-stat" data-stat="<?php echo esc_attr( $card['stat'] ); ?>">
							<?php echo esc_html( $current[ $card['stat'] ] ); ?>
						</div>
						<div class="gg-booking-snapshot__label">
							<?php echo esc_html( $card['label'] ); ?>
							<?php $this->render_tooltip_trigger( $card['tooltip'], $card['label'] ); ?>
						</div>
					</div>
				<?php endforeach; ?>
			</div>
		</section>
		<?php
		// Consumed by gather-grove-reports-hero.js; the only value that crosses
		// into JS rides through wp_json_encode().
		wp_add_inline_script( 'gather-grove-admin', 'window.ggSnapshotWindows = ' . wp_json_encode( $formatted ) . ';' );
	}

	/**
	 * Emits the catalog §9.1 tooltip trigger — a small "?" button with the
	 * tooltip content as an adjacent `<span role="tooltip">`. CSS reveals
	 * the tooltip on hover, focus, and focus-within (so keyboard + touch
	 * + mouse all work; touch tap focuses the button, which shows the
	 * tooltip until tap-elsewhere blurs it).
	 *
	 * Markup is intentionally minimal — no JS required for desktop or
	 * keyboard. Touch interactions ride on browser native focus
	 * semantics. Position is absolute, anchored below the trigger.
	 */
	private function render_tooltip_trigger( string $tooltip_text, string $context_label ): void {
		echo wp_kses( $this->tooltip_trigger_html( $tooltip_text, $context_label ), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
	}

	/**
	 * The tooltip trigger as already-escaped markup — for a card head's
	 * `$actions_html`, where the "?" sits beside the drilldown's title.
	 */
	private function tooltip_trigger_html( string $tooltip_text, string $context_label ): string {
		if ( '' === $tooltip_text ) {
			return '';
		}

		return sprintf(
			'<span class="gg-booking-tooltip" role="presentation">'
				. '<button type="button" class="gg-booking-tooltip__trigger" aria-label="%s">?</button>'
				. '<span class="gg-booking-tooltip__body" role="tooltip">%s</span>'
				. '</span>',
			esc_attr( sprintf( /* translators: %s: KPI label */ __( 'About %s', 'gather-grove-booking' ), $context_label ) ),
			esc_html( $tooltip_text )
		);
	}

	/**
	 * Revenue Trend Hero — the v1.1 headline chart. Renders the panel
	 * chrome (header band + chart canvas + accessible alt-text region);
	 * Chart.js mount happens in gather-grove-reports-hero.js, which
	 * reads the date range + REST endpoint + currency from the inline
	 * config emitted by Admin::enqueue_scripts() (rule 36).
	 *
	 * Locked design contract: see docs/v1-1-reports-plan.md and the
	 * "v1.1 Hero panel — visual direction locked" exchange. Header band
	 * stacks at 1200px; full mobile stack at 600px. On-chart best/worst
	 * day annotations replace the "stat row below chart" pattern from
	 * earlier mockups — they're handled by the JS via Chart.js's
	 * afterDraw hook.
	 */
	private function render_revenue_hero( string $currency ): void {
		$nonce = wp_create_nonce( 'wp_rest' );
		?>
		<section class="gg-booking-hero"
			data-rest-url="<?php echo esc_url( rest_url( 'gather-grove/v1/reports/revenue-series' ) ); ?>"
			data-rest-nonce="<?php echo esc_attr( $nonce ); ?>"
			data-window="30"
			data-currency="<?php echo esc_attr( $currency ); ?>"
			aria-labelledby="gg-booking-hero-title">

			<header class="gg-booking-hero__header">
				<div class="gg-booking-hero__title-block">
					<h2 id="gg-booking-hero-title" class="gg-booking-hero__title">
						<?php esc_html_e( 'Revenue Trend', 'gather-grove-booking' ); ?>
					</h2>
					<p class="gg-booking-hero__summary" data-role="summary">
						<span class="gg-booking-hero__total" data-role="total">
							<?php
							/* translators: shown while the Hero chart fetches; replaced once the series loads */
							esc_html_e( 'Loading…', 'gather-grove-booking' );
							?>
						</span>
						<span class="gg-booking-hero__delta" data-role="delta" hidden></span>
						<span class="gg-booking-hero__delta gg-booking-hero__delta--year" data-role="delta-year" hidden></span>
					</p>
				</div>

				<div class="gg-booking-hero__controls">
					<div class="gg-booking-hero__window" role="group"
						aria-label="<?php esc_attr_e( 'Trend window', 'gather-grove-booking' ); ?>">
						<?php
						// Rolling-window selector — the Hero's own control, named
						// in plain day-spans so it never reads as a duplicate of
						// the calendar-period filter below it.
						$windows = [
							'30'  => __( '30 days', 'gather-grove-booking' ),
							'90'  => __( '90 days', 'gather-grove-booking' ),
							'365' => __( '365 days', 'gather-grove-booking' ),
						];
						foreach ( $windows as $key => $label ) {
							// PHP casts numeric-string array keys to int, so $key is int 30 here
							// — compare as string or the default pill never gets `is-active`.
							$is_default = '30' === (string) $key;
							printf(
								'<button type="button" class="gg-booking-hero__window-btn%s" data-window="%s" aria-pressed="%s">%s</button>',
								$is_default ? ' is-active' : '',
								esc_attr( (string) $key ),
								$is_default ? 'true' : 'false',
								esc_html( $label )
							);
						}
						?>
					</div>
					<button type="button" class="gg-booking-hero__export" data-role="export"
						aria-label="<?php esc_attr_e( 'Download Revenue Trend chart as PNG', 'gather-grove-booking' ); ?>">
						<span class="gg-booking-hero__export-icon" aria-hidden="true">↓</span>
						<span class="gg-booking-hero__export-label">
							<?php esc_html_e( 'Export PNG', 'gather-grove-booking' ); ?>
						</span>
					</button>
				</div>
			</header>

			<?php // Legend is built by the JS so the "a year ago" entry can drop
			      // out at the 365-day window (where it coincides with the
			      // previous span). ?>
			<div class="gg-booking-hero__legend" data-role="legend" aria-hidden="true"></div>

			<div class="gg-booking-hero__chart-wrap" data-role="chart-wrap">
				<canvas class="gg-booking-hero__canvas" data-role="canvas"
					role="img"
					aria-label="<?php esc_attr_e( 'Revenue trend for the selected rolling window, with previous-period and year-ago comparison lines.', 'gather-grove-booking' ); ?>">
				</canvas>
				<div class="gg-booking-hero__empty" data-role="empty" hidden>
					<p>
						<?php esc_html_e( 'No revenue in this window yet. Once bookings and payments come in, the trend appears here.', 'gather-grove-booking' ); ?>
					</p>
				</div>
			</div>

			<p class="screen-reader-text" data-role="a11y-summary"></p>
		</section>
		<?php
	}

	private function render_kpi_bar( array $kpis, string $currency, string $comparison_label = '' ): void {
		// Vocabulary aligned with docs/reports-kpi-catalog.md (locked v1.0).
		// KPI bar is the range-driven surface; the always-on glance is the
		// Business Snapshot card above (rule 131, fixed 30-day rolling).
		// Both surfaces intentionally share KPI names where they overlap;
		// temporal scope is disambiguated by the Snapshot's "Last 30 days"
		// subheading and the KPI bar's named-comparison caption below.
		$cards = [
			'revenue'        => [
				'label'   => __( 'Revenue', 'gather-grove-booking' ),
				'format'  => 'currency',
				'tooltip' => __( 'Total revenue from completed transactions in the selected period. Includes bookings, packages, memberships, and retail.', 'gather-grove-booking' ),
			],
			'bookings'       => [
				'label'   => __( 'Bookings', 'gather-grove-booking' ),
				'format'  => 'integer',
				'tooltip' => __( 'Confirmed bookings in the selected period.', 'gather-grove-booking' ),
			],
			'new_clients'    => [
				'label'   => __( 'New clients', 'gather-grove-booking' ),
				'format'  => 'integer',
				'tooltip' => __( 'Clients who made their first-ever booking in the selected period. The acquisition signal.', 'gather-grove-booking' ),
			],
			'active_members' => [
				'label'   => __( 'Active memberships', 'gather-grove-booking' ),
				'format'  => 'integer',
				'tooltip' => __( 'Memberships held at the end of the selected period: active, waiting on a first payment, or past due (a member whose payment is past due is still a member until the membership is cancelled). The delta shows net change from the prior period — positive means your membership base grew.', 'gather-grove-booking' ),
			],
			'fill_rate'      => [
				'label'   => __( 'Class fill rate', 'gather-grove-booking' ),
				'format'  => 'percent',
				'tooltip' => __( 'Percentage of available class spots that got filled in the selected period. Compared to the same metric in the prior equivalent period.', 'gather-grove-booking' ),
			],
		];

		echo '<p class="gg-booking-kpi-cards__caption">';
		if ( '' !== $comparison_label ) {
			printf(
				/* translators: %s: named comparison period — "April", "Q1 2026", "2025", etc. */
				esc_html__( 'For the selected range, compared with %s.', 'gather-grove-booking' ),
				esc_html( $comparison_label )
			);
		} else {
			esc_html_e( 'For the selected range, compared with the previous period of the same length.', 'gather-grove-booking' );
		}
		echo '</p>';

		echo '<div class="gg-booking-stat-cards gg-booking-kpi-cards">';
		foreach ( $cards as $key => $cfg ) {
			$value = $kpis[ $key ]['value'];
			$delta = $kpis[ $key ]['delta'];

			echo '<div class="gg-card gg-card--accent gg-booking-stat-card gg-booking-kpi-card">';
			echo '<div class="gg-booking-stat-card__value">';
			// KPI bar is a tight context — abbreviate above 10K (catalog §9.5).
			echo esc_html( $this->format_kpi_value( (float) $value, $cfg['format'], $currency, true ) );
			echo '</div>';
			echo '<div class="gg-booking-stat-card__label">';
			echo esc_html( $cfg['label'] );
			$this->render_tooltip_trigger( $cfg['tooltip'] ?? '', $cfg['label'] );
			echo '</div>';
			$this->render_delta_badge( $delta );
			echo '</div>';
		}
		echo '</div>';

		$owed = $kpis['owed_at_door'] ?? [ 'amount' => 0.0, 'count' => 0 ];
		if ( (float) $owed['amount'] > 0 ) {
			echo '<p class="gg-booking-kpi-cards__caption">';
			echo esc_html( PayAtDoor::owed_caption( CurrencyHelper::format( (float) $owed['amount'], $currency ), (int) $owed['count'] ) );
			echo '</p>';
		}

		// Alt payment methods: how the off-platform money in this range came in.
		$collected = (array) ( $kpis['collected_offline'] ?? [] );
		if ( [] !== $collected ) {
			$parts = [];
			foreach ( $collected as $method => $amount ) {
				$name = in_array( (string) $method, [ 'venmo', 'zelle', 'other' ], true )
					? \GatherGrove\Booking\Services\AltPayments::label( (string) $method )
					: ( 'check' === $method ? __( 'Check', 'gather-grove-booking' ) : __( 'Cash', 'gather-grove-booking' ) );
				$parts[] = $name . ' ' . CurrencyHelper::format( (float) $amount, $currency );
			}
			echo '<p class="gg-booking-kpi-cards__caption">';
			echo esc_html( sprintf(
				/* translators: %s: comma-separated list such as "Venmo $120.00, Cash $40.00" */
				__( 'Collected off-platform in this range: %s.', 'gather-grove-booking' ),
				implode( ', ', $parts )
			) );
			echo '</p>';
		}
	}

	/**
	 * Formats a numeric KPI value for display per catalog §9.5.
	 *
	 * @param float  $value      The raw value.
	 * @param string $format     One of currency / percent / integer.
	 * @param string $currency   ISO currency code (only used for currency).
	 * @param bool   $abbreviate When true, large numbers compact to K/M
	 *                            ($184K, 12.4K) — used for tight contexts
	 *                            like the KPI bar. Drilldown rows pass
	 *                            false (default) to keep full precision.
	 */
	private function format_kpi_value( float $value, string $format, string $currency, bool $abbreviate = false ): string {
		// Em-dash empty state per docs/reports-kpi-catalog.md §9.2: KPI
		// cards show "—" in muted gray when the metric resolves to zero —
		// never "$0", "0%", or bare "0". Zero feels like a measurement
		// ("we earned exactly $0 this period"); em-dash signals "nothing
		// to report" which is the actual state for an empty range.
		if ( 0.0 === $value ) {
			return '—';
		}

		$abs = abs( $value );

		switch ( $format ) {
			case 'currency':
				// Tight-context abbreviation: $184K / $1.2M. Above 10000
				// per the catalog. Sign carried through manually so the
				// abbreviation works for negatives too.
				if ( $abbreviate && $abs >= 10000 ) {
					return $this->format_currency_compact( $value, $currency );
				}
				$prefix = 'USD' === $currency ? '$' : '';
				// 2 decimals under $100; whole dollars above.
				$decimals = $abs < 100 ? 2 : 0;
				return $prefix . number_format_i18n( $value, $decimals );

			case 'percent':
				// 1 decimal under 10%; no decimals above.
				$decimals = $abs < 10 ? 1 : 0;
				return number_format_i18n( $value, $decimals ) . '%';

			case 'integer':
			default:
				if ( $abbreviate && $abs >= 10000 ) {
					return $this->format_integer_compact( $value );
				}
				return number_format_i18n( $value, 0 );
		}
	}

	/**
	 * Compact currency for tight contexts. "$184K" / "$12.4K" / "$1.2M".
	 * One decimal place when the leading number is < 100K — keeps the
	 * value readable. No decimals above 100K — already coarse enough.
	 */
	private function format_currency_compact( float $value, string $currency ): string {
		$prefix = 'USD' === $currency ? '$' : '';
		$abs    = abs( $value );
		$sign   = $value < 0 ? '-' : '';

		if ( $abs >= 1000000 ) {
			$num      = $abs / 1000000;
			$decimals = $num < 10 ? 1 : 0;
			return $sign . $prefix . number_format_i18n( $num, $decimals ) . __( 'M', 'gather-grove-booking' );
		}
		$num      = $abs / 1000;
		$decimals = $num < 100 ? 1 : 0;
		return $sign . $prefix . number_format_i18n( $num, $decimals ) . __( 'K', 'gather-grove-booking' );
	}

	/**
	 * Compact integer for tight contexts. "12.4K" / "1.2M".
	 */
	private function format_integer_compact( float $value ): string {
		$abs  = abs( $value );
		$sign = $value < 0 ? '-' : '';

		if ( $abs >= 1000000 ) {
			$num      = $abs / 1000000;
			$decimals = $num < 10 ? 1 : 0;
			return $sign . number_format_i18n( $num, $decimals ) . __( 'M', 'gather-grove-booking' );
		}
		$num      = $abs / 1000;
		$decimals = $num < 100 ? 1 : 0;
		return $sign . number_format_i18n( $num, $decimals ) . __( 'K', 'gather-grove-booking' );
	}

	private function render_delta_badge( ?float $delta ): void {
		// Em-dash empty state per docs/reports-kpi-catalog.md §9.3: deltas
		// of zero OR no-comparison-data render as "—" in muted gray, never
		// "↑ 0%" (misleading — feels like a measurement) or "No change"
		// (verbose). A single rule for both null and zero keeps the visual
		// language consistent.
		$rounded = ( null === $delta ) ? null : round( $delta, 1 );
		if ( null === $rounded || abs( $rounded ) < 0.05 ) {
			echo '<div class="gg-booking-kpi-delta gg-booking-kpi-delta--none">—</div>';
			return;
		}

		$is_up   = $rounded > 0;
		$arrow   = $is_up ? '↑' : '↓';
		$cls     = $is_up ? 'gg-booking-kpi-delta--up' : 'gg-booking-kpi-delta--down';
		$display = sprintf( '%s %s%% %s', $arrow, number_format( abs( $rounded ), 1 ), __( 'vs prior', 'gather-grove-booking' ) );

		echo '<div class="gg-booking-kpi-delta ' . esc_attr( $cls ) . '">';
		echo esc_html( $display );
		echo '</div>';
	}

	/**
	 * Renders the filter-driven "metric over time" chart (Phase 2). Free tier,
	 * view; the chart follows the page filter (start/end as data attrs, so a
	 * filter change reloads the page and re-seeds these) and shows the
	 * prior-equivalent comparison. All wiring is `[data-role]`-based for loose
	 * PHP↔JS coupling, matching the Hero.
	 */
	private function render_metric_chart( string $start, string $end, string $currency ): void {
		$nonce   = wp_create_nonce( 'wp_rest' );
		$metrics = [
			'revenue'     => __( 'Revenue', 'gather-grove-booking' ),
			'bookings'    => __( 'Bookings', 'gather-grove-booking' ),
			'new_clients' => __( 'New clients', 'gather-grove-booking' ),
			'fill_rate'   => __( 'Class fill rate', 'gather-grove-booking' ),
		];
		?>
		<section class="gg-booking-metric"
			data-rest-url="<?php echo esc_url( rest_url( 'gather-grove/v1/reports/metric-series' ) ); ?>"
			data-rest-nonce="<?php echo esc_attr( $nonce ); ?>"
			data-start="<?php echo esc_attr( $start ); ?>"
			data-end="<?php echo esc_attr( $end ); ?>"
			data-currency="<?php echo esc_attr( $currency ); ?>"
			data-metric="revenue"
			data-view="line"
			aria-labelledby="gg-booking-metric-title">

			<header class="gg-booking-metric__header">
				<div class="gg-booking-metric__title-block">
					<h2 id="gg-booking-metric-title" class="gg-booking-metric__title">
						<?php esc_html_e( 'Metric over time', 'gather-grove-booking' ); ?>
					</h2>
					<p class="gg-booking-metric__summary" data-role="summary">
						<span class="gg-booking-metric__total" data-role="total"><?php esc_html_e( 'Loading…', 'gather-grove-booking' ); ?></span>
						<span class="gg-booking-metric__delta" data-role="delta" hidden></span>
					</p>
				</div>

				<div class="gg-booking-metric__controls">
					<label class="screen-reader-text" for="gg-booking-metric-select"><?php esc_html_e( 'Metric', 'gather-grove-booking' ); ?></label>
					<select id="gg-booking-metric-select" class="gg-booking-metric__select" data-role="metric">
						<?php foreach ( $metrics as $key => $label ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<div class="gg-booking-metric__view" role="group" aria-label="<?php esc_attr_e( 'Chart view', 'gather-grove-booking' ); ?>">
						<button type="button" class="gg-booking-metric__view-btn is-active" data-view="line" aria-pressed="true"><?php esc_html_e( 'Line', 'gather-grove-booking' ); ?></button>
						<button type="button" class="gg-booking-metric__view-btn" data-view="bars" aria-pressed="false"><?php esc_html_e( 'Bars', 'gather-grove-booking' ); ?></button>
					</div>
				</div>
			</header>

			<div class="gg-booking-metric__legend" data-role="legend" aria-hidden="true"></div>

			<div class="gg-booking-metric__chart-wrap" data-role="chart-wrap">
				<canvas class="gg-booking-metric__canvas" data-role="canvas" role="img"
					aria-label="<?php esc_attr_e( 'Selected metric over the filtered date range, with prior-period comparison.', 'gather-grove-booking' ); ?>"></canvas>
				<div class="gg-booking-metric__empty" data-role="empty" hidden>
					<p><?php esc_html_e( 'No data in this range. Try expanding the date range above.', 'gather-grove-booking' ); ?></p>
				</div>
			</div>

			<p class="screen-reader-text" data-role="a11y-summary"></p>
		</section>
		<?php
	}

	/**
	 * Renders the v1.2 Revenue drilldown tab per catalog §3.
	 *
	 * Five cards in a hero-supporting-detail layout:
	 *   Row 1: Top performers (multi-block, full width)
	 *   Row 2: Recurring vs one-time | ARPM | Refund rate (3-up grid)
	 *   Row 3: Revenue by category (table, full width)
	 *
	 * `$data` is the return shape of `get_v12_revenue_tab_data()`. Each
	 * card carries the catalog tooltip text verbatim via
	 * `render_tooltip_trigger()`.
	 *
	 * @param array $data
	 * @param string $currency
	 */
	private function render_panel_revenue( array $data, string $currency ): void {
		$performers = $data['top_performers'] ?? [];
		$recurring  = $data['recurring_vs_one_time'] ?? [ 'recurring' => 0.0, 'one_time' => 0.0, 'recurring_share' => 0.0 ];
		$arpm       = (float) ( $data['arpm'] ?? 0.0 );
		$refund     = (float) ( $data['refund_rate'] ?? 0.0 );
		$by_cat     = $data['revenue_by_category'] ?? [];
		$fees       = $data['late_fees'] ?? [ 'added' => 0.0, 'collected' => 0.0, 'owed' => 0.0, 'waived' => 0.0 ];
		$fees_in    = (float) ( $recurring['late_fees'] ?? 0.0 );
		?>

		<?php /* Card 1 — Top performers (catalog §3.1, multi-block) */ ?>
		<div class="gg-booking-panel-stats gg-booking-panel-stats--hero">
			<div class="gg-card gg-card--accent gg-booking-panel-stat gg-booking-panel-stat--multi">
				<div class="gg-booking-panel-stat__label">
					<?php esc_html_e( 'Top performers', 'gather-grove-booking' ); ?>
					<?php $this->render_tooltip_trigger(
						__( 'The pricing option, class category, and instructor driving the most revenue this period.', 'gather-grove-booking' ),
						__( 'Top performers', 'gather-grove-booking' )
					); ?>
				</div>
				<div class="gg-booking-panel-stat__performers">
					<?php
					$performer_cards = [
						[
							'label'   => __( 'Top pricing option', 'gather-grove-booking' ),
							'name'    => (string) ( $performers['pricing_option']['label'] ?? '' ),
							'revenue' => (float) ( $performers['pricing_option']['revenue'] ?? 0 ),
						],
						[
							'label'   => __( 'Top class category', 'gather-grove-booking' ),
							'name'    => (string) ( $performers['class_category']['label'] ?? '' ),
							'revenue' => (float) ( $performers['class_category']['revenue'] ?? 0 ),
						],
						[
							'label'   => __( 'Top instructor by revenue', 'gather-grove-booking' ),
							'name'    => (string) ( $performers['instructor']['label'] ?? '' ),
							'revenue' => (float) ( $performers['instructor']['revenue'] ?? 0 ),
						],
					];
					foreach ( $performer_cards as $card ) :
						$has_data = '' !== $card['name'] && $card['revenue'] > 0;
					?>
						<div class="gg-booking-panel-stat__performer">
							<span class="gg-booking-panel-stat__performer-label"><?php echo esc_html( $card['label'] ); ?></span>
							<?php if ( $has_data ) : ?>
								<span class="gg-booking-panel-stat__performer-name"><?php echo esc_html( $card['name'] ); ?></span>
								<span class="gg-booking-panel-stat__performer-revenue"><?php echo esc_html( $this->format_kpi_value( $card['revenue'], 'currency', $currency ) ); ?></span>
							<?php else : ?>
								<span class="gg-booking-panel-stat__performer-name gg-booking-panel-stat__performer-name--placeholder">—</span>
							<?php endif; ?>
						</div>
					<?php endforeach; ?>
				</div>
			</div>
		</div>

		<?php /* Cards 3-5 — supporting metrics (catalog §3.3 / §3.4 / §3.5) */ ?>
		<div class="gg-booking-panel-stats">
			<?php
			// Card 3 — Recurring vs one-time. Primary value is the
			// recurring SHARE; the two source amounts go in the sublabel
			// so the card stays scannable.
			$is_recurring_placeholder = 0.0 === (float) $recurring['recurring'] && 0.0 === (float) $recurring['one_time'];
			$share_class              = 'gg-booking-panel-stat__value' . ( $is_recurring_placeholder ? ' gg-booking-panel-stat__value--placeholder' : '' );
			?>
			<div class="gg-card gg-card--accent gg-booking-panel-stat">
				<span class="gg-booking-panel-stat__label">
					<?php esc_html_e( 'Recurring share', 'gather-grove-booking' ); ?>
					<?php $this->render_tooltip_trigger(
						__( 'Recurring revenue from memberships and packages versus one-time revenue from drop-ins and retail. Higher recurring share = more predictable income.', 'gather-grove-booking' ),
						__( 'Recurring share', 'gather-grove-booking' )
					); ?>
				</span>
				<span class="<?php echo esc_attr( $share_class ); ?>">
					<?php echo esc_html( $is_recurring_placeholder ? '—' : $this->format_kpi_value( (float) $recurring['recurring_share'], 'percent', $currency ) ); ?>
				</span>
				<?php if ( ! $is_recurring_placeholder ) : ?>
					<span class="gg-booking-panel-stat__sublabel">
						<?php
						printf(
							/* translators: 1: recurring revenue, 2: one-time revenue */
							esc_html__( '%1$s recurring · %2$s one-time', 'gather-grove-booking' ),
							esc_html( $this->format_kpi_value( (float) $recurring['recurring'], 'currency', $currency ) ),
							esc_html( $this->format_kpi_value( (float) $recurring['one_time'], 'currency', $currency ) )
						);
						if ( $fees_in > 0 ) {
							echo ' · ';
							printf(
								/* translators: %s: late fees collected */
								esc_html__( '%s late fees', 'gather-grove-booking' ),
								esc_html( $this->format_kpi_value( $fees_in, 'currency', $currency ) )
							);
						}
						?>
					</span>
				<?php endif; ?>
			</div>

			<?php
			// Late fees — their own bucket (tuition billing §4, 1.236.0).
			// Only on a studio that has charged one: everyone else would
			// read a permanent "$0" about a feature they never turned on.
			if ( (float) $fees['added'] > 0 || (float) $fees['waived'] > 0 || $fees_in > 0 ) :
				$fees_label = __( 'Late fees', 'gather-grove-booking' );
				$fees_tip   = __( 'Late fees collected this period, counted on their own rather than as recurring revenue. Below: the fees added this period that are still owed, and any you waived.', 'gather-grove-booking' );
				?>
				<div class="gg-card gg-card--accent gg-booking-panel-stat">
					<span class="gg-booking-panel-stat__label">
						<?php echo esc_html( $fees_label ); ?>
						<?php $this->render_tooltip_trigger( $fees_tip, $fees_label ); ?>
					</span>
					<span class="gg-booking-panel-stat__value">
						<?php echo esc_html( $this->format_kpi_value( $fees_in, 'currency', $currency ) ); ?>
					</span>
					<span class="gg-booking-panel-stat__sublabel">
						<?php
						printf(
							/* translators: 1: late fees still owed, 2: late fees waived */
							esc_html__( '%1$s still owed · %2$s waived', 'gather-grove-booking' ),
							esc_html( $this->format_kpi_value( (float) $fees['owed'], 'currency', $currency ) ),
							esc_html( $this->format_kpi_value( (float) $fees['waived'], 'currency', $currency ) )
						);
						?>
					</span>
				</div>
			<?php endif; ?>

			<?php
			// Card 4 — ARPM
			$arpm_label = __( 'Revenue per active member', 'gather-grove-booking' );
			$arpm_tip   = __( 'Revenue this period divided by your active memberships (the Active memberships figure above). The industry calls this ARPM. Boutique benchmark: $150–$250/month — compare it over a one-month range.', 'gather-grove-booking' );
			$is_arpm_placeholder = 0.0 === $arpm;
			$arpm_class          = 'gg-booking-panel-stat__value' . ( $is_arpm_placeholder ? ' gg-booking-panel-stat__value--placeholder' : '' );
			?>
			<div class="gg-card gg-card--accent gg-booking-panel-stat">
				<span class="gg-booking-panel-stat__label">
					<?php echo esc_html( $arpm_label ); ?>
					<?php $this->render_tooltip_trigger( $arpm_tip, $arpm_label ); ?>
				</span>
				<span class="<?php echo esc_attr( $arpm_class ); ?>">
					<?php echo esc_html( $this->format_kpi_value( $arpm, 'currency', $currency ) ); ?>
				</span>
			</div>

			<?php
			// Card 5 — Refund rate. --warning modifier when > 3% per
			// catalog watch threshold.
			$refund_label = __( 'Refund rate', 'gather-grove-booking' );
			$refund_tip   = __( 'Percentage of revenue refunded this period. Watch list above 3%.', 'gather-grove-booking' );
			$is_refund_placeholder = 0.0 === $refund;
			$refund_value_class    = 'gg-booking-panel-stat__value' . ( $is_refund_placeholder ? ' gg-booking-panel-stat__value--placeholder' : '' );
			$refund_card_class     = 'gg-card gg-card--accent gg-booking-panel-stat' . ( $refund > 3.0 ? ' gg-booking-panel-stat--warning' : '' );
			?>
			<div class="<?php echo esc_attr( $refund_card_class ); ?>">
				<span class="gg-booking-panel-stat__label">
					<?php echo esc_html( $refund_label ); ?>
					<?php $this->render_tooltip_trigger( $refund_tip, $refund_label ); ?>
				</span>
				<span class="<?php echo esc_attr( $refund_value_class ); ?>">
					<?php echo esc_html( $this->format_kpi_value( $refund, 'percent', $currency ) ); ?>
				</span>
			</div>
		</div>

		<?php /* Card 2 — Revenue by category (catalog §3.2) */ ?>
		<?php
		$this->drilldown_card_open(
			__( 'Revenue by category', 'gather-grove-booking' ),
			__( 'How each class category contributes to revenue this period. Drop-in and invoice payments only — package and membership revenue spans multiple categories and is not attributable to one.', 'gather-grove-booking' )
		);
		Ui::table_open( [
			__( 'Category', 'gather-grove-booking' ),
			__( 'Revenue', 'gather-grove-booking' ),
			__( 'Share', 'gather-grove-booking' ),
		] );
		if ( empty( $by_cat ) ) :
			Ui::empty_row( __( 'No category-tagged revenue in this period.', 'gather-grove-booking' ), 3 );
		else :
			foreach ( $by_cat as $row ) :
				?>
				<tr>
					<td class="gg-booking-table__primary"><?php echo esc_html( $row['label'] ); ?></td>
					<td><?php echo esc_html( $this->format_kpi_value( (float) $row['revenue'], 'currency', $currency ) ); ?></td>
					<td><?php echo esc_html( number_format_i18n( (float) $row['share'], 1 ) ) . '%'; ?></td>
				</tr>
				<?php
			endforeach;
		endif;
		Ui::table_close();
		Ui::card_close();
	}

	/**
	 * Opens one drilldown card: the catalog title with its "?" tooltip
	 * beside it, on the table surface unless `$table` is false.
	 */
	private function drilldown_card_open( string $title, string $tooltip, bool $table = true ): void {
		Ui::card_open( $title, '', $this->tooltip_trigger_html( $tooltip, $title ), $table ? 'gg-booking-card--table' : '' );
	}

	/**
	 * Renders the v1.2 Classes drilldown tab per catalog §4. Five cards in
	 * catalog exploration order (best classes → when they fill → are people
	 * showing up → are waitlists helping):
	 *   1. Top classes by revenue (table)
	 *   2. Top classes by bookings (table, occupancy bars)
	 *   3. Class fill heatmap (showcase grid)
	 *   4. No-show rate by class (table, >15% flagged)
	 *   5. Waitlist conversion (single stat)
	 *
	 * `$data` is the return shape of get_v12_classes_tab_data(). Catalog
	 * tooltips carried verbatim via render_tooltip_trigger().
	 */
	private function render_panel_classes( array $data, string $currency ): void {
		$top_revenue  = $data['top_by_revenue'] ?? [];
		$top_bookings = $data['top_by_bookings'] ?? [];
		$heatmap      = $data['heatmap'] ?? [ 'has_data' => false ];
		$no_show      = $data['no_show_by_class'] ?? [];
		$waitlist     = $data['waitlist_conversion'] ?? [ 'converted' => 0, 'offers' => 0, 'rate' => 0.0 ];
		?>

		<?php /* Card 1 — Top classes by revenue (catalog §4.1) */ ?>
		<?php
		$this->drilldown_card_open(
			__( 'Top classes by revenue', 'gather-grove-booking' ),
			__( 'Classes ranked by total revenue this period. Includes per-class average price and total bookings. Drop-in and invoice payments only — package and membership revenue spans multiple classes and is not attributable to one.', 'gather-grove-booking' )
		);
		Ui::table_open( [
			__( 'Class', 'gather-grove-booking' ),
			__( 'Bookings', 'gather-grove-booking' ),
			__( 'Avg price', 'gather-grove-booking' ),
			__( 'Revenue', 'gather-grove-booking' ),
		] );
		if ( empty( $top_revenue ) ) :
			Ui::empty_row( __( 'No class-attributable revenue in this period.', 'gather-grove-booking' ), 4 );
		else :
			foreach ( $top_revenue as $row ) :
				?>
				<tr>
					<td class="gg-booking-table__primary"><?php $this->class_name_cell( $row ); ?></td>
					<td><?php echo esc_html( number_format_i18n( (int) $row->bookings ) ); ?></td>
					<td><?php echo esc_html( $this->format_kpi_value( (float) $row->avg_price, 'currency', $currency ) ); ?></td>
					<td><strong><?php echo esc_html( $this->format_kpi_value( (float) $row->revenue, 'currency', $currency ) ); ?></strong></td>
				</tr>
				<?php
			endforeach;
		endif;
		Ui::table_close();
		Ui::card_close();
		?>

		<?php /* Card 2 — Top classes by bookings (catalog §4.2) */ ?>
		<?php
		$this->drilldown_card_open(
			__( 'Top classes by bookings', 'gather-grove-booking' ),
			__( 'Classes ranked by total bookings this period. Includes average occupancy percentage.', 'gather-grove-booking' )
		);
		Ui::table_open( [
			__( 'Class', 'gather-grove-booking' ),
			__( 'Bookings', 'gather-grove-booking' ),
			__( 'Avg occupancy', 'gather-grove-booking' ),
		] );
		if ( empty( $top_bookings ) ) :
			Ui::empty_row( __( 'No bookings in this period.', 'gather-grove-booking' ), 3 );
		else :
			foreach ( $top_bookings as $row ) :
				?>
				<tr>
					<td class="gg-booking-table__primary"><?php $this->class_name_cell( $row ); ?></td>
					<td><strong><?php echo esc_html( number_format_i18n( (int) $row->bookings ) ); ?></strong></td>
					<td><?php $this->fill_bar_cell( $row->avg_occupancy, __( 'Unlimited capacity — occupancy not applicable', 'gather-grove-booking' ) ); ?></td>
				</tr>
				<?php
			endforeach;
		endif;
		Ui::table_close();
		Ui::card_close();
		?>

		<?php /* Card 3 — Class fill heatmap (catalog §4.3, showcase) */ ?>
		<?php
		$this->drilldown_card_open(
			__( 'Class fill heatmap', 'gather-grove-booking' ),
			__( 'Average class occupancy by day and time. Darker = fuller. Reveals where you have capacity and where classes are turning people away.', 'gather-grove-booking' ),
			false
		);
		$this->render_fill_heatmap( $heatmap );
		Ui::card_close();
		?>

		<?php /* Card 4 — No-show rate by class (catalog §4.4) */ ?>
		<?php
		$this->drilldown_card_open(
			__( 'No-show rate by class', 'gather-grove-booking' ),
			__( "Percentage of booked spots that didn't check in, ranked by class. Above 15% suggests pricing or scheduling needs review.", 'gather-grove-booking' )
		);
		Ui::table_open( [
			__( 'Class', 'gather-grove-booking' ),
			__( 'Bookings', 'gather-grove-booking' ),
			__( 'No-shows', 'gather-grove-booking' ),
			__( 'No-show rate', 'gather-grove-booking' ),
		] );
		if ( empty( $no_show ) ) :
			Ui::empty_row(
				sprintf(
					/* translators: %d: minimum bookings threshold */
					__( 'Not enough data — no class has the minimum %d bookings yet.', 'gather-grove-booking' ),
					(int) self::NO_SHOW_MIN_BOOKINGS
				),
				4
			);
		else :
			foreach ( $no_show as $row ) :
				$rate       = (float) $row->no_show_rate;
				$rate_class = 'gg-booking-rate' . ( $rate >= 15.0 ? ' gg-booking-rate--warn' : '' );
				?>
				<tr>
					<td class="gg-booking-table__primary"><?php $this->class_name_cell( $row ); ?></td>
					<td><?php echo esc_html( number_format_i18n( (int) $row->bookings ) ); ?></td>
					<td><?php echo esc_html( number_format_i18n( (int) $row->no_shows ) ); ?></td>
					<td><strong class="<?php echo esc_attr( $rate_class ); ?>"><?php echo esc_html( number_format_i18n( $rate, 1 ) ) . '%'; ?></strong></td>
				</tr>
				<?php
			endforeach;
		endif;
		Ui::table_close();
		Ui::card_close();
		?>

		<?php /* Card 5 — Waitlist conversion (catalog §4.5). §9.7: hidden entirely when the waitlist feature has never been used. */ ?>
		<?php if ( ! empty( $data['waitlist_used'] ) ) : ?>
		<div class="gg-booking-panel-stats">
			<?php
			$is_wl_placeholder = (int) $waitlist['offers'] === 0;
			$wl_value_class    = 'gg-booking-panel-stat__value' . ( $is_wl_placeholder ? ' gg-booking-panel-stat__value--placeholder' : '' );
			?>
			<div class="gg-card gg-card--accent gg-booking-panel-stat">
				<span class="gg-booking-panel-stat__label">
					<?php esc_html_e( 'Waitlist conversion', 'gather-grove-booking' ); ?>
					<?php $this->render_tooltip_trigger(
						__( 'Percentage of waitlist spots that converted to bookings this period. Tells you if your waitlist system is effectively filling open seats.', 'gather-grove-booking' ),
						__( 'Waitlist conversion', 'gather-grove-booking' )
					); ?>
				</span>
				<span class="<?php echo esc_attr( $wl_value_class ); ?>">
					<?php echo esc_html( $is_wl_placeholder ? '—' : $this->format_kpi_value( (float) $waitlist['rate'], 'percent', $currency ) ); ?>
				</span>
				<?php if ( ! $is_wl_placeholder ) : ?>
					<span class="gg-booking-panel-stat__sublabel">
						<?php
						printf(
							/* translators: 1: converted count, 2: total offers count */
							esc_html__( '%1$s of %2$s offers accepted', 'gather-grove-booking' ),
							esc_html( number_format_i18n( (int) $waitlist['converted'] ) ),
							esc_html( number_format_i18n( (int) $waitlist['offers'] ) )
						);
						?>
					</span>
				<?php endif; ?>
			</div>
		</div>
		<?php endif; ?>
		<?php
	}

	/**
	 * Renders the Class fill heatmap grid (catalog §4.3). Columns are
	 * Monday-Sunday; rows are the local hours of operation derived from the
	 * data (min_hour..max_hour). Cell background interpolates the
	 * Cream → Sage → Forest fill scale; cells with no sessions render empty so
	 * "0% full" and "never scheduled" stay visually distinct.
	 *
	 * @param array{grid: array, min_hour: int, max_hour: int, has_data: bool} $heatmap
	 */
	private function render_fill_heatmap( array $heatmap ): void {
		if ( empty( $heatmap['has_data'] ) ) {
			Ui::empty_state( __( 'No sessions in this range. Try expanding the date selector above.', 'gather-grove-booking' ), '', '', '', true );

			return;
		}

		$grid     = (array) ( $heatmap['grid'] ?? [] );
		$min_hour = (int) $heatmap['min_hour'];
		$max_hour = (int) $heatmap['max_hour'];

		// Day columns, Monday-first (matches the catalog week convention).
		$days = [
			1 => __( 'Mon', 'gather-grove-booking' ),
			2 => __( 'Tue', 'gather-grove-booking' ),
			3 => __( 'Wed', 'gather-grove-booking' ),
			4 => __( 'Thu', 'gather-grove-booking' ),
			5 => __( 'Fri', 'gather-grove-booking' ),
			6 => __( 'Sat', 'gather-grove-booking' ),
			7 => __( 'Sun', 'gather-grove-booking' ),
		];
		// Full day names for the per-cell hover label ("Tuesdays at 6pm").
		$day_full = [
			1 => __( 'Mondays', 'gather-grove-booking' ),
			2 => __( 'Tuesdays', 'gather-grove-booking' ),
			3 => __( 'Wednesdays', 'gather-grove-booking' ),
			4 => __( 'Thursdays', 'gather-grove-booking' ),
			5 => __( 'Fridays', 'gather-grove-booking' ),
			6 => __( 'Saturdays', 'gather-grove-booking' ),
			7 => __( 'Sundays', 'gather-grove-booking' ),
		];
		?>
		<div class="gg-booking-heatmap" role="table" aria-label="<?php esc_attr_e( 'Class fill by day and time', 'gather-grove-booking' ); ?>">
			<div class="gg-booking-heatmap__row gg-booking-heatmap__row--head" role="row">
				<span class="gg-booking-heatmap__corner" role="columnheader"></span>
				<?php foreach ( $days as $label ) : ?>
					<span class="gg-booking-heatmap__day" role="columnheader"><?php echo esc_html( $label ); ?></span>
				<?php endforeach; ?>
			</div>
			<?php for ( $hour = $min_hour; $hour <= $max_hour; $hour++ ) : ?>
				<div class="gg-booking-heatmap__row" role="row">
					<span class="gg-booking-heatmap__hour" role="rowheader"><?php echo esc_html( $this->format_hour_label( $hour ) ); ?></span>
					<?php foreach ( $days as $dow => $day_label ) :
						$cell = $grid[ $dow ][ $hour ] ?? null;

						if ( null === $cell || (int) $cell['sessions'] === 0 ) :
							$empty_label = sprintf(
								/* translators: 1: day name, 2: hour */
								__( '%1$s at %2$s — no sessions', 'gather-grove-booking' ),
								$day_full[ $dow ],
								$this->format_hour_label( $hour )
							);
							?>
							<span class="gg-booking-heatmap__cell gg-booking-heatmap__cell--empty" role="cell" title="<?php echo esc_attr( $empty_label ); ?>" aria-label="<?php echo esc_attr( $empty_label ); ?>"></span>
							<?php
							continue;
						endif;

						$fill    = (float) $cell['fill'];
						$bg      = $this->heatmap_cell_color( $fill );
						$is_dark = $fill >= 60.0;
						$label   = sprintf(
							/* translators: 1: day name, 2: hour, 3: fill percentage, 4: session count */
							_n(
								'%1$s at %2$s — %3$s fill, %4$d session',
								'%1$s at %2$s — %3$s fill, %4$d sessions',
								(int) $cell['sessions'],
								'gather-grove-booking'
							),
							$day_full[ $dow ],
							$this->format_hour_label( $hour ),
							number_format_i18n( $fill, 0 ) . '%',
							(int) $cell['sessions']
						);
						?>
						<span class="gg-booking-heatmap__cell<?php echo $is_dark ? ' gg-booking-heatmap__cell--dark' : ''; ?>"
							role="cell"
							style="background-color:<?php echo esc_attr( $bg ); ?>;"
							title="<?php echo esc_attr( $label ); ?>"
							aria-label="<?php echo esc_attr( $label ); ?>"><?php echo esc_html( number_format_i18n( $fill, 0 ) ); ?></span>
					<?php endforeach; ?>
				</div>
			<?php endfor; ?>
		</div>

		<div class="gg-booking-heatmap__legend" aria-hidden="true">
			<span class="gg-booking-heatmap__legend-label"><?php esc_html_e( 'Empty', 'gather-grove-booking' ); ?></span>
			<span class="gg-booking-heatmap__legend-scale"></span>
			<span class="gg-booking-heatmap__legend-label"><?php esc_html_e( 'Full', 'gather-grove-booking' ); ?></span>
		</div>
		<?php
	}

	/**
	 * Formats a 0-23 hour into a compact local label ("12am", "6pm").
	 * Matches the catalog hover-text convention ("Tuesdays at 6pm").
	 */
	private function format_hour_label( int $hour ): string {
		$h12 = $hour % 12;
		if ( 0 === $h12 ) {
			$h12 = 12;
		}
		$suffix = $hour < 12 ? __( 'am', 'gather-grove-booking' ) : __( 'pm', 'gather-grove-booking' );

		return $h12 . $suffix;
	}

	/**
	 * Interpolates the heatmap fill scale: Cream (0%) → Sage (50%) →
	 * Forest (100%). Returns a `#rrggbb` string for the cell background.
	 */
	private function heatmap_cell_color( float $fill ): string {
		$fill = max( 0.0, min( 100.0, $fill ) );

		$cream  = [ 254, 250, 247 ]; // #FEFAF7
		$sage   = [ 142, 177, 140 ]; // #8EB18C
		$forest = [ 37, 64, 50 ];    // #254032

		if ( $fill <= 50.0 ) {
			$t    = $fill / 50.0;
			$from = $cream;
			$to   = $sage;
		} else {
			$t    = ( $fill - 50.0 ) / 50.0;
			$from = $sage;
			$to   = $forest;
		}

		$r = (int) round( $from[0] + ( $to[0] - $from[0] ) * $t );
		$g = (int) round( $from[1] + ( $to[1] - $from[1] ) * $t );
		$b = (int) round( $from[2] + ( $to[2] - $from[2] ) * $t );

		return sprintf( '#%02x%02x%02x', $r, $g, $b );
	}

	/**
	 * A class name, linked to its edit screen when the class still exists.
	 *
	 * @param object $row A drilldown row carrying `class_id` + `class_name`.
	 */
	private function class_name_cell( object $row ): void {
		$class_link = ! empty( $row->class_id ) ? get_edit_post_link( (int) $row->class_id ) : '';
		$name       = (string) ( $row->class_name ?? __( '(deleted class)', 'gather-grove-booking' ) );

		if ( $class_link ) {
			printf( '<a href="%s">%s</a>', esc_url( $class_link ), esc_html( $name ) );

			return;
		}

		echo esc_html( $name );
	}

	/**
	 * A fill-rate bar with its percentage, or a muted em-dash when the
	 * rate is null (unlimited capacity — no meaningful %). The bar width
	 * is the datum itself, so it stays inline.
	 *
	 * @param float|int|string|null $rate  0–100, or null.
	 * @param string                $title Tooltip for the null case.
	 */
	private function fill_bar_cell( $rate, string $title = '' ): void {
		if ( null === $rate ) {
			printf(
				'<span class="gg-booking-panel-stat__value--placeholder"%s>—</span>',
				'' !== $title ? ' title="' . esc_attr( $title ) . '"' : ''
			);

			return;
		}

		$rate = (float) $rate;
		?>
		<div class="gg-booking-fill-bar">
			<div class="gg-booking-fill-bar__track">
				<div class="gg-booking-fill-bar__fill" style="width:<?php echo esc_attr( (string) min( 100.0, $rate ) ); ?>%;"></div>
			</div>
			<span class="gg-booking-fill-bar__label"><?php echo esc_html( number_format_i18n( $rate, 1 ) ) . '%'; ?></span>
		</div>
		<?php
	}

	/**
	 * Renders one stat card inside a drilldown `.gg-booking-panel-stats` grid.
	 * Mirrors the Snapshot card shape and reuses `format_kpi_value()` so the
	 * em-dash empty-state treatment (catalog §9.2) cascades through every
	 * panel automatically.
	 */
	private function render_panel_stat( string $label, float $value, string $format, string $currency, string $modifier = '', string $tooltip = '' ): void {
		$formatted     = $this->format_kpi_value( $value, $format, $currency );
		$is_placeholder = 0.0 === $value;
		$value_class    = 'gg-booking-panel-stat__value' . ( $is_placeholder ? ' gg-booking-panel-stat__value--placeholder' : '' );
		$item_class     = 'gg-card gg-card--accent gg-booking-panel-stat' . ( '' !== $modifier ? ' gg-booking-panel-stat--' . $modifier : '' );
		?>
		<div class="<?php echo esc_attr( $item_class ); ?>">
			<span class="gg-booking-panel-stat__label">
				<?php echo esc_html( $label ); ?>
				<?php if ( '' !== $tooltip ) { $this->render_tooltip_trigger( $tooltip, $label ); } ?>
			</span>
			<span class="<?php echo esc_attr( $value_class ); ?>"><?php echo esc_html( $formatted ); ?></span>
		</div>
		<?php
	}

	/**
	 * Renders the v1.2 Clients drilldown tab (catalog §5). Four stat cards
	 * (New / Returning / Retention / Churn) then a Client value section
	 * (average lifetime value + top clients by revenue). Tooltips are verbatim
	 * from §5; churn/retention are reported neutrally per the §5 tone note.
	 */
	private function render_panel_clients_v12( array $data, string $currency ): void {
		$top = $data['top_clients'] ?? [];
		?>
		<?php /* Cards 1-4 — New / Returning / Retention / Churn (catalog §5.1-5.4) */ ?>
		<div class="gg-booking-panel-stats">
			<?php
			$this->render_panel_stat(
				__( 'New clients this period', 'gather-grove-booking' ),
				(float) ( $data['new_clients'] ?? 0 ),
				'integer',
				$currency,
				'',
				__( 'First-ever bookings this period, charted over time. Your acquisition signal.', 'gather-grove-booking' )
			);
			$this->render_panel_stat(
				__( 'Returning clients this period', 'gather-grove-booking' ),
				(float) ( $data['returning_clients'] ?? 0 ),
				'integer',
				$currency,
				'',
				__( 'Clients with prior bookings who booked again this period. The retention signal.', 'gather-grove-booking' )
			);
			$this->render_panel_stat(
				__( 'Client retention rate', 'gather-grove-booking' ),
				(float) ( $data['retention_rate'] ?? 0 ),
				'percent',
				$currency,
				'',
				__( 'Percentage of clients from a prior period who booked again in the current period. Industry: below 5% monthly churn is excellent.', 'gather-grove-booking' )
			);
			$this->render_panel_stat(
				__( 'Membership churn rate', 'gather-grove-booking' ),
				(float) ( $data['membership_churn_rate'] ?? 0 ),
				'percent',
				$currency,
				'',
				__( 'Percentage of recurring memberships canceled this period. Industry-wide annual churn averages 50%; the best-run studios hold monthly churn below 5%.', 'gather-grove-booking' )
			);
			?>
		</div>

		<?php /* Card 5 — Client value (catalog §5.5): avg LTV + top clients */ ?>
		<?php
		$this->drilldown_card_open(
			__( 'Client value', 'gather-grove-booking' ),
			__( 'Average lifetime value across all clients, plus your top clients by total revenue.', 'gather-grove-booking' ),
			false
		);
		?>
			<div class="gg-booking-panel-stats">
				<?php $this->render_panel_stat(
					__( 'Average lifetime value', 'gather-grove-booking' ),
					(float) ( $data['avg_lifetime_value'] ?? 0 ),
					'currency',
					$currency,
					'',
					__( 'All-time revenue divided by the number of clients who have booked at least once.', 'gather-grove-booking' )
				); ?>
			</div>

			<?php
			Ui::table_open( [
				__( 'Top clients by revenue', 'gather-grove-booking' ),
				__( 'Lifetime revenue', 'gather-grove-booking' ),
				__( 'Last booking', 'gather-grove-booking' ),
			] );
			if ( empty( $top ) ) :
				Ui::empty_row( __( 'No client revenue in the books yet.', 'gather-grove-booking' ), 3 );
			else :
				foreach ( $top as $row ) :
					$name       = $row->display_name ?: __( '(no name)', 'gather-grove-booking' );
					$client_url = $row->user_id ? add_query_arg(
						[
							'page'    => 'gg-booking-clients',
							'view'    => 'detail',
							'user_id' => (int) $row->user_id,
						],
						admin_url( 'admin.php' )
					) : '';
					$last = $row->last_at
						? wp_date( 'M j, Y', strtotime( $row->last_at . ' UTC' ) )
						: __( 'Never', 'gather-grove-booking' );
					?>
					<tr>
						<td class="gg-booking-table__primary">
							<?php if ( $client_url ) : ?>
								<a href="<?php echo esc_url( $client_url ); ?>"><?php echo esc_html( $name ); ?></a>
							<?php else : ?>
								<?php echo esc_html( $name ); ?>
							<?php endif; ?>
						</td>
						<td><strong><?php echo esc_html( $this->format_kpi_value( (float) $row->revenue, 'currency', $currency ) ); ?></strong></td>
						<td><?php echo esc_html( $last ); ?></td>
					</tr>
					<?php
				endforeach;
			endif;
			Ui::table_close();
			Ui::card_close();
	}

	/**
	 * Renders the v1.2 Instructors drilldown tab (catalog §6). Five cards +
	 * a per-instructor filter (client-side row scope across all cards). Tone
	 * per §6 — neutral labels, no value-judgment or "performance score"
	 * language. Avg fill uses horizontal bars (softens the ranking). Payouts
	 * is a grayed "Coming soon — v1.3" placeholder. Attribution is by
	 * instructor of record (rule 51); subs are counted, not credited.
	 */
	private function render_panel_instructors_v12( array $data, string $currency ): void {
		$instructors = $data['instructors'] ?? [];

		if ( empty( $instructors ) ) {
			Ui::empty_state( __( 'No instructor activity in this period.', 'gather-grove-booking' ), '', '', '', true );

			return;
		}

		// Per-card sort orders (copies; the source list stays stable for the
		// filter dropdown order).
		$by_taught = $instructors;
		usort( $by_taught, static fn( $a, $b ): int => $b->classes_taught <=> $a->classes_taught );
		$by_fill = $instructors;
		usort( $by_fill, static fn( $a, $b ): int => ( $b->fill_rate ?? -1.0 ) <=> ( $a->fill_rate ?? -1.0 ) );
		$by_revenue = $instructors;
		usort( $by_revenue, static fn( $a, $b ): int => $b->revenue <=> $a->revenue );
		$by_friction = $instructors;
		usort( $by_friction, static fn( $a, $b ): int => ( $b->cancellations + $b->subs ) <=> ( $a->cancellations + $a->subs ) );
		?>

		<?php
		// Per-instructor filter: `#gg-instructor-filter` / `data-role` and
		// every row's `data-instructor` are what gather-grove-admin.js scopes on.
		Ui::toolbar_open( 'gg-booking-instructor-filter' );
		?>
			<?php $gg_instr_plural_lower = mb_strtolower( \GatherGrove\Booking\Utilities\LabelHelper::instructor_plural() ); ?>
			<label for="gg-instructor-filter" class="screen-reader-text">
				<?php
				/* translators: %s: the studio's singular instructor label, lowercase (e.g. "instructor") */
				echo esc_html( sprintf( __( 'Filter by %s', 'gather-grove-booking' ), mb_strtolower( \GatherGrove\Booking\Utilities\LabelHelper::instructor_singular() ) ) );
				?>
			</label>
			<select id="gg-instructor-filter" data-role="gg-instructor-filter">
				<option value="">
					<?php
					/* translators: %s: the studio's plural instructor label, lowercase (e.g. "instructors", "facilitators") */
					echo esc_html( sprintf( __( 'All %s', 'gather-grove-booking' ), $gg_instr_plural_lower ) );
					?>
				</option>
				<?php foreach ( $instructors as $i ) : ?>
					<option value="<?php echo esc_attr( (string) $i->id ); ?>"><?php echo esc_html( $i->name ); ?></option>
				<?php endforeach; ?>
			</select>
		<?php Ui::toolbar_close(); ?>

		<?php /* Card 1 — Classes taught (catalog §6.1) */ ?>
		<?php
		$this->drilldown_card_open(
			__( 'Classes taught by instructor', 'gather-grove-booking' ),
			__( 'Total classes taught by each instructor this period.', 'gather-grove-booking' )
		);
		Ui::table_open( [
			__( 'Instructor', 'gather-grove-booking' ),
			__( 'Classes taught', 'gather-grove-booking' ),
		] );
		foreach ( $by_taught as $i ) :
			?>
			<tr data-instructor="<?php echo esc_attr( (string) $i->id ); ?>">
				<td class="gg-booking-table__primary"><?php echo esc_html( $i->name ); ?></td>
				<td><?php echo esc_html( number_format_i18n( $i->classes_taught ) ); ?></td>
			</tr>
			<?php
		endforeach;
		Ui::table_close();
		Ui::card_close();
		?>

		<?php /* Card 2 — Average class fill, horizontal bars (catalog §6.2) */ ?>
		<?php
		$this->drilldown_card_open(
			__( 'Average class fill by instructor', 'gather-grove-booking' ),
			__( 'Average occupancy across classes taught by each instructor this period.', 'gather-grove-booking' )
		);
		Ui::table_open( [
			__( 'Instructor', 'gather-grove-booking' ),
			__( 'Average fill', 'gather-grove-booking' ),
		] );
		foreach ( $by_fill as $i ) :
			?>
			<tr data-instructor="<?php echo esc_attr( (string) $i->id ); ?>">
				<td class="gg-booking-table__primary"><?php echo esc_html( $i->name ); ?></td>
				<td><?php $this->fill_bar_cell( $i->fill_rate, __( 'Unlimited-capacity classes only — fill not applicable', 'gather-grove-booking' ) ); ?></td>
			</tr>
			<?php
		endforeach;
		Ui::table_close();
		Ui::card_close();
		?>

		<?php /* Card 3 — Revenue by instructor (catalog §6.3) */ ?>
		<?php
		$this->drilldown_card_open(
			__( 'Revenue by instructor', 'gather-grove-booking' ),
			__( 'Revenue attributed to each instructor based on their classes this period. Drop-in and invoice payments only — package and membership revenue spans multiple classes and is not attributable to one.', 'gather-grove-booking' )
		);
		Ui::table_open( [
			__( 'Instructor', 'gather-grove-booking' ),
			__( 'Revenue', 'gather-grove-booking' ),
		] );
		foreach ( $by_revenue as $i ) :
			?>
			<tr data-instructor="<?php echo esc_attr( (string) $i->id ); ?>">
				<td class="gg-booking-table__primary"><?php echo esc_html( $i->name ); ?></td>
				<td><?php echo esc_html( $this->format_kpi_value( (float) $i->revenue, 'currency', $currency ) ); ?></td>
			</tr>
			<?php
		endforeach;
		Ui::table_close();
		Ui::card_close();
		?>

		<?php /* Card 4 — Cancellations and subs (catalog §6.4) */ ?>
		<?php
		$this->drilldown_card_open(
			__( 'Cancellations and subs by instructor', 'gather-grove-booking' ),
			__( 'Number of classes canceled or covered by a substitute, per instructor this period.', 'gather-grove-booking' )
		);
		Ui::table_open( [
			__( 'Instructor', 'gather-grove-booking' ),
			__( 'Cancellations', 'gather-grove-booking' ),
			__( 'Substituted', 'gather-grove-booking' ),
		] );
		foreach ( $by_friction as $i ) :
			?>
			<tr data-instructor="<?php echo esc_attr( (string) $i->id ); ?>">
				<td class="gg-booking-table__primary"><?php echo esc_html( $i->name ); ?></td>
				<td><?php echo esc_html( number_format_i18n( $i->cancellations ) ); ?></td>
				<td><?php echo esc_html( number_format_i18n( $i->subs ) ); ?></td>
			</tr>
			<?php
		endforeach;
		Ui::table_close();
		Ui::card_close();
		?>

		<?php /* Monthly hours — who taught what, hours, days, subs (1.189.0) */ ?>
		<?php
		$this->drilldown_card_open(
			__( 'Monthly hours', 'gather-grove-booking' ),
			__( 'Per-instructor hours for a calendar month: who taught what, the days they worked and who subbed for whom. Emailed to managers on the 1st, with a CSV for payroll.', 'gather-grove-booking' ),
			false
		);
		?>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( add_query_arg( [ 'page' => 'gg-booking-reports', 'view' => 'monthly-hours' ], admin_url( 'admin.php' ) ) ); ?>">
					<?php esc_html_e( 'Open monthly hours', 'gather-grove-booking' ); ?>
				</a>
			</p>
		<?php
		Ui::card_close();
		?>

		<?php /* Card 5 — Instructor payouts, grayed placeholder (catalog §6.5) */ ?>
		<?php
		$this->drilldown_card_open(
			__( 'Instructor payouts', 'gather-grove-booking' ),
			__( 'Per-instructor payouts based on configured pay rules. Coming in v1.3 with the pay rules engine. CSV-exportable for payroll.', 'gather-grove-booking' )
		);
		?>
			<div class="gg-booking-coming-soon">
				<?php Ui::badge( __( 'Coming soon — v1.3', 'gather-grove-booking' ), 'neutral' ); ?>
				<div aria-hidden="true">
					<?php
					Ui::table_open( [
						__( 'Instructor', 'gather-grove-booking' ),
						__( 'Classes taught', 'gather-grove-booking' ),
						__( 'Payout', 'gather-grove-booking' ),
					] );
					foreach ( $by_taught as $i ) :
						?>
						<tr data-instructor="<?php echo esc_attr( (string) $i->id ); ?>">
							<td class="gg-booking-table__primary"><?php echo esc_html( $i->name ); ?></td>
							<td><?php echo esc_html( number_format_i18n( $i->classes_taught ) ); ?></td>
							<td>—</td>
						</tr>
						<?php
					endforeach;
					Ui::table_close();
					?>
				</div>
			</div>
		<?php
		Ui::card_close();
	}

	/**
	 * Renders the v1.2 Promotions drilldown tab (catalog §8). Four cards in
	 * catalog order (volume → worth it → acquisition → action): Promo
	 * redemptions · Revenue from promotions (3-value stack, net as headline) ·
	 * New clients from promotions · Top promotions by net contribution (the
	 * card that deliberately ranks by net, not redemption count).
	 */
	private function render_panel_promotions_v12( array $data, string $currency ): void {
		// §9.7 graceful hiding — no promo codes ever created = feature absent.
		// Show one calm line instead of four em-dash cards nudging an unused feature.
		if ( empty( $data['has_codes'] ) ) {
			Ui::empty_state( __( 'No promo codes yet. Create one under Promo Codes and redemptions will show up here.', 'gather-grove-booking' ), '', '', '', true );

			return;
		}

		$redemptions = (float) ( $data['redemptions'] ?? 0 );
		$discount    = (float) ( $data['discount'] ?? 0 );
		$revenue     = (float) ( $data['revenue'] ?? 0 );
		$net         = (float) ( $data['net'] ?? 0 );
		$new_clients = (float) ( $data['new_clients'] ?? 0 );
		$top         = $data['top'] ?? [];
		?>
		<?php /* Card 1 — Promo redemptions (catalog §8.1) */ ?>
		<div class="gg-booking-panel-stats">
			<div class="gg-card gg-card--accent gg-booking-panel-stat">
				<span class="gg-booking-panel-stat__label">
					<?php esc_html_e( 'Promo redemptions', 'gather-grove-booking' ); ?>
					<?php $this->render_tooltip_trigger( __( 'Total promo code redemptions this period, with discount value applied.', 'gather-grove-booking' ), __( 'Promo redemptions', 'gather-grove-booking' ) ); ?>
				</span>
				<span class="<?php echo esc_attr( 'gg-booking-panel-stat__value' . ( 0.0 === $redemptions ? ' gg-booking-panel-stat__value--placeholder' : '' ) ); ?>">
					<?php echo esc_html( $this->format_kpi_value( $redemptions, 'integer', $currency ) ); ?>
				</span>
				<?php if ( $redemptions > 0 ) : ?>
					<span class="gg-booking-panel-stat__sublabel">
						<?php
						printf(
							/* translators: %s: total discount value applied */
							esc_html__( '%s in discounts applied', 'gather-grove-booking' ),
							esc_html( $this->format_kpi_value( $discount, 'currency', $currency ) )
						);
						?>
					</span>
				<?php endif; ?>
			</div>
		</div>

		<?php /* Card 2 — Revenue from promotions (catalog §8.2, 3-value stack, net headline) */ ?>
		<?php
		$this->drilldown_card_open(
			__( 'Revenue from promotions', 'gather-grove-booking' ),
			__( 'Total revenue from transactions where a promo code was applied this period. Revenue is the gross value; net contribution is what you collected after the discount.', 'gather-grove-booking' ),
			false
		);
		?>
			<div class="gg-booking-promo-stack">
				<div class="gg-booking-promo-stack__row">
					<span class="gg-booking-promo-stack__value"><?php echo esc_html( $this->format_kpi_value( $revenue, 'currency', $currency ) ); ?></span>
					<span class="gg-booking-promo-stack__label"><?php esc_html_e( 'Revenue from promotions', 'gather-grove-booking' ); ?></span>
				</div>
				<div class="gg-booking-promo-stack__row">
					<span class="gg-booking-promo-stack__value gg-booking-promo-stack__value--discount">&minus;&nbsp;<?php echo esc_html( $this->format_kpi_value( $discount, 'currency', $currency ) ); ?></span>
					<span class="gg-booking-promo-stack__label"><?php esc_html_e( 'Discount value given', 'gather-grove-booking' ); ?></span>
				</div>
				<div class="gg-booking-promo-stack__row gg-booking-promo-stack__row--net">
					<span class="gg-booking-promo-stack__value gg-booking-promo-stack__value--net"><?php echo esc_html( $this->format_kpi_value( $net, 'currency', $currency ) ); ?></span>
					<span class="gg-booking-promo-stack__label"><?php esc_html_e( 'Net contribution', 'gather-grove-booking' ); ?></span>
				</div>
			</div>
		<?php Ui::card_close(); ?>

		<?php /* Card 3 — New clients from promotions (catalog §8.3) */ ?>
		<div class="gg-booking-panel-stats">
			<?php $this->render_panel_stat(
				__( 'New clients from promotions', 'gather-grove-booking' ),
				$new_clients,
				'integer',
				$currency,
				'',
				__( 'Clients whose first-ever booking used a promo code. Promos that bring in new people pay back better than promos that discount regulars.', 'gather-grove-booking' )
			); ?>
		</div>

		<?php /* Card 4 — Top promotions by net contribution (catalog §8.4) */ ?>
		<?php
		$this->drilldown_card_open(
			__( 'Top promotions by net contribution', 'gather-grove-booking' ),
			__( 'Promo codes ranked by net revenue contribution (revenue earned minus discount given) — the most profitable promos to repeat, which is often not the most redeemed.', 'gather-grove-booking' )
		);
		Ui::table_open( [
			__( 'Code', 'gather-grove-booking' ),
			__( 'Redemptions', 'gather-grove-booking' ),
			__( 'Revenue', 'gather-grove-booking' ),
			__( 'Discount', 'gather-grove-booking' ),
			__( 'Net contribution', 'gather-grove-booking' ),
		] );
		if ( empty( $top ) ) :
			Ui::empty_row( __( 'No promo redemptions in this period.', 'gather-grove-booking' ), 5 );
		else :
			foreach ( $top as $row ) :
				?>
				<tr>
					<td class="gg-booking-table__primary"><?php echo esc_html( $row->code ); ?></td>
					<td><?php echo esc_html( number_format_i18n( $row->redemptions ) ); ?></td>
					<td><?php echo esc_html( $this->format_kpi_value( $row->revenue, 'currency', $currency ) ); ?></td>
					<td><?php echo esc_html( $this->format_kpi_value( $row->discount, 'currency', $currency ) ); ?></td>
					<td><strong class="<?php echo esc_attr( $row->net >= 0 ? 'gg-booking-net--positive' : 'gg-booking-net--negative' ); ?>"><?php echo esc_html( $this->format_kpi_value( $row->net, 'currency', $currency ) ); ?></strong></td>
				</tr>
				<?php
			endforeach;
		endif;
		Ui::table_close();
		Ui::card_close();
	}

	/**
	 * Renders the v1.2 Operations drilldown tab (catalog §7) — capacity
	 * intelligence. Five cards: booking sources, cancellation rate, aggregate
	 * no-show rate (with a deep-link to the Classes tab), peak vs off-peak
	 * capacity, and room capacity (§9.7 four-state hiding).
	 *
	 * v1.1 note: card 4 shows the aggregate chart for every studio. The
	 * catalog's per-location "select a location above" message is a v1.2
	 * behavior — it requires the global location switcher (§12), which v1.1
	 * doesn't render, so pointing at a nonexistent control would mislead.
	 */
	private function render_panel_operations_v12( array $data, string $currency ): void {
		$sources = $data['sources'] ?? [];
		$peak    = $data['peak'] ?? [];
		$rooms   = $data['rooms'] ?? [ 'total_configured' => 0, 'rows' => [] ];
		$total   = (int) ( $sources['total'] ?? 0 );
		?>
		<?php /* Card 1 — Booking sources (catalog §7.1) */ ?>
		<?php
		$this->drilldown_card_open(
			__( 'Booking sources', 'gather-grove-booking' ),
			__( 'Where bookings originated this period: client portal, admin entries, package redemptions, and other channels.', 'gather-grove-booking' )
		);
		Ui::table_open( [
			__( 'Source', 'gather-grove-booking' ),
			__( 'Bookings', 'gather-grove-booking' ),
			__( 'Share', 'gather-grove-booking' ),
		] );
		if ( $total <= 0 ) :
			Ui::empty_row( __( 'No bookings in this period.', 'gather-grove-booking' ), 3 );
		else :
			$buckets = [
				'portal'    => __( 'Client portal', 'gather-grove-booking' ),
				'admin'     => __( 'Admin entries', 'gather-grove-booking' ),
				'package'   => __( 'Package redemptions', 'gather-grove-booking' ),
				'comp_free' => __( 'Comp / free', 'gather-grove-booking' ),
			];
			foreach ( $buckets as $key => $label ) :
				$n = (int) ( $sources[ $key ] ?? 0 );
				if ( $n <= 0 ) {
					continue;
				}
				$share = ( $n / $total ) * 100.0;
				?>
				<tr>
					<td class="gg-booking-table__primary"><?php echo esc_html( $label ); ?></td>
					<td><?php echo esc_html( number_format_i18n( $n ) ); ?></td>
					<td><?php echo esc_html( number_format_i18n( $share, 1 ) ) . '%'; ?></td>
				</tr>
				<?php
			endforeach;
		endif;
		Ui::table_close();
		Ui::card_close();
		?>

		<?php /* Cards 2 + 3 — Cancellation rate + No-show rate (catalog §7.2-7.3) */ ?>
		<div class="gg-booking-panel-stats">
			<?php
			$cancel = (float) ( $data['cancellation_rate'] ?? 0 );
			$this->render_panel_stat(
				__( 'Booking cancellation rate', 'gather-grove-booking' ),
				$cancel,
				'percent',
				$currency,
				$cancel > 20.0 ? 'warning' : '',
				__( 'Percentage of bookings canceled by clients this period. Watch above 20% — it usually signals a friction point worth investigating.', 'gather-grove-booking' )
			);
			$this->render_panel_stat(
				__( 'No-show rate', 'gather-grove-booking' ),
				(float) ( $data['no_show_rate'] ?? 0 ),
				'percent',
				$currency,
				'',
				__( 'Percentage of booked spots that didn\'t check in this period. Differs from the per-class view by aggregating across all classes.', 'gather-grove-booking' )
			);
			?>
		</div>
		<p class="gg-booking-tab-link-row">
			<button type="button" class="gg-booking-tab-link" data-gg-tab="classes"><?php esc_html_e( 'See no-show rate by class →', 'gather-grove-booking' ); ?></button>
		</p>

		<?php /* Card 4 — Peak vs off-peak capacity (catalog §7.4; aggregate in v1.1) */ ?>
		<?php
		$this->drilldown_card_open(
			__( 'Peak vs off-peak capacity', 'gather-grove-booking' ),
			__( 'How class capacity is being used in peak hours (weekday evenings + weekend mornings) versus off-peak. Reveals where you have room to add classes and where you\'re already constrained.', 'gather-grove-booking' )
		);
		$pf = $peak['peak_fill'] ?? null;
		$of = $peak['offpeak_fill'] ?? null;
		if ( null === $pf && null === $of ) :
			Ui::empty_state( __( 'No capacity-bearing sessions in this period.', 'gather-grove-booking' ), '', '', '', true );
		else :
			Ui::table_open( [] ); // A key/value readout: no heading row.
			foreach ( [ [ __( 'Peak hours', 'gather-grove-booking' ), $pf ], [ __( 'Off-peak hours', 'gather-grove-booking' ), $of ] ] as $pair ) :
				?>
				<tr>
					<td class="gg-booking-table__primary"><?php echo esc_html( $pair[0] ); ?></td>
					<td><?php $this->fill_bar_cell( $pair[1] ); ?></td>
				</tr>
				<?php
			endforeach;
			Ui::table_close();
		endif;
		Ui::card_close();
		?>

		<?php
		/* Card 5 — Room capacity (catalog §7.5, §9.7 four-state). States 1
		   (single-room studio) and 4 (no rooms used this period) hide the card
		   entirely; we only render for a multi-room studio with room usage. */
		$total_rooms = (int) ( $rooms['total_configured'] ?? 0 );
		$room_rows   = $rooms['rows'] ?? [];
		if ( $total_rooms > 1 && ! empty( $room_rows ) ) :
			$single_room = ( 1 === count( $room_rows ) );
			$this->drilldown_card_open(
				__( 'Room capacity', 'gather-grove-booking' ),
				__( 'How class capacity is being used across each room this period. Helps identify underused rooms and overburdened ones.', 'gather-grove-booking' ),
				! $single_room
			);
			if ( $single_room ) :
				$only = $room_rows[0];
				/* State 3 — multi-room studio, only one room used this period. */
				?>
				<p class="gg-booking-report-section__note">
					<?php
					printf(
						/* translators: 1: room name, 2: fill percentage */
						esc_html__( 'Active room this period: %1$s (%2$s fill). Other rooms had no bookings in this window.', 'gather-grove-booking' ),
						'<strong>' . esc_html( $only->name ) . '</strong>',
						esc_html( number_format_i18n( (float) $only->fill_rate, 1 ) ) . '%'
					);
					?>
				</p>
				<?php
			else :
				/* State 2 — multi-room studio, all rooms used: ranked bars. */
				Ui::table_open( [
					__( 'Room', 'gather-grove-booking' ),
					__( 'Capacity used', 'gather-grove-booking' ),
				] );
				foreach ( $room_rows as $room ) :
					?>
					<tr>
						<td class="gg-booking-table__primary"><?php echo esc_html( $room->name ); ?></td>
						<td><?php $this->fill_bar_cell( $room->fill_rate ); ?></td>
					</tr>
					<?php
				endforeach;
				Ui::table_close();
			endif;
			Ui::card_close();
		endif;
	}


	private function render_transactions_table(
		array $transactions,
		string $range,
		string $date_from,
		string $date_to,
		string $type,
		int $paged,
		int $total_pages,
		int $total_rows
	): void {
		// Transaction type → badge label + variant (a stylesheet alias or a
		// semantic name; the stylesheet maps every alias to a semantic pair).
		$type_badges = [
			'purchase'           => [ 'label' => __( 'Class Pack', 'gather-grove-booking' ),   'variant' => 'pack' ],
			'membership'         => [ 'label' => __( 'Membership', 'gather-grove-booking' ),   'variant' => 'membership' ],
			'membership_renewal' => [ 'label' => __( 'Renewal', 'gather-grove-booking' ),      'variant' => 'info' ],
			'pay_ahead'          => [ 'label' => __( 'Paid Ahead', 'gather-grove-booking' ),   'variant' => 'membership' ],
			'late_fee'           => [ 'label' => __( 'Late Fee', 'gather-grove-booking' ),     'variant' => 'warning' ],
			'late_fee_payment'   => [ 'label' => __( 'Late Fee Paid', 'gather-grove-booking' ), 'variant' => 'warning' ],
			'booking_payment'    => [ 'label' => __( 'Drop-in', 'gather-grove-booking' ),      'variant' => 'accent' ],
			'cancellation'       => [ 'label' => __( 'Cancellation', 'gather-grove-booking' ), 'variant' => 'cancelled' ],
			'refund'             => [ 'label' => __( 'Refund', 'gather-grove-booking' ),       'variant' => 'refunded' ],
			'free'               => [ 'label' => __( 'Free', 'gather-grove-booking' ),         'variant' => 'free' ],
			'comp'               => [ 'label' => __( 'Comp', 'gather-grove-booking' ),         'variant' => 'comp' ],
		];
		$status_badges = [
			'completed' => [ 'label' => __( 'Completed', 'gather-grove-booking' ), 'variant' => 'success' ],
			'pending'   => [ 'label' => __( 'Pending', 'gather-grove-booking' ),   'variant' => 'pending' ],
			'waived'    => [ 'label' => __( 'Waived', 'gather-grove-booking' ),    'variant' => 'neutral' ],
			'failed'    => [ 'label' => __( 'Failed', 'gather-grove-booking' ),    'variant' => 'failed' ],
			'refunded'  => [ 'label' => __( 'Refunded', 'gather-grove-booking' ),  'variant' => 'refunded' ],
		];

		Ui::table_open( [
			__( 'Date', 'gather-grove-booking' ),
			__( 'Client', 'gather-grove-booking' ),
			__( 'Package', 'gather-grove-booking' ),
			__( 'Type', 'gather-grove-booking' ),
			__( 'Amount', 'gather-grove-booking' ),
			__( 'Status', 'gather-grove-booking' ),
			__( 'Stripe ID', 'gather-grove-booking' ),
			__( 'Actions', 'gather-grove-booking' ),
		], null, '', 'gg-booking-transactions-table' );

		foreach ( $transactions as $tx ) :
			$tx_status = $tx->status ?? 'completed';
			$badge     = $type_badges[ $tx->type ] ?? [ 'label' => ucfirst( $tx->type ?? '' ), 'variant' => 'neutral' ];
			$s_badge   = $status_badges[ $tx_status ] ?? [ 'label' => ucfirst( $tx_status ), 'variant' => 'neutral' ];
			?>
			<tr>
				<td><?php echo esc_html( wp_date( 'M j, Y g:i A', strtotime( $tx->created_at . ' UTC' ) ) ); ?></td>
				<td>
					<?php
					if ( ! empty( $tx->client_name ) ) {
						echo '<div class="gg-booking-table__stack">';
						if ( ! empty( $tx->wp_user_id ) ) {
							$client_url = add_query_arg(
								[
									'page'    => 'gg-booking-clients',
									'view'    => 'detail',
									'user_id' => (int) $tx->wp_user_id,
								],
								admin_url( 'admin.php' )
							);
							echo '<a href="' . esc_url( $client_url ) . '">' . esc_html( $tx->client_name ) . '</a>';
						} else {
							echo '<span>' . esc_html( $tx->client_name ) . '</span>';
						}
						if ( ! empty( $tx->client_email ) ) {
							Ui::muted( (string) $tx->client_email );
						}
						echo '</div>';
					} else {
						Ui::muted( __( 'Guest', 'gather-grove-booking' ) );
					}
					?>
				</td>
				<td><?php echo esc_html( $tx->package_name ?? '—' ); ?></td>
				<td><?php Ui::badge( (string) $badge['label'], (string) $badge['variant'] ); ?></td>
				<td><strong>
					<?php
					if ( 0.0 === (float) $tx->amount ) {
						echo esc_html__( 'Free', 'gather-grove-booking' );
					} else {
						echo '$' . esc_html( number_format( (float) $tx->amount, 2 ) );
					}
					?>
				</strong></td>
				<td><?php Ui::badge( (string) $s_badge['label'], (string) $s_badge['variant'] ); ?></td>
				<td>
					<?php
					if ( ! empty( $tx->stripe_id ) ) {
						$stripe_url = str_starts_with( $tx->stripe_id, 'sub_' )
							? 'https://dashboard.stripe.com/subscriptions/'
							: 'https://dashboard.stripe.com/payments/';
						printf(
							'<a href="%s" target="_blank" rel="noopener noreferrer" class="gg-booking-mono">%s&hellip;</a>',
							esc_url( $stripe_url . $tx->stripe_id ),
							esc_html( substr( $tx->stripe_id, 0, 20 ) )
						);
					} else {
						Ui::muted( '—' );
					}
					?>
				</td>
				<td>
					<?php
					$show_refund = ! empty( $tx->booking_id ) && 'refund' !== $tx->type && 'completed' === $tx_status;

					if ( $show_refund ) {
						// `.gg-booking-refund-btn` + data-booking-id / data-nonce: the refund modal in gather-grove-admin.js.
						Ui::row_actions( sprintf(
							'<button type="button" class="button button-small gg-booking-refund-btn" data-booking-id="%s" data-nonce="%s">%s</button>',
							esc_attr( (string) $tx->booking_id ),
							esc_attr( wp_create_nonce( 'gather_grove_process_refund' ) ),
							esc_html__( 'Refund', 'gather-grove-booking' )
						) );
					} elseif ( 'refund' === $tx->type ) {
						Ui::badge( __( 'Refunded', 'gather-grove-booking' ), 'refunded' );
					} else {
						Ui::muted( '—' );
					}
					?>
				</td>
			</tr>
			<?php
		endforeach;

		Ui::table_close();

		if ( $total_pages > 1 ) {
			Ui::pager(
				$total_rows,
				self::TX_PER_PAGE,
				$paged,
				add_query_arg(
					[
						'page'      => 'gg-booking-reports',
						'range'     => $range,
						'date_from' => $date_from,
						'date_to'   => $date_to,
						'type'      => $type,
					],
					admin_url( 'admin.php' )
				)
			);
		}
	}
}
