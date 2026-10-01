<?php
/**
 * How a member is allowed to pay for a membership — cadence and collection.
 *
 * The full contract (the two axes, the cadence maths, collection) lives on
 * the class docblock below — kept there so the ABSPATH guard sits inside
 * the first 50 lines, which is as far as Plugin Check's direct-file-access
 * scan reads (wp.org Round 8).
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Two independent axes, one question:
 *
 *   CADENCE     — how often they are billed (monthly, every two weeks, …).
 *   COLLECTION  — whether the card on file is charged automatically, or
 *                 Stripe emails them an invoice they pay by hand.
 *
 * The read side of the `gg_package_cadence_options` /
 * `gg_package_allow_invoice` meta, and the single place that answers "what
 * may this member choose, what does that cost, and what does Stripe need?"
 * Everything — the checkout, the portal's change-how-you-pay control, the
 * staff activation screen — goes through here, so no two surfaces can
 * disagree about what is on offer or what it costs.
 *
 * ── The cadence maths, which is the part worth getting right ──
 *
 * Splitting a monthly rate in half and billing it fortnightly is the
 * intuitive move and it is wrong: there are 26 two-week periods in a year,
 * not 24, so a family paying "half" every two weeks pays thirteen months of
 * rent a year. A studio doing that to its own members by accident is a bad
 * outcome — the members who choose fortnightly are usually the ones matching
 * payments to a fortnightly paycheque, which is to say the ones who can
 * least afford a silent 8.3% surcharge.
 *
 * So the annual total is the invariant. Every cadence is priced by
 * normalising the package's own rate to a year and dividing by the number of
 * periods in that year. A $650/month membership is $300.00 every two weeks,
 * and twelve months of one costs the same as a year of the other.
 *
 * ── Collection ──
 *
 * `send_invoice` is not a lesser autopay. It is the only path that works for
 * a member with no card on file at all: Stripe requires a payment method to
 * charge automatically, so before this existed a studio could not activate a
 * membership for someone who had paid by cheque, or who simply does not want
 * a card stored. That is a real population, and the answer is not to make
 * them store a card.
 *
 * Inert by default: a package that opts into nothing offers exactly its own
 * configured interval and automatic collection, which is what every existing
 * membership already does.
 */
final class BillingOptions {

	/** Package meta: JSON list of extra cadences the member may choose. */
	public const META_CADENCES = 'gg_package_cadence_options';

	/** Package meta: '1' when the member may choose to be invoiced. */
	public const META_ALLOW_INVOICE = 'gg_package_allow_invoice';

	/** Package meta: how long an emailed invoice may go unpaid. */
	public const META_DAYS_UNTIL_DUE = 'gg_package_invoice_days_until_due';

	/** Stripe's two collection methods, named as Stripe names them. */
	public const COLLECT_AUTOMATIC = 'charge_automatically';
	public const COLLECT_INVOICE   = 'send_invoice';

	/** Default window a member has to pay an emailed invoice. */
	public const DEFAULT_DAYS_UNTIL_DUE = 14;

	/**
	 * Every cadence the system understands, and how many fall in a year.
	 *
	 * The year lengths are exact by definition rather than by calendar —
	 * 26 fortnights, not 26.089 — because the point is a stable published
	 * price, not an actuarial one. Stripe bills on the same rhythm.
	 */
	private const PERIODS_PER_YEAR = [
		'week'    => 52.0,
		'biweek'  => 26.0,
		'month'   => 12.0,
		'quarter' => 4.0,
		'year'    => 1.0,
	];

	/** How each cadence maps onto a Stripe recurring price. */
	private const STRIPE_INTERVAL = [
		'week'    => [ 'week', 1 ],
		'biweek'  => [ 'week', 2 ],
		'month'   => [ 'month', 1 ],
		'quarter' => [ 'month', 3 ],
		'year'    => [ 'year', 1 ],
	];

	// -----------------------------------------------------------------------
	// Cadence
	// -----------------------------------------------------------------------

	public static function is_known_cadence( string $cadence ): bool {
		return isset( self::PERIODS_PER_YEAR[ $cadence ] );
	}

	/**
	 * The cadence a package bills at by default — its own configured
	 * interval, expressed as one of our keys.
	 *
	 * `gg_package_billing_interval` + `_count` is the existing storage and
	 * stays authoritative. A count that has no cadence key (billing every
	 * 5 months, say) has no fortnightly equivalent to offer, so it resolves
	 * to itself and the member simply gets no choice — better than
	 * inventing a price for a rhythm nobody asked for.
	 */
	public static function base_cadence( int $package_id ): string {
		$interval = (string) get_post_meta( $package_id, 'gg_package_billing_interval', true ) ?: 'month';
		$count    = absint( get_post_meta( $package_id, 'gg_package_billing_interval_count', true ) ) ?: 1;

		if ( 'week' === $interval && 2 === $count ) {
			return 'biweek';
		}
		if ( 1 === $count && isset( self::PERIODS_PER_YEAR[ $interval ] ) ) {
			return $interval;
		}

		// Anything else (every 3 weeks, every 2 years) is a bespoke rhythm we
		// price but do not offer alternatives to.
		return $interval;
	}

	/**
	 * The cadences this member may actually pick, base first.
	 *
	 * @return string[]
	 */
	public static function cadences_for( int $package_id ): array {
		$base  = self::base_cadence( $package_id );
		$out   = [ $base ];
		$extra = json_decode( (string) get_post_meta( $package_id, self::META_CADENCES, true ), true );

		if ( is_array( $extra ) ) {
			foreach ( $extra as $cadence ) {
				$cadence = (string) $cadence;
				if ( self::is_known_cadence( $cadence ) && ! in_array( $cadence, $out, true ) ) {
					$out[] = $cadence;
				}
			}
		}

		return $out;
	}

	public static function offers_a_cadence_choice( int $package_id ): bool {
		return count( self::cadences_for( $package_id ) ) > 1;
	}

	/**
	 * Re-prices an amount from one cadence onto another, holding the annual
	 * total constant.
	 *
	 * Rounds to the cent. Rounding is absorbed per payment rather than
	 * reconciled at year end — a member paying $300.00 fortnightly against a
	 * $650.00 monthly rate is within a cent of the year either way, and a
	 * true-up line on someone's last invoice of the year would cost far more
	 * in confusion than it recovers.
	 */
	public static function convert( float $amount, string $from, string $to ): float {
		if ( $amount <= 0.0 || $from === $to ) {
			return round( $amount, 2 );
		}

		$from_periods = self::PERIODS_PER_YEAR[ $from ] ?? null;
		$to_periods   = self::PERIODS_PER_YEAR[ $to ] ?? null;

		// An unrecognised cadence must never silently re-price anything.
		if ( null === $from_periods || null === $to_periods ) {
			return round( $amount, 2 );
		}

		return round( $amount * $from_periods / $to_periods, 2 );
	}

	/**
	 * What this member pays per period, given the package's own rate and the
	 * cadence they chose.
	 *
	 * `$base_amount` is the already-resolved rate for the package's OWN
	 * cadence — a sliding-scale member's agreed amount, or the package price.
	 */
	public static function amount_for( int $package_id, float $base_amount, string $cadence ): float {
		return self::convert( $base_amount, self::base_cadence( $package_id ), $cadence );
	}

	/**
	 * The Stripe recurring interval for a cadence.
	 *
	 * @return array{interval: string, interval_count: int}
	 */
	public static function stripe_interval( string $cadence ): array {
		$map = self::STRIPE_INTERVAL[ $cadence ] ?? null;

		if ( null === $map ) {
			// Fall back to the raw value with a count of 1. Callers pass a
			// validated cadence; this only guards a hand-written call.
			return [ 'interval' => $cadence, 'interval_count' => 1 ];
		}

		return [ 'interval' => $map[0], 'interval_count' => $map[1] ];
	}

	/**
	 * Member-facing name for a cadence — "every 2 weeks", not "biweek".
	 *
	 * "Biweekly" is deliberately avoided in member-facing copy: in ordinary
	 * English it means both twice a week and every two weeks, and a member
	 * reading it on a payment screen has no way to tell which they signed up
	 * for.
	 */
	public static function cadence_label( string $cadence ): string {
		switch ( $cadence ) {
			case 'week':
				return __( 'Weekly', 'gather-grove-booking' );
			case 'biweek':
				return __( 'Every 2 weeks', 'gather-grove-booking' );
			case 'month':
				return __( 'Monthly', 'gather-grove-booking' );
			case 'quarter':
				return __( 'Every 3 months', 'gather-grove-booking' );
			case 'year':
				return __( 'Yearly', 'gather-grove-booking' );
			default:
				return ucfirst( $cadence );
		}
	}

	/** The "/month" style suffix that follows a price. */
	public static function cadence_suffix( string $cadence ): string {
		switch ( $cadence ) {
			case 'week':
				return __( '/week', 'gather-grove-booking' );
			case 'biweek':
				return __( ' every 2 weeks', 'gather-grove-booking' );
			case 'month':
				return __( '/month', 'gather-grove-booking' );
			case 'quarter':
				return __( '/quarter', 'gather-grove-booking' );
			case 'year':
				return __( '/year', 'gather-grove-booking' );
			default:
				return '/' . $cadence;
		}
	}

	// -----------------------------------------------------------------------
	// Collection
	// -----------------------------------------------------------------------

	public static function allows_invoice( int $package_id ): bool {
		return '1' === (string) get_post_meta( $package_id, self::META_ALLOW_INVOICE, true );
	}

	/**
	 * The collection methods this member may pick, automatic first.
	 *
	 * @return string[]
	 */
	public static function collection_methods_for( int $package_id ): array {
		$out = [ self::COLLECT_AUTOMATIC ];

		if ( self::allows_invoice( $package_id ) ) {
			$out[] = self::COLLECT_INVOICE;
		}

		return $out;
	}

	/**
	 * Whether Stripe needs a payment method to create this subscription.
	 *
	 * This is the whole reason the invoice option unblocks anything: an
	 * automatic subscription cannot exist without a card, an invoiced one
	 * can.
	 */
	public static function requires_payment_method( string $collection_method ): bool {
		return self::COLLECT_INVOICE !== $collection_method;
	}

	/**
	 * How many days a member has to pay an emailed invoice.
	 *
	 * With a due day (DueDay) the invoice is issued on the day it is due, so
	 * the answer is 0 — "due on the 1st" means the 1st, not a fortnight
	 * later. Callers that know the Stripe interval pass it; without one the
	 * package's own setting stands.
	 */
	public static function days_until_due( int $package_id, string $stripe_interval = '' ): int {
		if ( '' !== $stripe_interval && DueDay::applies( $package_id, $stripe_interval ) ) {
			return 0;
		}

		$raw = get_post_meta( $package_id, self::META_DAYS_UNTIL_DUE, true );

		if ( '' === (string) $raw ) {
			return self::DEFAULT_DAYS_UNTIL_DUE;
		}

		return max( 1, absint( $raw ) );
	}

	public static function collection_label( string $method ): string {
		return self::COLLECT_INVOICE === $method
			? __( 'Send me an invoice', 'gather-grove-booking' )
			: __( 'Charge my card automatically', 'gather-grove-booking' );
	}

	// -----------------------------------------------------------------------
	// Validation
	// -----------------------------------------------------------------------

	/**
	 * Resolves a requested cadence + collection to what this package actually
	 * offers.
	 *
	 * Never rejects: an unavailable or unknown choice falls back to the
	 * package's default. A member cannot talk a package into a rhythm the
	 * studio did not offer, and a stale form does not become an error.
	 *
	 * @return array{cadence: string, collection_method: string}
	 */
	public static function resolve( int $package_id, string $cadence = '', string $collection_method = '' ): array {
		$cadences = self::cadences_for( $package_id );
		$methods  = self::collection_methods_for( $package_id );

		return [
			'cadence'           => in_array( $cadence, $cadences, true ) ? $cadence : $cadences[0],
			'collection_method' => in_array( $collection_method, $methods, true ) ? $collection_method : $methods[0],
		];
	}
}
