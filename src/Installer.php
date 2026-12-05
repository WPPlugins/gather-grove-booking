<?php
/**
 * Handles plugin activation, deactivation, and database table installation.
 *
 * All seven custom tables are created via dbDelta() on activation.
 * The DB version is stored in options so Upgrader can run migrations.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking;

use GatherGrove\Booking\Models\DbTables;

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'GATHER_GROVE_DB_VERSION' ) ) {
	define( 'GATHER_GROVE_DB_VERSION', '1.1.0' );
}

final class Installer {

	/**
	 * Runs on plugin activation.
	 *
	 * Creates tables, registers roles/caps, and persists version numbers.
	 */
	public static function activate(): void {
		// Session B (alignment) — fresh installs are born canonical. Set the
		// rename-migration flag BEFORE install_tables() so DbTables::*()
		// resolves to the canonical `wp_gg_booking_<entity>` names from the
		// very first CREATE TABLE statement. Existing installs (identified by
		// presence of `gather_grove_version`) leave the flag unset; the
		// rename migration in Upgrader::maybe_upgrade() handles those on
		// the next page load.
		$is_fresh_install = ! get_option( 'gather_grove_version' );
		if ( $is_fresh_install ) {
			update_option( DbTables::RENAME_MIGRATION_FLAG, '1' );
		}

		self::install_tables();
		Capabilities::register_roles();

		update_option( 'gather_grove_version',    GATHER_GROVE_VERSION );
		update_option( 'gather_grove_db_version', GATHER_GROVE_DB_VERSION );

		// One-time data fix: legacy recurrence rules stored byhour/byminute
		// as bare ints instead of single-element arrays. Idempotent.
		Upgrader::fix_recurrence_byhour();
		update_option( 'gather_grove_migration_byhour_fixed', '1' );

		self::seed_default_terms();

		// Generate sessions immediately so they are available right away
		// without waiting for the first scheduled cron run (up to 24 hours).
		\GatherGrove\Booking\Cron\CronManager::maybe_run_on_activation();

		flush_rewrite_rules();
	}

	/**
	 * Runs on plugin deactivation.
	 *
	 * Does NOT remove data — that lives in uninstall.php.
	 */
	public static function deactivate(): void {
		// Remove scheduled cron events so they don't fire after deactivation.
		\GatherGrove\Booking\Cron\CronManager::deactivate();

		flush_rewrite_rules();
	}

	/**
	 * Seeds default taxonomy terms for Class Types and Class Levels.
	 */
	public static function seed_default_terms(): void {
		$type_terms = [ 'Class', 'Workshop', 'Course', 'Retreat', 'Event' ];
		foreach ( $type_terms as $term_name ) {
			if ( ! term_exists( $term_name, 'ggrove_class_type' ) ) {
				wp_insert_term( $term_name, 'ggrove_class_type' );
			}
		}

		$level_terms = [ 'All Levels', 'Assisted', 'Beginner', 'Intermediate', 'Advanced' ];
		foreach ( $level_terms as $term_name ) {
			if ( ! term_exists( $term_name, 'ggrove_class_level' ) ) {
				wp_insert_term( $term_name, 'ggrove_class_level' );
			}
		}

		$age_terms = [ 'All Ages', 'Kids', 'Teens', 'Adults' ];
		foreach ( $age_terms as $term_name ) {
			if ( ! term_exists( $term_name, 'ggrove_class_age' ) ) {
				wp_insert_term( $term_name, 'ggrove_class_age' );
			}
		}
	}

	/**
	 * Creates (or upgrades) all custom tables using dbDelta().
	 *
	 * Safe to call repeatedly — dbDelta only applies changes.
	 */
	public static function install_tables(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();

		// -----------------------------------------------------------------------
		// {prefix}gg_sessions — individual occurrences of a class OR
		// a service-bound appointment (exactly one of class_id / service_id
		// is non-zero). Appointment rows carry class_id=0 + service_id>0.
		// -----------------------------------------------------------------------
		dbDelta(
			"CREATE TABLE " . DbTables::sessions() . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				uuid CHAR(36) NOT NULL DEFAULT '',
				class_id BIGINT UNSIGNED NOT NULL,
				service_id BIGINT UNSIGNED NULL,
				instructor_id BIGINT UNSIGNED NOT NULL,
				location_id BIGINT UNSIGNED NOT NULL,
				room_id BIGINT UNSIGNED NULL,
				start_datetime DATETIME NOT NULL,
				end_datetime DATETIME NOT NULL,
				capacity SMALLINT UNSIGNED NOT NULL DEFAULT 0,
				seats_taken SMALLINT UNSIGNED NOT NULL DEFAULT 0,
				status VARCHAR(20) NOT NULL DEFAULT 'scheduled',
				is_demo TINYINT(1) NOT NULL DEFAULT 0,
				is_substitute TINYINT(1) NOT NULL DEFAULT 0,
				sub_instructor_id BIGINT UNSIGNED NULL,
				is_overridden TINYINT(1) NOT NULL DEFAULT 0,
				virtual_url VARCHAR(500) NULL,
				zoom_meeting_id BIGINT UNSIGNED NULL,
				virtual_url_source VARCHAR(20) NULL,
				notes TEXT NULL,
				cancellation_reason TEXT NULL,
				cancelled_at DATETIME NULL,
				cancelled_by BIGINT UNSIGNED NULL,
				schedule_block_id VARCHAR(36) NULL,
				course_lesson_id BIGINT UNSIGNED NULL,
				cohort_id BIGINT UNSIGNED NULL,
				cohort_position INT UNSIGNED NULL,
				recording_url VARCHAR(500) NULL,
				pre_class_space_id BIGINT UNSIGNED NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				UNIQUE KEY uuid (uuid),
				KEY class_id (class_id),
				KEY service_id (service_id),
				KEY instructor_id (instructor_id),
				KEY location_id (location_id),
				KEY room_id (room_id),
				KEY start_datetime (start_datetime),
				KEY status (status),
				KEY class_start (class_id,start_datetime),
				KEY service_start (service_id,start_datetime),
				KEY class_block (class_id,schedule_block_id),
				KEY course_lesson_id (course_lesson_id),
				KEY cohort_id (cohort_id),
				UNIQUE KEY service_provider_slot (service_id,instructor_id,start_datetime)
			) ENGINE=InnoDB {$charset_collate};"
		);

		// -----------------------------------------------------------------------
		// {prefix}gg_bookings — every booking ever made
		// -----------------------------------------------------------------------
		dbDelta(
			"CREATE TABLE " . DbTables::bookings() . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				uuid CHAR(36) NOT NULL DEFAULT '',
				session_id BIGINT UNSIGNED NOT NULL,
				client_id BIGINT UNSIGNED NULL,
				guest_name VARCHAR(100) NULL,
				guest_email VARCHAR(200) NULL,
				guest_phone VARCHAR(30) NULL,
				booking_type VARCHAR(20) NOT NULL DEFAULT 'dropin',
				client_package_id BIGINT UNSIGNED NULL,
				enrollment_id BIGINT UNSIGNED NULL,
				parent_booking_id BIGINT UNSIGNED NULL,
				group_size TINYINT UNSIGNED NOT NULL DEFAULT 1,
				amount_paid DECIMAL(10,2) NOT NULL DEFAULT 0.00,
				total_amount DECIMAL(10,2) NULL,
				currency CHAR(3) NOT NULL DEFAULT 'USD',
				payment_status VARCHAR(20) NOT NULL DEFAULT 'pending',
				payment_method VARCHAR(30) NULL,
				pay_via VARCHAR(20) NULL,
				transaction_id VARCHAR(200) NULL,
				stripe_payment_intent_id VARCHAR(200) NULL,
				session_credit_id BIGINT UNSIGNED NULL,
				status VARCHAR(20) NOT NULL DEFAULT 'confirmed',
				is_demo TINYINT(1) NOT NULL DEFAULT 0,
				waitlist_position SMALLINT UNSIGNED NULL,
				booked_by_user_id BIGINT UNSIGNED NULL,
				cancellation_reason TEXT NULL,
				cancelled_at DATETIME NULL,
				notes TEXT NULL,
				tnc_accepted TINYINT UNSIGNED NOT NULL DEFAULT 0,
				intake_entry_uuid CHAR(36) NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				UNIQUE KEY uuid (uuid),
				KEY session_id (session_id),
				KEY client_id (client_id),
				KEY guest_email (guest_email),
				KEY status (status),
				KEY payment_status (payment_status),
				KEY session_status (session_id,status),
				KEY client_status (client_id,status),
				KEY enrollment_id (enrollment_id),
				KEY parent_booking_id (parent_booking_id),
				KEY intake_entry_uuid (intake_entry_uuid),
				KEY created_at (created_at)
			) ENGINE=InnoDB {$charset_collate};"
		);

		// -----------------------------------------------------------------------
		// {prefix}gg_waitlist
		// -----------------------------------------------------------------------
		dbDelta(
			"CREATE TABLE " . DbTables::waitlist() . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				uuid CHAR(36) NOT NULL DEFAULT '',
				session_id BIGINT UNSIGNED NOT NULL,
				client_id BIGINT UNSIGNED NULL,
				guest_email VARCHAR(200) NULL,
				guest_name VARCHAR(100) NULL,
				position SMALLINT UNSIGNED NOT NULL,
				status VARCHAR(20) NOT NULL DEFAULT 'waiting',
				notified_at DATETIME NULL,
				accept_by DATETIME NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				UNIQUE KEY uuid (uuid),
				UNIQUE KEY session_client (session_id,client_id)
			) ENGINE=InnoDB {$charset_collate};"
		);

		// -----------------------------------------------------------------------
		// {prefix}gg_attendance
		// -----------------------------------------------------------------------
		dbDelta(
			"CREATE TABLE " . DbTables::attendance() . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				session_id BIGINT UNSIGNED NOT NULL,
				booking_id BIGINT UNSIGNED NOT NULL,
				client_id BIGINT UNSIGNED NULL,
				status VARCHAR(20) NOT NULL DEFAULT 'registered',
				checked_in_at DATETIME NULL,
				checked_in_by BIGINT UNSIGNED NULL,
				notes TEXT NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				UNIQUE KEY session_booking (session_id,booking_id),
				KEY booking_id (booking_id),
				KEY client_status (client_id,status),
				KEY status_created (status,created_at)
			) ENGINE=InnoDB {$charset_collate};"
		);

		// -----------------------------------------------------------------------
		// {prefix}gg_client_packages — purchased class packs / passes / memberships
		// -----------------------------------------------------------------------
		dbDelta(
			"CREATE TABLE " . DbTables::client_packages() . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				uuid CHAR(36) NOT NULL DEFAULT '',
				client_id BIGINT UNSIGNED NOT NULL,
				package_id BIGINT UNSIGNED NOT NULL,
				sessions_total SMALLINT UNSIGNED NULL,
				sessions_remaining SMALLINT UNSIGNED NULL,
				sessions_used SMALLINT UNSIGNED NOT NULL DEFAULT 0,
				purchase_price DECIMAL(10,2) NOT NULL DEFAULT 0.00,
				amount_due DECIMAL(10,2) NULL,
				pending_rate DECIMAL(10,2) NULL,
				pending_rate_effective DATETIME NULL,
				grace_until DATETIME NULL,
				renewal_discount DECIMAL(10,2) NULL,
				renewal_discount_percent DECIMAL(5,2) NULL,
				renewal_discount_until DATETIME NULL,
				currency CHAR(3) NOT NULL DEFAULT 'USD',
				payment_status VARCHAR(20) NOT NULL DEFAULT 'paid',
				transaction_id VARCHAR(200) NULL,
				stripe_subscription_id VARCHAR(200) NULL,
				stripe_customer_id VARCHAR(200) NULL,
				payer_client_id BIGINT UNSIGNED NULL,
				stripe_schedule_id VARCHAR(200) NULL,
				plan_key VARCHAR(50) NULL,
				plan_installments SMALLINT UNSIGNED NULL,
				plan_paid_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
				plan_status VARCHAR(20) NOT NULL DEFAULT 'none',
				billing_interval VARCHAR(20) NULL,
				billing_interval_count TINYINT UNSIGNED NOT NULL DEFAULT 1,
				collection_method VARCHAR(20) NULL,
				attend_days VARCHAR(20) NULL,
				starts_on DATETIME NULL,
				date_window TINYINT(1) NOT NULL DEFAULT 0,
				next_billing_date DATETIME NULL,
				sessions_monthly_allowance SMALLINT UNSIGNED NULL,
				sessions_used_this_period SMALLINT UNSIGNED NOT NULL DEFAULT 0,
				period_start DATETIME NULL,
				cancelled_at DATETIME NULL,
				cancellation_reason TEXT NULL,
				purchased_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				expires_at DATETIME NULL,
				activated_at DATETIME NULL,
				paused_at DATETIME NULL,
				status VARCHAR(20) NOT NULL DEFAULT 'active',
				notes TEXT NULL,
				intake_entry_uuid CHAR(36) NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				UNIQUE KEY uuid (uuid),
				KEY client_id (client_id),
				KEY package_id (package_id),
				KEY status (status),
				KEY idx_stripe_subscription (stripe_subscription_id),
				KEY idx_payer_status (payer_client_id,status),
				KEY intake_entry_uuid (intake_entry_uuid)
			) ENGINE=InnoDB {$charset_collate};"
		);

		// -----------------------------------------------------------------------
		// {prefix}gg_clients — studio-specific profile data extending wp_users
		// -----------------------------------------------------------------------
		dbDelta(
			"CREATE TABLE " . DbTables::clients() . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				uuid CHAR(36) NOT NULL DEFAULT '',
				user_id BIGINT UNSIGNED NULL,
				stripe_customer_id VARCHAR(200) NULL,
				phone VARCHAR(30) NULL,
				date_of_birth DATE NULL,
				birth_month TINYINT UNSIGNED NULL,
				emergency_contact_name VARCHAR(100) NULL,
				emergency_contact_phone VARCHAR(30) NULL,
				studio_credit_balance DECIMAL(10,2) NOT NULL DEFAULT 0.00,
				internal_notes TEXT NULL,
				internal_tags VARCHAR(500) NULL,
				desk_notes TEXT NULL,
				desk_notes_updated_by BIGINT UNSIGNED NULL,
				desk_notes_updated_at DATETIME NULL,
				household_parent_id BIGINT UNSIGNED NULL,
				household_manager TINYINT(1) NOT NULL DEFAULT 0,
				household_supported TINYINT(1) NOT NULL DEFAULT 0,
				household_billed_separately TINYINT(1) NULL DEFAULT NULL,
				member_deleted_at DATETIME NULL DEFAULT NULL,
				is_guest TINYINT(1) NOT NULL DEFAULT 0,
				is_demo TINYINT(1) NOT NULL DEFAULT 0,
				guest_token VARCHAR(64) NULL,
				marketing_opt_in TINYINT(1) NOT NULL DEFAULT 1,
				sms_opt_in TINYINT(1) NOT NULL DEFAULT 0,
				email_verified TINYINT(1) NOT NULL DEFAULT 0,
				email_verified_at DATETIME NULL,
				custom_fields JSON NULL,
				badges JSON NULL,
				waiver_signed_at DATETIME NULL,
				waiver_version VARCHAR(20) NULL,
				source VARCHAR(50) NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				UNIQUE KEY uuid (uuid),
				UNIQUE KEY user_id (user_id),
				KEY idx_household_parent (household_parent_id)
			) ENGINE=InnoDB {$charset_collate};"
		);

		// -----------------------------------------------------------------------
		// {prefix}gg_notifications_log — audit trail for all outgoing messages
		// -----------------------------------------------------------------------
		dbDelta(
			"CREATE TABLE " . DbTables::notifications_log() . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				recipient_email VARCHAR(200) NOT NULL,
				recipient_user_id BIGINT UNSIGNED NULL,
				notification_type VARCHAR(50) NOT NULL,
				related_id BIGINT UNSIGNED NULL,
				related_type VARCHAR(30) NULL,
				channel VARCHAR(10) NOT NULL DEFAULT 'email',
				status VARCHAR(20) NOT NULL DEFAULT 'sent',
				error_message TEXT NULL,
				sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY recipient_email (recipient_email),
				KEY notification_type (notification_type),
				KEY sent_at (sent_at),
				KEY related (related_type,related_id)
			) ENGINE=InnoDB {$charset_collate};"
		);

		// -----------------------------------------------------------------------
		// {prefix}gg_booking_notifications — the in-app notification inbox.
		// Recipient-facing state (read/dismiss lifecycle), distinct from the
		// notifications_log outbound audit trail above. recipient_user_id is a
		// WP USER id — not gg_clients (rule 35 does not apply): notifications
		// go to anyone who logs in, instructors included, and sibling plugins
		// write into this store (via PublicApi\Notify) speaking WP user ids.
		// dedupe_key is a caller-supplied natural key under a UNIQUE index so
		// retry paths / double-fired hooks can never double-notify (NULL rows
		// are exempt — MySQL allows repeated NULLs under UNIQUE).
		// -----------------------------------------------------------------------
		dbDelta(
			"CREATE TABLE " . DbTables::notifications() . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				recipient_user_id BIGINT UNSIGNED NOT NULL,
				kind VARCHAR(64) NOT NULL,
				title VARCHAR(255) NOT NULL,
				body TEXT NULL,
				url TEXT NULL,
				dedupe_key VARCHAR(191) NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				read_at DATETIME NULL,
				dismissed_at DATETIME NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY dedupe_key (dedupe_key),
				KEY recipient_created (recipient_user_id,created_at),
				KEY kind (kind)
			) ENGINE=InnoDB {$charset_collate};"
		);

		// -----------------------------------------------------------------------
		// {prefix}gg_transactions — financial event log for reporting
		// -----------------------------------------------------------------------
		dbDelta(
			"CREATE TABLE " . DbTables::transactions() . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				uuid CHAR(36) NOT NULL DEFAULT '',
				type VARCHAR(50) NOT NULL,
				client_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				client_package_id BIGINT UNSIGNED NULL,
				booking_id BIGINT UNSIGNED NULL,
				package_id BIGINT UNSIGNED NULL,
				amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
				currency CHAR(3) NOT NULL DEFAULT 'USD',
				status VARCHAR(20) NOT NULL DEFAULT 'completed',
				is_demo TINYINT(1) NOT NULL DEFAULT 0,
				payment_method VARCHAR(50) NULL,
				stripe_id VARCHAR(200) NULL,
				stripe_payment_intent_id VARCHAR(200) NULL,
				description TEXT NULL,
				meta JSON NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				UNIQUE KEY uuid (uuid),
				KEY idx_client_id (client_id),
				KEY idx_client_package_id (client_package_id),
				KEY idx_type (type),
				KEY idx_created_at (created_at),
				KEY idx_stripe_id (stripe_id),
				KEY idx_stripe_pi (stripe_payment_intent_id)
			) ENGINE=InnoDB {$charset_collate};"
		);

		// -----------------------------------------------------------------------
		// {prefix}gg_promo_codes — discount codes for purchases
		// -----------------------------------------------------------------------
		dbDelta(
			"CREATE TABLE " . DbTables::promo_codes() . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				uuid CHAR(36) NOT NULL DEFAULT '',
				code VARCHAR(50) NOT NULL,
				type VARCHAR(10) NOT NULL DEFAULT 'percent',
				amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
				applies_to VARCHAR(64) NOT NULL DEFAULT 'all',
				uses_limit SMALLINT UNSIGNED NULL,
				uses_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
				held_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
				per_client_limit SMALLINT UNSIGNED NULL,
				new_clients_only TINYINT(1) NOT NULL DEFAULT 0,
				min_quantity SMALLINT UNSIGNED NOT NULL DEFAULT 1,
				seats_per_use SMALLINT UNSIGNED NULL,
				pack_scope VARCHAR(8) NULL,
				applies_to_renewals TINYINT(1) NOT NULL DEFAULT 0,
				per_client_period VARCHAR(10) NOT NULL DEFAULT 'lifetime',
				birthday_month_only TINYINT(1) NOT NULL DEFAULT 0,
				tiers JSON NULL,
				expires_at DATETIME NULL,
				active TINYINT(1) NOT NULL DEFAULT 1,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				UNIQUE KEY uuid (uuid),
				UNIQUE KEY code (code),
				KEY idx_active (active),
				KEY idx_expires_at (expires_at)
			) ENGINE=InnoDB {$charset_collate};"
		);

		// -----------------------------------------------------------------------
		// {prefix}gg_promo_redemptions — per-redemption audit rows for promo codes.
		// Used for per-client-limit enforcement (COUNT by promo + email).
		// enrollment_id (1.218.0) links a redemption made on a whole-course
		// enrollment (promo context 'courses'); NULL on every other rail.
		// status (promo holds): held | redeemed | released — see
		// Models\PromoRedemption. hold_reason says why a held row's money is
		// still outstanding; held_at / released_at stamp the transitions.
		// -----------------------------------------------------------------------
		dbDelta(
			"CREATE TABLE " . DbTables::promo_redemptions() . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				promo_code_id BIGINT UNSIGNED NOT NULL,
				client_id BIGINT UNSIGNED NULL,
				email VARCHAR(200) NOT NULL DEFAULT '',
				booking_id BIGINT UNSIGNED NULL,
				client_package_id BIGINT UNSIGNED NULL,
				enrollment_id BIGINT UNSIGNED NULL,
				redeemed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				status VARCHAR(10) NOT NULL DEFAULT 'redeemed',
				hold_reason VARCHAR(20) NULL,
				held_at DATETIME NULL,
				released_at DATETIME NULL,
				PRIMARY KEY  (id),
				KEY idx_promo (promo_code_id),
				KEY idx_enrollment (enrollment_id),
				KEY idx_booking (booking_id),
				KEY idx_client_package (client_package_id),
				KEY idx_status (status),
				KEY idx_email (email),
				KEY idx_promo_email (promo_code_id, email)
			) ENGINE=InnoDB {$charset_collate};"
		);

		// -----------------------------------------------------------------------
		// {prefix}gg_gift_cards — stored-value vouchers (Gift Cards arc).
		//
		// A buyer pays for a card worth `initial_value`; the holder redeems the
		// `code` for studio credit (rule 126 BalanceService), drawing `balance`
		// down to 0. A TABLE (not a CPT) keeps value-bearing secret codes out of
		// wp_posts — mirrors gg_promo_codes. Never hard-deleted (rule 11).
		// See docs/gift-cards-spec.md. A COURSE GIFT (rule 253) sets
		// package_id: it unlocks that course through its linked one-use promo
		// code (promo_code_id) and never becomes credit. deliver_at holds the
		// recipient email back until a chosen day (delivered_at = sent).
		// -----------------------------------------------------------------------
		dbDelta(
			"CREATE TABLE " . DbTables::gift_cards() . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				uuid CHAR(36) NOT NULL DEFAULT '',
				code VARCHAR(32) NOT NULL,
				initial_value DECIMAL(10,2) NOT NULL DEFAULT 0.00,
				balance DECIMAL(10,2) NOT NULL DEFAULT 0.00,
				currency CHAR(3) NOT NULL DEFAULT 'USD',
				status VARCHAR(20) NOT NULL DEFAULT 'pending',
				purchaser_client_id BIGINT UNSIGNED NULL,
				recipient_client_id BIGINT UNSIGNED NULL,
				recipient_email VARCHAR(200) NULL,
				recipient_name VARCHAR(200) NULL,
				gift_message TEXT NULL,
				transaction_id VARCHAR(200) NULL,
				is_demo TINYINT(1) NOT NULL DEFAULT 0,
				expires_at DATETIME NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				activated_at DATETIME NULL,
				redeemed_at DATETIME NULL,
				package_id BIGINT UNSIGNED NULL,
				promo_code_id BIGINT UNSIGNED NULL,
				deliver_at DATETIME NULL,
				delivered_at DATETIME NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uuid (uuid),
				UNIQUE KEY code (code),
				KEY idx_status (status),
				KEY idx_recipient_email (recipient_email),
				KEY idx_expires_at (expires_at)
			) ENGINE=InnoDB {$charset_collate};"
		);

		// -----------------------------------------------------------------------
		// {prefix}gg_session_instructors — co-instructor junction (Team Teaching).
		//
		// One row per (session × co-instructor). Holds CO-instructors ONLY — the
		// lead instructor stays on gg_sessions.instructor_id and is never
		// duplicated here (rule: the lead is the instructor of record). Purely
		// additive: empty = "no co-instructors," the correct default for every
		// existing session, so no backfill is needed. instructor_id is a
		// ggrove_instructor POST id (not a WP user id). See docs/team-teaching-spec.md.
		// -----------------------------------------------------------------------
		dbDelta(
			"CREATE TABLE " . DbTables::session_instructors() . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				session_id BIGINT UNSIGNED NOT NULL,
				instructor_id BIGINT UNSIGNED NOT NULL,
				role VARCHAR(20) NOT NULL DEFAULT 'co',
				position SMALLINT UNSIGNED NOT NULL DEFAULT 0,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				UNIQUE KEY session_instructor_role (session_id, instructor_id, role),
				KEY idx_session (session_id),
				KEY idx_instructor (instructor_id)
			) ENGINE=InnoDB {$charset_collate};"
		);

		// -----------------------------------------------------------------------
		// {prefix}gg_automations — scheduler queue for advanced notifications.
		//
		// One row per scheduled notification. Listeners on existing actions
		// insert rows at event time; AutomationDispatcher reads pending rows
		// every 5 minutes and dispatches the matching sender.
		//
		// Distinct from gg_notifications_log (audit trail of what went out) —
		// this table is the *queue*, log is the *receipt*.
		// -----------------------------------------------------------------------
		dbDelta(
			"CREATE TABLE " . DbTables::automations() . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				automation_type VARCHAR(64) NOT NULL,
				client_id BIGINT UNSIGNED NULL,
				related_id BIGINT UNSIGNED NULL,
				related_type VARCHAR(32) NULL,
				scheduled_for DATETIME NOT NULL,
				status VARCHAR(16) NOT NULL DEFAULT 'pending',
				idempotency_key VARCHAR(191) NOT NULL,
				payload LONGTEXT NULL,
				attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
				last_error TEXT NULL,
				sent_at DATETIME NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				UNIQUE KEY idempotency_key (idempotency_key),
				KEY status_scheduled (status, scheduled_for),
				KEY type_related (automation_type, related_id, related_type),
				KEY client_type (client_id, automation_type)
			) ENGINE=InnoDB {$charset_collate};"
		);

		// -----------------------------------------------------------------------
		// {prefix}gg_enrollments — one row per (client × enrollment course)
		//
		// Enrollment classes (ggrove_class with class mode = 'enrollment') sell as
		// a multi-session course rather than per-session. One enrollment fans
		// out into N child gg_bookings rows linked via gg_bookings.enrollment_id
		// — instructor rosters, attendance, capacity, and waitlist all key off
		// gg_bookings exactly as they do for drop-in bookings, but the parent
		// enrollment row carries the financial / lifecycle state (purchase
		// price, refund policy, cancellation).
		// -----------------------------------------------------------------------
		dbDelta(
			"CREATE TABLE " . DbTables::enrollments() . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				client_id BIGINT UNSIGNED NOT NULL,
				class_id BIGINT UNSIGNED NOT NULL,
				status VARCHAR(20) NOT NULL DEFAULT 'active',
				enrolled_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				total_sessions SMALLINT UNSIGNED NOT NULL DEFAULT 0,
				purchase_price DECIMAL(10,2) NOT NULL DEFAULT 0.00,
				currency CHAR(3) NOT NULL DEFAULT 'USD',
				payment_status VARCHAR(20) NOT NULL DEFAULT 'pending',
				transaction_id VARCHAR(200) NULL,
				stripe_payment_intent_id VARCHAR(200) NULL,
				is_open_enrollment TINYINT(1) NOT NULL DEFAULT 0,
				cancelled_at DATETIME NULL,
				cancellation_reason TEXT NULL,
				refund_amount DECIMAL(10,2) NULL,
				notes TEXT NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY client_id (client_id),
				KEY class_id (class_id),
				KEY status (status),
				KEY client_class (client_id,class_id)
			) ENGINE=InnoDB {$charset_collate};"
		);

		// -----------------------------------------------------------------------
		// {prefix}gg_availability — recurring weekly availability windows
		// for service-bound appointments. One row per day-of-week + time
		// range. AvailabilityService::generate_slots() projects these onto
		// a date range to produce bookable slots. See Appointments arc
		// Stage 3.A.
		// -----------------------------------------------------------------------
		dbDelta(
			"CREATE TABLE " . DbTables::availability() . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				service_id BIGINT UNSIGNED NOT NULL,
				day_of_week TINYINT UNSIGNED NOT NULL,
				start_time TIME NOT NULL,
				end_time TIME NOT NULL,
				slot_duration_min SMALLINT UNSIGNED NOT NULL DEFAULT 30,
				slot_interval_min SMALLINT UNSIGNED NOT NULL DEFAULT 30,
				capacity SMALLINT UNSIGNED NOT NULL DEFAULT 1,
				valid_from DATE NULL,
				valid_until DATE NULL,
				timezone VARCHAR(64) NOT NULL DEFAULT 'UTC',
				instructor_id BIGINT UNSIGNED NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY service_id (service_id),
				KEY service_day (service_id,day_of_week),
				KEY service_instructor (service_id,instructor_id)
			) ENGINE=InnoDB {$charset_collate};"
		);

		// -----------------------------------------------------------------------
		// {prefix}gg_client_documents — files uploaded to client records
		// dbDelta like every other table: it probes with SHOW TABLES itself and
		// only DESCRIBEs a table that exists, so first activation logs no wpdb
		// error (the reason this table once had a hand-rolled existence probe
		// in front of a raw CREATE TABLE).
		// -----------------------------------------------------------------------
		dbDelta(
			"CREATE TABLE " . DbTables::client_documents() . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				client_id BIGINT UNSIGNED NOT NULL,
				filename VARCHAR(255) NOT NULL DEFAULT '',
				original_name VARCHAR(255) NOT NULL DEFAULT '',
				label VARCHAR(255) NOT NULL DEFAULT '',
				file_type VARCHAR(100) NOT NULL DEFAULT '',
				file_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
				uploaded_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
				uploaded_at DATETIME NOT NULL,
				expires_on DATE NULL,
				expiry_notified VARCHAR(10) NULL,
				PRIMARY KEY  (id),
				KEY client_id (client_id)
			) ENGINE=InnoDB {$charset_collate};"
		);

		// -----------------------------------------------------------------------
		// {prefix}gg_stripe_webhook_log — Stripe webhook event idempotency log.
		// One row per Stripe event_id received. UNIQUE KEY on event_id makes
		// duplicate webhook deliveries fail loudly at INSERT, which
		// WebhookController turns into a 200 short-circuit before any
		// processing runs. Spec: bundle-handshakes.md §2.1 readiness.
		// -----------------------------------------------------------------------
		dbDelta(
			"CREATE TABLE " . DbTables::stripe_webhook_log() . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				event_id VARCHAR(255) NOT NULL,
				event_type VARCHAR(100) NOT NULL DEFAULT '',
				received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				UNIQUE KEY event_id (event_id),
				KEY received_at (received_at)
			) ENGINE=InnoDB {$charset_collate};"
		);

		// -----------------------------------------------------------------------
		// {prefix}gg_session_credits — lot-based session-entitlement ledger.
		//
		// Each grant is an immutable lot (one row) with a decrementing
		// count_remaining and its own expires_at. Consumption draws down the
		// soonest-expiring, non-empty, non-expired lot first (FIFO-by-expiry).
		// A booking that consumes a credit records which lot it drew from on
		// gg_bookings.session_credit_id so cancellation can refund that exact
		// lot. See docs/session-credits-ledger-spec.md.
		// -----------------------------------------------------------------------
		dbDelta(
			"CREATE TABLE " . DbTables::session_credits() . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				client_id BIGINT UNSIGNED NOT NULL,
				class_type_id BIGINT UNSIGNED NOT NULL,
				count_granted INT UNSIGNED NOT NULL,
				count_remaining INT UNSIGNED NOT NULL,
				granted_at DATETIME NOT NULL,
				expires_at DATETIME NULL,
				source VARCHAR(40) NOT NULL,
				source_ref VARCHAR(191) NULL,
				created_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				KEY client_class (client_id,class_type_id),
				KEY draw_order (client_id,class_type_id,expires_at),
				KEY source_lookup (source,source_ref)
			) ENGINE=InnoDB {$charset_collate};"
		);

		// -----------------------------------------------------------------------
		// {prefix}gg_waiver_signatures — client waiver signing records
		// dbDelta — see the gg_client_documents note above.
		// -----------------------------------------------------------------------
		dbDelta(
			"CREATE TABLE " . DbTables::waiver_signatures() . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				uuid CHAR(36) NOT NULL DEFAULT '',
				client_id BIGINT UNSIGNED NOT NULL,
				waiver_id BIGINT UNSIGNED NOT NULL,
				version_signed VARCHAR(64) NOT NULL DEFAULT '',
				signed_at DATETIME NOT NULL,
				ip_address VARCHAR(45) NOT NULL DEFAULT '',
				method VARCHAR(16) NOT NULL DEFAULT 'online',
				entry_uuid CHAR(36) NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uuid (uuid),
				KEY client_waiver (client_id,waiver_id),
				KEY waiver_id (waiver_id),
				KEY entry_uuid (entry_uuid)
			) ENGINE=InnoDB {$charset_collate};"
		);

		// -----------------------------------------------------------------------
		// {prefix}gg_sub_requests — instructor-raised "find me a sub" requests
		//
		// Deliberately a REQUEST log, not a second source of truth for who is
		// teaching. The teaching assignment continues to live where it always
		// has — sessions.is_substitute + sessions.sub_instructor_id — and a
		// claim here simply writes that. Two records of "who teaches this" is
		// precisely the drift this table must not create.
		//
		// `status` runs open|claimed|cancelled|expired. The partial-unique
		// behaviour MySQL lacks is emulated by `open_key`: it holds the
		// session_id while the row is open and NULL once it is not, so the
		// UNIQUE index permits any number of closed rows per session but only
		// one open one. NULLs are not compared by UNIQUE in MySQL, which is
		// exactly the property being used here.
		//
		// dbDelta — see the gg_client_documents note above.
		// -----------------------------------------------------------------------
		dbDelta(
			"CREATE TABLE " . DbTables::sub_requests() . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				uuid CHAR(36) NOT NULL DEFAULT '',
				session_id BIGINT UNSIGNED NOT NULL,
				open_key BIGINT UNSIGNED NULL,
				requested_by BIGINT UNSIGNED NOT NULL,
				reason VARCHAR(255) NOT NULL DEFAULT '',
				status VARCHAR(16) NOT NULL DEFAULT 'open',
				claimed_by BIGINT UNSIGNED NULL,
				claimed_at DATETIME NULL,
				cancelled_at DATETIME NULL,
				last_escalated_at DATETIME NULL,
				created_at DATETIME NOT NULL,
				updated_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uuid (uuid),
				UNIQUE KEY one_open_per_session (open_key),
				KEY session_id (session_id),
				KEY status (status),
				KEY requested_by (requested_by),
				KEY claimed_by (claimed_by)
			) ENGINE=InnoDB {$charset_collate};"
		);

		// -----------------------------------------------------------------------
		// {prefix}gg_household_invites — adult invite/accept consent flow
		// (Family Accounts Phase 4). One row per invite a payer sends to an adult
		// to join their household. The signed accept token is derived from
		// (id | created_at) — no token column. status ∈ pending|accepted|declined
		// |cancelled|expired. accepted_client_id records who linked. The row is
		// never deleted (audit trail) — cancel/expire flips status. See
		// docs/family-accounts-spec.md §7.
		// -----------------------------------------------------------------------
		dbDelta(
			"CREATE TABLE " . DbTables::household_invites() . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				uuid CHAR(36) NOT NULL DEFAULT '',
				payer_client_id BIGINT UNSIGNED NOT NULL,
				email VARCHAR(200) NOT NULL DEFAULT '',
				invited_name VARCHAR(200) NOT NULL DEFAULT '',
				status VARCHAR(16) NOT NULL DEFAULT 'pending',
				accepted_client_id BIGINT UNSIGNED NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				expires_at DATETIME NULL,
				accepted_at DATETIME NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uuid (uuid),
				KEY idx_payer (payer_client_id),
				KEY idx_email (email),
				KEY idx_payer_status (payer_client_id, status)
			) ENGINE=InnoDB {$charset_collate};"
		);

		// -----------------------------------------------------------------------
		// {prefix}gg_membership_requests — approval-gated membership requests.
		//
		// When a membership package has gg_package_requires_approval=1, the buyer
		// submits a REQUEST (no charge) instead of subscribing directly. The studio
		// approves or rejects; on approval the buyer completes the normal subscribe
		// flow and the request is marked 'fulfilled'. The recurring subscription is
		// only ever created AFTER approval — no charge-then-refund.
		//
		// Lifecycle: pending → approved → fulfilled, or pending → rejected. Rows are
		// never deleted (audit trail, rule 11) — status carries the state. See
		
		//
		// 🔑 `client_id` is WHO THE ACCESS IS FOR; `requested_by_client_id` is
		// WHO ASKED (1.169.0). They differ whenever a payer requests on behalf
		// of a household member — the booking gate asks about the member, so
		// the approval has to land on the member, while every email about the
		// request still has to reach the adult who filed it. NULL means the
		// two are the same person, which is what every pre-1.169.0 row is.
		// -----------------------------------------------------------------------
		dbDelta(
			"CREATE TABLE " . DbTables::membership_requests() . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				uuid CHAR(36) NOT NULL DEFAULT '',
				client_id BIGINT UNSIGNED NOT NULL,
				requested_by_client_id BIGINT UNSIGNED NULL,
				package_id BIGINT UNSIGNED NOT NULL,
				status VARCHAR(20) NOT NULL DEFAULT 'pending',
				proposed_amount DECIMAL(10,2) NULL,
				agreed_amount DECIMAL(10,2) NULL,
				agreed_days VARCHAR(20) NULL,
				customer_note TEXT NULL,
				studio_note TEXT NULL,
				client_package_id BIGINT UNSIGNED NULL,
				decided_by BIGINT UNSIGNED NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				decided_at DATETIME NULL,
				fulfilled_at DATETIME NULL,
				updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				UNIQUE KEY uuid (uuid),
				KEY idx_client (client_id),
				KEY idx_package (package_id),
				KEY idx_status (status),
				KEY idx_client_status (client_id, status)
			) ENGINE=InnoDB {$charset_collate};"
		);

		// -----------------------------------------------------------------------
		// {prefix}gg_waiver_reminders — the waiver-reminder ledger (1.188.0).
		//
		// One row per waiver named in a reminder email. `version` is the waiver
		// version the client was chased for, so a revised waiver starts a fresh
		// allowance; `trigger_type` separates the daily sweep ('auto') from a
		// person pressing send on the Waivers screen ('manual'). Only 'auto'
		// rows count toward the per-version cap, every row counts toward the
		// spacing. Rows are never deleted (rule 11's audit posture).
		// -----------------------------------------------------------------------
		dbDelta(
			"CREATE TABLE " . DbTables::waiver_reminders() . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				client_id BIGINT UNSIGNED NOT NULL,
				waiver_id BIGINT UNSIGNED NOT NULL,
				version VARCHAR(50) NOT NULL DEFAULT '',
				trigger_type VARCHAR(10) NOT NULL DEFAULT 'auto',
				status VARCHAR(10) NOT NULL DEFAULT 'sent',
				recipient_email VARCHAR(200) NOT NULL DEFAULT '',
				sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY idx_client_waiver (client_id, waiver_id, version),
				KEY idx_sent_at (sent_at)
			) ENGINE=InnoDB {$charset_collate};"
		);

		// -----------------------------------------------------------------------
		// {prefix}gg_package_draws — which pack paid for which booking (1.197.0,
		// rule 168).
		//
		// One row per pack a package-funded booking drew from: `seats` debited
		// from that pack, `restored_seats` handed back so far. A group booking
		// larger than the client's oldest pack spans two or more packs of the
		// same package, and gg_bookings.client_package_id can only name one, so
		// the ledger is what lets a cancel return every seat to the pack it
		// came from. Written inside the deduction's own transaction. Bookings
		// made before 1.197.0 have no rows here and restore to
		// gg_bookings.client_package_id as before.
		//
		// `booking_uuid` is part of the key: a booking id is reused after a
		// table is dropped or truncated (a factory reset, a test run), and a
		// draw row must never be read as belonging to a different booking
		// that happens to get the same id. Readers match id AND uuid.
		// -----------------------------------------------------------------------
		dbDelta(
			"CREATE TABLE " . DbTables::package_draws() . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				booking_id BIGINT UNSIGNED NOT NULL,
				booking_uuid CHAR(36) NOT NULL DEFAULT '',
				client_package_id BIGINT UNSIGNED NOT NULL,
				seats SMALLINT UNSIGNED NOT NULL DEFAULT 1,
				restored_seats SMALLINT UNSIGNED NOT NULL DEFAULT 0,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				restored_at DATETIME NULL,
				PRIMARY KEY  (id),
				KEY idx_booking (booking_id),
				KEY idx_client_package (client_package_id)
			) ENGINE=InnoDB {$charset_collate};"
		);

		// -----------------------------------------------------------------------
		// {prefix}gg_closures — "Closed for Business" (1.202.0, rule 173).
		//
		// One row per studio closure. The window is kept as the studio TYPED it:
		// a local wall clock (`start_local` inclusive, `end_local` exclusive — an
		// all-day closure of Jan 13 is 2027-01-13 00:00 → 2027-01-14 00:00) plus
		// the `timezone` it was typed in. Each session is matched in ITS
		// location's timezone, so a window never slides an hour across a DST
		// change. `start_utc` / `end_utc` are that window read in `timezone`,
		// kept only for cheap "what is coming up" lookups (reminders, portal).
		// `scope` is JSON {"type":"all"|"locations"|"rooms"|"classes"|
		// "instructors","ids":[…]}; `excluded_sessions` is the JSON list of
		// session ids staff unticked on the preview; `counts` is the run's
		// totals (bookings, people, money by destination, failures).
		// -----------------------------------------------------------------------
		dbDelta(
			"CREATE TABLE " . DbTables::closures() . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				uuid CHAR(36) NOT NULL DEFAULT '',
				title VARCHAR(200) NOT NULL DEFAULT '',
				reason TEXT NULL,
				internal_note TEXT NULL,
				start_local DATETIME NOT NULL,
				end_local DATETIME NOT NULL,
				timezone VARCHAR(64) NOT NULL DEFAULT '',
				all_day TINYINT(1) NOT NULL DEFAULT 1,
				start_utc DATETIME NULL,
				end_utc DATETIME NULL,
				scope TEXT NULL,
				excluded_sessions TEXT NULL,
				block_appointments TINYINT(1) NOT NULL DEFAULT 0,
				refund_override VARCHAR(10) NOT NULL DEFAULT 'card',
				status VARCHAR(20) NOT NULL DEFAULT 'draft',
				counts TEXT NULL,
				created_by BIGINT UNSIGNED NULL,
				started_at DATETIME NULL,
				completed_at DATETIME NULL,
				notice_sent_at DATETIME NULL,
				reminder_sent_at DATETIME NULL,
				lifted_at DATETIME NULL,
				lifted_by BIGINT UNSIGNED NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY idx_status (status),
				KEY idx_window (start_utc,end_utc)
			) ENGINE=InnoDB {$charset_collate};"
		);

		// -----------------------------------------------------------------------
		// {prefix}gg_closure_items — what a closure did (1.202.0, rule 173).
		//
		// A session row (`booking_id` = 0, action `cancel_session`) per session
		// the closure takes out, written `pending` on confirm and flipped to
		// `done` / `failed` by the batch that cancels it; then one row per
		// booking that cancel retired (`booking_retired`, or
		// `course_date_dropped` for an enrollment-course seat — the course
		// carries on). `outcome` is JSON: for a session row the
		// cancel_session() result the closing messages are composed from, for a
		// booking row its money outcome. `booking_id` is NOT NULL DEFAULT 0 on
		// purpose: MySQL lets a UNIQUE key hold any number of NULLs, and this
		// key is what makes a re-run or a retry idempotent. `notified_at` is
		// stamped once the closing messages covered the row, so a retry after a
		// partial failure never mails anyone twice.
		// -----------------------------------------------------------------------
		dbDelta(
			"CREATE TABLE " . DbTables::closure_items() . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				closure_id BIGINT UNSIGNED NOT NULL,
				session_id BIGINT UNSIGNED NOT NULL,
				booking_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				action VARCHAR(30) NOT NULL DEFAULT 'cancel_session',
				outcome LONGTEXT NULL,
				status VARCHAR(10) NOT NULL DEFAULT 'pending',
				error TEXT NULL,
				attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
				notified_at DATETIME NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				UNIQUE KEY closure_session_booking (closure_id,session_id,booking_id),
				KEY idx_closure_status (closure_id,status),
				KEY idx_session (session_id)
			) ENGINE=InnoDB {$charset_collate};"
		);

		// -----------------------------------------------------------------------
		// {prefix}gg_service_providers — who can be booked for a service
		// (appointments A3). One row per provider; priority orders "anyone
		// available" assignment (lowest first) and the client's provider list.
		// A service with no rows falls back to its gg_service_instructor_id
		// meta (Slots\ServiceProviders).
		// -----------------------------------------------------------------------
		dbDelta(
			"CREATE TABLE " . DbTables::service_providers() . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				service_id BIGINT UNSIGNED NOT NULL,
				instructor_id BIGINT UNSIGNED NOT NULL,
				priority SMALLINT UNSIGNED NOT NULL DEFAULT 0,
				active TINYINT(1) NOT NULL DEFAULT 1,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				UNIQUE KEY service_instructor (service_id,instructor_id),
				KEY instructor_id (instructor_id)
			) ENGINE=InnoDB {$charset_collate};"
		);

		// -----------------------------------------------------------------------
		// {prefix}gg_course_claims — a guest's free course claim waiting for
		// the email confirmation (rule 186, Payments\CourseFreeClaim). The code
		// is HELD while it waits (redemption_id, hold reason 'claim'); the
		// account and the access are made only when the emailed link is
		// confirmed. token_hash is an HMAC of the link's secret — the secret
		// itself is never stored. status ∈ pending | confirming | confirmed |
		// expired | refused. Rows are kept (audit trail).
		// -----------------------------------------------------------------------
		dbDelta(
			"CREATE TABLE " . DbTables::course_claims() . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				token_hash CHAR(64) NOT NULL,
				email VARCHAR(200) NOT NULL DEFAULT '',
				name VARCHAR(200) NOT NULL DEFAULT '',
				consent TINYINT(1) NULL,
				package_id BIGINT UNSIGNED NOT NULL,
				course_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				promo_id BIGINT UNSIGNED NOT NULL,
				code VARCHAR(64) NOT NULL DEFAULT '',
				redemption_id BIGINT UNSIGNED NULL,
				status VARCHAR(12) NOT NULL DEFAULT 'pending',
				client_id BIGINT UNSIGNED NULL,
				client_package_id BIGINT UNSIGNED NULL,
				sends SMALLINT UNSIGNED NOT NULL DEFAULT 1,
				created_at DATETIME NOT NULL,
				expires_at DATETIME NOT NULL,
				locked_at DATETIME NULL,
				confirmed_at DATETIME NULL,
				closed_at DATETIME NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY token_hash (token_hash),
				KEY email (email),
				KEY status_expires (status,expires_at)
			) ENGINE=InnoDB {$charset_collate};"
		);

		// -----------------------------------------------------------------------
		// {prefix}gg_billing_rehomes — the journal of membership re-homes
		
		// attempt to move a membership's billing onto another person's Stripe
		// customer. `uuid` is the rehome id inside every Stripe idempotency key
		// (`rehome:<uuid>:<step>`) and metadata stamp. `state` runs planned →
		// waiting_on_invoice | waiting_on_payment_method → subscription_created
		// → row_swapped → old_cancelled → credit_moved → done, or ends failed /
		// rolled_back / abandoned. `plan` is the dry-run result that was
		// approved (JSON); `steps` records every step with the Stripe ids and
		// idempotency keys it used (JSON). Rows are never deleted (audit trail),
		// as with gg_household_invites.
		// -----------------------------------------------------------------------
		dbDelta(
			"CREATE TABLE " . DbTables::billing_rehomes() . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				uuid CHAR(36) NOT NULL DEFAULT '',
				client_package_id BIGINT UNSIGNED NOT NULL,
				member_client_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				reason VARCHAR(20) NOT NULL DEFAULT '',
				from_payer_client_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				to_payer_client_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				from_customer_id VARCHAR(64) NOT NULL DEFAULT '',
				to_customer_id VARCHAR(64) NOT NULL DEFAULT '',
				from_subscription_id VARCHAR(64) NOT NULL DEFAULT '',
				to_subscription_id VARCHAR(64) NOT NULL DEFAULT '',
				state VARCHAR(32) NOT NULL DEFAULT 'planned',
				plan LONGTEXT NULL,
				steps LONGTEXT NULL,
				requested_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
				last_error TEXT NULL,
				created_at DATETIME NOT NULL,
				updated_at DATETIME NOT NULL,
				completed_at DATETIME NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uuid (uuid),
				KEY cp_state (client_package_id,state),
				KEY state (state),
				KEY from_subscription (from_subscription_id),
				KEY to_payer_state (to_payer_client_id,state)
			) ENGINE=InnoDB {$charset_collate};"
		);

		// -----------------------------------------------------------------------
		// {prefix}gg_refund_requests — refunds the Front Desk role ASKED for and
		// the managers' decisions (docs/front-desk-spec.md §5.4). `kind` +
		// `item_id` name what is refunded: a booking (bookings.id), a pack
		// purchase (client_packages.id) or one membership charge
		// (transactions.id). `status` runs pending → processing → approved, or
		// declined (with `decline_reason`), or failed (`result_message`; a
		// manager may retry). A manager's own refund at the desk is written
		// here too, already approved, so every desk refund has one record.
		// `open_key` = "kind:item_id" while a request is open (pending /
		// processing / failed) and NULL once decided: its UNIQUE key is what
		// makes "one open request per item" true when two people press at
		// once (MySQL allows any number of NULLs in a unique index).
		// Rows are never deleted (audit trail).
		// -----------------------------------------------------------------------
		dbDelta(
			"CREATE TABLE " . DbTables::refund_requests() . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				kind VARCHAR(20) NOT NULL DEFAULT '',
				item_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				client_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
				destination VARCHAR(20) NOT NULL DEFAULT 'original',
				end_access TINYINT(1) NOT NULL DEFAULT 0,
				reason VARCHAR(30) NOT NULL DEFAULT '',
				note TEXT NULL,
				status VARCHAR(20) NOT NULL DEFAULT 'pending',
				requested_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
				decided_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
				decline_reason TEXT NULL,
				result_message TEXT NULL,
				created_at DATETIME NOT NULL,
				updated_at DATETIME NOT NULL,
				decided_at DATETIME NULL,
				open_key VARCHAR(64) NULL DEFAULT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY open_key (open_key),
				KEY status (status),
				KEY kind_item (kind,item_id,status),
				KEY client (client_id),
				KEY requested_by (requested_by,status)
			) ENGINE=InnoDB {$charset_collate};"
		);

		// -----------------------------------------------------------------------
		// {prefix}gg_disputes — chargebacks Stripe told us about (access & money
		// spec §3.5, rule 214). One row per Stripe dispute (`du_…`), whatever
		// it was for: a booking, a pack, a membership charge, a gift card, any
		// other payment on the ledger, or a payment Booking can't match
		// (`object_type` ''). `status` is Stripe's own (needs_response,
		// under_review, won, lost, warning_*…); `outcome` is set once, by the
		// first close, and is the claim that ends access on a lost dispute
		// exactly once. The MONEY lives on the ledger (`dispute` /
		// `dispute_fee` rows in gg_transactions), never here. Rows are never
		// deleted (audit trail; Factory Reset drops the table).
		// -----------------------------------------------------------------------
		dbDelta(
			"CREATE TABLE " . DbTables::disputes() . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				stripe_dispute_id VARCHAR(64) NOT NULL DEFAULT '',
				charge_id VARCHAR(64) NOT NULL DEFAULT '',
				payment_intent_id VARCHAR(200) NOT NULL DEFAULT '',
				amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
				currency CHAR(3) NOT NULL DEFAULT 'USD',
				reason VARCHAR(50) NOT NULL DEFAULT '',
				status VARCHAR(40) NOT NULL DEFAULT '',
				outcome VARCHAR(10) NOT NULL DEFAULT '',
				evidence_due_by DATETIME NULL,
				object_type VARCHAR(20) NOT NULL DEFAULT '',
				object_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				client_package_id BIGINT UNSIGNED NULL,
				booking_id BIGINT UNSIGNED NULL,
				client_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				livemode TINYINT(1) NOT NULL DEFAULT 0,
				access_ended TINYINT(1) NOT NULL DEFAULT 0,
				created_at DATETIME NOT NULL,
				updated_at DATETIME NOT NULL,
				closed_at DATETIME NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY stripe_dispute_id (stripe_dispute_id),
				KEY payment_intent_id (payment_intent_id),
				KEY outcome_due (outcome,evidence_due_by),
				KEY client (client_id)
			) ENGINE=InnoDB {$charset_collate};"
		);

		// -----------------------------------------------------------------------
		// {prefix}gg_space_rentals — space rentals (rule 232). A renter (no
		// account needed; a client row is attached by email) asks for a room
		// for a window; staff approve or decline. Approval HOLDS the room —
		// an `approved` or `confirmed` row blocks it in RoomConflictChecker
		// exactly like a scheduled session — and bills the agreed `amount`
		// on one invoice (`gg_invoice_linked_type = 'rental'`). Paid →
		// `confirmed`; unpaid by `hold_expires_at` (or the invoice voided) →
		// `released`. `start_datetime` / `end_datetime` are UTC (rule 5).
		// Contact fields are kept on the row because the request is the
		// record of who asked, whatever later happens to the client row.
		// Rows are never deleted (audit trail; status carries the state).
		//
		// Rental agreement (1.274.0, rule 242): with "require a signed
		// agreement" on, approval writes `agreement_html` (the studio's
		// template with the merge tags filled — a FROZEN snapshot, never
		// re-rendered) and `special_terms`, and moves the row to
		// `awaiting_signature` (holds the room like `approved`; no invoice
		// yet). The renter's link carries a random token; only its SHA-256
		// is stored (`sign_token_hash`), never the token. Signing records
		// `signed_name` (typed), `signed_at` (UTC), `signed_ip`,
		// `signed_user_agent`, then bills as before. `after_hours_fee` is the
		// time-band fee priced at request time (part of `quoted_amount`).
		// -----------------------------------------------------------------------
		dbDelta(
			"CREATE TABLE " . DbTables::space_rentals() . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				uuid CHAR(36) NOT NULL DEFAULT '',
				room_id BIGINT UNSIGNED NOT NULL,
				location_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				client_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				contact_name VARCHAR(191) NOT NULL DEFAULT '',
				organization VARCHAR(191) NOT NULL DEFAULT '',
				email VARCHAR(191) NOT NULL DEFAULT '',
				phone VARCHAR(50) NOT NULL DEFAULT '',
				headcount INT UNSIGNED NULL,
				notes TEXT NULL,
				start_datetime DATETIME NOT NULL,
				end_datetime DATETIME NOT NULL,
				status VARCHAR(20) NOT NULL DEFAULT 'pending',
				quoted_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
				after_hours_fee DECIMAL(10,2) NOT NULL DEFAULT 0.00,
				amount DECIMAL(10,2) NULL,
				invoice_id BIGINT UNSIGNED NULL,
				hold_expires_at DATETIME NULL,
				studio_note TEXT NULL,
				decided_by BIGINT UNSIGNED NULL,
				decided_at DATETIME NULL,
				paid_at DATETIME NULL,
				closed_at DATETIME NULL,
				special_terms TEXT NULL,
				agreement_html LONGTEXT NULL,
				sign_token_hash CHAR(64) NULL,
				signed_name VARCHAR(191) NULL,
				signed_at DATETIME NULL,
				signed_ip VARCHAR(45) NULL,
				signed_user_agent VARCHAR(255) NULL,
				created_at DATETIME NOT NULL,
				updated_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uuid (uuid),
				KEY sign_token_hash (sign_token_hash),
				KEY room_window (room_id,start_datetime),
				KEY status_hold (status,hold_expires_at),
				KEY client (client_id)
			) ENGINE=InnoDB {$charset_collate};"
		);

		// -----------------------------------------------------------------------
		// {prefix}gg_season_fees — season registration fees (rule 239). One row
		// per client per season (`season_start`, the season's first day in the
		// site's timezone), written the first time the client is active in
		// that season (SeasonFee::sync()). `amount_due` is the fee as it was
		// set then, so changing the setting mid-season never re-bills anyone.
		// Money paid is the ledger only: `registration_fee` transactions whose
		// meta `season_fee_id` names the row (rule 32). `waived` = the studio
		// let this client off for the season. Rows are never deleted.
		// -----------------------------------------------------------------------
		dbDelta(
			"CREATE TABLE " . DbTables::season_fees() . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				uuid CHAR(36) NOT NULL DEFAULT '',
				client_id BIGINT UNSIGNED NOT NULL,
				season_start DATE NOT NULL,
				amount_due DECIMAL(10,2) NOT NULL DEFAULT 0.00,
				currency CHAR(3) NOT NULL DEFAULT 'USD',
				status VARCHAR(20) NOT NULL DEFAULT 'open',
				waived_by BIGINT UNSIGNED NULL,
				waived_at DATETIME NULL,
				created_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uuid (uuid),
				UNIQUE KEY client_season (client_id,season_start),
				KEY season_status (season_start,status)
			) ENGINE=InnoDB {$charset_collate};"
		);

		// -----------------------------------------------------------------------
		// {prefix}gg_document_access_log — who opened, uploaded, re-dated or
		// deleted a client document, and when (rule 240). A medical
		// certificate is health data, so every look at one is recorded.
		// Append-only; rows outlive a deleted document (`detail` keeps its
		// name) and go only when the client's personal data is erased.
		// -----------------------------------------------------------------------
		dbDelta(
			"CREATE TABLE " . DbTables::document_access_log() . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				document_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				client_id BIGINT UNSIGNED NOT NULL,
				user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				action VARCHAR(20) NOT NULL,
				detail VARCHAR(255) NOT NULL DEFAULT '',
				created_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				KEY client_created (client_id,created_at),
				KEY document_id (document_id)
			) ENGINE=InnoDB {$charset_collate};"
		);

		// -----------------------------------------------------------------------
		// {prefix}gg_opt_consent_answers — optional consents (photo / video
		// permission and the like, rule 247): one row per answer a person
		// gave, or a parent / staff member gave for them. Append-only: the
		// latest row per (client, consent) is the current answer, the rest is
		// the who + when history. Never a booking gate.
		// -----------------------------------------------------------------------
		dbDelta(
			"CREATE TABLE " . DbTables::opt_consent_answers() . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				client_id BIGINT UNSIGNED NOT NULL,
				consent_id BIGINT UNSIGNED NOT NULL,
				version VARCHAR(50) NOT NULL DEFAULT '',
				answer VARCHAR(20) NOT NULL,
				answered_by_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				source VARCHAR(20) NOT NULL DEFAULT '',
				created_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				KEY client_consent (client_id,consent_id,id),
				KEY consent_id (consent_id)
			) ENGINE=InnoDB {$charset_collate};"
		);
	}
}
