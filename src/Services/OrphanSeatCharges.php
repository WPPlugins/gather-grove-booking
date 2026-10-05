<?php
/**
 * Add-seat card charges whose 3DS confirmation never came back (rule 182).
 *
 * The add-seats card rail charges first and adds the seats in the same
 * request. When the card needs 3DS, the browser confirms it with Stripe and
 * re-POSTs; if that re-POST never arrives (tab closed, network dropped,
 * phone locked mid-challenge) the card may be charged with no seat to show
 * for it. The webhook only logs such a charge — it can arrive before the
 * re-POST, so it must never act on its own.
 *
 * This job finishes the job instead:
 *
 *   1. remember() — the card rail writes a record the moment it hands the
 *      browser a 3DS challenge (everything needed to add the seats later:
 *      the booking, the payer, the seats, the amount, the promo).
 *   2. sweep() — every 15 minutes (one Action Scheduler chain, kept single by
 *      JobRunner::ensure_recurring()), each record older than WINDOW_MINUTES
 *      is claimed (compare-and-swap on the stored value, so two runners never
 *      act on one charge) and its PaymentIntent read from Stripe:
 *        - a seat already carries the charge (the re-POST did land) → done;
 *        - succeeded → AddSeats::add() with the charge. Added → the buyer is
 *          told their seats are in; refused (full, booking cancelled, …) →
 *          the charge is refunded and the buyer told it was. A refund that
 *          fails stays pending and is retried on the next run (logged as an
 *          error every time — staff must see it);
 *        - still processing → wait;
 *        - never paid (requires_action / payment_method, canceled) → after
 *          ABANDON_HOURS the record is closed: nothing was charged.
 *   3. Every outcome is logged and noted on the booking for staff, and the
 *      buyer gets ONE email (`seats_charge_resolved`, declared to Pulse →
 *      Messages through MessageHandshake like every Booking email).
 *
 * A resolved record is kept for RETAIN_DAYS as a tombstone so a very late
 * re-POST of a refunded charge is refused (SeatsController::add_by_card()
 * asks is_resolved()) — a refunded intent still reads "succeeded".
 *
 * Records live in user meta on the payer (`_gg_add_seats_charge_{pi}`): the
 * payer is always a signed-in user (the rail requires a login), user meta is
 * durable, needs no migration, and the sweep reads it by key prefix.
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Notifications\SeatsChargeResolvedEmail;
use GatherGrove\Booking\REST\Controllers\SeatsController;
use GatherGrove\Booking\Utilities\Logger;
use GatherGrove\Core\Async\JobRunner;

final class OrphanSeatCharges {

	/** Recurring sweep hook. */
	public const HOOK_SWEEP = 'gather_grove_add_seats_orphan_sweep';

	/** Action Scheduler group (Booking's). */
	public const GROUP = 'gather-grove-booking';

	/** Seconds between sweeps. */
	public const INTERVAL = 15 * MINUTE_IN_SECONDS;

	/** How long the browser has to come back from 3DS before the job acts. */
	public const WINDOW_MINUTES = 30;

	/** A charge that was never paid is forgotten after this long. */
	public const ABANDON_HOURS = 24;

	/** A claim older than this is a crashed run and may be re-claimed. */
	public const CLAIM_MINUTES = 15;

	/** How long a resolved record is kept (refuses a very late re-POST). */
	public const RETAIN_DAYS = 7;

	/** User-meta key prefix; the PaymentIntent id follows. */
	public const META_PREFIX = '_gg_add_seats_charge_';

	public const STATE_PENDING   = 'pending';
	public const STATE_ADDED     = 'added';
	public const STATE_REFUNDED  = 'refunded';
	public const STATE_ABANDONED = 'abandoned';

	/** @var callable|null Test seam: fn( string $pi ): object (a PaymentIntent). */
	private static $retriever = null;

	/** @var callable|null Test seam: fn( string $pi ): array{success:bool, error?:string}. */
	private static $refunder = null;

	/** Registers the sweep callback and keeps exactly one chain scheduled. */
	public static function register_hooks(): void {
		add_action( self::HOOK_SWEEP, array( self::class, 'sweep' ), 10, 0 );
		add_action( 'init', array( self::class, 'ensure_schedule' ), 20 );
	}

	/**
	 * One recurring chain — JobRunner::ensure_recurring(), never
	 * `if ( ! is_scheduled() ) recurring()` (that idiom doubles a chain when a
	 * request lands mid-run). Admin and cron requests only.
	 */
	public static function ensure_schedule(): void {
		if ( ! class_exists( JobRunner::class ) || ! function_exists( 'as_get_scheduled_actions' ) || ! ( is_admin() || wp_doing_cron() ) ) {
			return;
		}
		JobRunner::ensure_recurring( self::INTERVAL, self::HOOK_SWEEP, array(), self::GROUP );
	}

	// ── Records ──────────────────────────────────────────────────────────────

	/**
	 * Records a charge handed to 3DS. Idempotent per PaymentIntent.
	 *
	 * @param array<string, mixed> $record payment_intent_id, booking_id, actor_client_id,
	 *                                     user_id, seats, amount, chosen_amount, promo_id,
	 *                                     promo_discount, buyer_email.
	 */
	public static function remember( array $record ): void {
		$pi      = sanitize_text_field( (string) ( $record['payment_intent_id'] ?? '' ) );
		$user_id = absint( $record['user_id'] ?? 0 );
		if ( '' === $pi || $user_id <= 0 || null !== self::find( $pi ) ) {
			return;
		}

		update_user_meta(
			$user_id,
			self::META_PREFIX . $pi,
			array(
				'payment_intent_id' => $pi,
				'booking_id'        => absint( $record['booking_id'] ?? 0 ),
				'actor_client_id'   => absint( $record['actor_client_id'] ?? 0 ),
				'user_id'           => $user_id,
				'seats'             => self::clean_seats( (array) ( $record['seats'] ?? array() ) ),
				'amount'            => round( (float) ( $record['amount'] ?? 0 ), 2 ),
				'chosen_amount'     => isset( $record['chosen_amount'] ) && null !== $record['chosen_amount'] ? round( (float) $record['chosen_amount'], 2 ) : null,
				'promo_id'          => absint( $record['promo_id'] ?? 0 ),
				'promo_discount'    => round( (float) ( $record['promo_discount'] ?? 0 ), 2 ),
				'buyer_email'       => sanitize_email( (string) ( $record['buyer_email'] ?? '' ) ),
				'state'             => self::STATE_PENDING,
				'created_at'        => time(),
				'claimed_at'        => 0,
				'attempts'          => 0,
				'resolved_at'       => 0,
			)
		);
	}

	/** The browser's re-POST added the seats — nothing left to watch. */
	public static function forget( string $payment_intent_id ): void {
		$row = self::find( $payment_intent_id );
		if ( null !== $row ) {
			delete_metadata_by_mid( 'user', (int) $row['umeta_id'] );
		}
	}

	/** Marks a charge settled outside the job (kept as a tombstone). */
	public static function mark_resolved( string $payment_intent_id, string $state ): void {
		$row = self::find( $payment_intent_id );
		if ( null === $row ) {
			return;
		}
		$value                = $row['value'];
		$value['state']       = $state;
		$value['resolved_at'] = time();
		update_metadata_by_mid( 'user', (int) $row['umeta_id'], $value );
	}

	/** Has the job (or the rail) already settled this charge? */
	public static function is_resolved( string $payment_intent_id ): bool {
		$row = self::find( $payment_intent_id );
		return null !== $row && self::STATE_PENDING !== (string) ( $row['value']['state'] ?? '' );
	}

	/**
	 * The record for one PaymentIntent, or null.
	 *
	 * @return array{umeta_id:int, user_id:int, value:array<string,mixed>, raw:string}|null
	 */
	public static function find( string $payment_intent_id ): ?array {
		global $wpdb;
		if ( '' === $payment_intent_id ) {
			return null;
		}
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT umeta_id, user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key = %s LIMIT 1",
				self::META_PREFIX . $payment_intent_id
			)
		);
		return $row ? self::shape( $row ) : null;
	}

	// ── Sweep ────────────────────────────────────────────────────────────────

	/**
	 * Resolves every charge past its window. Safe to run any number of
	 * times, concurrently: each record is claimed before it is acted on.
	 *
	 * @return array<string, int> Outcome counts (for logs and tests).
	 */
	public static function sweep(): array {
		global $wpdb;

		$counts = array(
			self::STATE_ADDED     => 0,
			self::STATE_REFUNDED  => 0,
			self::STATE_ABANDONED => 0,
			'already_added'       => 0,
			'waiting'             => 0,
			'failed'              => 0,
			'purged'              => 0,
		);

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT umeta_id, user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key LIKE %s ORDER BY umeta_id ASC LIMIT 200",
				$wpdb->esc_like( self::META_PREFIX ) . '%'
			)
		);

		$now = time();
		foreach ( (array) $rows as $raw ) {
			$row   = self::shape( $raw );
			$value = $row['value'];
			$pi    = (string) ( $value['payment_intent_id'] ?? '' );
			if ( '' === $pi ) {
				delete_metadata_by_mid( 'user', $row['umeta_id'] );
				continue;
			}

			if ( self::STATE_PENDING !== (string) ( $value['state'] ?? '' ) ) {
				if ( (int) ( $value['resolved_at'] ?? 0 ) < $now - self::RETAIN_DAYS * DAY_IN_SECONDS ) {
					delete_metadata_by_mid( 'user', $row['umeta_id'] );
					++$counts['purged'];
				}
				continue;
			}
			if ( (int) ( $value['created_at'] ?? 0 ) > $now - self::WINDOW_MINUTES * MINUTE_IN_SECONDS ) {
				++$counts['waiting'];
				continue;
			}

			$claimed = self::claim( $row );
			if ( null === $claimed ) {
				continue; // Another runner has it.
			}

			$outcome = self::resolve( $claimed );
			++$counts[ $outcome ];
		}

		return $counts;
	}

	/**
	 * Acts on one claimed record.
	 *
	 * @param array{umeta_id:int, user_id:int, value:array<string,mixed>, raw:string} $row
	 *
	 * @return string One of the sweep() count keys.
	 */
	private static function resolve( array $row ): string {
		$value = $row['value'];
		$pi    = (string) $value['payment_intent_id'];

		// The re-POST did land after all.
		if ( SeatsController::intent_used( $pi ) ) {
			self::close( $row, self::STATE_ADDED );
			return 'already_added';
		}

		try {
			$intent = self::retrieve( $pi );
		} catch ( \Throwable $e ) {
			Logger::error(
				'Add seats: could not read an unconfirmed card charge from Stripe — will retry.',
				array(
					'payment_intent_id' => $pi,
					'error'             => $e->getMessage(),
				)
			);
			self::release( $row, true );
			return 'failed';
		}

		$status = (string) ( $intent->status ?? '' );

		if ( 'processing' === $status ) {
			self::release( $row, false );
			return 'waiting';
		}

		if ( 'succeeded' !== $status ) {
			// Never paid. Give a slow 3DS challenge a day, then close it.
			if ( (int) ( $value['created_at'] ?? 0 ) < time() - self::ABANDON_HOURS * HOUR_IN_SECONDS ) {
				self::close( $row, self::STATE_ABANDONED );
				Logger::info(
					'Add seats: card was never charged after 3DS — record closed.',
					array(
						'payment_intent_id' => $pi,
						'status'            => $status,
						'booking_id'        => (int) $value['booking_id'],
					)
				);
				return self::STATE_ABANDONED;
			}
			self::release( $row, false );
			return 'waiting';
		}

		$charged = isset( $intent->amount_received ) ? round( (int) $intent->amount_received / 100, 2 ) : (float) $value['amount'];

		// Refunded already (a previous run crashed after refunding)?
		$latest = $intent->latest_charge ?? null;
		if ( is_object( $latest ) && ! empty( $latest->refunded ) ) {
			self::close( $row, self::STATE_REFUNDED );
			return self::STATE_REFUNDED;
		}

		$result = array(
			'status'     => 'error',
			'message'    => '',
			'error_code' => '',
		);
		try {
			$result = ( new AddSeats() )->add(
				array(
					'booking_id'      => (int) $value['booking_id'],
					'actor_client_id' => (int) $value['actor_client_id'],
					'seats'           => (array) $value['seats'],
					'payment_method'  => 'stripe',
					'transaction_id'  => $pi,
					'amount_paid'     => $charged,
					'chosen_amount'   => $value['chosen_amount'],
					'promo_id'        => (int) $value['promo_id'],
					'promo_discount'  => (float) $value['promo_discount'],
					'buyer_email'     => (string) $value['buyer_email'],
					// One email for this outcome: the job's own (rule 157).
					'notify'          => false,
				)
			);
		} catch ( \Throwable $e ) {
			$result = array(
				'status'     => 'error',
				'message'    => $e->getMessage(),
				'error_code' => 'insert_failed',
			);
		}

		if ( 'confirmed' === (string) ( $result['status'] ?? '' ) ) {
			self::close( $row, self::STATE_ADDED );
			$seat_ids = (array) ( $result['data']['seat_booking_ids'] ?? array() );
			self::note(
				(int) $value['booking_id'],
				sprintf(
				/* translators: 1: number of seats, 2: PaymentIntent id */
					__( 'Seats added automatically (%1$d) — the card check for %2$s finished but the browser never came back.', 'gather-grove-booking' ),
					count( $seat_ids ),
					$pi
				)
			);
			Logger::warning(
				'Add seats: unconfirmed card charge — seats added by the job.',
				array(
					'payment_intent_id' => $pi,
					'booking_id'        => (int) $value['booking_id'],
					'seat_ids'          => $seat_ids,
				)
			);
			( new SeatsChargeResolvedEmail( (int) $value['booking_id'], (int) $value['actor_client_id'], SeatsChargeResolvedEmail::OUTCOME_ADDED, $charged, '', $seat_ids ) )->send();
			return self::STATE_ADDED;
		}

		// Nothing could be added — the money goes back.
		$reason = (string) ( $result['message'] ?? '' );
		$refund = self::refund( $pi );
		if ( empty( $refund['success'] ) ) {
			Logger::error(
				'Add seats: AUTO-REFUND of an unconfirmed card charge FAILED — will retry; check Stripe.',
				array(
					'payment_intent_id' => $pi,
					'booking_id'        => (int) $value['booking_id'],
					'amount'            => $charged,
					'refund_error'      => (string) ( $refund['error'] ?? '' ),
				)
			);
			self::release( $row, true );
			return 'failed';
		}

		self::close( $row, self::STATE_REFUNDED );
		self::note(
			(int) $value['booking_id'],
			sprintf(
			/* translators: 1: amount, 2: PaymentIntent id, 3: why the seats could not be added */
				__( 'Card charge of %1$s (%2$s) for added seats refunded automatically — the browser never came back from the card check and the seats could not be added: %3$s', 'gather-grove-booking' ),
				\GatherGrove\Booking\Utilities\CurrencyHelper::format( $charged, (string) SettingsManager::get( 'general.currency', 'USD' ) ),
				$pi,
				$reason
			)
		);
		Logger::warning(
			'Add seats: unconfirmed card charge refunded by the job.',
			array(
				'payment_intent_id' => $pi,
				'booking_id'        => (int) $value['booking_id'],
				'reason'            => $reason,
			)
		);
		( new SeatsChargeResolvedEmail( (int) $value['booking_id'], (int) $value['actor_client_id'], SeatsChargeResolvedEmail::OUTCOME_REFUNDED, $charged, $reason ) )->send();

		return self::STATE_REFUNDED;
	}

	// ── Helpers ──────────────────────────────────────────────────────────────

	/**
	 * Claims a pending record (compare-and-swap on the stored value). Null
	 * when another runner holds a fresh claim or changed it first.
	 *
	 * @param array{umeta_id:int, user_id:int, value:array<string,mixed>, raw:string} $row
	 *
	 * @return array{umeta_id:int, user_id:int, value:array<string,mixed>, raw:string}|null
	 */
	private static function claim( array $row ): ?array {
		global $wpdb;

		$claimed_at = (int) ( $row['value']['claimed_at'] ?? 0 );
		if ( $claimed_at > time() - self::CLAIM_MINUTES * MINUTE_IN_SECONDS ) {
			return null;
		}

		$value               = $row['value'];
		$value['claimed_at'] = time();
		$raw                 = maybe_serialize( $value );

		$swapped = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->usermeta} SET meta_value = %s WHERE umeta_id = %d AND meta_value = %s",
				$raw,
				$row['umeta_id'],
				$row['raw']
			)
		);
		if ( 1 !== (int) $swapped ) {
			return null;
		}
		wp_cache_delete( $row['user_id'], 'user_meta' );

		return array(
			'umeta_id' => $row['umeta_id'],
			'user_id'  => $row['user_id'],
			'value'    => $value,
			'raw'      => $raw,
		);
	}

	/** Puts a claimed record back to pending (optionally counting a failed attempt). */
	private static function release( array $row, bool $failed ): void {
		$value               = $row['value'];
		$value['claimed_at'] = 0;
		if ( $failed ) {
			$value['attempts'] = (int) ( $value['attempts'] ?? 0 ) + 1;
		}
		update_metadata_by_mid( 'user', $row['umeta_id'], $value );
	}

	/** Closes a claimed record as a tombstone. */
	private static function close( array $row, string $state ): void {
		$value                = $row['value'];
		$value['state']       = $state;
		$value['resolved_at'] = time();
		update_metadata_by_mid( 'user', $row['umeta_id'], $value );
	}

	/** Appends a staff-visible line to the booking's notes. */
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

	/**
	 * Only the fields a seat may carry (AddSeats::check_seats() reads these).
	 *
	 * @param array<int, mixed> $seats
	 * @return list<array<string, mixed>>
	 */
	private static function clean_seats( array $seats ): array {
		$out = array();
		foreach ( $seats as $seat ) {
			$seat = is_array( $seat ) ? $seat : array();
			if ( absint( $seat['client_id'] ?? 0 ) > 0 ) {
				$out[] = array( 'client_id' => absint( $seat['client_id'] ) );
				continue;
			}
			$out[] = array(
				'name'  => sanitize_text_field( (string) ( $seat['name'] ?? '' ) ),
				'email' => sanitize_email( (string) ( $seat['email'] ?? '' ) ),
			);
		}
		return $out;
	}

	/**
	 * @return array{umeta_id:int, user_id:int, value:array<string,mixed>, raw:string}
	 */
	private static function shape( object $row ): array {
		$raw   = (string) $row->meta_value;
		$value = maybe_unserialize( $raw );
		return array(
			'umeta_id' => (int) $row->umeta_id,
			'user_id'  => (int) $row->user_id,
			'value'    => is_array( $value ) ? $value : array(),
			'raw'      => $raw,
		);
	}

	private static function retrieve( string $pi ): object {
		if ( null !== self::$retriever ) {
			return ( self::$retriever )( $pi );
		}
		$stripe = new \Stripe\StripeClient( (string) SettingsManager::get( 'payments.stripe_secret_key' ) );
		return $stripe->paymentIntents->retrieve( $pi, array( 'expand' => array( 'latest_charge' ) ) );
	}

	/** @return array{success: bool, error?: string} */
	private static function refund( string $pi ): array {
		if ( null !== self::$refunder ) {
			return ( self::$refunder )( $pi );
		}
		return ( new \GatherGrove\Booking\Payments\Gateways\StripeGateway() )->refund( $pi, null, 'requested_by_customer' );
	}

	public static function set_retriever_for_testing( ?callable $retriever ): void {
		self::$retriever = $retriever;
	}

	public static function set_refunder_for_testing( ?callable $refunder ): void {
		self::$refunder = $refunder;
	}
}
