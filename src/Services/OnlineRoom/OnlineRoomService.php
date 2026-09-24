<?php
/**
 * Brings upcoming sessions in line with a facilitator's regular room or a
 * class's online-link setting.
 *
 * New sessions pick their link up automatically (SessionGenerator asks
 * {@see OnlineLinkResolver}). Sessions that already exist are only changed
 * when an admin says so — the "Use this room for upcoming sessions" button
 * on the facilitator and class editors — because booked people may already
 * hold the old link.
 *
 * Scope is strict: status 'scheduled' AND start_datetime in the future. A
 * session that has started or passed is never touched, and the UPDATE
 * repeats that condition so a session that starts mid-run is skipped.
 *
 * Old plugin-created Zoom meetings are DELETED from Zoom, not left behind:
 * `zoom_meeting_id` is the plugin's "we created this" marker (the same one
 * the cancel path deletes by), and a meeting left alive keeps a second,
 * host-less room open that anyone holding the old link can wander into
 * while the facilitator waits in the new one. Deleting makes a stale link
 * fail visibly instead. When Zoom refuses the delete the session is left
 * exactly as it was (and counted), so nothing is orphaned silently; when
 * Zoom is no longer connected at all the session is still moved and the
 * meeting id is logged, since there is nothing left to call.
 *
 * @package GatherGrove\Booking\Services\OnlineRoom
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services\OnlineRoom;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\Calendar\InstructorCalendarFeed;
use GatherGrove\Booking\Services\SessionInstructors;
use GatherGrove\Booking\Services\Zoom\ZoomClient;
use GatherGrove\Booking\Services\Zoom\ZoomClientInterface;
use GatherGrove\Booking\Services\Zoom\ZoomMeetingService;
use GatherGrove\Booking\Utilities\Logger;

final class OnlineRoomService {

	public const SCOPE_INSTRUCTOR = 'instructor';
	public const SCOPE_CLASS      = 'class';

	/**
	 * Hard cap on sessions handled in one run (a year of weekly classes is
	 * ~52; this is generous headroom while keeping a click bounded).
	 */
	private const MAX_ROWS = 500;

	private ?ZoomClientInterface $client;

	private ?ZoomMeetingService $zoom;

	/** @var callable(): string Current UTC time as 'Y-m-d H:i:s'. */
	private $now;

	/**
	 * @param ZoomClientInterface|null $client Injectable for tests; null = real ZoomClient.
	 * @param ZoomMeetingService|null  $zoom   Used to give a session that goes back to
	 *                                         the location default its automatic meeting.
	 * @param callable|null            $now    Injectable clock for tests.
	 */
	public function __construct( ?ZoomClientInterface $client = null, ?ZoomMeetingService $zoom = null, ?callable $now = null ) {
		$this->client = $client;
		$this->zoom   = $zoom;
		$this->now    = $now ?? static fn(): string => gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * Upcoming sessions whose link would change, with the link each one
	 * would get.
	 *
	 * @param string $scope SCOPE_INSTRUCTOR (sessions the facilitator is
	 *                      actually teaching) or SCOPE_CLASS.
	 * @param int    $id    ggrove_instructor or ggrove_class post id.
	 *
	 * @return list<array{session: object, target: array{url: string, source: ?string}}>
	 */
	public function pending( string $scope, int $id ): array {
		$pending = [];

		foreach ( $this->upcoming_sessions( $scope, $id ) as $session ) {
			$target = OnlineLinkResolver::target_for_session( $session );
			if ( null !== $target ) {
				$pending[] = [
					'session' => $session,
					'target'  => $target,
				];
			}
		}

		return $pending;
	}

	/**
	 * Summary for the editor prompt.
	 *
	 * @return array{count: int, meetings: int}
	 */
	public function summary( string $scope, int $id ): array {
		$pending  = $this->pending( $scope, $id );
		$meetings = 0;

		foreach ( $pending as $row ) {
			if ( $this->meeting_id_of( $row['session'] ) !== '' ) {
				++$meetings;
			}
		}

		return [
			'count'    => count( $pending ),
			'meetings' => $meetings,
		];
	}

	/**
	 * Applies the resolved link to every pending upcoming session.
	 *
	 * @return array{updated: int, meetings_deleted: int, failed: int}
	 */
	public function apply( string $scope, int $id ): array {
		$result = [
			'updated'          => 0,
			'meetings_deleted' => 0,
			'failed'           => 0,
		];

		foreach ( $this->pending( $scope, $id ) as $row ) {
			$outcome = $this->apply_to_session( $row['session'], $row['target'] );

			if ( 'failed' === $outcome ) {
				++$result['failed'];
				continue;
			}

			if ( 'skipped' === $outcome ) {
				continue;
			}

			++$result['updated'];
			if ( 'updated_deleted' === $outcome ) {
				++$result['meetings_deleted'];
			}
		}

		Logger::info( 'OnlineRoomService — upcoming sessions updated', [
			'scope' => $scope,
			'id'    => $id,
		] + $result );

		return $result;
	}

	/**
	 * Re-checks one session after an admin edit (instructor, location or
	 * session link changed) and moves it to the link it should now carry.
	 * No-op for sessions the resolver leaves alone.
	 */
	public function reconcile_session( int $session_id ): void {
		$session = $this->get_session( $session_id );

		if ( null === $session || ! $this->is_upcoming( $session ) ) {
			return;
		}

		$target = OnlineLinkResolver::target_for_session( $session );

		if ( null !== $target ) {
			$this->apply_to_session( $session, $target );
		}
	}

	/**
	 * Sets (non-empty $url) or clears ('' ) the admin's own link on one
	 * session. Setting pins it above every other level; clearing hands the
	 * session back to the class / facilitator / location chain.
	 */
	public function set_manual_link( int $session_id, string $url ): void {
		$session = $this->get_session( $session_id );

		if ( null === $session ) {
			return;
		}

		$url = OnlineLinkResolver::sanitize_url( $url );

		if ( '' !== $url ) {
			if ( (string) ( $session->virtual_url ?? '' ) === $url
				&& OnlineLinkResolver::SOURCE_MANUAL === OnlineLinkResolver::effective_source( $session )
			) {
				return;
			}

			$this->apply_to_session(
				$session,
				[ 'url' => $url, 'source' => OnlineLinkResolver::SOURCE_MANUAL ],
				false
			);
			return;
		}

		if ( OnlineLinkResolver::SOURCE_MANUAL !== OnlineLinkResolver::effective_source( $session ) ) {
			return;
		}

		// Clear the pin, then let the chain decide from the location default.
		$location_id = (int) ( $session->location_id ?? 0 );
		$default     = $location_id > 0 ? (string) get_post_meta( $location_id, 'gg_location_virtual_url', true ) : '';

		$this->write( (int) $session->id, $default, '' !== $default ? OnlineLinkResolver::SOURCE_LOCATION : null, false );

		$fresh  = $this->get_session( (int) $session->id );
		$target = null !== $fresh ? OnlineLinkResolver::target_for_session( $fresh ) : null;

		if ( null !== $target ) {
			$this->apply_to_session( $fresh, $target, false );
		} elseif ( null !== $this->zoom ) {
			// Plain location default again — booked people get their
			// automatic meeting back when Zoom is on.
			$this->zoom->ensure_meeting_for_session( (int) $session->id );
		}
	}

	// ---------------------------------------------------------------------------
	// Internals
	// ---------------------------------------------------------------------------

	/**
	 * Moves one session to $target, cleaning up its plugin-created meeting.
	 *
	 * @param object                               $session       gg_sessions row.
	 * @param array{url: string, source: ?string}  $target        Link to write.
	 * @param bool                                 $upcoming_only Repeat the not-started guard in the UPDATE.
	 *
	 * @return string 'updated' | 'updated_deleted' | 'failed' | 'skipped'.
	 */
	private function apply_to_session( object $session, array $target, bool $upcoming_only = true ): string {
		$session_id = (int) $session->id;
		$meeting_id = $this->meeting_id_of( $session );
		$deleted    = false;

		if ( '' !== $meeting_id ) {
			if ( $this->client()->is_configured() ) {
				$result = $this->client()->delete_meeting( $meeting_id );

				if ( is_wp_error( $result ) ) {
					Logger::error( 'OnlineRoomService — Zoom refused the delete; session left unchanged', [
						'session_id' => $session_id,
						'meeting_id' => $meeting_id,
						'error'      => $result->get_error_code(),
					] );
					return 'failed';
				}

				$deleted = true;
			} else {
				Logger::warning( 'OnlineRoomService — Zoom not connected; old meeting left in Zoom', [
					'session_id' => $session_id,
					'meeting_id' => $meeting_id,
				] );
			}
		}

		if ( ! $this->write( $session_id, (string) $target['url'], $target['source'], $upcoming_only ) ) {
			return 'skipped';
		}

		// The instructor calendar feed caches its ICS (with the join link)
		// for 15 minutes; everything else reads virtual_url live.
		$teachers   = SessionInstructors::for_session( $session_id );
		$teachers[] = (int) ( $session->instructor_id ?? 0 );
		foreach ( array_unique( $teachers ) as $instructor_id ) {
			InstructorCalendarFeed::flush( (int) $instructor_id );
		}

		// Back on the location default with people already booked: nothing
		// else would create their meeting (that happens on payment), so ask
		// ZoomMeetingService now. It no-ops unless Zoom is on.
		if ( ! OnlineLinkResolver::is_fixed_source( $target['source'] ) && null !== $this->zoom ) {
			$this->zoom->ensure_meeting_for_session( $session_id );
		}

		return $deleted ? 'updated_deleted' : 'updated';
	}

	/**
	 * Writes the link + source and clears zoom_meeting_id.
	 *
	 * @return bool False when no row changed (e.g. the session started meanwhile).
	 */
	private function write( int $session_id, string $url, ?string $source, bool $upcoming_only ): bool {
		global $wpdb;

		$now = ( $this->now )();

		if ( $upcoming_only ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$rows = $wpdb->query( $wpdb->prepare(
				"UPDATE %i
				 SET virtual_url = %s, virtual_url_source = NULLIF( %s, '' ), zoom_meeting_id = NULL, updated_at = %s
				 WHERE id = %d AND status = 'scheduled' AND start_datetime > %s",
				DbTables::sessions(),
				$url,
				(string) $source,
				$now,
				$session_id,
				$now
			) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$rows = $wpdb->query( $wpdb->prepare(
				"UPDATE %i
				 SET virtual_url = %s, virtual_url_source = NULLIF( %s, '' ), zoom_meeting_id = NULL, updated_at = %s
				 WHERE id = %d",
				DbTables::sessions(),
				$url,
				(string) $source,
				$now,
				$session_id
			) );
		}

		return is_int( $rows ) && $rows > 0;
	}

	/**
	 * Scheduled, not-yet-started class sessions in scope, soonest first.
	 *
	 * @return list<object>
	 */
	private function upcoming_sessions( string $scope, int $id ): array {
		global $wpdb;

		if ( $id <= 0 ) {
			return [];
		}

		$now   = ( $this->now )();
		$table = DbTables::sessions();

		if ( self::SCOPE_CLASS === $scope ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT * FROM %i
				 WHERE class_id = %d AND status = 'scheduled' AND start_datetime > %s
				 ORDER BY start_datetime ASC
				 LIMIT %d",
				$table,
				$id,
				$now,
				self::MAX_ROWS
			) );
		} elseif ( self::SCOPE_INSTRUCTOR === $scope ) {
			// The person actually teaching (rule 51): the lead when there is
			// no substitute, the substitute when there is one.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT * FROM %i
				 WHERE class_id > 0 AND status = 'scheduled' AND start_datetime > %s
				   AND ( ( is_substitute = 0 AND instructor_id = %d )
				      OR ( is_substitute = 1 AND sub_instructor_id = %d ) )
				 ORDER BY start_datetime ASC
				 LIMIT %d",
				$table,
				$now,
				$id,
				$id,
				self::MAX_ROWS
			) );
		} else {
			return [];
		}

		return is_array( $rows ) ? array_values( $rows ) : [];
	}

	private function is_upcoming( object $session ): bool {
		return 'scheduled' === (string) ( $session->status ?? '' )
			&& (string) ( $session->start_datetime ?? '' ) > ( $this->now )();
	}

	private function get_session( int $session_id ): ?object {
		global $wpdb;

		if ( $session_id <= 0 ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( $wpdb->prepare(
			'SELECT * FROM %i WHERE id = %d',
			DbTables::sessions(),
			$session_id
		) );

		return $row ?: null;
	}

	private function meeting_id_of( object $session ): string {
		$id = $session->zoom_meeting_id ?? null;

		return ( null === $id || '' === (string) $id || '0' === (string) $id ) ? '' : (string) $id;
	}

	private function client(): ZoomClientInterface {
		if ( null === $this->client ) {
			$this->client = new ZoomClient();
		}

		return $this->client;
	}
}
