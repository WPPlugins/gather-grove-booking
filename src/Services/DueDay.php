<?php
/**
 * Tuition-style billing: "membership fees are due on the 1st".
 *
 * The contract lives on the class docblock below — kept there so the ABSPATH
 * guard sits inside the first 50 lines (Plugin Check's direct-file-access
 * scan, wp.org Round 8).
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

/**
 * One package setting, off by default (docs/tuition-billing-spec.md §3): the
 * day of the month a membership is due, 1–28. Empty = off, and the package
 * bills exactly as it always has — on the anniversary of signing up.
 *
 * With a due day set, every member of the package is billed ON that day,
 * however they pay:
 *
 *   - Autopay is charged on the due day.
 *   - An invoice is issued on the due day and due the same day
 *     (`days_until_due = 0`).
 *
 * ── Why the invoice is not sent a week early ──
 *
 * "Invoice 7 days before the due date" cannot be a Stripe invoice. Stripe
 * renews on one fixed day of the month and months differ in length, so a
 * fixed invoice day is 7 days before the 1st in some months and 5 or 8 in
 * others. The week's notice is Booking's own email instead, sent exactly N
 * days before each due date with a pay link that pays ahead into the
 * customer's Stripe credit (spec §7). The invoice on the due day then
 * arrives already paid. That part ships in a later step; this class only
 * pins the day.
 *
 * ── Scope ──
 *
 * Month-based billing only (monthly, quarterly). A weekly or fortnightly
 * rhythm has no "day of the month" to be due on, so the setting is inert
 * there.
 *
 * Every date is local noon in the SITE's timezone, so a DST change or a UTC
 * display can never move a due date to the neighbouring day.
 */
final class DueDay {

	/** Package meta: the day of the month membership fees are due, 1–28. '' = off. */
	public const META = 'gg_package_invoice_due_day';

	public const MAX_DAY = 28;

	/** Local hour every computed date sits on. See the class docblock. */
	private const LOCAL_HOUR = 12;

	/** The configured due day, or 0 when the package does not use one. */
	public static function for_package( int $package_id ): int {
		return self::sanitize( (string) get_post_meta( $package_id, self::META, true ) );
	}

	/** A stored or submitted value as a due day, or 0 for "off". */
	public static function sanitize( string $raw ): int {
		$raw = trim( $raw );

		if ( '' === $raw || ! ctype_digit( $raw ) ) {
			return 0;
		}

		$day = (int) $raw;

		return ( $day >= 1 && $day <= self::MAX_DAY ) ? $day : 0;
	}

	/**
	 * Whether a due day governs a subscription at this Stripe interval.
	 *
	 * @param string $stripe_interval The Stripe recurring interval ('month', 'week', …).
	 */
	public static function applies( int $package_id, string $stripe_interval ): bool {
		return self::for_package( $package_id ) > 0 && 'month' === $stripe_interval;
	}

	/**
	 * The first due date strictly after `$after`, as a Unix timestamp: the
	 * billing anchor a new subscription trials to.
	 *
	 * @param int $after Callers pass at least `now + 1 day`, because Stripe
	 *                   rejects a trial_end too close to now.
	 */
	public static function next_due_date( int $due_day, int $after, \DateTimeZone $tz ): int {
		$month = ( new \DateTimeImmutable( '@' . $after ) )->setTimezone( $tz )->modify( 'first day of this month' );

		$candidate = self::on_day( $month, $due_day, $tz );
		if ( $candidate > $after ) {
			return $candidate;
		}

		// One month on is always later: the due day is at most the 28th, so
		// it exists in every month.
		return self::on_day( $month->modify( '+1 month' ), $due_day, $tz );
	}

	/**
	 * The sentence a member reads, or '' when the package has no due day.
	 *
	 * Deliberately says nothing about an early notice or a pay link — that
	 * promise is made only once the notice ships.
	 */
	public static function describe( int $due_day, string $collection_method ): string {
		if ( 0 === $due_day ) {
			return '';
		}

		return BillingOptions::COLLECT_INVOICE === $collection_method
			? sprintf(
				/* translators: %s: ordinal day of the month, e.g. "1st" */
				__( 'Due on the %s of each month.', 'gather-grove-booking' ),
				self::ordinal( $due_day )
			)
			: sprintf(
				/* translators: %s: ordinal day of the month, e.g. "1st" */
				__( 'Charged on the %s of each month.', 'gather-grove-booking' ),
				self::ordinal( $due_day )
			);
	}

	/** 1st, 2nd, 3rd, 4th … 11th, 12th, 13th … 21st, 22nd, 23rd … 28th. */
	public static function ordinal( int $n ): string {
		$suffix = 'th';

		if ( $n % 100 < 11 || $n % 100 > 13 ) {
			$suffix = [ 1 => 'st', 2 => 'nd', 3 => 'rd' ][ $n % 10 ] ?? 'th';
		}

		return $n . $suffix;
	}

	/** Local noon on `$day` of the month `$month` falls in. */
	private static function on_day( \DateTimeImmutable $month, int $day, \DateTimeZone $tz ): int {
		return ( new \DateTimeImmutable( 'now', $tz ) )
			->setDate( (int) $month->format( 'Y' ), (int) $month->format( 'n' ), $day )
			->setTime( self::LOCAL_HOUR, 0 )
			->getTimestamp();
	}
}
