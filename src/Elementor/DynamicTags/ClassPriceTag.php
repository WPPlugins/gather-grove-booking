<?php
/**
 * Elementor dynamic tag — outputs the current class drop-in price.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

use GatherGrove\Booking\Utilities\ClassPrice;

defined( 'ABSPATH' ) || exit;

final class ClassPriceTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_class_price';
	}

	public function get_title(): string {
		return esc_html__( 'Class: Price', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return '$18.00';
	}

	protected function render(): void {
		// Show placeholder in editor.
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			echo wp_kses_post( $this->get_placeholder() );
			return;
		}

		$post_id = get_the_ID();
		if ( ! $post_id ) {
			return;
		}

		// Fallback to queried object for Theme Builder.
		if ( 'ggrove_class' !== get_post_type( $post_id ) ) {
			$queried = get_queried_object();
			if ( $queried instanceof \WP_Post && 'ggrove_class' === $queried->post_type ) {
				$post_id = $queried->ID;
			} else {
				return;
			}
		}

		// A sliding-scale class shows its band, named — "Sliding scale ·
		// $10.00 – $30.00" — from the canonical reader (rule 135), even when
		// no drop-in / course price is set: the band IS its price, and the
		// is_configured() bail below used to blank it.
		if ( ClassPrice::is_pwyw( $post_id ) ) {
			echo esc_html( ClassPrice::display( $post_id, null, true ) );
			return;
		}

		// Resolve through the canonical reader so enrollment courses (priced
		// from gg_class_course_price) display correctly — reading
		// gg_class_price_dropin alone rendered nothing on every enrollment
		// class (rule 109).
		if ( ! ClassPrice::is_configured( $post_id ) ) {
			return;
		}

		// Money in the site's language (1.253.0): "22,00 €" on an Italian site.
		$currency = \GatherGrove\Booking\Utilities\CurrencyHelper::site_currency();

		echo esc_html( \GatherGrove\Booking\Utilities\CurrencyHelper::format( (float) ClassPrice::amount( $post_id ), $currency ) );
	}
}
