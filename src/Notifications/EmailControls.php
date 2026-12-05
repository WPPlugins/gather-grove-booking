<?php
/**
 * Turn each Booking email on or off, and copy it to someone (rule 251).
 *
 * @package GatherGrove\Booking
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Automations\AutomationType;
use GatherGrove\Booking\Automations\MessageCatalog;
use GatherGrove\Booking\Automations\MessageHandshake;

/**
 * Settings → Notifications → "Which emails are sent": for every transactional
 * email (the automations already have their own switches), Send on/off and
 * "Also send a copy to" (up to {@see self::MAX_COPIES} addresses, as Bcc).
 *
 * Stored as `notifications.email_controls` = `{ id: { off: bool, copy_to:
 * "a@x, b@y" } }`, ids as in `MessageHandshake::transactional()`.
 *
 * 🔑 **One switch, three readers.** `MessageCatalog::switch()` offers the
 * toggle, `MessageHandshake::transactional_enabled()` answers it (so Pulse →
 * Messages shows the same state), `AutomationSwitch::set()` writes it from
 * Pulse. `EmailNotification::send()` is the gate: an email turned off is
 * logged `skipped` / {@see self::REASON_OFF} and not sent.
 *
 * 🚨 Some emails can never be turned off ({@see self::ALWAYS}): a sign-in,
 * a password reset, an invoice, a gift card's code, an invitation or the
 * account a guest has to claim. Without them somebody is locked out or
 * cannot pay. The ten emails that already had their own setting
 * ({@see MessageCatalog::is_transactional_toggle()}) keep it and are not
 * switched here; their copy field still works.
 *
 * From Veronica (Perform Trieste, 2026-11-23): more control over what is sent
 * and to whom.
 */
final class EmailControls {

	public const REASON_OFF = 'studio_off';

	public const MAX_COPIES = 5;

	/** Never off: somebody is locked out or cannot pay without them. */
	public const ALWAYS = [
		'magic_link',
		'password_reset',
		'invoice',
		'gift_card',
		'household_invite',
		'guest_account_welcome',
	];

	/** @return array<string, array{off?:bool, copy_to?:string}> */
	public static function all(): array {
		$stored = SettingsManager::get( 'notifications.email_controls', [] );

		return is_array( $stored ) ? $stored : [];
	}

	/** Whether this screen may switch the email off. */
	public static function can_switch_off( string $id ): bool {
		return '' !== $id
			&& isset( MessageHandshake::transactional()[ $id ] )
			&& ! AutomationType::exists( $id )
			&& ! in_array( $id, self::ALWAYS, true )
			&& ! MessageCatalog::is_transactional_toggle( $id );
	}

	public static function is_off( string $id ): bool {
		return self::can_switch_off( $id ) && ! empty( self::all()[ $id ]['off'] );
	}

	/**
	 * Valid copy addresses for an email, lowercased and de-duplicated.
	 *
	 * @return list<string>
	 */
	public static function copies( string $id ): array {
		return self::parse( (string) ( self::all()[ $id ]['copy_to'] ?? '' ) );
	}

	/** Pulse → Messages / AutomationSwitch: write one email's switch. */
	public static function set_off( string $id, bool $off ): void {
		$option = get_option( 'gather_grove_notifications', [] );
		$option = SettingsManager::fold_flat_keys( is_array( $option ) ? $option : [] );

		$controls                 = is_array( $option['email_controls'] ?? null ) ? $option['email_controls'] : [];
		$row                      = is_array( $controls[ $id ] ?? null ) ? $controls[ $id ] : [];
		$row['off']               = $off;
		$controls[ $id ]          = $row;
		$option['email_controls'] = $controls;

		SettingsManager::replace_group( 'notifications', $option );
	}

	/**
	 * The whole map, cleaned — from the settings form (`$from_form`: a box
	 * not ticked means off) or a programmatic save (absent `off` keeps off).
	 *
	 * @param mixed $raw `{ id: { send?: '1', copy_to?: string, off?: bool } }`.
	 * @return array<string, array{off:bool, copy_to:string}>
	 */
	public static function sanitize( mixed $raw, bool $from_form ): array {
		if ( ! is_array( $raw ) ) {
			return [];
		}

		$known = MessageHandshake::transactional();
		$out   = [];
		foreach ( $raw as $id => $row ) {
			$id = sanitize_key( (string) $id );
			if ( ! isset( $known[ $id ] ) || ! is_array( $row ) ) {
				continue;
			}

			$off = $from_form
				? empty( $row['send'] )
				: ! empty( $row['off'] );

			$out[ $id ] = [
				'off'     => self::can_switch_off( $id ) && $off,
				'copy_to' => implode( ', ', self::parse( (string) ( $row['copy_to'] ?? '' ) ) ),
			];
		}

		return $out;
	}

	/** @return list<string> */
	private static function parse( string $list ): array {
		$out = [];
		foreach ( preg_split( '/[\s,;]+/', $list ) ?: [] as $email ) {
			$email = strtolower( sanitize_email( $email ) );
			if ( '' !== $email && is_email( $email ) && ! in_array( $email, $out, true ) ) {
				$out[] = $email;
			}
			if ( count( $out ) >= self::MAX_COPIES ) {
				break;
			}
		}

		return $out;
	}
}
