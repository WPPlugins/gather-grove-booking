<?php
/**
 * Gather Grove Attendance admin page.
 *
 * Session-specific attendance marking. Accessed from the Sessions page
 * via "View Bookings" → admin.php?page=gg-booking-attendance&session_id=X
 *
 * AJAX handler: gather_grove_mark_attendance
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Pages;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Admin\Ui;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\REST\Controllers\InstructorController;
use GatherGrove\Booking\Services\BookingService;
use GatherGrove\Booking\Services\PayAtDoor;
use GatherGrove\Booking\Services\SessionInstructors;
use GatherGrove\Booking\Services\WaitlistService;
use GatherGrove\Booking\Utilities\BookingAmountDisplay;
use GatherGrove\Booking\Utilities\CurrencyHelper;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\Logger;

final class AttendancePage {

	/** Valid attendance status transitions via the mark-attendance AJAX action. */
	private const ALLOWED_STATUSES = [
		'registered',
		'attended',
		'no_show',
		'late_cancel',
		'excused',
	];

	/**
	 * Registers the AJAX handler.
	 * Called from Admin::init() before wp_ajax_* fires.
	 */
	public function register_ajax_hooks(): void {
		add_action( 'wp_ajax_gather_grove_mark_attendance', [ $this, 'ajax_mark_attendance' ] );
		add_action( 'wp_ajax_gather_grove_late_cancel_preview', [ $this, 'ajax_late_cancel_preview' ] );
		add_action( 'wp_ajax_gather_grove_remove_attendee', [ $this, 'ajax_remove_attendee' ] );
		add_action( 'wp_ajax_gather_grove_remove_waitlist_entry', [ $this, 'ajax_remove_waitlist_entry' ] );
	}

	/**
	 * Whether the current user may read and mark attendance for this session
	 * (audit B7).
	 *
	 * gg_checkin_attendance opens the door; it does not say WHICH sessions.
	 * A manager (gg_manage_bookings) may work any session. Anyone else must
	 * be linked to an instructor post that teaches it — lead of record,
	 * active substitute, or co-instructor (SessionInstructors::teaches(), the
	 * one source of truth) — otherwise every client's name, email and payment
	 * status on every class is one session_id away.
	 */
	public static function can_work_session( int $session_id ): bool {
		if ( $session_id <= 0 ) {
			return false;
		}
		if ( current_user_can( 'gg_manage_bookings' ) ) {
			return true;
		}
		$instructor_id = InstructorController::resolve_instructor_post_id();

		return $instructor_id > 0 && SessionInstructors::teaches( $instructor_id, $session_id );
	}

	/**
	 * Renders the Attendance page.
	 * Requires session_id in the query string.
	 */
	public function render(): void {
		if ( ! current_user_can( 'gg_checkin_attendance' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'gather-grove-booking' ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$session_id = absint( $_GET['session_id'] ?? 0 );
		if ( $session_id <= 0 ) {
			wp_die( esc_html__( 'No session specified.', 'gather-grove-booking' ) );
		}

		if ( ! self::can_work_session( $session_id ) ) {
			wp_die( esc_html__( 'You can only take attendance for sessions you teach.', 'gather-grove-booking' ), '', [ 'response' => 403 ] );
		}

		global $wpdb;
		$sessions_t   = DbTables::sessions();
		$bookings_t   = DbTables::bookings();
		$attendance_t = DbTables::attendance();
		$waitlist_t   = DbTables::waitlist();

		// Load session with class/instructor/location names.
		$session = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT s.id, s.class_id, s.start_datetime, s.end_datetime,
				        s.capacity, s.seats_taken, s.status,
				        p_class.post_title   AS class_name,
				        p_instr.post_title   AS instructor_name,
				        p_loc.post_title     AS location_name
				 FROM %i s
				 LEFT JOIN {$wpdb->posts} p_class ON p_class.ID = s.class_id
				 LEFT JOIN {$wpdb->posts} p_instr  ON p_instr.ID  = s.instructor_id
				 LEFT JOIN {$wpdb->posts} p_loc    ON p_loc.ID    = s.location_id
				 WHERE s.id = %d",
				$sessions_t,
				$session_id
			)
		);

		if ( ! $session ) {
			wp_die( esc_html__( 'Session not found.', 'gather-grove-booking' ) );
		}

		// Load attendees (non-waitlisted bookings) with attendance records.
		$attendees = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT b.id         AS booking_id,
				        b.client_id,
				        b.guest_name,
				        b.guest_email,
				        b.booking_type,
				        b.payment_status,
				        b.payment_method,
				        b.pay_via,
				        b.amount_paid,
				        b.total_amount,
				        b.client_package_id,
				        b.status     AS booking_status,
				        a.id         AS attendance_id,
				        a.status     AS attendance_status,
				        a.checked_in_at,
				        u.display_name,
				        u.user_email,
				        gc.name      AS gg_client_name,
				        gc.user_id   AS wp_user_id
				 FROM %i b
				 LEFT JOIN %i a
				   ON a.booking_id = b.id AND a.session_id = %d
				 LEFT JOIN %i gc ON gc.id = b.client_id
				 LEFT JOIN {$wpdb->users} u ON u.ID = gc.user_id
				 WHERE b.session_id = %d
				   AND b.status NOT IN ('waitlisted', 'cancelled')
				 ORDER BY COALESCE( u.display_name, gc.name, b.guest_name ) ASC",
				$bookings_t,
				$attendance_t,
				$session_id,
				DbTables::clients(),
				$session_id
			)
		);

		// Load waitlist.  Includes 'notified' rows (the person with the active
		// offer) alongside 'waiting' rows so admins can see who's been pinged
		// and when their claim window expires.  'accepted', 'declined', and
		// 'expired' rows are terminal and drop off this view.
		$waitlist = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT w.id, w.position, w.status, w.notified_at, w.accept_by,
				        w.client_id, w.guest_email, w.guest_name,
				        u.display_name, u.user_email,
				        gc.name AS gg_client_name,
				        gc.user_id AS wp_user_id
				 FROM %i w
				 LEFT JOIN %i gc ON gc.id = w.client_id
				 LEFT JOIN {$wpdb->users} u ON u.ID = gc.user_id
				 WHERE w.session_id = %d
				   AND w.status IN ('waiting','notified')
				 ORDER BY ( w.status = 'notified' ) DESC, w.position ASC",
				$waitlist_t,
				DbTables::clients(),
				$session_id
			)
		);

		$timezone    = DateTimeHelper::get_site_timezone();
		$date_format = SettingsManager::get( 'general.date_format', get_option( 'date_format', 'F j, Y' ) );
		$time_format = SettingsManager::get( 'general.time_format', get_option( 'time_format', 'g:i a' ) );
		$currency    = SettingsManager::get( 'general.currency', 'USD' );

		try {
			$local_dt = DateTimeHelper::to_local(
				DateTimeHelper::from_db( $session->start_datetime ),
				$timezone
			);
			$session_display = DateTimeHelper::wp_format( $local_dt, $date_format . ' ' . $time_format );
		} catch ( \Exception $e ) {
			$session_display = $session->start_datetime;
		}

		$capacity = absint( $session->capacity );
		$taken    = absint( $session->seats_taken );
		$pct      = $capacity > 0 ? min( 100, (int) round( $taken / $capacity * 100 ) ) : 0;

		$fill_class = 'gg-booking-capacity-bar__fill';
		if ( $pct >= 90 ) {
			$fill_class .= ' gg-booking-capacity-bar__fill--high';
		} elseif ( $pct >= 70 ) {
			$fill_class .= ' gg-booking-capacity-bar__fill--medium';
		}

		$sessions_url = admin_url( 'admin.php?page=gg-booking-sessions' );

		// Count confirmed bookings to decide whether to show the message button.
		$confirmed_count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				 WHERE session_id = %d AND status = 'confirmed'",
				$bookings_t,
				$session_id
			)
		);

		$can_message = current_user_can( 'gg_manage_bookings' ) || current_user_can( 'gg_instructor' );

		// Completed (past) sessions are addable too — the backfill path:
		// a client attended but was never registered. The manual-booking
		// endpoint stamps them 'attended' and skips the confirmation
		// email; only cancelled sessions stay closed.
		$can_add_client = current_user_can( 'gg_manage_bookings' )
			&& in_array( (string) ( $session->status ?? '' ), [ 'scheduled', 'completed' ], true );
		$session_is_past = strtotime( (string) $session->start_datetime ) <= time();
		$session_label_for_modal = trim(
			( $session->class_name ?? '' ) . ' — ' . $session_display
		);
		$session_dropin_price = number_format(
			(float) get_post_meta( (int) $session->class_id, 'gg_class_price_dropin', true ),
			2, '.', ''
		);

		// The session card's head actions. Every id, class and data-* here is
		// read by gather-grove-admin.js (Add Client → the manual-booking
		// modal; Message All → the message-participants modal).
		$header_actions = '';
		if ( $can_add_client ) {
			$header_actions .= sprintf(
				'<button type="button" class="button button-primary gg-booking-add-client-btn" data-session-id="%s" data-session-label="%s" data-past="%s" data-dropin-price="%s">%s</button>',
				esc_attr( (string) $session_id ),
				esc_attr( $session_label_for_modal ),
				esc_attr( $session_is_past ? '1' : '0' ),
				esc_attr( $session_dropin_price ),
				esc_html__( '+ Add Client', 'gather-grove-booking' )
			);
		}
		if ( $can_message && $confirmed_count > 0 ) {
			$header_actions .= sprintf(
				'<button type="button" class="button gg-booking-message-participants-btn" data-session-id="%s" data-session-name="%s" data-nonce="%s" data-confirmed="%s">%s</button>',
				esc_attr( (string) $session_id ),
				esc_attr( (string) ( $session->class_name ?? '' ) ),
				esc_attr( wp_create_nonce( 'gather_grove_message_participants' ) ),
				esc_attr( (string) $confirmed_count ),
				esc_html__( 'Message All Participants', 'gather-grove-booking' )
			);
		}

		Ui::page_open(
			__( 'Attendance', 'gather-grove-booking' ),
			Ui::page_action( __( '← Back to Sessions', 'gather-grove-booking' ), $sessions_url )
		);

		// ── Session card ─────────────────────────────────────────────────
		Ui::card_open( (string) ( $session->class_name ?? '—' ), '', $header_actions, 'gg-booking-session-card' );
		?>
		<div class="gg-booking-session-header__meta">
			<span>
				<strong><?php esc_html_e( 'Date & Time:', 'gather-grove-booking' ); ?></strong>
				<?php echo esc_html( $session_display ); ?>
			</span>
			<?php if ( ! empty( $session->instructor_name ) ) : ?>
				<span>
					<strong><?php esc_html_e( 'Instructor:', 'gather-grove-booking' ); ?></strong>
					<?php echo esc_html( $session->instructor_name ); ?>
				</span>
			<?php endif; ?>
			<?php if ( ! empty( $session->location_name ) ) : ?>
				<span>
					<strong><?php esc_html_e( 'Location:', 'gather-grove-booking' ); ?></strong>
					<?php echo esc_html( $session->location_name ); ?>
				</span>
			<?php endif; ?>
			<span><?php $this->status_badge( (string) ( $session->status ?? '' ) ); ?></span>
		</div>

		<div class="gg-booking-session-capacity">
			<strong><?php esc_html_e( 'Capacity:', 'gather-grove-booking' ); ?></strong>
			<div class="gg-booking-capacity-bar">
				<div class="gg-booking-capacity-bar__track">
					<div class="<?php echo esc_attr( $fill_class ); ?>" style="width:<?php echo esc_attr( (string) $pct ); ?>%"></div>
				</div>
				<span class="gg-booking-capacity-bar__label">
					<?php echo esc_html( $taken . ' / ' . $capacity ); ?>
				</span>
			</div>
		</div>
		<?php
		Ui::card_close();

		// ── Attendees ────────────────────────────────────────────────────
		Ui::card_open( __( 'Attendees', 'gather-grove-booking' ), '', '', 'gg-booking-card--table' );

		if ( empty( $attendees ) ) :
			Ui::empty_state( __( 'No bookings for this session.', 'gather-grove-booking' ), '', '', '', true );
		else :
			Ui::table_open( [
				__( 'Name', 'gather-grove-booking' ),
				__( 'Email', 'gather-grove-booking' ),
				__( 'Type', 'gather-grove-booking' ),
				__( 'Payment', 'gather-grove-booking' ),
				__( 'Attendance', 'gather-grove-booking' ),
				__( 'Checked In', 'gather-grove-booking' ),
				__( 'Actions', 'gather-grove-booking' ),
			] );

			$can_manage = current_user_can( 'gg_manage_bookings' );

			// One package lookup for the roster (the Payment badge reads it).
			BookingAmountDisplay::prime_rows( $attendees );

			// Who on this roster still owes a signature — asked ONCE for the
			// whole roster (a handful of statements per active waiver) rather
			// than per attendee, where it was ~5 statements a head.
			// Shared with the instructor roster + pre-class email (1.188.0).
			$owing_waiver = \GatherGrove\Booking\Services\WaiverComplianceService::owing_client_ids(
				array_map( static fn( object $a ): int => (int) ( $a->client_id ?? 0 ), $attendees )
			);
			// Optional permissions that are not a yes (rule 247), one query.
			$opt_permissions = \GatherGrove\Booking\Services\OptionalConsents::statuses_for_clients(
				array_map( static fn( object $a ): int => (int) ( $a->client_id ?? 0 ), $attendees )
			);

			foreach ( $attendees as $attendee ) :
				$name  = ! empty( $attendee->client_id )
					? ( $attendee->display_name ?: ( $attendee->gg_client_name ?: __( 'Client', 'gather-grove-booking' ) ) )
					: ( $attendee->guest_name ?: __( 'Guest', 'gather-grove-booking' ) );
				$email = ! empty( $attendee->client_id )
					? ( $attendee->user_email ?? '' )
					: ( $attendee->guest_email ?? '' );

				$att_status = $attendee->attendance_status ?? 'registered';
				$booking_id = absint( $attendee->booking_id );

				$payment_method  = (string) ( $attendee->payment_method ?? '' );
				$payment_status  = (string) ( $attendee->payment_status ?? '' );
				$has_card_charge = ( 'stripe' === $payment_method )
					&& in_array( $payment_status, [ 'paid', 'completed' ], true );
				$has_package     = ( 'package' === $payment_method )
					&& ! empty( $attendee->client_package_id );

				$name_html = esc_html( $name );
				if ( ! empty( $attendee->wp_user_id ) ) {
					$client_url = add_query_arg(
						[
							'page'    => 'gg-booking-clients',
							'view'    => 'detail',
							'user_id' => absint( $attendee->wp_user_id ),
						],
						admin_url( 'admin.php' )
					);
					$name_html = '<a href="' . esc_url( $client_url ) . '">' . esc_html( $name ) . '</a>';
				}

				// The check-in checkpoint. A guest booked under the "ask them when they
				// arrive" policy reaches this roster owing a signature, and this row is
				// the moment somebody is standing at the desk in front of the person who
				// can collect it — so the flag belongs on the name, not two screens away
				// on the Waivers report.
				//
				// Derived, never stored: WaiverComplianceService answers from the
				// signatures themselves, so it cannot drift out of step with a waiver
				// that was signed, superseded, or retired since the booking was made.
				$owes_waiver = ! empty( $attendee->client_id )
					&& isset( $owing_waiver[ (int) $attendee->client_id ] );

				try {
					$checkin_display = ! empty( $attendee->checked_in_at )
						? DateTimeHelper::wp_format( DateTimeHelper::to_local(
							DateTimeHelper::from_db( $attendee->checked_in_at ),
							$timezone
						), $time_format )
						: '—';
				} catch ( \Exception $e ) {
					$checkin_display = $attendee->checked_in_at ?? '—';
				}

				$row_actions = $this->attendance_actions_html( $booking_id, $att_status );

				// Pay at the door (#254): check-in is when the money arrives, so
				// the roster carries the same Paid in cash / Paid by check
				// buttons as the Bookings list.
				$owed_at_door = PayAtDoor::is_owed( $attendee )
					? max( 0.0, (float) ( $attendee->total_amount ?? 0 ) - (float) ( $attendee->amount_paid ?? 0 ) )
					: 0.0;
				if ( $can_manage && $owed_at_door > 0 ) {
					$row_actions .= BookingsPage::settle_buttons_html(
						(object) [
							'id'             => $booking_id,
							'payment_method' => $attendee->payment_method,
							'payment_status' => $attendee->payment_status,
							'pay_via'        => $attendee->pay_via ?? null,
						],
						$owed_at_door
					);
				}
				if ( $can_manage ) {
					$row_actions .= sprintf(
						'<button type="button" class="button-link gg-booking-action-link gg-booking-action-link--danger gg-booking-remove-attendee" data-booking-id="%d" data-client-name="%s" data-has-card-charge="%s" data-has-package="%s">%s</button>',
						$booking_id,
						esc_attr( $name ),
						$has_card_charge ? '1' : '0',
						$has_package ? '1' : '0',
						esc_html__( 'Remove', 'gather-grove-booking' )
					);
				}
				?>
				<tr data-booking-id="<?php echo esc_attr( (string) $booking_id ); ?>">
					<td class="gg-booking-table__primary">
						<?php
						echo wp_kses( $name_html, [ 'a' => [ 'href' => [] ] ] );
						if ( $owes_waiver ) {
							echo ' ';
							Ui::badge(
								__( 'Owes a waiver', 'gather-grove-booking' ),
								'warning',
								__( 'This person has not signed a required waiver.', 'gather-grove-booking' )
							);
						}
						foreach ( \GatherGrove\Booking\Services\OptionalConsents::not_yes_lines( $opt_permissions[ (int) ( $attendee->client_id ?? 0 ) ] ?? [] ) as $perm_line ) {
							echo ' ';
							Ui::badge( $perm_line['label'], 'unanswered' === $perm_line['status'] ? 'neutral' : 'cancelled' );
						}
						?>
					</td>
					<td><?php echo esc_html( $email ); ?></td>
					<td><?php $this->status_badge( (string) ( $attendee->booking_type ?? '' ) ); ?></td>
					<td>
						<span class="gg-booking-payment-status"><?php $this->status_badge( (string) BookingAmountDisplay::payment_badge_value( $attendee ) ); ?></span>
						<?php
						if ( $owed_at_door > 0 ) {
							printf(
								'<span class="gg-booking-balance-due">%s</span>',
								esc_html( PayAtDoor::due_label(
									$attendee,
									CurrencyHelper::format( $owed_at_door, (string) SettingsManager::get( 'general.currency', 'USD' ) )
								) )
							);
						}
						?>
					</td>
					<td>
						<?php
						// `.gg-booking-attendance-status` is the hook gather-grove-admin.js
						// rewrites after a mark-attendance call (className + textContent),
						// so the wrapper becomes the badge on first update — the pill
						// inside it is the server-rendered state.
						?>
						<span class="gg-booking-attendance-status"><?php $this->status_badge( (string) $att_status ); ?></span>
					</td>
					<td>
						<span class="gg-booking-checkin-time"><?php echo esc_html( $checkin_display ); ?></span>
					</td>
					<td><?php Ui::row_actions( $row_actions ); ?></td>
				</tr>
			<?php endforeach; ?>
			<?php
			Ui::table_close();
		endif;

		Ui::card_close();

		$this->render_remove_attendee_modal();

		// ── Waitlist ─────────────────────────────────────────────────────
		if ( ! empty( $waitlist ) ) :
			$can_manage_waitlist = current_user_can( 'gg_manage_bookings' );

			$waitlist_headings = [
				__( 'Position', 'gather-grove-booking' ),
				__( 'Name', 'gather-grove-booking' ),
				__( 'Email', 'gather-grove-booking' ),
				__( 'Status', 'gather-grove-booking' ),
				__( 'Added', 'gather-grove-booking' ),
			];
			if ( $can_manage_waitlist ) {
				$waitlist_headings[] = __( 'Actions', 'gather-grove-booking' );
			}

			Ui::card_open( __( 'Waitlist', 'gather-grove-booking' ), '', '', 'gg-booking-card--table' );
			Ui::table_open( $waitlist_headings );

			foreach ( $waitlist as $entry ) :
				$name  = ! empty( $entry->client_id )
					? ( $entry->display_name ?: ( $entry->gg_client_name ?: __( 'Client', 'gather-grove-booking' ) ) )
					: ( $entry->guest_name ?: __( 'Guest', 'gather-grove-booking' ) );
				$email = ! empty( $entry->client_id )
					? ( $entry->user_email ?? '' )
					: ( $entry->guest_email ?? '' );

				$waitlist_name_html = esc_html( $name );
				if ( ! empty( $entry->wp_user_id ) ) {
					$waitlist_client_url = add_query_arg(
						[
							'page'    => 'gg-booking-clients',
							'view'    => 'detail',
							'user_id' => absint( $entry->wp_user_id ),
						],
						admin_url( 'admin.php' )
					);
					$waitlist_name_html = '<a href="' . esc_url( $waitlist_client_url ) . '">' . esc_html( $name ) . '</a>';
				}

				$entry_status   = (string) ( $entry->status ?? 'waiting' );
				$deadline_label = '';
				if ( 'notified' === $entry_status && ! empty( $entry->accept_by ) ) {
					$seconds_left = strtotime( $entry->accept_by . ' UTC' ) - time();
					if ( $seconds_left <= 0 ) {
						$deadline_label = __( 'Expired — awaiting sweep', 'gather-grove-booking' );
					} else {
						$hours   = (int) floor( $seconds_left / HOUR_IN_SECONDS );
						$minutes = (int) floor( ( $seconds_left % HOUR_IN_SECONDS ) / MINUTE_IN_SECONDS );
						$deadline_label = $hours > 0
							? sprintf(
								/* translators: 1: hours, 2: minutes */
								__( 'Expires in %1$dh %2$dm', 'gather-grove-booking' ),
								$hours,
								$minutes
							)
							: sprintf(
								/* translators: %d: minutes */
								__( 'Expires in %dm', 'gather-grove-booking' ),
								max( 1, $minutes )
							);
					}
				}
				?>
				<tr>
					<td><?php echo esc_html( '#' . absint( $entry->position ) ); ?></td>
					<td class="gg-booking-table__primary"><?php echo wp_kses( $waitlist_name_html, [ 'a' => [ 'href' => [] ] ] ); ?></td>
					<td><?php echo esc_html( $email ); ?></td>
					<td>
						<?php
						$this->status_badge( $entry_status );
						if ( '' !== $deadline_label ) {
							echo '<div class="gg-booking-waitlist-deadline">';
							Ui::muted( $deadline_label );
							echo '</div>';
						}
						?>
					</td>
					<td>
						<?php
						if ( 'notified' === $entry_status && ! empty( $entry->notified_at ) ) {
							echo esc_html(
								sprintf(
									/* translators: %s: datetime */
									__( 'Notified %s', 'gather-grove-booking' ),
									mysql2date( $date_format . ' ' . $time_format, get_date_from_gmt( $entry->notified_at ) )
								)
							);
						} else {
							echo '—';
						}
						?>
					</td>
					<?php if ( $can_manage_waitlist ) : ?>
						<td>
							<?php
							Ui::row_actions( sprintf(
								'<button type="button" class="button-link gg-booking-action-link gg-booking-action-link--danger gg-booking-remove-waitlist" data-waitlist-id="%s" data-name="%s">%s</button>',
								esc_attr( (string) $entry->id ),
								esc_attr( $name ),
								esc_html__( 'Remove', 'gather-grove-booking' )
							) );
							?>
						</td>
					<?php endif; ?>
				</tr>
			<?php endforeach; ?>
			<?php
			Ui::table_close();
			Ui::card_close();
		endif;

		Ui::page_close();
	}

	// ── AJAX handler ─────────────────────────────────────────────────────────

	/**
	 * AJAX: update a single attendance record.
	 *
	 * Expected POST params: nonce, booking_id, status.
	 * Returns: { status, checked_in_at } on success.
	 */
	public function ajax_mark_attendance(): void {
		if ( ! wp_verify_nonce(
			sanitize_text_field( wp_unslash( $_POST['nonce'] ?? '' ) ),
			'gather_grove_admin_attendance_action'
		) ) {
			wp_send_json_error( [ 'message' => __( 'Security check failed.', 'gather-grove-booking' ) ], 403 );
		}

		if ( ! current_user_can( 'gg_checkin_attendance' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ], 403 );
		}

		$booking_id = absint( $_POST['booking_id'] ?? 0 );
		$status     = sanitize_text_field( wp_unslash( $_POST['status'] ?? '' ) );

		if ( $booking_id <= 0 ) {
			wp_send_json_error( [ 'message' => __( 'Invalid booking ID.', 'gather-grove-booking' ) ], 400 );
		}

		if ( ! in_array( $status, self::ALLOWED_STATUSES, true ) ) {
			wp_send_json_error( [ 'message' => __( 'Invalid attendance status.', 'gather-grove-booking' ) ], 400 );
		}

		global $wpdb;
		$attendance_t = DbTables::attendance();
		$bookings_t   = DbTables::bookings();

		// Verify the booking exists.
		$booking = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, session_id, client_id FROM %i WHERE id = %d",
				$bookings_t,
				$booking_id
			)
		);

		if ( ! $booking ) {
			wp_send_json_error( [ 'message' => __( 'Booking not found.', 'gather-grove-booking' ) ], 404 );
		}

		if ( ! self::can_work_session( (int) $booking->session_id ) ) {
			wp_send_json_error( [ 'message' => __( 'You can only take attendance for sessions you teach.', 'gather-grove-booking' ) ], 403 );
		}

		$now = current_time( 'mysql', true );

		// Determine check-in time: set when moving to 'attended', clear otherwise.
		$checked_in_at = ( 'attended' === $status ) ? $now : null;

		// Upsert the attendance record.
		$existing = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, status FROM %i WHERE booking_id = %d",
				$attendance_t,
				$booking_id
			)
		);
		$existing_id  = $existing ? (int) $existing->id : 0;
		$prior_status = $existing ? (string) $existing->status : '';

		if ( $existing_id ) {
			$data   = [ 'status' => $status ];
			$format = [ '%s' ];

			if ( null !== $checked_in_at ) {
				$data['checked_in_at']   = $checked_in_at;
				$format[]                = '%s';
			}

			$wpdb->update(
				$attendance_t,
				$data,
				[ 'id' => absint( $existing_id ) ],
				$format,
				[ '%d' ]
			);
			$attendance_id = absint( $existing_id );
		} else {
			$wpdb->insert(
				$attendance_t,
				[
					'session_id'    => absint( $booking->session_id ),
					'booking_id'    => $booking_id,
					'client_id'     => $booking->client_id ? absint( $booking->client_id ) : null,
					'status'        => $status,
					'checked_in_at' => $checked_in_at,
				],
				[ '%d', '%d', '%d', '%s', '%s' ]
			);
			$attendance_id = (int) $wpdb->insert_id;
		}

		// Rule 156 — keep the booking underneath in agreement with the roster.
		// A late cancel carries the staff prompt's money answer (rule 187);
		// LateCancelMoney ignores it for anyone without gg_manage_bookings.
		\GatherGrove\Booking\Services\AttendanceService::sync_booking_lifecycle(
			$booking_id,
			$status,
			get_current_user_id(),
			[
				'money'     => sanitize_key( wp_unslash( $_POST['late_money'] ?? '' ) ),
				'refund_to' => sanitize_key( wp_unslash( $_POST['refund_to'] ?? '' ) ),
			]
		);
		$late_message = 'late_cancel' === $status ? \GatherGrove\Booking\Services\LateCancelMoney::result_message( $booking_id ) : '';

		// Fire the attendance-status action so the automations subsystem
		// (and any future listener) can react. Action only fires for
		// statuses we actually emit — currently 'attended' and 'no_show'.
		if ( in_array( $status, [ 'attended', 'no_show' ], true ) ) {
			do_action(
				'gather_grove_attendance_marked_' . $status,
				$attendance_id,
				$booking_id,
				absint( $booking->session_id ),
				$booking->client_id ? absint( $booking->client_id ) : null
			);
		}

		// Bundle-handshakes §2.3 (THE MOAT) — slash-style bridge event for
		// Courses lesson completion. Fires only on 'attended' status
		// (no_show is the negative case and uses the §2.3 removed-companion
		// hook below). Guests + orphaned clients skipped.
		if ( 'attended' === $status && $booking->client_id ) {
			$user_id = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT user_id FROM %i WHERE id = %d",
				DbTables::clients(),
				absint( $booking->client_id )
			) );
			if ( $user_id > 0 ) {
				do_action(
					'gather_grove/booking/attendance_recorded',
					absint( $booking->session_id ),
					[ $user_id ]
				);
				// Bundle-handshakes §2.8 activity stream — Front Desk
				// admin marking, actor is the current admin.
				\GatherGrove\Booking\Services\ActivityEmitter::session_attended(
					$user_id,
					absint( $booking->session_id ),
					$booking_id,
					get_current_user_id()
				);
			}
		}

		// Bundle-handshakes §2.8 activity stream — the absence is an event in
		// its own right, not the silence left by a missing `session.attended`.
		// Pulse's first-visit-activation and no-show-followup automations read
		// this; without it they cannot tell "did not come" from "not marked yet".
		if ( 'no_show' === $status && $booking->client_id ) {
			$user_id = \GatherGrove\Booking\Services\ActivityEmitter::resolve_user_id_from_client_id( absint( $booking->client_id ) );
			if ( $user_id > 0 ) {
				\GatherGrove\Booking\Services\ActivityEmitter::session_no_show(
					$user_id,
					absint( $booking->session_id ),
					$booking_id,
					get_current_user_id()
				);
			}
		}

		// Bundle-handshakes §2.3 companion — fires when a prior 'attended'
		// status is flipped to anything else (no_show, registered, etc.).
		// Courses listens here to reverse a lesson completion when
		// `completion_source === 'live_session' && completion_session_id`
		// matches.
		if ( 'attended' === $prior_status && 'attended' !== $status && $booking->client_id ) {
			$user_id = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT user_id FROM %i WHERE id = %d",
				DbTables::clients(),
				absint( $booking->client_id )
			) );
			if ( $user_id > 0 ) {
				do_action(
					'gather_grove/booking/attendance_removed',
					absint( $booking->session_id ),
					[ $user_id ]
				);
			}
		}

		// Format check-in time for JS display.
		$checkin_display = $checked_in_at
			? DateTimeHelper::wp_format( DateTimeHelper::to_local(
				DateTimeHelper::from_db( $checked_in_at ),
				DateTimeHelper::get_site_timezone()
			), SettingsManager::get( 'general.time_format', get_option( 'time_format', 'g:i a' ) ) )
			: '';

		wp_send_json_success( [
			'status'        => $status,
			'checked_in_at' => $checkin_display,
			'message'       => $late_message,
		] );
	}

	/**
	 * AJAX: what each "What happens to the money?" answer would do for this
	 * booking (rule 187) — the labels the late-cancel prompt shows. Nothing
	 * moves. `gg_manage_bookings` only: nobody else is offered the choice.
	 *
	 * Expected POST params: nonce (gather_grove_admin_attendance_action), booking_id.
	 */
	public function ajax_late_cancel_preview(): void {
		if ( ! wp_verify_nonce(
			sanitize_text_field( wp_unslash( $_POST['nonce'] ?? '' ) ),
			'gather_grove_admin_attendance_action'
		) ) {
			wp_send_json_error( [ 'message' => __( 'Security check failed.', 'gather-grove-booking' ) ], 403 );
		}

		if ( ! \GatherGrove\Booking\Services\LateCancelMoney::can_choose() ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ], 403 );
		}

		$preview = \GatherGrove\Booking\Services\LateCancelMoney::preview( absint( $_POST['booking_id'] ?? 0 ) );
		if ( [] === $preview ) {
			wp_send_json_error( [ 'message' => __( 'Booking not found.', 'gather-grove-booking' ) ], 404 );
		}

		wp_send_json_success( $preview );
	}


	// ── Private helpers ──────────────────────────────────────────────────────

	/**
	 * The mark-attendance buttons for an attendee row, as already-escaped
	 * markup for {@see Ui::row_actions()}. `data-action="mark-attendance"`
	 * + `data-booking-id` + `data-status` are what gather-grove-admin.js reads.
	 *
	 * @param int    $booking_id
	 * @param string $current_status  Current attendance status.
	 */
	private function attendance_actions_html( int $booking_id, string $current_status ): string {
		$statuses = [
			'attended'    => __( 'Mark Attended', 'gather-grove-booking' ),
			'no_show'     => __( 'Mark No-Show', 'gather-grove-booking' ),
			'late_cancel' => __( 'Mark Late Cancel', 'gather-grove-booking' ),
		];

		$parts = [];
		foreach ( $statuses as $status => $label ) {
			if ( $status === $current_status ) {
				continue;
			}
			$parts[] = sprintf(
				'<button type="button" class="button-link gg-booking-action-link%s" '
				. 'data-action="mark-attendance" data-booking-id="%d" data-status="%s">%s</button>',
				'attended' === $status ? '' : ' gg-booking-action-link--danger',
				$booking_id,
				esc_attr( $status ),
				esc_html( $label )
			);
		}

		return implode( '', $parts );
	}

	/**
	 * A status pill through Ui::badge(); the raw status doubles as the
	 * variant alias the stylesheet maps (confirmed, paid, no_show, …).
	 */
	private function status_badge( string $status ): void {
		Ui::badge( ucwords( str_replace( '_', ' ', $status ) ), $status );
	}

	/**
	 * Renders the "Remove from Session" modal.
	 *
	 * Shown once per page; row-specific fields (refund, package-credit) are
	 * toggled client-side based on the clicked row's data attributes.
	 */
	private function render_remove_attendee_modal(): void {
		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			return;
		}
		?>
		<div id="gg-booking-remove-attendee-modal" class="gg-booking-admin-modal" style="display:none;">
			<div class="gg-booking-admin-modal__overlay">
				<div class="gg-booking-admin-modal__box" role="dialog" aria-modal="true" aria-labelledby="gg-booking-remove-attendee-title">
					<div class="gg-booking-admin-modal__header">
						<h2 id="gg-booking-remove-attendee-title"><?php esc_html_e( 'Remove from Session', 'gather-grove-booking' ); ?></h2>
						<button type="button" class="gg-booking-admin-modal__close" id="gg-booking-remove-attendee-x" aria-label="<?php esc_attr_e( 'Close', 'gather-grove-booking' ); ?>">&times;</button>
					</div>
					<div class="gg-booking-admin-modal__body">
						<p>
							<?php
							echo wp_kses(
								__( 'Remove <strong id="gg-booking-remove-attendee-name"></strong> from this session?', 'gather-grove-booking' ),
								[ 'strong' => [ 'id' => [] ] ]
							);
							?>
						</p>

						<div class="gg-booking-modal__options">
							<label id="gg-booking-remove-refund-row" style="display:none;">
								<input type="checkbox" id="gg-booking-remove-refund">
								<?php esc_html_e( 'Refund to the card (unticked, the refund terms decide — studio credit by default)', 'gather-grove-booking' ); ?>
							</label>

							<label id="gg-booking-remove-package-row" style="display:none;">
								<input type="checkbox" id="gg-booking-remove-package">
								<?php esc_html_e( 'Restore session credit to their package', 'gather-grove-booking' ); ?>
							</label>

							<label>
								<input type="checkbox" id="gg-booking-remove-notify" checked>
								<?php esc_html_e( 'Email the client a cancellation notice', 'gather-grove-booking' ); ?>
							</label>
						</div>

						<div class="gg-booking-modal__reason">
							<label for="gg-booking-remove-reason">
								<?php esc_html_e( 'Reason (optional — appears in the client email and booking history)', 'gather-grove-booking' ); ?>
							</label>
							<textarea
								id="gg-booking-remove-reason"
								rows="3"
								class="large-text"
								placeholder="<?php esc_attr_e( 'e.g. Duplicate booking, studio closure, no-show', 'gather-grove-booking' ); ?>"
							></textarea>
						</div>

						<div id="gg-booking-remove-feedback" style="display:none;"></div>
					</div>
					<div class="gg-booking-admin-modal__footer">
						<button type="button" id="gg-booking-remove-attendee-dismiss" class="button">
							<?php esc_html_e( 'Go Back', 'gather-grove-booking' ); ?>
						</button>
						<button type="button" id="gg-booking-remove-attendee-confirm" class="button button-primary gg-booking-button--danger">
							<?php esc_html_e( 'Remove from Session', 'gather-grove-booking' ); ?>
						</button>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * AJAX: remove an attendee from a session.
	 *
	 * Cancels the booking via BookingService::cancel_booking() so seats are
	 * released and the waitlist is promoted. Optionally refunds a Stripe
	 * charge, restores package credit, and suppresses the client email.
	 *
	 * Expected POST params:
	 *   nonce                   (gg_admin_attendance_action)
	 *   booking_id              int
	 *   reason                  string
	 *   refund                  '1'|'0'
	 *   restore_package_credit  '1'|'0'
	 *   notify                  '1'|'0'
	 */
	public function ajax_remove_attendee(): void {
		global $wpdb;

		if ( ! wp_verify_nonce(
			sanitize_text_field( wp_unslash( $_POST['nonce'] ?? '' ) ),
			'gather_grove_admin_attendance_action'
		) ) {
			wp_send_json_error( [ 'message' => __( 'Security check failed.', 'gather-grove-booking' ) ], 403 );
		}

		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ], 403 );
		}

		$booking_id = absint( $_POST['booking_id'] ?? 0 );
		$reason     = sanitize_textarea_field( wp_unslash( $_POST['reason'] ?? '' ) );
		$do_refund  = '1' === sanitize_text_field( wp_unslash( $_POST['refund'] ?? '0' ) );
		$do_package = '1' === sanitize_text_field( wp_unslash( $_POST['restore_package_credit'] ?? '0' ) );
		$do_notify  = '1' === sanitize_text_field( wp_unslash( $_POST['notify'] ?? '1' ) );

		if ( $booking_id <= 0 ) {
			wp_send_json_error( [ 'message' => __( 'Invalid booking.', 'gather-grove-booking' ) ], 400 );
		}

		$bookings_t = DbTables::bookings();
		$booking    = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT b.*, p.post_title AS class_name
				 FROM %i b
				 INNER JOIN %i s ON s.id = b.session_id
				 INNER JOIN {$wpdb->posts} p ON p.ID = s.class_id
				 WHERE b.id = %d",
				$bookings_t,
				DbTables::sessions(),
				$booking_id
			)
		);

		if ( ! $booking ) {
			wp_send_json_error( [ 'message' => __( 'Booking not found.', 'gather-grove-booking' ) ], 404 );
		}

		if ( 'confirmed' !== (string) $booking->status ) {
			wp_send_json_error( [ 'message' => __( 'Booking is not confirmed; cannot remove.', 'gather-grove-booking' ) ], 400 );
		}

		// Suppress the cancellation email if the admin unchecked "notify".
		// Must be set BEFORE cancel_booking(), which fires the hook synchronously.
		if ( ! $do_notify ) {
			set_transient( 'gather_grove_suppress_cancel_' . $booking_id, 1, 30 );
		}

		$service   = new BookingService();
		// Audit B14: cancel_booking() now returns the pack seats itself. When
		// the admin left "restore package credit" unticked, tell it to keep
		// the debit (same 30s transient pattern as the email suppression).
		$is_pack_booking = 'package' === (string) $booking->payment_method && ! empty( $booking->client_package_id );
		if ( $is_pack_booking && ! $do_package ) {
			set_transient( 'gather_grove_keep_pack_debit_' . $booking_id, 1, 30 );
		}
		// "Refund to the card" ticked: the cancel itself sends the money to
		// the card (CancellationRefund, rule 162). Unticked, the refund terms
		// decide (studio credit by default) as for every cancel since 1.184.0.
		// Before 1.232 a second, hand-rolled Stripe refund ran AFTER the cancel
		// had already returned the money as credit — paying the client twice.
		\GatherGrove\Booking\Services\CancellationRefund::$last = null;
		$cancel_opts = $do_refund ? [ 'by_staff' => true, 'staff_refund_to' => \GatherGrove\Booking\Services\CancellationRefund::TO_CARD ] : [];
		$cancelled   = $service->cancel_booking( $booking_id, $reason, get_current_user_id(), true, $cancel_opts );
		delete_transient( 'gather_grove_keep_pack_debit_' . $booking_id );

		if ( ! $cancelled ) {
			// Clean up the transient so it doesn't silence a later legitimate cancel.
			if ( ! $do_notify ) {
				delete_transient( 'gather_grove_suppress_cancel_' . $booking_id );
			}
			wp_send_json_error( [
				'message' => __( 'Could not remove attendee. Booking may already be cancelled.', 'gather-grove-booking' ),
			] );
		}

		$warnings = [];

		$refund = \GatherGrove\Booking\Services\CancellationRefund::$last;
		if ( is_array( $refund ) && 'error' === ( $refund['status'] ?? '' ) ) {
			$warnings[] = __( 'The refund failed. Process it manually from the Bookings page.', 'gather-grove-booking' );
		}

		// Optional: restore the seats this booking consumed to the client's
		// package — all group_size of them (audit B14). When the row is also
		// being cancelled below, run_cancellation() restores them itself.
		$restore_here = $do_package && $is_pack_booking && ! $cancelled;
		if ( $restore_here ) {
			// Without packages there is no pack balance to hand seats back to,
			// so the restore is skipped (a leftover pack booking still removes).
			
		}

		Logger::info( 'Attendee removed from session', [
			'booking_id'     => $booking_id,
			'session_id'     => (int) $booking->session_id,
			'removed_by'     => get_current_user_id(),
			'refund'         => $do_refund,
			'restore_credit' => $do_package,
			'notified'       => $do_notify,
		] );

		$message = __( 'Attendee removed from session.', 'gather-grove-booking' );
		if ( ! empty( $warnings ) ) {
			$message .= ' ' . implode( ' ', $warnings );
		}

		wp_send_json_success( [
			'message'    => $message,
			'booking_id' => $booking_id,
		] );
	}

	/**
	 * AJAX: remove a single waitlist entry from the Attendance page.
	 *
	 * Reuses WaitlistService::remove_entry() so the row is deleted and
	 * subsequent waiting positions are renumbered, keeping the queue tight.
	 * No owner check — admin authority via gg_manage_bookings cap.
	 *
	 * Expected POST params: nonce (gg_admin_attendance_action), waitlist_id.
	 */
	public function ajax_remove_waitlist_entry(): void {
		if ( ! wp_verify_nonce(
			sanitize_text_field( wp_unslash( $_POST['nonce'] ?? '' ) ),
			'gather_grove_admin_attendance_action'
		) ) {
			wp_send_json_error( [ 'message' => __( 'Security check failed.', 'gather-grove-booking' ) ], 403 );
		}

		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ], 403 );
		}

		$waitlist_id = absint( $_POST['waitlist_id'] ?? 0 );

		if ( $waitlist_id <= 0 ) {
			wp_send_json_error( [ 'message' => __( 'Invalid waitlist entry.', 'gather-grove-booking' ) ], 400 );
		}

		$service = new WaitlistService();
		$removed = $service->remove_entry( $waitlist_id );

		if ( ! $removed ) {
			wp_send_json_error(
				[ 'message' => __( 'Could not remove waitlist entry. It may no longer exist.', 'gather-grove-booking' ) ],
				404
			);
		}

		Logger::info( 'Waitlist entry removed by admin', [
			'waitlist_id' => $waitlist_id,
			'removed_by'  => get_current_user_id(),
		] );

		wp_send_json_success( [
			'message'     => __( 'Waitlist entry removed.', 'gather-grove-booking' ),
			'waitlist_id' => $waitlist_id,
		] );
	}
}
