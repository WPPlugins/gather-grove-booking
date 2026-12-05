<?php
/**
 * Two-factor login on the front-end sign-in forms (rule 244, 1.276.0).
 *
 * The front-end forms sign in through `POST /auth/login` → `wp_signon()`.
 * A two-factor plugin refuses there with its own `WP_Error` when the password
 * is right but no code came with it. `AuthController` used to fold that into
 * "Invalid username or password." — HVIA staff with Wordfence 2FA were told a
 * correct password was wrong, with no way to type a code.
 *
 * This class knows two things about a 2FA plugin:
 *
 *   1. state() — which of its signon errors mean "code needed" / "code wrong" /
 *      "2FA must be set up first". Wordfence Login Security is mapped here;
 *      other plugins map theirs with the
 *      `gather_grove_booking_login_two_factor_state` filter.
 *   2. supply_code() — how to hand it the code the visitor typed, BEFORE
 *      `wp_signon()` runs. Wordfence reads `$_POST['wfls-token']` inside its
 *      `authenticate` filter; the REST body is JSON, so `$_POST` is empty and
 *      the code has to be put there. Other plugins hook the
 *      `gather_grove_booking_login_two_factor_code` action.
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use WP_Error;
use WP_User;

final class TwoFactorLogin {

	/** The password was right; a code is needed to finish. */
	public const REQUIRED = 'required';

	/** A code was sent and the 2FA plugin refused it. */
	public const INVALID = 'invalid';

	/** The account must use 2FA but has not set it up, so it cannot sign in. */
	public const SETUP = 'setup';

	/**
	 * Wordfence Login Security's signon error codes (Wordfence 8.x,
	 * `Controller_WordfenceLS::_authenticate()`).
	 */
	private const WORDFENCE = [
		'wfls_twofactor_required' => self::REQUIRED,
		'wfls_twofactor_failed'   => self::INVALID,
		'wfls_twofactor_blocked'  => self::SETUP,
	];

	/** The field Wordfence reads the code from. */
	private const WORDFENCE_FIELD = 'wfls-token';

	/**
	 * Which 2FA state a signon error stands for, or '' when it is not a 2FA
	 * error.
	 */
	public static function state( WP_Error $error ): string {
		$state = self::WORDFENCE[ $error->get_error_code() ] ?? '';

		/**
		 * Map another 2FA plugin's signon error to a 2FA state.
		 *
		 * @param string   $state 'required' | 'invalid' | 'setup' | '' (not 2FA).
		 * @param WP_Error $error What wp_signon() returned.
		 */
		$state = (string) apply_filters( 'gather_grove_booking_login_two_factor_state', $state, $error );

		return in_array( $state, [ self::REQUIRED, self::INVALID, self::SETUP ], true ) ? $state : '';
	}

	/**
	 * Whether a 2FA plugin protects this account, so that signing it in
	 * without a code (a magic link) would walk around that second factor.
	 *
	 * Asks the plugins' own APIs, never `authenticate`: running the login
	 * filter to probe would count as a sign-in attempt for security plugins.
	 * Wordfence Login Security and the Two Factor plugin are built in; any
	 * other plugin answers through the
	 * `gather_grove_booking_user_has_two_factor` filter.
	 */
	public static function protects( WP_User $user ): bool {
		$protected = false;

		try {
			if ( class_exists( '\WordfenceLS\Controller_Users' )
				&& method_exists( '\WordfenceLS\Controller_Users', 'shared' ) ) {
				$users = \WordfenceLS\Controller_Users::shared();
				if ( is_object( $users ) && method_exists( $users, 'has_2fa_active' ) && $users->has_2fa_active( $user ) ) {
					$protected = true;
				}
			}

			if ( ! $protected && class_exists( '\Two_Factor_Core' )
				&& method_exists( '\Two_Factor_Core', 'is_user_using_two_factor' )
				&& \Two_Factor_Core::is_user_using_two_factor( (int) $user->ID ) ) {
				$protected = true;
			}
		} catch ( \Throwable $e ) {
			// A 2FA plugin we cannot ask is treated as protecting the account:
			// refusing a passwordless link is the safe side.
			$protected = true;
		}

		/**
		 * Whether a two-factor plugin protects this account. Return true to
		 * keep passwordless (magic-link) sign-in away from it.
		 *
		 * @param bool    $protected What the built-in checks found.
		 * @param WP_User $user      The account.
		 */
		return (bool) apply_filters( 'gather_grove_booking_user_has_two_factor', $protected, $user );
	}

	/**
	 * Hand the visitor's code to the 2FA plugin before wp_signon() runs.
	 * Pair every call with clear() once signon has returned.
	 */
	public static function supply_code( string $code ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- REST nonce is verified by WP (rule 13); this writes, never reads.
		$_POST[ self::WORDFENCE_FIELD ] = $code;

		/**
		 * Hand the code to another 2FA plugin before wp_signon() runs.
		 *
		 * @param string $code What the visitor typed, whitespace removed.
		 */
		do_action( 'gather_grove_booking_login_two_factor_code', $code );
	}

	/** Take the code back out of the request once signon has returned. */
	public static function clear(): void {
		unset( $_POST[ self::WORDFENCE_FIELD ] );
	}

	/**
	 * The code as typed, cleaned: spaces and dashes removed (authenticator
	 * apps show "123 456"; recovery codes come in groups).
	 */
	public static function clean_code( string $raw ): string {
		return (string) preg_replace( '/[\s-]+/', '', $raw );
	}
}
