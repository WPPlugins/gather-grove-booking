<?php
/**
 * Add seats to an existing booking (rule 182).
 *
 * A client who already holds a confirmed booking on an upcoming class session
 * can bring more people — named guests and/or household members — without a
 * second booking of themselves. Real incident (prod, 2026-10-03): a client
 * with a confirmed 2-seat booking (herself + a household member, paid from a
 * class pack) wanted a third seat for a guest; bookings could only be created
 * or cancelled, so the booking form dead-ended and purchase-and-book refused.
 *
 * The model is Me + Guests (rule 130 extension), extended rather than
 * paralleled:
 *
 *   - The buyer's booking stays the PARENT. Its `group_size` grows by the
 *     number of seats added, and `seats_taken` on the session grows by the
 *     same amount, inside one transaction holding the session row lock
 *     (rule 6) — so `seats_taken = SUM(group_size)` keeps holding.
 *   - Every added seat is a CHILD row (`parent_booking_id`, `group_size = 0`)
 *     for the person in it: a login-less guest_attendee client
 *     ({@see ClientService::create_guest_attendee()}) or the household member's
 *     own client row. Rosters, attendance, reports and the roster email
 *     already count a child as one person, so they count added seats with no
 *     change.
 *   - Unlike an original guest seat (a $0 `group` row whose money sits on the
 *     parent), an added seat CARRIES ITS OWN PAYMENT: its share of the card
 *     charge (a `booking_payment` row + the PaymentIntent id), its studio
 *     credit debit, or its pack draw (`gg_package_draws` keyed on the child).
 *     So everything that already returns a booking's money —
 *     restore_entitlements() and CancellationRefund — returns an added seat's
 *     money exactly, whether that one seat is cancelled or the whole booking
 *     is (the parent cancel now runs the same returns for each paid child).
 *
 * Every refusal knowable before money moves is answered by eligibility() /
 * check_seats() / check_payment(), which callers that charge first
 * (SeatsController's card rail, purchase-and-book) ask before the charge.
 * add() re-checks everything under the lock and is the authority.
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\Booking;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Models\Session;
use GatherGrove\Booking\Utilities\ClassPrice;
use GatherGrove\Booking\Utilities\Logger;
use GatherGrove\Booking\Utilities\Uuid;

final class AddSeats {

	/** Hard cap on seats in one booking, matching rule 130's group cap. */
	public const MAX_SEATS = 20;

	/** `payment_method` an ORIGINAL guest seat carries (its money is on the parent). */
	public const INCLUDED_METHOD = 'group';

	/** Ways an added seat can be paid. */
	public const METHODS = [ 'package', 'balance', 'stripe', 'free', 'comp', 'session_credit', 'cash', 'check', 'admin_override', 'invoice' ];

	/**
	 * Staff-only ways to pay: the front desk took the money in person (the
	 * admin Book Client modal's "cash" / "check" / "other"). Each seat is
	 * marked paid with its share; nothing moves online.
	 */
	public const OFFLINE_METHODS = [ 'cash', 'check', 'admin_override' ];

	/**
	 * Set `SUPPRESS_EMAIL_PREFIX . $booking_id` (30s) before add() to send no
	 * "seats added" email for that add — staff who untick "email the client",
	 * or the orphaned-charge job, which sends its own (rule 157).
	 */
	public const SUPPRESS_EMAIL_PREFIX = 'gather_grove_suppress_seats_added_';

	/**
	 * The client's own (top-level, confirmed, settled) booking on a session —
	 * the one seats are added to. 0 when there is none.
	 */
	public static function booking_for( int $session_id, int $client_id ): int {
		global $wpdb;

		if ( $session_id <= 0 || $client_id <= 0 ) {
			return 0;
		}

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM %i
				 WHERE session_id = %d
				   AND client_id = %d
				   AND status = 'confirmed'
				   AND ( parent_booking_id IS NULL OR parent_booking_id = 0 )
				   AND NOT ( payment_status = 'pending' AND ( payment_method IS NULL OR payment_method <> 'invoice' ) )
				 ORDER BY id ASC
				 LIMIT 1",
				DbTables::bookings(),
				$session_id,
				$client_id
			)
		);
	}

	/**
	 * Can seats be added to this booking, by this person, right now — and how
	 * many? Read-only.
	 *
	 * Refused (ok=false, with a code a UI can branch on) when the booking is
	 * not a confirmed top-level class booking the actor holds or manages
	 * (`not_found`, `not_yours`, `not_confirmed`, `awaiting_approval`,
	 * `payment_pending`, `not_a_class`, `course_seat`), the session cannot take
	 * bookings now (`session_started`, `registration_closed`,
	 * `session_unavailable` — BookingService::preflight(), the same questions
	 * create_booking() asks), the class takes one seat per booking
	 * (`group_booking_off`), the booking already has the most seats the class
	 * allows (`group_full`), or the session has no seats left (`session_full`
	 * — no waitlist: the waitlist holds one seat per entry, rule 130).
	 *
	 * Staff (`$staff = true`) skip the ownership check, the registration
	 * window and the group-booking toggle/cap — the front desk adds a seat
	 * the way it books a walk-in. They never skip capacity or a started class.
	 *
	 * @return array{ok:bool, code:string, message:string, booking:?object, session:?object, class_id:int, seats:int, max_add:int, seats_left:int, unit_price:float, pwyw:bool, owner_client_id:int}
	 */
	public static function eligibility( int $booking_id, int $actor_client_id, bool $staff = false ): array {
		$out = [
			'ok'              => false,
			'code'            => '',
			'message'         => '',
			'booking'         => null,
			'session'         => null,
			'class_id'        => 0,
			'seats'           => 0,
			'max_add'         => 0,
			'seats_left'      => 0,
			'unit_price'      => 0.0,
			'pwyw'            => false,
			'owner_client_id' => 0,
		];

		$booking = $booking_id > 0 ? Booking::find( $booking_id ) : null;
		if ( null === $booking ) {
			return self::refuse( $out, 'not_found', __( 'Booking not found.', 'gather-grove-booking' ) );
		}
		$out['booking']         = $booking;
		$out['owner_client_id'] = (int) ( $booking->client_id ?? 0 );
		$out['seats']           = max( 1, (int) ( $booking->group_size ?? 1 ) );

		if ( (int) ( $booking->parent_booking_id ?? 0 ) > 0 ) {
			return self::refuse( $out, 'not_yours', __( 'Seats can only be added to the main booking, not to a guest\'s seat.', 'gather-grove-booking' ) );
		}
		if ( ! $staff && ! ClientService::can_manage( $actor_client_id, $out['owner_client_id'] ) ) {
			return self::refuse( $out, 'not_yours', __( 'You can only add seats to your own booking.', 'gather-grove-booking' ) );
		}
		if ( 'pending_approval' === (string) $booking->status ) {
			return self::refuse( $out, 'awaiting_approval', __( 'This booking is waiting for approval. You can add seats once it is approved.', 'gather-grove-booking' ) );
		}
		if ( 'confirmed' !== (string) $booking->status ) {
			return self::refuse( $out, 'not_confirmed', __( 'Seats can only be added to a confirmed booking.', 'gather-grove-booking' ) );
		}
		if ( 'pending' === (string) ( $booking->payment_status ?? '' ) && 'invoice' !== (string) ( $booking->payment_method ?? '' ) ) {
			return self::refuse( $out, 'payment_pending', __( 'This booking\'s payment has not gone through yet. Please try again in a moment.', 'gather-grove-booking' ) );
		}
		if ( (int) ( $booking->enrollment_id ?? 0 ) > 0 ) {
			return self::refuse( $out, 'course_seat', __( 'Seats cannot be added to a course enrollment. Please contact the studio.', 'gather-grove-booking' ) );
		}

		$session = Session::find( (int) $booking->session_id );
		$out['session'] = $session;
		if ( null === $session || (int) ( $session->service_id ?? 0 ) > 0 || (int) ( $session->class_id ?? 0 ) <= 0 ) {
			// Appointments are single-seat (rule 127 / rule 130 forced single seat).
			return self::refuse( $out, 'not_a_class', __( 'Seats can only be added to a class booking.', 'gather-grove-booking' ) );
		}
		$class_id        = (int) $session->class_id;
		$out['class_id'] = $class_id;

		// The session-level refusals create_booking() gives, from the same
		// helper (started, closed for registration, not scheduled). Staff may
		// register past the close window, never into a started class.
		$refusal = ( new BookingService() )->preflight( (int) $session->id, null );
		if ( null !== $refusal && ! ( $staff && 'registration_closed' === (string) ( $refusal['error_code'] ?? '' ) ) ) {
			return self::refuse( $out, (string) ( $refusal['error_code'] ?? 'session_unavailable' ), (string) $refusal['message'] );
		}

		$class_max = self::MAX_SEATS;
		if ( ! $staff ) {
			if ( 1 !== (int) get_post_meta( $class_id, 'gg_class_allow_group_booking', true ) ) {
				return self::refuse( $out, 'group_booking_off', sprintf(
					/* translators: %s: the studio with its determiner (e.g. "the studio"), or its name alone */
					__( 'This class takes one seat per booking. To bring someone, they can book their own seat, or contact %s.', 'gather-grove-booking' ),
					\GatherGrove\Booking\Utilities\LabelHelper::studio_ref( 'the' )
				) );
			}
			$class_max = min( self::MAX_SEATS, max( 1, (int) get_post_meta( $class_id, 'gg_class_max_group_size', true ) ) );
		}
		if ( $out['seats'] >= $class_max ) {
			return self::refuse( $out, 'group_full', sprintf(
				/* translators: %d: the most seats one booking may hold */
				_n( 'Your booking already has the most seats this class allows (%d).', 'Your booking already has the most seats this class allows (%d).', $class_max, 'gather-grove-booking' ),
				$class_max
			) );
		}

		$seats_left = CapacityService::is_unlimited( (int) $session->capacity )
			? self::MAX_SEATS
			: max( 0, (int) $session->capacity - (int) $session->seats_taken );
		$out['seats_left'] = $seats_left;
		if ( $seats_left <= 0 ) {
			return self::refuse( $out, 'session_full', __( 'This class is full, so no more seats can be added.', 'gather-grove-booking' ) );
		}

		$out['max_add']    = max( 0, min( $class_max - $out['seats'], $seats_left ) );
		// The class's own drop-in price through the booking form's reader
		// (filter included) — before any member price (quote() applies those).
		$out['unit_price'] = round( ClassPrice::dropin_for_session( $class_id, (int) $session->id, self::user_of( $staff ? $out['owner_client_id'] : $actor_client_id ) ), 2 );
		$out['pwyw']       = ClassPrice::is_pwyw( $class_id );
		$out['ok']         = true;

		return $out;
	}

	/**
	 * Checks the people being added. Each seat is either a household member
	 * (`client_id` — must be someone the actor may book for, i.e. in
	 * ClientService::bookable_members(), the ONE picker source) or a guest
	 * (`name`, optional `email`). Refuses a member already booked on the
	 * session or booked elsewhere at that time (BookingService helpers), a
	 * member who owes a waiver (the actor signs it for them first; staff get a
	 * "waiver pending" note instead), the booking's own holder, the same
	 * person twice, a nameless guest, and more seats than the booking can take.
	 *
	 * @param array<int, array<string, mixed>> $seats Raw seats.
	 * @param array<string, mixed>             $elig  eligibility() result (ok).
	 *
	 * @return array{ok:bool, code:string, message:string, seats:list<array{kind:string, client_id:int, name:string, email:string, pending_note:string}>, data:array<string,mixed>}
	 */
	public static function check_seats( array $seats, array $elig, int $actor_client_id, bool $staff = false ): array {
		$out = [ 'ok' => false, 'code' => '', 'message' => '', 'seats' => [], 'data' => [] ];

		$session  = $elig['session'];
		$class_id = (int) $elig['class_id'];
		$owner    = (int) $elig['owner_client_id'];

		if ( [] === $seats ) {
			return self::refuse( $out, 'no_seats', __( 'Choose who is coming.', 'gather-grove-booking' ) );
		}
		if ( count( $seats ) > (int) $elig['max_add'] ) {
			return self::refuse( $out, 'too_many_seats', sprintf(
				/* translators: %d: number of seats that can still be added */
				_n( 'Only %d more seat can be added to this booking.', 'Only %d more seats can be added to this booking.', (int) $elig['max_add'], 'gather-grove-booking' ),
				(int) $elig['max_add']
			) );
		}

		$bookable = [];
		if ( ClientService::household_enabled() || $staff ) {
			foreach ( ClientService::bookable_members( $staff ? $owner : $actor_client_id ) as $member ) {
				$bookable[ (int) $member['client_id'] ] = $member;
			}
		}

		$booking_service = new BookingService();
		$seen            = [];
		foreach ( $seats as $raw ) {
			$raw       = is_array( $raw ) ? $raw : [];
			$member_id = absint( $raw['client_id'] ?? 0 );

			if ( $member_id > 0 ) {
				if ( $member_id === $owner || ! isset( $bookable[ $member_id ] ) ) {
					return self::refuse( $out, 'not_household_member', __( 'You can only add people from your household — or add them as a guest.', 'gather-grove-booking' ) );
				}
				if ( isset( $seen[ $member_id ] ) ) {
					return self::refuse( $out, 'duplicate_seat', __( 'The same person can only take one seat.', 'gather-grove-booking' ) );
				}
				$seen[ $member_id ] = true;
				$name               = (string) $bookable[ $member_id ]['name'];

				if ( Booking::exists_for_session_and_client( (int) $session->id, $member_id ) ) {
					return self::refuse( $out, 'already_booked', sprintf(
						/* translators: %s: household member's name */
						__( '%s is already booked into this class.', 'gather-grove-booking' ),
						$name
					), [ 'client_id' => $member_id ] );
				}
				$overlap = $booking_service->window_refusal( $member_id, (string) $session->start_datetime, (string) $session->end_datetime, (int) $session->id );
				if ( null !== $overlap ) {
					return self::refuse( $out, 'time_overlap', sprintf(
						/* translators: %s: household member's name */
						__( '%s already has something booked at this time.', 'gather-grove-booking' ),
						$name
					), [ 'client_id' => $member_id ] );
				}

				$pending_note = '';
				$unsigned     = WaiverService::gate_unsigned_waiver_ids_for( $member_id, $class_id );
				if ( [] !== $unsigned ) {
					if ( ! $staff ) {
						return self::refuse( $out, 'waiver_required', sprintf(
							/* translators: %s: household member's name */
							__( '%s needs to sign the waiver for this class before they can be added. Please sign it for them, then add the seat.', 'gather-grove-booking' ),
							$name
						), [
							'client_id'  => $member_id,
							'waiver_ids' => array_map( 'intval', $unsigned ),
							'sign_url'   => \GatherGrove\Booking\REST\Controllers\ClientWaiverController::signing_url( $member_id ),
						] );
					}
					$pending_note = sprintf(
						/* translators: %s: comma-separated waiver IDs */
						__( '⚠ Waiver pending (added seat) — unsigned waiver ID(s): %s', 'gather-grove-booking' ),
						implode( ', ', array_map( 'intval', $unsigned ) )
					);
				}

				$out['seats'][] = [ 'kind' => 'member', 'client_id' => $member_id, 'name' => $name, 'email' => '', 'pending_note' => $pending_note ];
				continue;
			}

			$name  = trim( sanitize_text_field( (string) ( $raw['name'] ?? '' ) ) );
			$email = sanitize_email( (string) ( $raw['email'] ?? '' ) );
			if ( '' === $name ) {
				return self::refuse( $out, 'guest_name_required', __( 'Each guest needs a name.', 'gather-grove-booking' ) );
			}
			$key = 'g:' . mb_strtolower( $name );
			if ( isset( $seen[ $key ] ) ) {
				return self::refuse( $out, 'duplicate_seat', __( 'Each guest needs a different name.', 'gather-grove-booking' ) );
			}
			$seen[ $key ]   = true;
			$out['seats'][] = [ 'kind' => 'guest', 'client_id' => 0, 'name' => $name, 'email' => $email, 'pending_note' => '' ];
		}

		$out['ok'] = true;
		return $out;
	}

	/**
	 * Which household-member seats their OWN membership covers. A membership
	 * is non-transferable (rule 41) — the actor's can never pay for someone
	 * else — but a member who holds one that covers this class rides on it,
	 * at no charge, whatever the rest of the seats are paid with.
	 *
	 * @param list<array<string, mixed>> $seats check_seats() seats.
	 *
	 * @return array<int, int> seat index => that member's client_package_id.
	 */
	public static function membership_covered( array $seats, int $class_id ): array {
		$covered = [];
		
		return $covered;
	}

	/**
	 * What `$paid_seats` seats cost at the class's own price, before any
	 * member price or promo. quote() is what a seat really costs.
	 */
	public static function amount_due( array $elig, int $paid_seats ): float {
		return round( (float) $elig['unit_price'] * max( 0, $paid_seats ), 2 );
	}

	/**
	 * What each new seat costs, by the class's real pricing rules — the ones
	 * the booking form charges a booking by (rule 182 follow-up):
	 *
	 *   - a member whose OWN membership covers the class: $0, the membership
	 *     pays (membership_covered(); rule 41 — never someone else's);
	 *   - Pay-What-You-Want (rule 135): the amount the payer names per seat,
	 *     inside the class's bounds (ClassPrice::pwyw_refusal()), or the
	 *     suggested amount (ClassPrice::suggested()) when none is named; member pricing never applies;
	 *   - otherwise the drop-in price (ClassPrice::dropin_for_session(), the
	 *     booking form's reader) less the best member price either the payer
	 *     or the seat's own person holds (PackageService member discount) —
	 *     a group booking prices every seat at the booker's member price, and
	 *     a household member's own membership can price their own seat.
	 *
	 * @param array<string, mixed>       $elig   eligibility() result (ok).
	 * @param list<array<string, mixed>> $seats  check_seats() seats.
	 * @param int                        $payer  gg_clients.id paying.
	 * @param float|null                 $chosen PWYW amount per seat, or null.
	 *
	 * @return array{prices:list<float>, covered:array<int,int>, paying:int, due:float, pwyw:bool, refusal:?array{code:string,message:string}}
	 */
	public static function quote( array $elig, array $seats, int $payer, ?float $chosen = null ): array {
		$class_id = (int) $elig['class_id'];
		$base     = round( (float) $elig['unit_price'], 2 );
		$is_demo  = null !== ( $elig['session'] ?? null ) && DemoMode::should_stamp_demo( (int) $elig['session']->id );
		$covered  = $is_demo ? [] : self::membership_covered( $seats, $class_id );
		$pwyw     = ClassPrice::is_pwyw( $class_id );
		$out      = [ 'prices' => [], 'covered' => $covered, 'paying' => 0, 'due' => 0.0, 'pwyw' => $pwyw, 'refusal' => null ];

		$unit = $base;
		if ( $pwyw && null !== $chosen ) {
			$out['refusal'] = ClassPrice::pwyw_refusal( $class_id, $chosen );
			$unit           = max( 0.0, round( $chosen, 2 ) );
		} elseif ( $pwyw ) {
			// No amount named: the class's suggested amount (1.259.0), the
			// same one the booking form pre-fills and a blank booking charges.
			$unit = ClassPrice::suggested( $class_id, $base );
		}

		$payer_price = $unit;
		

		$cents = 0;
		foreach ( $seats as $i => $seat ) {
			if ( isset( $covered[ $i ] ) ) {
				$out['prices'][ $i ] = 0.0;
				continue;
			}
			$price = $payer_price;
			
			$price               = round( max( 0.0, $price ), 2 );
			$out['prices'][ $i ] = $price;
			$cents              += (int) round( $price * 100 );
			++$out['paying'];
		}
		$out['due'] = round( $cents / 100, 2 );

		return $out;
	}

	/**
	 * Checks the chosen way to pay for `$paid_seats` seats. Read-only.
	 *
	 *   - package: one of the actor's (or the booking holder's) CLASS PACKS
	 *     that covers this class, with enough sessions across every pack of
	 *     that package (FIFO, rule 168 — PackageService::resolve_booking_pack()).
	 *     A membership is refused: it is non-transferable (rule 41).
	 *   - balance: the actor's studio credit covers the total (or the class
	 *     allows "book now, pay later" overdraft).
	 *   - stripe: validated by the controller that charges the card.
	 *   - session_credit: the payer holds a session credit for this class's
	 *     type for every seat (SessionCreditService — the same lots a booking
	 *     draws; a cancel puts each seat's credit back).
	 *   - free: only when the class price is $0.
	 *   - invoice: something is owed, invoicing is on (Stripe connected —
	 *     AddSeatsInvoice::available()) and the payer has an account to bill.
	 *     The seats are held unpaid until the invoice is paid.
	 *   - comp, cash, check, admin_override: staff only.
	 *
	 * @return array{ok:bool, code:string, message:string, client_package_id:int, package_client_id:int, data:array<string,mixed>}
	 */
	public static function check_payment( string $method, int $client_package_id, int $paid_seats, float $total, array $elig, int $actor_client_id, bool $staff = false ): array {
		$out = [ 'ok' => false, 'code' => '', 'message' => '', 'client_package_id' => 0, 'package_client_id' => 0, 'data' => [] ];

		if ( 0 === $paid_seats ) {
			$out['ok'] = true;
			return $out;
		}
		if ( ! in_array( $method, self::METHODS, true ) ) {
			return self::refuse( $out, 'payment_method_invalid', __( 'Please choose how to pay for the extra seats.', 'gather-grove-booking' ) );
		}

		if ( 'comp' === $method || in_array( $method, self::OFFLINE_METHODS, true ) ) {
			if ( ! $staff ) {
				return self::refuse( $out, 'payment_method_invalid', __( 'Please choose how to pay for the extra seats.', 'gather-grove-booking' ) );
			}
			$out['ok'] = true;
			return $out;
		}

		if ( 'session_credit' === $method ) {
			$type = null !== ( $elig['session'] ?? null ) ? ( new BookingService() )->session_class_type_id( $elig['session'] ) : 0;
			if ( $type <= 0 || SessionCreditService::balance_for( $actor_client_id, $type ) < $paid_seats ) {
				return self::refuse( $out, 'no_session_credits', __( 'You don\'t have enough session credits for these seats. Please choose another way to pay.', 'gather-grove-booking' ) );
			}
			$out['ok'] = true;
			return $out;
		}

		if ( 'free' === $method ) {
			if ( $total > 0 ) {
				return self::refuse( $out, 'payment_required', __( 'Please choose how to pay for the extra seats.', 'gather-grove-booking' ) );
			}
			$out['ok'] = true;
			return $out;
		}

		if ( 'invoice' === $method ) {
			if ( $total < 0.50 ) {
				return self::refuse( $out, 'payment_method_invalid', __( 'There is nothing to invoice for these seats.', 'gather-grove-booking' ) );
			}
			if ( ! AddSeatsInvoice::available( (int) ( $elig['booking']->id ?? 0 ), $staff ) || AddSeatsInvoice::payer_user_id( $actor_client_id ) <= 0 ) {
				return self::refuse( $out, 'invoice_unavailable', __( 'These seats can\'t be invoiced. Please choose another way to pay.', 'gather-grove-booking' ) );
			}
			$out['ok'] = true;
			return $out;
		}

		if ( 'stripe' === $method ) {
			$out['ok'] = $total > 0;
			return $out['ok'] ? $out : self::refuse( $out, 'payment_method_invalid', __( 'Nothing to pay by card.', 'gather-grove-booking' ) );
		}

		if ( 'balance' === $method ) {
			if ( $total <= 0 ) {
				return self::refuse( $out, 'payment_method_invalid', __( 'Nothing to pay with studio credit.', 'gather-grove-booking' ) );
			}
			$overdraft = (bool) get_post_meta( (int) $elig['class_id'], 'gg_class_allow_balance_overdraft', true );
			if ( ! $overdraft && BalanceService::get_balance( $actor_client_id ) + 0.001 < $total ) {
				return self::refuse( $out, 'insufficient_balance', __( 'Your studio credit does not cover these seats. Please choose another way to pay.', 'gather-grove-booking' ) );
			}
			$out['ok'] = true;
			return $out;
		}

		
					return self::refuse( $out, 'payment_method_invalid', __( 'Please choose how to pay for the extra seats.', 'gather-grove-booking' ) );
		
		

		return $out;
	}

	/**
	 * Adds the seats. The authority: re-checks everything under the session
	 * lock, then grows the booking.
	 *
	 * @param array<string, mixed> $args {
	 *   @type int    $booking_id        The booking to add to (parent).
	 *   @type int    $actor_client_id   Who is adding (gg_clients.id) — pays.
	 *   @type array  $seats             Raw seats (see check_seats()).
	 *   @type string $payment_method    One of self::METHODS.
	 *   @type int    $client_package_id For 'package'.
	 *   @type string $transaction_id    For 'stripe': the PaymentIntent id, already captured.
	 *   @type float  $amount_paid       For 'stripe' / 'balance' / offline: the total actually charged (after promo).
	 *   @type float  $chosen_amount     Pay-What-You-Want: the amount per seat (rule 135).
	 *   @type bool   $notify            False = no "seats added" email (default true).
	 *   @type int    $promo_id          Optional; applied after the seats exist.
	 *   @type float  $promo_discount    The discount it gave (for the ledger).
	 *   @type string $buyer_email       For the promo redemption.
	 *   @type bool   $staff             Admin / front desk (see eligibility()).
	 *   @type int    $staff_user_id     WP user id of the staff member, for the audit note.
	 * }
	 *
	 * @return array{status:string, booking_id:int, message:string, error_code:string, data:array<string,mixed>}
	 *         status 'confirmed' (seats added) or 'error' / 'capacity' (refused,
	 *         nothing changed). Same shape as create_booking(), so purchase-and-
	 *         book's refusal handling (package_only) treats it alike.
	 */
	public function add( array $args ): array {
		global $wpdb;

		$booking_id        = absint( $args['booking_id'] ?? 0 );
		$actor_client_id   = absint( $args['actor_client_id'] ?? 0 );
		$staff             = ! empty( $args['staff'] );
		$method            = sanitize_key( (string) ( $args['payment_method'] ?? '' ) );
		$client_package_id = absint( $args['client_package_id'] ?? 0 );
		$transaction_id    = sanitize_text_field( (string) ( $args['transaction_id'] ?? '' ) );
		$promo_id          = absint( $args['promo_id'] ?? 0 );

		$elig = self::eligibility( $booking_id, $actor_client_id, $staff );
		if ( ! $elig['ok'] ) {
			return $this->error( $elig['message'], $elig['code'] );
		}
		$checked = self::check_seats( (array) ( $args['seats'] ?? [] ), $elig, $actor_client_id, $staff );
		if ( ! $checked['ok'] ) {
			return $this->error( $checked['message'], $checked['code'], $checked['data'] );
		}
		$seats    = $checked['seats'];
		$parent   = $elig['booking'];
		$session  = $elig['session'];
		$class_id = (int) $elig['class_id'];
		$added    = count( $seats );

		$is_demo = DemoMode::should_stamp_demo( (int) $session->id );
		$chosen  = isset( $args['chosen_amount'] ) && '' !== (string) $args['chosen_amount'] ? (float) $args['chosen_amount'] : null;
		$quote   = self::quote( $elig, $seats, $actor_client_id, $chosen );
		if ( null !== $quote['refusal'] ) {
			return $this->error( (string) $quote['refusal']['message'], (string) $quote['refusal']['code'] );
		}
		$covered = $quote['covered'];
		$paying  = $quote['paying'];
		$due     = $quote['due'];
		if ( $is_demo ) {
			$method = 'comp';
		} elseif ( 0 === $paying || $due <= 0.0 ) {
			$method = 'free';
		}

		$total = in_array( $method, array_merge( [ 'stripe', 'balance', 'invoice' ], self::OFFLINE_METHODS ), true ) && isset( $args['amount_paid'] )
			? round( (float) $args['amount_paid'], 2 )
			: $due;

		// A demo session's seats are comp (Demo Mode, like create_booking()).
		$pay = self::check_payment( $method, $client_package_id, $paying, $total, $elig, $actor_client_id, $staff || $is_demo );
		if ( ! $pay['ok'] ) {
			return $this->error( $pay['message'], $pay['code'], $pay['data'] );
		}
		if ( 'stripe' === $method && '' === $transaction_id ) {
			return $this->error( __( 'The card payment is missing.', 'gather-grove-booking' ), 'payment_method_invalid' );
		}

		// Each paying seat's share of the total, in proportion to what that
		// seat costs (a member-priced seat pays less) — exact to the cent.
		$weights = [];
		foreach ( $seats as $i => $seat ) {
			if ( ! isset( $covered[ $i ] ) ) {
				$weights[] = (float) ( $quote['prices'][ $i ] ?? 0.0 );
			}
		}
		$shares    = self::allocate( $total, $weights );
		$class_type = 'session_credit' === $method ? ( new BookingService() )->session_class_type_id( $session ) : 0;
		$now       = current_time( 'mysql', true );
		$children  = [];
		$debits    = [];
		$note_base = sprintf(
			/* translators: 1: parent booking ID, 2: UTC date-time */
			__( 'Seat added to booking #%1$d on %2$s UTC.', 'gather-grove-booking' ),
			$booking_id,
			$now
		);
		if ( $staff ) {
			$note_base .= ' ' . sprintf(
				/* translators: %d: WP user ID of the staff member */
				__( 'Added by staff (user #%d).', 'gather-grove-booking' ),
				absint( $args['staff_user_id'] ?? get_current_user_id() )
			);
		}

		try {
			$wpdb->query( 'START TRANSACTION' );

			// Rule 6 — the session row lock every seat change takes.
			$locked = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', DbTables::sessions(), (int) $session->id ) );
			$live   = $wpdb->get_row( $wpdb->prepare( 'SELECT id, status, group_size FROM %i WHERE id = %d FOR UPDATE', DbTables::bookings(), $booking_id ) );
			if ( ! $locked || ! $live || 'confirmed' !== (string) $live->status ) {
				$wpdb->query( 'ROLLBACK' );
				return $this->error( __( 'Seats can only be added to a confirmed booking.', 'gather-grove-booking' ), 'not_confirmed' );
			}

			// The booking may have grown in another tab since eligibility().
			$current  = max( 1, (int) $live->group_size );
			$room     = CapacityService::is_unlimited( (int) $locked->capacity )
				? PHP_INT_MAX
				: max( 0, (int) $locked->capacity - (int) $locked->seats_taken );
			$cap      = $staff ? self::MAX_SEATS : min( self::MAX_SEATS, max( 1, (int) get_post_meta( $class_id, 'gg_class_max_group_size', true ) ) );
			if ( $current + $added > $cap ) {
				$wpdb->query( 'ROLLBACK' );
				return $this->error( sprintf(
					/* translators: %d: the most seats one booking may hold */
					__( 'Your booking already has the most seats this class allows (%d).', 'gather-grove-booking' ),
					$cap
				), 'group_full' );
			}
			if ( $room < $added ) {
				$wpdb->query( 'ROLLBACK' );
				return [
					'status'     => 'capacity',
					'booking_id' => 0,
					'message'    => sprintf(
						/* translators: 1: seats requested 2: seats still open */
						_n( 'You asked for %1$d more seat but only %2$d is left in this class.', 'You asked for %1$d more seats but only %2$d are left in this class.', $added, 'gather-grove-booking' ),
						$added,
						$room
					),
					'error_code' => 'session_full',
					'data'       => [ 'requested' => $added, 'available' => $room ],
				];
			}

			// Household members: the locking duplicate re-check (Step 4c twin).
			foreach ( $seats as $seat ) {
				if ( 'member' !== $seat['kind'] ) {
					continue;
				}
				$dup = (int) $wpdb->get_var( $wpdb->prepare(
					"SELECT id FROM %i WHERE session_id = %d AND client_id = %d AND status IN ( 'confirmed', 'pending_approval' ) LIMIT 1 FOR UPDATE",
					DbTables::bookings(),
					(int) $session->id,
					(int) $seat['client_id']
				) );
				if ( $dup > 0 ) {
					$wpdb->query( 'ROLLBACK' );
					return $this->error( sprintf(
						/* translators: %s: household member's name */
						__( '%s is already booked into this class.', 'gather-grove-booking' ),
						$seat['name']
					), 'already_booked' );
				}
			}

			// A pack-paid booking from before the draw ledger (1.197.0) gets its
			// own draw row now: once its group_size grows, the old fallback
			// ("group_size sessions back to client_package_id") would hand back
			// sessions the added seats never took from that pack.
			

			$share_index = 0;
			foreach ( $seats as $i => $seat ) {
				$person_id = (int) $seat['client_id'];
				if ( 'guest' === $seat['kind'] ) {
					$guest_id = ClientService::create_guest_attendee( (int) $parent->client_id, $seat['name'], $seat['email'] );
					if ( is_wp_error( $guest_id ) ) {
						$wpdb->query( 'ROLLBACK' );
						return $this->error( $guest_id->get_error_message(), 'guest_create_failed' );
					}
					$person_id = (int) $guest_id;
				}

				$notes = [ $note_base ];
				if ( 'guest' === $seat['kind'] ) {
					$unsigned = WaiverService::unsigned_waiver_ids_for( $person_id, $class_id );
					if ( [] !== $unsigned ) {
						$notes[] = sprintf(
							/* translators: %s: comma-separated waiver IDs */
							__( '⚠ Waiver pending (guest seat) — unsigned waiver ID(s): %s', 'gather-grove-booking' ),
							implode( ', ', array_map( 'intval', $unsigned ) )
						);
					}
				} elseif ( '' !== $seat['pending_note'] ) {
					$notes[] = $seat['pending_note'];
				}

				$row = [
					'uuid'              => Uuid::generate(),
					'session_id'        => (int) $session->id,
					'client_id'         => $person_id,
					'parent_booking_id' => $booking_id,
					'booking_type'      => 'dropin',
					'group_size'        => 0, // The seat is counted on the parent.
					'amount_paid'       => '0.00',
					'payment_status'    => 'free',
					'payment_method'    => 'free',
					'status'            => 'confirmed',
					'is_demo'           => $is_demo ? 1 : 0,
					'notes'             => implode( "\n", $notes ),
					'created_at'        => $now,
					'updated_at'        => $now,
				];

				$pack_for_seat  = 0;
				$owner_for_pack = 0;
				if ( isset( $covered[ $i ] ) ) {
					// The member's own membership (rule 41: only its holder).
					$pack_for_seat  = $covered[ $i ];
					$owner_for_pack = $person_id;
				} else {
					$share = $shares[ $share_index ] ?? 0.0;
					++$share_index;
					switch ( $method ) {
						case 'package':
							$pack_for_seat  = (int) $pay['client_package_id'];
							$owner_for_pack = (int) $pay['package_client_id'];
							break;
						case 'stripe':
							$row['payment_method']           = 'stripe';
							$row['payment_status']           = 'completed';
							$row['amount_paid']              = number_format( $share, 2, '.', '' );
							$row['total_amount']             = number_format( $share, 2, '.', '' );
							// transaction_id only — NOT stripe_payment_intent_id:
							// several seats share one charge, and the webhooks
							// look a booking up by that column (charge.refunded
							// would flag the wrong seat refunded when another
							// seat's share is returned). Refunds read the
							// seat's own booking_payment row instead.
							$row['transaction_id']           = $transaction_id;
							break;
						case 'balance':
							$row['payment_method'] = 'balance';
							$row['payment_status'] = 'paid';
							$row['amount_paid']    = number_format( $share, 2, '.', '' );
							$row['total_amount']   = number_format( $share, 2, '.', '' );
							break;
						case 'invoice':
							// Held, unpaid, until the add's ONE invoice is paid
							// (AddSeatsInvoice) — the Book + Send Invoice shape:
							// the roster reads "Unpaid".
							$row['payment_method'] = AddSeatsInvoice::METHOD;
							$row['payment_status'] = 'pending';
							$row['amount_paid']    = '0.00';
							$row['total_amount']   = number_format( $share, 2, '.', '' );
							break;
						case 'comp':
							$row['payment_method'] = 'comp';
							$row['payment_status'] = 'comp';
							$row['transaction_id'] = 'comp';
							break;
						case 'session_credit':
							// One credit per seat from the payer's lots, inside
							// this transaction (spec §5.2) — a cancel returns it
							// through session_credit_id (restore_entitlements()).
							$lot = SessionCreditService::consume_within_tx( $actor_client_id, $class_type );
							if ( null === $lot ) {
								$wpdb->query( 'ROLLBACK' );
								return $this->error( __( 'You don\'t have enough session credits for these seats. Please choose another way to pay.', 'gather-grove-booking' ), 'no_session_credits' );
							}
							$row['payment_method']    = 'session_credit';
							$row['payment_status']    = 'free';
							$row['session_credit_id'] = $lot;
							break;
						case 'cash':
						case 'check':
						case 'admin_override':
							// The front desk took the money (staff only).
							$row['payment_method'] = $method;
							$row['payment_status'] = 'paid';
							$row['amount_paid']    = number_format( $share, 2, '.', '' );
							$row['total_amount']   = number_format( $share, 2, '.', '' );
							$row['transaction_id'] = 'admin_' . $method;
							break;
					}
				}
				if ( $pack_for_seat > 0 ) {
					// Rule 33: a pack-paid row is package/package.
					$row['booking_type']      = 'package';
					$row['payment_method']    = 'package';
					$row['client_package_id'] = $pack_for_seat;
				}

				if ( false === $wpdb->insert( DbTables::bookings(), $row ) ) {
					$wpdb->query( 'ROLLBACK' );
					Logger::error( 'AddSeats: seat INSERT failed', [ 'booking_id' => $booking_id, 'error' => $wpdb->last_error ] );
					return $this->error( __( 'The seats could not be added. Please try again.', 'gather-grove-booking' ), 'insert_failed' );
				}
				$child_id = (int) $wpdb->insert_id;

				if ( 'balance' === $row['payment_method'] ) {
					$debit = BalanceService::debit_within_tx( $actor_client_id, (float) $row['amount_paid'], [
						'booking_id'      => $child_id,
						'allow_overdraft' => (bool) get_post_meta( $class_id, 'gg_class_allow_balance_overdraft', true ),
					] );
					if ( 'ok' !== ( $debit['status'] ?? '' ) ) {
						$wpdb->query( 'ROLLBACK' );
						return $this->error( (string) ( $debit['message'] ?? __( 'Your studio credit does not cover these seats.', 'gather-grove-booking' ) ), 'insufficient_balance' );
					}
					$debits[ $child_id ] = $debit;
				}

				$children[] = [
					'booking_id'     => $child_id,
					'payment_status' => (string) $row['payment_status'],
					'client_id'      => $person_id,
					'kind'           => $seat['kind'],
					'name'           => $seat['name'],
					'email'          => $seat['email'],
					'pack'           => $pack_for_seat,
					'pack_owner'     => $owner_for_pack,
					'payment_method' => (string) $row['payment_method'],
					'amount'         => (float) $row['amount_paid'],
					'owed'           => (float) ( $row['total_amount'] ?? 0 ),
				];
			}

			$grew = $wpdb->query( $wpdb->prepare(
				'UPDATE %i SET group_size = group_size + %d, updated_at = UTC_TIMESTAMP() WHERE id = %d',
				DbTables::bookings(),
				$added,
				$booking_id
			) );
			$took = $wpdb->query( $wpdb->prepare(
				'UPDATE %i SET seats_taken = seats_taken + %d, updated_at = UTC_TIMESTAMP() WHERE id = %d',
				DbTables::sessions(),
				$added,
				(int) $session->id
			) );
			if ( false === $grew || false === $took ) {
				$wpdb->query( 'ROLLBACK' );
				Logger::error( 'AddSeats: seat count UPDATE failed', [ 'booking_id' => $booking_id, 'error' => $wpdb->last_error ] );
				return $this->error( __( 'The seats could not be added. Please try again.', 'gather-grove-booking' ), 'insert_failed' );
			}

			$wpdb->query( 'COMMIT' );
		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );
			Logger::error( 'AddSeats: transaction failed', [ 'booking_id' => $booking_id, 'error' => $e->getMessage() ] );
			return $this->error( __( 'An unexpected error occurred. Please try again.', 'gather-grove-booking' ), 'insert_failed' );
		}

		// ---------------------------------------------------------------
		// Post-commit (rule 7).
		// ---------------------------------------------------------------

		// Pack sessions: one per seat, FIFO across the payer's packs of that
		// package (rule 168), each draw keyed on its seat so a cancel returns
		// it. A refused draw (the pack emptied in a race) undoes the whole add:
		// a seat no pack paid for must not stand.
		

		// Invoice: ONE invoice for every invoiced seat of this add, emailed —
		// the add's one email (rule 157). No invoice means no way to collect,
		// so the seats are undone rather than left held for nothing.
		$invoice  = null;
		$invoiced = array_values( array_filter( $children, static fn( array $c ): bool => AddSeatsInvoice::METHOD === $c['payment_method'] ) );
		if ( [] !== $invoiced ) {
			$invoice_total = 0.0;
			foreach ( $invoiced as $child ) {
				$invoice_total += (float) $child['owed'];
			}
			$invoice = AddSeatsInvoice::issue(
				$booking_id,
				array_column( $invoiced, 'booking_id' ),
				$actor_client_id,
				round( $invoice_total, 2 ),
				! ( array_key_exists( 'notify', $args ) && ! $args['notify'] )
			);
			if ( is_wp_error( $invoice ) ) {
				$this->undo( $children, [] );
				Logger::error( 'AddSeats: invoice could not be created — seats released', [ 'booking_id' => $booking_id, 'error' => $invoice->get_error_message() ] );
				return $this->error(
					__( 'The invoice for these seats could not be created, so they were not added. Please try again or choose another way to pay.', 'gather-grove-booking' ),
					'invoice_failed'
				);
			}
		}

		foreach ( $children as $child ) {
			if ( isset( $debits[ $child['booking_id'] ] ) ) {
				BalanceService::log_balance_transaction( $actor_client_id, $debits[ $child['booking_id'] ], 'debit', sprintf(
					/* translators: 1: seat booking ID, 2: parent booking ID */
					__( 'Added seat #%1$d on booking #%2$d', 'gather-grove-booking' ),
					$child['booking_id'],
					$booking_id
				), [ 'booking_id' => $child['booking_id'], 'parent_booking_id' => $booking_id ] );
			}
			if ( 'stripe' === $child['payment_method'] && $child['amount'] > 0 ) {
				TransactionService::record_booking_payment(
					$child['booking_id'],
					$actor_client_id,
					$child['amount'],
					$transaction_id,
					sprintf(
						/* translators: 1: seat booking ID, 2: parent booking ID */
						__( 'Added seat #%1$d on booking #%2$d', 'gather-grove-booking' ),
						$child['booking_id'],
						$booking_id
					),
					(string) \GatherGrove\Booking\Admin\Settings\SettingsManager::get( 'general.currency', 'USD' )
				);
			}
			if ( in_array( $child['payment_method'], self::OFFLINE_METHODS, true ) ) {
				PayAtDoor::record_desk_payment( $child['booking_id'], $actor_client_id, $child['amount'], $child['payment_method'] );
			}
		}

		if ( $promo_id > 0 && [] !== $children ) {
			// The one promo ledger path every booking rail uses (rule 183):
			// counted now when the seats are paid, HELD when their money is
			// still outstanding ("book now, pay later" credit), redeemed when
			// it is paid and released on cancel. Recorded on the first seat.
			PromoCodeService::record_booking_promo(
				$children[0]['booking_id'],
				$actor_client_id,
				$promo_id,
				round( (float) ( $args['promo_discount'] ?? 0 ), 2 ),
				(string) ( $args['buyer_email'] ?? '' ),
				$actor_client_id
			);
		}

		$child_ids = array_map( static fn( array $c ): int => $c['booking_id'], $children );

		// Every added seat is a seat (rule 182 follow-up): the per-seat events
		// a booked seat fires, so Zoom registration, automations, the
		// Communities lobby roster and instant instructor emails see the
		// person in it. Its own client confirmation is silenced — the adder
		// gets ONE email below (rule 157) and a guest their seat notice.
		//
		// The instructor is told ONCE for the whole add (rule 157 —
		// NotificationService::on_seats_added_instructor(), cadence-aware), so
		// each seat's own instructor email is silenced here. An invoiced seat
		// is held now and settles when its invoice is paid
		// (AddSeatsInvoice::settle()), like a Book + Send Invoice booking.
		foreach ( $children as $child ) {
			SeatEvents::held( $child['booking_id'], (int) $session->id, $child['client_id'] );
			if ( AddSeatsInvoice::METHOD !== $child['payment_method'] ) {
				SeatEvents::settled( $child['booking_id'], (int) $session->id, $child['client_id'], $child['payment_status'], false );
			}
		}

		// Named guests hear about their seat the way an original guest does.
		foreach ( $children as $child ) {
			if ( 'guest' === $child['kind'] ) {
				do_action( 'gather_grove_guest_seat_created', $child['booking_id'], $child['client_id'], $booking_id, (int) $session->id );
			}
		}

		/**
		 * Seats were added to an existing booking (rule 182). One purchase,
		 * one email (rule 157): NotificationService sends the holder ONE
		 * "seats added" confirmation for all of them.
		 *
		 * @param int   $booking_id      The booking that grew (parent).
		 * @param int[] $seat_booking_ids The new seat rows.
		 * @param int   $session_id
		 * @param int   $actor_client_id Who added (and paid).
		 */
		// The invoice email IS the add's one email when the seats were
		// invoiced (rule 157): no "seats added" confirmation on top.
		if ( ( array_key_exists( 'notify', $args ) && ! $args['notify'] ) || null !== $invoice ) {
			set_transient( self::SUPPRESS_EMAIL_PREFIX . $booking_id, 1, 30 );
		}
		do_action( 'gather_grove_booking_seats_added', $booking_id, $child_ids, (int) $session->id, $actor_client_id );
		delete_transient( self::SUPPRESS_EMAIL_PREFIX . $booking_id );

		Logger::info( 'AddSeats: seats added', [
			'booking_id' => $booking_id,
			'added'      => $added,
			'method'     => $method,
			'seat_ids'   => $child_ids,
		] );

		$seats_now = max( 1, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT group_size FROM %i WHERE id = %d', DbTables::bookings(), $booking_id ) ) );

		$invoice_line = '';
		if ( is_array( $invoice ) ) {
			$amount_text  = \GatherGrove\Booking\Utilities\CurrencyHelper::format( $total, (string) \GatherGrove\Booking\Admin\Settings\SettingsManager::get( 'general.currency', 'USD' ) );
			$invoice_line = ' ' . ( ! empty( $invoice['sent'] )
				/* translators: %s: amount invoiced */
				? sprintf( __( 'An invoice for %s has been emailed — the seats are held until it is paid.', 'gather-grove-booking' ), $amount_text )
				/* translators: %s: amount invoiced */
				: sprintf( __( 'An invoice for %s was created but not emailed — send it from the Invoices page. The seats are held until it is paid.', 'gather-grove-booking' ), $amount_text ) );
		}

		return [
			'status'     => 'confirmed',
			'booking_id' => $booking_id,
			'message'    => sprintf(
				/* translators: 1: seats added, 2: seats now on the booking */
				_n( 'Done — %1$d seat added. Your booking now has %2$d seats.', 'Done — %1$d seats added. Your booking now has %2$d seats.', $added, 'gather-grove-booking' ),
				$added,
				$seats_now
			) . $invoice_line,
			'error_code' => '',
			'data'       => [
				'added'            => $added,
				'seats'            => $seats_now,
				'seat_booking_ids' => $child_ids,
				'payment_method'   => $method,
				'amount'           => in_array( $method, array_merge( [ 'stripe', 'balance', 'invoice' ], self::OFFLINE_METHODS ), true ) ? $total : 0.0,
				'covered_by_membership' => count( $covered ),
				'invoice_id'       => is_array( $invoice ) ? (int) $invoice['invoice_id'] : 0,
				'invoice_sent'     => is_array( $invoice ) && ! empty( $invoice['sent'] ),
			],
		];
	}

	/**
	 * Splits a total into `$count` per-seat shares that add up exactly (the
	 * last share takes the rounding remainder).
	 *
	 * @return list<float>
	 */
	public static function split( float $total, int $count ): array {
		if ( $count <= 0 ) {
			return [];
		}
		$cents  = (int) round( $total * 100 );
		$each   = intdiv( $cents, $count );
		$shares = array_fill( 0, $count, $each );
		$shares[ $count - 1 ] += $cents - $each * $count;
		return array_map( static fn( int $c ): float => round( $c / 100, 2 ), $shares );
	}

	/**
	 * Splits a total into shares in proportion to `$weights` (each seat's
	 * price), exact to the cent: every share is floored, then the leftover
	 * cents go one at a time to the largest remainders. All-zero weights
	 * split evenly (split()).
	 *
	 * @param list<float> $weights
	 *
	 * @return list<float>
	 */
	public static function allocate( float $total, array $weights ): array {
		$count = count( $weights );
		if ( $count <= 0 ) {
			return [];
		}
		$cents  = (int) round( $total * 100 );
		$wcents = array_map( static fn( $w ): int => max( 0, (int) round( (float) $w * 100 ) ), array_values( $weights ) );
		$sum    = array_sum( $wcents );
		if ( $sum <= 0 ) {
			return self::split( $total, $count );
		}

		$shares = [];
		$rems   = [];
		foreach ( $wcents as $i => $w ) {
			$exact      = $cents * $w / $sum;
			$shares[ $i ] = (int) floor( $exact );
			$rems[ $i ]   = $exact - $shares[ $i ];
		}
		$left = $cents - array_sum( $shares );
		arsort( $rems );
		foreach ( array_keys( $rems ) as $i ) {
			if ( $left <= 0 ) {
				break;
			}
			++$shares[ $i ];
			--$left;
		}
		ksort( $shares );

		return array_map( static fn( int $c ): float => round( $c / 100, 2 ), array_values( $shares ) );
	}

	/** The WP user behind a gg_clients row (0 for a login-less one). */
	private static function user_of( int $client_id ): int {
		global $wpdb;
		return $client_id > 0
			? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT user_id FROM %i WHERE id = %d', DbTables::clients(), $client_id ) )
			: 0;
	}

	/**
	 * Undoes an add whose pack draw was refused after commit: every new seat
	 * is released (cancelled, never deleted — rule 11), silently. Seats whose
	 * draw went through get it back through the normal restore; seats whose
	 * draw was refused took nothing, so their restore is suppressed.
	 *
	 * @param list<array<string, mixed>> $children
	 * @param int[]                      $undrawn  Seat ids whose draw was refused.
	 */
	private function undo( array $children, array $undrawn ): void {
		$service = new BookingService();
		foreach ( $children as $child ) {
			$id = (int) $child['booking_id'];
			set_transient( 'gather_grove_suppress_cancel_' . $id, 1, 30 );
			if ( in_array( $id, $undrawn, true ) ) {
				set_transient( 'gather_grove_keep_pack_debit_' . $id, 1, 30 );
			}
			$service->cancel_booking( $id, __( 'Package could not be debited for this seat.', 'gather-grove-booking' ), 0, true );
			delete_transient( 'gather_grove_keep_pack_debit_' . $id );
		}
		Logger::error( 'AddSeats: pack draw refused after commit — seats released', [ 'seat_ids' => array_column( $children, 'booking_id' ) ] );
	}

	/**
	 * @param array<string, mixed> $out
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	private static function refuse( array $out, string $code, string $message, array $data = [] ): array {
		$out['ok']      = false;
		$out['code']    = $code;
		$out['message'] = $message;
		if ( array_key_exists( 'data', $out ) ) {
			$out['data'] = $data;
		}
		return $out;
	}

	/** @return array{status:string, booking_id:int, message:string, error_code:string, data:array<string,mixed>} */
	private function error( string $message, string $code, array $data = [] ): array {
		return [
			'status'     => 'error',
			'booking_id' => 0,
			'message'    => $message,
			'error_code' => $code,
			'data'       => $data,
		];
	}
}
