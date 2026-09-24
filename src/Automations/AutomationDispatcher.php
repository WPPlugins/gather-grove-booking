<?php
/**
 * Send loop for queued automation rows.
 *
 * Called by AutomationDispatcherJob every 5 minutes. Reads up to BATCH_SIZE
 * pending rows whose scheduled_for is now or earlier, runs the guard chain,
 * dispatches the matching sender, and updates the row's status.
 *
 * Guard chain (in order):
 *   1. Suppression transient — gather_grove_suppress_{type}_{related_id}
 *      (rule 53 extension). Allows admin actions to pre-empt a queued send.
 *   2. AutomationConfig::is_enabled() — enabled may have flipped off
 *      between schedule and dispatch.
 *   3. Sender registered — if no sender class is mapped for this type
 *      (Phase 1.1 ships zero senders), mark the row 'skipped' rather than
 *      retrying it forever.
 *   4. Marketing opt-out — gg_clients.marketing_opt_in must be 1 for
 *      marketing-class types (rule 59). Skipped for operational types.
 *   5. Per-client preferences — gg_clients.notification_prefs.{type}
 *      defaults to true. force_send=true types bypass this layer.
 *
 * Failure handling:
 *   - Sender returns ok=true   → mark sent, write to gg_notifications_log
 *     (handled inside EmailNotification::send()).
 *   - Sender returns skipped   → mark skipped, no retry.
 *   - Sender returns ok=false  → record_attempt(): keeps row pending until
 *     the 3rd attempt, then promotes to 'failed'.
 *
 * Phase 1.1 ships with $senders empty. Once concrete senders land in
 * Phase 1.2+ they register themselves via the static map, and the
 * dispatcher starts emitting mail.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Automations;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Models\Automation;
use GatherGrove\Booking\Utilities\Logger;

final class AutomationDispatcher {

	/**
	 * Maximum rows processed per cron tick.
	 */
	private const BATCH_SIZE = 50;

	/**
	 * Minutes a 'processing' claim may stand before it is treated as a
	 * crashed send and released. A whole batch sends in well under this.
	 */
	private const STALE_CLAIM_MINUTES = 15;

	/**
	 * Map of automation_type → fully-qualified sender class name.
	 *
	 * Concrete senders register their mappings as they ship. The dispatcher
	 * marks any row whose type is missing from this map as 'skipped' so
	 * unmapped queue entries do not retry forever.
	 *
	 * @var array<string, class-string<\GatherGrove\Booking\Automations\Senders\AutomationSender>>
	 */
	private static array $senders = [];

	/**
	 * Registers a sender class for an automation type. Called from each
	 * concrete sender's bootstrap (or from the Plugin orchestrator once
	 * Phase 1.2 senders land).
	 */
	public static function register_sender( string $type, string $class ): void {
		self::$senders[ $type ] = $class;
	}

	/**
	 * Returns the registered sender class for a type, or null.
	 *
	 * @return class-string<\GatherGrove\Booking\Automations\Senders\AutomationSender>|null
	 */
	public static function get_sender( string $type ): ?string {
		return self::$senders[ $type ] ?? null;
	}

	/**
	 * Cron entry point. Drains up to BATCH_SIZE due rows.
	 */
	public function run(): void {
		// A claim that outlived its tick is a crashed send; hand it back so
		// it retries rather than sitting in 'processing' forever.
		Automation::release_stale_claims( self::STALE_CLAIM_MINUTES );

		$rows = Automation::find_due( self::BATCH_SIZE );

		if ( empty( $rows ) ) {
			return;
		}

		$processed = [
			'sent'    => 0,
			'skipped' => 0,
			'failed'  => 0,
		];

		foreach ( $rows as $row ) {
			// Claim before touching the row: WP-Cron can run two ticks at once
			// (a slow tick plus the next one), and a second reader of the same
			// pending row would send the same email twice. The guarded UPDATE
			// hands each row to exactly one tick; the other sees 0 rows.
			if ( ! Automation::claim( (int) $row->id ) ) {
				continue;
			}
			$result = $this->process_row( $row );
			++$processed[ $result ];
		}

		Logger::info( 'AutomationDispatcher: drained queue', array_merge(
			[ 'examined' => count( $rows ) ],
			$processed
		) );
	}

	/**
	 * @return 'sent'|'skipped'|'failed'
	 */
	private function process_row( object $row ): string {
		$id      = (int) $row->id;
		$type    = (string) $row->automation_type;
		$rel_id  = isset( $row->related_id ) ? (int) $row->related_id : 0;

		// 1. Suppression transient.
		if ( $rel_id > 0 ) {
			$transient_key = 'gather_grove_suppress_' . $type . '_' . $rel_id;
			if ( get_transient( $transient_key ) ) {
				delete_transient( $transient_key );
				Automation::mark_skipped( $id, 'suppressed_via_transient' );
				return 'skipped';
			}
		}

		// 2. Automation may have been disabled after queueing. Resolve with the
		// class so a per-class "On" override still counts when the global
		// switch is off — without the class_id the override is never seen.
		if ( ! AutomationConfig::is_enabled( $type, $this->resolve_class_id( $row, $type ) ) ) {
			Automation::mark_skipped( $id, 'disabled' );
			return 'skipped';
		}

		// 3. No sender registered — skip rather than retry forever.
		$sender_class = self::get_sender( $type );
		if ( null === $sender_class ) {
			Automation::mark_skipped( $id, 'no_sender_registered' );
			return 'skipped';
		}

		// 4 + 5. Marketing opt-out + per-client prefs (only when there is a
		// resolvable client_id; admin/instructor recipients have their own
		// resolution path inside the sender).
		if ( ! empty( $row->client_id ) && 'client' === AutomationType::audience( $type ) ) {
			$gate = $this->client_gate( (int) $row->client_id, $type );
			if ( null !== $gate ) {
				Automation::mark_skipped( $id, $gate );
				return 'skipped';
			}
		}

		try {
			/** @var \GatherGrove\Booking\Automations\Senders\AutomationSender $sender */
			$sender = new $sender_class( $row );
			$result = $sender->dispatch();
		} catch ( \Throwable $e ) {
			$result = [
				'ok'      => false,
				'skipped' => false,
				'reason'  => $e->getMessage(),
			];
		}

		if ( $result['skipped'] ) {
			Automation::mark_skipped( $id, $result['reason'] );
			return 'skipped';
		}

		if ( $result['ok'] ) {
			Automation::mark_sent( $id );
			return 'sent';
		}

		Automation::record_attempt( $id, $result['reason'] );
		return 'failed';
	}

	/**
	 * Finds the class a per-class-eligible row belongs to, so the enabled
	 * check sees the class override. Payload first (post_class_followup
	 * carries it), then the session row, then the booking's session. Null
	 * for types that have no per-class override — no query spent on them.
	 */
	private function resolve_class_id( object $row, string $type ): ?int {
		global $wpdb;

		if ( ! AutomationType::is_per_class( $type ) ) {
			return null;
		}

		$payload = [];
		if ( ! empty( $row->payload ) ) {
			$decoded = json_decode( (string) $row->payload, true );
			$payload = is_array( $decoded ) ? $decoded : [];
		}
		$from_payload = (int) ( $payload['class_id'] ?? 0 );
		if ( $from_payload > 0 ) {
			return $from_payload;
		}

		$related_id   = (int) ( $row->related_id ?? 0 );
		$related_type = (string) ( $row->related_type ?? '' );
		if ( $related_id <= 0 ) {
			return null;
		}

		if ( 'session' === $related_type ) {
			$class_id = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT class_id FROM %i WHERE id = %d",
					DbTables::sessions(),
					$related_id
				)
			);
			return $class_id > 0 ? $class_id : null;
		}

		if ( 'booking' === $related_type ) {
			$class_id = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT s.class_id
					 FROM %i b
					 JOIN %i s ON s.id = b.session_id
					 WHERE b.id = %d",
					DbTables::bookings(),
					DbTables::sessions(),
					$related_id
				)
			);
			return $class_id > 0 ? $class_id : null;
		}

		return null;
	}

	/**
	 * Returns null when the client passes the marketing/preference gates,
	 * or a string reason when the row should be skipped.
	 */
	private function client_gate( int $client_id, string $type ): ?string {
		global $wpdb;

		$client = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT marketing_opt_in, notification_prefs
				 FROM %i
				 WHERE id = %d",
				DbTables::clients(),
				$client_id
			)
		);

		if ( null === $client ) {
			return 'client_not_found';
		}

		$is_marketing = AutomationType::is_marketing( $type );

		if ( $is_marketing && (int) ( $client->marketing_opt_in ?? 0 ) !== 1 ) {
			return 'marketing_opt_out';
		}

		if ( ! AutomationType::force_send( $type ) ) {
			$prefs = $this->decode_prefs( $client->notification_prefs ?? null );
			// Default to true: missing keys mean "use default".
			if ( array_key_exists( $type, $prefs ) && false === (bool) $prefs[ $type ] ) {
				return 'client_preference_off';
			}
		}

		return null;
	}

	/**
	 * @return array<string, bool>
	 */
	private function decode_prefs( mixed $raw ): array {
		if ( ! is_string( $raw ) || '' === $raw ) {
			return [];
		}
		$decoded = json_decode( $raw, true );
		if ( ! is_array( $decoded ) ) {
			return [];
		}
		$out = [];
		foreach ( $decoded as $k => $v ) {
			$out[ (string) $k ] = (bool) $v;
		}
		return $out;
	}
}
