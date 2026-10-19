<?php
/**
 * REST controller for the calendar-view sessions endpoint.
 *
 * Route: GET gather-grove/v1/sessions/calendar
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\REST\Controllers;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\ClassColorHelper;
use GatherGrove\Booking\Utilities\ClassMedia;
use GatherGrove\Booking\Utilities\ClassPrice;
use GatherGrove\Booking\Utilities\ClassTerms;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\RowCachePrimer;
use GatherGrove\Booking\Utilities\SessionQuery;
use GatherGrove\Booking\Utilities\SessionSearch;
use GatherGrove\Booking\Utilities\DurationFormatter;

final class SessionsCalendarController {

	/**
	 * Registers the /sessions/calendar route.
	 */
	public function register_routes(): void {
		register_rest_route(
			'gather-grove/v1',
			'/sessions/calendar',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_events' ],
				'permission_callback' => '__return_true',
				'args'                => [
					'start'         => [
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => static function ( $value ): bool {
							return false !== strtotime( (string) $value );
						},
					],
					'end'           => [
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => static function ( $value ): bool {
							return false !== strtotime( (string) $value );
						},
					],
					'category_id'   => [
						'required'          => false,
						'default'           => 0,
						'sanitize_callback' => 'absint',
					],
					'instructor_id' => [
						'required'          => false,
						'default'           => 0,
						'sanitize_callback' => 'absint',
					],
					'location_id'   => [
						'required'          => false,
						'default'           => 0,
						'sanitize_callback' => 'absint',
					],
					'type_id'       => [
						'required'          => false,
						'default'           => 0,
						'sanitize_callback' => 'absint',
					],
					'level_id'      => [
						'required'          => false,
						'default'           => 0,
						'sanitize_callback' => 'absint',
					],
					'room_id'       => [
						'required'          => false,
						'default'           => 0,
						'sanitize_callback' => 'absint',
					],
					'search'        => [
						'required'          => false,
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'image_source'  => [
						'required'          => false,
						'default'           => ClassMedia::SOURCE_FEATURED,
						'sanitize_callback' => static function ( $value ): string {
							$value = is_string( $value ) ? $value : '';
							$allowed = [
								ClassMedia::SOURCE_FEATURED,
								ClassMedia::SOURCE_FLYER,
								ClassMedia::SOURCE_AUTO,
							];
							return in_array( $value, $allowed, true ) ? $value : ClassMedia::SOURCE_FEATURED;
						},
					],
				],
			]
		);
	}

	/**
	 * Returns FullCalendar-compatible event objects for the given window.
	 *
	 * @param \WP_REST_Request $request
	 *
	 * @return \WP_REST_Response
	 */
	public function get_events( \WP_REST_Request $request ) {
		global $wpdb;

		$site_tz_string = DateTimeHelper::get_site_timezone();
		$site_tz        = new \DateTimeZone( $site_tz_string );
		$utc_tz         = new \DateTimeZone( 'UTC' );

		$start_raw = (string) $request->get_param( 'start' );
		$end_raw   = (string) $request->get_param( 'end' );

		try {
			$start_local = new \DateTimeImmutable( $start_raw, $site_tz );
			$end_local   = new \DateTimeImmutable( $end_raw, $site_tz );
		} catch ( \Exception $e ) {
			return rest_ensure_response( [] );
		}

		$start_utc = $start_local->setTimezone( $utc_tz )->format( 'Y-m-d H:i:s' );
		$end_utc   = $end_local->setTimezone( $utc_tz )->format( 'Y-m-d H:i:s' );

		// "Show Past Sessions" toggle (ScheduleWidget) — forwarded via
		// config.filters like show_cancelled. FullCalendar always requests the
		// whole visible month, which includes days before today; without this
		// clamp the calendar shows past sessions regardless of the toggle. When
		// off, pull the window start forward to now so past sessions drop out.
		$show_past = 'yes' === (string) $request->get_param( 'show_past' );
		if ( ! $show_past ) {
			$now_utc = ( new \DateTimeImmutable( 'now', $utc_tz ) )->format( 'Y-m-d H:i:s' );
			if ( $start_utc < $now_utc ) {
				$start_utc = $now_utc;
			}
		}

		$category_id   = (int) $request->get_param( 'category_id' );
		$instructor_id = (int) $request->get_param( 'instructor_id' );
		$location_id   = (int) $request->get_param( 'location_id' );
		$type_id       = (int) $request->get_param( 'type_id' );
		$level_id      = (int) $request->get_param( 'level_id' );
		$room_id       = (int) $request->get_param( 'room_id' );
		$search        = trim( (string) $request->get_param( 'search' ) );
		$show_cancelled = 'yes' === (string) $request->get_param( 'show_cancelled' );

		// Transient cache (5 min) keyed by full request params — plus the
		// Duration Display mode, because each event now carries a pre-formatted
		// duration_label: without it, switching "7 hr" ↔ "420 min" would keep
		// serving the old wording until the cache expired.
		$cache_key = 'gather_grove_cal_' . md5( serialize( $request->get_params() ) . '|' . DurationFormatter::mode() );
		$cached    = get_transient( $cache_key );
		if ( false !== $cached && is_array( $cached ) ) {
			return rest_ensure_response( $cached );
		}

		// Shared filter/search/status/date/private composition — the literal
		// form of SessionQuery::compile(): ONE fixed statement with every
		// optional filter bound as a ( flag = 0 OR … ) pair, so $wpdb->prepare()
		// receives a literal string (wp.org PreparedSQL). This WHERE is written
		// identically in ScheduleFragmentController (and, minus search, in
		// ScheduleWidget / SessionsListWidget) — keep them in step. The calendar
		// shows scheduled + postponed; "Show cancelled sessions" (ScheduleWidget
		// toggle, forwarded through config.filters) adds 'cancelled' so the
		// calendar matches the card/list views. The query JOINs postmeta as
		// pm_private so the private-listing exclusion applies. Free-text search
		// (D1) spans class name + description, instructor / location / room
		// name, and Category/Type/Level term names — or an ANCESTOR's name, rule 171 —
		// (SessionSearch's clause,
		// behind ( %s = '' OR … )); the transient cache key (md5 of all request
		// params) varies per term automatically. Taxonomy filters resolve
		// through SessionQuery::class_ids_for_term() (cascading to child terms)
		// to a class-id list; an active filter with no classes matches nothing
		// (FIND_IN_SET against '' is 0).
		$status_csv   = $show_cancelled ? 'scheduled,postponed,cancelled' : 'scheduled,postponed';
		$q_instructor = max( 0, $instructor_id );
		$q_location   = max( 0, $location_id );
		$q_room       = max( 0, $room_id );
		$q_category   = max( 0, $category_id );
		$q_type       = max( 0, $type_id );
		$q_level      = max( 0, $level_id );
		$category_csv = implode( ',', SessionQuery::class_ids_for_term( $q_category, 'ggrove_class_category' ) );
		$type_csv     = implode( ',', SessionQuery::class_ids_for_term( $q_type, 'ggrove_class_type' ) );
		$level_csv    = implode( ',', SessionQuery::class_ids_for_term( $q_level, 'ggrove_class_level' ) );
		$like         = '' === $search ? '' : '%' . $wpdb->esc_like( $search ) . '%';
		// Terms BELOW a matching hierarchical term (rule 171): "Yoga" also finds
		// Movement › Yoga › Vinyasa classes. '' when none / no search.
		$search_desc  = SessionSearch::descendant_term_csv( $search );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT s.id, s.class_id, s.start_datetime, s.end_datetime,
					s.capacity, s.seats_taken, s.status,
					s.instructor_id, s.location_id, s.room_id,
					p.post_title AS class_name,
					ip.post_title AS instructor_name,
					lp.post_title AS location_name,
					rp.post_title AS room_name,
					pm_duration.meta_value AS class_duration,
					pm_mode.meta_value AS class_mode,
					pm_total.meta_value AS course_total_sessions,
					im.meta_value AS instructor_photo_id
				 FROM %i s
				 INNER JOIN {$wpdb->posts} p
					ON s.class_id = p.ID AND p.post_status = 'publish'
				 LEFT JOIN {$wpdb->posts} ip ON s.instructor_id = ip.ID
				 LEFT JOIN {$wpdb->posts} lp ON s.location_id = lp.ID
				 LEFT JOIN {$wpdb->posts} rp ON s.room_id = rp.ID
				 LEFT JOIN {$wpdb->postmeta} pm_duration
					ON p.ID = pm_duration.post_id AND pm_duration.meta_key = 'gg_class_duration_minutes'
				 LEFT JOIN {$wpdb->postmeta} pm_mode
					ON p.ID = pm_mode.post_id AND pm_mode.meta_key = 'gg_class_mode'
				 LEFT JOIN {$wpdb->postmeta} pm_total
					ON p.ID = pm_total.post_id AND pm_total.meta_key = 'gg_class_total_sessions'
				 LEFT JOIN {$wpdb->postmeta} im
					ON s.instructor_id = im.post_id AND im.meta_key = 'gg_instructor_photo_id'
				 LEFT JOIN {$wpdb->postmeta} pm_private
					ON p.ID = pm_private.post_id AND pm_private.meta_key = 'gg_class_is_private'
				 WHERE FIND_IN_SET( s.status, %s )
				   AND s.start_datetime >= %s
				   AND s.start_datetime <= %s
				   AND ( %d = 0 OR s.instructor_id = %d )
				   AND ( %d = 0 OR s.location_id = %d )
				   AND ( %d = 0 OR s.room_id = %d )
				   AND ( %d = 0 OR FIND_IN_SET( s.class_id, %s ) )
				   AND ( %d = 0 OR FIND_IN_SET( s.class_id, %s ) )
				   AND ( %d = 0 OR FIND_IN_SET( s.class_id, %s ) )
				   AND ( %s = '' OR (
				         p.post_title LIKE %s
				         OR p.post_content LIKE %s
				         OR s.instructor_id IN ( SELECT ID FROM {$wpdb->posts} WHERE post_title LIKE %s )
				         OR s.location_id IN ( SELECT ID FROM {$wpdb->posts} WHERE post_title LIKE %s )
				         OR s.room_id IN ( SELECT ID FROM {$wpdb->posts} WHERE post_title LIKE %s )
				         OR p.ID IN (
				              SELECT tr.object_id FROM {$wpdb->term_relationships} tr
				              INNER JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
				              INNER JOIN {$wpdb->terms} t ON tt.term_id = t.term_id
				              WHERE tt.taxonomy IN ( 'ggrove_class_category', 'ggrove_class_type', 'ggrove_class_level' )
				                AND ( t.name LIKE %s OR FIND_IN_SET( tt.term_id, %s ) )
				         ) ) )
				   AND ( pm_private.meta_value IS NULL OR pm_private.meta_value != '1' )
				 ORDER BY s.start_datetime ASC",
				DbTables::sessions(),
				$status_csv,
				$start_utc,
				$end_utc,
				$q_instructor,
				$q_instructor,
				$q_location,
				$q_location,
				$q_room,
				$q_room,
				$q_category,
				$category_csv,
				$q_type,
				$type_csv,
				$q_level,
				$level_csv,
				$search,
				$like,
				$like,
				$like,
				$like,
				$like,
				$like,
				$search_desc
			)
		);
		if ( ! is_array( $rows ) ) {
			$rows = [];
		}

		// A month view is 100–300 rows; prime once so the permalinks, images,
		// description meta and badge terms below are cache hits per event.
		RowCachePrimer::prime_session_rows( $rows );

		$events = [];
		foreach ( $rows as $row ) {
			$type_terms  = ClassTerms::get( (int) $row->class_id, 'ggrove_class_type' );
			$level_terms = ClassTerms::get( (int) $row->class_id, 'ggrove_class_level' );
			$age_terms   = ClassTerms::get( (int) $row->class_id, 'ggrove_class_age' );

			$type_name = ( is_array( $type_terms ) && ! empty( $type_terms ) && ! is_wp_error( $type_terms ) )
				? (string) $type_terms[0]->name
				: '';
			$level_name = ( is_array( $level_terms ) && ! empty( $level_terms ) && ! is_wp_error( $level_terms ) )
				? (string) $level_terms[0]->name
				: '';
			$age_name = ( is_array( $age_terms ) && ! empty( $age_terms ) && ! is_wp_error( $age_terms ) )
				? (string) $age_terms[0]->name
				: '';

			$start_local_dt = DateTimeHelper::to_local(
				DateTimeHelper::from_db( (string) $row->start_datetime ),
				$site_tz_string
			);
			$end_local_dt   = DateTimeHelper::to_local(
				DateTimeHelper::from_db( (string) ( $row->end_datetime ?? $row->start_datetime ) ),
				$site_tz_string
			);

			// The session's OWN length, not the class default — see
			// DateTimeHelper::session_duration_minutes().
			$duration_mins = DateTimeHelper::session_duration_minutes(
				(string) $row->start_datetime,
				isset( $row->end_datetime ) ? (string) $row->end_datetime : null,
				(int) ( $row->class_duration ?? 0 )
			);

			$capacity    = (int) $row->capacity;
			$seats_taken = (int) $row->seats_taken;
			$color       = ClassColorHelper::resolve( (int) $row->class_id );

			$image_source    = (string) $request->get_param( 'image_source' );
			$class_image_id  = ClassMedia::resolve_image_id( (int) $row->class_id, $image_source );
			$class_image_url = $class_image_id > 0
				? (string) wp_get_attachment_image_url( $class_image_id, 'medium' )
				: '';

			$events[] = [
				'id'              => (int) $row->id,
				'title'           => html_entity_decode( (string) $row->class_name, ENT_QUOTES ),
				'start'           => $start_local_dt->format( 'c' ),
				'end'             => $end_local_dt->format( 'c' ),
				'backgroundColor' => $color,
				'borderColor'     => $color,
				'extendedProps'   => [
					'session_id'       => (int) $row->id,
					'class_id'         => (int) $row->class_id,
					'class_name'       => html_entity_decode( (string) $row->class_name, ENT_QUOTES ),
					'instructor_name'  => (string) ( $row->instructor_name ?? '' ),
					// Permalinks so the popover can link the instructor / location
					// names to their single pages (feedback #9). Empty when unset.
					'instructor_url'   => ! empty( $row->instructor_id )
						? (string) get_permalink( (int) $row->instructor_id )
						: '',
					'instructor_photo' => $row->instructor_photo_id
						? (string) wp_get_attachment_image_url( (int) $row->instructor_photo_id, 'thumbnail' )
						: '',
					// Team Teaching: "with B & C" co-instructor clause (empty when none).
					'instructor_co'    => \GatherGrove\Booking\Services\SessionInstructors::with_clause(
						array_column(
							\GatherGrove\Booking\Services\SessionInstructors::co_for_session_named( (int) $row->id ),
							'name'
						)
					),
					'class_image'      => $class_image_url,
					'location_name'    => (string) ( $row->location_name ?? '' ),
					'location_url'     => ! empty( $row->location_id )
						? (string) get_permalink( (int) $row->location_id )
						: '',
					'room_name'        => (string) ( $row->room_name ?? '' ),
					'room_url'         => ! empty( $row->room_id )
						? (string) get_permalink( (int) $row->room_id )
						: '',
					// Formatted via the canonical ClassPrice helper (same source as
					// the card/list views + PWYW "From $X" handling). Always present
					// in the payload; the popover gates display on the showPrice flag.
					'price'            => ClassPrice::display( (int) $row->class_id ),
					'start_local'      => DateTimeHelper::i18n_format( $start_local_dt, 'D, F j · g:i a' ),
					// Split parts so the popover can gate date / time independently
					// (rule 117 / feedback #3). start_local kept for back-compat.
					'date_local'       => DateTimeHelper::i18n_format( $start_local_dt, 'D, F j' ),
					'time_local'       => DateTimeHelper::i18n_format( $start_local_dt, 'g:i a' ),
					'duration_mins'    => $duration_mins,
					'duration_label'   => DurationFormatter::format( (int) $duration_mins ),
					// Course / Enrollment mode (feedback #4). Always non-course in
					// the free build (no enrollment classes), so the popover's
					// Course badge + Enroll CTA never surface there.
					// A closed series that still sells drop-ins (rule 230) reads
					// as a plain session, so the popover offers Book Now.
					'is_course'        => 'enrollment' === (string) ( $row->class_mode ?? '' )
						&& ! self::course_dropin_only( (int) $row->class_id ),
					'course_sessions'  => (int) ( $row->course_total_sessions ?? 0 ),
					// Whether NEW self-enrollments are still open (registration
					// window + class status). Lets the popover show "Enrollment
					// closed" instead of an Enroll CTA that dead-ends in the
					// panel. Memoized per class inside the helper.
					'enrollment_open'  => 'enrollment' === (string) ( $row->class_mode ?? '' )
						? self::course_enrollment_open( (int) $row->class_id )
						: true,
					'capacity'         => $capacity,
					'seats_taken'      => $seats_taken,
					'seats_remaining'  => max( 0, $capacity - $seats_taken ),
					'is_unlimited'     => \GatherGrove\Booking\Services\CapacityService::is_unlimited( $capacity ),
					'is_full'          => \GatherGrove\Booking\Services\CapacityService::is_full( $capacity, $seats_taken ),
					'status'           => (string) $row->status,
					'description'      => wp_trim_words(
						(string) get_post_meta( (int) $row->class_id, 'gg_class_description', true ),
						30,
						'…'
					),
					'class_url'        => (string) ( get_permalink( (int) $row->class_id ) ?: '' ),
					'color'            => $color,
					'type_name'        => $type_name,
					'level_name'       => $level_name,
					'age_name'         => $age_name,
				],
			];
		}

		set_transient( $cache_key, $events, 5 * MINUTE_IN_SECONDS );

		return rest_ensure_response( $events );
	}

	/**
	 * Whether a course still takes new self-enrollments (registration window
	 * + class status). Where the enrollment service is absent a course can't
	 * be joined from the schedule, so it reads as closed instead of offering
	 * an Enroll button that dead-ends.
	 */
	private static function course_enrollment_open( int $class_id ): bool {
		$open = false;
		
		return $open;
	}

	/**
	 * Whether a course's series has closed but its sessions still sell as
	 * drop-ins (rule 230). False where the enrollment service is absent.
	 */
	private static function course_dropin_only( int $class_id ): bool {
		$dropin_only = false;
		
		return $dropin_only;
	}
}
