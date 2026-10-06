<?php
/**
 * Sender for membership_grace_ending automations (pwyw spec §7a).
 *
 * Scheduled by GraceWindowListener when a failed renewal opens a grace
 * window, timed a few days (AutomationConfig delay, default 3) before
 * grace_until. Skipped at dispatch when the membership row is gone, no
 * longer past_due (cured, cancelled), or its grace window moved/cleared —
 * so a stale queue row can never nag a family whose problem is solved.
 *
 * Owns the WHOLE "grace ending soon" event: the family email (this class's
 * normal send), plus the staff copy and both sides' inbox rows (spec §7a:
 * both channels, both sides). The extras are best-effort — a failed inbox
 * write must never fail the family email.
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

final class MembershipGraceEndingSender extends AutomationSender {

	protected string $recipient_email   = '';
	protected string $client_name       = '';
	protected string $member_name       = '';
	protected ?int   $user_id           = null;
	protected string $package_name      = '';
	protected string $grace_date_human  = '';
	protected string $studio_name       = '';
	protected int    $client_package_id = 0;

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
		// Cured, cancelled, or otherwise out of dunning — nothing to warn about.
		if ( 'past_due' !== ( $cp->status ?? '' ) ) {
			return false;
		}
		if ( empty( $cp->grace_until ) ) {
			return false;
		}
		// Grace already over — the expiry automation owns that moment.
		try {
			$grace = DateTimeHelper::from_db( (string) $cp->grace_until );
			if ( $grace->getTimestamp() <= time() ) {
				return false;
			}
			$this->grace_date_human = DateTimeHelper::to_local( $grace, DateTimeHelper::get_site_timezone() )
				->format( (string) SettingsManager::get( 'general.date_format', 'F j, Y' ) );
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
			Logger::error( 'MembershipGraceEndingSender: both-sides extras failed', [ 'error' => $e->getMessage() ] );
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
			'membership_grace_ending',
			/* translators: %s: membership package name */
			sprintf( __( 'A quick heads-up about your %s payment', 'gather-grove-booking' ), $this->package_name ),
			$this->tokens()
		);
	}

	protected function get_content(): string {
		$tokens   = $this->tokens();
		$intro    = $this->template_intro( 'membership_grace_ending', $tokens );
		$fallback = sprintf(
			/* translators: 1: client name 2: package name 3: date the grace window ends */
			__( "Hi %1\$s, your %2\$s payment still hasn't gone through — almost always a bank-side thing. Your booking access continues until %3\$s; updating your card before then keeps everything seamless.", 'gather-grove-booking' ),
			$this->client_name,
			$this->package_name,
			$this->grace_date_human
		);

		$details = [
			[ 'label' => __( 'Membership', 'gather-grove-booking' ),        'value' => $this->package_name ],
			[ 'label' => __( 'Access continues until', 'gather-grove-booking' ), 'value' => $this->grace_date_human ],
		];

		return $this->get_template( 'automation-generic.php', [
			'heading'    => $this->template_heading( 'membership_grace_ending', __( 'Still time to sort this out', 'gather-grove-booking' ), $tokens ),
			'intro'      => '' !== $intro ? $intro : $fallback,
			'details'    => $this->with_member_detail( $details, $this->member_name, $this->client_name ),
			'cta_label'  => $this->template_cta_label( 'membership_grace_ending', __( 'Update payment method', 'gather-grove-booking' ), $tokens ),
			'cta_url'    => $this->template_cta_url( 'membership_grace_ending', $this->account_url() ),
			'extra_info' => $this->template_extra_info( 'membership_grace_ending', '', $tokens ),
			'signoff'    => $this->template_signoff( 'membership_grace_ending', __( "If anything's tricky right now, just reach out — we'll sort something out together.", 'gather-grove-booking' ), $tokens ),
		] );
	}

	/**
	 * Staff email + both sides' inbox rows. Deduped on the grace episode so
	 * a re-dispatched queue row can never double-notify.
	 */
	private function notify_both_sides(): void {
		$episode = gmdate( 'Y-m-d' );
		if ( ! empty( $this->row->scheduled_for ) ) {
			$episode = substr( (string) $this->row->scheduled_for, 0, 10 );
		}
		$base  = 'dunning:cp_' . $this->client_package_id . ':ending:' . $episode;
		$inbox = new NotificationInboxService();

		// The member's own In-account row is the seam's (inbox_copy(), rule
		// 188) — written with the email, and only when they keep it on.

		$staff_subject = __( 'Membership grace period ending soon', 'gather-grove-booking' );
		$staff_body    = sprintf(
			/* translators: 1: member name, 2: membership/package name, 3: date the grace window ends */
			__( '%1$s (%2$s) is still in dunning; their grace period ends %3$s. A friendly nudge from a human may land better than another email.', 'gather-grove-booking' ),
			'' !== $this->member_name ? $this->member_name : ( '#' . $this->client_package_id ),
			$this->package_name,
			$this->grace_date_human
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
					'notification_type' => 'membership_grace_ending_staff',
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
				'membership.grace_ending',
				sprintf(
					/* translators: 1: member name, 2: date the grace window ends */
					__( 'Grace ending %2$s: %1$s', 'gather-grove-booking' ),
					'' !== $this->member_name ? $this->member_name : ( '#' . $this->client_package_id ),
					$this->grace_date_human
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
			'{grace_date}'   => $this->grace_date_human,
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
			'kind'       => 'membership.grace_ending',
			'title'      => sprintf(
				/* translators: %s: date the grace window ends */
				__( 'Reminder: your booking access continues until %s — updating your card keeps it seamless', 'gather-grove-booking' ),
				$this->grace_date_human
			),
			'body'       => $this->package_name,
			'url'        => $this->account_url(),
			'dedupe_key' => 'dunning:cp_' . $this->client_package_id . ':ending:' . $this->grace_episode(),
		];
	}

	private function grace_episode(): string {
		return ! empty( $this->row->scheduled_for ) ? substr( (string) $this->row->scheduled_for, 0, 10 ) : gmdate( 'Y-m-d' );
	}
}
