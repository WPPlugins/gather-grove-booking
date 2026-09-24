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
use GatherGrove\Booking\PostTypes\InstructorPostType;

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
	 * Post meta stamped on every record the showroom seeder plants.
	 *
	 * 🚨 **This, not `is_demo`, is the marker for "the seeder made this".**
	 * `sessions.is_demo` means "this row was created while Demo Mode was on"
	 * and is unset on seeded classes — `is_demo = 0` has never meant "real".
	 * Anything asking *"should a real member see this?"* wants this key.
	 *
	 * ⚠ It lives on the **class post**, not the session row: sessions carry no
	 * provenance flag, so a session is demo when `sessions.class_id` points at
	 * a post holding this meta. That indirection is why a caller cannot filter
	 * demo content without `class_id` in hand — see
	 * {@see \GatherGrove\Booking\PublicApi\Sessions::upcoming_on_the_calendar()}.
	 *
	 * Canonical here because three places need it and each had its own copy:
	 * `bin/seed-demo-content.php` writes it (as `GG_DEMO_POST_META`, a bin-only
	 * constant nothing else can load), `Admin\Notices\InstructorNoEmailNotice`
	 * hardcoded the string, and the Sessions facade now reads it.
	 */
	public const SEED_POST_META = '_gg_demo_seed';

	/**
	 * User meta the showroom seeder stamps on every member it plants
	 * (`bin/seed-demo-content.php` writes it as `GG_DEMO_USER_META`).
	 */
	public const SEED_USER_META = 'gg_demo_seed';

	/**
	 * Post meta Demo Mode's own {@see DemoSeeder} stamps on the sample studio's
	 * CPTs (classes, instructors, services, locations). Distinct from
	 * {@see self::SEED_POST_META}: two seeders, two markers, both fixtures.
	 */
	public const SANDBOX_POST_META = 'gg_is_demo';

	/**
	 * Option storing the "would have been sent" mail log (Phase 4b).
	 *
	 * Runtime telemetry, not a studio setting — so it lives in a plain
	 * flag + the Upgrader migration markers), NOT SettingsManager. Shape:
	 * `{ count:int, recent: array<int,{to,subject,at}> }`. Cleared by the
	 * Demo-data purge.
	 */
	public const SUPPRESSED_MAIL_OPTION = 'gather_grove_demo_suppressed_mail';

	/**
	 * Filter: the last word on whether Demo Mode withholds an email.
	 *
	 * See {@see should_block_gg_mail()} for the safety conditions on using it.
	 */
	public const FILTER_BLOCK_MAIL = 'gather_grove/booking/demo/block_mail';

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
	 * Should a purchase of this package be comped rather than charged?
	 *
	 * The package/membership counterpart to {@see should_stamp_demo()}, asking the same
	 * question about an offering rather than a session. Demo Mode decides the default; a
	 * package flagged {@see LIVE_OFFERING_META} opts back out, so a real membership keeps
	 * its real money path while the sandbox stays free.
	 *
	 * 🚨 **Why this exists.** Until 1.132.0 the package rail had no demo gate at all:
	 * `PackagesController` read `gg_package_price` and charged it, and
	 * `PackageService::purchase_membership()` built a real Stripe subscription. Classes
	 * (`should_stamp_demo()`) and appointments (`AppointmentBookingService`) were both
	 * scoped in Phase 2.5 and this one was simply missed — so a studio that connected
	 * Stripe before switching Demo Mode on could take a REAL payment for a seeded demo
	 * package. Two of three rails teaching "the sandbox never charges" while the third
	 * quietly did is the part that made it dangerous.
	 *
	 * ⚠️ Forcing the price to zero is NOT an equivalent fix on the membership path:
	 * `purchase_membership()` still requires a payment method and still creates a Stripe
	 * subscription at $0. Callers on that path must skip the charge entirely — see the
	 * comp branches in `subscribe()` / `subscribe_for()`.
	 *
	 * @param int $package_id A `ggrove_package` post id.
	 */
	public static function should_comp_package( int $package_id ): bool {
		return self::is_active() && ! self::is_live_offering( $package_id );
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
	 * DEMO FIXTURES ARE NEVER MAILED (1.173.0) — before any of the above, a
	 * recipient that IS a demo record ({@see is_demo_recipient()}: a seeded
	 * instructor's contact address or linked user, or a seeded member) is
	 * withheld unconditionally: Demo Mode on or off, `booking_id` or not, and
	 * the release filter is not consulted. The mode gate answers "is this site
	 * a sandbox right now?"; this answers "is this recipient a fixture?" — a
	 * fixture stays one after the sandbox is switched off.
	 *
	 * Why it exists: the reserved-TLD guard in {@see MailAddress} assumes
	 * fixtures carry `.test` addresses. On gathergrove.io the six seeded
	 * instructors carried a hand-entered real-looking domain that turned out to
	 * belong to a stranger, and a site-level filter had released the
	 * context-free senders on the strength of a clients-table audit — so the
	 * pre-class rosters went to that stranger's mail server daily for two
	 * weeks. A domain list is a rule; "is this a demo record?" is the test.
	 *
	 * @param array $atts Optional wp_mail-style args (`to`, `subject`) for the
	 *                    log, plus an optional `booking_id` for scoping.
	 */
	public static function should_block_gg_mail( array $atts = array() ): bool {
		// A demo fixture is withheld before mode, scope, or filter get a say.
		foreach ( self::recipients_of( $atts['to'] ?? '' ) as $recipient ) {
			if ( self::is_demo_recipient( $recipient ) ) {
				self::record_suppressed_mail( $atts );
				return true;
			}
		}

		$blocked = true;

		if ( ! self::is_active() ) {
			$blocked = false;
		} else {
			$booking_id = (int) ( $atts['booking_id'] ?? 0 );
			if ( $booking_id > 0 && ! self::is_demo_booking( $booking_id ) ) {
				$blocked = false;
			}
		}

		/**
		 * Final say on whether Demo Mode withholds this email.
		 *
		 * The blanket above is deliberately broad — a context-free sender is
		 * broadcast-shaped, and sending one from a sandbox mails every seeded
		 * address. But a site that has independently made the seeded roster
		 * unreachable (a reserved-TLD guard on `wp_mail`, a sending allow-list)
		 * has already paid for that safety once, and the blanket then costs it
		 * real mail to real members: password setup, membership grace notices,
		 * a cancelled session nobody is told about.
		 *
		 * ⚠️ **Filtering this to `false` sends mail from a sandbox.** Only do it
		 * where something else guarantees the demo roster cannot be reached, and
		 * scope it to the recipients you mean — never a blanket `__return_false`.
		 *
		 * @param bool                 $blocked Whether the mail is withheld.
		 * @param array<string, mixed> $atts    wp_mail-style args; carries `to`,
		 *                                      `subject`, and an optional `booking_id`.
		 */
		$blocked = (bool) apply_filters( self::FILTER_BLOCK_MAIL, $blocked, $atts );

		// Recorded only when the mail is actually withheld — the telemetry answers
		// "what did the sandbox swallow", so counting a send the filter let through
		// would make the Demo card overstate by exactly the mail that did go out.
		if ( $blocked ) {
			self::record_suppressed_mail( $atts );
		}

		return $blocked;
	}

	/**
	 * Is this instructor post a demo fixture — planted by either seeder?
	 *
	 * Either marker qualifies: {@see self::SEED_POST_META} from the showroom
	 * seeder, {@see self::SANDBOX_POST_META} from Demo Mode's own sample
	 * studio. A real instructor carries neither.
	 */
	public static function is_demo_instructor( int $post_id ): bool {
		if ( $post_id <= 0 ) {
			return false;
		}

		return ! empty( get_post_meta( $post_id, self::SEED_POST_META, true ) )
			|| ! empty( get_post_meta( $post_id, self::SANDBOX_POST_META, true ) );
	}

	/**
	 * Does this address belong to a demo fixture?
	 *
	 * Three ways an address can be one: it is a seeded instructor's contact
	 * email (`gg_instructor_email`), it is the WP user a seeded instructor
	 * links to (`gg_instructor_user_id`), or it is a seeded member
	 * ({@see self::SEED_USER_META}). Judged by RECORD, never by domain — that
	 * is the whole point, see {@see should_block_gg_mail()}.
	 *
	 * Deliberately NOT a fixture: an `is_demo = 1` client row. Demo Mode stamps
	 * a real visitor's sandbox play `is_demo = 1` under their REAL address, and
	 * that person may later buy something real. Their real mail must not be
	 * silenced because they once tried the demo — only permanent fixtures
	 * qualify.
	 *
	 * Memoised per request: the senders that fan out (rosters, digests) ask
	 * about the same handful of addresses many times in one cron tick.
	 */
	public static function is_demo_recipient( string $email ): bool {
		$email = self::normalise_address( $email );
		if ( '' === $email ) {
			return false;
		}

		static $memo = array();
		if ( array_key_exists( $email, $memo ) ) {
			return $memo[ $email ];
		}

		global $wpdb;

		// 1. A seeded instructor's contact address.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$post_ids = (array) $wpdb->get_col(
			$wpdb->prepare(
				"SELECT pm.post_id
				   FROM {$wpdb->prefix}postmeta pm
				  INNER JOIN {$wpdb->prefix}posts p ON p.ID = pm.post_id
				  WHERE p.post_type = %s
				    AND pm.meta_key = 'gg_instructor_email'
				    AND LOWER( pm.meta_value ) = %s",
				InstructorPostType::POST_TYPE,
				$email
			)
		);
		foreach ( $post_ids as $post_id ) {
			if ( self::is_demo_instructor( (int) $post_id ) ) {
				$memo[ $email ] = true;
				return true;
			}
		}

		// 2. A seeded member, or the user a seeded instructor links to.
		$user = get_user_by( 'email', $email );
		if ( $user && isset( $user->ID ) ) {
			if ( ! empty( get_user_meta( (int) $user->ID, self::SEED_USER_META, true ) ) ) {
				$memo[ $email ] = true;
				return true;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$linked = (array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT post_id FROM {$wpdb->prefix}postmeta WHERE meta_key = 'gg_instructor_user_id' AND meta_value = %s",
					(string) (int) $user->ID
				)
			);
			foreach ( $linked as $post_id ) {
				if ( self::is_demo_instructor( (int) $post_id ) ) {
					$memo[ $email ] = true;
					return true;
				}
			}
		}

		$memo[ $email ] = false;
		return false;
	}

	/**
	 * Every address in a wp_mail-style `to` (string, comma list, or array; with
	 * or without a display name), normalised. Unparseable input yields [].
	 *
	 * @param string|string[] $to
	 * @return list<string>
	 */
	private static function recipients_of( $to ): array {
		$raw = is_array( $to ) ? $to : preg_split( '/[,;]/', (string) $to );
		$out = array();
		foreach ( (array) $raw as $one ) {
			$one = self::normalise_address( (string) $one );
			if ( '' !== $one ) {
				$out[] = $one;
			}
		}
		return $out;
	}

	/** "Name <addr@host>" → "addr@host", trimmed and lowercased; '' when there is no @. */
	private static function normalise_address( string $email ): string {
		$email = trim( $email );
		if ( preg_match( '/<([^>]+)>/', $email, $m ) ) {
			$email = trim( $m[1] );
		}
		$email = strtolower( $email );
		return false === strpos( $email, '@' ) ? '' : $email;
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
