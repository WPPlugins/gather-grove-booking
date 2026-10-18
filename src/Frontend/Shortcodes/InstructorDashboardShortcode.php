<?php
/**
 * [gather_grove_instructor_dashboard] — an instructor's own classes, rosters,
 * check-in, walk-ins and messages, on any page, without Elementor. Same body as
 * the Instructor Dashboard widget (Render\InstructorDashboardRenderer). Point
 * the Instructor Dashboard page setting at the page that holds it.
 *
 * @package GatherGrove\Booking\Frontend\Shortcodes
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Frontend\Shortcodes;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Render\InstructorDashboardRenderer;

final class InstructorDashboardShortcode {

	use RendersWidgetShortcode;

	public const TAG = 'gather_grove_instructor_dashboard';

	/**
	 * @return array<string, array<string, mixed>>
	 */
	public static function attributes(): array {
		$d     = InstructorDashboardRenderer::defaults();
		$parts = __( 'What it shows', 'gather-grove-booking' );
		$words = __( 'Wording', 'gather-grove-booking' );

		return [
			'days'             => [
				'type'    => 'int',
				'default' => (int) ( $d['days_ahead'] ?? 30 ),
				'label'   => __( 'Days ahead to list', 'gather-grove-booking' ),
				'setting' => 'days_ahead',
				'group'   => $parts,
			],
			'range_filter'     => ShortcodeAttributes::flag( 'show_range_filter', __( 'Date range picker', 'gather-grove-booking' ), $d, $parts ),
			'show_cancelled'   => ShortcodeAttributes::flag( 'show_cancelled', __( 'Cancelled classes', 'gather-grove-booking' ), $d, $parts ),
			'roster'           => ShortcodeAttributes::flag( 'show_roster', __( 'Roster and check-in', 'gather-grove-booking' ), $d, $parts ),
			'walk_in'          => ShortcodeAttributes::flag( 'show_walk_in', __( 'Add a walk-in', 'gather-grove-booking' ), $d, $parts ),
			'roster_contact'   => ShortcodeAttributes::flag( 'show_roster_contact', __( 'Client email and phone', 'gather-grove-booking' ), $d, $parts ),
			'roster_payment'   => ShortcodeAttributes::flag( 'show_roster_payment', __( 'How each client paid', 'gather-grove-booking' ), $d, $parts ),
			'cancel_class'     => ShortcodeAttributes::flag( 'show_cancel_class', __( 'Cancel a class', 'gather-grove-booking' ), $d, $parts ),
			'find_a_sub'       => ShortcodeAttributes::flag( 'show_find_a_sub', __( 'Find a sub', 'gather-grove-booking' ), $d, $parts ),
			'message_class'    => ShortcodeAttributes::flag( 'show_message_class', __( 'Message the class', 'gather-grove-booking' ), $d, $parts ),
			'profile_tab'      => ShortcodeAttributes::flag( 'show_profile_tab', __( 'Profile tab', 'gather-grove-booking' ), $d, $parts ),
			'show_location'    => ShortcodeAttributes::flag( 'show_location', __( 'Location', 'gather-grove-booking' ), $d, $parts ),
			'enrolled_count'   => ShortcodeAttributes::flag( 'show_enrolled_count', __( 'How many are booked', 'gather-grove-booking' ), $d, $parts ),
			'show_logout'      => ShortcodeAttributes::flag( 'show_logout', __( 'Log out button', 'gather-grove-booking' ), $d, $parts ),
			'account_link'     => ShortcodeAttributes::flag( 'show_account_link', __( 'Link to their member account', 'gather-grove-booking' ), $d, $parts ),
			'empty_message'    => ShortcodeAttributes::words( 'empty_message', __( 'No upcoming classes', 'gather-grove-booking' ), $d, $words, 'textarea' ),
			'login_message'    => ShortcodeAttributes::words( 'login_message', __( 'Shown when logged out', 'gather-grove-booking' ), $d, $words, 'textarea' ),
			'login_text'       => ShortcodeAttributes::words( 'login_button_text', __( 'Log in button', 'gather-grove-booking' ), $d, $words ),
			'logout_text'      => ShortcodeAttributes::words( 'logout_button_text', __( 'Log out button', 'gather-grove-booking' ), $d, $words ),
			'account_text'     => ShortcodeAttributes::words( 'account_link_text', __( 'Member account link', 'gather-grove-booking' ), $d, $words ),
		] + ShortcodeAttributes::palette_attribute();
	}

	/** @return class-string */
	private static function renderer(): string {
		return InstructorDashboardRenderer::class;
	}

	/** @return list<string> */
	private static function scripts(): array {
		return [ 'gather-grove-booking-core', 'gather-grove-late-cancel-money' ];
	}

	/** @return list<string> */
	private static function styles(): array {
		return [ 'gather-grove-booking' ];
	}
}
