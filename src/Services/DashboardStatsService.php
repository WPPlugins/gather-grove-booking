<?php
/**
 * Dashboard stats — shared at-a-glance studio counters.
 *
 * Single source for the four headline numbers shown on the Booking admin
 * Dashboard AND the cross-plugin Gather Grove dashboard widget (Admin Shell
 * Phase B). Extracted from DashboardPage::get_stats() so the shell's
 * `dashboard_panel` callback can read the same numbers in a REST context
 * without depending on a wp-admin page object (contract §4.3).
 *
 * Transient-cached for 5 minutes under the same key DashboardPage has always
 * used (`gg_dashboard_stats`), so the existing booking-event cache
 * invalidation (`DashboardPage::invalidate_stats_cache()` → `invalidate()`)
 * keeps working unchanged.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\DateTimeHelper;

defined( 'ABSPATH' ) || exit;

final class DashboardStatsService {

	/** Transient key. Stable since the stats lived on DashboardPage. */
	public const CACHE_KEY = 'gather_grove_dashboard_stats';

	/** Cache lifetime. */
	private const CACHE_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Returns the four headline studio counters.
	 *
	 * @return array{todays_sessions:int, todays_bookings:int, weekly_revenue:float, active_clients:int}
	 */
	public static function get(): array {
		$cached = get_transient( self::CACHE_KEY );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;

		$timezone = DateTimeHelper::get_site_timezone();
		$tz       = new \DateTimeZone( $timezone );

		// Today boundaries in UTC.
		$today_start_utc = DateTimeHelper::format_for_db( DateTimeHelper::to_utc( new \DateTimeImmutable( 'today', $tz ) ) );
		$today_end_utc   = DateTimeHelper::format_for_db( DateTimeHelper::to_utc( new \DateTimeImmutable( 'tomorrow', $tz ) ) );

		// Start of this calendar week (Monday) in UTC, and "now" as the
		// upper bound for the revenue window.
		$week_start_utc = DateTimeHelper::format_for_db( DateTimeHelper::to_utc( new \DateTimeImmutable( 'monday this week', $tz ) ) );
		$now_utc        = DateTimeHelper::format_for_db( DateTimeHelper::to_utc( new \DateTimeImmutable( 'now', $tz ) ) );

		// 30 days ago in UTC.
		$thirty_ago_utc = DateTimeHelper::format_for_db( DateTimeHelper::to_utc( new \DateTimeImmutable( '-30 days', $tz ) ) );

		$sessions_table = DbTables::sessions();
		$bookings_table = DbTables::bookings();

		// Count every real class on today's schedule, not just the ones still
		// 'scheduled'. A class that already ran this morning flips to
		// 'completed' (auto-completion rule 50, or a manual check-in), so a
		// 'scheduled'-only filter undercounts the day. 'cancelled' / 'archived'
		// / 'postponed' are intentionally excluded — they aren't a class
		// happening today. Matches the unfiltered Today's Schedule list.
		$todays_sessions = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				 WHERE start_datetime >= %s AND start_datetime < %s
				   AND status IN ( 'scheduled', 'completed' )",
				$sessions_table,
				$today_start_utc,
				$today_end_utc
			)
		);

		$todays_bookings = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				 WHERE created_at >= %s AND created_at < %s",
				$bookings_table,
				$today_start_utc,
				$today_end_utc
			)
		);

		// Weekly revenue is sourced from the gg_transactions ledger — the
		// canonical revenue figure the Reports page uses (TransactionService::
		// REVENUE_TYPES). Summing bookings.amount_paid (the old behaviour)
		// silently dropped enrollment revenue: enrollment session bookings
		// carry amount_paid = 0 because the payment lives on the parent
		// enrollment row, so a $150 course read as $0 here. The ledger captures
		// drop-ins, packages, memberships, enrollments and gift cards alike,
		// and excludes refunds/comps, keeping this tile consistent with Reports.
		$weekly_revenue = TransactionService::get_revenue( $week_start_utc, $now_utc );

		$active_clients = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT( DISTINCT client_id ) FROM %i
				 WHERE status = %s AND client_id IS NOT NULL AND created_at >= %s",
				$bookings_table,
				'confirmed',
				$thirty_ago_utc
			)
		);

		$stats = [
			'todays_sessions' => $todays_sessions,
			'todays_bookings' => $todays_bookings,
			'weekly_revenue'  => $weekly_revenue,
			'active_clients'  => $active_clients,
		];

		set_transient( self::CACHE_KEY, $stats, self::CACHE_TTL );

		return $stats;
	}

	/**
	 * Drops the cached stats so the next read recomputes. Wired from
	 * DashboardPage's booking-event invalidation hooks.
	 */
	public static function invalidate(): void {
		delete_transient( self::CACHE_KEY );
	}
}
