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
			'style' => [],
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
			. '<span class="gg-booking-amount-enrollment-note" style="display:block;font-size:11px;color:#6b7280;">'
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

		return '<span class="gg-booking-amount-included">'
			. esc_html__( 'Included', 'gather-grove-booking' )
			. '</span>'
			. '<span class="gg-booking-amount-guest-note" style="display:block;font-size:11px;color:#6b7280;">'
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

		$label = 'membership' === $type
			? esc_html__( 'Membership', 'gather-grove-booking' )
			: esc_html__( 'Class Pack', 'gather-grove-booking' );

		$out = '<span class="gg-booking-amount-covered">' . $label . '</span>';

		if ( '' !== $title ) {
			$out .= '<span class="gg-booking-amount-covered-note" style="display:block;font-size:11px;color:#6b7280;">'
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
