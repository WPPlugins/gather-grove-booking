<?php
/**
 * [gather_grove_booking_form] — the booking form / checkout (details, waiver,
 * promo code, card payment) on any page, without Elementor. Same body as the
 * Booking Form widget (Render\BookingFormRenderer). Put it on the page your
 * Booking page setting points at; the schedule's Book buttons send people
 * there with ?session_id=…, or open it in the booking popup.
 *
 *     [gather_grove_booking_form]
 *     [gather_grove_booking_form show_notes="no" success_message="See you on the mat!"]
 *     [gather_grove_booking_form mode="host"]   (styles the popup only)
 *
 * @package GatherGrove\Booking\Frontend\Shortcodes
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Frontend\Shortcodes;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Render\BookingFormRenderer;

final class BookingFormShortcode {

	use RendersWidgetShortcode;

	public const TAG = 'gather_grove_booking_form';

	/**
	 * @return array<string, array<string, mixed>>
	 */
	public static function attributes(): array {
		$d     = BookingFormRenderer::defaults();
		$form  = __( 'Form', 'gather-grove-booking' );
		$words = __( 'Wording', 'gather-grove-booking' );

		return [
			'mode'                 => [
				'type'        => 'select',
				'default'     => 'inline',
				'label'       => __( 'Mode', 'gather-grove-booking' ),
				'description' => __( 'Popup only: nothing shows on the page; the booking popup opened from a schedule on this page uses these settings.', 'gather-grove-booking' ),
				'options'     => [
					'inline' => __( 'Form on the page', 'gather-grove-booking' ),
					'host'   => __( 'Popup only', 'gather-grove-booking' ),
				],
				'setting'     => 'render_mode',
				'group'       => $form,
			],
			'show_title'           => ShortcodeAttributes::flag( 'show_title', __( 'Show the title', 'gather-grove-booking' ), $d, $form ),
			'title'                => ShortcodeAttributes::words( 'form_title', __( 'Title', 'gather-grove-booking' ), $d, $form ),
			'show_summary'         => ShortcodeAttributes::flag( 'show_session_summary', __( 'Class summary', 'gather-grove-booking' ), $d, $form ),
			'show_phone'           => ShortcodeAttributes::flag( 'show_phone', __( 'Phone field', 'gather-grove-booking' ), $d, $form ),
			'show_notes'           => ShortcodeAttributes::flag( 'show_notes', __( 'Notes field', 'gather-grove-booking' ), $d, $form ),
			'show_promo'           => ShortcodeAttributes::flag( 'show_promo_code', __( 'Promo code box', 'gather-grove-booking' ), $d, $form ),
			'guests'               => ShortcodeAttributes::flag( 'guest_booking_allowed', __( 'Let guests book without an account', 'gather-grove-booking' ), $d, $form ),
			'show_household'       => ShortcodeAttributes::flag( 'show_household_selector', __( 'Book for a family member', 'gather-grove-booking' ), $d, $form ),
			'success_message'      => ShortcodeAttributes::words( 'success_message', __( 'After booking', 'gather-grove-booking' ), $d, $form, 'textarea' ),
			'redirect'             => [
				'type'        => 'url',
				'default'     => '',
				'label'       => __( 'Go to this page after booking', 'gather-grove-booking' ),
				'description' => __( 'Leave empty to show the message above instead.', 'gather-grove-booking' ),
				'setting'     => 'success_redirect_url',
				'enable'      => 'redirect_on_success',
				'group'       => $form,
			],
			'label_first_name'     => ShortcodeAttributes::words( 'label_first_name', __( 'First name label', 'gather-grove-booking' ), $d, $words ),
			'label_last_name'      => ShortcodeAttributes::words( 'label_last_name', __( 'Last name label', 'gather-grove-booking' ), $d, $words ),
			'label_email'          => ShortcodeAttributes::words( 'label_email', __( 'Email label', 'gather-grove-booking' ), $d, $words ),
			'label_phone'          => ShortcodeAttributes::words( 'label_phone', __( 'Phone label', 'gather-grove-booking' ), $d, $words ),
			'label_notes'          => ShortcodeAttributes::words( 'label_notes', __( 'Notes label', 'gather-grove-booking' ), $d, $words ),
			'button_text'          => ShortcodeAttributes::words( 'submit_button_text', __( 'Button', 'gather-grove-booking' ), $d, $words ),
		] + ShortcodeAttributes::palette_attribute();
	}

	/** @return class-string */
	private static function renderer(): string {
		return BookingFormRenderer::class;
	}

	/** @return list<string> */
	private static function scripts(): array {
		return [ 'gather-grove-booking-core', 'gather-grove-booking' ];
	}

	/** @return list<string> */
	private static function styles(): array {
		return [ 'gather-grove-booking' ];
	}
}
