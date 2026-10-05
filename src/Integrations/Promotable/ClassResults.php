<?php
/**
 * `booking.class` registrations, for measuring a promotion (rule 178).
 *
 * @package GatherGrove\Booking\Integrations\Promotable
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Integrations\Promotable;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\ClientService;

/**
 * `booking.class` registrations, for measuring a promotion (rule 178).
 *
 * The body of {@see ClassPromotable::registrations()} — core 0.68.0's
 * `PromotableResults`. Booking LISTS its own registration rows; it never
 * computes attribution (Pulse joins these to its own send log).
 *
 * **Recurring (drop-in) — one occurrence.** A registration is a top-level
 * `gg_bookings` row on that session: `parent_booking_id IS NULL` (a named
 * guest's child row carries `group_size = 0` and is folded into the parent's
 * `group_size`, so `seats` = the parent's `group_size`), not demo, not an
 * enrollment's per-session child (`booking_type <> 'enrollment'` — the
 * enrollment is the series registration). A booking MOVED to another
 * session changes `session_id` in place, so it simply stops being returned
 * here; Pulse marks the ref gone.
 *
 * **Series (enrollment).** A registration is a `gg_enrollments` row.
 *
 * **Returned only once settled.** A row pending approval or payment (card
 * not captured, invoice unpaid, alt payment unconfirmed) is not returned;
 * once it settles it appears with its ORIGINAL `created_at` /
 * `enrolled_at`, which is why a caller re-reads from launch. A cancelled row
 * is returned (status `cancelled`) only if it had settled first — an
 * abandoned card checkout is not a registration that was cancelled.
 *
 * **Money is net cash.** Drop-in: `amount_paid` minus completed `refund`
 * transactions on the booking, PLUS the same for every seat added to it
 * later (rule 182: an added seat is a child row carrying its OWN card /
 * credit / at-the-desk payment — `seats` already counts it through the
 * parent's `group_size`, and its money belongs to the same registration).
 * Series: `purchase_price − refund_amount`.
 * A pack / membership / session-credit booking is `pass` at 0; comp and free
 * are 0.
 *
 * **People.** `user_ids` = the registrant's own WP user, every adult who
 * can act for them — the household payer and managers, kept only when
 * {@see ClientService::can_manage()} says so (the same helper
 * `is_registered()` answers through, so the two never disagree) — and the
 * booker (`booked_by_user_id`) unless that is a staff member making a
 * walk-in. A guest booking (no client) maps its `guest_email` to an account
 * when one exists.
 *
 * All datetimes are UTC `Y-m-d H:i:s`. Every range is bound with real
 * values — never an empty-string bound against a DATETIME (a hard error on
 * MySQL 8).
 */
final class ClassResults {

	/** Booking statuses that hold a place. */
	public const LIVE_BOOKING_STATUSES = [ 'confirmed', 'attended', 'no_show' ];

	/** Booking statuses that gave the place back. */
	public const CANCELLED_BOOKING_STATUSES = [ 'cancelled', 'late_cancel' ];

	/**
	 * Booking payment states that mean "settled": paid (`paid`, Stripe's
	 * `completed`), nothing owed (`free` — incl. pack / membership / credit —
	 * and `comp`), owed at the door (`unpaid`, PayAtDoor::STATUS — a held,
	 * confirmed seat) and money since returned (`refunded`,
	 * `partially_refunded`). Everything else (`pending`, `failed`,
	 * `cancelled`) never settled.
	 */
	public const SETTLED_BOOKING_PAYMENTS = [ 'paid', 'completed', 'free', 'comp', 'unpaid', 'refunded', 'partially_refunded' ];

	/** Enrollment statuses that hold a place. `pending` = awaiting approval. */
	public const LIVE_ENROLLMENT_STATUSES = [ 'active', 'completed' ];

	/** Enrollment payment states that mean "settled" (`pending` = invoice unpaid). */
	public const SETTLED_ENROLLMENT_PAYMENTS = [ 'paid', 'free', 'comp', 'refunded', 'partially_refunded' ];

	public const REF_BOOKING    = 'booking:';
	public const REF_ENROLLMENT = 'enrollment:';

	/** Page size ceiling (core clamps the registry path to the same). */
	public const MAX_LIMIT = 5000;

	/** Seconds either side of an enrollment a code redemption may sit to count. */
	private const SERIES_REDEMPTION_WINDOW = DAY_IN_SECONDS;

	/**
	 * Staff who make a walk-in are not "the booker" a promotion reached.
	 */
	private const STAFF_CAP = 'gg_manage_bookings';

	/**
	 * Drop-in: registrations on one session of the class.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function for_session( int $session_id, string $since, int $limit, string $after_ref ): array {
		$since = self::utc( $since );
		if ( $session_id <= 0 || null === $since ) {
			return [];
		}
		$cursor = self::cursor( self::REF_BOOKING, $after_ref, $since );
		if ( null === $cursor ) {
			return [];
		}

		global $wpdb;
		// The literal IN lists mirror LIVE_/CANCELLED_BOOKING_STATUSES and
		// SETTLED_BOOKING_PAYMENTS (a literal statement beats placeholders).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT b.id, b.created_at, b.status, b.payment_status, b.payment_method, b.group_size,
				        b.client_id, b.guest_name, b.guest_email, b.booked_by_user_id,
				        b.amount_paid, b.currency, b.client_package_id, b.session_credit_id,
				        ( SELECT COALESCE( SUM( ABS( t.amount ) ), 0 ) FROM %i t
				           WHERE t.booking_id = b.id AND t.type = 'refund' AND t.status = 'completed' ) AS refunded,
				        ( SELECT MAX( r.promo_code_id ) FROM %i r WHERE r.booking_id = b.id AND r.status <> 'released' ) AS promo_code_id,
				        ( SELECT COALESCE( SUM( ch.amount_paid ), 0 ) FROM %i ch
				           WHERE ch.parent_booking_id = b.id
				             AND ch.payment_method IN ( 'stripe', 'balance', 'cash', 'check', 'admin_override' )
				             AND ch.payment_status IN ( 'paid', 'completed', 'refunded', 'partially_refunded' ) ) AS seats_paid,
				        ( SELECT COALESCE( SUM( ABS( t.amount ) ), 0 ) FROM %i t
				           INNER JOIN %i ch ON ch.id = t.booking_id
				           WHERE ch.parent_booking_id = b.id
				             AND ch.payment_method IN ( 'stripe', 'balance', 'cash', 'check', 'admin_override' )
				             AND t.type = 'refund' AND t.status = 'completed' ) AS seats_refunded
				 FROM %i b
				 WHERE b.session_id = %d
				   AND b.is_demo = 0
				   AND b.parent_booking_id IS NULL
				   AND b.booking_type <> 'enrollment'
				   AND b.created_at >= %s
				   AND ( b.created_at > %s OR ( b.created_at = %s AND CONCAT( 'booking:', b.id ) > %s ) )
				   AND b.status IN ( 'confirmed', 'attended', 'no_show', 'cancelled', 'late_cancel' )
				   AND b.payment_status IN ( 'paid', 'completed', 'free', 'comp', 'unpaid', 'refunded', 'partially_refunded' )
				 ORDER BY b.created_at ASC, CONCAT( 'booking:', b.id ) ASC
				 LIMIT %d",
				DbTables::transactions(),
				DbTables::promo_redemptions(),
				DbTables::bookings(),
				DbTables::transactions(),
				DbTables::bookings(),
				DbTables::bookings(),
				$session_id,
				$since,
				$cursor['at'],
				$cursor['at'],
				$cursor['ref'],
				self::limit( $limit )
			)
		);

		$rows   = is_array( $rows ) ? $rows : [];
		$people = new ResultsPeople( self::client_ids( $rows ) );

		$out = [];
		foreach ( $rows as $row ) {
			$out[] = self::booking_row( $row, $people );
		}
		return $out;
	}

	/**
	 * Series: enrollments in the class.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function for_class( int $class_id, string $since, int $limit, string $after_ref ): array {
		$since = self::utc( $since );
		if ( $class_id <= 0 || null === $since ) {
			return [];
		}
		$cursor = self::cursor( self::REF_ENROLLMENT, $after_ref, $since );
		if ( null === $cursor ) {
			return [];
		}

		global $wpdb;
		// Codes redeemed by the student or their payer within a day of the
		// enrollment, on no booking and no pack (an enrollment has no
		// redemption link of its own). Best effort; narrowed to codes that
		// target this class below. The literal IN lists mirror
		// LIVE_ENROLLMENT_STATUSES (+ cancelled) and SETTLED_ENROLLMENT_PAYMENTS.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT e.id, e.enrolled_at, e.status, e.payment_status, e.client_id,
				        e.purchase_price, e.refund_amount, e.currency,
				        ( SELECT GROUP_CONCAT( DISTINCT r.promo_code_id ORDER BY r.promo_code_id DESC )
				            FROM %i r
				           WHERE r.booking_id IS NULL
				             AND r.client_package_id IS NULL
				             AND r.status <> 'released'
				             AND ( r.client_id = e.client_id
				                OR r.client_id = c.household_parent_id
				                OR ( r.email <> '' AND r.email = LOWER( COALESCE( u.user_email, c.email, '' ) ) ) )
				             AND r.redeemed_at >= e.enrolled_at - INTERVAL %d SECOND
				             AND r.redeemed_at <= e.enrolled_at + INTERVAL %d SECOND ) AS promo_code_ids
				 FROM %i e
				 LEFT JOIN %i c ON c.id = e.client_id
				 LEFT JOIN {$wpdb->users} u ON u.ID = c.user_id
				 WHERE e.class_id = %d
				   AND ( c.is_demo IS NULL OR c.is_demo = 0 )
				   AND e.enrolled_at >= %s
				   AND ( e.enrolled_at > %s OR ( e.enrolled_at = %s AND CONCAT( 'enrollment:', e.id ) > %s ) )
				   AND e.status IN ( 'active', 'completed', 'cancelled' )
				   AND e.payment_status IN ( 'paid', 'free', 'comp', 'refunded', 'partially_refunded' )
				 ORDER BY e.enrolled_at ASC, CONCAT( 'enrollment:', e.id ) ASC
				 LIMIT %d",
				DbTables::promo_redemptions(),
				self::SERIES_REDEMPTION_WINDOW,
				self::SERIES_REDEMPTION_WINDOW,
				DbTables::enrollments(),
				DbTables::clients(),
				$class_id,
				$since,
				$cursor['at'],
				$cursor['at'],
				$cursor['ref'],
				self::limit( $limit )
			)
		);

		$rows   = is_array( $rows ) ? $rows : [];
		$people = new ResultsPeople( self::client_ids( $rows ) );

		$out = [];
		foreach ( $rows as $row ) {
			$out[] = self::enrollment_row( $row, $class_id, $people );
		}
		return $out;
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function booking_row( object $row, ResultsPeople $people ): array {
		$client_id = (int) ( $row->client_id ?? 0 );
		$status    = in_array( (string) $row->status, self::LIVE_BOOKING_STATUSES, true ) ? 'live' : 'cancelled';
		$payment   = (string) $row->payment_status;

		if ( (int) ( $row->client_package_id ?? 0 ) > 0 || (int) ( $row->session_credit_id ?? 0 ) > 0 || 'package' === (string) ( $row->payment_method ?? '' ) ) {
			$paid_with = 'pass';
		} elseif ( 'comp' === $payment || 'comp' === (string) ( $row->payment_method ?? '' ) ) {
			$paid_with = 'comp';
		} elseif ( 'free' === $payment ) {
			$paid_with = 'free';
		} else {
			$paid_with = 'money';
		}

		$cents = 'money' === $paid_with
			? max( 0, (int) round( ( (float) $row->amount_paid - (float) $row->refunded ) * 100 ) )
			: 0;
		// Seats added later pay for themselves, whatever paid the booking.
		$cents += max( 0, (int) round( ( (float) ( $row->seats_paid ?? 0 ) - (float) ( $row->seats_refunded ?? 0 ) ) * 100 ) );

		$guest_email = strtolower( trim( (string) ( $row->guest_email ?? '' ) ) );
		$booker      = (int) ( $row->booked_by_user_id ?? 0 );
		if ( $booker > 0 && function_exists( 'user_can' ) && user_can( $booker, self::STAFF_CAP ) ) {
			$booker = 0; // A staff walk-in: the studio booked, not someone the promotion reached.
		}

		$who = $people->describe( $client_id, $booker, (string) ( $row->guest_name ?? '' ), $guest_email );

		$promo = (int) ( $row->promo_code_id ?? 0 );

		return [
			'ref'           => self::REF_BOOKING . (int) $row->id,
			'registered_at' => (string) $row->created_at,
			'status'        => $status,
			'seats'         => max( 1, (int) $row->group_size ),
			'user_ids'      => $who['user_ids'],
			'email'         => $who['email'],
			'name'          => $who['name'],
			'amount_cents'  => $cents,
			'currency'      => self::currency( (string) ( $row->currency ?? '' ) ),
			'paid_with'     => $paid_with,
			'discount_id'   => $promo > 0 ? $promo : null,
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function enrollment_row( object $row, int $class_id, ResultsPeople $people ): array {
		$live    = in_array( (string) $row->status, self::LIVE_ENROLLMENT_STATUSES, true );
		$payment = (string) $row->payment_status;
		$price   = (float) $row->purchase_price;

		if ( 'comp' === $payment ) {
			$paid_with = 'comp';
		} elseif ( 'free' === $payment || $price <= 0.0 ) {
			$paid_with = 'free';
		} else {
			$paid_with = 'money';
		}

		$cents = 'money' === $paid_with
			? max( 0, (int) round( ( $price - (float) ( $row->refund_amount ?? 0 ) ) * 100 ) )
			: 0;

		$who = $people->describe( (int) $row->client_id, 0, '', '' );

		return [
			'ref'           => self::REF_ENROLLMENT . (int) $row->id,
			'registered_at' => (string) $row->enrolled_at,
			'status'        => $live ? 'live' : 'cancelled',
			'seats'         => 1,
			'user_ids'      => $who['user_ids'],
			'email'         => $who['email'],
			'name'          => $who['name'],
			'amount_cents'  => $cents,
			'currency'      => self::currency( (string) ( $row->currency ?? '' ) ),
			'paid_with'     => $paid_with,
			'discount_id'   => self::class_code( (string) ( $row->promo_code_ids ?? '' ), $class_id ),
		];
	}

	/**
	 * The first of the candidate redemption codes that targets this class
	 * (a promotion's code always does — {@see ClassDiscounts::create()}).
	 */
	private static function class_code( string $csv, int $class_id ): ?int {
		foreach ( array_filter( array_map( 'intval', explode( ',', $csv ) ) ) as $promo_id ) {
			if ( in_array( $class_id, ClassDiscounts::target_class_ids( $promo_id ), true ) ) {
				return $promo_id;
			}
		}
		return null;
	}

	/**
	 * Keyset cursor: the (at, ref) to read strictly after. The first page
	 * reads after (since, '') — every ref sorts after the empty string —
	 * so the query binds a real datetime either way.
	 *
	 * @return array{at:string, ref:string}|null Null when the cursor names no row.
	 */
	private static function cursor( string $prefix, string $after_ref, string $since ): ?array {
		$after_ref = trim( $after_ref );
		if ( '' === $after_ref ) {
			return [
				'at'  => $since,
				'ref' => '',
			];
		}
		if ( 1 !== preg_match( '/^' . preg_quote( $prefix, '/' ) . '([1-9]\d{0,18})$/', $after_ref, $m ) ) {
			return null;
		}

		global $wpdb;
		$booking = self::REF_BOOKING === $prefix;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$at = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT %i FROM %i WHERE id = %d',
				$booking ? 'created_at' : 'enrolled_at',
				$booking ? DbTables::bookings() : DbTables::enrollments(),
				(int) $m[1]
			)
		);
		if ( ! is_string( $at ) || '' === $at ) {
			return null;
		}
		return [
			'at'  => $at,
			'ref' => $after_ref,
		];
	}

	/**
	 * @param list<object> $rows
	 * @return list<int>
	 */
	private static function client_ids( array $rows ): array {
		$ids = [];
		foreach ( $rows as $row ) {
			$id = (int) ( $row->client_id ?? 0 );
			if ( $id > 0 ) {
				$ids[ $id ] = $id;
			}
		}
		return array_values( $ids );
	}

	private static function limit( int $limit ): int {
		return max( 1, min( self::MAX_LIMIT, $limit ) );
	}

	private static function currency( string $currency ): string {
		$currency = strtoupper( trim( $currency ) );
		return '' !== $currency ? $currency : 'USD';
	}

	/**
	 * A UTC `Y-m-d H:i:s`, normalised, or null when unparseable.
	 */
	public static function utc( string $value ): ?string {
		$value = trim( $value );
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}([ T]\d{2}:\d{2}(:\d{2})?)?$/', $value ) ) {
			return null;
		}
		$ts = strtotime( str_replace( 'T', ' ', $value ) . ' UTC' );
		return false === $ts ? null : gmdate( 'Y-m-d H:i:s', $ts );
	}
}
