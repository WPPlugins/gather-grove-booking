<?php
/**
 * Book-button behaviour control for Gather Grove Elementor widgets.
 *
 * @package GatherGrove\Booking
 */

declare(strict_types=1);

namespace GatherGrove\Booking\Elementor\Kit;

defined( 'ABSPATH' ) || exit;

use Elementor\Controls_Manager;

/**
 * Registers the canonical "Book Button Behavior" control (Open booking popup /
 * Go to the booking page) plus the two render-time helpers a widget needs to act
 * on it: the `data-gg-modal` attribute emitter and the conditional enqueue of the
 * booking runtime.
 *
 * Prototyped on ScheduleWidget (the first modal-host consumer) and extracted here
 * so every session-rendering widget that has a Book / Waitlist / Enroll button
 * (Schedule, SessionsList, Class / Instructor / Location Sessions, ClassCard,
 * BookNowButton) offers the same on-page popup option with one line, rather than
 * each copy-pasting the control + enqueue + attribute.
 *
 * How it works end to end (rule 49 + Modal Arc):
 *  - The button stays a real `<a href=".../booking-page/?session_id=N">`. In
 *    modal mode the anchor also carries `data-gg-modal="1"`.
 *  - `gg-booking-booking-core.js` intercepts `a[data-gg-modal]` on the capture
 *    phase, reads `session_id` from the href, fetches the gate-aware booking-form
 *    fragment over REST, and opens it in GGModal. Enrollment-mode sessions
 *    short-circuit to the enrollment panel inside the same modal.
 *  - The real href is the fallback: JS off, the booking runtime not loaded, or a
 *    missing `session_id` (e.g. a ClassCard with no upcoming session) all fall
 *    through to a normal navigation. Navigate mode never adds the attribute.
 *
 * The modal does NOT require a BookingForm host on the page — the runtime fetches
 * the fragment itself. A BookingForm widget set to "Modal host" on the same page
 * only adds its per-instance Style skin; without one the popup uses the global
 * brand styles.
 *
 * Composed into a widget as a trait so the widget stays `final` (rule 145). See
 * `src/Elementor/Kit/README.md`.
 */
trait BookButtonBehavior {

	/**
	 * Register the "Book Button Behavior" SELECT inside the current controls
	 * section (the caller owns start/end_controls_section).
	 *
	 * @param array{
	 *   key?:string,
	 *   default?:string,
	 *   label?:string,
	 *   description?:string,
	 *   separator?:string,
	 *   condition?:array<string,mixed>
	 * } $args Optional overrides. `key` defaults to 'book_button_behavior' (the
	 *         persisted ScheduleWidget key — keep it so saved values carry over).
	 *         `default` is 'modal' (recommended on-page popup). Pass a tailored
	 *         `description` when a widget needs surface-specific wording (e.g.
	 *         ScheduleWidget's "Card and List views; the Calendar popover always
	 *         navigates").
	 */
	protected function gg_register_book_button_behavior( array $args = [] ): void {
		$control = [
			'label'       => $args['label'] ?? esc_html__( 'Book Button Behavior', 'gather-grove-booking' ),
			'type'        => Controls_Manager::SELECT,
			'options'     => [
				'modal'    => esc_html__( 'Open booking popup (recommended)', 'gather-grove-booking' ),
				'navigate' => esc_html__( 'Go to the booking page', 'gather-grove-booking' ),
			],
			'default'     => $args['default'] ?? 'modal',
			'description' => $args['description'] ?? esc_html__( 'Open a booking popup in place (visitors stay on this page) or send them to the booking page. The booking page stays the fallback for direct links, email links, and JS-off visitors.', 'gather-grove-booking' ),
		];

		if ( isset( $args['separator'] ) ) {
			$control['separator'] = $args['separator'];
		}
		if ( isset( $args['condition'] ) ) {
			$control['condition'] = $args['condition'];
		}

		$this->add_control( $args['key'] ?? 'book_button_behavior', $control );
	}

	/**
	 * Whether the widget's Book buttons should open the in-page modal.
	 *
	 * @param array<string,mixed> $settings Widget settings (get_settings_for_display()).
	 * @param string              $key      Control key (default 'book_button_behavior').
	 */
	protected function gg_book_button_is_modal( array $settings, string $key = 'book_button_behavior' ): bool {
		return 'modal' === ( $settings[ $key ] ?? 'modal' );
	}

	/**
	 * The attribute to splice into a Book / Waitlist / Enroll `<a>` so the core
	 * JS intercepts it. Returns ' data-gg-modal="1"' in modal mode, '' otherwise.
	 * Safe to add unconditionally on a session anchor — the JS no-ops when the
	 * href carries no `session_id`.
	 *
	 * @param array<string,mixed> $settings Widget settings.
	 * @param string              $key      Control key.
	 */
	protected function gg_book_button_modal_attr( array $settings, string $key = 'book_button_behavior' ): string {
		return $this->gg_book_button_is_modal( $settings, $key ) ? ' data-gg-modal="1"' : '';
	}

	/**
	 * Enqueue the booking runtime (GGModal + GGBookingForm + Stripe + the
	 * localized gatherGroveBooking config) when the widget is in modal mode. Call
	 * from the live render path (after the editor check). No-op in navigate mode.
	 *
	 * @param array<string,mixed> $settings Widget settings.
	 * @param string              $key      Control key.
	 */
	protected function gg_maybe_enqueue_booking_modal( array $settings, string $key = 'book_button_behavior' ): void {
		if ( $this->gg_book_button_is_modal( $settings, $key ) ) {
			wp_enqueue_script( 'gather-grove-booking' );
			// The popup's waiver gate can fetch a form waiver (#308); its Forms
			// bundle must already be on the page for it to mount.
			\GatherGrove\Booking\Services\FormsBridge::enqueue_for_all_active();
		}
	}
}
