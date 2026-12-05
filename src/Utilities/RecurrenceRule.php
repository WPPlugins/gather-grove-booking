<?php
/**
 * Immutable value object representing a class recurrence rule.
 *
 * Parses and validates the JSON stored in gg_class_recurrence_rule post meta,
 * then generates the concrete datetime occurrences that SessionGenerator inserts
 * into gg_sessions.
 *
 * JSON format (from CLAUDE.md):
 * {
 *   "freq": "WEEKLY",
 *   "byday": ["TU", "TH"],
 *   "byhour": [9],
 *   "byminute": [0],
 *   "duration_minutes": 60,
 *   "until": null
 * }
 *
 * MONTHLY_BYDAY ("3rd Tuesday of every month", "last Friday of every month")
 * adds one field, named after its RFC 5545 counterpart:
 * {
 *   "freq": "MONTHLY_BYDAY",
 *   "byday": ["TU"],
 *   "bysetpos": 3,          // 1–5, or -1 for "last"
 *   ...
 * }
 *
 * Notes:
 *  - byhour / byminute are stored as single-element arrays in JSON but exposed
 *    as scalar ints here — only one time-of-day per rule is supported.
 *  - All returned DateTimeImmutable objects are in UTC.
 *  - Strict validation is intentional: bad recurrence rules must fail loudly
 *    at parse time, not silently insert wrong sessions.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Utilities;

defined( 'ABSPATH' ) || exit;

final class RecurrenceRule {

	/** Allowed frequency values. */
	private const VALID_FREQS = [ 'DAILY', 'WEEKLY', 'BIWEEKLY', 'MONTHLY', 'MONTHLY_BYDAY', 'ONCE' ];

	/**
	 * Allowed bysetpos values for MONTHLY_BYDAY: the 1st–5th such weekday of
	 * the month, or -1 for the last one. A 5th weekday exists only in some
	 * months; those without it are skipped rather than rolled forward.
	 */
	public const VALID_SETPOS = [ 1, 2, 3, 4, 5, -1 ];

	/** Maps bysetpos to the relative-format word PHP's date parser understands. */
	private const SETPOS_WORDS = [
		1  => 'first',
		2  => 'second',
		3  => 'third',
		4  => 'fourth',
		5  => 'fifth',
		-1 => 'last',
	];

	/** Allowed day abbreviations (RFC 5545 / iCalendar conventions). */
	private const VALID_DAYS = [ 'MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU' ];

	/**
	 * Maps day abbreviations to PHP DateInterval day-of-week integers used
	 * by date arithmetic. Not used directly here but kept for reference.
	 */
	private const DAY_MAP = [
		'MO' => 'Monday',
		'TU' => 'Tuesday',
		'WE' => 'Wednesday',
		'TH' => 'Thursday',
		'FR' => 'Friday',
		'SA' => 'Saturday',
		'SU' => 'Sunday',
	];

	// -------------------------------------------------------------------------
	// Properties
	// -------------------------------------------------------------------------

	/** @var string DAILY | WEEKLY | BIWEEKLY | MONTHLY | MONTHLY_BYDAY | ONCE */
	private string $freq;

	/** @var string[] e.g. ['MO', 'WE', 'FR'] — used for WEEKLY/BIWEEKLY/MONTHLY_BYDAY */
	private array $byday;

	/** @var int|null Ordinal weekday-of-month for MONTHLY_BYDAY (1–5, -1 = last); null otherwise */
	private ?int $bysetpos;

	/** @var int Hour of day (0–23) in the class's location timezone (stored UTC) */
	private int $byhour;

	/** @var int Minute (0, 15, 30, or 45) */
	private int $byminute;

	/** @var int Session length in minutes (15–480) */
	private int $duration_minutes;

	/** @var string|null ISO 8601 date string after which no occurrences are emitted, or null for no limit */
	private ?string $until;

	// -------------------------------------------------------------------------
	// Constructor (private — use from_json())
	// -------------------------------------------------------------------------

	private function __construct(
		string $freq,
		array $byday,
		int $byhour,
		int $byminute,
		int $duration_minutes,
		?string $until,
		?int $bysetpos = null
	) {
		$this->freq             = $freq;
		$this->byday            = $byday;
		$this->byhour           = $byhour;
		$this->byminute         = $byminute;
		$this->duration_minutes = $duration_minutes;
		$this->until            = $until;
		$this->bysetpos         = $bysetpos;
	}

	// -------------------------------------------------------------------------
	// Factory
	// -------------------------------------------------------------------------

	/**
	 * Parses and validates a JSON recurrence rule string.
	 *
	 * @param string $json Raw JSON from post meta.
	 *
	 * @return self
	 *
	 * @throws \InvalidArgumentException If the JSON is malformed or any field fails validation.
	 */
	public static function from_json( string $json ): self {
		$data = json_decode( $json, true );

		if ( ! is_array( $data ) ) {
			throw new \InvalidArgumentException(
				'RecurrenceRule: invalid JSON — could not decode to array.'
			);
		}

		// --- freq -----------------------------------------------------------
		$freq = $data['freq'] ?? null;
		if ( ! is_string( $freq ) || ! in_array( $freq, self::VALID_FREQS, true ) ) {
			throw new \InvalidArgumentException(
				esc_html( sprintf(
					'RecurrenceRule: invalid freq "%s". Must be one of: %s.',
					(string) $freq,
					implode( ', ', self::VALID_FREQS )
				) )
			);
		}

		// --- byday ----------------------------------------------------------
		// Required for WEEKLY/BIWEEKLY/MONTHLY_BYDAY; for DAILY/MONTHLY it may be empty.
		$byday = $data['byday'] ?? [];
		if ( ! is_array( $byday ) ) {
			throw new \InvalidArgumentException( 'RecurrenceRule: byday must be an array.' );
		}
		foreach ( $byday as $day ) {
			if ( ! in_array( $day, self::VALID_DAYS, true ) ) {
				throw new \InvalidArgumentException(
					esc_html( sprintf(
						'RecurrenceRule: invalid byday value "%s". Must be one of: %s.',
						(string) $day,
						implode( ', ', self::VALID_DAYS )
					) )
				);
			}
		}
		if ( in_array( $freq, [ 'WEEKLY', 'BIWEEKLY', 'MONTHLY_BYDAY' ], true ) && empty( $byday ) ) {
			throw new \InvalidArgumentException(
				'RecurrenceRule: byday must not be empty for WEEKLY, BIWEEKLY or MONTHLY_BYDAY frequency.'
			);
		}
		// Deduplicate and re-index.
		$byday = array_values( array_unique( $byday ) );

		// --- bysetpos -------------------------------------------------------
		// Only meaningful for MONTHLY_BYDAY, where it is required. Ignored
		// (and not retained) for every other frequency so a stray key cannot
		// change what an existing MONTHLY/WEEKLY rule generates.
		$bysetpos = null;
		if ( 'MONTHLY_BYDAY' === $freq ) {
			$setpos_raw = $data['bysetpos'] ?? null;
			if ( is_string( $setpos_raw ) && is_numeric( $setpos_raw ) ) {
				$setpos_raw = (int) $setpos_raw;
			}
			if ( ! is_int( $setpos_raw ) || ! in_array( $setpos_raw, self::VALID_SETPOS, true ) ) {
				throw new \InvalidArgumentException(
					esc_html( sprintf(
						'RecurrenceRule: bysetpos "%s" is invalid for MONTHLY_BYDAY. Must be one of: %s.',
						is_scalar( $setpos_raw ) ? (string) $setpos_raw : gettype( $setpos_raw ),
						implode( ', ', self::VALID_SETPOS )
					) )
				);
			}
			$bysetpos = $setpos_raw;
		}

		// --- byhour ---------------------------------------------------------
		// Canonical format is a single-element array, but legacy data may
		// store a bare integer — accept both.
		$byhour_raw = $data['byhour'] ?? null;
		if ( is_int( $byhour_raw ) ) {
			$byhour_raw = [ $byhour_raw ];
		}
		if ( empty( $byhour_raw ) || ! is_array( $byhour_raw ) ) {
			throw new \InvalidArgumentException( 'RecurrenceRule: byhour must be a non-empty array.' );
		}
		$byhour = (int) $byhour_raw[0];
		if ( $byhour < 0 || $byhour > 23 ) {
			throw new \InvalidArgumentException(
				esc_html( sprintf( 'RecurrenceRule: byhour %d is out of range (0–23).', $byhour ) )
			);
		}

		// --- byminute -------------------------------------------------------
		$byminute_raw = $data['byminute'] ?? null;
		if ( is_int( $byminute_raw ) ) {
			$byminute_raw = [ $byminute_raw ];
		}
		if ( empty( $byminute_raw ) || ! is_array( $byminute_raw ) ) {
			throw new \InvalidArgumentException( 'RecurrenceRule: byminute must be a non-empty array.' );
		}
		$byminute = (int) $byminute_raw[0];
		if ( ! in_array( $byminute, [ 0, 15, 30, 45 ], true ) ) {
			throw new \InvalidArgumentException(
				esc_html( sprintf( 'RecurrenceRule: byminute must be 0, 15, 30, or 45, got %d.', $byminute ) )
			);
		}

		// --- duration_minutes -----------------------------------------------
		$duration = isset( $data['duration_minutes'] ) ? (int) $data['duration_minutes'] : 0;
		if ( $duration < 15 || $duration > 480 ) {
			throw new \InvalidArgumentException(
				esc_html( sprintf(
					'RecurrenceRule: duration_minutes %d is out of range (15–480).',
					$duration
				) )
			);
		}

		// --- until ----------------------------------------------------------
		$until = $data['until'] ?? null;
		if ( null !== $until ) {
			if ( ! is_string( $until ) ) {
				throw new \InvalidArgumentException( 'RecurrenceRule: until must be a string or null.' );
			}
			// Validate it is parseable as a date.
			$parsed = \DateTimeImmutable::createFromFormat( 'Y-m-d', $until, new \DateTimeZone( 'UTC' ) );
			if ( false === $parsed ) {
				throw new \InvalidArgumentException(
					esc_html( sprintf( 'RecurrenceRule: until "%s" is not a valid ISO 8601 date (Y-m-d).', $until ) )
				);
			}
		}

		return new self( $freq, $byday, $byhour, $byminute, $duration, $until, $bysetpos );
	}

	// -------------------------------------------------------------------------
	// Occurrence generation
	// -------------------------------------------------------------------------

	/**
	 * Returns every session start time between $from and $until (inclusive).
	 *
	 * All returned DateTimeImmutable objects are in UTC. The caller is
	 * responsible for converting to/from local time if needed.
	 *
	 * `byhour`/`byminute` are interpreted in $timezone_string — i.e. the
	 * studio's local timezone. A class scheduled for "9:00 AM" in
	 * America/Denver yields occurrences at 09:00 Denver time, automatically
	 * tracking DST. Pass 'UTC' to preserve the legacy fixed-UTC behaviour.
	 *
	 * Algorithm by frequency:
	 *  - DAILY:    One occurrence per calendar day at byhour:byminute (local).
	 *  - WEEKLY:   One occurrence per listed byday per week (local).
	 *  - BIWEEKLY: Same as WEEKLY but skips every other week (even ISO-week numbers).
	 *              Week parity is computed relative to a fixed epoch (2024-01-01,
	 *              ISO week 1) so two classes with the same byday but offset
	 *              BIWEEKLY rules land on alternating weeks.
	 *  - MONTHLY:  One occurrence per month on $start_date's calendar day
	 *              (interpreted in the local timezone), at byhour:byminute
	 *              (local). Falls back to $from's local day when no
	 *              $start_date is provided.
	 *  - MONTHLY_BYDAY: One occurrence per month per listed byday, on the
	 *              bysetpos-th such weekday of the month (local calendar;
	 *              -1 = last). Months lacking a 5th such weekday are
	 *              skipped. $start_date is not consulted — the weekday and
	 *              ordinal are carried by the rule itself, so a later
	 *              horizon-extension pass cannot drift the anchor.
	 *
	 * @param \DateTimeImmutable $from            Start of the generation window (inclusive).
	 * @param \DateTimeImmutable $until           End of the generation window (inclusive).
	 * @param string             $start_date      Optional Y-m-d date. ONCE uses it to fix the
	 *                                            single event date; MONTHLY uses it to anchor
	 *                                            the day-of-month. Ignored by DAILY/WEEKLY/
	 *                                            BIWEEKLY.
	 * @param string             $timezone_string PHP timezone identifier interpreting
	 *                                            byhour/byminute. Defaults to 'UTC' for
	 *                                            back-compat with existing callers.
	 * @param string             $biweekly_anchor Optional Y-m-d local date inside an "on"
	 *                                            week of a BIWEEKLY series (the series'
	 *                                            last session, or its start date). On
	 *                                            weeks are counted in whole fortnights
	 *                                            from that week. Empty = counted from the
	 *                                            fixed epoch week of 2024-01-01. Ignored
	 *                                            by every other frequency.
	 *
	 * @return \DateTimeImmutable[] Array of UTC datetimes; may be empty.
	 */
	public function get_occurrences(
		\DateTimeImmutable $from,
		\DateTimeImmutable $until,
		string $start_date = '',
		string $timezone_string = 'UTC',
		string $biweekly_anchor = ''
	): array {
		try {
			$tz = new \DateTimeZone( $timezone_string );
		} catch ( \Exception $e ) {
			$tz = new \DateTimeZone( 'UTC' );
		}

		// Honour the rule's own until date if it is earlier than the caller's $until.
		// Interpret the rule's until date in the local tz so studios see "ends Dec 31"
		// mean end-of-day Dec 31 in their own time, not UTC.
		if ( null !== $this->until ) {
			$rule_until = \DateTimeImmutable::createFromFormat(
				'Y-m-d',
				$this->until,
				$tz
			)->setTime( 23, 59, 59 );

			if ( $rule_until < $until ) {
				$until = $rule_until;
			}
		}

		// Ensure both bounds are in UTC for window comparison.
		$utc   = new \DateTimeZone( 'UTC' );
		$from  = $from->setTimezone( $utc );
		$until = $until->setTimezone( $utc );

		$occurrences = [];

		switch ( $this->freq ) {
			case 'DAILY':
				$occurrences = $this->generate_daily( $from, $until, $tz );
				break;

			case 'WEEKLY':
				$occurrences = $this->generate_weekly( $from, $until, 1, $tz );
				break;

			case 'BIWEEKLY':
				$occurrences = $this->generate_weekly( $from, $until, 2, $tz, $biweekly_anchor );
				break;

			case 'MONTHLY':
				$occurrences = $this->generate_monthly( $from, $until, $tz, $start_date );
				break;

			case 'MONTHLY_BYDAY':
				$occurrences = $this->generate_monthly_byday( $from, $until, $tz );
				break;

			case 'ONCE':
				$occurrences = $this->generate_once( $from, $until, $start_date, $tz );
				break;
		}

		return $occurrences;
	}

	// -------------------------------------------------------------------------
	// Private generation helpers
	// -------------------------------------------------------------------------

	/**
	 * Generates daily occurrences: one per calendar day at byhour:byminute in $tz.
	 *
	 * Cursor walks day-by-day in the local timezone so DST transitions don't
	 * shift class times by an hour twice a year.
	 *
	 * @param \DateTimeImmutable $from  Window start (UTC).
	 * @param \DateTimeImmutable $until Window end (UTC).
	 * @param \DateTimeZone      $tz    Timezone for byhour/byminute.
	 *
	 * @return \DateTimeImmutable[] UTC datetimes.
	 */
	private function generate_daily(
		\DateTimeImmutable $from,
		\DateTimeImmutable $until,
		\DateTimeZone $tz
	): array {
		$occurrences = [];
		$utc         = new \DateTimeZone( 'UTC' );

		// Snap to the first occurrence on or after $from, anchoring the
		// cursor to the local calendar day so byhour applies to local time.
		$from_local = $from->setTimezone( $tz );
		$cursor     = ( new \DateTimeImmutable( $from_local->format( 'Y-m-d' ), $tz ) )
			->setTime( $this->byhour, $this->byminute );

		while ( $cursor <= $until ) {
			if ( $cursor >= $from ) {
				$occurrences[] = $cursor->setTimezone( $utc );
			}
			$cursor = $cursor->modify( '+1 day' );
		}

		return $occurrences;
	}

	/**
	 * The fixed week every un-anchored BIWEEKLY series counts from: the week of
	 * Monday 2024-01-01.
	 */
	public const BIWEEKLY_EPOCH = '2024-01-01';

	/**
	 * Generates weekly (or bi-weekly) occurrences for each day listed in byday.
	 *
	 * For BIWEEKLY the $week_step is 2 and a calendar week is "on" when it is
	 * a whole number of fortnights away from the anchor week: the week of
	 * $biweekly_anchor (the series' own last session or start date), or the
	 * week of BIWEEKLY_EPOCH when the caller has none.
	 *
	 * 🚨 Never decide this from the ISO week NUMBER. It was (parity of
	 * `format('W')`) until the 2026-11 audit (H3): a 53-week year puts two odd
	 * weeks back to back (2026-W53, 2027-W01), so every series got a
	 * three-week gap over New Year 2026/27 and ran on the opposite weeks
	 * afterwards. Fortnights are counted in days between two Mondays, which no
	 * calendar year can break. 2032 is the next 53-week year.
	 *
	 * @param \DateTimeImmutable $from            Window start (UTC).
	 * @param \DateTimeImmutable $until           Window end (UTC).
	 * @param int                $week_step       1 for WEEKLY, 2 for BIWEEKLY.
	 * @param \DateTimeZone      $tz              Timezone for byhour/byminute.
	 * @param string             $biweekly_anchor Y-m-d local date inside an on week, or ''.
	 *
	 * @return \DateTimeImmutable[] UTC datetimes.
	 */
	private function generate_weekly(
		\DateTimeImmutable $from,
		\DateTimeImmutable $until,
		int $week_step,
		\DateTimeZone $tz,
		string $biweekly_anchor = ''
	): array {
		$occurrences = [];
		$utc         = new \DateTimeZone( 'UTC' );

		// Anchor the calendar walk in the local timezone so that "Monday" and
		// the byday list both refer to local-time days, not UTC days.
		$from_local = $from->setTimezone( $tz );
		$week_start = ( new \DateTimeImmutable( $from_local->format( 'Y-m-d' ), $tz ) )
			->modify( 'monday this week' );

		$anchor_monday = 2 === $week_step ? self::week_monday( $biweekly_anchor ) : '';

		$cursor = $week_start;

		while ( $cursor <= $until ) {
			if ( 2 === $week_step && ! self::is_on_week( $cursor->format( 'Y-m-d' ), $anchor_monday ) ) {
				$cursor = $cursor->modify( '+7 days' );
				continue;
			}

			foreach ( $this->byday as $day_abbr ) {
				$day_name   = self::DAY_MAP[ $day_abbr ];
				$occurrence = ( new \DateTimeImmutable(
					$cursor->format( 'Y-m-d' ),
					$tz
				) )->modify( $day_name . ' this week' )
				  ->setTime( $this->byhour, $this->byminute );

				if ( $occurrence >= $from && $occurrence <= $until ) {
					$occurrences[] = $occurrence->setTimezone( $utc );
				}
			}

			$cursor = $cursor->modify( sprintf( '+%d week', $week_step ) );
		}

		usort( $occurrences, static fn( $a, $b ) => $a <=> $b );

		return $occurrences;
	}

	/**
	 * The Monday (Y-m-d) of the week holding a Y-m-d date; the epoch week when
	 * the date is empty or unparseable.
	 *
	 * Pure calendar arithmetic in UTC: a date has the same Monday in every
	 * timezone, so no zone is needed (or wanted — DST must not move it).
	 */
	public static function week_monday( string $date ): string {
		$utc    = new \DateTimeZone( 'UTC' );
		$parsed = '' !== $date ? \DateTimeImmutable::createFromFormat( '!Y-m-d', substr( $date, 0, 10 ), $utc ) : false;
		if ( false === $parsed ) {
			$parsed = new \DateTimeImmutable( self::BIWEEKLY_EPOCH, $utc );
		}
		return $parsed->modify( 'monday this week' )->format( 'Y-m-d' );
	}

	/**
	 * Whether the week starting on $monday is an "on" week of a BIWEEKLY
	 * series anchored on the week starting $anchor_monday (both Y-m-d
	 * Mondays): a whole number of fortnights apart, in either direction.
	 */
	public static function is_on_week( string $monday, string $anchor_monday ): bool {
		$utc  = new \DateTimeZone( 'UTC' );
		$a    = new \DateTimeImmutable( $monday, $utc );
		$b    = new \DateTimeImmutable( $anchor_monday, $utc );
		$days = (int) round( ( $a->getTimestamp() - $b->getTimestamp() ) / 86400 );
		return 0 === ( intdiv( $days, 7 ) % 2 );
	}

	/**
	 * Generates a single occurrence at the specified $start_date and the
	 * rule's byhour/byminute. byday is ignored.
	 *
	 * Returns an empty array when:
	 *  - $start_date is empty or unparseable, or
	 *  - the resulting datetime falls outside the [$from, $until] window.
	 *
	 * @param \DateTimeImmutable $from       Window start (UTC).
	 * @param \DateTimeImmutable $until      Window end (UTC).
	 * @param string             $start_date Y-m-d date for the one-time event.
	 *
	 * @return \DateTimeImmutable[]
	 */
	private function generate_once(
		\DateTimeImmutable $from,
		\DateTimeImmutable $until,
		string $start_date,
		\DateTimeZone $tz
	): array {
		if ( '' === $start_date ) {
			return [];
		}

		$utc    = new \DateTimeZone( 'UTC' );
		$parsed = \DateTimeImmutable::createFromFormat( 'Y-m-d', $start_date, $tz );

		if ( false === $parsed ) {
			return [];
		}

		$occurrence = $parsed->setTime( $this->byhour, $this->byminute );

		if ( $occurrence >= $from && $occurrence <= $until ) {
			return [ $occurrence->setTimezone( $utc ) ];
		}

		return [];
	}

	/**
	 * Generates monthly occurrences on the same day-of-month as the $from date.
	 *
	 * If the target day does not exist in a given month (e.g. 31st in April),
	 * that month is skipped rather than rolling over to the next month.
	 *
	 * @param \DateTimeImmutable $from  Window start (UTC).
	 * @param \DateTimeImmutable $until Window end (UTC).
	 *
	 * @return \DateTimeImmutable[]
	 */
	private function generate_monthly(
		\DateTimeImmutable $from,
		\DateTimeImmutable $until,
		\DateTimeZone $tz,
		string $start_date = ''
	): array {
		$occurrences = [];
		$utc         = new \DateTimeZone( 'UTC' );

		// Anchor the day-of-month and month-walk in the local timezone so a
		// class scheduled for the 5th @ 9 AM stays on the 5th locally rather
		// than potentially slipping to the 4th when UTC and local diverge.
		$from_local = $from->setTimezone( $tz );

		// Anchor day-of-month on the block's start_date, interpreted as a
		// LOCAL calendar date. Deriving it from $from is wrong twice over:
		// SessionGenerator parses start_date as UTC midnight, so west-of-UTC
		// studios see the local day slip one back ("the 29th" anchors on the
		// 28th); and on later horizon-extension passes $from is derived from
		// MAX(start_datetime), letting the anchor drift month to month. The
		// $from fallback only remains for rules with no start_date at all.
		$anchor = '' !== $start_date
			? \DateTimeImmutable::createFromFormat( 'Y-m-d', $start_date, $tz )
			: false;

		$target_day   = false !== $anchor
			? (int) $anchor->format( 'j' )
			: (int) $from_local->format( 'j' );
		$cursor_month = new \DateTimeImmutable( $from_local->format( 'Y-m-01' ), $tz );

		while ( $cursor_month <= $until ) {
			$days_in_month = (int) $cursor_month->format( 't' );

			if ( $target_day <= $days_in_month ) {
				$occurrence = $cursor_month
					->setDate(
						(int) $cursor_month->format( 'Y' ),
						(int) $cursor_month->format( 'n' ),
						$target_day
					)
					->setTime( $this->byhour, $this->byminute );

				if ( $occurrence >= $from && $occurrence <= $until ) {
					$occurrences[] = $occurrence->setTimezone( $utc );
				}
			}

			$cursor_month = $cursor_month->modify( '+1 month' );
		}

		return $occurrences;
	}

	/**
	 * Generates "Nth weekday of the month" occurrences, e.g. the 3rd Tuesday
	 * or the last Friday, one per listed byday per month.
	 *
	 * The month walk and the weekday lookup are both done in the local
	 * timezone, exactly as generate_monthly() does, so a class at 6 PM local
	 * stays at 6 PM local across DST and never slips a calendar day for
	 * studios west of UTC (the $from handed in by SessionGenerator is UTC
	 * midnight of the block's start_date, which is still the previous
	 * evening locally).
	 *
	 * PHP's "fifth tuesday of 2026-06" rolls into the following month when
	 * the month has only four Tuesdays; such results are detected by
	 * comparing the resolved month to the cursor month and dropped, so the
	 * month is skipped rather than producing a stray occurrence.
	 *
	 * @param \DateTimeImmutable $from  Window start (UTC).
	 * @param \DateTimeImmutable $until Window end (UTC).
	 * @param \DateTimeZone      $tz    Timezone for the calendar walk and byhour/byminute.
	 *
	 * @return \DateTimeImmutable[] UTC datetimes, sorted ascending.
	 */
	private function generate_monthly_byday(
		\DateTimeImmutable $from,
		\DateTimeImmutable $until,
		\DateTimeZone $tz
	): array {
		$occurrences = [];
		$utc         = new \DateTimeZone( 'UTC' );

		if ( null === $this->bysetpos || ! isset( self::SETPOS_WORDS[ $this->bysetpos ] ) ) {
			return [];
		}
		$ordinal_word = self::SETPOS_WORDS[ $this->bysetpos ];

		$from_local   = $from->setTimezone( $tz );
		$cursor_month = new \DateTimeImmutable( $from_local->format( 'Y-m-01' ), $tz );

		while ( $cursor_month <= $until ) {
			$month_key = $cursor_month->format( 'Y-m' );

			foreach ( $this->byday as $day_abbr ) {
				$day_name = self::DAY_MAP[ $day_abbr ];

				// "third tuesday of 2026-09" — resolved in $tz at 00:00 local.
				$occurrence = new \DateTimeImmutable(
					sprintf( '%s %s of %s', $ordinal_word, $day_name, $month_key ),
					$tz
				);

				// A 5th weekday that does not exist rolls into next month;
				// skip this month rather than emitting on the wrong one.
				if ( $occurrence->format( 'Y-m' ) !== $month_key ) {
					continue;
				}

				$occurrence = $occurrence->setTime( $this->byhour, $this->byminute );

				if ( $occurrence >= $from && $occurrence <= $until ) {
					$occurrences[] = $occurrence->setTimezone( $utc );
				}
			}

			$cursor_month = $cursor_month->modify( '+1 month' );
		}

		usort( $occurrences, static fn( $a, $b ) => $a <=> $b );

		return $occurrences;
	}

	// -------------------------------------------------------------------------
	// Getters
	// -------------------------------------------------------------------------

	/** @return string DAILY | WEEKLY | BIWEEKLY | MONTHLY | MONTHLY_BYDAY | ONCE */
	public function get_freq(): string {
		return $this->freq;
	}

	/** @return int|null Ordinal weekday-of-month (1–5, -1 = last) for MONTHLY_BYDAY; null otherwise */
	public function get_bysetpos(): ?int {
		return $this->bysetpos;
	}

	/** @return int Session length in minutes (15–480) */
	public function get_duration_minutes(): int {
		return $this->duration_minutes;
	}
}
