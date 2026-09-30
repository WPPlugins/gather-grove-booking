<?php
/**
 * "Send from Booking instead" / "Let Pulse send it" — the two buttons the
 * Automated tab shows on an automation another plugin can send (rule 176).
 *
 * Both only flip the core-owned hand-back option through
 * {@see MessageHandshake::hand_back()} / {@see MessageHandshake::release()};
 * neither touches Booking's own automation settings. Gated on the same
 * capability that saves the Automated form.
 *
 * @package GatherGrove\Booking\Admin
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\AutomationSettings;
use GatherGrove\Booking\Admin\Settings\SettingsCapabilities;
use GatherGrove\Booking\Automations\AutomationType;
use GatherGrove\Booking\Automations\MessageHandshake;

final class MessageHandoverAction {

	public const ACTION = 'gather_grove_message_handover';

	public const OP_HAND_BACK = 'hand_back';
	public const OP_RELEASE   = 'release';

	/** Query arg carrying the result back to the tab. */
	public const RESULT_ARG = 'gg_handover';

	private const NONCE_ACTION = 'gather_grove_message_handover_';

	public function init(): void {
		add_action( 'admin_post_' . self::ACTION, [ $this, 'handle' ] );
	}

	/**
	 * Whether the current user may use the buttons: the capability that
	 * saves the Automated form (SettingsCapabilities::can_save()).
	 */
	public static function can_use(): bool {
		return SettingsCapabilities::can_save( AutomationSettings::OPTION_NAME );
	}

	/**
	 * The nonce'd admin-post URL for one operation on one type.
	 */
	public static function url( string $op, string $type ): string {
		return wp_nonce_url(
			add_query_arg(
				[
					'action' => self::ACTION,
					'op'     => $op,
					'type'   => $type,
				],
				admin_url( 'admin-post.php' )
			),
			self::NONCE_ACTION . $op . '_' . $type
		);
	}

	public function handle(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- verified below, per op + type.
		$op   = isset( $_GET['op'] ) ? sanitize_key( wp_unslash( $_GET['op'] ) ) : '';
		$type = isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! self::can_use() ) {
			wp_die( esc_html__( 'You do not have permission to change who sends this email.', 'gather-grove-booking' ), '', [ 'response' => 403 ] );
		}
		check_admin_referer( self::NONCE_ACTION . $op . '_' . $type );

		if ( ! in_array( $op, [ self::OP_HAND_BACK, self::OP_RELEASE ], true )
			|| ! AutomationType::exists( $type )
			|| ! MessageHandshake::available()
		) {
			wp_die( esc_html__( 'That email cannot be handed over.', 'gather-grove-booking' ), '', [ 'response' => 400 ] );
		}

		if ( self::OP_HAND_BACK === $op ) {
			MessageHandshake::hand_back( $type );
			$result = 'handed_back';
		} else {
			MessageHandshake::release( $type );
			$result = 'released';
		}

		$url = add_query_arg(
			[
				self::RESULT_ARG => $result,
				'gg_type'        => $type,
			],
			admin_url( 'admin.php?page=gg-booking-settings&tab=email&subtab=automated' )
		);
		wp_safe_redirect( $url . '#gg-auto-row-' . $type );
		exit;
	}
}
