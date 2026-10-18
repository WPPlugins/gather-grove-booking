<?php
/**
 * Sender for substitute_assigned_client automations.
 *
 * One row per confirmed booking on the affected session, scheduled
 * immediately when an admin assigns a substitute instructor (rule 51).
 * Payload carries sub_instructor_id and original_instructor_id so the
 * email can render "X is covering for Y" without re-querying the
 * substitute state at dispatch time (which may have changed again).
 *
 * Skipped at dispatch when:
 *   - the booking has been cancelled
 *   - the session has been cancelled (or is otherwise no longer scheduled)
 *   - the substitute has been cleared in the meantime AND the session
 *     is back to its original instructor (the original-state restore
 *     fires its own gather_grove_substitute_cleared event — no need
 *     to send a stale "covering" email)
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Automations\Senders;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\LabelHelper;

final class SubstituteAssignedClientSender extends AutomationSender {

	private string $recipient_email          = '';
	private string $client_name              = '';
	private ?int   $user_id                  = null;
	private string $studio_name              = '';
	private string $class_name               = '';
	private string $session_when             = '';
	private string $sub_instructor_name      = '';
	private string $original_instructor_name = '';
	private int    $booking_id               = 0;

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
				        s.id AS session_id, s.start_datetime, s.location_id, s.class_id,
				        s.is_substitute, s.sub_instructor_id, s.status AS session_status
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
		// A cancelled session has no instructor to cover it.
		if ( 'scheduled' !== ( $booking->session_status ?? '' ) ) {
			return false;
		}

		// If the substitute has been cleared between schedule and dispatch,
		// suppress — a separate cleared-event flow can handle that case.
		$payload_sub_id = (int) ( $this->payload['sub_instructor_id'] ?? 0 );
		if (
			$payload_sub_id > 0
			&& (int) ( $booking->is_substitute ?? 0 ) !== 1
			&& (int) ( $booking->sub_instructor_id ?? 0 ) !== $payload_sub_id
		) {
			return false;
		}

		// Recipient.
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

		// Class name.
		if ( ! empty( $booking->class_id ) ) {
			$class_post       = get_post( (int) $booking->class_id );
			$this->class_name = $class_post ? (string) $class_post->post_title : '';
			$this->label_class_id = (int) $booking->class_id;
		}

		// Session date/time in location TZ.
		$location_tz = '';
		if ( ! empty( $booking->location_id ) ) {
			$location_tz = (string) get_post_meta( (int) $booking->location_id, 'gg_location_timezone', true );
		}
		if ( '' === $location_tz ) {
			$location_tz = DateTimeHelper::get_site_timezone();
		}

		try {
			$dt = DateTimeHelper::to_local(
				DateTimeHelper::from_db( (string) $booking->start_datetime ),
				$location_tz
			);
			$this->session_when = DateTimeHelper::wp_format( $dt, (string) SettingsManager::get( 'general.date_format', 'F j, Y' )
				. ' · '
				. (string) SettingsManager::get( 'general.time_format', 'g:i a' ) );
		} catch ( \Throwable ) {
			$this->session_when = '';
		}

		// Instructor names from the payload (frozen at schedule time).
		$sub_id      = (int) ( $this->payload['sub_instructor_id']      ?? 0 );
		$original_id = (int) ( $this->payload['original_instructor_id'] ?? 0 );

		$this->sub_instructor_name      = $this->lookup_instructor_title( $sub_id );
		$this->original_instructor_name = $this->lookup_instructor_title( $original_id );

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
			'substitute_assigned_client',
			sprintf(
				/* translators: 1: substitute name 2: class name */
				__( 'Heads-up: %1$s is covering your %2$s {class_label_singular_lower}', 'gather-grove-booking' ),
				$this->sub_instructor_name,
				$this->class_name
			),
			$this->tokens()
		);
	}

	protected function get_content(): string {
		$tokens   = $this->tokens();
		$intro    = $this->template_intro( 'substitute_assigned_client', $tokens );
		$fallback = sprintf(
			/* translators: 1: client name 2: substitute name 3: original instructor 4: class name */
			__( 'Hi %1$s — quick heads-up: %2$s will be covering for %3$s in your upcoming %4$s {class_label_singular_lower}.', 'gather-grove-booking' ),
			$this->client_name,
			$this->sub_instructor_name,
			$this->original_instructor_name,
			$this->class_name
		);

		$details = [
			[ 'label' => LabelHelper::class_singular_for( $this->label_class_id ), 'value' => $this->class_name ],
			[ 'label' => __( 'When', 'gather-grove-booking' ),        'value' => $this->session_when ],
			[ 'label' => LabelHelper::instructor_singular(),                     'value' => $this->sub_instructor_name ],
			[ 'label' => __( 'Originally', 'gather-grove-booking' ),  'value' => $this->original_instructor_name ],
		];

		return $this->get_template( 'automation-generic.php', [
			'heading'   => $this->template_heading( 'substitute_assigned_client', __( 'A change behind the scenes', 'gather-grove-booking' ), $tokens ),
			'intro'     => '' !== $intro ? $intro : $this->replace_tokens( $fallback, $tokens ),
			'details'   => $details,
			'cta_label' => $this->template_cta_label( 'substitute_assigned_client', '', $tokens ),
			'cta_url'   => $this->template_cta_url( 'substitute_assigned_client', '' ),
			'extra_info' => $this->template_extra_info( 'substitute_assigned_client', '', $tokens ),
			'signoff'   => $this->template_signoff( 'substitute_assigned_client', __( 'Your spot is still saved. See you in class.', 'gather-grove-booking' ), $tokens ),
		] );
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
			'{client_name}'              => $this->client_name,
			'{class_name}'               => $this->class_name,
			'{session_when}'             => $this->session_when,
			'{instructor_name}'          => $this->sub_instructor_name,
			'{original_instructor_name}' => $this->original_instructor_name,
			'{studio_name}'              => $this->studio_name,
		];
	}
}
