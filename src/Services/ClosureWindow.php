<?php
/**
 * The time arithmetic of a studio closure (1.202.0, rule 173) — pure, no DB.
 *
 * A closure is typed as a studio WALL CLOCK ("closed Tuesday", "closed 2–6pm
 * on the 14th"), never as UTC instants. It is kept that way (`start_local`
 * inclusive, `end_local` exclusive) and every session is compared in ITS
 * location's timezone: the session's UTC start/end are read as local wall
 * clock there, and compared to the window as strings. That is what keeps a
 * closure on the right hours across a DST change, and what lets one "closed
 * all day" closure cover two locations in different timezones.
 *
 * Every conversion goes through DateTimeHelper (rule 5 / rule 47: string
 * timezones).
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Utilities\DateTimeHelper;

final class ClosureWindow {

	/** Session entirely outside the window. */
	public const NONE = 'none';

	/** Session entirely inside the window. */
	public const FULL = 'full';

	/** Session partly inside — staff can untick it on the preview. */
	public const EDGE = 'edge';

	/** Hours before the start a notice counts as "short notice" (Rob's rule). */
	public const SHORT_NOTICE_HOURS = 36;

	/** Studio-local hour the day-before reminder goes out from. */
	public const REMINDER_LOCAL_HOUR = 8;

	/**
	 * Normalises what staff typed into a [start_local, end_local) window.
	 *
	 * All day: from 00:00 on $start_date to 00:00 the day AFTER $end_date.
	 * Time window: $start_date $start_time → $end_date $end_time.
	 *
	 * @return array{start_local:string, end_local:string}|null Null when the
	 *         input does not parse or the window is empty / backwards.
	 */
	public static function normalise( string $start_date, string $end_date, bool $all_day, string $start_time = '', string $end_time = '' ): ?array {
		$end_date = '' !== $end_date ? $end_date : $start_date;

		if ( ! self::is_date( $start_date ) || ! self::is_date( $end_date ) ) {
			return null;
		}

		if ( $all_day ) {
			$start = $start_date . ' 00:00:00';
			$end   = gmdate( 'Y-m-d', (int) strtotime( $end_date . ' 00:00:00 UTC +1 day' ) ) . ' 00:00:00';
		} else {
			$start_time = self::clock( $start_time );
			$end_time   = self::clock( $end_time );
			if ( null === $start_time || null === $end_time ) {
				return null;
			}
			$start = $start_date . ' ' . $start_time;
			$end   = $end_date . ' ' . $end_time;
		}

		if ( strcmp( $end, $start ) <= 0 ) {
			return null;
		}

		return [ 'start_local' => $start, 'end_local' => $end ];
	}

	/**
	 * Reads a local wall-clock datetime in $timezone as a UTC 'Y-m-d H:i:s'.
	 * A wall-clock time that does not exist (the spring-forward gap) resolves
	 * the way PHP does — forward by the gap — which is the closure's intent.
	 */
	public static function local_to_utc( string $local, string $timezone ): string {
		try {
			$tz = new \DateTimeZone( '' !== $timezone ? $timezone : 'UTC' );
			$dt = new \DateTimeImmutable( $local, $tz );
			return DateTimeHelper::format_for_db( DateTimeHelper::to_utc( $dt ) );
		} catch ( \Throwable $e ) {
			return $local;
		}
	}

	/** A UTC 'Y-m-d H:i:s' as the wall clock in $timezone ('Y-m-d H:i:s'). */
	public static function utc_to_local( string $utc, string $timezone ): string {
		try {
			return DateTimeHelper::to_local( DateTimeHelper::from_db( $utc ), '' !== $timezone ? $timezone : 'UTC' )->format( 'Y-m-d H:i:s' );
		} catch ( \Throwable $e ) {
			return $utc;
		}
	}

	/**
	 * How a session sits against the window, compared in the session's own
	 * (location) timezone.
	 *
	 * @param string $session_start_utc 'Y-m-d H:i:s' UTC.
	 * @param string $session_end_utc   'Y-m-d H:i:s' UTC ('' = same as start).
	 * @param string $timezone          The session's location timezone.
	 * @param string $start_local       Window start, inclusive.
	 * @param string $end_local         Window end, exclusive.
	 *
	 * @return string self::NONE | self::FULL | self::EDGE
	 */
	public static function overlap( string $session_start_utc, string $session_end_utc, string $timezone, string $start_local, string $end_local ): string {
		$s = self::utc_to_local( $session_start_utc, $timezone );
		$e = '' !== $session_end_utc ? self::utc_to_local( $session_end_utc, $timezone ) : $s;
		if ( strcmp( $e, $s ) < 0 ) {
			$e = $s;
		}

		// A zero-length session is inside when its start is.
		if ( $s === $e ) {
			return ( strcmp( $s, $start_local ) >= 0 && strcmp( $s, $end_local ) < 0 ) ? self::FULL : self::NONE;
		}

		// [s, e) ∩ [start, end) is empty?
		if ( strcmp( $e, $start_local ) <= 0 || strcmp( $s, $end_local ) >= 0 ) {
			return self::NONE;
		}

		return ( strcmp( $s, $start_local ) >= 0 && strcmp( $e, $end_local ) <= 0 ) ? self::FULL : self::EDGE;
	}

	/**
	 * Whether a scope takes in a session / slot.
	 *
	 * @param array{type?:string, ids?:array<int|string>} $scope
	 * @param array{class_id?:int, service_id?:int, location_id?:int, room_id?:int, instructor_ids?:array<int>} $ctx
	 * @param bool $block_appointments Whether the closure also closes appointments.
	 */
	public static function scope_matches( array $scope, array $ctx, bool $block_appointments ): bool {
		$type = (string) ( $scope['type'] ?? 'all' );
		$ids  = array_values( array_filter( array_map( 'intval', (array) ( $scope['ids'] ?? [] ) ) ) );

		$class_id       = (int) ( $ctx['class_id'] ?? 0 );
		$is_appointment = $class_id <= 0 && (int) ( $ctx['service_id'] ?? 0 ) > 0;

		// Appointments are only closed when the closure says so, and a class
		// list never names one.
		if ( $is_appointment && ( ! $block_appointments || 'classes' === $type ) ) {
			return false;
		}

		switch ( $type ) {
			case 'all':
				return true;
			case 'locations':
				return in_array( (int) ( $ctx['location_id'] ?? 0 ), $ids, true );
			case 'rooms':
				return in_array( (int) ( $ctx['room_id'] ?? 0 ), $ids, true );
			case 'classes':
				return in_array( $class_id, $ids, true );
			case 'instructors':
				$team = array_map( 'intval', (array) ( $ctx['instructor_ids'] ?? [] ) );
				return [] !== array_intersect( $team, $ids );
		}

		return false;
	}

	/**
	 * Sanitises a scope from a form / JSON.
	 *
	 * @param mixed $raw
	 *
	 * @return array{type:string, ids:list<int>}
	 */
	public static function sanitize_scope( $raw ): array {
		if ( is_string( $raw ) ) {
			$decoded = json_decode( $raw, true );
			$raw     = is_array( $decoded ) ? $decoded : [];
		}
		$raw  = is_array( $raw ) ? $raw : [];
		$type = (string) ( $raw['type'] ?? 'all' );
		if ( ! in_array( $type, [ 'all', 'locations', 'rooms', 'classes', 'instructors' ], true ) ) {
			$type = 'all';
		}
		$ids = array_values( array_unique( array_filter( array_map( 'absint', (array) ( $raw['ids'] ?? [] ) ) ) ) );

		// A scope with no ids closes nothing — say "all" only when meant.
		return [ 'type' => $type, 'ids' => 'all' === $type ? [] : $ids ];
	}

	/**
	 * How urgent a closure notice is, sent at $now_utc: '' (plenty of
	 * notice), or — less than SHORT_NOTICE_HOURS before the start — 'today',
	 * 'tomorrow' (by the studio's calendar) or 'soon'.
	 */
	public static function urgency( string $start_local, string $timezone, string $now_utc ): string {
		$start_utc = self::local_to_utc( $start_local, $timezone );
		$hours     = ( (int) strtotime( $start_utc . ' UTC' ) - (int) strtotime( $now_utc . ' UTC' ) ) / HOUR_IN_SECONDS;
		if ( $hours >= self::SHORT_NOTICE_HOURS ) {
			return '';
		}

		$today = substr( self::utc_to_local( $now_utc, $timezone ), 0, 10 );
		$first = substr( $start_local, 0, 10 );
		if ( strcmp( $first, $today ) <= 0 ) {
			return 'today';
		}
		if ( self::add_days( $today, 1 ) === $first ) {
			return 'tomorrow';
		}
		return 'soon';
	}

	/**
	 * The day-before reminder rule (Rob's decision), for a confirmed closure
	 * at $now_utc:
	 *   - 'skip'  — the notice went out less than SHORT_NOTICE_HOURS before
	 *               the start (it was the urgent one), or it is already the
	 *               first day: no reminder, ever;
	 *   - 'send'  — it is the studio's day before the first day, from
	 *               REMINDER_LOCAL_HOUR on;
	 *   - 'wait'  — not yet.
	 *
	 * @param string $notice_sent_utc When the closure notice went out ('' = not yet).
	 */
	public static function reminder_decision( string $start_local, string $timezone, string $notice_sent_utc, string $now_utc ): string {
		$start_utc = self::local_to_utc( $start_local, $timezone );

		if ( '' !== $notice_sent_utc ) {
			$lead = ( (int) strtotime( $start_utc . ' UTC' ) - (int) strtotime( $notice_sent_utc . ' UTC' ) ) / HOUR_IN_SECONDS;
			if ( $lead < self::SHORT_NOTICE_HOURS ) {
				return 'skip';
			}
		}

		$now_local = self::utc_to_local( $now_utc, $timezone );
		$today     = substr( $now_local, 0, 10 );
		$first     = substr( $start_local, 0, 10 );

		if ( strcmp( $today, $first ) >= 0 ) {
			return 'skip';
		}
		if ( '' === $notice_sent_utc ) {
			return 'wait'; // The notice itself has not gone out yet.
		}
		if ( self::add_days( $today, 1 ) === $first && (int) substr( $now_local, 11, 2 ) >= self::REMINDER_LOCAL_HOUR ) {
			return 'send';
		}
		return 'wait';
	}

	/**
	 * Human dates for a window: "Tuesday, January 13", "January 13 – 15",
	 * "Tuesday, January 13, 2:00 PM – 6:00 PM".
	 */
	public static function label( string $start_local, string $end_local, bool $all_day ): string {
		$start = strtotime( $start_local . ' UTC' );
		$end   = strtotime( $end_local . ' UTC' );
		if ( false === $start || false === $end ) {
			return $start_local;
		}

		if ( $all_day ) {
			$last = $end - DAY_IN_SECONDS;
			if ( gmdate( 'Y-m-d', $last ) === gmdate( 'Y-m-d', $start ) ) {
				return wp_date( DateTimeHelper::localized_format( 'l, F j' ), $start, new \DateTimeZone( 'UTC' ) );
			}
			return sprintf(
				/* translators: 1: first closed day, 2: last closed day */
				__( '%1$s – %2$s', 'gather-grove-booking' ),
				wp_date( DateTimeHelper::localized_format( 'l, F j' ), $start, new \DateTimeZone( 'UTC' ) ),
				wp_date( DateTimeHelper::localized_format( 'l, F j' ), $last, new \DateTimeZone( 'UTC' ) )
			);
		}

		if ( gmdate( 'Y-m-d', $start ) === gmdate( 'Y-m-d', $end ) ) {
			return sprintf(
				/* translators: 1: day, 2: start time, 3: end time */
				__( '%1$s, %2$s – %3$s', 'gather-grove-booking' ),
				wp_date( DateTimeHelper::localized_format( 'l, F j' ), $start, new \DateTimeZone( 'UTC' ) ),
				wp_date( DateTimeHelper::localized_format( 'g:i A' ), $start, new \DateTimeZone( 'UTC' ) ),
				wp_date( DateTimeHelper::localized_format( 'g:i A' ), $end, new \DateTimeZone( 'UTC' ) )
			);
		}

		return sprintf(
			/* translators: 1: start day and time, 2: end day and time */
			__( '%1$s – %2$s', 'gather-grove-booking' ),
			wp_date( DateTimeHelper::localized_format( 'l, F j, g:i A' ), $start, new \DateTimeZone( 'UTC' ) ),
			wp_date( DateTimeHelper::localized_format( 'l, F j, g:i A' ), $end, new \DateTimeZone( 'UTC' ) )
		);
	}

	/**
	 * Whether a scope closes the whole studio (1.211.0). Only then do clients
	 * read "Studio closed"; a narrower one — some rooms, classes, instructors,
	 * locations — is a bulk cancel, and says "cancelled".
	 *
	 * @param array<string, mixed> $scope
	 */
	public static function is_whole_studio( array $scope ): bool {
		return 'all' === self::sanitize_scope( $scope )['type'];
	}

	/**
	 * How far off a window's first day is, in the studio's calendar days (0 =
	 * today, negative = already begun) — shown next to the dates on the
	 * preview so a wrong month or year stands out before anything runs.
	 */
	public static function days_away( string $start_local, string $timezone, string $now_utc ): int {
		$today = substr( self::utc_to_local( $now_utc, $timezone ), 0, 10 );
		$first = substr( $start_local, 0, 10 );
		return (int) round( ( (int) strtotime( $first . ' 00:00:00 UTC' ) - (int) strtotime( $today . ' 00:00:00 UTC' ) ) / DAY_IN_SECONDS );
	}

	/** "today", "tomorrow", "in 12 days", "started 2 days ago" (days_away()). */
	public static function days_away_label( int $days ): string {
		if ( 0 === $days ) {
			return __( 'starts today', 'gather-grove-booking' );
		}
		if ( 1 === $days ) {
			return __( 'starts tomorrow', 'gather-grove-booking' );
		}
		if ( $days < 0 ) {
			/* translators: %d: days since the window began */
			return sprintf( _n( 'began %d day ago', 'began %d days ago', -$days, 'gather-grove-booking' ), -$days );
		}
		/* translators: %d: days until the window begins */
		return sprintf( _n( 'starts in %d day', 'starts in %d days', $days, 'gather-grove-booking' ), $days );
	}

	/** 'Y-m-d' + $days. */
	public static function add_days( string $date, int $days ): string {
		return gmdate( 'Y-m-d', (int) strtotime( $date . ' 00:00:00 UTC ' . ( $days >= 0 ? '+' : '' ) . $days . ' day' ) );
	}

	private static function is_date( string $date ): bool {
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m ) ) {
			return false;
		}
		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}

	/** 'H:i' or 'H:i:s' → 'H:i:s', or null. */
	private static function clock( string $time ): ?string {
		if ( 1 !== preg_match( '/^([01]\d|2[0-3]):([0-5]\d)(?::([0-5]\d))?$/', trim( $time ), $m ) ) {
			return null;
		}
		return sprintf( '%s:%s:%s', $m[1], $m[2], $m[3] ?? '00' );
	}
}
