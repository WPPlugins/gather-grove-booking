<?php
/**
 * ProductAccess — the Booking↔Courses (and ↔Communities) commerce control
 * channel.
 *
 * Two responsibilities, both additive and backward-compatible:
 *
 *  1. **Assemble the frozen `access_matrix` JSON** (data-model.md §3.1) from a
 *     Booking product's configuration. Until the v2.0 `wp_gg_products` table
 *     lands, the matrix is built on the fly from package / membership meta; the
 *     JSON *shape* is the contract consumers depend on, never the storage.
 *
 *  2. **Fire the domain hooks** `gather_grove/product_purchased` and
 *     `gather_grove/product_refunded` (ADR 0006 #1/#3). These are the
 *     *control channel* — distinct from {@see ActivityEmitter::product_purchased}
 *     which is the *timeline* feed. Courses' `PurchaseListener` /
 *     `RefundListener` subscribe to these to enroll / revoke; they are inert
 *     until these hooks fire, so Booking ships the seam and Courses subscribes —
 *     no Courses→Booking coupling (the §3.5 attendance-bridge discipline).
 *
 * Identity contract: `$member_id` is the WP user id of the buyer
 * (`member_id === wp_user_id === gg_clients.id`'s linked user, ADR 0003 §1).
 * A non-positive member id is a no-op — guest purchases with no resolvable
 * Member can't be enrolled, matching the activity stream's silent-drop rule.
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\Logger;

final class ProductAccess {

	/** Control-channel hook: a product was purchased (ADR 0006 #1). */
	public const HOOK_PURCHASED = 'gather_grove/product_purchased';

	/**
	 * Control-channel hook: a product was refunded (ADR 0006 #3).
	 *
	 * Deprecated in favour of {@see self::HOOK_ACCESS_ENDED} (access & money
	 * spec §3.3), which names the purchase. Fired from {@see self::end_access()}
	 * only — and, through the spec's B3 step, for every reason it fired before
	 * 1.249.0 (refund, expiry, cancel, lapse, plan default), so Courses keeps
	 * revoking until it subscribes to access_ended.
	 */
	public const HOOK_REFUNDED = 'gather_grove/product_refunded';

	/**
	 * Suite event: access to one purchase ended (access & money spec §3.3,
	 * rule 213). `( int $member_id, array $access )`; listeners key on
	 * `$access['client_package_id']`. Fired by {@see self::end_access()} and
	 * nothing else.
	 */
	public const HOOK_ACCESS_ENDED = 'gather_grove/product/access_ended';

	/** Why access ended — the `reason` values of end_access() (spec §3.2). */
	public const END_REASONS = [ 'refunded', 'disputed', 'cancelled', 'lapsed', 'defaulted', 'expired', 'checkout_expired' ];

	/** Statuses that mean a row's access has already ended. */
	public const ENDED_STATUSES = [ 'cancelled', 'refunded', 'expired' ];

	/**
	 * Transient prefix that silences NotificationService's per-booking
	 * cancellation email (the literal NotificationService reads).
	 */
	public const SUPPRESS_CANCEL_PREFIX = 'gather_grove_suppress_cancel_';

	/** access_matrix JSON contract version (data-model.md §3.1). */
	public const MATRIX_VERSION = 1;

	/**
	 * Course-access meta on a `ggrove_package` (ADR 0006 #2). A package that grants
	 * course access carries these so its purchase enrolls the buyer in Courses.
	 */
	public const META_COURSE_IDS  = 'gg_package_course_ids';
	public const META_COURSE_TIER = 'gg_package_course_access_tier';

	/**
	 * Which course pages SELL a `ggrove_package` (rule 235): a JSON int list,
	 * the same encoding as {@see self::META_COURSE_IDS}. Unset / empty = the
	 * package is offered on every course it grants (the behaviour before the
	 * meta existed). Set = it is offered as a buying option / enroll target
	 * only on these courses. It never narrows ACCESS: a buyer still gets every
	 * course in `gg_package_course_ids`. Read through
	 * {@see self::sale_course_ids()} / {@see self::packages_selling_course()}.
	 */
	public const META_COURSE_SALE_IDS = 'gg_package_course_sale_ids';

	/**
	 * Cohort-seat meta on a `ggrove_package`: the Courses cohort the buyer is
	 * placed in on purchase ("Place buyer in cohort"). Rides the matrix as
	 * `cohorts.auto_enroll_cohort_id` (data-model.md §3.1). Meaningful only with
	 * tier `single` and a cohort whose course the package grants.
	 */
	public const META_COHORT_ID = 'gg_package_cohort_id';

	/**
	 * Fire the `product_purchased` domain hook for a settled purchase.
	 *
	 * Call this ALONGSIDE the existing {@see ActivityEmitter::product_purchased}
	 * at every purchase site. No-op when no resolvable Member is on the row.
	 *
	 * @param int    $member_id    WP user id of the buyer.
	 * @param int    $product_id   The package / membership / enrollment id.
	 * @param string $product_type 'package' | 'membership' | 'enrollment'.
	 * @param array  $extra        Optional context forwarded to the matrix
	 *                             assembler + the matrix filter.
	 */
	public static function fire_purchased( int $member_id, int $product_id, string $product_type, array $extra = [] ): void {
		if ( $member_id <= 0 ) {
			return;
		}
		do_action(
			self::HOOK_PURCHASED,
			$member_id,
			$product_id,
			self::assemble_matrix( $product_type, $product_id, $extra )
		);
	}

	/**
	 * Fire the `product_refunded` domain hook for a refunded purchase.
	 *
	 * @param int    $member_id    WP user id of the buyer.
	 * @param int    $product_id   The package / membership / enrollment id.
	 * @param string $product_type 'package' | 'membership' | 'enrollment'.
	 * @param array  $extra        Optional context (e.g. refund amount).
	 */
	public static function fire_refunded( int $member_id, int $product_id, string $product_type, array $extra = [] ): void {
		if ( $member_id <= 0 ) {
			return;
		}
		do_action(
			self::HOOK_REFUNDED,
			$member_id,
			$product_id,
			self::assemble_matrix( $product_type, $product_id, $extra )
		);
	}

	/**
	 * Ends the access one purchase grants — the ONE path for every way access
	 * ends (access & money spec §3.2, rule 213): a refund, a lost dispute, an
	 * immediate cancel, a lapse, a defaulted plan, an expiry, a checkout that
	 * never paid.
	 *
	 * In order: writes the status (`refunded` / `cancelled` / `expired`, with
	 * `cancelled_at` or `expires_at`, and `plan_status = defaulted` for a
	 * plan), releases promo holds, cancels the purchase's future bookings
	 * (not on an expiry: those were paid for with credits already used),
	 * fires {@see self::HOOK_ACCESS_ENDED}, then the legacy hooks in the order
	 * each path fired them before 1.249.0 (`gather_grove_membership_cancelled`
	 * / `_checkout_expired`, `gather_grove/product_refunded`,
	 * `gather_grove_plan_defaulted`), then `membership.ended` on the activity
	 * stream for a membership or plan.
	 *
	 * Idempotent: the status write is a claim — only a row that has not ended
	 * ({@see self::ENDED_STATUSES}) moves, and a row that has returns false
	 * with nothing fired. An `exhausted` pack has NOT ended: a used-up pack
	 * keeps its courses until something ends it.
	 *
	 * @param object               $client_package The gg_client_packages row (re-read here).
	 * @param string               $reason         One of {@see self::END_REASONS}.
	 * @param array<string, mixed> $context {
	 *     @type string $source              admin|desk|portal|webhook|sweep|dispute.
	 *     @type bool   $is_full             reason refunded: false = a part refund
	 *                                       with staff's "End their access too"
	 *                                       (status `cancelled`, not `refunded`).
	 *     @type float  $refund_amount       What went back, in currency units.
	 *     @type string $currency            ISO code of the refund.
	 *     @type string $cancellation_reason reason cancelled: stored on the row.
	 *     @type string $subscription_id     Rides the legacy matrix context.
	 *     @type string $charge_id           Rides the legacy matrix context.
	 * }
	 * @return bool True when this call ended the access.
	 */
	public static function end_access( object $client_package, string $reason, array $context = [] ): bool {
		global $wpdb;

		$id = (int) ( $client_package->id ?? 0 );
		$cp = $id > 0
			? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', DbTables::client_packages(), $id ) )
			: null;
		if ( ! $cp ) {
			return false;
		}
		if ( ! in_array( $reason, self::END_REASONS, true ) ) {
			$reason = 'cancelled';
		}

		$status = match ( $reason ) {
			'refunded' => false === ( $context['is_full'] ?? true ) ? 'cancelled' : 'refunded',
			'disputed' => 'refunded',
			'expired'  => 'expired',
			default    => 'cancelled',
		};

		// The claim: only the call that moves the row out of a live status
		// ends anything.
		$moved = (int) $wpdb->query( $wpdb->prepare(
			"UPDATE %i SET status = %s WHERE id = %d AND status NOT IN ( 'cancelled', 'refunded', 'expired' )",
			DbTables::client_packages(),
			$status,
			$id
		) );
		if ( 1 !== $moved ) {
			return false;
		}

		$now    = current_time( 'mysql', true );
		$update = 'expired' === $status ? [ 'expires_at' => $now ] : [ 'cancelled_at' => $now ];
		if ( 'defaulted' === $reason ) {
			$update['plan_status'] = 'defaulted';
		}
		if ( 'cancelled' === $reason && '' !== (string) ( $context['cancellation_reason'] ?? '' ) ) {
			$update['cancellation_reason'] = (string) $context['cancellation_reason'];
		}
		$wpdb->update( DbTables::client_packages(), $update, [ 'id' => $id ] );

		$package_id   = (int) $cp->package_id;
		$legacy_type  = 'membership' === (string) get_post_meta( $package_id, 'gg_package_type', true ) ? 'membership' : 'package';
		$is_plan      = '' !== (string) ( $cp->plan_status ?? '' ) && 'none' !== (string) ( $cp->plan_status ?? 'none' );
		$product_type = $is_plan ? 'payment_plan' : $legacy_type;
		$source       = (string) ( $context['source'] ?? '' );

		// Ended before its invoice was paid: a code held on it goes back
		// (promo holds). A no-op once the code has been redeemed.
		PromoCodeService::release_held_for_package( $id );

		// One membership, one email (rule 157's shape): a membership or plan
		// sends its own membership-level notice, so the per-booking mails are
		// silenced. A pack has none, so each cancelled booking says so itself.
		//
		// Not on an expiry: classes already booked with a pack were paid for
		// with its credits before it closed, and stay booked — as they do
		// when a pack runs out of time on its own.
		if ( 'expired' !== $reason ) {
			if ( 'package' === $product_type ) {
				$why = __( 'Package refunded.', 'gather-grove-booking' );
			} elseif ( 'cancelled' === $reason ) {
				$why = (string) ( $context['cancellation_reason'] ?? '' ); // '' = "Membership cancelled."
			} else {
				$why = __( 'Membership ended.', 'gather-grove-booking' );
			}
			self::cancel_future_bookings( $id, $why, 'package' === $product_type );
		}

		$member_id = ActivityEmitter::membership_member_id( $cp );
		$payer     = ActivityEmitter::payer_context( $cp );
		$currency  = strtoupper( (string) ( $context['currency'] ?? '' ) );
		if ( '' === $currency ) {
			$currency = strtoupper( (string) ( $cp->currency ?? '' ) );
		}
		if ( '' === $currency ) {
			$currency = strtoupper( (string) SettingsManager::get( 'general.currency', 'USD' ) );
		}
		$refund     = in_array( $reason, [ 'refunded', 'disputed' ], true ) ? (float) ( $context['refund_amount'] ?? 0 ) : 0.0;
		$legacy_why = match ( $reason ) {
			'cancelled'                  => 'membership_cancelled',
			'lapsed', 'checkout_expired' => 'subscription_cancelled',
			'defaulted'                  => 'plan_defaulted',
			default                      => $reason,
		};
		$subscription = (string) ( $context['subscription_id'] ?? ( $cp->stripe_subscription_id ?? '' ) );
		$matrix_ctx   = [
			'reason'            => $legacy_why,
			'client_package_id' => $id,
		];
		if ( in_array( $reason, [ 'refunded', 'disputed', 'expired' ], true ) ) {
			$matrix_ctx['refund_amount'] = $refund;
		}
		if ( '' !== $subscription ) {
			$matrix_ctx['subscription_id'] = $subscription;
		}
		if ( '' !== (string) ( $context['charge_id'] ?? '' ) ) {
			$matrix_ctx['charge_id'] = (string) $context['charge_id'];
		}
		// One matrix for both hooks, assembled the way each path did before
		// 1.249.0 (a plan default as a package, a lapse as a membership).
		$matrix = self::assemble_matrix(
			match ( $reason ) {
				'defaulted'                  => 'package',
				'lapsed', 'checkout_expired' => 'membership',
				default                      => $legacy_type,
			},
			$package_id,
			$matrix_ctx
		);

		/**
		 * Access to one purchase ended (access & money spec §3.3).
		 *
		 * @param int   $member_id ActivityEmitter::membership_member_id() — the
		 *                         holder, or the payer of a login-less
		 *                         dependent; 0 for a legacy row with no user.
		 * @param array $access    { client_package_id, product_id, product_type,
		 *                         reason, member_client_id, payer_user_id,
		 *                         refund_amount_cents, currency, matrix, source }.
		 */
		do_action( self::HOOK_ACCESS_ENDED, $member_id, [
			'client_package_id'   => $id,
			'product_id'          => $package_id,
			'product_type'        => $product_type,
			'reason'              => $reason,
			'member_client_id'    => (int) $payer['member_client_id'],
			'payer_user_id'       => (int) $payer['payer_user_id'],
			'refund_amount_cents' => (int) round( $refund * 100 ),
			'currency'            => $currency,
			'matrix'              => $matrix,
			'source'              => $source,
		] );

		// The legacy hooks, in the order each path fired them before 1.249.0.
		// The notification listeners take a WP user id; a legacy row's
		// client_id is a gg_clients.id, used raw only when no user resolves
		// (lifecycle audit, Finding D).
		$notify_user_id = ActivityEmitter::resolve_user_id_from_client_id( (int) $cp->client_id );
		if ( $notify_user_id <= 0 ) {
			$notify_user_id = (int) $cp->client_id;
		}
		if ( 'checkout_expired' === $reason ) {
			do_action( 'gather_grove_membership_checkout_expired', $id, $notify_user_id );
		} elseif ( in_array( $reason, [ 'cancelled', 'lapsed' ], true ) ) {
			do_action( 'gather_grove_membership_cancelled', $id, $notify_user_id );
		}

		// Deprecated control channel (Courses' RefundListener until spec B3),
		// with its old guard: a member id of 0 is never handed on.
		$legacy_member = self::resolve_member_id( (int) $cp->client_id );
		if ( $legacy_member > 0 ) {
			do_action( self::HOOK_REFUNDED, $legacy_member, $package_id, $matrix );
		}

		if ( 'defaulted' === $reason ) {
			do_action( 'gather_grove_plan_defaulted', $id );
		}

		if ( 'package' !== $product_type ) {
			ActivityEmitter::membership_ended( $member_id, $package_id, array_merge( [
				'product_type'      => $product_type,
				'client_package_id' => $id,
				'reason'            => $reason,
				'ended_at'          => gmdate( 'c', (int) strtotime( $now . ' UTC' ) ),
				'source'            => $source,
			], $payer ) );
		}

		Logger::info( 'ProductAccess: access ended', [
			'client_package_id' => $id,
			'reason'            => $reason,
			'source'            => $source,
			'member_id'         => $member_id,
		] );

		return true;
	}

	/**
	 * Cancels every future confirmed booking made with one purchase, each
	 * through BookingService::cancel_booking() — the one cancellation core
	 * (seats incl. guests, waitlist promotion, invoice void, promo return,
	 * activity). Lives here, not in PackageService (which delegates), so
	 *
	 * @param int    $client_package_id Row ID in gg_client_packages.
	 * @param string $reason            Cancellation reason.
	 * @param bool   $notify_bookings   Send the per-booking cancellation email
	 *                                  for each released seat (default false).
	 */
	public static function cancel_future_bookings( int $client_package_id, string $reason = '', bool $notify_bookings = false ): void {
		global $wpdb;

		$bookings = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT b.id, b.session_id
				 FROM %i b
				 INNER JOIN %i s ON b.session_id = s.id
				 WHERE b.client_package_id = %d
				   AND b.status = 'confirmed'
				   AND s.start_datetime > UTC_TIMESTAMP()",
				DbTables::bookings(),
				DbTables::sessions(),
				$client_package_id
			)
		);

		if ( empty( $bookings ) ) {
			return;
		}

		$cancel_reason   = '' !== $reason ? $reason : __( 'Membership cancelled.', 'gather-grove-booking' );
		$booking_service = new BookingService();

		foreach ( $bookings as $booking ) {
			$booking_id = (int) $booking->id;

			// Rule 53: installed BEFORE the core fires
			// gather_grove_booking_cancelled, and consumed by the handler.
			if ( ! $notify_bookings ) {
				set_transient( self::SUPPRESS_CANCEL_PREFIX . $booking_id, true, 60 );
			}

			$ok = $booking_service->cancel_booking( $booking_id, $cancel_reason, get_current_user_id() );

			if ( ! $ok ) {
				delete_transient( self::SUPPRESS_CANCEL_PREFIX . $booking_id );
				Logger::error( 'Access ended: a future booking could not be cancelled', [
					'client_package_id' => $client_package_id,
					'booking_id'        => $booking_id,
					'session_id'        => (int) $booking->session_id,
				] );
			}
		}
	}

	/**
	 * Assemble the frozen access_matrix (data-model.md §3.1) for a Booking
	 * product. The `sessions` slice comes from package/membership meta; the
	 * `courses` slice from the course-access meta (ADR 0006 #2); the `cohorts`
	 * slice from the cohort-seat meta ({@see self::cohort_slice()}). Slices are
	 * omitted (not emitted empty) when the product doesn't grant that resource.
	 *
	 * @param string $product_type 'package' | 'membership' | 'enrollment'.
	 * @param int    $product_id   Package post id (or enrollment class id).
	 * @param array  $extra        Optional caller context.
	 * @return array The versioned access_matrix.
	 */
	public static function assemble_matrix( string $product_type, int $product_id, array $extra = [] ): array {
		$matrix = [ 'version' => self::MATRIX_VERSION ];

		if ( 'package' === $product_type || 'membership' === $product_type ) {
			$sessions = self::sessions_slice( $product_id, $product_type );
			if ( null !== $sessions ) {
				$matrix['sessions'] = $sessions;
			}

			$courses = self::course_slice( $product_id );
			if ( null !== $courses ) {
				$matrix['courses'] = $courses;
			}

			$cohort = self::cohort_slice( $product_id, $courses );
			if ( null !== $cohort ) {
				$matrix['cohorts'] = [ 'auto_enroll_cohort_id' => $cohort['auto_enroll_cohort_id'] ];

				// Courses' PurchaseListener applies the `courses` slice first and
				// its enroll() is idempotent per (member, course), so a course that
				// is ALSO named by the cohort would land as a self-paced row and the
				// cohort seat would be a no-op. The cohort grants its own course, so
				// that course rides the cohort slice only; any other courses on the
				// package keep riding the courses slice.
				$remaining = array_values( array_diff( $matrix['courses']['include_course_ids'], [ $cohort['course_id'] ] ) );
				if ( [] === $remaining ) {
					unset( $matrix['courses'] );
				} else {
					$matrix['courses']['include_course_ids'] = $remaining;
				}
			}
		}

		// 'enrollment' (Booking's own enrollment-mode class) grants no
		// cross-plugin resource today — it books concrete sessions directly —
		// so it carries only the version. A future Courses-linked enrollment
		// class can add its slice via the filter below.

		/**
		 * Filter the assembled access_matrix before it rides a domain hook.
		 * The seam for studios / future product types to inject slices without
		 * touching this assembler.
		 *
		 * @param array  $matrix       The versioned access_matrix.
		 * @param string $product_type Product type.
		 * @param int    $product_id   Product id.
		 * @param array  $extra        Caller context.
		 */
		return (array) apply_filters( 'gather_grove/booking/access_matrix', $matrix, $product_type, $product_id, $extra );
	}

	/**
	 * Build the `sessions` slice from a package's meta, or null when the
	 * package doesn't meaningfully grant session credits.
	 *
	 * @return array{credits:?int,expires_after_days?:int}|null
	 */
	private static function sessions_slice( int $package_id, string $product_type ): ?array {
		if ( 'membership' === $product_type ) {
			$allowance_mode = (string) get_post_meta( $package_id, 'gg_package_membership_sessions', true );
			$credits        = 'allowance' === $allowance_mode
				? absint( get_post_meta( $package_id, 'gg_package_monthly_allowance', true ) )
				: null; // 'unlimited'
			$slice = [ 'credits' => $credits > 0 ? $credits : ( null === $credits ? null : 0 ) ];
		} else {
			$raw     = get_post_meta( $package_id, 'gg_package_sessions', true );
			$credits = ( '' === $raw || null === $raw ) ? null : (int) $raw; // null = unlimited
			$slice   = [ 'credits' => $credits ];
		}

		$validity = absint( get_post_meta( $package_id, 'gg_package_validity_days', true ) );
		if ( $validity > 0 ) {
			$slice['expires_after_days'] = $validity;
		}

		return $slice;
	}

	/**
	 * Build the `courses` slice from a package's course-access meta (ADR 0006
	 * #2), or null when the package grants no course access.
	 *
	 * @return array{access_tier:string,include_course_ids:int[]}|null
	 */
	public static function course_slice( int $package_id ): ?array {
		$tier = (string) get_post_meta( $package_id, self::META_COURSE_TIER, true );

		if ( 'library_full' === $tier ) {
			return [
				'access_tier'        => 'library_full',
				'include_course_ids' => [],
			];
		}

		if ( 'single' === $tier ) {
			$course_ids = self::decode_course_ids( get_post_meta( $package_id, self::META_COURSE_IDS, true ) );
			if ( empty( $course_ids ) ) {
				return null; // tier set but no courses chosen — grants nothing.
			}
			return [
				'access_tier'        => 'single',
				'include_course_ids' => $course_ids,
			];
		}

		return null; // 'none' / unset — no course access.
	}

	/**
	 * Build the `cohorts` slice from a package's cohort-seat meta, or null when
	 * the package places nobody in a cohort. Validation fails OPEN on course
	 * access: a cohort that no longer exists, belongs to a course the package
	 * doesn't grant, or sits on an all-access / no-course package is dropped and
	 * the courses slice stands as it was.
	 *
	 * The returned `course_id` is the cohort's course, for the assembler to
	 * reconcile the two slices; it never rides the matrix itself.
	 *
	 * @param array{access_tier:string,include_course_ids:int[]}|null $courses The package's courses slice.
	 * @return array{auto_enroll_cohort_id:int,course_id:int}|null
	 */
	public static function cohort_slice( int $package_id, ?array $courses ): ?array {
		if ( null === $courses || 'single' !== $courses['access_tier'] ) {
			return null;
		}

		$cohort_id = absint( get_post_meta( $package_id, self::META_COHORT_ID, true ) );
		if ( $cohort_id <= 0 ) {
			return null;
		}

		$course_id = self::cohort_course_id( $cohort_id );
		if ( $course_id <= 0 || ! in_array( $course_id, $courses['include_course_ids'], true ) ) {
			return null; // unknown cohort, Courses absent, or a cohort of some other course.
		}

		return [
			'auto_enroll_cohort_id' => $cohort_id,
			'course_id'             => $course_id,
		];
	}

	/**
	 * The course a Courses cohort belongs to, or 0 when the cohort (or the
	 * Courses cohorts table) doesn't exist. A guarded read of the Courses-owned
	 * table (data-model §6.1) — Booking never calls a Courses class.
	 */
	public static function cohort_course_id( int $cohort_id ): int {
		if ( $cohort_id <= 0 ) {
			return 0;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'gg_courses_cohorts';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- cross-plugin table existence probe.
		if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Courses-owned table read (data-model §6.1).
		return absint( $wpdb->get_var( $wpdb->prepare( 'SELECT course_id FROM %i WHERE id = %d LIMIT 1', $table, $cohort_id ) ) ); // %i-parity: dynamic (Courses-owned table built from the prefix)
	}

	/**
	 * Every published `ggrove_package` that grants a course: course-specific
	 * packages first, then the all-access (`library_full`) ones, each group in
	 * the order find_package_granting_course() walks them — so the first id
	 * is always the package that method answers.
	 *
	 * @return list<int>
	 */
	public static function packages_granting_course( int $course_id ): array {
		if ( $course_id <= 0 ) {
			return [];
		}

		$packages = get_posts( [
			'post_type'      => 'ggrove_package',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'meta_query'     => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				[
					'key'     => self::META_COURSE_TIER,
					'value'   => [ 'single', 'library_full' ],
					'compare' => 'IN',
				],
			],
		] );

		$single  = [];
		$library = [];
		foreach ( $packages as $pid ) {
			$slice = self::course_slice( (int) $pid );
			if ( null === $slice ) {
				continue;
			}
			if ( 'library_full' === $slice['access_tier'] ) {
				$library[] = (int) $pid;
			} elseif ( in_array( $course_id, $slice['include_course_ids'], true ) ) {
				$single[] = (int) $pid;
			}
		}

		return array_merge( $single, $library );
	}

	/**
	 * The courses a package is offered on (sold from), or [] when it is
	 * offered on every course it grants (rule 235).
	 *
	 * For a "Specific courses" package the stored list is read against the
	 * courses it grants: an id it no longer grants is ignored, and when
	 * nothing is left the restriction falls away (offered everywhere) rather
	 * than hiding the package from every course page. An all-access package
	 * keeps the stored list as is: set on one, it is offered only on those
	 * courses; unset, everywhere, as before.
	 *
	 * @return list<int>
	 */
	public static function sale_course_ids( int $package_id ): array {
		$stored = self::decode_course_ids( get_post_meta( $package_id, self::META_COURSE_SALE_IDS, true ) );
		if ( [] === $stored ) {
			return [];
		}

		$slice = self::course_slice( $package_id );
		if ( null === $slice ) {
			return [];
		}
		if ( 'library_full' === $slice['access_tier'] ) {
			return array_values( array_unique( $stored ) );
		}

		return array_values( array_unique( array_intersect( $stored, $slice['include_course_ids'] ) ) );
	}

	/**
	 * Whether a package is offered on this course's page (rule 235). Says
	 * nothing about access — pair it with a package that grants the course.
	 */
	public static function is_offered_on_course( int $package_id, int $course_id ): bool {
		$sale = self::sale_course_ids( $package_id );
		return [] === $sale || in_array( $course_id, $sale, true );
	}

	/**
	 * The packages a course page sells (rule 235): {@see self::packages_granting_course()},
	 * same order, minus every package the studio offers only on other
	 * courses' pages. Everything that decides what a course page SELLS reads
	 * this (the enroll URL, the buying options, the review page's list, the
	 * code box); everything about who HAS the course keeps reading
	 * packages_granting_course() / find_package_granting_course().
	 *
	 * @return list<int>
	 */
	public static function packages_selling_course( int $course_id ): array {
		return array_values( array_filter(
			self::packages_granting_course( $course_id ),
			static fn ( int $package_id ): bool => self::is_offered_on_course( $package_id, $course_id )
		) );
	}

	/**
	 * Resolve a Courses course id to the published `ggrove_package` that grants it
	 * (course-specific id match, or any `library_full` package), or 0 when no
	 * package sells access to it. Used by the `enroll_url` seam (ADR 0006 #4).
	 *
	 * Library-full packages win only when no course-specific package exists, so
	 * a dedicated single-course offer is preferred over the all-access bundle.
	 *
	 * Deliberately NOT narrowed by where a package is offered (rule 235): it
	 * answers "does any package grant this course", which Courses reads to
	 * decide a course is free (ApplicationApprovalListener::is_free()). A
	 * course granted only by a bundle sold elsewhere is still not free.
	 */
	public static function find_package_granting_course( int $course_id ): int {
		if ( $course_id <= 0 ) {
			return 0;
		}

		// Coarse filter to course-granting packages by tier; the loop below does
		// the precise per-course match via course_slice() (avoids a fragile LIKE
		// against the JSON-int-encoded id list, e.g. `[999001]`).
		$packages = get_posts( [
			'post_type'      => 'ggrove_package',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'meta_query'     => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				[
					'key'     => self::META_COURSE_TIER,
					'value'   => [ 'single', 'library_full' ],
					'compare' => 'IN',
				],
			],
		] );

		$library_fallback = 0;
		foreach ( $packages as $pid ) {
			$slice = self::course_slice( (int) $pid );
			if ( null === $slice ) {
				continue; // stale ids on a 'none' package, etc.
			}
			if ( 'library_full' === $slice['access_tier'] ) {
				if ( 0 === $library_fallback ) {
					$library_fallback = (int) $pid;
				}
				continue;
			}
			if ( in_array( $course_id, $slice['include_course_ids'], true ) ) {
				return (int) $pid; // exact single-course match wins.
			}
		}

		return $library_fallback;
	}

	/**
	 * Decode the stored course-id list (JSON array of ints) defensively.
	 *
	 * @return int[]
	 */
	public static function decode_course_ids( mixed $value ): array {
		if ( is_array( $value ) ) {
			return array_values( array_filter( array_map( 'intval', $value ) ) );
		}
		if ( is_string( $value ) && '' !== $value ) {
			$decoded = json_decode( $value, true );
			if ( is_array( $decoded ) ) {
				return array_values( array_filter( array_map( 'intval', $decoded ) ) );
			}
		}
		return [];
	}

	/**
	 * Resolve a `gg_clients.id` to its linked WP user id (the Member id used by
	 * the domain hooks), or 0 when none — mirrors
	 * {@see ActivityEmitter::resolve_user_id_from_client_id} so both channels
	 * agree on identity.
	 */
	public static function resolve_member_id( ?int $client_id ): int {
		return ActivityEmitter::resolve_user_id_from_client_id( $client_id );
	}
}
