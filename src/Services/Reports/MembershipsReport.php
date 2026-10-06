<?php
/**
 * MembershipsReport — the one reader of membership STATE for reporting.
 *
 * @package GatherGrove\Booking\Services\Reports
 * @since 1.237.0
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services\Reports;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;

/**
 * Rule 32 splits reporting in two. Money (revenue, refunds, anything a
 * studio was paid) is read from the ledger through TransactionService.
 * Membership and package STATE — who is a member right now, who is past
 * due, who cancelled, what renews next week — lives on gg_client_packages
 * and is read HERE, never with ad-hoc SQL in an admin page. The Reports
 * page KPI ("Active memberships"), revenue per active member, membership
 * churn and the Memberships section all call this class, so they cannot
 * disagree about who counts as a member.
 *
 * What a membership is: a gg_client_packages row whose package carries
 * `gg_package_type = 'membership'` in postmeta.
 *
 * Who counts as a member (THE definition, docs/reports-kpi-catalog.md §13):
 * a membership whose status is
 *   - `active`    — in good standing;
 *   - `exhausted` — a limited membership that has used this period's
 *                   sessions. Allowance bookkeeping, not payment state: the
 *                   member is still paying and the next renewal restores
 *                   `active` (WebhookController, rule 25's neighbour);
 *   - `pending`   — a new membership whose first payment hasn't cleared
 *                   (rule 25 treats it as owned everywhere else);
 *   - `past_due`  — a renewal failed and is being retried. Still a member
 *                   until the membership is cancelled; inside `grace_until`
 *                   they can still book.
 * For a moment in the past, a membership that has since ended (`cancelled`,
 * `expired`, `refunded`) also counts when it ended after that moment
 * (cancelled_at, or expires_at when no cancellation was recorded), so the
 * KPI's prior-period figure is the membership base as it actually was.
 *
 * Demo Mode: gg_client_packages has no is_demo column, so every query here
 * excludes demo rows through the member's gg_clients row (DemoFilter).
 *
 * Households: a membership can belong to a dependent (a child) whose
 * gg_clients row points at a payer through household_parent_id. Names
 * resolve the way TransactionService::get_transactions() resolves them:
 * the member's WP user, then their gg_clients row, then the payer's user,
 * then the payer's row. The payer's name is carried separately so the list
 * can say who pays — and comes from the membership's recorded payer
 * (gg_client_packages.payer_client_id, 1.239.0): whose Stripe customer the
 * subscription is on, empty when members pay for themselves. Rows with no
 * payer recorded fall back to the household payer. */
final class MembershipsReport {

	/** Statuses that make someone a member right now. */
	public const LIVE_STATUSES = array( 'active', 'exhausted', 'pending', 'past_due' );

	/** Statuses that mean the membership has ended. */
	public const ENDED_STATUSES = array( 'cancelled', 'expired', 'refunded' );

	/** Most rows the member list (and its CSV) will return. */
	public const LIST_CAP = 5000;

	/**
	 * The list filters a count can link to. `live` is "every member".
	 */
	public const LIST_STATUSES = array( 'live', 'active', 'pending', 'past_due', 'grace', 'cancelled', 'renewing', 'plans' );

	/** Billing periods per year, by the Stripe interval stored on the row. */
	private const PERIODS_PER_YEAR = array(
		'day'   => 365.0,
		'week'  => 52.0,
		'month' => 12.0,
		'year'  => 1.0,
	);

	// ---------------------------------------------------------------------
	// The shared definition
	// ---------------------------------------------------------------------

	/**
	 * How many memberships were held at a UTC moment. The "Active
	 * memberships" KPI, revenue per active member and the churn denominator
	 * all read this number.
	 *
	 * @param string $at UTC 'Y-m-d H:i:s'.
	 */
	public static function count_active_at( string $at ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reporting read; tables via DbTables.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*)
				 FROM %i cp
				 LEFT JOIN %i c ON c.id = cp.client_id
				 WHERE EXISTS (
				   SELECT 1 FROM {$wpdb->postmeta} pm
				   WHERE pm.post_id = cp.package_id
				     AND pm.meta_key = 'gg_package_type'
				     AND pm.meta_value = 'membership'
				 )
				 AND cp.purchased_at <= %s
				 AND (
				   cp.status IN ( 'active', 'exhausted', 'pending', 'past_due' )
				   OR ( cp.status IN ( 'cancelled', 'expired', 'refunded' )
				        AND COALESCE( cp.cancelled_at, cp.expires_at ) > %s )
				 )
				 AND ( %d = 1 OR COALESCE( c.is_demo, 0 ) = 0 )",
				DbTables::client_packages(),
				DbTables::clients(),
				$at,
				$at,
				DemoFilter::flag()
			)
		);
	}

	/**
	 * Memberships cancelled in a window — every row whose cancellation was
	 * recorded then, including ones set to end at the close of the current
	 * billing period.
	 */
	public static function count_cancelled_between( string $start, string $end ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reporting read; tables via DbTables.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*)
				 FROM %i cp
				 LEFT JOIN %i c ON c.id = cp.client_id
				 WHERE EXISTS (
				   SELECT 1 FROM {$wpdb->postmeta} pm
				   WHERE pm.post_id = cp.package_id
				     AND pm.meta_key = 'gg_package_type'
				     AND pm.meta_value = 'membership'
				 )
				 AND cp.cancelled_at BETWEEN %s AND %s
				 AND ( %d = 1 OR COALESCE( c.is_demo, 0 ) = 0 )",
				DbTables::client_packages(),
				DbTables::clients(),
				$start,
				$end,
				DemoFilter::flag()
			)
		);
	}

	/**
	 * Membership churn (catalog §5.4): memberships cancelled in the window
	 * as a share of the memberships held when it began. 0 when nobody was a
	 * member at the start.
	 */
	public static function churn_rate( string $start, string $end ): float {
		$at_start = self::count_active_at( $start );

		return $at_start > 0 ? ( self::count_cancelled_between( $start, $end ) / $at_start ) * 100.0 : 0.0;
	}

	/**
	 * Catalog §9.7: has this studio ever sold a membership? The Memberships
	 * section is hidden entirely when not.
	 */
	public static function has_memberships(): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reporting read; tables via DbTables.
		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1
				 FROM %i cp
				 WHERE EXISTS (
				   SELECT 1 FROM {$wpdb->postmeta} pm
				   WHERE pm.post_id = cp.package_id
				     AND pm.meta_key = 'gg_package_type'
				     AND pm.meta_value = 'membership'
				 )
				 LIMIT 1",
				DbTables::client_packages()
			)
		);
	}

	// ---------------------------------------------------------------------
	// Status counts
	// ---------------------------------------------------------------------

	/**
	 * Today's membership state, plus the cancellations in the selected
	 * window. `members` = active + pending + past_due, which is
	 * count_active_at( now ).
	 *
	 * @param string $start UTC window start.
	 * @param string $end   UTC window end.
	 * @param string $now   UTC now (for the grace comparison).
	 * @return array{members: int, active: int, used_up: int, pending: int, past_due: int, in_grace: int, cancelled: int}
	 */
	public static function status_counts( string $start, string $end, string $now ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reporting read; tables via DbTables.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
				   COALESCE( SUM( cp.status IN ( 'active', 'exhausted' ) ), 0 )                AS active,
				   COALESCE( SUM( cp.status = 'exhausted' ), 0 )                               AS used_up,
				   COALESCE( SUM( cp.status = 'pending' ), 0 )                                 AS pending,
				   COALESCE( SUM( cp.status = 'past_due' ), 0 )                                AS past_due,
				   COALESCE( SUM( cp.status = 'past_due' AND cp.grace_until > %s ), 0 )       AS in_grace,
				   COALESCE( SUM( cp.cancelled_at BETWEEN %s AND %s ), 0 )                     AS cancelled
				 FROM %i cp
				 LEFT JOIN %i c ON c.id = cp.client_id
				 WHERE EXISTS (
				   SELECT 1 FROM {$wpdb->postmeta} pm
				   WHERE pm.post_id = cp.package_id
				     AND pm.meta_key = 'gg_package_type'
				     AND pm.meta_value = 'membership'
				 )
				 AND ( %d = 1 OR COALESCE( c.is_demo, 0 ) = 0 )",
				$now,
				$start,
				$end,
				DbTables::client_packages(),
				DbTables::clients(),
				DemoFilter::flag()
			)
		);

		$active   = (int) ( $row->active ?? 0 );
		$pending  = (int) ( $row->pending ?? 0 );
		$past_due = (int) ( $row->past_due ?? 0 );

		return array(
			'members'   => $active + $pending + $past_due,
			'active'    => $active,
			'used_up'   => (int) ( $row->used_up ?? 0 ),
			'pending'   => $pending,
			'past_due'  => $past_due,
			'in_grace'  => (int) ( $row->in_grace ?? 0 ),
			'cancelled' => (int) ( $row->cancelled ?? 0 ),
		);
	}

	// ---------------------------------------------------------------------
	// The list behind every count
	// ---------------------------------------------------------------------

	/**
	 * Normalises a list filter from request input. Unknown values fall back
	 * to "every member"; the renewal horizon is 7 or 30 days.
	 *
	 * @param array<string, mixed> $raw Request input (already unslashed).
	 * @return array{status: string, package_id: int, days: int, reason: ?string}
	 */
	public static function normalize_filter( array $raw ): array {
		$status = sanitize_key( (string) ( $raw['status'] ?? 'live' ) );
		if ( ! in_array( $status, self::LIST_STATUSES, true ) ) {
			$status = 'live';
		}

		$days = (int) ( $raw['days'] ?? 0 );
		$days = 'renewing' === $status ? ( 7 === $days ? 7 : 30 ) : 0;

		// A cancellation reason is matched exactly; `reason=` with an empty
		// value means "no reason given". Absent means "any reason".
		$reason = null;
		if ( 'cancelled' === $status && array_key_exists( 'reason', $raw ) ) {
			$reason = trim( sanitize_text_field( (string) $raw['reason'] ) );
		}

		return array(
			'status'     => $status,
			'package_id' => max( 0, (int) ( $raw['package_id'] ?? 0 ) ),
			'days'       => $days,
			'reason'     => $reason,
		);
	}

	/**
	 * The memberships (or, for `plans`, the payment plans) behind a count,
	 * with the member resolved through their household.
	 *
	 * @param array{status: string, package_id: int, days: int, reason: ?string} $filter From normalize_filter().
	 * @param string $start UTC window start (cancellations).
	 * @param string $end   UTC window end.
	 * @param string $now   UTC now.
	 * @return array<int, object>
	 */
	public static function members( array $filter, string $start, string $end, string $now ): array {
		global $wpdb;

		$status     = (string) $filter['status'];
		$plans      = 'plans' === $status ? 1 : 0;
		$package_id = (int) $filter['package_id'];
		$has_reason = null !== $filter['reason'] ? 1 : 0;
		$reason     = (string) ( $filter['reason'] ?? '' );
		$horizon    = gmdate( 'Y-m-d H:i:s', strtotime( $now . ' UTC' ) + max( 0, (int) $filter['days'] ) * DAY_IN_SECONDS );

		// One literal statement; every filter is a bound flag (wp.org Round 12).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reporting read; tables via DbTables.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT
				   cp.id, cp.client_id, cp.package_id, cp.status, cp.purchased_at, cp.activated_at,
				   cp.next_billing_date, cp.grace_until, cp.cancelled_at, cp.cancellation_reason,
				   cp.purchase_price, cp.pending_rate, cp.currency, cp.billing_interval, cp.billing_interval_count,
				   cp.renewal_discount, cp.renewal_discount_percent, cp.renewal_discount_until,
				   cp.plan_key, cp.plan_installments, cp.plan_paid_count, cp.plan_status,
				   p.post_title AS package_name,
				   c.user_id AS wp_user_id,
				   c.household_parent_id AS household_parent_id,
				   hp.user_id AS payer_user_id,
				   COALESCE(
				     NULLIF( u.display_name, '' ),
				     NULLIF( c.name, '' ),
				     NULLIF( hpu.display_name, '' ),
				     NULLIF( hp.name, '' )
				   ) AS member_name,
				   COALESCE(
				     NULLIF( u.user_email, '' ),
				     NULLIF( c.email, '' ),
				     NULLIF( hpu.user_email, '' ),
				     NULLIF( hp.email, '' )
				   ) AS member_email,
				   CASE
				     WHEN cp.payer_client_id IS NULL THEN
				       CASE WHEN c.household_parent_id IS NULL THEN NULL
				            ELSE COALESCE( NULLIF( hpu.display_name, '' ), NULLIF( hp.name, '' ) ) END
				     WHEN cp.payer_client_id = cp.client_id THEN NULL
				     ELSE COALESCE( NULLIF( pyu.display_name, '' ), NULLIF( py.name, '' ) ) END AS payer_name
				 FROM %i cp
				 LEFT JOIN %i c ON c.id = cp.client_id
				 LEFT JOIN {$wpdb->users} u ON u.ID = c.user_id
				 LEFT JOIN %i hp ON hp.id = c.household_parent_id
				 LEFT JOIN {$wpdb->users} hpu ON hpu.ID = hp.user_id
				 LEFT JOIN %i py ON py.id = cp.payer_client_id
				 LEFT JOIN {$wpdb->users} pyu ON pyu.ID = py.user_id
				 LEFT JOIN {$wpdb->posts} p ON p.ID = cp.package_id
				 WHERE ( %d = 1 OR COALESCE( c.is_demo, 0 ) = 0 )
				 AND (
				   ( %d = 0 AND EXISTS (
				       SELECT 1 FROM {$wpdb->postmeta} pm
				       WHERE pm.post_id = cp.package_id
				         AND pm.meta_key = 'gg_package_type'
				         AND pm.meta_value = 'membership'
				   ) )
				   OR ( %d = 1 AND cp.plan_status IN ( 'active', 'past_due' ) )
				 )
				 AND ( %s <> 'live' OR cp.status IN ( 'active', 'exhausted', 'pending', 'past_due' ) )
				 AND ( %s <> 'active' OR cp.status IN ( 'active', 'exhausted' ) )
				 AND ( %s <> 'pending' OR cp.status = 'pending' )
				 AND ( %s <> 'past_due' OR cp.status = 'past_due' )
				 AND ( %s <> 'grace' OR ( cp.status = 'past_due' AND cp.grace_until > %s ) )
				 AND ( %s <> 'cancelled' OR cp.cancelled_at BETWEEN %s AND %s )
				 AND ( %s <> 'renewing' OR (
				       cp.status IN ( 'active', 'exhausted', 'past_due' )
				       AND cp.cancelled_at IS NULL
				       AND cp.next_billing_date BETWEEN %s AND %s
				 ) )
				 AND ( %d = 0 OR cp.package_id = %d )
				 AND ( %d = 0 OR COALESCE( TRIM( cp.cancellation_reason ), '' ) = %s )
				 ORDER BY member_name ASC, cp.id ASC
				 LIMIT %d",
				DbTables::client_packages(),
				DbTables::clients(),
				DbTables::clients(),
				DbTables::clients(),
				DemoFilter::flag(),
				$plans,
				$plans,
				$status,
				$status,
				$status,
				$status,
				$status,
				$now,
				$status,
				$start,
				$end,
				$status,
				$now,
				$horizon,
				$package_id,
				$package_id,
				$has_reason,
				$reason,
				self::LIST_CAP
			)
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * What a membership row bills at its next invoice: a scheduled
	 * sliding-scale change (pending_rate) when one is waiting, otherwise the
	 * current rate — less any renewal discount still running on that date.
	 */
	public static function next_amount( object $row ): float {
		$pending = $row->pending_rate ?? null;
		$base    = ( null !== $pending && '' !== (string) $pending ) ? (float) $pending : (float) ( $row->purchase_price ?? 0 );
		$at      = ! empty( $row->next_billing_date ) ? (string) $row->next_billing_date : gmdate( 'Y-m-d H:i:s' );

		return self::discounted( $base, $row, $at );
	}

	/**
	 * What a membership row is charged per period at a moment: its rate
	 * less any renewal discount running then (MRR uses "now").
	 */
	public static function current_rate( object $row, string $at ): float {
		return self::discounted( (float) ( $row->purchase_price ?? 0 ), $row, $at );
	}

	/**
	 * Pure: an amount less the row's renewal discount, if it is still
	 * running at $at (renewal_discount_until NULL = no end). Amount off
	 * first, then percent off; never below zero. See RenewalDiscount.
	 */
	public static function discounted( float $amount, object $row, string $at ): float {
		$until = $row->renewal_discount_until ?? null;
		if ( ! empty( $until ) && (string) $until <= $at ) {
			return round( $amount, 2 );
		}

		$off = (float) ( $row->renewal_discount ?? 0 );
		$pct = min( 100.0, max( 0.0, (float) ( $row->renewal_discount_percent ?? 0 ) ) );

		return round( max( 0.0, ( $amount - $off ) * ( 1.0 - $pct / 100.0 ) ), 2 );
	}

	/**
	 * Normalises a per-period amount to a monthly one (MRR).
	 *
	 * `purchase_price` on a membership row is what the member pays per
	 * CURRENT billing period — set from the Stripe Price at signup (sliding
	 * scale and cadence already applied), re-based on a cadence change and
	 * replaced by pending_rate when a scheduled rate change takes effect.
	 * It is the rate BEFORE any coupon: callers pass current_rate() /
	 * next_amount(), which take the row's renewal discount off (1.237.0).
	 * `billing_interval` + `billing_interval_count` are the Stripe interval
	 * that price recurs on. A missing interval is a month (the column
	 * default everywhere a membership is written).
	 */
	public static function monthly_amount( float $amount, ?string $interval, int $count ): float {
		$per_year = self::PERIODS_PER_YEAR[ (string) $interval ] ?? self::PERIODS_PER_YEAR['month'];
		$count    = max( 1, $count );

		return round( $amount * $per_year / $count / 12.0, 2 );
	}

	/**
	 * The words a studio reads for a row's state. A payment plan reads as
	 * its plan state; a membership as its status.
	 */
	public static function status_label( object $row ): string {
		$plan = (string) ( $row->plan_status ?? 'none' );
		if ( '' !== $plan && 'none' !== $plan ) {
			return 'past_due' === $plan
				? __( 'Installment past due', 'gather-grove-booking' )
				: __( 'Paying in installments', 'gather-grove-booking' );
		}

		switch ( (string) ( $row->status ?? '' ) ) {
			case 'active':
				return __( 'Active', 'gather-grove-booking' );
			case 'exhausted':
				return __( 'Active (sessions used)', 'gather-grove-booking' );
			case 'pending':
				return __( 'Waiting on first payment', 'gather-grove-booking' );
			case 'past_due':
				return __( 'Past due', 'gather-grove-booking' );
			case 'cancelled':
				return __( 'Cancelled', 'gather-grove-booking' );
			case 'expired':
				return __( 'Ended', 'gather-grove-booking' );
			case 'refunded':
				return __( 'Refunded', 'gather-grove-booking' );
			default:
				return ucfirst( str_replace( '_', ' ', (string) ( $row->status ?? '' ) ) );
		}
	}

	// ---------------------------------------------------------------------
	// CSV
	// ---------------------------------------------------------------------

	public static function csv_filename( string $status ): string {
		return 'gather-grove-members-' . sanitize_key( $status ) . '-' . gmdate( 'Y-m-d' ) . '.csv';
	}

	/**
	 * @return array<int, string>
	 */
	public static function csv_header(): array {
		return array(
			__( 'Member', 'gather-grove-booking' ),
			__( 'Email', 'gather-grove-booking' ),
			__( 'Paid by', 'gather-grove-booking' ),
			__( 'Membership', 'gather-grove-booking' ),
			__( 'Status', 'gather-grove-booking' ),
			__( 'Started', 'gather-grove-booking' ),
			__( 'Next bill', 'gather-grove-booking' ),
			__( 'Amount', 'gather-grove-booking' ),
			__( 'Billed every', 'gather-grove-booking' ),
			__( 'Monthly amount', 'gather-grove-booking' ),
			__( 'Grace until', 'gather-grove-booking' ),
			__( 'Cancelled', 'gather-grove-booking' ),
			__( 'Cancellation reason', 'gather-grove-booking' ),
			__( 'Installments paid', 'gather-grove-booking' ),
		);
	}

	/**
	 * One CSV line per row from members(). Dates are in the site timezone,
	 * amounts are plain numbers (Csv::stream neutralises every cell).
	 *
	 * @param array<int, object> $rows
	 * @return \Generator<int, array<int, string>>
	 */
	public static function csv_rows( array $rows ): \Generator {
		$date = static function ( $utc ): string {
			return ! empty( $utc ) ? (string) wp_date( 'Y-m-d', (int) strtotime( (string) $utc . ' UTC' ) ) : '';
		};

		foreach ( $rows as $row ) {
			$count    = max( 1, (int) ( $row->billing_interval_count ?? 1 ) );
			$interval = (string) ( $row->billing_interval ?? '' );
			$amount   = self::next_amount( $row );
			$is_plan  = 'none' !== (string) ( $row->plan_status ?? 'none' ) && '' !== (string) ( $row->plan_status ?? '' );

			yield array(
				(string) ( $row->member_name ?? '' ),
				(string) ( $row->member_email ?? '' ),
				(string) ( $row->payer_name ?? '' ),
				(string) ( $row->package_name ?? '' ),
				self::status_label( $row ),
				$date( ! empty( $row->activated_at ) ? $row->activated_at : ( $row->purchased_at ?? '' ) ),
				$date( $row->next_billing_date ?? '' ),
				number_format( $amount, 2, '.', '' ),
				'' !== $interval ? ( $count > 1 ? $count . ' ' . $interval : $interval ) : '',
				$is_plan ? '' : number_format( self::monthly_amount( $amount, $interval, $count ), 2, '.', '' ),
				$date( $row->grace_until ?? '' ),
				$date( $row->cancelled_at ?? '' ),
				(string) ( $row->cancellation_reason ?? '' ),
				$is_plan ? sprintf( '%d/%d', (int) ( $row->plan_paid_count ?? 0 ), (int) ( $row->plan_installments ?? 0 ) ) : '',
			);
		}
	}

	// ---------------------------------------------------------------------
	// Analytics (whole-method strip for the WordPress.org build)
	// ---------------------------------------------------------------------

	/**
	 * Pure: folds live membership rows into per-membership members + MRR,
	 * most members first.
	 *
	 * @param array<int, object> $rows Rows with package_id, package_name, status, purchase_price, billing_interval, billing_interval_count.
	 * @return array{rows: array<int, array{package_id: int, name: string, members: int, mrr: float}>, mrr: float}
	 */
	public static function summarize_by_membership( array $rows, ?string $now = null ): array {
		$now   = $now ?? gmdate( 'Y-m-d H:i:s' );
		$out   = array();
		$total = 0.0;

		foreach ( $rows as $row ) {
			$id = (int) $row->package_id;
			if ( ! isset( $out[ $id ] ) ) {
				$out[ $id ] = array(
					'package_id' => $id,
					'name'       => (string) ( $row->package_name ?? '' ),
					'members'    => 0,
					'mrr'        => 0.0,
				);
			}
			++$out[ $id ]['members'];

			if ( 'pending' === (string) $row->status ) {
				continue;
			}
			$monthly            = self::monthly_amount( self::current_rate( $row, $now ), $row->billing_interval ?? null, (int) ( $row->billing_interval_count ?? 1 ) );
			$out[ $id ]['mrr'] += $monthly;
			$total             += $monthly;
		}

		$out = array_values( $out );
		usort(
			$out,
			static function ( array $a, array $b ): int {
				return array( $b['members'], $a['name'] ) <=> array( $a['members'], $b['name'] );
			}
		);

		foreach ( $out as &$entry ) {
			$entry['mrr'] = round( $entry['mrr'], 2 );
		}
		unset( $entry );

		return array(
			'rows' => $out,
			'mrr'  => round( $total, 2 ),
		);
	}
}
