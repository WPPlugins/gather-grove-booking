<?php
declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\Logger;

/**
 * Birthday inbox rows, swept daily alongside the birthday-greeting emails.
 *
 * Two recipients per birthday:
 *  - The MEMBER: a birthday line in their own inbox, mirroring the
 *    birthday_greeting email (but independent of that automation's toggle —
 *    an inbox row is quiet enough to not need the same opt-in machinery).
 *  - The member's CURRENT INSTRUCTORS — the "it's Maya's birthday today"
 *    heads-up that lets a teacher actually say it in class. "Current" =
 *    taught them a confirmed booking inside the last 90 days, or leads a
 *    class they hold an active enrollment in. Staff already see birthday
 *    on the admin client profile; this surfaces it at the moment it matters.
 *
 * Birthday column note: gg_clients carries BOTH `date_of_birth` (base
 * schema; written by household dependents + migrations) and `birthday`
 * (Upgrader-added; written by the client dashboard, the admin profile, and
 * REST). Everything here matches on COALESCE(birthday, date_of_birth) so
 * both populations are covered — the same fix applied to the email sweep.
 *
 * Dedupe keys carry the year, so the same person is celebrated again next
 * year and never twice within one.
 */
final class BirthdayInAppNotifier {

	/**
	 * How far back a confirmed booking still counts as "their instructor".
	 */
	private const RECENT_DAYS = 90;

	/**
	 * Run once per day from AutomationDailySweepJob.
	 */
	public function sweep(): void {
		global $wpdb;

		// DATE_FORMAT's %m / %d are literal MySQL format specifiers, so they
		// are %%-escaped for prepare(); the only placeholder is the table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, user_id, name
				 FROM %i
				 WHERE COALESCE( birthday, date_of_birth ) IS NOT NULL
				   AND DATE_FORMAT( COALESCE( birthday, date_of_birth ), '%%m-%%d' ) = DATE_FORMAT( CURDATE(), '%%m-%%d' )",
				DbTables::clients()
			)
		);

		if ( empty( $rows ) ) {
			return;
		}

		$inbox = new NotificationInboxService();
		$year  = (int) gmdate( 'Y' );

		foreach ( $rows as $client ) {
			$client_id = (int) ( $client->id ?? 0 );
			if ( $client_id <= 0 ) {
				continue;
			}

			try {
				$member_user_id = (int) ( $client->user_id ?? 0 );
				// The member's In-account choice (rule 188).
				if ( $member_user_id > 0 && ClientChannels::allows( $client_id, 'birthday_greeting', ClientChannels::INBOX ) ) {
					$inbox->add(
						$member_user_id,
						'client.birthday',
						__( 'Happy birthday from all of us!', 'gather-grove-booking' ),
						[ 'dedupe_key' => 'birthday:' . $year . ':client_' . $client_id ]
					);
				}

				$name = '' !== (string) ( $client->name ?? '' )
					? (string) $client->name
					: __( 'One of your clients', 'gather-grove-booking' );

				foreach ( $this->current_instructor_user_ids( $client_id ) as $instructor_user_id ) {
					if ( $instructor_user_id === $member_user_id ) {
						continue;
					}
					$inbox->add(
						$instructor_user_id,
						'client.birthday',
						sprintf(
							/* translators: %s: client name. */
							__( 'It’s %s’s birthday today', 'gather-grove-booking' ),
							$name
						),
						[ 'dedupe_key' => 'birthday:' . $year . ':client_' . $client_id . ':u' . $instructor_user_id ]
					);
				}
			} catch ( \Throwable $e ) {
				Logger::error( 'BirthdayInAppNotifier: client sweep failed', [ 'client_id' => $client_id, 'error' => $e->getMessage() ] );
			}
		}
	}

	/**
	 * WP user ids of the instructors currently teaching this client: active
	 * teachers (rule 51) of sessions they held a confirmed booking on in the
	 * last RECENT_DAYS, plus leads of classes they're actively enrolled in.
	 *
	 * @return int[]
	 */
	private function current_instructor_user_ids( int $client_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names via DbTables.
		$session_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT DISTINCT s.instructor_id, s.sub_instructor_id, s.is_substitute
				 FROM %i b
				 JOIN %i s ON s.id = b.session_id
				 WHERE b.client_id = %d
				   AND b.status = %s
				   AND s.start_datetime >= DATE_SUB( UTC_TIMESTAMP(), INTERVAL %d DAY )',
				DbTables::bookings(),
				DbTables::sessions(),
				$client_id,
				'confirmed',
				self::RECENT_DAYS
			)
		) ?: [];

		$instructor_post_ids = [];
		foreach ( $session_rows as $row ) {
			$active = ( 1 === (int) $row->is_substitute && (int) $row->sub_instructor_id > 0 )
				? (int) $row->sub_instructor_id
				: (int) $row->instructor_id;
			if ( $active > 0 ) {
				$instructor_post_ids[] = $active;
			}
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name via DbTables.
		$enrolled_class_ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT class_id FROM %i WHERE client_id = %d AND status = %s',
				DbTables::enrollments(),
				$client_id,
				'active'
			)
		) ?: [];

		foreach ( $enrolled_class_ids as $class_id ) {
			$lead = (int) get_post_meta( (int) $class_id, 'gg_class_instructor_id', true );
			if ( $lead > 0 ) {
				$instructor_post_ids[] = $lead;
			}
		}

		$user_ids = [];
		foreach ( array_unique( $instructor_post_ids ) as $post_id ) {
			$user_id = (int) get_post_meta( $post_id, 'gg_instructor_user_id', true );
			if ( $user_id > 0 ) {
				$user_ids[] = $user_id;
			}
		}

		return array_values( array_unique( $user_ids ) );
	}
}
