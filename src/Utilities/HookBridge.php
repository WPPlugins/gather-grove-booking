<?php
declare( strict_types=1 );

namespace GatherGrove\Booking\Utilities;

defined( 'ABSPATH' ) || exit;

/**
 * HookBridge — re-fires Booking's legacy underscore-style hooks under
 * their canonical slash-style names per
 * `gather-grove-core/docs/ecosystem-conventions.md` §1.
 *
 * Centralizes the B-3 alignment work that was deferred from May 2026
 * pre-launch planning into a single mapping + a single set of
 * `add_action` registrations. Every emission site in Booking continues
 * to call `do_action( 'gather_grove_X', ... )` exactly as before;
 * this class listens at priority 10 on each legacy hook and re-fires
 * `do_action( 'gather_grove/booking/X', ... )` with the same arguments,
 * so subscribers can listen at either name and get the same events.
 *
 * Why this pattern over dual-emit-at-each-site:
 *
 *   - **Zero changes at emission sites.** The 38 do_action calls
 *     scattered across Services / Admin / REST / Cron stay as-is.
 *     Reviewable as a single self-contained file.
 *
 *   - **Single source of truth for the legacy→canonical mapping.**
 *     Future plugins or sibling subsystems can read `HookBridge::MAP`
 *     directly to discover the canonical naming.
 *
 *   - **Backcompat preserved indefinitely.** Existing studio
 *     customizations + third-party listeners on the underscore-style
 *     hooks keep working. The slash-style hooks are a strict superset
 *     of what was available pre-Session-C.
 *
 *   - **Trivial removal path at Booking 2.0.** When B-3's backcompat
 *     window closes, delete this class + migrate emission sites to
 *     fire canonical names directly. Listeners that haven't moved off
 *     legacy will need to migrate in lockstep, but the call-out is
 *     localized to one removal.
 *
 * Known semantic wart: a priority-10 listener on the canonical hook
 * fires AFTER any priority-10 listener on the legacy hook (because
 * the bridge listener runs first at priority 10, then re-fires
 * canonical, which then runs ITS priority-10 listeners). In practice
 * almost no studio customization depends on cross-hook priority
 * ordering — but if a future feature does, dual-emit-at-source
 * resolves it.
 *
 * Mapping convention: for every `gather_grove_<event>` legacy hook,
 * the canonical equivalent is `gather_grove/booking/<event>`. The
 * mechanical substitution rule (`gather_grove_` → `gather_grove/booking/`)
 * produces the canonical name in all cases. Hooks that already use
 * slash-style (`gather_grove/migrate/*`, `gather_grove/booking/*`
 * added in Session A) are not in the mapping — they're already
 * canonical.
 *
 * Hooks deliberately NOT in the mapping:
 *
 *   - `gather_grove_attendance_marked_attended` / `_no_show` (rule 101)
 *     — Session A wired the canonical bridge event
 *     `gather_grove/booking/attendance_recorded` separately, with a
 *     different signature (per-session-batch). The legacy attendance
 *     hooks remain Booking-internal automation hooks; no canonical
 *     alias.
 *
 *   - `gather_grove_booking_payment_confirmed` (rule 83) — already
 *     a canonical-quality name even in underscore-style; no alias
 *     needed for the alignment goal.
 *
 *   - `gather_grove_substitute_assigned` / `_cleared` (rule 51) —
 *     same: Booking-internal automation hooks.
 *
 *   - `gather_grove_session_cancelled` — Session A's
 *     `gather_grove/booking/session_cancelled` already covers it via
 *     dual-emit at the 3 emission sites.
 *
 * @package GatherGrove\Booking\Utilities
 * @since 0.7.77-beta (alignment Session C)
 */

final class HookBridge {

	/**
	 * legacy hook name => canonical hook name.
	 *
	 * Every entry follows the mechanical substitution rule
	 * `gather_grove_` → `gather_grove/booking/`. Maintained explicitly
	 * rather than computed at runtime so the mapping is greppable +
	 * the deprecation surface is visible in a single read.
	 *
	 * @var array<string, string>
	 */
	public const MAP = array(
		'gather_grove_booking_cancelled'           => 'gather_grove/booking/booking_cancelled',
		'gather_grove_booking_confirmed'           => 'gather_grove/booking/booking_confirmed',
		'gather_grove_booking_refunded_via_webhook' => 'gather_grove/booking/booking_refunded_via_webhook',
		'gather_grove_class_draft_created'         => 'gather_grove/booking/class_draft_created',
		'gather_grove_client_created_for'          => 'gather_grove/booking/client_created_for',
		'gather_grove_closure_completed'           => 'gather_grove/booking/closure_completed',
		'gather_grove_closure_created'             => 'gather_grove/booking/closure_created',
		'gather_grove_enrollment_created'          => 'gather_grove/booking/enrollment_created',
		'gather_grove_enrollment_paid'             => 'gather_grove/booking/enrollment_paid',
		'gather_grove_generate_sessions_for_class' => 'gather_grove/booking/generate_sessions_for_class',
		'gather_grove_guest_converted'             => 'gather_grove/booking/guest_converted',
		'gather_grove_invoice_membership_pending'  => 'gather_grove/booking/invoice_membership_pending',
		'gather_grove_invoice_paid'                => 'gather_grove/booking/invoice_paid',
		'gather_grove_membership_cancelled'        => 'gather_grove/booking/membership_cancelled',
		'gather_grove_membership_checkout_expired' => 'gather_grove/booking/membership_checkout_expired',
		'gather_grove_membership_gifted'           => 'gather_grove/booking/membership_gifted',
		'gather_grove_membership_payment_failed'   => 'gather_grove/booking/membership_payment_failed',
		'gather_grove_membership_renewed'          => 'gather_grove/booking/membership_renewed',
		'gather_grove_membership_signup_payment_failed' => 'gather_grove/booking/membership_signup_payment_failed',
		'gather_grove_package_exhausted'           => 'gather_grove/booking/package_exhausted',
		'gather_grove_package_gifted'              => 'gather_grove/booking/package_gifted',
		'gather_grove_package_purchased'           => 'gather_grove/booking/package_purchased',
		'gather_grove_register_payment_gateways'   => 'gather_grove/booking/register_payment_gateways',
		'gather_grove_session_auto_completed'      => 'gather_grove/booking/session_auto_completed',
		'gather_grove_session_completed'           => 'gather_grove/booking/session_completed',
		'gather_grove_session_edited'              => 'gather_grove/booking/session_edited',
		'gather_grove_session_generated'           => 'gather_grove/booking/session_generated',
		'gather_grove_waitlist_joined'             => 'gather_grove/booking/waitlist_joined',
		'gather_grove_waitlist_promoted'           => 'gather_grove/booking/waitlist_promoted',
	);

	/**
	 * Registers an `add_action` listener for every entry in the MAP.
	 *
	 * Called once from `Plugin::register_hooks()` early in the
	 * `plugins_loaded` lifecycle so the bridge is wired before any
	 * subsystem fires its hooks.
	 *
	 * `accepted_args` of 20 is generous — the largest legacy hook
	 * signature ships 5 arguments (`gather_grove_client_created_for`),
	 * so 20 covers any near-future expansion. WordPress's hook system
	 * passes exactly however many args the emitter sends regardless of
	 * the listener's declared accepted_args, so the value is only an
	 * upper bound (no penalty for over-declaring).
	 */
	public static function register_hooks(): void {
		foreach ( self::MAP as $legacy => $canonical ) {
			add_action(
				$legacy,
				static function ( ...$args ) use ( $canonical ): void {
					do_action( $canonical, ...$args );
				},
				10,
				20
			);
		}
	}

	/**
	 * Resolves a legacy hook name to its canonical slash-style equivalent.
	 *
	 * Returns null for hooks not in the bridge map — those are either
	 * already canonical (e.g., `gather_grove/migrate/*`,
	 * `gather_grove/booking/*` added in Session A) or deliberately
	 * excluded (e.g., rule 101's attendance hooks have a separate
	 * Session-A-added canonical bridge with a different signature).
	 *
	 * Useful for tests + documentation generators that need to walk
	 * the mapping.
	 */
	public static function canonical_for( string $legacy ): ?string {
		return self::MAP[ $legacy ] ?? null;
	}
}
