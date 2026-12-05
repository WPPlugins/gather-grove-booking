<?php
/**
 * Who is booked into a session, and how each of them is covered — the roster
 * read behind the Instructor Dashboard and Front Desk (rule 199).
 *
 * The query moved here from InstructorDashboardWidget::render_session_roster()
 * unchanged apart from two added columns (total_amount, amount_paid), which
 * Front Desk needs to say "owes €15". One query, so the instructor and the
 * desk never disagree about who is in the room.
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\BookingAmountDisplay;
use GatherGrove\Booking\Utilities\ClassPrice;

final class DeskRoster {

	/**
	 * The people in a session, as raw rows: confirmed bookings, plus — once
	 * the class has happened — bookings marked attended or no-show (1.253.1:
	 * a past class whose bookings were marked attended, by Mark Attended or
	 * an import, showed "No bookings yet" and "0 checked in" at the desk).
	 * Cancelled, late-cancelled and waitlisted rows stay out.
	 *
	 * package_later_count = how many further SEATS the client has taken off
	 * the SAME pack since this booking. The row's balance is then
	 * reconstructed backwards from the pack's live `sessions_remaining`, which
	 * keeps each row true for its own date instead of parroting today's number
	 * onto history.
	 *
	 * 🚨 SEATS, NOT BOOKINGS. `PackageService::deduct_session()` debits by the
	 * booking's `group_size` (rule 130) — one booking for a member plus a guest
	 * takes TWO sessions off the pack. Counting rows here instead of seats
	 * reports a rosier balance than the client actually has, and only on the
	 * group bookings, so it looks right almost everywhere.
	 *
	 * Counting BACK from the live balance rather than forward from
	 * sessions_total is the other deliberate half: `adjust_sessions()` moves
	 * `sessions_remaining` WITHOUT touching `sessions_used` or leaving a
	 * booking behind, so an admin correction desynchronises the two. Anchoring
	 * on the authoritative live figure means the most recent row always
	 * matches what the client will be told at the desk. Ordered by created_at
	 * with id as the tiebreak so two bookings made in the same second stay
	 * deterministic.
	 *
	 * @return object[]
	 */
	public static function rows( int $session_id ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT b.id AS booking_id,
				        b.client_id,
				        b.guest_name,
				        b.guest_email,
				        b.payment_status,
				        b.payment_method,
				        b.client_package_id,
				        b.total_amount,
				        b.amount_paid,
				        COALESCE( u.display_name, c.name, b.guest_name, %s ) AS display_name,
				        COALESCE( NULLIF( c.email, '' ), u.user_email, NULLIF( b.guest_email, '' ) ) AS contact_email,
				        c.phone AS contact_phone,
				        c.desk_notes,
				        COALESCE( a.status, CASE WHEN b.status IN ( 'attended', 'no_show' ) THEN b.status END ) AS attendance_status,
				        cp.sessions_total AS package_sessions_total,
				        cp.sessions_remaining AS package_sessions_remaining,
				        GREATEST( 1, b.group_size ) AS package_seats,
				        CASE WHEN b.client_package_id IS NULL OR b.client_package_id = 0 THEN NULL ELSE (
				            SELECT COALESCE( SUM( GREATEST( 1, b2.group_size ) ), 0 )
				              FROM %i b2
				             WHERE b2.client_package_id = b.client_package_id
				               AND b2.status <> 'cancelled'
				               AND ( b2.created_at > b.created_at
				                     OR ( b2.created_at = b.created_at AND b2.id > b.id ) )
				        ) END AS package_later_count
				 FROM %i b
				 LEFT JOIN %i c ON c.id = b.client_id
				 LEFT JOIN {$wpdb->users} u ON u.ID = c.user_id
				 LEFT JOIN %i a ON a.booking_id = b.id
				 LEFT JOIN %i cp ON cp.id = b.client_package_id
				 WHERE b.session_id = %d
				   AND b.status IN ( 'confirmed', 'attended', 'no_show' )
				 ORDER BY COALESCE( u.display_name, c.name, b.guest_name ) ASC",
				__( 'Guest', 'gather-grove-booking' ),
				DbTables::bookings(),
				DbTables::bookings(),
				DbTables::clients(),
				DbTables::attendance(),
				DbTables::client_packages(),
				$session_id
			)
		);

		return is_array( $rows ) ? $rows : [];
	}

	/**
	 * The roster as Front Desk shows it: one plain array per person, with how
	 * they are covered, what they still owe, and whether they owe a waiver.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function for_desk( int $session_id ): array {
		$rows = self::rows( $session_id );
		if ( [] === $rows ) {
			return [];
		}

		BookingAmountDisplay::prime_rows( $rows );

		// Sliding scale (rule 135, 1.260.0): a pay-at-the-door row can be
		// settled at any amount inside the band, so the desk shows the band
		// and an amount (the recorded total) beside the settle buttons.
		global $wpdb;
		$session = $wpdb->get_row( $wpdb->prepare( 'SELECT class_id, service_id, start_datetime, end_datetime FROM %i WHERE id = %d', DbTables::sessions(), $session_id ) );
		if ( null !== $session && (int) ( $session->service_id ?? 0 ) > 0 ) {
			// A sliding-scale appointment (1.285.0): the band for this
			// session's length.
			$minutes = (int) round( ( strtotime( (string) $session->end_datetime . ' UTC' ) - strtotime( (string) $session->start_datetime . ' UTC' ) ) / 60 );
			$sliding = \GatherGrove\Booking\Utilities\ServicePrice::sliding( (int) $session->service_id, $minutes > 0 ? $minutes : null );
		} else {
			$sliding = ClassPrice::sliding( null !== $session ? (int) $session->class_id : 0 );
		}

		$owing_waiver = WaiverComplianceService::owing_client_ids(
			array_map( static fn( object $r ): int => (int) ( $r->client_id ?? 0 ), $rows )
		);
		// Optional permissions that are not a yes (rule 247), one query.
		$permissions = OptionalConsents::statuses_for_clients(
			array_map( static fn( object $r ): int => (int) ( $r->client_id ?? 0 ), $rows )
		);

		$out = [];
		foreach ( $rows as $row ) {
			$funding = BookingAmountDisplay::funding_summary( $row );
			$owes    = self::owes( $row );

			// Paid at the desk: say how — "Paid · Cash", "Paid · Card terminal".
			$method = (string) ( $row->payment_method ?? '' );
			if ( is_array( $funding ) && 'paid' === $funding['token'] ) {
				if ( in_array( $method, PayAtDoor::SETTLE_METHODS, true ) ) {
					$funding['label'] .= ' · ' . PayAtDoor::method_label( $method );
				} elseif ( 'stripe' === $method ) {
					$funding['label'] .= ' · ' . __( 'Card', 'gather-grove-booking' );
				} elseif ( 'enrollment' === $method ) {
					// A seat in a course the client enrolled in as a whole.
					$funding = [ 'token' => 'membership', 'label' => __( 'Enrolled', 'gather-grove-booking' ), 'detail' => '' ];
				}
			}

			$out[] = [
				'booking_id'   => (int) $row->booking_id,
				'client_id'    => (int) ( $row->client_id ?? 0 ),
				'name'         => (string) $row->display_name,
				'email'        => (string) ( $row->contact_email ?? '' ),
				'phone'        => (string) ( $row->contact_phone ?? '' ),
				'attendance'   => (string) ( $row->attendance_status ?? '' ),
				'funding'      => $funding,
				'owes'         => $owes,
				'owes_waiver'  => isset( $owing_waiver[ (int) ( $row->client_id ?? 0 ) ] ),
				'permissions'  => array_map(
					static fn( array $l ): array => [ 'state' => $l['status'], 'text' => $l['label'] ],
					OptionalConsents::not_yes_lines( $permissions[ (int) ( $row->client_id ?? 0 ) ] ?? [] )
				),
				// A desk note flags the row; the card shows it in full (DeskNotes).
				'desk_note'    => trim( (string) ( $row->desk_notes ?? '' ) ),
				// {band, floor, max, seats, total} on an owed pay-at-the-door
				// row of a sliding-scale class; null otherwise.
				'sliding'      => null !== $sliding && $owes > 0 && PayAtDoor::is_owed( $row )
					? [
						'band'  => (string) $sliding['band'],
						'floor' => (float) $sliding['floor'],
						'max'   => (float) $sliding['max'],
						'seats' => max( 1, (int) ( $row->package_seats ?? 1 ) ),
						'total' => round( (float) $row->total_amount, 2 ),
					]
					: null,
			];
		}

		return $out;
	}

	/**
	 * What a booking still owes, or 0.0 — the same test Mark Settled uses
	 * (BookingsPage::ajax_settle_balance): a total that exceeds what was paid.
	 * That covers pay-at-the-door rows (#254), deposit balances and invoiced
	 * bookings. Comps, free and refunded rows owe nothing, and neither does a
	 * card payment still in flight (stripe + pending) — Stripe is collecting it.
	 */
	public static function owes( object $row ): float {
		$status = (string) ( $row->payment_status ?? '' );
		if ( in_array( $status, [ 'comp', 'free', 'refunded' ], true ) ) {
			return 0.0;
		}
		if ( 'stripe' === (string) ( $row->payment_method ?? '' ) && 'pending' === $status ) {
			return 0.0;
		}
		if ( ! isset( $row->total_amount ) || null === $row->total_amount ) {
			return 0.0;
		}

		return round( max( 0.0, (float) $row->total_amount - (float) ( $row->amount_paid ?? 0 ) ), 2 );
	}
}
