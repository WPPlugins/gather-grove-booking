<?php
/**
 * Who hears about a studio closure, and what they are told (1.202.0, rule 173).
 *
 * A closure cancels its sessions with every per-session email suppressed
 * (SessionService::cancel_session() ctx `suppress_notifications`) and, once
 * the LAST batch is done, ClosureService::finish() hands the collected
 * results here. That order is the point: by now every refund has run, so each
 * email can say where the money went — and each person is written to ONCE,
 * however many of their bookings the closure took out:
 *
 *   - clients     — one ClosureNoticeEmail per person, listing every affected
 *                   booking (date, class, whose seat) with its outcome, and
 *                   any course date that is simply dropped. The person is the
 *                   BOOKER: a household payer who booked for their children
 *                   gets one email listing each child's seat. Anyone who was
 *                   also waitlisted on another cancelled date sees that in the
 *                   same email.
 *   - waitlist    — one email per waiting person who had no booking.
 *   - instructors — one digest each: their cancelled sessions, the reason,
 *                   and whether a find-a-sub request was withdrawn.
 *   - staff       — one summary to managers and admins (counts, money by
 *                   destination, failures), on every finish.
 *
 * Each client and instructor with a login also gets a bell entry (the portal
 * inbox — clients and instructors both have one).
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Frontend\AccountSection;
use GatherGrove\Booking\Frontend\SectionPage;
use GatherGrove\Booking\Models\Closure;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Notifications\ClosureNoticeEmail;
use GatherGrove\Booking\Notifications\ClosureSummaryEmail;
use GatherGrove\Booking\Notifications\InstructorBookingEmail;
use GatherGrove\Booking\Utilities\MailAddress;

final class ClosureNotifier {

	/**
	 * Sends the closing messages for a finished run.
	 *
	 * @param list<array<string, mixed>> $results ClosureService::compact_result() rows.
	 * @param string                     $urgency ClosureWindow::urgency().
	 *
	 * @return array{clients:int, waitlist:int, instructors:int, bells:int}
	 */
	public static function send_notices( object $closure, array $results, string $urgency = '' ): array {
		$sent = [ 'clients' => 0, 'waitlist' => 0, 'instructors' => 0, 'bells' => 0 ];
		if ( [] === $results ) {
			return $sent;
		}

		$described = self::describe_all( $results );
		$clients   = self::client_digests( $results, $described );
		$waiting   = SessionCancelNotifier::waitlist_digests( $results );

		// Someone booked on one date and waitlisted on another hears once.
		foreach ( $waiting as $key => $entry ) {
			if ( isset( $clients[ $key ] ) ) {
				$clients[ $key ]['waitlist_rows'] = array_merge( $clients[ $key ]['waitlist_rows'], $entry['rows'] );
				unset( $waiting[ $key ] );
			}
		}

		$inbox = new NotificationInboxService();
		$title = self::bell_title( $closure );
		$url   = SectionPage::url( AccountSection::KEY_ACCOUNT_URL );

		foreach ( $clients as $entry ) {
			$mail    = new ClosureNoticeEmail( ClosureNoticeEmail::KEY, $entry['person'], $entry['rows'], $closure, [
				'urgency'       => $urgency,
				'waitlist_rows' => $entry['waitlist_rows'],
			] );
			$user_id = (int) ( $entry['person']['user_id'] ?? 0 );
			// The client's bell IS the email's In-account copy (rule 188):
			// written by the send seam, only when they keep it on.
			$mail->with_inbox_copy( [
				'kind'       => 'booking.closure',
				'title'      => $title,
				'body'       => (string) $closure->reason,
				'url'        => $url,
				'dedupe_key' => 'closure:' . (int) $closure->id . ':u' . $user_id,
			] );
			if ( $mail->send() && $mail->last_channels()['planned']['email'] ) {
				++$sent['clients'];
			}
			if ( $mail->last_channels()['inbox'] > 0 ) {
				++$sent['bells'];
			}
		}

		foreach ( $waiting as $entry ) {
			$mail = new ClosureNoticeEmail( ClosureNoticeEmail::KEY_WAITLIST, $entry['person'], $entry['rows'], $closure, [ 'urgency' => $urgency ] );
			if ( $mail->send() ) {
				++$sent['waitlist'];
			}
		}

		$dashboard = SectionPage::url( AccountSection::KEY_INSTRUCTOR_URL );
		foreach ( self::instructor_digests( $results ) as $instructor_id => $rows ) {
			$person = self::instructor_person( $instructor_id );
			$mail   = new ClosureNoticeEmail( ClosureNoticeEmail::KEY_INSTRUCTOR, $person, $rows, $closure, [ 'urgency' => $urgency ] );
			if ( $mail->send() ) {
				++$sent['instructors'];
			}
			$user_id = (int) ( $person['user_id'] ?? 0 );
			if ( $user_id > 0 && $inbox->add( $user_id, 'booking.closure', $title, [
				'body'       => (string) $closure->reason,
				'url'        => $dashboard,
				'dedupe_key' => 'closure:' . (int) $closure->id . ':u' . $user_id,
			] ) > 0 ) {
				++$sent['bells'];
			}
		}

		return $sent;
	}

	/** Roles that receive a closure's staff summary (Rob, 2026-09-28) — not plain gg_manager. */
	public const SUMMARY_ROLES = [ 'administrator', 'gg_admin', 'gg_studio_director' ];

	/**
	 * The staff summary — to the person who ran the closure (whoever
	 * confirmed it, else whoever created it), Studio Directors, and admins.
	 * Not the plain front desk.
	 *
	 * @param array<string, mixed>                                    $counts   ClosureService::tally() + notified.
	 * @param list<array{session_id:int, label:string, error:string}> $failures
	 * @param list<array{booking_id:int, label:string, error:string}> $manual   Payments to refund by hand.
	 *
	 * @return int Emails sent.
	 */
	public static function send_summary( object $closure, array $counts, array $failures, array $manual = [] ): int {
		$sent = 0;
		foreach ( self::summary_recipients( $closure ) as $user_id => $email ) {
			if ( ( new ClosureSummaryEmail( $email, (int) $user_id, $closure, $counts, $failures, $manual ) )->send() ) {
				++$sent;
			}
		}
		return $sent;
	}

	/**
	 * Who gets the staff summary: WP user id => address.
	 *
	 * @return array<int, string>
	 */
	public static function summary_recipients( object $closure ): array {
		$runner_id = (int) ( $closure->counts['confirmed_by'] ?? 0 );
		if ( $runner_id <= 0 ) {
			$runner_id = (int) ( $closure->created_by ?? 0 );
		}
		$runner = [];
		$user   = $runner_id > 0 ? get_userdata( $runner_id ) : null;
		if ( $user && ! empty( $user->user_email ) ) {
			$runner[ $runner_id ] = [ (string) $user->user_email, (string) $user->user_login ];
		}

		$staff = [];
		foreach ( (array) get_users( [ 'role__in' => self::SUMMARY_ROLES ] ) as $member ) {
			if ( is_object( $member ) ) {
				$staff[ (int) $member->ID ] = [ (string) $member->user_email, (string) $member->user_login ];
			}
		}

		return self::merge_recipients( $runner, $staff );
	}

	/**
	 * Runner first, then staff; one entry per address (case-insensitive);
	 * host system accounts and addresses the mailer would skip dropped (pure).
	 *
	 * @param array<int, array{0:string, 1:string}> $runner user id => [ email, login ].
	 * @param array<int, array{0:string, 1:string}> $staff  user id => [ email, login ].
	 *
	 * @return array<int, string> user id => email.
	 */
	public static function merge_recipients( array $runner, array $staff ): array {
		$out  = [];
		$seen = [];
		foreach ( [ $runner, $staff ] as $group ) {
			foreach ( $group as $user_id => $pair ) {
				$email = trim( (string) ( $pair[0] ?? '' ) );
				$key   = strtolower( $email );
				if ( '' === $email || isset( $seen[ $key ] ) || ! is_email( $email )
					|| MailAddress::is_undeliverable( $email )
					|| StaffRecipients::is_system_account( (string) ( $pair[1] ?? '' ), $email )
				) {
					continue;
				}
				$seen[ $key ]         = true;
				$out[ (int) $user_id ] = $email;
			}
		}
		return $out;
	}

	/**
	 * The day-before reminder: booked clients (one per person) and the
	 * instructors of every cancelled session.
	 *
	 * @return array{clients:int, instructors:int}
	 */
	public static function send_reminders( object $closure ): array {
		$sent      = [ 'clients' => 0, 'instructors' => 0 ];
		$results   = [];
		$first_day = substr( (string) $closure->start_local, 0, 10 );
		foreach ( Closure::session_items( (int) $closure->id, Closure::ITEM_DONE ) as $item ) {
			if ( ! isset( $item->outcome['bookings'] ) ) {
				continue;
			}
			// "No class tomorrow" lists tomorrow: a multi-day closure's later
			// dates were in the notice already.
			$start = (string) ( $item->outcome['start_datetime'] ?? '' );
			if ( '' !== $start && substr( ClosureWindow::utc_to_local( $start, (string) $closure->timezone ), 0, 10 ) !== $first_day ) {
				continue;
			}
			$results[] = $item->outcome;
		}
		if ( [] === $results ) {
			return $sent;
		}

		$described = self::describe_all( $results );
		foreach ( self::client_digests( $results, $described ) as $entry ) {
			if ( ( new ClosureNoticeEmail( ClosureNoticeEmail::KEY_REMINDER, $entry['person'], $entry['rows'], $closure, [ 'audience' => 'client' ] ) )->send() ) {
				++$sent['clients'];
			}
		}
		foreach ( self::instructor_digests( $results ) as $instructor_id => $rows ) {
			if ( ( new ClosureNoticeEmail( ClosureNoticeEmail::KEY_REMINDER, self::instructor_person( $instructor_id ), $rows, $closure, [ 'audience' => 'instructor' ] ) )->send() ) {
				++$sent['instructors'];
			}
		}
		return $sent;
	}

	/**
	 * One entry per person to write to, each with every row that is theirs.
	 *
	 * @param list<array<string, mixed>>                   $results
	 * @param array<int, array<string, mixed>|null>        $described session_id => describe_session() row.
	 *
	 * @return array<string, array{person: array<string, mixed>, rows: list<array<string, mixed>>, waitlist_rows: list<array<string, mixed>>}>
	 */
	public static function client_digests( array $results, array $described ): array {
		$entries = [];
		foreach ( $results as $result ) {
			$session = $described[ (int) ( $result['session_id'] ?? 0 ) ] ?? null;
			if ( null === $session ) {
				continue;
			}
			$bookings = (array) ( $result['bookings'] ?? [] );
			$kids     = [];
			foreach ( $bookings as $booking ) {
				$parent = (int) ( $booking['parent_booking_id'] ?? 0 );
				if ( $parent > 0 ) {
					$kids[ $parent ][] = $booking;
				}
			}

			foreach ( $bookings as $booking ) {
				if ( (int) ( $booking['parent_booking_id'] ?? 0 ) > 0 ) {
					continue; // Seats are written about with their booking, below.
				}

				$person = self::booking_recipient( $booking );
				$row    = self::client_row( $session, $booking, $person );

				// Rule 182 follow-up: a seat added later carries its own money
				// — say where it went in the booker's row.
				foreach ( $kids[ (int) ( $booking['booking_id'] ?? 0 ) ] ?? [] as $kid ) {
					if ( SessionCancelNotifier::carries_own_payment( $kid ) ) {
						$name = SessionCancelNotifier::seat_name( $kid );
						foreach ( SessionCancelNotifier::outcome_lines( array_merge( $kid, [ 'parent_booking_id' => 0 ] ) ) as $line ) {
							$row['outcome_lines'][] = sprintf(
								/* translators: 1: name of the person in an added seat, 2: what happened to that seat's payment (a full sentence) */
								__( '%1$s\'s seat: %2$s', 'gather-grove-booking' ),
								$name,
								$line
							);
						}
					}
				}
				$entries[] = [ 'person' => $person, 'row' => $row ];

				// Anyone else in a seat with an address of their OWN hears too
				// (a named guest, a household member with an account) — but
				// never a second copy to the booker's inbox.
				foreach ( $kids[ (int) ( $booking['booking_id'] ?? 0 ) ] ?? [] as $kid ) {
					$own = SessionCancelNotifier::seat_person( $kid );
					if ( '' === $own['email'] || 0 === strcasecmp( $own['email'], (string) $person['email'] ) ) {
						continue;
					}
					$kid_row                  = self::client_row( $session, $kid, $own );
					$kid_row['outcome_lines'] = [ SessionCancelNotifier::seat_holder_line( (string) $person['name'] ) ];
					$entries[]                = [ 'person' => $own, 'row' => $kid_row ];
				}
			}
		}

		return self::group_by_person( $entries );
	}

	/**
	 * Groups [ person, row ] pairs by lower-cased address (pure). The first
	 * person record for an address wins; rows keep their order.
	 *
	 * @param list<array{person: array<string, mixed>, row: array<string, mixed>}> $entries
	 *
	 * @return array<string, array{person: array<string, mixed>, rows: list<array<string, mixed>>, waitlist_rows: list<array<string, mixed>>}>
	 */
	public static function group_by_person( array $entries ): array {
		$out = [];
		foreach ( $entries as $entry ) {
			$email = strtolower( trim( (string) ( $entry['person']['email'] ?? '' ) ) );
			if ( '' === $email ) {
				continue;
			}
			if ( ! isset( $out[ $email ] ) ) {
				$out[ $email ] = [ 'person' => $entry['person'], 'rows' => [], 'waitlist_rows' => [] ];
			}
			$out[ $email ]['rows'][] = $entry['row'];
		}
		return $out;
	}

	/**
	 * Who to write to about a booking: its BOOKER when someone booked it for
	 * another member (a household payer), naming whose seat it was; otherwise
	 * the member (SessionCancelNotifier::resolve_person()).
	 *
	 * @param array<string, mixed> $booking compact_result() booking row.
	 *
	 * @return array{email:string, name:string, user_id:?int, booked_for:string}
	 */
	public static function booking_recipient( array $booking ): array {
		global $wpdb;

		$client_id = (int) ( $booking['client_id'] ?? 0 );
		$member    = SessionCancelNotifier::resolve_person( $client_id, (string) ( $booking['guest_email'] ?? '' ), (string) ( $booking['guest_name'] ?? '' ) );

		$booker_id = (int) ( $booking['booked_by_user_id'] ?? 0 );
		if ( $booker_id <= 0 || $booker_id === (int) ( $member['user_id'] ?? 0 ) ) {
			return $member;
		}

		$booker = get_userdata( $booker_id );
		if ( ! $booker || empty( $booker->user_email ) ) {
			return $member;
		}
		if ( strtolower( (string) $booker->user_email ) === strtolower( (string) $member['email'] ) ) {
			return $member;
		}

		// Staff booking a client in is not a household booker — only someone
		// who is themselves a client of the studio counts.
		$booker_client = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT id FROM %i WHERE user_id = %d', DbTables::clients(), $booker_id )
		);
		if ( $booker_client <= 0 || ( $client_id > 0 && ClientService::household_parent_of( $client_id ) !== $booker_client && ClientService::household_parent_of( $booker_client ) !== $client_id ) ) {
			return $member;
		}

		$member_name = $client_id > 0
			? (string) $wpdb->get_var( $wpdb->prepare( 'SELECT name FROM %i WHERE id = %d', DbTables::clients(), $client_id ) )
			: (string) ( $booking['guest_name'] ?? '' );

		return [
			'email'      => (string) $booker->user_email,
			'name'       => (string) $booker->display_name,
			'user_id'    => $booker_id,
			'booked_for' => $member_name,
		];
	}

	/**
	 * One digest row: the session, whose seat, and what happened to it.
	 *
	 * @param array<string, mixed> $session describe_session() row.
	 * @param array<string, mixed> $booking compact_result() booking row.
	 * @param array<string, mixed> $person  The recipient.
	 *
	 * @return array<string, mixed>
	 */
	public static function client_row( array $session, array $booking, array $person ): array {
		$course = (int) ( $booking['enrollment_id'] ?? 0 ) > 0;

		return $session + [
			'booked_for'    => (string) ( $person['booked_for'] ?? '' ),
			'seats'         => max( 1, (int) ( $booking['group_size'] ?? 1 ) ),
			'course'        => $course,
			'outcome_lines' => $course
				? [ SessionCancelNotifier::nothing_moved_line( [ 'payment_method' => 'enrollment' ] ) ]
				: SessionCancelNotifier::outcome_lines( $booking ),
		];
	}

	/**
	 * One digest per instructor; each row notes a withdrawn sub request.
	 *
	 * @param list<array<string, mixed>> $results
	 *
	 * @return array<int, list<array<string, mixed>>>
	 */
	public static function instructor_digests( array $results ): array {
		$closed = [];
		foreach ( $results as $result ) {
			$closed[ (int) ( $result['session_id'] ?? 0 ) ] = [] !== (array) ( $result['sub_requests_closed'] ?? [] );
		}

		$digests = SessionCancelNotifier::instructor_digests( $results, 0 );
		foreach ( $digests as $instructor_id => $rows ) {
			foreach ( $rows as $i => $row ) {
				$digests[ $instructor_id ][ $i ]['sub_request_closed'] = ! empty( $closed[ (int) ( $row['session_id'] ?? 0 ) ] );
			}
		}
		return $digests;
	}

	/** @return array{email:string, name:string, user_id:?int, booked_for:string} */
	public static function instructor_person( int $instructor_id ): array {
		$user_id = (int) get_post_meta( $instructor_id, 'gg_instructor_user_id', true );
		return [
			'email'      => InstructorBookingEmail::resolve_recipient_email( $instructor_id ),
			'name'       => (string) get_the_title( $instructor_id ),
			'user_id'    => $user_id > 0 ? $user_id : null,
			'booked_for' => '',
		];
	}

	/**
	 * "Studio closed Tuesday, January 13" — the bell line. A narrower
	 * closure (a bulk cancel) never says the studio is closed (1.211.0).
	 */
	public static function bell_title( object $closure ): string {
		$dates = ClosureWindow::label( (string) $closure->start_local, (string) $closure->end_local, (bool) $closure->all_day );
		return ClosureWindow::is_whole_studio( (array) $closure->scope )
			/* translators: %s: the closed dates */
			? sprintf( __( 'Studio closed %s', 'gather-grove-booking' ), $dates )
			/* translators: %s: the dates */
			: sprintf( __( 'Cancelled %s', 'gather-grove-booking' ), $dates );
	}

	/**
	 * Tells everyone a closure had cancelled for that their session is back
	 * on (1.211.0 — a closure's dates changed, or it was ended with "bring
	 * the classes back"). One email per person (the booker, as for the
	 * notice), one digest per instructor, a bell each. Waitlist places are
	 * not reopened, so waiting people are not written to.
	 *
	 * @param list<array<string, mixed>> $reopened ClosureService::reopen_items() rows.
	 *
	 * @return array{clients:int, instructors:int, bells:int}
	 */
	public static function send_reopened( object $closure, array $reopened ): array {
		$sent = [ 'clients' => 0, 'instructors' => 0, 'bells' => 0 ];
		if ( [] === $reopened ) {
			return $sent;
		}

		$described = self::describe_all( $reopened );
		$inbox     = new NotificationInboxService();
		$title     = self::reopened_bell_title( $reopened, $described );
		$dedupe    = 'closure:' . (int) $closure->id . ':reopen:' . md5( implode( ',', array_map( static fn( array $r ): int => (int) $r['session_id'], $reopened ) ) );

		foreach ( self::reopened_digests( $reopened, $described ) as $entry ) {
			$user_id = (int) ( $entry['person']['user_id'] ?? 0 );
			$mail    = ( new ClosureNoticeEmail( ClosureNoticeEmail::KEY_REOPENED, $entry['person'], $entry['rows'], $closure ) )
				->with_inbox_copy( [
					'kind'       => 'booking.closure',
					'title'      => $title,
					'url'        => SectionPage::url( AccountSection::KEY_ACCOUNT_URL ),
					'dedupe_key' => $dedupe . ':u' . $user_id,
				] );
			if ( $mail->send() && $mail->last_channels()['planned']['email'] ) {
				++$sent['clients'];
			}
			if ( $mail->last_channels()['inbox'] > 0 ) {
				++$sent['bells'];
			}
		}

		foreach ( SessionCancelNotifier::instructor_digests( $reopened, 0 ) as $instructor_id => $rows ) {
			$person = self::instructor_person( $instructor_id );
			if ( ( new ClosureNoticeEmail( ClosureNoticeEmail::KEY_REOPENED_INSTRUCTOR, $person, $rows, $closure ) )->send() ) {
				++$sent['instructors'];
			}
			$user_id = (int) ( $person['user_id'] ?? 0 );
			if ( $user_id > 0 && $inbox->add( $user_id, 'booking.closure', $title, [
				'url'        => SectionPage::url( AccountSection::KEY_INSTRUCTOR_URL ),
				'dedupe_key' => $dedupe . ':u' . $user_id,
			] ) > 0 ) {
				++$sent['bells'];
			}
		}

		return $sent;
	}

	/**
	 * One entry per person whose booking a reopened session had: each row
	 * says whether they are booked again (a course date, restored) or need
	 * to book again (their seat was released and the money already moved).
	 *
	 * @param list<array<string, mixed>>            $reopened
	 * @param array<int, array<string, mixed>|null> $described
	 *
	 * @return array<string, array{person: array<string, mixed>, rows: list<array<string, mixed>>, waitlist_rows: list<array<string, mixed>>}>
	 */
	public static function reopened_digests( array $reopened, array $described ): array {
		$entries = [];
		foreach ( $reopened as $result ) {
			$session = $described[ (int) ( $result['session_id'] ?? 0 ) ] ?? null;
			if ( null === $session ) {
				continue;
			}
			$restored = array_flip( array_map( 'intval', (array) ( $result['restored'] ?? [] ) ) );
			foreach ( (array) ( $result['bookings'] ?? [] ) as $booking ) {
				$is_child = (int) ( $booking['parent_booking_id'] ?? 0 ) > 0;
				if ( $is_child && '' === (string) ( $booking['guest_email'] ?? '' ) ) {
					continue;
				}
				$person = $is_child
					? [ 'email' => (string) $booking['guest_email'], 'name' => (string) ( $booking['guest_name'] ?? '' ), 'user_id' => null, 'booked_for' => '' ]
					: self::booking_recipient( $booking );

				$entries[] = [ 'person' => $person, 'row' => self::reopened_row( $session, $booking, $person, isset( $restored[ (int) ( $booking['booking_id'] ?? 0 ) ] ) ) ];
			}
		}
		return self::group_by_person( $entries );
	}

	/**
	 * One "back on" row (pure).
	 *
	 * @param array<string, mixed> $session describe_session() row.
	 * @param array<string, mixed> $booking compact_result() booking row.
	 * @param array<string, mixed> $person  The recipient.
	 *
	 * @return array<string, mixed>
	 */
	public static function reopened_row( array $session, array $booking, array $person, bool $restored ): array {
		if ( $restored ) {
			$line = __( 'You are booked in again — nothing to do.', 'gather-grove-booking' );
		} elseif ( [] !== array_intersect( [ 'card_refunded', 'credit_returned', 'pack_returned', 'session_credit_returned', 'invoice_voided', 'manual_refund', 'refund_failed' ], (array) ( $booking['outcomes'] ?? [] ) ) ) {
			$line = __( 'Your spot was released and your payment returned, as our last email said. Book again to hold a place.', 'gather-grove-booking' );
		} else {
			$line = __( 'Your spot was released. Book again to hold a place.', 'gather-grove-booking' );
		}

		return $session + [
			'booked_for'    => (string) ( $person['booked_for'] ?? '' ),
			'seats'         => max( 1, (int) ( $booking['group_size'] ?? 1 ) ),
			'course'        => (int) ( $booking['enrollment_id'] ?? 0 ) > 0,
			'restored'      => $restored,
			'outcome_lines' => [ $line ],
		];
	}

	/**
	 * "Back on: Vinyasa Flow, Tuesday, October 6" / "4 classes are back on".
	 *
	 * @param list<array<string, mixed>>            $reopened
	 * @param array<int, array<string, mixed>|null> $described
	 */
	private static function reopened_bell_title( array $reopened, array $described ): string {
		if ( 1 === count( $reopened ) ) {
			$row = $described[ (int) $reopened[0]['session_id'] ] ?? null;
			if ( null !== $row ) {
				/* translators: 1: class name, 2: date */
				return sprintf( __( 'Back on: %1$s, %2$s', 'gather-grove-booking' ), (string) $row['class_name'], (string) $row['date'] );
			}
		}
		/* translators: %d: sessions back on the schedule */
		return sprintf( _n( '%d session is back on', '%d sessions are back on', count( $reopened ), 'gather-grove-booking' ), count( $reopened ) );
	}

	/**
	 * @param list<array<string, mixed>> $results
	 *
	 * @return array<int, array<string, mixed>|null>
	 */
	private static function describe_all( array $results ): array {
		$out = [];
		foreach ( $results as $result ) {
			$session_id = (int) ( $result['session_id'] ?? 0 );
			if ( $session_id > 0 && ! array_key_exists( $session_id, $out ) ) {
				$row = SessionCancelNotifier::describe_session( $session_id );
				if ( null !== $row && '' === $row['class_name'] ) {
					// An appointment: name it after its service.
					global $wpdb;
					$service_id        = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT service_id FROM %i WHERE id = %d', DbTables::sessions(), $session_id ) );
					$row['class_name'] = $service_id > 0 ? (string) get_the_title( $service_id ) : '';
				}
				$out[ $session_id ] = $row;
			}
		}
		return $out;
	}
}
