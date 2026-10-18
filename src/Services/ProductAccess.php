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

use GatherGrove\Booking\Models\DbTables;

final class ProductAccess {

	/** Control-channel hook: a product was purchased (ADR 0006 #1). */
	public const HOOK_PURCHASED = 'gather_grove/product_purchased';

	/** Control-channel hook: a product was refunded (ADR 0006 #3). */
	public const HOOK_REFUNDED = 'gather_grove/product_refunded';

	/** access_matrix JSON contract version (data-model.md §3.1). */
	public const MATRIX_VERSION = 1;

	/**
	 * Course-access meta on a `ggrove_package` (ADR 0006 #2). A package that grants
	 * course access carries these so its purchase enrolls the buyer in Courses.
	 */
	public const META_COURSE_IDS  = 'gg_package_course_ids';
	public const META_COURSE_TIER = 'gg_package_course_access_tier';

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
	 * {@see self::fire_refunded()} for one `gg_client_packages` row whose
	 * access ended with no card refund behind it — a full cash / comp / free /
	 * credit refund, or staff's Expire (rule 212). A card refund still fires
	 * from the charge.refunded webhook; calling this as well would end access
	 * twice. Until the single end_access path (audit phase B2) exists.
	 *
	 * `reason` ('refunded' | 'expired') and `client_package_id` ride in the
	 * matrix filter's context only; listeners get the usual
	 * (member, product, matrix) and Courses revokes the same way for both.
	 *
	 * @param object $cp            The row (client_id, package_id, id).
	 * @param string $reason        'refunded' | 'expired'.
	 * @param float  $refund_amount What went back (0 for an expiry).
	 */
	public static function fire_refunded_for_row( object $cp, string $reason, float $refund_amount = 0.0 ): void {
		$package_id = (int) ( $cp->package_id ?? 0 );
		if ( $package_id <= 0 ) {
			return;
		}

		self::fire_refunded(
			self::resolve_member_id( (int) ( $cp->client_id ?? 0 ) ),
			$package_id,
			'membership' === (string) get_post_meta( $package_id, 'gg_package_type', true ) ? 'membership' : 'package',
			[
				'refund_amount'     => $refund_amount,
				'reason'            => $reason,
				'client_package_id' => (int) ( $cp->id ?? 0 ),
			]
		);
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
	 * Resolve a Courses course id to the published `ggrove_package` that grants it
	 * (course-specific id match, or any `library_full` package), or 0 when no
	 * package sells access to it. Used by the `enroll_url` seam (ADR 0006 #4).
	 *
	 * Library-full packages win only when no course-specific package exists, so
	 * a dedicated single-course offer is preferred over the all-access bundle.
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

	/**
	 * Find the buyer Member id for a refunded charge whose product is a
	 * package/membership (not a session booking). Looks up the
	 * `gg_client_packages` row by Stripe payment-intent/transaction id and
	 * returns `[ member_id, package_id, product_type ]`, or null when the
	 * charge isn't a known product purchase.
	 *
	 * @return array{0:int,1:int,2:string}|null
	 */
	public static function resolve_refunded_product( string $payment_intent_id ): ?array {
		if ( '' === $payment_intent_id ) {
			return null;
		}

		global $wpdb;
		$table = DbTables::client_packages();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT client_id, package_id FROM %i
			 WHERE transaction_id = %s OR stripe_subscription_id = %s
			 ORDER BY id DESC LIMIT 1",
			$table,
			$payment_intent_id,
			$payment_intent_id
		) );

		if ( null === $row ) {
			return null;
		}

		$member_id = self::resolve_member_id( (int) $row->client_id );
		if ( $member_id <= 0 ) {
			return null;
		}

		$pkg_type     = (string) get_post_meta( (int) $row->package_id, 'gg_package_type', true );
		$product_type = 'membership' === $pkg_type ? 'membership' : 'package';

		return [ $member_id, (int) $row->package_id, $product_type ];
	}
}
