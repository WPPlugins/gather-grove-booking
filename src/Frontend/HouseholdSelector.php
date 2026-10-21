<?php
declare( strict_types=1 );

namespace GatherGrove\Booking\Frontend;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Services\ClientService;

/**
 * Family Accounts (Phase 1) — the shared "Who is this for?" member selector.
 *
 * Rendered by BookingFormWidget and AppointmentBookingWidget alike (one source so
 * the markup + classes stay identical across both surfaces). Shows for any
 * so a brand-new payer can add their first member self-serve mid-booking via the
 * "+ Add a family member" control (Phase 3 zero-member entry-point fix). A guest or
 * gated studio sees nothing and the common booking case is untouched. Default
 * selection is "Myself" (value 0), so the server's book_for_client_id resolution is
 * a no-op unless a member is picked.
 *
 * The "+ Add a family member" inline control posts to the household REST endpoints
 * (HouseholdController); the booking JS appends the returned member as a new,
 * pre-selected option. Markup only here — behaviour is in the booking/appointment
 * JS (rule 36 — IIFE captures config at load).
 */
final class HouseholdSelector {

	/**
	 * Renders the live selector for a resolved payer client_id. No-op only for a
	 * guest (no client_id) or a gated studio — an empty household still renders so
	 * the payer can add their first member via "+ Add a family member".
	 *
	 * @param int  $client_id The viewer's own gg_clients.id (0 for guests).
	 * @param bool $multi     Multi-select mode (checkboxes) — the booking form
	 *                        passes true so a payer can register several members
	 *                        in one submit (spec §3.1). Appointments stay
	 *                        single-select (radios) since their per-member funding
	 *                        picker re-resolves to one member.
	 * @param array{ids?: int[], plans?: array<int, array{id:int, name:string}>} $membership_gate
	 *                        A membership-restricted class (1.262.0, the booking
	 *                        form only): the qualifying package ids and the
	 *                        plans to name. Anyone in the list — "Myself"
	 *                        included — who does not hold one is listed greyed
	 *                        out with "Needs a … membership" and a link to the
	 *                        Memberships page, instead of being offered and then
	 *                        refused 403 by BookingService. Empty = no filter.
	 */
	public static function render( int $client_id, bool $multi = false, array $membership_gate = [] ): void {
		if ( $client_id <= 0 || ! ClientService::household_enabled() ) {
			return;
		}

		// 🚨 `bookable_members()`, NOT `household_members()` (1.168.0). The
		// picker must offer exactly the people the server will accept — see
		// that method's docblock for the three ways these two answers had
		// silently diverged, including a customer who could see his adult
		// daughter in this list and got a 403 when he chose her.
		$members = ClientService::bookable_members( $client_id );
		$type    = $multi ? 'checkbox' : 'radio';

		// Only the household's OWNER can add to it. A manager or a supported
		// adult reaching the add form would hit `gg_household_nesting` from
		// the REST layer — the guard is already correct server-side, so the
		// only thing left to fix is offering the action at all.
		$is_payer = ClientService::household_parent_of( $client_id ) <= 0;

		// Members the payer cannot book for YET because no birthday is on
		// file (1.240.0). Shown greyed out with the reason, never silently
		// left out — Rob: say why, and what to do next.
		$blocked = $is_payer ? ClientService::household_members_needing_birthday( $client_id ) : [];

		// A member with nobody to book for and no right to add anyone has no
		// question to answer. Render nothing rather than a "Who is this for?"
		// group whose only option is "Myself".
		if ( empty( $members ) && ! $is_payer ) {
			return;
		}

		// Progressive disclosure: with an empty household we render the SAME
		// markup but flag it `--empty`, so the CSS collapses the card chrome +
		// hides the "Who is this for?" label and the lone "Myself" radio — leaving
		// only the compact "+ Add a family member" control. The hidden "Myself"
		// radio (value 0, checked) still submits, so book_for_client_id defaults
		// cleanly. When the first member is added inline, the booking/appointment
		// JS strips `--empty` and the full selector reveals itself (rule: keep the
		// form lean for solo bookers without losing the entry point).
		//
		// A MANAGER never lands in this state: they reach the early return
		// above instead, because collapsing to a lone "+ Add a family member"
		// would offer them the one action they may not take.
		$is_empty = empty( $members ) && empty( $blocked );

		// Membership-restricted class (1.262.0): who in the list may NOT be
		// booked into it. The class form only renders for a household that
		// holds a qualifying membership somewhere (BookingFormRenderer's
		// household-scoped gate), but BookingService step 2c asks about the
		// person booked — so a parent without it could pick "Myself" and be
		// refused. Asked here with the server's own question
		// (client_has_qualifying_membership(), per attendee); the server
		// stays the gate. Someone who holds it is never touched.
		$needs_membership = [];
		$gate_reason      = '';
		$gate_url         = '';
		$gate_ids         = array_values( array_filter( array_map( 'absint', (array) ( $membership_gate['ids'] ?? [] ) ) ) );
		
		$self_blocked = isset( $needs_membership[ $client_id ] );
		if ( $self_blocked ) {
			// Nothing is pre-ticked in place of "Myself": the payer chooses
			// the member, and the booking JS asks them to if they don't.
			$is_empty = false;
		}
		$root_cls = 'gg-booking-member-selector'
			. ( $is_empty ? ' gg-booking-member-selector--empty' : '' );

		echo '<div class="' . esc_attr( $root_cls ) . '" role="group" aria-labelledby="gg-booking-member-selector-label"' . ( $multi ? ' data-multi="1"' : '' ) . ( $self_blocked ? ' data-self-unavailable="1"' : '' ) . '>';
		echo '<span class="gg-booking-member-selector__label" id="gg-booking-member-selector-label">'
			. esc_html__( 'Who is this for?', 'gather-grove-booking' );
		if ( $multi ) {
			echo ' <span class="gg-booking-member-selector__hint">'
				. esc_html__( '(select one or more)', 'gather-grove-booking' ) . '</span>';
		}
		echo '</span>';

		echo '<div class="gg-booking-member-selector__options">';
		self::option( '0', esc_html__( 'Myself', 'gather-grove-booking' ), ! $self_blocked, false, $self_blocked, $type, $self_blocked ? $gate_reason : '', $self_blocked ? $gate_url : '' );
		foreach ( $members as $m ) {
			$m_blocked = isset( $needs_membership[ (int) $m['client_id'] ] );
			self::option(
				(string) (int) $m['client_id'],
				(string) $m['name'],
				false,
				(bool) $m['is_dependent'],
				$m_blocked,
				$type,
				$m_blocked ? $gate_reason : '',
				$m_blocked ? $gate_url : ''
			);
		}
		foreach ( $blocked as $b ) {
			self::option(
				(string) (int) $b['client_id'],
				(string) $b['name'],
				false,
				false,
				true,
				$type,
				ClientService::missing_birthday_reason( (string) $b['name'] )
			);
		}
		echo '</div>'; // options

		// When several members are picked the per-member funding picker can't apply
		// — each booking is paid fresh (card/free/comp) on its own. The booking JS
		// shows this note only in multi mode.
		if ( $multi ) {
			echo '<p class="gg-booking-member-selector__multi-note" hidden>'
				. esc_html__( 'Each person is booked and paid for separately. A promo code applies to everyone in this booking and is counted once.', 'gather-grove-booking' )
				. '</p>';
		}

		if ( $is_payer ) {
			self::add_control();
		}

		echo '</div>'; // selector
	}

	/**
	 * Editor-canvas sample so studios can see/style the selector without a real
	 * household on file. Disabled inputs; same class names as the live render.
	 */
	public static function render_editor_sample( bool $multi = false ): void {
		$type = $multi ? 'checkbox' : 'radio';
		echo '<div class="gg-booking-member-selector" role="group">';
		echo '<span class="gg-booking-member-selector__label">'
			. esc_html__( 'Who is this for?', 'gather-grove-booking' );
		if ( $multi ) {
			echo ' <span class="gg-booking-member-selector__hint">'
				. esc_html__( '(select one or more)', 'gather-grove-booking' ) . '</span>';
		}
		echo '</span>';
		echo '<div class="gg-booking-member-selector__options">';
		self::option( '0', esc_html__( 'Myself', 'gather-grove-booking' ), true, false, true, $type );
		self::option( '1', 'Avery', false, true, true, $type );
		self::option( '2', 'Jordan', false, false, true, $type );
		echo '</div>';
		echo '<div class="gg-booking-member-add">';
		echo '<button type="button" class="gg-booking-member-add__toggle" disabled>'
			. esc_html__( '+ Add a family member', 'gather-grove-booking' ) . '</button>';
		echo '</div>';
		echo '</div>';
	}

	/**
	 * Renders one option. `$type` is 'radio' (single-select) or 'checkbox'
	 * (multi-select — the booking form, spec §3.1).
	 */
	/**
	 * The "Needs a … membership" line for a membership-restricted class, and
	 * where to get one: the Memberships page, anchored to the plan when there
	 * is only one (the gate panel's own deep link, rule 117). No page set →
	 * no link, just the line.
	 *
	 * @param array<int, array{id:int, name:string}> $plans Qualifying plans.
	 * @return array{0:string, 1:string} [ reason, url ]
	 */
	private static function membership_reason( array $plans ): array {
		$names = array_values( array_filter( array_map( static fn( $p ): string => (string) ( $p['name'] ?? '' ), $plans ) ) );
		$reason = $names
			? sprintf(
				/* translators: %s: membership plan name(s), joined with "or" */
				__( 'Needs a %s membership for this class.', 'gather-grove-booking' ),
				implode( ' ' . __( 'or', 'gather-grove-booking' ) . ' ', $names )
			)
			: __( 'Needs a membership for this class.', 'gather-grove-booking' );

		$url = (string) \GatherGrove\Booking\Admin\Settings\SettingsManager::get( 'general.memberships_page_url', '' );
		if ( '' !== $url && 1 === count( $plans ) && (int) ( $plans[0]['id'] ?? 0 ) > 0 ) {
			$url .= '#gg-package-' . (int) $plans[0]['id'];
		}

		return [ $reason, $url ];
	}

	private static function option( string $value, string $name, bool $checked, bool $is_dependent, bool $disabled = false, string $type = 'radio', string $reason = '', string $reason_url = '' ): void {
		$type = 'checkbox' === $type ? 'checkbox' : 'radio';
		// Build the COMPLETE input tag before wp_kses(). A prior revision ran
		// wp_kses() on a half-open `<input …` fragment (the `>` + trailing attrs
		// were echoed separately), leaving the tag unparseable — so wp_kses
		// escaped it to literal text and the radio/checkbox rendered as visible
		// "<input …>" markup. All dynamic values are esc_attr'd here.
		$input = sprintf(
			'<input type="%1$s" name="book_for_client_id" value="%2$s" data-is-dependent="%3$s"%4$s%5$s />',
			esc_attr( $type ),
			esc_attr( $value ),
			$is_dependent ? '1' : '0',
			$checked ? ' checked' : '',
			$disabled ? ' disabled' : ''
		);
		// A `$reason` marks an option that cannot be chosen yet and says why
		// (1.240.0): greyed out, with the next step beside the name.
		echo '<label class="gg-booking-member-selector__option' . ( '' !== $reason ? ' gg-booking-member-selector__option--unavailable' : '' ) . '">';
		echo wp_kses( $input, \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
		echo '<span class="gg-booking-member-selector__name">' . esc_html( $name ) . '</span>';
		if ( '' !== $reason ) {
			echo '<span class="gg-booking-member-selector__reason">' . esc_html( $reason );
			if ( '' !== $reason_url ) {
				echo ' <a class="gg-booking-member-selector__reason-link" href="' . esc_url( $reason_url ) . '">'
					. esc_html__( 'Get a membership', 'gather-grove-booking' ) . '</a>';
			}
			echo '</span>';
		}
		echo '</label>';
	}

	/**
	 * Inline "+ Add a family member" control: a toggle revealing a mini-form for
	 * a login-less dependent (name [+ DOB]) or a link-by-email for an existing
	 * adult. The booking JS decides dependent-vs-link by which field is filled.
	 */
	private static function add_control(): void {
		echo '<div class="gg-booking-member-add">';
		echo '<button type="button" class="gg-booking-member-add__toggle" aria-expanded="false">'
			. esc_html__( '+ Add a family member', 'gather-grove-booking' ) . '</button>';

		echo '<div class="gg-booking-member-add__form" hidden>';

		echo '<div class="gg-booking-member-add__row">';
		echo '<label class="gg-booking-member-add__field-label" for="gg-booking-member-add-name">'
			. esc_html__( 'Name', 'gather-grove-booking' ) . '</label>';
		echo '<input type="text" id="gg-booking-member-add-name" class="gg-booking-member-add__name" autocomplete="off" />';
		echo '</div>';

		echo '<div class="gg-booking-member-add__row">';
		echo '<label class="gg-booking-member-add__field-label" for="gg-booking-member-add-dob">'
			. esc_html__( 'Date of birth (optional)', 'gather-grove-booking' ) . '</label>';
		echo '<input type="date" id="gg-booking-member-add-dob" class="gg-booking-member-add__dob" />';
		echo '</div>';

		echo '<p class="gg-booking-member-add__or">'
			. esc_html__( '…or link an adult who already has an account:', 'gather-grove-booking' ) . '</p>';

		echo '<div class="gg-booking-member-add__row">';
		echo '<label class="gg-booking-member-add__field-label" for="gg-booking-member-add-email">'
			. esc_html__( 'Their email', 'gather-grove-booking' ) . '</label>';
		echo '<input type="email" id="gg-booking-member-add-email" class="gg-booking-member-add__email" autocomplete="off" />';
		echo '</div>';

		echo '<div class="gg-booking-member-add__actions">';
		echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-member-add__save">'
			. esc_html__( 'Add member', 'gather-grove-booking' ) . '</button>';
		echo '<span class="gg-booking-member-add__feedback" role="alert" aria-live="polite"></span>';
		echo '</div>';

		echo '</div>'; // form
		echo '</div>'; // add
	}
}
