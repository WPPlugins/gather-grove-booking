<?php
/**
 * Package: Regular price (on sale) — the price to strike through.
 *
 * @package GatherGrove\Booking\Elementor\DynamicTags
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Services\PackageSale;

/**
 * The package's regular price, printed ONLY while a sale is on (rule 246) —
 * put it in a text element styled with a strike-through beside the
 * "Package: Price" tag, which shows the sale price. Empty otherwise, so the
 * element disappears when the sale ends.
 */
final class PackageRegularPriceTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_package_regular_price';
	}

	public function get_title(): string {
		return esc_html__( 'Package: Regular price (shown during a sale)', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return '$222.00';
	}

	protected function render(): void {
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			echo esc_html( $this->get_placeholder() );
			return;
		}

		$post_id = (int) get_the_ID();
		if ( 'ggrove_package' !== get_post_type( $post_id ) ) {
			$queried = get_queried_object();
			if ( ! ( $queried instanceof \WP_Post ) || 'ggrove_package' !== $queried->post_type ) {
				return;
			}
			$post_id = (int) $queried->ID;
		}

		if ( PackageSale::is_active( $post_id ) ) {
			echo esc_html( \GatherGrove\Booking\Utilities\CurrencyHelper::site( PackageSale::regular( $post_id ) ) );
		}
	}
}
