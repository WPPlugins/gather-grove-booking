<?php
/**
 * Elementor dynamic tag — outputs the price of the current ggrove_service post,
 * formatted via CurrencyHelper.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Utilities\CurrencyHelper;

defined( 'ABSPATH' ) || exit;

final class ServicePriceTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_service_price';
	}

	public function get_title(): string {
		return esc_html__( 'Service: Price', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return '$50.00';
	}

	protected function render(): void {
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			echo esc_html( $this->get_placeholder() );
			return;
		}

		$post_id = ServiceTagHelper::resolve_post_id();
		if ( 0 === $post_id ) {
			return;
		}

		$price    = (float) get_post_meta( $post_id, 'gg_service_price', true );
		$currency = (string) SettingsManager::get( 'general.currency', 'USD' );

		// Sliding scale (rule 135, 1.285.0): the default length's range.
		$band = \GatherGrove\Booking\Utilities\ServicePrice::display( $post_id, $currency, true );
		if ( '' !== $band ) {
			echo esc_html( $band );
			return;
		}

		echo esc_html( $price > 0
			? CurrencyHelper::format( $price, $currency )
			: __( 'Free', 'gather-grove-booking' )
		);
	}
}
