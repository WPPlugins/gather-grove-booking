<?php
/**
 * Gift card lifecycle service (Gift Cards arc — Phase 0).
 *
 * Single source of truth for issuing, activating, validating, redeeming, and
 * voiding stored-value gift cards (the gg_gift_cards table — see GiftCard +
 * docs/gift-cards-spec.md). Mirrors the shape of PromoCodeService (validate vs
 * apply split) and BalanceService (locked mutation + post-commit audit log).
 *
 * Redemption model = redeem-to-balance (decided 2026-06-22): the holder logs
 * in, enters the code, and the full remaining value is credited to their studio
 * credit balance (rule 126 BalanceService) which they then spend with
 * payment_method='balance'. The code is a BEARER instrument — whoever holds a
 * valid code claims it to THEIR account; the recipient_email captured at
 * purchase is a delivery address, not an ownership lock.
 *
 * REDEEMING stays ungated so a downgraded studio's already-issued cards still
 * work (Own-Your-Data) — which is why this service performs no gate check.
 *
 * Revenue is recognized ONCE, at activate() (the Stripe-settle path), via a
 * `gift_card_purchase` transaction (in TransactionService::REVENUE_TYPES).
 * redeem() writes only a `balance_credit` (excluded from revenue), so a card's
 * value is never double-counted when the resulting balance later funds a
 * booking. See the accounting note in docs/gift-cards-spec.md.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Models\GiftCard;
use GatherGrove\Booking\Utilities\Logger;

final class GiftCardService {

	/**
	 * Unambiguous code alphabet — no 0/O/1/I to avoid mis-reads when a
	 * recipient types a code off a printed card.
	 */
	private const CODE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

	/** Max attempts to find a collision-free code before widening entropy. */
	private const CODE_MAX_TRIES = 12;

	/**
	 * Issues a new gift card row.
	 *
	 * Used by the purchase controller (status='pending' until Stripe settles)
	 * and by admin manual issuance (status='active', transaction_id='comp' — no
	 * charge, no revenue row).
	 *
	 * @param array $args {
	 *   @type float  $initial_value       Required, > 0. The card's face value.
	 *   @type string $status              'pending' (default) or 'active'.
	 *   @type int    $purchaser_client_id gg_clients.id of the buyer (rule 35). Optional.
	 *   @type string $recipient_email     Delivery address. Optional.
	 *   @type string $recipient_name      Optional.
	 *   @type string $gift_message        Optional.
	 *   @type string $transaction_id      Stripe PI id, or 'comp' for manual issuance.
	 *   @type string $expires_at          'Y-m-d H:i:s' UTC, or omitted for no expiry.
	 *   @type bool   $is_demo             Demo-mode flag (purgeable). Optional: when
	 *                                     given it is the answer; when absent,
	 *                                     DemoMode::is_active() decides.
	 *   @type string $code                Keep an existing code instead of
	 *                                     generating one — for cards imported
	 *                                     from a previous system, so the number
	 *                                     printed on the buyer's card works.
	 *                                     4–32 of A–Z, 0–9 and dashes; unique.
	 * }
	 * @return int|\WP_Error New gift card id, or WP_Error on invalid input.
	 */
	public static function issue( array $args ) {
		$value = round( (float) ( $args['initial_value'] ?? 0 ), 2 );
		if ( $value <= 0 ) {
			return new \WP_Error(
				'gg_gift_card_invalid_value',
				__( 'A gift card must have a value greater than zero.', 'gather-grove-booking' ),
				[ 'status' => 400 ]
			);
		}

		$status = (string) ( $args['status'] ?? GiftCard::STATUS_PENDING );
		if ( ! in_array( $status, [ GiftCard::STATUS_PENDING, GiftCard::STATUS_ACTIVE ], true ) ) {
			$status = GiftCard::STATUS_PENDING;
		}

		$code = self::generate_code();
		if ( isset( $args['code'] ) && '' !== trim( (string) $args['code'] ) ) {
			$code = GiftCard::normalize_code( (string) $args['code'] );
			if ( ! preg_match( '/^[A-Z0-9-]{4,32}$/', $code ) ) {
				return new \WP_Error(
					'gg_gift_card_invalid_code',
					__( 'A gift card code must be 4 to 32 letters, numbers or dashes.', 'gather-grove-booking' ),
					[ 'status' => 400 ]
				);
			}
			if ( null !== GiftCard::find_by_code( $code ) ) {
				return new \WP_Error(
					'gg_gift_card_code_taken',
					__( 'A gift card with that code already exists.', 'gather-grove-booking' ),
					[ 'status' => 409 ]
				);
			}
		}

		$data = [
			'code'          => $code,
			'initial_value' => $value,
			'balance'       => $value,
			'currency'      => SettingsManager::get( 'general.currency', 'USD' ),
			'status'        => $status,
			// A caller that knows the context passes is_demo explicitly (the
			// front desk: a real sale on a Demo Mode site is real revenue);
			// otherwise Demo Mode decides, as it always has.
			'is_demo'       => ( array_key_exists( 'is_demo', $args ) ? ! empty( $args['is_demo'] ) : DemoMode::is_active() ) ? 1 : 0,
		];

		foreach ( [ 'purchaser_client_id', 'recipient_email', 'recipient_name', 'gift_message', 'transaction_id', 'expires_at', 'package_id', 'deliver_at' ] as $key ) {
			if ( isset( $args[ $key ] ) && '' !== (string) $args[ $key ] ) {
				$data[ $key ] = $args[ $key ];
			}
		}

		if ( GiftCard::STATUS_ACTIVE === $status ) {
			$data['activated_at'] = current_time( 'mysql', true );
		}

		$id = GiftCard::create( $data );
		if ( $id <= 0 ) {
			return new \WP_Error(
				'gg_gift_card_create_failed',
				__( 'Could not create the gift card. Please try again.', 'gather-grove-booking' ),
				[ 'status' => 500 ]
			);
		}

		return $id;
	}

	/**
	 * Activates a pending gift card once its purchase payment settles.
	 *
	 * Flips status pending → active, stamps activated_at + the Stripe id, logs
	 * the single `gift_card_purchase` revenue transaction, and fires
	 * `gather_grove_gift_card_activated` post-commit (rule 7) so the delivery
	 * email dispatches. Idempotent: a no-op (returns false) if the card is not
	 * pending, so a replayed webhook can't double-log revenue or re-send.
	 *
	 * @param int    $card_id        gg_gift_cards.id.
	 * @param string $transaction_id Stripe PaymentIntent id (stored on the card + txn),
	 *                               or a desk reference for a sale taken offline.
	 * @param string $payment_method How it was paid, for the ledger row: 'stripe'
	 *                               (default), or a desk method — cash, check,
	 *                               card_terminal, bank_transfer (rule 198).
	 * @return bool True when the card was activated by this call.
	 */
	public static function activate( int $card_id, string $transaction_id = '', string $payment_method = 'stripe' ): bool {
		$card = GiftCard::find_by_id( $card_id );
		if ( null === $card || GiftCard::STATUS_PENDING !== $card->status ) {
			return false;
		}

		$update = [
			'status'       => GiftCard::STATUS_ACTIVE,
			'activated_at' => current_time( 'mysql', true ),
		];
		if ( '' !== $transaction_id ) {
			$update['transaction_id'] = $transaction_id;
		}
		GiftCard::update( $card_id, $update );

		// Revenue recognized here, once. Attributed to the purchaser (0 = guest
		// with no resolved client row — still revenue).
		TransactionService::log(
			'gift_card_purchase',
			(int) ( $card->purchaser_client_id ?? 0 ),
			(float) $card->initial_value,
			[
				'currency'       => (string) $card->currency,
				'payment_method' => $payment_method,
				'stripe_id'      => 'stripe' !== $payment_method ? null : ( '' !== $transaction_id ? $transaction_id : ( $card->transaction_id ?? null ) ),
				'is_demo'        => ! empty( $card->is_demo ),
				'description'    => sprintf(
					/* translators: %s: gift card code. */
					__( 'Gift card purchased (%s)', 'gather-grove-booking' ),
					$card->code
				),
				'meta'           => [
					'object_type'  => 'gift_card',
					'gift_card_id' => $card_id,
				],
			]
		);

		do_action(
			'gather_grove_gift_card_activated',
			$card_id,
			(int) ( $card->purchaser_client_id ?? 0 ),
			(string) ( $card->recipient_email ?? '' )
		);

		return true;
	}

	/**
	 * Validates a code without side effects (mirrors PromoCodeService::validate,
	 * rule 68 — idempotent, safe to call repeatedly). Does NOT mutate the row;
	 * expiry is flipped to 'expired' only by the cron sweep, never here.
	 *
	 * @param string $code      The gift card code (any case).
	 * @param int    $client_id Reserved for future per-card holder rules. Unused today.
	 * @return array{status:string,card:object,balance:float}|\WP_Error
	 */
	public static function validate( string $code, int $client_id = 0 ) {
		$card = GiftCard::find_by_code( $code );
		if ( null === $card ) {
			return new \WP_Error(
				'gg_gift_card_not_found',
				__( "We couldn't find a gift card with that code.", 'gather-grove-booking' ),
				[ 'status' => 404 ]
			);
		}

		// A course gift (rule 253) unlocks its course through a promo code; it
		// is never studio credit.
		if ( GiftCard::is_course_gift( $card ) ) {
			return self::course_gift_error( $card );
		}

		switch ( $card->status ) {
			case GiftCard::STATUS_VOID:
				return new \WP_Error( 'gg_gift_card_void', __( 'This gift card is no longer valid.', 'gather-grove-booking' ), [ 'status' => 410 ] );
			case GiftCard::STATUS_PENDING:
				return new \WP_Error( 'gg_gift_card_not_active', __( 'This gift card is not active yet.', 'gather-grove-booking' ), [ 'status' => 409 ] );
			case GiftCard::STATUS_EXPIRED:
				return new \WP_Error( 'gg_gift_card_expired', __( 'This gift card has expired.', 'gather-grove-booking' ), [ 'status' => 410 ] );
			case GiftCard::STATUS_REDEEMED:
				return new \WP_Error( 'gg_gift_card_empty', __( 'This gift card has already been redeemed.', 'gather-grove-booking' ), [ 'status' => 410 ] );
		}

		if ( (float) $card->balance <= 0 ) {
			return new \WP_Error( 'gg_gift_card_empty', __( 'This gift card has no remaining balance.', 'gather-grove-booking' ), [ 'status' => 410 ] );
		}

		if ( ! empty( $card->expires_at ) && $card->expires_at < current_time( 'mysql', true ) ) {
			return new \WP_Error( 'gg_gift_card_expired', __( 'This gift card has expired.', 'gather-grove-booking' ), [ 'status' => 410 ] );
		}

		return [
			'status'  => 'ok',
			'card'    => $card,
			'balance' => (float) $card->balance,
		];
	}

	/**
	 * Redeems a code to the given client's studio credit balance, atomically.
	 *
	 * Locks the card row FOR UPDATE inside a transaction, re-validates under the
	 * lock (so two concurrent redeemers can't both claim it), credits the
	 * balance via BalanceService::credit_within_tx, marks the card redeemed, and
	 * COMMITs — then writes the balance audit row + fires
	 * `gather_grove_gift_card_redeemed` post-commit (rule 7). Mirrors
	 * BookingService's pay-with-balance integrity pattern (rule 126).
	 *
	 * @param string $code      The gift card code.
	 * @param int    $client_id gg_clients.id of the redeemer (required — we need
	 *                          a balance to credit; the redeem UI requires login).
	 * @return array{status:string,amount:float,new_balance:float,card_id:int}|\WP_Error
	 */
	public static function redeem( string $code, int $client_id ) {
		if ( $client_id <= 0 ) {
			return new \WP_Error(
				'gg_gift_card_login_required',
				__( 'Please log in to redeem a gift card.', 'gather-grove-booking' ),
				[ 'status' => 401 ]
			);
		}

		global $wpdb;
		$table   = DbTables::gift_cards();
		$now      = current_time( 'mysql', true );

		// Resolve the stored spelling first (find_by_code forgives case,
		// spaces and dashes); the locked read below then matches it exactly.
		$resolved = GiftCard::find_by_code( $code );
		$code     = null !== $resolved ? (string) $resolved->code : $code;

		$wpdb->query( 'START TRANSACTION' );

		try {
			$card = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM %i WHERE code = %s FOR UPDATE",
					$table,
					GiftCard::normalize_code( $code )
				)
			);

			// Re-validate under the lock. Mirror validate()'s rules so a stale
			// page-load can't redeem a card that changed state since.
			$error = self::locked_validation_error( $card, $now );
			if ( null !== $error ) {
				$wpdb->query( 'ROLLBACK' );
				return $error;
			}

			$amount = round( (float) $card->balance, 2 );

			$mutation = BalanceService::credit_within_tx( $client_id, $amount );
			if ( 'ok' !== ( $mutation['status'] ?? '' ) ) {
				$wpdb->query( 'ROLLBACK' );
				return new \WP_Error(
					'gg_gift_card_credit_failed',
					__( 'Could not apply the gift card to your account. Please try again.', 'gather-grove-booking' ),
					[ 'status' => 500 ]
				);
			}

			$updated = $wpdb->update(
				$table,
				[
					'balance'             => 0.00,
					'status'              => GiftCard::STATUS_REDEEMED,
					'recipient_client_id' => $client_id,
					'redeemed_at'         => $now,
				],
				[ 'id' => (int) $card->id ],
				[ '%f', '%s', '%d', '%s' ],
				[ '%d' ]
			);

			if ( false === $updated ) {
				$wpdb->query( 'ROLLBACK' );
				Logger::error( 'GiftCardService: redeem UPDATE failed', [
					'card_id'  => (int) $card->id,
					'db_error' => $wpdb->last_error,
				] );
				return new \WP_Error( 'gg_gift_card_redeem_failed', __( 'Could not redeem the gift card. Please try again.', 'gather-grove-booking' ), [ 'status' => 500 ] );
			}

			$wpdb->query( 'COMMIT' );

		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );
			Logger::error( 'GiftCardService: redeem transaction failed', [
				'error' => $e->getMessage(),
			] );
			return new \WP_Error( 'gg_gift_card_redeem_failed', __( 'Unexpected error redeeming the gift card.', 'gather-grove-booking' ), [ 'status' => 500 ] );
		}

		// Post-commit (rule 7): audit row + notification hook.
		BalanceService::log_balance_transaction(
			$client_id,
			$mutation,
			'credit',
			sprintf(
				/* translators: %s: gift card code. */
				__( 'Gift card redeemed (%s)', 'gather-grove-booking' ),
				$card->code
			),
			[ 'gift_card_id' => (int) $card->id ]
		);

		do_action( 'gather_grove_gift_card_redeemed', (int) $card->id, $client_id, $amount );

		return [
			'status'      => 'ok',
			'amount'      => $amount,
			'new_balance' => BalanceService::get_balance( $client_id ),
			'card_id'     => (int) $card->id,
		];
	}

	/**
	 * Voids an unredeemed gift card (admin action). Refusing to void a redeemed
	 * card is deliberate — its value already moved to a balance; clawing that
	 * back is a balance debit, not a void. Fires
	 * `gather_grove_gift_card_voided` post-commit.
	 *
	 * @param int    $card_id gg_gift_cards.id.
	 * @param string $reason  Audit note (stored on the void hook payload).
	 * @return bool True when voided by this call.
	 */
	public static function void( int $card_id, string $reason = '' ): bool {
		$card = GiftCard::find_by_id( $card_id );
		if ( null === $card ) {
			return false;
		}
		if ( in_array( $card->status, [ GiftCard::STATUS_REDEEMED, GiftCard::STATUS_VOID ], true ) ) {
			return false;
		}

		GiftCard::update( $card_id, [ 'status' => GiftCard::STATUS_VOID ] );

		do_action( 'gather_grove_gift_card_voided', $card_id, $reason );

		return true;
	}

	/**
	 * Where a course gift's recipient opens it (rule 253): the course
	 * the `gather_grove_booking_course_gift_redeem_url` filter. '' when
	 * nothing answers (no course checkout on this site).
	 */
	public static function course_gift_url( object $card ): string {
		if ( ! GiftCard::is_course_gift( $card ) ) {
			return '';
		}
		/**
		 * The course checkout link for a course gift.
		 *
		 * @param string $url  '' by default.
		 * @param object $card The gift card row.
		 */
		return (string) apply_filters( 'gather_grove_booking_course_gift_redeem_url', '', $card );
	}

	/** The course a course gift is for, by its package's name ('' if none). */
	public static function course_gift_title( object $card ): string {
		$package_id = (int) ( $card->package_id ?? 0 );
		return $package_id > 0 ? wp_strip_all_tags( (string) get_the_title( $package_id ) ) : '';
	}

	/**
	 * A course gift's picture: the package's featured image, else its
	 * course's. '' when neither has one.
	 */
	public static function course_gift_image( object $card, string $size = 'large' ): string {
		$package_id = (int) ( $card->package_id ?? 0 );
		if ( $package_id <= 0 ) {
			return '';
		}
		$slice = ProductAccess::course_slice( $package_id );
		$ids   = [ $package_id, (int) ( ( is_array( $slice ) ? (array) ( $slice['include_course_ids'] ?? [] ) : [] )[0] ?? 0 ) ];
		foreach ( $ids as $post_id ) {
			if ( $post_id > 0 && has_post_thumbnail( $post_id ) ) {
				$url = get_the_post_thumbnail_url( $post_id, $size );
				if ( is_string( $url ) && '' !== $url ) {
					return $url;
				}
			}
		}
		return '';
	}

	/** "This code is a gift for Awaken Your Magick — use it when you sign up for that course." */
	public static function course_gift_message( object $card ): string {
		$title = self::course_gift_title( $card );
		return '' !== $title
			? sprintf(
				/* translators: %s: the course (package) name */
				__( 'This code is a gift for %s — use it when you sign up for that course.', 'gather-grove-booking' ),
				$title
			)
			: __( 'This code is a gift for a course — use it when you sign up for that course.', 'gather-grove-booking' );
	}

	/**
	 * The refusal every stored-value path gives a course gift (rule 253):
	 * it is not credit. Says which course it is for, with the link.
	 */
	public static function course_gift_error( object $card ): \WP_Error {
		return new \WP_Error(
			'gg_gift_card_is_course_gift',
			self::course_gift_message( $card ),
			[
				'status'     => 409,
				'course_url' => self::course_gift_url( $card ),
				'package_id' => (int) ( $card->package_id ?? 0 ),
			]
		);
	}

	/**
	 * Generates a unique, unambiguous code in the form GG-XXXX-XXXX-XXXX.
	 * Checks the table for collisions; widens with extra entropy if the
	 * (astronomically unlikely) collision streak hits the retry cap.
	 */
	public static function generate_code(): string {
		for ( $try = 0; $try < self::CODE_MAX_TRIES; $try++ ) {
			$code = self::random_code();
			if ( null === GiftCard::find_by_code( $code ) ) {
				return $code;
			}
		}

		// Fallback: append a 4th group so the space is effectively inexhaustible.
		return self::random_code() . '-' . self::random_group( 4 );
	}

	// -------------------------------------------------------------------------
	// Internals
	// -------------------------------------------------------------------------

	private static function random_code(): string {
		return 'GG-' . self::random_group( 4 ) . '-' . self::random_group( 4 ) . '-' . self::random_group( 4 );
	}

	private static function random_group( int $length ): string {
		$alphabet = self::CODE_ALPHABET;
		$max      = strlen( $alphabet ) - 1;
		$out      = '';
		for ( $i = 0; $i < $length; $i++ ) {
			$out .= $alphabet[ wp_rand( 0, $max ) ];
		}
		return $out;
	}

	/**
	 * Shared lock-time validation for redeem(). Returns a WP_Error to abort, or
	 * null when the locked row is redeemable. Kept separate from validate() so
	 * the lock path doesn't re-query the row it already holds.
	 *
	 * @param object|null $card The FOR UPDATE row (null if no match).
	 * @param string      $now  UTC 'Y-m-d H:i:s' for the expiry comparison.
	 */
	private static function locked_validation_error( ?object $card, string $now ): ?\WP_Error {
		if ( null === $card ) {
			return new \WP_Error( 'gg_gift_card_not_found', __( "We couldn't find a gift card with that code.", 'gather-grove-booking' ), [ 'status' => 404 ] );
		}
		if ( GiftCard::is_course_gift( $card ) ) {
			return self::course_gift_error( $card );
		}
		if ( GiftCard::STATUS_VOID === $card->status ) {
			return new \WP_Error( 'gg_gift_card_void', __( 'This gift card is no longer valid.', 'gather-grove-booking' ), [ 'status' => 410 ] );
		}
		if ( GiftCard::STATUS_PENDING === $card->status ) {
			return new \WP_Error( 'gg_gift_card_not_active', __( 'This gift card is not active yet.', 'gather-grove-booking' ), [ 'status' => 409 ] );
		}
		if ( in_array( $card->status, [ GiftCard::STATUS_REDEEMED, GiftCard::STATUS_EXPIRED ], true ) || (float) $card->balance <= 0 ) {
			return new \WP_Error( 'gg_gift_card_empty', __( 'This gift card has already been redeemed or has no remaining balance.', 'gather-grove-booking' ), [ 'status' => 410 ] );
		}
		if ( ! empty( $card->expires_at ) && $card->expires_at < $now ) {
			return new \WP_Error( 'gg_gift_card_expired', __( 'This gift card has expired.', 'gather-grove-booking' ), [ 'status' => 410 ] );
		}
		return null;
	}
}
