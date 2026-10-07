<?php
/**
 * Reports demo-data filter (Demo Mode runtime gate, Phase 4a chunk 3).
 *
 * Demo bookings / clients / transactions / sessions are flagged `is_demo = 1`
 * (chunk 1) so a studio that turns Demo Mode on to experiment doesn't pollute
 * its real reporting numbers. Every aggregating query on the Reports page —
 * Snapshot, KPI bar, the six v1.2 drilldown tabs — and `TransactionService::
 * get_revenue()` append `clause( $alias )` to their WHERE so demo rows are
 * excluded by default.
 *
 * A QA toggle flips that off: append `?gg_demo_data=1` to the Reports URL
 * (capability-gated to gg_view_reports, read-only so no nonce) to include demo
 * rows — used to verify the seeder / demo flow without leaving Demo Mode. The
 * decision is also filterable via `gather_grove_reports_include_demo` so tests
 * (and any future persistent setting) can force either state.
 *
 * On the pure-demo gathergrove.io site every row is demo, so default reports
 * read empty there — acceptable, since demo visitors don't view wp-admin
 * reports, and QA can flip the toggle when they need to.
 *
 * @package GatherGrove\Booking
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services\Reports;

defined( 'ABSPATH' ) || exit;

final class DemoFilter {

	/**
	 * The answer while a Reports hub section runs: its Query's
	 * `include_demo` (core asked `gather_grove/reports/include_demo`, which
	 * Booking answers with include_demo() below). Null outside a section.
	 *
	 * @var bool|null
	 */
	private static ?bool $scoped = null;

	/**
	 * Run a report section's data callback with the include-demo answer its
	 * Query was built with, so a lazily loaded section (a REST request that
	 * carries no `gg_demo_data`) counts the same rows as the page around it.
	 *
	 * @template T
	 * @param bool            $include Whether demo rows count.
	 * @param callable(): T   $run     The callback.
	 * @return T
	 */
	public static function scoped( bool $include, callable $run ) {
		$previous     = self::$scoped;
		self::$scoped = $include;
		try {
			return $run();
		} finally {
			self::$scoped = $previous;
		}
	}

	/**
	 * Whether demo-flagged rows should be INCLUDED in reporting.
	 *
	 * Default false (exclude). True when an authorised viewer has flipped the
	 * QA toggle (`?gg_demo_data=1`). Filterable so tests / a future persistent
	 * setting can force either outcome.
	 */
	public static function include_demo(): bool {
		if ( null !== self::$scoped ) {
			return self::$scoped;
		}

		$enabled = false;

		// Read-only reporting view; no state mutation, so no nonce needed.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['gg_demo_data'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['gg_demo_data'] ) ) ) {
			$enabled = current_user_can( 'gg_view_reports' );
		}

		return (bool) apply_filters( 'gather_grove_reports_include_demo', $enabled );
	}

	/**
	 * SQL fragment excluding demo rows, to append to a WHERE clause.
	 *
	 * Returns `''` when demo rows should be included (QA toggle on), otherwise
	 * ` AND {alias}.is_demo = 0`. Pass the alias of the demo-flagged table in
	 * the query (e.g. 't' for transactions, 'b' for bookings, 's' for sessions,
	 * 'c' for clients); pass '' for an unaliased single-table query.
	 *
	 * Only the four tables carrying the is_demo column (sessions, bookings,
	 * clients, transactions) accept this clause — never attendance / waitlist /
	 * packages, which inherit exclusion through their join to a flagged table.
	 *
	 * @param string $alias Table alias used in the query, or '' if unaliased.
	 */
	/**
	 * The include-demo switch as a bindable integer for the literal clause
	 * `AND ( %d = 1 OR <alias>.is_demo = 0 )` — the same test as clause(),
	 * expressed so the SQL is one literal with every value on a placeholder.
	 */
	public static function flag(): int {
		return self::include_demo() ? 1 : 0;
	}

	public static function clause( string $alias = '' ): string {
		if ( self::include_demo() ) {
			return '';
		}

		$prefix = '' !== $alias ? $alias . '.' : '';

		return ' AND ' . $prefix . 'is_demo = 0';
	}
}
