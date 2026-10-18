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
 * **Kind vocabulary.** Booking emits these canonical kinds today, all from
 * the shared-entity domain per
 * `gather-grove-core/docs/activity-events.md` §2 + §3 naming convention
 * ("No plugin prefix when emitting against a shared entity. Booking emits
 * `session.attended`, not `booking.session_attended`."):
 *
 *   - `session.booked`     — fired after a Member's booking settles (paid or free)
 *   - `session.attended`   — fired from every attendance code path (CLAUDE.md rule 101)
 *   - `session.no_show`    — fired from every path that can MARK a no-show, which
 *                            is a strict subset of the attendance paths: the two
 *                            that take a status argument (the Attendance page and
 *                            the instructor REST route). The other three mark
 *                            attendance only — a walk-in is present by definition,
 *                            session auto-completion attends, and the Bookings
 *                            bulk action is "mark attended". Distinct kind rather
 *                            than a flag on `session.attended`; see the method.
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
 *   - `payment.cured`      — the dunning state resolved; Pulse's dunning
 *                            sequence exits on it. Fired from both cure paths.
 *   - `payment.failed`     — fired from both dunning paths in the Stripe
 *                            webhook (membership renewal, payment-plan
 *                            installment); `context.product_type` splits them
 *                            and `context.previous_status` marks the first
 *                            failure apart from Stripe's retries
 *   - `payment.payer_changed` — a membership's billing moved to another
 *                            person's account (re-home, 1.241.0); about the
 *                            new payer
 *   - `payment.invoiced`, `payment.fell_overdue`, `payment.late_fee_charged`
 *                          — tuition billing (1.236.0): a membership invoice
 *                            finalized, went unpaid past its due date (once),
 *                            and each late fee. `member_id` for every
 *                            `payment.*` kind is membership_member_id(): the
 *                            holder, or the payer of a login-less dependent.
 *   - `payment.refunded`   — every refund RefundRecorder records, full or
 *                            part, any method (1.249.0, access & money spec
 *                            §3.4); about the billing contact like every
 *                            `payment.*` kind
 *   - `membership.ended`   — ProductAccess::end_access() on a membership or
 *                            payment plan, whatever the reason (1.249.0);
 *                            Pulse's dunning and retention sequences exit on it
 *   - `waitlist.joined`    — fired from WaitlistService's insert, for member
 *                            rows only (a guest join has no Member to be about)
 *   - `waitlist.promoted`  — fired when a freed seat is OFFERED and held; the
 *                            acceptance, if it comes, is `session.booked`
 *
 * 🚨 **There is no `membership.paused`, and that is a finding, not an
 * omission.** `pulse-spec-draft.md` §14 pairs it with `payment.failed` as one
 * checklist row, so it reads like the other half of the same wiring job.
 * Booking has no such state to emit: `gg_client_packages.status` runs
 * `active | pending | past_due | exhausted | cancelled`, and
 * `PackageService::map_stripe_subscription_status()` deliberately returns
 * `null` for Stripe's own `paused` — "not managed by the sweep". The only
 * trace of the concept anywhere in the plugin is an FAQ answer in the starter
 * page importer: *"Can I freeze a membership? Reach out and we'll help you
 * pause."* It is a conversation with the studio, not a row transition.
 *
 * The state Pulse is reaching for — a member quietly drifting toward lapse —
 * is `past_due`, which is the effect `payment.failed` already reports. A
 * genuine pause is a product feature (a status, an access decision, a
 * resume date, proration), not an emission, and must not be smuggled in as
 * one. Same shape as slice 1's `wp_gg_members`: reserved in the specs,
 * created by nobody.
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
			array_merge( self::session_context( $session_id ), [ 'booking_id' => $booking_id ], $extra_context )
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
			array_merge( self::session_context( $session_id ), [ 'booking_id' => $booking_id, 'actor_id' => $actor_id ] )
		);
	}

	/**
	 * Emits `session.no_show` for a Member marked absent from a Session they
	 * had booked.
	 *
	 * 🔑 **A distinct kind, not a flag on `session.attended`.** The spec left
	 * this open (`pulse-spec-draft.md` §14). Distinct wins because the failure
	 * modes are not symmetric: a subscriber that forgets to read a
	 * `context.present = false` flag counts an absence AS attendance — silently,
	 * and in the wrong direction. It also keeps `session.attended` meaning
	 * exactly one thing to Communities' member timeline, which renders it as
	 * "was there"; a no-show is not a quieter version of that event, it is the
	 * opposite one.
	 *
	 * ⚠ A no-show is **not** the same as a cancellation. `session.cancelled`
	 * means the seat was given back; this means the seat was held and wasted.
	 * Retention automations treat them very differently, which is the whole
	 * reason Pulse asked for it.
	 *
	 * @param int $member_id  WP user ID.
	 * @param int $session_id Subject session.
	 * @param int $booking_id gg_bookings.id.
	 * @param int $actor_id   WP user ID of the acting admin / instructor, or 0
	 *                        for system.
	 */
	public static function session_no_show( int $member_id, int $session_id, int $booking_id, int $actor_id = 0 ): void {
		self::emit(
			'session.no_show',
			$member_id,
			[ 'type' => 'session', 'id' => $session_id ],
			array_merge( self::session_context( $session_id ), [ 'booking_id' => $booking_id, 'actor_id' => $actor_id ] )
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
			array_merge(
				self::session_context( $session_id ),
				[
					'booking_id' => $booking_id,
					'actor_id'   => $actor_id,
					'reason'     => $reason,
					'refunded'   => $refunded,
				]
			)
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
	 * Emits `payment.failed` when a recurring charge does not go through.
	 *
	 * 🔑 **One kind for both dunning paths, split by `context.product_type`** —
	 * the `product.purchased` precedent, and for the same reason: a membership
	 * renewal failing and a payment-plan installment failing are the same fact
	 * about the same member, and a retention automation wants them in one
	 * stream. What differs is which product is at risk, which is context.
	 *
	 * ⚠ **This fires on every retry, by design.** Stripe re-attempts a failed
	 * invoice on its own dunning schedule, so a single lapse produces several
	 * of these. `context.previous_status` is the honest discriminator: the
	 * FIRST failure carries `active` (or `pending`) and moved the row to
	 * `past_due`; every retry after it carries `past_due` and moved nothing.
	 * A subscriber that wants "the moment they started slipping" reads the
	 * first; one that wants "how hard is this failing" counts them all.
	 * Anything that messages the member must use the first, or it mails
	 * somebody four times about one card.
	 *
	 * ⚠ There is deliberately no `membership.paused` beside this, though
	 * `pulse-spec-draft.md` §14 pairs them. Booking has no paused membership
	 * state to emit — see the class docblock.
	 *
	 * @param int    $member_id          WP user ID; 0 / negative is a no-op.
	 * @param int    $product_id         The package / membership post id.
	 * @param string $product_type       'membership' | 'payment_plan'.
	 * @param int    $client_package_id  gg_client_packages.id — the at-risk row.
	 * @param string $previous_status    The row's status BEFORE this failure.
	 * @param string $grace_until        UTC 'Y-m-d H:i:s' the grace window ends,
	 *                                   or '' when the failure opened none.
	 * @param array  $extra              More context — payer_context() (1.236.0).
	 */
	public static function payment_failed( int $member_id, int $product_id, string $product_type, int $client_package_id, string $previous_status, string $grace_until = '', array $extra = [] ): void {
		self::emit(
			'payment.failed',
			$member_id,
			[ 'type' => 'product', 'id' => $product_id ],
			array_merge(
				[
					'product_type'      => $product_type,
					'client_package_id' => $client_package_id,
					'previous_status'   => $previous_status,
					'grace_until'       => $grace_until,
				],
				$extra
			)
		);
	}

	/**
	 * Emits `payment.cured` when a dunning state resolves.
	 *
	 * 🚨 **Added because its absence made a shipped feature unsafe, not for
	 * completeness.** Pulse's dunning sequence is exit-on-goal — §6.5 of
	 * `pulse-spec-draft.md` makes that mandatory — and the goal is "the card
	 * went through". Without this kind on the bus there is no event that means
	 * recovery, so a member whose payment cured on Tuesday keeps receiving
	 * "your payment failed" on Thursday and again on Sunday.
	 *
	 * `gather_grove_membership_payment_cured` has existed for the grace-window
	 * automations since the pwyw work, but a plugin-local `do_action` is not the
	 * activity stream: siblings cannot see it, and the timeline cannot record
	 * it. This is the same gap `payment.failed` had before §14 caught it, one
	 * step further along the same lifecycle.
	 *
	 * ⚠ Fires only for a row that was genuinely **in dunning**. An ordinary
	 * `pending → active` first charge is a purchase, not a cure, and reporting
	 * it as one would let a win-back exit for somebody who never lapsed.
	 *
	 * @param int    $member_id         WP user ID; 0 / negative is a no-op.
	 * @param int    $product_id        The package / membership post id.
	 * @param string $product_type      'membership' | 'payment_plan'.
	 * @param int    $client_package_id gg_client_packages.id — the recovered row.
	 * @param string $previous_status   The row's status BEFORE the cure; always 'past_due'.
	 * @param array  $extra             More context — payer_context() (1.236.0).
	 */
	public static function payment_cured( int $member_id, int $product_id, string $product_type, int $client_package_id, string $previous_status = 'past_due', array $extra = [] ): void {
		self::emit(
			'payment.cured',
			$member_id,
			[ 'type' => 'product', 'id' => $product_id ],
			array_merge(
				[
					'product_type'      => $product_type,
					'client_package_id' => $client_package_id,
					'previous_status'   => $previous_status,
				],
				$extra
			)
		);
	}

	/**
	 * Emits `payment.invoiced` when a membership invoice is finalized
	 * (tuition billing §6; webhook `invoice.finalized`).
	 *
	 * ⚠ Only for an invoice that asks for money: one the family's pay-ahead
	 * credit already covered finalizes at $0 and is paid on the spot, and an
	 * "invoiced" event for it would start a reminder about nothing. The
	 * caller skips those.
	 *
	 * @param int                  $member_id  See membership_member_id().
	 * @param int                  $product_id The package post id.
	 * @param array<string, mixed> $context    { client_package_id, invoice_id,
	 *        amount_cents, currency, due_at, hosted_invoice_url,
	 *        collection_method } plus payer_context().
	 */
	public static function payment_invoiced( int $member_id, int $product_id, array $context ): void {
		self::emit(
			'payment.invoiced',
			$member_id,
			[ 'type' => 'product', 'id' => $product_id ],
			array_merge( [ 'product_type' => 'membership' ], $context )
		);
	}

	/**
	 * Emits `payment.fell_overdue` — ONCE per invoice, from the first morning
	 * sweep after its due date (tuition billing §6). The once-ness is the
	 * caller's: LateFees stamps the Stripe invoice before emitting.
	 *
	 * 🔑 There is deliberately no "still overdue" event. A reminder every few
	 * days while it stays unpaid is a timer keyed off this one, and it exits
	 * on `payment.cured`.
	 *
	 * @param array<string, mixed> $context { client_package_id, invoice_id,
	 *        amount_cents, currency, due_at, first_fee_at, fee_amount_cents,
	 *        hosted_invoice_url, collection_method } plus payer_context().
	 */
	public static function payment_fell_overdue( int $member_id, int $product_id, array $context ): void {
		self::emit(
			'payment.fell_overdue',
			$member_id,
			[ 'type' => 'product', 'id' => $product_id ],
			array_merge( [ 'product_type' => 'membership' ], $context )
		);
	}

	/**
	 * Emits `payment.late_fee_charged` for each late fee added (tuition
	 * billing §4/§6).
	 *
	 * @param array<string, mixed> $context { client_package_id, invoice_id,
	 *        fee_number, fee_amount_cents, fees_total_cents, next_fee_at,
	 *        currency, delivery } plus payer_context().
	 */
	public static function payment_late_fee_charged( int $member_id, int $product_id, array $context ): void {
		self::emit(
			'payment.late_fee_charged',
			$member_id,
			[ 'type' => 'product', 'id' => $product_id ],
			array_merge( [ 'product_type' => 'membership' ], $context )
		);
	}

	/**
	 * Emits `payment.payer_changed` once per completed membership re-home
	 * (docs/household-payer-billing-spec.md §7.6, decided Q12; Booking
	 * 1.241.0): who pays for a membership moved to another person's account.
	 * It is about the NEW payer — `member_id` is their WP user, so Pulse's
	 * household billing view follows the money at once instead of at the
	 * next invoice. `context.member_client_id` names the member, who keeps
	 * the membership (rule 41).
	 *
	 * Not a lapse and not a purchase: no `membership.*` / `product.*` kind
	 * fires for a re-home.
	 *
	 * @param int                  $member_id  The new payer's WP user id.
	 * @param int                  $product_id The package post id.
	 * @param array<string, mixed> $context    { client_package_id,
	 *        member_client_id, payer_user_id, from_payer_user_id,
	 *        to_payer_user_id, from_payer_client_id, to_payer_client_id,
	 *        next_due_at, reason, rehome_id }.
	 */
	public static function payment_payer_changed( int $member_id, int $product_id, array $context ): void {
		self::emit(
			'payment.payer_changed',
			$member_id,
			[ 'type' => 'product', 'id' => $product_id ],
			array_merge( [ 'product_type' => 'membership' ], $context )
		);
	}

	/**
	 * Emits `payment.refunded` for every refund recorded
	 * (RefundRecorder::record(), 1.249.0, access & money spec §3.4): full or
	 * part, card, cash, comp or credit, from any screen or the Stripe
	 * Dashboard. Fired once per refund — a webhook replay, or the webhook that
	 * follows Booking's own button, finds the refund already recorded and
	 * emits nothing.
	 *
	 * @param int                  $member_id  See membership_member_id() — the billing contact.
	 * @param int                  $product_id The package post id — or, for a gift
	 *                                         card (1.251.0, rule 215), the gift card id.
	 * @param array<string, mixed> $context    { product_type, client_package_id,
	 *        refund_id, amount_cents, refunded_total_cents, is_full, method,
	 *        source, currency } plus payer_context(); a gift card adds gift_card_id.
	 * @param string               $subject_type 'product' (default) or 'gift_card'
	 *                                         (the subject is `{ type: 'gift_card', id }`).
	 */
	public static function payment_refunded( int $member_id, int $product_id, array $context, string $subject_type = 'product' ): void {
		self::emit(
			'payment.refunded',
			$member_id,
			[ 'type' => 'gift_card' === $subject_type ? 'gift_card' : 'product', 'id' => $product_id ],
			$context
		);
	}

	/**
	 * Emits `membership.ended` when a membership's or payment plan's access
	 * ends — cancelled now, lapsed in Stripe, defaulted, expired, a checkout
	 * that never paid, refunded or disputed (ProductAccess::end_access(),
	 * 1.249.0, access & money spec §3.4). Pulse's dunning and retention
	 * sequences exit on it ($-11). A pack ending fires no activity kind.
	 *
	 * @param int                  $member_id  See membership_member_id().
	 * @param int                  $product_id The package post id.
	 * @param array<string, mixed> $context    { product_type, client_package_id,
	 *        reason, ended_at, source } plus payer_context().
	 */
	public static function membership_ended( int $member_id, int $product_id, array $context ): void {
		self::emit(
			'membership.ended',
			$member_id,
			[ 'type' => 'product', 'id' => $product_id ],
			$context
		);
	}

	/**
	 * Who a `payment.*` event is about — its `member_id` (tuition billing,
	 * Booking 1.236.0): the client BILLING messages go to,
	 * `ClientService::billing_contact_client_id()` — the household payer for
	 * any child (with or without a login of their own), the holder otherwise.
	 *
	 * 🔑 Why. A login-less dependent has no WordPress user, so these events
	 * used to vanish — at a school, nearly every membership. And a teenager
	 * with a login is not who a bill is for (Rob, 2026-10-06): Pulse emails
	 * the event's member, so the event names the parent. `context.
	 * member_client_id` still names the child. Falls back to the holder's own
	 * user when the payer has none.
	 *
	 * Pass the membership ROW (1.239.0) wherever there is one: the answer
	 * then comes from `ClientService::billing_contact_for_membership()`, which
	 * knows who pays for that membership (docs/household-payer-billing-spec.md
	 * §3.5). A bare gg_clients.id still works, for callers with no row.
	 *
	 * @param int|object $membership gg_client_packages row, or the holder's gg_clients.id.
	 */
	public static function membership_member_id( int|object $membership ): int {
		[ $client_id, $contact ] = self::holder_and_contact( $membership );
		$user                    = $contact > 0 ? self::resolve_user_id_from_client_id( $contact ) : 0;

		return $user > 0 ? $user : self::resolve_user_id_from_client_id( $client_id );
	}

	/**
	 * The two identity keys every `payment.*` context carries: the holder's
	 * gg_clients.id, and the WP user billing messages go to (the same user as
	 * the event's `member_id`; 0 when unresolvable).
	 *
	 * @param int|object $membership gg_client_packages row, or the holder's gg_clients.id.
	 * @return array{member_client_id: int, payer_user_id: int}
	 */
	public static function payer_context( int|object $membership ): array {
		[ $client_id, $contact ] = self::holder_and_contact( $membership );

		return [
			'member_client_id' => $client_id,
			'payer_user_id'    => $contact > 0 ? self::resolve_user_id_from_client_id( $contact ) : 0,
		];
	}

	/**
	 * The holder's gg_clients.id and the billing contact's, from a membership
	 * row (row-aware, 1.239.0) or a bare holder id (rule 190's resolver).
	 *
	 * @return array{0: int, 1: int}
	 */
	private static function holder_and_contact( int|object $membership ): array {
		if ( is_object( $membership ) ) {
			return [ (int) ( $membership->client_id ?? 0 ), ClientService::billing_contact_for_membership( $membership ) ];
		}

		return [ $membership, ClientService::billing_contact_client_id( $membership ) ];
	}

	/**
	 * Emits `waitlist.joined` when a Member takes a place in a session queue.
	 *
	 * ⚠ **Silent for guest joins, and that is not a bug to fix here.** A
	 * waitlist row may carry `guest_email` with no `client_id`, so there is no
	 * Member the event could be about — `emit()`'s non-positive no-op is
	 * exactly right. It does mean waitlist demand always reads LOW against the
	 * table; anything sizing demand must count `gg_waitlist`, not this stream.
	 *
	 * @param int $member_id   WP user ID; 0 / negative is a no-op.
	 * @param int $session_id  Subject session.
	 * @param int $waitlist_id gg_waitlist.id.
	 * @param int $position    Place in the queue at the time of joining.
	 */
	public static function waitlist_joined( int $member_id, int $session_id, int $waitlist_id, int $position ): void {
		self::emit(
			'waitlist.joined',
			$member_id,
			[ 'type' => 'session', 'id' => $session_id ],
			[ 'waitlist_id' => $waitlist_id, 'position' => $position ]
		);
	}

	/**
	 * Emits `waitlist.promoted` when a seat opens and is offered to a Member.
	 *
	 * ⚠ **Promoted is an OFFER, not a booking.** The seat is held, the member
	 * has been emailed, and the row is at `notified` — they still have to
	 * accept before the expiry cron passes it down the queue. A subscriber
	 * that reads this as attendance intent will be wrong most of the time it
	 * matters; the booking that may follow emits `session.booked` on its own.
	 *
	 * 🚨 **Never call this from inside `WaitlistService::promote_next`'s
	 * listener try/catch.** That block rolls the row back to `waiting` and
	 * releases the held seat if any listener throws — so an emission made
	 * there puts the whole `gather_grove/activity` bus, and every subscriber
	 * on it, in a position to cancel a member's spot. A feed-ingest error
	 * must not be able to take away someone's seat.
	 *
	 * @param int $member_id   WP user ID; 0 / negative is a no-op.
	 * @param int $session_id  Subject session.
	 * @param int $waitlist_id gg_waitlist.id.
	 */
	public static function waitlist_promoted( int $member_id, int $session_id, int $waitlist_id ): void {
		self::emit(
			'waitlist.promoted',
			$member_id,
			[ 'type' => 'session', 'id' => $session_id ],
			[ 'waitlist_id' => $waitlist_id ]
		);
	}

	/**
	 * Per-request memo for {@see session_context()} — a walk-in sweep or a
	 * cron completion pass emits for many members of the SAME session.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private static array $session_context_cache = [];

	/**
	 * What every `session.*` event says about the Session it is about.
	 *
	 * 🔑 **Resolved here, once, not at the call sites.** `session.booked`
	 * used to carry only `booking_id`, which meant a subscriber wanting to
	 * act on *what kind of class* was booked — "tag Interest: Yoga when
	 * someone books a Yoga class" — had nothing to match on. Pulse's trigger
	 * filter matches an event's own context by scalar equality or one-of-list,
	 * and a missing key never matches (deliberately: `TriggerFilter`). So the
	 * class and its category have to be ON the event. Doing it in the emitter
	 * means all eight emission paths (three for booked, five for attended,
	 * two for no-show, one for cancelled) agree, and a ninth cannot forget.
	 *
	 * Keys (all absent when the session cannot be read — never half-filled):
	 * - `class_id`      — the `ggrove_class` post
	 * - `class_type_id` — primary `ggrove_class_type` term id (the shape
	 *                     `activity-events.md` §2 already listed as typical)
	 * - `category`      — primary `ggrove_class_category` term **slug**, a
	 *                     scalar, so a filter can say `{"category": ["yoga",
	 *                     "gentle-yoga"]}`
	 * - `categories`    — every category slug, for consumers that want them all
	 * - `starts_at`     — ISO 8601 UTC
	 *
	 * ⚠ Explicit keys passed by a caller win over these (array_merge order), so
	 * a call site that already knew `starts_at` keeps its own value.
	 *
	 * ⚠ Defensive by design: a `$wpdb` without `get_row()` (the unit-test
	 * stub), an unknown session, or a WordPress without the taxonomy functions
	 * loaded all yield `[]`, and the event is emitted exactly as before —
	 * enrichment never blocks an emission (rule 7 in the class docblock).
	 *
	 * @return array<string, mixed>
	 */
	public static function session_context( int $session_id ): array {
		if ( $session_id <= 0 ) {
			return [];
		}

		if ( isset( self::$session_context_cache[ $session_id ] ) ) {
			return self::$session_context_cache[ $session_id ];
		}

		global $wpdb;

		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_row' ) || ! method_exists( $wpdb, 'prepare' ) ) {
			return [];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT class_id, start_datetime FROM %i WHERE id = %d",
				DbTables::sessions(),
				$session_id
			),
			ARRAY_A
		);

		if ( ! is_array( $row ) || (int) ( $row['class_id'] ?? 0 ) <= 0 ) {
			self::$session_context_cache[ $session_id ] = [];
			return [];
		}

		$class_id = (int) $row['class_id'];
		$context  = [ 'class_id' => $class_id ];

		$starts = (string) ( $row['start_datetime'] ?? '' );
		if ( '' !== $starts ) {
			$ts = strtotime( $starts . ' UTC' );
			if ( false !== $ts ) {
				$context['starts_at'] = gmdate( 'c', $ts );
			}
		}

		if ( function_exists( 'get_the_terms' ) ) {
			$types = get_the_terms( $class_id, 'ggrove_class_type' );
			if ( is_array( $types ) && isset( $types[0]->term_id ) ) {
				$context['class_type_id'] = (int) $types[0]->term_id;
			}

			$cats = get_the_terms( $class_id, 'ggrove_class_category' );
			if ( is_array( $cats ) ) {
				$slugs = array_values( array_filter( array_map(
					static fn( $t ): string => (string) ( $t->slug ?? '' ),
					$cats
				) ) );
				if ( $slugs ) {
					$context['category']   = $slugs[0];
					$context['categories'] = $slugs;
				}

				// 1.207.0: the assigned categories AND every ancestor, so a
				// subscriber matching "Ceramics" also sees a class filed
				// under Ceramics › Wheel Throwing (same cascade as rule 170).
				$tree = self::category_tree( $cats );
				if ( $tree ) {
					$context['category_tree'] = $tree;
				}
			}
		}

		self::$session_context_cache[ $session_id ] = $context;

		return $context;
	}

	/**
	 * Slugs of the given ggrove_class_category terms plus every ancestor of
	 * each — assigned terms first, then ancestors nearest-first, deduped.
	 *
	 * @param array<int, object> $terms Terms from get_the_terms().
	 * @return list<string>
	 */
	public static function category_tree( array $terms ): array {
		$slugs = [];
		$ids   = [];

		foreach ( $terms as $term ) {
			$slug = (string) ( $term->slug ?? '' );
			if ( '' !== $slug ) {
				$slugs[] = $slug;
			}
			$ids[] = (int) ( $term->term_id ?? 0 );
		}

		if ( function_exists( 'get_ancestors' ) && function_exists( 'get_term' ) ) {
			foreach ( $ids as $term_id ) {
				if ( $term_id <= 0 ) {
					continue;
				}
				foreach ( (array) get_ancestors( $term_id, 'ggrove_class_category', 'taxonomy' ) as $ancestor_id ) {
					$ancestor = get_term( (int) $ancestor_id, 'ggrove_class_category' );
					if ( is_object( $ancestor ) && isset( $ancestor->slug ) && '' !== (string) $ancestor->slug ) {
						$slugs[] = (string) $ancestor->slug;
					}
				}
			}
		}

		return array_values( array_unique( $slugs ) );
	}

	/**
	 * Drops the per-request memo — for tests, and for long-running CLI loops
	 * that edit a class between emissions.
	 */
	public static function reset_session_context_cache(): void {
		self::$session_context_cache = [];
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
