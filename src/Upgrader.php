<?php
/**
 * Handles incremental database migrations between plugin versions.
 *
 * On each page load Upgrader::maybe_upgrade() compares the stored
 * gather_grove_db_version option against GATHER_GROVE_DB_VERSION and runs
 * any pending migration routines in order.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Integrations\Promotable\PromotionCodes;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\ClientService;
use GatherGrove\Booking\Services\TransactionService;
use GatherGrove\Booking\Utilities\Logger;

final class Upgrader {

	/**
	 * Runs any pending migrations.
	 *
	 * Hooked to plugins_loaded (after Plugin::init()) so the DB is available.
	 */
	public static function maybe_upgrade(): void {
		// Safety net: if tables were never installed (file-deploy without activation,
		// or activation failed silently), run full activation now.
		if ( ! get_option( 'gather_grove_db_version' ) ) {
			Installer::activate();
			return; // activate() sets the version; next page load runs migrations.
		}

		// wp.org compliance (review T5) — gg_ -> gather_grove_ prefix rename.
		// MUST run before every gather_grove_migration_* check below: it copies
		
		// onboarding user-meta to its gather_grove_ name, so completed-migration
		// flags survive the code rename and non-idempotent backfills don't re-run.
		self::migrate_prefix_rename_v1();
		self::migrate_prefix_rename_v2();

		// Round 3 (review round 7) — the 8 CPT + 4 taxonomy keys move to
		// ggrove_. Unlike v1/v2 this one moves CONTENT: without it a studio's
		// classes stay filed under a post type nothing registers any more, and
		// the whole site reads as empty. Runs before the schema migrations
		// below so those operate on rows the plugin can still see.
		self::migrate_prefix_rename_v3();

		// Session B (alignment) — rename table prefix to wp_gg_booking_*.
		// Runs FIRST so column-level migrations below operate on the
		// canonical post-rename names. Idempotent: skips tables that are
		// already at the new name (fresh installs from v0.7.76+ never run
		// this because activate() sets the flag synchronously before
		// install_tables() — see Installer::activate()).
		if ( ! get_option( DbTables::RENAME_MIGRATION_FLAG ) ) {
			if ( self::run_table_rename_v1() ) {
				update_option( DbTables::RENAME_MIGRATION_FLAG, '1' );
			}
		}

		if ( ! get_option( 'gather_grove_migration_membership_cols_v3' ) ) {
			if ( self::add_membership_columns() ) {
				update_option( 'gather_grove_migration_membership_cols_v3', '1' );
			}
		}

		// 1.143.0 added gg_sub_requests but nothing ever created it on an
		// existing install: install_tables() only runs from activate(), and a
		// plugin UPDATE does not re-activate. Every studio that auto-updated
		// therefore had the Find-a-Sub code with no table behind it, and the
		// first instructor to tap the button would have hit a DB error.
		// install_tables() probes SHOW TABLES per table, so this creates the
		// one that is missing and leaves the rest alone.
		if ( ! get_option( 'gather_grove_migration_sub_requests_v1' ) ) {
			Installer::install_tables();
			update_option( 'gather_grove_migration_sub_requests_v1', '1' );
		}

		if ( ! get_option( 'gather_grove_migration_transactions_table_v1' ) ) {
			Installer::install_tables();
			update_option( 'gather_grove_migration_transactions_table_v1', '1' );
		}

		if ( ! get_option( 'gather_grove_migration_fix_package_booking_payment_v1' ) ) {
			self::fix_package_booking_payment();
			update_option( 'gather_grove_migration_fix_package_booking_payment_v1', '1' );
		}

		if ( ! get_option( 'gather_grove_migration_tnc_col_v2' ) ) {
			if ( self::add_tnc_column() ) {
				update_option( 'gather_grove_migration_tnc_col_v2', '1' );
			}
		}

		if ( ! get_option( 'gather_grove_migration_client_profile_v2' ) ) {
			if ( self::add_client_profile_columns() ) {
				update_option( 'gather_grove_migration_client_profile_v2', '1' );
			}
		}

		// Account Balances foundation (Stage 2.A of the Appointments arc).
		// Column lives in Installer::install_tables() but pre-existing
		// studios that installed before it landed would lack it; safety
		// net adds via SHOW COLUMNS pattern (rule 26). NOT auto-seeded —
		// rows pick up the column default 0.00 when WP / dbDelta updates
		// the table; BalanceService handles the rest at first mutation.
		if ( ! get_option( 'gather_grove_migration_client_credit_balance_v1' ) ) {
			if ( self::add_client_credit_balance_column() ) {
				update_option( 'gather_grove_migration_client_credit_balance_v1', '1' );
			}
		}

		if ( ! get_option( 'gather_grove_migration_clients_base_cols_v2' ) ) {
			if ( self::add_client_base_columns() ) {
				update_option( 'gather_grove_migration_clients_base_cols_v2', '1' );
			}
		}

		if ( ! get_option( 'gather_grove_migration_backfill_clients_v1' ) ) {
			self::backfill_clients();
			update_option( 'gather_grove_migration_backfill_clients_v1', '1' );
		}

		if ( ! get_option( 'gather_grove_migration_add_session_end_datetime_v2' ) ) {
			if ( self::add_session_end_datetime() ) {
				update_option( 'gather_grove_migration_add_session_end_datetime_v2', '1' );
			}
		}

		if ( ! get_option( 'gather_grove_migration_session_is_overridden_v2' ) ) {
			if ( self::add_session_is_overridden_column() ) {
				update_option( 'gather_grove_migration_session_is_overridden_v2', '1' );
			}
		}

		// Ecosystem bridge columns on gg_sessions — reserved for the Courses
		// + Communities handshakes documented in
		// ../gather-grove-core/docs/bundle-handshakes.md §2.2 / §2.3 (THE
		// MOAT) / §2.4 / §2.5 / §2.7. All NULL — populated by sibling
		// plugins when they ship; Booking just owns the columns so no
		// production migration is needed at that point.
		if ( ! get_option( 'gather_grove_migration_ecosystem_session_bridges_v1' ) ) {
			if ( self::add_session_ecosystem_bridge_columns() ) {
				update_option( 'gather_grove_migration_ecosystem_session_bridges_v1', '1' );
			}
		}

		if ( ! get_option( 'gather_grove_migration_promo_codes_table_v1' ) ) {
			Installer::install_tables();
			update_option( 'gather_grove_migration_promo_codes_table_v1', '1' );
		}

		if ( ! get_option( 'gather_grove_migration_promo_restrictions_v2' ) ) {
			if ( self::add_promo_restrictions_column() ) {
				update_option( 'gather_grove_migration_promo_restrictions_v2', '1' );
			}
		}

		if ( ! get_option( 'gather_grove_migration_promo_per_client_v1' ) ) {
			if ( self::add_promo_per_client_columns() ) {
				update_option( 'gather_grove_migration_promo_per_client_v1', '1' );
			}
		}

		if ( ! get_option( 'gather_grove_migration_promo_redemptions_table_v1' ) ) {
			Installer::install_tables();
			update_option( 'gather_grove_migration_promo_redemptions_table_v1', '1' );
		}

		if ( ! get_option( 'gather_grove_migration_promo_min_quantity_v1' ) ) {
			if ( self::add_promo_min_quantity_column() ) {
				update_option( 'gather_grove_migration_promo_min_quantity_v1', '1' );
			}
		}

		if ( ! get_option( 'gather_grove_migration_promo_tiers_v1' ) ) {
			if ( self::add_promo_tiers_column() ) {
				update_option( 'gather_grove_migration_promo_tiers_v1', '1' );
			}
		}

		if ( ! get_option( 'gather_grove_migration_waiver_signatures_table_v1' ) ) {
			Installer::install_tables();
			update_option( 'gather_grove_migration_waiver_signatures_table_v1', '1' );
		}

		// Advanced automations scheduler queue.
		if ( ! get_option( 'gather_grove_migration_automations_v1' ) ) {
			Installer::install_tables();
			update_option( 'gather_grove_migration_automations_v1', '1' );
		}

		// Per-client notification preferences (JSON) — stored on gg_clients.
		if ( ! get_option( 'gather_grove_migration_client_notif_prefs_v1' ) ) {
			if ( self::add_client_notif_prefs_column() ) {
				update_option( 'gather_grove_migration_client_notif_prefs_v1', '1' );
			}
		}

		// Cached first-booking timestamp on gg_clients (used by anniversary
		// automation; lazy-populated on first confirmed booking).
		if ( ! get_option( 'gather_grove_migration_client_first_booking_v1' ) ) {
			if ( self::add_client_first_booking_column() ) {
				update_option( 'gather_grove_migration_client_first_booking_v1', '1' );
			}
		}

		// Re-run install_tables so dbDelta adds is_overridden to gg_sessions.
		// The original migration (gg_migration_session_is_overridden_v1) could
		// silently fail if the ALTER TABLE errored, but the option flag was
		// still set — this ensures the column exists via the CREATE TABLE
		// definition which dbDelta reconciles.
		if ( ! get_option( 'gather_grove_migration_ensure_session_schema_v1' ) ) {
			Installer::install_tables();
			update_option( 'gather_grove_migration_ensure_session_schema_v1', '1' );
		}

		// Re-run backfill for sites where it ran before any users existed.
		if ( ! get_option( 'gather_grove_migration_backfill_clients_v2' ) ) {
			self::backfill_clients();
			update_option( 'gather_grove_migration_backfill_clients_v2', '1' );
		}

		// Backfill gg_clients rows for existing guest bookings that have
		// client_id = NULL and a guest_email set.
		if ( ! get_option( 'gather_grove_migration_backfill_guest_bookings_v1' ) ) {
			self::backfill_guest_bookings();
			update_option( 'gather_grove_migration_backfill_guest_bookings_v1', '1' );
		}

		// Unify client_id across all plugin tables on gg_clients.id
		// (away from WP user_id). See unify_client_id_v1() for details.
		if ( ! get_option( 'gather_grove_migration_unify_client_id_v1' ) ) {
			self::unify_client_id_v1();
			update_option( 'gather_grove_migration_unify_client_id_v1', '1' );
		}

		// Grant the built-in 'read' cap to all Gather Grove roles on sites
		// upgraded from before these caps were baked in. Without 'read', any
		// post-login redirect that lands on /wp-admin/ bounces the user to
		// wp-login.php ("You are already logged in") instead of reaching the
		// intended destination.
		if ( ! get_option( 'gather_grove_migration_read_cap_v1' ) ) {
			foreach ( [ 'gg_admin', 'gg_manager', 'gg_instructor', 'gg_client' ] as $role_slug ) {
				$role = get_role( $role_slug );
				if ( $role && ! $role->has_cap( 'read' ) ) {
					$role->add_cap( 'read' );
				}
			}
			update_option( 'gather_grove_migration_read_cap_v1', '1' );
		}

		// Schedule blocks: convert single gg_class_recurrence_rule + class-level
		// instructor/location into a one-block gg_class_schedule_blocks meta and
		// tag every existing session with schedule_block_id='primary'. Preserves
		// today's behaviour bit-for-bit; PR 2 introduces the multi-block UI.
		if ( ! get_option( 'gather_grove_migration_schedule_blocks_v1' ) ) {
			if ( self::add_session_schedule_block_id_column()
				&& self::backfill_schedule_blocks() ) {
				update_option( 'gather_grove_migration_schedule_blocks_v1', '1' );
			}
		}

		// Rooms (Phase 3 Stage 1): adds gg_sessions.room_id + index. NULL is
		// the legitimate "no room assigned" state and stays that way for every
		// pre-existing session — Rooms are optional at every level per
		// Absolute Rule 122. Stages 2-4 wire the column into class assignment,
		// schedule filtering, and conflict detection.
		if ( ! get_option( 'gather_grove_migration_session_room_id_v1' ) ) {
			if ( self::add_session_room_id_column() ) {
				update_option( 'gather_grove_migration_session_room_id_v1', '1' );
			}
		}

		// Enrollments: introduces the gg_enrollments table for multi-session
		// course enrollments and adds an enrollment_id FK column on gg_bookings
		// so child bookings can reference their parent enrollment row.
		if ( ! get_option( 'gather_grove_migration_enrollments_v1' ) ) {
			if ( self::add_booking_enrollment_id_column() ) {
				Installer::install_tables(); // dbDelta creates gg_enrollments.
				update_option( 'gather_grove_migration_enrollments_v1', '1' );
			}
		}

		// Appointments arc Stage 3.A: adds gg_sessions.service_id column +
		// index AND creates the gg_availability table. NULL service_id is
		// the legitimate "this is a class session, not an appointment"
		// state. Class sessions never get service_id populated and never
		// participate in availability slot generation.
		if ( ! get_option( 'gather_grove_migration_appointments_v1' ) ) {
			if ( self::add_session_service_id_column() ) {
				Installer::install_tables(); // dbDelta creates gg_availability.
				update_option( 'gather_grove_migration_appointments_v1', '1' );
			}
		}

		// Appointments arc Stage 3.B: adds UNIQUE KEY (service_id, start_datetime)
		// on gg_sessions so two simultaneous appointment bookings against the
		// same fresh slot can't both create rows. MySQL treats NULL as distinct
		// for UNIQUE indexes, so class sessions (service_id IS NULL) are
		// unaffected — they can have any number of rows at the same start time.
		if ( ! get_option( 'gather_grove_migration_appointments_v2_unique_slot' ) ) {
			if ( self::add_session_service_slot_unique_key() ) {
				update_option( 'gather_grove_migration_appointments_v2_unique_slot', '1' );
			}
		}

		// Appointments arc Stage 3.D: adds gg_bookings.total_amount column.
		// NULL means "amount_paid IS the total" (existing class-booking
		// behaviour, unchanged). Non-NULL means amount_paid is a deposit and
		// total_amount is the full price — used by deposit-enabled service
		// bookings (rule 127).
		if ( ! get_option( 'gather_grove_migration_appointments_v3_total_amount' ) ) {
			if ( self::add_booking_total_amount_column() ) {
				update_option( 'gather_grove_migration_appointments_v3_total_amount', '1' );
			}
		}

		// Strip any cap stored as a literal `false` from gg_manager and
		// gg_instructor on upgraded sites. Earlier role definitions stored
		// negative caps explicitly; WP merges role caps via array_merge, so
		// those `false` values overwrite the matching `true` from the
		// administrator role when a user holds both — silently stripping the
		// admin's plugin powers and leaving the Gather Grove menu empty for
		// a user who is otherwise an admin.
		if ( ! get_option( 'gather_grove_migration_strip_false_caps_v1' ) ) {
			foreach ( [ 'gg_manager', 'gg_instructor' ] as $role_slug ) {
				$role = get_role( $role_slug );
				if ( ! $role ) {
					continue;
				}
				foreach ( Capabilities::CAPS as $cap ) {
					if ( isset( $role->capabilities[ $cap ] ) && false === $role->capabilities[ $cap ] ) {
						$role->remove_cap( $cap );
					}
				}
			}
			update_option( 'gather_grove_migration_strip_false_caps_v1', '1' );
		}

		// Email verification (v0.7.64): adds email_verified + email_verified_at
		
		// feature is forward-looking — studios upgrading shouldn't see a flood
		// of "unverified" historical clients. Fresh installs from this point
		// forward default to 0 and the verification flow flips the flag on
		// confirmation or on wp_login / password_reset.
		if ( ! get_option( 'gather_grove_migration_email_verified_v1' ) ) {
			if ( self::add_email_verified_columns() ) {
				update_option( 'gather_grove_migration_email_verified_v1', '1' );
			}
		}

		// Custom client profile fields (v0.7.68): adds custom_fields JSON
		// column to gg_clients. Studios define the field schema via
		// General Settings; each client's values are stored as a
		// {slug: value} JSON object. NULL = no overrides set yet (the
		// common case for existing rows pre-upgrade).
		if ( ! get_option( 'gather_grove_migration_client_custom_fields_v1' ) ) {
			if ( self::add_client_custom_fields_column() ) {
				update_option( 'gather_grove_migration_client_custom_fields_v1', '1' );
			}
		}

		// Custom client badges (v0.7.69): adds badges JSON column to
		// gg_clients. Studios define the badge schema via General
		// Settings; each client's assigned badges are stored as a
		// JSON array of slugs (e.g. ["vip","first-class"]). NULL = no
		// badges assigned yet — the common case for existing rows.
		if ( ! get_option( 'gather_grove_migration_client_badges_v1' ) ) {
			if ( self::add_client_badges_column() ) {
				update_option( 'gather_grove_migration_client_badges_v1', '1' );
			}
		}

		// Session D (alignment) — adds `uuid CHAR(36)` to the eight
		// externally-exposed tables (sessions, bookings, clients,
		// client_packages, transactions, promo_codes, waiver_signatures,
		// waitlist) per ecosystem-conventions.md §4. Two-phase: this
		// migration adds the column with a placeholder default, the
		// follow-on `gg_migration_uuid_backfill_v1` fills every row
		// with a real uuid and then adds the UNIQUE constraint.
		if ( ! get_option( 'gather_grove_migration_uuid_columns_v1' ) ) {
			if ( self::add_uuid_columns_v1() ) {
				update_option( 'gather_grove_migration_uuid_columns_v1', '1' );
			}
		}

		// Session D phase 2 — backfill empty uuid columns in batches,
		// then ALTER each table to add the UNIQUE INDEX. Must run AFTER
		// `gg_migration_uuid_columns_v1` so the columns exist. The
		// helper guards on the columns-flag and is fully idempotent
		// (re-running finds no '' rows to update and skips the index
		// add if it's already present).
		if ( ! get_option( 'gather_grove_migration_uuid_backfill_v1' ) ) {
			if ( self::backfill_uuids_v1() ) {
				update_option( 'gather_grove_migration_uuid_backfill_v1', '1' );
			}
		}


		// Session E1 — Stripe webhook idempotency log. Adds the
		
		// inside install_tables() is idempotent and only creates the
		// missing table; the other 16 tables are already present and
		// remain untouched. Spec: bundle-handshakes.md §2.1.
		if ( ! get_option( 'gather_grove_migration_stripe_webhook_log_v1' ) ) {
			Installer::install_tables();
			update_option( 'gather_grove_migration_stripe_webhook_log_v1', '1' );
		}

		// v0.7.119 — Branding tab carve-out. Studio identity fields
		// (studio_name + studio_logo_id) moved from gather_grove_general
		// into the new gather_grove_branding option group. One-shot copy
		// preserves studios' configured values across the move; the
		// general option then sheds the two keys so the General tab
		// stops claiming ownership.
		if ( ! get_option( 'gather_grove_migration_branding_settings_v1' ) ) {
			self::migrate_branding_settings_v1();
			update_option( 'gather_grove_migration_branding_settings_v1', '1' );
		}

		// v1.0 rename — relocate private client documents from
		// uploads/gather-grove/client-docs to uploads/gather-grove-booking/
		// client-docs to match DocumentService's new storage root. Returns
		// false on a transient filesystem failure so it retries next load.
		if ( ! get_option( 'gather_grove_migration_client_docs_path_v1' ) ) {
			if ( self::migrate_client_docs_path_v1() ) {
				update_option( 'gather_grove_migration_client_docs_path_v1', '1' );
			}
		}

		// Demo Mode runtime gate (Phase 4a) — adds is_demo TINYINT to the four
		// tables that carry demo-flagged rows: sessions, bookings, clients,
		// transactions. 0 is the legitimate "real record" state and stays that
		// way for every pre-existing row — demo data only ever exists on installs
		// that turn Demo Mode on. Reports exclude is_demo=1 rows so a studio's
		// demo experiments don't skew their numbers; the nightly purge (chunk 5)
		// reclaims them. CPTs (ggrove_class / ggrove_instructor) use the gg_is_demo post
		// meta instead since wp_posts can't take new columns.
		if ( ! get_option( 'gather_grove_migration_is_demo_v1' ) ) {
			if ( self::add_is_demo_columns() ) {
				update_option( 'gather_grove_migration_is_demo_v1', '1' );
			}
		}

		// Session-credits ledger (DB v1.1.0) — lot-based per-class-type
		// entitlement tally. Creates the gg_session_credits table (dbDelta
		// inside install_tables() is idempotent and only adds the missing
		// table) and adds the nullable session_credit_id FK column to
		// gg_bookings so a booking can record which lot it drew from.
		// NULL session_credit_id is the legitimate "this booking was not
		// paid with a session credit" state for every pre-existing row.
		// See docs/session-credits-ledger-spec.md.
		if ( ! get_option( 'gather_grove_migration_session_credits_v1' ) ) {
			if ( self::add_session_credits_schema() ) {
				update_option( 'gather_grove_migration_session_credits_v1', '1' );
			}
		}

		// Family & Household Accounts (Phase 0) — gives the dormant
		// gg_clients.household_parent_id column live semantics. Two guarded
		// schema changes (rule 26): (1) MODIFY user_id to NULL-able so
		// login-less dependents (user_id IS NULL) can exist. MySQL treats
		// UNIQUE-key NULLs as distinct, so the existing UNIQUE KEY user_id
		// still enforces one row per real WP user while permitting unlimited
		// dependents — this also repairs the rule 34/97 orphan-reclaim path,
		// which set user_id = NULL against a NOT NULL column. (2) ADD KEY
		// idx_household_parent for roster lookups. The link itself needs no
		// data migration — household_parent_id has shipped (dormant) since
		// v0.1. See docs/family-accounts-spec.md §2.
		if ( ! get_option( 'gather_grove_migration_household_v1' ) ) {
			if ( self::add_household_schema() ) {
				update_option( 'gather_grove_migration_household_v1', '1' );
			}
		}

		// Co-Parent Flow — a linked adult can be designated a household
		// MANAGER, widening can_manage() to the household's dependents so the
		// payer stops being the only adult who can act for a child. 0 is the
		// correct and permanent default: management is granted deliberately by
		// the payer or the studio and is NEVER inferred from "is an adult",
		// so there is nothing to backfill. See docs/family-accounts-spec.md §11.
		if ( ! get_option( 'gather_grove_migration_household_manager_v1' ) ) {
			if ( self::add_household_manager_column() ) {
				update_option( 'gather_grove_migration_household_manager_v1', '1' );
			}
		}

		// Supported adults — the mirror of the manager flag. A linked adult
		// whose flag is 1 has consented (or the studio has recorded) that the
		// household's caregiving adults may book and act for THEM. Same
		// permanent default and the same reason: agency over another adult is
		// only ever an explicit grant, never inferred from a household link.
		// See docs/family-accounts-spec.md §12.
		if ( ! get_option( 'gather_grove_migration_household_supported_v1' ) ) {
			if ( self::add_household_supported_column() ) {
				update_option( 'gather_grove_migration_household_supported_v1', '1' );
			}
		}

		// "Billed separately" (1.238.0) — who a household member's billing
		// messages go to. Three states: NULL = never set (follow the default:
		// rule 190's birthday reading for mail), 1 = the member, 0 = the
		// payer. 🚨 NEVER BACKFILL: NULL plus the birthday fallback is exactly
		// 1.236.0's behaviour, so nothing changes on update, and a seeded 0/1
		// would be indistinguishable from a choice somebody actually made
		// (docs/household-payer-billing-spec.md §3.2, Q2).
		if ( ! get_option( 'gather_grove_migration_household_billed_separately_v1' ) ) {
			if ( self::add_household_billed_separately_column() ) {
				update_option( 'gather_grove_migration_household_billed_separately_v1', '1' );
			}
		}

		// Membership requests learn who ASKED, separately from who the access
		// is for (1.169.0). NULL on every existing row is correct and final —
		// see the helper's docblock for why there is nothing to backfill.
		if ( ! get_option( 'gather_grove_migration_membership_request_requester_v1' ) ) {
			if ( self::add_membership_request_requester_column() ) {
				update_option( 'gather_grove_migration_membership_request_requester_v1', '1' );
			}
		}

		// Family Accounts Phase 4 — adult invite/accept consent flow.
		// Creates the gg_household_invites table on existing installs. dbDelta
		// is idempotent (only the missing table is created). Fresh installs land
		// in the post-migration state via Installer::install_tables() directly.
		if ( ! get_option( 'gather_grove_migration_household_invites_v1' ) ) {
			Installer::install_tables();
			update_option( 'gather_grove_migration_household_invites_v1', '1' );
		}

		// Gift Cards arc — Phase 0. Creates the gg_gift_cards table on existing
		// installs. dbDelta is idempotent (only the missing table is created).
		// Fresh installs land in the post-migration state via
		// Installer::install_tables() directly. See docs/gift-cards-spec.md.
		if ( ! get_option( 'gather_grove_migration_gift_cards_table_v1' ) ) {
			Installer::install_tables();
			update_option( 'gather_grove_migration_gift_cards_table_v1', '1' );
		}

		// Team Teaching arc — Phase 0. Creates the gg_session_instructors
		// junction table on existing installs. dbDelta is idempotent (only the
		// missing table is created). Fresh installs land in the post-migration
		// state via Installer::install_tables() directly. No backfill — empty =
		// "no co-instructors." See docs/team-teaching-spec.md.
		if ( ! get_option( 'gather_grove_migration_session_instructors_v1' ) ) {
			Installer::install_tables();
			update_option( 'gather_grove_migration_session_instructors_v1', '1' );
		}

		// Approval-gated memberships. Creates the gg_membership_requests table on
		// existing installs. dbDelta is idempotent (only the missing table is
		// created). Fresh installs land in the post-migration state via
		// Installer::install_tables() directly. No backfill — empty = "no requests."
		if ( ! get_option( 'gather_grove_migration_membership_requests_v1' ) ) {
			Installer::install_tables();
			update_option( 'gather_grove_migration_membership_requests_v1', '1' );
		}

		// Waiver reminders (1.188.0). Creates the gg_waiver_reminders ledger on
		// existing installs; dbDelta is idempotent. No backfill — empty = "no
		// automatic reminder has been sent yet", which is true on upgrade.
		if ( ! get_option( 'gather_grove_migration_waiver_reminders_v1' ) ) {
			Installer::install_tables();
			update_option( 'gather_grove_migration_waiver_reminders_v1', '1' );
		}

		// Pack-draw ledger (1.197.0, rule 168). Creates gg_package_draws on
		// existing installs; dbDelta is idempotent. No backfill — a booking
		// with no draw rows restores to gg_bookings.client_package_id, which is
		// exactly how every pre-1.197.0 booking was debited.
		if ( ! get_option( 'gather_grove_migration_package_draws_v1' ) ) {
			Installer::install_tables();
			update_option( 'gather_grove_migration_package_draws_v1', '1' );
		}

		// Free course claims wait for an email confirmation (Unreleased, Rob's
		// decision 3, rule 186): creates gg_course_claims on existing
		// installs. dbDelta is idempotent; nothing to backfill — a claim
		// granted before this release was granted at once.
		if ( ! get_option( 'gather_grove_migration_course_claims_v1' ) ) {
			Installer::install_tables();
			update_option( 'gather_grove_migration_course_claims_v1', '1' );
		}

		// Closed for Business (1.202.0, rule 173). Creates gg_closures and
		// gg_closure_items on existing installs; dbDelta is idempotent. No
		// backfill — no closure has ever run before this release.
		if ( ! get_option( 'gather_grove_migration_closures_v1' ) ) {
			Installer::install_tables();
			update_option( 'gather_grove_migration_closures_v1', '1' );
		}

		// Me + Guests (rule 130 extension): parent_booking_id links a named
		// guest's $0 child booking row to the buyer's charged group booking.
		// NULL = a normal standalone booking; existing rows need no backfill.
		if ( ! get_option( 'gather_grove_migration_booking_parent_id_v1' ) ) {
			if ( self::add_booking_parent_id_column() ) {
				update_option( 'gather_grove_migration_booking_parent_id_v1', '1' );
			}
		}

		// Promo codes: "applies to every renewal" flag (membership promos only).
		// 0 = existing behavior (Stripe coupon duration='once', first invoice
		// only), so all pre-existing codes are unchanged.
		if ( ! get_option( 'gather_grove_migration_promo_renewals_v1' ) ) {
			if ( self::add_promo_renewals_column() ) {
				update_option( 'gather_grove_migration_promo_renewals_v1', '1' );
			}
		}

		// Zoom v1: gg_sessions.zoom_meeting_id — the "we created this meeting"
		// flag ZoomMeetingService keys idempotency + delete/patch off. Fresh
		// installs get the column via Installer::install_tables(); this is the
		// upgraded-studio safety net (SHOW COLUMNS pattern, rule 26).
		if ( ! get_option( 'gather_grove_migration_session_zoom_meeting_id_v1' ) ) {
			if ( self::add_session_zoom_meeting_id_column() ) {
				update_option( 'gather_grove_migration_session_zoom_meeting_id_v1', '1' );
			}
		}

		// One-shot seed of the ggrove_class_age default terms (v1.60.0). Fresh
		// installs get them via Installer::seed_default_terms(); updated
		// installs never re-run activation, so seed here. Safe at this hook
		// point: maybe_upgrade runs at init:20, taxonomies register at init:10.
		if ( ! get_option( 'gather_grove_migration_age_terms_seeded' ) ) {
			Installer::seed_default_terms();
			update_option( 'gather_grove_migration_age_terms_seeded', '1' );
		}

		// Payment Plans v1 (1.63.0, docs/payment-plans-spec.md §3): plan state
		// columns on gg_client_packages. Fresh installs get them via
		// Installer::install_tables(); this is the upgraded-studio path
		// (SHOW COLUMNS pattern, rule 26).
		if ( ! get_option( 'gather_grove_migration_payment_plan_cols_v1' ) ) {
			if ( self::add_payment_plan_columns() ) {
				update_option( 'gather_grove_migration_payment_plan_cols_v1', '1' );
			}
		}

		// In-app notification inbox (1.68.0). Creates the gg_booking_notifications
		// table on existing installs. dbDelta is idempotent (only the missing
		// table is created). Fresh installs land in the post-migration state via
		// Installer::install_tables() directly. No backfill — empty inbox.
		if ( ! get_option( 'gather_grove_migration_notifications_inbox_v1' ) ) {
			Installer::install_tables();
			update_option( 'gather_grove_migration_notifications_inbox_v1', '1' );
		}

		// Sliding-scale memberships (docs/pwyw-memberships-spec.md §4): the
		// agreed/proposed rate on membership requests and the scheduled rate
		// change on client packages. Fresh installs get them via
		// Installer::install_tables(); this is the upgraded-studio path
		// (SHOW COLUMNS pattern, rule 26). Inert until a package turns the
		// feature on.
		if ( ! get_option( 'gather_grove_migration_sliding_scale_v1' ) ) {
			if ( self::add_sliding_scale_columns() ) {
				update_option( 'gather_grove_migration_sliding_scale_v1', '1' );
			}
		}

		// Form-as-Waiver: gg_waiver_signatures.entry_uuid — WHICH Forms
		// submission a signature was recorded from. NULL is the correct
		// permanent state for every signature taken through the ordinary
		// content+signature modal, which is every signature before this
		// release, so there is nothing to backfill. Fresh installs get the
		// column from Installer::install_tables().
		if ( ! get_option( 'gather_grove_migration_waiver_entry_uuid_v1' ) ) {
			if ( self::add_waiver_entry_uuid_column() ) {
				update_option( 'gather_grove_migration_waiver_entry_uuid_v1', '1' );
			}
		}

		// Grace window (docs/pwyw-memberships-spec.md §7a): how long a
		// membership that failed a renewal keeps booking access before the
		// gate closes. Stamped at dunning time from gg_package_grace_days;
		// NULL is the correct permanent state for every membership whose
		// package has no grace period — which is every package until a
		// studio opts in — so there is nothing to backfill.
		if ( ! get_option( 'gather_grove_migration_grace_window_v1' ) ) {
			if ( self::add_grace_window_column() ) {
				update_option( 'gather_grove_migration_grace_window_v1', '1' );
			}
		}

		// How a membership is collected — automatically from a card, or by an
		// invoice Stripe emails (1.76.0). NULL means the automatic behaviour
		// every membership sold before this had, so there is nothing to
		// backfill. Fresh installs get it from Installer::install_tables().
		if ( ! get_option( 'gather_grove_migration_collection_method_v1' ) ) {
			if ( self::add_collection_method_column() ) {
				update_option( 'gather_grove_migration_collection_method_v1', '1' );
			}
		}

		// Which weekdays a member attends (1.78.0). NULL / '' means every day
		// their membership covers, which is what every membership sold before
		// this release is — nothing to backfill.
		if ( ! get_option( 'gather_grove_migration_attend_days_v1' ) ) {
			if ( self::add_attend_days_columns() ) {
				update_option( 'gather_grove_migration_attend_days_v1', '1' );
			}
		}

		// Pre-booking intake consumption columns (1.94.0,
		// docs/intake-forms-spec.md §7). NULL = no intake was required — which
		// is every row that exists before this release, so nothing to
		// backfill. Fresh installs get them from Installer::install_tables().
		if ( ! get_option( 'gather_grove_migration_intake_columns_v1' ) ) {
			if ( self::add_intake_entry_columns() ) {
				update_option( 'gather_grove_migration_intake_columns_v1', '1' );
			}
		}

		// gg_attendance shipped with ONLY UNIQUE(session_id, booking_id), so
		// every reader that starts from the OTHER side — the no-show follow-up
		// (WHERE booking_id), the milestone counters (JOIN bookings … WHERE
		// client_id AND status='attended', run on EVERY attendance mark, rule
		// 101), the Reports 30-day attendance card (status + created_at) —
		// was a full scan of the table. Three keys, SHOW INDEX guarded (rule
		// 26). Fresh installs get them from Installer::install_tables(); an
		// updated studio only reaches new indexes through here (1.143.1).
		if ( ! get_option( 'gather_grove_migration_attendance_indexes_v1' ) ) {
			if ( self::add_attendance_indexes() ) {
				update_option( 'gather_grove_migration_attendance_indexes_v1', '1' );
			}
		}

		// The twice-daily reminder sweep de-duplicates with a correlated
		// NOT EXISTS on gg_notifications_log keyed by (related_type,
		// related_id) — columns that had no index, so each candidate booking
		// walked the whole 'reminder' slice of the log, which grows by one
		// row per reminder ever sent.
		if ( ! get_option( 'gather_grove_migration_notifications_log_related_index_v1' ) ) {
			if ( self::add_notifications_log_related_index() ) {
				update_option( 'gather_grove_migration_notifications_log_related_index_v1', '1' );
			}
		}

		// Birthday month (1.178.0, docs/birthday-month-spec.md): a month-only
		// birthday column on gg_clients, backfilled from any full date already
		// on file, plus the two promo-code columns that make a shared birthday
		// code safe (once per client per calendar year; birthday month only).
		if ( ! get_option( 'gather_grove_migration_client_birth_month_v1' ) ) {
			if ( self::add_client_birth_month_column() ) {
				update_option( 'gather_grove_migration_client_birth_month_v1', '1' );
			}
		}
		if ( ! get_option( 'gather_grove_migration_promo_birthday_v1' ) ) {
			if ( self::add_promo_birthday_columns() ) {
				update_option( 'gather_grove_migration_promo_birthday_v1', '1' );
			}
		}

		// Promo codes on several purchase types (1.199.0, rule 170):
		// applies_to now holds a comma-separated set ("dropin,packages,
		// memberships,appointments" is 40 chars), so widen VARCHAR(20) → 64.
		// Existing single values are already valid sets of one — no backfill.
		if ( ! get_option( 'gather_grove_migration_promo_applies_to_set_v1' ) ) {
			if ( self::widen_promo_applies_to_column() ) {
				update_option( 'gather_grove_migration_promo_applies_to_set_v1', '1' );
			}
		}

		// Regular meeting room: gg_sessions.virtual_url_source — which level
		// (manual / class / facilitator / location / zoom) put the session's
		// online link there (OnlineLinkResolver). NULL on every existing row
		// is correct: the resolver reads NULL with the heuristic Zoom v1 always
		// used, so nothing changes for a studio until it sets a regular room.
		if ( ! get_option( 'gather_grove_migration_session_virtual_url_source_v1' ) ) {
			if ( self::add_session_virtual_url_source_column() ) {
				update_option( 'gather_grove_migration_session_virtual_url_source_v1', '1' );
			}
		}

		// Customizable wording: the reminder's "prepare" tips and the waitlist's
		// "what happens next" note used to be hardcoded BESIDE their editable
		// Extra Info box; they are now that one box, where a saved blank hides
		// it. A site that had saved the Emails screen stored '' there — which
		// used to mean "no extra box" while the hardcoded copy still showed —
		// so seed the default text into it once and members keep seeing it.
		if ( ! get_option( 'gather_grove_migration_email_notice_defaults_v1' ) ) {
			self::seed_email_notice_defaults();
			update_option( 'gather_grove_migration_email_notice_defaults_v1', '1' );
		}

		// Alt payment methods (docs/alt-payment-methods-spec.md §3):
		// gg_bookings.pay_via records which way the booker said they'd pay
		// (venmo / zelle / other) on a pay-at-the-door row. NULL on every
		// existing row, which is exactly "no alt method" — nothing to backfill.
		if ( ! get_option( 'gather_grove_migration_pay_via_v1' ) ) {
			if ( self::add_pay_via_column() ) {
				update_option( 'gather_grove_migration_pay_via_v1', '1' );
			}
		}

		// Cancel paths fixed (1.201.0, rule 172): a session's cancellation
		// reason lives in its own column. The series cancel used to write it
		// into `notes`, overwriting the staff note. NULL on every existing row
		// is correct — nothing to backfill (old reasons stay where they were
		// written).
		if ( ! get_option( 'gather_grove_migration_session_cancel_reason_v1' ) ) {
			if ( self::add_session_cancellation_columns() ) {
				update_option( 'gather_grove_migration_session_cancel_reason_v1', '1' );
			}
		}

		// Promo codes on courses (1.218.0): gg_promo_redemptions.enrollment_id
		// links a redemption to the whole-course enrollment it discounted.
		// NULL on every existing row is correct — no enrollment ever took a
		// code before this release — so there is nothing to backfill. Fresh
		// installs get the column from Installer::install_tables().
		if ( ! get_option( 'gather_grove_migration_promo_redemption_enrollment_v1' ) ) {
			if ( self::add_promo_redemption_enrollment_column() ) {
				update_option( 'gather_grove_migration_promo_redemption_enrollment_v1', '1' );
			}
		}

		// Promo holds: a code used on something billed later (an invoiced
		// membership, pay at the door, book now / pay later) is held until the
		// bill is paid. gg_promo_codes.held_count + gg_promo_redemptions.status
		// (held | redeemed | released), hold_reason, held_at, released_at.
		// Every existing row is a redemption that already counted, so the
		// column default ('redeemed') and held_count = 0 are exactly right —
		// nothing to backfill. Fresh installs get them from Installer.
		if ( ! get_option( 'gather_grove_migration_promo_holds_v1' ) ) {
			if ( self::add_promo_hold_columns() ) {
				update_option( 'gather_grove_migration_promo_holds_v1', '1' );
			}
		}

		// Promote This codes on courses: a promotion's early-bird code is
		// limited to one class, so it now applies to both ways that class is
		// sold — drop-in AND whole-course enrollment (PromotionCodes::
		// APPLIES_TO). Codes made before were saved drop-in only, so an
		// early-bird code for a series was refused on the series checkout.
		// Widen each one once (applies_to only; hand-made codes are never
		// touched). Idempotent; a failed write leaves the flag unset so the
		// next load retries.
		if ( ! get_option( 'gather_grove_migration_promotion_codes_courses_v1' ) ) {
			if ( null !== PromotionCodes::widen_existing() ) {
				update_option( 'gather_grove_migration_promotion_codes_courses_v1', '1' );
			}
		}

		// Seats per use (Unreleased, Rob's decision A): how many seats one
		// redemption discounts — a group drop-in, Me + Guests, a family order,
		// added seats, a variable-quantity pack. NULL = Unlimited, which is
		// what every code did before this column (the discount ran over the
		// whole order), so existing codes keep working exactly as they did.
		// New codes start at 1 (PromoCode::create()). The ids that were here
		// are remembered so the Promo Codes list can name them once and offer
		// "Limit to 1 seat per use" (PromoSeatsNotice) — never changed silently.
		if ( ! get_option( 'gather_grove_migration_promo_seats_per_use_v1' ) ) {
			if ( self::add_promo_seats_per_use_column() ) {
				update_option( 'gather_grove_migration_promo_seats_per_use_v1', '1' );
			}
		}

		// "On packs" (Unreleased, Rob's decision 2): a code's own choice of how
		// many packs of a multi-pack order one use discounts ('one' | 'all'),
		// separate from Seats per use, which now governs people in bookings
		// only. Each existing code keeps exactly what 1.231.1 did with it:
		// Unlimited seats → every pack, a number → one pack (see
		// PromoCode::legacy_pack_scope()). Runs after the seats column exists.
		if ( get_option( 'gather_grove_migration_promo_seats_per_use_v1' ) && ! get_option( 'gather_grove_migration_promo_pack_scope_v1' ) ) {
			if ( self::add_promo_pack_scope_column() ) {
				update_option( 'gather_grove_migration_promo_pack_scope_v1', '1' );
			}
		}

		// Free codes cover 1 seat (Unreleased, Rob's decision 1): every
		// existing 100%-off code still on Unlimited seats switches to 1 seat
		// (and one pack) per use — once. Group-discount and Promote This codes
		// are left alone, as are partial discounts. The ids are remembered so
		// the Promo Codes list can say so and offer "Make Unlimited again"
		// (PromoFreeSeatsNotice). Runs after the pack column exists so the
		// pack choice it writes is not overwritten.
		if ( get_option( 'gather_grove_migration_promo_pack_scope_v1' ) && ! get_option( 'gather_grove_migration_promo_free_one_seat_v1' ) ) {
			if ( null !== \GatherGrove\Booking\Admin\Pages\PromoFreeSeatsNotice::migrate() ) {
				update_option( 'gather_grove_migration_promo_free_one_seat_v1', '1' );
			}
		}

		// Appointments A3 (several providers per service): the
		// gg_service_providers table and gg_availability.instructor_id
		// (dbDelta), the session key widened to (service, provider, start) so
		// two providers can each take the 10:00, and each service's current
		// provider copied into its list. No behaviour changes until the engine
		// reads the list.
		if ( ! get_option( 'gather_grove_migration_a3_providers_v1' ) ) {
			if ( self::migrate_a3_providers() ) {
				update_option( 'gather_grove_migration_a3_providers_v1', '1' );
			}
		}

		// A renewal discount on a membership (1.237.0): what a recurring promo
		// code or Stripe coupon takes off every renewal, and when it ends. NULL
		// means none, which is right for every row until the next sync — the
		// webhook fills it on the next renewal or subscription update.
		if ( ! get_option( 'gather_grove_migration_renewal_discount_v1' ) ) {
			if ( self::add_renewal_discount_columns() ) {
				update_option( 'gather_grove_migration_renewal_discount_v1', '1' );
			}
		}

		// Who pays for each membership (1.239.0,
		// docs/household-payer-billing-spec.md §3.1): gg_client_packages.
		// payer_client_id, backfilled from whose Stripe customer each
		// membership is actually on. Records today's reality — nothing about
		// the money moves.
		if ( ! get_option( 'gather_grove_migration_membership_payer_v1' ) ) {
			if ( self::add_membership_payer_column() ) {
				update_option( 'gather_grove_migration_membership_payer_v1', '1' );
			}
		}

		// Adults who joined a household by accepting an invite are "Billed
		// separately" (1.240.0, docs/household-payer-billing-spec.md Q3) —
		// the stamp the link paths now write, applied to links made before
		// it. Moves no money: it decides who pays for memberships started
		// from now on. The one deliberate exception to rule 190's "never
		// backfill".
		if ( ! get_option( 'gather_grove_migration_invited_adults_billed_separately_v1' ) ) {
			if ( self::stamp_invited_adults_billed_separately() ) {
				update_option( 'gather_grove_migration_invited_adults_billed_separately_v1', '1' );
			}
		}

		// The membership re-home journal (1.241.0, docs/household-payer-
		// billing-spec.md §5.9, step 3): creates gg_billing_rehomes on existing
		// installs. dbDelta is idempotent; nothing to backfill — no membership
		// has ever been re-homed before this release.
		if ( ! get_option( 'gather_grove_migration_billing_rehomes_v1' ) ) {
			Installer::install_tables();
			update_option( 'gather_grove_migration_billing_rehomes_v1', '1' );
		}

		// Front Desk refund requests (docs/front-desk-spec.md §5.4): creates
		// gg_refund_requests on existing installs. dbDelta is idempotent;
		// nothing to backfill.
		if ( ! get_option( 'gather_grove_migration_refund_requests_v1' ) ) {
			Installer::install_tables();
			update_option( 'gather_grove_migration_refund_requests_v1', '1' );
		}

		// v2: the open_key column + its UNIQUE key (one open request per item,
		// enforced by the database). dbDelta adds both; open rows are stamped
		// so they count. A site with two open requests for one item (possible
		// before v2) keeps the newer one stamped and the older unstamped.
		if ( ! get_option( 'gather_grove_migration_refund_requests_v2' ) ) {
			Installer::install_tables();
			self::stamp_open_refund_requests();
			update_option( 'gather_grove_migration_refund_requests_v2', '1' );
		}

		// Access & money B2 (1.249.0, rule 213): the PaymentIntent behind a
		// ledger row, so a refund made in the Stripe Dashboard finds the
		// membership charge it came off (a membership row's stripe_id is the
		// `sub_…` / `in_…`, never the payment). NULL on every existing row —
		// the webhook backfills a row the first time a refund needs it. And
		// a desk refund request's "End their access too".
		if ( ! get_option( 'gather_grove_migration_refund_engine_v1' ) ) {
			if ( self::add_refund_engine_columns() ) {
				update_option( 'gather_grove_migration_refund_engine_v1', '1' );
			}
		}

		// Access & money B4 (1.250.0, rule 214): gg_disputes on existing
		// installs — chargebacks reported by Stripe. dbDelta is idempotent;
		// nothing to backfill (Booking heard no dispute before this release).
		if ( ! get_option( 'gather_grove_migration_disputes_v1' ) ) {
			Installer::install_tables();
			update_option( 'gather_grove_migration_disputes_v1', '1' );
		}

		// Space rentals (rule 232): gg_space_rentals on existing installs.
		// dbDelta is idempotent; nothing to backfill — no room was rented
		// through Booking before this release.
		if ( ! get_option( 'gather_grove_migration_space_rentals_v1' ) ) {
			Installer::install_tables();
			update_option( 'gather_grove_migration_space_rentals_v1', '1' );
		}

		// Rental agreement + time-band pricing (1.274.0, rule 242): the
		// signature columns and the after-hours fee on gg_space_rentals.
		// NULL / 0.00 on every existing row — nothing was ever signed and no
		// fee was ever priced before this release.
		if ( ! get_option( 'gather_grove_migration_space_rental_agreement_v1' ) ) {
			// dbDelta adds the sign_token_hash KEY; the SHOW COLUMNS pass
			// (rule 26) verifies every column landed.
			Installer::install_tables();
			if ( self::add_space_rental_agreement_columns() ) {
				update_option( 'gather_grove_migration_space_rental_agreement_v1', '1' );
			}
		}

		// Sessions the generator rolled forward for a demo class before
		// 1.242.1 carry is_demo = 0 (rule 195). Re-flag that tail to match
		// the class's own demo sessions. Never touches a live-flagged class
		// or a session a real client has booked.
		if ( ! get_option( 'gather_grove_migration_generated_demo_sessions_v1' ) ) {
			if ( self::reflag_generated_demo_sessions() ) {
				update_option( 'gather_grove_migration_generated_demo_sessions_v1', '1' );
			}
		}

		// Desk notes (Front Desk Phase 2): a note on a client that the Front
		// Desk role and managers both read and write — unlike internal_notes,
		// which stays manager-only. Nothing to backfill.
		if ( ! get_option( 'gather_grove_migration_client_desk_notes_v1' ) ) {
			if ( self::add_client_desk_notes_columns() ) {
				update_option( 'gather_grove_migration_client_desk_notes_v1', '1' );
			}
		}

		// A client's date of birth lived in two columns that nothing kept in
		// step (rule 209): My Account and the admin profile wrote `birthday`,
		// the household screens and Migrate wrote `date_of_birth` — and the
		// age / billing rules read only `date_of_birth`. Every write now sets
		// both; this copies each into the other once. Where both are set and
		// differ, `birthday` wins — it is what birthday emails already used
		// (COALESCE( birthday, date_of_birth )).
		if ( ! get_option( 'gather_grove_migration_dob_columns_agree_v1' ) ) {
			if ( self::make_dob_columns_agree() ) {
				update_option( 'gather_grove_migration_dob_columns_agree_v1', '1' );
			}
		}

		// Dates of birth zeroed by the admin profile save (1.286.2, audit
		// 2026-11 round two, R2-H2): `date_of_birth` was written with an
		// integer format and became 0000-00-00 on every save. The save is
		// fixed; this copies the birthday back once.
		if ( ! get_option( 'gather_grove_migration_repair_zeroed_dob_v1' ) ) {
			\GatherGrove\Booking\Services\ClientService::repair_zeroed_dates_of_birth();
			update_option( 'gather_grove_migration_repair_zeroed_dob_v1', '1' );
		}

		// Guest rows that became accounts (1.286.1, audit 2026-11 H4): until
		// now a named guest who later signed up had their login written onto
		// the buyer's guest row, inside the buyer's household. Those accounts
		// are released once; from this version the reclaim skips guest rows.
		if ( ! get_option( 'gather_grove_migration_release_claimed_guests_v1' ) ) {
			\GatherGrove\Booking\Services\ClientService::release_claimed_guest_rows();
			update_option( 'gather_grove_migration_release_claimed_guests_v1', '1' );
		}

		// Member deletion (1.252.0, rule 216): a client row whose member was
		// deleted is sealed — `member_deleted_at` set — so a later sign-up
		// with the same email starts a fresh row instead of silently
		// inheriting the old notes, credit and household (audit ID-8).
		// Nothing to backfill: rows orphaned before this release can't be
		// told apart from guest rows, and keep today's behaviour.
		if ( ! get_option( 'gather_grove_migration_client_member_deleted_v1' ) ) {
			if ( self::add_client_member_deleted_column() ) {
				update_option( 'gather_grove_migration_client_member_deleted_v1', '1' );
			}
		}

		// Ongoing class memberships (1.266.0): the session a member chose to
		// start at, so auto-enroll books nothing before it. NULL = from the
		// day they joined, which is every membership sold before this.
		if ( ! get_option( 'gather_grove_migration_client_package_starts_on_v1' ) ) {
			if ( self::add_client_package_starts_on_column() ) {
				update_option( 'gather_grove_migration_client_package_starts_on_v1', '1' );
			}
		}

		// Packs valid for a calendar month / fixed dates (1.289.0, rule 250):
		// 1 = the pack covers classes held between starts_on and expires_at.
		// 0 (every pack sold before this) = the old booking-time rule.
		if ( ! get_option( 'gather_grove_migration_client_package_date_window_v1' ) ) {
			if ( self::add_client_package_date_window_column() ) {
				update_option( 'gather_grove_migration_client_package_date_window_v1', '1' );
			}
		}

		// Open balances (1.270.0, rule 238): what a pack sold part-paid at the
		// desk was agreed to cost. NULL = not a balance pack, which is every
		// pack sold before this.
		if ( ! get_option( 'gather_grove_migration_client_package_amount_due_v1' ) ) {
			if ( self::add_client_package_amount_due_column() ) {
				update_option( 'gather_grove_migration_client_package_amount_due_v1', '1' );
			}
		}

		// Season registration fees (1.271.0, rule 239): gg_season_fees on
		// existing installs. Nothing to backfill — SeasonFee::sync() writes
		// the rows once the studio turns the fee on.
		if ( ! get_option( 'gather_grove_migration_season_fees_v1' ) ) {
			Installer::install_tables();
			update_option( 'gather_grove_migration_season_fees_v1', '1' );
		}

		// Expiring client documents (1.272.0, rule 240): the date a stored
		// document (a medical certificate) stops being valid. NULL = never
		// expires, which is every document uploaded before this.
		// …and the document access log (same release): created on existing
		// installs, nothing to backfill.
		if ( ! get_option( 'gather_grove_migration_document_access_log_v1' ) ) {
			Installer::install_tables();
			update_option( 'gather_grove_migration_document_access_log_v1', '1' );
		}
		if ( ! get_option( 'gather_grove_migration_client_document_expires_on_v1' ) ) {
			if ( self::add_client_document_expires_on_column() ) {
				update_option( 'gather_grove_migration_client_document_expires_on_v1', '1' );
			}
		}

		// Optional consents (rule 247): the answers table. Created on
		// existing installs; nothing to backfill.
		if ( ! get_option( 'gather_grove_migration_opt_consent_answers_v1' ) ) {
			Installer::install_tables();
			update_option( 'gather_grove_migration_opt_consent_answers_v1', '1' );
		}

		// Course gifts (rule 253): a gift card tied to a package + its linked
		// promo code, and a send date for the recipient email. NULL = a plain
		// gift card sent at purchase, which is every card sold before this.
		if ( ! get_option( 'gather_grove_migration_gift_card_course_cols_v1' ) ) {
			if ( self::add_gift_card_course_columns() ) {
				update_option( 'gather_grove_migration_gift_card_course_cols_v1', '1' );
			}
		}

		// Role definitions (rule 169): Studio Director + the catalog / waiver
		// caps on administrator, gg_admin and gg_studio_director. Keyed on
		// Capabilities::ROLES_VERSION, so a role change reaches sites that
		// UPDATE — register_roles() runs on activation only and add_role()
		// is a no-op on an existing role. Additive; never removes a cap.
		Capabilities::maybe_sync_roles();

		// Flush rewrite rules when GATHER_GROVE_REWRITE_VERSION bumps. Runs at
		// init priority 20, after Frontend::register_rewrite_rules() at priority
		// 10, so new rules are registered before the flush rebuilds WP's cache.
		self::maybe_flush_rewrite_rules();

		// Keep `gather_grove_version` option in sync with the code constant.
		// Installer::activate() only fires on activation, not on plugin update,
		// so without this sync the option stays pinned to whatever version was
		// installed originally and causes a spurious mismatch warning on the
		// System Status page.
		if ( defined( 'GATHER_GROVE_VERSION' )
			&& get_option( 'gather_grove_version' ) !== GATHER_GROVE_VERSION
		) {
			update_option( 'gather_grove_version', GATHER_GROVE_VERSION );
		}
	}

	/**
	 * For each `notice_default` email callout whose Extra Info was saved
	 * blank, store the default text (see the migration comment in
	 * maybe_upgrade()). Never-saved entries are left alone — the sender
	 * already shows the default for those — and saved text is never touched.
	 */
	public static function seed_email_notice_defaults(): void {
		$option = get_option( 'gather_grove_email', [] );
		if ( ! is_array( $option ) || ! is_array( $option['templates'] ?? null ) ) {
			return;
		}

		$changed = false;
		foreach ( \GatherGrove\Booking\Admin\Settings\EmailSettings::get_template_keys() as $key => $info ) {
			if ( empty( $info['notice_default'] ) || ! is_array( $option['templates'][ $key ] ?? null ) ) {
				continue;
			}
			$entry = $option['templates'][ $key ];
			if ( array_key_exists( 'extra_info', $entry ) && '' === trim( (string) $entry['extra_info'] ) ) {
				$option['templates'][ $key ]['extra_info'] = \GatherGrove\Booking\Admin\Settings\EmailSettings::default_notice( (string) $key );
				$changed = true;
			}
		}

		if ( $changed ) {
			update_option( 'gather_grove_email', $option );
		}
	}

	/**
	 * Adds the three secondary keys gg_attendance always needed:
	 *   KEY booking_id (booking_id)          — the no-show follow-up probe.
	 *   KEY client_status (client_id,status) — "how many has this client
	 *                                          attended" (milestones, listeners).
	 *   KEY status_created (status,created_at) — Reports' attendance windows.
	 *
	 * @return bool True when all three keys are present (already-present
	 *              counts as success). False on a DB error so the migration
	 *              retries on the next load.
	 */
	private static function add_attendance_indexes(): bool {
		$table = DbTables::attendance();

		return self::ensure_index( $table, 'booking_id', 'booking_id', 'attendance' )
			&& self::ensure_index( $table, 'client_status', 'client_id,status', 'attendance' )
			&& self::ensure_index( $table, 'status_created', 'status,created_at', 'attendance' );
	}

	/**
	 * KEY related (related_type,related_id) on gg_notifications_log — what
	 * the reminder sweep's NOT EXISTS probe and every "was X already notified
	 * about Y" read filter on.
	 */
	private static function add_notifications_log_related_index(): bool {
		return self::ensure_index( DbTables::notifications_log(), 'related', 'related_type,related_id', 'notifications_log' );
	}

	/**
	 * SHOW INDEX guarded ADD KEY (rule 26's index-shaped sibling — the same
	 * pattern add_household_schema() uses for idx_household_parent).
	 *
	 * @param string $table    Fully-prefixed table name.
	 * @param string $key_name Index name to look for / create.
	 * @param string $columns  Column list as it appears in ADD KEY (…).
	 * @param string $context  Log label.
	 * @return bool False on a DB error; true when the key exists afterwards.
	 */
	private static function ensure_index( string $table, string $key_name, string $columns, string $context ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$has_idx = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, $key_name ) );
		if ( ! empty( $has_idx ) ) {
			return true;
		}

		// The key name and column list are plugin constants, never input;
		// each caller above is a literal statement per index.
		switch ( $key_name . '|' . $columns ) {
			case 'booking_id|booking_id':
				$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD KEY booking_id (booking_id)', $table ) );
				break;
			case 'client_status|client_id,status':
				$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD KEY client_status (client_id,status)', $table ) );
				break;
			case 'status_created|status,created_at':
				$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD KEY status_created (status,created_at)', $table ) );
				break;
			case 'related|related_type,related_id':
				$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD KEY related (related_type,related_id)', $table ) );
				break;
			case 'idx_payer_status|payer_client_id,status':
				$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD KEY idx_payer_status (payer_client_id,status)', $table ) );
				break;
			case 'idx_stripe_pi|stripe_payment_intent_id':
				$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD KEY idx_stripe_pi (stripe_payment_intent_id)', $table ) );
				break;
			default:
				Logger::error( 'Index migration: unknown index requested', [ 'table' => $table, 'key' => $key_name ] );
				return false;
		}

		if ( $wpdb->last_error ) {
			Logger::error(
				'Index migration: ADD KEY failed',
				[ 'context' => $context, 'table' => $table, 'key' => $key_name, 'error' => $wpdb->last_error ]
			);
			return false;
		}

		Logger::info( 'Index migration: added key', [ 'context' => $context, 'table' => $table, 'key' => $key_name ] );

		return true;
	}

	/**
	 * wp.org compliance prefix rename (review T5): gg_ -> gather_grove_.
	 *
	 * One-shot, value-preserving copy of every legacy gg_ OPTION and the three
	 * onboarding USER-meta keys to their gather_grove_ names, then deletes the
	 * old keys. Runs FIRST in maybe_upgrade() so the gather_grove_migration_*
	 * the copied values — otherwise completed-migration flags would read as
	 * unset and non-idempotent backfills would re-run.
	 *
	 * Data-bearing identifiers (CPT/taxonomy slugs, {prefix}gg_ tables,
	 * post-meta, capabilities) are intentionally NOT renamed. The
	 * DbTables::RENAME_MIGRATION_FLAG option is also excluded (see its docblock)
	 * because is_renamed() reads it before this migration can run. See
	 * docs/wporg-review-log/prefix-rename-plan.md.
	 *
	 * Idempotent: guarded by its own gather_grove_-named flag, so it never
	 * re-runs and never itself carries a gg_ name. Fresh installs are a no-op.
	 */
	private static function migrate_prefix_rename_v1(): void {
		if ( get_option( 'gather_grove_migration_prefix_rename_v1' ) ) {
			return;
		}

		global $wpdb;

		// 1) Completed-migration flags: gg_migration_* -> gather_grove_migration_*.
		//    Excludes gg_migration_table_rename_v1 (DbTables reads it pre-init:20).
		$legacy_flags = $wpdb->get_col(
			"SELECT option_name FROM {$wpdb->options}
			 WHERE option_name LIKE 'gg\\_migration\\_%'
			   AND option_name <> 'gg_migration_table_rename_v1'"
		);
		foreach ( (array) $legacy_flags as $old_key ) {
			$new_key = 'gather_grove_' . substr( (string) $old_key, 3 );
			if ( null === get_option( $new_key, null ) ) {
				update_option( $new_key, get_option( $old_key ), false );
			}
			delete_option( $old_key );
		}

		
		
		$standalone = array(
			'gg_brand_variables_initialized',
			'gg_demo_suppressed_mail',
			'gg_starter_conditions_flush_pending',
		);
		foreach ( $standalone as $old_key ) {
			$value = get_option( $old_key, null );
			if ( null !== $value ) {
				update_option( 'gather_grove_' . substr( $old_key, 3 ), $value, false );
				delete_option( $old_key );
			}
		}

		// 3) Onboarding USER-meta — rename meta_key in place (per-admin UI state).
		$user_meta = array(
			'gg_onboarding_dismissed',
			'gg_onboarding_force_show',
			'gg_onboarding_tour_state',
		);
		foreach ( $user_meta as $old_meta ) {
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->usermeta} SET meta_key = %s WHERE meta_key = %s",
					'gather_grove_' . substr( $old_meta, 3 ),
					$old_meta
				)
			);
		}

		update_option( 'gather_grove_migration_prefix_rename_v1', '1', false );
	}

	/**
	 * wp.org compliance prefix rename, round 2 (review round 4): the last
	 * stored-state key with a short gg prefix — the queued-gift-welcome user
	 * meta (rule 86) — renamed in place so an in-flight gift straddling the
	 * upgrade still gets its welcome email flushed at payment settle.
	 *
	 * Idempotent: the meta_key UPDATE matches nothing on a second run, and the
	 * flag guard skips it entirely.
	 */
	private static function migrate_prefix_rename_v2(): void {
		if ( get_option( 'gather_grove_migration_prefix_rename_v2' ) ) {
			return;
		}

		global $wpdb;

		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->usermeta} SET meta_key = %s WHERE meta_key = %s",
				'_gather_grove_gift_welcome_pending',
				'_gg_gift_welcome_pending'
			)
		);

		update_option( 'gather_grove_migration_prefix_rename_v2', '1', false );
	}

	/**
	 * Map of every registered key the round-3 rename moves. Single source of
	 * truth for the migration below and for the Elementor-leftover scan that
	 * drives the upgrade notice, so the two can never disagree about what
	 * changed.
	 *
	 * @return array<string, string> old key => new key
	 */
	public static function prefix_rename_v3_map(): array {
		$keys = array(
			// Post types.
			'gg_class', 'gg_instructor', 'gg_location', 'gg_room',
			'gg_service', 'gg_package', 'gg_invoice', 'gg_waiver',
			// Taxonomies.
			'gg_class_type', 'gg_class_level', 'gg_class_category', 'gg_class_age',
		);

		$map = array();
		foreach ( $keys as $old ) {
			$map[ $old ] = 'ggrove_' . substr( $old, 3 );
		}

		return $map;
	}

	/**
	 * wp.org compliance prefix rename, round 3 (review round 7): the 8 post
	 * types and 4 taxonomies move from `gg_` to `ggrove_`.
	 *
	 * Rounds 1 and 2 renamed the identifiers nothing had stored. This one is
	 * different — a post type key lives in `wp_posts.post_type` on every row a
	 * studio has ever created, so the code rename alone would leave a site with
	 * classes it can no longer see. The two UPDATEs below are what keep the
	 * content attached to the plugin that registers it.
	 *
	 * The reviewer counted exactly these 12. Post meta, capabilities and tables
	 * are NOT renamed and are not in the flagged set: they carry studio
	 * configuration, and the guidelines discourage renames that destroy it.
	 *
	 * What this CANNOT reach, by design: Elementor stores post-type keys inside
	 * the serialized `_elementor_data` of Theme Builder conditions and Loop Grid
	 * queries. Rewriting another plugin's storage format is a worse risk than
	 * the one it fixes, so those are surfaced to the studio instead — see
	 * Admin\Notices\PrefixRenameNotice.
	 *
	 * Idempotent: each UPDATE matches nothing on a second run, and the flag
	 * guard skips it entirely. On a fresh install it runs once and moves zero
	 * rows, which is the correct no-op — there is nothing keyed `gg_` yet.
	 */
	private static function migrate_prefix_rename_v3(): void {
		if ( get_option( 'gather_grove_migration_prefix_rename_v3' ) ) {
			return;
		}

		global $wpdb;

		$map      = self::prefix_rename_v3_map();
		$posts    = 0;
		$terms    = 0;
		$menu_its = 0;

		foreach ( $map as $old => $new ) {
			// Posts. Covers every status including trash and auto-drafts —
			// a trashed class the studio later restores must still be a class.
			$posts += (int) $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->posts} SET post_type = %s WHERE post_type = %s",
					$new,
					$old
				)
			);

			// Terms. wp_term_relationships keys off term_taxonomy_id, so every
			// existing class-to-category assignment follows this automatically.
			$terms += (int) $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->term_taxonomy} SET taxonomy = %s WHERE taxonomy = %s",
					$new,
					$old
				)
			);

			// Nav menu items pointing at one of our archives or singles store
			// the key in _menu_item_object. Missed, the menu entry silently
			// stops resolving — a broken link in the site's main navigation.
			$menu_its += (int) $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->postmeta} SET meta_value = %s
					 WHERE meta_key = '_menu_item_object' AND meta_value = %s",
					$new,
					$old
				)
			);
		}

		// The rows changed underneath WordPress's object cache; stale entries
		// would keep reporting the old post_type for the rest of this request.
		wp_cache_flush();

		Logger::info(
			'Prefix rename v3 complete — CPT + taxonomy keys moved to ggrove_',
			array(
				'posts_moved'      => $posts,
				'terms_moved'      => $terms,
				'menu_items_moved' => $menu_its,
			)
		);

		update_option( 'gather_grove_migration_prefix_rename_v3', '1', false );
	}

	/**
	 * Compares the stored rewrite version against GATHER_GROVE_REWRITE_VERSION
	 * and flushes rewrite rules if they differ. Bump the constant in
	 * gather-grove-booking.php whenever a release adds, removes, or changes a
	 * rewrite rule so existing installs regenerate WP's rule cache.
	 */

	/**
	 * v0.7.119 — Move studio_name + studio_logo_id from gather_grove_general
	 * to the new gather_grove_branding option. One-shot; readers swap to
	 * branding.* keys in the same release. After this runs the General tab
	 * no longer carries those two values.
	 *
	 * Idempotent: when general has neither key, this is a no-op. Pre-existing
	 * values in gather_grove_branding are preserved (we don't overwrite if
	 * the studio somehow already saved the new tab before the migration
	 * fired — won't happen in practice but cheap insurance).
	 */
	private static function migrate_branding_settings_v1(): void {
		$general = get_option( 'gather_grove_general', [] );
		if ( ! is_array( $general ) ) {
			return;
		}

		$has_name = array_key_exists( 'studio_name', $general );
		$has_logo = array_key_exists( 'studio_logo_id', $general );

		if ( ! $has_name && ! $has_logo ) {
			return;
		}

		$branding = get_option( 'gather_grove_branding', [] );
		if ( ! is_array( $branding ) ) {
			$branding = [];
		}

		if ( $has_name && ! isset( $branding['studio_name'] ) ) {
			$name = sanitize_text_field( (string) $general['studio_name'] );
			if ( '' !== $name ) {
				$branding['studio_name'] = $name;
			}
		}

		if ( $has_logo && ! isset( $branding['studio_logo_id'] ) ) {
			$logo_id = absint( $general['studio_logo_id'] );
			if ( $logo_id > 0 ) {
				$branding['studio_logo_id'] = $logo_id;
			}
		}

		update_option( 'gather_grove_branding', $branding );

		unset( $general['studio_name'], $general['studio_logo_id'] );
		update_option( 'gather_grove_general', $general );

		Logger::info( 'Branding settings migrated from general → branding', [
			'studio_name_migrated' => $has_name,
			'studio_logo_migrated' => $has_logo,
		] );
	}

	/**
	 * v1.0 rename — moves the private client-documents tree from
	 * uploads/gather-grove/client-docs to uploads/gather-grove-booking/
	 * client-docs so it matches DocumentService::get_storage_root()'s new
	 * base. DB `filename` values are relative (UUID only), so moving the
	 * directory is sufficient — no row rewrite.
	 *
	 * Returns true when the migration is complete (moved, already done, or
	 * nothing to move). Returns false on a transient failure (uploads dir
	 * unresolved, or a failed move) so the caller leaves the flag unstamped
	 * and the migration retries on the next page load. Idempotent.
	 */
	private static function migrate_client_docs_path_v1(): bool {
		$upload_dir = wp_upload_dir();
		if ( ! empty( $upload_dir['error'] ) || empty( $upload_dir['basedir'] ) ) {
			return false; // Uploads dir unavailable — retry next load.
		}

		$basedir  = trailingslashit( $upload_dir['basedir'] );
		$old_root = $basedir . 'gather-grove/client-docs';
		$new_root = $basedir . 'gather-grove-booking/client-docs';

		// Nothing to move — fresh install, or no document was ever uploaded.
		if ( ! is_dir( $old_root ) ) {
			return true;
		}

		// New root already populated (a re-run, or a doc was uploaded after
		// the path flip but before this migration fired). Leave it as-is; the
		// deny-all .htaccess is re-issued lazily by get_storage_root().
		if ( is_dir( $new_root ) ) {
			Logger::warning( 'client-docs migration: destination already exists, skipping move', [
				'old' => $old_root,
				'new' => $new_root,
			] );
			return true;
		}

		// Ensure the gather-grove-booking parent exists before the move.
		wp_mkdir_p( $basedir . 'gather-grove-booking' );

		// Atomic rename — both live on the same filesystem under uploads/.
		if ( ! @rename( $old_root, $new_root ) ) { // phpcs:ignore WordPress.PHP.NoSilentErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename -- atomic directory move on the same filesystem; WP_Filesystem has no equivalent.
			Logger::error( 'client-docs migration: rename failed', [
				'old' => $old_root,
				'new' => $new_root,
			] );
			return false; // Retry next load.
		}

		// Re-issue the deny-all .htaccess in case it didn't travel.
		if ( ! file_exists( $new_root . '/.htaccess' ) ) {
			file_put_contents( $new_root . '/.htaccess', "deny from all\n" );
		}

		// Remove the now-empty legacy parent if nothing else lives there.
		@rmdir( $basedir . 'gather-grove' ); // phpcs:ignore WordPress.PHP.NoSilentErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- best-effort cleanup of empty legacy dir; WP_Filesystem cannot rmdir.

		Logger::info( 'client-docs storage path migrated', [
			'from' => $old_root,
			'to'   => $new_root,
		] );

		return true;
	}

	private static function maybe_flush_rewrite_rules(): void {
		$current = defined( 'GATHER_GROVE_REWRITE_VERSION' )
			? (string) GATHER_GROVE_REWRITE_VERSION
			: '1';
		$stored  = (string) get_option( 'gather_grove_rewrite_version', '0' );

		if ( $stored === $current ) {
			return;
		}

		flush_rewrite_rules( false );
		update_option( 'gather_grove_rewrite_version', $current );

		Logger::info( 'Rewrite rules flushed on version bump', [
			'from' => $stored,
			'to'   => $current,
		] );
	}

	/**
	 * Adds is_overridden column to gg_sessions for per-session manual edits.
	 *
	 * Uses SHOW COLUMNS pattern per CLAUDE.md Rule 26. Returns false if the
	 * ALTER silently fails — caller must skip setting the flag so the
	 * migration retries next page load.
	 */
	private static function add_session_is_overridden_column(): bool {
		return self::apply_column_migration( DbTables::sessions(), [
			'is_overridden' => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_substitute`',
		], 'Session is_overridden' );
	}

	/**
	 * Adds end_datetime column to gg_sessions if missing.
	 *
	 * Uses SHOW COLUMNS pattern per CLAUDE.md Rule 27. The column also exists in
	 * Installer::install_tables(), so this is a safety net for older installs.
	 * Returns false if the ALTER silently fails.
	 */
	private static function add_session_end_datetime(): bool {
		return self::apply_column_migration( DbTables::sessions(), [
			'end_datetime' => 'DATETIME NULL',
		], 'Session end_datetime' );
	}

	/**
	 * Adds the ecosystem-bridge columns to gg_sessions reserved for the
	 * Courses + Communities handshakes per
	 * ../gather-grove-core/docs/bundle-handshakes.md §2.2 / §2.3 / §2.4 /
	 * §2.5 / §2.7. All NULL today — populated by sibling plugins when
	 * they ship. Booking 1.0 owns the columns so no production schema
	 * migration is needed at that point.
	 *
	 * - course_lesson_id   — §2.3 / §2.2 (Courses lesson FK)
	 * - cohort_id          — §2.2 (Courses cohort FK)
	 * - cohort_position    — §2.5 (Cohort-aware drip position index)
	 * - recording_url      — §2.4 (Recording-watch URL)
	 * - pre_class_space_id — §2.7 (Communities pre-class lobby FK)
	 */
	private static function add_session_ecosystem_bridge_columns(): bool {
		return self::apply_column_migration( DbTables::sessions(), [
			'course_lesson_id'   => 'BIGINT UNSIGNED NULL',
			'cohort_id'          => 'BIGINT UNSIGNED NULL',
			'cohort_position'    => 'INT UNSIGNED NULL',
			'recording_url'      => 'VARCHAR(500) NULL',
			'pre_class_space_id' => 'BIGINT UNSIGNED NULL',
		], 'Session ecosystem bridge columns' );
	}

	/**
	 * Adds the Zoom meeting id column to gg_sessions (Zoom v1).
	 *
	 * NULL = no plugin-created Zoom meeting on this session. Non-NULL marks
	 * the session's virtual_url as plugin-generated, so ZoomMeetingService
	 * can safely DELETE/PATCH the meeting on cancel/reschedule and never
	 * touches a studio-entered custom link.
	 */
	private static function add_session_zoom_meeting_id_column(): bool {
		return self::apply_column_migration( DbTables::sessions(), [
			'zoom_meeting_id' => 'BIGINT UNSIGNED NULL',
		], 'Session zoom_meeting_id column' );
	}

	/**
	 * Adds gg_sessions.virtual_url_source (regular meeting room). See
	 * OnlineLinkResolver for the values; NULL = written before the column.
	 */
	/**
	 * Adds cancellation_reason / cancelled_at / cancelled_by to gg_sessions
	 * (1.201.0, rule 172). SHOW COLUMNS pattern (rule 26); false leaves the
	 * flag unset so the migration retries on the next load.
	 */
	private static function add_session_cancellation_columns(): bool {
		return self::apply_column_migration( DbTables::sessions(), [
			'cancellation_reason' => 'TEXT NULL AFTER `notes`',
			'cancelled_at'        => 'DATETIME NULL AFTER `cancellation_reason`',
			'cancelled_by'        => 'BIGINT UNSIGNED NULL AFTER `cancelled_at`',
		], 'Session cancellation columns' );
	}

	/**
	 * Adds gg_promo_redemptions.enrollment_id (1.218.0 — promo codes on
	 * courses). SHOW COLUMNS pattern (rule 26) via apply_column_migration();
	 * false leaves the flag unset so the migration retries on the next load.
	 */
	private static function add_promo_redemption_enrollment_column(): bool {
		return self::apply_column_migration( DbTables::promo_redemptions(), [
			'enrollment_id' => 'BIGINT UNSIGNED NULL AFTER `client_package_id`',
		], 'Promo redemption enrollment_id column' );
	}

	/**
	 * Adds the promo-hold columns (SHOW COLUMNS pattern, rule 26). Both tables
	 * must succeed; false leaves the flag unset so the next load retries.
	 */
	/**
	 * Adds gg_promo_codes.seats_per_use (NULL = Unlimited, the behaviour every
	 * existing code had) and records which codes existed, for the one-time
	 * "these codes discount every seat" notice. Runs on the first load after
	 * the update — before anyone can save a code — so every NULL row then is
	 * a code made before seat limits existed (new codes are created at 1).
	 * The list is written once; dbDelta adding the column first (an older
	 * install catching up) changes nothing here.
	 */
	private static function add_promo_seats_per_use_column(): bool {
		global $wpdb;

		$ok = self::apply_column_migration( DbTables::promo_codes(), [
			'seats_per_use' => 'SMALLINT UNSIGNED NULL AFTER `min_quantity`',
		], 'Promo seats per use' );
		if ( ! $ok ) {
			return false;
		}

		if ( false === get_option( \GatherGrove\Booking\Admin\Pages\PromoSeatsNotice::MIGRATED_OPTION, false ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time migration read.
			$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE seats_per_use IS NULL', DbTables::promo_codes() ) );
			update_option( \GatherGrove\Booking\Admin\Pages\PromoSeatsNotice::MIGRATED_OPTION, array_map( 'intval', (array) $ids ), false );
		}

		return true;
	}

	/**
	 * Adds gg_promo_codes.pack_scope ('one' | 'all') and fills it for every
	 * existing code with what 1.231.1 did on a multi-pack order: Unlimited
	 * seats discounted every pack ('all'); a seat number capped the packs at
	 * that number, whose closest choice is one pack ('one' — never more
	 * discount than before). Idempotent: only NULL rows are filled.
	 */
	private static function add_promo_pack_scope_column(): bool {
		global $wpdb;

		$ok = self::apply_column_migration( DbTables::promo_codes(), [
			'pack_scope' => 'VARCHAR(8) NULL AFTER `seats_per_use`',
		], 'Promo pack scope' );
		if ( ! $ok ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time migration write.
		$all = $wpdb->query( $wpdb->prepare( "UPDATE %i SET pack_scope = 'all' WHERE pack_scope IS NULL AND seats_per_use IS NULL", DbTables::promo_codes() ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time migration write.
		$one = $wpdb->query( $wpdb->prepare( "UPDATE %i SET pack_scope = 'one' WHERE pack_scope IS NULL AND seats_per_use IS NOT NULL", DbTables::promo_codes() ) );

		return false !== $all && false !== $one;
	}

	private static function add_promo_hold_columns(): bool {
		$codes = self::apply_column_migration( DbTables::promo_codes(), [
			'held_count' => 'SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER `uses_count`',
		], 'Promo code held_count column' );

		$redemptions = self::apply_column_migration( DbTables::promo_redemptions(), [
			'status'      => "VARCHAR(10) NOT NULL DEFAULT 'redeemed' AFTER `redeemed_at`",
			'hold_reason' => 'VARCHAR(20) NULL AFTER `status`',
			'held_at'     => 'DATETIME NULL AFTER `hold_reason`',
			'released_at' => 'DATETIME NULL AFTER `held_at`',
		], 'Promo redemption hold columns' );

		return $codes && $redemptions;
	}

	private static function add_session_virtual_url_source_column(): bool {
		return self::apply_column_migration( DbTables::sessions(), [
			'virtual_url_source' => 'VARCHAR(20) NULL',
		], 'Session virtual_url_source column' );
	}

	/**
	 * Adds base identity columns (email, name, is_guest, created_at) to gg_clients.
	 *
	 * Uses SHOW COLUMNS pattern per CLAUDE.md Rule 27. Returns false if any
	 * expected column is still missing after attempted ALTERs — caller must
	 * skip setting the migration flag so the migration retries next page load.
	 */
	public static function add_client_base_columns(): bool {
		$to_add = [
			'email'      => 'VARCHAR(200) NULL',
			'name'       => 'VARCHAR(200) NULL',
			'is_guest'   => 'TINYINT UNSIGNED NOT NULL DEFAULT 0',
			'created_at' => 'DATETIME NULL',
		];

		return self::apply_column_migration( DbTables::clients(), $to_add, 'Client base columns' );
	}

	/**
	 * Backfills gg_clients rows for existing studio WP users so check_email
	 * and recipient-booking flows resolve to real client IDs immediately.
	 */
	public static function backfill_clients(): void {
		$users = get_users( [
			'role__in' => [ 'gg_client', 'gg_instructor', 'administrator' ],
			'fields'   => [ 'ID', 'user_email', 'display_name' ],
		] );

		$client_service = new ClientService();
		$created        = 0;

		foreach ( $users as $user ) {
			$client_id = $client_service->get_or_create( (int) $user->ID, false, 'import' );
			if ( $client_id > 0 ) {
				++$created;
			}
		}

		Logger::info( 'Backfilled gg_clients rows for existing users', [
			'processed' => count( $users ),
			'resolved'  => $created,
		] );
	}

	/**
	 * Adds the studio_credit_balance column to gg_clients (Stage 2.A of
	 * the Appointments arc). Pre-existing studios that installed before
	 * the column landed pick it up here via SHOW COLUMNS (rule 26).
	 * Default 0.00 means existing client rows start with zero balance —
	 * BalanceService handles the rest at first mutation.
	 */
	private static function add_client_desk_notes_columns(): bool {
		return self::apply_column_migration( DbTables::clients(), [
			'desk_notes'            => 'TEXT NULL',
			'desk_notes_updated_by' => 'BIGINT UNSIGNED NULL',
			'desk_notes_updated_at' => 'DATETIME NULL',
		], 'Client desk_notes' );
	}

	private static function add_client_credit_balance_column(): bool {
		return self::apply_column_migration( DbTables::clients(), [
			'studio_credit_balance' => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00',
		], 'Client studio_credit_balance' );
	}

	/**
	 * Adds the email_verified + email_verified_at columns to gg_clients
	 * (v0.7.64 email verification feature). After the columns exist,
	 * timestamp — studios upgrading shouldn't see historical clients flip
	 * to "unverified". Fresh installs from this point forward default to 0
	 * and verification flips the flag on confirm / wp_login / password_reset.
	 *
	 * Idempotent: re-running the UPDATE flips no rows after the first pass
	 * because the WHERE clause matches only email_verified=0 rows.
	 */
	private static function add_email_verified_columns(): bool {
		global $wpdb;

		$added = self::apply_column_migration( DbTables::clients(), [
			'email_verified'    => 'TINYINT(1) NOT NULL DEFAULT 0',
			'email_verified_at' => 'DATETIME NULL',
		], 'Client email_verified' );

		if ( ! $added ) {
			return false;
		}

		
		// migration runs) start at the column default of 0 and go through
		// the normal verification flow.
		$table  = DbTables::clients();
		$result = $wpdb->query( $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			"UPDATE %i SET email_verified = 1, email_verified_at = %s WHERE email_verified = 0",
			$table,
			current_time( 'mysql', true )
		) );

		if ( false === $result ) {
			Logger::error( 'Client email_verified migration: backfill UPDATE failed', [
				'table' => $table,
				'error' => $wpdb->last_error,
			] );
			return false;
		}

		Logger::info( 'Client email_verified migration: backfilled ' . (int) $result . ' rows' );
		return true;
	}

	/**
	 * Adds the custom_fields JSON column to gg_clients (v0.7.68 custom
	 * profile fields feature). NULL is the legitimate "no overrides set"
	 * state for existing rows — the admin profile form reads it via
	 * json_decode with [] as the default, so missing/null is transparent
	 * to the rendering layer.
	 *
	 * the correct "no data yet" state. Fresh INSERTs from
	 * ClientService::get_or_create continue to omit the column entirely.
	 */
	private static function add_client_custom_fields_column(): bool {
		return self::apply_column_migration( DbTables::clients(), [
			'custom_fields' => 'JSON NULL',
		], 'Client custom_fields' );
	}

	/**
	 * Adds `household_manager` to gg_clients (Co-Parent Flow, 1.121.0).
	 *
	 * A managing adult is a household MEMBER (household_parent_id = the payer)
	 * whose flag is 1. The payer themselves is never flagged — they own the
	 * household by having household_parent_id NULL, and flagging them would
	 * make two different things mean "may act for this child".
	 *
	 * 🚨 NEVER BACKFILL. `0` is not "unknown", it is the answer: nobody has
	 * been granted management yet. Stamping existing linked adults as managers
	 * would silently hand every adult ever linked to a household access to
	 * every child in it — on sites that linked adults for billing reasons
	 * alone. Management is always an explicit grant (spec §11).
	 */
	private static function add_household_manager_column(): bool {
		return self::apply_column_migration( DbTables::clients(), [
			'household_manager' => 'TINYINT(1) NOT NULL DEFAULT 0',
		], 'Household manager' );
	}

	/**
	 * Adds `household_supported` to gg_clients (Supported adults, 1.168.0).
	 *
	 * A supported adult is a household MEMBER with their own login whose flag
	 * is 1, meaning the household's caregiving adults (the payer and every
	 * manager) may book and act for them. It is the exact mirror of
	 * `household_manager`: that flag points agency outward from its holder,
	 * this one points agency inward at them.
	 *
	 * 🚨 NEVER BACKFILL, and the reason is sharper here than for managers.
	 * Stamping existing linked adults as supported would hand every payer
	 * booking agency over every adult ever linked to their household — on
	 * sites that linked adults for billing reasons alone, and in the one
	 * direction the 1.121.0 asymmetry fix deliberately closed. `0` is the
	 * answer, not a gap: nobody has consented yet. See spec §12.
	 */
	private static function add_household_supported_column(): bool {
		return self::apply_column_migration( DbTables::clients(), [
			'household_supported' => 'TINYINT(1) NOT NULL DEFAULT 0',
		], 'Household supported adult' );
	}

	/**
	 * Adds `household_billed_separately` to gg_clients (1.238.0). NULL = never
	 * set, which `ClientService::billing_contact_client_id()` answers with the
	 * 1.236.0 birthday rule; 0 = billing goes to the household payer; 1 = to
	 * the member. Existing rows stay NULL — see `maybe_upgrade()`.
	 */
	private static function add_household_billed_separately_column(): bool {
		return self::apply_column_migration( DbTables::clients(), [
			'household_billed_separately' => 'TINYINT(1) NULL DEFAULT NULL',
		], 'Household billed separately' );
	}

	/**
	 * Adds `member_deleted_at` to gg_clients (1.252.0, rule 216): when the
	 * member's WordPress account was deleted. NULL on every existing row.
	 */
	private static function add_client_member_deleted_column(): bool {
		return self::apply_column_migration( DbTables::clients(), [
			'member_deleted_at' => 'DATETIME NULL DEFAULT NULL',
		], 'Client member_deleted_at' );
	}

	/**
	 * Adds `requested_by_client_id` to gg_membership_requests (1.169.0).
	 *
	 * Splits the two questions the `client_id` column had been answering at
	 * once: who the access is FOR, and who ASKED for it. They are the same
	 * person right up until a payer requests on behalf of a household member,
	 * at which point conflating them puts the approval on the wrong record —
	 * the booking gate asks about the member, so a payer who requested for
	 * themselves stayed blocked no matter how many times staff approved it.
	 *
	 * 🚨 NEVER BACKFILL — and here NULL is not an unknown, it is the answer.
	 * Every row written before this column existed was necessarily filed by
	 * its own holder (the endpoint had no way to name anyone else), so NULL
	 * reads as "requester = holder" and every caller resolves it that way.
	 * Stamping `client_id` into it would look identical and cost a write.
	 */
	private static function add_membership_request_requester_column(): bool {
		return self::apply_column_migration( DbTables::membership_requests(), [
			'requested_by_client_id' => 'BIGINT UNSIGNED NULL',
		], 'Membership request requester' );
	}

	/**
	 * Adds the badges JSON column to gg_clients (v0.7.69 custom client
	 * badges feature). NULL = "no badges assigned" — degrades cleanly
	 * to an empty array via `json_decode( ..., true ) ?: []` at the
	 * render layer. Pre-existing rows aren't touched; admin assignment
	 * via the Profile tab is the only writer.
	 */
	private static function add_client_badges_column(): bool {
		return self::apply_column_migration( DbTables::clients(), [
			'badges' => 'JSON NULL',
		], 'Client badges' );
	}

	/**
	 * Session D (alignment) — adds `uuid CHAR(36) NOT NULL DEFAULT ''`
	 * to the eight externally-exposed tables. Column lives in
	 * `Installer::install_tables()` already for fresh installs; this
	 * helper is the safety net for upgraded studios.
	 *
	 * The DEFAULT '' is the staging-state marker — `backfill_uuids_v1()`
	 * sweeps every row with `uuid = ''` and writes a fresh
	 * `wp_generate_uuid4()` value. UNIQUE INDEX is added by the
	 * backfill helper post-fill so empty rows don't collide.
	 *
	 * The table list MUST stay in lockstep with the eight CREATE TABLE
	 * statements in `Installer::install_tables()` that carry the
	 * `uuid` column — add new entries here whenever the install
	 * schema grows.
	 */
	private static function add_uuid_columns_v1(): bool {
		$tables = [
			DbTables::sessions(),
			DbTables::bookings(),
			DbTables::waitlist(),
			DbTables::client_packages(),
			DbTables::clients(),
			DbTables::transactions(),
			DbTables::promo_codes(),
			DbTables::waiver_signatures(),
		];

		$all_ok = true;
		foreach ( $tables as $table ) {
			$ok = self::apply_column_migration( $table, [
				'uuid' => "CHAR(36) NOT NULL DEFAULT '' AFTER `id`",
			], "UUID column on {$table}" );
			$all_ok = $all_ok && $ok;
		}

		return $all_ok;
	}

	/**
	 * Session D phase 2 — backfills `uuid = ''` rows with fresh
	 * `wp_generate_uuid4()` values, then adds the `UNIQUE KEY uuid`
	 * index on each table.
	 *
	 * Two-phase per table:
	 *   1. SELECT id WHERE uuid = '' LIMIT N, UPDATE one row at a time
	 *      via $wpdb->update. Loop until no empty rows remain.
	 *   2. SHOW INDEX to check if `uuid` key already exists; if not,
	 *      ALTER TABLE ADD UNIQUE KEY uuid (uuid).
	 *
	 * Idempotent — re-running finds no empty rows and skips the
	 * index-add when present. Synchronous (no Action Scheduler) since
	 * the migration runs once per studio and even 100k-row tables
	 * complete in < 10 s at 500/batch.
	 */
	private static function backfill_uuids_v1(): bool {
		global $wpdb;

		$tables = [
			DbTables::sessions(),
			DbTables::bookings(),
			DbTables::waitlist(),
			DbTables::client_packages(),
			DbTables::clients(),
			DbTables::transactions(),
			DbTables::promo_codes(),
			DbTables::waiver_signatures(),
		];

		$batch_size = 500;

		foreach ( $tables as $table ) {
			// Pre-flight: skip silently if the column never landed
			// (defensive — columns_v1 should have completed first).
			$cols = $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i WHERE Field = %s', $table, 'uuid' ) );
			if ( empty( $cols ) ) {
				Logger::error( "UUID backfill: column missing on {$table}, deferring", [
					'table' => $table,
				] );
				return false;
			}

			// Backfill loop.
			do {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$ids = $wpdb->get_col( $wpdb->prepare(
					"SELECT id FROM %i WHERE uuid = %s LIMIT %d",
					$table,
					'',
					$batch_size
				) );

				if ( empty( $ids ) ) {
					break;
				}

				foreach ( $ids as $id ) {
					$wpdb->update(
						$table,
						[ 'uuid' => wp_generate_uuid4() ],
						[ 'id' => (int) $id ],
						[ '%s' ],
						[ '%d' ]
					);
				}
			} while ( count( $ids ) === $batch_size );

			// Add UNIQUE INDEX uuid (uuid) if not already present.
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$idx = $wpdb->get_results( $wpdb->prepare( "SHOW INDEX FROM %i WHERE Key_name = 'uuid'", $table ));
			if ( empty( $idx ) ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD UNIQUE KEY uuid (uuid)", $table ));

				if ( $wpdb->last_error ) {
					Logger::error( 'UUID backfill: UNIQUE index add failed', [
						'table' => $table,
						'error' => $wpdb->last_error,
					] );
					return false;
				}
			}
		}

		Logger::info( 'UUID backfill v1 completed across all 8 tables' );
		return true;
	}

	/**
	 * Family & Household Accounts (Phase 0) — gg_clients schema.
	 *
	 * Idempotent, SHOW COLUMNS / SHOW INDEX guarded per rule 26:
	 *   1. Ensure household_parent_id exists (dormant since v0.1, but
	 *      defensively re-added for any install that predates it).
	 *   2. MODIFY user_id to BIGINT UNSIGNED NULL so login-less dependents
	 *      (user_id IS NULL) can exist. The UNIQUE KEY user_id is unchanged —
	 *      MySQL treats NULLs as distinct under a UNIQUE index, so one row
	 *      per real WP user is still enforced while unlimited dependents are
	 *      permitted.
	 *   3. ADD KEY idx_household_parent (household_parent_id) for roster
	 *      lookups (household_members()).
	 *
	 * @return bool True when all three steps are satisfied (already-present
	 *              states count as success). False on a DB error so the
	 *              migration retries on the next load.
	 */
	private static function add_household_schema(): bool {
		global $wpdb;

		$table = DbTables::clients();

		// 1. household_parent_id column.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$has_parent_col = $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, 'household_parent_id' ));
		if ( empty( $has_parent_col ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD COLUMN household_parent_id BIGINT UNSIGNED NULL AFTER internal_tags", $table ));
			if ( $wpdb->last_error ) {
				Logger::error( 'Household migration: add household_parent_id failed', [ 'error' => $wpdb->last_error ] );
				return false;
			}
		}

		// 2. user_id → nullable (only ALTER when it is currently NOT NULL).
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$user_col = $wpdb->get_row( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, 'user_id' ));
		if ( $user_col && isset( $user_col->Null ) && 'YES' !== $user_col->Null ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( $wpdb->prepare( "ALTER TABLE %i MODIFY user_id BIGINT UNSIGNED NULL", $table ));
			if ( $wpdb->last_error ) {
				Logger::error( 'Household migration: modify user_id nullable failed', [ 'error' => $wpdb->last_error ] );
				return false;
			}
		}

		// 3. idx_household_parent index.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$has_idx = $wpdb->get_results( $wpdb->prepare( "SHOW INDEX FROM %i WHERE Key_name = 'idx_household_parent'", $table ));
		if ( empty( $has_idx ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD KEY idx_household_parent (household_parent_id)", $table ));
			if ( $wpdb->last_error ) {
				Logger::error( 'Household migration: add idx_household_parent failed', [ 'error' => $wpdb->last_error ] );
				return false;
			}
		}

		Logger::info( 'Household schema migration (v1) completed' );
		return true;
	}

	/**
	 * Adds profile columns to gg_clients.
	 *
	 * Uses SHOW COLUMNS pattern per CLAUDE.md Rule 27. Returns false if any
	 * expected column is still missing after attempted ALTERs — caller must
	 * skip setting the migration flag so the migration retries next page load.
	 */
	public static function add_client_profile_columns(): bool {
		$to_add = [
			'phone'                   => 'VARCHAR(30) NULL',
			'birthday'                => 'DATE NULL',
			'bio'                     => 'TEXT NULL',
			'photo_id'                => 'BIGINT UNSIGNED NULL',
			'address_1'               => 'VARCHAR(200) NULL',
			'address_2'               => 'VARCHAR(200) NULL',
			'city'                    => 'VARCHAR(100) NULL',
			'state'                   => 'VARCHAR(100) NULL',
			'zip'                     => 'VARCHAR(20) NULL',
			'country'                 => "VARCHAR(10) NULL DEFAULT 'US'",
			'emergency_contact_name'  => 'VARCHAR(200) NULL',
			'emergency_contact_phone' => 'VARCHAR(30) NULL',
		];

		return self::apply_column_migration( DbTables::clients(), $to_add, 'Client profile columns' );
	}

	/**
	 * Adds missing columns to a table and verifies they exist afterward.
	 *
	 * Returns true only when every expected column is present after the
	 * attempted ALTERs. If an ALTER silently fails (host restrictions,
	 * charset conflicts, etc.), the post-verify re-query will detect the
	 * missing column and the caller will skip setting the migration flag,
	 * forcing a retry on the next page load.
	 *
	 * @param string               $table  Fully-resolved table name (use
	 *                                     DbTables::sessions() etc. — pre-B7
	 *                                     this took a `$table_suffix` like
	 *                                     `'gg_sessions'` and prepended
	 *                                     `$wpdb->prefix` internally; B7
	 *                                     moves the resolution to callers so
	 *                                     the B8 RENAME TABLE migration's
	 *                                     flag flip is honored uniformly).
	 * @param array<string,string> $to_add Map of column name → SQL definition.
	 * @param string               $label  Human-readable migration label for logs.
	 */
	/**
	 * Session B / B-2 alignment — renames the legacy `wp_gg_<entity>` table
	 * names to the canonical `wp_gg_booking_<entity>` names per
	 * `gather-grove-core/docs/ecosystem-conventions.md` §1.
	 *
	 * Idempotent. For each of the 15 owned entities, checks whether the
	 * post-rename name already exists (skip — done) OR the legacy name
	 * exists (rename it). A half-migrated state from an interrupted run
	 * resolves cleanly on the next request because each table is checked
	 * independently. Returns false on any RENAME TABLE failure so the
	 * caller can re-try on the next page load (the flag stays unset).
	 *
	 * Fresh installs never hit this — `Installer::activate()` sets the
	 * flag synchronously before `install_tables()` runs, so the helper's
	 * `DbTables::*()` accessors return the canonical names from the very
	 * first CREATE TABLE statement.
	 *
	 * @see DbTables::RENAME_MIGRATION_FLAG
	 * @see Installer::activate()
	 */
	public static function run_table_rename_v1(): bool {
		global $wpdb;

		// The 15 canonical entities — order doesn't matter because each
		// rename is independent (no FK constraints between Booking tables
		// today; we use logical FKs validated at application layer).
		$entities = array(
			'sessions',
			'bookings',
			'waitlist',
			'attendance',
			'client_packages',
			'clients',
			'notifications_log',
			'transactions',
			'promo_codes',
			'promo_redemptions',
			'automations',
			'enrollments',
			'availability',
			'client_documents',
			'waiver_signatures',
		);

		$prefix     = $wpdb->prefix;
		$all_ok     = true;
		$renamed    = 0;

		foreach ( $entities as $entity ) {
			$legacy = $prefix . 'gg_' . $entity;
			$target = $prefix . 'gg_booking_' . $entity;

			// Already renamed? Skip.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$target_exists = (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $target ) ) === $target;
			if ( $target_exists ) {
				continue;
			}

			// Legacy missing too? Skip — gg_client_documents and
			// gg_waiver_signatures are deferred-creation tables that may
			// not exist on installs that never used those features.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$legacy_exists = (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $legacy ) ) === $legacy;
			if ( ! $legacy_exists ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$ok = $wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i', $legacy, $target ) );
			if ( false === $ok ) {
				$all_ok = false;
				Logger::error( 'Session B table rename failed', array(
					'legacy' => $legacy,
					'target' => $target,
					'error'  => $wpdb->last_error,
				) );
				continue;
			}

			++$renamed;
		}

		if ( $renamed > 0 ) {
			Logger::info( 'Session B alignment — table prefix migrated', array(
				'renamed_count' => $renamed,
				'flag_option'   => DbTables::RENAME_MIGRATION_FLAG,
			) );
		}

		return $all_ok;
	}

	private static function apply_column_migration(
		string $table,
		array $to_add,
		string $label
	): bool {
		global $wpdb;

		$columns  = $wpdb->get_results( $wpdb->prepare( "SHOW COLUMNS FROM %i", $table ));
		$existing = array_column( $columns ?: [], 'Field' );

		if ( ! function_exists( 'maybe_add_column' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		foreach ( $to_add as $column => $definition ) {
			if ( in_array( $column, $existing, true ) ) {
				continue;
			}

			// WordPress core's own add-column helper: DESCRIBEs the table, runs
			// the ALTER only when the column is absent, and re-checks after.
			$added = maybe_add_column( $table, $column, "ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}" );

			if ( ! $added || $wpdb->last_error ) {
				Logger::error( $label . ' migration: ALTER failed', [
					'table'  => $table,
					'column' => $column,
					'error'  => $wpdb->last_error,
				] );
			}
		}

		// Re-query and verify every expected column is now present.
		$after_columns = $wpdb->get_results( $wpdb->prepare( "SHOW COLUMNS FROM %i", $table ));
		$after         = array_column( $after_columns ?: [], 'Field' );
		$still_missing = array_diff( array_keys( $to_add ), $after );

		if ( ! empty( $still_missing ) ) {
			Logger::error( $label . ' migration: columns still missing after ALTER', [
				'table'   => $table,
				'missing' => array_values( $still_missing ),
			] );
			return false;
		}

		Logger::info( $label . ' migration completed' );
		return true;
	}

	/**
	 * Adds is_demo TINYINT to the four demo-flagged tables (Phase 4a).
	 *
	 * Uses SHOW COLUMNS pattern per CLAUDE.md Rule 26. 0 is the legitimate
	 * "real record" state — never backfill, never auto-flag. Demo rows only
	 * ever appear on installs that turn Demo Mode on. Returns false if any of
	 * the four columns is still missing after the ALTERs, so the migration
	 * flag isn't stamped and the add retries on the next load.
	 */
	private static function add_is_demo_columns(): bool {
		$sessions_ok = self::apply_column_migration( DbTables::sessions(), [
			'is_demo' => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`',
		], 'Sessions is_demo' );

		$bookings_ok = self::apply_column_migration( DbTables::bookings(), [
			'is_demo' => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`',
		], 'Bookings is_demo' );

		$clients_ok = self::apply_column_migration( DbTables::clients(), [
			'is_demo' => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_guest`',
		], 'Clients is_demo' );

		$transactions_ok = self::apply_column_migration( DbTables::transactions(), [
			'is_demo' => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`',
		], 'Transactions is_demo' );

		return $sessions_ok && $bookings_ok && $clients_ok && $transactions_ok;
	}

	/**
	 * Adds membership-specific columns to gg_client_packages and gg_clients.
	 *
	 * Safe to call repeatedly. Returns false if any expected column is still
	 * missing after attempted ALTERs across either table.
	 */
	public static function add_membership_columns(): bool {
		$clients_ok = self::apply_column_migration( DbTables::clients(), [
			'stripe_customer_id' => 'VARCHAR(200) NULL AFTER `user_id`',
		], 'Membership (clients)' );

		$packages_ok = self::apply_column_migration( DbTables::client_packages(), [
			'stripe_subscription_id'     => 'VARCHAR(200) NULL',
			'stripe_customer_id'         => 'VARCHAR(200) NULL',
			'billing_interval'           => 'VARCHAR(20) NULL',
			'billing_interval_count'     => 'TINYINT UNSIGNED NOT NULL DEFAULT 1',
			'next_billing_date'          => 'DATETIME NULL',
			'sessions_monthly_allowance' => 'SMALLINT UNSIGNED NULL',
			'sessions_used_this_period'  => 'SMALLINT UNSIGNED NOT NULL DEFAULT 0',
			'period_start'               => 'DATETIME NULL',
			'cancelled_at'               => 'DATETIME NULL',
			'cancellation_reason'        => 'TEXT NULL',
		], 'Membership (packages)' );

		return $clients_ok && $packages_ok;
	}

	/**
	 * Adds the Payment Plans state columns to gg_client_packages (1.63.0,
	 * docs/payment-plans-spec.md §3).
	 *
	 * plan_status defaults to 'none' — every existing and non-plan row is
	 * explicitly "not a plan"; only the plan checkout fulfilment path ever
	 * moves it. Safe to call repeatedly (SHOW COLUMNS pattern, rule 26);
	 * returns false if any column is still missing so the option flag stays
	 * unset and the migration retries next load.
	 */
	public static function add_payment_plan_columns(): bool {
		return self::apply_column_migration( DbTables::client_packages(), [
			'stripe_schedule_id' => 'VARCHAR(200) NULL AFTER `stripe_customer_id`',
			'plan_key'           => 'VARCHAR(50) NULL AFTER `stripe_schedule_id`',
			'plan_installments'  => 'SMALLINT UNSIGNED NULL AFTER `plan_key`',
			'plan_paid_count'    => 'SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER `plan_installments`',
			'plan_status'        => "VARCHAR(20) NOT NULL DEFAULT 'none' AFTER `plan_paid_count`",
		], 'Payment plans (packages)' );
	}

	/**
	 * Sliding-scale membership columns (docs/pwyw-memberships-spec.md §4).
	 *
	 * Two tables, one migration, because they are meaningless apart:
	 *
	 * - `gg_membership_requests` gains the rate settled with the family.
	 *   `agreed_amount` is what staff recorded (whether in a conversation or
	 *   at review) and pre-fills the dues form; `proposed_amount` is the
	 *   family's own ask when they applied online, kept alongside so the
	 *   admin roster can show both and a divergence is visible without
	 *   anyone auditing for it.
	 * - `gg_client_packages` gains a scheduled rate change. Stripe holds the
	 *   authoritative future price, but without these the portal would keep
	 *   showing the OLD amount until the next invoice lands and a family
	 *   would reasonably conclude their change had not saved.
	 *
	 * Both nullable with no backfill: NULL is the correct, permanent state
	 * for every fixed-price membership ever sold, and for every membership
	 * with no pending change. Fresh installs get the columns from
	 * Installer::install_tables() directly.
	 */
	public static function add_sliding_scale_columns(): bool {
		$requests_ok = self::apply_column_migration( DbTables::membership_requests(), [
			'proposed_amount' => 'DECIMAL(10,2) NULL AFTER `status`',
			'agreed_amount'   => 'DECIMAL(10,2) NULL AFTER `proposed_amount`',
		], 'Sliding-scale memberships (requests)' );

		$packages_ok = self::apply_column_migration( DbTables::client_packages(), [
			'pending_rate'           => 'DECIMAL(10,2) NULL AFTER `purchase_price`',
			'pending_rate_effective' => 'DATETIME NULL AFTER `pending_rate`',
		], 'Sliding-scale memberships (client packages)' );

		return $requests_ok && $packages_ok;
	}

	/**
	 * Grace-window column (docs/pwyw-memberships-spec.md §7a).
	 *
	 * `grace_until` records when a dunning grace period ends for THIS
	 * membership — stamped when the failed-renewal webhook flips the row to
	 * past_due, from the package's `gg_package_grace_days` at that moment.
	 * Storing the deadline (rather than deriving it at read time) keeps the
	 * eligibility gates a pure SQL clause and means a studio editing the
	 * package setting mid-grace does not retroactively move a family's
	 * already-communicated date. Cleared on cure.
	 */
	/**
	 * Adds entry_uuid to gg_waiver_signatures (Form-as-Waiver).
	 *
	 * When a waiver delegates its content to a Gather Grove Forms form, the
	 * signature row stays the compliance fact — the thing `has_valid_signature()`
	 * reads and the booking gate trusts — and this column names the submission
	 * that produced it, so the answers a family actually gave are reachable from
	 * the record that they signed at all.
	 *
	 * Deliberately a pointer rather than a copy: the entry (and, from Forms
	 * 1.12.0, the pinned definition it was submitted against) is the authority on
	 * what was agreed to. Duplicating any of it here would create a second,
	 * silently-drifting account of the same event.
	 *
	 * Nullable with no backfill — NULL means "signed the ordinary way", which is
	 * true of every signature taken before this release.
	 */
	private static function add_waiver_entry_uuid_column(): bool {
		global $wpdb;

		$table = DbTables::waiver_signatures();

		if ( ! self::apply_column_migration( $table, [
			'entry_uuid' => 'CHAR(36) NULL AFTER `method`',
		], 'Form-as-Waiver entry pointer' ) ) {
			return false;
		}

		// apply_column_migration adds COLUMNS only, so the index that ships in
		// Installer's CREATE TABLE would exist on fresh installs and be absent on
		// upgraded ones. Two installs on the same release must not disagree about
		// their own schema — a divergence like that is invisible until something
		// is slow on exactly one site and nobody can reproduce it.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table from DbTables; index name is a literal.
		$has_index = $wpdb->get_var( $wpdb->prepare( "SHOW INDEX FROM %i WHERE Key_name = 'entry_uuid'", $table ));
		if ( empty( $has_index ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- As above.
			$wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD INDEX `entry_uuid` (`entry_uuid`)", $table ));

			if ( $wpdb->last_error ) {
				// The column is what correctness depends on and it is already in
				// place; a missing index is a performance matter on a rare lookup.
				// Log it and let the migration stand rather than re-running the
				// whole thing forever over an index.
				Logger::error( 'Form-as-Waiver entry pointer migration: index add failed', [
					'table' => $table,
					'error' => $wpdb->last_error,
				] );
			}
		}

		return true;
	}

	/** gg_space_rentals agreement + fee columns (1.274.0) — see SpaceRentals. */
	private static function add_space_rental_agreement_columns(): bool {
		return self::apply_column_migration( DbTables::space_rentals(), [
			'after_hours_fee'   => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER `quoted_amount`',
			'special_terms'     => 'TEXT NULL AFTER `closed_at`',
			'agreement_html'    => 'LONGTEXT NULL AFTER `special_terms`',
			'sign_token_hash'   => 'CHAR(64) NULL AFTER `agreement_html`',
			'signed_name'       => 'VARCHAR(191) NULL AFTER `sign_token_hash`',
			'signed_at'         => 'DATETIME NULL AFTER `signed_name`',
			'signed_ip'         => 'VARCHAR(45) NULL AFTER `signed_at`',
			'signed_user_agent' => 'VARCHAR(255) NULL AFTER `signed_ip`',
		], 'Space rental agreement' );
	}

	/** gg_client_documents.expires_on (1.272.0) — see ExpiringDocuments. */
	private static function add_client_document_expires_on_column(): bool {
		return self::apply_column_migration( DbTables::client_documents(), [
			'expires_on'      => 'DATE NULL AFTER `uploaded_at`',
			// Which reminder went out for that date (expiring / expired).
			'expiry_notified' => 'VARCHAR(10) NULL AFTER `expires_on`',
		], 'Client document expiry' );
	}

	/** gg_gift_cards course-gift + send-date columns (rule 253) — see CourseGift. */
	private static function add_gift_card_course_columns(): bool {
		return self::apply_column_migration( DbTables::gift_cards(), [
			'package_id'    => 'BIGINT UNSIGNED NULL AFTER `redeemed_at`',
			'promo_code_id' => 'BIGINT UNSIGNED NULL AFTER `package_id`',
			'deliver_at'    => 'DATETIME NULL AFTER `promo_code_id`',
			'delivered_at'  => 'DATETIME NULL AFTER `deliver_at`',
		], 'Gift card course gift' );
	}

	/** gg_client_packages.amount_due (1.270.0) — see OpenBalance. */
	private static function add_client_package_amount_due_column(): bool {
		return self::apply_column_migration( DbTables::client_packages(), [
			'amount_due' => 'DECIMAL(10,2) NULL AFTER `purchase_price`',
		], 'Open balance amount due' );
	}

	/** gg_client_packages.date_window (1.289.0) — see PackageDates. */
	private static function add_client_package_date_window_column(): bool {
		return self::apply_column_migration( DbTables::client_packages(), [
			'date_window' => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER `starts_on`',
		], 'Pack date window' );
	}

	/** gg_client_packages.starts_on (1.266.0) — see OngoingMembership. */
	private static function add_client_package_starts_on_column(): bool {
		return self::apply_column_migration( DbTables::client_packages(), [
			'starts_on' => 'DATETIME NULL AFTER `attend_days`',
		], 'Ongoing membership start' );
	}

	public static function add_grace_window_column(): bool {
		return self::apply_column_migration( DbTables::client_packages(), [
			'grace_until' => 'DATETIME NULL AFTER `pending_rate_effective`',
		], 'Membership dunning grace window' );
	}

	/**
	 * Adds the renewal-discount columns to gg_client_packages (1.237.0).
	 *
	 * `purchase_price` is the member's rate before any coupon. A promo code
	 * that applies to renewals (or a coupon added in Stripe) takes money off
	 * every invoice; these record it so MRR and renewal amounts match what is
	 * actually charged: an amount off, a percent off, and when it ends (NULL =
	 * for as long as the membership lasts). See RenewalDiscount.
	 */
	private static function add_renewal_discount_columns(): bool {
		return self::apply_column_migration( DbTables::client_packages(), [
			'renewal_discount'         => 'DECIMAL(10,2) NULL AFTER `grace_until`',
			'renewal_discount_percent' => 'DECIMAL(5,2) NULL AFTER `renewal_discount`',
			'renewal_discount_until'   => 'DATETIME NULL AFTER `renewal_discount_percent`',
		], 'Membership renewal discount' );
	}

	/**
	 * Adds gg_transactions.stripe_payment_intent_id (+ its key) and
	 * gg_refund_requests.end_access (1.249.0, access & money spec §3.1).
	 * Nothing to backfill: a NULL payment intent is looked up from Stripe the
	 * first time a Dashboard refund needs it, and stored then.
	 */
	private static function add_refund_engine_columns(): bool {
		$table = DbTables::transactions();

		if ( ! self::apply_column_migration( $table, [
			'stripe_payment_intent_id' => 'VARCHAR(200) NULL AFTER `stripe_id`',
		], 'Refund engine' ) ) {
			return false;
		}

		if ( ! self::ensure_index( $table, 'idx_stripe_pi', 'stripe_payment_intent_id', 'refund_engine' ) ) {
			return false;
		}

		return self::apply_column_migration( DbTables::refund_requests(), [
			'end_access' => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `destination`",
		], 'Refund engine' );
	}

	/**
	 * Adds gg_client_packages.payer_client_id and backfills it (1.239.0,
	 * docs/household-payer-billing-spec.md §3.1). Membership rows only.
	 *
	 * 1. The client whose `gg_clients.stripe_customer_id` is the row's
	 *    customer — the person Stripe actually bills, whatever the household
	 *    looks like today (a dependent who later got a login keeps the
	 *    parent here).
	 * 2. Rows with no customer, or one no client owns: today's resolver
	 *    (`ClientService::legacy_membership_payer_client_id()`) in SQL — the
	 *    household payer for a login-less dependent, else the member.
	 *
	 * Idempotent: only NULL rows are written, so a re-run after a partial
	 * failure finishes the job. No Stripe calls.
	 */
	public static function add_membership_payer_column(): bool {
		global $wpdb;

		$table = DbTables::client_packages();

		if ( ! self::apply_column_migration( $table, [
			'payer_client_id' => 'BIGINT UNSIGNED NULL AFTER `stripe_customer_id`',
		], 'Membership payer' ) ) {
			return false;
		}

		if ( ! self::ensure_index( $table, 'idx_payer_status', 'payer_client_id,status', 'membership_payer' ) ) {
			return false;
		}

		// 1. Whose customer the subscription is on.
		$wpdb->query( $wpdb->prepare(
			"UPDATE %i cp
			    SET cp.payer_client_id = ( SELECT MIN( c.id ) FROM %i c WHERE c.stripe_customer_id = cp.stripe_customer_id )
			  WHERE cp.payer_client_id IS NULL
			    AND cp.stripe_customer_id IS NOT NULL AND cp.stripe_customer_id <> ''
			    AND cp.package_id IN ( SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s )",
			$table,
			DbTables::clients(),
			'gg_package_type',
			'membership'
		) );
		if ( $wpdb->last_error ) {
			Logger::error( 'Membership payer migration: customer backfill failed', [ 'error' => $wpdb->last_error ] );
			return false;
		}

		// 2. Everything else: the member's household payer when they have
		// no login, else the member.
		$wpdb->query( $wpdb->prepare(
			"UPDATE %i cp
			   JOIN %i m ON m.id = cp.client_id
			    SET cp.payer_client_id = CASE
			          WHEN m.user_id IS NULL AND m.household_parent_id IS NOT NULL THEN m.household_parent_id
			          ELSE m.id END
			  WHERE cp.payer_client_id IS NULL
			    AND cp.package_id IN ( SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s )",
			$table,
			DbTables::clients(),
			'gg_package_type',
			'membership'
		) );
		if ( $wpdb->last_error ) {
			Logger::error( 'Membership payer migration: resolver backfill failed', [ 'error' => $wpdb->last_error ] );
			return false;
		}

		return true;
	}

	/**
	 * Re-flag the sessions SessionGenerator rolled forward for a demo class
	 * with is_demo = 0 before 1.242.1 (rule 195).
	 *
	 * The footprint of that bug is exact: a class whose sessions were
	 * flagged 1, followed by later rows (higher id) flagged 0. Only that
	 * tail is re-flagged. Skipped:
	 * - classes flagged live ({@see DemoMode::is_live_offering()});
	 * - classes with no is_demo = 1 session at all — a showroom seeded at 0
	 *   on purpose, or any real class;
	 * - any session holding a booking or waitlist entry from a real
	 *   (is_demo = 0) client. That row is left as it is and logged, so a
	 *   nightly purge can never take a real person's booking with it.
	 *
	 * Public for tests and for re-running from WP-CLI if needed. Idempotent.
	 */
	public static function reflag_generated_demo_sessions(): bool {
		global $wpdb;

		$sessions = DbTables::sessions();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time migration.
		$classes = $wpdb->get_results( $wpdb->prepare(
			'SELECT class_id, MAX( id ) AS last_demo_id
			   FROM %i
			  WHERE is_demo = 1 AND class_id > 0
			  GROUP BY class_id',
			$sessions
		) );
		if ( $wpdb->last_error ) {
			Logger::error( 'Generated demo sessions migration failed', [ 'error' => $wpdb->last_error ] );
			return false;
		}

		$reflagged = 0;
		$kept      = [];
		foreach ( (array) $classes as $class ) {
			$class_id = (int) $class->class_id;
			if ( \GatherGrove\Booking\Services\DemoMode::is_live_offering( $class_id ) ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time migration.
			$tail = $wpdb->get_results( $wpdb->prepare(
				'SELECT s.id,
				        ( SELECT COUNT(*) FROM %i b JOIN %i c ON c.id = b.client_id WHERE b.session_id = s.id AND c.is_demo = 0 )
				      + ( SELECT COUNT(*) FROM %i w JOIN %i c ON c.id = w.client_id WHERE w.session_id = s.id AND c.is_demo = 0 ) AS real_rows
				   FROM %i s
				  WHERE s.class_id = %d AND s.is_demo = 0 AND s.id > %d',
				DbTables::bookings(),
				DbTables::clients(),
				DbTables::waitlist(),
				DbTables::clients(),
				$sessions,
				$class_id,
				(int) $class->last_demo_id
			) );
			if ( $wpdb->last_error ) {
				Logger::error( 'Generated demo sessions migration failed', [ 'class_id' => $class_id, 'error' => $wpdb->last_error ] );
				return false;
			}

			foreach ( (array) $tail as $row ) {
				if ( (int) $row->real_rows > 0 ) {
					$kept[] = (int) $row->id;
					continue;
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time migration.
				$reflagged += (int) $wpdb->query( $wpdb->prepare(
					'UPDATE %i SET is_demo = 1 WHERE id = %d AND is_demo = 0',
					$sessions,
					(int) $row->id
				) );
			}
		}

		if ( $reflagged > 0 || [] !== $kept ) {
			Logger::info(
				'Generated demo sessions re-flagged',
				[ 'count' => $reflagged, 'kept_for_real_clients' => $kept ]
			);
		}

		return true;
	}

	/**
	 * Stamps "Billed separately" = 1 on household members who joined by
	 * accepting an adult invite (`gg_household_invites.accepted_client_id`)
	 * and whose flag was never set — unless a birthday on file says they are
	 * under 18 (`ClientService::stamps_billed_separately_at_link()`, the
	 * link-time rule). Only members still in the household that invited
	 * them. Idempotent: NULL flags only. No Stripe calls, no money moves.
	 */
	public static function stamp_invited_adults_billed_separately(): bool {
		global $wpdb;

		$clients = DbTables::clients();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time migration.
		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT DISTINCT c.id
			   FROM %i i
			   JOIN %i c ON c.id = i.accepted_client_id AND c.household_parent_id = i.payer_client_id
			  WHERE i.status = %s
			    AND c.user_id IS NOT NULL
			    AND c.household_billed_separately IS NULL",
			DbTables::household_invites(),
			$clients,
			'accepted'
		) );
		if ( $wpdb->last_error ) {
			Logger::error( 'Invited adults billed-separately migration failed', [ 'error' => $wpdb->last_error ] );
			return false;
		}

		$stamped = 0;
		foreach ( (array) $ids as $id ) {
			if ( ! ClientService::stamps_billed_separately_at_link( (int) $id ) ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time migration.
			$stamped += (int) $wpdb->query( $wpdb->prepare(
				'UPDATE %i SET household_billed_separately = 1 WHERE id = %d AND household_billed_separately IS NULL',
				$clients,
				(int) $id
			) );
		}

		if ( $stamped > 0 ) {
			Logger::info( 'Invited adults marked billed separately', [ 'count' => $stamped ] );
		}

		return true;
	}

	/**
	 * Adds collection_method to gg_client_packages (1.76.0).
	 *
	 * Records whether a membership is charged automatically from a card on
	 * file or billed by an invoice Stripe emails. Stripe holds the
	 * authoritative value; this mirrors it so the portal and the admin roster
	 * can say how someone pays without a Stripe round-trip per row.
	 *
	 * Nullable with no backfill: NULL reads as automatic, which is what every
	 * membership sold before this release is.
	 */
	private static function add_collection_method_column(): bool {
		return self::apply_column_migration( DbTables::client_packages(), [
			'collection_method' => "VARCHAR(20) NULL AFTER `billing_interval_count`",
		], 'Membership collection method' );
	}

	/**
	 * Adds the attendance-day columns (1.78.0).
	 *
	 * `agreed_days` on the request is what staff settled with the family,
	 * alongside `agreed_amount`; `attend_days` on the membership is the live
	 * value auto-enrolment reads. Stored as ISO weekday numbers ('2,4' for
	 * Tue+Thu); '' means no restriction.
	 *
	 * Both nullable with no backfill: a member with no restriction is the
	 * common case and the permanently correct state for every existing row.
	 */
	private static function add_attend_days_columns(): bool {
		$requests_ok = self::apply_column_migration( DbTables::membership_requests(), [
			'agreed_days' => 'VARCHAR(20) NULL AFTER `agreed_amount`',
		], 'Membership attendance days (requests)' );

		$packages_ok = self::apply_column_migration( DbTables::client_packages(), [
			'attend_days' => 'VARCHAR(20) NULL AFTER `collection_method`',
		], 'Membership attendance days (client packages)' );

		return $requests_ok && $packages_ok;
	}

	/**
	 * Adds pay_via to gg_bookings (alt payment methods, spec §3). SHOW
	 * COLUMNS pattern via apply_column_migration() (rule 26).
	 */
	private static function add_pay_via_column(): bool {
		return self::apply_column_migration( DbTables::bookings(), [
			'pay_via' => 'VARCHAR(20) NULL AFTER `payment_method`',
		], 'Alt payment method (bookings)' );
	}

	/**
	 * Adds intake_entry_uuid to gg_bookings + gg_client_packages
	 * (docs/intake-forms-spec.md §7): the Forms entry a required pre-booking
	 * intake was satisfied by, recorded at completion. Doubles as the
	 * consumption ledger — IntakeService::is_entry_consumed() refuses a uuid
	 * already present in either table, so each booking needs a fresh
	 * submission. Indexed for that lookup (SHOW INDEX guarded, rule 26).
	 */
	private static function add_intake_entry_columns(): bool {
		global $wpdb;

		$bookings_ok = self::apply_column_migration( DbTables::bookings(), [
			'intake_entry_uuid' => 'CHAR(36) NULL AFTER `tnc_accepted`',
		], 'Pre-booking intake entry (bookings)' );

		$packages_ok = self::apply_column_migration( DbTables::client_packages(), [
			'intake_entry_uuid' => 'CHAR(36) NULL AFTER `notes`',
		], 'Pre-booking intake entry (client packages)' );

		if ( $bookings_ok && $packages_ok ) {
			foreach ( [ DbTables::bookings(), DbTables::client_packages() ] as $table ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from DbTables.
				$idx = $wpdb->get_results( $wpdb->prepare( "SHOW INDEX FROM %i WHERE Key_name = 'intake_entry_uuid'", $table ));
				if ( empty( $idx ) ) {
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from DbTables.
					$wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD KEY `intake_entry_uuid` (`intake_entry_uuid`)", $table ));
				}
			}
		}

		return $bookings_ok && $packages_ok;
	}

	/**
	 * Adds notification_prefs JSON column to gg_clients.
	 *
	 * Stores per-automation toggles as a JSON object, e.g.
	 *   {"post_class_followup":true,"birthday_greeting":false}
	 *
	 * NULL means "use defaults for every type". Operational-critical
	 * automations always send regardless of the stored value.
	 */
	private static function add_client_notif_prefs_column(): bool {
		return self::apply_column_migration( DbTables::clients(), [
			'notification_prefs' => 'LONGTEXT NULL AFTER `marketing_opt_in`',
		], 'Client notification prefs' );
	}

	/**
	 * Adds first_booking_at column to gg_clients.
	 *
	 * Lazy-populated when a client's first confirmed booking lands. Used by
	 * the booking_anniversary automation so the daily sweep does not have to
	 * scan gg_bookings for every client.
	 */
	private static function add_client_first_booking_column(): bool {
		return self::apply_column_migration( DbTables::clients(), [
			'first_booking_at' => 'DATETIME NULL',
		], 'Client first_booking_at' );
	}

	/**
	 * Adds schedule_block_id column to gg_sessions.
	 *
	 * VARCHAR(36) NULL — wide enough for a UUID, small enough that the
	 * "primary" sentinel and short slug-style block IDs sit comfortably.
	 * Indexed alongside class_id to keep per-block regeneration queries
	 * cheap. Uses SHOW COLUMNS pattern per CLAUDE.md Rule 26.
	 */
	/**
	 * Adds room_id column + index to gg_sessions if missing.
	 *
	 * Uses SHOW COLUMNS pattern per CLAUDE.md Rule 26. NULL is the legitimate
	 * "no room assigned" state — never backfill a default, never auto-create
	 * rooms (Rooms are opt-in per Absolute Rule 122). Index addition mirrors
	 * the pattern used for schedule_block_id below.
	 */
	private static function add_session_room_id_column(): bool {
		global $wpdb;

		$ok = self::apply_column_migration( DbTables::sessions(), [
			'room_id' => 'BIGINT UNSIGNED NULL AFTER `location_id`',
		], 'Session room_id' );

		if ( ! $ok ) {
			return false;
		}

		$table = DbTables::sessions();
		$index = $wpdb->get_results(
			$wpdb->prepare(
				'SHOW INDEX FROM %i WHERE Key_name = %s',
				DbTables::sessions(),
				'room_id'
			)
		);

		if ( empty( $index ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD KEY `room_id` (`room_id`)", $table ));

			if ( $wpdb->last_error ) {
				Logger::error( 'Session room_id index migration: ALTER failed', [
					'table' => $table,
					'error' => $wpdb->last_error,
				] );
				// Index failure is non-fatal — column existence is what
				// correctness depends on.
			}
		}

		return true;
	}

	/**
	 * Adds gg_clients.birth_month (1–12) and backfills it from the month of
	 * any full birthday already on file, so the month-mode sweep and the
	 * profile's month field agree with dates entered before 1.178.0.
	 * SHOW COLUMNS pattern (rule 26); returns false to retry next load.
	 */
	public static function add_client_birth_month_column(): bool {
		global $wpdb;

		$ok = self::apply_column_migration( DbTables::clients(), [
			'birth_month' => 'TINYINT UNSIGNED NULL AFTER `date_of_birth`',
		], 'Client birth_month' );
		if ( ! $ok ) {
			return false;
		}

		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i
				 SET birth_month = MONTH( COALESCE( birthday, date_of_birth ) )
				 WHERE birth_month IS NULL
				   AND COALESCE( birthday, date_of_birth ) IS NOT NULL',
				DbTables::clients()
			)
		);
		if ( $wpdb->last_error ) {
			Logger::error( 'Client birth_month backfill failed', [ 'error' => $wpdb->last_error ] );
			return false;
		}

		return true;
	}

	/**
	 * Widens gg_promo_codes.applies_to to VARCHAR(64) so it can hold a set of
	 * purchase types (rule 170). Idempotent: only ALTERs while the column is
	 * narrower; a missing table (fresh install mid-activation) is left to
	 * Installer, whose CREATE already says 64.
	 */
	private static function widen_promo_applies_to_column(): bool {
		global $wpdb;
		$table = DbTables::promo_codes();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$col = $wpdb->get_row( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, 'applies_to' ) );
		if ( ! $col || ! isset( $col->Type ) ) {
			return true;
		}
		if ( preg_match( '/varchar\((\d+)\)/i', (string) $col->Type, $m ) && (int) $m[1] >= 64 ) {
			return true;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "ALTER TABLE %i MODIFY applies_to VARCHAR(64) NOT NULL DEFAULT 'all'", $table ) );
		if ( $wpdb->last_error ) {
			Logger::error( 'Promo applies_to widen failed', [ 'error' => $wpdb->last_error ] );
			return false;
		}
		return true;
	}

	/**
	 * Adds the birthday-code columns to gg_promo_codes: per_client_period
	 * ('lifetime' | 'year') and birthday_month_only. Defaults keep every
	 * existing code's behaviour.
	 */
	private static function add_promo_birthday_columns(): bool {
		return self::apply_column_migration( DbTables::promo_codes(), [
			'per_client_period'   => "VARCHAR(10) NOT NULL DEFAULT 'lifetime' AFTER `applies_to_renewals`",
			'birthday_month_only' => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER `per_client_period`',
		], 'Promo birthday columns' );
	}

	/**
	 * Adds the applies_to_renewals flag to gg_promo_codes if missing. When set,
	 * a membership promo's Stripe coupon is created with duration='forever'
	 * (every renewal invoice discounted — negotiated per-client rates) instead
	 * of the default 'once' (first invoice only). Default 0 = prior behavior.
	 */
	private static function add_promo_renewals_column(): bool {
		return self::apply_column_migration( DbTables::promo_codes(), [
			'applies_to_renewals' => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER `min_quantity`',
		], 'Promo applies_to_renewals' );
	}

	/**
	 * Adds parent_booking_id column + index to gg_bookings if missing
	 * (Me + Guests, rule 130 extension). NULL is the legitimate "standalone
	 * booking" state — only named-guest child rows carry a value, pointing
	 * at the buyer's charged group booking. No backfill.
	 */
	private static function add_booking_parent_id_column(): bool {
		global $wpdb;

		$ok = self::apply_column_migration( DbTables::bookings(), [
			'parent_booking_id' => 'BIGINT UNSIGNED NULL AFTER `enrollment_id`',
		], 'Booking parent_booking_id' );

		if ( ! $ok ) {
			return false;
		}

		$table = DbTables::bookings();
		$index = $wpdb->get_results(
			$wpdb->prepare(
				'SHOW INDEX FROM %i WHERE Key_name = %s',
				DbTables::bookings(),
				'parent_booking_id'
			)
		);
		if ( empty( $index ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD KEY `parent_booking_id` (`parent_booking_id`)", $table ));

			if ( $wpdb->last_error ) {
				Logger::error( 'Booking parent_booking_id index migration: ALTER failed', [
					'table' => $table,
					'error' => $wpdb->last_error,
				] );
				// Index failure is non-fatal — column existence is what
				// correctness depends on.
			}
		}

		return true;
	}

	/**
	 * Adds service_id column + index to gg_sessions if missing.
	 *
	 * Uses SHOW COLUMNS pattern per CLAUDE.md Rule 26. NULL is the legitimate
	 * "this is a class session, not an appointment" state — never backfill,
	 * never auto-create services. Appointments arc Stage 3.A.
	 */
	private static function add_session_service_id_column(): bool {
		global $wpdb;

		$ok = self::apply_column_migration( DbTables::sessions(), [
			'service_id' => 'BIGINT UNSIGNED NULL AFTER `class_id`',
		], 'Session service_id' );

		if ( ! $ok ) {
			return false;
		}

		$table = DbTables::sessions();

		// service_id single-column index for "find all appointments for a service".
		$index = $wpdb->get_results(
			$wpdb->prepare(
				'SHOW INDEX FROM %i WHERE Key_name = %s',
				DbTables::sessions(),
				'service_id'
			)
		);
		if ( empty( $index ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD KEY `service_id` (`service_id`)", $table ));

			if ( $wpdb->last_error ) {
				Logger::error( 'Session service_id index migration: ALTER failed', [
					'table' => $table,
					'error' => $wpdb->last_error,
				] );
			}
		}

		// Composite (service_id, start_datetime) for slot-availability queries.
		$composite = $wpdb->get_results(
			$wpdb->prepare(
				'SHOW INDEX FROM %i WHERE Key_name = %s',
				DbTables::sessions(),
				'service_start'
			)
		);
		if ( empty( $composite ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD KEY `service_start` (`service_id`,`start_datetime`)", $table ));

			if ( $wpdb->last_error ) {
				Logger::error( 'Session service_start index migration: ALTER failed', [
					'table' => $table,
					'error' => $wpdb->last_error,
				] );
			}
		}

		return true;
	}

	/**
	 * Adds total_amount column to gg_bookings if missing.
	 *
	 * Uses SHOW COLUMNS pattern per CLAUDE.md Rule 26. NULL is the legitimate
	 * "amount_paid is the total" state (class bookings + zero-deposit service
	 * bookings); non-NULL appears on deposit-enabled service bookings only.
	 * Appointments arc Stage 3.D.
	 */
	private static function add_booking_total_amount_column(): bool {
		return self::apply_column_migration( DbTables::bookings(), [
			'total_amount' => 'DECIMAL(10,2) NULL AFTER `amount_paid`',
		], 'Booking total_amount' );
	}

	/**
	 * Session-credits ledger (DB v1.1.0). Creates the gg_session_credits
	 * table and adds the nullable session_credit_id FK column to gg_bookings.
	 *
	 * Two parts, both idempotent:
	 *   1. install_tables() — dbDelta CREATEs gg_session_credits if absent and
	 *      leaves the other tables untouched (the table's CREATE TABLE lives in
	 *      Installer::install_tables()).
	 *   2. SHOW COLUMNS guard (rule 26) — adds session_credit_id to gg_bookings
	 *      only when missing.
	 *
	 * Returns false (so the migration flag stays unstamped and the step retries
	 * next page load) if the column is still missing after the ALTER, or if the
	 * gg_session_credits table didn't materialise.
	 *
	 * @see docs/session-credits-ledger-spec.md
	 */
	private static function add_session_credits_schema(): bool {
		global $wpdb;

		// Part 1 — create the ledger table via the canonical CREATE in
		// install_tables(). dbDelta is idempotent and only adds the new table.
		Installer::install_tables();

		$credits_table = DbTables::session_credits();
		$table_exists  = (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $credits_table ) ) === $credits_table;
		if ( ! $table_exists ) {
			Logger::error( 'Session credits migration: gg_session_credits table missing after install_tables', [
				'table' => $credits_table,
			] );
			return false;
		}

		// Part 2 — add the consumption-link column on gg_bookings.
		return self::apply_column_migration( DbTables::bookings(), [
			'session_credit_id' => 'BIGINT UNSIGNED NULL AFTER `stripe_payment_intent_id`',
		], 'Booking session_credit_id' );
	}

	/**
	 * Adds UNIQUE KEY service_slot (service_id, start_datetime) to gg_sessions.
	 *
	 * Uses SHOW INDEX pattern. NULL service_id is exempt because MySQL treats
	 * NULL as distinct for UNIQUE indexes — class sessions (which never
	 * populate service_id) can still have any number of rows at the same
	 * start_datetime. Appointments arc Stage 3.B.
	 */
	private static function add_session_service_slot_unique_key(): bool {
		global $wpdb;

		$table = DbTables::sessions();

		// Already exists? No-op.
		$existing = $wpdb->get_results(
			$wpdb->prepare(
				'SHOW INDEX FROM %i WHERE Key_name = %s',
				DbTables::sessions(),
				'service_slot'
			)
		);
		if ( ! empty( $existing ) ) {
			return true;
		}

		// Add the UNIQUE KEY. If the table contains duplicate (service_id,
		// start_datetime) tuples (it shouldn't — service_id only exists from
		// Stage 3.A and no bookings have been created yet), this fails and
		// we log + return false so the migration retries on next page load.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD UNIQUE KEY `service_slot` (`service_id`,`start_datetime`)", $table ));

		if ( $wpdb->last_error ) {
			Logger::error( 'gg_sessions service_slot UNIQUE migration: ALTER failed', [
				'table' => $table,
				'error' => $wpdb->last_error,
			] );
			return false;
		}

		return true;
	}

	/**
	 * Appointments A3 data migration (see the run list). Idempotent: every
	 * step checks before it acts, so a half-finished run completes next time.
	 *
	 *   1. Installer::install_tables() — creates gg_service_providers and adds
	 *      gg_availability.instructor_id (+ its index) on an existing site.
	 *   2. UNIQUE KEY service_provider_slot (service_id, instructor_id,
	 *      start_datetime) added BEFORE the old key goes, so the table is
	 *      never without a guard against two rows for one slot.
	 *   3. The old service_slot (service_id, start_datetime) dropped — while
	 *      it stands, two providers can't both hold a 10:00.
	 *   4. One gg_service_providers row per service that names a provider in
	 *      gg_service_instructor_id (priority 0); existing rows untouched.
	 */
	private static function migrate_a3_providers(): bool {
		global $wpdb;

		Installer::install_tables();

		$sessions = DbTables::sessions();
		$has      = static fn( string $key ): bool => ! empty(
			$wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $sessions, $key ) )
		);

		if ( ! $has( 'service_provider_slot' ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD UNIQUE KEY `service_provider_slot` (`service_id`,`instructor_id`,`start_datetime`)', $sessions ) );
			if ( $wpdb->last_error ) {
				Logger::error( 'A3 migration: adding service_provider_slot failed', [ 'error' => $wpdb->last_error ] );
				return false;
			}
		}

		if ( $has( 'service_slot' ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX `service_slot`', $sessions ) );
			if ( $wpdb->last_error ) {
				Logger::error( 'A3 migration: dropping service_slot failed', [ 'error' => $wpdb->last_error ] );
				return false;
			}
		}

		$wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO %i ( service_id, instructor_id, priority, active, created_at )
				 SELECT p.ID, CAST( m.meta_value AS UNSIGNED ), 0, 1, %s
				 FROM {$wpdb->posts} p
				 JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = 'gg_service_instructor_id'
				 WHERE p.post_type = 'ggrove_service'
				   AND CAST( m.meta_value AS UNSIGNED ) > 0",
				DbTables::service_providers(),
				gmdate( 'Y-m-d H:i:s' )
			)
		);
		if ( $wpdb->last_error ) {
			Logger::error( 'A3 migration: provider backfill failed', [ 'error' => $wpdb->last_error ] );
			return false;
		}

		return true;
	}

	private static function add_session_schedule_block_id_column(): bool {
		global $wpdb;

		$ok = self::apply_column_migration( DbTables::sessions(), [
			'schedule_block_id' => 'VARCHAR(36) NULL AFTER `notes`',
		], 'Session schedule_block_id' );

		if ( ! $ok ) {
			return false;
		}

		// Add the (class_id, schedule_block_id) index if it does not exist.
		// Mirrors the KEY in Installer::install_tables() so regenerate-this-block
		// queries hit an index in PR 3.
		$table = DbTables::sessions();
		$index = $wpdb->get_results(
			$wpdb->prepare(
				'SHOW INDEX FROM %i WHERE Key_name = %s',
				DbTables::sessions(),
				'class_block'
			)
		);

		if ( empty( $index ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD KEY `class_block` (`class_id`, `schedule_block_id`)", $table ));

			if ( $wpdb->last_error ) {
				Logger::error( 'Schedule block index migration: ALTER failed', [
					'table' => $table,
					'error' => $wpdb->last_error,
				] );
				// Index failure is non-fatal — column is what matters for correctness.
			}
		}

		return true;
	}

	/**
	 * One-time backfill: converts each ggrove_class with a recurrence rule into a
	 * single-block gg_class_schedule_blocks meta and tags its existing
	 * sessions with schedule_block_id='primary'.
	 *
	 * Idempotent: skips classes that already have gg_class_schedule_blocks
	 * populated, and only updates sessions whose schedule_block_id is still
	 * NULL.
	 *
	 * Block overrides (instructor_id, location_id, capacity) are intentionally
	 * left null on the migrated 'primary' block so the class-level meta keeps
	 * acting as the default for that block. Studios can override per-block in
	 * PR 2; until then, editing class-level instructor/location continues to
	 * propagate to the primary block exactly as it does today.
	 */
	private static function backfill_schedule_blocks(): bool {
		global $wpdb;

		$classes = get_posts( [
			'post_type'   => 'ggrove_class',
			'post_status' => 'any',
			'numberposts' => -1,
			'fields'      => 'ids',
		] );

		$class_count   = 0;
		$session_count = 0;

		foreach ( $classes as $class_id ) {
			$class_id = (int) $class_id;

			$rule_json = (string) get_post_meta( $class_id, 'gg_class_recurrence_rule', true );
			if ( '' === $rule_json ) {
				continue;
			}

			$existing_blocks = get_post_meta( $class_id, 'gg_class_schedule_blocks', true );
			if ( ! empty( $existing_blocks ) ) {
				// Already migrated (or hand-edited) — leave it alone.
				continue;
			}

			$rule = json_decode( $rule_json, true );
			if ( ! is_array( $rule ) ) {
				Logger::error( 'backfill_schedule_blocks: skipping class with malformed rule.', [
					'class_id' => $class_id,
				] );
				continue;
			}

			$blocks = [
				[
					'id'            => 'primary',
					'label'         => '',
					'rrule'         => $rule,
					'instructor_id' => null,
					'location_id'   => null,
					'capacity'      => null,
				],
			];

			update_post_meta( $class_id, 'gg_class_schedule_blocks', wp_json_encode( $blocks, JSON_UNESCAPED_UNICODE ) );
			++$class_count;

			// Tag every still-untagged session for this class.
			$updated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i
					 SET schedule_block_id = %s,
					     updated_at        = UTC_TIMESTAMP()
					 WHERE class_id = %d
					   AND schedule_block_id IS NULL",
					DbTables::sessions(),
					'primary',
					$class_id
				)
			);

			if ( false !== $updated ) {
				$session_count += (int) $updated;
			}
		}

		Logger::info( 'backfill_schedule_blocks: completed.', [
			'classes_migrated' => $class_count,
			'sessions_tagged'  => $session_count,
		] );

		return true;
	}

	/**
	 * Adds enrollment_id column to gg_bookings.
	 *
	 * Nullable BIGINT UNSIGNED — null on every drop-in / membership / package
	 * booking, set on bookings that fan out from an enrollment. Indexed for
	 * cascade-cancel queries when an enrollment is cancelled. Uses SHOW
	 * COLUMNS pattern per CLAUDE.md Rule 26.
	 */
	private static function add_booking_enrollment_id_column(): bool {
		global $wpdb;

		$ok = self::apply_column_migration( DbTables::bookings(), [
			'enrollment_id' => 'BIGINT UNSIGNED NULL AFTER `client_package_id`',
		], 'Booking enrollment_id' );

		if ( ! $ok ) {
			return false;
		}

		$table = DbTables::bookings();
		$index = $wpdb->get_results(
			$wpdb->prepare(
				'SHOW INDEX FROM %i WHERE Key_name = %s',
				DbTables::bookings(),
				'enrollment_id'
			)
		);

		if ( empty( $index ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD KEY `enrollment_id` (`enrollment_id`)", $table ));

			if ( $wpdb->last_error ) {
				Logger::error( 'Booking enrollment_id index migration: ALTER failed', [
					'table' => $table,
					'error' => $wpdb->last_error,
				] );
				// Index failure is non-fatal — column is what matters for correctness.
			}
		}

		return true;
	}

	/**
	 * Adds restrictions JSON column to gg_promo_codes.
	 *
	 * Uses SHOW COLUMNS pattern per CLAUDE.md Rule 26. Returns false if the
	 * ALTER silently fails.
	 */
	private static function add_promo_restrictions_column(): bool {
		return self::apply_column_migration( DbTables::promo_codes(), [
			'restrictions' => 'JSON NULL AFTER `applies_to`',
		], 'Promo restrictions' );
	}

	/**
	 * Adds per_client_limit and new_clients_only columns to gg_promo_codes.
	 *
	 * Uses SHOW COLUMNS pattern per CLAUDE.md Rule 26.
	 */
	private static function add_promo_per_client_columns(): bool {
		return self::apply_column_migration( DbTables::promo_codes(), [
			'per_client_limit' => 'SMALLINT UNSIGNED NULL AFTER `uses_count`',
			'new_clients_only' => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER `per_client_limit`',
		], 'Promo per-client limits' );
	}

	/**
	 * Adds min_quantity column to gg_promo_codes (group-discount code types —
	 * "X off when booking N+"). Default 1 = no minimum (every existing code).
	 *
	 * Uses SHOW COLUMNS pattern per CLAUDE.md Rule 26.
	 */
	private static function add_promo_min_quantity_column(): bool {
		return self::apply_column_migration( DbTables::promo_codes(), [
			'min_quantity' => 'SMALLINT UNSIGNED NOT NULL DEFAULT 1 AFTER `new_clients_only`',
		], 'Promo minimum quantity' );
	}

	/**
	 * Adds tiers JSON column to gg_promo_codes (group-discount code types,
	 * Slice 2 — tiered ladders "2-3 → 10%, 4+ → 20%"). NULL = flat code.
	 *
	 * Uses SHOW COLUMNS pattern per CLAUDE.md Rule 26.
	 */
	private static function add_promo_tiers_column(): bool {
		return self::apply_column_migration( DbTables::promo_codes(), [
			'tiers' => 'JSON NULL AFTER `min_quantity`',
		], 'Promo tiers' );
	}

	/**
	 * Backfills gg_clients rows for existing guest bookings.
	 *
	 * Finds all gg_bookings rows where client_id IS NULL and guest_email is set,
	 * calls get_or_create_client_by_email() for each unique email, then updates
	 * the booking rows with the resolved client_id and marks the gg_clients row
	 * as is_guest = 1.
	 *
	 * Safe to run on empty tables — no-ops gracefully.
	 */
	private static function backfill_guest_bookings(): void {
		global $wpdb;

		$guest_bookings = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, guest_name, guest_email
			 FROM %i
			 WHERE client_id IS NULL
			   AND guest_email IS NOT NULL
			   AND guest_email != ''
			 ORDER BY id ASC", DbTables::bookings() ));

		if ( empty( $guest_bookings ) ) {
			Logger::info( 'backfill_guest_bookings: no guest bookings to process.' );
			return;
		}

		// Cache email → client_id resolutions to avoid duplicate user creation.
		$resolved = [];
		$updated  = 0;

		foreach ( $guest_bookings as $booking ) {
			$email = sanitize_email( $booking->guest_email );
			$name  = sanitize_text_field( $booking->guest_name ?? '' );

			if ( '' === $email ) {
				continue;
			}

			if ( ! isset( $resolved[ $email ] ) ) {
				$client_id = \GatherGrove\Booking\Services\ClientService::get_or_create_by_email(
					$email,
					$name,
					'booking',
					false,
					'import'
				);

				if ( $client_id > 0 ) {
					// Mark as guest.
					$wpdb->update(
						DbTables::clients(),
						[ 'is_guest' => 1 ],
						[ 'id' => $client_id ],
						[ '%d' ],
						[ '%d' ]
					);
				}

				$resolved[ $email ] = $client_id;
			}

			$client_id = $resolved[ $email ];

			if ( $client_id > 0 ) {
				$wpdb->update(
					DbTables::bookings(),
					[ 'client_id' => $client_id ],
					[ 'id' => absint( $booking->id ) ],
					[ '%d' ],
					[ '%d' ]
				);
				++$updated;
			}
		}

		Logger::info( 'backfill_guest_bookings: completed.', [
			'processed' => count( $guest_bookings ),
			'updated'   => $updated,
		] );
	}

	/**
	 * Unifies client_id across all plugin tables on gg_clients.id.
	 *
	 * Historically the plugin had two parallel conventions — most write paths
	 * stored WP user_id in client_id columns, while a few (gift flows,
	 * invoices, comp packages, promo redemptions, waivers, documents) stored
	 * gg_clients.id. Rule 35 says gg_clients.id is authoritative. This
	 * migration rewrites every client_id value that points to a WP user_id
	 * into the matching gg_clients.id.
	 *
	 * Idempotent: the LEFT JOIN on gg_clients.id skips rows that are already
	 * pointing at a valid gg_clients row (c2.id IS NULL clause filters those
	 * out). Re-running is a no-op once every row converges.
	 *
	 * Tables rewritten: gg_bookings, gg_waitlist, gg_attendance,
	 * gg_client_packages, gg_transactions.
	 *
	 * Tables already on gg_clients.id (no action): gg_promo_redemptions,
	 * gg_client_documents, gg_waiver_signatures.
	 */
	private static function unify_client_id_v1(): void {
		global $wpdb;

		$clients_t = DbTables::clients();

		$tables = [
			DbTables::bookings(),
			DbTables::waitlist(),
			DbTables::attendance(),
			DbTables::client_packages(),
			DbTables::transactions(),
		];

		foreach ( $tables as $table ) {
			// gg_transactions default is 0 (NOT NULL), the rest allow NULL.
			// client_id > 0 covers both: skips NULL and skips 0.
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
			$before = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM %i t
				 INNER JOIN %i c  ON c.user_id = t.client_id
				 LEFT  JOIN %i c2 ON c2.id      = t.client_id
				 WHERE t.client_id > 0 AND c2.id IS NULL", $table, $clients_t, $clients_t ));

			if ( 0 === $before ) {
				Logger::info( 'unify_client_id_v1: nothing to rewrite', [ 'table' => $table ] );
				continue;
			}

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
			$affected = $wpdb->query( $wpdb->prepare(
				"UPDATE %i t
				 INNER JOIN %i c  ON c.user_id = t.client_id
				 LEFT  JOIN %i c2 ON c2.id      = t.client_id
				 SET t.client_id = c.id
				 WHERE t.client_id > 0 AND c2.id IS NULL", $table, $clients_t, $clients_t ));

			Logger::info( 'unify_client_id_v1: rewrote client_id', [
				'table'     => $table,
				'candidate' => $before,
				'affected'  => (int) $affected,
			] );
		}
	}

	/**
	 * One-time backfill: creates transaction records for all existing
	 * gg_client_packages rows so historical data appears in the reports log.
	 */
	public static function backfill_transactions(): void {
		global $wpdb;

		if ( get_option( 'gather_grove_migration_transactions_backfill_v1' ) ) {
			return;
		}

		$packages = $wpdb->get_results( $wpdb->prepare(
			"SELECT cp.*,
			  pm.meta_value AS package_type
			 FROM %i cp
			 LEFT JOIN {$wpdb->prefix}postmeta pm
			   ON cp.package_id = pm.post_id
			   AND pm.meta_key = 'gg_package_type'
			 ORDER BY cp.purchased_at ASC", DbTables::client_packages() ));

		if ( ! is_array( $packages ) ) {
			$packages = [];
		}

		foreach ( $packages as $cp ) {
			// Determine transaction type.
			if ( 'free' === $cp->payment_status ) {
				$type = 'free';
			} elseif ( 'membership' === $cp->package_type ) {
				$type = 'membership';
			} else {
				$type = 'purchase';
			}

			$amount = 'free' === $cp->payment_status
				? 0.00
				: (float) $cp->purchase_price;

			$status = in_array(
				$cp->payment_status,
				[ 'paid', 'active', 'free', 'completed' ],
				true
			) ? 'completed' : $cp->payment_status;

			TransactionService::log(
				$type,
				(int) $cp->client_id,
				$amount,
				[
					'client_package_id' => (int) $cp->id,
					'package_id'        => (int) $cp->package_id,
					'stripe_id'         => 'free' !== $cp->transaction_id
						? $cp->transaction_id
						: null,
					'payment_method'    => 'free' === $cp->payment_status
						? 'free'
						: 'stripe',
					'status'            => $status,
					'currency'          => $cp->currency,
					'description'       => sprintf(
						/* translators: %s: package title */
						__( 'Backfilled: %s', 'gather-grove-booking' ),
						get_the_title( $cp->package_id )
					),
					'created_at'        => $cp->purchased_at,
				]
			);

			// Log cancellation if cancelled.
			if ( ! empty( $cp->cancelled_at ) ) {
				TransactionService::log(
					'cancellation',
					(int) $cp->client_id,
					0.00,
					[
						'client_package_id' => (int) $cp->id,
						'package_id'        => (int) $cp->package_id,
						'stripe_id'         => $cp->stripe_subscription_id ?? null,
						'status'            => 'completed',
						'description'       => __( 'Backfilled cancellation', 'gather-grove-booking' ),
						'created_at'        => $cp->cancelled_at,
					]
				);
			}
		}

		update_option( 'gather_grove_migration_transactions_backfill_v1', '1' );

		Logger::info( 'Transaction backfill completed', [
			'count' => count( $packages ),
		] );
	}

	/**
	 * One-time fix: corrects bookings that used a client_package_id but were
	 * saved with payment_method = 'stripe' instead of 'package'.
	 */
	public static function fix_package_booking_payment(): void {
		global $wpdb;

		$updated = $wpdb->query( $wpdb->prepare(
			"UPDATE %i
			 SET payment_method = 'package',
			     payment_status = 'free',
			     updated_at     = UTC_TIMESTAMP()
			 WHERE client_package_id IS NOT NULL
			   AND client_package_id > 0
			   AND payment_method = 'stripe'", DbTables::bookings() ));

		Logger::info( 'Fixed package booking payment records', [
			'rows_updated' => $updated,
		] );
	}

	/**
	 * Adds tnc_accepted column to gg_bookings.
	 *
	 * Uses SHOW COLUMNS pattern per CLAUDE.md Rule 27.
	 */
	public static function add_tnc_column(): bool {
		return self::apply_column_migration( DbTables::bookings(), [
			'tnc_accepted' => 'TINYINT UNSIGNED NOT NULL DEFAULT 0',
		], 'T&C column' );
	}

	/**
	 * One-time migration: rewrites recurrence-rule JSON so byhour and byminute
	 * are stored as single-element arrays instead of bare integers.
	 *
	 * Early Phase 1 ClassMetaBox saves stored these as ints, but RecurrenceRule
	 * requires arrays — sessions could not be generated for affected classes.
	 * Idempotent: classes already in array form are left untouched.
	 */
	public static function fix_recurrence_byhour(): void {
		$classes = get_posts( [
			'post_type'   => 'ggrove_class',
			'post_status' => 'any',
			'numberposts' => -1,
			'fields'      => 'ids',
		] );

		foreach ( $classes as $class_id ) {
			$rule_json = get_post_meta( $class_id, 'gg_class_recurrence_rule', true );
			if ( empty( $rule_json ) ) {
				continue;
			}

			$rule = json_decode( $rule_json, true );
			if ( ! is_array( $rule ) ) {
				continue;
			}

			$changed = false;

			if ( isset( $rule['byhour'] ) && is_int( $rule['byhour'] ) ) {
				$rule['byhour'] = [ $rule['byhour'] ];
				$changed        = true;
			}

			if ( isset( $rule['byminute'] ) && is_int( $rule['byminute'] ) ) {
				$rule['byminute'] = [ $rule['byminute'] ];
				$changed          = true;
			}

			if ( $changed ) {
				update_post_meta(
					$class_id,
					'gg_class_recurrence_rule',
					wp_json_encode( $rule, JSON_UNESCAPED_UNICODE )
				);
				Logger::info( 'Fixed recurrence rule format', [
					'class_id' => $class_id,
				] );
			}
		}
	}

	/**
	 * Copies `birthday` and `date_of_birth` into each other (rule 209).
	 * `birthday` wins where both are set and differ; the rows that disagreed
	 * are logged by id so a studio can check them.
	 *
	 * @return bool False when the clients table is not there yet.
	 */
	private static function make_dob_columns_agree(): bool {
		global $wpdb;

		$table = DbTables::clients();
		if ( $table !== (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) {
			return false;
		}

		$disagreed = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM %i
				 WHERE birthday IS NOT NULL AND date_of_birth IS NOT NULL
				   AND date_of_birth <> '0000-00-00' AND birthday <> date_of_birth",
				$table
			)
		);
		if ( ! empty( $disagreed ) ) {
			Logger::info( 'DOB columns disagreed — birthday kept (rule 209)', [ 'client_ids' => array_map( 'intval', (array) $disagreed ) ] );
		}

		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET date_of_birth = birthday
				 WHERE birthday IS NOT NULL
				   AND ( date_of_birth IS NULL OR date_of_birth = '0000-00-00' OR date_of_birth <> birthday )",
				$table
			)
		);
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET birthday = date_of_birth
				 WHERE birthday IS NULL AND date_of_birth IS NOT NULL AND date_of_birth <> '0000-00-00'",
				$table
			)
		);

		return '' === $wpdb->last_error;
	}

	/**
	 * Stamps open_key on refund requests still open (refund_requests v2),
	 * newest first, skipping an item that already has an open stamped row.
	 */
	private static function stamp_open_refund_requests(): void {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, kind, item_id FROM %i WHERE status IN ( 'pending', 'processing', 'failed' ) AND open_key IS NULL ORDER BY id DESC",
				DbTables::refund_requests()
			)
		);
		$seen = [];
		foreach ( (array) $rows as $row ) {
			$key = (string) $row->kind . ':' . (int) $row->item_id;
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$wpdb->suppress_errors( true );
			$wpdb->update( DbTables::refund_requests(), [ 'open_key' => $key ], [ 'id' => (int) $row->id ] );
			$wpdb->suppress_errors( false );
		}
	}
}
