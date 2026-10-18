<?php
/**
 * [gather_grove_services] — your appointment services as cards; a card opens
 * the appointment booking popup. Same bodies as the Services Showcase widget
 * plus the hidden Appointment Booking popup host an Elementor services page
 * holds (Render\ServicesShowcaseRenderer + Render\AppointmentBookingRenderer).
 *
 *     [gather_grove_services]
 *     [gather_grove_services layout="list" services="41,44"]
 *
 * For one service's time picker on the page itself, use
 * [gather_grove_appointment service="…"].
 *
 * @package GatherGrove\Booking\Frontend\Shortcodes
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Frontend\Shortcodes;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Render\AppointmentBookingRenderer;
use GatherGrove\Booking\Render\ServicesShowcaseRenderer;

final class ServicesShortcode {

	use RendersWidgetShortcode;

	public const TAG = 'gather_grove_services';

	/**
	 * @return array<string, array<string, mixed>>
	 */
	public static function attributes(): array {
		$d     = ServicesShowcaseRenderer::defaults();
		$which = __( 'Which ones', 'gather-grove-booking' );
		$parts = __( 'What each one shows', 'gather-grove-booking' );

		return [
			'layout'           => [
				'type'    => 'select',
				'default' => 'grid',
				'label'   => __( 'Layout', 'gather-grove-booking' ),
				'options' => [
					'grid'     => __( 'Grid', 'gather-grove-booking' ),
					'list'     => __( 'List', 'gather-grove-booking' ),
					'featured' => __( 'One featured service', 'gather-grove-booking' ),
				],
				'setting' => 'display_mode',
				'group'   => $which,
			],
			'services'         => [
				'type'        => 'ids',
				'default'     => '',
				'label'       => __( 'Only these services', 'gather-grove-booking' ),
				'description' => __( 'Service ids, comma-separated. Leave empty for all.', 'gather-grove-booking' ),
				'source'      => 'ggrove_service',
				'setting'     => 'handpicked_ids',
				'group'       => $which,
			],
			'limit'            => [
				'type'    => 'int',
				'default' => (int) ( $d['limit'] ?? 12 ),
				'label'   => __( 'How many', 'gather-grove-booking' ),
				'group'   => $which,
			],
			'show_image'       => ShortcodeAttributes::flag( 'show_image', __( 'Image', 'gather-grove-booking' ), $d, $parts ),
			'show_duration'    => ShortcodeAttributes::flag( 'show_duration', __( 'Length', 'gather-grove-booking' ), $d, $parts ),
			'show_price'       => ShortcodeAttributes::flag( 'show_price', __( 'Price', 'gather-grove-booking' ), $d, $parts ),
			'show_deposit'     => ShortcodeAttributes::flag( 'show_deposit', __( 'Deposit', 'gather-grove-booking' ), $d, $parts ),
			'show_description' => ShortcodeAttributes::flag( 'show_description', __( 'Description', 'gather-grove-booking' ), $d, $parts ),
			'button_text'      => ShortcodeAttributes::words( 'cta_label', __( 'Button', 'gather-grove-booking' ), $d, $parts ),
			'empty_text'       => ShortcodeAttributes::words( 'empty_state', __( 'When there are none', 'gather-grove-booking' ), $d, $parts, 'textarea' ),
		] + ShortcodeAttributes::palette_attribute();
	}

	/**
	 * Naming services switches the source to hand-picked.
	 *
	 * @param array<string, mixed> $settings
	 * @param array<string, mixed> $atts
	 * @return array<string, mixed>
	 */
	protected static function prepare_settings( array $settings, array $atts ): array {
		if ( ! empty( $settings['handpicked_ids'] ) ) {
			$settings['source']         = 'handpicked';
			$settings['handpicked_ids'] = array_map( 'strval', (array) $settings['handpicked_ids'] );
		}
		return $settings;
	}

	/**
	 * The hidden appointment popup host the cards open.
	 *
	 * @param array<string, mixed> $atts
	 */
	protected static function extra_html( array $atts ): string {
		wp_enqueue_script( 'gather-grove-appointment-booking' );
		return AppointmentBookingRenderer::render_to_string(
			[ 'render_mode' => 'modal' ],
			ShortcodeAttributes::instance_id( 'gather_grove_appointment_host', $atts )
		);
	}

	/** @return class-string */
	private static function renderer(): string {
		return ServicesShowcaseRenderer::class;
	}

	/** @return list<string> */
	private static function scripts(): array {
		return [ 'gather-grove-booking-core', 'gather-grove-services-showcase' ];
	}

	/** @return list<string> */
	private static function styles(): array {
		return [ 'gather-grove-booking' ];
	}
}
