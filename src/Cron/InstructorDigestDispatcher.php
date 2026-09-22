<?php
/**
 * Schedules and dispatches daily/weekly instructor booking digest emails.
 *
 * Two WP-Cron events:
 *   gather_grove_instructor_daily_digest  — fires daily at 7 AM studio time
 *   gather_grove_instructor_weekly_digest — fires weekly on Monday at 7 AM
 *
 * CronManager::init() calls InstructorDigestDispatcher::init().
 * CronManager::deactivate() calls InstructorDigestDispatcher::deactivate().
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Cron;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Notifications\InstructorDigestEmail;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\Logger;

final class InstructorDigestDispatcher {

	public const HOOK_DAILY  = 'gather_grove_instructor_daily_digest';
	public const HOOK_WEEKLY = 'gather_grove_instructor_weekly_digest';

	/**
	 * Registers wp_loaded callback for scheduling and hooks the digest actions.
	 */
	public function init(): void {
		add_action( 'wp_loaded', [ $this, 'schedule_events' ] );
		add_action( self::HOOK_DAILY,  [ $this, 'send_daily_digests' ] );
		add_action( self::HOOK_WEEKLY, [ $this, 'send_weekly_digests' ] );
	}

	/**
	 * Schedules both digest cron events if not already queued.
	 */
	public function schedule_events(): void {
		$timezone = DateTimeHelper::get_site_timezone();

		if ( ! wp_next_scheduled( self::HOOK_DAILY ) ) {
			try {
				$tz       = new \DateTimeZone( $timezone );
				$now      = new \DateTime( 'now', $tz );
				$next_7am = new \DateTime( 'today 07:00:00', $tz );
				if ( $now >= $next_7am ) {
					$next_7am->modify( '+1 day' );
				}
				wp_schedule_event( $next_7am->getTimestamp(), 'daily', self::HOOK_DAILY );
			} catch ( \Throwable $e ) {
				Logger::error(
					'InstructorDigestDispatcher: failed to schedule daily digest.',
					[ 'error' => $e->getMessage() ]
				);
			}
		}

		if ( ! wp_next_scheduled( self::HOOK_WEEKLY ) ) {
			try {
				$tz          = new \DateTimeZone( $timezone );
				$next_monday = new \DateTime( 'next monday 07:00:00', $tz );
				wp_schedule_event( $next_monday->getTimestamp(), 'weekly', self::HOOK_WEEKLY );
			} catch ( \Throwable $e ) {
				Logger::error(
					'InstructorDigestDispatcher: failed to schedule weekly digest.',
					[ 'error' => $e->getMessage() ]
				);
			}
		}
	}

	/**
	 * Sends daily digests for all instructors with cadence = 'daily'.
	 */
	public function send_daily_digests(): void {
		$this->send_digests( 'daily', '-1 day' );
	}

	/**
	 * Sends weekly digests for all instructors with cadence = 'weekly'.
	 */
	public function send_weekly_digests(): void {
		$this->send_digests( 'weekly', '-1 week' );
	}

	/**
	 * Clears both scheduled digest events. Called from CronManager::deactivate().
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::HOOK_DAILY );
		wp_clear_scheduled_hook( self::HOOK_WEEKLY );
	}

	// -------------------------------------------------------------------------
	// Private
	// -------------------------------------------------------------------------

	/**
	 * Queries instructors with the given cadence and sends each a digest email
	 * covering bookings created since $since.
	 *
	 * @param string $cadence 'daily' or 'weekly'.
	 * @param string $since   Relative date string for DateTime::modify(), e.g. '-1 day'.
	 */
	private function send_digests( string $cadence, string $since ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$instructors = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_title
				 FROM {$wpdb->prefix}posts p
				 INNER JOIN {$wpdb->prefix}postmeta pm
					ON p.ID = pm.post_id
					AND pm.meta_key = 'gg_instructor_notification_cadence'
				 WHERE p.post_type   = 'ggrove_instructor'
				   AND p.post_status = 'publish'
				   AND pm.meta_value = %s",
				$cadence
			)
		);

		if ( empty( $instructors ) ) {
			return;
		}

		$since_dt = ( new \DateTime( $since ) )->format( 'Y-m-d H:i:s' );

		foreach ( $instructors as $instructor ) {
			$this->send_digest_for_instructor( $instructor, $since_dt, $cadence );
		}
	}

	/**
	 * Sends a single digest email for one instructor.
	 *
	 * @param object $instructor Instructor row with ID and post_title.
	 * @param string $since_dt   UTC datetime cutoff string (Y-m-d H:i:s).
	 * @param string $cadence    'daily' or 'weekly'.
	 */
	private function send_digest_for_instructor( object $instructor, string $since_dt, string $cadence ): void {
		global $wpdb;

		// Team Teaching: include co-taught sessions (active lead / sub / co).
		// The WHERE below is the literal form of the shared "assigned"
		// predicate — lead-when-not-subbed OR active substitute OR junction
		// co-instructor — written identically in InstructorDashboardWidget,
		// InstructorClassesTab and InstructorCalendarFeed; the id is bound
		// once per branch.
		$iid = (int) $instructor->ID;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$bookings = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT b.*,
					p.post_title  AS class_name,
					s.start_datetime,
					s.capacity,
					lp.post_title AS location_name,
					( SELECT COUNT(*)
					  FROM %i b2
					  WHERE b2.session_id = b.session_id
						AND b2.status = 'confirmed'
					) AS enrolled
				 FROM %i b
				 INNER JOIN %i s
					ON b.session_id = s.id
				 INNER JOIN {$wpdb->prefix}posts p
					ON s.class_id = p.ID
				 LEFT JOIN {$wpdb->prefix}posts lp
					ON s.location_id = lp.ID
				 WHERE ( ( s.is_substitute = 0 AND s.instructor_id = %d )
				   OR ( s.is_substitute = 1 AND s.sub_instructor_id = %d )
				   OR EXISTS ( SELECT 1 FROM %i si WHERE si.session_id = s.id AND si.instructor_id = %d ) )
				   AND b.status        = 'confirmed'
				   AND b.created_at   >= %s
				 ORDER BY s.start_datetime ASC, b.created_at ASC",
				DbTables::bookings(),
				DbTables::bookings(),
				DbTables::sessions(),
				$iid,
				$iid,
				DbTables::session_instructors(),
				$iid,
				$since_dt
			)
		);

		if ( empty( $bookings ) ) {
			return;
		}

		// Resolve instructor email.
		$email = (string) get_post_meta( $instructor->ID, 'gg_instructor_email', true );

		if ( empty( $email ) ) {
			$user_id = (int) get_post_meta( $instructor->ID, 'gg_instructor_user_id', true );
			if ( $user_id ) {
				$user = get_user_by( 'id', $user_id );
				if ( $user ) {
					$email = $user->user_email;
				}
			}
		}

		if ( empty( $email ) ) {
			Logger::info(
				'InstructorDigestDispatcher: no email address — digest skipped.',
				[ 'instructor_id' => $instructor->ID ]
			);
			return;
		}

		$digest = new InstructorDigestEmail(
			(int) $instructor->ID,
			$instructor->post_title,
			$bookings,
			$cadence,
			$email
		);
		$digest->send();

		Logger::info(
			'Instructor digest sent.',
			[
				'instructor_id' => $instructor->ID,
				'cadence'       => $cadence,
				'bookings'      => count( $bookings ),
			]
		);
	}
}
