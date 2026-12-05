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
use GatherGrove\Booking\Utilities\ClassPrice;

final class PayAtDoor {

	public const METHOD = 'at_door';
	public const STATUS = 'unpaid';

	/**
	 * How staff can record the money when they collect it. Venmo / Zelle /
	 * Other were added with alt payment methods (docs/alt-payment-methods-spec.md);
	 * the chosen value becomes the booking's payment_method and the
	 * offline_payment ledger row's, which is what Reports groups by.
	 */
	public const SETTLE_METHODS = [ 'cash', 'check', 'card_terminal', 'bank_transfer', 'venmo', 'zelle', 'other' ];

	/** The two the admin Bookings list always offers; the rest follow the studio's settings. */
	public const ALWAYS_OFFERED = [ 'cash', 'check' ];

	/**
	 * How money arrives at a front desk, in button order (1.245.0, rule 199).
	 * The studio keeps its own card reader or bank; Front Desk records which
	 * one was used (Yoga Kinesi-k: ~30% pay at the desk by cash, terminal or
	 * transfer). Kept off the admin list's buttons, which stay cash + check.
	 */
	public const DESK_METHODS = [ 'cash', 'card_terminal', 'bank_transfer', 'check' ];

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
			case 'card_terminal':
				return __( 'Paid on card terminal', 'gather-grove-booking' );
			case 'bank_transfer':
				return __( 'Paid by bank transfer', 'gather-grove-booking' );
			case 'venmo':
			case 'zelle':
			case 'other':
				/* translators: %s: payment method name, e.g. "Venmo" or the studio's own label */
				return sprintf( __( 'Paid by %s', 'gather-grove-booking' ), AltPayments::label( $method ) );
		}
		return __( 'Paid', 'gather-grove-booking' );
	}

	/**
	 * The plain name of an off-platform method: "Cash", "Card terminal",
	 * "Venmo"… — what Reports and Front Desk print beside an amount.
	 */
	public static function method_label( string $method ): string {
		switch ( $method ) {
			case 'cash':
				return __( 'Cash', 'gather-grove-booking' );
			case 'check':
				return __( 'Check', 'gather-grove-booking' );
			case 'card_terminal':
				return __( 'Card terminal', 'gather-grove-booking' );
			case 'bank_transfer':
				return __( 'Bank transfer', 'gather-grove-booking' );
		}
		$alt = AltPayments::label( $method );
		return '' !== $alt ? $alt : __( 'Other', 'gather-grove-booking' );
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
	 * Card terminal and bank transfer are their own methods (1.245.0).
	 *
	 * @return int Transaction id, or 0 when nothing was received.
	 */
	public static function record_desk_payment( int $booking_id, int $client_id, float $amount, string $method ): int {
		$amount = round( $amount, 2 );
		if ( $booking_id <= 0 || $amount <= 0.0 ) {
			return 0;
		}

		$method = in_array( $method, self::SETTLE_METHODS, true ) ? $method : 'other';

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
	 * Logs money staff took at the desk toward a pack sold part-paid
	 * (OpenBalance, rule 238). Same `offline_payment` row as a desk booking
	 * payment, keyed on the pack instead of a booking, so Reports counts it
	 * once, by method, and the pack's balance reads it.
	 *
	 * @param array<string, mixed> $meta Extra ledger meta (who recorded it, the request id).
	 *
	 * @return int Transaction id, or 0 when nothing was received.
	 */
	public static function record_pack_payment( int $client_package_id, int $client_id, float $amount, string $method, array $meta = [] ): int {
		$amount = round( $amount, 2 );
		if ( $client_package_id <= 0 || $amount <= 0.0 ) {
			return 0;
		}

		$method = in_array( $method, self::SETTLE_METHODS, true ) ? $method : 'other';
		$args   = [
			'client_package_id' => $client_package_id,
			'payment_method'    => $method,
			'description'       => 'Paid at the desk (' . $method . ')',
		];
		if ( [] !== $meta ) {
			$args['meta'] = $meta;
		}

		return TransactionService::log( 'offline_payment', $client_id, $amount, $args );
	}

	/**
	 * Marks what a booking still owes as paid — Mark Settled, shared by the
	 * admin Bookings page and Front Desk (rule 199). The booking is brought
	 * up to its total and one `offline_payment` row is logged.
	 *
	 * A pay-at-the-door row takes the method staff chose (cash / check /
	 * venmo / zelle / other); a deposit row keeps its card method — the card
	 * paid the deposit.
	 *
	 * **Sliding scale (rule 135, 1.260.0).** On a pay-at-the-door row of a
	 * sliding-scale class staff may enter what was actually collected
	 * (`$amount`, the whole booking — per seat × seats): any amount whose
	 * per-seat value sits inside the band (ClassPrice::staff_refusal() —
	 * below the floor is Comp's job). It becomes the booking's total, and the
	 * ledger row (rule 32) carries what was collected now. Left null, the
	 * recorded total is settled as before. Ignored off a sliding scale and on
	 * a deposit balance — those totals are fixed.
	 *
	 * @param string     $requested_method How the money arrived; ignored for a deposit balance.
	 * @param float|null $amount           Staff-entered total collected (sliding scale only); null = the recorded total.
	 * @return array{ok: bool, status?: int, message?: string, at_door?: bool, total?: float, balance?: float}
	 */
	public static function settle( int $booking_id, string $requested_method = '', ?float $amount = null ): array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT b.id, b.client_id, b.amount_paid, b.total_amount, b.payment_status, b.payment_method,
			        b.group_size, s.class_id, s.service_id, s.start_datetime, s.end_datetime
			 FROM %i b LEFT JOIN %i s ON s.id = b.session_id
			 WHERE b.id = %d",
			DbTables::bookings(),
			DbTables::sessions(),
			$booking_id
		) );

		if ( ! $row ) {
			return self::settle_error( __( 'Booking not found.', 'gather-grove-booking' ), 404 );
		}

		if ( null === $row->total_amount ) {
			return self::settle_error( __( 'This booking has no outstanding balance.', 'gather-grove-booking' ) );
		}

		// Pay at the door (#254): the row's method becomes how the money
		// actually arrived (cash / check / venmo / zelle / other), matching a
		// Book a Client cash booking. A deposit row keeps its card method —
		// the card paid the deposit. `pay_via` (what the booker intended) is
		// left as it was: intent and fact are recorded separately.
		$at_door = self::is_owed( $row );

		$paid    = (float) $row->amount_paid;
		$total   = (float) $row->total_amount;
		$retotal = false;

		$class_id = (int) ( $row->class_id ?? 0 );
		if ( null !== $amount && $at_door && $class_id > 0 && ClassPrice::is_pwyw( $class_id ) ) {
			$amount  = round( max( 0.0, $amount ), 2 );
			$seats   = max( 1, (int) ( $row->group_size ?? 1 ) );
			$refusal = ClassPrice::staff_refusal( $class_id, round( $amount / $seats, 2 ) );
			if ( null !== $refusal ) {
				return self::settle_error( $refusal['message'] );
			}
			if ( $amount < $paid ) {
				return self::settle_error( __( 'That is less than this booking has already paid.', 'gather-grove-booking' ) );
			}
			$retotal = abs( $amount - $total ) > 0.001;
			$total   = $amount;
		}

		// The same for a sliding-scale appointment (1.285.0): any amount in
		// the band for the booked length (the session's own length).
		$service_id = (int) ( $row->service_id ?? 0 );
		if ( null !== $amount && $at_door && $service_id > 0 && \GatherGrove\Booking\Utilities\ServicePrice::is_sliding( $service_id ) ) {
			$amount  = round( max( 0.0, $amount ), 2 );
			$minutes = (int) round( ( strtotime( (string) $row->end_datetime . ' UTC' ) - strtotime( (string) $row->start_datetime . ' UTC' ) ) / 60 );
			$refusal = \GatherGrove\Booking\Utilities\ServicePrice::staff_refusal( $service_id, $minutes > 0 ? $minutes : null, $amount );
			if ( null !== $refusal ) {
				return self::settle_error( $refusal['message'] );
			}
			if ( $amount < $paid ) {
				return self::settle_error( __( 'That is less than this booking has already paid.', 'gather-grove-booking' ) );
			}
			$retotal = abs( $amount - $total ) > 0.001;
			$total   = $amount;
		}

		$balance = round( $total - $paid, 2 );

		if ( $balance <= 0 && ! $retotal ) {
			return self::settle_error( __( 'No balance owed on this booking.', 'gather-grove-booking' ) );
		}

		$fields = [
			'amount_paid'    => number_format( $total, 2, '.', '' ),
			'payment_status' => 'paid',
			'updated_at'     => current_time( 'mysql', true ),
		];
		if ( $retotal ) {
			$fields['total_amount'] = number_format( $total, 2, '.', '' );
		}
		$settle_method = '';
		if ( $at_door ) {
			$settle_method            = self::settle_method( $requested_method );
			$fields['payment_method'] = $settle_method;
			$fields['transaction_id'] = 'admin_' . $settle_method;
		}

		$updated = $wpdb->update(
			DbTables::bookings(),
			$fields,
			[ 'id' => $booking_id ],
			array_fill( 0, count( $fields ), '%s' ),
			[ '%d' ]
		);

		if ( false === $updated ) {
			return self::settle_error( __( 'Could not settle balance.', 'gather-grove-booking' ), 500 );
		}

		// The money is in: a code held on this booking becomes a use (promo holds).
		PromoCodeService::redeem_held_for_booking( $booking_id );

		// A sliding-scale settle at $0 (a free-allowed band, nothing taken)
		// marks the row paid with nothing to put on the ledger.
		if ( $balance > 0 ) {
			TransactionService::log(
				'offline_payment',
				(int) ( $row->client_id ?? 0 ),
				$balance,
				$at_door
					? [
						'booking_id'     => $booking_id,
						'payment_method' => $settle_method,
						'description'    => in_array( $settle_method, self::DESK_METHODS, true )
							? 'Paid at the door (' . $settle_method . ')'
							: 'Paid off-platform (' . $settle_method . ')',
					]
					: [
						'booking_id'  => $booking_id,
						'description' => 'Deposit balance settled offline',
					]
			);
		}

		return [
			'ok'      => true,
			'at_door' => $at_door,
			'total'   => $total,
			'balance' => $balance,
		];
	}

	/**
	 * @return array{ok: false, status: int, message: string}
	 */
	private static function settle_error( string $message, int $status = 400 ): array {
		return [
			'ok'      => false,
			'status'  => $status,
			'message' => $message,
		];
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
