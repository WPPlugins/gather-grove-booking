<?php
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
 * @package GatherGrove\Booking
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Utilities;

use GatherGrove\Booking\Admin\Settings\SettingsManager;

defined( 'ABSPATH' ) || exit;

final class CancellationPolicy {

	/**
	 * The notice to print, or '' when there is nothing honest to say.
	 *
	 * Order of preference:
	 *   1. The studio's own Cancellation Policy text, verbatim — the same
	 *      string the booking form shows. Their words, their commitment.
	 *   2. The window rule as the software applies it (1.184.0): on time →
	 *      payment back (credit or card, per booking.cancel_refund_to);
	 *      inside the window → late cancel, no refund.
	 *   3. Nothing at all, when the studio has cleared the window (0).
	 *
	 * @return string Plain-text notice, or ''.
	 */
	public static function notice(): string {
		$studio = (string) SettingsManager::get( 'general.cancellation_policy', '' );
		$studio = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $studio ) ) );

		if ( '' !== $studio ) {
			return $studio;
		}

		$window = (int) SettingsManager::get( 'booking.cancellation_window_hours', 24 );

		// A studio that zeroes the window is saying "cancel whenever" — which
		// is in fact what the software allows. Say nothing rather than invent
		// a rule.
		if ( $window <= 0 ) {
			return '';
		}

		// Since 1.184.0 the window is enforced and an on-time cancel really
		// returns the payment (rule 162), so the default notice can say so.
		$to_card = \GatherGrove\Booking\Services\CancellationRefund::TO_CARD === \GatherGrove\Booking\Services\CancellationRefund::client_cancel_destination();

		return $to_card
			? sprintf(
				/* translators: %d: cancellation window in hours */
				_n(
					'Cancel at least %d hour before class and you\'ll be refunded to your card (class-pack sessions and credit come back too). Later than that counts as a late cancel and isn\'t refunded.',
					'Cancel at least %d hours before class and you\'ll be refunded to your card (class-pack sessions and credit come back too). Later than that counts as a late cancel and isn\'t refunded.',
					$window,
					'gather-grove-booking'
				),
				$window
			)
			: sprintf(
				/* translators: %d: cancellation window in hours */
				_n(
					'Cancel at least %d hour before class and your payment comes back as studio credit for your next class (class-pack sessions come back too). Later than that counts as a late cancel and isn\'t refunded.',
					'Cancel at least %d hours before class and your payment comes back as studio credit for your next class (class-pack sessions come back too). Later than that counts as a late cancel and isn\'t refunded.',
					$window,
					'gather-grove-booking'
				),
				$window
			);
	}
}
