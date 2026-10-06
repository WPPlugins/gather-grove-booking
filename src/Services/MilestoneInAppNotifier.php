<?php
declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\LabelHelper;
use GatherGrove\Booking\Utilities\Logger;

/**
 * In-app milestone notifications — the inbox twin of the email automations.
 *
 * Listens to the same rule-101 attendance actions AttendanceListener does,
 * and writes inbox rows for the "gentle completion/milestone markers" the
 * ecosystem's A.3 rule explicitly allows: a member's first class, and the
 * 10/25/50/100 counts (matching MILESTONE_CLASS_COUNT's thresholds).
 *
 * Two recipients per milestone:
 *  - The MEMBER, about themselves ("You've attended 10 classes!"). Their own
 *    data, no consent question.
 *  - The session's ACTIVE INSTRUCTOR (rule 51: the sub when subbed), so the
 *    person in the room can actually say "hey, that was your tenth class" —
 *    Rob's "instructor progress" ask. This is a staff-operational surface:
 *    instructors already see this member's attendance on their own roster,
 *    so no NEW information crosses a boundary. It is NOT community sharing —
 *    Communities' share_milestones consent governs member-to-member surfaces
 *    and is deliberately not consulted here.
 *
 * Deliberately independent of AutomationConfig: disabling the milestone
 * EMAIL automation should not silence the (much quieter) inbox row. Every
 * write is deduped on a natural key, so re-marked attendance and the
 * SessionCompletionJob/manual double-fire paths can never double-notify.
 */
final class MilestoneInAppNotifier {

	/**
	 * Same thresholds as AttendanceListener::MILESTONES — the two surfaces
	 * must agree on what counts as a milestone.
	 */
	private const MILESTONES = [ 10, 25, 50, 100 ];

	public function register_hooks(): void {
		add_action( 'gather_grove_attendance_marked_attended', [ $this, 'on_attended' ], 20, 4 );
	}

	public function on_attended( int $attendance_id, int $booking_id, int $session_id, ?int $client_id ): void {
		if ( ! $client_id || $client_id <= 0 ) {
			return;
		}

		try {
			$count = $this->count_attended( $client_id );
			if ( 1 !== $count && ! in_array( $count, self::MILESTONES, true ) ) {
				return;
			}

			$client = $this->client_row( $client_id );
			if ( null === $client ) {
				return;
			}

			$session = $this->session_row( $session_id );
			$inbox   = new NotificationInboxService();

			$class_title  = $session && $session->class_id > 0 ? get_the_title( (int) $session->class_id ) : '';
			$class_lower  = mb_strtolower( LabelHelper::class_singular_for( $session ? (int) $session->class_id : 0 ) );
			$plural_lower = mb_strtolower( LabelHelper::class_plural_for( $session ? (int) $session->class_id : 0 ) );

			// The member, about themselves.
			$member_user_id = (int) ( $client->user_id ?? 0 );
			// The member's In-account choice (rule 188) — Milestones sit
			// under News & offers.
			if ( $member_user_id > 0 && ClientChannels::allows( $client_id, 'milestone_class_count', ClientChannels::INBOX ) ) {
				if ( 1 === $count ) {
					$title = sprintf(
						/* translators: %s: the studio's singular class label, lowercased. */
						__( 'You attended your first %s today!', 'gather-grove-booking' ),
						$class_lower
					);
				} else {
					$title = sprintf(
						/* translators: 1: attended count, 2: the studio's plural class label, lowercased. */
						__( 'You’ve attended %1$d %2$s!', 'gather-grove-booking' ),
						$count,
						$plural_lower
					);
				}
				$inbox->add(
					$member_user_id,
					'client.milestone',
					$title,
					[
						'body'       => $class_title,
						'dedupe_key' => 'milestone:client_' . $client_id . ':' . ( 1 === $count ? 'first' : $count ),
					]
				);
			}

			// The active instructor, about their student.
			$instructor_user_id = $session ? $this->active_instructor_user_id( $session ) : 0;
			if ( $instructor_user_id > 0 && $instructor_user_id !== $member_user_id ) {
				$member_name = '' !== (string) $client->name ? (string) $client->name : __( 'A client', 'gather-grove-booking' );
				if ( 1 === $count ) {
					$title = sprintf(
						/* translators: 1: client name, 2: the studio's singular class label, lowercased. */
						__( '%1$s attended their first %2$s', 'gather-grove-booking' ),
						$member_name,
						$class_lower
					);
				} else {
					$title = sprintf(
						/* translators: 1: client name, 2: attended count, 3: the studio's plural class label, lowercased. */
						__( '%1$s just reached %2$d %3$s', 'gather-grove-booking' ),
						$member_name,
						$count,
						$plural_lower
					);
				}
				$inbox->add(
					$instructor_user_id,
					'client.milestone',
					$title,
					[
						'body'       => $class_title,
						'dedupe_key' => 'milestone:client_' . $client_id . ':' . ( 1 === $count ? 'first' : $count ) . ':u' . $instructor_user_id,
					]
				);
			}
		} catch ( \Throwable $e ) {
			// An inbox row must never break attendance marking.
			Logger::error( 'MilestoneInAppNotifier failed', [ 'error' => $e->getMessage() ] );
		}
	}

	private function count_attended( int $client_id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names via DbTables.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*)
				 FROM %i a
				 JOIN %i b ON b.id = a.booking_id
				 WHERE b.client_id = %d
				   AND a.status = %s',
				DbTables::attendance(),
				DbTables::bookings(),
				$client_id,
				'attended'
			)
		);
	}

	private function client_row( int $client_id ): ?object {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name via DbTables.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT user_id, name FROM %i WHERE id = %d',
				DbTables::clients(),
				$client_id
			)
		);

		return $row ?: null;
	}

	private function session_row( int $session_id ): ?object {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name via DbTables.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT class_id, instructor_id, sub_instructor_id, is_substitute FROM %i WHERE id = %d',
				DbTables::sessions(),
				$session_id
			)
		);

		return $row ?: null;
	}

	/**
	 * WP user id of the session's active teacher (rule 51), 0 when unlinked.
	 */
	private function active_instructor_user_id( object $session ): int {
		$instructor_post_id = ( (int) $session->is_substitute ) === 1 && (int) $session->sub_instructor_id > 0
			? (int) $session->sub_instructor_id
			: (int) $session->instructor_id;

		if ( $instructor_post_id <= 0 ) {
			return 0;
		}

		return (int) get_post_meta( $instructor_post_id, 'gg_instructor_user_id', true );
	}
}
