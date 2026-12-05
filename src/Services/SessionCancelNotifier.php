<?php
/**
 * Who hears about a cancelled session, and what they are told (rule 172).
 *
 * SessionService::cancel_session() retires and refunds every booking FIRST,
 * then hands its result here. Three audiences, three cadences:
 *
 *   - clients     — one SessionCancelledEmail per booking, per session, with
 *                   the reason (when one was typed) and what happened to the
 *                   money: refunded to the card, returned as credit, pack
 *                   session returned, invoice cancelled, or nothing to return.
 *   - instructors — ONE InstructorSessionCancelledEmail per instructor per
 *                   cancel ACTION, listing every session of theirs it took
 *                   out: lead of record, active substitute, co-instructors.
 *                   A series cancel is one digest, not one email per date.
 *   - waitlist    — ONE WaitlistSessionCancelledEmail per waiting person per
 *                   cancel action, same digest shape.
 *
 * Every leg is skippable from cancel_session()'s $ctx (`suppress_notifications`
 * or `notify[...]`) or with the transient SUPPRESS_PREFIX . $session_id — the
 * way rule 53 / rule 157 silence per-booking mail. 1.202.0's closures suppress
 * all three and compose one email per person from the returned outcomes.
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Notifications\InstructorSessionCancelledEmail;
use GatherGrove\Booking\Notifications\SessionCancelledEmail;
use GatherGrove\Booking\Notifications\WaitlistSessionCancelledEmail;
use GatherGrove\Booking\Utilities\CurrencyHelper;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\Logger;

final class SessionCancelNotifier {

	/**
	 * Set `SUPPRESS_PREFIX . $session_id` (30s TTL) before cancelling to send
	 * no mail for that session — consumed by the cancel.
	 */
	public const SUPPRESS_PREFIX = 'gather_grove_suppress_session_cancel_';

	/**
	 * One email per booking on the session, stating its outcome.
	 *
	 * @param array<string, mixed> $result cancel_session() result.
	 *
	 * @return int Emails sent.
	 */
	public static function notify_clients( array $result ): int {
		$session_id = (int) ( $result['session_id'] ?? 0 );
		$bookings   = (array) ( $result['bookings'] ?? [] );
		if ( $session_id <= 0 || [] === $bookings ) {
			return 0;
		}

		$email = new SessionCancelledEmail( $session_id, (string) ( $result['reason'] ?? '' ), false, $bookings );
		$email->send();

		return $email->sent_count();
	}

	/**
	 * One digest per instructor for everything this cancel action took out.
	 *
	 * @param list<array<string, mixed>> $results       cancel_session() results (one per session).
	 * @param string                     $reason        The typed reason, or ''.
	 * @param int                        $actor_user_id WP user who cancelled — their own
	 *                                                  instructor profile is not mailed.
	 *
	 * @return int Emails sent.
	 */
	public static function notify_instructors( array $results, string $reason, int $actor_user_id = 0 ): int {
		$sent = 0;
		foreach ( self::instructor_digests( $results, $actor_user_id ) as $instructor_id => $rows ) {
			if ( ( new InstructorSessionCancelledEmail( $instructor_id, $rows, $reason ) )->send() ) {
				++$sent;
			}
		}
		return $sent;
	}

	/**
	 * Groups a cancel action's sessions by instructor — lead of record,
	 * active substitute, co-instructors — skipping the instructor profile
	 * of the user who cancelled.
	 *
	 * @param list<array<string, mixed>> $results cancel_session() results.
	 *
	 * @return array<int, list<array<string, mixed>>> instructor post ID => session rows (with `booked`).
	 */
	public static function instructor_digests( array $results, int $actor_user_id = 0 ): array {
		$by_instructor = [];
		foreach ( $results as $result ) {
			$session_id = (int) ( $result['session_id'] ?? 0 );
			if ( $session_id <= 0 ) {
				continue;
			}
			$row = self::describe_session( $session_id );
			if ( null === $row ) {
				continue;
			}
			$row['booked'] = self::seats( (array) ( $result['bookings'] ?? [] ) );

			foreach ( (array) ( $result['instructors'] ?? [] ) as $instructor_id ) {
				$instructor_id = (int) $instructor_id;
				if ( $instructor_id <= 0 ) {
					continue;
				}
				if ( $actor_user_id > 0 && $actor_user_id === (int) get_post_meta( $instructor_id, 'gg_instructor_user_id', true ) ) {
					continue; // They cancelled it themselves.
				}
				$by_instructor[ $instructor_id ][] = $row;
			}
		}
		return $by_instructor;
	}

	/**
	 * One digest per waiting person for everything this cancel action took out.
	 *
	 * @param list<array<string, mixed>> $results cancel_session() results.
	 * @param string                     $reason  The typed reason, or ''.
	 *
	 * @return int Emails sent.
	 */
	public static function notify_waitlist( array $results, string $reason ): int {
		$sent = 0;
		foreach ( self::waitlist_digests( $results ) as $entry ) {
			if ( ( new WaitlistSessionCancelledEmail( $entry['person'], $entry['rows'], $reason ) )->send() ) {
				++$sent;
			}
		}
		return $sent;
	}

	/**
	 * Groups a cancel action's closed waitlist rows by person (lower-cased
	 * address), so someone waiting on three dates of a cancelled series is
	 * written to once.
	 *
	 * @param list<array<string, mixed>> $results cancel_session() results.
	 *
	 * @return array<string, array{person: array<string, mixed>, rows: list<array<string, mixed>>}>
	 */
	public static function waitlist_digests( array $results ): array {
		$people = [];
		foreach ( $results as $result ) {
			$session_id = (int) ( $result['session_id'] ?? 0 );
			$entries    = (array) ( $result['waitlist'] ?? [] );
			if ( $session_id <= 0 || [] === $entries ) {
				continue;
			}
			$row = self::describe_session( $session_id );
			if ( null === $row ) {
				continue;
			}

			foreach ( $entries as $entry ) {
				$person = self::resolve_person(
					(int) ( $entry['client_id'] ?? 0 ),
					(string) ( $entry['guest_email'] ?? '' ),
					(string) ( $entry['guest_name'] ?? '' )
				);
				if ( '' === $person['email'] ) {
					continue;
				}
				$key = strtolower( $person['email'] );
				if ( ! isset( $people[ $key ] ) ) {
					$people[ $key ] = [ 'person' => $person, 'rows' => [] ];
				}
				$people[ $key ]['rows'][] = $row;
			}
		}
		return $people;
	}

	/**
	 * Who gets the session-cancelled email, and what each is told (rule 172;
	 * rule 182 follow-up). One entry per ADDRESS — never two emails to one
	 * inbox for one session:
	 *
	 *   - the booker of each top-level booking: their own money lines, plus a
	 *     line per seat ADDED later (which carries its own payment — "Sam's
	 *     seat: $20.00 has been refunded to your card…"), and the names of
	 *     everyone in their seats;
	 *   - everyone else in a seat — a named guest or a household member — who
	 *     has an address of their OWN (their account's, or the one the booker
	 *     gave for them): told the class is off and that any payment goes
	 *     back to whoever booked the seat. A seat with no address of its own
	 *     is covered by the booker's email (no household fallback here — that
	 *     is how the booker used to get a second copy).
	 *
	 * Entries sharing an address merge: their lines and seat names join.
	 *
	 * @param list<array<string, mixed>> $rows          Retired-booking rows (outcomes_for() shape)
	 *                                                  or the legacy confirmed-booking rows.
	 * @param bool                       $with_outcomes Rows carry outcomes (rule 172) — say where money went.
	 *
	 * @return list<array{email:string, name:string, user_id:?int, booked_for:string, booking_id:int, refund_lines:list<string>, seat_names:list<string>}>
	 */
	public static function client_recipients( array $rows, bool $with_outcomes ): array {
		$parents  = [];
		$children = [];
		foreach ( $rows as $row ) {
			$row    = (array) $row;
			$parent = (int) ( $row['parent_booking_id'] ?? 0 );
			if ( $parent > 0 ) {
				$children[ $parent ][] = $row;
			} else {
				$parents[ (int) ( $row['booking_id'] ?? 0 ) ] = $row;
			}
		}

		$out = [];
		$add = static function ( array $person, int $booking_id, array $lines, array $names ) use ( &$out ): void {
			$key = strtolower( trim( (string) $person['email'] ) );
			if ( '' === $key ) {
				return;
			}
			if ( ! isset( $out[ $key ] ) ) {
				$out[ $key ] = [
					'email'        => (string) $person['email'],
					'name'         => (string) $person['name'],
					'user_id'      => $person['user_id'] ?? null,
					'booked_for'   => (string) ( $person['booked_for'] ?? '' ),
					'booking_id'   => $booking_id,
					'refund_lines' => [],
					'seat_names'   => [],
				];
			}
			$out[ $key ]['refund_lines'] = array_values( array_unique( array_merge( $out[ $key ]['refund_lines'], $lines ) ) );
			$out[ $key ]['seat_names']   = array_values( array_unique( array_merge( $out[ $key ]['seat_names'], $names ) ) );
		};

		foreach ( $parents as $booking_id => $row ) {
			$person = self::resolve_person(
				(int) ( $row['client_id'] ?? 0 ),
				(string) ( $row['guest_email'] ?? '' ),
				(string) ( $row['guest_name'] ?? '' )
			);
			$lines = $with_outcomes ? self::outcome_lines( $row ) : [];
			$kids  = $children[ $booking_id ] ?? [];
			unset( $children[ $booking_id ] );

			$names = [];
			foreach ( $kids as $kid ) {
				$name    = self::seat_name( $kid );
				$names[] = $name;
				if ( $with_outcomes && self::carries_own_payment( $kid ) ) {
					foreach ( self::outcome_lines( array_merge( $kid, [ 'parent_booking_id' => 0 ] ) ) as $line ) {
						$lines[] = sprintf(
							/* translators: 1: name of the person in an added seat, 2: what happened to that seat's payment (a full sentence) */
							__( '%1$s\'s seat: %2$s', 'gather-grove-booking' ),
							$name,
							$line
						);
					}
				}
			}
			if ( [] !== $names ) {
				$booker = '' !== $person['booked_for'] ? $person['booked_for'] : self::seat_name( $row );
				array_unshift( $names, $booker );
			}
			$add( $person, (int) $booking_id, $lines, $names );

			$booker_name = '' !== (string) $person['name'] ? (string) $person['name'] : self::seat_name( $row );
			foreach ( $kids as $kid ) {
				$own = self::seat_person( $kid );
				if ( '' === $own['email'] || 0 === strcasecmp( $own['email'], (string) $person['email'] ) ) {
					continue; // No address of their own, or the booker's — the booker's email covers it.
				}
				$add(
					$own,
					(int) ( $kid['booking_id'] ?? 0 ),
					$with_outcomes ? [ self::seat_holder_line( $booker_name ) ] : [],
					[]
				);
			}
		}

		// A seat whose booking is not in this batch (defensive — a cascade
		// always retires both): written to as its own booking.
		foreach ( $children as $kids ) {
			foreach ( $kids as $kid ) {
				$own = self::seat_person( $kid );
				if ( '' === $own['email'] ) {
					$own = self::resolve_person( (int) ( $kid['client_id'] ?? 0 ), (string) ( $kid['guest_email'] ?? '' ), (string) ( $kid['guest_name'] ?? '' ) );
				}
				$lines = $with_outcomes && self::carries_own_payment( $kid )
					? self::outcome_lines( array_merge( $kid, [ 'parent_booking_id' => 0 ] ) )
					: [];
				$add( $own, (int) ( $kid['booking_id'] ?? 0 ), $lines, [] );
			}
		}

		return array_values( $out );
	}

	/** A seat added later carries its own payment; an original guest seat's is its booker's. */
	public static function carries_own_payment( array $row ): bool {
		$method = (string) ( $row['payment_method'] ?? '' );
		return '' !== $method && AddSeats::INCLUDED_METHOD !== $method;
	}

	/** What the person in someone else's seat is told about money. */
	public static function seat_holder_line( string $booker ): string {
		return '' !== $booker
			? sprintf(
				/* translators: %s: name of the person who booked the seat */
				__( '%s booked this seat for you — anything paid for it goes back to them.', 'gather-grove-booking' ),
				$booker
			)
			: __( 'This seat was booked for you — anything paid for it goes back to whoever booked it.', 'gather-grove-booking' );
	}

	/**
	 * The person in a seat, by their OWN address only: their account's, else
	 * the address stored on their client row (a guest's). No household
	 * fallback — see client_recipients().
	 *
	 * @param array<string, mixed> $row
	 *
	 * @return array{email:string, name:string, user_id:?int, booked_for:string}
	 */
	public static function seat_person( array $row ): array {
		global $wpdb;

		$person    = [ 'email' => '', 'name' => self::seat_name( $row ), 'user_id' => null, 'booked_for' => '' ];
		$client_id = (int) ( $row['client_id'] ?? 0 );
		if ( $client_id <= 0 ) {
			$person['email'] = (string) ( $row['guest_email'] ?? '' );
			return $person;
		}
		$client = $wpdb->get_row( $wpdb->prepare( 'SELECT user_id, email FROM %i WHERE id = %d', DbTables::clients(), $client_id ) );
		if ( ! $client ) {
			return $person;
		}
		$user = (int) ( $client->user_id ?? 0 ) > 0 ? get_userdata( (int) $client->user_id ) : null;
		if ( $user && is_email( (string) $user->user_email ) ) {
			$person['email']   = (string) $user->user_email;
			$person['user_id'] = (int) $user->ID;
			return $person;
		}
		if ( is_email( (string) ( $client->email ?? '' ) ) ) {
			$person['email'] = (string) $client->email;
		}
		return $person;
	}

	/** The name of the person in a seat (their client row, else the guest name). */
	public static function seat_name( array $row ): string {
		$name = ClientService::display_name( (int) ( $row['client_id'] ?? 0 ) );
		return '' !== $name ? $name : (string) ( $row['guest_name'] ?? '' );
	}

	/**
	 * What a client is told about their booking's money — one sentence per
	 * outcome (BookingService::outcomes_for()). A guest seat carried on the
	 * buyer's booking gets none: the buyer's own email covers the payment.
	 *
	 * @param array<string, mixed> $row One retired-booking row.
	 *
	 * @return list<string>
	 */
	public static function outcome_lines( array $row ): array {
		if ( (int) ( $row['parent_booking_id'] ?? 0 ) > 0 ) {
			return [];
		}

		$lines    = [];
		$outcomes = (array) ( $row['outcomes'] ?? [] );

		foreach ( $outcomes as $outcome ) {
			switch ( $outcome ) {
				case 'card_refunded':
					$lines[] = sprintf(
						/* translators: %s: amount refunded */
						__( '%s has been refunded to your card. It can take 5–10 business days to appear.', 'gather-grove-booking' ),
						CurrencyHelper::format( (float) ( $row['card_amount'] ?? 0 ) )
					);
					break;
				case 'credit_returned':
					$amount  = (float) ( $row['credit_amount'] ?? 0 );
					$lines[] = $amount > 0
						? sprintf(
							/* translators: %s: amount returned as studio credit */
							__( '%s has been returned to your studio credit.', 'gather-grove-booking' ),
							CurrencyHelper::format( $amount )
						)
						: __( 'The studio credit you used has been returned to your account.', 'gather-grove-booking' );
					break;
				case 'pack_returned':
					$lines[] = __( 'The pack session you used has been returned to your pack.', 'gather-grove-booking' );
					break;
				case 'session_credit_returned':
					$lines[] = __( 'The session credit you used has been returned to your account.', 'gather-grove-booking' );
					break;
				case 'invoice_voided':
					$lines[] = __( 'The invoice for this booking has been cancelled — there is nothing to pay.', 'gather-grove-booking' );
					break;
				case 'refund_failed':
					$lines[] = __( 'We could not refund your payment automatically. The studio will refund it by hand and be in touch.', 'gather-grove-booking' );
					break;
				case 'manual_refund':
					// Part went back already (a card deposit): this is the
					// part paid in person (audit 2026-11 R2-M10).
					$lines[] = [] !== array_intersect( [ 'card_refunded', 'credit_returned' ], $outcomes )
						? __( 'The rest of what you paid was taken in person. The studio will return it and be in touch.', 'gather-grove-booking' )
						: __( 'The studio will refund your payment for this booking and be in touch.', 'gather-grove-booking' );
					break;
			}
		}

		if ( [] === $lines ) {
			$lines[] = self::nothing_moved_line( $row );
		}

		return $lines;
	}

	/**
	 * Bookings whose money staff must return by hand — a card refund that
	 * failed, or a booking marked paid that nothing could refund.
	 *
	 * @param list<array<string, mixed>> $bookings Retired-booking rows.
	 *
	 * @return list<int> Booking ids.
	 */
	public static function manual_refund_ids( array $bookings ): array {
		$ids = [];
		foreach ( $bookings as $row ) {
			if ( [] !== array_intersect( [ 'refund_failed', 'manual_refund' ], (array) ( $row['outcomes'] ?? [] ) ) ) {
				$ids[] = (int) ( $row['booking_id'] ?? 0 );
			}
		}
		return array_values( array_filter( $ids ) );
	}

	/**
	 * What a booking that moved no money is told — by what it WAS, never a
	 * blanket "no charge" (1.202.0 fix: a paying course student and a
	 * staff-marked "paid" booking were both told there was no charge).
	 * Order matters: a pack booking is stored `package|free`, a course seat
	 * `enrollment|paid`.
	 *
	 * @param array<string, mixed> $row One retired-booking row.
	 */
	public static function nothing_moved_line( array $row ): string {
		switch ( self::nothing_moved_kind( $row ) ) {
			case 'course':
				return __( 'This date is part of your course — the rest of your course goes ahead.', 'gather-grove-booking' );
			case 'free':
				return __( 'There was no charge for this booking, so there is nothing to return.', 'gather-grove-booking' );
			case 'unpaid':
				return __( 'There was nothing to pay for this booking.', 'gather-grove-booking' );
			case 'manual':
				return __( 'The studio will refund your payment for this booking and be in touch.', 'gather-grove-booking' );
		}
		return __( 'Your booking has been cancelled — there is nothing you need to do.', 'gather-grove-booking' );
	}

	/**
	 * Classifies a booking whose cancel moved no money (pure):
	 * 'course' | 'covered' (pack / membership / session credit — neutral) |
	 * 'free' | 'unpaid' | 'manual' (marked paid, but nothing refundable ran:
	 * cash, check, an alt payment, a card payment with no refundable row —
	 * staff must refund it by hand) | 'other'.
	 *
	 * @param array<string, mixed> $row Booking row (payment_method, payment_status).
	 */
	public static function nothing_moved_kind( array $row ): string {
		$method = strtolower( (string) ( $row['payment_method'] ?? '' ) );
		$status = strtolower( (string) ( $row['payment_status'] ?? '' ) );

		if ( 'enrollment' === $method || (int) ( $row['enrollment_id'] ?? 0 ) > 0 ) {
			return 'course';
		}
		if ( in_array( $method, [ 'package', 'membership', 'session_credit' ], true ) ) {
			return 'covered';
		}
		if ( in_array( $method, [ '', 'free', 'comp' ], true ) || in_array( $status, [ 'free', 'comp' ], true ) ) {
			return 'free';
		}
		if ( in_array( $status, [ 'pending', 'unpaid', 'pay_at_door', PayAtDoor::STATUS ], true ) ) {
			return 'unpaid';
		}
		// Part refunded still holds the rest (audit 2026-11 R2-M9).
		if ( in_array( $status, [ 'paid', 'completed', 'partially_refunded' ], true ) ) {
			return 'manual';
		}
		return 'other';
	}

	/**
	 * Who to write to about a booking or waitlist row: the member's own
	 * account, else the guest address, else (a login-less dependent) the
	 * household's deliverable address with the member named in `booked_for`.
	 *
	 * @return array{email:string, name:string, user_id:?int, booked_for:string}
	 */
	public static function resolve_person( int $client_id, string $guest_email, string $guest_name ): array {
		global $wpdb;

		$person = [ 'email' => '', 'name' => '', 'user_id' => null, 'booked_for' => '' ];

		if ( $client_id > 0 ) {
			$wp_user_id = (int) $wpdb->get_var(
				$wpdb->prepare( 'SELECT user_id FROM %i WHERE id = %d', DbTables::clients(), $client_id )
			);
			$user = $wp_user_id > 0 ? get_userdata( $wp_user_id ) : null;
			if ( $user && ! empty( $user->user_email ) ) {
				return [
					'email'      => (string) $user->user_email,
					'name'       => (string) $user->display_name,
					'user_id'    => $wp_user_id,
					'booked_for' => '',
				];
			}
		}

		if ( '' !== $guest_email ) {
			return [ 'email' => $guest_email, 'name' => $guest_name, 'user_id' => null, 'booked_for' => '' ];
		}

		if ( $client_id > 0 ) {
			$deliverable = ClientService::deliverable_email( $client_id );
			if ( '' !== $deliverable ) {
				$member = (string) $wpdb->get_var(
					$wpdb->prepare( 'SELECT name FROM %i WHERE id = %d', DbTables::clients(), $client_id )
				);
				$person = [ 'email' => $deliverable, 'name' => $member, 'user_id' => null, 'booked_for' => $member ];
			}
		}

		return $person;
	}

	/**
	 * Display row for one session, in its location's timezone.
	 *
	 * @return array{session_id:int, class_id:int, class_name:string, date:string, time:string, location_name:string}|null
	 */
	public static function describe_session( int $session_id ): ?array {
		global $wpdb;

		$session = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, class_id, location_id, start_datetime FROM %i WHERE id = %d',
				DbTables::sessions(),
				$session_id
			)
		);
		if ( ! $session ) {
			return null;
		}

		$class_post    = get_post( (int) $session->class_id );
		$location_id   = (int) $session->location_id;
		$location_post = $location_id > 0 ? get_post( $location_id ) : null;
		$tz_string     = $location_id > 0 ? (string) get_post_meta( $location_id, 'gg_location_timezone', true ) : '';
		if ( '' === $tz_string ) {
			$tz_string = DateTimeHelper::get_site_timezone();
		}

		$date = (string) $session->start_datetime;
		$time = '';
		try {
			$local = DateTimeHelper::to_local( DateTimeHelper::from_db( (string) $session->start_datetime ), $tz_string );
			$date  = DateTimeHelper::i18n_format( $local, 'l, F j, Y' );
			$time  = DateTimeHelper::i18n_format( $local, 'g:i A' );
		} catch ( \Throwable $e ) {
			Logger::error( 'SessionCancelNotifier: date conversion failed.', [ 'session_id' => $session_id, 'error' => $e->getMessage() ] );
		}

		return [
			'session_id'    => (int) $session->id,
			'class_id'      => (int) $session->class_id,
			'class_name'    => $class_post ? (string) $class_post->post_title : '',
			'date'          => $date,
			'time'          => $time,
			'location_name' => $location_post ? (string) $location_post->post_title : '',
		];
	}

	/**
	 * Seats the retired bookings held — each buyer row carries its group's
	 * seats in group_size; guest child rows (group_size 0) are inside it.
	 *
	 * @param list<array<string, mixed>> $bookings
	 */
	public static function seats( array $bookings ): int {
		$seats = 0;
		foreach ( $bookings as $row ) {
			if ( (int) ( $row['parent_booking_id'] ?? 0 ) > 0 ) {
				continue;
			}
			$seats += max( 1, (int) ( $row['group_size'] ?? 1 ) );
		}
		return $seats;
	}
}
