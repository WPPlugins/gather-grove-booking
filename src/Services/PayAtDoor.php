<?php
/**
 * Pay at the door — a priced booking taken with no online payment (#254).
 *
 * With no payment gateway connected, a booking on a priced class or
 * appointment used to be stamped `payment_status = 'free'`: nothing recorded
 * that money was owed, Reports showed nothing, and "take payment at the
 * door" had no ledger behind it. It now lands as:
 *
 *   payment_method = 'at_door', payment_status = 'unpaid',
 *   amount_paid = 0, total_amount = the price.
 *
 * `total_amount > amount_paid` is the same "balance due" shape a deposit
 * appointment already has, so the Bookings list shows "$X due" and the
 * existing Mark Settled path (BookingsPage::ajax_settle_balance) settles it:
 * the row flips to paid and an `offline_payment` transaction — already a
 * revenue type — is logged. Revenue is recognised when the money is
 * collected, never at booking time.
 *
 * `unpaid` is deliberately NOT `pending`: `pending` means "a card confirmation
 * is in flight", and BookingCleanupJob / StalePendingReleaser release those
 * seats after 15 minutes. A pay-at-the-door seat is held until the class.
 *
 *
 * @package GatherGrove\Booking
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\Reports\DemoFilter;

final class PayAtDoor {

	public const METHOD = 'at_door';
	public const STATUS = 'unpaid';

	/**
	 * How staff can record the money when they collect it. Venmo / Zelle /
	 * Other were added with alt payment methods (docs/alt-payment-methods-spec.md);
	 * the chosen value becomes the booking's payment_method and the
	 * offline_payment ledger row's, which is what Reports groups by.
	 */
	public const SETTLE_METHODS = [ 'cash', 'check', 'venmo', 'zelle', 'other' ];

	/** The two that are always offered; the rest follow the studio's settings. */
	public const ALWAYS_OFFERED = [ 'cash', 'check' ];

	/**
	 * Whether a booking owes money that no online payment will collect.
	 *
	 * The caller has already ruled out every funded path (package, studio
	 * credit, split, demo); what is left is a price and no gateway.
	 */
	public static function applies( float $amount, bool $has_gateway ): bool {
		return $amount > 0.0 && ! $has_gateway;
	}

	/**
	 * Whether a booking row is a pay-at-the-door row still owing money.
	 */
	public static function is_owed( object $row ): bool {
		return self::METHOD === (string) ( $row->payment_method ?? '' )
			&& self::STATUS === (string) ( $row->payment_status ?? '' );
	}

	/**
	 * The settle method staff picked, or 'cash' when none / unknown.
	 */
	public static function settle_method( string $requested ): string {
		$requested = sanitize_key( $requested );
		return in_array( $requested, self::SETTLE_METHODS, true ) ? $requested : 'cash';
	}

	/**
	 * The settle methods to offer on one owed booking, in button order.
	 *
	 * Cash and check always; each enabled alt method; and the method the
	 * booker said they'd use (`pay_via`) first, even if the studio has since
	 * turned it off — the money may still arrive that way.
	 *
	 * @return string[]
	 */
	public static function settle_methods_for( object $row ): array {
		$methods = self::ALWAYS_OFFERED;
		foreach ( AltPayments::enabled_methods() as $alt ) {
			// Pay in person is settled as cash or check — it has no button
			// of its own, so Reports keeps grouping by how money arrived.
			if ( AltPayments::is_remote( $alt ) ) {
				$methods[] = $alt;
			}
		}

		$pay_via = (string) ( $row->pay_via ?? '' );
		if ( AltPayments::is_remote( $pay_via ) ) {
			$methods = array_merge( [ $pay_via ], array_diff( $methods, [ $pay_via ] ) );
		}

		return array_values( array_unique( $methods ) );
	}

	/**
	 * "$40.00 due at the door", or "$40.00 due by Venmo" when the booker
	 * chose to pay another way (`pay_via`). Plain text; the caller escapes.
	 */
	public static function due_label( object $row, string $formatted_amount ): string {
		$pay_via = (string) ( $row->pay_via ?? '' );
		if ( AltPayments::is_remote( $pay_via ) ) {
			/* translators: 1: amount owed, 2: payment method name, e.g. "Venmo" */
			return sprintf( __( '%1$s due by %2$s', 'gather-grove-booking' ), $formatted_amount, AltPayments::label( $pay_via ) );
		}
		/* translators: %s: amount owed */
		return sprintf( __( '%s due at the door', 'gather-grove-booking' ), $formatted_amount );
	}

	/**
	 * The Reports line under the headline figures for money still owed.
	 *
	 * The owed total counts every `at_door` / `unpaid` row, which includes
	 * bookings to be paid by Venmo / Zelle / Other / in person. So once a
	 * studio takes any of those, "at the door" undersells it and the line
	 * says so (spec §5); a studio with none keeps the words it knows.
	 * Plain text; the caller escapes.
	 */
	public static function owed_caption( string $formatted_amount, int $count ): string {
		if ( AltPayments::any_enabled() ) {
			return sprintf(
				/* translators: 1: amount owed, 2: number of bookings */
				_n(
					'Still to collect (at the door / other ways): %1$s on %2$d booking in this range. It counts as revenue once it is marked paid.',
					'Still to collect (at the door / other ways): %1$s across %2$d bookings in this range. It counts as revenue once it is marked paid.',
					$count,
					'gather-grove-booking'
				),
				$formatted_amount,
				$count
			);
		}
		return sprintf(
			/* translators: 1: amount owed, 2: number of bookings */
			_n(
				'Still to collect at the door: %1$s on %2$d booking in this range. It counts as revenue once it is marked paid.',
				'Still to collect at the door: %1$s across %2$d bookings in this range. It counts as revenue once it is marked paid.',
				$count,
				'gather-grove-booking'
			),
			$formatted_amount,
			$count
		);
	}

	/**
	 * Button text for a settle method: "Paid in cash", "Paid by Venmo", …
	 */
	public static function settle_label( string $method ): string {
		switch ( $method ) {
			case 'cash':
				return __( 'Paid in cash', 'gather-grove-booking' );
			case 'check':
				return __( 'Paid by check', 'gather-grove-booking' );
			case 'venmo':
			case 'zelle':
			case 'other':
				/* translators: %s: payment method name, e.g. "Venmo" or the studio's own label */
				return sprintf( __( 'Paid by %s', 'gather-grove-booking' ), AltPayments::label( $method ) );
		}
		return __( 'Paid', 'gather-grove-booking' );
	}

	/**
	 * Logs money staff took at the desk while booking someone in — Book a
	 * Client or Add Seats paid by cash, check or "Mark as paid".
	 *
	 * Those rails write a booking already `paid`, so they never pass through
	 * Mark Settled, and before 1.244.1 nothing reached the ledger: Reports
	 * revenue sums transactions only, so a studio taking a third of its
	 * classes in cash saw a third of its money missing (Yoga Kinesi-k,
	 * 2026-10-15). Same `offline_payment` row settle writes, so Reports
	 * counts it once and groups it by method beside door payments.
	 *
	 * `admin_override` is recorded as 'other' — it has no method of its own.
	 *
	 * @return int Transaction id, or 0 when nothing was received.
	 */
	public static function record_desk_payment( int $booking_id, int $client_id, float $amount, string $method ): int {
		$amount = round( $amount, 2 );
		if ( $booking_id <= 0 || $amount <= 0.0 ) {
			return 0;
		}

		$method = in_array( $method, self::ALWAYS_OFFERED, true ) ? $method : 'other';

		return TransactionService::log(
			'offline_payment',
			$client_id,
			$amount,
			[
				'booking_id'     => $booking_id,
				'payment_method' => $method,
				'description'    => 'Paid at the desk (' . $method . ')',
			]
		);
	}

	/**
	 * Off-platform money collected in a UTC range, by how it arrived.
	 *
	 * Sums `offline_payment` ledger rows (the revenue type settle writes).
	 * Rows written before the method was recorded group under 'other'.
	 * With a location (Reports, 1.243.0), only rows tied to a booking at
	 * that location.
	 *
	 * @param int $location A ggrove_location id, or 0 for every location.
	 * @return array<string, float> method => amount, largest first.
	 */
	public static function collected_by_method( string $start, string $end, int $location = 0 ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT COALESCE( NULLIF( payment_method, '' ), 'other' ) AS method,
				        COALESCE( SUM( amount ), 0 ) AS amount
				 FROM %i
				 WHERE type = 'offline_payment'
				   AND status = 'completed'
				   AND created_at BETWEEN %s AND %s
				   AND ( %d = 1 OR is_demo = 0 )
				   AND ( %d = 0 OR booking_id IN ( SELECT lb.id FROM %i lb INNER JOIN %i ls ON ls.id = lb.session_id WHERE ls.location_id = %d ) )
				 GROUP BY method",
				DbTables::transactions(),
				$start,
				$end,
				DemoFilter::flag(),
				$location,
				DbTables::bookings(),
				DbTables::sessions(),
				$location
			)
		);

		$out = [];
		foreach ( (array) $rows as $row ) {
			$method = sanitize_key( (string) $row->method );
			if ( ! in_array( $method, self::SETTLE_METHODS, true ) ) {
				$method = 'other';
			}
			$out[ $method ] = round( ( $out[ $method ] ?? 0.0 ) + (float) $row->amount, 2 );
		}
		$out = array_filter( $out, static fn( float $amount ): bool => $amount > 0.0 );
		arsort( $out );

		return $out;
	}

	/**
	 * Money still owed at the door on live bookings for sessions in a UTC
	 * range. Not revenue — Reports shows it beside revenue so a studio
	 * without a gateway can see what it has yet to collect. With a location
	 * (Reports, 1.243.0), only sessions at that location.
	 *
	 * @param int $location A ggrove_location id, or 0 for every location.
	 * @return array{amount: float, count: int}
	 */
	public static function outstanding( string $start, string $end, int $location = 0 ): array {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COALESCE( SUM( COALESCE( b.total_amount, 0 ) - b.amount_paid ), 0 ) AS amount,
				        COUNT(*) AS n
				 FROM %i b
				 JOIN %i s ON s.id = b.session_id
				 WHERE b.payment_method = %s
				   AND b.payment_status = %s
				   AND b.status IN ( 'confirmed', 'pending_approval' )
				   AND s.start_datetime BETWEEN %s AND %s
				   AND ( %d = 1 OR b.is_demo = 0 )
				   AND ( %d = 0 OR s.location_id = %d )",
				DbTables::bookings(),
				DbTables::sessions(),
				self::METHOD,
				self::STATUS,
				$start,
				$end,
				DemoFilter::flag(),
				$location,
				$location
			)
		);

		return [
			'amount' => $row ? max( 0.0, round( (float) $row->amount, 2 ) ) : 0.0,
			'count'  => $row ? (int) $row->n : 0,
		];
	}
}
