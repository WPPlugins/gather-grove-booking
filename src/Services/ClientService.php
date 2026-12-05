<?php
/**
 * Client account management.
 *
 * Creates client records, handles guest-to-member conversion, and manages
 * studio credit balances.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\Logger;
use GatherGrove\Booking\Utilities\Uuid;

final class ClientService {

	/**
	 * Control-channel hook: a Member record was just created — a fresh
	 * gg_clients insert linked to a WP user (core ADR 0012, payload P1).
	 * Fired alongside the `member.created` activity kind from the single
	 * insert choke point in {@see self::get_or_create()}. Communities
	 * provisions profile/settings rows on it. Import/backfill paths do
	 * not fire it (no replayed welcome flows), and login-less household
	 * dependents never do (no WP user identity).
	 *
	 * @param int   $member_id   WP user ID.
	 * @param array $member_data { client_id, email, name, is_guest, created_via }
	 */
	public const HOOK_MEMBER_CREATED = 'gather_grove/member_created';

	// ---------------------------------------------------------------------------
	// Phone requirement (booking.require_phone) — shared across every
	// participant-creating flow: registration, class booking, enrollment,
	// appointment, package/membership purchase. The gate always applies to the
	// person making the booking/purchase (the booker), never to gifted
	// recipients or group "friend" seats (those have no individual client
	// record). See CLAUDE.md require_phone notes.
	// ---------------------------------------------------------------------------

	/** Whether the studio requires a phone number (default on). */
	public static function phone_required(): bool {
		return (bool) SettingsManager::get( 'booking.require_phone', true );
	}

	/** Reads a client's stored phone (empty string when none / invalid id). */
	public static function get_phone( int $client_id ): string {
		global $wpdb;
		if ( $client_id <= 0 ) {
			return '';
		}
		return (string) $wpdb->get_var(
			$wpdb->prepare( "SELECT phone FROM %i WHERE id = %d", DbTables::clients(), $client_id )
		);
	}

	/** Whether a client row already has a non-empty phone on file. */
	public static function client_has_phone( int $client_id ): bool {
		global $wpdb;
		if ( $client_id <= 0 ) {
			return false;
		}
		$phone = (string) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT phone FROM %i WHERE id = %d",
				DbTables::clients(),
				$client_id
			)
		);
		return '' !== trim( $phone );
	}

	/**
	 * Persists a phone number onto a client row when supplied (capped at 30
	 * chars to match the column). Non-destructive: a blank value is ignored so
	 * a stored number is never wiped by an empty submit.
	 */
	public static function save_phone( int $client_id, string $phone ): void {
		global $wpdb;
		$phone = trim( $phone );
		if ( $client_id <= 0 || '' === $phone ) {
			return;
		}
		$wpdb->update(
			DbTables::clients(),
			[ 'phone' => substr( $phone, 0, 30 ) ],
			[ 'id' => $client_id ],
			[ '%s' ],
			[ '%d' ]
		);
	}

	/**
	 * Creates or retrieves the gg_clients row for a WP user.
	 *
	 * Single source of truth for gg_clients row creation. Idempotent — safe
	 * to call multiple times for the same user_id.
	 *
	 * A brand-new insert (not a found row, not an orphan reclaim) announces
	 * the Member: the HOOK_MEMBER_CREATED control hook + the `member.created`
	 * activity kind (core ADR 0012, P1) — except when `$created_via` is
	 * 'import' (backfills and migrations must not replay welcome flows).
	 *
	 * @param int    $user_id     WP users.ID.
	 * @param bool   $is_guest    Whether this is a guest record.
	 * @param string $created_via Entry point per activity-events.md §2
	 *                            ('wp_registration' | 'booking_checkout' |
	 *                            'course_enrollment' | 'admin_invite' |
	 *                            'import'). Callers that don't pass one fall
	 *                            back to 'booking_checkout' — the lazy
	 *                            create-on-first-commerce paths.
	 *
	 * @return int  gg_clients row ID, or 0 on failure.
	 */
	public static function get_or_create( int $user_id, bool $is_guest = false, string $created_via = '' ): int {
		global $wpdb;

		if ( $user_id <= 0 ) {
			return 0;
		}

		$existing = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE user_id = %d LIMIT 1",
				DbTables::clients(),
				$user_id
			)
		);

		if ( $existing ) {
			return (int) $existing;
		}

		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return 0;
		}

		// Reclaim an orphan row with this email — a guest's, or one left
		// unlinked before 1.252.0 — so their booking / transaction history
		// follows them instead of a duplicate being made. NOT a deleted
		// member's sealed row (member_deleted_at, rule 216): a new sign-up
		// with that address may be someone else, and silently inheriting the
		// old notes, credit and household is audit ID-8. It starts fresh.
		//
		// 🚨 NOT a `guest_attendee` row either (audit 2026-11 H4). That row is
		// a BUYER's record of a guest they named on a group booking, parented
		// to the buyer. Writing a login onto it put the new account inside
		// the buyer's household, invisibly (household_members() hides guest
		// rows): they could not add their own children or join their real
		// household, and their billing mail went to the buyer. The account
		// gets its own row, exactly as when the guest already had one.
		$orphan_id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM %i
				  WHERE user_id IS NULL
				    AND member_deleted_at IS NULL
				    AND email = %s
				    AND ( source IS NULL OR source != 'guest_attendee' )
				  LIMIT 1",
				DbTables::clients(),
				$user->user_email
			)
		);

		if ( $orphan_id ) {
			$wpdb->update(
				DbTables::clients(),
				[ 'user_id' => $user_id ],
				[ 'id'      => (int) $orphan_id ],
				[ '%d' ],
				[ '%d' ]
			);

			Logger::info( 'ClientService: reclaimed orphan client row by email', [
				'client_id'   => (int) $orphan_id,
				'new_user_id' => $user_id,
				'email'       => $user->user_email,
			] );

			// The guest's "no" to marketing becomes the account's (rule 225).
			ConsentMirror::carry_guest_refusal( (int) $orphan_id, $user_id );

			return (int) $orphan_id;
		}

		$inserted = $wpdb->insert(
			DbTables::clients(),
			[
				'uuid'       => Uuid::generate(),
				'user_id'    => $user_id,
				'email'      => $user->user_email,
				'name'       => $user->display_name,
				'is_guest'   => $is_guest ? 1 : 0,
				'created_at' => current_time( 'mysql', true ),
			],
			[ '%s', '%d', '%s', '%s', '%d', '%s' ]
		);

		if ( ! $inserted ) {
			// A concurrent request may have inserted the row between our
			// SELECT and this INSERT (first-boot upgrader backfill running on
			// two simultaneous requests; simultaneous checkout + login). The
			// UNIQUE key on user_id makes the losing INSERT fail — re-select
			// and treat as success instead of logging a spurious ERROR.
			$winner = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM %i WHERE user_id = %d LIMIT 1",
					DbTables::clients(),
					$user_id
				)
			);

			if ( $winner ) {
				return (int) $winner;
			}

			Logger::error( 'ClientService: failed to create gg_clients row', [
				'user_id' => $user_id,
				'error'   => $wpdb->last_error,
			] );
			return 0;
		}

		$client_id = (int) $wpdb->insert_id;

		Logger::info( 'ClientService: client record created', [
			'user_id'   => $user_id,
			'client_id' => $client_id,
		] );

		if ( 'import' !== $created_via ) {
			$created_via = '' !== $created_via ? $created_via : 'booking_checkout';

			do_action(
				self::HOOK_MEMBER_CREATED,
				$user_id,
				[
					'client_id'   => $client_id,
					'email'       => $user->user_email,
					'name'        => $user->display_name,
					'is_guest'    => $is_guest,
					'created_via' => $created_via,
				]
			);

			ActivityEmitter::member_created( $user_id, $created_via );
		}

		return $client_id;
	}

	/**
	 * Searches gg_clients by name, email, phone, or a searchable custom field
	 * (rule 248).
	 *
	 * The discovery read-seam for client lookup. Queries gg_clients directly so
	 * **pure guest clients** — rows with no WP user account — are found, which a
	 * WordPress-user search (get_users) cannot reach. Returns lightweight rows;
	 * the caller resolves balances and performs its own capability check (no
	 * internal cap checks here — same contract as the other read seams).
	 *
	 * @param string $query Substring matched (case-insensitively) against
	 *                      name, email, and phone. Trimmed; a blank query
	 *                      returns an empty array.
	 * @param int    $limit Maximum rows. Clamped to 1–100. Default 20.
	 *
	 * @return array<int, array{client_id:int, user_id:?int, name:string, email:string, phone:string, fields:string}>
	 *         Matches ordered by name then id. `fields` is the client's
	 *         Clients-list custom fields as one line ('' when none). Distinct by client id (the
	 *         primary key), so never duplicated.
	 */
	public static function search( string $query, int $limit = 20 ): array {
		global $wpdb;

		$query = trim( $query );
		if ( '' === $query ) {
			return [];
		}

		$limit = max( 1, min( 100, $limit ) );
		$like  = '%' . $wpdb->esc_like( $query ) . '%';
		// 1.287.0 (rule 248): a studio's searchable custom fields (a
		// membership card number) too; '' matches nobody.
		$cf_ids = ClientCustomFields::matching_client_ids( $query );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, user_id, name, email, phone, custom_fields FROM %i WHERE name LIKE %s OR email LIKE %s OR phone LIKE %s OR FIND_IN_SET( id, %s ) > 0" .
				" ORDER BY name ASC, id ASC LIMIT %d",
				DbTables::clients(),
				$like,
				$like,
				$like,
				$cf_ids,
				$limit
			)
		);

		if ( ! is_array( $rows ) ) {
			return [];
		}

		return array_map(
			static function ( $row ): array {
				return [
					'client_id' => (int) $row->id,
					'user_id'   => null === $row->user_id ? null : (int) $row->user_id,
					'name'      => (string) $row->name,
					'email'     => (string) $row->email,
					'phone'     => (string) $row->phone,
					// "Membership card no. 1234" — the list fields, for a picker.
					'fields'    => ClientCustomFields::summary_line( $row->custom_fields ?? null ),
				];
			},
			$rows
		);
	}

	/**
	 * Resolves or creates a WP user + gg_clients row by email.
	 *
	 * The canonical email-keyed account bootstrap used by every guest /
	 * for-someone-else checkout flow (bookings, appointments, walk-ins,
	 * enrollment, package purchases). Lives here in ClientService (rule 34 —
	 * client creation is centralized) rather than on a feature controller, so
	 * the free build's booking flows can call it even when the memberships /
	 * packages feature is stripped. Fires `gather_grove_client_created_for`
	 * (docs/booking-contract.md) on a freshly-created account; must not send a
	 * user-visible email directly (rule 39 — pre-payment).
	 *
	 * @param string $email       Recipient email.
	 * @param string $name        Recipient display name (optional).
	 * @param string $context     Context for the welcome email: 'package' or 'booking'. Default 'package'.
	 * @param bool   $is_gift     Whether this account is being created for a gift recipient.
	 * @param string $created_via Passed through to {@see self::get_or_create()}
	 *                            for the member-created announcement; defaults
	 *                            there to 'booking_checkout' (this method IS
	 *                            the guest/checkout bootstrap).
	 *
	 * @return int gg_clients row ID, or 0 on failure.
	 */
	/**
	 * Whether a WP account already owns this email (audit B5/B6).
	 *
	 * The public guest-checkout rails resolve a buyer from a submitted,
	 * UNVERIFIED email. When that email already belongs to an account, the
	 * request must not be allowed to act as that account — the caller has to
	 * log in. Callers ask this BEFORE get_or_create_by_email(), which would
	 * otherwise silently hand back the existing account's client row.
	 */
	public static function email_has_account( string $email ): bool {
		return '' !== $email && false !== get_user_by( 'email', $email );
	}

	/**
	 * The refusal every guest rail returns for an email that already has an
	 * account (audit B6): log in, don't impersonate.
	 */
	public static function login_required_for_existing_email_error(): \WP_Error {
		return new \WP_Error(
			'gg_login_required',
			__( 'An account already exists for that email address. Please log in to continue.', 'gather-grove-booking' ),
			[ 'status' => 401 ]
		);
	}

	/**
	 * Whether an email belongs to a MEMBER — an account somebody has claimed —
	 * as opposed to a guest row that only ever came from a checkout form.
	 *
	 * 🚨 The guest rails resolve a typed email to an account. A returning
	 * guest (rule 77: `is_guest = 1`, never logged in) must be able to book
	 * again without a password, but a typed email must never attach a booking
	 * to a member's account, mail them a confirmation they never made, or —
	 * as Step 1b used to — re-flag them `is_guest = 1` (which, under
	 * `guest_waiver_mode = pending`, waives their waiver gate). The line is
	 * the guest flag: a guest account is re-usable from the form; a member
	 * account is asked to log in. A WP user with no client row yet counts as
	 * a member — it is not a row the checkout created.
	 */
	public static function email_belongs_to_member( string $email ): bool {
		$email = sanitize_email( $email );

		if ( '' === $email ) {
			return false;
		}

		$user = get_user_by( 'email', $email );

		if ( ! $user ) {
			return false;
		}

		global $wpdb;

		$is_guest = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT is_guest FROM %i WHERE user_id = %d LIMIT 1',
				DbTables::clients(),
				(int) $user->ID
			)
		);

		return null === $is_guest || 1 !== (int) $is_guest;
	}

	public static function get_or_create_by_email( string $email, string $name = '', string $context = 'package', bool $is_gift = false, string $created_via = '' ): int {
		$user = get_user_by( 'email', $email );

		if ( ! $user ) {
			// Use the full email address as the username — cleaner for studio
			// clients and avoids confusing auto-generated suffixes. Email
			// uniqueness is already guaranteed by the get_user_by check above.
			$username = sanitize_user( $email, true );

			// Fallback: if sanitize_user strips the email to empty (rare edge
			// case with unusual characters), use the local part + random suffix.
			if ( '' === $username ) {
				$username = sanitize_user(
					explode( '@', $email )[0] . '_' . wp_generate_password( 4, false )
				);
			}

			$user_id = wp_create_user(
				$username,
				wp_generate_password( 16 ),
				$email
			);

			if ( is_wp_error( $user_id ) ) {
				Logger::error( 'Failed to create user for recipient', [
					'email' => $email,
					'error' => $user_id->get_error_message(),
				] );
				return 0;
			}

			$name_parts = explode( ' ', $name );

			wp_update_user( [
				'ID'           => $user_id,
				'display_name' => $name ?: $email,
				'first_name'   => $name_parts[0] ?? '',
				'last_name'    => $name_parts[1] ?? '',
			] );

			$wp_user = new \WP_User( $user_id );
			$wp_user->add_role( 'gg_client' );

			do_action( 'gather_grove_client_created_for', $user_id, $email, $name, $context, $is_gift );

			Logger::info( 'New client created for recipient', [
				'user_id' => $user_id,
				'email'   => $email,
			] );
		} else {
			$user_id = $user->ID;
		}

		return self::get_or_create( (int) $user_id, false, $created_via );
	}

	/**
	 * Creates a self-service client account from the in-modal register flow
	 * (rule 148 register state). Distinct from get_or_create_by_email() — the
	 * guest / checkout bootstrap that assigns a random password and never logs
	 * the visitor in. Here the visitor chooses their OWN password and the
	 * caller (AuthController::register) signs them in immediately after.
	 *
	 * Creates the WP user with the chosen password, assigns the gg_client role,
	 * mirrors the name onto the user record, and creates the gg_clients row via
	 * get_or_create() (rule 34 — the only path to a gg_clients row). Does NOT
	 * fire gather_grove_client_created_for: the caller signs the user in right
	 * after, and on_wp_login() passively verifies the email (rule 129), so a
	 * verification email would be redundant.
	 *
	 * @param string $email    New account email (already validated by the caller).
	 * @param string $password Chosen password (already length-checked by the caller).
	 * @param string $name     Optional display name.
	 *
	 * @return int|\WP_Error WP users.ID on success, WP_Error on failure
	 *                       (code 'gg_register_email_exists' when the email is
	 *                       already registered).
	 */
	public static function create_self_registered( string $email, string $password, string $name = '', string $phone = '' ) {
		if ( get_user_by( 'email', $email ) ) {
			return new \WP_Error(
				'gg_register_email_exists',
				__( 'An account already exists for that email address. Please log in instead.', 'gather-grove-booking' )
			);
		}

		// Use the full email as the username for parity with
		// get_or_create_by_email(). Fall back to a suffixed local-part if
		// sanitize_user() empties it or the username is already taken.
		$username = sanitize_user( $email, true );
		if ( '' === $username || username_exists( $username ) ) {
			$username = sanitize_user(
				explode( '@', $email )[0] . '_' . wp_generate_password( 4, false )
			);
		}

		$user_id = wp_create_user( $username, $password, $email );

		if ( is_wp_error( $user_id ) ) {
			Logger::error( 'Self-registration failed to create user', [
				'email' => $email,
				'error' => $user_id->get_error_message(),
			] );
			return $user_id;
		}

		$name       = trim( $name );
		$name_parts = '' !== $name ? preg_split( '/\s+/', $name, 2 ) : [];

		wp_update_user( [
			'ID'           => $user_id,
			'display_name' => '' !== $name ? $name : $email,
			'first_name'   => $name_parts[0] ?? '',
			'last_name'    => $name_parts[1] ?? '',
		] );

		( new \WP_User( $user_id ) )->add_role( 'gg_client' );

		$client_id = self::get_or_create( (int) $user_id, false, 'wp_registration' );

		// Persist the phone on the gg_clients row when supplied (the register
		// form collects it when booking.require_phone is on).
		self::save_phone( $client_id, $phone );

		Logger::info( 'Self-registered client created', [
			'user_id' => $user_id,
			'email'   => $email,
		] );

		return (int) $user_id;
	}

	/**
	 * Creates an account from a clicked magic link under the 'anyone' policy
	 * (ADR 0013). The create_self_registered() shape minus the chosen
	 * password/name/phone: the password is random and never surfaced (the
	 * member can set one later via the reset flow, which flips them to
	 * hybrid), and the click itself already proved mailbox ownership — the
	 * caller signs them in and fires wp_login, whose passive-verification
	 * hook does the rest. Reaching this at all means the email had no WP
	 * user; any prior GUEST booking history under the address is attached by
	 * the wp_login guest-convert, not here.
	 *
	 * @param string $email New account email (already validated by the caller).
	 *
	 * @return int|\WP_Error WP users.ID on success, WP_Error on failure.
	 */
	public static function create_passwordless( string $email ) {
		if ( get_user_by( 'email', $email ) ) {
			return new \WP_Error(
				'gg_magic_email_exists',
				__( 'An account already exists for that email address.', 'gather-grove-booking' )
			);
		}

		$username = sanitize_user( $email, true );
		if ( '' === $username || username_exists( $username ) ) {
			$username = sanitize_user(
				explode( '@', $email )[0] . '_' . wp_generate_password( 4, false )
			);
		}

		$user_id = wp_create_user( $username, wp_generate_password( 32 ), $email );

		if ( is_wp_error( $user_id ) ) {
			Logger::error( 'Magic-link registration failed to create user', [
				'email' => $email,
				'error' => $user_id->get_error_message(),
			] );
			return $user_id;
		}

		wp_update_user( [
			'ID'           => $user_id,
			'display_name' => $email,
		] );

		( new \WP_User( $user_id ) )->add_role( 'gg_client' );

		self::get_or_create( (int) $user_id, false, 'magic_link' );

		Logger::info( 'Passwordless client created via magic link', [
			'user_id' => $user_id,
			'email'   => $email,
		] );

		return (int) $user_id;
	}

	/**
	 * Flips an existing guest record to a full client record.
	 *
	 * Guarded so the UPDATE only runs — and the action only fires — when the
	 * row is currently `is_guest = 1`. This keeps the hook idempotent: calling
	 * it on every login is a cheap no-op for users who aren't guests (the
	 * guard SELECT short-circuits before any write). Fires the
	 * `gather_grove_guest_converted` action only on an actual 1 → 0 flip.
	 *
	 * @param int $user_id  WP users.ID of the user who just authenticated.
	 *
	 * @return bool True if a row was flipped this call, false otherwise.
	 */
	public static function convert_guest( int $user_id ): bool {
		global $wpdb;

		if ( $user_id <= 0 ) {
			return false;
		}

		$is_guest = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT is_guest FROM %i WHERE user_id = %d LIMIT 1",
				DbTables::clients(),
				$user_id
			)
		);

		if ( null === $is_guest || 0 === (int) $is_guest ) {
			return false;
		}

		$updated = $wpdb->update(
			DbTables::clients(),
			[ 'is_guest' => 0 ],
			[ 'user_id' => $user_id ],
			[ '%d' ],
			[ '%d' ]
		);

		if ( ! $updated ) {
			return false;
		}

		do_action( 'gather_grove_guest_converted', $user_id );
		Logger::info( 'Guest converted to client', [ 'user_id' => $user_id ] );

		return true;
	}

	/**
	 * Hook handler for `wp_login`. Promotes a guest `gg_clients` row to a full
	 * client the first time the user authenticates — covers the password-set
	 * flow (users log in immediately after setting their password) and any
	 * future auth path. Idempotent for non-guests via convert_guest()'s guard.
	 *
	 * Also passively verifies the client's email: a successful login proves
	 * the user owns the email address (they either remembered the password
	 * set via the welcome email or successfully completed the reset flow).
	 *
	 * @param string   $user_login  Login name supplied by wp_login (unused).
	 * @param \WP_User $user        The authenticated user object.
	 */
	public static function on_wp_login( string $user_login, \WP_User $user ): void {
		self::convert_guest( (int) $user->ID );
		self::verify_email_via_proof( (int) $user->ID, 'login' );
	}

	/**
	 * Hook handler for `password_reset` (fires after the user completes the
	 * password-reset flow). Same ownership-proof logic as wp_login —
	 * completing the reset means the user could read the email address on
	 * file, so passively flip them to verified.
	 *
	 * @param \WP_User $user      The user whose password was reset.
	 * @param string   $new_pass  The new password (unused).
	 */
	public static function on_password_reset( \WP_User $user, string $new_pass ): void {
		self::verify_email_via_proof( (int) $user->ID, 'password_reset' );
	}

	// ---------------------------------------------------------------------------
	// Email verification (v0.7.64)
	// ---------------------------------------------------------------------------

	/**
	 * Generates the signed verification token for a client. Mirrors rule 63's
	 * invoice-token pattern: hash binds to a stable per-row field (created_at)
	 * so the token survives across orphan-reclaim cycles (rule 34) but
	 * naturally invalidates if the row is replaced. Empty string on lookup
	 * failure — callers should treat that as "cannot generate, abort".
	 */
	public static function generate_verification_token( int $client_id ): string {
		if ( $client_id <= 0 ) {
			return '';
		}

		$row = self::fetch_client_for_verification( $client_id );
		if ( null === $row ) {
			return '';
		}

		return wp_hash( $client_id . '|' . $row->created_at . '|email_verify' );
	}

	/**
	 * Validates a verification token and flips email_verified=1 on success.
	 * Returns one of: 'verified' (just flipped), 'already' (was already
	 * verified — idempotent success), 'invalid' (token mismatch, client
	 * missing, or input out of bounds). Callers should branch their HTML
	 * landing on the three states.
	 */
	public static function verify_email_with_token( int $client_id, string $token ): string {
		if ( $client_id <= 0 || '' === $token ) {
			return 'invalid';
		}

		$row = self::fetch_client_for_verification( $client_id );
		if ( null === $row ) {
			return 'invalid';
		}

		$expected = wp_hash( $client_id . '|' . $row->created_at . '|email_verify' );
		if ( ! hash_equals( $expected, $token ) ) {
			return 'invalid';
		}

		if ( 1 === (int) $row->email_verified ) {
			return 'already';
		}

		return self::mark_email_verified( $client_id, 'token_click' ) ? 'verified' : 'invalid';
	}

	/**
	 * Returns true when the given client row is marked verified. Reads
	 * directly from gg_clients — no caching, no defaults — so callers always
	 * see the live state. Returns false when the client_id is unknown.
	 */
	public static function is_email_verified( int $client_id ): bool {
		global $wpdb;

		if ( $client_id <= 0 ) {
			return false;
		}

		$value = $wpdb->get_var( $wpdb->prepare(
			"SELECT email_verified FROM %i WHERE id = %d LIMIT 1",
			DbTables::clients(),
			$client_id
		) );

		return 1 === (int) $value;
	}

	/**
	 * Passive verification: marks the gg_clients row matching this WP user_id
	 * as verified. Used by the wp_login and password_reset hooks — both
	 * actions prove the user owns the email on file. No-ops when no client
	 * row exists or the row is already verified. Logs at info level so
	 * studios can audit the path that promoted each client to verified.
	 */
	public static function verify_email_via_proof( int $user_id, string $reason ): void {
		global $wpdb;

		if ( $user_id <= 0 ) {
			return;
		}

		$client_id = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM %i WHERE user_id = %d LIMIT 1",
			DbTables::clients(),
			$user_id
		) );

		if ( $client_id <= 0 ) {
			return;
		}

		if ( self::is_email_verified( $client_id ) ) {
			return;
		}

		self::mark_email_verified( $client_id, $reason );
	}

	/**
	 * Internal helper. Flips email_verified to 1 and stamps email_verified_at
	 * with the current UTC time. Logs at info level so studios can audit
	 * which path verified each client (token click / login / password reset).
	 */
	private static function mark_email_verified( int $client_id, string $reason ): bool {
		global $wpdb;

		$updated = $wpdb->update(
			DbTables::clients(),
			[
				'email_verified'    => 1,
				'email_verified_at' => current_time( 'mysql', true ),
			],
			[ 'id' => $client_id ],
			[ '%d', '%s' ],
			[ '%d' ]
		);

		if ( false === $updated ) {
			Logger::error( 'ClientService: failed to mark email verified', [
				'client_id' => $client_id,
				'error'     => $wpdb->last_error,
			] );
			return false;
		}

		Logger::info( 'ClientService: email verified', [
			'client_id' => $client_id,
			'reason'    => $reason,
		] );

		return true;
	}

	/**
	 * Fetches the row fields needed for verification flows. Centralised so
	 * the SELECT stays consistent between token generation and validation.
	 */
	private static function fetch_client_for_verification( int $client_id ): ?\stdClass {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT id, email, created_at, email_verified FROM %i WHERE id = %d LIMIT 1",
			DbTables::clients(),
			$client_id
		) );

		return $row instanceof \stdClass ? $row : null;
	}

	// ---------------------------------------------------------------------------
	// Family & Household Accounts (Phase 0) — see docs/family-accounts-spec.md
	//
	// Semantics of gg_clients.household_parent_id:
	//   NULL            → a normal, self-owned client (every existing row).
	//   <parent client> → this client is a household MEMBER whose payer/manager
	//                      is that parent client. Directional, single-parent,
	//                      one level deep (decision §8.4 — a person is a payer
	//                      XOR a member, never both, no nesting).
	//
	// ClientService is the only legitimate writer of gg_clients rows (rule 34),
	// so the household roster lives here too. The two MUTATORS (create_dependent,
	
	// READERS (household_members, can_manage) are NOT gated, so a lapsed studio's
	// existing data stays readable and booking-for-member resolution still works
	// (own-your-data §5.5 — the booking path falls back to self when gated, it
	// does not error).
	// ---------------------------------------------------------------------------

	/**
	 * Fails closed (false) if the gate can't be resolved.
	 */
	public static function household_enabled(): bool {
		$enabled = false;
		
		// (and every household mutation surface), so the method honestly
		
		
		return $enabled;
	}

	/**
	 * THE single answer to "whose records may this person act on?" (spec §11).
	 *
	 * Returns every `gg_clients.id` the actor may manage, always including the
	 * actor themselves. Two shapes, and the difference between them IS the
	 * peer model:
	 *
	 * - **A payer** (`household_parent_id IS NULL`) gets the household's
	 *   login-less members — dependents, plus their own Me+Guests attendees
	 *   (rows they created by booking a seat for someone) — every
	 *   SUPPORTED ADULT (see below), and every CHILD WITH THEIR OWN LOGIN
	 *   (under 18 by the birthday on file, 1.240.0).
	 * - **A managing adult** (`household_manager = 1`) gets the household's
	 *   DEPENDENTS and SUPPORTED ADULTS, and nothing else. Never the payer,
	 *   never an unsupported sibling adult. A manager acts *for the people
	 *   being cared for*, which is the whole point: the payer stops being the
	 *   only adult who can, without anyone gaining power over an adult who has
	 *   not agreed to it.
	 *
	 * 🔑 **NO ADULT EVER APPEARS IN ANOTHER ADULT'S SET WITHOUT THAT ADULT'S
	 * OWN CONSENT — including in the payer's.** `user_id IS NULL` is what
	 * makes someone actable-for by default: a person with their own login has
	 * their own agency, books for themselves, and signs their own waivers.
	 * Before 1.121.0 the payer's set was every household row, which swept
	 * LINKED ADULTS in — never deliberately, just as a side effect of the
	 * 1.79.0 widening that was chasing missing *children's* rows. The result
	 * was one-directional: a manager could not
	 * see the payer, while the payer saw the manager's bookings, waivers and
	 * documents. Rob spotted the asymmetry. There is no reason for it —
	 * `pays_for()` already returns false for a linked adult (their own login
	 * means their own membership bills to them), so the payer had visibility
	 * over someone whose money, agency and paperwork are all their own.
	 *
	 * 🔑 **THE SUPPORTED-ADULT EXCEPTION (1.168.0, spec §12).** The invariant
	 * above is a default, not an absolute, and reading it as absolute was a
	 * real bug. An adult can have their own login and still need a parent or
	 * caregiver to book for them — self-directed and day-programme
	 * participants are an entire population, not an edge case, and at Hudson
	 * Valley InterArts they are most of the roster. `household_supported = 1`
	 * on a linked adult is that person's recorded consent, and it widens the
	 * caregivers' sets to include them.
	 *
	 * The topology stays provably **two-tier and acyclic**: caregivers (the
	 * payer + managers) act for the cared-for (dependents + supported adults),
	 * and `set_member_manager()` / `set_member_supported()` each refuse a row
	 * that already holds the other flag, so nobody is ever in both tiers and
	 * two adults can never end up acting for each other.
	 *
	 * ⚠️ **Household ADMINISTRATION is a different question and must not ask
	 * this method.** The payer still lists, unlinks and grants management over
	 * linked adults — that is ownership of the household, not agency over a
	 * person. Those paths key off the `household_parent_id` column directly
	 * (`household_members()`, `unlink_member()`, `set_member_manager()`).
	 * Conflating the two is what produced the asymmetry in the first place.
	 *
	 * ⚠️ **"WHO MAY I BOOK FOR?" IS THIS QUESTION AND MUST ASK THIS METHOD.**
	 * Use `bookable_members()`, which is a thin roster wrapper around it. A
	 * picker built from `household_members()` offers people the gate then
	 * refuses — which is exactly how 1.168.0's bug reached a customer.
	 *
	 * 🔑 **THIS IS THE ONLY PLACE THE SET IS COMPUTED.** `can_manage()` (the
	 * authorization gate) and `ClientDashboardWidget::household_scope()` (the
	 * portal's visibility scope) both route through it. They were two
	 * independent implementations of the same question until 1.121.0, and the
	 * failure mode when they drift is silent and total: a manager passes every
	 * server-side gate and still sees an EMPTY portal, because the gate said
	 * yes and the query never widened. That is the rule-1.77.0 blind spot, and
	 * it has been shipped eight separate times. Do not add a third reader —
	 * ask this one.
	 *
	 * Intentionally ungated, exactly as `can_manage()` always was: this reads
	 * relationships that already exist, and gating it would strand a manager
	 *
	 * ⚠️ **DELIBERATELY NOT MEMOISED, and that was a considered reversal.** A
	 * per-request cache keyed on the actor looked free — the portal asks once
	 * per section, nine times on a full dashboard render. It is not free,
	 * because `household_parent_id` is written by more than the two linking
	 * methods: `create_dependent()` writes it, every Migration writer writes
	 * it, and any admin tool with raw SQL can. A parent who adds a child and
	 * sees the portal re-render in the same request would have read a stale set
	 * and found the new child's rows missing. Caching an AUTHORIZATION answer
	 * to save two indexed lookups is the wrong trade; this is one PK lookup
	 * plus one hit on `idx_household_parent`.
	 *
	 * (The memo shipped in the first cut of 1.121.0 and was caught by
	 * `DocumentsTabPromotionTest` reading a household built after the cache was
	 * warmed — exactly the shape of the production bug.)
	 *
	 * @return int[] Unique client ids, actor first.
	 */
	public static function manageable_client_ids( int $actor_client_id ): array {
		if ( $actor_client_id <= 0 ) {
			return [];
		}

		global $wpdb;

		$table = DbTables::clients();
		$ids   = [ $actor_client_id ];

		$actor = $wpdb->get_row( $wpdb->prepare(
			"SELECT household_parent_id, household_manager FROM %i WHERE id = %d LIMIT 1",
			$table,
			$actor_client_id
		) );

		if ( $actor ) {
			if ( null === $actor->household_parent_id ) {
				// Guest attendees stay IN the payer's set — they are rows the
				// payer created by booking a seat for someone (Me + Guests),
				// so the payer is the only person who can manage them.
				//
				// `household_supported = 1` is the second limb: a linked adult
				// who has consented to being booked for (§12). It is written
				// only by set_member_supported(), never inferred, and cleared
				// on unlink — so an adult can never arrive here by accident.
				$rows = $wpdb->get_col( $wpdb->prepare(
					"SELECT id FROM %i
					  WHERE household_parent_id = %d
					    AND ( user_id IS NULL OR household_supported = 1 )",
					$table,
					$actor_client_id
				) );

				// 🔑 The third limb (1.240.0, household payer billing step 2):
				// a CHILD with their own login — under 18 by the birthday on
				// file. A child is not an adult, so the "no adult without their
				// consent" invariant above never covered them; they fell out
				// of the payer's set only as a side effect of 1.121.0 keying
				// "adult" on `user_id`. Without them the payer cannot see, book
				// for, or start the membership of a child they pay for.
				//
				// 🚨 A birthday ON FILE is required. No birthday is how a
				// linked spouse looks, and sweeping them in is exactly the
				// asymmetry 1.121.0 removed. A manager never qualifies (the
				// two-tier rule). Turning 18 drops them out on its own.
				$children = $wpdb->get_results( $wpdb->prepare(
					"SELECT id, date_of_birth FROM %i
					  WHERE household_parent_id = %d
					    AND user_id IS NOT NULL
					    AND household_manager = 0
					    AND household_supported = 0
					    AND date_of_birth IS NOT NULL",
					$table,
					$actor_client_id
				) );
				foreach ( (array) $children as $child ) {
					if ( self::is_minor_by_birthday( (string) $child->date_of_birth ) ) {
						$rows[] = (int) $child->id;
					}
				}
			} elseif ( 1 === (int) $actor->household_manager ) {
				// Dependents and supported adults. `user_id IS NULL` is what
				// makes someone a dependent (§8.4) — but guest attendees share
				// that shape and the household link purely as a booking
				// artifact of the payer's, so they are excluded the same way
				// `household_members()` excludes them from the family picker.
				//
				// `id != actor` is belt-and-braces against a row that holds
				// BOTH flags. The mutators refuse that combination, but this
				// column is reachable by raw SQL and by every Migration
				// writer, and a manager appearing in their own manageable set
				// would be a confusing (if harmless) way to find out.
				$rows = $wpdb->get_col( $wpdb->prepare(
					"SELECT id FROM %i
					  WHERE household_parent_id = %d
					    AND ( user_id IS NULL OR household_supported = 1 )
					    AND ( source IS NULL OR source != 'guest_attendee' )
					    AND id != %d",
					$table,
					(int) $actor->household_parent_id,
					$actor_client_id
				) );
			} else {
				$rows = [];
			}

			foreach ( (array) $rows as $id ) {
				$ids[] = (int) $id;
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * The authorization primitive (spec §2.3). True iff the target IS the
	 * actor, or the target is in the set `manageable_client_ids()` resolves.
	 * Non-recursive — households are one level deep (decision §8.4). Every
	 * "book for member X" path MUST call this server-side before trusting a
	 * client-submitted target client_id. Intentionally ungated.
	 */
	public static function can_manage( int $actor_client_id, int $target_client_id ): bool {
		if ( $actor_client_id <= 0 || $target_client_id <= 0 ) {
			return false;
		}
		if ( $actor_client_id === $target_client_id ) {
			return true;
		}

		return in_array( $target_client_id, self::manageable_client_ids( $actor_client_id ), true );
	}

	/**
	 * True when this client is a designated household manager — a linked adult
	 * the payer (or the studio) has granted management of the household's
	 * dependents. Read-only; never provisions, never infers.
	 */
	public static function is_household_manager( int $client_id ): bool {
		if ( $client_id <= 0 ) {
			return false;
		}

		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT household_parent_id, household_manager FROM %i WHERE id = %d LIMIT 1",
			DbTables::clients(),
			$client_id
		) );

		// The flag only means anything on a household MEMBER. A stray 1 on a
		// payer (or on an unlinked client) is not management — it is leftover
		// data from an unlink, and reading it as a grant would resurrect
		// access the studio thought they had removed.
		return (bool) $row
			&& null !== $row->household_parent_id
			&& 1 === (int) $row->household_manager;
	}

	/**
	 * True when this client is a SUPPORTED ADULT — a linked adult who has
	 * agreed (or whose studio has recorded) that the household's caregiving
	 * adults may book and act for them (§12). Read-only; never provisions.
	 *
	 * The same "only means anything on a member" rule as
	 * `is_household_manager()`, and for the same reason: a stray 1 left on a
	 * row that has since been unlinked is not consent, it is residue.
	 *
	 * ⚠️ A dependent is never "supported" — they are a dependent, which is a
	 * stronger statement already. The flag is meaningful only where there is
	 * an account, and therefore a person, to have consented.
	 */
	public static function is_supported_adult( int $client_id ): bool {
		if ( $client_id <= 0 ) {
			return false;
		}

		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT user_id, household_parent_id, household_supported FROM %i WHERE id = %d LIMIT 1",
			DbTables::clients(),
			$client_id
		) );

		return (bool) $row
			&& null !== $row->household_parent_id
			&& null !== $row->user_id
			&& 1 === (int) $row->household_supported;
	}

	/**
	 * Whose money is this? Resolves the client id of the household PAYER for
	 * any client — themselves when they own the household (or belong to none),
	 * otherwise the adult their `household_parent_id` points at.
	 *
	 * 🔑 Deliberately distinct from `manageable_client_ids()`. Management is
	 * many-valued and widening; **billing stays single-valued**, which is what
	 * lets the payer edge keep driving Stripe customer resolution unchanged
	 * (`PackageService::resolve_billing_user_id()`). Any surface asking "may
	 * this person see or change what the family pays?" asks THIS, not
	 * `can_manage()`.
	 */
	public static function household_payer_client_id( int $client_id ): int {
		if ( $client_id <= 0 ) {
			return 0;
		}

		global $wpdb;

		$parent = $wpdb->get_var( $wpdb->prepare(
			"SELECT household_parent_id FROM %i WHERE id = %d LIMIT 1",
			DbTables::clients(),
			$client_id
		) );

		return null === $parent ? $client_id : (int) $parent;
	}

	/**
	 * Who BILLING messages about a client's membership go to (Rob,
	 * 2026-10-06, tuition billing; the explicit flag 1.238.0): the client
	 * themselves when they are in no household, otherwise by the member's
	 * "Billed separately" flag (`billed_separately_flag()`):
	 *
	 * 1. true (1)  → the member themselves;
	 * 2. false (0) → the household payer;
	 * 3. null (never set) → the 1.236.0 birthday rule: 18+ by
	 *    `date_of_birth` keeps their own; under 18 or no birthday goes to
	 *    the payer — a child WITH a login included.
	 *
	 * Used for the `payment.*` activity events
	 * (`ActivityEmitter::membership_member_id()`) and every billing email
	 * (`AutomationSender::resolve_billing_recipient()`).
	 *
	 * The flag is written only when staff (Clients → Household) or the payer
	 * (portal Household panel) save it; existing links and links made by any
	 * other path stay NULL, which is why step 3 reproduces 1.236.0 exactly.
	 *
	 * ⚠ **Messages.** Distinct from `billing_user_id()` (whose Stripe
	 * customer one-off purchases charge: their own login, else the payer's),
	 * `membership_payer_client_id()` (whose account a NEW membership bills —
	 * the same flag, its own default, 1.240.0) and `pays_for()`. A
	 * membership's mail asks `billing_contact_for_membership( $cp )`.
	 */
	public static function billing_contact_client_id( int $client_id ): int {
		$row = self::household_billing_row( $client_id );
		if ( null === $row ) {
			return max( 0, $client_id );
		}

		$flag = self::flag_from_row( $row );

		return self::bills_separately( $flag, (string) ( $row->date_of_birth ?? '' ) )
			? $client_id
			: (int) $row->household_parent_id;
	}

	/**
	 * 🔑 **THE one accessor for "Billed separately" (1.238.0).** The stored
	 * three-state flag for a household member: true = billed separately,
	 * false = the payer pays, null = never set (follow the default) — and null
	 * for anyone in no household, where the flag means nothing.
	 *
	 * Rule 190's mail resolver reads it here, and so must any later "whose
	 * account pays" resolver (docs/household-payer-billing-spec.md §3.3,
	 * `membership_payer_client_id()`), applying its own default to null —
	 * one column, one reader, never a second flag.
	 */
	public static function billed_separately_flag( int $client_id ): ?bool {
		$row = self::household_billing_row( $client_id );

		return null === $row ? null : self::flag_from_row( $row );
	}

	/**
	 * The one read of a client's household-billing columns, shared by
	 * `billing_contact_client_id()` and `billed_separately_flag()`. Null when
	 * the client is unknown or in no household.
	 */
	private static function household_billing_row( int $client_id ): ?object {
		if ( $client_id <= 0 ) {
			return null;
		}

		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare(
			'SELECT household_parent_id, date_of_birth, household_billed_separately FROM %i WHERE id = %d LIMIT 1',
			DbTables::clients(),
			$client_id
		) );

		return ( $row && ! empty( $row->household_parent_id ) ) ? $row : null;
	}

	/** NULL / '' → null (never set); otherwise 1 → true, 0 → false. */
	private static function flag_from_row( object $row ): ?bool {
		$raw = $row->household_billed_separately ?? null;

		return ( null === $raw || '' === $raw ) ? null : 1 === (int) $raw;
	}

	/**
	 * The mail decision behind `billing_contact_client_id()`, for a household
	 * member: does their billing mail stay with them? A stored flag wins;
	 * null (never set) falls back to `is_adult_by_birthday()`. Pure but for
	 * the clock; `$today` overrides it for tests.
	 *
	 * @param bool|int|string|null $flag The stored flag (null = never set).
	 */
	public static function bills_separately( $flag, string $date_of_birth, ?string $today = null ): bool {
		if ( null !== $flag && '' !== $flag ) {
			return (bool) (int) $flag;
		}

		return self::is_adult_by_birthday( $date_of_birth, $today );
	}

	/**
	 * The two "Billed separately" keys a roster row carries (1.238.0):
	 * `billed_separately` — the effective answer, with the birthday fallback
	 * applied when the flag was never set (what `billing_contact_client_id()`
	 * decides) — and `billed_separately_set`, whether the flag is stored.
	 *
	 * @param object $row A gg_clients row with `date_of_birth` and `household_billed_separately`.
	 * @return array{billed_separately: bool, billed_separately_set: bool}
	 */
	private static function billing_flags( object $row ): array {
		$flag = self::flag_from_row( $row );

		return [
			'billed_separately'     => self::bills_separately( $flag, null === $row->date_of_birth ? '' : (string) $row->date_of_birth ),
			'billed_separately_set' => null !== $flag,
		];
	}

	/**
	 * Whether a stored birthday (Y-m-d) makes someone 18 or over today, in
	 * site time. False for an empty or unreadable value. Pure but for the
	 * clock; `$today` overrides it for tests.
	 */
	public static function is_adult_by_birthday( string $date_of_birth, ?string $today = null ): bool {
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date_of_birth ) || '0000-00-00' === $date_of_birth ) {
			return false;
		}

		$today = $today ?? ( function_exists( 'wp_date' ) ? wp_date( 'Y-m-d' ) : gmdate( 'Y-m-d' ) );
		$adult = ( new \DateTimeImmutable( $date_of_birth ) )->modify( '+18 years' )->format( 'Y-m-d' );

		return $today >= $adult;
	}

	/**
	 * Whether a stored birthday says someone is UNDER 18 today. Not the
	 * negation of `is_adult_by_birthday()`: an empty or unreadable birthday
	 * is neither — it proves nothing, so this answers false (1.240.0).
	 */
	public static function is_minor_by_birthday( string $date_of_birth, ?string $today = null ): bool {
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date_of_birth ) || '0000-00-00' === $date_of_birth ) {
			return false;
		}

		return ! self::is_adult_by_birthday( $date_of_birth, $today );
	}

	/**
	 * Does the actor pay for this subject? The gate for every money-bearing
	 * detail in the portal — the agreed sliding-scale amount, "Change your
	 * rate", the billing-cadence control, cancelling a membership.
	 *
	 * ⚠️ A manager is NOT a payer. Rob's call, 2026-08-16: a grandmother who
	 * can book for a child has no business reading the rate that child's
	 * mother agreed to — on this studio those are hardship numbers, several of
	 * them below the published floor, and the whole promise of the sliding
	 * scale is that a family never has to explain theirs.
	 *
	 * 🔑 **This is deliberately NOT "is the actor the household owner?"** That
	 * blunter question gets a LINKED ADULT wrong: they sit inside someone
	 * else's household but hold their own login, so their own membership bills
	 * to them — and an owner-only check would lock them out of their own rate,
	 * a regression on shipped behaviour. The right question mirrors
	 * `PackageService::resolve_billing_user_id()`: whose Stripe customer does
	 * this subject's money actually resolve to? That logic is re-stated here
	 * rather than called because `ClientService` is free-build code and
	 * `PackageService` is stripped from it.
	 *
	 * Both `$actor_client_id === $subject_client_id` and a genuinely unowned
	 * subject resolve to true — you always pay for yourself.
	 */
	public static function pays_for( int $actor_client_id, int $subject_client_id ): bool {
		if ( $actor_client_id <= 0 || $subject_client_id <= 0 ) {
			return false;
		}
		if ( $actor_client_id === $subject_client_id ) {
			return true;
		}

		global $wpdb;

		$table = DbTables::clients();

		$actor_user_id = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT user_id FROM %i WHERE id = %d LIMIT 1",
			$table,
			$actor_client_id
		) );

		// An actor with no WP user cannot be signed in, so nothing can be
		// authorised as them. Fail closed rather than matching NULL to NULL.
		if ( $actor_user_id <= 0 ) {
			return false;
		}

		$subject = $wpdb->get_row( $wpdb->prepare(
			"SELECT user_id, household_parent_id FROM %i WHERE id = %d LIMIT 1",
			$table,
			$subject_client_id
		) );

		if ( ! $subject ) {
			return false;
		}

		// A subject with its own login bills to itself — so only that person
		// pays for it, guardian or not.
		if ( ! empty( $subject->user_id ) ) {
			return (int) $subject->user_id === $actor_user_id;
		}

		// Login-less dependent: billed to whoever owns the household.
		if ( empty( $subject->household_parent_id ) ) {
			return false;
		}

		$payer_user_id = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT user_id FROM %i WHERE id = %d LIMIT 1",
			$table,
			(int) $subject->household_parent_id
		) );

		return $payer_user_id > 0 && $payer_user_id === $actor_user_id;
	}

	// -----------------------------------------------------------------------
	// Who pays for a MEMBERSHIP (docs/household-payer-billing-spec.md §3,
	// step 1, 1.239.0). One answer per membership row, read from the row's
	// `payer_client_id`, so every billing surface asks the same question.
	// -----------------------------------------------------------------------

	/**
	 * The site option "Bill children with their own login to the household
	 * payer" (spec §3.2, step 2, 1.240.0): `payments.bill_household_children_to_payer`,
	 * ON unless the studio turns it off under Settings → Payments.
	 */
	public const SETTING_BILL_CHILDREN_TO_PAYER = 'payments.bill_household_children_to_payer';

	/** Whether the option above is on (the default). */
	public static function bills_household_children_to_payer(): bool {
		return '0' !== (string) SettingsManager::get( self::SETTING_BILL_CHILDREN_TO_PAYER, '1' );
	}

	/**
	 * THE "who pays for a new membership" decision (spec §3.3), pure. One
	 * table, read by `membership_payer_client_id()` and by the `--list`
	 * audit's "would move" column, so the two can never disagree.
	 *
	 * | in a household | login | Billed separately | 18+ by birthday | answer |
	 * |---|---|---|---|---|
	 * | no  | —   | —    | —   | member |
	 * | yes | no  | any  | any | payer  |
	 * | yes | yes | 1    | any | member |
	 * | yes | yes | 0    | any | payer  |
	 * | yes | yes | NULL | yes | member |
	 * | yes | yes | NULL | no / no birthday | payer if the option is on, else member |
	 *
	 * @return string 'member' or 'payer'.
	 */
	public static function membership_payer_decision( bool $in_household, bool $has_login, ?bool $billed_separately, bool $adult_by_birthday, bool $option_on ): string {
		if ( ! $in_household ) {
			return 'member';
		}
		if ( ! $has_login ) {
			return 'payer';
		}
		if ( null !== $billed_separately ) {
			return $billed_separately ? 'member' : 'payer';
		}
		if ( $adult_by_birthday ) {
			return 'member';
		}

		return $option_on ? 'payer' : 'member';
	}

	/**
	 * Whose account would pay if this person started a membership today —
	 * the `gg_clients.id` behind the Stripe customer `purchase_membership()`
	 * bills (spec §3.3, step 2). `membership_payer_decision()` decides; the
	 * member's "Billed separately" flag is read through
	 * `billed_separately_flag()` (one column, one reader).
	 *
	 * ⚠ **Who is at the keyboard still decides whether this applies** (spec
	 * §4.1, Q6): a member checking out for themselves pays for themselves,
	 * whatever this says. Callers that know the member is the buyer pass
	 * the member to `purchase_membership()` explicitly.
	 *
	 * Not the fallback for a row with no recorded payer — that is
	 * `legacy_membership_payer_client_id()`, so turning the option on (or
	 * changing a flag) never changes the answer for an existing membership.
	 */
	public static function membership_payer_client_id( int $member_client_id ): int {
		if ( $member_client_id <= 0 ) {
			return 0;
		}

		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare(
			'SELECT user_id, household_parent_id, date_of_birth, household_billed_separately FROM %i WHERE id = %d LIMIT 1',
			DbTables::clients(),
			$member_client_id
		) );

		if ( ! $row ) {
			return 0;
		}

		$in_household = ! empty( $row->household_parent_id );

		$decision = self::membership_payer_decision(
			$in_household,
			! empty( $row->user_id ),
			$in_household ? self::flag_from_row( $row ) : null,
			self::is_adult_by_birthday( (string) ( $row->date_of_birth ?? '' ) ),
			self::bills_household_children_to_payer()
		);

		return 'payer' === $decision ? (int) $row->household_parent_id : $member_client_id;
	}

	/**
	 * The step-1 answer (1.239.0), kept for rows with no recorded payer:
	 * whoever `billing_user_id()` bills — the member when they have a login,
	 * else their household payer, else the member. The rule every
	 * membership sold before 1.240.0 was billed by, so a NULL row answers
	 * exactly as it always did.
	 */
	public static function legacy_membership_payer_client_id( int $member_client_id ): int {
		if ( $member_client_id <= 0 ) {
			return 0;
		}

		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare(
			'SELECT user_id, household_parent_id FROM %i WHERE id = %d LIMIT 1',
			DbTables::clients(),
			$member_client_id
		) );

		if ( ! $row ) {
			return 0;
		}

		if ( empty( $row->user_id ) && ! empty( $row->household_parent_id ) ) {
			return (int) $row->household_parent_id;
		}

		return $member_client_id;
	}

	/**
	 * Whose account pays for a membership started at CHECKOUT (spec §4.1,
	 * 1.240.0) — the keyboard rule. Buying for yourself, you pay (Q6), even
	 * a child the site would otherwise bill to their household payer: no
	 * charge lands on an account whose owner is not there to agree to it.
	 * Buying for someone else in your household, the resolver decides.
	 *
	 * 🔑 **A co-parent pays for what they start (1.240.1, Booking rule 192).**
	 * When the resolver names the household payer but the buyer is a
	 * household MANAGER acting for a member they manage, the manager pays,
	 * from their own Stripe customer. Before 1.240.1 the manager's card went
	 * onto the household payer's customer, untagged, as that customer's
	 * default — one person's card on another person's customer, which rule
	 * 192 forbids, and a charge on the account of someone who was not there
	 * to agree to it (spec §4.1). The membership still belongs to the
	 * member (rule 41); only who pays changes.
	 */
	public static function checkout_membership_payer( int $buyer_client_id, int $subject_client_id ): int {
		if ( $subject_client_id <= 0 || $subject_client_id === $buyer_client_id ) {
			return $buyer_client_id;
		}

		$resolved = self::membership_payer_client_id( $subject_client_id );

		if ( $resolved > 0
			&& $resolved !== $buyer_client_id
			&& $resolved !== $subject_client_id
			&& self::is_coparent_of( $buyer_client_id, $subject_client_id )
		) {
			return $buyer_client_id;
		}

		return $resolved;
	}

	/**
	 * Is `$manager_client_id` a co-parent of `$member_client_id` — a
	 * designated household manager (Co-Parent Flow, 1.121.0) of the member's
	 * household who may act for them (`can_manage()`)? Never true of the
	 * household payer or of the member themselves.
	 */
	public static function is_coparent_of( int $manager_client_id, int $member_client_id ): bool {
		if ( $manager_client_id <= 0 || $member_client_id <= 0 || $manager_client_id === $member_client_id ) {
			return false;
		}

		return self::is_household_manager( $manager_client_id )
			&& self::can_manage( $manager_client_id, $member_client_id );
	}

	/**
	 * May `$payer_client_id` be recorded as the payer of a membership held by
	 * `$member_client_id`? The member themselves, their household payer
	 * (spec §4.1), or — from 1.240.1 — a co-parent who manages them and is
	 * paying for it from their own account (`is_coparent_of()`). The guard
	 * `purchase_membership()` applies to an explicit payer, so no caller can
	 * bill a third person's customer.
	 */
	public static function may_pay_for_membership( int $payer_client_id, int $member_client_id ): bool {
		if ( $payer_client_id <= 0 || $member_client_id <= 0 ) {
			return false;
		}

		return $payer_client_id === $member_client_id
			|| $payer_client_id === self::household_payer_client_id( $member_client_id )
			|| self::is_coparent_of( $payer_client_id, $member_client_id );
	}

	/**
	 * Who pays for THIS membership: the row's recorded `payer_client_id`
	 * (whose Stripe customer the subscription is on — backfilled 1.239.0,
	 * written at signup), else `legacy_membership_payer_client_id()`.
	 *
	 * 🔑 Ask this, never the household or the login. A dependent who later
	 * got a login of their own still has their membership on the parent's
	 * customer (spec §2.3); the row says so, the login does not.
	 *
	 * @param object $cp A gg_client_packages row (at least `client_id`;
	 *                   `payer_client_id` when selected).
	 */
	public static function membership_payer_of( object $cp ): int {
		$recorded = (int) ( $cp->payer_client_id ?? 0 );

		return $recorded > 0 ? $recorded : self::legacy_membership_payer_client_id( (int) ( $cp->client_id ?? 0 ) );
	}

	/**
	 * Does the actor pay for this membership? The gate for every money
	 * control on a membership — its price and rate, Change how you pay,
	 * Change your rate, Pay ahead / Pay now (spec §3.4). Replaces
	 * `pays_for( actor, member )` for memberships; `pays_for()` stays for
	 * every other kind of money.
	 *
	 * Same answers as `pays_for()` for every membership whose subscription is
	 * on the customer the member's login would give it. The one difference
	 * is the graduated dependent: the parent whose customer is charged now
	 * passes, and the member, who is not charged, does not.
	 *
	 * A household manager is not the payer of the household's memberships
	 * (Co-Parent Flow, Rob 2026-08-16), so is not let through — except for a
	 * membership they started and pay for from their own account (1.240.1,
	 * rule 192), whose row records them as its payer.
	 */
	public static function pays_for_membership( int $actor_client_id, object $cp ): bool {
		return $actor_client_id > 0 && self::membership_payer_of( $cp ) === $actor_client_id;
	}

	/**
	 * Who BILLING messages about this membership go to (rule 190, spec §3.5)
	 * — the membership-row form of `billing_contact_client_id()`.
	 *
	 * Step 1 keeps rule 190's answer exactly: when the payer is the member
	 * or the member's household payer, the member's
	 * `billing_contact_client_id()` decides (Billed separately flag, else the
	 * birthday rule). A payer outside the household — reachable only through
	 * the later re-home steps (spec §8.2–8.3) — gets the mail: whoever pays
	 * gets the bill.
	 */
	public static function billing_contact_for_membership( object $cp ): int {
		$member = (int) ( $cp->client_id ?? 0 );
		if ( $member <= 0 ) {
			return 0;
		}

		$payer = self::membership_payer_of( $cp );

		if ( $payer <= 0 || $payer === $member || $payer === self::household_payer_client_id( $member ) ) {
			return self::billing_contact_client_id( $member );
		}

		return $payer;
	}

	/**
	 * The adults responsible for this household — the payer plus every
	 * designated manager (Co-Parent Flow, 1.121.0). Takes any client in the
	 * household (payer, manager, or dependent) and answers the same way.
	 *
	 * 🔑 **NAMES ONLY, deliberately.** Rob's call, 2026-08-17: co-parents
	 * should be able to see *who else* looks after these children, and nothing
	 * further. Without it a manager cannot tell whether another adult already
	 * signed a waiver or booked Tuesday, and would have to ask the studio —
	 * which is the coordination the feature exists to remove. But an adult
	 * still gains no visibility into another adult's bookings, documents,
	 * paperwork or money, so this stays a roster of first-class names and
	 * carries **no email, no contact details and no per-person link**. Do not
	 * grow it into a directory; if a caller needs more than a name, the answer
	 * is almost certainly no.
	 *
	 * `is_you` is resolved against the caller so a UI can mark the viewer
	 * without a second lookup, matching `render_member_badge()`'s posture.
	 *
	 * @return array<int, array{client_id:int, name:string, is_payer:bool, is_you:bool}>
	 */
	public static function household_caregivers( int $client_id, int $viewer_client_id = 0 ): array {
		if ( $client_id <= 0 ) {
			return [];
		}

		$payer_id = self::household_payer_client_id( $client_id );
		if ( $payer_id <= 0 ) {
			return [];
		}

		global $wpdb;

		$table = DbTables::clients();

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, name, household_parent_id, household_manager
			   FROM %i
			  WHERE id = %d
			     OR ( household_parent_id = %d AND household_manager = 1 AND user_id IS NOT NULL )
			  ORDER BY ( id = %d ) DESC, name ASC, id ASC",
			$table,
			$payer_id,
			$payer_id,
			$payer_id
		) );

		if ( ! is_array( $rows ) ) {
			return [];
		}

		return array_map(
			static function ( $row ) use ( $payer_id, $viewer_client_id ): array {
				$id = (int) $row->id;

				return [
					'client_id' => $id,
					'name'      => (string) $row->name,
					'is_payer'  => $id === $payer_id,
					'is_you'    => $viewer_client_id > 0 && $id === $viewer_client_id,
				];
			},
			$rows
		);
	}

	/**
	 * The OTHER adults who should be copied on a notification about this
	 * client — the household payer plus every designated manager, minus
	 * whoever is already the primary recipient (Co-Parent Flow, 1.121.0).
	 *
	 * 🔑 Why both directions, not just "copy the manager who clicked". Rob's
	 * call was that a manager-made booking must reach the manager (who acted)
	 * AND the payer (whose account carries it). Booking rows do not record who
	 * clicked, so rather than add an actor column to satisfy a Cc line, the
	 * rule is stated symmetrically: **every adult entitled to act for this
	 * child hears about anything that happens to them.** That covers the case
	 * Rob named, and the mirror of it — a payer books, and the grandmother who
	 * may be doing the school run finds out — which is the same need read from
	 * the other side.
	 *
	 * ⚠️ Deliberately NOT sent to a dependent's own address even when one
	 * exists: `deliverable_email()` already resolves the primary recipient, and
	 * this list is specifically the adults standing behind them.
	 *
	 * Returns [] for a self-owned client with no household — the common case on
	 * every non-family site, so this costs one indexed lookup and nothing else.
	 *
	 * @return string[] Unique, valid addresses.
	 */
	public static function household_copy_recipients( int $subject_client_id, string $primary_email = '' ): array {
		if ( $subject_client_id <= 0 ) {
			return [];
		}

		$payer_id = self::household_payer_client_id( $subject_client_id );

		// Self-owned and not in anybody's household — nobody else to tell.
		if ( $payer_id === $subject_client_id ) {
			return [];
		}

		global $wpdb;

		$table = DbTables::clients();

		// The payer, plus every managing adult in the same household. A manager
		// is only ever a household member with a login, so the roster query is
		// the whole answer.
		$candidate_ids = [ $payer_id ];

		$manager_ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT id FROM %i
			  WHERE household_parent_id = %d
			    AND household_manager = 1
			    AND user_id IS NOT NULL
			    AND id != %d",
			$table,
			$payer_id,
			$subject_client_id
		) );

		foreach ( (array) $manager_ids as $id ) {
			$candidate_ids[] = (int) $id;
		}

		$primary = strtolower( trim( $primary_email ) );
		$emails  = [];

		foreach ( array_unique( $candidate_ids ) as $candidate_id ) {
			if ( $candidate_id === $subject_client_id ) {
				continue;
			}

			$email = self::deliverable_email( (int) $candidate_id );
			if ( '' === $email || strtolower( $email ) === $primary ) {
				continue;
			}

			$emails[ strtolower( $email ) ] = $email;
		}

		return array_values( $emails );
	}

	/**
	 * Returns the household roster — every client whose household_parent_id is
	 * this payer. Lightweight rows; the caller does its own capability check.
	 * Dependents (login-less members) have `user_id === null` /
	 * `is_dependent === true`. Intentionally ungated (read seam).
	 *
	 * `is_manager` is true only for a linked ADULT the payer has granted
	 * management of the household's dependents (Co-Parent Flow, §11). It is
	 * always false for a dependent — a login-less row cannot manage anybody.
	 *
	 * `billed_separately` is the effective "Billed separately" answer (1.238.0)
	 * — the stored flag, or the birthday rule when it was never set
	 * (`billed_separately_set` false).
	 *
	 * @return array<int, array{client_id:int, user_id:?int, name:string, email:string, date_of_birth:string, is_dependent:bool, is_manager:bool, is_supported:bool, billed_separately:bool, billed_separately_set:bool}>
	 */
	public static function household_members( int $parent_client_id ): array {
		if ( $parent_client_id <= 0 ) {
			return [];
		}

		global $wpdb;

		// Guest attendees (Me + Guests, source='guest_attendee') share the
		// household_parent_id linkage for can_manage()/email fallback but are
		// NOT household members — keep them out of the family picker.
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, user_id, name, email, date_of_birth, household_manager, household_supported, household_billed_separately FROM %i WHERE household_parent_id = %d
			   AND ( source IS NULL OR source != 'guest_attendee' )
			 ORDER BY name ASC, id ASC",
			DbTables::clients(),
			$parent_client_id
		) );

		if ( ! is_array( $rows ) ) {
			return [];
		}

		return array_map(
			static function ( $row ): array {
				$is_dependent = null === $row->user_id;
				$dob          = null === $row->date_of_birth ? '' : (string) $row->date_of_birth;
				$flag         = self::flag_from_row( $row );

				return [
					'client_id'      => (int) $row->id,
					'user_id'        => $is_dependent ? null : (int) $row->user_id,
					'name'           => (string) $row->name,
					'email'          => (string) $row->email,
					'date_of_birth'  => $dob,
					'is_dependent'   => $is_dependent,
					'is_manager'     => ! $is_dependent && 1 === (int) $row->household_manager,
					'is_supported'   => ! $is_dependent && 1 === (int) $row->household_supported,
					// The same rule as household_members_needing_birthday()
					// (1.240.0): a login, no birthday, not a manager or
					// supported adult, not Billed separately.
					'needs_birthday' => ! $is_dependent
						&& ( '' === $dob || '0000-00-00' === $dob )
						&& 1 !== (int) $row->household_manager
						&& 1 !== (int) $row->household_supported
						&& true !== $flag,
				] + self::billing_flags( $row );
			},
			$rows
		);
	}

	/**
	 * 🔑 **THE ONE READER EVERY "who is this for?" PICKER MUST ASK.** Returns
	 * the roster rows for exactly the people this actor may book for — the
	 * `manageable_client_ids()` set, minus the actor themselves.
	 *
	 * 🚨 **Why this exists (1.168.0).** The booking and appointment selectors
	 * were built on `household_members()`, which lists the payer's household
	 * by column. That is the right question for household ADMINISTRATION and
	 * the wrong one for an offer to act, and the two answers had diverged in
	 * three separate ways at once:
	 *
	 * 1. A payer was offered every LINKED ADULT in their household, and the
	 *    server then returned 403 "You don't have permission to book for that
	 *    person" — the picker naming someone the gate had excluded since
	 *    1.121.0. Reported by a real customer trying to book for their adult
	 *    daughter, who could see her in the list and could not book her.
	 * 2. A MANAGER got no picker at all. `household_members(manager)` is
	 *    always `[]` — a manager is a member, not a payer — so the one adult
	 *    the Co-Parent Flow exists to empower could pass every server-side
	 *    gate for a child and still have nowhere to say who they were booking.
	 * 3. Supported adults (§12) had nowhere to appear.
	 *
	 * All three are the same mistake, and it is the rule-1.77.0 blind spot the
	 * resolver's own docblock warns about, arriving from the UI side instead
	 * of the query side. There is now exactly one answer and both the gate and
	 * the picker read it.
	 *
	 * ⚠️ The picker may be a strict SUBSET of the gate, never a superset.
	 * Guest attendees (Me + Guests rows) are manageable by their payer but are
	 * deliberately kept out of the family picker — they are a booking artifact,
	 * not a household member, and `household_members()` has always excluded
	 * them. Offering less than the gate allows is a product choice; offering
	 * more is the bug above.
	 *
	 * Intentionally ungated, exactly like the resolver it wraps.
	 *
	 * @return array<int, array{client_id:int, user_id:?int, name:string, email:string, date_of_birth:string, is_dependent:bool, is_manager:bool, is_supported:bool}>
	 */
	public static function bookable_members( int $actor_client_id ): array {
		if ( $actor_client_id <= 0 ) {
			return [];
		}

		$ids = array_values( array_filter(
			self::manageable_client_ids( $actor_client_id ),
			static fn( int $id ): bool => $id !== $actor_client_id
		) );

		if ( empty( $ids ) ) {
			return [];
		}

		global $wpdb;

		// 🚨 %d holes, values on the args array — see MembershipRequest for why
		// the placeholder list is CONCATENATED into the query rather than
		// interpolated from a variable. The wp.org SQL gate accepts only the
		// former, and runs --ignore-annotations so it cannot be told otherwise.
		$safe_ids = array_map( 'absint', array_values( $ids ) );

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, user_id, name, email, date_of_birth, household_manager, household_supported
			   FROM %i
			  WHERE id IN ( " . implode( ',', array_fill( 0, count( $safe_ids ), '%d' ) ) . " )
			    AND ( source IS NULL OR source != 'guest_attendee' )
			  ORDER BY name ASC, id ASC",
			array_merge( [ DbTables::clients() ], $safe_ids )
		) );

		if ( ! is_array( $rows ) ) {
			return [];
		}

		return array_map(
			static function ( $row ): array {
				$is_dependent = null === $row->user_id;

				return [
					'client_id'     => (int) $row->id,
					'user_id'       => $is_dependent ? null : (int) $row->user_id,
					'name'          => (string) $row->name,
					'email'         => (string) $row->email,
					'date_of_birth' => null === $row->date_of_birth ? '' : (string) $row->date_of_birth,
					'is_dependent'  => $is_dependent,
					'is_manager'    => ! $is_dependent && 1 === (int) $row->household_manager,
					'is_supported'  => ! $is_dependent && 1 === (int) $row->household_supported,
				];
			},
			$rows
		);
	}

	/**
	 * Resolves the payer of a household member, or 0 when the client is
	 * self-owned (not a member). Used by admin/dashboard surfaces to render
	 * "Managed by → {payer}". Intentionally ungated (read seam).
	 */
	public static function household_parent_of( int $client_id ): int {
		if ( $client_id <= 0 ) {
			return 0;
		}

		global $wpdb;

		$parent = $wpdb->get_var( $wpdb->prepare(
			"SELECT household_parent_id FROM %i WHERE id = %d LIMIT 1",
			DbTables::clients(),
			$client_id
		) );

		return null === $parent ? 0 : (int) $parent;
	}

	/**
	 * Returns a client's display name (gg_clients.name), or '' when unknown.
	 * Intentionally ungated (read seam) — used by the Phase 2 funding picker to
	 * label "{member}'s balance" / "use on {member}". First name only would be
	 * friendlier but the column stores the full name; callers shorten if needed.
	 *
	 * @param int $client_id gg_clients.id.
	 * @return string
	 */
	public static function display_name( int $client_id ): string {
		if ( $client_id <= 0 ) {
			return '';
		}

		global $wpdb;

		$name = $wpdb->get_var( $wpdb->prepare(
			"SELECT name FROM %i WHERE id = %d LIMIT 1",
			DbTables::clients(),
			$client_id
		) );

		return null === $name ? '' : (string) $name;
	}

	/**
	 * Finds an EXISTING client by email. Read-only — never creates.
	 *
	 * The deliberate counterpart to `get_or_create_by_email()` (rule 34), for
	 * callers that must not bring an account into being as a side effect:
	 * account creation fires `gather_grove_client_created_for` and WordPress's
	 * own password-setup mail, so a lookup that quietly provisions would email
	 * a real person. Staff-facing screens that act on someone already known to
	 * the studio should use this and report "not found" rather than inventing
	 * them.
	 *
	 * Matches on the stored `gg_clients.email` or the linked WP user's email,
	 * case-insensitively, preferring a row that still has a live user.
	 *
	 * @return int gg_clients.id, or 0 when no such client exists.
	 */
	/** Transient prefix marking an account a guest checkout created (#310). */
	private const CHECKOUT_CREATED_PREFIX = 'gather_grove_checkout_created_';

	/** How long a checkout-created account can be resumed — the sign-token window. */
	private const CHECKOUT_RESUME_TTL = HOUR_IN_SECONDS;

	/**
	 * Record that a guest checkout on a "log in if the email has an account"
	 * rail (purchase-and-book, enrollment, the appointment bundle) just CREATED
	 * this client's account from the typed email (#310).
	 *
	 * Those rails create the account before their waiver gate — the gate needs
	 * a client row to check signatures and to mint the 403's sign token — so
	 * the post-sign replay finds an account for the email and used to answer
	 * "please log in". The mark lets {@see self::resumable_checkout_client()}
	 * recognise that account as this checkout's own.
	 */
	public static function mark_checkout_created( int $client_id ): void {
		if ( $client_id > 0 ) {
			set_transient( self::CHECKOUT_CREATED_PREFIX . $client_id, 1, self::CHECKOUT_RESUME_TTL );
		}
	}

	/**
	 * The client a guest checkout may RESUME with an email that already has an
	 * account, or 0 — in which case the rail answers "please log in" (audit B6).
	 *
	 * 🚨 A typed email is never enough (#310). All of these must hold:
	 *   1. the request echoes the sign token the waiver gate minted in THIS
	 *      checkout's 403 (a random, server-side, 1h handle returned only to
	 *      that browser) and it resolves to a client;
	 *   2. that client's account was created by a guest checkout on one of
	 *      these rails within the last hour ({@see self::mark_checkout_created()});
	 *   3. its WordPress email is the typed email (case-insensitive);
	 *   4. the account was registered within the hour and has never been
	 *      logged into (no session tokens) — once its owner claims it, it is a
	 *      real account and must log in.
	 * A member's (or any pre-existing) account fails 2 and 4, so knowing an
	 * address still buys nothing.
	 */
	public static function resumable_checkout_client( string $email, string $sign_token ): int {
		$email     = strtolower( trim( sanitize_email( $email ) ) );
		$client_id = WaiverService::resolve_sign_token( sanitize_text_field( $sign_token ) );
		if ( '' === $email || $client_id <= 0 ) {
			return 0;
		}

		if ( ! get_transient( self::CHECKOUT_CREATED_PREFIX . $client_id ) ) {
			return 0;
		}

		global $wpdb;
		$user_id = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT user_id FROM %i WHERE id = %d', DbTables::clients(), $client_id )
		);
		$user    = $user_id > 0 ? get_userdata( $user_id ) : false;
		if ( ! $user || strtolower( trim( (string) $user->user_email ) ) !== $email ) {
			return 0;
		}

		$registered = strtotime( (string) $user->user_registered . ' UTC' );
		if ( false === $registered || $registered < time() - self::CHECKOUT_RESUME_TTL ) {
			return 0;
		}

		$sessions = get_user_meta( $user_id, 'session_tokens', true );
		if ( is_array( $sessions ) && [] !== $sessions ) {
			return 0;
		}

		return $client_id;
	}

	/**
	 * The WP user a client is billed through: their own login, or — for a
	 * login-less dependent — the household parent's. 0 when neither exists.
	 * Lives here (not PackageService) so the free build keeps it (1.227.0).
	 */
	public static function billing_user_id( int $client_id ): int {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT user_id, household_parent_id
				 FROM %i
				 WHERE id = %d",
				DbTables::clients(),
				$client_id
			)
		);

		if ( ! $row ) {
			return 0;
		}

		if ( ! empty( $row->user_id ) ) {
			return (int) $row->user_id;
		}

		// Login-less dependent: bill the household parent that owns the account.
		if ( ! empty( $row->household_parent_id ) ) {
			$parent_user_id = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT user_id FROM %i WHERE id = %d",
					DbTables::clients(),
					(int) $row->household_parent_id
				)
			);

			return (int) $parent_user_id;
		}

		return 0;
	}

	/**
	 * Read-only counterpart to `get_or_create()`.
	 *
	 * `get_or_create()` is the only sanctioned way to CREATE a client row
	 * (rule 34), which makes it the wrong tool for a question that is merely
	 * "does this logged-in user have one?". Authorisation checks in particular
	 * must not provision: a read path that writes would create a client row
	 * for every visitor who so much as probes a download URL.
	 *
	 * @return int gg_clients.id, or 0 when the user has no client row.
	 */
	public static function find_by_user_id( int $user_id ): int {
		if ( $user_id <= 0 ) {
			return 0;
		}

		global $wpdb;

		$clients = DbTables::clients();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE user_id = %d ORDER BY id ASC LIMIT 1",
				$clients,
				$user_id
			)
		);
	}

	public static function find_by_email( string $email ): int {
		$email = strtolower( trim( $email ) );

		if ( '' === $email || ! is_email( $email ) ) {
			return 0;
		}

		global $wpdb;

		$clients = DbTables::clients();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$client_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT c.id
				 FROM %i c
				 LEFT JOIN {$wpdb->users} u ON u.ID = c.user_id
				 WHERE LOWER(c.email) = %s OR LOWER(u.user_email) = %s
				 ORDER BY ( c.user_id IS NULL ) ASC, c.id ASC
				 LIMIT 1",
				$clients,
				$email,
				$email
			)
		);

		return $client_id > 0 ? $client_id : 0;
	}

	/**
	 * Resolves a deliverable email for a client, walking the household link when
	 * the client has none of their own. Family Accounts (spec §5): a login-less
	 * dependent (`user_id = NULL`) has no inbox, so confirmations/reminders for
	 * their bookings route to the PAYER's email. A linked adult (own login) keeps
	 * their own email. Returns '' when nothing deliverable exists.
	 *
	 * Resolution order: the client's own WP-user email → their stored gg_clients
	 * email → the household payer's WP-user email → the payer's stored email.
	 * Intentionally ungated (delivery is not a management action).
	 *
	 * @param int $client_id gg_clients.id.
	 * @return string A valid email, or '' when none can be resolved.
	 */
	public static function deliverable_email( int $client_id ): string {
		if ( $client_id <= 0 ) {
			return '';
		}

		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT user_id, email, household_parent_id FROM %i WHERE id = %d LIMIT 1",
			DbTables::clients(),
			$client_id
		) );

		if ( null === $row ) {
			return '';
		}

		// The member's own email (WP user first, then the stored gg_clients copy).
		if ( ! empty( $row->user_id ) ) {
			$user = get_userdata( (int) $row->user_id );
			if ( $user && is_email( $user->user_email ) ) {
				return $user->user_email;
			}
		}
		if ( ! empty( $row->email ) && is_email( (string) $row->email ) ) {
			return (string) $row->email;
		}

		// Login-less dependent with no email of their own — walk to the payer.
		$parent_id = null === $row->household_parent_id ? 0 : (int) $row->household_parent_id;
		if ( $parent_id > 0 && $parent_id !== $client_id ) {
			$parent = $wpdb->get_row( $wpdb->prepare(
				"SELECT user_id, email FROM %i WHERE id = %d LIMIT 1",
				DbTables::clients(),
				$parent_id
			) );
			if ( null !== $parent ) {
				if ( ! empty( $parent->user_id ) ) {
					$puser = get_userdata( (int) $parent->user_id );
					if ( $puser && is_email( $puser->user_email ) ) {
						return $puser->user_email;
					}
				}
				if ( ! empty( $parent->email ) && is_email( (string) $parent->email ) ) {
					return (string) $parent->email;
				}
			}
		}

		return '';
	}

	/**
	 * Creates a managed dependent — a login-less household member (a child, a
	 * resident, anyone the payer books for who has no email/account). Inserts a
	 * gg_clients row with `user_id = NULL`, `household_parent_id = $parent`,
	 * `source = 'household'`. Booking/attendance/waiver history attaches to the
	 * dependent's own client_id (rule 35), so per-member history stays separate.
	 *
	 * double-submit returns the existing member rather than creating a twin.
	 *
	 * @param int    $parent_client_id The payer's gg_clients.id.
	 * @param string $name             The dependent's display name.
	 * @param array  $profile          Optional: {date_of_birth:'Y-m-d', phone:string,
	 *                                 billed_separately:?bool}. "Billed
	 *                                 separately" (1.238.0) is stored only when
	 *                                 given; absent/null leaves it never set.
	 *
	 * @return int|\WP_Error New (or existing) dependent client_id, or WP_Error
	 *                       (`gg_feature_gated` 403 when gated; validation codes
	 *                       otherwise).
	 */
	public static function create_dependent( int $parent_client_id, string $name, array $profile = [] ) {
		$gated = self::household_gate_error();
		if ( $gated instanceof \WP_Error ) {
			return $gated;
		}

		global $wpdb;

		$name = trim( $name );
		if ( $parent_client_id <= 0 || '' === $name ) {
			return new \WP_Error(
				'gg_invalid_dependent',
				__( 'A household member needs a name and a valid payer.', 'gather-grove-booking' ),
				[ 'status' => 400 ]
			);
		}

		$parent = self::fetch_household_row( $parent_client_id );
		if ( null === $parent ) {
			return new \WP_Error(
				'gg_invalid_payer',
				__( 'The household payer could not be found.', 'gather-grove-booking' ),
				[ 'status' => 404 ]
			);
		}
		// One level deep (§8.4) — a member cannot itself own members.
		if ( null !== $parent->household_parent_id ) {
			return new \WP_Error(
				'gg_household_nesting',
				__( 'A household member cannot manage their own members.', 'gather-grove-booking' ),
				[ 'status' => 409 ]
			);
		}

		// Idempotency — survive double-submits.
		$existing = self::existing_dependent_id( $parent_client_id, $name );
		if ( $existing > 0 ) {
			return $existing;
		}

		// user_id is intentionally omitted — the column is nullable and has no
		// default, so the row lands with user_id = NULL (a login-less dependent).
		$data = [
			'uuid'                => Uuid::generate(),
			'name'                => $name,
			'household_parent_id' => $parent_client_id,
			'is_guest'            => 0,
			'source'              => 'household',
			'created_at'          => current_time( 'mysql', true ),
		];
		$formats = [ '%s', '%s', '%d', '%d', '%s', '%s' ];

		// "Billed separately" (1.238.0) is written only when the caller saved
		// a choice (the staff form always does); otherwise it stays NULL —
		// never set, follow the default.
		if ( array_key_exists( 'billed_separately', $profile ) && null !== $profile['billed_separately'] ) {
			$data['household_billed_separately'] = empty( $profile['billed_separately'] ) ? 0 : 1;
			$formats[]                           = '%d';
		}

		$dob = isset( $profile['date_of_birth'] ) ? self::sanitize_dob( (string) $profile['date_of_birth'] ) : '';
		if ( '' !== $dob ) {
			$data['date_of_birth'] = $dob;
			$formats[]             = '%s';
			$data['birthday']      = $dob; // Same fact — both columns always agree (rule 209).
			$formats[]             = '%s';
		}
		if ( ! empty( $profile['phone'] ) ) {
			$data['phone'] = substr( sanitize_text_field( (string) $profile['phone'] ), 0, 30 );
			$formats[]     = '%s';
		}

		$inserted = $wpdb->insert( DbTables::clients(), $data, $formats );
		if ( ! $inserted ) {
			Logger::error( 'ClientService: failed to create dependent', [
				'parent_client_id' => $parent_client_id,
				'error'            => $wpdb->last_error,
			] );
			return new \WP_Error(
				'gg_dependent_create_failed',
				__( 'The household member could not be created. Please try again.', 'gather-grove-booking' ),
				[ 'status' => 500 ]
			);
		}

		$member_id = (int) $wpdb->insert_id;

		Logger::info( 'ClientService: dependent created', [
			'parent_client_id' => $parent_client_id,
			'member_client_id' => $member_id,
		] );

		return $member_id;
	}

	/**
	 * How many household members a client has. A named guest on a group
	 * booking (`source = 'guest_attendee'`) is not one: having once brought a
	 * friend must not make someone "a payer who manages a household" and so
	 * unlinkable into their own family's (audit 2026-11).
	 */
	public static function household_member_count( int $parent_client_id ): int {
		if ( $parent_client_id <= 0 ) {
			return 0;
		}

		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM %i
			  WHERE household_parent_id = %d
			    AND ( source IS NULL OR source != 'guest_attendee' )",
			DbTables::clients(),
			$parent_client_id
		) );
	}

	/**
	 * The payer's existing household member of this name, or 0. Never a guest
	 * row: a child added with the same name as a past guest used to "succeed"
	 * by returning the hidden guest row, and nobody was added (audit 2026-11).
	 */
	public static function existing_dependent_id( int $parent_client_id, string $name ): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM %i
			  WHERE household_parent_id = %d
			    AND name = %s
			    AND ( source IS NULL OR source != 'guest_attendee' )
			  LIMIT 1",
			DbTables::clients(),
			$parent_client_id,
			$name
		) );
	}

	/**
	 * Restores a date of birth that an admin profile save zeroed (audit
	 * 2026-11 round two, R2-H2): until 1.286.2 every save of the admin Clients
	 * profile wrote `date_of_birth` as 0000-00-00 while `birthday` stayed
	 * right. Both columns hold the same fact (rule 209), so the birthday is
	 * copied back. Idempotent; run once by the Upgrader.
	 *
	 * @return int Rows repaired.
	 */
	public static function repair_zeroed_dates_of_birth(): int {
		global $wpdb;

		// CAST: comparing a DATE column with the literal '0000-00-00' is an
		// error under NO_ZERO_DATE in strict mode; as text it is always legal.
		$repaired = $wpdb->query( $wpdb->prepare(
			"UPDATE %i
			    SET date_of_birth = birthday
			  WHERE birthday IS NOT NULL
			    AND CAST( birthday AS CHAR ) <> '0000-00-00'
			    AND ( date_of_birth IS NULL OR CAST( date_of_birth AS CHAR ) = '0000-00-00' )",
			DbTables::clients()
		) );

		$repaired = false === $repaired ? 0 : (int) $repaired;

		if ( $repaired > 0 ) {
			Logger::info( 'ClientService: restored dates of birth zeroed by the admin profile save', [ 'rows' => $repaired ] );
		}

		return $repaired;
	}

	/**
	 * Releases accounts that the reclaim bug left inside a buyer's household
	 * (audit 2026-11 H4): a `guest_attendee` row that has a login is somebody's
	 * account, so it leaves the buyer's household and becomes an ordinary
	 * client row. The buyer's next booking for that guest makes a fresh guest
	 * row. Idempotent; run once by the Upgrader.
	 *
	 * @return int Rows released.
	 */
	public static function release_claimed_guest_rows(): int {
		global $wpdb;

		$released = $wpdb->query( $wpdb->prepare(
			"UPDATE %i
			    SET household_parent_id = NULL, source = NULL
			  WHERE source = 'guest_attendee'
			    AND user_id IS NOT NULL",
			DbTables::clients()
		) );

		$released = false === $released ? 0 : (int) $released;

		if ( $released > 0 ) {
			Logger::info( 'ClientService: released guest rows that had become accounts', [ 'rows' => $released ] );
		}

		return $released;
	}

	/**
	 * Creates (or reuses) a login-less "guest attendee" client row for the
	 * Me + Guests flow (rule 130 extension): a named seat on a group booking.
	 *
	 * Shape mirrors create_dependent() — user_id = NULL, household_parent_id
	 * = the buyer — so can_manage(), resolve_deliverable_email() (guest email
	 * → else buyer's) and roster name display all work unchanged. Differences:
	 *   - source = 'guest_attendee' + is_guest = 1, so household_members()
	 *     EXCLUDES these rows: guests never appear in the family picker.
	 *   - NOT Family-Accounts-gated — guests ride the group-booking feature.
	 *   - No one-level-deep guard: a linked adult buying seats still attaches
	 *     guests to themselves; guests are not household members, so the
	 *     household nesting invariant is not violated in spirit.
	 *
	 * Idempotent on (buyer, name) among guest rows; a newly-supplied email
	 * backfills a reused row that had none.
	 *
	 * @param int    $buyer_client_id The purchasing client (parent of the guest row).
	 * @param string $name            Guest display name (required).
	 * @param string $email           Optional contact email (waiver link delivery).
	 * @return int|\WP_Error gg_clients.id of the guest row.
	 */
	public static function create_guest_attendee( int $buyer_client_id, string $name, string $email = '' ) {
		global $wpdb;

		$name  = trim( sanitize_text_field( $name ) );
		$email = sanitize_email( $email );

		if ( $buyer_client_id <= 0 || '' === $name ) {
			return new \WP_Error(
				'gg_invalid_guest',
				__( 'Each guest needs a name.', 'gather-grove-booking' ),
				[ 'status' => 400 ]
			);
		}

		// Idempotency — reuse the buyer's existing guest row of the same name
		// (repeat guests, double-submits). Backfill the email if we just
		// learned it.
		$existing = $wpdb->get_row( $wpdb->prepare(
			"SELECT id, email FROM %i
			 WHERE household_parent_id = %d AND name = %s AND source = 'guest_attendee'
			 LIMIT 1",
			DbTables::clients(),
			$buyer_client_id,
			$name
		) );
		if ( $existing ) {
			if ( '' !== $email && empty( $existing->email ) ) {
				$wpdb->update(
					DbTables::clients(),
					[ 'email' => $email ],
					[ 'id' => (int) $existing->id ],
					[ '%s' ],
					[ '%d' ]
				);
			}
			return (int) $existing->id;
		}

		// user_id intentionally omitted → NULL (login-less identity).
		$data = [
			'uuid'                => Uuid::generate(),
			'name'                => $name,
			'household_parent_id' => $buyer_client_id,
			'is_guest'            => 1,
			'source'              => 'guest_attendee',
			'created_at'          => current_time( 'mysql', true ),
		];
		$formats = [ '%s', '%s', '%d', '%d', '%s', '%s' ];

		if ( '' !== $email ) {
			$data['email'] = $email;
			$formats[]     = '%s';
		}

		$inserted = $wpdb->insert( DbTables::clients(), $data, $formats );
		if ( ! $inserted ) {
			Logger::error( 'ClientService: failed to create guest attendee', [
				'buyer_client_id' => $buyer_client_id,
				'error'           => $wpdb->last_error,
			] );
			return new \WP_Error(
				'gg_guest_create_failed',
				__( 'The guest could not be added. Please try again.', 'gather-grove-booking' ),
				[ 'status' => 500 ]
			);
		}

		$guest_id = (int) $wpdb->insert_id;

		Logger::info( 'ClientService: guest attendee created', [
			'buyer_client_id' => $buyer_client_id,
			'guest_client_id' => $guest_id,
		] );

		return $guest_id;
	}

	/**
	 * Links an EXISTING adult client (one who already has their own login) into
	 * the payer's household by setting their household_parent_id. Never creates
	 * an account — that is the for_someone / guest bootstrap, deliberately
	 * separate (spec §1). Adult-linking is studio-mediated at MVP (decision
	 * §8.3); a self-serve invite/accept flow is Phase 4.
	 *
	 * household (idempotent if already in THIS one), a target who themselves
	 * owns a household, and a parent that is itself a member (one level deep).
	 *
	 * `$billed_separately` ("Billed separately", 1.238.0): a staff choice,
	 * written only on a NEW link. Null (no choice — the staff form's
	 * "Automatic", and every non-staff path) stamps 1 for an adult or anyone
	 * with no birthday on file, and leaves it never set for someone under 18
	 * (1.240.0, `stamps_billed_separately_at_link()`). An already-linked
	 * member keeps theirs (change it with `set_member_billed_separately()`).
	 *
	 * @return int|\WP_Error The linked member's client_id, or WP_Error.
	 */
	public static function link_existing_adult( int $parent_client_id, string $email, ?bool $billed_separately = null ) {
		$gated = self::household_gate_error();
		if ( $gated instanceof \WP_Error ) {
			return $gated;
		}

		global $wpdb;

		$email = sanitize_email( trim( $email ) );
		if ( $parent_client_id <= 0 || '' === $email || ! is_email( $email ) ) {
			return new \WP_Error(
				'gg_invalid_link',
				__( 'A valid payer and the member’s email are required.', 'gather-grove-booking' ),
				[ 'status' => 400 ]
			);
		}

		$parent = self::fetch_household_row( $parent_client_id );
		if ( null === $parent ) {
			return new \WP_Error(
				'gg_invalid_payer',
				__( 'The household payer could not be found.', 'gather-grove-booking' ),
				[ 'status' => 404 ]
			);
		}
		if ( null !== $parent->household_parent_id ) {
			return new \WP_Error(
				'gg_household_nesting',
				__( 'A household member cannot manage other members.', 'gather-grove-booking' ),
				[ 'status' => 409 ]
			);
		}

		// The adult must already have an account — linking never creates one.
		$user = get_user_by( 'email', $email );
		if ( ! $user ) {
			return new \WP_Error(
				'gg_member_not_found',
				__( 'No account exists for that email yet. Send them an invitation instead — they can create an account and join your household from the link in the email.', 'gather-grove-booking' ),
				[ 'status' => 404 ]
			);
		}

		$target_id = self::get_or_create( (int) $user->ID );
		if ( $target_id <= 0 ) {
			return new \WP_Error(
				'gg_member_resolve_failed',
				__( 'That account could not be linked. Please try again.', 'gather-grove-booking' ),
				[ 'status' => 500 ]
			);
		}

		// Shared guard + UPDATE (self-link / other-household / owns-household /
		// idempotent). Also used by the Phase-4 invite-accept path.
		return self::attach_member( $parent_client_id, $target_id, $billed_separately );
	}

	/**
	 * The household-linking primitive shared by `link_existing_adult` (studio-
	 * mediated) and `accept_invite` (self-serve consent). Sets the target's
	 * household_parent_id to the payer after the one-level-deep guards. Assumes
	 * the caller has already gate-checked and validated the payer is itself a
	 * non-member. Idempotent: returns the target id unchanged when it is already
	 * in THIS payer's household.
	 *
	 * @return int|\WP_Error The linked member's client_id, or WP_Error
	 *                       (`gg_link_self` / `gg_member_other_household` /
	 *                       `gg_member_is_payer` / `gg_link_failed`).
	 */
	private static function attach_member( int $parent_client_id, int $target_id, ?bool $billed_separately = null ) {
		global $wpdb;

		if ( $target_id === $parent_client_id ) {
			return new \WP_Error(
				'gg_link_self',
				__( 'You cannot add yourself as a household member.', 'gather-grove-booking' ),
				[ 'status' => 409 ]
			);
		}

		// Already linked somewhere?
		$current_parent = $wpdb->get_var( $wpdb->prepare(
			"SELECT household_parent_id FROM %i WHERE id = %d LIMIT 1",
			DbTables::clients(),
			$target_id
		) );
		if ( null !== $current_parent ) {
			if ( (int) $current_parent === $parent_client_id ) {
				return $target_id; // Idempotent.
			}
			return new \WP_Error(
				'gg_member_other_household',
				__( 'That person already belongs to another household.', 'gather-grove-booking' ),
				[ 'status' => 409 ]
			);
		}

		// Target must not themselves own a household (no nesting / merging).
		$owns = self::household_member_count( $target_id );
		if ( $owns > 0 ) {
			return new \WP_Error(
				'gg_member_is_payer',
				__( 'That person manages their own household and cannot be linked as a member.', 'gather-grove-booking' ),
				[ 'status' => 409 ]
			);
		}

		// "Billed separately" with no explicit choice (1.240.0, spec §3.3 /
		// Q3): an ADULT joining a household keeps paying for themselves. Every
		// path here links someone with their own login, so: no birthday on
		// file, or 18+ by it → stamped 1. Only a birthday that says under 18
		// leaves it NULL, where the site option decides. Without this a
		// spouse with no birthday on file would read as a child and their
		// next staff-made membership would land on the payer's card.
		if ( null === $billed_separately && self::stamps_billed_separately_at_link( $target_id ) ) {
			$billed_separately = true;
		}

		// Joining a household never carries management with it — the payer
		// grants that separately and explicitly (`set_member_manager()`). Nor
		// does it carry consent to be booked for (`set_member_supported()`).
		// The `0`s are written rather than left alone so a re-link after an
		// unlink cannot inherit a flag from a previous arrangement. "Billed
		// separately" (1.238.0) is written too, for the same reason: the
		// staff choice when one was saved, else the adult stamp above, else
		// NULL (never set).
		$updated = $wpdb->update(
			DbTables::clients(),
			[
				'household_parent_id'         => $parent_client_id,
				'household_manager'           => 0,
				'household_supported'         => 0,
				'household_billed_separately' => null === $billed_separately ? null : (int) $billed_separately,
			],
			[ 'id' => $target_id ],
			[ '%d', '%d', '%d', '%d' ],
			[ '%d' ]
		);
		if ( false === $updated ) {
			return new \WP_Error(
				'gg_link_failed',
				__( 'Linking the member failed. Please try again.', 'gather-grove-booking' ),
				[ 'status' => 500 ]
			);
		}

		Logger::info( 'ClientService: linked adult into household', [
			'parent_client_id' => $parent_client_id,
			'member_client_id' => $target_id,
		] );

		return $target_id;
	}

	/**
	 * Household members whose MISSING BIRTHDAY stops the payer booking and
	 * paying for them (1.240.0, Rob: never hide or block silently). A member
	 * with their own login is in the payer's booking set only when a
	 * birthday on file says under 18 (`manageable_client_ids()`), so without
	 * one they cannot be booked or bought for by the payer. Excluded: managers
	 * and supported adults (already handled), and anyone marked Billed
	 * separately (they pay for and book themselves, so nothing is blocked).
	 *
	 * ⚠ A spouse linked before 1.240.0 with no birthday and no saved choice
	 * also matches — we cannot tell them from a child, which is exactly why
	 * the answer is "add the birthday" (or mark them Billed separately).
	 *
	 * @param int $payer_client_id One household, or 0 for every household.
	 * @return array<int, array{client_id:int, name:string, payer_client_id:int}>
	 */
	public static function household_members_needing_birthday( int $payer_client_id = 0 ): array {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, name, household_parent_id FROM %i
			  WHERE household_parent_id IS NOT NULL
			    AND ( %d = 0 OR household_parent_id = %d )
			    AND user_id IS NOT NULL
			    AND ( date_of_birth IS NULL OR date_of_birth = '0000-00-00' )
			    AND household_manager = 0
			    AND household_supported = 0
			    AND ( household_billed_separately IS NULL OR household_billed_separately = 0 )
			  ORDER BY name ASC, id ASC",
			DbTables::clients(),
			$payer_client_id,
			$payer_client_id
		) );

		$out = [];
		foreach ( (array) $rows as $row ) {
			$id    = (int) $row->id;
			$name  = self::display_name( $id );
			$out[] = [
				'client_id'       => $id,
				'name'            => '' !== $name ? $name : (string) $row->name,
				'payer_client_id' => (int) $row->household_parent_id,
			];
		}

		return $out;
	}

	/**
	 * How many household members `household_members_needing_birthday()`
	 * would list, site-wide, as one COUNT — for the staff admin notice,
	 * which asks on every admin page load.
	 */
	public static function count_household_members_needing_birthday(): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM %i
			  WHERE household_parent_id IS NOT NULL
			    AND user_id IS NOT NULL
			    AND ( date_of_birth IS NULL OR date_of_birth = '0000-00-00' )
			    AND household_manager = 0
			    AND household_supported = 0
			    AND ( household_billed_separately IS NULL OR household_billed_separately = 0 )",
			DbTables::clients()
		) );
	}

	/**
	 * The one sentence a payer sees wherever a member is unavailable for a
	 * missing birthday — the Household panel, checkout, the booking picker
	 * (1.240.0). Says why and what to do. A member with their own login
	 * manages their own profile and the payer cannot edit it
	 * (`update_member_profile()` refuses), so the next step is the studio.
	 */
	public static function missing_birthday_reason( string $name ): string {
		$name = '' !== $name ? $name : __( 'this person', 'gather-grove-booking' );

		return sprintf(
			/* translators: 1: household member's name, 2: the studio with its determiner (e.g. "the studio") */
			__( 'Add %1$s\'s birthday so you can book and pay for them. Ask %2$s to add it: %1$s has their own login, so only %2$s can change their details.', 'gather-grove-booking' ),
			$name,
			\GatherGrove\Booking\Utilities\LabelHelper::studio_ref( 'the' )
		);
	}

	/**
	 * Does linking this person stamp "Billed separately" = 1 (spec §3.3, Q3)?
	 * True for anyone whose birthday is not on file or says 18+; false only
	 * when a birthday on file says under 18. Read at link time — both link
	 * paths (`link_existing_adult()`, `accept_invite()`) go through
	 * `attach_member()`, and the 1.240.0 Upgrader applies the same rule to
	 * adults already linked by invite.
	 */
	public static function stamps_billed_separately_at_link( int $client_id ): bool {
		if ( $client_id <= 0 ) {
			return false;
		}

		global $wpdb;

		$dob = $wpdb->get_var( $wpdb->prepare(
			'SELECT date_of_birth FROM %i WHERE id = %d LIMIT 1',
			DbTables::clients(),
			$client_id
		) );

		return ! self::is_minor_by_birthday( null === $dob ? '' : (string) $dob );
	}

	/**
	 * Removes a member from a household by clearing household_parent_id (the row
	 * itself is preserved — rule 11; it simply becomes self-owned again). Works
	 * the member must currently belong to this payer.
	 *
	 * @return true|\WP_Error
	 */
	public static function unlink_member( int $parent_client_id, int $member_client_id ) {
		$gated = self::household_gate_error();
		if ( $gated instanceof \WP_Error ) {
			return $gated;
		}

		global $wpdb;

		// ⚠️ Checked against the COLUMN, not `can_manage()` (1.121.0). Removing
		// someone is HOUSEHOLD ADMINISTRATION — the payer owns the household —
		// whereas `can_manage()` now answers the narrower question of who you
		// may act *for*, and deliberately excludes linked adults. Guarding this
		// on agency would leave a payer unable to remove the very adult they
		// invited, which is the one thing they must always be able to do.
		$member_parent = $member_client_id > 0
			? $wpdb->get_var( $wpdb->prepare(
				"SELECT household_parent_id FROM %i WHERE id = %d LIMIT 1",
				DbTables::clients(),
				$member_client_id
			) )
			: null;

		if (
			$parent_client_id <= 0
			|| $member_client_id <= 0
			|| $parent_client_id === $member_client_id
			|| null === $member_parent
			|| (int) $member_parent !== $parent_client_id
		) {
			return new \WP_Error(
				'gg_not_household_member',
				__( 'That person is not a member of this household.', 'gather-grove-booking' ),
				[ 'status' => 403 ]
			);
		}

		// 🚨 Both household flags are cleared IN THE SAME WRITE as the unlink,
		// and that is not tidiness — it is the whole guard. Leaving either set
		// means a re-link months later silently restores management of every
		// child in the household, or restores a stranger's authority over this
		// person, with nothing in any UI saying so. Removal must actually
		// remove.
		// "Billed separately" goes back to NULL (never set): it means nothing
		// outside a household, and a later link writes its own value.
		$updated = $wpdb->update(
			DbTables::clients(),
			[
				'household_parent_id'         => null,
				'household_manager'           => 0,
				'household_supported'         => 0,
				'household_billed_separately' => null,
			],
			[ 'id' => $member_client_id ],
			[ '%d', '%d', '%d', '%d' ],
			[ '%d' ]
		);
		if ( false === $updated ) {
			return new \WP_Error(
				'gg_unlink_failed',
				__( 'Removing the member failed. Please try again.', 'gather-grove-booking' ),
				[ 'status' => 500 ]
			);
		}

		Logger::info( 'ClientService: member unlinked from household', [
			'parent_client_id' => $parent_client_id,
			'member_client_id' => $member_client_id,
		] );

		return true;
	}

	/**
	 * Grants or revokes household management for a linked adult (Co-Parent
	 * Flow, spec §11). Once granted, `manageable_client_ids()` widens for that
	 * adult to include every dependent in the household.
	 *
	 * **Only the PAYER may call this**, and the asymmetry is deliberate — it is
	 * the answer to spec §11's "how is a guardian added and removed without
	 * either adult quietly detaching the other?" A manager can never grant,
	 * revoke, or unlink anybody, including themselves, so two adults can never
	 * end up in a revocation standoff. The household has exactly one owner and
	 * management flows outward from them. (Studio staff act through the admin
	 * screen, which passes the payer's own client id.)
	 *
	 * ⚠️ DEPENDENTS ARE REFUSED. A dependent has no login by design (§8.4), so
	 * flagging one would create a manager nobody can sign in as — and a
	 * dependent that later gains an account would silently arrive holding
	 * management. Only a linked adult (`user_id` NOT NULL) is eligible.
	 *
	 * @return true|\WP_Error
	 */
	public static function set_member_manager( int $parent_client_id, int $member_client_id, bool $enabled ) {
		$gated = self::household_gate_error();
		if ( $gated instanceof \WP_Error ) {
			return $gated;
		}

		if ( $parent_client_id <= 0 || $member_client_id <= 0 || $parent_client_id === $member_client_id ) {
			return new \WP_Error(
				'gg_not_household_member',
				__( 'That person is not a member of this household.', 'gather-grove-booking' ),
				[ 'status' => 403 ]
			);
		}

		global $wpdb;

		$member = $wpdb->get_row( $wpdb->prepare(
			"SELECT id, user_id, household_parent_id FROM %i WHERE id = %d LIMIT 1",
			DbTables::clients(),
			$member_client_id
		) );

		// Ownership is checked against the COLUMN, not through can_manage() —
		// can_manage() now routes through the very set this method changes, and
		// a manager must never be able to authorise a management change.
		if ( ! $member || (int) $member->household_parent_id !== $parent_client_id ) {
			return new \WP_Error(
				'gg_not_household_member',
				__( 'That person is not a member of this household.', 'gather-grove-booking' ),
				[ 'status' => 403 ]
			);
		}

		if ( null === $member->user_id ) {
			return new \WP_Error(
				'gg_manager_needs_account',
				__( 'Only a household member with their own login can manage others. Invite them to create an account first.', 'gather-grove-booking' ),
				[ 'status' => 409 ]
			);
		}

		// 🔑 THE TWO-TIER INVARIANT (§12). A household has caregivers and
		// people being cared for, and nobody is in both. Granting management
		// to someone who is themselves supported would make two adults able to
		// act for each other — a mutual-agency cycle that no UI could explain
		// and that would let a supported adult acquire, via a second grant,
		// the agency the first grant said they needed help exercising.
		// Revoking is always allowed, whatever else is set.
		if ( $enabled && self::is_supported_adult( $member_client_id ) ) {
			return new \WP_Error(
				'gg_manager_is_supported',
				__( 'This person is set up as someone the household books for. Turn that off first if they should manage others instead.', 'gather-grove-booking' ),
				[ 'status' => 409 ]
			);
		}

		$updated = $wpdb->update(
			DbTables::clients(),
			[ 'household_manager' => $enabled ? 1 : 0 ],
			[ 'id' => $member_client_id ],
			[ '%d' ],
			[ '%d' ]
		);
		if ( false === $updated ) {
			return new \WP_Error(
				'gg_manager_update_failed',
				__( 'That change could not be saved. Please try again.', 'gather-grove-booking' ),
				[ 'status' => 500 ]
			);
		}

		Logger::info( 'ClientService: household management changed', [
			'parent_client_id' => $parent_client_id,
			'member_client_id' => $member_client_id,
			'can_manage'       => $enabled,
		] );

		/**
		 * Fires after a household member is granted or revoked management.
		 *
		 * @param int  $member_client_id The adult whose management changed.
		 * @param int  $parent_client_id The payer who owns the household.
		 * @param bool $enabled          True when granted, false when revoked.
		 */
		do_action( 'gather_grove_booking_household_manager_changed', $member_client_id, $parent_client_id, $enabled );

		return true;
	}

	/**
	 * Marks a linked adult as a SUPPORTED ADULT, or clears it (§12). Once set,
	 * `manageable_client_ids()` widens for the household's caregiving adults —
	 * the payer and every manager — to include this person, so they appear in
	 * the "Who is this for?" picker and pass the booking gate.
	 *
	 * 🚨 **THE PAYER MAY NOT CALL THIS, AND THAT IS THE WHOLE DESIGN.**
	 * `set_member_manager()` is payer-only because a payer granting management
	 * is giving away authority *they already hold*. This is the opposite
	 * direction: it is one adult acquiring authority *over another adult*, and
	 * a payer who could grant it to themselves would simply be helping
	 * themselves to it. So the two authorised actors are:
	 *
	 * - **`$actor_client_id === $member_client_id`** — the supported adult
	 *   themselves, from their own Household panel. Real consent, given by the
	 *   person it is about.
	 * - **Studio staff** (`$staff_override`, set only by an admin-screen
	 *   handler that has already checked `gg_manage_clients` /
	 *   `gg_manage_bookings`). This is the path that matters in practice: a
	 *   day programme holds the self-direction agreements and the front desk
	 *   sets the household up, often for someone who will never open the
	 *   portal themselves. The studio is accountable for that paperwork; the
	 *   software's job is to record it, not to adjudicate it.
	 *
	 * 🔑 **The supported adult can always revoke, including a grant staff
	 * made.** Consent that cannot be withdrawn by the person who gave it is
	 * not consent, and a studio that needs it back can set it again with the
	 * conversation that implies. Staff may also revoke.
	 *
	 * ⚠️ DEPENDENTS ARE REFUSED, for the mirror of `set_member_manager()`'s
	 * reason: a dependent has no login, so there is no person to have agreed,
	 * and the payer already manages them by virtue of `user_id IS NULL`.
	 * Setting the flag would be a second, weaker way to say something already
	 * true — and it would survive a later "this child now has an account",
	 * silently converting a dependency into a consent nobody gave.
	 *
	 * @param int  $actor_client_id  Who is making the change.
	 * @param int  $member_client_id The linked adult the change is about.
	 * @param bool $enabled          True to grant, false to revoke.
	 * @param bool $staff_override   True only from an admin handler that has
	 *                               already verified a studio-staff capability.
	 * @return true|\WP_Error
	 */
	public static function set_member_supported(
		int $actor_client_id,
		int $member_client_id,
		bool $enabled,
		bool $staff_override = false
	) {
		$gated = self::household_gate_error();
		if ( $gated instanceof \WP_Error ) {
			return $gated;
		}

		if ( $member_client_id <= 0 || ( ! $staff_override && $actor_client_id <= 0 ) ) {
			return new \WP_Error(
				'gg_not_household_member',
				__( 'That person is not a member of this household.', 'gather-grove-booking' ),
				[ 'status' => 403 ]
			);
		}

		// Consent check FIRST, before anything about the row is revealed —
		// an unauthorised caller learns nothing about who is in which
		// household from the shape of the error.
		if ( ! $staff_override && $actor_client_id !== $member_client_id ) {
			return new \WP_Error(
				'gg_support_not_yours_to_give',
				sprintf( /* translators: %s: the studio with its determiner (e.g. "the studio"), or its name alone when the studio is a name (e.g. "Alana") */ __( 'Only this person or %s can change who books for them.', 'gather-grove-booking' ), \GatherGrove\Booking\Utilities\LabelHelper::studio_ref( 'the' ) ),
				[ 'status' => 403 ]
			);
		}

		global $wpdb;

		$member = $wpdb->get_row( $wpdb->prepare(
			"SELECT id, user_id, household_parent_id, household_manager FROM %i WHERE id = %d LIMIT 1",
			DbTables::clients(),
			$member_client_id
		) );

		if ( ! $member || null === $member->household_parent_id ) {
			return new \WP_Error(
				'gg_not_household_member',
				__( 'You need to be part of a household before someone can book for you.', 'gather-grove-booking' ),
				[ 'status' => 409 ]
			);
		}

		if ( null === $member->user_id ) {
			return new \WP_Error(
				'gg_support_needs_account',
				__( 'This person has no login of their own, so the household already books for them.', 'gather-grove-booking' ),
				[ 'status' => 409 ]
			);
		}

		// The two-tier invariant, from the other side. See set_member_manager().
		if ( $enabled && 1 === (int) $member->household_manager ) {
			return new \WP_Error(
				'gg_support_is_manager',
				__( 'This person manages others in the household. Remove that first if the household should book for them instead.', 'gather-grove-booking' ),
				[ 'status' => 409 ]
			);
		}

		$updated = $wpdb->update(
			DbTables::clients(),
			[ 'household_supported' => $enabled ? 1 : 0 ],
			[ 'id' => $member_client_id ],
			[ '%d' ],
			[ '%d' ]
		);
		if ( false === $updated ) {
			return new \WP_Error(
				'gg_support_update_failed',
				__( 'That change could not be saved. Please try again.', 'gather-grove-booking' ),
				[ 'status' => 500 ]
			);
		}

		// `actor_wp_user` is the accountability record and matters most on the
		// staff path, where `$actor_client_id` is 0 (studio staff have no
		// client row of their own, and resolving one would CREATE it). Who
		// recorded a consent on someone else's behalf is the question anyone
		// will ask later.
		Logger::info( 'ClientService: household booking support changed', [
			'actor_client_id'  => $actor_client_id,
			'actor_wp_user'    => get_current_user_id(),
			'member_client_id' => $member_client_id,
			'parent_client_id' => (int) $member->household_parent_id,
			'supported'        => $enabled,
			'by_staff'         => $staff_override,
		] );

		/**
		 * Fires after a linked adult is marked as (or cleared from being) a
		 * supported adult.
		 *
		 * @param int  $member_client_id The adult whose support setting changed.
		 * @param int  $parent_client_id The payer who owns the household.
		 * @param bool $enabled          True when granted, false when revoked.
		 * @param bool $by_staff         True when a studio-staff screen made the change.
		 */
		do_action(
			'gather_grove_booking_household_supported_changed',
			$member_client_id,
			(int) $member->household_parent_id,
			$enabled,
			$staff_override
		);

		return true;
	}

	/**
	 * Sets or clears "Billed separately" for a household member (1.238.0).
	 * On: their billing emails, reminders and `payment.*` events go to them.
	 * Off: to the household payer. See `billing_contact_client_id()`.
	 *
	 * 💰 **And, from 1.240.0, the money for NEW memberships** (household
	 * payer billing step 2): `membership_payer_client_id()` reads the same
	 * flag, so a membership started for this person from now on is billed
	 * to whoever the flag names. It moves NO money: a membership already
	 * running keeps its recorded payer (`membership_payer_of()`) until staff
	 * re-home it (spec §5).
	 *
	 * Callers: the PAYER from their portal Household panel, and studio staff
	 * from the Clients → Household tab (which passes the payer id after its
	 * own nonce + capability check). Ownership is checked against the COLUMN,
	 * as `unlink_member()` does — this is household administration, and the
	 * payer owns the household. NOT the member themselves: a teenager could
	 * otherwise move their own bill onto a parent (household-payer-billing
	 * spec §3.2). Allowed for dependents and linked adults alike.
	 *
	 * @return true|\WP_Error
	 */
	public static function set_member_billed_separately( int $parent_client_id, int $member_client_id, bool $enabled ) {
		$gated = self::household_gate_error();
		if ( $gated instanceof \WP_Error ) {
			return $gated;
		}

		global $wpdb;

		$member_parent = $member_client_id > 0
			? $wpdb->get_var( $wpdb->prepare(
				'SELECT household_parent_id FROM %i WHERE id = %d LIMIT 1',
				DbTables::clients(),
				$member_client_id
			) )
			: null;

		if (
			$parent_client_id <= 0
			|| $member_client_id <= 0
			|| $parent_client_id === $member_client_id
			|| null === $member_parent
			|| (int) $member_parent !== $parent_client_id
		) {
			return new \WP_Error(
				'gg_not_household_member',
				__( 'That person is not a member of this household.', 'gather-grove-booking' ),
				[ 'status' => 403 ]
			);
		}

		$updated = $wpdb->update(
			DbTables::clients(),
			[ 'household_billed_separately' => $enabled ? 1 : 0 ],
			[ 'id' => $member_client_id ],
			[ '%d' ],
			[ '%d' ]
		);
		if ( false === $updated ) {
			return new \WP_Error(
				'gg_billing_update_failed',
				__( 'That change could not be saved. Please try again.', 'gather-grove-booking' ),
				[ 'status' => 500 ]
			);
		}

		Logger::info( 'ClientService: household billing contact changed', [
			'actor_wp_user'     => get_current_user_id(),
			'parent_client_id'  => $parent_client_id,
			'member_client_id'  => $member_client_id,
			'billed_separately' => $enabled,
		] );

		/**
		 * Fires after a household member's "Billed separately" flag is set or
		 * cleared (1.238.0). Who RECEIVES billing messages changed; who is
		 * charged did not.
		 *
		 * @param int  $member_client_id The household member.
		 * @param int  $parent_client_id The payer who owns the household.
		 * @param bool $enabled          True when billing now goes to the member.
		 */
		do_action( 'gather_grove_booking_household_billing_changed', $member_client_id, $parent_client_id, $enabled );

		return true;
	}

	/**
	 * Renames a household member. DEPENDENTS ONLY — a linked adult's name mirrors
	 * their WP user (rule 98 profile_update sync), so the payer must not overwrite
	 * it from here; only a login-less dependent (user_id IS NULL) is renamable.
	 *
	 * @return true|\WP_Error
	 */
	public static function rename_member( int $parent_client_id, int $member_client_id, string $name ) {
		$gated = self::household_gate_error();
		if ( $gated instanceof \WP_Error ) {
			return $gated;
		}

		$name = trim( $name );
		if ( '' === $name ) {
			return new \WP_Error(
				'gg_invalid_member_name',
				__( 'A name is required.', 'gather-grove-booking' ),
				[ 'status' => 400 ]
			);
		}

		if ( $parent_client_id <= 0 || $member_client_id <= 0 || $parent_client_id === $member_client_id || ! self::can_manage( $parent_client_id, $member_client_id ) ) {
			return new \WP_Error(
				'gg_not_household_member',
				__( 'That person is not a member of this household.', 'gather-grove-booking' ),
				[ 'status' => 403 ]
			);
		}

		$row = self::fetch_household_row( $member_client_id );
		if ( null === $row || null !== $row->user_id ) {
			// Linked adult (has a login) — they own their own name.
			return new \WP_Error(
				'gg_member_not_renamable',
				__( 'This member has their own account and manages their own name.', 'gather-grove-booking' ),
				[ 'status' => 409 ]
			);
		}

		global $wpdb;

		$updated = $wpdb->update(
			DbTables::clients(),
			[ 'name' => sanitize_text_field( $name ) ],
			[ 'id' => $member_client_id ],
			[ '%s' ],
			[ '%d' ]
		);
		if ( false === $updated ) {
			return new \WP_Error(
				'gg_rename_failed',
				__( 'Renaming the member failed. Please try again.', 'gather-grove-booking' ),
				[ 'status' => 500 ]
			);
		}

		return true;
	}

	/**
	 * The dependent profile fields a household payer may edit.
	 *
	 * 📧 **Email is deliberately absent, and that is the only real exclusion.**
	 * Everything else here is the family's own information and there is no
	 * reason to make them phone the studio to correct a postcode. Email is
	 * different in kind: it is an identity and delivery address, not a detail.
	 * `resolve_deliverable_email()` falls back through it for waivers and
	 * booking mail, `get_or_create_by_email()` keys accounts on it, and letting
	 * a payer point a dependent's email anywhere would redirect that member's
	 * mail with no consent step. Changing it stays a studio action.
	 *
	 * Also absent, for a plainer reason: `bio` and `photo_id` render on the
	 * member directory and profile pages, which need a WP login to exist — a
	 * dependent has none, so setting them here would write data nothing shows.
	 * System columns (badges, custom_fields, marketing/SMS flags, waiver stamps)
	 * are not profile details and are owned by the flows that write them.
	 */
	private const EDITABLE_MEMBER_FIELDS = [
		'name',
		'date_of_birth',
		'phone',
		'address_1',
		'address_2',
		'city',
		'state',
		'zip',
		'country',
	];

	/**
	 * The dependent fields a payer may edit, for callers that need to build a
	 * form or filter a request without duplicating the list.
	 *
	 * @return string[]
	 */
	public static function editable_member_fields(): array {
		return self::EDITABLE_MEMBER_FIELDS;
	}

	/**
	 * Updates a dependent's own profile details on behalf of their payer.
	 *
	 * ⚠️ **Why this had to exist.** A dependent's details could only ever be
	 * set at the moment they were created — `create_dependent()` takes them in
	 * `$profile` and nothing could change them afterwards. The household panel
	 * offered Rename and Remove and nothing else, and `HouseholdController`
	 * registered no update route at all. So a studio that added families
	 * without birthdays (an import, a phone call, a form that did not ask) had
	 * no way to collect them later short of wp-admin, and no way to ask the
	 * parents to do it themselves.
	 *
	 * `date_of_birth` is the BASE column — the one `create_dependent()`,
	 * `household_members()`, the admin Clients page and `BirthdayGreetingSender`
	 * all use. The sibling `birthday` column is the Upgrader-added profile/REST
	 * field for people with their own login, and a dependent has none.
	 * {@see BirthdayInAppNotifier}, which matches on
	 * `COALESCE( birthday, date_of_birth )` precisely because both exist.
	 *
	 * Guards mirror `rename_member()`: household gate, one-level-deep
	 * `can_manage()`, and a linked adult manages their own profile. Only keys
	 * PRESENT in `$fields` are touched, so a caller sending one field cannot
	 * blank the rest.
	 *
	 * @param int                  $parent_client_id The payer making the change.
	 * @param int                  $member_client_id The dependent being edited.
	 * @param array<string, mixed> $fields           Subset of EDITABLE_MEMBER_FIELDS.
	 *
	 * @return true|\WP_Error
	 */
	public static function update_member_profile( int $parent_client_id, int $member_client_id, array $fields ) {
		$gated = self::household_gate_error();
		if ( $gated instanceof \WP_Error ) {
			return $gated;
		}

		if ( $parent_client_id <= 0 || $member_client_id <= 0 || $parent_client_id === $member_client_id || ! self::can_manage( $parent_client_id, $member_client_id ) ) {
			return new \WP_Error(
				'gg_not_household_member',
				__( 'That person is not a member of this household.', 'gather-grove-booking' ),
				[ 'status' => 403 ]
			);
		}

		$row = self::fetch_household_row( $member_client_id );
		if ( null === $row || null !== $row->user_id ) {
			// Linked adult (has a login) — they own their own profile.
			return new \WP_Error(
				'gg_member_not_editable',
				__( 'This member has their own account and manages their own details.', 'gather-grove-booking' ),
				[ 'status' => 409 ]
			);
		}

		$data    = [];
		$formats = [];

		foreach ( self::EDITABLE_MEMBER_FIELDS as $field ) {
			// Absent means "leave alone". Present-but-empty means "clear".
			if ( ! array_key_exists( $field, $fields ) ) {
				continue;
			}

			$raw = trim( (string) $fields[ $field ] );

			if ( 'name' === $field ) {
				// The one field with no empty state — a member must be callable
				// by something, and the roster renders this.
				if ( '' === $raw ) {
					return new \WP_Error(
						'gg_invalid_member_name',
						__( 'A name is required.', 'gather-grove-booking' ),
						[ 'status' => 400 ]
					);
				}
				$data['name'] = sanitize_text_field( $raw );
				$formats[]    = '%s';
				continue;
			}

			if ( 'date_of_birth' === $field ) {
				$clean = self::sanitize_dob( $raw );

				// sanitize_dob() returns '' for BOTH "cleared" and "malformed",
				// which would silently wipe a birthday on a typo. Only an empty
				// input means clear; anything unparseable is an error.
				if ( '' === $clean && '' !== $raw ) {
					return new \WP_Error(
						'gg_invalid_date_of_birth',
						__( 'Please enter the date of birth as YYYY-MM-DD.', 'gather-grove-booking' ),
						[ 'status' => 400 ]
					);
				}

				// A birth date in the future is a typo every time.
				if ( '' !== $clean && $clean > gmdate( 'Y-m-d' ) ) {
					return new \WP_Error(
						'gg_invalid_date_of_birth',
						__( 'That date is in the future — please check it.', 'gather-grove-booking' ),
						[ 'status' => 400 ]
					);
				}

				$data['date_of_birth'] = '' === $clean ? null : $clean;
				$formats[]             = '%s';
				// Same fact as `birthday` (My Account, admin profile, birthday
				// emails) — both columns always agree (rule 209).
				$data['birthday']      = $data['date_of_birth'];
				$formats[]             = '%s';
				$data['birth_month']   = BirthdayMonth::from_date( $clean );
				$formats[]             = '%d';
				continue;
			}

			$max = 'country' === $field ? 10 : ( 'phone' === $field ? 30 : ( 'zip' === $field ? 20 : ( 'city' === $field || 'state' === $field ? 100 : 200 ) ) );

			$data[ $field ] = '' === $raw ? null : substr( sanitize_text_field( $raw ), 0, $max );
			$formats[]      = '%s';
		}

		if ( ! $data ) {
			return new \WP_Error(
				'gg_nothing_to_update',
				__( 'No details were supplied to change.', 'gather-grove-booking' ),
				[ 'status' => 400 ]
			);
		}

		global $wpdb;

		$updated = $wpdb->update(
			DbTables::clients(),
			$data,
			[ 'id' => $member_client_id ],
			$formats,
			[ '%d' ]
		);

		if ( false === $updated ) {
			return new \WP_Error(
				'gg_member_update_failed',
				__( 'Saving those details failed. Please try again.', 'gather-grove-booking' ),
				[ 'status' => 500 ]
			);
		}

		Logger::info( 'ClientService: dependent profile updated', [
			'parent_client_id' => $parent_client_id,
			'member_client_id' => $member_client_id,
			'fields'           => array_keys( $data ),
		] );

		return true;
	}

	// ---------------------------------------------------------------------------
	// Adult invite/accept consent flow (Family Accounts Phase 4, spec §7).
	//
	// `link_existing_adult` links a client the payer/studio already knows without
	// consent. The invite flow is the self-serve, two-sided handshake: the payer
	// sends an invite to an email; the adult clicks the signed link, authenticates
	// as that email (registering first if brand-new), and only then joins the
	// household. A pending invite is stored in gg_household_invites; the accept
	// token is wp_hash(id | created_at | 'household_invite') — no token column.
	// ---------------------------------------------------------------------------

	/** Default invite lifetime, in days. */
	private const INVITE_EXPIRY_DAYS = 14;

	/**
	 * Generates the signed accept/decline token for an invite. Mirrors the
	 * approval/waitlist/email-verify pattern: binds to the immutable created_at
	 * so the token survives but invalidates if the row is replaced. Empty string
	 * on lookup failure.
	 */
	public static function generate_invite_token( int $invite_id ): string {
		if ( $invite_id <= 0 ) {
			return '';
		}
		$row = self::fetch_invite_row( $invite_id );
		if ( null === $row ) {
			return '';
		}
		return wp_hash( $invite_id . '|' . $row->created_at . '|household_invite' );
	}

	/**
	 * Creates a pending invite for an adult to join the payer's household. The
	 * adult need NOT already be a client — if no account exists yet they will
	 * register on accept (Phase 4 headline). When an account DOES exist, the
	 * upfront guards give a clear error rather than a dead-end on accept.
	 *
	 * is returned rather than duplicated, so "invite again" is a safe re-send.
	 *
	 * @return array<string,mixed>|\WP_Error The invite row shape on success, or
	 *         WP_Error (`gg_feature_gated` 403; `gg_invalid_invite` 400;
	 *         `gg_invalid_payer` 404; `gg_household_nesting` 409;
	 *         `gg_link_self` 409; `gg_already_in_household` 409;
	 *         `gg_member_other_household` 409; `gg_member_is_payer` 409;
	 *         `gg_invite_failed` 500).
	 */
	public static function invite_adult( int $parent_client_id, string $email, string $name = '' ) {
		$gated = self::household_gate_error();
		if ( $gated instanceof \WP_Error ) {
			return $gated;
		}

		global $wpdb;

		$email = strtolower( sanitize_email( trim( $email ) ) );
		$name  = sanitize_text_field( trim( $name ) );
		if ( $parent_client_id <= 0 || '' === $email || ! is_email( $email ) ) {
			return new \WP_Error(
				'gg_invalid_invite',
				__( 'A valid payer and the adult’s email are required.', 'gather-grove-booking' ),
				[ 'status' => 400 ]
			);
		}

		$parent = self::fetch_household_row( $parent_client_id );
		if ( null === $parent ) {
			return new \WP_Error(
				'gg_invalid_payer',
				__( 'The household payer could not be found.', 'gather-grove-booking' ),
				[ 'status' => 404 ]
			);
		}
		// One level deep (§8.4) — a member cannot invite their own members.
		if ( null !== $parent->household_parent_id ) {
			return new \WP_Error(
				'gg_household_nesting',
				__( 'A household member cannot invite other members.', 'gather-grove-booking' ),
				[ 'status' => 409 ]
			);
		}
		// Can't invite yourself.
		if ( strtolower( (string) self::client_primary_email( $parent_client_id ) ) === $email ) {
			return new \WP_Error(
				'gg_link_self',
				__( 'You cannot invite yourself to your own household.', 'gather-grove-booking' ),
				[ 'status' => 409 ]
			);
		}

		// If the email already maps to a client, surface a clear upfront error
		// for the dead-end cases (already linked / in another household / a payer).
		// A brand-new adult (no account) falls through and gets a pending invite.
		$user = get_user_by( 'email', $email );
		if ( $user ) {
			$target_id = self::get_or_create( (int) $user->ID );
			if ( $target_id === $parent_client_id ) {
				return new \WP_Error(
					'gg_link_self',
					__( 'You cannot invite yourself to your own household.', 'gather-grove-booking' ),
					[ 'status' => 409 ]
				);
			}
			$existing_parent = self::household_parent_of( $target_id );
			if ( $existing_parent === $parent_client_id ) {
				return new \WP_Error(
					'gg_already_in_household',
					__( 'That person is already a member of your household.', 'gather-grove-booking' ),
					[ 'status' => 409 ]
				);
			}
			if ( $existing_parent > 0 ) {
				return new \WP_Error(
					'gg_member_other_household',
					__( 'That person already belongs to another household.', 'gather-grove-booking' ),
					[ 'status' => 409 ]
				);
			}
			$owns = self::household_member_count( $target_id );
			if ( $owns > 0 ) {
				return new \WP_Error(
					'gg_member_is_payer',
					__( 'That person manages their own household and cannot be invited as a member.', 'gather-grove-booking' ),
					[ 'status' => 409 ]
				);
			}
		}

		// Reuse a live pending invite (idempotent re-send).
		$now      = current_time( 'mysql', true );
		$existing = $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM %i WHERE payer_client_id = %d AND email = %s AND status = 'pending' AND ( expires_at IS NULL OR expires_at > %s ) LIMIT 1",
			DbTables::household_invites(),
			$parent_client_id,
			$email,
			$now
		) );
		if ( $existing ) {
			return self::get_invite( (int) $existing );
		}

		$expires = gmdate( 'Y-m-d H:i:s', time() + ( self::INVITE_EXPIRY_DAYS * DAY_IN_SECONDS ) );
		$inserted = $wpdb->insert(
			DbTables::household_invites(),
			[
				'uuid'            => Uuid::generate(),
				'payer_client_id' => $parent_client_id,
				'email'           => $email,
				'invited_name'    => $name,
				'status'          => 'pending',
				'created_at'      => $now,
				'expires_at'      => $expires,
			],
			[ '%s', '%d', '%s', '%s', '%s', '%s', '%s' ]
		);
		if ( ! $inserted ) {
			Logger::error( 'ClientService: failed to create household invite', [
				'parent_client_id' => $parent_client_id,
				'error'            => $wpdb->last_error,
			] );
			return new \WP_Error(
				'gg_invite_failed',
				__( 'The invitation could not be created. Please try again.', 'gather-grove-booking' ),
				[ 'status' => 500 ]
			);
		}

		$invite_id = (int) $wpdb->insert_id;
		Logger::info( 'ClientService: household invite created', [
			'parent_client_id' => $parent_client_id,
			'invite_id'        => $invite_id,
		] );

		return self::get_invite( $invite_id );
	}

	/**
	 * Validates the signed token and links the accepting client into the inviting
	 * payer's household. The CALLER (controller) is responsible for resolving the
	 * accepting client from the logged-in user and for the "must be logged in /
	 * registered" gate — this method only completes the link once an identity is
	 * present, after re-confirming the accepter's email matches the invite.
	 *
	 * Returns a state string for the landing page:
	 *  - 'accepted'       — just linked (or already linked to this payer)
	 *  - 'already'        — invite was already accepted
	 *  - 'email_mismatch' — the logged-in user is not the invited email
	 *  - 'expired'        — past the accept window (row flipped to 'expired')
	 *  - 'cancelled'      — the payer cancelled the invite
	 *  - 'declined'       — the invite was declined
	 *  - 'conflict'       — couldn't link (now in another household / a payer)
	 *  - 'gated'          — the studio's family-accounts feature is unavailable
	 *  - 'invalid'        — bad token / unknown invite
	 */
	public static function accept_invite( int $invite_id, string $token, int $accepting_client_id ): string {
		if ( $invite_id <= 0 || '' === $token || $accepting_client_id <= 0 ) {
			return 'invalid';
		}

		$row = self::fetch_invite_row( $invite_id );
		if ( null === $row ) {
			return 'invalid';
		}

		$expected = wp_hash( $invite_id . '|' . $row->created_at . '|household_invite' );
		if ( ! hash_equals( $expected, $token ) ) {
			return 'invalid';
		}

		if ( 'accepted' === $row->status ) {
			return 'already';
		}
		if ( 'cancelled' === $row->status ) {
			return 'cancelled';
		}
		if ( 'declined' === $row->status ) {
			return 'declined';
		}
		if ( 'pending' !== $row->status ) {
			return 'invalid';
		}

		// Expiry — flip the row and report.
		if ( ! empty( $row->expires_at ) && $row->expires_at < current_time( 'mysql', true ) ) {
			self::set_invite_status( $invite_id, 'expired' );
			return 'expired';
		}

		// Linking is a management action — honour the install-wide gate.
		if ( ! self::household_enabled() ) {
			return 'gated';
		}

		// The payer must still be a top-level payer. Acceptance is deferred (up
		// to the expiry window), so the payer may have been linked into another
		// household since the invite was sent — completing the link now would
		// build a 2-level chain, violating the one-level-deep invariant (§8.4).
		if ( 0 !== self::household_parent_of( (int) $row->payer_client_id ) ) {
			return 'conflict';
		}

		// The accepter must be the invited email.
		$accepter_email = strtolower( (string) self::client_primary_email( $accepting_client_id ) );
		if ( '' === $accepter_email || $accepter_email !== strtolower( (string) $row->email ) ) {
			return 'email_mismatch';
		}

		$linked = self::attach_member( (int) $row->payer_client_id, $accepting_client_id );
		if ( $linked instanceof \WP_Error ) {
			return 'conflict';
		}

		self::set_invite_status( $invite_id, 'accepted', $accepting_client_id );
		Logger::info( 'ClientService: household invite accepted', [
			'invite_id'        => $invite_id,
			'parent_client_id' => (int) $row->payer_client_id,
			'member_client_id' => $accepting_client_id,
		] );

		return 'accepted';
	}

	/**
	 * Declines an invite via the signed token. No login required — controlling
	 * the inbox is enough to say "no" (declining grants nothing). Returns
	 * 'declined' on success, 'already' if it was already accepted/declined, or
	 * 'invalid' on a bad token / unknown invite.
	 */
	public static function decline_invite( int $invite_id, string $token ): string {
		if ( $invite_id <= 0 || '' === $token ) {
			return 'invalid';
		}
		$row = self::fetch_invite_row( $invite_id );
		if ( null === $row ) {
			return 'invalid';
		}
		$expected = wp_hash( $invite_id . '|' . $row->created_at . '|household_invite' );
		if ( ! hash_equals( $expected, $token ) ) {
			return 'invalid';
		}
		if ( in_array( $row->status, [ 'accepted', 'declined', 'cancelled', 'expired' ], true ) ) {
			return 'already';
		}
		self::set_invite_status( $invite_id, 'declined' );
		return 'declined';
	}

	/**
	 * Lists the payer's live (pending, unexpired) invites for the dashboard
	 * "Pending invites" section. Intentionally ungated read seam; the controller
	 * passes the resolved payer so a caller only ever sees their own.
	 *
	 * @return array<int, array<string,mixed>>
	 */
	public static function list_pending_invites( int $parent_client_id ): array {
		if ( $parent_client_id <= 0 ) {
			return [];
		}

		global $wpdb;

		$now  = current_time( 'mysql', true );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, email, invited_name, status, created_at, expires_at FROM %i WHERE payer_client_id = %d AND status = 'pending' AND ( expires_at IS NULL OR expires_at > %s ) ORDER BY created_at DESC",
			DbTables::household_invites(),
			$parent_client_id,
			$now
		) );

		if ( ! is_array( $rows ) ) {
			return [];
		}

		return array_map(
			static fn( $r ): array => [
				'id'           => (int) $r->id,
				'email'        => (string) $r->email,
				'invited_name' => (string) $r->invited_name,
				'status'       => (string) $r->status,
				'created_at'   => (string) $r->created_at,
				'expires_at'   => null === $r->expires_at ? '' : (string) $r->expires_at,
			],
			$rows
		);
	}

	/**
	 * Cancels a pending invite the payer owns (flips status to 'cancelled' — the
	 *
	 * @return true|\WP_Error
	 */
	public static function cancel_invite( int $parent_client_id, int $invite_id ) {
		$gated = self::household_gate_error();
		if ( $gated instanceof \WP_Error ) {
			return $gated;
		}

		$row = self::fetch_invite_row( $invite_id );
		if ( null === $row || (int) $row->payer_client_id !== $parent_client_id ) {
			return new \WP_Error(
				'gg_invite_not_found',
				__( 'That invitation could not be found.', 'gather-grove-booking' ),
				[ 'status' => 404 ]
			);
		}
		if ( 'pending' !== $row->status ) {
			return new \WP_Error(
				'gg_invite_not_pending',
				__( 'That invitation can no longer be cancelled.', 'gather-grove-booking' ),
				[ 'status' => 409 ]
			);
		}

		self::set_invite_status( $invite_id, 'cancelled' );
		return true;
	}

	/**
	 * Validates that a pending, unexpired invite belongs to the payer and returns
	 *
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function resend_invite( int $parent_client_id, int $invite_id ) {
		$gated = self::household_gate_error();
		if ( $gated instanceof \WP_Error ) {
			return $gated;
		}

		$row = self::fetch_invite_row( $invite_id );
		if ( null === $row || (int) $row->payer_client_id !== $parent_client_id ) {
			return new \WP_Error(
				'gg_invite_not_found',
				__( 'That invitation could not be found.', 'gather-grove-booking' ),
				[ 'status' => 404 ]
			);
		}
		if ( 'pending' !== $row->status || ( ! empty( $row->expires_at ) && $row->expires_at < current_time( 'mysql', true ) ) ) {
			return new \WP_Error(
				'gg_invite_not_pending',
				__( 'That invitation is no longer active. Send a new one instead.', 'gather-grove-booking' ),
				[ 'status' => 409 ]
			);
		}

		// Refresh the window so the re-sent link gets a full lifetime (the token
		// is bound to created_at, not expires_at, so it stays valid).
		global $wpdb;
		$wpdb->update(
			DbTables::household_invites(),
			[ 'expires_at' => gmdate( 'Y-m-d H:i:s', time() + ( self::INVITE_EXPIRY_DAYS * DAY_IN_SECONDS ) ) ],
			[ 'id' => $invite_id ],
			[ '%s' ],
			[ '%d' ]
		);

		return self::get_invite( $invite_id );
	}

	/**
	 * Returns the full invite row as an array for the email + landing controller,
	 * or null when unknown. Intentionally ungated read seam — the caller verifies
	 * ownership / token as appropriate.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function get_invite( int $invite_id ): ?array {
		$row = self::fetch_invite_row( $invite_id );
		if ( null === $row ) {
			return null;
		}
		return [
			'id'                 => (int) $row->id,
			'payer_client_id'    => (int) $row->payer_client_id,
			'email'              => (string) $row->email,
			'invited_name'       => (string) $row->invited_name,
			'status'             => (string) $row->status,
			'created_at'         => (string) $row->created_at,
			'expires_at'         => null === $row->expires_at ? '' : (string) $row->expires_at,
			'accepted_client_id' => null === $row->accepted_client_id ? 0 : (int) $row->accepted_client_id,
		];
	}

	/** Fetches a raw invite row, or null when unknown. */
	private static function fetch_invite_row( int $invite_id ): ?\stdClass {
		if ( $invite_id <= 0 ) {
			return null;
		}
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT id, payer_client_id, email, invited_name, status, created_at, expires_at, accepted_client_id FROM %i WHERE id = %d LIMIT 1",
			DbTables::household_invites(),
			$invite_id
		) );
		return $row instanceof \stdClass ? $row : null;
	}

	/** Flips an invite's status (and stamps acceptance when accepting). */
	private static function set_invite_status( int $invite_id, string $status, int $accepted_client_id = 0 ): void {
		global $wpdb;
		$data    = [ 'status' => $status ];
		$formats = [ '%s' ];
		if ( 'accepted' === $status ) {
			$data['accepted_at']        = current_time( 'mysql', true );
			$data['accepted_client_id'] = $accepted_client_id;
			$formats[]                  = '%s';
			$formats[]                  = '%d';
		}
		$wpdb->update( DbTables::household_invites(), $data, [ 'id' => $invite_id ], $formats, [ '%d' ] );
	}

	/**
	 * Resolves a client's OWN deliverable email (WP user first, then the stored
	 * gg_clients copy). Distinct from `deliverable_email`, which walks to the
	 * payer for login-less dependents — here we want only the client's own
	 * address (for invite identity matching). Returns '' when none.
	 */
	private static function client_primary_email( int $client_id ): string {
		if ( $client_id <= 0 ) {
			return '';
		}
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT user_id, email FROM %i WHERE id = %d LIMIT 1",
			DbTables::clients(),
			$client_id
		) );
		if ( null === $row ) {
			return '';
		}
		if ( ! empty( $row->user_id ) ) {
			$user = get_userdata( (int) $row->user_id );
			if ( $user && is_email( $user->user_email ) ) {
				return $user->user_email;
			}
		}
		return ! empty( $row->email ) && is_email( (string) $row->email ) ? (string) $row->email : '';
	}

	/**
	 * Returns a `gg_feature_gated` (403) WP_Error when the family-accounts gate
	 * is closed, or null when the management action may proceed. Centralises the
	 * gate check shared by the household mutators.
	 *
	 * @return \WP_Error|null
	 */
	private static function household_gate_error() {
		if ( self::household_enabled() ) {
			return null;
		}
		// Neutral wording — this branch ships in the free build, where
		
		return new \WP_Error(
			'gg_feature_gated',
			__( 'Family & Household Accounts is not enabled on this site.', 'gather-grove-booking' ),
			[ 'status' => 403 ]
		);
	}

	/**
	 * Fetches the minimal household fields for a client row, or null when the
	 * id is unknown. household_parent_id is returned as-is (null or a string id
	 * from $wpdb) so callers can distinguish self-owned from member rows.
	 */
	private static function fetch_household_row( int $client_id ): ?\stdClass {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT id, user_id, household_parent_id FROM %i WHERE id = %d LIMIT 1",
			DbTables::clients(),
			$client_id
		) );

		return $row instanceof \stdClass ? $row : null;
	}

	/**
	 * Validates a 'Y-m-d' date string, returning it normalised or '' when
	 * invalid. Used for the optional dependent date-of-birth.
	 */
	private static function sanitize_dob( string $dob ): string {
		$dob = trim( $dob );
		if ( '' === $dob ) {
			return '';
		}
		$dt = \DateTime::createFromFormat( 'Y-m-d', $dob );
		if ( ! $dt || $dt->format( 'Y-m-d' ) !== $dob ) {
			return '';
		}
		return $dob;
	}
}
