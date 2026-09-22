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
use GatherGrove\Booking\Services\ClientService;
use GatherGrove\Booking\Services\LoginRedirectService;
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

	public function register_routes(): void {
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
		$ip_hash       = md5( sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0' ) ) );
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

		$signon_result = wp_signon( [
			'user_login'    => $user instanceof WP_User ? $user->user_login : $identifier,
			'user_password' => $pass,
			'remember'      => $rem,
		], is_ssl() );

		// Increment attempts BEFORE returning to make rate limiting
		// consistent regardless of success/failure (a successful login
		// from a brute-force run still costs the attacker a slot).
		set_transient( $transient_key, $attempts + 1, self::RL_WINDOW_SECS );

		if ( is_wp_error( $signon_result ) ) {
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

		$redirect_url = LoginRedirectService::resolve_for_user( (int) $signon_result->ID );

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
		$ip_hash       = md5( sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0' ) ) );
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

		$redirect_url = LoginRedirectService::resolve_for_user( (int) $signon->ID );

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
		$ip_hash       = md5( sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0' ) ) );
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
		$ip_hash       = md5( sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0' ) ) );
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
