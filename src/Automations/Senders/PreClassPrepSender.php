<?php
/**
 * Sender for pre_class_prep automations.
 *
 * Studios use this for "what to bring / where to park / what to expect"
 * messages tailored per class. Body is intentionally generic at the
 * type level — the real value comes from per-class overrides set on
 * the Class edit screen.
 *
 * Per-class eligible — ClassMetaBox can override on/off, delay, and
 * the body. AutomationConfig::resolve(...$class_id) handles the merge.
 *
 * Skipped at dispatch when:
 *   - the underlying booking has been cancelled
 *   - the session has been deleted, cancelled, or is no longer scheduled
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Automations\Senders;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Utilities\LocationAddress;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\LabelHelper;

final class PreClassPrepSender extends AutomationSender {

	private string $recipient_email = '';
	private string $client_name     = '';
	private ?int   $user_id         = null;
	private string $studio_name     = '';
	private string $class_name      = '';
	private string $session_when    = '';
	private string $location_name   = '';
	private string $location_address = '';
	private string $virtual_url     = '';
	private int    $class_id        = 0;
	private int    $booking_id      = 0;

	protected function load_context(): bool {
		global $wpdb;

		$booking_id = (int) ( $this->row->related_id ?? 0 );
		if ( $booking_id <= 0 ) {
			return false;
		}
		$this->booking_id = $booking_id;

		$booking = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT b.client_id, b.guest_name, b.guest_email, b.status,
				        s.id AS session_id, s.start_datetime, s.location_id, s.class_id, s.virtual_url,
				        s.status AS session_status
				 FROM %i b
				 LEFT JOIN %i s ON s.id = b.session_id
				 WHERE b.id = %d",
				DbTables::bookings(),
				DbTables::sessions(),
				$booking_id
			)
		);

		if ( ! $booking || 'confirmed' !== ( $booking->status ?? '' ) ) {
			return false;
		}
		// The session itself may have been cancelled (or completed) after this
		// row was queued — "see you soon" for a class that is not happening.
		if ( 'scheduled' !== ( $booking->session_status ?? '' ) ) {
			return false;
		}

		$this->class_id = (int) ( $booking->class_id ?? 0 );
		$this->label_class_id = $this->class_id;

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

		// Class + location.
		if ( $this->class_id > 0 ) {
			$class_post       = get_post( $this->class_id );
			$this->class_name = $class_post ? (string) $class_post->post_title : '';
		}
		$location_id = (int) ( $booking->location_id ?? 0 );
		if ( $location_id > 0 ) {
			$location_post          = get_post( $location_id );
			$this->location_name    = $location_post ? (string) $location_post->post_title : '';
			$this->location_address = LocationAddress::single_line( $location_id );
		}
		$this->virtual_url = (string) ( $booking->virtual_url ?? '' );

		// Format session date/time.
		try {
			$tz = DateTimeHelper::get_site_timezone();
			if ( $location_id > 0 ) {
				$loc_tz = (string) get_post_meta( $location_id, 'gg_location_timezone', true );
				if ( '' !== $loc_tz ) {
					$tz = $loc_tz;
				}
			}
			$dt = DateTimeHelper::to_local( DateTimeHelper::from_db( (string) $booking->start_datetime ), $tz );
			$this->session_when = DateTimeHelper::wp_format( $dt, (string) SettingsManager::get( 'general.date_format', 'F j, Y' )
				. ' · '
				. (string) SettingsManager::get( 'general.time_format', 'g:i a' ) );
		} catch ( \Throwable ) {
			$this->session_when = '';
		}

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
			'pre_class_prep',
			sprintf(
				/* translators: %s: class name */
				__( "Getting ready for %s", 'gather-grove-booking' ),
				$this->class_name
			),
			$this->tokens()
		);
	}

	protected function get_content(): string {
		$tokens = $this->tokens();

		// Per-class body override wins over the global template intro.
		$class_body = '';
		if ( $this->class_id > 0 ) {
			$meta = (string) get_post_meta( $this->class_id, 'gg_class_notif_pre_class_prep_body', true );
			if ( '' !== $meta ) {
				$class_body = $this->replace_tokens( $meta, $tokens );
			}
		}

		$intro    = '' !== $class_body ? $class_body : $this->template_intro( 'pre_class_prep', $tokens );
		$fallback = sprintf(
			/* translators: 1: client name 2: class name */
			__( "Hi %1\$s — looking forward to seeing you at %2\$s. Just a quick reminder of the details so you're all set.", 'gather-grove-booking' ),
			$this->client_name,
			$this->class_name
		);

		$details = [
			[ 'label' => LabelHelper::class_singular_for( $this->class_id ), 'value' => $this->class_name ],
			[ 'label' => __( 'When', 'gather-grove-booking' ),  'value' => $this->session_when ],
		];
		if ( '' !== $this->virtual_url ) {
			$details[] = [ 'label' => __( 'Format', 'gather-grove-booking' ), 'value' => __( 'Online', 'gather-grove-booking' ) ];
		} elseif ( '' !== $this->location_name ) {
			$details[] = [ 'label' => __( 'Where', 'gather-grove-booking' ), 'value' => trim( $this->location_name . ' · ' . $this->location_address, ' ·' ) ];
		}

		$default_cta_label = '' !== $this->virtual_url ? __( 'Join the {class_label_singular_lower}', 'gather-grove-booking' ) : '';

		return $this->get_template( 'automation-generic.php', [
			'heading'   => $this->template_heading( 'pre_class_prep', __( 'See you soon!', 'gather-grove-booking' ), $tokens ),
			'intro'     => '' !== $intro ? $intro : $fallback,
			'details'   => $details,
			'cta_label' => $this->template_cta_label( 'pre_class_prep', $default_cta_label, $tokens ),
			'cta_url'   => $this->template_cta_url( 'pre_class_prep', $this->virtual_url ),
			'extra_info' => $this->template_extra_info( 'pre_class_prep', '', $tokens ),
			'signoff'   => $this->template_signoff( 'pre_class_prep', '', $tokens ),
		] );
	}

	/**
	 * @return array<string, string>
	 */
	private function tokens(): array {
		return [
			'{client_name}'      => $this->client_name,
			'{class_name}'       => $this->class_name,
			'{session_when}'     => $this->session_when,
			'{location_name}'    => $this->location_name,
			'{location_address}' => $this->location_address,
			'{virtual_url}'      => $this->virtual_url,
			'{studio_name}'      => $this->studio_name,
		];
	}
}
