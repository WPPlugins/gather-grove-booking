<?php
/**
 * `booking.class` — a Booking class, as core's Promotable seam sees it.
 *
 * **Shape follows the class mode** (rule 177): an enrollment-mode class is a
 * `series` (one registration covers every session); a drop-in class is
 * `recurring` — people book ONE session at a time, so a promotion promotes
 * one chosen date. The occurrence key is the session id as a string, and
 * {@see get()} for a recurring class requires a valid occurrence OF THAT
 * CLASS. A class typed "Event" is still recurring when it is drop-in.
 *
 * **Facts.** Dates are UTC `Y-m-d H:i:s` straight from `gg_sessions`.
 * Series close = `EnrollmentService::enrollment_closes_at()` (the one source,
 * fixed in 1.207.0); a recurring occurrence's close =
 * `RegistrationWindow::closes_at( class, session start )`. Capacity 0 =
 * unlimited (null).
 *
 * **People.** Every user list maps a login-less dependent to the household
 * payer's WordPress user (`household_parent_id`), is deduped, and — for
 * audiences — drops users with no deliverable email. Guest-attendee rows
 * (a seat a buyer booked for someone else) are left out of audiences.
 * Demo rows never count.
 *
 * **Results (1.208.0, rule 178, core 0.68.0 `PromotableResults`).**
 * {@see registrations()} lists the bookings (drop-in: the occurrence) or
 * enrollments (series) created since a promotion launched — see
 * {@see ClassResults}. Booking lists rows; Pulse attributes them.
 *
 * Pulse never reads these tables (ADR 0012); it asks here.
 *
 * @package GatherGrove\Booking\Integrations\Promotable
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Integrations\Promotable;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\ClientService;
use GatherGrove\Booking\Services\EnrollmentService;
use GatherGrove\Booking\Services\RegistrationWindow;
use GatherGrove\Booking\Utilities\ClassPrice;
use GatherGrove\Booking\Utilities\CurrencyHelper;
use GatherGrove\Booking\Utilities\LabelHelper;
use GatherGrove\Core\Promotable\Promotable;
use GatherGrove\Core\Promotable\PromotableDiscounts;
use GatherGrove\Core\Promotable\PromotableItem;
use GatherGrove\Core\Promotable\PromotableResults;

final class ClassPromotable implements Promotable, PromotableResults {

	public const AUDIENCE_PREVIOUS_RUNS = 'booking.previous_runs';
	public const AUDIENCE_LAST_RUN      = 'booking.last_run';
	public const AUDIENCE_CATEGORY_YEAR = 'booking.category_year';
	public const AUDIENCE_LAPSED        = 'booking.lapsed';

	/** Days without attending before someone counts as lapsed. */
	public const LAPSED_DAYS = 90;

	/** How far back "this category in the last year" looks. */
	public const CATEGORY_YEAR_DAYS = 365;

	private const POST_TYPE = 'ggrove_class';
	private const TAX_CAT   = 'ggrove_class_category';
	private const TAX_TYPE  = 'ggrove_class_type';

	/** Most previous-run classes an audience looks at. */
	private const MAX_RELATED_CLASSES = 500;

	public function type(): string {
		return Registrar::TYPE;
	}

	public function label( int $count = 1 ): string {
		$word = 1 === $count ? LabelHelper::class_singular() : LabelHelper::class_plural();
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $word ) : strtolower( $word );
	}

	// ---------------------------------------------------------------------
	// Facts
	// ---------------------------------------------------------------------

	/**
	 * @return list<array{key:string, starts_at:string, label:string, seats_left:?int}>
	 */
	public function occurrences( int $id, int $limit = 20 ): array {
		if ( ! $this->is_class( $id ) || self::is_series( $id ) ) {
			return [];
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, start_datetime, capacity, seats_taken FROM %i
				 WHERE class_id = %d AND status = 'scheduled' AND start_datetime > UTC_TIMESTAMP() AND is_demo = 0
				 ORDER BY start_datetime ASC, id ASC
				 LIMIT %d",
				DbTables::sessions(),
				$id,
				max( 1, min( 200, $limit ) )
			)
		);

		$out = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$out[] = [
				'key'        => (string) (int) $row->id,
				'starts_at'  => (string) $row->start_datetime,
				'label'      => self::occurrence_label( (string) $row->start_datetime ),
				'seats_left' => self::seats_left( (int) $row->capacity, (int) $row->seats_taken ),
			];
		}
		return $out;
	}

	public function get( int $id, ?string $occurrence = null ): ?PromotableItem {
		if ( ! $this->is_class( $id ) ) {
			return null;
		}
		if ( self::is_series( $id ) ) {
			return $this->series_item( $id );
		}
		$session = $this->occurrence_row( $id, $occurrence );
		return null === $session ? null : $this->recurring_item( $id, $session );
	}

	/**
	 * @return list<PromotableItem>
	 */
	public function search( string $query = '', int $limit = 20 ): array {
		global $wpdb;

		$query = trim( $query );
		$like  = '%' . $wpdb->esc_like( $query ) . '%';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT s.class_id, MIN( s.start_datetime ) AS next_start
				 FROM %i s
				 INNER JOIN {$wpdb->posts} p ON p.ID = s.class_id
				 WHERE s.status = 'scheduled'
				   AND s.start_datetime > UTC_TIMESTAMP()
				   AND s.is_demo = 0
				   AND p.post_type = %s
				   AND p.post_status = 'publish'
				   AND ( %s = '' OR p.post_title LIKE %s )
				 GROUP BY s.class_id
				 ORDER BY next_start ASC
				 LIMIT %d",
				DbTables::sessions(),
				self::POST_TYPE,
				$query,
				$like,
				max( 1, min( 100, $limit ) )
			)
		);

		$out = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$class_id = (int) $row->class_id;
			if ( self::is_series( $class_id ) ) {
				$item = $this->get( $class_id );
			} else {
				$next = $this->occurrences( $class_id, 1 );
				$item = [] === $next ? null : $this->get( $class_id, $next[0]['key'] );
			}
			if ( null !== $item ) {
				$out[] = $item;
			}
		}
		return $out;
	}

	// ---------------------------------------------------------------------
	// Registrations
	// ---------------------------------------------------------------------

	public function is_registered( int $id, ?string $occurrence, int $user_id, string $email ): bool {
		if ( ! $this->is_class( $id ) ) {
			return false;
		}

		$email      = strtolower( trim( $email ) );
		$client_ids = [];

		foreach ( [ ClientService::find_by_user_id( $user_id ), '' !== $email ? ClientService::find_by_email( $email ) : 0 ] as $client_id ) {
			if ( $client_id > 0 ) {
				// Themselves + everyone they pay for / manage.
				$client_ids = array_merge( $client_ids, ClientService::manageable_client_ids( $client_id ) );
			}
		}
		$csv = self::csv( $client_ids );

		global $wpdb;

		if ( self::is_series( $id ) ) {
			if ( '' === $csv ) {
				return false;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			return (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i
					 WHERE class_id = %d AND status IN ( 'active', 'pending' ) AND FIND_IN_SET( client_id, %s )",
					DbTables::enrollments(),
					$id,
					$csv
				)
			) > 0;
		}

		$session = $this->occurrence_row( $id, $occurrence );
		if ( null === $session || ( '' === $csv && '' === $email ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				 WHERE session_id = %d
				   AND status IN ( 'confirmed', 'pending_approval', 'attended', 'no_show' )
				   AND ( ( %s <> '' AND FIND_IN_SET( client_id, %s ) )
				      OR ( %s <> '' AND LOWER( guest_email ) = %s ) )",
				DbTables::bookings(),
				(int) $session->id,
				$csv,
				$csv,
				$email,
				$email
			)
		) > 0;
	}

	/**
	 * @return list<int>
	 */
	public function registered_user_ids( int $id, ?string $occurrence ): array {
		if ( ! $this->is_class( $id ) ) {
			return [];
		}

		global $wpdb;

		if ( self::is_series( $id ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT COALESCE( c.user_id, p.user_id )
					 FROM %i e
					 INNER JOIN %i c ON c.id = e.client_id
					 LEFT JOIN %i p ON p.id = c.household_parent_id
					 WHERE e.class_id = %d AND e.status IN ( 'active', 'pending' )
					   AND COALESCE( c.user_id, p.user_id ) IS NOT NULL",
					DbTables::enrollments(),
					DbTables::clients(),
					DbTables::clients(),
					$id
				)
			);
			return self::ints( $ids );
		}

		$session = $this->occurrence_row( $id, $occurrence );
		if ( null === $session ) {
			return [];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT COALESCE( c.user_id, p.user_id )
				 FROM %i b
				 INNER JOIN %i c ON c.id = b.client_id
				 LEFT JOIN %i p ON p.id = c.household_parent_id
				 WHERE b.session_id = %d
				   AND b.status IN ( 'confirmed', 'pending_approval', 'attended', 'no_show' )
				   AND b.is_demo = 0
				   AND COALESCE( c.user_id, p.user_id ) IS NOT NULL",
				DbTables::bookings(),
				DbTables::clients(),
				DbTables::clients(),
				(int) $session->id
			)
		);
		return self::ints( $ids );
	}

	/**
	 * @return list<int>
	 */
	public function participants( int $id, ?string $occurrence, string $scope ): array {
		if ( 'registered' === $scope ) {
			return $this->registered_user_ids( $id, $occurrence );
		}
		if ( 'completed' !== $scope || ! $this->is_class( $id ) ) {
			return [];
		}

		global $wpdb;

		if ( self::is_series( $id ) ) {
			// Live enrollment + attended at least one of its sessions.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT COALESCE( c.user_id, p.user_id )
					 FROM %i e
					 INNER JOIN %i c ON c.id = e.client_id
					 LEFT JOIN %i p ON p.id = c.household_parent_id
					 WHERE e.class_id = %d AND e.status IN ( 'active', 'pending' )
					   AND COALESCE( c.user_id, p.user_id ) IS NOT NULL
					   AND EXISTS (
					     SELECT 1 FROM %i a INNER JOIN %i s ON s.id = a.session_id
					     WHERE a.client_id = e.client_id AND s.class_id = e.class_id AND a.status = 'attended'
					   )",
					DbTables::enrollments(),
					DbTables::clients(),
					DbTables::clients(),
					$id,
					DbTables::attendance(),
					DbTables::sessions()
				)
			);
			return self::ints( $ids );
		}

		$session = $this->occurrence_row( $id, $occurrence );
		if ( null === $session ) {
			return [];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT COALESCE( c.user_id, p.user_id )
				 FROM %i b
				 INNER JOIN %i c ON c.id = b.client_id
				 LEFT JOIN %i p ON p.id = c.household_parent_id
				 LEFT JOIN %i a ON a.booking_id = b.id AND a.session_id = b.session_id
				 WHERE b.session_id = %d
				   AND b.status IN ( 'confirmed', 'pending_approval', 'attended', 'no_show' )
				   AND ( a.status = 'attended' OR b.status = 'attended' )
				   AND b.is_demo = 0
				   AND COALESCE( c.user_id, p.user_id ) IS NOT NULL",
				DbTables::bookings(),
				DbTables::clients(),
				DbTables::clients(),
				DbTables::attendance(),
				(int) $session->id
			)
		);
		return self::ints( $ids );
	}

	// ---------------------------------------------------------------------
	// Audiences
	// ---------------------------------------------------------------------

	/**
	 * @return list<array{key:string, label:string, description:string}>
	 */
	public function audiences( int $id, ?string $occurrence ): array {
		if ( ! $this->is_class( $id ) ) {
			return [];
		}

		if ( self::is_series( $id ) ) {
			return [
				[
					'key'         => self::AUDIENCE_PREVIOUS_RUNS,
					'label'       => __( 'Took an earlier run', 'gather-grove-booking' ),
					'description' => __( 'Anyone registered for an earlier class of the same type and category.', 'gather-grove-booking' ),
				],
				[
					'key'         => self::AUDIENCE_LAST_RUN,
					'label'       => __( 'Took the last run', 'gather-grove-booking' ),
					'description' => __( 'The students of the most recent earlier class of the same type and category.', 'gather-grove-booking' ),
				],
				self::category_year_audience(),
				self::lapsed_audience(),
			];
		}

		return [
			[
				'key'         => self::AUDIENCE_PREVIOUS_RUNS,
				'label'       => __( 'Took this class before', 'gather-grove-booking' ),
				'description' => __( 'Anyone who attended an earlier date of this class.', 'gather-grove-booking' ),
			],
			[
				'key'         => self::AUDIENCE_LAST_RUN,
				'label'       => __( 'Came last time', 'gather-grove-booking' ),
				'description' => __( 'Everyone who attended the previous date of this class.', 'gather-grove-booking' ),
			],
			self::category_year_audience(),
			self::lapsed_audience(),
		];
	}

	/**
	 * @return list<int>
	 */
	public function audience_user_ids( int $id, ?string $occurrence, string $key ): array {
		if ( ! $this->is_class( $id ) ) {
			return [];
		}

		$series = self::is_series( $id );
		if ( ! $series && null === $this->occurrence_row( $id, $occurrence ) ) {
			return [];
		}

		switch ( $key ) {
			case self::AUDIENCE_PREVIOUS_RUNS:
				return $series ? $this->previous_runs_series( $id ) : $this->attended_before( $id, $this->occurrence_row( $id, $occurrence ) );
			case self::AUDIENCE_LAST_RUN:
				return $series ? $this->last_run_series( $id ) : $this->previous_occurrence_attendees( $id, $this->occurrence_row( $id, $occurrence ) );
			case self::AUDIENCE_CATEGORY_YEAR:
				return $this->category_year( $id );
			case self::AUDIENCE_LAPSED:
				return $this->lapsed( $id );
			default:
				return [];
		}
	}

	public function discounts(): ?PromotableDiscounts {
		return new ClassDiscounts();
	}

	// ---------------------------------------------------------------------
	// Results (rule 178)
	// ---------------------------------------------------------------------

	/**
	 * Registrations created at/after `$since` (UTC), incl. cancelled ones,
	 * ordered (registered_at, ref), keyset-paged after `$after_ref`. A
	 * recurring class needs an occurrence of THAT class ([] otherwise).
	 *
	 * @return list<array{ref:string, registered_at:string, status:string, seats:int, user_ids:list<int>, email:string, name:string, amount_cents:int, currency:string, paid_with:string, discount_id:?int}>
	 */
	public function registrations( int $id, ?string $occurrence, string $since, int $limit = 500, string $after_ref = '' ): array {
		if ( ! $this->is_class( $id ) ) {
			return [];
		}
		if ( self::is_series( $id ) ) {
			return ClassResults::for_class( $id, $since, $limit, $after_ref );
		}
		$session = $this->occurrence_row( $id, $occurrence );
		return null === $session ? [] : ClassResults::for_session( (int) $session->id, $since, $limit, $after_ref );
	}

	// ---------------------------------------------------------------------
	// Item builders
	// ---------------------------------------------------------------------

	private function series_item( int $id ): PromotableItem {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$future = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, start_datetime, end_datetime, capacity, seats_taken FROM %i
				 WHERE class_id = %d AND status = 'scheduled' AND start_datetime > UTC_TIMESTAMP() AND is_demo = 0
				 ORDER BY start_datetime ASC, id ASC",
				DbTables::sessions(),
				$id
			)
		);
		$future = is_array( $future ) ? $future : [];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$first_ever = (string) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT MIN( start_datetime ) FROM %i
				 WHERE class_id = %d AND status NOT IN ( 'cancelled', 'archived' ) AND is_demo = 0",
				DbTables::sessions(),
				$id
			)
		);

		$sessions   = [];
		$capacity   = null;
		$seats_left = null;
		foreach ( $future as $row ) {
			if ( count( $sessions ) < PromotableItem::MAX_SESSIONS ) {
				$sessions[] = [
					'starts_at' => (string) $row->start_datetime,
					'ends_at'   => (string) $row->end_datetime,
				];
			}
			$cap = (int) $row->capacity;
			if ( $cap > 0 ) {
				$capacity   = null === $capacity ? $cap : min( $capacity, $cap );
				$left       = (int) self::seats_left( $cap, (int) $row->seats_taken );
				$seats_left = null === $seats_left ? $left : min( $seats_left, $left );
			}
		}
		if ( [] === $future ) {
			$meta_cap = (int) get_post_meta( $id, 'gg_class_capacity', true );
			$capacity = $meta_cap > 0 ? $meta_cap : null;
		}

		$starts_at = [] === $future ? null : (string) $future[0]->start_datetime;
		$ends_at   = [] === $future ? null : (string) $future[ count( $future ) - 1 ]->end_datetime;
		
		
		
		$closes_ts = null;
		
		$price     = self::price_meta( $id, 'gg_class_course_price' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$registered = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE class_id = %d AND status IN ( 'active', 'pending' )",
				DbTables::enrollments(),
				$id
			)
		);

		$now  = time();
		$gate = $this->gate_status( $id );
		if ( null !== $gate ) {
			$status = $gate;
		} elseif ( [] === $future ) {
			$status = '' !== $first_ever ? 'ended' : 'closed';
		} elseif ( 'active' !== (string) get_post_meta( $id, 'gg_class_status', true ) ) {
			$status = 'closed';
		} elseif ( null !== $closes_ts && $now >= $closes_ts ) {
			$status = ( '' !== $first_ever && $now >= self::ts( $first_ever ) ) ? 'started' : 'closed';
		} elseif ( 0 === $seats_left ) {
			$status = 'full';
		} else {
			$status = 'open';
		}

		$extra = $this->common_extra( $id );
		$extra['is_open_enrollment'] = (bool) get_post_meta( $id, 'gg_class_is_open_enrollment', true );
		$extra['first_session_at']   = '' !== $first_ever ? $first_ever : null;
		if ( (bool) get_post_meta( $id, 'gg_class_allow_dropin_alongside_enrollment', true ) ) {
			$dropin                = self::price_meta( $id, 'gg_class_price_dropin' );
			$extra['dropin_price'] = $dropin;
		}

		return $this->build( $id, null, PromotableItem::SHAPE_SERIES, $status, $starts_at, $ends_at, $sessions, $price, $capacity, $seats_left, $registered, $closes_ts, $extra );
	}

	private function recurring_item( int $id, object $session ): PromotableItem {
		$start     = (string) $session->start_datetime;
		$end       = (string) $session->end_datetime;
		$cap       = (int) $session->capacity;
		$left      = self::seats_left( $cap, (int) $session->seats_taken );
		$closes_ts = RegistrationWindow::closes_at( $id, $start );
		$now       = time();
		$gate      = $this->gate_status( $id );

		if ( null !== $gate ) {
			$status = $gate;
		} elseif ( in_array( (string) $session->status, [ 'cancelled', 'archived' ], true ) ) {
			$status = 'closed';
		} elseif ( $now >= self::ts( $end ) ) {
			$status = 'ended';
		} elseif ( $now >= self::ts( $start ) ) {
			$status = 'started';
		} elseif ( 'scheduled' !== (string) $session->status || 'active' !== (string) get_post_meta( $id, 'gg_class_status', true ) ) {
			$status = 'closed';
		} elseif ( null !== $closes_ts && $now >= $closes_ts ) {
			$status = 'closed';
		} elseif ( 0 === $left ) {
			$status = 'full';
		} else {
			$status = 'open';
		}

		$extra                     = $this->common_extra( $id );
		$extra['session_id']       = (int) $session->id;
		$extra['occurrence_label'] = self::occurrence_label( $start );
		$extra['session_status']   = (string) $session->status;

		return $this->build(
			$id,
			(string) (int) $session->id,
			PromotableItem::SHAPE_RECURRING,
			$status,
			$start,
			$end,
			[
				[
					'starts_at' => $start,
					'ends_at'   => $end,
				],
			],
			self::price_meta( $id, 'gg_class_price_dropin' ),
			$cap > 0 ? $cap : null,
			$left,
			(int) $session->seats_taken,
			$closes_ts,
			$extra
		);
	}

	/**
	 * @param list<array{starts_at:string, ends_at:string}> $sessions
	 * @param array<string, mixed>                          $extra
	 */
	private function build( int $id, ?string $occurrence, string $shape, string $status, ?string $starts_at, ?string $ends_at, array $sessions, ?float $price, ?int $capacity, ?int $seats_left, int $registered, ?int $closes_ts, array $extra ): PromotableItem {
		$currency = strtoupper( (string) SettingsManager::get( 'general.currency', 'USD' ) );
		$currency = '' !== $currency ? $currency : 'USD';

		// A sliding scale (rule 135, 1.260.0) is promoted by its band —
		// "Sliding scale · $10 – $30", the class-card wording — never as the
		// drop-in / course price, which nobody is required to pay. `price`
		// stays the stored base for Pulse's arithmetic; the band as numbers
		// rides in extra.sliding_scale (ClassPrice::sliding()).
		$price_label = self::price_label( $price, $currency );
		if ( ClassPrice::is_pwyw( $id ) ) {
			$price_label            = ClassPrice::display( $id, $currency, true );
			$extra['sliding_scale'] = ClassPrice::sliding( $id );
		}

		return new PromotableItem(
			Registrar::TYPE,
			$id,
			$occurrence,
			html_entity_decode( (string) get_the_title( $id ), ENT_QUOTES, 'UTF-8' ),
			$shape,
			$status,
			$starts_at,
			$ends_at,
			$sessions,
			$price,
			$currency,
			$price_label,
			$capacity,
			$seats_left,
			$registered,
			null === $closes_ts ? null : gmdate( 'Y-m-d H:i:s', $closes_ts ),
			self::image_url( $id ),
			(string) get_permalink( $id ),
			(string) get_edit_post_link( $id, 'raw' ),
			self::categories( $id ),
			$extra
		);
	}

	/**
	 * Extras both shapes carry.
	 *
	 * @return array<string, mixed>
	 */
	private function common_extra( int $id ): array {
		$types = get_the_terms( $id, self::TAX_TYPE );
		$type  = is_array( $types ) && isset( $types[0] ) ? $types[0] : null;

		// The class minimum (Class editor → Minimum Enrollment); null when
		// none is set. Pulse's under-enrolled play requires it (rule 178).
		$min = (int) get_post_meta( $id, 'gg_class_min_enrollment', true );

		return [
			'mode'              => (string) get_post_meta( $id, 'gg_class_mode', true ),
			'min_registrations' => $min > 0 ? $min : null,
			'class_type'        => null === $type ? null : [
				'id'   => (int) $type->term_id,
				'slug' => (string) $type->slug,
				'name' => (string) $type->name,
			],
		];
	}

	/**
	 * 'unpublished' / 'restricted' when the class cannot be sold to the
	 * public at all, else null.
	 */
	private function gate_status( int $id ): ?string {
		if ( 'publish' !== get_post_status( $id ) ) {
			return 'unpublished';
		}
		return self::is_restricted( $id ) ? 'restricted' : null;
	}

	/**
	 * Private, membership-gated or application-gated classes are not for a
	 * general promotion.
	 */
	public static function is_restricted( int $id ): bool {
		if ( '1' === (string) get_post_meta( $id, 'gg_class_is_private', true ) ) {
			return true;
		}

		$raw = get_post_meta( $id, 'gg_class_membership_required', true );
		if ( is_string( $raw ) && '' !== $raw ) {
			$decoded = json_decode( $raw, true );
			$raw     = is_array( $decoded ) ? $decoded : maybe_unserialize( $raw );
		}
		if ( is_array( $raw ) && [] !== array_filter( array_map( 'intval', $raw ) ) ) {
			return true;
		}

		
		

		return false;
	}

	// ---------------------------------------------------------------------
	// Audience queries
	// ---------------------------------------------------------------------

	/** Series: anyone registered for a past session of an earlier run. */
	private function previous_runs_series( int $id ): array {
		$csv = self::csv( $this->related_class_ids( $id ) );
		if ( '' === $csv ) {
			return [];
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT u.ID
				 FROM %i b
				 INNER JOIN %i s ON s.id = b.session_id
				 INNER JOIN %i c ON c.id = b.client_id
				 LEFT JOIN %i p ON p.id = c.household_parent_id
				 INNER JOIN {$wpdb->users} u ON u.ID = COALESCE( c.user_id, p.user_id )
				 WHERE FIND_IN_SET( s.class_id, %s )
				   AND s.start_datetime < UTC_TIMESTAMP()
				   AND b.status IN ( 'confirmed', 'pending_approval', 'attended', 'no_show' )
				   AND b.is_demo = 0
				   AND ( c.source IS NULL OR c.source <> 'guest_attendee' )
				   AND u.user_email LIKE %s",
				DbTables::bookings(),
				DbTables::sessions(),
				DbTables::clients(),
				DbTables::clients(),
				$csv,
				'%@%'
			)
		);
		return self::ints( $ids );
	}

	/** Series: the students of the most recent earlier run. */
	private function last_run_series( int $id ): array {
		$csv = self::csv( $this->related_class_ids( $id ) );
		if ( '' === $csv ) {
			return [];
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$last_class = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT class_id FROM %i
				 WHERE FIND_IN_SET( class_id, %s )
				   AND start_datetime < UTC_TIMESTAMP()
				   AND status NOT IN ( 'cancelled', 'archived' )
				   AND is_demo = 0
				 ORDER BY start_datetime DESC, id DESC
				 LIMIT 1",
				DbTables::sessions(),
				$csv
			)
		);
		if ( $last_class <= 0 ) {
			return [];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT u.ID
				 FROM %i b
				 INNER JOIN %i s ON s.id = b.session_id
				 INNER JOIN %i c ON c.id = b.client_id
				 LEFT JOIN %i p ON p.id = c.household_parent_id
				 INNER JOIN {$wpdb->users} u ON u.ID = COALESCE( c.user_id, p.user_id )
				 WHERE s.class_id = %d
				   AND b.status IN ( 'confirmed', 'pending_approval', 'attended', 'no_show' )
				   AND b.is_demo = 0
				   AND ( c.source IS NULL OR c.source <> 'guest_attendee' )
				   AND u.user_email LIKE %s",
				DbTables::bookings(),
				DbTables::sessions(),
				DbTables::clients(),
				DbTables::clients(),
				$last_class,
				'%@%'
			)
		);
		return self::ints( $ids );
	}

	/** Recurring: attended any earlier session of this same class. */
	private function attended_before( int $id, ?object $session ): array {
		if ( null === $session ) {
			return [];
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT u.ID
				 FROM %i a
				 INNER JOIN %i s ON s.id = a.session_id
				 INNER JOIN %i c ON c.id = a.client_id
				 LEFT JOIN %i p ON p.id = c.household_parent_id
				 INNER JOIN {$wpdb->users} u ON u.ID = COALESCE( c.user_id, p.user_id )
				 WHERE s.class_id = %d
				   AND s.start_datetime < %s
				   AND s.start_datetime < UTC_TIMESTAMP()
				   AND a.status = 'attended'
				   AND s.is_demo = 0
				   AND ( c.source IS NULL OR c.source <> 'guest_attendee' )
				   AND u.user_email LIKE %s",
				DbTables::attendance(),
				DbTables::sessions(),
				DbTables::clients(),
				DbTables::clients(),
				$id,
				(string) $session->start_datetime,
				'%@%'
			)
		);
		return self::ints( $ids );
	}

	/** Recurring: attendees of the previous (non-cancelled) date. */
	private function previous_occurrence_attendees( int $id, ?object $session ): array {
		if ( null === $session ) {
			return [];
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$previous = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM %i
				 WHERE class_id = %d
				   AND start_datetime < %s
				   AND start_datetime < UTC_TIMESTAMP()
				   AND status NOT IN ( 'cancelled', 'archived' )
				   AND is_demo = 0
				 ORDER BY start_datetime DESC, id DESC
				 LIMIT 1",
				DbTables::sessions(),
				$id,
				(string) $session->start_datetime
			)
		);
		if ( $previous <= 0 ) {
			return [];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT u.ID
				 FROM %i a
				 INNER JOIN %i c ON c.id = a.client_id
				 LEFT JOIN %i p ON p.id = c.household_parent_id
				 INNER JOIN {$wpdb->users} u ON u.ID = COALESCE( c.user_id, p.user_id )
				 WHERE a.session_id = %d
				   AND a.status = 'attended'
				   AND ( c.source IS NULL OR c.source <> 'guest_attendee' )
				   AND u.user_email LIKE %s",
				DbTables::attendance(),
				DbTables::clients(),
				DbTables::clients(),
				$previous,
				'%@%'
			)
		);
		return self::ints( $ids );
	}

	/** Attended a class in this category tree in the last year. */
	private function category_year( int $id ): array {
		$csv = self::csv( $this->category_tree_class_ids( $id ) );
		if ( '' === $csv ) {
			return [];
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT u.ID
				 FROM %i a
				 INNER JOIN %i s ON s.id = a.session_id
				 INNER JOIN %i c ON c.id = a.client_id
				 LEFT JOIN %i p ON p.id = c.household_parent_id
				 INNER JOIN {$wpdb->users} u ON u.ID = COALESCE( c.user_id, p.user_id )
				 WHERE FIND_IN_SET( s.class_id, %s )
				   AND s.start_datetime >= %s
				   AND s.start_datetime < UTC_TIMESTAMP()
				   AND a.status = 'attended'
				   AND s.is_demo = 0
				   AND ( c.source IS NULL OR c.source <> 'guest_attendee' )
				   AND u.user_email LIKE %s",
				DbTables::attendance(),
				DbTables::sessions(),
				DbTables::clients(),
				DbTables::clients(),
				$csv,
				gmdate( 'Y-m-d H:i:s', time() - self::CATEGORY_YEAR_DAYS * DAY_IN_SECONDS ),
				'%@%'
			)
		);
		return self::ints( $ids );
	}

	/** Attended this category tree before, but nothing at all in 90 days. */
	private function lapsed( int $id ): array {
		$csv = self::csv( $this->category_tree_class_ids( $id ) );
		if ( '' === $csv ) {
			return [];
		}

		global $wpdb;
		$since = gmdate( 'Y-m-d H:i:s', time() - self::LAPSED_DAYS * DAY_IN_SECONDS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ever = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT u.ID
				 FROM %i a
				 INNER JOIN %i s ON s.id = a.session_id
				 INNER JOIN %i c ON c.id = a.client_id
				 LEFT JOIN %i p ON p.id = c.household_parent_id
				 INNER JOIN {$wpdb->users} u ON u.ID = COALESCE( c.user_id, p.user_id )
				 WHERE FIND_IN_SET( s.class_id, %s )
				   AND s.start_datetime < %s
				   AND a.status = 'attended'
				   AND s.is_demo = 0
				   AND ( c.source IS NULL OR c.source <> 'guest_attendee' )
				   AND u.user_email LIKE %s",
				DbTables::attendance(),
				DbTables::sessions(),
				DbTables::clients(),
				DbTables::clients(),
				$csv,
				$since,
				'%@%'
			)
		);

		// Anyone (or anyone in their household) who attended ANY class lately.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$recent = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT COALESCE( c.user_id, p.user_id )
				 FROM %i a
				 INNER JOIN %i s ON s.id = a.session_id
				 INNER JOIN %i c ON c.id = a.client_id
				 LEFT JOIN %i p ON p.id = c.household_parent_id
				 WHERE s.start_datetime >= %s
				   AND a.status = 'attended'
				   AND COALESCE( c.user_id, p.user_id ) IS NOT NULL",
				DbTables::attendance(),
				DbTables::sessions(),
				DbTables::clients(),
				DbTables::clients(),
				$since
			)
		);

		return array_values( array_diff( self::ints( $ever ), self::ints( $recent ) ) );
	}

	/**
	 * Earlier runs: other classes sharing this class's type AND one of its
	 * categories.
	 *
	 * @return list<int>
	 */
	private function related_class_ids( int $id ): array {
		$types = self::term_ids( $id, self::TAX_TYPE );
		$cats  = self::term_ids( $id, self::TAX_CAT );
		if ( [] === $types || [] === $cats ) {
			return [];
		}

		return self::ints(
			get_posts(
				[
					'post_type'        => self::POST_TYPE,
					'post_status'      => [ 'publish', 'private', 'draft', 'pending', 'future' ],
					'posts_per_page'   => self::MAX_RELATED_CLASSES,
					'fields'           => 'ids',
					'no_found_rows'    => true,
					// suppress_filters: get_posts() defaults to true — internal ID lookup.
					'post__not_in'     => [ $id ],
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
					'tax_query'        => [
						'relation' => 'AND',
						[
							'taxonomy'         => self::TAX_TYPE,
							'field'            => 'term_id',
							'terms'            => $types,
							'include_children' => false,
						],
						[
							'taxonomy'         => self::TAX_CAT,
							'field'            => 'term_id',
							'terms'            => $cats,
							'include_children' => false,
						],
					],
				]
			)
		);
	}

	/**
	 * Every class filed in this class's categories or their subcategories
	 * (this class included).
	 *
	 * @return list<int>
	 */
	private function category_tree_class_ids( int $id ): array {
		$cats = self::term_ids( $id, self::TAX_CAT );
		if ( [] === $cats ) {
			return [];
		}

		return self::ints(
			get_posts(
				[
					'post_type'        => self::POST_TYPE,
					'post_status'      => [ 'publish', 'private', 'draft', 'pending', 'future' ],
					'posts_per_page'   => self::MAX_RELATED_CLASSES,
					'fields'           => 'ids',
					'no_found_rows'    => true,
					// suppress_filters: get_posts() defaults to true — internal ID lookup.
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
					'tax_query'        => [
						[
							'taxonomy'         => self::TAX_CAT,
							'field'            => 'term_id',
							'terms'            => $cats,
							'include_children' => true,
						],
					],
				]
			)
		);
	}

	// ---------------------------------------------------------------------
	// Helpers
	// ---------------------------------------------------------------------

	private function is_class( int $id ): bool {
		return $id > 0 && self::POST_TYPE === get_post_type( $id );
	}

	/**
	 * Enrollment-mode classes are series; everything else is recurring.
	 */
	public static function is_series( int $id ): bool {
		return 'enrollment' === (string) get_post_meta( $id, 'gg_class_mode', true );
	}

	/**
	 * The session row an occurrence key names — only when it belongs to
	 * this class. Null for a missing / malformed / foreign key.
	 */
	private function occurrence_row( int $id, ?string $occurrence ): ?object {
		if ( null === $occurrence || 1 !== preg_match( '/^[1-9]\d{0,18}$/', $occurrence ) ) {
			return null;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, class_id, start_datetime, end_datetime, capacity, seats_taken, status
				 FROM %i WHERE id = %d AND class_id = %d AND is_demo = 0',
				DbTables::sessions(),
				(int) $occurrence,
				$id
			)
		);
		return is_object( $row ) ? $row : null;
	}

	/**
	 * Site-local, formatted: "Mon, Nov 2 · 7:00pm".
	 *
	 * @param string $start_utc UTC 'Y-m-d H:i:s'.
	 */
	public static function occurrence_label( string $start_utc ): string {
		$ts = self::ts( $start_utc );
		if ( 0 === $ts ) {
			return '';
		}
		/* translators: PHP date format for one promoted date, e.g. "Mon, Nov 2 · 7:00pm". */
		$format = __( 'D, M j · g:ia', 'gather-grove-booking' );
		return (string) wp_date( $format, $ts );
	}

	/**
	 * Seats left (null = unlimited).
	 */
	private static function seats_left( int $capacity, int $taken ): ?int {
		return $capacity > 0 ? max( 0, $capacity - $taken ) : null;
	}

	/**
	 * A price meta as a float, or null when unset.
	 */
	private static function price_meta( int $id, string $key ): ?float {
		$raw = trim( (string) get_post_meta( $id, $key, true ) );
		return '' !== $raw && is_numeric( $raw ) ? max( 0.0, (float) $raw ) : null;
	}

	/**
	 * '$95' / '$12.50' / 'Free' / '' (no price).
	 */
	public static function price_label( ?float $price, string $currency ): string {
		if ( null === $price ) {
			return '';
		}
		if ( $price <= 0.0 ) {
			return __( 'Free', 'gather-grove-booking' );
		}
		$label = CurrencyHelper::format( $price, $currency );
		return abs( $price - round( $price ) ) < 0.005 ? preg_replace( '/[.,]00(?=\D*$)/u', '', $label ) : $label;
	}

	private static function image_url( int $id ): string {
		$url = get_the_post_thumbnail_url( $id, 'large' );
		if ( is_string( $url ) && '' !== $url ) {
			return $url;
		}
		$flyer = (int) get_post_meta( $id, 'gg_class_flyer_id', true );
		if ( $flyer > 0 ) {
			$url = wp_get_attachment_image_url( $flyer, 'large' );
			if ( is_string( $url ) && '' !== $url ) {
				return $url;
			}
		}
		return '';
	}

	/**
	 * The class's categories plus every ancestor, assigned terms first.
	 *
	 * @return list<array{id:int, slug:string, name:string}>
	 */
	public static function categories( int $id ): array {
		$terms = get_the_terms( $id, self::TAX_CAT );
		if ( ! is_array( $terms ) ) {
			return [];
		}

		$out  = [];
		$seen = [];
		$add  = static function ( $term ) use ( &$out, &$seen ): void {
			if ( ! is_object( $term ) || isset( $seen[ (int) $term->term_id ] ) ) {
				return;
			}
			$seen[ (int) $term->term_id ] = true;
			$out[]                        = [
				'id'   => (int) $term->term_id,
				'slug' => (string) $term->slug,
				'name' => html_entity_decode( (string) $term->name, ENT_QUOTES, 'UTF-8' ),
			];
		};

		foreach ( $terms as $term ) {
			$add( $term );
		}
		foreach ( $terms as $term ) {
			foreach ( (array) get_ancestors( (int) $term->term_id, self::TAX_CAT, 'taxonomy' ) as $ancestor_id ) {
				$ancestor = get_term( (int) $ancestor_id, self::TAX_CAT );
				if ( $ancestor instanceof \WP_Term ) {
					$add( $ancestor );
				}
			}
		}
		return $out;
	}

	private static function category_year_audience(): array {
		return [
			'key'         => self::AUDIENCE_CATEGORY_YEAR,
			'label'       => __( 'Came to this category this year', 'gather-grove-booking' ),
			'description' => __( 'Anyone who attended a class in this category (or its subcategories) in the last 12 months.', 'gather-grove-booking' ),
		];
	}

	private static function lapsed_audience(): array {
		return [
			'key'         => self::AUDIENCE_LAPSED,
			'label'       => __( 'Haven\'t been in a while', 'gather-grove-booking' ),
			'description' => __( 'Attended a class in this category before, but nothing at all in the last 90 days.', 'gather-grove-booking' ),
		];
	}

	/**
	 * @return list<int>
	 */
	private static function term_ids( int $id, string $taxonomy ): array {
		$terms = get_the_terms( $id, $taxonomy );
		return is_array( $terms ) ? self::ints( wp_list_pluck( $terms, 'term_id' ) ) : [];
	}

	/**
	 * Positive, unique ints.
	 *
	 * @param mixed $values Anything list-like.
	 * @return list<int>
	 */
	private static function ints( $values ): array {
		if ( ! is_array( $values ) ) {
			return [];
		}
		$ids = array_filter( array_map( 'intval', $values ), static fn( int $v ): bool => $v > 0 );
		return array_values( array_unique( $ids ) );
	}

	/**
	 * A comma-separated id list for FIND_IN_SET ('' = empty set).
	 *
	 * @param array<int, mixed> $ids Ids.
	 */
	private static function csv( array $ids ): string {
		return implode( ',', self::ints( $ids ) );
	}

	private static function ts( string $utc ): int {
		if ( '' === $utc ) {
			return 0;
		}
		$ts = strtotime( $utc . ' UTC' );
		return false === $ts ? 0 : $ts;
	}
}
