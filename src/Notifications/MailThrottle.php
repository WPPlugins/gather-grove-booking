<?php
/**
 * Rate-limited mail dispatcher.
 *
 * Every Gather Grove notification funnels through here — from
 * {@see EmailNotification::send()} and the handful of direct callers in
 * NotificationService. It spaces sends so a burst never trips an email
 * provider's per-second rate limit (e.g. the SendLayer "429: exceeded your
 * send rate limits" that silently dropped mail). A burst is easy to hit: a
 * bulk operation (instructor onboarding, a roster blast) or even a single
 * booking that fires confirmation + instructor + roster mail in the same tick.
 *
 * Behaviour:
 *   - A leaky-bucket "next slot" timestamp reserves one send every `interval`
 *     seconds (interval = ceil(60 / rate-per-minute)).
 *   - Reserved slot is now-or-past  → send inline immediately. Normal single
 *     emails are therefore UNCHANGED: synchronous, real return value, real-time
 *     audit row.
 *   - Reserved slot is in the future (a burst) → defer to Action Scheduler at
 *     that slot. Non-blocking, so the visitor's request isn't held while mail
 *     drains.
 *   - Any send that still fails is retried with backoff (30s, 2m, 10m; max 3
 *     attempts), so a transient provider hiccup self-heals instead of dropping.
 *
 * The gg_notifications_log audit row is written once, at the final outcome
 * (success, or the last failed attempt) — a queued/in-flight email has no row
 * until it resolves, which keeps transient 429s out of the failure log.
 *
 * Rate is configurable: the `notifications.mail_rate_per_minute` setting wins;
 * otherwise the `gather_grove_mail_rate_per_minute` filter (default 60). A
 * value <= 0 disables throttling (pure pass-through to wp_mail()).
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Utilities\Logger;
use GatherGrove\Booking\Utilities\MailAddress;

final class MailThrottle {

	/** Action Scheduler hook for a deferred / retried send. */
	public const HOOK = 'gather_grove_send_mail';

	/** Action Scheduler group label. */
	private const GROUP = 'gather-grove-mail';

	/** Leaky-bucket cursor: the next free send slot (unix timestamp). */
	private const OPTION_NEXT_SLOT = 'gather_grove_mail_next_slot';

	private const MAX_ATTEMPTS          = 3;
	private const DEFAULT_RATE_PER_MIN  = 60;

	/**
	 * Extensions an in-memory attachment's temp file may carry on disk.
	 *
	 * The plugin's own attachments are .ics invites; the rest cover the
	 * document/image types an EmailNotification subclass could plausibly
	 * send. Deliberately a hard literal list — never filterable, never
	 * derived from upload mimes — so no configuration can put a
	 * code-like extension (.php, .phtml, .phar…) on a temp file.
	 */
	private const ATTACHMENT_EXTENSION_SAFELIST = [
		'ics',
		'csv',
		'pdf',
		'txt',
		'png',
		'jpg',
		'jpeg',
		'gif',
		'webp',
		'vcf',
	];

	/**
	 * Option-name prefix for a stashed mail payload.
	 *
	 * ⚠️ WHY PAYLOADS ARE NOT PASSED AS ACTION SCHEDULER ARGS.
	 * Action Scheduler stores `args` in a **varchar(8000)** column and rejects
	 * anything longer — {@see ActionScheduler_Store::validate_args()} throws
	 * `InvalidArgumentException: ActionScheduler_Action::$args too long`. That
	 * exception is NOT caught by `as_schedule_single_action()` (Action Scheduler
	 * 4.0.0 has no try/catch there), so it propagates straight out of dispatch()
	 * into whatever was creating the booking.
	 *
	 * A rendered HTML email blows past 8000 bytes easily — JSON escaping inflates
	 * it further, and an .ics attachment travels as base64 CONTENT in the payload
	 * (deliberately — see the block comment in deliver()). So the previous code,
	 * which put the whole $mail array in the args, failed on exactly the emails
	 * most worth sending, and only on the deferred paths (burst + backoff retry)
	 * where nobody is watching. Confirmed in production 2026-07-29.
	 *
	 * The payload therefore lives in its own `wp_options` row (autoload=false)
	 * and only a short key travels in the args.
	 */
	private const PAYLOAD_OPTION_PREFIX = 'gather_grove_mail_payload_';

	/**
	 * Action Scheduler's own args ceiling, mirrored so we can assert against it
	 * before handing anything over rather than letting it throw.
	 */
	private const MAX_ARGS_BYTES = 8000;

	/** How long an orphaned payload row survives before the purge reclaims it. */
	private const PAYLOAD_TTL = 86400;

	/**
	 * Timestamp cursor for the once-daily orphan purge.
	 *
	 * ⚠️ This name must NOT begin with PAYLOAD_OPTION_PREFIX. The purge sweeps
	 * `LIKE 'gather_grove_mail_payload_%'`, so a cursor called
	 * `…mail_payload_purged` matches its own sweep. Today that is inert — the
	 * cursor stores an int and the sweep only deletes array-shaped rows with a
	 * `created` key — but it means the sweep considers its own bookkeeping a
	 * deletion candidate, and the day someone gives the cursor a richer shape it
	 * would delete itself and re-run on every request.
	 */
	private const OPTION_LAST_PURGE = 'gather_grove_mail_purge_cursor';

	/**
	 * Registers the queue-worker callback.
	 *
	 * Called from CronManager::init(), which runs on 'init' in EVERY request
	 * (including the WP-Cron request the Action Scheduler worker runs in) — the
	 * callback must be registered there, not in a web-only path, or the worker
	 * fires with "no callbacks are registered" and mail never drains.
	 */
	public static function register(): void {
		add_action( self::HOOK, [ self::class, 'handle_scheduled_send' ], 10, 1 );
		self::maybe_purge_stale_payloads();
	}

	/**
	 * Dispatch one fully-rendered email through the throttle.
	 *
	 * @param array{to:string,subject:string,message:string,headers:array<int,string>,attachments?:array<int,array{filename:string,content:string,type:string}>} $mail
	 *              `attachments` entries carry the raw file CONTENT (not a
	 *              path). Content-in-payload is deliberate: a deferred/burst
	 *              send persists $mail (in its own option row — see
	 *              PAYLOAD_OPTION_PREFIX), so a filesystem path could dangle by
	 *              the time the queued (or backoff-retried) send fires;
	 *              embedded content cannot. Each entry is written to a
	 *              short-lived temp file inside
	 *              {@see self::deliver()} and handed to wp_mail() as a PATH —
	 *              never as a PHPMailer string attachment, which SMTP-
	 *              replacement plugins mishandle. See the block comment there.
	 * @param array<string,mixed> $audit Optional gg_notifications_log metadata:
	 *                                    notification_type, related_id,
	 *                                    related_type, recipient_user_id.
	 *
	 * @return bool True when sent inline OK, or accepted onto the queue.
	 */
	public static function dispatch( array $mail, array $audit = [] ): bool {
		// Backstop for callers that reach the throttle without going through
		// EmailNotification::send() — and for deferred sends already sitting in
		// Action Scheduler from before this guard existed, which replay through
		// here rather than through send(). A reserved domain buys nothing but a
		// bounce, so drop it and report success rather than burning retries.
		list( $sendable, $undeliverable ) = MailAddress::partition( $mail['to'] ?? '' );

		if ( [] !== $undeliverable ) {
			Logger::warning(
				'MailThrottle: dropped RFC-reserved recipient(s) — undeliverable.',
				[ 'recipients' => implode( ', ', $undeliverable ), 'subject' => (string) ( $mail['subject'] ?? '' ) ]
			);

			if ( [] === $sendable ) {
				self::write_log( $mail['to'] ?? '', $audit, true, null );
				return true;
			}

			$mail['to'] = $sendable;
		}

		$interval = self::interval_seconds();

		// Throttle disabled → behave exactly like a direct wp_mail().
		if ( $interval <= 0 ) {
			return self::deliver( $mail, $audit, 1 );
		}

		$now  = time();
		$slot = self::reserve_slot( $now, $interval );

		// Slot free now → send inline (unchanged behaviour for the common case).
		if ( $slot <= $now ) {
			return self::deliver( $mail, $audit, 1 );
		}

		// Burst → defer to Action Scheduler at the reserved slot.
		if ( self::enqueue( $slot, $mail, $audit, 1, null ) ) {
			return true;
		}

		// Action Scheduler unavailable, or the enqueue failed → send inline.
		// Falling back beats dropping the mail; the throttle slot is forfeited,
		// which is the correct trade when the alternative is losing the email.
		return self::deliver( $mail, $audit, 1 );
	}

	/**
	 * Stashes the payload and enqueues one deferred/retry send.
	 *
	 * Only a small, bounded arg array crosses into Action Scheduler:
	 * `{ payload_key, audit, attempt }`. The rendered message and any attachment
	 * content stay in the payload option — see PAYLOAD_OPTION_PREFIX for why.
	 *
	 * @param int                 $when         Unix timestamp to run at.
	 * @param array<string,mixed> $mail         Fully-rendered mail payload.
	 * @param array<string,mixed> $audit        gg_notifications_log metadata.
	 * @param int                 $attempt      Attempt number this enqueue represents.
	 * @param string|null         $payload_key  Reuse an existing stash (a retry) rather
	 *                                          than writing a second copy.
	 * @return bool True when the action was accepted onto the queue.
	 */
	private static function enqueue( int $when, array $mail, array $audit, int $attempt, ?string $payload_key ): bool {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return false;
		}

		// A retry reuses the stash it was handed; only a fresh defer writes one.
		$created_here = ( null === $payload_key );
		$key          = $payload_key ?? self::stash( $mail );
		if ( null === $key ) {
			return false;
		}

		$args = [ [ 'payload_key' => $key, 'audit' => $audit, 'attempt' => $attempt ] ];

		// Belt and braces: the payload is out of the args now, but $audit is
		// caller-supplied. Rather than risk the throw we set out to eliminate,
		// drop the audit metadata (it is telemetry) and keep the email.
		if ( strlen( (string) wp_json_encode( $args ) ) > self::MAX_ARGS_BYTES ) {
			Logger::warning(
				'MailThrottle: audit metadata too large for Action Scheduler args; dropping it.',
				[ 'to' => (string) ( $mail['to'] ?? '' ) ]
			);
			$args = [ [ 'payload_key' => $key, 'audit' => [], 'attempt' => $attempt ] ];
		}

		try {
			as_schedule_single_action( $when, self::HOOK, $args, self::GROUP );
		} catch ( \Throwable $e ) {
			// Never let a scheduler problem escape into the caller's request —
			// this method exists because that is exactly what used to happen.
			if ( $created_here ) {
				self::forget( $key );
			}
			Logger::error(
				'MailThrottle: could not enqueue deferred send.',
				[ 'to' => (string) ( $mail['to'] ?? '' ), 'error' => $e->getMessage() ]
			);
			return false;
		}

		return true;
	}

	/**
	 * Writes the payload to its own option row and returns the key, or null when
	 * the write fails (caller then falls back to an inline send).
	 *
	 * autoload=false matters: these rows are transient by nature and must never
	 * join the alloptions cache loaded on every request.
	 *
	 * @param array<string,mixed> $mail
	 */
	private static function stash( array $mail ): ?string {
		$key = self::PAYLOAD_OPTION_PREFIX . wp_generate_uuid4();

		$ok = update_option( $key, [ 'mail' => $mail, 'created' => time() ], false );
		if ( ! $ok ) {
			Logger::error( 'MailThrottle: could not stash mail payload.', [ 'to' => (string) ( $mail['to'] ?? '' ) ] );
			return null;
		}

		return $key;
	}

	/**
	 * Reads a stashed payload back. Null when the row is gone — which means the
	 * mail is unrecoverable, so the caller must log rather than silently return.
	 *
	 * @return array<string,mixed>|null
	 */
	private static function unstash( string $key ): ?array {
		$row = get_option( $key, null );
		if ( ! is_array( $row ) || ! isset( $row['mail'] ) || ! is_array( $row['mail'] ) ) {
			return null;
		}

		return $row['mail'];
	}

	/** Drops a stashed payload once its send has reached a final outcome. */
	private static function forget( string $key ): void {
		delete_option( $key );
	}

	/**
	 * Action Scheduler callback. AS passes the single array argument through.
	 *
	 * @param mixed $args { mail: array, audit: array, attempt: int }
	 */
	public static function handle_scheduled_send( $args ): void {
		$args    = is_array( $args ) ? $args : [];
		$audit   = ( isset( $args['audit'] ) && is_array( $args['audit'] ) ) ? $args['audit'] : [];
		$attempt = isset( $args['attempt'] ) ? (int) $args['attempt'] : 1;

		$payload_key = isset( $args['payload_key'] ) ? (string) $args['payload_key'] : '';

		if ( '' !== $payload_key ) {
			$mail = self::unstash( $payload_key );
			if ( null === $mail ) {
				// The row is gone (purged, or a failed write) — the email cannot
				// be rebuilt. Log loudly; silence here is what made the original
				// bug invisible.
				Logger::error( 'MailThrottle: queued mail payload missing; send abandoned.', [ 'payload_key' => $payload_key ] );
				return;
			}

			self::deliver( $mail, $audit, $attempt, $payload_key );
			return;
		}

		// Legacy shape: actions enqueued before the payload was moved out of the
		// args carry the mail inline. Keep draining them after an upgrade.
		$mail = ( isset( $args['mail'] ) && is_array( $args['mail'] ) ) ? $args['mail'] : null;
		if ( null === $mail ) {
			return;
		}

		self::deliver( $mail, $audit, $attempt );
	}

	/**
	 * Sends one email; on failure, reschedules a backoff retry (up to
	 * MAX_ATTEMPTS) and writes the audit row only at the final outcome.
	 *
	 * @param array{to:string,subject:string,message:string,headers:array<int,string>} $mail
	 * @param array<string,mixed> $audit
	 */
	private static function deliver( array $mail, array $audit, int $attempt, ?string $payload_key = null ): bool {
		$to          = (string) ( $mail['to'] ?? '' );
		$subject     = (string) ( $mail['subject'] ?? '' );
		$message     = (string) ( $mail['message'] ?? '' );
		$headers     = ( isset( $mail['headers'] ) && is_array( $mail['headers'] ) ) ? $mail['headers'] : [];
		$attachments = ( isset( $mail['attachments'] ) && is_array( $mail['attachments'] ) ) ? $mail['attachments'] : [];

		if ( '' === $to || ! is_email( $to ) ) {
			return false;
		}

		// In-memory attachments are materialised to real temp files HERE, at
		// delivery time, and passed to wp_mail() as filesystem PATHS.
		//
		// ⚠️ DO NOT "optimise" this back to a phpmailer_init +
		// addStringAttachment callback. That produces a PHPMailer attachment
		// tuple with isStringAttachment=true and the CONTENT at index 0, and
		// SMTP-replacement plugins re-add attachments from getAttachments()
		// without checking that flag. FluentSMTP 2.2.95 is the proven case:
		// its SMTP handler calls addAttachment($a[0], $a[7]) — passing the
		// content as a filename — so PHPMailer throws "Could not access file"
		// and THE ENTIRE SEND FAILS (422), while its eleven API handlers guard
		// with is_file($a[0]) and SILENTLY DROP the attachment instead. It
		// fails asymmetrically: sibling emails with no attachment keep sending,
		// so nobody notices. That cost a live studio a booking confirmation.
		//
		// Materialising at DELIVERY time (not at queue time) is what makes
		// paths safe here: the content still travels inside the persisted
		// payload row, so a deferred or backoff-retried send rebuilds its own
		// file and can never inherit a dangling path. The file lives only for
		// the duration of one wp_mail() call.
		$tmp_paths   = [];
		$attach_args = [];
		if ( [] !== $attachments ) {
			foreach ( $attachments as $attachment ) {
				$content = (string) ( $attachment['content'] ?? '' );
				if ( '' === $content ) {
					continue;
				}

				$filename = (string) ( $attachment['filename'] ?? '' );
				if ( '' === $filename ) {
					$filename = 'attachment';
				}

				// tempnam( get_temp_dir(), … ) — NOT wp_tempnam(), which lives in
				// wp-admin/includes/file.php and is therefore UNDEFINED on the
				// front end and in cron. Confirmation mail is sent from a public
				// REST request, so calling it there would fatal on exactly the
				// path this code exists to protect. get_temp_dir() is core
				// (wp-includes/functions.php) and always loaded; it is what
				// wp_tempnam() itself resolves the directory with.
				$path = tempnam( get_temp_dir(), 'gg-mail-' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_tempnam

				// The temp file must keep the real EXTENSION. wp_mail() calls
				// addAttachment( $path, $name ) with no explicit $type, and
				// PHPMailer then derives the MIME type via filenameToType() from
				// the PATH — not from the display name. An extensionless temp
				// file would ship every invite as application/octet-stream, and
				// mail clients stop offering "add to calendar" for it.
				//
				// Only extensions on the safelist may name the temp file. The
				// attachment array is built by EmailNotification subclasses, so
				// a code-like extension (.php, .phtml…) must never reach disk —
				// anything not safelisted falls back to the extensionless temp
				// name (the attachment still sends, as octet-stream).
				if ( $path ) {
					$ext = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
					if ( in_array( $ext, self::ATTACHMENT_EXTENSION_SAFELIST, true ) && rename( $path, $path . '.' . $ext ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.WP.AlternativeFunctions.file_system_operations_rename -- renames our own tempnam() file to a safelisted extension so PHPMailer MIME-types the attachment; WP_Filesystem is for user-content writes, not one-request temp files.
						$path .= '.' . $ext;
					}
				}
				if ( ! $path || false === file_put_contents( $path, $content ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
					// A malformed attachment must never block the email itself.
					if ( $path ) {
						$tmp_paths[] = $path;
					}
					continue;
				}

				$tmp_paths[] = $path;

				// wp_mail() uses a STRING key as the display filename
				// (wp-includes/pluggable.php), so the recipient still sees
				// "booking.ics" and not the temp file's random name. Keys are
				// unique per array, so a repeated filename gets a suffix
				// rather than silently overwriting the earlier attachment.
				$label = $filename;
				if ( isset( $attach_args[ $label ] ) ) {
					$stem = pathinfo( $filename, PATHINFO_FILENAME );
					$ext  = pathinfo( $filename, PATHINFO_EXTENSION );
					$n    = 2;
					do {
						$label = '' !== $ext ? $stem . '-' . $n . '.' . $ext : $stem . '-' . $n;
						++$n;
					} while ( isset( $attach_args[ $label ] ) );
				}
				$attach_args[ $label ] = $path;
			}
		}

		$error = null;
		try {
			$ok = wp_mail( $to, $subject, $message, $headers, $attach_args );
		} catch ( \Throwable $e ) {
			$ok    = false;
			$error = $e->getMessage();
		} finally {
			foreach ( $tmp_paths as $tmp_path ) {
				if ( is_file( $tmp_path ) ) {
					wp_delete_file( $tmp_path );
				}
			}
		}
		if ( ! $ok && null === $error ) {
			$error = 'wp_mail() returned false';
		}

		if ( $ok ) {
			// Final outcome — the stash has done its job.
			if ( null !== $payload_key ) {
				self::forget( $payload_key );
			}
			self::write_log( $to, $audit, true, null );
			return true;
		}

		// Failed — retry with backoff if attempts remain. The retry reuses this
		// send's stash rather than writing another copy of the same email.
		if ( $attempt < self::MAX_ATTEMPTS ) {
			$delay = self::backoff_seconds( $attempt );
			if ( self::enqueue( time() + $delay, $mail, $audit, $attempt + 1, $payload_key ) ) {
				Logger::warning(
					'MailThrottle: send failed, retry scheduled.',
					[ 'to' => $to, 'attempt' => $attempt, 'retry_in_s' => $delay, 'error' => $error ]
				);
				return true; // accepted onto the retry queue
			}
			// Could not queue the retry — fall through and record it as final
			// rather than reporting success for a send that will never happen.
		}

		// No retries left — record the final failure.
		if ( null !== $payload_key ) {
			self::forget( $payload_key );
		}
		self::write_log( $to, $audit, false, $error );
		Logger::error(
			'MailThrottle: send failed permanently.',
			[ 'to' => $to, 'attempts' => $attempt, 'error' => $error ]
		);
		return false;
	}

	/**
	 * Once-daily sweep for payload rows whose action never ran (a hard fatal
	 * mid-delivery, or an action deleted out from under us). Without this they
	 * would accumulate in wp_options forever.
	 *
	 * Guarded by a timestamp option so it costs one autoloaded read per request
	 * and one DB sweep per day.
	 */
	private static function maybe_purge_stale_payloads(): void {
		global $wpdb;

		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return;
		}

		$now  = time();
		$last = (int) get_option( self::OPTION_LAST_PURGE, 0 );
		if ( $now - $last < self::PAYLOAD_TTL ) {
			return;
		}
		update_option( self::OPTION_LAST_PURGE, $now, false );

		$cutoff = $now - self::PAYLOAD_TTL;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( self::PAYLOAD_OPTION_PREFIX ) . '%'
			)
		);

		$purged = 0;
		foreach ( (array) $names as $name ) {
			$row = get_option( $name, null );
			// Only drop rows we can positively date as expired. An unreadable or
			// undated row is left alone rather than guessed at.
			if ( is_array( $row ) && isset( $row['created'] ) && (int) $row['created'] < $cutoff ) {
				delete_option( $name );
				++$purged;
			}
		}

		if ( $purged > 0 ) {
			Logger::warning( 'MailThrottle: purged orphaned mail payloads.', [ 'count' => $purged ] );
		}
	}

	/**
	 * Reserves the next send slot and advances the cursor (leaky bucket).
	 *
	 * Note: the read-modify-write on the option is not atomic across truly
	 * simultaneous requests; for the small-studio volumes GG targets that is an
	 * acceptable approximation (worst case two sends share a slot). A high-volume
	 * install can lower the rate to widen the margin.
	 */
	private static function reserve_slot( int $now, int $interval ): int {
		$next = (int) get_option( self::OPTION_NEXT_SLOT, 0 );
		$slot = max( $now, $next );
		update_option( self::OPTION_NEXT_SLOT, $slot + $interval, false );
		return $slot;
	}

	/** Seconds between sends; 0 disables throttling entirely. */
	private static function interval_seconds(): int {
		$rate = (int) SettingsManager::get( 'notifications.mail_rate_per_minute', 0 );

		if ( $rate <= 0 ) {
			/**
			 * Filters the outbound mail rate (emails per minute) when no
			 * `notifications.mail_rate_per_minute` setting is configured.
			 *
			 * @param int $rate Emails per minute. <= 0 disables throttling.
			 */
			$rate = (int) apply_filters( 'gather_grove_mail_rate_per_minute', self::DEFAULT_RATE_PER_MIN );
		}

		if ( $rate <= 0 ) {
			return 0;
		}

		return max( 1, (int) ceil( 60 / $rate ) );
	}

	private static function backoff_seconds( int $attempt ): int {
		$schedule = [ 1 => 30, 2 => 120, 3 => 600 ];
		return $schedule[ $attempt ] ?? 600;
	}

	/**
	 * Writes one gg_notifications_log row (mirrors EmailNotification::write_log,
	 * but sourced from the scalar $audit array so it works from the queue worker,
	 * which has no notification object). `sent_at` uses the column default.
	 *
	 * @param array<string,mixed> $audit
	 */
	private static function write_log( string $to_email, array $audit, bool $success, ?string $error_message ): void {
		global $wpdb;

		$data    = [ 'recipient_email' => $to_email ];
		$formats = [ '%s' ];

		if ( isset( $audit['recipient_user_id'] ) && null !== $audit['recipient_user_id'] ) {
			$data['recipient_user_id'] = (int) $audit['recipient_user_id'];
			$formats[]                 = '%d';
		}

		$data['notification_type'] = (string) ( $audit['notification_type'] ?? 'email' );
		$formats[]                 = '%s';

		if ( ! empty( $audit['related_id'] ) ) {
			$data['related_id'] = (int) $audit['related_id'];
			$formats[]          = '%d';
		}

		if ( ! empty( $audit['related_type'] ) ) {
			$data['related_type'] = (string) $audit['related_type'];
			$formats[]            = '%s';
		}

		$data['channel'] = 'email';
		$formats[]       = '%s';

		$data['status'] = $success ? 'sent' : 'failed';
		$formats[]      = '%s';

		if ( null !== $error_message ) {
			$data['error_message'] = $error_message;
			$formats[]             = '%s';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert( DbTables::notifications_log(), $data, $formats );
	}
}
