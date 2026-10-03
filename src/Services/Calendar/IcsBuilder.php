<?php
/**
 * RFC 5545 iCalendar builder — the single source of .ics output for the
 * plugin (confirmation-email invites + the per-instructor subscribe feed).
 *
 * Deliberately dependency-light: events come in as plain arrays carrying
 * UTC DB-format datetimes ('Y-m-d H:i:s', rule 5) and everything else as
 * pre-resolved strings, so the builder is unit-testable without WordPress.
 * The only WP touchpoint is DateTimeHelper::from_db() (rule 5 — datetime
 * parsing stays in DateTimeHelper).
 *
 * Output contract (per RFC 5545):
 *   - CRLF line endings, physical lines folded at 75 octets (multibyte-safe:
 *     folding never splits a UTF-8 sequence).
 *   - TEXT values escaped: backslash, semicolon, comma, and newline.
 *   - DTSTART/DTEND/DTSTAMP in UTC basic format (…Z) — no VTIMEZONE needed.
 *   - Stable UIDs are the caller's job (booking-{id}@{host} for per-booking
 *     invites, session-{id}@{host} for feed rows) so calendar clients can
 *     de-duplicate/update instead of stacking copies.
 *
 * METHOD:
 *   - Everything Booking serves today is METHOD:PUBLISH: the tokenized
 *     invite downloads linked from confirmation emails (BookingInvite,
 *     EnrollmentInvite — links, not attachments, since 1.70.0) and the
 *     instructor subscribe feed. ORGANIZER is the studio's configured
 *     from-address.
 *   - METHOD:REQUEST with ATTENDEE is still supported (and unit-tested) for
 *     a caller that sends a real invitation; nothing does at present.
 *
 * @package GatherGrove\Booking\Services\Calendar
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services\Calendar;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Utilities\DateTimeHelper;

final class IcsBuilder {

	/** RFC 5545 PRODID for every calendar object this plugin emits. */
	public const PRODID = '-//Gather Grove//Booking//EN';

	/** Maximum physical line length in octets before folding (RFC 5545 §3.1). */
	private const FOLD_OCTETS = 75;

	/**
	 * Builds a complete VCALENDAR document.
	 *
	 * @param array<int, array<string, mixed>> $events One entry per VEVENT:
	 *     - uid         string  Stable unique id (required).
	 *     - start       string  UTC 'Y-m-d H:i:s' (required).
	 *     - end         string  UTC 'Y-m-d H:i:s' (required).
	 *     - summary     string  Event title.
	 *     - location    string  Optional. Physical location or join URL.
	 *     - description string  Optional. Human details (may contain "\n").
	 *     - url         string  Optional. URL property (join link etc.).
	 *     - dtstamp     string  Optional UTC 'Y-m-d H:i:s' override; defaults
	 *                           to now. Pass a fixed value for reproducibility.
	 * @param array<string, mixed> $options
	 *     - method    string  'PUBLISH' (default) or 'REQUEST'.
	 *     - calname   string  Optional X-WR-CALNAME (subscribe-feed title).
	 *     - organizer array{name?: string, email: string}  Optional; emitted
	 *                 on each VEVENT (required by clients for METHOD:REQUEST).
	 *     - attendee  array{name?: string, email: string}  Optional; emitted
	 *                 on each VEVENT with RSVP=FALSE (we don't process replies).
	 *
	 * @return string The .ics document (CRLF line endings, trailing CRLF).
	 */
	public static function build( array $events, array $options = [] ): string {
		$method = strtoupper( (string) ( $options['method'] ?? 'PUBLISH' ) );
		if ( ! in_array( $method, [ 'PUBLISH', 'REQUEST' ], true ) ) {
			$method = 'PUBLISH';
		}

		$lines = [
			'BEGIN:VCALENDAR',
			'PRODID:' . self::PRODID,
			'VERSION:2.0',
			'CALSCALE:GREGORIAN',
			'METHOD:' . $method,
		];

		$calname = (string) ( $options['calname'] ?? '' );
		if ( '' !== $calname ) {
			$lines[] = 'X-WR-CALNAME:' . self::escape_text( $calname );
		}

		foreach ( $events as $event ) {
			foreach ( self::vevent_lines( (array) $event, $options ) as $line ) {
				$lines[] = $line;
			}
		}

		$lines[] = 'END:VCALENDAR';

		$out = '';
		foreach ( $lines as $line ) {
			$out .= self::fold( $line ) . "\r\n";
		}

		return $out;
	}

	/**
	 * Escapes a TEXT property value per RFC 5545 §3.3.11.
	 *
	 * Backslash first (so the escapes below aren't double-escaped), then
	 * semicolon and comma; CRLF/CR/LF all collapse to the literal "\n".
	 */
	public static function escape_text( string $text ): string {
		$text = str_replace( '\\', '\\\\', $text );
		$text = str_replace( [ ';', ',' ], [ '\\;', '\\,' ], $text );
		$text = str_replace( [ "\r\n", "\r", "\n" ], '\\n', $text );

		return $text;
	}

	/**
	 * Folds one logical line into physical lines of at most 75 octets,
	 * continuation lines prefixed with a single space (RFC 5545 §3.1).
	 *
	 * Folding operates on octets but never splits a multibyte UTF-8
	 * character — each character moves to the continuation line whole.
	 */
	public static function fold( string $line ): string {
		if ( strlen( $line ) <= self::FOLD_OCTETS ) {
			return $line;
		}

		$chars   = preg_split( '//u', $line, -1, PREG_SPLIT_NO_EMPTY );
		if ( false === $chars ) {
			// Not valid UTF-8 — fall back to a plain octet split.
			$chars = str_split( $line );
		}

		$out     = '';
		$current = '';
		foreach ( $chars as $char ) {
			if ( strlen( $current ) + strlen( $char ) > self::FOLD_OCTETS ) {
				$out    .= $current . "\r\n";
				$current = ' ';
			}
			$current .= $char;
		}

		return $out . $current;
	}

	/**
	 * Converts a UTC DB datetime ('Y-m-d H:i:s') to iCalendar UTC basic
	 * format ('Ymd\THis\Z').
	 *
	 * @throws \RuntimeException When the input doesn't parse (from_db).
	 */
	public static function utc_basic( string $db_datetime ): string {
		return DateTimeHelper::from_db( $db_datetime )->format( 'Ymd\THis\Z' );
	}

	// -------------------------------------------------------------------------
	// Private
	// -------------------------------------------------------------------------

	/**
	 * Builds the unfolded logical lines for one VEVENT. Events with a
	 * missing uid/start/end (or an unparseable datetime) are skipped —
	 * a partial calendar beats a fatal in a notification path.
	 *
	 * @param array<string, mixed> $event
	 * @param array<string, mixed> $options
	 * @return string[]
	 */
	private static function vevent_lines( array $event, array $options ): array {
		$uid   = (string) ( $event['uid'] ?? '' );
		$start = (string) ( $event['start'] ?? '' );
		$end   = (string) ( $event['end'] ?? '' );

		if ( '' === $uid || '' === $start || '' === $end ) {
			return [];
		}

		try {
			$dtstart = self::utc_basic( $start );
			$dtend   = self::utc_basic( $end );
			$stamp   = (string) ( $event['dtstamp'] ?? '' );
			$dtstamp = '' !== $stamp ? self::utc_basic( $stamp ) : gmdate( 'Ymd\THis\Z' );
		} catch ( \Throwable ) {
			return [];
		}

		$lines = [
			'BEGIN:VEVENT',
			'UID:' . self::escape_text( $uid ),
			'DTSTAMP:' . $dtstamp,
			'DTSTART:' . $dtstart,
			'DTEND:' . $dtend,
			'SUMMARY:' . self::escape_text( (string) ( $event['summary'] ?? '' ) ),
		];

		$location = (string) ( $event['location'] ?? '' );
		if ( '' !== $location ) {
			$lines[] = 'LOCATION:' . self::escape_text( $location );
		}

		$description = (string) ( $event['description'] ?? '' );
		if ( '' !== $description ) {
			$lines[] = 'DESCRIPTION:' . self::escape_text( $description );
		}

		$url = (string) ( $event['url'] ?? '' );
		if ( '' !== $url ) {
			// URI value type — not TEXT-escaped; just keep it single-line.
			$lines[] = 'URL:' . str_replace( [ "\r", "\n" ], '', $url );
		}

		$organizer = self::person( $options['organizer'] ?? null );
		if ( null !== $organizer ) {
			$lines[] = 'ORGANIZER' . self::cn_param( $organizer['name'] ) . ':mailto:' . $organizer['email'];
		}

		$attendee = self::person( $options['attendee'] ?? null );
		if ( null !== $attendee ) {
			$lines[] = 'ATTENDEE;ROLE=REQ-PARTICIPANT;PARTSTAT=NEEDS-ACTION;RSVP=FALSE'
				. self::cn_param( $attendee['name'] )
				. ':mailto:' . $attendee['email'];
		}

		// STATUS / SEQUENCE let a calendar replace an event it already has
		// (same UID): a moved booking re-downloads with a higher SEQUENCE, a
		// cancelled one as STATUS:CANCELLED (appointments-parity §5.3).
		$status  = strtoupper( (string) ( $event['status'] ?? 'CONFIRMED' ) );
		$lines[] = 'STATUS:' . ( in_array( $status, [ 'CONFIRMED', 'CANCELLED', 'TENTATIVE' ], true ) ? $status : 'CONFIRMED' );
		$lines[] = 'SEQUENCE:' . max( 0, (int) ( $event['sequence'] ?? 0 ) );
		$lines[] = 'END:VEVENT';

		return $lines;
	}

	/**
	 * Normalizes an organizer/attendee option to {name, email}, or null
	 * when there's no usable email address.
	 *
	 * @param mixed $raw
	 * @return array{name: string, email: string}|null
	 */
	private static function person( mixed $raw ): ?array {
		if ( ! is_array( $raw ) ) {
			return null;
		}

		$email = trim( (string) ( $raw['email'] ?? '' ) );
		if ( '' === $email || false === strpos( $email, '@' ) ) {
			return null;
		}

		return [
			'name'  => trim( (string) ( $raw['name'] ?? '' ) ),
			'email' => str_replace( [ "\r", "\n" ], '', $email ),
		];
	}

	/**
	 * Builds a ";CN=…" parameter (empty string when no name). Param values
	 * containing a colon, semicolon, or comma are double-quoted per
	 * RFC 5545 §3.2; embedded double quotes are dropped (not representable).
	 */
	private static function cn_param( string $name ): string {
		if ( '' === $name ) {
			return '';
		}

		$name = str_replace( [ '"', "\r", "\n" ], '', $name );
		if ( 1 === preg_match( '/[:;,]/', $name ) ) {
			$name = '"' . $name . '"';
		}

		return ';CN=' . $name;
	}
}
