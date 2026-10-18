<?php
/**
 * Sender for session_changed automations.
 *
 * One row scheduled per confirmed booking when an admin edits a session's
 * date/time/location/instructor. Identifies the booking via row->related_id
 * (related_type='booking') and reads the pre-edit values from the row's
 * payload column to render an old → new comparison.
 *
 * Force-send: marked force_send=true in AutomationType — operationally
 * critical (a moved class is not optional information). Per-client prefs
 * cannot disable it; marketing_opt_in does not apply (operational class).
 *
 * Skipped at dispatch when:
 *   - the booking has been cancelled in the meantime
 *   - the underlying session has been deleted or cancelled
 *   - somehow no payload was provided (cannot show what changed)
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Automations\Senders;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Utilities\DateTimeHelper;

final class SessionChangedSender extends AutomationSender {

	private string $recipient_email     = '';
	private string $client_name         = '';
	private ?int   $user_id             = null;
	private string $studio_name         = '';
	private string $class_name          = '';
	private int    $booking_id          = 0;
	private int    $session_id          = 0;

	private string $old_when            = '';
	private string $new_when            = '';
	private string $old_location        = '';
	private string $new_location        = '';
	private string $old_instructor      = '';
	private string $new_instructor      = '';

	protected function load_context(): bool {
		global $wpdb;

		$booking_id = (int) ( $this->row->related_id ?? 0 );
		if ( $booking_id <= 0 || empty( $this->payload ) ) {
			return false;
		}
		$this->booking_id = $booking_id;

		$booking = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT b.client_id, b.guest_name, b.guest_email, b.status, b.session_id,
				        s.class_id, s.status AS session_status
				 FROM %i b
				 LEFT JOIN %i s ON s.id = b.session_id
				 WHERE b.id = %d",
				DbTables::bookings(),
				DbTables::sessions(),
				$booking_id
			)
		);

		if ( ! $booking ) {
			return false;
		}
		if ( 'cancelled' === ( $booking->status ?? '' ) ) {
			return false;
		}
		// Cancelled after the edit: the cancellation email is the news now,
		// and an "update" about a class that is off would only confuse.
		if ( 'scheduled' !== ( $booking->session_status ?? '' ) ) {
			return false;
		}

		$this->session_id = (int) $booking->session_id;

		// Recipient — gg_clients first, fall back to guest fields.
		if ( ! empty( $booking->client_id ) ) {
			$client = $this->resolve_client( (int) $booking->client_id );
			if ( null !== $client ) {
				$this->recipient_email = $client['email'];
				$this->client_name     = $client['name'];
				$this->user_id         = $client['user_id'];
			}
		}
		if ( '' === $this->recipient_email ) {
			$this->recipient_email = (string) ( $booking->guest_email ?? '' );
			$this->client_name     = (string) ( $booking->guest_name ?? '' );
		}
		if ( '' === $this->recipient_email || ! is_email( $this->recipient_email ) ) {
			return false;
		}

		// Class name from the (possibly updated) session.
		if ( ! empty( $booking->class_id ) ) {
			$class_post       = get_post( (int) $booking->class_id );
			$this->class_name = $class_post ? (string) $class_post->post_title : '';
			$this->label_class_id = (int) $booking->class_id;
		}

		$old      = is_array( $this->payload['old'] ?? null ) ? $this->payload['old'] : [];
		$new      = is_array( $this->payload['new'] ?? null ) ? $this->payload['new'] : [];
		$tz       = (string) ( $this->payload['location_tz'] ?? DateTimeHelper::get_site_timezone() );
		$date_fmt = (string) SettingsManager::get( 'general.date_format', 'F j, Y' );
		$time_fmt = (string) SettingsManager::get( 'general.time_format', 'g:i a' );

		$this->old_when       = $this->format_when( (string) ( $old['start_datetime'] ?? '' ), $tz, $date_fmt . ' · ' . $time_fmt );
		$this->new_when       = $this->format_when( (string) ( $new['start_datetime'] ?? '' ), $tz, $date_fmt . ' · ' . $time_fmt );
		$this->old_location   = $this->lookup_location_title( (int) ( $old['location_id'] ?? 0 ) );
		$this->new_location   = $this->lookup_location_title( (int) ( $new['location_id'] ?? 0 ) );
		$this->old_instructor = $this->lookup_instructor_title( (int) ( $old['instructor_id'] ?? 0 ) );
		$this->new_instructor = $this->lookup_instructor_title( (int) ( $new['instructor_id'] ?? 0 ) );

		$this->studio_name = (string) SettingsManager::get( 'branding.studio_name', (string) get_bloginfo( 'name' ) );

		return true;
	}

	public function get_recipient(): string {
		return $this->recipient_email;
	}

	protected function get_recipient_user_id(): ?int {
		return $this->user_id;
	}

	protected function get_related_id(): int {
		return $this->booking_id;
	}

	protected function get_related_type(): string {
		return 'booking';
	}

	protected function get_subject(): string {
		return $this->template_subject(
			'session_changed',
			/* translators: %s: class name */
		sprintf( __( 'Update: your %s booking has changed', 'gather-grove-booking' ), $this->class_name ?: '{class_label_singular_lower}' ),
			$this->tokens()
		);
	}

	protected function get_content(): string {
		$tokens   = $this->tokens();
		$intro    = $this->template_intro( 'session_changed', $tokens );
		$fallback = sprintf(
			/* translators: 1: client name 2: class name */
			__( 'Hi %1$s, {class_label_with_article} you are booked for has been updated. Here is what changed.', 'gather-grove-booking' ),
			$this->client_name
		);

		$details = [];

		if ( '' !== $this->old_when && '' !== $this->new_when && $this->old_when !== $this->new_when ) {
			$details[] = [ 'label' => __( 'Was', 'gather-grove-booking' ), 'value' => $this->old_when ];
			$details[] = [ 'label' => __( 'Now', 'gather-grove-booking' ), 'value' => $this->new_when ];
		} elseif ( '' !== $this->new_when ) {
			$details[] = [ 'label' => __( 'When', 'gather-grove-booking' ), 'value' => $this->new_when ];
		}

		if ( '' !== $this->old_location && $this->old_location !== $this->new_location ) {
			$details[] = [ 'label' => __( 'Location was', 'gather-grove-booking' ), 'value' => $this->old_location ];
			$details[] = [ 'label' => __( 'Location now', 'gather-grove-booking' ), 'value' => $this->new_location ];
		}

		if ( '' !== $this->old_instructor && $this->old_instructor !== $this->new_instructor ) {
			$details[] = [ 'label' => $this->replace_tokens( __( '{instructor_label_singular} was', 'gather-grove-booking' ), [] ), 'value' => $this->old_instructor ];
			$details[] = [ 'label' => $this->replace_tokens( __( '{instructor_label_singular} now', 'gather-grove-booking' ), [] ), 'value' => $this->new_instructor ];
		}

		return $this->get_template( 'automation-generic.php', [
			'heading'   => $this->template_heading( 'session_changed', __( 'Your {class_label_singular_lower} has been updated', 'gather-grove-booking' ), $tokens ),
			'intro'     => '' !== $intro ? $intro : $this->replace_tokens( $fallback, $tokens ),
			'details'   => $details,
			'cta_label' => $this->template_cta_label( 'session_changed', '', $tokens ),
			'cta_url'   => $this->template_cta_url( 'session_changed', '' ),
			'extra_info' => $this->template_extra_info( 'session_changed', '', $tokens ),
			'signoff'   => $this->template_signoff( 'session_changed', __( 'Your spot is still saved. Reach out if the new details do not work for you.', 'gather-grove-booking' ), $tokens ),
		] );
	}

	private function format_when( string $utc, string $tz, string $fmt ): string {
		if ( '' === $utc ) {
			return '';
		}
		try {
			$dt = DateTimeHelper::to_local( DateTimeHelper::from_db( $utc ), $tz );
			return DateTimeHelper::wp_format( $dt, $fmt );
		} catch ( \Throwable ) {
			return '';
		}
	}

	private function lookup_location_title( int $id ): string {
		if ( $id <= 0 ) {
			return '';
		}
		$post = get_post( $id );
		return $post ? (string) $post->post_title : '';
	}

	private function lookup_instructor_title( int $id ): string {
		if ( $id <= 0 ) {
			return '';
		}
		$post = get_post( $id );
		return $post ? (string) $post->post_title : '';
	}

	/**
	 * @return array<string, string>
	 */
	private function tokens(): array {
		return [
			'{client_name}'      => $this->client_name,
			'{class_name}'       => $this->class_name,
			'{old_when}'         => $this->old_when,
			'{new_when}'         => $this->new_when,
			'{old_location}'     => $this->old_location,
			'{new_location}'     => $this->new_location,
			'{old_instructor}'   => $this->old_instructor,
			'{new_instructor}'   => $this->new_instructor,
			'{studio_name}'      => $this->studio_name,
		];
	}
}
