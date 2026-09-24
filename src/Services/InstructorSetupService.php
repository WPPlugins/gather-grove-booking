<?php
/**
 * One-time instructor account setup flow.
 *
 * When a studio creates a new ggrove_instructor with a contact email, the WP
 * user account is provisioned immediately so it can be referenced from
 * sessions, automations, etc. — but the instructor hasn't picked their own
 * username or password yet. This service issues a signed setup link, lets
 * the instructor choose their username + display name + password in one
 * pass, and then logs them in.
 *
 * Username changes are intentionally not exposed via the WP profile page
 * because WP normally forbids it; we work around that by writing
 * `wp_users.user_login` directly inside `rename_user_login()` after
 * validating the new value through `validate_username()` /
 * `username_exists()`. The change is one-time-only — the setup token is
 * single-use and the pending-setup user meta is cleared on completion.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Utilities\Logger;
use GatherGrove\Booking\Utilities\MailAddress;

final class InstructorSetupService {

	public const PENDING_META  = '_gg_instructor_setup_pending';
	public const TOKEN_META    = '_gg_instructor_setup_token';

	/**
	 * Marks a freshly-created instructor user as needing first-time setup
	 * and returns the one-time token used to verify the setup-page request.
	 * Existing pending state for the same user is overwritten — re-issuing
	 * the welcome email starts a new setup attempt.
	 */
	public static function mark_pending( int $user_id ): string {
		$token = wp_generate_password( 32, false, false );
		update_user_meta( $user_id, self::PENDING_META, '1' );
		update_user_meta( $user_id, self::TOKEN_META, $token );
		return $token;
	}

	public static function is_pending( int $user_id ): bool {
		return '1' === (string) get_user_meta( $user_id, self::PENDING_META, true );
	}

	/**
	 * Constant-time token comparison so a failed setup attempt can't
	 * be timing-side-channelled into discovering the real token.
	 */
	public static function verify_token( int $user_id, string $token ): bool {
		$stored = (string) get_user_meta( $user_id, self::TOKEN_META, true );
		if ( '' === $stored || '' === $token ) {
			return false;
		}
		return hash_equals( $stored, $token );
	}

	public static function clear_pending( int $user_id ): void {
		delete_user_meta( $user_id, self::PENDING_META );
		delete_user_meta( $user_id, self::TOKEN_META );
	}

	/**
	 * Builds the public setup URL for an instructor.
	 */
	public static function setup_url( int $user_id, string $token ): string {
		return home_url(
			sprintf( '/gather-grove-booking/welcome/%d/%s/', $user_id, rawurlencode( $token ) )
		);
	}

	/**
	 * Validates and applies the studio-instructor's chosen credentials.
	 *
	 * @param int    $user_id     Target user (must currently be pending).
	 * @param string $token       Setup token from the URL.
	 * @param string $username    Desired wp_users.user_login. Empty = keep current.
	 * @param string $first_name  Optional WP first name.
	 * @param string $last_name   Optional WP last name.
	 * @param string $display     Optional display name. Empty = derive from first/last.
	 * @param string $password    New password (min 8 chars).
	 * @return true|\WP_Error
	 */
	public static function complete(
		int $user_id,
		string $token,
		string $username,
		string $first_name,
		string $last_name,
		string $display,
		string $password
	) {
		if ( ! self::is_pending( $user_id ) ) {
			return new \WP_Error(
				'gg_setup_not_pending',
				__( 'This account has already been set up.', 'gather-grove-booking' ),
				[ 'status' => 409 ]
			);
		}

		if ( ! self::verify_token( $user_id, $token ) ) {
			return new \WP_Error(
				'gg_setup_invalid_token',
				sprintf( /* translators: %s: the studio with its determiner (e.g. "your studio"), or its name alone when the studio is a name (e.g. "Alana") */ __( 'This setup link is invalid or has expired. Please ask %s for a new welcome email.', 'gather-grove-booking' ), \GatherGrove\Booking\Utilities\LabelHelper::studio_ref( 'your' ) ),
				[ 'status' => 403 ]
			);
		}

		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return new \WP_Error(
				'gg_setup_user_missing',
				__( 'Instructor account not found.', 'gather-grove-booking' ),
				[ 'status' => 404 ]
			);
		}

		if ( strlen( $password ) < 8 ) {
			return new \WP_Error(
				'gg_setup_weak_password',
				__( 'Password must be at least 8 characters.', 'gather-grove-booking' ),
				[ 'status' => 400 ]
			);
		}

		// Username change is optional — only validate / rename when the
		// instructor actually picked something different from the
		// email-based default the studio provisioned.
		if ( '' !== $username && $username !== $user->user_login ) {
			$rename = self::rename_user_login( $user_id, $username );
			if ( is_wp_error( $rename ) ) {
				return $rename;
			}
		}

		wp_set_password( $password, $user_id );

		$update = [
			'ID' => $user_id,
		];
		if ( '' !== $first_name ) {
			$update['first_name'] = $first_name;
		}
		if ( '' !== $last_name ) {
			$update['last_name'] = $last_name;
		}
		if ( '' !== $display ) {
			$update['display_name'] = $display;
		} elseif ( '' !== trim( $first_name . ' ' . $last_name ) ) {
			$update['display_name'] = trim( $first_name . ' ' . $last_name );
		}

		if ( count( $update ) > 1 ) {
			wp_update_user( $update );
		}

		self::clear_pending( $user_id );

		Logger::info(
			'Instructor completed first-time setup',
			[
				'user_id'          => $user_id,
				'changed_username' => '' !== $username && $username !== $user->user_login,
			]
		);

		return true;
	}

	/**
	 * Direct rename of wp_users.user_login.
	 *
	 * WP exposes no public API for this because most user code assumes
	 * user_login is immutable; we accept the risk because:
	 *  - this only runs for first-time ggrove_instructor setup,
	 *  - the new value is fully validated (validate_username, uniqueness),
	 *  - we flush the user cache afterwards so subsequent get_user_by()
	 *    calls don't return a stale row.
	 *
	 * @return true|\WP_Error
	 */
	public static function rename_user_login( int $user_id, string $new_login ) {
		global $wpdb;

		$new_login = sanitize_user( $new_login, true );

		if ( '' === $new_login ) {
			return new \WP_Error(
				'gg_username_invalid',
				__( 'Choose a username with only letters, numbers, hyphens, dots, or underscores.', 'gather-grove-booking' ),
				[ 'status' => 400 ]
			);
		}

		if ( ! validate_username( $new_login ) ) {
			return new \WP_Error(
				'gg_username_invalid',
				__( 'That username is not allowed. Try letters, numbers, and underscores.', 'gather-grove-booking' ),
				[ 'status' => 400 ]
			);
		}

		// username_exists() is case-insensitive in MySQL's default collation,
		// which matches WP's own login lookup, so this is the right gate.
		$collision = username_exists( $new_login );
		if ( $collision && (int) $collision !== $user_id ) {
			return new \WP_Error(
				'gg_username_taken',
				__( 'That username is already in use. Please choose another.', 'gather-grove-booking' ),
				[ 'status' => 409 ]
			);
		}

		$updated = $wpdb->update(
			$wpdb->users,
			[ 'user_login' => $new_login ],
			[ 'ID' => $user_id ],
			[ '%s' ],
			[ '%d' ]
		);

		if ( false === $updated ) {
			return new \WP_Error(
				'gg_username_db_error',
				__( 'Could not update username. Please try again.', 'gather-grove-booking' ),
				[ 'status' => 500 ]
			);
		}

		clean_user_cache( $user_id );

		return true;
	}

	/**
	 * Sends the studio's first-time welcome email to a pending instructor.
	 * Replaces wp_new_user_notification — that sends a password-only
	 * link, this sends a setup-everything link.
	 */
	public static function send_welcome_email( int $user_id ): bool {
		$user = get_userdata( $user_id );
		if ( ! $user || ! self::is_pending( $user_id ) ) {
			return false;
		}

		$token = (string) get_user_meta( $user_id, self::TOKEN_META, true );
		if ( '' === $token ) {
			$token = self::mark_pending( $user_id );
		}

		$studio = get_bloginfo( 'name' );
		$url    = self::setup_url( $user_id, $token );

		$subject = sprintf(
			/* translators: %s: studio name */
			__( 'Welcome to %s — set up your instructor account', 'gather-grove-booking' ),
			$studio
		);

		$body = sprintf(
			/* translators: 1: studio name, 2: setup URL */
			__(
				"Hi there,\n\n%1\$s has added you as an instructor. Click the link below to choose your username, set your password, and finish setting up your account:\n\n%2\$s\n\nThis link is one-time-use. If you didn't expect this email you can ignore it.",
				'gather-grove-booking'
			),
			$studio,
			$url
		);

		if ( DemoMode::should_block_gg_mail( [ 'to' => $user->user_email, 'subject' => $subject ] ) ) {
			return true;
		}

		// Seeded sample instructors carry reserved-domain addresses; a setup
		// invite to one is a guaranteed bounce. Report success — the account
		// exists either way, and there is nothing to retry.
		if ( MailAddress::is_undeliverable( (string) $user->user_email ) ) {
			return true;
		}

		// Brand the sender to the studio, mirroring EmailNotification's
		// From header. Without this the hand-rolled wp_mail() falls back
		// to WordPress's default "WordPress <wordpress@domain>" sender.
		$from_name  = (string) SettingsManager::get( 'notifications.from_name', $studio ?: (string) get_bloginfo( 'name' ) );
		$from_email = (string) SettingsManager::get( 'notifications.from_email', (string) get_bloginfo( 'admin_email' ) );

		$headers = [
			'Content-Type: text/plain; charset=UTF-8',
			sprintf( 'From: %s <%s>', $from_name, $from_email ),
		];

		$reply_to = (string) SettingsManager::get( 'notifications.reply_to_email', '' );
		if ( '' !== $reply_to ) {
			$headers[] = sprintf( 'Reply-To: %s', $reply_to );
		}

		return wp_mail(
			$user->user_email,
			$subject,
			$body,
			$headers
		);
	}
}
