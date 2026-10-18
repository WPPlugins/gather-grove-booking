<?php
/**
 * Cross-plugin historical-activity read facade — the backfill seam.
 *
 * @package GatherGrove\Booking\PublicApi
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\PublicApi;

use GatherGrove\Booking\Services\ActivityEmitter;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\Reports\DemoFilter;

defined( 'ABSPATH' ) || exit;

/**
 * Replays Booking's historical records as `gather_grove/activity` envelopes.
 *
 * ## Why this exists
 *
 * The activity bus is fire-and-forget: it carries what happens from the moment
 * a subscriber is listening and can never replay the past. That is fine for
 * Communities, which renders a live feed, and fatal for Pulse, which decides
 * **who to email** from activity history.
 *
 * A studio installing Pulse after two years on Booking has two years of
 * attendance in these tables and nothing on the bus. Without a replay, every
 * member reads as "never did anything" — and the lapsed-member win-back
 * automation, whose entire job is to mail people who stopped coming, would mail
 * the **entire active membership** on day one. That is the failure this facade
 * exists to prevent, and it is why the seam is a read facade here rather than
 * Pulse reaching into `gg_*` tables directly.
 *
 * ## What it does NOT do
 *
 * It does not emit on `gather_grove/activity`. A replay firing the live bus
 * would run every subscriber's side effects again — Communities would rebuild
 * two years of feed entries, and any future notifying subscriber would send two
 * years of email. The caller receives data and decides what to store.
 *
 * **Id spaces:** every returned `member_id` is a **WP user id** (data-model
 * §2.1), resolved from `gg_clients.user_id`. Rows whose client has no linked
 * user — guests — are skipped: they are not Members and have no timeline.
 *
 * Demo records are excluded through `DemoFilter`, the same guard the live
 * emitter applies, so a sandbox booking can never make a real member look
 * active.
 *
 * @since 1.131.0
 */
final class History {

	/**
	 * Static facade — never instantiated.
	 */
	private function __construct() {
	}

	/**
	 * The activity kinds this facade can replay.
	 *
	 * ⚠ Still a subset of what Booking emits live — {@see unreplayable()} names
	 * the rest and says why, so a caller can tell "I replayed everything" from
	 * "I replayed everything on offer". The first four are Pulse's Part 1
	 * retention templates: lapsing-member rescue, first-visit activation and
	 * no-show follow-up.
	 *
	 * 🔑 `product.purchased` was the deliberate omission this docblock used to
	 * describe ("added when a template needs them, not speculatively"). A
	 * template needs them: without it, a studio that installed Pulse after it
	 * started selling has no membership-tier signal at all — "everyone on the
	 * $99 tier" and "when someone buys Proper Membership" cannot be expressed,
	 * because the purchases predate the bus and had no historical path.
	 *
	 * ⚠ **Append, never reorder or insert.** Consumers page each kind under its
	 * own cursor and mark it finished by name; the order is the order they run.
	 *
	 * @return array<int, string>
	 */
	public static function kinds(): array {
		return array( 'session.attended', 'session.no_show', 'session.booked', 'member.created', 'product.purchased' );
	}

	/**
	 * Kinds Booking emits live but this facade does NOT replay, and why.
	 *
	 * 🚨 **The point is that a completed backfill is not the same as a complete
	 * history.** A caller that reports "done" while half the vocabulary had no
	 * historical path lets an operator believe they have everything. Nothing
	 * looks broken, and the segments that quietly cannot work look merely
	 * empty. Naming the gap is what makes it visible.
	 *
	 * Two different reasons, and they are not interchangeable:
	 *
	 * - **`payment.failed` / `payment.cured` — the records do not exist.**
	 *   Booking keeps dunning *state*, not dunning *history*: a failed renewal
	 *   moves `gg_client_packages.status` to `past_due` and stamps
	 *   `grace_until`, and a cure moves it back. Both are UPDATEs. Nothing is
	 *   written to `gg_transactions` for a failure, and a successful renewal
	 *   does not record whether it cured anything. So the only trace of a lapse
	 *   two years ago is a column that has since been overwritten — there is
	 *   no query that can recover it, and none should be invented from
	 *   adjacent facts.
	 * - **The other three — the records exist, the reader does not.**
	 *   `gg_bookings.cancelled_at` and `gg_waitlist.created_at` /
	 *   `notified_at` are all there. These are omissions, not impossibilities,
	 *   and they can be added the same way `product.purchased` just was.
	 *
	 * @return array<string, string> Kind → operator-readable reason.
	 */
	public static function unreplayable(): array {
		return array(
			'payment.failed'    => __( 'Failed payments: Booking records the state a failed payment left behind, not the moment it failed, so earlier failures cannot be recovered.', 'gather-grove-booking' ),
			'payment.cured'     => __( 'Recovered payments: Booking records that a payment succeeded, but not whether it recovered an earlier failure, so earlier recoveries cannot be recovered.', 'gather-grove-booking' ),
			'session.cancelled' => __( 'Cancelled bookings: held in Booking, but not yet replayed.', 'gather-grove-booking' ),
			'waitlist.joined'   => __( 'Waitlist joins: held in Booking, but not yet replayed.', 'gather-grove-booking' ),
			'waitlist.promoted' => __( 'Waitlist offers: held in Booking, but not yet replayed.', 'gather-grove-booking' ),
			'payment.refunded'  => __( 'Refunds: held in Booking, but not yet replayed.', 'gather-grove-booking' ),
			'membership.ended'  => __( 'Ended memberships: held in Booking, but not yet replayed.', 'gather-grove-booking' ),
		);
	}

	/**
	 * A page of historical events for one kind, oldest first.
	 *
	 * Ordered by the underlying row id rather than by date so paging is stable:
	 * ordering by `occurred_at` with a LIMIT/OFFSET over rows that share a
	 * timestamp can repeat or skip records between pages.
	 *
	 * @param string $kind   One of `kinds()`.
	 * @param int    $limit  Page size (capped at 500).
	 * @param int    $after  Return rows with an underlying id greater than this.
	 * @return array<int, array{member_id:int, kind:string, subject:array{type:string, id:int}, occurred_at:string, context:array<string,mixed>, cursor:int}>
	 */
	public static function events( string $kind, int $limit = 200, int $after = 0 ): array {
		$limit = max( 1, min( 500, $limit ) );
		$after = max( 0, $after );

		switch ( $kind ) {
			case 'session.attended':
				return self::attendance_events( 'attended', 'session.attended', $limit, $after );
			case 'session.no_show':
				return self::attendance_events( 'no_show', 'session.no_show', $limit, $after );
			case 'session.booked':
				return self::booking_events( $limit, $after );
			case 'member.created':
				return self::member_events( $limit, $after );
			case 'product.purchased':
				return self::purchase_events( $limit, $after );
			default:
				return array();
		}
	}

	/**
	 * Attendance rows of one status.
	 *
	 * `occurred_at` is `checked_in_at` when present, falling back to the
	 * session's start time. 🔑 The fallback is not cosmetic: `checked_in_at` is
	 * NULL for every attendance recorded by the session auto-completion job
	 * rather than a live check-in, which on most studios is the majority of
	 * historical rows. Without the fallback those events would be dropped for
	 * want of a date, and the members with the longest history would look the
	 * least active.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function attendance_events( string $status, string $kind, int $limit, int $after ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table names from constant-backed accessors; every value rides a placeholder.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT a.id AS cursor_id, c.user_id, a.session_id, a.booking_id,
					COALESCE( a.checked_in_at, s.start_datetime ) AS occurred_at
				FROM %i a
				INNER JOIN %i b ON b.id = a.booking_id
				INNER JOIN %i s ON s.id = a.session_id
				INNER JOIN %i c ON c.id = a.client_id
				WHERE a.status = %s
				  AND a.id > %d
				  AND c.user_id IS NOT NULL
				  AND c.user_id > 0
				  AND ( %d = 1 OR b.is_demo = 0 )
				ORDER BY a.id ASC
				LIMIT %d',
				DbTables::attendance(),
				DbTables::bookings(),
				DbTables::sessions(),
				DbTables::clients(),
				$status,
				$after,
				DemoFilter::flag(),
				$limit
			)
		);

		return self::map(
			$rows,
			static fn( object $r ): array => array(
				'member_id'   => (int) $r->user_id,
				'kind'        => $kind,
				'subject'     => array(
					'type' => 'session',
					'id'   => (int) $r->session_id,
				),
				'occurred_at' => self::to_iso8601( (string) $r->occurred_at ),
				// 1.207.0: replayed events carry the same class / category
				// context a live emission does (memoised per session), so
				// a backfilled timeline can answer "took a Ceramics class".
				'context'     => array_merge(
					ActivityEmitter::session_context( (int) $r->session_id ),
					array(
						'booking_id' => (int) $r->booking_id,
						'backfilled' => true,
					)
				),
				'cursor'      => (int) $r->cursor_id,
			)
		);
	}

	/**
	 * Confirmed bookings.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function booking_events( int $limit, int $after ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table names from constant-backed accessors; every value rides a placeholder.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT b.id AS cursor_id, c.user_id, b.session_id, b.created_at AS occurred_at
				FROM %i b
				INNER JOIN %i c ON c.id = b.client_id
				WHERE b.id > %d
				  AND b.status = %s
				  AND c.user_id IS NOT NULL
				  AND c.user_id > 0
				  AND ( %d = 1 OR b.is_demo = 0 )
				ORDER BY b.id ASC
				LIMIT %d',
				DbTables::bookings(),
				DbTables::clients(),
				$after,
				'confirmed',
				DemoFilter::flag(),
				$limit
			)
		);

		return self::map(
			$rows,
			static fn( object $r ): array => array(
				'member_id'   => (int) $r->user_id,
				'kind'        => 'session.booked',
				'subject'     => array(
					'type' => 'session',
					'id'   => (int) $r->session_id,
				),
				'occurred_at' => self::to_iso8601( (string) $r->occurred_at ),
				'context'     => array_merge(
					ActivityEmitter::session_context( (int) $r->session_id ),
					array( 'backfilled' => true )
				),
				'cursor'      => (int) $r->cursor_id,
			)
		);
	}

	/**
	 * Client records, as the moment a Member first appeared.
	 *
	 * ⚠ Guests are excluded here as everywhere — `is_guest` rows and rows with
	 * no `user_id` are not Members.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function member_events( int $limit, int $after ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table names from constant-backed accessors; every value rides a placeholder.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT c.id AS cursor_id, c.user_id, c.created_at AS occurred_at
				FROM %i c
				WHERE c.id > %d
				  AND c.is_guest = 0
				  AND c.user_id IS NOT NULL
				  AND c.user_id > 0
				ORDER BY c.id ASC
				LIMIT %d',
				DbTables::clients(),
				$after,
				$limit
			)
		);

		return self::map(
			$rows,
			static fn( object $r ): array => array(
				'member_id'   => (int) $r->user_id,
				'kind'        => 'member.created',
				'subject'     => array(
					'type' => 'member',
					'id'   => (int) $r->user_id,
				),
				'occurred_at' => self::to_iso8601( (string) $r->occurred_at ),
				'context'     => array( 'backfilled' => true ),
				'cursor'      => (int) $r->cursor_id,
			)
		);
	}

	/**
	 * Commerce, replayed from the ledger.
	 *
	 * ## 🚨 Why `gg_transactions` and not `gg_client_packages`
	 *
	 * The obvious source is the grants table — one row per membership or
	 * class-pack a member holds. It is the wrong one, for a reason that only
	 * shows up on a studio with a year behind it: **`gg_client_packages` holds
	 * one row per subscription, not one per payment.** A member who has been on
	 * a monthly membership since 2023 has a single row whose `purchased_at`
	 * says 2023 and never moves again.
	 *
	 * Replay that alone and Pulse's most recent purchase for a long-standing,
	 * currently-paying member is two years old — so a "hasn't bought anything
	 * in twelve months" win-back matches the studio's most loyal members and
	 * mails all of them. That is the same failure this whole facade exists to
	 * prevent, one table over: the class docblock's "would mail the entire
	 * active membership", arriving through commerce instead of attendance.
	 *
	 * `gg_transactions` is one row per financial event, renewals included
	 * (`membership_renewal`, written by the invoice webhook). It is also the
	 * house rule — rule 32, *never query `gg_client_packages` for reporting* —
	 * and it carries amount, currency, Stripe id and `is_demo` natively, so a
	 * replayed envelope matches the live one field for field instead of
	 * inferring them.
	 *
	 * ## The date semantics, resolved
	 *
	 * `occurred_at` is **the transaction's own `created_at`** — the moment
	 * money moved, which is exactly what the live `product.purchased` marks.
	 * For a renewal that is the renewal date, not the original grant, which is
	 * the whole point of reading this table.
	 *
	 * 🔑 **One exception, and it is load-bearing: `type = 'migration'`.**
	 * `Migration\Writers\PackagePurchaseWriter` files an audit row whose
	 * `created_at` is *the day the studio ran the importer* and whose `amount`
	 * is `0.00` — deliberately, so an imported purchase never lands in revenue
	 * reporting. Both are wrong for a timeline. The real values survive on the
	 * grant row it wrote beside it, so a migration row takes its date from
	 * `gg_client_packages.purchased_at` and its amount from `purchase_price`.
	 *
	 * ⚠ `purchased_at`, never `created_at`, on that row: the grant's own
	 * `created_at` is *also* the migration date. This is the single reason this
	 * reader touches the grants table at all, and it is recovery of a date the
	 * ledger does not hold — not reporting.
	 *
	 * ## What is deliberately not here
	 *
	 * **Enrollments.** `EnrollmentService` emits `product.purchased` live with
	 * `product_type='enrollment'` and the *class* id as its subject, but its
	 * ledger row carries no `package_id` (the class id lives in `meta` JSON)
	 * and is written when the enrollment is created, while the live event fires
	 * when it is later marked paid. Replaying them would mean a subject id of
	 * zero or a date that disagrees with the live stream. Dropping them is
	 * visible rather than silent: the row simply fails the `package_id` filter.
	 *
	 * **Money that is not a purchase.** Refunds, cancellations, promo
	 * discounts, gift cards, balance debits and payment-plan installments are
	 * all in this table and none of them is a `product.purchased`. The type
	 * whitelist is the guard, and it is a whitelist rather than a blocklist so
	 * that a new transaction type cannot start replaying itself by accident.
	 *
	 * **Charges that never landed.** `pending` is a subscription whose first
	 * invoice has not paid — the live emitter fires only once it is active, so
	 * replaying it would invent a purchase that never happened.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function purchase_events( int $limit, int $after ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table names from constant-backed accessors; every value rides a placeholder.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.id AS cursor_id, c.user_id, t.type, t.package_id,
					t.amount, t.currency, t.stripe_id, t.created_at,
					cp.purchased_at, cp.purchase_price
				FROM %i t
				INNER JOIN %i c ON c.id = t.client_id
				LEFT JOIN %i cp ON cp.id = t.client_package_id
				WHERE t.id > %d
				  AND t.type IN ( 'purchase', 'free', 'membership', 'membership_renewal', 'comp', 'migration' )
				  AND t.status NOT IN ( 'pending', 'failed' )
				  AND t.package_id IS NOT NULL
				  AND t.package_id > 0
				  AND c.user_id IS NOT NULL
				  AND c.user_id > 0
				  AND ( %d = 1 OR t.is_demo = 0 )
				ORDER BY t.id ASC
				LIMIT %d",
				DbTables::transactions(),
				DbTables::clients(),
				DbTables::client_packages(),
				$after,
				DemoFilter::flag(),
				$limit
			)
		);

		if ( ! is_array( $rows ) ) {
			return array();
		}

		// One meta round-trip for the page rather than one per row: every
		// envelope needs `gg_package_type` to say membership from class-pack.
		$package_ids = array_values(
			array_unique(
				array_filter( array_map( static fn( object $r ): int => (int) $r->package_id, $rows ) )
			)
		);

		if ( $package_ids ) {
			update_postmeta_cache( $package_ids );
		}

		return self::map(
			$rows,
			static function ( object $r ): array {
				$type     = (string) $r->type;
				$migrated = 'migration' === $type;
				$renewal  = 'membership_renewal' === $type;
				$package  = (int) $r->package_id;

				// A migration row's own date and amount are the importer's, not
				// the member's. The grant beside it kept the real ones; with no
				// grant row there is nothing to recover, and map() drops an
				// undated event rather than filing it under the wrong day.
				$occurred = $migrated ? (string) $r->purchased_at : (string) $r->created_at;
				$paid     = $migrated ? (float) $r->purchase_price : (float) $r->amount;

				$context = array(
					'product_type'      => 'membership' === (string) get_post_meta( $package, 'gg_package_type', true ) ? 'membership' : 'package',
					'amount_cents'      => (int) round( $paid * 100 ),
					'currency'          => strtoupper( (string) $r->currency ),
					'stripe_session_id' => (string) $r->stripe_id,
				);

				// 🚨 The live payload's own shape, flag for flag. A comp is a $0
				// grant the studio made and a renewal is a charge that went
				// through again; both read as "amount_cents 0" or "another
				// purchase" without these, and a "paid members" segment built on
				// that would be wrong in the studio's favour.
				if ( 'comp' === $type ) {
					$context['is_comp'] = true;
				} elseif ( $renewal ) {
					$context['is_renewal'] = true;
				} elseif ( 'membership' === $type ) {
					$context['is_renewal'] = false;
				}

				$context['backfilled'] = true;

				return array(
					'member_id'   => (int) $r->user_id,
					'kind'        => 'product.purchased',
					'subject'     => array(
						'type' => 'product',
						'id'   => $package,
					),
					'occurred_at' => self::to_iso8601( $occurred ),
					'context'     => $context,
					'cursor'      => (int) $r->cursor_id,
				);
			}
		);
	}

	/**
	 * Maps rows through a builder, dropping any that resolve to no date.
	 *
	 * @param mixed    $rows    Result of $wpdb->get_results().
	 * @param callable $builder Row → envelope.
	 * @return array<int, array<string, mixed>>
	 */
	private static function map( $rows, callable $builder ): array {
		if ( ! is_array( $rows ) ) {
			return array();
		}

		$events = array();

		foreach ( $rows as $row ) {
			$event = $builder( $row );

			// An undated event cannot be deduped or windowed, and a wrong date
			// is worse than a missing row — it would place someone's last visit
			// at the epoch and mark them lapsed.
			if ( '' === $event['occurred_at'] ) {
				continue;
			}

			$events[] = $event;
		}

		return $events;
	}

	/**
	 * Converts a UTC MySQL datetime to the ISO-8601 `Z` shape
	 * `activity-events.md` §1 mandates. Empty string when unparseable.
	 */
	private static function to_iso8601( string $mysql_utc ): string {
		$mysql_utc = trim( $mysql_utc );

		if ( '' === $mysql_utc || '0000-00-00 00:00:00' === $mysql_utc ) {
			return '';
		}

		$timestamp = strtotime( $mysql_utc . ' UTC' );

		return false === $timestamp ? '' : gmdate( 'Y-m-d\TH:i:s\Z', $timestamp );
	}
}
