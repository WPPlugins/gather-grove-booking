<?php
/**
 * Chases sub requests nobody has picked up yet.
 *
 * The unclaimed request is the real failure mode of the whole feature. Before
 * it existed, a teacher told the manager directly and she knew immediately; a
 * request sitting quietly in a table while the class creeps closer is strictly
 * worse than that. So the ladder exists to make silence impossible.
 *
 * 🚫 It deliberately never cancels anything. The feature exists so a class does
 * NOT have to be cancelled when a teacher can't make it — a rung that cancelled
 * it automatically would invert the point, act on booked clients with nobody in
 * the loop, and fire hardest exactly when the manager is away on holiday, which
 * is the scenario it was built for. The last rung hands a person the decision.
 *
 * @package GatherGrove\Booking\Cron
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Cron;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\SubRequestService;
use GatherGrove\Booking\Utilities\Logger;

final class SubRequestEscalationJob {

	/**
	 * Walks every open request whose class is close enough to chase.
	 *
	 * Called by WP-Cron via the gather_grove_escalate_sub_requests hook.
	 */
	public function run(): void {
		$due = SubRequestService::due_for_escalation();

		if ( empty( $due ) ) {
			return;
		}

		$fired = 0;

		foreach ( $due as $row ) {
			$rung = self::rung_for( (string) $row->start_datetime, (string) ( $row->last_escalated_at ?? '' ) );

			if ( null === $rung ) {
				continue;
			}

			/**
			 * A rung fired and the class is still uncovered.
			 * SubRequestNotifier re-shouts to the team and tells the manager.
			 */
			do_action( 'gather_grove_sub_escalated', (int) $row->id, (int) $row->session_id, $rung );

			self::stamp( (int) $row->id );
			++$fired;
		}

		if ( $fired > 0 ) {
			Logger::info( 'SubRequestEscalationJob: chased unclaimed sub requests', [
				'count' => $fired,
			] );
		}
	}

	/**
	 * Which rung applies right now, or null when none is newly due.
	 *
	 * Returns the *tightest* rung the class has crossed — a request raised two
	 * hours before the class should sound like a two-hour problem, not open at
	 * the 120-hour rung and climb down politely. Each rung fires at most once
	 * per request, guarded by last_escalated_at: without that, an hourly cron
	 * would re-shout every hour for five days, and the team would learn to
	 * ignore it.
	 *
	 * @param string $start_utc         Session start (UTC, DB format).
	 * @param string $last_escalated_at Previous stamp, '' when never chased.
	 * @return int|null Hours-out rung, or null.
	 */
	public static function rung_for( string $start_utc, string $last_escalated_at ): ?int {
		$start = strtotime( $start_utc . ' UTC' );
		if ( false === $start ) {
			return null;
		}

		$hours_left = ( $start - time() ) / HOUR_IN_SECONDS;
		if ( $hours_left <= 0 ) {
			return null;
		}

		// Tightest rung already crossed.
		$rung = null;
		foreach ( SubRequestService::ESCALATION_HOURS as $candidate ) {
			if ( $hours_left <= $candidate ) {
				$rung = $candidate;
			}
		}

		if ( null === $rung ) {
			return null;
		}

		// Already chased at this rung or a tighter one? Stay quiet.
		if ( '' !== $last_escalated_at ) {
			$last = strtotime( $last_escalated_at . ' UTC' );
			if ( false !== $last ) {
				$hours_left_then = ( $start - $last ) / HOUR_IN_SECONDS;
				$previous        = null;
				foreach ( SubRequestService::ESCALATION_HOURS as $candidate ) {
					if ( $hours_left_then <= $candidate ) {
						$previous = $candidate;
					}
				}
				if ( null !== $previous && $previous <= $rung ) {
					return null;
				}
			}
		}

		return $rung;
	}

	private static function stamp( int $request_id ): void {
		global $wpdb;

		$wpdb->update(
			DbTables::sub_requests(),
			[
				'last_escalated_at' => gmdate( 'Y-m-d H:i:s' ),
				'updated_at'        => gmdate( 'Y-m-d H:i:s' ),
			],
			[ 'id' => $request_id ],
			[ '%s', '%s' ],
			[ '%d' ]
		);
	}
}
