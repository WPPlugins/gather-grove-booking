<?php
/**
 * Clients are told about everything that changes on their account (rule 187).
 *
 * Rob, 2026-10-05: "Clients are emailed about everything on their account."
 * Before this, a late cancel (the client's own, or staff marking it on a
 * roster), a refund from the admin Refund buttons, studio credit or pack
 * sessions changed by the front desk, an invoice the studio voided — none of
 * them told the client, or told them in a bare unbranded wp_mail() that no
 * screen listed. This class is the ONE place that decides what each of those
 * sounds like in an inbox; `Notifications\AccountUpdateEmail` renders it.
 *
 * Rules every notice follows:
 *   - **One action, one email** (rule 157). Each notice is sent by the code
 *     path that performs the staff action — never from a low-level service
 *     (BalanceService::credit(), InvoiceService::mark_void()) that other
 *     flows also call, so a refund that credits a balance does not also send
 *     a "credit added" email, and a cancel that voids its invoice sends only
 *     its cancellation email.
 *   - **Transactional.** Never marketing: no unsubscribe, no tracking, sent
 *     to people who opted out of news.
 *   - **Switchable by the studio** (`notifications.{id}`, default on —
 *     Settings → Notifications, or Pulse → Messages); the client's own
 *     Email / In-account choices (ClientChannels, rule 188) apply through
 *     the send seam. Staff may silence one correction ("Don't email the
 *     client" — {@see staff_silenced()}).
 *   - **Registered** in MessageHandshake::transactional() / MessageCatalog,
 *     so each kind is listed in Pulse → Messages and logged.
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Notifications\AccountUpdateEmail;
use GatherGrove\Booking\Utilities\CurrencyHelper;
use GatherGrove\Booking\Utilities\DateTimeHelper;

final class AccountNotice {

	public const LATE_CANCELLED       = 'booking_late_cancelled';
	public const REFUND               = 'refund_issued';
	public const CREDIT               = 'credit_adjusted';
	public const SESSIONS             = 'sessions_adjusted';
	public const INVOICE_VOIDED       = 'invoice_voided';
	public const MEMBERSHIP_CANCELLED = 'membership_cancelled';
	public const EMAIL_CHANGED        = 'email_changed';

	/**
	 * The most recent notice built in this request — {id, client_id, summary,
	 * sent} — for tests and for callers that report what the client was told.
	 *
	 * @var array<string, mixed>|null
	 */
	public static ?array $last = null;

	/**
	 * Things another email already told the client about in this request
	 * ("invoice:12" when SeatsReleasedEmail covered a voided seats invoice).
	 *
	 * @var array<string, true>
	 */
	private static array $covered = array();

	private function __construct() {
	}

	/**
	 * The switchable account updates, id → the label beside its checkbox.
	 *
	 * @return array<string, string>
	 */
	public static function switch_labels(): array {
		return array(
			self::LATE_CANCELLED => __( 'A booking is cancelled late — by the client, or marked Late Cancel by staff (says what happens to the payment)', 'gather-grove-booking' ),
			self::REFUND         => __( 'Staff refund a booking, pack, membership charge or invoice (also refunds made in the Stripe dashboard)', 'gather-grove-booking' ),
			self::CREDIT         => __( 'Staff add or remove studio credit', 'gather-grove-booking' ),
			self::SESSIONS       => __( 'Staff add or remove class-pack sessions, close a pack, or grant class credits', 'gather-grove-booking' ),
			self::INVOICE_VOIDED => __( 'Staff void an invoice', 'gather-grove-booking' ),
		);
	}

	/** Whether the studio sends this account update (`notifications.{id}`, default on). */
	public static function enabled( string $id ): bool {
		if ( ! array_key_exists( $id, self::switch_labels() ) ) {
			return true;
		}
		return '0' !== (string) SettingsManager::get( 'notifications.' . $id, '1' );
	}

	/**
	 * Whether the client's own preferences allow the EMAIL (rule 188 —
	 * ClientChannels decides; a pre-1.234 `{ id: false }` still reads as
	 * "email off"). Kept for callers that only ask about email; the send
	 * itself goes through the EmailNotification seam, which asks both
	 * channels.
	 */
	public static function client_allows( int $client_id, string $id ): bool {
		return ClientChannels::allows( $client_id, $id, ClientChannels::EMAIL );
	}

	/**
	 * Staff ticked "Don't email the client" for this correction (rule 188):
	 * no email AND no In-account row. Logged — one `skipped` audit row in
	 * gg_notifications_log (reason `staff_chose_silent`, who chose it) —
	 * so the account history still shows the client was not told.
	 */
	public static function staff_silenced( string $id, int $client_id, int $related_id = 0, string $related_type = '' ): void {
		global $wpdb;

		self::$last = array(
			'id'        => $id,
			'client_id' => $client_id,
			'summary'   => array(),
			'sent'      => false,
			'silenced'  => true,
		);

		$row   = $client_id > 0
			? $wpdb->get_row( $wpdb->prepare( 'SELECT user_id, email FROM %i WHERE id = %d', DbTables::clients(), $client_id ) )
			: null;
		$staff = get_current_user_id();
		$data  = array(
			'recipient_email'   => (string) ( $row->email ?? '' ),
			'notification_type' => $id,
			'channel'           => ClientChannels::EMAIL,
			'status'            => 'skipped',
			'error_message'     => 'staff_chose_silent' . ( $staff > 0 ? ':user_' . $staff : '' ),
		);
		$formats = array( '%s', '%s', '%s', '%s', '%s' );
		if ( ! empty( $row->user_id ) ) {
			$data['recipient_user_id'] = (int) $row->user_id;
			$formats[]                 = '%d';
		}
		if ( $related_id > 0 ) {
			$data['related_id'] = $related_id;
			$formats[]          = '%d';
		}
		if ( '' !== $related_type ) {
			$data['related_type'] = $related_type;
			$formats[]            = '%s';
		}
		$wpdb->insert( DbTables::notifications_log(), $data, $formats );

		// Rule 189: both channels, one send, in the suite's message log.
		$reason = (string) $data['error_message'];
		\GatherGrove\Booking\Automations\MessageHandshake::report_skipped_for_client(
			$id,
			$client_id,
			array(
				ClientChannels::EMAIL => $reason,
				ClientChannels::INBOX => $reason,
			),
			$related_id > 0 && '' !== $related_type ? $related_type . ':' . $related_id : ''
		);

		\GatherGrove\Booking\Utilities\Logger::info(
			'AccountNotice: staff chose not to notify the client',
			array(
				'id'        => $id,
				'client_id' => $client_id,
				'staff'     => $staff,
			)
		);
	}

	/**
	 * Whether a staff request asked for silence — the "Don't email the
	 * client" checkbox (`quiet=1`). Only staff who may make the change can
	 * reach the handlers that read it.
	 *
	 * @param array<string, mixed> $request Usually $_POST.
	 */
	public static function quiet_requested( array $request ): bool {
		$raw = isset( $request['quiet'] ) ? sanitize_text_field( wp_unslash( (string) $request['quiet'] ) ) : '';
		return in_array( strtolower( $raw ), array( '1', 'true', 'yes', 'on' ), true );
	}

	/** Another email in this request already told the client about `$type:$id`. */
	public static function mark_covered( string $type, int $id ): void {
		self::$covered[ $type . ':' . $id ] = true;
	}

	public static function is_covered( string $type, int $id ): bool {
		return isset( self::$covered[ $type . ':' . $id ] );
	}

	/** Test seam: forget what this request built and covered. */
	public static function reset_for_tests(): void {
		self::$last    = null;
		self::$covered = array();
	}

	/**
	 * Sends one account update. False when the studio switched it off, the
	 * client's prefs say no, there is no address, or the send failed.
	 *
	 * @param array<string, mixed> $summary See AccountUpdateEmail.
	 */
	public static function send( string $id, int $client_id, array $summary ): bool {
		self::$last = array(
			'id'        => $id,
			'client_id' => $client_id,
			'summary'   => $summary,
			'sent'      => false,
		);

		// The studio's switch here; the client's channels (Email and
		// In-account, rule 188) are decided by the EmailNotification seam.
		// A staff "Don't email the client" never reaches this method — the
		// handler calls staff_silenced() instead.
		if ( ! self::enabled( $id ) ) {
			return false;
		}

		$email = new AccountUpdateEmail( $id, $client_id, $summary );
		if ( '' === $email->get_recipient() ) {
			return false;
		}

		$sent                   = $email->send();
		self::$last['sent']     = $sent;
		self::$last['channels'] = $email->last_channels();
		return $sent;
	}

	// ── The notices ──────────────────────────────────────────────────────────

	/**
	 * A late cancel — the client's own, or staff marking it (rule 156 + 187).
	 * One email for the booking; seats cascaded with it are covered by it.
	 *
	 * @param array<string, mixed> $outcome BookingService::late_outcome() — by_staff, money
	 *                                      (terms|none|full), fee_percent, card_amount,
	 *                                      credit_amount, pack_returned, pack_used,
	 *                                      session_credit_returned, session_credit_used,
	 *                                      refund_failed, invoice_due, paid_amount.
	 */
	public static function late_cancelled( int $booking_id, array $outcome ): bool {
		$ctx = self::booking_context( $booking_id );
		if ( null === $ctx ) {
			return false;
		}

		$money    = (string) ( $outcome['money'] ?? LateCancelMoney::TERMS );
		$by_staff = ! empty( $outcome['by_staff'] );
		$card     = round( (float) ( $outcome['card_amount'] ?? 0 ), 2 );
		$credit   = round( (float) ( $outcome['credit_amount'] ?? 0 ), 2 );
		$fee      = (int) ( $outcome['fee_percent'] ?? 0 );

		$intro = $by_staff
			? sprintf(
				/* translators: 1: class name, 2: date, 3: time */
				__( 'the studio marked your booking for %1$s on %2$s at %3$s as a late cancel.', 'gather-grove-booking' ),
				$ctx['class_name'],
				$ctx['date'],
				$ctx['time']
			)
			: sprintf(
				/* translators: 1: class name, 2: date, 3: time */
				__( 'your booking for %1$s on %2$s at %3$s was cancelled inside the cancellation window, so it counts as a late cancel.', 'gather-grove-booking' ),
				$ctx['class_name'],
				$ctx['date'],
				$ctx['time']
			);

		$rows   = array(
			array( __( 'Class', 'gather-grove-booking' ), $ctx['class_name'] ),
			array( __( 'When', 'gather-grove-booking' ), trim( $ctx['date'] . ' · ' . $ctx['time'], ' ·' ) ),
		);
		$rows   = array_merge( $rows, self::money_rows( $card, $credit ) );
		$moved  = $card > 0 || $credit > 0;
		$failed = ! empty( $outcome['refund_failed'] );

		if ( ! $moved && ! $failed && (float) ( $outcome['paid_amount'] ?? 0 ) > 0 ) {
			$rows[] = array( __( 'Money back', 'gather-grove-booking' ), __( 'Nothing — a late cancel is not refunded', 'gather-grove-booking' ) );
		}
		if ( $moved && LateCancelMoney::TERMS === $money && $fee > 0 ) {
			$rows[] = array(
				__( 'Late-cancel fee', 'gather-grove-booking' ),
				sprintf(
					/* translators: %d: late-cancel fee percent */
					__( '%d%% of the payment was kept', 'gather-grove-booking' ),
					$fee
				),
			);
		}
		if ( ! empty( $outcome['pack_returned'] ) ) {
			$rows[] = array( __( 'Class pack', 'gather-grove-booking' ), __( 'Your session is back in your pack', 'gather-grove-booking' ) );
		} elseif ( ! empty( $outcome['pack_used'] ) ) {
			$rows[] = array( __( 'Class pack', 'gather-grove-booking' ), __( 'The session was used', 'gather-grove-booking' ) );
		}
		if ( ! empty( $outcome['session_credit_returned'] ) ) {
			$rows[] = array( __( 'Class credit', 'gather-grove-booking' ), __( 'Your credit is back on your account', 'gather-grove-booking' ) );
		} elseif ( ! empty( $outcome['session_credit_used'] ) ) {
			$rows[] = array( __( 'Class credit', 'gather-grove-booking' ), __( 'The credit was used', 'gather-grove-booking' ) );
		}
		if ( ! empty( $outcome['invoice_due'] ) ) {
			$rows[] = array( __( 'Invoice', 'gather-grove-booking' ), __( 'Still due — a late cancel keeps the charge', 'gather-grove-booking' ) );
		}

		$note = '';
		if ( $failed ) {
			$note = __( 'We could not return your payment automatically — the studio will refund it by hand.', 'gather-grove-booking' );
		} elseif ( LateCancelMoney::FULL === $money ) {
			$note = __( 'The studio refunded this booking in full as a courtesy.', 'gather-grove-booking' );
		}

		return self::send(
			self::LATE_CANCELLED,
			$ctx['client_id'],
			array(
				'subject'      => sprintf(
					/* translators: 1: class name, 2: date */
					__( 'Late cancel — %1$s on %2$s', 'gather-grove-booking' ),
					$ctx['class_name'],
					$ctx['date']
				),
				'heading'      => __( 'Your booking was cancelled late', 'gather-grove-booking' ),
				'intro'        => $intro,
				'rows'         => $rows,
				'note'         => $note,
				'related_type' => 'booking',
				'related_id'   => $booking_id,
				'class_id'     => $ctx['class_id'],
				'to_email'     => $ctx['guest_email'],
			)
		);
	}

	/**
	 * Staff refunded something — a booking (the admin Refund button), a pack
	 * purchase, a membership charge — or a refund was made in the Stripe
	 * dashboard.
	 *
	 * @param array<string, mixed> $what {for: what was refunded (e.g. "Clay — Oct 8"),
	 *                                    card: float, credit: float, sessions: int,
	 *                                    seat_released: bool, related_type, related_id,
	 *                                    class_id, to_email}.
	 */
	public static function refund_issued( int $client_id, array $what ): bool {
		$card     = round( (float) ( $what['card'] ?? 0 ), 2 );
		$credit   = round( (float) ( $what['credit'] ?? 0 ), 2 );
		$sessions = (int) ( $what['sessions'] ?? 0 );
		if ( $card <= 0 && $credit <= 0 && $sessions <= 0 ) {
			return false;
		}
		$for = (string) ( $what['for'] ?? '' );

		$rows = array();
		if ( '' !== $for ) {
			$rows[] = array( __( 'For', 'gather-grove-booking' ), $for );
		}
		$rows = array_merge( $rows, self::money_rows( $card, $credit ) );
		if ( $sessions > 0 ) {
			$rows[] = array(
				__( 'Class pack', 'gather-grove-booking' ),
				sprintf(
					/* translators: %d: number of sessions */
					_n( '%d session returned to your pack', '%d sessions returned to your pack', $sessions, 'gather-grove-booking' ),
					$sessions
				),
			);
		}
		if ( ! empty( $what['seat_released'] ) ) {
			$rows[] = array( __( 'Your booking', 'gather-grove-booking' ), __( 'Cancelled — your seat was released', 'gather-grove-booking' ) );
		}

		return self::send(
			self::REFUND,
			$client_id,
			array(
				'subject'      => '' !== $for
					? sprintf(
						/* translators: %s: what was refunded */
						__( 'Your refund for %s', 'gather-grove-booking' ),
						$for
					)
					: __( 'Your refund', 'gather-grove-booking' ),
				'heading'      => __( 'Your refund is on its way', 'gather-grove-booking' ),
				'intro'        => '' !== $for
					? sprintf(
						/* translators: %s: what was refunded */
						__( 'the studio has refunded %s.', 'gather-grove-booking' ),
						$for
					)
					: __( 'the studio has issued you a refund.', 'gather-grove-booking' ),
				'rows'         => $rows,
				'related_type' => (string) ( $what['related_type'] ?? 'client' ),
				'related_id'   => (int) ( $what['related_id'] ?? $client_id ),
				'class_id'     => (int) ( $what['class_id'] ?? 0 ),
				'to_email'     => (string) ( $what['to_email'] ?? '' ),
			)
		);
	}

	/**
	 * Staff added or removed studio credit (Clients → Adjust balance).
	 *
	 * @param string $direction 'credit' | 'debit'.
	 * @param float  $balance   The balance after the change.
	 */
	public static function credit_adjusted( int $client_id, string $direction, float $amount, float $balance, string $reason = '' ): bool {
		if ( $amount <= 0 ) {
			return false;
		}
		$amount_s = self::money( $amount );
		$added    = 'credit' === $direction;

		$rows = array(
			array( $added ? __( 'Added', 'gather-grove-booking' ) : __( 'Removed', 'gather-grove-booking' ), $amount_s ),
			array( __( 'Your studio credit now', 'gather-grove-booking' ), self::money( $balance ) ),
		);
		if ( '' !== trim( $reason ) ) {
			$rows[] = array( __( 'Reason', 'gather-grove-booking' ), $reason );
		}

		return self::send(
			self::CREDIT,
			$client_id,
			array(
				'subject'      => $added
					? sprintf(
						/* translators: %s: amount */
						__( '%s studio credit added to your account', 'gather-grove-booking' ),
						$amount_s
					)
					: sprintf(
						/* translators: %s: amount */
						__( '%s studio credit taken from your account', 'gather-grove-booking' ),
						$amount_s
					),
				'heading'      => __( 'Your studio credit changed', 'gather-grove-booking' ),
				'intro'        => $added
					? sprintf(
						/* translators: %s: amount */
						__( 'the studio added %s to your studio credit. It applies automatically when you book.', 'gather-grove-booking' ),
						$amount_s
					)
					: sprintf(
						/* translators: %s: amount */
						__( 'the studio took %s from your studio credit.', 'gather-grove-booking' ),
						$amount_s
					),
				'rows'         => $rows,
				'related_type' => 'client',
				'related_id'   => $client_id,
			)
		);
	}

	/**
	 * Staff changed a client's sessions: a pack adjusted (adjust_sessions),
	 * a pack closed early, or class credits granted.
	 *
	 * @param string               $kind 'adjusted' | 'expired' | 'granted'.
	 * @param array<string, mixed> $args adjusted: {name, delta, after, reason, related_id};
	 *                                   expired: {name, left, related_id};
	 *                                   granted: {name (class type), count, expires (Y-m-d|''), related_id}.
	 */
	public static function sessions_adjusted( int $client_id, string $kind, array $args ): bool {
		$name = (string) ( $args['name'] ?? '' );
		$rows = array();

		if ( 'expired' === $kind ) {
			$left    = isset( $args['left'] ) && null !== $args['left'] ? (int) $args['left'] : null;
			$subject = sprintf(
				/* translators: %s: pack or membership name */
				__( 'Your %s was closed', 'gather-grove-booking' ),
				$name
			);
			$intro = sprintf(
				/* translators: %s: pack or membership name */
				__( 'the studio closed your %s, so it can no longer be used to book.', 'gather-grove-booking' ),
				$name
			);
			if ( null !== $left && $left > 0 ) {
				$rows[] = array( __( 'Sessions left unused', 'gather-grove-booking' ), (string) $left );
			}
		} elseif ( 'granted' === $kind ) {
			$count   = max( 1, (int) ( $args['count'] ?? 1 ) );
			$subject = sprintf(
				/* translators: %d: number of credits */
				_n( '%d class credit added to your account', '%d class credits added to your account', $count, 'gather-grove-booking' ),
				$count
			);
			$intro = sprintf(
				/* translators: 1: number of credits, 2: class type */
				_n( 'the studio added %1$d class credit for %2$s to your account.', 'the studio added %1$d class credits for %2$s to your account.', $count, 'gather-grove-booking' ),
				$count,
				$name
			);
			$rows[]  = array( __( 'Good for', 'gather-grove-booking' ), $name );
			$expires = (string) ( $args['expires'] ?? '' );
			if ( '' !== $expires ) {
				$rows[] = array( __( 'Use by', 'gather-grove-booking' ), self::date( $expires . ' 12:00:00' ) );
			}
		} else {
			$delta   = (int) ( $args['delta'] ?? 0 );
			$abs     = abs( $delta );
			$subject = sprintf(
				/* translators: %s: pack or membership name */
				__( 'Your %s sessions were updated', 'gather-grove-booking' ),
				$name
			);
			$intro = $delta > 0
				? sprintf(
					/* translators: 1: number of sessions, 2: pack name */
					_n( 'the studio added %1$d session to your %2$s.', 'the studio added %1$d sessions to your %2$s.', $abs, 'gather-grove-booking' ),
					$abs,
					$name
				)
				: sprintf(
					/* translators: 1: number of sessions, 2: pack name */
					_n( 'the studio removed %1$d session from your %2$s.', 'the studio removed %1$d sessions from your %2$s.', $abs, 'gather-grove-booking' ),
					$abs,
					$name
				);
			$rows[] = array( __( 'Sessions left', 'gather-grove-booking' ), (string) (int) ( $args['after'] ?? 0 ) );
			$reason = trim( (string) ( $args['reason'] ?? '' ) );
			if ( '' !== $reason ) {
				$rows[] = array( __( 'Reason', 'gather-grove-booking' ), $reason );
			}
		}

		return self::send(
			self::SESSIONS,
			$client_id,
			array(
				'subject'      => $subject,
				'heading'      => __( 'Your sessions changed', 'gather-grove-booking' ),
				'intro'        => $intro,
				'rows'         => $rows,
				'related_type' => 'granted' === $kind ? 'session_credit' : 'client_package',
				'related_id'   => (int) ( $args['related_id'] ?? 0 ),
			)
		);
	}

	/**
	 * Staff voided an invoice (Invoices → Void). Not sent when another email
	 * in the same request already told the client (an added-seats invoice
	 * whose seats were released: SeatsReleasedEmail).
	 */
	public static function invoice_voided( int $invoice_id ): bool {
		if ( self::is_covered( 'invoice', $invoice_id ) ) {
			return false;
		}
		$invoice = \GatherGrove\Booking\Models\Invoice::find( $invoice_id );
		if ( null === $invoice ) {
			return false;
		}

		$user_id   = (int) ( $invoice->gg_invoice_client_id ?? 0 );
		$client_id = $user_id > 0 ? (int) ClientService::get_or_create( $user_id ) : 0;
		$number    = (string) ( $invoice->gg_invoice_number ?? '' );
		$rows      = array(
			array( __( 'Invoice', 'gather-grove-booking' ), $number ),
			array( __( 'Amount', 'gather-grove-booking' ), self::money( (float) ( $invoice->gg_invoice_amount ?? 0 ) ) ),
		);
		$desc      = trim( wp_strip_all_tags( (string) ( $invoice->post_content ?? '' ) ) );
		if ( '' !== $desc ) {
			$rows[] = array( __( 'For', 'gather-grove-booking' ), $desc );
		}

		return self::send(
			self::INVOICE_VOIDED,
			$client_id,
			array(
				'subject'      => sprintf(
					/* translators: %s: invoice number */
					__( 'Invoice %s was voided', 'gather-grove-booking' ),
					$number
				),
				'heading'      => __( 'Nothing to pay on this invoice', 'gather-grove-booking' ),
				'intro'        => sprintf(
					/* translators: %s: invoice number */
					__( 'the studio voided invoice %s, so there is nothing to pay on it. Its payment link no longer works.', 'gather-grove-booking' ),
					$number
				),
				'rows'         => $rows,
				'related_type' => 'invoice',
				'related_id'   => $invoice_id,
				'to_user_id'   => $user_id,
			)
		);
	}

	/**
	 * A membership was cancelled (`gather_grove_membership_cancelled`) —
	 * before 1.232 an unbranded plain-text email no screen listed.
	 */
	public static function membership_cancelled( int $client_package_id, int $user_id ): bool {
		global $wpdb;

		$cp = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT cp.id, cp.client_id, p.post_title AS package_name
				 FROM %i cp
				 INNER JOIN {$wpdb->posts} p ON cp.package_id = p.ID
				 WHERE cp.id = %d",
				DbTables::client_packages(),
				$client_package_id
			)
		);
		if ( ! $cp ) {
			return false;
		}
		$name = html_entity_decode( (string) $cp->package_name, ENT_QUOTES );

		return self::send(
			self::MEMBERSHIP_CANCELLED,
			(int) $cp->client_id,
			array(
				'subject'      => sprintf(
					/* translators: %s: membership name */
					__( 'Your %s membership has been cancelled', 'gather-grove-booking' ),
					$name
				),
				'heading'      => __( 'Your membership has been cancelled', 'gather-grove-booking' ),
				'intro'        => sprintf(
					/* translators: %s: membership name */
					__( 'your %s membership has been cancelled.', 'gather-grove-booking' ),
					$name
				),
				'rows'         => array(),
				'related_type' => 'client_package',
				'related_id'   => $client_package_id,
				'to_user_id'   => $user_id,
			)
		);
	}

	/**
	 * Staff changed the client's email (Front Desk, DeskClientEdit). Sent to
	 * the OLD address — the one that has been receiving password resets —
	 * so a change the client did not ask for is seen by the person who owns
	 * the account. Always sent: it is a security notice, never switchable.
	 */
	public static function email_changed( int $client_id, string $old_email, string $new_email, int $staff_id ): bool {
		$staff = $staff_id > 0 ? get_userdata( $staff_id ) : false;
		$rows  = array(
			array( __( 'New email address', 'gather-grove-booking' ), '' !== $new_email ? $new_email : __( '(none)', 'gather-grove-booking' ) ),
		);
		if ( $staff instanceof \WP_User ) {
			$rows[] = array( __( 'Changed by', 'gather-grove-booking' ), (string) $staff->display_name );
		}

		$told_old = self::send(
			self::EMAIL_CHANGED,
			$client_id,
			array(
				'subject'      => __( 'The studio updated your email address', 'gather-grove-booking' ),
				'heading'      => __( 'Your email address was updated', 'gather-grove-booking' ),
				'intro'        => sprintf(
					/* translators: %s: the new email address */
					__( 'the studio updated the email address on your account to %s. From now on, sign in and reset your password with the new address. If you didn’t ask for this, please contact the studio straight away.', 'gather-grove-booking' ),
					'' !== $new_email ? $new_email : __( '(none)', 'gather-grove-booking' )
				),
				'rows'         => $rows,
				'related_type' => 'client',
				'related_id'   => $client_id,
				'to_email'     => $old_email,
			)
		);

		// The new address hears too, so a typo at the desk shows up at once
		// ("I never got it") instead of at the next password reset.
		if ( '' !== $new_email && is_email( $new_email ) ) {
			self::send(
				self::EMAIL_CHANGED,
				$client_id,
				array(
					'subject'      => __( 'This is now the email on your account', 'gather-grove-booking' ),
					'heading'      => __( 'Your email address was updated', 'gather-grove-booking' ),
					'intro'        => __( 'the studio set this address as the email on your account. Sign in and reset your password with it from now on. If this isn’t you, please let the studio know.', 'gather-grove-booking' ),
					'rows'         => $rows,
					'related_type' => 'client',
					'related_id'   => $client_id,
					'to_email'     => $new_email,
				)
			);
		}

		return $told_old;
	}

	// ── Helpers ──────────────────────────────────────────────────────────────

	/**
	 * "To your card" / "To your studio credit" rows.
	 *
	 * @return list<array{0:string, 1:string}>
	 */
	private static function money_rows( float $card, float $credit ): array {
		$rows = array();
		if ( $card > 0 ) {
			$rows[] = array(
				__( 'Refunded to your card', 'gather-grove-booking' ),
				sprintf(
					/* translators: %s: amount */
					__( '%s (it can take 5–10 business days to appear)', 'gather-grove-booking' ),
					self::money( $card )
				),
			);
		}
		if ( $credit > 0 ) {
			$rows[] = array( __( 'Returned to your studio credit', 'gather-grove-booking' ), self::money( $credit ) );
		}
		return $rows;
	}

	private static function money( float $amount ): string {
		return CurrencyHelper::format( round( $amount, 2 ), (string) SettingsManager::get( 'general.currency', 'USD' ) );
	}

	private static function date( string $utc ): string {
		try {
			return DateTimeHelper::to_local( DateTimeHelper::from_db( $utc ), DateTimeHelper::get_site_timezone() )
				->format( (string) get_option( 'date_format', 'F j, Y' ) );
		} catch ( \Throwable ) {
			return $utc;
		}
	}

	/**
	 * Who and what a booking is, for an email: client, class, local date/time.
	 *
	 * @return array{client_id:int, class_id:int, class_name:string, date:string, time:string, guest_email:string}|null
	 */
	public static function booking_context( int $booking_id ): ?array {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT b.client_id, b.guest_email, s.class_id, s.service_id, s.location_id, s.start_datetime
				 FROM %i b JOIN %i s ON s.id = b.session_id WHERE b.id = %d',
				DbTables::bookings(),
				DbTables::sessions(),
				$booking_id
			)
		);
		if ( ! $row ) {
			return null;
		}

		$post_id = (int) $row->class_id > 0 ? (int) $row->class_id : (int) ( $row->service_id ?? 0 );
		$tz      = (string) get_post_meta( (int) $row->location_id, 'gg_location_timezone', true );
		if ( '' === $tz ) {
			$tz = DateTimeHelper::get_site_timezone();
		}
		$date = (string) $row->start_datetime;
		$time = '';
		try {
			$dt   = DateTimeHelper::to_local( DateTimeHelper::from_db( (string) $row->start_datetime ), $tz );
			$date = DateTimeHelper::wp_format( $dt, (string) get_option( 'date_format', 'F j, Y' ) );
			$time = DateTimeHelper::wp_format( $dt, (string) get_option( 'time_format', 'g:i a' ) );
		} catch ( \Throwable ) {
			$time = ''; // Keep the raw date.
		}

		return array(
			'client_id'   => (int) ( $row->client_id ?? 0 ),
			'class_id'    => (int) $row->class_id,
			'class_name'  => $post_id > 0 ? html_entity_decode( (string) get_the_title( $post_id ), ENT_QUOTES ) : '',
			'date'        => $date,
			'time'        => $time,
			// A guest booking with no client account still has an address.
			'guest_email' => (int) ( $row->client_id ?? 0 ) > 0 ? '' : (string) ( $row->guest_email ?? '' ),
		);
	}
}
