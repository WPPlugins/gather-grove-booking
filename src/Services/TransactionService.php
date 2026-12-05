<?php
/**
 * Financial transaction logging and reporting service.
 *
 * All financial events (purchases, memberships, renewals, cancellations, refunds)
 * are recorded in gg_transactions for accurate revenue reporting.
 *
 * Revenue and every other money figure in a report reads this ledger through
 * this service (rule 32). Membership STATE for reporting is read through
 * Services\Reports\MembershipsReport, never from gg_client_packages in a page.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\Reports\DemoFilter;
use GatherGrove\Booking\Utilities\Logger;
use GatherGrove\Booking\Utilities\Uuid;

final class TransactionService {

	/**
	 * Logs a financial transaction.
	 *
	 * @param string $type      Transaction type (purchase|membership|membership_renewal|
	 *                          booking_payment|cancellation|refund|comp|free|promo_discount|
	 *                          invoice_payment).
	 * @param int    $client_id gg_clients.id (never WP user_id).
	 * @param float  $amount    Transaction amount.
	 * @param array  $args      Optional overrides: currency, status, client_package_id,
	 *                          booking_id, package_id, payment_method, stripe_id,
	 *                          stripe_payment_intent_id, description, meta, created_at.
	 *
	 * @return int  The new transaction ID.
	 */
	public static function log(
		string $type,
		int    $client_id,
		float  $amount,
		array  $args = []
	): int {
		global $wpdb;

		$data = [
			'uuid'              => Uuid::generate(),
			'type'              => $type,
			'client_id'         => $client_id,
			'amount'            => $amount,
			'currency'          => $args['currency']
				?? SettingsManager::get( 'general.currency', 'USD' ),
			'status'            => $args['status'] ?? 'completed',
			// Demo Mode runtime gate (Phase 4a, scoped per-record in Phase 2.5):
			// flag demo transactions so Reports can exclude them and the nightly
			// purge can reclaim them. Callers may force the flag explicitly via
			// $args['is_demo']; otherwise it is inferred.
			//
			// Inference follows the BOOKING when one is named, because a real
			// reservation on a live offering can now be paid for on a demo site
			// and its transaction has to outlive the nightly purge — a purged
			// payment record is money received with no trace of it. Only a
			// transaction with no booking behind it falls back to the site-wide
			// switch.
			'is_demo'           => isset( $args['is_demo'] )
				? (int) (bool) $args['is_demo']
				: self::infer_is_demo( $args ),
			'client_package_id' => $args['client_package_id'] ?? null,
			'booking_id'        => $args['booking_id'] ?? null,
			'package_id'        => $args['package_id'] ?? null,
			'payment_method'    => $args['payment_method'] ?? null,
			'stripe_id'         => $args['stripe_id'] ?? null,
			'description'       => $args['description'] ?? null,
			'meta'              => isset( $args['meta'] )
				? wp_json_encode( $args['meta'] )
				: null,
			'created_at'        => $args['created_at']
				?? current_time( 'mysql', true ),
		];

		$formats = [
			'%s', '%s', '%d', '%f', '%s', '%s', '%d',
			'%d', '%d', '%d', '%s', '%s',
			'%s', '%s', '%s',
		];

		$wpdb->insert(
			DbTables::transactions(),
			$data,
			$formats
		);

		$id = (int) $wpdb->insert_id;

		// The PaymentIntent behind the row (1.249.0, rule 213), written apart
		// from the insert: a site whose column migration has not run yet loses
		// only this field, never the ledger row.
		if ( $id > 0 && '' !== (string) ( $args['stripe_payment_intent_id'] ?? '' ) ) {
			self::set_payment_intent( $id, (string) $args['stripe_payment_intent_id'] );
		}

		Logger::info( 'Transaction logged', [
			'id'     => $id,
			'type'   => $type,
			'amount' => $amount,
		] );

		// The Reports hub's cached Booking sections are stale now (flushed once, at shutdown).
		\GatherGrove\Booking\Reports\HubBridge::dirty();

		return $id;
	}

	/**
	 * Stores the PaymentIntent (`pi_…`) that moved a ledger row's money
	 * (1.249.0, access & money spec §3.1). A membership charge's `stripe_id`
	 * is the subscription or invoice id; this is how a refund made in the
	 * Stripe Dashboard — which names only the payment — finds it. Only a row
	 * with none yet is written.
	 */
	public static function set_payment_intent( int $id, string $payment_intent_id ): void {
		global $wpdb;

		if ( $id <= 0 || ! str_starts_with( $payment_intent_id, 'pi_' ) ) {
			return;
		}

		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET stripe_payment_intent_id = %s WHERE id = %d AND ( stripe_payment_intent_id IS NULL OR stripe_payment_intent_id = '' )",
				DbTables::transactions(),
				$payment_intent_id,
				$id
			)
		);
	}

	/**
	 * Turns a `pending` ledger row into a completed one — money that was
	 * already taken (and logged as pending) when what it buys is finally
	 * delivered. Only a row still `pending` moves, so a repeat is a no-op.
	 *
	 * @param int    $id        The pending row.
	 * @param string $type      Type to record ('purchase', 'free').
	 * @param int    $client_id gg_clients.id.
	 * @param float  $amount    The row's amount once completed.
	 * @param array  $args      As log(): client_package_id, package_id,
	 *                          payment_method, stripe_id, description, meta.
	 *
	 * @return bool True when the row was moved.
	 */
	public static function complete_pending( int $id, string $type, int $client_id, float $amount, array $args = [] ): bool {
		global $wpdb;

		$data    = [
			'type'      => $type,
			'client_id' => $client_id,
			'amount'    => $amount,
			'status'    => 'completed',
		];
		$formats = [ '%s', '%d', '%f', '%s' ];
		foreach ( [ 'client_package_id' => '%d', 'package_id' => '%d', 'payment_method' => '%s', 'stripe_id' => '%s', 'description' => '%s' ] as $key => $format ) {
			if ( array_key_exists( $key, $args ) && null !== $args[ $key ] ) {
				$data[ $key ] = $args[ $key ];
				$formats[]    = $format;
			}
		}
		if ( isset( $args['meta'] ) ) {
			$data['meta'] = wp_json_encode( $args['meta'] );
			$formats[]    = '%s';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$moved = $wpdb->update( DbTables::transactions(), $data, [ 'id' => $id, 'status' => 'pending' ], $formats, [ '%d', '%s' ] );
		if ( 1 === (int) $moved ) {
			\GatherGrove\Booking\Reports\HubBridge::dirty();
		}

		return 1 === (int) $moved;
	}

	/**
	 * Moves a `pending` ledger row to another status (e.g. `refunded` when
	 * the held money went back). Only a pending row moves.
	 */
	public static function close_pending( int $id, string $status ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$moved = $wpdb->update( DbTables::transactions(), [ 'status' => $status ], [ 'id' => $id, 'status' => 'pending' ], [ '%s' ], [ '%d', '%s' ] );
		if ( 1 === (int) $moved ) {
			\GatherGrove\Booking\Reports\HubBridge::dirty();
		}

		return 1 === (int) $moved;
	}

	/**
	 * Infer the is_demo flag for a transaction that didn't state one.
	 *
	 * Asks the most specific thing available, in order: the booking, then the offering,
	 * then the site-wide switch.
	 *
	 * 🚨 **The offering step is why real revenue used to vanish.** The old version looked
	 * only at `booking_id` and fell back to `is_active()` for everything else — but
	 * memberships, packages and gift cards have no booking, so on a site running Demo Mode
	 * every one of them was stamped demo regardless of `gg_is_live`. A genuine $30 Grove
	 * Hosting subscription was charged by Stripe and then filed as fake: money received,
	 * Reports showing $0.00, and the nightly purge free to reclaim the only record of it.
	 *
	 * That is the exact mirror of the comp-gate bug — a global `is_active()` standing in
	 * for a per-record question. The comp gate let the charge through because the package
	 * was live; the ledger then disagreed with it.
	 *
	 * `should_comp_package()` is the right predicate rather than a coincidence: "would this
	 * have been comped?" and "is this demo money?" are the same question, so the ledger and
	 * the money rail cannot drift apart by construction.
	 *
	 * @param array<string, mixed> $args The log() args; may carry booking_id, package_id
	 *                                   and/or client_package_id.
	 */
	private static function infer_is_demo( array $args ): int {
		$booking_id = (int) ( $args['booking_id'] ?? 0 );
		if ( $booking_id > 0 ) {
			return DemoMode::is_demo_booking( $booking_id ) ? 1 : 0;
		}

		$package_id = (int) ( $args['package_id'] ?? 0 );

		// A promo/refund row often names only the client_package it adjusts; resolve that
		// back to its offering rather than falling through to the site-wide switch.
		if ( $package_id <= 0 ) {
			$client_package_id = (int) ( $args['client_package_id'] ?? 0 );
			if ( $client_package_id > 0 ) {
				global $wpdb;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- single id read; table via DbTables.
				$package_id = (int) $wpdb->get_var(
					$wpdb->prepare( 'SELECT package_id FROM %i WHERE id = %d', DbTables::client_packages(), $client_package_id )
				);
			}
		}

		if ( $package_id > 0 ) {
			return DemoMode::should_comp_package( $package_id ) ? 1 : 0;
		}

		// Nothing named an offering — a gift card or a manual adjustment. The site-wide
		// switch is genuinely all there is here, and demo is the safe answer: a demo row
		// wrongly counted as real inflates a studio's revenue, which is the worse error.
		return DemoMode::is_active() ? 1 : 0;
	}

	/**
	 * Records a one-time booking_payment transaction for a settled session
	 * booking (card / Stripe drop-in).
	 *
	 * Idempotent: a no-op when a booking_payment row already exists for this
	 * booking, so the Stripe webhook (payment_intent.succeeded) and the inline
	 * pre-confirmed-PaymentIntent path in BookingsController can BOTH call it,
	 * and webhook retries are safe, without ever double-counting revenue.
	 *
	 * Card drop-in bookings historically wrote no transaction row at all — only
	 * split-payment bookings did — so plain card revenue was invisible to
	 * Reports (which sum gg_transactions of type booking_payment). This is the
	 * single chokepoint that closes that gap.
	 *
	 * @return int New transaction id, or 0 if one already existed / invalid booking.
	 */
	public static function record_booking_payment(
		int    $booking_id,
		int    $client_id,
		float  $amount,
		string $stripe_id   = '',
		string $description = '',
		string $currency    = ''
	): int {
		global $wpdb;

		if ( $booking_id <= 0 ) {
			return 0;
		}

		// Concurrency audit: the exists-check + insert below is a classic
		// check-then-act. Sequential callers (webhook retries) were always
		// safe, but the Stripe webhook can race the browser's synchronous
		// confirm — two CONNECTIONS both passing the check → two
		// booking_payment rows → double-counted revenue. A per-booking MySQL
		// advisory lock makes the pair atomic across connections; the loser
		// waits up to 5s, then re-reads and sees the winner's committed row.
		// GET_LOCK is connection-scoped and released in every exit path (and
		// implicitly if the connection dies), so it cannot strand.
		$mutex    = 'gg_booking_payment_' . $booking_id;
		$acquired = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 5 )', $mutex ) );

		try {
			$exists = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT id FROM %i WHERE booking_id = %d AND type = 'booking_payment' LIMIT 1",
				DbTables::transactions(),
				$booking_id
			) );
			if ( $exists > 0 ) {
				return 0;
			}

			if ( 1 !== $acquired ) {
				// Lock wait timed out AND no row exists yet — extremely
				// unlikely (holder crashed mid-write). Log and fail closed
				// rather than risk the double-count this guard exists for.
				Logger::error( 'record_booking_payment: advisory lock not acquired — skipping to avoid double-count', [
					'booking_id' => $booking_id,
				] );
				return 0;
			}

			$args = [
				'booking_id'     => $booking_id,
				'payment_method' => 'stripe',
				'status'         => 'completed',
			];
			if ( '' !== $stripe_id ) {
				$args['stripe_id'] = $stripe_id;
			}
			if ( '' !== $description ) {
				$args['description'] = $description;
			}
			if ( '' !== $currency ) {
				$args['currency'] = $currency;
			}

			return self::log( 'booking_payment', $client_id, $amount, $args );
		} finally {
			if ( 1 === $acquired ) {
				$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $mutex ) );
			}
		}
	}

	/**
	 * Canonical revenue-type whitelist (rule 32). Both the scalar
	 * `get_revenue()` and the Reports hub's revenue trend
	 * (`Reports\Queries::series()`) MUST consult this constant — never
	 * re-hardcode the type list at the call site, or the two queries will
	 * silently drift.
	 *
	 * Excluded by design: `cancellation`, `refund`, `comp`, `free`,
	 * `balance_credit`, `balance_debit`, `enrollment_refund`,
	 * a documented reason in its originating rule.
	 *
	 * `gift_card_purchase` IS revenue (recognized once, when the card is
	 * bought). Gift-card *redemption* writes only a `balance_credit` (excluded
	 * above), so the card's value is never double-counted when the resulting
	 * balance later funds a booking. See docs/gift-cards-spec.md.
	 *
	 * `plan_installment` IS revenue — payment-plan installments are recognized
	 * as collected when each Stripe invoice settles, mirroring
	 * `membership_renewal`. The plan's FIRST installment is logged as
	 * `purchase` at grant time (PackageService::purchase_package), so the two
	 * types never double-count. See docs/payment-plans-spec.md §5/§6.
	 */
	public const REVENUE_TYPES = [
		'purchase',
		'membership',
		'membership_renewal',
		'booking_payment',
		'invoice_payment',
		'enrollment_purchase',
		'gift_card_purchase',
		'plan_installment',
		// A deposit balance settled at the desk (BookingsPage::ajax_settle_balance)
		// is money received — it was absent here, so settled deposits never
		// reached a revenue report (audit B26).
		'offline_payment',
		// Next month's membership paid early from the portal (PayAhead). The
		// invoice it covers is then logged as a $0 renewal, so the money is
		// counted once, here — the same shape as an offline payment.
		'pay_ahead',
		// A late fee sent as its own invoice and paid (LateFees, own_invoice,
		// 1.236.0). Unlike a next_invoice fee — collected INSIDE a renewal row,
		// so the `late_fee` ledger row is never revenue — no other row holds
		// this money.
		'late_fee_payment',
		// Part of a pack's open balance paid online by the client (rule 238,
		// OpenBalance::pay_online()). The desk's share of the same balance is
		// an offline_payment; the sale's deposit is the purchase row.
		'balance_payment',
		// A season registration fee (rule 239, SeasonFee), taken at the desk
		// or paid online — no other row holds this money.
		'registration_fee',
	];

	/**
	 * Chargebacks (access & money spec §3.5, rule 214). SIGNED rows that
	 * every revenue figure adds as they are — unlike REVENUE_TYPES, which
	 * count positive rows only:
	 *
	 *   `dispute`      − the disputed amount when Stripe withdraws it,
	 *                  + the same amount when Stripe reinstates it (won).
	 *   `dispute_fee`  − Stripe's dispute fee, + the fee if Stripe returns it.
	 *
	 * The paid row a dispute is against keeps its status (`completed`): the
	 * negative `dispute` row is what takes the money off, so revenue drops
	 * once, in the month the money left, and matches the Stripe payout (§9
	 * Q6: the fee is its own line). A lost dispute writes nothing more
	 * (Services\Disputes; RefundRecorder's `money_on_ledger`).
	 */
	public const DISPUTE_TYPES = [ 'dispute', 'dispute_fee' ];

	/**
	 * Calculates total revenue for a date range.
	 *
	 * Counts completed revenue-generating transaction types with positive
	 * amounts, net of chargebacks (DISPUTE_TYPES, signed).
	 *
	 * @param string $start UTC start datetime.
	 * @param string $end   UTC end datetime.
	 *
	 * @return float Total revenue.
	 */
	public static function get_revenue( string $start, string $end ): float {
		global $wpdb;

		// Demo Mode (Phase 4a chunk 3): demo transactions are never revenue.
		// DemoFilter::flag() is 1 only when the reports QA toggle includes demo
		// data, which switches the literal `( %d = 1 OR is_demo = 0 )` off.
		// REVENUE_TYPES rides as one comma list through FIND_IN_SET() so the
		// statement stays a literal (wp.org Round 12).
		return (float) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE( SUM( amount ), 0 )
				 FROM %i
				 WHERE ( ( FIND_IN_SET( type, %s ) AND amount > 0 ) OR FIND_IN_SET( type, %s ) )
				 AND status = 'completed'
				 AND created_at BETWEEN %s AND %s AND ( %d = 1 OR is_demo = 0 )",
				DbTables::transactions(),
				implode( ',', self::REVENUE_TYPES ),
				implode( ',', self::DISPUTE_TYPES ),
				$start,
				$end,
				DemoFilter::flag()
			)
		);
	}

	/**
	 * Fetches a paginated list of transactions with client and package info.
	 *
	 * Household dependents (children) have no WP user of their own, so the
	 * display name and email fall back through the gg_clients row and then
	 * the household payer. Resolving names only via {$wpdb->users} left every
	 * dependent's transaction rendering with a blank Client column even though
	 * the row itself was present and counted in revenue.
	 *
	 * @param string $start    UTC start datetime.
	 * @param string $end      UTC end datetime.
	 * @param int    $page     Current page number.
	 * @param string $type     Transaction type filter ('all' for no filter).
	 * @param int    $per_page Results per page.
	 *
	 * @return array<int, object>
	 */
	public static function get_transactions(
		string $start,
		string $end,
		int    $page     = 1,
		string $type     = 'all',
		int    $per_page = 25
	): array {
		global $wpdb;

		$offset = ( $page - 1 ) * $per_page;

		// The optional type filter is a bound flag: '' switches it off, so the
		// statement is one literal (wp.org Round 12).
		$type_filter = 'all' === $type ? '' : $type;

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT
				  t.*,
				  c.user_id AS wp_user_id,
				  COALESCE(
				    NULLIF( u.display_name, '' ),
				    NULLIF( c.name, '' ),
				    NULLIF( hpu.display_name, '' ),
				    NULLIF( hp.name, '' )
				  ) AS client_name,
				  COALESCE(
				    NULLIF( u.user_email, '' ),
				    NULLIF( c.email, '' ),
				    NULLIF( hpu.user_email, '' ),
				    NULLIF( hp.email, '' )
				  ) AS client_email,
				  NULLIF( hp.name, '' )    AS payer_name,
				  c.household_parent_id    AS household_parent_id,
				  p.post_title             AS package_name
				 FROM %i t
				 LEFT JOIN %i c
				   ON c.id = t.client_id
				 LEFT JOIN {$wpdb->prefix}users u
				   ON u.ID = c.user_id
				 LEFT JOIN %i hp
				   ON hp.id = c.household_parent_id
				 LEFT JOIN {$wpdb->prefix}users hpu
				   ON hpu.ID = hp.user_id
				 LEFT JOIN {$wpdb->prefix}posts p
				   ON t.package_id = p.ID
				 WHERE t.created_at BETWEEN %s AND %s
				   AND ( %s = '' OR t.type = %s )
				 ORDER BY t.created_at DESC
				 LIMIT %d OFFSET %d",
				DbTables::transactions(),
				DbTables::clients(),
				DbTables::clients(),
				$start,
				$end,
				$type_filter,
				$type_filter,
				$per_page,
				$offset
			)
		) ?: [];
	}

	/**
	 * Counts transactions matching the given filters.
	 *
	 * @param string $start UTC start datetime.
	 * @param string $end   UTC end datetime.
	 * @param string $type  Transaction type filter ('all' for no filter).
	 *
	 * @return int
	 */
	public static function get_count(
		string $start,
		string $end,
		string $type = 'all'
	): int {
		global $wpdb;

		// Same bound-flag shape as get_transactions().
		$type_filter = 'all' === $type ? '' : $type;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*)
				 FROM %i
				 WHERE created_at BETWEEN %s AND %s
				   AND ( %s = '' OR type = %s )",
				DbTables::transactions(),
				$start,
				$end,
				$type_filter,
				$type_filter
			)
		);
	}

	/**
	 * What a person reads for a ledger row's description.
	 *
	 * Offline payments store a fixed English string with the raw method slug
	 * ("Paid at the desk (card_terminal)", PayAtDoor), so an Italian Front
	 * Desk card read "Paid at the desk (card_terminal)" (Yoga Kinesi-k demo,
	 * 2026-10-24). The stored string stays as it is, language-neutral and
	 * the same for old rows; this renders it in the site language with the
	 * method's own name. Any other description passes through unchanged.
	 */
	public static function display_description( string $type, string $description ): string {
		// A season registration fee (rule 239): "Registration fee 2026/27 (cash)".
		if ( 'registration_fee' === $type ) {
			if ( ! preg_match( '/^Registration fee (\S+) \(([a-z0-9_]+)\)$/', $description, $m ) ) {
				return $description;
			}
			$how = 'stripe' === $m[2] ? __( 'paid online', 'gather-grove-booking' ) : PayAtDoor::method_label( $m[2] );
			/* translators: 1: the season, e.g. "2026/27"; 2: how it was paid, e.g. "Cash" or "paid online" */
			return sprintf( __( 'Registration fee %1$s (%2$s)', 'gather-grove-booking' ), $m[1], $how );
		}

		if ( 'offline_payment' !== $type ) {
			return $description;
		}

		if ( 'Deposit balance settled offline' === $description ) {
			return __( 'Deposit balance settled offline', 'gather-grove-booking' );
		}

		if ( ! preg_match( '/^Paid (at the desk|at the door|off-platform) \(([a-z0-9_]+)\)$/', $description, $m ) ) {
			return $description;
		}

		$method = PayAtDoor::method_label( $m[2] );
		switch ( $m[1] ) {
			case 'at the desk':
				/* translators: %s: how the client paid, e.g. "Cash" or "Card terminal" */
				return sprintf( __( 'Paid at the desk (%s)', 'gather-grove-booking' ), $method );
			case 'at the door':
				/* translators: %s: how the client paid, e.g. "Cash" or "Card terminal" */
				return sprintf( __( 'Paid at the door (%s)', 'gather-grove-booking' ), $method );
		}
		/* translators: %s: how the client paid, e.g. "Venmo" or "Zelle" */
		return sprintf( __( 'Paid off-platform (%s)', 'gather-grove-booking' ), $method );
	}

	/**
	 * Every transaction type a studio can filter the Reports transaction log
	 * by, with its label — the ONE list behind that filter. Every entry of
	 * REVENUE_TYPES is here (RevenueTypeLabelsTest pins it), followed by the
	 * non-revenue rows worth looking up on their own.
	 *
	 * @return array<string, string> type => label (sentence case, catalog §9.6).
	 */
	public static function type_labels(): array {
		$revenue = [
			'purchase'            => __( 'Class pack purchases', 'gather-grove-booking' ),
			'membership'          => __( 'Memberships', 'gather-grove-booking' ),
			'membership_renewal'  => __( 'Membership renewals', 'gather-grove-booking' ),
			'pay_ahead'           => __( 'Memberships paid ahead', 'gather-grove-booking' ),
			'plan_installment'    => __( 'Payment plan installments', 'gather-grove-booking' ),
			'booking_payment'     => __( 'Drop-in payments', 'gather-grove-booking' ),
			'invoice_payment'     => __( 'Invoice payments', 'gather-grove-booking' ),
			'enrollment_purchase' => __( 'Course enrollments', 'gather-grove-booking' ),
			'gift_card_purchase'  => __( 'Gift card purchases', 'gather-grove-booking' ),
			'offline_payment'     => __( 'Paid at the desk', 'gather-grove-booking' ),
			// Late fees sent as their own invoice (tuition billing step 5,
			// booking#379) — revenue once that lands; labelled here first so
			// the merge needs no second list.
			'late_fee_payment'    => __( 'Late fee invoices paid', 'gather-grove-booking' ),
			'balance_payment'     => __( 'Pack balances paid online', 'gather-grove-booking' ),
			'registration_fee'    => __( 'Registration fees', 'gather-grove-booking' ),
		];

		// A revenue type added to REVENUE_TYPES without a label still shows,
		// under its own name, rather than silently missing from the filter.
		foreach ( self::REVENUE_TYPES as $type ) {
			if ( ! isset( $revenue[ $type ] ) ) {
				$revenue[ $type ] = ucfirst( str_replace( '_', ' ', $type ) );
			}
		}

		// Every other type the ledger stores (TransactionService::log() call
		// sites; RevenueTypeLabelsTest scans them), so no row ever shows a slug.
		return $revenue + [
			'late_fee'           => __( 'Late fees', 'gather-grove-booking' ),
			'cancellation'       => __( 'Cancellations', 'gather-grove-booking' ),
			'uncancelled'        => __( 'Cancellations undone', 'gather-grove-booking' ),
			'refund'             => __( 'Refunds', 'gather-grove-booking' ),
			'dispute'            => __( 'Chargebacks', 'gather-grove-booking' ),
			'dispute_fee'        => __( 'Chargeback fees', 'gather-grove-booking' ),
			'enrollment_refund'  => __( 'Course enrollment refunds', 'gather-grove-booking' ),
			'promo_discount'     => __( 'Promo discounts', 'gather-grove-booking' ),
			'free'               => __( 'Free / comp', 'gather-grove-booking' ),
			'comp'               => __( 'Comped packages', 'gather-grove-booking' ),
			'credit'             => __( 'Studio credit', 'gather-grove-booking' ),
			'package_adjustment' => __( 'Package adjustments', 'gather-grove-booking' ),
			'migration'          => __( 'Imported history', 'gather-grove-booking' ),
			'beta_grandfather'   => __( 'Early-access grants', 'gather-grove-booking' ),
		];
	}

	/**
	 * A ledger row's status as people read it: "Completed", "Refunded"…
	 * Unknown statuses fall back to their own name, capitalised.
	 */
	public static function status_label( string $status ): string {
		$labels = [
			'completed' => __( 'Completed', 'gather-grove-booking' ),
			'pending'   => __( 'Pending', 'gather-grove-booking' ),
			'waived'    => __( 'Waived', 'gather-grove-booking' ),
			'failed'    => __( 'Failed', 'gather-grove-booking' ),
			'refunded'  => __( 'Refunded', 'gather-grove-booking' ),
			'cancelled' => __( 'Cancelled', 'gather-grove-booking' ),
		];

		return $labels[ $status ] ?? ucfirst( str_replace( '_', ' ', $status ) );
	}
}
