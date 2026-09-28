<?php
/**
 * REST controller — returns rendered schedule results HTML fragment.
 *
 * Route: GET /gather-grove/v1/schedule-fragment
 *
 * Accepts the same filter params the Schedule widget reads from $_GET.
 * Returns {"html": "..."} containing just the .gg-booking-schedule-results
 * markup, ready to be swapped into the DOM by the frontend JS.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\REST\Controllers;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\RowCachePrimer;
use GatherGrove\Booking\Utilities\SessionQuery;
use GatherGrove\Booking\Utilities\SessionSearch;

final class ScheduleFragmentController {

	private const NAMESPACE = 'gather-grove/v1';

	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/schedule-fragment',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_fragment' ],
					'permission_callback' => '__return_true',
					'args'                => [
						'widget_id'       => [ 'required' => true,  'sanitize_callback' => 'sanitize_text_field' ],
						'view_mode'       => [ 'required' => false, 'sanitize_callback' => 'sanitize_key',         'default' => 'card' ],
						'gg_category'     => [ 'required' => false, 'sanitize_callback' => 'absint',               'default' => 0 ],
						'ggrove_instructor'   => [ 'required' => false, 'sanitize_callback' => 'absint',               'default' => 0 ],
						'ggrove_location'     => [ 'required' => false, 'sanitize_callback' => 'absint',               'default' => 0 ],
						'ggrove_room'         => [ 'required' => false, 'sanitize_callback' => 'absint',               'default' => 0 ],
						'gg_type'         => [ 'required' => false, 'sanitize_callback' => 'absint',               'default' => 0 ],
						'gg_level'        => [ 'required' => false, 'sanitize_callback' => 'absint',               'default' => 0 ],
						'gg_search'       => [ 'required' => false, 'sanitize_callback' => 'sanitize_text_field',  'default' => '' ],
						'date_range'      => [ 'required' => false, 'sanitize_callback' => 'sanitize_key',         'default' => 'all' ],
						'date_from'       => [ 'required' => false, 'sanitize_callback' => 'sanitize_text_field',  'default' => '' ],
						'date_to'         => [ 'required' => false, 'sanitize_callback' => 'sanitize_text_field',  'default' => '' ],
						'gg_page'         => [ 'required' => false, 'sanitize_callback' => 'absint',               'default' => 1 ],
						'per_page'        => [ 'required' => false, 'sanitize_callback' => 'absint',               'default' => 10 ],
						'booking_url'     => [ 'required' => false, 'sanitize_callback' => 'esc_url_raw',          'default' => '' ],
						'show_instructor' => [ 'required' => false, 'sanitize_callback' => 'sanitize_key',         'default' => 'yes' ],
						'show_location'   => [ 'required' => false, 'sanitize_callback' => 'sanitize_key',         'default' => 'yes' ],
						'show_room'       => [ 'required' => false, 'sanitize_callback' => 'sanitize_key',         'default' => 'no' ],
						'show_price'      => [ 'required' => false, 'sanitize_callback' => 'sanitize_key',         'default' => 'yes' ],
						'show_capacity'   => [ 'required' => false, 'sanitize_callback' => 'sanitize_key',         'default' => 'yes' ],
						'show_class_image'=> [ 'required' => false, 'sanitize_callback' => 'sanitize_key',         'default' => 'no' ],
						'show_cancelled'  => [ 'required' => false, 'sanitize_callback' => 'sanitize_key',         'default' => '' ],
						'show_past_sessions' => [ 'required' => false, 'sanitize_callback' => 'sanitize_key',      'default' => '' ],
						'no_classes_text' => [ 'required' => false, 'sanitize_callback' => 'sanitize_text_field',  'default' => '' ],
						// Modal Arc (A1c): preserved across fragment refreshes so
						// re-rendered Book buttons keep their data-gg-modal trigger.
						'book_button_behavior' => [ 'required' => false, 'sanitize_callback' => 'sanitize_key', 'default' => 'modal' ],
					],
				],
			]
		);
	}

	/**
	 * GET /gather-grove/v1/schedule-fragment
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response
	 */
	public function get_fragment( \WP_REST_Request $request ): \WP_REST_Response {
		global $wpdb;

		$widget_id     = (string) $request->get_param( 'widget_id' );
		$view_mode     = (string) $request->get_param( 'view_mode' );
		$category_id   = (int) $request->get_param( 'gg_category' );
		$instructor_id = (int) $request->get_param( 'ggrove_instructor' );
		$location_id   = (int) $request->get_param( 'ggrove_location' );
		$room_id       = (int) $request->get_param( 'ggrove_room' );
		$type_id       = (int) $request->get_param( 'gg_type' );
		$level_id      = (int) $request->get_param( 'gg_level' );
		$search_term   = trim( (string) $request->get_param( 'gg_search' ) );
		$date_range    = (string) $request->get_param( 'date_range' );
		$date_from     = (string) $request->get_param( 'date_from' );
		$date_to       = (string) $request->get_param( 'date_to' );
		$page          = max( 1, (int) $request->get_param( 'gg_page' ) );
		$per_page      = max( 1, min( 50, (int) $request->get_param( 'per_page' ) ) );
		$offset        = ( $page - 1 ) * $per_page;
		$booking_url   = (string) $request->get_param( 'booking_url' );

		$settings = [
			'view_mode'        => $view_mode,
			'show_instructor'  => (string) $request->get_param( 'show_instructor' ),
			'show_location'    => (string) $request->get_param( 'show_location' ),
			'show_room'        => (string) $request->get_param( 'show_room' ),
			'show_price'       => (string) $request->get_param( 'show_price' ),
			'show_capacity'    => (string) $request->get_param( 'show_capacity' ),
			'show_class_image' => (string) $request->get_param( 'show_class_image' ),
			'show_cancelled'   => (string) $request->get_param( 'show_cancelled' ),
			'no_classes_text'  => (string) $request->get_param( 'no_classes_text' ),
			'booking_page_url' => [ 'url' => $booking_url ],
			'per_page'         => $per_page,
			'book_button_behavior' => (string) $request->get_param( 'book_button_behavior' ),
		];

		$allowed_ranges = [ 'all', 'today', 'week', 'month', 'custom' ];
		if ( ! in_array( $date_range, $allowed_ranges, true ) ) {
			$date_range = 'all';
		}

		$timezone_string = DateTimeHelper::get_site_timezone();
		$site_tz         = new \DateTimeZone( $timezone_string );
		$utc_tz          = new \DateTimeZone( 'UTC' );
		$now             = new \DateTimeImmutable( 'now', $site_tz );

		switch ( $date_range ) {
			case 'today':
				$start = $now->setTime( 0, 0, 0 );
				$end   = $now->setTime( 23, 59, 59 );
				break;
			case 'week':
				$start = $now->modify( 'monday this week' )->setTime( 0, 0, 0 );
				$end   = $now->modify( 'sunday this week' )->setTime( 23, 59, 59 );
				break;
			case 'month':
				$start = $now->modify( 'first day of this month' )->setTime( 0, 0, 0 );
				$end   = $now->modify( 'last day of this month' )->setTime( 23, 59, 59 );
				break;
			case 'custom':
				$start_obj = '' !== $date_from
					? \DateTimeImmutable::createFromFormat( '!Y-m-d', $date_from, $site_tz )
					: false;
				$end_obj = '' !== $date_to
					? \DateTimeImmutable::createFromFormat( '!Y-m-d', $date_to, $site_tz )
					: false;
				$start = $start_obj instanceof \DateTimeImmutable
					? $start_obj->setTime( 0, 0, 0 )
					: $now;
				$end = $end_obj instanceof \DateTimeImmutable
					? $end_obj->setTime( 23, 59, 59 )
					: $now->modify( '+180 days' );
				break;
			default: // 'all'
				// Honour the widget's "Show Past Sessions" toggle so a fragment
				// refresh matches the initial server render (otherwise past
				// sessions vanish on the first filter/pagination refresh).
				$show_past = 'yes' === (string) $request->get_param( 'show_past_sessions' );
				$start = $show_past ? $now->modify( '-180 days' ) : $now;
				$end   = $now->modify( '+180 days' );
				break;
		}

		$start_utc = $start->setTimezone( $utc_tz )->format( 'Y-m-d H:i:s' );
		$end_utc   = $end->setTimezone( $utc_tz )->format( 'Y-m-d H:i:s' );

		// Shared filter/search/status/date/private composition — the literal
		// form of SessionQuery::compile(): ONE fixed statement with every
		// optional filter bound as a ( flag = 0 OR … ) pair, so $wpdb->prepare()
		// receives a literal string (wp.org PreparedSQL). This WHERE is written
		// identically in SessionsCalendarController (and, minus search, in
		// ScheduleWidget / SessionsListWidget) — keep them in step. Both the
		// count and rows queries LEFT JOIN postmeta as pm_private, so the
		// private-listing exclusion applies to both. Free-text search (D1)
		// spans class name + description, instructor / location / room name,
		// and Category/Type/Level term names — or an ANCESTOR's name, rule 171
		// (SessionSearch's clause, behind
		// ( %s = '' OR … )). Taxonomy filters resolve through
		// SessionQuery::class_ids_for_term() (cascading to child terms) to a
		// class-id list; an active filter with no classes matches nothing
		// (FIND_IN_SET against '' is 0).
		$status_csv   = 'yes' === $settings['show_cancelled'] ? 'scheduled,cancelled' : 'scheduled';
		$q_instructor = max( 0, $instructor_id );
		$q_location   = max( 0, $location_id );
		$q_room       = max( 0, $room_id );
		$q_category   = max( 0, $category_id );
		$q_type       = max( 0, $type_id );
		$q_level      = max( 0, $level_id );
		$category_csv = implode( ',', SessionQuery::class_ids_for_term( $q_category, 'ggrove_class_category' ) );
		$type_csv     = implode( ',', SessionQuery::class_ids_for_term( $q_type, 'ggrove_class_type' ) );
		$level_csv    = implode( ',', SessionQuery::class_ids_for_term( $q_level, 'ggrove_class_level' ) );
		$like         = '' === $search_term ? '' : '%' . $wpdb->esc_like( $search_term ) . '%';
		// Terms BELOW a matching hierarchical term (rule 171): "Yoga" also finds
		// Movement › Yoga › Vinyasa classes. '' when none / no search.
		$search_desc  = SessionSearch::descendant_term_csv( $search_term );

		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*)
				 FROM %i s
				 INNER JOIN {$wpdb->posts} p ON s.class_id = p.ID AND p.post_status = 'publish'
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
				   AND ( pm_private.meta_value IS NULL OR pm_private.meta_value != '1' )",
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
				$search_term,
				$like,
				$like,
				$like,
				$like,
				$like,
				$like,
				$search_desc
			)
		);

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT s.*,
					p.post_title AS class_name,
					pm_color.meta_value AS class_color,
					pm_price.meta_value AS class_price,
					pm_duration.meta_value AS class_duration,
					ip.post_title AS instructor_name,
					lp.post_title AS location_name,
					rp.post_title AS room_name,
					im.meta_value AS instructor_photo_id
				 FROM %i s
				 INNER JOIN {$wpdb->posts} p ON s.class_id = p.ID AND p.post_status = 'publish'
				 LEFT JOIN {$wpdb->postmeta} pm_color
					ON p.ID = pm_color.post_id AND pm_color.meta_key = 'gg_class_color'
				 LEFT JOIN {$wpdb->postmeta} pm_price
					ON p.ID = pm_price.post_id AND pm_price.meta_key = 'gg_class_price_dropin'
				 LEFT JOIN {$wpdb->postmeta} pm_duration
					ON p.ID = pm_duration.post_id AND pm_duration.meta_key = 'gg_class_duration_minutes'
				 LEFT JOIN {$wpdb->posts} ip ON s.instructor_id = ip.ID
				 LEFT JOIN {$wpdb->posts} lp ON s.location_id = lp.ID
				 LEFT JOIN {$wpdb->posts} rp ON s.room_id = rp.ID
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
				 ORDER BY s.start_datetime ASC
				 LIMIT %d OFFSET %d",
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
				$search_term,
				$like,
				$like,
				$like,
				$like,
				$like,
				$like,
				$search_desc,
				$per_page,
				$offset
			)
		);
		$rows = is_array( $rows ) ? $rows : [];

		$results_id = 'gg-booking-schedule-' . sanitize_html_class( $widget_id ) . '-results';

		// One straight-line open/close. The card/list renderers run widget
		// template code, so the catch discards the buffer before rethrowing —
		// a throwing renderer cannot leave it open to corrupt the JSON response.
		ob_start();
		try {
			echo '<div class="gg-booking-schedule-results" id="' . esc_attr( $results_id ) . '" data-gg-booking-loading="false">';

			if ( 'all' !== $date_range ) {
				echo '<p class="gg-booking-schedule-result-count">' . esc_html(
					sprintf(
						/* translators: %d: number of sessions found */
						_n( '%d session found', '%d sessions found', count( $rows ), 'gather-grove-booking' ),
						count( $rows )
					)
				) . '</p>';
			}

			if ( empty( $rows ) ) {
				$no_text = (string) ( $settings['no_classes_text'] ?? '' );
				echo '<p class="gg-booking-schedule__empty">' . esc_html( $no_text !== '' ? $no_text : __( 'No classes scheduled. Check back soon.', 'gather-grove-booking' ) ) . '</p>';
			} else {
				$widget = \GatherGrove\Booking\Elementor\Widgets\ScheduleWidget::get_instance_for_fragment( $settings );

				// Same prime the widget's own render does — this AJAX path
				// re-renders through the same row methods.
				RowCachePrimer::prime_session_rows( $rows );

				if ( 'list' === $view_mode ) {
					echo '<div class="gg-booking-sessions-list">';
					foreach ( $rows as $row ) {
						$widget->render_list_item_public( $row, $settings );
					}
					echo '</div>';
				} else {
					echo '<div class="gg-booking-schedule-grid">';
					foreach ( $rows as $row ) {
						$widget->render_session_card_public( $row, $settings );
					}
					echo '</div>';
				}

				$widget->render_pagination_public( $page, $per_page, $total );
			}

			echo '</div>'; // .gg-booking-schedule-results
		} catch ( \Throwable $e ) {
			ob_end_clean();
			throw $e;
		}
		$html = (string) ob_get_clean();

		return rest_ensure_response( [ 'html' => $html ] );
	}
}
