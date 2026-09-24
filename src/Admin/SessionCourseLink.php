<?php
/**
 * Session ↔ Courses bridge editor (bundle-handshakes.md §2.2 / §2.3 / §2.4).
 *
 * Booking's sessions table has carried the ecosystem bridge columns since the
 * `gg_migration_ecosystem_session_bridges_v1` migration — `course_lesson_id`,
 * `cohort_id`, `cohort_position` and `recording_url`. Until now **nothing wrote
 * them**: the columns existed, Courses read them, and no UI in either plugin
 * could set them. A studio ticking "Live session required" on a Courses lesson
 * got a lesson that attendance never completed and a recording panel that was
 * permanently empty, with no way to fix it short of hand-editing the database.
 *
 * This class is that missing writer. It adds one row action on the Sessions list
 * — "Link to Course" — opening a small modal that writes exactly four columns
 * and nothing else.
 *
 * **Deliberately NOT folded into the Edit Session modal.** That modal is
 * scheduled-only and demands a valid date/time/duration/instructor because it
 * runs the room + instructor conflict checkers on every save. A recording URL is
 * set *after* a session happens, when its status is `completed` and Edit Session
 * is no longer offered at all — so the one field the studio most needs would
 * have been unreachable exactly when they need it. This action is offered on
 * every status and touches none of the scheduling machinery.
 *
 * **No coupling to Courses' code** (data-model §6.1, the reciprocal of the rule
 * Courses follows toward us): the lesson / cohort pickers are built from direct
 * reads of the `gg_courses_*` tables plus the `ggrove_course` post titles. No
 * Courses class is instantiated, nothing is autoloaded from it, and every read
 * is guarded on table existence — with Courses inactive the action simply does
 * not appear.
 *
 * @package GatherGrove\Booking\Admin
 */

declare( strict_types = 1 );

namespace GatherGrove\Booking\Admin;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;

final class SessionCourseLink {

	/** Nonce action, shared with the other session row actions. */
	private const NONCE = 'gather_grove_admin_session_action';

	/**
	 * Memoised table-existence probe. `SHOW TABLES LIKE` runs once per request
	 * rather than once per list-table row — 50 rows would otherwise mean 50
	 * identical probes just to decide whether to print one <option>.
	 *
	 * @var bool|null
	 */
	private static ?bool $available = null;

	public function register_ajax_hooks(): void {
		add_action( 'wp_ajax_gather_grove_link_session_course', [ $this, 'ajax_save' ] );
	}

	// =========================================================================
	// Availability
	// =========================================================================

	/**
	 * Is Gather Grove Courses installed far enough to link against? Probes the
	 * lessons table rather than checking for a class or a plugin file, because a
	 * table read is the only dependency this feature actually has.
	 */
	public static function courses_available(): bool {
		if ( null !== self::$available ) {
			return self::$available;
		}

		global $wpdb;
		$table = self::lessons_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- cross-plugin table existence probe, memoised above.
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );

		self::$available = ( $table === $found );

		return self::$available;
	}

	private static function lessons_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'gg_courses_lessons';
	}

	private static function modules_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'gg_courses_modules';
	}

	private static function cohorts_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'gg_courses_cohorts';
	}

	// =========================================================================
	// Option data
	// =========================================================================

	/**
	 * Published lessons as flat `Course › Module › Lesson` options, ordered the
	 * way the course builder orders them.
	 *
	 * Live-required lessons are marked so the studio can see at a glance which
	 * ones attendance will actually complete — linking a session to an on-demand
	 * lesson is allowed (it still powers the recording panel), but only a lesson
	 * with `live_session_required = 1` completes via attendance, and Courses'
	 * AttendanceListener logs a warning and skips when it isn't set.
	 *
	 * @return array<int, array{id:int, label:string, live:bool}>
	 */
	public static function lesson_options(): array {
		if ( ! self::courses_available() ) {
			return [];
		}

		global $wpdb;

		$lessons_table = self::lessons_table();
		$modules_table = self::modules_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Courses-owned table read (data-model §6.1); table names bound as identifiers.
		$rows = $wpdb->get_results(
			$wpdb->prepare( // %i-parity: dynamic (Courses-owned tables built from the prefix)
				"SELECT l.id, l.title, l.course_id, l.live_session_required,
				        m.title AS module_title, m.position AS module_position
				 FROM %i l
				 LEFT JOIN %i m ON m.id = l.module_id
				 WHERE l.status = %s
				 ORDER BY l.course_id ASC, m.position ASC, l.position ASC, l.id ASC",
				$lessons_table,
				$modules_table,
				'published'
			)
		);

		if ( ! is_array( $rows ) || [] === $rows ) {
			return [];
		}

		$options = [];

		foreach ( $rows as $row ) {
			$course_title = get_the_title( (int) $row->course_id );
			if ( '' === $course_title ) {
				// Course post deleted out from under the lesson rows. Skip
				// rather than offering an unlabelled option the studio cannot
				// identify.
				continue;
			}

			$parts = [ $course_title ];
			if ( '' !== (string) $row->module_title ) {
				$parts[] = (string) $row->module_title;
			}
			$parts[] = (string) $row->title;

			$options[] = [
				'id'    => (int) $row->id,
				'label' => implode( ' › ', $parts ),
				'live'  => 1 === (int) $row->live_session_required,
			];
		}

		return $options;
	}

	/**
	 * Cohorts as `Course — Cohort` options. Setting a session's cohort is what
	 * makes the `attendance_relative` drip model and the `cohort_only` recording
	 * policy resolvable at all.
	 *
	 * @return array<int, array{id:int, label:string, course_id:int}>
	 */
	public static function cohort_options(): array {
		if ( ! self::courses_available() ) {
			return [];
		}

		global $wpdb;
		$table = self::cohorts_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- cross-plugin table existence probe.
		if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) {
			return [];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Courses-owned table read (data-model §6.1).
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, name, course_id FROM %i ORDER BY course_id ASC, starts_on ASC, id ASC', $table ) ); // %i-parity: dynamic (Courses-owned table built from the prefix)

		if ( ! is_array( $rows ) ) {
			return [];
		}

		$options = [];

		foreach ( $rows as $row ) {
			$course_title = get_the_title( (int) $row->course_id );
			if ( '' === $course_title ) {
				continue;
			}

			$options[] = [
				'id'        => (int) $row->id,
				'label'     => $course_title . ' — ' . (string) $row->name,
				'course_id' => (int) $row->course_id,
			];
		}

		return $options;
	}

	// =========================================================================
	// Modal
	// =========================================================================

	/**
	 * Renders the modal once per Sessions page load. Hidden until the row action
	 * opens it and populates the fields from the <select>'s data attributes.
	 */
	public function render_modal(): void {
		if ( ! self::courses_available() ) {
			return;
		}

		$lessons = self::lesson_options();
		$cohorts = self::cohort_options();
		?>
		<div id="gg-booking-course-link-modal" class="gg-booking-admin-modal" style="display:none;">
			<div class="gg-booking-admin-modal__overlay">
				<div class="gg-booking-admin-modal__box" role="dialog" aria-modal="true" aria-labelledby="gg-booking-course-link-title">
					<div class="gg-booking-admin-modal__header">
						<h2 id="gg-booking-course-link-title"><?php esc_html_e( 'Link to Course', 'gather-grove-booking' ); ?></h2>
						<button type="button" class="gg-booking-admin-modal__close" id="gg-booking-course-link-x" aria-label="<?php esc_attr_e( 'Close', 'gather-grove-booking' ); ?>">&times;</button>
					</div>
					<div class="gg-booking-admin-modal__body">

						<p class="gg-booking-modal__notice">
							<?php esc_html_e( 'Connects this session to a Gather Grove Courses lesson. Attendance then completes that lesson for everyone marked present, and the recording appears inside the lesson.', 'gather-grove-booking' ); ?>
						</p>

						<div class="gg-booking-modal__fields">

							<div class="gg-booking-modal__field">
								<label for="gg-booking-course-link-lesson">
									<?php esc_html_e( 'Course lesson', 'gather-grove-booking' ); ?>
								</label>
								<select id="gg-booking-course-link-lesson">
									<option value="0"><?php esc_html_e( '— Not linked to a lesson —', 'gather-grove-booking' ); ?></option>
									<?php foreach ( $lessons as $lesson ) : ?>
										<option value="<?php echo esc_attr( (string) $lesson['id'] ); ?>">
											<?php
											echo esc_html(
												$lesson['live']
													? $lesson['label']
													/* translators: %s: Course › Module › Lesson path. Marks a lesson that is NOT set to complete via live attendance. */
													: sprintf( __( '%s (not a live lesson)', 'gather-grove-booking' ), $lesson['label'] )
											);
											?>
										</option>
									<?php endforeach; ?>
								</select>
								<p class="description">
									<?php esc_html_e( 'Only lessons with "Live session required" ticked in the course builder complete via attendance. Others can still show the recording.', 'gather-grove-booking' ); ?>
								</p>
							</div>

							<div class="gg-booking-modal__field">
								<label for="gg-booking-course-link-cohort">
									<?php esc_html_e( 'Cohort', 'gather-grove-booking' ); ?>
								</label>
								<select id="gg-booking-course-link-cohort">
									<option value="0"><?php esc_html_e( '— No cohort —', 'gather-grove-booking' ); ?></option>
									<?php foreach ( $cohorts as $cohort ) : ?>
										<option value="<?php echo esc_attr( (string) $cohort['id'] ); ?>">
											<?php echo esc_html( $cohort['label'] ); ?>
										</option>
									<?php endforeach; ?>
								</select>
								<p class="description">
									<?php esc_html_e( 'Required for attendance-relative drip and for the "Only members of the session’s cohort" recording policy.', 'gather-grove-booking' ); ?>
								</p>
							</div>

							<div class="gg-booking-modal__field">
								<label for="gg-booking-course-link-position">
									<?php esc_html_e( 'Cohort position (week)', 'gather-grove-booking' ); ?>
								</label>
								<input type="number" id="gg-booking-course-link-position" class="small-text" min="0" step="1" />
								<p class="description">
									<?php esc_html_e( 'Which step of the cohort schedule this session is. Match it to the lesson\'s drip step. Leave blank if unused.', 'gather-grove-booking' ); ?>
								</p>
							</div>

							<div class="gg-booking-modal__field">
								<label for="gg-booking-course-link-recording">
									<?php esc_html_e( 'Recording URL', 'gather-grove-booking' ); ?>
								</label>
								<input type="url" id="gg-booking-course-link-recording" class="regular-text" placeholder="https://" />
								<p class="description">
									<?php esc_html_e( 'Paste after the session. Shown in the lesson as "Session recording", subject to the lesson\'s recording access policy.', 'gather-grove-booking' ); ?>
								</p>
							</div>

						</div>

						<p class="gg-booking-modal__message" id="gg-booking-course-link-message" style="display:none;"></p>

					</div>
					<div class="gg-booking-admin-modal__footer">
						<button type="button" class="button" id="gg-booking-course-link-cancel"><?php esc_html_e( 'Cancel', 'gather-grove-booking' ); ?></button>
						<button type="button" class="button button-primary" id="gg-booking-course-link-confirm"><?php esc_html_e( 'Save link', 'gather-grove-booking' ); ?></button>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	// =========================================================================
	// Save
	// =========================================================================

	/**
	 * Writes the four bridge columns. Every one of them is nullable and every
	 * "unset" value is stored as SQL NULL rather than 0 — Courses' readers test
	 * `course_lesson_id = %d` and `recording_url IS NOT NULL AND <> ''`, so a
	 * zero would be a silent non-match while a NULL is an honest "not linked".
	 */
	public function ajax_save(): void {
		check_ajax_referer( self::NONCE, 'nonce' );

		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ], 403 );
		}

		if ( ! self::courses_available() ) {
			wp_send_json_error( [ 'message' => __( 'Gather Grove Courses is not active.', 'gather-grove-booking' ) ], 400 );
		}

		$session_id = absint( $_POST['session_id'] ?? 0 );
		$lesson_id  = absint( $_POST['course_lesson_id'] ?? 0 );
		$cohort_id  = absint( $_POST['cohort_id'] ?? 0 );
		$recording  = esc_url_raw( trim( sanitize_text_field( wp_unslash( (string) ( $_POST['recording_url'] ?? '' ) ) ) ) );

		// Distinguish "cleared" from "left blank": absint() maps both '' and '0'
		// to 0, which is the right storage answer for both, but the position
		// field is genuinely optional and 0 is a MEANINGFUL value there (step
		// zero = the first week), so it is read as a raw string first.
		$position_raw = trim( sanitize_text_field( wp_unslash( (string) ( $_POST['cohort_position'] ?? '' ) ) ) );
		$position     = ( '' === $position_raw ) ? null : absint( $position_raw );

		if ( $session_id <= 0 ) {
			wp_send_json_error( [ 'message' => __( 'Missing session.', 'gather-grove-booking' ) ], 400 );
		}

		if ( '' !== $recording && ! wp_http_validate_url( $recording ) ) {
			wp_send_json_error( [ 'message' => __( 'That recording URL is not valid.', 'gather-grove-booking' ) ], 400 );
		}

		global $wpdb;
		$sessions = DbTables::sessions();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table; id parameterized.
		$exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE id = %d", $sessions, $session_id ) );
		if ( ! $exists ) {
			wp_send_json_error( [ 'message' => __( 'Session not found.', 'gather-grove-booking' ) ], 404 );
		}

		// Validate the lesson actually exists before pointing a session at it —
		// a stale id here produces a session that silently completes nothing.
		if ( $lesson_id > 0 && ! self::lesson_exists( $lesson_id ) ) {
			wp_send_json_error( [ 'message' => __( 'That lesson no longer exists.', 'gather-grove-booking' ) ], 400 );
		}

		$updated = $wpdb->update(
			$sessions,
			[
				'course_lesson_id' => $lesson_id > 0 ? $lesson_id : null,
				'cohort_id'        => $cohort_id > 0 ? $cohort_id : null,
				'cohort_position'  => $position,
				'recording_url'    => '' !== $recording ? $recording : null,
			],
			[ 'id' => $session_id ],
			[ '%d', '%d', '%d', '%s' ],
			[ '%d' ]
		);

		if ( false === $updated ) {
			wp_send_json_error( [ 'message' => __( 'Could not save the link.', 'gather-grove-booking' ) ], 500 );
		}

		/**
		 * Fires after a session's Courses bridge columns change.
		 *
		 * @param int      $session_id The session updated.
		 * @param int|null $lesson_id  Linked lesson, or null when cleared.
		 */
		do_action( 'gather_grove/booking/session_course_link_updated', $session_id, $lesson_id > 0 ? $lesson_id : null );

		wp_send_json_success( [ 'message' => __( 'Course link saved.', 'gather-grove-booking' ) ] );
	}

	/**
	 * Does this published lesson exist? Table read, never a Courses class.
	 */
	private static function lesson_exists( int $lesson_id ): bool {
		global $wpdb;
		$table = self::lessons_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Courses-owned table read (data-model §6.1); id parameterized.
		$found = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d AND status = %s', $table, $lesson_id, 'published' ) ); // %i-parity: dynamic (Courses-owned table built from the prefix)

		return null !== $found;
	}
}
