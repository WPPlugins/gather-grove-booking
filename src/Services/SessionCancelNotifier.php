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
					$lines[] = __( 'The studio will refund your payment for this booking and be in touch.', 'gather-grove-booking' );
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
		if ( in_array( $status, [ 'paid', 'completed' ], true ) ) {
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
			$date  = $local->format( 'l, F j, Y' );
			$time  = $local->format( 'g:i A' );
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
