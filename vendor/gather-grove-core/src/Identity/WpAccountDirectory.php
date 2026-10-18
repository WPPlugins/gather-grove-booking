<?php
/**
 * {@see AccountDirectory} against WordPress.
 *
 * @package GatherGrove\Core
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Identity;

defined( 'ABSPATH' ) || exit;

final class WpAccountDirectory implements AccountDirectory {

	/**
	 * Capabilities that make an account staff. A member or the desk changing
	 * a staff account's login would be a takeover of the studio itself.
	 */
	private const STAFF_CAPS = array( 'manage_options', 'list_users', 'edit_posts', 'edit_users' );

	public function get( int $user_id ): ?array {
		$user = get_userdata( $user_id );
		if ( ! $user instanceof \WP_User ) {
			return null;
		}
		return array(
			'email'        => (string) $user->user_email,
			'display_name' => (string) $user->display_name,
		);
	}

	public function owner_of( string $email ): int {
		return (int) email_exists( $email );
	}

	public function is_staff( int $user_id ): bool {
		foreach ( self::STAFF_CAPS as $cap ) {
			if ( user_can( $user_id, $cap ) ) {
				return true;
			}
		}
		/**
		 * Whether an account counts as staff for email changes. A plugin with
		 * its own staff roles (Booking's Front Desk, Manager…) answers true.
		 *
		 * @param bool $is_staff
		 * @param int  $user_id
		 */
		return (bool) apply_filters( 'gather_grove/member/is_staff_account', false, $user_id );
	}

	public function set_email( int $user_id, string $email ): string {
		// One notice to each address, from Gather Grove (EmailChangeNotice) —
		// never WordPress's own as well.
		add_filter( 'send_email_change_email', '__return_false', PHP_INT_MAX );
		$result = wp_update_user(
			array(
				'ID'         => $user_id,
				'user_email' => $email,
			)
		);
		remove_filter( 'send_email_change_email', '__return_false', PHP_INT_MAX );

		return is_wp_error( $result ) ? $result->get_error_message() : '';
	}
}
