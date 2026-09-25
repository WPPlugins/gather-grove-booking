<?php
/**
 * Waiver reminder — "we still need your signature".
 *
 * Sent two ways:
 *
 *  - by hand, from the Waivers compliance screen, per client, after a human
 *    has reviewed exactly who will receive it and confirmed; and
 *  - since 1.188.0, by the daily {@see \GatherGrove\Booking\Cron\WaiverReminderJob}
 *    sweep — but ONLY for people with a confirmed booking in the next few
 *    days who got in without a valid signature (a staff booking, walk-in,
 *    gifted seat, guest under the "ask when they arrive" policy, or a waiver
 *    revised / expired since they booked). Capped at two per waiver version,
 *    three days apart, and switchable off under Settings → General → Waivers.
 *
 * The original objection to automation still shapes it: a studio revising a
 * waiver twice in a week must not mail its whole roster twice. The sweep only
 * ever reaches people who are about to walk in owing one, and the per-version
 * cap lives in the gg_waiver_reminders ledger rather than in hope.
 *
 * Operational, not marketing — it is a condition of attending, so it does not
 * consult `marketing_opt_in` (rule 99's operational class). It is still sent
 * one-per-client through the normal `EmailNotification::send()` pipeline, so
 * throttling, logging and the studio's template overrides all apply.
 *
 * @package GatherGrove\Booking\Notifications
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\REST\Controllers\ClientWaiverController;
use GatherGrove\Booking\Services\WaiverComplianceService;
use GatherGrove\Booking\Utilities\Logger;

final class WaiverReminderEmail extends EmailNotification {

	private string $recipient_email = '';
	private string $client_name     = '';
	private int    $user_id         = 0;
	private string $sign_url        = '';
	private bool   $is_revision     = false;

	/** @var string[] */
	private array $waiver_titles = [];

	/** @var int[] */
	private array $waiver_ids = [];

	public function __construct( private readonly int $client_id ) {
		$this->load();
	}

	public function get_recipient(): string {
		return $this->recipient_email;
	}

	/**
	 * The waivers this email asks for — what the reminder ledger records.
	 *
	 * @return int[]
	 */
	public function get_waiver_ids(): array {
		return $this->waiver_ids;
	}

	/**
	 * True when there is actually something to send — an address to send to
	 * AND an outstanding waiver. The caller checks this before sending so a
	 * client with no email on file is reported as unreachable rather than
	 * counted as a silent failure.
	 */
	public function is_sendable(): bool {
		return '' !== $this->recipient_email && ! empty( $this->waiver_ids );
	}

	protected function get_subject(): string {
		$studio_name = (string) SettingsManager::get( 'branding.studio_name', get_bloginfo( 'name' ) );

		return $this->is_revision
			? sprintf(
				/* translators: %s: studio name */
				__( 'Please re-sign your waiver for %s', 'gather-grove-booking' ),
				$studio_name
			)
			: sprintf(
				/* translators: %s: studio name */
				__( 'We still need your signed waiver for %s', 'gather-grove-booking' ),
				$studio_name
			);
	}

	protected function get_content(): string {
		$studio_name = (string) SettingsManager::get( 'branding.studio_name', get_bloginfo( 'name' ) );

		$tokens = [
			'{client_name}' => $this->client_name,
			'{studio_name}' => $studio_name,
		];

		return $this->get_template(
			'waiver-reminder.php',
			[
				'client_name'   => $this->client_name,
				'waiver_titles' => $this->waiver_titles,
				'sign_url'      => $this->sign_url,
				'is_revision'   => $this->is_revision,
				'studio_name'   => $studio_name,
				'heading'       => $this->template_heading_for( 'waiver_reminder', __( 'A quick signature, please', 'gather-grove-booking' ), $tokens ),
				'signoff'       => $this->template_signoff_for( 'waiver_reminder', '', $tokens ),
			]
		);
	}

	protected function get_notification_type(): string {
		return 'waiver_reminder';
	}

	protected function get_related_id(): int {
		return $this->client_id;
	}

	protected function get_related_type(): string {
		return 'client';
	}

	protected function get_recipient_user_id(): ?int {
		return $this->user_id > 0 ? $this->user_id : null;
	}

	private function load(): void {
		global $wpdb;

		$client = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT c.id, c.name, c.user_id, COALESCE( NULLIF( c.email, '' ), u.user_email, '' ) AS email
				 FROM %i c
				 LEFT JOIN {$wpdb->users} u ON u.ID = c.user_id
				 WHERE c.id = %d",
				DbTables::clients(),
				$this->client_id
			)
		);

		if ( null === $client ) {
			Logger::error( 'WaiverReminderEmail: client not found.', [ 'client_id' => $this->client_id ] );
			return;
		}

		$this->client_name     = (string) ( $client->name ?? '' );
		$this->recipient_email = (string) ( $client->email ?? '' );
		$this->user_id         = (int) ( $client->user_id ?? 0 );

		$this->waiver_ids = WaiverComplianceService::waivers_owed_by( $this->client_id );
		if ( empty( $this->waiver_ids ) ) {
			return;
		}

		foreach ( $this->waiver_ids as $waiver_id ) {
			$title = get_the_title( (int) $waiver_id );
			if ( '' !== $title ) {
				$this->waiver_titles[] = $title;
			}
		}

		// "Please re-sign" vs "we never got one" — a person who signed two
		// years ago and is being asked again because the document changed
		// deserves to be told that, not accused of never signing.
		$this->is_revision = $this->has_prior_signature();

		$this->sign_url = ClientWaiverController::signing_url( $this->client_id );
	}

	/**
	 * True when the client has ever signed any of the outstanding waivers
	 * before — i.e. this is a re-sign, not a first ask.
	 */
	private function has_prior_signature(): bool {
		global $wpdb;

		if ( empty( $this->waiver_ids ) ) {
			return false;
		}

		$sig_t = DbTables::waiver_signatures();

		$found = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE client_id = %d AND FIND_IN_SET( waiver_id, %s ) LIMIT 1',
				$sig_t,
				$this->client_id,
				implode( ',', array_map( 'intval', $this->waiver_ids ) )
			)
		);

		return null !== $found;
	}
}
