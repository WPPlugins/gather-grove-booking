<?php
/**
 * ActivityEmitter — canonical entry point for `gather_grove/activity`
 * emissions from Booking.
 *
 * The full contract (kind vocabulary, spec coverage, member_id semantic)
 * lives on the class docblock below — kept there so the ABSPATH guard sits
 * inside the first 50 lines, which is as far as Plugin Check's
 * direct-file-access scan reads (wp.org Round 8).
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;

/**
 * The cross-plugin activity stream is the structural moat for Communities's
 * unified Member timeline. Every Booking event that should appear in a
 * Member's feed fires through this class so the payload shape, kind
 * vocabulary, and missing-member fallback stay consistent.
 *
 * **Kind vocabulary.** Booking emits five canonical kinds today, all from
 * the shared-entity domain per
 * `gather-grove-core/docs/activity-events.md` §2 + §3 naming convention
 * ("No plugin prefix when emitting against a shared entity. Booking emits
 * `session.attended`, not `booking.session_attended`."):
 *
 *   - `session.booked`     — fired after a Member's booking settles (paid or free)
 *   - `session.attended`   — fired from every attendance code path (CLAUDE.md rule 101)
 *   - `session.cancelled`  — fired from BookingService::cancel_booking (any actor;
 *                            context.actor_id distinguishes member vs admin vs system)
 *   - `product.purchased`  — fired for package + membership + enrollment purchases
 *                            (context.product_type and context.is_renewal carry
 *                            the §2.8 sub-distinction since activity-events.md
 *                            keeps the kind family flat)
 *   - `member.created`     — fired from ClientService's insert choke point
 *                            (rule 34) when a fresh gg_clients row is linked
 *                            to a WP user (core ADR 0012 payload P1;
 *                            import/backfill creations stay silent)
 *
 * **Spec coverage.** Bundle-handshakes.md §2.8 lists the membership-lifecycle
 * events as separate kinds (`membership_started`, `membership_renewed`).
 * activity-events.md §3 explicitly forbids the `booking.*` prefix on
 * shared-entity events and the spec deltas are flagged in
 * `docs/core-alignment-gap-report.md` "Items flagged for spec updates" #2.
 * The consolidated approach below covers all six listed spec items via
 * the four canonical kinds + context distinction.
 *
 * **Member_id semantic.** Per data-model.md §2.1, "Member" is a WP user. All
 * emissions use the WP user ID, NEVER `gg_clients.id`. Booking-internal
 * paths receive `client_id` and resolve through `resolve_user_id_from_client_id()`;
 * the emission is silently skipped when no resolvable Member is on the row
 * (guest bookings, orphaned clients) — matches activity-events.md §1's
 * "missing required field → subscribers may drop" rule.
 *
 * **No exceptions on emission failure.** Activity emissions are fire-and-forget;
 * a logging failure inside a listener must never roll back the originating
 * booking/attendance/purchase action (rule 7).
 */
final class ActivityEmitter {

	/**
	 * Emits `session.booked` for a Member who just had a booking settle.
	 *
	 * @param int  $member_id   WP user ID; 0 / negative is a no-op.
	 * @param int  $session_id  Subject session.
	 * @param int  $booking_id  gg_bookings.id (carried in context).
	 * @param array{starts_at?:string,class_type_id?:int} $extra_context Optional
	 *        extra fields the caller may inject — surfaced in activity-events.md §2
	 *        as the typical context shape.
	 */
	public static function session_booked( int $member_id, int $session_id, int $booking_id, array $extra_context = [] ): void {
		self::emit(
			'session.booked',
			$member_id,
			[ 'type' => 'session', 'id' => $session_id ],
			array_merge( [ 'booking_id' => $booking_id ], $extra_context )
		);
	}

	/**
	 * Emits `session.attended` for a Member marked present at a Session.
	 *
	 * @param int  $member_id   WP user ID.
	 * @param int  $session_id  Subject session.
	 * @param int  $booking_id  gg_bookings.id.
	 * @param int  $actor_id    WP user ID of the acting admin / instructor /
	 *                          system (the Member when self-marking is added
	 *                          later; the cron's user_id 0 for auto-completion).
	 */
	public static function session_attended( int $member_id, int $session_id, int $booking_id, int $actor_id = 0 ): void {
		self::emit(
			'session.attended',
			$member_id,
			[ 'type' => 'session', 'id' => $session_id ],
			[ 'booking_id' => $booking_id, 'actor_id' => $actor_id ]
		);
	}

	/**
	 * Emits `session.cancelled` for a Member whose booking was cancelled.
	 *
	 * Single kind covers both admin-initiated and member-initiated paths —
	 * `context.actor_id` distinguishes (and matches what subscribers actually
	 * need to render copy: "{actor} cancelled your booking").
	 *
	 * @param int    $member_id  WP user ID.
	 * @param int    $session_id Subject session.
	 * @param int    $booking_id gg_bookings.id.
	 * @param int    $actor_id   WP user ID of the canceller — pass the Member's
	 *                           own ID for member-initiated, the admin's ID for
	 *                           admin-initiated, 0 for system (cron sweep, etc.).
	 * @param string $reason     Free-form, max 200 chars enforced by caller.
	 * @param bool   $refunded   Whether a refund was issued.
	 */
	public static function session_cancelled( int $member_id, int $session_id, int $booking_id, int $actor_id, string $reason = '', bool $refunded = false ): void {
		self::emit(
			'session.cancelled',
			$member_id,
			[ 'type' => 'session', 'id' => $session_id ],
			[
				'booking_id' => $booking_id,
				'actor_id'   => $actor_id,
				'reason'     => $reason,
				'refunded'   => $refunded,
			]
		);
	}

	/**
	 * Emits `product.purchased` for any commerce transaction.
	 *
	 * Booking owns the unified product surface until v2.0 (per data-model.md §2.8
	 * and activity-events.md §2 "until v2.0"). Class-packs, memberships, and
	 * enrollments all flow through this single kind; `context.product_type`
	 * + `context.is_renewal` distinguish.
	 *
	 * @param int    $member_id          WP user ID of the buyer (or recipient
	 *                                   for for-someone purchases — see context.gifted_by).
	 * @param int    $product_id         The package / membership / enrollment id.
	 * @param string $product_type       'package' | 'membership' | 'enrollment'.
	 * @param int    $amount_cents       Integer cents per activity-events.md §2.
	 * @param string $currency           ISO 4217 code (e.g., 'USD').
	 * @param string $stripe_session_id  Stripe session / payment_intent id.
	 * @param array  $extra              Optional context — `is_renewal` (bool),
	 *                                   `gifted_by` (int wp user id), etc.
	 */
	public static function product_purchased( int $member_id, int $product_id, string $product_type, int $amount_cents, string $currency, string $stripe_session_id, array $extra = [] ): void {
		self::emit(
			'product.purchased',
			$member_id,
			[ 'type' => 'product', 'id' => $product_id ],
			array_merge(
				[
					'product_type'      => $product_type,
					'amount_cents'      => $amount_cents,
					'currency'          => $currency,
					'stripe_session_id' => $stripe_session_id,
				],
				$extra
			)
		);
	}

	/**
	 * Emits `member.created` for a freshly-created Member record.
	 *
	 * Called from ClientService's insert choke point alongside the
	 * `gather_grove/member_created` control hook — the Communities welcome
	 * flow and profile provisioning ride on this pair (core ADR 0012, P1).
	 * Login-less household dependents never reach here (no WP user), and
	 * import/backfill creations are suppressed upstream so historical
	 * members don't replay welcome surfaces.
	 *
	 * @param int    $member_id   WP user ID; 0 / negative is a no-op.
	 * @param string $created_via Entry point per activity-events.md §2:
	 *                            'wp_registration' | 'booking_checkout' |
	 *                            'course_enrollment' | 'admin_invite' | 'import'.
	 */
	public static function member_created( int $member_id, string $created_via ): void {
		self::emit(
			'member.created',
			$member_id,
			[ 'type' => 'member', 'id' => $member_id ],
			[ 'created_via' => $created_via ]
		);
	}

	/**
	 * Convenience: resolve a gg_clients.id to its linked WP user ID, or
	 * 0 when no resolvable Member is on the row (guests, orphaned clients
	 * after a WP user delete per rule 97).
	 *
	 * Callers use the 0 return as a "skip this emission" signal — matches
	 * activity-events.md §1's silent-drop semantic for missing required
	 * fields.
	 */
	public static function resolve_user_id_from_client_id( ?int $client_id ): int {
		if ( null === $client_id || $client_id <= 0 ) {
			return 0;
		}
		global $wpdb;
		$table = DbTables::clients();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$user_id = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT user_id FROM %i WHERE id = %d",
			$table,
			$client_id
		) );
		return $user_id > 0 ? $user_id : 0;
	}

	/**
	 * Internal emit. Single point where the canonical payload shape is
	 * assembled — keeps `member_id`, `kind`, `subject`, `occurred_at`,
	 * `context` consistent across every kind per activity-events.md §1.
	 *
	 * Silently no-ops when $member_id is non-positive so callers can pass
	 * the result of `resolve_user_id_from_client_id()` straight through.
	 */
	private static function emit( string $kind, int $member_id, array $subject, array $context = [], ?string $occurred_at = null ): void {
		if ( $member_id <= 0 ) {
			return;
		}

		// Demo isolation: demo activity must never reach the real cross-plugin
		// feed — Communities ingests this bus unfiltered by design (visibility,
		// not demo-ness, is its axis), so the split is enforced at emission.
		//
		// Phase 2.5 revisits the two-guard posture 1.59.1 shipped, exactly as
		// that release anticipated. Guard 1 used to suppress ALL emission while
		// Demo Mode was on, which was right when every runtime booking was demo
		// by construction. Now that a live-flagged offering produces real
		// bookings on a demo site, a blanket guard would silently drop the
		// activity those real bookings are supposed to emit.
		//
		// So the per-record check leads: an emission naming a booking is judged
		// on that booking alone. Only an emission with NO booking behind it
		// falls back to the global switch — those are the context-free kinds
		// whose demo-ness can't be established any other way, and dropping them
		// on a sandbox is the conservative direction.
		$booking_id = (int) ( $context['booking_id'] ?? 0 );

		if ( $booking_id > 0 ) {
			if ( DemoMode::is_demo_booking( $booking_id ) ) {
				return;
			}
		} elseif ( DemoMode::is_active() ) {
			return;
		}

		do_action( 'gather_grove/activity', [
			'member_id'   => $member_id,
			'kind'        => $kind,
			'subject'     => $subject,
			'occurred_at' => $occurred_at ?? gmdate( 'c' ),
			'context'     => $context,
		] );
	}
}
