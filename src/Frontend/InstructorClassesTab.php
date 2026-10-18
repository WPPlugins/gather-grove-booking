<?php
declare( strict_types=1 );

namespace GatherGrove\Booking\Frontend;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\REST\Controllers\InstructorController;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\LabelHelper;

/**
 * "My Classes" — the per-class roster view on the instructor dashboard.
 *
 * The schedule tab answers "who is coming to THIS session"; this tab answers
 * the question instructors kept asking around it: "who is in my class at all"
 * — the enrolled cohort of an enrollment-mode class (fixed cohort or open
 * enrollment) and the recurring faces of a drop-in class, with attendance
 * counts, whether or not a particular session is on screen.
 *
 * Registered through Booking's own `instructor_dashboard_tabs` seam rather
 * than as a native widget tab. The seam is the cheaper, contract-stable
 * surface: no editor-preview mirror, no per-element style controls, and the
 * tab renders identically wherever the dashboard widget is placed. Order 5
 * puts it directly after the native Schedule/Profile pair and ahead of the
 * sibling bands (Courses 30–40, Communities 50–70).
 *
 * Identity resolves inside the render callback (ADR 0004) — the callback
 * returns '' for viewers with no linked instructor post, so the tab button
 * only ever fronts a real panel.
 */
final class InstructorClassesTab {

	/**
	 * Upper bounds. A studio with more taught classes or bigger rosters than
	 * this has outgrown a dashboard fold; the caps keep the panel honest
	 * rather than silently slow.
	 */
	private const MAX_CLASSES     = 50;
	private const MAX_ROSTER_ROWS = 200;

	public function register_hooks(): void {
		add_filter( 'gather_grove/booking/instructor_dashboard_tabs', [ $this, 'register_tab' ] );
	}

	/**
	 * @param array<int, array{id:string,label:string,order:int,render:callable}> $tabs
	 * @return array<int, array{id:string,label:string,order:int,render:callable}>
	 */
	public function register_tab( array $tabs ): array {
		$tabs[] = [
			'id'    => 'classes',
			'label' => sprintf(
				/* translators: %s: the studio's plural class label (e.g. "Classes"). */
				__( 'My %s', 'gather-grove-booking' ),
				LabelHelper::class_plural()
			),
			'order'  => 5,
			'render' => [ $this, 'render' ],
		];
		return $tabs;
	}

	/**
	 * Panel HTML for the current viewer, '' when they are not an instructor.
	 */
	public function render(): string {
		$instructor_id = InstructorController::resolve_instructor_post_id();
		if ( $instructor_id <= 0 ) {
			return '';
		}

		$class_ids = $this->taught_class_ids( $instructor_id );

		$html = '<div class="gg-booking-classes-tab">';
		$html .= '<h2 class="gg-booking-classes-tab__heading">'
			. esc_html( sprintf(
				/* translators: %s: the studio's plural class label. */
				__( 'My %s', 'gather-grove-booking' ),
				LabelHelper::class_plural()
			) )
			. '</h2>';

		if ( [] === $class_ids ) {
			$html .= '<p class="gg-booking-classes-tab__empty">'
				. esc_html( sprintf(
					/* translators: %s: the studio's plural class label, lowercased. */
					__( 'No %s assigned to you yet.', 'gather-grove-booking' ),
					mb_strtolower( LabelHelper::class_plural() )
				) )
				. '</p></div>';
			return $html;
		}

		foreach ( $class_ids as $class_id ) {
			$html .= $this->class_section( $class_id );
		}

		$html .= '</div>';
		return $html;
	}

	/**
	 * Published classes this instructor teaches: the class-level lead meta
	 * (covers enrollment classes that haven't generated sessions yet) plus
	 * every class with a session they actually take (lead / substitute /
	 * co-taught via the junction — rule 51 + Team Teaching).
	 *
	 * @return int[] Class post ids, title-sorted.
	 */
	private function taught_class_ids( int $instructor_id ): array {
		global $wpdb;

		$by_meta = get_posts( [
			'post_type'   => 'ggrove_class',
			'post_status' => 'publish',
			'meta_key'    => 'gg_class_instructor_id',
			'meta_value'  => $instructor_id,
			'numberposts' => self::MAX_CLASSES,
			'fields'      => 'ids',
		] );

		// The WHERE below is the literal form of the shared "assigned"
		// predicate — lead-when-not-subbed OR active substitute OR junction
		// co-instructor — written identically in InstructorDashboardWidget,
		// InstructorDigestDispatcher and InstructorCalendarFeed; the id is
		// bound once per branch.
		$by_session = $wpdb->get_col( $wpdb->prepare(
			"SELECT DISTINCT s.class_id
			 FROM %i s
			 INNER JOIN {$wpdb->posts} p ON p.ID = s.class_id AND p.post_status = 'publish'
			 WHERE ( ( s.is_substitute = 0 AND s.instructor_id = %d )
			   OR ( s.is_substitute = 1 AND s.sub_instructor_id = %d )
			   OR EXISTS ( SELECT 1 FROM %i si WHERE si.session_id = s.id AND si.instructor_id = %d ) )
			   AND s.class_id > 0
			   AND s.status IN ( 'scheduled', 'completed', 'postponed' )",
			DbTables::sessions(),
			$instructor_id,
			$instructor_id,
			DbTables::session_instructors(),
			$instructor_id
		) );

		$ids = array_unique( array_map( 'intval', array_merge( $by_meta, $by_session ) ) );
		$ids = array_values( array_filter( $ids, static fn( int $id ): bool => $id > 0 ) );
		$ids = array_slice( $ids, 0, self::MAX_CLASSES );

		usort( $ids, static fn( int $a, int $b ): int => strcasecmp( get_the_title( $a ), get_the_title( $b ) ) );

		return $ids;
	}

	/**
	 * One class's collapsible roster card.
	 */
	private function class_section( int $class_id ): string {
		$mode = (string) get_post_meta( $class_id, 'gg_class_mode', true );
		$rows = ( 'enrollment' === $mode )
			? $this->enrollment_roster( $class_id )
			: $this->dropin_roster( $class_id );

		$is_open = ( 'enrollment' === $mode )
			&& '1' === (string) get_post_meta( $class_id, 'gg_class_is_open_enrollment', true );

		if ( 'enrollment' === $mode ) {
			$mode_label = $is_open
				? __( 'Open enrollment', 'gather-grove-booking' )
				: __( 'Cohort', 'gather-grove-booking' );
		} else {
			$mode_label = __( 'Drop-in', 'gather-grove-booking' );
		}

		$html = '<details class="gg-booking-classes-tab__class gg-booking-instructor-dashboard__roster">';
		$html .= '<summary class="gg-booking-instructor-dashboard__roster-heading">'
			. esc_html( get_the_title( $class_id ) )
			. ' <span class="gg-booking-instructor-dashboard__roster-count">(' . (int) count( $rows ) . ')</span>'
			. ' <span class="gg-badge gg-booking-classes-tab__mode">' . esc_html( $mode_label ) . '</span>'
			. '</summary>';

		if ( [] === $rows ) {
			$html .= '<p class="gg-booking-instructor-dashboard__roster-empty">'
				. ( 'enrollment' === $mode
					? esc_html__( 'No one is enrolled yet.', 'gather-grove-booking' )
					: esc_html__( 'No bookings yet.', 'gather-grove-booking' ) )
				. '</p>';
			$html .= '</details>';
			return $html;
		}

		$html .= '<ul class="gg-booking-instructor-dashboard__roster-list">';
		foreach ( $rows as $row ) {
			$html .= $this->roster_row( $row );
		}
		$html .= '</ul>';
		$html .= '</details>';

		return $html;
	}

	/**
	 * Enrollment-mode roster: the gg_enrollments parents (rule 110 — child
	 * bookings fan out from these), active + completed. Cancelled enrollments
	 * are history, not roster.
	 *
	 * @return array<int, object>
	 */
	private function enrollment_roster( int $class_id ): array {
		global $wpdb;

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT COALESCE( NULLIF( u.display_name, '' ), NULLIF( c.name, '' ), %s ) AS display_name,
				        COALESCE( NULLIF( c.email, '' ), u.user_email ) AS contact_email,
				        c.phone AS contact_phone,
				        e.status,
				        e.enrolled_at,
				        ( SELECT COUNT(*)
				            FROM %i a
				            JOIN %i b ON b.id = a.booking_id
				            JOIN %i s ON s.id = b.session_id
				           WHERE b.client_id = e.client_id
				             AND s.class_id = e.class_id
				             AND a.status = 'attended' ) AS attended_count,
				        e.total_sessions
				 FROM %i e
				 JOIN %i c ON c.id = e.client_id
				 LEFT JOIN {$wpdb->users} u ON u.ID = c.user_id
				 WHERE e.class_id = %d
				   AND e.status IN ( 'active', 'completed' )
				 ORDER BY display_name ASC
				 LIMIT %d",
				__( 'Client', 'gather-grove-booking' ),
				DbTables::attendance(),
				DbTables::bookings(),
				DbTables::sessions(),
				DbTables::enrollments(),
				DbTables::clients(),
				$class_id,
				self::MAX_ROSTER_ROWS
			)
		) ?: [];
	}

	/**
	 * Drop-in roster: every person with a confirmed booking on any of this
	 * class's sessions, one row per person, with attended / upcoming counts.
	 * Guests (no client row) group by guest email so a repeat guest is one
	 * face, not five.
	 *
	 * @return array<int, object>
	 */
	private function dropin_roster( int $class_id ): array {
		global $wpdb;

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT COALESCE( NULLIF( u.display_name, '' ), NULLIF( c.name, '' ), NULLIF( b.guest_name, '' ), %s ) AS display_name,
				        COALESCE( NULLIF( c.email, '' ), u.user_email, NULLIF( b.guest_email, '' ) ) AS contact_email,
				        c.phone AS contact_phone,
				        NULL AS status,
				        NULL AS enrolled_at,
				        SUM( CASE WHEN a.status = 'attended' THEN 1 ELSE 0 END ) AS attended_count,
				        NULL AS total_sessions,
				        SUM( CASE WHEN s.start_datetime >= %s AND s.status = 'scheduled' THEN 1 ELSE 0 END ) AS upcoming_count
				 FROM %i b
				 JOIN %i s ON s.id = b.session_id AND s.class_id = %d
				 LEFT JOIN %i c ON c.id = b.client_id
				 LEFT JOIN {$wpdb->users} u ON u.ID = c.user_id
				 LEFT JOIN %i a ON a.booking_id = b.id
				 WHERE b.status = 'confirmed'
				 GROUP BY b.client_id, b.guest_email
				 ORDER BY display_name ASC
				 LIMIT %d",
				__( 'Guest', 'gather-grove-booking' ),
				DateTimeHelper::format_for_db( DateTimeHelper::now_utc() ),
				DbTables::bookings(),
				DbTables::sessions(),
				$class_id,
				DbTables::clients(),
				DbTables::attendance(),
				self::MAX_ROSTER_ROWS
			)
		) ?: [];
	}

	/**
	 * One person's row. Reuses the session-roster row classes so the studio's
	 * existing roster styling covers this surface with no new controls.
	 */
	private function roster_row( object $row ): string {
		$html = '<li class="gg-booking-roster-row">';

		$html .= '<span class="gg-booking-roster-row__who">';
		$html .= '<span class="gg-booking-roster-row__name">' . esc_html( (string) $row->display_name ) . '</span>';

		$email = (string) ( $row->contact_email ?? '' );
		$phone = (string) ( $row->contact_phone ?? '' );
		if ( '' !== $email || '' !== $phone ) {
			$html .= '<span class="gg-booking-roster-row__contact">';
			if ( '' !== $email && is_email( $email ) ) {
				$html .= '<a class="gg-booking-roster-row__contact-email" href="' . esc_url( 'mailto:' . $email ) . '">' . esc_html( $email ) . '</a>';
			}
			if ( '' !== $phone ) {
				$html .= '<a class="gg-booking-roster-row__contact-phone" href="' . esc_url( 'tel:' . preg_replace( '/[^\d+]/', '', $phone ) ) . '">' . esc_html( $phone ) . '</a>';
			}
			$html .= '</span>';
		}
		$html .= '</span>';

		$facts = [];
		if ( null !== $row->enrolled_at && '' !== (string) $row->enrolled_at ) {
			$facts[] = sprintf(
				/* translators: %s: a date. */
				__( 'Enrolled %s', 'gather-grove-booking' ),
				DateTimeHelper::i18n_format( DateTimeHelper::to_local( DateTimeHelper::from_db( (string) $row->enrolled_at ), DateTimeHelper::get_site_timezone() ), 'M j, Y' )
			);
		}
		if ( 'completed' === (string) ( $row->status ?? '' ) ) {
			$facts[] = __( 'Completed', 'gather-grove-booking' );
		}

		$attended = (int) ( $row->attended_count ?? 0 );
		$total    = (int) ( $row->total_sessions ?? 0 );
		if ( $total > 0 ) {
			$facts[] = sprintf(
				/* translators: 1: attended session count, 2: total session count. */
				__( 'Attended %1$d of %2$d', 'gather-grove-booking' ),
				$attended,
				$total
			);
		} else {
			$facts[] = sprintf(
				/* translators: %d: attended session count. */
				_n( 'Attended %d time', 'Attended %d times', $attended, 'gather-grove-booking' ),
				$attended
			);
		}

		$upcoming = (int) ( $row->upcoming_count ?? 0 );
		if ( $upcoming > 0 ) {
			$facts[] = sprintf(
				/* translators: %d: upcoming booking count. */
				_n( '%d upcoming booking', '%d upcoming bookings', $upcoming, 'gather-grove-booking' ),
				$upcoming
			);
		}

		$html .= '<span class="gg-booking-roster-row__status gg-booking-classes-tab__facts">' . esc_html( implode( ' · ', $facts ) ) . '</span>';
		$html .= '</li>';

		return $html;
	}
}
