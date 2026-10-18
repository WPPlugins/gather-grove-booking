<?php
/**
 * [gather_grove_account] — the member's account page (bookings, memberships
 * and packs, waivers, household, profile, notifications, gift cards) on any
 * page, without Elementor. Same body as the Client Dashboard widget
 * (Render\ClientDashboardRenderer). Point the My Account page setting at the
 * page that holds it.
 *
 *     [gather_grove_account]
 *     [gather_grove_account show_past="no" greeting="Ciao,"]
 *
 * @package GatherGrove\Booking\Frontend\Shortcodes
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Frontend\Shortcodes;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Render\ClientDashboardRenderer;

final class AccountShortcode {

	use RendersWidgetShortcode;

	public const TAG = 'gather_grove_account';

	/**
	 * @return array<string, array<string, mixed>>
	 */
	public static function attributes(): array {
		$d     = ClientDashboardRenderer::defaults();
		$parts = __( 'What it shows', 'gather-grove-booking' );
		$words = __( 'Wording', 'gather-grove-booking' );
		$tabs  = __( 'Tab names', 'gather-grove-booking' );

		$attrs = [
			'show_upcoming'      => ShortcodeAttributes::flag( 'show_upcoming', __( 'Upcoming bookings', 'gather-grove-booking' ), $d, $parts ),
			'show_past'          => ShortcodeAttributes::flag( 'show_past', __( 'Past bookings', 'gather-grove-booking' ), $d, $parts ),
			'show_packages'      => ShortcodeAttributes::flag( 'show_packages', __( 'Class packs', 'gather-grove-booking' ), $d, $parts ),
			'show_memberships'   => ShortcodeAttributes::flag( 'show_memberships', __( 'Memberships', 'gather-grove-booking' ), $d, $parts ),
			'show_enrollments'   => ShortcodeAttributes::flag( 'show_enrollments', __( 'Course enrollments', 'gather-grove-booking' ), $d, $parts ),
			'show_waivers'       => ShortcodeAttributes::flag( 'show_waivers', __( 'Waivers', 'gather-grove-booking' ), $d, $parts ),
			'show_waitlist'      => ShortcodeAttributes::flag( 'show_waitlist', __( 'Waitlists', 'gather-grove-booking' ), $d, $parts ),
			'show_profile'       => ShortcodeAttributes::flag( 'show_profile', __( 'Profile', 'gather-grove-booking' ), $d, $parts ),
			'show_notifications' => ShortcodeAttributes::flag( 'show_notification_prefs', __( 'Notification choices', 'gather-grove-booking' ), $d, $parts ),
			'show_household'     => ShortcodeAttributes::flag( 'show_household', __( 'Household', 'gather-grove-booking' ), $d, $parts ),
			'show_gift_card'     => ShortcodeAttributes::flag( 'show_gift_card_redeem', __( 'Redeem a gift card', 'gather-grove-booking' ), $d, $parts ),
			'show_name'          => ShortcodeAttributes::flag( 'show_client_name', __( 'Greeting with the member’s name', 'gather-grove-booking' ), $d, $parts ),
			'show_logout'        => ShortcodeAttributes::flag( 'show_logout', __( 'Log out button', 'gather-grove-booking' ), $d, $parts ),
			'show_instructor_link' => ShortcodeAttributes::flag( 'show_instructor_link', __( 'Instructor portal link (instructors only)', 'gather-grove-booking' ), $d, $parts ),
			'upcoming_limit'     => [
				'type'    => 'int',
				'default' => (int) ( $d['upcoming_limit'] ?? 5 ),
				'label'   => __( 'Upcoming bookings to list', 'gather-grove-booking' ),
				'group'   => $parts,
			],
			'past_limit'         => [
				'type'    => 'int',
				'default' => (int) ( $d['past_limit'] ?? 10 ),
				'label'   => __( 'Past bookings to list', 'gather-grove-booking' ),
				'group'   => $parts,
			],
			'greeting'           => ShortcodeAttributes::words( 'greeting_text', __( 'Greeting', 'gather-grove-booking' ), $d, $words ),
			'login_message'      => ShortcodeAttributes::words( 'login_message', __( 'Shown when logged out', 'gather-grove-booking' ), $d, $words, 'textarea' ),
			'empty_upcoming'     => ShortcodeAttributes::words( 'empty_upcoming_text', __( 'No upcoming bookings', 'gather-grove-booking' ), $d, $words ),
			'empty_past'         => ShortcodeAttributes::words( 'empty_past_text', __( 'No past bookings', 'gather-grove-booking' ), $d, $words ),
			'logout_text'        => ShortcodeAttributes::words( 'logout_button_text', __( 'Log out button', 'gather-grove-booking' ), $d, $words ),
			'logout_redirect'    => [
				'type'    => 'url',
				'default' => '',
				'label'   => __( 'After logging out, go to', 'gather-grove-booking' ),
				'setting' => 'logout_redirect_url',
				'group'   => $words,
			],
			'instructor_link_text' => ShortcodeAttributes::words( 'instructor_link_text', __( 'Instructor portal link', 'gather-grove-booking' ), $d, $words ),
		];

		foreach ( [
			'bookings'      => __( 'Bookings tab', 'gather-grove-booking' ),
			'profile'       => __( 'Profile tab', 'gather-grove-booking' ),
			'household'     => __( 'Household tab', 'gather-grove-booking' ),
			'notifications' => __( 'Notifications tab', 'gather-grove-booking' ),
			'gift_card'     => __( 'Gift card tab', 'gather-grove-booking' ),
			'waivers'       => __( 'Waivers tab', 'gather-grove-booking' ),
			'documents'     => __( 'Documents tab', 'gather-grove-booking' ),
		] as $tab => $label ) {
			$attrs[ 'tab_' . $tab ] = [
				'type'        => 'text',
				'default'     => '',
				'label'       => $label,
				'description' => __( 'Leave empty for the standard name.', 'gather-grove-booking' ),
				'setting'     => 'tab_label_' . $tab,
				'group'       => $tabs,
			];
		}

		return $attrs + ShortcodeAttributes::palette_attribute();
	}

	/** @return class-string */
	private static function renderer(): string {
		return ClientDashboardRenderer::class;
	}

	/** @return list<string> */
	private static function scripts(): array {
		return [ 'gather-grove-booking-core', 'gather-grove-notification-channels' ];
	}

	/** @return list<string> */
	private static function styles(): array {
		return [ 'gather-grove-booking' ];
	}
}
