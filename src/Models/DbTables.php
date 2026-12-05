<?php
/**
 * DbTables — single source of truth for Booking's table names.
 *
 * Every SQL site in the plugin routes through this class instead of
 * inlining `$wpdb->prefix . 'gg_<entity>'`. That gives the rename
 * migration (`gg_migration_table_rename_v1`, Session B of the
 * multi-session alignment arc — see `docs/core-alignment-gap-report.md`)
 * ONE atomic place to flip the prefix mapping.
 *
 * **Runtime compat flag.** Before the migration runs (existing
 * `wp_gg_<entity>` names. After the migration runs and the flag is
 * set, they return the canonical `wp_gg_booking_<entity>` names that
 * `gather-grove-core/docs/ecosystem-conventions.md` §1 specifies.
 * Fresh installs land in the post-migration state directly —
 * `Installer::install_tables()` sets the flag on activation so the
 * helper returns the canonical names from the first query.
 *
 * **Why a runtime check?** The alternative — a single big-bang refactor
 * where the table renames + caller updates ship in one atomic commit —
 * is reviewable only as a single ~600-site diff, and any caller missed
 * silently breaks against tables that no longer exist. The flag-based
 * approach lets the caller refactor land in subsystem-sized commits
 * (each a no-op behavior change because the flag is still unset)
 * with the actual rename + flag-flip happening in a single dedicated
 * commit at the end.
 *
 * **get_option performance.** WordPress caches options in-process after
 * first read (`autoloaded yes` for any active-site option, and this
 * flag IS autoloaded once set). The per-query overhead is one cache
 * lookup, effectively free.
 *
 * @package GatherGrove\Booking\Models
 * @since 0.7.76-beta (alignment Session B)
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Models;

defined( 'ABSPATH' ) || exit;

final class DbTables {

	/**
	 * Option set when the RENAME TABLE migration completes.
	 * Public so the migration runner can write it directly + so
	 * Installer can set it on fresh activations.
	 *
	 * Intentionally kept on the legacy `gg_` prefix (NOT swept in the wp.org
	 * `gg_ -> gather_grove_` prefix rename). `is_renamed()` reads it on EVERY
	 * query — including before `Upgrader::maybe_upgrade()` runs on init:20 — so
	 * renaming it would open a window where DbTables resolves to legacy table
	 * names that no longer exist. The prefix-rename migration therefore skips
	 * this one key. See docs/wporg-review-log/prefix-rename-plan.md.
	 */
	public const RENAME_MIGRATION_FLAG = 'gg_migration_table_rename_v1';

	/**
	 * Booking-namespaced segment appended to `wp_gg_` post-migration.
	 * Per `gather-grove-core/docs/ecosystem-conventions.md` §1
	 * (`wp_gg_<plugin>_<entity>`).
	 */
	private const SEGMENT = 'booking_';

	public static function sessions(): string {
		return self::resolve( 'sessions' );
	}

	public static function bookings(): string {
		return self::resolve( 'bookings' );
	}

	public static function waitlist(): string {
		return self::resolve( 'waitlist' );
	}

	public static function attendance(): string {
		return self::resolve( 'attendance' );
	}

	public static function client_packages(): string {
		return self::resolve( 'client_packages' );
	}

	public static function clients(): string {
		return self::resolve( 'clients' );
	}

	public static function notifications_log(): string {
		return self::resolve( 'notifications_log' );
	}

	/**
	 * The in-app notification inbox (recipient-facing read/dismiss state) —
	 * NOT the outbound-email audit trail, which is notifications_log() above.
	 */
	public static function notifications(): string {
		return self::resolve( 'notifications' );
	}

	public static function transactions(): string {
		return self::resolve( 'transactions' );
	}

	public static function promo_codes(): string {
		return self::resolve( 'promo_codes' );
	}

	public static function promo_redemptions(): string {
		return self::resolve( 'promo_redemptions' );
	}

	public static function automations(): string {
		return self::resolve( 'automations' );
	}

	public static function enrollments(): string {
		return self::resolve( 'enrollments' );
	}

	public static function availability(): string {
		return self::resolve( 'availability' );
	}

	public static function client_documents(): string {
		return self::resolve( 'client_documents' );
	}

	public static function waiver_signatures(): string {
		return self::resolve( 'waiver_signatures' );
	}

	public static function stripe_webhook_log(): string {
		return self::resolve( 'stripe_webhook_log' );
	}

	public static function session_credits(): string {
		return self::resolve( 'session_credits' );
	}

	public static function gift_cards(): string {
		return self::resolve( 'gift_cards' );
	}

	public static function session_instructors(): string {
		return self::resolve( 'session_instructors' );
	}

	public static function sub_requests(): string {
		return self::resolve( 'sub_requests' );
	}

	public static function membership_requests(): string {
		return self::resolve( 'membership_requests' );
	}

	/**
	 * The waiver-reminder ledger (1.188.0) — one row per waiver per reminder
	 * email, so the daily sweep can cap and space reminders per waiver
	 * version and the compliance screen can show who was chased and when.
	 */
	public static function waiver_reminders(): string {
		return self::resolve( 'waiver_reminders' );
	}

	/**
	 * The pack-draw ledger (1.197.0, rule 168) — one row per client package a
	 * package-funded booking drew seats from, so a booking that spans two
	 * packs of the same package returns each seat to the pack it came from.
	 */
	public static function package_draws(): string {
		return self::resolve( 'package_draws' );
	}

	/**
	 * Studio closures (1.202.0, rule 173) — one row per "Closed for Business"
	 * window: what, when (studio local wall clock + timezone), which scope,
	 * the refund rule and the run's status.
	 */
	public static function closures(): string {
		return self::resolve( 'closures' );
	}

	/**
	 * What a closure did (1.202.0, rule 173) — one row per session it
	 * cancelled (booking_id 0) and per booking that session retired, with the
	 * outcome. UNIQUE on (closure_id, session_id, booking_id), so a re-run or
	 * a retry never records — or cancels — anything twice.
	 */
	public static function closure_items(): string {
		return self::resolve( 'closure_items' );
	}

	/** Service → provider list (appointments A3: several providers per service). */
	public static function service_providers(): string {
		return self::resolve( 'service_providers' );
	}

	/**
	 * True after the RENAME TABLE migration has flipped the flag.
	 *
	 * Intended for the migration runner itself + Installer + tests.
	 * Product code should NOT branch on this — use the named
	 * accessors above which already encapsulate the resolution.
	 */
	public static function household_invites(): string {
		return self::resolve( 'household_invites' );
	}

	/**
	 * Guests' free course claims waiting for their email confirmation
	 * (rule 186, Payments\CourseFreeClaim).
	 */
	public static function course_claims(): string {
		return self::resolve( 'course_claims' );
	}

	/**
	 * The membership re-home journal (docs/household-payer-billing-spec.md
	 * §5.9; Services\RehomeJournal). Never deleted.
	 */
	public static function billing_rehomes(): string {
		return self::resolve( 'billing_rehomes' );
	}

	/**
	 * Refunds Front Desk asked for, and the managers' decisions
	 * (docs/front-desk-spec.md §5.4; Services\RefundRequests). Never deleted.
	 */
	public static function refund_requests(): string {
		return self::resolve( 'refund_requests' );
	}

	/**
	 * Chargebacks Stripe reported (access & money spec §3.5; Services\Disputes).
	 * The money is on the ledger; this holds the case. Never deleted.
	 */
	public static function disputes(): string {
		return self::resolve( 'disputes' );
	}

	/**
	 * Space rentals (rule 232) — a renter's request for a room, and once
	 * approved the hold that blocks the room until it is paid or released.
	 */
	public static function space_rentals(): string {
		return self::resolve( 'space_rentals' );
	}

	/**
	 * Season registration fees (rule 239) — one row per client per season
	 * they were active in: what the fee was agreed at, and whether it was
	 * waived. Money paid is the ledger only (`registration_fee` rows).
	 */
	public static function season_fees(): string {
		return self::resolve( 'season_fees' );
	}

	/**
	 * Who opened, uploaded, re-dated or deleted a client document, and when
	 * (rule 240) — a medical certificate is health data. Append-only.
	 */
	public static function document_access_log(): string {
		return self::resolve( 'document_access_log' );
	}

	/**
	 * Optional-consent answers (rule 247) — photo / video permission and the
	 * like, per person. Append-only; the latest row is the current answer.
	 */
	public static function opt_consent_answers(): string {
		return self::resolve( 'opt_consent_answers' );
	}

	public static function is_renamed(): bool {
		return '1' === (string) get_option( self::RENAME_MIGRATION_FLAG, '' );
	}

	/**
	 * Returns every (entity_slug => current_resolved_name) mapping.
	 * Useful for the migration runner to iterate without hardcoding
	 * the list a second time, and for the wp-integration test that
	 * asserts all 15 tables exist with the expected name post-migration.
	 *
	 * @return array<string, string>
	 */
	public static function all(): array {
		return array(
			'sessions'           => self::sessions(),
			'bookings'           => self::bookings(),
			'waitlist'           => self::waitlist(),
			'attendance'         => self::attendance(),
			'client_packages'    => self::client_packages(),
			'clients'            => self::clients(),
			'notifications_log'  => self::notifications_log(),
			'notifications'      => self::notifications(),
			'transactions'       => self::transactions(),
			'promo_codes'        => self::promo_codes(),
			'promo_redemptions'  => self::promo_redemptions(),
			'automations'        => self::automations(),
			'enrollments'        => self::enrollments(),
			'availability'       => self::availability(),
			'client_documents'   => self::client_documents(),
			'waiver_signatures'  => self::waiver_signatures(),
			'stripe_webhook_log' => self::stripe_webhook_log(),
			'session_credits'    => self::session_credits(),
			'household_invites'  => self::household_invites(),
			'gift_cards'         => self::gift_cards(),
			'session_instructors' => self::session_instructors(),
			'sub_requests'       => self::sub_requests(),
			'membership_requests' => self::membership_requests(),
			'waiver_reminders'   => self::waiver_reminders(),
			'package_draws'      => self::package_draws(),
			'closures'           => self::closures(),
			'closure_items'      => self::closure_items(),
			'service_providers'  => self::service_providers(),
			'course_claims'      => self::course_claims(),
			'billing_rehomes'    => self::billing_rehomes(),
			'refund_requests'    => self::refund_requests(),
			'disputes'           => self::disputes(),
			'space_rentals'      => self::space_rentals(),
			'season_fees'        => self::season_fees(),
			'document_access_log' => self::document_access_log(),
			'opt_consent_answers' => self::opt_consent_answers(),
		);
	}

	private static function resolve( string $entity ): string {
		global $wpdb;
		$prefix = $wpdb->prefix . 'gg_';
		if ( self::is_renamed() ) {
			$prefix .= self::SEGMENT;
		}
		return $prefix . $entity;
	}
}
