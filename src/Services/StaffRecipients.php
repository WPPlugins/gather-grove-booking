<?php
/**
 * StaffRecipients — who counts as "the managers" when a staff email goes out.
 *
 * One resolver for every staff-facing email that fans out by role (sub
 * requests, the monthly instructor report). Before 1.189.0 the sub-request
 * notifier queried `administrator` + `gg_manager` inline and silently left out
 * `gg_admin`, the studio-owner role Booking itself registers. A resolver
 * written once cannot drift like that between two senders.
 *
 * @package GatherGrove\Booking\Services
 * @since 1.189.0
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

final class StaffRecipients {

	/**
	 * Roles whose holders are "managers" for staff email.
	 *
	 * `gg_admin` is Booking's own owner role; `gg_manager` is front desk;
	 * `gg_studio_director` is the front-desk lead (1.198.0, rule 169);
	 * `administrator` is the WordPress site owner.
	 */
	public const MANAGER_ROLES = array( 'administrator', 'gg_admin', 'gg_studio_director', 'gg_manager' );

	/**
	 * Managers and admins with somewhere to send mail, minus the host's own
	 * system accounts.
	 *
	 * 🔑 WP Engine installs carry an administrator named `wpengine`
	 * (`bitbucket@wpengine.com`). It holds a real admin role, so a plain role
	 * query returns it. Filter `gather_grove/booking/system_account_logins` /
	 * `_domains` for other hosts.
	 *
	 * @return array<int, string> WP user ID → email.
	 */
	public static function manager_emails(): array {
		$users = get_users(
			array(
				'role__in' => self::MANAGER_ROLES,
			)
		);

		$out = array();
		foreach ( is_array( $users ) ? $users : array() as $user ) {
			if ( ! is_object( $user ) ) {
				continue;
			}
			$email = (string) $user->user_email;
			if ( '' === $email || self::is_system_account( (string) $user->user_login, $email ) ) {
				continue;
			}
			$out[ (int) $user->ID ] = $email;
		}

		return $out;
	}

	/**
	 * A hosting platform's own administrator account — never a person to notify.
	 */
	public static function is_system_account( string $login, string $email ): bool {
		$logins  = (array) apply_filters( 'gather_grove/booking/system_account_logins', array( 'wpengine' ) );
		$domains = (array) apply_filters( 'gather_grove/booking/system_account_domains', array( 'wpengine.com' ) );

		if ( in_array( strtolower( $login ), array_map( 'strtolower', $logins ), true ) ) {
			return true;
		}

		$at = strrpos( $email, '@' );
		if ( false === $at ) {
			return false;
		}
		$domain = strtolower( substr( $email, $at + 1 ) );

		return in_array( $domain, array_map( 'strtolower', $domains ), true );
	}

	/**
	 * Merges address lists, dropping blanks, invalid addresses and
	 * case-insensitive duplicates. First spelling wins; order is kept.
	 *
	 * @param array<int|string, string> ...$lists Address lists.
	 * @return string[]
	 */
	public static function merge( array ...$lists ): array {
		$seen = array();
		$out  = array();
		foreach ( $lists as $list ) {
			foreach ( $list as $email ) {
				$email = trim( (string) $email );
				$norm  = strtolower( $email );
				if ( '' === $email || isset( $seen[ $norm ] ) || ! is_email( $email ) ) {
					continue;
				}
				$seen[ $norm ] = true;
				$out[]         = $email;
			}
		}

		return $out;
	}

	/**
	 * Splits a comma- / semicolon- / newline-separated address setting.
	 *
	 * @return string[]
	 */
	public static function parse_list( string $raw ): array {
		$parts = preg_split( '/[\s,;]+/', $raw );

		return array_values( array_filter( array_map( 'trim', is_array( $parts ) ? $parts : array() ) ) );
	}
}
