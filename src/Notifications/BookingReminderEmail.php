<?php
/**
 * Sends a pre-class reminder email ~24 hours before the session.
 *
 * Subject line reads "Today at [Time]" or "Tomorrow at [Time]" depending
 * on whether the session starts on the same calendar day or the next day
 * relative to the current moment in the location's timezone.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Admin\Settings\EmailSettings;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Services\Zoom\ZoomJoinDetails;
use GatherGrove\Booking\Utilities\LocationAddress;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\Logger;

final class BookingReminderEmail extends EmailNotification {

	private string $recipient_email     = '';
	private ?int   $recipient_user_id_v = null;
	private string $client_name         = '';
	private string $class_name          = '';
	private string $session_date        = '';
	private string $session_time        = '';
	private string $location_name       = '';
	private string $location_address    = '';
	private string $location_timezone   = '';
	private string $instructor_name     = '';
	private string $virtual_url         = '';
	private string $zoom_meeting_id     = '';
	private bool   $is_today            = false;
	private int    $class_id            = 0;
	private int    $instructor_id       = 0;

	/**
	 * @param int $booking_id  Row ID in gg_bookings.
	 */
	public function __construct( private readonly int $booking_id ) {
		$this->load();
	}

	// ── EmailNotification abstract methods ────────────────────────────────────

	public function get_recipient(): string {
		return $this->recipient_email;
	}

	protected function get_subject(): string {
		$stored = (string) SettingsManager::get( 'email.templates.booking_reminder.subject', '' );
		if ( '' !== $stored ) {
			return $this->replace_placeholders( $stored );
		}

		if ( empty( $this->class_name ) ) {
			return $this->subject_with_labels(
				__( 'Reminder: Your Upcoming {class_label_singular}', 'gather-grove-booking' ),
				$this->label_tokens( $this->class_id, $this->instructor_id )
			);
		}

		if ( $this->is_today ) {
			return sprintf(
				/* translators: 1: class name  2: time */
				__( 'Reminder: %1$s Today at %2$s', 'gather-grove-booking' ),
				$this->class_name,
				$this->session_time
			);
		}

		return sprintf(
			/* translators: 1: class name  2: time */
			__( 'Reminder: %1$s Tomorrow at %2$s', 'gather-grove-booking' ),
			$this->class_name,
			$this->session_time
		);
	}

	protected function get_content(): string {
		$stored_body = (string) SettingsManager::get( 'email.templates.booking_reminder.body', '' );
		$intro       = '' !== $stored_body ? $this->replace_placeholders( $stored_body ) : '';

		$tokens = array_merge(
			[
				'{client_name}'     => $this->client_name,
				'{class_name}'      => $this->class_name,
				'{session_date}'    => $this->session_date,
				'{session_time}'    => $this->session_time,
				'{location_name}'   => $this->location_name,
				'{instructor_name}' => $this->instructor_name,
			],
			$this->label_tokens( $this->class_id, $this->instructor_id )
		);

		// Heading default mirrors the template's own conditional default —
		// "See you today!" / "See you tomorrow!" depending on $is_today.
		// Studios who set a custom heading override this entirely.
		$default_heading = $this->is_today
			? __( 'See you today!', 'gather-grove-booking' )
			: __( 'See you tomorrow!', 'gather-grove-booking' );

		$cta_url = $this->template_cta_url_for( 'booking_reminder', $this->virtual_url );

		return $this->get_template(
			'booking-reminder.php',
			[
				'client_name'      => $this->client_name,
				'class_name'       => $this->class_name,
				'session_date'     => $this->session_date,
				'session_time'     => $this->session_time,
				'location_name'    => $this->location_name,
				'location_address' => $this->location_address,
				'instructor_name'  => $this->instructor_name,
				'virtual_url'      => $this->virtual_url,
				'is_today'         => $this->is_today,
				'intro'            => $intro,
				'heading'          => $this->template_heading_for( 'booking_reminder', $default_heading, $tokens ),
				// ONE "prepare" block (it used to be hardcoded beside this
				// editable box, so studios saw the tips twice and could edit
				// only one copy). Default tips show until the studio saves the
				// field; saved blank hides the block.
				'extra_info'       => $this->template_notice_for( 'booking_reminder', EmailSettings::default_notice( 'booking_reminder' ), $tokens ),
				'notice_heading'   => $this->replace_template_tokens( __( 'Preparing for your {class_label_singular_lower}', 'gather-grove-booking' ), $tokens ),
				'cta_label'        => $this->template_cta_label_for( 'booking_reminder', __( 'Join the {class_label_singular_lower} online', 'gather-grove-booking' ), $tokens ),
				'cta_url'          => $cta_url,
				'zoom_backup'      => $this->zoom_backup( '' !== $cta_url ? $cta_url : $this->virtual_url ),
				'signoff'          => $this->template_signoff_for( 'booking_reminder', '', $tokens ),
				'class_id'         => $this->class_id,
				'instructor_id'    => $this->instructor_id,
			]
		);
	}

	/**
	 * Meeting ID + passcode printed under the Join button, for a member whose
	 * link opens Zoom asking for a passcode (a device quirk — the link itself
	 * carries it). Null = not a Zoom link, or the studio turned the line off.
	 *
	 * @return array{meeting_id: string, passcode: string}|null
	 */
	private function zoom_backup( string $join_url ): ?array {
		if ( '' === $this->virtual_url ) {
			return null;
		}

		// The stored meeting ID only describes the session's own link.
		$known_id = $join_url === $this->virtual_url ? $this->zoom_meeting_id : '';
		$details  = ( new ZoomJoinDetails() )->for_link( $join_url, $known_id );

		/**
		 * Filters the "join by Meeting ID" backup line in the reminder email.
		 * Return null to leave it out.
		 *
		 * @param array{meeting_id: string, passcode: string}|null $details
		 * @param int                                              $booking_id
		 */
		return apply_filters( 'gather_grove/booking/reminder_zoom_backup', $details, $this->booking_id );
	}

	/**
	 * Replaces {placeholder} tokens in a subject or body template.
	 */
	private function replace_placeholders( string $text ): string {
		$text = str_replace(
			[ '{client_name}', '{class_name}', '{session_date}', '{session_time}', '{location_name}', '{instructor_name}' ],
			[ $this->client_name, $this->class_name, $this->session_date, $this->session_time, $this->location_name, $this->instructor_name ],
			$text
		);
		return $this->replace_template_tokens( $text, $this->label_tokens( $this->class_id, $this->instructor_id ) );
	}

	// ── Audit log overrides ───────────────────────────────────────────────────

	protected function get_notification_type(): string {
		return 'reminder';
	}

	protected function get_related_id(): int {
		return $this->booking_id;
	}

	protected function get_related_type(): string {
		return 'booking';
	}

	protected function get_recipient_user_id(): ?int {
		return $this->recipient_user_id_v;
	}

	// ── Data loading ──────────────────────────────────────────────────────────

	private function load(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT b.id, b.client_id, b.guest_name, b.guest_email,
				        s.start_datetime, s.class_id, s.location_id,
				        s.instructor_id, s.virtual_url, s.zoom_meeting_id
				 FROM %i b
				 JOIN %i s ON s.id = b.session_id
				 WHERE b.id = %d",
				DbTables::bookings(),
				DbTables::sessions(),
				$this->booking_id
			)
		);

		if ( ! $row ) {
			Logger::error(
				'BookingReminderEmail: booking not found.',
				[ 'booking_id' => $this->booking_id ]
			);
			return;
		}

		// ── Recipient ─────────────────────────────────────────────────────────
		// gg_bookings.client_id is gg_clients.id — resolve to WP user via gg_clients.
		if ( ! empty( $row->client_id ) ) {
			global $wpdb;
			$wp_user_id = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT user_id FROM %i WHERE id = %d",
					DbTables::clients(),
					(int) $row->client_id
				)
			);
			$user = $wp_user_id > 0 ? get_userdata( $wp_user_id ) : null;
			if ( $user ) {
				$this->recipient_email     = $user->user_email;
				$this->client_name         = $user->display_name;
				$this->recipient_user_id_v = $wp_user_id;
			}
		}

		if ( empty( $this->recipient_email ) ) {
			$this->recipient_email = $row->guest_email ?? '';
			$this->client_name     = $row->guest_name  ?? '';
		}

		// ── Class ─────────────────────────────────────────────────────────────
		$this->class_id      = (int) $row->class_id;
		$this->instructor_id = (int) $row->instructor_id;
		$class_post          = get_post( (int) $row->class_id );
		$this->class_name = $class_post ? $class_post->post_title : '';

		// ── Location ─────────────────────────────────────────────────────────
		$location_id             = (int) $row->location_id;
		$location_post           = get_post( $location_id );
		$this->location_name     = $location_post ? $location_post->post_title : '';
		$this->location_timezone = (string) get_post_meta( $location_id, 'gg_location_timezone', true );

		if ( empty( $this->location_timezone ) ) {
			$this->location_timezone = DateTimeHelper::get_site_timezone();
		}

		$this->location_address = LocationAddress::single_line( $location_id );

		// ── Instructor ────────────────────────────────────────────────────────
		$instructor_post       = get_post( (int) $row->instructor_id );
		$this->instructor_name = $instructor_post ? $instructor_post->post_title : '';

		// ── Virtual URL ───────────────────────────────────────────────────────
		$this->virtual_url = $row->virtual_url ?? '';
		$this->zoom_meeting_id = (string) ( $row->zoom_meeting_id ?? '' );

		// ── Dates and "today vs tomorrow" ─────────────────────────────────────
		try {
			$tz        = new \DateTimeZone( $this->location_timezone );
			$session   = DateTimeHelper::from_db( $row->start_datetime )->setTimezone( $tz );
			$now_local = DateTimeHelper::now_utc()->setTimezone( $tz );

			$this->session_date = DateTimeHelper::i18n_format( $session, 'l, F j, Y' );
			$this->session_time = \GatherGrove\Booking\Utilities\DateTimeHelper::with_zone( $session, 'g:i A' );
			$this->is_today     = $session->format( 'Y-m-d' ) === $now_local->format( 'Y-m-d' );
		} catch ( \Throwable $e ) {
			Logger::error( 'BookingReminderEmail: date conversion failed.', [ 'error' => $e->getMessage() ] );
		}
	}
}
