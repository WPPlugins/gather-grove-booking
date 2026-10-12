<?php
/**
 * Booking's sections on the suite's Reports hub (ADR 0018 phase 2,
 * reports-hub spec §6). Core draws the page; Booking owns every number.
 *
 * `all()` is Booking's `report_sections` callable (admin-shell contract
 * §4.4). Core calls it lazily — only on the hub page, its REST routes and a
 * CSV export — and validates each definition against contract 1.
 *
 * The sections defined here are in every build: the headline row and the
 * revenue trend (Overview), the transaction log (Money), new clients
 * (Clients & members) and the bookings and fill-rate trends (Classes &
 * appointments). Each wraps the query the 1.240.1 Reports page ran
 * ({@see Queries}), so the numbers are the page's.
 *
 * Location (1.243.0, spec §4.6): every section here except the transaction
 * log declares `location`, so with a location selected its bookings,
 * clients and fill count that location's sessions only, and its revenue is
 * the revenue tied to bookings there. The transaction log, like the money
 * and membership sections, stays studio-wide under core's "All locations".
 *
 * @package GatherGrove\Booking\Reports
 * @since   1.242.0
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Reports;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Services\PayAtDoor;
use GatherGrove\Booking\Services\Reports\DemoFilter;
use GatherGrove\Booking\Services\Reports\MembershipsReport;
use GatherGrove\Booking\Services\TransactionService;
use GatherGrove\Booking\Utilities\CurrencyHelper;
use GatherGrove\Core\Reports\Query;

final class Sections {

	/** Booking's module id; every section id starts with it. */
	public const MODULE = 'booking';

	/**
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function all(): array {
		$sections = self::free();

		

		return $sections;
	}

	/**
	 * Wrap a data callback so it runs with its Query's include-demo answer
	 * ({@see DemoFilter::scoped()}).
	 *
	 * @param callable(Query): array<string, mixed> $data The section's numbers.
	 */
	public static function data( callable $data ): \Closure {
		return static fn ( Query $q ): array => DemoFilter::scoped( $q->include_demo, static fn (): array => $data( $q ) );
	}

	/**
	 * The sections in every build.
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function free(): array {
		return [
			[
				'contract' => 1,
				'id'       => 'booking.headline',
				'group'    => 'overview',
				'kind'     => 'metrics',
				'order'    => 10,
				'title'    => __( 'Headline numbers', 'gather-grove-booking' ),
				'help'     => __( 'For the selected range, compared with the period it names. Click a number to see what is behind it.', 'gather-grove-booking' ),
				'data'     => self::data( [ self::class, 'headline' ] ),
				'location' => true,
				'drill'    => [
					'revenue'        => [ 'section' => 'booking.transactions' ],
					'active_members' => [
						'section' => 'booking.members',
						'filter'  => [ 'status' => 'live' ],
					],
				],
				'export'   => true,
			],
			[
				'contract' => 1,
				'id'       => 'booking.revenue-trend',
				'group'    => 'overview',
				'kind'     => 'series',
				'order'    => 20,
				'title'    => __( 'Revenue trend', 'gather-grove-booking' ),
				'help'     => __( 'Revenue from completed transactions over the selected range, with the period it is compared with as a dashed line.', 'gather-grove-booking' ),
				'data'     => self::data( [ self::class, 'revenue_trend' ] ),
				'location' => true,
				'export'   => true,
			],
			[
				'contract' => 1,
				'id'       => 'booking.transactions',
				'group'    => 'money',
				'kind'     => 'list',
				'order'    => 90,
				'title'    => __( 'Transactions', 'gather-grove-booking' ),
				'help'     => __( 'Every ledger row in the selected range: payments, renewals, refunds, late fees, free and comp bookings. Export CSV downloads the same rows.', 'gather-grove-booking' ),
				'data'     => self::data( [ self::class, 'transactions' ] ),
				'filters'  => [
					[
						'key'     => 'type',
						'label'   => __( 'Type', 'gather-grove-booking' ),
						'type'    => 'select',
						'options' => [ TransactionService::class, 'type_labels' ],
					],
				],
				'sortable' => [ 'date', 'amount' ],
				// The 1.240.1 log's Refund button, on the same rows.
				'row_actions' => [ self::class, 'transaction_actions' ],
			],
			[
				'contract' => 1,
				'id'       => 'booking.new-clients',
				'group'    => 'people',
				'kind'     => 'metrics',
				'order'    => 15,
				'title'    => __( 'New clients', 'gather-grove-booking' ),
				'data'     => self::data( [ self::class, 'new_clients' ] ),
				'location' => true,
			],
			[
				'contract' => 1,
				'id'       => 'booking.new-clients-trend',
				'group'    => 'people',
				'kind'     => 'series',
				'order'    => 20,
				'title'    => __( 'New clients over time', 'gather-grove-booking' ),
				'help'     => __( 'First-ever bookings over the selected range, charted against the period it is compared with.', 'gather-grove-booking' ),
				'data'     => self::data( static fn ( Query $q ): array => self::series( $q, 'new_clients', __( 'New clients', 'gather-grove-booking' ), 'count', 'bar' ) ),
				'location' => true,
			],
			[
				'contract' => 1,
				'id'       => 'booking.bookings-trend',
				'group'    => 'classes',
				'kind'     => 'series',
				'order'    => 10,
				'title'    => __( 'Bookings over time', 'gather-grove-booking' ),
				'help'     => __( 'Confirmed bookings over the selected range, by the day they were made.', 'gather-grove-booking' ),
				'data'     => self::data( static fn ( Query $q ): array => self::series( $q, 'bookings', __( 'Bookings', 'gather-grove-booking' ), 'count', 'bar' ) ),
				'location' => true,
			],
			[
				'contract' => 1,
				'id'       => 'booking.fill-trend',
				'group'    => 'classes',
				'kind'     => 'series',
				'order'    => 15,
				'title'    => __( 'Class fill rate over time', 'gather-grove-booking' ),
				'help'     => __( 'Percentage of available class spots that got filled, by the day the class ran.', 'gather-grove-booking' ),
				'data'     => self::data( static fn ( Query $q ): array => self::series( $q, 'fill_rate', __( 'Class fill rate', 'gather-grove-booking' ), 'percent', 'line' ) ),
				'location' => true,
			],
		];
	}

	// ---------------------------------------------------------------------
	// Data
	// ---------------------------------------------------------------------

	/**
	 * The headline row: the 1.240.1 KPI bar and Business Snapshot,
	 * de-duplicated into one row of five (spec §6). Money booked at the door
	 * and off-platform collections stay captions, never revenue (#254).
	 *
	 * @return array<string, mixed>
	 */
	public static function headline( Query $q ): array {
		$db = new Queries( $q->location );
		if ( ! $db->has_any_activity() ) {
			return [ 'day_zero' => __( 'Reports come alive once your studio starts taking bookings, selling packages, and processing payments.', 'gather-grove-booking' ) ];
		}

		$b = Queries::bounds( $q );

		$items = [
			[
				'key'    => 'revenue',
				'label'  => null === $q->location ? __( 'Revenue', 'gather-grove-booking' ) : __( 'Booking revenue', 'gather-grove-booking' ),
				'value'  => $db->revenue( $b['start'], $b['end'] ),
				'prior'  => $db->revenue( $b['prior_start'], $b['prior_end'] ),
				'format' => 'currency',
				'help'   => null === $q->location
					? __( 'Total revenue from completed transactions in the selected period. Includes bookings, packages, memberships, and retail.', 'gather-grove-booking' )
					: __( 'Revenue from completed payments tied to bookings at this location in the selected period. Packages, memberships and retail belong to the whole studio, so they are not counted here.', 'gather-grove-booking' ),
			],
			[
				'key'    => 'bookings',
				'label'  => __( 'Bookings', 'gather-grove-booking' ),
				'value'  => $db->count_confirmed_bookings( $b['start'], $b['end'] ),
				'prior'  => $db->count_confirmed_bookings( $b['prior_start'], $b['prior_end'] ),
				'format' => 'count',
				'help'   => __( 'Confirmed bookings in the selected period.', 'gather-grove-booking' ),
			],
			[
				'key'    => 'active_clients',
				'label'  => __( 'Active clients', 'gather-grove-booking' ),
				'value'  => $db->count_active_clients( $b['start'], $b['end'] ),
				'prior'  => $db->count_active_clients( $b['prior_start'], $b['prior_end'] ),
				'format' => 'count',
				'help'   => __( 'Clients with at least one confirmed booking in the selected period. Your loyal regulars.', 'gather-grove-booking' ),
			],
			[
				'key'    => 'active_members',
				'label'  => __( 'Active memberships', 'gather-grove-booking' ),
				'value'  => MembershipsReport::count_active_at( $b['end'] ),
				'prior'  => MembershipsReport::count_active_at( $b['prior_end'] ),
				'format' => 'count',
				'help'   => __( 'Memberships held at the end of the selected period: active, waiting on a first payment, or past due (a member whose payment is past due is still a member until the membership is cancelled). The delta shows net change from the prior period — positive means your membership base grew.', 'gather-grove-booking' ),
			],
			self::fill_item( $db, $b ),
		];

		$note = self::money_captions( $b['start'], $b['end'], $db->location() );
		if ( null !== $q->location ) {
			$note = trim( __( 'At this location: bookings, clients and fill count its classes only. Active memberships are studio-wide.', 'gather-grove-booking' ) . ' ' . $note );
		}

		return [
			'items' => $items,
			'note'  => $note,
		];
	}

	/**
	 * Class fill rate, or no value when no class with a capacity ran in
	 * the range (0% would read as "nobody came").
	 *
	 * @param array{start: string, end: string, prior_start: string, prior_end: string} $b Bounds.
	 * @return array<string, mixed>
	 */
	private static function fill_item( Queries $db, array $b ): array {
		return [
			'key'    => 'fill_rate',
			'label'  => __( 'Class fill rate', 'gather-grove-booking' ),
			'value'  => $db->has_capacity( $b['start'], $b['end'] ) ? round( $db->avg_fill_rate( $b['start'], $b['end'] ), 1 ) : null,
			'prior'  => $db->has_capacity( $b['prior_start'], $b['prior_end'] ) ? round( $db->avg_fill_rate( $b['prior_start'], $b['prior_end'] ), 1 ) : null,
			'format' => 'percent',
			'help'   => __( 'Percentage of available class spots that got filled in the selected period. Compared to the same metric in the prior equivalent period.', 'gather-grove-booking' ),
			'empty'  => __( 'No classes with a capacity in this range', 'gather-grove-booking' ),
		];
	}

	/**
	 * The KPI bar's two captions (#254 and alternative payment methods):
	 * money owed at the door, and off-platform money collected, by method;
	 * at a location, for bookings there only.
	 */
	private static function money_captions( string $start, string $end, int $location = 0 ): string {
		$currency = (string) SettingsManager::get( 'general.currency', 'USD' );
		$lines    = [];

		$owed = PayAtDoor::outstanding( $start, $end, $location );
		if ( (float) ( $owed['amount'] ?? 0 ) > 0 ) {
			$lines[] = PayAtDoor::owed_caption( CurrencyHelper::format( (float) $owed['amount'], $currency ), (int) $owed['count'] );
		}

		$collected = PayAtDoor::collected_by_method( $start, $end, $location );
		if ( [] !== $collected ) {
			$parts = [];
			foreach ( $collected as $method => $amount ) {
				$name    = in_array( (string) $method, [ 'venmo', 'zelle', 'other' ], true )
					? \GatherGrove\Booking\Services\AltPayments::label( (string) $method )
					: ( 'check' === $method ? __( 'Check', 'gather-grove-booking' ) : __( 'Cash', 'gather-grove-booking' ) );
				$parts[] = $name . ' ' . CurrencyHelper::format( (float) $amount, $currency );
			}
			$lines[] = sprintf(
				/* translators: %s: comma-separated list such as "Venmo $120.00, Cash $40.00" */
				__( 'Collected off-platform in this range: %s.', 'gather-grove-booking' ),
				implode( ', ', $parts )
			);
		}

		return implode( ' ', $lines );
	}

	/**
	 * The revenue trend (the 1.240.1 Revenue Trend Hero, now on the hub's
	 * range): revenue per bucket, with the comparison period.
	 *
	 * @return array<string, mixed>
	 */
	public static function revenue_trend( Query $q ): array {
		if ( null === $q->location ) {
			return self::series( $q, 'revenue', __( 'Revenue', 'gather-grove-booking' ), 'currency', 'line' );
		}

		return self::series( $q, 'revenue', __( 'Booking revenue', 'gather-grove-booking' ), 'currency', 'line' ) + [
			'note' => __( 'Payments tied to bookings at this location. Packages, memberships and retail are studio-wide and not counted here.', 'gather-grove-booking' ),
		];
	}

	/**
	 * A series section's data: one metric with its comparison line.
	 *
	 * @return array<string, mixed>
	 */
	public static function series( Query $q, string $metric, string $label, string $format, string $chart ): array {
		$db = new Queries( $q->location );

		return [
			'buckets' => $q->buckets(),
			'chart'   => $chart,
			'lines'   => [
				[
					'key'    => $metric,
					'label'  => $label,
					'format' => $format,
					'values' => $db->series( $q, $metric ),
					'prior'  => $db->series( $q, $metric, true ),
				],
			],
		];
	}

	/**
	 * New clients: first-ever bookings in the range (the KPI bar's card).
	 *
	 * @return array<string, mixed>
	 */
	public static function new_clients( Query $q ): array {
		$db = new Queries( $q->location );
		$b  = Queries::bounds( $q );

		return [
			'note'  => null === $q->location ? '' : __( 'At this location: clients whose first booking here was in this period, wherever else they have booked.', 'gather-grove-booking' ),
			'items' => [
				[
					'key'    => 'new_clients',
					'label'  => __( 'New clients', 'gather-grove-booking' ),
					'value'  => $db->count_new_clients( $b['start'], $b['end'] ),
					'prior'  => $db->count_new_clients( $b['prior_start'], $b['prior_end'] ),
					'format' => 'count',
					'help'   => __( 'Clients who made their first-ever booking in the selected period. The acquisition signal.', 'gather-grove-booking' ),
				],
			],
		];
	}

	/**
	 * The transaction log (catalog §14). Its columns are the transactions
	 * CSV's, so the hub's Export CSV of this list is that file.
	 *
	 * @return array<string, mixed>
	 */
	public static function transactions( Query $q ): array {
		$b      = Queries::bounds( $q );
		$labels = TransactionService::type_labels();
		$result = ( new Queries() )->transactions(
			$b['start'],
			$b['end'],
			(string) $q->filter( 'type', '' ),
			$q->page,
			$q->per_page,
			'' !== $q->sort ? $q->sort : 'date',
			$q->order
		);

		$format = (string) get_option( 'date_format', 'M j, Y' ) . ' · ' . (string) get_option( 'time_format', 'g:i a' );
		$rows   = [];
		foreach ( $result['rows'] as $row ) {
			$created = (string) ( $row['created_at'] ?? '' );
			$at      = '' !== $created ? (int) strtotime( $created . ' UTC' ) : 0;
			$type    = (string) $row['type'];
			$status  = (string) ( $row['status'] ?? '' );
			$entry   = [
				'client'    => (string) ( $row['client'] ?? '' ),
				// The site's date and time format, in studio time.
				'date'      => $at > 0 ? (string) wp_date( $format, $at ) : '',
				'payer'     => (string) ( $row['payer'] ?? '' ),
				'email'     => (string) ( $row['email'] ?? '' ),
				'package'   => (string) ( $row['package'] ?? '' ),
				'type'      => $labels[ $type ] ?? $type,
				'amount'    => number_format( (float) $row['amount'], 2, '.', '' ),
				'status'    => TransactionService::status_label( $status ),
				'stripe_id' => (string) ( $row['stripe_id'] ?? '' ),
				// The CSV keeps the 1.240.1 export's cells: studio-time
				// Y-m-d H:i:s, and the type and status slugs.
				'csv'       => [
					'date'   => $at > 0 ? (string) wp_date( 'Y-m-d H:i:s', $at ) : '',
					'type'   => $type,
					'status' => $status,
				],
				// What the Refund action needs; never shown or exported.
				'meta'      => [
					'booking_id' => (int) ( $row['booking_id'] ?? 0 ),
					'type'       => $type,
					'status'     => $status,
					'amount'     => (float) $row['amount'],
				],
			];
			// Client is the first column, so the row links to the person.
			if ( (int) ( $row['wp_user_id'] ?? 0 ) > 0 || (int) ( $row['client_id'] ?? 0 ) > 0 ) {
				$entry['person'] = [
					'user_id'   => (int) ( $row['wp_user_id'] ?? 0 ),
					'client_id' => (int) ( $row['client_id'] ?? 0 ),
				];
			}
			$rows[] = $entry;
		}

		return [
			'columns' => [
				[ 'key' => 'client', 'label' => __( 'Client', 'gather-grove-booking' ), 'format' => 'text' ],
				[ 'key' => 'date', 'label' => __( 'Date', 'gather-grove-booking' ), 'format' => 'text', 'sortable' => true ],
				[ 'key' => 'payer', 'label' => __( 'Paid By', 'gather-grove-booking' ), 'format' => 'text' ],
				[ 'key' => 'email', 'label' => __( 'Email', 'gather-grove-booking' ), 'format' => 'text' ],
				[ 'key' => 'package', 'label' => __( 'Package', 'gather-grove-booking' ), 'format' => 'text' ],
				[ 'key' => 'type', 'label' => __( 'Type', 'gather-grove-booking' ), 'format' => 'text' ],
				[ 'key' => 'amount', 'label' => __( 'Amount', 'gather-grove-booking' ), 'format' => 'currency', 'sortable' => true ],
				[ 'key' => 'status', 'label' => __( 'Status', 'gather-grove-booking' ), 'format' => 'text' ],
				[ 'key' => 'stripe_id', 'label' => __( 'Stripe ID', 'gather-grove-booking' ), 'format' => 'text' ],
			],
			'rows'         => $rows,
			'total'        => $result['total'],
			// The CSV keeps the 1.240.1 transactions export's column order.
			'export_order' => [ 'date', 'client', 'payer', 'email', 'package', 'type', 'amount', 'status', 'stripe_id' ],
		];
	}

	/**
	 * Whether a ledger row is a payment staff can refund: a completed,
	 * positive-amount revenue row tied to a booking. Narrower than the
	 * 1.240.1 log, which also offered Refund on discount and other non-payment
	 * lines tied to a booking (Rob, 2026-10-07).
	 *
	 * @param array<string, mixed> $meta The row's meta: booking_id, type, status, amount.
	 */
	public static function refundable( array $meta ): bool {
		return (int) ( $meta['booking_id'] ?? 0 ) > 0
			&& 'completed' === ( $meta['status'] ?? '' )
			&& (float) ( $meta['amount'] ?? 0 ) > 0
			&& in_array( (string) ( $meta['type'] ?? '' ), TransactionService::REVENUE_TYPES, true );
	}

	/**
	 * A Transactions row's actions: Refund on a payment staff can refund
	 * ({@see refundable()}), for a viewer who may refund (the AJAX handler checks gg_manage_bookings and
	 * the `gather_grove_process_refund` nonce). Core runs this at render,
	 * never from cache, so the nonce is always the viewer's.
	 *
	 * @param array<string, mixed> $row A normalised list row.
	 * @return list<array<string, mixed>>
	 */
	public static function transaction_actions( array $row ): array {
		$meta = (array) ( $row['meta'] ?? [] );
		if ( ! self::refundable( $meta ) ) {
			return [];
		}

		return [
			[
				'label'      => __( 'Refund', 'gather-grove-booking' ),
				'capability' => 'gg_manage_bookings',
				'class'      => 'gg-booking-refund-btn',
				'data'       => [
					'booking-id' => (int) $meta['booking_id'],
					'nonce'      => wp_create_nonce( 'gather_grove_process_refund' ),
				],
			],
		];
	}
}
