<?php
/**
 * Registers the General settings section and fields.
 *
 * Option stored as array in 'gather_grove_general'.
 * SettingsManager keys: general.currency, general.date_format,
 * general.time_format, general.duration_display
 *
 * Studio identity fields (studio_name + studio_logo_id) moved to the
 * dedicated Branding tab in v0.7.119 (now the merged "Brand" tab,
 * BrandSettings, since v1.0 Phase 1B) — see
 * Upgrader::gg_migration_branding_settings_v1 for the one-shot copy.
 *
 * Timezone is intentionally not a plugin setting — it is inherited from
 * WordPress core (Settings → General → Timezone) via
 * DateTimeHelper::get_site_timezone(). The General settings screen renders a
 * read-only display of the inherited value so studio owners know where to
 * change it.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Settings;

use GatherGrove\Booking\Services\DemoDataService;
use GatherGrove\Booking\Services\DemoMode;
use GatherGrove\Booking\Services\DemoSeeder;
use GatherGrove\Booking\Utilities\DurationFormatter;
use GatherGrove\Booking\Utilities\LabelHelper;

defined( 'ABSPATH' ) || exit;

final class GeneralSettings {

	private const OPTION_NAME = 'gather_grove_general';
	private const PAGE_SLUG   = 'gg-booking-settings-general';
	private const SECTION_ID  = 'gg_general_studio';

	/**
	 * Registers the admin_init hook. Called by Admin::boot_settings().
	 */
	public function init(): void {
		add_action( 'admin_init', [ $this, 'register' ] );
		add_action( 'wp_ajax_gather_grove_purge_demo_data', [ $this, 'ajax_purge_demo_data' ] );
		add_action( 'wp_ajax_gather_grove_seed_demo_data', [ $this, 'ajax_seed_demo_data' ] );
	}

	/**
	 * AJAX: seed (or reseed) the demo sample studio (Phase 4c). Backs the
	 * "Seed sample studio" button on the Demo card. When a demo studio already
	 * exists it reseeds (purge first); otherwise it seeds fresh.
	 */
	public function ajax_seed_demo_data(): void {
		check_ajax_referer( 'gather_grove_seed_demo_data', 'nonce' );

		if ( ! current_user_can( 'gg_manage_settings' ) ) {
			wp_send_json_error(
				[ 'message' => __( 'You do not have permission to seed demo data.', 'gather-grove-booking' ) ],
				403
			);
		}

		// Long-running on slower hosts (media generation + bookings); give it room.
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 120 );
		}

		$result = DemoSeeder::is_seeded() ? DemoSeeder::reseed() : DemoSeeder::seed();

		wp_send_json_success(
			[
				'result'  => $result,
				'message' => sprintf(
					/* translators: 1: demo login username, 2: demo login password */
					__( 'Sample studio created. Demo login — username: %1$s, password: %2$s. Reload to see the inventory.', 'gather-grove-booking' ),
					DemoSeeder::LOGIN_USER,
					(string) ( $result['login_pass'] ?? DemoSeeder::LOGIN_PASS )
				),
			]
		);
	}

	/**
	 * AJAX: purge all demo-flagged data (Phase 4b). Backs the "Purge demo
	 * data" button on the Demo card. Available regardless of whether Demo
	 * Mode is currently on.
	 */
	public function ajax_purge_demo_data(): void {
		check_ajax_referer( 'gather_grove_purge_demo_data', 'nonce' );

		if ( ! current_user_can( 'gg_manage_settings' ) ) {
			wp_send_json_error(
				[ 'message' => __( 'You do not have permission to purge demo data.', 'gather-grove-booking' ) ],
				403
			);
		}

		$deleted = DemoDataService::purge();
		$total   = array_sum( $deleted );

		wp_send_json_success(
			[
				'deleted' => $deleted,
				'message' => sprintf(
					/* translators: %s: number of demo records removed */
					_n( 'Purged %s demo record.', 'Purged %s demo records.', $total, 'gather-grove-booking' ),
					number_format_i18n( $total )
				),
			]
		);
	}

	/**
	 * Registers the option, section, and fields with the WordPress Settings API.
	 */
	public function register(): void {
		register_setting(
			self::OPTION_NAME,
			self::OPTION_NAME,
			[
				'type'              => 'array',
				'sanitize_callback' => [ $this, 'sanitize_options' ],
				'default'           => [],
			]
		);

		add_settings_section(
			self::SECTION_ID,
			esc_html__( 'Studio', 'gather-grove-booking' ),
			[ $this, 'render_studio_section_intro' ],
			self::PAGE_SLUG
		);

		add_settings_field(
			'currency',
			esc_html__( 'Currency', 'gather-grove-booking' ),
			[ $this, 'render_currency_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'timezone',
			esc_html__( 'Timezone', 'gather-grove-booking' ),
			[ $this, 'render_timezone_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'date_format',
			esc_html__( 'Date Format', 'gather-grove-booking' ),
			[ $this, 'render_date_format_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'time_format',
			esc_html__( 'Time Format', 'gather-grove-booking' ),
			[ $this, 'render_time_format_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'duration_display',
			esc_html__( 'Duration Display', 'gather-grove-booking' ),
			[ $this, 'render_duration_display_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'my_account_page_url',
			esc_html__( 'My Account Page URL', 'gather-grove-booking' ),
			[ $this, 'render_my_account_page_url_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'instructor_dashboard_page_url',
			esc_html__( 'Instructor Dashboard Page URL', 'gather-grove-booking' ),
			[ $this, 'render_instructor_dashboard_page_url_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'front_desk_page_url',
			esc_html__( 'Front Desk Page URL', 'gather-grove-booking' ),
			[ $this, 'render_front_desk_page_url_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'front_desk_default_view',
			esc_html__( 'Front Desk Opens On', 'gather-grove-booking' ),
			[ $this, 'render_front_desk_default_view_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'schedule_page_url',
			esc_html__( 'Schedule Page URL', 'gather-grove-booking' ),
			[ $this, 'render_schedule_page_url_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		// Audit B23: these three were read by senders, dynamic tags and the
		// review-request email but had no field and were dropped by the
		// allowlist sanitiser — so they could never be set.
		add_settings_field(
			'schedule_page_id',
			esc_html__( 'Schedule Page', 'gather-grove-booking' ),
			[ $this, 'render_schedule_page_id_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'packages_page_id',
			esc_html__( 'Memberships & Packages Page', 'gather-grove-booking' ),
			[ $this, 'render_packages_page_id_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'google_review_url',
			esc_html__( 'Google Review URL', 'gather-grove-booking' ),
			[ $this, 'render_google_review_url_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'booking_page_url',
			esc_html__( 'Booking Page URL', 'gather-grove-booking' ),
			[ $this, 'render_booking_page_url_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'login_page_url',
			esc_html__( 'Login Page URL', 'gather-grove-booking' ),
			[ $this, 'render_login_page_url_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'register_page_url',
			esc_html__( 'Registration Page URL', 'gather-grove-booking' ),
			[ $this, 'render_register_page_url_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'password_reset_page_url',
			esc_html__( 'Password Reset Page URL', 'gather-grove-booking' ),
			[ $this, 'render_password_reset_page_url_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'magic_login',
			esc_html__( 'Magic-Link Sign-In', 'gather-grove-booking' ),
			[ $this, 'render_magic_login_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'site_access',
			esc_html__( 'Who Can See the Site', 'gather-grove-booking' ),
			[ $this, 'render_site_access_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'memberships_page_url',
			esc_html__( 'Memberships Page URL', 'gather-grove-booking' ),
			[ $this, 'render_memberships_page_url_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'services_page_url',
			esc_html__( 'Services Page URL', 'gather-grove-booking' ),
			[ $this, 'render_services_page_url_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'show_membership_suggestions',
			esc_html__( 'Membership Suggestions', 'gather-grove-booking' ),
			[ $this, 'render_show_membership_suggestions_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		// --- Custom Labels ------------------------------------------------------
		// Phase 2 Remaining → Custom Labels Stage 1 (v0.7.39). Studios with
		// different domain language (Gatherings/Sessions/Facilitators/etc.)
		// override the default "Class"/"Instructor" wording here. Reach
		// contract documented in the section intro + LabelHelper class
		// docblock (rule 124).

		add_settings_section(
			'gg_general_labels',
			esc_html__( 'Custom Labels', 'gather-grove-booking' ),
			[ $this, 'render_labels_section_intro' ],
			self::PAGE_SLUG
		);

		add_settings_field(
			'label_class_singular',
			esc_html__( 'Class (singular)', 'gather-grove-booking' ),
			[ $this, 'render_label_class_singular_field' ],
			self::PAGE_SLUG,
			'gg_general_labels'
		);

		add_settings_field(
			'label_class_plural',
			esc_html__( 'Classes (plural)', 'gather-grove-booking' ),
			[ $this, 'render_label_class_plural_field' ],
			self::PAGE_SLUG,
			'gg_general_labels'
		);

		add_settings_field(
			'label_instructor_singular',
			esc_html__( 'Instructor (singular)', 'gather-grove-booking' ),
			[ $this, 'render_label_instructor_singular_field' ],
			self::PAGE_SLUG,
			'gg_general_labels'
		);

		add_settings_field(
			'label_instructor_plural',
			esc_html__( 'Instructors (plural)', 'gather-grove-booking' ),
			[ $this, 'render_label_instructor_plural_field' ],
			self::PAGE_SLUG,
			'gg_general_labels'
		);

		// Appointments arc Stage 3.F — per-studio Service labels override.
		add_settings_field(
			'label_service_singular',
			esc_html__( 'Appointment (singular)', 'gather-grove-booking' ),
			[ $this, 'render_label_service_singular_field' ],
			self::PAGE_SLUG,
			'gg_general_labels'
		);

		add_settings_field(
			'label_service_plural',
			esc_html__( 'Appointments (plural)', 'gather-grove-booking' ),
			[ $this, 'render_label_service_plural_field' ],
			self::PAGE_SLUG,
			'gg_general_labels'
		);

		// --- Custom Client Fields ---------------------------------------------------
		// Placed directly below Custom Labels (Phase 3d) — both are studio
		// vocabulary / per-client data config, so they group together.

		add_settings_section(
			'gg_general_custom_fields',
			esc_html__( 'Custom Client Fields', 'gather-grove-booking' ),
			[ $this, 'render_custom_fields_intro' ],
			self::PAGE_SLUG
		);

		add_settings_field(
			'custom_client_fields',
			esc_html__( 'Fields', 'gather-grove-booking' ),
			[ $this, 'render_custom_client_fields_field' ],
			self::PAGE_SLUG,
			'gg_general_custom_fields'
		);

		// --- Custom Client Badges ---------------------------------------------------

		add_settings_section(
			'gg_general_badges',
			esc_html__( 'Custom Client Badges', 'gather-grove-booking' ),
			[ $this, 'render_badges_intro' ],
			self::PAGE_SLUG
		);

		add_settings_field(
			'custom_client_badges',
			esc_html__( 'Badges', 'gather-grove-booking' ),
			[ $this, 'render_custom_client_badges_field' ],
			self::PAGE_SLUG,
			'gg_general_badges'
		);

		// --- Terms & Conditions -------------------------------------------------

		add_settings_section(
			'gg_general_legal',
			esc_html__( 'Legal', 'gather-grove-booking' ),
			'__return_false',
			self::PAGE_SLUG
		);

		add_settings_field(
			'cancellation_policy',
			esc_html__( 'Cancellation Policy', 'gather-grove-booking' ),
			[ $this, 'render_cancellation_policy_field' ],
			self::PAGE_SLUG,
			'gg_general_legal'
		);

		add_settings_field(
			'tnc_type',
			esc_html__( 'Terms & Conditions', 'gather-grove-booking' ),
			[ $this, 'render_tnc_type_field' ],
			self::PAGE_SLUG,
			'gg_general_legal'
		);

		add_settings_field(
			'tnc_label',
			esc_html__( 'T&C Checkbox Label', 'gather-grove-booking' ),
			[ $this, 'render_tnc_label_field' ],
			self::PAGE_SLUG,
			'gg_general_legal'
		);

		add_settings_field(
			'tnc_required',
			esc_html__( 'T&C Required', 'gather-grove-booking' ),
			[ $this, 'render_tnc_required_field' ],
			self::PAGE_SLUG,
			'gg_general_legal'
		);

		add_settings_field(
			'tnc_text',
			esc_html__( 'T&C Text', 'gather-grove-booking' ),
			[ $this, 'render_tnc_text_field' ],
			self::PAGE_SLUG,
			'gg_general_legal'
		);

		add_settings_field(
			'tnc_url',
			esc_html__( 'T&C URL', 'gather-grove-booking' ),
			[ $this, 'render_tnc_url_field' ],
			self::PAGE_SLUG,
			'gg_general_legal'
		);

		// --- Waivers ----------------------------------------------------------------

		add_settings_section(
			'gg_general_waivers',
			esc_html__( 'Waivers', 'gather-grove-booking' ),
			'__return_false',
			self::PAGE_SLUG
		);

		add_settings_field(
			'studio_waiver_id',
			esc_html__( 'Studio-Wide Waiver', 'gather-grove-booking' ),
			[ $this, 'render_studio_waiver_field' ],
			self::PAGE_SLUG,
			'gg_general_waivers'
		);

		add_settings_field(
			'waiver_auto_reminders',
			esc_html__( 'Automatic Waiver Reminders', 'gather-grove-booking' ),
			[ $this, 'render_waiver_auto_reminders_field' ],
			self::PAGE_SLUG,
			'gg_general_waivers'
		);

		// --- Invoices ---------------------------------------------------------------

		add_settings_section(
			'gg_general_invoices',
			esc_html__( 'Invoices', 'gather-grove-booking' ),
			'__return_false',
			self::PAGE_SLUG
		);

		add_settings_field(
			'invoice_expiry_days',
			esc_html__( 'Default Expiry (days)', 'gather-grove-booking' ),
			[ $this, 'render_invoice_expiry_field' ],
			self::PAGE_SLUG,
			'gg_general_invoices'
		);

		// --- Accounts ---------------------------------------------------------------

		add_settings_section(
			'gg_general_accounts',
			esc_html__( 'Accounts', 'gather-grove-booking' ),
			'__return_false',
			self::PAGE_SLUG
		);

		add_settings_field(
			'email_verification_enabled',
			esc_html__( 'Email Verification', 'gather-grove-booking' ),
			[ $this, 'render_email_verification_enabled_field' ],
			self::PAGE_SLUG,
			'gg_general_accounts'
		);

		// --- Demo Mode --------------------------------------------------------------

		add_settings_section(
			'gg_general_demo',
			esc_html__( 'Demo Mode', 'gather-grove-booking' ),
			[ $this, 'render_demo_intro' ],
			self::PAGE_SLUG
		);

		add_settings_field(
			'demo_mode',
			esc_html__( 'Demo Mode', 'gather-grove-booking' ),
			[ $this, 'render_demo_mode_field' ],
			self::PAGE_SLUG,
			'gg_general_demo'
		);

		add_settings_field(
			'demo_nightly_cleanup',
			esc_html__( 'Nightly Cleanup', 'gather-grove-booking' ),
			[ $this, 'render_demo_nightly_cleanup_field' ],
			self::PAGE_SLUG,
			'gg_general_demo'
		);

		// --- Danger Zone ------------------------------------------------------------

		add_settings_section(
			'gg_general_danger',
			esc_html__( 'Danger Zone', 'gather-grove-booking' ),
			[ $this, 'render_danger_zone_intro' ],
			self::PAGE_SLUG
		);

		add_settings_field(
			'delete_data_on_uninstall',
			esc_html__( 'Delete data on uninstall', 'gather-grove-booking' ),
			[ $this, 'render_delete_data_on_uninstall_field' ],
			self::PAGE_SLUG,
			'gg_general_danger'
		);

		add_settings_field(
			'factory_reset_action',
			esc_html__( 'Factory Reset', 'gather-grove-booking' ),
			[ $this, 'render_factory_reset_field' ],
			self::PAGE_SLUG,
			'gg_general_danger'
		);
	}

	// ---------------------------------------------------------------------------
	// Field renderers
	// ---------------------------------------------------------------------------

	/**
	 * Studio section intro — points to where studio name + logo are set:
	 * core's Gather Grove → Settings → Brand since ADR 0016 (Booking's own
	 * Brand tab before that). Avoids the "where did the studio name field
	 * go?" confusion when looking in General.
	 */
	public function render_studio_section_intro(): void {
		$branding_url = BrandTab::core_brand_url();
		printf(
			'<p class="description" style="max-width:680px;">%s <a href="%s">%s</a></p>',
			esc_html__( 'Your studio name and logo live in Gather Grove → Settings → Brand.', 'gather-grove-booking' ),
			esc_url( $branding_url ),
			esc_html__( 'Open Brand settings →', 'gather-grove-booking' )
		);
	}

	/**
	 * Intro text for the Custom Labels section. Spells out the reach
	 * contract from rule 124 so studios know which surfaces pick up
	 * their override and which intentionally don't.
	 */
	public function render_labels_section_intro(): void {
		echo '<p style="max-width:680px;">';
		echo esc_html__( 'Override the default "Class" and "Instructor" wording with your studio\'s language (Gathering, Session, Workshop, Facilitator, Teacher, Coach, etc.). Leave blank to keep the defaults.', 'gather-grove-booking' );
		echo '</p>';

		$this->render_labels_wording_note();

		echo '<div style="max-width:680px;background:#f6f7f7;border:1px solid #c3c4c7;border-radius:4px;padding:10px 14px;margin:8px 0 4px;">';
		echo '<p style="margin:0 0 4px;"><strong>' . esc_html__( 'Where these labels apply', 'gather-grove-booking' ) . '</strong></p>';
		echo '<ul style="margin:0 0 8px 18px;list-style:disc;">';
		echo '<li>' . esc_html__( 'Gather Grove admin submenu labels (e.g. "Classes" → "Gatherings")', 'gather-grove-booking' ) . '</li>';
		echo '<li>' . esc_html__( 'Frontend widget output (empty-state messages, section headings, default copy)', 'gather-grove-booking' ) . '</li>';
		echo '<li>' . esc_html__( 'Email copy — confirmations, reminders and automated emails', 'gather-grove-booking' ) . '</li>';
		echo '</ul>';

		echo '<p style="margin:6px 0 4px;"><strong>' . esc_html__( 'Where they intentionally don\'t', 'gather-grove-booking' ) . '</strong></p>';
		echo '<ul style="margin:0 0 0 18px;list-style:disc;">';
		echo '<li>' . esc_html__( 'Elementor widget control labels in the editor (e.g. "Show Class Image" stays "Show Class Image" — Elementor caches widget definitions; renaming mid-build risks orphaning saved layouts)', 'gather-grove-booking' ) . '</li>';
		echo '<li>' . esc_html__( 'Dynamic-tag picker titles (same caching concern)', 'gather-grove-booking' ) . '</li>';
		echo '<li>' . esc_html__( 'Admin table column headers + post-type registration labels (dev-facing; changing these trips other WP internals)', 'gather-grove-booking' ) . '</li>';
		echo '</ul>';
		echo '</div>';

		echo '<p class="description" style="max-width:680px;">';
		echo esc_html__( 'Per-Class-Type and per-instructor labels (so your Yoga classes can stay "Class" while your Sound Bath classes show as "Gathering") are set on each Class Type and instructor, and win over these for that class or person.', 'gather-grove-booking' );
		echo '</p>';
	}

	/**
	 * One line tying this section to core's Wording screen: these labels
	 * are what every Gather Grove plugin reads for class / instructor /
	 * appointment (via the shared vocabulary), and a word set on the Wording
	 * screen takes precedence (LabelHelper::register_vocabulary()).
	 */
	private function render_labels_wording_note(): void {
		$page = '\GatherGrove\Core\Vocabulary\WordingPage';
		if ( ! class_exists( $page ) || ! class_exists( '\GatherGrove\Core\Vocabulary\Vocabulary' ) ) {
			return;
		}

		echo '<p class="description" style="max-width:680px;">';
		echo wp_kses(
			sprintf(
				/* translators: %s: URL of the Wording screen. */
				__( 'These labels are shared with every Gather Grove plugin and appear in grey on the <a href="%s">Wording</a> screen. A word typed there takes precedence over the one here.', 'gather-grove-booking' ),
				esc_url( $page::url() )
			),
			[ 'a' => [ 'href' => [] ] ]
		);
		echo '</p>';
	}

	/**
	 * Under a Custom Labels field: says so when the Wording screen is
	 * overriding it, so a studio never edits a value that has no effect
	 * without being told.
	 *
	 * @param string $term 'class', 'instructor' or 'service'.
	 * @param string $form 'singular' or 'plural'.
	 */
	private function render_wording_override_note( string $term, string $form ): void {
		$override = LabelHelper::wording_override( $term, $form );
		if ( '' === $override ) {
			return;
		}

		$page = '\GatherGrove\Core\Vocabulary\WordingPage';
		$url  = class_exists( $page ) ? $page::url() : '';

		echo '<p class="description"><strong>';
		echo wp_kses(
			sprintf(
				/* translators: 1: the word set on the Wording screen, 2: URL of the Wording screen. */
				__( 'In use: “%1$s”, set on the <a href="%2$s">Wording</a> screen. Clear it there to use this field.', 'gather-grove-booking' ),
				esc_html( $override ),
				esc_url( $url )
			),
			[ 'a' => [ 'href' => [] ] ]
		);
		echo '</strong></p>';
	}

	/**
	 * Custom label: Class (singular).
	 */
	public function render_label_class_singular_field(): void {
		$options = $this->get_options();
		$value   = sanitize_text_field( $options['label_class_singular'] ?? '' );

		printf(
			'<input type="text" id="gg_label_class_singular" name="%s" value="%s" class="regular-text" placeholder="%s" />',
			esc_attr( self::OPTION_NAME . '[label_class_singular]' ),
			esc_attr( $value ),
			esc_attr__( 'Class', 'gather-grove-booking' )
		);

		echo '<p class="description">' . esc_html__( 'How a single offering is named (e.g. Class, Gathering, Session, Workshop, Event).', 'gather-grove-booking' ) . '</p>';

		$this->render_wording_override_note( 'class', 'singular' );
	}

	/**
	 * Custom label: Classes (plural).
	 */
	public function render_label_class_plural_field(): void {
		$options = $this->get_options();
		$value   = sanitize_text_field( $options['label_class_plural'] ?? '' );

		printf(
			'<input type="text" id="gg_label_class_plural" name="%s" value="%s" class="regular-text" placeholder="%s" />',
			esc_attr( self::OPTION_NAME . '[label_class_plural]' ),
			esc_attr( $value ),
			esc_attr__( 'Classes', 'gather-grove-booking' )
		);

		echo '<p class="description">' . esc_html__( 'The plural form (e.g. Classes, Gatherings, Sessions, Workshops, Events).', 'gather-grove-booking' ) . '</p>';

		$this->render_wording_override_note( 'class', 'plural' );
	}

	/**
	 * Custom label: Instructor (singular).
	 */
	public function render_label_instructor_singular_field(): void {
		$options = $this->get_options();
		$value   = sanitize_text_field( $options['label_instructor_singular'] ?? '' );

		printf(
			'<input type="text" id="gg_label_instructor_singular" name="%s" value="%s" class="regular-text" placeholder="%s" />',
			esc_attr( self::OPTION_NAME . '[label_instructor_singular]' ),
			esc_attr( $value ),
			esc_attr__( 'Instructor', 'gather-grove-booking' )
		);

		echo '<p class="description">' . esc_html__( 'How a single person leading offerings is named (e.g. Instructor, Facilitator, Teacher, Coach, Guide).', 'gather-grove-booking' ) . '</p>';

		$this->render_wording_override_note( 'instructor', 'singular' );
	}

	/**
	 * Custom label: Instructors (plural).
	 */
	public function render_label_instructor_plural_field(): void {
		$options = $this->get_options();
		$value   = sanitize_text_field( $options['label_instructor_plural'] ?? '' );

		printf(
			'<input type="text" id="gg_label_instructor_plural" name="%s" value="%s" class="regular-text" placeholder="%s" />',
			esc_attr( self::OPTION_NAME . '[label_instructor_plural]' ),
			esc_attr( $value ),
			esc_attr__( 'Instructors', 'gather-grove-booking' )
		);

		echo '<p class="description">' . esc_html__( 'The plural form (e.g. Instructors, Facilitators, Teachers, Coaches, Guides).', 'gather-grove-booking' ) . '</p>';

		$this->render_wording_override_note( 'instructor', 'plural' );
	}

	/**
	 * Custom label: Appointment (singular). Appointments arc Stage 3.F.
	 */
	public function render_label_service_singular_field(): void {
		$options = $this->get_options();
		$value   = sanitize_text_field( $options['label_service_singular'] ?? '' );

		printf(
			'<input type="text" id="gg_label_service_singular" name="%s" value="%s" class="regular-text" placeholder="%s" />',
			esc_attr( self::OPTION_NAME . '[label_service_singular]' ),
			esc_attr( $value ),
			esc_attr__( 'Appointment', 'gather-grove-booking' )
		);

		echo '<p class="description">' . esc_html__( 'How you refer to a single appointment / reservation / service (e.g. Appointment, Reservation, Session, Booking, Visit).', 'gather-grove-booking' ) . '</p>';

		$this->render_wording_override_note( 'service', 'singular' );
	}

	/**
	 * Custom label: Appointments (plural). Appointments arc Stage 3.F.
	 */
	public function render_label_service_plural_field(): void {
		$options = $this->get_options();
		$value   = sanitize_text_field( $options['label_service_plural'] ?? '' );

		printf(
			'<input type="text" id="gg_label_service_plural" name="%s" value="%s" class="regular-text" placeholder="%s" />',
			esc_attr( self::OPTION_NAME . '[label_service_plural]' ),
			esc_attr( $value ),
			esc_attr__( 'Appointments', 'gather-grove-booking' )
		);

		echo '<p class="description">' . esc_html__( 'The plural form (e.g. Appointments, Reservations, Sessions, Bookings, Visits).', 'gather-grove-booking' ) . '</p>';

		$this->render_wording_override_note( 'service', 'plural' );
	}

	/**
	 * Currency select field.
	 */
	public function render_currency_field(): void {
		$options = $this->get_options();

		$currencies = [
			'USD' => 'USD — US Dollar',
			'EUR' => 'EUR — Euro',
			'GBP' => 'GBP — British Pound',
			'CAD' => 'CAD — Canadian Dollar',
			'AUD' => 'AUD — Australian Dollar',
		];

		// Prefill default: WooCommerce currency when the GG setting has
		// never been saved AND WC is active AND its currency is one we
		// support. Once the studio saves the setting, the GG value is
		// the source of truth — no runtime WC dependency. This is a
		// settings-render-time peek only, not a live read on every page.
		if ( ! isset( $options['currency'] ) || '' === $options['currency'] ) {
			$default_currency = 'USD';
			if ( function_exists( 'get_woocommerce_currency' ) ) {
				$wc_currency = strtoupper( (string) get_woocommerce_currency() );
				if ( isset( $currencies[ $wc_currency ] ) ) {
					$default_currency = $wc_currency;
				}
			}
			$selected = $default_currency;
		} else {
			$selected = sanitize_text_field( $options['currency'] );
		}

		echo '<select id="gg_currency" name="' . esc_attr( self::OPTION_NAME . '[currency]' ) . '">';
		foreach ( $currencies as $code => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $code ),
				selected( $selected, $code, false ),
				esc_html( $label )
			);
		}
		echo '</select>';

		echo '<p class="description">' . esc_html__( 'Used for all prices shown on the frontend, in emails, and on invoices. Must match the currency configured in your Stripe account.', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * Timezone select field — uses WordPress's built-in timezone list.
	 */
	public function render_timezone_field(): void {
		$wp_tz           = wp_timezone_string();
		$wp_settings_url = admin_url( 'options-general.php' );

		echo '<p style="margin:0 0 4px;">';
		echo '<code style="font-size:13px;padding:4px 8px;background:#f3f4f6;">' . esc_html( $wp_tz ) . '</code>';
		echo '</p>';

		echo '<p class="description">'
			. sprintf(
				wp_kses(
					/* translators: %s: link to WordPress General Settings */
					__( 'Inherited from your <a href="%s">WordPress Site Timezone</a> (Settings &rarr; General &rarr; Timezone). All session times, bookings, transactions, and emails are displayed in this timezone. To change it, update the Site Timezone — Gather Grove will follow automatically.', 'gather-grove-booking' ),
					[ 'a' => [ 'href' => [] ] ]
				),
				esc_url( $wp_settings_url )
			)
			. '</p>';
	}

	/**
	 * Date format text field.
	 */
	public function render_date_format_field(): void {
		$options = $this->get_options();
		$value   = sanitize_text_field( (string) ( $options['date_format'] ?? '' ) );
		$wp      = (string) get_option( 'date_format', 'F j, Y' );

		printf(
			'<input type="text" id="gg_date_format" name="%s" value="%s" placeholder="%s" class="small-text" />',
			esc_attr( self::OPTION_NAME . '[date_format]' ),
			esc_attr( $value ),
			esc_attr( $wp )
		);

		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: 1: WordPress's date format (e.g. "F j, Y"), 2: today's date in that format */
				__( 'PHP date() format string. Leave blank to use your WordPress date format (%1$s = %2$s).', 'gather-grove-booking' ),
				$wp,
				wp_date( $wp )
			)
		) . '</p>';
	}

	/**
	 * Time format text field.
	 */
	public function render_time_format_field(): void {
		$options = $this->get_options();
		$value   = sanitize_text_field( (string) ( $options['time_format'] ?? '' ) );
		$wp      = (string) get_option( 'time_format', 'g:i a' );

		printf(
			'<input type="text" id="gg_time_format" name="%s" value="%s" placeholder="%s" class="small-text" />',
			esc_attr( self::OPTION_NAME . '[time_format]' ),
			esc_attr( $value ),
			esc_attr( $wp )
		);

		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: 1: WordPress's time format (e.g. "g:i a"), 2: the current time in that format */
				__( 'PHP date() format string. Leave blank to use your WordPress time format (%1$s = %2$s).', 'gather-grove-booking' ),
				$wp,
				wp_date( $wp )
			)
		) . '</p>';
	}

	/**
	 * Duration Display select — how class and service lengths read everywhere
	 * (calendar popover, schedule, class cards, the Class: Duration tag, the
	 * appointment booker). See Utilities\DurationFormatter.
	 */
	public function render_duration_display_field(): void {
		$options = $this->get_options();
		$value   = (string) ( $options['duration_display'] ?? DurationFormatter::MODE_AUTO );
		$choices = [
			DurationFormatter::MODE_AUTO    => __( 'Hours and minutes — 45 min, 1 hr 30 min, 7 hr', 'gather-grove-booking' ),
			DurationFormatter::MODE_MINUTES => __( 'Minutes only — 45 min, 90 min, 420 min', 'gather-grove-booking' ),
		];

		printf( '<select id="gg_duration_display" name="%s">', esc_attr( self::OPTION_NAME . '[duration_display]' ) );
		foreach ( $choices as $key => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $key ),
				selected( $value, $key, false ),
				esc_html( $label )
			);
		}
		echo '</select>';

		echo '<p class="description">' . esc_html__( 'How class and appointment lengths are shown to your clients. A Class: Duration tag with its own Format set keeps that format.', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * My Account Page URL field.
	 */
	public function render_my_account_page_url_field(): void {
		$options = $this->get_options();
		$value   = esc_url( $options['my_account_page_url'] ?? '' );

		printf(
			'<input type="url" id="gg_my_account_page_url" name="%s" value="%s" class="gg-booking-setting-input gg-booking-setting-input--url" placeholder="https://" />',
			esc_attr( self::OPTION_NAME . '[my_account_page_url]' ),
			esc_attr( $value )
		);

		echo '<p class="description">' . esc_html__( 'The page containing the Client Dashboard widget. Used for membership management links.', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * Schedule Page URL field.
	 */
	public function render_schedule_page_url_field(): void {
		$options = $this->get_options();
		$value   = esc_url( $options['schedule_page_url'] ?? '' );

		printf(
			'<input type="url" id="gg_schedule_page_url" name="%s" value="%s" class="gg-booking-setting-input gg-booking-setting-input--url" placeholder="https://" />',
			esc_attr( self::OPTION_NAME . '[schedule_page_url]' ),
			esc_attr( $value )
		);

		echo '<p class="description">' . esc_html__( 'URL of the page containing the Schedule widget. Used by Class Card widgets and "View Schedule" links throughout the plugin.', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * Booking Page URL field.
	 */
	public function render_booking_page_url_field(): void {
		$options = $this->get_options();
		$value   = esc_url( $options['booking_page_url'] ?? '' );

		printf(
			'<input type="url" id="gg_booking_page_url" name="%s" value="%s" class="gg-booking-setting-input gg-booking-setting-input--url" placeholder="https://" />',
			esc_attr( self::OPTION_NAME . '[booking_page_url]' ),
			esc_attr( $value )
		);

		echo '<p class="description">' . esc_html__( 'URL of the page containing the Booking Form widget. Used by Schedule, Class Card, and Book Now Button widgets to generate "Book Now" links.', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * Login Page URL field.
	 */
	public function render_login_page_url_field(): void {
		$options = $this->get_options();
		$value   = esc_url( $options['login_page_url'] ?? '' );

		printf(
			'<input type="url" id="gg_login_page_url" name="%s" value="%s" class="gg-booking-setting-input gg-booking-setting-input--url" placeholder="https://" />',
			esc_attr( self::OPTION_NAME . '[login_page_url]' ),
			esc_attr( $value )
		);

		echo '<p class="description">' . esc_html__( 'Create a page with the Gather Grove Login widget (or Elementor Pro\'s Login widget). For client self-registration, WordPress Settings → General → "Anyone can register" must also be checked.', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * Registration Page URL field. Optional companion to the Login Page — a
	 * page hosting the Gather Grove Login widget with "Enable Sign-Up" on and
	 * Default View set to Register. Visitors can switch back to Log In in place,
	 * so this is a convenience entry point, not a separate flow. The starter-page
	 * importer creates this page and fills the URL automatically.
	 */
	public function render_register_page_url_field(): void {
		$options = $this->get_options();
		$value   = esc_url( $options['register_page_url'] ?? '' );

		printf(
			'<input type="url" id="gg_register_page_url" name="%s" value="%s" class="gg-booking-setting-input gg-booking-setting-input--url" placeholder="https://" />',
			esc_attr( self::OPTION_NAME . '[register_page_url]' ),
			esc_attr( $value )
		);

		echo '<p class="description">' . esc_html__( 'Optional. A dedicated sign-up page (the Login widget set to its Register view). Used as the no-JavaScript fallback target for the in-place "Sign up" switch. Requires WordPress Settings → General → "Anyone can register".', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * Password Reset Page URL field. When set, plugin-generated lostpassword
	 * links (and any add_filter('lostpassword_url') consumers) route here
	 * instead of WordPress's default /wp-login.php?action=lostpassword.
	 */
	public function render_password_reset_page_url_field(): void {
		$options = $this->get_options();
		$value   = esc_url( $options['password_reset_page_url'] ?? '' );

		printf(
			'<input type="url" id="gg_password_reset_page_url" name="%s" value="%s" class="gg-booking-setting-input gg-booking-setting-input--url" placeholder="https://" />',
			esc_attr( self::OPTION_NAME . '[password_reset_page_url]' ),
			esc_attr( $value )
		);

		echo '<p class="description">' . esc_html__( 'URL of the page that hosts your password-reset flow. When set, the "Forgot Password?" links on the Login widget and any plugin-generated password-reset emails route here instead of the WordPress default. Leave blank to use WordPress\'s built-in /wp-login.php?action=lostpassword page.', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * Magic-Link Sign-In policy select (ADR 0013). Server truth — the Login
	 * widget's "Sign-in method" control only presents what this allows.
	 */
	public function render_magic_login_field(): void {
		$options = $this->get_options();
		$value   = (string) ( $options['magic_login'] ?? 'members' );
		if ( ! in_array( $value, [ 'members', 'anyone', 'off' ], true ) ) {
			$value = 'members';
		}

		echo '<select id="gg_magic_login" name="' . esc_attr( self::OPTION_NAME . '[magic_login]' ) . '">';
		echo '<option value="members"' . selected( $value, 'members', false ) . '>' . esc_html__( 'Existing members only', 'gather-grove-booking' ) . '</option>';
		echo '<option value="anyone"' . selected( $value, 'anyone', false ) . '>' . esc_html__( 'Anyone (creates an account when the link is clicked)', 'gather-grove-booking' ) . '</option>';
		echo '<option value="off"' . selected( $value, 'off', false ) . '>' . esc_html__( 'Off', 'gather-grove-booking' ) . '</option>';
		echo '</select>';

		echo '<p class="description">' . esc_html__( 'Passwordless sign-in: members enter their email and receive a one-click link — no password to remember. "Existing members only" behaves like the password-reset flow (unknown emails are quietly ignored). "Anyone" is an open-registration policy: an unknown email gets a link too, and the account is created only when it\'s clicked. The link works once, within 24 hours. Show it to visitors via the Login widget\'s "Sign-in method" control.', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * Members-only site mode (rule 249): who can see the site, and the pages
	 * that stay open to everyone.
	 */
	public function render_site_access_field(): void {
		$options = $this->get_options();
		$value   = \GatherGrove\Booking\Frontend\MembersOnlySite::MEMBERS === ( $options['site_access'] ?? '' )
			? \GatherGrove\Booking\Frontend\MembersOnlySite::MEMBERS
			: \GatherGrove\Booking\Frontend\MembersOnlySite::EVERYONE;

		echo '<select id="gg_site_access" name="' . esc_attr( self::OPTION_NAME . '[site_access]' ) . '">';
		echo '<option value="everyone"' . selected( $value, 'everyone', false ) . '>' . esc_html__( 'Everyone', 'gather-grove-booking' ) . '</option>';
		echo '<option value="members"' . selected( $value, 'members', false ) . '>' . esc_html__( 'Signed-in people only', 'gather-grove-booking' ) . '</option>';
		echo '</select>';

		echo '<p class="description">' . esc_html__( 'With "Signed-in people only", anyone who is not signed in is sent to your Login Page (above), or the WordPress login when none is set, and comes back to the page they wanted after signing in. Always open: the Login, Registration and Password Reset pages above, your privacy policy page, and links from emails (unsubscribe, invoices, manage-my-booking links, waitlist offers, invites). Admins and staff are not affected once signed in.', 'gather-grove-booking' ) . '</p>';

		printf(
			'<p><label for="gg_site_access_open_pages"><strong>%s</strong></label></p><textarea id="gg_site_access_open_pages" name="%s" rows="4" class="large-text code" placeholder="%s">%s</textarea>',
			esc_html__( 'Pages anyone can see', 'gather-grove-booking' ),
			esc_attr( self::OPTION_NAME . '[site_access_open_pages]' ),
			esc_attr( home_url( '/contact/' ) ),
			esc_textarea( (string) ( $options['site_access_open_pages'] ?? '' ) )
		);
		echo '<p class="description">' . esc_html__( 'One page link per line, for pages a visitor should see before signing in (a home page, prices, contact). Only used with "Signed-in people only". Put "/" on a line to keep the home page open.', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * Instructor Dashboard Page URL field.
	 */
	public function render_instructor_dashboard_page_url_field(): void {
		$options = $this->get_options();
		$value   = esc_url( $options['instructor_dashboard_page_url'] ?? '' );

		printf(
			'<input type="url" id="gg_instructor_dashboard_page_url" name="%s" value="%s" class="gg-booking-setting-input gg-booking-setting-input--url" placeholder="https://" />',
			esc_attr( self::OPTION_NAME . '[instructor_dashboard_page_url]' ),
			esc_attr( $value )
		);

		echo '<p class="description">' . esc_html__( 'URL of the page with the Instructor Dashboard widget. Used to route instructors to their dashboard after login, and as the destination for the Log In button on the Instructor Dashboard widget when viewed by a guest. Leave blank to fall back to the My Account page.', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * Front Desk Page URL field (rule 199).
	 */
	public function render_front_desk_page_url_field(): void {
		$options = $this->get_options();
		$value   = esc_url( $options['front_desk_page_url'] ?? '' );

		printf(
			'<input type="url" id="gg_front_desk_page_url" name="%s" value="%s" class="gg-booking-setting-input gg-booking-setting-input--url" placeholder="https://" />',
			esc_attr( self::OPTION_NAME . '[front_desk_page_url]' ),
			esc_attr( $value )
		);

		echo '<p class="description">' . esc_html__( 'URL of the page with the Front Desk widget or [gather_grove_front_desk] shortcode. People with the Front Desk role land here after logging in. Filled in for you the first time a published Front Desk page is opened.', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * Front Desk default view (front-desk-spec §7 Phase 3): the week calendar
	 * or today's classes as a list. Each staff member's own last choice wins on
	 * their device; phones open on Today unless someone chose otherwise there.
	 */
	public function render_front_desk_default_view_field(): void {
		$options = $this->get_options();
		$value   = (string) ( $options['front_desk_default_view'] ?? 'week' );
		$choices = [
			'week'  => __( 'Week — the calendar', 'gather-grove-booking' ),
			'today' => __( 'Today — today’s classes as a list', 'gather-grove-booking' ),
		];

		printf( '<select id="gg_front_desk_default_view" name="%s">', esc_attr( self::OPTION_NAME . '[front_desk_default_view]' ) );
		foreach ( $choices as $key => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $key ),
				selected( $value, $key, false ),
				esc_html( $label )
			);
		}
		echo '</select>';

		echo '<p class="description">' . esc_html__( 'What Front Desk shows first. Staff can switch at any time, and their device remembers their choice. Phones open on Today.', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * Memberships Page URL field.
	 */
	public function render_memberships_page_url_field(): void {
		$options = $this->get_options();
		$value   = esc_url( $options['memberships_page_url'] ?? '' );

		printf(
			'<input type="url" id="gg_memberships_page_url" name="%s" value="%s" class="gg-booking-setting-input gg-booking-setting-input--url" placeholder="https://" />',
			esc_attr( self::OPTION_NAME . '[memberships_page_url]' ),
			esc_attr( $value )
		);

		echo '<p class="description">' . esc_html__( 'URL of the page where members can browse and purchase memberships (usually a page with the Package Shop widget). Used by the membership-required gate on restricted classes. Leave blank to hide the "View Memberships" button.', 'gather-grove-booking' ) . '</p>';
	}

	public function render_services_page_url_field(): void {
		$options = $this->get_options();
		$value   = esc_url( $options['services_page_url'] ?? '' );

		printf(
			'<input type="url" id="gg_services_page_url" name="%s" value="%s" class="gg-booking-setting-input gg-booking-setting-input--url" placeholder="https://" />',
			esc_attr( self::OPTION_NAME . '[services_page_url]' ),
			esc_attr( $value )
		);

		echo '<p class="description">' . esc_html__( 'URL of the page where visitors browse and book your appointment services (a page with the Services Showcase widget). The starter-page importer creates this at /appointments/. Leave blank if you don\'t offer appointment booking.', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * Cancellation policy textarea.
	 */
	public function render_cancellation_policy_field(): void {
		$options = $this->get_options();
		$value   = $options['cancellation_policy'] ?? '';

		printf(
			'<textarea id="gg_cancellation_policy" name="%s" rows="4" class="gg-booking-setting-input">%s</textarea>',
			esc_attr( self::OPTION_NAME . '[cancellation_policy]' ),
			esc_textarea( $value )
		);
		echo '<p class="description">' . esc_html__( 'Shown on the booking form below the submit button. HTML allowed.', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * T&C type select field.
	 */
	public function render_tnc_type_field(): void {
		$options  = $this->get_options();
		$selected = sanitize_key( $options['tnc_type'] ?? 'none' );

		$types = [
			'none' => __( 'Disabled', 'gather-grove-booking' ),
			'text' => __( 'Inline Text (modal)', 'gather-grove-booking' ),
			'url'  => __( 'Link to Page', 'gather-grove-booking' ),
		];

		echo '<select id="gg_tnc_type" name="' . esc_attr( self::OPTION_NAME . '[tnc_type]' ) . '">';
		foreach ( $types as $val => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $val ),
				selected( $selected, $val, false ),
				esc_html( $label )
			);
		}
		echo '</select>';

		echo '<p class="description">' . esc_html__( 'Controls the Terms & Conditions checkbox on the booking form. "Disabled" hides it entirely; "Inline Text" shows your T&C in a popup modal; "Link to Page" links out to your T&C page.', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * T&C checkbox label field.
	 */
	public function render_tnc_label_field(): void {
		$options = $this->get_options();
		$value   = $options['tnc_label'] ?? __( 'I agree to the Terms & Conditions', 'gather-grove-booking' );

		printf(
			'<input type="text" id="gg_tnc_label" name="%s" value="%s" class="regular-text" />',
			esc_attr( self::OPTION_NAME . '[tnc_label]' ),
			esc_attr( $value )
		);

		echo '<p class="description">' . esc_html__( 'The label shown next to the T&C checkbox on the booking form.', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * T&C required checkbox.
	 */
	public function render_tnc_required_field(): void {
		$options = $this->get_options();
		$checked = ! empty( $options['tnc_required'] );

		printf(
			'<label><input type="checkbox" name="%s" value="1"%s /> %s</label>',
			esc_attr( self::OPTION_NAME . '[tnc_required]' ),
			checked( $checked, true, false ),
			esc_html__( 'Require clients to accept before booking', 'gather-grove-booking' )
		);

		echo '<p class="description">' . esc_html__( 'When enabled, the checkbox must be ticked before the booking form will submit.', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * T&C inline text textarea.
	 */
	public function render_tnc_text_field(): void {
		$options = $this->get_options();
		$value   = $options['tnc_text'] ?? '';

		printf(
			'<textarea id="gg_tnc_text" name="%s" rows="6" class="gg-booking-setting-input">%s</textarea>',
			esc_attr( self::OPTION_NAME . '[tnc_text]' ),
			esc_textarea( $value )
		);
		echo '<p class="description">' . esc_html__( 'Shown in a modal popup when T&C type is "Inline Text".', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * T&C URL field.
	 */
	/**
	 * Page picker for the schedule page — the fallback the automation senders
	 * and the Site Schedule URL tag use when no Schedule Page URL is set.
	 */
	public function render_schedule_page_id_field(): void {
		$this->render_page_dropdown( 'schedule_page_id', __( 'Fallback for automation emails and the Site Schedule URL tag when no Schedule Page URL is set above.', 'gather-grove-booking' ) );
	}

	/**
	 * Page picker for the memberships/packages page (Site Memberships URL tag fallback).
	 */
	public function render_packages_page_id_field(): void {
		$this->render_page_dropdown( 'packages_page_id', __( 'Fallback for the Site Memberships URL tag when no Memberships Page URL is set.', 'gather-grove-booking' ) );
	}

	/**
	 * Where the review-request automation sends happy clients.
	 */
	public function render_google_review_url_field(): void {
		$options = $this->get_options();
		$value   = esc_url( $options['google_review_url'] ?? '' );

		printf(
			'<input type="url" id="gg_google_review_url" name="%s" value="%s" class="gg-booking-setting-input gg-booking-setting-input--url" placeholder="https://g.page/r/…/review" />',
			esc_attr( self::OPTION_NAME . '[google_review_url]' ),
			esc_attr( $value )
		);
		echo '<p class="description">' . esc_html__( 'The link the review-request automation sends. Leave empty to send members to your site instead.', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * Shared page-picker renderer for the *_page_id settings.
	 */
	private function render_page_dropdown( string $key, string $description ): void {
		$options = $this->get_options();
		wp_dropdown_pages( [
			'name'              => esc_attr( self::OPTION_NAME . '[' . $key . ']' ),
			'id'                => esc_attr( 'gg_' . $key ),
			'selected'          => absint( $options[ $key ] ?? 0 ),
			'show_option_none'  => esc_html__( '— None —', 'gather-grove-booking' ),
			'option_none_value' => '0',
		] );
		echo '<p class="description">' . esc_html( $description ) . '</p>';
	}

	public function render_tnc_url_field(): void {
		$options = $this->get_options();
		$value   = esc_url( $options['tnc_url'] ?? '' );

		printf(
			'<input type="url" id="gg_tnc_url" name="%s" value="%s" class="gg-booking-setting-input gg-booking-setting-input--url" placeholder="https://" />',
			esc_attr( self::OPTION_NAME . '[tnc_url]' ),
			esc_attr( $value )
		);
		echo '<p class="description">' . esc_html__( 'Link to your Terms & Conditions page when T&C type is "Link to Page".', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * Normalises the studio-wide waiver setting to a list of post ids.
	 *
	 * Accepts the legacy scalar as well as the list, because the setting shipped
	 * as a single id and an upgraded site keeps that value until this field is
	 * next saved. `0` — the old "— None —" sentinel — filters out rather than
	 * becoming a waiver id nobody has.
	 *
	 * @param mixed $input
	 * @return int[]
	 */
	private static function sanitize_studio_waiver_ids( $input ): array {
		$ids = array_map( 'absint', is_array( $input ) ? $input : [ $input ] );

		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * Studio-wide waiver field — the waivers everyone must sign.
	 */
	public function render_studio_waiver_field(): void {
		// Reads through the shared resolver so this screen and the booking gate
		// agree, and so a site still storing the legacy single id renders
		// correctly without a migration.
		$selected = \GatherGrove\Booking\Services\WaiverService::studio_waiver_ids();

		$waivers = get_posts( [
			'post_type'      => 'ggrove_waiver',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
			'meta_query'     => [
				[
					'key'     => 'gg_waiver_active',
					'value'   => '1',
					'compare' => '=',
				],
			],
		] );

		if ( empty( $waivers ) ) {
			echo '<p class="description">' . esc_html__( 'No active waivers yet. Add one under Booking → Waivers.', 'gather-grove-booking' ) . '</p>';
			return;
		}

		// Checkboxes rather than a multi-select: a studio names one or two of
		// these, and a multi-select that silently clears an unseen selection on
		// a mis-click is a poor control for something that gates every booking.
		echo '<fieldset>';
		foreach ( $waivers as $waiver ) {
			printf(
				'<label style="display:block;margin-bottom:4px"><input type="checkbox" name="%1$s[]" value="%2$s"%3$s /> %4$s</label>',
				esc_attr( self::OPTION_NAME . '[studio_waiver_id]' ),
				esc_attr( (string) $waiver->ID ),
				checked( in_array( (int) $waiver->ID, $selected, true ), true, false ),
				esc_html( $waiver->post_title )
			);
		}
		echo '</fieldset>';
		echo '<p class="description">' . esc_html__( 'Everyone must sign these before booking anything, whatever they book. Tick more than one when a studio asks for several — a liability waiver and a photo-permission consent, say. Waivers attached to a particular class are set on that class instead.', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * Automatic waiver reminders (1.188.0) — on/off plus how far ahead.
	 *
	 * The hidden `0` before the checkbox is load-bearing: an unticked box
	 * submits nothing, and sanitize_options() treats an ABSENT key as "not on
	 * this form" (a programmatic save of other keys) and keeps the stored
	 * value — so without the hidden field the box could never be turned off.
	 */
	public function render_waiver_auto_reminders_field(): void {
		$enabled = '1' === (string) SettingsManager::get( 'general.waiver_auto_reminders', '1' );
		$days    = (int) SettingsManager::get( 'general.waiver_reminder_days_ahead', 7 );

		printf(
			'<input type="hidden" name="%1$s" value="0" /><label><input type="checkbox" id="gg_waiver_auto_reminders" name="%1$s" value="1"%2$s /> %3$s</label>',
			esc_attr( self::OPTION_NAME . '[waiver_auto_reminders]' ),
			checked( $enabled, true, false ),
			esc_html__( 'Email a signing link to people booked without a signed waiver', 'gather-grove-booking' )
		);

		echo '<p style="margin-top:8px"><label for="gg_waiver_reminder_days_ahead">'
			. esc_html__( 'Look ahead', 'gather-grove-booking' ) . ' '
			. sprintf(
				'<input type="number" id="gg_waiver_reminder_days_ahead" name="%s" value="%d" min="1" max="60" step="1" class="small-text" />',
				esc_attr( self::OPTION_NAME . '[waiver_reminder_days_ahead]' ),
				(int) $days
			)
			. ' ' . esc_html__( 'days', 'gather-grove-booking' )
			. '</label></p>';

		echo '<p class="description">' . esc_html__( 'Once a day, anyone with a confirmed booking in the next few days who has not signed a required waiver — including people booked by staff, walk-ins, gifted seats, and everyone asked to re-sign after you revise a waiver — is emailed a link to sign. At most two reminders per person per waiver version, at least three days apart. People with no email address are listed on the Waivers screen to collect in person.', 'gather-grove-booking' ) . '</p>';
	}

	// ---------------------------------------------------------------------------
	// Sanitization
	// ---------------------------------------------------------------------------

	/**
	 * Sanitizes the general options array before it is persisted.
	 *
	 * @param mixed $input  Raw $_POST value for the option.
	 *
	 * @return array<string, mixed>
	 */
	public function sanitize_options( mixed $input ): array {
		if ( ! is_array( $input ) ) {
			return [];
		}

		$allowed_currencies = [ 'USD', 'EUR', 'GBP', 'CAD', 'AUD' ];
		$currency           = sanitize_text_field( $input['currency'] ?? 'USD' );

		$allowed_tnc_types = [ 'none', 'text', 'url' ];
		$tnc_type          = sanitize_key( $input['tnc_type'] ?? 'none' );

		// Demo Mode (Phase 4b). When the wp-config constant is in control the
		// toggle is disabled (won't submit) and the stored value is irrelevant —
		// preserve whatever was stored so the screen doesn't flip it on every
		// save. Otherwise track the checkbox.
		$old_options = $this->get_options();
		$old_demo    = ! empty( $old_options['demo_mode'] );
		$by_const    = DemoMode::is_constant_controlled();
		$new_demo    = $by_const ? $old_demo : ! empty( $input['demo_mode'] );

		// On-toggle-off purge (Phase 4b 4b.3): when the studio turns Demo Mode
		// off AND the confirmation JS set the purge flag, wipe the demo data.
		// The Settings API already verified the form nonce before invoking this
		// sanitize callback, so the raw $_POST read is safe here.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$purge_on_disable = isset( $_POST['gg_purge_demo_on_disable'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['gg_purge_demo_on_disable'] ) );
		if ( ! $by_const && $old_demo && ! $new_demo && $purge_on_disable ) {
			DemoDataService::purge();
		}

		// Nightly-cleanup mode. When the reset constant is in control the select
		// is disabled (won't submit), so preserve the stored value rather than
		// flipping it to the default on every save.
		$cleanup_const = DemoMode::is_nightly_cleanup_constant_controlled();
		$new_cleanup   = $cleanup_const
			? (string) ( $old_options['demo_nightly_cleanup'] ?? 'off' )
			: (string) ( $input['demo_nightly_cleanup'] ?? 'off' );
		if ( ! in_array( $new_cleanup, [ 'off', 'purge', 'reset' ], true ) ) {
			$new_cleanup = 'off';
		}

		return [
			// Custom Labels (Stage 1 / v0.7.39). Blank stored values are
			// fine — LabelHelper falls back to its hardcoded defaults.
			'label_class_singular'      => sanitize_text_field( $input['label_class_singular'] ?? '' ),
			'label_class_plural'        => sanitize_text_field( $input['label_class_plural'] ?? '' ),
			'label_instructor_singular' => sanitize_text_field( $input['label_instructor_singular'] ?? '' ),
			'label_instructor_plural'   => sanitize_text_field( $input['label_instructor_plural'] ?? '' ),
			'label_service_singular'    => sanitize_text_field( $input['label_service_singular'] ?? '' ),
			'label_service_plural'      => sanitize_text_field( $input['label_service_plural'] ?? '' ),
			'currency'             => in_array( $currency, $allowed_currencies, true ) ? $currency : 'USD',
			// Blank = follow WordPress's own format (1.253.0, CS-12).
			'date_format'          => trim( sanitize_text_field( (string) ( $input['date_format'] ?? '' ) ) ),
			'time_format'          => trim( sanitize_text_field( (string) ( $input['time_format'] ?? '' ) ) ),
			'duration_display'     => in_array( (string) ( $input['duration_display'] ?? '' ), DurationFormatter::modes(), true ) ? (string) $input['duration_display'] : DurationFormatter::MODE_AUTO,
			'my_account_page_url'           => esc_url_raw( $input['my_account_page_url'] ?? '' ),
			'instructor_dashboard_page_url' => esc_url_raw( $input['instructor_dashboard_page_url'] ?? '' ),
			'front_desk_page_url'           => esc_url_raw( $input['front_desk_page_url'] ?? '' ),
			'front_desk_default_view'       => 'today' === ( $input['front_desk_default_view'] ?? '' ) ? 'today' : 'week',
			'schedule_page_url'    => esc_url_raw( $input['schedule_page_url'] ?? '' ),
			'booking_page_url'     => esc_url_raw( $input['booking_page_url'] ?? '' ),
			'login_page_url'           => esc_url_raw( $input['login_page_url'] ?? '' ),
			'register_page_url'        => esc_url_raw( $input['register_page_url'] ?? '' ),
			'password_reset_page_url'  => esc_url_raw( $input['password_reset_page_url'] ?? '' ),
			'magic_login'              => in_array( (string) ( $input['magic_login'] ?? 'members' ), [ 'members', 'anyone', 'off' ], true )
				? (string) ( $input['magic_login'] ?? 'members' )
				: 'members',
			// Members-only site mode (rule 249).
			'site_access'              => \GatherGrove\Booking\Frontend\MembersOnlySite::MEMBERS === ( $input['site_access'] ?? '' )
				? \GatherGrove\Booking\Frontend\MembersOnlySite::MEMBERS
				: \GatherGrove\Booking\Frontend\MembersOnlySite::EVERYONE,
			'site_access_open_pages'   => implode( "\n", array_filter( array_map(
				// Kept as typed (a link or a path); only its path is compared.
				static fn( string $line ): string => sanitize_text_field( trim( $line ) ),
				preg_split( '/\R/', (string) ( $input['site_access_open_pages'] ?? '' ) ) ?: []
			) ) ),
			'memberships_page_url'     => esc_url_raw( $input['memberships_page_url'] ?? '' ),
			'services_page_url'        => esc_url_raw( $input['services_page_url'] ?? '' ),
			// Home page URL is written by the (opt-in) starter-page importer and
			// has no Settings field of its own, so preserve the stored value when
			// the form doesn't submit it — otherwise every General Settings save
			// would wipe it.
			'home_page_url'            => esc_url_raw( $input['home_page_url'] ?? ( $old_options['home_page_url'] ?? '' ) ),
			'cancellation_policy'  => wp_kses_post( $input['cancellation_policy'] ?? '' ),
			'tnc_type'             => in_array( $tnc_type, $allowed_tnc_types, true ) ? $tnc_type : 'none',
			'tnc_label'            => sanitize_text_field( $input['tnc_label'] ?? '' ),
			'tnc_required'         => ! empty( $input['tnc_required'] ) ? '1' : '0',
			'tnc_text'             => wp_kses_post( $input['tnc_text'] ?? '' ),
			'tnc_url'              => esc_url_raw( $input['tnc_url'] ?? '' ),
			'schedule_page_id'     => absint( $input['schedule_page_id'] ?? 0 ),
			'packages_page_id'     => absint( $input['packages_page_id'] ?? 0 ),
			'google_review_url'    => esc_url_raw( $input['google_review_url'] ?? '' ),
			// A list since 1.113.0 — a studio may require more than one waiver of
			// everybody. A bare int is still accepted so a value stored by an
			// earlier release survives a save that never touched this field.
			'studio_waiver_id'     => self::sanitize_studio_waiver_ids( $input['studio_waiver_id'] ?? [] ),
			// Absent key = not on this form (a programmatic save) → keep what
			// is stored, else the default ON. See render_waiver_auto_reminders_field().
			'waiver_auto_reminders' => array_key_exists( 'waiver_auto_reminders', $input )
				? ( ! empty( $input['waiver_auto_reminders'] ) ? '1' : '0' )
				: (string) ( $old_options['waiver_auto_reminders'] ?? '1' ),
			'waiver_reminder_days_ahead' => max( 1, min( 60, absint( $input['waiver_reminder_days_ahead'] ?? ( $old_options['waiver_reminder_days_ahead'] ?? 7 ) ) ) ),
			'invoice_expiry_days'  => max( 1, min( 365, absint( $input['invoice_expiry_days'] ?? 30 ) ) ),
			'email_verification_enabled' => ! empty( $input['email_verification_enabled'] ) ? '1' : '0',
			'show_membership_suggestions' => ! empty( $input['show_membership_suggestions'] ) ? '1' : '0',
			'demo_mode'            => $new_demo ? '1' : '0',
			'demo_nightly_cleanup' => $new_cleanup,
			'custom_client_fields' => $this->sanitize_custom_client_fields( $input['custom_client_fields'] ?? [] ),
			'custom_client_badges' => $this->sanitize_custom_client_badges( $input['custom_client_badges'] ?? [] ),
			'delete_data_on_uninstall' => ! empty( $input['delete_data_on_uninstall'] ) ? '1' : '0',
		];
	}

	/**
	 * Sanitizes the badge config (v0.7.69 / rule 134). Same shape as
	 * custom fields: hard-cap at 10, auto-slug from label, dedupe.
	 * Emoji passed through `wp_kses_post` so studios can use any Unicode
	 * symbol that survives the WP kses allowlist (covers all standard
	 * emoji); color through `sanitize_hex_color` falls back to a neutral
	 * grey if blank or malformed.
	 *
	 * @param mixed $input
	 * @return array<int, array{label: string, slug: string, emoji: string, color: string}>
	 */
	private function sanitize_custom_client_badges( mixed $input ): array {
		if ( ! is_array( $input ) ) {
			return [];
		}

		$out        = [];
		$seen_slugs = [];

		foreach ( $input as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$label = sanitize_text_field( (string) ( $row['label'] ?? '' ) );
			if ( '' === $label ) {
				continue;
			}

			$slug = sanitize_key( (string) ( $row['slug'] ?? '' ) );
			if ( '' === $slug ) {
				$slug = sanitize_key( $label );
			}
			if ( '' === $slug || isset( $seen_slugs[ $slug ] ) ) {
				continue;
			}
			$seen_slugs[ $slug ] = true;

			// Emoji — strip HTML but let Unicode through. Cap at a
			// reasonable length so a studio can't accidentally paste a
			// novel into the field.
			$emoji = trim( (string) ( $row['emoji'] ?? '' ) );
			$emoji = mb_substr( wp_strip_all_tags( $emoji ), 0, 4 );

			$color = sanitize_hex_color( (string) ( $row['color'] ?? '' ) ) ?: '#e0e7ff';

			$out[] = [
				'label' => $label,
				'slug'  => $slug,
				'emoji' => $emoji,
				'color' => $color,
			];

			if ( count( $out ) >= 10 ) {
				break;
			}
		}

		return $out;
	}

	/**
	 * Sanitizes the custom-fields config (v0.7.68 / rule 133). Hard-caps
	 * at 10 fields, normalizes types to a whitelist, auto-derives slug
	 * when blank, and de-dupes slugs (later duplicates dropped). Each
	 * field's `options` is parsed from a comma-separated string into an
	 * array of trimmed strings; only kept for type='select'.
	 *
	 * @param mixed $input  Raw POST input — expected to be array of rows.
	 * @return array<int, array{label: string, slug: string, type: string, options: array<int,string>}>
	 */
	private function sanitize_custom_client_fields( mixed $input ): array {
		if ( ! is_array( $input ) ) {
			return [];
		}

		$allowed_types = [ 'text', 'textarea', 'select', 'checkbox', 'number', 'date' ];
		$out           = [];
		$seen_slugs    = [];

		foreach ( $input as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$label = sanitize_text_field( (string) ( $row['label'] ?? '' ) );
			if ( '' === $label ) {
				continue; // Empty label → user removed the row mentally.
			}

			$type = sanitize_key( (string) ( $row['type'] ?? 'text' ) );
			if ( ! in_array( $type, $allowed_types, true ) ) {
				$type = 'text';
			}

			$slug = sanitize_key( (string) ( $row['slug'] ?? '' ) );
			if ( '' === $slug ) {
				$slug = sanitize_key( $label );
			}
			if ( '' === $slug || isset( $seen_slugs[ $slug ] ) ) {
				continue; // Slug clash or unsanitizable label.
			}
			$seen_slugs[ $slug ] = true;

			$options = [];
			if ( 'select' === $type ) {
				$raw_opts = (string) ( $row['options'] ?? '' );
				foreach ( explode( ',', $raw_opts ) as $opt ) {
					$opt = trim( $opt );
					if ( '' !== $opt ) {
						$options[] = sanitize_text_field( $opt );
					}
				}
			}

			$out[] = [
				'label'        => $label,
				'slug'         => $slug,
				'type'         => $type,
				'options'      => $options,
				// 1.287.0 (rule 248): a Clients list column + Front Desk
				// picker line, and part of every client search.
				'show_in_list' => ! empty( $row['show_in_list'] ),
				'searchable'   => ! empty( $row['searchable'] ) && 'checkbox' !== $type,
			];

			if ( count( $out ) >= 10 ) {
				break; // Hard cap.
			}
		}

		return $out;
	}

	/**
	 * Intro text for the Danger Zone settings section.
	 */
	public function render_danger_zone_intro(): void {
		echo '<p style="color:#b32d2e;font-size:13px;">';
		esc_html_e( 'Destructive actions that permanently delete studio data. Read the warnings carefully — there is no undo.', 'gather-grove-booking' );
		echo '</p>';
	}

	/**
	 * Opt-in checkbox controlling whether uninstall.php wipes plugin data.
	 *
	 * Default off so accidentally deleting the plugin from the Plugins
	 * screen does not destroy bookings, clients, or financial history.
	 */
	public function render_delete_data_on_uninstall_field(): void {
		$options = $this->get_options();
		$checked = ! empty( $options['delete_data_on_uninstall'] );

		printf(
			'<label><input type="checkbox" name="%s" value="1"%s /> %s</label>',
			esc_attr( self::OPTION_NAME . '[delete_data_on_uninstall]' ),
			checked( $checked, true, false ),
			esc_html__( 'When this plugin is uninstalled, permanently delete all Gather Grove data', 'gather-grove-booking' )
		);

		echo '<p class="description">';
		esc_html_e( 'Off by default. When disabled, deleting the plugin from the Plugins screen leaves all bookings, clients, packages, transactions, classes, instructors, locations, invoices, and waivers in place — so reinstalling restores everything. When enabled, all of that data is permanently destroyed at uninstall time. Leave this off unless you specifically intend to wipe the studio when the plugin is removed.', 'gather-grove-booking' );
		echo '</p>';
	}

	/**
	 * Button that opens the dedicated Factory Reset confirmation page.
	 */
	public function render_factory_reset_field(): void {
		$url = admin_url( 'admin.php?page=gg-booking-factory-reset' );

		echo '<a href="' . esc_url( $url ) . '" class="button button-secondary" style="color:#b32d2e;border-color:#b32d2e;">';
		esc_html_e( 'Open Factory Reset…', 'gather-grove-booking' );
		echo '</a>';

		echo '<p class="description">';
		esc_html_e( 'Permanently deletes every booking, client, package, transaction, class, instructor, location, invoice, waiver, and uploaded document. The plugin stays installed — use this for a clean-slate restart on a live site. The next screen shows exactly what will be removed and requires you to type a confirmation phrase before anything is destroyed.', 'gather-grove-booking' );
		echo '</p>';
	}

	public function render_invoice_expiry_field(): void {
		$options = $this->get_options();
		$value   = absint( $options['invoice_expiry_days'] ?? 30 );

		printf(
			'<input type="number" id="gg_invoice_expiry_days" name="%s[invoice_expiry_days]" value="%d" class="small-text" min="1" max="365" />',
			esc_attr( self::OPTION_NAME ),
			(int) $value
		);

		echo '<p class="description">' . esc_html__( 'Number of days before an invoice expires. Can be overridden per invoice.', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * Section intro for Custom Client Fields (v0.7.68 / rule 133).
	 */
	public function render_custom_fields_intro(): void {
		echo '<p>' . esc_html__( "Define extra fields to capture on every client record — shoe size, allergies, household role, anything that doesn't fit the built-in profile. Fields show up on the Add Client modal and the client detail Profile tab in wp-admin. Tick “Clients list” to show a field as a column in the Clients list and under the name in the Front Desk client picker (up to 3), and “Searchable” to find clients by it, for example a membership card number. Hard-capped at 10 fields. Renaming a field's label is fine; changing its slug after data has been collected will hide the existing values (they stay in the database, they just won't render against the new slug).", 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * Renders the studio-defined custom-field rows + the JS for add /
	 * remove / select-options-toggle. Designed to be self-contained so
	 * the section can move into its own tab later without untangling
	 * dependencies.
	 */
	public function render_custom_client_fields_field(): void {
		$options = $this->get_options();
		$fields  = isset( $options['custom_client_fields'] ) && is_array( $options['custom_client_fields'] )
			? $options['custom_client_fields']
			: [];

		$base       = self::OPTION_NAME . '[custom_client_fields]';
		$type_opts  = [
			'text'     => __( 'Text', 'gather-grove-booking' ),
			'textarea' => __( 'Long text', 'gather-grove-booking' ),
			'select'   => __( 'Dropdown', 'gather-grove-booking' ),
			'checkbox' => __( 'Yes / No', 'gather-grove-booking' ),
			'number'   => __( 'Number', 'gather-grove-booking' ),
			'date'     => __( 'Date', 'gather-grove-booking' ),
		];
		?>
		<table class="widefat gg-booking-custom-fields-table" id="gg-booking-custom-fields-table">
			<thead>
				<tr>
					<th class="gg-booking-cf-col-label"><?php esc_html_e( 'Label', 'gather-grove-booking' ); ?></th>
					<th class="gg-booking-cf-col-slug"><?php esc_html_e( 'Slug', 'gather-grove-booking' ); ?></th>
					<th class="gg-booking-cf-col-type"><?php esc_html_e( 'Type', 'gather-grove-booking' ); ?></th>
					<th class="gg-booking-cf-col-options"><?php esc_html_e( 'Options (dropdown only)', 'gather-grove-booking' ); ?></th>
					<th class="gg-booking-cf-col-list"><?php esc_html_e( 'Clients list', 'gather-grove-booking' ); ?></th>
					<th class="gg-booking-cf-col-search"><?php esc_html_e( 'Searchable', 'gather-grove-booking' ); ?></th>
					<th class="gg-booking-cf-col-actions"></th>
				</tr>
			</thead>
			<tbody>
			<?php
			if ( empty( $fields ) ) {
				// Render one empty row so the studio has something to start with.
				$fields = [ [ 'label' => '', 'slug' => '', 'type' => 'text', 'options' => [] ] ];
			}
			foreach ( $fields as $i => $field ) :
				$type    = (string) ( $field['type'] ?? 'text' );
				$options_csv = is_array( $field['options'] ?? null )
					? implode( ', ', $field['options'] )
					: '';
				?>
				<tr class="gg-booking-cf-row">
					<td>
						<input type="text"
							name="<?php echo esc_attr( $base ); ?>[<?php echo (int) $i; ?>][label]"
							value="<?php echo esc_attr( (string) ( $field['label'] ?? '' ) ); ?>"
							class="regular-text gg-booking-cf-input-label"
							placeholder="<?php esc_attr_e( 'e.g. Shoe size', 'gather-grove-booking' ); ?>" />
					</td>
					<td>
						<input type="text"
							name="<?php echo esc_attr( $base ); ?>[<?php echo (int) $i; ?>][slug]"
							value="<?php echo esc_attr( (string) ( $field['slug'] ?? '' ) ); ?>"
							class="regular-text gg-booking-cf-input-slug"
							placeholder="<?php esc_attr_e( 'auto', 'gather-grove-booking' ); ?>" />
					</td>
					<td>
						<select name="<?php echo esc_attr( $base ); ?>[<?php echo (int) $i; ?>][type]"
							class="gg-booking-cf-input-type">
							<?php foreach ( $type_opts as $val => $lbl ) : ?>
								<option value="<?php echo esc_attr( $val ); ?>"
									<?php selected( $type, $val ); ?>>
									<?php echo esc_html( $lbl ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</td>
					<td>
						<input type="text"
							name="<?php echo esc_attr( $base ); ?>[<?php echo (int) $i; ?>][options]"
							value="<?php echo esc_attr( $options_csv ); ?>"
							class="regular-text gg-booking-cf-input-options"
							placeholder="<?php esc_attr_e( 'comma, separated', 'gather-grove-booking' ); ?>"
							<?php disabled( 'select' !== $type ); ?> />
					</td>
					<td>
						<label>
							<input type="checkbox" value="1"
								name="<?php echo esc_attr( $base ); ?>[<?php echo (int) $i; ?>][show_in_list]"
								<?php checked( ! empty( $field['show_in_list'] ) ); ?> />
							<span class="screen-reader-text"><?php esc_html_e( 'Show in the Clients list', 'gather-grove-booking' ); ?></span>
						</label>
					</td>
					<td>
						<label>
							<input type="checkbox" value="1" class="gg-booking-cf-input-searchable"
								name="<?php echo esc_attr( $base ); ?>[<?php echo (int) $i; ?>][searchable]"
								<?php checked( ! empty( $field['searchable'] ) ); ?>
								<?php disabled( 'checkbox' === $type ); ?> />
							<span class="screen-reader-text"><?php esc_html_e( 'Find clients by this field', 'gather-grove-booking' ); ?></span>
						</label>
					</td>
					<td>
						<button type="button" class="button-link gg-booking-cf-remove" aria-label="<?php esc_attr_e( 'Remove field', 'gather-grove-booking' ); ?>">
							<span class="dashicons dashicons-trash" aria-hidden="true"></span>
						</button>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
			<tfoot>
				<tr>
					<td colspan="7">
						<button type="button" class="button" id="gg-booking-cf-add-row">
							<?php esc_html_e( '+ Add Field', 'gather-grove-booking' ); ?>
						</button>
						<span class="gg-booking-cf-cap-hint description" style="margin-left:12px;">
							<?php esc_html_e( 'Up to 10 fields.', 'gather-grove-booking' ); ?>
						</span>
					</td>
				</tr>
			</tfoot>
		</table>
<template id="gg-booking-cf-row-tpl">
	<tr class="gg-booking-cf-row">
		<td><input type="text" name="<?php echo esc_attr( $base ); ?>[__INDEX__][label]" class="regular-text gg-booking-cf-input-label" placeholder="<?php esc_attr_e( 'e.g. Shoe size', 'gather-grove-booking' ); ?>" /></td>
		<td><input type="text" name="<?php echo esc_attr( $base ); ?>[__INDEX__][slug]"  class="regular-text gg-booking-cf-input-slug"  placeholder="<?php esc_attr_e( 'auto', 'gather-grove-booking' ); ?>" /></td>
		<td>
			<select name="<?php echo esc_attr( $base ); ?>[__INDEX__][type]" class="gg-booking-cf-input-type">
				<?php foreach ( $type_opts as $val => $lbl ) : ?>
					<option value="<?php echo esc_attr( $val ); ?>"><?php echo esc_html( $lbl ); ?></option>
				<?php endforeach; ?>
			</select>
		</td>
		<td><input type="text" name="<?php echo esc_attr( $base ); ?>[__INDEX__][options]" class="regular-text gg-booking-cf-input-options" placeholder="<?php esc_attr_e( 'comma, separated', 'gather-grove-booking' ); ?>" disabled /></td>
		<td><label><input type="checkbox" value="1" name="<?php echo esc_attr( $base ); ?>[__INDEX__][show_in_list]" /><span class="screen-reader-text"><?php esc_html_e( 'Show in the Clients list', 'gather-grove-booking' ); ?></span></label></td>
		<td><label><input type="checkbox" value="1" class="gg-booking-cf-input-searchable" name="<?php echo esc_attr( $base ); ?>[__INDEX__][searchable]" /><span class="screen-reader-text"><?php esc_html_e( 'Find clients by this field', 'gather-grove-booking' ); ?></span></label></td>
		<td><button type="button" class="button-link gg-booking-cf-remove" aria-label="<?php esc_attr_e( 'Remove field', 'gather-grove-booking' ); ?>"><span class="dashicons dashicons-trash" aria-hidden="true"></span></button></td>
	</tr>
</template>
		<?php
		$cf_max_alert_js = __( 'Maximum of 10 custom fields. Remove one before adding another.', 'gather-grove-booking' );
		ob_start();
		?>
( function () {
	var table = document.getElementById( 'gg-booking-custom-fields-table' );
	if ( ! table ) { return; }

	var tbody     = table.querySelector( 'tbody' );
	var addBtn    = document.getElementById( 'gg-booking-cf-add-row' );
	var rowTpl    = document.getElementById( 'gg-booking-cf-row-tpl' );
	var MAX_ROWS  = 10;

	// ⚠ A running counter, not the row count: after a remove, the count
	// names an index a remaining row still uses, and the new row's inputs
	// overwrote it on save. Server-side sanitize makes the list dense.
	var indexSeq = tbody.querySelectorAll( '.gg-booking-cf-row' ).length;
	function nextIndex() {
		return indexSeq++;
	}

	function rowCount() {
		return tbody.querySelectorAll( '.gg-booking-cf-row' ).length;
	}

	function syncTypeDisabledState( row ) {
		var typeSelect = row.querySelector( '.gg-booking-cf-input-type' );
		var optsInput  = row.querySelector( '.gg-booking-cf-input-options' );
		if ( ! typeSelect || ! optsInput ) { return; }
		optsInput.disabled = ( 'select' !== typeSelect.value );
		// A Yes / No value is '1' / '0': searching it would match every "1".
		var searchBox = row.querySelector( '.gg-booking-cf-input-searchable' );
		if ( searchBox ) {
			searchBox.disabled = ( 'checkbox' === typeSelect.value );
			if ( searchBox.disabled ) { searchBox.checked = false; }
		}
	}

	function bindRow( row ) {
		var removeBtn  = row.querySelector( '.gg-booking-cf-remove' );
		var typeSelect = row.querySelector( '.gg-booking-cf-input-type' );
		if ( removeBtn ) {
			removeBtn.addEventListener( 'click', function () {
				row.parentNode.removeChild( row );
			} );
		}
		if ( typeSelect ) {
			typeSelect.addEventListener( 'change', function () { syncTypeDisabledState( row ); } );
		}
	}

	// Wire up initial rows.
	tbody.querySelectorAll( '.gg-booking-cf-row' ).forEach( bindRow );

	if ( addBtn && rowTpl ) {
		addBtn.addEventListener( 'click', function () {
			if ( rowCount() >= MAX_ROWS ) {
				window.alert( <?php echo wp_json_encode( $cf_max_alert_js ); ?> );
				return;
			}
			var html = rowTpl.innerHTML.replace( /__INDEX__/g, String( nextIndex() ) );
			var wrap = document.createElement( 'tbody' );
			wrap.innerHTML = html.trim();
			var newRow = wrap.querySelector( '.gg-booking-cf-row' );
			tbody.appendChild( newRow );
			bindRow( newRow );
			syncTypeDisabledState( newRow );
		} );
	}
} )();
		<?php
		$inline_js = (string) ob_get_clean();
		wp_add_inline_script( 'gather-grove-admin', $inline_js );
		?>
		<?php
	}

	/**
	 * Section intro for Custom Client Badges (v0.7.69 / rule 134).
	 */
	public function render_badges_intro(): void {
		echo '<p>' . esc_html__( "Define studio-specific badges to flag clients on their detail page — VIP, First Class, Comp, Lifetime Member, anything you want. v0.7.69 is admin-only and manual: badges show on the client detail header and are assigned via a checkbox list on the Profile tab. Membership-tied auto-assignment is on the roadmap. Hard-capped at 10 badges. Renaming a label is fine; changing a slug after assignment will leave existing assignments orphaned (they'll silently disappear from rendering).", 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * Renders the badge configuration table with add / remove + inline
	 * JS. Mirrors the Custom Fields UI pattern so studios get a
	 * consistent feel between the two configurators.
	 */
	public function render_custom_client_badges_field(): void {
		$options = $this->get_options();
		$badges  = isset( $options['custom_client_badges'] ) && is_array( $options['custom_client_badges'] )
			? $options['custom_client_badges']
			: [];

		$base = self::OPTION_NAME . '[custom_client_badges]';
		?>
		<table class="widefat gg-booking-badges-table" id="gg-booking-badges-table">
			<thead>
				<tr>
					<th class="gg-booking-bg-col-label"><?php esc_html_e( 'Label', 'gather-grove-booking' ); ?></th>
					<th class="gg-booking-bg-col-slug"><?php esc_html_e( 'Slug', 'gather-grove-booking' ); ?></th>
					<th class="gg-booking-bg-col-emoji"><?php esc_html_e( 'Emoji', 'gather-grove-booking' ); ?></th>
					<th class="gg-booking-bg-col-color"><?php esc_html_e( 'Color', 'gather-grove-booking' ); ?></th>
					<th class="gg-booking-bg-col-actions"></th>
				</tr>
			</thead>
			<tbody>
			<?php
			if ( empty( $badges ) ) {
				$badges = [ [ 'label' => '', 'slug' => '', 'emoji' => '', 'color' => '#e0e7ff' ] ];
			}
			foreach ( $badges as $i => $badge ) :
				?>
				<tr class="gg-booking-bg-row">
					<td>
						<input type="text"
							name="<?php echo esc_attr( $base ); ?>[<?php echo (int) $i; ?>][label]"
							value="<?php echo esc_attr( (string) ( $badge['label'] ?? '' ) ); ?>"
							class="regular-text gg-booking-bg-input-label"
							placeholder="<?php esc_attr_e( 'e.g. VIP', 'gather-grove-booking' ); ?>" />
					</td>
					<td>
						<input type="text"
							name="<?php echo esc_attr( $base ); ?>[<?php echo (int) $i; ?>][slug]"
							value="<?php echo esc_attr( (string) ( $badge['slug'] ?? '' ) ); ?>"
							class="regular-text gg-booking-bg-input-slug"
							placeholder="<?php esc_attr_e( 'auto', 'gather-grove-booking' ); ?>" />
					</td>
					<td>
						<input type="text"
							name="<?php echo esc_attr( $base ); ?>[<?php echo (int) $i; ?>][emoji]"
							value="<?php echo esc_attr( (string) ( $badge['emoji'] ?? '' ) ); ?>"
							class="gg-booking-bg-input-emoji"
							maxlength="4"
							style="width:60px;font-size:1.2em;"
							placeholder="⭐" />
					</td>
					<td>
						<input type="text"
							name="<?php echo esc_attr( $base ); ?>[<?php echo (int) $i; ?>][color]"
							value="<?php echo esc_attr( (string) ( $badge['color'] ?? '#e0e7ff' ) ); ?>"
							class="gg-booking-bg-input-color gg-booking-color-picker"
							data-default-color="#e0e7ff" />
					</td>
					<td>
						<button type="button" class="button-link gg-booking-bg-remove" aria-label="<?php esc_attr_e( 'Remove badge', 'gather-grove-booking' ); ?>">
							<span class="dashicons dashicons-trash" aria-hidden="true"></span>
						</button>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
			<tfoot>
				<tr>
					<td colspan="5">
						<button type="button" class="button" id="gg-booking-bg-add-row">
							<?php esc_html_e( '+ Add Badge', 'gather-grove-booking' ); ?>
						</button>
						<span class="gg-booking-bg-cap-hint description" style="margin-left:12px;">
							<?php esc_html_e( 'Up to 10 badges.', 'gather-grove-booking' ); ?>
						</span>
					</td>
				</tr>
			</tfoot>
		</table>
<template id="gg-booking-bg-row-tpl">
	<tr class="gg-booking-bg-row">
		<td><input type="text" name="<?php echo esc_attr( $base ); ?>[__INDEX__][label]" class="regular-text gg-booking-bg-input-label" placeholder="<?php esc_attr_e( 'e.g. VIP', 'gather-grove-booking' ); ?>" /></td>
		<td><input type="text" name="<?php echo esc_attr( $base ); ?>[__INDEX__][slug]"  class="regular-text gg-booking-bg-input-slug"  placeholder="<?php esc_attr_e( 'auto', 'gather-grove-booking' ); ?>" /></td>
		<td><input type="text" name="<?php echo esc_attr( $base ); ?>[__INDEX__][emoji]" class="gg-booking-bg-input-emoji" maxlength="4" style="width:60px;font-size:1.2em;" placeholder="⭐" /></td>
		<td><input type="text" name="<?php echo esc_attr( $base ); ?>[__INDEX__][color]" value="#e0e7ff" class="gg-booking-bg-input-color gg-booking-color-picker" data-default-color="#e0e7ff" /></td>
		<td><button type="button" class="button-link gg-booking-bg-remove" aria-label="<?php esc_attr_e( 'Remove badge', 'gather-grove-booking' ); ?>"><span class="dashicons dashicons-trash" aria-hidden="true"></span></button></td>
	</tr>
</template>
		<?php
		$bg_max_alert_js = __( 'Maximum of 10 badges. Remove one before adding another.', 'gather-grove-booking' );
		ob_start();
		?>
( function ( $ ) {
	if ( typeof $ !== 'function' || typeof $.fn.wpColorPicker !== 'function' ) { return; }

	var table = document.getElementById( 'gg-booking-badges-table' );
	if ( ! table ) { return; }

	var tbody  = table.querySelector( 'tbody' );
	var addBtn = document.getElementById( 'gg-booking-bg-add-row' );
	var rowTpl = document.getElementById( 'gg-booking-bg-row-tpl' );
	var MAX_ROWS = 10;

	function rowCount() {
		return tbody.querySelectorAll( '.gg-booking-bg-row' ).length;
	}

	function bindRow( row ) {
		var removeBtn = row.querySelector( '.gg-booking-bg-remove' );
		if ( removeBtn ) {
			removeBtn.addEventListener( 'click', function () {
				// wpColorPicker wraps the input — remove the whole row,
				// not just the original input.
				row.parentNode.removeChild( row );
			} );
		}
		// Init the color picker on this row's color input.
		$( row ).find( '.gg-booking-bg-input-color' ).wpColorPicker();
	}

	tbody.querySelectorAll( '.gg-booking-bg-row' ).forEach( bindRow );

	if ( addBtn && rowTpl ) {
		addBtn.addEventListener( 'click', function () {
			if ( rowCount() >= MAX_ROWS ) {
				window.alert( <?php echo wp_json_encode( $bg_max_alert_js ); ?> );
				return;
			}
			var html = rowTpl.innerHTML.replace( /__INDEX__/g, String( rowCount() ) );
			var wrap = document.createElement( 'tbody' );
			wrap.innerHTML = html.trim();
			var newRow = wrap.querySelector( '.gg-booking-bg-row' );
			tbody.appendChild( newRow );
			bindRow( newRow );
		} );
	}
} )( jQuery );
		<?php
		$inline_js = (string) ob_get_clean();
		wp_add_inline_script( 'gather-grove-admin', $inline_js );
		?>
		<?php
	}

	/**
	 * Email verification opt-in checkbox (v0.7.64). Default off so existing
	 * studios upgrading don't suddenly start sending verification emails on
	 * every guest checkout. Studios who want the integrity check turn it on
	 * here; ClientService + EmailVerificationEmail handle the rest.
	 */
	public function render_email_verification_enabled_field(): void {
		$options = $this->get_options();
		$checked = ! empty( $options['email_verification_enabled'] );

		printf(
			'<label><input type="checkbox" name="%s" value="1"%s /> %s</label>',
			esc_attr( self::OPTION_NAME . '[email_verification_enabled]' ),
			checked( $checked, true, false ),
			esc_html__( 'Send a "Verify your email" email when a new guest account is created', 'gather-grove-booking' )
		);

		echo '<p class="description">' . esc_html__( "When enabled, every new guest account created via the booking form receives a verification email with a one-click confirmation link. Clicking the link, completing a password reset, or successfully logging in flips the account to verified. Doesn't block bookings — tracks the state so studios can spot fake-email signups in the Clients list. Pairs naturally with the booking-form honeypot.", 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * Membership-suggestion toggle (v1.19.0). Default ON. When a class is not
	 * membership-restricted but a membership would cover it, the booking form
	 * shows a slim "a membership covers this class" signpost to the Memberships
	 */
	public function render_show_membership_suggestions_field(): void {
		$options = $this->get_options();
		// Unset = on (default). Only an explicit '0' turns it off.
		$checked = ! isset( $options['show_membership_suggestions'] ) || '1' === (string) $options['show_membership_suggestions'];

		printf(
			'<label><input type="checkbox" name="%s" value="1"%s /> %s</label>',
			esc_attr( self::OPTION_NAME . '[show_membership_suggestions]' ),
			checked( $checked, true, false ),
			esc_html__( 'Suggest a membership in the booking form when one would cover the class', 'gather-grove-booking' )
		);

		echo '<p class="description">' . esc_html__( "Shown only on classes that don't already require a membership, and only to viewers who don't already hold a qualifying one. Each suggested plan links to your Memberships page (set above), so this requires a Memberships Page URL.", 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * Demo Mode section intro (Phase 4b): status banner + plain-language
	 * explainer + the demo-data inventory and Purge button. The toggle itself
	 * is the field below; this is the surrounding card.
	 */
	public function render_demo_intro(): void {
		$active   = DemoMode::is_active();
		$by_const = DemoMode::is_constant_controlled();
		$summary  = DemoDataService::summary();
		$has_data = DemoDataService::has_demo_data();

		// Status banner.
		$status_label = $active
			? esc_html__( 'Demo Mode is ON', 'gather-grove-booking' )
			: esc_html__( 'Demo Mode is off', 'gather-grove-booking' );
		$source = '';
		if ( $by_const ) {
			$source = esc_html__( 'controlled by the GATHER_GROVE_DEMO_MODE constant in wp-config.php', 'gather-grove-booking' );
		} elseif ( $active ) {
			$source = esc_html__( 'enabled in settings below', 'gather-grove-booking' );
		}
		printf(
			'<p style="font-weight:600;color:%1$s;margin:0 0 4px;">%2$s%3$s</p>',
			$active ? '#1e7e34' : '#646970',
			esc_html( $status_label ),
			'' !== $source ? ' <span style="font-weight:400;color:#646970;">(' . esc_html( $source ) . ')</span>' : ''
		);

		echo '<p class="description" style="max-width:680px;">';
		esc_html_e( 'Demo Mode turns this site into a safe sandbox. While it is on, every booking is recorded as a free comp booking that never charges a card, and no Gather Grove email is sent (your other plugins, contact forms, and WordPress emails keep working normally). Demo records are flagged and can be wiped at any time with the button below — perfect for trying the product, training staff, or running a public demo without touching your real data.', 'gather-grove-booking' );
		echo '</p>';

		// Suppressed-mail telemetry.
		if ( (int) $summary['suppressed_mail'] > 0 ) {
			echo '<p class="description">';
			printf(
				/* translators: %s: number of suppressed emails */
				esc_html( _n( '%s email would have been sent while in Demo Mode (none were actually delivered).', '%s emails would have been sent while in Demo Mode (none were actually delivered).', (int) $summary['suppressed_mail'], 'gather-grove-booking' ) ),
				'<strong>' . esc_html( number_format_i18n( (int) $summary['suppressed_mail'] ) ) . '</strong>'
			);
			echo '</p>';
		}

		// Demo-data inventory + Purge control.
		echo '<div class="gg-booking-demo-data" style="margin-top:10px;">';
		if ( $has_data ) {
			$parts = [];
			$labels = [
				/* translators: %s: number of bookings */
				'bookings'     => _n( '%s booking', '%s bookings', (int) $summary['bookings'], 'gather-grove-booking' ),
				/* translators: %s: number of clients */
				'clients'      => _n( '%s client', '%s clients', (int) $summary['clients'], 'gather-grove-booking' ),
				/* translators: %s: number of sessions */
				'sessions'     => _n( '%s session', '%s sessions', (int) $summary['sessions'], 'gather-grove-booking' ),
				/* translators: %s: number of transactions */
				'transactions' => _n( '%s transaction', '%s transactions', (int) $summary['transactions'], 'gather-grove-booking' ),
				/* translators: %s: number of classes */
				'classes'      => _n( '%s class', '%s classes', (int) $summary['classes'], 'gather-grove-booking' ),
				/* translators: %s: number of instructors */
				'instructors'  => _n( '%s instructor', '%s instructors', (int) $summary['instructors'], 'gather-grove-booking' ),
			];
			foreach ( $labels as $key => $tmpl ) {
				if ( (int) $summary[ $key ] > 0 ) {
					$parts[] = sprintf( $tmpl, number_format_i18n( (int) $summary[ $key ] ) );
				}
			}
			echo '<p class="description" style="margin-bottom:6px;"><strong>' . esc_html__( 'Demo data on file:', 'gather-grove-booking' ) . '</strong> ' . esc_html( implode( ' · ', $parts ) ) . '</p>';
			printf(
				'<button type="button" class="button" id="gg-booking-purge-demo" data-nonce="%s">%s</button> <span id="gg-booking-purge-demo-result" style="margin-left:8px;"></span>',
				esc_attr( wp_create_nonce( 'gather_grove_purge_demo_data' ) ),
				esc_html__( 'Purge demo data', 'gather-grove-booking' )
			);
			echo '<p class="description">' . esc_html__( 'Permanently deletes every demo-flagged record (and gives any real sessions their seats back). Your real bookings, clients, and history are never touched. Available whether Demo Mode is on or off.', 'gather-grove-booking' ) . '</p>';
		} else {
			echo '<p class="description">' . esc_html__( 'No demo data on file yet.', 'gather-grove-booking' ) . '</p>';
		}

		// Seed (or reseed) the sample studio.
		$seed_label = $has_data
			? esc_html__( 'Reseed sample studio', 'gather-grove-booking' )
			: esc_html__( 'Seed sample studio', 'gather-grove-booking' );
		printf(
			'<p style="margin-top:14px;"><button type="button" class="button button-secondary" id="gg-booking-seed-demo" data-nonce="%1$s" data-reseed="%2$s">%3$s</button> <span id="gg-booking-seed-demo-result" style="margin-left:8px;"></span></p>',
			esc_attr( wp_create_nonce( 'gather_grove_seed_demo_data' ) ),
			$has_data ? '1' : '0',
			esc_html( $seed_label )
		);
		// Rule 210: the shared demo/demo password only while Demo Mode is on.
		echo '<p class="description">' . ( DemoMode::is_active()
			? sprintf(
				/* translators: 1: demo login username, 2: demo login password */
				esc_html__( 'Builds a believable sample studio — instructors, classes, packages, clients, a few weeks of sessions, and one example of each feature — plus a demo login account (username "%1$s", password "%2$s"). Everything is flagged as demo data and removed by Purge. Reseeding wipes the current demo data first.', 'gather-grove-booking' ),
				esc_html( DemoSeeder::LOGIN_USER ),
				esc_html( DemoSeeder::LOGIN_PASS )
			)
			: sprintf(
				/* translators: %s: demo login username */
				esc_html__( 'Builds a believable sample studio — instructors, classes, packages, clients, a few weeks of sessions, and one example of each feature — plus a demo login account (username "%s"). Demo Mode is off, so that login gets a random password, shown once seeding finishes. Everything is flagged as demo data and removed by Purge. Reseeding wipes the current demo data first.', 'gather-grove-booking' ),
				esc_html( DemoSeeder::LOGIN_USER )
			) ) . '</p>';
		echo '</div>';

		// Hidden flag the on-toggle-off confirmation JS sets so the save
		// handler purges after disabling. Lives inside the settings <form>.
		echo '<input type="hidden" name="gg_purge_demo_on_disable" id="gg-booking-purge-demo-on-disable" value="0" />';
	}

	/**
	 * Demo Mode toggle. Disabled (with an explanatory hint) when the
	 * wp-config constant is in control, so the screen never lies about what
	 * actually decides the state.
	 */
	public function render_demo_mode_field(): void {
		$options  = $this->get_options();
		$checked  = ! empty( $options['demo_mode'] );
		$by_const = DemoMode::is_constant_controlled();

		printf(
			'<label><input type="checkbox" id="gg-booking-demo-mode-toggle" name="%s" value="1"%s%s /> %s</label>',
			esc_attr( self::OPTION_NAME . '[demo_mode]' ),
			checked( $checked, true, false ),
			$by_const ? ' disabled' : '',
			esc_html__( 'Turn this site into a demo sandbox', 'gather-grove-booking' )
		);

		if ( $by_const ) {
			echo '<p class="description">' . esc_html__( 'This toggle is overridden by the GATHER_GROVE_DEMO_MODE constant in wp-config.php and cannot be changed from here.', 'gather-grove-booking' ) . '</p>';
		} else {
			// The toggle is a standard settings field — it only applies on Save
			// (unlike the "Seed sample studio" button above, which acts on click).
			// Make that explicit so checking the box and walking away isn't a trap.
			echo '<p class="description"><strong>' . esc_html__( 'Click “Save Changes” at the bottom of the page to apply this toggle.', 'gather-grove-booking' ) . '</strong> ' . esc_html__( 'When you turn it off, you will be asked whether to purge the demo data you created. (The “Seed sample studio” button above takes effect immediately — no save needed.)', 'gather-grove-booking' ) . '</p>';
		}
	}

	/**
	 * Nightly Cleanup select. Lets a studio automatically reclaim demo-flagged
	 * visitor activity once a day. Three modes:
	 *   - off   — manual Purge only (default; nothing auto-deletes).
	 *   - purge — nightly purge of is_demo=1 records only, never reseeds, so a
	 *             curated catalog (is_demo=0) survives — a public playground.
	 *   - reset — nightly purge + reseed the built-in sample studio.
	 * The GATHER_GROVE_DEMO_RESET_NIGHTLY constant overrides this when defined.
	 */
	public function render_demo_nightly_cleanup_field(): void {
		$by_const = DemoMode::is_nightly_cleanup_constant_controlled();
		$current  = DemoMode::nightly_cleanup_mode();
		$choices  = [
			'off'   => esc_html__( 'Off — clean up manually with the button above', 'gather-grove-booking' ),
			'purge' => esc_html__( 'Purge visitor activity nightly (keeps your content)', 'gather-grove-booking' ),
			'reset' => esc_html__( 'Full reset nightly — purge + reseed the sample studio', 'gather-grove-booking' ),
		];

		echo '<select name="' . esc_attr( self::OPTION_NAME . '[demo_nightly_cleanup]' ) . '"' . ( $by_const ? ' disabled' : '' ) . '>';
		foreach ( $choices as $val => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $val ),
				selected( $current, $val, false ),
				esc_html( $label )
			);
		}
		echo '</select>';

		if ( $by_const ) {
			echo '<p class="description">' . esc_html__( 'Overridden by the GATHER_GROVE_DEMO_RESET_NIGHTLY constant in wp-config.php and cannot be changed from here.', 'gather-grove-booking' ) . '</p>';
		} else {
			echo '<p class="description">'
				. esc_html__( 'Runs once daily, only while Demo Mode is on. “Purge visitor activity” removes just the demo-flagged records (bookings, guests, transactions made while Demo Mode is on) and never touches your real content — ideal for a public playground built on your own catalog. “Full reset” also regenerates the built-in sample studio.', 'gather-grove-booking' )
				. '</p>';
		}
	}

	// ---------------------------------------------------------------------------
	// Private helpers
	// ---------------------------------------------------------------------------

	/**
	 * @return array<string, mixed>
	 */
	private function get_options(): array {
		$stored = get_option( self::OPTION_NAME, [] );
		return is_array( $stored ) ? $stored : [];
	}
}
