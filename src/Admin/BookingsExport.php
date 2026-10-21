<?php
/**
 * The Bookings list's new filters and its CSV export, as pure functions.
 *
 * Everything here is free of the database and the request so it can be
 * unit-tested: the class-date range (site-local days → UTC bounds), the
 * package picker's `package[]` sanitising, the attendee / booker names the
 * list cells and the CSV share, and the CSV rows themselves — one row per
 * PERSON attending, never one per booking row.
 *
 * {@see \GatherGrove\Booking\Admin\Pages\BookingsPage} owns the SQL and the
 * request; it hands this class the rows its ONE list query returned.
 *
 * @package GatherGrove\Booking\Admin
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Pages\BookingsPage;
use GatherGrove\Booking\Utilities\BookingAmountDisplay;
use GatherGrove\Booking\Utilities\DateTimeHelper;

final class BookingsExport {

	/** Booking statuses that gave the seat back. */
	public const RELEASED_STATUSES = [ 'cancelled', 'late_cancel' ];

	/** The most packages one filter carries (the picker lists at most 200). */
	public const MAX_PACKAGES = 200;

	// ── Filters ─────────────────────────────────────────────────────────────

	/**
	 * A strict `Y-m-d` date, or '' for anything else (2026-02-30, "tomorrow").
	 *
	 * @param mixed $value Raw request value.
	 */
	public static function ymd( $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$value = trim( $value );
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
			return '';
		}
		$parsed = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value, new \DateTimeZone( 'UTC' ) );

		return ( $parsed && $parsed->format( 'Y-m-d' ) === $value ) ? $value : '';
	}

	/**
	 * The "Class date" filter: two site-local calendar days, both inclusive,
	 * as a [ from, to ) pair of UTC DATETIMEs for `s.start_datetime`.
	 *
	 * `from` is local midnight of the first day; `to` is local midnight of the
	 * day AFTER the last one, so a class at 11:30 pm on the last day is in. Each
	 * end is converted on its own date, so a range that crosses a DST change
	 * (2026-11-01 in New York) gets the right offset at each end. A reversed
	 * range is swapped; an invalid or empty end is open (the DB min / max
	 * datetime, never '' — MySQL 8 rejects '' against a DATETIME even behind a
	 * true flag). `active` is the bindable flag: 0 means the filter is off.
	 *
	 * @param mixed         $from Raw `class_from`.
	 * @param mixed         $to   Raw `class_to`.
	 * @param \DateTimeZone $tz   The site timezone.
	 * @return array{active: int, from: string, to: string, utc_from: string, utc_to: string}
	 */
	public static function class_date_range( $from, $to, \DateTimeZone $tz ): array {
		$from = self::ymd( $from );
		$to   = self::ymd( $to );

		if ( '' !== $from && '' !== $to && $from > $to ) {
			[ $from, $to ] = [ $to, $from ];
		}

		$utc_from = '';
		$utc_to   = '';

		if ( '' !== $from ) {
			$utc_from = DateTimeHelper::format_for_db( new \DateTimeImmutable( $from . ' 00:00:00', $tz ) );
		}
		if ( '' !== $to ) {
			$next   = ( new \DateTimeImmutable( $to . ' 00:00:00', $tz ) )->modify( '+1 day' );
			$utc_to = DateTimeHelper::format_for_db( $next );
		}

		return [
			'active'   => ( '' !== $from || '' !== $to ) ? 1 : 0,
			'from'     => $from,
			'to'       => $to,
			'utc_from' => DateTimeHelper::db_lower_bound( $utc_from ),
			'utc_to'   => DateTimeHelper::db_upper_bound( $utc_to ),
		];
	}

	/**
	 * The package picker's `package[]` as a sorted list of distinct positive
	 * ids. A single scalar is accepted; anything else (nested arrays, words,
	 * negatives, zero) is dropped.
	 *
	 * @param mixed $raw Raw request value.
	 * @return array<int, int>
	 */
	public static function package_ids( $raw ): array {
		if ( null === $raw || '' === $raw ) {
			return [];
		}
		if ( ! is_array( $raw ) ) {
			$raw = [ $raw ];
		}

		$ids = [];
		foreach ( $raw as $value ) {
			if ( ! is_int( $value ) && ! ( is_string( $value ) && 1 === preg_match( '/^\s*\d+\s*$/', $value ) ) ) {
				continue;
			}
			$id = (int) $value;
			if ( $id > 0 ) {
				$ids[ $id ] = $id;
			}
		}

		ksort( $ids );

		return array_slice( array_values( $ids ), 0, self::MAX_PACKAGES );
	}

	// ── Names ───────────────────────────────────────────────────────────────

	/**
	 * The person a booking row is for, exactly as the list's Client cell
	 * shows it: the WP display name, then the gg_clients name (login-less
	 * household members have no WP user), then "Client #N"; a guest booking
	 * shows its guest name, else "Guest".
	 *
	 * @param object $item List row (client_id, display_name, gg_client_name, guest_name).
	 */
	public static function attendee_name( object $item ): string {
		if ( ! empty( $item->client_id ) ) {
			if ( ! empty( $item->display_name ) ) {
				return (string) $item->display_name;
			}
			if ( ! empty( $item->gg_client_name ) ) {
				return (string) $item->gg_client_name;
			}

			return sprintf(
				/* translators: %d: client ID */
				__( 'Client #%d', 'gather-grove-booking' ),
				absint( $item->client_id )
			);
		}

		return ! empty( $item->guest_name ) ? (string) $item->guest_name : __( 'Guest', 'gather-grove-booking' );
	}

	/**
	 * The attendee's email: the account's email when a WP user backs the
	 * client, else the client record's, else a guest booking's.
	 *
	 * @param object $item List row.
	 */
	public static function attendee_email( object $item ): string {
		if ( ! empty( $item->client_id ) ) {
			if ( ! empty( $item->wp_user_id ) && ! empty( $item->user_email ) ) {
				return (string) $item->user_email;
			}

			return (string) ( $item->gg_client_email ?? '' );
		}

		return (string) ( $item->guest_email ?? '' );
	}

	/**
	 * The attendee's phone: the client record's, else a guest booking's.
	 *
	 * @param object $item List row.
	 */
	public static function attendee_phone( object $item ): string {
		if ( ! empty( $item->client_id ) && ! empty( $item->gg_client_phone ) ) {
			return (string) $item->gg_client_phone;
		}

		return (string) ( $item->guest_phone ?? '' );
	}

	/**
	 * Who booked (and paid for) the seat, when it is someone else.
	 *
	 * A guest seat's payer is whoever holds the parent booking. Otherwise it
	 * is `booked_by_user_id` when that is neither the attendee nor a member
	 * of staff booking at the desk (the studio is not the payer). '' = the
	 * attendee booked for themselves.
	 *
	 * @param object $item List row (parent_* columns, booked_by_user_id,
	 *                     booker_display_name, booker_is_staff, wp_user_id).
	 */
	public static function booked_by( object $item ): string {
		if ( (int) ( $item->parent_booking_id ?? 0 ) > 0 ) {
			return self::attendee_name( (object) [
				'client_id'      => $item->parent_client_id ?? null,
				'display_name'   => $item->parent_display_name ?? '',
				'gg_client_name' => $item->parent_gg_client_name ?? '',
				'guest_name'     => $item->parent_guest_name ?? '',
			] );
		}

		$booker = (int) ( $item->booked_by_user_id ?? 0 );
		if ( $booker <= 0 || (int) ( $item->wp_user_id ?? 0 ) === $booker || ! empty( $item->booker_is_staff ) ) {
			return '';
		}

		return (string) ( $item->booker_display_name ?? '' );
	}

	/**
	 * The person teaching the session: the substitute when one is assigned
	 * (rule 51 — `is_substitute` with a `sub_instructor_id`), else the
	 * instructor of record.
	 *
	 * @param object $item List row (is_substitute, sub_instructor_id,
	 *                     sub_instructor_name, instructor_name).
	 */
	public static function instructor_name( object $item ): string {
		if ( 1 === (int) ( $item->is_substitute ?? 0 )
			&& (int) ( $item->sub_instructor_id ?? 0 ) > 0
			&& '' !== (string) ( $item->sub_instructor_name ?? '' )
		) {
			return self::text( $item->sub_instructor_name );
		}

		return self::text( $item->instructor_name ?? '' );
	}

	// ── Seats ───────────────────────────────────────────────────────────────

	/**
	 * How many people one list row stands for (rule 130 / rule 182).
	 *
	 * A named seat — a Me + Guests guest or an added seat — is its own child
	 * row (`parent_booking_id`, `group_size` 0): one person. A parent row's
	 * `group_size` counts every seat in the group, named children included,
	 * so it stands for the booker plus the seats nobody named:
	 * `group_size − 1 − named children`. Children are counted the way the
	 * seat was accounted: cancelling one guest seat hands its seat back to
	 * the parent (`group_size − 1`), so a live parent subtracts only its live
	 * children; cancelling (or rejecting) the parent cascades the children
	 * still in the group and leaves `group_size` alone, so a released parent
	 * subtracts the children that were in the group when it was released
	 * (`named_held`: every child except one released BEFORE the parent —
	 * that seat had already gone back, so subtracting it again would drop an
	 * unnamed guest). Never fewer than one row: the booker.
	 *
	 * @param object $item List row (parent_booking_id, group_size, status,
	 *                     named_live, named_held).
	 */
	public static function people( object $item ): int {
		if ( (int) ( $item->parent_booking_id ?? 0 ) > 0 ) {
			return 1;
		}

		$released = in_array( (string) ( $item->status ?? '' ), self::RELEASED_STATUSES, true );
		$named    = $released ? (int) ( $item->named_held ?? 0 ) : (int) ( $item->named_live ?? 0 );

		return 1 + max( 0, (int) ( $item->group_size ?? 1 ) - 1 - $named );
	}

	// ── CSV ─────────────────────────────────────────────────────────────────

	/**
	 * The heading row.
	 *
	 * @return array<int, string>
	 */
	public static function header(): array {
		return [
			__( 'Class date', 'gather-grove-booking' ),
			__( 'Start', 'gather-grove-booking' ),
			__( 'End', 'gather-grove-booking' ),
			__( 'Class', 'gather-grove-booking' ),
			__( 'Instructor', 'gather-grove-booking' ),
			__( 'Location', 'gather-grove-booking' ),
			__( 'Attendee', 'gather-grove-booking' ),
			__( 'Attendee email', 'gather-grove-booking' ),
			__( 'Attendee phone', 'gather-grove-booking' ),
			__( 'Booked by', 'gather-grove-booking' ),
			__( 'Package', 'gather-grove-booking' ),
			__( 'Payment method', 'gather-grove-booking' ),
			__( 'Payment status', 'gather-grove-booking' ),
			__( 'Amount paid', 'gather-grove-booking' ),
			__( 'Booking status', 'gather-grove-booking' ),
			__( 'Attendance', 'gather-grove-booking' ),
			__( 'Booking ID', 'gather-grove-booking' ),
		];
	}

	/**
	 * The CSV rows for one list row: the booking's own person, then one row
	 * per unnamed seat in its group ({@see people()}).
	 *
	 * An unnamed seat has no name, email or phone; its "Booked by" is the
	 * booker, its money stays on the booker's row (Amount paid is blank, so
	 * a SUM over the column counts the charge once), and it shares the
	 * booking's status, attendance and id — an unnamed group has one
	 * attendance record. Values are plain text; Csv::stream neutralises
	 * formulas.
	 *
	 * @param object               $item List row from BookingsPage's list query.
	 * @param array<string, mixed> $ctx  timezone, date_format, time_format.
	 * @return array<int, array<int, string>>
	 */
	public static function rows_for( object $item, array $ctx ): array {
		$timezone    = (string) ( $ctx['timezone'] ?? 'UTC' );
		$date_format = (string) ( $ctx['date_format'] ?? 'F j, Y' );
		$time_format = (string) ( $ctx['time_format'] ?? 'g:i a' );

		$start = self::local( $item->start_datetime ?? null, $timezone );
		$end   = self::local( $item->end_datetime ?? null, $timezone );

		$class_date = $start ? DateTimeHelper::wp_format( $start, $date_format ) : '';
		$start_time = $start ? DateTimeHelper::wp_format( $start, $time_format ) : '';
		$end_time   = $end ? DateTimeHelper::wp_format( $end, $time_format ) : '';

		$attendee = self::attendee_name( $item );
		$method   = (string) ( $item->payment_method ?? '' );
		$status   = (string) ( $item->status ?? '' );
		$attended = (string) ( $item->attendance_status ?? '' );
		$id       = (string) absint( $item->id ?? 0 );

		$session_cells = [
			$class_date,
			$start_time,
			$end_time,
			self::text( $item->class_name ?? '' ),
			self::instructor_name( $item ),
			self::text( $item->location_name ?? '' ),
		];

		$status_label     = '' !== $status ? BookingsPage::badge_label( $status, 'status' ) : '';
		$attendance_label = '' !== $attended ? BookingsPage::badge_label( $attended, 'status' ) : '';
		$package          = self::text( $item->package_name ?? '' );

		$rows   = [];
		$rows[] = array_merge( $session_cells, [
			$attendee,
			self::attendee_email( $item ),
			self::attendee_phone( $item ),
			self::booked_by( $item ),
			$package,
			'' !== $method ? BookingsPage::badge_label( $method, 'payment_method' ) : '',
			self::payment_status_label( $item ),
			number_format( (float) ( $item->amount_paid ?? 0 ), 2, '.', '' ),
			$status_label,
			$attendance_label,
			$id,
		] );

		$people = self::people( $item );
		for ( $seat = 2; $seat <= $people; $seat++ ) {
			$rows[] = array_merge( $session_cells, [
				__( 'Unnamed guest', 'gather-grove-booking' ),
				'',
				'',
				$attendee,
				$package,
				BookingsPage::badge_label( 'group', 'payment_method' ),
				// The token BookingAmountDisplay gives a named guest seat.
				BookingsPage::badge_label( 'guest', 'payment_status' ),
				'',
				$status_label,
				$attendance_label,
				$id,
			] );
		}

		return $rows;
	}

	/**
	 * Export order: class start ascending (rows with no session last), then
	 * attendee name, then booking id — total, so ties never shuffle.
	 *
	 * @param array<int, object> $items List rows.
	 * @return array<int, object>
	 */
	public static function sort( array $items ): array {
		usort(
			$items,
			static function ( object $a, object $b ): int {
				$sa = (string) ( $a->start_datetime ?? '' );
				$sb = (string) ( $b->start_datetime ?? '' );
				if ( $sa !== $sb ) {
					if ( '' === $sa ) {
						return 1;
					}
					if ( '' === $sb ) {
						return -1;
					}
					return $sa <=> $sb;
				}
				$by_name = strnatcasecmp( self::attendee_name( $a ), self::attendee_name( $b ) );
				if ( 0 !== $by_name ) {
					return $by_name;
				}
				return (int) ( $a->id ?? 0 ) <=> (int) ( $b->id ?? 0 );
			}
		);

		return $items;
	}

	/**
	 * The download's name: the site, "bookings", and the class dates when
	 * the export is limited to them, else today's date.
	 *
	 * @param string $site_slug Sanitised site name ('' when it has none).
	 * @param string $from      Y-m-d class-date start or ''.
	 * @param string $to        Y-m-d class-date end or ''.
	 * @param string $today     Y-m-d, site-local.
	 */
	public static function filename( string $site_slug, string $from, string $to, string $today ): string {
		$parts = [];
		if ( '' !== $site_slug ) {
			$parts[] = $site_slug;
		}
		$parts[] = 'bookings';

		if ( '' !== $from && '' !== $to ) {
			$parts[] = $from === $to ? $from : $from . '-to-' . $to;
		} elseif ( '' !== $from ) {
			$parts[] = 'from-' . $from;
		} elseif ( '' !== $to ) {
			$parts[] = 'to-' . $to;
		} else {
			$parts[] = $today;
		}

		return implode( '-', $parts ) . '.csv';
	}

	// ── Helpers ─────────────────────────────────────────────────────────────

	/**
	 * The Payment column's label for a row — the same token the list's
	 * Payment badge shows.
	 *
	 * @param object $item List row.
	 */
	private static function payment_status_label( object $item ): string {
		$token = BookingAmountDisplay::payment_badge_value( $item );

		return '' !== $token ? BookingsPage::badge_label( $token, 'payment_status' ) : '';
	}

	/**
	 * A UTC DB datetime in the site zone, or null.
	 *
	 * @param mixed  $utc      'Y-m-d H:i:s' or null.
	 * @param string $timezone Site timezone identifier.
	 */
	private static function local( $utc, string $timezone ): ?\DateTimeImmutable {
		if ( ! is_string( $utc ) || '' === $utc ) {
			return null;
		}
		try {
			return DateTimeHelper::to_local( DateTimeHelper::from_db( $utc ), $timezone );
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * A post title as text: raw `post_title` can still carry entities a
	 * studio typed ("Yoga &amp; Tea"), so decode them for a spreadsheet.
	 *
	 * @param mixed $value Title.
	 */
	private static function text( $value ): string {
		return html_entity_decode( (string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}
}
