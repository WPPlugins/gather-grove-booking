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

		// 2. Automation may have been disabled after queueing.
		if ( ! AutomationConfig::is_enabled( $type ) ) {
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
