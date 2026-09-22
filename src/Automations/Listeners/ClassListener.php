<?php
/**
 * Schedules class-driven automations.
 *
 * Phase 1.6 scope:
 *   - new_class_announcement (per-active-client batch on ggrove_class publish)
 *
 * Hook: transition_post_status. Filtered to ggrove_class transitions where
 * the post moves into 'publish' from anything else — covers fresh
 * publishes and draft → publish transitions, but not publish → publish
 * (regular updates, which would otherwise re-queue announcements every
 * time a studio edited the class description).
 *
 * Each active client (one with a confirmed/attended booking in the
 * configurable lookback window, default 60 days) gets one row. The
 * row is scheduled for `now + 1 hour` so a studio publishing-then-
 * fixing-a-typo can unpublish before the email goes out.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Automations\Listeners;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Automations\AutomationConfig;
use GatherGrove\Booking\Automations\AutomationScheduler;
use GatherGrove\Booking\Automations\AutomationType;

final class ClassListener {

	public function init(): void {
		add_action( 'transition_post_status', [ $this, 'on_post_status_transition' ], 10, 3 );
	}

	public function on_post_status_transition( string $new_status, string $old_status, \WP_Post $post ): void {
		if ( 'ggrove_class' !== $post->post_type ) {
			return;
		}
		if ( 'publish' !== $new_status || 'publish' === $old_status ) {
			return;
		}

		$type = AutomationType::NEW_CLASS_ANNOUNCEMENT;
		if ( ! AutomationConfig::is_enabled( $type ) ) {
			return;
		}

		$this->schedule_for_active_clients( (int) $post->ID );
	}

	/**
	 * Queues a row per active client (booked in the lookback window).
	 * Idempotency key is per (client, class) so the same announcement
	 * never fires twice for the same recipient.
	 */
	private function schedule_for_active_clients( int $class_id ): void {
		global $wpdb;

		$lookback_days = (int) \GatherGrove\Booking\Admin\Settings\SettingsManager::get(
			'automations.new_class_announcement.delay',
			60
		);
		if ( $lookback_days <= 0 ) {
			$lookback_days = 60;
		}

		$client_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT client_id
				 FROM %i
				 WHERE client_id IS NOT NULL
				   AND status IN ('confirmed','attended')
				   AND created_at >= DATE_SUB( UTC_TIMESTAMP(), INTERVAL %d DAY )",
				DbTables::bookings(),
				$lookback_days
			)
		);

		if ( empty( $client_ids ) ) {
			return;
		}

		try {
			$when = ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) )
				->modify( '+1 hour' );
		} catch ( \Throwable ) {
			return;
		}

		foreach ( (array) $client_ids as $client_id ) {
			$client_id = (int) $client_id;
			if ( $client_id <= 0 ) {
				continue;
			}

			AutomationScheduler::schedule(
				AutomationType::NEW_CLASS_ANNOUNCEMENT,
				$when,
				[
					'client_id'       => $client_id,
					'related_id'      => $class_id,
					'related_type'    => 'class',
					'idempotency_key' => AutomationType::NEW_CLASS_ANNOUNCEMENT . ':client_' . $client_id . ':class_' . $class_id,
				]
			);
		}
	}
}
