<?php
/**
 * The numbers behind Booking's free report sections: bookings, clients, fill
 * and revenue for a range, the four series the hub charts, and the
 * transaction log.
 *
 * The four counters are the Reports page's own (1.240.1, moved verbatim),
 * so the hub draws the same numbers the page did (ADR 0018 phase 2, spec §6;
 * `ReportsParityTest` pins them). Money is read from the ledger and
 * membership state from MembershipsReport (rule 32).
 *
 * Every bound is a UTC `Y-m-d H:i:s` string; {@see Queries::bounds()} turns
 * the hub's Query into them.
 *
 * Location (1.243.0, spec §4.6): an instance built with a location id scopes
 * every session-, booking- and booking-revenue query to that location's
 * sessions (`gg_sessions.location_id`). Each query carries the scope as a
 * bound flag inside its one literal — `( %d = 0 OR … )` — so with no
 * location (0) the statement, and the number, is exactly the unscoped one.
 *
 * @package GatherGrove\Booking\Reports
 * @since   1.242.0
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Reports;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\Reports\DemoFilter;
use GatherGrove\Booking\Services\TransactionService;
use GatherGrove\Core\Reports\Query;

class Queries {

	/** Booking states that count as a booking (catalog §1). */
	public const BOOKED_STATUSES = [ 'confirmed', 'attended', 'no_show', 'late_cancel' ];

	/**
	 * The location (a `ggrove_location` post id) the numbers are scoped to;
	 * 0 for every location.
	 *
	 * @var int
	 */
	protected int $location;

	/**
	 * @param int|null $location A location id, or null / 0 for every location
	 *                           (a section's `Query::$location`).
	 */
	public function __construct( ?int $location = null ) {
		$this->location = max( 0, (int) $location );
	}

	/**
	 * The location these queries are scoped to, or 0 for every location.
	 */
	public function location(): int {
		return $this->location;
	}

	/**
	 * A Query's range and comparison as the UTC strings every query here takes.
	 *
	 * @return array{start: string, end: string, prior_start: string, prior_end: string}
	 */
	public static function bounds( Query $q ): array {
		return [
			'start'       => $q->from->format( 'Y-m-d H:i:s' ),
			'end'         => $q->to->format( 'Y-m-d H:i:s' ),
			'prior_start' => $q->prior_from->format( 'Y-m-d H:i:s' ),
			'prior_end'   => $q->prior_to->format( 'Y-m-d H:i:s' ),
		];
	}

	/**
	 * Revenue for a window: the ledger's revenue types (rule 32).
	 *
	 * At a location, only revenue tied to a booking there counts: package,
	 * membership and other studio-wide money has no location, so it is left
	 * out rather than guessed at.
	 */
	public function revenue( string $start, string $end ): float {
		if ( 0 === $this->location ) {
			return TransactionService::get_revenue( $start, $end );
		}

		global $wpdb;

		return (float) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE( SUM( amount ), 0 )
				 FROM %i
				 WHERE ( ( FIND_IN_SET( type, %s ) AND amount > 0 ) OR FIND_IN_SET( type, %s ) )
				 AND status = 'completed'
				 AND created_at BETWEEN %s AND %s AND ( %d = 1 OR is_demo = 0 )
				 AND booking_id IN ( SELECT lb.id FROM %i lb INNER JOIN %i ls ON ls.id = lb.session_id WHERE ls.location_id = %d )",
				DbTables::transactions(),
				implode( ',', TransactionService::REVENUE_TYPES ),
				implode( ',', TransactionService::DISPUTE_TYPES ),
				$start,
				$end,
				DemoFilter::flag(),
				DbTables::bookings(),
				DbTables::sessions(),
				$this->location
			)
		);
	}

	public function count_confirmed_bookings( string $start, string $end ): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				 WHERE status IN ( 'confirmed', 'attended', 'no_show', 'late_cancel' )
				 AND created_at BETWEEN %s AND %s AND ( %d = 1 OR is_demo = 0 )
				 AND ( %d = 0 OR session_id IN ( SELECT id FROM %i WHERE location_id = %d ) )",
				DbTables::bookings(),
				$start,
				$end,
				DemoFilter::flag(),
				$this->location,
				DbTables::sessions(),
				$this->location
			)
		);
	}

	/**
	 * Counts clients whose first-ever booking falls inside the window.
	 * Considers all non-cancelled booking statuses to define "first booking".
	 * At a location: clients whose first booking AT THAT LOCATION falls in
	 * the window — new to the location, wherever else they have booked.
	 */
	public function count_new_clients( string $start, string $end ): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM (
					SELECT client_id, MIN( created_at ) AS first_booking
					FROM %i
					WHERE status IN ( 'confirmed', 'attended', 'no_show', 'late_cancel' )
					AND client_id IS NOT NULL AND ( %d = 1 OR is_demo = 0 )
					AND ( %d = 0 OR session_id IN ( SELECT id FROM %i WHERE location_id = %d ) )
					GROUP BY client_id
					HAVING first_booking BETWEEN %s AND %s
				) AS firsts",
				DbTables::bookings(),
				DemoFilter::flag(),
				$this->location,
				DbTables::sessions(),
				$this->location,
				$start,
				$end
			)
		);
	}

	/**
	 * Distinct clients with at least one confirmed booking in the window.
	 * Includes terminal lifecycle states (attended / no_show / late_cancel)
	 * because the catalog defines "active clients" as anyone who booked
	 * at least once — whether they ultimately showed up or not.
	 */
	public function count_active_clients( string $start, string $end ): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT( DISTINCT client_id ) FROM %i
				 WHERE status IN ( 'confirmed', 'attended', 'no_show', 'late_cancel' )
				 AND client_id IS NOT NULL
				 AND created_at BETWEEN %s AND %s AND ( %d = 1 OR is_demo = 0 )
				 AND ( %d = 0 OR session_id IN ( SELECT id FROM %i WHERE location_id = %d ) )",
				DbTables::bookings(),
				$start,
				$end,
				DemoFilter::flag(),
				$this->location,
				DbTables::sessions(),
				$this->location
			)
		);
	}

	/**
	 * Average fill rate (0-100) across sessions starting in the window.
	 * Uses SUM(seats_taken) / SUM(capacity) for a weighted average.
	 */
	public function avg_fill_rate( string $start, string $end ): float {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
				  COALESCE( SUM( seats_taken ), 0 ) AS taken,
				  COALESCE( SUM( capacity ), 0 )    AS cap
				 FROM %i
				 WHERE status IN ( 'scheduled', 'completed' )
				 AND start_datetime BETWEEN %s AND %s AND ( %d = 1 OR is_demo = 0 )
				 AND ( %d = 0 OR location_id = %d )",
				DbTables::sessions(),
				$start,
				$end,
				DemoFilter::flag(),
				$this->location,
				$this->location
			)
		);

		if ( ! $row || (int) $row->cap === 0 ) {
			return 0.0;
		}

		return ( (float) $row->taken / (float) $row->cap ) * 100.0;
	}

	/**
	 * Whether any class with a capacity ran in the window — the difference
	 * between a 0% fill rate and no fill rate at all.
	 */
	public function has_capacity( string $start, string $end ): bool {
		global $wpdb;

		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM %i
				 WHERE status IN ( 'scheduled', 'completed' ) AND capacity > 0
				   AND start_datetime BETWEEN %s AND %s AND ( %d = 1 OR is_demo = 0 )
				   AND ( %d = 0 OR location_id = %d )
				 LIMIT 1",
				DbTables::sessions(),
				$start,
				$end,
				DemoFilter::flag(),
				$this->location,
				$this->location
			)
		);
	}

	// ---------------------------------------------------------------------
	// Series (the hub's charts)
	// ---------------------------------------------------------------------

	/**
	 * One metric bucketed over a Query's range — or its comparison window —
	 * aligned to `$q->buckets( $prior )`: days up to a month, weeks up to
	 * half a year, months beyond (core picks; spec §4.3).
	 *
	 * Buckets are studio days. The database groups by UTC hour, and each
	 * hour is placed in the studio day it falls on, so a class at 9pm in
	 * Denver counts on its own day, not the next UTC one (the 1.240.1 charts
	 * bucketed on UTC dates).
	 *
	 * @param string $metric revenue | bookings | new_clients | fill_rate.
	 * @return list<float|null> One value per bucket; fill rate is null for a bucket with no capacity.
	 */
	public function series( Query $q, string $metric, bool $prior = false ): array {
		$buckets = $q->buckets( $prior );
		$index   = array_flip( $buckets );
		$start   = ( $prior ? $q->prior_from : $q->from )->format( 'Y-m-d H:i:s' );
		$end     = ( $prior ? $q->prior_to : $q->to )->format( 'Y-m-d H:i:s' );
		$tz      = $q->timezone();
		$size    = $q->bucket();

		$sums = array_fill( 0, count( $buckets ), 0.0 );
		$caps = array_fill( 0, count( $buckets ), 0.0 );

		foreach ( $this->hourly( $metric, $start, $end ) as $row ) {
			$local = ( new \DateTimeImmutable( (string) $row['hour'], new \DateTimeZone( 'UTC' ) ) )->setTimezone( $tz );
			$key   = self::bucket_key( $local, $size );
			if ( ! isset( $index[ $key ] ) ) {
				continue;
			}
			$i           = $index[ $key ];
			$sums[ $i ] += (float) $row['value'];
			$caps[ $i ] += (float) ( $row['cap'] ?? 0 );
		}

		$out = [];
		foreach ( $sums as $i => $sum ) {
			if ( 'fill_rate' === $metric ) {
				$out[] = $caps[ $i ] > 0 ? round( ( $sum / $caps[ $i ] ) * 100.0, 1 ) : null;
				continue;
			}
			$out[] = 'revenue' === $metric ? round( $sum, 2 ) : (float) $sum;
		}

		return $out;
	}

	/**
	 * The first day of the bucket a studio-time moment falls in.
	 */
	public static function bucket_key( \DateTimeImmutable $local, string $size ): string {
		if ( 'month' === $size ) {
			return $local->format( 'Y-m-01' );
		}
		if ( 'week' === $size ) {
			return $local->modify( '-' . ( (int) $local->format( 'N' ) - 1 ) . ' days' )->format( 'Y-m-d' );
		}

		return $local->format( 'Y-m-d' );
	}

	/**
	 * A metric summed per UTC hour: `hour` (Y-m-d H:00:00), `value`, and
	 * for fill rate `cap` (value = seats taken).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function hourly( string $metric, string $start, string $end ): array {
		global $wpdb;

		switch ( $metric ) {
			case 'bookings':
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT DATE_FORMAT( created_at, '%%Y-%%m-%%d %%H:00:00' ) AS hour, COUNT(*) AS value
						 FROM %i
						 WHERE status IN ( 'confirmed', 'attended', 'no_show', 'late_cancel' )
						   AND created_at BETWEEN %s AND %s AND ( %d = 1 OR is_demo = 0 )
						   AND ( %d = 0 OR session_id IN ( SELECT id FROM %i WHERE location_id = %d ) )
						 GROUP BY hour",
						DbTables::bookings(),
						$start,
						$end,
						DemoFilter::flag(),
						$this->location,
						DbTables::sessions(),
						$this->location
					),
					ARRAY_A
				);
				break;

			case 'new_clients':
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT DATE_FORMAT( firsts.first_booking, '%%Y-%%m-%%d %%H:00:00' ) AS hour, COUNT(*) AS value
						 FROM (
						   SELECT client_id, MIN( created_at ) AS first_booking
						   FROM %i
						   WHERE status IN ( 'confirmed', 'attended', 'no_show', 'late_cancel' )
						     AND client_id IS NOT NULL AND ( %d = 1 OR is_demo = 0 )
						     AND ( %d = 0 OR session_id IN ( SELECT id FROM %i WHERE location_id = %d ) )
						   GROUP BY client_id
						   HAVING first_booking BETWEEN %s AND %s
						 ) AS firsts
						 GROUP BY hour",
						DbTables::bookings(),
						DemoFilter::flag(),
						$this->location,
						DbTables::sessions(),
						$this->location,
						$start,
						$end
					),
					ARRAY_A
				);
				break;

			case 'fill_rate':
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT DATE_FORMAT( start_datetime, '%%Y-%%m-%%d %%H:00:00' ) AS hour,
						   COALESCE( SUM( seats_taken ), 0 ) AS value,
						   COALESCE( SUM( capacity ), 0 ) AS cap
						 FROM %i
						 WHERE status IN ( 'scheduled', 'completed' )
						   AND start_datetime BETWEEN %s AND %s AND ( %d = 1 OR is_demo = 0 )
						   AND ( %d = 0 OR location_id = %d )
						 GROUP BY hour",
						DbTables::sessions(),
						$start,
						$end,
						DemoFilter::flag(),
						$this->location,
						$this->location
					),
					ARRAY_A
				);
				break;

			case 'revenue':
			default:
				// Revenue types ride on one comma list through FIND_IN_SET so
				// the statement stays one literal (wp.org Round 12). At a
				// location, only revenue tied to a booking there ({@see revenue()}).
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT DATE_FORMAT( created_at, '%%Y-%%m-%%d %%H:00:00' ) AS hour, COALESCE( SUM( amount ), 0 ) AS value
						 FROM %i
						 WHERE ( ( FIND_IN_SET( type, %s ) AND amount > 0 ) OR FIND_IN_SET( type, %s ) ) AND status = 'completed'
						   AND created_at BETWEEN %s AND %s AND ( %d = 1 OR is_demo = 0 )
						   AND ( %d = 0 OR booking_id IN ( SELECT lb.id FROM %i lb INNER JOIN %i ls ON ls.id = lb.session_id WHERE ls.location_id = %d ) )
						 GROUP BY hour",
						DbTables::transactions(),
						implode( ',', TransactionService::REVENUE_TYPES ),
						implode( ',', TransactionService::DISPUTE_TYPES ),
						$start,
						$end,
						DemoFilter::flag(),
						$this->location,
						DbTables::bookings(),
						DbTables::sessions(),
						$this->location
					),
					ARRAY_A
				);
				break;
		}

		return is_array( $rows ) ? $rows : [];
	}

	// ---------------------------------------------------------------------
	// The transaction log
	// ---------------------------------------------------------------------

	/**
	 * One page of the ledger in a window — the same rows and columns the
	 * transactions CSV exported (1.240.1), so the hub's export of this list
	 * IS that CSV. Free in every build (1.237.0, Rob's call).
	 *
	 * @param string $type  A transaction type, or '' for every type.
	 * @param string $sort  'date' or 'amount'.
	 * @param string $order 'asc' or 'desc'.
	 * @return array{rows: array<int, array<string, mixed>>, total: int}
	 */
	public function transactions( string $start, string $end, string $type, int $page, int $per_page, string $sort = 'date', string $order = 'desc' ): array {
		global $wpdb;

		$per_page = max( 1, $per_page );
		$offset   = ( max( 1, $page ) - 1 ) * $per_page;
		// Sorting is a bound flag inside one literal ORDER BY (wp.org Round 12).
		$by_amount = 'amount' === $sort ? 1 : 0;
		$ascending = 'asc' === $order ? 1 : 0;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT
				  t.id, t.created_at, t.type, t.amount, t.status, t.stripe_id, t.booking_id,
				  c.id AS client_id,
				  c.user_id AS wp_user_id,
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
				  p.post_title AS package
				 FROM %i t
				 LEFT JOIN %i c ON c.id = t.client_id
				 LEFT JOIN {$wpdb->users} u ON u.ID = c.user_id
				 LEFT JOIN %i hp ON hp.id = c.household_parent_id
				 LEFT JOIN {$wpdb->users} hpu ON hpu.ID = hp.user_id
				 LEFT JOIN {$wpdb->posts} p ON t.package_id = p.ID
				 WHERE t.created_at BETWEEN %s AND %s AND ( %d = 1 OR t.is_demo = 0 )
				   AND ( %s = '' OR t.type = %s )
				 ORDER BY
				   CASE WHEN %d = 1 AND %d = 1 THEN t.amount END ASC,
				   CASE WHEN %d = 1 AND %d = 0 THEN t.amount END DESC,
				   CASE WHEN %d = 0 AND %d = 1 THEN t.created_at END ASC,
				   CASE WHEN %d = 0 AND %d = 0 THEN t.created_at END DESC,
				   t.id DESC
				 LIMIT %d OFFSET %d",
				DbTables::transactions(),
				DbTables::clients(),
				DbTables::clients(),
				$start,
				$end,
				DemoFilter::flag(),
				$type,
				$type,
				$by_amount,
				$ascending,
				$by_amount,
				$ascending,
				$by_amount,
				$ascending,
				$by_amount,
				$ascending,
				$per_page,
				$offset
			),
			ARRAY_A
		);

		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				 WHERE created_at BETWEEN %s AND %s AND ( %d = 1 OR is_demo = 0 )
				   AND ( %s = '' OR type = %s )",
				DbTables::transactions(),
				$start,
				$end,
				DemoFilter::flag(),
				$type,
				$type
			)
		);

		return [
			'rows'  => is_array( $rows ) ? $rows : [],
			'total' => $total,
		];
	}

	/**
	 * Whether the studio has ever recorded a booking or a payment — the
	 * day-zero test the page used for its welcome card.
	 */
	public function has_any_activity(): bool {
		global $wpdb;

		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i LIMIT 1', DbTables::bookings() ) )
			|| (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i LIMIT 1', DbTables::transactions() ) );
	}
}
