<?php
/**
 * Waitlist queue management.
 *
 * Handles joining the waitlist, promoting the next person when a seat opens,
 * accepting a waitlist offer, and expiring un-claimed offers via cron.
 *
 * @see GatherGrove\Booking\Services\BookingService  — calls promote_next() post-cancellation.
 * @see GatherGrove\Booking\Cron\CronManager         — schedules expire_stale_notifications().
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\Logger;
use GatherGrove\Booking\Utilities\Uuid;

defined( 'ABSPATH' ) || exit;

final class WaitlistService {

	// ---------------------------------------------------------------------------
	// Offer tokens — authenticate "claim your spot" email links
	// ---------------------------------------------------------------------------

	/**
	 * Hashes a waitlist row's identity so the offer email URL can prove the
	 * visitor actually received the notification without requiring login.
	 *
	 * Binds to the row's notified_at timestamp so the token invalidates if
	 * the row is rolled back to 'waiting' and re-promoted later (promote_next
	 * clears notified_at on rollback and writes a fresh value on the next
	 * promotion). Matches the public-invoice token pattern in rule 63.
	 *
	 * @param int    $waitlist_id  gg_waitlist.id.
	 * @param string $notified_at  UTC timestamp string from the row.
	 */
	public static function generate_offer_token( int $waitlist_id, string $notified_at ): string {
		return wp_hash( $waitlist_id . '|' . $notified_at . '|waitlist_offer' );
	}

	/**
	 * Verifies a waitlist offer token against its row.
	 *
	 * Returns the full row (session_id, client_id, guest_email, guest_name,
	 * status, notified_at, accept_by) when the token matches AND the row is
	 * still in 'notified' status — so callers can trust the return to
	 * prefill form fields and unlock the held-seat path. Returns null on any
	 * failure (row missing, status drift, hash mismatch).
	 *
	 * Uses hash_equals for constant-time comparison.
	 *
	 * @param int    $waitlist_id  gg_waitlist.id from the email URL.
	 * @param string $token        Hash from the email URL.
	 *
	 * @return object|null
	 */
	public static function verify_offer_token( int $waitlist_id, string $token ): ?object {
		global $wpdb;

		if ( $waitlist_id <= 0 || '' === $token ) {
			return null;
		}

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, session_id, client_id, guest_email, guest_name,
				        status, notified_at, accept_by
				 FROM %i
				 WHERE id = %d",
				DbTables::waitlist(),
				$waitlist_id
			)
		);

		if ( ! $row || 'notified' !== $row->status || empty( $row->notified_at ) ) {
			return null;
		}

		$expected = self::generate_offer_token( (int) $row->id, (string) $row->notified_at );

		if ( ! hash_equals( $expected, $token ) ) {
			return null;
		}

		return $row;
	}

	// ---------------------------------------------------------------------------
	// Public API
	// ---------------------------------------------------------------------------

	/**
	 * Adds a client or guest to the waitlist for a session.
	 *
	 * Prevents duplicate entries: if the client_id or guest_email already has a
	 * 'waiting' row for this session, the existing row ID is returned without
	 * creating a duplicate.
	 *
	 * Position is MAX(position) + 1 for the session, or 1 if the waitlist is empty.
	 *
	 * @param int         $session_id  Row ID in gg_sessions.
	 * @param int|null    $client_id   gg_clients.id, or null for guests.
	 * @param string      $guest_email Guest email (required when client_id is null).
	 * @param string      $guest_name  Guest display name.
	 *
	 * @return int  Inserted row ID, or existing row ID on duplicate, or 0 on failure.
	 */
	public function add_to_waitlist(
		int $session_id,
		?int $client_id,
		string $guest_email,
		string $guest_name
	): int {
		global $wpdb;

		if ( $session_id <= 0 ) {
			return 0;
		}

		// --- Duplicate guard (non-locking read) ---
		$existing_id = $this->get_existing_waitlist_id( $session_id, $client_id, $guest_email );
		if ( $existing_id > 0 ) {
			return $existing_id;
		}

		// --- Determine next position ---
		$max_position = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE( MAX(position), 0 ) FROM %i WHERE session_id = %d",
				DbTables::waitlist(),
				$session_id
			)
		);
		$position = $max_position + 1;

		// --- Insert waitlist row ---
		$data = [
			'uuid'        => Uuid::generate(),
			'session_id'  => $session_id,
			'client_id'   => $client_id,
			'guest_email' => '' !== $guest_email ? sanitize_email( $guest_email ) : null,
			'guest_name'  => '' !== $guest_name  ? sanitize_text_field( $guest_name ) : null,
			'position'    => $position,
			'status'      => 'waiting',
		];

		$result = $wpdb->insert( DbTables::waitlist(), $data );

		if ( false === $result ) {
			Logger::error( 'Failed to insert waitlist row', [
				'session_id' => $session_id,
				'client_id'  => $client_id,
				'error'      => $wpdb->last_error,
			] );
			return 0;
		}

		$waitlist_id = (int) $wpdb->insert_id;

		// Post-insert action — NotificationService hooks here to send the
		// "you've been added to the waitlist" confirmation email. Only fires
		// for genuinely new rows; the duplicate-guard early-return above
		// skips this so a re-join attempt does not re-send the email.
		do_action( 'gather_grove_waitlist_joined', $waitlist_id, $session_id, $client_id );

		// Activity stream (activity-events.md §2). Silent for guest joins —
		// a row with only guest_email has no Member the event could be about,
		// and emit() no-ops on the non-positive id. Demand always reads low
		// here as a result; count gg_waitlist for that, not this stream.
		// `(int) null` is 0, which is exactly the guest case — resolve() takes
		// an int and emit() no-ops on the non-positive result it returns.
		ActivityEmitter::waitlist_joined(
			ActivityEmitter::resolve_user_id_from_client_id( (int) $client_id ),
			$session_id,
			$waitlist_id,
			$position
		);

		return $waitlist_id;
	}

	/**
	 * Promotes the next 'waiting' person for a session AND holds the seat
	 * for them by incrementing gg_sessions.seats_taken.
	 *
	 * Finds the lowest-position 'waiting' row, sets its status to 'notified',
	 * records notified_at = NOW(), sets accept_by based on the
	 * booking.waitlist_accept_window_hours setting, and atomically re-takes
	 * the seat that just opened so the session reads as full to the public
	 * while the offer is outstanding. BookingService::create_booking()
	 * recognises the 'notified' row and lets the notified client through
	 * the capacity gate without double-counting the held seat.
	 *
	 * Fires gather_grove_waitlist_promoted after the update so that
	 * NotificationService can send the offer email. If any listener throws,
	 * both the row status AND the seat hold are rolled back so the session
	 * is never stranded one-seat-over-full for an offer that never went out.
	 *
	 * @param int $session_id  Session that now has an open seat.
	 *
	 * @return bool  True if someone was promoted, false if the waitlist is
	 *               empty or the session is already at capacity.
	 */
	public function promote_next( int $session_id ): bool {
		global $wpdb;

		if ( $session_id <= 0 ) {
			return false;
		}

		// Wrap the seat-hold acquisition + waitlist row update in a single
		// transaction with a SELECT FOR UPDATE on the session so concurrent
		// bookings can't slip in between the capacity check and the
		// increment and leave the session one-seat-over-full.
		$waitlist_id = 0;

		try {
			$wpdb->query( 'START TRANSACTION' );

			$session = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT id, capacity, seats_taken
					 FROM %i
					 WHERE id = %d
					 FOR UPDATE",
					DbTables::sessions(),
					$session_id
				)
			);

			if ( null === $session ) {
				$wpdb->query( 'ROLLBACK' );
				return false;
			}

			// No open seat → nothing to offer. Leaves the queue intact so
			// when a seat does open later (cancel/expire) the next caller
			// to promote_next() picks up the same front-of-line person.
			if ( CapacityService::is_full( (int) $session->capacity, (int) $session->seats_taken ) ) {
				$wpdb->query( 'ROLLBACK' );
				return false;
			}

			// Find the next person in line. `client_id` comes along for the
			// activity emission at the end — read here inside the transaction
			// rather than re-queried after it, because by then the row may
			// have been rolled back to 'waiting' underneath us.
			$entry = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT id, client_id FROM %i
					 WHERE session_id = %d AND status = 'waiting'
					 ORDER BY position ASC
					 LIMIT 1",
					DbTables::waitlist(),
					$session_id
				)
			);

			if ( null === $entry ) {
				$wpdb->query( 'ROLLBACK' );
				return false;
			}

			$waitlist_id = (int) $entry->id;
			$client_id   = (int) $entry->client_id;

			// Calculate the acceptance deadline in UTC.
			$accept_window_hours = (int) SettingsManager::get( 'booking.waitlist_accept_window_hours', 12 );
			$accept_by           = gmdate( 'Y-m-d H:i:s', time() + ( $accept_window_hours * HOUR_IN_SECONDS ) );

			$updated = $wpdb->update(
				DbTables::waitlist(),
				[
					'status'       => 'notified',
					'notified_at'  => current_time( 'mysql', true ), // UTC
					'accept_by'    => $accept_by,
					'updated_at'   => current_time( 'mysql', true ),
				],
				[ 'id' => $waitlist_id ]
			);

			if ( false === $updated ) {
				$wpdb->query( 'ROLLBACK' );
				Logger::error( 'Failed to promote waitlist entry', [
					'waitlist_id' => $waitlist_id,
					'session_id'  => $session_id,
					'error'       => $wpdb->last_error,
				] );
				return false;
			}

			// Hold the seat for the notified person. Guarded by the capacity
			// check above + the row lock, so this can't push seats_taken
			// beyond capacity.
			$held = $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i
					 SET seats_taken = seats_taken + 1,
					     updated_at  = UTC_TIMESTAMP()
					 WHERE id = %d",
					DbTables::sessions(),
					$session_id
				)
			);

			if ( false === $held ) {
				$wpdb->query( 'ROLLBACK' );
				Logger::error( 'Failed to hold seat for waitlist offer', [
					'waitlist_id' => $waitlist_id,
					'session_id'  => $session_id,
					'error'       => $wpdb->last_error,
				] );
				return false;
			}

			$wpdb->query( 'COMMIT' );

		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );
			Logger::error( 'promote_next: transaction failed', [
				'session_id' => $session_id,
				'error'      => $e->getMessage(),
			] );
			return false;
		}

		// Post-update action — NotificationService hooks here to send the offer email.
		// If any listener throws (e.g. SMTP failure, TypeError in a handler), we
		// must roll the row back to 'waiting' AND release the held seat so the
		// session is not stranded one-seat-over-full for an offer that never
		// went out. Leaving a row stranded at 'notified' with no offer sent
		// would also block the expiry cron from advancing the queue.
		try {
			do_action( 'gather_grove_waitlist_promoted', $waitlist_id );
		} catch ( \Throwable $e ) {
			Logger::error( 'Waitlist promote listener threw — rolling back status + seat hold', [
				'waitlist_id' => $waitlist_id,
				'session_id'  => $session_id,
				'error'       => $e->getMessage(),
			] );

			$wpdb->update(
				DbTables::waitlist(),
				[
					'status'      => 'waiting',
					'notified_at' => null,
					'accept_by'   => null,
					'updated_at'  => current_time( 'mysql', true ),
				],
				[ 'id' => $waitlist_id ]
			);

			// Release the seat hold we acquired above.
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE %i
					 SET seats_taken = CASE WHEN seats_taken > 0 THEN seats_taken - 1 ELSE 0 END,
					     updated_at  = UTC_TIMESTAMP()
					 WHERE id = %d",
					DbTables::sessions(),
					$session_id
				)
			);

			return false;
		}

		// 🚨 OUTSIDE the try/catch above, and it has to stay outside.
		//
		// That block exists to undo a promotion when a listener throws: it
		// puts the row back to 'waiting' and releases the held seat. Emitting
		// inside it would place the entire `gather_grove/activity` bus — and
		// every current and future subscriber on it, Communities' feed ingest
		// and Pulse included — inside that undo. A feed-write deadlock would
		// then quietly cancel a member's offer and hand their seat to the next
		// person in line. Notifications earn that coupling because an offer
		// nobody was told about is worse than no offer; a timeline row does
		// not, and a seat is not ours to spend on bookkeeping.
		//
		// Being out here also makes the event mean what it says: it fires only
		// once the offer has actually survived and gone out.
		ActivityEmitter::waitlist_promoted(
			ActivityEmitter::resolve_user_id_from_client_id( $client_id ),
			$session_id,
			$waitlist_id
		);

		return true;
	}

	/**
	 * Offers up to $seats freed seats, one waiter each.
	 *
	 * promote_next() hands out exactly ONE seat per call, so a group cancel
	 * (or rejection) that frees N seats must call it N times or N-1 seats sit
	 * idle behind a queue. Stops at the first refusal — no waiter left, or
	 * the session is full again.
	 *
	 * @param int $session_id Row ID in gg_sessions.
	 * @param int $seats      Seats just freed (group_size); floored at 1.
	 *
	 * @return int Offers actually made.
	 */
	public function promote_for_freed_seats( int $session_id, int $seats ): int {
		$offered = 0;
		for ( $i = 0; $i < max( 1, $seats ); $i++ ) {
			if ( ! $this->promote_next( $session_id ) ) {
				break;
			}
			++$offered;
		}
		return $offered;
	}

	/**
	 * Closes every open waitlist row on a session the studio cancelled
	 * (1.201.0, rule 172).
	 *
	 * `waiting` and `notified` rows flip to `cancelled` in one conditional
	 * UPDATE, so a pending offer's claim link stops working (the token check
	 * requires `notified`) and the queue no longer lists a class that is not
	 * happening. Nobody is promoted — there is no seat to offer. The rows are
	 * returned so the caller can tell each person, once, that the class is off.
	 *
	 * @param int $session_id Row ID in gg_sessions.
	 *
	 * @return list<array{waitlist_id:int, client_id:int, guest_email:string, guest_name:string, status:string}>
	 */
	public function close_for_cancelled_session( int $session_id ): array {
		global $wpdb;

		if ( $session_id <= 0 ) {
			return [];
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, client_id, guest_email, guest_name, status
				 FROM %i
				 WHERE session_id = %d
				   AND status IN ( 'waiting', 'notified' )
				 ORDER BY position ASC",
				DbTables::waitlist(),
				$session_id
			)
		);
		if ( empty( $rows ) ) {
			return [];
		}

		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i
				 SET status = 'cancelled', updated_at = UTC_TIMESTAMP()
				 WHERE session_id = %d
				   AND status IN ( 'waiting', 'notified' )",
				DbTables::waitlist(),
				$session_id
			)
		);

		$closed = [];
		foreach ( (array) $rows as $row ) {
			$closed[] = [
				'waitlist_id' => (int) $row->id,
				'client_id'   => (int) ( $row->client_id ?? 0 ),
				'guest_email' => (string) ( $row->guest_email ?? '' ),
				'guest_name'  => (string) ( $row->guest_name ?? '' ),
				'status'      => (string) $row->status,
			];
		}

		Logger::info( 'Waitlist closed on a cancelled session', [
			'session_id' => $session_id,
			'entries'    => count( $closed ),
		] );

		return $closed;
	}

	/**
	 * Offers any seats a session now has open to the people waiting for it
	 * (#255). Called after a studio edit that can raise capacity — Edit
	 * Session, and a class save that applies capacity to upcoming sessions.
	 *
	 * A freed seat has always gone to the waitlist (cancel, reject, expiry);
	 * a seat CREATED by raising capacity never did, so a studio that added
	 * three spots to a full class left its waitlist waiting. Same promotion
	 * path as a freed seat — hold + offer email + accept window — one per
	 * open seat, capped at the number of people waiting. Idempotent: with no
	 * open seat or nobody waiting it does nothing, so callers need not work
	 * out whether capacity actually went up. Past and cancelled sessions are
	 * skipped — an offer for a class that already happened is noise.
	 *
	 * @param int $session_id Row ID in gg_sessions.
	 *
	 * @return int Offers made.
	 */
	public function offer_open_seats( int $session_id ): int {
		global $wpdb;

		if ( $session_id <= 0 ) {
			return 0;
		}

		$session = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT capacity, seats_taken
				 FROM %i
				 WHERE id = %d
				   AND status = 'scheduled'
				   AND start_datetime > UTC_TIMESTAMP()",
				DbTables::sessions(),
				$session_id
			)
		);

		if ( null === $session ) {
			return 0;
		}

		$waiting = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE session_id = %d AND status = 'waiting'",
				DbTables::waitlist(),
				$session_id
			)
		);

		$seats = self::seats_to_offer( (int) $session->capacity, (int) $session->seats_taken, $waiting );

		return $seats > 0 ? $this->promote_for_freed_seats( $session_id, $seats ) : 0;
	}

	/**
	 * Runs offer_open_seats() for every upcoming session of a class that has
	 * someone waiting — the class-save path, which rewrites capacity on many
	 * sessions in one UPDATE and has no per-row "before" value to compare.
	 *
	 * @param int $class_id ggrove_class post ID.
	 *
	 * @return int Offers made across all sessions.
	 */
	public function offer_open_seats_for_class( int $class_id ): int {
		global $wpdb;

		if ( $class_id <= 0 ) {
			return 0;
		}

		$session_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT w.session_id
				 FROM %i w
				 INNER JOIN %i s ON s.id = w.session_id
				 WHERE s.class_id = %d
				   AND w.status = 'waiting'
				   AND s.status = 'scheduled'
				   AND s.start_datetime > UTC_TIMESTAMP()",
				DbTables::waitlist(),
				DbTables::sessions(),
				$class_id
			)
		);

		$offered = 0;
		foreach ( (array) $session_ids as $session_id ) {
			$offered += $this->offer_open_seats( (int) $session_id );
		}
		return $offered;
	}

	/**
	 * How many offers a session can make right now: its open seats, capped at
	 * the people waiting. Unlimited capacity (0, {@see CapacityService}) has
	 * room for everyone waiting.
	 */
	public static function seats_to_offer( int $capacity, int $seats_taken, int $waiting ): int {
		if ( $waiting <= 0 ) {
			return 0;
		}

		if ( CapacityService::is_unlimited( $capacity ) ) {
			return $waiting;
		}

		return max( 0, min( $waiting, $capacity - $seats_taken ) );
	}

	/**
	 * Removes a waitlist entry and renumbers subsequent 'waiting' rows so
	 * positions stay contiguous for the people still in line.
	 *
	 * The waitlist queue is non-financial — outright deletion is fine and
	 * keeps the table tidy. The renumber step decrements `position` for any
	 * `status='waiting'` row on the same session whose position was higher
	 * than the removed entry's, so the user who was #4 becomes #3 once #2
	 * leaves. 'notified' rows are not renumbered (they're an active offer
	 * with a deadline) and 'accepted'/'expired'/'declined' rows are out of
	 * the queue altogether.
	 *
	 * If the removed row was in status='notified' (i.e. the holder of the
	 * current open offer has declined or been manually removed), the queue
	 * is advanced by calling promote_next() for the same session so the
	 * next person in line is offered the seat.
	 *
	 * @param int      $waitlist_id      Row ID in gg_waitlist.
	 * @param int|null $owner_client_id  Optional gg_clients.id ownership gate.
	 *                                   When set, the row is only removed if
	 *                                   `client_id` matches — for the public
	 *                                   "Leave Waitlist" REST endpoint. Admin
	 *                                   callers pass null to skip the check.
	 *
	 * @return bool  True on success, false on missing row, ownership mismatch,
	 *               or DB failure.
	 */
	public function remove_entry( int $waitlist_id, ?int $owner_client_id = null ): bool {
		global $wpdb;

		if ( $waitlist_id <= 0 ) {
			return false;
		}

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, session_id, client_id, position, status
				 FROM %i
				 WHERE id = %d",
				DbTables::waitlist(),
				$waitlist_id
			)
		);

		if ( null === $row ) {
			return false;
		}

		if ( null !== $owner_client_id ) {
			if ( (int) $row->client_id !== $owner_client_id ) {
				return false;
			}
		}

		$deleted = $wpdb->delete(
			DbTables::waitlist(),
			[ 'id' => $waitlist_id ],
			[ '%d' ]
		);

		if ( false === $deleted ) {
			Logger::error( 'remove_entry: waitlist DELETE failed', [
				'waitlist_id' => $waitlist_id,
				'error'       => $wpdb->last_error,
			] );
			return false;
		}

		// Renumber subsequent waiting rows so positions stay contiguous.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i
				 SET position = position - 1,
				     updated_at = UTC_TIMESTAMP()
				 WHERE session_id = %d
				   AND status     = 'waiting'
				   AND position   > %d",
				DbTables::waitlist(),
				(int) $row->session_id,
				(int) $row->position
			)
		);

		// If the removed row was the active offer, the session was carrying
		// a held seat for this person — release it so the seat is either
		// re-grabbed by promote_next() (if the queue has more waiters) or
		// becomes genuinely available to the public (if empty). Without
		// this release, removing a 'notified' row would orphan the hold
		// and leave the session one-seat-over-full until the next cancel.
		if ( 'notified' === (string) $row->status ) {
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE %i
					 SET seats_taken = CASE WHEN seats_taken > 0 THEN seats_taken - 1 ELSE 0 END,
					     updated_at  = UTC_TIMESTAMP()
					 WHERE id = %d",
					DbTables::sessions(),
					(int) $row->session_id
				)
			);

			// Advance the queue — promote_next() is a no-op when empty
			// and will re-acquire the seat hold if another waiter is next.
			$this->promote_next( (int) $row->session_id );
		}

		return true;
	}

	/**
	 * Marks a waitlist entry as accepted after the client claims the open seat.
	 *
	 * Called from BookingService post-commit when a booking is created by a
	 * client who had a 'notified' waitlist row for the same session.  The row
	 * is preserved as 'accepted' (not deleted) for audit — it drops out of
	 * the 'waiting'/'notified' views that the admin panel and client
	 * dashboard use.
	 *
	 * @param int $waitlist_id  Row ID in gg_waitlist.
	 * @param int $booking_id   The confirmed booking that was created for this
	 *                          spot.  Unused in the DB write (no booking_id
	 *                          column on gg_waitlist) but logged for audit.
	 *
	 * @return bool  True on success.
	 */
	public function accept_waitlist_spot( int $waitlist_id, int $booking_id ): bool {
		global $wpdb;

		if ( $waitlist_id <= 0 || $booking_id <= 0 ) {
			return false;
		}

		$result = $wpdb->update(
			DbTables::waitlist(),
			[
				'status'     => 'accepted',
				'updated_at' => current_time( 'mysql', true ),
			],
			[ 'id' => $waitlist_id ]
		);

		if ( false === $result ) {
			Logger::error( 'accept_waitlist_spot: UPDATE failed', [
				'waitlist_id' => $waitlist_id,
				'booking_id'  => $booking_id,
				'error'       => $wpdb->last_error,
			] );
			return false;
		}

		return true;
	}

	/**
	 * Finds a client's active waitlist row for a session (if any) and marks
	 * it accepted.  Called from BookingService::create_booking() post-commit.
	 *
	 * Matches on `client_id` first, then falls back to `guest_email` so
	 * token-verified offer redemptions (where the original waitlist row was
	 * created as a guest with only an email) also close out cleanly.
	 *
	 * Considers both 'waiting' and 'notified' rows — if a client who was
	 * still queued decides to book independently (e.g. more seats opened
	 * simultaneously), we still want their row to drop off.
	 *
	 * @param int    $session_id  Row ID in gg_sessions.
	 * @param int    $client_id   gg_clients.id (0 if unknown at call time).
	 * @param int    $booking_id  Newly created booking ID.
	 * @param string $guest_email Fallback lookup key when client_id doesn't match a row.
	 *
	 * @return bool  True if a row was marked accepted, false otherwise.
	 */
	public function accept_for_client( int $session_id, int $client_id, int $booking_id, string $guest_email = '' ): bool {
		global $wpdb;

		if ( $session_id <= 0 || $booking_id <= 0 ) {
			return false;
		}

		$row_id = 0;

		if ( $client_id > 0 ) {
			$row_id = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM %i
					 WHERE session_id = %d
					   AND client_id  = %d
					   AND status IN ('waiting','notified')
					 LIMIT 1",
					DbTables::waitlist(),
					$session_id,
					$client_id
				)
			);
		}

		if ( $row_id <= 0 && '' !== $guest_email ) {
			$row_id = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM %i
					 WHERE session_id  = %d
					   AND guest_email = %s
					   AND status IN ('waiting','notified')
					 LIMIT 1",
					DbTables::waitlist(),
					$session_id,
					$guest_email
				)
			);
		}

		if ( $row_id <= 0 ) {
			return false;
		}

		return $this->accept_waitlist_spot( $row_id, $booking_id );
	}

	/**
	 * Expires stale waitlist offers and advances the queue.
	 *
	 * Called by cron. Finds all 'notified' rows where accept_by < UTC_TIMESTAMP(),
	 * marks them 'expired', then calls promote_next() for each affected session so
	 * the next person in line receives an offer.
	 *
	 * @return void
	 */
	public function expire_stale_notifications(): void {
		global $wpdb;

		// Fetch all expired-but-not-yet-marked rows.
		$stale_rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, session_id FROM %i
			 WHERE status = 'notified' AND accept_by < UTC_TIMESTAMP()", DbTables::waitlist() ));

		if ( empty( $stale_rows ) ) {
			return;
		}

		// Expire each offer with a GUARDED update — the row must still be
		// 'notified' and still past its deadline at write time. Between the
		// SELECT above and this write the waiter may have accepted (their
		// booking flipped the row to 'accepted' and now owns the held seat):
		// an unguarded UPDATE overwrote that to 'expired' and the release
		// below then decremented a seat a confirmed booking was standing on.
		// rows_affected is the only trustworthy count of what actually
		// expired, so the seat release and the log are built from it.
		$stale_ids           = [];
		$expired_per_session = [];
		foreach ( $stale_rows as $row ) {
			$affected = $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i
					 SET status = 'expired', updated_at = UTC_TIMESTAMP()
					 WHERE id = %d
					   AND status = 'notified'
					   AND accept_by < UTC_TIMESTAMP()",
					DbTables::waitlist(),
					(int) $row->id
				)
			);
			if ( false === $affected || (int) $affected < 1 ) {
				continue; // Accepted / removed since the read — its seat is spoken for.
			}
			$stale_ids[] = (int) $row->id;
			$sid         = (int) $row->session_id;

			$expired_per_session[ $sid ] = ( $expired_per_session[ $sid ] ?? 0 ) + 1;
		}

		if ( empty( $stale_ids ) ) {
			return;
		}

		// Release the held seat for each expired offer. GREATEST guards
		// against any prior drift that would otherwise push seats_taken
		// negative.
		foreach ( $expired_per_session as $sid => $release_count ) {
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE %i
					 SET seats_taken = CASE WHEN seats_taken > %d THEN seats_taken - %d ELSE 0 END,
					     updated_at  = UTC_TIMESTAMP()
					 WHERE id = %d",
					DbTables::sessions(),
					$release_count,
					$release_count,
					$sid
				)
			);
		}

		Logger::info( 'Expired stale waitlist notifications', [
			'expired_ids' => $stale_ids,
		] );

		// Advance the queue for every affected session — promote_next()
		// will re-acquire a seat hold for the next waiter in line if any.
		foreach ( array_keys( $expired_per_session ) as $session_id ) {
			$this->promote_next( (int) $session_id );
		}
	}

	// ---------------------------------------------------------------------------
	// Private helpers
	// ---------------------------------------------------------------------------

	/**
	 * Returns the ID of an existing 'waiting' row for this session + client/email,
	 * or 0 if no duplicate exists.
	 *
	 * @param int         $session_id  Row ID in gg_sessions.
	 * @param int|null    $client_id   WP user ID, or null.
	 * @param string      $guest_email Guest email, or empty string.
	 *
	 * @return int
	 */
	private function get_existing_waitlist_id(
		int $session_id,
		?int $client_id,
		string $guest_email
	): int {
		global $wpdb;

		if ( null !== $client_id && $client_id > 0 ) {
			$existing = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM %i
					 WHERE session_id = %d AND client_id = %d AND status = 'waiting'
					 LIMIT 1",
					DbTables::waitlist(),
					$session_id,
					$client_id
				)
			);

			if ( null !== $existing ) {
				return (int) $existing;
			}
		}

		$email = sanitize_email( $guest_email );

		if ( '' !== $email ) {
			$existing = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM %i
					 WHERE session_id = %d AND guest_email = %s AND status = 'waiting'
					 LIMIT 1",
					DbTables::waitlist(),
					$session_id,
					$email
				)
			);

			if ( null !== $existing ) {
				return (int) $existing;
			}
		}

		return 0;
	}
}
