<?php
/**
 * Notifies a waitlisted client or guest that a seat has opened up.
 *
 * Includes the claim deadline (accept_by) and a direct booking URL so the
 * recipient can secure their spot before it expires.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Services\WaitlistService;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\Logger;

final class WaitlistNotifiedEmail extends EmailNotification {

	private string $recipient_email     = '';
	private ?int   $recipient_user_id_v = null;
	private string $client_name         = '';
	private string $class_name          = '';
	private string $session_date        = '';
	private string $session_time        = '';
	private string $accept_by_datetime  = '';
	private string $booking_url         = '';
	private string $location_timezone   = '';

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
		$stored = (string) SettingsManager::get( 'email.templates.waitlist_notified.subject', '' );
		if ( '' !== $stored ) {
			return $this->replace_placeholders( $stored );
		}

		if ( empty( $this->class_name ) ) {
			return __( 'A spot opened up – claim it now', 'gather-grove-booking' );
		}

		return sprintf(
			/* translators: 1: class name  2: date */
			__( 'A spot opened up – %1$s on %2$s', 'gather-grove-booking' ),
			$this->class_name,
			$this->session_date
		);
	}

	protected function get_content(): string {
		$stored_body = (string) SettingsManager::get( 'email.templates.waitlist_notified.body', '' );
		$intro       = '' !== $stored_body ? $this->replace_placeholders( $stored_body ) : '';

		$tokens = [
			'{client_name}'  => $this->client_name,
			'{class_name}'   => $this->class_name,
			'{session_date}' => $this->session_date,
			'{session_time}' => $this->session_time,
			'{booking_url}'  => $this->booking_url,
		];
		// Custom Labels (rule 124) so CTA / heading defaults and studio-typed
		// text can say {class_label_singular} etc.
		$tokens += $this->label_tokens();

		return $this->get_template(
			'waitlist-notified.php',
			[
				'client_name'        => $this->client_name,
				'class_name'         => $this->class_name,
				'session_date'       => $this->session_date,
				'session_time'       => $this->session_time,
				'accept_by_datetime' => $this->accept_by_datetime,
				'booking_url'        => $this->booking_url,
				'intro'              => $intro,
				'heading'            => $this->template_heading_for( 'waitlist_notified', __( 'A spot opened up for you!', 'gather-grove-booking' ), $tokens ),
				'extra_info' => $this->template_extra_info_for( 'waitlist_notified', '', $tokens ),
				'cta_label'  => $this->template_cta_label_for( 'waitlist_notified', __( 'Claim Your Spot', 'gather-grove-booking' ), $tokens ),
				'cta_url'    => $this->template_cta_url_for( 'waitlist_notified', $this->booking_url ),
				'signoff'            => $this->template_signoff_for( 'waitlist_notified', '', $tokens ),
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
			[ '{client_name}', '{class_name}', '{session_date}', '{session_time}', '{booking_url}' ],
			[ $this->client_name, $this->class_name, $this->session_date, $this->session_time, $this->booking_url ],
			$text
		);
	}

	// ── Audit log overrides ───────────────────────────────────────────────────

	protected function get_notification_type(): string {
		return 'waitlist_notified';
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
				"SELECT w.id, w.uuid AS waitlist_uuid, w.client_id, w.guest_name, w.guest_email,
				        w.accept_by, w.notified_at, w.session_id,
				        s.uuid AS session_uuid, s.start_datetime, s.class_id, s.location_id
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
				'WaitlistNotifiedEmail: waitlist entry not found.',
				[ 'waitlist_id' => $this->waitlist_id ]
			);
			return;
		}

		// ── Recipient ─────────────────────────────────────────────────────────
		// gg_waitlist.client_id is gg_clients.id — resolve to WP user via gg_clients.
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
		$class_post       = get_post( (int) $row->class_id );
		$this->class_name = $class_post ? $class_post->post_title : '';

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

			// Accept-by deadline: convert UTC → local, same format as format_datetime().
			if ( ! empty( $row->accept_by ) ) {
				$accept_dt              = DateTimeHelper::from_db( $row->accept_by )->setTimezone( $tz );
				$this->accept_by_datetime = DateTimeHelper::i18n_format( $accept_dt, 'l, F j, Y \a\t g:i A' );
			}
		} catch ( \Throwable $e ) {
			Logger::error( 'WaitlistNotifiedEmail: date conversion failed.', [ 'error' => $e->getMessage() ] );
		}

		// ── Booking URL ───────────────────────────────────────────────────────
		// Directs the recipient to the booking page with this session pre-
		// selected via ?session_id=N — BookingFormWidget reads the param and
		// preloads the matching session.  Resolution mirrors the widget
		// fallback chain (ScheduleWidget, BookNowButton, etc.):
		//   1. general.booking_page_url  (the primary Settings → General URL)
		//   2. booking.booking_page_id   (secondary ID-based setting)
		//   3. home_url( '/' )           (last-resort so the email is never empty)
		$base_url = trim( (string) SettingsManager::get( 'general.booking_page_url', '' ) );

		if ( '' === $base_url ) {
			$booking_page_id = (int) SettingsManager::get( 'booking.booking_page_id', 0 );
			if ( $booking_page_id > 0 ) {
				$base_url = (string) get_permalink( $booking_page_id );
			}
		}

		if ( '' === $base_url ) {
			$base_url = home_url( '/' );
		}

		// Sign the URL so BookingFormWidget can unlock the held-seat booking
		// path for unauthenticated visitors who click the email link. The
		// token binds to notified_at, so it invalidates if the row rolls back
		// to 'waiting' and gets re-promoted later (yielding a new token).
		//
		// URL handles use the uuid column (Session D alignment) when present
		// and fall back to int id for any pre-backfill row. The signed token
		// stays bound to the int id + notified_at internally — BookingFormWidget
		// passes whatever it received through `Waitlist::resolve_handle()` to
		// recover the int id before token verification.
		$session_handle = ! empty( $row->session_uuid )  ? (string) $row->session_uuid  : (int) $row->session_id;
		$query          = [ 'session_id' => $session_handle ];

		if ( ! empty( $row->notified_at ) ) {
			$query['wl'] = ! empty( $row->waitlist_uuid ) ? (string) $row->waitlist_uuid : (int) $row->id;
			$query['t']  = WaitlistService::generate_offer_token(
				(int) $row->id,
				(string) $row->notified_at
			);
		}

		$this->booking_url = add_query_arg( $query, $base_url );
	}
}
