<?php
/**
 * Seats added to a booking and paid by invoice (rule 182).
 *
 * The contract lives on the class docblock below — kept there so the ABSPATH
 * guard sits inside the first 50 lines (Plugin Check's direct-file-access
 * scan, wp.org Round 8).
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\Booking;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Models\Invoice;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\Logger;

/**
 * Seats added to a booking and paid by invoice (rule 182).
 *
 * The seats are held at once — real child rows on the roster, counted in
 * `seats_taken` — at `payment_method = 'invoice'`, `payment_status =
 * 'pending'`, `total_amount` = the seat's share, `amount_paid = 0`: the same
 * shape the admin "Book + Send Invoice" booking has, so the roster chip reads
 * "Unpaid", the Bookings list "$X due (invoiced)", and the stale-pending
 * sweeps (BookingCleanupJob, StalePendingReleaser) leave them alone. ONE
 * invoice covers every seat of the add (`gg_invoice_linked_type = 'seats'`,
 * linked to the PARENT booking, seat ids in `gg_invoice_seat_ids`; each seat's
 * `transaction_id` is `invoice_{id}`), and the invoice email is the add's one
 * email (rule 157 — the "seats added" email is not sent as well).
 *
 * What happens next:
 *
 *   - **Paid** (Stripe Payment Link → InvoiceService::process_payment_completion
 *     → maybe_fulfill → settle()): each still-pending seat becomes `paid` with
 *     its share; a promo held on the add (rule 183, HOLD_INVOICE) is
 *     redeemed; each live seat fires its settle events (Zoom, automations).
 *     The money is the invoice's one `invoice_payment` ledger row. The payer
 *     gets the invoice receipt — still one email. The paid link is
 *     deactivated by InvoiceService (rule 156), so it cannot be paid twice.
 *   - **Voided or expired before the class starts** (on_closed()): every seat
 *     still unpaid on it is cancelled and its place released (no per-seat
 *     cancellation emails; staff see a note on the booking), its promo hold
 *     released, and the payer gets ONE `SeatsReleasedEmail`
 *     (`seats_released`, rule 184 C) naming the seats, the invoice and why.
 *   - **Voided or expired after the class started**, or **still unpaid at the
 *     start**: the seats stay. They are history now (attendance may be
 *     marked); the roster shows them Unpaid and staff decide — Mark paid,
 *     comp, or cancel. A note on the booking says the invoice closed unpaid.
 *   - **A seat on it is cancelled in time** (seat_released(), from
 *     BookingService::restore_entitlements()): the invoice is voided; when
 *     other seats on it are still held, a new invoice for just those is
 *     issued and sent (its own email — the bill changed). A late cancel keeps
 *     the invoice (rule 156: the money is still owed).
 *   - **A PAID seat is cancelled** (rule 184): its share of the invoice comes
 *     back exactly like a card seat's — CancellationRefund::refund() via
 *     invoice_payment(): the refund terms' destination (credit by default, or
 *     the card that paid the invoice), nothing on a late cancel unless the
 *     terms keep only a fee.
 */
final class AddSeatsInvoice {

	/** `gg_invoice_linked_type` of an added-seats invoice (linked_id = the parent booking). */
	public const LINKED_TYPE = 'seats';

	/** Invoice meta: JSON list of the seat booking ids it bills. */
	public const META_SEATS = 'gg_invoice_seat_ids';

	/** `payment_method` of an invoiced seat. */
	public const METHOD = 'invoice';

	/** @var array<int, true> Invoices this class is voiding itself (no seat release). */
	private static array $quiet = array();

	public static function register_hooks(): void {
		add_action( 'gather_grove_invoice_voided', array( self::class, 'on_closed' ), 10, 1 );
		add_action( 'gather_grove_invoice_expired', array( self::class, 'on_closed' ), 10, 1 );
	}

	/**
	 * Can added seats be invoiced on this site? An invoice is paid through a
	 * Stripe Payment Link, so Stripe must be connected. Filterable per
	 * booking (`gather_grove_add_seats_invoice_offered`) so a studio can keep
	 * the option staff-only.
	 */
	public static function available( int $booking_id = 0, bool $staff = false ): bool {
		$on = '' !== (string) SettingsManager::get( 'payments.stripe_secret_key', '' );
		/**
		 * Whether added seats may be paid by invoice.
		 *
		 * @param bool $on         Default: Stripe is connected.
		 * @param int  $booking_id The booking seats are added to (0 = unknown).
		 * @param bool $staff      True for the admin Add seats card.
		 */
		return (bool) apply_filters( 'gather_grove_add_seats_invoice_offered', $on, $booking_id, $staff );
	}

	/** The WP user an invoice for this payer is addressed to (a dependent's parent). 0 when none. */
	public static function payer_user_id( int $payer_client_id ): int {
		return $payer_client_id > 0 ? ClientService::billing_user_id( $payer_client_id ) : 0;
	}

	/**
	 * Creates the one invoice for a set of invoiced seats and (unless `$send`
	 * is false) emails it. The seats must already exist (pending / invoice).
	 *
	 * @param int[] $seat_ids
	 *
	 * @return array{invoice_id:int, sent:bool}|\WP_Error
	 */
	public static function issue( int $parent_booking_id, array $seat_ids, int $payer_client_id, float $total, bool $send = true ) {
		global $wpdb;

		$seat_ids = array_values( array_filter( array_map( 'intval', $seat_ids ) ) );
		$user_id  = self::payer_user_id( $payer_client_id );
		if ( array() === $seat_ids || $user_id <= 0 ) {
			return new \WP_Error( 'gg_invoice_no_payer', __( 'There is no account to send the invoice to.', 'gather-grove-booking' ) );
		}

		$invoice_id = InvoiceService::create_invoice(
			$user_id,
			round( $total, 2 ),
			self::description( $parent_booking_id, $seat_ids ),
			self::LINKED_TYPE,
			$parent_booking_id
		);
		if ( is_wp_error( $invoice_id ) ) {
			return $invoice_id;
		}
		$invoice_id = (int) $invoice_id;
		update_post_meta( $invoice_id, self::META_SEATS, wp_json_encode( $seat_ids, JSON_UNESCAPED_UNICODE ) );

		foreach ( $seat_ids as $seat_id ) {
			$wpdb->update(
				DbTables::bookings(),
				array(
					'transaction_id' => 'invoice_' . $invoice_id,
					'updated_at'     => current_time( 'mysql', true ),
				),
				array( 'id' => $seat_id ),
				array( '%s', '%s' ),
				array( '%d' )
			);
		}

		$sent = false;
		if ( $send ) {
			$result = InvoiceService::send_invoice_email( $invoice_id );
			$sent   = ! is_wp_error( $result );
			if ( ! $sent ) {
				// The seats and the invoice stand; staff can send it from the
				// Invoices page (its status is Send Failed).
				Logger::error(
					'Add seats: invoice created but its email failed.',
					array(
						'invoice_id' => $invoice_id,
						'booking_id' => $parent_booking_id,
						'error'      => $result->get_error_message(),
					)
				);
			}
		}

		return array(
			'invoice_id' => $invoice_id,
			'sent'       => $sent,
		);
	}

	/**
	 * The invoice line: "Added seats (Sam, Pat): Sunday Clay — Oct 8, 2026".
	 *
	 * @param int[] $seat_ids
	 */
	public static function description( int $parent_booking_id, array $seat_ids ): string {
		global $wpdb;

		$names = array();
		foreach ( $seat_ids as $seat_id ) {
			$seat = Booking::find( (int) $seat_id );
			if ( null !== $seat ) {
				$names[] = ClientService::display_name( (int) $seat->client_id );
			}
		}

		$parent  = Booking::find( $parent_booking_id );
		$session = null !== $parent
			? $wpdb->get_row( $wpdb->prepare( 'SELECT class_id, start_datetime FROM %i WHERE id = %d', DbTables::sessions(), (int) $parent->session_id ) )
			: null;
		$class   = $session ? html_entity_decode( (string) get_the_title( (int) $session->class_id ), ENT_QUOTES ) : '';
		$when    = '';
		if ( $session ) {
			try {
				$when = DateTimeHelper::to_local( DateTimeHelper::from_db( (string) $session->start_datetime ), DateTimeHelper::get_site_timezone() )
					->format( (string) get_option( 'date_format', 'M j, Y' ) );
			} catch ( \Throwable ) {
				$when = '';
			}
		}

		return sprintf(
			/* translators: 1: comma-separated names in the new seats, 2: class name, 3: session date */
			_n( 'Added seat (%1$s): %2$s — %3$s', 'Added seats (%1$s): %2$s — %3$s', count( $names ), 'gather-grove-booking' ),
			implode( ', ', $names ),
			$class,
			$when
		);
	}

	/**
	 * The seat ids an invoice bills.
	 *
	 * @return int[]
	 */
	public static function seat_ids( int $invoice_id ): array {
		$raw = json_decode( (string) get_post_meta( $invoice_id, self::META_SEATS, true ), true );
		return is_array( $raw ) ? array_values( array_filter( array_map( 'intval', $raw ) ) ) : array();
	}

	/** The invoice an invoiced seat is on (0 when none). */
	public static function invoice_for_seat( object $seat ): int {
		$ref = (string) ( $seat->transaction_id ?? '' );
		return self::METHOD === (string) ( $seat->payment_method ?? '' ) && str_starts_with( $ref, 'invoice_' )
			? absint( substr( $ref, 8 ) )
			: 0;
	}

	/**
	 * An added-seats invoice was paid: its seats are paid (InvoiceService::
	 * maybe_fulfill). Idempotent — a seat no longer pending is left alone.
	 */
	public static function settle( object $invoice, int $parent_booking_id ): void {
		global $wpdb;

		$invoice_id = (int) $invoice->id;
		$settled    = array();
		foreach ( self::seat_ids( $invoice_id ) as $seat_id ) {
			$seat = Booking::find( $seat_id );
			if ( null === $seat || (int) ( $seat->parent_booking_id ?? 0 ) !== $parent_booking_id ) {
				continue;
			}
			if ( self::METHOD !== (string) $seat->payment_method || 'pending' !== (string) $seat->payment_status ) {
				continue;
			}
			$flipped = $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET payment_status = 'paid', amount_paid = COALESCE( total_amount, 0 ), transaction_id = %s, updated_at = UTC_TIMESTAMP()
					 WHERE id = %d AND payment_status = 'pending'",
					DbTables::bookings(),
					'invoice_' . $invoice_id,
					$seat_id
				)
			);
			if ( 1 !== (int) $flipped ) {
				continue; // Another request settled it first.
			}
			// The code held on the add (rule 183) is a real use now.
			PromoCodeService::redeem_held_for_booking( $seat_id );
			if ( 'confirmed' === (string) $seat->status ) {
				$settled[] = $seat;
			}
		}

		// A seat that settles fires the same events every seat does — once,
		// its own client and instructor mail silenced (the payer gets the
		// invoice receipt; the instructor heard when the seats were added).
		foreach ( $settled as $seat ) {
			SeatEvents::settled( (int) $seat->id, (int) $seat->session_id, (int) $seat->client_id, 'paid', false );
		}

		Logger::info(
			'Add seats: invoice paid — seats settled.',
			array(
				'invoice_id' => $invoice_id,
				'booking_id' => $parent_booking_id,
				'seat_ids'   => array_map( static fn( object $s ): int => (int) $s->id, $settled ),
			)
		);
	}

	/**
	 * An invoiced seat was cancelled in time (BookingService::
	 * restore_entitlements()). The money on its invoice is no longer all
	 * owed: void it, and bill the seats still held on a new one.
	 */
	public static function seat_released( object $seat ): void {
		global $wpdb;

		if ( 'pending' !== (string) ( $seat->payment_status ?? '' ) ) {
			return;
		}
		$invoice_id = self::invoice_for_seat( $seat );
		if ( $invoice_id <= 0 ) {
			return;
		}
		$invoice = Invoice::find( $invoice_id );
		if ( null === $invoice || Invoice::is_terminal( (string) $invoice->post_status ) ) {
			return;
		}

		$remaining = array();
		$total     = 0;
		foreach ( self::seat_ids( $invoice_id ) as $other_id ) {
			if ( $other_id === (int) $seat->id ) {
				continue;
			}
			$other = $wpdb->get_row( $wpdb->prepare( 'SELECT id, status, payment_method, payment_status, total_amount FROM %i WHERE id = %d', DbTables::bookings(), $other_id ) );
			if ( $other && 'confirmed' === (string) $other->status && self::METHOD === (string) $other->payment_method && 'pending' === (string) $other->payment_status ) {
				$remaining[] = (int) $other->id;
				$total      += (int) round( (float) $other->total_amount * 100 );
			}
		}

		self::$quiet[ $invoice_id ] = true;
		$voided                     = InvoiceService::mark_void( $invoice_id );
		unset( self::$quiet[ $invoice_id ] );
		if ( is_wp_error( $voided ) ) {
			Logger::error(
				'Add seats: invoice NOT voided after an invoiced seat was cancelled.',
				array(
					'invoice_id' => $invoice_id,
					'seat_id'    => (int) $seat->id,
					'error'      => $voided->get_error_message(),
				)
			);
			return;
		}

		$parent_id = (int) ( $seat->parent_booking_id ?? 0 );
		if ( array() === $remaining ) {
			self::note(
				$parent_id,
				sprintf(
				/* translators: %s: invoice number */
					__( 'Invoice %s voided — the seats it billed for were cancelled.', 'gather-grove-booking' ),
					(string) $invoice->gg_invoice_number
				)
			);
			return;
		}

		$payer   = ClientService::get_or_create( (int) $invoice->gg_invoice_client_id );
		$reissue = $total >= 50 ? self::issue( $parent_id, $remaining, $payer, $total / 100 ) : new \WP_Error( 'gg_invalid_amount', 'below minimum' );
		if ( is_wp_error( $reissue ) ) {
			self::note(
				$parent_id,
				sprintf(
				/* translators: %s: invoice number */
					__( 'Invoice %s voided after a seat was cancelled; a new invoice for the seats still held could not be created — raise one from the Invoices page.', 'gather-grove-booking' ),
					(string) $invoice->gg_invoice_number
				)
			);
			Logger::error(
				'Add seats: replacement invoice could not be created.',
				array(
					'invoice_id' => $invoice_id,
					'seats'      => $remaining,
					'error'      => $reissue->get_error_message(),
				)
			);
			return;
		}
		$new = Invoice::find( (int) $reissue['invoice_id'] );
		self::note(
			$parent_id,
			sprintf(
			/* translators: 1: old invoice number, 2: new invoice number */
				__( 'A seat on invoice %1$s was cancelled — it was voided and %2$s sent for the seats still held.', 'gather-grove-booking' ),
				(string) $invoice->gg_invoice_number,
				null !== $new ? (string) $new->gg_invoice_number : '#' . (int) $reissue['invoice_id']
			)
		);
	}

	/**
	 * An added-seats invoice was voided or expired. Before the class starts
	 * its unpaid seats are cancelled and released; after, they stay for
	 * staff to settle (see the class doc).
	 *
	 * @param int $invoice_id
	 */
	public static function on_closed( $invoice_id ): void {
		global $wpdb;

		$invoice_id = (int) $invoice_id;
		if ( $invoice_id <= 0 || isset( self::$quiet[ $invoice_id ] ) ) {
			return;
		}
		if ( self::LINKED_TYPE !== (string) get_post_meta( $invoice_id, 'gg_invoice_linked_type', true ) ) {
			return;
		}
		$parent_id = (int) get_post_meta( $invoice_id, 'gg_invoice_linked_id', true );
		$number    = (string) get_post_meta( $invoice_id, 'gg_invoice_number', true );
		$expired   = 'gather_grove_invoice_expired' === current_action();

		$service      = new BookingService();
		$released     = 0;
		$released_ids = array();
		$kept         = 0;
		foreach ( self::seat_ids( $invoice_id ) as $seat_id ) {
			$seat = Booking::find( $seat_id );
			if ( null === $seat || 'confirmed' !== (string) $seat->status || self::METHOD !== (string) $seat->payment_method || 'pending' !== (string) $seat->payment_status ) {
				continue;
			}
			$start = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT start_datetime FROM %i WHERE id = %d', DbTables::sessions(), (int) $seat->session_id ) );
			if ( '' !== $start && strtotime( $start . ' UTC' ) <= time() ) {
				++$kept;
				continue;
			}
			// The invoice was the client's notice; the release is noted for
			// staff below instead of a per-seat cancellation email.
			set_transient( 'gather_grove_suppress_cancel_' . $seat_id, 1, 30 );
			$service->cancel_booking(
				$seat_id,
				$expired
					? __( 'Invoice for this added seat expired unpaid.', 'gather-grove-booking' )
					: __( 'Invoice for this added seat was voided.', 'gather-grove-booking' ),
				0,
				true
			);
			delete_transient( 'gather_grove_suppress_cancel_' . $seat_id );
			++$released;
			$released_ids[] = $seat_id;
		}

		if ( $released > 0 ) {
			// ONE email to the payer for the whole release (rule 184 C):
			// which seats, which invoice, why. The per-seat cancellation
			// emails stay silenced above.
			( new \GatherGrove\Booking\Notifications\SeatsReleasedEmail(
				$parent_id,
				(int) get_post_meta( $invoice_id, 'gg_invoice_client_id', true ),
				$number,
				$expired ? \GatherGrove\Booking\Notifications\SeatsReleasedEmail::REASON_EXPIRED : \GatherGrove\Booking\Notifications\SeatsReleasedEmail::REASON_VOIDED,
				$released_ids
			) )->send();
			// That email is the void's one email (rule 187): the Invoices
			// screen's "invoice voided" notice stands down for it.
			AccountNotice::mark_covered( 'invoice', $invoice_id );

			self::note(
				$parent_id,
				sprintf(
				/* translators: 1: invoice number, 2: number of seats released */
					_n( 'Invoice %1$s closed unpaid — %2$d added seat was cancelled and released.', 'Invoice %1$s closed unpaid — %2$d added seats were cancelled and released.', $released, 'gather-grove-booking' ),
					$number,
					$released
				)
			);
		}
		if ( $kept > 0 ) {
			self::note(
				$parent_id,
				sprintf(
				/* translators: 1: invoice number, 2: number of seats kept */
					_n( 'Invoice %1$s closed unpaid after the class started — %2$d added seat was kept and is still unpaid. Mark it paid, comp it or cancel it.', 'Invoice %1$s closed unpaid after the class started — %2$d added seats were kept and are still unpaid. Mark them paid, comp them or cancel them.', $kept, 'gather-grove-booking' ),
					$number,
					$kept
				)
			);
		}
	}

	/** Appends a staff-visible line to a booking's notes. */
	private static function note( int $booking_id, string $line ): void {
		global $wpdb;
		if ( $booking_id <= 0 ) {
			return;
		}
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET notes = TRIM( CONCAT( COALESCE( notes, '' ), '\n', %s ) ), updated_at = UTC_TIMESTAMP() WHERE id = %d",
				DbTables::bookings(),
				sanitize_text_field( $line ),
				$booking_id
			)
		);
	}
}
