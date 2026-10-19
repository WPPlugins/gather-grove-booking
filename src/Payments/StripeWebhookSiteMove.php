<?php
/**
 * When the site moves to a new address, point Stripe's webhook at it
 * (site identity spec §4, D4 / audit URL-4, 1.255.0).
 *
 * WHY: Stripe sends payment news (paid, failed, refunded, disputed,
 * membership renewed) to one fixed address, and does not follow redirects.
 * After a host move or an http → https / www change, every event kept going
 * to the old address: payments still went through at Stripe, but bookings
 * stayed unpaid, renewals were never recorded and nothing on the site said
 * why.
 *
 * Core fires `gather_grove/site/url_changed( $old, $new )` once, when a
 * person clicks "This is the live site now". Then, if a Stripe secret key is
 * saved:
 *
 * 1. `StripeWebhookConnector::connect()` makes sure an enabled endpoint
 *    exists for the NEW webhook URL with every event Booking needs — exactly
 *    the "Connect Webhook Automatically" button, so a new endpoint's signing
 *    secret is saved the same way.
 * 2. Only once that worked, every enabled endpoint at exactly the OLD webhook
 *    URL is turned off (`disabled => true`, never deleted, so the studio can
 *    turn it back on in Stripe). Endpoints at any other URL — Forms', other
 *    sites on the same Stripe account — are never touched.
 *
 * The outcome is stored (non-autoloaded) and reported on core's "This site
 * moved" notice through `gather_grove/site/url_dependents`. Nothing here can
 * break the admin-post request: every failure is logged and stored as
 * `failed`, with a link to the Payments settings.
 *
 * @package GatherGrove\Booking\Payments
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Payments;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Utilities\Logger;

final class StripeWebhookSiteMove {

	/** Core's event (core 0.81.0). */
	public const EVENT = 'gather_grove/site/url_changed';

	/** Core's "what was updated" filter (core 0.85.0). */
	public const FILTER = 'gather_grove/site/url_dependents';

	/** The last move's outcome (autoload off). */
	public const OPTION = 'gather_grove_booking_site_move_stripe';

	public const DONE   = 'done';
	public const TODO   = 'todo';
	public const FAILED = 'failed';

	public static function register(): void {
		add_action( self::EVENT, [ self::class, 'on_url_changed' ], 10, 2 );
		add_filter( self::FILTER, [ self::class, 'dependents' ], 10, 1 );
	}

	/**
	 * `gather_grove/site/url_changed`.
	 *
	 * @param mixed $old_home The old normalized home URL.
	 * @param mixed $new_home The new normalized home URL (already the raw `home`).
	 */
	public static function on_url_changed( $old_home, $new_home ): void {
		$old_home = (string) $old_home;
		$new_home = (string) $new_home;

		try {
			$key = (string) SettingsManager::get( 'payments.stripe_secret_key', '' );
			if ( '' === $key ) {
				// No Stripe, nothing to move — and no row on the notice.
				delete_option( self::OPTION );
				return;
			}

			$new_url = StripeWebhookConnector::webhook_url();
			$old_url = self::old_webhook_url( $old_home, $new_home, $new_url );

			$connector = new StripeWebhookConnector( $key );
			$result    = $connector->connect( $new_url );

			if ( ! $result['ok'] ) {
				self::store( self::FAILED, $old_home, $new_home, [
					'detail' => StripeWebhookConnector::REQUIRES_HTTPS === $result['code']
						? $result['message']
						: sprintf(
							/* translators: %s: the error Stripe gave. */
							__( 'Stripe could not be updated (%s). Payments made from now on will not show up on this site until the webhook is connected again.', 'gather-grove-booking' ),
							$result['message']
						),
				] );
				return;
			}

			$disabled = [];
			if ( '' !== $old_url && ! StripeWebhookConnector::same_url( $old_url, $new_url ) ) {
				try {
					$disabled = $connector->disable_at( $old_url, $result['endpoint_id'] );
				} catch ( \Throwable $e ) {
					// The new endpoint works; only the old one is still on.
					Logger::error( 'StripeWebhookSiteMove: could not turn off the old Stripe webhook', [
						'old_url' => $old_url,
						'error'   => $e->getMessage(),
					] );
					self::store( self::TODO, $old_home, $new_home, [
						'detail' => sprintf(
							/* translators: 1: the new webhook URL, 2: the old webhook URL, 3: the error Stripe gave. */
							__( 'Now sends to %1$s, but the old webhook (%2$s) could not be turned off in Stripe (%3$s). Turn it off in your Stripe Dashboard under Developers → Webhooks.', 'gather-grove-booking' ),
							$new_url,
							$old_url,
							$e->getMessage()
						),
					] );
					return;
				}
			}

			if ( StripeWebhookConnector::CREATED !== $result['code'] ) {
				// An endpoint for the new address was already in Stripe. Its
				// signing secret cannot be read back, so whether the one saved
				// here matches it is unknown: say so, with the fix.
				self::store( self::TODO, $old_home, $new_home, [
					'disabled' => count( $disabled ),
					'detail'   => sprintf(
						/* translators: %s: the new webhook URL. */
						__( 'Stripe already had a webhook for %s, so it was kept as it was. If payments stop showing up on this site, delete that webhook in your Stripe Dashboard and click Connect Webhook Automatically.', 'gather-grove-booking' ),
						$new_url
					),
				] );
				return;
			}

			self::store( self::DONE, $old_home, $new_home, [
				'disabled' => count( $disabled ),
				'detail'   => $disabled
					? sprintf(
						/* translators: %s: the new webhook URL. */
						__( 'Now sends to %s; the old endpoint was turned off in Stripe.', 'gather-grove-booking' ),
						$new_url
					)
					: sprintf(
						/* translators: %s: the new webhook URL. */
						__( 'Now sends to %s.', 'gather-grove-booking' ),
						$new_url
					),
			] );
		} catch ( \Throwable $e ) {
			Logger::error( 'StripeWebhookSiteMove: could not move the Stripe webhook', [
				'old'   => $old_home,
				'new'   => $new_home,
				'error' => $e->getMessage(),
			] );

			try {
				self::store( self::FAILED, $old_home, $new_home, [
					'detail' => sprintf(
						/* translators: %s: the error Stripe gave. */
						__( 'Stripe could not be updated (%s). Payments made from now on will not show up on this site until the webhook is connected again.', 'gather-grove-booking' ),
						$e->getMessage()
					),
				] );
			} catch ( \Throwable $ignored ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- the move must never break.
				unset( $ignored );
			}
		}
	}

	/**
	 * The webhook URL as it was at the old address: the new route URL with
	 * `$new_home` swapped for `$old_home`. '' when the route URL does not start with
	 * the new home URL (a filtered rest_url() on another host).
	 */
	public static function old_webhook_url( string $old_home, string $new_home, string $new_webhook_url ): string {
		if ( '' === $old_home || '' === $new_home || 0 !== strncasecmp( $new_webhook_url, $new_home, strlen( $new_home ) ) ) {
			return '';
		}
		return $old_home . substr( $new_webhook_url, strlen( $new_home ) );
	}

	/**
	 * `gather_grove/site/url_dependents`: the stored outcome, as a row.
	 *
	 * @param mixed $rows Rows so far.
	 * @return mixed
	 */
	public static function dependents( $rows ) {
		$stored = get_option( self::OPTION, null );
		if ( ! is_array( $stored ) || ! in_array( $stored['status'] ?? '', [ self::DONE, self::TODO, self::FAILED ], true ) ) {
			return $rows;
		}

		$rows   = is_array( $rows ) ? $rows : [];
		$row    = [
			'label'  => __( 'Stripe payments webhook', 'gather-grove-booking' ),
			'status' => (string) $stored['status'],
			'detail' => (string) ( $stored['detail'] ?? '' ),
		];
		if ( self::DONE !== $stored['status'] ) {
			$row['fix_url'] = self::fix_url();
		}
		$rows[] = $row;

		return $rows;
	}

	/**
	 * The Connect Webhook Automatically button on the Payments settings.
	 */
	public static function fix_url(): string {
		return admin_url( 'admin.php?page=gg-booking-settings&tab=payments#gg-booking-stripe-webhook-connect-wrap' );
	}

	/**
	 * @param array<string, mixed> $extra detail, disabled.
	 */
	private static function store( string $status, string $old_home, string $new_home, array $extra ): void {
		update_option(
			self::OPTION,
			array_merge(
				[
					'status' => $status,
					'old'    => $old_home,
					'new'    => $new_home,
					'at'     => gmdate( 'Y-m-d H:i:s' ),
				],
				$extra
			),
			false
		);
	}
}
