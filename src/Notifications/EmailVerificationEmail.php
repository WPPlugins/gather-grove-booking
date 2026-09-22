<?php
/**
 * Sends a "Verify your email" message to a newly created guest account.
 *
 * Dispatched by NotificationService::send_verification_email() when the
 * `general.email_verification_enabled` setting is on AND a NEW account is
 * being created via the booking / package-purchase flow (rule 77 territory).
 * The CTA URL embeds the client_id + a signed token; clicking it lands the
 * user on AuthController::verify_email() which validates the token and
 * flips email_verified=1 on the gg_clients row.
 *
 * No silent skip on missing data — the constructor loads from gg_clients
 * and if the row is missing the send is logged + aborted by the base class
 * invalid-recipient guard.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Services\ClientService;
use GatherGrove\Booking\Utilities\Logger;

final class EmailVerificationEmail extends EmailNotification {

	private string $recipient_email     = '';
	private ?int   $recipient_user_id_v = null;
	private string $client_name         = '';
	private string $verify_url          = '';

	public function __construct( private readonly int $client_id ) {
		$this->load();
	}

	public function get_recipient(): string {
		return $this->recipient_email;
	}

	protected function get_subject(): string {
		$stored = (string) SettingsManager::get( 'email.templates.email_verification.subject', '' );
		$studio = (string) SettingsManager::get( 'branding.studio_name', get_bloginfo( 'name' ) );

		if ( '' !== $stored ) {
			return $this->replace_placeholders( $stored, $studio );
		}

		return sprintf(
			/* translators: %s: studio name */
			__( 'Confirm your email — %s', 'gather-grove-booking' ),
			$studio
		);
	}

	protected function get_content(): string {
		$studio_name = (string) SettingsManager::get( 'branding.studio_name', get_bloginfo( 'name' ) );

		$stored_body = (string) SettingsManager::get( 'email.templates.email_verification.body', '' );
		$intro       = '' !== $stored_body ? $this->replace_placeholders( $stored_body, $studio_name ) : '';

		$tokens = array_merge(
			[
				'{client_name}' => $this->client_name,
				'{studio_name}' => $studio_name,
				'{verify_url}'  => $this->verify_url,
			],
			$this->label_tokens()
		);

		return $this->get_template(
			'email-verification.php',
			[
				'client_name'  => $this->client_name,
				'studio_name'  => $studio_name,
				'verify_url'   => $this->verify_url,
				'intro'        => $intro,
				'heading'      => $this->template_heading_for(
					'email_verification',
					__( 'One quick step', 'gather-grove-booking' ),
					$tokens
				),
				'extra_info'   => $this->template_extra_info_for( 'email_verification', '', $tokens ),
				'cta_label'    => $this->template_cta_label_for( 'email_verification', __( 'Verify Email', 'gather-grove-booking' ), $tokens ),
				'cta_url'      => $this->template_cta_url_for( 'email_verification', $this->verify_url ),
				'signoff'      => $this->template_signoff_for( 'email_verification', '', $tokens ),
			]
		);
	}

	/**
	 * Account-context footer line — this email confirms ownership of the
	 * recipient's email address, not a class booking, so it overrides the base
	 * booking-context fallback.
	 */
	protected function footer_line( string $studio_name ): string {
		return sprintf(
			/* translators: %s: studio name */
			__( 'You are receiving this email to confirm your email address for your account at %s.', 'gather-grove-booking' ),
			$studio_name
		);
	}

	protected function get_notification_type(): string {
		return 'email_verification';
	}

	protected function get_related_id(): int {
		return $this->client_id;
	}

	protected function get_related_type(): string {
		return 'client';
	}

	protected function get_recipient_user_id(): ?int {
		return $this->recipient_user_id_v;
	}

	private function replace_placeholders( string $text, string $studio_name ): string {
		return str_replace(
			[ '{client_name}', '{studio_name}', '{verify_url}' ],
			[ $this->client_name, $studio_name, $this->verify_url ],
			$text
		);
	}

	private function load(): void {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT id, user_id, email, name, created_at FROM %i WHERE id = %d LIMIT 1",
			DbTables::clients(),
			$this->client_id
		) );

		if ( ! $row ) {
			Logger::error( 'EmailVerificationEmail: client not found', [ 'client_id' => $this->client_id ] );
			return;
		}

		$this->recipient_email     = (string) $row->email;
		$this->client_name         = (string) ( $row->name ?: $row->email );
		$this->recipient_user_id_v = null !== $row->user_id ? (int) $row->user_id : null;

		$token = ClientService::generate_verification_token( $this->client_id );
		if ( '' === $token ) {
			Logger::error( 'EmailVerificationEmail: token generation returned empty', [ 'client_id' => $this->client_id ] );
			return;
		}

		$this->verify_url = add_query_arg(
			[
				'id'    => $this->client_id,
				'token' => $token,
			],
			rest_url( 'gather-grove/booking/v1/verify-email' )
		);
	}
}
