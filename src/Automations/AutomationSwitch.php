<?php
/**
 * Switches one of Booking's emails on or off from outside Booking's own
 * settings form (Pulse → Messages, rule 180).
 *
 * - An automation type: `gather_grove_automations.{type}.enabled`.
 * - The three transactional emails with a setting: their own key
 *   (`general.waiver_auto_reminders`, `general.email_verification_enabled`,
 *   `notifications.monthly_instructor_report`).
 *
 * 🚨 Every write is a read-modify-write of the WHOLE option through
 * `SettingsManager::replace_group()` — never `SettingsManager::set()` of a
 * dotted key, which stores a FLAT key the Automated screen cannot see (and
 * which AutomationSettings' sanitizer drops on the next save). Stray flat
 * keys already there are folded into the nested shape first
 * (`SettingsManager::fold_flat_keys()`), so nothing in force changes. Every other
 * type's row, and this type's delay and extras, are carried byte for byte.
 *
 * Per-class overrides (`gg_class_notif_{type}_enabled`) are never touched:
 * the studio's switch here is the global one (Rob, G6).
 *
 * @package GatherGrove\Booking\Automations
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Automations;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\AutomationSettings;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Notifications\TemplateStore;

final class AutomationSwitch {

	/**
	 * The three transactional switches: message id → [group, field, value
	 * when on, value when off].
	 */
	private const TRANSACTIONAL = [
		'waiver_reminder'           => [ 'general', 'waiver_auto_reminders', '1', '0' ],
		'document_expiry_reminder'  => [ 'booking', 'document_expiry_reminders', '1', '0' ],
		'email_verification'        => [ 'general', 'email_verification_enabled', '1', '0' ],
		'monthly_instructor_report' => [ 'notifications', 'monthly_instructor_report', '1', '0' ],
		// Account updates (rule 187): `notifications.{id}`.
		'booking_late_cancelled'    => [ 'notifications', 'booking_late_cancelled', '1', '0' ],
		'refund_issued'             => [ 'notifications', 'refund_issued', '1', '0' ],
		'credit_adjusted'           => [ 'notifications', 'credit_adjusted', '1', '0' ],
		'sessions_adjusted'         => [ 'notifications', 'sessions_adjusted', '1', '0' ],
		'invoice_voided'            => [ 'notifications', 'invoice_voided', '1', '0' ],
	];

	private function __construct() {
	}

	/**
	 * Switch message `$id` on or off.
	 *
	 * @param array{user_id?:int, source?:string} $by Who, from where.
	 * @return true|\WP_Error `gg_message_no_switch` for an always-sent email.
	 */
	public static function set( string $id, bool $on, array $by ): true|\WP_Error {
		if ( ! MessageCatalog::exists( $id ) ) {
			return new \WP_Error( 'gg_message_unknown', __( 'Booking does not send that email.', 'gather-grove-booking' ) );
		}
		if ( 'toggle' !== MessageCatalog::switch( $id ) ) {
			return new \WP_Error( 'gg_message_no_switch', __( 'Members need this email, so it cannot be switched off.', 'gather-grove-booking' ) );
		}

		$was = self::is_on( $id );

		if ( AutomationType::exists( $id ) ) {
			$option = get_option( AutomationSettings::OPTION_NAME, [] );
			$option = SettingsManager::fold_flat_keys( is_array( $option ) ? $option : [] );
			$row    = is_array( $option[ $id ] ?? null ) ? $option[ $id ] : [];
			$row['enabled'] = $on ? 1 : 0;
			$option[ $id ]  = $row;
			SettingsManager::replace_group( 'automations', $option );
		} elseif ( ! isset( self::TRANSACTIONAL[ $id ] ) ) {
			// Rule 251: the switch every other transactional email has.
			\GatherGrove\Booking\Notifications\EmailControls::set_off( $id, ! $on );
		} else {
			[ $group, $field, $on_value, $off_value ] = self::TRANSACTIONAL[ $id ];
			$option = get_option( 'gather_grove_' . $group, [] );
			$option = SettingsManager::fold_flat_keys( is_array( $option ) ? $option : [] );
			$option[ $field ] = $on ? $on_value : $off_value;
			// NotificationSettings' sanitizer honours an explicit value
			// ('1' / '0') when the form marker is absent, so this survives
			// an admin-request write as well as a REST one.
			SettingsManager::replace_group( $group, $option );
		}

		if ( $was !== $on ) {
			self::announce( $id, $was, $by );
		}
		return true;
	}

	/**
	 * The studio's own switch for `$id` right now (never the covered answer).
	 */
	public static function is_on( string $id ): bool {
		if ( AutomationType::exists( $id ) ) {
			return MessageHandshake::automation_enabled( $id );
		}
		return MessageHandshake::transactional_enabled( $id );
	}

	/**
	 * EditLog (`enabled`, before = the old switch) + ACTION_CHANGED.
	 *
	 * @param array{user_id?:int, source?:string} $by
	 */
	private static function announce( string $id, bool $was, array $by ): void {
		$key = MessageHandshake::key( $id );
		$by  = [
			'user_id' => (int) ( $by['user_id'] ?? 0 ),
			'source'  => (string) ( $by['source'] ?? 'owner' ),
		];
		if ( class_exists( TemplateStore::EDIT_LOG ) ) {
			( TemplateStore::EDIT_LOG )::record( $key, 'enabled', [ 'enabled' => $was ? '1' : '0' ], $by );
		}
		$registry = MessageHandshake::REGISTRY;
		if ( MessageHandshake::available() && defined( $registry . '::ACTION_CHANGED' ) ) {
			do_action( $registry::ACTION_CHANGED, $key, 'enabled', $by );
		}
	}
}
