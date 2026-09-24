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

	/** How staff can record the money when they collect it. */
	public const SETTLE_METHODS = [ 'cash', 'check' ];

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
	 * Money still owed at the door on live bookings for sessions in a UTC
	 * range. Not revenue — Reports shows it beside revenue so a studio
	 * without a gateway can see what it has yet to collect.
	 *
	 * @return array{amount: float, count: int}
	 */
	public static function outstanding( string $start, string $end ): array {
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
				   AND ( %d = 1 OR b.is_demo = 0 )",
				DbTables::bookings(),
				DbTables::sessions(),
				self::METHOD,
				self::STATUS,
				$start,
				$end,
				DemoFilter::flag()
			)
		);

		return [
			'amount' => $row ? max( 0.0, round( (float) $row->amount, 2 ) ) : 0.0,
			'count'  => $row ? (int) $row->n : 0,
		];
	}
}
