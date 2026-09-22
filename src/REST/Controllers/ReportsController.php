<?php
/**
 * REST controller for the Reports admin page.
 *
 * Scaffolded in v0.7.113 as part of the pre-v1.1 prep so v1.1 and v1.2
 * can land endpoint bodies one PR at a time without also having to
 * register the namespace. All seven routes are stubbed and return
 * `gg_not_implemented` (HTTP 501) until their respective release fills
 * them in. See `docs/v1-1-reports-plan.md` for the response shapes.
 *
 * Routes (all under `gather-grove/v1/reports/`):
 *   GET /revenue-series   — v1.1 (Hero chart data; auto-bucketed)
 *   GET /tab/revenue      — v1.2 (Revenue tab)
 *   GET /tab/classes      — v1.2 (Classes tab)
 *   GET /tab/clients      — v1.2 (Clients tab)
 *   GET /tab/instructors  — v1.2 (Instructors tab)
 *   GET /tab/operations   — v1.2 (Operations tab)
 *   GET /tab/promotions   — v1.2 (Promotions tab)
 *
 * All routes require `gg_view_reports`. The REST nonce is automatic
 * per rule 13 — never manually verify here. RestNamespaceBridge
 * (rule 137) aliases the canonical `gather-grove/booking/v1` namespace
 * for cross-plugin consumers; both forms reach the same routes.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\REST\Controllers;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\Reports\DemoFilter;
use GatherGrove\Booking\Services\TransactionService;

final class ReportsController {

	private const NAMESPACE = 'gather-grove/v1';

	/**
	 * Registers all Reports routes. Called from RestApi::register_routes().
	 */
	public function register_routes(): void {
		// Every route below is gated by the same capability check, written out
		// in full at each registration site rather than hoisted into a shared
		// $auth variable. The repetition is deliberate: a permission_callback
		// held in a variable is invisible to static analysis, so a reader — or
		// a reviewer's scanner — cannot confirm the gate without following the
		// reference. Keeping current_user_can() literally beside the route it
		// protects makes the guarantee checkable where it matters.

		// Common date-range args used by every route.
		$range_args = [
			'start' => [
				'required'          => true,
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => [ $this, 'validate_date' ],
			],
			'end' => [
				'required'          => true,
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => [ $this, 'validate_date' ],
			],
			// Multi-location scaffolding (catalog §12). Accepted on every
			// Reports route so the v1.2 location switcher is a UI build, not a
			// contract change. v1.1 runs aggregate-only — null = all locations.
			'location_id' => [
				'required'          => false,
				'sanitize_callback' => 'absint',
				'default'           => null,
			],
		];

		// v1.1 — Revenue Trend Hero data feed. Includes the auto-bucketing
		// param so the Hero chart can request a specific granularity if
		// the studio wants to override the smart default.
		register_rest_route( self::NAMESPACE, '/reports/revenue-series', [
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'revenue_series' ],
				'permission_callback' => static function (): bool {
					return current_user_can( 'gg_view_reports' );
				},
				'args'                => array_merge( $range_args, [
					// Window mode (below) supplies neither start nor end, so they
					// must be optional on THIS route. The shared $range_args marks
					// them required (correct for the filter-driven tab feeds, wrong
					// for the self-contained Hero); array_merge lets these win.
					'start' => [
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => [ $this, 'validate_date' ],
					],
					'end' => [
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => [ $this, 'validate_date' ],
					],
					'bucket' => [
						'required'          => false,
						'sanitize_callback' => 'sanitize_key',
						'default'           => 'auto',
						'validate_callback' => function ( $value ): bool {
							return in_array( $value, [ 'auto', 'daily', 'weekly', 'monthly' ], true );
						},
					],
					'currency' => [
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
						'default'           => '',
					],
					'compare' => [
						'required'          => false,
						'sanitize_callback' => 'sanitize_key',
						'default'           => 'same',
						'validate_callback' => function ( $value ): bool {
							return in_array( $value, [ 'same', 'month', 'quarter', 'year' ], true );
						},
					],
					// v0.7.126 — self-contained Hero window. When present, the
					// endpoint computes its own rolling start/end (ending today)
					// and returns BOTH comparison series (previous span + a year
					// ago); `start`/`end`/`compare` are ignored. Absent = legacy
					// filter-driven mode.
					'window' => [
						'required'          => false,
						'sanitize_callback' => 'sanitize_key',
						'default'           => '',
						'validate_callback' => function ( $value ): bool {
							return '' === $value || in_array( $value, [ '30', '90', '365' ], true );
						},
					],
				] ),
			],
		] );

		// v0.7.127 — filter-driven "metric over time" chart. Unlike the
		// self-contained Hero (window mode), this one follows the page filter
		// (start/end required) and lets the studio pick which metric + line/bar
		
		register_rest_route( self::NAMESPACE, '/reports/metric-series', [
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'metric_series' ],
				'permission_callback' => static function (): bool {
					return current_user_can( 'gg_view_reports' );
				},
				'args'                => array_merge( $range_args, [
					'metric' => [
						'required'          => false,
						'sanitize_callback' => 'sanitize_key',
						'default'           => 'revenue',
						'validate_callback' => function ( $value ): bool {
							return in_array( $value, [ 'revenue', 'bookings', 'new_clients', 'fill_rate' ], true );
						},
					],
					'view' => [
						'required'          => false,
						'sanitize_callback' => 'sanitize_key',
						'default'           => 'line',
						'validate_callback' => function ( $value ): bool {
							return in_array( $value, [ 'line', 'bars' ], true );
						},
					],
					'bucket' => [
						'required'          => false,
						'sanitize_callback' => 'sanitize_key',
						'default'           => 'auto',
						'validate_callback' => function ( $value ): bool {
							return in_array( $value, [ 'auto', 'daily', 'weekly', 'monthly' ], true );
						},
					],
					'currency' => [
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
						'default'           => '',
					],
				] ),
			],
		] );

		// v1.2 — Drilldown tab feeds. These are the REST surface of the
		
		// route registration is removed from the free WordPress.org build
		
		// revenue-series + metric-series routes above (Snapshot/Hero/KPI
		// chart feeds), which stay free. All share the date-range shape;
		// per-tab filters land at v1.2 kickoff alongside the response bodies.
		
	}

	/**
	 * YYYY-MM-DD validator. Accepts the three valid month/day digit
	 * widths and refuses anything else. Range sanity (start <= end) is
	 * deferred to each callback — at scaffold time everything 501s
	 * anyway.
	 */
	public function validate_date( $value ): bool {
		if ( ! is_string( $value ) ) {
			return false;
		}
		return 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value );
	}

	// -------------------------------------------------------------------
	// v1.1
	// -------------------------------------------------------------------

	/**
	 * GET /reports/revenue-series
	 *
	 * Returns daily/weekly/monthly revenue bucketed for the selected
	 * range PLUS the same-length prior-period comparison series. Powers
	 * the Revenue Trend Hero chart on the Reports admin page.
	 *
	 * Response shape documented in docs/v1-1-reports-plan.md §
	 * "Revenue Trend Hero — design sketch".
	 *
	 * Caching: 5-min transient keyed on full param set. Reports pages
	 * reload often while a studio is exploring — 5 min absorbs the burst
	 * without staling beyond noticeable.
	 */
	public function revenue_series( \WP_REST_Request $request ) {
		$start    = (string) $request->get_param( 'start' );
		$end      = (string) $request->get_param( 'end' );
		$bucket   = (string) $request->get_param( 'bucket' );
		$currency = (string) $request->get_param( 'currency' );
		$compare  = (string) $request->get_param( 'compare' );
		$window   = (string) $request->get_param( 'window' );

		if ( '' === $currency ) {
			$currency = (string) SettingsManager::get( 'general.currency', 'USD' );
		}

		// v0.7.126 — self-contained rolling-window mode. The Hero owns its own
		// window (30/90/365 days, ending today) independent of the page filter,
		// and shows two comparisons at once: the immediately-preceding span and
		// the same window a year ago.
		if ( in_array( $window, [ '30', '90', '365' ], true ) ) {
			return $this->revenue_series_window( (int) $window, $currency );
		}

		// start must be on or before end.
		if ( strtotime( $start ) > strtotime( $end ) ) {
			return new \WP_Error(
				'gg_bad_range',
				__( 'Start date must be on or before end date.', 'gather-grove-booking' ),
				[ 'status' => 400 ]
			);
		}

		$resolved_bucket = $this->resolve_bucket( $bucket, $start, $end );

		// compare is part of the cache key — Month/Quarter/Year toggles
		// each produce a distinct comparison window now (v0.7.122), so
		// they must not collide on a single cached payload.
		$cache_key = 'gather_grove_reports_revenue_series_' . md5( $start . '|' . $end . '|' . $resolved_bucket . '|' . $currency . '|' . $compare );
		$cached    = get_transient( $cache_key );
		if ( false !== $cached && is_array( $cached ) ) {
			return rest_ensure_response( $cached );
		}

		$series              = $this->fetch_series( $start, $end, $resolved_bucket );
		[ $prior_start, $prior_end ] = $this->prior_range( $start, $end, $compare );
		$comparison_series   = $this->fetch_series( $prior_start, $prior_end, $resolved_bucket );

		$total            = $this->sum_series( $series );
		$comparison_total = $this->sum_series( $comparison_series );
		$delta_percent    = $this->delta_percent( $total, $comparison_total );
		$best_day         = $this->best_or_worst( $series, 'best' );
		$worst_day        = $this->best_or_worst( $series, 'worst' );

		$payload = [
			'currency'         => $currency,
			'bucket'           => $resolved_bucket,
			'series'           => $series,
			'comparison'       => [
				'start'  => $prior_start,
				'end'    => $prior_end,
				'series' => $comparison_series,
			],
			'total'            => round( $total, 2 ),
			'comparison_total' => round( $comparison_total, 2 ),
			'delta_percent'    => null === $delta_percent ? null : round( $delta_percent, 1 ),
			'best_day'         => $best_day,
			'worst_day'        => $worst_day,
		];

		set_transient( $cache_key, $payload, 5 * MINUTE_IN_SECONDS );

		return rest_ensure_response( $payload );
	}

	/**
	 * GET /reports/revenue-series?window=30|90|365
	 *
	 * Self-contained rolling-window feed for the redesigned Revenue Trend
	 * Hero. Computes its own window (ending today, site-local) so it is fully
	 * decoupled from the page's date filter, and returns the current series
	 * plus TWO comparisons:
	 *   - comparison_prev — the N days immediately before the window (momentum)
	 *   - comparison_year — the same window shifted back one year (seasonality)
	 *
	 * At window=365 the two comparisons describe the same span, so
	 * comparison_year.same_as_prev is true and the chart collapses them to a
	 * single dashed line.
	 *
	 * Bucketing is fixed per window: 30→daily, 90→weekly, 365→monthly.
	 */
	private function revenue_series_window( int $window, string $currency ) {
		$bucket = 30 === $window ? 'daily' : ( 90 === $window ? 'weekly' : 'monthly' );

		$cache_key = 'gather_grove_reports_revenue_window_' . md5( $window . '|' . $bucket . '|' . $currency . '|' . current_time( 'Y-m-d' ) );
		$cached    = get_transient( $cache_key );
		if ( false !== $cached && is_array( $cached ) ) {
			return rest_ensure_response( $cached );
		}

		// Window ends today (site-local), spans N calendar days inclusive.
		$end   = current_time( 'Y-m-d' );
		$start = gmdate( 'Y-m-d', strtotime( $end ) - ( $window - 1 ) * DAY_IN_SECONDS );

		// Previous span — the N days immediately preceding the window.
		$prev_end   = gmdate( 'Y-m-d', strtotime( $start ) - DAY_IN_SECONDS );
		$prev_start = gmdate( 'Y-m-d', strtotime( $prev_end ) - ( $window - 1 ) * DAY_IN_SECONDS );

		// Same window a year ago.
		$year_start = $this->shift_year( $start );
		$year_end   = $this->shift_year( $end );

		$series      = $this->fetch_series( $start, $end, $bucket );
		$prev_series = $this->fetch_series( $prev_start, $prev_end, $bucket );
		$year_series = $this->fetch_series( $year_start, $year_end, $bucket );

		$total      = $this->sum_series( $series );
		$prev_total = $this->sum_series( $prev_series );
		$year_total = $this->sum_series( $year_series );

		$round_delta = static function ( ?float $d ): ?float {
			return null === $d ? null : round( $d, 1 );
		};

		$payload = [
			'currency'        => $currency,
			'bucket'          => $bucket,
			'window'          => $window,
			'start'           => $start,
			'end'             => $end,
			'series'          => $series,
			'total'           => round( $total, 2 ),
			'comparison_prev' => [
				'start'         => $prev_start,
				'end'           => $prev_end,
				'series'        => $prev_series,
				'total'         => round( $prev_total, 2 ),
				'delta_percent' => $round_delta( $this->delta_percent( $total, $prev_total ) ),
			],
			'comparison_year' => [
				'start'         => $year_start,
				'end'           => $year_end,
				'series'        => $year_series,
				'total'         => round( $year_total, 2 ),
				'delta_percent' => $round_delta( $this->delta_percent( $total, $year_total ) ),
				// At 365 days the preceding span IS the prior year — the chart
				// draws one dashed line instead of two identical ones.
				'same_as_prev'  => 365 === $window,
			],
			'best_day'        => $this->best_or_worst( $series, 'best' ),
			'worst_day'       => $this->best_or_worst( $series, 'worst' ),
		];

		set_transient( $cache_key, $payload, 5 * MINUTE_IN_SECONDS );

		return rest_ensure_response( $payload );
	}

	/**
	 * Shifts a Y-m-d date back one calendar year (UTC). DateTime handles the
	 * Feb-29 → Feb-28 edge correctly.
	 */
	private function shift_year( string $date ): string {
		$dt = new \DateTime( $date, new \DateTimeZone( 'UTC' ) );
		$dt->modify( '-1 year' );
		return $dt->format( 'Y-m-d' );
	}

	/**
	 * GET /reports/metric-series
	 *
	 * Filter-driven "metric over time" feed for the second Reports chart. One
	 * of four metrics (revenue / bookings / new_clients / fill_rate) bucketed
	 * across the selected range, plus the same-length prior-period comparison.
	 * `view` (line|bars) is presentational — echoed back, doesn't affect data.
	 */
	public function metric_series( \WP_REST_Request $request ) {
		$start    = (string) $request->get_param( 'start' );
		$end      = (string) $request->get_param( 'end' );
		$metric   = (string) $request->get_param( 'metric' );
		$view     = (string) $request->get_param( 'view' );
		$bucket   = (string) $request->get_param( 'bucket' );
		$currency = (string) $request->get_param( 'currency' );

		if ( '' === $currency ) {
			$currency = (string) SettingsManager::get( 'general.currency', 'USD' );
		}
		if ( strtotime( $start ) > strtotime( $end ) ) {
			return new \WP_Error(
				'gg_bad_range',
				__( 'Start date must be on or before end date.', 'gather-grove-booking' ),
				[ 'status' => 400 ]
			);
		}

		$resolved_bucket             = $this->resolve_bucket( $bucket, $start, $end );
		[ $prior_start, $prior_end ] = $this->prior_range( $start, $end, 'same' );

		// view is presentational, so it's deliberately NOT part of the cache key.
		$cache_key = 'gather_grove_reports_metric_series_' . md5( $metric . '|' . $start . '|' . $end . '|' . $resolved_bucket . '|' . $currency );
		$cached    = get_transient( $cache_key );
		if ( false !== $cached && is_array( $cached ) ) {
			$cached['view'] = $view;
			return rest_ensure_response( $cached );
		}

		$series     = $this->fetch_metric_series( $metric, $start, $end, $resolved_bucket );
		$comparison = $this->fetch_metric_series( $metric, $prior_start, $prior_end, $resolved_bucket );
		$total      = $this->metric_total( $metric, $start, $end );
		$comp_total = $this->metric_total( $metric, $prior_start, $prior_end );
		$delta      = $this->delta_percent( $total, $comp_total );
		$meta       = $this->metric_meta( $metric );

		$payload = [
			'metric'           => $metric,
			'view'             => $view,
			'label'            => $meta['label'],
			'format'           => $meta['format'],
			'currency'         => $currency,
			'bucket'           => $resolved_bucket,
			'series'           => $series,
			'comparison'       => [
				'start'  => $prior_start,
				'end'    => $prior_end,
				'series' => $comparison,
			],
			'total'            => round( $total, 2 ),
			'comparison_total' => round( $comp_total, 2 ),
			'delta_percent'    => null === $delta ? null : round( $delta, 1 ),
		];

		set_transient( $cache_key, $payload, 5 * MINUTE_IN_SECONDS );

		return rest_ensure_response( $payload );
	}

	/**
	 * Human label + value format for a metric. Format drives client-side
	 * number formatting (currency / integer / percent).
	 *
	 * @return array{label: string, format: string}
	 */
	private function metric_meta( string $metric ): array {
		switch ( $metric ) {
			case 'bookings':
				return [ 'label' => __( 'Bookings', 'gather-grove-booking' ), 'format' => 'integer' ];
			case 'new_clients':
				return [ 'label' => __( 'New clients', 'gather-grove-booking' ), 'format' => 'integer' ];
			case 'fill_rate':
				return [ 'label' => __( 'Class fill rate', 'gather-grove-booking' ), 'format' => 'percent' ];
			case 'revenue':
			default:
				return [ 'label' => __( 'Revenue', 'gather-grove-booking' ), 'format' => 'currency' ];
		}
	}

	/**
	 * Buckets one metric across [start,end]. Returns array<int,{date,value}>.
	 * Revenue/bookings bucket on created_at; new_clients buckets each client's
	 * first-ever booking; fill_rate buckets sessions on start_datetime.
	 *
	 * The bucket expression is one bound CASE over the bucket name — monthly
	 * → DATE_FORMAT( col, '%Y-%m-01' ), weekly → the Monday of the row's week,
	 * anything else → DATE( col ) — so each statement is a single literal
	 * string for $wpdb->prepare() (the `%%` survives prepare as a literal %).
	 */
	private function fetch_metric_series( string $metric, string $start, string $end, string $bucket ): array {
		global $wpdb;
		$from = $start . ' 00:00:00';
		$to   = $end . ' 23:59:59';

		switch ( $metric ) {
			case 'bookings':
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT CASE %s
						          WHEN 'monthly' THEN DATE_FORMAT( created_at, '%%Y-%%m-01' )
						          WHEN 'weekly' THEN DATE( DATE_SUB( created_at, INTERVAL ( WEEKDAY( created_at ) ) DAY ) )
						          ELSE DATE( created_at ) END AS bucket_date,
						        COUNT(*) AS value
						 FROM %i
						 WHERE status IN ( 'confirmed', 'attended', 'no_show', 'late_cancel' )
						   AND created_at BETWEEN %s AND %s AND ( %d = 1 OR is_demo = 0 )
						 GROUP BY bucket_date ORDER BY bucket_date ASC",
						$bucket,
						DbTables::bookings(),
						$from,
						$to,
						DemoFilter::flag()
					),
					ARRAY_A
				);
				break;

			case 'new_clients':
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT CASE %s
						          WHEN 'monthly' THEN DATE_FORMAT( firsts.first_at, '%%Y-%%m-01' )
						          WHEN 'weekly' THEN DATE( DATE_SUB( firsts.first_at, INTERVAL ( WEEKDAY( firsts.first_at ) ) DAY ) )
						          ELSE DATE( firsts.first_at ) END AS bucket_date,
						        COUNT(*) AS value
						 FROM (
						   SELECT client_id, MIN( created_at ) AS first_at
						   FROM %i
						   WHERE status IN ( 'confirmed', 'attended', 'no_show', 'late_cancel' )
						     AND client_id IS NOT NULL AND ( %d = 1 OR is_demo = 0 )
						   GROUP BY client_id
						 ) firsts
						 WHERE firsts.first_at BETWEEN %s AND %s
						 GROUP BY bucket_date ORDER BY bucket_date ASC",
						$bucket,
						DbTables::bookings(),
						DemoFilter::flag(),
						$from,
						$to
					),
					ARRAY_A
				);
				break;

			case 'fill_rate':
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT CASE %s
						          WHEN 'monthly' THEN DATE_FORMAT( start_datetime, '%%Y-%%m-01' )
						          WHEN 'weekly' THEN DATE( DATE_SUB( start_datetime, INTERVAL ( WEEKDAY( start_datetime ) ) DAY ) )
						          ELSE DATE( start_datetime ) END AS bucket_date,
						   CASE WHEN SUM( capacity ) = 0 THEN 0
						        ELSE ( SUM( seats_taken ) / SUM( capacity ) ) * 100 END AS value
						 FROM %i
						 WHERE status IN ( 'scheduled', 'completed' )
						   AND start_datetime BETWEEN %s AND %s AND ( %d = 1 OR is_demo = 0 )
						 GROUP BY bucket_date ORDER BY bucket_date ASC",
						$bucket,
						DbTables::sessions(),
						$from,
						$to,
						DemoFilter::flag()
					),
					ARRAY_A
				);
				break;

			case 'revenue':
			default:
				// Revenue types (TransactionService::REVENUE_TYPES) ride on one
				// comma-separated %s via FIND_IN_SET, not a placeholder list.
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT CASE %s
						          WHEN 'monthly' THEN DATE_FORMAT( t.created_at, '%%Y-%%m-01' )
						          WHEN 'weekly' THEN DATE( DATE_SUB( t.created_at, INTERVAL ( WEEKDAY( t.created_at ) ) DAY ) )
						          ELSE DATE( t.created_at ) END AS bucket_date,
						        COALESCE( SUM( t.amount ), 0 ) AS value
						 FROM %i t
						 WHERE FIND_IN_SET( t.type, %s ) AND t.status = 'completed' AND t.amount > 0
						   AND t.created_at BETWEEN %s AND %s AND ( %d = 1 OR t.is_demo = 0 )
						 GROUP BY bucket_date ORDER BY bucket_date ASC",
						$bucket,
						DbTables::transactions(),
						implode( ',', TransactionService::REVENUE_TYPES ),
						$from,
						$to,
						DemoFilter::flag()
					),
					ARRAY_A
				);
				break;
		}

		if ( ! is_array( $rows ) ) {
			return [];
		}

		return array_map(
			static fn( array $r ): array => [
				'date'  => (string) $r['bucket_date'],
				'value' => round( (float) $r['value'], 2 ),
			],
			$rows
		);
	}

	/**
	 * Headline total for a metric over [start,end]. Sum for revenue/bookings/
	 * new_clients; weighted fill % for fill_rate (not a sum).
	 */
	private function metric_total( string $metric, string $start, string $end ): float {
		global $wpdb;
		$from = $start . ' 00:00:00';
		$to   = $end . ' 23:59:59';

		switch ( $metric ) {
			case 'bookings':
				return (float) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT COUNT(*) FROM %i
						 WHERE status IN ( 'confirmed', 'attended', 'no_show', 'late_cancel' )
						   AND created_at BETWEEN %s AND %s AND ( %d = 1 OR is_demo = 0 )",
						DbTables::bookings(),
						$from,
						$to,
						DemoFilter::flag()
					)
				);

			case 'new_clients':
				return (float) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT COUNT(*) FROM (
						   SELECT client_id, MIN( created_at ) AS first_at
						   FROM %i
						   WHERE status IN ( 'confirmed', 'attended', 'no_show', 'late_cancel' )
						     AND client_id IS NOT NULL AND ( %d = 1 OR is_demo = 0 )
						   GROUP BY client_id
						 ) firsts WHERE firsts.first_at BETWEEN %s AND %s",
						DbTables::bookings(),
						DemoFilter::flag(),
						$from,
						$to
					)
				);

			case 'fill_rate':
				$row = $wpdb->get_row(
					$wpdb->prepare(
						"SELECT COALESCE( SUM( seats_taken ), 0 ) AS taken, COALESCE( SUM( capacity ), 0 ) AS cap
						 FROM %i
						 WHERE status IN ( 'scheduled', 'completed' )
						   AND start_datetime BETWEEN %s AND %s AND ( %d = 1 OR is_demo = 0 )",
						DbTables::sessions(),
						$from,
						$to,
						DemoFilter::flag()
					)
				);
				if ( ! $row || 0.0 === (float) $row->cap ) {
					return 0.0;
				}
				return ( (float) $row->taken / (float) $row->cap ) * 100.0;

			case 'revenue':
			default:
				return (float) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT COALESCE( SUM( amount ), 0 ) FROM %i
						 WHERE FIND_IN_SET( type, %s ) AND status = 'completed' AND amount > 0
						   AND created_at BETWEEN %s AND %s AND ( %d = 1 OR is_demo = 0 )",
						DbTables::transactions(),
						implode( ',', TransactionService::REVENUE_TYPES ),
						$from,
						$to,
						DemoFilter::flag()
					)
				);
		}
	}

	/**
	 * Resolves 'auto' bucket to a concrete one based on the range span.
	 * Concrete values (daily/weekly/monthly) pass through unchanged.
	 */
	private function resolve_bucket( string $bucket, string $start, string $end ): string {
		if ( 'auto' !== $bucket ) {
			return $bucket;
		}
		$days = (int) round( ( strtotime( $end ) - strtotime( $start ) ) / DAY_IN_SECONDS ) + 1;
		if ( $days <= 60 ) {
			return 'daily';
		}
		if ( $days <= 365 ) {
			return 'weekly';
		}
		return 'monthly';
	}

	/**
	 * Resolves the comparison window for the Hero chart.
	 *
	 * Four modes:
	 * - `same`    — previous period of identical length (default; matches
	 *                ReportsPage::resolve_prior_range() so KPI bar deltas
	 *                agree with the Hero in this mode).
	 * - `month`   — both bounds shifted back 1 calendar month.
	 * - `quarter` — both bounds shifted back 3 calendar months.
	 * - `year`    — both bounds shifted back 1 calendar year.
	 *
	 * For `month`/`quarter`/`year`, PHP's `DateTime::modify('-N month')`
	 * handles month-end overflow correctly (e.g., March 31 - 1 month
	 * normalises to the last day of February). This is what users expect
	 * when comparing "May 1-23" to "April 1-23" via the toggle.
	 *
	 * The catalog (§9.3) requires the comparison label to use the actual
	 * prior-period name ("vs April" / "vs Q1 2026" / "vs 2025") whenever
	 * the window aligns with a calendar period. Calendar-aware offsets
	 * here are what make that label resolve naturally — same offset
	 * detection runs against `comparison.start` / `comparison.end` in
	 * the response.
	 */
	private function prior_range( string $start, string $end, string $compare = 'same' ): array {
		if ( 'same' === $compare ) {
			$start_ts = strtotime( $start );
			$end_ts   = strtotime( $end );
			$span     = $end_ts - $start_ts;
			return [
				gmdate( 'Y-m-d', $start_ts - $span - DAY_IN_SECONDS ),
				gmdate( 'Y-m-d', $start_ts - DAY_IN_SECONDS ),
			];
		}

		$offset = [
			'month'   => '-1 month',
			'quarter' => '-3 months',
			'year'    => '-1 year',
		][ $compare ] ?? '-1 month';

		$tz       = new \DateTimeZone( 'UTC' );
		$start_dt = new \DateTime( $start, $tz );
		$end_dt   = new \DateTime( $end, $tz );
		$start_dt->modify( $offset );
		$end_dt->modify( $offset );

		return [
			$start_dt->format( 'Y-m-d' ),
			$end_dt->format( 'Y-m-d' ),
		];
	}

	/**
	 * Returns array<int, {date: string, amount: float}>. Empty array if
	 * no rows. Date format depends on bucket — daily returns YYYY-MM-DD,
	 * weekly returns the Monday-of-week as YYYY-MM-DD, monthly returns
	 * YYYY-MM-01 for sortability.
	 *
	 * Type whitelist comes from TransactionService::REVENUE_TYPES — the
	 * single source of truth per the rule-32 extension landed in this
	 * release.
	 */
	private function fetch_series( string $start, string $end, string $bucket ): array {
		global $wpdb;

		// The bucket expression is one bound CASE over the bucket name. Weekly
		// is the ISO week start (Monday): DATE_SUB to the Monday of the row's
		// week so bucket_date is a real, sortable date — not a YYYYWW string
		// that's harder to consume in JS. Anything but monthly/weekly is daily.
		// Revenue types ride on one comma-separated %s via FIND_IN_SET.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT
				   CASE %s
				     WHEN 'monthly' THEN DATE_FORMAT( t.created_at, '%%Y-%%m-01' )
				     WHEN 'weekly' THEN DATE( DATE_SUB( t.created_at, INTERVAL ( WEEKDAY( t.created_at ) ) DAY ) )
				     ELSE DATE( t.created_at ) END AS bucket_date,
				   COALESCE( SUM( t.amount ), 0 ) AS amount
				 FROM %i t
				 WHERE FIND_IN_SET( t.type, %s )
				   AND t.status = 'completed'
				   AND t.amount > 0
				   AND t.created_at BETWEEN %s AND %s AND ( %d = 1 OR t.is_demo = 0 )
				 GROUP BY bucket_date
				 ORDER BY bucket_date ASC",
				$bucket,
				DbTables::transactions(),
				implode( ',', TransactionService::REVENUE_TYPES ),
				$start . ' 00:00:00',
				$end . ' 23:59:59',
				DemoFilter::flag()
			),
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			return [];
		}

		return array_map(
			static fn( array $row ): array => [
				'date'   => (string) $row['bucket_date'],
				'amount' => round( (float) $row['amount'], 2 ),
			],
			$rows
		);
	}

	private function sum_series( array $series ): float {
		$total = 0.0;
		foreach ( $series as $row ) {
			$total += (float) $row['amount'];
		}
		return $total;
	}

	/**
	 * Percent change from prior to current. Null when prior is zero —
	 * dividing by zero gives no meaningful delta to render.
	 */
	private function delta_percent( float $current, float $prior ): ?float {
		if ( $prior <= 0.0 ) {
			return null;
		}
		return ( ( $current - $prior ) / $prior ) * 100.0;
	}

	/**
	 * Highest/lowest single-bucket entry in the series, or null when
	 * the series is empty. JS uses these for the on-chart annotations
	 * per the locked v1.1 Hero spec.
	 */
	private function best_or_worst( array $series, string $which ): ?array {
		if ( empty( $series ) ) {
			return null;
		}
		$pick = $series[0];
		foreach ( $series as $row ) {
			if ( 'best' === $which && (float) $row['amount'] > (float) $pick['amount'] ) {
				$pick = $row;
			} elseif ( 'worst' === $which && (float) $row['amount'] < (float) $pick['amount'] ) {
				$pick = $row;
			}
		}
		return [
			'date'   => (string) $pick['date'],
			'amount' => round( (float) $pick['amount'], 2 ),
		];
	}

	// -------------------------------------------------------------------
	// v1.2
	// -------------------------------------------------------------------

	public function tab_revenue( \WP_REST_Request $request ) {
		// v0.7.123 — server-side render path lives in
		// ReportsPage::render_panel_revenue() consuming
		// get_v12_revenue_tab_data(). The REST body stays at 501 until
		// a JS-driven re-fetch consumer ships (no caller today). When
		// that lands, extract the data helpers from ReportsPage into a
		// shared service so the controller doesn't need to instantiate
		// the admin page class.
		return $this->not_implemented( 'tab_revenue', 'v1.2 (server-side render only for now)' );
	}

	public function tab_classes( \WP_REST_Request $request ) {
		return $this->not_implemented( 'tab_classes', 'v1.2' );
	}

	public function tab_clients( \WP_REST_Request $request ) {
		return $this->not_implemented( 'tab_clients', 'v1.2' );
	}

	public function tab_instructors( \WP_REST_Request $request ) {
		return $this->not_implemented( 'tab_instructors', 'v1.2' );
	}

	public function tab_operations( \WP_REST_Request $request ) {
		return $this->not_implemented( 'tab_operations', 'v1.2' );
	}

	public function tab_promotions( \WP_REST_Request $request ) {
		return $this->not_implemented( 'tab_promotions', 'v1.2' );
	}

	/**
	 * Shared 501 stub. Loud-by-default so accidental callers during the
	 * v1.1 / v1.2 build see a clear "not yet" instead of a silent empty
	 * payload.
	 */
	private function not_implemented( string $route, string $milestone ): \WP_Error {
		return new \WP_Error(
			'gg_not_implemented',
			sprintf(
				/* translators: 1: route name, 2: target release */
				__( 'Reports endpoint "%1$s" is scaffolded but not yet implemented. Target release: %2$s.', 'gather-grove-booking' ),
				$route,
				$milestone
			),
			[ 'status' => 501 ]
		);
	}
}
