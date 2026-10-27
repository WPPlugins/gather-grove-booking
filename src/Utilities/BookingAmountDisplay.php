<?php
/**
 * Amount-column rendering for booking lists.
 *
 * Enrollment-mode bookings store the payment on the parent enrollment row,
 * so every child session booking carries amount_paid = 0.00
 * (EnrollmentService::create_enrollment). Rendering that raw reads as a
 * misleading "$0.00" (free/unpaid) in the admin booking lists even though the
 * course was paid for. This helper renders those rows as "Included" and
 * surfaces the enrollment's actual payment + session count inline, so the
 * course revenue is visible alongside its sessions.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Utilities;

use GatherGrove\Booking\Models\DbTables;

defined( 'ABSPATH' ) || exit;

final class BookingAmountDisplay {

	/**
	 * Per-request cache of client_package_id => [ type, title ] so a booking
	 * list with many membership/pack rows resolves each package once.
	 *
	 * @var array<int, array{0:string, 1:string}>
	 */
	private static $package_cache = [];

	/**
	 * Allowed HTML for wp_kses() when echoing the returned cell markup.
	 *
	 * @var array<string, array<string, array>>
	 */
	public const ALLOWED_HTML = [
		'span' => [
			'class' => [],
		],
	];

	/**
	 * Renders the Amount cell for an enrollment session booking, or returns
	 * null when the row is not an enrollment booking so callers fall back to
	 * their normal amount rendering (e.g. deposit-balance display).
	 *
	 * The row should carry `enrollment_price` and `enrollment_sessions`
	 * (added via a LEFT JOIN on the enrollments table). Both are optional —
	 * without them the cell still reads "Included" rather than "$0.00".
	 *
	 * @param object $row      Booking row (needs ->booking_type; optionally
	 *                         ->enrollment_price, ->enrollment_sessions).
	 * @param string $currency ISO 4217 currency code.
	 * @return string|null Pre-escaped HTML, or null to defer to the caller.
	 */
	public static function enrollment_cell( object $row, string $currency = 'USD' ): ?string {
		if ( 'enrollment' !== ( $row->booking_type ?? '' ) ) {
			return null;
		}

		$included = '<span class="gg-booking-amount-included">'
			. esc_html__( 'Included', 'gather-grove-booking' )
			. '</span>';

		$price = isset( $row->enrollment_price ) ? (float) $row->enrollment_price : 0.0;
		if ( $price <= 0 ) {
			return $included;
		}

		$sessions = isset( $row->enrollment_sessions ) ? (int) $row->enrollment_sessions : 0;
		$context  = $sessions > 0
			? sprintf(
				/* translators: 1: enrollment total price, 2: number of sessions */
				_n(
					'part of %1$s enrollment (%2$d session)',
					'part of %1$s enrollment (%2$d sessions)',
					$sessions,
					'gather-grove-booking'
				),
				CurrencyHelper::format( $price, $currency ),
				$sessions
			)
			: sprintf(
				/* translators: %s: enrollment total price */
				__( 'part of %s enrollment', 'gather-grove-booking' ),
				CurrencyHelper::format( $price, $currency )
			);

		return $included
			. '<span class="gg-booking-amount-note gg-booking-amount-enrollment-note">'
			. esc_html( $context )
			. '</span>';
	}

	/**
	 * Renders the Amount cell for a named guest seat (Me + Guests), or null
	 * when the row is not a guest child so callers fall back to their normal
	 * rendering. The seat's payment lives on the buyer's parent booking —
	 * "Included" mirrors the enrollment-child treatment.
	 *
	 * @param object $row Booking row (needs ->parent_booking_id).
	 * @return string|null Pre-escaped HTML, or null to defer to the caller.
	 */
	public static function guest_seat_cell( object $row ): ?string {
		$parent_id = isset( $row->parent_booking_id ) ? (int) $row->parent_booking_id : 0;
		if ( $parent_id <= 0 ) {
			return null;
		}
		// A seat ADDED to the booking later (rule 182) carries its own payment
		// (card share, credit, pack session) — show that, not "Included".
		$method = isset( $row->payment_method ) ? (string) $row->payment_method : 'group';
		if ( '' !== $method && 'group' !== $method ) {
			return null;
		}

		return '<span class="gg-booking-amount-included">'
			. esc_html__( 'Included', 'gather-grove-booking' )
			. '</span>'
			. '<span class="gg-booking-amount-note gg-booking-amount-guest-note">'
			. esc_html( sprintf(
				/* translators: %d: parent booking ID */
				__( 'guest seat on booking #%d', 'gather-grove-booking' ),
				$parent_id
			) )
			. '</span>';
	}

	/**
	 * Renders the Amount cell for a booking covered by a membership or class
	 * pack. Those rows carry amount_paid = 0.00 (no money moved at booking —
	 * the prepaid package absorbed it), which renders as a misleading "$0.00"
	 * / "Free". Instead we label it "Membership" or "Class Pack" and surface
	 * the package name inline.
	 *
	 * Returns null when the row is not package-covered so callers fall back to
	 * their normal amount rendering. A row is package-covered when it carries a
	 * non-empty `client_package_id`.
	 *
	 * @param object $row Booking row (needs ->client_package_id).
	 * @return string|null Pre-escaped HTML, or null to defer to the caller.
	 */
	public static function coverage_cell( object $row ): ?string {
		$cpid = isset( $row->client_package_id ) ? (int) $row->client_package_id : 0;
		if ( $cpid <= 0 ) {
			return null;
		}

		[ $type, $title ] = self::resolve_package( $cpid );

		if ( 'membership' === $type ) {
			$label = esc_html__( 'Membership', 'gather-grove-booking' );
		} elseif ( 'service_pack' === $type ) {
			$label = esc_html__( 'Session Pack', 'gather-grove-booking' );
		} else {
			$label = esc_html__( 'Class Pack', 'gather-grove-booking' );
		}

		$out = '<span class="gg-booking-amount-covered">' . $label . '</span>';

		if ( '' !== $title ) {
			$out .= '<span class="gg-booking-amount-note gg-booking-amount-covered-note">'
				. esc_html( $title )
				. '</span>';
		}

		return $out;
	}

	/**
	 * Resolves the Payment badge token for a booking row.
	 *
	 * Bookings covered by a prepaid instrument store payment_status = 'free'
	 * (no money moved at booking time), which renders as a misleading "Free"
	 * even though the client paid via their pack/membership. This maps such
	 * rows to a funding-source token instead, so "Free" only ever means
	 * nothing was owed. Tokens are lowercase slugs the badge renderers turn
	 * into a label (ucwords) + a .gg-badge--{token} CSS class:
	 *
	 *   'pack' | 'membership' | 'credit' | 'paid' | 'free' | 'pending' |
	 *   'refunded' | 'comp' | … (unknown statuses pass through unchanged)
	 *
	 * 'completed' is normalised to 'paid' so every admin page shows the same
	 * word for a settled card charge. Deliberately NOT 'paid' for covered
	 * rows: revenue is recognised at pack purchase, so labelling each
	 * redemption "Paid" would visually double-count against Reports.
	 *
	 * @param object $row Booking row (needs ->payment_status; optionally
	 *                    ->payment_method, ->client_package_id).
	 * @return string Badge token.
	 */
	public static function payment_badge_value( object $row ): string {
		$status = (string) ( $row->payment_status ?? '' );
		$method = (string) ( $row->payment_method ?? '' );

		// Me + Guests: a named guest seat's payment lives on the buyer's
		// parent booking (this row is $0 by design) — 'Paid' would visually
		// double-count and 'Free' would misread as comp.
		if ( 'group' === $method ) {
			return 'guest';
		}

		if ( 'free' === $status ) {
			$cpid = isset( $row->client_package_id ) ? (int) $row->client_package_id : 0;
			if ( $cpid > 0 || 'package' === $method || 'membership' === $method ) {
				$type = $cpid > 0 ? self::resolve_package( $cpid )[0] : '';
				return ( 'membership' === $type || 'membership' === $method ) ? 'membership' : 'pack';
			}
			if ( 'session_credit' === $method ) {
				return 'credit';
			}
		}

		return 'completed' === $status ? 'paid' : $status;
	}

	/**
	 * Clears the per-request package cache. Test seam only — production code
	 * has one cache per request by design.
	 */
	public static function flush_package_cache(): void {
		self::$package_cache = [];
	}

	/**
	 * Warms the package cache for a whole page of rows in ONE statement.
	 *
	 * resolve_package() caches per client_package_id, so a page listing 25
	 * bookings on 25 distinct packs still paid 25 SELECTs + 25 title/meta
	 * reads. Every list surface (Bookings, Attendance, Clients, Dashboard,
	 * the instructor roster) calls this before its row loop; the per-row
	 * readers below then never touch the database.
	 *
	 * @param array<int, mixed> $client_package_ids Row ids in gg_client_packages;
	 *        empties / duplicates / already-cached ids are skipped.
	 */
	public static function prime( array $client_package_ids ): void {
		$ids = [];
		foreach ( $client_package_ids as $id ) {
			$id = (int) $id;
			if ( $id > 0 && ! isset( self::$package_cache[ $id ] ) ) {
				$ids[ $id ] = $id;
			}
		}
		if ( [] === $ids ) {
			return;
		}

		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, package_id FROM %i WHERE FIND_IN_SET( id, %s )",
				DbTables::client_packages(),
				implode( ',', $ids )
			)
		);

		$package_by_row = [];
		foreach ( (array) $rows as $row ) {
			$package_by_row[ (int) $row->id ] = (int) $row->package_id;
		}

		// Titles + gg_package_type meta for every definition in one prime.
		RowCachePrimer::prime_posts( array_values( $package_by_row ) );

		foreach ( $ids as $id ) {
			$package_id = $package_by_row[ $id ] ?? 0;
			$type       = '';
			$title      = '';
			if ( $package_id > 0 ) {
				$type  = (string) get_post_meta( $package_id, 'gg_package_type', true );
				$title = (string) get_the_title( $package_id );
			}
			self::$package_cache[ $id ] = [ $type, $title ];
		}
	}

	/**
	 * prime() for a list of booking rows — reads each row's
	 * `client_package_id` (the column every list surface already selects).
	 *
	 * @param array<int, object|array<string, mixed>> $rows
	 */
	public static function prime_rows( array $rows ): void {
		$ids = [];
		foreach ( $rows as $row ) {
			$row   = is_object( $row ) ? get_object_vars( $row ) : (array) $row;
			$ids[] = (int) ( $row['client_package_id'] ?? 0 );
		}
		self::prime( $ids );
	}

	/**
	 * Human-readable funding summary for one roster row.
	 *
	 * Answers the two questions an instructor actually has when they look at a
	 * name on the roster: *how is this person paying for today?* and, if it is
	 * off a pack, *how much do they have left?*
	 *
	 * The balance is computed AT THIS BOOKING, not read live off the pack.
	 * `sessions_remaining` is a running total — rendering it against a class
	 * from three weeks ago would show today's number on a historical row and
	 * quietly misreport every past session. The caller supplies
	 * `package_later_count` (SEATS the client has since taken off the same
	 * pack) and this walks back from the live balance to reach the figure that
	 * was true on the day.
	 *
	 * 🚨 Seats, not bookings — a pack is debited by `group_size` (rule 130), so
	 * one booking for a member plus a guest costs TWO sessions.
	 *
	 * @param object $row Roster row. Needs ->payment_status / ->payment_method;
	 *                    optionally ->client_package_id, ->package_sessions_total,
	 *                    ->package_sessions_remaining, ->package_later_count,
	 *                    ->package_seats.
	 * @return array{token:string, label:string, detail:string}|null
	 *         Null when there is nothing worth showing.
	 */
	public static function funding_summary( object $row ): ?array {
		$token = self::payment_badge_value( $row );

		if ( '' === $token ) {
			return null;
		}

		// Purchase-and-book writes the FIRST booking off a new pack with
		// payment_status 'paid' (the money moved right then, buying the pack)
		// while every later booking on it is 'free'. The shared admin badge is
		// right to call that first one "Paid" — but on a roster it breaks the
		// very thing this line exists for: the session that started the pack
		// would drop out of the count, and the instructor sees 5/6 with no 6/6
		// before it. Treat any booking anchored to a client package as
		// pack-funded here, and let the amount columns keep their own reading.
		$cpid   = isset( $row->client_package_id ) ? (int) $row->client_package_id : 0;
		$method = (string) ( $row->payment_method ?? '' );

		if ( $cpid > 0
			&& in_array( $method, [ 'package', 'membership' ], true )
			&& ! in_array( $token, [ 'pack', 'membership' ], true )
		) {
			$type  = self::resolve_package( $cpid )[0];
			$token = ( 'membership' === $type || 'membership' === $method ) ? 'membership' : 'pack';
		}

		$labels = [
			'pack'       => __( 'Pack', 'gather-grove-booking' ),
			'membership' => __( 'Membership', 'gather-grove-booking' ),
			'credit'     => _x( 'Credit', 'booking covered by a session credit', 'gather-grove-booking' ),
			'paid'       => __( 'Paid', 'gather-grove-booking' ),
			'pending'    => __( 'Unpaid', 'gather-grove-booking' ),
			'refunded'   => __( 'Refunded', 'gather-grove-booking' ),
			'comp'       => __( 'Comp', 'gather-grove-booking' ),
			'free'       => __( 'Free', 'gather-grove-booking' ),
			'guest'      => __( 'Guest seat', 'gather-grove-booking' ),
		];

		$label  = $labels[ $token ] ?? ucfirst( $token );
		$detail = '';

		if ( 'pack' === $token ) {
			$total = isset( $row->package_sessions_total ) ? (int) $row->package_sessions_total : 0;

			// An unlimited pack (sessions_remaining NULL) has no balance to
			// count, and a caller that supplied neither field gets the plain
			// badge — never invent a number.
			$has_balance = isset( $row->package_sessions_remaining )
				&& null !== $row->package_sessions_remaining
				&& isset( $row->package_later_count )
				&& null !== $row->package_later_count;

			if ( $total > 0 && $has_balance ) {
				$left = max( 0, min(
					$total,
					(int) $row->package_sessions_remaining + (int) $row->package_later_count
				) );

				/* translators: 1: sessions remaining, 2: sessions in the pack. */
				$label = sprintf( __( 'Pack %1$d/%2$d', 'gather-grove-booking' ), $left, $total );

				$detail = sprintf(
					/* translators: 1: sessions remaining, 2: sessions in the pack. */
					_n(
						'%1$d of %2$d session left on their pack after this class',
						'%1$d of %2$d sessions left on their pack after this class',
						$left,
						'gather-grove-booking'
					),
					$left,
					$total
				);
			}

			// A group booking takes more than one session off the pack, which
			// makes the counter drop by 2 or 3 between consecutive rows. Say so,
			// or it reads as an error.
			$seats = isset( $row->package_seats ) ? (int) $row->package_seats : 1;
			if ( $seats > 1 && '' !== $detail ) {
				$detail .= sprintf(
					/* translators: %d: number of seats on this one booking. */
					' ' . _n( '(%d seat on this booking)', '(%d seats on this booking)', $seats, 'gather-grove-booking' ),
					$seats
				);
			}

			if ( $cpid > 0 ) {
				$title = self::resolve_package( $cpid )[1];
				if ( '' !== $title ) {
					$detail = '' !== $detail ? $title . ' — ' . $detail : $title;
				}
			}
		}

		return [
			'token'  => $token,
			'label'  => $label,
			'detail' => $detail,
		];
	}

	/**
	 * Resolves a client_package row to its definition's [ type, title ],
	 * caching per request. Type is the gg_package_type meta ('membership' |
	 * 'class_pack' | …); title is the package post title. Either may be '' if
	 * the package or definition has gone missing.
	 *
	 * @param int $client_package_id Row ID in gg_client_packages.
	 * @return array{0:string, 1:string}
	 */
	private static function resolve_package( int $client_package_id ): array {
		if ( isset( self::$package_cache[ $client_package_id ] ) ) {
			return self::$package_cache[ $client_package_id ];
		}

		global $wpdb;

		$package_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT package_id FROM %i WHERE id = %d",
				DbTables::client_packages(),
				$client_package_id
			)
		);

		$type  = '';
		$title = '';
		if ( $package_id > 0 ) {
			$type  = (string) get_post_meta( $package_id, 'gg_package_type', true );
			$title = (string) get_the_title( $package_id );
		}

		self::$package_cache[ $client_package_id ] = [ $type, $title ];
		return self::$package_cache[ $client_package_id ];
	}
}
