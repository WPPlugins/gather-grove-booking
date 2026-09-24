<?php
/**
 * Sender for membership_rate_check_in automations (pwyw spec §6).
 *
 * Scheduled by the daily sweep every gg_package_pwyw_review_months
 * (default 3) from each membership's OWN activation date — families join
 * whenever, so the cadence is theirs, not a term calendar's. This is the
 * one email that INVITES a rate change; the renewal reminder stays purely
 * informational and the two are deliberately separate.
 *
 * Skipped at dispatch when the membership is gone, not active (dunning has
 * its own §7a voice), cancelled, or the package has since turned off the
 * sliding scale / set review_months to 0 — a stale queue row must respect
 * the studio's current answer, not the one from scheduling time.
 *
 * Doing nothing renews at the current rate. Silence must always mean
 * continuity (spec §6) — nothing here ever threatens the membership.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Automations\Senders;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Services\SlidingScale;
use GatherGrove\Booking\Utilities\CurrencyHelper;

final class MembershipRateCheckInSender extends AutomationSender {

	protected string $recipient_email   = '';
	protected string $client_name       = '';
	protected ?int   $user_id           = null;
	protected string $package_name      = '';
	protected string $current_rate     = '';
	protected string $band              = '';
	protected string $note              = '';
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
				"SELECT id, client_id, package_id, status, cancelled_at, purchase_price, currency
				 FROM %i
				 WHERE id = %d",
				DbTables::client_packages(),
				$client_package_id
			)
		);

		if ( ! $cp ) {
			return false;
		}
		if ( 'active' !== ( $cp->status ?? '' ) ) {
			return false;
		}
		if ( ! empty( $cp->cancelled_at ) ) {
			return false;
		}

		$package_id = (int) $cp->package_id;
		if ( ! SlidingScale::is_enabled( $package_id ) ) {
			return false;
		}
		if ( 0 === SlidingScale::config( $package_id )['review_months'] ) {
			return false;
		}

		$client = $this->resolve_client( (int) $cp->client_id );
		if ( null === $client ) {
			return false;
		}

		$this->recipient_email = $client['email'];
		$this->client_name     = $client['name'];
		$this->user_id         = $client['user_id'];

		$package_post       = get_post( $package_id );
		$this->package_name = $package_post ? html_entity_decode( (string) $package_post->post_title, ENT_QUOTES, 'UTF-8' ) : '';

		$currency           = '' !== (string) ( $cp->currency ?? '' )
			? (string) $cp->currency
			: (string) SettingsManager::get( 'general.currency', 'USD' );
		$this->current_rate = CurrencyHelper::format( (float) $cp->purchase_price, $currency );
		$this->band         = SlidingScale::band_label( $package_id );
		$this->note         = SlidingScale::note( $package_id );
		$this->studio_name  = (string) SettingsManager::get( 'branding.studio_name', (string) get_bloginfo( 'name' ) );

		return true;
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
			'membership_rate_check_in',
			/* translators: %s: membership package name */
			sprintf( __( 'A gentle check-in about your %s rate', 'gather-grove-booking' ), $this->package_name ),
			$this->tokens()
		);
	}

	protected function get_content(): string {
		$tokens   = $this->tokens();
		$intro    = $this->template_intro( 'membership_rate_check_in', $tokens );
		$fallback = sprintf(
			/* translators: 1: client name 2: package name 3: formatted current rate 4: formatted band */
			__( 'Hi %1$s, every few months we check in about your %2$s rate — currently %3$s, within a range of %4$s. If your situation has shifted either way, you can change it yourself any time. If it still fits, do nothing: your rate simply continues.', 'gather-grove-booking' ),
			$this->client_name,
			$this->package_name,
			$this->current_rate,
			$this->band
		);

		$details = [
			[ 'label' => __( 'Your current rate', 'gather-grove-booking' ), 'value' => $this->current_rate ],
			[ 'label' => __( 'The range', 'gather-grove-booking' ),        'value' => $this->band ],
		];

		// The studio's own explanation of what the ends of the range mean
		// (spec §7) — rendered in the check-in per the spec's three surfaces.
		$extra_default = $this->note;

		return $this->get_template( 'automation-generic.php', [
			'heading'    => $this->template_heading( 'membership_rate_check_in', __( 'How does your rate feel these days?', 'gather-grove-booking' ), $tokens ),
			'intro'      => '' !== $intro ? $intro : $fallback,
			'details'    => $details,
			'cta_label'  => $this->template_cta_label( 'membership_rate_check_in', __( 'Review your rate', 'gather-grove-booking' ), $tokens ),
			'cta_url'    => $this->template_cta_url( 'membership_rate_check_in', $this->account_url() ),
			'extra_info' => $this->template_extra_info( 'membership_rate_check_in', $extra_default, $tokens ),
			'signoff'    => $this->template_signoff( 'membership_rate_check_in', __( "We'll never ask you to explain your number.", 'gather-grove-booking' ), $tokens ),
		] );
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
			'{package_name}' => $this->package_name,
			'{current_rate}' => $this->current_rate,
			'{band}'         => $this->band,
			'{note}'         => $this->note,
			'{studio_name}'  => $this->studio_name,
		];
	}
}
