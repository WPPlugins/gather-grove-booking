<?php
/**
 * AppointmentEmbed — put an appointment booking form on any page, without
 * designing it in Elementor (appointments-parity spec §4.4):
 *
 *   [gather_grove_appointment service="massage" view="calendar" days="30"]
 *
 * and the "Appointment Booking" block (dynamic: the server renders it, so
 * the block editor and the front end can never disagree). Both render
 * AppointmentBookingRenderer::render_standalone(), the same body the Elementor
 * widget renders.
 *
 * `service` is a slug or an id. `view` is strip (default) or calendar;
 * `layout` split (default) or stacked; `days` how many dates to show (the
 * service's own Booking Window still decides how far ahead people can book).
 *
 * Booking requires Elementor (plugin header), and Elementor registers
 * Booking's front-end scripts on every page, so the embed only enqueues the
 * widget's handles.
 *
 * @package GatherGrove\Booking\Frontend
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Frontend;

use GatherGrove\Booking\Render\AppointmentBookingRenderer;

defined( 'ABSPATH' ) || exit;

final class AppointmentEmbed {

	public const SHORTCODE = 'gather_grove_appointment';

	public const BLOCK = 'gather-grove/appointment-booking';

	public function register_hooks(): void {
		add_shortcode( self::SHORTCODE, [ $this, 'render_shortcode' ] );
		add_action( 'init', [ $this, 'register_block' ] );
	}

	/**
	 * The shortcode's attribute schema (same shape as the other Booking
	 * shortcodes — Frontend\Shortcodes\ShortcodeAttributes).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function attributes(): array {
		return [
			'service' => [
				'type'        => 'id',
				'default'     => '',
				'label'       => __( 'Service', 'gather-grove-booking' ),
				'description' => __( 'A service slug or id.', 'gather-grove-booking' ),
				'source'      => 'ggrove_service',
			],
			'view'    => [
				'type'    => 'select',
				'default' => 'strip',
				'label'   => __( 'Dates as', 'gather-grove-booking' ),
				'options' => [
					'strip'    => __( 'A row of days', 'gather-grove-booking' ),
					'calendar' => __( 'A month calendar', 'gather-grove-booking' ),
				],
			],
			'layout'  => [
				'type'    => 'select',
				'default' => 'split',
				'label'   => __( 'Calendar layout', 'gather-grove-booking' ),
				'options' => [
					'split'   => __( 'Calendar beside times', 'gather-grove-booking' ),
					'stacked' => __( 'Calendar above times', 'gather-grove-booking' ),
				],
			],
			'days'    => [
				'type'    => 'int',
				'default' => 14,
				'label'   => __( 'Days ahead', 'gather-grove-booking' ),
			],
			'title'   => [
				'type'    => 'bool',
				'default' => true,
				'label'   => __( 'Show the service name', 'gather-grove-booking' ),
			],
		];
	}

	/**
	 * @param array<string, string>|string $atts
	 */
	public function render_shortcode( $atts ): string {
		$atts = shortcode_atts(
			[
				'service' => '',
				'view'    => 'strip',
				'layout'  => 'split',
				'days'    => '14',
				'title'   => 'yes',
			],
			is_array( $atts ) ? $atts : [],
			self::SHORTCODE
		);

		return self::render(
			self::resolve_service( (string) $atts['service'] ),
			(string) $atts['view'],
			(string) $atts['layout'],
			(int) $atts['days'],
			'no' !== strtolower( (string) $atts['title'] )
		);
	}

	public function register_block(): void {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}

		wp_register_script(
			'gather-grove-appointment-block',
			GATHER_GROVE_PLUGIN_URL . 'assets/js/blocks/appointment-booking-block.js',
			[ 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-data', 'wp-i18n', 'wp-server-side-render' ],
			GATHER_GROVE_VERSION,
			true
		);
		wp_set_script_translations( 'gather-grove-appointment-block', 'gather-grove-booking', GATHER_GROVE_PLUGIN_DIR . 'languages' );

		register_block_type(
			self::BLOCK,
			[
				'api_version'     => 3,
				'title'           => __( 'Appointment Booking', 'gather-grove-booking' ),
				'description'     => __( 'Let visitors pick a time and book one of your services.', 'gather-grove-booking' ),
				'category'        => 'widgets',
				'icon'            => 'calendar-alt',
				'editor_script'   => 'gather-grove-appointment-block',
				'supports'        => [ 'html' => false, 'align' => [ 'wide', 'full' ] ],
				'attributes'      => [
					'serviceId'      => [ 'type' => 'integer', 'default' => 0 ],
					'dateView'       => [ 'type' => 'string', 'default' => 'strip' ],
					'calendarLayout' => [ 'type' => 'string', 'default' => 'split' ],
					'daysAhead'      => [ 'type' => 'integer', 'default' => 14 ],
					'showTitle'      => [ 'type' => 'boolean', 'default' => true ],
				],
				'render_callback' => [ $this, 'render_block' ],
			]
		);
	}

	/**
	 * @param array<string, mixed> $attributes
	 */
	public function render_block( array $attributes ): string {
		return self::render(
			(int) ( $attributes['serviceId'] ?? 0 ),
			(string) ( $attributes['dateView'] ?? 'strip' ),
			(string) ( $attributes['calendarLayout'] ?? 'split' ),
			(int) ( $attributes['daysAhead'] ?? 14 ),
			(bool) ( $attributes['showTitle'] ?? true )
		);
	}

	private static function render( int $service_id, string $view, string $layout, int $days, bool $show_title ): string {
		// The form is AppointmentBookingRenderer — the Elementor widget's body,
		// rendered without Elementor (works without Elementor, 1.252.0).
		return AppointmentBookingRenderer::render_standalone(
			$service_id,
			[
				'date_view'       => $view,
				'calendar_layout' => $layout,
				'days_ahead'      => $days,
				'show_title'      => $show_title,
			]
		);
	}

	/** A published service by slug or id, or 0. */
	public static function resolve_service( string $raw ): int {
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return 0;
		}
		if ( ctype_digit( $raw ) ) {
			return 'ggrove_service' === get_post_type( (int) $raw ) ? (int) $raw : 0;
		}
		$post = get_page_by_path( sanitize_title( $raw ), OBJECT, 'ggrove_service' );
		return $post instanceof \WP_Post ? (int) $post->ID : 0;
	}
}
