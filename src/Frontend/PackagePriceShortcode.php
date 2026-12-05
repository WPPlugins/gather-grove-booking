<?php
/**
 * [gather_grove_package_price] — a package's price, with the regular price
 * struck through while it is on sale (rule 246, 1.278.0).
 *
 * @package GatherGrove\Booking\Frontend
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Frontend;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Services\PackageSale;

/**
 * For offer blocks and pricing tables built in any editor:
 * `[gather_grove_package_price id="508"]` → "<del>$222.00</del> $177.00",
 * or just "$222.00" when no sale is on. `show_ends="yes"` adds "Sale ends
 * December 1" while a dated sale is running.
 */
final class PackagePriceShortcode {

	public const SHORTCODE = 'gather_grove_package_price';

	public function register_hooks(): void {
		add_shortcode( self::SHORTCODE, [ $this, 'render_shortcode' ] );
	}

	/**
	 * @param array<string, string>|string $atts
	 */
	public function render_shortcode( $atts ): string {
		$atts = shortcode_atts(
			[
				'id'        => '',
				'show_ends' => 'no',
			],
			is_array( $atts ) ? $atts : [],
			self::SHORTCODE
		);

		$package_id = absint( $atts['id'] );
		if ( $package_id <= 0 ) {
			$package_id = (int) get_the_ID();
		}
		$post = $package_id > 0 ? get_post( $package_id ) : null;
		if ( null === $post || 'ggrove_package' !== $post->post_type || 'publish' !== $post->post_status ) {
			return '';
		}

		$html = PackageSale::html( $package_id );
		if ( 'yes' === $atts['show_ends'] ) {
			$ends = PackageSale::ends_label( $package_id );
			if ( '' !== $ends ) {
				$html .= ' <span class="gg-booking-price__ends">' . esc_html( $ends ) . '</span>';
			}
		}

		return $html;
	}
}
