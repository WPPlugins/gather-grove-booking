<?php
/**
 * Confirms to a client or guest that they have been added to the waitlist.
 *
 * Includes their position in the queue and explains what happens next.
 * Sent immediately after a successful insert into gg_waitlist; not sent
 * on duplicate-join attempts (WaitlistService skips firing the action).
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Admin\Settings\EmailSettings;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\Logger;

final class WaitlistJoinedEmail extends EmailNotification {

	private string $recipient_email     = '';
	private ?int   $recipient_user_id_v = null;
	private string $client_name         = '';
	private string $class_name          = '';
	private string $session_date        = '';
	private string $session_time        = '';
	private int    $position            = 0;
	private int    $accept_window_hours = 12;
	private string $location_timezone   = '';
	private string $schedule_url        = '';

	/**
	 * @param int $waitlist_id  Row ID in gg_waitlist.
	 */
	public function __construct( private readonly int $waitlist_id ) {
		$this->load();
	}

	// ── EmailNotification abstract methods ────────────────────────────────────

	public function get_recipient(): string {
		return $this->recipient_email;
	}

	protected function get_subject(): string {
		$stored = (string) SettingsManager::get( 'email.templates.waitlist_joined.subject', '' );
		if ( '' !== $stored ) {
			return $this->replace_placeholders( $stored );
		}

		if ( empty( $this->class_name ) ) {
			return __( "You're on the waitlist", 'gather-grove-booking' );
		}

		return sprintf(
			/* translators: %s: class name */
			__( "You're on the waitlist for %s", 'gather-grove-booking' ),
			$this->class_name
		);
	}

	protected function get_content(): string {
		$stored_body = (string) SettingsManager::get( 'email.templates.waitlist_joined.body', '' );
		$intro       = '' !== $stored_body ? $this->replace_placeholders( $stored_body ) : '';

		$tokens = [
			'{client_name}'  => $this->client_name,
			'{class_name}'   => $this->class_name,
			'{session_date}' => $this->session_date,
			'{session_time}' => $this->session_time,
			'{position}'     => (string) $this->position,
			'{accept_window_hours}' => (string) $this->accept_window_hours,
		];
		// Custom Labels (rule 124) so CTA / heading defaults and studio-typed
		// text can say {class_label_singular} etc.
		$tokens += $this->label_tokens();

		return $this->get_template(
			'waitlist-joined.php',
			[
				'client_name'         => $this->client_name,
				'class_name'          => $this->class_name,
				'session_date'        => $this->session_date,
				'session_time'        => $this->session_time,
				'position'            => $this->position,
				'accept_window_hours' => $this->accept_window_hours,
				'schedule_url'        => $this->schedule_url,
				'intro'               => $intro,
				'heading'             => $this->template_heading_for( 'waitlist_joined', __( "You're on the waitlist", 'gather-grove-booking' ), $tokens ),
				// ONE "what happens next" block: the template used to hardcode
				// it beside this editable box. Default text shows until the
				// studio saves the field; saved blank hides it.
				'extra_info' => $this->template_notice_for( 'waitlist_joined', EmailSettings::default_notice( 'waitlist_joined' ), $tokens ),
				'cta_label'  => $this->template_cta_label_for( 'waitlist_joined', __( 'Browse Other {class_label_plural}', 'gather-grove-booking' ), $tokens ),
				'cta_url'    => $this->template_cta_url_for( 'waitlist_joined', $this->schedule_url ),
				'signoff'             => $this->template_signoff_for( 'waitlist_joined', '', $tokens ),
			]
		);
	}

	/**
	 * Replaces {placeholder} tokens in a subject or body template.
	 */
	private function replace_placeholders( string $text ): string {
		// Stored subject/body may use the label tokens the Placeholders hint
		// lists ({class_label_singular} …) — resolve them like the defaults do.
		$text = $this->replace_template_tokens( $text, $this->label_tokens() );
		return str_replace(
			[ '{client_name}', '{class_name}', '{session_date}', '{session_time}', '{position}' ],
			[ $this->client_name, $this->class_name, $this->session_date, $this->session_time, (string) $this->position ],
			$text
		);
	}

	// ── Audit log overrides ───────────────────────────────────────────────────

	protected function get_notification_type(): string {
		return 'waitlist_joined';
	}

	protected function get_related_id(): int {
		return $this->waitlist_id;
	}

	protected function get_related_type(): string {
		return 'waitlist';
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
				"SELECT w.id, w.client_id, w.guest_name, w.guest_email,
				        w.position, w.session_id,
				        s.start_datetime, s.class_id, s.location_id
				 FROM %i w
				 JOIN %i s ON s.id = w.session_id
				 WHERE w.id = %d",
				DbTables::waitlist(),
				DbTables::sessions(),
				$this->waitlist_id
			)
		);

		if ( ! $row ) {
			Logger::error(
				'WaitlistJoinedEmail: waitlist entry not found.',
				[ 'waitlist_id' => $this->waitlist_id ]
			);
			return;
		}

		// ── Recipient ─────────────────────────────────────────────────────────
		// gg_waitlist.client_id is gg_clients.id — resolve to WP user via gg_clients.
		if ( ! empty( $row->client_id ) ) {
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
		$class_post       = get_post( (int) $row->class_id );
		$this->class_name = $class_post ? $class_post->post_title : '';

		// ── Position + accept-window setting ──────────────────────────────────
		$this->position            = (int) ( $row->position ?? 0 );
		$this->accept_window_hours = (int) SettingsManager::get( 'booking.waitlist_accept_window_hours', 12 );

		// ── Location timezone ─────────────────────────────────────────────────
		$this->location_timezone = (string) get_post_meta( (int) $row->location_id, 'gg_location_timezone', true );
		if ( empty( $this->location_timezone ) ) {
			$this->location_timezone = DateTimeHelper::get_site_timezone();
		}

		// ── Dates ─────────────────────────────────────────────────────────────
		try {
			$tz = new \DateTimeZone( $this->location_timezone );
			$dt = DateTimeHelper::from_db( $row->start_datetime )->setTimezone( $tz );

			$this->session_date = DateTimeHelper::i18n_format( $dt, 'l, F j, Y' );
			$this->session_time = \GatherGrove\Booking\Utilities\DateTimeHelper::with_zone( $dt, 'g:i A' );
		} catch ( \Throwable $e ) {
			Logger::error( 'WaitlistJoinedEmail: date conversion failed.', [ 'error' => $e->getMessage() ] );
		}

		// ── Schedule URL ──────────────────────────────────────────────────────
		$schedule_page_url = (string) SettingsManager::get( 'general.schedule_page_url', '' );
		$this->schedule_url = '' !== $schedule_page_url ? $schedule_page_url : home_url( '/' );
	}
}
