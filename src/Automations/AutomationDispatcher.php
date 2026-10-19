<?php
/**
 * Send loop for queued automation rows.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Automations;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Models\Automation;
use GatherGrove\Booking\Services\ClientChannels;
use GatherGrove\Booking\Notifications\MarketingMail;
use GatherGrove\Booking\Services\MarketingConsent;
use GatherGrove\Booking\Utilities\Logger;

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
 *      marketing-class types (rule 59, reason `marketing_opt_out`), and core's
 *      consent must allow marketing email to the client's WP user (rule 180,
 *      reason `opted_out` — the unsubscribe link Booking's marketing mail
 *      carries, and Pulse's, both land there). Re-checked on the ACTUAL
 *      recipient once it is known (step 6's gate). Skipped for operational
 *      types.
 *   5. Per-client preferences — ClientChannels::decide() (rule 188): the
 *      row goes ahead while EITHER channel (Email, In-account) may carry
 *      it, and is skipped `client_preference_off` only when neither may.
 *      Step 4's opt-out is about EMAIL: an unsubscribed client whose News &
 *      offers In-account cell is on still gets the In-account copy (the
 *      skip reason stays `opted_out` / `marketing_opt_out` when it is off
 *      too). Essential types (force_send among them) always email.
 *   6. Suite frequency limit (1.206.0, rule 176) — MARKETING types only,
 *      once the recipient is known (inside the sender, before render):
 *      MessageRegistry::marketing_allowed(). A "no" defers the row one day
 *      while its ORIGINAL due time (payload `_gg_first_due`) is < 2 days
 *      old, then skips it `frequency_cap`. A marketing send that succeeds is
 *      reported (report_marketing_sent). Operational types never ask/report.
 *      Before that, a marketing row HOLDS while the studio has paused
 *      marketing suite-wide (1.208.0, rule 178 — core 0.68.0
 *      MessageRegistry::marketing_paused(), method_exists-guarded): deferred
 *      a day with reason 'paused' — the 2-day frequency expiry does not
 *      apply — and skipped 'paused_too_long' once its ORIGINAL due time is
 *      7 days old.
 *
 * Step 2 also catches a type another plugin covers through the message
 * registry: AutomationConfig reports it not enabled with source 'covered',
 * and the row is skipped 'covered' (not 'disabled') so the log says why.
 *
 * Failure handling:
 *   - Sender returns ok=true   → mark sent, write to gg_notifications_log
 *     (handled inside EmailNotification::send()).
 *   - Sender returns skipped   → mark skipped, no retry.
 *   - Sender returns ok=false  → record_attempt(): keeps row pending until
 *     the 3rd attempt, then promotes to 'failed'.
 *   - Gate returns deferred    → back to pending, scheduled_for + 1 day
 *     (or skipped 'frequency_cap' once the original due time is 2 days old).
 *
 * Phase 1.1 ships with $senders empty. Once concrete senders land in
 * Phase 1.2+ they register themselves via the static map, and the
 * dispatcher starts emitting mail.
 */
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
	 * How far a frequency-limited marketing row is pushed each time.
	 */
	private const FREQUENCY_DEFER_SECONDS = DAY_IN_SECONDS;

	/**
	 * Past this age (from its ORIGINAL due time) a frequency-limited row is
	 * skipped instead of deferred again — a win-back three days late is noise.
	 */
	private const FREQUENCY_MAX_AGE_SECONDS = 2 * DAY_IN_SECONDS;

	/**
	 * Past this age (from its ORIGINAL due time) a row held by a marketing
	 * pause is skipped instead of held again (Rob, 2026-09-29: hold up to 7
	 * days, then skip).
	 */
	private const PAUSE_MAX_AGE_SECONDS = 7 * DAY_IN_SECONDS;

	/**
	 * Payload key holding a deferred row's original due time (UTC
	 * 'Y-m-d H:i:s'). Set on the first deferral, never changed after.
	 */
	public const FIRST_DUE_KEY = '_gg_first_due';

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
			'sent'     => 0,
			'skipped'  => 0,
			'failed'   => 0,
			'deferred' => 0,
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
	 * @return 'sent'|'skipped'|'failed'|'deferred'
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
		// A type another plugin now sends (message registry cover, rule 176)
		// resolves not-enabled with source 'covered' — logged as such.
		$config = AutomationConfig::resolve( $type, $this->resolve_class_id( $row, $type ) );
		if ( ! $config['enabled'] ) {
			$covered = 'covered' === ( $config['source']['enabled'] ?? '' );
			Automation::mark_skipped( $id, $covered ? MessageHandshake::REASON_COVERED : 'disabled' );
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
				if ( 'client_not_found' !== $gate ) {
					$this->report_skipped( $row, $type, null );
				}
				return 'skipped';
			}
		}

		$is_marketing = AutomationType::is_marketing( $type );

		// 6a. Marketing paused suite-wide (rule 178) — hold, never send and
		// never drop on the spot. No recipient needed, so before the sender.
		if ( $is_marketing && MessageHandshake::marketing_paused() ) {
			return $this->hold_paused( $row );
		}

		// 6. Frequency limit — marketing only. The gate runs inside the
		// sender, after load_context(), because only then is the recipient
		// known. It captures the address so a successful send is reported.
		$recipient    = '';
		$context      = [];
		$gate         = null;
		if ( $is_marketing ) {
			$gate = function ( $sender ) use ( $row, $type, &$recipient, &$context ): ?array {
				$recipient = (string) $sender->get_recipient();
				$context   = [
					'user_id'       => (int) ( $sender->recipient_user_id() ?? 0 ),
					'client_id'     => (int) ( $row->client_id ?? 0 ),
					'scheduled_for' => self::first_due( $row ),
					'automation_id' => (int) ( $row->id ?? 0 ),
				];
				// The address it is actually going to (for a household
				// message, maybe the payer's) may have unsubscribed — core's
				// consent (the fact Pulse shares) or Booking's own flag
				// (rule 180, G5). Skipped for good, never deferred.
				$opted_out = MarketingConsent::skip_reason_for_recipient( $recipient, $context['user_id'] > 0 ? $context['user_id'] : null );
				if ( null !== $opted_out ) {
					// Unsubscribed from EMAIL (rule 188): the In-account copy
					// may still go, when the client keeps it on.
					if ( $this->inbox_allowed( $row, $type ) ) {
						$sender->without_channel( ClientChannels::EMAIL, ClientChannels::REASON_NO_CONSENT );
						return null;
					}
					$this->report_skipped( $row, $type, ClientChannels::REASON_NO_CONSENT );
					return [
						'ok'      => false,
						'skipped' => true,
						'reason'  => $opted_out,
					];
				}
				// No postal address, no marketing EMAIL (CAN-SPAM; rule 227,
				// audit CS-6) — the In-account copy may still go.
				if ( ! MarketingMail::postal_address_ready() ) {
					if ( $this->inbox_allowed( $row, $type ) ) {
						$sender->without_channel( ClientChannels::EMAIL, MarketingMail::REASON_NO_POSTAL_ADDRESS );
						return null;
					}
					$this->report_skipped( $row, $type, MarketingMail::REASON_NO_POSTAL_ADDRESS );
					return [
						'ok'      => false,
						'skipped' => true,
						'reason'  => MarketingMail::REASON_NO_POSTAL_ADDRESS,
					];
				}
				// The weekly limit is about email — an In-account-only send
				// never asks.
				if ( ! $this->email_allowed( $row, $type ) ) {
					return null;
				}
				if ( '' === $recipient || MessageHandshake::marketing_allowed( $recipient, $type, $context ) ) {
					return null;
				}
				return [
					'ok'       => false,
					'skipped'  => false,
					'deferred' => true,
					'reason'   => MessageHandshake::REASON_FREQUENCY_CAP,
				];
			};
		}

		try {
			/** @var \GatherGrove\Booking\Automations\Senders\AutomationSender $sender */
			$sender = new $sender_class( $row );
			$result = $sender->dispatch( $gate );
		} catch ( \Throwable $e ) {
			$result = [
				'ok'      => false,
				'skipped' => false,
				'reason'  => $e->getMessage(),
			];
		}

		if ( ! empty( $result['deferred'] ) ) {
			return $this->defer_or_cap( $row );
		}

		if ( $result['skipped'] ) {
			Automation::mark_skipped( $id, $result['reason'] );
			return 'skipped';
		}

		if ( $result['ok'] ) {
			Automation::mark_sent( $id );
			if ( $is_marketing && '' !== $recipient && ! empty( $result['email_sent'] ) ) {
				MessageHandshake::report_sent( $recipient, $type, $context );
			}
			return 'sent';
		}

		Automation::record_attempt( $id, $result['reason'] );
		return 'failed';
	}

	/**
	 * A frequency-limited row: push it a day while its original due time is
	 * under two days old, otherwise skip it. Keeps the original due time in
	 * the payload so repeated deferrals cannot walk it forward forever.
	 *
	 * @return 'skipped'|'deferred'
	 */
	private function defer_or_cap( object $row ): string {
		$id        = (int) $row->id;
		$first_due = self::first_due( $row );
		$first_ts  = strtotime( $first_due . ' UTC' );
		$now       = time();

		if ( false === $first_ts || $first_ts <= $now - self::FREQUENCY_MAX_AGE_SECONDS ) {
			Automation::mark_skipped( $id, MessageHandshake::REASON_FREQUENCY_CAP );
			$this->report_skipped( $row, (string) $row->automation_type, MessageHandshake::REASON_FREQUENCY_CAP );
			return 'skipped';
		}

		$payload = [];
		if ( ! empty( $row->payload ) ) {
			$decoded = json_decode( (string) $row->payload, true );
			$payload = is_array( $decoded ) ? $decoded : [];
		}
		$payload[ self::FIRST_DUE_KEY ] = $first_due;

		Automation::defer(
			$id,
			gmdate( 'Y-m-d H:i:s', $now + self::FREQUENCY_DEFER_SECONDS ),
			(string) wp_json_encode( $payload ),
			MessageHandshake::REASON_FREQUENCY_CAP
		);
		return 'deferred';
	}

	/**
	 * A marketing row while the studio has paused marketing: push it a day
	 * while its original due time is under 7 days old, otherwise skip it
	 * 'paused_too_long'. Keeps the original due time in the payload, like a
	 * frequency deferral, so holds cannot walk it forward forever.
	 *
	 * @return 'skipped'|'deferred'
	 */
	private function hold_paused( object $row ): string {
		$id        = (int) $row->id;
		$first_due = self::first_due( $row );
		$first_ts  = strtotime( $first_due . ' UTC' );
		$now       = time();

		if ( false === $first_ts || $first_ts <= $now - self::PAUSE_MAX_AGE_SECONDS ) {
			Automation::mark_skipped( $id, MessageHandshake::REASON_PAUSED_TOO_LONG );
			$this->report_skipped( $row, (string) $row->automation_type, MessageHandshake::REASON_PAUSED_TOO_LONG );
			return 'skipped';
		}

		$payload = [];
		if ( ! empty( $row->payload ) ) {
			$decoded = json_decode( (string) $row->payload, true );
			$payload = is_array( $decoded ) ? $decoded : [];
		}
		$payload[ self::FIRST_DUE_KEY ] = $first_due;

		Automation::defer(
			$id,
			gmdate( 'Y-m-d H:i:s', $now + self::FREQUENCY_DEFER_SECONDS ),
			(string) wp_json_encode( $payload ),
			MessageHandshake::REASON_PAUSED
		);
		return 'deferred';
	}

	/**
	 * The row's ORIGINAL due time (UTC 'Y-m-d H:i:s'): the payload's
	 * FIRST_DUE_KEY once deferred, else scheduled_for.
	 */
	private static function first_due( object $row ): string {
		if ( ! empty( $row->payload ) ) {
			$decoded = json_decode( (string) $row->payload, true );
			if ( is_array( $decoded ) && is_string( $decoded[ self::FIRST_DUE_KEY ] ?? null ) && '' !== $decoded[ self::FIRST_DUE_KEY ] ) {
				return $decoded[ self::FIRST_DUE_KEY ];
			}
		}
		return (string) ( $row->scheduled_for ?? '' );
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
	 * Returns null when the row may go on at least one channel, or a string
	 * reason when it should be skipped (rule 188).
	 */
	private function client_gate( int $client_id, string $type ): ?string {
		global $wpdb;

		$client = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE id = %d',
				DbTables::clients(),
				$client_id
			)
		);

		if ( null === $client ) {
			return 'client_not_found';
		}

		$channels = ClientChannels::decide( $client_id, $type );
		$inbox    = $channels[ ClientChannels::INBOX ] && ClientChannels::mirrors_to_inbox( $type );
		if ( $channels[ ClientChannels::EMAIL ] || $inbox ) {
			return null;
		}

		// Neither channel. For marketing, say WHY the email may not go —
		// core's consent first (rule 180, G5), then Booking's flag.
		if ( AutomationType::is_marketing( $type ) ) {
			$why = MarketingConsent::skip_reason_for_client( $client_id );
			if ( null !== $why ) {
				return $why;
			}
		}

		return ClientChannels::REASON_PREFS_OFF;
	}

	/**
	 * A client's queued message that went out on NO channel (rule 189):
	 * one skipped report per channel, for the suite's message log.
	 *
	 * `$why` overrides the email's reason (consent, frequency cap, paused);
	 * null = ask ClientChannels, which also says why the In-account copy
	 * was off. A channel the client allows but the row never reached
	 * (a frequency cap holds both) carries `$why` too.
	 */
	private function report_skipped( object $row, string $type, ?string $why ): void {
		$client_id = (int) ( $row->client_id ?? 0 );
		if ( $client_id <= 0 || 'client' !== AutomationType::audience( $type ) || ! MessageHandshake::delivery_listened() ) {
			return;
		}
		$reasons = ClientChannels::decide_with_reasons( $client_id, $type );
		$out     = [
			ClientChannels::EMAIL => null !== $why ? $why : (string) ( $reasons[ ClientChannels::EMAIL ] ?? ClientChannels::REASON_PREFS_OFF ),
		];
		if ( ClientChannels::mirrors_to_inbox( $type ) ) {
			$inbox = $reasons[ ClientChannels::INBOX ] ?? null;
			if ( null === $inbox && null !== $why ) {
				$inbox = $why;
			}
			if ( null !== $inbox && 'not_a_channel' !== $inbox ) {
				$out[ ClientChannels::INBOX ] = $inbox;
			}
		}
		$rel = (int) ( $row->related_id ?? 0 );
		MessageHandshake::report_skipped_for_client(
			$type,
			$client_id,
			$out,
			$rel > 0 && '' !== (string) ( $row->related_type ?? '' ) ? $row->related_type . ':' . $rel : 'automation:' . (int) $row->id
		);
	}

	/**
	 * Whether this row's client keeps the In-account copy of `$type`.
	 */
	private function inbox_allowed( object $row, string $type ): bool {
		return ! empty( $row->client_id )
			&& ClientChannels::mirrors_to_inbox( $type )
			&& ClientChannels::allows( (int) $row->client_id, $type, ClientChannels::INBOX );
	}

	/**
	 * Whether this row's client may be emailed `$type` (true for a row with
	 * no client — the recipient check decides those).
	 */
	private function email_allowed( object $row, string $type ): bool {
		return empty( $row->client_id ) || ClientChannels::allows( (int) $row->client_id, $type, ClientChannels::EMAIL );
	}
}
