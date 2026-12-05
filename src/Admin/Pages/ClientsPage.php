<?php
/**
 * Gather Grove Clients admin page.
 *
 * Renders the clients list and a tabbed client detail view. Both render
 * through Admin\Ui (cards, badges, purpose-built rows) since 1.159.0; every
 * AJAX handler, query, capability check and nonce is unchanged.
 *
 * Slugs:
 *   List   → admin.php?page=gg-booking-clients
 *   Detail → admin.php?page=gg-booking-clients&view=detail&user_id=X
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Pages;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Admin\Ui;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\BirthdayMonth;
use GatherGrove\Booking\Services\BalanceService;
use GatherGrove\Booking\Services\ClientService;
use GatherGrove\Booking\Services\FoundingCohortImport;
use GatherGrove\Booking\Services\NotificationService;
use GatherGrove\Booking\Services\OfflinePayment;
use GatherGrove\Booking\Services\PackageService;
use GatherGrove\Booking\Services\SessionCreditService;
use GatherGrove\Booking\Services\TransactionService;
use GatherGrove\Booking\Utilities\BookingAmountDisplay;
use GatherGrove\Booking\Utilities\Csv;
use GatherGrove\Booking\Utilities\CurrencyHelper;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Core\Identity\MemberDeletion;

// =============================================================================
// Page class
// =============================================================================

final class ClientsPage {

	/**
	 * Registers AJAX handlers. Called from Admin::init().
	 */
	public function init(): void {
		add_action( 'wp_ajax_gather_grove_admin_cancel_membership', [ $this, 'ajax_cancel_membership' ] );
		add_action( 'wp_ajax_gather_grove_admin_save_client_profile', [ $this, 'ajax_save_client_profile' ] );
		add_action( 'wp_ajax_gather_grove_admin_save_client_notes', [ $this, 'ajax_save_client_notes' ] );
		add_action( 'wp_ajax_gather_grove_refund_package_purchase',  [ $this, 'ajax_refund_package_purchase' ] );
		add_action( 'wp_ajax_gather_grove_expire_client_package',    [ $this, 'ajax_expire_client_package' ] );
		
		add_action( 'wp_ajax_gather_grove_refund_membership_charge', [ $this, 'ajax_refund_membership_charge' ] );
		add_action( 'wp_ajax_gather_grove_admin_add_client',         [ $this, 'ajax_add_client' ] );
		add_action( 'wp_ajax_gather_grove_admin_delete_client',      [ $this, 'ajax_delete_client' ] );
		add_action( 'wp_ajax_gather_grove_admin_credit_balance',     [ $this, 'ajax_credit_balance' ] );
		
		
		add_action( 'wp_ajax_gather_grove_admin_debit_balance',      [ $this, 'ajax_debit_balance' ] );
		add_action( 'wp_ajax_gather_grove_admin_redeem_gift_card',   [ $this, 'ajax_redeem_gift_card' ] );
		add_action( 'wp_ajax_gather_grove_admin_grant_session_credit', [ $this, 'ajax_grant_session_credit' ] );
		add_action( 'wp_ajax_gather_grove_adjust_package_sessions',  [ $this, 'ajax_adjust_package_sessions' ] );
		add_action( 'wp_ajax_gather_grove_admin_resend_verification', [ $this, 'ajax_resend_verification' ] );
		add_action( 'wp_ajax_gather_grove_household_add_dependent',  [ $this, 'ajax_household_add_dependent' ] );
		add_action( 'wp_ajax_gather_grove_household_link_member',    [ $this, 'ajax_household_link_member' ] );
		add_action( 'wp_ajax_gather_grove_household_unlink_member',  [ $this, 'ajax_household_unlink_member' ] );
		add_action( 'wp_ajax_gather_grove_household_set_supported', [ $this, 'ajax_household_set_supported' ] );
		add_action( 'wp_ajax_gather_grove_household_set_billed_separately', [ $this, 'ajax_household_set_billed_separately' ] );

		// Export CSV streams on admin_init, BEFORE the admin header prints —
		// from render() the download headers were already too late and the
		// CSV landed inside the admin page's HTML (fixed 1.261.0).
		add_action( 'admin_init', [ $this, 'maybe_stream_export' ] );
	}

	/**
	 * AJAX: save client profile fields from admin detail page.
	 */
	public function ajax_save_client_profile(): void {
		check_ajax_referer( 'gather_grove_admin_client_profile', 'nonce' );

		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_send_json_error(
				[ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ],
				403
			);
		}

		$user_id    = absint( $_POST['user_id'] ?? 0 );
		$first_name = sanitize_text_field( wp_unslash( $_POST['first_name'] ?? '' ) );
		$last_name  = sanitize_text_field( wp_unslash( $_POST['last_name'] ?? '' ) );
		$phone      = sanitize_text_field( wp_unslash( $_POST['phone'] ?? '' ) );
		$birthday   = sanitize_text_field( wp_unslash( $_POST['birthday'] ?? '' ) );
		if ( $birthday && ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $birthday ) ) {
			$birthday = '';
		}
		// A full date wins and sets the month; otherwise the Birthday month
		// select (shown when the studio greets by month, 1.178.0) is used.
		$birth_month = BirthdayMonth::from_date( $birthday )
			?? BirthdayMonth::sanitize( sanitize_text_field( wp_unslash( $_POST['birth_month'] ?? '' ) ) );
		$bio             = sanitize_textarea_field( wp_unslash( $_POST['bio'] ?? '' ) );
		$address_1       = sanitize_text_field( wp_unslash( $_POST['address_1'] ?? '' ) );
		$address_2       = sanitize_text_field( wp_unslash( $_POST['address_2'] ?? '' ) );
		$city            = sanitize_text_field( wp_unslash( $_POST['city'] ?? '' ) );
		$state           = sanitize_text_field( wp_unslash( $_POST['state'] ?? '' ) );
		$zip             = sanitize_text_field( wp_unslash( $_POST['zip'] ?? '' ) );
		$country         = sanitize_text_field( wp_unslash( $_POST['country'] ?? 'US' ) );
		$emergency_name  = sanitize_text_field( wp_unslash( $_POST['emergency_contact_name'] ?? '' ) );
		$emergency_phone = sanitize_text_field( wp_unslash( $_POST['emergency_contact_phone'] ?? '' ) );

		$target = $user_id ? get_userdata( $user_id ) : false;
		if ( ! $target ) {
			wp_send_json_error(
				[ 'message' => __( 'Client not found.', 'gather-grove-booking' ) ],
				404
			);
		}

		// The WordPress account's own name fields change only when the
		// account exists for the plugin's sake (every role a Gather Grove
		// role). For an account that also holds a WordPress role, only the
		// Gather Grove client record below is updated (wp.org Round 12).
		if ( \GatherGrove\Booking\Services\PluginAccounts::is_plugin_managed( $target ) ) {
			wp_update_user( [
				'ID'           => $user_id,
				'first_name'   => $first_name,
				'last_name'    => $last_name,
				'display_name' => trim( $first_name . ' ' . $last_name ) ?: $target->display_name,
			] );
		}

		// Custom client fields (v0.7.68 / rule 133). Pulls the studio-
		// defined schema, sanitizes per-type, and JSON-encodes. Empty
		// schema → empty array → stored as NULL (column default state).
		$custom_fields = self::sanitize_custom_fields_from_post();
		$custom_fields_json = empty( $custom_fields ) ? null : wp_json_encode( $custom_fields );

		// Custom client badges (v0.7.69 / rule 134). Assigned slugs are
		// whitelisted against the current schema by the sanitizer; empty
		// payload stays NULL so the column doesn't accumulate stale data.
		$badges = self::sanitize_badges_from_post();
		$badges_json = empty( $badges ) ? null : wp_json_encode( $badges );

		self::save_profile_row(
			$user_id,
			[
				'phone'                   => $phone,
				'birthday'                => $birthday ?: null,
				// The same fact as date_of_birth, which the household and
				// billing rules read — both columns always agree (rule 209).
				'date_of_birth'           => $birthday ?: null,
				'birth_month'             => $birth_month,
				'bio'                     => $bio,
				'address_1'               => $address_1,
				'address_2'               => $address_2,
				'city'                    => $city,
				'state'                   => $state,
				'zip'                     => $zip,
				'country'                 => $country,
				'emergency_contact_name'  => $emergency_name,
				'emergency_contact_phone' => $emergency_phone,
				'custom_fields'           => $custom_fields_json,
				'badges'                  => $badges_json,
			]
		);

		wp_send_json_success( [
			'message' => __( 'Profile saved.', 'gather-grove-booking' ),
		] );
	}

	/**
	 * Writes the admin profile form's columns onto a client's row.
	 *
	 * 🚨 **The format of each value is decided by its column, never by its
	 * position** (audit 2026-11 round two, R2-H2). This was a positional list
	 * one entry short of the columns: `date_of_birth` was written with the
	 * integer format meant for `birth_month`, so every admin profile save
	 * turned a client's date of birth into 0000-00-00 while `birthday` (what
	 * the screen shows) stayed right. Household and billing rules read
	 * `date_of_birth`.
	 *
	 * @param int                  $user_id The client's WordPress user id.
	 * @param array<string, mixed> $row     Column => value.
	 * @return bool Whether the write went through.
	 */
	public static function save_profile_row( int $user_id, array $row ): bool {
		global $wpdb;

		$integer_columns = [ 'birth_month' ];
		$formats         = [];
		foreach ( array_keys( $row ) as $column ) {
			$formats[] = in_array( $column, $integer_columns, true ) ? '%d' : '%s';
		}

		return false !== $wpdb->update( DbTables::clients(), $row, [ 'user_id' => $user_id ], $formats, [ '%d' ] );
	}

	/**
	 * AJAX: credit a client's balance from the admin Adjust Balance
	 * modal. Rule 126: amounts are positive; type field disambiguates
	 * direction. Admin manual adjustments are studio-driven so they
	 * bypass overdraft guards (i.e., a debit that goes negative is
	 * fine when the admin explicitly chose it).
	 */
	public function ajax_credit_balance(): void {
		$this->handle_balance_mutation( 'credit' );
	}

	/**
	 * AJAX: redeem a gift card code into THIS client's studio credit — the
	 * front desk's version of the client's own redeem box (1.182.0, spec
	 * D13), for the person at the counter holding a printed card. Same
	 * service, same locking, same audit row as a self-redeem.
	 */
	public function ajax_redeem_gift_card(): void {
		check_ajax_referer( 'gather_grove_admin_balance_action', 'nonce' );

		if ( ! current_user_can( 'gg_manage_bookings' ) && ! current_user_can( 'gg_manage_clients' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ], 403 );
		}

		$client_id = absint( $_POST['client_id'] ?? 0 );
		$code      = sanitize_text_field( wp_unslash( (string) ( $_POST['code'] ?? '' ) ) );
		if ( $client_id <= 0 || '' === trim( $code ) ) {
			wp_send_json_error( [ 'message' => __( 'Enter a gift card code.', 'gather-grove-booking' ) ], 400 );
		}

		$result = \GatherGrove\Booking\Services\GiftCardService::redeem( $code, $client_id );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( [ 'message' => $result->get_error_message() ], 400 );
		}

		$currency = (string) SettingsManager::get( 'general.currency', 'USD' );
		wp_send_json_success( [
			'message'           => sprintf(
				/* translators: 1: gift card amount, 2: new credit balance */
				__( '%1$s added. New studio credit: %2$s.', 'gather-grove-booking' ),
				CurrencyHelper::format( (float) $result['amount'], $currency ),
				CurrencyHelper::format( (float) $result['new_balance'], $currency )
			),
			'balance'           => (float) $result['new_balance'],
			'balance_formatted' => CurrencyHelper::format( (float) $result['new_balance'], $currency ),
		] );
	}

	/**
	 * AJAX: debit a client's balance from the admin Adjust Balance
	 * modal. See ajax_credit_balance() for the contract.
	 */
	public function ajax_debit_balance(): void {
		$this->handle_balance_mutation( 'debit' );
	}

	/**
	 * AJAX: re-send the email-verification message for a specific client
	 * (v0.7.64). Always-on regardless of the global verification setting —
	 * studios can hand-deliver a fresh link to a specific person even
	 * when auto-send is off. Nonce is per-client to prevent a stale nonce
	 * from sending to the wrong account.
	 */
	public function ajax_resend_verification(): void {
		$client_id = absint( $_POST['client_id'] ?? 0 );

		check_ajax_referer( 'gather_grove_admin_resend_verification_' . $client_id, 'nonce' );

		if ( ! current_user_can( 'gg_manage_bookings' ) && ! current_user_can( 'gg_manage_clients' ) ) {
			wp_send_json_error(
				[ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ],
				403
			);
		}

		if ( $client_id <= 0 ) {
			wp_send_json_error( [ 'message' => __( 'Invalid client ID.', 'gather-grove-booking' ) ], 400 );
		}

		if ( ClientService::is_email_verified( $client_id ) ) {
			wp_send_json_error(
				[ 'message' => __( "That client's email is already verified.", 'gather-grove-booking' ) ],
				400
			);
		}

		( new NotificationService() )->send_verification_email( $client_id );

		wp_send_json_success( [
			'message' => __( 'Verification email re-sent.', 'gather-grove-booking' ),
		] );
	}

	// ── Family & Household Accounts (Phase 0) ─────────────────────────────────

	/**
	 * Shared guard for the three household AJAX actions: verifies the nonce, the
	 * gg_clients.id from the request. Sends a JSON error + exits on any failure.
	 *
	 * Studio staff manage any client's household (cap is the authorization), so
	 * the payer client_id is taken from the request — unlike the frontend
	 * book-for-member path (Phase 1) which uses ClientService::can_manage().
	 */
	private function household_request_guard(): int {
		check_ajax_referer( 'gather_grove_household_manage', 'nonce' );

		if ( ! current_user_can( 'gg_manage_bookings' ) && ! current_user_can( 'gg_manage_clients' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ], 403 );
		}

		if ( ! ClientService::household_enabled() ) {
			// Neutral wording — this branch ships in the free build, where
			
			wp_send_json_error(
				[ 'message' => __( 'Family & Household Accounts is not enabled on this site.', 'gather-grove-booking' ) ],
				403
			);
		}

		$payer_client_id = absint( $_POST['payer_client_id'] ?? 0 );
		if ( $payer_client_id <= 0 ) {
			wp_send_json_error( [ 'message' => __( 'Invalid payer.', 'gather-grove-booking' ) ], 400 );
		}

		return $payer_client_id;
	}

	/**
	 * Maps a ClientService WP_Error onto a JSON error response (honouring its
	 * `status` data), or returns void to let the caller send success.
	 */
	private function household_send_error( \WP_Error $error ): void {
		$status = (int) ( $error->get_error_data()['status'] ?? 400 );
		wp_send_json_error( [ 'message' => $error->get_error_message() ], $status > 0 ? $status : 400 );
	}

	public function ajax_household_add_dependent(): void {
		// The guard verifies this too; repeating it here keeps the nonce beside the reads below.
		check_ajax_referer( 'gather_grove_household_manage', 'nonce' );
		$payer = $this->household_request_guard();

		$name = sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) );
		$dob  = sanitize_text_field( wp_unslash( $_POST['date_of_birth'] ?? '' ) );

		$result = ClientService::create_dependent( $payer, $name, [
			'date_of_birth'     => $dob,
			'billed_separately' => $this->is_flag_on( sanitize_text_field( wp_unslash( $_POST['billed_separately'] ?? '' ) ) ),
		] );
		if ( is_wp_error( $result ) ) {
			$this->household_send_error( $result );
		}

		wp_send_json_success( [
			'member_client_id' => (int) $result,
			'message'          => __( 'Household member added.', 'gather-grove-booking' ),
		] );
	}

	public function ajax_household_link_member(): void {
		// The guard verifies this too; repeating it here keeps the nonce beside the reads below.
		check_ajax_referer( 'gather_grove_household_manage', 'nonce' );
		$payer = $this->household_request_guard();

		$email = sanitize_email( wp_unslash( $_POST['email'] ?? '' ) );

		// Three answers (1.240.0): '' = Automatic — no staff choice, so the
		// link stamps an adult billed separately and leaves a child to the
		// site default; '1' / '0' = the choice staff made.
		$billed_raw = strtolower( trim( sanitize_text_field( wp_unslash( $_POST['billed_separately'] ?? '' ) ) ) );
		$billed     = '' === $billed_raw ? null : $this->is_flag_on( $billed_raw );

		$result = ClientService::link_existing_adult( $payer, $email, $billed );
		if ( is_wp_error( $result ) ) {
			$this->household_send_error( $result );
		}

		wp_send_json_success( [
			'member_client_id' => (int) $result,
			'message'          => __( 'Member linked to the household.', 'gather-grove-booking' ),
		] );
	}

	public function ajax_household_unlink_member(): void {
		// The guard verifies this too; repeating it here keeps the nonce beside the reads below.
		check_ajax_referer( 'gather_grove_household_manage', 'nonce' );
		$payer = $this->household_request_guard();

		$member = absint( $_POST['member_client_id'] ?? 0 );

		$result = ClientService::unlink_member( $payer, $member );
		if ( is_wp_error( $result ) ) {
			$this->household_send_error( $result );
		}

		wp_send_json_success( [
			'message' => __( 'Member removed from the household.', 'gather-grove-booking' ),
		] );
	}

	/**
	 * Records (or clears) that the household books for a linked adult —
	 * supported adults, 1.168.0, spec §12.
	 *
	 * 🚨 This is the ONLY path by which anyone other than the person
	 * themselves can set this, and it exists because it is the path that
	 * matters in practice: a day programme or self-direction provider holds
	 * the agreements, and the front desk sets the household up for a
	 * participant who will often never open the portal. The studio is
	 * accountable for that paperwork — the software's job is to record what
	 * they tell it, log who told it, and let the person themselves revoke it
	 * from their own account at any time.
	 *
	 * `$staff_override = true` is passed HERE, after the shared guard has
	 * checked the nonce, the `gg_manage_bookings`/`gg_manage_clients`
	 */
	public function ajax_household_set_supported(): void {
		// The guard verifies this too; repeating it here keeps the nonce beside the reads below.
		check_ajax_referer( 'gather_grove_household_manage', 'nonce' );
		$this->household_request_guard();

		$member    = absint( $_POST['member_client_id'] ?? 0 );
		$supported = ! empty( $_POST['supported'] ) && 'false' !== $_POST['supported'] && '0' !== $_POST['supported'];

		$result = ClientService::set_member_supported( 0, $member, $supported, true );
		if ( is_wp_error( $result ) ) {
			$this->household_send_error( $result );
		}

		wp_send_json_success( [
			'supported' => $supported,
			'message'   => $supported
				? __( 'The household can now book for this person.', 'gather-grove-booking' )
				: __( 'The household can no longer book for this person.', 'gather-grove-booking' ),
		] );
	}

	/**
	 * "Billed separately" (1.238.0) — whether a household member's billing
	 * emails, reminders and payment events go to them or to the payer, and
	 * (1.240.0) whose account pays for memberships started from now on.
	 * Staff path: the shared guard checks the nonce, the `gg_manage_bookings`
	 * the member belongs to the posted payer. A running membership is never
	 * moved by it.
	 */
	public function ajax_household_set_billed_separately(): void {
		// The guard verifies this too; repeating it here keeps the nonce beside the reads below.
		check_ajax_referer( 'gather_grove_household_manage', 'nonce' );
		$payer = $this->household_request_guard();

		$member  = absint( $_POST['member_client_id'] ?? 0 );
		$enabled = $this->is_flag_on( sanitize_text_field( wp_unslash( $_POST['billed_separately'] ?? '' ) ) );

		$result = ClientService::set_member_billed_separately( $payer, $member, $enabled );
		if ( is_wp_error( $result ) ) {
			$this->household_send_error( $result );
		}

		wp_send_json_success( [
			'billed_separately' => $enabled,
			'message'           => $enabled
				? __( 'Billing emails and reminders now go to this person.', 'gather-grove-booking' )
				: __( 'Billing emails and reminders now go to the household payer.', 'gather-grove-booking' ),
		] );
	}

	/**
	 * Reads a checkbox-style boolean: '1' / 'true' / 'on' / 'yes' are on;
	 * '', '0', 'false' and anything else are off — so a revoke can never
	 * read as a grant.
	 */
	private function is_flag_on( string $raw ): bool {
		return in_array( strtolower( trim( $raw ) ), [ '1', 'true', 'on', 'yes' ], true );
	}

	/**
	 * Shared credit/debit AJAX handler. Both endpoints share the same
	 * nonce + capability + payload shape — only the BalanceService
	 * method differs.
	 *
	 * @param string $direction 'credit' | 'debit'.
	 */
	private function handle_balance_mutation( string $direction ): void {
		check_ajax_referer( 'gather_grove_admin_balance_action', 'nonce' );

		if ( ! current_user_can( 'gg_manage_bookings' ) && ! current_user_can( 'gg_manage_clients' ) ) {
			wp_send_json_error(
				[ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ],
				403
			);
		}

		$client_id = absint( $_POST['client_id'] ?? 0 );
		$amount    = floatval( wp_unslash( $_POST['amount'] ?? 0 ) );
		$reason    = sanitize_text_field( wp_unslash( $_POST['reason'] ?? '' ) );

		if ( $client_id <= 0 ) {
			wp_send_json_error( [ 'message' => __( 'Invalid client ID.', 'gather-grove-booking' ) ], 400 );
		}
		if ( $amount <= 0 ) {
			wp_send_json_error( [ 'message' => __( 'Amount must be greater than zero.', 'gather-grove-booking' ) ], 400 );
		}

		$result = 'credit' === $direction
			? BalanceService::credit( $client_id, $amount, $reason, [ 'source' => 'admin_manual' ] )
			: BalanceService::debit( $client_id, $amount, $reason, [
				'source'          => 'admin_manual',
				// Admin manual debits are explicit overrides — allow
				// negative balances. The "book now, pay later"
				// public-booking path (Stage 2.D) will gate on this
				// flag at the class level.
				'allow_overdraft' => true,
			] );

		if ( 'ok' !== ( $result['status'] ?? '' ) ) {
			wp_send_json_error( [ 'message' => $result['message'] ?? '' ], 400 );
		}

		// Rule 187: the client is told their credit changed (one email) —
		// unless staff ticked "Don't email the client" (rule 188): then
		// nothing at all, and the silence is logged.
		if ( \GatherGrove\Booking\Services\AccountNotice::quiet_requested( $_POST ) ) {
			\GatherGrove\Booking\Services\AccountNotice::staff_silenced( \GatherGrove\Booking\Services\AccountNotice::CREDIT, $client_id, (int) $result['transaction_id'], 'transaction' );
		} else {
			\GatherGrove\Booking\Services\AccountNotice::credit_adjusted( $client_id, $direction, $amount, (float) $result['balance'], $reason );
		}

		$currency = (string) SettingsManager::get( 'general.currency', 'USD' );

		wp_send_json_success( [
			'message'           => $result['message'],
			'balance'           => (float) $result['balance'],
			'balance_formatted' => CurrencyHelper::format( (float) $result['balance'], $currency ),
			'transaction_id'    => (int) $result['transaction_id'],
		] );
	}

	/**
	 * AJAX: manually grant a session-credit lot from the client detail page
	 * (spec §7 — manual admin-grant UI, the 1.0 minimum). Server-enforces
	 * gg_manage_bookings. source = 'admin_grant', source_ref = granting admin's
	 * user id (no idempotency collapsing across separate admin grants — each
	 * deliberate grant gets its own ref so distinct grants stack).
	 */
	public function ajax_grant_session_credit(): void {
		check_ajax_referer( 'gather_grove_admin_session_credit_action', 'nonce' );

		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ], 403 );
		}

		$client_id     = absint( $_POST['client_id'] ?? 0 );
		$class_type_id = absint( $_POST['class_type_id'] ?? 0 );
		$count         = absint( $_POST['count'] ?? 0 );
		$expires_raw   = sanitize_text_field( wp_unslash( $_POST['expires_at'] ?? '' ) );

		if ( $client_id <= 0 ) {
			wp_send_json_error( [ 'message' => __( 'Invalid client ID.', 'gather-grove-booking' ) ], 400 );
		}
		if ( $class_type_id <= 0 ) {
			wp_send_json_error( [ 'message' => __( 'Please choose a class type.', 'gather-grove-booking' ) ], 400 );
		}
		if ( $count <= 0 ) {
			wp_send_json_error( [ 'message' => __( 'Count must be at least 1.', 'gather-grove-booking' ) ], 400 );
		}

		// Normalise an optional Y-m-d date to a UTC end-of-day datetime; reject
		// a malformed value rather than silently granting a never-expiring lot.
		$expires_at = null;
		if ( '' !== $expires_raw ) {
			if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $expires_raw ) ) {
				wp_send_json_error( [ 'message' => __( 'Invalid expiry date.', 'gather-grove-booking' ) ], 400 );
			}
			$expires_at = $expires_raw . ' 23:59:59';
		}

		// Per-admin, per-action ref so repeated explicit grants stack (the
		// idempotency guard is for re-fired sync events, not manual grants).
		$source_ref = 'admin:' . get_current_user_id() . ':' . time();

		$lot_id = SessionCreditService::grant(
			$client_id,
			$class_type_id,
			$count,
			SessionCreditService::SOURCE_ADMIN_GRANT,
			$source_ref,
			$expires_at
		);

		if ( $lot_id <= 0 ) {
			wp_send_json_error( [ 'message' => __( 'Could not grant session credits.', 'gather-grove-booking' ) ], 400 );
		}

		// Rule 187: the client is told credits were added (one email) —
		// unless staff ticked "Don't email the client" (rule 188).
		$type_term = get_term( $class_type_id );
		if ( \GatherGrove\Booking\Services\AccountNotice::quiet_requested( $_POST ) ) {
			\GatherGrove\Booking\Services\AccountNotice::staff_silenced( \GatherGrove\Booking\Services\AccountNotice::SESSIONS, $client_id, $lot_id, 'session_credit' );
		} else {
			\GatherGrove\Booking\Services\AccountNotice::sessions_adjusted(
				$client_id,
				'granted',
				[
					'name'       => $type_term instanceof \WP_Term ? html_entity_decode( (string) $type_term->name, ENT_QUOTES ) : '',
					'count'      => $count,
					'expires'    => '' !== $expires_raw ? $expires_raw : '',
					'related_id' => $lot_id,
				]
			);
		}

		wp_send_json_success( [
			'message' => __( 'Session credits granted.', 'gather-grove-booking' ),
			'lot_id'  => $lot_id,
			'balance' => SessionCreditService::balance_for( $client_id, $class_type_id ),
		] );
	}

	/**
	 * AJAX: save internal client notes + tags.
	 */
	public function ajax_save_client_notes(): void {
		check_ajax_referer( 'gather_grove_admin_client_notes', 'nonce' );

		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_send_json_error(
				[ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ],
				403
			);
		}

		$user_id = absint( $_POST['user_id'] ?? 0 );
		$notes   = sanitize_textarea_field( wp_unslash( $_POST['internal_notes'] ?? '' ) );
		$tags    = sanitize_text_field( wp_unslash( $_POST['internal_tags'] ?? '' ) );

		if ( ! $user_id ) {
			wp_send_json_error(
				[ 'message' => __( 'Invalid client.', 'gather-grove-booking' ) ],
				400
			);
		}

		global $wpdb;
		$wpdb->update(
			DbTables::clients(),
			[
				'internal_notes' => $notes,
				'internal_tags'  => $tags,
			],
			[ 'user_id' => $user_id ],
			[ '%s', '%s' ],
			[ '%d' ]
		);

		// Desk notes are shared with Front Desk (DeskNotes); only written when sent.
		if ( isset( $_POST['desk_notes'] ) ) {
			$client_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE user_id = %d', DbTables::clients(), $user_id ) );
			if ( $client_id > 0 ) {
				\GatherGrove\Booking\Services\DeskNotes::save( $client_id, sanitize_textarea_field( wp_unslash( $_POST['desk_notes'] ) ) );
			}
		}

		wp_send_json_success( [
			'message' => __( 'Notes saved.', 'gather-grove-booking' ),
		] );
	}

	/**
	 * AJAX handler: admin-initiated immediate membership cancellation.
	 */
	public function ajax_cancel_membership(): void {
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ?? '' ) ), 'gather_grove_cancel_membership' ) ) {
			wp_send_json_error( [ 'message' => esc_html__( 'Security check failed.', 'gather-grove-booking' ) ] );
		}

		if ( ! current_user_can( 'gg_manage_clients' ) ) {
			wp_send_json_error( [ 'message' => esc_html__( 'Permission denied.', 'gather-grove-booking' ) ] );
		}

		$client_package_id = absint( $_POST['client_package_id'] ?? 0 );
		if ( ! $client_package_id ) {
			wp_send_json_error( [ 'message' => esc_html__( 'Invalid membership.', 'gather-grove-booking' ) ] );
		}

		
		// the free WordPress.org build; memberships don't exist there. Neutral
		// wording — this negated guard IS the free-build path (wp.org Round 9).
					wp_send_json_error( [ 'message' => esc_html__( 'Memberships are not available on this site.', 'gather-grove-booking' ) ] );
		

		
		// strips it from the free build (the negated guard above dies there).
		
	}

	/**
	 * AJAX: create a new client from the Clients list page modal.
	 *
	 * Creates (or reuses) a WP user, ensures a gg_clients row exists with
	 * is_guest = 0, then returns the detail-view URL for redirect.
	 */
	public function ajax_add_client(): void {
		check_ajax_referer( 'gather_grove_add_client', 'nonce' );

		if ( ! current_user_can( 'gg_manage_clients' ) ) {
			wp_send_json_error(
				[ 'message' => esc_html__( 'Permission denied.', 'gather-grove-booking' ) ],
				403
			);
		}

		$first_name = sanitize_text_field( wp_unslash( $_POST['first_name'] ?? '' ) );
		$last_name  = sanitize_text_field( wp_unslash( $_POST['last_name'] ?? '' ) );
		$email      = sanitize_email( wp_unslash( $_POST['email'] ?? '' ) );
		$phone      = sanitize_text_field( wp_unslash( $_POST['phone'] ?? '' ) );

		if ( '' === $first_name || '' === $last_name ) {
			wp_send_json_error(
				[ 'message' => esc_html__( 'First name and last name are required.', 'gather-grove-booking' ) ],
				400
			);
		}

		if ( '' === $email || ! is_email( $email ) ) {
			wp_send_json_error(
				[ 'message' => esc_html__( 'Please enter a valid email address.', 'gather-grove-booking' ) ],
				400
			);
		}

		global $wpdb;
		$clients_t = DbTables::clients();

		$existing_user = get_user_by( 'email', $email );

		if ( $existing_user ) {
			$user_id = (int) $existing_user->ID;
		} else {
			$username = sanitize_user( $email, true );
			if ( username_exists( $username ) ) {
				$username = $username . '-' . wp_generate_password( 4, false, false );
			}
			$password = wp_generate_password( 16 );

			$new_user_id = wp_create_user( $username, $password, $email );

			if ( is_wp_error( $new_user_id ) ) {
				wp_send_json_error(
					[ 'message' => $new_user_id->get_error_message() ],
					500
				);
			}

			$user_id = (int) $new_user_id;
		}

		wp_update_user( [
			'ID'           => $user_id,
			'first_name'   => $first_name,
			'last_name'    => $last_name,
			'display_name' => trim( $first_name . ' ' . $last_name ) ?: $email,
		] );

		$wp_user = new \WP_User( $user_id );
		if ( ! in_array( 'gg_client', (array) $wp_user->roles, true ) ) {
			$wp_user->add_role( 'gg_client' );
		}

		( new \GatherGrove\Booking\Services\ClientService() )->get_or_create( $user_id, false, 'admin_invite' );

		// If the existing client row was a guest, promote it and sync contact fields.
		$update_data  = [ 'is_guest' => 0 ];
		$update_format = [ '%d' ];
		if ( '' !== $phone ) {
			$update_data['phone']   = $phone;
			$update_format[]        = '%s';
		}
		$update_data['name']   = trim( $first_name . ' ' . $last_name ) ?: $email;
		$update_format[]       = '%s';

		// Custom client fields (v0.7.68 / rule 133) — if the Add Client
		// modal collected any studio-defined values, JSON-encode and
		// persist alongside the standard fields.
		$custom_fields = self::sanitize_custom_fields_from_post();
		if ( ! empty( $custom_fields ) ) {
			$update_data['custom_fields'] = wp_json_encode( $custom_fields );
			$update_format[]              = '%s';
		}

		$wpdb->update(
			$clients_t,
			$update_data,
			[ 'user_id' => $user_id ],
			$update_format,
			[ '%d' ]
		);

		// Send the studio-branded account-handoff email so the new client can
		// set their password. GuestAccountWelcomeEmail mirrors WP's password-
		// setup link shape but uses the plugin's branded layout + sender
		// (rather than WordPress's sterile "Login Details" copy sent from the
		// wordpress@ system address).
		if ( ! $existing_user ) {
			( new \GatherGrove\Booking\Notifications\GuestAccountWelcomeEmail( $user_id ) )->send();
		}

		\GatherGrove\Booking\Utilities\Logger::info( 'Admin created client', [
			'user_id' => $user_id,
			'email'   => $email,
		] );

		$redirect_url = add_query_arg(
			[
				'page'    => 'gg-booking-clients',
				'view'    => 'detail',
				'user_id' => $user_id,
			],
			admin_url( 'admin.php' )
		);

		wp_send_json_success( [
			'message'      => esc_html__( 'Client created.', 'gather-grove-booking' ),
			'redirect_url' => $redirect_url,
		] );
	}

	/**
	 * AJAX: delete a client from the Clients list page.
	 *
	 * Unlinks the gg_clients row from the account (`user_id` → NULL, the same
	 * state UserSyncService leaves on any user deletion) and keeps it, so
	 * bookings, packages, transactions, waivers and household links all still
	 * point at a row with the person's name and email (rules 11, 35 — rule
	 * 204). Then deletes the WP user when it exists only for the plugin,
	 * after core's "before you delete" check (rule 216): a hard stop refuses,
	 * a warning (a live membership that the deletion cancels) needs a second
	 * click (`confirmed`). When the account is kept, a membership still
	 * billing the card refuses instead — no deletion would cancel it.
	 * Administrators cannot be deleted through this endpoint.
	 */
	public function ajax_delete_client(): void {
		$user_id = absint( $_POST['user_id'] ?? 0 );

		check_ajax_referer( 'gather_grove_delete_client_' . $user_id, 'nonce' );

		if ( ! current_user_can( 'gg_manage_clients' ) ) {
			wp_send_json_error(
				[ 'message' => esc_html__( 'Permission denied.', 'gather-grove-booking' ) ],
				403
			);
		}

		if ( $user_id <= 0 ) {
			wp_send_json_error(
				[ 'message' => esc_html__( 'Invalid client.', 'gather-grove-booking' ) ],
				400
			);
		}

		$user = get_userdata( $user_id );
		if ( ! $user ) {
			wp_send_json_error(
				[ 'message' => esc_html__( 'Client not found.', 'gather-grove-booking' ) ],
				404
			);
		}

		if ( in_array( 'administrator', (array) $user->roles, true ) ) {
			wp_send_json_error(
				[ 'message' => esc_html__( 'Administrator accounts cannot be deleted.', 'gather-grove-booking' ) ],
				403
			);
		}

		global $wpdb;

		// This endpoint removes CLIENTS. An account with no client record is
		// not ours to touch, whatever roles it holds (wp.org Round 12).
		$client_row_id = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT id FROM %i WHERE user_id = %d LIMIT 1', DbTables::clients(), $user_id )
		);
		if ( $client_row_id <= 0 ) {
			wp_send_json_error(
				[ 'message' => esc_html__( 'Client not found.', 'gather-grove-booking' ) ],
				404
			);
		}

		// The WordPress account itself goes only when it exists for the
		// plugin's sake — every role on it is a Gather Grove role. An account
		// that also holds a WordPress role (editor, author, subscriber, …) keeps
		// its login; only the Gather Grove client record is removed, and the
		// WordPress Users screen remains the one place such an account can be
		// deleted.
		$delete_account = \GatherGrove\Booking\Services\PluginAccounts::is_plugin_managed( $user );

		if ( ! $delete_account ) {
			// The login stays, so no deletion event will cancel anything: a
			// membership or payment plan still billing through Stripe must be
			// cancelled first (Memberships tab), or it would keep charging an
			// account that no longer has a client record.
			if ( [] !== \GatherGrove\Booking\Services\MemberDeletionGuard::billing_rows( $client_row_id ) ) {
				wp_send_json_error(
					[ 'message' => esc_html__( 'This client has a membership or payment plan that is still charging their card. Cancel it on their Memberships tab first, then delete the client.', 'gather-grove-booking' ) ],
					409
				);
			}

			// Keep the client row (rule 11) and unlink it from the account.
			// Every table keys on gg_clients.id (rule 35), so history stays
			// attached to the person's name and email.
			$wpdb->update(
				DbTables::clients(),
				[ 'user_id' => null ],
				[ 'id' => $client_row_id ],
				[ '%d' ],
				[ '%d' ]
			);

			\GatherGrove\Booking\Utilities\Logger::info( 'Client record removed by admin; WordPress account kept (holds non-plugin roles)', [
				'user_id'    => $user_id,
				'removed_by' => get_current_user_id(),
			] );

			wp_send_json_success( [
				'message' => esc_html__( 'Client record removed. The WordPress account was kept because it also has a WordPress role; delete it from Users if that is what you want.', 'gather-grove-booking' ),
			] );
		}

		// Before you delete (core 0.82.0, rule 216): every plugin says what
		// deleting this member ends. A hard stop refuses; a warning — a live
		// membership that will be cancelled, studio credit — is shown in the
		// modal and the person confirms once more.
		$found = MemberDeletion::blockers( $user_id, [ 'surface' => 'booking.clients' ] );
		$hard  = MemberDeletion::hard( $found );
		if ( [] !== $hard ) {
			wp_send_json_error(
				[ 'message' => esc_html( implode( ' ', array_column( $hard, 'message' ) ) ) ],
				409
			);
		}
		$confirmed = ! empty( $_POST['confirmed'] );
		if ( [] !== $found && ! $confirmed ) {
			wp_send_json_error(
				[
					'needs_confirm' => true,
					'warnings'      => array_map( 'esc_html', array_column( $found, 'message' ) ),
					'message'       => esc_html__( 'Deleting this client also does the following. Delete anyway?', 'gather-grove-booking' ),
				],
				409
			);
		}

		// The account goes; core's member/deleting runs first (memberships
		// cancelled, consent refusals copied), then member/deleted seals the
		// client row (unlinked, member_deleted_at) — rules 11, 35, 216: every
		// booking, payment and household link stays on the person's name.
		// Before 1.247.1 this nulled bookings WHERE client_id = <WP user id>
		// — another client's bookings — and then deleted the row. Authored
		// content is reassigned to the acting user (a client-only account has
		// none; this is a guard).
		MemberDeletion::delete( $user_id, [
			'reason'      => MemberDeletion::REASON_ADMIN_DELETE,
			'reassign_to' => get_current_user_id(),
		] );

		\GatherGrove\Booking\Utilities\Logger::info( 'Client deleted by admin', [
			'deleted_user_id' => $user_id,
			'deleted_by'      => get_current_user_id(),
		] );

		wp_send_json_success( [
			'message' => esc_html__( 'Client deleted.', 'gather-grove-booking' ),
		] );
	}

	/**
	 * Renders the Clients list or detail view depending on GET params.
	 */
	public function render(): void {
		if ( ! current_user_can( 'gg_manage_clients' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'gather-grove-booking' ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$view    = sanitize_key( wp_unslash( $_GET['view'] ?? '' ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$user_id = absint( $_GET['user_id'] ?? 0 );

		if ( 'detail' === $view && $user_id > 0 ) {
			$this->render_detail( $user_id );
			return;
		}

		$this->render_list();
	}

	// ── CSV export ───────────────────────────────────────────────────────────

	/**
	 * Export CSV's entry point, on admin_init — before any output, so the
	 * download's headers can be sent. Routing values are read first; the
	 * nonce, then the capability, are checked before anything else.
	 */
	public function maybe_stream_export(): void {
		// phpcs:disable WordPress.Security.NonceVerification -- routing only; the nonce is verified below.
		if ( 'gg-booking-clients' !== sanitize_key( wp_unslash( $_GET['page'] ?? '' ) ) ) {
			return;
		}
		if ( empty( $_POST['gather_grove_export_clients'] ) ) {
			return;
		}
		// phpcs:enable WordPress.Security.NonceVerification

		check_admin_referer( 'gather_grove_export_clients', 'gg_export_clients_nonce' );

		if ( ! current_user_can( 'gg_manage_clients' ) ) {
			wp_die( esc_html__( 'You do not have permission to export clients.', 'gather-grove-booking' ), 403 );
		}

		$this->stream_clients_csv();
	}

	/**
	 * Streams the current client list (respecting active search / filter) as CSV.
	 *
	 * Must run before any output. Terminates the request via exit.
	 */
	private function stream_clients_csv(): void {
		global $wpdb;

		// The export form posts the list's search / filter as hidden fields.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified in maybe_stream_export(); sanitised key by key in filter_values().
		[ $like, $has_package, $has_credit, $guests_only, $hide_staff, $missing_dob, $owes_ids, $cf_ids ] = $this->filter_values( wp_unslash( $_POST ) );

		// Same fixed WHERE/HAVING shape as query_clients().
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT u.ID, u.display_name, u.user_email,
			        gc.phone, gc.is_guest, gc.studio_credit_balance,
			        gc.internal_tags, gc.created_at, gc.custom_fields,
			        COUNT( DISTINCT cp.id ) AS package_count,
			        MAX( b.created_at )    AS last_booking
			 FROM {$wpdb->users} u
			 INNER JOIN %i gc ON gc.user_id = u.ID
			 LEFT JOIN %i cp
			   ON cp.client_id = gc.id AND cp.status IN ( 'active', 'pending' )
			 LEFT JOIN %i b ON b.client_id = gc.id
			 WHERE gc.id IS NOT NULL
			   AND ( %s = '' OR ( u.display_name LIKE %s OR u.user_email LIKE %s OR FIND_IN_SET( gc.id, %s ) > 0 ) )
			   AND ( %d = 0 OR gc.studio_credit_balance > 0 )
			   AND ( %s = '' OR FIND_IN_SET( gc.id, %s ) > 0 )
			   AND ( %d = 0 OR gc.is_guest = 1 )
			   AND ( %d = 0 OR ( gc.household_parent_id IS NOT NULL AND ( gc.date_of_birth IS NULL OR gc.date_of_birth = '0000-00-00' ) AND gc.household_manager = 0 AND gc.household_supported = 0 AND ( gc.household_billed_separately IS NULL OR gc.household_billed_separately = 0 ) ) )
			   AND ( %d = 0 OR u.ID NOT IN (
			         SELECT user_id FROM {$wpdb->usermeta}
			         WHERE meta_key = %s
			           AND ( meta_value LIKE %s OR meta_value LIKE %s )
			       ) )
			 GROUP BY u.ID
			 HAVING ( %d = 0 OR COUNT( DISTINCT cp.id ) > 0 )
			 ORDER BY u.display_name ASC",
			[
				DbTables::clients(),
				DbTables::client_packages(),
				DbTables::bookings(),
				$like, $like, $like, $cf_ids,
				$has_credit,
				$owes_ids, $owes_ids,
				$guests_only,
				$missing_dob,
				$hide_staff, $wpdb->prefix . 'capabilities', '%"administrator"%', '%"gg_instructor"%',
				$has_package,
			]
		) );

		if ( ! is_array( $rows ) ) {
			$rows = [];
		}

		// One user-cache fill for the whole export — the per-row
		// get_userdata() (roles → Type column) below is then a cache hit
		// instead of 1–2 queries per client across the entire table.
		if ( function_exists( 'cache_users' ) ) {
			cache_users( array_map( static fn( object $r ): int => (int) $r->ID, $rows ) );
		}

		$header = [
			__( 'Name', 'gather-grove-booking' ),
			__( 'Email', 'gather-grove-booking' ),
			__( 'Phone', 'gather-grove-booking' ),
			__( 'Type', 'gather-grove-booking' ),
			__( 'Active Packages', 'gather-grove-booking' ),
			__( 'Studio Credit', 'gather-grove-booking' ),
			__( 'Tags', 'gather-grove-booking' ),
			_x( 'Joined', 'date the client signed up', 'gather-grove-booking' ),
		];

		// 1.287.0 (rule 248): every custom field, after the fixed columns,
		// so a membership card number leaves with the client list.
		$cf_fields = \GatherGrove\Booking\Services\ClientCustomFields::schema();
		foreach ( $cf_fields as $cf_field ) {
			$header[] = (string) ( $cf_field['label'] ?? '' );
		}

		$lines = static function () use ( $rows, $cf_fields ): \Generator {
			foreach ( $rows as $row ) {
				$joined = '';
				if ( ! empty( $row->created_at ) && '0000-00-00 00:00:00' !== $row->created_at ) {
					$joined = substr( (string) $row->created_at, 0, 10 );
				}

				$type = __( 'Client', 'gather-grove-booking' );
				if ( ! empty( $row->is_guest ) ) {
					$type = __( 'Guest', 'gather-grove-booking' );
				} else {
					$user = get_userdata( absint( $row->ID ) );
					if ( $user ) {
						$roles = (array) $user->roles;
						if ( in_array( 'administrator', $roles, true ) ) {
							$type = __( 'Admin', 'gather-grove-booking' );
						} elseif ( in_array( 'gg_instructor', $roles, true ) ) {
							$type = __( 'Instructor', 'gather-grove-booking' );
						}
					}
				}

				yield [
					(string) ( $row->display_name ?? '' ),
					(string) ( $row->user_email ?? '' ),
					(string) ( $row->phone ?? '' ),
					$type,
					(int) ( $row->package_count ?? 0 ),
					(string) ( $row->studio_credit_balance ?? '0.00' ),
					(string) ( $row->internal_tags ?? '' ),
					$joined,
					...array_values( \GatherGrove\Booking\Services\ClientCustomFields::display_values( $row->custom_fields ?? null, $cf_fields ) ),
				];
			}
		};

		// Same file as before (columns, rows, name); the BOM lets Excel read
		// accented names. Csv::stream neutralises every cell and exits.
		Csv::stream( 'clients-' . gmdate( 'Y-m-d' ) . '.csv', $header, $lines(), true );
	}

	// ── List view ────────────────────────────────────────────────────────────

	/** Allowed client filter values. */
	private const ALLOWED_FILTERS = [
		'all',
		'has_package',
		'has_credit',
		'guests_only',
		'hide_staff',
		'missing_birthday',
		'owes_money',
	];

	/** Rows per page on the list screen. */
	private const PER_PAGE = 25;

	private function render_list(): void {
		$per_page    = self::PER_PAGE;
		$page        = Ui::page_number();
		$date_format = SettingsManager::get( 'general.date_format', get_option( 'date_format', 'F j, Y' ) );
		$currency    = SettingsManager::get( 'general.currency', 'USD' );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$current_search = sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$current_filter = sanitize_text_field( wp_unslash( $_GET['client_filter'] ?? 'all' ) );
		if ( ! in_array( $current_filter, self::ALLOWED_FILTERS, true ) ) {
			$current_filter = 'all';
		}

		// The base URL carries every current filter so sort links and the
		// pager keep them; page/sort args are added by the helpers.
		$base_args = [ 'page' => 'gg-booking-clients' ];
		if ( '' !== $current_search ) {
			$base_args['s'] = $current_search;
		}
		if ( 'all' !== $current_filter ) {
			$base_args['client_filter'] = $current_filter;
		}
		$base_url = add_query_arg( $base_args, admin_url( 'admin.php' ) );

		$sort = Ui::sort_state( [ 'display_name', 'user_registered' ], 'user_registered', 'desc', $base_url );

		[ $total, $items ] = $this->query_clients( $sort, $per_page, ( $page - 1 ) * $per_page );

		$is_empty_state = empty( $items )
			&& '' === $current_search
			&& 'all' === $current_filter;

		$add_nonce = wp_create_nonce( 'gather_grove_add_client' );

		// The Add Client button opens the modal (gather-grove-admin.js looks
		// it up by id, so it renders exactly once per page — here or in the
		// empty state below).
		$add_button = static function ( string $label, string $class ) use ( $add_nonce ): string {
			return sprintf(
				'<a href="#" id="gg-booking-add-client-btn" class="%s" data-nonce="%s">%s</a>',
				esc_attr( $class ),
				esc_attr( $add_nonce ),
				esc_html( $label )
			);
		};

		Ui::page_open(
			__( 'Clients', 'gather-grove-booking' ),
			$is_empty_state ? '' : $add_button( __( 'Add Client', 'gather-grove-booking' ), 'page-title-action' ),
			$is_empty_state ? null : $total,
			__( 'Everyone with a client record — created automatically by a booking or purchase, or added here by hand.', 'gather-grove-booking' )
		);

		

		if ( $is_empty_state ) {
			Ui::empty_state(
				__( 'No clients yet.', 'gather-grove-booking' ),
				__( 'Clients are created automatically when someone books a class. You can also add one manually to get started.', 'gather-grove-booking' ),
				$add_button( __( 'Add Your First Client', 'gather-grove-booking' ), 'button button-primary' ),
				'👥'
			);
		} else {
			$this->render_list_card( $items, $total, $per_page, $page, $sort, $base_url, $current_search, $current_filter, $date_format, $currency );
		}

		$this->render_add_client_modal();
		$this->render_delete_client_modal();

		Ui::page_close();
	}

	/**
	 * The list card: an Export CSV form in the head, the search + filter
	 * toolbar, the rows and the pager.
	 *
	 * @param array<int, object> $items
	 * @param array<string, string> $sort From {@see Ui::sort_state()}.
	 */
	private function render_list_card(
		array $items,
		int $total,
		int $per_page,
		int $page,
		array $sort,
		string $base_url,
		string $current_search,
		string $current_filter,
		string $date_format,
		string $currency
	): void {
		// Export CSV — a POST form that respects the current search / filter.
		// It lives in the card head because it cannot nest inside the GET
		// filter form below.
		$export_html  = '<form method="post" class="gg-booking-inline-form">';
		$export_html .= wp_nonce_field( 'gather_grove_export_clients', 'gg_export_clients_nonce', true, false );
		$export_html .= '<input type="hidden" name="gather_grove_export_clients" value="1">';
		if ( '' !== $current_search ) {
			$export_html .= '<input type="hidden" name="s" value="' . esc_attr( $current_search ) . '">';
		}
		if ( 'all' !== $current_filter ) {
			$export_html .= '<input type="hidden" name="client_filter" value="' . esc_attr( $current_filter ) . '">';
		}
		$export_html .= '<button type="submit" class="button">' . esc_html__( 'Export CSV', 'gather-grove-booking' ) . '</button></form>';

		$filter_labels = [
			'all'         => __( 'All Clients', 'gather-grove-booking' ),
			'has_package' => __( 'Has Active Package', 'gather-grove-booking' ),
			'has_credit'  => __( 'Has Credit Balance', 'gather-grove-booking' ),
			'guests_only' => __( 'Guests Only', 'gather-grove-booking' ),
			'hide_staff'  => __( 'Hide Staff', 'gather-grove-booking' ),
			// Household members whose missing birthday affects billing and
			// booking (1.240.0) — the admin notice links here.
			'missing_birthday' => __( 'Household: birthday missing', 'gather-grove-booking' ),
			// Open balances (rule 238): packs sold part-paid at the desk.
			'owes_money'       => __( 'Owes money', 'gather-grove-booking' ),
		];

		Ui::card_open( __( 'All clients', 'gather-grove-booking' ), '', $export_html, 'gg-booking-card--table' );

		// 1.287.0 (rule 248): custom fields the studio shows as columns.
		$list_fields = \GatherGrove\Booking\Services\ClientCustomFields::list_fields();

		echo '<form id="gg-booking-clients-filter" method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '">';
		echo '<input type="hidden" name="page" value="gg-booking-clients">';

		Ui::toolbar_open();
		printf(
			'<label class="screen-reader-text" for="client-search-search-input">%s</label><input type="search" id="client-search-search-input" name="s" value="%s" placeholder="%s">',
			esc_html__( 'Search Clients', 'gather-grove-booking' ),
			esc_attr( $current_search ),
			esc_attr( self::search_placeholder() )
		);
		printf( '<label class="screen-reader-text" for="gg-booking-client-filter">%s</label><select name="client_filter" id="gg-booking-client-filter">', esc_html__( 'Filter clients', 'gather-grove-booking' ) );
		foreach ( $filter_labels as $val => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $val ),
				selected( $current_filter, $val, false ),
				esc_html( $label )
			);
		}
		echo '</select>';
		printf( '<button type="submit" class="button" name="filter_action" value="1">%s</button>', esc_html__( 'Filter', 'gather-grove-booking' ) );
		if ( '' !== $current_search || 'all' !== $current_filter ) {
			printf(
				'<a class="gg-booking-toolbar__reset" href="%s">%s</a>',
				esc_url( add_query_arg( 'page', 'gg-booking-clients', admin_url( 'admin.php' ) ) ),
				esc_html__( 'Clear', 'gather-grove-booking' )
			);
		}
		Ui::toolbar_close();

		Ui::table_open(
			[
				[ 'label' => __( 'Name', 'gather-grove-booking' ), 'sort' => 'display_name' ],
				__( 'Email', 'gather-grove-booking' ),
				__( 'Phone', 'gather-grove-booking' ),
				...array_map(
					static fn( array $f ): string => (string) ( $f['label'] ?? '' ),
					$list_fields
				),
				[ 'label' => __( 'Bookings', 'gather-grove-booking' ), 'class' => 'gg-booking-table__num' ],
				__( 'Last Booking', 'gather-grove-booking' ),
				[ 'label' => __( 'Packages', 'gather-grove-booking' ), 'class' => 'gg-booking-table__num' ],
				[ 'label' => _x( 'Credit', 'studio credit balance (money)', 'gather-grove-booking' ), 'class' => 'gg-booking-table__num' ],
				[ 'label' => __( 'Member Since', 'gather-grove-booking' ), 'sort' => 'user_registered' ],
				'',
			],
			$sort,
			'gg-booking-clients-table'
		);

		if ( empty( $items ) ) {
			Ui::empty_row( __( 'No clients match this search or filter.', 'gather-grove-booking' ), 9 + count( $list_fields ) );
		}

		// One user-cache fill for the page — get_edit_user_link() per row
		// below (get_userdata + the edit_user cap check) is then query-free.
		if ( function_exists( 'cache_users' ) ) {
			cache_users( array_map( static fn( object $i ): int => (int) ( $i->ID ?? 0 ), $items ) );
		}

		foreach ( $items as $item ) {
			$user_id = absint( $item->ID );

			echo '<tr>';

			echo '<td class="gg-booking-table__primary">';
			$this->list_name_cell( $item );
			echo '</td>';

			echo '<td>';
			$this->list_email_cell( $item );
			echo '</td>';

			echo '<td>' . esc_html( (string) ( $item->phone ?? '' ) !== '' ? (string) $item->phone : '—' ) . '</td>';
			foreach ( \GatherGrove\Booking\Services\ClientCustomFields::display_values( $item->custom_fields ?? null, $list_fields ) as $cf_value ) {
				echo '<td>' . esc_html( '' !== $cf_value ? $cf_value : '—' ) . '</td>';
			}
			echo '<td class="gg-booking-table__num">' . esc_html( (string) absint( $item->total_bookings ) ) . '</td>';
			echo '<td>' . esc_html( $this->format_list_date( (string) ( $item->last_booking ?? '' ), $date_format ) ) . '</td>';
			echo '<td class="gg-booking-table__num">' . esc_html( (string) absint( $item->active_packages ) ) . '</td>';
			echo '<td class="gg-booking-table__num">' . esc_html( CurrencyHelper::format( (float) ( $item->studio_credit_balance ?? 0 ), $currency ) ) . '</td>';
			echo '<td>' . esc_html( $this->format_list_date( (string) ( $item->user_registered ?? '' ), $date_format ) ) . '</td>';

			echo '<td>';
			Ui::row_actions( sprintf(
				'<a href="%s">%s</a><a href="%s">%s</a><a href="#" class="gg-booking-delete-client-link gg-booking-action-link gg-booking-action-link--danger" data-user-id="%d" data-name="%s" data-nonce="%s">%s</a>',
				esc_url( add_query_arg( [ 'page' => 'gg-booking-clients', 'view' => 'detail', 'user_id' => $user_id, 'tab' => 'bookings' ], admin_url( 'admin.php' ) ) ),
				esc_html__( 'View', 'gather-grove-booking' ),
				esc_url( (string) get_edit_user_link( $user_id ) ),
				esc_html__( 'Edit', 'gather-grove-booking' ),
				$user_id,
				esc_attr( $item->display_name ?: __( 'this client', 'gather-grove-booking' ) ),
				esc_attr( wp_create_nonce( 'gather_grove_delete_client_' . $user_id ) ),
				esc_html__( 'Delete', 'gather-grove-booking' )
			) );
			echo '</td>';

			echo '</tr>';
		}

		Ui::table_close();
		Ui::pager( $total, $per_page, $page, $base_url );

		echo '</form>';
		Ui::card_close();
	}

	/**
	 * Runs the list query: the count and one page of rows, in the order the
	 * screen asked for.
	 *
	 * The statements are unchanged from the retired list table: search and
	 * the client filter are folded into ONE fixed statement via bindable
	 * flags ( %s = '' OR … ) / ( %d = 0 OR … ); the staff exclusion binds the
	 * capability meta key and role patterns; the sort direction cannot be
	 * bound, so the two directions are two complete literal statements.
	 *
	 * @param array<string, string> $sort From {@see Ui::sort_state()}.
	 * @return array{0: int, 1: array<int, object>} [ total rows, this page's rows ].
	 */
	private function query_clients( array $sort, int $per_page, int $offset ): array {
		global $wpdb;

		[ $like, $has_package, $has_credit, $guests_only, $hide_staff, $missing_dob, $owes_ids, $cf_ids ] = $this->filter_values();

		// Whitelisted ORDER BY, bound as %i.%i.
		$orderby_map = [
			'display_name'    => [ 'u', 'display_name' ],
			'user_registered' => [ 'u', 'user_registered' ],
		];
		[ $order_alias, $order_col ] = $orderby_map[ $sort['orderby'] ] ?? [ 'u', 'user_registered' ];
		$desc                        = 'asc' !== $sort['order'];

		$cap_key    = $wpdb->prefix . 'capabilities';
		$admin_like = '%"administrator"%';
		$instr_like = '%"gg_instructor"%';

		// COUNT — wrap base query in subquery for correct count with GROUP BY.
		$total_items = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM (
			   SELECT u.ID
			   FROM {$wpdb->users} u
			   LEFT JOIN %i gc ON gc.user_id = u.ID
			   LEFT JOIN %i b
			     ON b.client_id = gc.id AND b.status = 'confirmed'
			   LEFT JOIN %i cp
			     ON cp.client_id = gc.id AND cp.status = 'active'
			   WHERE gc.id IS NOT NULL
			     AND ( %s = '' OR ( u.display_name LIKE %s OR u.user_email LIKE %s OR FIND_IN_SET( gc.id, %s ) > 0 ) )
			     AND ( %d = 0 OR gc.studio_credit_balance > 0 )
			     AND ( %s = '' OR FIND_IN_SET( gc.id, %s ) > 0 )
			     AND ( %d = 0 OR gc.is_guest = 1 )
			     AND ( %d = 0 OR ( gc.household_parent_id IS NOT NULL AND ( gc.date_of_birth IS NULL OR gc.date_of_birth = '0000-00-00' ) AND gc.household_manager = 0 AND gc.household_supported = 0 AND ( gc.household_billed_separately IS NULL OR gc.household_billed_separately = 0 ) ) )
			     AND ( %d = 0 OR u.ID NOT IN (
			           SELECT user_id FROM {$wpdb->usermeta}
			           WHERE meta_key = %s
			             AND ( meta_value LIKE %s OR meta_value LIKE %s )
			         ) )
			   GROUP BY u.ID, gc.id
			   HAVING ( %d = 0 OR COUNT( DISTINCT cp.id ) > 0 )
			 ) as t",
			[
				DbTables::clients(),
				DbTables::bookings(),
				DbTables::client_packages(),
				$like, $like, $like, $cf_ids,
				$has_credit,
				$owes_ids, $owes_ids,
				$guests_only,
				$missing_dob,
				$hide_staff, $cap_key, $admin_like, $instr_like,
				$has_package,
			]
		) );

		if ( $desc ) {
			$items = $wpdb->get_results( $wpdb->prepare(
				"SELECT u.ID, u.display_name, u.user_email, u.user_registered,
				        gc.phone, gc.studio_credit_balance, gc.is_guest, gc.email_verified, gc.custom_fields,
				        COUNT( DISTINCT b.id )  AS total_bookings,
				        MAX( b.created_at )     AS last_booking,
				        COUNT( DISTINCT cp.id ) AS active_packages
				 FROM {$wpdb->users} u
				 LEFT JOIN %i gc ON gc.user_id = u.ID
				 LEFT JOIN %i b
				   ON b.client_id = gc.id AND b.status = 'confirmed'
				 LEFT JOIN %i cp
				   ON cp.client_id = gc.id AND cp.status = 'active'
				 WHERE gc.id IS NOT NULL
				   AND ( %s = '' OR ( u.display_name LIKE %s OR u.user_email LIKE %s OR FIND_IN_SET( gc.id, %s ) > 0 ) )
				   AND ( %d = 0 OR gc.studio_credit_balance > 0 )
				   AND ( %s = '' OR FIND_IN_SET( gc.id, %s ) > 0 )
				   AND ( %d = 0 OR gc.is_guest = 1 )
				   AND ( %d = 0 OR ( gc.household_parent_id IS NOT NULL AND ( gc.date_of_birth IS NULL OR gc.date_of_birth = '0000-00-00' ) AND gc.household_manager = 0 AND gc.household_supported = 0 AND ( gc.household_billed_separately IS NULL OR gc.household_billed_separately = 0 ) ) )
				   AND ( %d = 0 OR u.ID NOT IN (
				         SELECT user_id FROM {$wpdb->usermeta}
				         WHERE meta_key = %s
				           AND ( meta_value LIKE %s OR meta_value LIKE %s )
				       ) )
				 GROUP BY u.ID, gc.id
				 HAVING ( %d = 0 OR COUNT( DISTINCT cp.id ) > 0 )
				 ORDER BY %i.%i DESC
				 LIMIT %d OFFSET %d",
				[
					DbTables::clients(),
					DbTables::bookings(),
					DbTables::client_packages(),
					$like, $like, $like, $cf_ids,
					$has_credit,
					$owes_ids, $owes_ids,
					$guests_only,
					$missing_dob,
					$hide_staff, $cap_key, $admin_like, $instr_like,
					$has_package,
					$order_alias, $order_col,
					$per_page, $offset,
				]
			) );
		} else {
			$items = $wpdb->get_results( $wpdb->prepare(
				"SELECT u.ID, u.display_name, u.user_email, u.user_registered,
				        gc.phone, gc.studio_credit_balance, gc.is_guest, gc.email_verified, gc.custom_fields,
				        COUNT( DISTINCT b.id )  AS total_bookings,
				        MAX( b.created_at )     AS last_booking,
				        COUNT( DISTINCT cp.id ) AS active_packages
				 FROM {$wpdb->users} u
				 LEFT JOIN %i gc ON gc.user_id = u.ID
				 LEFT JOIN %i b
				   ON b.client_id = gc.id AND b.status = 'confirmed'
				 LEFT JOIN %i cp
				   ON cp.client_id = gc.id AND cp.status = 'active'
				 WHERE gc.id IS NOT NULL
				   AND ( %s = '' OR ( u.display_name LIKE %s OR u.user_email LIKE %s OR FIND_IN_SET( gc.id, %s ) > 0 ) )
				   AND ( %d = 0 OR gc.studio_credit_balance > 0 )
				   AND ( %s = '' OR FIND_IN_SET( gc.id, %s ) > 0 )
				   AND ( %d = 0 OR gc.is_guest = 1 )
				   AND ( %d = 0 OR ( gc.household_parent_id IS NOT NULL AND ( gc.date_of_birth IS NULL OR gc.date_of_birth = '0000-00-00' ) AND gc.household_manager = 0 AND gc.household_supported = 0 AND ( gc.household_billed_separately IS NULL OR gc.household_billed_separately = 0 ) ) )
				   AND ( %d = 0 OR u.ID NOT IN (
				         SELECT user_id FROM {$wpdb->usermeta}
				         WHERE meta_key = %s
				           AND ( meta_value LIKE %s OR meta_value LIKE %s )
				       ) )
				 GROUP BY u.ID, gc.id
				 HAVING ( %d = 0 OR COUNT( DISTINCT cp.id ) > 0 )
				 ORDER BY %i.%i ASC
				 LIMIT %d OFFSET %d",
				[
					DbTables::clients(),
					DbTables::bookings(),
					DbTables::client_packages(),
					$like, $like, $like, $cf_ids,
					$has_credit,
					$owes_ids, $owes_ids,
					$guests_only,
					$missing_dob,
					$hide_staff, $cap_key, $admin_like, $instr_like,
					$has_package,
					$order_alias, $order_col,
					$per_page, $offset,
				]
			) );
		}

		return [ $total_items, is_array( $items ) ? $items : [] ];
	}

	/**
	 * Resolves the search box and the client filter into flat, bindable
	 * values for the fixed statements in query_clients() and the CSV export.
	 *
	 * @param array<string, mixed>|null $src Unslashed request values; null = $_GET.
	 *
	 * The LIKE pattern is '' when there is no search; exactly one of the
	 * four filter flags is 1 (none for "all"). Each flag disables its clause
	 * when 0 via ( %d = 0 OR … ).
	 *
	 * @return array{0: string, 1: int, 2: int, 3: int, 4: int, 5: int, 6: string, 7: string} [ search LIKE, has_package, has_credit, guests_only, hide_staff, missing_birthday, owing client ids ('' = filter off), custom-field match ids ('' = none) ]. `missing_birthday` matches `ClientService::household_members_needing_birthday()` (1.240.0).
	 */
	private function filter_values( ?array $src = null ): array {
		global $wpdb;

		// The list reads the URL; the export passes its POSTed hidden fields.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read-only filters, sanitised below.
		$src = $src ?? wp_unslash( $_GET );

		// Search by name or email.
		$search = is_string( $src['s'] ?? null ) ? sanitize_text_field( $src['s'] ) : '';
		$like   = '' !== $search ? '%' . $wpdb->esc_like( $search ) . '%' : '';

		// Client filter.
		$client_filter = is_string( $src['client_filter'] ?? null ) ? sanitize_text_field( $src['client_filter'] ) : 'all';
		if ( ! in_array( $client_filter, self::ALLOWED_FILTERS, true ) ) {
			$client_filter = 'all';
		}

		return [
			$like,
			'has_package' === $client_filter ? 1 : 0,
			'has_credit' === $client_filter ? 1 : 0,
			'guests_only' === $client_filter ? 1 : 0,
			'hide_staff' === $client_filter ? 1 : 0,
			'missing_birthday' === $client_filter ? 1 : 0,
			'owes_money' === $client_filter ? self::owing_client_ids() : '',
			// 1.287.0 (rule 248): clients whose searchable custom fields
			// (a membership card number) match; '' matches nobody.
			\GatherGrove\Booking\Services\ClientCustomFields::matching_client_ids( $search ),
		];
	}

	/**
	 * The "Owes money" filter (rule 238): the ids of every client with an
	 * open balance or an unpaid season fee (rule 239), comma-separated for FIND_IN_SET; '0' when nobody owes
	 * (matches no one), so the filter never falls back to "all".
	 */
	private static function search_placeholder(): string {
		$labels = [];
		foreach ( \GatherGrove\Booking\Services\ClientCustomFields::schema() as $field ) {
			if ( ! empty( $field['searchable'] ) && 'checkbox' !== ( $field['type'] ?? '' ) ) {
				$labels[] = mb_strtolower( (string) ( $field['label'] ?? '' ) );
			}
		}

		if ( [] === $labels ) {
			return __( 'Search by name or email', 'gather-grove-booking' );
		}

		/* translators: %s: the studio's own searchable fields, e.g. "membership card no." */
		return sprintf( __( 'Search by name, email or %s', 'gather-grove-booking' ), implode( ', ', $labels ) );
	}

	private static function owing_client_ids(): string {
		$ids = [];
		
		return [] === $ids ? '0' : implode( ',', array_keys( $ids ) );
	}

	/**
	 * The Name column: a link to the detail view plus the Guest / role badge.
	 */
	private function list_name_cell( object $item ): void {
		$detail_url = add_query_arg(
			[
				'page'    => 'gg-booking-clients',
				'view'    => 'detail',
				'user_id' => absint( $item->ID ),
			],
			admin_url( 'admin.php' )
		);

		printf(
			'<a href="%s">%s</a> ',
			esc_url( $detail_url ),
			esc_html( $item->display_name ?: __( '(no name)', 'gather-grove-booking' ) )
		);

		if ( ! empty( $item->is_guest ) ) {
			Ui::badge( __( 'Guest', 'gather-grove-booking' ), 'free' );
		} else {
			self::role_badge_for_user( absint( $item->ID ) );
		}

		// Open balance (rule 238): "€62 owing", so whoever sorts out an
		// account sees it from the list.
		$owing = self::owing_by_user()[ absint( $item->ID ) ] ?? null;
		if ( null !== $owing ) {
			Ui::badge(
				sprintf(
					/* translators: %s: amount still owing, formatted */
					__( '%s owing', 'gather-grove-booking' ),
					\GatherGrove\Booking\Utilities\CurrencyHelper::format( $owing['amount'], $owing['currency'] )
				),
				'warning'
			);
		}
	}

	/**
	 * The medical certificate (or whatever dated document the studio keeps)
	 * on the client record (rule 240): valid until, expiring, expired.
	 */
	private static function render_document_expiry_line( int $client_id ): void {
		$status = \GatherGrove\Booking\Services\ExpiringDocuments::status_for_client( $client_id );
		if ( null === $status ) {
			return;
		}
		echo '<p class="gg-booking-client-identity__line" id="gg-booking-document-expiry-line">';
		Ui::badge( \GatherGrove\Booking\Services\ExpiringDocuments::staff_text( $status ), self::document_badge_variant( $status['state'] ) );
		echo '</p>';
	}

	/** Badge colour for a document state (rule 240). */
	private static function document_badge_variant( string $state ): string {
		switch ( $state ) {
			case \GatherGrove\Booking\Services\ExpiringDocuments::STATE_VALID:
				return 'success';
			case \GatherGrove\Booking\Services\ExpiringDocuments::STATE_EXPIRING:
				return 'warning';
			default:
				return 'expired';
		}
	}

	/**
	 * What each client with an open balance owes, keyed by WP user id — one
	 * query per request, however many rows the list prints.
	 *
	 * @return array<int, array{amount: float, currency: string}>
	 */
	private static function owing_by_user(): array {
		static $map = null;
		if ( null !== $map ) {
			return $map;
		}
		$map = [];
		
		return $map;
	}

	/**
	 * The Email column: a mailto link, plus the Unverified flag (v0.7.64).
	 * Verified emails render bare — only the exception needs a visual flag.
	 */
	private function list_email_cell( object $item ): void {
		printf(
			'<a href="%s">%s</a> ',
			esc_url( 'mailto:' . $item->user_email ),
			esc_html( (string) $item->user_email )
		);

		if ( '1' !== (string) ( $item->email_verified ?? '0' ) ) {
			Ui::badge(
				__( 'Unverified', 'gather-grove-booking' ),
				'unverified',
				__( "This client's email address has not been verified.", 'gather-grove-booking' )
			);
		}
	}

	/**
	 * Echoes a single role badge (Admin or Instructor), or nothing.
	 * Admin takes priority over Instructor when a user has both roles.
	 */
	public static function role_badge_for_user( int $user_id ): void {
		if ( $user_id <= 0 ) {
			return;
		}
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}
		$roles = (array) $user->roles;
		if ( in_array( 'administrator', $roles, true ) ) {
			Ui::badge( __( 'Admin', 'gather-grove-booking' ), 'admin' );

			return;
		}
		if ( in_array( 'gg_instructor', $roles, true ) ) {
			Ui::badge( __( 'Instructor', 'gather-grove-booking' ), 'instructor' );
		}
	}

	/**
	 * A UTC datetime string as a formatted date, or a dash.
	 */
	private function format_list_date( string $datetime, string $date_format ): string {
		if ( '' === $datetime || '0000-00-00 00:00:00' === $datetime ) {
			return '—';
		}
		try {
			$dt = new \DateTimeImmutable( $datetime, new \DateTimeZone( 'UTC' ) );

			return DateTimeHelper::wp_format( $dt, $date_format );
		} catch ( \Exception $e ) {
			return $datetime;
		}
	}

	/**
	 * The Add Client modal. Ids, field names and the nonce are what the
	 * Add Client IIFE in gather-grove-admin.js reads (rule 81).
	 */
	private function render_add_client_modal(): void {
		?>
		<div id="gg-booking-add-client-modal" class="gg-booking-admin-modal" style="display:none;">
			<div class="gg-booking-admin-modal__overlay">
				<div class="gg-booking-admin-modal__box" role="dialog" aria-modal="true" aria-labelledby="gg-booking-add-client-title">
					<div class="gg-booking-admin-modal__header">
						<h2 id="gg-booking-add-client-title"><?php esc_html_e( 'Add New Client', 'gather-grove-booking' ); ?></h2>
					</div>
					<div class="gg-booking-admin-modal__body">
						<table class="form-table" role="presentation">
							<tbody>
								<tr>
									<th scope="row"><label for="gg-booking-add-client-first-name"><?php esc_html_e( 'First Name', 'gather-grove-booking' ); ?> <span class="gg-booking-required" aria-hidden="true">*</span></label></th>
									<td><input type="text" id="gg-booking-add-client-first-name" name="first_name" class="regular-text" required></td>
								</tr>
								<tr>
									<th scope="row"><label for="gg-booking-add-client-last-name"><?php esc_html_e( 'Last Name', 'gather-grove-booking' ); ?> <span class="gg-booking-required" aria-hidden="true">*</span></label></th>
									<td><input type="text" id="gg-booking-add-client-last-name" name="last_name" class="regular-text" required></td>
								</tr>
								<tr>
									<th scope="row"><label for="gg-booking-add-client-email"><?php esc_html_e( 'Email', 'gather-grove-booking' ); ?> <span class="gg-booking-required" aria-hidden="true">*</span></label></th>
									<td><input type="email" id="gg-booking-add-client-email" name="email" class="regular-text" required></td>
								</tr>
								<tr>
									<th scope="row"><label for="gg-booking-add-client-phone"><?php esc_html_e( 'Phone', 'gather-grove-booking' ); ?></label></th>
									<td><input type="tel" id="gg-booking-add-client-phone" name="phone" class="regular-text"></td>
								</tr>
								<?php
								// Studio-defined custom client fields (v0.7.68 / rule 133).
								// Static call so the modal markup can pull the same rows
								// the Profile tab uses. Renders nothing when the studio
								// hasn't configured any fields.
								self::render_custom_fields_rows( null );
								?>
							</tbody>
						</table>
						<div id="gg-booking-add-client-error" class="gg-booking-form-feedback" style="display:none;"></div>
					</div>
					<div class="gg-booking-admin-modal__footer">
						<button type="button" class="button button-primary" id="gg-booking-add-client-confirm"><?php esc_html_e( 'Add Client', 'gather-grove-booking' ); ?></button>
						<button type="button" class="button" id="gg-booking-add-client-dismiss"><?php esc_html_e( 'Cancel', 'gather-grove-booking' ); ?></button>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * The Delete Client confirmation modal (Delete Client IIFE, rule 81).
	 */
	private function render_delete_client_modal(): void {
		?>
		<div id="gg-booking-delete-client-modal" class="gg-booking-admin-modal" style="display:none;">
			<div class="gg-booking-admin-modal__overlay">
				<div class="gg-booking-admin-modal__box" role="dialog" aria-modal="true" aria-labelledby="gg-booking-delete-client-title">
					<div class="gg-booking-admin-modal__header">
						<h2 id="gg-booking-delete-client-title"><?php esc_html_e( 'Delete Client', 'gather-grove-booking' ); ?></h2>
						<button type="button" class="gg-booking-admin-modal__close" id="gg-booking-delete-client-dismiss-x" aria-label="<?php esc_attr_e( 'Close', 'gather-grove-booking' ); ?>">&times;</button>
					</div>
					<div class="gg-booking-admin-modal__body">
						<p>
							<?php
							printf(
								/* translators: %s: client name, wrapped in <strong> */
								esc_html__( 'Are you sure you want to delete %s? This permanently removes their login. Their bookings, purchases and payments are kept under their name and email.', 'gather-grove-booking' ),
								'<strong id="gg-booking-delete-client-name"></strong>'
							);
							?>
						</p>
						<div id="gg-booking-delete-client-warnings" class="notice notice-warning inline" style="display:none;"></div>
					</div>
					<div class="gg-booking-admin-modal__footer">
						<button type="button" class="button gg-booking-button--danger" id="gg-booking-delete-client-confirm" data-confirm-label="<?php esc_attr_e( 'Delete anyway', 'gather-grove-booking' ); ?>"><?php esc_html_e( 'Delete Client', 'gather-grove-booking' ); ?></button>
						<button type="button" class="button" id="gg-booking-delete-client-dismiss"><?php esc_html_e( 'Cancel', 'gather-grove-booking' ); ?></button>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	// ── Detail view ──────────────────────────────────────────────────────────

	/**
	 * Renders the tabbed client detail view.
	 *
	 * @param int $user_id WP user ID.
	 */
	private function render_detail( int $user_id ): void {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			wp_die( esc_html__( 'Client not found.', 'gather-grove-booking' ) );
		}

		global $wpdb;

		$clients_t      = DbTables::clients();
		$bookings_t     = DbTables::bookings();
		$sessions_t     = DbTables::sessions();
		$packages_t     = DbTables::client_packages();
		$transactions_t = DbTables::transactions();

		$client_record = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE user_id = %d",
				$clients_t,
				$user_id
			)
		);

		// gg_clients.id for all gg_bookings / gg_client_packages / gg_transactions
		// queries below. 0 if the user has no gg_clients row yet.
		$gg_client_id = $client_record ? (int) $client_record->id : 0;

		$timezone = DateTimeHelper::get_site_timezone();
		$date_format = SettingsManager::get( 'general.date_format', get_option( 'date_format', 'F j, Y' ) );
		$time_format = SettingsManager::get( 'general.time_format', get_option( 'time_format', 'g:i a' ) );
		$currency    = SettingsManager::get( 'general.currency', 'USD' );

		$list_url = admin_url( 'admin.php?page=gg-booking-clients' );

		// Active tab.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$active_tab   = sanitize_key( wp_unslash( $_GET['tab'] ?? 'overview' ) );
		$allowed_tabs = [ 'overview', 'bookings', 'packages', 'memberships', 'purchases', 'invoices', 'documents', 'profile', 'household', 'notes' ];
		if ( ! in_array( $active_tab, $allowed_tabs, true ) ) {
			$active_tab = 'overview';
		}

		$tab_url = static function ( string $tab ) use ( $user_id ): string {
			return add_query_arg(
				[
					'page'    => 'gg-booking-clients',
					'view'    => 'detail',
					'user_id' => $user_id,
					'tab'     => $tab,
				],
				admin_url( 'admin.php' )
			);
		};

		// Header photo + stats.
		$photo_url = '';
		if ( ! empty( $client_record->photo_id ) ) {
			$photo_url = wp_get_attachment_image_url( (int) $client_record->photo_id, 'thumbnail' ) ?: '';
		}

		$total_bookings = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE client_id = %d",
				$bookings_t,
				$gg_client_id
			)
		);

		$lifetime_spend = max(
			0.0,
			(float) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COALESCE( SUM( amount ), 0 )
					 FROM %i
					 WHERE client_id = %d
					   AND status = 'completed'
					   AND type NOT IN ( 'refund', 'cancellation' )",
					$transactions_t,
					$gg_client_id
				)
			)
		);

		$active_packages = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				 WHERE client_id = %d
				   AND status IN ( 'active', 'pending' )",
				$packages_t,
				$gg_client_id
			)
		);

		// Package / membership status → Ui::badge() variant. Every value is
		// one of Booking's status aliases in gather-grove-admin.css.
		$status_badge_map = [
			'active'    => 'confirmed',
			'expired'   => 'cancelled',
			'exhausted' => 'cancelled',
			'paused'    => 'pending',
			'cancelled' => 'cancelled',
			'refunded'  => 'cancelled',
		];

		$tabs = [
			'overview'    => __( 'Overview', 'gather-grove-booking' ),
			'bookings'    => __( 'Bookings', 'gather-grove-booking' ),
			'packages'    => __( 'Packages', 'gather-grove-booking' ),
			'memberships' => __( 'Memberships', 'gather-grove-booking' ),
			'purchases'   => __( 'Purchases', 'gather-grove-booking' ),
			'invoices'    => __( 'Invoices', 'gather-grove-booking' ),
			'documents'   => __( 'Documents', 'gather-grove-booking' ),
			'profile'     => __( 'Profile', 'gather-grove-booking' ),
			'notes'       => __( 'Notes', 'gather-grove-booking' ),
		];

		
		// detail tabs in the free WordPress.org build (no packages exist there).
					unset( $tabs['packages'], $tabs['memberships'] );
		

		
		
		// household data stays in the DB on lapse (own-your-data §5.5) — only
		// the management surface gates off. Placed before Notes.
		if ( ClientService::household_enabled() ) {
			$notes_label = $tabs['notes'] ?? __( 'Notes', 'gather-grove-booking' );
			unset( $tabs['notes'] );
			$tabs['household'] = __( 'Household', 'gather-grove-booking' );
			$tabs['notes']     = $notes_label;
		}

		Ui::page_open( (string) $user->display_name, '', null, '', 'gg-booking-client-detail' );

		printf(
			'<a href="%s" class="gg-booking-back-link">&larr; %s</a>',
			esc_url( $list_url ),
			esc_html__( 'Back to Clients', 'gather-grove-booking' )
		);

		// Identity card: photo, studio badges, email + verification, phone.
		Ui::card_open( '', '', '', 'gg-booking-client-identity' );
		?>
		<div class="gg-booking-client-identity__row">
			<?php if ( $photo_url ) : ?>
				<img src="<?php echo esc_url( $photo_url ); ?>" class="gg-booking-client-header__photo" alt="">
			<?php else : ?>
				<div class="gg-booking-client-header__photo-placeholder">
					<span class="dashicons dashicons-admin-users"></span>
				</div>
			<?php endif; ?>

			<div class="gg-booking-client-identity__info">
				<?php
				// Studio-defined badges (v0.7.69 / rule 134). Renders only
				// when at least one badge is assigned; orphan slugs (badges
				// removed from the schema after assignment) are filtered
				// out by render_assigned_badges itself.
				self::render_assigned_badges( $client_record );
				
				self::render_document_expiry_line( $gg_client_id );
				?>
				<p class="gg-booking-client-identity__line">
					<a href="<?php echo esc_url( 'mailto:' . $user->user_email ); ?>"><?php echo esc_html( $user->user_email ); ?></a>
					<?php
					if ( '1' === (string) ( $client_record->email_verified ?? '0' ) ) {
						$verified_title = '';
						if ( ! empty( $client_record->email_verified_at ) ) {
							$verified_title = sprintf(
								/* translators: %s: ISO timestamp when email was verified */
								__( 'Verified on %s', 'gather-grove-booking' ),
								(string) $client_record->email_verified_at
							);
						}
						Ui::badge( __( 'Verified', 'gather-grove-booking' ), 'verified', $verified_title );
					} else {
						Ui::badge( __( 'Unverified', 'gather-grove-booking' ), 'unverified' );
						if ( $gg_client_id > 0 ) {
							?>
							<button type="button"
								class="button-link gg-booking-resend-verification"
								data-client-id="<?php echo esc_attr( (string) $gg_client_id ); ?>"
								data-nonce="<?php echo esc_attr( wp_create_nonce( 'gather_grove_admin_resend_verification_' . $gg_client_id ) ); ?>">
								<?php esc_html_e( 'Resend verification email', 'gather-grove-booking' ); ?>
							</button>
							<?php
						}
					}
					?>
				</p>
				<?php if ( ! empty( $client_record->phone ) ) : ?>
					<p class="gg-booking-client-identity__line"><?php echo esc_html( $client_record->phone ); ?></p>
				<?php endif; ?>
			</div>
		</div>
		<?php
		Ui::card_close();

		echo '<div class="gg-booking-stats">';
		Ui::stat( __( 'Bookings', 'gather-grove-booking' ), (string) $total_bookings, '', $tab_url( 'bookings' ) );
		Ui::stat( __( 'Lifetime Spend', 'gather-grove-booking' ), CurrencyHelper::format( $lifetime_spend, $currency ), '', $tab_url( 'purchases' ) );
		Ui::stat( __( 'Active Packages', 'gather-grove-booking' ), (string) $active_packages, '', isset( $tabs['packages'] ) ? $tab_url( 'packages' ) : '' );
		Ui::stat( __( 'Member Since', 'gather-grove-booking' ), wp_date( $date_format, strtotime( $user->user_registered ) ) );
		echo '</div>';

		?>
		<nav class="gg-booking-admin-tabs">
			<?php foreach ( $tabs as $slug => $label ) : ?>
				<a href="<?php echo esc_url( $tab_url( $slug ) ); ?>"
				   class="gg-booking-admin-tabs__tab<?php echo $active_tab === $slug ? ' gg-booking-admin-tabs__tab--active' : ''; ?>">
					<?php echo esc_html( $label ); ?>
				</a>
			<?php endforeach; ?>
		</nav>

		<div class="gg-booking-tab-panel">
			<?php
			switch ( $active_tab ) {
				case 'overview':
					$this->render_tab_overview( $user_id, $user, $client_record, $currency, $date_format, $time_format, $timezone, $status_badge_map );
					break;
				case 'bookings':
					$this->render_tab_bookings( $user_id, $currency, $date_format, $time_format, $timezone );
					break;
				case 'packages':
					$this->render_tab_packages( $user_id, $currency, $date_format, $status_badge_map );
					break;
				case 'memberships':
					$this->render_tab_memberships( $user_id, $date_format, $status_badge_map );
					break;
				case 'purchases':
					$this->render_tab_purchases( $user_id, $currency, $date_format, $time_format, $timezone );
					break;
				case 'invoices':
					$this->render_tab_invoices( $user_id, $currency, $date_format, $timezone );
					break;
				case 'documents':
					$this->render_tab_documents( $user_id, $client_record, $date_format, $timezone );
					break;
				case 'profile':
					$this->render_tab_profile( $user_id, $user, $client_record );
					break;
				case 'household':
					$this->render_tab_household( $user_id );
					break;
				case 'notes':
					$this->render_tab_notes( $user_id, $client_record );
					break;
			}
			?>
		</div>
		<?php
		Ui::page_close();
	}

	// ── Tab renderers ─────────────────────────────────────────────────────────

	/**
	 * Resolves gg_clients.id from a WP user_id. Returns 0 when no gg_clients row
	 * exists — callers that only read may short-circuit on 0 rather than
	 * auto-creating a row. Used by every tab renderer that queries a table
	 * with a client_id column.
	 */
	private function resolve_gg_client_id( int $user_id ): int {
		global $wpdb;
		if ( $user_id <= 0 ) {
			return 0;
		}
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE user_id = %d",
				DbTables::clients(),
				$user_id
			)
		);
	}


	/**
	 * @param object|null $client_record
	 * @param array<string,string> $status_badge_map
	 */
	private function render_tab_overview(
		int $user_id,
		\WP_User $user,
		$client_record,
		string $currency,
		string $date_format,
		string $time_format,
		string $timezone,
		array $status_badge_map
	): void {
		global $wpdb;

		$bookings_t   = DbTables::bookings();
		$sessions_t   = DbTables::sessions();
		$packages_t   = DbTables::client_packages();
		$gg_client_id = $this->resolve_gg_client_id( $user_id );

		$recent = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT b.id, b.booking_type, b.amount_paid, b.payment_status,
				        b.client_package_id,
				        b.status, b.created_at,
				        s.start_datetime, p.post_title AS class_name,
				        e.purchase_price AS enrollment_price,
				        e.total_sessions AS enrollment_sessions
				 FROM %i b
				 LEFT JOIN %i s ON s.id = b.session_id
				 LEFT JOIN {$wpdb->posts} p ON p.ID = s.class_id
				 LEFT JOIN %i e ON e.id = b.enrollment_id
				 WHERE b.client_id = %d
				 ORDER BY b.created_at DESC
				 LIMIT 5",
				$bookings_t,
				$sessions_t,
				DbTables::enrollments(),
				$gg_client_id
			)
		);

		$active_pkgs = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT cp.*, p.post_title AS package_name
				 FROM %i cp
				 LEFT JOIN {$wpdb->posts} p ON p.ID = cp.package_id
				 WHERE cp.client_id = %d
				   AND cp.status IN ( 'active', 'pending' )
				 ORDER BY cp.purchased_at DESC",
				$packages_t,
				$gg_client_id
			)
		);

		if ( $gg_client_id > 0 ) {
			// Part-paid packages first (1.267.0, rule 234): what the client
			// still owes, and when, is the first thing staff look for.
			
			$this->render_overview_balance( $gg_client_id, $currency, $date_format, $time_format, $timezone );
			
			$this->render_overview_session_credits( $gg_client_id, $date_format, $timezone );
		}

		$bookings_link = sprintf(
			'<a href="%s">%s</a>',
			esc_url( add_query_arg( [ 'page' => 'gg-booking-clients', 'view' => 'detail', 'user_id' => $user_id, 'tab' => 'bookings' ], admin_url( 'admin.php' ) ) ),
			esc_html__( 'View all bookings →', 'gather-grove-booking' )
		);

		// One package lookup for the table (the Amount cell reads it).
		BookingAmountDisplay::prime_rows( (array) $recent );

		Ui::card_open( __( 'Recent Bookings', 'gather-grove-booking' ), '', empty( $recent ) ? '' : $bookings_link, 'gg-booking-card--table' );

		if ( empty( $recent ) ) {
			Ui::empty_state( __( 'No bookings yet.', 'gather-grove-booking' ), '', '', '', true );
		} else {
			Ui::table_open( [
				__( 'Class', 'gather-grove-booking' ),
				__( 'Session', 'gather-grove-booking' ),
				__( 'Amount', 'gather-grove-booking' ),
				__( 'Status', 'gather-grove-booking' ),
			] );

			foreach ( $recent as $b ) {
				try {
					$session_local = empty( $b->start_datetime ) ? null : DateTimeHelper::to_local(
						DateTimeHelper::from_db( $b->start_datetime ),
						$timezone
					);
				} catch ( \Exception $e ) {
					$session_local = null;
				}

				echo '<tr>';
				echo '<td class="gg-booking-table__primary">' . esc_html( $b->class_name ?? '—' ) . '</td>';
				echo '<td>' . ( $session_local ? esc_html( DateTimeHelper::wp_format( $session_local, $date_format . ' ' . $time_format ) ) : '—' ) . '</td>';
				echo '<td>';
				$this->booking_amount_cell( $b, $currency );
				echo '</td>';
				echo '<td>';
				$this->status_badge( (string) ( $b->status ?? '' ) );
				echo '</td>';
				echo '</tr>';
			}

			Ui::table_close();
		}

		Ui::card_close();

		$packages_link = sprintf(
			'<a href="%s">%s</a>',
			esc_url( add_query_arg( [ 'page' => 'gg-booking-clients', 'view' => 'detail', 'user_id' => $user_id, 'tab' => 'packages' ], admin_url( 'admin.php' ) ) ),
			esc_html__( 'View all packages →', 'gather-grove-booking' )
		);

		Ui::card_open( __( 'Active Packages', 'gather-grove-booking' ), '', empty( $active_pkgs ) ? '' : $packages_link, 'gg-booking-card--table' );

		if ( empty( $active_pkgs ) ) {
			Ui::empty_state( __( 'No active packages.', 'gather-grove-booking' ), '', '', '', true );
		} else {
			Ui::table_open( [
				__( 'Package', 'gather-grove-booking' ),
				__( 'Sessions Remaining', 'gather-grove-booking' ),
				__( 'Expires', 'gather-grove-booking' ),
			] );

			foreach ( $active_pkgs as $pkg ) {
				$remaining = null === $pkg->sessions_remaining
					? __( 'Unlimited', 'gather-grove-booking' )
					: (string) absint( $pkg->sessions_remaining );
				$expires   = empty( $pkg->expires_at )
					? __( 'No expiry', 'gather-grove-booking' )
					: wp_date( $date_format, strtotime( $pkg->expires_at ) );

				echo '<tr>';
				echo '<td class="gg-booking-table__primary">' . esc_html( $pkg->package_name ?? '—' ) . '</td>';
				echo '<td>' . esc_html( $remaining ) . '</td>';
				echo '<td>' . esc_html( $expires ) . '</td>';
				echo '</tr>';
			}

			Ui::table_close();
		}

		Ui::card_close();
	}

	/**
	 * The Amount cell shared by the Overview and Bookings tabs: the
	 * enrollment or coverage summary when one applies, else the amount paid.
	 */
	private function booking_amount_cell( object $booking, string $currency ): void {
		$amount_cell = BookingAmountDisplay::enrollment_cell( $booking, $currency )
			?? BookingAmountDisplay::coverage_cell( $booking );

		echo null !== $amount_cell
			? wp_kses( $amount_cell, BookingAmountDisplay::ALLOWED_HTML )
			: esc_html( CurrencyHelper::format( (float) $booking->amount_paid, $currency ) );
	}

	/**
	 * Studio Credit Balance card (Stage 2.B). Only rendered for a resolved
	 * client — balance is meaningless without a gg_clients row and the
	 * "Adjust" button would 400 on submit.
	 */
	private function render_overview_balance( int $gg_client_id, string $currency, string $date_format, string $time_format, string $timezone ): void {
		global $wpdb;

		$current_balance      = BalanceService::get_balance( $gg_client_id );
		$balance_transactions = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, type, amount, description, meta, created_at
				 FROM %i
				 WHERE client_id = %d
				   AND type IN ( 'balance_credit', 'balance_debit' )
				 ORDER BY created_at DESC
				 LIMIT 5",
				DbTables::transactions(),
				$gg_client_id
			)
		);
		$balance_nonce = wp_create_nonce( 'gather_grove_admin_balance_action' );

		$adjust_html = sprintf(
			'<button type="button" class="button button-primary gg-booking-balance-adjust-btn" data-client-id="%s" data-currency="%s" data-balance="%s" data-nonce="%s">%s</button>',
			esc_attr( (string) $gg_client_id ),
			esc_attr( $currency ),
			esc_attr( (string) $current_balance ),
			esc_attr( $balance_nonce ),
			esc_html__( 'Adjust Balance', 'gather-grove-booking' )
		);

		if ( $current_balance < 0 ) {
			$hint = __( 'Negative balance — the client owes the studio (book-now-pay-later style).', 'gather-grove-booking' );
		} elseif ( $current_balance > 0 ) {
			$hint = __( 'Credit on file. It applies automatically at checkout — classes, packs, memberships, courses and appointments.', 'gather-grove-booking' );
		} else {
			$hint = __( 'No credit balance.', 'gather-grove-booking' );
		}

		Ui::card_open( __( 'Studio Credit Balance', 'gather-grove-booking' ), '', $adjust_html, 'gg-booking-balance-card' );

		printf(
			'<div class="gg-booking-balance-card__amount %s">%s</div>',
			esc_attr( $current_balance < 0 ? 'gg-booking-balance-card__amount--negative' : 'gg-booking-balance-card__amount--positive' ),
			esc_html( CurrencyHelper::format( $current_balance, $currency ) )
		);
		echo '<p class="gg-booking-balance-card__hint">';
		Ui::muted( $hint );
		echo '</p>';

		// Front desk: redeem a gift card into this client's credit (1.182.0).
		printf(
			'<div class="gg-booking-balance-card__redeem" data-client-id="%1$s" data-nonce="%2$s">'
				. '<label for="gg-booking-admin-gift-code">%3$s</label> '
				. '<input type="text" id="gg-booking-admin-gift-code" class="regular-text" autocomplete="off" spellcheck="false" placeholder="%4$s"> '
				. '<button type="button" class="button" id="gg-booking-admin-gift-redeem">%5$s</button>'
				. '<p class="gg-booking-balance-card__redeem-result" aria-live="polite"></p>'
				. '</div>',
			esc_attr( (string) $gg_client_id ),
			esc_attr( $balance_nonce ),
			esc_html__( 'Redeem a gift card code', 'gather-grove-booking' ),
			esc_attr__( 'Gift card code', 'gather-grove-booking' ),
			esc_html__( 'Add to credit', 'gather-grove-booking' )
		);

		if ( ! empty( $balance_transactions ) ) {
			echo '<h3 class="gg-card__subtitle">' . esc_html__( 'Recent balance activity', 'gather-grove-booking' ) . '</h3>';

			Ui::table_open( [
				__( 'Date', 'gather-grove-booking' ),
				__( 'Direction', 'gather-grove-booking' ),
				__( 'Amount', 'gather-grove-booking' ),
				__( 'Reason', 'gather-grove-booking' ),
			] );

			foreach ( $balance_transactions as $tx ) {
				try {
					$tx_local    = DateTimeHelper::to_local(
						DateTimeHelper::from_db( $tx->created_at ),
						$timezone
					);
					$tx_date_str = DateTimeHelper::wp_format( $tx_local, $date_format . ' ' . $time_format );
				} catch ( \Exception $e ) {
					$tx_date_str = $tx->created_at;
				}
				$is_credit = 'balance_credit' === $tx->type;
				$sign      = $is_credit ? '+' : '−';

				echo '<tr>';
				echo '<td>' . esc_html( $tx_date_str ) . '</td>';
				echo '<td>';
				Ui::badge(
					$is_credit ? _x( 'Credit', 'studio credit balance (money)', 'gather-grove-booking' ) : __( 'Debit', 'gather-grove-booking' ),
					$is_credit ? 'success' : 'warning'
				);
				echo '</td>';
				echo '<td>' . esc_html( $sign . ' ' . CurrencyHelper::format( (float) $tx->amount, $currency ) ) . '</td>';
				echo '<td>' . esc_html( $tx->description ?? '' ) . '</td>';
				echo '</tr>';
			}

			Ui::table_close();
		}

		Ui::card_close();
	}

	/**
	 * Session-credits ledger card (spec §7). Lists the client's lots per
	 * class type + a manual grant form. Server-enforces gg_manage_bookings
	 * on the AJAX grant handler; the UI is read-mostly here.
	 */
	private function render_overview_session_credits( int $gg_client_id, string $date_format, string $timezone ): void {
		global $wpdb;

		$session_credit_lots = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, class_type_id, count_granted, count_remaining, granted_at, expires_at, source
				 FROM %i
				 WHERE client_id = %d
				 ORDER BY ( expires_at IS NULL ), expires_at ASC, id ASC",
				DbTables::session_credits(),
				$gg_client_id
			)
		);
		$class_type_terms = get_terms( [ 'taxonomy' => 'ggrove_class_type', 'hide_empty' => false ] );
		$class_type_names = [];
		if ( ! is_wp_error( $class_type_terms ) ) {
			foreach ( $class_type_terms as $ct_term ) {
				$class_type_names[ (int) $ct_term->term_id ] = $ct_term->name;
			}
		}
		$session_credit_nonce = wp_create_nonce( 'gather_grove_admin_session_credit_action' );

		Ui::card_open(
			__( 'Session Credits', 'gather-grove-booking' ),
			__( 'Per-class-type bookable session entitlements. A valid credit is consumed automatically when the client books a matching class type.', 'gather-grove-booking' ),
			'',
			'gg-booking-session-credits-card'
		);

		if ( empty( $session_credit_lots ) ) {
			Ui::empty_state( __( 'No session credits on file.', 'gather-grove-booking' ), '', '', '', true );
		} else {
			Ui::table_open( [
				__( 'Class Type', 'gather-grove-booking' ),
				[ 'label' => __( 'Remaining', 'gather-grove-booking' ), 'class' => 'gg-booking-table__num' ],
				[ 'label' => __( 'Granted', 'gather-grove-booking' ), 'class' => 'gg-booking-table__num' ],
				__( 'Expires', 'gather-grove-booking' ),
				__( 'Source', 'gather-grove-booking' ),
			] );

			foreach ( $session_credit_lots as $lot ) {
				$type_name = $class_type_names[ (int) $lot->class_type_id ]
					?? sprintf( /* translators: %d: term id */ __( 'Type #%d', 'gather-grove-booking' ), (int) $lot->class_type_id );
				if ( null === $lot->expires_at ) {
					$expires_str = __( 'Never', 'gather-grove-booking' );
				} else {
					try {
						$expires_str = DateTimeHelper::wp_format( DateTimeHelper::to_local(
							DateTimeHelper::from_db( $lot->expires_at ),
							$timezone
						), $date_format );
					} catch ( \Exception $e ) {
						$expires_str = $lot->expires_at;
					}
				}

				echo '<tr>';
				echo '<td class="gg-booking-table__primary">' . esc_html( $type_name ) . '</td>';
				echo '<td class="gg-booking-table__num">' . esc_html( (string) (int) $lot->count_remaining ) . '</td>';
				echo '<td class="gg-booking-table__num">' . esc_html( (string) (int) $lot->count_granted ) . '</td>';
				echo '<td>' . esc_html( $expires_str ) . '</td>';
				echo '<td>' . esc_html( (string) $lot->source ) . '</td>';
				echo '</tr>';
			}

			Ui::table_close();
		}

		if ( current_user_can( 'gg_manage_bookings' ) && ! empty( $class_type_names ) ) :
			?>
			<form class="gg-booking-session-credit-grant-form gg-booking-inline-form">
				<input type="hidden" name="client_id" value="<?php echo esc_attr( (string) $gg_client_id ); ?>" />
				<input type="hidden" name="nonce" value="<?php echo esc_attr( $session_credit_nonce ); ?>" />
				<label>
					<?php esc_html_e( 'Class type', 'gather-grove-booking' ); ?><br />
					<select name="class_type_id" required>
						<?php foreach ( $class_type_names as $ct_id => $ct_name ) : ?>
							<option value="<?php echo esc_attr( (string) $ct_id ); ?>"><?php echo esc_html( $ct_name ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<label>
					<?php esc_html_e( 'Count', 'gather-grove-booking' ); ?><br />
					<input type="number" name="count" min="1" step="1" value="1" required class="small-text" />
				</label>
				<label>
					<?php esc_html_e( 'Expires (optional)', 'gather-grove-booking' ); ?><br />
					<input type="date" name="expires_at" />
				</label>
				<label class="gg-booking-quiet-field">
					<input type="checkbox" name="quiet" value="1" />
					<?php esc_html_e( "Don't email the client", 'gather-grove-booking' ); ?>
				</label>
				<button type="submit" class="button button-primary gg-booking-session-credit-grant-btn">
					<?php esc_html_e( 'Grant credits', 'gather-grove-booking' ); ?>
				</button>
				<span class="gg-booking-session-credit-grant-msg gg-booking-muted"></span>
			</form>
			<?php
			$this->enqueue_session_credit_grant_js();
		endif;

		Ui::card_close();
	}

	/**
	 * Session-credit grant handler JS, attached to the already-enqueued admin
	 * handle. Lives in its own method so the ob_start()/ob_get_clean() pair
	 * sits at top level of one function scope — never inside a template
	 * conditional (wp.org Round 8).
	 */
	private function enqueue_session_credit_grant_js(): void {
		ob_start();
		?>
		( function () {
			var form = document.querySelector( '.gg-booking-session-credit-grant-form' );
			if ( ! form ) { return; }
			form.addEventListener( 'submit', function ( e ) {
				e.preventDefault();
				var msg = form.querySelector( '.gg-booking-session-credit-grant-msg' );
				var fd  = new FormData( form );
				fd.append( 'action', 'gather_grove_admin_grant_session_credit' );
				fetch( ajaxurl, { method: 'POST', credentials: 'same-origin', body: fd } )
					.then( function ( r ) { return r.json(); } )
					.then( function ( res ) {
						if ( res && res.success ) {
							if ( msg ) { msg.textContent = ( res.data && res.data.message ) || <?php echo wp_json_encode( __( 'Granted.', 'gather-grove-booking' ) ); ?>; }
							window.location.reload();
						} else {
							var m = ( res && res.data && res.data.message ) || <?php echo wp_json_encode( __( 'Error.', 'gather-grove-booking' ) ); ?>;
							if ( msg ) { msg.textContent = m; }
						}
					} )
					.catch( function () {
						if ( msg ) { msg.textContent = <?php echo wp_json_encode( __( 'Request failed.', 'gather-grove-booking' ) ); ?>; }
					} );
			} );
		} )();
		<?php
		$inline_js = (string) ob_get_clean();
		wp_add_inline_script( 'gather-grove-admin', $inline_js );
	}

	/**
	 * The client's monthly statement (rule 243): the same print-ready page
	 * the client downloads from My Account, opened for staff in a new tab.
	 * Silent when the client has never booked.
	 */
	private function render_statement_card( int $gg_client_id ): void {
		$months = \GatherGrove\Booking\Services\MonthlyStatement::available_months( [ $gg_client_id ] );
		if ( $gg_client_id <= 0 || empty( $months ) ) {
			return;
		}

		$target   = \GatherGrove\Booking\REST\Controllers\StatementController::form_target();
		$keys     = array_keys( $months );
		$selected = $keys[1] ?? $keys[0];

		Ui::card_open( __( 'Monthly statement', 'gather-grove-booking' ) );
		Ui::muted( __( 'Classes booked and attended in a month, with the payments, ready to print or save as a PDF. The client can download the same statement from My Account.', 'gather-grove-booking' ) );
		echo '<form method="get" target="_blank" action="' . esc_url( $target['action'] ) . '" class="gg-booking-statement-form">';
		foreach ( $target['hidden'] as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
		}
		echo '<input type="hidden" name="client" value="' . esc_attr( (string) $gg_client_id ) . '">';
		echo '<label>' . esc_html__( 'Month', 'gather-grove-booking' ) . ' <select name="month">';
		foreach ( $months as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( $key, $selected, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></label> ';
		echo '<button type="submit" class="button">' . esc_html__( 'Open statement', 'gather-grove-booking' ) . '</button>';
		echo '</form>';
		Ui::card_close();
	}

	private function render_tab_bookings(
		int $user_id,
		string $currency,
		string $date_format,
		string $time_format,
		string $timezone
	): void {
		global $wpdb;

		$bookings_t   = DbTables::bookings();
		$sessions_t   = DbTables::sessions();
		$gg_client_id = $this->resolve_gg_client_id( $user_id );

		$bookings = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT b.id, b.booking_type, b.amount_paid, b.payment_status,
				        b.payment_method, b.client_package_id, b.status, b.created_at,
				        s.start_datetime, p.post_title AS class_name,
				        e.purchase_price AS enrollment_price,
				        e.total_sessions AS enrollment_sessions
				 FROM %i b
				 LEFT JOIN %i s ON s.id = b.session_id
				 LEFT JOIN {$wpdb->posts} p ON p.ID = s.class_id
				 LEFT JOIN %i e ON e.id = b.enrollment_id
				 WHERE b.client_id = %d
				 ORDER BY b.created_at DESC",
				$bookings_t,
				$sessions_t,
				DbTables::enrollments(),
				$gg_client_id
			)
		);

		$wp_user      = get_userdata( $user_id );
		$display_name = $wp_user ? (string) $wp_user->display_name : '';

		$book_html = '';
		if ( current_user_can( 'gg_manage_bookings' ) ) {
			$book_html = sprintf(
				'<button type="button" class="button button-primary gg-booking-open-manual-book" data-client-id="%s" data-client-label="%s">%s</button>',
				esc_attr( (string) $gg_client_id ),
				esc_attr( $display_name ),
				esc_html__( '+ Book Session', 'gather-grove-booking' )
			);
		}

		// One package lookup for the table (the Amount + Payment cells read it).
		BookingAmountDisplay::prime_rows( (array) $bookings );

		$this->render_statement_card( $gg_client_id );

		Ui::card_open( __( 'Booking History', 'gather-grove-booking' ), '', $book_html, 'gg-booking-card--table' );

		if ( empty( $bookings ) ) {
			Ui::empty_state( __( 'No bookings found for this client.', 'gather-grove-booking' ), '', '', '', true );
			Ui::card_close();

			return;
		}

		Ui::table_open( [
			__( 'Class', 'gather-grove-booking' ),
			__( 'Session', 'gather-grove-booking' ),
			__( 'Type', 'gather-grove-booking' ),
			__( 'Amount', 'gather-grove-booking' ),
			__( 'Payment', 'gather-grove-booking' ),
			__( 'Status', 'gather-grove-booking' ),
			__( 'Booked', 'gather-grove-booking' ),
			__( 'Actions', 'gather-grove-booking' ),
		] );

		foreach ( $bookings as $booking ) {
			try {
				$session_local = empty( $booking->start_datetime ) ? null : DateTimeHelper::to_local(
					DateTimeHelper::from_db( $booking->start_datetime ),
					$timezone
				);
			} catch ( \Exception $e ) {
				$session_local = null;
			}
			$can_refund = ! in_array( $booking->payment_status ?? '', [ 'refunded', 'free' ], true )
				&& 'confirmed' === ( $booking->status ?? '' )
				&& in_array( $booking->payment_method ?? '', [ 'stripe', 'package', 'balance', 'balance_and_card' ], true );

			$can_cancel = 'confirmed' === ( $booking->status ?? '' );

			echo '<tr>';
			echo '<td class="gg-booking-table__primary">' . esc_html( $booking->class_name ?? '—' ) . '</td>';
			echo '<td>' . ( $session_local ? esc_html( DateTimeHelper::wp_format( $session_local, $date_format . ' ' . $time_format ) ) : '—' ) . '</td>';

			echo '<td>';
			$this->status_badge( (string) ( $booking->booking_type ?? '' ) );
			echo '</td>';

			echo '<td>';
			$this->booking_amount_cell( $booking, $currency );
			echo '</td>';

			echo '<td>';
			$this->status_badge( BookingAmountDisplay::payment_badge_value( $booking ) );
			echo '</td>';

			// `column-status` is what the cancel handler in gather-grove-admin.js
			// looks for when it flips the badge to Cancelled in place.
			echo '<td class="column-status">';
			$this->status_badge( (string) ( $booking->status ?? '' ) );
			echo '</td>';

			echo '<td>' . esc_html( wp_date( $date_format, strtotime( $booking->created_at ) ) ) . '</td>';

			// Actions. The refund feedback span must share the button's parent
			// (the JS reads btn.parentElement), so it sits inside row_actions().
			$actions = '';
			if ( $can_cancel ) {
				$actions .= sprintf(
					'<button type="button" class="button button-small gg-booking-cancel-booking" data-booking-id="%s" data-nonce="%s">%s</button>',
					esc_attr( (string) $booking->id ),
					esc_attr( wp_create_nonce( 'gather_grove_admin_booking_action' ) ),
					esc_html__( 'Cancel', 'gather-grove-booking' )
				);
			}
			if ( $can_refund ) {
				$actions .= sprintf(
					'<button type="button" class="button button-small gg-booking-refund-btn" data-booking-id="%s" data-nonce="%s">%s</button><span class="gg-booking-refund-feedback" style="display:none;"></span>',
					esc_attr( (string) $booking->id ),
					esc_attr( wp_create_nonce( 'gather_grove_process_refund' ) ),
					esc_html__( 'Refund', 'gather-grove-booking' )
				);
			}

			echo '<td>';
			if ( '' !== $actions ) {
				Ui::row_actions( $actions );
			} elseif ( 'refunded' === ( $booking->payment_status ?? '' ) ) {
				Ui::badge( __( 'Refunded', 'gather-grove-booking' ), 'refunded' );
			} else {
				echo '—';
			}
			echo '</td>';

			echo '</tr>';
		}

		Ui::table_close();
		Ui::card_close();
	}

	/**
	 * @param array<string,string> $status_badge_map
	 */
	private function render_tab_packages(
		int $user_id,
		string $currency,
		string $date_format,
		array $status_badge_map
	): void {
		global $wpdb;

		$packages_t   = DbTables::client_packages();
		$gg_client_id = $this->resolve_gg_client_id( $user_id );

		$client_packages = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT cp.*, p.post_title AS package_name, pm.meta_value AS package_type
				 FROM %i cp
				 LEFT JOIN {$wpdb->posts} p ON p.ID = cp.package_id
				 LEFT JOIN {$wpdb->postmeta} pm
				   ON pm.post_id = cp.package_id AND pm.meta_key = %s
				 WHERE cp.client_id = %d
				 ORDER BY cp.purchased_at DESC",
				$packages_t,
				'gg_package_type',
				$gg_client_id
			)
		);

		Ui::card_open( __( 'Packages', 'gather-grove-booking' ), '', '', 'gg-booking-card--table' );

		if ( empty( $client_packages ) ) {
			Ui::empty_state( __( 'No packages purchased yet.', 'gather-grove-booking' ), '', '', '', true );
			Ui::card_close();

			return;
		}

		Ui::table_open( [
			__( 'Package', 'gather-grove-booking' ),
			__( 'Type', 'gather-grove-booking' ),
			__( 'Sessions Remaining', 'gather-grove-booking' ),
			__( 'Sessions Used', 'gather-grove-booking' ),
			__( 'Price', 'gather-grove-booking' ),
			__( 'Purchased', 'gather-grove-booking' ),
			__( 'Expires', 'gather-grove-booking' ),
			__( 'Status', 'gather-grove-booking' ),
			__( 'Actions', 'gather-grove-booking' ),
		] );

		$pkg_action_nonce = wp_create_nonce( 'gather_grove_package_action' );

		foreach ( $client_packages as $pkg ) {
			$remaining       = null === $pkg->sessions_remaining
				? __( 'Unlimited', 'gather-grove-booking' )
				: (string) absint( $pkg->sessions_remaining );
			$expires_display = empty( $pkg->expires_at )
				? __( 'No expiry', 'gather-grove-booking' )
				: wp_date( $date_format, strtotime( $pkg->expires_at ) );
			$pkg_status      = (string) ( $pkg->status ?? '' );
			$pkg_type        = (string) ( $pkg->package_type ?? '' );

			// Rule 250: a pack valid for set dates shows them, and staff can
			// change them (not on a Stripe subscription, not once it ended).
			$can_pkg_dates = false;
			$pkg_days      = [ 'from' => '', 'to' => '' ];
			
			$dates_id = 'gg-booking-pack-dates-' . (int) $pkg->id;

			$can_pkg_refund = in_array( $pkg->status ?? '', [ 'active', 'pending' ], true )
				&& (float) ( $pkg->purchase_price ?? 0 ) > 0
				&& 'free' !== ( $pkg->payment_status ?? '' );
			// Not for a membership or plan billed through Stripe: Expire only
			// closes the local row, so the card kept being charged (rule 204).
			// Those are ended with Cancel on the Memberships tab.
			// Rule 252: a pack waiting for its payment can be closed too
			// (the client never paid); it has granted nothing yet.
			$can_pkg_expire = in_array( $pkg->status ?? '', [ 'active', 'pending', 'awaiting_payment' ], true )
				&& '' === (string) ( $pkg->stripe_subscription_id ?? '' );
			// Adjust button shows for capped packages (NULL sessions_remaining
			// means unlimited — nothing to add to / subtract from). Active /
			// pending / exhausted all permit adjustment; exhausted packages
			// can be revived by adding sessions back.
			$can_pkg_adjust = null !== $pkg->sessions_remaining
				&& in_array( $pkg->status ?? '', [ 'active', 'pending', 'exhausted' ], true );

			// Usage history (rule 168): the pack name is a disclosure button
			// that opens an inline row listing every booking that drew from
			// this pack, every seat handed back and every staff adjustment.
			// Rendered with the tab (same capability), toggled by
			// gather-grove-admin.js — no extra request.
			$show_history = false;
			
			$history_id = 'gg-booking-pack-history-' . (int) $pkg->id;

			echo '<tr>';
			echo '<td class="gg-booking-table__primary">';
			if ( $show_history ) {
				printf(
					'<button type="button" class="gg-booking-pack-history-toggle" aria-expanded="false" aria-controls="%1$s"><span class="gg-booking-pack-history-toggle__caret" aria-hidden="true"></span>%2$s<span class="screen-reader-text"> %3$s</span></button>',
					esc_attr( $history_id ),
					esc_html( $pkg->package_name ?? '—' ),
					esc_html__( '(show usage history)', 'gather-grove-booking' )
				);
			} else {
				echo esc_html( $pkg->package_name ?? '—' );
			}
			echo '</td>';

			echo '<td>';
			Ui::badge( '' === $pkg_type ? '—' : ucwords( str_replace( '_', ' ', $pkg_type ) ), 'neutral' );
			echo '</td>';

			echo '<td>' . esc_html( $remaining ) . '</td>';
			echo '<td>' . esc_html( (string) absint( $pkg->sessions_used ?? 0 ) ) . '</td>';
			echo '<td>' . esc_html( CurrencyHelper::format( (float) $pkg->purchase_price, $currency ) ) . '</td>';
			echo '<td>' . esc_html( wp_date( $date_format, strtotime( $pkg->purchased_at ) ) ) . '</td>';
			echo '<td>' . esc_html( $expires_display ) . '</td>';

			echo '<td>';
			Ui::badge( '' === $pkg_status ? '—' : ucwords( $pkg_status ), $status_badge_map[ $pkg_status ] ?? 'neutral' );
			echo '</td>';

			$actions = '';
			if ( $can_pkg_adjust ) {
				$actions .= sprintf(
					'<button type="button" class="button button-small gg-booking-adjust-package-btn" data-client-package-id="%s" data-package-name="%s" data-sessions-remaining="%s" data-nonce="%s">%s</button>',
					esc_attr( (string) $pkg->id ),
					esc_attr( (string) ( $pkg->package_name ?? '' ) ),
					esc_attr( (string) absint( $pkg->sessions_remaining ) ),
					esc_attr( $pkg_action_nonce ),
					esc_html__( 'Adjust', 'gather-grove-booking' )
				);
			}
			if ( $can_pkg_refund ) {
				$actions .= sprintf(
					'<button type="button" class="button button-small gg-booking-refund-package-btn" data-client-package-id="%s" data-nonce="%s">%s</button>',
					esc_attr( (string) $pkg->id ),
					esc_attr( $pkg_action_nonce ),
					esc_html__( 'Refund', 'gather-grove-booking' )
				);
			}
			if ( $can_pkg_expire ) {
				$actions .= sprintf(
					'<button type="button" class="button button-small gg-booking-expire-package-btn" data-client-package-id="%s" data-nonce="%s">%s</button>',
					esc_attr( (string) $pkg->id ),
					esc_attr( $pkg_action_nonce ),
					esc_html__( 'Expire', 'gather-grove-booking' )
				);
				// Rule 188: staff may close a pack without telling the client.
				$actions .= sprintf(
					'<label class="gg-booking-expire-quiet-label"><input type="checkbox" class="gg-booking-expire-quiet" value="1" /> %s</label>',
					esc_html__( "Don't email the client", 'gather-grove-booking' )
				);
			}
			if ( $can_pkg_dates ) {
				$actions .= sprintf(
					'<button type="button" class="button button-small gg-booking-pack-dates-btn" aria-expanded="false" aria-controls="%s">%s</button>',
					esc_attr( $dates_id ),
					esc_html__( 'Dates', 'gather-grove-booking' )
				);
			}
			if ( '' === $actions ) {
				$actions = '<span>—</span>';
			}
			// The feedback span shares the buttons' parent (the JS reads
			// this.parentElement) — it stays inside row_actions().
			$actions .= '<span class="gg-booking-package-action-feedback" style="display:none;"></span>';

			echo '<td>';
			Ui::row_actions( $actions );
			echo '</td>';

			echo '</tr>';

			// A pack on a payment plan (1.267.0, rule 234): its summary sits
			// on an always-open row under it.
			

			if ( $can_pkg_dates ) {
				printf(
					'<tr id="%1$s" class="gg-booking-pack-dates-row" hidden><td colspan="9"><form class="gg-booking-pack-dates-form" data-client-package-id="%2$s" data-nonce="%3$s">'
					. '<label>%4$s <input type="date" name="valid_from" value="%5$s"></label> '
					. '<label>%6$s <input type="date" name="valid_to" value="%7$s"></label> '
					. '<button type="submit" class="button button-small button-primary">%8$s</button> '
					. '<span class="description">%9$s</span> <span class="gg-booking-pack-dates-feedback" role="status"></span>'
					. '</form></td></tr>',
					esc_attr( $dates_id ),
					esc_attr( (string) $pkg->id ),
					esc_attr( $pkg_action_nonce ),
					esc_html__( 'For classes from', 'gather-grove-booking' ),
					esc_attr( $pkg_days['from'] ),
					esc_html__( 'to', 'gather-grove-booking' ),
					esc_attr( $pkg_days['to'] ),
					esc_html__( 'Save dates', 'gather-grove-booking' ),
					esc_html__( 'The pack will book only classes held between these days (both included). Leave one blank to keep that side open.', 'gather-grove-booking' )
				);
			}

			if ( $show_history ) {
				printf( '<tr id="%s" class="gg-booking-pack-history-row" hidden><td colspan="9">', esc_attr( $history_id ) );
				
				echo '</td></tr>';
			}
		}

		Ui::table_close();
		Ui::card_close();
	}

	/**
	 * @param array<string,string> $status_badge_map
	 */
	private function render_tab_memberships(
		int $user_id,
		string $date_format,
		array $status_badge_map
	): void {
		global $wpdb;

		$packages_t   = DbTables::client_packages();
		$gg_client_id = $this->resolve_gg_client_id( $user_id );

		$memberships = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT cp.*, p.post_title AS package_name
				 FROM %i cp
				 INNER JOIN {$wpdb->posts} p ON p.ID = cp.package_id
				 INNER JOIN {$wpdb->postmeta} pm
				   ON pm.post_id = cp.package_id
				   AND pm.meta_key = %s
				   AND pm.meta_value = 'membership'
				 WHERE cp.client_id = %d
				 ORDER BY cp.purchased_at DESC",
				$packages_t,
				'gg_package_type',
				$gg_client_id
			)
		);

		Ui::card_open( __( 'Memberships', 'gather-grove-booking' ), '', '', 'gg-booking-card--table' );

		if ( empty( $memberships ) ) {
			Ui::empty_state( __( 'No memberships found.', 'gather-grove-booking' ), '', '', '', true );
			Ui::card_close();

			return;
		}

		Ui::table_open( [
			__( 'Package', 'gather-grove-booking' ),
			__( 'Status', 'gather-grove-booking' ),
			__( 'Billing', 'gather-grove-booking' ),
			__( 'Next Billing', 'gather-grove-booking' ),
			__( 'Sessions Remaining', 'gather-grove-booking' ),
			__( 'Purchased', 'gather-grove-booking' ),
			__( 'Actions', 'gather-grove-booking' ),
		] );

		$interval_labels = [
			'week'  => __( 'Weekly', 'gather-grove-booking' ),
			'month' => __( 'Monthly', 'gather-grove-booking' ),
			'year'  => __( 'Annual', 'gather-grove-booking' ),
		];
		$cancel_nonce     = wp_create_nonce( 'gather_grove_cancel_membership' );
		$mem_action_nonce = wp_create_nonce( 'gather_grove_package_action' );

		foreach ( $memberships as $mem ) {
			$mem_status    = (string) ( $mem->status ?? '' );
			$billing_label = $interval_labels[ $mem->billing_interval ?? '' ] ?? (string) ( $mem->billing_interval ?? '—' );
			$next_billing  = empty( $mem->next_billing_date )
				? '—'
				: wp_date( $date_format, strtotime( $mem->next_billing_date ) );
			$remaining     = null === $mem->sessions_monthly_allowance
				? __( 'Unlimited', 'gather-grove-booking' )
				: (string) absint( $mem->sessions_remaining ?? 0 );

			$can_mem_cancel = empty( $mem->cancelled_at )
				&& in_array( $mem_status, [ 'active', 'pending' ], true );
			$can_mem_refund = in_array( $mem->status ?? '', [ 'active', 'pending' ], true )
				&& ! empty( $mem->stripe_subscription_id );
			// Adjust sessions: only for capped allowance memberships
			// (sessions_monthly_allowance NOT NULL means there's a
			// per-period cap to adjust against). Unlimited memberships
			// have nothing to add/subtract.
			$can_mem_adjust = null !== $mem->sessions_monthly_allowance
				&& null !== $mem->sessions_remaining
				&& in_array( $mem_status, [ 'active', 'pending' ], true );

			echo '<tr>';
			echo '<td class="gg-booking-table__primary">' . esc_html( $mem->package_name ?? '—' ) . '</td>';

			// The status badge is the row's FIRST .gg-badge — the cancel
			// handler in gather-grove-admin.js flips it to Cancelled in place.
			echo '<td><div class="gg-booking-table__stack">';
			Ui::badge( '' === $mem_status ? '—' : ucwords( $mem_status ), $status_badge_map[ $mem_status ] ?? 'neutral' );
			// Stripe's "pause payment collection" (rule 215, spec §9 Q5): shown,
			// never acted on — access and status are as they were.
			if ( \GatherGrove\Booking\Services\SubscriptionState::billing_paused( $mem ) ) {
				Ui::badge( __( 'Billing paused in Stripe', 'gather-grove-booking' ), 'neutral' );
			}
			if ( ! empty( $mem->cancelled_at ) && 'active' === $mem_status ) {
				Ui::badge( __( 'Cancels at period end', 'gather-grove-booking' ), 'warning' );
				if ( ! empty( $mem->next_billing_date ) ) {
					Ui::muted( sprintf(
						/* translators: %s: date */
						__( 'Access until %s', 'gather-grove-booking' ),
						wp_date( $date_format, strtotime( $mem->next_billing_date ) )
					) );
				}
			}
			echo '</div></td>';

			echo '<td>' . esc_html( $billing_label ) . '</td>';
			echo '<td>' . esc_html( $next_billing ) . '</td>';
			echo '<td>' . esc_html( $remaining ) . '</td>';
			echo '<td>' . esc_html( wp_date( $date_format, strtotime( $mem->purchased_at ) ) ) . '</td>';

			echo '<td><div class="gg-booking-table__stack gg-booking-table__stack--actions">';
			if ( $can_mem_adjust ) {
				printf(
					'<button type="button" class="button button-small gg-booking-adjust-package-btn" data-client-package-id="%s" data-package-name="%s" data-sessions-remaining="%s" data-is-membership="1" data-nonce="%s">%s</button>',
					esc_attr( (string) $mem->id ),
					esc_attr( (string) ( $mem->package_name ?? '' ) ),
					esc_attr( (string) absint( $mem->sessions_remaining ?? 0 ) ),
					esc_attr( $mem_action_nonce ),
					esc_html__( 'Adjust Sessions', 'gather-grove-booking' )
				);
			}
			if ( $can_mem_cancel ) {
				printf(
					'<button type="button" class="button button-small gg-booking-admin-cancel-membership" data-id="%d" data-nonce="%s">%s</button>',
					absint( $mem->id ),
					esc_attr( $cancel_nonce ),
					esc_html__( 'Cancel Now', 'gather-grove-booking' )
				);
			}
			if ( $can_mem_refund ) {
				printf(
					'<button type="button" class="button button-small gg-booking-refund-membership-btn" data-client-package-id="%s" data-nonce="%s">%s</button>',
					esc_attr( (string) $mem->id ),
					esc_attr( wp_create_nonce( 'gather_grove_refund_membership' ) ),
					esc_html__( 'Refund Last Charge', 'gather-grove-booking' )
				);
			}
			if ( ! $can_mem_cancel && ! $can_mem_refund && ! $can_mem_adjust ) {
				echo '—';
			}
			echo '</div></td>';

			echo '</tr>';

			
		}

		Ui::table_close();
		Ui::card_close();
	}

	/**
	 * Renders the Purchases tab — chronological ledger of all gg_transactions
	 * for a client with per-row refund actions for eligible transactions.
	 */
	private function render_tab_purchases(
		int $user_id,
		string $currency,
		string $date_format,
		string $time_format,
		string $timezone
	): void {
		global $wpdb;

		$gg_client_id = $this->resolve_gg_client_id( $user_id );

		// A household's memberships are bought FOR the dependent, so the
		// transaction is filed against the child's gg_clients row — and a
		// child has no WP user. Scoping this ledger to the payer's own
		// client id alone left the payer's Purchases tab empty while their
		// money still counted in Reports. Include the dependents they pay for.
		$transactions = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.*,
				        p.post_title AS package_name,
				        b_session.start_datetime,
				        b_class.post_title AS class_name,
				        COALESCE( NULLIF( tc.name, '' ), u_tc.display_name ) AS member_name,
				        tc.household_parent_id AS member_parent_id
				 FROM %i t
				 LEFT JOIN {$wpdb->posts} p
				    ON t.package_id = p.ID
				 LEFT JOIN %i bk
				    ON t.booking_id = bk.id
				 LEFT JOIN %i b_session
				    ON bk.session_id = b_session.id
				 LEFT JOIN {$wpdb->posts} b_class
				    ON b_session.class_id = b_class.ID
				 LEFT JOIN %i tc
				    ON tc.id = t.client_id
				 LEFT JOIN {$wpdb->users} u_tc
				    ON u_tc.ID = tc.user_id
				 WHERE t.client_id = %d
				    OR tc.household_parent_id = %d
				 ORDER BY t.created_at DESC",
				DbTables::transactions(),
				DbTables::bookings(),
				DbTables::sessions(),
				DbTables::clients(),
				$gg_client_id,
				$gg_client_id
			)
		);

		$refund_nonce = wp_create_nonce( 'gather_grove_process_refund' );
		$pkg_nonce    = wp_create_nonce( 'gather_grove_package_action' );
		$mem_nonce    = wp_create_nonce( 'gather_grove_refund_membership' );

		Ui::card_open( __( 'All Purchases & Transactions', 'gather-grove-booking' ), '', '', 'gg-booking-card--table' );

		if ( empty( $transactions ) ) {
			Ui::empty_state( __( 'No transactions found for this client.', 'gather-grove-booking' ), '', '', '', true );
			Ui::card_close();

			return;
		}

		Ui::table_open( [
			__( 'Date', 'gather-grove-booking' ),
			__( 'Description', 'gather-grove-booking' ),
			__( 'Member', 'gather-grove-booking' ),
			__( 'Type', 'gather-grove-booking' ),
			[ 'label' => __( 'Amount', 'gather-grove-booking' ), 'class' => 'gg-booking-table__num' ],
			__( 'Status', 'gather-grove-booking' ),
			__( 'Actions', 'gather-grove-booking' ),
		] );

		foreach ( $transactions as $txn ) {
			$txn_type   = (string) ( $txn->type ?? '' );
			$txn_status = (string) ( $txn->status ?? 'completed' );
			$txn_amount = (float) ( $txn->amount ?? 0 );
			$txn_date   = wp_date( $date_format, strtotime( $txn->created_at ) );

			$description = TransactionService::display_description( $txn_type, (string) ( $txn->description ?? '' ) );
			if ( '' === $description ) {
				if ( ! empty( $txn->class_name ) ) {
					$description = (string) $txn->class_name;
				} elseif ( ! empty( $txn->package_name ) ) {
					$description = (string) $txn->package_name;
				} else {
					$description = ucwords( str_replace( '_', ' ', $txn_type ) );
				}
			}

			// Agreement Terms acknowledgment (recorded on the purchase row's
			// meta JSON at checkout — version frozen onto the order).
			$txn_meta      = json_decode( (string) ( $txn->meta ?? '' ), true );
			$agreement_ack = '';
			if ( is_array( $txn_meta ) && ! empty( $txn_meta['agreement_acknowledged'] ) ) {
				$ack_version   = (string) ( $txn_meta['agreement_version'] ?? '' );
				$ack_at_raw    = (string) ( $txn_meta['agreement_agreed_at'] ?? '' );
				$ack_at        = '' !== $ack_at_raw ? wp_date( $date_format, strtotime( $ack_at_raw ) ) : '';
				$agreement_ack = trim( sprintf(
					/* translators: 1: terms version, 2: date agreed */
					__( 'Terms v%1$s agreed %2$s', 'gather-grove-booking' ),
					'' !== $ack_version ? $ack_version : '1',
					$ack_at
				) );
			}

			$is_positive   = $txn_amount > 0;
			$not_refunded  = 'refunded' !== $txn_status;
			$is_stripe     = 'stripe' === ( $txn->payment_method ?? '' );
			$has_stripe_id = ! empty( $txn->stripe_id );

			$can_refund_txn = $is_positive && $not_refunded && $is_stripe && $has_stripe_id;

			$amount_display = $txn_amount < 0
				? '−' . CurrencyHelper::format( abs( $txn_amount ), $currency )
				: CurrencyHelper::format( $txn_amount, $currency );

			$type_variant = match ( $txn_type ) {
				'purchase'            => 'confirmed',
				'membership',
				'membership_renewal'  => 'pending',
				'refund'              => 'cancelled',
				'free', 'comp'        => 'type',
				default               => 'neutral',
			};

			$status_variant = match ( $txn_status ) {
				'completed' => 'confirmed',
				'refunded'  => 'cancelled',
				'failed'    => 'cancelled',
				default     => 'neutral',
			};

			echo '<tr>';
			echo '<td>' . esc_html( $txn_date ) . '</td>';

			echo '<td><div class="gg-booking-table__stack"><span>' . esc_html( $description ) . '</span>';
			if ( '' !== $agreement_ack ) {
				Ui::muted( $agreement_ack );
			}
			echo '</div></td>';

			// Whose membership this was, and whether that is somebody other
			// than the client whose record we are looking at.
			$member_label = (string) ( $txn->member_name ?? '' );
			echo '<td>';
			if ( '' === $member_label ) {
				echo '&mdash;';
			} else {
				echo '<div class="gg-booking-table__stack"><span>' . esc_html( $member_label ) . '</span>';
				if ( ! empty( $txn->member_parent_id ) ) {
					Ui::muted( __( 'household member', 'gather-grove-booking' ) );
				}
				echo '</div>';
			}
			echo '</td>';

			echo '<td>';
			Ui::badge( ucwords( str_replace( '_', ' ', $txn_type ) ), $type_variant );
			echo '</td>';

			printf(
				'<td class="gg-booking-table__num%s">%s</td>',
				esc_attr( $txn_amount < 0 ? ' gg-booking-amount--negative' : '' ),
				esc_html( $amount_display )
			);

			echo '<td>';
			Ui::badge( ucwords( $txn_status ), $status_variant );
			echo '</td>';

			$actions = '';
			if ( $can_refund_txn ) {
				if ( ! empty( $txn->booking_id ) ) {
					$actions = sprintf(
						'<button type="button" class="button button-small gg-booking-refund-btn" data-booking-id="%s" data-nonce="%s">%s</button>',
						esc_attr( (string) $txn->booking_id ),
						esc_attr( $refund_nonce ),
						esc_html__( 'Refund', 'gather-grove-booking' )
					);
				} elseif ( ! empty( $txn->client_package_id ) && in_array( $txn_type, [ 'purchase', 'free' ], true ) ) {
					$actions = sprintf(
						'<button type="button" class="button button-small gg-booking-refund-package-btn" data-client-package-id="%s" data-nonce="%s">%s</button>',
						esc_attr( (string) $txn->client_package_id ),
						esc_attr( $pkg_nonce ),
						esc_html__( 'Refund', 'gather-grove-booking' )
					);
				} elseif ( ! empty( $txn->client_package_id ) && in_array( $txn_type, [ 'membership', 'membership_renewal' ], true ) ) {
					$actions = sprintf(
						'<button type="button" class="button button-small gg-booking-refund-membership-btn" data-client-package-id="%s" data-nonce="%s">%s</button>',
						esc_attr( (string) $txn->client_package_id ),
						esc_attr( $mem_nonce ),
						esc_html__( 'Refund', 'gather-grove-booking' )
					);
				}
			}
			if ( '' === $actions ) {
				$actions = '<span>—</span>';
			}
			// Shares the button's parent — the JS reads this.parentElement.
			$actions .= '<span class="gg-booking-txn-feedback gg-booking-muted" style="display:none;"></span>';

			echo '<td>';
			Ui::row_actions( $actions );
			echo '</td>';

			echo '</tr>';
		}

		Ui::table_close();
		Ui::card_close();
	}

	/**
	 * AJAX: refund a package purchase — the whole purchase, through
	 * PurchaseRefund (the one path Front Desk's approved refunds use too).
	 */
	public function ajax_refund_package_purchase(): void {
		check_ajax_referer( 'gather_grove_package_action', 'nonce' );

		if ( ! current_user_can( 'gg_manage_clients' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ] );
		}

		$result = \GatherGrove\Booking\Services\PurchaseRefund::refund_package( absint( $_POST['client_package_id'] ?? 0 ) );
		if ( empty( $result['ok'] ) ) {
			wp_send_json_error( [ 'message' => (string) $result['message'] ] );
		}

		wp_send_json_success( [ 'message' => (string) $result['message'] ] );
	}

	/**
	 * AJAX: mark a client package as expired immediately. No refund is issued.
	 */

	public function ajax_expire_client_package(): void {
		check_ajax_referer( 'gather_grove_package_action', 'nonce' );

		if ( ! current_user_can( 'gg_manage_clients' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ] );
		}

		global $wpdb;

		$client_package_id = absint( $_POST['client_package_id'] ?? 0 );
		if ( ! $client_package_id ) {
			wp_send_json_error( [ 'message' => __( 'Invalid package.', 'gather-grove-booking' ) ] );
		}

		$before = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT client_id, package_id, status, sessions_remaining, stripe_subscription_id FROM %i WHERE id = %d',
				DbTables::client_packages(),
				$client_package_id
			)
		);

		// Rule 204: Expire writes only the local row. On a membership or plan
		// billed through Stripe that left the subscription charging every
		// month with no booking access — they end through Cancel instead.
		if ( $before && '' !== (string) ( $before->stripe_subscription_id ?? '' ) ) {
			wp_send_json_error(
				[ 'message' => __( 'This membership is billed through Stripe. Use Cancel on the client\'s Memberships tab so their card stops being charged.', 'gather-grove-booking' ) ],
				409
			);
		}

		// Rules 212 + 213: staff ending a live pack ends the access it granted
		// (audit $-5) through the one path, ProductAccess::end_access(): the
		// status, its future bookings, product/access_ended and today's
		// product_refunded (reason 'expired'). Not for one already ended, nor
		// an exhausted pack: a used-up pack keeps its courses, and expiring it
		// changes nothing it granted — that one only has its status written.
		if ( $before && in_array( (string) $before->status, [ 'active', 'pending', 'paused' ], true ) ) {
			\GatherGrove\Booking\Services\ProductAccess::end_access( (object) [ 'id' => $client_package_id ], 'expired', [ 'source' => 'admin' ] );
			$updated = 1;
		} else {
			$updated = $wpdb->update(
				DbTables::client_packages(),
				[
					'status'     => 'expired',
					'expires_at' => current_time( 'mysql', true ),
				],
				[ 'id' => $client_package_id ],
				[ '%s', '%s' ],
				[ '%d' ]
			);
		}

		if ( false === $updated ) {
			wp_send_json_error( [ 'message' => __( 'Could not expire package.', 'gather-grove-booking' ) ] );
		}

		\GatherGrove\Booking\Utilities\Logger::info( 'Package expired by admin', [
			'client_package_id' => $client_package_id,
			'expired_by'        => get_current_user_id(),
		] );

		// Rule 187: the client is told the pack was closed (one email). Not
		// for one that had already ended.
		if ( $before && in_array( (string) $before->status, [ 'active', 'pending', 'exhausted', 'paused' ], true )
			&& \GatherGrove\Booking\Services\AccountNotice::quiet_requested( $_POST ) ) {
			// "Don't email the client" (rule 188): nothing sent, logged.
			\GatherGrove\Booking\Services\AccountNotice::staff_silenced( \GatherGrove\Booking\Services\AccountNotice::SESSIONS, (int) $before->client_id, $client_package_id, 'client_package' );
		} elseif ( $before && in_array( (string) $before->status, [ 'active', 'pending', 'exhausted', 'paused' ], true ) ) {
			\GatherGrove\Booking\Services\AccountNotice::sessions_adjusted(
				(int) $before->client_id,
				'expired',
				[
					'name'       => html_entity_decode( (string) get_the_title( (int) $before->package_id ), ENT_QUOTES ),
					'left'       => null !== $before->sessions_remaining ? (int) $before->sessions_remaining : null,
					'related_id' => $client_package_id,
				]
			);
		}

		wp_send_json_success( [ 'message' => __( 'Package expired.', 'gather-grove-booking' ) ] );
	}

	/**
	 * AJAX: manually adjust sessions_remaining on a client package or
	 * membership. Used to gift sessions, forgive a no-show, or correct
	 * a data entry mistake. Delegates to PackageService::adjust_sessions()
	 * for the transactional mutation + audit trail.
	 */
	public function ajax_adjust_package_sessions(): void {
		check_ajax_referer( 'gather_grove_package_action', 'nonce' );

		if ( ! current_user_can( 'gg_manage_bookings' ) && ! current_user_can( 'gg_manage_clients' ) ) {
			wp_send_json_error(
				[ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ],
				403
			);
		}

		$client_package_id = absint( $_POST['client_package_id'] ?? 0 );
		$delta             = intval( wp_unslash( $_POST['delta'] ?? 0 ) );
		$reason            = sanitize_text_field( wp_unslash( $_POST['reason'] ?? '' ) );

		if ( $client_package_id <= 0 ) {
			wp_send_json_error( [ 'message' => __( 'Invalid package.', 'gather-grove-booking' ) ], 400 );
		}
		if ( 0 === $delta ) {
			wp_send_json_error( [ 'message' => __( 'Adjustment amount must be non-zero.', 'gather-grove-booking' ) ], 400 );
		}
		if ( $delta < -999 || $delta > 999 ) {
			wp_send_json_error( [ 'message' => __( 'Adjustment must be between -999 and +999.', 'gather-grove-booking' ) ], 400 );
		}

		
		// the free WordPress.org build; packages don't exist there. Neutral
		// wording — this negated guard IS the free-build path (wp.org Round 9).
					wp_send_json_error( [ 'message' => __( 'Packages are not available on this site.', 'gather-grove-booking' ) ], 400 );
		

		
		// it from the free build (the negated guard above dies there).
		
	}

	/**
	 * AJAX: refund the most recent completed membership charge, through
	 * PurchaseRefund (shared with Front Desk's approved refunds).
	 */
	public function ajax_refund_membership_charge(): void {
		check_ajax_referer( 'gather_grove_refund_membership', 'nonce' );

		if ( ! current_user_can( 'gg_manage_clients' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ] );
		}

		$client_package_id = absint( $_POST['client_package_id'] ?? 0 );
		if ( ! $client_package_id ) {
			wp_send_json_error( [ 'message' => __( 'Invalid membership.', 'gather-grove-booking' ) ] );
		}

		$charge = \GatherGrove\Booking\Services\PurchaseRefund::latest_membership_charge( $client_package_id );
		$result = \GatherGrove\Booking\Services\PurchaseRefund::refund_membership_charge( null !== $charge ? (int) $charge->id : 0 );
		if ( empty( $result['ok'] ) ) {
			wp_send_json_error( [ 'message' => (string) $result['message'] ] );
		}

		wp_send_json_success( [ 'message' => (string) $result['message'] ] );
	}

	/**
	 * @param object|null $client_record
	 */
	private function render_tab_profile( int $user_id, \WP_User $user, $client_record ): void {
		Ui::card_open( __( 'Profile', 'gather-grove-booking' ), '', '', 'gg-booking-form-card' );
		?>
		<form id="gg-booking-client-profile-form">
			<input type="hidden" name="user_id" value="<?php echo absint( $user_id ); ?>">
			<input type="hidden" name="nonce" value="<?php echo esc_attr( wp_create_nonce( 'gather_grove_admin_client_profile' ) ); ?>">

			<table class="form-table">
				<tr>
					<th><?php esc_html_e( 'First Name', 'gather-grove-booking' ); ?></th>
					<td>
						<input type="text" name="first_name" class="regular-text"
							value="<?php echo esc_attr( $user->first_name ); ?>">
					</td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'Last Name', 'gather-grove-booking' ); ?></th>
					<td>
						<input type="text" name="last_name" class="regular-text"
							value="<?php echo esc_attr( $user->last_name ); ?>">
					</td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'Email', 'gather-grove-booking' ); ?></th>
					<td>
						<input type="email" class="regular-text gg-booking-input--readonly"
							value="<?php echo esc_attr( $user->user_email ); ?>" readonly>
						<p class="description">
							<?php esc_html_e( 'Email is managed via WordPress user settings.', 'gather-grove-booking' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'Phone', 'gather-grove-booking' ); ?></th>
					<td>
						<input type="tel" name="phone" class="regular-text"
							value="<?php echo esc_attr( $client_record->phone ?? '' ); ?>">
					</td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'Birthday', 'gather-grove-booking' ); ?></th>
					<td>
						<input type="date" name="birthday"
							value="<?php echo esc_attr( $client_record->birthday ?? '' ); ?>">
					</td>
				</tr>
				<?php if ( BirthdayMonth::is_month_mode() ) : ?>
					<?php
					$gg_birth_month = BirthdayMonth::sanitize( $client_record->birth_month ?? null )
						?? BirthdayMonth::from_date( (string) ( $client_record->birthday ?? '' ) )
						?? BirthdayMonth::from_date( (string) ( $client_record->date_of_birth ?? '' ) );
					?>
				<tr>
					<th><label for="gg-booking-admin-birth-month"><?php esc_html_e( 'Birthday month', 'gather-grove-booking' ); ?></label></th>
					<td>
						<select id="gg-booking-admin-birth-month" name="birth_month">
							<option value=""><?php esc_html_e( '—', 'gather-grove-booking' ); ?></option>
							<?php foreach ( BirthdayMonth::options() as $gg_month => $gg_month_label ) : ?>
								<option value="<?php echo esc_attr( (string) $gg_month ); ?>" <?php selected( $gg_birth_month, $gg_month ); ?>><?php echo esc_html( $gg_month_label ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'For when you only know the month. A full birthday above, when filled in, sets the month for you.', 'gather-grove-booking' ); ?></p>
					</td>
				</tr>
				<?php endif; ?>
				<tr>
					<th><?php esc_html_e( 'Bio', 'gather-grove-booking' ); ?></th>
					<td>
						<textarea name="bio" rows="4" class="large-text"><?php echo esc_textarea( $client_record->bio ?? '' ); ?></textarea>
					</td>
				</tr>
			</table>

			<h3 class="gg-card__subtitle"><?php esc_html_e( 'Address', 'gather-grove-booking' ); ?></h3>
			<table class="form-table">
				<tr>
					<th><?php esc_html_e( 'Address Line 1', 'gather-grove-booking' ); ?></th>
					<td>
						<input type="text" name="address_1" class="regular-text"
							value="<?php echo esc_attr( $client_record->address_1 ?? '' ); ?>">
					</td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'Address Line 2', 'gather-grove-booking' ); ?></th>
					<td>
						<input type="text" name="address_2" class="regular-text"
							value="<?php echo esc_attr( $client_record->address_2 ?? '' ); ?>">
					</td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'City', 'gather-grove-booking' ); ?></th>
					<td>
						<input type="text" name="city" class="regular-text"
							value="<?php echo esc_attr( $client_record->city ?? '' ); ?>">
					</td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'State', 'gather-grove-booking' ); ?></th>
					<td>
						<input type="text" name="state" class="regular-text"
							value="<?php echo esc_attr( $client_record->state ?? '' ); ?>">
					</td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'ZIP', 'gather-grove-booking' ); ?></th>
					<td>
						<input type="text" name="zip" class="regular-text"
							value="<?php echo esc_attr( $client_record->zip ?? '' ); ?>">
					</td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'Country', 'gather-grove-booking' ); ?></th>
					<td>
						<input type="text" name="country" class="regular-text"
							value="<?php echo esc_attr( $client_record->country ?? 'US' ); ?>">
					</td>
				</tr>
			</table>

			<h3 class="gg-card__subtitle"><?php esc_html_e( 'Emergency Contact', 'gather-grove-booking' ); ?></h3>
			<table class="form-table">
				<tr>
					<th><?php esc_html_e( 'Name', 'gather-grove-booking' ); ?></th>
					<td>
						<input type="text" name="emergency_contact_name" class="regular-text"
							value="<?php echo esc_attr( $client_record->emergency_contact_name ?? '' ); ?>">
					</td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'Phone', 'gather-grove-booking' ); ?></th>
					<td>
						<input type="tel" name="emergency_contact_phone" class="regular-text"
							value="<?php echo esc_attr( $client_record->emergency_contact_phone ?? '' ); ?>">
					</td>
				</tr>
			</table>

			<?php $this->render_custom_fields_form( $client_record ); ?>

			<?php $this->render_badges_picker( $client_record ); ?>

			<p class="submit">
				<button type="button" id="gg-booking-save-client-profile" class="button button-primary">
					<?php esc_html_e( 'Save Profile', 'gather-grove-booking' ); ?>
				</button>
				<span id="gg-booking-profile-save-feedback" class="gg-booking-inline-feedback" style="display:none;"></span>
			</p>
		</form>
		<?php
		Ui::card_close();

		$this->render_client_notification_prefs_summary( $client_record );
	}

	/**
	 * Renders the Profile-tab "Custom Fields" section (v0.7.68 / rule 133).
	 * Wraps the row helper in its own <h3> + <table> so the profile tab
	 * gets a clean visual break from the built-in fields above.
	 */
	private function render_custom_fields_form( ?object $client_record ): void {
		$schema = self::get_custom_fields_schema();
		if ( empty( $schema ) ) {
			return;
		}
		?>
		<h3 class="gg-card__subtitle"><?php esc_html_e( 'Custom Fields', 'gather-grove-booking' ); ?></h3>
		<table class="form-table">
			<?php self::render_custom_fields_rows( $client_record ); ?>
		</table>
		<?php
	}

	/**
	 * Renders just the `<tr>` rows for the configured custom fields.
	 * Caller wraps in their own `<table>` so the same markup can drop
	 * into the Profile tab (with its own h3 + table) and the Add Client
	 * modal (which uses a single table for ALL fields).
	 *
	 * Static so the Add Client modal renderer can call it without an
	 * instance.
	 *
	 * @param object|null $client_record gg_clients row, or null for new
	 *                                   client (Add Client modal context).
	 */
	public static function render_custom_fields_rows( ?object $client_record ): void {
		$schema = self::get_custom_fields_schema();
		if ( empty( $schema ) ) {
			return;
		}

		$values = is_object( $client_record ) && ! empty( $client_record->custom_fields )
			? ( json_decode( (string) $client_record->custom_fields, true ) ?: [] )
			: [];
		$values = is_array( $values ) ? $values : [];

		foreach ( $schema as $field ) {
			$slug  = (string) $field['slug'];
			$label = (string) $field['label'];
			$type  = (string) $field['type'];
			$value = $values[ $slug ] ?? '';
			$name  = 'custom_fields[' . $slug . ']';
			$id    = 'gg-booking-cf-' . sanitize_html_class( $slug );
			?>
			<tr>
				<th><label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label></th>
				<td>
					<?php switch ( $type ) :
						case 'textarea': ?>
							<textarea id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>" rows="3" class="large-text gg-booking-cf-input"><?php echo esc_textarea( (string) $value ); ?></textarea>
							<?php break;
						case 'select': ?>
							<select id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>" class="regular-text gg-booking-cf-input">
								<option value=""><?php esc_html_e( '— Select —', 'gather-grove-booking' ); ?></option>
								<?php foreach ( ( $field['options'] ?? [] ) as $opt ) : ?>
									<option value="<?php echo esc_attr( $opt ); ?>" <?php selected( (string) $value, $opt ); ?>>
										<?php echo esc_html( $opt ); ?>
									</option>
								<?php endforeach; ?>
							</select>
							<?php break;
						case 'checkbox': ?>
							<label><input type="checkbox" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>" value="1" class="gg-booking-cf-input" <?php checked( '1' === (string) $value ); ?> /> <?php esc_html_e( 'Yes', 'gather-grove-booking' ); ?></label>
							<?php break;
						case 'number': ?>
							<input type="number" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="regular-text gg-booking-cf-input" />
							<?php break;
						case 'date': ?>
							<input type="date" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="gg-booking-cf-input" />
							<?php break;
						default: ?>
							<input type="text" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="regular-text gg-booking-cf-input" />
							<?php break;
					endswitch; ?>
				</td>
			</tr>
			<?php
		}
	}

	/**
	 * Returns the studio-defined custom field schema (v0.7.68 / rule 133).
	 * Single read point for both the form renderer and the AJAX save
	 * handlers — so a schema change at settings save time is visible to
	 * everything immediately on next page load.
	 *
	 * @return array<int, array{slug:string, label:string, type:string, options:array<int,string>}>
	 */
	public static function get_custom_fields_schema(): array {
		$schema = SettingsManager::get( 'general.custom_client_fields', [] );
		return is_array( $schema ) ? $schema : [];
	}

	// ---------------------------------------------------------------------------
	// Custom client badges (v0.7.69 / rule 134)
	// ---------------------------------------------------------------------------

	/**
	 * Returns the studio-defined badge schema. Same single-read pattern
	 * as the custom-fields schema — both the picker, the chip renderer,
	 * and the sanitize-from-POST helper read through this so a settings
	 * save propagates everywhere on next page load.
	 *
	 * @return array<int, array{slug:string, label:string, emoji:string, color:string}>
	 */
	public static function get_badges_schema(): array {
		$schema = SettingsManager::get( 'general.custom_client_badges', [] );
		return is_array( $schema ) ? $schema : [];
	}

	/**
	 * Decodes the per-client assigned badge slugs from a gg_clients row.
	 * Returns an empty array when the column is NULL / malformed JSON.
	 *
	 * @return array<int, string> Badge slugs (raw — caller is
	 *                            responsible for filtering against the
	 *                            current schema if stale slugs should
	 *                            disappear from rendering).
	 */
	public static function get_client_assigned_badges( ?object $client_record ): array {
		if ( ! is_object( $client_record ) || empty( $client_record->badges ) ) {
			return [];
		}
		$decoded = json_decode( (string) $client_record->badges, true );
		if ( ! is_array( $decoded ) ) {
			return [];
		}
		return array_values( array_filter( array_map( 'strval', $decoded ) ) );
	}

	/**
	 * Extracts + sanitizes the assigned-badge slugs from $_POST['badges'].
	 * Whitelists against the configured schema so a stale or smuggled
	 * slug never makes it into the JSON blob.
	 *
	 * @return array<int, string>
	 */
	public static function sanitize_badges_from_post(): array {
		$schema = self::get_badges_schema();
		if ( empty( $schema ) ) {
			return [];
		}

		$valid_slugs = array_column( $schema, 'slug' );
		// Sanitized at intake (map_deep) and again element-wise via sanitize_key()
		// below; nonce is verified by the calling save handler.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in caller.
		$raw         = isset( $_POST['badges'] ) ? map_deep( wp_unslash( $_POST['badges'] ), 'sanitize_text_field' ) : [];

		if ( ! is_array( $raw ) ) {
			return [];
		}

		$out = [];
		foreach ( $raw as $slug ) {
			$slug = sanitize_key( (string) $slug );
			if ( '' !== $slug && in_array( $slug, $valid_slugs, true ) && ! in_array( $slug, $out, true ) ) {
				$out[] = $slug;
			}
		}

		return $out;
	}

	/**
	 * Renders the assigned-badges chip row (used on the client detail
	 * header). Filters orphaned slugs (badges removed from the schema
	 * after the assignment was made) so the UI only ever shows live
	 * badges. Returns nothing when no badges are assigned — caller can
	 * conditionally render a divider/wrapper.
	 */
	public static function render_assigned_badges( ?object $client_record ): void {
		$schema = self::get_badges_schema();
		if ( empty( $schema ) ) {
			return;
		}

		$assigned = self::get_client_assigned_badges( $client_record );
		if ( empty( $assigned ) ) {
			return;
		}

		// Index schema by slug for O(1) lookup.
		$by_slug = [];
		foreach ( $schema as $b ) {
			$by_slug[ $b['slug'] ] = $b;
		}

		echo '<div class="gg-booking-client-badges">';
		foreach ( $assigned as $slug ) {
			if ( ! isset( $by_slug[ $slug ] ) ) {
				continue; // Orphaned slug — silently hidden.
			}
			$b     = $by_slug[ $slug ];
			$color = (string) ( $b['color'] ?? '#e0e7ff' );
			printf(
				'<span class="gg-booking-client-badge" style="--gg-client-badge-bg:%s;--gg-client-badge-fg:%s;">',
				esc_attr( $color ),
				esc_attr( self::contrast_text_color( $color ) )
			);
			if ( ! empty( $b['emoji'] ) ) {
				echo '<span class="gg-booking-client-badge__emoji">' . esc_html( (string) $b['emoji'] ) . '</span>';
			}
			echo '<span class="gg-booking-client-badge__label">' . esc_html( (string) $b['label'] ) . '</span>';
			echo '</span>';
		}
		echo '</div>';
	}

	/**
	 * Renders the badge picker for the Profile tab. Checkbox list of
	 * all defined badges with the assigned ones pre-checked. The
	 * `name="badges[]"` array shape lets `sanitize_badges_from_post`
	 * read directly from $_POST.
	 */
	private function render_badges_picker( ?object $client_record ): void {
		$schema = self::get_badges_schema();
		if ( empty( $schema ) ) {
			return;
		}

		$assigned = array_flip( self::get_client_assigned_badges( $client_record ) );
		?>
		<h3 class="gg-card__subtitle"><?php esc_html_e( 'Badges', 'gather-grove-booking' ); ?></h3>
		<table class="form-table">
			<tr>
				<th><?php esc_html_e( 'Assigned', 'gather-grove-booking' ); ?></th>
				<td>
					<div class="gg-booking-badge-picker">
					<?php foreach ( $schema as $b ) :
						$slug  = (string) $b['slug'];
						$color = (string) ( $b['color'] ?? '#e0e7ff' );
						$id    = 'gg-booking-bg-pick-' . sanitize_html_class( $slug );
						?>
						<label class="gg-booking-badge-picker__item" for="<?php echo esc_attr( $id ); ?>">
							<input type="checkbox"
								id="<?php echo esc_attr( $id ); ?>"
								name="badges[]"
								value="<?php echo esc_attr( $slug ); ?>"
								<?php checked( isset( $assigned[ $slug ] ) ); ?> />
							<span class="gg-booking-client-badge" style="--gg-client-badge-bg:<?php echo esc_attr( $color ); ?>;--gg-client-badge-fg:<?php echo esc_attr( self::contrast_text_color( $color ) ); ?>;">
								<?php if ( ! empty( $b['emoji'] ) ) : ?>
									<span class="gg-booking-client-badge__emoji"><?php echo esc_html( (string) $b['emoji'] ); ?></span>
								<?php endif; ?>
								<span class="gg-booking-client-badge__label"><?php echo esc_html( (string) $b['label'] ); ?></span>
							</span>
						</label>
					<?php endforeach; ?>
					</div>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Picks black or white text given a background hex, using a basic
	 * relative-luminance threshold. Keeps badge labels readable across
	 * the studio's chosen palette without needing to ask them for a
	 * separate text color. Falls back to dark text for unknown / empty
	 * input.
	 */
	private static function contrast_text_color( string $hex ): string {
		$hex = ltrim( $hex, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		if ( 6 !== strlen( $hex ) || ! ctype_xdigit( $hex ) ) {
			return '#1d2327';
		}
		$r = hexdec( substr( $hex, 0, 2 ) );
		$g = hexdec( substr( $hex, 2, 2 ) );
		$b = hexdec( substr( $hex, 4, 2 ) );
		// Perceptual luminance — coefficients from Rec. 709.
		$lum = ( 0.2126 * $r + 0.7152 * $g + 0.0722 * $b ) / 255;
		return $lum > 0.6 ? '#1d2327' : '#ffffff';
	}

	/**
	 * Extracts and sanitizes custom-field values from $_POST['custom_fields']
	 * against the configured schema. Unknown slugs (anything not in the
	 * schema) are silently dropped — this is the server-side enforcement
	 * that a client can't smuggle arbitrary keys into the JSON blob.
	 * Empty values are stored as empty strings (NOT omitted) so the
	 * studio's "this field was intentionally blanked" intent persists.
	 *
	 * @return array<string, string|int> JSON-ready map keyed by slug.
	 */
	public static function sanitize_custom_fields_from_post(): array {
		$schema = self::get_custom_fields_schema();
		if ( empty( $schema ) ) {
			return [];
		}

		// Unslashed + sanitized at intake (map_deep); re-validated per-type in the
		// loop below; nonce is verified by the calling save handler.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in caller.
		$raw = isset( $_POST['custom_fields'] ) ? map_deep( wp_unslash( $_POST['custom_fields'] ), 'sanitize_textarea_field' ) : [];
		if ( ! is_array( $raw ) ) {
			return [];
		}

		$out = [];
		foreach ( $schema as $field ) {
			$slug  = (string) $field['slug'];
			$type  = (string) $field['type'];
			$value = $raw[ $slug ] ?? '';
			$value = is_scalar( $value ) ? (string) $value : '';

			switch ( $type ) {
				case 'textarea':
					$out[ $slug ] = sanitize_textarea_field( $value );
					break;
				case 'select':
					$opts         = is_array( $field['options'] ?? null ) ? $field['options'] : [];
					$out[ $slug ] = in_array( $value, $opts, true ) ? $value : '';
					break;
				case 'checkbox':
					$out[ $slug ] = ( '' !== $value && '0' !== $value ) ? '1' : '0';
					break;
				case 'number':
					// Allow decimals — sanitize via PHP's filter that accepts
					// floats; empty stays empty.
					if ( '' === $value ) {
						$out[ $slug ] = '';
					} else {
						$out[ $slug ] = is_numeric( $value ) ? (string) $value : '';
					}
					break;
				case 'date':
					// Stored `YYYY-MM-DD` (rule 240); anything else is blank.
					$out[ $slug ] = \GatherGrove\Booking\Services\ExpiringDocuments::sanitize_date( $value ) ?? '';
					break;
				default:
					$out[ $slug ] = sanitize_text_field( $value );
					break;
			}
		}

		return $out;
	}

	/**
	 * Read-only summary of the client's notification channels (rule 188):
	 * per category, whether they get it by Email and In their account, and
	 * any message they set differently. Clients edit these on their account
	 * page (POST /gather-grove/v1/profile/notification-prefs).
	 *
	 * @param object|null $client_record
	 */
	private function render_client_notification_prefs_summary( $client_record ): void {
		$client_id = $client_record ? (int) ( $client_record->id ?? 0 ) : 0;
		$view      = \GatherGrove\Booking\Services\ClientChannels::view( $client_id );
		$channels  = $view['channels'];

		Ui::card_open( __( 'Notification Preferences', 'gather-grove-booking' ), '', '', 'gg-booking-form-card' );
		?>
		<table class="widefat striped gg-booking-client-channels-summary">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Category', 'gather-grove-booking' ); ?></th>
					<?php foreach ( $channels as $label ) : ?>
						<th scope="col"><?php echo esc_html( $label ); ?></th>
					<?php endforeach; ?>
					<th scope="col"><?php esc_html_e( 'Set differently', 'gather-grove-booking' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $view['categories'] as $row ) : ?>
					<tr>
						<th scope="row"><?php echo esc_html( (string) $row['label'] ); ?></th>
						<?php foreach ( array_keys( $channels ) as $channel ) : ?>
							<td>
								<?php
								$cell = $row['cells'][ $channel ];
								Ui::badge( $cell['on'] ? __( 'On', 'gather-grove-booking' ) : __( 'Off', 'gather-grove-booking' ), $cell['on'] ? 'success' : 'neutral' );
								if ( $cell['locked'] ) {
									echo ' ';
									Ui::muted( __( '(locked by the studio)', 'gather-grove-booking' ) );
								}
								?>
							</td>
						<?php endforeach; ?>
						<td>
							<?php
							$differs = [];
							foreach ( $row['messages'] as $message ) {
								foreach ( array_keys( $channels ) as $channel ) {
									$cell = $message['cells'][ $channel ];
									if ( ! $cell['locked'] && $cell['on'] !== $row['cells'][ $channel ]['on'] ) {
										$differs[] = sprintf(
											/* translators: 1: message name, 2: channel name, 3: On or Off */
											__( '%1$s — %2$s %3$s', 'gather-grove-booking' ),
											(string) $message['label'],
											$channels[ $channel ],
											$cell['on'] ? __( 'on', 'gather-grove-booking' ) : __( 'off', 'gather-grove-booking' )
										);
									}
								}
							}
							if ( [] === $differs ) {
								echo '—';
							} else {
								echo esc_html( implode( '; ', $differs ) );
							}
							?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<p class="description">
			<?php esc_html_e( 'News & offers by email is the client\'s marketing sign-up. Receipts, confirmations and sign-in links are always emailed. Clients change these on their account page.', 'gather-grove-booking' ); ?>
		</p>
		<?php
		Ui::card_close();
	}

	/**
	 * Invoice post status → Ui::badge() variant.
	 */
	private function invoice_status_variant( string $post_status ): string {
		return match ( $post_status ) {
			'gg_paid'        => 'success',
			'gg_sent'        => 'info',
			'gg_expired'     => 'warning',
			'gg_send_failed' => 'error',
			'gg_void'        => 'muted',
			default          => 'neutral',
		};
	}

	private function render_tab_invoices( int $user_id, string $currency, string $date_format, string $timezone ): void {
		$invoices = \GatherGrove\Booking\Models\Invoice::find_by_client( $user_id );

		$create_url = add_query_arg( [
			'page'      => 'gg-booking-invoices',
			'action'    => 'create',
			'client_id' => $user_id,
		], admin_url( 'admin.php' ) );

		$create_html = sprintf(
			'<a href="%s" class="button button-primary">%s</a>',
			esc_url( $create_url ),
			esc_html__( 'Create Invoice', 'gather-grove-booking' )
		);

		Ui::card_open( __( 'Invoices', 'gather-grove-booking' ), '', $create_html, 'gg-booking-card--table' );

		if ( empty( $invoices ) ) {
			Ui::empty_state( __( 'No invoices for this client.', 'gather-grove-booking' ), '', '', '', true );
			Ui::card_close();

			return;
		}

		Ui::table_open( [
			__( 'Invoice #', 'gather-grove-booking' ),
			__( 'Amount', 'gather-grove-booking' ),
			__( 'Status', 'gather-grove-booking' ),
			__( 'Created', 'gather-grove-booking' ),
			__( 'Actions', 'gather-grove-booking' ),
		] );

		foreach ( $invoices as $inv ) {
			$detail_url = add_query_arg( [
				'page'       => 'gg-booking-invoices',
				'action'     => 'edit',
				'invoice_id' => $inv->id,
			], admin_url( 'admin.php' ) );

			// to_local() takes a DateTimeImmutable (from_db), not a raw
			// string — the old 3-arg string call was a TypeError fatal that
			// broke this row as soon as a client had an invoice.
			try {
				$inv_created = DateTimeHelper::wp_format( \GatherGrove\Booking\Utilities\DateTimeHelper::to_local(
					\GatherGrove\Booking\Utilities\DateTimeHelper::from_db( $inv->post_date ),
					$timezone
				), $date_format );
			} catch ( \Throwable $e ) {
				$inv_created = (string) $inv->post_date;
			}

			echo '<tr>';
			printf(
				'<td class="gg-booking-table__primary"><a href="%s">%s</a></td>',
				esc_url( $detail_url ),
				esc_html( (string) $inv->gg_invoice_number )
			);
			echo '<td>' . esc_html( \GatherGrove\Booking\Utilities\CurrencyHelper::format( $inv->gg_invoice_amount, $currency ) ) . '</td>';

			echo '<td>';
			Ui::badge(
				\GatherGrove\Booking\Models\Invoice::status_label( $inv->post_status ),
				$this->invoice_status_variant( (string) $inv->post_status )
			);
			echo '</td>';

			echo '<td>' . esc_html( $inv_created ) . '</td>';

			$actions = sprintf(
				'<a href="%s" class="button button-small">%s</a>',
				esc_url( $detail_url ),
				esc_html__( 'View', 'gather-grove-booking' )
			);
			if ( '' !== (string) $inv->gg_invoice_stripe_link_url ) {
				$actions .= sprintf(
					'<button type="button" class="button button-small gg-booking-copy-url" data-url="%s">%s</button>',
					esc_attr( (string) $inv->gg_invoice_stripe_link_url ),
					esc_html__( 'Copy URL', 'gather-grove-booking' )
				);
			}

			echo '<td>';
			Ui::row_actions( $actions );
			echo '</td>';

			echo '</tr>';
		}

		Ui::table_close();
		Ui::card_close();
	}

	/**
	 * Permissions (rule 247): each active optional permission with this
	 * person's answer — authorized / not authorized / not answered — who gave
	 * it and when, then the full history. Read-only in v1; "not answered" is
	 * never a yes.
	 */
	private function render_opt_consents_card( int $client_id, string $date_format, string $tz ): void {
		$statuses = \GatherGrove\Booking\Services\OptionalConsents::statuses_for( $client_id );
		$history  = \GatherGrove\Booking\Services\OptionalConsents::history( $client_id, 50 );
		$can_record = current_user_can( 'gg_manage_bookings' );
		if ( [] === $statuses && [] === $history ) {
			return;
		}

		$when = static function ( string $utc ) use ( $date_format, $tz ): string {
			if ( '' === $utc ) {
				return '—';
			}
			return DateTimeHelper::wp_format(
				DateTimeHelper::to_local( DateTimeHelper::from_db( $utc ), $tz ),
				$date_format . ' g:i a'
			);
		};
		$variant = [
			\GatherGrove\Booking\Services\OptionalConsents::AUTHORIZED => 'confirmed',
			\GatherGrove\Booking\Services\OptionalConsents::DECLINED   => 'cancelled',
			\GatherGrove\Booking\Services\OptionalConsents::WITHDRAWN  => 'cancelled',
		];

		Ui::card_open(
			__( 'Permissions', 'gather-grove-booking' ),
			__( 'Optional permissions such as photos and video. Only "Authorized" is a yes.', 'gather-grove-booking' ),
			'',
			'gg-booking-card--table gg-booking-documents-section gg-booking-opt-consents-card'
		);

		if ( [] === $statuses ) {
			Ui::empty_state( __( 'No active permissions.', 'gather-grove-booking' ), '', '', '', true );
		} else {
			Ui::table_open(
				[
					__( 'Permission', 'gather-grove-booking' ),
					__( 'Answer', 'gather-grove-booking' ),
					__( 'Answered by', 'gather-grove-booking' ),
					__( 'When', 'gather-grove-booking' ),
					__( 'Where', 'gather-grove-booking' ),
					$can_record ? __( 'Record an answer', 'gather-grove-booking' ) : '',
				],
				null,
				'',
				'gg-booking-opt-consents-table'
			);
			foreach ( $statuses as $row ) {
				echo '<tr>';
				echo '<td class="gg-booking-table__primary">' . esc_html( $row['title'] ) . '</td>';
				echo '<td>';
				Ui::badge( \GatherGrove\Booking\Services\OptionalConsents::status_label( $row['status'] ), $variant[ $row['status'] ] ?? 'neutral' );
				echo '</td>';
				echo '<td>' . esc_html( '' !== $row['answered_by'] ? $row['answered_by'] : '—' ) . '</td>';
				echo '<td>' . esc_html( $when( $row['answered_at'] ) ) . '</td>';
				echo '<td>' . esc_html( '' !== $row['source'] ? \GatherGrove\Booking\Services\OptionalConsents::source_label( $row['source'] ) : '—' ) . '</td>';
				echo '<td>';
				if ( $can_record ) {
					// Staff record an answer given on paper or in person (rule
					// 247): stored with the staff member's name, source "Staff".
					printf(
						'<span class="gg-booking-opt-consent-record" data-consent-id="%1$s" data-version="%2$s"><select class="gg-booking-opt-consent-record__answer" aria-label="%3$s">',
						esc_attr( (string) $row['id'] ),
						esc_attr( (string) $row['version'] ),
						esc_attr( sprintf( /* translators: %s: permission title */ __( 'Answer for %s', 'gather-grove-booking' ), $row['title'] ) )
					);
					echo '<option value="authorized">' . esc_html__( 'Authorized', 'gather-grove-booking' ) . '</option>';
					echo '<option value="declined">' . esc_html__( 'Not authorized', 'gather-grove-booking' ) . '</option>';
					if ( \GatherGrove\Booking\Services\OptionalConsents::AUTHORIZED === $row['status'] ) {
						echo '<option value="withdrawn">' . esc_html__( 'Withdrawn', 'gather-grove-booking' ) . '</option>';
					}
					echo '</select> <button type="button" class="button button-small gg-booking-opt-consent-record__save">' . esc_html__( 'Save', 'gather-grove-booking' ) . '</button></span>';
				}
				echo '</td>';
				echo '</tr>';
			}
			Ui::table_close();
		}

		if ( count( $history ) > 0 ) {
			echo '<details class="gg-booking-opt-consents-history"><summary>' . esc_html__( 'History', 'gather-grove-booking' ) . '</summary>';
			Ui::table_open(
				[
					__( 'Permission', 'gather-grove-booking' ),
					__( 'Version', 'gather-grove-booking' ),
					__( 'Answer', 'gather-grove-booking' ),
					__( 'Answered by', 'gather-grove-booking' ),
					__( 'When', 'gather-grove-booking' ),
					__( 'Where', 'gather-grove-booking' ),
				]
			);
			foreach ( $history as $row ) {
				echo '<tr>';
				echo '<td>' . esc_html( $row['title'] ) . '</td>';
				echo '<td>' . esc_html( $row['version'] ) . '</td>';
				echo '<td>' . esc_html( \GatherGrove\Booking\Services\OptionalConsents::status_label( $row['answer'] ) ) . '</td>';
				echo '<td>' . esc_html( '' !== $row['answered_by'] ? $row['answered_by'] : '—' ) . '</td>';
				echo '<td>' . esc_html( $when( $row['created_at'] ) ) . '</td>';
				echo '<td>' . esc_html( \GatherGrove\Booking\Services\OptionalConsents::source_label( $row['source'] ) ) . '</td>';
				echo '</tr>';
			}
			Ui::table_close();
			echo '</details>';
		}

		Ui::card_close();
	}

	private function render_tab_documents(
		int $user_id,
		$client_record,
		string $date_format,
		string $timezone
	): void {
		$client_id = $client_record ? (int) $client_record->id : 0;
		if ( $client_id <= 0 ) {
			Ui::banner( __( 'No client record found.', 'gather-grove-booking' ), 'info' );

			return;
		}

		$docs  = \GatherGrove\Booking\Models\ClientDocument::get_for_client( $client_id );
		$sigs  = \GatherGrove\Booking\Models\WaiverSignature::get_for_client( $client_id );
		$nonce = wp_create_nonce( 'gather_grove_documents_nonce' );
		$tz    = \GatherGrove\Booking\Utilities\DateTimeHelper::get_site_timezone();

		// Active waivers for the manual-sign modal selector.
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

		// The wrapper's id + data-* are what the Documents IIFE in
		// gather-grove-admin.js keys off (rule 75).
		printf(
			'<div id="gg-booking-documents-tab" data-client-id="%s" data-nonce="%s">',
			esc_attr( (string) $client_id ),
			esc_attr( $nonce )
		);

		// ── Signed Waivers ──────────────────────────────────────────────
		$sign_html = sprintf(
			'<button type="button" class="button" id="gg-booking-manual-sign-trigger">%s</button>',
			esc_html__( 'Mark as Manually Signed', 'gather-grove-booking' )
		);

		Ui::card_open( __( 'Signed Waivers', 'gather-grove-booking' ), '', $sign_html, 'gg-booking-card--table gg-booking-documents-section' );

		if ( empty( $sigs ) ) {
			Ui::empty_state( __( 'No waivers signed yet.', 'gather-grove-booking' ), '', '', '', true );
		} else {
			Ui::table_open(
				[
					__( 'Waiver', 'gather-grove-booking' ),
					__( 'Version', 'gather-grove-booking' ),
					__( 'Signed', 'gather-grove-booking' ),
					__( 'Method', 'gather-grove-booking' ),
					__( 'IP', 'gather-grove-booking' ),
				],
				null,
				'',
				'gg-booking-documents-table'
			);

			foreach ( $sigs as $sig ) {
				$signed_local = \GatherGrove\Booking\Utilities\DateTimeHelper::to_local(
					\GatherGrove\Booking\Utilities\DateTimeHelper::from_db( $sig->signed_at ),
					$tz
				);

				echo '<tr>';
				echo '<td class="gg-booking-table__primary">' . esc_html( $sig->waiver_title ?? '' ) . '</td>';
				echo '<td>' . esc_html( (string) $sig->version_signed ) . '</td>';
				echo '<td>' . esc_html( DateTimeHelper::wp_format( $signed_local, $date_format . ' g:i a' ) ) . '</td>';
				echo '<td>';
				if ( 'manual' === $sig->method ) {
					Ui::badge( __( 'Manual', 'gather-grove-booking' ), 'pending' );
				} else {
					Ui::badge( __( 'Online', 'gather-grove-booking' ), 'confirmed' );
				}
				echo '</td>';
				echo '<td>' . esc_html( 'manual' === $sig->method ? '—' : (string) $sig->ip_address ) . '</td>';
				echo '</tr>';
			}

			Ui::table_close();
		}

		Ui::card_close();

		$this->render_opt_consents_card( $client_id, $date_format, $tz );

		// ── Uploaded Files ──────────────────────────────────────────────
		Ui::card_open( __( 'Files', 'gather-grove-booking' ), '', '', 'gg-booking-card--table gg-booking-documents-section' );
		?>
		<div class="gg-booking-document-upload-form gg-booking-toolbar">
			<label class="screen-reader-text" for="gg-booking-doc-label"><?php esc_html_e( 'Label', 'gather-grove-booking' ); ?></label>
			<input type="text" id="gg-booking-doc-label" class="regular-text" placeholder="<?php esc_attr_e( 'Label (e.g. Liability Waiver 2025)', 'gather-grove-booking' ); ?>">
			<input type="file" id="gg-booking-doc-file" accept=".pdf,.jpg,.jpeg,.png,.gif,.webp,.doc,.docx,.txt">
			<label for="gg-booking-doc-expires"><?php esc_html_e( 'Expires on', 'gather-grove-booking' ); ?></label>
			<input type="date" id="gg-booking-doc-expires" title="<?php esc_attr_e( 'Optional. For a medical certificate or anything else that runs out: the client is flagged before and after this date.', 'gather-grove-booking' ); ?>">
			<button type="button" class="button button-primary" id="gg-booking-upload-doc-btn">
				<?php esc_html_e( 'Upload File', 'gather-grove-booking' ); ?>
			</button>
			<span id="gg-booking-upload-feedback" class="gg-booking-inline-feedback" style="display:none;"></span>
		</div>

		<?php
		// The empty state and the table are BOTH always rendered: the JS
		// removes a deleted row, and when the last one goes it hides the
		// table and shows the empty state (display toggles it flips).
		?>
		<div id="gg-booking-docs-empty"<?php echo empty( $docs ) ? '' : ' style="display:none;"'; ?>>
			<?php Ui::empty_state( __( 'No files uploaded yet.', 'gather-grove-booking' ), '', '', '', true ); ?>
		</div>

		<?php
		// Hand-echoed rather than Ui::table_open(): the Documents IIFE needs
		// `#gg-booking-docs-tbody` to count remaining rows after a delete, and
		// the helper's <tbody> carries no id. Same classes, same card.
		?>
		<div class="gg-booking-table__scroll"<?php echo empty( $docs ) ? ' hidden' : ''; ?>>
			<table class="gg-booking-table gg-booking-documents-table" id="gg-booking-docs-table">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Label', 'gather-grove-booking' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Filename', 'gather-grove-booking' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Type', 'gather-grove-booking' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Size', 'gather-grove-booking' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Uploaded', 'gather-grove-booking' ); ?></th>
						<th scope="col"><?php esc_html_e( 'By', 'gather-grove-booking' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Expires', 'gather-grove-booking' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Actions', 'gather-grove-booking' ); ?></th>
					</tr>
				</thead>
				<tbody id="gg-booking-docs-tbody">
				<?php
				foreach ( $docs as $doc ) {
					$uploaded_local = \GatherGrove\Booking\Utilities\DateTimeHelper::to_local(
						\GatherGrove\Booking\Utilities\DateTimeHelper::from_db( $doc->uploaded_at ),
						$tz
					);
					$download_url   = add_query_arg( [
						'gg_download_doc' => $doc->id,
						'nonce'           => wp_create_nonce( 'gather_grove_download_doc_' . $doc->id ),
					], home_url( '/' ) );
					$size_kb        = number_format( $doc->file_size / 1024, 1 );

					printf( '<tr id="gg-booking-doc-row-%s">', esc_attr( (string) $doc->id ) );
					echo '<td class="gg-booking-table__primary">' . esc_html( $doc->label ?: '—' ) . '</td>';
					echo '<td>' . esc_html( (string) $doc->original_name ) . '</td>';
					echo '<td>' . esc_html( (string) $doc->file_type ) . '</td>';
					echo '<td>' . esc_html( $size_kb . ' KB' ) . '</td>';
					echo '<td>' . esc_html( DateTimeHelper::wp_format( $uploaded_local, $date_format ) ) . '</td>';
					echo '<td>' . esc_html( $doc->uploaded_by_name ?? '—' ) . '</td>';
					// Rule 240: a blank date = never expires. Saved on change.
					printf(
						'<td><input type="date" class="gg-booking-doc-expiry" data-id="%s" value="%s" aria-label="%s"></td>',
						esc_attr( (string) $doc->id ),
						esc_attr( substr( (string) ( $doc->expires_on ?? '' ), 0, 10 ) ),
						/* translators: %s: document label or filename */
						esc_attr( sprintf( __( 'Expiry date for %s', 'gather-grove-booking' ), $doc->label ?: $doc->original_name ) )
					);
					echo '<td>';
					Ui::row_actions( sprintf(
						'<a href="%s" target="_blank">%s</a><a href="#" class="gg-booking-delete-doc gg-booking-action-link--danger" data-id="%s">%s</a>',
						esc_url( $download_url ),
						esc_html__( 'View', 'gather-grove-booking' ),
						esc_attr( (string) $doc->id ),
						esc_html__( 'Delete', 'gather-grove-booking' )
					) );
					echo '</td>';
					echo '</tr>';
				}
				?>
				</tbody>
			</table>
		</div>
		<?php
		Ui::card_close();

		// ── Access log (rule 240) ───────────────────────────────────────
		// Who opened, uploaded, re-dated or deleted this client's files.
		$log = \GatherGrove\Booking\Services\DocumentAccessLog::for_client( $client_id, 50 );
		Ui::card_open( __( 'Who opened these files', 'gather-grove-booking' ), __( 'Every view, upload, expiry change and deletion, newest first (last 50).', 'gather-grove-booking' ), '', 'gg-booking-card--table gg-booking-documents-section' );
		if ( empty( $log ) ) {
			Ui::empty_state( __( 'Nothing recorded yet.', 'gather-grove-booking' ), '', '', '', true );
		} else {
			echo '<div class="gg-booking-table__scroll"><table class="gg-booking-table gg-booking-documents-log"><thead><tr>';
			printf(
				'<th scope="col">%s</th><th scope="col">%s</th><th scope="col">%s</th><th scope="col">%s</th>',
				esc_html__( 'When', 'gather-grove-booking' ),
				esc_html__( 'Who', 'gather-grove-booking' ),
				esc_html__( 'What', 'gather-grove-booking' ),
				esc_html__( 'File', 'gather-grove-booking' )
			);
			echo '</tr></thead><tbody>';
			foreach ( $log as $entry ) {
				$when = \GatherGrove\Booking\Utilities\DateTimeHelper::to_local(
					\GatherGrove\Booking\Utilities\DateTimeHelper::from_db( (string) $entry->created_at ),
					$tz
				);
				printf(
					'<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
					esc_html( DateTimeHelper::wp_format( $when, $date_format . ' ' . (string) get_option( 'time_format', 'H:i' ) ) ),
					esc_html( (string) ( $entry->user_name ?? '' ) ?: '—' ),
					esc_html( \GatherGrove\Booking\Services\DocumentAccessLog::label( (string) $entry->action ) ),
					esc_html( (string) $entry->detail )
				);
			}
			echo '</tbody></table></div>';
		}
		Ui::card_close();
		?>

		<!-- Manual Sign Modal -->
		<div id="gg-booking-manual-sign-modal" class="gg-booking-admin-modal" style="display:none;">
			<div class="gg-booking-admin-modal__overlay">
				<div class="gg-booking-admin-modal__box" role="dialog" aria-modal="true" aria-labelledby="gg-booking-manual-sign-title">
					<div class="gg-booking-admin-modal__header">
						<h2 id="gg-booking-manual-sign-title"><?php esc_html_e( 'Record Manual Signature', 'gather-grove-booking' ); ?></h2>
						<button type="button" class="gg-booking-admin-modal__close" id="gg-booking-manual-sign-x" aria-label="<?php esc_attr_e( 'Close', 'gather-grove-booking' ); ?>">&times;</button>
					</div>
					<div class="gg-booking-admin-modal__body">
						<p class="description"><?php esc_html_e( 'Use this to record a paper waiver signed in person.', 'gather-grove-booking' ); ?></p>

						<p>
							<label for="gg-booking-manual-waiver-select"><strong><?php esc_html_e( 'Waiver', 'gather-grove-booking' ); ?></strong></label><br>
							<select id="gg-booking-manual-waiver-select" class="large-text">
								<option value="0"><?php esc_html_e( '— Select a waiver —', 'gather-grove-booking' ); ?></option>
								<?php foreach ( $waivers as $waiver ) : ?>
									<option value="<?php echo esc_attr( (string) $waiver->ID ); ?>">
										<?php echo esc_html( $waiver->post_title ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</p>

						<div id="gg-booking-manual-sign-feedback" style="display:none;"></div>
					</div>
					<div class="gg-booking-admin-modal__footer">
						<button type="button" class="button" id="gg-booking-manual-sign-cancel">
							<?php esc_html_e( 'Cancel', 'gather-grove-booking' ); ?>
						</button>
						<button type="button" class="button button-primary" id="gg-booking-manual-sign-confirm">
							<?php esc_html_e( 'Record Signature', 'gather-grove-booking' ); ?>
						</button>
					</div>
				</div>
			</div>
		</div>

		</div><!-- /#gg-booking-documents-tab -->
		<?php
	}

	private function render_tab_notes( int $user_id, $client_record ): void {
		Ui::card_open(
			__( 'Notes', 'gather-grove-booking' ),
			__( 'Internal notes — only visible to studio staff.', 'gather-grove-booking' ),
			'',
			'gg-booking-form-card gg-booking-admin-notes'
		);
		?>
		<p>
			<label for="gg-booking-client-desk-notes"><?php esc_html_e( 'Desk notes', 'gather-grove-booking' ); ?></label><br>
			<textarea id="gg-booking-client-desk-notes" rows="4" class="large-text"><?php echo esc_textarea( $client_record->desk_notes ?? '' ); ?></textarea>
			<span class="description">
				<?php esc_html_e( 'Shared with Front Desk: anyone working the desk sees these on the client card and can edit them. Use the notes below for anything that should stay with managers.', 'gather-grove-booking' ); ?>
				<?php echo esc_html( \GatherGrove\Booking\Services\DeskNotes::updated_label( $client_record ) ); ?>
			</span>
		</p>

		<p>
			<label for="gg-booking-client-tags"><?php esc_html_e( 'Tags', 'gather-grove-booking' ); ?></label><br>
			<input type="text" id="gg-booking-client-tags" class="regular-text"
				placeholder="<?php esc_attr_e( 'e.g. VIP, Injured, New Student', 'gather-grove-booking' ); ?>"
				value="<?php echo esc_attr( $client_record->internal_tags ?? '' ); ?>">
		</p>

		<p>
			<label for="gg-booking-client-notes"><?php esc_html_e( 'Manager notes', 'gather-grove-booking' ); ?></label><br>
			<textarea id="gg-booking-client-notes" rows="8" class="large-text"><?php echo esc_textarea( $client_record->internal_notes ?? '' ); ?></textarea>
		</p>

		<input type="hidden" id="gg-booking-notes-user-id" value="<?php echo absint( $user_id ); ?>">
		<input type="hidden" id="gg-booking-notes-nonce" value="<?php echo esc_attr( wp_create_nonce( 'gather_grove_admin_client_notes' ) ); ?>">

		<p class="submit">
			<button type="button" id="gg-booking-save-client-notes" class="button button-primary">
				<?php esc_html_e( 'Save Notes', 'gather-grove-booking' ); ?>
			</button>
			<span id="gg-booking-notes-feedback" class="gg-booking-inline-feedback" style="display:none;"></span>
		</p>
		<?php
		Ui::card_close();
	}

	/**
	 * Household tab — Family & Household Accounts (Phase 0).
	 *
	 * Shows, for the client being viewed (resolved to their gg_clients.id):
	 *   - a "Managed by {payer}" banner when this client is themselves a
	 *     household member;
	 *   - the household roster (members whose household_parent_id is this
	 *     client), each removable;
	 *   - controls to add a login-less dependent or link an existing adult.
	 *
	 * gg_manage_clients) manage any client's household; the per-action AJAX
	 * handlers re-check the cap + nonce. See docs/family-accounts-spec.md §6.
	 */
	private function render_tab_household( int $user_id ): void {
		if ( ! ClientService::household_enabled() ) {
			
			
			
			Ui::banner( __( 'Family & Household Accounts is not enabled on this site.', 'gather-grove-booking' ), 'info' );

			return;
		}

		$client_id = ClientService::get_or_create( $user_id );
		if ( $client_id <= 0 ) {
			Ui::banner( __( 'This client has no account record yet. Household management becomes available once their client record exists.', 'gather-grove-booking' ), 'error' );

			return;
		}

		$managed_by = ClientService::household_parent_of( $client_id );
		$members    = ClientService::household_members( $client_id );
		$nonce      = wp_create_nonce( 'gather_grove_household_manage' );

		// "Billed separately" help text names the payer — the client whose
		// household this is (1.238.0).
		$payer_name = ClientService::display_name( $client_id );
		if ( '' === $payer_name ) {
			$payer_name = __( 'the household payer', 'gather-grove-booking' );
		}
		/* translators: %s: the household payer's name */
		$billing_help = sprintf( __( 'This person gets their own billing emails and reminders instead of %s, and pays for memberships started for them from now on.', 'gather-grove-booking' ), $payer_name );

		$detail_url = static function ( int $member_user_id ): string {
			return add_query_arg(
				[
					'page'    => 'gg-booking-clients',
					'view'    => 'detail',
					'user_id' => $member_user_id,
					'tab'     => 'household',
				],
				admin_url( 'admin.php' )
			);
		};

		// The panel's id + data-* are what the household IIFE in
		// gather-grove-admin.js keys off.
		printf(
			'<div class="gg-booking-admin-household" id="gg-household-panel" data-payer-client-id="%d" data-nonce="%s">',
			absint( $client_id ),
			esc_attr( $nonce )
		);

		if ( $managed_by > 0 ) {
			global $wpdb;
			$payer      = $wpdb->get_row( $wpdb->prepare(
				"SELECT name, user_id FROM %i WHERE id = %d LIMIT 1",
				DbTables::clients(),
				$managed_by
			) );
			$payer_name = $payer && '' !== (string) $payer->name ? (string) $payer->name : __( '(unnamed)', 'gather-grove-booking' );

			$payer_link = '';
			if ( $payer && null !== $payer->user_id ) {
				$payer_link = sprintf(
					'<a href="%s">%s</a>',
					esc_url( $detail_url( (int) $payer->user_id ) ),
					esc_html__( 'Open their household', 'gather-grove-booking' )
				);
			}

			Ui::banner(
				sprintf(
					/* translators: %s: payer name. */
					__( 'This client is a household member managed by %s.', 'gather-grove-booking' ),
					$payer_name
				),
				'info',
				'',
				$payer_link,
				'👪'
			);
		}

		Ui::card_open(
			__( 'Household members', 'gather-grove-booking' ),
			__( 'People this client books for. Dependents have no login of their own; linked adults keep their own account, and book for themselves unless "Booked for by household" is ticked. Tick it for a supported adult — someone with their own account who has agreed that the household books on their behalf. They can turn it off themselves at any time.', 'gather-grove-booking' ),
			'',
			'gg-booking-card--table'
		);

		Ui::table_open(
			[
				__( 'Name', 'gather-grove-booking' ),
				__( 'Type', 'gather-grove-booking' ),
				__( 'Date of birth', 'gather-grove-booking' ),
				__( 'Booked for by household', 'gather-grove-booking' ),
				__( 'Billed separately', 'gather-grove-booking' ),
				'',
			],
			null,
			'',
			'gg-household-roster'
		);

		if ( empty( $members ) ) {
			Ui::empty_row( __( 'No household members yet. Add a dependent or link an adult below.', 'gather-grove-booking' ), 6 );
		}

		foreach ( $members as $member ) {
			echo '<tr>';

			echo '<td class="gg-booking-table__primary">';
			if ( ! $member['is_dependent'] && null !== $member['user_id'] ) {
				printf(
					'<a href="%s">%s</a>',
					esc_url( $detail_url( (int) $member['user_id'] ) ),
					esc_html( '' !== $member['name'] ? $member['name'] : $member['email'] )
				);
			} else {
				echo esc_html( '' !== $member['name'] ? $member['name'] : __( '(unnamed)', 'gather-grove-booking' ) );
			}
			echo '</td>';

			echo '<td>';
			if ( $member['is_dependent'] ) {
				Ui::badge( __( 'Dependent', 'gather-grove-booking' ), 'pending' );
			} else {
				Ui::badge( __( 'Linked adult', 'gather-grove-booking' ), 'confirmed' );
			}
			echo '</td>';

			echo '<td>' . esc_html( '' !== $member['date_of_birth'] ? $member['date_of_birth'] : '—' );
			// 1.240.0: a member with a login and no birthday cannot be booked
			// or paid for by the payer (and new memberships default to them
			// until one is added). Say so on the row staff can fix it from.
			if ( ! empty( $member['needs_birthday'] ) ) {
				echo '<br>';
				Ui::badge(
					__( 'Birthday missing — affects billing and booking', 'gather-grove-booking' ),
					'warning',
					__( 'Add a date of birth on this person\'s client page. Under 18, the household payer can then book and pay for them; 18 or over, they book and pay for themselves. Or tick Billed separately.', 'gather-grove-booking' )
				);
			}
			echo '</td>';

			// Supported adults (§12). Only a linked adult can be one: a
			// dependent has no login, so the household books for them already
			// and a second switch saying so would be a lie waiting to happen
			// if that child ever gets an account. A manager is excluded by the
			// two-tier invariant — the service refuses it, so do not offer it.
			echo '<td class="gg-household-supported-cell" data-member-id="' . absint( $member['client_id'] ) . '">';
			if ( $member['is_dependent'] ) {
				echo '<span class="gg-household-supported-na">' . esc_html__( 'Always — no login', 'gather-grove-booking' ) . '</span>';
			} elseif ( ! empty( $member['is_manager'] ) ) {
				echo '<span class="gg-household-supported-na">' . esc_html__( 'Manages others', 'gather-grove-booking' ) . '</span>';
			} else {
				$supported = ! empty( $member['is_supported'] );
				printf(
					'<label class="gg-household-supported"><input type="checkbox" class="gg-household-supported-toggle" data-member-id="%d"%s> %s</label>',
					absint( $member['client_id'] ),
					$supported ? ' checked' : '',
					esc_html__( 'Yes', 'gather-grove-booking' )
				);
			}
			echo '</td>';

			// "Billed separately" (1.238.0). Offered for every member: an
			// unset flag follows the birthday on dependents and linked adults
			// alike, so staff must be able to see and decide either. When the
			// flag was never stored (NULL) the box shows the birthday rule's
			// answer and says so; saving it stores 0 or 1.
			$billed = ! empty( $member['billed_separately'] );
			echo '<td class="gg-household-billing-cell">';
			printf(
				'<label class="gg-household-billing" title="%s"><input type="checkbox" class="gg-household-billing-toggle" data-member-id="%d"%s> %s</label>',
				esc_attr( $billing_help ),
				absint( $member['client_id'] ),
				$billed ? ' checked' : '',
				esc_html__( 'Billed separately', 'gather-grove-booking' )
			);
			if ( empty( $member['billed_separately_set'] ) ) {
				echo '<br>';
				Ui::muted( __( 'From date of birth — not set yet', 'gather-grove-booking' ) );
			}
			echo '</td>';

			echo '<td>';
			Ui::row_actions( sprintf(
				'<button type="button" class="button button-small button-link-delete gg-household-remove" data-member-id="%d">%s</button>',
				absint( $member['client_id'] ),
				esc_html__( 'Remove', 'gather-grove-booking' )
			) );
			echo '</td>';

			echo '</tr>';
		}

		Ui::table_close();

		// What the flag does and does not change, said once under the table
		// rather than on every row (1.238.0).
		echo '<p class="description gg-household-billing-note">';
		echo esc_html( $billing_help ) . ' ';
		esc_html_e( '"Billed separately" changes who receives billing emails, payment reminders and payment events, and whose account pays for memberships started from now on. Memberships already running keep billing the account they are on.', 'gather-grove-booking' );
		echo '</p>';

		Ui::card_close();

		echo '<div class="gg-household-add gg-booking-card-grid">';

		Ui::card_open(
			__( 'Add a dependent', 'gather-grove-booking' ),
			__( 'For a child or anyone without their own login.', 'gather-grove-booking' )
		);
		?>
		<p>
			<label for="gg-household-dep-name"><?php esc_html_e( 'Name', 'gather-grove-booking' ); ?></label><br>
			<input type="text" class="regular-text" id="gg-household-dep-name" autocomplete="off">
		</p>
		<p>
			<label for="gg-household-dep-dob"><?php esc_html_e( 'Date of birth (optional)', 'gather-grove-booking' ); ?></label><br>
			<input type="date" id="gg-household-dep-dob">
		</p>
		<p>
			<label><input type="checkbox" id="gg-household-dep-billed"> <?php esc_html_e( 'Billed separately', 'gather-grove-booking' ); ?></label><br>
			<span class="description"><?php echo esc_html( $billing_help ); ?></span>
		</p>
		<p>
			<button type="button" class="button button-primary" id="gg-household-add-dependent">
				<?php esc_html_e( 'Add dependent', 'gather-grove-booking' ); ?>
			</button>
		</p>
		<?php
		Ui::card_close();

		Ui::card_open(
			__( 'Link an existing adult', 'gather-grove-booking' ),
			__( 'For a partner or family member who already has their own account. Enter the email on their account.', 'gather-grove-booking' )
		);
		?>
		<p>
			<label for="gg-household-link-email"><?php esc_html_e( 'Account email', 'gather-grove-booking' ); ?></label><br>
			<input type="email" class="regular-text" id="gg-household-link-email" autocomplete="off">
		</p>
		<p>
			<label for="gg-household-link-billed"><?php esc_html_e( 'Billing', 'gather-grove-booking' ); ?></label><br>
			<select id="gg-household-link-billed">
				<option value=""><?php esc_html_e( 'Automatic — adults pay for themselves', 'gather-grove-booking' ); ?></option>
				<option value="1"><?php esc_html_e( 'Billed separately', 'gather-grove-booking' ); ?></option>
				<option value="0">
					<?php
					/* translators: %s: the household payer's name */
					echo esc_html( sprintf( __( 'Billed to %s', 'gather-grove-booking' ), $payer_name ) );
					?>
				</option>
			</select><br>
			<span class="description"><?php esc_html_e( 'Automatic: someone 18 or over, or with no date of birth on file, is billed separately; someone under 18 follows the site setting under Settings → Payments.', 'gather-grove-booking' ); ?></span>
		</p>
		<p>
			<button type="button" class="button button-primary" id="gg-household-link-adult">
				<?php esc_html_e( 'Link member', 'gather-grove-booking' ); ?>
			</button>
		</p>
		<?php
		Ui::card_close();

		echo '</div>';

		// The JS sets this element's className to `notice inline notice-*`
		// itself when it has something to say, so it stays a bare `.notice`.
		echo '<p id="gg-household-feedback" class="notice inline" style="display:none;"></p>';

		echo '</div>';
		// Household panel behaviour lives in assets/admin/js/gather-grove-admin.js
		// (self-contained IIFE keyed off #gg-household-panel data-* attributes) —
		// moved out of an inline <script> for wp.org compliance.
	}

	/**
	 * A booking / payment status as a pill. The variant IS the status: every
	 * value that reaches here (confirmed, cancelled, pending_approval, paid,
	 * free, comp, package, dropin, …) is one of Booking's badge aliases, and
	 * an alias the stylesheet does not know renders as the neutral base pill.
	 */
	private function status_badge( string $status ): void {
		Ui::badge( ucwords( str_replace( '_', ' ', $status ) ), '' !== $status ? $status : 'neutral' );
	}
}