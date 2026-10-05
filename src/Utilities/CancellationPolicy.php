<?php
/**
 * The cancellation notice a confirmation email is allowed to make.
 *
 * The contract lives on the class docblock below — kept there so the ABSPATH
 * guard sits inside the first 50 lines (Plugin Check's direct-file-access
 * scan, wp.org Round 8).
 *
 * @package GatherGrove\Booking
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Utilities;

use GatherGrove\Booking\Admin\Settings\SettingsManager;

defined( 'ABSPATH' ) || exit;

/**
 * The cancellation notice a confirmation email is allowed to make.
 *
 * This exists because the confirmation emails were promising something the
 * software does not do. Both `BookingConfirmedEmail` and
 * `EnrollmentConfirmedEmail` hardcoded "You may cancel up to %d hours before
 * your class for a full refund" — and that sentence was wrong in two
 * directions at once:
 *
 *   1. **No refund is issued.** Member-initiated cancellation has never moved
 *      money — see the note on {@see BookingService::late_cancel_booking()}:
 *      "Money is untouched either way — neither path has ever issued a
 *      refund." A studio may well refund by hand, and many do, but that is
 *      the studio's decision and not something an automated email should
 *      commit them to. Promising a refund the system will not produce is the
 *      kind of thing a member screenshots.
 *
 *   2. **The window is not enforced.** `booking.cancellation_window_hours`
 *      was read in exactly two places — these two emails — and nowhere in the
 *      cancel path. `BookingsController::cancel_booking()` always takes the
 *      normal route regardless of how close to the class it is;
 *      `late_cancel_booking()` (which does forfeit a session credit) is
 *      reachable only when staff mark someone late on the attendance roster.
 *      So the old copy also implied a restriction that does not exist.
 *
 * There was a third, quieter problem: **two settings both claimed to be the
 * cancellation policy.** A studio writes free text in Settings → General →
 * Cancellation Policy, `BookingFormWidget` shows it on the booking form, and
 * the confirmation email then ignored it and stated something else. A studio
 * could advertise "48 hours notice, no refunds" at checkout and have its own
 * confirmation contradict that minutes later. The studio's own words win here.
 *
 * ── Escaping ──────────────────────────────────────────────────────────────
 * The studio field is saved through `wp_kses_post()`, so it may carry markup,
 * while both email templates render the notice with `esc_html()`. Rather than
 * loosen the templates — unstyled studio markup inside an email table is its
 * own bug — the tags are stripped here and the notice is plain text. Keep it
 * that way unless the templates change to a kses'd render deliberately.
 *
 * ── Rule 184 (refund terms) ───────────────────────────────────────────────
 * Points 1 and 2 above are history: since 1.184.0 the window is enforced and
 * an on-time cancel really returns the money. The notice is now the terms
 * the software applies (RefundTerms — studio or per-class), with the
 * studio's free text after it. See notice().
 */
final class CancellationPolicy {

	/**
	 * The notice to print, or '' when there is nothing honest to say.
	 *
	 * Rule 184 reversed the old "studio's words win" order. Since 1.184.0 the
	 * window is enforced and money really comes back, and since rule 184 a
	 * class can carry its own terms — so the studio's general free text can
	 * no longer be the whole truth for every class. Now:
	 *
	 *   1. The refund terms as the software applies them, in plain words
	 *      (RefundTerms::describe() — the booking's class's own terms, or the
	 *      course rule for an enrollment course). Always first: it is what
	 *      will actually happen.
	 *   2. Then the studio's own Cancellation Policy text, verbatim, when
	 *      they wrote any — the same words the booking form shows. It adds
	 *      their detail; it no longer replaces the terms.
	 *
	 * @param int  $class_id ggrove_class post id (0 = the studio's terms).
	 * @param bool $course   True for an enrollment course (whole-course rule).
	 *
	 * @return string Plain-text notice, or ''.
	 */
	public static function notice( int $class_id = 0, bool $course = false ): string {
		$terms  = \GatherGrove\Booking\Services\RefundTerms::notice_for_class( $class_id, $course );
		$studio = self::studio_text();

		return trim( implode( ' ', array_filter( [ $terms, $studio ], static fn ( string $p ): bool => '' !== $p ) ) );
	}

	/** The studio's own Cancellation Policy text as plain text ('' when none). */
	public static function studio_text(): string {
		$studio = (string) SettingsManager::get( 'general.cancellation_policy', '' );
		return trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $studio ) ) );
	}
}
