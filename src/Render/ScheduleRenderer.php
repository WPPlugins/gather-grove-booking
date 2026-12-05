<?php
/**
 * ScheduleRenderer — the Elementor-free body of ScheduleWidget (works without
 * Elementor, 1.252.0).
 *
 * Moved verbatim out of ScheduleWidget::render() and its helpers. It renders from
 * a plain settings array, so three callers share ONE body: the Elementor widget
 * (passing get_settings_for_display()), the shortcode (passing its attributes
 * over {@see self::defaults()}), and the REST fragment endpoints.
 *
 * Original widget notes:
 * Elementor widget — public class schedule.
 *
 * Renders an upcoming-class schedule with optional filter bar, capacity
 * indicators, and Book / Waitlist actions. All database access uses
 * $wpdb->prepare() and results are cached in a transient for five minutes.
 * The cache is invalidated whenever a new booking is confirmed.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Render;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Core\REST\Nonce;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\CapacityService;
use GatherGrove\Booking\Utilities\ClassColorHelper;
use GatherGrove\Booking\Utilities\ClassMedia;
use GatherGrove\Booking\Utilities\ClassPrice;
use GatherGrove\Booking\Utilities\ClassTerms;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\LabelHelper;
use GatherGrove\Booking\Utilities\RowCachePrimer;
use GatherGrove\Booking\Utilities\SessionQuery;
use GatherGrove\Booking\Utilities\DurationFormatter;

final class ScheduleRenderer {

	use WidgetRendering;

	/**
	 * The settings a shortcode renders with when an attribute is left out —
	 * the widget's own control defaults.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return Defaults\ScheduleDefaults::get();
	}

	public const CACHE_PREFIX  = 'gather_grove_schedule_';

	public const CACHE_TTL     = 5 * MINUTE_IN_SECONDS;

	private bool $calendar_rendered = false;

	/**
	 * Returns a minimal widget instance for use by ScheduleFragmentController.
	 * Only render sub-methods are called on it — no Elementor editor context.
	 *
	 * @param array<string, mixed> $settings
	 * @return static
	 */
	public static function get_instance_for_fragment( array $settings ): static {
		return new static();
	}

	/**
	 * Public proxy for render_session_card().
	 *
	 * @param object               $row
	 * @param array<string, mixed> $settings
	 */
	public function render_session_card_public( object $row, array $settings ): void {
		$this->render_session_card( $row, $settings );
	}

	/**
	 * Public proxy for render_list_item().
	 *
	 * @param object               $row
	 * @param array<string, mixed> $settings
	 */
	public function render_list_item_public( object $row, array $settings ): void {
		$this->render_list_item( $row, $settings );
	}

	/**
	 * Public proxy for render_pagination().
	 */
	public function render_pagination_public( int $page, int $per_page, int $total ): void {
		$this->render_pagination( $page, $per_page, $total );
	}

	/**
	 * Flushes all schedule caches. Hooked to gather_grove_booking_confirmed
	 * from ElementorManager so freshly booked seats appear immediately.
	 */
	public static function invalidate_cache(): void {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_' . self::CACHE_PREFIX ) . '%',
				$wpdb->esc_like( '_transient_timeout_' . self::CACHE_PREFIX ) . '%',
				$wpdb->esc_like( '_transient_gather_grove_cal_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_gather_grove_cal_' ) . '%'
			)
		);
	}

	/**
	 * "All instructors" for the member-facing filter bar, following the
	 * studio's Custom Label plural ("All facilitators"). Rule 124.
	 */
	private static function all_instructors_label(): string {
		return LabelHelper::all_instructors_label();
	}

	/**
	 * Editor real-data preview (rule 117 / EditorPreviewControls). Renders the
	 * studio's actual upcoming sessions in the editor canvas for Card/List views
	 * so studios style against real content. Minimal by design: upcoming window,
	 * capped at 6, widget default filters applied, NO GET filters / fragment JS /
	 * pagination / Stripe. Falls back to the sample placeholder when no sessions
	 * resolve. Never called for the Calendar view (kept static by render()).
	 *
	 * @param array<string, mixed> $settings
	 * @param string               $view_mode 'card' | 'list'.
	 */
	private function render_real_data_preview( array $settings, string $view_mode ): void {
		$timezone_string = (string) get_option( 'timezone_string' );
		if ( '' === $timezone_string ) {
			$timezone_string = 'UTC';
		}
		$site_tz = new \DateTimeZone( $timezone_string );
		$now     = new \DateTimeImmutable( 'now', $site_tz );
		$utc_tz  = new \DateTimeZone( 'UTC' );

		$category_id = ! empty( $settings['default_category_id'] )
			? absint( $settings['default_category_id'] )
			: absint( $settings['preselect_category'] ?? 0 );

		
		// (the control is stripped and no class is enrollment-mode there).
		$collapse_courses = false;
		

		$query_args = [
			'category_id'      => $category_id,
			'instructor_id'    => absint( $settings['default_instructor_id'] ?? 0 ),
			'location_id'      => absint( $settings['default_location_id'] ?? 0 ),
			'room_id'          => 0,
			'type_id'          => absint( $settings['default_type_id'] ?? 0 ),
			'level_id'         => absint( $settings['default_level_id'] ?? 0 ),
			'start_utc'        => $now->setTimezone( $utc_tz )->format( 'Y-m-d H:i:s' ),
			'end_utc'          => $now->modify( '+180 days' )->setTimezone( $utc_tz )->format( 'Y-m-d H:i:s' ),
			'per_page'         => 6,
			'offset'           => 0,
			'show_cancelled'   => ( $settings['show_cancelled'] ?? '' ) === 'yes',
			'collapse_courses' => $collapse_courses,
		];

		$results = $this->get_sessions( $query_args );

		// No real data to show → fall back to the styleable sample placeholder.
		if ( empty( $results['rows'] ) ) {
			$this->render_editor_placeholder();
			return;
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
		echo wp_kses( $this->gg_widget_wrapper_open(
			$settings,
			array(
				'base'         => 'gg-booking-widget-inner',
				'marker'       => 'gg-booking--gg',
			)
		), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
		echo '<div class="gg-booking-schedule gg-booking-schedule--' . esc_attr( $view_mode ) . '">';

		// Real-data preview went straight to the results and never drew the
		// filter bar — so in this mode Show Filter Bar, and the eight filter
		// toggles conditioned on it, did nothing at all on the canvas. The live
		// render draws it for card/list and the calendar editor path draws it
		// too; only this branch skipped it. Uses the inert editor mock rather
		// than the live filter bar: it honours each sub-toggle, carries the same
		// classes so the Filter Bar style controls apply, and cannot submit a
		// query from inside the editor.
		if ( 'yes' === ( $settings['show_filter_bar'] ?? 'yes' ) ) {
			$this->render_editor_filter_placeholder( $settings );
		}

		echo '<div class="gg-booking-schedule-results">';

		RowCachePrimer::prime_session_rows( $results['rows'] );

		if ( 'list' === $view_mode ) {
			echo '<div class="gg-booking-sessions-list">';
			foreach ( $results['rows'] as $row ) {
				$this->render_list_item( $row, $settings );
			}
			echo '</div>';
		} else {
			echo '<div class="gg-booking-schedule-grid">';
			foreach ( $results['rows'] as $row ) {
				$this->render_session_card( $row, $settings );
			}
			echo '</div>';
		}

		echo '</div>'; // .gg-booking-schedule-results
		echo '</div>'; // .gg-booking-schedule
		echo '</div>'; // .gg-booking-widget-inner
	}

	/**
	 * Renders the FullCalendar host container plus its config payload.
	 *
	 * The full per-instance config rides on the container's
	 * `data-gg-booking-calendar` attribute; gg-booking-schedule-calendar.js boots
	 * each container from that attribute — on the live page (DOMContentLoaded) and
	 * in the Elementor editor (the `frontend/element_ready/gg_schedule.default`
	 * hook, which re-fires on every control change for true WYSIWYG). Multiple
	 * calendar widgets on one page each boot independently from their own
	 * attribute.
	 */
	private function render_calendar( array $settings, string $widget_id, string $booking_url ): void {
		$container_id = 'gg-booking-calendar-' . $widget_id;

		$allowed_views = [ 'dayGridMonth', 'timeGridWeek', 'listWeek' ];

		// URL param (explicit user choice / shared link) always wins on both
		// desktop and mobile. When absent, fall back to configured per-device
		// defaults — JS picks which to use based on viewport.
		$url_view   = sanitize_key( wp_unslash( $_GET['gg_cal_view'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$has_url    = in_array( $url_view, $allowed_views, true );
		$mobile_cfg = (string) ( $settings['mobile_calendar_view'] ?? 'listWeek' );
		if ( ! in_array( $mobile_cfg, $allowed_views, true ) ) {
			$mobile_cfg = 'listWeek';
		}

		$initial_view        = $has_url ? $url_view : 'dayGridMonth';
		$mobile_initial_view = $has_url ? $url_view : $mobile_cfg;

		// Effective filters: a visitor's URL choice wins; otherwise fall back to
		// the widget's Pre-set Defaults. The calendar view previously read
		// non-existent filter_* settings, so the Pre-set Default Category / Type /
		// Level / Instructor / Location controls silently did nothing here — unlike
		// the card/list path in render(). This mirrors that resolution (incl.
		// preselect_category back-compat), and SessionsCalendarController applies
		// the same ids through SessionQuery.
		$category_id   = absint( $_GET['gg_category']   ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$instructor_id = absint( $_GET['ggrove_instructor'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$location_id   = absint( $_GET['ggrove_location']   ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$room_id       = absint( $_GET['ggrove_room']       ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$type_id       = absint( $_GET['gg_type']       ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$level_id      = absint( $_GET['gg_level']      ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( 0 === $category_id && ! empty( $settings['preselect_category'] ) ) {
			$category_id = absint( $settings['preselect_category'] );
		}
		if ( 0 === $category_id && ! empty( $settings['default_category_id'] ) ) {
			$category_id = absint( $settings['default_category_id'] );
		}
		if ( 0 === $type_id && ! empty( $settings['default_type_id'] ) ) {
			$type_id = absint( $settings['default_type_id'] );
		}
		if ( 0 === $level_id && ! empty( $settings['default_level_id'] ) ) {
			$level_id = absint( $settings['default_level_id'] );
		}
		if ( 0 === $instructor_id && ! empty( $settings['default_instructor_id'] ) ) {
			$instructor_id = absint( $settings['default_instructor_id'] );
		}
		if ( 0 === $location_id && ! empty( $settings['default_location_id'] ) ) {
			$location_id = absint( $settings['default_location_id'] );
		}

		if ( 'yes' === ( $settings['show_filter_bar'] ?? '' ) ) {
			$this->render_filter_bar( $settings, $category_id, $instructor_id, $location_id, $type_id, $level_id, $container_id, '', $room_id );
		}

		$calendar_data = [
			'containerId'       => $container_id,
			'restUrl'           => esc_url_raw( rest_url( 'gather-grove/booking/v1/sessions/calendar' ) ),
			'nonce'             => Nonce::for_output(),
			'bookingUrl'        => esc_url_raw( $booking_url ),
			// Modal-vs-navigate for the popover Book button — mirrors the card
			// view (render_card()/render_list()), so the calendar popover's
			// "Book" opens the GGModal booking-host instead of navigating when
			// the studio leaves Book behaviour on 'modal'. Enroll always
			// navigates (its own Stripe flow); gated JS-side in openPopover().
			'bookButtonBehavior' => (string) ( $settings['book_button_behavior'] ?? 'modal' ),
			'timezone'          => DateTimeHelper::get_site_timezone(),
			// Site language + week start (1.253.0): month / weekday names, the
			// toolbar buttons and the first column follow WordPress (Settings →
			// General → Site Language / Week Starts On). FullCalendar matches
			// 'it-IT' to its bundled 'it' locale (fullcalendar-locales).
			'locale'            => \GatherGrove\Booking\Utilities\CurrencyHelper::bcp47(),
			'firstDay'          => (int) get_option( 'start_of_week', 0 ),
			'initialView'       => $initial_view,
			'mobileInitialView' => $mobile_initial_view,
			// Week/Day "all-day" row — off by default (most studios don't use it).
			'allDaySlot'        => ( 'yes' === ( $settings['calendar_show_all_day'] ?? '' ) ),
			// Popover display toggles. PHP cards/list honour these directly;
			// the calendar popover is JS-rendered so each flag must be
			// passed through here and gated inside openPopover().
			'showBadges'        => (string) ( $settings['show_badges']       ?? 'yes' ),
			// Course / Enrollment popover flags (feedback #4). Inert in free
			// (no enrollment events; the controls are stripped so defaults apply).
			'showCourseBadge'   => (string) ( $settings['show_course_badge']  ?? 'yes' ),
			'showSessionCount'  => (string) ( $settings['show_session_count'] ?? 'yes' ),
			'showDate'          => (string) ( $settings['show_date']         ?? 'yes' ),
			'showTime'          => (string) ( $settings['show_time']         ?? 'yes' ),
			'showDuration'      => (string) ( $settings['show_duration']     ?? 'yes' ),
			'showInstructor'    => (string) ( $settings['show_instructor']   ?? 'yes' ),
			'showLocation'      => (string) ( $settings['show_location']     ?? 'yes' ),
			'showRoom'          => (string) ( $settings['show_room']         ?? 'no' ),
			'showPrice'         => (string) ( $settings['show_price']        ?? 'yes' ),
			'showCapacity'      => (string) ( $settings['show_capacity']     ?? 'yes' ),
			'showDescription'   => (string) ( $settings['show_description']  ?? 'yes' ),
			'showClassImage'    => (string) ( $settings['show_class_image']  ?? 'no' ),
			'imageSource'       => (string) ( $settings['class_image_source'] ?? ClassMedia::SOURCE_FEATURED ),
			'filters'           => [
				'category_id'   => $category_id,
				'instructor_id' => $instructor_id,
				'location_id'   => $location_id,
				'room_id'       => $room_id,
				'type_id'       => $type_id,
				'level_id'      => $level_id,
				'search'        => sanitize_text_field( wp_unslash( $_GET['gg_search'] ?? '' ) ), // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				// Carry the widget's "Show cancelled sessions" toggle into the
				// calendar REST request (the JS appends config.filters verbatim).
				// Without this the calendar's data source defaults to scheduled
				// only, so cancelled sessions never appear even with the toggle on
				// — unlike the card/list views, which honour it via the fragment
				// endpoint.
				'show_cancelled' => ( ( $settings['show_cancelled'] ?? '' ) === 'yes' ) ? 'yes' : '',
				// Carry the "Show Past Sessions" toggle into the calendar REST
				// request (JS appends config.filters verbatim). Without it the
				// calendar shows past sessions in the current month regardless
				// of the toggle — the bug the card/list views don't have.
				'show_past'      => ( ( $settings['show_past_sessions'] ?? '' ) === 'yes' ) ? 'yes' : '',
			],
			'i18n'        => [
				// Book button labels come from the widget's Sessions content
				// controls so studios can override "Book Now" → "Register"
				// (etc.) and have the change apply to all three views. Plain
				// __() — gg-booking-schedule-calendar.js escapes via escHtml() at
				// render time, so esc_html__() here would double-encode
				// apostrophes and ampersands (rule 92).
				'bookNow'       => (string) ( $settings['book_button_text'] ?? __( 'Book Now', 'gather-grove-booking' ) ),
				'joinWaitlist'  => (string) ( $settings['full_button_text'] ?? __( 'Join Waitlist', 'gather-grove-booking' ) ),
				// Course / Enrollment popover strings (feedback #4). Plain __()
				// per rule 92 (escHtml() at render time in the calendar JS).
				'enroll'        => ( '' !== (string) ( $settings['enroll_button_text'] ?? '' ) )
					? (string) $settings['enroll_button_text']
					: __( 'Enroll', 'gather-grove-booking' ),
				'courseBadge'   => ( '' !== (string) ( $settings['course_badge_text'] ?? '' ) )
					? (string) $settings['course_badge_text']
					: __( 'Course', 'gather-grove-booking' ),
				/* translators: %d: number of sessions in a course */
				/* translators: %d: number of sessions in the course. */
				'sessionsCount' => __( '%d sessions', 'gather-grove-booking' ),
				// Shown in place of the Enroll CTA when the course's
				// registration window has closed (enrollment_open=false in
				// the calendar payload).
				'enrollmentClosed' => __( 'Enrollment closed', 'gather-grove-booking' ),
				// Plain __() per rule 92 — gg-booking-schedule-calendar.js binds this
				// to .textContent, and esc_html__() would entity-encode
				// apostrophes (e.g. "View Gathering's…" → broken).
				'viewClass'     => sprintf(
					/* translators: %s: singular label e.g. "Class" or "Gathering" */
					__( 'View %s', 'gather-grove-booking' ),
					LabelHelper::class_singular()
				),
				/* translators: %d: number of spots left */
				/* translators: %d: number of available spots. */
				'spotsLeft'     => esc_html__( '%d spots left', 'gather-grove-booking' ),
				'oneSpotLeft'   => esc_html__( '1 spot left', 'gather-grove-booking' ),
				'full'          => esc_html__( 'Full', 'gather-grove-booking' ),
				'cancelled'     => esc_html__( 'Cancelled', 'gather-grove-booking' ),
				'mins'          => esc_html__( 'min', 'gather-grove-booking' ),
				'waitlistAvail' => esc_html__( 'Waitlist available', 'gather-grove-booking' ),
				'close'         => esc_html__( 'Close', 'gather-grove-booking' ),
			],
		];

		// Calendar editor WYSIWYG: in the editor, Sample-data mode feeds
		// FullCalendar a static dummy-events array instead of the REST source, so
		// a studio (even one with zero upcoming sessions) sees a populated,
		// styleable calendar — parity with the Card/List Sample/Real toggle.
		// Default is Sample (gg_preview_real_data() defaults false), so a freshly
		// dropped widget previews populated; Real-data mode keeps the live REST
		// fetch. No effect on the published page (is_edit_mode() guards it).
		if ( self::is_edit_mode()
			&& ! $this->gg_preview_real_data( $settings ) ) {
			$calendar_data['sampleEvents'] = $this->build_sample_calendar_events( $settings );
		}

		echo '<div id="' . esc_attr( $container_id ) . '" class="gg-booking-calendar" data-gg-booking-calendar="' . esc_attr( (string) wp_json_encode( $calendar_data ) ) . '"></div>';
	}

	/**
	 * Builds the static sample-event array for the editor's Sample-data calendar
	 * preview (calendar editor WYSIWYG). Mirrors the shape FullCalendar +
	 * the popover read from the live REST source (`extendedProps` keys: color,
	 * status, is_full, capacity, seats_remaining, duration_mins, date_local,
	 * time_local, instructor_name, location_name, room_name, price, description,
	 * type_name, level_name, class_image) so every popover surface stays styleable
	 * in Sample mode. Events are anchored to the current week (site timezone) so
	 * they land in the visible month / week / list views. Editor-only.
	 *
	 * @param array<string, mixed> $settings Widget settings (for the image toggle).
	 * @return array<int, array<string, mixed>>
	 */
	private function build_sample_calendar_events( array $settings ): array {
		$tz    = wp_timezone();
		$today = ( new \DateTimeImmutable( 'now', $tz ) )->setTime( 0, 0, 0 );

		$date_fmt  = (string) get_option( 'date_format', 'M j, Y' );
		$time_fmt  = (string) get_option( 'time_format', 'g:i A' );
		$has_image = ( $settings['show_class_image'] ?? 'no' ) === 'yes';
		$image_src = $has_image ? self::placeholder_image_src() : '';
		$desc      = __( 'Sample session — editor styling preview only. Your real sessions appear here on the published page.', 'gather-grove-booking' );

		$samples = [
			[ 'offset' => 0, 'h' => 7,  'min' => 0,  'dur' => 60, 'title' => __( 'Sunrise Vinyasa', 'gather-grove-booking' ), 'color' => '#5c7a5c', 'instructor' => __( 'Maya R.', 'gather-grove-booking' ),  'location' => __( 'Studio A', 'gather-grove-booking' ), 'room' => __( 'Mat Room', 'gather-grove-booking' ),      'price' => '$22', 'type' => __( 'Class', 'gather-grove-booking' ),    'level' => __( 'All Levels', 'gather-grove-booking' ),    'seats' => 4,  'cap' => 12, 'full' => false ],
			[ 'offset' => 1, 'h' => 12, 'min' => 0,  'dur' => 45, 'title' => __( 'Power Yoga', 'gather-grove-booking' ),      'color' => '#4a7c4a', 'instructor' => __( 'Alex P.', 'gather-grove-booking' ),  'location' => __( 'Online', 'gather-grove-booking' ),   'room' => '',                                            'price' => '$18', 'type' => __( 'Class', 'gather-grove-booking' ),    'level' => __( 'Beginner', 'gather-grove-booking' ),      'seats' => 12, 'cap' => 16, 'full' => false ],
			[ 'offset' => 1, 'h' => 18, 'min' => 30, 'dur' => 75, 'title' => __( 'Restorative Flow', 'gather-grove-booking' ),'color' => '#c4956a', 'instructor' => __( 'Jamie K.', 'gather-grove-booking' ), 'location' => __( 'Studio B', 'gather-grove-booking' ), 'room' => __( 'Reformer Room', 'gather-grove-booking' ), 'price' => '$25', 'type' => __( 'Workshop', 'gather-grove-booking' ), 'level' => __( 'Intermediate', 'gather-grove-booking' ),  'seats' => 0,  'cap' => 10, 'full' => true  ],
			[ 'offset' => 3, 'h' => 9,  'min' => 0,  'dur' => 60, 'title' => __( 'Flow & Restore', 'gather-grove-booking' ),  'color' => '#5c7a5c', 'instructor' => __( 'Maya R.', 'gather-grove-booking' ),  'location' => __( 'Studio A', 'gather-grove-booking' ), 'room' => __( 'Mat Room', 'gather-grove-booking' ),      'price' => '$20', 'type' => __( 'Class', 'gather-grove-booking' ),    'level' => __( 'All Levels', 'gather-grove-booking' ),    'seats' => 2,  'cap' => 12, 'full' => false ],
			[ 'offset' => 4, 'h' => 19, 'min' => 0,  'dur' => 60, 'title' => __( 'Yin Yoga', 'gather-grove-booking' ),        'color' => '#7c5c8a', 'instructor' => __( 'Sam T.', 'gather-grove-booking' ),   'location' => __( 'Studio B', 'gather-grove-booking' ), 'room' => '',                                            'price' => '$20', 'type' => __( 'Class', 'gather-grove-booking' ),    'level' => __( 'All Levels', 'gather-grove-booking' ),    'seats' => 8,  'cap' => 14, 'full' => false ],
			[ 'offset' => 5, 'h' => 8,  'min' => 0,  'dur' => 30, 'title' => __( 'Morning Meditation', 'gather-grove-booking' ),'color' => '#4a7c4a', 'instructor' => __( 'Alex P.', 'gather-grove-booking' ), 'location' => __( 'Studio A', 'gather-grove-booking' ), 'room' => __( 'Mat Room', 'gather-grove-booking' ),     'price' => '$12', 'type' => __( 'Class', 'gather-grove-booking' ),    'level' => __( 'All Levels', 'gather-grove-booking' ),    'seats' => 6,  'cap' => 10, 'full' => false ],
		];

		$events = [];
		foreach ( $samples as $s ) {
			$start = $today->modify( '+' . (int) $s['offset'] . ' days' )->setTime( (int) $s['h'], (int) $s['min'] );
			$end   = $start->modify( '+' . (int) $s['dur'] . ' minutes' );

			$events[] = [
				'title'           => $s['title'],
				'start'           => $start->format( 'Y-m-d\TH:i:s' ),
				'end'             => $end->format( 'Y-m-d\TH:i:s' ),
				'backgroundColor' => $s['color'],
				'borderColor'     => $s['color'],
				'extendedProps'   => [
					'session_id'      => 0,
					'color'           => $s['color'],
					'status'          => 'scheduled',
					'is_full'         => (bool) $s['full'],
					'is_course'       => false,
					'course_sessions' => 0,
					'capacity'        => (int) $s['cap'],
					'seats_remaining' => (int) $s['seats'],
					'duration_mins'   => (int) $s['dur'],
					'duration_label'  => DurationFormatter::format( (int) $s['dur'] ),
					'date_local'      => DateTimeHelper::wp_format( $start, $date_fmt ),
					'time_local'      => DateTimeHelper::wp_format( $start, $time_fmt ),
					'start_local'     => DateTimeHelper::wp_format( $start, $date_fmt . ' · ' . $time_fmt ),
					'instructor_name' => $s['instructor'],
					'instructor_photo'=> '',
					'location_name'   => $s['location'],
					'room_name'       => $s['room'],
					'price'           => $s['price'],
					'description'     => $desc,
					'type_name'       => $s['type'],
					'level_name'      => $s['level'],
					'class_url'       => '',
					'class_image'     => $image_src,
				],
			];
		}

		return $events;
	}

	private function render_editor_placeholder(): void {
		$settings  = $this->get_settings_for_display();
		$view_mode = (string) ( $settings['view_mode'] ?? 'card' );

		// Editor-only "Preview surface" (Match View Mode | calendar | popover |
		// card | list). Drives WHICH surface the placeholder renders so each can be
		// styled full-width in isolation. 'auto' resolves to the real View Mode so
		// existing widgets are unchanged. NO front-end effect.
		$surface = (string) ( $settings['gg_preview_surface'] ?? 'auto' );
		if ( '' === $surface || 'auto' === $surface ) {
			$surface = $view_mode;
		}
		$is_popover_surface = ( 'popover' === $surface );

		$show_instructor  = ( $settings['show_instructor'] ?? 'yes' ) === 'yes';
		$show_price       = ( $settings['show_price'] ?? 'yes' ) === 'yes';
		$show_capacity    = ( $settings['show_capacity'] ?? 'yes' ) === 'yes';
		$show_image       = ( $settings['show_class_image'] ?? 'no' ) === 'yes';
		$show_location    = ( $settings['show_location'] ?? 'yes' ) === 'yes';
		$show_cancelled   = ( $settings['show_cancelled'] ?? '' ) === 'yes';
		$show_badges      = ( $settings['show_badges'] ?? 'yes' ) === 'yes';
		$show_description = ( $settings['show_description'] ?? 'yes' ) === 'yes';
		$show_room        = ( $settings['show_room'] ?? 'no' ) === 'yes';
		$show_date        = ( $settings['show_date'] ?? 'yes' ) === 'yes';
		$show_time        = ( $settings['show_time'] ?? 'yes' ) === 'yes';
		$show_duration    = ( $settings['show_duration'] ?? 'yes' ) === 'yes';

		// Drop-in / Course sample-state switcher (rule 117 / EditorPreviewControls).
		
		// this is always false there. When true, the placeholder renders ONLY the
		// course sample (card / list row / popover course variant) so a studio can
		// style that state in isolation; otherwise the drop-in samples show.
		$show_course = false;
		

		// Pull button labels from Sessions content controls so the editor
		// preview reflects studio overrides (e.g. "Register" instead of
		// "Book Now"). Falls back to defaults if blank.
		$book_label = (string) ( $settings['book_button_text'] ?? '' );
		if ( '' === $book_label ) {
			$book_label = __( 'Book Now', 'gather-grove-booking' );
		}
		$full_label = (string) ( $settings['full_button_text'] ?? '' );
		if ( '' === $full_label ) {
			$full_label = __( 'Join Waitlist', 'gather-grove-booking' );
		}

		$dummy = [
			[
				'class_name'      => __( 'Sunrise Vinyasa', 'gather-grove-booking' ),

				'description'     => __( 'A flowing morning practice to start the day with breath and intention.', 'gather-grove-booking' ),				'instructor'      => __( 'Maya R.', 'gather-grove-booking' ),
				'location'        => __( 'Studio A', 'gather-grove-booking' ),
				'room'            => __( 'Mat Room', 'gather-grove-booking' ),
				'time'            => __( 'Mon · 7:00 AM', 'gather-grove-booking' ),
				'day'             => __( 'Monday', 'gather-grove-booking' ),
				'date'            => __( 'April 14', 'gather-grove-booking' ),
				'time_short'      => __( '7:00 AM', 'gather-grove-booking' ),
				'duration'        => DurationFormatter::format( 60 ),
				'price'           => '$22',
				'seats_remaining' => 4,
				'spots'           => __( '4 spots left', 'gather-grove-booking' ),
				'color'           => '#5c7a5c',
				'is_full'         => false,
				'type'            => __( 'Class', 'gather-grove-booking' ),
				'level'           => __( 'All Levels', 'gather-grove-booking' ),
			],
			[
				'class_name'      => __( 'Restorative Flow', 'gather-grove-booking' ),

				'description'     => __( 'Slow, supported postures held long enough to actually let go.', 'gather-grove-booking' ),				'instructor'      => __( 'Jamie K.', 'gather-grove-booking' ),
				'location'        => __( 'Studio B', 'gather-grove-booking' ),
				'room'            => __( 'Reformer Room', 'gather-grove-booking' ),
				'time'            => __( 'Tue · 6:30 PM', 'gather-grove-booking' ),
				'day'             => __( 'Tuesday', 'gather-grove-booking' ),
				'date'            => __( 'April 15', 'gather-grove-booking' ),
				'time_short'      => __( '6:30 PM', 'gather-grove-booking' ),
				'duration'        => DurationFormatter::format( 75 ),
				'price'           => '$25',
				'seats_remaining' => 0,
				'spots'           => __( 'Full', 'gather-grove-booking' ),
				'color'           => '#c4956a',
				'is_full'         => true,
				'type'            => __( 'Workshop', 'gather-grove-booking' ),
				'level'           => __( 'Intermediate', 'gather-grove-booking' ),
			],
			[
				'class_name'      => __( 'Power Yoga', 'gather-grove-booking' ),

				'description'     => __( 'A strong, heat-building sequence for a practice that already feels steady.', 'gather-grove-booking' ),
				'is_course'       => true,
				'course_total'    => 6,				'instructor'      => __( 'Alex P.', 'gather-grove-booking' ),
				'location'        => __( 'Online', 'gather-grove-booking' ),
				'room'            => '', // Online — no room assigned (mirrors the live gated-empty case).
				'time'            => __( 'Wed · 12:00 PM', 'gather-grove-booking' ),
				'day'             => __( 'Wednesday', 'gather-grove-booking' ),
				'date'            => __( 'April 16', 'gather-grove-booking' ),
				'time_short'      => __( '12:00 PM', 'gather-grove-booking' ),
				'duration'        => DurationFormatter::format( 45 ),
				'price'           => '$18',
				'seats_remaining' => 12,
				'spots'           => __( '12 spots left', 'gather-grove-booking' ),
				'color'           => '#4a7c4a',
				'is_full'         => false,
				'type'            => __( 'Class', 'gather-grove-booking' ),
				'level'           => __( 'Beginner', 'gather-grove-booking' ),
				'status'          => 'scheduled',
			],
		];

		// Show Past Sessions is a query filter — it decides whether sessions
		// that already happened appear at all — so a static mock has nothing to
		// filter and the switch did nothing on the card and list surfaces. Give
		// it one to show, dimmed the way the live list marks a past session, so
		// the state can actually be seen and styled. Same treatment as the
		// cancelled sample on the instructor dashboard.
		if ( 'yes' === ( $settings['show_past_sessions'] ?? '' ) ) {
			$dummy[] = [
				'class_name'      => __( 'Candlelight Yin', 'gather-grove-booking' ),
				'instructor'      => __( 'Dev P.', 'gather-grove-booking' ),
				'location'        => __( 'Studio B', 'gather-grove-booking' ),
				'room'            => __( 'Quiet Room', 'gather-grove-booking' ),
				'time'            => __( 'Fri · 6:00 PM', 'gather-grove-booking' ),
				'day'             => __( 'Friday', 'gather-grove-booking' ),
				'date'            => __( 'April 11', 'gather-grove-booking' ),
				'time_short'      => __( '6:00 PM', 'gather-grove-booking' ),
				'duration'        => DurationFormatter::format( 75 ),
				'price'           => '$20',
				'seats_remaining' => 0,
				'spots'           => __( 'Finished', 'gather-grove-booking' ),
				'color'           => '#7a6a5c',
				'is_full'         => false,
				'is_past'         => true,
				'description'     => __( 'A quiet close to the week — long holds, low light.', 'gather-grove-booking' ),
				'type'            => __( 'Class', 'gather-grove-booking' ),
				'level'           => __( 'All Levels', 'gather-grove-booking' ),
			];
		}

		if ( $show_cancelled ) {
			$dummy[] = [
				'class_name'      => __( 'Evening Meditation', 'gather-grove-booking' ),
				'instructor'      => __( 'Jane Smith', 'gather-grove-booking' ),
				'location'        => __( 'Studio A', 'gather-grove-booking' ),
				'room'            => __( 'Mat Room', 'gather-grove-booking' ),
				'time'            => __( 'Thu · 7:00 PM', 'gather-grove-booking' ),
				'day'             => __( 'Thursday', 'gather-grove-booking' ),
				'date'            => __( 'April 17', 'gather-grove-booking' ),
				'time_short'      => __( '7:00 PM', 'gather-grove-booking' ),
				'duration'        => DurationFormatter::format( 45 ),
				'price'           => '$12',
				'seats_remaining' => 0,
				'spots'           => '',
				'color'           => '#9ca3af',
				'is_full'         => false,
				'type'            => __( 'Class', 'gather-grove-booking' ),
				'level'           => __( 'All Levels', 'gather-grove-booking' ),
				'status'          => 'cancelled',
			];
		}

		// Course state isolates the course sample — drop the drop-in samples so
		// the card/list views render only the course card/row (the course gate
		// below renders it). Calendar handles its own course popover variant.
		if ( $show_course ) {
			$dummy = [];
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
		echo wp_kses( $this->gg_widget_wrapper_open(
			$settings,
			array(
				'base'         => 'gg-booking-widget-inner',
				'marker'       => 'gg-booking--gg',
			)
		), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
		// Force-state preview class (gg-force-hover / -focus / -selected) on the
		// inner root so the Kit buttons (pagination / filter / book), the filter
		// input, and the selected pagination/date pill show the state without
		// interaction (editor only; FullCalendar's own toolbar is not covered).
		echo '<div class="' . esc_attr( trim( 'gg-booking-schedule gg-booking-schedule--editor ' . $this->gg_interactive_state_class( $settings ) ) ) . '">';
		echo '<div class="gg-booking-editor-placeholder__header">';
		echo '<span class="gg-booking-editor-placeholder__icon eicon-calendar"></span>';
		echo '<span class="gg-booking-editor-placeholder__title">' . esc_html__( 'Class Schedule (preview)', 'gather-grove-booking' ) . '</span>';
		echo '</div>';

		// Filter bar mock — uses the same .gg-booking-schedule-filters markup as the
		// live frontend so the Filter Bar Style controls preview inside the
		// editor without needing real taxonomy data. Renders in every view
		// mode since the live frontend filter bar shows above all three.
		if ( 'yes' === ( $settings['show_filter_bar'] ?? '' ) && ! $is_popover_surface ) {
			$this->render_editor_filter_placeholder( $settings );
		}

		if ( 'list' === $surface ) {
			echo '<div class="gg-booking-sessions-list">';
			foreach ( $dummy as $s ) {
				$is_cancelled = ( $s['status'] ?? 'scheduled' ) === 'cancelled';
				$item_class   = 'gg-booking-sessions-list__item' . ( $is_cancelled ? ' gg-booking-session--cancelled' : '' );
				echo '<div class="' . esc_attr( $item_class ) . '" style="border-left-color: ' . esc_attr( $s['color'] ) . ';">';
				if ( $show_image ) {
					// Same class names as the live render_list_item() so
					// the new --gg-list-image-* CSS-var controls preview
					// live in the editor (no inline style overrides).
					echo '<div class="gg-booking-sessions-list__image">';
					echo '<img class="gg-booking-sessions-list__img" src="' . esc_url( self::placeholder_image_src() ) . '" alt="">';
					echo '</div>';
				}
				echo '<div class="gg-booking-sessions-list__date-block">';
				if ( $show_date ) {
					echo '<span class="gg-booking-sessions-list__day">' . esc_html( $s['day'] ) . '</span>';
					echo '<span class="gg-booking-sessions-list__date">' . esc_html( $s['date'] ) . '</span>';
				}
				if ( $show_time ) {
					echo '<span class="gg-booking-sessions-list__time">' . esc_html( $s['time_short'] ) . '</span>';
				}
				if ( $show_duration ) {
					echo '<span class="gg-booking-sessions-list__duration">' . esc_html( $s['duration'] ) . '</span>';
				}
				echo '</div>';
				echo '<div class="gg-booking-sessions-list__info">';
				// Badges above the class name — matches the card render order
				// (rule 117 outside-in: badges sit above the title).
				if ( $show_badges || $is_cancelled ) {
					echo '<div class="gg-booking-sessions-list__badges">';
					if ( $show_badges ) {
						echo '<span class="gg-badge gg-badge--type">' . esc_html( $s['type'] ) . '</span>';
						echo '<span class="gg-badge gg-badge--level">' . esc_html( $s['level'] ) . '</span>';
					}
					if ( $is_cancelled ) {
						echo '<span class="gg-badge gg-badge--cancelled gg-booking-session--cancelled-badge">' . esc_html__( 'Cancelled', 'gather-grove-booking' ) . '</span>';
					}
					echo '</div>';
				}
				if ( ! empty( $s['is_course'] ) ) {
					$list_course_bits = [];
					if ( 'yes' === ( $settings['show_course_badge'] ?? 'yes' ) ) {
						$list_course_bits[] = '<span class="gg-badge gg-badge--course">' . esc_html__( 'Course', 'gather-grove-booking' ) . '</span>';
					}
					if ( 'yes' === ( $settings['show_session_count'] ?? 'yes' ) && ! empty( $s['course_total'] ) ) {
						$list_course_bits[] = '<span class="gg-booking-sessions-list__session-count">' . esc_html( sprintf(
							/* translators: %d: number of sessions in the course. */
							_n( '%d session', '%d sessions', (int) $s['course_total'], 'gather-grove-booking' ),
							(int) $s['course_total']
						) ) . '</span>';
					}
					if ( $list_course_bits ) {
						echo wp_kses( '<div class="gg-booking-sessions-list__course">' . implode( ' ', $list_course_bits ) . '</div>', \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
					}
				}
				echo '<div class="gg-booking-sessions-list__class-name">' . esc_html( $s['class_name'] ) . '</div>';
				if ( $show_instructor ) {
					echo '<div class="gg-booking-sessions-list__instructor">' . esc_html( $s['instructor'] ) . '</div>';
				}
				// NO description here. 1.143.6 added one so `Show Description`
				// would visibly do something on the card and list surfaces — but
				// the LIVE card and list never render a description (only the
				// calendar popover does, which is what the control's own help
				// text says and what its single style control targets:
				// `.gg-booking-cal-popover__desc`). So the canvas was promising
				// a line the published page would not print. A preview that
				// shows MORE than the live render is the same defect as one
				// that shows less.
				if ( $show_location ) {
					echo '<div class="gg-booking-sessions-list__location">' . esc_html( $s['location'] ) . '</div>';
				}
				// Room — below location (rooms subdivide locations).
				if ( $show_room && '' !== ( $s['room'] ?? '' ) ) {
					echo '<div class="gg-booking-sessions-list__room">' . esc_html( (string) $s['room'] ) . '</div>';
				}
				echo '</div>';
				echo '<div class="gg-booking-sessions-list__action">';
				if ( $show_price && ! $is_cancelled ) {
					echo '<div class="gg-booking-sessions-list__price">' . esc_html( $s['price'] ) . '</div>';
				}
				if ( $show_capacity && ! $is_cancelled ) {
					echo '<div class="gg-booking-sessions-list__capacity">' . esc_html( $s['spots'] ) . '</div>';
				}
				if ( $is_cancelled ) {
					echo '<span class="gg-badge gg-badge--cancelled">' . esc_html__( 'Cancelled', 'gather-grove-booking' ) . '</span>';
				} elseif ( ! empty( $s['is_past'] ) ) {
					echo '<span class="gg-badge gg-badge--neutral">' . esc_html__( 'Finished', 'gather-grove-booking' ) . '</span>';
				} elseif ( $s['is_full'] ) {
					echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary">' . esc_html( $full_label ) . '</button>';
				} else {
					echo '<button type="button" class="gg-booking-btn gg-booking-btn--primary">' . esc_html( $book_label ) . '</button>';
				}
				echo '</div>';
				echo '</div>';
			}

			// Course (enrollment) preview row — shown only in the Course sample
			
			

			echo '</div>';
		} elseif ( $is_popover_surface ) {
			// Calendar popover editor placeholder. The calendar GRID surface boots
			// the real FullCalendar in render() (WYSIWYG since v1.1.23), so this
			// branch is now popover-only — there is no static calendar-grid mock.
			// The popover is a JS-built, body-mounted element on the live page
			// (triggered by clicking a calendar event), so it can't be shown by the
			// real calendar in the editor; this static preview keeps it previewable
			// + styleable in isolation.
			$placeholder_color = '#5c7a5c';

			echo '<div class="gg-booking-calendar-editor-placeholder">';
			echo '<div class="gg-booking-editor-placeholder__header">';
			echo '<span class="gg-booking-editor-placeholder__icon eicon-calendar"></span>';
			echo '<span class="gg-booking-editor-placeholder__title">' . esc_html__( 'Calendar popover — editor preview (live data on frontend)', 'gather-grove-booking' ) . '</span>';
			echo '</div>';

			echo '<div class="gg-booking-calendar-editor-placeholder__layout">';

			// --- Popover preview (solo, full attention) ---
			// In the Course sample state the popover mirrors the collapsed course
			// card (Course badge + date range + session count + Enroll), closing
			// the feedback #4 calendar-popover ask. Otherwise the drop-in popover.
			$course_labels = [];
			
			$popover_color = $show_course ? '#c4a484' : $placeholder_color;
			echo '<div class="gg-booking-calendar-editor-placeholder__popover gg-booking-calendar-editor-placeholder__popover--solo">';
			echo '<div class="gg-booking-calendar-editor-placeholder__popover-label">' . esc_html__( 'Popover preview', 'gather-grove-booking' ) . '</div>';
			echo '<div class="gg-booking-cal-popover gg-booking-cal-popover--open gg-booking-cal-popover--preview' . ( $show_course ? ' gg-booking-cal-popover--course' : '' ) . '">';
			echo '<div class="gg-booking-cal-popover__color-strip" style="background:' . esc_attr( $popover_color ) . ';"></div>';
			if ( $show_image ) {
				echo '<div class="gg-booking-cal-popover__image">';
				echo '<img src="' . esc_url( self::placeholder_image_src() ) . '" alt="">';
				echo '</div>';
			}
			echo '<div class="gg-booking-cal-popover__header">';
			echo '<h3 class="gg-booking-cal-popover__title">' . esc_html( $show_course ? __( 'Summer Art Camp', 'gather-grove-booking' ) : __( 'Sunrise Vinyasa', 'gather-grove-booking' ) ) . '</h3>';
			echo '<button type="button" class="gg-booking-cal-popover__close" aria-label="' . esc_attr__( 'Close', 'gather-grove-booking' ) . '"><svg class="gg-booking-cal-popover__close-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M6 6 18 18M18 6 6 18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>';
			echo '</div>';
			echo '<div class="gg-booking-cal-popover__body">';
			if ( $show_badges || $show_course ) {
				echo '<div class="gg-booking-cal-popover__badges">';
				if ( $show_course && ! empty( $course_labels['show_course_badge'] ) ) {
					echo '<span class="gg-badge gg-badge--course">' . esc_html( $course_labels['badge'] ) . '</span>';
				}
				if ( $show_badges ) {
					if ( ! $show_course ) {
						echo '<span class="gg-badge gg-badge--type">' . esc_html__( 'Class', 'gather-grove-booking' ) . '</span>';
					}
					echo '<span class="gg-badge gg-badge--level">' . esc_html( $show_course ? __( 'Beginner', 'gather-grove-booking' ) : __( 'All Levels', 'gather-grove-booking' ) ) . '</span>';
				}
				echo '</div>';
			}
			// Date / Time / Duration gate independently — mirrors the live JS
			// popover (openPopover builds the same parts from date_local /
			// time_local / duration_mins). Rule 117 fidelity + feedback #3.
			$pop_when_parts = [];
			if ( $show_date ) {
				$pop_when_parts[] = $show_course
					? esc_html__( 'Apr 14 – 18', 'gather-grove-booking' )
					: esc_html__( 'Mon, April 14', 'gather-grove-booking' );
			}
			if ( $show_time ) {
				$pop_when_parts[] = $show_course
					? esc_html__( '9:00 AM', 'gather-grove-booking' )
					: esc_html__( '7:00 AM', 'gather-grove-booking' );
			}
			// Duration is per-session — omitted in the collapsed course view.
			$pop_duration = ( $show_duration && ! $show_course )
				? '<span class="gg-booking-cal-popover__duration">' . esc_html( DurationFormatter::format( 60 ) ) . '</span>'
				: '';
			if ( $pop_when_parts || '' !== $pop_duration ) {
				echo wp_kses( '<div class="gg-booking-cal-popover__when">' . esc_html( implode( ' · ', $pop_when_parts ) ) . $pop_duration . '</div>', \GatherGrove\Booking\Utilities\WidgetKses::allowed() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- parts pre-escaped above.
			}
			// Session count — course state only (mirrors the collapsed course card).
			if ( $show_course && ! empty( $course_labels['show_count'] ) ) {
				echo '<div class="gg-booking-cal-popover__session-count">' . esc_html( $course_labels['count'] ) . '</div>';
			}
			// Instructor / location / room / description / capacity belong to the
			// drop-in popover; the collapsed course view omits them.
			if ( $show_instructor && ! $show_course ) {
				echo '<div class="gg-booking-cal-popover__instructor"><span>' . esc_html__( 'Maya R.', 'gather-grove-booking' ) . '</span></div>';
			}
			if ( $show_location && ! $show_course ) {
				echo '<div class="gg-booking-cal-popover__location">' . esc_html__( 'Studio A', 'gather-grove-booking' ) . '</div>';
			}
			// Room — mirrors the live popover JS template (room rendered below
			// location, gated on showRoom + room_name). Rule 117 fidelity.
			if ( $show_room && ! $show_course ) {
				echo '<div class="gg-booking-cal-popover__room">' . esc_html__( 'Mat Room', 'gather-grove-booking' ) . '</div>';
			}
			// Price — mirrors the live popover JS template (price below room, gated
			// on showPrice). Rule 117 fidelity.
			if ( $show_price ) {
				echo '<div class="gg-booking-cal-popover__price">' . esc_html( $show_course ? \GatherGrove\Booking\Utilities\CurrencyHelper::format_short( 250, \GatherGrove\Booking\Utilities\CurrencyHelper::site_currency() ) : \GatherGrove\Booking\Utilities\CurrencyHelper::site( 18.00 ) ) . '</div>';
			}
			if ( $show_description && ! $show_course ) {
				echo '<p class="gg-booking-cal-popover__desc">' . esc_html__( 'A flowing morning practice to start the day with breath and intention.', 'gather-grove-booking' ) . '</p>';
			}
			if ( $show_capacity && ! $show_course ) {
				echo '<div class="gg-booking-cal-popover__capacity"><span class="gg-badge gg-badge--confirmed">' . esc_html__( '4 spots left', 'gather-grove-booking' ) . '</span></div>';
			}
			echo '</div>';
			echo '<div class="gg-booking-cal-popover__footer">';
			echo '<a href="#" class="gg-booking-btn gg-booking-btn--primary gg-booking-cal-popover__book">' . esc_html( $show_course ? (string) $course_labels['enroll'] : $book_label ) . '</a>';
			echo '<a href="#" class="gg-booking-cal-popover__view-link">' . esc_html( $show_course ? __( 'View course', 'gather-grove-booking' ) : __( 'View class', 'gather-grove-booking' ) ) . '</a>';
			echo '</div>';
			echo '</div>'; // .gg-booking-cal-popover
			echo '</div>'; // .gg-booking-calendar-editor-placeholder__popover

			echo '</div>'; // .gg-booking-calendar-editor-placeholder__layout
			echo '</div>'; // .gg-booking-calendar-editor-placeholder
		} else {
			echo '<div class="gg-booking-schedule-grid">';
			foreach ( $dummy as $card ) {
				$is_cancelled    = ( $card['status'] ?? 'scheduled' ) === 'cancelled';
				$cancelled_class = $is_cancelled ? ' gg-booking-session--cancelled' : '';
				echo '<div class="gg-booking-schedule-card' . esc_attr( $cancelled_class ) . '">';
				echo '<div class="gg-booking-schedule-card__color-strip" style="background-color: ' . esc_attr( $card['color'] ) . ';"></div>';
				echo '<div class="gg-booking-schedule-card__body">';
				// Image lives INSIDE __body to match the live render_session_card
				// structure. Rendering it as a flex sibling of color-strip + body
				// (the parent .gg-booking-schedule-card is display:flex) made the image
				// wrapper a flex item that stretched to row height — squashing
				// the --gg-card-image-height var. Keep this structurally aligned
				// with the live renderer so editor previews accurately.
				if ( $show_image ) {
					echo '<div class="gg-booking-schedule-card__image">';
					echo '<img class="gg-booking-schedule-card__img" src="' . esc_url( self::placeholder_image_src() ) . '" alt="">';
					echo '</div>';
				}
				if ( $is_cancelled ) {
					echo '<div class="gg-booking-schedule-card__cancelled-notice"><span class="gg-badge gg-badge--cancelled">' . esc_html__( 'Cancelled', 'gather-grove-booking' ) . '</span></div>';
				}
				// Badges above title — mirrors the live render order (rule 117).
				if ( $show_badges ) {
					echo '<div class="gg-booking-schedule-card__badges">';
					echo '<span class="gg-badge gg-badge--type">' . esc_html( $card['type'] ) . '</span>';
					echo '<span class="gg-badge gg-badge--level">' . esc_html( $card['level'] ) . '</span>';
					echo '</div>';
				}
				// Course badge + session count — the live render_session_card()
				// shows both for an enrollment course, and the calendar preview
				// already did. The card surface (the DEFAULT preview) drew
				// neither, so both switches did nothing where studios work.
				if ( ! empty( $card['is_course'] ) ) {
					$card_course_bits = [];
					if ( 'yes' === ( $settings['show_course_badge'] ?? 'yes' ) ) {
						$card_course_bits[] = '<span class="gg-badge gg-badge--course">' . esc_html__( 'Course', 'gather-grove-booking' ) . '</span>';
					}
					if ( 'yes' === ( $settings['show_session_count'] ?? 'yes' ) && ! empty( $card['course_total'] ) ) {
						$card_course_bits[] = '<span class="gg-booking-schedule-card__session-count">' . esc_html( sprintf(
							/* translators: %d: number of sessions in the course. */
							_n( '%d session', '%d sessions', (int) $card['course_total'], 'gather-grove-booking' ),
							(int) $card['course_total']
						) ) . '</span>';
					}
					if ( $card_course_bits ) {
						echo wp_kses( '<div class="gg-booking-schedule-card__course">' . implode( ' ', $card_course_bits ) . '</div>', \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
					}
				}
				echo '<h3 class="gg-booking-schedule-card__title">' . esc_html( $card['class_name'] ) . '</h3>';
				echo '<div class="gg-booking-schedule-card__meta">';
				// Date / Time / Duration gate independently — mirrors the live
				// render_session_card() __when div (rule 117 / feedback #3).
				$card_when_parts = [];
				if ( $show_date ) {
					$card_when_parts[] = (string) $card['date'];
				}
				if ( $show_time ) {
					$card_when_parts[] = (string) $card['time_short'];
				}
				if ( $show_duration ) {
					$card_when_parts[] = (string) $card['duration'];
				}
				if ( $card_when_parts ) {
					echo '<div class="gg-booking-schedule-card__when">' . esc_html( implode( ' · ', $card_when_parts ) ) . '</div>';
				}
				// Class names must match the LIVE card (render_session_card), which
				// wraps these in __instructor / __location divs. The mock used bare
				// <span>s, so the Instructor and Location style controls — colour,
				// typography, link hover — targeted classes the canvas never drew
				// and appeared to do nothing. The live page styled correctly all
				// along; only the preview was wrong.
				if ( $show_instructor ) {
					echo '<div class="gg-booking-schedule-card__instructor">' . esc_html( $card['instructor'] ) . '</div>';
				}
				if ( $show_location ) {
					echo '<div class="gg-booking-schedule-card__location">' . esc_html( $card['location'] ) . '</div>';
				}
				// Room — mirrors the live render_session_card() room div (inside
				// .meta, below location). Gated on show_room + a non-empty room.
				if ( $show_room && '' !== ( $card['room'] ?? '' ) ) {
					echo '<div class="gg-booking-schedule-card__room">' . esc_html( (string) $card['room'] ) . '</div>';
				}
				echo '</div>';
				// NO description here. 1.143.6 added one so `Show Description`
				// would visibly do something on the card and list surfaces — but
				// the LIVE card and list never render a description (only the
				// calendar popover does, which is what the control's own help
				// text says and what its single style control targets:
				// `.gg-booking-cal-popover__desc`). So the canvas was promising
				// a line the published page would not print. A preview that
				// shows MORE than the live render is the same defect as one
				// that shows less.
				if ( $show_price && ! $is_cancelled ) {
					echo '<div class="gg-booking-schedule-card__price">' . esc_html( $card['price'] ) . '</div>';
				}
				if ( $show_capacity && ! $is_cancelled ) {
					if ( $card['is_full'] ) {
						echo '<div class="gg-booking-schedule-card__capacity gg-booking-schedule-card__capacity--full">' . esc_html__( 'Full', 'gather-grove-booking' ) . '</div>';
					} else {
						echo '<div class="gg-booking-schedule-card__capacity">' . esc_html(
							sprintf(
								/* translators: %d: seats remaining */
								_n( '%d spot left', '%d spots left', $card['seats_remaining'], 'gather-grove-booking' ),
								$card['seats_remaining']
							)
						) . '</div>';
					}
				}
				if ( $is_cancelled ) {
					echo '<div class="gg-booking-schedule-card__actions"><span class="gg-badge gg-badge--cancelled">' . esc_html__( 'Cancelled', 'gather-grove-booking' ) . '</span></div>';
				} elseif ( ! empty( $card['is_past'] ) ) {
					// Mirrors the live render: a session that already happened
					// offers no Book button. There is deliberately no
					// `--past` modifier class — none exists in the stylesheet,
					// and inventing one here would put a hook in the markup
					// that styles nothing.
					echo '<div class="gg-booking-schedule-card__actions"><span class="gg-badge gg-badge--neutral">' . esc_html__( 'Finished', 'gather-grove-booking' ) . '</span></div>';
				} elseif ( $card['is_full'] ) {
					echo '<div class="gg-booking-schedule-card__actions"><button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--full">' . esc_html( $full_label ) . '</button></div>';
				} else {
					echo '<div class="gg-booking-schedule-card__actions"><button type="button" class="gg-booking-btn gg-booking-btn--primary gg-booking-btn--full">' . esc_html( $book_label ) . '</button></div>';
				}
				echo '</div>';
				echo '</div>';
			}

			// Course (enrollment) preview card — shown only in the Course sample
			// state so studios can style the Course badge / date range / session
			// count / Enroll button in isolation (rule 117 / feedback #4).
			

			echo '</div>';
		}

		// Pagination preview — mocks 3 page links so the Pagination Style
		// controls preview live. Hidden in calendar mode (FullCalendar
		// owns its own date navigation). Use the same .gg-booking-schedule-
		// pagination markup as the live render_pagination() so all
		// styling rules apply identically.
		if ( 'card' === $surface || 'list' === $surface ) {
			echo '<nav class="gg-booking-schedule-pagination" aria-label="' . esc_attr__( 'Schedule pagination preview', 'gather-grove-booking' ) . '">';
			echo '<a class="gg-booking-schedule-pagination__page gg-booking-schedule-pagination__nav" href="#" aria-label="' . esc_attr__( 'Previous page', 'gather-grove-booking' ) . '">&lsaquo;</a>';
			echo '<a class="gg-booking-schedule-pagination__page" href="#">1</a>';
			echo '<span class="gg-booking-schedule-pagination__gap" aria-hidden="true">&hellip;</span>';
			echo '<a class="gg-booking-schedule-pagination__page" href="#">2</a>';
			echo '<a class="gg-booking-schedule-pagination__page is-active" href="#">3</a>';
			echo '<a class="gg-booking-schedule-pagination__page" href="#">4</a>';
			echo '<span class="gg-booking-schedule-pagination__gap" aria-hidden="true">&hellip;</span>';
			echo '<a class="gg-booking-schedule-pagination__page" href="#">12</a>';
			echo '<a class="gg-booking-schedule-pagination__page gg-booking-schedule-pagination__nav" href="#" aria-label="' . esc_attr__( 'Next page', 'gather-grove-booking' ) . '">&rsaquo;</a>';
			echo '</nav>';
		}

		// Empty-state preview — labelled so studios know it only renders
		// on the live frontend when a query returns 0 results. Uses the
		// same .gg-booking-schedule__empty class as the live render so Empty
		// State Style controls preview accurately.
		$empty_preview_text = (string) ( $settings['no_classes_text'] ?? '' );
		if ( '' === $empty_preview_text ) {
			$empty_preview_text = sprintf(
				/* translators: %s: the studio's plural class label, lowercase (e.g. "classes", "sessions") */
				__( 'No %s match the selected filters.', 'gather-grove-booking' ),
				mb_strtolower( LabelHelper::class_plural() )
			);
		}
		if ( ! $is_popover_surface ) {
			echo '<div class="gg-booking-editor-placeholder__empty-preview-wrap">';
			if ( $this->gg_show_editor_hint() ) {
				echo '<div class="gg-booking-editor-placeholder__preview-label">' . esc_html__( 'Empty state preview (shown when no classes match)', 'gather-grove-booking' ) . '</div>';
			}
			echo '<p class="gg-booking-schedule__empty">' . esc_html( $empty_preview_text ) . '</p>';
			echo '</div>';
		}

		echo '</div>'; // .gg-booking-schedule
		echo '</div>'; // .gg-booking-widget-inner
	}

	/**
	 * Renders a static filter-bar mock for the editor placeholder. Uses the
	 * exact same .gg-booking-schedule-filters / .gg-booking-schedule-filters__field markup
	 * as render_filter_bar() so the Filter Bar Style controls preview live.
	 * Disabled selects with sample option text — no real taxonomy queries
	 * (the editor doesn't need them).
	 *
	 * @param array<string, mixed> $settings
	 */
	private function render_editor_filter_placeholder( array $settings ): void {
		echo '<form class="gg-booking-schedule-filters">';

		$mock_fields = [
			'show_type_filter'      => [ __( 'Type', 'gather-grove-booking' ),       __( 'All Types', 'gather-grove-booking' ) ],
			'show_level_filter'     => [ __( 'Level', 'gather-grove-booking' ),      __( 'All Levels', 'gather-grove-booking' ) ],
			'filter_by_category'    => [ __( 'Category', 'gather-grove-booking' ),   __( 'All categories', 'gather-grove-booking' ) ],
			'filter_by_instructor'  => [ LabelHelper::instructor_singular(), self::all_instructors_label() ],
			'filter_by_location'    => [ __( 'Location', 'gather-grove-booking' ),   __( 'All locations', 'gather-grove-booking' ) ],
			'filter_by_room'        => [ __( 'Room', 'gather-grove-booking' ),       __( 'All rooms', 'gather-grove-booking' ) ],
		];

		// Search is a text input, not a select, so it is not in $mock_fields —
		// and it was simply missing from the preview altogether. The Filter Bar
		// style controls already target `.gg-booking-schedule-filters__search`,
		// so a studio could style a search box the canvas never drew. Mirrors
		// the live markup in render_date_filter(), honouring the same custom
		// placeholder control.
		if ( 'yes' === ( $settings['show_search_filter'] ?? '' ) ) {
			$search_placeholder = '' !== trim( (string) ( $settings['search_placeholder'] ?? '' ) )
				? (string) $settings['search_placeholder']
				: __( 'Search classes…', 'gather-grove-booking' );
			echo '<label class="gg-booking-schedule-filters__field gg-booking-schedule-filters__field--search"><span>'
				. esc_html__( 'Search', 'gather-grove-booking' ) . '</span>';
			echo '<input type="search" class="gg-booking-schedule-filters__search" placeholder="'
				. esc_attr( $search_placeholder ) . '" autocomplete="off" disabled>';
			echo '</label>';
		}

		foreach ( $mock_fields as $toggle_key => $labels ) {
			if ( 'yes' !== ( $settings[ $toggle_key ] ?? '' ) ) {
				continue;
			}
			[ $label, $placeholder ] = $labels;
			echo '<label class="gg-booking-schedule-filters__field"><span>' . esc_html( $label ) . '</span>';
			echo '<select disabled><option>' . esc_html( $placeholder ) . '</option></select></label>';
		}

		echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary">' . esc_html__( 'Filter', 'gather-grove-booking' ) . '</button>';
		echo '</form>';

		// Date filter mock (when enabled). Mirrors the live render_date_filter()
		// EXACTLY (rule 117), INCLUDING which of its two halves the studio's
		// `date_filter_style` actually shows: the all/today/week/month buttons,
		// the same <a data-gg-booking-date-btn> element type (not a <button>),
		// the configured default range as the active pill, and the From/To
		// picker form. href="#" and `disabled` keep the editor preview inert.
		//
		// The picker used to be skipped as "stylistically identical to a normal
		// form input" — but it carries four style controls of its own (text,
		// background, border, placeholder), all conditioned on
		// `date_filter_style` being datepicker/both and all targeting
		// `.gg-booking-schedule-date-filter__picker input[type="date"]`. So a
		// studio that switched to the picker got four colour controls acting on
		// an element the canvas never drew — the same defect as the search box
		// in 1.143.5. Worse, the mock drew BUTTONS even in `datepicker` mode,
		// where the live page draws none.
		if ( 'yes' === ( $settings['show_date_filter'] ?? '' ) ) {
			$date_style = (string) ( $settings['date_filter_style'] ?? 'buttons' );
			echo '<div class="gg-booking-schedule-date-filter">';
			if ( in_array( $date_style, [ 'buttons', 'both' ], true ) ) {
				echo '<div class="gg-booking-schedule-date-filter__buttons">';
				$ranges = [
					'all'   => __( 'All', 'gather-grove-booking' ),
					'today' => __( 'Today', 'gather-grove-booking' ),
					'week'  => __( 'This Week', 'gather-grove-booking' ),
					'month' => __( 'This Month', 'gather-grove-booking' ),
				];
				$active_range = (string) ( $settings['default_date_range'] ?? 'all' );
				foreach ( $ranges as $key => $label ) {
					$active_class = $key === $active_range ? ' gg-booking-date-btn--active' : '';
					echo '<a href="#" class="gg-booking-date-btn' . esc_attr( $active_class ) . '" data-gg-booking-date-btn="true">' . esc_html( $label ) . '</a>';
				}
				echo '</div>';
			}
			if ( in_array( $date_style, [ 'datepicker', 'both' ], true ) ) {
				// Same element order as the live picker form: From, To, Filter.
				echo '<form class="gg-booking-schedule-date-filter__picker" onsubmit="return false;">';
				printf(
					'<label>%1$s <input type="date" name="date_from" disabled></label>',
					esc_html__( 'From', 'gather-grove-booking' )
				);
				printf(
					'<label>%1$s <input type="date" name="date_to" disabled></label>',
					esc_html__( 'To', 'gather-grove-booking' )
				);
				echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary" disabled>' . esc_html__( 'Filter', 'gather-grove-booking' ) . '</button>';
				echo '</form>';
			}
			echo '</div>';
		}
	}

	/**
	 * Fetches sessions matching the supplied filters. Result is cached in a
	 * transient for self::CACHE_TTL seconds, keyed by an md5 of the args.
	 *
	 * @param array<string, mixed> $args
	 *
	 * @return array{rows: array<int, object>, total: int}
	 */
	private function get_sessions( array $args ): array {
		$cache_key = self::CACHE_PREFIX . md5( serialize( $args ) );
		$cached    = get_transient( $cache_key );

		if ( false !== $cached && is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;

		// Shared filter/status/date/private composition — the literal form of
		// SessionQuery::compile(): ONE fixed statement with every optional
		// filter bound as a ( flag = 0 OR … ) pair, so $wpdb->prepare() receives
		// a literal string (wp.org PreparedSQL). This WHERE is written
		// identically in ScheduleFragmentController / SessionsCalendarController
		// (which add the search clause) and SessionsListWidget — keep them in
		// step. The count + rows queries JOIN postmeta as pm_private so the
		// private-listing exclusion applies — this closes the gap where the
		// Schedule widget's initial server render previously surfaced private
		// classes (rule 128; the fragment/list/calendar paths already excluded
		// them). Taxonomy filters resolve through
		// SessionQuery::class_ids_for_term() (cascading to child terms) to a
		// class-id list; an active filter with no classes matches nothing
		// (FIND_IN_SET against '' is 0).
		$show_cancelled = ! empty( $args['show_cancelled'] );
		$status_csv     = $show_cancelled ? 'scheduled,cancelled' : 'scheduled';
		$start_utc      = DateTimeHelper::db_lower_bound( (string) ( $args['start_utc'] ?? '' ) );
		$end_utc        = DateTimeHelper::db_upper_bound( (string) ( $args['end_utc'] ?? '' ) );
		$q_instructor   = max( 0, (int) ( $args['instructor_id'] ?? 0 ) );
		$q_location     = max( 0, (int) ( $args['location_id'] ?? 0 ) );
		$q_room         = max( 0, (int) ( $args['room_id'] ?? 0 ) );
		$q_category     = max( 0, (int) ( $args['category_id'] ?? 0 ) );
		$q_type         = max( 0, (int) ( $args['type_id'] ?? 0 ) );
		$q_level        = max( 0, (int) ( $args['level_id'] ?? 0 ) );
		$category_csv   = implode( ',', SessionQuery::class_ids_for_term( $q_category, 'ggrove_class_category' ) );
		$type_csv       = implode( ',', SessionQuery::class_ids_for_term( $q_type, 'ggrove_class_type' ) );
		$level_csv      = implode( ',', SessionQuery::class_ids_for_term( $q_level, 'ggrove_class_level' ) );

		// Course collapse (feedback #4): when on, keep only the earliest in-window
		// session of each enrollment-mode class so a multi-session course renders
		// as a single row. pm_mode is joined in both queries; the NOT-EXISTS is
		// scoped to the same window + status as the outer query, so an in-progress
		// course still surfaces its earliest UPCOMING session (not nothing). The
		// whole clause rides on a bound flag ( %d = 0 OR … ) — collapse_courses
		// is always false in the free build (control stripped, no enrollment
		// classes), so this is inert there.
		$collapse = ! empty( $args['collapse_courses'] ) ? 1 : 0;

		// Total count for pagination.
		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*)
				 FROM %i s
				 INNER JOIN {$wpdb->posts} p ON s.class_id = p.ID AND p.post_status = 'publish'
				 LEFT JOIN {$wpdb->postmeta} pm_private ON p.ID = pm_private.post_id AND pm_private.meta_key = 'gg_class_is_private'
				 LEFT JOIN {$wpdb->postmeta} pm_mode ON p.ID = pm_mode.post_id AND pm_mode.meta_key = 'gg_class_mode'
				 WHERE FIND_IN_SET( s.status, %s )
				   AND s.start_datetime >= %s
				   AND s.start_datetime <= %s
				   AND ( %d = 0 OR s.instructor_id = %d )
				   AND ( %d = 0 OR s.location_id = %d )
				   AND ( %d = 0 OR s.room_id = %d )
				   AND ( %d = 0 OR FIND_IN_SET( s.class_id, %s ) )
				   AND ( %d = 0 OR FIND_IN_SET( s.class_id, %s ) )
				   AND ( %d = 0 OR FIND_IN_SET( s.class_id, %s ) )
				   AND ( pm_private.meta_value IS NULL OR pm_private.meta_value != '1' )
				   AND ( %d = 0 OR pm_mode.meta_value <> 'enrollment' OR pm_mode.meta_value IS NULL OR NOT EXISTS (
				         SELECT 1 FROM %i s2
				         WHERE s2.class_id = s.class_id
				           AND FIND_IN_SET( s2.status, %s )
				           AND s2.start_datetime < s.start_datetime
				           AND s2.start_datetime >= %s
				           AND s2.start_datetime <= %s
				   ) )",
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
				$collapse,
				DbTables::sessions(),
				$status_csv,
				$start_utc,
				$end_utc
			)
		);

		// Page query. The course_* fields drive feedback #4's mode-aware render
		// (badge / range / session count / Enroll button); unused in the free
		// build (no enrollment classes), where the extra joins are harmless.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT s.*,
					p.post_title AS class_name,
					pm_color.meta_value AS class_color,
					pm_price.meta_value AS class_price,
					pm_duration.meta_value AS class_duration,
					pm_mode.meta_value AS class_mode,
					pm_total.meta_value AS course_total_sessions,
					pm_dropin.meta_value AS course_allow_dropin,
					(
						SELECT MAX(s3.start_datetime) FROM %i s3
						WHERE s3.class_id = s.class_id AND s3.status = 'scheduled'
					) AS course_end_datetime,
					ip.post_title AS instructor_name,
					lp.post_title AS location_name,
					rp.post_title AS room_name,
					im.meta_value AS instructor_photo_id
				 FROM %i s
				 INNER JOIN {$wpdb->posts} p ON s.class_id = p.ID AND p.post_status = 'publish'
				 LEFT JOIN {$wpdb->postmeta} pm_private ON p.ID = pm_private.post_id AND pm_private.meta_key = 'gg_class_is_private'
				 LEFT JOIN {$wpdb->postmeta} pm_mode ON p.ID = pm_mode.post_id AND pm_mode.meta_key = 'gg_class_mode'
				 LEFT JOIN {$wpdb->postmeta} pm_color
					ON p.ID = pm_color.post_id AND pm_color.meta_key = 'gg_class_color'
				 LEFT JOIN {$wpdb->postmeta} pm_price
					ON p.ID = pm_price.post_id AND pm_price.meta_key = 'gg_class_price_dropin'
				 LEFT JOIN {$wpdb->postmeta} pm_duration
					ON p.ID = pm_duration.post_id AND pm_duration.meta_key = 'gg_class_duration_minutes'
				 LEFT JOIN {$wpdb->postmeta} pm_total
					ON p.ID = pm_total.post_id AND pm_total.meta_key = 'gg_class_total_sessions'
				 LEFT JOIN {$wpdb->postmeta} pm_dropin
					ON p.ID = pm_dropin.post_id AND pm_dropin.meta_key = 'gg_class_allow_dropin_alongside_enrollment'
				 LEFT JOIN {$wpdb->posts} ip ON s.instructor_id = ip.ID
				 LEFT JOIN {$wpdb->posts} lp ON s.location_id = lp.ID
				 LEFT JOIN {$wpdb->posts} rp ON s.room_id = rp.ID
				 LEFT JOIN {$wpdb->postmeta} im
					ON s.instructor_id = im.post_id AND im.meta_key = 'gg_instructor_photo_id'
				 WHERE FIND_IN_SET( s.status, %s )
				   AND s.start_datetime >= %s
				   AND s.start_datetime <= %s
				   AND ( %d = 0 OR s.instructor_id = %d )
				   AND ( %d = 0 OR s.location_id = %d )
				   AND ( %d = 0 OR s.room_id = %d )
				   AND ( %d = 0 OR FIND_IN_SET( s.class_id, %s ) )
				   AND ( %d = 0 OR FIND_IN_SET( s.class_id, %s ) )
				   AND ( %d = 0 OR FIND_IN_SET( s.class_id, %s ) )
				   AND ( pm_private.meta_value IS NULL OR pm_private.meta_value != '1' )
				   AND ( %d = 0 OR pm_mode.meta_value <> 'enrollment' OR pm_mode.meta_value IS NULL OR NOT EXISTS (
				         SELECT 1 FROM %i s2
				         WHERE s2.class_id = s.class_id
				           AND FIND_IN_SET( s2.status, %s )
				           AND s2.start_datetime < s.start_datetime
				           AND s2.start_datetime >= %s
				           AND s2.start_datetime <= %s
				   ) )
				 ORDER BY s.start_datetime ASC
				 LIMIT %d OFFSET %d",
				DbTables::sessions(),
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
				$collapse,
				DbTables::sessions(),
				$status_csv,
				$start_utc,
				$end_utc,
				(int) $args['per_page'],
				(int) $args['offset']
			)
		);

		$result = [
			'rows'  => is_array( $rows ) ? $rows : [],
			'total' => $total,
		];

		set_transient( $cache_key, $result, self::CACHE_TTL );

		return $result;
	}

	/**
	 * @param array<string, mixed> $settings
	 */
	private function render_filter_bar(
		array $settings,
		int $category_id,
		int $instructor_id,
		int $location_id,
		int $type_id = 0,
		int $level_id = 0,
		string $calendar_container_id = '',
		string $widget_uid = '',
		int $room_id = 0
	): void {
		if ( '' !== $calendar_container_id ) {
			// Calendar mode — read live from URL params.
			$category_id   = absint( $_GET['gg_category']   ?? $category_id );   // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$instructor_id = absint( $_GET['ggrove_instructor'] ?? $instructor_id ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$location_id   = absint( $_GET['ggrove_location']   ?? $location_id );   // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$room_id       = absint( $_GET['ggrove_room']       ?? $room_id );       // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$type_id       = absint( $_GET['gg_type']       ?? $type_id );       // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$level_id      = absint( $_GET['gg_level']      ?? $level_id );      // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}

		echo '<form class="gg-booking-schedule-filters" method="get" action="' . esc_url( strtok( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) ), '?' ) ) . '"'
			. ( $calendar_container_id ? ' data-gg-booking-calendar-target="' . esc_attr( $calendar_container_id ) . '"' : '' )
			. ' data-gg-booking-calendar-filter="true"'
			. ( ( '' === $calendar_container_id && '' !== $widget_uid )
				? ' data-gg-booking-schedule-filter="true"'
					. ' data-gg-booking-target="' . esc_attr( $widget_uid ) . '-results"'
					. ' data-gg-booking-widget="' . esc_attr( $widget_uid ) . '"'
				: ''
			) . '>';

		$current_cal_view = sanitize_key( wp_unslash( $_GET['gg_cal_view'] ?? 'dayGridMonth' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$allowed_views    = [ 'dayGridMonth', 'timeGridWeek', 'listWeek' ];
		if ( ! in_array( $current_cal_view, $allowed_views, true ) ) {
			$current_cal_view = 'dayGridMonth';
		}
		echo '<input type="hidden" name="gg_cal_view" value="' . esc_attr( $current_cal_view ) . '">';

		// Preserve filter values for filters that are not exposed in this bar.
		$hidden_filters = [
			'gg_type'       => [ 'show_type_filter',    $type_id ],
			'gg_level'      => [ 'show_level_filter',   $level_id ],
			'gg_category'   => [ 'filter_by_category',  $category_id ],
			'ggrove_instructor' => [ 'filter_by_instructor', $instructor_id ],
			'ggrove_location'   => [ 'filter_by_location',  $location_id ],
			'ggrove_room'       => [ 'filter_by_room',      $room_id ],
		];
		foreach ( $hidden_filters as $param => $info ) {
			list( $toggle_key, $value ) = $info;
			if ( 'yes' !== ( $settings[ $toggle_key ] ?? '' ) && $value > 0 ) {
				echo '<input type="hidden" name="' . esc_attr( $param ) . '" value="' . esc_attr( (string) $value ) . '">';
			}
		}

		if ( 'yes' === ( $settings['show_search_filter'] ?? '' ) ) {
			$search_value = sanitize_text_field( wp_unslash( $_GET['gg_search'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$placeholder  = '' !== trim( (string) ( $settings['search_placeholder'] ?? '' ) )
				? (string) $settings['search_placeholder']
				: __( 'Search classes…', 'gather-grove-booking' );
			echo '<label class="gg-booking-schedule-filters__field gg-booking-schedule-filters__field--search"><span>' . esc_html__( 'Search', 'gather-grove-booking' ) . '</span>';
			echo '<input type="search" name="gg_search" class="gg-booking-schedule-filters__search" value="' . esc_attr( $search_value ) . '" placeholder="' . esc_attr( $placeholder ) . '" autocomplete="off">';
			echo '</label>';
		}

		if ( 'yes' === ( $settings['show_type_filter'] ?? '' ) ) {
			$type_terms = get_terms( [ 'taxonomy' => 'ggrove_class_type', 'hide_empty' => true ] );
			if ( ! is_wp_error( $type_terms ) && ! empty( $type_terms ) ) {
				echo '<label class="gg-booking-schedule-filters__field"><span>' . esc_html__( 'Type', 'gather-grove-booking' ) . '</span>';
				echo '<select name="gg_type">';
				echo '<option value="">' . esc_html__( 'All Types', 'gather-grove-booking' ) . '</option>';
				foreach ( $type_terms as $term ) {
					printf(
						'<option value="%1$d"%2$s>%3$s</option>',
						(int) $term->term_id,
						selected( $type_id, (int) $term->term_id, false ),
						esc_html( $term->name )
					);
				}
				echo '</select></label>';
			}
		}

		if ( 'yes' === ( $settings['show_level_filter'] ?? '' ) ) {
			$level_terms = get_terms( [ 'taxonomy' => 'ggrove_class_level', 'hide_empty' => true ] );
			if ( ! is_wp_error( $level_terms ) && ! empty( $level_terms ) ) {
				echo '<label class="gg-booking-schedule-filters__field"><span>' . esc_html__( 'Level', 'gather-grove-booking' ) . '</span>';
				echo '<select name="gg_level">';
				echo '<option value="">' . esc_html__( 'All Levels', 'gather-grove-booking' ) . '</option>';
				foreach ( $level_terms as $term ) {
					printf(
						'<option value="%1$d"%2$s>%3$s</option>',
						(int) $term->term_id,
						selected( $level_id, (int) $term->term_id, false ),
						esc_html( $term->name )
					);
				}
				echo '</select></label>';
			}
		}

		if ( 'yes' === ( $settings['filter_by_category'] ?? '' ) ) {
			echo '<label class="gg-booking-schedule-filters__field"><span>' . esc_html__( 'Category', 'gather-grove-booking' ) . '</span>';
			echo '<select name="gg_category">';
			echo '<option value="">' . esc_html__( 'All categories', 'gather-grove-booking' ) . '</option>';
			$terms = get_terms( [ 'taxonomy' => 'ggrove_class_category', 'hide_empty' => false ] );
			if ( ! is_wp_error( $terms ) ) {
				foreach ( $terms as $term ) {
					printf(
						'<option value="%1$d"%2$s>%3$s</option>',
						(int) $term->term_id,
						selected( $category_id, (int) $term->term_id, false ),
						esc_html( $term->name )
					);
				}
			}
			echo '</select></label>';
		}

		if ( 'yes' === ( $settings['filter_by_instructor'] ?? '' ) ) {
			$instructors = get_posts(
				[
					'post_type'      => 'ggrove_instructor',
					'posts_per_page' => -1,
					'post_status'    => 'publish',
					'orderby'        => 'title',
					'order'          => 'ASC',
				]
			);
			echo '<label class="gg-booking-schedule-filters__field"><span>' . esc_html( LabelHelper::instructor_singular() ) . '</span>';
			echo '<select name="ggrove_instructor">';
			echo '<option value="">' . esc_html( self::all_instructors_label() ) . '</option>';
			foreach ( $instructors as $instructor ) {
				printf(
					'<option value="%1$d"%2$s>%3$s</option>',
					(int) $instructor->ID,
					selected( $instructor_id, (int) $instructor->ID, false ),
					esc_html( get_the_title( $instructor ) )
				);
			}
			echo '</select></label>';
		}

		if ( 'yes' === ( $settings['filter_by_location'] ?? '' ) ) {
			$locations = get_posts(
				[
					'post_type'      => 'ggrove_location',
					'posts_per_page' => -1,
					'post_status'    => 'publish',
					'orderby'        => 'title',
					'order'          => 'ASC',
				]
			);
			echo '<label class="gg-booking-schedule-filters__field"><span>' . esc_html__( 'Location', 'gather-grove-booking' ) . '</span>';
			// Cascade trigger — when the Room filter is also visible, picking
			// a Location auto-hides rooms outside that location. The Room
			// <select> uses the same name ("ggrove_room") as the trigger's
			// data-room-target so the cascade JS (Stage 2) finds it.
			echo '<select name="ggrove_location" class="gg-booking-room-cascade-trigger" data-room-target="ggrove_room">';
			echo '<option value="">' . esc_html__( 'All locations', 'gather-grove-booking' ) . '</option>';
			foreach ( $locations as $location ) {
				printf(
					'<option value="%1$d"%2$s>%3$s</option>',
					(int) $location->ID,
					selected( $location_id, (int) $location->ID, false ),
					esc_html( get_the_title( $location ) )
				);
			}
			echo '</select></label>';
		}

		if ( 'yes' === ( $settings['filter_by_room'] ?? '' ) ) {
			$rooms_raw = get_posts(
				[
					'post_type'      => 'ggrove_room',
					'posts_per_page' => -1,
					'post_status'    => 'publish',
					'orderby'        => 'title',
					'order'          => 'ASC',
				]
			);
			echo '<label class="gg-booking-schedule-filters__field"><span>' . esc_html__( 'Room', 'gather-grove-booking' ) . '</span>';
			echo '<select name="ggrove_room" class="gg-booking-room-cascade-target">';
			// The "All rooms" sentinel uses data-location-id="0" so the
			// cascade JS always keeps it visible.
			echo '<option value="" data-location-id="0">' . esc_html__( 'All rooms', 'gather-grove-booking' ) . '</option>';
			foreach ( $rooms_raw as $room ) {
				$room_loc = (int) get_post_meta( (int) $room->ID, 'gg_room_location_id', true );
				printf(
					'<option value="%1$d" data-location-id="%2$d"%3$s>%4$s</option>',
					(int) $room->ID,
					(int) $room_loc,
					selected( $room_id, (int) $room->ID, false ),
					esc_html( get_the_title( $room ) )
				);
			}
			echo '</select></label>';
		}

		echo '<button type="submit" class="gg-booking-btn gg-booking-btn--secondary">' . esc_html__( 'Filter', 'gather-grove-booking' ) . '</button>';
		echo '</form>';
	}

	/**
	 * Renders the date filter (quick buttons and/or a custom date picker form).
	 *
	 * @param array<string, mixed> $settings   Widget settings.
	 * @param string               $date_range Currently active range key.
	 * @param string               $date_from  Custom range start (Y-m-d).
	 * @param string               $date_to    Custom range end (Y-m-d).
	 */
	private function render_date_filter( array $settings, string $date_range, string $date_from, string $date_to, string $widget_uid = '' ): void {
		$style = (string) ( $settings['date_filter_style'] ?? 'buttons' );

		echo '<div class="gg-booking-schedule-date-filter"'
			. ( '' !== $widget_uid
				? ' data-gg-booking-schedule-date-filter="true"'
					. ' data-gg-booking-target="' . esc_attr( $widget_uid ) . '-results"'
					. ' data-gg-booking-widget="' . esc_attr( $widget_uid ) . '"'
				: ''
			) . '>';

		if ( in_array( $style, [ 'buttons', 'both' ], true ) ) {
			$ranges = [
				'all'   => __( 'All', 'gather-grove-booking' ),
				'today' => __( 'Today', 'gather-grove-booking' ),
				'week'  => __( 'This Week', 'gather-grove-booking' ),
				'month' => __( 'This Month', 'gather-grove-booking' ),
			];

			echo '<div class="gg-booking-schedule-date-filter__buttons">';
			foreach ( $ranges as $value => $label ) {
				$active = $date_range === $value ? ' gg-booking-date-btn--active' : '';

				// Build a relative URL preserving all current params except the
				// date fields. Every query-string key + value is sanitized
				// individually (the query string is attacker-controlled) before
				// it is re-emitted into the link.
				$current_params = [];
				foreach ( $_GET as $key => $val ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
					if ( ! is_scalar( $val ) ) {
						continue;
					}
					$clean_key = sanitize_key( (string) $key );
					if ( '' === $clean_key || in_array( $clean_key, [ 'date_from', 'date_to', 'gg_page' ], true ) ) {
						continue;
					}
					$current_params[ $clean_key ] = sanitize_text_field( wp_unslash( (string) $val ) );
				}
				$current_params['date_range'] = $value;
				$url = '?' . http_build_query( $current_params );

				printf(
					'<a href="%1$s" class="gg-booking-date-btn%2$s" data-gg-booking-date-btn="true">%3$s</a>',
					esc_url( $url ),
					esc_attr( $active ),
					esc_html( $label )
				);
			}
			echo '</div>';
		}

		if ( in_array( $style, [ 'datepicker', 'both' ], true ) ) {
			echo '<form method="GET" class="gg-booking-schedule-date-filter__picker" action="' . esc_url( strtok( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) ), '?' ) ) . '">';

			$current_cal_view = sanitize_key( wp_unslash( $_GET['gg_cal_view'] ?? 'dayGridMonth' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$allowed_views    = [ 'dayGridMonth', 'timeGridWeek', 'listWeek' ];
			if ( ! in_array( $current_cal_view, $allowed_views, true ) ) {
				$current_cal_view = 'dayGridMonth';
			}
			echo '<input type="hidden" name="gg_cal_view" value="' . esc_attr( $current_cal_view ) . '">';

			// Preserve other GET params (excluding the date controls and pagination).
			$reserved = [ 'date_from', 'date_to', 'date_range', 'gg_page', 'gg_cal_view' ];
			foreach ( $_GET as $key => $val ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				if ( in_array( $key, $reserved, true ) ) {
					continue;
				}
				if ( ! is_scalar( $val ) ) {
					continue;
				}
				$clean_key = sanitize_key( (string) $key );
				$clean_val = sanitize_text_field( wp_unslash( (string) $val ) );
				if ( '' === $clean_key ) {
					continue;
				}
				printf(
					'<input type="hidden" name="%1$s" value="%2$s">',
					esc_attr( $clean_key ),
					esc_attr( $clean_val )
				);
			}

			echo '<input type="hidden" name="date_range" value="custom">';

			printf(
				'<label>%1$s <input type="date" name="date_from" value="%2$s"></label>',
				esc_html__( 'From', 'gather-grove-booking' ),
				esc_attr( $date_from )
			);

			printf(
				'<label>%1$s <input type="date" name="date_to" value="%2$s"></label>',
				esc_html__( 'To', 'gather-grove-booking' ),
				esc_attr( $date_to )
			);

			echo '<button type="submit" class="gg-booking-btn gg-booking-btn--secondary">' . esc_html__( 'Filter', 'gather-grove-booking' ) . '</button>';

			if ( 'custom' === $date_range && ( '' !== $date_from || '' !== $date_to ) ) {
				$clear_url = remove_query_arg( [ 'date_from', 'date_to', 'date_range' ] );
				printf(
					'<a href="%1$s" class="gg-booking-date-filter__clear">%2$s</a>',
					esc_url( $clear_url ),
					esc_html__( '✕ Clear', 'gather-grove-booking' )
				);
			}

			echo '</form>';
		}

		echo '</div>';
	}

	/**
	 * @param object               $row      Joined session row.
	 * @param array<string, mixed> $settings Widget settings.
	 */
	/**
	 * Formats a course's date range for display (feedback #4). Same day → a
	 * single date; same month → "Apr 14 – 18"; same year → "Apr 28 – May 2";
	 * otherwise "Dec 30, 2026 – Jan 2, 2027".
	 */
	private function format_course_date_range( \DateTimeInterface $start, ?\DateTimeInterface $end ): string {
		if ( null === $end || $end->format( 'Y-m-d' ) === $start->format( 'Y-m-d' ) ) {
			return DateTimeHelper::i18n_format( $start, 'M j' );
		}
		if ( $start->format( 'Y' ) !== $end->format( 'Y' ) ) {
			return DateTimeHelper::i18n_format( $start, 'M j, Y' ) . ' – ' . DateTimeHelper::i18n_format( $end, 'M j, Y' );
		}
		if ( $start->format( 'm' ) === $end->format( 'm' ) ) {
			return DateTimeHelper::i18n_format( $start, 'M j' ) . ' – ' . $end->format( 'j' );
		}
		return DateTimeHelper::i18n_format( $start, 'M j' ) . ' – ' . DateTimeHelper::i18n_format( $end, 'M j' );
	}

	/**
	 * Resolves a row's course_end_datetime (the course's MAX session start, from
	 * the get_sessions() subquery) to a local DateTimeInterface, or null.
	 * Feedback #4.
	 */
	private function row_course_end_local( object $row ): ?\DateTimeInterface {
		if ( empty( $row->course_end_datetime ) ) {
			return null;
		}
		try {
			return DateTimeHelper::to_local(
				DateTimeHelper::from_db( (string) $row->course_end_datetime ),
				DateTimeHelper::get_site_timezone()
			);
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	private function render_session_card( object $row, array $settings ): void {
		$capacity        = (int) $row->capacity;
		$seats_taken     = (int) $row->seats_taken;
		$is_unlimited    = CapacityService::is_unlimited( $capacity );
		$seats_remaining = max( 0, $capacity - $seats_taken );
		$is_full         = CapacityService::is_full( $capacity, $seats_taken );

		try {
			$start_dt = DateTimeHelper::from_db( (string) $row->start_datetime );
			$start_local = DateTimeHelper::to_local( $start_dt, DateTimeHelper::get_site_timezone() );
			$is_past  = ! DateTimeHelper::is_future( $start_dt );
		} catch ( \Throwable $e ) {
			$start_local = null;
			$is_past     = false;
		}

		$color        = ClassColorHelper::resolve( (int) $row->class_id );
		$is_cancelled = 'cancelled' === ( $row->status ?? '' );
		$card_class   = 'gg-booking-schedule-card' . ( $is_cancelled ? ' gg-booking-session--cancelled' : '' );

		// Course / Enrollment mode awareness (feedback #4). All false in the free
		// build (no enrollment classes exist + the controls are stripped).
		$is_course        = false;
		
		$course_collapsed = $is_course && 'yes' === ( $settings['collapse_courses'] ?? '' );
		$course_total     = (int) ( $row->course_total_sessions ?? 0 );
		if ( $is_course ) {
			$card_class .= ' gg-booking-schedule-card--course';
		}

		echo '<div class="' . esc_attr( $card_class ) . '" data-session-id="' . esc_attr( (string) $row->id ) . '">';
		echo '<div class="gg-booking-schedule-card__color-strip" style="background-color: ' . esc_attr( $color ) . ';"></div>';
		echo '<div class="gg-booking-schedule-card__body">';

		if ( $is_cancelled ) {
			echo '<div class="gg-booking-schedule-card__cancelled-notice"><span class="gg-badge gg-badge--cancelled">' . esc_html__( 'Cancelled', 'gather-grove-booking' ) . '</span></div>';
		}

		if ( 'yes' === ( $settings['show_class_image'] ?? '' ) ) {
			$image_source = (string) ( $settings['class_image_source'] ?? ClassMedia::SOURCE_FEATURED );
			$image_id     = ClassMedia::resolve_image_id( (int) $row->class_id, $image_source );
			if ( $image_id > 0 ) {
				echo '<div class="gg-booking-schedule-card__image">';
				echo wp_get_attachment_image( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					$image_id,
					'medium',
					false,
					[ 'class' => 'gg-booking-schedule-card__img' ]
				);
				echo '</div>';
			}
		}

		// Course (enrollment-mode) + Type + Level badges. Rendered ABOVE the
		// title to match the canonical card render order (rule 117 outside-in:
		// Image → Badges → Typography → …) shared with ClassCard. The Course
		// badge (feedback #4) leads the row and shows independently of show_badges.
		$show_course_badge = $is_course && 'yes' === ( $settings['show_course_badge'] ?? 'yes' );
		$type_terms        = [];
		$level_terms       = [];
		$age_terms         = [];
		if ( 'yes' === ( $settings['show_badges'] ?? 'yes' ) ) {
			$class_id_for_badges = (int) $row->class_id;
			$type_terms          = ClassTerms::get( $class_id_for_badges, 'ggrove_class_type' );
			$level_terms         = ClassTerms::get( $class_id_for_badges, 'ggrove_class_level' );
			$age_terms           = ClassTerms::get( $class_id_for_badges, 'ggrove_class_age' );
		}
		$has_type  = ! empty( $type_terms ) && ! is_wp_error( $type_terms );
		$has_level = ! empty( $level_terms ) && ! is_wp_error( $level_terms );
		$has_age   = ! empty( $age_terms ) && ! is_wp_error( $age_terms );
		if ( $show_course_badge || $has_type || $has_level || $has_age ) {
			echo '<div class="gg-booking-schedule-card__badges">';
			if ( $show_course_badge ) {
				$course_badge_text = (string) ( $settings['course_badge_text'] ?? '' );
				if ( '' === $course_badge_text ) {
					$course_badge_text = __( 'Course', 'gather-grove-booking' );
				}
				echo '<span class="gg-badge gg-badge--course">' . esc_html( $course_badge_text ) . '</span>';
			}
			if ( $has_type ) {
				echo '<span class="gg-badge gg-badge--type">' . esc_html( $type_terms[0]->name ) . '</span>';
			}
			if ( $has_level ) {
				echo '<span class="gg-badge gg-badge--level">' . esc_html( $level_terms[0]->name ) . '</span>';
			}
			if ( $has_age ) {
				echo '<span class="gg-badge gg-badge--age">' . esc_html( $age_terms[0]->name ) . '</span>';
			}
			echo '</div>';
		}

		$class_url = get_permalink( (int) $row->class_id );
		if ( $class_url ) {
			echo '<h3 class="gg-booking-schedule-card__title">';
			echo '<a href="' . esc_url( $class_url ) . '">' . esc_html( (string) $row->class_name ) . '</a>';
			echo '</h3>';
		} else {
			echo '<h3 class="gg-booking-schedule-card__title">' . esc_html( (string) $row->class_name ) . '</h3>';
		}

		echo '<div class="gg-booking-schedule-card__meta">';
		// Date / Time / Duration each gate independently (rule 117 / feedback #3).
		$show_date     = 'yes' === ( $settings['show_date'] ?? 'yes' );
		$show_time     = 'yes' === ( $settings['show_time'] ?? 'yes' );
		$show_duration = 'yes' === ( $settings['show_duration'] ?? 'yes' );
		if ( null !== $start_local ) {
			$date_format = (string) get_option( 'date_format', 'F j, Y' );
			$time_format = (string) get_option( 'time_format', 'g:i a' );
			$when_parts  = [];
			if ( $show_date ) {
				// Collapsed course → date RANGE across the course (feedback #4);
				// otherwise the single session date.
				$when_parts[] = $course_collapsed
					? $this->format_course_date_range( $start_local, $this->row_course_end_local( $row ) )
					: DateTimeHelper::wp_format( $start_local, $date_format );
			}
			if ( $show_time ) {
				$when_parts[] = DateTimeHelper::wp_format( $start_local, $time_format );
			}
			$duration = DateTimeHelper::session_duration_minutes(
				(string) $row->start_datetime,
				isset( $row->end_datetime ) ? (string) $row->end_datetime : null,
				(int) ( $row->class_duration ?? 0 )
			);
			if ( $show_duration && $duration > 0 ) {
				$when_parts[] = DurationFormatter::format( $duration );
			}
			if ( $when_parts ) {
				echo '<div class="gg-booking-schedule-card__when">' . esc_html( implode( ' · ', $when_parts ) ) . '</div>';
			}
		}

		// Session count for enrollment courses (feedback #4), e.g. "5 sessions".
		if ( $is_course && $course_total > 0 && 'yes' === ( $settings['show_session_count'] ?? 'yes' ) ) {
			echo '<div class="gg-booking-schedule-card__session-count">' . esc_html(
				sprintf(
					/* translators: %d: number of sessions in the course */
					_n( '%d session', '%d sessions', $course_total, 'gather-grove-booking' ),
					$course_total
				)
			) . '</div>';
		}

		if ( 'yes' === ( $settings['show_instructor'] ?? '' ) && ! empty( $row->instructor_name ) ) {
			echo '<div class="gg-booking-schedule-card__instructor">';
			$photo_id = (int) ( $row->instructor_photo_id ?? 0 );
			if ( $photo_id > 0 ) {
				echo wp_get_attachment_image( $photo_id, [ 32, 32 ], false, [ 'class' => 'gg-booking-schedule-card__instructor-photo' ] );
			}
			$instructor_url = get_permalink( (int) $row->instructor_id );
			if ( $instructor_url ) {
				echo '<a href="' . esc_url( $instructor_url ) . '">' . esc_html( (string) $row->instructor_name ) . '</a>';
			} else {
				echo '<span>' . esc_html( (string) $row->instructor_name ) . '</span>';
			}
			// Team Teaching: append "with B & C" when the session has co-instructors.
			$gg_co = \GatherGrove\Booking\Services\SessionInstructors::co_for_session_named( (int) $row->id );
			if ( ! empty( $gg_co ) ) {
				echo ' <span class="gg-booking-schedule-card__co-instructors">'
					. esc_html( \GatherGrove\Booking\Services\SessionInstructors::with_clause( array_column( $gg_co, 'name' ) ) )
					. '</span>';
			}
			echo '</div>';
		}

		if ( 'yes' === ( $settings['show_location'] ?? '' ) && ! empty( $row->location_name ) ) {
			$location_url = get_permalink( (int) $row->location_id );
			echo '<div class="gg-booking-schedule-card__location">';
			if ( $location_url ) {
				echo '<a href="' . esc_url( $location_url ) . '">' . esc_html( (string) $row->location_name ) . '</a>';
			} else {
				echo esc_html( (string) $row->location_name );
			}
			echo '</div>';
		}

		// Room — only rendered when the session has a room assigned and the
		// studio has opted in via show_room. Renders below the location since
		// rooms are a subdivision of location.
		if ( 'yes' === ( $settings['show_room'] ?? '' ) && ! empty( $row->room_name ) ) {
			$room_url = get_permalink( (int) $row->room_id );
			echo '<div class="gg-booking-schedule-card__room">';
			if ( $room_url ) {
				echo '<a href="' . esc_url( $room_url ) . '">' . esc_html( (string) $row->room_name ) . '</a>';
			} else {
				echo esc_html( (string) $row->room_name );
			}
			echo '</div>';
		}
		echo '</div>'; // .meta

		// Price renders above Capacity — outside-in order, matching the list view
		// and the editor placeholder card (v1.0.9 standardisation; previously the
		// live card rendered capacity-then-price, mismatching its own placeholder).
		$price_display = ClassPrice::display( (int) ( $row->class_id ?? 0 ) );
		if ( 'yes' === ( $settings['show_price'] ?? '' ) && '' !== $price_display ) {
			echo '<div class="gg-booking-schedule-card__price">' . esc_html( $price_display ) . '</div>';
		}

		if ( 'yes' === ( $settings['show_capacity'] ?? '' ) ) {
			if ( $is_full ) {
				echo '<div class="gg-booking-schedule-card__capacity gg-booking-schedule-card__capacity--full">' . esc_html__( 'Full', 'gather-grove-booking' ) . '</div>';
			} elseif ( $is_unlimited ) {
				echo '<div class="gg-booking-schedule-card__capacity">' . esc_html__( 'Open', 'gather-grove-booking' ) . '</div>';
			} else {
				echo '<div class="gg-booking-schedule-card__capacity" data-seats-remaining="' . esc_attr( (string) $seats_remaining ) . '">' . esc_html(
					sprintf(
						/* translators: %d: seats remaining */
						_n( '%d spot left', '%d spots left', $seats_remaining, 'gather-grove-booking' ),
						$seats_remaining
					)
				) . '</div>';
			}
		}

		if ( $is_cancelled ) {
			echo '<div class="gg-booking-schedule-card__actions">';
			echo '<span class="gg-badge gg-badge--cancelled">' . esc_html__( 'Cancelled', 'gather-grove-booking' ) . '</span>';
			echo '</div>';
		} elseif ( ! $is_past ) {
			if ( $is_course && ! self::course_enrollment_open( (int) $row->class_id ) ) {
				// Registration window closed — say so up front instead of an
				// Enroll CTA that dead-ends on "Enrollment for this course has
				// closed" inside the panel. Mirrors the calendar popover.
				echo '<div class="gg-booking-schedule-card__actions">';
				echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--full" disabled>'
					. esc_html__( 'Enrollment closed', 'gather-grove-booking' ) . '</button>';
				echo '</div>';
				echo '</div>'; // .body
				echo '</div>'; // .card
				return;
			}
			if ( $is_course ) {
				// Enroll CTA for courses (feedback #4). "Enroll — N sessions"
				// when the count is shown. Routes to the booking page where the
				// enrollment panel (and its own Stripe flow) lives.
				$button_label = (string) ( $settings['enroll_button_text'] ?? '' );
				if ( '' === $button_label ) {
					$button_label = __( 'Enroll', 'gather-grove-booking' );
				}
				if ( $course_total > 0 && 'yes' === ( $settings['show_session_count'] ?? 'yes' ) ) {
					$button_label = sprintf(
						/* translators: 1: Enroll label, 2: number of sessions */
						_n( '%1$s — %2$d session', '%1$s — %2$d sessions', $course_total, 'gather-grove-booking' ),
						$button_label,
						$course_total
					);
				}
			} else {
				$button_label = $is_full
					? (string) ( $settings['full_button_text'] ?? __( 'Join Waitlist', 'gather-grove-booking' ) )
					: (string) ( $settings['book_button_text'] ?? __( 'Book Now', 'gather-grove-booking' ) );
			}

			$booking_url  = \GatherGrove\Booking\Elementor\Support\BookHref::base( $this->resolve_booking_page_url( $settings ), 'modal' === ( $settings['book_button_behavior'] ?? 'modal' ), (int) $row->class_id );
			$button_class = ( $is_full && ! $is_course ) ? 'gg-booking-btn gg-booking-btn--secondary gg-booking-btn--full' : 'gg-booking-btn gg-booking-btn--primary gg-booking-btn--full';

			echo '<div class="gg-booking-schedule-card__actions">';

			if ( '' === $booking_url ) {
				printf(
					'<button type="button" class="%1$s" disabled title="%2$s">%3$s</button>',
					esc_attr( $button_class ),
					esc_attr__( 'Booking page not configured', 'gather-grove-booking' ),
					esc_html( $button_label )
				);
			} else {
				$session_handle      = ! empty( $row->uuid ) ? (string) $row->uuid : (int) $row->id;
				$session_booking_url = add_query_arg( 'session_id', $session_handle, $booking_url );
				// Modal Arc (A1c + enrollment popup): when modal mode is on, the
				// delegated handler in gather-grove-booking-core.js intercepts the
				// click and opens the booking modal. The href stays a real
				// booking-page link so JS-off visitors (and a failed modal fetch)
				// fall back to it. Courses open the modal too — the booking-form
				// fragment short-circuits to the enrollment panel for an
				// enrollment-mode session, mounting its own Stripe flow inside the
				// modal via GGBookingForm.mount() → GGEnrollmentForm.mount().
				$modal_attr = ( 'modal' === ( $settings['book_button_behavior'] ?? 'modal' ) ) ? ' data-gg-modal="1"' : '';
				echo wp_kses( sprintf(
					'<a href="%1$s" class="%2$s" data-session-id="%3$d" data-action="%4$s"%6$s>%5$s</a>',
					esc_url( $session_booking_url ),
					esc_attr( $button_class ),
					(int) $row->id,
					$is_course ? 'enroll' : ( $is_full ? 'waitlist' : 'book' ),
					esc_html( $button_label ),
					$modal_attr
				), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
			}

			echo '</div>';
		}

		echo '</div>'; // .body
		echo '</div>'; // .card
	}

	/**
	 * Renders a single session row in list view.
	 *
	 * Uses the same .gg-booking-sessions-list markup as SessionsListWidget for
	 * consistent styling when both widgets appear on the same page.
	 *
	 * @param object               $row      Session row with joined data.
	 * @param array<string, mixed> $settings Widget settings.
	 */
	private function render_list_item( object $row, array $settings ): void {
		$capacity        = (int) $row->capacity;
		$seats_taken     = (int) $row->seats_taken;
		$is_unlimited    = CapacityService::is_unlimited( $capacity );
		$seats_remaining = max( 0, $capacity - $seats_taken );
		$is_full         = CapacityService::is_full( $capacity, $seats_taken );

		$class_color = ClassColorHelper::resolve( (int) $row->class_id );

		try {
			$dt    = DateTimeHelper::from_db( (string) $row->start_datetime );
			$local = DateTimeHelper::to_local( $dt, DateTimeHelper::get_site_timezone() );
		} catch ( \Throwable $e ) {
			$local = null;
		}

		$duration     = DateTimeHelper::session_duration_minutes(
			(string) $row->start_datetime,
			isset( $row->end_datetime ) ? (string) $row->end_datetime : null,
			(int) ( $row->class_duration ?? 0 )
		);
		$is_cancelled = 'cancelled' === ( $row->status ?? '' );
		$item_class   = 'gg-booking-sessions-list__item' . ( $is_cancelled ? ' gg-booking-session--cancelled' : '' );

		// Course / Enrollment mode awareness (feedback #4). All false in free.
		$is_course        = false;
		
		$course_collapsed = $is_course && 'yes' === ( $settings['collapse_courses'] ?? '' );
		$course_total     = (int) ( $row->course_total_sessions ?? 0 );
		if ( $is_course ) {
			$item_class .= ' gg-booking-sessions-list__item--course';
		}

		echo '<div class="' . esc_attr( $item_class ) . '" style="border-left-color: ' . esc_attr( $class_color ) . ';" data-session-id="' . esc_attr( (string) $row->id ) . '">';

		// IMAGE BLOCK (optional — mirrors the editor placeholder + Cards behavior).
		if ( 'yes' === ( $settings['show_class_image'] ?? '' ) ) {
			$image_source = (string) ( $settings['class_image_source'] ?? ClassMedia::SOURCE_FEATURED );
			$image_id     = ClassMedia::resolve_image_id( (int) $row->class_id, $image_source );
			if ( $image_id > 0 ) {
				echo '<div class="gg-booking-sessions-list__image">';
				echo wp_get_attachment_image( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					$image_id,
					'thumbnail',
					false,
					[ 'class' => 'gg-booking-sessions-list__img' ]
				);
				echo '</div>';
			}
		}

		// DATE BLOCK. Date / Time / Duration each gate independently (rule 117 /
		// feedback #3). Day-of-week + date ride the date toggle together.
		$show_date     = 'yes' === ( $settings['show_date'] ?? 'yes' );
		$show_time     = 'yes' === ( $settings['show_time'] ?? 'yes' );
		$show_duration = 'yes' === ( $settings['show_duration'] ?? 'yes' );
		echo '<div class="gg-booking-sessions-list__date-block">';
		if ( $local ) {
			if ( $show_date ) {
				if ( $course_collapsed ) {
					// Collapsed course → date RANGE (no single weekday, since the
					// course spans several days). Feedback #4.
					echo '<span class="gg-booking-sessions-list__date">' . esc_html( $this->format_course_date_range( $local, $this->row_course_end_local( $row ) ) ) . '</span>';
				} else {
					echo '<span class="gg-booking-sessions-list__day">' . esc_html( DateTimeHelper::i18n_format( $local, 'l' ) ) . '</span>';
					echo '<span class="gg-booking-sessions-list__date">' . esc_html( DateTimeHelper::i18n_format( $local, 'F j' ) ) . '</span>';
				}
			}
			if ( $show_time ) {
				echo '<span class="gg-booking-sessions-list__time">' . esc_html( DateTimeHelper::wp_format( $local, (string) get_option( 'time_format', 'g:i A' ) ) ) . '</span>';
			}
		}
		if ( $show_duration && $duration > 0 ) {
			echo '<span class="gg-booking-sessions-list__duration">' . esc_html( DurationFormatter::format( $duration ) ) . '</span>';
		}
		echo '</div>';

		// INFO BLOCK.
		echo '<div class="gg-booking-sessions-list__info">';

		// Badges above the class name — matches the card render order (rule 117
		// outside-in: badges sit above the title). Cancelled badge always shown.
		$show_badges_live  = 'yes' === ( $settings['show_badges'] ?? 'yes' );
		$show_course_badge = $is_course && 'yes' === ( $settings['show_course_badge'] ?? 'yes' );
		$class_id          = (int) $row->class_id;
		$types             = $show_badges_live ? ClassTerms::get( $class_id, 'ggrove_class_type' ) : [];
		$levels            = $show_badges_live ? ClassTerms::get( $class_id, 'ggrove_class_level' ) : [];
		$ages              = $show_badges_live ? ClassTerms::get( $class_id, 'ggrove_class_age' ) : [];
		$has_types         = ! empty( $types ) && ! is_wp_error( $types );
		$has_levels        = ! empty( $levels ) && ! is_wp_error( $levels );
		$has_ages          = ! empty( $ages ) && ! is_wp_error( $ages );
		if ( $show_course_badge || $has_types || $has_levels || $has_ages || $is_cancelled ) {
			echo '<div class="gg-booking-sessions-list__badges">';
			if ( $show_course_badge ) {
				$course_badge_text = (string) ( $settings['course_badge_text'] ?? '' );
				if ( '' === $course_badge_text ) {
					$course_badge_text = __( 'Course', 'gather-grove-booking' );
				}
				echo '<span class="gg-badge gg-badge--course">' . esc_html( $course_badge_text ) . '</span>';
			}
			if ( $has_types ) {
				echo '<span class="gg-badge gg-badge--type">' . esc_html( $types[0]->name ) . '</span>';
			}
			if ( $has_levels ) {
				echo '<span class="gg-badge gg-badge--level">' . esc_html( $levels[0]->name ) . '</span>';
			}
			if ( $has_ages ) {
				echo '<span class="gg-badge gg-badge--age">' . esc_html( $ages[0]->name ) . '</span>';
			}
			if ( $is_cancelled ) {
				echo '<span class="gg-badge gg-badge--cancelled gg-booking-session--cancelled-badge">' . esc_html__( 'Cancelled', 'gather-grove-booking' ) . '</span>';
			}
			echo '</div>';
		}

		$class_url = get_permalink( (int) $row->class_id );
		echo '<div class="gg-booking-sessions-list__class-name">';
		if ( $class_url ) {
			echo '<a href="' . esc_url( $class_url ) . '">' . esc_html( (string) $row->class_name ) . '</a>';
		} else {
			echo esc_html( (string) $row->class_name );
		}
		echo '</div>';

		// Session count for enrollment courses (feedback #4), e.g. "5 sessions".
		if ( $is_course && $course_total > 0 && 'yes' === ( $settings['show_session_count'] ?? 'yes' ) ) {
			echo '<div class="gg-booking-sessions-list__session-count">' . esc_html(
				sprintf(
					/* translators: %d: number of sessions in the course */
					_n( '%d session', '%d sessions', $course_total, 'gather-grove-booking' ),
					$course_total
				)
			) . '</div>';
		}

		if ( 'yes' === ( $settings['show_instructor'] ?? '' ) && ! empty( $row->instructor_name ) ) {
			$instructor_url = get_permalink( (int) $row->instructor_id );
			echo '<div class="gg-booking-sessions-list__instructor">';
			if ( $instructor_url ) {
				echo '<a href="' . esc_url( $instructor_url ) . '">' . esc_html( (string) $row->instructor_name ) . '</a>';
			} else {
				echo esc_html( (string) $row->instructor_name );
			}
			// Team Teaching: append "with B & C" when the session has co-instructors.
			$gg_co = \GatherGrove\Booking\Services\SessionInstructors::co_for_session_named( (int) $row->id );
			if ( ! empty( $gg_co ) ) {
				echo ' <span class="gg-booking-sessions-list__co-instructors">'
					. esc_html( \GatherGrove\Booking\Services\SessionInstructors::with_clause( array_column( $gg_co, 'name' ) ) )
					. '</span>';
			}
			echo '</div>';
		}

		if ( 'yes' === ( $settings['show_location'] ?? '' ) && ! empty( $row->location_name ) ) {
			$location_url = get_permalink( (int) $row->location_id );
			echo '<div class="gg-booking-sessions-list__location">';
			if ( $location_url ) {
				echo '<a href="' . esc_url( $location_url ) . '">' . esc_html( (string) $row->location_name ) . '</a>';
			} else {
				echo esc_html( (string) $row->location_name );
			}
			echo '</div>';
		}

		if ( 'yes' === ( $settings['show_room'] ?? '' ) && ! empty( $row->room_name ) ) {
			$room_url = get_permalink( (int) $row->room_id );
			echo '<div class="gg-booking-sessions-list__room">';
			if ( $room_url ) {
				echo '<a href="' . esc_url( $room_url ) . '">' . esc_html( (string) $row->room_name ) . '</a>';
			} else {
				echo esc_html( (string) $row->room_name );
			}
			echo '</div>';
		}

		echo '</div>'; // .gg-booking-sessions-list__info

		// ACTION BLOCK.
		echo '<div class="gg-booking-sessions-list__action">';

		$price_display = ClassPrice::display( (int) ( $row->class_id ?? 0 ) );
		if ( 'yes' === ( $settings['show_price'] ?? '' ) && '' !== $price_display ) {
			echo '<div class="gg-booking-sessions-list__price">' . esc_html( $price_display ) . '</div>';
		}

		if ( 'yes' === ( $settings['show_capacity'] ?? '' ) ) {
			if ( $is_full ) {
				echo '<span class="gg-badge gg-badge--full">' . esc_html__( 'Full', 'gather-grove-booking' ) . '</span>';
			} elseif ( $is_unlimited ) {
				echo '<div class="gg-booking-sessions-list__capacity">' . esc_html__( 'Open', 'gather-grove-booking' ) . '</div>';
			} else {
				echo '<div class="gg-booking-sessions-list__capacity">' . esc_html(
					sprintf(
						/* translators: %d: spots remaining */
						_n( '%d spot left', '%d spots left', $seats_remaining, 'gather-grove-booking' ),
						$seats_remaining
					)
				) . '</div>';
			}
		}

		$booking_url = \GatherGrove\Booking\Elementor\Support\BookHref::base( $this->resolve_booking_page_url( $settings ), 'modal' === ( $settings['book_button_behavior'] ?? 'modal' ), (int) $row->class_id );
		$is_past     = false;
		try {
			$is_past = ! DateTimeHelper::is_future( DateTimeHelper::from_db( (string) $row->start_datetime ) );
		} catch ( \Throwable $e ) {
			// Treat as bookable if datetime parsing fails.
		}

		if ( $is_cancelled ) {
			echo '<span class="gg-badge gg-badge--cancelled">' . esc_html__( 'Cancelled', 'gather-grove-booking' ) . '</span>';
		} elseif ( ! $is_past && $is_course && ! self::course_enrollment_open( (int) $row->class_id ) ) {
			// Registration window closed — mirror render_session_card(): say so
			// up front instead of an Enroll CTA that dead-ends in the panel.
			echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary" disabled>'
				. esc_html__( 'Enrollment closed', 'gather-grove-booking' ) . '</button>';
		} elseif ( ! $is_past ) {
			if ( $is_course ) {
				// Enroll CTA for courses (feedback #4) — see render_session_card().
				$button_label = (string) ( $settings['enroll_button_text'] ?? '' );
				if ( '' === $button_label ) {
					$button_label = __( 'Enroll', 'gather-grove-booking' );
				}
				if ( $course_total > 0 && 'yes' === ( $settings['show_session_count'] ?? 'yes' ) ) {
					$button_label = sprintf(
						/* translators: 1: Enroll label, 2: number of sessions */
						_n( '%1$s — %2$d session', '%1$s — %2$d sessions', $course_total, 'gather-grove-booking' ),
						$button_label,
						$course_total
					);
				}
				$button_class = 'gg-booking-btn gg-booking-btn--primary';
			} else {
				$button_label = $is_full
					? (string) ( $settings['full_button_text'] ?? __( 'Join Waitlist', 'gather-grove-booking' ) )
					: (string) ( $settings['book_button_text'] ?? __( 'Book Now', 'gather-grove-booking' ) );

				$button_class = $is_full ? 'gg-booking-btn gg-booking-btn--secondary' : 'gg-booking-btn gg-booking-btn--primary';
			}

			if ( '' === $booking_url ) {
				printf(
					'<button type="button" class="%1$s" disabled title="%2$s">%3$s</button>',
					esc_attr( $button_class ),
					esc_attr__( 'Booking page not configured', 'gather-grove-booking' ),
					esc_html( $button_label )
				);
			} else {
				$session_handle      = ! empty( $row->uuid ) ? (string) $row->uuid : (int) $row->id;
				$session_booking_url = add_query_arg( 'session_id', $session_handle, $booking_url );
				// Modal Arc (A1c + enrollment popup) — see render_session_card()
				// for the rationale. Courses open the modal too; the booking-form
				// fragment short-circuits to the enrollment panel.
				$modal_attr = ( 'modal' === ( $settings['book_button_behavior'] ?? 'modal' ) ) ? ' data-gg-modal="1"' : '';
				echo wp_kses( sprintf(
					'<a href="%1$s" class="%2$s" data-session-id="%3$d" data-action="%4$s"%6$s>%5$s</a>',
					esc_url( $session_booking_url ),
					esc_attr( $button_class ),
					(int) $row->id,
					$is_course ? 'enroll' : ( $is_full ? 'waitlist' : 'book' ),
					esc_html( $button_label ),
					$modal_attr
				), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
			}
		}

		echo '</div>'; // .gg-booking-sessions-list__action
		echo '</div>'; // .gg-booking-sessions-list__item
	}

	private function render_pagination( int $page, int $per_page, int $total ): void {
		$total_pages = (int) ceil( $total / max( 1, $per_page ) );

		if ( $total_pages <= 1 ) {
			return;
		}

		// Clamp the requested page into range so the window always centres on
		// a valid page.
		$page = max( 1, min( $page, $total_pages ) );

		echo '<nav class="gg-booking-schedule-pagination" aria-label="' . esc_attr__( 'Schedule pagination', 'gather-grove-booking' ) . '">';

		// Previous arrow (omitted on the first page).
		if ( $page > 1 ) {
			printf(
				'<a class="gg-booking-schedule-pagination__page gg-booking-schedule-pagination__nav" href="%1$s" rel="prev" aria-label="%2$s">&lsaquo;</a>',
				esc_url( add_query_arg( 'gg_page', $page - 1 ) ),
				esc_attr__( 'Previous page', 'gather-grove-booking' )
			);
		}

		// Windowed page list: first + last + a small window around the
		// current page, with ellipsis spans bridging the gaps. Keeps the
		// strip compact (and mobile-friendly) regardless of total pages.
		foreach ( $this->pagination_items( $page, $total_pages ) as $item ) {
			if ( 'gap' === $item ) {
				echo '<span class="gg-booking-schedule-pagination__gap" aria-hidden="true">&hellip;</span>';
				continue;
			}

			$active  = $item === $page ? ' is-active' : '';
			$current = $item === $page ? ' aria-current="page"' : '';
			echo wp_kses( sprintf(
				'<a class="gg-booking-schedule-pagination__page%1$s" href="%2$s"%4$s>%3$d</a>',
				esc_attr( $active ),
				esc_url( add_query_arg( 'gg_page', $item ) ),
				(int) $item,
				$current
			), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
		}

		// Next arrow (omitted on the last page).
		if ( $page < $total_pages ) {
			printf(
				'<a class="gg-booking-schedule-pagination__page gg-booking-schedule-pagination__nav" href="%1$s" rel="next" aria-label="%2$s">&rsaquo;</a>',
				esc_url( add_query_arg( 'gg_page', $page + 1 ) ),
				esc_attr__( 'Next page', 'gather-grove-booking' )
			);
		}

		echo '</nav>';
	}

	/**
	 * Builds the windowed list of pagination entries: always the first and
	 * last page, plus a ±1 window around the current page, with the string
	 * 'gap' marking where an ellipsis should bridge skipped pages.
	 *
	 * Example (current 7 of 38): 1, gap, 6, 7, 8, gap, 38.
	 *
	 * @return array<int, int|string>
	 */
	private function pagination_items( int $page, int $total_pages ): array {
		$window = 1;
		$items  = [];
		$last   = 0;

		for ( $i = 1; $i <= $total_pages; $i++ ) {
			$in_window = 1 === $i
				|| $i === $total_pages
				|| ( $i >= $page - $window && $i <= $page + $window );

			if ( ! $in_window ) {
				continue;
			}

			if ( $last && $i - $last > 1 ) {
				$items[] = 'gap';
			}

			$items[] = $i;
			$last     = $i;
		}

		return $items;
	}

	/**
	 * Resolves the URL of the page that hosts the booking form.
	 *
	 * Resolution order (v0.7.30):
	 *   1. The widget's custom URL — ONLY if `use_custom_booking_url=yes`
	 *      (the per-widget override switcher). Default off so changes to
	 *      the global setting propagate to every widget automatically.
	 *   2. Global `general.booking_page_url` from GG → Settings → General.
	 *   3. The page id stored in SettingsManager under "booking.booking_page_id".
	 *
	 * Returns an empty string when no valid booking page can be determined,
	 * which signals the caller to render a disabled button rather than a
	 * self-link to the current page.
	 *
	 * @param array<string, mixed> $settings Widget settings.
	 */
	private function resolve_booking_page_url( array $settings ): string {
		$use_custom = 'yes' === ( $settings['use_custom_booking_url'] ?? '' );
		if ( $use_custom ) {
			$widget_url = isset( $settings['booking_page_url']['url'] )
				? trim( (string) $settings['booking_page_url']['url'] )
				: '';

			if ( '' !== $widget_url ) {
				return $widget_url;
			}
		}

		$global_url = trim( (string) \GatherGrove\Booking\Admin\Settings\SettingsManager::get( 'general.booking_page_url', '' ) );
		if ( '' !== $global_url ) {
			return $global_url;
		}

		$page_id = (int) \GatherGrove\Booking\Admin\Settings\SettingsManager::get( 'booking.booking_page_id', 0 );

		if ( $page_id > 0 ) {
			$url = get_permalink( $page_id );
			if ( $url ) {
				return (string) $url;
			}
		}

		return '';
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

	public function render(): void {
		if ( self::is_edit_mode() ) {
			$edit_settings = $this->get_settings_for_display();
			$edit_view     = (string) ( $edit_settings['view_mode'] ?? 'card' );

			// Resolve the "Preview surface" switcher first; 'auto' follows the
			// View Mode. Surface — not View Mode — decides what renders in the
			// editor canvas, so a studio can style any surface in isolation
			// (e.g. preview the calendar grid while the live View Mode is Card).
			$surface = (string) ( $edit_settings['gg_preview_surface'] ?? 'auto' );
			if ( '' === $surface || 'auto' === $surface ) {
				$surface = $edit_view;
			}

			// Calendar grid → boot the REAL FullCalendar (WYSIWYG), regardless of
			// View Mode. The calendar assets are loaded eagerly into the editor
			// preview iframe via ElementorManager::enqueue_preview_scripts(); the
			// calendar JS boots this container off its data-attribute via the
			// Elementor `frontend/element_ready/gg_schedule.default` hook (fires on
			// the initial drop AND on every control change → true WYSIWYG, reliable
			// since v1.1.23). This is why the old static calendar-grid mock was
			// removed — the real calendar renders here for every calendar surface.
			if ( 'calendar' === $surface ) {
				$widget_id   = $this->get_id();
				$booking_url = $this->resolve_booking_page_url( $edit_settings );
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
				echo wp_kses( $this->gg_widget_wrapper_open(
					$edit_settings,
					array(
						'base'         => 'gg-booking-widget-inner',
						'marker'       => 'gg-booking--gg',
					)
				), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
				$this->render_calendar( $edit_settings, $widget_id, $booking_url );
				echo '</div>';
				return;
			}

			// Non-calendar surface under the Calendar View Mode (popover / card /
			// list) → static placeholder so that surface stays previewable +
			// styleable in isolation. (Real-data card/list preview is reserved for
			// the Card/List View Modes below.)
			if ( 'calendar' === $edit_view ) {
				$this->render_editor_placeholder();
				return;
			}

			// Card / List View Modes. Real-data preview (rule 117 /
			// EditorPreviewControls) renders the studio's actual upcoming sessions
			// in the editor canvas; otherwise the sample-data placeholder.
			if ( $this->gg_preview_real_data( $edit_settings ) ) {
				$this->render_real_data_preview( $edit_settings, $edit_view );
				return;
			}
			$this->render_editor_placeholder();
			return;
		}

		$settings = $this->get_settings_for_display();

		// Modal Arc (A1c): when Book buttons open the in-place booking popup,
		// pull in the booking form JS (this also pulls gather-grove-booking-core
		// + gather-grove-modal + stripe-js via its dependency chain). The
		// gatherGroveBooking config is localised onto this handle in
		// ElementorManager::enqueue_scripts(), so enqueuing here ships it too.
		if ( 'modal' === ( $settings['book_button_behavior'] ?? 'modal' ) ) {
			wp_enqueue_script( 'gather-grove-booking' );
			// Form waivers in the popup (#308) need Forms' bundle on the page.
			\GatherGrove\Booking\Services\FormsBridge::enqueue_for_all_active();
		}

		$per_page = max( 1, (int) ( $settings['classes_per_page'] ?? 10 ) );
		$page     = max( 1, isset( $_GET['gg_page'] ) ? absint( wp_unslash( $_GET['gg_page'] ) ) : 1 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$offset   = ( $page - 1 ) * $per_page;

		$category_id   = isset( $_GET['gg_category'] ) ? absint( wp_unslash( $_GET['gg_category'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$instructor_id = isset( $_GET['ggrove_instructor'] ) ? absint( wp_unslash( $_GET['ggrove_instructor'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$location_id   = isset( $_GET['ggrove_location'] ) ? absint( wp_unslash( $_GET['ggrove_location'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$room_id       = isset( $_GET['ggrove_room'] ) ? absint( wp_unslash( $_GET['ggrove_room'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$type_id       = isset( $_GET['gg_type'] ) ? absint( wp_unslash( $_GET['gg_type'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$level_id      = isset( $_GET['gg_level'] ) ? absint( wp_unslash( $_GET['gg_level'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		// Apply preselected category if no GET filter present.
		if ( 0 === $category_id && ! empty( $settings['preselect_category'] ) ) {
			$category_id = absint( $settings['preselect_category'] );
		}

		// Apply default filters from widget settings when no GET param is present.
		if ( 0 === $type_id && ! empty( $settings['default_type_id'] ) ) {
			$type_id = absint( $settings['default_type_id'] );
		}
		if ( 0 === $category_id && ! empty( $settings['default_category_id'] ) ) {
			$category_id = absint( $settings['default_category_id'] );
		}
		if ( 0 === $level_id && ! empty( $settings['default_level_id'] ) ) {
			$level_id = absint( $settings['default_level_id'] );
		}
		if ( 0 === $instructor_id && ! empty( $settings['default_instructor_id'] ) ) {
			$instructor_id = absint( $settings['default_instructor_id'] );
		}
		if ( 0 === $location_id && ! empty( $settings['default_location_id'] ) ) {
			$location_id = absint( $settings['default_location_id'] );
		}
		// Room filter has no separate "default" widget setting in Stage 3 —
		// studios drive it via the filter bar UI or URL param only. Adding a
		// default_room_id control would mostly duplicate the class-level
		// gg_class_room_id assignment, which already pre-filters at insert time.

		$show_past = 'yes' === ( $settings['show_past_sessions'] ?? '' );

		// --- Date range filter ----------------------------------------------
		$default_date_range = (string) ( $settings['default_date_range'] ?? 'all' );

		$date_range = isset( $_GET['date_range'] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			? sanitize_text_field( wp_unslash( $_GET['date_range'] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			: $default_date_range;
		$date_from  = isset( $_GET['date_from'] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			? sanitize_text_field( wp_unslash( $_GET['date_from'] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			: '';
		$date_to    = isset( $_GET['date_to'] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			? sanitize_text_field( wp_unslash( $_GET['date_to'] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			: '';

		$allowed_ranges = [ 'all', 'today', 'week', 'month', 'custom' ];
		if ( ! in_array( $date_range, $allowed_ranges, true ) ) {
			$date_range = 'all';
		}

		$timezone_string = (string) get_option( 'timezone_string' );
		if ( '' === $timezone_string ) {
			$timezone_string = 'UTC';
		}
		$site_tz = new \DateTimeZone( $timezone_string );
		$now     = new \DateTimeImmutable( 'now', $site_tz );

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
				$end_obj   = '' !== $date_to
					? \DateTimeImmutable::createFromFormat( '!Y-m-d', $date_to, $site_tz )
					: false;
				$start = $start_obj instanceof \DateTimeImmutable
					? $start_obj->setTime( 0, 0, 0 )
					: $now;
				$end   = $end_obj instanceof \DateTimeImmutable
					? $end_obj->setTime( 23, 59, 59 )
					: $now->modify( '+180 days' );
				break;
			default: // 'all'
				$start = $show_past ? $now->modify( '-180 days' ) : $now;
				$end   = $now->modify( '+180 days' );
				break;
		}

		$utc_tz    = new \DateTimeZone( 'UTC' );
		$start_utc = $start->setTimezone( $utc_tz )->format( 'Y-m-d H:i:s' );
		$end_utc   = $end->setTimezone( $utc_tz )->format( 'Y-m-d H:i:s' );

		
		// (the control is stripped and no class is enrollment-mode there).
		$collapse_courses = false;
		

		$query_args = [
			'category_id'    => $category_id,
			'instructor_id'  => $instructor_id,
			'location_id'    => $location_id,
			'room_id'        => $room_id,
			'type_id'        => $type_id,
			'level_id'       => $level_id,
			'start_utc'      => $start_utc,
			'end_utc'        => $end_utc,
			'per_page'       => $per_page,
			'offset'         => $offset,
			'show_cancelled' => ( $settings['show_cancelled'] ?? '' ) === 'yes',
			'collapse_courses' => $collapse_courses,
		];

		$results = $this->get_sessions( $query_args );

		$view_mode  = (string) ( $settings['view_mode'] ?? 'card' );
		$widget_uid = 'gg-booking-schedule-' . $this->get_id();

		$fragment_config = [
			'widgetId'       => $this->get_id(),
			'viewMode'       => $view_mode,
			'restUrl'        => esc_url_raw( rest_url( 'gather-grove/booking/v1/schedule-fragment' ) ),
			'nonce'          => Nonce::for_output(),
			'perPage'        => $per_page,
			'bookingUrl'     => esc_url_raw( $this->resolve_booking_page_url( $settings ) ),
			'showDate'       => (string) ( $settings['show_date']        ?? 'yes' ),
			'showTime'       => (string) ( $settings['show_time']        ?? 'yes' ),
			'showDuration'   => (string) ( $settings['show_duration']    ?? 'yes' ),
			'showInstructor' => (string) ( $settings['show_instructor']  ?? 'yes' ),
			'showLocation'   => (string) ( $settings['show_location']    ?? 'yes' ),
			'showRoom'       => (string) ( $settings['show_room']        ?? 'no' ),
			'showPrice'      => (string) ( $settings['show_price']       ?? 'yes' ),
			'showCapacity'   => (string) ( $settings['show_capacity']    ?? 'yes' ),
			'showClassImage' => (string) ( $settings['show_class_image'] ?? 'no' ),
			'showCancelled'  => (string) ( $settings['show_cancelled']   ?? '' ),
			'showPastSessions' => (string) ( $settings['show_past_sessions'] ?? '' ),
			'noClassesText'  => (string) ( $settings['no_classes_text']  ?? '' ),
			// Modal Arc (A1c): so cards re-rendered by a filter/pagination
			// fragment refresh keep their data-gg-modal trigger attribute.
			'bookButtonBehavior' => (string) ( $settings['book_button_behavior'] ?? 'modal' ),
		];

		$attrs  = ' id="' . esc_attr( $widget_uid ) . '"';
		$attrs .= ' data-gg-booking-fragment-config="' . esc_attr( (string) wp_json_encode( $fragment_config ) ) . '"';
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag; $attrs are esc_attr()'d above.
		echo wp_kses( $this->gg_widget_wrapper_open(
			$settings,
			array(
				'base'         => 'gg-booking-widget-inner',
				'marker'       => 'gg-booking--gg',
				'attrs'        => $attrs,
			)
		), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
		wp_add_inline_script(
			'gather-grove-booking',
			'window.ggScheduleWidgets = window.ggScheduleWidgets || {};'
			. 'window.ggScheduleWidgets[' . wp_json_encode( $widget_uid ) . '] = ' . wp_json_encode( $fragment_config ) . ';',
			'before'
		);
		echo '<div class="gg-booking-schedule gg-booking-schedule--' . esc_attr( $view_mode ) . '">';

		if ( 'yes' === ( $settings['show_filter_bar'] ?? '' ) && 'calendar' !== $view_mode ) {
			$this->render_filter_bar( $settings, $category_id, $instructor_id, $location_id, $type_id, $level_id, '', $widget_uid, $room_id );

			if ( 'yes' === ( $settings['show_date_filter'] ?? '' ) ) {
				$this->render_date_filter( $settings, $date_range, $date_from, $date_to, $widget_uid );
			}
		}

		if ( 'calendar' !== $view_mode ) {
			echo '<div class="gg-booking-schedule-results" '
				. 'id="' . esc_attr( $widget_uid ) . '-results" '
				. 'data-gg-booking-loading="false">';
		}

		if ( 'all' !== $date_range ) {
			$count = count( $results['rows'] );
			echo '<p class="gg-booking-schedule-result-count">' . esc_html(
				sprintf(
					/* translators: %d: number of sessions found */
					_n( '%d session found', '%d sessions found', $count, 'gather-grove-booking' ),
					$count
				)
			) . '</p>';
		}

		if ( empty( $results['rows'] ) && 'calendar' !== $view_mode ) {
			echo '<p class="gg-booking-schedule__empty">' . esc_html( (string) ( $settings['no_classes_text'] ?? '' ) ) . '</p>';
			echo '</div>'; // .gg-booking-schedule-results
			echo '</div>'; // .gg-booking-schedule
			echo '</div>'; // .gg-booking-widget-inner
			return;
		}

		// One prime for the whole page of rows — every get_permalink() /
		// attachment / badge-term read below is then a cache hit instead of
		// its own query (was ~3 term + 4 post queries PER ROW).
		if ( 'calendar' !== $view_mode ) {
			RowCachePrimer::prime_session_rows( $results['rows'] );
		}

		switch ( $view_mode ) {
			case 'list':
				echo '<div class="gg-booking-sessions-list">';
				foreach ( $results['rows'] as $row ) {
					$this->render_list_item( $row, $settings );
				}
				echo '</div>';
				break;

			case 'calendar':
				$widget_id   = $this->get_id();
				$booking_url = $this->resolve_booking_page_url( $settings );
				$this->render_calendar( $settings, $widget_id, $booking_url );
				$this->calendar_rendered = true;

				if ( ! is_admin() && ! wp_doing_ajax() ) {
					wp_enqueue_script( 'fullcalendar' );
					wp_enqueue_script( 'gather-grove-calendar' );
				}
				break;

			default:
				echo '<div class="gg-booking-schedule-grid">';
				foreach ( $results['rows'] as $row ) {
					$this->render_session_card( $row, $settings );
				}
				echo '</div>';
				break;
		}

		if ( 'calendar' !== $view_mode ) {
			$this->render_pagination( $page, $per_page, (int) $results['total'] );
			echo '</div>'; // .gg-booking-schedule-results
		}

		echo '</div>'; // .gg-booking-schedule
		echo '</div>'; // .gg-booking-widget-inner
	}
}
