<?php
declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\Logger;

/**
 * The in-app notification store — rows a person sees in their portal Inbox.
 *
 * Distinct from `gg_notifications_log` (the outbound email/SMS audit trail):
 * this table is recipient-facing state with read/dismiss lifecycle, not a
 * delivery record. Recipients are WP user ids, NOT gg_clients ids (rule 35
 * does not apply here) — notifications go to anyone who can log in, including
 * instructors, and sibling plugins speak WP user ids on every seam.
 *
 * Writers: Booking's own milestone/birthday emitters, and sibling plugins via
 * `PublicApi\Notify` (never this class directly — the facade is the contract).
 *
 * Lifecycle: a row is "unread" until read_at is stamped ("Mark all read" or a
 * future per-row read), and visible until dismissed_at is stamped. Dismissed
 * rows are kept, not deleted — they are cheap, and "un-dismiss" or an
 * audit view stays possible. A retention sweep can prune later if volume
 * ever warrants it.
 */
final class NotificationInboxService {

	/**
	 * Default page size for the inbox panel.
	 */
	public const DEFAULT_LIMIT = 20;

	/**
	 * Insert a notification.
	 *
	 * @param int    $recipient_user_id WP user id of the person to notify.
	 * @param string $kind              Dot-separated kind (activity-events
	 *                                  naming convention, e.g. 'client.milestone',
	 *                                  'space.mentioned').
	 * @param string $title             Short human line, plain text.
	 * @param array{body?:string,url?:string,dedupe_key?:string} $args Optional
	 *        body (plain text), url (where clicking the row goes), and a
	 *        dedupe_key — a natural key under a UNIQUE index, so retry paths
	 *        and double-fired hooks can never double-notify.
	 * @return int New row id, or 0 when skipped (deduped / invalid / storage
	 *             unavailable).
	 */
	public function add( int $recipient_user_id, string $kind, string $title, array $args = [] ): int {
		global $wpdb;

		$title = trim( $title );
		if ( $recipient_user_id <= 0 || '' === $kind || '' === $title ) {
			return 0;
		}

		$dedupe = isset( $args['dedupe_key'] ) ? substr( (string) $args['dedupe_key'], 0, 191 ) : '';

		if ( '' !== $dedupe ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name via DbTables.
			$existing = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT id FROM %i WHERE dedupe_key = %s',
					DbTables::notifications(),
					$dedupe
				)
			);
			if ( null !== $existing ) {
				return 0;
			}
		}

		// Kind keeps the activity-events dot convention; everything else is
		// stripped so a sibling bug can't smuggle markup into the column.
		$kind = substr( (string) preg_replace( '/[^a-z0-9._-]/', '', strtolower( $kind ) ), 0, 64 );
		if ( '' === $kind ) {
			return 0;
		}

		$inserted = $wpdb->insert(
			DbTables::notifications(),
			[
				'recipient_user_id' => $recipient_user_id,
				'kind'              => $kind,
				'title'             => substr( wp_strip_all_tags( $title ), 0, 255 ),
				'body'              => wp_strip_all_tags( (string) ( $args['body'] ?? '' ) ),
				'url'               => esc_url_raw( (string) ( $args['url'] ?? '' ) ),
				'dedupe_key'        => '' !== $dedupe ? $dedupe : null,
				'created_at'        => gmdate( 'Y-m-d H:i:s' ),
			],
			[ '%d', '%s', '%s', '%s', '%s', '%s', '%s' ]
		);

		if ( false === $inserted ) {
			// A UNIQUE-key race on dedupe_key lands here too — both are
			// "did not notify", and neither may break the calling hook.
			Logger::debug( 'NotificationInboxService: insert skipped', [ 'kind' => $kind, 'recipient' => $recipient_user_id ] );
			return 0;
		}

		$notification_id = (int) $wpdb->insert_id;

		/**
		 * The bell recorded something new (PWA spec P4).
		 *
		 * 🔑 **Fired only after a successful insert**, which is what makes it
		 * safe to hang a push off: every dedupe path above returns before this
		 * line, so a retried job that produced no new bell row produces no
		 * second buzz either. The dedupe was already the right shape; this hook
		 * simply inherits it rather than needing one of its own.
		 *
		 * ⚠ A statement that a notification exists — not an instruction to
		 * deliver it anywhere. A consumer decides for itself which kinds are
		 * worth a lock screen, and the answer for most of them is none.
		 *
		 * @param int    $recipient_user_id WP user id.
		 * @param string $kind              Sanitized notification kind.
		 * @param string $title             The row's title.
		 * @param array  $args              body / url / dedupe_key as supplied.
		 * @param int    $notification_id   The stored row id.
		 */
		do_action( 'gather_grove/booking/notified', $recipient_user_id, $kind, $title, $args, $notification_id );

		return $notification_id;
	}

	/**
	 * The viewer's notifications, newest first, dismissed rows excluded.
	 *
	 * @return array<int, object{id:int|string, kind:string, title:string, body:string, url:string, created_at:string, read_at:?string}>
	 */
	public function list_for( int $user_id, int $limit = self::DEFAULT_LIMIT ): array {
		global $wpdb;

		if ( $user_id <= 0 ) {
			return [];
		}

		$limit = max( 1, min( 100, $limit ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name via DbTables.
		return $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, kind, title, body, url, created_at, read_at
				 FROM %i
				 WHERE recipient_user_id = %d
				   AND dismissed_at IS NULL
				 ORDER BY created_at DESC, id DESC
				 LIMIT %d',
				DbTables::notifications(),
				$user_id,
				$limit
			)
		) ?: [];
	}

	public function unread_count( int $user_id ): int {
		global $wpdb;

		if ( $user_id <= 0 ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name via DbTables.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i
				 WHERE recipient_user_id = %d
				   AND dismissed_at IS NULL
				   AND read_at IS NULL',
				DbTables::notifications(),
				$user_id
			)
		);
	}

	/**
	 * Stamp every visible row read for this user.
	 */
	public function mark_all_read( int $user_id ): void {
		global $wpdb;

		if ( $user_id <= 0 ) {
			return;
		}

		$ids = $this->unread_ids_for_report( $user_id, 0 );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name via DbTables.
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i
				 SET read_at = %s
				 WHERE recipient_user_id = %d
				   AND read_at IS NULL',
				DbTables::notifications(),
				gmdate( 'Y-m-d H:i:s' ),
				$user_id
			)
		);

		$this->report_lifecycle( $ids, 'read' );
	}

	/**
	 * Stamp one row read — or every row, when no id is given.
	 *
	 * The per-row read the class docblock promised. Ownership is enforced IN
	 * the WHERE, same as dismiss(): someone else's row id stamps nothing and
	 * returns 0, indistinguishable from a row that does not exist. A dismissed
	 * row is never stamped here — dismiss() already COALESCEd its read_at, so
	 * `read_at IS NULL` excludes it for free.
	 *
	 * @param int $notification_id Row to stamp; 0 stamps every unread row.
	 * @return int Rows stamped.
	 */
	public function mark_read( int $user_id, int $notification_id = 0 ): int {
		global $wpdb;

		if ( $user_id <= 0 || $notification_id < 0 ) {
			return 0;
		}

		$ids = $this->unread_ids_for_report( $user_id, $notification_id );

		// One literal: the optional id filter switches itself off at 0.
		$stamped = (int) $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i
				 SET read_at = %s
				 WHERE recipient_user_id = %d
				   AND read_at IS NULL
				   AND ( %d = 0 OR id = %d )',
				DbTables::notifications(),
				gmdate( 'Y-m-d H:i:s' ),
				$user_id,
				$notification_id,
				$notification_id
			)
		);

		if ( $stamped > 0 ) {
			$this->report_lifecycle( $ids, 'read' );
		}
		return $stamped;
	}

	/**
	 * Dismiss one notification. Ownership is enforced IN the WHERE — a row id
	 * belonging to someone else updates nothing and returns false, the same
	 * answer as a row that does not exist (no existence oracle).
	 */
	public function dismiss( int $user_id, int $notification_id ): bool {
		global $wpdb;

		if ( $user_id <= 0 || $notification_id <= 0 ) {
			return false;
		}

		$now = gmdate( 'Y-m-d H:i:s' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name via DbTables.
		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i
				 SET dismissed_at = %s, read_at = COALESCE( read_at, %s )
				 WHERE id = %d
				   AND recipient_user_id = %d
				   AND dismissed_at IS NULL',
				DbTables::notifications(),
				$now,
				$now,
				$notification_id,
				$user_id
			)
		);

		$dismissed = 1 === (int) $updated;
		if ( $dismissed ) {
			$this->report_lifecycle( array( $notification_id ), 'dismissed' );
		}
		return $dismissed;
	}

	/** At most this many rows are reported read by one "Mark all read". */
	private const REPORT_MAX = 200;

	/**
	 * The unread `booking.*` rows a read is about to stamp — only when
	 * somebody listens for delivery reports (rule 189), so a site without
	 * Pulse spends no query on it.
	 *
	 * @return list<int>
	 */
	private function unread_ids_for_report( int $user_id, int $notification_id ): array {
		global $wpdb;

		if ( ! \GatherGrove\Booking\Automations\MessageHandshake::delivery_listened() ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name via DbTables.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM %i
				 WHERE recipient_user_id = %d
				   AND read_at IS NULL
				   AND kind LIKE %s
				   AND ( %d = 0 OR id = %d )
				 ORDER BY id DESC
				 LIMIT %d',
				DbTables::notifications(),
				$user_id,
				$wpdb->esc_like( 'booking.' ) . '%',
				$notification_id,
				$notification_id,
				self::REPORT_MAX
			)
		);

		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * Tells the suite's message log a person read / dismissed In-account
	 * rows Booking wrote (rule 189). The log matches them by row id.
	 *
	 * @param array<int, int> $ids Row ids.
	 */
	private function report_lifecycle( array $ids, string $status ): void {
		if ( array() === $ids || ! \GatherGrove\Booking\Automations\MessageHandshake::delivery_listened() ) {
			return;
		}
		$at = gmdate( 'Y-m-d H:i:s' );
		foreach ( $ids as $id ) {
			\GatherGrove\Booking\Automations\MessageHandshake::report_delivery(
				'',
				array(
					'channel'     => ClientChannels::INBOX,
					'status'      => $status,
					'item_id'     => (int) $id,
					'occurred_at' => $at,
				)
			);
		}
	}
}
