<?php
/**
 * Demo Mode — the ecosystem switch for the public gathergrove.io demo and
 * for any studio that wants a safe "play with it" sandbox.
 *
 * This class is ONLY the switch. It answers one question — "are we in demo
 * mode right now?" — so every other subsystem has a single cheap predicate
 * to gate on. The behaviours that hang off it live elsewhere, each on an
 * existing Booking pattern:
 *   - Bookings created in demo mode are comp bookings (rule 52:
 *     payment_status='comp', transaction_id='comp', amount_paid=0) AND are
 *     stamped is_demo=1 so the nightly purge can reclaim them.
 *   - Payment is skipped — comp never touches Stripe.
 *   - Outbound notifications are suppressed (the NotificationSilencer
 *     pattern the Migration flow already uses).
 *   - A sample studio (6 instructors, 10 classes, a weekly schedule) is
 *     seeded from docs so the admin + frontend views are never empty.
 *
 * Two activation sources, the constant wins:
 *   1. The GATHER_GROVE_DEMO_MODE constant in wp-config.php — environment
 *      scoped, used on gathergrove.io. When defined it is authoritative
 *      (true pins demo ON, false pins it OFF), so a curious visitor can't
 *      flip it from wp-admin and a staging box can hard-disable it.
 *   2. The general.demo_mode setting (Settings → General) — the per-studio
 *      toggle, consulted only when the constant is not defined.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;

defined( 'ABSPATH' ) || exit;

final class DemoMode {

	/** wp-config.php constant that force-controls demo mode site-wide. */
	public const CONSTANT = 'GATHER_GROVE_DEMO_MODE';

	/** wp-config.php constant that enables the nightly wipe-and-reseed (Phase 4d). */
	public const RESET_CONSTANT = 'GATHER_GROVE_DEMO_RESET_NIGHTLY';

	/** SettingsManager dot-key backing the admin toggle. */
	public const SETTING_KEY = 'general.demo_mode';

	/** SettingsManager dot-key backing the nightly-cleanup admin select. */
	public const CLEANUP_SETTING_KEY = 'general.demo_nightly_cleanup';

	/**
	 * Post meta marking one offering (a ggrove_service or ggrove_class) as taking REAL
	 * bookings even while Demo Mode is on — the per-record escape hatch that
	 * lets a live offering share a site with the sandbox (Phase 2.5).
	 *
	 * Demo Mode remains the default for everything: an offering without this
	 * flag behaves exactly as it did before, so no existing demo site changes
	 * behaviour. Flagged offerings produce is_demo=0 bookings, which means real
	 * confirmations, real Zoom meetings, real activity emission, and survival
	 * of the nightly purge (which only ever reclaims is_demo=1 rows).
	 *
	 * This is an opt-OUT rather than deriving demo-ness from seed provenance
	 * on purpose. "Purge" cleanup mode explicitly supports a public playground
	 * built on the studio's OWN catalog ({@see nightly_cleanup_mode()}), where
	 * real is_demo=0 classes are supposed to take demo bookings. Deriving from
	 * provenance would silently turn those sites live — real mail to real
	 * people — on upgrade.
	 */
	public const LIVE_OFFERING_META = 'gg_is_live';

	/**
	 * Option storing the "would have been sent" mail log (Phase 4b).
	 *
	 * Runtime telemetry, not a studio setting — so it lives in a plain
	 * flag + the Upgrader migration markers), NOT SettingsManager. Shape:
	 * `{ count:int, recent: array<int,{to,subject,at}> }`. Cleared by the
	 * Demo-data purge.
	 */
	public const SUPPRESSED_MAIL_OPTION = 'gather_grove_demo_suppressed_mail';

	/** Cap on the retained recent-suppressed-mail list. */
	private const SUPPRESSED_MAIL_MAX_RECENT = 20;

	/**
	 * Is demo mode active right now?
	 *
	 * The constant, when defined, is authoritative over the stored setting
	 * so the gathergrove.io site can never be flipped off from wp-admin.
	 */
	public static function is_active(): bool {
		if ( defined( self::CONSTANT ) ) {
			return (bool) constant( self::CONSTANT );
		}

		return (bool) SettingsManager::get( self::SETTING_KEY, false );
	}

	/**
	 * True when the wp-config constant is in control (defined either way).
	 *
	 * The settings UI uses this to render the toggle disabled with a
	 * "controlled by wp-config.php" hint instead of a live checkbox, so the
	 * admin screen never lies about what's actually deciding the state.
	 */
	public static function is_constant_controlled(): bool {
		return defined( self::CONSTANT );
	}

	/**
	 * Nightly automatic-cleanup mode: 'off' | 'purge' | 'reset'.
	 *
	 * - 'off'   — no nightly job; clean up manually with the Purge button.
	 * - 'purge' — nightly purge of demo-flagged (is_demo=1) data only, NO
	 *             reseed. Keeps any curated is_demo=0 content (e.g. a bin/seed
	 *             showroom) — for a public playground built on your own catalog.
	 * - 'reset' — nightly purge THEN reseed the built-in sample studio (the
	 *             throwaway public sample demo starts fresh each morning).
	 *
	 * The GATHER_GROVE_DEMO_RESET_NIGHTLY wp-config constant, when defined, is
	 * authoritative (a locked environment can't be changed from wp-admin): the
	 * string 'purge' selects purge-only; any other truthy value means 'reset';
	 * a falsy value means 'off'. Otherwise the general.demo_nightly_cleanup
	 * setting decides. Default 'off' — a site never auto-deletes unless it opts
	 * in (the safer half of Decision 4.E preserved; purge-only never touches
	 * real is_demo=0 data, so it is safe to expose as an admin choice).
	 */
	public static function nightly_cleanup_mode(): string {
		if ( defined( self::RESET_CONSTANT ) ) {
			$c = constant( self::RESET_CONSTANT );
			if ( is_string( $c ) && 'purge' === strtolower( $c ) ) {
				return 'purge';
			}
			return $c ? 'reset' : 'off';
		}

		$mode = (string) SettingsManager::get( self::CLEANUP_SETTING_KEY, 'off' );
		return in_array( $mode, [ 'off', 'purge', 'reset' ], true ) ? $mode : 'off';
	}

	/**
	 * True when the nightly-cleanup mode is pinned by the wp-config constant, so
	 * the admin select renders disabled (mirrors {@see is_constant_controlled}).
	 */
	public static function is_nightly_cleanup_constant_controlled(): bool {
		return defined( self::RESET_CONSTANT );
	}

	/**
	 * Backwards-compatible: true only for the full wipe-AND-reseed mode.
	 */
	public static function is_nightly_reset_enabled(): bool {
		return 'reset' === self::nightly_cleanup_mode();
	}

	/**
	 * Is this offering (a ggrove_service or ggrove_class post) marked as taking real
	 * bookings? {@see LIVE_OFFERING_META}.
	 */
	public static function is_live_offering( int $post_id ): bool {
		if ( $post_id <= 0 ) {
			return false;
		}

		return (bool) get_post_meta( $post_id, self::LIVE_OFFERING_META, true );
	}

	/**
	 * Is the offering behind this session marked live?
	 *
	 * A gg_sessions row points at exactly one of a class (class_id) or a
	 * service (service_id) — appointments carry class_id=0 — so whichever is
	 * populated is the offering to ask about.
	 *
	 * Answers false for a session that cannot be resolved. That is the
	 * conservative direction: an unknown session stays on the demo path while
	 * Demo Mode is on, so the failure mode is a suppressed email rather than
	 * real mail sent from a sandbox.
	 */
	public static function is_live_session( int $session_id ): bool {
		if ( $session_id <= 0 ) {
			return false;
		}

		global $wpdb;
		$table = DbTables::sessions();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT class_id, service_id FROM %i WHERE id = %d", $table, $session_id ),
			ARRAY_A
		);

		if ( null === $row ) {
			return false;
		}

		$offering_id = (int) ( $row['service_id'] ?? 0 );
		if ( $offering_id <= 0 ) {
			$offering_id = (int) ( $row['class_id'] ?? 0 );
		}

		return self::is_live_offering( $offering_id );
	}

	/**
	 * Should a booking for this session be stamped is_demo=1?
	 *
	 * The Phase 2.5 replacement for consulting {@see is_active()} directly at
	 * write time. Demo Mode still decides the default; a live-flagged offering
	 * opts its bookings out, so a real service and the sandbox coexist on one
	 * site.
	 */
	public static function should_stamp_demo( int $session_id ): bool {
		return self::is_active() && ! self::is_live_session( $session_id );
	}

	/**
	 * Is this booking row a demo record?
	 *
	 * The shared per-record predicate behind the demo isolation in
	 * ActivityEmitter and ZoomMeetingService, which each carried their own
	 * copy before Phase 2.5.
	 *
	 * A booking that cannot be found counts as demo. Callers use this to
	 * decide whether to emit activity, create a Zoom meeting, or send mail —
	 * all things it is far better to skip for a row we cannot verify than to
	 * perform for a sandbox record.
	 */
	public static function is_demo_booking( int $booking_id ): bool {
		if ( $booking_id <= 0 ) {
			return true;
		}

		global $wpdb;
		$table = DbTables::bookings();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_var( $wpdb->prepare( "SELECT is_demo FROM %i WHERE id = %d", $table, $booking_id ) );

		return null === $row || 1 === (int) $row;
	}

	/**
	 * Whether Gather Grove should withhold this email because demo mode is on.
	 *
	 * Gate GG's OWN send paths on this — `EmailNotification::send()` (which
	 * covers all 17 transactional + 21 automation senders, plus the guest
	 * welcome / password-setup and email-verification mails) and the handful of
	 * direct `wp_mail()` call sites (NotificationService, SessionsPage,
	 * BookingsPage, InstructorSetupService). When it returns true the caller
	 * skips the send and reports success so nothing logs a spurious failure; the
	 * suppressed send is recorded for the Demo card's "N emails would have been
	 * sent" telemetry (Phase 4b).
	 *
	 * SCOPE — this is deliberately Gather Grove-only. Demo mode does NOT touch
	 * other plugins' email, contact-form notifications, WooCommerce receipts, or
	 * WordPress core's password-reset / new-user mail — those keep working, so
	 * the demo can run on a real, live site without breaking the rest of it.
	 * (Earlier builds hooked the global `pre_wp_mail` filter, which silenced the
	 * whole site's mail; that blanket was intentionally removed in favour of
	 * this per-path gate.)
	 *
	 * PER-RECORD SCOPING (Phase 2.5) — pass `booking_id` in $atts when the mail
	 * is about one specific booking. A real (is_demo=0) booking on a live
	 * offering then sends normally even while the sandbox is on, which is what
	 * lets a real service take real reservations on a demo site.
	 *
	 * Without a `booking_id` the old blanket behaviour stands: while Demo Mode
	 * is on, the mail is withheld. That is the deliberate default, because the
	 * context-free senders are broadcast-shaped — digests, session-cancelled
	 * notices, instructor setup — and sending one of those from a sandbox mails
	 * every seeded @demo.gathergrove.test address. Silence is the safe failure.
	 *
	 * @param array $atts Optional wp_mail-style args (`to`, `subject`) for the
	 *                    log, plus an optional `booking_id` for scoping.
	 */
	public static function should_block_gg_mail( array $atts = array() ): bool {
		if ( ! self::is_active() ) {
			return false;
		}

		$booking_id = (int) ( $atts['booking_id'] ?? 0 );
		if ( $booking_id > 0 && ! self::is_demo_booking( $booking_id ) ) {
			return false;
		}

		self::record_suppressed_mail( $atts );
		return true;
	}

	/**
	 * Appends a suppressed-mail entry to the telemetry log: bumps the running
	 * count and prepends a {to, subject, at} record, capped at MAX_RECENT.
	 * Public so the GG send paths gated on {@see should_block_gg_mail()} feed it.
	 */
	public static function record_suppressed_mail( array $atts ): void {
		$log    = get_option( self::SUPPRESSED_MAIL_OPTION, array() );
		$log    = is_array( $log ) ? $log : array();
		$count  = (int) ( $log['count'] ?? 0 ) + 1;
		$recent = ( isset( $log['recent'] ) && is_array( $log['recent'] ) ) ? $log['recent'] : array();

		$to = $atts['to'] ?? '';
		if ( is_array( $to ) ) {
			$to = implode( ', ', $to );
		}

		array_unshift(
			$recent,
			array(
				'to'      => sanitize_text_field( (string) $to ),
				'subject' => sanitize_text_field( (string) ( $atts['subject'] ?? '' ) ),
				'at'      => current_time( 'mysql', true ),
			)
		);

		update_option(
			self::SUPPRESSED_MAIL_OPTION,
			array(
				'count'  => $count,
				'recent' => array_slice( $recent, 0, self::SUPPRESSED_MAIL_MAX_RECENT ),
			),
			false
		);
	}

	/**
	 * Reads the suppressed-mail telemetry for the Demo card.
	 *
	 * @return array{count:int, recent:array<int, array{to:string,subject:string,at:string}>}
	 */
	public static function get_suppressed_mail(): array {
		$log = get_option( self::SUPPRESSED_MAIL_OPTION, array() );
		if ( ! is_array( $log ) ) {
			return array( 'count' => 0, 'recent' => array() );
		}
		return array(
			'count'  => (int) ( $log['count'] ?? 0 ),
			'recent' => ( isset( $log['recent'] ) && is_array( $log['recent'] ) ) ? $log['recent'] : array(),
		);
	}

	/** Clears the suppressed-mail telemetry (called by the Demo-data purge). */
	public static function clear_suppressed_mail(): void {
		delete_option( self::SUPPRESSED_MAIL_OPTION );
	}
}
