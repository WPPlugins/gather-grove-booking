<?php
/**
 * REST controller for frontend authentication.
 *
 * Routes:
 *   POST /gather-grove/v1/auth/login
 *
 * Used by the Gather Grove Login widget to authenticate users without a
 * full page reload. Returns a role-resolved redirect URL so the JS can
 * navigate to the right destination (Instructor Dashboard / My Account
 * / wp-admin) per LoginRedirectService — single source of truth, no
 * client-side role logic.
 *
 * REST nonce is automatic per rule 13 (X-WP-Nonce: wp_create_nonce('wp_rest')
 * sent by the frontend; WP verifies before this callback runs). Rate-limited
 * by IP to slow brute-force attempts.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\REST\Controllers;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Notifications\MagicLinkEmail;
use GatherGrove\Booking\Services\ClientService;
use GatherGrove\Booking\Services\LoginRedirectService;
use GatherGrove\Booking\Services\PluginAccounts;
use GatherGrove\Booking\Services\TwoFactorLogin;
use GatherGrove\Booking\Utilities\LabelHelper;
use GatherGrove\Core\Auth\MagicLink;
use GatherGrove\Core\Support\ClientIp;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_User;

final class AuthController {

	private const NAMESPACE = 'gather-grove/v1';

	// Rate-limit thresholds. Per IP, sliding 5-minute window. Tuned generous
	// enough not to lock out a legitimate user fat-fingering their password
	// 4-5 times but tight enough to make credential-stuffing impractical
	// from a single source.
	private const RL_MAX_ATTEMPTS = 8;
	private const RL_WINDOW_SECS  = 300;

	// The error code core's `Security\LoginThrottle` (gather-grove-core
	// 0.65.0) returns from `wp_signon()` when an address has failed too many
	// logins. A literal, not the class constant: the vendored core may predate
	// the class, and a studio's own security plugin can be the one refusing.
	private const CORE_LOCKOUT_CODE = 'gg_too_many_login_attempts';

	// Token partition for \GatherGrove\Core\Auth\MagicLink (ADR 0013) — a
	// token minted by this surface can never be consumed by another (.io glue,
	// Communities invites, …) and vice versa.
	private const MAGIC_CONTEXT = 'booking';

	// A magic link is a bearer credential that mints a full session, so it
	// lives minutes, not the core 24h default: long enough to arrive by email
	// and be clicked, short enough that a forwarded/archived/briefly-exposed
	// inbox is not a day-long open door. Applied via the core TTL filter so
	// mint AND verify agree (the stateless timestamp check reads the same TTL).
	private const MAGIC_TTL = 15 * MINUTE_IN_SECONDS;

	/**
	 * The optional page a login or sign-up was FOR.
	 *
	 * Sent by the Login widget from its own `?redirect_to=` (a Communities
	 * invite, any "sign in to continue" link). Only cleaned here —
	 * LoginRedirectService::resolve_for_request() decides whether it is safe
	 * to honour, and ignores it when it is not.
	 *
	 * @return array<string, mixed>
	 */
	private static function redirect_to_arg(): array {
		return [
			'required'          => false,
			'default'           => '',
			'sanitize_callback' => 'esc_url_raw',
			'validate_callback' => static function ( $value ): bool {
				return is_string( $value ) && strlen( $value ) <= 2048;
			},
		];
	}

	public function register_routes(): void {
		// Shorten the magic-link lifetime for THIS context only (registered on
		// every REST request, so both the mint and the verify/consume request
		// see the same window).
		add_filter( 'gather_grove/auth/magic_link_ttl', [ $this, 'filter_magic_ttl' ], 10, 2 );

		register_rest_route( self::NAMESPACE, '/auth/login', [
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'login' ],
				'permission_callback' => '__return_true',
				'args'                => [
					// Field is still named 'email' for back-compat with the
					// frontend JS payload contract. Accepts either an email
					// address or a WP username — the handler tries email
					// first, then user_login. Sanitize as text so a username
					// containing dots/underscores survives intact (sanitize_email
					// would mangle them).
					'email'    => [
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => static function ( $value ): bool {
							return is_string( $value ) && '' !== trim( $value ) && strlen( $value ) <= 256;
						},
					],
					'password' => [
						'required'          => true,
						// Passwords aren't sanitized — that would mangle
						// legitimate special characters. WP hashes the raw
						// input. Length-cap to defend against memory-DoS
						// via a multi-megabyte 'password'.
						'validate_callback' => static function ( $value ): bool {
							return is_string( $value ) && '' !== $value && strlen( $value ) <= 4096;
						},
					],
					'remember' => [
						'required'          => false,
						'default'           => false,
						'sanitize_callback' => static function ( $value ): bool {
							return ! empty( $value ) && 'false' !== $value && '0' !== $value;
						},
					],
					'redirect_to' => self::redirect_to_arg(),
					// The second step of a two-factor sign-in (rule 244): the
					// authenticator or recovery code, sent with the password
					// again once the first answer was gg_two_factor_required.
					'two_factor_code' => [
						'required'          => false,
						'default'           => '',
						'sanitize_callback' => static function ( $value ): string {
							return TwoFactorLogin::clean_code( (string) $value );
						},
						'validate_callback' => static function ( $value ): bool {
							return is_string( $value ) && strlen( $value ) <= 64;
						},
					],
				],
			],
		] );

		register_rest_route( self::NAMESPACE, '/auth/register', [
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'register' ],
				'permission_callback' => '__return_true',
				'args'                => [
					'name'     => [
						'required'          => false,
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => static function ( $value ): bool {
							return is_string( $value ) && strlen( $value ) <= 200;
						},
					],
					'email'    => [
						'required'          => true,
						'sanitize_callback' => 'sanitize_email',
						'validate_callback' => static function ( $value ): bool {
							return is_string( $value ) && '' !== trim( $value ) && false !== filter_var( $value, FILTER_VALIDATE_EMAIL );
						},
					],
					'password' => [
						'required'          => true,
						// Not sanitized — WP hashes the raw input; sanitizing would
						// mangle legitimate special characters. Length-capped to
						// defend against memory-DoS via a multi-megabyte value.
						'validate_callback' => static function ( $value ): bool {
							return is_string( $value ) && '' !== $value && strlen( $value ) <= 4096;
						},
					],
					'phone'    => [
						'required'          => false,
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => static function ( $value ): bool {
							return is_string( $value ) && strlen( $value ) <= 30;
						},
					],
					'redirect_to' => self::redirect_to_arg(),
				],
			],
		] );

		register_rest_route( self::NAMESPACE, '/auth/reset-request', [
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'reset_request' ],
				'permission_callback' => '__return_true',
				'args'                => [
					'email' => [
						'required'          => true,
						'sanitize_callback' => 'sanitize_email',
						'validate_callback' => static function ( $value ): bool {
							return is_string( $value ) && '' !== trim( $value ) && false !== filter_var( $value, FILTER_VALIDATE_EMAIL );
						},
					],
				],
			],
		] );

		register_rest_route( self::NAMESPACE, '/auth/reset', [
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'reset' ],
				'permission_callback' => '__return_true',
				'args'                => [
					'key'      => [
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => static function ( $value ): bool {
							return is_string( $value ) && '' !== $value && strlen( $value ) <= 256;
						},
					],
					'login'    => [
						'required'          => true,
						'sanitize_callback' => 'sanitize_user',
						'validate_callback' => static function ( $value ): bool {
							return is_string( $value ) && '' !== $value && strlen( $value ) <= 256;
						},
					],
					'password' => [
						'required'          => true,
						'validate_callback' => static function ( $value ): bool {
							return is_string( $value ) && '' !== $value && strlen( $value ) <= 4096;
						},
					],
				],
			],
		] );

		// Magic-link sign-in (ADR 0013). Request endpoint: guest-write, so
		// honeypot + IP rate limit are mandatory (ecosystem-conventions §5)
		// and the response is uniformly generic (the reset_request posture —
		// no account-existence leak in body, status, or message).
		register_rest_route( self::NAMESPACE, '/auth/magic-request', [
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'magic_request' ],
				'permission_callback' => '__return_true',
				'args'                => [
					'email'   => [
						'required'          => true,
						'sanitize_callback' => 'sanitize_email',
						'validate_callback' => static function ( $value ): bool {
							return is_string( $value ) && false !== filter_var( $value, FILTER_VALIDATE_EMAIL ) && strlen( $value ) <= 256;
						},
					],
					// Honeypot. Real visitors never see the field; a value
					// here means a bot filled every input it found.
					'website' => [
						'required'          => false,
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					],
				],
			],
		] );

		// The link itself. GET renders the scanner-safe interstitial and
		// consumes NOTHING (email security scanners pre-fetch every link —
		// the 2026-07-12 lesson, see BookingApprovalController); the human's
		// POST is what consumes the token and starts the session. Auth is the
		// signed token; both methods render HTML / redirect, never JSON.
		register_rest_route( self::NAMESPACE, '/auth/magic', [
			[
				'methods'             => 'GET, POST',
				'callback'            => [ $this, 'magic' ],
				'permission_callback' => '__return_true',
				'args'                => [
					'e' => [
						'required'          => true,
						'sanitize_callback' => 'sanitize_email',
					],
					't' => [
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
					'k' => [
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					],
				],
			],
		] );

		// Email verification (v0.7.64). GET-only — the link arrives via email,
		// so the user just clicks. Auth happens via the signed token; no
		// logged-in user required. Returns an HTML landing page (same pattern
		// as BookingApprovalController) rather than JSON because the immediate
		// consumer is a browser, not an API client.
		register_rest_route( self::NAMESPACE, '/verify-email', [
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'verify_email' ],
				'permission_callback' => '__return_true',
				'args'                => [
					'id'    => [
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
					'token' => [
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					],
				],
			],
		] );
	}

	/**
	 * POST /gather-grove/v1/auth/login
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function login( WP_REST_Request $request ) {
		// Already authenticated? Reject — the caller should refresh / use
		// the logged-in panel. Prevents accidentally re-signing-in as a
		// different account on the same browser.
		if ( is_user_logged_in() ) {
			return new WP_Error(
				'gg_already_logged_in',
				__( 'You are already logged in.', 'gather-grove-booking' ),
				[ 'status' => 409 ]
			);
		}

		// --- Rate limit by IP. Sliding window via transient. ----------------
		$ip_hash       = ClientIp::bucket();
		$transient_key = 'gather_grove_login_rl_' . $ip_hash;
		$attempts      = (int) get_transient( $transient_key );

		if ( $attempts >= self::RL_MAX_ATTEMPTS ) {
			return new WP_Error(
				'gg_login_rate_limited',
				__( 'Too many login attempts. Please wait a few minutes and try again.', 'gather-grove-booking' ),
				[ 'status' => 429 ]
			);
		}

		// --- Resolve identifier → WP_User. The 'email' param is named for ---
		// back-compat but accepts either an email address or a username
		// (instructors who run InstructorSetupService::complete() can choose
		// a username distinct from their email). Try email lookup first
		// when the value looks like an email; fall back to user_login.
		// If no user exists we still increment the attempt counter (don't
		// leak account existence via timing).
		$identifier = (string) $request->get_param( 'email' );
		$pass       = (string) $request->get_param( 'password' );
		$rem        = (bool) $request->get_param( 'remember' );

		$user = false;
		if ( false !== filter_var( $identifier, FILTER_VALIDATE_EMAIL ) ) {
			$user = get_user_by( 'email', $identifier );
		}
		if ( ! ( $user instanceof WP_User ) ) {
			$user = get_user_by( 'login', $identifier );
		}

		$two_factor_code = (string) $request->get_param( 'two_factor_code' );
		if ( '' !== $two_factor_code ) {
			TwoFactorLogin::supply_code( $two_factor_code );
		}

		$signon_result = wp_signon( [
			'user_login'    => $user instanceof WP_User ? $user->user_login : $identifier,
			'user_password' => $pass,
			'remember'      => $rem,
		], is_ssl() );

		if ( '' !== $two_factor_code ) {
			TwoFactorLogin::clear();
		}

		// Increment attempts BEFORE returning to make rate limiting
		// consistent regardless of success/failure (a successful login
		// from a brute-force run still costs the attacker a slot).
		set_transient( $transient_key, $attempts + 1, self::RL_WINDOW_SECS );

		if ( is_wp_error( $signon_result ) ) {
			// 🐛 Core's failed-login lock refuses a locked address even with
			// the RIGHT password. Folded into the generic message below, a
			// member who typed their password correctly was told it was
			// wrong — and reset it for nothing. Say what is really going on,
			// with this endpoint's own rate-limit wording. The lock answers
			// the same way whatever password was sent, so this reveals
			// nothing about the account.
			if ( self::CORE_LOCKOUT_CODE === $signon_result->get_error_code() ) {
				return new WP_Error(
					'gg_login_rate_limited',
					__( 'Too many login attempts. Please wait a few minutes and try again.', 'gather-grove-booking' ),
					[ 'status' => 429 ]
				);
			}

			// 🐛 A two-factor plugin (Wordfence on HVIA, 2026-11-06) refuses a
			// RIGHT password that came without a code. Folded into the generic
			// message, staff were told their password was wrong and had no
			// way to type the code. Rule 244: ask for the code instead. The
			// 2FA plugin only answers this way once the password is right, as
			// wp-login.php's own code prompt does.
			$two_factor = $this->two_factor_error( $signon_result, (string) $request->get_param( 'redirect_to' ) );
			if ( null !== $two_factor ) {
				return $two_factor;
			}

			// Normalise WP's specific error codes into a single generic
			// message so we don't tell an attacker "username doesn't
			// exist" vs. "wrong password". Studios who actually want
			// per-error messaging can change this later.
			return new WP_Error(
				'gg_login_failed',
				__( 'Invalid username or password.', 'gather-grove-booking' ),
				[ 'status' => 401 ]
			);
		}

		if ( ! ( $signon_result instanceof WP_User ) ) {
			return new WP_Error(
				'gg_login_failed',
				__( 'Invalid username or password.', 'gather-grove-booking' ),
				[ 'status' => 401 ]
			);
		}

		// Successful login. Clear the rate limit slot so subsequent
		// legitimate logins from this IP start fresh.
		delete_transient( $transient_key );

		$redirect_url = LoginRedirectService::resolve_for_request( (int) $signon_result->ID, (string) $request->get_param( 'redirect_to' ) );

		return new WP_REST_Response( [
			'success'      => true,
			'redirect_url' => $redirect_url,
			'user'         => [
				'id'           => (int) $signon_result->ID,
				'display_name' => $signon_result->display_name,
				'first_name'   => (string) get_user_meta( $signon_result->ID, 'first_name', true ),
			],
		], 200 );
	}

	/**
	 * The answer for a signon refused by a two-factor plugin, or null when
	 * the refusal is not about two-factor (rule 244).
	 *
	 * `login_url` is wp-login.php, which runs the 2FA plugin's own prompt: the
	 * way through when the code step on our form can't be used.
	 */
	private function two_factor_error( WP_Error $error, string $redirect_to ): ?WP_Error {
		$state = TwoFactorLogin::state( $error );
		if ( '' === $state ) {
			return null;
		}

		$login_url = wp_login_url( '' !== $redirect_to ? $redirect_to : '' );

		if ( TwoFactorLogin::SETUP === $state ) {
			return new WP_Error(
				'gg_two_factor_setup_required',
				sprintf(
					/* translators: %s: "the studio", or the business's name. */
					__( 'Your account needs two-factor login, and it isn’t set up yet. Please contact %s.', 'gather-grove-booking' ),
					LabelHelper::studio_ref( 'the' )
				),
				[ 'status' => 403 ]
			);
		}

		if ( TwoFactorLogin::INVALID === $state ) {
			return new WP_Error(
				'gg_two_factor_invalid',
				__( 'That code didn’t work. Check your authenticator app and try again.', 'gather-grove-booking' ),
				[
					'status'     => 401,
					'two_factor' => true,
					'login_url'  => $login_url,
				]
			);
		}

		return new WP_Error(
			'gg_two_factor_required',
			__( 'Enter the code from your authenticator app to finish signing in.', 'gather-grove-booking' ),
			[
					'status'     => 401,
					'two_factor' => true,
					'login_url'  => $login_url,
				]
		);
	}

	/**
	 * POST /gather-grove/v1/auth/register
	 *
	 * In-modal self-registration (rule 148 register state). Creates a
	 * gg_client account from a name / email / chosen-password trio and signs
	 * the visitor in immediately so the gate they came from re-evaluates as
	 * authenticated on reload. The plugin manages its own client accounts
	 * (the same way guest booking already creates WP users), so this does NOT
	 * require WordPress's "Anyone can register" option to be enabled.
	 *
	 * Returns the same shape as login() on success (success + redirect_url +
	 * user) so the frontend's onSuccess path is identical for both flows.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function register( WP_REST_Request $request ) {
		if ( is_user_logged_in() ) {
			return new WP_Error(
				'gg_already_logged_in',
				__( 'You are already logged in.', 'gather-grove-booking' ),
				[ 'status' => 409 ]
			);
		}

		// --- Rate limit by IP. Sliding window via transient. ----------------
		$ip_hash       = ClientIp::bucket();
		$transient_key = 'gather_grove_register_rl_' . $ip_hash;
		$attempts      = (int) get_transient( $transient_key );

		if ( $attempts >= self::RL_MAX_ATTEMPTS ) {
			return new WP_Error(
				'gg_register_rate_limited',
				__( 'Too many sign-up attempts. Please wait a few minutes and try again.', 'gather-grove-booking' ),
				[ 'status' => 429 ]
			);
		}

		// Count the attempt up-front (mirrors login()) so a scripted
		// registration run still costs a slot regardless of outcome.
		set_transient( $transient_key, $attempts + 1, self::RL_WINDOW_SECS );

		$email    = (string) $request->get_param( 'email' );
		$password = (string) $request->get_param( 'password' );
		$name     = (string) $request->get_param( 'name' );
		$phone    = trim( (string) $request->get_param( 'phone' ) );

		// Minimum 8 chars to match WP's default + the reset endpoint floor.
		if ( strlen( $password ) < 8 ) {
			return new WP_Error(
				'gg_register_password_too_short',
				__( 'Password must be at least 8 characters.', 'gather-grove-booking' ),
				[ 'status' => 400 ]
			);
		}

		// Phone gate (booking.require_phone, default on — server-enforced; the
		// register form mirrors it client-side). Studios use the number to reach
		// participants about cancellations.
		if ( SettingsManager::get( 'booking.require_phone', true ) && '' === $phone ) {
			return new WP_Error(
				'gg_register_phone_required',
				__( 'Please enter a phone number.', 'gather-grove-booking' ),
				[ 'status' => 400 ]
			);
		}

		$user_id = ClientService::create_self_registered( $email, $password, $name, $phone );

		if ( is_wp_error( $user_id ) ) {
			$status = 'gg_register_email_exists' === $user_id->get_error_code() ? 409 : 400;
			return new WP_Error(
				$user_id->get_error_code(),
				$user_id->get_error_message(),
				[ 'status' => $status ]
			);
		}

		// Sign in immediately. Fires wp_login → ClientService::on_wp_login()
		// (guest convert no-op + passive email verification, rule 129).
		$user   = get_userdata( (int) $user_id );
		$signon = $user instanceof WP_User
			? wp_signon(
				[
					'user_login'    => $user->user_login,
					'user_password' => $password,
					'remember'      => true,
				],
				is_ssl()
			)
			: new WP_Error( 'gg_register_user_missing', __( 'Account creation failed.', 'gather-grove-booking' ) );

		if ( is_wp_error( $signon ) || ! ( $signon instanceof WP_User ) ) {
			// Account exists but the auto-login failed (rare — e.g. a security
			// plugin blocking wp_signon). The visitor can sign in with the
			// credentials they just chose.
			return new WP_Error(
				'gg_register_login_failed',
				__( 'Your account was created. Please log in to continue.', 'gather-grove-booking' ),
				[ 'status' => 500 ]
			);
		}

		// Success — clear the rate-limit slot so the new client isn't
		// throttled on their very next action from the same IP.
		delete_transient( $transient_key );

		$redirect_url = LoginRedirectService::resolve_for_request( (int) $signon->ID, (string) $request->get_param( 'redirect_to' ) );

		return new WP_REST_Response( [
			'success'      => true,
			'redirect_url' => $redirect_url,
			'user'         => [
				'id'           => (int) $signon->ID,
				'display_name' => $signon->display_name,
				'first_name'   => (string) get_user_meta( $signon->ID, 'first_name', true ),
			],
		], 201 );
	}

	/**
	 * POST /gather-grove/v1/auth/reset-request
	 *
	 * Step 1 of the password-reset flow. Accepts an email address and, if
	 * it matches a real account, triggers WP's `retrieve_password()` which
	 * generates a reset key + sends the branded reset email (per Plugin's
	 * retrieve_password_message filter).
	 *
	 * Always returns the same generic success response regardless of
	 * whether the email matched — this prevents account-existence
	 * enumeration via timing or response body. Studios concerned about UX
	 * around mistyped emails should rely on the user re-trying after not
	 * receiving the email.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function reset_request( WP_REST_Request $request ) {
		$ip_hash       = ClientIp::bucket();
		$transient_key = 'gather_grove_reset_rl_' . $ip_hash;
		$attempts      = (int) get_transient( $transient_key );

		if ( $attempts >= self::RL_MAX_ATTEMPTS ) {
			return new WP_Error(
				'gg_reset_rate_limited',
				__( 'Too many reset requests. Please wait a few minutes and try again.', 'gather-grove-booking' ),
				[ 'status' => 429 ]
			);
		}

		$email = (string) $request->get_param( 'email' );
		$user  = get_user_by( 'email', $email );

		set_transient( $transient_key, $attempts + 1, self::RL_WINDOW_SECS );

		// Generic success response — don't leak account existence.
		$generic_response = new WP_REST_Response( [
			'success' => true,
			'message' => __( 'If an account exists for that email, a reset link has been sent.', 'gather-grove-booking' ),
		], 200 );

		if ( ! ( $user instanceof WP_User ) ) {
			return $generic_response;
		}

		// WP's retrieve_password() handles key generation + mail dispatch.
		// It accepts the user_login. Returns true on success, WP_Error on
		// failure — we don't surface the failure to the caller (still the
		// same generic response) so account existence isn't leaked.
		retrieve_password( $user->user_login );

		return $generic_response;
	}

	/**
	 * POST /gather-grove/v1/auth/reset
	 *
	 * Step 2 of the password-reset flow. Accepts the reset key + user_login
	 * + new password, validates the key, saves the password.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function reset( WP_REST_Request $request ) {
		$ip_hash       = ClientIp::bucket();
		$transient_key = 'gather_grove_reset_rl_' . $ip_hash;
		$attempts      = (int) get_transient( $transient_key );

		if ( $attempts >= self::RL_MAX_ATTEMPTS ) {
			return new WP_Error(
				'gg_reset_rate_limited',
				__( 'Too many reset attempts. Please wait a few minutes and try again.', 'gather-grove-booking' ),
				[ 'status' => 429 ]
			);
		}

		$key      = (string) $request->get_param( 'key' );
		$login    = (string) $request->get_param( 'login' );
		$password = (string) $request->get_param( 'password' );

		set_transient( $transient_key, $attempts + 1, self::RL_WINDOW_SECS );

		// Validate the reset key against the user account. Returns WP_User
		// on success, WP_Error on failure (expired, invalid, mismatched).
		$user = check_password_reset_key( $key, $login );

		if ( is_wp_error( $user ) ) {
			return new WP_Error(
				'gg_reset_invalid_key',
				__( 'This password reset link is invalid or has expired. Please request a new one.', 'gather-grove-booking' ),
				[ 'status' => 400 ]
			);
		}

		// Minimum 8 chars to match WordPress's default. Studios who want
		// stricter rules can use a security plugin to add a password_*
		// filter; this is just the floor.
		if ( strlen( $password ) < 8 ) {
			return new WP_Error(
				'gg_reset_password_too_short',
				__( 'Password must be at least 8 characters.', 'gather-grove-booking' ),
				[ 'status' => 400 ]
			);
		}

		// reset_password() updates the user, fires actions, clears reset
		// key, and (by default) signs the user out of all other sessions.
		reset_password( $user, $password );

		// Successful reset — clear the rate limit slot so the user can
		// log in immediately on the same IP.
		delete_transient( $transient_key );

		return new WP_REST_Response( [
			'success' => true,
			'message' => __( 'Your password has been reset. You can now log in with your new password.', 'gather-grove-booking' ),
		], 200 );
	}

	// ---------------------------------------------------------------------------
	// Magic-link sign-in (ADR 0013)
	// ---------------------------------------------------------------------------

	/**
	 * Clamp the magic-link TTL to {@see self::MAGIC_TTL} for this surface's
	 * context, leaving other contexts (and the core default) untouched.
	 *
	 * @param int    $ttl     The TTL the core engine proposes.
	 * @param string $context The token context being minted/verified.
	 * @return int
	 */
	public function filter_magic_ttl( $ttl, $context ): int {
		return self::MAGIC_CONTEXT === $context ? self::MAGIC_TTL : (int) $ttl;
	}

	/**
	 * Whether passwordless sign-in must be refused for this account. A magic
	 * link proves only mailbox control, so it is for members: never for site
	 * admins (`manage_options`), never for staff — any Gather Grove role but
	 * Client, or a staff capability (`PluginAccounts::is_staff_account()`:
	 * instructors, front desk, managers, directors, gg_admin, editors) — and
	 * never for an account a 2FA plugin protects
	 * (`TwoFactorLogin::protects()`), which a link would walk around. These
	 * accounts sign in with their password (and code).
	 */
	private function refuses_magic_link( WP_User $user ): bool {
		return PluginAccounts::refuses_mailbox_sign_in( $user );
	}

	/**
	 * POST /gather-grove/v1/auth/magic-request
	 *
	 * Mints a one-time sign-in link and mails it. Policy comes from
	 * `general.magic_login` (server truth — the Login widget only presents
	 * what this allows): 'members' sends to existing accounts only, 'anyone'
	 * sends to unknown emails too (the account is created at the CLICK, never
	 * here — no ghost accounts, no enumeration surface), 'off' refuses.
	 *
	 * Every branch — off, honeypot, throttled, unknown email, sent — returns
	 * the IDENTICAL generic 200. The only place copy may differentiate is
	 * inside the mailbox, which only its owner reads.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function magic_request( WP_REST_Request $request ) {
		// --- Rate limit by IP. Sliding window via transient. ----------------
		$ip_hash       = ClientIp::bucket();
		$transient_key = 'gather_grove_magic_rl_' . $ip_hash;
		$attempts      = (int) get_transient( $transient_key );

		if ( $attempts >= self::RL_MAX_ATTEMPTS ) {
			return new WP_Error(
				'gg_magic_rate_limited',
				__( 'Too many requests. Please wait a few minutes and try again.', 'gather-grove-booking' ),
				[ 'status' => 429 ]
			);
		}

		set_transient( $transient_key, $attempts + 1, self::RL_WINDOW_SECS );

		$generic_response = new WP_REST_Response( [
			'success' => true,
			'message' => __( 'If that email can sign in here, a link is on its way. It works once, within 15 minutes.', 'gather-grove-booking' ),
		], 200 );

		// Honeypot tripped, feature off — same generic body, nothing sent.
		if ( '' !== (string) $request->get_param( 'website' ) ) {
			return $generic_response;
		}

		$policy = (string) SettingsManager::get( 'general.magic_login', 'members' );
		if ( ! in_array( $policy, [ 'members', 'anyone' ], true ) ) {
			return $generic_response;
		}

		$email = (string) $request->get_param( 'email' );
		$user  = get_user_by( 'email', $email );

		if ( ! ( $user instanceof WP_User ) && 'anyone' !== $policy ) {
			return $generic_response;
		}

		// Never mint a passwordless link into an admin, staff or 2FA-protected
		// account: a magic link proves only mailbox control, and a staff mailbox
		// that is forwarded, shared, or briefly compromised must not yield a
		// staff session without the password and code. These accounts sign in
		// the ordinary way. Same generic body, so this is not an
		// is-this-staff oracle.
		if ( $user instanceof WP_User && $this->refuses_magic_link( $user ) ) {
			return $generic_response;
		}

		// Per-email send throttle (the engine opens the window when it says
		// "not throttled", so this sits last — ask only when about to send).
		if ( MagicLink::throttled( $email, self::MAGIC_CONTEXT ) ) {
			return $generic_response;
		}

		$minted = MagicLink::mint( $email, self::MAGIC_CONTEXT );

		$link_url = add_query_arg(
			[
				'e' => rawurlencode( strtolower( $email ) ),
				't' => (string) $minted['ts'],
				'k' => rawurlencode( $minted['token'] ),
			],
			rest_url( 'gather-grove/booking/v1/auth/magic' )
		);

		( new MagicLinkEmail( $email, $link_url, $user instanceof WP_User ? $user : null ) )->send();

		return $generic_response;
	}

	/**
	 * GET|POST /gather-grove/v1/auth/magic
	 *
	 * The link itself. GET verifies only and renders the confirm interstitial
	 * — a scanner pre-fetch consumes nothing. POST consumes the token, signs
	 * the visitor in (creating the account first under the 'anyone' policy),
	 * and redirects. Renders HTML / issues a redirect and exits — the REST
	 * serializer never wraps this (the verify_email() precedent).
	 */
	public function magic( WP_REST_Request $request ): void {
		$email = strtolower( (string) $request->get_param( 'e' ) );
		$ts    = (int) $request->get_param( 't' );
		$token = (string) $request->get_param( 'k' );

		$policy = (string) SettingsManager::get( 'general.magic_login', 'members' );
		if ( ! in_array( $policy, [ 'members', 'anyone' ], true ) ) {
			// Feature turned off after the link went out — treat as expired.
			$this->render_magic_landing( 'expired' );
			exit;
		}

		$is_post = 'POST' === strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) );

		if ( ! $is_post ) {
			$status = MagicLink::verify( $email, $ts, $token, self::MAGIC_CONTEXT );

			if ( 'valid' === $status ) {
				$this->render_magic_confirm( $email, $ts, $token );
			} else {
				$this->render_magic_landing( $status );
			}
			exit;
		}

		$status = MagicLink::consume( $email, $ts, $token, self::MAGIC_CONTEXT );
		if ( 'valid' !== $status ) {
			$this->render_magic_landing( $status );
			exit;
		}

		$user   = get_user_by( 'email', $email );
		$is_new = false;

		if ( ! ( $user instanceof WP_User ) ) {
			if ( 'anyone' !== $policy ) {
				// The account vanished between send and click (or the studio
				// tightened the policy). The token already proved mailbox
				// ownership, so there is nothing to leak — but nothing to
				// sign in to either.
				$this->render_magic_landing( 'invalid' );
				exit;
			}

			$user_id = ClientService::create_passwordless( $email );
			$user    = is_wp_error( $user_id ) ? false : get_user_by( 'id', (int) $user_id );

			if ( ! ( $user instanceof WP_User ) ) {
				$this->render_magic_landing( 'invalid' );
				exit;
			}
			$is_new = true;
		}

		// Belt-and-brace for the issuance rule above: refuse to complete a
		// passwordless sign-in into an admin, staff or 2FA-protected account
		// even if a link was already outstanding (minted before this rule, or
		// the account was elevated / turned 2FA on after the link was sent).
		// They sign in with a password (and code).
		if ( $this->refuses_magic_link( $user ) ) {
			$this->render_magic_landing( 'invalid' );
			exit;
		}

		// The click proves mailbox ownership — passively verify with its own
		// audit reason, then start the session. Firing wp_login keeps every
		// ecosystem listener honest (guest convert, activity, security
		// plugins) — it is what wp_signon() would have fired.
		ClientService::verify_email_via_proof( (int) $user->ID, 'magic_link' );
		wp_set_auth_cookie( (int) $user->ID, true );
		do_action( 'wp_login', $user->user_login, $user );

		/**
		 * Fires after a magic-link sign-in completes.
		 *
		 * @param int  $user_id The signed-in user.
		 * @param bool $is_new  True when the account was created by this click.
		 */
		do_action( 'gather_grove/booking/magic_login', (int) $user->ID, $is_new );

		$redirect_url = LoginRedirectService::resolve_for_user( (int) $user->ID );

		/**
		 * Filters the post-sign-in destination for magic-link logins. This is
		 * the seam the gathergrove.io glue uses for its locked flow (first
		 * login → profile setup, returning → community home).
		 *
		 * @param string $redirect_url Role-resolved default (LoginRedirectService).
		 * @param int    $user_id      The signed-in user.
		 * @param bool   $is_new       True when the account was created by this click.
		 */
		$redirect_url = (string) apply_filters( 'gather_grove/booking/magic_login_redirect_url', $redirect_url, (int) $user->ID, $is_new );

		wp_safe_redirect( $redirect_url ?: home_url( '/' ) );
		exit;
	}

	/**
	 * The scanner-safe confirm interstitial: a GET landed here and consumed
	 * nothing; the human clicks through (POST re-submits the same signed
	 * token as hidden fields). Mirrors BookingApprovalController's confirm
	 * page so the email-link flows feel consistent.
	 */
	private function render_magic_confirm( string $email, int $ts, string $token ): void {
		$studio_name = (string) SettingsManager::get( 'branding.studio_name', get_bloginfo( 'name' ) );
		$action_url  = rest_url( 'gather-grove/booking/v1/auth/magic' );

		status_header( 200 );
		nocache_headers();

		wp_enqueue_style( 'gather-grove-confirmation', GATHER_GROVE_PLUGIN_URL . 'assets/css/gather-grove-confirmation.css', [], GATHER_GROVE_VERSION );
		header( 'Content-Type: text/html; charset=utf-8' );
		?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex,nofollow">
	<title><?php echo esc_html( sprintf( /* translators: %s: studio name */ __( 'Sign in — %s', 'gather-grove-booking' ), $studio_name ) ); ?></title>
	<?php wp_print_styles( 'gather-grove-confirmation' ); ?>
</head>
<body>
	<div class="gg-card">
		<span class="gg-badge"><?php esc_html_e( 'Almost in', 'gather-grove-booking' ); ?></span>
		<h1 class="gg-booking-h1"><?php esc_html_e( 'One click to confirm', 'gather-grove-booking' ); ?></h1>
		<p class="gg-booking-msg"><?php esc_html_e( 'Press the button to confirm it\'s you, and you\'re signed in.', 'gather-grove-booking' ); ?></p>
		<form method="post" action="<?php echo esc_url( $action_url ); ?>">
			<input type="hidden" name="e" value="<?php echo esc_attr( $email ); ?>">
			<input type="hidden" name="t" value="<?php echo esc_attr( (string) $ts ); ?>">
			<input type="hidden" name="k" value="<?php echo esc_attr( $token ); ?>">
			<p><button type="submit" class="gg-booking-btn"><?php esc_html_e( 'Continue', 'gather-grove-booking' ); ?></button></p>
		</form>
	</div>
	<p class="gg-booking-footer"><?php echo esc_html( $studio_name ); ?> &middot; <?php echo esc_html( gmdate( 'Y' ) ); ?></p>
</body>
</html>
		<?php
	}

	/**
	 * The failure landing for a magic link that can no longer sign anyone in.
	 * Mirrors render_verify_landing() so the email-link flows feel consistent.
	 *
	 * @param string $status One of 'expired' | 'used' | 'invalid'.
	 */
	private function render_magic_landing( string $status ): void {
		$studio_name = (string) SettingsManager::get( 'branding.studio_name', get_bloginfo( 'name' ) );
		$login_url   = (string) SettingsManager::get( 'general.login_page_url', '' );
		$home_url    = home_url( '/' );

		status_header( 'invalid' === $status ? 400 : 410 );
		nocache_headers();

		switch ( $status ) {
			case 'used':
				$banner  = __( 'This link has done its job', 'gather-grove-booking' );
				$message = __( 'It was already used to sign in. If that was you on another device, you\'re all set there. Otherwise, request a fresh link — it takes one email.', 'gather-grove-booking' );
				break;

			case 'expired':
				$banner  = __( 'This link has expired', 'gather-grove-booking' );
				$message = __( 'Sign-in links work once, within 24 hours. Request a fresh one — it takes one email.', 'gather-grove-booking' );
				break;

			default:
				$banner  = __( 'This link isn\'t valid', 'gather-grove-booking' );
				$message = __( 'It may have been mistyped or replaced by a newer one. Request a fresh link — it takes one email.', 'gather-grove-booking' );
				break;
		}

		wp_enqueue_style( 'gather-grove-confirmation', GATHER_GROVE_PLUGIN_URL . 'assets/css/gather-grove-confirmation.css', [], GATHER_GROVE_VERSION );
		header( 'Content-Type: text/html; charset=utf-8' );
		?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex,nofollow">
	<title><?php echo esc_html( sprintf( /* translators: %s: studio name */ __( 'Sign in — %s', 'gather-grove-booking' ), $studio_name ) ); ?></title>
	<?php wp_print_styles( 'gather-grove-confirmation' ); ?>
</head>
<body style="--gg-color-accent: #b32d2e;">
	<div class="gg-card">
		<span class="gg-badge"><?php esc_html_e( 'Link unavailable', 'gather-grove-booking' ); ?></span>
		<h1 class="gg-booking-h1"><?php echo esc_html( $banner ); ?></h1>
		<p class="gg-booking-msg"><?php echo esc_html( $message ); ?></p>
		<p>
			<?php if ( '' !== $login_url ) : ?>
				<a class="gg-booking-btn" href="<?php echo esc_url( $login_url ); ?>">
					<?php esc_html_e( 'Get a new sign-in link', 'gather-grove-booking' ); ?>
				</a>
				<a class="gg-booking-btn gg-booking-btn--secondary" href="<?php echo esc_url( $home_url ); ?>">
					<?php esc_html_e( 'Back to site', 'gather-grove-booking' ); ?>
				</a>
			<?php else : ?>
				<a class="gg-booking-btn" href="<?php echo esc_url( $home_url ); ?>">
					<?php esc_html_e( 'Back to site', 'gather-grove-booking' ); ?>
				</a>
			<?php endif; ?>
		</p>
	</div>
	<p class="gg-booking-footer"><?php echo esc_html( $studio_name ); ?> &middot; <?php echo esc_html( gmdate( 'Y' ) ); ?></p>
</body>
</html>
		<?php
	}

	// ---------------------------------------------------------------------------
	// Email verification (v0.7.64)
	// ---------------------------------------------------------------------------

	/**
	 * Validates a signed email-verification token and flips
	 * gg_clients.email_verified on success. Renders an HTML landing page
	 * (success / already-verified / invalid) and exits — the REST framework
	 * never wraps the response since email clients open the link in a
	 * browser, not an API consumer.
	 */
	public function verify_email( WP_REST_Request $request ): void {
		$client_id = (int) $request->get_param( 'id' );
		$token     = (string) $request->get_param( 'token' );

		$result = ClientService::verify_email_with_token( $client_id, $token );

		$this->render_verify_landing( $result, $client_id );
		exit; // Renderer wrote the HTML directly + sent the Content-Type header.
	}

	/**
	 * Renders the self-contained HTML landing page after an email-link verify
	 * click. Mirrors BookingApprovalController::render_html_landing() so the
	 * two email-link flows feel consistent.
	 *
	 * @param string $result    One of 'verified' | 'already' | 'invalid'.
	 * @param int    $client_id The client we attempted to verify (used in the
	 *                          meta line; 0 if the request was malformed).
	 */
	private function render_verify_landing( string $result, int $client_id ): void {
		$studio_name = (string) SettingsManager::get( 'branding.studio_name', get_bloginfo( 'name' ) );

		$is_ok       = in_array( $result, [ 'verified', 'already' ], true );
		$accent      = $is_ok ? '#4a7c59' : '#b32d2e';
		$account_url = (string) SettingsManager::get( 'general.my_account_page_url', '' );
		$home_url    = home_url( '/' );

		status_header( $is_ok ? 200 : 400 );

		switch ( $result ) {
			case 'verified':
				$badge   = __( 'Verified', 'gather-grove-booking' );
				$banner  = __( 'Email verified', 'gather-grove-booking' );
				$message = __( "Thanks — we've confirmed this is your email address. You can close this tab, or head to your account to book your first class.", 'gather-grove-booking' );
				break;

			case 'already':
				$badge   = __( 'Verified', 'gather-grove-booking' );
				$banner  = __( "You're already verified", 'gather-grove-booking' );
				$message = __( 'This email address has already been confirmed. No further action needed.', 'gather-grove-booking' );
				break;

			default:
				$badge   = __( 'Invalid link', 'gather-grove-booking' );
				$banner  = __( 'Verification failed', 'gather-grove-booking' );
				$message = __( "This verification link isn't valid. It may have been mistyped or replaced by a newer one. If you need a fresh link, contact the studio.", 'gather-grove-booking' );
				break;
		}

		$page_title = sprintf(
			/* translators: %s: banner — Email verified / Already verified / Verification failed */
			__( '%s — Gather Grove', 'gather-grove-booking' ),
			$banner
		);

		wp_enqueue_style( 'gather-grove-confirmation', GATHER_GROVE_PLUGIN_URL . 'assets/css/gather-grove-confirmation.css', [], GATHER_GROVE_VERSION );
		header( 'Content-Type: text/html; charset=utf-8' );
		?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex,nofollow">
	<title><?php echo esc_html( $page_title ); ?></title>
	<?php wp_print_styles( 'gather-grove-confirmation' ); ?>
</head>
<body style="--gg-color-accent: <?php echo esc_attr( $accent ); ?>;">
	<div class="gg-card">
		<span class="gg-badge"><?php echo esc_html( $badge ); ?></span>
		<h1 class="gg-booking-h1"><?php echo esc_html( $banner ); ?></h1>
		<p class="gg-booking-msg"><?php echo esc_html( $message ); ?></p>
		<?php if ( $client_id > 0 && $is_ok ) : ?>
			<p class="gg-booking-meta">
				<?php
				printf(
					/* translators: %d: client ID */
					esc_html__( 'Account #%d', 'gather-grove-booking' ),
					(int) $client_id
				);
				?>
			</p>
		<?php endif; ?>
		<p>
			<?php if ( '' !== $account_url ) : ?>
				<a class="gg-booking-btn" href="<?php echo esc_url( $account_url ); ?>">
					<?php esc_html_e( 'Go to my account', 'gather-grove-booking' ); ?>
				</a>
				<a class="gg-booking-btn gg-booking-btn--secondary" href="<?php echo esc_url( $home_url ); ?>">
					<?php esc_html_e( 'Back to site', 'gather-grove-booking' ); ?>
				</a>
			<?php else : ?>
				<a class="gg-booking-btn" href="<?php echo esc_url( $home_url ); ?>">
					<?php esc_html_e( 'Back to site', 'gather-grove-booking' ); ?>
				</a>
			<?php endif; ?>
		</p>
	</div>
	<p class="gg-booking-footer"><?php echo esc_html( $studio_name ); ?> &middot; <?php echo esc_html( gmdate( 'Y' ) ); ?></p>
</body>
</html>
		<?php
	}
}
