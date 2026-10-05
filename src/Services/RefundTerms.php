<?php
/**
 * The studio's refund terms — the ONE resolver every refund rail reads.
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
use GatherGrove\Booking\Models\DbTables;

/**
 * Refund terms (rule 184).
 *
 * Three questions decide what a cancelled booking gets back, and before this
 * class each rail asked them its own way:
 *
 *   1. **How close to the start is "late"?** — `window_hours`. Cancelling at
 *      least this many hours before the start is on time; later is a LATE
 *      cancel (rule 156). 0 = never late.
 *   2. **Where does money come back on an on-time cancel?** — `refund_to`:
 *      `credit` (studio credit, the default since 1.184.0), `card` (the
 *      original payment — card or the card that paid an invoice), or
 *      `choice` (the client picks when they cancel; no pick = credit).
 *   3. **Does a late cancel get anything?** — `late_fee_percent`. 0 (the
 *      default) keeps today's rule: a late cancel gets nothing back. 1–99
 *      means "late cancels are refunded minus a fee": the studio keeps that
 *      percentage and the rest comes back the same way an on-time cancel's
 *      money does. 100 is the same as 0 (nothing back). The fee applies to
 *      MONEY only — a card payment, a paid invoice, studio credit. A
 *      class-pack session or a session credit cannot be split, so a late
 *      cancel still uses it. An UNPAID invoice stays fully collectable on a
 *      late cancel (rule 156) — the fee is taken from money already paid.
 *      Only a client's own late cancel (My Account, the manage link) returns
 *      the rest; staff marking "Late Cancel" on the roster is attendance and
 *      never moves money (rule 156 a).
 *
 * Studio terms live in Booking settings → Refund terms
 * (`booking.cancellation_window_hours`, `booking.cancel_refund_to`,
 * `booking.late_cancel_fee_percent` — the first two are the 1.184.0 keys, so
 * an existing site keeps exactly the behaviour it had). A class can carry its
 * own terms (class meta box → "Refund terms": `gg_class_refund_terms_override`
 * = '1' + the three metas); each blank class field falls back to the studio's.
 *
 * Studio-cancelled classes are not governed by these terms: the client did
 * nothing, so the money always goes back (to the card, or credit when a
 * closure says so — rule 162 / 173).
 *
 * Courses (enrollment mode) keep their own whole-course rule
 * (`gg_class_cancellation_refund_policy`: full / prorated / none) —
 * describe_course() says it in the same plain words.
 */
final class RefundTerms {

	public const TO_CREDIT = 'credit';
	public const TO_CARD   = 'card';
	public const CHOICE    = 'choice';

	/** Class meta: '1' = this class has its own refund terms. */
	public const META_OVERRIDE = 'gg_class_refund_terms_override';

	/** Class meta: cancellation window in hours ('' = studio's). */
	public const META_WINDOW = 'gg_class_refund_window_hours';

	/** Class meta: credit | card | choice ('' = studio's). */
	public const META_REFUND_TO = 'gg_class_refund_to';

	/** Class meta: late-cancel fee percent 0–100 ('' = studio's). */
	public const META_LATE_FEE = 'gg_class_late_cancel_fee_percent';

	/**
	 * Kept for callers that change terms mid-request. Nothing is memoized
	 * here (post meta and settings are cached by WordPress / SettingsManager),
	 * so a changed term is always read fresh.
	 */
	public static function flush(): void {
	}

	/**
	 * The studio-wide terms.
	 *
	 * @return array{window_hours:int, refund_to:string, late_fee_percent:int, source:string, class_id:int}
	 */
	public static function studio(): array {
		return array(
			'window_hours'     => absint( SettingsManager::get( 'booking.cancellation_window_hours', 24 ) ),
			'refund_to'        => self::normalize_refund_to( (string) SettingsManager::get( 'booking.cancel_refund_to', self::TO_CREDIT ) ),
			'late_fee_percent' => self::normalize_fee( SettingsManager::get( 'booking.late_cancel_fee_percent', 0 ) ),
			'source'           => 'studio',
			'class_id'         => 0,
		);
	}

	/**
	 * The terms that apply to a class: its own when it has them, each blank
	 * field falling back to the studio's. 0 / unknown class = the studio's.
	 *
	 * @return array{window_hours:int, refund_to:string, late_fee_percent:int, source:string, class_id:int}
	 */
	public static function for_class( int $class_id ): array {
		if ( $class_id <= 0 ) {
			return self::studio();
		}
		$terms             = self::studio();
		$terms['class_id'] = $class_id;
		if ( '1' === (string) get_post_meta( $class_id, self::META_OVERRIDE, true ) ) {
			$terms['source'] = 'class';

			$window = trim( (string) get_post_meta( $class_id, self::META_WINDOW, true ) );
			if ( '' !== $window && is_numeric( $window ) ) {
				$terms['window_hours'] = absint( $window );
			}
			$to = (string) get_post_meta( $class_id, self::META_REFUND_TO, true );
			if ( in_array( $to, array( self::TO_CREDIT, self::TO_CARD, self::CHOICE ), true ) ) {
				$terms['refund_to'] = $to;
			}
			$fee = trim( (string) get_post_meta( $class_id, self::META_LATE_FEE, true ) );
			if ( '' !== $fee && is_numeric( $fee ) ) {
				$terms['late_fee_percent'] = self::normalize_fee( $fee );
			}
		}

		/**
		 * The refund terms that apply to a class.
		 *
		 * @param array<string, mixed> $terms    window_hours, refund_to, late_fee_percent, source, class_id.
		 * @param int                  $class_id ggrove_class post id.
		 */
		$filtered = apply_filters( 'gather_grove_refund_terms', $terms, $class_id );
		if ( is_array( $filtered ) ) {
			$terms = array(
				'window_hours'     => absint( $filtered['window_hours'] ?? $terms['window_hours'] ),
				'refund_to'        => self::normalize_refund_to( (string) ( $filtered['refund_to'] ?? $terms['refund_to'] ) ),
				'late_fee_percent' => self::normalize_fee( $filtered['late_fee_percent'] ?? $terms['late_fee_percent'] ),
				'source'           => (string) ( $filtered['source'] ?? $terms['source'] ),
				'class_id'         => $class_id,
			);
		}

		return $terms;
	}

	/** The class a session belongs to (0 when none — an appointment slot, a missing row). */
	public static function class_for_session( int $session_id ): int {
		global $wpdb;
		if ( $session_id <= 0 ) {
			return 0;
		}
		return (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT class_id FROM %i WHERE id = %d', DbTables::sessions(), $session_id )
		);
	}

	/**
	 * The terms for a booking row (its session's class; an appointment —
	 * no class — has the studio's).
	 *
	 * @return array{window_hours:int, refund_to:string, late_fee_percent:int, source:string, class_id:int}
	 */
	public static function for_booking( object $booking ): array {
		$class_id = (int) ( $booking->class_id ?? 0 );
		if ( $class_id <= 0 ) {
			$class_id = self::class_for_session( (int) ( $booking->session_id ?? 0 ) );
		}
		return self::for_class( $class_id );
	}

	/**
	 * Is cancelling now a LATE cancel? The session starts within the window.
	 * A window of 0 never makes one late; the window's edge is on time.
	 *
	 * @param array<string, mixed> $terms              From for_class() / for_booking().
	 * @param string               $start_datetime_utc Session start, 'Y-m-d H:i:s' UTC.
	 */
	public static function is_late( array $terms, string $start_datetime_utc, ?int $now = null ): bool {
		$hours = absint( $terms['window_hours'] ?? 0 );
		if ( $hours <= 0 || '' === $start_datetime_utc ) {
			return false;
		}
		$start = strtotime( $start_datetime_utc . ' UTC' );
		if ( false === $start ) {
			return false;
		}
		return ( $start - ( $now ?? time() ) ) < $hours * HOUR_IN_SECONDS;
	}

	/**
	 * Where a client's cancel sends the money: credit or card. Under `choice`
	 * the client's pick wins; no (or an unknown) pick is studio credit.
	 *
	 * @param array<string, mixed> $terms
	 * @param string|null          $client_choice 'credit' | 'card' | null.
	 */
	public static function destination( array $terms, ?string $client_choice = null ): string {
		$to = (string) ( $terms['refund_to'] ?? self::TO_CREDIT );
		if ( self::CHOICE === $to ) {
			return self::TO_CARD === $client_choice ? self::TO_CARD : self::TO_CREDIT;
		}
		return self::TO_CARD === $to ? self::TO_CARD : self::TO_CREDIT;
	}

	/** Does a late cancel under these terms get part of its money back? */
	public static function late_refunds( array $terms ): bool {
		$fee = (int) ( $terms['late_fee_percent'] ?? 0 );
		return $fee > 0 && $fee < 100;
	}

	/**
	 * The share of its money a cancel gets back: 1.0 on time; on a late
	 * cancel (100 − fee) / 100 when the terms keep a fee, else 0.
	 */
	public static function fraction( array $terms, bool $is_late ): float {
		if ( ! $is_late ) {
			return 1.0;
		}
		return self::late_refunds( $terms ) ? ( 100 - (int) $terms['late_fee_percent'] ) / 100 : 0.0;
	}

	/**
	 * The terms in plain language, for checkout, invoices and emails. '' when
	 * there is nothing to say (a window of 0: cancel any time, money back).
	 *
	 * @param array<string, mixed> $terms
	 */
	public static function describe( array $terms ): string {
		$hours = absint( $terms['window_hours'] ?? 0 );
		$to    = (string) ( $terms['refund_to'] ?? self::TO_CREDIT );
		$fee   = (int) ( $terms['late_fee_percent'] ?? 0 );

		if ( self::TO_CARD === $to ) {
			$back = __( 'you\'ll be refunded to your card (class-pack sessions and credit come back too)', 'gather-grove-booking' );
		} elseif ( self::CHOICE === $to ) {
			$back = __( 'you can choose a refund to your card or studio credit for your next class (class-pack sessions come back too)', 'gather-grove-booking' );
		} else {
			$back = __( 'your payment comes back as studio credit for your next class (class-pack sessions come back too)', 'gather-grove-booking' );
		}

		if ( $hours <= 0 ) {
			return sprintf(
				/* translators: %s: how the money comes back */
				__( 'You can cancel any time before class and %s.', 'gather-grove-booking' ),
				$back
			);
		}

		$on_time = sprintf(
			/* translators: 1: cancellation window in hours, 2: how the money comes back */
			_n(
				'Cancel at least %1$d hour before class and %2$s.',
				'Cancel at least %1$d hours before class and %2$s.',
				$hours,
				'gather-grove-booking'
			),
			$hours,
			$back
		);

		$late = self::late_refunds( $terms )
			? sprintf(
				/* translators: 1: late-cancel fee percent, 2: percent refunded */
				__( 'Later than that counts as a late cancel: the studio keeps a %1$d%% late-cancel fee and the other %2$d%% of what you paid comes back the same way (a class-pack session is still used).', 'gather-grove-booking' ),
				$fee,
				100 - $fee
			)
			: __( 'Later than that counts as a late cancel and isn\'t refunded.', 'gather-grove-booking' );

		return $on_time . ' ' . $late;
	}

	/**
	 * A course's whole-course rule in plain language
	 * (`gg_class_cancellation_refund_policy`).
	 */
	public static function describe_course( int $class_id ): string {
		$policy = (string) get_post_meta( $class_id, 'gg_class_cancellation_refund_policy', true );
		if ( 'prorated' === $policy ) {
			return __( 'If you withdraw from the course, the sessions that haven\'t happened yet are refunded.', 'gather-grove-booking' );
		}
		if ( 'none' === $policy ) {
			return __( 'Course fees aren\'t refunded automatically if you withdraw — contact the studio.', 'gather-grove-booking' );
		}
		return __( 'If you withdraw from the course, your course fee is refunded in full.', 'gather-grove-booking' );
	}

	/**
	 * Is this class an enrollment-mode course (whole-course rule)?
	 */
	public static function is_course( int $class_id ): bool {
		return $class_id > 0 && 'enrollment' === (string) get_post_meta( $class_id, 'gg_class_mode', true );
	}

	/**
	 * The plain-language terms for a class — the course rule for an
	 * enrollment course, else the booking terms.
	 */
	public static function notice_for_class( int $class_id, bool $course = false ): string {
		return $course ? self::describe_course( $class_id ) : self::describe( self::for_class( $class_id ) );
	}

	/**
	 * The terms an invoice's reader is bound by: a booking's class, the class
	 * of the booking added seats belong to, or a course's rule. '' for
	 * invoices that bill something else (a pack, a membership, a custom bill).
	 */
	public static function notice_for_invoice( object $invoice ): string {
		global $wpdb;

		$type = (string) ( $invoice->gg_invoice_linked_type ?? '' );
		$id   = (int) ( $invoice->gg_invoice_linked_id ?? 0 );
		if ( $id <= 0 ) {
			return '';
		}

		if ( 'booking' === $type || AddSeatsInvoice::LINKED_TYPE === $type ) {
			$session = (int) $wpdb->get_var(
				$wpdb->prepare( 'SELECT session_id FROM %i WHERE id = %d', DbTables::bookings(), $id )
			);
			if ( $session <= 0 ) {
				return '';
			}
			return self::describe( self::for_class( self::class_for_session( $session ) ) );
		}

		if ( 'enrollment' === $type ) {
			$class_id = (int) $wpdb->get_var(
				$wpdb->prepare( 'SELECT class_id FROM %i WHERE id = %d', DbTables::enrollments(), $id )
			);
			return $class_id > 0 ? self::describe_course( $class_id ) : '';
		}

		return '';
	}

	/**
	 * The shared checkout block: "Refund terms — …" in a muted note. Every
	 * checkout surface (booking form, add seats, enrollment panel, the course
	 * review page) prints this, so the words are identical everywhere.
	 *
	 * @param int  $class_id ggrove_class post id (0 = studio terms).
	 * @param bool $course   True for an enrollment-mode course (whole-course rule).
	 */
	public static function render_html( int $class_id, bool $course = false ): string {
		$text = self::notice_for_class( $class_id, $course );
		if ( '' === $text ) {
			return '';
		}
		return '<p class="gg-booking-refund-terms" data-gg-refund-terms>'
			. '<strong class="gg-booking-refund-terms__label">' . esc_html__( 'Refund terms:', 'gather-grove-booking' ) . '</strong> '
			. esc_html( $text )
			. '</p>';
	}

	/** The admin labels for refund_to. */
	public static function refund_to_labels(): array {
		return array(
			self::TO_CREDIT => __( 'Return it as studio credit (no card fees; the client spends it on their next class)', 'gather-grove-booking' ),
			self::TO_CARD   => __( 'Refund it the way they paid (the card, or the card that paid their invoice)', 'gather-grove-booking' ),
			self::CHOICE    => __( 'Let the client choose — studio credit or a refund — when they cancel', 'gather-grove-booking' ),
		);
	}

	public static function normalize_refund_to( string $to ): string {
		return in_array( $to, array( self::TO_CARD, self::CHOICE ), true ) ? $to : self::TO_CREDIT;
	}

	/** 0–100; anything else (blank, junk) is 0 = late cancels get nothing back. */
	public static function normalize_fee( mixed $fee ): int {
		if ( ! is_numeric( $fee ) ) {
			return 0;
		}
		return max( 0, min( 100, (int) round( (float) $fee ) ) );
	}
}
