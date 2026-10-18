<?php
/**
 * A membership's subscription state, as Stripe has it (access & money spec
 * §3.7, $-12; §9 Q5; rule 215).
 *
 * Booking used to mirror only the renewal discount from
 * `customer.subscription.updated`. Two things staff can change in the
 * Stripe Dashboard went unseen:
 *
 *   • A period-end cancel. Undone in Stripe (`cancel_at_period_end` back to
 *     false) → Booking kept `cancelled_at`, so the portal kept saying
 *     "Cancels at period end" and the Cancel button stayed hidden. Made in
 *     Stripe → Booking never knew, so the portal and reports showed a
 *     membership that would renew. Now the row follows Stripe: an undo clears
 *     `cancelled_at` / `cancellation_reason` and logs an `uncancelled` ledger
 *     row (amount 0, beside the `cancellation` row it undoes); a Dashboard
 *     cancel sets them (reason `stripe_dashboard`) and logs the
 *     `cancellation` row. Access never changes here — a period-end cancel
 *     ends at the period end, through the lapse (subscription.deleted).
 *
 *   • "Pause payment collection". NOT a Booking state (activity-events.md:
 *     `membership.paused` is deliberately absent). It is mirrored into the
 *     row's `paused_at` (set when Stripe pauses collection, NULL when it
 *     resumes) for one purpose: a "Billing paused in Stripe" badge on the
 *     membership in Clients and the portal. Access, status and the sweep's
 *     status mapping are untouched (Q5). A real pause is its own feature.
 *
 * The event is the doorbell; the live subscription is the truth. Webhooks
 * arrive in any order (and through Action Scheduler), so when an event would
 * change the row, the subscription is read once from Stripe and that state is
 * applied. The reconciliation sweep passes the subscription it already read.
 *
 * Payment plans are left alone for the cancel flags: their subscription ends
 * by its schedule (`end_behavior: cancel`), which Stripe shows as `cancel_at`.
 *
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\Logger;

final class SubscriptionState {

	/** `cancellation_reason` for a period-end cancel made in the Stripe Dashboard. */
	public const REASON_STRIPE = 'stripe_dashboard';

	/** The ledger type of a period-end cancel undone (amount 0). */
	public const LEDGER_UNCANCELLED = 'uncancelled';

	/**
	 * Brings one membership row in line with its subscription.
	 *
	 * @param object                     $cp           gg_client_packages row.
	 * @param array<string, mixed>|object $subscription Stripe Subscription (event data or a retrieved object).
	 * @param string                     $source       webhook|sweep.
	 * @return list<string> What changed: uncancelled | cancel_scheduled | billing_paused | billing_resumed.
	 */
	public static function sync( object $cp, array|object $subscription, string $source = 'webhook' ): array {
		$sub = self::to_array( $subscription );
		if ( (int) ( $cp->id ?? 0 ) <= 0 || in_array( (string) ( $cp->status ?? '' ), ProductAccess::ENDED_STATUSES, true ) ) {
			return [];
		}

		// A webhook's payload may be stale (out of order): read the live
		// subscription once, but only when it would change something.
		if ( 'webhook' === $source && [] !== self::plan( $cp, $sub ) ) {
			$live = self::retrieve( (string) ( $sub['id'] ?? $cp->stripe_subscription_id ?? '' ) );
			if ( null !== $live ) {
				$sub = $live;
			}
		}

		$changes = [];
		foreach ( self::plan( $cp, $sub ) as $change ) {
			if ( self::apply( $cp, $change, $sub ) ) {
				$changes[] = $change;
			}
		}

		if ( [] !== $changes ) {
			Logger::info( 'Membership synced from its Stripe subscription', [
				'client_package_id' => (int) $cp->id,
				'subscription_id'   => (string) ( $sub['id'] ?? '' ),
				'changes'           => $changes,
				'source'            => $source,
			] );
		}

		return $changes;
	}

	/** Whether Stripe has paused payment collection on this membership (the badge). */
	public static function billing_paused( object $cp ): bool {
		return ! empty( $cp->paused_at ) && ! in_array( (string) ( $cp->status ?? '' ), ProductAccess::ENDED_STATUSES, true );
	}

	/**
	 * What the subscription says should change on the row. Only keys Stripe
	 * actually sent are read: a trimmed payload never clears anything.
	 *
	 * @param array<string, mixed> $sub
	 * @return list<string>
	 */
	private static function plan( object $cp, array $sub ): array {
		$out = [];

		$is_plan = '' !== (string) ( $cp->plan_status ?? '' ) && 'none' !== (string) ( $cp->plan_status ?? 'none' );
		if ( ! $is_plan && ( array_key_exists( 'cancel_at_period_end', $sub ) || array_key_exists( 'cancel_at', $sub ) ) ) {
			$scheduled = ! empty( $sub['cancel_at_period_end'] ) || ( ! empty( $sub['cancel_at'] ) && empty( $sub['schedule'] ) );
			if ( ! $scheduled && ! empty( $cp->cancelled_at ) ) {
				$out[] = 'uncancelled';
			} elseif ( $scheduled && empty( $cp->cancelled_at ) ) {
				$out[] = 'cancel_scheduled';
			}
		}

		if ( array_key_exists( 'pause_collection', $sub ) ) {
			$paused = ! empty( $sub['pause_collection'] );
			if ( $paused && empty( $cp->paused_at ) ) {
				$out[] = 'billing_paused';
			} elseif ( ! $paused && ! empty( $cp->paused_at ) ) {
				$out[] = 'billing_resumed';
			}
		}

		return $out;
	}

	/**
	 * One change, as a conditional write: the WHERE is the claim, so a replay
	 * (or the sweep after the webhook) finds it done and logs nothing.
	 *
	 * @param array<string, mixed> $sub
	 */
	private static function apply( object $cp, string $change, array $sub ): bool {
		global $wpdb;

		$table = DbTables::client_packages();
		$id    = (int) $cp->id;

		switch ( $change ) {
			case 'uncancelled':
				$done = 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET cancelled_at = NULL, cancellation_reason = NULL WHERE id = %d AND cancelled_at IS NOT NULL AND status NOT IN ( 'cancelled', 'refunded', 'expired' )", $table, $id ) );
				if ( $done ) {
					self::log( $cp, self::LEDGER_UNCANCELLED, sprintf(
						/* translators: %s: membership name */
						__( 'Cancellation undone in Stripe: %s keeps renewing', 'gather-grove-booking' ),
						html_entity_decode( (string) get_the_title( (int) $cp->package_id ), ENT_QUOTES )
					), (string) ( $cp->cancellation_reason ?? '' ) );
				}
				return $done;

			case 'cancel_scheduled':
				$at = (int) ( $sub['canceled_at'] ?? 0 );
				$done = 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET cancelled_at = %s, cancellation_reason = %s WHERE id = %d AND cancelled_at IS NULL AND status NOT IN ( 'cancelled', 'refunded', 'expired' )", $table, $at > 0 ? gmdate( 'Y-m-d H:i:s', $at ) : current_time( 'mysql', true ), self::REASON_STRIPE, $id ) );
				if ( $done ) {
					self::log( $cp, 'cancellation', sprintf(
						/* translators: %s: membership name */
						__( 'Membership cancelled in Stripe: %s ends at the period end', 'gather-grove-booking' ),
						html_entity_decode( (string) get_the_title( (int) $cp->package_id ), ENT_QUOTES )
					), self::REASON_STRIPE );
				}
				return $done;

			case 'billing_paused':
				return 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET paused_at = %s WHERE id = %d AND paused_at IS NULL AND status NOT IN ( 'cancelled', 'refunded', 'expired' )", $table, current_time( 'mysql', true ), $id ) );

			case 'billing_resumed':
				return 1 === (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET paused_at = NULL WHERE id = %d AND paused_at IS NOT NULL', $table, $id ) );
		}

		return false;
	}

	/** A zero-amount ledger row, as cancel_membership() writes for a cancel. */
	private static function log( object $cp, string $type, string $description, string $reason ): void {
		TransactionService::log( $type, (int) $cp->client_id, 0.00, [
			'client_package_id' => (int) $cp->id,
			'package_id'        => (int) $cp->package_id,
			'stripe_id'         => (string) ( $cp->stripe_subscription_id ?? '' ),
			'status'            => 'completed',
			'description'       => $description,
			'meta'              => array_filter( [ 'source' => 'stripe', 'reason' => $reason ] ),
		] );
	}

	/** @return array<string, mixed>|null The live subscription, or null when Stripe can't be asked. */
	private static function retrieve( string $subscription_id ): ?array {
		$key = (string) SettingsManager::get( 'payments.stripe_secret_key' );
		if ( ! str_starts_with( $subscription_id, 'sub_' ) || '' === $key ) {
			return null;
		}
		try {
			return self::to_array( ( new \Stripe\StripeClient( $key ) )->subscriptions->retrieve( $subscription_id ) );
		} catch ( \Throwable $e ) {
			Logger::warning( 'SubscriptionState: could not read the subscription — using the event', [ 'subscription_id' => $subscription_id, 'error' => $e->getMessage() ] );
			return null;
		}
	}

	/**
	 * @param array<string, mixed>|object $subscription
	 * @return array<string, mixed>
	 */
	private static function to_array( array|object $subscription ): array {
		if ( is_array( $subscription ) ) {
			return $subscription;
		}
		if ( method_exists( $subscription, 'toArray' ) ) {
			return (array) $subscription->toArray();
		}
		$decoded = json_decode( (string) wp_json_encode( $subscription ), true );
		return is_array( $decoded ) ? $decoded : [];
	}
}
