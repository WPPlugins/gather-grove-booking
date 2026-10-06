<?php
/**
 * Sender for membership_grace_expired automations (pwyw spec §7a).
 *
 * Scheduled by GraceWindowListener AT grace_until. The access gates close
 * by themselves the moment grace_until passes (every PackageService gate
 * compares grace_until against UTC_TIMESTAMP()) — this sender is purely the honest
 * telling of it, to both sides, naming the way back in.
 *
 * Skipped at dispatch when the row is gone, no longer past_due (cured or
 * cancelled meanwhile), or grace_until was cleared/moved into the future
 * (a cure raced the queue, or a fresh dunning episode replaced this one).
 *
 * Copy discipline (spec §7a): a failed card is nearly always a BANK
 * problem, not a person problem — never a debt notice, always "the moment
 * it goes through, everything comes straight back".
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Automations\Senders;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Notifications\MailThrottle;
use GatherGrove\Booking\Services\DemoMode;
use GatherGrove\Booking\Services\NotificationInboxService;
use GatherGrove\Booking\Services\NotificationService;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\Logger;

final class MembershipGraceExpiredSender extends AutomationSender {

	protected string $recipient_email   = '';
	protected string $client_name       = '';
	protected string $member_name       = '';
	protected ?int   $user_id           = null;
	protected string $package_name      = '';
	protected string $studio_name       = '';
	protected int    $client_package_id = 0;
	protected string $grace_episode     = '';

	protected function load_context(): bool {
		global $wpdb;

		$client_package_id = (int) ( $this->row->related_id ?? 0 );
		if ( $client_package_id <= 0 ) {
			return false;
		}
		$this->client_package_id = $client_package_id;

		$cp = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, client_id, package_id, status, grace_until
				 FROM %i
				 WHERE id = %d",
				DbTables::client_packages(),
				$client_package_id
			)
		);

		if ( ! $cp ) {
			return false;
		}
		if ( 'past_due' !== ( $cp->status ?? '' ) ) {
			return false;
		}
		if ( empty( $cp->grace_until ) ) {
			return false;
		}
		try {
			$grace = DateTimeHelper::from_db( (string) $cp->grace_until );
			// Still in the future: this queue row belongs to an episode that
			// was superseded — the listener scheduled a fresh pair for the
			// new grace_until.
			if ( $grace->getTimestamp() > time() ) {
				return false;
			}
			$this->grace_episode = substr( (string) $cp->grace_until, 0, 10 );
		} catch ( \Throwable ) {
			return false;
		}

		$client = $this->resolve_billing_recipient( (int) $cp->client_id );
		if ( null === $client ) {
			return false;
		}

		$this->recipient_email = $client['email'];
		$this->client_name     = $client['name'];
		$this->member_name     = $client['member_name'];
		$this->user_id         = $client['user_id'];

		$package_post       = get_post( (int) $cp->package_id );
		$this->package_name = $package_post ? html_entity_decode( (string) $package_post->post_title, ENT_QUOTES, 'UTF-8' ) : '';
		$this->studio_name  = (string) SettingsManager::get( 'branding.studio_name', (string) get_bloginfo( 'name' ) );

		return true;
	}

	public function send(): bool {
		$ok = parent::send();
		try {
			$this->notify_both_sides();
		} catch ( \Throwable $e ) {
			Logger::error( 'MembershipGraceExpiredSender: both-sides extras failed', [ 'error' => $e->getMessage() ] );
		}
		return $ok;
	}

	public function get_recipient(): string {
		return $this->recipient_email;
	}

	protected function get_recipient_user_id(): ?int {
		return $this->user_id;
	}

	protected function get_related_id(): int {
		return $this->client_package_id;
	}

	protected function get_related_type(): string {
		return 'client_package';
	}

	protected function get_subject(): string {
		return $this->template_subject(
			'membership_grace_expired',
			/* translators: %s: membership package name */
			sprintf( __( 'Your %s booking access is paused', 'gather-grove-booking' ), $this->package_name ),
			$this->tokens()
		);
	}

	protected function get_content(): string {
		$tokens   = $this->tokens();
		$intro    = $this->template_intro( 'membership_grace_expired', $tokens );
		$fallback = sprintf(
			/* translators: 1: client name 2: package name */
			__( "Hi %1\$s, we couldn't collect your %2\$s payment, so your booking access is paused for now. The moment the payment goes through, everything comes straight back — no re-enrolling, nothing lost.", 'gather-grove-booking' ),
			$this->client_name,
			$this->package_name
		);

		$details = [
			[ 'label' => __( 'Membership', 'gather-grove-booking' ), 'value' => $this->package_name ],
			[ 'label' => __( 'The way back', 'gather-grove-booking' ), 'value' => __( 'Update your payment method — access restores automatically.', 'gather-grove-booking' ) ],
		];

		return $this->get_template( 'automation-generic.php', [
			'heading'    => $this->template_heading( 'membership_grace_expired', __( "Let's get you back in", 'gather-grove-booking' ), $tokens ),
			'intro'      => '' !== $intro ? $intro : $fallback,
			'details'    => $this->with_member_detail( $details, $this->member_name, $this->client_name ),
			'cta_label'  => $this->template_cta_label( 'membership_grace_expired', __( 'Update payment method', 'gather-grove-booking' ), $tokens ),
			'cta_url'    => $this->template_cta_url( 'membership_grace_expired', $this->account_url() ),
			'extra_info' => $this->template_extra_info( 'membership_grace_expired', '', $tokens ),
			'signoff'    => $this->template_signoff( 'membership_grace_expired', __( "If money is the tricky part, talk to us — there's always an arrangement to be made.", 'gather-grove-booking' ), $tokens ),
		] );
	}

	private function notify_both_sides(): void {
		$base  = 'dunning:cp_' . $this->client_package_id . ':expired:' . $this->grace_episode;
		$inbox = new NotificationInboxService();

		// The member's own In-account row is the seam's (inbox_copy(), rule
		// 188) — written with the email, and only when they keep it on.

		$staff_subject = __( 'Membership grace period expired — access paused', 'gather-grove-booking' );
		$staff_body    = sprintf(
			/* translators: 1: member name, 2: membership/package name */
			__( 'The grace period for %1$s (%2$s) has ended and their booking access is now paused. If their situation calls for it, an offline arrangement or a below-floor rate is the human path (spec §8).', 'gather-grove-booking' ),
			'' !== $this->member_name ? $this->member_name : ( '#' . $this->client_package_id ),
			$this->package_name
		);

		foreach ( NotificationService::resolve_staff_recipients() as $r ) {
			if ( DemoMode::should_block_gg_mail( [ 'to' => $r['email'], 'subject' => $staff_subject ] ) ) {
				continue;
			}
			MailThrottle::dispatch(
				[
					'to'      => $r['email'],
					'subject' => $staff_subject,
					'message' => nl2br( esc_html( $staff_body ) ),
					'headers' => [ 'Content-Type: text/html; charset=UTF-8' ],
				],
				[
					'notification_type' => 'membership_grace_expired_staff',
					'related_id'        => $this->client_package_id,
					'related_type'      => 'client_package',
				]
			);
		}

		$staff = get_users( [ 'capability__in' => [ 'gg_manage_bookings' ], 'fields' => [ 'ID' ] ] );
		foreach ( $staff as $u ) {
			$staff_id = (int) $u->ID;
			if ( $staff_id <= 0 || $staff_id === (int) $this->user_id ) {
				continue;
			}
			$inbox->add(
				$staff_id,
				'membership.grace_expired',
				sprintf(
					/* translators: %s: member name */
					__( 'Access paused: %s', 'gather-grove-booking' ),
					'' !== $this->member_name ? $this->member_name : ( '#' . $this->client_package_id )
				),
				[ 'body' => $this->package_name, 'dedupe_key' => $base . ':u' . $staff_id ]
			);
		}
	}

	protected function account_url(): string {
		$url = (string) SettingsManager::get( 'general.my_account_page_url', '' );
		return '' !== $url ? $url : home_url( '/' );
	}

	/**
	 * @return array<string, string>
	 */
	private function tokens(): array {
		return [
			'{client_name}'  => $this->client_name,
			'{member_name}'  => $this->member_name,
			'{package_name}' => $this->package_name,
			'{studio_name}'  => $this->studio_name,
		];
	}

	/**
	 * The member's In-account copy (rule 188) — the seam writes it with the
	 * email, deduped on the grace episode.
	 *
	 * @return array<string, string>
	 */
	protected function inbox_copy( string $subject, string $content ): ?array {
		return [
			'kind'       => 'membership.grace_expired',
			'title'      => __( 'Your booking access is paused — it comes straight back once the payment goes through', 'gather-grove-booking' ),
			'body'       => $this->package_name,
			'url'        => $this->account_url(),
			'dedupe_key' => 'dunning:cp_' . $this->client_package_id . ':expired:' . $this->grace_episode,
		];
	}
}
