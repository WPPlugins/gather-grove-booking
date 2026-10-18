<?php
/**
 * Booking's answers to core's member email change (core 0.79.0,
 * `Identity\EmailChange`, docs/member-email-change-spec.md in core).
 *
 * Core owns the change itself — one path, one audit row, the two notices and
 * the `gather_grove/member/email_changed` event. Booking tells it three things
 * only Booking knows:
 *
 *   - who is staff: any Gather Grove role other than Client (Front Desk,
 *     Manager, Instructor…) — a member or the desk never changes a staff login;
 *   - whether an address is free: another CLIENT's row with that email is
 *     someone else, even when no WordPress account has it yet;
 *   - how the notices look: the studio's own email styles and studio name.
 *
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\EmailSettings;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;

final class MemberEmailBridge {

	public static function register(): void {
		add_filter( 'gather_grove/member/is_staff_account', [ self::class, 'is_staff_account' ], 10, 2 );
		add_filter( 'gather_grove/member/email_change_allowed', [ self::class, 'email_change_allowed' ], 10, 3 );
		add_filter( 'gather_grove/member/email_change_styles', [ self::class, 'styles' ] );
		add_filter( 'gather_grove/member/email_change_studio_name', [ self::class, 'studio_name' ] );
	}

	/**
	 * @param bool $is_staff
	 */
	public static function is_staff_account( $is_staff, int $user_id ): bool {
		if ( $is_staff ) {
			return true;
		}
		$user = get_userdata( $user_id );
		if ( ! $user instanceof \WP_User ) {
			return false;
		}

		return [] !== array_intersect( (array) $user->roles, array_diff( PluginAccounts::ROLES, [ 'gg_client' ] ) );
	}

	/**
	 * @param true|string $allowed
	 * @return true|string
	 */
	public static function email_change_allowed( $allowed, int $user_id, string $new_email ) {
		if ( true !== $allowed ) {
			return $allowed;
		}

		global $wpdb;
		$other = (int) $wpdb->get_var(
			$wpdb->prepare(
				// A deleted member's sealed row (rule 216) no longer owns its address.
				'SELECT id FROM %i WHERE LOWER( email ) = LOWER( %s ) AND ( user_id IS NULL OR user_id <> %d ) AND member_deleted_at IS NULL LIMIT 1',
				DbTables::clients(),
				$new_email,
				$user_id
			)
		);

		return $other > 0
			? __( 'Another client already uses that email address.', 'gather-grove-booking' )
			: true;
	}

	/**
	 * @param array<string, string|int> $styles
	 * @return array<string, string|int>
	 */
	public static function styles( $styles ): array {
		return EmailSettings::get_styles();
	}

	/**
	 * @param string $name
	 */
	public static function studio_name( $name ): string {
		return (string) SettingsManager::get( 'branding.studio_name', (string) $name );
	}
}
