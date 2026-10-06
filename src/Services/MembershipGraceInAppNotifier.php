<?php
declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Utilities\CurrencyHelper;
use GatherGrove\Booking\Utilities\Logger;

/**
 * In-app dunning + rate-change notifications — the inbox twin of the
 * grace-window emails (pwyw spec §7a: "notifications all around", both
 * channels, both sides, so nothing depends on one channel surviving a
 * spam filter).
 *
 * Three of the five §7a events ride here (the event-driven ones):
 *   - payment failed / grace begins   (gather_grove_membership_payment_failed)
 *   - payment cured, access restored  (gather_grove_membership_payment_cured)
 *   - rate changed by the family      (gather_grove_membership_rate_change_scheduled)
 *
 * The two time-driven events — grace ending soon, grace expired — write
 * their inbox rows from their automation senders, which are the single
 * owner of those events.
 *
 * Mirrors MilestoneInAppNotifier: deliberately independent of
 * AutomationConfig (disabling an email must not silence the inbox), every
 * write deduped on a natural key, whole body try/caught so an inbox row
 * can never break a webhook.
 */
final class MembershipGraceInAppNotifier {

	public function register_hooks(): void {
		// Priority 20 — after NotificationService's email listeners at 10.
		add_action( 'gather_grove_membership_payment_failed', [ $this, 'on_payment_failed' ], 20, 2 );
		add_action( 'gather_grove_membership_payment_cured', [ $this, 'on_payment_cured' ], 20, 2 );
		add_action( 'gather_grove_membership_rate_change_scheduled', [ $this, 'on_rate_changed' ], 20, 3 );
	}

	public function on_payment_failed( int $client_package_id, int $user_id ): void {
		try {
			$cp = $this->cp_row( $client_package_id );
			if ( null === $cp ) {
				return;
			}

			$grace_human = $this->local_date( (string) ( $cp->grace_until ?? '' ) );
			$episode     = '' !== (string) ( $cp->grace_until ?? '' )
				? substr( (string) $cp->grace_until, 0, 10 )
				: gmdate( 'Y-m-d' );
			$inbox = new NotificationInboxService();

			if ( $user_id > 0 && ClientChannels::allows_category( (int) $cp->client_id, 'memberships', ClientChannels::INBOX ) ) {
				$title = '' !== $grace_human
					? sprintf(
						/* translators: %s: date the grace window ends */
						__( 'A membership payment didn’t go through — your access continues until %s', 'gather-grove-booking' ),
						$grace_human
					)
					: __( 'A membership payment didn’t go through', 'gather-grove-booking' );
				$inbox->add( $user_id, 'membership.payment_failed', $title, [
					'body'       => (string) $cp->package_name,
					'dedupe_key' => 'dunning:cp_' . $client_package_id . ':failed:' . $episode,
				] );
			}

			$this->notify_staff(
				'membership.payment_failed',
				sprintf(
					/* translators: 1: member name, 2: membership/package name */
					__( 'Payment failed: %1$s (%2$s)', 'gather-grove-booking' ),
					$this->member_label( $cp ),
					(string) $cp->package_name
				),
				'' !== $grace_human
					? sprintf(
						/* translators: %s: date the grace window ends */
						__( 'Access continues until %s under the grace period.', 'gather-grove-booking' ),
						$grace_human
					)
					: __( 'Access is paused until the payment is cured.', 'gather-grove-booking' ),
				'dunning:cp_' . $client_package_id . ':failed:' . $episode,
				$user_id
			);
		} catch ( \Throwable $e ) {
			Logger::error( 'MembershipGraceInAppNotifier failed (payment_failed)', [ 'error' => $e->getMessage() ] );
		}
	}

	public function on_payment_cured( int $client_package_id, int $user_id ): void {
		try {
			$cp = $this->cp_row( $client_package_id );
			if ( null === $cp ) {
				return;
			}

			$day   = gmdate( 'Y-m-d' );
			$inbox = new NotificationInboxService();

			if ( $user_id > 0 && ClientChannels::allows_category( (int) $cp->client_id, 'memberships', ClientChannels::INBOX ) ) {
				$inbox->add(
					$user_id,
					'membership.payment_cured',
					__( 'All sorted — your membership payment went through', 'gather-grove-booking' ),
					[
						'body'       => (string) $cp->package_name,
						'dedupe_key' => 'dunning:cp_' . $client_package_id . ':cured:' . $day,
					]
				);
			}

			$this->notify_staff(
				'membership.payment_cured',
				sprintf(
					/* translators: 1: member name, 2: membership/package name */
					__( 'Payment cured: %1$s (%2$s)', 'gather-grove-booking' ),
					$this->member_label( $cp ),
					(string) $cp->package_name
				),
				__( 'Access is fully restored; no follow-up needed.', 'gather-grove-booking' ),
				'dunning:cp_' . $client_package_id . ':cured:' . $day,
				$user_id
			);
		} catch ( \Throwable $e ) {
			Logger::error( 'MembershipGraceInAppNotifier failed (payment_cured)', [ 'error' => $e->getMessage() ] );
		}
	}

	public function on_rate_changed( int $client_package_id, float $new_amount, string $effective ): void {
		try {
			$cp = $this->cp_row( $client_package_id );
			if ( null === $cp ) {
				return;
			}

			$amount_human = CurrencyHelper::format(
				$new_amount,
				(string) SettingsManager::get( 'general.currency', 'USD' )
			);
			$effective_human = $this->local_date( $effective );
			$key             = 'rate:cp_' . $client_package_id . ':' . number_format( $new_amount, 2, '.', '' )
				. ':' . ( '' !== $effective ? substr( $effective, 0, 10 ) : gmdate( 'Y-m-d' ) );

			$user_id = ActivityEmitter::resolve_user_id_from_client_id( (int) $cp->client_id );
			$inbox   = new NotificationInboxService();

			if ( $user_id > 0 && ClientChannels::allows_category( (int) $cp->client_id, 'memberships', ClientChannels::INBOX ) ) {
				$inbox->add(
					$user_id,
					'membership.rate_changed',
					'' !== $effective_human
						? sprintf(
							/* translators: 1: formatted new rate, 2: date the change takes effect */
							__( 'Your rate change is saved — %1$s from %2$s', 'gather-grove-booking' ),
							$amount_human,
							$effective_human
						)
						: sprintf(
							/* translators: %s: formatted new rate */
							__( 'Your rate change is saved — %s from your next renewal', 'gather-grove-booking' ),
							$amount_human
						),
					[
						'body'       => (string) $cp->package_name,
						'dedupe_key' => $key,
					]
				);
			}

			$this->notify_staff(
				'membership.rate_changed',
				sprintf(
					/* translators: 1: member name, 2: formatted new rate */
					__( '%1$s changed their rate to %2$s', 'gather-grove-booking' ),
					$this->member_label( $cp ),
					$amount_human
				),
				(string) $cp->package_name,
				$key,
				$user_id
			);
		} catch ( \Throwable $e ) {
			Logger::error( 'MembershipGraceInAppNotifier failed (rate_changed)', [ 'error' => $e->getMessage() ] );
		}
	}

	/**
	 * One inbox row per staff user — every holder of gg_manage_bookings,
	 * skipping the member themselves when they happen to be staff.
	 */
	private function notify_staff( string $kind, string $title, string $body, string $dedupe_base, int $member_user_id ): void {
		$staff = get_users( [
			'capability__in' => [ 'gg_manage_bookings' ],
			'fields'         => [ 'ID' ],
		] );

		$inbox = new NotificationInboxService();
		foreach ( $staff as $u ) {
			$staff_id = (int) $u->ID;
			if ( $staff_id <= 0 || $staff_id === $member_user_id ) {
				continue;
			}
			$inbox->add( $staff_id, $kind, $title, [
				'body'       => $body,
				'dedupe_key' => $dedupe_base . ':u' . $staff_id,
			] );
		}
	}

	private function cp_row( int $client_package_id ): ?object {
		global $wpdb;

		if ( $client_package_id <= 0 ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names via DbTables.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT cp.id, cp.client_id, cp.package_id, cp.grace_until,
				        p.post_title AS package_name, c.name AS member_name
				 FROM %i cp
				 INNER JOIN ' . $wpdb->posts . ' p ON p.ID = cp.package_id
				 LEFT JOIN %i c ON c.id = cp.client_id
				 WHERE cp.id = %d',
				DbTables::client_packages(),
				DbTables::clients(),
				$client_package_id
			)
		);

		return $row ?: null;
	}

	private function member_label( object $cp ): string {
		$name = trim( (string) ( $cp->member_name ?? '' ) );
		return '' !== $name ? $name : ( 'Client #' . (int) $cp->client_id );
	}

	/**
	 * UTC DB datetime → local date string, '' when blank or unparseable.
	 */
	private function local_date( string $utc ): string {
		if ( '' === trim( $utc ) ) {
			return '';
		}
		try {
			$dt = \GatherGrove\Booking\Utilities\DateTimeHelper::from_db( $utc );
			return \GatherGrove\Booking\Utilities\DateTimeHelper::to_local( $dt, \GatherGrove\Booking\Utilities\DateTimeHelper::get_site_timezone() )
				->format( (string) SettingsManager::get( 'general.date_format', 'F j, Y' ) );
		} catch ( \Throwable ) {
			return '';
		}
	}
}
