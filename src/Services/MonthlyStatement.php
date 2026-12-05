<?php
/**
 * MonthlyStatement — one person's classes and payments for one calendar month
 * (1.275.0, rule 243).
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Capabilities;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\DateTimeHelper;

/**
 * Families paid through self-direction / reimbursement programs (e.g. New
 * York's AIM) must send the funder proof of every class date plus the
 * receipts, month by month (HVIA, 2026-11-05). This builds that statement
 * from what Booking already records. It writes nothing.
 *
 * - **One attendee per statement** (Rob, 2026-11-06): a family account picks
 *   the child; a parent's own statement never lists a child's classes.
 * - **Every booked class in the month, each with a status**: attended and
 *   booked-but-not-checked-in both show, because the funder decides on the
 *   attendance. Cancelled bookings and cancelled classes are left out.
 * - **Payments** are ledger rows (rule 32) tied to the attendee: their packs,
 *   their bookings, or their own rows that name no other person's pack or
 *   booking. A parent paying a child's pack shows on the CHILD's statement.
 *
 * Attendance status per row (status_key()):
 *   `attended`       a check-in by staff, or a record from before 1.275.0;
 *   `attended_auto`  set by the nightly SessionCompletionJob (rule 50), which
 *                    since 1.275.0 writes `checked_in_by = 0`;
 *   `not_checked_in` the class is over and there is no attendance record yet;
 *   `upcoming`       the class has not ended;
 *   `no_show`, `excused`, `late_cancel` as staff marked them.
 *
 * Who may see it: can_view(). The account holder and anyone
 * ClientService::can_manage() allows for that person, or staff.
 */
final class MonthlyStatement {

	/** Ledger types that are a refund (stored negative). */
	private const REFUND_TYPES = [ 'refund', 'enrollment_refund' ];

	/** Booking statuses that are a place someone held. */
	private const HELD_STATUSES = [ 'confirmed', 'attended', 'no_show', 'late_cancel' ];

	/**
	 * Whether a WP user may read this person's statements.
	 */
	public static function can_view( int $user_id, int $attendee_client_id ): bool {
		if ( $user_id <= 0 || $attendee_client_id <= 0 ) {
			return false;
		}
		if ( user_can( $user_id, 'gg_manage_clients' ) || user_can( $user_id, Capabilities::WORK_FRONT_DESK ) ) {
			return true;
		}

		global $wpdb;
		$viewer = (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT id FROM %i WHERE user_id = %d LIMIT 1',
			DbTables::clients(),
			$user_id
		) );

		return $viewer > 0 && ClientService::can_manage( $viewer, $attendee_client_id );
	}

	/**
	 * A `YYYY-MM` month as UTC bounds plus its label, or null when malformed.
	 *
	 * @return array{start: string, end: string, label: string, key: string}|null
	 */
	public static function month_bounds( string $month ): ?array {
		if ( ! preg_match( '/^(\d{4})-(0[1-9]|1[0-2])$/', $month, $m ) ) {
			return null;
		}

		$tz         = DateTimeHelper::get_site_timezone();
		$start      = DateTimeHelper::local_to_utc( $month . '-01 00:00:00', $tz );
		$next_month = ( new \DateTimeImmutable( $month . '-01 00:00:00' ) )->modify( 'first day of next month' )->format( 'Y-m-d H:i:s' );
		$end        = DateTimeHelper::local_to_utc( $next_month, $tz );
		$label      = DateTimeHelper::i18n_format( new \DateTimeImmutable( $month . '-01 12:00:00', new \DateTimeZone( $tz ) ), 'F Y' );

		return [
			'start' => $start->format( 'Y-m-d H:i:s' ),
			'end'   => $end->format( 'Y-m-d H:i:s' ),
			'label' => $label,
			'key'   => $m[1] . '-' . $m[2],
		];
	}

	/**
	 * The months a statement can be pulled for, newest first: this month back
	 * to the household's first booking, at most $max.
	 *
	 * @param int[] $client_ids
	 * @return array<string, string> `YYYY-MM` => label.
	 */
	public static function available_months( array $client_ids, int $max = 24 ): array {
		global $wpdb;

		$ids = implode( ',', array_filter( array_map( 'absint', $client_ids ) ) );
		if ( '' === $ids ) {
			return [];
		}

		$first = (string) $wpdb->get_var( $wpdb->prepare(
			'SELECT MIN( s.start_datetime ) FROM %i b
			 INNER JOIN %i s ON s.id = b.session_id
			 WHERE FIND_IN_SET( b.client_id, %s )',
			DbTables::bookings(),
			DbTables::sessions(),
			$ids
		) );
		if ( '' === $first ) {
			return [];
		}

		$tz      = DateTimeHelper::get_site_timezone();
		$first_m = DateTimeHelper::utc_to_local( $first, $tz )->format( 'Y-m' );
		$cursor  = new \DateTimeImmutable( DateTimeHelper::site_local_date( 'Y-m' ) . '-01 12:00:00', new \DateTimeZone( $tz ) );
		$months  = [];

		while ( count( $months ) < $max ) {
			$key            = $cursor->format( 'Y-m' );
			$months[ $key ] = DateTimeHelper::i18n_format( $cursor, 'F Y' );
			if ( $key <= $first_m ) {
				break;
			}
			$cursor = $cursor->modify( 'first day of last month' );
		}

		return $months;
	}

	/**
	 * Builds the statement. Null when the month is malformed or the person
	 * does not exist.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function build( int $attendee_client_id, string $month ): ?array {
		global $wpdb;

		$bounds = self::month_bounds( $month );
		if ( null === $bounds || $attendee_client_id <= 0 ) {
			return null;
		}

		$attendee = $wpdb->get_row( $wpdb->prepare(
			"SELECT c.id, c.name, c.household_parent_id, u.user_email
			 FROM %i c LEFT JOIN {$wpdb->users} u ON u.ID = c.user_id
			 WHERE c.id = %d LIMIT 1",
			DbTables::clients(),
			$attendee_client_id
		) );
		if ( ! $attendee ) {
			return null;
		}

		$holder_id = (int) ( $attendee->household_parent_id ?? 0 ) > 0 ? (int) $attendee->household_parent_id : (int) $attendee->id;
		$holder    = $holder_id === (int) $attendee->id ? $attendee : $wpdb->get_row( $wpdb->prepare(
			"SELECT c.id, c.name, u.user_email
			 FROM %i c LEFT JOIN {$wpdb->users} u ON u.ID = c.user_id
			 WHERE c.id = %d LIMIT 1",
			DbTables::clients(),
			$holder_id
		) );

		$sessions = self::sessions( (int) $attendee->id, $bounds );
		$payments = self::payments( (int) $attendee->id, $bounds );
		$packs    = self::packs_used( $sessions );

		$counts = array_fill_keys( array_keys( self::status_labels() ), 0 );
		foreach ( $sessions as $row ) {
			++$counts[ $row['status'] ];
		}

		$currency = (string) strtoupper( (string) SettingsManager::get( 'general.currency', 'USD' ) );
		$paid     = 0.0;
		$refunded = 0.0;
		foreach ( $payments as $row ) {
			$currency = $row['currency'];
			if ( $row['amount'] < 0 ) {
				$refunded += -1 * $row['amount'];
			} else {
				$paid += $row['amount'];
			}
		}

		return [
			'month'        => $bounds['key'],
			'month_label'  => $bounds['label'],
			'studio'       => self::studio(),
			'attendee'     => [
				'id'    => (int) $attendee->id,
				'name'  => (string) $attendee->name,
				'email' => (string) ( $attendee->user_email ?? '' ),
			],
			'holder'       => [
				'id'    => $holder ? (int) $holder->id : 0,
				'name'  => $holder ? (string) $holder->name : '',
				'email' => $holder ? (string) ( $holder->user_email ?? '' ) : '',
			],
			'sessions'     => $sessions,
			'packs'        => $packs,
			'payments'     => $payments,
			'totals'       => [
				'classes'  => count( $sessions ),
				'counts'   => $counts,
				'paid'     => round( $paid, 2 ),
				'refunded' => round( $refunded, 2 ),
				'net'      => round( $paid - $refunded, 2 ),
				'currency' => $currency,
			],
			'generated_at' => DateTimeHelper::i18n_format( DateTimeHelper::to_local( DateTimeHelper::now_utc(), DateTimeHelper::get_site_timezone() ), 'F j, Y g:i A' ),
		];
	}

	/**
	 * The row's attendance status. See the class doc for the meanings.
	 *
	 * @param string|null     $attendance    gg_attendance.status, null without a record.
	 * @param int|string|null $checked_in_by gg_attendance.checked_in_by (0 = the nightly job).
	 */
	public static function status_key( ?string $attendance, $checked_in_by, string $booking_status, bool $ended ): string {
		$state = (string) ( $attendance ?? '' );
		if ( '' === $state || 'registered' === $state ) {
			$state = in_array( $booking_status, [ 'attended', 'no_show', 'late_cancel' ], true ) ? $booking_status : '';
		}

		switch ( $state ) {
			case 'attended':
				return ( null !== $checked_in_by && '' !== (string) $checked_in_by && 0 === (int) $checked_in_by ) ? 'attended_auto' : 'attended';
			case 'no_show':
			case 'excused':
			case 'late_cancel':
				return $state;
		}

		return $ended ? 'not_checked_in' : 'upcoming';
	}

	/**
	 * @return array<string, string> status key => label.
	 */
	public static function status_labels(): array {
		return [
			'attended'       => __( 'Attended', 'gather-grove-booking' ),
			'attended_auto'  => __( 'Attended (not checked in by staff)', 'gather-grove-booking' ),
			'not_checked_in' => __( 'Booked, not checked in', 'gather-grove-booking' ),
			'upcoming'       => __( 'Booked (upcoming)', 'gather-grove-booking' ),
			'excused'        => __( 'Excused', 'gather-grove-booking' ),
			'no_show'        => __( 'No-show', 'gather-grove-booking' ),
			'late_cancel'    => __( 'Late cancel', 'gather-grove-booking' ),
		];
	}

	/**
	 * Every class place the person held in the month, oldest first.
	 *
	 * @param array{start: string, end: string} $bounds
	 * @return list<array<string, mixed>>
	 */
	private static function sessions( int $client_id, array $bounds ): array {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT b.id, b.status, b.booking_type, b.payment_method, b.payment_status, b.amount_paid, b.currency,
				b.client_package_id, b.enrollment_id,
				s.start_datetime, s.end_datetime,
				p.post_title AS class_name,
				a.status AS attendance_status, a.checked_in_by,
				cp.package_id, pk.post_title AS package_name
			 FROM %i b
			 INNER JOIN %i s ON s.id = b.session_id
			 LEFT JOIN {$wpdb->posts} p ON p.ID = IF( s.class_id > 0, s.class_id, s.service_id )
			 LEFT JOIN %i a ON a.booking_id = b.id
			 LEFT JOIN %i cp ON cp.id = b.client_package_id
			 LEFT JOIN {$wpdb->posts} pk ON pk.ID = cp.package_id
			 WHERE b.client_id = %d
			   AND FIND_IN_SET( b.status, %s )
			   AND s.status NOT IN ( 'cancelled', 'archived' )
			   AND s.start_datetime >= %s AND s.start_datetime < %s
			 ORDER BY s.start_datetime ASC, b.id ASC",
			DbTables::bookings(),
			DbTables::sessions(),
			DbTables::attendance(),
			DbTables::client_packages(),
			$client_id,
			implode( ',', self::HELD_STATUSES ),
			$bounds['start'],
			$bounds['end']
		) );

		$tz     = DateTimeHelper::get_site_timezone();
		$now    = current_time( 'mysql', true );
		$labels = self::status_labels();
		$out    = [];

		foreach ( (array) $rows as $row ) {
			$start  = DateTimeHelper::utc_to_local( (string) $row->start_datetime, $tz );
			$status = self::status_key( $row->attendance_status, $row->checked_in_by, (string) $row->status, (string) $row->end_datetime <= $now );

			$out[] = [
				'booking_id'        => (int) $row->id,
				'date'              => DateTimeHelper::i18n_format( $start, 'D, M j, Y' ),
				'time'              => DateTimeHelper::i18n_format( $start, 'g:i A' ),
				'class'             => '' !== (string) $row->class_name ? (string) $row->class_name : __( 'Class', 'gather-grove-booking' ),
				'paid_with'         => self::paid_with( $row ),
				'client_package_id' => (int) $row->client_package_id,
				'status'            => $status,
				'status_label'      => $labels[ $status ],
			];
		}

		return $out;
	}

	/**
	 * What a booking was paid with, in words.
	 */
	private static function paid_with( object $row ): string {
		if ( (int) $row->client_package_id > 0 ) {
			$name = '' !== (string) $row->package_name ? (string) $row->package_name : __( 'Package', 'gather-grove-booking' );
			$type = (string) get_post_meta( (int) $row->package_id, 'gg_package_type', true );
			return 'membership' === $type
				/* translators: %s: membership name */
				? sprintf( __( 'Membership: %s', 'gather-grove-booking' ), $name )
				/* translators: %s: class pack name */
				: sprintf( __( 'Class pack: %s', 'gather-grove-booking' ), $name );
		}
		if ( (int) $row->enrollment_id > 0 || 'enrollment' === (string) $row->booking_type ) {
			return __( 'Course enrollment', 'gather-grove-booking' );
		}
		if ( (float) $row->amount_paid > 0 ) {
			/* translators: %s: amount paid, e.g. "$18.00" */
			return sprintf( __( 'Drop-in, paid %s', 'gather-grove-booking' ), \GatherGrove\Booking\Utilities\CurrencyHelper::format( (float) $row->amount_paid, (string) $row->currency ) );
		}
		if ( 'free' === (string) $row->payment_method ) {
			return __( 'Free', 'gather-grove-booking' );
		}
		if ( 'paid' !== (string) $row->payment_status ) {
			return __( 'Drop-in, payment due', 'gather-grove-booking' );
		}
		return __( 'Drop-in', 'gather-grove-booking' );
	}

	/**
	 * The packs and memberships the month's classes drew on, with what was
	 * paid for each (all time, from the ledger) so a funder can match the
	 * classes to a receipt from an earlier month.
	 *
	 * @param list<array<string, mixed>> $sessions
	 * @return list<array<string, mixed>>
	 */
	private static function packs_used( array $sessions ): array {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( static fn( $s ) => (int) $s['client_package_id'], $sessions ) ) ) );
		if ( empty( $ids ) ) {
			return [];
		}

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT cp.id, cp.purchased_at, cp.sessions_total, cp.sessions_used, cp.currency, cp.package_id, pk.post_title AS name,
				( SELECT COALESCE( SUM( t.amount ), 0 ) FROM %i t
				  WHERE t.client_package_id = cp.id AND t.status = %s AND t.is_demo = 0 AND FIND_IN_SET( t.type, %s ) AND t.amount > 0 ) AS paid
			 FROM %i cp
			 LEFT JOIN {$wpdb->posts} pk ON pk.ID = cp.package_id
			 WHERE FIND_IN_SET( cp.id, %s )
			 ORDER BY cp.purchased_at ASC",
			DbTables::transactions(),
			'completed',
			implode( ',', TransactionService::REVENUE_TYPES ),
			DbTables::client_packages(),
			implode( ',', $ids )
		) );

		$tz  = DateTimeHelper::get_site_timezone();
		$out = [];
		foreach ( (array) $rows as $row ) {
			$used_here = count( array_filter( $sessions, static fn( $s ) => (int) $s['client_package_id'] === (int) $row->id ) );
			$out[]     = [
				'name'           => '' !== (string) $row->name ? (string) $row->name : __( 'Package', 'gather-grove-booking' ),
				'is_membership'  => 'membership' === (string) get_post_meta( (int) $row->package_id, 'gg_package_type', true ),
				'purchased'      => DateTimeHelper::i18n_format( DateTimeHelper::utc_to_local( (string) $row->purchased_at, $tz ), 'M j, Y' ),
				'sessions_total' => null === $row->sessions_total ? null : (int) $row->sessions_total,
				'used_here'      => $used_here,
				'paid'           => round( (float) $row->paid, 2 ),
				'currency'       => (string) $row->currency,
			];
		}

		return $out;
	}

	/**
	 * Payments and refunds in the month that belong to this person.
	 *
	 * @param array{start: string, end: string} $bounds
	 * @return list<array<string, mixed>>
	 */
	private static function payments( int $client_id, array $bounds ): array {
		// A payment that was later refunded is still a payment that was made
		// (audit 2026-11 R2-M8). Every refund path takes the money off the
		// paid row (status `refunded`, or a carved `refunded` part) AND writes
		// a negative refund row. Reading only `completed` paid rows left the
		// refunded payment out and then subtracted the refund as well.

		global $wpdb;

		$types = array_values( array_diff( TransactionService::REVENUE_TYPES, [ 'gift_card_purchase' ] ) );

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT t.id, t.type, t.amount, t.currency, t.payment_method, t.description, t.created_at, t.client_package_id, t.booking_id,
				pk.post_title AS package_name
			 FROM %i t
			 LEFT JOIN %i cp ON cp.id = t.client_package_id
			 LEFT JOIN {$wpdb->posts} pk ON pk.ID = cp.package_id
			 LEFT JOIN %i b ON b.id = t.booking_id
			 WHERE t.is_demo = 0
			   AND t.created_at >= %s AND t.created_at < %s
			   AND (
				 ( FIND_IN_SET( t.type, %s ) AND t.amount > 0 AND t.status IN ( 'completed', 'refunded' ) )
				 OR ( FIND_IN_SET( t.type, %s ) AND t.amount < 0 AND t.status = 'completed' )
			   )
			   AND (
				 cp.client_id = %d
				 OR b.client_id = %d
				 OR ( t.client_id = %d AND cp.id IS NULL AND b.id IS NULL )
			   )
			 ORDER BY t.created_at ASC, t.id ASC",
			DbTables::transactions(),
			DbTables::client_packages(),
			DbTables::bookings(),
			$bounds['start'],
			$bounds['end'],
			implode( ',', $types ),
			implode( ',', self::REFUND_TYPES ),
			$client_id,
			$client_id,
			$client_id
		) );

		$tz     = DateTimeHelper::get_site_timezone();
		$labels = TransactionService::type_labels();
		$out    = [];

		foreach ( (array) $rows as $row ) {
			$type        = (string) $row->type;
			$description = TransactionService::display_description( $type, (string) ( $row->description ?? '' ) );
			if ( '' === trim( $description ) ) {
				$description = '' !== (string) $row->package_name ? (string) $row->package_name : (string) ( $labels[ $type ] ?? $type );
			}

			$method = (string) ( $row->payment_method ?? '' );
			$out[]  = [
				'id'          => (int) $row->id,
				'date'        => DateTimeHelper::i18n_format( DateTimeHelper::utc_to_local( (string) $row->created_at, $tz ), 'M j, Y' ),
				'type'        => (string) ( $labels[ $type ] ?? $type ),
				'description' => $description,
				'method'      => self::method_label( $method ),
				'amount'      => round( (float) $row->amount, 2 ),
				'currency'    => (string) $row->currency,
				'reference'   => 'GG-' . (int) $row->id,
			];
		}

		return $out;
	}

	private static function method_label( string $method ): string {
		if ( '' === $method ) {
			return '';
		}
		if ( in_array( $method, [ 'stripe', 'card', 'stripe_card' ], true ) ) {
			return __( 'Card (online)', 'gather-grove-booking' );
		}
		if ( 'invoice' === $method ) {
			return __( 'Invoice', 'gather-grove-booking' );
		}
		if ( in_array( $method, [ 'credit', 'balance', 'studio_credit', 'gift_card' ], true ) ) {
			return __( 'Studio credit', 'gather-grove-booking' );
		}
		if ( in_array( $method, [ 'package', 'free', 'comp', 'paid', 'enrollment' ], true ) ) {
			return '';
		}
		return PayAtDoor::method_label( $method );
	}

	/**
	 * The studio's name and postal address for the statement header.
	 *
	 * @return array{name: string, address: string, email: string, logo: string}
	 */
	public static function studio(): array {
		$address = '';
		if ( class_exists( '\GatherGrove\Core\Email\MarketingFooter' ) && method_exists( '\GatherGrove\Core\Email\MarketingFooter', 'address' ) ) {
			$address = (string) \GatherGrove\Core\Email\MarketingFooter::address();
		}

		$styles = class_exists( '\GatherGrove\Booking\Admin\Settings\EmailSettings' )
			? \GatherGrove\Booking\Admin\Settings\EmailSettings::get_styles()
			: [];

		return [
			'name'    => (string) SettingsManager::get( 'branding.studio_name', get_bloginfo( 'name' ) ),
			'address' => $address,
			'email'   => (string) SettingsManager::get( 'notifications.from_email', get_bloginfo( 'admin_email' ) ),
			'logo'    => (string) ( $styles['studio_logo_url'] ?? '' ),
		];
	}
}
